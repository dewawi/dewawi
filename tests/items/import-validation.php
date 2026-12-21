<?php

// Run with: php tests/items/import-validation.php (no database required).
if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root.'/library'.PATH_SEPARATOR.get_include_path());
spl_autoload_register(static function(string $class) use ($root): void {
	if($file = stream_resolve_include_path(str_replace('_', '/', $class).'.php')) { require_once $file; return; }
	$parts = explode('_', $class);
	if(count($parts) < 3) return;
	$module = array_shift($parts);
	$file = $root.'/application/modules/'.strtolower($module).'/'.strtolower(array_shift($parts)).'s/'.implode('/', $parts).'.php';
	if(is_file($file)) require_once $file;
});
$checks = 0;
function checkValidation(bool $condition, string $message): void { global $checks; $checks++; if(!$condition) throw new RuntimeException($message); }
function validationRows(string $csv, Items_Service_ImportValidation $report): array
{
	$stream = fopen('php://temp', 'w+'); fwrite($stream, $csv); rewind($stream);
	try { return Items_Service_CsvImport::read($stream, ';', '"', ['sku'], $report); }
	finally { fclose($stream); }
}
$report = new Items_Service_ImportValidation();
$rows = validationRows("sku;description\nA;\"First\nSecond\"\n\nB;Text\n", $report);
checkValidation(array_column($rows, '_line') === [2, 4] && array_column($rows, '_physicalLine') === [2, 5], 'Logical/physical numbering or blank records changed');
$report = new Items_Service_ImportValidation();
try { validationRows("title;title\nOne;Two\nThree;Four\n", $report); throw new RuntimeException('Invalid header accepted'); }
catch(Items_Service_ImportValidation $e) {
	$data = $e->report();
	checkValidation(!$data['complete'] && $data['total'] === 2 && $data['checked'] === 0 && array_diff(['duplicate_header', 'missing_column', 'fatal_header'], array_column($data['errors'], 'reason')) === [], 'Header report omitted errors or claimed completion');
}
$report = new Items_Service_ImportValidation();
try { validationRows("sku;_line;_line\nA;3;4\n", $report); throw new RuntimeException('Duplicate internal-looking header accepted'); }
catch(Items_Service_ImportValidation $e) { checkValidation(in_array('duplicate_header', array_column($e->report()['errors'], 'reason'), true), 'Reserved metadata weakened duplicate-header validation'); }
$report = new Items_Service_ImportValidation();
try {
	for($i = 0; $i <= Items_Service_ImportValidation::MAX_ERRORS; $i++) $report->add(['_line' => $i + 2, 'sku' => 'Limit', 'price' => str_repeat('X', 1000)], 'price', 'decimal');
	throw new RuntimeException('Error count was unbounded');
} catch(Items_Service_ImportValidation $e) {
	$data = $e->report();
	checkValidation(!$data['complete'] && count($data['errors']) <= Items_Service_ImportValidation::MAX_ERRORS + 1 && end($data['errors'])['reason'] === 'fatal_limit' && mb_strlen($data['errors'][0]['value']) === 512, 'Report limits or explicit incomplete status failed');
}
$report = new Items_Service_ImportValidation();
try { validationRows("sku\n".str_repeat("A\n", Items_Service_CsvImport::MAX_ROWS + 1), $report); throw new RuntimeException('CSV row limit bypassed'); }
catch(Items_Service_ImportValidation $e) { checkValidation(!$e->report()['complete'] && end($e->report()['errors'])['reason'] === 'fatal_limit', 'Row limit did not stop with an incomplete report'); }
$report = new Items_Service_ImportValidation();
$report->setRows([['_line' => 2, 'parentsku' => 'PARENT', 'sku' => 'OPTION-A'], ['_line' => 3, 'parentsku' => 'PARENT', 'sku' => 'OPTION-B']], 'parentsku');
$report->ambiguous('PARENT', 'parentsku');
checkValidation(array_column($report->report()['errors'], 'value') === ['PARENT', 'PARENT'], 'Parent identity reporting used option SKUs');
foreach(['de_DE', 'en_US'] as $locale) {
	$translator = new DEEC_Translate($locale); $translator->loadModule('items');
	foreach(['ambiguous_sku','duplicate_sku','category_missing','category_ambiguous','fatal_processing','fatal_parser','visibility'] as $reason) {
		$message = Items_Service_ImportReport::message(['reason' => $reason, 'context' => ['segment' => 'Example', 'shop' => '1']], fn($key, $args = []) => $translator->t($key, $args));
		checkValidation(!str_contains($message, 'ITEMS_IMPORT_') && str_contains($message, 'Example'), 'Missing report translation: '.$locale.' '.$reason);
	}
	foreach(['id_mismatch', 'item_missing'] as $reason) checkValidation(!str_contains(Items_Service_ImportReport::message(['reason' => $reason, 'context' => []], fn($key, $args = []) => $translator->t($key, $args)), 'ITEMS_IMPORT_'), 'Missing report translation: '.$locale.' '.$reason);
}
checkValidation(mb_check_encoding(Items_Service_ImportValidation::text("bad\xff"), 'UTF-8'), 'Report retained invalid encoding');
echo "PASS: $checks report bounds, parser counts, multiline numbering, safe text and DE/EN messages\n";
