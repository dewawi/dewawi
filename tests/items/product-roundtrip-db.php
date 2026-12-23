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
	foreach(['item', 'itematr', 'itematrset', 'itemopt', 'itemoptset', 'media', 'itemlifecyclelog', 'slug', 'slugredirect'] as $table) $state[$table] = $adapter->fetchAll('SELECT * FROM '.$table.' WHERE clientid = ? ORDER BY id', [$tenant]);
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
$page = static function(array $clear) use ($csvTenant): array {
	$client = Zend_Registry::get('Client');
	Zend_Registry::set('Client', ['id' => $csvTenant]);
	try {
		$book = Items_Service_CsvImport::workbook("sku;brandid;seriesid\nDEMO-1000;;\n", 'brand.csv', ';', '"', 'item', [Items_Service_WorkbookImport::class, 'known']);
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

// Excel: the example workbook in one step gives the same business values as the CSV files; again it writes nothing.
$excelTenant = 22;
roundtripTenant($excelTenant);
Zend_Registry::set('Client', ['id' => $excelTenant]);
$parser = new Items_Service_ExcelImport();
$book = $parser->read($templates.'/examples/product-data.xlsx', 'xlsx');
$mapping = $parser->mapping($book);
checkImport($mapping === ['item' => 'Artikel', 'attribute' => 'Attribute', 'option' => 'Optionen'], 'Example workbook sheets not recognised: '.json_encode($mapping));
$workbook = new Items_Service_WorkbookImport();
$preview = $workbook->process($book, $mapping);
checkImport(!$preview['saved'] && $preview['summary']['newItems'] === 4 && roundtripBusiness($excelTenant) === [], 'Workbook preview incorrect or saved: '.json_encode($preview['summary']));
checkImport($workbook->process($book, $mapping, $preview['fingerprint'])['saved'], 'Example workbook not saved');
checkImport(roundtripBusiness($excelTenant) === $business, 'Workbook and CSV examples differ: '.json_encode(roundtripDiff(roundtripBusiness($excelTenant), $business)));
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
