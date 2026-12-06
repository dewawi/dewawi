<?php

class Application_Model_DbTable_Tagentity extends DEEC_Model_DbTable_Entity
{

	protected $_name = 'tagentity';
	protected string $parentField = 'entityid';

	protected $_date = null;

	protected $_user = null;

	protected $_client = null;

	public function integrityRows(string $module, bool $locked = false): array
	{
		$tagDb = (new Application_Model_DbTable_Tag())->setClientId($this->getClientId());
		$tagDb->requireManagement($module);
		if ($locked) $tagDb->lockCatalog($module);
		$parent = Application_Model_DbTable_Tag::internalController($module);
		$db = $this->getAdapter();
		$ownSql = "SELECT e.*, t.id AS definition_id, t.clientid AS definition_client, t.module AS definition_module,
			t.controller AS definition_controller, t.shopid AS definition_shop, t.deleted AS definition_deleted,
			p.id AS parent_id, p.clientid AS parent_client, p.deleted AS parent_deleted
			FROM tagentity e LEFT JOIN tag t ON t.id=e.tagid LEFT JOIN $parent p ON p.id=e.entityid
			WHERE e.clientid=? AND BINARY e.module=? AND BINARY e.controller=? AND e.deleted=0
			ORDER BY e.entityid,e.tagid,e.ordering,e.id";
		$reverseSql = "SELECT e.* FROM tag t JOIN tagentity e ON e.tagid=t.id AND e.deleted=0
			WHERE t.clientid=? AND BINARY t.module=? AND BINARY t.controller=? AND t.shopid=0
			AND (e.clientid<>? OR NOT(BINARY e.module<=>?) OR NOT(BINARY e.controller<=>?)) ORDER BY e.id";
		$context = [$this->getClientId(), $module, $parent];
		$suffix = $locked ? ' FOR UPDATE' : '';
		return ['own' => $db->fetchAll($ownSql . $suffix, $context), 'reverse' => $db->fetchAll($reverseSql . $suffix, array_merge($context, $context))];
	}

	public function softDeleteIntegrityRows(string $module, array $ids): void
	{
		$tagDb = (new Application_Model_DbTable_Tag())->setClientId($this->getClientId());
		$tagDb->requireManagement($module);
		$tagDb->lockCatalog($module);
		$changed = 0;
		foreach (array_chunk($ids, 500) as $chunk) {
			$changed += $this->update($this->prepareUpdateData(['deleted' => 1]), [
				$this->getAdapter()->quoteInto('id IN (?)', $chunk), $this->getAdapter()->quoteInto('clientid = ?', $this->getClientId()),
				$this->getAdapter()->quoteInto('BINARY module = ?', $module),
				$this->getAdapter()->quoteInto('BINARY controller = ?', Application_Model_DbTable_Tag::internalController($module)), 'deleted = 0',
			]);
		}
		if ($changed !== count($ids)) throw new DomainException('MESSAGES_TAG_PREVIEW_STALE', 409);
	}

	public function clearInternalTags(string $module, array $tagIds): void
	{
		$controller = Application_Model_DbTable_Tag::internalController($module);
		(new Application_Model_DbTable_Tag())->setClientId($this->getClientId())->lockCatalog($module);
		$this->update($this->prepareUpdateData(['deleted' => 1]), [
			$this->getAdapter()->quoteInto('tagid IN (?)', $tagIds), $this->getAdapter()->quoteInto('clientid = ?', $this->getClientId()),
			$this->getAdapter()->quoteInto('module = ?', $module), $this->getAdapter()->quoteInto('controller = ?', $controller), 'deleted = 0',
		]);
	}

	public function createMergedAssignments(string $module, array $parentIds, int $tagId): void
	{
		$controller = Application_Model_DbTable_Tag::internalController($module);
		$tagDb = (new Application_Model_DbTable_Tag())->setClientId($this->getClientId());
		$tagDb->requireManagement($module);
		$tagDb->lockCatalog($module);
		// Parents and existing target assignments have been checked by the locked preview.
		foreach (array_chunk($parentIds, 500) as $chunk) {
			$bind = [];
			foreach ($chunk as $parentId) array_push($bind, $tagId, $parentId, $module, $controller, $this->getClientId(), $this->_date, $this->getUserId());
			$this->getAdapter()->query('INSERT INTO tagentity (tagid,entityid,module,controller,clientid,created,createdby) VALUES ' . implode(',', array_fill(0, count($chunk), '(?,?,?,?,?,?,?)')), $bind);
		}
	}

	public function assignToParents(string $module, array $parentIds, int $tagId, bool $remove = false): array
	{
		$controller = Application_Model_DbTable_Tag::internalController($module);
		$parentIds = $this->normalizeParentIds($parentIds);
		if (!$parentIds || $tagId <= 0) throw new DomainException('MESSAGES_TAG_INVALID');
		sort($parentIds, SORT_NUMERIC);
		$tagDb = (new Application_Model_DbTable_Tag())->setClientId($this->getClientId());
		return $tagDb->transaction($module, function() use ($tagDb, $module, $controller, $parentIds, $tagId, $remove): array {
			$tagDb->selectInternal($tagId, $module, true);
			$class = ucfirst($module) . '_Model_DbTable_' . ucfirst($controller);
			$parentDb = (new $class())->setClientId($this->getClientId());
			foreach ($parentIds as $id) {
				if (!$parentDb->getByIdForUpdate($id)) throw new DomainException('MESSAGES_TAG_PARENT_INVALID');
			}
			$assigned = $this->getAssignedParentIds($parentIds, $module, $controller, $tagId, true);
			if ($remove) {
				$this->deleteForParents($assigned, $module, $controller, $tagId);
				$changed = count($assigned);
			} else {
				$missing = array_values(array_diff($parentIds, $assigned));
				foreach ($missing as $id) {
					parent::createForParent($id, $module, $controller, ['tagid' => $tagId]);
				}
				$changed = count($missing);
			}
			return ['changed' => $changed, 'unchanged' => count($parentIds) - $changed];
		});
	}

	public function assignTag(int $parentId, string $module, int $tagId = 0, ?string $newTitle = null): array
	{
		$controller = Application_Model_DbTable_Tag::internalController($module);
		$tagDb = (new Application_Model_DbTable_Tag())->setClientId($this->getClientId());
		return $tagDb->transaction($module, function() use ($parentId, $module, $controller, $tagId, $newTitle, $tagDb): array {
			if ($newTitle !== null) $tagId = $tagDb->createConfirmed($newTitle, $module);
			$this->assignToParents($module, [$parentId], $tagId);
			$row = $this->fetchRow($this->select()->where('clientid = ?', $this->getClientId())->where('module = ?', $module)
				->where('controller = ?', $controller)->where('entityid = ?', $parentId)->where('tagid = ?', $tagId)
				->where('deleted = ?', 0)->order('id ASC')->limit(1)->forUpdate());
			if (!$row) throw new RuntimeException('Tag assignment was not saved');
			return $row->toArray() + ['tag' => $tagDb->selectInternal($tagId, $module)['title']];
		});
	}

	public function deleteForParent(int $parentId, string $module): void
	{
		$controller = Application_Model_DbTable_Tag::internalController($module);
		(new Application_Model_DbTable_Tag())->setClientId($this->getClientId())->lockCatalog($module);
		$this->update($this->prepareUpdateData(['deleted' => 1]), [
			$this->getAdapter()->quoteInto('clientid = ?', $this->getClientId()),
			$this->getAdapter()->quoteInto('entityid = ?', $parentId),
			$this->getAdapter()->quoteInto('module = ?', $module),
			$this->getAdapter()->quoteInto('controller = ?', $controller),
			$this->getAdapter()->quoteInto('deleted = ?', 0),
		]);
	}

	public function init()
	{
		$this->_date = date('Y-m-d H:i:s');
		$this->_user = Zend_Registry::get('User');
		$this->_client = Zend_Registry::get('Client');
	}

	public function hasChildren(int $id, array $row = []): bool
	{
		return false;
	}

	public function getTagEntities($module, $controller, $id)
	{
		$tags = $this->fetchAll(
			$this->select()
				->setIntegrityCheck(false)
				->from(array('t' => 'tagentity'))
				->joinLeft(
					array('tag' => 'tag'),
					't.tagid = tag.id AND tag.clientid = t.clientid AND tag.module = t.module AND tag.controller = t.controller AND tag.shopid = 0 AND tag.deleted = 0',
					array('title as tag')
				)
				->group('t.id')
				->where('t.entityid = ?', $id)
				->where('t.module = ?', $module)
				->where('t.controller = ?', $controller)
				->where('t.clientid = ?', $this->getClientId())
				->where('t.deleted = ?', 0)
				->order(array('t.ordering ASC', 't.id ASC'))
		);
		return $tags->toArray();
	}

	public function getTagEntitiesForParents(string $module, string $controller, array $ids): array
	{
		$ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function(int $id): bool {
			return $id > 0;
		})));

		if (!$ids) {
			return [];
		}

		$rows = $this->fetchAll(
			$this->select()
				->setIntegrityCheck(false)
				->from(['t' => 'tagentity'])
				->join(
					['tag' => 'tag'],
					't.tagid = tag.id AND tag.clientid = t.clientid AND tag.module = t.module AND tag.controller = t.controller AND tag.shopid = 0 AND tag.deleted = 0',
					['title AS tag']
				)
				->where('t.entityid IN (?)', $ids)
				->where('t.module = ?', $module)
				->where('t.controller = ?', $controller)
				->where('t.clientid = ?', $this->getClientId())
				->where('t.deleted = ?', 0)
				->order(['t.entityid ASC', 't.ordering ASC', 't.id ASC'])
		);

		$tags = [];

		foreach($rows as $row) {
			$tags[(int)$row->entityid][] = $row->toArray();
		}

		return $tags;
	}

	public function existsForParent(int $parentId, string $module, string $controller, int $tagId, int $excludeId = 0): bool
	{
		$select = $this->select()
			->from($this->_name, ['id'])
			->where('entityid = ?', $parentId)
			->where('module = ?', $module)
			->where('controller = ?', $controller)
			->where('tagid = ?', $tagId)
			->where('clientid = ?', $this->getClientId())
			->where('deleted = ?', 0)
			->limit(1);

		if ($excludeId > 0) {
			$select->where('id != ?', $excludeId);
		}

		return (bool)$this->fetchRow($select);
	}

	public function getAssignedParentIds(array $parentIds, string $module, string $controller, int $tagId, bool $forUpdate = false): array
	{
		$parentIds = $this->normalizeParentIds($parentIds);

		if (!$parentIds || $tagId <= 0) {
			return [];
		}

		$rows = $this->fetchAll(
			$this->select()
				->from($this->_name, ['entityid'])
				->where('entityid IN (?)', $parentIds)
				->where('module = ?', $module)
				->where('controller = ?', $controller)
				->where('tagid = ?', $tagId)
				->where('clientid = ?', $this->getClientId())
				->where('deleted = ?', 0)
				->forUpdate($forUpdate)
		);

		$assigned = [];

		foreach($rows as $row) {
			$assigned[(int)$row->entityid] = true;
		}

		return array_keys($assigned);
	}

	public function deleteForParents(array $parentIds, string $module, string $controller, int $tagId): int
	{
		$parentIds = $this->normalizeParentIds($parentIds);

		if (!$parentIds || $tagId <= 0) {
			return 0;
		}

		return $this->update(
			$this->prepareUpdateData(['deleted' => 1]),
			[
				$this->getAdapter()->quoteInto('entityid IN (?)', $parentIds),
				$this->getAdapter()->quoteInto('module = ?', $module),
				$this->getAdapter()->quoteInto('controller = ?', $controller),
				$this->getAdapter()->quoteInto('tagid = ?', $tagId),
				$this->getAdapter()->quoteInto('clientid = ?', $this->getClientId()),
				$this->getAdapter()->quoteInto('deleted = ?', 0),
			]
		);
	}

	private function normalizeParentIds(array $parentIds): array
	{
		return array_values(array_unique(array_filter(array_map('intval', $parentIds), static function(int $id): bool {
			return $id > 0;
		})));
	}

	public function addTagEntity($data)
	{
		if (Application_Model_DbTable_Tag::isInternal($data)) {
			return $this->assignTag((int)($data['entityid'] ?? 0), $data['module'], (int)($data['tagid'] ?? 0))['id'];
		}
		$data['clientid'] = $this->getClientId();
		$data['created'] = $this->_date;
		$data['createdby'] = $this->_user['id'];
		$this->insert($data);
		return $this->getAdapter()->lastInsertId();
	}

	public function updateTagEntity($id, $data)
	{
		throw new DomainException('MESSAGES_TAG_CONFIRM_REQUIRED');
	}

	public function deleteTagEntity($id)
	{
		$row = $this->getById((int)$id);
		if (!$row) return;
		if (Application_Model_DbTable_Tag::isInternal($row)) {
			(new Application_Model_DbTable_Tag())->setClientId($this->getClientId())->transaction($row['module'], function() use ($id): void {
				$this->deleteById((int)$id);
			});
		} else $this->deleteById((int)$id);
	}
}
