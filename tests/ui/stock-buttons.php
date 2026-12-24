<?php

// Original forms/helpers, synthetic adapter only; no application credentials.
ob_start();
$stockArguments = $argv; $argv = [$argv[0]];
require __DIR__ . '/toolbar-buttons.php';
$argv = $stockArguments; ob_end_clean();
$checks = 0;
class StockButtonsLegacy extends Items_Form_ToolbarStock {}
class MovementButtonsLegacy extends Items_Form_ToolbarMovements {}
$areas = [
	'stock' => ['Items_Form_ToolbarStock', 'StockButtonsLegacy', ['ledger' => 'add', 'incoming' => 'add', 'reservation' => 'add', 'stocktake' => 'add', 'planning' => 'view']],
	'ledger' => ['Items_Form_ToolbarMovements', 'MovementButtonsLegacy', ['receipt' => 'add', 'delivery' => 'add', 'correction' => 'add', 'stocktake' => 'add', 'incoming' => 'add', 'reservation' => 'add', 'clear' => 'clear']],
];

if (($argv[1] ?? '') === 'render') {
	$controller = $argv[3] ?? 'stock';
	if (!isset($areas[$controller])) exit(1);
	$fixture = ['values' => ['keyword' => 'needle', 'warehouseid' => '3', 'itemid' => '31'], 'options' => ['warehouseid' => ['0' => 'TOOLBAR_ALL', '3' => 'Fixture warehouse']]];
	if (($argv[5] ?? '') === 'historical') { $fixture['historical'] = true; $fixture['values']['stockdate'] = '2026-10-01'; }
	$page = toolbarPage($argv[2] ?? 'de_DE', 'items/' . $controller, $argv[4] ?? 'index', 'layout', ['view', 'add', 'edit', 'delete'], ($argv[5] ?? '') === 'readonly', 'index', false, false, false, null, $fixture);
	echo json_encode($page, JSON_THROW_ON_ERROR); exit;
}

function stockButtonAttributes(DOMElement $button): array {
	$attributes = [];
	foreach ($button->attributes as $attribute) if ($attribute->name !== 'class') $attributes[$attribute->name] = $attribute->value;
	ksort($attributes); return $attributes;
}

foreach (['de_DE', 'en_US'] as $locale) foreach ($areas as $controller => [$class, $legacyClass, $icons]) {
	$translator = buttonTranslations($locale); $translator->loadDir('items', $root . '/languages/' . $locale . '/items');
	foreach (['index', 'search', 'select', 'edit', 'view', 'export', 'add'] as $action) foreach (['index', 'select'] as $context) {
		toolbarContext('items', $controller, $action);
		Zend_Controller_Front::getInstance()->getRequest()->setParam('context_action', $context);
		foreach ([false, true] as $readonly) foreach ([false, true] as $historical) {
			$form = new $class(); $legacy = new $legacyClass();
			if ($historical && $controller === 'stock') { $form->setHistoricalMode(); $legacy->setHistoricalMode(); }
			if ($readonly) { $form->setMode('readonly'); $legacy->setMode('readonly'); }
			$enabled = $action === 'index' || ($action === 'search' && $context === 'index');
			foreach ($legacy->getElements() as $name => $old) {
				$expected = $old;
				if ($enabled && isset($icons[$name])) {
					$expected += ['icon' => $icons[$name], 'iconFormat' => 'svg'];
					if ($name === 'clear') $expected = array_replace($expected, ['label' => 'CLEAR', 'iconOnly' => true]);
				}
				check($form->getElement($name) === $expected, 'Stock presentation changed a field contract: ' . $controller . '/' . $action . '/' . $name);
				if (($old['type'] ?? '') !== 'button') continue;
				$extra = ['id' => 'fixture-' . $name, 'value' => '0', 'data-id' => '17', 'data-module' => 'items', 'data-controller' => 'item', 'href' => '/fixture', 'onclick' => 'fixture()', 'data-autosave' => 'false'];
				$newHtml = $form->renderElementWithAttribs($name, $extra); $oldHtml = $legacy->renderElementWithAttribs($name, $extra);
				if ($expected === $old) { check($newHtml === $oldHtml || presentedByStandardIcons($form, $name), 'Excluded stock markup changed'); continue; }
				$newButton = buttonDom($newHtml)->firstChild; $oldButton = buttonDom($oldHtml)->firstChild;
				check(stockButtonAttributes($newButton) === stockButtonAttributes($oldButton), 'Native/event/route attributes changed: ' . $name);
				foreach (explode(' ', $oldButton->getAttribute('class')) as $css) check(in_array($css, explode(' ', $newButton->getAttribute('class')), true), 'Legacy event class lost');
				check($newButton->getAttribute('name') === $name && $newButton->getAttribute('type') === 'button', 'Button identity changed');
				check($newButton->getElementsByTagName('use')->item(0)->getAttribute('href') === '#dw-icon-' . ($icons[$name] === 'clear' ? 'close' : $icons[$name]), 'Wrong stock SVG');
				check($newButton->hasAttribute('disabled') === $readonly, 'Readonly stock action changed');
			}
		}
	}
	foreach ([[], ['view']] as $rights) {
		toolbarContext('items', $controller, 'index', $rights);
		$form = new $class(); $legacy = new $legacyClass();
		foreach ($icons as $name => $icon) check(($form->renderElement($name) === '') === ($legacy->renderElement($name) === ''), 'SVG changes action visibility for limited user');
	}
	foreach (['item', 'inventory', 'stockplanning', 'pricerule', $controller === 'stock' ? 'ledger' : 'stock'] as $excluded) {
		toolbarContext('items', $excluded, 'index');
		check((new $class())->getElements() === (new $legacyClass())->getElements(), 'Stock SVG escaped its runtime controller');
	}
}
echo "PASS: $checks stock/movement metadata, attributes, scopes, historical, readonly and permission checks\n";
