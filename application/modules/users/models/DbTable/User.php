<?php

class Users_Model_DbTable_User extends Zend_Db_Table_Abstract
{

	protected $_name = 'user';

	protected $_date = null;

	protected $_user = null;

	protected $_client = null;

	public function init()
	{
		$this->_date = date('Y-m-d H:i:s');
		if(Zend_Registry::isRegistered('User')) $this->_user = Zend_Registry::get('User');
		if(Zend_Registry::isRegistered('Client')) $this->_client = Zend_Registry::get('Client');
	}

	public function getUser($id)
	{
		$id = (int)$id;
		$row = $this->fetchRow('id = ' . $id);
		if (!$row) {
			throw new Exception("Could not find row $id");
		}
		return $row->toArray();
	}

	public function getActiveUserById(int $id): ?array
	{
		$row = $this->fetchRow(
			$this->select()
				->where('id = ?', $id)
				->where('activated = ?', 1)
				->where('deleted = ?', 0)
		);

		return $row ? $row->toArray() : null;
	}

	public function getUsers()
	{
		$data = $this->fetchAll(
			$this->select()
				->where('clientid = ?', $this->_client['id'])
				->where('deleted = ?', 0)
				->from($this->_name, array('id', 'name'))
		);
		$users = array();
		foreach ($data as $user) {
			$users[$user['id']] = $user['name'];
		}
		return $users;
	}

	public function getUserByEmail($email)
	{
		return $this->fetchRow(
			$this->select()
				->where('email = ?', $email)
				->where('deleted = ?', 0)
		);
	}

	public function getUserByUsername($username)
	{
		return $this->fetchRow(
			$this->select()
				->where('username = ?', $username)
				->where('deleted = ?', 0)
		);
	}

	public function updateUser($id, $data, $modifiedby = null)
	{
		$id = (int)$id;
		$data['modified'] = $this->_date;
		$data['modifiedby'] = $modifiedby ? $modifiedby : $this->_user['id'];
		$where = $this->getAdapter()->quoteInto('id = ?', $id);
		$this->update($data, $where);
	}

	/**
	 * Stores a new password hash only while the current one is unchanged, so that a rehash at login or a second
	 * change cannot overwrite a password changed in the meantime. Rehashes keep the modification fields.
	 */
	public function replacePassword(int $id, string $current, string $hash, ?int $modifiedby = null): bool
	{
		$data = ['password' => $hash];
		if($modifiedby) {
			$data['modified'] = $this->_date;
			$data['modifiedby'] = $modifiedby;
		}
		return $this->update($data, ['id = ?' => $id, 'password = ?' => $current]) === 1;
	}

	public function updateLoginTime($id)
	{
		$id = (int)$id;
		$data['logintime'] = $this->_date;
		$where = $this->getAdapter()->quoteInto('id = ?', $id);
		$this->update($data, $where);
	}

	public function lock($id)
	{
		$id = (int)($this->_user['id'] ?? 0);
		$data = array();
		$data['locked'] = $this->_user['id'];
		$data['lockedtime'] = $this->_date;
		$where = $this->getAdapter()->quoteInto('id = ?', $id);
		$this->update($data, $where);
	}

	public function unlock($id)
	{
		$id = (int)($this->_user['id'] ?? 0);
		$data = array('locked' => 0);
		$where = $this->getAdapter()->quoteInto('id = ?', $id);
		$this->update($data, $where);
	}

	public function getSelectOptions()
	{
		return $this->getUsers();
	}
}
