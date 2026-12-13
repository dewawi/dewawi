<?php

class Admin_ConfigController extends DEEC_Controller_AdminAction
{
	public function indexAction()
	{
		$configDb = new Admin_Model_DbTable_Config();
		$config = $configDb->getConfigByClientID((int)$this->view->client['id']);

		return $this->_helper->redirector->gotoSimple('edit', 'config', 'admin', [
			'id' => (int)$config['id'],
		]);
	}

	public function editAction()
	{
		$result = parent::editAction();
		// The password field always renders empty, also after a failed save; only the state is shown.
		if (isset($this->view->form) && $this->view->form instanceof DEEC_Form) {
			$row = $this->getDb()->getById((int)$this->_getParam('id', 0));
			DEEC_Mail_Smtp::prepareForm($this->view->form, $row['smtpstate'] ?? 'none', 'ADMIN_');
		}
		return $result;
	}

	protected function getEditToolbar()
	{
		return null;
	}

	protected function beforeEditSave(array $values, array $row): array
	{
		return DEEC_Mail_Smtp::values(Zend_Db_Table::getDefaultAdapter(), 'client', $row, $values);
	}

	protected function afterEditSave(int $id, array $values, array $oldRow): void
	{
		if (array_intersect_key($values, array_flip(['smtphost', 'smtpport', 'smtpauth', 'smtpsecure', 'smtpuser', 'smtpcredential', 'smtppass'])))
			$this->setSaveFields(DEEC_Mail_Smtp::saveFields($this->getDb()->getById($id)['smtpstate'], 'ADMIN_', [$this->view, 'translate']));
	}

	protected function isPublicUrlError(string $message): bool
	{
		return str_starts_with($message, 'MESSAGES_SMTP_') || parent::isPublicUrlError($message);
	}
}
