<?php

// The supplier terms sheet of the product import (PE-4f): the purchase terms of suppliers (`supplierterms`) by contact
// number, for all items of the supplier or for a manufacturer, brand or product category by its name (a category by its path
// "A > B"), checked as Items_Service_SupplierTerms checks them and written only through it, inside the import's transaction.
// Only with the right to edit purchase prices and to view contacts; otherwise the whole sheet is refused. A supplier is a
// contact of the owner's contact client that is not removed and supplies an item of the tenant; an unknown, foreign, removed
// or ambiguous number is a row error alike, and the import never creates a contact. A term is identified by its supplier,
// scope, type and start; the other columns of the file set their values, an empty cell clears it, a missing column keeps the
// stored value. 'add' keeps the stored terms the file does not list, 'replace' removes those of each supplier on the sheet
// that an export lists: a term whose manufacturer, brand or category is removed or not the tenant's has no row there and stays.
// Terms never change purchase prices, suppliers of items or documents.
class Items_Service_TermImport
{
	public const FIELDS = ['supplier', 'suppliername', 'manufacturer', 'brand', 'category', 'type', 'value', 'currency', 'validfrom', 'validuntil', 'notes'];
	// Read for the reader of an export; the import never uses them.
	public const EXPORT_ONLY = ['suppliername'];
	// Scope column => stored field; the target table is that of Items_Service_SupplierTerms.
	public const SCOPES = ['manufacturer' => 'manufacturerid', 'brand' => 'brandid', 'category' => 'catid'];
	private const KEPT = ['currency', 'validuntil', 'notes'];
	private const REASONS = ['ITEMS_TERMS_VALUE' => ['value', 'terms_value'], 'ITEMS_TERMS_CURRENCY' => ['currency', 'terms_currency'], 'ITEMS_SUPPLIER_PERIOD' => ['validuntil', 'supplier_period'], 'ITEMS_SUPPLIER_NOTES_LONG' => ['notes', 'supplier_notes']];
	private $adapter;
	private int $clientId;
	private Items_Service_SupplierTerms $terms;

	public function __construct($adapter, int $clientId)
	{
		$this->adapter = $adapter;
		$this->clientId = $clientId;
		$this->terms = new Items_Service_SupplierTerms();
	}

	// The plan of the sheet: ['terms' => [key => entry], 'suppliers' => [contact id => number], 'remove' => [stored rows],
	// 'retained' => [stored rows]]. $planned are the contacts the suppliers sheet of the same file makes suppliers of items,
	// which it writes first.
	public function prepare(array $rows, Items_Service_ImportValidation $validation, string $mode, array $planned = []): array
	{
		$plan = ['terms' => [], 'suppliers' => [], 'remove' => [], 'retained' => []];
		$rows = array_values(array_filter($rows, static fn(array $row): bool => empty($row['_invalid'])));
		if(!$rows) return $plan;
		if(!Items_Service_SupplierImport::allowed()) {
			foreach($rows as $row) { $validation->checked($row); $validation->add($row, 'supplier', 'terms_right'); }
			return $plan;
		}
		// Contacts of the owner's contact client only, and only where the current tenant searches the same contacts.
		$suppliers = new Items_Service_ItemSupplier();
		$contacts = $suppliers->contactClientOf(['clientid' => $this->clientId]) > 0 ? $suppliers->contactIds(array_column($rows, 'supplier')) : [];
		$supplying = array_flip(array_merge($this->terms->supplying(array_merge([], ...array_values($contacts))), array_map('intval', $planned)));
		$references = [];
		foreach(self::SCOPES as $column => $field) $references[$column] = Items_Service_CsvImport::references($this->adapter, $this->clientId, $column);
		$references['category'] = array_values(array_filter($references['category'], static fn(array $category): bool => $category['type'] === 'item'));
		$known = [];
		foreach(self::SCOPES as $column => $field) $known[$field] = array_flip(array_map('intval', array_column($references[$column], 'id')));
		$accepted = [];
		foreach($rows as $row) {
			$validation->checked($row);
			$contact = null;
			if($validation->required($row, 'supplier')) {
				$ids = $contacts[trim($row['supplier'])] ?? [];
				if(count($ids) > 1) $validation->add($row, 'supplier', 'supplier_ambiguous');
				elseif(!$ids) $validation->add($row, 'supplier', 'supplier_missing');
				elseif(!isset($supplying[$ids[0]])) $validation->add($row, 'supplier', 'terms_supplier');
				else $contact = $ids[0];
			}
			// At most one scope; none is all items of the supplier.
			$scope = ['all', null];
			$given = array_values(array_filter(array_keys(self::SCOPES), static fn(string $column): bool => trim((string)($row[$column] ?? '')) !== ''));
			if(count($given) > 1) { $validation->add($row, $given[1], 'terms_scope_twice', ['scope' => $given[0]]); continue; }
			if($given) {
				$target = $validation->capture($row, $given[0], fn() => self::target($references[$given[0]], $given[0], trim((string)$row[$given[0]]), (int)$row['_line']));
				if($target === null) continue;
				$scope = [$given[0], $target];
			}
			if($contact !== null) $accepted[] = [$row, $contact, $scope];
		}
		$stored = $this->terms->forContacts(array_unique(array_column($accepted, 1)));
		$byKey = [];
		foreach($stored as $list) foreach($list as $term) $byKey[self::key($term)][] = $term;
		foreach($accepted as [$row, $contact, $scope]) {
			$text = static fn(string $field): string => trim((string)($row[$field] ?? ''));
			if(!in_array($text('type'), Items_Service_SupplierTerms::TYPES, true)) { $validation->add($row, 'type', 'terms_type'); continue; }
			try { $from = Items_Service_ItemSupplier::date($text('validfrom')); }
			catch(DomainException $e) { $validation->add($row, 'validfrom', 'supplier_date'); continue; }
			$key = self::key(['contactid' => $contact, 'type' => $text('type'), 'validfrom' => $from] + self::targets($scope));
			if(isset($plan['terms'][$key])) { $validation->add($row, 'supplier', 'terms_duplicate', ['line' => (string)$plan['terms'][$key]['line']]); continue; }
			if(count($byKey[$key] ?? []) > 1) { $validation->add($row, 'supplier', 'terms_stored_twice'); continue; }
			$old = $byKey[$key][0] ?? null;
			// A missing column keeps the stored value of the term.
			if($old) foreach(self::KEPT as $field) if(!array_key_exists($field, $row)) $row[$field] = (string)$old[$field];
			$values = $this->values($row, $contact, $scope, $validation);
			if($values === null) continue;
			$plan['terms'][$key] = ['line' => (int)$row['_line'], 'stored' => $old, 'values' => $values, 'action' => !$old ? 'create' : (self::same($old, $values) ? 'unchanged' : 'update')];
			$plan['suppliers'][$contact] = $text('supplier');
		}
		foreach(array_keys($plan['suppliers']) as $contact) foreach($stored[$contact] ?? [] as $term) {
			if(isset($plan['terms'][self::key($term)])) continue;
			$listed = !array_filter(self::SCOPES, static fn(string $field): bool => $term[$field] !== null && !isset($known[$field][(int)$term[$field]]));
			$plan[$mode === 'replace' && $listed ? 'remove' : 'retained'][] = $term;
		}
		return $plan;
	}

	// The counts of a plan for the preview; the lists are the suppliers.
	public static function summary(array $plan): array
	{
		$actions = array_count_values(array_column($plan['terms'] ?? [], 'action'));
		$lists = static fn(array $rows): int => count(array_unique(array_column($rows, 'contactid')));
		return ['terms' => count($plan['terms'] ?? []), 'termLists' => count($plan['suppliers'] ?? []), 'createdTerms' => $actions['create'] ?? 0, 'changedTerms' => $actions['update'] ?? 0,
			'unchangedTerms' => $actions['unchanged'] ?? 0, 'retainedTerms' => count($plan['retained'] ?? []), 'retainedTermLists' => $lists($plan['retained'] ?? []),
			'removedTerms' => count($plan['remove'] ?? []), 'removedTermLists' => $lists($plan['remove'] ?? [])];
	}

	// Writes a plan through Items_Service_SupplierTerms, which checks the supplier and the scope target again.
	public function save(array $plan): void
	{
		foreach($plan['remove'] as $term) $this->terms->removeTerm((int)$term['id']);
		foreach($plan['terms'] as $entry) {
			if($entry['action'] === 'create') $this->terms->addTerm(self::input($entry['values']));
			elseif($entry['action'] === 'update') $this->terms->updateTerm((int)$entry['stored']['id'], self::input($entry['values']));
		}
	}

	// The checked values of a row as Items_Service_SupplierTerms stores them, with the scope target in its field; a refusal is
	// an error of its column.
	private function values(array $row, int $contact, array $scope, Items_Service_ImportValidation $validation): ?array
	{
		$text = static fn(string $field): string => trim((string)($row[$field] ?? ''));
		$value = $validation->capture($row, 'value', static fn() => (float)Items_Service_CsvImport::decimal($text('value'), (int)$row['_line'], 'value'));
		if($value === null) return null;
		try { Items_Service_ItemSupplier::date($text('validuntil')); }
		catch(DomainException $e) { $validation->add($row, 'validuntil', 'supplier_date'); return null; }
		try { $values = Items_Service_SupplierTerms::validate(['contactid' => (string)$contact, 'scope' => $scope[0], 'type' => $text('type'), 'value' => $value, 'currency' => $text('currency'), 'validfrom' => $text('validfrom'), 'validuntil' => $text('validuntil'), 'notes' => $text('notes')]); }
		catch(DomainException $e) {
			[$field, $reason] = self::REASONS[$e->getMessage()] ?? ['supplier', 'invalid'];
			$validation->add($row, $field, $reason);
			return null;
		}
		unset($values['scope']);
		return $values + self::targets($scope);
	}

	// The stored scope fields of a scope [column or 'all', target].
	private static function targets(array $scope): array
	{
		$result = [];
		foreach(self::SCOPES as $column => $field) $result[$field] = $scope[0] === $column ? $scope[1] : null;
		return $result;
	}

	// The stored target of a scope cell: a manufacturer or brand by its name, a product category by its path "A > B".
	private static function target(array $references, string $column, string $value, int $line): int
	{
		$parent = 0;
		foreach($column === 'category' ? explode(' > ', $value) : [$value] as $title) {
			$matches = array_values(array_filter($references, static fn(array $row): bool => $column === 'category' ? (int)$row['parentid'] === $parent && (string)$row['title'] === $title : (string)$row['name'] === $title));
			if(count($matches) !== 1) {
				if($column === 'category') throw new Items_Service_ImportValueError('CSV row '.$line.': unknown or ambiguous item category', $matches ? 'category_ambiguous' : 'category_missing', 'category', ['segment' => $title, 'shop' => '0']);
				throw new Items_Service_ImportValueError('CSV row '.$line.': unknown or ambiguous '.$column, $matches ? 'reference_ambiguous' : 'reference_missing', $column);
			}
			$parent = (int)$matches[0]['id'];
		}
		return $parent;
	}

	private static function key(array $term): string
	{
		return implode('|', [(int)$term['contactid'], (int)$term['manufacturerid'], (int)$term['brandid'], (int)$term['catid'], $term['type'], (string)$term['validfrom']]);
	}

	private static function same(array $stored, array $values): bool
	{
		return round((float)$stored['value'], 4) === round((float)$values['value'], 4) && (string)$stored['currency'] === (string)$values['currency']
			&& (string)$stored['validuntil'] === (string)$values['validuntil'] && (string)$stored['notes'] === (string)$values['notes'];
	}

	// The input of a write of Items_Service_SupplierTerms: the scope by name with its target.
	private static function input(array $values): array
	{
		$scope = 'all'; $target = 0;
		foreach(self::SCOPES as $column => $field) if($values[$field] !== null) { $scope = $column; $target = (int)$values[$field]; }
		return ['contactid' => (string)$values['contactid'], 'scope' => $scope, 'target' => $target, 'type' => $values['type'], 'value' => (float)$values['value'], 'currency' => (string)$values['currency'],
			'validfrom' => (string)$values['validfrom'], 'validuntil' => (string)$values['validuntil'], 'notes' => (string)$values['notes']];
	}
}
