<?php

// Purchase terms of a supplier (`supplierterms`): a discount in percent off the manufacturer list price or a net amount in a
// currency, for all items of the supplier or only for one manufacturer, brand or category, with an optional period and note.
// Managed on an item for the suppliers of that item; the manufacturer, brand or category comes from the item itself, so no
// identifier is ever entered. Internal purchase data as the suppliers (Items_Service_ItemSupplier): read with the purchase
// price right, changed with its edit right and the right to view contacts; never public, never in the AI export, and never
// written into purchase positions.
class Items_Service_SupplierTerms
{
	const TYPES = ['discount', 'net'];
	const SCOPES = ['all' => null, 'manufacturer' => 'manufacturerid', 'brand' => 'brandid', 'category' => 'catid'];
	private const NAMES = ['manufacturer' => ['manufacturer', 'name'], 'brand' => ['brand', 'name'], 'category' => ['category', 'title']];

	private Items_Model_DbTable_Item $itemDb;
	private Zend_Db_Adapter_Abstract $db;
	private Items_Service_ItemSupplier $suppliers;

	public function __construct()
	{
		$this->itemDb = new Items_Model_DbTable_Item();
		$this->db = $this->itemDb->getAdapter();
		$this->suppliers = new Items_Service_ItemSupplier();
	}

	// The scopes a term entered on this item can have: all items of the supplier, and the item's manufacturer, brand and
	// category by name where it has one.
	public function scopes(int $itemId): array
	{
		$this->suppliers->contactsOf($itemId);
		$item = $this->item($itemId);
		$scopes = ['all' => null];
		foreach(self::NAMES as $scope => [$table, $column]) {
			$id = (int)$item[self::SCOPES[$scope]];
			$name = $id > 0 ? $this->db->fetchOne($this->db->select()->from($table, [$column])->where('id = ?', $id)->where('clientid = ?', (int)$item['clientid'])) : false;
			if($name !== false) $scopes[$scope] = (string)$name;
		}
		return $scopes;
	}

	// The terms of the item's suppliers that apply to the item: for all items of the supplier or for the item's manufacturer,
	// brand or category; the supplier only with the right to view contacts, as for the suppliers.
	public function forItem(int $itemId): array
	{
		$contacts = $this->suppliers->contactsOf($itemId);
		if(!$contacts) return [];
		$item = $this->item($itemId);
		$match = ['(t.manufacturerid IS NULL AND t.brandid IS NULL AND t.catid IS NULL)'];
		foreach(array_filter(self::SCOPES) as $field) if((int)$item[$field] > 0) $match[] = $this->db->quoteInto('t.' . $field . ' = ?', (int)$item[$field]);
		$rows = $this->db->fetchAll($this->db->select()->from(['t' => 'supplierterms'], ['id', 'contactid', 'manufacturerid', 'brandid', 'catid', 'type', 'value', 'currency', 'validfrom', 'validuntil', 'notes'])
			->where('t.clientid = ?', $this->clientId())->where('t.contactid IN (?)', $contacts)->where('t.deleted = 0')->where(implode(' OR ', $match))
			->order(['t.contactid', 't.id']));
		$contacts = $this->mayViewContacts();
		foreach($rows as &$row) {
			$row['scope'] = 'all';
			foreach(array_filter(self::SCOPES) as $scope => $field) if($row[$field] !== null) $row['scope'] = $scope;
			if(!$contacts) $row['contactid'] = null;
			unset($row['manufacturerid'], $row['brandid'], $row['catid']);
		}
		return $rows;
	}

	// The terms of the suppliers of a set of items of the current tenant in one read, for the product export, never those of
	// another supplier: per term the row of forItem() with its scope target, the supplier's contact number and name and the
	// items of the set it applies to (none for a term whose scope covers no item of the set); supplier, number and name only
	// with the right to view contacts and only while the contact is not removed.
	public function forItems(array $itemIds): array
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $itemIds), static fn(int $id): bool => $id > 0)));
		if(!DEEC_Permission::purchasePrices('view')) throw new InvalidArgumentException('MESSAGES_ACCESS_DENIED');
		$contacts = $this->mayViewContacts() ? Items_Service_ItemSupplier::contactClient(Zend_Registry::get('Client')) : 0;
		$items = $suppliers = [];
		foreach(array_chunk($ids, 1000) as $chunk) {
			$items += $this->db->fetchAssoc($this->db->select()->from('item', ['id', 'manufacturerid', 'brandid', 'catid'])->where('clientid = ?', $this->clientId())->where('deleted = 0')->where('id IN (?)', $chunk));
			foreach($this->db->fetchAll($this->db->select()->distinct()->from('itemsupplier', ['itemid', 'contactid'])->where('clientid = ?', $this->clientId())->where('deleted = 0')->where('itemid IN (?)', $chunk)) as $row) $suppliers[(int)$row['contactid']][] = (int)$row['itemid'];
		}
		$result = [];
		foreach(array_chunk(array_keys($suppliers), 1000) as $chunk) {
			$select = $this->db->select()->from(['t' => 'supplierterms'], ['id', 'contactid', 'manufacturerid', 'brandid', 'catid', 'type', 'value', 'currency', 'validfrom', 'validuntil', 'notes'])
				->joinLeft(['c' => 'contact'], $this->db->quoteInto('c.id = t.contactid AND c.deleted = 0 AND c.clientid = ?', $contacts), ['contactnumber' => 'contactid', 'name1', 'name2'])
				->where('t.clientid = ?', $this->clientId())->where('t.contactid IN (?)', $chunk)->where('t.deleted = 0')->order(['t.contactid', 't.id']);
			foreach($this->db->fetchAll($select) as $row) {
				$applies = array_values(array_filter($suppliers[(int)$row['contactid']], function(int $itemId) use ($row, $items): bool {
					foreach(array_filter(self::SCOPES) as $field) if($row[$field] !== null && (int)$row[$field] !== (int)($items[$itemId][$field] ?? 0)) return false;
					return isset($items[$itemId]);
				}));
				$row['scope'] = 'all';
				foreach(array_filter(self::SCOPES) as $scope => $field) if($row[$field] !== null) $row['scope'] = $scope;
				$row['supplier'] = $row['name1'] === null ? null : trim($row['contactnumber'] . ' · ' . $row['name1'] . ' ' . $row['name2']);
				if(!$contacts) $row['contactid'] = null;
				unset($row['name1'], $row['name2']);
				$result[(int)$row['id']] = $row + ['itemids' => $applies];
			}
		}
		return $result;
	}

	// The stored terms of the current tenant for these contacts, for the product import: by contact, with the scope target.
	public function forContacts(array $contactIds): array
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $contactIds), static fn(int $id): bool => $id > 0)));
		if(!DEEC_Permission::purchasePrices('view')) throw new InvalidArgumentException('MESSAGES_ACCESS_DENIED');
		$result = [];
		foreach(array_chunk($ids, 1000) as $chunk) foreach($this->db->fetchAll($this->db->select()->from('supplierterms', ['id', 'contactid', 'manufacturerid', 'brandid', 'catid', 'type', 'value', 'currency', 'validfrom', 'validuntil', 'notes'])
			->where('clientid = ?', $this->clientId())->where('contactid IN (?)', $chunk)->where('deleted = 0')->order('id')) as $row) $result[(int)$row['contactid']][] = $row;
		return $result;
	}

	// The contacts among $contactIds that supply at least one item of the current tenant that is not removed: only they can
	// have terms, as on the suppliers tab of an item.
	public function supplying(array $contactIds): array
	{
		if(!DEEC_Permission::purchasePrices('view')) throw new InvalidArgumentException('MESSAGES_ACCESS_DENIED');
		$ids = array_values(array_unique(array_filter(array_map('intval', $contactIds), static fn(int $id): bool => $id > 0)));
		$result = [];
		foreach(array_chunk($ids, 1000) as $chunk) $result = array_merge($result, array_map('intval', $this->db->fetchCol($this->db->select()->distinct()->from(['s' => 'itemsupplier'], ['contactid'])
			->join(['i' => 'item'], 'i.id = s.itemid AND i.clientid = s.clientid AND i.deleted = 0', [])->where('s.clientid = ?', $this->clientId())->where('s.deleted = 0')->where('s.contactid IN (?)', $chunk))));
		return $result;
	}

	public function add(int $itemId, array $values): int
	{
		$this->requireEdit();
		$data = $this->scoped($itemId, $values);
		$this->db->insert('supplierterms', $data + ['clientid' => $this->clientId(), 'created' => date('Y-m-d H:i:s'), 'createdby' => $this->userId(), 'modified' => null, 'modifiedby' => 0, 'deleted' => 0]);
		return (int)$this->db->lastInsertId();
	}

	// Changes a term that applies to the item the page shows, by the same rules as when it is added; the change applies to
	// every item the term applies to.
	public function change(int $itemId, int $termId, array $values): void
	{
		$this->requireEdit();
		$this->applying($itemId, $termId);
		$data = $this->scoped($itemId, $values);
		$this->transaction(function() use ($termId, $data) {
			$this->term($termId);
			$this->db->update('supplierterms', $data + ['modified' => date('Y-m-d H:i:s'), 'modifiedby' => $this->userId()], ['id = ?' => $termId, 'clientid = ?' => $this->clientId()]);
		});
	}

	// Removes a term that applies to the item the page shows; it is removed for every item it applied to.
	public function remove(int $itemId, int $termId): void
	{
		$this->requireEdit();
		$this->applying($itemId, $termId);
		$this->db->update('supplierterms', ['deleted' => 1, 'modified' => date('Y-m-d H:i:s'), 'modifiedby' => $this->userId()], ['id = ?' => $termId, 'clientid = ?' => $this->clientId()]);
	}

	private function applying(int $itemId, int $termId): void
	{
		if($termId < 1 || !in_array($termId, array_map('intval', array_column($this->forItem($itemId), 'id')), true)) throw new DomainException('ITEMS_TERMS_NOT_FOUND');
	}

	// Checked values of a term entered on an item: the supplier one of the item's suppliers, the scope target the item's own.
	private function scoped(int $itemId, array $values): array
	{
		$data = self::validate($values);
		if(!in_array($data['contactid'], $this->suppliers->contactsOf($itemId), true)) throw new DomainException('ITEMS_TERMS_SUPPLIER');
		$item = $this->item($itemId);
		$field = self::SCOPES[$data['scope']];
		unset($data['scope']);
		foreach(array_filter(self::SCOPES) as $other) $data[$other] = null;
		if($field !== null) {
			if((int)$item[$field] <= 0) throw new DomainException('ITEMS_TERMS_SCOPE_INVALID');
			$data[$field] = (int)$item[$field];
		}
		return $data;
	}

	// The product import's writes, inside its transaction: a term of the current tenant by its own scope target instead of an
	// item. The supplier must still supply an item of the tenant and the target must still be the tenant's.
	public function addTerm(array $values): int
	{
		$this->requireEdit();
		return $this->transaction(function() use ($values) {
			$data = $this->stored($values);
			$this->db->insert('supplierterms', $data + ['clientid' => $this->clientId(), 'created' => date('Y-m-d H:i:s'), 'createdby' => $this->userId(), 'modified' => null, 'modifiedby' => 0, 'deleted' => 0]);
			return (int)$this->db->lastInsertId();
		});
	}

	public function updateTerm(int $termId, array $values): void
	{
		$this->requireEdit();
		$this->transaction(function() use ($termId, $values) {
			$this->term($termId);
			$this->db->update('supplierterms', $this->stored($values) + ['modified' => date('Y-m-d H:i:s'), 'modifiedby' => $this->userId()], ['id = ?' => $termId, 'clientid = ?' => $this->clientId()]);
		});
	}

	public function removeTerm(int $termId): void
	{
		$this->requireEdit();
		$this->transaction(function() use ($termId) {
			$this->term($termId);
			$this->db->update('supplierterms', ['deleted' => 1, 'modified' => date('Y-m-d H:i:s'), 'modifiedby' => $this->userId()], ['id = ?' => $termId, 'clientid = ?' => $this->clientId()]);
		});
	}

	// Checked and normalised input: a discount above 0 up to 100 percent without currency, or a net amount from 0 in a known
	// currency; dates and numbers as for the suppliers. A value may also be given as a number, as the product import reads it.
	// Public so that the product import checks rows by the same rules; it writes nothing.
	public static function validate(array $values): array
	{
		$text = static fn(string $name): string => trim(is_scalar($values[$name] ?? null) ? (string)$values[$name] : '');
		$contact = filter_var($text('contactid'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		if(!$contact) throw new DomainException('ITEMS_TERMS_SUPPLIER');
		$scope = $text('scope');
		if(!array_key_exists($scope, self::SCOPES)) throw new DomainException('ITEMS_TERMS_SCOPE_INVALID');
		$type = $text('type');
		if(!in_array($type, self::TYPES, true)) throw new DomainException('ITEMS_TERMS_VALUE');
		$value = is_float($values['value'] ?? null) ? $values['value'] : Items_Service_ItemSupplier::number($text('value'), 'ITEMS_TERMS_VALUE');
		if($value === null || !is_finite($value) || $value < 0 || $value >= 1e8 || ($type === 'discount' && ($value <= 0 || $value > 100))) throw new DomainException('ITEMS_TERMS_VALUE');
		$currency = $type === 'net' ? strtoupper($text('currency')) : '';
		if($type === 'net' && !array_key_exists($currency, (new Application_Model_DbTable_Currency())->getCurrencies())) throw new DomainException('ITEMS_TERMS_CURRENCY');
		$from = Items_Service_ItemSupplier::date($text('validfrom'));
		$until = Items_Service_ItemSupplier::date($text('validuntil'));
		if($from !== null && $until !== null && $from > $until) throw new DomainException('ITEMS_SUPPLIER_PERIOD');
		$notes = $text('notes');
		if(mb_strlen($notes) > 2000) throw new DomainException('ITEMS_SUPPLIER_NOTES_LONG');
		return ['contactid' => $contact, 'scope' => $scope, 'type' => $type, 'value' => $value, 'currency' => $currency === '' ? null : $currency,
			'validfrom' => $from, 'validuntil' => $until, 'notes' => $notes === '' ? null : $notes];
	}

	// Checked values of an import write with the scope target of $values['target'], under the lock of the import's tenant row:
	// the contact a contact of the tenant's contact client that supplies one of its items, the target the tenant's.
	private function stored(array $values): array
	{
		$data = self::validate($values);
		$clientId = $this->suppliers->contactClientOf(['clientid' => $this->clientId()]);
		if($clientId <= 0 || !$this->db->fetchOne($this->db->select()->from('contact', ['id'])->where('id = ?', $data['contactid'])->where('clientid = ?', $clientId)->where('deleted = 0'))
			|| !in_array($data['contactid'], $this->supplying([$data['contactid']]), true)) throw new DomainException('ITEMS_TERMS_SUPPLIER');
		$field = self::SCOPES[$data['scope']];
		unset($data['scope']);
		foreach(array_filter(self::SCOPES) as $other) $data[$other] = null;
		if($field !== null) {
			[$table] = self::NAMES[array_search($field, self::SCOPES, true)];
			$target = (int)($values['target'] ?? 0);
			$select = $this->db->select()->from($table, ['id'])->where('id = ?', $target)->where('clientid = ?', $this->clientId())->where('deleted = 0');
			if($table === 'category') $select->where('type = ?', 'item');
			if($target <= 0 || !$this->db->fetchOne($select)) throw new DomainException('ITEMS_TERMS_SCOPE_INVALID');
			$data[$field] = $target;
		}
		return $data;
	}

	// A term of the current tenant that is not removed, locked for a change.
	private function term(int $termId): void
	{
		if($termId < 1 || !$this->db->fetchOne($this->db->select()->from('supplierterms', ['id'])->where('id = ?', $termId)->where('clientid = ?', $this->clientId())->where('deleted = 0')->forUpdate())) throw new DomainException('ITEMS_TERMS_NOT_FOUND');
	}

	// Joins an open transaction (the product import's), else runs in an own one, as Items_Service_ItemSupplier.
	private function transaction(callable $work)
	{
		$own = !$this->db->getConnection()->inTransaction();
		if($own) $this->db->beginTransaction();
		try {
			$result = $work();
			if($own) $this->db->commit();
			return $result;
		} catch(Throwable $e) {
			if($own) $this->db->rollBack();
			throw $e;
		}
	}

	// The item of the current tenant with the fields a scope comes from; its existence the supplier service checked.
	private function item(int $itemId): array
	{
		return $this->db->fetchRow($this->db->select()->from('item', ['id', 'clientid', 'manufacturerid', 'brandid', 'catid'])->where('id = ?', $itemId)->where('clientid = ?', $this->clientId())->where('deleted = 0'));
	}

	private function clientId(): int
	{
		return (int)$this->itemDb->getClientId();
	}

	private function userId(): int
	{
		return (int)(((array)Zend_Registry::get('User'))['id'] ?? 0);
	}

	private function mayViewContacts(): bool
	{
		return (new DEEC_Permission((array)Zend_Registry::get('User')))->hasPermission('contacts', 'contact', 'view');
	}

	// Changing terms needs the purchase price edit right and the right to view contacts, as changing a supplier.
	private function requireEdit(): void
	{
		if(!DEEC_Permission::purchasePrices('edit') || !$this->mayViewContacts()) throw new InvalidArgumentException('MESSAGES_ACCESS_DENIED');
	}
}
