<?php

class Admin_Model_DbTable_Shop extends DEEC_Model_DbTable_Entity
{

	protected $_name = 'shop';

	protected $_date = null;

	protected $_user = null;

	protected $_client = null;

	public function init()
	{
		$this->_date = date('Y-m-d H:i:s');
		$this->_user = Zend_Registry::get('User');
		$this->_client = Zend_Registry::get('Client');
	}

	public function getById(int $id): ?array
	{
		$data = parent::getById($id);
		if (!$data) return $data;
		// Only the state of the stored sending password leaves the model, never the password or its ciphertext.
		$data['smtpstate'] = DEEC_Mail_Smtp::formState('shop', $data);
		return ['smtppass' => ''] + array_diff_key($data, array_flip(DEEC_Mail_Smtp::SECRETS));
	}

	// A copy never takes over the sending password: it is encrypted for the original shop.
	// It starts unpublished without an address, so it cannot take over or block the original site.
	protected function prepareCopyData(array $data): array
	{
		unset($data['smtpstate']);
		$data['url'] = null;
		$data['activated'] = 0;
		$data['indexable'] = 0;
		return parent::prepareCopyData($data);
	}

	public function getShop($id)
	{
		$id = (int)$id;
		$row = $this->fetchRow($this->getEntityWhere($id));
		if (!$row) {
			throw new Exception("Could not find row $id");
		}
		return $row->toArray();
	}

	public function getShops()
	{
		$where = array();
		$where[] = $this->getAdapter()->quoteInto('clientid = ?', $this->_client['id']);
		$where[] = $this->getAdapter()->quoteInto('deleted = ?', 0);
		$data = $this->fetchAll($where);
		return $data;
	}


	public function addShop($data)
	{
		$data['created'] = $this->_date;
		$data['createdby'] = $this->_user['id'];
		$this->insert($data);
		return $this->getAdapter()->lastInsertId();
	}

	public function updateShop($id, $data)
	{
		$data['modified'] = $this->_date;
		$data['modifiedby'] = $this->_user['id'];
		$this->updateById((int)$id, $data);
	}

	public function deleteShop($id)
	{
		$data = array();
		$data['deleted'] = 1;
		$this->updateById((int)$id, $data);
	}

	public function getSelectOptions(): array
	{
		$options = [];

		foreach ($this->getShops() as $shop) {
			$options[$shop->id] = $shop->title;
		}

		return $options;
	}
}
