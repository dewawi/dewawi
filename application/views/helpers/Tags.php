<?php

class Zend_View_Helper_Tags extends Zend_View_Helper_Abstract
{
	public function Tags(string $module, string $controller): string
	{
		$client = Zend_Registry::get('Client');
		$owner = (int)($client['modules'][$module] ?? $client['id']);
		$tags = (new Application_Model_DbTable_Tag())->setClientId($owner)->getTags($module, $controller, 0);
		$toolbar = $this->view->toolbar ?? null;
		$value = $toolbar instanceof DEEC_Form ? $toolbar->getValue('tagid') : 0;
		$active = filter_var($value ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
		if ($active === false) $active = -1;
		$names = [];
		foreach ($tags as $title) { $key = Application_Model_DbTable_Tag::nameKey($title); $names[$key] = ($names[$key] ?? 0) + 1; }
		$e = static fn($value) => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
		$t = fn($key) => $e($this->view->translate($key));
		$url = fn($id) => $e($this->view->url(['module' => $module, 'controller' => $controller, 'action' => 'index', 'tagid' => $id], null, true));
		$html = '<details class="dw-tag-filter" data-tag-filter'.($active ? ' open' : '').'><summary>'.$t('TAGS_TITLE').'</summary>';
		if (Application_Model_DbTable_Tag::canManage($module)) $html .= '<p><a href="'.$e($this->view->url(['module' => 'admin', 'controller' => 'internaltag', 'action' => 'index', 'catalog' => $module], null, true)).'">'.$t('TAGS_MANAGE').'</a></p>';
		if ($active) $html .= '<p class="dw-tag-filter__active">'.$e($tags[$active] ?? $this->view->translate('TAGS_UNAVAILABLE').' #'.$active)
			.' <a href="'.$url(0).'">'.$t('TOOLBAR_RESET').'</a></p>';
		$html .= '<label>'.$t('TAGS_SEARCH').'<input type="search" data-tag-filter-search autocomplete="off"></label><ul>';
		foreach ($tags as $id => $title) {
			$label = $title . ($names[Application_Model_DbTable_Tag::nameKey($title)] > 1 ? ' #'.$id : '');
			$html .= '<li><a href="'.$url($id).'"'.($id === $active ? ' aria-current="true"' : '').'>'.$e($label).'</a></li>';
		}
		return $html.'</ul></details>';
	}
}
