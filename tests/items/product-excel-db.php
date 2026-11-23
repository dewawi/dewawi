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
checkImport($preview['summary']['newItems'] === 1 && $preview['summary']['updatedItems'] === 0 && $preview['summary']['attributes'] === 1 && $preview['summary']['options'] === 2, 'Preview counts incorrect');
$result = $import->process($book, $mapping, $preview['fingerprint']);
checkImport($result['saved'], 'Confirmed workbook did not save');
$actual = workbookBusiness();
checkImport($actual[0]['title'] === 'Gerät 12,5 kW 000123' && $actual[0]['price'] === '12.0468' && $actual[0]['manufacturersku'] === '000042', 'New item placeholders, price or SKU incorrect');
checkImport(count($actual[1]) === 1 && $actual[1][0]['groupTitle'] === 'Technik' && count($actual[2]) === 2 && $actual[2][0]['title'] === 'Zubehör 12,5 kW 1' && $actual[2][0]['quantity'] === '0.0000', 'Attribute/option values or placeholders incorrect');
$id = (int)$adapter->fetchOne("SELECT id FROM item WHERE sku = '000123' AND clientid = 7 AND deleted = 0");
$ids = array_column($optionDb->getPositions($id)->toArray(), 'id');
$preview = $import->process($book, $mapping);
$import->process($book, $mapping, $preview['fingerprint']);
checkImport(array_column($optionDb->getPositions($id)->toArray(), 'id') === $ids && workbookBusiness() === $actual, 'Repeated workbook changed option IDs or business values');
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
$preview = $import->process($imagesBook, $map);
checkImport($preview['summary']['oldImages'] === 10 && $preview['summary']['imageLists'] === 1 && $preview['summary']['removedOptions'] === 1 && $preview['summary']['oldAttributes'] === 1, 'Replacement/deletion preview incorrect');
$import->process($imagesBook, $map, $preview['fingerprint']);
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
		if($phase === 'repeat') checkImport($values === $previousValues, 'Large workbook repeat changed IDs/business values');
		$previousValues = $values;
		printf("EXCEL IMPORT %s %s: preview + confirmation %.3fs, peak %.1f MiB, %d reads, %d writes\n", $format, $phase, microtime(true) - $start, memory_get_peak_usage(true) / 1048576, $adapter->reads - $reads, $adapter->writes - $writes);
	}
}
// Leave a small real upload fixture for the isolated HTTP/browser tests.
excelFixture(dirname($socket).'/http-workbook.xlsx');
echo "PASS: $checks Excel workbook preview, atomicity, identity, replacement, tenant and load checks (+ $csvChecks product and $attributeChecks attribute checks)\n";
