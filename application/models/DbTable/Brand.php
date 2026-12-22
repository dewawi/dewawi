<?php

class Application_Model_DbTable_Brand extends DEEC_Model_DbTable_Entity
{
	protected $_name = 'brand';

	public function getSelectOptions(): array
	{
		$select = $this->select()->from($this->_name, ['id', 'name'])->where('clientid = ?', $this->getClientId())->where('deleted = 0')->order(['name', 'id']);
		return $this->getAdapter()->fetchPairs($select);
	}
}
