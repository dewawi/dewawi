<?php

class TrashController extends Zend_Controller_Action
{
	public function addAction()
	{
		$this->_helper->viewRenderer->setNoRender();
		$this->_helper->getHelper('layout')->disableLayout();
		$result = ['ok' => false, 'deletedIds' => [], 'blockedIds' => [], 'blockedReasons' => [], 'message' => 'MESSAGES_CANNOT_BE_DELETED'];

		if (!$this->getRequest()->isPost()) {
			$this->getResponse()->setHttpResponseCode(405)->setHeader('Allow', 'POST', true);
			return $this->_helper->json(array_replace($result, ['message' => 'MESSAGES_INVALID_REQUEST']));
		}

		try {
			$data = json_decode($this->getRequest()->getRawBody(), true);
			if (!is_array($data) || !is_string($data['module'] ?? null) || $data['module'] === '' || !is_string($data['controller'] ?? null) || $data['controller'] === '') throw new InvalidArgumentException('Invalid deletion target');
			$ids = DEEC_Controller_Action::normalizeDeleteIds($data['id'] ?? []);
			if (!$ids) throw new InvalidArgumentException('Empty deletion selection');
		} catch (InvalidArgumentException $exception) {
			$this->getResponse()->setHttpResponseCode(400);
			return $this->_helper->json(array_replace($result, ['message' => 'MESSAGES_INVALID_REQUEST']));
		}

		$module = strtolower($data['module']);
		$controller = strtolower($data['controller']);
		$user = Zend_Registry::get('User');
		$permission = new DEEC_Permission((array)$user);
		$route = new Zend_Controller_Request_Simple('delete', $controller, $module);
		if (!preg_match('/^[a-z][a-z0-9]*$/D', $module) || !preg_match('/^[a-z][a-z0-9]*$/D', $controller) || !$permission->hasDeletePermission($route)) {
			$this->getResponse()->setHttpResponseCode(403);
			return $this->_helper->json(array_replace($result, ['message' => 'MESSAGES_ACCESS_DENIED']));
		}
		if (!in_array($controller, DEEC_Controller_Action::getDeleteTargets()[$module] ?? [], true)) {
			$this->getResponse()->setHttpResponseCode(404);
			return $this->_helper->json($result);
		}

		$client = Zend_Registry::get('Client');
		$client['id'] = (int)($client['modules'][$module] ?? $client['id']);
		Zend_Registry::set('Client', $client);
		return $this->_forward('delete', $controller, $module, ['id' => 0, 'ids' => $ids, '_delete_json' => true]);
	}
}
