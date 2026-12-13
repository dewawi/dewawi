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

	protected function getEditToolbar()
	{
		return null;
	}

	protected function beforeEditSave(array $values, array $row): array
	{
		if (array_key_exists('smtppass', $values) && $values['smtppass'] === null) {
			unset($values['smtppass']);
		} elseif (array_key_exists('smtppass', $values)) {
			// Records which server and account the sending password was entered for (reuse for the inbox).
			$values['smtpbinding'] = (string)$values['smtppass'] !== '' ? DEEC_Mail_Credentials::smtpBinding('client', (int)$row['clientid'], array_merge($row, $values)) : null;
		}

		return $values;
	}
}
