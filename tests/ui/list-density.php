<?php

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

// UI5: list column type classes, keyboard-reachable inline values and the compact pagination summary.
// Run with: php tests/ui/list-density.php (no database, no application bootstrap). Browser layout: tests/ui/list-density.py.
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function (string $class) use ($root): void {
	if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) {
		require_once $path;
		return;
	}
	$parts = explode('_', $class);
	if (count($parts) < 3) return;
	$path = $root . '/application/modules/' . strtolower(array_shift($parts)) . '/' . strtolower(array_shift($parts)) . 's/' . implode('/', $parts) . '.php';
	if (is_file($path)) require_once $path;
});
require_once $root . '/application/views/helpers/Pagination.php';
require_once $root . '/application/views/helpers/Translate.php';

$checks = 0;
function check(bool $condition, string $message): void
{
	global $checks;
	$checks++;
	if (!$condition) throw new RuntimeException($message);
}

class ListDensityFixture extends DEEC_List
{
	protected function buildColumns()
	{
		return [
			['name' => 'title', 'label' => 'TITLE', 'type' => 'text'],
			['name' => 'quantity', 'label' => 'QUANTITY', 'type' => 'number'],
			['name' => 'quantity_text', 'field' => 'quantity', 'label' => 'QUANTITY', 'type' => 'text'],
			['name' => 'notes', 'label' => 'NOTES', 'type' => 'editable_note', 'empty_label' => 'TOOLBAR_NEW'],
			['name' => 'state', 'label' => 'STATE', 'type' => 'state_badge', 'option_key' => 'states', 'class' => 'dw-col-state state', 'state_map' => ['100' => 'default']],
		];
	}
}

// Every list keeps its semantic column classes and adds exactly one content type class per cell.
$lists = 0;
foreach (glob($root . '/application/modules/*/models/List/*.php') as $file) {
	$module = basename(dirname($file, 3));
	$class = ucfirst($module) . '_Model_List_' . basename($file, '.php');
	$list = new $class(['module' => $module, 'controller' => strtolower(basename($file, '.php'))]);
	$lists++;
	foreach ($list->getColumns() as $column) {
		$type = str_replace('_', '-', (string)($column['type'] ?? 'text'));
		$classes = explode(' ', $list->getCellClass($column));
		check(!str_contains((string)$column['class'], 'dw-col--'), $class . ': normalized column class changed');
		check(array_slice($classes, 0, -1) === array_values(array_filter(explode(' ', (string)$column['class']))), $class . ': semantic column classes changed');
		check(end($classes) === 'dw-col--' . $type && preg_match('/^dw-col--[a-z0-9-]+$/', end($classes)) === 1, $class . ': missing type class for ' . $column['name']);
	}
}
check($lists >= 50, 'List models were not found');
foreach (['Stocks' => ['quantity', 'reserved', 'available', 'incoming', 'forecastavailable'], 'Ledgers' => ['quantity'], 'StockHistory' => ['quantity'], 'Stockplannings' => ['quantity', 'fulfilled', 'remaining']] as $name => $fields) {
	$class = 'Items_Model_List_' . $name;
	$types = array_column((new $class())->getColumns(), 'type', 'name');
	foreach ($fields as $field) check(($types[$field] ?? '') === 'number', $name . ': quantity column is not typed as number: ' . $field);
}

foreach (['de_DE', 'en_US'] as $locale) {
	$translator = new DEEC_Translate($locale);
	$translator->loadDir('default', $root . '/languages/' . $locale . '/default');
	Zend_Registry::set('DEEC_Translate', $translator);
	Zend_Registry::set('Zend_Locale', new Zend_Locale($locale));

	// Number cells render like text cells (same value, escaping and exports); only their alignment differs.
	$list = new ListDensityFixture(['module' => 'items', 'controller' => 'stock', 'options' => ['states' => ['100' => 'STATES_CREATED']]]);
	$columns = array_column($list->getColumns(), null, 'name');
	$item = ['id' => 7, 'title' => '<b>A&B</b>', 'quantity' => '1250.5', 'notes' => "Line 1\nLine 2", 'state' => '100'];
	check($list->renderCell($item, $columns['quantity']) === $list->renderCell($item, $columns['quantity_text']), 'Number cells render differently from text cells');
	check($list->getCellClass($columns['state']) === 'dw-col-state state dw-col--state-badge', 'State badge cell class');

	// Inline notes and states: focusable buttons that open the existing editor; attributes otherwise unchanged.
	foreach ([$item, ['notes' => ''] + $item] as $row) {
		$dom = new DOMDocument();
		$dom->loadHTML('<?xml encoding="UTF-8"><main>' . $list->renderCell($row, $columns['notes']) . $list->renderCell($row, $columns['state']) . '</main>', LIBXML_NOERROR);
		$editables = (new DOMXPath($dom))->query('//*[contains(concat(" ", @class, " "), " editable ")]');
		check($editables->length === 2, 'Editable note and state are not rendered');
		foreach ($editables as $editable) {
			check($editable->getAttribute('tabindex') === '0' && $editable->getAttribute('role') === 'button', 'Inline value is not keyboard reachable');
			foreach (['data-name', 'data-module', 'data-controller', 'data-id', 'data-type'] as $attribute) check($editable->hasAttribute($attribute), 'Inline editor contract lost ' . $attribute);
		}
		check($editables->item(0)->getAttribute('data-type') === 'textarea' && $editables->item(1)->getAttribute('data-type') === 'select', 'Inline editor types changed');
		check($editables->item(1)->getAttribute('data-row-class') === 'dw-row--default', 'State row class changed');
	}

	// Pagination: one summary from the existing values; controls unchanged.
	$view = new Zend_View();
	$view->addHelperPath($root . '/application/views/helpers', 'Zend_View_Helper_');
	$helper = new Zend_View_Helper_Pagination();
	$helper->setView($view);
	$expected = [
		'de_DE' => ['Keine Datensätze', '1 von 1', '1–25 von 148', '126–148 von 148', '1–25 von 12.345', '0 von 148'],
		'en_US' => ['No records', '1 of 1', '1–25 of 148', '126–148 of 148', '1–25 of 12,345', '0 of 148'],
	][$locale];
	$cases = [
		['count' => 0, 'start' => 0, 'end' => 0, 'records' => 0, 'page' => 1, 'limit' => 25, 'pages' => 0],
		['count' => 1, 'start' => 1, 'end' => 1, 'records' => 1, 'page' => 1, 'limit' => 25, 'pages' => 1],
		['count' => 25, 'start' => 1, 'end' => 25, 'records' => 148, 'page' => 1, 'limit' => 25, 'pages' => 6],
		['count' => 23, 'start' => 126, 'end' => 148, 'records' => 148, 'page' => 6, 'limit' => 25, 'pages' => 6],
		['count' => 25, 'start' => 1, 'end' => 25, 'records' => 12345, 'page' => 1, 'limit' => 25, 'pages' => 494],
		['count' => 0, 'start' => 176, 'end' => 148, 'records' => 148, 'page' => 8, 'limit' => 25, 'pages' => 6],
	];
	foreach ($cases as $index => $pagination) {
		$view->pagination = $pagination;
		$html = $helper->Pagination();
		$dom = new DOMDocument();
		$dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR);
		$xpath = new DOMXPath($dom);
		$summary = trim($xpath->query('//div[@class="dw-pagination__summary"]')->item(0)->textContent);
		check($summary === $expected[$index], $locale . ': pagination summary "' . $summary . '" instead of "' . $expected[$index] . '"');
		check($xpath->query('//div[@id="pagination" and @class="dw-pagination"]')->length === 1, 'Pagination container changed');
		check($xpath->query('//select[@id="pagination-limit" and @name="limit"]/option')->length === 4 && $xpath->query('//select[@id="pagination-limit"]/option[@selected]')->item(0)->getAttribute('value') === '25', 'Page size control changed');
		check($xpath->query('//select[@id="pagination-page" and @name="page"]/option')->length === max(1, $pagination['pages']), 'Page control changed');
		check(str_contains($html, $translator->t('PAGINATION_OF') . ' ' . max(1, $pagination['pages'])), 'Page count changed');
		check(!str_contains($html, $translator->t('PAGINATION_DISPLAYED')) && !str_contains($html, $translator->t('PAGINATION_TOTAL') . ':'), 'Old repeated pagination labels are still shown');
	}
}

echo 'PASS: ' . $checks . " list type class, inline keyboard and pagination summary checks over {$lists} lists\n";
