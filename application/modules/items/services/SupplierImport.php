<?php

// The suppliers sheet of the product import (PE-4f): the suppliers of items (`itemsupplier`) by item number and contact
// number, checked as Items_Service_ItemSupplier checks them and written only through it, inside the import's transaction.
// Only with the right to edit purchase prices and to view contacts; otherwise the whole sheet is refused. A supplier is a
// contact of the owner's contact client that is not removed; an unknown, foreign, removed or ambiguous number is a row
// error alike, and the import never creates a contact. A row is identified by its item and contact; the columns of the file
// set their values, an empty cell clears it, a missing column keeps the stored value. At most one usual supplier per item:
// it takes the mark from the others of the item. 'add' keeps the stored suppliers the file does not list, 'replace'
// removes those of each item on the sheet whose contact resolves; the others stay and are counted.
class Items_Service_SupplierImport
{
	public const FIELDS = ['sku', 'supplier', 'suppliername', 'suppliersku', 'isdefault', 'cost', 'currency', 'minorderqty', 'deliverydays', 'validfrom', 'validuntil', 'notes'];
	// Read for the reader of an export; the import never uses them.
	public const EXPORT_ONLY = ['suppliername'];
	private const VALUES = ['suppliersku', 'isdefault', 'cost', 'currency', 'minorderqty', 'deliverydays', 'validfrom', 'validuntil', 'notes'];
	private const REASONS = ['ITEMS_SUPPLIER_SKU_LONG' => 'supplier_sku', 'ITEMS_SUPPLIER_NUMBER' => 'supplier_number', 'ITEMS_SUPPLIER_CURRENCY_INVALID' => 'supplier_currency',
		'ITEMS_SUPPLIER_DATE' => 'supplier_date', 'ITEMS_SUPPLIER_PERIOD' => 'supplier_period', 'ITEMS_SUPPLIER_NOTES_LONG' => 'supplier_notes'];
	// The usual supplier as the documents sheet reads its yes and no; an empty cell is no.
	private const ANSWERS = ['ja' => 1, 'yes' => 1, '1' => 1, 'nein' => 0, 'no' => 0, '0' => 0, '' => 0];
	private int $clientId;
	private Items_Service_ItemSupplier $suppliers;

	public function __construct(int $clientId)
	{
		$this->clientId = $clientId;
		$this->suppliers = new Items_Service_ItemSupplier();
	}

	// Whether the current user may import suppliers: purchase prices edit and contacts view.
	public static function allowed(): bool
	{
		return DEEC_Permission::purchasePrices('edit') && (new DEEC_Permission((array)Zend_Registry::get('User')))->hasPermission('contacts', 'contact', 'view');
	}

	// The plan of the sheet: ['suppliers' => [key => entry], 'items' => [item id => SKU], 'remove' => [stored rows],
	// 'retained' => [stored rows], 'unresolved' => [stored rows]]. $identities maps SKUs to items (new items of the file with
	// negative ids); rows with an item that cannot be decided reliably are skipped and counted in $skipped.
	public function prepare(array $rows, array $identities, array $ambiguous, array $spaced, bool $reliable, Items_Service_ImportValidation $validation, string $mode, int &$skipped): array
	{
		$plan = ['suppliers' => [], 'items' => [], 'remove' => [], 'retained' => [], 'unresolved' => []];
		$rows = array_values(array_filter($rows, static fn(array $row): bool => empty($row['_invalid'])));
		if(!$rows) return $plan;
		if(!self::allowed()) {
			foreach($rows as $row) { $validation->checked($row); $validation->add($row, 'supplier', 'supplier_right'); }
			return $plan;
		}
		// Contacts of the owner's contact client only, and only where the current tenant searches the same contacts.
		$owner = (new Application_Model_DbTable_Client())->fetchRow(['id = ?' => $this->clientId]);
		$contactClient = $owner ? Items_Service_ItemSupplier::contactClient(Application_Model_DbTable_Client::modules($owner->toArray())) : 0;
		$sameContacts = $contactClient > 0 && $contactClient === Items_Service_ItemSupplier::contactClient(Zend_Registry::get('Client'));
		$contacts = $sameContacts ? $this->suppliers->contactIds(array_column($rows, 'supplier')) : [];
		$accepted = [];
		foreach($rows as $row) {
			$sku = $row['sku'];
			if(!$reliable && trim($sku) !== '' && !isset($identities[$sku]) && !isset($ambiguous[$sku]) && !isset($spaced[$sku])) { $skipped++; continue; }
			$validation->checked($row);
			$item = null;
			if($validation->required($row, 'sku')) {
				$reason = isset($ambiguous[$sku]) ? 'ambiguous_sku' : (isset($spaced[$sku]) ? 'sku_space' : (isset($identities[$sku]) ? null : 'reference_missing'));
				if($reason !== null) $validation->add($row, 'sku', $reason);
				else $item = (int)$identities[$sku]['id'];
			}
			$contact = null;
			if($validation->required($row, 'supplier')) {
				$ids = $contacts[trim($row['supplier'])] ?? [];
				if(count($ids) === 1) $contact = $ids[0];
				else $validation->add($row, 'supplier', $ids ? 'supplier_ambiguous' : 'supplier_missing');
			}
			if($item !== null && $contact !== null) $accepted[] = [$row, $item, $contact];
		}
		$stored = [];
		foreach($this->suppliers->forItems(array_filter(array_column($accepted, 1), static fn(int $id): bool => $id > 0)) as $itemId => $list) foreach($list as $entry) $stored[$itemId][] = $entry;
		$byKey = [];
		foreach($stored as $list) foreach($list as $entry) if($entry['contactnumber'] !== null) $byKey[$entry['itemid'].':'.$entry['contactid']][] = $entry;
		$suppliers = $defaults = [];
		foreach($accepted as [$row, $item, $contact]) {
			$key = $item.':'.$contact;
			if(isset($suppliers[$key])) { $validation->add($row, 'supplier', 'supplier_duplicate', ['line' => (string)$suppliers[$key]['line']]); continue; }
			if(count($byKey[$key] ?? []) > 1) { $validation->add($row, 'supplier', 'supplier_stored_twice'); continue; }
			$old = $byKey[$key][0] ?? null;
			$values = $this->values($row, $contact, $old, $validation);
			if($values === null) continue;
			if($values['isdefault']) {
				if(isset($defaults[$item])) { $validation->add($row, 'isdefault', 'supplier_default_twice', ['line' => (string)$defaults[$item]]); continue; }
				$defaults[$item] = (int)$row['_line'];
			}
			$suppliers[$key] = ['line' => (int)$row['_line'], 'sku' => $row['sku'], 'item' => $item, 'stored' => $old, 'values' => $values];
			$plan['items'][$item] = $row['sku'];
		}
		foreach($suppliers as $key => $entry) $suppliers[$key]['action'] = !$entry['stored'] ? 'create' : ($this->values($entry['stored'] + ['_line' => $entry['line']], (int)$entry['stored']['contactid'], $entry['stored'], null) === $entry['values'] ? 'unchanged' : 'update');
		foreach($plan['items'] as $item => $sku) foreach($stored[$item] ?? [] as $entry) {
			if($entry['contactnumber'] === null) { if($mode === 'replace') $plan['unresolved'][] = $entry; continue; }
			if(!isset($suppliers[$item.':'.$entry['contactid']])) $plan[$mode === 'replace' ? 'remove' : 'retained'][] = $entry;
		}
		$plan['suppliers'] = $suppliers;
		return $plan;
	}

	// The counts of a plan for the preview.
	public static function summary(array $plan): array
	{
		$actions = array_count_values(array_column($plan['suppliers'] ?? [], 'action'));
		$lists = static fn(array $rows): int => count(array_unique(array_column($rows, 'itemid')));
		return ['suppliers' => count($plan['suppliers'] ?? []), 'supplierLists' => count($plan['items'] ?? []), 'createdSuppliers' => $actions['create'] ?? 0, 'changedSuppliers' => $actions['update'] ?? 0,
			'unchangedSuppliers' => $actions['unchanged'] ?? 0, 'retainedSuppliers' => count($plan['retained'] ?? []), 'retainedSupplierLists' => $lists($plan['retained'] ?? []),
			'removedSuppliers' => count($plan['remove'] ?? []), 'removedSupplierLists' => $lists($plan['remove'] ?? []), 'unresolvedSuppliers' => count($plan['unresolved'] ?? [])];
	}

	// Writes a plan through Items_Service_ItemSupplier, which checks the item and contact again under the item lock;
	// $resolved maps the placeholder ids of new items to the created ones.
	public function save(array $plan, array $resolved): void
	{
		foreach($plan['remove'] as $entry) $this->suppliers->remove((int)$entry['id']);
		$id = static fn(int $item): int => $item < 0 ? (int)$resolved[$item] : $item;
		// The usual supplier is written last, so that it keeps the mark it takes from the others.
		$entries = $plan['suppliers'];
		uasort($entries, static fn(array $a, array $b): int => $a['values']['isdefault'] <=> $b['values']['isdefault']);
		foreach($entries as $entry) {
			if($entry['action'] === 'create') $this->suppliers->add($id($entry['item']), $entry['values']);
			elseif($entry['action'] === 'update') $this->suppliers->update((int)$entry['stored']['id'], $entry['values']);
		}
	}

	// The checked values of a row as Items_Service_ItemSupplier stores them: the file's columns over the stored row; a
	// refusal is an error of its column. Without $validation the values of a stored row, for the comparison.
	private function values(array $row, int $contact, ?array $old, ?Items_Service_ImportValidation $validation): ?array
	{
		$refuse = static function(string $field, string $reason) use ($row, $validation): ?array { $validation?->add($row, $field, $reason); return null; };
		$input = ['contactid' => (string)$contact];
		foreach(self::VALUES as $field) $input[$field] = array_key_exists($field, $row) ? trim((string)$row[$field]) : (string)($old[$field] ?? '');
		$default = self::ANSWERS[mb_strtolower($input['isdefault'])] ?? null;
		if($default === null) return $refuse('isdefault', 'supplier_default');
		$input['isdefault'] = (string)$default;
		// Decimals as the import reads them everywhere: point or comma, no thousands separator. The checks below see a neutral
		// placeholder, so that no locale reads 12.345 as twelve thousand.
		$numbers = [];
		foreach(['cost', 'minorderqty'] as $field) {
			if($input[$field] === '') continue;
			try { $numbers[$field] = (float)Items_Service_CsvImport::decimal($input[$field], (int)($row['_line'] ?? 0), $field); }
			catch(Items_Service_ImportValueError $e) { return $refuse($field, $e->reason); }
			if($numbers[$field] < 0) return $refuse($field, 'supplier_number');
			$input[$field] = '1';
		}
		$check = function(array $values) {
			try { return $this->suppliers->values($values); }
			catch(DomainException $e) { return $e->getMessage(); }
		};
		$values = $check($input);
		if(is_array($values)) return array_replace($values, $numbers);
		if($validation === null) return null;
		// The failing column: each value alone, then the period and the currency of a price.
		foreach(self::VALUES as $field) {
			$error = $check(['contactid' => $input['contactid'], $field => $input[$field]] + ($field === 'cost' ? ['currency' => $input['currency']] : []));
			if(is_string($error)) return $refuse($field, self::REASONS[$error] ?? 'invalid');
		}
		return $refuse($values === 'ITEMS_SUPPLIER_PERIOD' ? 'validuntil' : 'currency', self::REASONS[$values] ?? 'invalid');
	}
}
