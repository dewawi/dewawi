<?php

class Admin_TagController extends DEEC_Controller_AdminAction
{
	protected function buildIndexView(): void
	{
		$form = new Admin_Form_Tag();
		$toolbar = new Admin_Form_Toolbar();
		$toolbarInline = new Admin_Form_ToolbarInline();

		$options = $this->_helper->Options->getOptions($toolbar);
		$params = $this->_helper->Params->getParams($toolbar, $options);

		$tagsDb = new Admin_Model_DbTable_Tag();
		$shopId = (int)$params['shopid'];
		$tags = $tagsDb->getTags($params['type'], null, $shopId > 0 ? $shopId : null);

		$slugs = [];

		if ($params['type'] == 'shop') {
			$slugDb = new Admin_Model_DbTable_Slug();

			foreach ($tags as $tag) {
				try {
					$slug = $slugDb->getSlug('shops', 'tag', $tag['shopid'], $tag['id']);
					$slugs[$tag['id']] = $slug['slug'] ?? '';
				} catch (Exception $e) {
					$slugs[$tag['id']] = '';
				}
			}
		}

		$list = new Admin_Model_List_Tags();
		$records = is_countable($tags) ? count($tags) : 0;
		$pagination = [
			'count' => $records,
			'start' => $records > 0 ? 1 : 0,
			'end' => $records,
			'records' => $records,
			'page' => 1,
			'limit' => max(1, $records),
			'pages' => 1,
		];

		$list->configure([
			'items' => $tags,
			'options' => $options,
			'pagination' => $pagination,
			'listFooter' => true,
			'view' => $this->view,
			'module' => 'admin',
			'controller' => 'tag',
			'toolbar' => $toolbar,
			'toolbarInline' => $toolbarInline,
			'context' => [
				'user' => $this->_user,
				'action' => $this->getRequest()->getActionName(),
				'slugs' => $slugs,
				'type' => $params['type'],
			],
		]);

		$this->view->tags = $list;
		$this->view->form = $form;
		$this->view->toolbar = $toolbar;
		$this->view->toolbarInline = $toolbarInline;
		$this->view->pagination = $pagination;
		$this->view->messages = $this->_flashMessenger->getMessages();
	}

	protected function getCreateData(): array
	{
		// Only an own website is taken; without one, a tenant's only website is the obvious one.
		$shopId = (int)$this->_getParam('shopid', 0);
		$shops = array_map('intval', array_keys((new Admin_Model_DbTable_Shop())->getSelectOptions()));
		if (!in_array($shopId, $shops, true)) $shopId = count($shops) === 1 ? $shops[0] : 0;

		return [
			'title' => $this->view->translate('ADMIN_NEW_TAG'),
			'shopid' => $shopId,
			'module' => 'shops',
			'controller' => 'category',
		];
	}

	protected function beforeCreate(array $data): array
	{
		$data['ordering'] = (new Admin_Model_DbTable_Tag())->getNextOrdering(['shopid' => (int)$data['shopid']]);
		return $data;
	}

	protected function afterCreate(int $id, array $data): void
	{
		if (empty($data['shopid'])) {
			return;
		}

		$slugDb = new Admin_Model_DbTable_Slug();

		$slugDb->addSlug('shops', 'tag', (int)$data['shopid'], 0, $id, $id);
	}

	protected function prepareEditRow(array $row): array
	{
		if (empty($row['shopid']) || empty($row['id'])) {
			$row['slug'] = '';
			return $row;
		}

		$slugDb = new Admin_Model_DbTable_Slug();

		$slug = $slugDb->getSlug(
			'shops',
			'tag',
			(int)$row['shopid'],
			(int)$row['id']
		);

		$row['slug'] = $slug['slug'] ?? '';

		return $row;
	}

	// Website tags have no parent; their address follows the website and the slug field.
	protected function afterEditSave(int $id, array $values, array $oldRow): void
	{
		if (!array_intersect_key($values, array_flip(['slug', 'shopid']))) {
			return;
		}

		$shopId = (int)($values['shopid'] ?? $oldRow['shopid'] ?? 0);
		$slugDb = new Admin_Model_DbTable_Slug();

		if ($shopId <= 0) {
			$slugDb->saveSlug('shops', 'tag', 0, 0, $id);
			return;
		}

		$existing = $slugDb->getEntitySlug('shops', 'tag', $id);
		$slug = array_key_exists('slug', $values) && (!$existing || (string)$values['slug'] !== (string)$existing['slug']) ? (string)$values['slug'] : null;

		$slugDb->saveSlug('shops', 'tag', $shopId, 0, $id, $slug);
	}

	protected function canDeleteRow(array $row): bool
	{
		$tagEntityDb = new Admin_Model_DbTable_Tagentity();
		$tagentities = $tagEntityDb->getTagentitiesByTag((int)$row['id']);

		if (!empty($tagentities)) {
			$this->_flashMessenger->addMessage('MESSAGES_TAG_CANNOT_BE_DELETED_NOT_EMPTY');
			return false;
		}

		return true;
	}

	protected function afterCopy(int $oldId, int $newId, array $oldRow, array $newRow): void
	{
		if (empty($newRow['shopid'])) {
			return;
		}

		$slugDb = new Admin_Model_DbTable_Slug();
		$slugDb->addSlug('shops', 'tag', (int)$newRow['shopid'], 0, $newId, $newId);
	}

	protected function afterDelete(int $id, array $row): void
	{
		if (empty($row['shopid'])) {
			return;
		}

		$slugDb = new Admin_Model_DbTable_Slug();
		$slugDb->deleteSlug('shops', 'tag', (int)$row['shopid'], $id);
	}
}
