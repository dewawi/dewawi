<?php

// Relations between items of one tenant, read from `itemid` to `relateditemid`: a successor follows on its item, a
// replacement can take its place, an alternative, accessory or spare part is offered with it, a compatible item works
// with it and a similar item resembles it. Successor, replacement and compatible apply only once a user with the edit
// permission has confirmed them; every relation applies only within its optional period. Only a confirmed compatible
// relation claims technical compatibility; similar never does, also when it was suggested from technical data. Readers
// check the status and shop release of the related item themselves; removed or foreign items are never returned.
class Items_Service_ItemRelation
{
	public const TYPES = ['successor', 'replacement', 'alternative', 'accessory', 'sparepart', 'compatible', 'similar'];
	public const CONFIRMED = ['successor', 'replacement', 'compatible'];
	private const NOTE_LENGTH = 255;

	private ?Items_Model_DbTable_Item $itemDb = null;
	private Zend_Db_Adapter_Abstract $db;
	private ?int $explicitClient;

	// $clientId is the tenant of the requested website (its site context) for public pages, which have no signed-in
	// user or client; such an instance only reads related ids (confirmedSuccessors, related) and refuses every method that
	// checks rights.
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

	// The date relations are checked against, in the application's time zone.
	public static function today(): string
	{
		return date('Y-m-d');
	}

	public static function types(): array
	{
		return array_combine(self::TYPES, array_map(static fn($type) => 'ITEMS_RELATION_TYPE_' . strtoupper($type), self::TYPES));
	}

	// Ids of the confirmed successors of an item that apply today, in their order.
	public function confirmedSuccessors(int $itemId): array
	{
		$select = $this->select()->reset(Zend_Db_Select::COLUMNS)->columns(['r.relateditemid'])
			->where('r.itemid = ?', $itemId)->where('r.type = ?', 'successor')->where('r.approved = 1');
		return array_map('intval', $this->db->fetchCol($this->current($select)));
	}

	// Ids of the related items of the given types that apply today, in type and own order; a type that needs a confirmation
	// counts only once confirmed. For public pages, which check the status and shop release of each item themselves.
	public function related(int $itemId, array $types): array
	{
		$types = array_values(array_intersect(self::TYPES, $types));
		if(!$types) return [];
		$select = $this->select()->reset(Zend_Db_Select::COLUMNS)->columns(['r.relateditemid'])->where('r.itemid = ?', $itemId)->where('r.type IN (?)', $types)
			->where('r.type NOT IN (?) OR r.approved = 1', self::CONFIRMED);
		return array_values(array_unique(array_map('intval', $this->db->fetchCol($this->current($select)))));
	}

	// The relations of an item with the related item's number, title, status and physical stock over the warehouses of its
	// tenant, grouped by type in TYPES order; `current` tells whether a relation applies today. $types limits the result.
	public function forItem(int $itemId, ?array $types = null): array
	{
		$this->requirePermission('view');
		$select = $this->select()->where('r.itemid = ?', $itemId)
			->columns(['stock' => new Zend_Db_Expr('(SELECT COALESCE(SUM(s.quantity), 0) FROM itemstock AS s WHERE s.itemid = t.id AND s.clientid = t.clientid AND s.deleted = 0)')]);
		if($types !== null) $select->where('r.type IN (?)', array_values(array_intersect(self::TYPES, $types)) ?: ['']);
		$today = self::today();
		$relations = array_fill_keys(self::TYPES, []);
		foreach($this->db->fetchAll($select) as $row) {
			$row['current'] = (!in_array($row['type'], self::CONFIRMED, true) || $row['approved']) && ($row['validfrom'] === null || $row['validfrom'] <= $today) && ($row['validuntil'] === null || $row['validuntil'] >= $today);
			$relations[$row['type']][] = $row;
		}
		return array_filter($relations);
	}

	// The confirmed successors and replacements of items that apply today, for the item picker: item id => relations with
	// type, number and title, in type and own order.
	public function successorsOf(array $itemIds): array
	{
		$this->requirePermission('view');
		$ids = array_values(array_unique(array_filter(array_map('intval', $itemIds), static fn(int $id): bool => $id > 0)));
		if(!$ids) return [];
		$result = [];
		foreach($this->db->fetchAll($this->current($this->select()->where('r.itemid IN (?)', $ids)->where('r.type IN (?)', ['successor', 'replacement'])->where('r.approved = 1'))) as $row) {
			$result[(int)$row['itemid']][] = $row;
		}
		return $result;
	}

	// The items an item follows on, with number and title; confirmed only.
	public function predecessors(int $itemId): array
	{
		$this->requirePermission('view');
		$select = $this->db->select()->from(['r' => 'itemrelation'], ['id'])
			->join(['i' => 'item'], 'i.id = r.itemid AND i.clientid = r.clientid AND i.deleted = 0', ['itemid' => 'i.id', 'sku' => 'i.sku', 'title' => 'i.title', 'lifecycle' => 'i.lifecycle'])
			->join(['t' => 'item'], 't.id = r.relateditemid AND t.clientid = r.clientid AND t.deleted = 0', [])
			->where('r.clientid = ?', $this->clientId())->where('r.deleted = 0')->where('r.relateditemid = ?', $itemId)
			->where('r.type = ?', 'successor')->where('r.approved = 1')->order(['i.sku', 'i.id']);
		return $this->db->fetchAll($select);
	}

	// Adds a relation, or brings back a removed one with the new values; it starts unconfirmed. Writes run in the
	// caller's transaction when there is one (an import), which then keeps the lock order tenant, then items.
	public function add(int $itemId, int $relatedId, string $type, string $validFrom = '', string $validUntil = '', string $note = ''): int
	{
		$this->requirePermission('edit');
		if($itemId <= 0 || $relatedId <= 0) throw new InvalidArgumentException('ITEMS_RELATION_INVALID');
		if($itemId === $relatedId) throw new DomainException('ITEMS_RELATION_SELF');
		['from' => $from, 'until' => $until, 'note' => $note] = self::validate($type, $validFrom, $validUntil, $note);
		return $this->transaction(function() use($itemId, $relatedId, $type, $from, $until, $note) {
			$items = $this->lockItems([$itemId, $relatedId]);
			if($type === 'successor') $this->checkSuccessor($items[$itemId], $items[$relatedId]);
			$key = ['clientid = ?' => $this->clientId(), 'itemid = ?' => $itemId, 'relateditemid = ?' => $relatedId, 'type = ?' => $type];
			$select = $this->db->select()->from('itemrelation', ['id', 'deleted']);
			foreach($key as $condition => $value) $select->where($condition, $value);
			$existing = $this->db->fetchRow($select->forUpdate());
			if($existing && !(int)$existing['deleted']) throw new DomainException('ITEMS_RELATION_EXISTS');
			$values = ['approved' => 0, 'approvedby' => null, 'approvedtime' => null, 'validfrom' => $from, 'validuntil' => $until, 'note' => $note, 'deleted' => 0,
				'modified' => date('Y-m-d H:i:s'), 'modifiedby' => $this->userId()];
			if($existing) {
				$this->db->update('itemrelation', $values, ['id = ?' => (int)$existing['id']]);
				$id = (int)$existing['id'];
			} else {
				$this->db->insert('itemrelation', $values + ['clientid' => $this->clientId(), 'itemid' => $itemId, 'relateditemid' => $relatedId, 'type' => $type,
					'ordering' => 0, 'created' => date('Y-m-d H:i:s'), 'createdby' => $this->userId(), 'modified' => null, 'modifiedby' => 0]);
				$id = (int)$this->db->lastInsertId();
			}
			return $id;
		});
	}

	// The checked values of a relation as add() stores them, without reading or writing: for an import preview, which
	// reports the same refusals as row errors before anything is written.
	public static function validate(string $type, string $validFrom, string $validUntil, string $note): array
	{
		if(!in_array($type, self::TYPES, true)) throw new InvalidArgumentException('ITEMS_RELATION_INVALID');
		[$from, $until] = self::period($validFrom, $validUntil);
		return ['from' => $from, 'until' => $until, 'note' => self::note($note)];
	}

	// The planned successor pairs [[itemId, successorId], ...] (keys kept) that a variant link or a circle would refuse,
	// checked against the stored successors and all planned pairs together, without writing. Items new in the planned
	// data may have negative placeholder ids: they have no parent and no stored relations.
	public function successorConflicts(array $pairs): array
	{
		$this->requirePermission('view');
		$planned = [];
		$ids = [];
		foreach($pairs as [$itemId, $successorId]) {
			$planned[(int)$itemId][] = (int)$successorId;
			array_push($ids, (int)$itemId, (int)$successorId);
		}
		$ids = array_values(array_unique(array_filter($ids, static fn($id) => $id > 0)));
		$parents = $ids ? array_map('intval', $this->db->fetchPairs($this->db->select()->from('item', ['id', 'parentid'])->where('id IN (?)', $ids)
			->where('clientid = ?', $this->clientId())->where('deleted = 0'))) : [];
		$conflicts = [];
		foreach($pairs as $key => [$itemId, $successorId]) {
			[$itemId, $successorId] = [(int)$itemId, (int)$successorId];
			if(($parents[$successorId] ?? 0) === $itemId || ($parents[$itemId] ?? 0) === $successorId) $conflicts[$key] = 'ITEMS_RELATION_VARIANT';
			elseif($this->reaches($successorId, $itemId, $planned)) $conflicts[$key] = 'ITEMS_RELATION_CIRCLE';
		}
		return $conflicts;
	}

	// Changes the period, note and order of a relation. A changed period withdraws a confirmation, since it was given for
	// the old period; note and order keep it. Type and items never change: remove the relation and add a new one.
	public function update(int $relationId, string $validFrom, string $validUntil, string $note, int $ordering): void
	{
		$this->requirePermission('edit');
		[$from, $until] = self::period($validFrom, $validUntil);
		$note = self::note($note);
		if($ordering < 0) throw new InvalidArgumentException('ITEMS_RELATION_INVALID');
		$this->transaction(function() use($relationId, $from, $until, $note, $ordering) {
			$relation = $this->relation($relationId);
			$this->lockItems([(int)$relation['itemid'], (int)$relation['relateditemid']]);
			$relation = $this->relation($relationId);
			$values = ['validfrom' => $from, 'validuntil' => $until, 'note' => $note, 'ordering' => $ordering, 'modified' => date('Y-m-d H:i:s'), 'modifiedby' => $this->userId()];
			if($from !== $relation['validfrom'] || $until !== $relation['validuntil']) $values += ['approved' => 0, 'approvedby' => null, 'approvedtime' => null];
			$this->db->update('itemrelation', $values, ['id = ?' => $relationId]);
		});
	}

	// Confirms a successor or replacement, or withdraws the confirmation.
	public function confirm(int $relationId, bool $approved): void
	{
		$this->requirePermission('edit');
		$relation = $this->relation($relationId);
		if(!in_array($relation['type'], self::CONFIRMED, true)) throw new DomainException('ITEMS_RELATION_NO_CONFIRMATION');
		$this->db->update('itemrelation', ['approved' => (int)$approved, 'approvedby' => $approved ? $this->userId() : null, 'approvedtime' => $approved ? date('Y-m-d H:i:s') : null,
			'modified' => date('Y-m-d H:i:s'), 'modifiedby' => $this->userId()], ['id = ?' => $relationId]);
	}

	public function remove(int $relationId): void
	{
		$this->requirePermission('edit');
		$this->relation($relationId);
		$this->db->update('itemrelation', ['deleted' => 1, 'approved' => 0, 'approvedby' => null, 'approvedtime' => null, 'modified' => date('Y-m-d H:i:s'), 'modifiedby' => $this->userId()], ['id = ?' => $relationId]);
	}

	// The relation's item, so callers can refresh its page.
	public function itemOf(int $relationId): int
	{
		$this->requireRegistryClient();
		return (int)$this->relation($relationId)['itemid'];
	}

	// A relation of the tenant whose items both still exist.
	private function relation(int $relationId): array
	{
		$row = $relationId > 0 ? $this->db->fetchRow($this->select()->where('r.id = ?', $relationId)) : false;
		if(!$row) throw new DomainException('ITEMS_RELATION_NOT_FOUND');
		return $row;
	}

	// Relations of the tenant whose two items exist; ordered by type, own order, number.
	private function select(): Zend_Db_Select
	{
		return $this->db->select()->from(['r' => 'itemrelation'], ['id', 'itemid', 'relateditemid', 'type', 'approved', 'approvedby', 'approvedtime', 'validfrom', 'validuntil', 'note'])
			->join(['i' => 'item'], 'i.id = r.itemid AND i.clientid = r.clientid AND i.deleted = 0', [])
			->join(['t' => 'item'], 't.id = r.relateditemid AND t.clientid = r.clientid AND t.deleted = 0', ['sku' => 't.sku', 'title' => 't.title', 'lifecycle' => 't.lifecycle', 'parentid' => 't.parentid'])
			->where('r.clientid = ?', $this->clientId())->where('r.deleted = 0')
			->order(['r.type', 'r.ordering', 't.sku', 'r.id']);
	}

	private function current(Zend_Db_Select $select): Zend_Db_Select
	{
		$today = self::today();
		return $select->where('r.validfrom IS NULL OR r.validfrom <= ?', $today)->where('r.validuntil IS NULL OR r.validuntil >= ?', $today);
	}

	// Locks both items of the tenant; a missing or removed item refuses the relation.
	private function lockItems(array $ids): array
	{
		$rows = $this->db->fetchAssoc($this->db->select()->from('item', ['id', 'parentid'])->where('id IN (?)', $ids)
			->where('clientid = ?', $this->clientId())->where('deleted = 0')->order('id')->forUpdate());
		if(count($rows) !== count(array_unique($ids))) throw new DomainException('ITEMS_RELATION_ITEM_MISSING');
		return $rows;
	}

	// A successor is never a variant of the item or the item it varies, and the successor chain never closes a circle.
	private function checkSuccessor(array $item, array $successor): void
	{
		$itemId = (int)$item['id'];
		$successorId = (int)$successor['id'];
		if((int)$successor['parentid'] === $itemId || (int)$item['parentid'] === $successorId) throw new DomainException('ITEMS_RELATION_VARIANT');
		if($this->reaches($successorId, $itemId)) throw new DomainException('ITEMS_RELATION_CIRCLE');
	}

	// Whether the successor chain from $from, stored or in $planned (itemId => successor ids), arrives at $to.
	private function reaches(int $from, int $to, array $planned = []): bool
	{
		$seen = [];
		for($next = [$from]; $next; $next = array_values(array_diff(array_unique($found), $seen))) {
			if(in_array($to, $next, true)) return true;
			$seen = array_merge($seen, $next);
			$found = array_merge([], ...array_map(static fn($id) => $planned[$id] ?? [], $next));
			$stored = array_filter($next, static fn($id) => $id > 0);
			if($stored) $found = array_merge($found, array_map('intval', $this->db->fetchCol($this->db->select()->from('itemrelation', ['relateditemid'])
				->where('clientid = ?', $this->clientId())->where('deleted = 0')->where('type = ?', 'successor')->where('itemid IN (?)', $stored))));
		}
		return false;
	}

	// Locking the tenant's row first serialises relation writes under any isolation level, so two at once cannot close a
	// circle; the order is tenant, then items, as in deleting items (Application_Model_DbTable_Tag::lockCatalog). Inside a
	// caller's transaction the work joins it, and the caller commits or rolls back.
	private function transaction(callable $work)
	{
		$own = !$this->db->getConnection()->inTransaction();
		if($own) $this->db->beginTransaction();
		try {
			$this->db->fetchOne($this->db->select()->from('client', ['id'])->where('id = ?', $this->clientId())->forUpdate());
			$result = $work();
			if($own) $this->db->commit();
			return $result;
		} catch(Throwable $e) {
			if($own) $this->db->rollBack();
			throw $e;
		}
	}

	private static function period(string $validFrom, string $validUntil): array
	{
		$from = self::date($validFrom);
		$until = self::date($validUntil);
		if($from !== null && $until !== null && $from > $until) throw new DomainException('ITEMS_RELATION_PERIOD');
		return [$from, $until];
	}

	private static function note(string $note): string
	{
		$note = trim($note);
		if(mb_strlen($note) > self::NOTE_LENGTH) throw new DomainException('ITEMS_RELATION_NOTE_LONG');
		return $note;
	}

	private static function date(string $value): ?string
	{
		$value = trim($value);
		if($value === '') return null;
		foreach(['!Y-m-d', '!d.m.Y'] as $format) {
			$date = DateTime::createFromFormat($format, $value);
			if($date && $date->format(substr($format, 1)) === $value) return $date->format('Y-m-d');
		}
		throw new DomainException('ITEMS_RELATION_DATE_INVALID');
	}

	private function clientId(): int
	{
		return $this->explicitClient ?? (int)$this->itemDb->getClientId();
	}

	private function requireRegistryClient(): void
	{
		if($this->explicitClient !== null) throw new LogicException('An item relation reader for a given tenant only reads related ids');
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
