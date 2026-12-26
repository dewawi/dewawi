<?php

// Suppliers of an item (`itemsupplier`): a contact of the contact client of the item's owner with its order number, an
// optional purchase price, minimum order quantity, delivery days, period and note; at most one usual supplier per item.
// Purchase data: read only with the purchase price right, changed only with its edit right; supplier numbers and names
// only with the right to view contacts. item.cost stays the own purchase price and is never written here. Every foreign,
// removed or unknown item or contact gets the same refusal. A copied item starts without suppliers; removing an item keeps
// its rows (the item is only marked as removed), and the key on (clientid, itemid) refuses deleting an item that has some.
class Items_Service_ItemSupplier
{
	private const LENGTH = 255;

	private Items_Model_DbTable_Item $itemDb;
	private Zend_Db_Adapter_Abstract $db;

	public function __construct()
	{
		$this->itemDb = new Items_Model_DbTable_Item();
		$this->db = $this->itemDb->getAdapter();
	}

	// The contact client of a tenant: a child client keeps its contacts where its modules say, otherwise its own; 0 if unknown.
	public static function contactClient(array $client): int
	{
		return !empty($client['parentid']) ? (int)($client['modules']['contacts'] ?? 0) : (int)$client['id'];
	}

	// The suppliers of an item, the usual one first; the supplier is named only with the right to view contacts and only
	// while it is a contact of the owner's contact client that is not removed.
	public function forItem(int $itemId): array
	{
		$this->requirePurchase('view');
		$item = $this->item($itemId, false);
		$contacts = $this->mayViewContacts() ? $this->contactClientOf($item) : 0;
		$select = $this->db->select()->from(['s' => 'itemsupplier'], ['id', 'contactid', 'suppliersku', 'isdefault', 'cost', 'currency', 'minorderqty', 'deliverydays', 'validfrom', 'validuntil', 'notes'])
			->joinLeft(['c' => 'contact'], $this->db->quoteInto('c.id = s.contactid AND c.deleted = 0 AND c.clientid = ?', $contacts), ['contactnumber' => 'contactid', 'name1', 'name2'])
			->where('s.clientid = ?', $this->clientId())->where('s.itemid = ?', $itemId)->where('s.deleted = 0')
			->order(['s.isdefault DESC', 's.id']);
		$rows = $this->db->fetchAll($select);
		foreach($rows as &$row) {
			$row['supplier'] = $row['name1'] === null ? null : trim($row['contactnumber'] . ' · ' . $row['name1'] . ' ' . $row['name2']);
			if(!$contacts) $row['contactid'] = null;
			unset($row['contactnumber'], $row['name1'], $row['name2']);
		}
		return $rows;
	}

	// The suppliers of a set of items of the current tenant in one read, for the product export and import: per item the
	// rows of forItem() with the item and the supplier's contact number; supplier, number and contact only with the right to
	// view contacts, as in forItem(). Removed or foreign items have none.
	public function forItems(array $itemIds): array
	{
		$this->requirePurchase('view');
		$ids = array_values(array_unique(array_filter(array_map('intval', $itemIds), static fn(int $id): bool => $id > 0)));
		$contacts = $this->mayViewContacts() ? self::contactClient(Zend_Registry::get('Client')) : 0;
		$result = [];
		foreach(array_chunk($ids, 1000) as $chunk) {
			$select = $this->db->select()->from(['s' => 'itemsupplier'], ['id', 'itemid', 'contactid', 'suppliersku', 'isdefault', 'cost', 'currency', 'minorderqty', 'deliverydays', 'validfrom', 'validuntil', 'notes'])
				->join(['i' => 'item'], 'i.id = s.itemid AND i.clientid = s.clientid AND i.deleted = 0', [])
				->joinLeft(['c' => 'contact'], $this->db->quoteInto('c.id = s.contactid AND c.deleted = 0 AND c.clientid = ?', $contacts), ['contactnumber' => 'contactid', 'name1', 'name2'])
				->where('s.clientid = ?', $this->clientId())->where('s.itemid IN (?)', $chunk)->where('s.deleted = 0')
				->order(['s.itemid', 's.isdefault DESC', 's.id']);
			foreach($this->db->fetchAll($select) as $row) {
				$row['supplier'] = $row['name1'] === null ? null : trim($row['contactnumber'] . ' · ' . $row['name1'] . ' ' . $row['name2']);
				if(!$contacts) $row['contactid'] = null;
				unset($row['name1'], $row['name2']);
				$result[(int)$row['itemid']][] = $row;
			}
		}
		return $result;
	}

	// Labels "number · name" of contacts of the current tenant's contact client that are not removed, id => label; other
	// ids are missing. Needs the right to view contacts.
	public function contactLabels(array $contactIds): array
	{
		if(!$this->mayViewContacts()) throw new InvalidArgumentException('MESSAGES_ACCESS_DENIED');
		$ids = array_values(array_unique(array_filter(array_map('intval', $contactIds), static fn(int $id): bool => $id > 0)));
		$clientId = self::contactClient(Zend_Registry::get('Client'));
		if(!$ids || $clientId <= 0) return [];
		$result = [];
		foreach($this->db->fetchAll($this->db->select()->from('contact', ['id', 'contactid', 'name1', 'name2'])->where('clientid = ?', $clientId)->where('deleted = 0')->where('id IN (?)', $ids)) as $row) {
			$result[(int)$row['id']] = trim($row['contactid'] . ' · ' . $row['name1'] . ' ' . $row['name2']);
		}
		return $result;
	}

	// Contact numbers of the current tenant's contact client mapped to the list of their contacts, for the import; a number
	// with several contacts is ambiguous, unknown, removed or foreign numbers are missing. Needs the right to view contacts.
	public function contactIds(array $numbers): array
	{
		if(!$this->mayViewContacts()) throw new InvalidArgumentException('MESSAGES_ACCESS_DENIED');
		$numbers = array_values(array_unique(array_filter(array_map(static fn($number): string => trim(is_scalar($number) ? (string)$number : ''), $numbers), 'strlen')));
		$clientId = self::contactClient(Zend_Registry::get('Client'));
		$result = [];
		if($clientId > 0) foreach(array_chunk($numbers, 1000) as $chunk) {
			foreach($this->db->fetchAll($this->db->select()->from('contact', ['contactid', 'id'])->where('clientid = ?', $clientId)->where('deleted = 0')->where('contactid IN (?)', $chunk)->order('id')) as $row) $result[(string)$row['contactid']][] = (int)$row['id'];
		}
		return $result;
	}

	public function add(int $itemId, array $values): int
	{
		return $this->write($itemId, null, $values);
	}

	public function update(int $supplierId, array $values): void
	{
		$this->write($this->itemOf($supplierId), $supplierId, $values);
	}

	public function remove(int $supplierId): void
	{
		$this->requireEdit();
		$this->supplier($supplierId);
		$this->db->update('itemsupplier', ['deleted' => 1, 'isdefault' => 0, 'modified' => date('Y-m-d H:i:s'), 'modifiedby' => $this->userId()], ['id = ?' => $supplierId, 'clientid = ?' => $this->clientId()]);
	}

	// Makes a supplier the usual one of its item; the former usual supplier loses the mark in the same transaction.
	public function makeDefault(int $supplierId): void
	{
		$this->requireEdit();
		$this->transaction(function() use ($supplierId) {
			$row = $this->supplier($supplierId);
			$this->item((int)$row['itemid'], true);
			$this->clearDefault((int)$row['itemid']);
			$this->db->update('itemsupplier', ['isdefault' => 1, 'modified' => date('Y-m-d H:i:s'), 'modifiedby' => $this->userId()], ['id = ?' => $supplierId, 'clientid = ?' => $this->clientId()]);
		});
	}

	// The contacts of the item's suppliers, for the supplier terms that apply to the item.
	public function contactsOf(int $itemId): array
	{
		$this->requirePurchase('view');
		$this->item($itemId, false);
		return array_map('intval', $this->db->fetchCol($this->db->select()->distinct()->from('itemsupplier', ['contactid'])
			->where('clientid = ?', $this->clientId())->where('itemid = ?', $itemId)->where('deleted = 0')->order('contactid')));
	}

	// The item of a supplier row, so callers can check it against the page they act on.
	public function itemOf(int $supplierId): int
	{
		$this->requirePurchase('view');
		return (int)$this->supplier($supplierId)['itemid'];
	}

	private function write(int $itemId, ?int $supplierId, array $values): int
	{
		$this->requireEdit();
		$data = $this->values($values);
		return $this->transaction(function() use ($itemId, $supplierId, $data) {
			$item = $this->item($itemId, true);
			if(!$this->contact($item, (int)$data['contactid'])) throw new DomainException('ITEMS_SUPPLIER_INVALID');
			$now = date('Y-m-d H:i:s');
			if($data['isdefault']) $this->clearDefault($itemId);
			if($supplierId === null) {
				$this->db->insert('itemsupplier', $data + ['clientid' => $this->clientId(), 'itemid' => $itemId, 'created' => $now, 'createdby' => $this->userId(), 'modified' => null, 'modifiedby' => 0, 'deleted' => 0]);
				return (int)$this->db->lastInsertId();
			}
			$this->supplier($supplierId);
			$this->db->update('itemsupplier', $data + ['modified' => $now, 'modifiedby' => $this->userId()], ['id = ?' => $supplierId, 'clientid = ?' => $this->clientId()]);
			return $supplierId;
		});
	}

	private function clearDefault(int $itemId): void
	{
		$this->db->update('itemsupplier', ['isdefault' => 0], ['clientid = ?' => $this->clientId(), 'itemid = ?' => $itemId, 'isdefault = 1']);
	}

	// Checked and normalised input; numbers in the user's notation or with a point. Public so that the product import checks
	// supplier rows by the same rules; it writes nothing, and whether the contact may be used is checked only when written.
	public function values(array $values): array
	{
		$text = static fn(string $name): string => trim(is_scalar($values[$name] ?? null) ? (string)$values[$name] : '');
		$contact = filter_var($text('contactid'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		if(!$contact) throw new DomainException('ITEMS_SUPPLIER_PICK');
		$sku = $text('suppliersku');
		if(mb_strlen($sku) > self::LENGTH) throw new DomainException('ITEMS_SUPPLIER_SKU_LONG');
		$cost = self::number($text('cost'));
		$quantity = self::number($text('minorderqty'));
		if(($cost !== null && $cost < 0) || ($quantity !== null && $quantity < 0)) throw new DomainException('ITEMS_SUPPLIER_NUMBER');
		$currency = strtoupper($text('currency'));
		if($currency !== '' && !array_key_exists($currency, (new Application_Model_DbTable_Currency())->getCurrencies())) throw new DomainException('ITEMS_SUPPLIER_CURRENCY_INVALID');
		if($cost !== null && $currency === '') throw new DomainException('ITEMS_SUPPLIER_CURRENCY_INVALID');
		$days = $text('deliverydays');
		if($days !== '' && filter_var($days, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3650]]) === false) throw new DomainException('ITEMS_SUPPLIER_NUMBER');
		$from = self::date($text('validfrom'));
		$until = self::date($text('validuntil'));
		if($from !== null && $until !== null && $from > $until) throw new DomainException('ITEMS_SUPPLIER_PERIOD');
		$notes = $text('notes');
		if(mb_strlen($notes) > 2000) throw new DomainException('ITEMS_SUPPLIER_NOTES_LONG');
		return ['contactid' => $contact, 'suppliersku' => $sku === '' ? null : $sku, 'isdefault' => in_array($text('isdefault'), ['1', 'on'], true) ? 1 : 0,
			'cost' => $cost, 'currency' => $currency === '' ? null : $currency, 'minorderqty' => $quantity, 'deliverydays' => $days === '' ? null : (int)$days,
			'validfrom' => $from, 'validuntil' => $until, 'notes' => $notes === '' ? null : $notes];
	}

	// A number in the user's notation or with a point; empty is null. Also used for supplier terms with their own message.
	public static function number(string $value, string $error = 'ITEMS_SUPPLIER_NUMBER'): ?float
	{
		if($value === '') return null;
		$locale = Zend_Registry::isRegistered('Zend_Locale') ? (string)Zend_Registry::get('Zend_Locale') : 'de_DE';
		if(!DEEC_Filter::isValidDecimal($value, $locale) && !DEEC_Filter::isValidDecimal($value)) throw new DomainException($error);
		$number = DEEC_Filter::applyAll(['n' => $value], ['n' => ['type' => 'decimal', 'precision' => 4, 'preserveZero' => true]], DEEC_Filter::isValidDecimal($value, $locale) ? $locale : null)['n'];
		if(abs($number) >= 1e8) throw new DomainException($error);
		return $number;
	}

	public static function date(string $value): ?string
	{
		if($value === '') return null;
		foreach(['!Y-m-d', '!d.m.Y'] as $format) {
			$date = DateTime::createFromFormat($format, $value);
			if($date && $date->format(substr($format, 1)) === $value) return $date->format('Y-m-d');
		}
		throw new DomainException('ITEMS_SUPPLIER_DATE');
	}

	// An item of the current tenant that is not removed, locked for a change.
	private function item(int $itemId, bool $lock): array
	{
		$select = $this->db->select()->from('item', ['id', 'clientid'])->where('id = ?', $itemId)->where('clientid = ?', $this->clientId())->where('deleted = 0');
		$item = $itemId > 0 ? $this->db->fetchRow($lock ? $select->forUpdate() : $select) : false;
		if(!$item) throw new DomainException('ITEMS_SUPPLIER_INVALID');
		return $item;
	}

	private function supplier(int $supplierId): array
	{
		$row = $supplierId > 0 ? $this->db->fetchRow($this->db->select()->from(['s' => 'itemsupplier'], ['id', 'itemid'])
			->join(['i' => 'item'], 'i.id = s.itemid AND i.clientid = s.clientid AND i.deleted = 0', [])
			->where('s.id = ?', $supplierId)->where('s.clientid = ?', $this->clientId())->where('s.deleted = 0')) : false;
		if(!$row) throw new DomainException('ITEMS_SUPPLIER_NOT_FOUND');
		return $row;
	}

	// The contact client of the item's owner, and only where the current tenant searches the same contacts; 0 otherwise.
	private function contactClientOf(array $item): int
	{
		$owner = (new Application_Model_DbTable_Client())->fetchRow(['id = ?' => (int)$item['clientid']]);
		$clientId = $owner ? self::contactClient(Application_Model_DbTable_Client::modules($owner->toArray())) : 0;
		return $clientId > 0 && $clientId === self::contactClient(Zend_Registry::get('Client')) ? $clientId : 0;
	}

	private function contact(array $item, int $contactId): bool
	{
		$clientId = $this->contactClientOf($item);
		return $clientId > 0 && (bool)$this->db->fetchOne($this->db->select()->from('contact', ['id'])->where('id = ?', $contactId)->where('clientid = ?', $clientId)->where('deleted = 0'));
	}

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

	private function requirePurchase(string $action): void
	{
		if(!DEEC_Permission::purchasePrices($action)) throw new InvalidArgumentException('MESSAGES_ACCESS_DENIED');
	}

	// Changing a supplier needs the purchase price edit right and, to choose the contact, the right to view contacts.
	private function requireEdit(): void
	{
		$this->requirePurchase('edit');
		if(!$this->mayViewContacts()) throw new InvalidArgumentException('MESSAGES_ACCESS_DENIED');
	}
}
