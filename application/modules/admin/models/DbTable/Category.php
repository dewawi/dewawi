<?php

class Admin_Model_DbTable_Category extends DEEC_Model_DbTable_Entity
{

	protected $_name = 'category';

	protected $_date = null;

	protected $_user = null;

	protected $_client = null;

	public function init()
	{
		$this->_date = date('Y-m-d H:i:s');
		$this->_user = Zend_Registry::get('User');
		$this->_client = Zend_Registry::get('Client');
	}

	public function getCategory($id)
	{
		$id = (int)$id;
		$row = $this->fetchRow($this->getEntityWhere($id));
		if (!$row) {
			throw new Exception("Could not find row $id");
		}
		return $row->toArray();
	}

	public function getCategories($type, $parentid = null, $shopid = 0)
	{
		// Prepare the where conditions
		$where = [];
		if ($parentid !== null) {
			$where[] = $this->getAdapter()->quoteInto('parentid = ?', $parentid);
		}
		if ($shopid !== null) {
			$where[] = $this->getAdapter()->quoteInto('shopid = ?', (int)$shopid);
		}
		$where[] = $this->getAdapter()->quoteInto('type = ?', $type);
		$where[] = $this->getAdapter()->quoteInto('clientid = ?', $this->_client['id']);
		$where[] = $this->getAdapter()->quoteInto('deleted = ?', 0);

		// Fetch the data
		$data = $this->fetchAll($where, 'ordering');

		// Initialize categories array
		$categories = [];

		// Iterate through the data
		foreach ($data as $category) {
			// Prepare the category array
			$categories[$category->id] = [
				'id' => $category->id,
				'type' => $category->type,
				'title' => $category->title,
				'subtitle' => $category->subtitle,
				'image' => $category->image,
				'description' => $category->description,
				'footer' => $category->footer,
				'parentid' => $category->parentid,
				'ordering' => $category->ordering,
				'activated' => $category->activated,
				'shopid' => isset($category->shopid) ? $category->shopid : null,
				//'shopcatid' => isset($category->shopcatid) ? $category->shopcatid : null
			];
		}
		// If the category has a parent, add it to the parent's 'childs' array
		foreach ($data as $category) {
			if ($category->parentid && isset($categories[$category->parentid])) {
				$categories[$category->parentid]['childs'][] = $category->id;
			}
		}

		return $categories;
	}

	public function addCategory($data, $clientid = 0)
	{
		$data['created'] = $this->_date;
		$data['createdby'] = $this->_user['id'];
		if($clientid) {
			$data['clientid'] = $clientid;
		} else {
			$data['clientid'] = $this->_client['id'];
		}
		$this->insert($data);
		return $this->getAdapter()->lastInsertId();
	}

	protected function prepareCreateData(array $data): array
	{
		$data = parent::prepareCreateData($data);
		$data['parentid'] = $this->parent($data['parentid'] ?? 0, (string)($data['type'] ?? ''), (int)($data['shopid'] ?? 0));

		return $data;
	}

	/**
	 * A changed parent is checked (parent()); an unchanged one is not, so a category of an older tree keeps its other data
	 * editable.
	 */
	public function updateById(int $id, array $data): void
	{
		if (array_key_exists('parentid', $data)) {
			$current = $this->getAdapter()->fetchRow('SELECT parentid, type, shopid FROM category WHERE id = ? AND clientid = ? FOR UPDATE', [$id, $this->getClientId()]);
			if ($current && (string)$data['parentid'] !== (string)$current['parentid']) {
				$data['parentid'] = $this->parent($data['parentid'], (string)($data['type'] ?? $current['type']), (int)($data['shopid'] ?? $current['shopid']), $id);
			}
		}

		parent::updateById($id, $data);
	}

	/**
	 * A valid parent for category $id (NULL: a new one): none (0), or an existing category of the same tenant, type and
	 * shop that is neither the category itself nor one of its subcategories, so the tree never forms a loop. The path up
	 * from the parent follows the stored parents of every type and ends at a category met again, so an older tree saved
	 * with a loop is not followed forever. The locking reads in the transaction of the save make a parallel move of the
	 * same categories wait and then see this one.
	 */
	private function parent($value, string $type, int $shopId, ?int $id = null): int
	{
		$parent = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
		if ($parent === 0) return 0;
		$db = $this->getAdapter();
		$clientId = $this->getClientId();
		$row = $parent === false || $parent === $id ? false : $db->fetchRow('SELECT parentid, type, shopid, deleted FROM category WHERE id = ? AND clientid = ? FOR UPDATE', [$parent, $clientId]);
		if (!$row || (int)$row['deleted'] !== 0 || (string)$row['type'] !== $type || (int)$row['shopid'] !== $shopId) {
			throw new DomainException('MESSAGES_CATEGORY_PARENT_INVALID');
		}

		$seen = [$parent => true];
		for ($current = (int)$row['parentid']; $current && !isset($seen[$current]); $current = (int)$db->fetchOne('SELECT parentid FROM category WHERE id = ? AND clientid = ? FOR UPDATE', [$current, $clientId])) {
			if ($current === $id) throw new DomainException('MESSAGES_CATEGORY_PARENT_INVALID');
			$seen[$current] = true;
		}

		return $parent;
	}

	public function updateCategory($id, $data)
	{
		$data['modified'] = $this->_date;
		$data['modifiedby'] = $this->_user['id'];
		$this->updateById((int)$id, $data);
	}

	public function sortCategory($id, $ordering)
	{
		$data = array();
		$data['modified'] = $this->_date;
		$data['modifiedby'] = $this->_user['id'];
		$data['ordering'] = $ordering;
		$this->updateById((int)$id, $data);
	}

	public function deleteCategory($id)
	{
		$data = array();
		$data['deleted'] = 1;
		$this->updateById((int)$id, $data);
	}

	public function getSelectOptions(
		$source = 0
	): array {
		if (is_string($source)) {
			return $this->getTypeSelectOptions($source);
		}

		return $this->getShopSelectOptions((int)$source);
	}

	protected function getShopSelectOptions(int $shopId = 0): array
	{
		if ($shopId > 0) return $this->getParentSelectOptions('shop', $shopId);

		$select = $this->select()
			->where('clientid = ?', $this->getClientId())
			->where('type = ?', 'shop')
			->where('deleted = ?', 0)
			->order('title ASC');

		$options = [];

		foreach ($this->fetchAll($select)->toArray() as $row) {
			$options[(string)$row['id']] = $row['shopid'].':'.(string)$row['title'];
		}

		return $options;
	}

	protected function getTypeSelectOptions(string $type): array
	{
		$categories = $this->getCategories(
			$type,
			null,
			null
		);

		$options = [];

		foreach ($categories as $id => $category) {
			$options[(string)$id] = $category['title'];
		}

		return $options;
	}

	public function getParentSelectOptions(string $type, int $shopId = 0, int $excludeId = 0): array
	{
		$categories = $this->getCategories($type, null, $shopId);
		$excluded = [];

		if ($excludeId > 0) {
			$excluded[$excludeId] = true;

			foreach ($this->getDescendantIds($categories, $excludeId) as $id) {
				$excluded[$id] = true;
			}
		}

		return $this->buildCategorySelectOptions($categories, 0, 0, $excluded);
	}

	protected function buildCategorySelectOptions(array $categories, int $parentId = 0, int $depth = 0, array $excluded = []): array
	{
		$options = [];

		foreach ($categories as $id => $category) {
			if ((int)$category['parentid'] !== $parentId || isset($excluded[$id])) continue;

			$options[(string)$id] = str_repeat('— ', $depth).(string)$category['title'];
			$options += $this->buildCategorySelectOptions($categories, (int)$id, $depth + 1, $excluded);
		}

		return $options;
	}

	// A tree saved with a loop lists each category once, so its edit page still opens to place it elsewhere.
	protected function getDescendantIds(array $categories, int $parentId): array
	{
		$ids = [];
		$open = [$parentId];

		while ($open) {
			$current = array_shift($open);

			foreach ($categories as $id => $category) {
				if ((int)$category['parentid'] !== $current || isset($ids[$id]) || (int)$id === $parentId) continue;

				$ids[$id] = (int)$id;
				$open[] = (int)$id;
			}
		}

		return array_values($ids);
	}
}
