<?php

class DEEC_List_Query
{
	protected array $appliedParams = [];

	public function fetch(array $params, array $options, array $config): array
	{
		$params = $this->normalizeParams($params);

		$result = $this->fetchResult($params, $options, $config);

		if ($this->shouldExpandStateSearch($params, $config, $result['records'])) {
			$params['states'] = $this->getExpandedSearchStates($config);
			$result = $this->fetchResult($params, $options, $config);
		}

		$this->appliedParams = $params;

		return [
			$result['items'],
			$result['records'],
		];
	}

	public function getAppliedParams(): array
	{
		return $this->appliedParams;
	}

	public function sum(array $params, array $options, array $config, Zend_Db_Expr $expression): float
	{
		$params = $this->normalizeParams($params);

		$tableClass = $config['tableClass'];
		$dbTable = new $tableClass();
		$db = $dbTable->getAdapter();

		$select = $this->buildBaseSelect($dbTable, $config, true);
		$select->reset(Zend_Db_Select::COLUMNS);
		$select->columns([
			'aggregate_value' => new Zend_Db_Expr(
				'MAX(' . (string)$expression . ')'
			),
		]);

		$this->applyFilters($select, $params, $options, $config);
		$this->applyGrouping($select, $config);

		$sumSelect = $db->select()
			->from(
				['filtered_values' => $select],
				[
					'total' => new Zend_Db_Expr(
						'COALESCE(SUM(filtered_values.aggregate_value), 0)'
					),
				]
			);

		return (float)$db->fetchOne($sumSelect);
	}

	public function sumBy(
		array $params,
		array $options,
		array $config,
		Zend_Db_Expr $expression,
		string $groupColumn
	): array {
		if(!preg_match('/^[a-zA-Z0-9_.]+$/D', $groupColumn)) {
			throw new InvalidArgumentException('Invalid summary group column.');
		}

		$params = $this->normalizeParams($params);

		$tableClass = $config['tableClass'];
		$dbTable = new $tableClass();
		$db = $dbTable->getAdapter();

		$select = $this->buildBaseSelect($dbTable, $config, true);
		$select->reset(Zend_Db_Select::COLUMNS);
		$select->columns([
			'aggregate_value' => new Zend_Db_Expr(
				'MAX(' . (string)$expression . ')'
			),
			'aggregate_group' => new Zend_Db_Expr(
				'MAX(' . $groupColumn . ')'
			),
		]);

		$this->applyFilters($select, $params, $options, $config);
		$this->applyGrouping($select, $config);

		$sumSelect = $db->select()
			->from(
				['filtered_values' => $select],
				[
					'aggregate_group',
					'total' => new Zend_Db_Expr(
						'COALESCE(SUM(filtered_values.aggregate_value), 0)'
					),
				]
			)
			->group('filtered_values.aggregate_group');

		$values = [];

		foreach($db->fetchAll($sumSelect) as $row) {
			$group = trim((string)($row['aggregate_group'] ?? ''));
			$values[$group] = (float)($row['total'] ?? 0);
		}

		ksort($values);

		return $values;
	}

	protected function fetchResult(array $params, array $options, array $config): array
	{
		$tableClass = $config['tableClass'];
		$dbTable = new $tableClass();
		$db = $dbTable->getAdapter();

		$select = $this->buildBaseSelect($dbTable, $config, false);
		$countSelect = $this->buildBaseSelect($dbTable, $config, true);

		$this->applyFilters($select, $params, $options, $config);
		$this->applyFilters($countSelect, $params, $options, $config);

		$this->applyGrouping($select, $config);
		$this->applyGrouping($countSelect, $config);

		$records = $this->count($db, $countSelect, $config);

		$this->applyOrdering($select, $params, $config);
		$this->applyLimit($select, $params);

		$items = $dbTable->fetchAll($select);
		$items = $this->applyNormalizers($items, $config, $params);

		return [
			'items' => $items,
			'records' => $records,
		];
	}

	protected function normalizeParams(array $params): array
	{
		$params['_export'] = !empty($params['_export']);

		$params['page'] = isset($params['page']) ? (int)$params['page'] : 1;
		$params['limit'] = isset($params['limit']) ? (int)$params['limit'] : 25;
		$tagId = $params['tagid'] ?? 0;
		$params['tagid'] = $tagId === '' ? 0 : filter_var($tagId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
		if ($params['tagid'] === false) $params['tagid'] = -1;
		$params['role'] = isset($params['role']) ? trim((string)$params['role']) : 'all';

		if ($params['page'] <= 0) {
			$params['page'] = 1;
		}

		if ($params['_export']) {
			$params['limit'] = 0;
			$params['offset'] = 0;
		} else {
			if ($params['limit'] <= 0) {
				$params['limit'] = 25;
			}

			if ($params['limit'] > 100) {
				$params['limit'] = 100;
			}

			$params['offset'] = isset($params['offset'])
				? (int)$params['offset']
				: (($params['page'] - 1) * $params['limit']);
		}

		$params['keyword'] = $params['keyword'] ?? '';
		$params['catid'] = $params['catid'] ?? 'all';
		$params['country'] = $params['country'] ?? '0';
		$params['states'] = $params['states'] ?? [];
		$params['daterange'] = $params['daterange'] ?? 'all';
		$params['from'] = $params['from'] ?? date('Y-m-d', strtotime('-1 month'));
		$params['to'] = $params['to'] ?? date('Y-m-d');
		$params['order'] = $params['order'] ?? 'modified';
		$params['sort'] = DEEC_List_Ordering::direction($params['sort'] ?? 'DESC');

		return $params;
	}

	protected function shouldExpandStateSearch(array $params, array $config, int $records): bool
	{
		$keyword = trim((string)($params['keyword'] ?? ''));

		if ($keyword === '') {
			return false;
		}

		$threshold = 5;

		if ($records >= $threshold) {
			return false;
		}

		$currentStates = $this->normalizeStateValues($params['states'] ?? []);
		$defaultStates = $this->normalizeStateValues(['100', '101', '102', '103', '104']);

		if (!$currentStates || !$defaultStates) {
			return false;
		}

		return $currentStates === $defaultStates;
	}

	protected function normalizeStateValues($states): array
	{
		if (!is_array($states)) {
			return [];
		}

		$states = array_values(array_unique(array_map('intval', $states)));
		sort($states);

		return $states;
	}

	protected function getExpandedSearchStates(array $config): array
	{
		$states = ['100', '101', '102', '103', '104', '105', '106'];

		return array_map('strval', $states);
	}

	protected function buildBaseSelect($dbTable, array $config, bool $countOnly)
	{
		$alias = $config['alias'];
		$table = $dbTable->info('name');

		$columns = $countOnly
			? [new Zend_Db_Expr('COUNT(DISTINCT '.$alias.'.id)')]
			: ($config['columns'] ?? ['*']);

		$select = $dbTable->select()
			->setIntegrityCheck(false)
			->from([$alias => $table], $columns);

		$this->applyJoins($select, $config, $countOnly);

		return $select;
	}

	protected function applyJoins($select, array $config, bool $countOnly): void
	{
		foreach (($config['joins'] ?? []) as $join) {
			$type = $join['type'] ?? 'inner';
			$columns = $countOnly ? [] : ($join['columns'] ?? []);
			$condition = $join['on'];
			if (isset($join['clientModule'])) $condition .= ' AND ' . $join['alias'] . '.clientid = ' . $this->getClientId(['clientModule' => $join['clientModule']]);

			if ($type === 'left') {
				$select->joinLeft(
					[$join['alias'] => $join['table']],
					$condition,
					$columns
				);
				continue;
			}

			$select->join(
				[$join['alias'] => $join['table']],
				$condition,
				$columns
			);
		}
	}

	protected function applyFilters($select, array $params, array $options, array $config): void
	{
		$db = $select->getAdapter();
		$alias = $config['alias'];

		$this->applyKeywordFilter($select, $params, $config);
		$this->applyConfiguredFilters($select, $params, $options, $config);
		$this->applyTagFilter($select, $params, $config);

		$clientFilter = $config['clientFilter'] ?? true;

		if ($clientFilter === true) {
			$clientId = $this->getClientId($config);
			$clientColumns = $config['clientColumns'] ?? ['clientid'];
			$where = [];

			foreach ($clientColumns as $column) {
				$where[] = $db->quoteInto($alias . '.' . $column . ' = ?', $clientId);
			}

			if ($where) {
				$select->where('(' . implode(' OR ', $where) . ')');
			}
		}

		if (($config['deletedFilter'] ?? true) === true) {
			$select->where($alias . '.deleted = ?', 0);
		}
	}

	protected function applyKeywordFilter($select, array $params, array $config): void
	{
		$keyword = trim((string)($params['keyword'] ?? ''));

		if ($keyword === '' || empty($config['search'])) {
			return;
		}

		$words = preg_split('/\s+/', preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $keyword));
		$words = array_values(array_filter($words));
		$db = $select->getAdapter();
		// An optional further match for the whole keyword, such as a former number of an item: an SQL condition or ''.
		$alternative = isset($config['searchAlternative']) ? (string)call_user_func($config['searchAlternative'], $keyword, $db, $config) : '';

		if (!$words && $alternative === '') {
			return;
		}

		$conditions = [];

		foreach ($words as $word) {
			$parts = [];

			foreach ($config['search'] as $field) {
				$column = $this->column($field, $config['alias']);
				$parts[] = $db->quoteIdentifier($column) . ' LIKE ' . $db->quote('%'.$word.'%');
			}

			if ($parts) {
				$conditions[] = '('.implode(' OR ', $parts).')';
			}
		}

		if ($alternative === '') {
			foreach ($conditions as $condition) {
				$select->where($condition);
			}
			return;
		}

		$select->where($conditions ? '(' . implode(' AND ', $conditions) . ') OR (' . $alternative . ')' : $alternative);
	}

	protected function applyConfiguredFilters($select, array $params, array $options, array $config): void
	{
		foreach (($config['filters'] ?? []) as $name => $filter) {
			if (!array_key_exists($name, $params)) {
				continue;
			}

			$value = $params[$name];

			if ($value === '' || $value === null || $value === 'all' || ($value === '0' && ($filter['type'] ?? $name) !== 'category')) {
				continue;
			}

			$type = $filter['type'] ?? $name;

			switch ($type) {
				case 'category':
					$this->applyCategoryFilter($select, $value, $options[$name] ?? [], $filter, $config);
					break;

				case 'quantity':
					$this->applyQuantityFilter($select, $value, $filter, $config);
					break;

				case 'stockstatus':
					$this->applyStockStatusFilter($select, $value, $filter, $config);
					break;

				case 'states':
					$this->applyStatesFilter($select, $value, $filter, $config);
					break;

				case 'country':
					$this->applyCountryFilter($select, $value, $options[$name] ?? [], $filter, $config);
					break;

				case 'daterange':
					$this->applyDateRangeFilter($select, $params, $filter, $config);
					break;

				case 'equals':
					$this->applyEqualsFilter($select, $value, $filter, $config);
					break;

				case 'relation':
					$this->applyRelationFilter($select, $value, $filter, $config, $name);
					break;

				case 'callback':
					$callback = $filter['callback'] ?? null;
					if(is_callable($callback)) call_user_func($callback, $select, $value, $filter, $config, $params);
					break;
			}
		}
	}

	protected function applyRelationFilter($select, $value, array $filter, array $config, string $name): void
	{
		$value = trim((string)$value);
		$allowed = $filter['allowed'] ?? [];

		if ($allowed && !in_array($value, $allowed, true)) {
			$select->where('1 = 0');
			return;
		}

		$table = trim((string)($filter['table'] ?? ''));
		$entityColumn = trim((string)($filter['entityColumn'] ?? ''));
		$valueColumn = trim((string)($filter['valueColumn'] ?? ''));

		if ($table === '' || $entityColumn === '' || $valueColumn === '') {
			throw new InvalidArgumentException('Invalid relation filter configuration.');
		}

		$db = $select->getAdapter();
		$relationAlias = preg_replace('/[^a-z0-9_]/i', '_', $name).'_filter';
		$entityAlias = $filter['alias'] ?? $config['alias'];
		$entityIdColumn = $filter['entityIdColumn'] ?? 'id';
		$clientColumn = $filter['clientColumn'] ?? 'clientid';
		$deletedColumn = $filter['deletedColumn'] ?? 'deleted';

		$where = $relationAlias.'.'.$db->quoteIdentifier($entityColumn)
			.' = '.$entityAlias.'.'.$db->quoteIdentifier($entityIdColumn)
			.' AND '.$relationAlias.'.'.$db->quoteIdentifier($valueColumn).' = '.$db->quote($value)
			.' AND '.$relationAlias.'.'.$db->quoteIdentifier($clientColumn).' = '.(int)$this->getClientId($config);

		if ($deletedColumn !== null && $deletedColumn !== '') {
			$where .= ' AND '.$relationAlias.'.'.$db->quoteIdentifier((string)$deletedColumn).' = 0';
		}

		$select->where(
			'EXISTS (SELECT 1 FROM '.$db->quoteIdentifier($table).' AS '.$relationAlias.' WHERE '.$where.')'
		);
	}

	protected function applyTagFilter($select, array $params, array $config): void
	{
		$tagid = (int)($params['tagid'] ?? 0);

		if ($tagid === 0) {
			return;
		}

		if (isset($config['tags']) && $config['tags'] === false) {
			return;
		}
		if ($tagid < 0) { $select->where('1 = 0'); return; }

		$request = Zend_Controller_Front::getInstance()->getRequest();

		$module = $config['module'] ?? $request->getModuleName();
		$controller = $config['controller'] ?? $request->getControllerName();

		$alias = $config['alias'];
		$entityIdColumn = $config['entityIdColumn'] ?? 'id';
		$clientId = $this->getClientId($config);

		$db = $select->getAdapter();

		$select->join(
			['tag_filter' => 'tagentity'],
			$alias.'.'.$entityIdColumn.' = tag_filter.entityid'
			. ' AND tag_filter.tagid = '.(int)$tagid
			. ' AND tag_filter.module = '.$db->quote($module)
			. ' AND tag_filter.controller = '.$db->quote($controller)
			. ' AND tag_filter.clientid = '.(int)$clientId
			. ' AND tag_filter.deleted = 0',
			[]
		);

		$tagDefinitionJoin = 'tag_filter_definition.id = tag_filter.tagid'
			. ' AND tag_filter_definition.clientid = tag_filter.clientid'
			. ' AND tag_filter_definition.module = tag_filter.module'
			. ' AND tag_filter_definition.controller = tag_filter.controller'
			. ' AND tag_filter_definition.deleted = 0';

		if (array_key_exists('tagShopId', $config)) {
			$tagDefinitionJoin .= ' AND tag_filter_definition.shopid = '.(int)$config['tagShopId'];
		}

		$select->join(
			['tag_filter_definition' => 'tag'],
			$tagDefinitionJoin,
			[]
		);
	}

	protected function applyCategoryFilter($select, $catid, array $categories, array $filter, array $config): void
	{
		$alias = $filter['alias'] ?? $config['alias'];
		$column = $alias.'.'.($filter['column'] ?? 'catid');

		if ((string)$catid === '0') {
			$select->where($column.' = ?', 0);
			return;
		}

		if ((!isset($categories[$catid]) || !is_array($categories[$catid])) && !empty($filter['categoryType'])) {
			$categoryDb = new Application_Model_DbTable_Category();
			$categoryConfig = $config;
			if(!empty($filter['clientModule'])) {
				$categoryConfig['clientModule'] = $filter['clientModule'];
			} elseif($filter['categoryType'] === 'contact') {
				$categoryConfig['clientModule'] = 'contacts';
			} elseif($filter['categoryType'] === 'item') {
				$categoryConfig['clientModule'] = 'items';
			}
			$categoryDb->setClientId($this->getClientId($categoryConfig));
			$categories = $categoryDb->getCategories((string)$filter['categoryType']);
		}

		if (!isset($categories[$catid])) {
			return;
		}

		$ids = [(int)$catid];

		if (($filter['subcategories'] ?? true) === true) {
			$ids = array_merge($ids, $this->getChildCategoryIds($catid, $categories));
		}

		$select->where($column.' IN (?)', $ids);
	}

	protected function applyQuantityFilter($select, $value, array $filter, array $config): void
	{
		if (!$value) {
			return;
		}

		$alias = $filter['alias'] ?? $config['alias'];
		$column = $filter['column'] ?? 'quantity';

		$select->where($alias . '.' . $column . ' > ?', 0);
	}

	protected function applyStockStatusFilter($select, $value, array $filter, array $config): void
	{
		$operators = [
			'positive' => '>',
			'zero' => '=',
			'negative' => '<',
		];

		$value = (string)$value;

		if(!isset($operators[$value])) {
			$select->where('1 = 0');
			return;
		}

		$alias = $filter['alias'] ?? $config['alias'];
		$column = $filter['column'] ?? 'quantity';

		$select->where($alias . '.' . $column . ' ' . $operators[$value] . ' ?', 0);
	}

	protected function applyStatesFilter($select, $states, array $filter, array $config): void
	{
		if (!is_array($states)) {
			return;
		}

		$states = array_values(array_filter(array_map('intval', $states)));

		if (!$states) {
			return;
		}

		$alias = $filter['alias'] ?? $config['alias'];
		$column = $alias.'.'.($filter['column'] ?? 'state');

		$select->where($column.' IN (?)', $states);
	}

	protected function applyCountryFilter($select, $country, array $countries, array $filter, array $config): void
	{
		if (!isset($countries[$country])) {
			return;
		}

		$alias = $filter['alias'] ?? $config['alias'];
		$columns = $filter['columns'] ?? ['country'];

		$parts = [];

		foreach ($columns as $column) {
			$parts[] = $alias.'.'.$column.' = ?';
		}

		if (!$parts) {
			return;
		}

		if (count($parts) === 1) {
			$select->where($parts[0], $country);
			return;
		}

		$quoted = $select->getAdapter()->quote($country);
		$where = [];

		foreach ($columns as $column) {
			$where[] = $alias.'.'.$column.' = '.$quoted;
		}

		$select->where('('.implode(' OR ', $where).')');
	}

	protected function applyDateRangeFilter($select, array $params, array $filter, array $config): void
	{
		if (($params['daterange'] ?? '') === 'all') {
			return;
		}

		$alias = $filter['alias'] ?? $config['alias'];
		$columns = $filter['columns'] ?? ['created', 'modified'];

		$from = date('Y-m-d', strtotime($params['from']));
		$to = date('Y-m-d', strtotime($params['to']));

		$fromValue = $from.' 00:00:00';
		$toValue = $to.' 23:59:59';

		$parts = [];

		foreach ($columns as $column) {
			$parts[] = $alias.'.'.$column.' BETWEEN '.$select->getAdapter()->quote($fromValue).' AND '.$select->getAdapter()->quote($toValue);
		}

		if ($parts) {
			$select->where('('.implode(' OR ', $parts).')');
		}
	}

	protected function applyEqualsFilter($select, $value, array $filter, array $config): void
	{
		$alias = $filter['alias'] ?? $config['alias'];
		$column = $alias.'.'.$filter['column'];

		$select->where($column.' = ?', $value);
	}

	protected function applyGrouping($select, array $config): void
	{
		$group = $config['group'] ?? ($config['alias'].'.id');
		$select->group($group);
	}

	protected function count($db, $select, array $config): int
	{
		$alias = $config['alias'];

		$countSelect = clone $select;
		$countSelect->reset(Zend_Db_Select::COLUMNS);
		$countSelect->reset(Zend_Db_Select::ORDER);
		$countSelect->reset(Zend_Db_Select::LIMIT_COUNT);
		$countSelect->reset(Zend_Db_Select::LIMIT_OFFSET);
		$countSelect->reset(Zend_Db_Select::GROUP);

		$countSelect->columns([new Zend_Db_Expr('COUNT(DISTINCT '.$alias.'.id)')]);

		return (int)$db->fetchOne($countSelect);
	}

	protected function applyOrdering($select, array $params, array $config): void
	{
		$alias = $config['alias'];
		$order = $params['order'] ?? 'modified';
		$sort = DEEC_List_Ordering::direction($params['sort'] ?? 'DESC');
		$orderColumn = DEEC_List_Ordering::column($order, $config['orders'] ?? []);

        $ordering = [];

        if (!empty($config['pinned'])) {
	        $ordering[] = $alias . '.pinned DESC';
        }

        if ($orderColumn instanceof Zend_Db_Expr) {
	        $ordering[] = new Zend_Db_Expr(
		        (string)$orderColumn . ' ' . $sort
	        );
        } else {
	        $orderColumn = $this->column(
		        (string)$orderColumn,
		        $alias
	        );

	        $ordering[] = $orderColumn . ' ' . $sort;
        }

		$select->order($ordering);
	}

	protected function applyLimit($select, array $params): void
	{
		$limit = (int)($params['limit'] ?? 25);

		if ($limit <= 0) {
			return;
		}

		$select->limit($limit, (int)($params['offset'] ?? 0));
	}

	protected function applyNormalizers($items, array $config, array $params = [])
	{
		foreach (($config['normalizers'] ?? []) as $field => $normalizer) {
			if ($normalizer === 'csv') {
				foreach ($items as $item) {
					$item->{$field} = $this->splitCsv($item->{$field} ?? '');
				}
				continue;
			}

			if ($normalizer === 'json') {
				foreach ($items as $item) {
					$value = $item->{$field} ?? '';

					if (is_array($value)) {
						continue;
					}

					$decoded = json_decode((string)$value, true);
					$item->{$field} = is_array($decoded) ? $decoded : [];
				}
				continue;
			}

			if (is_array($normalizer) && ($normalizer['type'] ?? '') === 'truncate') {
				if (!empty($params['_export'])) {
					continue;
				}

				$length = (int)($normalizer['length'] ?? 43);

				foreach ($items as $item) {
					$value = (string)($item->{$field} ?? '');

					if (strlen($value) > $length) {
						$item->{$field} = substr($value, 0, max(0, $length - 3)) . '...';
					}
				}
			}
		}

		return $items;
	}

	protected function splitCsv($value): array
	{
		if (is_array($value)) {
			return $value;
		}

		$value = trim((string)$value);

		if ($value === '') {
			return [];
		}

		return array_values(array_filter(array_map('trim', explode(',', $value))));
	}

	protected function column(string $field, string $defaultAlias): string
	{
		if (strpos($field, '.') !== false || strpos($field, '(') !== false) {
			return $field;
		}

		return $defaultAlias.'.'.$field;
	}

	protected function getClientId(array $config): int
	{
		$client = Zend_Registry::get('Client');
		$clientId = (int)$client['id'];

		if (!empty($config['clientModule']) && !empty($client['parentid']) && isset($client['modules'][$config['clientModule']])) {
			$clientId = (int)$client['modules'][$config['clientModule']];
		}

		return $clientId;
	}

	protected function getChildCategoryIds($category, array $categories): array
	{
		$ids = [];

		$children = $categories[$category]['childs'] ?? [];

		if (!$children) {
			foreach ($categories as $id => $row) {
				if (is_array($row) && (int)($row['parentid'] ?? 0) === (int)$category) {
					$children[] = (int)$id;
				}
			}
		}

		foreach ($children as $childCategory) {
			$ids[] = (int)$childCategory;
			$ids = array_merge($ids, $this->getChildCategoryIds($childCategory, $categories));
		}

		return $ids;
	}
}
