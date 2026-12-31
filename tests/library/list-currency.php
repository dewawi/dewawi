<?php

// A currency cell of a list names the currency of its own row (VM-221): a row without a currency shows the default currency
// of the locale, never that of the row before, and the shared currency of the request keeps its format. Covers DEEC_List
// currency columns and a list that formats amounts itself (shop orders). Run with: php tests/library/list-currency.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function(string $class) use ($root): void {
	if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) { require_once $path; return; }
	$parts = explode('_', $class);
	if (count($parts) < 3) return;
	$module = array_shift($parts);
	$base = $module === 'Application' ? '/application/' : '/application/modules/' . strtolower($module) . '/';
	$path = $root . $base . strtolower(array_shift($parts)) . 's/' . implode('/', $parts) . '.php';
	if (is_file($path)) require_once $path;
});
Zend_Controller_Action_HelperBroker::addPath($root . '/application/controllers/helpers', 'Application_Controller_Action_Helper');

$checks = 0;
$check = static function(bool $ok, string $message) use (&$checks): void { if (!$ok) throw new RuntimeException($message); $checks++; };
$plain = static fn(string $html): string => preg_replace('/\s/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8'));
$expected = ['de_DE' => ['10,00 £', '5,00 €', '7,00 €'], 'en_US' => ['£10.00', '$5.00', '€7.00']];
foreach ($expected as $locale => $cells) {
	Zend_Registry::set('Zend_Locale', $locale);
	$shared = new Zend_Currency(['locale' => $locale, 'precision' => 2]);
	Zend_Registry::set('Zend_Currency', $shared);
	$before = $shared->toCurrency(1);
	$rows = [['id' => 1, 'total' => '10', 'currency' => 'GBP'], ['id' => 2, 'total' => '5', 'currency' => ''], ['id' => 3, 'total' => '7', 'currency' => 'EUR']];
	$list = new DEEC_List(['items' => $rows, 'columns' => [['name' => 'total', 'label' => 'Total', 'type' => 'currency']], 'context' => ['action' => 'index']]);
	$column = $list->getColumns()[0];
	foreach ($rows as $index => $row) $check($plain((string)$list->renderCell($row, $column)) === $cells[$index], "$locale list row " . ($index + 1) . ': ' . $plain((string)$list->renderCell($row, $column)));
	$check($plain($list->renderSummaryValues(['GBP' => 10, 'EUR' => 7])) === $cells[0] . ' · ' . $cells[2], "$locale summary: " . $plain($list->renderSummaryValues(['GBP' => 10, 'EUR' => 7])));
	$check($shared->toCurrency(1) === $before, "$locale: the list changed the shared currency to " . $shared->toCurrency(1));
	// Shop orders format their amounts through the same method: one order in pounds leaves the next in its own currency.
	$orders = new Shops_Model_List_Orders(['items' => [], 'context' => ['action' => 'index']]);
	$check($plain($orders->amount(['total' => '10', 'currency' => 'GBP'])) === $cells[0] && $plain($orders->amount(['total' => '7', 'currency' => 'EUR'])) === $cells[2], "$locale: shop order amounts");
	$check($shared->toCurrency(1) === $before, "$locale: the shop orders changed the shared currency to " . $shared->toCurrency(1));
}
echo 'PASS: ' . $checks . " list currency cell checks (rows, summary, shop orders) in de_DE and en_US\n";
