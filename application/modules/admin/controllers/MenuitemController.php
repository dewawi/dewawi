<?php

class Admin_MenuitemController extends DEEC_Controller_AdminAction
{
	protected int $menuId = 0;
	protected int $shopId = 0;
	protected array $choices = ['menuid' => [], 'pageid' => [], 'categoryid' => [], 'parentid' => []];

	public function indexAction()
	{
		return $this->_helper->redirector->gotoSimple(
			'index',
			'menu',
			'admin'
		);
	}

	// A new item belongs to a menu of the own websites; its parent item comes from the same menu, its page from the same website.
	protected function getCreateData(): array
	{
		$menuId = (int)$this->_getParam('menuid', 0);
		$pageId = (int)$this->_getParam('pageid', 0);
		$parentId = (int)$this->_getParam('parentid', 0);
		$shopId = $this->getShopIdByMenuId($menuId);

		if ($shopId <= 0) {
			throw new RuntimeException('Menu not found');
		}

		$parent = $parentId !== 0 ? (new Admin_Model_DbTable_Menuitem())->getById($parentId) : null;

		if ($parentId !== 0 && (!$parent || (int)$parent['menuid'] !== $menuId)) {
			throw new RuntimeException('Invalid parent menu item');
		}

		$page = $pageId !== 0 ? (new Admin_Model_DbTable_Page())->getById($pageId) : null;

		if ($pageId !== 0 && (!$page || (int)$page['shopid'] !== $shopId)) {
			throw new RuntimeException('Invalid menu item page');
		}

		return [
			'title' => $this->view->translate('ADMIN_NEW_MENU_ITEM'),
			'menuid' => $menuId,
			'pageid' => $pageId,
			'parentid' => $parentId,
		];
	}

	protected function getEditForm(): array
	{
		$formData = parent::getEditForm();

		if ($this->menuId <= 0 || $this->shopId <= 0) {
			return $formData;
		}

		$form = $formData['form'];

		$menuDb = new Admin_Model_DbTable_Menu();
		$menuOptions = $menuDb->getSelectOptions($this->shopId);

		if (isset($menuOptions[(string)$this->menuId])) {
			$menuOptions = [(string)$this->menuId => $menuOptions[(string)$this->menuId]];
		}

		$pageDb = new Admin_Model_DbTable_Page();
		$pageOptions = ['0' => 'ADMIN_MENU_NO_PAGE'] + $pageDb->getSelectOptions($this->shopId);

		$categoryDb = new Admin_Model_DbTable_Category();
		$categoryOptions = ['0' => 'ADMIN_MENU_NO_CATEGORY'] + $categoryDb->getSelectOptions($this->shopId);

		$menuitemDb = new Admin_Model_DbTable_Menuitem();
		$parentOptions = ['0' => 'ADMIN_MAIN_MENU_ITEM'] + array_diff_key($menuitemDb->getSelectOptions(
			$this->menuId,
			(int)$this->view->id
		), array_flip($this->getDescendantIds((int)$this->view->id)));

		$form->addOptions('menuid', $menuOptions, 'replace');
		$form->addOptions('pageid', $pageOptions, 'replace');
		$form->addOptions('categoryid', $categoryOptions, 'replace');
		$form->addOptions('parentid', $parentOptions, 'replace');

		$formData['options']['menuid'] = $menuOptions;
		$formData['options']['pageid'] = $pageOptions;
		$formData['options']['categoryid'] = $categoryOptions;
		$formData['options']['parentid'] = $parentOptions;
		$this->choices = ['menuid' => $menuOptions, 'pageid' => $pageOptions, 'categoryid' => $categoryOptions, 'parentid' => $parentOptions];

		return $formData;
	}

	protected function beforeCreate(array $data): array
	{
		$data['menuid'] = (int)($data['menuid'] ?? 0);
		$data['parentid'] = (int)($data['parentid'] ?? 0);

		$db = new Admin_Model_DbTable_Menuitem();

		$data['ordering'] = $db->getNextOrdering([
			'menuid' => $data['menuid'],
			'parentid' => $data['parentid'],
		]);

		return $data;
	}

	protected function prepareEditRow(array $row): array
	{
		$this->menuId = (int)($row['menuid'] ?? 0);
		$this->shopId = $this->getShopIdByMenuId($this->menuId);

		$shopId = $this->getShopIdByMenuId((int)($row['menuid'] ?? 0));

		if ($shopId <= 0 || empty($row['id'])) {
			$row['slug'] = '';
			return $row;
		}

		$slugDb = new Admin_Model_DbTable_Slug();

		$slug = $slugDb->getSlug(
			'shops',
			'menuitem',
			$shopId,
			(int)$row['id']
		);

		$row['slug'] = $slug['slug'] ?? '';

		return $row;
	}

	protected function afterCreate(int $id, array $data): void
	{
		$shopId = $this->getShopIdByMenuId((int)($data['menuid'] ?? 0));

		if ($shopId <= 0) {
			return;
		}

		$slugDb = new Admin_Model_DbTable_Slug();

		$slugDb->addSlug(
			'shops',
			'menuitem',
			$shopId,
			(int)($data['parentid'] ?? 0),
			$id,
			$id
		);
	}

	protected function beforeEditSave(array $values, array $row): array
	{
		// Saving keeps the menu and accepts only pages and categories of its website and items of the same menu outside the own branch.
		foreach ($this->choices as $field => $options) {
			if (array_key_exists($field, $values) && (string)$values[$field] !== (string)$row[$field] && !isset($options[(string)$values[$field]])) {
				throw new RuntimeException('Invalid menu item ' . $field);
			}
		}

		if (array_key_exists('parentid', $values) && (int)$values['parentid'] !== (int)$row['parentid']) {
			$db = new Admin_Model_DbTable_Menuitem();

			$values['ordering'] = $db->getNextOrdering([
				'menuid' => (int)$row['menuid'],
				'parentid' => (int)$values['parentid'],
			]);
		}

		if (!empty($values['categoryid'])) {
			$values['pageid'] = 0;
		} elseif (!empty($values['pageid'])) {
			$values['categoryid'] = 0;
		}

		return $values;
	}

	protected function afterEditSave(int $id, array $values, array $oldRow): void
	{
		if (array_key_exists('parentid', $values) && (int)$values['parentid'] !== (int)$oldRow['parentid']) {
			$db = new Admin_Model_DbTable_Menuitem();
			$db->normalizeOrderingByRow($oldRow);
		}

		if (!array_key_exists('slug', $values) && !array_key_exists('parentid', $values)) {
			return;
		}

		$menuId = (int)($values['menuid'] ?? $oldRow['menuid']);
		$shopId = $this->getShopIdByMenuId($menuId);

		if ($shopId <= 0) {
			return;
		}

		$slugDb = new Admin_Model_DbTable_Slug();
		$existing = $slugDb->getEntitySlug('shops', 'menuitem', $id);
		$slug = null;

		if (array_key_exists('slug', $values) && (!$existing || (string)$values['slug'] !== (string)$existing['slug'])) {
			$slug = (string)$values['slug'];
		}

		$slugDb->saveSlug(
			'shops',
			'menuitem',
			$shopId,
			(int)($values['parentid'] ?? $oldRow['parentid']),
			$id,
			$slug
		);
	}

	protected function canDeleteRow(array $row): bool
	{
		return true;
	}

	protected function afterDelete(int $id, array $row): void
	{
		$shopId = $this->getShopIdByMenuId((int)($row['menuid'] ?? 0));

		if ($shopId <= 0) {
			return;
		}

		$slugDb = new Admin_Model_DbTable_Slug();
		$slugDb->deleteSlug('shops', 'menuitem', $shopId, $id);
	}

	protected function afterCopy(int $oldId, int $newId, array $oldRow, array $newRow): void
	{
		$this->copyMenuitemChildren($oldId, $newId);
	}

	protected function copyMenuitemChildren(int $oldParentId, int $newParentId): void
	{
		$db = new Admin_Model_DbTable_Menuitem();
		$children = $db->getChildren($oldParentId);

		foreach ($children as $child) {
			$oldChildId = (int)$child['id'];

			unset($child['id']);

			$child['parentid'] = $newParentId;
			$child['locked'] = 0;
			$child['lockedtime'] = null;
			$child['created'] = null;
			$child['createdby'] = 0;
			$child['modified'] = null;
			$child['modifiedby'] = 0;

			$newChildId = $db->create($child);

			$this->copyMenuitemChildren($oldChildId, $newChildId);
		}
	}

	// The items below an item, which cannot become its parent.
	protected function getDescendantIds(int $id, array $ids = []): array
	{
		foreach ((new Admin_Model_DbTable_Menuitem())->getChildren($id) as $child) {
			if (!in_array((int)$child['id'], $ids, true)) $ids = $this->getDescendantIds((int)$child['id'], array_merge($ids, [(int)$child['id']]));
		}

		return $ids;
	}

	protected function getShopIdByMenuId(int $menuId): int
	{
		if ($menuId <= 0) {
			return 0;
		}

		$menuDb = new Admin_Model_DbTable_Menu();
		$menu = $menuDb->getById($menuId);

		return (int)($menu['shopid'] ?? 0);
	}
}
