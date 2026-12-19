<?php

class Admin_Model_DbTable_Page extends DEEC_Model_DbTable_Entity
{

	protected $_name = 'page';

	protected $_date = null;

	protected $_user = null;

	protected $_client = null;

	public function init()
	{
		$this->_date = date('Y-m-d H:i:s');
		$this->_user = Zend_Registry::get('User');
		$this->_client = Zend_Registry::get('Client');
	}

	// A copy starts unpublished and never becomes a second start page of its site.
	protected function prepareCopyData(array $data): array
	{
		$data['activated'] = 0;
		if (($data['type'] ?? '') === 'home') $data['type'] = '';
		return parent::prepareCopyData($data);
	}

	public function getPage($id)
	{
		$id = (int)$id;
		$row = $this->fetchRow($this->getEntityWhere($id));
		if (!$row) {
			throw new Exception("Could not find row $id");
		}
		return $row->toArray();
	}

	public function getPages($type, $parentid = null, $shopid = null)
	{
		$where = array();
		if($parentid !== null) {
			//$where[] = $this->getAdapter()->quoteInto('parentid = ?', $parentid);
		}
		if($shopid !== null) {
			$where[] = $this->getAdapter()->quoteInto('shopid = ?', $shopid);
		}
		//$where[] = $this->getAdapter()->quoteInto('type = ?', $type);
		$where[] = $this->getAdapter()->quoteInto('clientid = ?', $this->_client['id']);
		$where[] = $this->getAdapter()->quoteInto('deleted = ?', 0);
		$data = $this->fetchAll($where, 'ordering');

		$categories = array();
		foreach($data as $page) {
			$categories[$page->id]['id'] = $page->id;
			//$categories[$page->id]['type'] = $page->type;
			$categories[$page->id]['title'] = $page->title;
			$categories[$page->id]['slug'] = $page->slug;
			$categories[$page->id]['image'] = $page->image;
			$categories[$page->id]['content'] = $page->content;
			$categories[$page->id]['footer'] = $page->footer;
			$categories[$page->id]['ordering'] = $page->ordering;
		}

		return $categories;
	}

	public function getPagesByShopId(int $shopId): array
	{
		$select = $this->select()
			->setIntegrityCheck(false)
			->from(['p' => $this->_name], ['p.*', 'slug' => 'sl.slug'])
			->joinLeft(
				['sl' => 'slug'],
				"sl.clientid = p.clientid AND sl.shopid = p.shopid AND sl.module = 'shops' AND sl.controller = 'page' AND sl.entityid = p.id AND sl.deleted = 0",
				[]
			)
			->where('p.shopid = ?', $shopId)
			->where('p.clientid = ?', $this->getClientId())
			->where('p.deleted = ?', 0)
			->order('p.ordering ASC')
			->order('p.title ASC');

		return $this->fetchAll($select)->toArray();
	}

	public function addPage($data, $clientid = 0)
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

	public function updatePage($id, $data)
	{
		$data['modified'] = $this->_date;
		$data['modifiedby'] = $this->_user['id'];
		$this->updateById((int)$id, $data);
	}

	public function sortPage($id, $ordering)
	{
		$data = array();
		$data['modified'] = $this->_date;
		$data['modifiedby'] = $this->_user['id'];
		$data['ordering'] = $ordering;
		$this->updateById((int)$id, $data);
	}

	public function deletePage($id)
	{
		$data = array();
		$data['deleted'] = 1;
		$this->updateById((int)$id, $data);
	}

	public function getSelectOptions(int $shopId = 0, int $excludeId = 0): array
	{
		$select = $this->select()
			->where('clientid = ?', $this->getClientId())
			->where('deleted = ?', 0);

		if ($shopId > 0) {
			$select->where('shopid = ?', $shopId);
		}

		if ($excludeId > 0) {
			$select->where('id != ?', $excludeId);
		}

		$select
			->order('ordering ASC')
			->order('title ASC');

		$options = [];

		foreach ($this->fetchAll($select)->toArray() as $row) {
			$options[(string)$row['id']] = $shopId > 0 ? (string)$row['title'] : $row['shopid'].':'.(string)$row['title'];
		}

		return $options;
	}
}
