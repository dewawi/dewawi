<?php

// Former or other designations of an item of one tenant (`itemalias`): a former number (sku), manufacturer number,
// GTIN or model name. They serve search and import matching only: nothing is renumbered or merged, stored documents keep
// their numbers. The validity period is information for people; matching ignores it, so old price lists still match.
// A website reader (given tenant) only finds items by alias; the caller applies the public item rule itself.
class Items_Service_ItemAlias
{
	public const TYPES = ['sku', 'manufacturersku', 'gtin', 'model'];
	private const LENGTH = 255;

	private ?Items_Model_DbTable_Item $itemDb = null;
	private Zend_Db_Adapter_Abstract $db;
	private ?int $explicitClient;

	public function __construct(?int $clientId = null)
	{
		$this->explicitClient = $clientId;
		if($clientId === null) {
			$this->itemDb = new Items_Model_DbTable_Item();
			$this->db = $this->itemDb->getAdapter();
		} else {
			$this->db = Zend_Db_Table::getDefaultAdapter();
		}
	}

	public static function types(): array
	{
		return array_combine(self::TYPES, array_map(static fn($type) => 'ITEMS_ALIAS_TYPE_' . strtoupper($type), self::TYPES));
	}

	// The aliases of an item, ordered by type and value.
	public function forItem(int $itemId): array
	{
		$this->requirePermission('view');
		return $this->db->fetchAll($this->select()->where('a.itemid = ?', $itemId)->order(['a.type', 'a.value', 'a.id']));
	}

	public function add(int $itemId, string $type, string $value, string $validFrom = '', string $validUntil = '', string $source = ''): int
	{
		$this->requirePermission('edit');
		if(!in_array($type, self::TYPES, true) || $itemId <= 0) throw new InvalidArgumentException('ITEMS_ALIAS_INVALID');
		$value = self::value($type, $value);
		$from = self::date($validFrom);
		$until = self::date($validUntil);
		if($from !== null && $until !== null && $from > $until) throw new DomainException('ITEMS_ALIAS_PERIOD');
		$source = trim($source);
		if(mb_strlen($source) > self::LENGTH) throw new DomainException('ITEMS_ALIAS_SOURCE_LONG');
		// Inside a caller's transaction (an import) the work joins it, and the caller commits or rolls back.
		$own = !$this->db->getConnection()->inTransaction();
		if($own) $this->db->beginTransaction();
		try {
			$item = $this->db->fetchRow($this->db->select()->from('item', ['id', 'sku', 'manufacturersku', 'gtin', 'manufacturergtin'])->where('id = ?', $itemId)
				->where('clientid = ?', $this->clientId())->where('deleted = 0')->forUpdate());
			if(!$item) throw new DomainException('ITEMS_ALIAS_ITEM_MISSING');
			// The current designation of the item is no alias of it.
			$current = ['sku' => [$item['sku']], 'manufacturersku' => [$item['manufacturersku']], 'gtin' => [$item['gtin'], $item['manufacturergtin']], 'model' => []][$type];
			if(in_array($value, array_map(fn($own) => trim((string)$own), $current), true)) throw new DomainException('ITEMS_ALIAS_CURRENT');
			$exists = $this->db->fetchOne($this->db->select()->from('itemalias', ['id'])->where('clientid = ?', $this->clientId())->where('itemid = ?', $itemId)
				->where('type = ?', $type)->where('value = ?', $value)->where('deleted = 0')->forUpdate());
			if($exists) throw new DomainException('ITEMS_ALIAS_EXISTS');
			$this->db->insert('itemalias', ['clientid' => $this->clientId(), 'itemid' => $itemId, 'type' => $type, 'value' => $value, 'validfrom' => $from, 'validuntil' => $until,
				'source' => $source === '' ? null : $source, 'created' => date('Y-m-d H:i:s'), 'createdby' => $this->userId(), 'modified' => null, 'modifiedby' => 0, 'deleted' => 0]);
			$id = (int)$this->db->lastInsertId();
			if($own) $this->db->commit();
			return $id;
		} catch(Throwable $e) {
			if($own) $this->db->rollBack();
			throw $e;
		}
	}

	public function remove(int $aliasId): void
	{
		$this->requirePermission('edit');
		$this->alias($aliasId);
		// The write names the tenant too, not only the alias it was read as (VM-65).
		$this->db->update('itemalias', ['deleted' => 1, 'modified' => date('Y-m-d H:i:s'), 'modifiedby' => $this->userId()], ['id = ?' => $aliasId, 'clientid = ?' => $this->clientId()]);
	}

	// The alias's item, so callers can refresh its page.
	public function itemOf(int $aliasId): int
	{
		$this->requireRegistryClient();
		return (int)$this->alias($aliasId)['itemid'];
	}

	// The one item an alias of this type names, for import matching after the current numbers found nothing; null if none,
	// ITEMS_ALIAS_AMBIGUOUS if it names several items, which is never resolved by choice.
	public function resolve(string $type, string $value): ?int
	{
		$this->requirePermission('view');
		if(!in_array($type, self::TYPES, true)) throw new InvalidArgumentException('ITEMS_ALIAS_INVALID');
		$ids = array_values(array_unique(array_map('intval', $this->db->fetchCol($this->select()->reset(Zend_Db_Select::COLUMNS)->columns(['a.itemid'])
			->where('a.type = ?', $type)->where('a.value = ?', trim($value))->limit(2)->distinct()))));
		if(count($ids) > 1) throw new DomainException('ITEMS_ALIAS_AMBIGUOUS');
		return $ids[0] ?? null;
	}

	// Items an exact alias value names, with type and value of the hit, for the search; at most $limit items. Website
	// readers get the same, and filter it through the public item rule.
	public function find(string $value, int $limit = 50): array
	{
		if($this->explicitClient === null) $this->requirePermission('view');
		$value = trim($value);
		if($value === '' || mb_strlen($value) > self::LENGTH) return [];
		$hits = [];
		foreach($this->db->fetchAll($this->select()->where('a.value = ?', $value)->order(['a.itemid', 'a.type', 'a.id'])) as $row) {
			$hits[(int)$row['itemid']] ??= ['itemid' => (int)$row['itemid'], 'type' => $row['type'], 'value' => $row['value']];
			if(count($hits) >= $limit) break;
		}
		return array_values($hits);
	}

	private function alias(int $aliasId): array
	{
		$row = $aliasId > 0 ? $this->db->fetchRow($this->select()->where('a.id = ?', $aliasId)) : false;
		if(!$row) throw new DomainException('ITEMS_ALIAS_NOT_FOUND');
		return $row;
	}

	// Aliases of the tenant whose item exists.
	private function select(): Zend_Db_Select
	{
		return $this->db->select()->from(['a' => 'itemalias'], ['id', 'itemid', 'type', 'value', 'validfrom', 'validuntil', 'source'])
			->join(['i' => 'item'], 'i.id = a.itemid AND i.clientid = a.clientid AND i.deleted = 0', [])
			->where('a.clientid = ?', $this->clientId())->where('a.deleted = 0');
	}

	// Trimmed and checked by type: a GTIN has 8, 12, 13 or 14 digits with a valid check digit.
	private static function value(string $type, string $value): string
	{
		$value = trim($value);
		if($value === '') throw new DomainException('ITEMS_ALIAS_VALUE_EMPTY');
		if(mb_strlen($value) > self::LENGTH) throw new DomainException('ITEMS_ALIAS_VALUE_LONG');
		if($type === 'gtin' && !Items_Service_ProductCodes::gtinValid($value)) throw new DomainException('ITEMS_ALIAS_GTIN_INVALID');
		return $value;
	}

	private static function date(string $value): ?string
	{
		$value = trim($value);
		if($value === '') return null;
		foreach(['!Y-m-d', '!d.m.Y'] as $format) {
			$date = DateTime::createFromFormat($format, $value);
			if($date && $date->format(substr($format, 1)) === $value) return $date->format('Y-m-d');
		}
		throw new DomainException('ITEMS_ALIAS_DATE_INVALID');
	}

	private function clientId(): int
	{
		return $this->explicitClient ?? (int)$this->itemDb->getClientId();
	}

	private function requireRegistryClient(): void
	{
		if($this->explicitClient !== null) throw new LogicException('An item alias reader for a given tenant only finds items');
	}

	private function userId(): int
	{
		return (int)(((array)Zend_Registry::get('User'))['id'] ?? 0);
	}

	private function requirePermission(string $action): void
	{
		$this->requireRegistryClient();
		if(!(new DEEC_Permission((array)Zend_Registry::get('User')))->hasActionPermission('items', 'item', $action)) throw new InvalidArgumentException('MESSAGES_ACCESS_DENIED');
	}
}
