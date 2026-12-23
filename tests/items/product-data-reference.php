<?php

if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// The checked-in field reference and templates equal a fresh generation, the check detects drift, and the templates hold
// only supported, importable columns and synthetic values without tenant IDs.
$root = dirname(__DIR__, 2);
$source = $root.'/docs/product-data';
$directory = sys_get_temp_dir().'/dewawi-product-data-'.bin2hex(random_bytes(8));
mkdir($directory, 0700);
$checks = 0;
function referenceCheck(bool $condition, string $message): void {
	global $checks;
	if(!$condition) throw new RuntimeException($message);
	$checks++;
}
function referenceRun(string ...$arguments): array {
	global $root;
	exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/tools/product-data-reference.php').' '.implode(' ', array_map('escapeshellarg', $arguments)).' 2>&1', $output, $code);
	return [$code, implode("\n", $output)];
}
function referenceCsv(string $path): array {
	$stream = fopen($path, 'r');
	$rows = [];
	while(($row = fgetcsv($stream, null, ';', '"', '')) !== false) $rows[] = $row;
	fclose($stream);
	return $rows;
}
try {
	[$code, $output] = referenceRun('--check');
	referenceCheck($code === 0, 'checked-in reference is outdated: '.$output);
	[$code, $output] = referenceRun('--check', '--out='.$directory);
	referenceCheck($code === 1 && str_contains($output, 'field-reference.json'), 'missing files are reported: '.$output);
	[$code, $output] = referenceRun('--out='.$directory.'/missing');
	referenceCheck($code === 2 && !is_dir($directory.'/missing'), 'an unknown output directory is refused');
	[$code] = referenceRun('--out='.$directory);
	referenceCheck($code === 0, 'generation into an output directory');
	$generated = [];
	foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) $generated[] = substr($file->getPathname(), strlen($directory) + 1);
	sort($generated);
	$expected = ['field-reference.json', 'field-reference.md'];
	foreach(['items', 'attributes', 'options', 'status', 'status-date'] as $name) array_push($expected, 'templates/'.$name.'.csv', 'templates/examples/'.$name.'.csv');
	array_push($expected, 'templates/product-data.xlsx', 'templates/examples/product-data.xlsx');
	sort($expected);
	referenceCheck($generated === $expected, 'generated files: '.implode(', ', $generated));
	foreach($generated as $name) if(!str_ends_with($name, '.xlsx')) referenceCheck(file_get_contents($directory.'/'.$name) === file_get_contents($source.'/'.$name), $name.' equals the checked-in file');
	[$code, $output] = referenceRun('--check', '--out='.$directory);
	referenceCheck($code === 0, 'a generated directory is current');
	file_put_contents($directory.'/templates/items.csv', "sku;id\n");
	[$code, $output] = referenceRun('--check', '--out='.$directory);
	referenceCheck($code === 1 && str_contains($output, 'templates/items.csv'), 'a changed template is reported');

	$reference = json_decode(file_get_contents($source.'/field-reference.json'), true, 512, JSON_THROW_ON_ERROR);
	$excluded = $reference['excluded']['fields'];
	referenceCheck(in_array('clientid', $excluded, true) && in_array('deleted', $excluded, true), 'protected columns are listed');
	$templates = ['items' => 'items', 'attributes' => 'attributes', 'options' => 'options', 'status' => 'items', 'status-date' => 'items'];
	foreach($templates as $name => $sheet) {
		$fields = array_column($reference['sheets'][$sheet]['fields'], null, 'name');
		$header = referenceCsv($source.'/templates/'.$name.'.csv')[0];
		$examples = referenceCsv($source.'/templates/examples/'.$name.'.csv');
		referenceCheck($examples[0] === $header && count($examples) > 1, $name.' example has the template columns');
		foreach($header as $column) {
			referenceCheck(isset($fields[$column]) && $fields[$column]['supported'] && $fields[$column]['import']['csv'], $name.': '.$column.' is a supported import field');
			referenceCheck(!in_array($column, $excluded, true) && $column !== 'id', $name.': '.$column.' is no protected column');
		}
		foreach(array_slice($examples, 1) as $row) foreach($header as $index => $column) {
			// Tenant-specific IDs stay empty in the synthetic examples; names identify references instead.
			if($fields[$column]['type'] === 'integer' && $fields[$column]['reference'] !== null) referenceCheck($row[$index] === '', $name.': no ID in '.$column);
			// Like DEEC_List::neutralizeFormula(): leading control characters or spaces before = + - @, numbers excepted.
			referenceCheck(!preg_match('/^[\x00-\x20]*[=+\-@]/', $row[$index]) || preg_match('/^-?\d+(?:[.,]\d+)?$/D', trim($row[$index])), $name.': no formula in '.$column);
		}
	}
	foreach($reference['sheets'] as $sheet => $definition) foreach($definition['fields'] as $entry) {
		referenceCheck($entry['label']['de'] !== '' && $entry['label']['en'] !== '', $sheet.'.'.$entry['name'].' has labels');
		referenceCheck(isset($reference['conventions']['empty'][$entry['empty']['csv']], $reference['conventions']['empty'][$entry['empty']['excel']]), $sheet.'.'.$entry['name'].' empty behaviour is described');
	}
	$items = array_column($reference['sheets']['items']['fields'], null, 'name');
	referenceCheck($items['price']['protected'] && $items['price']['empty']['excel'] === 'keeps_unless_chosen' && $items['tax']['empty']['excel'] === 'keeps', 'protected prices and tax');
	referenceCheck($items['catid']['empty']['csv'] === 'error' && $items['category']['empty']['csv'] === 'clears_reference' && $items['lifecycle']['empty']['csv'] === 'error_existing_default_new', 'empty references and status');
	echo "PASS product data reference ({$checks} checks)\n";
} finally {
	exec('rm -rf '.escapeshellarg($directory));
}
