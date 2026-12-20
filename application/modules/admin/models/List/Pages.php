<?php

class Admin_Model_List_Pages extends DEEC_List
{
	protected function buildColumns()
	{
		return [
			[
				'name' => 'id',
				'label' => 'ADMIN_ID',
				'type' => 'link',
				'class' => 'dw-col-id',
				'empty_hide' => true,
			],
			[
				'name' => 'title',
				'label' => 'ADMIN_TITLE',
				'type' => 'link',
				'class' => 'dw-col-title',
				'fallback_field' => 'id',
			],
			[
				'name' => 'slug',
				'label' => 'ADMIN_PAGE_ADDRESS',
				'type' => 'callback',
				'class' => 'dw-col-slug',
				// The start page answers at the site root; other pages at their slug or, without one, their ID.
				'callback' => fn($item): string => $this->getFieldValue($item, 'type', '') === 'home'
					? '/ <span class="dw-badge dw-badge--info">' . $this->escape($this->translate('ADMIN_HOME_PAGE')) . '</span>'
					: $this->escape('/' . ((string)$this->getFieldValue($item, 'slug', '') !== '' ? $this->getFieldValue($item, 'slug') : $this->getFieldValue($item, 'id'))),
			],
			[
				'name' => 'parentid',
				'label' => 'ADMIN_PARENT_PAGE',
				'type' => 'callback',
				'class' => 'dw-col-parentid',
				'callback' => fn($item): string => $this->parentLink((int)$this->getFieldValue($item, 'parentid', 0)),
			],
			[
				'name' => 'shop',
				'label' => 'ADMIN_SITE',
				'type' => 'text',
				'field' => 'shoptitle',
				'class' => 'dw-col-shop',
			],
			[
				'name' => 'ordering',
				'label' => 'ADMIN_ORDERING',
				'type' => 'text',
				'class' => 'dw-col-ordering',
			],
			[
				'name' => 'activated',
				'label' => 'ADMIN_PAGE_STATUS',
				'type' => 'callback',
				'class' => 'dw-col-activated',
				// Published pages are edited in a draft (Admin_Service_PageDraft); open changes are named beside the publication state.
				'callback' => fn($item): string => (!empty($this->getFieldValue($item, 'activated'))
					? '<span class="dw-badge dw-badge--released">' . $this->escape($this->translate('ADMIN_PAGE_PUBLISHED')) . '</span>'
					: '<span class="dw-badge dw-badge--default">' . $this->escape($this->translate('ADMIN_PAGE_UNPUBLISHED')) . '</span>')
					. ($this->hasDraftChanges($item) ? ' <span class="dw-badge dw-badge--warning">' . $this->escape($this->translate('ADMIN_PAGE_CHANGES_PENDING')) . '</span>' : ''),
			],
			[
				'name' => 'actions',
				'label' => '',
				'type' => 'actions',
				'class' => 'dw-col-actions',
				'elements' => [
					['name' => 'copy'],
					['name' => 'delete'],
					['name' => 'sortup'],
					['name' => 'sortdown'],
				],
			],
		];
	}

	private array $titles = [];
	private ?Admin_Service_PageDraft $drafts = null;

	// The parent page by its title, linked to its editor; pages on the top level say so.
	private function parentLink(int $parentId): string
	{
		if ($parentId <= 0) return $this->escape($this->translate('ADMIN_MAIN_PAGE'));
		if (!array_key_exists($parentId, $this->titles)) {
			$parent = (new Admin_Model_DbTable_Page())->getById($parentId);
			$this->titles[$parentId] = $parent ? (string)($parent['title'] ?? '') : null;
		}
		if ($this->titles[$parentId] === null) return '';
		$url = $this->view ? $this->view->url(['module' => 'admin', 'controller' => 'page', 'action' => 'edit', 'id' => $parentId], null, true) : '#';
		return '<a href="' . $this->escapeAttr($url) . '">' . $this->escape($this->titles[$parentId] !== '' ? $this->titles[$parentId] : '#' . $parentId) . '</a>';
	}

	private function hasDraftChanges($item): bool
	{
		$this->drafts ??= new Admin_Service_PageDraft();
		$page = ['id' => (int)$this->getFieldValue($item, 'id', 0), 'activated' => (int)$this->getFieldValue($item, 'activated', 0)];
		$draft = $page['id'] > 0 ? $this->drafts->get($page['id']) : null;
		return $draft !== null && $this->drafts->status($page, $draft) === 'changed';
	}
}
