<?php

require_once __DIR__ . '/PageblockController.php';

// The block editor of a page draft: everything of the published block editor (forms, list, ordering, hierarchy, copy, delete)
// on the draft blocks, which become public only when the page draft is published.
class Admin_PagedraftblockController extends Admin_PageblockController
{
	public function init()
	{
		parent::init();
		$this->_helper->viewRenderer->setViewScriptPathSpec('pageblock/:action.:suffix');
	}

	protected function getDbTableClass(): string
	{
		return Application_Model_DbTable_Pagedraftblock::class;
	}

	// New draft blocks belong to the current draft of their page; a page that is edited directly has no draft blocks.
	protected function getDraftContext(int $pageId): array
	{
		$draft = (new Admin_Service_PageDraft())->draftFor($pageId);
		if (!$draft) throw new DomainException('MESSAGES_PAGE_DRAFT_MISSING');
		return ['draftid' => (int)$draft['id']];
	}
}
