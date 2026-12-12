<?php

abstract class DEEC_Controller_TagAction extends DEEC_Controller_MultiEntityAction
{
	abstract protected function internalModule(): string;

	protected function shouldPrepareAttachmentDirectory(): bool { return false; }

	// Only the tag assignment endpoints; other inherited entity actions stay unreachable.
	public function init()
	{
		if (!in_array($this->getRequest()->getActionName(), ['get', 'add', 'edit', 'copy', 'sort', 'delete'], true)) throw new Zend_Controller_Action_Exception('Not found', 404);
		parent::init();
	}

	protected function getDb(): DEEC_Model_DbTable_Entity
	{
		return new Application_Model_DbTable_Tagentity();
	}

	private function parentContext(int $id, string $action): array
	{
		$module = $this->internalModule();
		$context = (new DEEC_Permission((array)Zend_Registry::get('User')))->getObjectContext(
			$id, $module, Application_Model_DbTable_Tag::internalController($module), $action
		);
		if (!$context) throw new DomainException('MESSAGES_TAG_PARENT_INVALID');
		return $context;
	}

	public function getAction()
	{
		$this->disableView();
		try {
			$id = filter_var($this->_getParam('parentid'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
			if (!$id) throw new DomainException('MESSAGES_TAG_PARENT_INVALID');
			$context = $this->parentContext($id, 'view');
			$module = $this->internalModule();
			$query = $this->_getParam('q', '');
			if (!is_string($query)) throw new DomainException('MESSAGES_TAG_NAME_INVALID');
			$query = $query === '' ? '' : Application_Model_DbTable_Tag::normalizeName($query);
			$tagDb = (new Application_Model_DbTable_Tag())->setClientId($context['clientid']);
			$tags = $tagDb->getCatalog($module, $query);
			$exact = 0;
			$results = [];
			foreach ($tags as $tagId => $title) {
				if ($query !== '' && Application_Model_DbTable_Tag::nameKey($title) === Application_Model_DbTable_Tag::nameKey($query)) $exact++;
				$results[] = ['id' => $tagId, 'title' => $title];
			}
			$user = (array)Zend_Registry::get('User');
			$canAdd = (new DEEC_Permission($user))->hasActionPermission($module, Application_Model_DbTable_Tag::internalController($module), 'add');
			return $this->_helper->json(['ok' => true, 'tags' => $results, 'exact' => $exact, 'title' => $query,
				'conflict' => $exact > 1 ? $this->view->translate('MESSAGES_TAG_NAME_CONFLICT') : '',
				'canCreate' => $query !== '' && $exact === 0 && $canAdd && (int)$user['clientid'] === $context['clientid']]);
		} catch (DomainException $error) { return $this->tagError($error); }
	}

	public function addAction()
	{
		$this->disableView();
		if (!$this->getRequest()->isPost()) return $this->tagError(new DomainException('MESSAGES_INVALID_REQUEST'), 405);
		try {
			$post = (array)$this->getRequest()->getPost();
			$module = $this->internalModule();
			$controller = Application_Model_DbTable_Tag::internalController($module);
			if (array_diff(array_keys($post), ['parentid', 'itemid', 'tagid', 'title', 'confirm', 'parent_module', 'parent_controller'])
				|| (isset($post['parent_module']) && $post['parent_module'] !== $module)
				|| (isset($post['parent_controller']) && $post['parent_controller'] !== $controller)) throw new DomainException('MESSAGES_TAG_CONTEXT_INVALID');
			$parentId = filter_var($post['parentid'] ?? $post['itemid'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
			if (!$parentId || (isset($post['itemid']) && (int)$post['itemid'] !== $parentId)) throw new DomainException('MESSAGES_INVALID_REQUEST');
			$context = $this->parentContext($parentId, 'add');
			$tagId = filter_var($post['tagid'] ?? $this->_getParam('tagid', 0), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
			$title = null;
			if (isset($post['title'])) {
				if ($tagId !== 0 || !is_string($post['title']) || ($post['confirm'] ?? '') !== '1') throw new DomainException('MESSAGES_TAG_CONFIRM_REQUIRED');
				$title = $post['title'];
			} elseif (!$tagId) throw new DomainException('MESSAGES_TAG_CONFIRM_REQUIRED');
			$db = (new Application_Model_DbTable_Tagentity())->setClientId($context['clientid']);
			$row = $db->assignTag($parentId, $module, (int)$tagId, $title);
			return $this->_helper->json(['ok' => true, 'id' => (int)$row['id'], 'parentid' => $parentId,
				'tagid' => (int)$row['tagid'], 'title' => $row['tag'], 'module' => $module, 'controller' => 'tag']);
		} catch (DomainException $error) { return $this->tagError($error); }
		catch (Throwable $error) {
			error_log('Tag assignment failed: ' . get_class($error));
			return $this->tagError(new DomainException('MESSAGES_SAVE_FAILED'), 500);
		}
	}

	public function editAction()
	{
		$this->disableView();
		return $this->tagError(new DomainException('MESSAGES_TAG_CONFIRM_REQUIRED'));
	}

	public function copyAction() { return $this->editAction(); }
	public function sortAction() { return $this->editAction(); }

	protected function beforeDeleteTransaction(): void
	{
		(new Application_Model_DbTable_Tag())->lockCatalog($this->internalModule());
	}

	protected function canDeleteRow(array $row): bool
	{
		$module = $this->internalModule();
		return $row['module'] === $module && $row['controller'] === Application_Model_DbTable_Tag::internalController($module)
			&& $this->canAccessParent((int)$row['entityid'], $module, $row['controller']) && parent::canDeleteRow($row);
	}

	private function tagError(DomainException $error, int $status = 400)
	{
		if ($status === 400 && in_array($error->getMessage(), ['MESSAGES_TAG_INVALID', 'MESSAGES_TAG_PARENT_INVALID'], true)) $status = 404;
		$this->getResponse()->setHttpResponseCode($status);
		return $this->_helper->json(['ok' => false, 'message' => $this->view->translate($error->getMessage())]);
	}
}
