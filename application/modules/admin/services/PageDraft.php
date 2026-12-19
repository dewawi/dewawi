<?php

// Drafts of CMS pages. A published page is edited in its draft: the page fields below and a copy of its block tree, which the
// public website never reads. Publishing writes the draft to the published rows in one transaction, provided the published
// state is still the one the draft started from; discarding removes the draft. Address, parent, type, ordering and
// publication of the page stay settings of the page itself and keep applying at once (slugs, redirects, start page, menus).
class Admin_Service_PageDraft
{
	public const FIELDS = ['title', 'image', 'header', 'footer', 'content', 'metatitle', 'metadescription', 'metakeyword'];
	private const BLOCK_FIELDS = ['type', 'data', 'ordering', 'activated'];

	private Zend_Db_Adapter_Abstract $db;
	private Admin_Model_DbTable_Page $pages;
	private Application_Model_DbTable_Pageblock $blocks;
	private Application_Model_DbTable_Pagedraftblock $draftBlocks;

	public function __construct()
	{
		$this->pages = new Admin_Model_DbTable_Page();
		$this->blocks = new Application_Model_DbTable_Pageblock();
		$this->draftBlocks = new Application_Model_DbTable_Pagedraftblock();
		$this->db = $this->pages->getAdapter();
	}

	// A page is edited in a draft once it is published, and as long as a draft of it exists.
	public function applies(array $page, ?array $draft): bool
	{
		return $draft !== null || !empty($page['activated']);
	}

	public function get(int $pageId): ?array
	{
		$row = $this->db->fetchRow('SELECT * FROM pagedraft WHERE pageid = ? AND clientid = ?', [$pageId, $this->clientId()]);
		return $row ?: null;
	}

	// The draft of a page opened for editing: created from the published state when missing, and taken over again from the
	// published state while it holds no own change, so a stale draft never hides newer published content. An unpublished page
	// without own draft changes is edited directly again.
	public function open(array $page): ?array
	{
		$draft = $this->get((int)$page['id']);
		if (!$this->applies($page, $draft)) return null;
		if ($draft && $this->hash($this->draftState($draft)) !== $draft['basehash']) return $draft;
		if ($draft && !empty($page['activated']) && $this->liveHash((int)$page['id']) === $draft['basehash']) return $draft;
		$this->db->beginTransaction();
		try {
			$draft = $this->draftFor((int)$page['id']);
			$this->db->commit();
			return $draft;
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	// The current draft of a page inside a running transaction; null for an unpublished page without own draft changes.
	public function draftFor(int $pageId): ?array
	{
		$page = $this->lockPage($pageId);
		$draft = $this->db->fetchRow('SELECT * FROM pagedraft WHERE pageid = ? AND clientid = ? FOR UPDATE', [$pageId, $this->clientId()]) ?: null;
		if ($draft && $this->hash($this->draftState($draft)) !== $draft['basehash']) return $draft;
		if ($draft && !empty($page['activated']) && $this->liveHash($pageId) === $draft['basehash']) return $draft;
		if ($draft) $this->remove($draft);
		return !empty($page['activated']) ? $this->create($page) : null;
	}

	// Status for the editor: unpublished (not public), published (draft without own changes) or changed (unpublished changes).
	public function status(array $page, ?array $draft): string
	{
		if ($draft && $this->hash($this->draftState($draft)) !== $draft['basehash']) return 'changed';
		return !empty($page['activated']) ? 'published' : 'unpublished';
	}

	public function fields(array $draft): array
	{
		$data = json_decode((string)$draft['data'], true);
		return is_array($data) ? array_intersect_key($data, array_flip(self::FIELDS)) : [];
	}

	public function saveFields(array $draft, array $values): void
	{
		$data = array_replace($this->fields($draft), array_intersect_key($values, array_flip(self::FIELDS)));
		$this->db->update('pagedraft', ['data' => $this->encode($data), 'modified' => date('Y-m-d H:i:s'), 'modifiedby' => $this->userId()],
			['id = ?' => (int)$draft['id'], 'clientid = ?' => $this->clientId()]);
	}

	// Draft blocks in the shape of published blocks, for rendering a preview through the public templates.
	public function blocks(array $draft, bool $activatedOnly = true): array
	{
		$select = $this->draftBlocks->select()->where('draftid = ?', (int)$draft['id'])->where('clientid = ?', $this->clientId())->where('deleted = ?', 0);
		if ($activatedOnly) $select->where('activated = ?', 1);
		return $this->draftBlocks->fetchAll($select->order('ordering ASC')->order('id ASC'))->toArray();
	}

	public function publish(int $pageId): void
	{
		$this->db->beginTransaction();
		try {
			$this->lockPage($pageId);
			$draft = $this->db->fetchRow('SELECT * FROM pagedraft WHERE pageid = ? AND clientid = ? FOR UPDATE', [$pageId, $this->clientId()]);
			if (!$draft) throw new DomainException('MESSAGES_PAGE_DRAFT_MISSING');
			if ($this->liveHash($pageId) !== $draft['basehash']) throw new DomainException('MESSAGES_PAGE_DRAFT_CONFLICT');

			// Parents before children, so every child finds the published id of its parent.
			$rows = $this->blocks($draft, false);
			$live = [];
			foreach ($this->blocks->getBlocksByPageId($pageId) as $block) $live[(int)$block['id']] = $block;
			$published = [];
			for ($pending = $rows; $pending; ) {
				$next = [];
				foreach ($pending as $row) {
					$parent = (int)$row['parentid'];
					if ($parent > 0 && !isset($published[$parent])) { $next[] = $row; continue; }
					$values = ['parentid' => $parent > 0 ? $published[$parent] : 0] + array_intersect_key($row, array_flip(self::BLOCK_FIELDS));
					$liveId = (int)$row['liveid'];
					if (isset($live[$liveId])) $this->blocks->updateById($liveId, $values);
					else $liveId = $this->blocks->create(['pageid' => $pageId] + $values);
					$published[(int)$row['id']] = $liveId;
				}
				if (count($next) === count($pending)) throw new RuntimeException('Draft blocks without parent: ' . $pageId);
				$pending = $next;
			}
			$removed = array_diff(array_keys($live), $published);
			if ($removed) $this->blocks->update(['deleted' => 1, 'modified' => date('Y-m-d H:i:s'), 'modifiedby' => $this->userId()],
				['pageid = ?' => $pageId, 'clientid = ?' => $this->clientId(), 'id IN (?)' => array_values($removed)]);

			$this->pages->updateById($pageId, $this->fields($draft));
			$this->remove($draft);
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	public function discard(int $pageId): void
	{
		$this->db->beginTransaction();
		try {
			$this->lockPage($pageId);
			if ($draft = $this->get($pageId)) $this->remove($draft);
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	private function create(array $page): array
	{
		$now = date('Y-m-d H:i:s');
		$this->db->insert('pagedraft', ['pageid' => (int)$page['id'], 'data' => $this->encode(array_intersect_key($page, array_flip(self::FIELDS))),
			'basehash' => $this->liveHash((int)$page['id']), 'clientid' => $this->clientId(), 'created' => $now, 'createdby' => $this->userId()]);
		$draftId = (int)$this->db->lastInsertId();
		$this->copyBlocks((int)$page['id'], $draftId, 0, 0);
		return $this->get((int)$page['id']);
	}

	private function copyBlocks(int $pageId, int $draftId, int $liveParent, int $draftParent): void
	{
		foreach ($this->blocks->getBlocksByPageId($pageId, false, $liveParent) as $block) {
			$id = $this->draftBlocks->create(['draftid' => $draftId, 'liveid' => (int)$block['id'], 'parentid' => $draftParent, 'pageid' => $pageId]
				+ array_intersect_key($block, array_flip(self::BLOCK_FIELDS)));
			$this->copyBlocks($pageId, $draftId, (int)$block['id'], $id);
		}
	}

	private function remove(array $draft): void
	{
		$this->db->delete('pagedraftblock', ['draftid = ?' => (int)$draft['id'], 'clientid = ?' => $this->clientId()]);
		$this->db->delete('pagedraft', ['id = ?' => (int)$draft['id'], 'clientid = ?' => $this->clientId()]);
	}

	private function lockPage(int $pageId): array
	{
		$page = $this->pages->getByIdForUpdate($pageId);
		if (!$page) throw new DomainException('MESSAGES_PAGE_DRAFT_MISSING');
		return $page;
	}

	// The published state and a draft compare through the same normal form: page fields and the block tree, with blocks named
	// by their published id (new draft blocks by their draft id) and block data in one JSON spelling.
	public function liveHash(int $pageId): string
	{
		$page = $this->pages->getById($pageId);
		$blocks = [];
		foreach ($this->blocks->getBlocksByPageId($pageId) as $block) $blocks[] = $this->blockState((string)$block['id'], (string)$block['parentid'], $block);
		return $this->hash(['fields' => array_intersect_key((array)$page, array_flip(self::FIELDS)), 'blocks' => $blocks]);
	}

	private function draftState(array $draft): array
	{
		$rows = $this->blocks($draft, false);
		$names = [];
		foreach ($rows as $row) $names[(int)$row['id']] = (int)$row['liveid'] > 0 ? (string)$row['liveid'] : 'd' . $row['id'];
		$blocks = [];
		foreach ($rows as $row) $blocks[] = $this->blockState($names[(int)$row['id']], (int)$row['parentid'] > 0 ? ($names[(int)$row['parentid']] ?? 'd' . $row['parentid']) : '0', $row);
		return ['fields' => $this->fields($draft), 'blocks' => $blocks];
	}

	private function blockState(string $id, string $parent, array $row): array
	{
		$data = json_decode((string)$row['data'], true);
		return [$id, $parent, (string)$row['type'], is_array($data) ? $this->encode($data) : (string)$row['data'], (int)$row['ordering'], (int)$row['activated']];
	}

	private function hash(array $state): string
	{
		$fields = [];
		foreach (self::FIELDS as $field) $fields[$field] = (string)($state['fields'][$field] ?? '');
		$blocks = $state['blocks'];
		usort($blocks, static fn(array $a, array $b): int => strcmp($a[0], $b[0]));
		return hash('sha256', $this->encode(['fields' => $fields, 'blocks' => $blocks]));
	}

	private function encode(array $data): string
	{
		$json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		if ($json === false) throw new RuntimeException('Could not encode page draft');
		return $json;
	}

	private function clientId(): int
	{
		return $this->pages->getClientId();
	}

	private function userId(): int
	{
		$user = Zend_Registry::isRegistered('User') ? (array)Zend_Registry::get('User') : [];
		return (int)($user['id'] ?? 0);
	}
}
