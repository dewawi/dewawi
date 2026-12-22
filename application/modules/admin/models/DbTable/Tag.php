<?php

class Admin_Model_DbTable_Tag extends DEEC_Model_DbTable_Entity
{

	protected $_name = 'tag';

	protected $_date = null;

	protected $_user = null;

	protected $_client = null;

	protected function getAccessWhere(): array
	{
		$where = parent::getAccessWhere();
		$where[] = "NOT (shopid = 0 AND ((COALESCE(module, '') = 'contacts' AND COALESCE(controller, '') = 'contact') OR (COALESCE(module, '') = 'items' AND COALESCE(controller, '') = 'item')))";
		return $where;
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

	// The tag table has no edit lock columns; a tag is saved field by field like before.
	public function lock(int $id): void
	{
	}

	public function unlock(int $id): void
	{
	}

	protected function prepareCopyData(array $data): array
	{
		$data = parent::prepareCopyData($data);
		unset($data['locked'], $data['lockedtime']);
		return $data;
	}

	public function init()
	{
		$this->_date = date('Y-m-d H:i:s');
		$this->_user = Zend_Registry::get('User');
		$this->_client = Zend_Registry::get('Client');
	}

	public function getTag($id)
	{
		$id = (int)$id;
		$row = $this->fetchRow($this->getEntityWhere($id));
		if (!$row) {
			throw new Exception("Could not find row $id");
		}
		return $row->toArray();
	}

	public function getTags($type, $parentid = null, $shopid = null)
	{
		$where = $this->getAccessWhere();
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

		$tags = array();
		foreach($data as $tag) {
			$tags[$tag->id]['id'] = $tag->id;
			$tags[$tag->id]['shopid'] = $tag->shopid;
			$tags[$tag->id]['title'] = $tag->title;
			$tags[$tag->id]['description'] = $tag->description;
			$tags[$tag->id]['footer'] = $tag->footer;
			$tags[$tag->id]['ordering'] = $tag->ordering;
		}

		return $tags;
	}

	public function addTag($data, $clientid = 0)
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

	public function updateTag($id, $data)
	{
		$data['modified'] = $this->_date;
		$data['modifiedby'] = $this->_user['id'];
		$this->updateById((int)$id, $data);
	}

	public function sortTag($id, $ordering)
	{
		$data = array();
		$data['modified'] = $this->_date;
		$data['modifiedby'] = $this->_user['id'];
		$data['ordering'] = $ordering;
		$this->updateById((int)$id, $data);
	}

	public function deleteTag($id)
	{
		$data = array();
		$data['deleted'] = 1;
		$this->updateById((int)$id, $data);
	}
}
