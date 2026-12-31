<?php

// The price cell of the item list names the currency of its own row (VM-218): a currency without a symbol in the locale by
// its code, apart from the amount, and a row without a currency in the default currency of the locale, never in that of
// the row before; the shared currency of the request keeps its format. Run with: php tests/items/item-list-currency.php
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
$nbsp = "\u{00A0}";
$expected = [
	'de_DE' => ['768,00' . $nbsp . 'CHF', '5,00' . $nbsp . '€', '10,00' . $nbsp . '€', '12,00' . $nbsp . '$'],
	'en_US' => ['CHF' . $nbsp . '768.00', '$5.00', '€10.00', '$12.00'],
];
foreach ($expected as $locale => $cells) {
	Zend_Registry::set('Zend_Locale', $locale);
	$shared = new Zend_Currency(['locale' => $locale, 'precision' => 2]);
	Zend_Registry::set('Zend_Currency', $shared);
	$before = $shared->toCurrency(1);
	$rows = [['id' => 1, 'price' => '768.0000', 'currency' => 'CHF'], ['id' => 2, 'price' => '5.0000', 'currency' => ''],
		['id' => 3, 'price' => '10.0000', 'currency' => 'EUR'], ['id' => 4, 'price' => '12.0000', 'currency' => 'USD']];
	$list = new Items_Model_List_Items(['items' => $rows, 'context' => ['action' => 'index']]);
	$price = current(array_filter($list->getColumns(), static fn(array $column): bool => $column['name'] === 'price'));
	$shown = array_map(static fn(array $row): string => html_entity_decode((string)$list->renderCell($row, $price), ENT_QUOTES, 'UTF-8'), $rows);
	foreach ($shown as $index => $text) $check(preg_replace('/\s/u', $nbsp, $text) === preg_replace('/\s/u', $nbsp, $cells[$index]), "$locale row " . ($index + 1) . ': ' . json_encode($text, JSON_UNESCAPED_UNICODE));
	$check($shared->toCurrency(1) === $before, "$locale: the list changed the shared currency to " . $shared->toCurrency(1));
	// The CSV keeps the bare price and the code of each row.
	$stream = fopen('php://temp', 'w+');
	$list->writeCsv($stream); rewind($stream); $csv = stream_get_contents($stream); fclose($stream);
	$check(str_contains($csv, ';768.0000;CHF') && str_contains($csv, ';5.0000;') && !str_contains($csv, $nbsp), "$locale: the CSV changed: " . $csv);
}
echo 'PASS: ' . $checks . " item list price cell checks in de_DE and en_US\n";
