<?php

class Ebay_Model_DbTable_Account extends DEEC_Model_DbTable_Entity
{

	protected $_name = 'ebayaccount';

	// Settings users edit in the account list. Tokens, application keys and upload servers are maintained only on the server.
	public const FIELDS = ['userid', 'locale', 'measurementsystem', 'shippingpolicy', 'paymentpolicy', 'returnpolicy'];

	protected $_date = null;

	protected $_user = null;

	protected $_client = null;

	public function init()
	{
		$this->_date = date('Y-m-d H:i:s');
		$this->_user = Zend_Registry::get('User');
		$this->_client = Zend_Registry::get('Client');
	}

	public function getAccount($id)
	{
		$id = (int)$id;
		$where = array();
		$where[] = $this->getAdapter()->quoteInto('id = ?', $id);
		$where[] = $this->getAdapter()->quoteInto('clientid = ?', $this->_client['id']);
		$data = $this->fetchRow($where);
		return $data ? $data->toArray() : $data;
	}

	// The account as the browser receives it, without tokens, keys or upload credentials.
	public function getPublicAccount($id): ?array
	{
		$account = $this->getAccount($id);
		return $account ? array_intersect_key($account, array_flip(array_merge(['id', 'created', 'modified'], self::FIELDS))) : null;
	}

	public function getAccountByUserID($userid)
	{
		$where = array();
		$where[] = $this->getAdapter()->quoteInto('userid = ?', $userid);
		$where[] = $this->getAdapter()->quoteInto('clientid = ?', $this->_client['id']);
		$data = $this->fetchRow($where);
		return $data ? $data->toArray() : $data;
	}

	public function getAccounts($ids)
	{
		$where = $this->getAdapter()->quoteInto('sku IN (?)', $ids);
		$data = $this->fetchAll($where);
		if (!$row) {
			throw new Exception("Could not find row $ids");
		}
		return $row->toArray();
	}

	public function addAccount($data)
	{
		$data['clientid'] = $this->_client['id'];
		$data['created'] = $this->_date;
		$data['createdby'] = $this->_user['id'];
		return $this->create($data);
	}

	public function updateAccount($id, $data)
	{
		$id = (int)$id;
		$data['modified'] = $this->_date;
		$data['modifiedby'] = $this->_user['id'];
		$this->updateById($id, $data);
	}

	public function lock($id): void
	{
		$id = (int)$id;
		$data = array();
		$data['locked'] = $this->_user['id'];
		$data['lockedtime'] = $this->_date;
		$this->updateById($id, $data);
	}

	public function unlock($id): void
	{
		$id = (int)$id;
		$data = array('locked' => 0);
		$this->updateById($id, $data);
	}

	public function deleteAccount($itemid)
	{
		$itemid = (int)$itemid;
		$where = $this->getAccessWhere();
		$where[] = $this->getAdapter()->quoteInto('itemid = ?', $itemid);
		$this->delete($where);
	}
}
