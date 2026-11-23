<?php

class TrashController extends Zend_Controller_Action
{
	protected $_date = null;
	protected $_user = null;

	/**
	 * FlashMessenger helper.
	 *
	 * @var Zend_Controller_Action_Helper_FlashMessenger
	 */
	protected $_flashMessenger = null;

	public function init()
	{
		$this->_flashMessenger = $this->_helper->getHelper('FlashMessenger');
	}

	public function addAction()
	{
		$this->_helper->viewRenderer->setNoRender();
		$this->_helper->getHelper('layout')->disableLayout();

		if (!$this->getRequest()->isPost()) {
			return $this->_helper->json([
				'ok' => false,
				'message' => 'MESSAGES_INVALID_REQUEST',
			]);
		}

		$body = $this->getRequest()->getRawBody();
		$data = json_decode($body, true);

		try {
			if (!is_array($data) || !is_string($data['module'] ?? null) || !is_string($data['controller'] ?? null)) throw new InvalidArgumentException('Invalid deletion target');
			$ids = DEEC_Controller_Action::normalizeDeleteIds($data['id'] ?? []);
			if (!$ids) throw new InvalidArgumentException('Empty deletion selection');
		} catch (InvalidArgumentException $exception) {
			$this->getResponse()->setHttpResponseCode(400);
			return $this->_helper->json(['ok' => false, 'deletedIds' => [], 'blockedIds' => [], 'blockedReasons' => [], 'message' => 'MESSAGES_INVALID_REQUEST']);
		}

		$module = strtolower((string)($data['module'] ?? ''));
		$controller = strtolower((string)($data['controller'] ?? ''));

		if ($module === '' || $controller === '') {
			return $this->_helper->json([
				'ok' => false,
				'message' => 'MESSAGES_INVALID_REQUEST',
			]);
		}

		$user = Zend_Registry::get('User');
		$permission = new DEEC_Permission((array)$user);
		$route = new Zend_Controller_Request_Simple('delete', $controller, $module);
		if (empty($user['id']) || !preg_match('/^[a-z][a-z0-9]*$/D', $controller) || !in_array($module, ['default', 'admin', 'contacts', 'items', 'sales', 'purchases', 'processes', 'tasks', 'campaigns'], true)
			|| !$permission->hasDeletePermission($route)) {
			$this->getResponse()->setHttpResponseCode(403);
			return $this->_helper->json(['ok' => false, 'message' => 'MESSAGES_ACCESS_DENIED']);
		}
		$client = Zend_Registry::get('Client');
		$owner = (int)($client['modules'][$module] ?? $client['id']);
		if (in_array($controller, DEEC_Controller_Action::getDeleteTargets()[$module] ?? [], true)) {
			$client['id'] = $owner;
			Zend_Registry::set('Client', $client);
			return $this->_forward('delete', $controller, $module, ['id' => 0, 'ids' => $ids, '_delete_json' => true]);
		}
		if ($module === 'items' && in_array($controller, ['attribute', 'option', 'inventory'], true)) {
			$this->getResponse()->setHttpResponseCode(403);
			return $this->_helper->json(['ok' => false, 'deletedIds' => [], 'blockedIds' => [], 'blockedReasons' => [], 'message' => 'MESSAGES_ACCESS_DENIED']);
		}
		if (!in_array([$module, $controller], [['contacts', 'inquiry'], ['admin', 'client'], ['admin', 'config'], ['admin', 'module']], true)) {
			$this->getResponse()->setHttpResponseCode(404);
			return $this->_helper->json(['ok' => false, 'deletedIds' => [], 'blockedIds' => [], 'blockedReasons' => [], 'message' => 'MESSAGES_CANNOT_BE_DELETED']);
		}
		$targetModule = $module === 'default' ? 'Application' : ucfirst($module);
		$targetController = ucfirst($controller);

		$modelClass = $targetModule . '_Model_DbTable_' . $targetController;
		if (!class_exists($modelClass)) {
			$this->getResponse()->setHttpResponseCode(404);
			return $this->_helper->json(['ok' => false, 'message' => 'MESSAGES_CANNOT_BE_DELETED']);
		}

		$mainModel = new $modelClass();
		if (!$mainModel instanceof DEEC_Model_DbTable_Entity) {
			$this->getResponse()->setHttpResponseCode(404);
			return $this->_helper->json(['ok' => false, 'message' => 'MESSAGES_CANNOT_BE_DELETED']);
		}
		$mainModel->setClientId($owner);

		$deletedIds = [];
		$blockedIds = [];
		$blockedReasons = [];
		$adapter = $mainModel->getAdapter();
		$adapter->beginTransaction();
		try {

		foreach ($ids as $id) {
			if ($id <= 0) {
				continue;
			}

			$row = $mainModel->getByIdForUpdate($id);

			if (!$row) {
				continue;
			}

			$parentId = (int)($row[$mainModel->getParentField()] ?? 0);
			if (!empty($row['module']) && !empty($row['controller']) && $parentId > 0
				&& !$permission->getObjectContext($parentId, (string)$row['module'], (string)$row['controller'])) {
				$blockedIds[] = $id;
				continue;
			}
			$deleteBlockReason = method_exists($mainModel, 'getDeleteBlockReason')
				? $mainModel->getDeleteBlockReason($row)
				: null;
			$canDelete = method_exists($mainModel, 'getDeleteBlockReason')
				? $deleteBlockReason === null
				: $mainModel->canDelete($row);
			if (!$canDelete || (array_key_exists($mainModel->getParentField(), $row) && $mainModel->hasChildren($id, $row))
				|| (DEEC_Permission::isDocument($module, $controller) && DEEC_Permission::isDocumentReadonly($module, $controller, $row))) {
				$blockedIds[] = $id;
				if ($deleteBlockReason) $blockedReasons[$id] = $deleteBlockReason;
				continue;
			}

			$mainModel->deleteById($id);

			$deletedIds[] = $id;
		}
		$adapter->commit();
		} catch (Throwable $exception) {
			$adapter->rollBack();
			error_log('Trash deletion failed: ' . get_class($exception));
			$this->getResponse()->setHttpResponseCode(500);
			return $this->_helper->json([
				'ok' => false,
				'deletedIds' => [],
				'blockedIds' => [],
				'blockedReasons' => [],
				'message' => 'MESSAGES_CANNOT_BE_DELETED',
			]);
		}

		if ($blockedIds) {
			$messages = array_values(array_unique($blockedReasons)) ?: ['MESSAGES_CANNOT_BE_DELETED'];
			foreach ($messages as $message) $this->_flashMessenger->addMessage($message);
		}

		if ($deletedIds) {
			$this->_flashMessenger->addMessage('MESSAGES_SUCCESFULLY_DELETED');
		}

		return $this->_helper->json([
			'ok' => !$blockedIds,
			'deletedIds' => $deletedIds,
			'blockedIds' => $blockedIds,
			'blockedReasons' => $blockedReasons,
			'message' => $blockedIds
				? 'MESSAGES_CANNOT_BE_DELETED'
				: 'MESSAGES_SUCCESFULLY_DELETED',
		]);
	}
}
