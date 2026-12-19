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
				'label' => 'ADMIN_PARENT_CATEGORY',
				'type' => 'callback',
				'class' => 'dw-col-parentid',
				'callback' => fn($item): string => (int)$this->getFieldValue($item, 'parentid', 0) ? (string)(int)$this->getFieldValue($item, 'parentid') : '',
			],
			[
				'name' => 'shop',
				'label' => 'ADMIN_SHOP',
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
				// Changes to a published page are public at once, so an unpublished page is labelled as such and not as a draft version.
				'callback' => fn($item): string => !empty($this->getFieldValue($item, 'activated'))
					? '<span class="dw-badge dw-badge--released">' . $this->escape($this->translate('ADMIN_PAGE_PUBLISHED')) . '</span>'
					: '<span class="dw-badge dw-badge--default">' . $this->escape($this->translate('ADMIN_PAGE_UNPUBLISHED')) . '</span>',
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
}
