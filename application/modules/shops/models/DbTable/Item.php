<?php

class Shops_Model_DbTable_Item extends DEEC_Model_DbTable_SiteEntity
{
	protected $_name = 'item';
	public const PER_PAGE = 25;
	public const INQUIRY_SCAN_LIMIT = 200;
	public const INQUIRY_VARIANT_LIMIT = 100;
	// The condition a website states for all its products in the product feed (shop.feedcondition); NULL states none.
	public const FEED_CONDITIONS = ['new', 'refurbished', 'used'];
	public const SCHEMA_CONDITIONS = ['new' => 'https://schema.org/NewCondition', 'refurbished' => 'https://schema.org/RefurbishedCondition', 'used' => 'https://schema.org/UsedCondition'];

	// The known condition a website states for its products, for feed and structured data alike; otherwise none.
	public static function condition(array $shop): ?string
	{
		return in_array($shop['feedcondition'] ?? null, self::FEED_CONDITIONS, true) ? $shop['feedcondition'] : null;
	}

	// Availability of published items as search engines read it: Items_Service_StockPlanning::publicAvailability() for the
	// tenant that owns the website's items (the sales block included), mapped to the Google feed and schema.org values. Items
	// without stock management have no entry and no availability is stated. Only pass IDs read through the public select.
	public const AVAILABILITY = ['in_stock' => 'https://schema.org/InStock', 'backorder' => 'https://schema.org/BackOrder', 'out_of_stock' => 'https://schema.org/OutOfStock'];

	public function getAvailability(array $publicIds): array
	{
		return (new Items_Service_StockPlanning($this->getClientId()))->publicAvailability($publicIds);
	}

	protected function getPublicSelect(): Zend_Db_Table_Select
	{
		return Items_Service_Publication::apply(parent::getPublicSelect());
	}

	// Brand and series names of public items: only the tenant's own brands and its active series, never the manufacturer.
	public function getLabels(array $items): array
	{
		$db = $this->getAdapter();
		$ids = static fn(string $field): array => array_values(array_unique(array_filter(array_map(static fn($item): int => (int)($item[$field] ?? 0), $items))));
		$brands = $ids('brandid') ? $db->fetchPairs($db->select()->from('brand', ['id', 'name'])->where('clientid = ?', $this->getClientId())
			->where('deleted = ?', 0)->where('id IN (?)', $ids('brandid'))) : [];
		$series = $ids('seriesid') ? $db->fetchPairs($db->select()->from('category', ['id', 'title'])->where('clientid = ?', $this->getClientId())
			->where('type = ?', 'series')->where('activated = ?', 1)->where('deleted = ?', 0)->where('id IN (?)', $ids('seriesid'))) : [];
		$labels = [];
		foreach ($items as $item) {
			$labels[(int)$item['id']] = ['brand' => trim((string)($brands[(int)($item['brandid'] ?? 0)] ?? '')), 'series' => trim((string)($series[(int)($item['seriesid'] ?? 0)] ?? ''))];
		}
		return $labels;
	}

	// The shop category of each public item among the given IDs, keyed by ID.
	public function getPublicCategoryIds(array $ids): array
	{
		if (!$ids) return [];
		return array_map('intval', $this->getAdapter()->fetchPairs($this->getPublicSelect()->from($this->_name, ['id', 'shopcatid'])->where('id IN (?)', $ids)));
	}

	public function getInquiryBases(array $ids): array
	{
		if(!$ids) return [];
		return $this->fetchAll($this->getPublicSelect()->where('id IN (?)', $ids)
			->where('(parentid IS NULL OR parentid = 0)')->order('id ASC'))->toArray();
	}

	public function getInquiryVariants(int $parentId): array
	{
		return $this->fetchAll($this->getPublicSelect()->where('parentid = ?', $parentId)
			->order('id ASC')->limit(self::INQUIRY_VARIANT_LIMIT + 1))->toArray();
	}

	public function getInquiryItems(array $categoryIds): array
	{
		if(!$categoryIds) return [];
		$select = $this->getPublicSelect()->from($this->_name, ['id', 'sku', 'title', 'shoptitle', 'shopcatid'])
			->where('shopcatid IN (?)', $categoryIds)
			->where("sku IS NOT NULL AND TRIM(sku) <> ''")
			->order('sku ASC')->order('id ASC')->limit(self::INQUIRY_SCAN_LIMIT + 1);
		return $this->fetchAll($select)->toArray();
	}

	public function hasPublicDownload(string $filename): bool
	{
		$media = $this->getAdapter()->select()->from('media', ['parentid'])
			->where('clientid = ?', $this->getClientId())->where('module = ?', 'items')->where('controller = ?', 'item')
			->where('type = ?', 'download')->where('url = ?', $filename)->where('deleted = ?', 0);
		return (bool)$this->fetchRow($this->getPublicSelect()->where('id IN (?)', $media)->limit(1));
	}

	// Website texts in the website's language (Items_Service_ItemText) for items read through the public select.
	public function localize(array $items): array
	{
		return (new Items_Service_ItemText($this->getClientId(), $this->getAdapter()))->overlay($items, (string)$this->_siteContext->getLanguage(), $this->getSiteId());
	}

	public function getItem(int $id): ?array
	{
		$item = $this->getPublicById($id);
		return $item ? $this->localize([$item])[0] : null;
	}

	// The public items of the given IDs with their website texts, keyed by ID.
	public function getItemsById(array $ids): array
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
		if (!$ids) return [];
		return array_column($this->localize($this->fetchAll($this->getPublicSelect()->where('id IN (?)', $ids))->toArray()), null, 'id');
	}

	// An ended item of this website, whether or not released as archive page (Items_Service_Publication::isArchivePublic).
	public function getEndedItem(int $id): ?array
	{
		$row = $this->fetchRow(parent::getPublicSelect()->where('id = ?', $id)
			->where('lifecycle IN (?)', Items_Service_Publication::ENDED_LIFECYCLES)->limit(1));
		return $row ? $this->localize([$row->toArray()])[0] : null;
	}

	public function getCartItem(int $id): ?array
	{
		$row = $this->fetchRow($this->getPublicSelect()->where('id = ?', $id)->limit(1));
		if (!$row) return null;
		$item = $row->toArray();
		$item['uom'] = !empty($item['uomid']) ? $this->getAdapter()->fetchOne($this->getAdapter()->select()
			->from('uom', ['title'])->where('id = ?', (int)$item['uomid'])->where('clientid = ?', $this->getClientId())->where('deleted = ?', 0)) : null;
		return $item;
	}

	public function getInquiryItemForUpdate(int $id, string $lock = ' FOR UPDATE'): ?array
	{
		return $this->getAdapter()->fetchRow($this->getPublicSelect()->where('id = ?', $id)->limit(1)->assemble().$lock) ?: null;
	}

	public function getItemBySku(string $sku): ?array
	{
		$row = $this->fetchRow(
			$this->getPublicSelect()
				->where('sku = ?', $sku)
				->limit(1)
		);

		return $row ? $row->toArray() : null;
	}

	public function getItems(): Zend_Db_Table_Rowset_Abstract
	{
		return $this->localizedRowset($this->fetchAll($this->getPublicSelect()->order('id ASC')));
	}

	public function getItemsByCategory(int $categoryId, array $params = []): Zend_Db_Table_Rowset_Abstract
	{
		$order = $params['order'] ?? 'modified';
		$sort = strtoupper((string)($params['sort'] ?? 'DESC'));

		if (!in_array($order, ['modified', 'created', 'title'], true)) {
			$order = 'modified';
		}

		if (!in_array($sort, ['ASC', 'DESC'], true)) {
			$sort = 'DESC';
		}

		$select = $this->getPublicSelect()
			->where('shopcatid = ?', $categoryId)
			->order($order . ' ' . $sort)
			->order('id ' . $sort);
		// The items a technical filter left (Shops_Service_ProductFacets); an empty list leaves none.
		if (isset($params['ids'])) $select->where($params['ids'] ? $this->getAdapter()->quoteInto('id IN (?)', array_map('intval', $params['ids'])) : '1 = 0');

		$limit = (int)($params['limit'] ?? self::PER_PAGE);
		$offset = max(0, (int)($params['offset'] ?? 0));

		if ($limit > 0) {
			$select->limit($limit, $offset);
		}

		return $this->localizedRowset($this->fetchAll($select));
	}

	// Read-only rows with the website texts overlaid; they are never saved.
	private function localizedRowset(Zend_Db_Table_Rowset_Abstract $rows): Zend_Db_Table_Rowset_Abstract
	{
		return new $this->_rowsetClass(['table' => $this, 'data' => $this->localize($rows->toArray()), 'rowClass' => $this->getRowClass(), 'stored' => true, 'readOnly' => true]);
	}

	// Categories that hold at least one public item of the website.
	public function getCategoryIds(): array
	{
		$select = $this->getPublicSelect()->from($this->_name, ['shopcatid'])->distinct();
		return array_map('intval', $this->getAdapter()->fetchCol($select));
	}

	// The public items of a category, for its technical filters and comparison.
	public function getItemIdsByCategory(int $categoryId): array
	{
		return array_map('intval', $this->getAdapter()->fetchCol($this->getPublicSelect()->from($this->_name, ['id'])->where('shopcatid = ?', $categoryId)->order('id')));
	}

	public function countItemsByCategory(int $categoryId): int
	{
		$select = $this->getPublicSelect()
			->from($this->_name, ['count' => new Zend_Db_Expr('COUNT(*)')])
			->where('shopcatid = ?', $categoryId);

		return (int)$this->getAdapter()->fetchOne($select);
	}

	public static function getPageCount(int $total): int
	{
		return max(1, (int)ceil(max(0, $total) / self::PER_PAGE));
	}

	public static function normalizePage($page, int $total): int
	{
		if (!is_scalar($page)) return 1;

		$page = filter_var($page, FILTER_VALIDATE_INT, [
			'options' => ['default' => 1, 'min_range' => 1],
		]);

		return min((int)$page, self::getPageCount($total));
	}
}
