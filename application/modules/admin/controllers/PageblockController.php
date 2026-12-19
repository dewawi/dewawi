<?php

class Admin_PageblockController extends DEEC_Controller_AdminAction
{
	protected string $blockType = '';

	protected function buildIndexView(): void
	{
		$this->_helper->redirector->gotoSimple('index', 'page');
	}

	// The breadcrumbs name the website, page and parent block and lead back to each of them.
	protected function buildEditViewModel(int $id, array $row): array
	{
		$pageId = (int)($row['pageid'] ?? 0);
		$page = $pageId > 0 ? (new Admin_Model_DbTable_Page())->getById($pageId) : null;
		$shop = $page ? (new Admin_Model_DbTable_Shop())->getById((int)$page['shopid']) : null;
		$parent = (int)($row['parentid'] ?? 0) > 0 ? $this->getDb()->getById((int)$row['parentid']) : null;
		$edit = function(string $controller, int $id): string {
			return $this->view->url(['module' => 'admin', 'controller' => $controller, 'action' => 'edit', 'id' => $id], null, true);
		};
		$trail = [];

		if ($shop) {
			$trail[] = ['label' => (string)$shop['title'], 'url' => $edit('shop', (int)$shop['id'])];
		}
		if ($page) {
			$trail[] = ['label' => (string)$page['title'], 'url' => $edit('page', $pageId)];
		}
		if ($parent) {
			$trail[] = ['label' => $this->view->translate(DEEC_Site_Block::getDefinition((string)$parent['type'])['label']), 'url' => $edit('pageblock', (int)$parent['id'])];
		}
		$trail[] = ['label' => $this->view->translate(DEEC_Site_Block::getDefinition((string)$row['type'])['label'])];

		return [
			'pageid' => $pageId,
			'shopid' => $shop ? (int)$shop['id'] : 0,
			'breadcrumbTrail' => $trail,
		];
	}

	protected function getDbTableClass(): string
	{
		return Application_Model_DbTable_Pageblock::class;
	}

	protected function getCreateData(): array
	{
		$pageId = (int)$this->_getParam('pageid', 0);
		$parentId = (int)$this->_getParam('parentid', 0);
		$type = trim((string)$this->_getParam('type', ''));

		if ($parentId < 0) {
			throw new RuntimeException('Invalid parent page block');
		}

		$pageDb = new Admin_Model_DbTable_Page();

		if (!$pageDb->getById($pageId)) {
			throw new RuntimeException('Page not found');
		}

		DEEC_Site_Block::getDefinition($type);

		$db = new Application_Model_DbTable_Pageblock();

		$parentType = null;

		if ($parentId > 0) {
			$parent = $db->getById($parentId);

			if (!$parent || (int)$parent['pageid'] !== $pageId) {
				throw new RuntimeException('Invalid parent page block');
			}

			$parentType = (string)$parent['type'];
		}

		$allowedTypes = DEEC_Site_Block::getTypeOptions($parentType);

		if (!isset($allowedTypes[$type])) {
			throw new RuntimeException('Invalid page block hierarchy');
		}

		return [
			'parentid' => $parentId,
			'pageid' => $pageId,
			'type' => $type,
			'data' => '{}',
			'ordering' => $db->getNextOrdering([
				'pageid' => $pageId,
				'parentid' => $parentId,
			]),
			'activated' => 0,
		];
	}

	protected function prepareEditRow(array $row): array
	{
		$this->blockType = (string)$row['type'];

		$fields = DEEC_Site_Block::getFields($this->blockType);
		$data = $this->decodeBlockData($row['data'] ?? null);

		foreach ($fields as $field) {
			$name = (string)$field['name'];

			if (array_key_exists($name, $data)) {
				$row[$name] = $data[$name];
			}
		}

		return $row;
	}

	protected function getEditForm(): array
	{
		$form = new Admin_Form_Pageblock($this->blockType);
		$options = $this->_helper->Options->applyFormOptions($form);

		return [
			'form' => $form,
			'options' => $options,
		];
	}

	protected function beforeEditSave(array $values, array $row): array
	{
		unset($values['type']);

		$data = $this->decodeBlockData($row['data'] ?? null);
		$changed = false;

		foreach (DEEC_Site_Block::getFields($this->blockType) as $field) {
			$name = (string)$field['name'];

			if (!array_key_exists($name, $values)) {
				continue;
			}

			// A chosen picture must be public media of this tenant; otherwise the previous choice stays.
			if (isset($field['attribs']['data-media-picker'])) {
				$media = Application_Service_PublicMedia::admin();
				try {
					if (!$media) throw new DomainException('MEDIA_UNAVAILABLE');
					$values[$name] = $media->reference((string)$values[$name], (string)$field['attribs']['data-media-picker']);
				} catch (DomainException $e) {
					throw new DomainException('MESSAGES_MEDIA_UNAVAILABLE', 0, $e);
				}
			}

			$data[$name] = $values[$name];
			unset($values[$name]);
			$changed = true;
		}

		if ($changed) {
			$json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

			if ($json === false) {
				throw new RuntimeException('Could not encode page block data');
			}

			$values['data'] = $json;
		}

		return $values;
	}

	protected function afterCopy(int $oldId, int $newId, array $oldRow, array $newRow): void
	{
		$db = $this->getDb();
		$children = $db->getBlocksByPageId((int)$oldRow['pageid'], false, $oldId);

		foreach ($children as $child) {
			$oldChildId = (int)$child['id'];
			unset($child['id'], $child['created'], $child['createdby'], $child['modified'], $child['modifiedby']);
			$child['parentid'] = $newId;
			$child['locked'] = 0;
			$child['lockedtime'] = null;

			$newChildId = $db->create($child);
			$this->afterCopy($oldChildId, $newChildId, $child, []);
		}
	}

	protected function isPublicUrlError(string $message): bool
	{
		return $message === 'MESSAGES_MEDIA_UNAVAILABLE' || parent::isPublicUrlError($message);
	}

	private function decodeBlockData($data): array
	{
		if ($data === null || $data === '') {
			return [];
		}

		$decoded = json_decode((string)$data, true);

		if (!is_array($decoded)) {
			throw new RuntimeException('Invalid page block data');
		}

		return $decoded;
	}
}
