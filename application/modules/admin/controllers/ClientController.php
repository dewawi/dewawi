<?php

class Admin_ClientController extends DEEC_Controller_AdminAction
{
	protected function buildIndexView(): void
	{
		$this->buildListView([
			'viewKey' => 'clients',
			'list' => 'Admin_Model_List_Clients',
			'entity' => Admin_Model_Entity_Client::listConfig(),
		]);
		$this->operatorActions($this->view->toolbar);
	}

	protected function getEditToolbar()
	{
		$toolbar = parent::getEditToolbar();
		if ($toolbar) $this->operatorActions($toolbar);
		return $toolbar;
	}

	protected function getEditForm(): array
	{
		$form = parent::getEditForm();
		// The operator places a tenant below a main tenant; others see its parent only (Admin_Model_DbTable_Client).
		$form['form']->addOptions('parentid', $this->getDb()->parentOptions((int)$this->_getParam('id', 0)), 'replace');
		if (!DEEC_SystemOperator::allowed()) $form['form']->setElementData('parentid', ['attribs' => ['disabled' => 'disabled'], 'description' => null]);
		return $form;
	}

	// A copy keeps the parent, which must still be a valid one (Admin_Model_DbTable_Client).
	public function copyAction()
	{
		try {
			return parent::copyAction();
		} catch (DomainException $error) {
			if ($error->getMessage() !== 'MESSAGES_CLIENT_PARENT_INVALID') throw $error;
			return $this->_helper->json(['ok' => false, 'message' => $error->getMessage()]);
		}
	}

	protected function isPublicUrlError(string $message): bool
	{
		return $message === 'MESSAGES_CLIENT_PARENT_INVALID' || parent::isPublicUrlError($message);
	}

	// Creating, copying and deleting tenants are functions of the operator (Application_Plugin_Acl); others do not see them.
	private function operatorActions(DEEC_Form $toolbar): void
	{
		if (!DEEC_SystemOperator::allowed()) foreach (['add', 'copy', 'delete'] as $name) $toolbar->removeElement($name);
	}

	protected function getCreateData(): array
	{
		return [
			'company' => $this->view->translate('ADMIN_NEW_CLIENT'),
		];
	}

	// The default template and warehouse are named in the language of who creates the tenant, as its placeholder name (VM-206).
	protected function afterCreate(int $id, array $data): void
	{
		$initializer = new Admin_Model_Service_ClientInitializer();
		$initializer->initialize($id, $this->view->translate('ADMIN_CLIENT_DEFAULT_TEMPLATE'), $this->view->translate('ADMIN_CLIENT_DEFAULT_WAREHOUSE'));
	}
}
