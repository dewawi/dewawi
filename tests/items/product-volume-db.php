<?php

// Volume and round-trip measurement of the product data exchange (PIM-2, PIM-7) with the synthetic MAXA-size catalog of
// fixtures/product-volume.php: workbook read, preview and import, the CSV import of the same files, the export in every
// format, the unchanged re-import of the own export and the second export. Each step reports its time, its peak memory
// above the usage before it and the absolute peak of the process as a VOLUME line; the values are measurements without
// a time limit, under the memory limit of a web request (256M, 512M for the large catalog). The generated files are
// written first and the catalog is compared by streamed hashes, so the test keeps no copy of it in memory. The import is
// also measured as web requests, each in a fresh process (product-volume-request.php), since one long test process keeps
// memory that a request would not hold. The large catalog (product-volume-large-db.php) is exchanged per category,
// because one file of it is over the import limits; its whole export is refused and reported.
// Run with: python3 tests/items/attribute-import-db.py product-volume-db.php
require __DIR__.'/product-roundtrip-db.php';
require __DIR__.'/fixtures/product-volume.php';
$baseChecks = $checks;
$checks = 0;
$volumeSize ??= 'maxa';
$perCategory = $volumeSize !== 'maxa';
$volumeWork = dirname($socket).'/volume';
mkdir($volumeWork, 0700);
$volume = ['size' => $volumeSize, 'php' => PHP_VERSION, 'memory_limit' => ini_get('memory_limit'), 'steps' => []];

// Runs $step and records its wall time, the peak memory above the usage before it, the absolute peak of the process, the
// peak memory the process took from the system (what the memory limit and the Excel reader check) and the database writes; a repeated step (one per category) sums times and writes and keeps the highest peaks.
function volumeStep(string $name, callable $step)
{
	global $volume, $adapter;
	gc_collect_cycles();
	gc_mem_caches();
	memory_reset_peak_usage();
	$base = memory_get_usage();
	$writes = $adapter->writes;
	$start = hrtime(true);
	try { return $step(); }
	finally {
		$entry = ['s' => round((hrtime(true) - $start) / 1e9, 3), 'peak_mb' => round((memory_get_peak_usage() - $base) / 1048576, 1), 'abs_mb' => round(memory_get_peak_usage() / 1048576, 1), 'real_mb' => round(memory_get_peak_usage(true) / 1048576, 1), 'writes' => $adapter->writes - $writes];
		$old = $volume['steps'][$name] ?? null;
		$volume['steps'][$name] = $old === null ? $entry : ['s' => round($old['s'] + $entry['s'], 3), 'peak_mb' => max($old['peak_mb'], $entry['peak_mb']), 'abs_mb' => max($old['abs_mb'], $entry['abs_mb']), 'real_mb' => max($old['real_mb'], $entry['real_mb']), 'writes' => $old['writes'] + $entry['writes'], 'parts' => ($old['parts'] ?? 1) + 1];
	}
}
function volumeTenant(int $tenant, array $categories): array
{
	global $adapter;
	// A tenant is an existing client: the import log of its confirmed imports refers to it.
	$adapter->insert('client', ['id' => $tenant]);
	// The synthetic suppliers are contacts of the tenant, found by their number.
	foreach(PRODUCT_VOLUME_SUPPLIERS as $number) $adapter->insert('contact', ['contactid' => $number, 'name1' => 'Synthetik Lieferant '.$number, 'catid' => 0, 'clientid' => $tenant]);
	$adapter->insert('manufacturer', ['name' => PRODUCT_VOLUME_MASTER['manufacturer'], 'clientid' => $tenant]);
	$adapter->insert('uom', ['title' => PRODUCT_VOLUME_MASTER['uom'], 'clientid' => $tenant]);
	$adapter->insert('taxrate', ['name' => 'USt', 'rate' => PRODUCT_VOLUME_MASTER['tax'], 'clientid' => $tenant]);
	$adapter->insert('currency', ['code' => PRODUCT_VOLUME_MASTER['currency'], 'name' => 'Euro', 'symbol' => '€', 'clientid' => $tenant]);
	$adapter->insert('category', ['parentid' => 0, 'shopid' => 0, 'type' => 'item', 'title' => PRODUCT_VOLUME_MASTER['parent'], 'activated' => 1, 'clientid' => $tenant]);
	$parent = (int)$adapter->lastInsertId();
	$ids = [];
	foreach($categories as $path) {
		$adapter->insert('category', ['parentid' => $parent, 'shopid' => 0, 'type' => 'item', 'title' => explode(' > ', $path)[1], 'activated' => 1, 'clientid' => $tenant]);
		$ids[$path] = (int)$adapter->lastInsertId();
	}
	return $ids;
}
// Business values of the tenant (as roundtripBusiness(), without IDs) hashed row by row, so that tenants can be compared
// without holding the catalog.
function volumeBusiness(int $tenant): string
{
	global $adapter;
	$hash = hash_init('sha256');
	foreach(["SELECT i.sku, i.gtin, i.title, i.subtitle, i.type, i.description, i.cost, i.price, i.specialprice, i.margin, i.currency, i.manufacturersku, i.ctn, i.origincountry, i.length, i.width, i.height, i.weight, i.lifecycle, i.discontinuedate,
		m.name AS manufacturer, t.rate AS tax, u.title AS uom, c.title AS category FROM item i LEFT JOIN manufacturer m ON m.id = i.manufacturerid LEFT JOIN taxrate t ON t.id = i.taxid LEFT JOIN uom u ON u.id = i.uomid LEFT JOIN category c ON c.id = i.catid
		WHERE i.clientid = ? AND i.deleted = 0 ORDER BY i.sku",
		'SELECT i.sku, a.title, a.value, a.description, a.uom, s.title AS groupTitle FROM itematr a JOIN item i ON i.id = a.parentid LEFT JOIN itematrset s ON s.id = a.atrsetid WHERE a.clientid = ? AND a.deleted = 0 ORDER BY i.sku, a.ordering, a.id',
		'SELECT i.sku AS parent, o.sku, o.title, o.description, o.price, o.deliverymode, o.configgroup, o.recommended, o.technicalref, o.includes, o.excludes, o.requires, s.title AS groupTitle FROM itemopt o JOIN item i ON i.id = o.parentid LEFT JOIN itemoptset s ON s.id = o.optsetid WHERE o.clientid = ? AND o.deleted = 0 ORDER BY i.sku, o.ordering, o.id'] as $sql) {
		$statement = $adapter->query($sql, [$tenant]);
		while($row = $statement->fetch(Zend_Db::FETCH_NUM)) hash_update($hash, serialize($row));
	}
	return hash_final($hash);
}
// Every row an import may write for the tenant (the tables of roundtripState()), hashed row by row.
function volumeState(int $tenant): string
{
	global $adapter;
	$hash = hash_init('sha256');
	foreach(['item', 'itematr', 'itematrset', 'itemopt', 'itemoptset', 'media', 'itemlifecyclelog', 'slug', 'slugredirect'] as $table) {
		$statement = $adapter->query('SELECT * FROM '.$table.' WHERE clientid = ? ORDER BY id', [$tenant]);
		while($row = $statement->fetch(Zend_Db::FETCH_NUM)) hash_update($hash, serialize($row));
	}
	return hash_final($hash);
}
function volumeImport(array $book, array $mapping, string $prefix): array
{
	$import = new Items_Service_WorkbookImport();
	$preview = volumeStep($prefix.' preview', static fn() => $import->process($book, $mapping));
	volumeStep($prefix.' import', static fn() => $import->process($book, $mapping, $preview['fingerprint']));
	return $preview['summary'];
}
function volumeExport(int $tenant, string $format, string $category, string $file, string $prefix = 'export'): void
{
	global $adapter;
	$export = new Items_Service_ProductExport($adapter, $tenant);
	$plan = volumeStep($prefix.' plan '.$format, static fn() => $export->plan('full', $format, $category));
	$stream = fopen($file, 'w+');
	try { volumeStep($prefix.' write '.$format, static fn() => $export->write($plan, $stream)); } finally { fclose($stream); }
}
// The suppliers of the tenant's items by item and contact number, streamed like the business values.
function volumeSuppliers(int $tenant): string
{
	global $adapter;
	$hash = hash_init('sha256');
	$statement = $adapter->query('SELECT i.sku, c.contactid, s.suppliersku, s.isdefault, s.cost, s.currency, s.minorderqty, s.deliverydays, s.validfrom, s.validuntil, s.notes FROM itemsupplier s'
		.' JOIN item i ON i.id = s.itemid JOIN contact c ON c.id = s.contactid WHERE s.clientid = ? AND s.deleted = 0 ORDER BY i.sku, c.contactid', [$tenant]);
	while($row = $statement->fetch(Zend_Db::FETCH_NUM)) hash_update($hash, serialize($row));
	return hash_final($hash);
}
// A long run (large catalog) shows where it is: the phase and the time since the start.
function volumePhase(string $phase): void
{
	global $volumeStart;
	echo 'PHASE: ', $phase, ' after ', round((hrtime(true) - $volumeStart) / 1e9), " s\n";
}
// One import request in a fresh process (product-volume-request.php) under the same memory limit; repeated requests (one
// per category) sum their times and keep the highest peaks. Returns the request's preview result.
function volumeRequest(string $name, int $tenant, string $mode, string $file, string $fingerprint = ''): array
{
	global $volume, $socket, $requestMemory;
	$command = [PHP_BINARY, __DIR__.'/product-volume-request.php', $socket, (string)$tenant, $requestMemory, $mode, $file, $fingerprint];
	exec(implode(' ', array_map('escapeshellarg', $command)).' 2>&1', $output, $status);
	$result = $status === 0 ? json_decode((string)end($output), true) : null;
	if(!is_array($result)) throw new RuntimeException('Request '.$name.' failed under '.$requestMemory.': '.implode("\n", array_slice($output, 0, 3)));
	$old = $volume['requests'][$name] ?? null;
	$volume['requests'][$name] = $old === null ? ['s' => $result['s'], 'abs_mb' => $result['abs_mb'], 'real_mb' => $result['real_mb']]
		: ['s' => round($old['s'] + $result['s'], 3), 'abs_mb' => max($old['abs_mb'], $result['abs_mb']), 'real_mb' => max($old['real_mb'], $result['real_mb']), 'parts' => ($old['parts'] ?? 1) + 1];
	return $result;
}
function volumeAdd(string $key, int $bytes): void
{
	global $volume;
	$volume['files'][$key] = ($volume['files'][$key] ?? 0) + $bytes;
}

// The generated files of each unit, written by the generator in a process of its own before any measured step, so that
// the memory it takes is no part of the measured process.
$volumeStart = hrtime(true);
exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/fixtures/product-volume.php').' '.escapeshellarg($volumeSize).' '.escapeshellarg($volumeWork).' --units 2>&1', $output, $status);
if($status !== 0) throw new RuntimeException('Generator failed: '.implode("\n", $output));
$generated = json_decode(file_get_contents($volumeWork.'/units.json'), true, 512, JSON_THROW_ON_ERROR);
['counts' => $counts, 'categories' => $categories, 'units' => $units] = $generated;
$volume['counts'] = $counts;
foreach($units as $unit) volumeAdd('source xlsx', filesize($volumeWork.'/source-'.$unit['key'].'.xlsx'));
// The measured steps run with the memory limit a server needs for the catalog (docs/product-data names it); a step over
// it fails the suite, as it would fail the request. DEWAWI_VOLUME_MEMORY sets another limit for the requests in fresh
// processes, to show the reserve of a request.
ini_set('memory_limit', $volumeMemory ?? '256M');
$volume['memory_limit'] = ini_get('memory_limit');
$volume['request_memory_limit'] = $requestMemory = getenv('DEWAWI_VOLUME_MEMORY') ?: ini_get('memory_limit');
$known = [Items_Service_WorkbookImport::class, 'known'];
$parser = new Items_Service_ExcelImport();
gc_mem_caches();
$volume['base_mb'] = round(memory_get_usage() / 1048576, 1);
$volume['base_real_mb'] = round(memory_get_usage(true) / 1048576, 1);

volumePhase('files written');
// The suppliers sheet needs the rights to edit purchase prices and to view contacts; the earlier rights return at the end.
$rights = $adapter->fetchRow('SELECT items, contacts FROM permission WHERE userid = 11');
$adapter->update('permission', ['items' => json_encode(['item' => ['view', 'edit'], 'purchaseprice' => ['view', 'edit']]), 'contacts' => json_encode(['contact' => ['view']])], 'userid = 11');
// Workbook path: read, preview and import of each unit.
$bookTenant = 31;
$categoryIds = volumeTenant($bookTenant, $categories);
Zend_Registry::set('Client', ['id' => $bookTenant]);
$created = 0;
foreach($units as $name => $unit) {
	$book = volumeStep('excel read', static fn() => $parser->read($volumeWork.'/source-'.$unit['key'].'.xlsx', 'xlsx', [], $known));
	$mapping = $parser->mapping($book);
	checkImport($mapping === ['item' => 'Artikel', 'attribute' => 'Attribute', 'option' => 'Optionen', 'relation' => '', 'document' => '', 'supplier' => 'Lieferanten', 'term' => ''], 'Volume workbook sheets not recognised: '.json_encode($mapping));
	$summary = volumeImport($book, $mapping, 'excel');
	checkImport($summary['newItems'] === $unit['items'] && $summary['changedItems'] === 0, 'Volume preview counts: '.json_encode($summary));
	$created += $summary['newItems'];
	unset($book);
}
$count = static fn(string $table, int $tenant): int => (int)$adapter->fetchOne('SELECT COUNT(*) FROM '.$table.' WHERE clientid = ? AND deleted = 0', [$tenant]);
checkImport($created === $counts['items'] && $count('item', $bookTenant) === $counts['items'] && $count('itematr', $bookTenant) === $counts['attributes'] && $count('itemopt', $bookTenant) === $counts['options']
	&& (int)$adapter->fetchOne("SELECT COUNT(*) FROM item WHERE clientid = ? AND lifecycle = 'discontinued' AND discontinuedate IS NOT NULL", [$bookTenant]) === $counts['discontinued'], 'Imported volume differs: '.json_encode([$count('item', $bookTenant), $count('itematr', $bookTenant), $count('itemopt', $bookTenant)]));
$value = static fn(string $sql, string $sku) => $adapter->fetchOne($sql, [$sku, $bookTenant]);
checkImport($value('SELECT subtitle FROM item WHERE sku = ? AND clientid = ?', 'SYN-00001') === "Zweizeiliger Untertitel\nmit Umbruch" && $value('SELECT cost FROM item WHERE sku = ? AND clientid = ?', 'SYN-00008') === '0.0000'
	&& $value('SELECT price FROM item WHERE sku = ? AND clientid = ?', 'SYN-00006') === null && $value('SELECT subtitle FROM item WHERE sku = ? AND clientid = ?', 'SYN-00012') === '=Ausführung A'
	&& (int)$value("SELECT COUNT(*) FROM itematr a JOIN item i ON i.id = a.parentid WHERE i.sku = ? AND a.clientid = ? AND a.value = '0'", 'SYN-00001') > 0
	&& (int)$adapter->fetchOne("SELECT COUNT(*) FROM itematr WHERE clientid = ? AND value = '''Sonderausführung'", [$bookTenant]) > 0, 'Volume edge values changed');
$business = volumeStep('business hash', static fn() => volumeBusiness($bookTenant));
$supplierCount = static fn(int $tenant): int => (int)$adapter->fetchOne('SELECT COUNT(*) FROM itemsupplier WHERE clientid = ? AND deleted = 0', [$tenant]);
$suppliers = volumeSuppliers($bookTenant);
checkImport($supplierCount($bookTenant) === $counts['suppliers'] && (int)$adapter->fetchOne('SELECT COUNT(*) FROM (SELECT itemid FROM itemsupplier WHERE clientid = ? AND deleted = 0 AND isdefault = 1 GROUP BY itemid HAVING COUNT(*) > 1) d', [$bookTenant]) === 0
	&& (int)$adapter->fetchOne('SELECT COUNT(*) FROM itemsupplier WHERE clientid = ? AND deleted = 0 AND isdefault = 1', [$bookTenant]) > 0, 'Volume suppliers differ: '.$supplierCount($bookTenant));
// variantof, slug and shippingclass of the sheet are checked only: no item has a variant parent, shop address or shipping class.
checkImport((int)$adapter->fetchOne('SELECT COUNT(*) FROM item WHERE clientid = ? AND parentid <> 0', [$bookTenant]) === 0, 'Check-only item columns were written');
// Each confirmed import that changed something left one log entry naming its items.
$logs = static fn(int $tenant): array => ['entries' => (int)$adapter->fetchOne('SELECT COUNT(*) FROM productimportlog WHERE clientid = ?', [$tenant]),
	'items' => (int)$adapter->fetchOne('SELECT COUNT(*) FROM productimportitem WHERE clientid = ?', [$tenant])];
$volume['import_log'] = $logs($bookTenant);
checkImport($volume['import_log'] === ['entries' => count($units), 'items' => $counts['items']], 'Volume import log: '.json_encode($volume['import_log']));

volumePhase('workbook import');
// CSV path into a second tenant: the same files give the same business values.
$csvTenant = 32;
volumeTenant($csvTenant, $categories);
$models = ['items' => (new Items_Model_DbTable_Item())->setClientId($csvTenant), 'attributes' => (new Items_Model_DbTable_Itematr())->setClientId($csvTenant), 'options' => (new Items_Model_DbTable_Itemopt())->setClientId($csvTenant)];
foreach($units as $unit) foreach($models as $sheet => $model) {
	$csv = file_get_contents($volumeWork.'/source-'.$unit['key'].'-'.$sheet.'.csv');
	volumeAdd('source csv', strlen($csv));
	volumeStep('csv import '.$sheet, static fn() => productCsv($model, $csv));
}
unset($csv);
checkImport(volumeBusiness($csvTenant) === $business, 'CSV and workbook volume differ');

volumePhase('csv import');
// Export of the whole catalog; the large catalog is over the import limits and refused before anything is returned.
$export = new Items_Service_ProductExport($adapter, $bookTenant);
foreach(Items_Service_ProductExport::FORMATS as $format) $volume['selection_limit'][$format] = $export->selectionLimit($format);
if($perCategory) foreach(Items_Service_ProductExport::FORMATS as $format) {
	$plan = $export->plan('full', $format, '');
	$stream = fopen('php://temp', 'w+');
	try { volumeStep('whole export refused '.$format, static fn() => $export->write($plan, $stream)); throw new RuntimeException('Whole large export not refused as '.$format); }
	catch(InvalidArgumentException $e) { checkImport(str_starts_with($e->getMessage(), 'ITEMS_EXPORT_LIMIT'), 'Whole large export refusal: '.$e->getMessage()); $volume['whole_export'][$format] = $e->getMessage(); }
	finally { fclose($stream); }
}
foreach($units as $name => $unit) foreach(Items_Service_ProductExport::FORMATS as $format) {
	$file = $volumeWork.'/export-'.$unit['key'].'.'.($format === 'csv' ? 'zip' : $format);
	volumeExport($bookTenant, $format, $perCategory ? (string)$categoryIds[$name] : '', $file);
	volumeAdd('export '.$format, filesize($file));
}

volumePhase('export');
// The own export imports unchanged: the preview finds no change and the import writes nothing.
$state = volumeState($bookTenant);
$writes = $adapter->writes;
$archive = new Items_Service_ProductArchive();
foreach($units as $unit) {
	$book = volumeStep('re-read xlsx', static fn() => $parser->read($volumeWork.'/export-'.$unit['key'].'.xlsx', 'xlsx', [], $known));
	$summary = volumeImport($book, $parser->mapping($book), 're-import xlsx');
	checkImport($summary['unchangedItems'] === $unit['items'] && $summary['changedItems'] === 0 && $summary['newItems'] === 0, 'Own xlsx export not unchanged: '.json_encode($summary));
	$book = volumeStep('re-read csv zip', static fn() => $archive->read($volumeWork.'/export-'.$unit['key'].'.zip', $known));
	$summary = volumeImport($book, $parser->mapping($book), 're-import csv zip');
	checkImport($summary['unchangedItems'] === $unit['items'] && $summary['changedItems'] === 0 && $summary['newItems'] === 0, 'Own CSV export not unchanged: '.json_encode($summary));
	unset($book);
}
checkImport($adapter->writes === $writes && volumeState($bookTenant) === $state && volumeSuppliers($bookTenant) === $suppliers, 'Unchanged volume re-import wrote: '.($adapter->writes - $writes).' writes');
checkImport($logs($bookTenant) === $volume['import_log'], 'Unchanged volume re-import was logged');

volumePhase('re-import');
// The same exchange as web requests, each in a fresh process: preview and save of the generated workbook into a new
// tenant, then preview and save of the own exports, which again change nothing.
$requestTenant = 33;
volumeTenant($requestTenant, $categories);
$writes = $adapter->writes;
foreach($units as $unit) {
	$preview = volumeRequest('first import preview', $requestTenant, 'preview', $volumeWork.'/source-'.$unit['key'].'.xlsx');
	$saved = volumeRequest('first import save', $requestTenant, 'import', $volumeWork.'/source-'.$unit['key'].'.xlsx', $preview['fingerprint']);
	checkImport($preview['summary']['newItems'] === $unit['items'] && !$preview['saved'] && $saved['saved'], 'First import requests: '.json_encode([$preview['summary'], $saved['saved']]));
	foreach(['xlsx' => '.xlsx', 'csv zip' => '.zip'] as $kind => $extension) {
		$preview = volumeRequest('re-import '.$kind.' preview', $bookTenant, 'preview', $volumeWork.'/export-'.$unit['key'].$extension);
		$saved = volumeRequest('re-import '.$kind.' save', $bookTenant, 'import', $volumeWork.'/export-'.$unit['key'].$extension, $preview['fingerprint']);
		checkImport($preview['summary']['unchangedItems'] === $unit['items'] && $preview['summary']['changedItems'] === 0 && $saved['saved'], 'Re-import requests not unchanged: '.json_encode($preview['summary']));
	}
}
checkImport($count('item', $requestTenant) === $counts['items'] && $count('itemopt', $requestTenant) === $counts['options'] && volumeBusiness($requestTenant) === $business && volumeSuppliers($requestTenant) === $suppliers, 'Requests imported other values');
checkImport($adapter->writes === $writes && volumeState($bookTenant) === $state && $logs($bookTenant) === $volume['import_log'], 'Unchanged re-import requests wrote');
checkImport($logs($requestTenant) === $volume['import_log'], 'Import requests logged otherwise: '.json_encode($logs($requestTenant)));

volumePhase('requests');
// The second export after the round trip holds the same cells as the first. Each workbook is read in a fresh process
// under the memory limit of a request, as the import page reads it; the hashes cover the whole read result.
foreach($units as $name => $unit) {
	$second = $volumeWork.'/second-'.$unit['key'].'.xlsx';
	volumeExport($bookTenant, 'xlsx', $perCategory ? (string)$categoryIds[$name] : '', $second, 'second export');
	$first = volumeRequest('first export read', $bookTenant, 'read', $volumeWork.'/export-'.$unit['key'].'.xlsx')['hash'] ?? null;
	$again = volumeRequest('second export read', $bookTenant, 'read', $second)['hash'] ?? null;
	checkImport(is_string($first) && strlen($first) === 64 && $first === $again, 'Second export differs from the first for '.$name);
}
volumePhase('second export');
$adapter->update('permission', $rights, 'userid = 11');
Zend_Registry::set('Client', ['id' => 7]);
$volume['total_s'] = round(array_sum(array_column($volume['steps'], 's')), 1);
echo 'VOLUME: ', json_encode($volume, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
echo "PASS: $checks product volume checks ($volumeSize) (+ $baseChecks round-trip, product and attribute checks)\n";
