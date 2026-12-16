<?php

class Admin_Model_DbTable_Config extends DEEC_Model_DbTable_Entity
{
	protected $_name = 'config';
	protected ?string $deletedField = null;

	public function getById(int $id): ?array
	{
		$data = parent::getById($id);

		if ($data) {
			// Only the state of the stored sending password leaves the model, never the password or its ciphertext.
			$data['smtpstate'] = DEEC_Mail_Smtp::formState('client', $data);
			$data = array_diff_key($data, array_flip(DEEC_Mail_Smtp::SECRETS));
			$data['smtppass'] = '';
		}

		return $data;
	}

	public function getConfig($id)
	{
		$id = (int)$id;
		$row = $this->fetchRow($this->getEntityWhere($id));
		if (!$row) {
			throw new Exception("Could not find row $id");
		}
		return $row->toArray();
	}

	public function getConfigByClientID($clientid)
	{
		$clientid = (int)$clientid;
		$row = $this->fetchRow('clientid = ' . $clientid);
		if (!$row) {
			throw new Exception("Could not find row $clientid");
		}
		return $row->toArray();
	}

	public function getConfigs()
	{
		$where = array();
		$where[] = $this->getAdapter()->quoteInto('clientid = ?', $this->_client['id']);
		$data = $this->fetchAll($where);
		return $data;
	}

	public function addConfig($data, $clientid = 0)
	{
		$data['created'] = $this->_date;
		$data['createdby'] = $this->_user['id'];
		if($clientid) {
			$data['clientid'] = $clientid;
		} else {
			$data['clientid'] = $this->_client['id'];
		}
		$this->insert($data);
		return $this->getAdapter()->lastInsertId();
	}

	public function updateConfig($id, $data)
	{
		$data['modified'] = $this->_date;
		$data['modifiedby'] = $this->_user['id'];
		$this->updateById((int)$id, $data);
	}

	public function deleteConfig($id)
	{
		$data = array();
		$data['deleted'] = 1;
		$this->updateById((int)$id, $data);
	}
}
