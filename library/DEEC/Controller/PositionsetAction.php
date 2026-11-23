<?php

abstract class DEEC_Controller_PositionsetAction extends DEEC_Controller_PositionAction
{
	protected function shouldPrepareAttachmentDirectory(): bool { return false; }

	protected function validatePositionParams(array $params): void
	{
		parent::validatePositionParams($params);
		if ($params['type'] !== 'pos' || !in_array($this->getPositionModule(), ['sales', 'purchases', 'processes'], true)) {
			throw new InvalidArgumentException('Invalid document position set context');
		}
	}

	protected function lockSet(array $params): array
	{
		$row = $this->getPositionSetDb()->getByIdForUpdate($params['id']);
		if (!$row || (int)$row['parentid'] !== $params['parentid']) throw new RuntimeException('Invalid position set parent');
		return $row;
	}

	protected function mutateSet(callable $operation)
	{
		$this->disableView();
		if (!$this->getRequest()->isPost()) {
			$this->getResponse()->setHttpResponseCode(405)->setHeader('Allow', 'POST', true);
			return $this->sendPositionError('MESSAGES_INVALID_REQUEST');
		}
		$params = $this->getPositionParams();
		try { $this->validatePositionParams($params); }
		catch (InvalidArgumentException $exception) { return $this->sendPositionError('MESSAGES_INVALID_REQUEST'); }
		$adapter = $this->getParentDb()->getAdapter();
		$adapter->beginTransaction();
		try {
			$this->lockPositionParent($params);
			$result = $operation($params);
			$adapter->commit();
		} catch (Throwable $exception) {
			$adapter->rollBack();
			return $this->sendPositionError('save_failed');
		}
		return $this->_helper->json($result);
	}

	public function addAction()
	{
		return $this->mutateSet(function (array $params): array {
			$db = $this->getPositionSetDb();
			$sets = $db->getPositionSets($params['parentid']);
			$ordering = 0;
			foreach ($sets as $set) $ordering = max($ordering, (int)$set->ordering);
			$id = $db->addPositionSet(['parentid' => $params['parentid'], 'title' => '', 'image' => '', 'description' => '', 'ordering' => $ordering + 1]);
			return ['ok' => true, 'id' => (int)$id, 'reloadPositions' => true];
		});
	}

	public function editAction()
	{
		return $this->mutateSet(function (array $params): array {
			$this->lockSet($params);
			$post = (array)$this->getRequest()->getPost();
			if (array_keys($post) !== ['title'] || !is_string($post['title']) || mb_strlen($post['title']) > 255) throw new InvalidArgumentException('Invalid set title');
			$this->getPositionSetDb()->updatePositionSet($params['id'], ['title' => $post['title']]);
			return ['ok' => true, 'id' => $params['id'], 'title' => $post['title'], 'reloadPositions' => false];
		});
	}

	public function copyAction()
	{
		return $this->mutateSet(function (array $params): array {
			$row = $this->lockSet($params);
			$db = $this->getPositionSetDb();
			foreach ($db->getPositionSets($params['parentid']) as $set) {
				if ((int)$set->ordering > (int)$row['ordering']) $db->sortPositionSet($set->id, (int)$set->ordering + 1);
			}
			unset($row['id'], $row['created'], $row['createdby'], $row['modified'], $row['modifiedby']);
			$row['ordering']++;
			$id = (int)$db->addPositionSet($row);
			$positions = $this->getPositionDb()->getPositions($params['parentid'], $params['id']);
			$calculation = $this->_helper->Position->copyPositions($positions, $params['parentid'], $this->getPositionModule(), $params['parent'], $this->_date, $id);
			return array_replace($calculation['locale'], ['ok' => true, 'id' => $id, 'calculation' => $calculation['locale'], 'reloadPositions' => true]);
		});
	}

	protected function normalizeSetOrdering(array $params): void
	{
		$db = $this->getPositionSetDb();
		$ordering = 1;
		foreach ($db->getPositionSets($params['parentid']) as $set) $db->sortPositionSet($set->id, $ordering++);
	}

	public function sortAction()
	{
		return $this->mutateSet(function (array $params): array {
			$this->lockSet($params);
			$db = $this->getPositionSetDb();
			$ids = [];
			foreach ($db->getPositionSets($params['parentid']) as $set) $ids[] = (int)$set->id;
			$current = array_search($params['id'], $ids, true);
			$target = $this->_getParam('ordering', $this->_getParam('direction'));
			if ($target === 'up' || $target === 'down') $index = $current + ($target === 'up' ? -1 : 1);
			elseif (filter_var($target, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false) $index = (int)$target - 1;
			else throw new InvalidArgumentException('Invalid set ordering');
			array_splice($ids, $current, 1);
			array_splice($ids, max(0, min(count($ids), $index)), 0, [$params['id']]);
			foreach ($ids as $index => $id) $db->sortPositionSet($id, $index + 1);
			return ['ok' => true, 'reloadPositions' => true];
		});
	}

	// Remove the grouping while retaining all positions. Destructive deletion stays separate.
	public function applyAction()
	{
		return $this->mutateSet(function (array $params): array {
			$this->lockSet($params);
			if (!(new DEEC_Permission((array)Zend_Registry::get('User')))->hasDeletePermission(new Zend_Controller_Request_Simple('delete', 'positionset', $this->getPositionModule(), ['parent' => $params['parent']]))) throw new RuntimeException('Position set access denied');
			$db = $this->getPositionDb();
			foreach ($db->getPositions($params['parentid'], $params['id'], 0) as $position) $db->movePositionToSet((int)$position->id, 0);
			$this->getPositionSetDb()->deletePositionSet($params['id']);
			$this->normalizeSetOrdering($this->getPositionParams());
			$calculation = $this->calculatePositionsParent($params);
			return array_replace($calculation['locale'], ['ok' => true, 'calculation' => $calculation['locale'], 'reloadPositions' => true]);
		});
	}

	public function deleteAction()
	{
		$this->disableView();
		$request = $this->getRequest();
		if (!$request->isPost()) {
			$this->getResponse()->setHttpResponseCode(405)->setHeader('Allow', 'POST', true);
			return $this->sendPositionError('MESSAGES_INVALID_REQUEST');
		}
		if ($request->getPost('delete') !== 'Yes') {
			$this->getResponse()->setHttpResponseCode(400);
			return $this->sendPositionError('MESSAGES_INVALID_REQUEST');
		}
		if (!(new DEEC_Permission((array)Zend_Registry::get('User')))->hasDeletePermission($request)) {
			$this->getResponse()->setHttpResponseCode(403);
			return $this->sendPositionError('MESSAGES_ACCESS_DENIED');
		}
		$params = $this->getPositionParams();
		try {
			$this->validatePositionParams($params);
			foreach ([$this->_getParam('parentid'), $request->getPost('parentid'), $request->getPost('id')] as $value) {
				if (is_array($value)) throw new InvalidArgumentException('Expected a single identifier');
				self::normalizeDeleteIds($value);
			}
			if ((int)$request->getPost('parentid') !== $params['parentid']) throw new InvalidArgumentException('Invalid position set parent');
			$params['id'] = (int)$request->getPost('id');
		} catch (InvalidArgumentException $exception) {
			$this->getResponse()->setHttpResponseCode(400);
			return $this->sendPositionError('MESSAGES_INVALID_REQUEST');
		}
		$adapter = $this->getParentDb()->getAdapter();
		$adapter->beginTransaction();
		try {
			$this->lockPositionParent($params);
			$this->lockSet($params);
			$db = $this->getPositionDb();
			$positions = $db->getPositions($params['parentid'], $params['id'])->toArray();
			$db->deletePositions(array_column($positions, 'id'), false);
			$this->getPositionSetDb()->deletePositionSet($params['id']);
			$this->normalizeSetOrdering($params);
			$calculation = $this->calculatePositionsParent($params);
			$adapter->commit();
		} catch (Throwable $exception) {
			$adapter->rollBack();
			$this->getResponse()->setHttpResponseCode($exception instanceof RuntimeException ? 409 : 500);
			return $this->sendPositionError('MESSAGES_CANNOT_BE_DELETED');
		}
		return $this->_helper->json(array_replace($calculation['locale'], ['ok' => true, 'calculation' => $calculation['locale'], 'reloadPositions' => true]));
	}
}
