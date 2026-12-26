<?php

// The CSV-ZIP of the product data export (PD-01 D3) on the tenants of the export suite: an unchanged archive imports
// without a write, values with formulas, apostrophes, line breaks and backslashes before quotes come back unchanged,
// placeholders of export files stay text, and every changed or foreign archive is refused with its reason before
// anything is read. Run with: python3 tests/items/attribute-import-db.py product-archive-db.php
require __DIR__.'/product-export-db.php';
$exportChecks = $checks;
$checks = 0;
$work = dirname($socket).'/archive';
mkdir($work, 0700);

function archiveRead(int $tenant, string $path): array
{
	Zend_Registry::set('Client', ['id' => $tenant]);
	try { return (new Items_Service_ProductArchive())->read($path, [Items_Service_WorkbookImport::class, 'known']); }
	finally { Zend_Registry::set('Client', ['id' => 7]); }
}
// The preview of a read workbook and, with $save, its import with the preview's own fingerprint or $fingerprint.
function archiveImport(int $tenant, array $book, bool $save = true, ?string $fingerprint = null): array
{
	Zend_Registry::set('Client', ['id' => $tenant]);
	try {
		$mapping = (new Items_Service_ExcelImport())->mapping($book);
		$workbook = new Items_Service_WorkbookImport();
		$preview = $workbook->process($book, $mapping);
		if($save) $workbook->process($book, $mapping, $fingerprint ?? $preview['fingerprint']);
		return $preview;
	} finally { Zend_Registry::set('Client', ['id' => 7]); }
}
function archiveEntries(string $path): array
{
	$zip = new ZipArchive();
	if($zip->open($path, ZipArchive::RDONLY) !== true) throw new RuntimeException('Export archive does not open');
	$entries = [];
	for($i = 0; $i < $zip->numFiles; $i++) $entries[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
	$zip->close();
	return $entries;
}
// A new archive of $entries; $setup changes its entries before it is written. A fixture that cannot be built fails.
function archiveWrite(array $entries, ?callable $setup = null): string
{
	global $work;
	static $number = 0;
	$path = $work.'/archive-'.(++$number).'.zip';
	$zip = new ZipArchive();
	if($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) throw new RuntimeException('Archive fixture not created');
	foreach($entries as $name => $bytes) if(!$zip->addFromString($name, $bytes)) throw new RuntimeException('Archive fixture entry '.$name.' not added');
	if($setup && $setup($zip) === false) throw new RuntimeException('Archive fixture not set up');
	if(!$zip->close()) throw new RuntimeException('Archive fixture not written: '.$zip->getStatusString());
	return $path;
}
function archiveManifest(array $entries, callable $change): array
{
	$manifest = json_decode($entries['manifest.json'], true, 512, JSON_THROW_ON_ERROR);
	$entries['manifest.json'] = json_encode($change($manifest), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	return $entries;
}
// The archive is refused with exactly one of the $expected reasons (with the entry in brackets), and nothing is written.
function archiveRefused(int $tenant, string $path, array $expected, string $case): void
{
	global $adapter;
	$writes = $adapter->writes;
	try { archiveRead($tenant, $path); throw new RuntimeException($case.': archive accepted'); }
	catch(InvalidArgumentException $e) {
		$messages = array_map(static fn($reason) => 'ITEMS_ZIP_INVALID ITEMS_ZIP_REASON ITEMS_ZIP_REASON_'.$reason, $expected);
		checkImport(in_array($e->getMessage(), $messages, true), $case.' refused with another reason: '.$e->getMessage());
	}
	checkImport($adapter->writes === $writes, $case.' wrote');
}
// Sets the recorded uncompressed size of $name in the local header and the central directory record.
function archiveSize(string $path, string $name, int $size): void
{
	$bytes = file_get_contents($path);
	$patched = 0;
	foreach(["PK\x03\x04" => [22, 26, 30], "PK\x01\x02" => [24, 28, 46]] as $signature => [$at, $length, $start]) {
		for($offset = strpos($bytes, $signature); $offset !== false; $offset = strpos($bytes, $signature, $offset + 4)) {
			if(substr($bytes, $offset + $start, unpack('v', substr($bytes, $offset + $length, 2))[1]) !== $name) continue;
			$bytes = substr_replace($bytes, pack('V', $size), $offset + $at, 4);
			$patched++;
		}
	}
	if($patched !== 2) throw new RuntimeException('Archive size of '.$name.' not patched');
	file_put_contents($path, $bytes);
}

$tenant = $csvTenant;
$demo = (int)$adapter->fetchOne("SELECT id FROM item WHERE clientid = ? AND sku = 'DEMO-1001'", [$tenant]);
// A backslash before a quote, stored placeholders of an item, an attribute and an option: all are text of the export.
foreach(['a\"b', 'C:\"Daten\"', '"\"', 'Ende\\'] as $index => $value) $adapter->insert('itematr', ['parentid' => $trickyId, 'itemid' => $trickyId, 'atrsetid' => 0, 'sku' => '000123', 'title' => 'Pfad '.$index, 'value' => $value, 'description' => $value, 'ordering' => 50 + $index, 'clientid' => $tenant]);
$adapter->update('item', ['description' => 'Typ #sku# bleibt'], ['id = ?' => $demo]);
$adapter->insert('itematr', ['parentid' => $demo, 'itemid' => $demo, 'atrsetid' => 0, 'sku' => 'DEMO-1001', 'title' => 'Code', 'value' => '#sku#', 'description' => '#sku# (#Code#)', 'ordering' => 90, 'clientid' => $tenant]);
$adapter->insert('itemopt', ['parentid' => $demo, 'itemid' => $demo, 'optsetid' => 0, 'sku' => 'DEMO-OPT-CODE', 'title' => 'Option für #sku#', 'ordering' => 90, 'clientid' => $tenant]);
$state = static fn(): array => roundtripState($tenant) + ['itemvariantopt' => $adapter->fetchAll('SELECT * FROM itemvariantopt ORDER BY id')];

// The own full CSV export: read with the apostrophe undone, the marker set, and imported without a single write.
[, $path] = exportFile($tenant, 'full', 'csv');
$book = archiveRead($tenant, $path);
$items = array_column($book['sheets']['Artikel']['rows'], null, 'sku');
$values = array_column(array_filter($book['sheets']['Attribute']['rows'], static fn($row) => $row['sku'] === '000123'), 'value', 'title');
// This database has no library: the documents sheet is written without records and not read again; user 11 may not view
// contacts, so the suppliers sheet stays out (tests/items/product-export-db.php).
checkImport($book['export'] === true && array_keys($book['sheets']) === array_values(array_intersect_key(Items_Service_ProductWorkbook::TITLES, array_flip(array_diff(Items_Service_ProductProfiles::sheets('full'), ['documents', 'suppliers', 'terms'])))) && $items['000123']['notes'] === $tricky[0] && $items['000123']['info'] === $tricky[2] && $items['000123']['description'] === implode(' | ', $tricky)
	&& $values['Merkmal 1'] === "'quoted" && $values['Merkmal 0'] === $tricky[0] && [$values['Pfad 0'], $values['Pfad 1'], $values['Pfad 2'], $values['Pfad 3']] === ['a\"b', 'C:\"Daten\"', '"\"', 'Ende\\'], 'Archive values differ from the stored values: '.json_encode([$items['000123'], $values]));
$before = $state(); $writes = $adapter->writes;
$preview = archiveImport($tenant, $book);
checkImport($preview['literal'] === true && $preview['summary']['changedItems'] === 0 && $preview['summary']['newItems'] === 0 && $preview['summary']['unchangedItems'] === 6 && $adapter->writes === $writes && $state() === $before, 'Own CSV export did not import unchanged: '.json_encode($preview['summary']).' writes '.($adapter->writes - $writes));
checkImport(!array_filter($preview['notices']['notices'], static fn($notice) => ($notice['reason'] ?? '') === 'placeholder'), 'Export file reported placeholders: '.json_encode($preview['notices']));

// One value changed in the archive changes exactly that field, as text; a backslash before a quote stays.
$entries = archiveEntries($path);
$entries['items.csv'] = str_replace('"Typ #sku# bleibt"', '"Pfad C:\""Daten\"" #sku#"', $entries['items.csv'], $replaced);
checkImport($replaced === 1, 'Archive fixture value not found');
$changed = archiveRead($tenant, archiveWrite($entries));
$preview = archiveImport($tenant, $changed);
$differences = array_values(array_filter(exportDifferences($before, $state()), static fn($difference) => !in_array($difference[2], ['modified', 'modifiedby'], true)));
checkImport($preview['summary']['changedItems'] === 1 && $adapter->fetchOne('SELECT description FROM item WHERE id = ?', [$demo]) === 'Pfad C:\"Daten\" #sku#' && $differences === [['item', $demo, 'description']], 'Changed archive value not taken over literally: '.json_encode([$preview['summary'], $differences]));
// An archive changed between preview and saving is refused: the preview of the original names another fingerprint.
$adapter->update('item', ['description' => 'Typ #sku# bleibt'], ['id = ?' => $demo]);
$before = $state(); $writes = $adapter->writes;
try { archiveImport($tenant, $changed, true, archiveImport($tenant, $book, false)['fingerprint']); throw new RuntimeException('Changed archive saved with the preview of the original'); }
catch(InvalidArgumentException $e) { checkImport($e->getMessage() === 'ITEMS_EXCEL_CHANGED', 'Changed archive refused with '.$e->getMessage()); }
checkImport($adapter->writes === $writes && $state() === $before, 'Refused changed archive wrote');

// The workbook export carries the marker as a document property; a property that is no valid marker leaves the file
// an ordinary workbook whose placeholders are resolved, without an error.
[, $path] = exportFile($tenant, 'full', 'xlsx');
$preview = archiveImport($tenant, (new Items_Service_ExcelImport())->read($path, 'xlsx', [], [Items_Service_WorkbookImport::class, 'known']));
checkImport($preview['literal'] === true && $preview['summary']['changedItems'] === 0 && $adapter->writes === $writes && $state() === $before, 'Own workbook export did not import unchanged: '.json_encode($preview['summary']));
$property = archiveEntries($path)['docProps/custom.xml'];
foreach(['{"format":"dewawi-product-data","version":1' => 'broken property', '{"format":"dewawi-other","version":1}' => 'foreign property', str_repeat(' ', Items_Service_ProductArchive::MANIFEST_BYTES).'{"format":"dewawi-product-data","version":1}' => 'oversized property'] as $value => $case) {
	$copy = $work.'/'.str_replace(' ', '-', $case).'.xlsx';
	copy($path, $copy);
	$zip = new ZipArchive(); $zip->open($copy);
	$zip->addFromString('docProps/custom.xml', preg_replace('~<vt:lpwstr>.*</vt:lpwstr>~s', '<vt:lpwstr>'.htmlspecialchars($value, ENT_XML1).'</vt:lpwstr>', $property, 1, $replaced));
	$zip->close();
	$read = (new Items_Service_ExcelImport())->read($copy, 'xlsx', [], [Items_Service_WorkbookImport::class, 'known']);
	$preview = archiveImport($tenant, $read, false);
	checkImport($replaced === 1 && $read['export'] === false && $preview['literal'] === false && $preview['summary']['changedItems'] >= 1 && $adapter->writes === $writes, $case.' was taken as a marker: '.json_encode($preview['summary']));
}
checkImport((new Items_Service_ExcelImport())->read($templates.'/examples/product-data.xlsx', 'xlsx')['export'] === false, 'Example workbook taken as an export');
// A plain CSV file is no export: its leading apostrophe stays.
$plain = Items_Service_CsvImport::workbook("sku;description\n000123;'=1\n", 'plain.csv', ';', '"', 'item', [Items_Service_WorkbookImport::class, 'known']);
checkImport(reset($plain['sheets'])['rows'][0]['description'] === "'=1" && empty($plain['export']), 'Plain CSV undid the apostrophe');

// Refused archives: the reason and the entry concerned, before any CSV is read and without a write.
[, $path] = exportFile($tenant, 'full', 'csv');
$entries = archiveEntries($path);
checkImport(array_keys($entries) === ['items.csv', 'attributes.csv', 'options.csv', 'relations.csv', 'documents.csv', 'manifest.json'], 'Export archive entries differ: '.json_encode(array_keys($entries)));
file_put_contents($work.'/plain.zip', "PK\x03\x04 no archive");
archiveRefused($tenant, $work.'/plain.zip', ['file'], 'not an archive');
archiveRefused($tenant, archiveWrite(['manifest.json' => $entries['manifest.json']]), ['count'], 'manifest alone');
archiveRefused($tenant, archiveWrite($entries + ['__MACOSX/._items.csv' => 'x']), ['entry (__MACOSX/._items.csv)'], 'archiver addition');
foreach(['Items.csv', 'items.csv ', 'export/items.csv', 'items.CSV', 'items.json'] as $name) {
	archiveRefused($tenant, archiveWrite([$name => $entries['items.csv']] + array_diff_key($entries, ['items.csv' => true])), ['entry ('.$name.')'], 'entry name '.$name);
}
$duplicate = archiveWrite($entries + ['itemz.csv' => $entries['items.csv']], static fn($zip) => $zip->deleteName('options.csv'));
file_put_contents($duplicate, str_replace('itemz.csv', 'items.csv', file_get_contents($duplicate)));
archiveRefused($tenant, $duplicate, ['file', 'entry (items.csv)'], 'duplicate entry');
archiveRefused($tenant, archiveWrite(array_diff_key($entries, ['manifest.json' => true])), ['manifest'], 'missing manifest');
archiveRefused($tenant, archiveWrite(['manifest.json' => '{"format":'] + $entries), ['manifest'], 'broken manifest');
foreach([
	'format' => static fn($manifest) => ['format' => 'dewawi-other'] + $manifest,
	'version' => static fn($manifest) => ['version' => 2] + $manifest,
	'separator' => static fn($manifest) => array_replace_recursive($manifest, ['csv' => ['separator' => ',']]),
	'apostrophe' => static fn($manifest) => array_replace_recursive($manifest, ['csv' => ['apostrophe' => 'literal']]),
	'sheet without file' => static fn($manifest) => array_replace_recursive($manifest, ['sheets' => ['extra' => ['columns' => ['sku']]]]),
	'row count as text' => static fn($manifest) => array_replace_recursive($manifest, ['rows' => ['items' => '6']]),
	'depth' => static fn($manifest) => $manifest + ['note' => [[[[[[[[['deep']]]]]]]]]],
] as $case => $change) archiveRefused($tenant, archiveWrite(archiveManifest($entries, $change)), ['manifest'], 'manifest '.$case);
archiveRefused($tenant, archiveWrite(archiveManifest($entries, static fn($manifest) => array_replace_recursive($manifest, ['rows' => ['items' => $manifest['rows']['items'] + 1]]))), ['rows (items.csv)'], 'longer row count');
$lines = explode("\n", $entries['attributes.csv']);
archiveRefused($tenant, archiveWrite(['attributes.csv' => implode("\n", array_slice($lines, 0, 2)).(str_ends_with($entries['attributes.csv'], "\n") ? "\n" : '')] + $entries), ['rows (attributes.csv)'], 'shortened file');
archiveRefused($tenant, archiveWrite(['items.csv' => preg_replace('/^(\xEF\xBB\xBF)([a-z]+)/', '$1X$2', $entries['items.csv'], 1)] + $entries), ['columns (items.csv)'], 'renamed column');
archiveRefused($tenant, archiveWrite(['items.csv' => substr($entries['items.csv'], 3)] + $entries), ['columns (items.csv)'], 'header without byte order mark');
// Encryption, compression, links and sizes are checked on the central directory record before an entry is read.
foreach([ZipArchive::EM_AES_256 => 'AES', ZipArchive::EM_TRAD_PKWARE => 'PKWARE'] as $method => $case) {
	archiveRefused($tenant, archiveWrite($entries, static fn($zip) => $zip->setEncryptionName('items.csv', $method, 'geheim')), ['encrypted (items.csv)'], $case.' encryption');
}
checkImport(ZipArchive::isCompressionMethodSupported(ZipArchive::CM_BZIP2), 'No BZIP2 fixture possible');
archiveRefused($tenant, archiveWrite($entries, static fn($zip) => $zip->setCompressionName('items.csv', ZipArchive::CM_BZIP2)), ['compression (items.csv)'], 'BZIP2 compression');
archiveRefused($tenant, archiveWrite($entries, static fn($zip) => $zip->setExternalAttributesName('items.csv', ZipArchive::OPSYS_UNIX, 0120777 << 16)), ['link (items.csv)'], 'symbolic link');
archiveRefused($tenant, archiveWrite(['items.csv' => $entries['items.csv'].str_repeat(' ', 2000000)] + $entries), ['size (items.csv)'], 'compression ratio');
// A recorded size smaller than the content, at a ratio of 1, and a stored entry whose sizes differ. libzip opens both
// (CHECKCONS compares only the local and central records): the read of one byte more than recorded refuses the first.
$lying = archiveWrite(['items.csv' => $entries['items.csv'].str_repeat(' ', 100000)] + $entries);
$zip = new ZipArchive(); $zip->open($lying, ZipArchive::RDONLY); $compressed = $zip->statName('items.csv')['comp_size']; $zip->close();
archiveSize($lying, 'items.csv', $compressed);
archiveRefused($tenant, $lying, ['size (items.csv)'], 'lying size');
$stored = archiveWrite($entries, static fn($zip) => $zip->setCompressionName('items.csv', ZipArchive::CM_STORE));
archiveSize($stored, 'items.csv', strlen($entries['items.csv']) - 1);
archiveRefused($tenant, $stored, ['size (items.csv)'], 'stored entry with another size');
// Entries above the CSV limit: a compressed one is refused by its size, a stored one makes the archive too large.
$large = $entries['items.csv'].bin2hex(random_bytes(intdiv(Items_Service_CsvImport::MAX_BYTES - strlen($entries['items.csv']), 2) + 1));
archiveRefused($tenant, archiveWrite(['items.csv' => $large] + $entries), ['size (items.csv)'], 'compressed entry above the limit');
archiveRefused($tenant, archiveWrite(['items.csv' => $large] + $entries, static fn($zip) => $zip->setCompressionName('items.csv', ZipArchive::CM_STORE)), ['file'], 'stored entry above the limit');
// The read-only attribute templates of the export (PD-02 P4): templates.csv is accepted with "readonly" in the manifest,
// never read or imported, and named once in the notices, without an unknown-sheet notice. Without its manifest entry,
// or with the entry and no file, the archive is refused; its size is checked like every entry.
$templateCsv = "\xEF\xBB\xBFgroup;attrkey;title;datatype;allowed\nKälte;refrigerant;Kältemittel;enum;R290\n";
$readOnly = static fn(array $book): array => array_values(array_filter($book['warnings'], static fn($warning) => $warning['message'] === 'ITEMS_EXCEL_READ_ONLY'));
$withTemplates = ['templates.csv' => $templateCsv] + archiveManifest($entries, static fn($manifest) => $manifest + ['readonly' => ['templates']]);
$plainBook = archiveRead($tenant, archiveWrite($entries));
$templateBook = archiveRead($tenant, archiveWrite($withTemplates));
checkImport(array_keys($templateBook['sheets']) === array_keys($plainBook['sheets']) && $templateBook['areas'] === $plainBook['areas'] && $readOnly($templateBook) === [['sheet' => 'Merkmalsvorlagen', 'column' => '', 'message' => 'ITEMS_EXCEL_READ_ONLY', 'count' => 0, 'cells' => []]]
	&& count($templateBook['warnings']) === count($plainBook['warnings']) + 1 && $readOnly($plainBook) === [], 'Read-only templates were read, imported or not named once: '.json_encode([array_keys($templateBook['sheets']), $templateBook['warnings']]));
$before = $state(); $writes = $adapter->writes;
$preview = archiveImport($tenant, $templateBook);
checkImport($preview['summary']['changedItems'] === 0 && $preview['summary']['newItems'] === 0 && $adapter->writes === $writes && $state() === $before, 'An archive with templates did not import unchanged: '.json_encode($preview['summary']));
archiveRefused($tenant, archiveWrite(['templates.csv' => $templateCsv] + $entries), ['manifest'], 'templates without their manifest entry');
archiveRefused($tenant, archiveWrite(archiveManifest($entries, static fn($manifest) => $manifest + ['readonly' => ['templates']])), ['manifest'], 'manifest entry without templates');
archiveRefused($tenant, archiveWrite(['templates.csv' => $templateCsv] + archiveManifest($entries, static fn($manifest) => $manifest + ['readonly' => ['templates', 'items']])), ['manifest'], 'another sheet as read only');
archiveRefused($tenant, archiveWrite(['Templates.csv' => $templateCsv] + archiveManifest($entries, static fn($manifest) => $manifest + ['readonly' => ['templates']])), ['entry (Templates.csv)'], 'templates entry name');
archiveRefused($tenant, archiveWrite(['templates.csv' => $templateCsv.str_repeat(' ', 2000000)] + $withTemplates), ['size (templates.csv)'], 'templates compression ratio');
// A workbook sheet „Merkmalsvorlagen" (or "templates") is not imported either and named in the same notice.
[, $xlsx] = exportFile($tenant, 'full', 'xlsx');
$spreadsheet = (new PhpOffice\PhpSpreadsheet\Reader\Xlsx())->load($xlsx);
foreach(['Merkmalsvorlagen', 'templates'] as $title) {
	$sheet = $spreadsheet->createSheet();
	$sheet->setTitle($title);
	$sheet->fromArray([['group', 'attrkey', 'sku', 'title', 'datatype'], ['Kälte', 'refrigerant', 'DEMO-1001', 'Kältemittel', 'enum']]);
	$copy = $work.'/templates-'.$title.'.xlsx';
	(new PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet))->save($copy);
	$spreadsheet->removeSheetByIndex($spreadsheet->getIndex($sheet));
	$read = (new Items_Service_ExcelImport())->read($copy, 'xlsx', [], [Items_Service_WorkbookImport::class, 'known']);
	checkImport($readOnly($read) === [['sheet' => $title, 'column' => '', 'message' => 'ITEMS_EXCEL_READ_ONLY', 'count' => 0, 'cells' => []]] && !in_array($title, (new Items_Service_ExcelImport())->mapping($read), true)
		&& !array_filter($read['warnings'], static fn($warning) => $warning['sheet'] === $title && $warning['message'] !== 'ITEMS_EXCEL_READ_ONLY'), 'Workbook sheet '.$title.' imported or not named once: '.json_encode([$read['areas'], $read['warnings']]));
}
$spreadsheet->disconnectWorksheets();
checkImport(archiveRead($tenant, archiveWrite($entries))['export'] === true, 'Rewritten unchanged archive refused');

$adapter->delete('itemopt', ['sku = ?' => 'DEMO-OPT-CODE']);
foreach(glob($work.'/*') as $file) unlink($file);
rmdir($work);
echo "PASS: $checks product archive checks (+ $exportChecks export, $roundtripChecks round-trip, $productChecks product and $attributeChecks attribute checks)\n";
