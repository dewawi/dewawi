<?php

require __DIR__.'/product-import-db.php';
require __DIR__.'/fixtures/excel-import-fixtures.php';
$csvChecks = $checks;
$checks = 0;
$import = new Items_Service_WorkbookImport();
$parser = new Items_Service_ExcelImport();
$path = dirname($socket).'/workbook.xlsx';
function workbookFixture(?callable $change = null, int $options = 2, string $format = 'Xlsx'): array
{
	global $path, $parser;
	excelFixture($path, $format, $change, $options);
	$book = $parser->read($path, strtolower($format));
	return [$book, $parser->mapping($book)];
}
function workbookBusiness(): array
{
	global $adapter;
	$item = $adapter->fetchRow("SELECT sku, title, price, manufacturersku, description FROM item WHERE sku = '000123' AND clientid = 7 AND deleted = 0");
	$id = $adapter->fetchOne("SELECT id FROM item WHERE sku = '000123' AND clientid = 7 AND deleted = 0");
	return [$item,
		$adapter->fetchAll('SELECT a.sku, a.title, a.description, a.value, a.price, a.quantity, s.title AS groupTitle FROM itematr a LEFT JOIN itematrset s ON s.id = a.atrsetid WHERE a.parentid = ? AND a.clientid = 7 AND a.deleted = 0 ORDER BY a.ordering', [$id]),
		$adapter->fetchAll('SELECT o.sku, o.title, o.price, o.quantity, s.title AS groupTitle FROM itemopt o LEFT JOIN itemoptset s ON s.id = o.optsetid WHERE o.parentid = ? AND o.clientid = 7 AND o.deleted = 0 ORDER BY o.ordering', [$id])];
}
function workbookCsv(array $rows): string
{
	$stream = fopen('php://temp', 'w+');
	$header = array_diff(array_keys($rows[0]), ['_line']);
	fputcsv($stream, $header, ';', '"', '');
	foreach($rows as $row) fputcsv($stream, array_intersect_key($row, array_flip($header)), ';', '"', '');
	rewind($stream); $csv = stream_get_contents($stream); fclose($stream);
	return $csv;
}

[$book, $mapping] = workbookFixture();
$before = productSnapshot(); $writes = $adapter->writes;
$preview = $import->process($book, $mapping);
checkImport(!$preview['saved'] && $before === productSnapshot() && $adapter->writes === $writes, 'Preview mutated database or attempted writes');
checkImport($preview['summary']['newItems'] === 1 && $preview['summary']['changedItems'] === 0 && $preview['summary']['unchangedItems'] === 0 && $preview['summary']['attributes'] === 1 && $preview['summary']['options'] === 2, 'Preview counts incorrect');
$result = $import->process($book, $mapping, $preview['fingerprint']);
checkImport($result['saved'], 'Confirmed workbook did not save');
$actual = workbookBusiness();
checkImport($actual[0]['title'] === 'Gerät 12,5 kW 000123' && $actual[0]['price'] === '12.0468' && $actual[0]['manufacturersku'] === '000042', 'New item placeholders, price or SKU incorrect');
checkImport(count($actual[1]) === 1 && $actual[1][0]['groupTitle'] === 'Technik' && count($actual[2]) === 2 && $actual[2][0]['title'] === 'Zubehör 12,5 kW 1' && $actual[2][0]['quantity'] === '0.0000', 'Attribute/option values or placeholders incorrect');
$id = (int)$adapter->fetchOne("SELECT id FROM item WHERE sku = '000123' AND clientid = 7 AND deleted = 0");
$ids = array_column($optionDb->getPositions($id)->toArray(), 'id');
$attributeIds = array_column($attributeDb->getPositions($id)->toArray(), 'id');
$preview = $import->process($book, $mapping);
checkImport($preview['summary']['unchangedItems'] === 1 && $preview['summary']['changedItems'] === 0 && $preview['summary']['unchangedAttributeLists'] === 1 && $preview['summary']['unchangedOptions'] === 2, 'Repeated workbook not previewed as unchanged: '.json_encode($preview['summary']));
$import->process($book, $mapping, $preview['fingerprint']);
checkImport(array_column($optionDb->getPositions($id)->toArray(), 'id') === $ids && array_column($attributeDb->getPositions($id)->toArray(), 'id') === $attributeIds && workbookBusiness() === $actual, 'Repeated workbook changed option or attribute IDs or business values');
$csv = $parser->rows($book, $mapping);
productCsv($attributeDb, workbookCsv($csv['attribute']));
productCsv($itemDb, workbookCsv($csv['item']));
productCsv($optionDb, workbookCsv($csv['option']));
checkImport(workbookBusiness() === $actual, 'Excel and equivalent CSV differ in business values');

// Incoming attributes, rather than outdated persisted descriptions, resolve item and option placeholders.
[$changed, $map] = workbookFixture(static function($book) { $book->getSheet(1)->setCellValue('C2', '15 kW'); });
$preview = $import->process($changed, $map);
$import->process($changed, $map, $preview['fingerprint']);
checkImport(workbookBusiness()[0]['title'] === 'Gerät 15 kW 000123' && workbookBusiness()[2][0]['title'] === 'Zubehör 15 kW 1', 'Old attributes overrode incoming attributes');
checkImport($before['salesorderpos'] === $adapter->fetchAll('SELECT * FROM salesorderpos ORDER BY id'), 'Workbook recalculated historical documents');

// Both a structural error and a database failure in sheet three preserve all prior state.
[$bad, $map] = workbookFixture(static function($book) { $book->getSheet(2)->setCellValue('A3', 'UNKNOWN-PARENT'); });
$before = productSnapshot(); $writes = $adapter->writes;
try { $import->process($bad, $map); throw new RuntimeException('Accepted unknown parent'); }
catch(InvalidArgumentException $e) { checkImport(str_contains($e->getMessage(), 'Optionen: CSV row 3') && $before === productSnapshot() && $adapter->writes === $writes, 'Invalid third sheet changed state or lost row context'); }
[$rollback, $map] = workbookFixture(static function($book) {
	$book->getSheet(0)->setCellValue('A4', 'ROLLBACK-XLSX');
	$book->getSheet(1)->setCellValue('A2', 'ROLLBACK-XLSX');
	$book->getSheet(2)->setCellValue('A2', 'ROLLBACK-XLSX')->setCellValue('A3', 'ROLLBACK-XLSX');
});
$preview = $import->process($rollback, $map); $before = productSnapshot();
$adapter->query("CREATE TRIGGER product_import_failure BEFORE INSERT ON itemopt FOR EACH ROW BEGIN IF NEW.sku = 'OPT2' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'third sheet failure'; END IF; END");
try { $import->process($rollback, $map, $preview['fingerprint']); throw new RuntimeException('Third sheet failure not injected'); }
catch(Zend_Db_Exception $e) { checkImport(productSnapshot() === $before && !$adapter->getConnection()->inTransaction(), 'Workbook did not roll back all three sheets'); }
finally { $adapter->query('DROP TRIGGER product_import_failure'); }
$import->process($rollback, $map, $preview['fingerprint']);
checkImport((int)$adapter->fetchOne("SELECT COUNT(*) FROM item WHERE sku = 'ROLLBACK-XLSX' AND deleted = 0") === 1, 'Retry after rollback failed');

// The confirmed source, mapping, and current tenant state must still match the preview.
[$book, $mapping] = workbookFixture();
$preview = $import->process($book, $mapping);
$adapter->update('item', ['title' => 'Edited between preview and confirmation'], ['id = ?' => $id]);
$before = productSnapshot(); $writes = $adapter->writes;
try { $import->process($book, $mapping, $preview['fingerprint']); throw new RuntimeException('Accepted stale preview'); }
catch(InvalidArgumentException $e) { checkImport($e->getMessage() === 'ITEMS_EXCEL_CHANGED' && productSnapshot() === $before && $adapter->writes === $writes, 'Stale preview changed state'); }
$preview = $import->process($book, $mapping);
$changed = $book; $changed['sha256'] = hash('sha256', 'other bytes');
try { $import->process($changed, $mapping, $preview['fingerprint']); throw new RuntimeException('Accepted changed source'); }
catch(InvalidArgumentException $e) { checkImport(productSnapshot() === $before && $adapter->writes === $writes, 'Changed file bypassed confirmation'); }
$changed = $book; $changed['sheets']['Artikel']['rows'][0]['title'] = 'Other scope';
try { $import->process($changed, $mapping, $preview['fingerprint']); throw new RuntimeException('Accepted changed scope'); }
catch(InvalidArgumentException $e) { checkImport(productSnapshot() === $before && $adapter->writes === $writes, 'Changed scope bypassed confirmation'); }

// Complete replacements are scoped to explicitly mentioned parents; media files stay untouched.
for($i = 1; $i <= 10; $i++) $adapter->insert('media', ['parentid' => $id, 'module' => 'items', 'controller' => 'item', 'type' => 'image', 'url' => $i.'.png', 'clientid' => 7]);
$adapter->insert('media', ['parentid' => $id, 'module' => 'items', 'controller' => 'item', 'type' => 'download', 'url' => 'manual.pdf', 'clientid' => 7]);
[$imagesBook, $map] = workbookFixture(static function($book) {
	for($i = 1; $i <= 8; $i++) {
		$column = PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 6);
		$book->getSheet(0)->setCellValue($column.'3', 'image'.$i.'url')->setCellValue($column.'4', $i.'.png');
	}
}, 1);
$replace = array_fill_keys(Items_Service_WorkbookImport::MODES, 'replace');
$preview = $import->process($imagesBook, $map, null, [], false, $replace);
checkImport($preview['summary']['removedImages'] === 2 && $preview['summary']['removedImageLists'] === 1 && $preview['summary']['imageLists'] === 1 && $preview['summary']['removedOptions'] === 1 && $preview['summary']['removedAttributes'] === 1, 'Replacement/deletion preview incorrect');
$import->process($imagesBook, $map, $preview['fingerprint'], [], false, $replace);
checkImport(count($mediaDb->getMediaByContext('items', 'item', $id, 'image')) === 8 && count($mediaDb->getMediaByContext('items', 'item', $id, 'download')) === 1 && is_file($images.'/10.png'), 'Workbook image replacement or downloads incorrect');
checkImport(count($optionDb->getPositions($id)) === 1 && count($attributeDb->getPositions($id)) === 1 && (int)$adapter->fetchOne('SELECT COUNT(*) FROM itematr WHERE parentid = ? AND deleted = 1', [$id]) > 0, 'Lists were not replaced or history lost');
$preview = $import->process($imagesBook, $map);
$originalImage = file_get_contents($images.'/1.png');
file_put_contents($images.'/1.png', $originalImage.'changed');
$before = productSnapshot(); $writes = $adapter->writes;
try { $import->process($imagesBook, $map, $preview['fingerprint']); throw new RuntimeException('Accepted changed referenced image'); }
catch(InvalidArgumentException $e) { checkImport(productSnapshot() === $before && $adapter->writes === $writes, 'Changed media bypassed preview binding'); }
file_put_contents($images.'/1.png', $originalImage);
[$book, $mapping] = workbookFixture();
$preview = $import->process($book, $mapping);
$import->process($book, $mapping, $preview['fingerprint']);
checkImport(count($mediaDb->getMediaByContext('items', 'item', $id, 'image')) === 8, 'Omitted image area deleted images');
[$empty, $map] = workbookFixture(static function($book) {
	$book->getSheet(1)->removeRow(2);
	$book->getSheet(2)->removeRow(2, 2);
});
$preview = $import->process($empty, $map);
$import->process($empty, $map, $preview['fingerprint']);
checkImport(count($optionDb->getPositions($id)) === 2 && count($attributeDb->getPositions($id)) === 1, 'Empty worksheets unexpectedly cleared lists');
// L8: the lists of the file's items without a row on a list's sheet stay unless 'clear' is chosen for the list in the
// preview; the preview names them and writes nothing, its fingerprint binds the choice, and the emptied rows stay as history.
$listed = ['attributes' => 'replace', 'options' => 'replace'];
$emptyModes = ['attributes' => 'clear', 'options' => 'clear'];
$preview = $import->process($empty, $map, null, [], false, $listed);
$emptiedOf = static fn(array $summary): array => array_intersect_key($summary, array_flip(['emptiedAttributes', 'emptiedAttributesLists', 'emptiedAttributesSkus', 'emptiedOptions', 'emptiedOptionsLists', 'emptiedOptionsSkus', 'removedAttributes', 'removedOptions']));
checkImport($emptiedOf($preview['summary']) === ['removedAttributes' => 0, 'removedOptions' => 0, 'emptiedAttributes' => 1, 'emptiedAttributesLists' => 1, 'emptiedAttributesSkus' => ['000123'], 'emptiedOptions' => 2, 'emptiedOptionsLists' => 1, 'emptiedOptionsSkus' => ['000123']], 'Unlisted lists not previewed: '.json_encode($emptiedOf($preview['summary'])));
$replaced = $preview['fingerprint'];
$before = productSnapshot(); $writes = $adapter->writes;
$preview = $import->process($empty, $map, null, [], false, $emptyModes);
checkImport(productSnapshot() === $before && $adapter->writes === $writes && $preview['modes'] === ['attributes' => 'clear', 'options' => 'clear', 'images' => 'add', 'downloads' => 'add', 'relations' => 'add', 'documents' => 'add', 'suppliers' => 'add', 'terms' => 'add']
	&& $preview['summary']['removedAttributes'] === 1 && $preview['summary']['removedAttributeLists'] === 1 && $preview['summary']['removedOptions'] === 2 && $preview['summary']['removedOptionLists'] === 1, 'Emptying preview wrote data or miscounted: '.json_encode($preview['summary']));
try { $import->process($empty, $map, $replaced, [], false, $emptyModes); throw new RuntimeException('Accepted a replace preview for emptying'); }
catch(InvalidArgumentException $e) { checkImport($e->getMessage() === 'ITEMS_EXCEL_CHANGED' && productSnapshot() === $before, 'Emptying without its own preview: '.$e->getMessage()); }
$storedIds = [array_column($attributeDb->getPositions($id)->toArray(), 'id'), array_column($optionDb->getPositions($id)->toArray(), 'id')];
$item = $adapter->fetchRow('SELECT title, price, description FROM item WHERE id = ?', [$id]);
$import->process($empty, $map, $preview['fingerprint'], [], false, $emptyModes);
checkImport(count($attributeDb->getPositions($id)) === 0 && count($optionDb->getPositions($id)) === 0 && (int)$adapter->fetchOne('SELECT COUNT(*) FROM itematr WHERE deleted = 1 AND id IN ('.implode(',', $storedIds[0]).')') === 1, 'Emptying did not empty the lists: '.json_encode([count($attributeDb->getPositions($id)), count($optionDb->getPositions($id))]));
// Placeholders of the item resolve against its values after the import: an emptied attribute no longer fills them, which
// the preview lists as a change of the item.
$item['title'] = 'Gerät #Nennleistung# 000123';
checkImport($adapter->fetchRow('SELECT title, price, description FROM item WHERE id = ?', [$id]) === $item && $preview['summary']['changedItems'] === 1
	&& in_array(['000123', 'title', 'Gerät #Nennleistung# 000123'], array_map(static fn(array $change): array => [$change['sku'], $change['field'], $change['new']], $preview['changes']['other']), true), 'Emptying changed the item unannounced: '.json_encode([$adapter->fetchRow('SELECT title FROM item WHERE id = ?', [$id]), $preview['changes']['other']]));
$preview = $import->process($empty, $map, null, [], false, $emptyModes);
checkImport($preview['summary']['emptiedAttributesLists'] === 0 && $preview['summary']['emptiedOptionsLists'] === 0 && $preview['summary']['removedAttributes'] === 0, 'Emptied lists previewed again: '.json_encode($emptiedOf($preview['summary'])));
// A listed item's list is replaced, not emptied; only the unlisted options sheet empties.
[$book, $mapping] = workbookFixture();
$preview = $import->process($book, $mapping);
$import->process($book, $mapping, $preview['fingerprint']);
[$partial, $map] = workbookFixture(static function($book) { $book->getSheet(2)->removeRow(2, 2); });
$preview = $import->process($partial, $map, null, [], false, $emptyModes);
checkImport($preview['summary']['emptiedAttributesLists'] === 0 && $preview['summary']['emptiedOptionsLists'] === 1 && $preview['summary']['removedAttributes'] === 0 && $preview['summary']['removedOptions'] === 2, 'Listed attributes emptied: '.json_encode($emptiedOf($preview['summary'])));
$import->process($partial, $map, $preview['fingerprint'], [], false, $emptyModes);
checkImport(count($attributeDb->getPositions($id)) === 1 && count($optionDb->getPositions($id)) === 0, 'Partial emptying changed the listed attributes');
checkImport(Items_Service_WorkbookImport::modes(['attributes' => 'clear', 'options' => 'bogus', 'images' => 'clear', 'downloads' => 'clear', 'relations' => 'clear', 'documents' => 'clear', 'suppliers' => 'clear', 'terms' => 'clear']) === ['attributes' => 'clear', 'options' => 'add', 'images' => 'add', 'downloads' => 'add', 'relations' => 'add', 'documents' => 'add', 'suppliers' => 'add', 'terms' => 'add'], 'Emptying accepted for media lists');
$preview = $import->process($book, $mapping);
$import->process($book, $mapping, $preview['fingerprint']);
checkImport(count($optionDb->getPositions($id)) === 2 && count($attributeDb->getPositions($id)) === 1, 'Lists not restored after emptying');

// Complete follow-up workbooks with technical features: replaced lists drop removed options, renamed ones keep their ID and
// features, a missing column keeps them, an empty cell clears them, and invalid lists are rejected per sheet, row and field.
$features = static fn(array $references, array $titles = []): callable => static function($book) use ($references, $titles) {
	$sheet = $book->getSheet(2)->setCellValue('G1', 'technicalref');
	foreach(array_values($references) as $offset => $reference) {
		$sheet->setCellValueExplicit('G'.($offset + 2), $reference, 's');
		if(isset($titles[$offset])) $sheet->setCellValue('C'.($offset + 2), $titles[$offset]);
	}
};
$technical = static fn(): array => $adapter->fetchPairs('SELECT sku, technicalref FROM itemopt WHERE parentid = ? AND clientid = 7 AND deleted = 0 ORDER BY ordering', [$id]);
[$book, $map] = workbookFixture($features(['hydraulic_pump:P3 ;winter', 'service', 'refrigerant:R513A']), 3);
$preview = $import->process($book, $map);
$import->process($book, $map, $preview['fingerprint']);
checkImport($technical() === ['OPT1' => 'hydraulic_pump:P3; winter', 'OPT2' => 'service', 'OPT3' => 'refrigerant:R513A'], 'Workbook features not normalized: '.json_encode($technical()));
$ids = array_column($optionDb->getPositions($id)->toArray(), 'id', 'sku');
$csv = $parser->rows($book, $map);
$text = workbookCsv($csv['option']);
checkImport(str_contains($text, ';"hydraulic_pump:P3 ;winter"'), 'Several technical references not quoted in CSV: '.$text);
productCsv($optionDb, $text);
checkImport($technical() === ['OPT1' => 'hydraulic_pump:P3; winter', 'OPT2' => 'service', 'OPT3' => 'refrigerant:R513A'], 'Equivalent CSV changed features');
[$book, $map] = workbookFixture($features(['hydraulic_pump:P3; winter', 'service'], [1 => 'Wartungsvertrag neu']), 2);
$preview = $import->process($book, $map, null, [], false, ['options' => 'replace']);
checkImport($preview['summary']['removedOptions'] === 1, 'Removed option not previewed: '.json_encode($preview['summary']));
$import->process($book, $map, $preview['fingerprint'], [], false, ['options' => 'replace']);
$current = array_column($optionDb->getPositions($id)->toArray(), null, 'sku');
checkImport($technical() === ['OPT1' => 'hydraulic_pump:P3; winter', 'OPT2' => 'service'] && $current['OPT2']['title'] === 'Wartungsvertrag neu' && (int)$current['OPT2']['id'] === (int)$ids['OPT2']
	&& (int)$adapter->fetchOne('SELECT deleted FROM itemopt WHERE id = ?', [$ids['OPT3']]) === 1, 'Complete follow-up workbook: '.json_encode([$technical(), $current['OPT2']['title'] ?? null]));
[$book, $map] = workbookFixture(static function($book) { $book->getSheet(2)->setCellValue('C3', 'Wartungsvertrag'); });
$preview = $import->process($book, $map);
$import->process($book, $map, $preview['fingerprint']);
checkImport($technical() === ['OPT1' => 'hydraulic_pump:P3; winter', 'OPT2' => 'service'], 'Workbook without the technical reference column dropped features');
[$book, $map] = workbookFixture($features(['hydraulic_pump:P3', 'winter, piping']), 2);
$before = productSnapshot(); $writes = $adapter->writes;
try { $import->process($book, $map); throw new RuntimeException('Accepted an invalid technical reference'); }
catch(Items_Service_ImportValidation $e) {
	$errors = $e->report()['errors'];
	checkImport(productSnapshot() === $before && $adapter->writes === $writes && count($errors) === 1 && $errors[0]['sheet'] === 'Optionen' && $errors[0]['field'] === 'technicalref' && $errors[0]['reason'] === 'option_reference' && $errors[0]['record'] === 3 && $errors[0]['identifier'] === 'OPT2', 'Invalid workbook feature: '.json_encode($errors));
}
[$book, $map] = workbookFixture($features(['', '']), 2);
$preview = $import->process($book, $map);
$import->process($book, $map, $preview['fingerprint']);
checkImport($technical() === ['OPT1' => null, 'OPT2' => null], 'Empty technical reference cells did not clear features');
[$book, $map] = workbookFixture();
$preview = $import->process($book, $map);
$import->process($book, $map, $preview['fingerprint']);

// Case-insensitive SKU resolution across sheets follows the live database collation.
[$book, $mapping] = workbookFixture(static function($book) {
	$book->getSheet(0)->setCellValue('A4', 'New-Case');
	$book->getSheet(1)->setCellValue('A2', 'new-case');
	$book->getSheet(2)->setCellValue('A2', 'NEW-CASE')->setCellValue('A3', 'new-case');
});
$preview = $import->process($book, $mapping);
$import->process($book, $mapping, $preview['fingerprint']);
$caseId = (int)$adapter->fetchOne("SELECT id FROM item WHERE sku = 'New-Case'");
checkImport(count($optionDb->getPositions($caseId)) === 2 && count($attributeDb->getPositions($caseId)) === 1, 'New collated SKU references failed');

// A cross-tenant parent is rejected; rows cannot import tenant ownership through either adapter.
[$book, $mapping] = workbookFixture(static function($book) { $book->getSheet(2)->setCellValue('A3', 'FOREIGN'); });
$before = productSnapshot(); $writes = $adapter->writes;
try { $import->process($book, $mapping); throw new RuntimeException('Accepted foreign parent'); }
catch(InvalidArgumentException $e) { checkImport(productSnapshot() === $before && $adapter->writes === $writes, 'Cross-tenant workbook changed state'); }
[$book, $mapping] = workbookFixture(static function($book) { $book->getSheet(0)->setCellValue('G3', 'clientid')->setCellValue('G4', 8); }, 2, 'Xls');
$preview = $import->process($book, $mapping);
$import->process($book, $mapping, $preview['fingerprint']);
checkImport((int)$adapter->fetchOne('SELECT clientid FROM item WHERE id = ?', [$id]) === 7, 'XLS tenant override accepted');

// Optional areas: every non-empty combination updates only its own areas; absent sheets never change existing lists.
function areaWorkbook(string $sku, array $present, string $format, string $suffix): array
{
	return workbookFixture(static function($book) use ($sku, $present, $suffix) {
		$book->getSheet(0)->setCellValueExplicit('A4', $sku, 's')->setCellValue('B4', 'Gerät #Nennleistung# '.$suffix);
		$book->getSheet(1)->setCellValueExplicit('A2', $sku, 's')->setCellValue('C2', $suffix.' kW');
		foreach([2, 3] as $line) $book->getSheet(2)->setCellValueExplicit('A'.$line, $sku, 's')->setCellValue('C'.$line, 'Option '.$suffix.' '.$line);
		foreach([2 => 'option', 1 => 'attribute', 0 => 'item'] as $index => $type) if(!in_array($type, $present, true)) $book->removeSheetByIndex($index);
	}, 2, $format);
}
function areaState(string $sku): array
{
	global $adapter;
	$id = (int)$adapter->fetchOne('SELECT id FROM item WHERE sku = ? AND clientid = 7 AND deleted = 0', [$sku]);
	return [$adapter->fetchOne('SELECT title FROM item WHERE id = ?', [$id]),
		$adapter->fetchCol('SELECT description FROM itematr WHERE parentid = ? AND clientid = 7 AND deleted = 0 ORDER BY ordering', [$id]),
		$adapter->fetchCol('SELECT title FROM itemopt WHERE parentid = ? AND clientid = 7 AND deleted = 0 ORDER BY ordering', [$id])];
}
$names = ['item' => 'Artikel', 'attribute' => 'Attribute', 'option' => 'Optionen'];
foreach(['Xls', 'Xlsx'] as $format) for($combination = 1; $combination < 8; $combination++) {
	$sku = 'AREA-'.$format.'-'.$combination;
	[$book, $map] = areaWorkbook($sku, ['item', 'attribute', 'option'], $format, 'A');
	$preview = $import->process($book, $map);
	$import->process($book, $map, $preview['fingerprint']);
	$baseline = areaState($sku);
	$present = array_keys(array_filter(['item' => $combination & 1, 'attribute' => $combination & 2, 'option' => $combination & 4]));
	[$book, $map] = areaWorkbook($sku, $present, $format, 'B');
	checkImport($map === array_map(static fn($type) => in_array($type, $present, true) ? $names[$type] : '', array_combine(array_keys($names), array_keys($names))) + ['relation' => '', 'document' => '', 'supplier' => '', 'term' => ''], $format.' '.$combination.' mapping');
	$before = productSnapshot(); $writes = $adapter->writes;
	$preview = $import->process($book, $map);
	checkImport(productSnapshot() === $before && $adapter->writes === $writes && $preview['summary']['options'] === (in_array('option', $present, true) ? 2 : 0) && $preview['summary']['attributes'] === (in_array('attribute', $present, true) ? 1 : 0), $format.' '.$combination.' preview wrote data or counted absent areas');
	$import->process($book, $map, $preview['fingerprint']);
	$state = areaState($sku);
	// The item title uses the incoming attribute only when that area is imported, otherwise the stored one.
	checkImport($state[0] === (in_array('item', $present, true) ? 'Gerät '.(in_array('attribute', $present, true) ? 'B' : 'A').' kW B' : $baseline[0]), $format.' '.$combination.' item area: '.json_encode($state));
	checkImport($state[1] === (in_array('attribute', $present, true) ? ['B kW'] : $baseline[1]) && $state[2] === (in_array('option', $present, true) ? ['Option B 2', 'Option B 3'] : $baseline[2]), $format.' '.$combination.' list areas: '.json_encode([$baseline, $state]));
}

// Attribute or option areas without an item sheet only reference items of the effective tenant.
foreach(['attribute', 'option'] as $type) {
	[$book, $map] = areaWorkbook('FOREIGN', [$type], 'Xlsx', 'C');
	$before = productSnapshot(); $writes = $adapter->writes;
	try { $import->process($book, $map); throw new RuntimeException('Accepted foreign '.$type.' reference'); }
	catch(Items_Service_ImportValidation $e) {
		$report = $e->report();
		checkImport(productSnapshot() === $before && $adapter->writes === $writes && $report['complete'] && array_unique(array_column($report['errors'], 'reason')) === ['reference_missing'] && $report['errors'][0]['sheet'] === $names[$type], 'Foreign '.$type.' reference not reported: '.json_encode($report));
		$groups = Items_Service_ImportReport::groups($report['errors']);
		checkImport(count($groups) === 1 && $groups[0]['reference'] === 'FOREIGN' && count($groups[0]['rows']) === ($type === 'option' ? 2 : 1), 'Reference errors not grouped by item: '.json_encode($groups));
	}
}

// Errors in independent worksheets are collected together; equal reference errors are grouped with all rows.
[$book, $map] = workbookFixture(static function($book) {
	$items = $book->getSheet(0);
	$items->setCellValueExplicit('A4', 'BERG-1', 's')->setCellValue('B4', 'Kälte 1')->setCellValueExplicit('C4', '1.23456', 's');
	$items->setCellValueExplicit('A5', 'BERG-2', 's')->setCellValue('B5', 'Kälte 2')->setCellValue('C5', 2);
	$attributes = $book->getSheet(1);
	$attributes->setCellValueExplicit('A2', 'BERG-2', 's');
	foreach(['PHE6500-79', 'PHE6500-155'] as $offset => $missing) for($i = 0; $i < 8; $i++) $attributes->fromArray([$missing, 'Wert '.$i, (string)$i, 'Technik', (string)$i], null, 'A'.(3 + $offset * 8 + $i));
	$options = $book->getSheet(2);
	foreach([2, 3] as $line) $options->setCellValueExplicit('A'.$line, 'BERG-2', 's')->setCellValue('B'.$line, 'SAME')->setCellValue('D'.$line, 'Gruppe');
});
$before = productSnapshot(); $writes = $adapter->writes;
try { $import->process($book, $map); throw new RuntimeException('Accepted multi-sheet errors'); }
catch(Items_Service_ImportValidation $e) {
	$report = $e->report();
	$sheets = array_column($report['sheets'], null, 'sheet');
	checkImport(productSnapshot() === $before && $adapter->writes === $writes, 'Rejected workbook wrote data');
	checkImport($report['complete'] && $report['total'] === 21 && $report['checked'] === 21 && $report['errorCount'] === 19 && $report['affected'] === 19, 'Workbook totals incorrect: '.json_encode(array_diff_key($report, ['errors' => 1])));
	checkImport($sheets['Artikel']['errorCount'] === 1 && $sheets['Attribute']['errorCount'] === 16 && $sheets['Attribute']['total'] === 17 && $sheets['Optionen']['errorCount'] === 2 && array_unique(array_column($report['sheets'], 'status')) === ['complete'], 'Per-sheet counts incorrect: '.json_encode($report['sheets']));
	$groups = Items_Service_ImportReport::groups($report['errors']);
	$missing = array_values(array_filter($groups, static fn($g) => $g['reason'] === 'reference_missing'));
	checkImport(count($groups) === 4 && count($missing) === 2 && $missing[0]['rows'] === range(3, 10) && Items_Service_ImportReport::ranges($missing[1]['rows'])['text'] === '11–18', 'Errors not grouped by cause and item reference: '.json_encode($groups));
	// Row identities are worksheet related: line 2/3 errors of two sheets remain distinct.
	checkImport(count(array_filter($report['errors'], static fn($error) => $error['record'] === 3)) === 2, 'Equal row numbers of different sheets merged');
}

// Dependent checks: item placeholders of SKUs with invalid attributes are skipped, independent rows are checked.
[$book, $map] = workbookFixture(static function($book) {
	$items = $book->getSheet(0);
	$items->setCellValueExplicit('A4', 'DEP-1', 's')->setCellValue('B4', 'Gerät #Nennleistung#')->setCellValueExplicit('C4', '1.23456', 's');
	$items->setCellValueExplicit('A5', 'DEP-2', 's')->setCellValue('B5', 'Ohne Platzhalter')->setCellValueExplicit('C5', '2.34567', 's');
	$book->getSheet(1)->setCellValueExplicit('A2', 'DEP-1', 's')->setCellValueExplicit('E2', str_repeat('x', 300), 's');
	foreach([2, 3] as $line) $book->getSheet(2)->setCellValueExplicit('A'.$line, 'DEP-'.($line - 1), 's');
});
try { $import->process($book, $map); throw new RuntimeException('Accepted dependent errors'); }
catch(Items_Service_ImportValidation $e) {
	$report = $e->report();
	$sheets = array_column($report['sheets'], null, 'sheet');
	checkImport(!$report['complete'] && $sheets['Artikel']['status'] === 'partial' && $sheets['Artikel']['skipped'] === 1 && $sheets['Artikel']['errorCount'] === 1 && $report['errors'][0]['identifier'] === 'DEP-2', 'Dependent item row not skipped or independent row unchecked: '.json_encode($report['sheets']));
	checkImport($sheets['Optionen']['skipped'] === 1 && $sheets['Optionen']['checked'] === 1 && $sheets['Attribute']['errorCount'] === 1, 'Dependent option placeholders not skipped: '.json_encode($report['sheets']));
}
// Unreadable item SKUs make unresolved references undecidable; existing references are still checked.
[$book, $map] = workbookFixture(static function($book) {
	$book->getSheet(0)->setCellValue('A4', '=1/0');
	$book->getSheet(1)->setCellValueExplicit('A2', 'UNKNOWN-AFTER-ERROR', 's')->setCellValueExplicit('A3', 'PRODUCT', 's')->setCellValue('B3', 'Bekannt');
	$book->getSheet(2)->setCellValueExplicit('A2', 'PRODUCT', 's')->setCellValueExplicit('A3', 'PRODUCT', 's');
});
try { $import->process($book, $map); throw new RuntimeException('Accepted unreadable SKU'); }
catch(Items_Service_ImportValidation $e) {
	$report = $e->report();
	$sheets = array_column($report['sheets'], null, 'sheet');
	checkImport(array_column($report['errors'], 'reason') === ['excel_formula'] && $report['errors'][0]['context']['cell'] === 'Artikel!A4' && $sheets['Attribute']['skipped'] === 1 && $sheets['Attribute']['checked'] === 1 && $sheets['Optionen']['status'] === 'complete', 'Unreliable identities reported as unknown references: '.json_encode($report));
}
// An unreadable attribute sheet is reported; only items without incoming placeholders are checked.
[$book, $map] = workbookFixture(static function($book) {
	$book->getSheet(1)->setCellValue('D1', 'title');
	$book->getSheet(0)->setCellValueExplicit('A5', 'NO-PLACEHOLDER', 's')->setCellValue('B5', 'Plain')->setCellValueExplicit('C5', '9.99999', 's');
});
try { $import->process($book, $map); throw new RuntimeException('Accepted unreadable attributes'); }
catch(Items_Service_ImportValidation $e) {
	$report = $e->report();
	$sheets = array_column($report['sheets'], null, 'sheet');
	checkImport($sheets['Attribute']['status'] === 'unchecked' && $sheets['Attribute']['total'] === 1 && $sheets['Artikel']['skipped'] === 1 && $sheets['Artikel']['errorCount'] === 1 && $sheets['Optionen']['skipped'] === 2 && in_array('excel_header', array_column($report['errors'], 'reason'), true), 'Unreadable attribute sheet handling: '.json_encode($report['sheets']));
}
// Existing ambiguous SKUs are reported in every referencing worksheet and never chosen automatically.
$adapter->insert('item', ['sku' => 'AMBIG', 'catid' => 0, 'shopid' => 0, 'clientid' => 7]);
$adapter->insert('item', ['sku' => 'AMBIG', 'catid' => 0, 'shopid' => 0, 'clientid' => 7]);
[$book, $map] = areaWorkbook('AMBIG', ['item', 'attribute', 'option'], 'Xlsx', 'D');
try { $import->process($book, $map); throw new RuntimeException('Accepted ambiguous SKU'); }
catch(Items_Service_ImportValidation $e) {
	$report = $e->report();
	checkImport(array_column(array_filter($report['errors'], static fn($error) => $error['reason'] === 'ambiguous_sku'), 'sheet') === ['Artikel', 'Attribute', 'Optionen', 'Optionen'], 'Ambiguous SKU not reported per sheet: '.json_encode($report['errors']));
}
$adapter->query("UPDATE item SET deleted = 1 WHERE sku = 'AMBIG'");

// Numeric Excel values are rounded commercially to the column scale; text, identities and overflows are not.
[$book, $map] = workbookFixture(static function($book) {
	$items = $book->getSheet(0);
	$items->setCellValueExplicit('A4', '00777', 's')->setCellValue('C4', '=ROUND(10,0)+0.123456')->setCellValue('G3', 'cost')->setCellValue('G4', 1.00005)->setCellValue('H3', 'weight')->setCellValue('H4', -0.00004);
	$book->getSheet(1)->setCellValueExplicit('A2', '00777', 's')->setCellValue('F1', 'price')->setCellValue('F2', 3.33335);
	foreach([2, 3] as $line) $book->getSheet(2)->setCellValueExplicit('A'.$line, '00777', 's')->setCellValue('E'.$line, $line === 2 ? -1.00004 : 2.99995);
});
$preview = $import->process($book, $map);
$rounded = array_map(static fn($r) => $r['sheet'].'!'.$r['line'].':'.$r['field'].'='.$r['original'].'>'.$r['value'], $preview['rounded']);
checkImport($rounded === ['Artikel!4:price=10.123456>10.1235', 'Artikel!4:cost=1.00005>1.0001', 'Artikel!4:weight=-0.00004>0', 'Attribute!2:price=3.33335>3.3334', 'Optionen!2:price=-1.00004>-1', 'Optionen!3:price=2.99995>3'], 'Rounding preview incorrect: '.json_encode($rounded));
$import->process($book, $map, $preview['fingerprint']);
$rounding = $adapter->fetchRow("SELECT id, price, cost, weight FROM item WHERE sku = '00777' AND clientid = 7 AND deleted = 0");
checkImport($rounding['price'] === '10.1235' && $rounding['cost'] === '1.0001' && $rounding['weight'] === '0.0000', 'Rounded item values not stored: '.json_encode($rounding));
checkImport($adapter->fetchCol('SELECT price FROM itemopt WHERE parentid = ? AND deleted = 0 ORDER BY ordering', [$rounding['id']]) === ['-1.0000', '3.0000'] && $adapter->fetchOne('SELECT price FROM itematr WHERE parentid = ? AND deleted = 0', [$rounding['id']]) === '3.3334', 'Rounded attribute/option values not stored');
foreach([static function($book) { $book->getSheet(0)->setCellValue('C4', 99999999.99995); }, static function($book) { $book->getSheet(0)->setCellValueExplicit('C4', '10.123456', 's'); }] as $change) {
	[$book, $map] = workbookFixture($change);
	try { $import->process($book, $map); throw new RuntimeException('Accepted overflow or text decimal'); }
	catch(Items_Service_ImportValidation $e) { checkImport(array_column($e->report()['errors'], 'reason') === ['decimal'], 'Overflow/text decimal not rejected'); }
}

// Workbook contract for existing items: missing columns change nothing, empty price/cost/tax cells keep stored values unless
// clearing is chosen for the preview (the tax rate is never cleared), 0 is a value, other empty cells clear, and every
// cleared, kept and financial change is listed in the preview. Synthetic XLS and XLSX files only.
function sheetWorkbook(array $sheets, string $format = 'Xlsx', bool $known = false): array
{
	global $path, $parser;
	$book = new PhpOffice\PhpSpreadsheet\Spreadsheet();
	foreach(array_keys($sheets) as $index => $name) {
		$sheet = $index ? $book->createSheet() : $book->getActiveSheet();
		$sheet->setTitle($name);
		foreach($sheets[$name] as $r => $row) foreach(array_values($row) as $c => $value) {
			if($value === null) continue;
			$address = PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c + 1).($r + 1);
			is_string($value) ? $sheet->setCellValueExplicit($address, $value, 's') : $sheet->setCellValue($address, $value);
		}
	}
	$file = dirname($path).'/sheets.'.strtolower($format);
	$class = 'PhpOffice\\PhpSpreadsheet\\Writer\\'.$format;
	(new $class($book))->save($file);
	$book->disconnectWorksheets();
	$read = $parser->read($file, strtolower($format), [], $known ? [Items_Service_WorkbookImport::class, 'known'] : null);
	return [$read, $parser->mapping($read)];
}
function sheetImport(array $book, array $map, array $clear = []): array
{
	global $import;
	$preview = $import->process($book, $map, null, $clear);
	$import->process($book, $map, $preview['fingerprint'], $clear);
	return $preview;
}
function sheetReasons(array $book, array $map): array
{
	global $import, $adapter;
	$before = productSnapshot(); $writes = $adapter->writes;
	try { $import->process($book, $map); }
	catch(Items_Service_ImportValidation $e) {
		checkImport(productSnapshot() === $before && $adapter->writes === $writes, 'Rejected workbook wrote data');
		return array_map(static fn($error) => $error['field'].':'.$error['reason'], $e->report()['errors']);
	}
	return [];
}
$stored = static fn(string $sku) => $adapter->fetchRow('SELECT id, title, price, cost, taxid, description FROM item WHERE sku = ? AND clientid = 7 AND deleted = 0', [$sku]);
$fields = static function(array $entries): array { $fields = array_column($entries, 'old', 'field'); ksort($fields); return $fields; };
$header = ['sku', 'title', 'price', 'cost', 'tax', 'description'];
foreach(['Xls', 'Xlsx'] as $format) {
	$sku = 'KEEP-'.$format;
	[$book, $map] = sheetWorkbook(['Artikel' => [$header, [$sku, 'Kälte', 12.5, 7.25, '19', 'Text']]], $format);
	$preview = sheetImport($book, $map);
	$item = $stored($sku);
	checkImport($preview['summary']['newItems'] === 1 && $item['price'] === '12.5000' && $item['cost'] === '7.2500' && (int)$item['taxid'] === 1, $format.' new financial item: '.json_encode($item));
	// Identical rows are neither counted nor written as updates.
	$before = productSnapshot(); $writes = $adapter->writes;
	$preview = sheetImport($book, $map);
	checkImport($preview['summary']['unchangedItems'] === 1 && $preview['summary']['changedItems'] === 0 && !$preview['changes']['count']['kept'] && productSnapshot() === $before && $adapter->writes === $writes, $format.' identical item counted or written: '.json_encode($preview['summary']));
	// A missing column changes nothing.
	[$book, $map] = sheetWorkbook(['Artikel' => [['sku', 'title'], [$sku, 'Kälte']]], $format);
	checkImport(sheetImport($book, $map)['summary']['unchangedItems'] === 1 && productSnapshot() === $before, $format.' missing columns changed data');
	// Empty cells keep the stored values and are listed before confirmation.
	[$book, $map] = sheetWorkbook(['Artikel' => [$header, [$sku, 'Kälte', null, null, null, null]]], $format);
	$before = productSnapshot(); $writes = $adapter->writes;
	$preview = $import->process($book, $map);
	checkImport(productSnapshot() === $before && $adapter->writes === $writes && !$preview['clear'], $format.' preview wrote data');
	checkImport($fields($preview['changes']['kept']) === ['cost' => '7.25', 'description' => 'Text', 'price' => '12.50', 'taxid' => 'VAT (19 %)'] && $preview['changes']['fields']['price']['kept'] === 1 && !$preview['changes']['cleared']
		&& $preview['changes']['kept'][0]['sku'] === $sku && $preview['changes']['kept'][0]['line'] === 2 && $preview['changes']['kept'][0]['sheet'] === 'Artikel' && $preview['summary']['unchangedItems'] === 1, $format.' kept/cleared preview: '.json_encode([$preview['changes'], $preview['summary']]));
	$import->process($book, $map, $preview['fingerprint']);
	$item = $stored($sku);
	checkImport($item['price'] === '12.5000' && $item['cost'] === '7.2500' && (int)$item['taxid'] === 1 && $item['description'] === 'Text', $format.' empty cells: '.json_encode($item));
	// Clearing is one explicit preview choice, bound to the confirmation; the tax rate stays.
	$preview = $import->process($book, $map, null, ['price', 'cost']);
	checkImport($preview['clear'] && $fields($preview['changes']['cleared']) === ['cost' => '7.25', 'price' => '12.50'] && $fields($preview['changes']['kept']) === ['description' => 'Text', 'taxid' => 'VAT (19 %)'], $format.' clear preview: '.json_encode($preview['changes']));
	$before = productSnapshot(); $writes = $adapter->writes;
	try { $import->process($book, $map, $preview['fingerprint']); throw new RuntimeException('Confirmed a clearing preview without the choice'); }
	catch(InvalidArgumentException $e) { checkImport($e->getMessage() === 'ITEMS_EXCEL_CHANGED' && productSnapshot() === $before && $adapter->writes === $writes, $format.' clearing choice not bound to the preview'); }
	$import->process($book, $map, $preview['fingerprint'], ['price', 'cost']);
	$item = $stored($sku);
	checkImport($item['price'] === null && $item['cost'] === null && (int)$item['taxid'] === 1, $format.' chosen clearing: '.json_encode($item));
	// An explicit 0 is a value and a striking price change, listed before the other price changes.
	[$book, $map] = sheetWorkbook(['Artikel' => [$header, [$sku, 'Kälte', 0, 3, null, null]]], $format);
	$preview = sheetImport($book, $map);
	$changed = static fn(array $entries) => array_map(static fn($entry) => $entry['field'].':'.$entry['old'].'>'.$entry['new'], $entries);
	checkImport($changed($preview['changes']['deviation']) === ['price:>0.00'] && $changed($preview['changes']['financial']) === ['cost:>3.00'] && $preview['changes']['deviation'][0]['percent'] === null && $stored($sku)['price'] === '0.0000' && $stored($sku)['cost'] === '3.0000', $format.' explicit 0: '.json_encode($preview['changes']));
	[$book, $map] = sheetWorkbook(['Artikel' => [$header, [$sku, 'Kälte', 9.99, 3, null, null]]], $format);
	$preview = sheetImport($book, $map);
	checkImport(array_column($preview['changes']['financial'], 'new', 'field') === ['price' => '9.99'] && $preview['changes']['financial'][0]['old'] === '0.00' && !$preview['changes']['deviation'], $format.' price change preview: '.json_encode($preview['changes']['financial']));
	// More than 10 % is striking, with its percentage of the stored price; a smaller change stays with the others.
	[$book, $map] = sheetWorkbook(['Artikel' => [$header, [$sku, 'Kälte', 12, 3.1, null, null]]], $format);
	$preview = $import->process($book, $map);
	checkImport(array_column($preview['changes']['deviation'], 'percent', 'field') === ['price' => 20.1] && array_column($preview['changes']['financial'], 'percent', 'field') === ['cost' => 3.3] && $preview['changes']['count']['deviation'] === 1 && $preview['changes']['count']['financial'] === 1, $format.' price deviation: '.json_encode($preview['changes']));
	[$book, $map] = sheetWorkbook(['Artikel' => [$header, [$sku, 'Kälte', 8.5, 0, null, null]]], $format);
	$preview = $import->process($book, $map);
	checkImport(array_column($preview['changes']['deviation'], 'percent', 'field') === ['price' => -14.9, 'cost' => -100.0] && !$preview['changes']['financial'] && $stored($sku)['price'] === '9.9900', $format.' falling price or price 0: '.json_encode($preview['changes']));
}
// Clearing is chosen per field: only the chosen price field is cleared, unknown or tax choices are ignored, and another
// choice than the previewed one is refused.
[$book, $map] = sheetWorkbook(['Artikel' => [$header, ['KEEP-Xls', 'Kälte', null, null, null, null]]]);
$preview = $import->process($book, $map, null, ['cost', 'taxid', 'unknown']);
checkImport($preview['clear'] === ['cost'] && $fields($preview['changes']['cleared']) === ['cost' => '3.00'] && $fields($preview['changes']['kept']) === ['description' => 'Text', 'price' => '9.99', 'taxid' => 'VAT (19 %)'], 'Cost-only clear preview: '.json_encode($preview['changes']));
$before = productSnapshot(); $writes = $adapter->writes;
try { $import->process($book, $map, $preview['fingerprint'], ['price', 'cost']); throw new RuntimeException('Confirmed another clearing choice'); }
catch(InvalidArgumentException $e) { checkImport($e->getMessage() === 'ITEMS_EXCEL_CHANGED' && productSnapshot() === $before && $adapter->writes === $writes, 'Other clearing choice changed data'); }
$import->process($book, $map, $preview['fingerprint'], ['cost']);
checkImport($stored('KEEP-Xls')['price'] === '9.9900' && $stored('KEEP-Xls')['cost'] === null && (int)$stored('KEEP-Xls')['taxid'] === 1, 'Cost-only clearing: '.json_encode($stored('KEEP-Xls')));
// The CSV item import keeps its contract: an empty price cell clears the stored price.
productCsv($itemDb, "sku;price\nKEEP-Xlsx;\n");
checkImport($stored('KEEP-Xlsx')['price'] === null, 'CSV empty price contract changed');

// New items need a title, and SKUs with surrounding spaces never create items; a historic stored SKU still matches exactly.
[$book, $map] = sheetWorkbook(['Artikel' => [$header, ['NEW-NO-TITLE', null, 5, null, null, null], [' NEW-SPACE', 'Kälte', 5, null, null, null], ['NEW-TRAIL ', 'Kälte', 5, null, null, null], [' KEEP-Xls', 'Kälte', 5, null, null, null]]]);
$reasons = sheetReasons($book, $map); sort($reasons);
checkImport($reasons === ['sku:sku_space', 'sku:sku_space', 'sku:sku_space', 'title:required'], 'Title or SKU spaces: '.json_encode($reasons));
$adapter->insert('item', ['sku' => ' HIST-SPACE', 'title' => 'Historic', 'catid' => 0, 'shopid' => 0, 'clientid' => 7]);
[$book, $map] = sheetWorkbook(['Artikel' => [['sku', 'title'], [' HIST-SPACE', 'Historic updated']]]);
sheetImport($book, $map);
checkImport($stored(' HIST-SPACE')['title'] === 'Historic updated' && !$stored('HIST-SPACE'), 'Historic SKU with a leading space not matched exactly');
[$book, $map] = sheetWorkbook(['Artikel' => [['sku', 'title'], ['NEW-NUM', 'Ohne Steuer']]]);
sheetImport($book, $map);
checkImport($stored('NEW-NUM')['price'] === null && $stored('NEW-NUM')['cost'] === null, 'New item without financial columns invented values');

// Targeted updates: a sheet without a title column only updates existing items, the choice to create no items is bound to
// the preview, and an id column only confirms the item of the SKU.
checkImport(Items_Service_WorkbookImport::known('id', 'item') && !Items_Service_WorkbookImport::known('id', 'option'), 'The item id column is not recognized as a check column');
$reasonsOf = static function(array $book, array $map, bool $existing = false) use ($import, $adapter): array {
	$before = productSnapshot(); $writes = $adapter->writes;
	try { $import->process($book, $map, null, [], $existing); return []; }
	catch(Items_Service_ImportValidation $e) {
		checkImport(productSnapshot() === $before && $adapter->writes === $writes, 'Rejected targeted workbook wrote data');
		return array_map(static fn($error) => $error['identifier'].':'.$error['field'].':'.$error['reason'], $e->report()['errors']);
	}
};
[$book, $map] = sheetWorkbook(['Artikel' => [['sku', 'description'], ['NEW-NUM', 'Nur Text'], ['NOT-THERE', 'Text']]]);
checkImport($reasonsOf($book, $map) === ['NOT-THERE:sku:item_missing'], 'Sheet without title created or misreported an unknown item: '.json_encode($reasonsOf($book, $map)));
[$book, $map] = sheetWorkbook(['Artikel' => [['sku', 'title', 'description'], ['NEW-NUM', 'Ohne Steuer', 'Nur Text'], ['NOT-THERE', 'Neu', 'Text']]]);
checkImport($reasonsOf($book, $map, true) === ['NOT-THERE:sku:item_missing'], 'Existing-only workbook accepted a new item');
$preview = $import->process($book, $map);
checkImport($preview['summary']['newItems'] === 1 && !$preview['existing'], 'Workbook without the choice did not preview a new item');
[$book, $map] = sheetWorkbook(['Artikel' => [['id', 'sku', 'description'], [$stored('NEW-NUM')['id'], 'NEW-NUM', 'Nur Text']]]);
$before = productSnapshot(); $writes = $adapter->writes;
$preview = $import->process($book, $map, null, [], true);
checkImport($preview['existing'] && $preview['summary']['changedItems'] === 1 && productSnapshot() === $before && $adapter->writes === $writes, 'Existing-only preview: '.json_encode($preview['summary']));
try { $import->process($book, $map, $preview['fingerprint']); throw new RuntimeException('Confirmed an existing-only preview without the choice'); }
catch(InvalidArgumentException $e) { checkImport($e->getMessage() === 'ITEMS_EXCEL_CHANGED' && productSnapshot() === $before && $adapter->writes === $writes, 'Existing-only choice not bound to the preview'); }
// A preview of this tenant never confirms the same file in another tenant that has the same SKU.
$adapter->insert('item', ['catid' => 0, 'shopid' => 0, 'sku' => 'NEW-NUM', 'title' => 'Other tenant', 'clientid' => 8]);
$before = productSnapshot(); $writes = $adapter->writes;
$client = Zend_Registry::get('Client'); Zend_Registry::set('Client', ['id' => 8]);
[$tenantBook, $tenantMap] = sheetWorkbook(['Artikel' => [['sku', 'description'], ['NEW-NUM', 'Nur Text']]]);
Zend_Registry::set('Client', $client);
$tenantPreview = $import->process($tenantBook, $tenantMap, null, [], true);
Zend_Registry::set('Client', ['id' => 8]);
try { (new Items_Service_WorkbookImport())->process($tenantBook, $tenantMap, $tenantPreview['fingerprint'], [], true); throw new RuntimeException('Confirmed a preview of another tenant'); }
catch(InvalidArgumentException $e) { checkImport($e->getMessage() === 'ITEMS_EXCEL_CHANGED' && productSnapshot() === $before && $adapter->writes === $writes, 'Preview of another tenant changed data'); }
finally { Zend_Registry::set('Client', $client); }
$before = productSnapshot(); $writes = $adapter->writes;
$import->process($book, $map, $preview['fingerprint'], [], true);
checkImport($stored('NEW-NUM')['description'] === 'Nur Text' && $stored('NEW-NUM')['title'] === 'Ohne Steuer', 'Existing-only workbook did not update only the given field');
[$book, $map] = sheetWorkbook(['Artikel' => [['id', 'sku', 'description'], [$stored('KEEP-Xls')['id'], 'NEW-NUM', 'Falsch'], [52, 'PRODUCT', 'Fremd'], ['abc', 'KEEP-Xls', 'Text']]]);
checkImport($reasonsOf($book, $map) === ['NEW-NUM:id:id_mismatch', 'PRODUCT:id:id_mismatch', 'KEEP-Xls:id:integer'], 'Workbook id cross-check: '.json_encode($reasonsOf($book, $map)));

// Every other changed field is listed with readable references and shortened long texts.
$long = str_repeat('Langer Beschreibungstext ', 10);
[$book, $map] = sheetWorkbook(['Artikel' => [['sku', 'title', 'description', 'manufacturerid'], ['NEW-NUM', 'Neuer Titel', $long, '1']]]);
$preview = sheetImport($book, $map);
$other = array_column($preview['changes']['other'], null, 'field');
$keys = array_keys($other); sort($keys);
checkImport($keys === ['description', 'manufacturerid', 'title'] && $preview['changes']['count']['other'] === 3 && $other['title']['old'] === 'Ohne Steuer' && $other['title']['new'] === 'Neuer Titel'
	&& $other['manufacturerid']['new'] === 'Maker (1)' && $other['manufacturerid']['old'] === '' && mb_strlen($other['description']['new']) === Items_Service_WorkbookImport::TEXT && str_ends_with($other['description']['new'], '…') && !$preview['changes']['financial'],
	'Other changes preview: '.json_encode($preview['changes']['other']));
checkImport($stored('NEW-NUM')['title'] === 'Neuer Titel' && $stored('NEW-NUM')['description'] === $long, 'Previewed changes were not saved completely');

// Status, brand and series changes are previewed by name without writing; the confirmed import logs the status change
// and a status, brand or history change after the preview rejects the confirmation.
[$book, $map] = sheetWorkbook(['Artikel' => [['sku', 'lifecycle', 'brandid', 'seriesid'], ['NEW-NUM', 'phasing_out', '1', '301']]]);
$before = productSnapshot(); $writes = $adapter->writes; $history = $adapter->fetchAll('SELECT * FROM itemlifecyclelog');
$preview = $import->process($book, $map);
$other = array_column($preview['changes']['other'], null, 'field');
checkImport(productSnapshot() === $before && $adapter->writes === $writes && $adapter->fetchAll('SELECT * FROM itemlifecyclelog') === $history, 'Status preview wrote data or history');
checkImport(array_map(static fn($entry) => [$entry['old'], $entry['new']], $other) == ['lifecycle' => ['active', 'phasing_out'], 'brandid' => ['', 'Own brand (1)'], 'seriesid' => ['', 'Series A (301)']], 'Status preview: '.json_encode($preview['changes']['other']));
$statusId = (int)$stored('NEW-NUM')['id'];
foreach(['brand' => ['brand', ['name' => 'Renamed brand'], 1, ['name' => 'Own brand']], 'status' => ['item', ['lifecycle' => 'discontinued'], $statusId, ['lifecycle' => 'active']]] as $case => [$table, $change, $row, $restore]) {
	$adapter->update($table, $change, ['id = ?' => $row]);
	$before = productSnapshot(); $writes = $adapter->writes;
	try { $import->process($book, $map, $preview['fingerprint']); throw new RuntimeException('Confirmed a preview after a '.$case.' change'); }
	catch(InvalidArgumentException $e) { checkImport($e->getMessage() === 'ITEMS_EXCEL_CHANGED' && productSnapshot() === $before && $adapter->writes === $writes && $adapter->fetchAll('SELECT * FROM itemlifecyclelog') === $history, 'Stale status preview after a '.$case.' change wrote data'); }
	$adapter->update($table, $restore, ['id = ?' => $row]);
}
$import->process($book, $map, $preview['fingerprint']);
$log = $adapter->fetchAll('SELECT clientid, itemid, previous, lifecycle, source FROM itemlifecyclelog WHERE itemid = ?', [$statusId]);
checkImport($adapter->fetchRow('SELECT lifecycle, brandid, seriesid FROM item WHERE id = ?', [$statusId]) === ['lifecycle' => 'phasing_out', 'brandid' => '1', 'seriesid' => '301'] && $log === [['clientid' => '7', 'itemid' => (string)$statusId, 'previous' => 'active', 'lifecycle' => 'phasing_out', 'source' => 'import']], 'Confirmed status workbook: '.json_encode($log));
// A status or archive page change that changes the public visibility is listed in its own group, new and existing items
// alike; a flag that changes nothing visible stays an ordinary change. Invalid archive page values are refused.
$adapter->update('item', ['shopenabled' => 1], ['id = ?' => $statusId]);
$visibility = static function(array $rows) use ($import): array {
	[$book, $map] = sheetWorkbook(['Artikel' => array_merge([['sku', 'lifecycle', 'archivepublic']], $rows)]);
	$before = productSnapshot();
	$preview = $import->process($book, $map);
	checkImport(productSnapshot() === $before, 'Visibility preview wrote data');
	return [$preview['changes']['count']['visibility'], array_map(static fn($row) => [$row['line'], $row['sku'], $row['old'], $row['new']], $preview['changes']['visibility']), array_column($preview['changes']['other'], 'field')];
};
checkImport($visibility([['NEW-NUM', 'discontinued', '1'], ['KEEP-Xls', '', '1']]) === [1, [[2, 'NEW-NUM', 'public', 'archive']], ['lifecycle', 'archivepublic', 'archivepublic']], 'Visibility preview to the archive page: '.json_encode($visibility([['NEW-NUM', 'discontinued', '1'], ['KEEP-Xls', '', '1']])));
checkImport($visibility([['NEW-NUM', 'archived', '0']])[1] === [[2, 'NEW-NUM', 'public', 'hidden']] && $visibility([['NEW-NUM', 'active', '']])[0] === 0, 'Visibility preview to hidden or unchanged');
[$book, $map] = sheetWorkbook(['Artikel' => [['sku', 'archivepublic'], ['NEW-NUM', '2'], ['KEEP-Xls', 'ja']]]);
checkImport($reasonsOf($book, $map) === ['NEW-NUM:archivepublic:integer', 'KEEP-Xls:archivepublic:integer'], 'Archive page values: '.json_encode($reasonsOf($book, $map)));
$adapter->update('item', ['shopenabled' => 0], ['id = ?' => $statusId]);
// An unknown status is rejected; an empty status cell keeps the stored status.
[$book, $map] = sheetWorkbook(['Artikel' => [['sku', 'lifecycle'], ['NEW-NUM', 'retired'], ['KEEP-Xls', '']]]);
checkImport($reasonsOf($book, $map) === ['NEW-NUM:lifecycle:lifecycle_invalid'], 'Workbook status check: '.json_encode($reasonsOf($book, $map)));
// A confirmed file with an empty status cell keeps the stored status.
$keepStatus = static fn() => $adapter->fetchOne("SELECT lifecycle FROM item WHERE sku = 'KEEP-Xls' AND clientid = 7 AND deleted = 0");
$storedStatus = $keepStatus();
$adapter->update('item', ['lifecycle' => 'phasing_out'], ["sku = 'KEEP-Xls'", 'clientid = 7']);
sheetImport(...sheetWorkbook(['Artikel' => [['sku', 'lifecycle'], ['KEEP-Xls', '']]]));
checkImport($keepStatus() === 'phasing_out', 'An empty status cell changed the stored status: '.$keepStatus());
$adapter->update('item', ['lifecycle' => $storedStatus], ["sku = 'KEEP-Xls'", 'clientid = 7']);
// Empty cells of the eBay item fields keep the stored values, NULL included, unless clearing is chosen; only the eBay
// listing columns follow their own rules.
$ebay = static fn() => $adapter->fetchRow("SELECT manufacturersku, ebaytitle, ebaydescription, ebaycatid, ebayenabled FROM item WHERE sku = 'KEEP-Xls' AND clientid = 7 AND deleted = 0");
$storedEbay = $ebay();
$adapter->update('item', ['ebaytitle' => 'eBay-Titel', 'ebaydescription' => null, 'ebaycatid' => 12, 'ebayenabled' => 1], ["sku = 'KEEP-Xls'", 'clientid = 7']);
[$ebayBook, $ebayMap] = sheetWorkbook(['Artikel' => [['sku', 'manufacturersku', 'ebaytitle', 'ebaydescription', 'ebaycatid', 'ebayenabled'], ['KEEP-Xls', 'EBAY-KEEP', '', '', '', '']]]);
sheetImport($ebayBook, $ebayMap);
checkImport($ebay() === ['manufacturersku' => 'EBAY-KEEP', 'ebaytitle' => 'eBay-Titel', 'ebaydescription' => null, 'ebaycatid' => '12', 'ebayenabled' => '1'], 'Empty eBay item cells changed stored values: '.json_encode($ebay()));
sheetImport($ebayBook, $ebayMap, ['ebaytitle']);
checkImport((string)$ebay()['ebaytitle'] === '' && $ebay()['ebaydescription'] === null && $ebay()['ebaycatid'] === '12', 'Chosen clearing of the eBay title: '.json_encode($ebay()));
$adapter->update('item', $storedEbay, ["sku = 'KEEP-Xls'", 'clientid = 7']);
$adapter->update('item', ['lifecycle' => 'active', 'brandid' => null, 'seriesid' => null], ['id = ?' => $statusId]);
$adapter->query('DELETE FROM itemlifecyclelog');

// Column names are recognized regardless of case; unknown columns are reported, placeholder helper columns are not.
[$book, $map] = sheetWorkbook(['Artikel' => [['SKU', 'Title', 'PRICE', 'Preis', 'leistung'], ['CASE-HEADER', 'Gerät #leistung# #Fehlt#', 4.5, 'x', '5 kW']]], 'Xlsx', true);
$unknown = array_column(array_filter($book['warnings'], static fn($warning) => $warning['message'] === 'ITEMS_EXCEL_UNKNOWN_COLUMN'), 'cells', 'column');
checkImport($unknown === ['Preis' => ['D1']] && $map['item'] === 'Artikel', 'Unknown columns: '.json_encode($book['warnings']));
$preview = sheetImport($book, $map);
$notices = array_map(static fn($notice) => $notice['sheet'].'!'.$notice['record'].':'.$notice['field'].':'.$notice['context']['placeholder'], $preview['notices']['notices']);
checkImport($stored('CASE-HEADER')['price'] === '4.5000' && $stored('CASE-HEADER')['title'] === 'Gerät 5 kW #Fehlt#' && $notices === ['Artikel!2:title:#Fehlt#'], 'Case headers or placeholder notices: '.json_encode([$stored('CASE-HEADER'), $notices]));
[$book, $map] = sheetWorkbook(['Artikel' => [['sku', 'Price', 'price'], ['CASE-DUP', 1, 2]]], 'Xlsx', true);
checkImport(in_array('excel_header', array_map(static fn($reason) => substr($reason, strpos($reason, ':') + 1), sheetReasons($book, $map)), true), 'Duplicate case header accepted');

// Option price states are counted; empty prices stay "included" and are named.
[$book, $map] = sheetWorkbook(['Optionen' => [['parentsku', 'sku', 'title', 'set', 'price'], ['KEEP-Xls', 'S1', 'Leer', 'G', null], ['KEEP-Xls', 'S2', 'Null', 'G', 0], ['KEEP-Xls', 'S3', 'Anfrage', 'G', -1], ['KEEP-Xls', 'S4', 'Nicht verfügbar', 'G', -2], ['KEEP-Xls', 'S5', 'Aufpreis', 'G', 5]]]);
$preview = sheetImport($book, $map);
$states = array_intersect_key($preview['summary'], array_flip(['optionsPriced', 'optionsIncluded', 'optionsOnRequest', 'optionsUnavailable']));
$included = array_map(static fn($notice) => $notice['record'].':'.$notice['context']['option'], array_filter($preview['notices']['notices'], static fn($notice) => $notice['reason'] === 'option_included'));
checkImport($states === ['optionsPriced' => 1, 'optionsIncluded' => 2, 'optionsOnRequest' => 1, 'optionsUnavailable' => 1] && array_values($included) === ['2:S1'], 'Option states: '.json_encode([$states, $included]));
$optionIds = $adapter->fetchCol("SELECT id FROM itemopt WHERE parentid = ? AND deleted = 0 ORDER BY ordering", [$stored('KEEP-Xls')['id']]);
$preview = sheetImport($book, $map);
checkImport($preview['summary']['unchangedOptions'] === 5 && $adapter->fetchCol("SELECT id FROM itemopt WHERE parentid = ? AND deleted = 0 ORDER BY ordering", [$stored('KEEP-Xls')['id']]) === $optionIds, 'Identical options not recognized: '.json_encode($preview['summary']));

// Identical attribute re-imports keep IDs and rows; a real change replaces only the changed row and keeps its history.
$attributeRows = static fn(int $item) => $adapter->fetchAll('SELECT * FROM itematr WHERE parentid = ? AND clientid = 7 ORDER BY id', [$item]);
$attributes = [['sku', 'title', 'description', 'set', 'value'], ['KEEP-Xls', 'Leistung', '5 kW', 'Technik', '5'], ['KEEP-Xls', 'Gewicht', '80 kg', 'Technik', '80'], ['KEEP-Xls', 'Farbe', 'Grau', 'Optik', null]];
[$book, $map] = sheetWorkbook(['Attribute' => $attributes], 'Xls');
sheetImport($book, $map);
$keepId = (int)$stored('KEEP-Xls')['id'];
$rows = $attributeRows($keepId); $sets = $adapter->fetchAll('SELECT * FROM itematrset WHERE parentid = ? ORDER BY id', [$keepId]);
$writes = $adapter->writes;
$preview = sheetImport($book, $map);
checkImport($preview['summary']['unchangedAttributeLists'] === 1 && $preview['summary']['removedAttributes'] === 0 && $attributeRows($keepId) === $rows && $adapter->fetchAll('SELECT * FROM itematrset WHERE parentid = ? ORDER BY id', [$keepId]) === $sets && $adapter->writes === $writes, 'Identical attribute re-import changed rows: '.json_encode($preview['summary']));
// CSV cannot express NULL: an empty text cell of an otherwise identical list keeps the rows.
productCsv($attributeDb, "sku;set;title;value;description;uom\nKEEP-Xls;Technik;Leistung;5;5 kW;\nKEEP-Xls;Technik;Gewicht;80;80 kg;\nKEEP-Xls;Optik;Farbe;;Grau;\n");
checkImport($attributeRows($keepId) === $rows, 'Empty CSV text cells replaced identical attributes');
$attributes[2][2] = '85 kg';
[$book, $map] = sheetWorkbook(['Attribute' => $attributes], 'Xlsx');
$preview = sheetImport($book, $map);
$active = array_column($adapter->fetchAll('SELECT id, title, description FROM itematr WHERE parentid = ? AND deleted = 0 ORDER BY ordering', [$keepId]), null, 'title');
$old = array_column($rows, null, 'title');
checkImport($preview['summary']['changedAttributes'] === 1 && $preview['summary']['removedAttributes'] === 0 && (int)$active['Leistung']['id'] === (int)$old['Leistung']['id'] && (int)$active['Farbe']['id'] === (int)$old['Farbe']['id'] && (int)$active['Gewicht']['id'] > (int)$old['Farbe']['id']
	&& $active['Gewicht']['description'] === '85 kg' && $adapter->fetchRow('SELECT description, deleted FROM itematr WHERE id = ?', [$old['Gewicht']['id']]) === ['description' => '80 kg', 'deleted' => '1'], 'Changed attribute: '.json_encode([$preview['summary'], $active]));

// Confirmation is bound to the reviewed areas: an explicitly skipped area cannot be added afterwards.
excelFixture($path);
$skipped = $parser->read($path, 'xlsx', ['option' => Items_Service_ExcelImport::NONE]);
$skippedMap = $parser->mapping($skipped);
$preview = $import->process($skipped, $skippedMap);
[$full, $fullMap] = workbookFixture();
$before = productSnapshot(); $writes = $adapter->writes;
foreach([[$full, $fullMap], [$skipped, $fullMap]] as [$changedBook, $changedMap]) {
	try { $import->process($changedBook, $changedMap, $preview['fingerprint']); throw new RuntimeException('Accepted changed areas'); }
	catch(InvalidArgumentException $e) { checkImport(in_array($e->getMessage(), ['ITEMS_EXCEL_CHANGED', 'ITEMS_EXCEL_MAPPING'], true) && productSnapshot() === $before && $adapter->writes === $writes, 'Changed areas bypassed confirmation'); }
}
checkImport($skippedMap['option'] === '' && $import->process($skipped, $skippedMap, $preview['fingerprint'])['saved'], 'Reviewed skipped area failed');
[$book, $mapping] = workbookFixture();

// CSV and Excel share exactly the same advisory lock, including preview and empty first imports.
$holder = importAdapter($socket);
$lock = Items_Service_CsvImport::lockName($adapter, 7);
$holder->fetchOne('SELECT GET_LOCK(?, 1)', [$lock]);
$before = productSnapshot(); $writes = $adapter->writes;
try { $import->process($book, $mapping); throw new RuntimeException('Excel bypassed CSV lock'); }
catch(RuntimeException $e) { checkImport(str_contains($e->getMessage(), 'Another product import') && productSnapshot() === $before && $adapter->writes === $writes && !$adapter->getConnection()->inTransaction(), 'CSV/Excel lock failed'); }
finally { $holder->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]); }
$preview = $import->process($book, $mapping);
checkImport(!$preview['saved'], 'Retry after shared lock failed');

// Preview-state locks also protect new rows when the installation defaults to READ COMMITTED.
$adapter->query('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
$other = importAdapter($socket);
$other->query('SET SESSION innodb_lock_wait_timeout = 1');
$gap = Items_Service_CsvImport::transaction($adapter, 7, ['item'], function() use ($adapter, $other) {
	$adapter->fetchAll('SELECT * FROM item WHERE clientid = 7 ORDER BY id FOR UPDATE');
	try { $other->insert('item', ['sku' => 'BETWEEN-PREVIEW-AND-WRITE', 'catid' => 0, 'shopid' => 0, 'clientid' => 7]); }
	catch(Zend_Db_Exception $e) { return ['blocked' => str_contains($e->getMessage(), 'Lock wait timeout')]; }
	return ['blocked' => false];
});
checkImport($gap['blocked'] && !$adapter->getConnection()->inTransaction(), 'READ COMMITTED default allowed a concurrent insert through preview locks');
$adapter->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');

// A real paused CSV writer and a second Excel process serialize before any workbook write.
[$book, $mapping] = workbookFixture();
$before = productSnapshot();
$csvWorker = startProductWorker('pause');
checkImport(trim((string)fgets($csvWorker[1][1])) === 'PAUSED', 'Concurrent CSV writer did not pause');
$process = proc_open([PHP_BINARY, __DIR__.'/fixtures/product-excel-worker.php', $socket, $path], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
if(!is_resource($process)) throw new RuntimeException('Excel worker failed to start');
stream_set_timeout($pipes[1], 15);
checkImport(trim((string)fgets($pipes[1])) === 'START', 'Excel worker did not start');
$readPipes = [$pipes[1]]; $writePipes = $exceptPipes = [];
checkImport(stream_select($readPipes, $writePipes, $exceptPipes, 0, 300000) === 0 && proc_get_status($process)['running'], 'Excel import bypassed a running CSV import');
checkImport(productSnapshot() === $before, 'Concurrent reader saw partial CSV/Excel writes');
fwrite($csvWorker[1][0], "continue\n");
finishImportWorker($csvWorker);
finishImportWorker([$process, $pipes]);
checkImport(count($optionDb->getPositions($id)) === 2 && workbookBusiness()[0]['title'] === 'Gerät 12,5 kW 000123', 'Concurrent CSV and Excel did not finish consistently');

// Measure a realistic >11,000-row options workbook and compare complete business values on repeat.
foreach(['Xls', 'Xlsx'] as $format) {
	$start = microtime(true); $memory = memory_get_usage(true);
	[$book, $mapping] = workbookFixture(null, 12000, $format);
	printf("EXCEL READ %s: 12000 options, %.3fs, process peak %.1f MiB, retained delta %.1f MiB\n", $format, microtime(true) - $start, memory_get_peak_usage(true) / 1048576, (memory_get_usage(true) - $memory) / 1048576);
	foreach(['initial', 'repeat'] as $phase) {
		$reads = $adapter->reads; $writes = $adapter->writes; $start = microtime(true);
		$preview = $import->process($book, $mapping);
		$import->process($book, $mapping, $preview['fingerprint']);
		$values = $adapter->fetchAll('SELECT id, sku, title, price, quantity, optsetid FROM itemopt WHERE parentid = ? AND deleted = 0 ORDER BY ordering', [$id]);
		checkImport(count($values) === 12000 && $values[11999]['sku'] === 'OPT12000' && $values[11999]['price'] === '2.5000', 'Large workbook values lost');
		if($phase === 'repeat') checkImport($values === $previousValues && $adapter->writes === $writes, 'Large workbook repeat changed IDs/business values or wrote unchanged data: '.($adapter->writes - $writes).' writes');
		$previousValues = $values;
		printf("EXCEL IMPORT %s %s: preview + confirmation %.3fs, peak %.1f MiB, %d reads, %d writes\n", $format, $phase, microtime(true) - $start, memory_get_peak_usage(true) / 1048576, $adapter->reads - $reads, $adapter->writes - $writes);
	}
}
// Lists are added to by default: the file adds or updates its entries by their key and stored entries it does not list
// stay; replacing is an explicit choice per list, bound to the confirmation. Empty item cells keep any stored value unless
// clearing the field is chosen, references clear through their ID column too, and FORM_CALC formulas follow by title.
$modeItem = static fn() => $adapter->fetchRow("SELECT id, description, catid, manufacturerid, manufacturersku FROM item WHERE sku = 'MODE-1' AND clientid = 7 AND deleted = 0");
$modeAttributes = static fn() => $adapter->fetchAll('SELECT a.id, s.title AS groupTitle, a.title, a.value FROM itematr a LEFT JOIN itematrset s ON s.id = a.atrsetid WHERE a.parentid = ? AND a.clientid = 7 AND a.deleted = 0 ORDER BY a.id', [$modeItem()['id']]);
$modeOptions = static fn() => $adapter->fetchAll('SELECT o.id, s.title AS groupTitle, o.sku, o.title, o.ordering FROM itemopt o LEFT JOIN itemoptset s ON s.id = o.optsetid WHERE o.parentid = ? AND o.clientid = 7 AND o.deleted = 0 ORDER BY o.ordering', [$modeItem()['id']]);
$formulas = static fn() => $adapter->fetchPairs("SELECT title, value FROM itematr WHERE sku = 'FORM_CALC' AND parentid = 0 AND clientid = 7 AND deleted = 0 ORDER BY title");
$attributeHeader = ['sku', 'set', 'title', 'value', 'description'];
$optionHeader = ['parentsku', 'set', 'sku', 'title', 'price', 'requires'];
[$book, $map] = sheetWorkbook(['Artikel' => [['sku', 'title', 'description', 'catid', 'manufacturerid', 'manufacturersku'], ['MODE-1', 'Modus', 'Text', 102, 1, 'M-1']],
	'Attribute' => [$attributeHeader, ['MODE-1', 'Technik', 'Leistung', '5', ''], ['MODE-1', 'Technik', 'Spannung', '230', ''], ['MODE-1', 'Maße', 'Breite', '40', ''], ['FORM_CALC', '', 'mode_a', '1', 'A'], ['FORM_CALC', '', 'mode_b', '2', 'B']],
	'Optionen' => [$optionHeader, ['MODE-1', 'G1', 'A', 'Pumpe', 10, ''], ['MODE-1', 'G1', 'B', 'Tank', 20, 'A']]]);
sheetImport($book, $map);
$attributes = $modeAttributes(); $options = $modeOptions();
checkImport(count($attributes) === 3 && count($options) === 2 && $formulas()['mode_b'] === '2', 'Mode fixture: '.json_encode([$attributes, $options]));
// Formulas of earlier checks stay stored as well; they are kept like mode_b.
$otherFormulas = array_values(array_diff(array_keys($formulas()), ['mode_a']));
$formulasBefore = $formulas();
// A partial file: one changed attribute, one new attribute and option, one changed formula and empty item cells.
$partial = ['Artikel' => [['sku', 'title', 'description', 'catid', 'manufacturerid', 'manufacturersku'], ['MODE-1', 'Modus', null, null, null, 'M-2']],
	'Attribute' => [$attributeHeader, ['MODE-1', 'Technik', 'Leistung', '6', ''], ['MODE-1', 'Technik', 'Gewicht', '12', ''], ['FORM_CALC', '', 'mode_a', '3', 'A']],
	'Optionen' => [$optionHeader, ['MODE-1', 'G1', 'C', 'Filter', 5, 'A']]];
[$book, $map] = sheetWorkbook($partial);
$untouched = static fn() => $adapter->fetchAll("SELECT * FROM itematr WHERE id IN (?, ?) ORDER BY id", [$attributes[1]['id'], $attributes[2]['id']]);
$keptRows = $untouched();
$before = productSnapshot(); $writes = $adapter->writes;
$preview = $import->process($book, $map);
$summary = $preview['summary'];
checkImport(productSnapshot() === $before && $adapter->writes === $writes && $preview['modes'] === ['attributes' => 'add', 'options' => 'add', 'images' => 'add', 'downloads' => 'add', 'relations' => 'add', 'documents' => 'add', 'suppliers' => 'add', 'terms' => 'add'], 'Add preview wrote data or chose another mode: '.json_encode($preview['modes']));
checkImport($summary['retainedAttributes'] === 2 + count($otherFormulas) && $summary['retainedAttributeLists'] === 2 && $summary['changedAttributes'] === 2 && $summary['removedAttributes'] === 0 && $summary['retainedOptions'] === 2 && $summary['retainedOptionLists'] === 1 && $summary['removedOptions'] === 0, 'Add preview counts: '.json_encode($summary));
checkImport($preview['formulas'] === ['retained' => $otherFormulas, 'removed' => []] && $preview['retained'] === [['list' => 'attributes', 'sku' => 'MODE-1', 'titles' => ['Breite', 'Spannung']], ['list' => 'options', 'sku' => 'MODE-1', 'titles' => ['Pumpe', 'Tank']]], 'Add preview details: '.json_encode([$preview['formulas'], $preview['retained']]));
checkImport($fields($preview['changes']['kept']) === ['catid' => 'Items (102)', 'description' => 'Text', 'manufacturerid' => 'Maker (1)'] && !$preview['changes']['count']['cleared'], 'Empty item cells not kept: '.json_encode($preview['changes']));
$import->process($book, $map, $preview['fingerprint']);
$item = $modeItem(); $after = $modeAttributes(); $optionsAfter = $modeOptions();
checkImport($untouched() === $keptRows && !$preview['similar'], 'Kept attribute rows were written: '.json_encode($untouched()));
checkImport($item['description'] === 'Text' && (int)$item['catid'] === 102 && (int)$item['manufacturerid'] === 1 && $item['manufacturersku'] === 'M-2', 'Add import changed kept item values: '.json_encode($item));
$values = array_column($after, 'value', 'title'); ksort($values);
checkImport($values === ['Breite' => '40', 'Gewicht' => '12', 'Leistung' => '6', 'Spannung' => '230'], 'Add import attributes: '.json_encode($after));
// A changed value is a new row in the position of the stored one, which stays as history.
$old = $adapter->fetchRow('SELECT deleted, value, ordering, atrsetid FROM itematr WHERE id = ?', [$attributes[0]['id']]);
$new = $adapter->fetchRow("SELECT id, ordering, atrsetid FROM itematr WHERE parentid = ? AND title = 'Leistung' AND clientid = 7 AND deleted = 0", [$item['id']]);
checkImport((int)$old['deleted'] === 1 && $old['value'] === '5' && $new['id'] !== $attributes[0]['id'] && $new['ordering'] === $old['ordering'] && $new['atrsetid'] === $old['atrsetid'], 'Changed value not historized in place: '.json_encode([$old, $new]));
checkImport(array_column($optionsAfter, 'sku') === ['A', 'B', 'C'] && array_slice(array_column($optionsAfter, 'id'), 0, 2) === array_column($options, 'id') && array_slice(array_column($optionsAfter, 'ordering'), 0, 2) === array_column($options, 'ordering'), 'Add import options: '.json_encode($optionsAfter));
checkImport($formulas() === ['mode_a' => '3'] + $formulasBefore, 'Add import formulas: '.json_encode($formulas()));
// Repeating the partial file writes nothing.
$before = productSnapshot(); $writes = $adapter->writes;
$preview = sheetImport($book, $map);
checkImport(productSnapshot() === $before && $adapter->writes === $writes && $preview['summary']['unchangedItems'] === 1, 'Repeated add import wrote data');
// Columns a list sheet does not contain keep the stored values of the listed attributes.
[$narrow, $narrowMap] = sheetWorkbook(['Attribute' => [['sku', 'set', 'title'], ['MODE-1', 'Technik', 'Leistung'], ['MODE-1', 'Technik', 'Gewicht']]]);
$before = productSnapshot(); $writes = $adapter->writes;
$preview = sheetImport($narrow, $narrowMap);
checkImport(productSnapshot() === $before && $adapter->writes === $writes && $preview['summary']['unchangedAttributeLists'] === 1 && $preview['summary']['changedAttributes'] === 0, 'Absent attribute columns were not kept: '.json_encode($preview['summary']));
[$narrow, $narrowMap] = sheetWorkbook(['Attribute' => [['sku', 'set', 'title', 'description'], ['MODE-1', 'Technik', 'Gewicht', 'kg']]]);
sheetImport($narrow, $narrowMap);
$weight = $adapter->fetchRow("SELECT value, description FROM itematr WHERE parentid = ? AND title = 'Gewicht' AND clientid = 7 AND deleted = 0", [$item['id']]);
checkImport($weight === ['value' => '12', 'description' => 'kg'] && count($modeAttributes()) === 4, 'A changed attribute lost the value of an absent column: '.json_encode($weight));
// A title that differs from a stored one of its group only in case or spacing is another attribute, named in the preview.
[$similar, $similarMap] = sheetWorkbook(['Attribute' => [$attributeHeader, ['MODE-1', 'Technik', 'leistung', '6', '']]]);
$preview = $import->process($similar, $similarMap);
checkImport($preview['similar'] === [['sku' => 'MODE-1', 'group' => 'Technik', 'title' => 'leistung', 'stored' => 'Leistung']] && $preview['summary']['retainedAttributes'] === 4, 'Similar attribute title: '.json_encode([$preview['similar'], $preview['summary']]));
// The rule check sees the stored options that stay: a new option may require a kept one, a missing code is reported, and
// an option listed in another group is the stored option moved there, not a second option with its code.
[$rules, $rulesMap] = sheetWorkbook(['Optionen' => [$optionHeader, ['MODE-1', 'G2', 'D', 'Kühler', 15, 'B']]]);
checkImport(($reasons = sheetReasons($rules, $rulesMap)) === [], 'Kept option not seen by the rule check: '.json_encode($reasons));
[$rules, $rulesMap] = sheetWorkbook(['Optionen' => [$optionHeader, ['MODE-1', 'G2', 'D', 'Kühler', 15, 'Z']]]);
checkImport(($reasons = sheetReasons($rules, $rulesMap)) === ['requires:option_code_missing'], 'Missing option code: '.json_encode($reasons));
[$rules, $rulesMap] = sheetWorkbook(['Optionen' => [$optionHeader, ['MODE-1', 'G2', 'A', 'Pumpe groß', 15, '']]]);
checkImport(($reasons = sheetReasons($rules, $rulesMap)) === [], 'Moved option taken for a second one: '.json_encode($reasons));
// Replacing is chosen per list and must be the previewed choice; a replaced formula list keeps only the listed formulas.
// The replaced list also drops the Gewicht row: the partial file leaves the description 'kg' empty.
$preview = $import->process($book, $map, null, [], false, ['attributes' => 'replace', 'options' => 'unknown']);
checkImport($preview['modes']['attributes'] === 'replace' && $preview['modes']['options'] === 'add' && $preview['summary']['removedAttributes'] === 3 + count($otherFormulas) && $preview['summary']['removedAttributeLists'] === 2 && $preview['summary']['retainedAttributes'] === 0 && $preview['summary']['retainedOptions'] === 2 && $preview['formulas'] === ['retained' => [], 'removed' => $otherFormulas], 'Replace preview: '.json_encode([$preview['summary'], $preview['formulas']]));
// Without formula rows the stored formulas stay untouched.
$partial['Attribute'] = array_slice($partial['Attribute'], 0, 3);
[$book, $map] = sheetWorkbook($partial);
$preview = $import->process($book, $map, null, [], false, ['attributes' => 'replace']);
$before = productSnapshot(); $writes = $adapter->writes;
try { $import->process($book, $map, $preview['fingerprint']); throw new RuntimeException('Confirmed a replacing preview without the choice'); }
catch(InvalidArgumentException $e) { checkImport($e->getMessage() === 'ITEMS_EXCEL_CHANGED' && productSnapshot() === $before && $adapter->writes === $writes, 'Replace choice not bound to the preview'); }
$import->process($book, $map, $preview['fingerprint'], [], false, ['attributes' => 'replace']);
checkImport($preview['summary']['removedAttributes'] === 3 && array_column($modeAttributes(), 'title') === ['Leistung', 'Gewicht'] && count($modeOptions()) === 3 && $formulas() === ['mode_a' => '3'] + $formulasBefore, 'Replaced attributes: '.json_encode([$modeAttributes(), $formulas()]));
[$book, $map] = sheetWorkbook(['Optionen' => [$optionHeader, ['MODE-1', 'G1', 'C', 'Filter', 5, '']]]);
$preview = $import->process($book, $map, null, [], false, ['options' => 'replace']);
$import->process($book, $map, $preview['fingerprint'], [], false, ['options' => 'replace']);
checkImport($preview['summary']['removedOptions'] === 2 && array_column($modeOptions(), 'sku') === ['C'], 'Replaced options: '.json_encode($modeOptions()));
// Clearing is chosen per field; a chosen reference is cleared through its ID column, and never-cleared fields are ignored.
[$book, $map] = sheetWorkbook(['Artikel' => [['sku', 'title', 'description', 'catid', 'manufacturerid', 'manufacturersku'], ['MODE-1', null, null, null, null, 'M-2']]]);
$preview = $import->process($book, $map, null, ['description', 'catid', 'title', 'lifecycle']);
checkImport($preview['clear'] === ['description', 'catid'] && $fields($preview['changes']['cleared']) === ['description' => 'Text'] && $fields($preview['changes']['kept']) === ['manufacturerid' => 'Maker (1)', 'title' => 'Modus'], 'Field clear preview: '.json_encode([$preview['clear'], $preview['changes']]));
$import->process($book, $map, $preview['fingerprint'], ['description', 'catid']);
$item = $modeItem();
checkImport(in_array($item['description'], [null, ''], true) && (int)$item['catid'] === 0 && (int)$item['manufacturerid'] === 1, 'Chosen field clearing: '.json_encode($item));
// Image lists are added to as well; an empty title cell keeps the stored title unless its column is cleared.
$modeImages = static fn() => $adapter->fetchAll("SELECT url, title FROM media WHERE parentid = ? AND clientid = 7 AND module = 'items' AND controller = 'item' AND type = 'image' AND deleted = 0 ORDER BY ordering, id", [$item['id']]);
sheetImport(...sheetWorkbook(['Artikel' => [['sku', 'image1url', 'image1title', 'image2url'], ['MODE-1', '1.png', 'Bild', '2.png']]]));
[$book, $map] = sheetWorkbook(['Artikel' => [['sku', 'image1url', 'image1title'], ['MODE-1', '1.png', null]]]);
$preview = $import->process($book, $map);
checkImport($preview['summary']['imageLists'] === 1 && $preview['summary']['retainedImages'] === 1 && $preview['summary']['retainedImageLists'] === 1 && $preview['summary']['unchangedItems'] === 1 && $fields($preview['changes']['kept']) === ['image1title' => 'Bild'] && ($preview['changes']['fields']['image1title']['column'] ?? '') === 'image1title', 'Image add preview: '.json_encode([$preview['summary'], $preview['changes']]));
$preview = $import->process($book, $map, null, ['image1title'], false, ['images' => 'replace']);
checkImport($preview['clear'] === ['image1title'] && $preview['summary']['removedImages'] === 1 && $preview['summary']['changedItems'] === 1, 'Image replace preview: '.json_encode($preview['summary']));
$import->process($book, $map, $preview['fingerprint'], ['image1title'], false, ['images' => 'replace']);
checkImport($modeImages() === [['url' => '1.png', 'title' => '']], 'Replaced image list or cleared title: '.json_encode($modeImages()));
// PIM-132 L9: the facts of a download (type, language, revision, validity) are checked as on the media tab, a validity also
// as DD.MM.YYYY; an empty cell keeps the stored fact unless its column is cleared, and the same file writes nothing.
foreach([['de', 'Deutsch', 7], ['en', 'English', 7], ['fr', 'Français', 8]] as [$code, $name, $client]) $adapter->insert('language', ['code' => $code, 'name' => $name, 'clientid' => $client]);
$factHeader = ['sku', 'media1url', 'media1title', 'media1doctype', 'media1language', 'media1revision', 'media1validfrom', 'media1validuntil'];
$modeDownloads = static fn() => $adapter->fetchAll("SELECT url, title, doctype, language, revision, validfrom, validuntil FROM media WHERE parentid = ? AND clientid = 7 AND module = 'items' AND controller = 'item' AND type = 'download' AND deleted = 0 ORDER BY ordering, id", [$item['id']]);
[$book, $map] = sheetWorkbook(['Artikel' => [$factHeader, ['MODE-1', 'manual.pdf', 'Handbuch', 'manual', 'de', 'Rev. 3', '01.01.2027', '2027-12-31']]]);
$preview = sheetImport($book, $map);
checkImport($preview['summary']['downloadLists'] === 1 && $preview['summary']['changedItems'] === 1 && $modeDownloads() === [['url' => 'manual.pdf', 'title' => 'Handbuch', 'doctype' => 'manual', 'language' => 'de', 'revision' => 'Rev. 3', 'validfrom' => '2027-01-01', 'validuntil' => '2027-12-31']], 'Download facts: '.json_encode([$preview['summary'], $modeDownloads()]));
$writes = $adapter->writes;
$preview = sheetImport($book, $map);
checkImport($preview['summary']['unchangedItems'] === 1 && $adapter->writes === $writes, 'The same download facts were written again: '.json_encode($preview['summary']));
[$book, $map] = sheetWorkbook(['Artikel' => [$factHeader, ['MODE-1', 'manual.pdf', null, null, null, 'Rev. 4', null, null]]]);
$preview = $import->process($book, $map);
checkImport($preview['summary']['changedItems'] === 1 && $fields($preview['changes']['kept']) === ['media1doctype' => 'manual', 'media1language' => 'de', 'media1title' => 'Handbuch', 'media1validfrom' => '2027-01-01', 'media1validuntil' => '2027-12-31'], 'Kept download facts: '.json_encode([$preview['summary'], $preview['changes']['kept']]));
$import->process($book, $map, $preview['fingerprint']);
$preview = sheetImport($book, $map, ['media1doctype', 'media1validuntil']);
checkImport($preview['clear'] === ['media1doctype', 'media1validuntil'] && $modeDownloads() === [['url' => 'manual.pdf', 'title' => 'Handbuch', 'doctype' => null, 'language' => 'de', 'revision' => 'Rev. 4', 'validfrom' => '2027-01-01', 'validuntil' => null]], 'Cleared download facts: '.json_encode([$preview['clear'], $modeDownloads()]));
// Refused facts name their column; a validity that ends before the stored start, and facts without a file, are refused too.
$facts = static fn(array $values, array $header = null) => sheetReasons(...sheetWorkbook(['Artikel' => [$header ?? $factHeader, array_merge(['MODE-1', 'manual.pdf', null], $values)]]));
checkImport($facts(['flyer']) === ['media1doctype:media_doctype'] && $facts([null, 'fr']) === ['media1language:media_language'] && $facts([null, null, str_repeat('r', 65)]) === ['media1revision:media_revision']
	&& $facts([null, null, null, '2027-02-30']) === ['media1validfrom:media_date'] && $facts([null, null, null, null, '31.13.2027']) === ['media1validuntil:media_date']
	&& $facts([null, null, null, null, '2026-12-31']) === ['media1validuntil:media_validity'] && $facts([null, null, null, '2028-01-01', '2027-12-31']) === ['media1validuntil:media_validity']
	&& sheetReasons(...sheetWorkbook(['Artikel' => [['sku', 'media1url', 'media2doctype'], ['MODE-1', 'manual.pdf', 'manual']]])) === ['media2doctype:media_metadata'], 'Refused download facts');
// Images take no download facts, and the known columns of the workbook include the facts of downloads only.
checkImport(Items_Service_WorkbookImport::known('media2validuntil', 'item') && !Items_Service_WorkbookImport::known('image1doctype', 'item') && Items_Service_WorkbookImport::clearable('media1language') && !Items_Service_WorkbookImport::clearable('image1language'), 'Known or clearable download fact columns');
// 15A: complete generated catalog of 45 machines, field comparison and replacements (without the load test values).
unset($values, $previousValues, $book);
require __DIR__.'/option-catalog-db.php';
// The Excel page offers the product export to users who may view items: the HTTP fixture user 11 may, user 12 may not.
$adapter->update('permission', ['items' => json_encode(['item' => ['view']])], 'userid = 11');
// The relations sheet: relations between items of the tenant by item number, written through Items_Service_ItemRelation
// with the edit permission, inside the import transaction. User 11 may view and edit items from here on.
$adapter->update('permission', ['items' => json_encode(['item' => ['view', 'edit']])], 'userid = 11');
foreach(['REL-A' => 0, 'REL-B' => 0, 'REL-C' => 0, 'REL-E' => 0] as $sku => $parent) $adapter->insert('item', ['catid' => 0, 'shopid' => 0, 'sku' => $sku, 'title' => $sku, 'parentid' => $parent, 'clientid' => 7]);
$relId = static fn(string $sku): int => (int)$adapter->fetchOne('SELECT id FROM item WHERE sku = ? AND clientid = 7 AND deleted = 0', [$sku]);
$adapter->insert('item', ['catid' => 0, 'shopid' => 0, 'sku' => 'REL-D', 'title' => 'Variant', 'parentid' => $relId('REL-A'), 'clientid' => 7]);
$adapter->insert('item', ['catid' => 0, 'shopid' => 0, 'sku' => 'REL-X', 'title' => 'Foreign', 'clientid' => 8]);
$relHeader = ['sku', 'type', 'relatedsku', 'validfrom', 'validuntil', 'note', 'approved'];
$relStored = static fn(): array => $adapter->fetchAll("SELECT i.sku, r.type, t.sku AS relatedsku, r.validfrom, r.validuntil, r.note, r.approved, r.ordering FROM itemrelation r JOIN item i ON i.id = r.itemid JOIN item t ON t.id = r.relateditemid WHERE r.clientid = 7 AND r.deleted = 0 ORDER BY i.sku, r.type, r.ordering, t.sku");
$relSheet = static fn(array $rows, array $header = null, string $name = 'Beziehungen'): array => sheetWorkbook([$name => array_merge([$header ?? $relHeader], $rows)]);
// Detection: by sheet name, or an unnamed sheet with the required columns; such a sheet is never taken as the item sheet.
foreach(['Beziehungen', 'relations', 'Tabelle1'] as $name) {
	[$book, $map] = $relSheet([['REL-A', 'accessory', 'REL-B']], null, $name);
	checkImport($map['relation'] === $name && $map['item'] === '' && $book['areas']['relation']['state'] === 'detected', 'Relations sheet '.$name.' detected as '.json_encode($map));
}
[$book, $map] = $relSheet([['REL-A', 'Accessory', 'REL-B', '', '31.12.2027', ' Passt ', ''], ['REL-A', 'similar', 'REL-B', '2027-01-01', '', 'Ähnlich', ''], ['REL-A', 'successor', 'REL-C', '', '', '', '1']]);
$before = productSnapshot(); $writes = $adapter->writes;
$adapter->getProfiler()->setEnabled(true)->clear();
$preview = $import->process($book, $map);
$queries = array_map(static fn($query) => $query->getQuery(), $adapter->getProfiler()->getQueryProfiles() ?: []);
$adapter->getProfiler()->setEnabled(false);
$tenantLock = array_key_first(array_filter($queries, static fn($sql) => str_contains($sql, 'FROM client WHERE id = ? FOR UPDATE')));
$itemLock = array_key_first(array_filter($queries, static fn($sql) => preg_match('/FROM `?item`? WHERE clientid = \? ORDER BY id FOR UPDATE/', $sql)));
checkImport($tenantLock !== null && $itemLock !== null && $tenantLock < $itemLock, 'The import locks the items before the tenant row: '.json_encode([$tenantLock, $itemLock]));
checkImport(!$preview['saved'] && productSnapshot() === $before && $adapter->writes === $writes, 'Relations preview wrote data');
$relSummary = static fn(array $summary): array => array_intersect_key($summary, array_flip(['relations', 'relationLists', 'createdRelations', 'changedRelations', 'unchangedRelations', 'withdrawnApprovals', 'retainedRelations', 'removedRelations', 'removedConfirmedRelations']));
checkImport($relSummary($preview['summary']) === ['relations' => 3, 'relationLists' => 1, 'createdRelations' => 3, 'changedRelations' => 0, 'unchangedRelations' => 0, 'withdrawnApprovals' => 0, 'retainedRelations' => 0, 'removedRelations' => 0, 'removedConfirmedRelations' => 0], 'Relations preview counts: '.json_encode($preview['summary']));
// The confirmation is not imported: the new successor starts unconfirmed, which the preview names.
checkImport(array_column($preview['notices']['notices'], 'reason') === ['relation_approval'] && $preview['notices']['notices'][0]['record'] === 4, 'Approval notice: '.json_encode($preview['notices']));
$import->process($book, $map, $preview['fingerprint']);
checkImport($relStored() === [
	['sku' => 'REL-A', 'type' => 'accessory', 'relatedsku' => 'REL-B', 'validfrom' => null, 'validuntil' => '2027-12-31', 'note' => 'Passt', 'approved' => '0', 'ordering' => '0'],
	['sku' => 'REL-A', 'type' => 'similar', 'relatedsku' => 'REL-B', 'validfrom' => '2027-01-01', 'validuntil' => null, 'note' => 'Ähnlich', 'approved' => '0', 'ordering' => '0'],
	['sku' => 'REL-A', 'type' => 'successor', 'relatedsku' => 'REL-C', 'validfrom' => null, 'validuntil' => null, 'note' => '', 'approved' => '0', 'ordering' => '0']], 'Saved relations: '.json_encode($relStored()));
// The same file again writes nothing.
$writes = $adapter->writes;
$preview = sheetImport($book, $map);
checkImport($preview['summary']['unchangedRelations'] === 3 && !$preview['summary']['createdRelations'] && !$preview['summary']['changedRelations'] && $adapter->writes === $writes, 'Unchanged relations written: '.json_encode($preview['summary']));
// A changed period withdraws a confirmation; a changed note keeps it. A missing column and an empty note keep the stored value.
$successor = (int)$adapter->fetchOne("SELECT id FROM itemrelation WHERE type = 'successor' AND clientid = 7");
$relations = new Items_Service_ItemRelation();
$relations->confirm($successor, true);
[$book, $map] = $relSheet([['REL-A', 'successor', 'REL-C', 'Neu', '1']], ['sku', 'type', 'relatedsku', 'note', 'approved']);
$preview = sheetImport($book, $map);
checkImport($preview['summary']['changedRelations'] === 1 && !$preview['summary']['withdrawnApprovals'] && !$preview['notices']['count'] && $relStored()[2]['approved'] === '1' && $relStored()[2]['note'] === 'Neu', 'Note change of a confirmed relation: '.json_encode([$preview['summary'], $relStored()[2]]));
[$book, $map] = $relSheet([['REL-A', 'successor', 'REL-C', '2028-01-01', '', '', '1']]);
$preview = sheetImport($book, $map);
checkImport($preview['summary']['changedRelations'] === 1 && $preview['summary']['withdrawnApprovals'] === 1 && $preview['notices']['notices'][0]['context'] === ['approved' => '0'], 'Period change of a confirmed relation: '.json_encode([$preview['summary'], $preview['notices']]));
checkImport($relStored()[2] === ['sku' => 'REL-A', 'type' => 'successor', 'relatedsku' => 'REL-C', 'validfrom' => '2028-01-01', 'validuntil' => null, 'note' => 'Neu', 'approved' => '0', 'ordering' => '0'], 'Withdrawn confirmation or kept note: '.json_encode($relStored()[2]));
// The file order is the order per item and type; the stored order of the same relations writes nothing.
[$book, $map] = $relSheet([['REL-A', 'accessory', 'REL-E'], ['REL-A', 'accessory', 'REL-B'], ['REL-A', 'accessory', 'REL-C']], ['sku', 'type', 'relatedsku']);
$preview = sheetImport($book, $map);
$accessories = array_values(array_filter($relStored(), static fn($row) => $row['type'] === 'accessory'));
checkImport($preview['summary']['createdRelations'] === 2 && $preview['summary']['changedRelations'] === 1 && array_column($accessories, 'relatedsku') === ['REL-E', 'REL-B', 'REL-C'] && array_column($accessories, 'ordering') === ['0', '1', '2'], 'Relation order: '.json_encode([$preview['summary'], $accessories]));
$writes = $adapter->writes;
$preview = sheetImport($book, $map);
checkImport($preview['summary']['unchangedRelations'] === 3 && $adapter->writes === $writes, 'Unchanged order written: '.json_encode($preview['summary']));
// Replacing: the stored relations of the listed items the file does not list are removed, confirmed ones counted.
$relations->confirm($successor, true);
[$book, $map] = $relSheet([['REL-A', 'accessory', 'REL-E']], ['sku', 'type', 'relatedsku']);
$preview = $import->process($book, $map);
checkImport($preview['summary']['retainedRelations'] === 4 && !$preview['summary']['removedRelations'] && $preview['modes']['relations'] === 'add', 'Relations kept by add: '.json_encode($preview['summary']));
$preview = $import->process($book, $map, null, [], false, ['relations' => 'replace']);
checkImport($preview['summary']['removedRelations'] === 4 && $preview['summary']['removedRelationLists'] === 1 && $preview['summary']['removedConfirmedRelations'] === 1 && !$preview['summary']['retainedRelations'], 'Relations removed by replace: '.json_encode($preview['summary']));
$import->process($book, $map, $preview['fingerprint'], [], false, ['relations' => 'replace']);
checkImport(array_column($relStored(), 'relatedsku') === ['REL-E'] && (int)$adapter->fetchOne('SELECT COUNT(*) FROM itemrelation WHERE clientid = 7 AND deleted = 1 AND approved = 0') === 4, 'Replaced relations: '.json_encode($relStored()));
// Refusals are row errors before anything is written.
$relations->add($relId('REL-A'), $relId('REL-C'), 'successor');
$long = str_repeat('x', 256);
[$book, $map] = $relSheet([['REL-A', 'friend', 'REL-B'], ['REL-A', 'accessory', 'REL-A'], ['REL-A', 'accessory', 'REL-NONE'], ['REL-X', 'accessory', 'REL-B'], ['REL-A', 'sparepart', 'REL-B', '2027-13-01'],
	['REL-A', 'sparepart', 'REL-C', '2028-01-01', '2027-01-01'], ['REL-A', 'sparepart', 'REL-E', '', '', $long], ['REL-B', 'accessory', 'REL-C'], ['REL-B', 'accessory', 'REL-C'], ['REL-C', 'successor', 'REL-A'], ['REL-A', 'successor', 'REL-D'], ['REL-B', '', 'REL-C']]);
checkImport(sheetReasons($book, $map) === ['type:relation_type', 'relatedsku:relation_self', 'relatedsku:reference_missing', 'sku:reference_missing', 'type:required', 'validfrom:relation_date', 'validuntil:relation_period', 'note:relation_note', 'relatedsku:relation_duplicate', 'relatedsku:relation_circle', 'relatedsku:relation_variant'], 'Relation refusals: '.json_encode(sheetReasons($book, $map)));
// Relations of items new in the file are written with the created items.
[$book, $map] = sheetWorkbook(['Artikel' => [['sku', 'title'], ['REL-NEW', 'Neu']], 'Beziehungen' => [['sku', 'type', 'relatedsku'], ['REL-A', 'accessory', 'REL-NEW'], ['REL-NEW', 'successor', 'REL-B']]]);
$preview = sheetImport($book, $map);
checkImport($preview['summary']['newItems'] === 1 && $preview['summary']['createdRelations'] === 2 && in_array(['sku' => 'REL-NEW', 'type' => 'successor', 'relatedsku' => 'REL-B', 'validfrom' => null, 'validuntil' => null, 'note' => '', 'approved' => '0', 'ordering' => '0'], $relStored(), true)
	&& in_array('REL-NEW', array_column(array_filter($relStored(), static fn($row) => $row['sku'] === 'REL-A' && $row['type'] === 'accessory'), 'relatedsku'), true), 'Relations of a new item: '.json_encode($relStored()));
// Without the edit permission nothing is written: the transaction of the confirmation is rolled back.
$adapter->update('permission', ['items' => json_encode(['item' => ['view']])], 'userid = 11');
[$book, $map] = $relSheet([['REL-B', 'accessory', 'REL-E']], ['sku', 'type', 'relatedsku']);
$preview = $import->process($book, $map);
$before = productSnapshot();
try { $import->process($book, $map, $preview['fingerprint']); $refused = false; }
catch(InvalidArgumentException $e) { $refused = $e->getMessage() === 'MESSAGES_ACCESS_DENIED'; }
checkImport($refused && productSnapshot() === $before, 'Relations written without the edit permission');
$adapter->update('permission', ['items' => json_encode(['item' => ['view', 'edit']])], 'userid = 11');
// E3: variantof names the parent of a variant for checking only. A matching parent (in any case) is silent; a differing,
// foreign, unknown or new one is a notice; an empty cell says nothing; nothing ever creates, moves or cuts loose a variant.
$variant = static fn(): array => array_map('intval', $adapter->fetchPairs("SELECT sku, parentid FROM item WHERE clientid = 7 AND deleted = 0 AND sku IN ('REL-A', 'REL-B', 'REL-D', 'REL-E', 'VAR-NEW') ORDER BY sku"));
$variantNotices = static fn(array $preview): array => array_map(static fn(array $notice): array => [$notice['reason'], $notice['identifier'], $notice['context']['stored'], $notice['context']['file']], array_values(array_filter($preview['notices']['notices'], static fn(array $notice): bool => str_starts_with($notice['reason'], 'variant_parent'))));
$parents = $variant();
checkImport($parents['REL-D'] === $relId('REL-A') && in_array('variantof', Items_Service_ProductProfiles::profile('general', 'items', Items_Service_ProductProfiles::columns('items', array_keys(Items_Service_CsvImport::columns($adapter, 'item')))), true), 'Variant fixture or general profile column');
// The export-only website address and shipping class are read without effect, filled or empty.
[$book, $map] = sheetWorkbook(['Artikel' => [['sku', 'title', 'variantof', 'slug', 'shippingclass'], ['REL-D', 'Variant', 'REL-A', 'neue-adresse', 'Sperrgut'], ['REL-B', 'REL-B', '', '', ''], ['REL-E', 'REL-E', ' rel-a ', '', '']]]);
checkImport($map['item'] === 'Artikel', 'Item sheet with variantof not detected: '.json_encode($map));
$before = productSnapshot(); $writes = $adapter->writes;
$preview = sheetImport($book, $map);
checkImport($variantNotices($preview) === [['variant_parent', 'REL-E', '', 'rel-a']] && $preview['summary']['unchangedItems'] === 3 && productSnapshot() === $before && $adapter->writes === $writes && !array_intersect(['variantof', 'slug', 'shippingclass'], (array)$preview['clear']) && !$preview['changes']['count']['kept'] && !$preview['changes']['count']['cleared'],
	'Matching, empty or not-a-variant parent: '.json_encode([$variantNotices($preview), $preview['summary']]));
// A differing, a foreign and an unknown parent, and a new item naming a parent: notices only; the new item is a separate item.
[$book, $map] = sheetWorkbook(['Artikel' => [['sku', 'title', 'variantof'], ['REL-D', 'Variant', 'REL-B'], ['REL-A', 'REL-A', 'REL-X'], ['REL-B', 'REL-B', 'NO-SUCH'], ['VAR-NEW', 'Neu', 'REL-A']]]);
$preview = $import->process($book, $map);
checkImport($variantNotices($preview) === [['variant_parent', 'REL-D', 'REL-A', 'REL-B'], ['variant_parent', 'REL-A', '', 'REL-X'], ['variant_parent', 'REL-B', '', 'NO-SUCH'], ['variant_parent_new', 'VAR-NEW', '', 'REL-A']] && $preview['summary']['newItems'] === 1 && $preview['summary']['changedItems'] === 0, 'Variant parent notices: '.json_encode([$variantNotices($preview), $preview['summary']]));
$import->process($book, $map, $preview['fingerprint']);
checkImport($variant() === array_merge($parents, ['VAR-NEW' => 0]), 'The import changed a variant assignment: '.json_encode($variant()));
// A doubtful GTIN, country of origin or customs tariff number is a notice per cell, as on the item page; valid and empty
// codes say nothing, and the values are imported as given.
$codeNotices = static fn(array $preview): array => array_map(static fn(array $notice): array => [$notice['identifier'], $notice['field'], $notice['context']['hint'], $notice['context']['value']], array_values(array_filter($preview['notices']['notices'], static fn(array $notice): bool => $notice['reason'] === 'code_hint')));
[$book, $map] = sheetWorkbook(['Artikel' => [['sku', 'title', 'gtin', 'origincountry', 'ctn'], ['REL-A', 'REL-A', '4006381333932', 'XX', '1234'], ['REL-B', 'REL-B', '4006381333931', 'DE', '8418 69 00'], ['REL-E', 'REL-E', '', '', '']]]);
$preview = $import->process($book, $map);
checkImport($codeNotices($preview) === [['REL-A', 'gtin', 'ITEMS_CODE_HINT_GTIN', '4006381333932'], ['REL-A', 'origincountry', 'ITEMS_CODE_HINT_COUNTRY', 'XX'], ['REL-A', 'ctn', 'ITEMS_CODE_HINT_TARIFF', '1234']], 'Code hints in the preview: '.json_encode($codeNotices($preview)));
$import->process($book, $map, $preview['fingerprint']);
checkImport($adapter->fetchOne("SELECT CONCAT_WS('|', gtin, origincountry, ctn) FROM item WHERE clientid = 7 AND deleted = 0 AND sku = 'REL-A'") === '4006381333932|XX|1234', 'Doubtful codes were not imported as given');
// The import log (PE-2a): one entry per confirmed import that changed something, inside its transaction; none for a
// preview, an unchanged import or a failed one. It holds the SHA-256, format, areas, modes, numeric counters and items.
$adapter->insert('user', ['id' => 11, 'password' => '', 'name' => 'Import Konto', 'clientid' => 7]);
$logs = static fn(): array => $adapter->fetchAll('SELECT id, clientid, createdby, sha256, format, areas, modes, counts FROM productimportlog ORDER BY id');
$logItems = static fn(int $log): array => array_map('intval', $adapter->fetchCol('SELECT itemid FROM productimportitem WHERE clientid = 7 AND logid = ? ORDER BY itemid', [$log]));
checkImport(!Items_Service_ImportLog::changed(['unchangedItems' => 3, 'attributeLists' => 2, 'unchangedAttributeLists' => 2, 'options' => 1, 'unchangedOptions' => 1])
	&& Items_Service_ImportLog::changed(['attributeLists' => 2, 'unchangedAttributeLists' => 1]) && Items_Service_ImportLog::changed(['options' => 2, 'unchangedOptions' => 1]) && Items_Service_ImportLog::changed(['removedRelations' => 1]), 'Import log change rule');
$logged = $logs();
[$book, $map] = $relSheet([['REL-B', 'accessory', 'REL-E']], ['sku', 'type', 'relatedsku']);
$preview = $import->process($book, $map);
checkImport($logs() === $logged, 'A preview wrote an import log entry');
$import->process($book, $map, $preview['fingerprint']);
$entries = array_slice($logs(), count($logged));
$entry = $entries[0] ?? [];
$counts = json_decode($entry['counts'] ?? '[]', true);
checkImport(count($entries) === 1 && $entry['clientid'] === '7' && $entry['createdby'] === '11' && $entry['sha256'] === $book['sha256'] && $entry['format'] === '' && $entry['areas'] === 'relation'
	&& json_decode($entry['modes'], true) === $preview['modes'] && $counts['createdRelations'] === 1 && $counts === array_filter($preview['summary'], 'is_int') && !array_filter($counts, static fn($value) => !is_int($value)), 'Import log entry: '.json_encode($entries));
checkImport($logItems((int)$entry['id']) === [$relId('REL-B'), $relId('REL-E')], 'Import log items: '.json_encode($logItems((int)$entry['id'])));
// The same file again changes nothing and leaves no entry.
$logged = $logs();
sheetImport($book, $map);
checkImport($logs() === $logged, 'An unchanged import wrote an import log entry');
// The source holds only fixed keys: a format outside the accepted ones or a SHA-256 that is not one is refused.
$refused = 0;
foreach([['sha256' => $book['sha256'], 'format' => 'xlsx Ü'], ['sha256' => 'REL-B', 'format' => 'csv']] as $source) {
	$adapter->beginTransaction();
	try { (new Items_Service_ImportLog($adapter, 7))->write($source, ['relation' => 'Relations'], [], ['createdRelations' => 1], [$relId('REL-B')]); }
	catch(InvalidArgumentException $e) { $refused++; }
	$adapter->rollBack();
}
checkImport($refused === 2 && $logs() === $logged, 'An import log source outside the fixed keys was written');
// A failing log write rolls the whole import back: the log is written inside its transaction.
[$book, $map] = $relSheet([['REL-B', 'similar', 'REL-E']], ['sku', 'type', 'relatedsku']);
$preview = $import->process($book, $map);
$stored = $relStored();
$adapter->query("CREATE TRIGGER product_import_log_failure BEFORE INSERT ON productimportitem FOR EACH ROW BEGIN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'log failure'; END");
try { $import->process($book, $map, $preview['fingerprint']); $failed = false; }
catch(Throwable $e) { $failed = str_contains($e->getMessage(), 'log failure'); }
$adapter->query('DROP TRIGGER product_import_log_failure');
checkImport($failed && $logs() === $logged && $relStored() === $stored, 'A failed import log write kept the import or its entry');
$import->process($book, $map, $import->process($book, $map)['fingerprint']);
checkImport(count($logs()) === count($logged) + 1, 'The import after a failed log write left no entry');
// The latest entries, newest first, of the tenant only. Names only of the viewer's client: a child client sharing the
// items of its parent sees the entries without the parent's account names.
$recent = (new Items_Service_ImportLog($adapter, 7))->recent(7);
checkImport(count($logs()) > Items_Service_ImportLog::RECENT && count($recent) === Items_Service_ImportLog::RECENT && $recent[0]['name'] === 'Import Konto' && $recent[0]['areas'] === ['relation'] && $recent[0]['items'] === 2 && $recent[0]['counts']['createdRelations'] === 1
	&& array_keys($recent[0]) === ['created', 'name', 'format', 'areas', 'counts', 'items'], 'Recent imports: '.json_encode($recent[0]));
checkImport((new Items_Service_ImportLog($adapter, 7))->recent(9)[0]['name'] === null && (new Items_Service_ImportLog($adapter, 8))->recent(8) === [] && count((new Items_Service_ImportLog($adapter, 7))->recent(7, 1)) === 1, 'Recent imports cross the tenant or its accounts');
// PE-4f: the suppliers sheet. Suppliers of items by item number and contact number, written through
// Items_Service_ItemSupplier inside the import transaction; only with the rights to edit purchase prices and view contacts.
$adapter->update('permission', ['contacts' => json_encode(['contact' => ['view']])], 'userid = 11');
if(!(int)$adapter->fetchOne("SELECT COUNT(*) FROM currency WHERE clientid = 7 AND code = 'EUR' AND deleted = 0")) $adapter->insert('currency', ['clientid' => 7, 'code' => 'EUR', 'symbol' => '€', 'name' => 'EUR']);
// Two usable contacts, one number given twice, a removed contact and one of another tenant.
foreach([9101 => ['20001', 7, 0], 9102 => ['20002', 7, 0], 9103 => ['20003', 7, 0], 9104 => ['20003', 7, 0], 9105 => ['20004', 7, 1], 9106 => ['20005', 8, 0]] as $id => [$number, $tenant, $deleted]) {
	$adapter->insert('contact', ['id' => $id, 'contactid' => $number, 'name1' => 'Lieferant '.$number, 'catid' => 0, 'clientid' => $tenant, 'deleted' => $deleted]);
}
$supHeader = ['sku', 'supplier', 'suppliersku', 'isdefault', 'cost', 'currency', 'minorderqty', 'deliverydays', 'validfrom', 'validuntil', 'notes'];
$supSheet = static fn(array $rows, ?array $header = null, string $name = 'Lieferanten'): array => sheetWorkbook([$name => array_merge([$header ?? $supHeader], $rows)]);
$supStored = static fn(): array => $adapter->fetchAll('SELECT i.sku, c.contactid AS supplier, s.suppliersku, s.isdefault, s.cost, s.currency, s.minorderqty, s.deliverydays, s.validfrom, s.validuntil, s.notes FROM itemsupplier s JOIN item i ON i.id = s.itemid JOIN contact c ON c.id = s.contactid WHERE s.clientid = 7 AND s.deleted = 0 ORDER BY i.sku, c.contactid');
$supSummary = static fn(array $summary): array => array_intersect_key($summary, array_flip(['suppliers', 'supplierLists', 'createdSuppliers', 'changedSuppliers', 'unchangedSuppliers', 'retainedSuppliers', 'removedSuppliers', 'unresolvedSuppliers']));
// Detection: by sheet name, or an unnamed sheet with the required columns; such a sheet is never taken as the item sheet.
foreach(['Lieferanten', 'suppliers', 'Tabelle1'] as $name) {
	[$book, $map] = $supSheet([['REL-A', '20001']], ['sku', 'supplier'], $name);
	checkImport($map['supplier'] === $name && $map['item'] === '' && $book['areas']['supplier']['state'] === 'detected', 'Suppliers sheet '.$name.' detected as '.json_encode($map));
}
// A preview writes nothing; the confirmation writes both rows with a comma decimal, a German date and the read-only name.
[$book, $map] = $supSheet([['REL-A', '20001', ' K-4711 ', 'ja', '812.5', 'eur', '1', '10', '2027-01-01', '', ''], ['REL-A', '20002', 'CH-0815', '0', '835,5', 'EUR', '2', '', '', '31.12.2027', ' Nur auf Anfrage ', 'Lieferant 20002']],
	array_merge($supHeader, ['suppliername']));
$logged = $logs();
$writes = $adapter->writes;
$preview = $import->process($book, $map);
checkImport(!$preview['saved'] && $supStored() === [] && $adapter->writes === $writes && $logs() === $logged, 'Suppliers preview wrote data');
checkImport($supSummary($preview['summary']) === ['suppliers' => 2, 'supplierLists' => 1, 'createdSuppliers' => 2, 'changedSuppliers' => 0, 'unchangedSuppliers' => 0, 'retainedSuppliers' => 0, 'removedSuppliers' => 0, 'unresolvedSuppliers' => 0], 'Suppliers preview counts: '.json_encode($preview['summary']));
$import->process($book, $map, $preview['fingerprint']);
checkImport($supStored() === [
	['sku' => 'REL-A', 'supplier' => '20001', 'suppliersku' => 'K-4711', 'isdefault' => '1', 'cost' => '812.5000', 'currency' => 'EUR', 'minorderqty' => '1.0000', 'deliverydays' => '10', 'validfrom' => '2027-01-01', 'validuntil' => null, 'notes' => null],
	['sku' => 'REL-A', 'supplier' => '20002', 'suppliersku' => 'CH-0815', 'isdefault' => '0', 'cost' => '835.5000', 'currency' => 'EUR', 'minorderqty' => '2.0000', 'deliverydays' => null, 'validfrom' => null, 'validuntil' => '2027-12-31', 'notes' => 'Nur auf Anfrage']], 'Saved suppliers: '.json_encode($supStored()));
// The log holds counts only: no supplier number, price or note.
$entries = array_slice($logs(), count($logged));
$counts = json_decode($entries[0]['counts'] ?? '[]', true);
checkImport(count($entries) === 1 && $entries[0]['areas'] === 'supplier' && $counts['createdSuppliers'] === 2 && $counts === array_filter($preview['summary'], 'is_int')
	&& !preg_match('/20001|812|K-4711/', $entries[0]['counts'].$entries[0]['modes'].$entries[0]['areas']), 'Suppliers import log: '.json_encode($entries));
// The same file again writes nothing and leaves no entry.
$stored = $supStored(); $logged = $logs(); $writes = $adapter->writes;
$preview = sheetImport($book, $map);
checkImport($preview['summary']['unchangedSuppliers'] === 2 && !$preview['summary']['createdSuppliers'] && !$preview['summary']['changedSuppliers'] && $adapter->writes === $writes && $logs() === $logged && $supStored() === $stored,
	'Unchanged suppliers written: '.json_encode($preview['summary']));
// A missing column keeps the stored value; the new usual supplier takes the mark from the other.
[$book, $map] = $supSheet([['REL-A', '20001', '0'], ['REL-A', '20002', '1']], ['sku', 'supplier', 'isdefault']);
$preview = sheetImport($book, $map);
$stored = $supStored();
checkImport($preview['summary']['changedSuppliers'] === 2 && array_column($stored, 'isdefault') === ['0', '1'] && array_column($stored, 'cost') === ['812.5000', '835.5000'] && $stored[1]['notes'] === 'Nur auf Anfrage', 'Usual supplier or kept values: '.json_encode($stored));
// A file default on an item whose stored usual supplier the file does not list takes the mark as well.
[$book, $map] = $supSheet([['REL-A', '20001', '1']], ['sku', 'supplier', 'isdefault']);
$preview = sheetImport($book, $map);
checkImport($preview['summary']['retainedSuppliers'] === 1 && array_column($supStored(), 'isdefault') === ['1', '0'], 'Default from a partial file: '.json_encode($supStored()));
// Conflicts: an ambiguous, removed, foreign or unknown number, two usual suppliers or the same supplier twice for one item,
// invalid values and unknown items. Nothing is written and no contact is created.
$contacts = (int)$adapter->fetchOne('SELECT COUNT(*) FROM contact');
[$book, $map] = $supSheet([['REL-A', '20003'], ['REL-A', '20004'], ['REL-A', '20005'], ['REL-A', '99999'], ['REL-B', '20001', '', '1'], ['REL-B', '20002', '', 'ja'], ['REL-C', '20001'], ['REL-C', '20001'],
	['REL-E', '20001', '', 'vielleicht'], ['REL-E', '20002', '', '', '-1', 'EUR'], ['REL-NONE', '20001'], ['REL-D', '20001', '', '', '5', ''], ['REL-D', '20002', '', '', '1.234,50', 'EUR'],
	['REL-B', '20003'], ['REL-C', '20002', '', '', '', '', '', '', '2028-01-01', '2027-01-01'], ['', '20001'], ['REL-E', '']]);
$reasons = sheetReasons($book, $map);
$expected = ['supplier:supplier_ambiguous', 'supplier:supplier_missing', 'supplier:supplier_missing', 'supplier:supplier_missing', 'isdefault:supplier_default_twice', 'supplier:supplier_duplicate', 'isdefault:supplier_default',
	'cost:supplier_number', 'sku:reference_missing', 'cost:supplier_currency', 'cost:decimal_thousands', 'supplier:supplier_ambiguous', 'validuntil:supplier_period', 'sku:required', 'supplier:required'];
sort($reasons); sort($expected);
checkImport($reasons === $expected && (int)$adapter->fetchOne('SELECT COUNT(*) FROM contact') === $contacts, 'Supplier conflicts: '.json_encode($reasons));
// Without the right to edit purchase prices or to view contacts the whole sheet is refused.
$stored = $supStored();
foreach([['items' => json_encode(['item' => ['view', 'edit']]), 'contacts' => json_encode([])], ['items' => json_encode(['item' => ['view', 'edit'], 'purchaseprice' => ['view']]), 'contacts' => json_encode(['contact' => ['view']])]] as $rights) {
	$adapter->update('permission', $rights, 'userid = 11');
	[$book, $map] = $supSheet([['REL-A', '20001'], ['REL-B', '20002']], ['sku', 'supplier']);
	checkImport(sheetReasons($book, $map) === ['supplier:supplier_right', 'supplier:supplier_right'] && $supStored() === $stored, 'Suppliers imported without the rights: '.json_encode($rights));
}
$adapter->update('permission', ['items' => json_encode(['item' => ['view', 'edit']]), 'contacts' => json_encode(['contact' => ['view']])], 'userid = 11');
// A change of the stored suppliers between preview and confirmation refuses the confirmation.
[$book, $map] = $supSheet([['REL-A', '20001', '', '', '900', 'EUR']]);
$preview = $import->process($book, $map);
$adapter->update('itemsupplier', ['notes' => 'Inzwischen geändert'], 'contactid = 9102');
$stored = $supStored();
try { $import->process($book, $map, $preview['fingerprint']); $refused = false; }
catch(InvalidArgumentException $e) { $refused = $e->getMessage() === 'ITEMS_EXCEL_CHANGED'; }
checkImport($refused && $supStored() === $stored, 'A changed supplier list was imported from an older preview');
// Replacing removes the stored suppliers of the listed items the file does not list; a supplier whose contact can no
// longer be read stays and is counted. Adding keeps them.
$adapter->insert('itemsupplier', ['clientid' => 7, 'itemid' => $relId('REL-A'), 'contactid' => 9105, 'isdefault' => 0, 'created' => date('Y-m-d H:i:s'), 'createdby' => 11, 'deleted' => 0]);
[$book, $map] = $supSheet([['REL-A', '20002']], ['sku', 'supplier']);
$preview = $import->process($book, $map);
checkImport($preview['summary']['retainedSuppliers'] === 1 && !$preview['summary']['removedSuppliers'] && !$preview['summary']['unresolvedSuppliers'] && $preview['modes']['suppliers'] === 'add', 'Suppliers kept by add: '.json_encode($preview['summary']));
$preview = $import->process($book, $map, null, [], false, ['suppliers' => 'replace']);
checkImport($supSummary($preview['summary']) === ['suppliers' => 1, 'supplierLists' => 1, 'createdSuppliers' => 0, 'changedSuppliers' => 0, 'unchangedSuppliers' => 1, 'retainedSuppliers' => 0, 'removedSuppliers' => 1, 'unresolvedSuppliers' => 1], 'Replace preview: '.json_encode($preview['summary']));
$import->process($book, $map, $preview['fingerprint'], [], false, ['suppliers' => 'replace']);
checkImport(array_column($supStored(), 'supplier') === ['20002', '20004'] && (int)$adapter->fetchOne('SELECT COUNT(*) FROM itemsupplier WHERE clientid = 7 AND deleted = 0 AND contactid = 9105') === 1
	&& (int)$adapter->fetchOne('SELECT COUNT(*) FROM itemsupplier WHERE clientid = 7 AND deleted = 1 AND contactid = 9101') === 1, 'Replaced suppliers: '.json_encode($supStored()));
// A supplier stored twice for an item is a conflict, not a guess.
foreach([1, 2] as $copy) $adapter->insert('itemsupplier', ['clientid' => 7, 'itemid' => $relId('REL-E'), 'contactid' => 9101, 'isdefault' => 0, 'created' => date('Y-m-d H:i:s'), 'createdby' => 11, 'deleted' => 0]);
[$book, $map] = $supSheet([['REL-E', '20001', 'X-1']], ['sku', 'supplier', 'suppliersku']);
checkImport(sheetReasons($book, $map) === ['supplier:supplier_stored_twice'], 'A supplier stored twice was updated');
// Suppliers of an item new in the file are written with the created item.
[$book, $map] = sheetWorkbook(['Artikel' => [['sku', 'title'], ['SUP-NEW', 'Neu']], 'Lieferanten' => [['sku', 'supplier', 'isdefault'], ['SUP-NEW', '20002', '1']]]);
$preview = sheetImport($book, $map);
checkImport($preview['summary']['newItems'] === 1 && $preview['summary']['createdSuppliers'] === 1 && in_array(['SUP-NEW', '20002', '1'], array_map(static fn($row) => [$row['sku'], $row['supplier'], $row['isdefault']], $supStored()), true), 'Suppliers of a new item: '.json_encode($supStored()));
// PE-4f: the supplier terms sheet. Terms of suppliers by contact number and scope name, written through
// Items_Service_SupplierTerms inside the import transaction; only with the rights to edit purchase prices and view contacts.
foreach([9201 => ['Hersteller T', 7], 9202 => ['Doppel', 7], 9203 => ['Doppel', 7], 9204 => ['Fremd', 8]] as $id => [$name, $tenant]) $adapter->insert('manufacturer', ['id' => $id, 'name' => $name, 'clientid' => $tenant]);
$adapter->insert('brand', ['id' => 9301, 'name' => 'Marke T', 'clientid' => 7]);
foreach([9401 => [0, 'Kälte', 'item'], 9402 => [9401, 'Verflüssiger', 'item'], 9403 => [0, 'Shopkat', 'shop']] as $id => [$parent, $title, $type]) $adapter->insert('category', ['id' => $id, 'parentid' => $parent, 'title' => $title, 'type' => $type, 'shopid' => 0, 'clientid' => 7]);
$adapter->update('item', ['manufacturerid' => 9201, 'brandid' => 9301, 'catid' => 9402], ['clientid = ?' => 7, 'sku = ?' => 'REL-A']);
// A contact of the tenant that supplies no item yet, and a term of another tenant that no import of tenant 7 touches.
$adapter->insert('contact', ['id' => 9107, 'contactid' => '20006', 'name1' => 'Lieferant 20006', 'catid' => 0, 'clientid' => 7, 'deleted' => 0]);
$adapter->insert('supplierterms', ['clientid' => 8, 'contactid' => 9106, 'type' => 'discount', 'value' => 4, 'created' => date('Y-m-d H:i:s'), 'createdby' => 11, 'deleted' => 0]);
$termHeader = ['supplier', 'manufacturer', 'brand', 'category', 'type', 'value', 'currency', 'validfrom', 'validuntil', 'notes'];
$termSheet = static fn(array $rows, ?array $header = null, string $name = 'Konditionen'): array => sheetWorkbook([$name => array_merge([$header ?? $termHeader], $rows)]);
$termStored = static fn(): array => $adapter->fetchAll('SELECT c.contactid AS supplier, t.manufacturerid, t.brandid, t.catid, t.type, t.value, t.currency, t.validfrom, t.validuntil, t.notes FROM supplierterms t JOIN contact c ON c.id = t.contactid WHERE t.clientid = 7 AND t.deleted = 0 ORDER BY t.id');
$termSummary = static fn(array $summary): array => array_intersect_key($summary, array_flip(['terms', 'termLists', 'createdTerms', 'changedTerms', 'unchangedTerms', 'retainedTerms', 'removedTerms', 'removedTermLists']));
$purchase = static fn(): array => [$supStored(), $adapter->fetchPairs('SELECT sku, cost FROM item WHERE clientid = 7 ORDER BY sku')];
$foreign = $adapter->fetchAll('SELECT * FROM supplierterms WHERE clientid = 8');
// Detection: by sheet name, or an unnamed sheet with the required columns; such a sheet is no suppliers or item sheet.
foreach(['Konditionen', 'terms', 'Tabelle1'] as $name) {
	[$book, $map] = $termSheet([['20002', 'discount', '5']], ['supplier', 'type', 'value'], $name);
	checkImport($map['term'] === $name && $map['supplier'] === '' && $map['item'] === '' && $book['areas']['term']['state'] === 'detected', 'Terms sheet '.$name.' detected as '.json_encode($map));
}
// A preview writes nothing; the confirmation writes all four scopes with a comma decimal, a lower case currency and the
// read-only supplier name; a discount keeps no currency.
[$book, $map] = $termSheet([['20002', '', '', '', 'discount', '12,5', 'EUR', '2027-01-01', '', ' Rahmen ', 'Lieferant 20002'], ['20002', 'Hersteller T', '', '', 'discount', '5', '', '', '', ''],
	['20002', '', '', 'Kälte > Verflüssiger', 'net', '99.5', 'eur', '', '31.12.2027', ''], ['20001', '', 'Marke T', '', 'discount', '3', '', '', '', '']], array_merge($termHeader, ['suppliername']));
$before = $purchase(); $logged = $logs(); $writes = $adapter->writes;
$preview = $import->process($book, $map);
checkImport(!$preview['saved'] && $termStored() === [] && $adapter->writes === $writes && $logs() === $logged, 'Terms preview wrote data');
checkImport($termSummary($preview['summary']) === ['terms' => 4, 'termLists' => 2, 'createdTerms' => 4, 'changedTerms' => 0, 'unchangedTerms' => 0, 'retainedTerms' => 0, 'removedTerms' => 0, 'removedTermLists' => 0], 'Terms preview counts: '.json_encode($preview['summary']));
$import->process($book, $map, $preview['fingerprint']);
$expected = [['supplier' => '20002', 'manufacturerid' => null, 'brandid' => null, 'catid' => null, 'type' => 'discount', 'value' => '12.5000', 'currency' => null, 'validfrom' => '2027-01-01', 'validuntil' => null, 'notes' => 'Rahmen'],
	['supplier' => '20002', 'manufacturerid' => '9201', 'brandid' => null, 'catid' => null, 'type' => 'discount', 'value' => '5.0000', 'currency' => null, 'validfrom' => null, 'validuntil' => null, 'notes' => null],
	['supplier' => '20002', 'manufacturerid' => null, 'brandid' => null, 'catid' => '9402', 'type' => 'net', 'value' => '99.5000', 'currency' => 'EUR', 'validfrom' => null, 'validuntil' => '2027-12-31', 'notes' => null],
	['supplier' => '20001', 'manufacturerid' => null, 'brandid' => '9301', 'catid' => null, 'type' => 'discount', 'value' => '3.0000', 'currency' => null, 'validfrom' => null, 'validuntil' => null, 'notes' => null]];
checkImport($termStored() === $expected && $purchase() === $before, 'Saved terms or changed purchase data: '.json_encode($termStored()));
// The log holds counts only; the terms are visible on the suppliers tab of the item they apply to.
$entries = array_slice($logs(), count($logged));
$counts = json_decode($entries[0]['counts'] ?? '[]', true);
checkImport(count($entries) === 1 && $entries[0]['areas'] === 'term' && $counts['createdTerms'] === 4 && !preg_match('/20002|12\.5|Rahmen/', $entries[0]['counts'].$entries[0]['modes'].$entries[0]['areas']), 'Terms import log: '.json_encode($entries));
checkImport(count((new Items_Service_SupplierTerms())->forItem($relId('REL-A'))) === 3, 'Imported terms not shown on the item');
// The same file again writes nothing and leaves no entry.
$logged = $logs(); $writes = $adapter->writes;
$preview = sheetImport($book, $map);
checkImport($preview['summary']['unchangedTerms'] === 4 && !$preview['summary']['createdTerms'] && !$preview['summary']['changedTerms'] && $adapter->writes === $writes && $logs() === $logged && $termStored() === $expected, 'Unchanged terms written: '.json_encode($preview['summary']));
// A missing column keeps the stored value; an empty cell clears it; terms the file does not list stay with 'add'.
[$book, $map] = $termSheet([['20002', '', 'discount', '13', '2027-01-01'], ['20002', 'Kälte > Verflüssiger', 'net', '98', '']], ['supplier', 'category', 'type', 'value', 'validfrom']);
$preview = sheetImport($book, $map);
$stored = $termStored();
checkImport($termSummary($preview['summary']) === ['terms' => 2, 'termLists' => 1, 'createdTerms' => 0, 'changedTerms' => 2, 'unchangedTerms' => 0, 'retainedTerms' => 1, 'removedTerms' => 0, 'removedTermLists' => 0]
	&& $stored[0]['value'] === '13.0000' && $stored[0]['notes'] === 'Rahmen' && $stored[2]['currency'] === 'EUR' && $stored[2]['validuntil'] === '2027-12-31', 'Kept term values: '.json_encode([$preview['summary'], $stored]));
[$book, $map] = $termSheet([['20002', '', 'discount', '13', '2027-01-01', '']], ['supplier', 'category', 'type', 'value', 'validfrom', 'notes']);
sheetImport($book, $map);
checkImport($termStored()[0]['notes'] === null, 'An empty note did not clear the stored one');
// Conflicts: an ambiguous, removed, foreign or unknown number, a contact that supplies no item, two scopes, unknown,
// ambiguous, foreign or shop scopes, invalid values and the same term twice. Nothing is written and no contact is created.
$contacts = (int)$adapter->fetchOne('SELECT COUNT(*) FROM contact');
[$book, $map] = $termSheet([['20003', '', '', '', 'discount', '1'], ['20004', '', '', '', 'discount', '1'], ['20005', '', '', '', 'discount', '1'], ['99999', '', '', '', 'discount', '1'], ['20006', '', '', '', 'discount', '1'],
	['20002', 'Hersteller T', 'Marke T', '', 'discount', '1'], ['20002', 'Fremd', '', '', 'discount', '1'], ['20002', 'Doppel', '', '', 'discount', '1'], ['20002', '', '', 'Shopkat', 'discount', '1'], ['20002', '', '', 'Kälte > Fehlt', 'discount', '1'],
	['20002', '', '', '', 'bonus', '1'], ['20002', '', '', '', 'discount', '0'], ['20002', '', '', '', 'discount', '150'], ['20002', '', '', '', 'net', '-1', 'EUR'], ['20002', '', '', '', 'net', '5', ''], ['20002', '', '', '', 'net', '1.234,50', 'EUR'],
	['20002', '', '', '', 'net', '5', 'EUR', '2028-01-01', '2027-01-01'], ['20002', '', '', '', 'net', '5', 'EUR', 'morgen'], ['20001', '', '', '', 'net', '10', 'EUR', '2027-05-01'], ['20001', '', '', '', 'net', '11', 'EUR', '2027-05-01'], ['', '', '', '', 'discount', '1']]);
$reasons = sheetReasons($book, $map);
$expected = ['supplier:supplier_ambiguous', 'supplier:supplier_missing', 'supplier:supplier_missing', 'supplier:supplier_missing', 'supplier:terms_supplier', 'brand:terms_scope_twice', 'manufacturer:reference_missing', 'manufacturer:reference_ambiguous',
	'category:category_missing', 'category:category_missing', 'type:terms_type', 'value:terms_value', 'value:terms_value', 'value:terms_value', 'currency:terms_currency', 'value:decimal_thousands', 'validuntil:supplier_period', 'validfrom:supplier_date', 'supplier:terms_duplicate', 'supplier:required'];
sort($reasons); sort($expected);
checkImport($reasons === $expected && (int)$adapter->fetchOne('SELECT COUNT(*) FROM contact') === $contacts, 'Term conflicts: '.json_encode($reasons));
// Without the right to edit purchase prices or to view contacts the whole sheet is refused.
$stored = $termStored();
foreach([['items' => json_encode(['item' => ['view', 'edit']]), 'contacts' => json_encode([])], ['items' => json_encode(['item' => ['view', 'edit'], 'purchaseprice' => ['view']]), 'contacts' => json_encode(['contact' => ['view']])]] as $rights) {
	$adapter->update('permission', $rights, 'userid = 11');
	[$book, $map] = $termSheet([['20002', 'discount', '1'], ['20001', 'net', '2']], ['supplier', 'type', 'value']);
	checkImport(sheetReasons($book, $map) === ['supplier:terms_right', 'supplier:terms_right'] && $termStored() === $stored, 'Terms imported without the rights: '.json_encode($rights));
}
$adapter->update('permission', ['items' => json_encode(['item' => ['view', 'edit']]), 'contacts' => json_encode(['contact' => ['view']])], 'userid = 11');
// A change of the stored terms between preview and confirmation refuses the confirmation.
[$book, $map] = $termSheet([['20002', 'Hersteller T', 'discount', '6']], ['supplier', 'manufacturer', 'type', 'value']);
$preview = $import->process($book, $map);
$adapter->update('supplierterms', ['notes' => 'Inzwischen geändert'], ['clientid = ?' => 7, 'manufacturerid = ?' => 9201]);
$stored = $termStored();
try { $import->process($book, $map, $preview['fingerprint']); $refused = false; } catch(InvalidArgumentException $e) { $refused = $e->getMessage() === 'ITEMS_EXCEL_CHANGED'; }
checkImport($refused && $termStored() === $stored, 'A changed term list was imported from an older preview');
// Replacing removes, as history, the stored terms of the listed suppliers the file does not list; other suppliers' terms
// and those of another tenant stay, and so does a term whose manufacturer is not the tenant's, which no export lists.
$adapter->insert('supplierterms', ['clientid' => 7, 'contactid' => 9102, 'manufacturerid' => 999999, 'type' => 'discount', 'value' => 4, 'created' => date('Y-m-d H:i:s'), 'createdby' => 11, 'deleted' => 0]);
$unlisted = (int)$adapter->lastInsertId();
[$book, $map] = $termSheet([['20002', 'discount', '13', '2027-01-01']], ['supplier', 'type', 'value', 'validfrom']);
$preview = $import->process($book, $map, null, [], false, ['terms' => 'replace']);
checkImport($termSummary($preview['summary']) === ['terms' => 1, 'termLists' => 1, 'createdTerms' => 0, 'changedTerms' => 0, 'unchangedTerms' => 1, 'retainedTerms' => 1, 'removedTerms' => 2, 'removedTermLists' => 1], 'Terms replace preview: '.json_encode($preview['summary']));
$import->process($book, $map, $preview['fingerprint'], [], false, ['terms' => 'replace']);
checkImport(array_map(static fn(array $term): string => $term['supplier'].'/'.$term['manufacturerid'], $termStored()) === ['20002/', '20001/', '20002/999999']
	&& (int)$adapter->fetchOne('SELECT COUNT(*) FROM supplierterms WHERE clientid = 7 AND deleted = 1 AND modifiedby = 11') === 2
	&& $adapter->fetchAll('SELECT * FROM supplierterms WHERE clientid = 8') === $foreign && $purchase() === $before, 'Replaced terms: '.json_encode($termStored()));
$adapter->delete('supplierterms', ['id = ?' => $unlisted]);
// A term stored twice is a conflict, not a guess.
foreach([1, 2] as $copy) $adapter->insert('supplierterms', ['clientid' => 7, 'contactid' => 9101, 'type' => 'net', 'value' => 7, 'currency' => 'EUR', 'created' => date('Y-m-d H:i:s'), 'createdby' => 11, 'deleted' => 0]);
[$book, $map] = $termSheet([['20001', 'net', '8', 'EUR']], ['supplier', 'type', 'value', 'currency']);
checkImport(sheetReasons($book, $map) === ['supplier:terms_stored_twice'], 'A term stored twice was updated');
$adapter->update('supplierterms', ['deleted' => 1], ['clientid = ?' => 7, 'contactid = ?' => 9101, 'type = ?' => 'net']);
// A file that makes a contact the supplier of an item may give its terms as well: the suppliers are written first.
[$book, $map] = sheetWorkbook(['Lieferanten' => [['sku', 'supplier'], ['REL-B', '20006']], 'Konditionen' => [['supplier', 'type', 'value'], ['20006', 'discount', '2']]]);
$preview = sheetImport($book, $map);
checkImport($preview['summary']['createdSuppliers'] === 1 && $preview['summary']['createdTerms'] === 1 && array_column($termStored(), 'supplier') === ['20002', '20001', '20006'], 'Terms of a new supplier of the same file: '.json_encode([$preview['summary'], $termStored()]));
// Model names (P-A): the column adds aliases of type model and never removes one; a name another item of the same
// manufacturer and series has or gets in the file is held back with a notice, other manufacturers and tenants do not count.
$aliases = static fn(string $sku, int $tenant = 7): array => $adapter->fetchCol("SELECT a.value FROM itemalias a JOIN item i ON i.id = a.itemid AND i.clientid = a.clientid WHERE i.sku = ? AND a.clientid = ? AND a.type = 'model' AND a.deleted = 0 ORDER BY a.id", [$sku, $tenant]);
$aliasRows = static fn() => $adapter->fetchAll('SELECT * FROM itemalias ORDER BY id');
$modelHeld = static fn(array $preview): array => array_map(static fn(array $notice): string => $notice['identifier'].':'.$notice['context']['name'].'<'.$notice['context']['items'], array_values(array_filter($preview['notices']['notices'], static fn(array $notice): bool => $notice['reason'] === 'model_name_held')));
sheetImport(...sheetWorkbook(['Artikel' => [['sku', 'title', 'manufacturerid'], ['ALIAS-A', 'Modell A', '1'], ['ALIAS-B', 'Modell B', '1'], ['ALIAS-D', 'Modell D', '9201']]]));
[$book, $map] = sheetWorkbook(['Artikel' => [['sku', 'modelnames'], ['ALIAS-A', ' 12 ;MX 12; mx 12;'], ['ALIAS-B', '']]]);
$before = productSnapshot(); $stored = $aliasRows(); $writes = $adapter->writes;
$preview = $import->process($book, $map);
$other = array_values(array_filter($preview['changes']['other'], static fn(array $entry): bool => $entry['field'] === 'modelnames'));
checkImport(!$preview['saved'] && $adapter->writes === $writes && $aliasRows() === $stored && productSnapshot() === $before, 'Model name preview wrote data');
checkImport($preview['summary']['newModelNames'] === 2 && $preview['summary']['heldModelNames'] === 0 && $preview['summary']['unchangedItems'] === 2
	&& array_map(static fn(array $entry): array => [$entry['sku'], $entry['old'], $entry['new']], $other) === [['ALIAS-A', '', '12; MX 12']] && $preview['changes']['fields']['modelnames']['changed'] === 1, 'Model name preview: '.json_encode([$preview['summary'], $other]));
$import->process($book, $map, $preview['fingerprint']);
checkImport($aliases('ALIAS-A') === ['12', 'MX 12'] && $aliases('ALIAS-B') === [] && (int)$adapter->fetchOne("SELECT COUNT(*) FROM itemalias WHERE clientid = 7 AND createdby = 11 AND source IS NULL AND validfrom IS NULL") === 2, 'Model names not stored: '.json_encode($aliasRows()));
// The same file again adds nothing; a cell without a stored name keeps it, as does a missing column.
$stored = $aliasRows();
$preview = sheetImport($book, $map);
checkImport($preview['summary']['newModelNames'] === 0 && !array_filter($preview['changes']['other'], static fn(array $entry): bool => $entry['field'] === 'modelnames') && $aliasRows() === $stored, 'Repeated model names wrote: '.json_encode($preview['summary']));
$preview = sheetImport(...sheetWorkbook(['Artikel' => [['sku', 'modelnames'], ['ALIAS-A', '12']]]));
sheetImport(...sheetWorkbook(['Artikel' => [['sku', 'title'], ['ALIAS-A', 'Modell A']]]));
checkImport($preview['summary']['newModelNames'] === 0 && $aliasRows() === $stored, 'A cell without a stored model name removed it');
// A name of another item of the manufacturer and series is held; another manufacturer and another tenant do not count.
$adapter->insert('item', ['catid' => 0, 'shopid' => 0, 'sku' => 'ALIAS-F', 'title' => 'Fremd', 'manufacturerid' => 1, 'clientid' => 8]);
$adapter->insert('itemalias', ['clientid' => 8, 'itemid' => (int)$adapter->lastInsertId(), 'type' => 'model', 'value' => '14', 'created' => '2027-01-01 08:00:00']);
[$book, $map] = sheetWorkbook(['Artikel' => [['sku', 'modelnames'], ['ALIAS-B', 'mx 12; 14'], ['ALIAS-D', '12']]]);
$preview = sheetImport($book, $map);
checkImport($preview['summary']['newModelNames'] === 2 && $preview['summary']['heldModelNames'] === 1 && $modelHeld($preview) === ['ALIAS-B:mx 12<ALIAS-A']
	&& $aliases('ALIAS-B') === ['14'] && $aliases('ALIAS-D') === ['12'] && $aliases('ALIAS-A') === ['12', 'MX 12'] && $aliases('ALIAS-F', 8) === ['14'], 'Held model names: '.json_encode([$preview['summary'], $preview['notices'], $aliasRows()]));
// A name the file gives to two items of the scope is given to neither; a new item gets its names under its new id.
[$book, $map] = sheetWorkbook(['Artikel' => [['sku', 'title', 'manufacturerid', 'modelnames'], ['ALIAS-B', 'Modell B', '1', '20'], ['ALIAS-C', 'Modell C', '1', '20'], ['ALIAS-E', 'Modell E', '1', '30; 31']]]);
$preview = sheetImport($book, $map);
checkImport($preview['summary']['newItems'] === 2 && $preview['summary']['newModelNames'] === 2 && $preview['summary']['heldModelNames'] === 2 && $modelHeld($preview) === ['ALIAS-B:20<ALIAS-C', 'ALIAS-C:20<ALIAS-B']
	&& $aliases('ALIAS-B') === ['14'] && $aliases('ALIAS-C') === [] && $aliases('ALIAS-E') === ['30', '31'], 'Model names of the same file: '.json_encode([$preview['summary'], $preview['notices'], $aliasRows()]));
// A name longer than an alias may be is an error of its row; nothing is written.
[$book, $map] = sheetWorkbook(['Artikel' => [['sku', 'modelnames'], ['ALIAS-B', '15; '.str_repeat('L', 256)]]]);
checkImport(sheetReasons($book, $map) === ['modelnames:model_name_long'], 'A long model name was accepted');
// A name given to another item of the scope between preview and confirmation refuses the confirmation.
[$book, $map] = sheetWorkbook(['Artikel' => [['sku', 'modelnames'], ['ALIAS-B', '40']]]);
$preview = $import->process($book, $map);
(new Items_Service_ItemAlias())->add((int)$adapter->fetchOne("SELECT id FROM item WHERE sku = 'ALIAS-A' AND clientid = 7 AND deleted = 0"), 'model', '40');
$stored = $aliasRows();
try { $import->process($book, $map, $preview['fingerprint']); $refused = false; } catch(InvalidArgumentException $e) { $refused = $e->getMessage() === 'ITEMS_EXCEL_CHANGED'; }
checkImport($refused && $aliasRows() === $stored, 'A model name was given to a second item from an older preview');
// Leave a small real upload fixture for the isolated HTTP/browser tests.
excelFixture(dirname($socket).'/http-workbook.xlsx');
// Optional-area, multi-sheet error and rounding uploads for the HTTP/browser tests (synthetic data only).
excelFixture(dirname($socket).'/http-two-areas.xls', 'Xls', static function($book) {
	$book->getSheet(0)->setTitle('items')->setCellValueExplicit('A4', 'HTTP-TWO', 's');
	$book->getSheet(1)->setTitle('attributes')->setCellValueExplicit('A2', 'HTTP-TWO', 's');
	$book->removeSheetByIndex(2);
	$book->createSheet()->setTitle('sql')->setCellValue('A1', 'helper');
});
excelFixture(dirname($socket).'/http-invalid-option.xlsx', 'Xlsx', static function($book) { $book->getSheet(2)->setCellValue('A1', 'sku'); });
excelFixture(dirname($socket).'/http-errors.xlsx', 'Xlsx', static function($book) {
	$book->getSheet(0)->setCellValueExplicit('C4', '1.23456', 's');
	foreach(['PHE6500-79', 'PHE6500-155'] as $offset => $missing) for($i = 0; $i < 8; $i++) $book->getSheet(1)->fromArray([$missing, 'Wert '.$i, (string)$i, 'Technik', (string)$i], null, 'A'.(3 + $offset * 8 + $i));
	$book->getSheet(2)->setCellValue('B3', 'OPT1')->setCellValue('D3', 'Gruppe 1');
});
excelFixture(dirname($socket).'/http-rounding.xlsx', 'Xlsx', static function($book) { $book->getSheet(0)->setCellValue('C4', '=10+0.123456'); });
// Item sheet only, with an empty price cell of the existing item: the stored price is kept unless clearing is chosen.
excelFixture(dirname($socket).'/http-keep.xlsx', 'Xlsx', static function($book) { $book->getSheet(0)->setCellValue('C4', null); $book->removeSheetByIndex(2); $book->removeSheetByIndex(1); });
// A changed attribute value of the existing item: the preview names it with its old and new value (L4).
excelFixture(dirname($socket).'/http-values.xlsx', 'Xlsx', static function($book) { $book->getSheet(1)->setCellValueExplicit('E2', '13,5', 's'); });
// Header-only attribute and option sheets: the lists of the existing item may be emptied in the preview (L8).
excelFixture(dirname($socket).'/http-empty.xlsx', 'Xlsx', static function($book) { $book->getSheet(1)->removeRow(2); $book->getSheet(2)->removeRow(2, 2); });
// The item sheet and a relations sheet: one accessory and one successor of the existing item.
excelFixture(dirname($socket).'/http-relations.xlsx', 'Xlsx', static function($book) { $book->removeSheetByIndex(2); $book->removeSheetByIndex(1); $book->createSheet()->setTitle('Beziehungen')->fromArray([['sku', 'type', 'relatedsku', 'validfrom', 'validuntil', 'note', 'approved'], ['000123', 'accessory', 'REL-B', '', '', 'Passt', ''], ['000123', 'successor', 'REL-C', '', '', '', '1']], null, 'A1'); });
// The item sheet and a suppliers sheet: the usual supplier and a second one of the existing item.
excelFixture(dirname($socket).'/http-suppliers.xlsx', 'Xlsx', static function($book) { $book->removeSheetByIndex(2); $book->removeSheetByIndex(1); $book->createSheet()->setTitle('Lieferanten')->fromArray([['sku', 'supplier', 'suppliersku', 'isdefault', 'cost', 'currency'], ['000123', '20001', 'K-4711', 'ja', '10', 'EUR'], ['000123', '20002', '', 'nein', '12,5', 'EUR']], null, 'A1');
	// With the terms of one supplier: a net price from March.
	$book->createSheet()->setTitle('Konditionen')->fromArray([['supplier', 'manufacturer', 'brand', 'category', 'type', 'value', 'currency', 'validfrom'], ['20001', '', '', '', 'net', '42', 'EUR', '2027-03-01']], null, 'A1'); });
// Doubtful codes of the item: GTIN, country of origin and customs tariff number are notices of the preview.
excelFixture(dirname($socket).'/http-codes.xlsx', 'Xlsx', static function($book) { $book->getSheet(0)->fromArray(['sku', 'gtin', 'origincountry', 'ctn'], null, 'A3')->fromArray(['000123', '4006381333932', 'XX', '1234'], null, 'A4')->removeColumn('E', 4); $book->removeSheetByIndex(2); $book->removeSheetByIndex(1); });
// A price of 0 is a striking price change of the preview.
// Translated texts for the HTTP preview: an English website of the tenant and a stored English meta title of 000123,
// which the empty cell keeps, while the shop title changes.
$adapter->insert('shop', ['title' => 'Website en_US', 'url' => '', 'language' => 'en_US', 'clientid' => 7]);
$adapter->insert('itemtext', ['clientid' => 7, 'itemid' => (int)$adapter->fetchOne("SELECT id FROM item WHERE sku = '000123' AND clientid = 7 AND deleted = 0"), 'language' => 'en_US', 'shopid' => 0, 'metatitle' => 'Meta EN', 'created' => '2027-01-01 08:00:00']);
excelFixture(dirname($socket).'/http-texts.xlsx', 'Xlsx', static function($book) { $book->getSheet(0)->fromArray(['sku', 'shoptitle:en_US', 'metatitle:en_US'], null, 'A3')->fromArray(['000123', 'Chiller EN'], null, 'A4')->setCellValue('C4', null)->removeColumn('D', 3); $book->removeSheetByIndex(2); $book->removeSheetByIndex(1); });
// The read-only attribute templates of an export (PD-02 P4) beside the import sheets: named once, never imported.
// An AI export: its read-only templates sheet and the note that new and changed values are stored as from AI.
excelFixture(dirname($socket).'/http-templates.xlsx', 'Xlsx', static function($book) { $sheet = $book->createSheet(); $sheet->setTitle('Merkmalsvorlagen'); $sheet->fromArray([['group', 'attrkey', 'sku', 'title'], ['Kälte', 'refrigerant', '000123', 'Kältemittel']]);
	$book->getProperties()->setCustomProperty(Items_Service_ProductWorkbook::PROPERTY, json_encode(['format' => Items_Service_ProductWorkbook::PROPERTY, 'version' => 1, 'profile' => 'ai'])); });
excelFixture(dirname($socket).'/http-deviation.xlsx', 'Xlsx', static function($book) { $book->getSheet(0)->fromArray(['sku', 'price'], null, 'A3')->fromArray(['000123', '0'], null, 'A4')->removeColumn('C', 4); $book->removeSheetByIndex(2); $book->removeSheetByIndex(1); });
// The item is on the website of the CSV tests' shop; clearing its shop category takes its address off the website.
$adapter->update('item', ['shopid' => 1, 'shopcatid' => 101], ["sku = '000123'", 'clientid = 7']);
(new Admin_Model_DbTable_Slug())->saveSlug('shops', 'item', 1, 101, (int)$adapter->fetchOne("SELECT id FROM item WHERE sku = '000123' AND clientid = 7 AND deleted = 0"), 'http-address-product');
excelFixture(dirname($socket).'/http-address.xlsx', 'Xlsx', static function($book) { $book->getSheet(0)->fromArray(['sku', 'shopcatid'], null, 'A3')->fromArray(['000123'], null, 'A4')->removeColumn('C', 4)->setCellValue('B4', null); $book->removeSheetByIndex(2); $book->removeSheetByIndex(1); });
// The shop-enabled item ends and shows only its archive page: one entry in the visibility group of the preview.
$adapter->update('item', ['shopenabled' => 1], ["sku = '000123'", 'clientid = 7']);
excelFixture(dirname($socket).'/http-visibility.xlsx', 'Xlsx', static function($book) { $book->getSheet(0)->fromArray(['sku', 'lifecycle', 'archivepublic', null, null, null], null, 'A3')->fromArray(['000123', 'discontinued', '1', null, null, null], null, 'A4'); $book->removeSheetByIndex(2); $book->removeSheetByIndex(1); });
// Model names of 000123 for the HTTP preview: one is added, one held back because another item of its manufacturer and
// series has it.
$scope = $adapter->fetchRow("SELECT manufacturerid, seriesid FROM item WHERE sku = '000123' AND clientid = 7 AND deleted = 0");
$adapter->update('item', $scope, ["sku = 'ALIAS-C'", 'clientid = 7']);
$adapter->insert('itemalias', ['clientid' => 7, 'itemid' => (int)$adapter->fetchOne("SELECT id FROM item WHERE sku = 'ALIAS-C' AND clientid = 7 AND deleted = 0"), 'type' => 'model', 'value' => 'HTTP-HELD', 'created' => '2027-01-01 08:00:00']);
sheetWorkbook(['Artikel' => [['sku', 'modelnames'], ['000123', 'MX 7; HTTP-HELD']]]);
copy(dirname($path).'/sheets.xlsx', dirname($socket).'/http-models.xlsx');
echo "PASS: $checks Excel workbook preview, atomicity, identity, replacement, tenant and load checks (+ $csvChecks product and $attributeChecks attribute checks)\n";
