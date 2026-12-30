<?php

class Shops_Model_DbTable_Slug extends DEEC_Model_DbTable_SiteEntity
{
	protected $_name = 'slug';
	protected $_pathCache = [];
	protected $_slugCache = null;
	// Whether items are public, read in batches by preloadPublicItems(); items not read there are checked one by one.
	protected $_publicItems = [];

	public function preloadPaths(): void
	{
		if ($this->_slugCache !== null) {
			return;
		}

		$this->_slugCache = [];

		foreach ($this->getSlugs() as $row) {
			$item = $row->toArray();
			$key = (string)$item['controller'] . ':' . (int)$item['entityid'];

			if (!isset($this->_slugCache[$key])) {
				$this->_slugCache[$key] = $item;
			}
		}
	}

	// The public state of many items at once, for loops such as the product feed: the same rule as isPublicEntity() (a public
	// item in a public shop category), read with two queries per batch (Shops_Service_ProductProperties::BATCH).
	public function preloadPublicItems(array $ids): void
	{
		$itemDb = new Shops_Model_DbTable_Item();
		$categoryDb = new Shops_Model_DbTable_Category();
		foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), Shops_Service_ProductProperties::BATCH) as $batch) {
			$categories = $itemDb->getPublicCategoryIds($batch);
			$public = array_flip($categoryDb->getCategoryIds(array_values(array_unique($categories))));
			foreach ($batch as $id) $this->_publicItems[$id] = isset($categories[$id], $public[$categories[$id]]);
		}
	}

	public function getEntitySlug(string $controller, int $entityId): ?array
	{
		if ($this->_slugCache !== null) {
			return $this->_slugCache[$controller . ':' . $entityId] ?? null;
		}

		$row = $this->fetchRow(
			$this->getPublicSelect()
				->where('module = ?', 'shops')
				->where('controller = ?', $controller)
				->where('entityid = ?', $entityId)
				->order('id ASC')
				->limit(1)
		);

		return $row ? $row->toArray() : null;
	}

	public function getPath(string $controller, int $entityId): ?string
	{
		$key = $controller . ':' . $entityId;

		if (array_key_exists($key, $this->_pathCache)) {
			return $this->_pathCache[$key];
		}

		$item = $this->getEntitySlug($controller, $entityId);

		if (!$item) {
			return $this->_pathCache[$key] = null;
		}

		$slug = trim((string)$item['slug'], '/');

		if ($slug === '') {
			return $this->_pathCache[$key] = null;
		}

		$path = $slug;
		$visited = [$key => true];

		while (!empty($item['parentid'])) {
			$parentController = $item['controller'] === 'item' ? 'category' : $item['controller'];
			$parentKey = $parentController . ':' . (int)$item['parentid'];

			if (isset($visited[$parentKey])) {
				return $this->_pathCache[$key] = null;
			}

			$visited[$parentKey] = true;
			$parent = $this->getEntitySlug($parentController, (int)$item['parentid']);

			if (!$parent) {
				return $this->_pathCache[$key] = null;
			}

			$parentSlug = trim((string)$parent['slug'], '/');

			if ($parentSlug === '') {
				return $this->_pathCache[$key] = null;
			}

			$item = $parent;
			$path = $parentSlug . '/' . $path;
		}

		return $this->_pathCache[$key] = $path;
	}

	public function getPublicPath(string $controller, int $entityId): ?string
	{
		if (!$this->isPublicEntity($controller, $entityId)) {
			return null;
		}

		return $this->getPath($controller, $entityId);
	}

	public function resolvePath(string $path): ?array
	{
		$path = trim($path, '/');

		if ($path === '') {
			return null;
		}

		$segments = explode('/', $path);
		$slug = (string)end($segments);

		if ($slug === '') {
			return null;
		}

		$rows = $this->fetchAll(
			$this->getPublicSelect()
				->where('module = ?', 'shops')
				->where('slug = ?', $slug)
				->order('id ASC')
		);
		$fullPathRows = [];
		if (str_contains($path, '/')) {
			$fullPathRows = $this->fetchAll(
				$this->getPublicSelect()
					->where('module = ?', 'shops')
					->where('controller = ?', 'inquiry')
					->where('parentid = ?', 0)
					->where('slug = ?', $path)
					->order('id ASC')
			);
		}

		$found = [];
		$candidates = [];
		foreach ([$rows, $fullPathRows] as $candidateRows) {
			foreach ($candidateRows as $row) {
				$candidates[(int)$row->id] = $row;
			}
		}

		foreach ($candidates as $row) {
			$item = $row->toArray();

			if (empty($item['controller']) || empty($item['entityid'])) {
				continue;
			}

			$public = $this->getPublicPath((string)$item['controller'], (int)$item['entityid']) === $path;
			if (!$public && !$this->isEndedItemPath((string)$item['controller'], (int)$item['entityid'], $path)) {
				continue;
			}

			// A public entity always wins over an ended item at the same address; two of the same rank stay ambiguous.
			$rank = $public ? 'public' : 'ended';
			$found[$rank] = isset($found[$rank]) ? false : $item;
		}

		return ($found['public'] ?? $found['ended'] ?? null) ?: null;
	}

	public function getSlugs(): Zend_Db_Table_Rowset_Abstract
	{
		return $this->fetchAll(
			$this->getPublicSelect()->order('id ASC')
		);
	}

	// An ended item keeps its address, as archive page or as "gone" (410), even under a deactivated category; it never
	// gets a public path, so no link, list, sitemap, feed or search shows it.
	protected function isEndedItemPath(string $controller, int $entityId, string $path): bool
	{
		return $controller === 'item' && (new Shops_Model_DbTable_Item())->getEndedItem($entityId) !== null && $this->getPath('item', $entityId) === $path;
	}

	protected function isPublicEntity(string $controller, int $entityId): bool
	{
		switch ($controller) {
			case 'page':
				$page = (new Shops_Model_DbTable_Page())->getPage($entityId);
				return (bool)$page && (string)($page['type'] ?? '') !== 'home';
			case 'category':
				return (bool)(new Shops_Model_DbTable_Category())->getCategory($entityId);
			case 'item':
				if (array_key_exists($entityId, $this->_publicItems)) return $this->_publicItems[$entityId];
				$item = (new Shops_Model_DbTable_Item())->getPublicById($entityId);
				return (bool)$item && (bool)(new Shops_Model_DbTable_Category())->getCategory((int)$item['shopcatid']);
			case 'tag':
				return (bool)(new Shops_Model_DbTable_Tag())->getTag($entityId);
			case 'inquiry':
				return (bool)(new Shops_Model_DbTable_Inquiryform())->getInquiryform($entityId);
		}

		return false;
	}
}
