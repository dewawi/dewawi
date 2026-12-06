<?php

class Admin_Model_DbTable_Tagentity extends DEEC_Model_DbTable_Entity
{

	protected $_name = 'tagentity';

	protected $_date = null;

	protected $_user = null;

	protected $_client = null;

	protected function getAccessWhere(): array
	{
		return array_merge(parent::getAccessWhere(), ["NOT ((COALESCE(module,'')='contacts' AND COALESCE(controller,'')='contact') OR (COALESCE(module,'')='items' AND COALESCE(controller,'')='item'))"]);
	}

	public function create(array $data): int
	{
		if (Application_Model_DbTable_Tag::isInternal($data)) throw new DomainException('MESSAGES_TAG_ADMIN_RESERVED');
		return parent::create($data);
	}

	public function updateById(int $id, array $data): void
	{
		$row = $this->getById($id);
		if ($row && Application_Model_DbTable_Tag::isInternal(array_replace($row, $data))) throw new DomainException('MESSAGES_TAG_ADMIN_RESERVED');
		parent::updateById($id, $data);
	}

	public function init()
	{
		$this->_date = date('Y-m-d H:i:s');
		$this->_user = Zend_Registry::get('User');
		$this->_client = Zend_Registry::get('Client');
	}

	public function getTagentity($id)
	{
		$id = (int)$id;
		$row = $this->fetchRow($this->getEntityWhere($id));
		if (!$row) {
			throw new Exception("Could not find row $id");
		}
		return $row->toArray();
	}

	public function getTagentities($type, $parentid = null, $shopid = null)
	{
		$where = array();
		if($parentid !== null) {
			//$where[] = $this->getAdapter()->quoteInto('parentid = ?', $parentid);
		}
		$shopid = 100;
		if($shopid !== null) {
			$where[] = $this->getAdapter()->quoteInto('shopid = ?', $shopid);
		}
		//$where[] = $this->getAdapter()->quoteInto('type = ?', $type);
		$where[] = $this->getAdapter()->quoteInto('clientid = ?', $this->_client['id']);
		$where[] = $this->getAdapter()->quoteInto('deleted = ?', 0);
		$data = $this->fetchAll($where, 'ordering');

		$categories = array();
		foreach($data as $tagentity) {
			$categories[$tagentity->id]['id'] = $tagentity->id;
			//$categories[$tagentity->id]['type'] = $tagentity->type;
			$categories[$tagentity->id]['title'] = $tagentity->title;
			//$categories[$tagentity->id]['image'] = $tagentity->image;
			$categories[$tagentity->id]['description'] = $tagentity->description;
			$categories[$tagentity->id]['footer'] = $tagentity->footer;
			$categories[$tagentity->id]['ordering'] = $tagentity->ordering;
		}

		return $categories;
	}

	public function getTagentitiesByTag($tagid)
	{
		$where = array();
		$where[] = $this->getAdapter()->quoteInto('tagid = ?', $tagid);
		$where[] = $this->getAdapter()->quoteInto('clientid = ?', $this->_client['id']);
		$where[] = $this->getAdapter()->quoteInto('deleted = ?', 0);
		$data = $this->fetchAll($where, 'ordering');
		return $data->toArray();
	}

	public function addTagentity($data, $clientid = 0)
	{
		if (Application_Model_DbTable_Tag::isInternal($data)) throw new DomainException('MESSAGES_TAG_ADMIN_RESERVED');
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

	public function updateTagentity($id, $data)
	{
		$data['modified'] = $this->_date;
		$data['modifiedby'] = $this->_user['id'];
		$this->updateById((int)$id, $data);
	}

	public function sortTagentity($id, $ordering)
	{
		$data = array();
		$data['modified'] = $this->_date;
		$data['modifiedby'] = $this->_user['id'];
		$data['ordering'] = $ordering;
		$this->updateById((int)$id, $data);
	}

	public function deleteTagentity($id)
	{
		$data = array();
		$data['deleted'] = 1;
		$this->updateById((int)$id, $data);
	}
}
