<?php

class Application_Controller_Action_Helper_Access extends Zend_Controller_Action_Helper_Abstract
{
	public function lock($id, $userid, $locked = null, $lockedtime = null, $db = null)
	{
		$request = $this->getRequest();
		$params = $request->getParams();
		$isAjax = $request->isXmlHttpRequest();

		if ($isAjax) {
			$this->disableView();
		}

		$db = $this->resolveDb($db);

		if (($locked === null) && ($lockedtime === null)) {
			$data = $db->getById($id);

			$locked = $data['locked'] ?? 0;
			$lockedtime = $data['lockedtime'] ?? null;
		}

		if ($this->isLocked($locked, $lockedtime, $userid)) {
			if ($isAjax) {
				return [
					'ok' => false,
					'message' => 'locked',
				];
			}

			$view = Zend_Controller_Front::getInstance()
				->getParam('bootstrap')
				->getResource('view');

			$redirector = Zend_Controller_Action_HelperBroker::getStaticHelper('redirector');
			$flashMessenger = Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger');

			$userDb = new Users_Model_DbTable_User();
			$users = $userDb->getUsers();

			$message = $view->translate('MESSAGES_ACCESS_DENIED_%s');
			$message = sprintf($message, $users[$locked] ?? $locked);

			$flashMessenger->addMessage($message);
			$redirector->gotoSimple('index', $params['controller'], $params['module']);

			return null;
		}

		if ($request->isPost()) $db->lock($id);
		elseif ($request->getActionName() === 'edit' && (int)$id > 0) Zend_Registry::set('RequestEditLock', (int)$id);

		if ($isAjax) {
			return [
				'ok' => true,
				'message' => 'locked',
			];
		}

		return null;
	}

	public function unlock($id, $db = null)
	{
		$request = $this->getRequest();
		$params = $request->getParams();
		$isAjax = $request->isXmlHttpRequest();

		if ($isAjax) {
			$this->disableView();
		}

		$db = $this->resolveDb($db);
		$row = $db->getById($id);
		$user = Zend_Registry::get('User');
		if (!$row || (!empty($row['locked']) && (int)$row['locked'] !== (int)$user['id'])) return ['ok' => false, 'message' => 'locked'];
		if (!$request->isPost()) return ['ok' => false, 'message' => 'invalid_method'];
		$db->unlock($id);

		if ($isAjax) {
			return [
				'ok' => true,
			];
		}

		return null;
	}

	public function keepalive($id, $db = null)
	{
		$this->disableView();
		$user = Zend_Registry::get('User');
		return $this->lock($id, $user['id'], null, null, $db);
	}

	public function disableView()
	{
		$viewRenderer = Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer');
		$layout = Zend_Controller_Action_HelperBroker::getStaticHelper('layout');

		$viewRenderer->setNoRender();
		$layout->disableLayout();
	}

	public function isLocked($locked, $lockedtime, $userid)
	{
		if ($locked && ($locked != $userid)) {
			$timeout = strtotime($lockedtime) + 300;
			$timestamp = strtotime(date('Y-m-d H:i:s'));

			return !($timeout < $timestamp);
		}

		return false;
	}

	protected function resolveDb($db = null)
	{
		if ($db instanceof DEEC_Model_DbTable_Entity) return $db;

		$params = $this->getRequest()->getParams();
		$class = ucfirst($params['module']) . '_Model_DbTable_' . ucfirst($params['controller']);

		return new $class();
	}
}
