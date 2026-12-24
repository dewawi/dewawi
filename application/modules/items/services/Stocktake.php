<?php

/**
 * Stocktake on the stock ledger: per warehouse at a cut-off date the expected stock of each item, and the differences
 * of the counted quantities booked as ledger entries with reason inventory.
 *
 * The expected stock is the current stock of the warehouse less the bookings dated after the cut-off, so it matches the
 * stock pages; the cut-off of today is now, of an earlier day its end. Items appear when stock is kept for them or the
 * warehouse holds a stock row for them.
 */
class Items_Service_Stocktake
{
	public const LIMIT = 500;

	protected Zend_Db_Adapter_Abstract $db;
	protected int $clientId;

	public function __construct()
	{
		$itemDb = new Items_Model_DbTable_Item();
		$this->db = $itemDb->getAdapter();
		$this->clientId = $itemDb->getClientId();
	}

	public function warehouse(int $warehouseId): ?array
	{
		return $warehouseId > 0 ? (new Application_Model_DbTable_Warehouse())->setClientId($this->clientId)->getById($warehouseId) : null;
	}

	// The cut-off as booking date: now for today, the end of an earlier day; null for an invalid or future date.
	public function cutoff(string $date): ?string
	{
		$day = DateTime::createFromFormat('!Y-m-d', $date);
		if(!$day || $day->format('Y-m-d') !== $date || $date > date('Y-m-d')) return null;

		return $date === date('Y-m-d') ? date('Y-m-d H:i:s') : $date . ' 23:59:59';
	}

	/**
	 * The count list: ['rows' => [itemid, sku, title, expected], 'more' => bool], by SKU, at most LIMIT rows. Filters:
	 * categoryids (the category with its subcategories) and keyword (SKU or title).
	 */
	public function rows(int $warehouseId, string $cutoff, array $filters = []): array
	{
		$select = $this->db->select()
			->from(['i' => 'item'], ['itemid' => 'id', 'sku', 'title'])
			->joinLeft(['s' => 'itemstock'], 's.itemid = i.id AND s.clientid = i.clientid AND s.deleted = 0 AND s.warehouseid = ' . $warehouseId, [])
			->where('i.clientid = ?', $this->clientId)
			->where('i.deleted = 0')
			->where('(i.inventory = 1 OR s.id IS NOT NULL)')
			->order(['i.sku ASC', 'i.id ASC'])
			->limit(self::LIMIT + 1);
		if(!empty($filters['categoryids'])) $select->where('i.catid IN (?)', array_map('intval', $filters['categoryids']));
		$keyword = trim((string)($filters['keyword'] ?? ''));
		if($keyword !== '') {
			$like = '%' . addcslashes($keyword, '%_\\') . '%';
			$select->where('(i.sku LIKE ? OR i.title LIKE ?)', $like);
		}
		$rows = $this->db->fetchAll($select);
		$more = count($rows) > self::LIMIT;
		$rows = array_slice($rows, 0, self::LIMIT);
		$expected = $this->expected(array_map(static fn($row) => (int)$row['itemid'], $rows), $warehouseId, $cutoff);
		foreach($rows as &$row) {
			$row['itemid'] = (int)$row['itemid'];
			$row['expected'] = $expected[$row['itemid']];
		}

		return ['rows' => $rows, 'more' => $more];
	}

	// The category with its subcategories, of the item categories of the tenant; none for an unknown one.
	public function categoryIds(int $categoryId): array
	{
		$categories = $categoryId > 0 ? (new Application_Model_DbTable_Category())->getCategories('item') : [];
		if(!isset($categories[$categoryId])) return [];
		$byParent = Application_Model_DbTable_Category::groupByParent($categories);
		$ids = $pending = [$categoryId];
		while($pending) foreach(array_keys($byParent[array_shift($pending)] ?? []) as $id) $ids[] = $pending[] = (int)$id;

		return $ids;
	}

	// SKU and title per item id of the tenant.
	public function items(array $itemIds): array
	{
		$itemIds = array_values(array_filter(array_map('intval', $itemIds)));
		return $itemIds ? $this->db->fetchAssoc($this->db->select()->from('item', ['id', 'sku', 'title'])->where('clientid = ?', $this->clientId)
			->where('deleted = 0')->where('id IN (?)', $itemIds)->order('sku ASC')) : [];
	}

	// Expected stock per item id at the cut-off (see the class).
	public function expected(array $itemIds, int $warehouseId, string $cutoff): array
	{
		$itemIds = array_values(array_unique(array_filter(array_map('intval', $itemIds))));
		if(!$itemIds) return [];
		$stock = $this->db->fetchPairs($this->db->select()->from('itemstock', ['itemid', 'quantity'])
			->where('clientid = ?', $this->clientId)->where('deleted = 0')->where('warehouseid = ?', $warehouseId)->where('itemid IN (?)', $itemIds));
		$later = $this->db->fetchPairs($this->db->select()
			->from('ledger', ['itemid', 'quantity' => new Zend_Db_Expr("SUM(CASE WHEN type = 'outflow' THEN -quantity ELSE quantity END)")])
			->where('clientid = ?', $this->clientId)->where('deleted = 0')->where('warehouseid = ?', $warehouseId)
			->where('itemid IN (?)', $itemIds)->where('ledgerdate > ?', $cutoff)->group('itemid'));
		$expected = [];
		foreach($itemIds as $id) $expected[$id] = round((float)($stock[$id] ?? 0) - (float)($later[$id] ?? 0), 4);

		return $expected;
	}

	// Stocktake entries already booked for the warehouse on the day of the cut-off.
	public function booked(int $warehouseId, string $cutoff): int
	{
		$day = substr($cutoff, 0, 10);
		return (int)$this->db->fetchOne($this->db->select()->from('ledger', [new Zend_Db_Expr('COUNT(*)')])
			->where('clientid = ?', $this->clientId)->where('deleted = 0')->where('warehouseid = ?', $warehouseId)->where('reason = ?', 'inventory')
			->where('ledgerdate >= ?', $day . ' 00:00:00')->where('ledgerdate <= ?', $day . ' 23:59:59'));
	}

	/**
	 * Books counted - expected per item of $counts (item id => counted quantity) as inventory entries at $cutoff, in the
	 * caller's transaction, under the stock row lock of each item. $seen holds the expected stock the user confirmed; when one
	 * differs now, nothing is booked and Items_Service_StockError ITEMS_STOCKTAKE_CHANGED names the items. Returns the
	 * number of entries booked; a difference of zero books nothing.
	 */
	public function book(int $warehouseId, string $cutoff, array $counts, array $seen, string $comment): int
	{
		$stockDb = new Items_Model_DbTable_Itemstock();
		ksort($counts);
		foreach(array_keys($counts) as $itemId) $stockDb->lockPlanningScope((int)$itemId, $warehouseId);
		$expected = $this->expected(array_keys($counts), $warehouseId, $cutoff);
		$items = $this->items(array_keys($counts));
		$changed = [];
		foreach($counts as $itemId => $counted) {
			if(!isset($items[$itemId])) throw new Items_Service_StockError('MESSAGES_ITEM_NOT_FOUND');
			if(!isset($seen[$itemId]) || abs($expected[$itemId] - (float)$seen[$itemId]) >= 0.00005) $changed[] = (string)$items[$itemId]['sku'];
		}
		if($changed) throw new Items_Service_StockError('ITEMS_STOCKTAKE_CHANGED', [implode(', ', $changed)]);

		$ledgerDb = new Items_Model_DbTable_Ledger();
		$stock = new Items_Service_Stock();
		$booked = 0;
		foreach($counts as $itemId => $counted) {
			$difference = round($counted - $expected[$itemId], 4);
			if($difference == 0) continue;
			$id = $ledgerDb->create(['itemid' => $itemId, 'warehouseid' => $warehouseId, 'type' => $difference > 0 ? 'inflow' : 'outflow', 'reason' => 'inventory',
				'quantity' => abs($difference), 'ledgerdate' => $cutoff, 'comment' => $comment]);
			$stock->apply($ledgerDb->getById($id));
			$booked++;
		}

		return $booked;
	}
}
