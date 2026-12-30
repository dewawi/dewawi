<?php

class Admin_Model_DbTable_Textblock extends DEEC_Model_DbTable_Entity
{

	protected $_name = 'textblock';

	// The table has no deleted column (install/config/structure.sql).
	protected ?string $deletedField = null;

	protected $_date = null;

	protected $_user = null;

	protected $_client = null;

	public function init()
	{
		$this->_date = date('Y-m-d H:i:s');
		$this->_user = Zend_Registry::get('User');
		$this->_client = Zend_Registry::get('Client');
	}

	public function addTextblock($data, $clientid = 0)
	{
		if(isset($data['id'])) unset($data['id']);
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
}
