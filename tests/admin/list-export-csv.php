<?php

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

// The item and stock list exports write CSV like DEEC_List: UTF-8 BOM, semicolons, RFC 4180 quoting without a backslash
// escape and no formula run from a cell, with their columns unchanged. DEEC_List::writeCsv() keeps its output byte for byte.
// Run with: php tests/admin/list-export-csv.php (no database required).
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());

spl_autoload_register(static function(string $class) use ($root): void {
	if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) {
		require_once $path;
		return;
	}

	$parts = explode('_', $class);
	if (count($parts) >= 3) {
		$module = array_shift($parts);
		$base = $module === 'Application' ? '/application/' : '/application/modules/' . strtolower($module) . '/';
		$path = $root . $base . strtolower(array_shift($parts)) . 's/' . implode('/', $parts) . '.php';
		if (is_file($path)) require_once $path;
	}
});

$checks = 0;
function check(bool $condition, string $message): void
{
	global $checks;
	if (!$condition) throw new RuntimeException($message);
	$checks++;
}

// The tags of an item without a database.
class Application_Model_DbTable_Tagentity
{
	public function getTagEntities(string $module, string $controller, int $id): array
	{
		return $id === 7 ? [['tag' => '=Aktion'], ['tag' => 'Sommer; "neu"']] : [];
	}
}

// The rows of $file after its BOM, read by a strict RFC 4180 reader.
function readCsv(string $file): array
{
	$content = file_get_contents($file);
	check(substr($content, 0, 3) === "\xEF\xBB\xBF", basename($file) . ' has no UTF-8 BOM');
	check(substr_count($content, "\xEF\xBB\xBF") === 1, basename($file) . ' repeats its BOM');
	$stream = fopen('php://temp', 'w+');
	fwrite($stream, substr($content, 3));
	rewind($stream);
	$rows = [];
	while (($row = fgetcsv($stream, 0, ';', '"', '')) !== false) $rows[] = $row;
	fclose($stream);

	return $rows;
}

// Values a spreadsheet would run as a formula, also after blanks, and values it must keep: numbers, decimal commas,
// quotes before a backslash, line breaks and empty cells.
$cases = [
	'=HYPERLINK("http://example.invalid";"x")' => '\'=HYPERLINK("http://example.invalid";"x")',
	'+1+2' => "'+1+2",
	'-2+3' => "'-2+3",
	'@SUM(A1)' => "'@SUM(A1)",
	' =1' => "' =1",
	"\t+A1" => "'\t+A1",
	"\r\n-A1" => "'\r\n-A1",
	'- Aufzählung' => "'- Aufzählung",
	'-3.5000' => '-3.5000',
	'+4' => '+4',
	'-12,5' => '-12,5',
	'12.3400' => '12.3400',
	'0' => '0',
	'Pfad C:\\temp\\"x"\\' => 'Pfad C:\\temp\\"x"\\',
	"Zeile 1\nZeile 2; \"Ende\"" => "Zeile 1\nZeile 2; \"Ende\"",
	'' => '',
];

$directory = sys_get_temp_dir() . '/dewawi-list-export-' . bin2hex(random_bytes(6)) . '/';
mkdir($directory, 0700);

try {
	// Stock export: one row per case in the title, its header and column order unchanged.
	$stock = [];
	foreach (array_keys($cases) as $index => $value) {
		$stock[] = (object)['sku' => 'S' . $index, 'itemtitle' => (string)$value, 'warehousecode' => 'W1', 'warehousetitle' => 'Lager; "Nord"',
			'quantity' => '-3.0000', 'reserved' => '1.0000', 'available' => '-4.0000', 'incoming' => null, 'cost' => '2,50', 'stockvalue' => '-7.5000'];
	}
	$result = (new Items_Service_StockExportService())->export($directory, $stock);
	check(preg_match('/^stock-\d{8}-\d{6}\.csv$/', $result['name']) === 1 && $result['path'] === $directory . $result['name'], 'Stock export file name changed');
	$rows = readCsv($result['path']);
	check($rows[0] === ['SKU', 'Title', 'Warehouse code', 'Warehouse', 'Quantity', 'Reserved', 'Available', 'Incoming', 'Cost', 'Stock value'], 'Stock export header changed');
	check(count($rows) === count($cases) + 1, 'Stock export rows shifted');
	foreach (array_values($cases) as $index => $expected) {
		$row = $rows[$index + 1];
		check(count($row) === 10, 'Stock export cells shifted in row ' . $index);
		check($row[1] === $expected, 'Stock export title not protected or changed: ' . json_encode($row[1]));
		check(array_slice($row, 2) === ['W1', 'Lager; "Nord"', '-3.0000', '1.0000', '-4.0000', '', '2,50', '-7.5000'], 'Stock export numbers changed in row ' . $index);
	}

	// Item export: every text column, the category and the tags are protected; numbers stay as they are.
	$items = [];
	foreach (array_keys($cases) as $index => $value) {
		$items[] = (object)['id' => $index + 1, 'catid' => $index % 2 ? 3 : 4, 'sku' => (string)$value, 'gtin' => '+4012345678901', 'title' => (string)$value,
			'description' => (string)$value, 'quantity' => '-1.0000', 'price' => '-9.9900', 'currency' => 'EUR', 'taxid' => 1, 'manufacturersku' => '@M',
			'manufacturergtin' => null, 'length' => '0.5000', 'width' => '1,5', 'height' => '-0.2500', 'weight' => '2.0000'];
	}
	$options = ['categories' => [3 => ['title' => '=Kategorie'], 4 => ['title' => 'Pumpen; "Serie"']]];
	$result = (new Items_Service_ItemExportService())->export($directory, $items, ['options' => $options]);
	check(preg_match('/^items-\d{8}-\d{6}\.csv$/', $result['name']) === 1, 'Item export file name changed');
	$rows = readCsv($result['path']);
	check($rows[0] === ['id', 'sku', 'gtin', 'title', 'description', 'quantity', 'price', 'currency', 'taxid', 'manufacturersku', 'manufacturergtin', 'length',
		'width', 'height', 'weight', 'category', 'tags'], 'Item export header changed');
	check(count($rows) === count($cases) + 1, 'Item export rows shifted');
	foreach (array_values($cases) as $index => $expected) {
		$row = $rows[$index + 1];
		check(count($row) === 17, 'Item export cells shifted in row ' . $index);
		check([$row[1], $row[3], $row[4]] === [$expected, $expected, $expected], 'Item export text not protected or changed: ' . json_encode($row[4]));
		check([$row[0], $row[2], $row[5], $row[6], $row[7], $row[8], $row[9], $row[10], $row[11], $row[12], $row[13], $row[14]]
			=== [(string)($index + 1), '+4012345678901', '-1.0000', '-9.9900', 'EUR', '1', "'@M", '', '0.5000', '1,5', '-0.2500', '2.0000'], 'Item export values changed in row ' . $index);
		check($row[15] === ($index % 2 ? "'=Kategorie" : 'Pumpen; "Serie"'), 'Item export category not protected');
		check($row[16] === ($index === 6 ? "'=Aktion, Sommer; \"neu\"" : ''), 'Item export tags not protected');
	}

	// The export cannot be written: no file, no warning about the path.
	$warnings = [];
	set_error_handler(static function(int $level, string $message) use (&$warnings): bool { $warnings[] = $message; return true; });
	try {
		(new Items_Service_ItemExportService())->export($directory . 'missing/', $items, ['options' => $options]);
		check(false, 'Item export wrote into a missing directory');
	} catch (RuntimeException $exception) {
		check($exception->getMessage() === 'Unable to create item export file.', 'Item export failure message changed');
	} finally {
		restore_error_handler();
	}
	check(!is_dir($directory . 'missing'), 'Item export created a directory');

	// DEEC_List::writeCsv() writes the same bytes as before it used the shared writer.
	$list = new DEEC_List(['items' => [
		['name' => '=1+1', 'tags' => ['@a', 'b'], 'note' => null, 'price' => '-2.5000', 'text' => "a\\\"b\nc; d"],
		['name' => 'Normal', 'tags' => [], 'note' => ' -x', 'price' => '3,5', 'text' => ''],
	], 'columns' => [
		['field' => 'name', 'label' => 'Name; "x"'],
		['field' => 'tags', 'label' => 'Tags'],
		['field' => 'note', 'label' => 'Note'],
		['field' => 'price', 'label' => 'Price'],
		['field' => 'text', 'label' => 'Text'],
		['type' => 'actions', 'label' => 'Actions'],
	]]);
	$stream = fopen('php://temp', 'w+');
	$list->writeCsv($stream);
	rewind($stream);
	$content = stream_get_contents($stream);
	fclose($stream);
	$expected = "\xEF\xBB\xBF" . "\"Name; \"\"x\"\"\";Tags;Note;Price;Text\n" . "'=1+1;\"'@a, b\";;-2.5000;\"a\\\"\"b\nc; d\"\n" . "Normal;;\"' -x\";3,5;\n";
	check($content === $expected, 'DEEC_List CSV output changed: ' . json_encode($content));

	// The reversible mode gives back every value exactly and still neutralizes every formula start, also after an apostrophe.
	$values = ['', 'text', "'", "''", "'x", "''=x", "'=1+1", '=1+1', '+4', '-5', '-1,5', '-2.5000', '@a', '@', '=', '-', '+',
		"\t=x", "\r=x", "\n-x", " =x", "\t-2+3", "\x00@a", '0042', '1e5', "a\nb", '<b>x</b>', 'ä=ö', "\u{FEFF}=x"];
	mt_srand(4207);
	$alphabet = ["'", '=', '+', '-', '@', "\t", "\r", "\n", ' ', '0', '1', ',', '.', 'a', '"', ';', 'ä'];
	for ($i = 0; $i < 3000; $i++) {
		$value = '';
		for ($length = mt_rand(0, 6); $length > 0; $length--) $value .= $alphabet[mt_rand(0, count($alphabet) - 1)];
		$values[] = $value;
	}
	foreach ($values as $value) {
		$written = DEEC_List::neutralizeFormula($value, true);
		check(DEEC_List::restoreFormula($written) === $value, 'Reversible CSV value not restored: ' . json_encode($value));
		$plain = DEEC_List::neutralizeFormula($value);
		check($written === ($plain === $value && !str_starts_with($value, "'") ? $value : "'" . $value), 'Reversible CSV value differs from the formula rule: ' . json_encode($value));
		// A spreadsheet runs no formula from the written cell: it starts with an apostrophe or with no formula character.
		check(str_starts_with($written, "'") || !preg_match('/^[\x00-\x20]*[=+\-@]/', $written) || is_numeric(trim($written)) || preg_match('/^-?\d+(?:,\d+)?$/D', trim($written)), 'Reversible CSV value runs a formula: ' . json_encode($value));
	}
	foreach (["'x" => "''x", "'=1+1" => "''=1+1", '=1+1' => "'=1+1", "\t@a" => "'\t@a", "\r+1x" => "'\r+1x", '-5' => '-5', 'x' => 'x', '' => ''] as $value => $expected) {
		check(DEEC_List::neutralizeFormula((string)$value, true) === $expected, 'Reversible CSV mutant not prefixed: ' . json_encode($value));
	}

	// writeCsvRows() keeps its bytes without the flag and round-trips through an RFC 4180 reader with it.
	$rows = [["'x", '=1+1', "a\r\nb", null, '-5', 'x"y;z']];
	$write = static function (?bool $reversible = null) use ($rows): string {
		$stream = fopen('php://temp', 'w+');
		$reversible === null ? DEEC_List::writeCsvRows($stream, ['a', 'b', 'c', 'd', 'e', 'f'], $rows) : DEEC_List::writeCsvRows($stream, ['a', 'b', 'c', 'd', 'e', 'f'], $rows, $reversible);
		rewind($stream);
		$content = stream_get_contents($stream);
		fclose($stream);
		return $content;
	};
	check($write() === $write(false), 'writeCsvRows() default changed');
	check($write() === "\xEF\xBB\xBFa;b;c;d;e;f\n'x;'=1+1;\"a\r\nb\";;-5;\"x\"\"y;z\"\n", 'writeCsvRows() output changed: ' . json_encode($write()));
	$content = $write(true);
	check($content === "\xEF\xBB\xBFa;b;c;d;e;f\n''x;'=1+1;\"a\r\nb\";;-5;\"x\"\"y;z\"\n", 'Reversible writeCsvRows() output wrong: ' . json_encode($content));
	$stream = fopen('php://temp', 'w+');
	fwrite($stream, substr($content, 3));
	rewind($stream);
	fgetcsv($stream, null, ';', '"', '');
	$read = array_map([DEEC_List::class, 'restoreFormula'], fgetcsv($stream, null, ';', '"', ''));
	fclose($stream);
	check($read === ["'x", '=1+1', "a\r\nb", '', '-5', 'x"y;z'], 'Reversible CSV not read back: ' . json_encode($read));
} finally {
	foreach (glob($directory . '*') as $file) unlink($file);
	rmdir($directory);
}

echo "PASS list export csv ({$checks} checks)\n";
