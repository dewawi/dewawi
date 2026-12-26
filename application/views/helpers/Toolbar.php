<?php

class Zend_View_Helper_Toolbar extends Zend_View_Helper_Abstract
{
	protected $permission = null;

	public function toolbar(): string
	{
		$toolbar = $this->view->toolbar ?? null;

		if (
			!is_object($toolbar)
			|| !method_exists($toolbar, 'renderElement')
		) {
			return '';
		}

		$content = $this->renderToolbarContent($toolbar);

		if ($content === '') {
			return '';
		}

		return '<div class="dw-toolbar">'
			. $content
			. '</div>';
	}

	protected function renderToolbarContent($toolbar): string
	{
		$action = (string)($this->view->action ?? '');

		switch ($action) {
			case 'edit':
				return $this->renderEditToolbar(
					$toolbar,
					(int)$this->view->id
				);

			case 'view':
				return $this->renderViewToolbar(
					$toolbar,
					(int)$this->view->id
				);

			case 'select':
				return $this->renderSelectToolbar(
					$toolbar,
					(string)$this->view->controller
				);

			case 'index':
				return $this->renderIndexToolbar(
					$toolbar,
					(string)$this->view->controller
				);
		}

		return '';
	}

	protected function renderEditToolbar(
		$toolbar,
		int $id
	): string {
		$target = $this->getCurrentTarget($id);

		$html = '<div class="dw-toolbar__main">';

		$html .= $toolbar->renderElementWithAttribs(
			'copy',
			$target
		);

		$html .= $toolbar->renderElementWithAttribs(
			'delete',
			$target
		);

		$state = $toolbar->getElement('state');

		if($state) {
			$html .= '<div class="dw-toolbar__field">';
			$html .= $toolbar->renderElementWithAttribs('state', [
				'aria-label' => $this->view->translate('TOOLBAR_STATE'),
			]);
			$html .= '</div>';
		}

		$html .= '</div>';

		return $html;
	}

	protected function renderViewToolbar(
		$toolbar,
		int $id
	): string {
		$target = $this->getCurrentTarget($id);

		$html = '<div class="dw-toolbar__main">';

		$html .= $toolbar->renderElementWithAttribs(
			'copy',
			$target
		);

		if ($this->isCancellableView()) {
			$html .= $toolbar->renderElementWithAttribs(
				'cancel',
				$target
			);
		}

		$html .= '</div>';

		return $html;
	}

	protected function renderSelectToolbar($toolbar, string $controller): string
	{
		if (!$toolbar) {
			return '';
		}

		$html = '';

		$html .= '<div class="dw-toolbar__main">';
		$html .= $toolbar->renderElement('apply');
		$html .= $this->renderToolbarArea($toolbar, 'search');
		$html .= $this->renderToolbarArea($toolbar, 'meta');
		$html .= $this->renderToolbarArea($toolbar, $controller);
		$html .= '</div>';

		$html .= $this->renderActiveFilters($toolbar);
		$html .= $this->renderFilterBlock($toolbar);

		return $html;
	}

	protected function renderIndexToolbar($toolbar, $controller): string
	{
		if (!$toolbar) {
			return '';
		}

		$html = '';

		$html .= '<div class="dw-toolbar__main">';
		// Apply takes the selection into the page that opened the item or contact selection; a list of its own has none.
		$actions = $this->renderToolbarArea($toolbar, 'actions', ['apply']);
		// On phones the actions keep one row that scrolls sideways, so the search and the list follow right below.
		$html .= $actions !== '' ? '<div class="dw-toolbar__actions">' . $actions . '</div>' : '';
		$html .= $this->renderToolbarArea($toolbar, 'search');
		$html .= $this->renderToolbarArea($toolbar, 'meta');
		$html .= $this->renderToolbarArea($toolbar, $controller);
		$html .= '</div>';

		$html .= $this->renderActiveFilters($toolbar);
		$html .= $this->renderFilterBlock($toolbar);

		return $html;
	}

	protected function renderToolbarArea($toolbar, string $area, array $skip = []): string
	{
		$html = '';

		foreach (array_diff_key($toolbar->getToolbarElements($area), array_flip($skip)) as $name => $element) {
			$html .= $name === 'filter' && $this->usesSvgFilters($toolbar)
				? $toolbar->renderElementWithAttribs($name, ['aria-controls' => $this->getFilterPanelId(), 'aria-expanded' => 'false'])
				: $toolbar->renderElement($name);
		}

		return $html;
	}

	protected function renderFilterBlock($toolbar): string
	{
		$filters = $toolbar->getToolbarElements('filters');

		if (!$filters) {
			return '';
		}

		$id = $this->usesSvgFilters($toolbar) ? ' id="' . $this->escapeAttr($this->getFilterPanelId()) . '"' : '';
		$html = '<div class="dw-filter-panel" data-role="filter-panel"' . $id . '>';
		$html .= '<form class="dw-filter-form">';
		$html .= '<div class="dw-filter-grid">';

		foreach ($filters as $name => $element) {
			$html .= $this->renderFilterElement($toolbar, $name, $element);
		}

		$html .= '</div>';
		$html .= '</form>';
		$html .= '</div>';

		return $html;
	}

	protected function renderFilterElement($toolbar, string $name, array $element): string
	{
		$view = $this->view;
		$type = $element['type'] ?? 'text';
		$label = $element['label'] ?? strtoupper($name);

		$classes = ['dw-filter-card'];

		if ($name === 'from' || $name === 'to') {
			$classes[] = 'daterange';

			if ($toolbar->getValue('daterange') !== 'custom') {
				$classes[] = 'is-hidden';
			}
		}

		$html = '<div class="' . implode(' ', $classes) . '">';

		if ($type === 'multicheckbox') {
			$html .= '<div class="dw-filter-card__actions">';
			$html .= '<a href="#" data-action="filter-check-all">' . $view->translate('TOOLBAR_ALL') . '</a>';

			if ($name === 'states') {
				$html .= ' | <a href="#" data-action="filter-check-values" data-values="100,101,102,103,104">' . $view->translate('TOOLBAR_OPEN') . '</a>';
				$html .= ' | <a href="#" data-action="filter-check-values" data-values="105">' . $view->translate('TOOLBAR_COMPLETED') . '</a>';
				$html .= ' | <a href="#" data-action="filter-check-values" data-values="106">' . $view->translate('TOOLBAR_CANCELLED') . '</a>';
			}

			$html .= '</div>';
		}

		$html .= '<div class="dw-filter-card__body">';
		$html .= $toolbar->renderElement($name);

		if ($name === 'from') {
			$html .= '<div id="fromDatePicker"></div>';
		}

		if ($name === 'to') {
			$html .= '<div id="toDatePicker"></div>';
		}

		$html .= '</div>';
		$html .= '</div>';

		return $html;
	}

	protected function renderActiveFilters($toolbar): string
	{
		$filters = $this->getActiveFilters($toolbar);

		if (!$filters) {
			return '';
		}

		$html = '<div class="dw-active-filters">';
		$html .= '<span class="dw-active-filters__label">'
			. $this->escape($this->view->translate('TOOLBAR_SELECTED_FILTER'))
			. ':</span>';
		$svgFilters = $this->usesSvgFilters($toolbar);

		foreach ($filters as $filter) {
			if ($svgFilters) {
				$text = $filter['label'] . ': ' . $filter['value'];
				$html .= $this->view->getHelper('button')->renderButton(
					['text' => $text, 'icon' => 'clear', 'iconFormat' => 'svg', 'size' => 'sm'],
					['type' => 'button', 'class' => 'dw-filter-chip', 'data-action' => 'clear-filter', 'data-filter' => $filter['name'], 'aria-label' => $this->view->translate('TOOLBAR_CLEAR_FILTER', [$text])]
				);
				continue;
			}
			$html .= '<button type="button" class="dw-filter-chip"'
				. ' data-action="clear-filter"'
				. ' data-filter="' . $this->escapeAttr($filter['name']) . '">'
				. '<strong>' . $this->escape($filter['label']) . ':</strong> '
				. $this->escape($filter['value'])
				. '<span aria-hidden="true"> ×</span>'
				. '</button>';
		}

		$html .= '</div>';

		return $html;
	}

	protected function usesSvgFilters($toolbar): bool
	{
		$classes = [
			'contacts/inquiry' => 'Contacts_Form_InquiryToolbar',
			'contacts/contact' => 'Contacts_Form_Toolbar',
			'items/item' => 'Items_Form_Toolbar', 'items/pricerule' => 'Items_Form_Toolbar',
			'processes/process' => 'Processes_Form_Toolbar',
			'tasks/task' => 'Tasks_Form_Toolbar',
			'admin/country' => 'Admin_Form_Toolbar', 'admin/uom' => 'Admin_Form_Toolbar',
			'admin/deliverytime' => 'Admin_Form_Toolbar', 'admin/manufacturer' => 'Admin_Form_Toolbar',
			'admin/warehouse' => 'Admin_Form_Toolbar', 'admin/shippingmethod' => 'Admin_Form_Toolbar', 'admin/shop' => 'Admin_Form_Toolbar',
			'statistics/customer' => 'Statistics_Form_Toolbar', 'statistics/quote' => 'Statistics_Form_Toolbar', 'statistics/turnover' => 'Statistics_Form_Toolbar',
		];
		$context = (string)$this->view->module . '/' . (string)$this->view->controller;
		$action = (string)$this->view->action;
		if (($toolbar->getButtonPresentation('filter')['iconFormat'] ?? '') !== 'svg') return false;
		if ($toolbar->usesStandardButtonIcons() && in_array($action, ['index', 'select'], true)) return true;
		return isset($classes[$context]) && get_class($toolbar) === $classes[$context]
			&& ($action === 'index' || ($action === 'select' && !in_array($classes[$context], ['Contacts_Form_InquiryToolbar', 'Statistics_Form_Toolbar'], true)));
	}

	protected function getFilterPanelId(): string
	{
		return 'dw-toolbar-filters-' . $this->view->module . '-' . $this->view->controller;
	}

	protected function getActiveFilters($toolbar): array
	{
		$out = [];
		$options = isset($this->view->options) && is_array($this->view->options)
			? $this->view->options
			: [];

		foreach ($toolbar->getToolbarElements('filters') as $name => $element) {
			if (in_array($name, ['from', 'to'], true)) {
				continue;
			}

			$value = $toolbar->getValue($name);
			$default = $toolbar->getDefault($name);

			if (!$this->isActiveFilterValue($value, $default)) {
				continue;
			}

			$displayValue = $this->getFilterDisplayValue($toolbar, $name, $value, $options);

			if ($displayValue === '') {
				continue;
			}

			$out[] = [
				'name' => $name,
				'label' => $this->getFilterLabel($name, $element),
				'value' => $displayValue,
			];
		}

		return $out;
	}

	protected function isActiveFilterValue($value, $default): bool
	{
		$value = $this->normalizeFilterValue($value);
		$default = $this->normalizeFilterValue($default);

		if ($value === null || $value === '' || $value === [] || $value === '0' || $value === 'all') {
			return false;
		}

		return $value != $default;
	}

	protected function normalizeFilterValue($value)
	{
		if (is_array($value)) {
			$value = array_values(array_filter($value, static function ($item) {
				return $item !== null && $item !== '';
			}));

			sort($value);
		}

		return $value;
	}

	protected function getFilterDisplayValue($toolbar, string $name, $value, array $options): string
	{
		if ($name === 'daterange') {
			return $this->getDateRangeDisplayValue($toolbar, $value, $options);
		}

		$optionSet = $this->getOptionSet($name, $options);
		if ($name === 'tagid' && is_scalar($value) && (string)$value !== '' && (string)$value !== '0' && !array_key_exists((string)$value, $optionSet)) {
			return $this->view->translate('TAGS_UNAVAILABLE') . ' #' . $value;
		}

		if (is_array($value)) {
			$labels = [];

			foreach ($value as $item) {
				$labels[] = $this->resolveOptionLabel($item, $optionSet, $name !== 'tagid');
			}

			return implode(', ', array_filter($labels));
		}

		return $this->resolveOptionLabel($value, $optionSet, $name !== 'tagid');
	}

	protected function getDateRangeDisplayValue($toolbar, $value, array $options): string
	{
		if ($value === 'custom') {
			$from = (string)$toolbar->getValue('from');
			$to = (string)$toolbar->getValue('to');

			return trim($from . ' - ' . $to);
		}

		$optionSet = $this->getOptionSet('daterange', $options);

		return $this->resolveOptionLabel($value, $optionSet);
	}

	protected function getOptionSet(string $name, array $options): array
	{
		if (isset($options[$name]) && is_array($options[$name])) {
			return $options[$name];
		}

		$legacyMap = [
			'catid' => 'categories',
			'tagid' => 'tags',
			'country' => 'countries',
		];

		if (isset($legacyMap[$name]) && isset($options[$legacyMap[$name]]) && is_array($options[$legacyMap[$name]])) {
			return $options[$legacyMap[$name]];
		}

		return [];
	}

	protected function resolveOptionLabel($value, array $optionSet, bool $translate = true): string
	{
		if (isset($optionSet[$value])) {
			$label = $optionSet[$value];

			if (is_array($label) && isset($label['title'])) {
				return (string)$label['title'];
			}

			if (is_string($label)) {
				return $translate ? (string)$this->view->translate($label) : $label;
			}

			return (string)$label;
		}

		return (string)$value;
	}

	protected function getFilterLabel(string $name, array $element): string
	{
		if (!empty($element['label'])) {
			return (string)$this->view->translate($element['label']);
		}

		$labels = [
			'keyword' => 'TOOLBAR_KEYWORD',
			'catid' => 'TOOLBAR_CATEGORY',
			'tagid' => 'TOOLBAR_TAG',
			'country' => 'TOOLBAR_COUNTRY',
			'states' => 'TOOLBAR_STATE',
			'daterange' => 'TOOLBAR_DATE_RANGE',
			'paymentstatus' => 'PROCESSES_PAYMENT_STATUS',
		];

		return (string)$this->view->translate($labels[$name] ?? strtoupper($name));
	}

	protected function getPermission(): DEEC_Permission
	{
		if ($this->permission === null) {
			$this->permission = new DEEC_Permission(
				(array)$this->view->user
			);
		}

		return $this->permission;
	}

	protected function getElementPermission(string $name): ?string
	{
		return $this->getPermission()->getPermissionForAction($name);
	}

	protected function canRenderElement(string $name): bool
	{
		$permission = $this->getElementPermission($name);

		if ($permission === null) {
			return true;
		}

		return $this->can($permission);
	}

	protected function can(string $permission): bool
	{
		$permissions = isset($this->view->permissions)
			&& is_array($this->view->permissions)
				? $this->view->permissions
				: [];

		return !empty($permissions[$permission]);
	}

	protected function escape($value): string
	{
		return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
	}

	protected function escapeAttr($value): string
	{
		return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
	}

	protected function getCurrentTarget(int $id): array
	{
		return [
			'data-id' => $id,
			'data-module' => $this->view->module,
			'data-controller' => $this->view->controller,
		];
	}

	protected function isCancellableView(): bool
	{
		if (
			empty($this->view->form)
			|| !method_exists($this->view->form, 'getValue')
		) {
			return false;
		}

		return (int)$this->view->form->getValue('state') === 105;
	}
}
