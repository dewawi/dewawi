<?php

/**
 * Path of the current page: the dashboard, the menu group or module, the list and the action.
 * Labels come from the main menu and the admin navigation, so the trail names pages as the menu does;
 * a module without an own start page is shown as text instead of a link that would end in an error page.
 */
class Zend_View_Helper_Breadcrumbs extends Zend_View_Helper_Abstract
{
	public function Breadcrumbs()
	{
		$view = $this->view;
		$module = (string)$view->module;
		$controller = (string)$view->controller;
		$action = (string)$view->action;
		$crumbs = [[$view->translate('DEWAWI'), $view->baseUrl() . '/']];

		// A controller may name the edited record's context (website, page, parent block) instead of list and action.
		if (!empty($view->breadcrumbTrail)) {
			$crumbs[] = $this->module($module);
			foreach ($view->breadcrumbTrail as $crumb) $crumbs[] = [$crumb['label'] !== '' ? $crumb['label'] : '…', $crumb['url'] ?? null];
			return $this->render($crumbs);
		}

		[$group, $label] = $view->getHelper('MainMenu')->trail($module, $controller);
		$params = [];
		if ($module === 'admin') {
			$navigation = new Admin_Service_Navigation();
			$id = $navigation->activeId($controller, Zend_Controller_Front::getInstance()->getRequest()->getParams());
			if ($id !== null) [$label, $controller, $params] = $navigation->target($id);
		}
		$label ??= ['users/user' => 'USERS_ACCOUNT', 'ebay/listing' => 'EBAY_LISTINGS', 'statistics/reporting' => 'STATISTICS_REPORTING'][$module . '/' . $controller] ?? $this->known(strtoupper($controller));

		if ($group !== null) $crumbs[] = [$view->translate($group), null];
		elseif ($module !== 'default' && $module !== 'index') $crumbs[] = $this->module($module);
		if ($controller !== 'index' && $label !== null) {
			// The own account has no list page; a list named like its module (Kontakte » Kontakte) appears once.
			$crumb = [$view->translate($label), $module . '/' . $controller === 'users/user' ? null : $this->link($module, $controller, $params)];
			if (end($crumbs)[0] === $crumb[0]) array_pop($crumbs);
			$crumbs[] = $crumb;
		}
		// A page served by another action names itself (the stocktake by the add route of the ledger).
		$actionLabel = $view->breadcrumbAction ?? ($action !== 'index' ? $this->known(strtoupper($action)) : null);
		if ($actionLabel !== null) $crumbs[] = [$view->translate($actionLabel), null];

		return $this->render($crumbs);
	}

	// The module as text, linked only to an own start page; otherwise the link would end in an error page.
	protected function module(string $module): array
	{
		$start = is_file(dirname(__DIR__, 2) . '/modules/' . $module . '/controllers/IndexController.php');
		return [$this->view->translate($module === 'users' ? 'USERS_TITLE' : strtoupper($module)), $start ? $this->link($module, 'index') : null];
	}

	protected function render(array $crumbs): string
	{
		$view = $this->view;
		$last = count($crumbs) - 1;
		$html = [];
		foreach ($crumbs as $index => [$text, $href]) {
			$text = $view->escape($text);
			$html[] = $index === $last ? '<span aria-current="page">' . $text . '</span>'
				: ($href !== null ? '<span><a href="' . $view->escape($href) . '">' . $text . '</a></span>' : '<span>' . $text . '</span>');
		}

		return implode('<span aria-hidden="true"> &raquo; </span>', $html);
	}

	// Only keys the catalogue translates; an untranslated key would show as a technical word.
	protected function known(string $key): ?string
	{
		return Zend_Registry::get('DEEC_Translate')->has($key) ? $key : null;
	}

	protected function link(string $module, string $controller, array $params = []): string
	{
		$type = Zend_Controller_Front::getInstance()->getRequest()->getParam('type');
		if ($type && !$params) $params = ['type' => $type];

		return $this->view->url(['module' => $module, 'controller' => $controller, 'action' => 'index'] + $params, 'default', true);
	}
}
