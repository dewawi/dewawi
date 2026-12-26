<?php

class Admin_CategoryController extends DEEC_Controller_AdminAction
{
	protected string $categoryType = '';
	protected int $shopId = 0;

	protected function buildIndexView(): void
	{
		$list = $this->buildListView([
			'viewKey' => 'categories',
			'list' => 'Admin_Model_List_Categories',
			'entity' => Admin_Model_Entity_Category::listConfig(),
		]);
		$this->view->title = 'ADMIN_CATEGORIES';

		// Product series and technical product groups have no shop address, main category or shop; technical groups are flat
		// and never public.
		$type = (string)$this->view->toolbar->getValue('type');
		if(in_array($type, ['series', 'technical'], true)) {
			$list->setColumns(array_filter($list->getColumns(), static fn(array $column) => !in_array($column['name'] ?? '', ['slug', 'parentid', 'shop'], true)));
			$this->view->title = $type === 'series' ? 'ADMIN_ITEM_SERIES' : 'ADMIN_ITEM_TECHGROUPS';
		}
	}

	// A new category or a copy is placed below a valid parent only (Admin_Model_DbTable_Category).
	public function addAction()
	{
		try {
			return parent::addAction();
		} catch (DomainException $error) {
			if ($error->getMessage() !== 'MESSAGES_CATEGORY_PARENT_INVALID') throw $error;
			$this->_flashMessenger->addMessage($error->getMessage());
			return $this->_helper->redirector->gotoSimple('index', $this->getRequest()->getControllerName());
		}
	}

	public function copyAction()
	{
		try {
			return parent::copyAction();
		} catch (DomainException $error) {
			if ($error->getMessage() !== 'MESSAGES_CATEGORY_PARENT_INVALID') throw $error;
			return $this->_helper->json(['ok' => false, 'message' => $error->getMessage()]);
		}
	}

	protected function isPublicUrlError(string $message): bool
	{
		return $message === 'MESSAGES_CATEGORY_PARENT_INVALID' || parent::isPublicUrlError($message);
	}

	protected function getCreateData(): array
	{
		return [
			'title' => $this->view->translate('ADMIN_NEW_CATEGORY'),
			'parentid' => (int)$this->_getParam('parentid', 0),
			'shopid' => (int)$this->_getParam('shopid', 0),
			'type' => (string)$this->_getParam('type', ''),
		];
	}

	protected function getEditForm(): array
	{
		$formData = parent::getEditForm();

		if ($this->categoryType === '') return $formData;

		$db = new Admin_Model_DbTable_Category();
		$options = ['0' => 'ADMIN_MAIN_CATEGORY'] + $db->getParentSelectOptions(
			$this->categoryType,
			$this->shopId,
			(int)$this->view->id
		);

		$formData['form']->addOptions('parentid', $options, 'replace');
		$formData['options']['parentid'] = $options;

		return $formData;
	}

	protected function beforeCreate(array $data): array
	{
		$data['type'] = (string)($data['type'] ?? '');
		$data['parentid'] = (int)($data['parentid'] ?? 0);
		$data['shopid'] = (int)($data['shopid'] ?? 0);

		$db = new Admin_Model_DbTable_Category();

		$data['ordering'] = $db->getNextOrdering([
			'parentid' => $data['parentid'],
			'type' => $data['type'],
			'shopid' => $data['shopid'],
		]);

		return $data;
	}

	protected function prepareEditRow(array $row): array
	{
		$this->categoryType = (string)($row['type'] ?? '');
		$this->shopId = (int)($row['shopid'] ?? 0);

		if (empty($row['shopid']) || empty($row['id'])) {
			$row['slug'] = '';
			return $row;
		}

		$slugDb = new Admin_Model_DbTable_Slug();

		$slug = $slugDb->getSlug(
			'shops',
			'category',
			(int)$row['shopid'],
			(int)$row['id']
		);

		$row['slug'] = $slug['slug'] ?? '';

		return $row;
	}

	protected function afterCreate(int $id, array $data): void
	{
		if (empty($data['shopid']) || ($data['type'] ?? '') !== 'shop') {
			return;
		}

		$slugDb = new Admin_Model_DbTable_Slug();
		$slugDb->saveSlug(
			'shops',
			'category',
			(int)$data['shopid'],
			(int)$data['parentid'],
			$id,
			(string)$id
		);
	}

	protected function getEntityContext(array $row): array
	{
		$module = 'admin';

		if (($row['type'] ?? '') === 'shop') {
			$module = 'shops';
		}

		if (in_array($row['type'] ?? '', ['item', 'series', 'technical'], true)) {
			$module = 'items';
		}

		if (($row['type'] ?? '') === 'contact') {
			$module = 'contacts';
		}

		return [
			'module' => $module,
			'controller' => 'category',
		];
	}

	protected function beforeEditSave(array $values, array $row): array
	{
		$type = (string)($values['type'] ?? $row['type'] ?? '');
		$parentId = (int)($values['parentid'] ?? $row['parentid'] ?? 0);
		$shopId = (int)($values['shopid'] ?? $row['shopid'] ?? 0);

		$groupChanged =
			(array_key_exists('parentid', $values) && (int)$values['parentid'] !== (int)$row['parentid'])
			|| (array_key_exists('shopid', $values) && (int)$values['shopid'] !== (int)$row['shopid'])
			|| (array_key_exists('type', $values) && (string)$values['type'] !== (string)$row['type']);

		if ($groupChanged) {
			$values['ordering'] = $this->getLatestOrdering(
				Admin_Model_DbTable_Category::class,
				'getCategories',
				'sortCategory',
				[$type, $parentId, $shopId]
			) + 1;
		}

		return $values;
	}

	protected function afterEditSave(int $id, array $values, array $oldRow): void
	{
		if (array_key_exists('parentid', $values) && (string)$values['parentid'] !== (string)$oldRow['parentid']) {
			$this->resetOrdering(
				Admin_Model_DbTable_Category::class,
				'getCategories',
				'sortCategory',
				[(string)($oldRow['type'] ?? ''), (int)$oldRow['parentid'], (int)($oldRow['shopid'] ?? 0)]
			);
		}

		if (!array_intersect_key($values, array_flip(['slug', 'type', 'parentid', 'shopid']))) {
			return;
		}

		$type = (string)($values['type'] ?? $oldRow['type'] ?? '');
		$shopId = (int)($values['shopid'] ?? $oldRow['shopid'] ?? 0);
		$parentId = (int)($values['parentid'] ?? $oldRow['parentid'] ?? 0);
		$slugDb = new Admin_Model_DbTable_Slug();

		if ($type !== 'shop' || $shopId <= 0) {
			$slugDb->saveSlug('shops', 'category', 0, 0, $id);
			return;
		}

		$existing = $slugDb->getEntitySlug('shops', 'category', $id);
		$slug = null;

		if (array_key_exists('slug', $values) && (!$existing || (string)$values['slug'] !== (string)$existing['slug'])) {
			$slug = (string)$values['slug'];
		}

		$slugDb->saveSlug('shops', 'category', $shopId, $parentId, $id, $slug);
	}

	protected function canDeleteRow(array $row): bool
	{
		if (($row['type'] ?? '') === 'contact') {
			$db = new Contacts_Model_DbTable_Contact();
			return empty($db->getContactsByCategory((int)$row['id']));
		}

		if (($row['type'] ?? '') === 'item' || ($row['type'] ?? '') === 'shop') {
			$db = new Items_Model_DbTable_Item();
			return empty($db->getItemsByCategory((int)$row['id']));
		}

		if (in_array($row['type'] ?? '', ['series', 'technical'], true)) {
			return !(new Items_Model_DbTable_Item())->isAssigned($row['type'] === 'series' ? 'seriesid' : 'techgroupid', (int)$row['id'], (int)$row['clientid']);
		}

		return true;
	}

	protected function afterCopy(int $oldId, int $newId, array $oldRow, array $newRow): void
	{
		if (!empty($newRow['shopid'])) {
			$slugDb = new Admin_Model_DbTable_Slug();
			$slugDb->addSlug('shops', 'category', (int)$newRow['shopid'], (int)$newRow['parentid'], $newId, $newId);
		}
	}

	protected function afterDelete(int $id, array $row): void
	{
		if (!empty($row['shopid'])) {
			$slugDb = new Admin_Model_DbTable_Slug();
			$slugDb->deleteSlug('shops', 'category', (int)$row['shopid'], $id);
		}
	}
}
