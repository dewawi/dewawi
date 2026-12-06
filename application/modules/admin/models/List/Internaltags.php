<?php

class Admin_Model_List_Internaltags extends DEEC_List
{
	protected function buildColumns()
	{
		return [
			['name' => 'id', 'label' => 'ADMIN_ID', 'type' => 'text'],
			['name' => 'title', 'label' => 'ADMIN_TITLE', 'type' => 'text', 'class' => 'dw-col-title'],
			['name' => 'uses', 'label' => 'TAGADMIN_USES', 'type' => 'callback', 'callback' => [$this, 'uses']],
			['name' => 'active_rows', 'label' => 'TAGADMIN_ACTIVE_ROWS', 'type' => 'text'],
			['name' => 'created', 'label' => 'TOOLBAR_CREATED', 'type' => 'text'],
			['name' => 'modified', 'label' => 'TOOLBAR_MODIFIED', 'type' => 'text'],
			['name' => 'actions', 'label' => 'TAGADMIN_ACTIONS', 'type' => 'callback', 'class' => 'dw-col-actions', 'callback' => [$this, 'actions']],
		];
	}
	public function uses($row): string
	{
		$module = $this->context['catalog'];
		$url = $this->view->url(['module' => $module, 'controller' => Application_Model_DbTable_Tag::internalController($module), 'action' => 'index', 'tagid' => (int)$row['id']], null, true);
		return '<a href="' . $this->escape($url) . '">' . (int)$row['uses'] . '</a>';
	}
	public function actions($row): string
	{
		$html = '<div class="dw-tag-admin__row-actions">';
		foreach (['rename', 'merge', 'clear', 'delete'] as $operation) $html .= $this->context['controls']->renderElementWithAttribs('tag-' . $operation, ['data-id' => (int)$row['id']]);
		return $html . '</div>';
	}
}
