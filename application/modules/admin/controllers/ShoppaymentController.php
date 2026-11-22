<?php

class Admin_ShoppaymentController extends DEEC_Controller_AdminAction
{
	private Shops_Service_PaymentConfiguration $payments;
	public function init()
	{
		(new Shops_Service_ShippingConfiguration())->requireAdmin();
		$this->payments = new Shops_Service_PaymentConfiguration();
		if (!in_array($this->getRequest()->getActionName(), ['index', 'edit'], true)) throw new Zend_Controller_Action_Exception('Not found', 404);
		parent::init(); $this->view->toolbar = null;
		$this->view->headScript()->appendFile($this->view->baseUrl() . '/js/shoppayment.js');
		$this->getResponse()->setHeader('Cache-Control', 'private, no-store', true);
	}
	protected function shouldPrepareAttachmentDirectory(): bool { return false; }
	private function positive(string $name, bool $optional = false): int
	{
		$id = filter_var($this->_getParam($name, 0), FILTER_VALIDATE_INT, ['options' => ['min_range' => $optional ? 0 : 1]]);
		if ($id === false) throw new Zend_Controller_Action_Exception('Not found', 404);
		return $id;
	}
	public function indexAction()
	{
		if (!$this->getRequest()->isGet()) throw new Zend_Controller_Action_Exception('Method not allowed', 405);
		$this->view->assign($this->payments->administration($this->positive('shopid')));
		$this->assignMessages();
	}
	public function editAction()
	{
		$shopId = $this->positive('shopid'); $id = $this->positive('id', true); $kind = $this->_getParam('kind', 'methods');
		if (!is_string($kind) || !in_array($kind, ['settings', 'methods', 'credits'], true)) throw new Zend_Controller_Action_Exception('Not found', 404);
		$data = $this->payments->administration($shopId);
		if ($kind === 'credits' && !$data['creditAccess']) throw new Zend_Controller_Action_Exception('Forbidden', 403);
		$values = $kind === 'settings' ? ['paymentconfigured' => $data['shop']['paymentconfigured'] ?? 0] : [];
		if ($id && $kind !== 'settings') {
			foreach ($data[$kind] as $row) if ((int)$row['id'] === $id) $values = $row;
			if (!$values) throw new Zend_Controller_Action_Exception('Not found', 404);
		}
		$error = null;
		if ($this->getRequest()->isPost()) {
			$values = (array)$this->getRequest()->getPost();
			if (!Shops_Service_ShippingConfiguration::validCsrf($values['csrf'] ?? null)) throw new Zend_Controller_Action_Exception('Forbidden', 403);
			unset($values['csrf']);
			try {
				$id = $this->payments->save($shopId, $kind, $id, $values);
				$this->_flashMessenger->addMessage('MESSAGES_SAVED');
				return $this->_helper->redirector->gotoSimple('index', 'shoppayment', 'admin', ['shopid' => $shopId]);
			} catch (DomainException $e) { if (in_array($e->getCode(), [403, 404], true)) throw $e; $error = $e->getMessage(); }
		} elseif (!$this->getRequest()->isGet()) throw new Zend_Controller_Action_Exception('Method not allowed', 405);
		$form = new Admin_Form_Shoppayment($kind, $this->payments->erpOptions());
		$form->setValues(array_filter($values, 'is_scalar'));
		$this->view->assign($data + ['kind' => $kind, 'form' => $form, 'paymentError' => $error, 'csrf' => Shops_Service_ShippingConfiguration::csrfToken()]);
		$this->assignMessages();
	}
}
