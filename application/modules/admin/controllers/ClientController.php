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

	protected function afterCreate(int $id, array $data): void
	{
		$initializer = new Admin_Model_Service_ClientInitializer();
		$initializer->initialize($id);
	}
}
