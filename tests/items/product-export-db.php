<?php

// The product data export (PD-01 D) on the tenants of the round-trip suite: exact columns of every profile and format
// (also JSON Lines), an unchanged re-import of the own export, names into another tenant, tenant and category scope,
// choices, internal attributes, the fixed archive entries and the re-import and Excel cell limits. Run with: python3 tests/items/attribute-import-db.py product-export-db.php
require __DIR__.'/product-roundtrip-db.php';
$roundtripChecks = $checks;
$checks = 0;

// Small limits stand in for the import limits, which need hundreds of thousands of cells.
class ProductExportLimited extends Items_Service_ProductExport
{
	public array $limits = [];
	protected function limits(string $format): array { return array_replace(parent::limits($format), $this->limits); }
}
$work = dirname($socket).'/export';
mkdir($work, 0700);
function exportFile(int $tenant, string $profile, string $format, string $category = '', ?Items_Service_ProductExport $export = null, ?array $selection = null, string $manufacturer = ''): array
{
	global $adapter, $work;
	$export ??= new Items_Service_ProductExport($adapter, $tenant);
	$plan = $export->plan($profile, $format, $category, $selection, $manufacturer);
	$path = $work.'/'.$tenant.'-'.$profile.'.'.($format === 'csv' ? 'zip' : $format);
	$stream = fopen($path, 'w+');
	try { $export->write($plan, $stream); } finally { fclose($stream); }
	return [$plan, $path];
}
function exportRefused(string $key, int $tenant, string $profile, string $format, string $category = '', ?Items_Service_ProductExport $export = null, ?array $selection = null, string $manufacturer = ''): void
{
	global $adapter;
	$writes = $adapter->writes;
	try { exportFile($tenant, $profile, $format, $category, $export, $selection, $manufacturer); checkImport(false, 'Export accepted: '.$key); }
	catch(InvalidArgumentException $e) { checkImport($e->getMessage() === $key && $adapter->writes === $writes, 'Export refused with '.$e->getMessage().' instead of '.$key); }
}
// The sheets of a workbook as the Excel import reads them: columns and rows by column name.
function exportWorkbook(string $path): array
{
	$book = (new Items_Service_ExcelImport())->read($path, 'xlsx');
	$result = [];
	foreach($book['sheets'] as $name => $sheet) {
		foreach($sheet['rows'] ?? [] as $row) checkImport(!isset($row['_invalid']), $name.' row '.$row['_line'].' is unreadable: '.json_encode($sheet['errors']));
		$result[array_search($name, Items_Service_ProductWorkbook::TITLES, true) ?: $name] = ['columns' => $sheet['columns'], 'rows' => array_map(static fn($row) => array_filter(array_diff_key($row, ['_line' => true]), static fn($value) => $value !== ''), $sheet['rows'] ?? [])];
	}
	return $result;
}
// The CSV files of an archive, read like the import with the reversible apostrophe undone, and its manifest.
function exportArchive(string $path): array
{
	$zip = new ZipArchive();
	checkImport($zip->open($path, ZipArchive::RDONLY) === true, 'CSV archive does not open');
	$result = [];
	for($i = 0; $i < $zip->numFiles; $i++) $result[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
	$zip->close();
	$sheets = [];
	foreach($result as $name => $content) {
		if($name === 'manifest.json') continue;
		checkImport(str_starts_with($content, "\xEF\xBB\xBF"), $name.' has no byte order mark');
		$stream = fopen('php://temp', 'w+'); fwrite($stream, substr($content, 3)); rewind($stream);
		$columns = fgetcsv($stream, null, ';', '"', '');
		$rows = [];
		while(($record = fgetcsv($stream, null, ';', '"', '')) !== false) $rows[] = array_filter(array_combine($columns, array_map([DEEC_List::class, 'restoreFormula'], $record)), static fn($value) => $value !== '');
		fclose($stream);
		$sheets[basename($name, '.csv')] = ['columns' => $columns, 'rows' => $rows];
	}
	return [$sheets, json_decode($result['manifest.json'] ?? 'null', true), array_keys($result)];
}
// Every entry of a workbook or CSV archive, by name.
function exportArchiveTexts(string $path): array
{
	$zip = new ZipArchive();
	checkImport($zip->open($path, ZipArchive::RDONLY) === true, 'Export file does not open');
	for($texts = [], $i = 0; $i < $zip->numFiles; $i++) $texts[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
	$zip->close();
	return $texts;
}
// The objects of a JSON Lines file: UTF-8 without BOM, one per line, every line ended by a line break.
function exportLines(string $path): array
{
	$content = file_get_contents($path);
	checkImport(!str_starts_with($content, "\xEF\xBB\xBF") && str_ends_with($content, "\n") && mb_check_encoding($content, 'UTF-8'), 'JSON Lines are no UTF-8 lines without byte order mark');
	return array_map(static fn($line) => json_decode($line, true, 512, JSON_THROW_ON_ERROR), explode("\n", substr($content, 0, -1)));
}
function exportBlank(array $row): array
{
	return array_map(static fn($value) => is_array($value) ? exportBlank($value) : $value ?? '', $row);
}
// The items sheet of an opened workbook with its shared strings written as inline text, so that a test changes a cell by
// its text; the import reads both kinds of text cell.
function exportInlineSheet(ZipArchive $zip): string
{
	preg_match_all('~<si><t([^>]*)>(.*?)</t></si>~s', $zip->getFromName('xl/sharedStrings.xml'), $strings);
	return preg_replace_callback('~<c r="([A-Z]+\d+)" t="s" s="(\d)"><v>(\d+)</v></c>~', static fn($cell) => '<c r="'.$cell[1].'" t="inlineStr" s="'.$cell[2].'"><is><t'.$strings[1][$cell[3]].'>'.$strings[2][$cell[3]].'</t></is></c>', $zip->getFromName('xl/worksheets/sheet1.xml'));
}
// A copy of the workbook in which the item $sku has $value in column number $index (from 0) of the items sheet.
function exportChange(string $path, string $sku, int|false $index, string $value): string
{
	global $work;
	if($index === false) throw new RuntimeException('Column not in the profile');
	$changed = $work.'/changed-'.basename($path);
	copy($path, $changed);
	$zip = new ZipArchive(); $zip->open($changed);
	$sheet = exportInlineSheet($zip);
	$sheet = preg_replace_callback('~<row r="(\d+)">(?:(?!</row>).)*<t>'.preg_quote($sku, '~').'</t>(?:(?!</row>).)*</row>~s', static function($row) use($index, $value) {
		$address = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($index + 1).$row[1];
		return preg_replace('~<c r="'.$address.'" [^>]*>.*?</c>~s', '<c r="'.$address.'" t="inlineStr" s="1"><is><t>'.htmlspecialchars($value, ENT_XML1).'</t></is></c>', $row[0], 1);
	}, $sheet, -1, $rows);
	if($rows !== 1 || !str_contains($sheet, '<t>'.htmlspecialchars($value, ENT_XML1).'</t>')) throw new RuntimeException('Workbook cell of '.$sku.' not changed');
	$zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
	$zip->close();
	return $changed;
}
// [table, id, column] of every value that differs between two states of roundtripState(); added or removed rows count by
// their table with column null.
function exportDifferences(array $before, array $after): array
{
	$differences = [];
	foreach($before + $after as $table => $rows) {
		$old = array_column($before[$table] ?? [], null, 'id');
		$new = array_column($after[$table] ?? [], null, 'id');
		foreach($old + $new as $id => $row) {
			if(!isset($old[$id], $new[$id])) { $differences[] = [$table, (int)$id, null]; continue; }
			foreach($old[$id] as $column => $value) if($new[$id][$column] !== $value) $differences[] = [$table, (int)$id, $column];
		}
	}
	return $differences;
}
function exportImport(int $tenant, string $path, bool $save = true, array $modes = []): array
{
	Zend_Registry::set('Client', ['id' => $tenant]);
	try {
		$parser = new Items_Service_ExcelImport();
		$book = $parser->read($path, 'xlsx', [], [Items_Service_WorkbookImport::class, 'known']);
		$mapping = $parser->mapping($book);
		$workbook = new Items_Service_WorkbookImport();
		$preview = $workbook->process($book, $mapping, null, [], false, $modes);
		if($save) $workbook->process($book, $mapping, $preview['fingerprint'], [], false, $modes);
		return $preview['summary'];
	} finally { Zend_Registry::set('Client', ['id' => 7]); }
}

$tenant = $csvTenant;
$adapter->update('category', ['activated' => 1], ['clientid IN (?)' => [$csvTenant, $excelTenant]]);
// The image of the round trip exists on disk, so that the media columns can be imported again.
mkdir(BASE_PATH.'/media/2/1/21/images', 0700, true);
file_put_contents(BASE_PATH.'/media/2/1/21/images/demo.png', $png);
// Values a spreadsheet or CSV reader would change: formulas, also behind a BOM or no-break space, apostrophes, line
// breaks, HTML, spaces and leading zeros.
$tricky = ['=HYPERLINK("http://example.test")', "'quoted", "Zeile 1\r\nZeile 2\nZeile 3", '<p>HTML &amp; "Zitat"</p>', ' Leerzeichen ', '-x', '@Summe', "\tTab", '_x0041_', '_x00e4_', "Nicht\u{FFFE}zeichen", "\u{FEFF}=BOM", "\u{00A0}=NBSP"];
$adapter->insert('item', ['catid' => 0, 'shopid' => 0, 'sku' => '000123', 'title' => '+49 Titel', 'description' => implode(' | ', $tricky), 'info' => $tricky[2], 'notes' => $tricky[0], 'cost' => '1.2345', 'price' => '-0.5000', 'currency' => 'EUR', 'taxid' => (int)$adapter->fetchOne('SELECT id FROM taxrate WHERE clientid = ?', [$tenant]), 'clientid' => $tenant]);
$trickyId = (int)$adapter->lastInsertId();
foreach($tricky as $index => $value) $adapter->insert('itematr', ['parentid' => $trickyId, 'itemid' => $trickyId, 'atrsetid' => 0, 'sku' => '000123', 'title' => 'Merkmal '.$index, 'value' => $value, 'description' => $value, 'ordering' => $index + 1, 'clientid' => $tenant]);
// An internal attribute stays out of the default export, another tenant's and deleted items out of every export.
$adapter->insert('itematr', ['parentid' => $trickyId, 'itemid' => $trickyId, 'atrsetid' => 0, 'sku' => '000123', 'title' => ' AUSLEGUNGSVERFAHREN ', 'value' => 'intern', 'ordering' => count($tricky) + 1, 'clientid' => $tenant]);
$adapter->insert('item', ['catid' => 0, 'shopid' => 0, 'sku' => 'FOREIGN-EXPORT', 'title' => 'Fremd', 'clientid' => $excelTenant + 100]);
// Rows of another tenant that point at an own item never join it.
$adapter->insert('itematr', ['parentid' => $trickyId, 'itemid' => $trickyId, 'atrsetid' => 0, 'sku' => '000123', 'title' => 'Fremdmerkmal', 'value' => 'fremd', 'ordering' => 99, 'clientid' => $excelTenant + 100]);
$adapter->insert('itemopt', ['parentid' => $trickyId, 'itemid' => $trickyId, 'optsetid' => 0, 'sku' => 'FOREIGN-OPT', 'title' => 'Fremdoption', 'ordering' => 99, 'clientid' => $excelTenant + 100]);
$adapter->insert('media', ['parentid' => $trickyId, 'module' => 'items', 'controller' => 'item', 'type' => 'image', 'url' => 'fremd.png', 'title' => 'Fremdbild', 'ordering' => 1, 'clientid' => $excelTenant + 100]);
$adapter->insert('item', ['catid' => 0, 'shopid' => 0, 'sku' => 'DELETED-EXPORT', 'title' => 'Gelöscht', 'clientid' => $tenant, 'deleted' => 1]);
// A variant follows its item as a row of its own; its assignment and variant options are no columns of the import.
$adapter->insert('item', ['catid' => 0, 'shopid' => 0, 'parentid' => $trickyId, 'sku' => '000123-V', 'title' => 'Variante', 'price' => '2.0000', 'taxid' => (int)$adapter->fetchOne('SELECT id FROM taxrate WHERE clientid = ?', [$tenant]), 'clientid' => $tenant]);
$variantId = (int)$adapter->lastInsertId();
$adapter->insert('itemopt', ['parentid' => $trickyId, 'itemid' => $trickyId, 'optsetid' => 0, 'sku' => 'VAR-OPT', 'title' => 'Ausführung', 'ordering' => 1, 'clientid' => $tenant]);
$adapter->insert('itemvariantopt', ['itemid' => $variantId, 'itemoptid' => (int)$adapter->lastInsertId(), 'clientid' => $tenant]);
$adapter->insert('item', ['catid' => 0, 'shopid' => 0, 'parentid' => (int)$adapter->fetchOne("SELECT id FROM item WHERE sku = 'DELETED-EXPORT'"), 'sku' => 'DELETED-PARENT-V', 'title' => 'Variante ohne Artikel', 'clientid' => $tenant]);
$expectedSkus = array_merge($skus, ['000123', '000123-V']);

// Relations: the related item by its SKU, per item in type order and their own order. A relation to a removed item
// or one of another tenant stays out; an expired one is part of the round trip.
$relationItems = $adapter->fetchPairs("SELECT sku, id FROM item WHERE clientid = ? AND sku IN ('DEMO-1000', 'DEMO-1001', '000123', '000123-V', 'DELETED-EXPORT')", [$tenant]);
foreach([['DEMO-1000', '000123', 'compatible', 0, null, null, '', 1], ['DEMO-1000', 'DEMO-1001', 'accessory', 0, null, null, 'Nur intern', 2], ['DEMO-1000', '000123-V', 'accessory', 0, '2020-01-01', '2020-12-31', '', 1],
	['DEMO-1001', 'DEMO-1000', 'successor', 1, '2026-01-01', null, '', 1], ['DEMO-1000', 'DELETED-EXPORT', 'similar', 0, null, null, '', 1]] as [$from, $to, $type, $approved, $validFrom, $validUntil, $note, $ordering]) {
	$adapter->insert('itemrelation', ['clientid' => $tenant, 'itemid' => $relationItems[$from], 'relateditemid' => $relationItems[$to], 'type' => $type, 'approved' => $approved, 'validfrom' => $validFrom, 'validuntil' => $validUntil, 'note' => $note, 'ordering' => $ordering, 'created' => '2026-12-25 10:00:00']);
}
$adapter->insert('itemrelation', ['clientid' => $excelTenant + 100, 'itemid' => $relationItems['DEMO-1000'], 'relateditemid' => $relationItems['DEMO-1001'], 'type' => 'alternative', 'note' => 'fremd', 'created' => '2026-12-25 10:00:00']);
$relationRows = [
	['sku' => 'DEMO-1000', 'type' => 'accessory', 'relatedsku' => '000123-V', 'validfrom' => '2020-01-01', 'validuntil' => '2020-12-31', 'approved' => '0'],
	['sku' => 'DEMO-1000', 'type' => 'accessory', 'relatedsku' => 'DEMO-1001', 'note' => 'Nur intern', 'approved' => '0'],
	['sku' => 'DEMO-1000', 'type' => 'compatible', 'relatedsku' => '000123', 'approved' => '0'],
	['sku' => 'DEMO-1001', 'type' => 'successor', 'relatedsku' => 'DEMO-1000', 'validfrom' => '2026-01-01', 'approved' => '1'],
];

// Every profile and format holds exactly the columns of its profile, in the order of the profile, on the same rows.
$itemColumns = array_keys($adapter->describeTable('item'));
foreach(Items_Service_ProductProfiles::PROFILES as $profile) {
	[$plan, $path] = exportFile($tenant, $profile, 'xlsx');
	$workbook = exportWorkbook($path);
	[$archive, $manifest, $entries] = exportArchive(exportFile($tenant, $profile, 'csv')[1]);
	// User 11 may not view contacts here, so the suppliers and terms sheets stay out (their own block below).
	$sheets = array_values(array_diff(Items_Service_ProductProfiles::sheets($profile), ['suppliers', 'terms']));
	// The AI export adds its read-only hints after the data sheets (PIM-132 K6 L2); the import never reads them.
	$readOnly = $profile === 'ai' ? ['hints'] : [];
	checkImport(array_values(array_diff(array_keys($workbook), $readOnly)) === $sheets && array_keys($archive) === [...$sheets, ...$readOnly] && $entries === array_merge(array_map(static fn($sheet) => $sheet.'.csv', [...$sheets, ...$readOnly]), ['manifest.json'])
		&& ($manifest['readonly'] ?? []) === $readOnly, $profile.' sheets or archive entries wrong: '.json_encode($entries));
	foreach($sheets as $sheet) {
		$expected = Items_Service_ProductProfiles::profile($profile, $sheet, Items_Service_ProductProfiles::columns($sheet, $itemColumns));
		if($sheet === 'items') $expected = array_merge(...array_map(static fn($column) => $column === 'image{n}url' ? ['image1url', 'image1title', 'image1ordering'] : (str_contains($column, '{n}') ? [] : [$column]), $expected));
		// User 11 may not view contacts here, so the production partner stays out (its own block below).
		if($sheet === 'items') $expected = array_values(array_diff($expected, ['producer']));
		// Nor technical data sets, so the source data set of attribute values stays out (the P3 block below).
		if($sheet === 'attributes') $expected = array_values(array_diff($expected, ['sourcedataset']));
		checkImport($workbook[$sheet]['columns'] === $expected && $archive[$sheet]['columns'] === $expected && $plan['sheets'][$sheet] === $expected, $profile.'/'.$sheet.' columns differ: '.json_encode([$workbook[$sheet]['columns'], $expected]));
		checkImport($workbook[$sheet]['rows'] === $archive[$sheet]['rows'], $profile.'/'.$sheet.' workbook and CSV rows differ: '.json_encode([$workbook[$sheet]['rows'][0] ?? null, $archive[$sheet]['rows'][0] ?? null]));
	}
	checkImport(array_column($workbook['items']['rows'], 'sku') === $expectedSkus, $profile.' exports other items: '.json_encode(array_column($workbook['items']['rows'], 'sku')));
	checkImport($manifest['format'] === 'dewawi-product-data' && $manifest['version'] === 1 && $manifest['profile'] === $profile && $manifest['csv']['apostrophe'] === 'reversible' && $manifest['lists'] === ($profile === 'full' ? 'complete' : 'partial') && $manifest['rows']['items'] === 6, $profile.' manifest wrong: '.json_encode($manifest));
	// JSON Lines: the keys of the profile, the entries of the other sheets under their item, the values of the workbook.
	$lines = exportLines(exportFile($tenant, $profile, 'jsonl')[1]);
	$lists = array_slice($sheets, 1);
	$filled = static fn(array $row) => array_filter($row, static fn($value) => $value !== null && $value !== '');
	checkImport(array_column($lines, 'sku') === $expectedSkus && !array_filter($lines, static fn($line) => array_keys($line) !== array_merge($plan['sheets']['items'], $lists)), $profile.' JSON Lines keys or items differ: '.json_encode(array_keys($lines[0])));
	checkImport(array_map(static fn($line) => $filled(array_diff_key($line, array_flip($lists))), $lines) === $workbook['items']['rows'], $profile.' JSON Lines items differ from the workbook');
	foreach($lists as $sheet) {
		$nested = array_merge(...array_column($lines, $sheet));
		checkImport(array_map($filled, $nested) === $workbook[$sheet]['rows'] && !array_filter($nested, static fn($entry) => array_keys($entry) !== $plan['sheets'][$sheet]), $profile.'/'.$sheet.' JSON Lines entries differ from the workbook');
	}
	checkImport(!preg_match('/fremd|foreign/i', json_encode([$workbook, $archive, $lines], JSON_UNESCAPED_UNICODE)), $profile.' contains rows of another tenant');
	// The full and general exports carry every relation, the general one without the confirmation; the AI export leaves out
	// the internal note, the confirmation and the relations that need one and have none.
	$relationExpected = match($profile) {
		'full' => $relationRows,
		'general' => array_map(static fn($row) => array_diff_key($row, ['approved' => true]), $relationRows),
		'ai' => array_values(array_map(static fn($row) => array_diff_key($row, ['note' => true, 'approved' => true]), array_filter($relationRows, static fn($row) => $row['type'] !== 'compatible'))),
		default => null,
	};
	checkImport(in_array('relations', $sheets, true) === ($relationExpected !== null) && ($relationExpected === null || $workbook['relations']['rows'] === $relationExpected), $profile.' relations wrong: '.json_encode($workbook['relations']['rows'] ?? null));
	$internal = array_filter($workbook['attributes']['rows'] ?? [], static fn($row) => trim($row['title']) === 'AUSLEGUNGSVERFAHREN');
	if(in_array('attributes', $sheets, true)) checkImport(count($internal) === ($profile === 'full' ? 1 : 0), $profile.' handles the internal attribute wrongly');
}
// The AI export holds exactly these columns, written out here so that a column added to the profile shows: no purchase
// data, notes, price rules or internal working fields, names instead of IDs (the items of this test have one image and
// no downloads).
$aiColumns = [
	'items' => ['id', 'sku', 'gtin', 'title', 'subtitle', 'shoptitle', 'ebaytitle', 'amazontitle', 'shopenabled', 'albiseligible', 'ebayenabled', 'amazonenabled', 'type', 'video', 'description', 'shopdescription', 'shopdescriptionshort', 'shopdescriptionmini', 'ebaydescription', 'amazondescription', 'minquantity', 'orderquantity', 'deliverytime', 'deliverytimeoos', 'price', 'specialprice', 'currency', 'manufacturersku', 'manufacturergtin', 'ctn', 'origincountry', 'originregion', 'length', 'width', 'height', 'weight', 'packlength', 'packwidth', 'packheight', 'packweight', 'lifecycle', 'discontinuedate', 'specialpricefrom', 'specialpriceuntil', 'manufacturer', 'tax', 'uom', 'brand', 'series', 'category', 'shopcategory', 'variantof', 'slug', 'image1url', 'image1title', 'image1ordering'],
	'attributes' => ['sku', 'set', 'title', 'value', 'image', 'description', 'price', 'taxrate', 'quantity', 'total', 'currency', 'uom', 'manufacturer', 'manufacturersku', 'attrkey', 'instancekey', 'datatype', 'unitcode', 'condition', 'conditiontext'],
	'options' => ['parentsku', 'sku', 'set', 'title', 'image', 'description', 'price', 'taxrate', 'quantity', 'total', 'currency', 'uom', 'manufacturer', 'manufacturersku', 'deliverymode', 'configgroup', 'recommended', 'technicalref', 'includes', 'excludes', 'requires'],
	'relations' => ['sku', 'type', 'relatedsku', 'validfrom', 'validuntil'],
];
$aiBook = exportWorkbook(exportFile($tenant, 'ai', 'xlsx')[1]);
[$aiArchive] = exportArchive(exportFile($tenant, 'ai', 'csv')[1]);
checkImport(array_map(static fn($sheet) => $sheet['columns'], array_diff_key($aiBook, ['hints' => true])) === $aiColumns && array_map(static fn($sheet) => $sheet['columns'], array_diff_key($aiArchive, ['hints' => true])) === $aiColumns
	&& $aiArchive['hints']['columns'] === Items_Service_ProductProfiles::HINT_COLUMNS, 'AI export columns differ from the reviewed list: '.json_encode(array_map(static fn($sheet) => $sheet['columns'], $aiBook)));

// Only inline text cells; formula-like texts carry the quote prefix, the document property marks the export.
[, $path] = exportFile($tenant, 'full', 'xlsx');
$book = (new PhpOffice\PhpSpreadsheet\Reader\Xlsx())->load($path);
$types = [];
foreach($book->getAllSheets() as $sheet) foreach($sheet->getCellCollection()->getCoordinates() as $address) $types[$sheet->getCell($address)->getDataType()] = true;
checkImport($book->getSheetNames() === array_values(array_intersect_key(Items_Service_ProductWorkbook::TITLES, array_flip(array_diff(Items_Service_ProductProfiles::sheets('full'), ['suppliers', 'terms'])))), 'Worksheet names differ from the template: '.json_encode($book->getSheetNames()));
$items = $book->getSheetByName('Artikel');
$header = $items->rangeToArray('A1:'.$items->getHighestColumn().'1')[0];
$prefixed = [];
$line = array_search('000123', array_column($items->rangeToArray('A1:'.$items->getHighestColumn().$items->getHighestRow()), array_search('sku', $header, true)), true) + 1;
foreach(['title', 'notes', 'sku'] as $column) $prefixed[$column] = $items->getStyle(Items_Service_ProductWorkbook::column(array_search($column, $header, true) + 1).$line)->getQuotePrefix();
$property = json_decode((string)$book->getProperties()->getCustomPropertyValue('dewawi-product-data'), true);
checkImport(isset($types['s']) && !array_diff(array_keys($types), ['s', 'inlineStr']) && $property['profile'] === 'full' && $property['csv'] === null, 'Workbook cells are not all text or the document property is missing: '.json_encode([array_keys($types), $property]));
checkImport($prefixed === ['title' => true, 'notes' => true, 'sku' => false], 'Quote prefix missing or set on plain text: '.json_encode($prefixed));
$book->disconnectWorksheets();
// The workbook holds exactly its fixed entries: no macros, external relations or hyperlinks.
$zip = new ZipArchive(); $zip->open($path, ZipArchive::RDONLY);
$parts = [];
for($i = 0; $i < $zip->numFiles; $i++) $parts[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
$zip->close();
checkImport(array_keys($parts) === ['xl/worksheets/sheet1.xml', 'xl/worksheets/sheet2.xml', 'xl/worksheets/sheet3.xml', 'xl/worksheets/sheet4.xml', 'xl/worksheets/sheet5.xml', '[Content_Types].xml', '_rels/.rels', 'docProps/custom.xml', 'xl/workbook.xml', 'xl/_rels/workbook.xml.rels', 'xl/sharedStrings.xml', 'xl/styles.xml'], 'Workbook entries differ: '.json_encode(array_keys($parts)));
// Text cells refer to shared strings, repeated texts to one entry; an inline text cell would be a rich text object when read.
// Only texts with a CR stay inline: the reader keeps their line breaks exactly only there.
$sheets = $parts['xl/worksheets/sheet1.xml'].$parts['xl/worksheets/sheet2.xml'].$parts['xl/worksheets/sheet3.xml'].$parts['xl/worksheets/sheet4.xml'].$parts['xl/worksheets/sheet5.xml'];
$cells = substr_count($sheets, ' t="s" ');
preg_match_all('~ t="inlineStr" s="\d"><is><t[^>]*>(.*?)</t>~s', $sheets, $inline);
checkImport(preg_match('~ count="(\d+)" uniqueCount="(\d+)"~', $parts['xl/sharedStrings.xml'], $counts) && (int)$counts[1] === $cells && (int)$counts[2] === substr_count($parts['xl/sharedStrings.xml'], '<si>') && (int)$counts[2] < $cells && $inline[1] && count(preg_grep('/&#13;/', $inline[1])) === count($inline[1]) && !str_contains($parts['xl/sharedStrings.xml'], '&#13;'), 'Workbook text cells not shared: '.json_encode([$cells, $counts, $inline[1]]));
checkImport(!preg_grep('/TargetMode|<hyperlinks?[ >]|macroEnabled|vbaProject|<f[ >]/i', $parts) && str_contains($parts['[Content_Types].xml'], 'spreadsheetml.sheet.main+xml'), 'Workbook contains links, formulas or macros');
$read = exportWorkbook($path);
$row = $read['items']['rows'][4];
checkImport($row['sku'] === '000123' && $row['title'] === '+49 Titel' && $row['description'] === implode(' | ', $tricky) && $row['info'] === $tricky[2] && $row['notes'] === $tricky[0] && $row['cost'] === '1.2345' && $row['price'] === '-0.5000', 'Workbook changed values: '.json_encode($row));
checkImport(array_column(array_slice(array_values(array_filter($read['attributes']['rows'], static fn($attribute) => $attribute['sku'] === '000123')), 0, count($tricky)), 'value') === $tricky, 'Workbook changed attribute values');
[$archive] = exportArchive(exportFile($tenant, 'full', 'csv')[1]);
checkImport($archive['items']['rows'][4] === $row && $archive['attributes']['rows'] === $read['attributes']['rows'], 'CSV values differ from the workbook after undoing the apostrophe');
// JSON Lines carry the stored values without protection: formulas, apostrophes and line breaks as they are, null for NULL.
$object = exportLines(exportFile($tenant, 'full', 'jsonl')[1])[4];
checkImport($object['sku'] === '000123' && $object['title'] === '+49 Titel' && $object['notes'] === $tricky[0] && $object['info'] === $tricky[2] && $object['description'] === implode(' | ', $tricky) && $object['gtin'] === null && $object['cost'] === '1.2345' && $object['price'] === '-0.5000'
	&& array_column(array_slice($object['attributes'], 0, count($tricky)), 'value') === $tricky, 'JSON Lines changed values: '.json_encode($object, JSON_UNESCAPED_UNICODE));

// The own full export imports unchanged: nothing written, also not the media, groups, option rules, variants and relations.
$state = roundtripState($tenant) + ['itemvariantopt' => $adapter->fetchAll('SELECT * FROM itemvariantopt ORDER BY id')]; $writes = $adapter->writes;
$summary = exportImport($tenant, $path);
checkImport($summary['changedItems'] === 0 && $summary['newItems'] === 0 && $summary['unchangedItems'] === 6 && $summary['unchangedRelations'] === 4 && $summary['createdRelations'] + $summary['changedRelations'] + $summary['withdrawnApprovals'] === 0 && $adapter->writes === $writes && roundtripState($tenant) + ['itemvariantopt' => $adapter->fetchAll('SELECT * FROM itemvariantopt ORDER BY id')] === $state, 'Own full export did not import unchanged: '.json_encode($summary).' writes '.($adapter->writes - $writes));
// A changed variant price changes only that price; the variant keeps its item and its variant options.
$changed = $work.'/changed.xlsx';
$zip = new ZipArchive(); copy($path, $changed); $zip->open($changed);
$sheet = exportInlineSheet($zip);
$zip->addFromString('xl/worksheets/sheet1.xml', preg_replace('~(<row r="7">.*?<t>)2\.0000(</t>)~', '${1}3.5000$2', $sheet, 1, $replaced)); $zip->close();
$summary = exportImport($tenant, $changed);
checkImport($replaced === 1 && $summary['changedItems'] === 1 && $adapter->fetchRow('SELECT parentid, price FROM item WHERE id = ?', [$variantId]) === ['parentid' => (string)$trickyId, 'price' => '3.5000'] && (int)$adapter->fetchOne('SELECT COUNT(*) FROM itemvariantopt WHERE itemid = ? AND deleted = 0', [$variantId]) === 1, 'Variant re-import changed its assignment: '.json_encode($summary));
$adapter->update('item', ['price' => '2.0000'], ['id = ?' => $variantId]);
// Partial profiles (D5): the own file of each profile imports without a write, and one value changed in it changes exactly
// that field of that item. Lists of attributes, options and media stay as they are (they are added to, never replaced).
foreach([['prices', 'DEMO-1000', 'price', '13000.0000'], ['text', 'DEMO-1000', 'description', 'Neue Beschreibung'], ['status', 'DEMO-1001', 'discontinuedate', '2026-09-30'],
	['technical', 'DEMO-1000', 'weight', '425'], ['general', 'DEMO-1000', 'subtitle', 'Wassergekühlt'], ['ai', 'DEMO-1000', 'manufacturersku', 'MH-CW-11']] as [$profile, $sku, $field, $value]) {
	[$plan, $path] = exportFile($tenant, $profile, 'xlsx');
	$state = roundtripState($tenant); $writes = $adapter->writes;
	$summary = exportImport($tenant, $path);
	checkImport($summary['changedItems'] === 0 && $summary['newItems'] === 0 && $adapter->writes === $writes && roundtripState($tenant) === $state, $profile.' export did not import unchanged: '.json_encode($summary).' writes '.($adapter->writes - $writes));
	$changed = exportChange($path, $sku, array_search($field, $plan['sheets']['items'], true), $value);
	$summary = exportImport($tenant, $changed);
	$item = (int)$adapter->fetchOne('SELECT id FROM item WHERE clientid = ? AND sku = ?', [$tenant, $sku]);
	$stored = $adapter->fetchOne('SELECT '.$field.' FROM item WHERE id = ?', [$item]);
	$differences = exportDifferences($state, roundtripState($tenant));
	$expected = [['item', $item, $field]];
	checkImport($summary['changedItems'] === 1 && $summary['newItems'] === 0 && (is_numeric($value) ? (float)$stored === (float)$value : $stored === $value)
		&& array_values(array_filter($differences, static fn($difference) => !in_array($difference[2], ['modified', 'modifiedby'], true))) === $expected, $profile.' changed more than '.$field.': '.json_encode([$summary, $differences]));
	$adapter->update('item', [$field => $state['item'][array_search($item, array_map('intval', array_column($state['item'], 'id')), true)][$field]], ['id = ?' => $item]);
}
// Download facts (PIM-132 K6 L9): a download carries its type, language, revision and validity after its order, in the full
// and the AI export, an image none. The own file imports without a write, and a changed fact changes only that fact.
mkdir(BASE_PATH.'/media/2/1/21/downloads', 0700, true);
foreach(['datenblatt.pdf', 'anleitung.pdf'] as $file) file_put_contents(BASE_PATH.'/media/2/1/21/downloads/'.$file, '%PDF-1.4');
$adapter->insert('language', ['code' => 'de_DE', 'name' => 'Deutsch', 'clientid' => $tenant]);
$downloadLanguage = (int)$adapter->lastInsertId();
$downloadItem = (int)$adapter->fetchOne("SELECT id FROM item WHERE clientid = ? AND sku = 'DEMO-1000' AND deleted = 0", [$tenant]);
$downloads = [];
foreach([['datenblatt.pdf', 'Datenblatt', ['doctype' => 'datasheet', 'language' => 'de_DE', 'revision' => 'Rev. 3', 'validfrom' => '2026-01-01', 'validuntil' => '2027-12-31']], ['anleitung.pdf', 'Anleitung', []]] as $index => [$file, $title, $facts]) {
	$adapter->insert('media', ['parentid' => $downloadItem, 'module' => 'items', 'controller' => 'item', 'type' => 'download', 'url' => $file, 'title' => $title, 'ordering' => $index + 1, 'clientid' => $tenant] + $facts);
	$downloads[] = (int)$adapter->lastInsertId();
}
$factColumns = static fn(int $n): array => array_map(static fn($part) => 'media'.$n.$part, ['url', 'title', 'ordering', ...Application_Service_Documents::DOWNLOAD_FACTS]);
$downloadColumns = [...$factColumns(1), ...$factColumns(2)];
$fieldHints = require dirname(__DIR__, 2).'/application/modules/items/data/field-hints.php';
foreach(['full', 'ai'] as $profile) {
	[$plan, $path] = exportFile($tenant, $profile, 'xlsx');
	$columns = $plan['sheets']['items'];
	$first = array_search('media1url', $columns, true);
	$line = array_column(exportLines(exportFile($tenant, $profile, 'jsonl')[1]), null, 'sku')['DEMO-1000'];
	$hints = array_column(exportArchive(exportFile($tenant, $profile, 'csv')[1])[0]['hints']['rows'] ?? [], 'label', 'column');
	checkImport(array_slice($columns, $first, count($downloadColumns)) === $downloadColumns && !preg_grep('/^image\d+(?:'.implode('|', Application_Service_Documents::DOWNLOAD_FACTS).')$/D', $columns)
		&& array_intersect_key($line, array_flip($downloadColumns)) === array_combine($downloadColumns, ['datenblatt.pdf', 'Datenblatt', '1', 'datasheet', 'de_DE', 'Rev. 3', '2026-01-01', '2027-12-31', 'anleitung.pdf', 'Anleitung', '2', null, null, null, null, null])
		&& ($profile !== 'ai' || $hints['media2validuntil'] === $fieldHints['items']['media{n}validuntil']['label']['de']), $profile.' download facts wrong: '.json_encode([array_slice($columns, $first), array_intersect_key($line, array_flip($downloadColumns)), $hints['media2validuntil'] ?? null], JSON_UNESCAPED_UNICODE));
	$state = roundtripState($tenant); $writes = $adapter->writes;
	$summary = exportImport($tenant, $path);
	checkImport($summary['changedItems'] === 0 && $adapter->writes === $writes && roundtripState($tenant) === $state, $profile.' export with download facts did not import unchanged: '.json_encode($summary).' writes '.($adapter->writes - $writes));
	$summary = exportImport($tenant, exportChange($path, 'DEMO-1000', array_search('media1revision', $columns, true), 'Rev. 4'));
	$differences = array_values(array_filter(exportDifferences($state, roundtripState($tenant)), static fn($difference) => !in_array($difference[2], ['modified', 'modifiedby'], true)));
	checkImport($summary['changedItems'] === 1 && $differences === [['media', $downloads[0], 'revision']] && $adapter->fetchOne('SELECT revision FROM media WHERE id = ?', [$downloads[0]]) === 'Rev. 4', $profile.' changed more than the revision: '.json_encode([$summary, $differences]));
	$adapter->update('media', ['revision' => 'Rev. 3'], ['id = ?' => $downloads[0]]);
}
$adapter->delete('media', ['id IN (?)' => $downloads]);
$adapter->delete('language', ['id = ?' => $downloadLanguage]);
// The full and prices exports carry the current manufacturer list price (only of an active list, none without one);
// the import reads none of these columns and writes nothing.
$listItems = $adapter->fetchPairs("SELECT sku, id FROM item WHERE clientid = ? AND sku IN ('DEMO-1000', 'DEMO-1001')", [$tenant]);
foreach([[1, 'active', 'DEMO-1000', '99.5000', '2027-01-01'], [2, 'withdrawn', 'DEMO-1001', '5.0000', '2027-02-01'], [3, 'active', 'DEMO-1000', '7.0000', '2026-01-01']] as [$list, $listState, $sku, $amount, $date]) {
	$adapter->insert('pricelist', ['id' => $list, 'clientid' => $tenant, 'title' => 'Liste '.$list, 'pricedate' => $date, 'currency' => 'EUR', 'priceunit' => 10, 'sha256' => str_repeat((string)$list, 64), 'state' => $listState, 'created' => '2027-01-01 08:00:00']);
	$adapter->insert('itemprice', ['clientid' => $tenant, 'itemid' => $listItems[$sku], 'type' => 'listprice', 'amount' => $amount, 'currency' => 'EUR', 'priceunit' => 10, 'validfrom' => $date, 'pricelistid' => $list, 'created' => '2027-01-01 08:00:00']);
}
$listColumns = ['listprice', 'listpricecurrency', 'listpriceunit', 'listpricedate'];
foreach(['full', 'prices'] as $profile) {
	$listed = array_column(array_map(static fn($line) => array_intersect_key($line, array_flip(['sku', ...$listColumns])), exportLines(exportFile($tenant, $profile, 'jsonl')[1])), null, 'sku');
	checkImport($listed['DEMO-1000'] === ['sku' => 'DEMO-1000', 'listprice' => '99.5000', 'listpricecurrency' => 'EUR', 'listpriceunit' => '10', 'listpricedate' => '2027-01-01'] && $listed['DEMO-1001'] === ['sku' => 'DEMO-1001', 'listprice' => null, 'listpricecurrency' => null, 'listpriceunit' => null, 'listpricedate' => null], $profile.' list prices wrong: '.json_encode($listed));
}
foreach(['ai', 'general', 'technical', 'text', 'status'] as $profile) checkImport(!array_intersect($listColumns, exportFile($tenant, $profile, 'csv')[0]['sheets']['items']), $profile.' export holds list prices');
[, $path] = exportFile($tenant, 'full', 'xlsx');
// The list price columns are known export columns: re-importing them warns of no unknown column.
$book = (new Items_Service_ExcelImport())->read($path, 'xlsx', [], [Items_Service_WorkbookImport::class, 'known']);
checkImport(!array_filter($book['warnings'], static fn(array $warning): bool => in_array($warning['column'] ?? '', $listColumns, true)), 'List price columns warned on re-import: '.json_encode($book['warnings']));
$prices = $adapter->fetchAll('SELECT * FROM itemprice ORDER BY id');
$state = roundtripState($tenant); $writes = $adapter->writes;
$changed = exportChange($path, 'DEMO-1000', array_search('listprice', exportFile($tenant, 'full', 'csv')[0]['sheets']['items'], true), '1.0000');
$summary = exportImport($tenant, $changed);
checkImport($summary['changedItems'] === 0 && $adapter->writes === $writes && roundtripState($tenant) === $state && $adapter->fetchAll('SELECT * FROM itemprice ORDER BY id') === $prices, 'Import of list price columns wrote: '.json_encode($summary));
$adapter->delete('itemprice', ['clientid = ?' => $tenant]);
$adapter->delete('pricelist', ['clientid = ?' => $tenant]);
// The text profile carries the meta title and description of the item page; its own file imports without a write, and a
// changed meta title changes only that field.
$metaItem = (int)$adapter->fetchOne("SELECT id FROM item WHERE clientid = ? AND sku = 'DEMO-1001'", [$tenant]);
$metaBefore = $adapter->fetchRow('SELECT metatitle, metadescription FROM item WHERE id = ?', [$metaItem]);
$adapter->update('item', ['metatitle' => 'Kaltwassersatz DEMO', 'metadescription' => 'Kaltwassersatz DEMO-1001 mit R290'], ['id = ?' => $metaItem]);
[$plan, $path] = exportFile($tenant, 'text', 'xlsx');
$metaRow = array_column(exportWorkbook($path)['items']['rows'], null, 'sku')['DEMO-1001'];
$state = roundtripState($tenant); $writes = $adapter->writes;
$summary = exportImport($tenant, $path);
checkImport(array_slice($plan['sheets']['items'], -2) === ['metatitle', 'metadescription'] && $metaRow['metatitle'] === 'Kaltwassersatz DEMO' && $metaRow['metadescription'] === 'Kaltwassersatz DEMO-1001 mit R290'
	&& $summary['changedItems'] === 0 && $adapter->writes === $writes && roundtripState($tenant) === $state, 'Text export of the meta fields wrong: '.json_encode([$plan['sheets']['items'], $metaRow, $summary]));
$summary = exportImport($tenant, exportChange($path, 'DEMO-1001', array_search('metatitle', $plan['sheets']['items'], true), 'Kaltwassersatz DEMO kaufen'));
$differences = array_values(array_filter(exportDifferences($state, roundtripState($tenant)), static fn($difference) => !in_array($difference[2], ['modified', 'modifiedby'], true)));
checkImport($summary['changedItems'] === 1 && $differences === [['item', $metaItem, 'metatitle']] && $adapter->fetchOne('SELECT metatitle FROM item WHERE id = ?', [$metaItem]) === 'Kaltwassersatz DEMO kaufen', 'Text import of a changed meta title: '.json_encode([$summary, $differences]));
$adapter->update('item', $metaBefore, ['id = ?' => $metaItem]);

// Translated website texts follow their field as a column per website language, with the texts for every website of the
// language: the full and text profiles all five texts, the AI profile the shop texts without the meta texts, other profiles
// none. The master language, a language whose website is removed, another tenant's website and a text for one website only
// stay out; an unchanged file writes nothing.
$textMaster = (new Items_Service_ItemText($tenant, $adapter))->master();
if($textMaster === null) { $adapter->insert('language', ['code' => 'de_DE', 'name' => 'Deutsch', 'ordering' => 1, 'clientid' => $tenant]); $textLanguage = (int)$adapter->lastInsertId(); $textMaster = 'de_DE'; }
$textShops = [];
foreach([[$tenant, 'en_US', 0], [$tenant, 'en_US', 0], [$tenant, $textMaster, 0], [$tenant, 'fr_FR', 1], [$excelTenant + 100, 'es_ES', 0]] as [$client, $code, $deleted]) {
	$adapter->insert('shop', ['title' => 'Website '.$code, 'url' => '', 'language' => $code, 'clientid' => $client, 'deleted' => $deleted]);
	$textShops[] = (int)$adapter->lastInsertId();
}
$textLanguages = array_keys((new Items_Service_ItemText($tenant, $adapter))->languages());
checkImport(in_array('en_US', $textLanguages, true) && !array_intersect([$textMaster, 'fr_FR', 'es_ES'], $textLanguages), 'Website languages of the export: '.json_encode($textLanguages));
$textItem = (int)$adapter->fetchOne("SELECT id FROM item WHERE clientid = ? AND sku = 'DEMO-1001'", [$tenant]);
foreach([['en_US', 0, ['shoptitle' => 'Chiller DEMO', 'shopdescription' => '<p>Chiller &amp; pump</p>', 'metatitle' => '=Chiller meta']], ['en_US', $textShops[1], ['shoptitle' => 'Only one website']], ['fr_FR', 0, ['shoptitle' => 'Refroidisseur']]] as [$code, $shop, $texts]) {
	$adapter->insert('itemtext', ['clientid' => $tenant, 'itemid' => $textItem, 'language' => $code, 'shopid' => $shop, 'created' => '2027-01-01 08:00:00'] + $texts);
}
$storedTexts = $adapter->fetchAll('SELECT * FROM itemtext ORDER BY id');
$translationColumns = static fn(array $columns): array => array_values(array_filter($columns, static fn($column) => str_contains($column, ':')));
$expectedTranslations = ['full' => Items_Service_ItemText::FIELDS, 'text' => Items_Service_ItemText::FIELDS, 'ai' => ['shoptitle', 'shopdescriptionshort', 'shopdescription']];
foreach(Items_Service_ProductProfiles::PROFILES as $profile) {
	[$plan, $path] = exportFile($tenant, $profile, 'xlsx');
	$columns = $plan['sheets']['items'];
	$fields = array_values(array_intersect($columns, $expectedTranslations[$profile] ?? []));
	$expected = array_merge([], ...array_map(static fn($field) => array_map(static fn($code) => $field.':'.$code, $textLanguages), $fields));
	$placed = array_filter($fields, static fn($field) => array_slice($columns, array_search($field, $columns, true) + 1, count($textLanguages)) === array_map(static fn($code) => $field.':'.$code, $textLanguages));
	checkImport(count($fields) === count($expectedTranslations[$profile] ?? []) && $translationColumns($columns) === $expected && count($placed) === count($fields) && $translationColumns(array_merge(...array_values(array_diff_key($plan['sheets'], ['items' => true])))) === [], $profile.' translation columns wrong: '.json_encode($columns));
	if(!$expected) continue;
	$book = exportWorkbook($path)['items'];
	checkImport($book['columns'] === $columns, $profile.' workbook columns differ from the plan');
	$rows = array_column($book['rows'], null, 'sku');
	$translated = array_intersect_key($rows['DEMO-1001'], array_flip($expected));
	$want = array_intersect_key(['shoptitle:en_US' => 'Chiller DEMO', 'shopdescription:en_US' => '<p>Chiller &amp; pump</p>', 'metatitle:en_US' => '=Chiller meta'], array_flip($expected));
	checkImport($translated === $want && !array_intersect_key($rows['DEMO-1000'], array_flip($expected)), $profile.' translated texts wrong: '.json_encode([$translated, $rows['DEMO-1000']]));
	[$sheets] = exportArchive(exportFile($tenant, $profile, 'csv')[1]);
	checkImport($sheets['items']['columns'] === $columns && array_intersect_key(array_column($sheets['items']['rows'], null, 'sku')['DEMO-1001'], array_flip($expected)) === $want, $profile.' CSV translations differ from the workbook');
	$line = array_column(exportLines(exportFile($tenant, $profile, 'jsonl')[1]), null, 'sku')['DEMO-1001'];
	checkImport(array_intersect_key($line, array_flip($expected)) === array_replace(array_fill_keys($expected, null), $want), $profile.' JSON Lines translations wrong: '.json_encode($line));
	$state = roundtripState($tenant); $writes = $adapter->writes;
	$summary = exportImport($tenant, $path);
	checkImport($summary['changedItems'] === 0 && $adapter->writes === $writes && roundtripState($tenant) === $state && $adapter->fetchAll('SELECT * FROM itemtext ORDER BY id') === $storedTexts, $profile.' re-import with translations wrote: '.json_encode($summary));
}
// The import reads the columns of the tenant's languages back through Items_Service_ItemText: a changed cell sets its text,
// an empty cell keeps the stored one unless its column is chosen to be cleared, a new text creates the language's row, a
// column of another language is unknown and read by nobody, a text for one website only is never touched, a too long
// text refuses the file, and an unchanged repeat writes nothing.
// A translation file: an items sheet with the SKU and translation columns only, as rows [sku => [column => value]].
$textBook = static function(array $rows) use ($work): string {
	$book = new PhpOffice\PhpSpreadsheet\Spreadsheet();
	$sheet = $book->getActiveSheet();
	$sheet->setTitle(Items_Service_ProductWorkbook::TITLES['items']);
	$columns = array_values(array_unique(array_merge(['sku'], ...array_map('array_keys', array_values($rows)))));
	foreach($columns as $c => $column) $sheet->setCellValueExplicit(PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c + 1).'1', $column, 's');
	$line = 1;
	foreach($rows as $sku => $values) {
		$line++;
		foreach($columns as $c => $column) {
			$value = $column === 'sku' ? $sku : ($values[$column] ?? null);
			if($value !== null) $sheet->setCellValueExplicit(PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c + 1).$line, $value, 's');
		}
	}
	$target = $work.'/translations-'.count(glob($work.'/translations-*')).'.xlsx';
	(new PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($target);
	$book->disconnectWorksheets();
	return $target;
};
$textRows = static fn(): array => $adapter->fetchAll('SELECT itemid, language, shopid, shoptitle, shopdescriptionshort, shopdescription, metatitle, metadescription FROM itemtext WHERE clientid = ? ORDER BY itemid, language, shopid', [$tenant]);
$textOther = (int)$adapter->fetchOne("SELECT id FROM item WHERE clientid = ? AND sku = 'DEMO-1000'", [$tenant]);
$changedPath = $textBook(['DEMO-1001' => ['shoptitle:en_US' => 'Chiller NEW', 'shopdescription:en_US' => '<p>Chiller &amp; pump</p>', 'metatitle:en_US' => null, 'shoptitle:fr_FR' => 'Ignoré'],
	'DEMO-1000' => ['shopdescriptionshort:en_US' => '<p onclick="alert(1)">Short EN</p>']]);
$before = $textRows();
$summary = exportImport($tenant, $changedPath, false);
checkImport(($summary['translatedTexts'] ?? null) === 2 && ($summary['changedTexts'] ?? null) === 2 && ($summary['unchangedTexts'] ?? null) === 0 && $textRows() === $before, 'Translation preview: '.json_encode($summary));
exportImport($tenant, $changedPath);
$after = array_column(array_filter($textRows(), static fn($row) => (int)$row['shopid'] === 0), null, 'language');
$expectedTexts = [
	['itemid' => (string)$textOther, 'language' => 'en_US', 'shopid' => '0', 'shoptitle' => null, 'shopdescriptionshort' => '<p>Short EN</p>', 'shopdescription' => null, 'metatitle' => null, 'metadescription' => null],
	['itemid' => (string)$textItem, 'language' => 'en_US', 'shopid' => '0', 'shoptitle' => 'Chiller NEW', 'shopdescriptionshort' => null, 'shopdescription' => '<p>Chiller &amp; pump</p>', 'metatitle' => '=Chiller meta', 'metadescription' => null],
	['itemid' => (string)$textItem, 'language' => 'en_US', 'shopid' => (string)$textShops[1], 'shoptitle' => 'Only one website', 'shopdescriptionshort' => null, 'shopdescription' => null, 'metatitle' => null, 'metadescription' => null],
	['itemid' => (string)$textItem, 'language' => 'fr_FR', 'shopid' => '0', 'shoptitle' => 'Refroidisseur', 'shopdescriptionshort' => null, 'shopdescription' => null, 'metatitle' => null, 'metadescription' => null]];
usort($expectedTexts, static fn($a, $b) => [$a['itemid'], $a['language'], $a['shopid']] <=> [$b['itemid'], $b['language'], $b['shopid']]);
checkImport($textRows() === $expectedTexts, 'Imported translations: '.json_encode($textRows()));
$writes = $adapter->writes;
$summary = exportImport($tenant, $changedPath);
checkImport(($summary['changedTexts'] ?? null) === 0 && ($summary['unchangedTexts'] ?? null) === 2 && $adapter->writes === $writes && $textRows() === $expectedTexts, 'Unchanged translations wrote: '.json_encode($summary));
// Clearing the empty column of the meta title in the preview removes only that text.
Zend_Registry::set('Client', ['id' => $tenant]);
try {
	$parser = new Items_Service_ExcelImport();
	$book = $parser->read($changedPath, 'xlsx', [], [Items_Service_WorkbookImport::class, 'known']);
	$map = $parser->mapping($book);
	$preview = (new Items_Service_WorkbookImport())->process($book, $map, null, ['metatitle:en_US']);
	$kept = array_column(array_filter($preview['changes']['cleared'], static fn($entry) => $entry['sku'] === 'DEMO-1001'), 'old', 'field');
	(new Items_Service_WorkbookImport())->process($book, $map, $preview['fingerprint'], ['metatitle:en_US']);
} finally { Zend_Registry::set('Client', ['id' => 7]); }
$expectedTexts[1]['metatitle'] = null;
checkImport($preview['summary']['changedTexts'] === 1 && $kept === ['metatitle:en_US' => '=Chiller meta'] && $textRows() === $expectedTexts, 'Cleared translation: '.json_encode([$preview['summary'], $kept, $textRows()]));
// A text longer than the website allows refuses the file and writes nothing.
$writes = $adapter->writes;
try { exportImport($tenant, $textBook(['DEMO-1001' => ['shoptitle:en_US' => str_repeat('x', 256)]])); $refused = []; }
catch(Items_Service_ImportValidation $e) { $refused = array_map(static fn($error) => $error['field'].':'.$error['reason'], $e->report()['errors']); }
checkImport($refused === ['shoptitle:en_US:too_long'] && $adapter->writes === $writes && $textRows() === $expectedTexts, 'Too long translation: '.json_encode($refused));
$adapter->delete('itemtext', ['clientid = ?' => $tenant, 'itemid IN (?)' => [$textItem, $textOther]]);
$adapter->delete('shop', ['id IN (?)' => $textShops]);
if(isset($textLanguage)) $adapter->delete('language', ['id = ?' => $textLanguage]);

// Names instead of IDs carry the general export into another tenant with the same master data.
$target = 24;
roundtripTenant($target);
$adapter->update('item', ['brandid' => null, 'seriesid' => null], ['clientid = ?' => $tenant]);
[$plan, $path] = exportFile($tenant, 'general', 'xlsx');
checkImport(array_intersect(['manufacturer', 'tax', 'uom', 'category'], $plan['sheets']['items']) === ['manufacturer', 'tax', 'uom', 'category'] && !array_intersect(['manufacturerid', 'taxid', 'uomid', 'catid'], $plan['sheets']['items']), 'General export does not use names');
$summary = exportImport($target, $path);
// In another tenant the variant arrives as an item of its own: the import format has no variant assignment.
checkImport((int)$adapter->fetchOne("SELECT parentid FROM item WHERE sku = '000123-V' AND clientid = ?", [$target]) === 0, 'Variant assignment crossed tenants');
// A file has no NULL, so an empty value arrives as an empty text; the stock is no column of the general profile, so
// new items get the stock of the import.
$general = static fn(int $tenant) => array_map(static fn($item) => array_diff_key(exportBlank($item), ['inventory' => 0]), roundtripBusiness($tenant));
$copied = $general($target);
$expected = array_intersect_key($general($tenant), $copied);
// Only the full export carries the internal attribute.
$expected['000123']['attributes'] = array_values(array_filter($expected['000123']['attributes'], static fn($attribute) => trim($attribute['title']) !== 'AUSLEGUNGSVERFAHREN'));
$sorted = $expectedSkus;
sort($sorted, SORT_STRING);
checkImport($summary['newItems'] === 6 && array_keys($copied) === $sorted && roundtripDiff($copied, $expected) === [], 'General export did not carry the items into another tenant: '.json_encode([$summary['newItems'], array_keys($copied), roundtripDiff($copied, $expected)]));
// An ambiguous name keeps its column and adds the stored ID right after it, only in the rows whose name is not unique,
// and says so in the marker; the file imports without a write (VM-66).
$adapter->insert('manufacturer', ['name' => 'Musterhersteller GmbH', 'clientid' => $tenant]);
$duplicate = (int)$adapter->lastInsertId();
[$plan, $path] = exportFile($tenant, 'general', 'csv');
[$archive, $manifest] = exportArchive($path);
$columns = $archive['items']['columns'];
$makers = array_column($adapter->fetchAll("SELECT i.sku, i.manufacturerid, m.name FROM item i LEFT JOIN manufacturer m ON m.id = i.manufacturerid AND m.clientid = i.clientid WHERE i.clientid = ? AND i.deleted = 0", [$tenant]), null, 'sku');
$open = array_filter($archive['items']['rows'], static fn($row) => isset($row['manufacturerid']));
$named = array_filter($archive['items']['rows'], static fn($row) => ($row['manufacturer'] ?? '') === 'Musterhersteller GmbH');
checkImport(array_search('manufacturerid', $columns, true) === array_search('manufacturer', $columns, true) + 1 && $manifest['references'] === ['manufacturerid'] && in_array('tax', $columns, true)
	&& $open && array_column($open, 'sku') === array_column($named, 'sku')
	&& array_filter($open, static fn($row) => $row['manufacturerid'] !== (string)$makers[$row['sku']]['manufacturerid']) === [], 'Ambiguous manufacturer name exported: '.json_encode([$manifest['references'], $columns, array_values($open)]));
// The workbook of the same export holds both columns too and imports without a write.
[$plan, $path] = exportFile($tenant, 'general', 'xlsx');
$book = exportWorkbook($path);
$state = roundtripState($tenant); $writes = $adapter->writes;
$summary = exportImport($tenant, $path);
checkImport(array_search('manufacturerid', $book['items']['columns'], true) === array_search('manufacturer', $book['items']['columns'], true) + 1 && array_column(array_filter($book['items']['rows'], static fn($row) => isset($row['manufacturerid'])), 'sku') === array_column($open, 'sku')
	&& $summary['changedItems'] === 0 && $summary['newItems'] === 0 && $adapter->writes === $writes && roundtripState($tenant) === $state, 'Export with an ambiguous manufacturer did not import unchanged: '.json_encode($summary));
$adapter->delete('manufacturer', ['id = ?' => $duplicate]);
// The AI export names its references like the general one and imports without a write, also when a category title is
// taken twice under one parent: then it adds the stored category ID beside the ambiguous path. A series is named
// by its title among the active series, as the import finds it.
$activeSeries = $adapter->fetchRow("SELECT id, title FROM category WHERE clientid = ? AND type = 'series' AND activated = 1 AND deleted = 0 ORDER BY id LIMIT 1", [$tenant]);
$adapter->update('item', ['seriesid' => (int)$activeSeries['id']], ['clientid = ?' => $tenant, 'sku = ?' => 'DEMO-1000']);
[$plan, $path] = exportFile($tenant, 'ai', 'xlsx');
$seriesRow = current(array_filter(exportWorkbook($path)['items']['rows'], static fn($row) => $row['sku'] === 'DEMO-1000'));
$state = roundtripState($tenant); $writes = $adapter->writes;
$summary = exportImport($tenant, $path);
checkImport(in_array('category', $plan['sheets']['items'], true) && in_array('manufacturer', $plan['sheets']['items'], true) && !array_intersect(['catid', 'manufacturerid', 'seriesid', 'shopid', 'warehouseid'], $plan['sheets']['items'])
	&& $activeSeries['title'] !== '' && $seriesRow['series'] === $activeSeries['title'] && $summary['changedItems'] === 0 && $summary['newItems'] === 0 && $adapter->writes === $writes && roundtripState($tenant) === $state, 'AI export with names did not import unchanged: '.json_encode([$plan['sheets']['items'], $summary]));
$category = $adapter->fetchRow("SELECT c.parentid, c.shopid, c.title, c.type FROM category c JOIN item i ON i.catid = c.id AND i.clientid = c.clientid WHERE i.clientid = ? AND i.deleted = 0 ORDER BY i.id LIMIT 1", [$tenant]);
$adapter->insert('category', $category + ['clientid' => $tenant]);
$duplicate = (int)$adapter->lastInsertId();
[$plan, $path] = exportFile($tenant, 'ai', 'xlsx');
$state = roundtripState($tenant); $writes = $adapter->writes;
$summary = exportImport($tenant, $path);
$items = $plan['sheets']['items'];
checkImport(array_search('catid', $items, true) === array_search('category', $items, true) + 1
	&& $summary['changedItems'] === 0 && $summary['newItems'] === 0 && $adapter->writes === $writes && roundtripState($tenant) === $state, 'AI export with an ambiguous category did not import unchanged: '.json_encode([$plan['sheets']['items'], $summary]));
$adapter->delete('category', ['id = ?' => $duplicate]);
$adapter->update('item', ['seriesid' => null], ['clientid = ?' => $tenant, 'sku = ?' => 'DEMO-1000']);
// VM-55: the AI export names the manufacturer of attributes and options like that of items; an ambiguous name adds the
// stored ID beside it only in its rows, and the file imports without a write.
$maker = (int)$adapter->fetchOne("SELECT id FROM manufacturer WHERE clientid = ? AND name = 'Musterhersteller GmbH' AND deleted = 0", [$tenant]);
$adapter->insert('manufacturer', ['name' => 'VM55 Einzeln', 'clientid' => $tenant]);
$single = (int)$adapter->lastInsertId();
$stored = ['itematr' => $adapter->fetchPairs('SELECT id, manufacturerid FROM itematr WHERE clientid = ?', [$tenant]), 'itemopt' => $adapter->fetchPairs('SELECT id, manufacturerid FROM itemopt WHERE clientid = ?', [$tenant])];
foreach($stored as $table => $rows) foreach(array_keys($rows) as $id) $adapter->update($table, ['manufacturerid' => $id % 2 ? $maker : $single], ['id = ?' => $id]);
$positions = static fn(array $book): array => array_merge($book['attributes']['rows'], $book['options']['rows']);
$book = exportWorkbook(exportFile($tenant, 'ai', 'xlsx')[1]);
checkImport($maker > 0 && $positions($book) && !array_diff(array_column($positions($book), 'manufacturer'), ['Musterhersteller GmbH', 'VM55 Einzeln']) && count(array_column($positions($book), 'manufacturer')) === count($positions($book))
	&& !in_array('manufacturerid', array_merge($book['attributes']['columns'], $book['options']['columns']), true), 'AI attributes and options do not name their manufacturer: '.json_encode([$book['attributes']['columns'], $positions($book)]));
$adapter->insert('manufacturer', ['name' => 'Musterhersteller GmbH', 'clientid' => $tenant]);
$duplicate = (int)$adapter->lastInsertId();
$path = exportFile($tenant, 'ai', 'xlsx')[1];
$book = exportWorkbook($path);
$state = roundtripState($tenant); $writes = $adapter->writes;
$summary = exportImport($tenant, $path);
checkImport(array_filter(['attributes', 'options'], static fn($sheet) => array_search('manufacturerid', $book[$sheet]['columns'], true) !== array_search('manufacturer', $book[$sheet]['columns'], true) + 1) === []
	&& array_filter($positions($book), static fn($row) => ($row['manufacturer'] === 'Musterhersteller GmbH') !== (($row['manufacturerid'] ?? null) === (string)$maker) || (isset($row['manufacturerid']) && $row['manufacturerid'] !== (string)$maker)) === []
	&& $summary['changedItems'] === 0 && $summary['newItems'] === 0 && $adapter->writes === $writes && roundtripState($tenant) === $state, 'AI export with an ambiguous manufacturer of attributes did not import unchanged: '.json_encode([$book['attributes']['columns'], $summary]));
$adapter->delete('manufacturer', ['id IN ('.$duplicate.', '.$single.')']);
checkImport(!$adapter->fetchOne('SELECT COUNT(*) FROM manufacturer WHERE id IN ('.$duplicate.', '.$single.')'), 'VM-55 manufacturers were not removed');
foreach($stored as $table => $rows) foreach($rows as $id => $manufacturer) $adapter->update($table, ['manufacturerid' => $manufacturer], ['id = ?' => $id]);

// Columns the import only reads: the parent of a variant, the address of an item on its website and its shipping class.
// A removed slug and one of another tenant stay out.
// Full has all three, general the parent, AI the parent and the address; each file imports without a write or a notice.
$adapter->insert('shop', ['clientid' => $tenant]);
$shop = (int)$adapter->lastInsertId();
$shopItem = (int)$adapter->fetchOne("SELECT id FROM item WHERE clientid = ? AND sku = 'DEMO-1001'", [$tenant]);
$shopBefore = $adapter->fetchRow('SELECT shopid, shopcatid, shopenabled FROM item WHERE id = ?', [$shopItem]);
$adapter->insert('category', ['parentid' => 0, 'shopid' => $shop, 'type' => 'shop', 'title' => 'Shop DEMO', 'activated' => 1, 'clientid' => $tenant]);
$shopCategory = (int)$adapter->lastInsertId();
$adapter->update('item', ['shopid' => $shop, 'shopcatid' => $shopCategory, 'shopenabled' => 1], ['clientid = ?' => $tenant, 'sku = ?' => 'DEMO-1001']);
$slugs = [];
foreach([[$tenant, 'entfernt', 1], [$excelTenant + 100, 'mandant-b', 0], [$tenant, 'kaltwassersatz-demo-1001', 0]] as [$client, $slug, $deleted]) {
	$adapter->insert('slug', ['parentid' => $shopCategory, 'shopid' => $shop, 'module' => 'shops', 'controller' => 'item', 'entityid' => $shopItem, 'slug' => $slug, 'clientid' => $client, 'deleted' => $deleted]);
	$slugs[] = (int)$adapter->lastInsertId();
}
$adapter->insert('shopshippingclass', ['title' => 'Spedition', 'active' => 1, 'clientid' => $tenant, 'shopid' => $shop]);
$adapter->insert('shopitemshipping', ['itemid' => $shopItem, 'classid' => (int)$adapter->lastInsertId(), 'clientid' => $tenant, 'shopid' => $shop, 'active' => 1]);
$readOnly = ['variantof' => '000123', 'slug' => 'kaltwassersatz-demo-1001', 'shippingclass' => 'Spedition'];
foreach(['full' => ['variantof', 'slug', 'shippingclass'], 'general' => ['variantof'], 'ai' => ['variantof', 'slug']] as $profile => $expected) {
	[$plan, $path] = exportFile($tenant, $profile, 'xlsx');
	$rows = array_column(exportWorkbook($path)['items']['rows'], null, 'sku');
	$values = static fn(string $sku) => array_intersect_key($rows[$sku], $readOnly);
	$state = roundtripState($tenant); $writes = $adapter->writes;
	Zend_Registry::set('Client', ['id' => $tenant]);
	try {
		$parser = new Items_Service_ExcelImport();
		$book = $parser->read($path, 'xlsx', [], [Items_Service_WorkbookImport::class, 'known']);
		$notices = array_column((new Items_Service_WorkbookImport())->process($book, $parser->mapping($book))['notices']['notices'], 'field');
	} finally { Zend_Registry::set('Client', ['id' => 7]); }
	$summary = exportImport($tenant, $path);
	checkImport(array_values(array_intersect($plan['sheets']['items'], array_keys($readOnly))) === $expected && $values('000123-V') === ['variantof' => '000123'] && $values('000123') === [] && $values('DEMO-1000') === []
		&& $values('DEMO-1001') === array_intersect_key($readOnly, array_flip(array_diff($expected, ['variantof']))), $profile.' read-only item columns wrong: '.json_encode([$plan['sheets']['items'], $values('000123-V'), $values('DEMO-1001')]));
	checkImport(!in_array('variantof', $notices, true) && $summary['changedItems'] === 0 && $summary['newItems'] === 0 && $adapter->writes === $writes && roundtripState($tenant) === $state, $profile.' export with read-only columns did not import unchanged: '.json_encode([$notices, $summary]));
}
// Model names (P-A): the full, general and technical exports list them, "; "-separated, a name with the separator stays
// out, and the file imports unchanged; the names of another tenant's item never appear.
$demo = (int)$adapter->fetchOne("SELECT id FROM item WHERE sku = 'DEMO-1001' AND clientid = ? AND deleted = 0", [$tenant]);
foreach(['MX 8', '8 kW', 'A; B'] as $name) $adapter->insert('itemalias', ['clientid' => $tenant, 'itemid' => $demo, 'type' => 'model', 'value' => $name, 'created' => '2027-01-01 08:00:00']);
$adapter->insert('itemalias', ['clientid' => $tenant, 'itemid' => $demo, 'type' => 'sku', 'value' => 'ALT-8', 'created' => '2027-01-01 08:00:00']);
$foreign = (int)$adapter->fetchOne("SELECT id FROM item WHERE clientid <> ? AND deleted = 0 ORDER BY id LIMIT 1", [$tenant]);
$adapter->insert('itemalias', ['clientid' => (int)$adapter->fetchOne('SELECT clientid FROM item WHERE id = ?', [$foreign]), 'itemid' => $foreign, 'type' => 'model', 'value' => 'FREMD-1', 'created' => '2027-01-01 08:00:00']);
$aliasState = $adapter->fetchAll('SELECT * FROM itemalias ORDER BY id');
foreach(['full', 'general', 'technical'] as $profile) {
	[$plan, $path] = exportFile($tenant, $profile, 'xlsx');
	$rows = array_column(exportWorkbook($path)['items']['rows'], null, 'sku');
	$archiveRows = array_column(exportArchive(exportFile($tenant, $profile, 'csv')[1])[0]['items']['rows'], null, 'sku');
	$writes = $adapter->writes;
	$summary = exportImport($tenant, $path);
	checkImport(in_array('modelnames', $plan['sheets']['items'], true) && ($rows['DEMO-1001']['modelnames'] ?? null) === '8 kW; MX 8' && ($archiveRows['DEMO-1001']['modelnames'] ?? null) === '8 kW; MX 8' && !isset($rows['DEMO-1000']['modelnames'])
		&& !array_filter(array_merge($rows, $archiveRows), static fn(array $row): bool => str_contains($row['modelnames'] ?? '', 'FREMD')) && $summary['newModelNames'] === 0 && $summary['heldModelNames'] === 0 && $adapter->writes === $writes && $adapter->fetchAll('SELECT * FROM itemalias ORDER BY id') === $aliasState, $profile.' model names wrong: '.json_encode([$rows['DEMO-1001'] ?? null, $summary]));
}
foreach(['ai', 'prices', 'text', 'status'] as $profile) checkImport(!in_array('modelnames', exportFile($tenant, $profile, 'csv')[0]['sheets']['items'] ?? [], true), $profile.' export holds model names');
$adapter->delete('itemalias', ['value IN (?)' => ['MX 8', '8 kW', 'A; B', 'ALT-8', 'FREMD-1']]);
$adapter->delete('slug', ['id IN (?)' => $slugs]);
$adapter->delete('shopitemshipping', ['itemid = ?' => $shopItem]);
$adapter->delete('shopshippingclass', ['shopid = ?' => $shop]);
$adapter->update('item', $shopBefore, ['id = ?' => $shopItem]);
$adapter->delete('category', ['id = ?' => $shopCategory]);
$adapter->delete('shop', ['id = ?' => $shop]);

// The production partner: number and name of a contact of the items' contact client, only in the full profile and only
// with the right to view contacts; the import reads the column without effect. A removed contact, one of another tenant
// and a user of another contact client export nothing.
$ownClient = !$adapter->fetchOne('SELECT id FROM client WHERE id = ?', [$tenant]);
if($ownClient) $adapter->insert('client', ['id' => $tenant]);
$partners = [];
foreach([[$tenant, '1100', 'Kälte', 'Partner GmbH', 0], [$tenant, '1200', 'Entfernt', '', 1], [$excelTenant, '1300', 'Fremd', '', 0]] as [$client, $number, $name1, $name2, $deleted]) {
	$adapter->insert('contact', ['catid' => 0, 'contactid' => $number, 'name1' => $name1, 'name2' => $name2, 'clientid' => $client, 'deleted' => $deleted]);
	$partners[] = (int)$adapter->lastInsertId();
}
$producerItems = $adapter->fetchPairs("SELECT sku, id FROM item WHERE clientid = ? AND sku IN ('DEMO-1000', 'DEMO-1001', '000123')", [$tenant]);
$producerBefore = $adapter->fetchPairs('SELECT id, producerid FROM item WHERE id IN ('.implode(',', array_map('intval', $producerItems)).')');
foreach(['DEMO-1000', 'DEMO-1001', '000123'] as $index => $sku) $adapter->update('item', ['producerid' => $partners[$index]], ['id = ?' => $producerItems[$sku]]);
$permissionBefore = $adapter->fetchOne('SELECT contacts FROM permission WHERE userid = 11');
$producers = static function(int $client) use($tenant): array {
	Zend_Registry::set('Client', ['id' => $client]);
	try { [$plan, $path] = exportFile($tenant, 'full', 'xlsx'); }
	finally { Zend_Registry::set('Client', ['id' => 7]); }
	return [$plan, $path, array_map(static fn($row) => $row['producer'] ?? '', array_column(exportWorkbook($path)['items']['rows'], null, 'sku'))];
};
[$plan, , $names] = $producers($tenant);
checkImport(!in_array('producer', $plan['sheets']['items'], true), 'Production partner exported without the right to view contacts');
$adapter->update('permission', ['contacts' => json_encode(['contact' => ['view']])], 'userid = 11');
// The same file name: the export for the user of another contact client comes first, the checked file last.
checkImport(array_filter($producers(7)[2]) === [], 'Production partner exported to a user of another contact client');
[$plan, $path, $names] = $producers($tenant);
checkImport(in_array('producer', $plan['sheets']['items'], true) && $names['DEMO-1000'] === '1100 · Kälte Partner GmbH' && $names['DEMO-1001'] === '' && $names['000123'] === '' && $names['000123-V'] === '', 'Production partner names wrong: '.json_encode($names));
foreach(['general', 'ai', 'prices', 'technical', 'text', 'status'] as $profile) checkImport(!in_array('producer', exportFile($tenant, $profile, 'csv')[0]['sheets']['items'], true), $profile.' export holds the production partner');
$state = roundtripState($tenant); $writes = $adapter->writes;
$summary = exportImport($tenant, $path);
checkImport($summary['changedItems'] === 0 && $summary['newItems'] === 0 && $adapter->writes === $writes && roundtripState($tenant) === $state, 'Export with the production partner did not import unchanged: '.json_encode($summary));
$changed = exportChange($path, 'DEMO-1000', array_search('producer', $plan['sheets']['items'], true), '1300 · Fremd');
$summary = exportImport($tenant, $changed);
checkImport($summary['changedItems'] === 0 && $adapter->writes === $writes && roundtripState($tenant) === $state, 'Import of the production partner column wrote: '.json_encode($summary));
$adapter->update('permission', ['contacts' => $permissionBefore], 'userid = 11');
foreach($producerBefore as $id => $producer) $adapter->update('item', ['producerid' => $producer], ['id = ?' => $id]);
$adapter->delete('contact', ['id IN (?)' => $partners]);
if($ownClient) $adapter->delete('client', ['id = ?' => $tenant]);

// The suppliers of items: a sheet of the full profile only, whole with the rights to view purchase prices and contacts or not
// at all. Removed suppliers and suppliers whose contact is removed or of another tenant stay out, the usual supplier comes
// first, an order number that looks like a formula comes back as text, and the own file imports without a write.
$ownClient = !$adapter->fetchOne('SELECT id FROM client WHERE id = ?', [$tenant]);
if($ownClient) $adapter->insert('client', ['id' => $tenant]);
$contacts = [];
foreach([[$tenant, '2100', 'Kälte', 'Lieferant', 0], [$tenant, '2200', 'Entfernt', '', 1], [$excelTenant, '2300', 'Fremd', '', 0], [$tenant, '2400', 'Zweit', 'Lieferant', 0]] as [$client, $number, $name1, $name2, $deleted]) {
	$adapter->insert('contact', ['catid' => 0, 'contactid' => $number, 'name1' => $name1, 'name2' => $name2, 'clientid' => $client, 'deleted' => $deleted]);
	$contacts[$number] = (int)$adapter->lastInsertId();
}
$supplierItems = $adapter->fetchPairs("SELECT sku, id FROM item WHERE clientid = ? AND sku IN ('DEMO-1000', 'DEMO-1001', '000123', '000123-V')", [$tenant]);
foreach([['DEMO-1000', '2100', ['suppliersku' => '=1+1', 'cost' => '12.5', 'currency' => 'EUR', 'minorderqty' => '5', 'deliverydays' => 14, 'validfrom' => '2027-01-01', 'validuntil' => '2027-12-31', 'notes' => 'Rahmenvertrag']],
	['DEMO-1000', '2400', ['suppliersku' => 'Z-7', 'isdefault' => 1]], ['DEMO-1001', '2200', ['suppliersku' => 'ENTFERNT']], ['DEMO-1001', '2300', ['suppliersku' => 'FREMD']],
	['000123', '2100', ['suppliersku' => 'GELOESCHT', 'deleted' => 1]], ['000123-V', '2100', ['suppliersku' => 'V-1']]] as [$sku, $number, $values]) {
	$adapter->insert('itemsupplier', $values + ['clientid' => $tenant, 'itemid' => $supplierItems[$sku], 'contactid' => $contacts[$number], 'created' => '2027-01-01 08:00:00']);
}
$supplierRows = [
	['sku' => 'DEMO-1000', 'supplier' => '2400', 'suppliername' => '2400 · Zweit Lieferant', 'suppliersku' => 'Z-7', 'isdefault' => '1'],
	['sku' => 'DEMO-1000', 'supplier' => '2100', 'suppliername' => '2100 · Kälte Lieferant', 'suppliersku' => '=1+1', 'isdefault' => '0', 'cost' => '12.5000', 'currency' => 'EUR', 'minorderqty' => '5.0000', 'deliverydays' => '14', 'validfrom' => '2027-01-01', 'validuntil' => '2027-12-31', 'notes' => 'Rahmenvertrag'],
	['sku' => '000123-V', 'supplier' => '2100', 'suppliername' => '2100 · Kälte Lieferant', 'suppliersku' => 'V-1', 'isdefault' => '0']];
// Supplier terms (full profile only, with the same rights): each term once under the first item it applies to, then the
// suppliers' terms that apply to no exported item (not in JSON Lines), its scope by name; terms of a removed contact, removed
// terms and terms whose scope target is not the tenant's stay out.
$adapter->insert('manufacturer', ['name' => 'Export Hersteller', 'clientid' => $tenant]);
$termManufacturer = (int)$adapter->lastInsertId();
$adapter->insert('manufacturer', ['name' => 'Anderer Hersteller', 'clientid' => $tenant]);
$otherManufacturer = (int)$adapter->lastInsertId();
$manufacturerBefore = $adapter->fetchOne('SELECT manufacturerid FROM item WHERE id = ?', [$supplierItems['DEMO-1000']]);
$adapter->update('item', ['manufacturerid' => $termManufacturer], ['id = ?' => $supplierItems['DEMO-1000']]);
foreach([['2100', ['type' => 'discount', 'value' => 5, 'validfrom' => '2027-01-01', 'notes' => 'Rahmen']], ['2400', ['type' => 'net', 'value' => 99.5, 'currency' => 'EUR', 'manufacturerid' => $termManufacturer]],
	['2100', ['type' => 'net', 'value' => 1, 'currency' => 'EUR', 'brandid' => 999999]], ['2200', ['type' => 'discount', 'value' => 7]], ['2100', ['type' => 'discount', 'value' => 8, 'deleted' => 1]],
	['2100', ['type' => 'discount', 'value' => 3, 'manufacturerid' => $otherManufacturer]]] as [$number, $values]) {
	$adapter->insert('supplierterms', $values + ['clientid' => $tenant, 'contactid' => $contacts[$number], 'created' => '2027-01-01 08:00:00']);
}
$termRows = [['supplier' => '2100', 'suppliername' => '2100 · Kälte Lieferant', 'type' => 'discount', 'value' => '5.0000', 'validfrom' => '2027-01-01', 'notes' => 'Rahmen'],
	['supplier' => '2400', 'suppliername' => '2400 · Zweit Lieferant', 'manufacturer' => 'Export Hersteller', 'type' => 'net', 'value' => '99.5000', 'currency' => 'EUR'],
	['supplier' => '2100', 'suppliername' => '2100 · Kälte Lieferant', 'manufacturer' => 'Anderer Hersteller', 'type' => 'discount', 'value' => '3.0000']];
$order = array_flip($expectedSkus);
usort($supplierRows, static fn($a, $b) => $order[$a['sku']] <=> $order[$b['sku']]);
$permissionBefore = $adapter->fetchRow('SELECT contacts, items FROM permission WHERE userid = 11');
$withoutSuppliers = static function(string $reason) use($tenant): void {
	[$plan, $path] = exportFile($tenant, 'full', 'xlsx');
	[$archive, , $entries] = exportArchive(exportFile($tenant, 'full', 'csv')[1]);
	$lines = exportLines(exportFile($tenant, 'full', 'jsonl')[1]);
	checkImport(!isset($plan['sheets']['suppliers']) && !isset(exportWorkbook($path)['suppliers']) && !isset($archive['suppliers']) && !in_array('suppliers.csv', $entries, true) && !array_filter($lines, static fn($line) => array_key_exists('suppliers', $line)), 'Suppliers exported '.$reason);
	checkImport(!isset($plan['sheets']['terms']) && !isset(exportWorkbook($path)['terms']) && !isset($archive['terms']) && !in_array('terms.csv', $entries, true) && !array_filter($lines, static fn($line) => array_key_exists('terms', $line)), 'Supplier terms exported '.$reason);
};
// The suppliers service reads the tenant of the session, as in the application; the import below sets it back to 7.
Zend_Registry::set('Client', ['id' => $tenant]);
$withoutSuppliers('without the right to view contacts');
$adapter->update('permission', ['contacts' => json_encode(['contact' => ['view']]), 'items' => json_encode(['item' => ['view', 'edit'], 'purchaseprice' => []])], 'userid = 11');
$withoutSuppliers('without the right to view purchase prices');
$adapter->update('permission', ['items' => $permissionBefore['items']], 'userid = 11');
[$plan, $path] = exportFile($tenant, 'full', 'xlsx');
$workbook = exportWorkbook($path);
[$archive] = exportArchive($csvPath = exportFile($tenant, 'full', 'csv')[1]);
$lines = array_column(exportLines(exportFile($tenant, 'full', 'jsonl')[1]), null, 'sku');
$zip = new ZipArchive(); $zip->open($csvPath); $rawSuppliers = $zip->getFromName('suppliers.csv'); $zip->close();
$book = (new PhpOffice\PhpSpreadsheet\Reader\Xlsx())->load($path);
$sheet = $book->getSheetByName('Lieferanten');
$cell = $sheet->getCell(Items_Service_ProductWorkbook::column(array_search('suppliersku', Items_Service_SupplierImport::FIELDS, true) + 1).(array_search('=1+1', array_column($supplierRows, 'suppliersku'), true) + 2));
$formula = [$cell->getValue(), $cell->getDataType(), $sheet->getStyle($cell->getCoordinate())->getQuotePrefix()];
$book->disconnectWorksheets();
checkImport($plan['sheets']['suppliers'] === Items_Service_SupplierImport::FIELDS && $workbook['suppliers']['rows'] === $supplierRows && $archive['suppliers']['rows'] === $supplierRows, 'Supplier rows wrong: '.json_encode([$plan['sheets']['suppliers'], $workbook['suppliers']['rows'] ?? null, $archive['suppliers']['rows'] ?? null]));
checkImport(count($lines['DEMO-1000']['suppliers'] ?? []) === 2 && ($lines['DEMO-1000']['suppliers'][0]['supplier'] ?? null) === '2400' && !isset($lines['DEMO-1001']['suppliers'][0]), 'Supplier JSON Lines wrong: '.json_encode($lines['DEMO-1000']['suppliers'] ?? null));
checkImport(str_contains($rawSuppliers, "'=1+1") && $formula === ['=1+1', 's', true], 'Formula-like supplier order number not exported as text: '.json_encode($formula));
foreach(array_diff(Items_Service_ProductProfiles::PROFILES, ['full']) as $profile) checkImport(!isset(exportFile($tenant, $profile, 'csv')[0]['sheets']['suppliers']), $profile.' export holds the suppliers');
checkImport($plan['sheets']['terms'] === Items_Service_TermImport::FIELDS && $workbook['terms']['rows'] === $termRows && $archive['terms']['rows'] === $termRows, 'Supplier term rows wrong: '.json_encode([$workbook['terms']['rows'] ?? null, $archive['terms']['rows'] ?? null]));
checkImport(count($lines['DEMO-1000']['terms'] ?? []) === 2 && count($lines['000123-V']['terms'] ?? []) === 1 && !isset($lines['DEMO-1001']['terms'][0]), 'Supplier term JSON Lines wrong: '.json_encode(array_map(static fn($line) => $line['terms'] ?? null, $lines)));
foreach(array_diff(Items_Service_ProductProfiles::PROFILES, ['full']) as $profile) checkImport(!isset(exportFile($tenant, $profile, 'csv')[0]['sheets']['terms']), $profile.' export holds the supplier terms');
Zend_Registry::set('Client', ['id' => 7]);
$stored = $adapter->fetchAll('SELECT * FROM itemsupplier ORDER BY id');
$storedTerms = $adapter->fetchAll('SELECT * FROM supplierterms ORDER BY id');
$state = roundtripState($tenant); $writes = $adapter->writes;
$summary = exportImport($tenant, $path);
checkImport($summary['changedItems'] === 0 && $summary['newItems'] === 0 && ($summary['unchangedSuppliers'] ?? null) === 3 && $summary['createdSuppliers'] + $summary['changedSuppliers'] + $summary['removedSuppliers'] === 0
	&& ($summary['unchangedTerms'] ?? null) === 3 && $summary['createdTerms'] + $summary['changedTerms'] + $summary['removedTerms'] === 0
	&& $adapter->writes === $writes && roundtripState($tenant) === $state && $adapter->fetchAll('SELECT * FROM itemsupplier ORDER BY id') === $stored && $adapter->fetchAll('SELECT * FROM supplierterms ORDER BY id') === $storedTerms, 'Export with suppliers did not import unchanged: '.json_encode($summary));
// Replacing from a partial export removes nothing it did not show: the term of another manufacturer is in the file, the one
// of a brand that is not the tenant's is kept.
Zend_Registry::set('Client', ['id' => $tenant]);
[, $partPath] = exportFile($tenant, 'full', 'xlsx', '', null, [$supplierItems['000123-V']]);
Zend_Registry::set('Client', ['id' => 7]);
$summary = exportImport($tenant, $partPath, true, ['terms' => 'replace']);
checkImport(($summary['unchangedTerms'] ?? null) === 2 && ($summary['retainedTerms'] ?? null) === 1 && ($summary['removedTerms'] ?? null) === 0 && $adapter->fetchAll('SELECT * FROM supplierterms ORDER BY id') === $storedTerms, 'Replacing terms from a partial export: '.json_encode($summary));
$adapter->update('permission', $permissionBefore, 'userid = 11');
$adapter->delete('itemsupplier', ['clientid = ?' => $tenant]);
$adapter->delete('supplierterms', ['clientid = ?' => $tenant]);
$adapter->update('item', ['manufacturerid' => $manufacturerBefore], ['id = ?' => $supplierItems['DEMO-1000']]);
$adapter->delete('manufacturer', ['id IN (?)' => [$termManufacturer, $otherManufacturer]]);
$adapter->delete('contact', ['id IN (?)' => array_values($contacts)]);
if($ownClient) $adapter->delete('client', ['id = ?' => $tenant]);

// Typed attributes (P1–P3, PE-7a): the full export carries key, instance, data type, unit, reference condition, source
// data set and both visibility levels with their values, and for reading the origin and check of each value; the technical
// export carries key, instance, data type, unit and reference condition, the AI export no condition; neither a visibility,
// a source or a check, and like every profile but the full one only public attributes. References are key@revision, never
// an id. The full and AI files import without a write; without the right to view technical data sets the source column
// stays out and its import keeps the stored source.
$p1Item = (int)$adapter->fetchOne("SELECT id FROM item WHERE clientid = ? AND sku = 'DEMO-1000'", [$tenant]);
$p1Permission = $adapter->fetchOne('SELECT items FROM permission WHERE userid = 11');
$adapter->update('permission', ['items' => json_encode(['item' => ['view', 'edit'], 'technicaldataset' => ['view']])], 'userid = 11');
$adapter->insert('itematrcondition', ['clientid' => $tenant, 'conditionkey' => 'p3_a35w7', 'revision' => 2, 'kind' => 'rating_point_air_water', 'title' => 'A35/W7', 'parameters_json' => '{"mode":"cooling","air_in":"35","water_out":"7"}', 'created' => '2026-12-26 10:00:00', 'createdby' => 1]);
$p3Condition = (int)$adapter->lastInsertId();
$adapter->insert('technicaldataset', ['clientid' => $tenant, 'dataset_key' => 'p3-ds', 'revision' => 3, 'dataset_type' => 'compressor', 'schema_version' => 1, 'source_json' => '{}',
	'payload_json' => json_encode(['record' => ['file_ref' => ['itemid' => $p1Item]]]), 'payload_sha256' => str_repeat('a', 64), 'status' => 'approved', 'created' => '2026-12-26 10:00:00', 'createdby' => 1]);
$p3Dataset = (int)$adapter->lastInsertId();
$adapter->insert('itematrset', ['parentid' => $p1Item, 'title' => 'P1 Leistung', 'ordering' => 90, 'clientid' => $tenant, 'visibility' => 'documents']);
$p1Set = (int)$adapter->lastInsertId();
$p1Attributes = [];
$reviewed = '2027-01-02 09:30:00';
foreach([[0, 'P1 Kältemittel', 'R290', 'refrigerant', null, 'text', 'public', ['origin' => 'manual', 'reviewed' => $reviewed, 'reviewhash' => str_repeat('0', 64)]], [0, 'P1 Anschluss', '1/2', 'connection', 'inlet', 'text', 'public', []],
	[$p1Set, 'P1 Leistung', '12.5', 'power', null, 'number', null, ['origin' => 'ai']], [0, 'P1 Prüfung', 'intern', 'check', null, 'text', 'internal', []],
	[0, 'P1 Volumenstrom', '3.5', 'airflow', null, 'number', 'public', ['origin' => 'import', 'conditionid' => $p3Condition, 'sourcedatasetid' => $p3Dataset, 'reviewed' => $reviewed]]] as $index => [$set, $title, $value, $key, $instance, $type, $level, $more]) {
	$unit = ['power' => 'kW', 'airflow' => 'm3_h'][$key] ?? null;
	$adapter->insert('itematr', ['parentid' => $p1Item, 'itemid' => $p1Item, 'atrsetid' => $set, 'sku' => 'DEMO-1000', 'title' => $title, 'value' => $value, 'attrkey' => $key, 'instancekey' => $instance, 'datatype' => $type, 'unitcode' => $unit, 'visibility' => $level, 'ordering' => 90 + $index, 'clientid' => $tenant] + $more);
	$p1Attributes[] = (int)$adapter->lastInsertId();
}
// The flow rate is checked in its current state, the refrigerant changed since its check.
$adapter->update('itematr', ['reviewhash' => Items_Service_AttributeReview::hash($adapter->fetchRow('SELECT * FROM itematr WHERE id = ?', [end($p1Attributes)]))], ['id = ?' => end($p1Attributes)]);
$p1Columns = ['title', 'value', 'attrkey', 'instancekey', 'datatype', 'unitcode', 'condition', 'sourcedataset', 'visibility', 'setvisibility', 'origin', 'reviewstate', 'reviewed'];
$p1Rows = static fn(array $book) => array_values(array_map(static fn($row) => array_intersect_key($row, array_flip($p1Columns)), array_filter($book['attributes']['rows'], static fn($row) => str_starts_with($row['title'] ?? '', 'P1 '))));
$full = [['title' => 'P1 Kältemittel', 'value' => 'R290', 'attrkey' => 'refrigerant', 'datatype' => 'text', 'visibility' => 'public', 'origin' => 'manual', 'reviewstate' => 'changed', 'reviewed' => '2027-01-02 09:30'],
	['title' => 'P1 Anschluss', 'value' => '1/2', 'attrkey' => 'connection', 'instancekey' => 'inlet', 'datatype' => 'text', 'visibility' => 'public'],
	['title' => 'P1 Prüfung', 'value' => 'intern', 'attrkey' => 'check', 'datatype' => 'text', 'visibility' => 'internal'],
	['title' => 'P1 Volumenstrom', 'value' => '3.5', 'attrkey' => 'airflow', 'datatype' => 'number', 'unitcode' => 'm3_h', 'condition' => 'p3_a35w7@2', 'sourcedataset' => 'p3-ds@3', 'visibility' => 'public', 'origin' => 'import', 'reviewstate' => 'checked', 'reviewed' => '2027-01-02 09:30'],
	['title' => 'P1 Leistung', 'value' => '12.5', 'attrkey' => 'power', 'datatype' => 'number', 'unitcode' => 'kW', 'setvisibility' => 'documents', 'origin' => 'ai', 'reviewstate' => 'unchecked']];
$without = static fn(array $rows, array $columns) => array_map(static fn($row) => array_diff_key($row, array_flip($columns)), $rows);
$technical = $without([$full[0], $full[1], $full[3]], ['visibility', 'setvisibility', 'sourcedataset', 'origin', 'reviewstate', 'reviewed']);
// The AI profile leaves out the flow rate at its operating point, which is not released (PIM-132 VM-114, E-5).
$expected = ['full' => [$full, ['attrkey', 'instancekey', 'datatype', 'unitcode', 'condition', 'sourcedataset']], 'technical' => [$technical, ['attrkey', 'instancekey', 'datatype', 'unitcode', 'condition']], 'ai' => [$without(array_slice($technical, 0, 2), ['condition']), ['attrkey', 'instancekey', 'datatype', 'unitcode', 'condition', 'conditiontext']]];
foreach($expected as $profile => [$rows, $typedColumns]) {
	[$plan, $path] = exportFile($tenant, $profile, 'xlsx');
	$book = exportWorkbook($path);
	[$archive] = exportArchive(exportFile($tenant, $profile, 'csv')[1]);
	$lines = array_values(array_filter(array_merge(...array_map(static fn($line) => $line['attributes'] ?? [], exportLines(exportFile($tenant, $profile, 'jsonl')[1]))), static fn($row) => str_starts_with($row['title'] ?? '', 'P1 ')));
	$columns = $plan['sheets']['attributes'];
	$levels = array_intersect(['visibility', 'setvisibility'], $columns);
	$typed = array_slice($columns, array_search('attrkey', $columns, true), count($typedColumns));
	// Origin and check only in the full profile, the public text of a condition only in the AI one.
	$reviewColumns = ($profile === 'full' ? array_slice($columns, -3) === ['origin', 'reviewstate', 'reviewed'] : !array_intersect(['sourcedataset', 'origin', 'reviewstate', 'reviewed'], $columns))
		&& in_array('conditiontext', $columns, true) === ($profile === 'ai');
	checkImport($p1Rows($book) === $rows && $p1Rows($archive) === $rows && $p1Rows(['attributes' => ['rows' => array_map(static fn($row) => array_filter($row, static fn($value) => $value !== null), $lines)]]) === $rows
		&& $typed === $typedColumns && ($profile === 'full' ? count($levels) === 2 : $levels === []) && $reviewColumns && !preg_grep('/^\d+$/', array_column($rows, 'condition')), $profile.' typed attributes wrong: '.json_encode([$columns, $p1Rows($book)]));
	if($profile === 'technical') continue;
	$state = roundtripState($tenant); $writes = $adapter->writes;
	$summary = exportImport($tenant, $path);
	checkImport($summary['changedItems'] === 0 && $summary['newItems'] === 0 && $adapter->writes === $writes && roundtripState($tenant) === $state, $profile.' export with typed attributes did not import unchanged: '.json_encode($summary).' writes '.($adapter->writes - $writes));
}
$adapter->update('permission', ['items' => $p1Permission], 'userid = 11');
[$plan, $path] = exportFile($tenant, 'full', 'xlsx');
$state = roundtripState($tenant); $writes = $adapter->writes;
$summary = exportImport($tenant, $path);
checkImport(!in_array('sourcedataset', $plan['sheets']['attributes'], true) && in_array('condition', $plan['sheets']['attributes'], true) && !str_contains(file_get_contents($path), 'p3-ds')
	&& $summary['changedItems'] === 0 && $adapter->writes === $writes && (int)$adapter->fetchOne('SELECT sourcedatasetid FROM itematr WHERE id = ?', [end($p1Attributes)]) === $p3Dataset, 'Full export without the right to view data sets: '.json_encode([$plan['sheets']['attributes'], $summary]));
// An AI export brought back stores the values it changes or adds as from AI and unchecked; unchanged values keep their
// origin and check. Only the profile of the manifest decides: a full export, a plain workbook and a profile set by hand
// grant nothing, since 'ai' only counts as unchecked (K8 1f).
$archiveImport = static function(string $path, ?callable $edit = null) use($tenant, $work): array {
	if($edit) {
		copy($path, $changed = $work.'/edited-'.basename($path));
		$zip = new ZipArchive(); $zip->open($changed);
		foreach(['attributes.csv', 'manifest.json'] as $name) $zip->addFromString($name, $edit($name, $zip->getFromName($name)));
		$zip->close();
		$path = $changed;
	}
	Zend_Registry::set('Client', ['id' => $tenant]);
	try {
		$book = (new Items_Service_ProductArchive())->read($path, [Items_Service_WorkbookImport::class, 'known']);
		$mapping = (new Items_Service_ExcelImport())->mapping($book);
		$workbook = new Items_Service_WorkbookImport();
		$preview = $workbook->process($book, $mapping);
		$workbook->process($book, $mapping, $preview['fingerprint']);
		return [$book['profile'], $preview['ai']];
	} finally { Zend_Registry::set('Client', ['id' => 7]); }
};
// Replaces one value of the attributes sheet (exactly one cell) and, if given, the profile of the manifest.
$aiEdit = static fn(string $from, string $to, ?string $profile = null) => static function(string $name, string $content) use($from, $to, $profile): string {
	if($name === 'manifest.json') return $profile === null ? $content : json_encode(['profile' => $profile] + json_decode($content, true), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
	$edited = str_replace(';'.$from.';', ';'.$to.';', $content, $count);
	if($count !== 1) throw new RuntimeException('Attribute cell '.$from.' found '.$count.' times');
	return $edited;
};
$p1State = static fn(string $title) => $adapter->fetchRow('SELECT value, origin, reviewed FROM itematr WHERE clientid = ? AND parentid = ? AND title = ? AND deleted = 0', [$tenant, $p1Item, $title]);
$checked = $p1State('P1 Volumenstrom');
[$profile, $flag] = $archiveImport(exportFile($tenant, 'ai', 'csv')[1], $aiEdit('1/2', '3/4'));
checkImport($profile === 'ai' && $flag === true && $p1State('P1 Anschluss') === ['value' => '3/4', 'origin' => 'ai', 'reviewed' => null] && $p1State('P1 Volumenstrom') === $checked
	&& $p1State('P1 Kältemittel')['origin'] === 'manual' && $p1State('P1 Kältemittel')['reviewed'] !== null, 'AI export brought back: '.json_encode([$profile, $flag, $p1State('P1 Anschluss'), $p1State('P1 Volumenstrom'), $p1State('P1 Kältemittel')]));
// A value from AI stays from AI (PE-7a); the following cases start from a value of import origin.
$fromImport = static fn() => $adapter->update('itematr', ['origin' => 'import'], ['clientid = ?' => $tenant, 'parentid = ?' => $p1Item, "title = 'P1 Anschluss'", 'deleted = 0']);
$fromImport();
[$profile, $flag] = $archiveImport(exportFile($tenant, 'full', 'csv')[1], $aiEdit('3/4', '5/8'));
checkImport($profile === null && $flag === false && $p1State('P1 Anschluss') === ['value' => '5/8', 'origin' => 'import', 'reviewed' => null], 'Full export took the AI origin: '.json_encode($p1State('P1 Anschluss')));
// A full export marked as AI by hand is refused where it names a value the AI profile leaves out (VM-114), here the flow
// rate at its operating point, with nothing written. Without that row it changes nothing but the origin of the values it
// changes; checked values stay checked.
$forged = [];
$forgedFile = exportFile($tenant, 'full', 'csv')[1];
$writes = $adapter->writes;
try { $archiveImport($forgedFile, $aiEdit('5/8', '1/2', 'ai')); }
catch(Items_Service_ImportValidation $e) { $forged = array_values(array_unique(array_column($e->report()['errors'], 'reason'))); }
checkImport($forged === ['attribute_ai_omitted'] && $adapter->writes === $writes && $p1State('P1 Anschluss')['value'] === '5/8' && $p1State('P1 Volumenstrom') === $checked, 'Forged AI manifest with a point value: '.json_encode([$forged, $p1State('P1 Anschluss')]));
// The row goes out of attributes.csv and its count out of the manifest.
$withoutPoint = static fn(callable $edit): callable => static function(string $name, string $content) use($edit): string {
	$content = $edit($name, $content);
	if($name === 'manifest.json') { $manifest = json_decode($content, true); $manifest['rows']['attributes']--; return json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n"; }
	$lines = explode("\n", $content);
	$kept = array_filter($lines, static fn(string $line): bool => !str_contains($line, 'P1 Volumenstrom'));
	if(count($lines) - count($kept) !== 1) throw new RuntimeException('Flow rate row found '.(count($lines) - count($kept)).' times');
	return implode("\n", $kept);
};
[$profile, $flag] = $archiveImport(exportFile($tenant, 'full', 'csv')[1], $withoutPoint($aiEdit('5/8', '1/2', 'ai')));
checkImport($profile === 'ai' && $flag === true && $p1State('P1 Anschluss') === ['value' => '1/2', 'origin' => 'ai', 'reviewed' => null] && $p1State('P1 Volumenstrom') === $checked, 'Forged AI manifest: '.json_encode([$p1State('P1 Anschluss'), $p1State('P1 Volumenstrom')]));
$fromImport();
[$profile] = $archiveImport(exportFile($tenant, 'full', 'csv')[1], $aiEdit('1/2', '1/4', 'AI'));
checkImport($profile === null && $p1State('P1 Anschluss')['origin'] === 'import', 'A profile other than ai took the AI origin');
// The preview of a file that changes stored attribute values names each one with its old and new value and unit, and
// marks the values that need a look: a checked value, a value from a document, a value entered by hand (L4, R6, R9a).
// The preview writes nothing.
$adapter->update('itematr', ['origin' => 'document'], ['clientid = ?' => $tenant, 'parentid = ?' => $p1Item, "title = 'P1 Leistung'", 'deleted = 0']);
copy(exportFile($tenant, 'full', 'csv')[1], $changed = $work.'/l4-values.zip');
$zip = new ZipArchive(); $zip->open($changed);
$csv = $zip->getFromName('attributes.csv');
// Each value is changed in the row of its attribute of DEMO-1000.
foreach([['P1 Volumenstrom', '3.5', '3.6'], ['P1 Kältemittel', 'R290', 'R32'], ['P1 Leistung', '12.5', '12.8'], ['P1 Anschluss', '1/4', '3/8']] as [$title, $from, $to]) {
	$lines = explode("\n", $csv);
	$hits = array_keys(array_filter($lines, static fn(string $line): bool => str_starts_with($line, 'DEMO-1000;') && str_contains($line, ';"'.$title.'";') && str_contains($line, ';'.$from.';')));
	if(count($hits) !== 1) throw new RuntimeException('Attribute row '.$title.' found '.count($hits).' times: '.json_encode(array_values(preg_grep('/'.preg_quote($title, '/').'/u', $lines)), JSON_UNESCAPED_UNICODE));
	$lines[$hits[0]] = str_replace(';'.$from.';', ';'.$to.';', $lines[$hits[0]]);
	$csv = implode("\n", $lines);
}
$zip->addFromString('attributes.csv', $csv); $zip->close();
Zend_Registry::set('Client', ['id' => $tenant]);
$writes = $adapter->writes;
try {
	$book = (new Items_Service_ProductArchive())->read($changed, [Items_Service_WorkbookImport::class, 'known']);
	$preview = (new Items_Service_WorkbookImport())->process($book, (new Items_Service_ExcelImport())->mapping($book));
} finally { Zend_Registry::set('Client', ['id' => 7]); }
$values = [];
foreach($preview['changes']['attributes'] as $value) $values[preg_replace('/^.* › /u', '', $value['attribute'])] = $value;
$conditionTitle = $adapter->fetchOne('SELECT title FROM itematrcondition WHERE id = ?', [$p3Condition]);
$valueRow = static fn(string $title): array => array_intersect_key($values[$title] ?? [], array_flip(['sku', 'condition', 'old', 'new', 'note']));
checkImport($preview['changes']['count']['attributes'] === 4 && $adapter->writes === $writes && $p1State('P1 Volumenstrom') === $checked
	&& $valueRow('P1 Volumenstrom') === ['sku' => 'DEMO-1000', 'condition' => $conditionTitle, 'old' => '3.5 m3_h', 'new' => '3.6 m3_h', 'note' => 'checked']
	&& $valueRow('P1 Kältemittel') === ['sku' => 'DEMO-1000', 'condition' => '', 'old' => 'R290', 'new' => 'R32', 'note' => 'manual']
	&& $valueRow('P1 Leistung') === ['sku' => 'DEMO-1000', 'condition' => '', 'old' => '12.5 kW', 'new' => '12.8 kW', 'note' => 'source'] && $values['P1 Leistung']['attribute'] === 'P1 Leistung › P1 Leistung'
	&& $valueRow('P1 Anschluss') === ['sku' => 'DEMO-1000', 'condition' => '', 'old' => '1/4', 'new' => '3/8', 'note' => '']
	&& array_unique(array_column($values, 'sheet')) === [$preview['changes']['attributes'][0]['sheet']] && $preview['changes']['attributes'][0]['sheet'] !== '' && min(array_column($values, 'line')) > 1,
	'Changed attribute values in the preview: '.json_encode([$preview['changes']['count']['attributes'] ?? null, $preview['changes']['attributes'] ?? null, $adapter->writes - $writes], JSON_UNESCAPED_UNICODE));
// An unchanged file shows no changed values.
Zend_Registry::set('Client', ['id' => $tenant]);
try {
	$book = (new Items_Service_ProductArchive())->read(exportFile($tenant, 'full', 'csv')[1], [Items_Service_WorkbookImport::class, 'known']);
	$preview = (new Items_Service_WorkbookImport())->process($book, (new Items_Service_ExcelImport())->mapping($book));
} finally { Zend_Registry::set('Client', ['id' => 7]); }
checkImport($preview['changes']['count']['attributes'] === 0 && $preview['changes']['attributes'] === [], 'An unchanged file showed changed attribute values');
// The workbook names its profile in its document property; a workbook without it imports as before.
$parser = new Items_Service_ExcelImport();
checkImport($parser->read(exportFile($tenant, 'ai', 'xlsx')[1], 'xlsx')['profile'] === 'ai' && $parser->read(exportFile($tenant, 'full', 'xlsx')[1], 'xlsx')['profile'] === null
	&& $parser->read(dirname(__DIR__, 2).'/docs/product-data/templates/examples/product-data.xlsx', 'xlsx')['profile'] === null, 'Workbook profile read wrong');
$adapter->delete('itematr', ['clientid = ?' => $tenant, 'parentid = ?' => $p1Item, "title LIKE 'P1 %'", 'id NOT IN (?)' => $p1Attributes]);
$adapter->delete('itematr', ['id IN (?)' => $p1Attributes]);
$adapter->delete('itematrset', ['id = ?' => $p1Set]);
$adapter->delete('technicaldataset', ['id = ?' => $p3Dataset]);
$adapter->delete('itematrcondition', ['id = ?' => $p3Condition]);

// One key at two operating points (PIM-132 E-6): the full export names each point by key@revision without an instance,
// its own file imports without a write, a changed value at one point changes only that point, and a value without a
// condition takes the condition the file gives it. The AI profile names no point, the technical profile does.
$e6Conditions = [];
foreach(['e6_a7w35' => '7', 'e6_a2w35' => '2'] as $key => $air) {
	$adapter->insert('itematrcondition', ['clientid' => $tenant, 'conditionkey' => $key, 'revision' => 1, 'kind' => 'rating_point_air_water', 'title' => 'A'.$air.'/W35', 'parameters_json' => '{"mode":"heating","air_in":"'.$air.'","water_out":"35"}', 'created' => '2026-12-28 10:00:00', 'createdby' => 1]);
	$e6Conditions[$key] = (int)$adapter->lastInsertId();
}
$e6Values = [];
foreach([['E6 Heizleistung', 'e6_heating', 'e6_a7w35', '9'], ['E6 Heizleistung', 'e6_heating', 'e6_a2w35', '8'], ['E6 Kühlleistung', 'e6_cooling', null, '5']] as $index => [$title, $attrkey, $key, $value]) {
	$adapter->insert('itematr', ['parentid' => $p1Item, 'itemid' => $p1Item, 'atrsetid' => 0, 'sku' => 'DEMO-1000', 'title' => $title, 'value' => $value, 'attrkey' => $attrkey, 'datatype' => 'number', 'unitcode' => 'kW',
		'visibility' => 'public', 'conditionid' => $key === null ? null : $e6Conditions[$key], 'ordering' => 95 + $index, 'clientid' => $tenant]);
	$e6Values[] = (int)$adapter->lastInsertId();
}
$e6Rows = static fn(array $book): array => array_values(array_map(static fn($row) => [$row['condition'] ?? null, $row['instancekey'] ?? null, $row['value'] ?? null], array_filter($book['attributes']['rows'], static fn($row) => ($row['title'] ?? '') === 'E6 Heizleistung')));
$e6Points = static fn(): array => $adapter->fetchAll("SELECT a.attrkey, COALESCE(c.conditionkey, '') AS point, a.value FROM itematr a LEFT JOIN itematrcondition c ON c.id = a.conditionid WHERE a.clientid = ? AND a.parentid = ? AND a.attrkey LIKE 'e6\\_%' AND a.deleted = 0 ORDER BY a.attrkey, point", [$tenant, $p1Item]);
$e6Text = static fn(string $path): string => str_ends_with($path, '.jsonl') ? file_get_contents($path) : implode('', exportArchiveTexts($path));
[$plan, $path] = exportFile($tenant, 'full', 'xlsx');
checkImport($e6Rows(exportWorkbook($path)) === [['e6_a7w35@1', null, '9'], ['e6_a2w35@1', null, '8']], 'E-6 points in the full export: '.json_encode($e6Rows(exportWorkbook($path))));
foreach(Items_Service_ProductExport::FORMATS as $format) {
	$ai = $e6Text(exportFile($tenant, 'ai', $format)[1]); $technical = $e6Text(exportFile($tenant, 'technical', $format)[1]);
	checkImport(str_contains($ai, 'e6_cooling') && !str_contains($ai, 'e6_heating') && !str_contains($ai, 'e6_a7w35') && !str_contains($ai, 'e6_a2w35') && str_contains($technical, 'e6_a7w35@1') && str_contains($technical, 'e6_a2w35@1'), 'E-6 points in the '.$format.' AI or technical export');
}
$state = roundtripState($tenant); $writes = $adapter->writes;
$summary = exportImport($tenant, $path);
checkImport($summary['changedItems'] === 0 && $summary['newItems'] === 0 && $adapter->writes === $writes && roundtripState($tenant) === $state, 'E-6 export with two points did not import unchanged: '.json_encode($summary));
// The changed CSV archive of the same export: another value at A2/W35 and the cooling capacity at A7/W35.
[$archivePlan, $archivePath] = exportFile($tenant, 'full', 'csv');
copy($archivePath, $e6Changed = $work.'/e6-'.basename($archivePath));
$zip = new ZipArchive(); $zip->open($e6Changed);
$input = fopen('php://memory', 'w+'); fwrite($input, $zip->getFromName('attributes.csv')); rewind($input);
$output = fopen('php://memory', 'w+'); $columns = fgetcsv($input, null, ';', '"', ''); fputcsv($output, $columns, ';', '"', '');
$edited = [];
while(($record = fgetcsv($input, null, ';', '"', '')) !== false) {
	$row = array_combine($columns, $record);
	if($row['title'] === 'E6 Heizleistung' && $row['condition'] === 'e6_a2w35@1') { $row['value'] = '8.4'; $edited[] = 'value'; }
	if($row['title'] === 'E6 Kühlleistung') { $row['condition'] = 'e6_a7w35@1'; $edited[] = 'condition'; }
	fputcsv($output, array_values($row), ';', '"', '');
}
checkImport($edited === ['value', 'condition'], 'E-6 archive rows not found: '.json_encode($edited));
rewind($output); $zip->addFromString('attributes.csv', stream_get_contents($output)); $zip->close();
Zend_Registry::set('Client', ['id' => $tenant]);
$writes = $adapter->writes;
try {
	$book = (new Items_Service_ProductArchive())->read($e6Changed, [Items_Service_WorkbookImport::class, 'known']);
	$preview = (new Items_Service_WorkbookImport())->process($book, (new Items_Service_ExcelImport())->mapping($book));
} finally { Zend_Registry::set('Client', ['id' => 7]); }
$e6Changes = array_map(static fn($value) => [preg_replace('/^.* › /u', '', $value['attribute']), $value['condition'], $value['old'], $value['new']], $preview['changes']['attributes']);
checkImport($adapter->writes === $writes && $e6Changes === [['E6 Heizleistung', 'A2/W35', '8 kW', '8.4 kW'], ['E6 Kühlleistung', 'A7/W35', '', '']], 'E-6 changed values in the preview: '.json_encode($e6Changes, JSON_UNESCAPED_UNICODE));
$archiveImport($e6Changed);
// The changed point is a new row; the stored one stays as history, the other point keeps its row.
$e6History = $adapter->fetchRow('SELECT value, deleted, conditionid FROM itematr WHERE id = ?', [$e6Values[1]]);
checkImport($e6Points() === [['attrkey' => 'e6_cooling', 'point' => 'e6_a7w35', 'value' => '5'], ['attrkey' => 'e6_heating', 'point' => 'e6_a2w35', 'value' => '8.4'], ['attrkey' => 'e6_heating', 'point' => 'e6_a7w35', 'value' => '9']]
	&& (int)$adapter->fetchOne('SELECT deleted FROM itematr WHERE id = ?', [$e6Values[0]]) === 0 && $e6History == ['value' => '8', 'deleted' => 1, 'conditionid' => $e6Conditions['e6_a2w35']],
	'E-6 a changed point changed another: '.json_encode([$e6Points(), $e6History]));
$adapter->delete('itematr', ['clientid = ?' => $tenant, 'parentid = ?' => $p1Item, "attrkey LIKE 'e6\\_%'"]);
$adapter->delete('itematrcondition', ['id IN (?)' => array_values($e6Conditions)]);

// PIM-132 VM-114 and E-5 (K8 case 2f): the AI export leaves out exactly the values at reference conditions that are not
// released, as the website does, and names a released one by key@revision with the text the website shows. Other values
// of the same key follow their own rule: a value without a point beside an internal point (1), a released point beside a
// value without one (2) and beside an internal point (3). The unchanged AI file imports without a refusal and without a
// write in every mode, and the values left out keep their value, point and check.
$vmConditions = [];
foreach(['vm114_a7w35' => ['7', 1], 'vm114_a2w35' => ['2', 0]] as $key => [$air, $published]) {
	$adapter->insert('itematrcondition', ['clientid' => $tenant, 'conditionkey' => $key, 'revision' => 1, 'kind' => 'rating_point_air_water', 'title' => 'VM114 Punkt '.$air, 'basis' => 'VM114 Norm '.$air,
		'parameters_json' => '{"mode":"heating","air_in":"'.$air.'","water_out":"35","note":"VM114PARAM"}', 'published' => $published, 'created' => '2026-12-28 10:00:00', 'createdby' => 1]);
	$vmConditions[$key] = (int)$adapter->lastInsertId();
}
$vmValue = static function(int $item, string $sku, string $attrkey, ?int $conditionid, string $value, string $datatype = 'number') use($adapter, $tenant): int {
	$adapter->insert('itematr', ['parentid' => $item, 'itemid' => $item, 'atrsetid' => 0, 'sku' => $sku, 'title' => 'VM114 '.$attrkey, 'value' => $value, 'attrkey' => $attrkey, 'datatype' => $datatype, 'unitcode' => $datatype === 'number' ? 'kW' : null,
		'visibility' => 'public', 'conditionid' => $conditionid, 'origin' => 'document', 'reviewed' => '2026-12-28 11:00:00', 'reviewhash' => str_repeat('1', 64), 'ordering' => 120, 'clientid' => $tenant]);
	return (int)$adapter->lastInsertId();
};
$vmValues = [];
foreach([['vm114_mixed', null, '3.111'], ['vm114_mixed', 'vm114_a2w35', '4.222'], ['vm114_pubpair', null, '6.333'], ['vm114_pubpair', 'vm114_a7w35', '7.444'],
	['vm114_heating', 'vm114_a7w35', '9.555'], ['vm114_heating', 'vm114_a2w35', '8.666'], ['vm114_plain', null, '5.777']] as [$attrkey, $key, $value]) $vmValues[] = $vmValue($p1Item, 'DEMO-1000', $attrkey, $key === null ? null : $vmConditions[$key], $value);
// Never released: a condition of another tenant marked public, a removed one marked public, and the next revision of a
// released key, whose release counts per revision.
$adapter->insert('itematrcondition', ['clientid' => $excelTenant + 100, 'conditionkey' => 'vm114_foreign', 'revision' => 1, 'kind' => 'rating_point_air_water', 'title' => 'VM114FOREIGNTITLE', 'parameters_json' => '{}', 'published' => 1, 'created' => '2026-12-28 10:00:00', 'createdby' => 1]);
$vmForeign = (int)$adapter->lastInsertId();
$vmCounter = [];
foreach([['vm114_deleted', 1, 1, 1], ['vm114_rev', 1, 1, 0], ['vm114_rev', 2, 0, 0]] as [$key, $revision, $published, $deleted]) {
	$adapter->insert('itematrcondition', ['clientid' => $tenant, 'conditionkey' => $key, 'revision' => $revision, 'kind' => 'rating_point_air_water', 'title' => 'VM114 '.$key.' '.$revision, 'parameters_json' => '{}', 'published' => $published, 'deleted' => $deleted, 'created' => '2026-12-28 10:00:00', 'createdby' => 1]);
	$vmCounter[$key.'@'.$revision] = (int)$adapter->lastInsertId();
}
$adapter->insert('item', ['catid' => 0, 'shopid' => 0, 'sku' => 'VM114-COUNTER', 'title' => 'VM114 Gegenfälle', 'clientid' => $tenant]);
$vmCounterItem = (int)$adapter->lastInsertId();
foreach([['vm114_foreignkey', $vmForeign, 'VM114FOREIGNVALUE'], ['vm114_deletedkey', $vmCounter['vm114_deleted@1'], 'VM114DELETEDVALUE'], ['vm114_oldkey', $vmCounter['vm114_rev@1'], 'VM114REV1VALUE'], ['vm114_newkey', $vmCounter['vm114_rev@2'], 'VM114REV2VALUE']] as [$attrkey, $conditionid, $value]) {
	$vmValues[] = $vmValue($vmCounterItem, 'VM114-COUNTER', $attrkey, $conditionid, $value, 'text');
}
$vmRead = static fn(array $ids): array => $adapter->fetchAll('SELECT id, value, conditionid, visibility, origin, reviewed, reviewhash, deleted FROM itematr WHERE '.$adapter->quoteInto('id IN (?)', $ids).' ORDER BY id');
$vmBefore = $vmRead($vmValues);
checkImport(count($vmBefore) === count($vmValues), 'VM-114 values not read back');
$vmShown = ['3.111', '6.333', '7.444', '9.555', '5.777', 'vm114_a7w35@1', 'VM114 Punkt 7 (VM114 Norm 7)', 'VM114REV1VALUE', 'vm114_rev@1', 'VM114 vm114_rev 1'];
$vmHidden = ['4.222', '8.666', 'vm114_a2w35', 'VM114 Punkt 2', 'VM114 Norm 2', 'VM114PARAM', 'VM114FOREIGN', 'vm114_foreign@', 'VM114DELETEDVALUE', 'vm114_deleted', 'VM114REV2VALUE', 'vm114_rev@2', 'VM114 vm114_rev 2', 'VM114 vm114_deleted 1'];
$vmCheck = static function(array $shown, array $hidden, string $case) use($tenant, $e6Text): void {
	foreach(Items_Service_ProductExport::FORMATS as $format) {
		$ai = $e6Text(exportFile($tenant, 'ai', $format)[1]);
		$missing = array_values(array_filter($shown, static fn($marker) => !str_contains($ai, $marker)));
		$named = array_values(array_filter($hidden, static fn($marker) => str_contains($ai, $marker)));
		checkImport(!$missing && !$named, $case.' '.$format.' AI export: '.json_encode(['missing' => $missing, 'named' => $named]));
	}
};
$vmCheck($vmShown, $vmHidden, 'VM-114/E-5');
// Taking the release back hides the values at the point at once.
$adapter->update('itematrcondition', ['published' => 0], ['id = ?' => $vmConditions['vm114_a7w35']]);
$vmCheck(['3.111', '6.333', '5.777'], ['7.444', '9.555', 'vm114_a7w35', 'VM114 Punkt 7'], 'E-5 release taken back');
// The file of that moment adds and replaces nothing at the point, and its values stay as they were.
foreach([[], ['attributes' => 'replace']] as $modes) {
	$file = exportFile($tenant, 'ai', 'xlsx')[1];
	$state = roundtripState($tenant); $writes = $adapter->writes;
	$summary = exportImport($tenant, $file, true, $modes);
	checkImport($summary['changedItems'] === 0 && $summary['removedAttributes'] === 0 && $adapter->writes === $writes && roundtripState($tenant) === $state && $vmRead($vmValues) === $vmBefore,
		'E-5 AI file with the release taken back changed values: '.json_encode([$modes, $summary, $adapter->writes - $writes]));
}
$adapter->update('itematrcondition', ['published' => 1], ['id = ?' => $vmConditions['vm114_a7w35']]);
// A row that does not carry the release read counts as not released, wherever it comes from.
checkImport(Items_Service_ProductProfiles::aiOmitted([['id' => 1, 'conditionid' => 5], ['id' => 2, 'conditionid' => null], ['id' => 3, 'conditionid' => 5, Items_Service_AttributeVisibility::CONDITION_FIELD => 1], ['id' => 4, 'conditionid' => 5, Items_Service_AttributeVisibility::CONDITION_FIELD => 0]]) === [1 => true, 4 => true]
	&& !Items_Service_AttributeVisibility::visible('ai', ['title' => 'VM114', 'visibility' => 'public', 'conditionid' => 5]), 'A value at a reference condition without its release read was not left out');
$state = roundtripState($tenant); $writes = $adapter->writes;
$summary = exportImport($tenant, exportFile($tenant, 'ai', 'xlsx')[1]);
try { $archiveImport(exportFile($tenant, 'ai', 'csv')[1]); $refused = []; }
catch(Items_Service_ImportValidation $e) { $refused = array_map(static fn($error) => $error['field'].':'.$error['reason'], $e->report()['errors']); }
checkImport($summary['changedItems'] === 0 && $summary['newItems'] === 0 && $refused === [] && $adapter->writes === $writes && roundtripState($tenant) === $state && $vmRead($vmValues) === $vmBefore,
	'VM-114/E-5 AI file with operating points did not import unchanged: '.json_encode([$summary, $refused, $adapter->writes - $writes]));
// A row that moves a released value to an internal point is refused at that row and writes nothing.
$file = exportFile($tenant, 'ai', 'csv')[1];
$writes = $adapter->writes; $forged = [];
try {
	$archiveImport($file, static function(string $name, string $content): string {
		if($name === 'manifest.json') return $content;
		$lines = explode("\n", $content);
		$found = 0;
		foreach($lines as &$line) if(str_contains($line, ';7.444;')) { $line = str_replace('vm114_a7w35@1', 'vm114_a2w35@1', $line, $count); $found += $count; }
		if($found !== 1) throw new RuntimeException('Released point row found '.$found.' times');
		return implode("\n", $lines);
	});
} catch(Items_Service_ImportValidation $e) { $forged = array_values(array_unique(array_column($e->report()['errors'], 'reason'))); }
checkImport($forged === ['attribute_ai_omitted'] && $adapter->writes === $writes && $vmRead($vmValues) === $vmBefore, 'AI row at an internal point: '.json_encode($forged));
// A changed value without a point beside an internal one changes only that value.
$archiveImport(exportFile($tenant, 'ai', 'csv')[1], $aiEdit('3.111', '3.5'));
$mixed = $adapter->fetchAll("SELECT value, conditionid FROM itematr WHERE clientid = ? AND parentid = ? AND attrkey = 'vm114_mixed' AND deleted = 0 ORDER BY value", [$tenant, $p1Item]);
$others = static fn(array $rows): array => array_values(array_filter($rows, static fn($row) => (int)$row['id'] !== $vmValues[0]));
checkImport($mixed === [['value' => '3.5', 'conditionid' => null], ['value' => '4.222', 'conditionid' => (string)$vmConditions['vm114_a2w35']]] && $others($vmRead($vmValues)) === $others($vmBefore),
	'Changed value without a point beside an internal one: '.json_encode($mixed));
// Replacing and emptying attribute lists from the AI file keep the values it leaves out, also for an item whose only value
// is left out, so that the file lists no attribute of it and the import empties its list.
$adapter->insert('item', ['catid' => 0, 'shopid' => 0, 'sku' => 'VM114-ONLY', 'title' => 'VM114 nur Punkt', 'clientid' => $tenant]);
$vmOnly = (int)$adapter->lastInsertId();
$vmValues[] = $vmValue($vmOnly, 'VM114-ONLY', 'vm114_heating', $vmConditions['vm114_a2w35'], '7');
$vmIds = array_map('intval', $adapter->fetchCol("SELECT id FROM itematr WHERE clientid = ? AND attrkey LIKE 'vm114\\_%' AND deleted = 0", [$tenant]));
$vmBefore = $vmRead($vmIds);
$state = roundtripState($tenant);
foreach(['replace', 'clear'] as $mode) {
	$file = exportFile($tenant, 'ai', 'xlsx')[1];
	$writes = $adapter->writes;
	$summary = exportImport($tenant, $file, true, ['attributes' => $mode]);
	checkImport($vmRead($vmIds) === $vmBefore && $summary['removedAttributes'] === 0 && $summary['movedAttributes'] === 0 && $adapter->writes === $writes && roundtripState($tenant) === $state,
		'VM-114/E-5 '.$mode.' from the AI file changed a value it leaves out: '.json_encode([$summary['removedAttributes'], $summary['movedAttributes'], $adapter->writes - $writes, $vmRead($vmIds)]));
}
$adapter->delete('itematr', ['clientid = ?' => $tenant, "attrkey LIKE 'vm114\\_%'"]);
$adapter->delete('itematrcondition', ['id IN (?)' => [...array_values($vmConditions), ...array_values($vmCounter), $vmForeign]]);
$adapter->delete('item', ['id IN (?)' => [$vmOnly, $vmCounterItem]]);
// An unchanged number DEWAWI wrote comes back unchanged in every format and profile, also where its notation reads two
// ways as new input (PIM-132 VM-123): no refusal and no write. A changed value is read as entered: 1.250 is refused,
// 41,75 is 41.75.
$vm123 = [];
foreach([['vm123_a', '3.111'], ['vm123_b', '1.250'], ['vm123_c', '41.5']] as $index => [$key, $value]) {
	$adapter->insert('itematr', ['parentid' => $p1Item, 'itemid' => $p1Item, 'atrsetid' => 0, 'sku' => 'DEMO-1000', 'title' => 'VM123 '.$key, 'value' => $value, 'attrkey' => $key, 'datatype' => 'number', 'unitcode' => 'kW',
		'visibility' => 'public', 'ordering' => 130 + $index, 'clientid' => $tenant]);
	$vm123[] = (int)$adapter->lastInsertId();
}
foreach(['ai', 'technical', 'full'] as $profile) {
	$state = roundtripState($tenant); $writes = $adapter->writes;
	$summary = exportImport($tenant, exportFile($tenant, $profile, 'xlsx')[1]);
	$archiveImport(exportFile($tenant, $profile, 'csv')[1]);
	checkImport($summary['changedItems'] === 0 && $adapter->writes === $writes && roundtripState($tenant) === $state, 'VM-123 '.$profile.' export with 3.111 and 1.250 did not import unchanged: writes '.($adapter->writes - $writes));
}
$refused = []; $writes = $adapter->writes;
try { $archiveImport(exportFile($tenant, 'ai', 'csv')[1], $aiEdit('41.5', '1.250')); } catch(Items_Service_ImportValidation $e) { $refused = array_values(array_unique(array_column($e->report()['errors'], 'reason'))); }
checkImport($refused === ['attribute_number_ambiguous'] && $adapter->writes === $writes, 'VM-123 a changed value 1.250 was not refused: '.json_encode($refused));
$archiveImport(exportFile($tenant, 'ai', 'csv')[1], $aiEdit('41.5', '41,75'));
checkImport($adapter->fetchOne("SELECT value FROM itematr WHERE clientid = ? AND parentid = ? AND attrkey = 'vm123_c' AND deleted = 0", [$tenant, $p1Item]) === '41.75', 'VM-123 a changed value 41,75 was not read as 41.75');
$adapter->delete('itematr', ['clientid = ?' => $tenant, "attrkey LIKE 'vm123\\_%'"]);

// Internal product data never reaches the AI or technical export (KO, PIM-131 completion): every internal field gets a marker
// of its own, also with the rights to view purchase prices and contacts. The full export carries each marker, so each one is
// written; no file of the AI or technical profile, in any format, holds one.
$leakItems = $adapter->fetchPairs("SELECT sku, id FROM item WHERE clientid = ? AND sku IN ('DEMO-1000', 'DEMO-1001')", [$tenant]);
$leakItem = (int)$leakItems['DEMO-1000'];
$leakBefore = $adapter->fetchRow('SELECT notes, info, cost, margin, producerid, techgroupid FROM item WHERE id = ?', [$leakItem]);
$ownClient = !$adapter->fetchOne('SELECT id FROM client WHERE id = ?', [$tenant]);
if($ownClient) $adapter->insert('client', ['id' => $tenant]);
$leakContacts = [];
foreach(['3100' => 'LEAKSUPPLIER', '3200' => 'LEAKPRODUCER'] as $number => $name) {
	$adapter->insert('contact', ['catid' => 0, 'contactid' => $number, 'name1' => $name, 'clientid' => $tenant]);
	$leakContacts[$number] = (int)$adapter->lastInsertId();
}
$adapter->update('item', ['notes' => 'LEAKNOTES', 'info' => 'LEAKINFO', 'cost' => '4711.1234', 'margin' => '4712.1234', 'producerid' => $leakContacts['3200']], ['id = ?' => $leakItem]);
$adapter->insert('itemsupplier', ['clientid' => $tenant, 'itemid' => $leakItem, 'contactid' => $leakContacts['3100'], 'suppliersku' => 'LEAKSUPPLIERSKU', 'cost' => '4715.1234', 'currency' => 'EUR', 'notes' => 'LEAKSUPPLIERNOTES', 'created' => '2027-01-01 08:00:00']);
$adapter->insert('supplierterms', ['clientid' => $tenant, 'contactid' => $leakContacts['3100'], 'type' => 'discount', 'value' => '4714.1234', 'notes' => 'LEAKTERMSNOTES', 'created' => '2027-01-01 08:00:00']);
$adapter->insert('pricelist', ['id' => 90, 'clientid' => $tenant, 'title' => 'Liste 90', 'pricedate' => '2027-01-01', 'currency' => 'EUR', 'priceunit' => 1, 'sha256' => str_repeat('9', 64), 'state' => 'active', 'created' => '2027-01-01 08:00:00']);
$adapter->insert('itemprice', ['clientid' => $tenant, 'itemid' => $leakItem, 'type' => 'listprice', 'amount' => '4713.1234', 'currency' => 'EUR', 'priceunit' => 1, 'validfrom' => '2027-01-01', 'pricelistid' => 90, 'created' => '2027-01-01 08:00:00']);
$adapter->insert('itemrelation', ['clientid' => $tenant, 'itemid' => (int)$leakItems['DEMO-1001'], 'relateditemid' => $leakItem, 'type' => 'sparepart', 'note' => 'LEAKRELATIONNOTE', 'ordering' => 9, 'created' => '2027-01-01 08:00:00']);
$adapter->insert('itematrset', ['parentid' => $leakItem, 'title' => 'Intern', 'ordering' => 95, 'clientid' => $tenant, 'visibility' => 'internal']);
$leakSet = (int)$adapter->lastInsertId();
$leakAttributes = [];
// Internal by level, by group, by the title and by the key of the technical selection whatever their level, a documents
// level, and the price condition of a public attribute.
foreach([[0, 'Leck Stufe', 'LEAKATTRLEVEL', null, 'internal', null], [$leakSet, 'Leck Gruppe', 'LEAKATTRSET', null, null, null], [0, Items_Service_BergcoldAttributes::INTERNAL_TITLES[0], 'LEAKATTRTITLE', null, 'public', null],
	[0, 'Leck Verfahren', 'LEAKATTRKEY', Items_Service_BergcoldAttributes::INTERNAL_KEYS[0], 'public', null], [0, 'Leck Unterlagen', 'LEAKATTRDOCS', null, 'documents', null], [0, 'Leck Preis', 'LEAKCONDVALUE', null, 'public', '4716.1234']] as $index => [$set, $title, $value, $key, $level, $rule]) {
	$adapter->insert('itematr', ['parentid' => $leakItem, 'itemid' => $leakItem, 'atrsetid' => $set, 'sku' => 'DEMO-1000', 'title' => $title, 'value' => $value, 'attrkey' => $key, 'visibility' => $level, 'priceruleamount' => $rule, 'ordering' => 95 + $index, 'clientid' => $tenant]);
	$leakAttributes[] = (int)$adapter->lastInsertId();
}
// Translated meta texts reach the full profile, never the AI or technical one. A text for one website only and another
// tenant's translation reach no file at all.
$leakMaster = (new Items_Service_ItemText($tenant, $adapter))->master();
if($leakMaster === null) { $adapter->insert('language', ['code' => 'de_DE', 'name' => 'Deutsch', 'ordering' => 1, 'clientid' => $tenant]); $leakLanguage = (int)$adapter->lastInsertId(); }
$adapter->insert('shop', ['title' => 'Website en_US', 'url' => '', 'language' => 'en_US', 'clientid' => $tenant]);
$leakShop = (int)$adapter->lastInsertId();
$leakForeign = (int)$adapter->fetchOne("SELECT id FROM item WHERE sku = 'FOREIGN-EXPORT'");
foreach([[$tenant, $leakItem, 0, ['metatitle' => 'LEAKMETATITLE', 'metadescription' => 'LEAKMETADESCRIPTION']], [$tenant, $leakItem, $leakShop, ['shoptitle' => 'LEAKSHOPTEXT']], [$excelTenant + 100, $leakForeign, 0, ['shoptitle' => 'LEAKFOREIGNTEXT']]] as [$client, $item, $shop, $texts]) {
	$adapter->insert('itemtext', ['clientid' => $client, 'itemid' => $item, 'language' => 'en_US', 'shopid' => $shop, 'created' => '2027-01-01 08:00:00'] + $texts);
}
$absent = ['LEAKSHOPTEXT', 'LEAKFOREIGNTEXT'];
// The source data set and the check of a public value reach the full profile only, its reference condition the full and
// technical profiles, never the AI one.
// The value under it (LEAKCONDVALUE) reaches the AI export neither (PIM-132 VM-114), nor do the title, kind and parameters
// of the condition reach the AI or technical one.
$conditionMarkers = ['LEAKCONDTITLE', 'LEAKCONDPARAM', 'rating_point_air_water'];
// A released condition (PIM-132 E-5) brings its value into the AI export with key@revision and the text the website shows
// (title and basis); its kind and parameters never leave, and the exchange files name neither title nor basis.
$publishedMarkers = ['LEAKPUBTITLE', 'LEAKPUBBASIS'];
$adapter->insert('itematrcondition', ['clientid' => $tenant, 'conditionkey' => 'LEAKPUBCOND', 'revision' => 1, 'kind' => 'rating_point_air_water', 'title' => 'LEAKPUBTITLE', 'basis' => 'LEAKPUBBASIS', 'parameters_json' => '{"mode":"cooling","air_in":"35","water_out":"7","note":"LEAKPUBPARAM"}', 'published' => 1, 'created' => '2026-12-29 10:00:00', 'createdby' => 1]);
$leakPublished = (int)$adapter->lastInsertId();
$adapter->insert('itematr', ['parentid' => $leakItem, 'itemid' => $leakItem, 'atrsetid' => 0, 'sku' => 'DEMO-1000', 'title' => 'Leck veröffentlicht', 'value' => 'LEAKPUBVALUE', 'attrkey' => 'leakpubkey', 'visibility' => 'public', 'conditionid' => $leakPublished, 'ordering' => 110, 'clientid' => $tenant]);
$leakPublishedValue = (int)$adapter->lastInsertId();
$adapter->insert('itematrcondition', ['clientid' => $tenant, 'conditionkey' => 'LEAKCONDITION', 'revision' => 1, 'kind' => 'rating_point_air_water', 'title' => 'LEAKCONDTITLE', 'parameters_json' => '{"mode":"cooling","air_in":"35","water_out":"7","note":"LEAKCONDPARAM"}', 'created' => '2026-12-26 10:00:00', 'createdby' => 1]);
$leakCondition = (int)$adapter->lastInsertId();
$adapter->insert('technicaldataset', ['clientid' => $tenant, 'dataset_key' => 'LEAKDATASET', 'revision' => 1, 'dataset_type' => 'compressor', 'schema_version' => 1, 'source_json' => '{}', 'payload_json' => '{}', 'payload_sha256' => str_repeat('a', 64), 'status' => 'approved', 'created' => '2026-12-26 10:00:00', 'createdby' => 1]);
$leakDataset = (int)$adapter->lastInsertId();
$adapter->update('itematr', ['conditionid' => $leakCondition, 'sourcedatasetid' => $leakDataset, 'origin' => 'document', 'reviewed' => '2031-03-04 05:06:00', 'reviewhash' => str_repeat('0', 64)], ['id = ?' => end($leakAttributes)]);
// The technical group of an item and the attribute templates of the group reach the full profile only.
$adapter->insert('category', ['parentid' => 0, 'shopid' => 0, 'type' => 'technical', 'title' => 'LEAKGROUP', 'clientid' => $tenant]);
$leakGroup = (int)$adapter->lastInsertId();
$adapter->update('item', ['techgroupid' => $leakGroup], ['id = ?' => $leakItem]);
$adapter->insert('itematrtemplate', ['clientid' => $tenant, 'categoryid' => $leakGroup, 'title' => 'LEAKGROUP', 'created' => '2026-12-26 10:00:00', 'createdby' => 11]);
$leakTemplate = (int)$adapter->lastInsertId();
$adapter->insert('itematrtemplateline', ['clientid' => $tenant, 'templateid' => $leakTemplate, 'attrkey' => 'leakkey', 'settitle' => 'LEAKTEMPLATESET', 'title' => 'LEAKTEMPLATELINE', 'datatype' => 'enum', 'allowed_json' => '{"leakcode":"LEAKCHOICE"}', 'created' => '2026-12-26 10:00:00', 'createdby' => 11]);
// A public line of the same template reaches the gaps of the AI export (PIM-132 K6), the internal one and the names never.
$adapter->insert('itematrtemplateline', ['clientid' => $tenant, 'templateid' => $leakTemplate, 'attrkey' => 'leakpublic', 'settitle' => 'Technik', 'title' => 'Öffentliche Lücke', 'datatype' => 'enum', 'allowed_json' => '{"leakpubliccode":"LEAKPUBLICLABEL"}', 'visibility' => 'public', 'ordering' => 1, 'created' => '2026-12-26 10:00:00', 'createdby' => 11]);
$markers = ['LEAKGROUP', 'LEAKTEMPLATESET', 'LEAKTEMPLATELINE', 'LEAKCHOICE', 'LEAKDATASET', '2031-03-04 05:06', 'LEAKMETATITLE', 'LEAKMETADESCRIPTION', 'LEAKNOTES', 'LEAKINFO', 'LEAKPRODUCER', 'LEAKSUPPLIER', 'LEAKSUPPLIERSKU', 'LEAKSUPPLIERNOTES', 'LEAKTERMSNOTES', 'LEAKRELATIONNOTE', 'LEAKATTRLEVEL', 'LEAKATTRSET', 'LEAKATTRTITLE', 'LEAKATTRKEY', 'LEAKATTRDOCS', '4711.1234', '4712.1234', '4713.1234', '4714.1234', '4715.1234', '4716.1234'];
// Every text of a file: the entries of a workbook or CSV archive, or the JSON Lines as they are.
$leakText = static function(string $path): string {
	if(str_ends_with($path, '.jsonl')) return file_get_contents($path);
	$zip = new ZipArchive(); $zip->open($path, ZipArchive::RDONLY);
	for($text = '', $i = 0; $i < $zip->numFiles; $i++) $text .= $zip->getFromIndex($i);
	$zip->close();
	return $text;
};
$permissionBefore = $adapter->fetchOne('SELECT contacts FROM permission WHERE userid = 11');
$adapter->update('permission', ['contacts' => json_encode(['contact' => ['view']])], 'userid = 11');
$leakPermission = $adapter->fetchOne('SELECT items FROM permission WHERE userid = 11');
$adapter->update('permission', ['items' => json_encode(['technicaldataset' => ['view']] + json_decode($leakPermission, true))], 'userid = 11');
Zend_Registry::set('Client', ['id' => $tenant]);
try {
	$full = $leakText(exportFile($tenant, 'full', 'xlsx')[1]);
	checkImport(!array_filter($markers, static fn($marker) => !str_contains($full, $marker)), 'Full export misses internal markers: '.json_encode(array_values(array_filter($markers, static fn($marker) => !str_contains($full, $marker)))));
	checkImport(!array_filter($absent, static fn($marker) => str_contains($full, $marker)), 'Full export holds a text of one website or another tenant');
	checkImport(str_contains($full, 'LEAKCONDITION@1') && str_contains($leakText(exportFile($tenant, 'technical', 'csv')[1]), 'LEAKCONDITION@1') && str_contains($full, 'LEAKCONDVALUE') && str_contains($leakText(exportFile($tenant, 'technical', 'csv')[1]), 'LEAKCONDVALUE'), 'Full or technical export misses the reference condition or its value');
	foreach(['ai', 'technical'] as $profile) foreach(Items_Service_ProductExport::FORMATS as $format) {
		$text = $leakText(exportFile($tenant, $profile, $format)[1]);
		// The label of a public choice stays out until PIM-132 P3b; the gaps name only its code.
		checkImport(!array_filter([...$markers, ...$absent, 'LEAKPUBLICLABEL', ...$conditionMarkers, 'LEAKPUBPARAM', ...($profile === 'ai' ? ['LEAKCONDITION', 'LEAKCONDVALUE'] : $publishedMarkers)], static fn($marker) => str_contains($text, $marker)) && str_contains($text, 'DEMO-1000')
			&& str_contains($text, 'LEAKPUBVALUE') && str_contains($text, 'LEAKPUBCOND@1') && str_contains($text, 'LEAKPUBTITLE (LEAKPUBBASIS)') === ($profile === 'ai') && str_contains($text, 'leakpublic') === ($profile === 'ai') && str_contains($text, 'leakpubliccode') === ($profile === 'ai'), $profile.' '.$format.' export holds internal data: '.json_encode(array_values(array_filter([...$markers, ...$absent, 'LEAKPUBLICLABEL', ...$conditionMarkers, ...($profile === 'ai' ? ['LEAKCONDITION', 'LEAKCONDVALUE'] : [])], static fn($marker) => str_contains($text, $marker)))));
	}
	// The other exchange files keep the value at its internal point like the technical one (PIM-132 E-5, channel exchange)
	// and never name the condition itself.
	foreach(['general', 'prices'] as $profile) foreach(Items_Service_ProductExport::FORMATS as $format) {
		$text = $leakText(exportFile($tenant, $profile, $format)[1]);
		checkImport(!array_filter([...$conditionMarkers, ...$publishedMarkers, 'LEAKPUBPARAM'], static fn($marker) => str_contains($text, $marker)), $profile.' '.$format.' export names a reference condition');
	}
	$general = $leakText(exportFile($tenant, 'general', 'csv')[1]);
	checkImport(str_contains($general, 'LEAKCONDVALUE') && str_contains($general, 'LEAKPUBVALUE'), 'General export lost a value at an internal or a released point');
} finally { Zend_Registry::set('Client', ['id' => 7]); }
$adapter->update('permission', ['contacts' => $permissionBefore, 'items' => $leakPermission], 'userid = 11');
$adapter->delete('itematr', ['id IN (?)' => [...$leakAttributes, $leakPublishedValue]]);
$adapter->delete('technicaldataset', ['id = ?' => $leakDataset]);
$adapter->delete('itematrcondition', ['id IN (?)' => [$leakCondition, $leakPublished]]);
$adapter->delete('itematrset', ['id = ?' => $leakSet]);
$adapter->delete('itemrelation', ['clientid = ?' => $tenant, 'note = ?' => 'LEAKRELATIONNOTE']);
$adapter->delete('itemprice', ['pricelistid = ?' => 90]);
$adapter->delete('pricelist', ['id = ?' => 90]);
$adapter->delete('supplierterms', ['clientid = ?' => $tenant]);
$adapter->delete('itemsupplier', ['clientid = ?' => $tenant]);
$adapter->update('item', $leakBefore, ['id = ?' => $leakItem]);
$adapter->delete('itematrtemplateline', ['templateid = ?' => $leakTemplate]);
$adapter->delete('itematrtemplate', ['id = ?' => $leakTemplate]);
$adapter->delete('category', ['id = ?' => $leakGroup]);
$adapter->delete('contact', ['id IN (?)' => array_values($leakContacts)]);
$adapter->delete('itemtext', ['itemid IN (?)' => [$leakItem, $leakForeign]]);
$adapter->delete('shop', ['id = ?' => $leakShop]);
if(isset($leakLanguage)) $adapter->delete('language', ['id = ?' => $leakLanguage]);
if($ownClient) $adapter->delete('client', ['id = ?' => $tenant]);

// PD-02 P4: the technical group of an item leaves the full profile as the path of a live technical group of the tenant,
// never as its ID; a removed, retyped or ambiguous group leaves the cell empty. The read-only sheet „Merkmalsvorlagen"
// (templates.csv, named under "readonly" in the manifest) lists the template lines of the exported items' groups once,
// in template and line order, with the stored codes and labels of a choice; JSON Lines and other profiles have none.
// Re-imported, the own workbook and archive change nothing.
$groupSkus = $adapter->fetchPairs("SELECT sku, id FROM item WHERE clientid = ? AND sku IN ('DEMO-1000', 'DEMO-1001', '000123', '000123-V')", [$tenant]);
$groupIds = [];
foreach([['root', 0, 'technical', 'TG Kälte', 0], ['group', 'root', 'technical', 'TG Verdichter', 0], ['gone', 0, 'technical', 'TG Alt', 1], ['twice', 0, 'technical', 'TG Doppelt', 0], ['twin', 0, 'technical', 'TG Doppelt', 0], ['other', 'root', 'technical', 'TG Pumpe', 0]] as [$name, $parent, $type, $title, $deleted]) {
	$adapter->insert('category', ['parentid' => $parent === 0 ? 0 : $groupIds[$parent], 'shopid' => 0, 'type' => $type, 'title' => $title, 'clientid' => $tenant, 'deleted' => $deleted]);
	$groupIds[$name] = (int)$adapter->lastInsertId();
}
foreach(['DEMO-1000' => 'group', 'DEMO-1001' => 'twice', '000123' => 'other', '000123-V' => 'gone'] as $sku => $name) $adapter->update('item', ['techgroupid' => $groupIds[$name]], ['id = ?' => (int)$groupSkus[$sku]]);
$templateIds = [];
foreach(['group' => 2, 'root' => 0, 'twice' => 0, 'gone' => 0, 'other' => 1] as $name => $ordering) {
	$adapter->insert('itematrtemplate', ['clientid' => $tenant, 'categoryid' => $groupIds[$name], 'title' => 'Vorlage '.$name, 'ordering' => $ordering, 'created' => '2026-12-26 10:00:00', 'createdby' => 11]);
	$templateIds[$name] = (int)$adapter->lastInsertId();
}
foreach([['group', 'refrigerant', 'Technik', 'Kältemittel', 'enum', '{"r290":"R290","r744":"CO2"}', null, 'public', 0, 1, 1, null, 2, 0], ['group', 'power', 'Technik', 'Leistung', 'number', null, 'kW', 'internal', 1, 0, 0, 'rating_point_air_water', 1, 0],
	['group', 'removed', 'Technik', 'Entfernt', 'text', null, null, 'internal', 0, 0, 0, null, 0, 1], ['group', 'note', 'Allgemein', 'Hinweis', 'text', '{"x":"Y"}', null, 'documents', 0, 0, 0, null, 3, 0],
	['root', 'rootkey', 'Technik', 'Wurzel', 'text', null, null, 'internal', 0, 0, 0, null, 0, 0], ['twice', 'twicekey', 'Technik', 'Doppelt', 'text', null, null, 'internal', 0, 0, 0, null, 0, 0],
	['gone', 'gonekey', 'Technik', 'Alt', 'text', null, null, 'internal', 0, 0, 0, null, 0, 0], ['other', 'otherkey', 'Technik', 'Pumpe', 'boolean', null, null, 'public', 0, 0, 0, null, 0, 0]] as [$name, $key, $set, $title, $type, $allowed, $unit, $level, $multi, $filter, $compare, $kind, $ordering, $deleted]) {
	$adapter->insert('itematrtemplateline', ['clientid' => $tenant, 'templateid' => $templateIds[$name], 'attrkey' => $key, 'settitle' => $set, 'title' => $title, 'datatype' => $type, 'allowed_json' => $allowed, 'unitcode' => $unit, 'visibility' => $level,
		'multivalue' => $multi, 'filterable' => $filter, 'comparable' => $compare, 'conditionkind' => $kind, 'ordering' => $ordering, 'deleted' => $deleted, 'created' => '2026-12-26 10:00:00', 'createdby' => 11]);
}
// Another tenant's template of a group with the same title stays out.
$adapter->insert('category', ['parentid' => 0, 'shopid' => 0, 'type' => 'technical', 'title' => 'TG Verdichter', 'clientid' => $excelTenant]);
$foreignGroup = (int)$adapter->lastInsertId();
$adapter->insert('itematrtemplate', ['clientid' => $excelTenant, 'categoryid' => $foreignGroup, 'title' => 'Fremd', 'created' => '2026-12-26 10:00:00', 'createdby' => 11]);
$foreignTemplate = (int)$adapter->lastInsertId();
$adapter->insert('itematrtemplateline', ['clientid' => $excelTenant, 'templateid' => $foreignTemplate, 'attrkey' => 'foreignkey', 'settitle' => 'Technik', 'title' => 'FREMDVORLAGE', 'datatype' => 'text', 'created' => '2026-12-26 10:00:00', 'createdby' => 11]);
$templateRows = [
	['technicalgroup' => 'TG Kälte > TG Pumpe', 'settitle' => 'Technik', 'title' => 'Pumpe', 'attrkey' => 'otherkey', 'datatype' => 'boolean', 'visibility' => 'public', 'multivalue' => '0', 'filterable' => '0', 'comparable' => '0'],
	['technicalgroup' => 'TG Kälte > TG Verdichter', 'settitle' => 'Technik', 'title' => 'Leistung', 'attrkey' => 'power', 'datatype' => 'number', 'unitcode' => 'kW', 'visibility' => 'internal', 'multivalue' => '1', 'filterable' => '0', 'comparable' => '0', 'conditionkind' => 'rating_point_air_water'],
	['technicalgroup' => 'TG Kälte > TG Verdichter', 'settitle' => 'Technik', 'title' => 'Kältemittel', 'attrkey' => 'refrigerant', 'datatype' => 'enum', 'choices' => '{"r290":"R290","r744":"CO2"}', 'visibility' => 'public', 'multivalue' => '0', 'filterable' => '1', 'comparable' => '1'],
	['technicalgroup' => 'TG Kälte > TG Verdichter', 'settitle' => 'Allgemein', 'title' => 'Hinweis', 'attrkey' => 'note', 'datatype' => 'text', 'visibility' => 'documents', 'multivalue' => '0', 'filterable' => '0', 'comparable' => '0']];
$sheetRows = static function(string $path, string $title = Items_Service_ProductArchive::READ_ONLY['templates']): array {
	$reader = new PhpOffice\PhpSpreadsheet\Reader\Xlsx();
	$reader->setReadDataOnly(true);
	$spreadsheet = $reader->load($path);
	$sheet = $spreadsheet->getSheetByName($title);
	$rows = $sheet ? $sheet->toArray(null, false, false) : null;
	$spreadsheet->disconnectWorksheets();
	if($rows === null) return [null, null];
	$columns = array_shift($rows);
	return [$columns, array_map(static fn($row) => array_filter(array_combine($columns, array_map(static fn($value) => (string)$value, $row)), static fn($value) => $value !== ''), $rows)];
};
$groupColumn = static fn(array $rows): array => array_map(static fn($row) => $row['technicalgroup'] ?? '', array_column($rows, null, 'sku'));
Zend_Registry::set('Client', ['id' => $tenant]);
try {
	[$plan, $path] = exportFile($tenant, 'full', 'xlsx');
	$book = exportWorkbook($path);
	[$columns, $rows] = $sheetRows($path);
	$groups = $groupColumn($book['items']['rows']);
	checkImport(array_keys($plan['sheets'])[count($plan['sheets']) - 1] === 'templates' && $plan['sheets']['templates'] === Items_Service_ProductProfiles::TEMPLATE_COLUMNS && $columns === Items_Service_ProductProfiles::TEMPLATE_COLUMNS && $rows === $templateRows, 'Full workbook templates wrong: '.json_encode([array_keys($plan['sheets']), $columns, $rows], JSON_UNESCAPED_UNICODE));
	checkImport(in_array('technicalgroup', $book['items']['columns'], true) && !in_array('techgroupid', $book['items']['columns'], true) && $groups['DEMO-1000'] === 'TG Kälte > TG Verdichter' && $groups['000123-V'] === ''
		&& $groups['DEMO-1001'] === '' && $groups['000123'] === 'TG Kälte > TG Pumpe', 'Full workbook technical groups wrong: '.json_encode($groups, JSON_UNESCAPED_UNICODE));
	// A removed or retyped group leaves the cell empty and its template out.
	$adapter->update('category', ['deleted' => 1], ['id = ?' => $groupIds['other']]);
	$adapter->update('category', ['type' => 'item'], ['id = ?' => $groupIds['root']]);
	[$plan, $path] = exportFile($tenant, 'full', 'csv');
	[$archive, $manifest, $entries] = exportArchive($path);
	checkImport(!isset($plan['sheets']['templates']) && !in_array('templates.csv', $entries, true) && !isset($manifest['readonly']) && !array_filter($groupColumn($archive['items']['rows'])), 'Removed or retyped groups exported: '.json_encode([$entries, $groupColumn($archive['items']['rows'])], JSON_UNESCAPED_UNICODE));
	$adapter->update('category', ['type' => 'technical'], ['id = ?' => $groupIds['root']]);
	[$plan, $path] = exportFile($tenant, 'full', 'csv');
	[$archive, $manifest, $entries] = exportArchive($path);
	checkImport($archive['templates']['columns'] === Items_Service_ProductProfiles::TEMPLATE_COLUMNS && $archive['templates']['rows'] === array_slice($templateRows, 1) && $groupColumn($archive['items']['rows'])['000123'] === ''
		&& $manifest['readonly'] === ['templates'] && !isset($manifest['sheets']['templates']) && !isset($manifest['rows']['templates']) && array_keys($manifest['sheets']) === array_keys($manifest['rows']), 'CSV templates or manifest wrong: '.json_encode([$entries, $archive['templates'] ?? null, $manifest], JSON_UNESCAPED_UNICODE));
	// The own archive and workbook import unchanged: the sheet is never read, the groups stay.
	$state = roundtripState($tenant) + ['techgroupid' => $adapter->fetchPairs('SELECT id, techgroupid FROM item WHERE clientid = ? ORDER BY id', [$tenant])]; $writes = $adapter->writes;
	$archiveBook = (new Items_Service_ProductArchive())->read($path, [Items_Service_WorkbookImport::class, 'known']);
	$mapping = (new Items_Service_ExcelImport())->mapping($archiveBook);
	$workbook = new Items_Service_WorkbookImport();
	$preview = $workbook->process($archiveBook, $mapping);
	$workbook->process($archiveBook, $mapping, $preview['fingerprint']);
	$notices = array_column($archiveBook['warnings'], 'message');
	checkImport($archiveBook['export'] === true && in_array('ITEMS_EXCEL_READ_ONLY', $notices, true) && $preview['summary']['changedItems'] === 0 && $preview['summary']['newItems'] === 0 && $adapter->writes === $writes
		&& roundtripState($tenant) + ['techgroupid' => $adapter->fetchPairs('SELECT id, techgroupid FROM item WHERE clientid = ? ORDER BY id', [$tenant])] === $state, 'Own CSV archive with templates did not import unchanged: '.json_encode([$notices, $preview['summary']]));
	$adapter->update('category', ['deleted' => 0], ['id = ?' => $groupIds['other']]);
	[, $path] = exportFile($tenant, 'full', 'xlsx');
	$state = roundtripState($tenant) + ['techgroupid' => $adapter->fetchPairs('SELECT id, techgroupid FROM item WHERE clientid = ? ORDER BY id', [$tenant])]; $writes = $adapter->writes;
	$summary = exportImport($tenant, $path);
	checkImport($summary['changedItems'] === 0 && $summary['newItems'] === 0 && $adapter->writes === $writes && roundtripState($tenant) + ['techgroupid' => $adapter->fetchPairs('SELECT id, techgroupid FROM item WHERE clientid = ? ORDER BY id', [$tenant])] === $state, 'Own workbook with templates did not import unchanged: '.json_encode($summary));
	// JSON Lines carry the path in every item and no templates; the other profiles carry neither.
	$lines = array_column(exportLines(exportFile($tenant, 'full', 'jsonl')[1]), null, 'sku');
	checkImport($lines['DEMO-1000']['technicalgroup'] === 'TG Kälte > TG Verdichter' && $lines['DEMO-1001']['technicalgroup'] === null && !array_filter($lines, static fn($line) => isset($line['templates']) || array_key_exists('techgroupid', $line)), 'JSON Lines technical groups wrong');
	foreach(array_diff(Items_Service_ProductProfiles::PROFILES, ['full']) as $profile) foreach(Items_Service_ProductExport::FORMATS as $format) {
		[$plan, $path] = exportFile($tenant, $profile, $format);
		$text = $format === 'jsonl' ? file_get_contents($path) : implode('', exportArchiveTexts($path));
		checkImport(!isset($plan['sheets']['templates']) && !in_array('technicalgroup', $plan['sheets']['items'] ?? [], true) && !str_contains($text, 'TG Verdichter') && !str_contains($text, 'Vorlage ') && ($profile === 'ai' || !str_contains($text, 'otherkey'))
			&& !str_contains($text, 'rating_point_air_water') && isset($plan['sheets']['gaps']) === ($profile === 'ai')
			&& isset($plan['sheets']['hints']) === ($profile === 'ai' && $format !== 'jsonl'), $profile.' '.$format.' export holds technical groups or templates');
	}
	checkImport(!str_contains(implode('', exportArchiveTexts(exportFile($tenant, 'full', 'xlsx')[1])), 'FREMDVORLAGE'), 'Full export holds another tenant\'s template');
	// PIM-132 K6: the AI export lists per item the public template lines it has no value for (sheet „Lücken", gaps.csv,
	// per item in JSON Lines), with the codes of a choice; internal and documents lines, removed lines, the lines of an
	// ambiguous or removed group and the names of groups and templates stay out. A value with the key closes the gap.
	$gapRows = [['sku' => 'DEMO-1000', 'attrkey' => 'refrigerant', 'settitle' => 'Technik', 'title' => 'Kältemittel', 'datatype' => 'enum', 'choices' => '["r290","r744"]'],
		['sku' => '000123', 'attrkey' => 'otherkey', 'settitle' => 'Technik', 'title' => 'Pumpe', 'datatype' => 'boolean']];
	[$plan, $path] = exportFile($tenant, 'ai', 'xlsx');
	[$gapColumns, $gapBook] = $sheetRows($path, Items_Service_ProductArchive::READ_ONLY['gaps']);
	[$archive, $manifest, $entries] = exportArchive(exportFile($tenant, 'ai', 'csv')[1]);
	$gapLines = array_column(exportLines(exportFile($tenant, 'ai', 'jsonl')[1]), 'gaps', 'sku');
	checkImport(array_slice(array_keys($plan['sheets']), -2) === ['gaps', 'hints'] && $plan['sheets']['gaps'] === Items_Service_ProductProfiles::GAP_COLUMNS && $gapColumns === Items_Service_ProductProfiles::GAP_COLUMNS && $gapBook === $gapRows
		&& $archive['gaps']['rows'] === $gapRows && $archive['gaps']['columns'] === Items_Service_ProductProfiles::GAP_COLUMNS && $manifest['readonly'] === ['gaps', 'hints'] && !isset($manifest['sheets']['gaps']) && !isset($manifest['rows']['gaps']),
		'AI gaps wrong: '.json_encode([array_keys($plan['sheets']), $gapBook, $archive['gaps'] ?? null, $manifest['readonly'] ?? null], JSON_UNESCAPED_UNICODE));
	checkImport(array_map(static fn($gaps) => array_map(static fn($gap) => $gap['attrkey'], $gaps), array_filter($gapLines)) === ['DEMO-1000' => ['refrigerant'], '000123' => ['otherkey']] && $gapLines['DEMO-1000'][0]['choices'] === '["r290","r744"]', 'AI JSON Lines gaps wrong: '.json_encode(array_filter($gapLines), JSON_UNESCAPED_UNICODE));
	// The own AI workbook and archive, also with edited gaps and hints sheets, import unchanged: they are never read.
	$state = roundtripState($tenant); $writes = $adapter->writes;
	$edited = $work.'/ai-gaps-edited.xlsx'; copy($path, $edited);
	$zip = new ZipArchive(); $zip->open($edited);
	foreach(['gaps' => ['A2' => 'DEMO-1001', 'C2' => 'Gelesen', 'G2' => '["r744"]'], 'hints' => ['A7' => 'Artikel', 'B7' => 'sku', 'D2' => 'Gelesen']] as $readOnly => $cells) {
		$sheetPath = 'xl/worksheets/sheet'.(array_search($readOnly, array_keys($plan['sheets']), true) + 1).'.xml';
		$xml = preg_replace_callback('~<c r="('.implode('|', array_keys($cells)).')"[^>]*?(?:/>|>.*?</c>)~s', static fn($cell) => '<c r="'.$cell[1].'" t="inlineStr" s="1"><is><t>'.htmlspecialchars($cells[$cell[1]], ENT_XML1).'</t></is></c>', $zip->getFromName($sheetPath), -1, $edits);
		checkImport($edits === 3 && str_contains($xml, '<t>Gelesen</t>'), $readOnly.' sheet not edited: '.$edits);
		$zip->addFromString($sheetPath, $xml);
	}
	$zip->close();
	foreach([$path, $edited] as $file) {
		$summary = exportImport($tenant, $file);
		checkImport($summary['changedItems'] === 0 && $summary['newItems'] === 0 && $adapter->writes === $writes && roundtripState($tenant) === $state, 'AI workbook with gaps did not import unchanged: '.json_encode($summary));
	}
	$archivePath = exportFile($tenant, 'ai', 'csv')[1];
	Zend_Registry::set('Client', ['id' => $tenant]);
	$archiveBook = (new Items_Service_ProductArchive())->read($archivePath, [Items_Service_WorkbookImport::class, 'known']);
	$mapping = (new Items_Service_ExcelImport())->mapping($archiveBook);
	$preview = (new Items_Service_WorkbookImport())->process($archiveBook, $mapping);
	checkImport(in_array(['sheet' => 'Lücken', 'column' => '', 'message' => 'ITEMS_EXCEL_READ_ONLY', 'count' => 0, 'cells' => []], $archiveBook['warnings'], true) && !in_array('Lücken', $mapping, true)
		&& in_array(['sheet' => 'Hinweise', 'column' => '', 'message' => 'ITEMS_EXCEL_READ_ONLY', 'count' => 0, 'cells' => []], $archiveBook['warnings'], true) && !in_array('Hinweise', $mapping, true) && $preview['summary']['changedItems'] === 0 && $adapter->writes === $writes,
		'AI archive with gaps not read as read only: '.json_encode([$archiveBook['warnings'], $preview['summary']]));
	$demo = (int)$adapter->fetchOne("SELECT id FROM item WHERE clientid = ? AND sku = 'DEMO-1000'", [$tenant]);
	$adapter->insert('itematr', ['parentid' => $demo, 'itemid' => $demo, 'atrsetid' => 0, 'sku' => 'DEMO-1000', 'title' => 'Kältemittel', 'value' => 'r290', 'attrkey' => 'refrigerant', 'datatype' => 'enum', 'visibility' => 'public', 'ordering' => 99, 'clientid' => $tenant]);
	$closed = (int)$adapter->lastInsertId();
	checkImport(exportArchive(exportFile($tenant, 'ai', 'csv')[1])[0]['gaps']['rows'] === [$gapRows[1]], 'A value with the key does not close its gap');
	$adapter->delete('itematr', ['id = ?' => $closed]);
	// PIM-132 E: a template line bound to an operating point names its condition key in the internal templates sheet of the
	// full export and stays out of the AI gaps with its key; a value of the key at an operating point closes the gap of a
	// line without a condition.
	$adapter->insert('itematrcondition', ['clientid' => $tenant, 'conditionkey' => 'egapa7w35', 'revision' => 1, 'kind' => 'rating_point_air_water', 'title' => 'A7/W35', 'parameters_json' => '{"mode":"heating","air_in":"7","water_out":"35"}', 'created' => '2026-12-28 10:00:00', 'createdby' => 1]);
	$eCondition = (int)$adapter->lastInsertId();
	$adapter->insert('itematrtemplateline', ['clientid' => $tenant, 'templateid' => $templateIds['group'], 'attrkey' => 'egapheating', 'settitle' => 'Technik', 'title' => 'Heizleistung', 'datatype' => 'number', 'unitcode' => 'kW', 'visibility' => 'public',
		'conditionkind' => 'rating_point_air_water', 'conditionkey' => 'egapa7w35', 'ordering' => 4, 'created' => '2026-12-28 10:00:00', 'createdby' => 11]);
	$eLine = (int)$adapter->lastInsertId();
	[$columns, $rows] = $sheetRows(exportFile($tenant, 'full', 'xlsx')[1]);
	$eRow = array_column($rows, null, 'attrkey')['egapheating'] ?? [];
	checkImport($columns === Items_Service_ProductProfiles::TEMPLATE_COLUMNS && array_slice($columns, -2) === ['conditionkind', 'conditionkey'] && ($eRow['conditionkey'] ?? null) === 'egapa7w35' && ($eRow['visibility'] ?? null) === 'public'
		&& !isset(array_column($rows, null, 'attrkey')['refrigerant']['conditionkey']), 'Templates sheet without the condition key: '.json_encode($eRow));
	foreach(Items_Service_ProductExport::FORMATS as $format) {
		$text = $leakText(exportFile($tenant, 'ai', $format)[1]);
		checkImport(!str_contains($text, 'egapa7w35') && !str_contains($text, 'egapheating') && str_contains($text, 'refrigerant'), 'AI '.$format.' export names a template line with a condition');
	}
	checkImport(exportArchive(exportFile($tenant, 'ai', 'csv')[1])[0]['gaps']['rows'] === $gapRows, 'A template line with a condition changed the AI gaps');
	$adapter->insert('itematr', ['parentid' => $demo, 'itemid' => $demo, 'atrsetid' => 0, 'sku' => 'DEMO-1000', 'title' => 'Kältemittel', 'value' => 'r290', 'attrkey' => 'refrigerant', 'datatype' => 'enum', 'visibility' => 'public', 'conditionid' => $eCondition, 'ordering' => 99, 'clientid' => $tenant]);
	$closed = (int)$adapter->lastInsertId();
	checkImport(exportArchive(exportFile($tenant, 'ai', 'csv')[1])[0]['gaps']['rows'] === [$gapRows[1]], 'A value at an operating point does not close the gap of a line without a condition');
	$adapter->delete('itematr', ['id = ?' => $closed]);
	$adapter->delete('itematrtemplateline', ['id = ?' => $eLine]);
	$adapter->delete('itematrcondition', ['id = ?' => $eCondition]);
	// The way the hints describe (PIM-132 K6): a missing attribute added as a new row of the attributes sheet of the workbook
	// is stored as from AI and unchecked and closes its gap.
	$gapFill = ['sku' => 'DEMO-1000', 'title' => 'Kältemittel', 'attrkey' => 'refrigerant', 'datatype' => 'enum', 'value' => 'r290'];
	$filled = static fn(): array => $adapter->fetchAll("SELECT value, datatype, origin, reviewed FROM itematr WHERE clientid = ? AND sku = 'DEMO-1000' AND attrkey = 'refrigerant' AND deleted = 0", [$tenant]);
	[$fillPlan, $fillPath] = exportFile($tenant, 'ai', 'xlsx');
	$fillBook = $work.'/ai-gap-filled.xlsx'; copy($fillPath, $fillBook);
	$zip = new ZipArchive(); $zip->open($fillBook);
	preg_match_all('~<si><t([^>]*)>(.*?)</t></si>~s', $zip->getFromName('xl/sharedStrings.xml'), $strings);
	$sheetPath = 'xl/worksheets/sheet'.(array_search('attributes', array_keys($fillPlan['sheets']), true) + 1).'.xml';
	$xml = $zip->getFromName($sheetPath);
	preg_match('~<row r="1">(.*?)</row>~s', $xml, $head);
	preg_match_all('~<c r="([A-Z]+)1" t="s" s="\d"><v>(\d+)</v></c>~', $head[1], $cells, PREG_SET_ORDER);
	$letters = [];
	foreach($cells as $cell) $letters[html_entity_decode($strings[2][$cell[2]], ENT_XML1)] = $cell[1];
	preg_match_all('~<row r="(\d+)">~', $xml, $numbers);
	$next = max(array_map('intval', $numbers[1])) + 1;
	$row = '';
	foreach($gapFill as $column => $value) $row .= '<c r="'.$letters[$column].$next.'" t="inlineStr" s="1"><is><t>'.htmlspecialchars($value, ENT_XML1).'</t></is></c>';
	$zip->addFromString($sheetPath, str_replace('</sheetData>', '<row r="'.$next.'">'.$row.'</row></sheetData>', $xml)); $zip->close();
	exportImport($tenant, $fillBook);
	checkImport(count(array_intersect_key($letters, $gapFill)) === count($gapFill) && $filled() === [['value' => 'r290', 'datatype' => 'enum', 'origin' => 'ai', 'reviewed' => null]] && exportArchive(exportFile($tenant, 'ai', 'csv')[1])[0]['gaps']['rows'] === [$gapRows[1]],
		'A gap filled in the AI workbook is not stored as from AI or stays open: '.json_encode($filled()));
	$adapter->delete('itematr', ['clientid = ?' => $tenant, 'sku = ?' => 'DEMO-1000', 'attrkey = ?' => 'refrigerant']);
	// The CSV archive takes back only the exported rows: its manifest counts them, so a new row is refused and nothing is stored.
	$fillArchive = static function(string $name, string $content) use($gapFill): string {
		if($name !== 'attributes.csv') return $content;
		$stream = fopen('php://temp', 'w+'); fwrite($stream, substr($content, 3)); rewind($stream);
		$header = fgetcsv($stream, null, ';', '"', ''); fclose($stream);
		$out = fopen('php://temp', 'w+'); fputcsv($out, array_values(array_merge(array_fill_keys($header, ''), array_intersect_key($gapFill, array_flip($header)))), ';', '"', '', "\r\n"); rewind($out);
		return rtrim($content, "\r\n")."\r\n".stream_get_contents($out);
	};
	try { $archiveImport(exportFile($tenant, 'ai', 'csv')[1], $fillArchive); $refused = ''; } catch(InvalidArgumentException $e) { $refused = $e->getMessage(); }
	checkImport(str_contains($refused, 'ITEMS_ZIP_INVALID') && str_contains($refused, 'ITEMS_ZIP_REASON_rows') && $filled() === [], 'A CSV archive with a new row is not refused: '.$refused);
	// VM-120: both export hints name the AI profile as its label begins, so it can be found in the choice.
	foreach(['de_DE', 'en_US'] as $locale) {
		$texts = require dirname(__DIR__, 2).'/languages/'.$locale.'/items/export.php';
		$aiName = explode(',', $texts['ITEMS_EXPORT_PROFILE_ai'])[0];
		checkImport(str_contains($texts['ITEMS_EXPORT_HINT'], $aiName) && str_contains($texts['ITEMS_EXPORT_LIST_HINT'], $aiName), 'Export hints do not name the AI profile in '.$locale);
	}
	// PIM-132 K6 L2: the AI workbook and archive carry the read-only hints, in the language of the user: the editing rules,
	// then label and note of every column of their data sheets in file order (a numbered media column and a translation
	// column by their pattern). Every column has a label; JSON Lines carry no hints.
	$fieldHints = require dirname(__DIR__, 2).'/application/modules/items/data/field-hints.php';
	$rules = ['ITEMS_EXPORT_HINT_PURPOSE', 'ITEMS_EXPORT_HINT_SKU', 'ITEMS_EXPORT_HINT_EMPTY', 'ITEMS_EXPORT_HINT_ATTRIBUTES', 'ITEMS_EXPORT_HINT_READONLY'];
	$registry = Zend_Registry::getInstance();
	$translateBefore = $registry->offsetExists('DEEC_Translate') ? $registry->offsetGet('DEEC_Translate') : null;
	try {
		foreach(['de_DE' => ['de', 'Zweck', 'Artikel-ID (nur Prüfung)'], 'en_US' => ['en', 'Purpose', 'Item ID (check only)']] as $locale => [$language, $purpose, $idLabel]) {
			$translate = new DEEC_Translate($locale); $translate->loadModule('items');
			Zend_Registry::set('DEEC_Translate', $translate);
			foreach(['xlsx', 'csv'] as $format) {
				[$plan, $path] = exportFile($tenant, 'ai', $format);
				[$hintColumns, $hintRows] = $format === 'xlsx' ? $sheetRows($path, Items_Service_ProductArchive::READ_ONLY['hints']) : [exportArchive($path)[0]['hints']['columns'] ?? null, exportArchive($path)[0]['hints']['rows'] ?? null];
				$expected = array_map(static fn($rule) => ['label' => $translate->t($rule), 'note' => $translate->t($rule.'_NOTE')], $rules);
				$missing = [];
				foreach(array_diff_key($plan['sheets'], Items_Service_ProductArchive::READ_ONLY) as $sheet => $columns) foreach($columns as $column) {
					$key = preg_replace(['/^(image|media)\d+([a-z]+)$/D', '/^([a-z]+):[a-z]{2}(?:_[A-Z]{2})?$/D'], ['$1{n}$2', '$1:{language}'], $column);
					if(!isset($fieldHints[$sheet][$key])) $missing[] = $sheet.'.'.$column;
					$expected[] = array_filter(['sheet' => $format === 'csv' ? $sheet.'.csv' : Items_Service_ProductWorkbook::TITLES[$sheet], 'column' => $column, 'label' => $fieldHints[$sheet][$key]['label'][$language] ?? null, 'note' => $fieldHints[$sheet][$key]['note'][$language] ?? null], static fn($value) => $value !== null && $value !== '');
				}
				$labels = array_column($hintRows ?? [], 'label', 'column');
				checkImport($hintColumns === Items_Service_ProductProfiles::HINT_COLUMNS && $hintRows === $expected && !$missing && ($hintRows[0]['label'] ?? '') === $purpose && ($labels['id'] ?? '') === $idLabel
					&& !preg_grep('/^ITEMS_/', array_column($hintRows, 'label')) && !preg_grep('/^ITEMS_/', array_column($hintRows, 'note')),
					'AI '.$format.' hints wrong in '.$locale.': '.json_encode([$missing, $hintColumns, array_slice($hintRows ?? [], 0, 8)], JSON_UNESCAPED_UNICODE));
			}
			checkImport(!array_filter(exportLines(exportFile($tenant, 'ai', 'jsonl')[1]), static fn($line) => array_key_exists('hints', $line)), 'AI JSON Lines carry hints');
		}
	} finally { $translateBefore === null ? $registry->offsetUnset('DEEC_Translate') : Zend_Registry::set('DEEC_Translate', $translateBefore); }
} finally { Zend_Registry::set('Client', ['id' => 7]); }
$adapter->update('item', ['techgroupid' => null], ['clientid = ?' => $tenant]);
$adapter->delete('itematrtemplateline', ['templateid IN (?)' => [...array_values($templateIds), $foreignTemplate]]);
$adapter->delete('itematrtemplate', ['id IN (?)' => [...array_values($templateIds), $foreignTemplate]]);
$adapter->delete('category', ['id IN (?)' => [$groupIds['group'], $groupIds['other'], $groupIds['gone'], $groupIds['twice'], $groupIds['twin'], $foreignGroup]]);
$adapter->delete('category', ['id = ?' => $groupIds['root']]);

// Scope: a category with its subcategories; another tenant's, another type's or an unknown category is refused.
$parent = (int)$adapter->fetchOne("SELECT id FROM category WHERE clientid = ? AND title = 'Kältetechnik'", [$tenant]);
$inCategory = $adapter->fetchCol('SELECT i.sku FROM item i JOIN category c ON c.id = i.catid WHERE i.clientid = ? AND i.deleted = 0 AND IFNULL(i.parentid, 0) = 0 AND (c.id = ? OR c.parentid = ?) ORDER BY i.id', [$tenant, $parent, $parent]);
$adapter->insert('item', ['catid' => $parent, 'shopid' => 0, 'sku' => 'IN-CATEGORY', 'title' => 'Direkt', 'clientid' => $tenant]);
$adapter->insert('item', ['catid' => 0, 'shopid' => 0, 'parentid' => (int)$adapter->lastInsertId(), 'sku' => 'IN-CATEGORY-V', 'title' => 'Variante ohne Kategorie', 'clientid' => $tenant]);
array_push($inCategory, 'IN-CATEGORY', 'IN-CATEGORY-V');
[$plan, $path] = exportFile($tenant, 'status', 'xlsx', (string)$parent);
checkImport(in_array('DEMO-1000', $inCategory, true) && array_column(exportWorkbook($path)['items']['rows'], 'sku') === $inCategory, 'Category export does not contain exactly the items of the category and its subcategories');
// A list selection (the ids of Items_Service_ItemSelection::resolve() with variants): exactly its items of the tenant in the
// export order; ids of another tenant, deleted items, their variants and unknown ids stay out, a category besides it is refused.
$adapter->insert('item', ['catid' => 0, 'shopid' => 0, 'sku' => 'GONE', 'title' => 'Gelöscht', 'clientid' => $tenant, 'deleted' => 1]);
$gone = (int)$adapter->lastInsertId();
$adapter->insert('item', ['catid' => 0, 'shopid' => 0, 'parentid' => $gone, 'sku' => 'GONE-V', 'title' => 'Variante eines gelöschten Artikels', 'clientid' => $tenant]);
$selected = array_map('intval', $adapter->fetchCol("SELECT id FROM item WHERE (clientid = ? AND sku IN ('IN-CATEGORY-V', 'DEMO-1001', 'GONE', 'GONE-V')) OR (clientid = ? AND sku = 'DEMO-1000')", [$tenant, $excelTenant]));
checkImport(count($selected) === 5, 'Selection fixture incomplete');
[$plan, $path] = exportFile($tenant, 'status', 'xlsx', '', null, array_merge([999999], array_reverse($selected)));
checkImport($plan['category'] === null && array_column(exportWorkbook($path)['items']['rows'], 'sku') === ['DEMO-1001', 'IN-CATEGORY-V'], 'Selection export does not contain exactly the selected items of the tenant: '.json_encode(array_column(exportWorkbook($path)['items']['rows'], 'sku')));
exportRefused('ITEMS_EXPORT_CATEGORY_INVALID', $tenant, 'status', 'xlsx', (string)$parent, null, $selected);
foreach([[], [999999, $gone]] as $ids) exportRefused('ITEMS_EXPORT_EMPTY', $tenant, 'status', 'xlsx', '', null, $ids);
$export = new Items_Service_ProductExport($adapter, $tenant);
checkImport($export->selectionLimit('xlsx') === Items_Service_ExcelImport::MAX_ROWS - 1 && $export->selectionLimit('csv') === Items_Service_CsvImport::MAX_ROWS && $export->selectionLimit('jsonl') === Items_Service_CsvImport::MAX_ROWS, 'Selection limit is not the row limit of the import');
$adapter->delete('item', ['sku IN (?)' => ['IN-CATEGORY', 'IN-CATEGORY-V', 'GONE', 'GONE-V']]);
$foreign = (int)$adapter->fetchOne("SELECT id FROM category WHERE clientid = ? AND title = 'Kältetechnik'", [$excelTenant]);
$series = (int)$adapter->fetchOne("SELECT id FROM category WHERE clientid = ? AND type = 'series'", [$tenant]);
foreach([(string)$foreign, (string)$series, '999999', '0', '-1', '1 OR 1=1', 'all'] as $category) exportRefused('ITEMS_EXPORT_CATEGORY_INVALID', $tenant, 'general', 'xlsx', $category);
$adapter->insert('category', ['parentid' => 0, 'shopid' => 0, 'type' => 'item', 'title' => 'Leer', 'activated' => 1, 'clientid' => $tenant]);
exportRefused('ITEMS_EXPORT_EMPTY', $tenant, 'general', 'xlsx', (string)$adapter->lastInsertId());
exportRefused('ITEMS_EXPORT_EMPTY', 999, 'general', 'xlsx');
// Scope by manufacturer (PIM-132 K6), also together with a category: the items of a manufacturer of the tenant with their
// variants, whatever manufacturer the variants keep; another tenant's, a removed or an unknown manufacturer is refused.
$scopeManufacturers = [];
foreach([['Hersteller Umfang', $tenant, 0], ['Hersteller Leer', $tenant, 0], ['Hersteller Entfernt', $tenant, 1], ['Hersteller Fremd', $excelTenant, 0]] as [$name, $client, $deleted]) {
	$adapter->insert('manufacturer', ['name' => $name, 'clientid' => $client, 'deleted' => $deleted]);
	$scopeManufacturers[$name] = (int)$adapter->lastInsertId();
}
$adapter->insert('item', ['catid' => $parent, 'shopid' => 0, 'sku' => 'MAN-A', 'title' => 'Hersteller in Kategorie', 'manufacturerid' => $scopeManufacturers['Hersteller Umfang'], 'clientid' => $tenant]);
$adapter->insert('item', ['catid' => 0, 'shopid' => 0, 'parentid' => (int)$adapter->lastInsertId(), 'sku' => 'MAN-A-V', 'title' => 'Variante ohne Hersteller', 'clientid' => $tenant]);
$adapter->insert('item', ['catid' => 0, 'shopid' => 0, 'sku' => 'MAN-B', 'title' => 'Hersteller ohne Kategorie', 'manufacturerid' => $scopeManufacturers['Hersteller Umfang'], 'clientid' => $tenant]);
$adapter->insert('item', ['catid' => 0, 'shopid' => 0, 'sku' => 'MAN-GONE', 'title' => 'Gelöscht', 'manufacturerid' => $scopeManufacturers['Hersteller Umfang'], 'clientid' => $tenant, 'deleted' => 1]);
$adapter->insert('item', ['catid' => 0, 'shopid' => 0, 'sku' => 'MAN-FOREIGN', 'title' => 'Fremd', 'manufacturerid' => $scopeManufacturers['Hersteller Umfang'], 'clientid' => $excelTenant]);
$scopeSkus = static fn(string $category, string $manufacturer, string $format = 'xlsx'): array => array_column(($format === 'csv' ? exportArchive(exportFile($tenant, 'ai', 'csv', $category, null, null, $manufacturer)[1])[0] : exportWorkbook(exportFile($tenant, 'ai', 'xlsx', $category, null, null, $manufacturer)[1]))['items']['rows'], 'sku');
$umfang = (string)$scopeManufacturers['Hersteller Umfang'];
checkImport($scopeSkus('', $umfang) === ['MAN-A', 'MAN-A-V', 'MAN-B'] && $scopeSkus('', $umfang, 'csv') === ['MAN-A', 'MAN-A-V', 'MAN-B'], 'Manufacturer export does not contain exactly its items and their variants: '.json_encode($scopeSkus('', $umfang)));
checkImport($scopeSkus((string)$parent, $umfang) === ['MAN-A', 'MAN-A-V'], 'Manufacturer and category export does not contain exactly their common items: '.json_encode($scopeSkus((string)$parent, $umfang)));
checkImport(count($scopeSkus((string)$parent, '')) > 2 && in_array('MAN-A', $scopeSkus((string)$parent, ''), true) && !in_array('MAN-B', $scopeSkus((string)$parent, ''), true), 'Category export without manufacturer changed');
exportRefused('ITEMS_EXPORT_EMPTY', $tenant, 'ai', 'xlsx', '', null, null, (string)$scopeManufacturers['Hersteller Leer']);
foreach([(string)$scopeManufacturers['Hersteller Entfernt'], (string)$scopeManufacturers['Hersteller Fremd'], '999999', '0', '-1', '1 OR 1=1', 'all'] as $manufacturer) exportRefused('ITEMS_EXPORT_MANUFACTURER_INVALID', $tenant, 'ai', 'xlsx', '', null, null, $manufacturer);
exportRefused('ITEMS_EXPORT_MANUFACTURER_INVALID', $tenant, 'ai', 'xlsx', '', null, [(int)$adapter->fetchOne("SELECT id FROM item WHERE sku = 'MAN-B'")], $umfang);
$adapter->delete('item', ['sku IN (?)' => ['MAN-A-V']]);
$adapter->delete('item', ['sku IN (?)' => ['MAN-A', 'MAN-B', 'MAN-GONE', 'MAN-FOREIGN']]);
$adapter->delete('manufacturer', ['id IN (?)' => array_values($scopeManufacturers)]);
// A child tenant reads the items of its parent through the items module; the export gets the owner like every item read.
$owner = (int)Application_Model_DbTable_Client::modules(['id' => 30, 'parentid' => $tenant])['modules']['items'];
checkImport($owner === $tenant && array_column(exportWorkbook(exportFile($owner, 'status', 'xlsx')[1])['items']['rows'], 'sku') === $expectedSkus, 'Child tenant export is not the shared items of its parent');
exportRefused('ITEMS_EXPORT_EMPTY', 30, 'status', 'xlsx');

// Unknown profiles and formats are refused.
foreach(['', 'FULL', 'all', 'admin'] as $profile) exportRefused('ITEMS_EXPORT_PROFILE_INVALID', $tenant, $profile, 'xlsx');
foreach(['', 'xls', 'json', 'XLSX', 'JSONL', 'ndjson'] as $format) exportRefused('ITEMS_EXPORT_FORMAT_INVALID', $tenant, 'general', $format);

// A file the import could not read again is never written: rows, cells, columns and bytes per sheet or workbook.
foreach([['rows' => 4], ['cells' => 50], ['columns' => 10], ['bytes' => 200]] as $limits) foreach(Items_Service_ProductExport::FORMATS as $format) {
	$export = new ProductExportLimited($adapter, $tenant);
	$export->limits = $limits;
	exportRefused($format === 'xlsx' ? 'ITEMS_EXPORT_LIMIT_XLSX' : 'ITEMS_EXPORT_LIMIT', $tenant, 'full', $format, '', $export);
}
$export = new ProductExportLimited($adapter, $tenant);
$export->limits = ['strings' => 200];
exportRefused('ITEMS_EXPORT_LIMIT_XLSX', $tenant, 'full', 'xlsx', '', $export);
$export = new ProductExportLimited($adapter, $tenant);
$export->limits = ['rows' => 6, 'columns' => 3];
checkImport(count(exportFile($tenant, 'status', 'xlsx', '', $export)[0]['ids']) === 6, 'Export at the limits was refused');
// Excel holds 32,767 characters (UTF-16 code units) in a cell: one more refuses the workbook with item and column, never
// a shortened value; CSV has no such limit.
$adapter->insert('item', ['catid' => 0, 'shopid' => 0, 'sku' => 'LONG-TEXT', 'title' => 'Lang', 'clientid' => $tenant]);
$longId = (int)$adapter->lastInsertId();
// Characters count, not bytes (the test database stores no characters outside the BMP).
foreach([[str_repeat('a', 32767), true], [str_repeat('ä', 32767), true], [str_repeat('a', 32768), false], [str_repeat('ä', 32767).'a', false]] as [$text, $fits]) {
	$adapter->update('item', ['description' => $text], ['id = ?' => $longId]);
	$export = new Items_Service_ProductExport($adapter, $tenant);
	if($fits) checkImport(array_column(exportWorkbook(exportFile($tenant, 'text', 'xlsx', '', $export)[1])['items']['rows'], 'description', 'sku')['LONG-TEXT'] === $text && $export->refused === null, 'A cell of '.mb_strlen($text).' characters did not export whole');
	else {
		exportRefused('ITEMS_EXPORT_CELL_LIMIT', $tenant, 'text', 'xlsx', '', $export);
		checkImport($export->refused === ['sku' => 'LONG-TEXT', 'column' => 'description'], 'Cell limit names another item or column: '.json_encode($export->refused));
		checkImport(array_column(exportArchive(exportFile($tenant, 'text', 'csv')[1])[0]['items']['rows'], 'description', 'sku')['LONG-TEXT'] === $text, 'CSV refused a long value');
		checkImport(array_column(exportLines(exportFile($tenant, 'text', 'jsonl')[1]), 'description', 'sku')['LONG-TEXT'] === $text, 'JSON Lines refused a long value');
	}
}
$adapter->delete('item', ['id = ?' => $longId]);

foreach(glob($work.'/*') as $file) unlink($file);
rmdir($work);
echo "PASS: $checks product export checks (+ $roundtripChecks round-trip, $productChecks product and $attributeChecks attribute checks)\n";
