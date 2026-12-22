<?php

class Admin_PageblockController extends DEEC_Controller_AdminAction
{
	protected string $blockType = '';

	protected function buildIndexView(): void
	{
		$this->_helper->redirector->gotoSimple('index', 'page');
	}

	// The breadcrumbs name the website, page and parent block and lead back to each of them.
	protected function buildEditViewModel(int $id, array $row): array
	{
		$pageId = (int)($row['pageid'] ?? 0);
		$page = $pageId > 0 ? (new Admin_Model_DbTable_Page())->getById($pageId) : null;
		$shop = $page ? (new Admin_Model_DbTable_Shop())->getById((int)$page['shopid']) : null;
		$parent = (int)($row['parentid'] ?? 0) > 0 ? $this->getDb()->getById((int)$row['parentid']) : null;
		$edit = function(string $controller, int $id): string {
			return $this->view->url(['module' => 'admin', 'controller' => $controller, 'action' => 'edit', 'id' => $id], null, true);
		};
		$trail = [];

		if ($shop) {
			$trail[] = ['label' => (string)$shop['title'], 'url' => $edit('shop', (int)$shop['id'])];
		}
		if ($page) {
			$trail[] = ['label' => (string)$page['title'], 'url' => $edit('page', $pageId)];
		}
		if ($parent) {
			$trail[] = ['label' => $this->view->translate(DEEC_Site_Block::getDefinition((string)$parent['type'])['label']), 'url' => $edit($this->getRequest()->getControllerName(), (int)$parent['id'])];
		}
		$trail[] = ['label' => $this->view->translate(DEEC_Site_Block::getDefinition((string)$row['type'])['label'])];

		// A block of the top level can be copied to the other pages of the website (copyAction with pageid).
		$copyTargets = [];
		if ($shop && (int)($row['parentid'] ?? 0) === 0 && isset(DEEC_Site_Block::getTypeOptions(null)[(string)$row['type']])) {
			foreach ((new Admin_Model_DbTable_Page())->getPagesByShopId((int)$shop['id']) as $target) {
				if ((int)$target['id'] !== $pageId) $copyTargets[(int)$target['id']] = ['title' => (string)$target['title'], 'published' => !empty($target['activated'])];
			}
		}

		return [
			'pageid' => $pageId,
			'draftid' => (int)($row['draftid'] ?? 0),
			'shopid' => $shop ? (int)$shop['id'] : 0,
			'breadcrumbTrail' => $trail,
			'copyTargets' => $copyTargets,
			'copyFailed' => $this->_getParam('copy') === 'failed',
		];
	}

	// With pageid, a block of the top level and its child blocks are copied to the end of another page of the same website:
	// to the page itself while it is unpublished, otherwise to its draft. The copy is edited first and never public at once.
	public function copyAction()
	{
		$targetId = (int)$this->_getParam('pageid', 0);
		if ($targetId <= 0) return parent::copyAction();

		$this->disableView();
		$db = $this->getDb();
		$block = $db->getById((int)$this->_getParam('id', 0));
		$pages = new Admin_Model_DbTable_Page();
		$source = $block ? $pages->getById((int)$block['pageid']) : null;
		$target = $pages->getById($targetId);
		if (!$block || !$source || !$target || $targetId === (int)$source['id'] || (int)$target['shopid'] !== (int)$source['shopid'] || (int)$block['parentid'] !== 0
			|| !isset(DEEC_Site_Block::getTypeOptions(null)[(string)$block['type']])) {
			if ($block && !$this->getRequest()->isXmlHttpRequest()) {
				return $this->_helper->redirector->gotoSimple('edit', null, null, ['id' => (int)$block['id'], 'copy' => 'failed']);
			}
			return $this->_helper->json(['ok' => false, 'message' => 'MESSAGES_PAGEBLOCK_COPY_TARGET']);
		}

		$adapter = $db->getAdapter();
		$adapter->beginTransaction();
		try {
			$draft = (new Admin_Service_PageDraft())->draftFor($targetId);
			$targetDb = $draft ? new Application_Model_DbTable_Pagedraftblock() : new Application_Model_DbTable_Pageblock();
			$context = $draft ? ['draftid' => (int)$draft['id']] : [];
			$ordering = $targetDb->getNextOrdering(['pageid' => $targetId, 'parentid' => 0] + $context);
			$newId = $this->copyBlockTree($db, $targetDb, $block, $targetId, 0, $ordering, $context);
			$adapter->commit();
		} catch (Throwable $e) {
			$adapter->rollBack();
			throw $e;
		}

		$url = $this->view->url(['module' => 'admin', 'controller' => $draft ? 'pagedraftblock' : 'pageblock', 'action' => 'edit', 'id' => $newId], null, true);
		if (!$this->getRequest()->isXmlHttpRequest()) return $this->_helper->redirector->gotoUrl($url, ['prependBase' => false]);
		return $this->_helper->json(['ok' => true, 'id' => $newId, 'url' => $url, 'message' => 'MESSAGES_SUCCESFULLY_COPIED']);
	}

	private function copyBlockTree(Application_Model_DbTable_Pageblock $from, Application_Model_DbTable_Pageblock $to, array $block, int $pageId, int $parentId, int $ordering, array $context): int
	{
		$newId = $to->create(['pageid' => $pageId, 'parentid' => $parentId, 'ordering' => $ordering]
			+ array_intersect_key($block, array_flip(['type', 'data', 'activated'])) + $context);
		foreach ($from->getBlocksByPageId((int)$block['pageid'], false, (int)$block['id']) as $child) {
			$this->copyBlockTree($from, $to, $child, $pageId, $newId, (int)$child['ordering'], $context);
		}
		return $newId;
	}

	protected function getDbTableClass(): string
	{
		return Application_Model_DbTable_Pageblock::class;
	}

	// The blocks of a published page are edited as draft blocks (Admin_PagedraftblockController): an old link to a published
	// block leads there (also from the breadcrumbs of a draft block), and the published block itself is not changed.
	protected function getDraftContext(int $pageId): array
	{
		if (!empty((new Admin_Model_DbTable_Page())->getById($pageId)['activated'])) throw new DomainException('MESSAGES_PAGE_DRAFT_REQUIRED');
		return [];
	}

	public function preDispatch()
	{
		parent::preDispatch();
		if ($this->getDbTableClass() !== Application_Model_DbTable_Pageblock::class) return;
		$request = $this->getRequest();
		$action = $request->getActionName();
		if ($action === 'add') {
			$page = (new Admin_Model_DbTable_Page())->getById((int)$this->_getParam('pageid', 0));
			if ($page && (new Admin_Service_PageDraft())->open($page)) $this->_forward('add', 'pagedraftblock');
			return;
		}
		if (in_array($action, ['copy', 'sort', 'delete'], true)) {
			$this->forwardToDraft($action);
			return;
		}
		if ($action !== 'edit') return;
		$block = $this->getDb()->getById((int)$this->_getParam('id', 0));
		$page = $block ? (new Admin_Model_DbTable_Page())->getById((int)$block['pageid']) : null;
		$drafts = new Admin_Service_PageDraft();
		$draft = $page ? $drafts->open($page) : null;
		if (!$draft) return;
		if ($request->isXmlHttpRequest()) {
			$this->disableView();
			$this->_helper->json(['ok' => false, 'message' => 'MESSAGES_PAGE_DRAFT_REQUIRED']);
			return;
		}
		$target = (new Application_Model_DbTable_Pagedraftblock())->fetchRow(['draftid = ?' => (int)$draft['id'], 'liveid = ?' => (int)$block['id'], 'deleted = ?' => 0]);
		$this->_helper->redirector->gotoSimple('edit', $target ? 'pagedraftblock' : 'page', null, ['id' => $target ? (int)$target['id'] : (int)$page['id']]);
	}

	// Copying, moving and deleting published blocks of a page edited in a draft act on their draft blocks, so these list
	// actions never change the website before publishing. A block the draft no longer holds is refused unchanged.
	private function forwardToDraft(string $action): void
	{
		try { $ids = $action === 'delete' ? $this->getDeleteIds() : [(int)$this->_getParam('id', 0)]; }
		catch (InvalidArgumentException $e) { return; }
		$pages = new Admin_Model_DbTable_Page();
		$drafts = new Admin_Service_PageDraft();
		$draftBlocks = new Application_Model_DbTable_Pagedraftblock();
		$targets = [];
		$applies = false;
		foreach ($ids as $id) {
			$block = $this->getDb()->getById($id);
			$page = $block ? $pages->getById((int)$block['pageid']) : null;
			$draft = $page ? $drafts->open($page) : null;
			if (!$draft) continue;
			$applies = true;
			$target = $draftBlocks->fetchRow(['draftid = ?' => (int)$draft['id'], 'liveid = ?' => $id, 'deleted = ?' => 0]);
			if ($target) $targets[] = (int)$target['id'];
		}
		if (!$applies) return;
		if (count($targets) !== count($ids)) {
			$this->disableView();
			if ($action === 'delete') $this->sendDeleteResponse(['ok' => false, 'deletedIds' => [], 'blockedIds' => $ids, 'blockedReasons' => array_fill_keys($ids, 'MESSAGES_PAGE_DRAFT_REQUIRED')]);
			else $this->_helper->json(['ok' => false, 'message' => 'MESSAGES_PAGE_DRAFT_REQUIRED']);
			return;
		}
		$params = $action === 'delete' ? ['ids' => $targets] + ($this->isDeleteJsonRequest() ? ['_delete_json' => 1] : []) : ['id' => $targets[0]];
		$this->_forward($action, 'pagedraftblock', null, $params);
	}

	protected function getCreateData(): array
	{
		$pageId = (int)$this->_getParam('pageid', 0);
		$parentId = (int)$this->_getParam('parentid', 0);
		$type = trim((string)$this->_getParam('type', ''));

		if ($parentId < 0) {
			throw new RuntimeException('Invalid parent page block');
		}

		$pageDb = new Admin_Model_DbTable_Page();

		if (!$pageDb->getById($pageId)) {
			throw new RuntimeException('Page not found');
		}

		DEEC_Site_Block::getDefinition($type);

		$db = $this->getDb();

		$parentType = null;

		if ($parentId > 0) {
			$parent = $db->getById($parentId);

			if (!$parent || (int)$parent['pageid'] !== $pageId) {
				throw new RuntimeException('Invalid parent page block');
			}

			$parentType = (string)$parent['type'];
		}

		$allowedTypes = DEEC_Site_Block::getTypeOptions($parentType);

		if (!isset($allowedTypes[$type])) {
			throw new RuntimeException('Invalid page block hierarchy');
		}

		return $this->getDraftContext($pageId) + [
			'parentid' => $parentId,
			'pageid' => $pageId,
			'type' => $type,
			'data' => '{}',
			'ordering' => $db->getNextOrdering([
				'pageid' => $pageId,
				'parentid' => $parentId,
			]),
			// A new block is never public at once: it belongs to an unpublished page or to the draft of a published one.
			// Starting active, it shows in the preview and goes public with the page or its draft.
			'activated' => 1,
		];
	}

	protected function prepareEditRow(array $row): array
	{
		$this->blockType = (string)$row['type'];

		$fields = DEEC_Site_Block::getFields($this->blockType);
		$data = $this->decodeBlockData($row['data'] ?? null);

		foreach ($fields as $field) {
			$name = (string)$field['name'];

			if (array_key_exists($name, $data)) {
				$row[$name] = $data[$name];
			}
		}

		return $row;
	}

	protected function getEditForm(): array
	{
		$form = new Admin_Form_Pageblock($this->blockType);
		$options = $this->_helper->Options->applyFormOptions($form);

		return [
			'form' => $form,
			'options' => $options,
		];
	}

	protected function beforeEditSave(array $values, array $row): array
	{
		unset($values['type']);

		$data = $this->decodeBlockData($row['data'] ?? null);
		$changed = false;

		foreach (DEEC_Site_Block::getFields($this->blockType) as $field) {
			$name = (string)$field['name'];

			if (!array_key_exists($name, $values)) {
				continue;
			}

			// A chosen picture must be public media of this tenant; otherwise the previous choice stays.
			if (isset($field['attribs']['data-media-picker'])) {
				$media = Application_Service_PublicMedia::admin();
				try {
					if (!$media) throw new DomainException('MEDIA_UNAVAILABLE');
					$values[$name] = $media->reference((string)$values[$name], (string)$field['attribs']['data-media-picker']);
				} catch (DomainException $e) {
					throw new DomainException('MESSAGES_MEDIA_UNAVAILABLE', 0, $e);
				}
			}

			$data[$name] = $values[$name];
			unset($values[$name]);
			$changed = true;
		}

		if ($changed) {
			$json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

			if ($json === false) {
				throw new RuntimeException('Could not encode page block data');
			}

			$values['data'] = $json;
		}

		return $values;
	}

	protected function afterCopy(int $oldId, int $newId, array $oldRow, array $newRow): void
	{
		$db = $this->getDb();
		$children = $db->getBlocksByPageId((int)$oldRow['pageid'], false, $oldId);

		foreach ($children as $child) {
			$oldChildId = (int)$child['id'];
			unset($child['id'], $child['liveid'], $child['created'], $child['createdby'], $child['modified'], $child['modifiedby']);
			$child['parentid'] = $newId;
			$child['locked'] = 0;
			$child['lockedtime'] = null;

			$newChildId = $db->create($child);
			$this->afterCopy($oldChildId, $newChildId, $child, []);
		}
	}

	protected function isPublicUrlError(string $message): bool
	{
		return $message === 'MESSAGES_MEDIA_UNAVAILABLE' || parent::isPublicUrlError($message);
	}

	private function decodeBlockData($data): array
	{
		if ($data === null || $data === '') {
			return [];
		}

		$decoded = json_decode((string)$data, true);

		if (!is_array($decoded)) {
			throw new RuntimeException('Invalid page block data');
		}

		return $decoded;
	}
}
