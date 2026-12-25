<?php

// The items of a list selection or of all matches of the item list filter, for bulk changes and exports. The filter is the
// one of the item list (same filters, categories with their subcategories), in the tenant that owns items. Reading never
// locks; writers lock the resolved ids inside their own transaction.
class Items_Service_ItemSelection extends DEEC_List_Query
{
	public const LOCK_LIMIT = 1000;

	/**
	 * $scope: ['ids' => [item ids]] or ['filter' => parameters of the item list toolbar]. With $variants the variants of the
	 * items found are added. Returns ['ids' => ascending ids, 'total' => all matches, 'limited' => total > $limit]; a limited
	 * selection returns no ids, so that nobody works on a part without noticing. Unlike the list, a category or series
	 * the tenant does not have (deleted, inactive or foreign) selects nothing instead of everything.
	 */
	public function resolve(array $scope, int $limit, bool $variants = false): array
	{
		$this->requirePermission('view');
		if($limit <= 0) throw new InvalidArgumentException('Invalid item selection limit');
		$config = self::config();
		$clientId = $this->getClientId($config);
		$db = (new Items_Model_DbTable_Item())->getAdapter();
		$select = $db->select()->distinct()->from(['i' => 'item'], ['id']);
		if(array_keys($scope) === ['ids']) {
			$ids = self::ids((array)$scope['ids']);
			if(!$ids) return ['ids' => [], 'total' => 0, 'limited' => false];
			if(count($ids) > $limit) return ['ids' => [], 'total' => count($ids), 'limited' => true];
			$select->where('i.id IN (?)', $ids)->where('i.clientid = ?', $clientId)->where('i.deleted = 0');
		} elseif(array_keys($scope) === ['filter'] && is_array($scope['filter'])) {
			$this->applyListFilter($select, $scope['filter']);
		} else {
			throw new InvalidArgumentException('Invalid item selection');
		}
		if($variants) {
			$select = $db->select()->from(['s' => 'item'], ['id'])->where('s.clientid = ?', $clientId)->where('s.deleted = 0')
				->where('(s.id IN (' . $select . ') OR s.parentid IN (' . $select . '))');
		}
		$total = (int)$db->fetchOne($db->select()->from(['m' => $select], [new Zend_Db_Expr('COUNT(*)')]));
		if($total > $limit) return ['ids' => [], 'total' => $total, 'limited' => true];
		$ids = array_map('intval', $db->fetchCol($db->select()->from(['m' => $select], ['id'])->order('m.id ASC')));
		return ['ids' => $ids, 'total' => $total, 'limited' => false];
	}

	// Locks the items for a writer inside its transaction, in id order; returns the ids that still exist in the tenant.
	public function lock(array $ids): array
	{
		$this->requirePermission('edit');
		$ids = self::ids($ids);
		if(!$ids) return [];
		if(count($ids) > self::LOCK_LIMIT) throw new InvalidArgumentException('Too many items to lock at once');
		$db = (new Items_Model_DbTable_Item())->getAdapter();
		if(!$db->getConnection()->inTransaction()) throw new LogicException('Lock the item selection inside a transaction');
		$select = $db->select()->from('item', ['id'])->where('clientid = ?', $this->getClientId(self::config()))->where('deleted = 0')
			->where('id IN (?)', $ids)->order('id ASC')->forUpdate();
		return array_map('intval', $db->fetchCol($select));
	}

	// The item list filter as the toolbar sends it: scalar values only.
	protected function applyListFilter(Zend_Db_Select $select, array $filter): void
	{
		foreach($filter as $value) if($value !== null && !is_scalar($value)) throw new InvalidArgumentException('Invalid item selection');
		$this->applyFilters($select, $this->normalizeParams($filter), [], self::config());
	}

	// A category or series the owner does not have restricts the list to nothing here, never to everything.
	protected function applyCategoryFilter($select, $catid, array $categories, array $filter, array $config): void
	{
		if((string)$catid !== '0') {
			$categoryDb = new Application_Model_DbTable_Category();
			$categoryDb->setClientId($this->getClientId($config));
			$categories = $categoryDb->getCategories((string)$filter['categoryType']);
			if(!isset($categories[$catid])) {
				$select->where('1 = 0');
				return;
			}
		}
		parent::applyCategoryFilter($select, $catid, $categories, $filter, $config);
	}

	// Positive unique ids; a non-scalar entry would read as 1 and is refused.
	private static function ids(array $ids): array
	{
		foreach($ids as $id) if(!is_scalar($id)) throw new InvalidArgumentException('Invalid item selection');
		return array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id) => $id > 0)));
	}

	// The item list configuration, independent of the page that asks: tenant and tags of the items module.
	protected static function config(): array
	{
		return ['clientModule' => 'items', 'module' => 'items', 'controller' => 'item'] + Items_Model_Entity_Item::listConfig();
	}

	protected function requirePermission(string $action): void
	{
		if(!(new DEEC_Permission((array)Zend_Registry::get('User')))->hasActionPermission('items', 'item', $action)) throw new InvalidArgumentException('MESSAGES_ACCESS_DENIED');
	}
}
