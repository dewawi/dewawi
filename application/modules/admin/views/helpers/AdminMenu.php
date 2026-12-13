<?php
/**
 * Admin sidebar ('sidebar') and admin dashboard ('overview') from the shared Admin_Service_Navigation definition.
 */
class Zend_View_Helper_AdminMenu extends Zend_View_Helper_Abstract
{
	public function AdminMenu(string $mode = 'sidebar'): string
	{
		$navigation = new Admin_Service_Navigation();
		$groups = $navigation->groups();
		if (!$groups) return '';

		$request = Zend_Controller_Front::getInstance()->getRequest();
		$controller = $request ? (string)$request->getControllerName() : 'index';
		$active = $controller !== 'index' ? $navigation->activeId($controller, $request->getParams()) : null;
		return $mode === 'overview' ? $this->overview($groups) : $this->sidebar($groups, $active);
	}

	private function sidebar(array $groups, ?string $active): string
	{
		$view = $this->view;
		$html = '<nav class="dw-admin-nav" aria-label="' . $view->escape($view->translate('ADMIN')) . '">'
			. '<a class="dw-admin-nav__link dw-admin-nav__overview" href="' . $view->escape($view->url(['module' => 'admin', 'controller' => 'index', 'action' => 'index'], null, true)) . '">'
			. $view->escape($view->translate('ADMIN_OVERVIEW')) . '</a>';
		foreach ($groups as $group) {
			$html .= '<div class="dw-admin-nav__group"><h3 class="dw-admin-nav__title">' . $view->escape($view->translate($group['label'])) . '</h3>'
				. $this->note($group, 'dw-admin-nav__note') . '<ul class="dw-admin-nav__list">';
			foreach ($group['items'] as $item) {
				$current = $item['id'] === $active;
				$html .= '<li><a class="dw-admin-nav__link' . ($current ? ' is-active" aria-current="page' : '') . '" href="' . $this->href($item) . '">'
					. $view->escape($view->translate($item['label'])) . '</a></li>';
			}
			$html .= '</ul></div>';
		}
		return $html . '</nav>';
	}

	private function overview(array $groups): string
	{
		$view = $this->view;
		$html = '<div class="dw-admin-overview">';
		foreach ($groups as $group) {
			$id = 'dw-admin-group-' . $group['id'];
			$html .= '<section class="dw-admin-group" aria-labelledby="' . $id . '"><h3 class="dw-admin-group__title" id="' . $id . '">'
				. '<svg class="dw-admin-group__icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><use href="#dw-icon-' . $view->escape($group['icon']) . '"></use></svg>'
				. $view->escape($view->translate($group['label'])) . '</h3>' . $this->note($group, 'dw-admin-group__note') . '<ul class="dw-admin-group__list">';
			foreach ($group['items'] as $item) {
				$html .= '<li><a class="dw-admin-group__link" href="' . $this->href($item) . '">' . $view->escape($view->translate($item['label'])) . '</a>'
					. (isset($item['description']) ? '<span class="dw-admin-group__hint">' . $view->escape($view->translate($item['description'])) . '</span>' : '') . '</li>';
			}
			$html .= '</ul></section>';
		}
		return $html . '</div>';
	}

	private function note(array $group, string $class): string
	{
		return isset($group['description']) ? '<p class="' . $class . '">' . $this->view->escape($this->view->translate($group['description'])) . '</p>' : '';
	}

	private function href(array $item): string
	{
		return $this->view->escape($this->view->url(['module' => 'admin', 'controller' => $item['controller'], 'action' => 'index'] + $item['params'], null, true));
	}
}
