<?php

class Application_Model_DbTable_Taxrate extends Zend_Db_Table_Abstract
{

	protected $_name = 'taxrate';

	protected $_date = null;

	protected $_user = null;

	protected $_client = null;

	public function init()
	{
		$this->_date = date('Y-m-d H:i:s');
		$this->_user = Zend_Registry::get('User');
		$this->_client = Zend_Registry::get('Client');
	}

	public function getTaxrate($id)
	{
		$id = (int)$id;
		$row = $this->fetchRow('id = ' . $id);
		if(!$row) {
			throw new Exception("Could not find row $id");
		}
		return $row->toArray();
	}

	public function getPrimaryTaxrate()
	{
		$where = array();
		$where[] = $this->getAdapter()->quoteInto('clientid = ?', $this->_client['id']);
		$where[] = $this->getAdapter()->quoteInto('deleted = ?', 0);
		$data = $this->fetchRow($where, 'ordering');
		if(!$data) {
			throw new Exception("Could not find tax rate");
		}
		return $data->toArray();
	}

	public function getTaxrates()
	{
		$where = array();
		$where[] = $this->getAdapter()->quoteInto('clientid = ?', $this->_client['id']);
		$where[] = $this->getAdapter()->quoteInto('deleted = ?', 0);
		$data = $this->fetchAll($where);

		$taxrates = array();
		foreach($data as $taxrate) {
			$taxrates[$taxrate->id] = $taxrate->rate;
		}
		return $taxrates;
	}

	// Labels of the tax rate select, like "MwSt. (19 %)"; getTaxrates() keeps the stored rates for the calculations.
	public function getSelectOptions(): array
	{
		$where = array();
		$where[] = $this->getAdapter()->quoteInto('clientid = ?', $this->_client['id']);
		$where[] = $this->getAdapter()->quoteInto('deleted = ?', 0);

		$options = array();
		foreach($this->fetchAll($where, ['ordering', 'id']) as $taxrate) {
			$rate = Zend_Locale_Format::toNumber((float)$taxrate->rate, ['locale' => Zend_Registry::get('Zend_Locale')]) . ' %';
			$options[$taxrate->id] = trim((string)$taxrate->name) !== '' ? $taxrate->name . ' (' . $rate . ')' : $rate;
		}
		return $options;
	}
}
