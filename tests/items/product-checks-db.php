<?php

// Run with: python3 tests/items/product-checks-db.py (isolated MariaDB only).
// Items_Service_ProductChecks: the data quality hints of the item list (PD-04 stage 1), their counts, the check filter of
// the list and of the item selection, rights and tenants. The checks only read.
if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if(!isset($argv[1]) || !str_starts_with($argv[1], '/tmp/dewawi-product-checks-db-')) {
	echo "SKIP: start the isolated database with python3 tests/items/product-checks-db.py\n";
	exit;
}

error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());

spl_autoload_register(static function(string $class) use ($root): void {
	if($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) {
		require_once $path;
		return;
	}

	$parts = explode('_', $class);
	if(count($parts) < 3) return;
	$module = array_shift($parts);
	$base = $module === 'Application' ? '/application/' : '/application/modules/' . strtolower($module) . '/';
	$path = $root . $base . strtolower(array_shift($parts)) . 's/' . implode('/', $parts) . '.php';
	if(is_file($path)) require_once $path;
});
$checks = 0;
function checkHints(bool $condition, string $message): void
{
	global $checks;
	if(!$condition) throw new RuntimeException($message);
	$checks++;
}
function refused(callable $call, string $class, string $message): bool
{
	try {
		$call();
	} catch(Throwable $error) {
		return $error instanceof $class && $error->getMessage() === $message;
	}
	return false;
}

$socket = $argv[1];
$bootstrap = new PDO('mysql:unix_socket=' . $socket, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$bootstrap->exec('CREATE DATABASE dewawi_product_checks_test');
$bootstrap = null;

$adapter = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '',
	'dbname' => 'dewawi_product_checks_test', 'charset' => 'utf8mb4']);
$schema = file_get_contents($root . '/install/config/structure.sql');
foreach(['item', 'itemstock', 'category', 'shop', 'tag', 'tagentity', 'permission', 'itemalias', 'media', 'itematr', 'itematrcondition', 'itematrtemplate', 'itematrtemplateline'] as $table) {
	if(!preg_match('/CREATE TABLE (?:IF NOT EXISTS )?`' . $table . '` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)) throw new RuntimeException('Missing schema for ' . $table);
	$adapter->query($match[0]);
}
Zend_Db_Table::setDefaultAdapter($adapter);
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0, 'modules' => []]);
Zend_Registry::set('User', ['id' => 42, 'clientid' => 7]);

// Item category 30 and the shop category 101 of website 1 (without inquiry form); 102 is an inactive shop category.
$adapter->insert('category', ['id' => 30, 'parentid' => 0, 'type' => 'item', 'title' => 'Machines', 'activated' => 1, 'ordering' => 1, 'shopid' => 0, 'clientid' => 7]);
$adapter->insert('category', ['id' => 101, 'parentid' => 0, 'type' => 'shop', 'title' => 'Shop', 'activated' => 1, 'ordering' => 1, 'shopid' => 1, 'clientid' => 7]);
$adapter->insert('category', ['id' => 102, 'parentid' => 0, 'type' => 'shop', 'title' => 'Hidden', 'activated' => 0, 'ordering' => 2, 'shopid' => 1, 'clientid' => 7]);
$adapter->insert('shop', ['id' => 1, 'title' => 'Website', 'inquiryenabled' => 0, 'activated' => 1, 'clientid' => 7]);

// Every item is complete unless its case says otherwise: one item per rule, and the cases that must not give a hint.
$base = ['type' => 'stockItem', 'catid' => 30, 'uomid' => 1, 'taxid' => 1, 'price' => 10, 'cost' => 5, 'weight' => 1, 'length' => 1, 'width' => 1, 'height' => 1,
	'description' => '<p>Text</p>', 'shopid' => 0, 'shopenabled' => 0, 'lifecycle' => 'active', 'parentid' => 0, 'clientid' => 7, 'deleted' => 0];
$public = ['shopid' => 1, 'shopcatid' => 101, 'shopenabled' => 1, 'shopdescription' => '<p>Text</p>', 'shopdescriptionshort' => 'Short'];
$cases = [
	1 => [['gtin' => '036000291452', 'manufacturerid' => 9, 'manufacturersku' => 'MZ'], []],
	2 => [['manufacturersku' => 'M-1'], ['S1']],
	3 => [['gtin' => '4006381333931'], ['S3', 'S3g']],
	4 => [['gtin' => '4006381333931'], ['S3', 'S3g']],
	5 => [['gtin' => '4006381333931', 'parentid' => 3], ['S3', 'S3g']],
	// A family may share its number; an archived item no longer counts.
	6 => [['gtin' => '96385074'], []],
	7 => [['gtin' => '96385074', 'parentid' => 6], []],
	8 => [['gtin' => '4006381333931', 'lifecycle' => 'archived'], []],
	9 => [['manufacturerid' => 9, 'manufacturersku' => 'MX'], ['S3', 'S3m']],
	10 => [['manufacturerid' => 9, 'manufacturersku' => 'MX'], ['S3', 'S3m']],
	11 => [['catid' => 0], ['S4']],
	12 => [['lifecycle' => 'phasing_out'], ['S5']],
	13 => [['discontinuedate' => '2020-01-31'], ['S6']],
	14 => [['weight' => null], ['P1']],
	15 => [['weight' => 0], ['P1']],
	16 => [['width' => null], ['P2']],
	17 => [['packweight' => 0.5], ['P3']],
	18 => [['uomid' => null], ['P4']],
	19 => [['price' => 10, 'cost' => 12], ['R2']],
	20 => [['price' => 100, 'specialprice' => 120], ['R3']],
	21 => [['taxid' => null], ['R4']],
	// Public without price on a website without inquiry form, with empty markup as description.
	22 => [['price' => null, 'description' => "<p>&nbsp;</p>\n", 'shopdescription' => '<p> </p>', 'shopdescriptionshort' => ''] + $public, ['R1', 'T1', 'T3']],
	23 => [['shopcatid' => 102] + $public, ['T2']],
	// A service has no weight or manufacturer data to check; a delivery item needs its weight only when public.
	24 => [['type' => 'service', 'weight' => null, 'length' => null, 'manufacturersku' => 'M-9'], []],
	25 => [['type' => 'deliveryItem', 'weight' => null, 'width' => null], []],
	26 => [['type' => 'deliveryItem', 'weight' => null] + $public, ['P1']],
	// A deleted item counts for nothing, also not as duplicate of item 1.
	27 => [['deleted' => 1, 'weight' => null, 'manufacturerid' => 9, 'manufacturersku' => 'MZ'], null],
	// The foreign tenant's items share the GTIN of item 1 and the duplicates among themselves.
	28 => [['clientid' => 8, 'gtin' => '036000291452'], null],
	29 => [['clientid' => 8, 'gtin' => '036000291452'], null],
	// A GTIN of a wrong check digit, length or with letters; a valid GTIN-14 and padding spaces are right, an archived item no longer counts.
	30 => [['gtin' => '4006381333932'], ['S2', 'S2g']],
	31 => [['manufacturergtin' => '400638133393A'], ['S2', 'S2m']],
	32 => [['gtin' => '12345678901', 'manufacturergtin' => '96385075'], ['S2', 'S2g', 'S2m']],
	33 => [['gtin' => '00012345600012', 'manufacturergtin' => ' 96385074 '], []],
	34 => [['gtin' => '4006381333932', 'lifecycle' => 'archived'], []],
	// The special price counts on the days of its period, both included: an ended one leaves a public item without price
	// and no longer needs to be below the price; a future one does; a period that ends before it begins never applies.
	35 => [['price' => null, 'specialprice' => 50, 'specialpriceuntil' => '2020-01-31'] + $public, ['R1']],
	36 => [['price' => null, 'specialprice' => 50, 'specialpricefrom' => date('Y-m-d'), 'specialpriceuntil' => date('Y-m-d')] + $public, []],
	37 => [['price' => 100, 'specialprice' => 120, 'specialpriceuntil' => '2020-01-31'], []],
	38 => [['price' => 100, 'specialprice' => 120, 'specialpricefrom' => '2099-01-01'], ['R3']],
	39 => [['specialprice' => 5, 'specialpricefrom' => '2027-03-01', 'specialpriceuntil' => '2027-02-28'], ['R5']],
	// Media (stage 2): a public item without image; an image or a download without its own title; the same file twice.
	40 => [$public, ['M1']],
	41 => [[], ['M2']],
	42 => [[], ['M3']],
	43 => [[], ['M4']],
	// Attributes: the same value twice under one title and group; several values, or one value in two groups, are right.
	44 => [[], ['K2']],
	45 => [[], []],
	// PIM-132 K2: the template of technical group 60 expects a power in kW and a refrigerant; a removed line expects nothing.
	46 => [['techgroupid' => 60], ['K4']],
	47 => [['techgroupid' => 60], ['K1']],
	48 => [['techgroupid' => 60], []],
	// A value from an import, AI, a document or a data set until someone checks it; checked, hand-entered, older or removed values are right.
	49 => [[], ['K5']],
	50 => [[], []],
	// Values of one attribute at one point: two revisions of a key, the same parameters under two keys, also through a
	// third condition; different points, equal values and other instances are right.
	51 => [[], ['K6']],
	52 => [[], ['K6']],
	53 => [[], []],
	54 => [[], ['K6']],
];
foreach($cases as $id => [$values]) $adapter->insert('item', ['id' => $id, 'sku' => 'CHK-' . $id, 'title' => 'Item ' . $id] + $values + $base);
$file = static fn(int $item, string $type, string $url, ?string $title, array $values = []) => $adapter->insert('media', $values + ['parentid' => $item, 'module' => 'items', 'controller' => 'item', 'type' => $type, 'url' => $url, 'title' => $title, 'clientid' => 7]);
// The public items of the stage 1 cases have their image; deleted rows, rows of other records and of the other tenant count for nothing.
foreach([22, 23, 26, 35, 36] as $id) $file($id, 'image', 'item-' . $id . '.jpg', 'Image ' . $id);
$file(40, 'image', 'gone.jpg', 'Gone', ['deleted' => 1]);
$file(40, 'image', 'category.jpg', 'Category', ['controller' => 'category']);
$file(40, 'image', 'foreign.jpg', 'Foreign', ['clientid' => 8]);
$file(41, 'image', 'a.jpg', ' ');
$file(41, 'image', 'b.jpg', 'Front');
$file(42, 'download', 'sheet.pdf', null);
$file(42, 'file', 'internal.pdf', null);
$file(43, 'image', 'same.jpg', 'Front');
$file(43, 'image', 'same.jpg', 'Front again');
$file(43, 'download', 'same.jpg', 'Sheet');
$file(45, 'image', 'twice.jpg', 'Front');
$file(45, 'image', 'twice.jpg', 'Front', ['deleted' => 1]);
foreach([[44, 0, 'Farbe', 'rot'], [44, 0, 'Farbe', 'rot'], [45, 0, 'Farbe', 'rot'], [45, 0, 'Farbe', 'blau'], [45, 5, 'Farbe', 'rot'], [45, 0, 'Länge', '2'], [45, 0, 'Länge', '2', 1], [0, 0, 'faktor', '1'], [0, 0, 'faktor', '1']] as $row) {
	$adapter->insert('itematr', ['parentid' => $row[0], 'itemid' => $row[0], 'atrsetid' => $row[1], 'title' => $row[2], 'value' => $row[3], 'deleted' => $row[4] ?? 0, 'sku' => $row[0] ? 'CHK-' . $row[0] : 'FORM_CALC', 'ordering' => 1, 'clientid' => 7]);
}
$adapter->insert('category', ['id' => 60, 'parentid' => 0, 'type' => 'technical', 'title' => 'Compressors', 'activated' => 1, 'ordering' => 1, 'shopid' => 0, 'clientid' => 7]);
$adapter->insert('itematrtemplate', ['id' => 1, 'categoryid' => 60, 'title' => 'Compressors', 'created' => '2026-12-28', 'createdby' => 42, 'clientid' => 7]);
foreach([['power', 'kW', 0], ['refrigerant', null, 0], ['old', null, 1]] as [$key, $unit, $deleted]) {
	$adapter->insert('itematrtemplateline', ['templateid' => 1, 'attrkey' => $key, 'settitle' => 'Data', 'title' => $key, 'datatype' => $unit ? 'number' : 'text', 'unitcode' => $unit,
		'deleted' => $deleted, 'created' => '2026-12-28', 'createdby' => 42, 'clientid' => 7]);
}
// Conditions: A@1 and A@2 are revisions of one key, B@1 has the parameters of A@2; F and G share their parameters in
// another order; D, E and the foreign H have points of their own.
foreach([1 => ['A', 1, ['t' => 1]], 2 => ['A', 2, ['t' => 2]], 3 => ['B', 1, ['t' => 2]], 4 => ['D', 1, ['t' => 3]], 5 => ['E', 1, ['t' => 4]],
	6 => ['F', 1, ['a' => 1, 'b' => 2]], 7 => ['G', 1, ['b' => 2, 'a' => 1]], 8 => ['D', 1, ['t' => 4]]] as $id => [$key, $revision, $parameters]) {
	$adapter->insert('itematrcondition', ['id' => $id, 'conditionkey' => $key, 'revision' => $revision, 'kind' => 'temperature', 'title' => $key . $revision,
		'parameters_json' => json_encode($parameters), 'created' => '2026-12-28', 'createdby' => 42, 'clientid' => $id === 8 ? 8 : 7]);
}
$value = static fn(int $item, string $key, ?string $value, array $values = []) => $adapter->insert('itematr', $values + ['parentid' => $item, 'itemid' => $item, 'atrsetid' => 0,
	'title' => $key . '-' . ($values['conditionid'] ?? 0) . '-' . ($values['instancekey'] ?? ''), 'value' => $value, 'attrkey' => $key, 'sku' => 'CHK-' . $item, 'ordering' => 1, 'clientid' => 7]);
$value(46, 'power', '5', ['unitcode' => 'kW']);
$value(47, 'power', '5');
$value(47, 'refrigerant', 'R290');
$value(48, 'power', '5', ['unitcode' => 'kW']);
$value(48, 'refrigerant', 'R290');
$value(49, 'power', '5', ['origin' => 'document']);
$value(50, 'power', '5', ['origin' => 'import', 'reviewed' => '2026-12-28 10:00:00', 'reviewedby' => 42]);
$value(50, 'speed', '5', ['origin' => 'manual']);
$value(50, 'noise', '5');
$value(50, 'mass', '5', ['origin' => 'ai', 'deleted' => 1]);
// Values of the other tenant under the ids of this tenant's items count for nothing.
$value(48, 'cooling', '5', ['origin' => 'import', 'clientid' => 8]);
$value(51, 'cooling', '5', ['conditionid' => 1]);
$value(51, 'cooling', '6', ['conditionid' => 2]);
$value(52, 'cooling', '5', ['conditionid' => 6, 'unitcode' => 'kW']);
$value(52, 'cooling', '5', ['conditionid' => 7, 'unitcode' => 'W']);
$value(53, 'cooling', '5', ['conditionid' => 4]);
$value(53, 'cooling', '6', ['conditionid' => 5]);
$value(53, 'heating', '5', ['conditionid' => 6, 'unitcode' => 'kW']);
$value(53, 'heating', '5', ['conditionid' => 7, 'unitcode' => 'kW']);
$value(53, 'power', '5', ['conditionid' => 1, 'instancekey' => 'x']);
$value(53, 'power', '6', ['conditionid' => 2, 'instancekey' => 'y']);
$value(53, 'flow', '5', ['conditionid' => 1]);
$value(53, 'flow', '6', ['conditionid' => 2, 'deleted' => 1]);
$value(54, 'cooling', '5', ['conditionid' => 1]);
$value(54, 'cooling', '7', ['conditionid' => 3]);
$expected = array_filter(array_map(static fn(array $case) => $case[1], $cases), static fn($flags) => $flags !== null);
$hinted = array_keys(array_filter($expected));

$service = new Items_Service_ProductChecks();
$selection = new Items_Service_ItemSelection();
checkHints(refused(fn() => $service->counts([]), InvalidArgumentException::class, 'MESSAGES_ACCESS_DENIED')
	&& refused(fn() => $service->flags([1]), InvalidArgumentException::class, 'MESSAGES_ACCESS_DENIED'), 'Hints without the permission to view items');
$adapter->insert('permission', ['userid' => 42, 'items' => json_encode(['item' => ['view']]), 'clientid' => 7]);

// The rules of each item, with the part of a duplicate; foreign, deleted and invalid ids give nothing.
$flags = $service->flags(array_merge(array_keys($cases), [0, -1]));
checkHints(array_keys($flags) === array_keys($expected), 'Hints of foreign or deleted items: ' . json_encode(array_keys($flags)));
foreach($expected as $id => $rules) checkHints($flags[$id] === $rules, "Item $id has the hints " . json_encode($flags[$id]) . ' instead of ' . json_encode($rules));
checkHints($service->flags([]) === [] && $service->flags([28]) === [], 'Hints for no or for foreign items');
// The attributes tab marks the values of a contradiction, from the item's active rows as Items_Service_AttributeSettings reads them.
$contradicting = static function(int $item) use ($adapter): array {
	$rows = $adapter->fetchAll('SELECT id, attrkey, instancekey, conditionid, value, unitcode FROM itematr WHERE clientid = 7 AND parentid = ? AND deleted = 0 ORDER BY id', [$item]);
	return [Items_Service_ProductChecks::contradicting($rows, 7), array_map('intval', array_column($rows, 'id'))];
};
foreach([51, 52, 54] as $item) {
	[$marked, $all] = $contradicting($item);
	checkHints($marked === $all, "The contradicting values of item $item: " . json_encode($marked));
}
checkHints($contradicting(53)[0] === [] && $contradicting(48)[0] === [], 'Values without contradiction are marked');

// One count per rule over all matches, without the check filter itself.
$counts = $service->counts(['check' => 'P1']);
$perRule = array_fill_keys(array_keys(Items_Service_ProductChecks::RULES), 0);
foreach($expected as $rules) foreach(array_intersect($rules, array_keys($perRule)) as $rule) $perRule[$rule]++;
checkHints($counts === ['total' => count($expected), 'any' => count($hinted), 'rules' => $perRule], 'Counts ' . json_encode($counts));
checkHints($service->counts(['manufacturerid' => 9]) === ['total' => 3, 'any' => 2, 'rules' => ['S3' => 2] + array_fill_keys(array_keys($perRule), 0)], 'Counts ignore the other filters');
checkHints(refused(fn() => $service->counts(['catid' => ['30']]), InvalidArgumentException::class, 'Invalid item selection'), 'Counts accept a list value');

// The check filter selects the same items in the item list and in the item selection of bulk changes and exports.
$listIds = static function(array $params): array {
	$config = ['module' => 'items', 'controller' => 'item'] + Items_Model_Entity_Item::listConfig();
	[$items] = (new DEEC_List_Query())->fetch($params + ['_export' => true], [], $config);
	$ids = array_map(static fn($row) => (int)$row['id'], $items instanceof Traversable ? iterator_to_array($items) : (array)$items);
	sort($ids);
	return $ids;
};
$filterCases = [['M1', [40]], ['K2', [44]], ['K4', [46]], ['K1', [47]], ['K5', [49]], ['K6', [51, 52, 54]], ['P1', [14, 15, 26]], ['S2', [30, 31, 32]], ['S3', [3, 4, 5, 9, 10]], ['R1', [22, 35]], [Items_Service_ProductChecks::ANY, $hinted], ['unknown', []], ['0', array_keys($expected)]];
foreach($filterCases as [$value, $ids]) {
	checkHints($selection->resolve(['filter' => ['check' => $value]], 100)['ids'] === $ids, "The selection of the check $value: " . json_encode($selection->resolve(['filter' => ['check' => $value]], 100)));
	checkHints($listIds(['check' => $value]) === $ids, "The item list of the check $value: " . json_encode($listIds(['check' => $value])));
}
checkHints($listIds(['check' => 'S3', 'keyword' => 'Item 9']) === [9], 'The check filter does not combine with the search');

// A hint disappears as soon as the data is right: an inquiry form on the website is a way to ask for the price.
$adapter->update('shop', ['inquiryenabled' => 1], 'id = 1');
checkHints($service->flags([22]) === [22 => ['T1', 'T3']], 'The inquiry form does not end the price hint');

// The other tenant counts its own items: its two items share a GTIN, item 1 of tenant 7 does not count.
Zend_Registry::set('Client', ['id' => 8, 'parentid' => 0, 'modules' => []]);
Zend_Registry::set('User', ['id' => 43, 'clientid' => 8]);
$adapter->insert('permission', ['userid' => 43, 'items' => json_encode(['item' => ['view']]), 'clientid' => 8]);
checkHints($service->flags([1, 28, 29]) === [28 => ['S3', 'S3g'], 29 => ['S3', 'S3g']] && $service->counts([])['total'] === 2, 'Hints across tenants');
checkHints($listIds(['check' => 'S3']) === [28, 29], 'The item list of the other tenant');

// The GTIN rule decides as Items_Service_ProductCodes::gtinValid() does on the trimmed value, for each length and check digit.
$gtinInvalid = new ReflectionMethod(Items_Service_ProductChecks::class, 'gtinInvalid');
$samples = ['', ' ', '0', '00000000', '96385074', '96385075', '036000291452', '036000291453', '4006381333931', '4006381333930', '00012345600012', '10012345600012',
	'1234567', '123456789', '1234567890', '12345678901', '123456789012345', '4006381333931 ', ' 4006381333931', '40063813339-1', '400638133393a', '+96385074', '4.006381333931'];
mt_srand(131);
foreach([8, 12, 13, 14] as $length) for($sample = 0; $sample < 50; $sample++) {
	// Half of them with the right check digit, the other half with a wrong one.
	$digits = '';
	$sum = 0;
	for($position = 1; $position < $length; $position++) {
		$digit = mt_rand(0, 9);
		$digits .= $digit;
		$sum += $digit * (($length - $position) % 2 ? 3 : 1);
	}
	$samples[] = $digits . ((10 - $sum % 10 + $sample % 2) % 10);
}
foreach($samples as $value) {
	$sql = (int)$adapter->fetchOne('SELECT ' . $gtinInvalid->invoke(null, 'g.value') . ' FROM (SELECT ? AS value) g', [$value]);
	$php = trim($value) !== '' && !Items_Service_ProductCodes::gtinValid(trim($value));
	checkHints($sql === (int)$php, 'The GTIN rule decides on ' . json_encode($value) . ' unlike Items_Service_ProductCodes::gtinValid()');
}
checkHints(count(array_filter($samples, static fn($value) => Items_Service_ProductCodes::gtinValid($value))) > 100, 'Too few valid GTIN samples');

checkHints((int)$adapter->fetchOne('SELECT COUNT(*) FROM item') === count($cases) && (int)$adapter->fetchOne("SELECT COUNT(*) FROM item WHERE modified IS NOT NULL") === 0, 'The checks changed items');

// Time of the counts (one query for all rules) and of the reasons of a list page with about 10,000 items: a measurement
// without a time limit.
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0, 'modules' => []]);
Zend_Registry::set('User', ['id' => 42, 'clientid' => 7]);
while((int)$adapter->fetchOne('SELECT COUNT(*) FROM item WHERE clientid = 7') < 10000) {
	$adapter->query("INSERT INTO item (parentid, catid, shopid, shopcatid, sku, gtin, title, type, shopenabled, description, shopdescription, shopdescriptionshort, cost, price, specialprice, taxid, uomid,
		manufacturerid, manufacturersku, length, width, height, weight, packweight, clientid, deleted, lifecycle, discontinuedate)
		SELECT 0, catid, shopid, shopcatid, CONCAT(sku, '-', id), IF(gtin IS NULL, NULL, CONCAT(gtin, id % 50)), title, type, shopenabled, description, shopdescription, shopdescriptionshort, cost, price, specialprice, taxid, uomid,
		manufacturerid, manufacturersku, length, width, height, weight, packweight, 7, 0, lifecycle, discontinuedate FROM item WHERE clientid = 7 AND deleted = 0");
}
$start = hrtime(true);
$counts = $service->counts([]);
$countTime = (hrtime(true) - $start) / 1e9;
$start = hrtime(true);
$service->flags($adapter->fetchCol('SELECT id FROM item WHERE clientid = 7 AND deleted = 0 ORDER BY id DESC LIMIT 25'));
$flagTime = (hrtime(true) - $start) / 1e9;
checkHints($counts['total'] >= 10000 && $counts['any'] > 0, 'The large counts: ' . json_encode($counts));
printf("TIMING: counts of %d items %.3f s, reasons of 25 rows %.3f s\n", $counts['total'], $countTime, $flagTime);
echo "PASS: {$checks} product check hints (rules per item type, duplicates, public items, counts, list and selection filter, rights, tenants)\n";
