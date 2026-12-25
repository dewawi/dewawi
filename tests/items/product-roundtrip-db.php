<?php

// Round trip of the published product data templates (docs/product-data) through the existing CSV and Excel imports and
// the database export, on fresh tenants of the isolated import database. Run with:
// python3 tests/items/attribute-import-db.py product-roundtrip-db.php
require __DIR__.'/product-import-db.php';
$productChecks = $checks;
$checks = 0;
$templates = dirname(__DIR__, 2).'/docs/product-data/templates';
$skus = ['DEMO-1000', 'DEMO-1001', 'DEMO-2000', 'DEMO-3000'];
// Each tenant gets the master data that the examples name: manufacturer, categories, unit, tax rate and currency.
function roundtripTenant(int $tenant): void
{
	global $adapter;
	$adapter->insert('manufacturer', ['name' => 'Musterhersteller GmbH', 'clientid' => $tenant]);
	$adapter->insert('category', ['parentid' => 0, 'shopid' => 0, 'type' => 'item', 'title' => 'Kältetechnik', 'clientid' => $tenant]);
	$parent = (int)$adapter->lastInsertId();
	$adapter->insert('category', ['parentid' => $parent, 'shopid' => 0, 'type' => 'item', 'title' => 'Kaltwassersätze', 'clientid' => $tenant]);
	foreach(['Wärmepumpen', 'Zubehör'] as $title) $adapter->insert('category', ['parentid' => 0, 'shopid' => 0, 'type' => 'item', 'title' => $title, 'clientid' => $tenant]);
	$adapter->insert('category', ['parentid' => 0, 'shopid' => 0, 'type' => 'series', 'title' => 'Baureihe DEMO', 'clientid' => $tenant]);
	$adapter->insert('brand', ['name' => 'Marke DEMO', 'clientid' => $tenant]);
	$adapter->insert('uom', ['title' => 'Stk.', 'clientid' => $tenant]);
	$adapter->insert('taxrate', ['name' => 'USt', 'rate' => 19, 'clientid' => $tenant]);
	$adapter->insert('currency', ['code' => 'EUR', 'name' => 'Euro', 'symbol' => '€', 'clientid' => $tenant]);
}
function roundtripFile(string $name): string
{
	global $templates;
	return file_get_contents($templates.'/examples/'.$name);
}
// Business values by SKU, without IDs and bookkeeping columns, so that tenants and import paths can be compared.
function roundtripBusiness(int $tenant): array
{
	global $adapter;
	$result = [];
	foreach($adapter->fetchAll("SELECT i.id, i.sku, i.gtin, i.title, i.subtitle, i.type, i.description, i.cost, i.price, i.currency, i.manufacturersku, i.ctn, i.origincountry, i.length, i.width, i.height, i.weight, i.lifecycle, i.discontinuedate, i.brandid IS NOT NULL AS brand, i.seriesid IS NOT NULL AS series,
		m.name AS manufacturer, t.rate AS tax, u.title AS uom, c.title AS category, i.shopid, i.inventory FROM item i LEFT JOIN manufacturer m ON m.id = i.manufacturerid LEFT JOIN taxrate t ON t.id = i.taxid LEFT JOIN uom u ON u.id = i.uomid LEFT JOIN category c ON c.id = i.catid
		WHERE i.clientid = ? AND i.deleted = 0 ORDER BY i.sku", [$tenant]) as $item) {
		$id = $item['id'];
		unset($item['id']);
		$item['attributes'] = $adapter->fetchAll('SELECT a.title, a.value, a.description, a.uom, s.title AS groupTitle FROM itematr a LEFT JOIN itematrset s ON s.id = a.atrsetid WHERE a.parentid = ? AND a.clientid = ? AND a.deleted = 0 ORDER BY a.atrsetid, a.ordering, a.id', [$id, $tenant]);
		$item['options'] = $adapter->fetchAll('SELECT o.sku, o.title, o.price, o.deliverymode, o.configgroup, o.recommended, o.technicalref, o.includes, o.excludes, o.requires, s.title AS groupTitle FROM itemopt o LEFT JOIN itemoptset s ON s.id = o.optsetid WHERE o.parentid = ? AND o.clientid = ? AND o.deleted = 0 ORDER BY o.optsetid, o.ordering, o.id', [$id, $tenant]);
		$result[$item['sku']] = $item;
	}
	return $result;
}
function roundtripDiff(array $actual, array $expected): array
{
	$diff = [];
	foreach($expected + $actual as $sku => $item) foreach(($expected[$sku] ?? []) + ($actual[$sku] ?? []) as $key => $value) {
		if(($actual[$sku][$key] ?? null) !== ($expected[$sku][$key] ?? null)) $diff[$sku][$key] = [$actual[$sku][$key] ?? null, $expected[$sku][$key] ?? null];
	}
	return $diff;
}
function roundtripLog(int $tenant): array
{
	global $adapter;
	return $adapter->fetchAll('SELECT i.sku, l.previous, l.lifecycle, l.source FROM itemlifecyclelog l JOIN item i ON i.id = l.itemid WHERE l.clientid = ? ORDER BY l.id', [$tenant]);
}
// All tables an import may write, for the tenant: an unchanged re-import must leave every row as it was.
function roundtripState(int $tenant): array
{
	global $adapter;
	$state = [];
	foreach(['item', 'itematr', 'itematrset', 'itemopt', 'itemoptset', 'media', 'itemlifecyclelog', 'slug', 'slugredirect', 'itemrelation'] as $table) $state[$table] = $adapter->fetchAll('SELECT * FROM '.$table.' WHERE clientid = ? ORDER BY id', [$tenant]);
	return $state;
}

// CSV: items first (the title placeholder stays until the attributes exist), then attributes and options, then the
// item file again, which resolves the placeholder from the stored attributes.
$csvTenant = 21;
roundtripTenant($csvTenant);
$items = (new Items_Model_DbTable_Item())->setClientId($csvTenant);
$attributes = (new Items_Model_DbTable_Itematr())->setClientId($csvTenant);
$options = (new Items_Model_DbTable_Itemopt())->setClientId($csvTenant);
$result = productCsv($items, roundtripFile('items.csv'));
checkImport($result['created'] === 4 && $result['updated'] === 0, 'Example items were not created: '.json_encode($result));
checkImport(productCsv($attributes, roundtripFile('attributes.csv'))['created'] > 0 && productCsv($options, roundtripFile('options.csv'))['created'] === 6, 'Example attributes or options were not created');
$result = productCsv($items, roundtripFile('items.csv'));
$business = roundtripBusiness($csvTenant);
checkImport($result['updated'] === 1 && $business['DEMO-1000']['title'] === 'Kaltwassersatz DEMO 10,2 kW', 'Title placeholder was not resolved by the second item import: '.json_encode([$result, $business['DEMO-1000']['title']]));
checkImport(array_keys($business) === $skus && $business['DEMO-1000']['manufacturer'] === 'Musterhersteller GmbH' && $business['DEMO-1000']['category'] === 'Kaltwassersätze' && $business['DEMO-2000']['category'] === 'Wärmepumpen'
	&& $business['DEMO-1000']['uom'] === 'Stk.' && (float)$business['DEMO-1000']['tax'] === 19.0 && $business['DEMO-1000']['price'] === '12500.0000' && $business['DEMO-3000']['weight'] === '7.5000', 'Example references or decimals incorrect: '.json_encode($business['DEMO-1000']));
checkImport($business['DEMO-1001']['lifecycle'] === 'discontinued' && $business['DEMO-1001']['discontinuedate'] === '2026-06-30' && $business['DEMO-2000']['lifecycle'] === 'in_development' && $business['DEMO-2000']['price'] === null
	&& $business['DEMO-3000']['description'] === 'Verzinkt, Traglast 250 kg; "Restbestand".' && $business['DEMO-1000']['shopid'] === '0' && $business['DEMO-1000']['inventory'] === '1', 'Example status, empty price, quotes or defaults incorrect');
checkImport(roundtripLog($csvTenant) === [], 'New example items logged status changes');
$demo = $business['DEMO-1000'];
checkImport(count($demo['attributes']) === 5 && $demo['attributes'][0] === ['title' => 'Kälteleistung', 'value' => '10,2', 'description' => '10,2 kW', 'uom' => 'kW', 'groupTitle' => 'Leistung'], 'Example attributes incorrect: '.json_encode($demo['attributes']));
checkImport(array_column($demo['options'], 'price', 'sku') === ['DEMO-OPT-P1' => '850.0000', 'DEMO-OPT-P2' => '1150.0000', 'DEMO-OPT-T1' => null, 'DEMO-OPT-W1' => '-1.0000', 'DEMO-3000' => '189.9000', 'DEMO-OPT-S1' => '450.0000']
	&& $demo['options'][2]['requires'] === 'DEMO-OPT-P1|DEMO-OPT-P2' && $demo['options'][0]['configgroup'] === 'Pumpe' && $demo['options'][0]['recommended'] === '1' && $demo['options'][4]['deliverymode'] === 'accessory', 'Example options or rules incorrect: '.json_encode($demo['options']));

// An unchanged re-import of every example file, including the status templates, writes nothing and logs nothing.
$id = (int)$adapter->fetchOne("SELECT id FROM item WHERE sku = 'DEMO-1000' AND clientid = ? AND deleted = 0", [$csvTenant]);
$adapter->insert('media', ['parentid' => $id, 'module' => 'items', 'controller' => 'item', 'type' => 'image', 'url' => 'demo.png', 'title' => 'Ansicht', 'clientid' => $csvTenant]);
$state = roundtripState($csvTenant); $writes = $adapter->writes;
foreach(['items.csv' => $items, 'attributes.csv' => $attributes, 'options.csv' => $options, 'status.csv' => $items, 'status-date.csv' => $items] as $name => $model) {
	$result = productCsv($model, roundtripFile($name));
	// The attribute import reports the rows of the file as created even when nothing is written (checked by the state below).
	if($model === $items) checkImport($result['created'] === 0 && $result['updated'] === 0 && $result['unchanged'] === 4, $name.' re-import changed items: '.json_encode($result));
}
checkImport($adapter->writes === $writes && roundtripState($csvTenant) === $state, 'Unchanged example re-import wrote: '.($adapter->writes - $writes).' writes');

// The empty templates (header only) are rejected as empty files and write nothing.
foreach(['items.csv' => $items, 'attributes.csv' => $attributes, 'options.csv' => $options, 'status.csv' => $items, 'status-date.csv' => $items] as $name => $model) {
	invalidProduct($model, file_get_contents($templates.'/'.$name), 'empty template '.$name, 'fatal_empty');
}
checkImport($adapter->writes === $writes && roundtripState($csvTenant) === $state, 'Empty templates wrote');

// Field change, status change and option price: only the named values change; IDs, media and history stay.
$optionIds = $adapter->fetchCol('SELECT id FROM itemopt WHERE parentid = ? AND deleted = 0 ORDER BY ordering', [$id]);
$changed = str_replace(['12500,00', '850,00'], ['12900,00', '880,00'], roundtripFile('items.csv'));
checkImport(productCsv($items, $changed)['updated'] === 1, 'Item field change not applied');
productCsv($options, str_replace('850,00', '880,00', roundtripFile('options.csv')));
productCsv($items, "sku;lifecycle;discontinuedate\nDEMO-1000;phasing_out;2027-03-31\nDEMO-1001;discontinued;2026-06-30\n");
$after = roundtripBusiness($csvTenant);
checkImport($after['DEMO-1000']['price'] === '12900.0000' && $after['DEMO-1000']['options'][0]['price'] === '880.0000' && $after['DEMO-1000']['lifecycle'] === 'phasing_out' && $after['DEMO-1000']['discontinuedate'] === '2027-03-31'
	&& $adapter->fetchCol('SELECT id FROM itemopt WHERE parentid = ? AND deleted = 0 ORDER BY ordering', [$id]) === $optionIds && $after['DEMO-1001'] === $business['DEMO-1001'], 'Changes not applied, option identities lost or other items changed');
checkImport(roundtripLog($csvTenant) === [['sku' => 'DEMO-1000', 'previous' => 'active', 'lifecycle' => 'phasing_out', 'source' => 'import']], 'Status change not logged once: '.json_encode(roundtripLog($csvTenant)));
checkImport((int)$adapter->fetchOne("SELECT COUNT(*) FROM media WHERE parentid = ? AND clientid = ? AND deleted = 0 AND url = 'demo.png' AND title = 'Ansicht'", [$id, $csvTenant]) === 1, 'Media without media columns changed');
$writes = $adapter->writes;
productCsv($items, "sku;lifecycle;discontinuedate\nDEMO-1000;phasing_out;2027-03-31\n");
checkImport($adapter->writes === $writes && count(roundtripLog($csvTenant)) === 1, 'Repeated status file wrote or logged again');

// A brand and series are assigned by ID; the status template leaves them alone, an empty brandid cell removes them.
$brand = (int)$adapter->fetchOne('SELECT id FROM brand WHERE clientid = ?', [$csvTenant]);
$series = (int)$adapter->fetchOne("SELECT id FROM category WHERE type = 'series' AND clientid = ?", [$csvTenant]);
productCsv($items, "sku;brandid;seriesid\nDEMO-1000;$brand;$series\n");
productCsv($items, roundtripFile('status.csv'));
checkImport(roundtripBusiness($csvTenant)['DEMO-1000']['brand'] === '1' && roundtripBusiness($csvTenant)['DEMO-1000']['series'] === '1' && roundtripBusiness($csvTenant)['DEMO-1000']['lifecycle'] === 'active', 'Status template changed brand or series');
productCsv($items, roundtripFile('items.csv'));
checkImport(roundtripBusiness($csvTenant)['DEMO-1000']['brand'] === '0' && roundtripBusiness($csvTenant)['DEMO-1000']['series'] === '0', 'Empty brand and series cells did not remove the assignment');
// The import pages (CSV like Excel) keep both on empty cells unless clearing them is chosen in the preview.
productCsv($items, "sku;brandid;seriesid\nDEMO-1000;$brand;$series\n");
$page = static function(array $clear, string $csv = "sku;brandid;seriesid\nDEMO-1000;;\n") use ($csvTenant): array {
	$client = Zend_Registry::get('Client');
	Zend_Registry::set('Client', ['id' => $csvTenant]);
	try {
		$book = Items_Service_CsvImport::workbook($csv, 'brand.csv', ';', '"', 'item', [Items_Service_WorkbookImport::class, 'known']);
		$mapping = (new Items_Service_ExcelImport())->mapping($book);
		$preview = (new Items_Service_WorkbookImport())->process($book, $mapping, null, $clear);
		(new Items_Service_WorkbookImport())->process($book, $mapping, $preview['fingerprint'], $clear);
	} finally { Zend_Registry::set('Client', $client); }
	return roundtripBusiness($csvTenant)['DEMO-1000'];
};
checkImport($page([])['brand'] === '1' && $page([])['series'] === '1', 'Import page cleared brand or series on empty cells');
checkImport($page(['brandid', 'seriesid'])['brand'] === '0' && roundtripBusiness($csvTenant)['DEMO-1000']['series'] === '0', 'Chosen clearing kept brand or series');
// Brand, series and categories of another tenant are rejected; nothing of the file is saved.
$foreignBrand = (int)$adapter->fetchOne('SELECT id FROM brand WHERE clientid = 7 AND deleted = 0');
invalidProduct($items, "sku;brandid\nDEMO-1000;$foreignBrand\n", 'foreign brand', 'reference_invalid');
invalidProduct($items, "sku;category\nDEMO-1000;Items\n", 'foreign category path', 'category_missing');
invalidProduct($items, "sku;manufacturer\nDEMO-1000;Maker\n", 'foreign manufacturer name', 'reference_missing');
// Brand and series by name: a series only among the tenant's active series, a brand never from the manufacturer. Name
// and ID may stand together when both name the same record; otherwise the row is rejected with both values.
$assigned = static fn(): array => array_map('intval', $adapter->fetchRow("SELECT brandid, seriesid FROM item WHERE sku = 'DEMO-1000' AND clientid = ?", [$csvTenant]));
$adapter->update('category', ['activated' => 1], ['id = ?' => $series]);
$adapter->insert('category', ['parentid' => 0, 'shopid' => 0, 'type' => 'series', 'title' => 'Baureihe ALT', 'clientid' => $csvTenant]);
$adapter->insert('category', ['parentid' => 0, 'shopid' => 0, 'type' => 'item', 'title' => 'Kategorie DEMO', 'activated' => 1, 'clientid' => $csvTenant]);
$adapter->insert('brand', ['name' => 'Marke ZWEI', 'clientid' => $csvTenant]);
$otherBrand = (int)$adapter->lastInsertId();
foreach([1, 2] as $copy) $adapter->insert('brand', ['name' => 'Marke DOPPELT', 'clientid' => $csvTenant]);
productCsv($items, "sku;brandid;seriesid\nDEMO-1000;0;0\n");
productCsv($items, "sku;manufacturer\nDEMO-1000;Musterhersteller GmbH\n");
checkImport($assigned() === ['brandid' => 0, 'seriesid' => 0], 'The manufacturer set a brand: '.json_encode($assigned()));
productCsv($items, "sku;brand;series\nDEMO-1000;Marke DEMO;Baureihe DEMO\n");
checkImport($assigned() === ['brandid' => $brand, 'seriesid' => $series], 'Brand or series by name: '.json_encode($assigned()));
productCsv($items, "sku;brandid\nDEMO-1000;$otherBrand\n");
checkImport($assigned()['brandid'] === $otherBrand, 'Brand by ID');
$both = "sku;brand;brandid;series;seriesid\nDEMO-1000;Marke DEMO;$brand;Baureihe DEMO;$series\n";
productCsv($items, $both);
checkImport($assigned() === ['brandid' => $brand, 'seriesid' => $series], 'Matching name and ID: '.json_encode($assigned()));
$writes = $adapter->writes;
$result = productCsv($items, $both);
$page([], $both);
checkImport($adapter->writes === $writes && $result['unchanged'] === 1, 'A file with name and ID wrote again');
try { $page([], "sku;brand;brandid\nDEMO-1000;Marke DEMO;$otherBrand\n"); throw new RuntimeException('Import page accepted a conflicting brand'); }
catch(Items_Service_ImportValidation $e) { checkImport(array_column($e->report()['errors'], 'reason') === ['reference_conflict'] && $e->report()['errors'][0]['identifier'] === 'DEMO-1000', 'Import page conflict: '.json_encode($e->report()['errors'])); }
$conflict = static function(string $csv) use ($items, $adapter): array {
	$before = productSnapshot(); $writes = $adapter->writes;
	try { productCsv($items, $csv); throw new RuntimeException('Accepted a conflicting reference'); }
	catch(Items_Service_ImportValidation $e) { checkImport(productSnapshot() === $before && $adapter->writes === $writes, 'Rejected reference wrote data'); return $e->report()['errors']; }
};
$errors = $conflict("sku;brand;brandid\nDEMO-1000;Marke DEMO;$otherBrand\n");
checkImport(count($errors) === 1 && $errors[0]['reason'] === 'reference_conflict' && $errors[0]['field'] === 'brand' && $errors[0]['value'] === 'Marke DEMO' && $errors[0]['context'] === ['id' => (string)$otherBrand] && $errors[0]['identifier'] === 'DEMO-1000' && $errors[0]['record'] > 0, 'Conflicting brand name and ID: '.json_encode($errors));
$message = Items_Service_ImportReport::message($errors[0], static fn(string $key): string => $key);
checkImport($message === 'ITEMS_IMPORT_REASON_reference_conflict ITEMS_IMPORT_CONTEXT_id: '.$otherBrand, 'Conflict message: '.$message);
$errors = $conflict("sku;series;seriesid\nDEMO-1000;Baureihe DEMO;0\n");
checkImport(array_column($errors, 'reason') === ['reference_conflict'], 'Conflicting series name and ID: '.json_encode($errors));
$errors = $conflict("sku;brand;brandid\nDEMO-1000;Marke DEMO;0\n");
checkImport(array_column($errors, 'reason') === ['reference_conflict'] && $errors[0]['context'] === ['id' => '0'], 'Brand name beside ID 0: '.json_encode($errors));
foreach(['Baureihe ALT' => 'inactive', 'Kategorie DEMO' => 'item category'] as $name => $case) invalidProduct($items, "sku;series\nDEMO-1000;$name\n", $case.' series name', 'reference_missing');
invalidProduct($items, "sku;brand\nDEMO-1000;Marke DOPPELT\n", 'ambiguous brand name', 'reference_ambiguous');
$foreignName = (string)$adapter->fetchOne('SELECT name FROM brand WHERE id = ?', [$foreignBrand]);
invalidProduct($items, "sku;brand\nDEMO-1000;$foreignName\n", 'foreign brand name', 'reference_missing');
$errors = $conflict("sku;brand;brandid\nDEMO-1000;Marke DEMO;$foreignBrand\n");
checkImport(array_column($errors, 'reason') === ['reference_invalid'] && $errors[0]['field'] === 'brandid' && !str_contains(json_encode($errors, JSON_UNESCAPED_UNICODE), $foreignName), 'Foreign brand ID beside a name: '.json_encode($errors));
checkImport($assigned() === ['brandid' => $brand, 'seriesid' => $series], 'Rejected files changed brand or series');

// Excel: the example workbook in one step gives the same business values as the CSV files; again it writes nothing.
$excelTenant = 22;
roundtripTenant($excelTenant);
// The example relations are written through Items_Service_ItemRelation, which needs the edit permission of user 11.
if(!preg_match('/CREATE TABLE IF NOT EXISTS `permission` \(.*?\) ENGINE=InnoDB DEFAULT CHARSET=utf8;/s', $schema, $match)) throw new RuntimeException('Missing schema for permission');
$adapter->query($match[0]);
$adapter->insert('permission', ['userid' => 11, 'items' => json_encode(['item' => ['view', 'edit']]), 'clientid' => $excelTenant]);
$adapter->insert('client', ['id' => $excelTenant]);
Zend_Registry::set('Client', ['id' => $excelTenant]);
$parser = new Items_Service_ExcelImport();
$book = $parser->read($templates.'/examples/product-data.xlsx', 'xlsx');
$mapping = $parser->mapping($book);
checkImport($mapping === ['item' => 'Artikel', 'attribute' => 'Attribute', 'option' => 'Optionen', 'relation' => 'Beziehungen'], 'Example workbook sheets not recognised: '.json_encode($mapping));
$workbook = new Items_Service_WorkbookImport();
$preview = $workbook->process($book, $mapping);
checkImport(!$preview['saved'] && $preview['summary']['newItems'] === 4 && roundtripBusiness($excelTenant) === [], 'Workbook preview incorrect or saved: '.json_encode($preview['summary']));
checkImport($workbook->process($book, $mapping, $preview['fingerprint'])['saved'], 'Example workbook not saved');
checkImport(roundtripBusiness($excelTenant) === $business, 'Workbook and CSV examples differ: '.json_encode(roundtripDiff(roundtripBusiness($excelTenant), $business)));
$relations = $adapter->fetchCol("SELECT CONCAT_WS(',', i.sku, r.type, t.sku, COALESCE(r.validfrom, '-'), r.approved) FROM itemrelation r JOIN item i ON i.id = r.itemid JOIN item t ON t.id = r.relateditemid WHERE r.clientid = ? AND r.deleted = 0 ORDER BY r.id", [$excelTenant]);
checkImport($relations === ['DEMO-1001,successor,DEMO-1000,2027-07-01,0', 'DEMO-1000,accessory,DEMO-3000,-,0', 'DEMO-2000,accessory,DEMO-3000,-,0'], 'Example relations, unconfirmed: '.json_encode($relations));
$state = roundtripState($excelTenant); $writes = $adapter->writes;
$preview = $workbook->process($book, $mapping);
checkImport($preview['summary']['unchangedItems'] === 4 && $preview['summary']['changedItems'] === 0, 'Repeated workbook not unchanged: '.json_encode($preview['summary']));
$workbook->process($book, $mapping, $preview['fingerprint']);
checkImport($adapter->writes === $writes && roundtripState($excelTenant) === $state, 'Unchanged workbook re-import wrote');
$empty = $parser->read($templates.'/product-data.xlsx', 'xlsx');
checkImport($parser->mapping($empty) === $mapping, 'Empty workbook template sheets not recognised');
Zend_Registry::set('Client', ['id' => 7]);

// Database export of the item table (CSV with byte order mark and formula protection) imports as unchanged.
$stream = fopen('php://temp', 'w+');
fwrite($stream, "\xEF\xBB\xBF");
$rows = $adapter->fetchAll(DEEC_Export_Database::select($adapter, $csvTenant, 'item'));
fputcsv($stream, array_keys($rows[0]), ';', '"', '');
foreach($rows as $row) fputcsv($stream, array_map([DEEC_Export_Database::class, 'value'], array_values($row)), ';', '"', '');
rewind($stream); $export = stream_get_contents($stream); fclose($stream);
$state = roundtripState($csvTenant); $writes = $adapter->writes;
$result = productCsv($items, $export);
checkImport($result['unchanged'] === 4 && $adapter->writes === $writes && roundtripState($csvTenant) === $state, 'Database export did not re-import unchanged: '.json_encode($result));
// The export of another tenant names foreign IDs: the id check rejects the whole file.
invalidProduct((new Items_Model_DbTable_Item())->setClientId($excelTenant), $export, 'export of another tenant', 'id_mismatch');
checkImport(roundtripBusiness($excelTenant) === $business, 'Foreign export changed the tenant');
echo "PASS: $checks product data round-trip checks (+ $productChecks product and $attributeChecks attribute checks)\n";
