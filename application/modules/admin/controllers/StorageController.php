<?php

/**
 * Settings > System > File storage, for the system operator only: whether the web server refuses the documents' library
 * files/library (DEEC_Storage), and per tenant where the documents' files lie, their copy into the library and the way
 * back (Application_Service_DocumentStorage). Each change is an explicit POST with the global CSRF token. A copy works
 * in bounded steps; the page goes on with the next step by itself until it is done or stopped, and any step can be
 * started again. Nothing here deletes a file.
 */
class Admin_StorageController extends DEEC_Controller_AdminAction
{
	private const ACTIONS = ['index' => ['GET', 'HEAD'], 'check' => ['POST'], 'judge' => ['POST'], 'copy' => ['POST']];

	public function init()
	{
		if (!DEEC_SystemOperator::allowed()) throw new Zend_Controller_Action_Exception('Forbidden', 403);
		$methods = self::ACTIONS[$this->getRequest()->getActionName()] ?? null;
		if ($methods === null) throw new Zend_Controller_Action_Exception('Not found', 404);
		if (!in_array($this->getRequest()->getMethod(), $methods, true)) {
			$this->getResponse()->setHeader('Allow', implode(', ', $methods), true);
			throw new Zend_Controller_Action_Exception('Method not allowed', 405);
		}
		parent::init();
		$this->view->toolbar = null;
		$this->getResponse()->setHeader('Cache-Control', 'private, no-store', true);
	}

	protected function shouldPrepareAttachmentDirectory(): bool { return false; }

	public function indexAction()
	{
		$this->show();
	}

	// Writes a probe; the page then requests it through the web server (js/admin-storage.js) and posts what came back.
	public function checkAction()
	{
		try { $this->show(['probe' => DEEC_Storage::probe()]); }
		catch (RuntimeException $exception) {
			$this->_flashMessenger->addMessage(['type' => 'danger', 'message' => 'ADMIN_STORAGE_PROBE_FAILED']);
			$this->_helper->redirector->gotoSimple('index', 'storage', 'admin');
		}
	}

	public function judgeAction()
	{
		$answers = $this->getRequest()->getPost('answers', []);
		$state = DEEC_Storage::judge((string)$this->getRequest()->getPost('token', ''), is_array($answers) ? array_values($answers) : []);
		$this->_flashMessenger->addMessage(['type' => ['protected' => 'success', 'exposed' => 'danger'][$state] ?? 'warning', 'message' => 'ADMIN_STORAGE_CHECKED_' . strtoupper($state)]);
		$this->_helper->redirector->gotoSimple('index', 'storage', 'admin');
	}

	// One step of the copy into the library (copy) or back (back) for a tenant, after the content the step before ended with.
	public function copyAction()
	{
		$storage = new Application_Service_DocumentStorage(Zend_Db_Table::getDefaultAdapter());
		$tenant = (int)filter_var($this->getRequest()->getPost('tenant'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'default' => 0]]);
		$direction = $this->getRequest()->getPost('direction') === 'back' ? 'back' : 'copy';
		$after = (string)$this->getRequest()->getPost('after', '');
		if (!isset($storage->tenants()[$tenant]) || !preg_match('/^(?:[a-f0-9]{64})?$/D', $after)) throw new Zend_Controller_Action_Exception('Not found', 404);
		try {
			$step = $direction === 'copy' ? $storage->copy($tenant, $after) : $storage->back($tenant, $after);
			$this->show(['step' => ['tenant' => $tenant, 'direction' => $direction] + $step]);
		} catch (DomainException $exception) {
			$this->_flashMessenger->addMessage(['type' => 'danger', 'message' => 'ADMIN_STORAGE_UNPROTECTED']);
			$this->_helper->redirector->gotoSimple('index', 'storage', 'admin');
		} catch (RuntimeException $exception) {
			error_log('Document storage step failed: step=' . $direction . ' class=storage' . ($exception->getCode() ? ' cause=' . (int)$exception->getCode() : '') . ' type=' . get_class($exception));
			$this->_flashMessenger->addMessage(['type' => 'danger', 'message' => 'ADMIN_STORAGE_UNAVAILABLE']);
			$this->_helper->redirector->gotoSimple('index', 'storage', 'admin');
		}
	}

	private function show(array $values = []): void
	{
		$storage = new Application_Service_DocumentStorage(Zend_Db_Table::getDefaultAdapter());
		$tenants = [];
		foreach ($storage->tenants() as $id => $name) $tenants[$id] = ['name' => $name] + $storage->inventory($id);
		$this->view->assign($values + ['protection' => DEEC_Storage::protection(), 'tenants' => $tenants, 'probe' => null, 'step' => null]);
		$this->_helper->viewRenderer->setRender('index');
		$this->assignMessages();
	}
}
