<?php

class Admin_Model_DbTable_User extends DEEC_Model_DbTable_Entity
{

	protected $_name = 'user';

	protected function prepareUpdateData(array $data): array
	{
		$clientId = $data['clientid'] ?? null;
		$data = parent::prepareUpdateData($data);
		if ($clientId !== null) {
			if (!filter_var($clientId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) || !array_key_exists((int)$clientId, (new Application_Model_DbTable_Client())->getAdministeredClients())) throw new DomainException('MESSAGES_USER_CLIENT_INVALID');
			$data['clientid'] = (int)$clientId;
			// An account moved to another home tenant leaves no edit lock behind, which no one here could release.
			if ($data['clientid'] !== $this->getClientId()) $data += ['locked' => 0, 'lockedtime' => null];
		}
		return $data;
	}

	/**
	 * A copy takes over the profile and, through the controller, the permissions, and is completed like a new account:
	 * deactivated, with an unknown password and without the source's address and stored SMTP password, so nobody can log
	 * in with the source's password or send with its account. Its user name is one no account has yet.
	 */
	protected function prepareCopyData(array $data): array
	{
		$username = (string)$data['username'];
		$data = parent::prepareCopyData($data);
		for ($number = 2; $this->getAdapter()->fetchOne('SELECT 1 FROM user WHERE username = ?', [$username . $number]); $number++);
		$data['username'] = $username . $number;
		$data['password'] = DEEC_Password::hash(bin2hex(random_bytes(16)));
		$data['email'] = '';
		$data['activated'] = 0;
		$data['logintime'] = null;
		// A copy never operates the installation (the column exists after migration 1.2.0/038).
		if (array_key_exists(DEEC_SystemOperator::COLUMN, $data)) $data[DEEC_SystemOperator::COLUMN] = 0;
		foreach (DEEC_Mail_Smtp::SECRETS as $field) $data[$field] = null;
		return $data;
	}

	public function getUser($id)
	{
		$id = (int)$id;
		$row = $this->fetchRow($this->getEntityWhere($id));
		if (!$row) {
			throw new Exception("Could not find row $id");
		}
		return $row->toArray();
	}

	public function getUsers()
	{
		$where = array();
		$where[] = $this->getAdapter()->quoteInto('clientid = ?', $this->_client['id']);
		$where[] = $this->getAdapter()->quoteInto('deleted = ?', 0);
		$data = $this->fetchAll($where);
		return $data;
	}
}
