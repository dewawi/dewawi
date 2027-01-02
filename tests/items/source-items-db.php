<?php

// Run with: python3 tests/items/source-items-db.py (isolated MariaDB and installation folder only).
// Item fields from manufacturer documents read on the source path (Items_Service_SourceFormat area item,
// Items_Service_SourceItems): the rule schema with units, rows held back with their reason, the preview without writes,
// hand corrections and conflicts against the last value taken over (sourcejobvalue, R9/R9a), saving through the item import
// with its fingerprint, only the confirmed fields of a public item, rights and tenants; prices never change. Synthetic PDFs.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$work = $argv[1] ?? '';
if (!preg_match('#^/tmp/dewawi-source-items-db-[a-zA-Z0-9_]+$#D', $work) || !is_dir($work)) { echo "SKIP: start the isolated database with python3 tests/items/source-items-db.py\n"; exit; }
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
define('BASE_PATH', $work);
define('APPLICATION_PATH', $root . '/application');
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
require $root . '/vendor/autoload.php';
spl_autoload_register(static function (string $class) use ($root): void {
	$path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php');
	if (!$path && preg_match('/^([A-Z][a-z]+)_(Model|Service)_(\w+)$/D', $class, $parts)) $path = $root . '/application/' . ($parts[1] === 'Application' ? '' : 'modules/' . strtolower($parts[1]) . '/')
		. strtolower($parts[2]) . 's/' . str_replace('_', '/', $parts[3]) . '.php';
	if ($path && is_file($path)) require_once $path;
});
require __DIR__ . '/pdf-table-fixtures.php';
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });

$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) { fwrite(STDERR, "FAIL: $message\n"); exit(1); } }
function fails(callable $run): string { try { $run(); return 'none'; } catch (Throwable $e) { return $e->getMessage(); } }

$db = Zend_Db::factory('Pdo_Mysql', ['host' => 'localhost', 'unix_socket' => $work . '/mysql.sock', 'username' => 'root', 'password' => '', 'dbname' => 'source_items_test', 'charset' => 'utf8mb4']);
Zend_Db_Table::setDefaultAdapter($db);
Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());
$required = static function (string $table) use ($db): array {
	$values = [];
	foreach ($db->fetchAll("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'", [$table]) as $column) {
		$values[$column['COLUMN_NAME']] = str_contains($column['DATA_TYPE'], 'int') || in_array($column['DATA_TYPE'], ['decimal', 'float', 'double'], true) ? 0 : (in_array($column['DATA_TYPE'], ['date', 'datetime', 'timestamp'], true) ? '2026-01-01' : '');
	}
	return $values;
};

// Tenant 7 with its administrator 71, 73 (items, documents only as staff), 75 (items, purchase prices only to view) and 77
// (items only to view); the foreign tenant 8 with 81.
foreach ([7, 8] as $client) $db->insert('client', ['id' => $client, 'parentid' => 0, 'company' => 'Mandant ' . $client, 'activated' => 1] + $required('client'));
$items = json_encode(['item' => ['view', 'add', 'edit']]);
foreach ([71 => [7, 1, $items, null], 73 => [7, 0, $items, ['documents' => ['view']]], 75 => [7, 0, json_encode(['item' => ['view', 'add', 'edit'], 'purchaseprice' => ['view']]), ['documents' => ['edit']]],
	77 => [7, 0, json_encode(['item' => ['view']]), ['documents' => ['edit']]], 81 => [8, 1, $items, null]] as $id => [$client, $admin, $rights, $default]) {
	$db->insert('user', ['id' => $id, 'name' => 'Konto ' . $id, 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => 0] + $required('user'));
	$db->insert('permission', ['userid' => $id, 'clientid' => $client, 'deleted' => 0, 'items' => $rights, 'default' => $default ? json_encode($default) : null]);
}
$as = static function (int $user, int $client = 0) use ($db): void {
	$client = $client ?: (int)$db->fetchOne('SELECT clientid FROM user WHERE id = ?', [$user]);
	Zend_Auth::getInstance()->getStorage()->write((object)['id' => $user, 'clientid' => $client]);
	Zend_Registry::set('User', ['id' => $user, 'clientid' => $client, 'admin' => (int)$db->fetchOne('SELECT admin FROM user WHERE id = ?', [$user])]);
	Zend_Registry::set('Client', ['id' => $client, 'parentid' => 0, 'modules' => []]);
};
foreach ([[3, 7], [4, 7], [5, 8], [6, 7]] as [$id, $client]) $db->insert('manufacturer', ['id' => $id, 'name' => 'Hersteller ' . $id, 'clientid' => $client, 'deleted' => 0] + $required('manufacturer'));
$item = static function (int $id, string $number, int $manufacturer = 3, int $client = 7, array $values = []) use ($db, $required): void {
	$db->insert('item', $values + ['id' => $id, 'clientid' => $client, 'sku' => 'A-' . $id, 'title' => 'Artikel ' . $id, 'manufacturerid' => $manufacturer, 'manufacturersku' => $number, 'currency' => 'EUR', 'cost' => 500, 'price' => 900,
		'deleted' => 0] + $required('item'));
};
// Item 1 is public in a shop with its slug; 3 and 4 were corrected by hand after a take-over (records below).
$item(1, 'MX-10', 3, 7, ['shopid' => 1, 'shopcatid' => 5, 'shopenabled' => 1, 'shoptitle' => 'Shop 1', 'description' => 'Alt', 'lifecycle' => 'active']);
$item(2, 'MX-12', 3, 7, ['weight' => 0.98]);
$item(3, 'MX-14', 3, 7, ['title' => 'Hand 3', 'weight' => 0.5]);
$item(4, 'MX-16', 3, 7, ['title' => 'Hand <4>']);
foreach ([5 => 'MX-18', 6 => 'MX-20', 7 => 'MX-22', 8 => 'MX-24'] as $id => $number) $item($id, $number);
$item(9, 'OT-1', 4);
$item(10, 'MX-10', 5, 8);
$db->insert('slug', ['shopid' => 1, 'parentid' => 5, 'module' => 'shops', 'controller' => 'item', 'entityid' => 1, 'slug' => 'artikel-1', 'clientid' => 7]);
$money = static fn(): array => $db->fetchAll('SELECT id, cost, price FROM item ORDER BY id');
$prices = static fn(): array => [(int)$db->fetchOne('SELECT COUNT(*) FROM pricelist'), (int)$db->fetchOne('SELECT COUNT(*) FROM itemprice'), (int)$db->fetchOne('SELECT COUNT(*) FROM itemsupplier')];
$rows = static fn(): array => $db->fetchAll('SELECT * FROM item ORDER BY id');
$slugs = static fn(): array => $db->fetchAll('SELECT * FROM slug ORDER BY id');
$records = static fn(): array => $db->fetchAll('SELECT itemid, field, value, page, createdby FROM sourcejobvalue ORDER BY id');
$before = $money();

// --- The rule of area item: fields of the list only, the unit of each length and weight read ---------------------------
$rule = ['version' => 1, 'area' => 'item', 'units' => ['length' => 'mm', 'weight' => 'g'], 'columns' => ['manufacturersku' => ['Codice'], 'title' => [' Descrizione '], 'weight' => ['Peso g'], 'length' => ['Lunghezza mm']]];
$checked = Items_Service_SourceFormat::check($rule);
check($checked === ['version' => 1, 'area' => 'item', 'units' => ['length' => 'mm', 'weight' => 'g'], 'number' => null, 'columns' => ['manufacturersku' => ['Codice'], 'title' => ['Descrizione'], 'length' => ['Lunghezza mm'], 'weight' => ['Peso g']]], 'The checked rule ' . json_encode($checked));
check(Items_Service_SourceFormat::check(['units' => [], 'columns' => ['sku' => ['Art.'], 'gtin' => ['EAN'], 'ctn' => ['HS']]] + $rule)['units'] === [], 'Without lengths or weights no unit');
foreach ([['columns' => ['manufacturersku' => ['Codice']]], ['columns' => ['title' => ['Descrizione']]], ['columns' => ['price' => ['VK']] + $rule['columns']], ['columns' => ['cost' => ['EK']] + $rule['columns']],
	['columns' => ['listprice' => ['Listino']] + $rule['columns']], ['columns' => ['lifecycle' => ['Stato']] + $rule['columns']], ['columns' => ['catid' => ['Kat']] + $rule['columns']], ['columns' => ['shopid' => ['Shop']] + $rule['columns']],
	['columns' => ['manufacturerid' => ['Hersteller']] + $rule['columns']], ['columns' => ['inventory' => ['Lager']] + $rule['columns']], ['basis' => 'net'], ['priceunit' => 1], ['currency' => 'EUR'], ['version' => 2], ['area' => 'items'],
	['columns' => ['title' => ['Codice']] + $rule['columns']]] as $change) {
	check(fails(static fn() => Items_Service_SourceFormat::check(array_merge($rule, $change))) === 'ITEMS_SOURCE_RULE', 'Refused rule ' . json_encode($change));
}
foreach ([['units' => []], ['units' => ['length' => 'mm']], ['units' => ['length' => 'inch', 'weight' => 'g']], ['units' => ['length' => 'mm', 'weight' => 'lb']], ['units' => ['length' => 'mm', 'weight' => 'g', 'volume' => 'l']],
	['units' => ['mm', 'g']], ['units' => 'mm'], ['units' => ['length' => 1, 'weight' => 'g']]] as $change) {
	check(fails(static fn() => Items_Service_SourceFormat::check(array_merge($rule, $change))) === 'ITEMS_SOURCE_RULE_UNIT', 'Refused units ' . json_encode($change));
}
check(fails(static fn() => Items_Service_SourceFormat::check(['units' => ['length' => 'mm']] + ['columns' => ['sku' => ['Art.'], 'title' => ['Name']]] + $rule)) === 'ITEMS_SOURCE_RULE_UNIT', 'A unit without a length read');
$as(71);
$formats = new Items_Service_SourceFormat();
$first = $formats->save(3, 'Ricambi', $rule);
$formats->review($first);
$metres = $formats->save(3, 'Ricambi m', ['units' => ['length' => 'm', 'weight' => 'kg']] + $rule);
$formats->review($metres);
$swiss = $formats->save(3, 'Ricambi CH', ['units' => ['length' => 'm', 'weight' => 'kg'], 'number' => ['decimal' => '.', 'thousands' => "'"]] + $rule);
$formats->review($swiss);
$prices3 = $formats->save(3, 'Listino', ['version' => 1, 'area' => 'pricelist', 'basis' => 'net', 'currency' => 'EUR', 'priceunit' => 1, 'columns' => ['manufacturersku' => ['Codice'], 'listprice' => ['Peso g']]]);
$formats->review($prices3);
check(fails(static fn() => $formats->rule($first, 'pricelist')) === 'ITEMS_SOURCE_RULE_NOT_FOUND' && fails(static fn() => $formats->rule($prices3, 'item')) === 'ITEMS_SOURCE_RULE_NOT_FOUND' && $formats->rule($first, 'item')['rule'] === $checked,
	'A rule is used only in its area');
// SEC note 28.12.: a removed revision is not given back for the same rule; it gets the next revision.
$removed = $formats->save(3, 'Weg', $rule);
$formats->remove($removed);
$again = $formats->save(3, 'Weg', $rule);
check($again !== $removed && $db->fetchCol('SELECT revision FROM sourceformat WHERE name = ? ORDER BY revision', ['Weg']) === ['1', '2'], 'A removed revision is not given back');
$formats->review($again);
// An attribute rule (PIM-132 Q3) is stored and used like the others, only in its area.
$attributeRule = ['version' => 1, 'area' => 'attribute', 'columns' => ['manufacturersku' => ['Codice']], 'attributes' => [['headers' => ['Potenza kW'], 'attrkey' => 'heating_capacity', 'unit' => 'kW', 'condition' => 'a7_w35@1']], 'models' => ['row' => 0]];
$attributes6 = $formats->save(6, 'Prestazioni', $attributeRule);
$formats->review($attributes6);
check($formats->rule($attributes6, 'attribute')['rule'] === Items_Service_SourceFormat::check($attributeRule) && $formats->save(6, 'Prestazioni', $attributeRule) === $attributes6
	&& fails(static fn() => $formats->rule($attributes6, 'item')) === 'ITEMS_SOURCE_RULE_NOT_FOUND' && fails(static fn() => $formats->rule($first, 'attribute')) === 'ITEMS_SOURCE_RULE_NOT_FOUND', 'An attribute rule is used only in its area');
// Item rules need the right to edit items, not the rights of purchase prices; price rules stay with the price list import.
$as(75);
check(array_column((new Items_Service_SourceFormat())->rules(3), 'name') === ['Ricambi', 'Ricambi CH', 'Ricambi m', 'Weg'] && fails(static fn() => (new Items_Service_SourceFormat())->rule($prices3, 'pricelist')) === 'MESSAGES_ACCESS_DENIED'
	&& fails(static fn() => (new Items_Service_SourceFormat())->review($prices3)) === 'MESSAGES_ACCESS_DENIED' && (new Items_Service_SourceFormat())->rule($first, 'item')['id'] === $first
	&& (new Items_Service_SourceFormat())->rule($attributes6, 'attribute')['id'] === $attributes6, 'Item rules without the rights of purchase prices: ' . json_encode((new Items_Service_SourceFormat())->rules(3)));
$as(77);
foreach ([static fn() => (new Items_Service_SourceFormat())->save(3, 'Ricambi', $rule), static fn() => (new Items_Service_SourceFormat())->rule($first, 'item'), static fn() => (new Items_Service_SourceFormat())->rules(),
	static fn() => (new Items_Service_SourceFormat())->remove($first)] as $call) check(fails($call) === 'MESSAGES_ACCESS_DENIED', 'Rules without the right to edit items');
$as(81);
check(fails(static fn() => (new Items_Service_SourceFormat())->rule($first, 'item')) === 'ITEMS_SOURCE_RULE_NOT_FOUND' && (new Items_Service_SourceFormat())->rules() === [], 'Another tenant sees no rule');
$as(71);

// --- A spare parts list read by the worker -------------------------------------------------------------------------------
$catalog = PdfTableFixtures::pdf([
	array_merge([[20, 20, 'Ricambi 2028']], PdfTableFixtures::table([20, 60, 110, 150], 40, [['Codice', 'Descrizione', 'Peso g', 'Lunghezza mm'], ['MX-10', 'Kuehler A', '9500', '1205'], ['MX-12', 'Artikel 2', '980', null],
		['MX-14', 'Alt 3', '500', null], ['MX-16', 'Neu 4', '2000', null], ['MX-99', 'Fremd', '10', null], ['MX-18', 'Kuehler 5', '700', null], ['MX-18', 'Kuehler 5', '700', null], ['MX-20', 'Kuehler 6', '100', null],
		['MX-20', 'Kuehler 6b', '100', null], ['MX-22', 'Kuehler 7', '-5', null], ['MX-24', 'Kuehler 8', '1', '0,12345'], [null, 'Ohne', '15', null], ['OT-1', 'Fremd', '20', null]])),
	PdfTableFixtures::table([20, 70, 120], 40, [['Modell', 'MX-10', 'MX-12'], ['Leistung kW', '10', '12'], ['Gewicht kg', '95', '98']]),
]);
$source = new Items_Service_Source();
$job = $source->create('Ricambi 2028', 3);
$db->query('INSERT INTO librarycontent (clientid, sha256, size, contenttype, created) VALUES (7, ?, ?, ?, NOW())', [hash('sha256', $catalog), strlen($catalog), 'application/pdf']);
$path = DEEC_Storage::library(7, hash('sha256', $catalog));
mkdir(dirname(BASE_PATH . '/' . $path), 0770, true);
file_put_contents(BASE_PATH . '/' . $path, $catalog);
$db->insert('librarydocument', ['clientid' => 7, 'title' => 'Ricambi', 'created' => '2026-01-01 10:00:00', 'createdby' => 71]);
$db->insert('libraryversion', ['clientid' => 7, 'knowledgeid' => (int)$db->lastInsertId(), 'filename' => 'ricambi.pdf', 'contenttype' => 'application/pdf', 'size' => strlen($catalog), 'sha256' => hash('sha256', $catalog), 'status' => 'ok',
	'created' => '2026-01-01 10:00:00', 'createdby' => 71, 'modified' => '2026-01-01 10:00:00', 'modifiedby' => 71]);
$file = $source->capture($job, (int)$db->lastInsertId());
$sources = new Items_Service_SourceItems();
check(fails(static fn() => $sources->preview($file, $first)) === 'ITEMS_SOURCE_UNREAD', 'A file not read yet gives no fields');
$run = (new Items_Service_SourceWorker($db))->run(60);
check($run['done'] === 1, 'The worker read the list: ' . json_encode($run));
// The take-over before the hand corrections of items 3 and 4 (R9): the last values from a source.
foreach ([[3, 'Alt 3'], [4, 'Alt 4']] as [$id, $value]) $db->insert('sourcejobvalue', ['clientid' => 7, 'jobid' => $job, 'fileid' => $file, 'itemid' => $id, 'field' => 'title', 'value' => $value, 'page' => 1, 'created' => '2026-01-01 10:00:00', 'createdby' => 71]);
$public = $rows();
$slug = $slugs();

$preview = $sources->preview($file, $first);
check($preview['tables'] === [['table' => 1, 'pages' => [1], 'state' => 'used'], ['table' => 2, 'pages' => [2], 'state' => 'columns']] && !$preview['partial'] && !isset($preview['entries'], $preview['document']), 'Tables chosen by the rule: ' . json_encode($preview['tables']));
check(array_map(static fn($row) => [$row['line'], $row['page'], $row['identifier'], $row['reason'], $row['lines'] ?? null], $preview['held']) === [[5, 1, 'MX-99', 'missing', null], [8, 1, 'MX-20', 'duplicate_identity', [9]], [9, 1, 'MX-20', 'duplicate_identity', [8]],
	[10, 1, 'MX-22', 'number_negative', null], [11, 1, 'MX-24', 'decimal', null], [12, 1, '', 'identifier', null], [13, 1, 'OT-1', 'missing', null]] && $preview['heldcount'] === 7, 'Rows held back: ' . json_encode($preview['held']));
check(array_values($preview['elsewhere']) === ['Hersteller 4'] && !$preview['summary']['check'], 'An unmatched number of another manufacturer is named');
$fields = static fn(array $preview): array => array_map(static fn($entry) => [$entry['itemid'], array_map(static fn($field) => [$field['old'], $field['new'], $field['state'], $field['manual']], $entry['fields']), $entry['duplicates']], $preview['changes']);
check($fields($preview) === [
	[1, ['title' => ['Artikel 1', 'Kuehler A', 'change', false], 'weight' => ['', '9.5000', 'change', false], 'length' => ['', '120.5000', 'change', false]], []],
	[3, ['title' => ['Hand 3', 'Alt 3', 'kept', true], 'weight' => ['0.5000', '0.5000', 'same', false]], []],
	[4, ['title' => ['Hand <4>', 'Neu 4', 'conflict', true], 'weight' => ['', '2.0000', 'change', false]], []],
	[5, ['title' => ['Artikel 5', 'Kuehler 5', 'change', false], 'weight' => ['', '0.7000', 'change', false]], [7]]], 'The changes per item and field: ' . json_encode($fields($preview)));
check($preview['changes'][1]['fields']['title']['last'] === 'Alt 3' && $preview['changes'][0]['fields']['title']['last'] === null && $preview['sources'][4] === ['page' => 1, 'table' => 1, 'row' => 4], 'The last value taken over and the source of each line');
check(array_diff_key($preview['summary'], ['check' => true]) === ['rows' => 13, 'items' => 5, 'changed' => 3, 'fields' => 6, 'unchanged' => 1, 'kept' => 1, 'conflicts' => 1, 'duplicates' => 1, 'held' => 7, 'missing' => 2], 'Summary: ' . json_encode($preview['summary']));
check($rows() === $public && $slugs() === $slug && count($records()) === 2 && $prices() === [0, 0, 0], 'The preview wrote something');
// The rows without an item, for proposing new items: only identity state new, with the values the preview read.
$proposed = $sources->newRows($file, $first);
check(array_map(static fn(array $row): array => [$row['line'], $row['page'], $row['sku'], $row['manufacturersku'], $row['values']], $proposed['new']) === [[5, 1, '', 'MX-99', ['title' => 'Fremd', 'weight' => '0.0100']], [13, 1, '', 'OT-1', ['title' => 'Fremd', 'weight' => '0.0200']]]
	&& $proposed['manufacturerid'] === 3 && $proposed['document'] === ['jobid' => $job, 'fileid' => $file] && $proposed['context']['file'] === $file && array_values($proposed['elsewhere']) === ['Hersteller 4']
	&& $sources->newRows($file, $first, true) === $proposed && !isset($preview['new']) && $rows() === $public, 'Rows for new items: ' . json_encode($proposed));
// A number the document writes otherwise than the item (P-E) names the item if exactly one of the manufacturer fits: item 2
// carried as 'mx 99' takes the row of MX-99, which is then neither held nor proposed as a new item (its old number MX-12 is).
$db->update('item', ['manufacturersku' => 'mx 99'], 'id = 2');
$spelled = $sources->preview($file, $first);
check(array_column($spelled['held'], 'identifier', 'line')[2] === 'MX-12' && !isset(array_column($spelled['held'], 'identifier', 'line')[5]) && in_array(2, array_column($spelled['changes'], 'itemid'), true)
	&& $spelled['summary']['missing'] === 2 && array_column($sources->newRows($file, $first)['new'], 'manufacturersku') === ['MX-12', 'OT-1'], 'A number written otherwise: ' . json_encode([$spelled['held'], array_column($spelled['changes'], 'itemid'), $spelled['summary']]));
$db->update('item', ['manufacturersku' => 'MX-12'], 'id = 2');
// The preview as the page shows it: every text translated, values of items and documents escaped.
$translate = new DEEC_Translate('de_DE');
$translate->loadModule('items');
Zend_Registry::set('DEEC_Translate', $translate);
Zend_Registry::set('Zend_Locale', new Zend_Locale('de_DE'));
Zend_Controller_Front::getInstance()->setRequest(new Zend_Controller_Request_Http());
Zend_Controller_Front::getInstance()->getRouter()->addDefaultRoutes();
$view = new Zend_View();
$view->addHelperPath($root . '/application/views/helpers', 'Zend_View_Helper');
$view->setScriptPath($root . '/application/modules/items/views/scripts');
$view->sourceItems = $preview;
$html = $view->render('partials/source-items.phtml');
check(str_contains($html, 'Hand &lt;4&gt;') && !str_contains($html, 'Hand <4>') && !preg_match('/ITEMS_[A-Z_]+/', $html) && str_contains($html, 'Korrektur bleibt') && str_contains($html, '120,5') && str_contains($html, 'Zurückgestellte Zeilen (7)') && str_contains($html, 'Geänderte Artikel: 3') && substr_count($html, '<tbody>') === 5 && str_contains($html, 'bei Bedarf am Artikel von Hand eintragen') && str_contains($html, 'Korrekturen von Hand bleiben: 1') && str_contains($html, 'Formatregel „Ricambi“, Revision 1'),
	'The preview page: ' . $html);
if (isset($argv[2])) file_put_contents($argv[2], $html);
// The number format reasons name a value, not an amount: they also hold back lengths and weights (VM-144).
check(str_starts_with($view->translate('ITEMS_IMPORT_REASON_decimal_format'), 'Der Wert passt nicht') && str_starts_with($view->translate('ITEMS_IMPORT_REASON_decimal_ambiguous'), 'Der Wert ist mehrdeutig')
	&& str_starts_with($view->translate('ITEMS_IMPORT_REASON_decimal_unformatted'), 'Der Wert hat'), 'Neutral number format reasons');
// Lengths in metres and weights in kilograms as stored; a value that does not fit four decimals is held back.
$metric = $sources->preview($file, $metres);
check($metric['changes'][0]['fields']['length']['new'] === '120500.0000' && $metric['changes'][0]['fields']['weight']['new'] === '9500.0000' && !in_array(11, array_column($metric['held'], 'line'), true), 'Units of the rule: ' . json_encode($metric['changes'][0]));
// The number format of the item rule (KO 29.12.): under decimal point the "0,12345" of line 11 does not fit and is held back,
// the plain numbers of the other lines are read as before.
$pointed = $sources->preview($file, $swiss);
check(array_column(array_filter($pointed['held'], static fn($row) => $row['line'] === 11), 'reason') === ['decimal_format'] && $pointed['changes'][0]['fields']['weight']['new'] === '9500.0000', 'The number format of the item rule: ' . json_encode($pointed['held']));
// Lengths and weights with thousands signs (KO 29.12.): "1.250" kg was read as 1.25 kg before; it is ambiguous with or
// without a format, a thousands sign needs the format of the rule, and "1250" or "1,25" stay plain under it.
$german = ['decimal' => ',', 'thousands' => '.'];
$space = ['decimal' => ',', 'thousands' => ' '];
$swissSign = ['decimal' => '.', 'thousands' => "'"];
$plain = static function(string $value, ?array $number, string $field): string {
	try {
		return Items_Service_SourceFormat::plain($value, $number, 1, $field);
	} catch (Items_Service_ImportValueError $error) {
		return $error->reason;
	}
};
foreach ([['1.250', null, 'weight', 'decimal_ambiguous'], ['1,250', null, 'length', 'decimal_ambiguous'], ['1.250', $german, 'weight', 'decimal_ambiguous'], ['1.250,5', null, 'weight', 'decimal_unformatted'],
	['1.250,5', $german, 'weight', '1250.5'], ['12.500,25', $german, 'length', '12500.25'], ['1250', $german, 'weight', '1250'], ['1,25', $german, 'weight', '1.25'], ['0,12345', $german, 'length', '0.12345'],
	['1.25', $german, 'length', 'decimal_format'], ['1.250.000', $german, 'length', 'decimal_format'], ['1250', null, 'weight', '1250'], ['1,25', null, 'weight', '1.25'], ['0,12345', null, 'length', '0.12345'],
	['12 kg', $german, 'weight', 'decimal'], ['-1.250,5', $german, 'weight', '-1250.5'],
	// A space or apostrophe the rule names also groups a whole number (E-7 F2): strictly in threes, one sign throughout, a
	// no-break space as the space; without the rule, with another sign or with a point or comma nothing changes.
	['1 245', $space, 'length', '1245'], ['12 345 678', $space, 'length', '12345678'], ["1\u{a0}245", $space, 'length', '1245'], ["1\u{202f}245", $space, 'length', '1245'], ['-1 245', $space, 'weight', '-1245'],
	['1 245,5', $space, 'length', '1245.5'], ["1'245", $swissSign, 'length', '1245'], ["1\u{2019}245", $swissSign, 'length', '1245'], ["1'245'000", $swissSign, 'weight', '1245000'],
	['1 2345', $space, 'length', 'decimal_format'], ['12 34', $space, 'length', 'decimal_format'], ["1 245'000", $space, 'length', 'decimal_format'], ["1 245\u{a0}000", $space, 'length', '1245000'],
	['1 245', null, 'length', 'decimal_unformatted'], ['1 245', $swissSign, 'length', 'decimal_format'], ["1'245", $space, 'length', 'decimal_format'], ['1 245', $german, 'length', 'decimal_format'],
	['1.250', $space, 'length', 'decimal_ambiguous'], ['1,250', $swissSign, 'length', 'decimal_ambiguous']] as [$value, $number, $field, $expected]) {
	check($plain($value, $number, $field) === $expected, 'Number ' . json_encode([$value, $number, $field]) . ': ' . $plain($value, $number, $field));
}

// Saving: the same reading under the lock; a field changed in between is another preview.
$db->update('item', ['title' => 'Zwischendurch'], ['id = ?' => 2]);
check(fails(static fn() => $sources->save($file, $first, $preview['fingerprint'])) === 'ITEMS_EXCEL_CHANGED' && $rows()[0] === $public[0], 'A preview from before a change of an item');
$db->update('item', ['title' => 'Artikel 2'], ['id = ?' => 2]);
$db->insert('sourcejobvalue', ['clientid' => 7, 'jobid' => $job, 'fileid' => $file, 'itemid' => 5, 'field' => 'weight', 'value' => '0.7000', 'page' => 1, 'created' => '2026-01-01 10:00:00', 'createdby' => 71]);
check(fails(static fn() => $sources->save($file, $first, $preview['fingerprint'])) === 'ITEMS_EXCEL_CHANGED', 'A preview from before another take-over');
$db->query('DELETE FROM sourcejobvalue WHERE itemid = 5');
check(fails(static fn() => $sources->save($file, $metres, $preview['fingerprint'])) === 'ITEMS_EXCEL_CHANGED', 'Another rule was saved under the preview');
$entries = static fn(): int => (int)$db->fetchOne('SELECT COUNT(*) FROM productimportlog');
check($entries() === 0, 'No take-over logged before');
$saved = $sources->save($file, $first, $preview['fingerprint']);
check($saved['changed'] === 3 && $saved['fields'] === 6, 'The counts of the take-over: ' . json_encode($saved));
// B2: one entry of the product import log of the file's tenant names exactly the items whose fields changed.
$logged = static fn(?int $log, int $of): ?array => ($row = $db->fetchRow('SELECT format, areas, counts, sha256, clientid FROM productimportlog WHERE id = ?', [(int)$log]))
	&& $row['clientid'] === '7' && $row['sha256'] === $db->fetchOne('SELECT sha256 FROM sourcejobfile WHERE id = ?', [$of])
	? [$row['format'], $row['areas'], $row['counts'], $db->fetchCol('SELECT itemid FROM productimportitem WHERE clientid = 7 AND logid = ? ORDER BY itemid', [(int)$log])] : null;
check($logged($saved['log'], $file) === ['source', 'item', '{"sourceFields":6}', ['1', '4', '5']] && $entries() === 1, 'The take-over is logged with its items: ' . json_encode($logged($saved['log'], $file)));
$after = $rows();
$changed = static fn(int $index): array => array_keys(array_diff_assoc($after[$index], $public[$index]));
check($changed(0) === ['title', 'length', 'weight', 'modified', 'modifiedby'] && $after[0]['title'] === 'Kuehler A' && $after[0]['weight'] === '9.5000' && $after[0]['length'] === '120.5000' && $after[0]['shoptitle'] === 'Shop 1'
	&& $after[0]['description'] === 'Alt' && $after[0]['shopenabled'] === '1' && $slugs() === $slug, 'The public item changed only in the confirmed fields: ' . json_encode($changed(0)));
check($changed(1) === [] && $changed(2) === [] && $changed(3) === ['weight', 'modified', 'modifiedby'] && $after[2]['title'] === 'Hand 3' && $after[3]['title'] === 'Hand <4>' && $changed(4) === ['title', 'weight', 'modified', 'modifiedby']
	&& !array_filter([5, 6, 7, 8, 9], static fn($index) => $changed($index)), 'A correction stays, a conflict is held back, other items stay');
check(array_slice($records(), 2) === [['itemid' => '1', 'field' => 'title', 'value' => 'Kuehler A', 'page' => '1', 'createdby' => '71'], ['itemid' => '1', 'field' => 'weight', 'value' => '9.5000', 'page' => '1', 'createdby' => '71'],
	['itemid' => '1', 'field' => 'length', 'value' => '120.5000', 'page' => '1', 'createdby' => '71'], ['itemid' => '2', 'field' => 'title', 'value' => 'Artikel 2', 'page' => '1', 'createdby' => '71'],
	['itemid' => '2', 'field' => 'weight', 'value' => '0.9800', 'page' => '1', 'createdby' => '71'], ['itemid' => '3', 'field' => 'weight', 'value' => '0.5000', 'page' => '1', 'createdby' => '71'],
	['itemid' => '4', 'field' => 'weight', 'value' => '2.0000', 'page' => '1', 'createdby' => '71'], ['itemid' => '5', 'field' => 'title', 'value' => 'Kuehler 5', 'page' => '1', 'createdby' => '71'],
	['itemid' => '5', 'field' => 'weight', 'value' => '0.7000', 'page' => '1', 'createdby' => '71']] && count(array_unique($db->fetchCol('SELECT CONCAT(jobid, ":", fileid) FROM sourcejobvalue'))) === 1, 'Every field taken over is recorded by the confirming account: ' . json_encode($records()));
// E-2: no price of any kind changes.
check($money() === $before && $prices() === [0, 0, 0], 'A take-over of item fields changed a price: ' . json_encode($money()));
check(fails(static fn() => $sources->save($file, $first, $preview['fingerprint'])) === 'ITEMS_EXCEL_CHANGED' && $entries() === 1, 'The same preview saved twice');
$again = $sources->preview($file, $first);
check(array_column($again['changes'], 'itemid') === [3, 4, 5] && $again['summary']['changed'] === 0 && $again['summary']['unchanged'] === 3 && fails(static fn() => $sources->save($file, $first, $again['fingerprint'])) === 'ITEMS_SOURCE_NOTHING',
	'The same document again changes nothing: ' . json_encode($fields($again)));
// R9a: a field changed by hand after the take-over keeps the correction and says so.
$db->update('item', ['title' => 'Hand 1'], ['id = ?' => 1]);
$hand = $sources->preview($file, $first)['changes'][0]['fields']['title'];
check($hand['state'] === 'kept' && $hand['manual'] && $hand['last'] === 'Kuehler A' && $hand['old'] === 'Hand 1', 'A hand correction after the take-over stays: ' . json_encode($hand));

// --- The rights, the tenant and the area -------------------------------------------------------------------------------
check(fails(static fn() => $sources->preview($file, $prices3)) === 'ITEMS_SOURCE_RULE_NOT_FOUND' && fails(static fn() => (new Items_Service_SourcePrices())->preview($file, $first, ['title' => 'x', 'pricedate' => '2028-01-01'])) === 'ITEMS_SOURCE_RULE_NOT_FOUND',
	'A price rule gives no item fields and an item rule no prices');
$other = $formats->save(6, 'Andere', $rule);
$formats->review($other);
check(fails(static fn() => $sources->preview($file, $other)) === 'ITEMS_SOURCE_RULE_MANUFACTURER' && fails(static fn() => $sources->preview(999999, $first)) === 'ITEMS_SOURCE_NOT_FOUND', 'A rule of another manufacturer, an unknown file');
$as(73);
check(fails(static fn() => (new Items_Service_SourceItems())->preview($file, $first)) === 'ITEMS_SOURCE_NOT_FOUND', 'Staff who do not read the document get no fields');
$as(75);
check((new Items_Service_SourceItems())->preview($file, $first)['summary']['items'] === 5, 'Item fields need no rights of purchase prices');
$as(77);
check(fails(static fn() => (new Items_Service_SourceItems())->preview($file, $first)) === 'MESSAGES_ACCESS_DENIED' && fails(static fn() => (new Items_Service_SourceItems())->save($file, $first, $again['fingerprint'])) === 'MESSAGES_ACCESS_DENIED', 'Without the right to edit items');
$as(81);
check(fails(static fn() => (new Items_Service_SourceItems())->preview($file, $first)) === 'ITEMS_SOURCE_RULE_NOT_FOUND', 'Another tenant uses no rule of the tenant');
check($db->fetchOne('SELECT title FROM item WHERE id = 10') === 'Artikel 10', 'The item of another tenant with the same number stays');

// --- Technical attributes from a data sheet (PIM-132 Q3): a rule of area attribute, the attribute import in mode add ----
$as(71);
$db->insert('category', ['id' => 40, 'parentid' => 0, 'shopid' => 0, 'title' => 'Kühler', 'type' => 'technical', 'clientid' => 7] + $required('category'));
$db->insert('itematrtemplate', ['id' => 41, 'clientid' => 7, 'categoryid' => 40, 'title' => 'Vorlage', 'created' => '2026-12-28 10:00:00', 'createdby' => 71] + $required('itematrtemplate'));
foreach ([['weight', 'Abmessungen', 'Gewicht', 'number', 'kg', null, null], ['heating_capacity', 'Leistung', 'Heizleistung', 'number', 'kW', 'rating_point_air_water', null],
	['refrigerant', 'Allgemein', 'Kältemittel', 'enum', null, null, ['r290' => 'R290', 'r32' => 'R32']]] as $index => [$key, $set, $title, $type, $unit, $kind, $allowed]) {
	$db->insert('itematrtemplateline', ['clientid' => 7, 'templateid' => 41, 'attrkey' => $key, 'settitle' => $set, 'title' => $title, 'datatype' => $type, 'unitcode' => $unit, 'conditionkind' => $kind, 'conditionkey' => '',
		'allowed_json' => $allowed === null ? null : json_encode($allowed), 'ordering' => $index + 1, 'created' => '2026-12-28 10:00:00', 'createdby' => 71] + $required('itematrtemplateline'));
}
$db->insert('itematrcondition', ['clientid' => 7, 'conditionkey' => 'a7_w35', 'revision' => 1, 'kind' => 'rating_point_air_water', 'title' => 'A7/W35', 'parameters_json' => '{}', 'created' => '2026-12-28 10:00:00', 'createdby' => 71] + $required('itematrcondition'));
$a7 = (int)$db->lastInsertId();
$db->query('UPDATE item SET techgroupid = 40 WHERE clientid = 7 AND id BETWEEN 1 AND 7');
$sheetVersion = (int)$db->fetchOne('SELECT versionid FROM sourcejobfile WHERE id = ?', [$file]);
// Stored before: 1 by hand, 2 from another document at A7/W35, 3 checked, 4 and 5 from an import.
$stored = static function (int $item, string $key, string $title, string $value, ?string $unit, string $origin, array $values = []) use ($db, $required): int {
	$row = $values + ['clientid' => 7, 'parentid' => $item, 'itemid' => $item, 'sku' => 'A-' . $item, 'atrsetid' => 0, 'title' => $title, 'value' => $value, 'attrkey' => $key, 'datatype' => 'number', 'unitcode' => $unit, 'origin' => $origin, 'ordering' => 1];
	$db->insert('itematr', $row + $required('itematr'));
	return (int)$db->lastInsertId();
};
// 1 is entered in the template gap of the item page, which makes it a hand entry (VM-169).
$hand = (int)(new Items_Service_AttributeSettings())->addFromTemplate(1, (int)$db->fetchOne("SELECT id FROM itematrtemplateline WHERE templateid = 41 AND attrkey = 'weight'"), '95')['id'];
$other = $stored(2, 'heating_capacity', 'Heizleistung', '9.5', 'kW', 'document', ['conditionid' => $a7, 'sourceclientid' => 7, 'sourceversionid' => $sheetVersion, 'sourcepage' => 2]);
$checkedRow = $stored(3, 'weight', 'Gewicht', '55', 'kg', 'import');
$checkedHash = Items_Service_AttributeReview::hash($db->fetchRow('SELECT * FROM itematr WHERE id = ?', [$checkedRow]));
$db->update('itematr', ['reviewed' => '2026-01-01 10:00:00', 'reviewedby' => 71, 'reviewhash' => $checkedHash], ['id = ?' => $checkedRow]);
// 4 names a data set: its value from a document names none.
$db->insert('technicaldataset', ['clientid' => 7, 'dataset_key' => 'q3b-ds', 'revision' => 1, 'dataset_type' => 'compressor', 'schema_version' => 1, 'source_json' => '{}', 'payload_json' => '{}', 'payload_sha256' => str_repeat('a', 64),
	'status' => 'approved', 'created' => '2026-01-01 00:00:00', 'createdby' => 71] + $required('technicaldataset'));
$imported = $stored(4, 'weight', 'Gewicht', '1200', 'kg', 'import', ['description' => 'ca. 1200 kg', 'sourcedatasetid' => (int)$db->lastInsertId()]);
$same = $stored(5, 'weight', 'Gewicht', '0.70', 'kg', 'import');
$attributeRows = static fn(): array => $db->fetchAll('SELECT id, parentid, attrkey, value, unitcode, conditionid, origin, sourceclientid, sourceversionid, sourcepage, sourcedatasetid, description, reviewed, deleted FROM itematr ORDER BY id');
$sheet = PdfTableFixtures::pdf([
	array_merge([[15, 20, 'Prestazioni 2028']], PdfTableFixtures::table([15, 45, 75, 125], 40, [['Codice', 'Peso kg', 'Potenza W A7/W35', 'Refrigerante'], ['MX-10', '96', '9.500', null], ['MX-12', '98', '10500', 'R32'],
		['MX-14', '50', '8000', 'R290'], ['MX-16', '1.250,5', null, 'R744'], ['MX-18', '0,7', null, null], ['MX-99', '5', null, null]])),
	PdfTableFixtures::table([15, 60, 90, 120, 150], 40, [['Modell', 'MX-20', 'MX-22', 'MX-98', 'MX-20 / MX-22'], ['Potenza W A7/W35', '7000', '7500', '8000', '7100'], ['Peso kg', '60', '61', '62', '63']]),
]);
$db->query('INSERT INTO librarycontent (clientid, sha256, size, contenttype, created) VALUES (7, ?, ?, ?, NOW())', [hash('sha256', $sheet), strlen($sheet), 'application/pdf']);
$path = DEEC_Storage::library(7, hash('sha256', $sheet));
if (!is_dir(dirname(BASE_PATH . '/' . $path))) mkdir(dirname(BASE_PATH . '/' . $path), 0770, true);
file_put_contents(BASE_PATH . '/' . $path, $sheet);
$db->insert('librarydocument', ['clientid' => 7, 'title' => 'Prestazioni', 'created' => '2026-01-01 10:00:00', 'createdby' => 71]);
$db->insert('libraryversion', ['clientid' => 7, 'knowledgeid' => (int)$db->lastInsertId(), 'filename' => 'prestazioni.pdf', 'contenttype' => 'application/pdf', 'size' => strlen($sheet), 'sha256' => hash('sha256', $sheet), 'status' => 'ok',
	'created' => '2026-01-01 10:00:00', 'createdby' => 71, 'modified' => '2026-01-01 10:00:00', 'modifiedby' => 71]);
$version = (int)$db->lastInsertId();
$sheetFile = $source->capture($job, $version);
check((new Items_Service_SourceWorker($db))->run(60)['done'] === 1, 'The worker read the data sheet');
$attributeRule = ['version' => 1, 'area' => 'attribute', 'number' => ['decimal' => ',', 'thousands' => '.'], 'columns' => ['manufacturersku' => ['Codice']], 'attributes' => [
	['headers' => ['Peso kg'], 'attrkey' => 'weight', 'unit' => 'kg'], ['headers' => ['Potenza W A7/W35'], 'attrkey' => 'heating_capacity', 'unit' => 'W', 'condition' => 'a7_w35@1'],
	['headers' => ['Refrigerante'], 'attrkey' => 'refrigerant']]];
$sheetRule = $formats->save(3, 'Prestazioni 3', $attributeRule);
$formats->review($sheetRule);
// One rule reads one form of table: the models as columns of the second table need their own rule.
$modelRule = $formats->save(3, 'Modelli 3', ['columns' => ['manufacturersku' => ['Modell']], 'models' => ['row' => 0]] + $attributeRule);
$formats->review($modelRule);
// The rule editor of the take-over page (Items_Service_SourceRuleForm): the heads of the read tables, or with models as
// columns the row labels, and the rules built from the meanings given there.
$sheetTables = (new Items_Service_Source())->result($sheetFile)['tables'];
$headTexts = static fn(?array $models, ?array $tables = null): array => array_map(static fn(array $head): string => $head['text'] . ' [' . implode(',', $head['tables']) . '] ' . implode('|', $head['examples']), Items_Service_SourceRuleForm::heads($tables ?? $sheetTables, $models));
check($headTexts(null) === ['Codice [1] MX-10|MX-12|MX-14', 'Peso kg [1] 96|98|50', 'Potenza W A7/W35 [1] 9.500|10500|8000', 'Refrigerante [1] R32|R290|R744', 'Modell [2] Potenza W A7/W35|Peso kg', 'MX-20 [2] 7000|60', 'MX-22 [2] 7500|61', 'MX-98 [2] 8000|62', 'MX-20 / MX-22 [2] 7100|63'],
	'The column heads with examples: ' . json_encode($headTexts(null)));
// Meanings proposed for a new rule (KO A2): only a head that is exactly one field label, one attribute title or that title
// with the symbol of its unit; a title of two attributes, a head that is a label and a title, and a meaning two heads would
// take are not proposed.
$labels = ['ITEMS_SKU' => 'Art.-Nr.', 'ITEMS_PRICELIST_COLUMN_manufacturersku' => 'Herstellernummer'];
$catalogA2 = ['attributes' => ['weight' => ['title' => 'Gewicht', 'unit' => 'kg', 'kind' => null], 'power' => ['title' => 'Leistung', 'unit' => 'W', 'kind' => null],
	'width_a' => ['title' => 'Breite', 'unit' => null, 'kind' => null], 'width_b' => ['title' => 'Breite', 'unit' => null, 'kind' => null], 'skuattr' => ['title' => 'Art.-Nr.', 'unit' => null, 'kind' => null],
	'cop' => ['title' => 'COP', 'unit' => null, 'kind' => null]]];
$proposedHeads = array_map(static fn(string $text): array => ['text' => $text, 'tables' => [1], 'examples' => []], ['Herstellernummer', 'gewicht  (KG)', 'Leistung', 'Leistung (W)', 'Breite', 'Art.-Nr.', 'COP', 'Gewicht kg', '']);
$proposedA2 = Items_Service_SourceRuleForm::proposed($proposedHeads, 'attribute', $catalogA2, static fn(string $key): string => $labels[$key] ?? $key);
check($proposedA2 === ['herstellernummer' => ['manufacturersku', null, null], 'gewicht (kg)' => ['attr:weight', 'kg', null], 'cop' => ['attr:cop', null, null]], 'The meanings proposed: ' . json_encode($proposedA2));
check(Items_Service_SourceRuleForm::proposed([['text' => 'Menge', 'tables' => [1], 'examples' => []], ['text' => 'Teilenummer', 'tables' => [1], 'examples' => []]], 'relation', null, static fn(string $key): string => ['ITEMS_SOURCE_FIELD_quantity' => 'Menge'][$key] ?? $key)
	=== ['menge' => ['quantity', null, null]], 'A field label of another area proposed');
check($headTexts(['row' => 0, 'bare' => false]) === ['Codice [1] Peso kg|Potenza W A7/W35|Refrigerante', 'MX-10 [1] 96|9.500', 'MX-12 [1] 98|10500|R32', 'MX-14 [1] 50|8000|R290', 'MX-16 [1] 1.250,5|R744', 'MX-18 [1] 0,7', 'MX-99 [1] 5', 'Modell [2] MX-20|MX-22|MX-98', 'Potenza W A7/W35 [2] 7000|7500|8000', 'Peso kg [2] 60|61|62'],
	'With the models in the heads the row labels: ' . json_encode($headTexts(['row' => 0, 'bare' => false])));
// A model row without label (KO L2): with a label the first model number would be taken as it and its column as the row
// labels; bare, every number of the row is a model, the first entry stands for them all and the rows keep their labels.
$bareTable = [['table' => 9, 'pages' => [3], 'continued' => false, 'columns' => [['column' => 0, 'title' => 'Serie 4'], ['column' => 1, 'title' => ''], ['column' => 2, 'title' => '']],
	'rows' => [['row' => 1, 'page' => 3, 'cells' => [['column' => 1, 'text' => '12'], ['column' => 2, 'text' => '15']]], ['row' => 2, 'page' => 3, 'cells' => [['column' => 0, 'text' => 'Peso kg'], ['column' => 1, 'text' => '96'], ['column' => 2, 'text' => '98']]]]]];
check($headTexts(['row' => 1, 'bare' => false], $bareTable) === ['12 [9] 15', 'Peso kg 96 [9] 98'] && $headTexts(['row' => 1, 'bare' => true], $bareTable) === [' [9] 12|15', 'Peso kg [9] 96|98']
	&& Items_Service_SourceRuleForm::shown(Items_Service_SourceRuleForm::heads($bareTable, ['row' => 1, 'bare' => true]), [], 'peso') === [0, 1],
	'A model row without label, read with and without a label, the numbers always listed: ' . json_encode([$headTexts(['row' => 1, 'bare' => false], $bareTable), $headTexts(['row' => 1, 'bare' => true], $bareTable)]));
// The form names each head by its index in heads(); the texts come from the file again.
$sheetHeads = ['Codice', 'Peso kg', 'Potenza W A7/W35', 'Refrigerante', 'Modell'];
$form = ['meaning' => ['manufacturersku', 'attr:weight', 'attr:heating_capacity', 'attr:refrigerant', ''], 'unit' => ['', 'kg', 'W', '', ''],
	'condition' => ['', '', 'a7_w35@1', '', ''], 'decimal' => ',', 'thousands' => '.', 'models' => ''];
check(Items_Service_SourceFormat::check(Items_Service_SourceRuleForm::rule('attribute', $form, $sheetHeads)) === Items_Service_SourceFormat::check($attributeRule), 'The editor builds the attribute rule: ' . json_encode(Items_Service_SourceRuleForm::rule('attribute', $form, $sheetHeads)));
// An index without a head, or a key that is no index, names nothing; a new revision keeps the base's heads of other documents.
check(Items_Service_SourceRuleForm::rule('attribute', ['meaning' => $form['meaning'] + [7 => 'manufacturersku', 'x' => 'attr:weight']] + $form, $sheetHeads) === Items_Service_SourceRuleForm::rule('attribute', $form, $sheetHeads)
	&& Items_Service_SourceFormat::check(Items_Service_SourceRuleForm::rule('attribute', ['meaning' => ['manufacturersku', 'attr:weight'], 'unit' => ['', 'kg']] + $form, ['Codice', 'Peso kg'], $attributeRule)) === Items_Service_SourceFormat::check($attributeRule)
	&& Items_Service_SourceRuleForm::rule('attribute', ['meaning' => ['manufacturersku', '']] + $form, ['Codice', 'Peso kg'], $attributeRule)['attributes'][0]['headers'] === ['Potenza W A7/W35'],
	'Indexes only name heads of the file; a revision keeps the heads of other documents, not those of this one set to ignore');
// Listed are the heads with a meaning and at most SHOWN found by the search.
$many = array_map(static fn(int $index): array => ['text' => sprintf('Parametro %03d', $index), 'tables' => [1], 'examples' => []], range(1, 300));
check(count(Items_Service_SourceRuleForm::shown($many, [], '')) === Items_Service_SourceRuleForm::SHOWN && Items_Service_SourceRuleForm::shown($many, [Items_Service_SourceFormat::same('Parametro 299') => ['x', null, null]], 'parametro 25') === [249, 250, 251, 252, 253, 254, 255, 256, 257, 258, 298],
	'The heads listed: ' . json_encode(Items_Service_SourceRuleForm::shown($many, [Items_Service_SourceFormat::same('Parametro 299') => ['x', null, null]], 'parametro 25')));
// A one-letter head among more than SHOWN that contain the letter is listed (DAT: dimension heads "A", "B", "H1").
$letters = array_merge($many, [['text' => 'A', 'tables' => [2], 'examples' => []], ['text' => 'H1', 'tables' => [2], 'examples' => []]]);
check(in_array(300, Items_Service_SourceRuleForm::shown($letters, [], 'a'), true) && count(Items_Service_SourceRuleForm::shown($letters, [], 'a')) === Items_Service_SourceRuleForm::SHOWN
	&& Items_Service_SourceRuleForm::shown($letters, [], 'H1') === [301] && array_slice(Items_Service_SourceRuleForm::shown($letters, [], 'a'), 0, 3) === [300, 0, 1]
	&& array_slice(Items_Service_SourceRuleForm::shown($letters, [Items_Service_SourceFormat::same('A') => ['x', null, null], Items_Service_SourceFormat::same('Parametro 299') => ['x', null, null]], 'a'), 0, 3) === [300, 0, 1],
	'The head that is the search text comes first, with or without a meaning: ' . json_encode(array_slice(Items_Service_SourceRuleForm::shown($letters, [], 'a'), 0, 5)));
check(Items_Service_SourceRuleForm::start($attributeRule)['meanings'][Items_Service_SourceFormat::same('Potenza W A7/W35')] === ['attr:heating_capacity', 'W', 'a7_w35@1'] && Items_Service_SourceRuleForm::start($attributeRule)['number'] === ['decimal' => ',', 'thousands' => '.'],
	'A stored rule gives the editor its meanings back');
check(Items_Service_SourceFormat::check(Items_Service_SourceRuleForm::rule('attribute', ['meaning' => ['manufacturersku', 'attr:weight'], 'unit' => ['', 'kg'], 'models' => '0'] + $form, ['Modell', 'Peso kg']))['models'] === ['row' => 0]
	&& Items_Service_SourceRuleForm::rule('item', ['meaning' => ['manufacturersku', 'weight', ''], 'units' => ['weight' => 'kg', 'length' => 'mm']], ['Codice', 'Peso kg', 'Descrizione'])['units'] === ['weight' => 'kg'],
	'Models as columns and the units of the item fields used');
// The numbers of a bare model row are item or manufacturer numbers, saved as the field of the models, not as a head; the
// editor gets the choice back.
$bareForm = ['meaning' => ['manufacturersku', 'attr:weight'], 'unit' => ['', 'kg'], 'models' => '1b'] + $form;
$bareRule = Items_Service_SourceFormat::check(Items_Service_SourceRuleForm::rule('attribute', $bareForm, ['', 'Peso kg']));
check($bareRule['models'] === ['row' => 1, 'field' => 'manufacturersku'] && $bareRule['columns'] === [] && Items_Service_SourceRuleForm::start($bareRule)['models'] === ['row' => 1, 'bare' => true]
	&& Items_Service_SourceRuleForm::start($bareRule)['meanings'][''] === ['manufacturersku', null, null] && Items_Service_SourceRuleForm::value(Items_Service_SourceRuleForm::start($bareRule)['models']) === '1b'
	&& Items_Service_SourceRuleForm::models('0') === ['row' => 0, 'bare' => false] && Items_Service_SourceRuleForm::models('1x') === null && Items_Service_SourceRuleForm::stored(['row' => 0]) === ['row' => 0, 'bare' => false],
	'A bare model row in the rule: ' . json_encode($bareRule));
// Without such a field the form still gives the rule for the editor to show again; the check refuses it, and the save step
// says why (KO VM-186, source-takeover-http).
foreach ([['meaning' => ['', 'attr:weight']], ['meaning' => ['attr:weight', 'attr:weight']], ['meaning' => ['title', 'attr:weight']]] as $change) {
	$refused = Items_Service_SourceRuleForm::rule('attribute', $change + $bareForm, ['', 'Peso kg']);
	check($refused['models']['row'] === 1 && !in_array($refused['models']['field'], Items_Service_SourceFormat::BARE, true) && fails(static fn() => Items_Service_SourceFormat::check($refused)) === 'ITEMS_SOURCE_RULE',
		'The model numbers need item or manufacturer numbers or model names: ' . json_encode($change));
}
// Every thousands sign of the editor is saved, the space too (DAT E-7 F1).
foreach (array_keys(Items_Service_SourceFormat::THOUSANDS) as $sign) check(Items_Service_SourceFormat::check(Items_Service_SourceRuleForm::rule('item', ['meaning' => ['manufacturersku', 'weight'], 'units' => ['weight' => 'kg'], 'decimal' => $sign === ',' ? '.' : ',', 'thousands' => $sign], ['Codice', 'Peso kg']))['number']['thousands'] === $sign,
	'The thousands sign ' . json_encode($sign) . ' saved');
check(array_keys(Items_Service_SourceRuleForm::catalog($db, 7)['attributes']) === ['weight', 'heating_capacity', 'refrigerant'] && Items_Service_SourceRuleForm::catalog($db, 7)['conditions'] === ['a7_w35@1' => 'A7/W35'] && Items_Service_SourceRuleForm::catalog($db, 8)['attributes'] === [],
	'The attributes and conditions offered are those of the tenant: ' . json_encode(Items_Service_SourceRuleForm::catalog($db, 7)));
$takeover = new Items_Service_SourceAttributeImport();
$before = [$attributeRows(), $money(), $prices()];
$sheetPreview = $takeover->preview($sheetFile, $sheetRule);
check($sheetPreview['tables'] === [['table' => 1, 'pages' => [1], 'state' => 'used'], ['table' => 2, 'pages' => [2], 'state' => 'columns']] && !isset($sheetPreview['attributes'], $sheetPreview['import'], $sheetPreview['written']), 'Tables by the rows: ' . json_encode($sheetPreview['tables']));
$shown = static fn(?array $value): ?string => $value === null ? null : trim($value['value'] . ' ' . $value['unit']);
$states = static fn(array $preview): array => array_map(static fn(array $entry): array => [$entry['itemid'], array_map(static fn(array $value): array => [$value['attrkey'], $shown($value['old']), $shown($value['new']), $value['state'], $value['conflict']], $entry['values'])], $preview['changes']);
check($states($sheetPreview) === [
	[1, [['weight', '95 kg', '96 kg', 'conflict', 'manual']]],
	[2, [['weight', null, '98 kg', 'new', null], ['heating_capacity', '9.5 kW', '10.5 kW', 'conflict', 'source'], ['refrigerant', null, 'r32', 'new', null]]],
	[3, [['weight', '55 kg', '50 kg', 'conflict', 'checked'], ['heating_capacity', null, '8 kW', 'new', null], ['refrigerant', null, 'r290', 'new', null]]],
	[4, [['weight', '1200 kg', '1250.5 kg', 'change', null]]]], 'The values per item: ' . json_encode($states($sheetPreview)));
check($sheetPreview['changes'][1]['values'][2]['new']['label'] === 'R32' && $sheetPreview['changes'][2]['values'][2]['new']['label'] === 'R290' && $sheetPreview['changes'][1]['values'][0]['new']['label'] === null,
	'A choice is shown by its label in the template, a number has none (VM-135)');
check($sheetPreview['changes'][1]['values'][1]['read'] === ['value' => '10500', 'unit' => 'W', 'text' => ''] && $sheetPreview['changes'][1]['values'][1]['condition'] === 'A7/W35' && $sheetPreview['changes'][1]['values'][0]['read'] === null, 'The value as read beside the one in the unit of the template');
check(array_map(static fn(array $row): array => [$row['page'], $row['identifier'], $row['sku'] ?? null, $row['reason']], $sheetPreview['held']) === [[1, 'MX-10', 'A-1', 'decimal_ambiguous'], [1, 'MX-16', 'A-4', 'choice'], [1, 'MX-99', null, 'missing']] && $sheetPreview['heldcount'] === 3,
	'Held back, named by the number in the document and the item number of the item found (VM-132): ' . json_encode($sheetPreview['held']));
check($sheetPreview['summary'] === ['values' => 9, 'items' => 5, 'new' => 4, 'changed' => 1, 'unchanged' => 1, 'conflicts' => 3, 'held' => 3, 'missing' => 1], 'Summary of the attributes: ' . json_encode($sheetPreview['summary']));
check([$attributeRows(), $money(), $prices()] === $before, 'The preview of attributes wrote something');
$view->sourceAttributes = $sheetPreview;
$html = $view->render('partials/source-attributes.phtml');
check(!preg_match('/ITEMS_[A-Z_]+/', $html) && str_contains($html, 'Neue Werte: 4') && str_contains($html, 'in der Unterlage: 10.500 W') && str_contains($html, '<td>9,5 kW</td>') && str_contains($html, '1.250,5 kg') && str_contains($html, 'Zurückgestellte Werte und Nummern (3)') && str_contains($html, 'Seite 1, Tabelle 1, Zeile 1, Spalte 3')
	&& str_contains($html, 'von Hand eingetragen') && substr_count($html, '<tbody>') === 5 && str_contains($html, 'Formatregel „Prestazioni 3“, Revision 1'), 'The attribute preview page: ' . $html);
if (isset($argv[3])) file_put_contents($argv[3], $html);
// Saving: the same reading under the lock; a value changed in between is another preview.
$db->update('itematr', ['value' => '1201'], ['id = ?' => $imported]);
check(fails(static fn() => $takeover->save($sheetFile, $sheetRule, $sheetPreview['fingerprint'])) === 'ITEMS_EXCEL_CHANGED' && $db->fetchOne('SELECT value FROM itematr WHERE id = ?', [$imported]) === '1201', 'A preview from before a change of a value');
$db->update('itematr', ['value' => '1200'], ['id = ?' => $imported]);
$saved = $takeover->save($sheetFile, $sheetRule, $sheetPreview['fingerprint']);
check($saved['new'] === 4 && $saved['changed'] === 1, 'The counts of the attribute take-over: ' . json_encode($saved));
// B2: logged are the items with a value written, as the preview showed them.
$written = array_map('strval', array_column(array_filter($sheetPreview['changes'], static fn(array $entry): bool => (bool)array_filter($entry['values'], static fn(array $value): bool => in_array($value['state'], ['new', 'change'], true))), 'itemid'));
sort($written);
check($written && $logged($saved['log'], $sheetFile) === ['source', 'attribute', '{"sourceValues":5}', $written], 'The attribute take-over is logged with its items: ' . json_encode([$written, $logged($saved['log'], $sheetFile)]));
// The models as columns: one model without its item is held back, the others are read; a cell naming two models of items
// found is held back as several numbers, not as a missing one (VM-141).
$modelPreview = $takeover->preview($sheetFile, $modelRule);
check($modelPreview['tables'] === [['table' => 1, 'pages' => [1], 'state' => 'columns'], ['table' => 2, 'pages' => [2], 'state' => 'used']] && $states($modelPreview) === [
	[6, [['heating_capacity', null, '7 kW', 'new', null], ['weight', null, '60 kg', 'new', null]]], [7, [['heating_capacity', null, '7.5 kW', 'new', null], ['weight', null, '61 kg', 'new', null]]]]
	&& array_map(static fn(array $row): array => [$row['page'], $row['cell'], $row['identifier'], $row['reason']], $modelPreview['held']) === [[2, 't2.h.c3', 'MX-98', 'missing'], [2, 't2.h.c4', 'MX-20 / MX-22', 'several']], 'Models as columns: ' . json_encode([$states($modelPreview), $modelPreview['held']]));
$view->sourceAttributes = $modelPreview;
check(str_contains($view->render('partials/source-attributes.phtml'), 'Seite 2, Tabelle 2, Kopfzeile, Spalte 4'), 'The place of a model number');
// Models in columns need a row of an attribute of the rule: the table of the item numbers under the same head gives its
// column heads as no models, so the rule finds no table here (VM-142).
$codiceModels = $formats->save(3, 'Prestazioni per modello', ['version' => 1, 'area' => 'attribute', 'columns' => ['manufacturersku' => ['Codice']], 'attributes' => [['headers' => ['Gewicht'], 'attrkey' => 'weight', 'unit' => 'kg']], 'models' => ['row' => 0]]);
$formats->review($codiceModels);
check(fails(static fn() => $takeover->preview($sheetFile, $codiceModels)) === 'ITEMS_SOURCE_NO_TABLE', 'A table without an attribute row gives no models');
// A row label beside its unit in a column of its own ("Potenza W | A7/W35") is the label the rule editor shows: the table
// gives the models of the rule (VM-167); a price table with a split label of no attribute still gives none (VM-142).
$split = PdfTableFixtures::pdf([
	PdfTableFixtures::table([15, 45, 90, 120], 40, [['Modell', null, 'MX-20', 'MX-22'], ['Potenza W', 'A7/W35', '7000', '7500'], ['Peso', 'kg', '60', '61']]),
	PdfTableFixtures::table([15, 45, 90, 120], 40, [['Codice', null, 'MX-20', 'MX-22'], ['Prezzo', 'EUR', '100', '200']]),
]);
$db->query('INSERT INTO librarycontent (clientid, sha256, size, contenttype, created) VALUES (7, ?, ?, ?, NOW())', [hash('sha256', $split), strlen($split), 'application/pdf']);
$path = DEEC_Storage::library(7, hash('sha256', $split));
if (!is_dir(dirname(BASE_PATH . '/' . $path))) mkdir(dirname(BASE_PATH . '/' . $path), 0770, true);
file_put_contents(BASE_PATH . '/' . $path, $split);
$db->insert('librarydocument', ['clientid' => 7, 'title' => 'Prestazioni per unità', 'created' => '2026-01-01 10:00:00', 'createdby' => 71]);
$db->insert('libraryversion', ['clientid' => 7, 'knowledgeid' => (int)$db->lastInsertId(), 'filename' => 'prestazioni-unita.pdf', 'contenttype' => 'application/pdf', 'size' => strlen($split), 'sha256' => hash('sha256', $split), 'status' => 'ok',
	'created' => '2026-01-01 10:00:00', 'createdby' => 71, 'modified' => '2026-01-01 10:00:00', 'modifiedby' => 71]);
$splitFile = $source->capture($job, (int)$db->lastInsertId());
check((new Items_Service_SourceWorker($db))->run(60)['done'] === 1, 'The worker read the data sheet with units in their own column');
$splitPreview = $takeover->preview($splitFile, $modelRule);
check($splitPreview['tables'] === [['table' => 1, 'pages' => [1], 'state' => 'used'], ['table' => 2, 'pages' => [2], 'state' => 'columns']] && $states($splitPreview) === [
	[6, [['heating_capacity', null, '7 kW', 'new', null], ['weight', null, '60 kg', 'new', null]]], [7, [['heating_capacity', null, '7.5 kW', 'new', null], ['weight', null, '61 kg', 'new', null]]]],
	'Models as columns with the unit in a column of its own: ' . json_encode([$splitPreview['tables'], $states($splitPreview)]));
check(fails(static fn() => $takeover->preview($splitFile, $codiceModels)) === 'ITEMS_SOURCE_NO_TABLE', 'A split label of no attribute gives no models');
check($takeover->save($sheetFile, $modelRule, $modelPreview['fingerprint'])['new'] === 4, 'The models taken over');
$after = $attributeRows();
$byId = array_column($after, null, 'id');
check(array_map(static fn(int $id): array => [$byId[$id]['value'], $byId[$id]['origin'], $byId[$id]['deleted']], [$hand, $other, $checkedRow, $same]) === [['95', 'manual', '0'], ['9.5', 'document', '0'], ['55', 'import', '0'], ['0.70', 'import', '0']]
	&& Items_Service_AttributeReview::state($db->fetchRow('SELECT * FROM itematr WHERE id = ?', [$checkedRow])) === 'checked' && (int)$byId[$other]['sourceversionid'] === $sheetVersion, 'Conflicts and unchanged values stay as stored');
check($byId[$imported]['deleted'] === '1' && $byId[$imported]['description'] === 'ca. 1200 kg' && $byId[$imported]['sourcedatasetid'] !== null, 'The replaced value stays as history');
$written = array_values(array_filter($after, static fn(array $row): bool => (int)$row['id'] > $same));
check(array_map(static fn(array $row): array => [(int)$row['parentid'], $row['attrkey'], $row['value'], $row['unitcode'], $row['conditionid'] === null ? null : (int)$row['conditionid'], (int)$row['sourcepage']], $written) === [
	[2, 'weight', '98', 'kg', null, 1], [2, 'refrigerant', 'r32', null, null, 1], [3, 'heating_capacity', '8', 'kW', $a7, 1], [3, 'refrigerant', 'r290', null, null, 1], [4, 'weight', '1250.5', 'kg', null, 1],
	[6, 'heating_capacity', '7', 'kW', $a7, 2], [6, 'weight', '60', 'kg', null, 2], [7, 'heating_capacity', '7.5', 'kW', $a7, 2], [7, 'weight', '61', 'kg', null, 2]]
	&& !array_filter($written, static fn(array $row): bool => [$row['origin'], (int)$row['sourceclientid'], (int)$row['sourceversionid'], $row['sourcedatasetid'], $row['reviewed'], $row['deleted'], (string)$row['description']] !== ['document', 7, $version, null, null, '0', '']),
	'The values written, of origin document with version and page: ' . json_encode($written));
check($money() === $before[1] && $prices() === [0, 0, 0], 'A take-over of attributes changed a price');
// A value of this document read again from the same version and page is no contradiction of its source (PRO).
$sixWeight = (int)$db->fetchOne("SELECT id FROM itematr WHERE parentid = 6 AND attrkey = 'weight' AND deleted = 0");
$db->update('itematr', ['value' => '59'], ['id = ?' => $sixWeight]);
check(array_column($takeover->preview($sheetFile, $modelRule)['changes'][0]['values'], 'state', 'attrkey') === ['heating_capacity' => 'same', 'weight' => 'change'], 'The same source again is no conflict');
$db->update('itematr', ['value' => '60'], ['id = ?' => $sixWeight]);
$count = $entries();
check(fails(static fn() => $takeover->save($sheetFile, $sheetRule, $sheetPreview['fingerprint'])) === 'ITEMS_EXCEL_CHANGED' && $entries() === $count, 'The same attribute preview saved twice, logging nothing');
$again = $takeover->preview($sheetFile, $sheetRule);
check($again['summary']['new'] === 0 && $again['summary']['changed'] === 0 && $again['summary']['unchanged'] === 6 && $again['summary']['conflicts'] === 3 && fails(static fn() => $takeover->save($sheetFile, $sheetRule, $again['fingerprint'])) === 'ITEMS_SOURCE_NOTHING'
	&& $attributeRows() === $after, 'The same data sheet again changes nothing: ' . json_encode($again['summary']));
// The rights, the tenant and the area.
check(fails(static fn() => $takeover->preview($sheetFile, $first)) === 'ITEMS_SOURCE_RULE_NOT_FOUND' && fails(static fn() => $sources->preview($sheetFile, $sheetRule)) === 'ITEMS_SOURCE_RULE_NOT_FOUND', 'An attribute rule gives no item fields and an item rule no attributes');
$as(73);
check(fails(static fn() => (new Items_Service_SourceAttributeImport())->preview($sheetFile, $sheetRule)) === 'ITEMS_SOURCE_NOT_FOUND', 'Staff who do not read the data sheet get no attributes');
$as(77);
check(fails(static fn() => (new Items_Service_SourceAttributeImport())->preview($sheetFile, $sheetRule)) === 'MESSAGES_ACCESS_DENIED' && fails(static fn() => (new Items_Service_SourceAttributeImport())->save($sheetFile, $sheetRule, $again['fingerprint'])) === 'MESSAGES_ACCESS_DENIED', 'Attributes without the right to edit items');
$as(81);
check(fails(static fn() => (new Items_Service_SourceAttributeImport())->preview($sheetFile, $sheetRule)) === 'ITEMS_SOURCE_RULE_NOT_FOUND' && $attributeRows() === $after, 'Another tenant uses no attribute rule of the tenant');
$as(71);
// A data sheet whose model row has no label (KO L2, catalogue tables with only the sizes over the values): a bare rule
// reads every number of the row as a model and the rows by their labels; on a table whose row has a label that label would be
// a model, no row an attribute beside them, so such a table gives none. A row label beside its unit in a column of its own
// names its attribute here too (VM-167).
$bare = PdfTableFixtures::pdf([PdfTableFixtures::table([15, 45, 90, 120], 40, [[null, null, 'MX-20', 'MX-22'], ['Potenza W', 'A7/W35', '7000', '7500'], ['Refrigerante', null, 'R32', 'R290']])]);
$db->query('INSERT INTO librarycontent (clientid, sha256, size, contenttype, created) VALUES (7, ?, ?, ?, NOW())', [hash('sha256', $bare), strlen($bare), 'application/pdf']);
$path = DEEC_Storage::library(7, hash('sha256', $bare));
if (!is_dir(dirname(BASE_PATH . '/' . $path))) mkdir(dirname(BASE_PATH . '/' . $path), 0770, true);
file_put_contents(BASE_PATH . '/' . $path, $bare);
$db->insert('librarydocument', ['clientid' => 7, 'title' => 'Serie 2', 'created' => '2026-01-01 10:00:00', 'createdby' => 71]);
$db->insert('libraryversion', ['clientid' => 7, 'knowledgeid' => (int)$db->lastInsertId(), 'filename' => 'serie.pdf', 'contenttype' => 'application/pdf', 'size' => strlen($bare), 'sha256' => hash('sha256', $bare), 'status' => 'ok',
	'created' => '2026-01-01 10:00:00', 'createdby' => 71, 'modified' => '2026-01-01 10:00:00', 'modifiedby' => 71]);
$bareFile = $source->capture($job, (int)$db->lastInsertId());
check((new Items_Service_SourceWorker($db))->run(60)['done'] === 1, 'The worker read the sheet without model label');
$bareFormat = $formats->save(3, 'Serie ohne Beschriftung', ['columns' => [], 'models' => ['row' => 0, 'field' => 'manufacturersku']] + $attributeRule);
$formats->review($bareFormat);
$barePreview = $takeover->preview($bareFile, $bareFormat);
check($barePreview['tables'] === [['table' => 1, 'pages' => [1], 'state' => 'used']] && $states($barePreview) === [[6, [['heating_capacity', '7 kW', '7 kW', 'same', null], ['refrigerant', null, 'r32', 'new', null]]], [7, [['heating_capacity', '7.5 kW', '7.5 kW', 'same', null], ['refrigerant', null, 'r290', 'new', null]]]] && !$barePreview['held'],
	'The models of a row without label: ' . json_encode([$barePreview['tables'], $states($barePreview), $barePreview['held']]));
check(fails(static fn() => $takeover->preview($sheetFile, $bareFormat)) === 'ITEMS_SOURCE_NO_TABLE' && fails(static fn() => $takeover->preview($bareFile, $modelRule)) === 'ITEMS_SOURCE_NO_TABLE' && $attributeRows() === $after,
	'A bare rule reads no labelled table, a labelled rule no bare one; a preview writes nothing');

// Sizes as model names (KO VM-160): only where the numbers name no item, an alias of type model names an item of the rule's
// manufacturer, of the rule's series if it names one; a size of several items, as standard and BT of one series, stays held.
foreach ([42 => 'Serie A', 43 => 'Serie B'] as $id => $title) $db->insert('category', ['id' => $id, 'parentid' => 0, 'shopid' => 0, 'title' => $title, 'type' => 'series', 'clientid' => 7] + $required('category'));
$db->insert('category', ['id' => 44, 'parentid' => 0, 'shopid' => 0, 'title' => 'Fremde Serie', 'type' => 'series', 'clientid' => 8] + $required('category'));
foreach ([4 => 42, 5 => 42, 7 => 42, 9 => 42, 6 => 43] as $id => $series) $db->update('item', ['seriesid' => $series], ['id = ?' => $id]);
foreach ([[4, '12'], [6, '12'], [5, '15'], [7, '15'], [9, '18'], [4, 'MX-20']] as [$id, $name]) $db->insert('itemalias', ['clientid' => 7, 'itemid' => $id, 'type' => 'model', 'value' => $name, 'created' => '2026-01-01 10:00:00']);
$sizes = PdfTableFixtures::pdf([PdfTableFixtures::table([15, 60, 90, 120, 150], 40, [[null, '12', '15', '18', 'MX-20'], ['Refrigerante', 'R32', 'R290', 'R744', 'R32']])]);
$db->query('INSERT INTO librarycontent (clientid, sha256, size, contenttype, created) VALUES (7, ?, ?, ?, NOW())', [hash('sha256', $sizes), strlen($sizes), 'application/pdf']);
$path = DEEC_Storage::library(7, hash('sha256', $sizes));
if (!is_dir(dirname(BASE_PATH . '/' . $path))) mkdir(dirname(BASE_PATH . '/' . $path), 0770, true);
file_put_contents(BASE_PATH . '/' . $path, $sizes);
$db->insert('librarydocument', ['clientid' => 7, 'title' => 'Baugrößen', 'created' => '2026-01-01 10:00:00', 'createdby' => 71]);
$db->insert('libraryversion', ['clientid' => 7, 'knowledgeid' => (int)$db->lastInsertId(), 'filename' => 'baugroessen.pdf', 'contenttype' => 'application/pdf', 'size' => strlen($sizes), 'sha256' => hash('sha256', $sizes), 'status' => 'ok',
	'created' => '2026-01-01 10:00:00', 'createdby' => 71, 'modified' => '2026-01-01 10:00:00', 'modifiedby' => 71]);
$sizesFile = $source->capture($job, (int)$db->lastInsertId());
check((new Items_Service_SourceWorker($db))->run(60)['done'] === 1, 'The worker read the sheet of sizes');
// A first line of plain numbers is no header for the reader: the sizes stand in row 1.
$sizeRule = static fn(?int $series): array => ['columns' => [], 'models' => ['row' => 1, 'field' => 'manufacturersku']] + ($series === null ? [] : ['series' => $series]) + $attributeRule;
$inSeries = $formats->save(3, 'Baugrößen Serie A', $sizeRule(42));
$formats->review($inSeries);
$anySeries = $formats->save(3, 'Baugrößen', $sizeRule(null));
$formats->review($anySeries);
$held = static fn(array $preview): array => array_map(static fn(array $row): array => [$row['identifier'], $row['reason']], $preview['held']);
$seriesPreview = $takeover->preview($sizesFile, $inSeries);
check($states($seriesPreview) === [[4, [['refrigerant', null, 'r32', 'new', null]]], [6, [['refrigerant', null, 'r32', 'new', null]]]] && $held($seriesPreview) === [['15', 'ambiguous'], ['18', 'missing']],
	'Sizes in one series: 12 names item 4, 15 two items (standard and BT) of the series, 18 only an item of another manufacturer; MX-20 its own item, not the alias: ' . json_encode([$states($seriesPreview), $held($seriesPreview)]));
$anyPreview = $takeover->preview($sizesFile, $anySeries);
check($states($anyPreview) === [[6, [['refrigerant', null, 'r32', 'new', null]]]] && $held($anyPreview) === [['12', 'ambiguous'], ['15', 'ambiguous'], ['18', 'missing']],
	'Without a series the same size of two series names neither: ' . json_encode([$states($anyPreview), $held($anyPreview)]));
check((new Items_Service_ItemIdentity($db, 7))->resolve([['sku' => '', 'manufacturersku' => '12', 'gtin' => '']], 3)['results'] === [['state' => 'new']]
	&& (new Items_Service_ItemIdentity($db, 7))->resolve([['sku' => '', 'manufacturersku' => '12', 'gtin' => '']], 3, '', ['series' => 43])['results'] === [['state' => 'unique', 'itemid' => 6]]
	&& (new Items_Service_ItemIdentity($db, 7))->resolve([['sku' => '', 'manufacturersku' => '12', 'gtin' => '']], 4, '', ['series' => null])['results'] === [['state' => 'new']]
	&& (new Items_Service_ItemIdentity($db, 8))->resolve([['sku' => '', 'manufacturersku' => '12', 'gtin' => '']], 3, '', ['series' => 42])['results'] === [['state' => 'new']],
	'Model names only where asked (price lists and new items keep their numbers), of the manufacturer and the tenant');
check(fails(static fn() => $formats->save(3, 'Fremde Serie', $sizeRule(44))) === 'ITEMS_SOURCE_RULE_SERIES_MISSING' && fails(static fn() => $formats->save(3, 'Keine Serie', $sizeRule(40))) === 'ITEMS_SOURCE_RULE_SERIES_MISSING'
	&& fails(static fn() => Items_Service_SourceFormat::check(['series' => '42'] + $attributeRule)) === 'ITEMS_SOURCE_RULE' && fails(static fn() => Items_Service_SourceFormat::check(['series' => 0] + $attributeRule)) === 'ITEMS_SOURCE_RULE'
	&& !array_key_exists('series', Items_Service_SourceFormat::check($attributeRule)) && Items_Service_SourceRuleForm::rule('attribute', ['series' => '42'] + $form, $sheetHeads)['series'] === 42
	&& !isset(Items_Service_SourceRuleForm::rule('attribute', ['series' => 'x'] + $form, $sheetHeads)['series']) && Items_Service_SourceRuleForm::start(Items_Service_SourceFormat::check($sizeRule(42)))['series'] === 42
	&& Items_Service_SourceRuleForm::catalog($db, 7)['series'] === [42 => 'Serie A', 43 => 'Serie B'] && Items_Service_SourceRuleForm::catalog($db, 8)['series'] === [44 => 'Fremde Serie'] && $attributeRows() === $after,
	'The series of a rule is one of the tenant, a rule without one keeps its form; a preview writes nothing');

// One point of an item in two tables, as the language blocks of a data sheet on two pages: the same value once, with its other
// place beside it in the preview, another value in neither (KO VM-162). The second block has its own columns, so the reader
// does not continue the first table with it.
// A point one table names twice with two values is held back in the other table too (PRO, KO): MX-18 in table 1 twice.
$blocks = PdfTableFixtures::pdf([PdfTableFixtures::table([15, 60], 40, [['Codice', 'Refrigerante'], ['MX-20', 'R32'], ['MX-22', 'R290'], ['MX-18', 'R32'], ['MX-18', 'R290']]), PdfTableFixtures::table([15, 60, 105], 40, [['Codice', 'Descrizione', 'Refrigerante'], ['MX-20', 'Unit A', 'R32'], ['MX-22', 'Unit B', 'R32'], ['MX-18', 'Unit C', 'R32']])]);
$db->query('INSERT INTO librarycontent (clientid, sha256, size, contenttype, created) VALUES (7, ?, ?, ?, NOW())', [hash('sha256', $blocks), strlen($blocks), 'application/pdf']);
$path = DEEC_Storage::library(7, hash('sha256', $blocks));
if (!is_dir(dirname(BASE_PATH . '/' . $path))) mkdir(dirname(BASE_PATH . '/' . $path), 0770, true);
file_put_contents(BASE_PATH . '/' . $path, $blocks);
$db->insert('librarydocument', ['clientid' => 7, 'title' => 'Scheda IT/EN', 'created' => '2026-01-01 10:00:00', 'createdby' => 71]);
$db->insert('libraryversion', ['clientid' => 7, 'knowledgeid' => (int)$db->lastInsertId(), 'filename' => 'scheda.pdf', 'contenttype' => 'application/pdf', 'size' => strlen($blocks), 'sha256' => hash('sha256', $blocks), 'status' => 'ok',
	'created' => '2026-01-01 10:00:00', 'createdby' => 71, 'modified' => '2026-01-01 10:00:00', 'modifiedby' => 71]);
$blocksFile = $source->capture($job, (int)$db->lastInsertId());
check((new Items_Service_SourceWorker($db))->run(60)['done'] === 1, 'The worker read the sheet in two languages');
$blocksPreview = $takeover->preview($blocksFile, $sheetRule);
check($states($blocksPreview) === [[6, [['refrigerant', null, 'r32', 'new', null]]]] && $blocksPreview['changes'][0]['values'][0]['also'] === [['page' => 2, 'cell' => 't2.r1.c2']]
	&& array_map(static fn(array $row): array => [$row['page'], $row['cell'], $row['identifier'], $row['reason']], $blocksPreview['held']) === [[1, 't1.r2.c1', 'MX-22', 'point_twice'], [1, 't1.r3.c1', 'MX-18', 'point_twice'], [1, 't1.r4.c1', 'MX-18', 'point_twice'], [2, 't2.r2.c2', 'MX-22', 'point_twice'], [2, 't2.r3.c2', 'MX-18', 'point_twice']] && $attributeRows() === $after,
	'Two tables, the same value once and two values in neither: ' . json_encode([$states($blocksPreview), $blocksPreview['changes'][0]['values'][0]['also'] ?? null, $blocksPreview['held']]));
$view->sourceAttributes = $blocksPreview;
check(str_contains($view->render('partials/source-attributes.phtml'), 'Gleicher Wert auch: Seite 2'), 'The other place of the same value in the preview');

// New items from the rows without an item (ART): proposed only with the manufacturer number chosen as item number, created in
// the chosen category, tax rate and technical group, then found by the next previews of the documents: its item fields and,
// through the group, its data sheet values (VM-146).
$db->insert('category', ['id' => 41, 'parentid' => 0, 'shopid' => 0, 'title' => 'Wärmepumpen', 'type' => 'item', 'activated' => 1, 'clientid' => 7] + $required('category'));
$db->insert('taxrate', ['id' => 5, 'name' => 'Normal', 'rate' => 19, 'clientid' => 7, 'deleted' => 0] + $required('taxrate'));
// Only an active technical group can be chosen for new items.
$db->update('category', ['activated' => 1], ['id = ?' => 40]);
$newItems = new Items_Service_SourceNewItems();
$plain = $newItems->preview($file, $first, false);
$chosen = $newItems->preview($file, $first, true);
check($plain['choice'] && !$plain['proposals'] && array_column($plain['held'], 'reason') === ['nosku', 'nosku'] && array_column($chosen['proposals'], 'sku') === ['MX-99', 'OT-1'] && $chosen['proposals'][0]['fields'] === ['manufacturersku' => 'MX-99', 'title' => 'Fremd', 'weight' => '0.0100'],
	'New items proposed from the document: ' . json_encode([$plain['held'], $chosen['proposals']]));
$count = count($rows());
$made = $newItems->create($file, $first, ['catid' => 41, 'taxid' => 5, 'techgroupid' => 40, 'usemanufacturersku' => 1, 'take' => [5]], $chosen['fingerprint']);
check(array_diff_key($made, ['log' => true]) === ['created' => 1, 'skipped' => 1, 'held' => 0], 'One new item created');
// B2: the new item is the one item of its entry in the product import log.
check($logged($made['log'], $file) === ['source', 'item', '{"newItems":1}', [(string)$db->fetchOne('SELECT MAX(id) FROM item')]], 'The new item is logged: ' . json_encode($logged($made['log'], $file)));
$created = $db->fetchRow("SELECT * FROM item WHERE clientid = 7 AND sku = 'MX-99'");
check(count($rows()) === $count + 1 && $created && [(int)$created['manufacturerid'], $created['manufacturersku'], $created['title'], (float)$created['weight'], (int)$created['catid'], (int)$created['taxid'], (int)$created['techgroupid'], $created['lifecycle'], (int)$created['shopenabled']] === [3, 'MX-99', 'Fremd', 0.01, 41, 5, 40, 'in_development', 0]
	&& array_slice($records(), -3) === [['itemid' => $created['id'], 'field' => 'manufacturersku', 'value' => 'MX-99', 'page' => '1', 'createdby' => '71'], ['itemid' => $created['id'], 'field' => 'title', 'value' => 'Fremd', 'page' => '1', 'createdby' => '71'], ['itemid' => $created['id'], 'field' => 'weight', 'value' => '0.0100', 'page' => '1', 'createdby' => '71']]
	&& $money() !== [] && $prices() === [0, 0, 0], 'The new item with its values and records: ' . json_encode($created));
check(array_column($sources->newRows($file, $first)['new'], 'manufacturersku') === ['OT-1'] && !in_array(5, array_column($sources->preview($file, $first)['held'], 'line'), true), 'The next preview finds the new item');
$sheetNew = $takeover->preview($sheetFile, $sheetRule);
$entry = current(array_filter($sheetNew['changes'], static fn(array $entry): bool => (int)$entry['itemid'] === (int)$created['id']));
check(!in_array('MX-99', array_column($sheetNew['held'], 'identifier'), true) && $entry && array_column($entry['values'], 'state', 'attrkey') === ['weight' => 'new'] && [$entry['values'][0]['new']['value'], $entry['values'][0]['new']['unit']] === ['5', 'kg'],
	'The data sheet values of the new item can be taken over at once: ' . json_encode([$sheetNew['held'], $entry]));

// Several layouts of one manufacturer (KO P-B): a rule holds up to five model rows and reads each table by the one that fits;
// fitting rows that name other models hold the table back and name the rows. A single row keeps its stored form.
$bare = static fn(int $row): array => ['row' => $row, 'field' => 'manufacturersku'];
$twoRule = ['columns' => [], 'models' => [$bare(1), $bare(0)]] + $attributeRule;
$checkedTwo = Items_Service_SourceFormat::check($twoRule);
check($checkedTwo['models'] === [$bare(1), $bare(0)] && Items_Service_SourceFormat::check(['models' => $bare(0)] + $twoRule)['models'] === $bare(0)
	&& Items_Service_SourceFormat::layouts(null) === [] && Items_Service_SourceFormat::layouts($bare(2)) === [$bare(2)] && Items_Service_SourceFormat::layouts([$bare(1), $bare(0)]) === [$bare(1), $bare(0)]
	&& fails(static fn() => Items_Service_SourceFormat::check(['models' => [$bare(0)]] + $twoRule)) === 'ITEMS_SOURCE_RULE' && fails(static fn() => Items_Service_SourceFormat::check(['models' => [$bare(0), $bare(0)]] + $twoRule)) === 'ITEMS_SOURCE_RULE'
	&& fails(static fn() => Items_Service_SourceFormat::check(['models' => array_map($bare, range(0, 5))] + $twoRule)) === 'ITEMS_SOURCE_RULE' && fails(static fn() => Items_Service_SourceFormat::check(['models' => []] + $twoRule)) === 'ITEMS_SOURCE_RULE'
	&& fails(static fn() => Items_Service_SourceFormat::check(['models' => [$bare(0), ['row' => 1]]] + $twoRule)) === 'ITEMS_SOURCE_RULE' && Items_Service_SourceFormat::check(['models' => [$bare(31), ['row' => 3, 'field' => 'sku'], ['row' => 2]], 'columns' => ['manufacturersku' => ['Modell']]] + $twoRule)['models'][1] === ['row' => 3, 'field' => 'sku']
	&& fails(static fn() => Items_Service_SourceFormat::check(['models' => [$bare(0), 'x']] + $twoRule)) === 'ITEMS_SOURCE_RULE',
	'Layouts of a rule: 2 to 5, each once, a labelled one needs its number column, one stays an object: ' . json_encode($checkedTwo['models']));
$twoFormat = $formats->save(3, 'Zwei Formen', $twoRule);
$formats->review($twoFormat);
$twoBare = $takeover->preview($bareFile, $twoFormat);
$twoSizes = $takeover->preview($sizesFile, $twoFormat);
$oneSizes = $takeover->preview($sizesFile, $anySeries);
check($states($twoBare) === $states($barePreview) && $twoBare['held'] === $barePreview['held'] && $states($twoSizes) === $states($oneSizes) && $held($twoSizes) === $held($oneSizes) && $attributeRows() === $after,
	'Each document read by its fitting row, as by a rule of that row alone: ' . json_encode([$twoBare['tables'], $states($twoBare), $twoSizes['tables'], $held($twoSizes)]));
check(Items_Service_SourceAttributeImport::fitting((new Items_Service_Source())->result($bareFile)['tables'], $checkedTwo) === $bare(0) && Items_Service_SourceAttributeImport::fitting((new Items_Service_Source())->result($sizesFile)['tables'], $checkedTwo) === $bare(1)
	&& Items_Service_SourceAttributeImport::fitting((new Items_Service_Source())->result($sheetFile)['tables'], $checkedTwo) === null, 'The editor starts with the row that fits the document');
// Two fitting rows that name other models: the table is held back with both rows, nothing is read from it.
$both = PdfTableFixtures::pdf([PdfTableFixtures::table([15, 60, 90], 40, [[null, 'MX-20', 'MX-22'], [null, 'MX-18', 'MX-20'], ['Refrigerante', 'R32', 'R290']])]);
$db->query('INSERT INTO librarycontent (clientid, sha256, size, contenttype, created) VALUES (7, ?, ?, ?, NOW())', [hash('sha256', $both), strlen($both), 'application/pdf']);
$path = DEEC_Storage::library(7, hash('sha256', $both));
if (!is_dir(dirname(BASE_PATH . '/' . $path))) mkdir(dirname(BASE_PATH . '/' . $path), 0770, true);
file_put_contents(BASE_PATH . '/' . $path, $both);
$db->insert('librarydocument', ['clientid' => 7, 'title' => 'Zwei Modellzeilen', 'created' => '2026-01-01 10:00:00', 'createdby' => 71]);
$db->insert('libraryversion', ['clientid' => 7, 'knowledgeid' => (int)$db->lastInsertId(), 'filename' => 'zwei-zeilen.pdf', 'contenttype' => 'application/pdf', 'size' => strlen($both), 'sha256' => hash('sha256', $both), 'status' => 'ok',
	'created' => '2026-01-01 10:00:00', 'createdby' => 71, 'modified' => '2026-01-01 10:00:00', 'modifiedby' => 71]);
$bothFile = $source->capture($job, (int)$db->lastInsertId());
check((new Items_Service_SourceWorker($db))->run(60)['done'] === 1, 'The worker read the sheet with two model rows');
$twoBoth = $takeover->preview($bothFile, $twoFormat);
check($twoBoth['changes'] === [] && array_map(static fn(array $row): array => [$row['reason'], $row['rows'] ?? null], $twoBoth['held']) === [['layouts', [1, 0]]] && $twoBoth['tables'][0]['state'] === 'layouts' && $attributeRows() === $after,
	'Two fitting rows with other models hold the table back: ' . json_encode([$twoBoth['tables'], $twoBoth['held']]));
// Saving from a document puts its row first and keeps the base's other rows unless dropped, up to five.
$base = ['models' => [$bare(1), $bare(0), ['row' => 3]], 'columns' => ['manufacturersku' => ['Modell']]] + $attributeRule;
$layoutForm = ['meaning' => ['manufacturersku', 'attr:weight'], 'unit' => ['', 'kg'], 'condition' => ['', ''], 'decimal' => ',', 'thousands' => '.'] + $form;
check(Items_Service_SourceRuleForm::rule('attribute', ['models' => '2'] + $layoutForm, $sheetHeads, $base)['models'] === [['row' => 2], $bare(1), $bare(0), ['row' => 3]]
	&& Items_Service_SourceRuleForm::rule('attribute', ['models' => '3', 'drop' => ['0b']] + $layoutForm, $sheetHeads, $base)['models'] === [['row' => 3], $bare(1)]
	&& Items_Service_SourceRuleForm::rule('attribute', ['models' => '3', 'drop' => ['0b', '1b']] + $layoutForm, $sheetHeads, $base)['models'] === ['row' => 3]
	&& Items_Service_SourceRuleForm::rule('attribute', ['models' => ''] + $layoutForm, $sheetHeads, $base)['models'] === null
	&& count(Items_Service_SourceRuleForm::rule('attribute', ['models' => '5'] + $layoutForm, $sheetHeads, ['models' => [$bare(0), $bare(1), $bare(2), $bare(3), $bare(4)]] + $base)['models']) === 5
	&& Items_Service_SourceRuleForm::rule('attribute', ['models' => '2'] + $layoutForm, $sheetHeads)['models'] === ['row' => 2],
	'A save from a document: its row first, the other rows kept unless dropped');
check(Items_Service_SourceRuleForm::start($checkedTwo)['models'] === ['row' => 1, 'bare' => true] && Items_Service_SourceRuleForm::start($checkedTwo, $bare(0))['models'] === ['row' => 0, 'bare' => true]
	&& Items_Service_SourceRuleForm::start($checkedTwo, $bare(0))['meanings'][''] === ['manufacturersku', null, null], 'The editor starts from the chosen row of the rule');

// Model names as the numbers of a bare model row (P-C): such a row names items only through their model names, never as item
// or manufacturer numbers (MX-20 is item 6's manufacturer number and item 4's model name), and its numbers without an item
// are offered for new items once each (newModels() for ART), with the preview's fingerprint as context.
$named = static fn(?int $series): array => ['columns' => [], 'models' => ['row' => 1, 'field' => 'model']] + ($series === null ? [] : ['series' => $series]) + $attributeRule;
check(Items_Service_SourceFormat::check($named(42))['models'] === ['row' => 1, 'field' => 'model'] && fails(static fn() => Items_Service_SourceFormat::check(['models' => ['row' => 1, 'field' => 'title']] + $named(42))) === 'ITEMS_SOURCE_RULE'
	&& Items_Service_SourceRuleForm::rule('attribute', ['meaning' => ['model', 'attr:weight']] + $bareForm, ['', 'Peso kg'])['models'] === ['row' => 1, 'field' => 'model']
	&& Items_Service_SourceRuleForm::start(Items_Service_SourceFormat::check($named(42)))['meanings'][''] === ['model', null, null], 'A bare model row of model names');
$namedFormat = $formats->save(3, 'Modellnamen Serie A', $named(42));
$formats->review($namedFormat);
$namedPreview = $takeover->preview($sizesFile, $namedFormat);
$newModels = $takeover->newModels($sizesFile, $namedFormat);
$shape = static fn(array $models): array => array_map(static fn(array $row): array => [$row['page'], $row['identifier'], $row['field'], $row['table'], (bool)preg_match('/^t1\.r1\.c\d$/D', $row['cell'])], $models['new']);
check($states($namedPreview) === [[4, [['refrigerant', null, 'r32', 'new', null]]]] && $held($namedPreview) === [['15', 'ambiguous'], ['18', 'missing']] && !isset($namedPreview['new'])
	&& $shape($newModels) === [[1, '18', 'model', 1, true]] && [$newModels['manufacturerid'], $newModels['series'], $newModels['document'], $newModels['context']] === [3, 42, ['jobid' => $job, 'fileid' => $sizesFile], $namedPreview['fingerprint']]
	&& $takeover->newModels($sizesFile, $namedFormat, true) === $newModels && $attributeRows() === $after,
	'Model names find items by their alias only; the size without item is offered once: ' . json_encode([$states($namedPreview), $held($namedPreview), $newModels]));
check($shape($takeover->newModels($bareFile, $bareFormat)) === [] && $shape($takeover->newModels($sizesFile, $anySeries)) === [[1, '18', 'manufacturersku', 1, true]], 'Only numbers held back as missing are offered, with their field');
// The same new size in two tables of a document (the second with a column more, so not its continuation) is offered once,
// at its first place.
$twice = PdfTableFixtures::pdf([PdfTableFixtures::table([15, 60, 90], 40, [[null, '18', '21'], ['Refrigerante', 'R32', 'R32']]), PdfTableFixtures::table([15, 60, 90, 120], 40, [[null, '21', '18', '24'], ['Refrigerante', 'R32', 'R32', 'R32']])]);
$db->query('INSERT INTO librarycontent (clientid, sha256, size, contenttype, created) VALUES (7, ?, ?, ?, NOW())', [hash('sha256', $twice), strlen($twice), 'application/pdf']);
$path = DEEC_Storage::library(7, hash('sha256', $twice));
if (!is_dir(dirname(BASE_PATH . '/' . $path))) mkdir(dirname(BASE_PATH . '/' . $path), 0770, true);
file_put_contents(BASE_PATH . '/' . $path, $twice);
$db->insert('librarydocument', ['clientid' => 7, 'title' => 'Baugrößen zweimal', 'created' => '2026-01-01 10:00:00', 'createdby' => 71]);
$db->insert('libraryversion', ['clientid' => 7, 'knowledgeid' => (int)$db->lastInsertId(), 'filename' => 'zweimal.pdf', 'contenttype' => 'application/pdf', 'size' => strlen($twice), 'sha256' => hash('sha256', $twice), 'status' => 'ok',
	'created' => '2026-01-01 10:00:00', 'createdby' => 71, 'modified' => '2026-01-01 10:00:00', 'modifiedby' => 71]);
$twiceFile = $source->capture($job, (int)$db->lastInsertId());
check((new Items_Service_SourceWorker($db))->run(60)['done'] === 1, 'The worker read the sizes in two tables');
$twiceModels = $takeover->newModels($twiceFile, $namedFormat);
check(array_map(static fn(array $row): array => [$row['page'], $row['identifier'], $row['table']], $twiceModels['new']) === [[1, '18', 1], [1, '21', 1], [2, '24', 2]] && count($takeover->preview($twiceFile, $namedFormat)['held']) === 5,
	'Each new size once, at its first place: ' . json_encode($twiceModels['new']));

// A model row labelled with the name of its series over sizes (KO, P-C c): its label may name model names too, under a rule
// with the series (number from series and size) or without one (number entered). Its sizes find items by alias only.
$labelled = PdfTableFixtures::pdf([PdfTableFixtures::table([15, 60, 90, 120], 40, [['Serie A', '12', '18', '24'], ['Refrigerante', 'R32', 'R290', 'R744']])]);
$db->query('INSERT INTO librarycontent (clientid, sha256, size, contenttype, created) VALUES (7, ?, ?, ?, NOW())', [hash('sha256', $labelled), strlen($labelled), 'application/pdf']);
$path = DEEC_Storage::library(7, hash('sha256', $labelled));
if (!is_dir(dirname(BASE_PATH . '/' . $path))) mkdir(dirname(BASE_PATH . '/' . $path), 0770, true);
file_put_contents(BASE_PATH . '/' . $path, $labelled);
$db->insert('librarydocument', ['clientid' => 7, 'title' => 'Serie A Baugrößen', 'created' => '2026-01-01 10:00:00', 'createdby' => 71]);
$db->insert('libraryversion', ['clientid' => 7, 'knowledgeid' => (int)$db->lastInsertId(), 'filename' => 'serie-a.pdf', 'contenttype' => 'application/pdf', 'size' => strlen($labelled), 'sha256' => hash('sha256', $labelled), 'status' => 'ok',
	'created' => '2026-01-01 10:00:00', 'createdby' => 71, 'modified' => '2026-01-01 10:00:00', 'modifiedby' => 71]);
$labelledFile = $source->capture($job, (int)$db->lastInsertId());
check((new Items_Service_SourceWorker($db))->run(60)['done'] === 1, 'The worker read the labelled sizes');
// The row the reader gives the labelled sizes: the column heads (0) or, as on a real data sheet, a row of the table.
$read = (new Items_Service_Source())->result($labelledFile)['tables'][0];
$labelRow = in_array('Serie A', array_column($read['columns'], 'title'), true) ? 0 : (int)array_values(array_filter($read['rows'], static fn(array $line): bool => in_array('Serie A', array_map(static fn(array $cell): string => trim((string)$cell['text']), $line['cells']), true)))[0]['row'];
$labelRule = static fn(?int $series): array => ['columns' => ['model' => ['Serie A']], 'models' => ['row' => $labelRow]] + ($series === null ? [] : ['series' => $series]) + $attributeRule;
check(fails(static fn() => Items_Service_SourceFormat::check($labelRule(42))) === 'none' && Items_Service_SourceFormat::check($labelRule(42))['columns'] === ['model' => ['Serie A']]
	&& Items_Service_SourceRuleForm::rule('attribute', ['meaning' => ['model', 'attr:refrigerant'], 'unit' => ['', ''], 'condition' => ['', ''], 'models' => (string)$labelRow, 'series' => '42'] + $form, ['Serie A', 'Refrigerante'])['columns'] === ['model' => ['Serie A']]
	&& Items_Service_SourceRuleForm::start(Items_Service_SourceFormat::check($labelRule(42)))['meanings'][Items_Service_SourceFormat::same('Serie A')] === ['model', null, null]
	&& fails(static fn() => Items_Service_SourceFormat::check(['columns' => ['model' => ['Serie A']]] + $attributeRule)) === 'ITEMS_SOURCE_RULE'
	&& fails(static fn() => Items_Service_SourceFormat::check(['columns' => ['model' => ['Serie A']], 'models' => ['row' => 0, 'field' => 'model']] + $attributeRule)) === 'ITEMS_SOURCE_RULE'
	&& Items_Service_SourceFormat::check(['columns' => ['manufacturersku' => ['Modell']], 'models' => ['row' => 0]] + $attributeRule)['columns'] === ['manufacturersku' => ['Modell']],
	'A labelled model row of model names; model names as a column only beside a labelled model row');
$labelSeries = $formats->save(3, 'Serie A beschriftet', $labelRule(42));
$formats->review($labelSeries);
$labelAny = $formats->save(3, 'Baugrößen beschriftet', $labelRule(null));
$formats->review($labelAny);
$labelShape = static fn(array $models): array => array_map(static fn(array $row): array => [$row['page'], $row['identifier'], $row['field'], $row['table']], $models['new']);
$seriesLabelled = $takeover->preview($labelledFile, $labelSeries);
$anyLabelled = $takeover->preview($labelledFile, $labelAny);
check($held($seriesLabelled) === [['18', 'missing'], ['24', 'missing']] && $labelShape($takeover->newModels($labelledFile, $labelSeries)) === [[1, '18', 'model', 1], [1, '24', 'model', 1]]
	&& $held($anyLabelled) === [['12', 'ambiguous'], ['18', 'missing'], ['24', 'missing']] && $labelShape($takeover->newModels($labelledFile, $labelAny)) === [[1, '18', 'model', 1], [1, '24', 'model', 1]]
	&& $attributeRows() === $after,
	'Labelled sizes find items by alias of the series only; the new ones are offered as model names: ' . json_encode([$held($seriesLabelled), $held($anyLabelled)]));
// New items from them: with the series the number built from series and size, without one a number to enter; both titled
// and aliased by the size, never the bare size as item or manufacturer number.
$fromSeries = $newItems->preview($labelledFile, null, false, $labelSeries, true);
$fromAny = $newItems->preview($labelledFile, null, false, $labelAny, true);
check(array_map(static fn(array $row) => [$row['sku'], $row['alias'] ?? null, $row['fields'], $row['seriesid'] ?? null, $row['enter'] ?? false], $fromSeries['proposals'])
		=== [['Serie A-18', '18', ['title' => 'Serie A 18'], 42, false], ['Serie A-24', '24', ['title' => 'Serie A 24'], 42, false]]
	&& array_map(static fn(array $row) => [$row['sku'], $row['alias'] ?? null, $row['fields'], $row['seriesid'] ?? null, $row['enter'] ?? false], $fromAny['proposals'])
		=== [['', '18', ['title' => '18'], null, true], ['', '24', ['title' => '24'], null, true]],
	'New items of labelled sizes: ' . json_encode([$fromSeries['proposals'], $fromAny['proposals']]));

// A part row with a number that gives nothing to take over (DAT HWA1, HP.04): no description, an unclear cell or a value not
// readable. Without an item it is named under the new items with its reason, never proposed and never titled by its number; a
// row of an item and one whose number another row proposes are not named. (A row of one cell below the last full row is
// a note of the reader, not a line.)
$parts = PdfTableFixtures::pdf([array_merge(PdfTableFixtures::table([20, 60, 110, 150], 40, [['Codice', 'Descrizione', 'Peso g', 'Lunghezza mm'], ['MX-40', null, null, null], ['MX-41', 'Kuehler 41', '-3', null], ['MX-42', null, null, null],
	['MX-43', 'Kuehler 43', '10', null], ['MX-10', null, null, null], ['MX-43', null, null, null], ['MX-44', 'Kuehler 44', '20', null]]), [[60, 61, 'Kuehler 42 Sonderausfuehrung mit verlaengerter Lieferzeit']])]);
$db->query('INSERT INTO librarycontent (clientid, sha256, size, contenttype, created) VALUES (7, ?, ?, ?, NOW())', [hash('sha256', $parts), strlen($parts), 'application/pdf']);
$path = DEEC_Storage::library(7, hash('sha256', $parts));
if (!is_dir(dirname(BASE_PATH . '/' . $path))) mkdir(dirname(BASE_PATH . '/' . $path), 0770, true);
file_put_contents(BASE_PATH . '/' . $path, $parts);
$db->insert('librarydocument', ['clientid' => 7, 'title' => 'Ricambi HWA1', 'created' => '2026-01-01 10:00:00', 'createdby' => 71]);
$db->insert('libraryversion', ['clientid' => 7, 'knowledgeid' => (int)$db->lastInsertId(), 'filename' => 'ricambi-hwa1.pdf', 'contenttype' => 'application/pdf', 'size' => strlen($parts), 'sha256' => hash('sha256', $parts), 'status' => 'ok',
	'created' => '2026-01-01 10:00:00', 'createdby' => 71, 'modified' => '2026-01-01 10:00:00', 'modifiedby' => 71]);
$partsFile = $source->capture($job, (int)$db->lastInsertId());
check((new Items_Service_SourceWorker($db))->run(60)['done'] === 1, 'The worker read the part rows');
$count = count($rows());
$opened = $sources->newRows($partsFile, $first);
$partsNew = $newItems->preview($partsFile, $first, true);
check(array_column($opened['new'], 'manufacturersku') === ['MX-43', 'MX-44'] && array_map(static fn(array $row): array => [$row['line'], $row['page'], $row['identifier'], $row['reason']], $opened['open']) === [[1, 1, 'MX-40', 'title'], [2, 1, 'MX-41', 'value'], [3, 1, 'MX-42', 'unclear'], [6, 1, 'MX-43', 'title']]
	&& array_column($partsNew['proposals'], 'sku') === ['MX-43', 'MX-44'] && array_map(static fn(array $row): array => [$row['line'], $row['identifier'], $row['reason']], $partsNew['held']) === [[1, 'MX-40', 'title'], [2, 'MX-41', 'value'], [3, 'MX-42', 'unclear']]
	&& $partsNew['summary'] === ['rows' => 5, 'proposals' => 2, 'held' => 3, 'nosku' => 0, 'title' => 1, 'unclear' => 1, 'value' => 1, 'sku_taken' => 0, 'gtin_taken' => 0, 'duplicate_identity' => 0] && count($rows()) === $count,
	'Part rows without anything to take over are named with their reason: ' . json_encode([$opened['open'], $partsNew['held'], $partsNew['summary']]));
$made = $newItems->create($partsFile, $first, ['catid' => 41, 'taxid' => 5, 'usemanufacturersku' => 1, 'take' => [4]], $partsNew['fingerprint']);
check(array_diff_key($made, ['log' => true]) === ['created' => 1, 'skipped' => 1, 'held' => 3] && count($rows()) === $count + 1 && $db->fetchCol("SELECT sku FROM item WHERE clientid = 7 AND sku IN ('MX-40', 'MX-41', 'MX-42', 'MX-43', 'MX-44')") === ['MX-43'],
	'Only the proposed row becomes an item: ' . json_encode($made));

// Every reason and field has its text in every language.
foreach (['de_DE', 'en_US'] as $language) {
	$texts = require $root . '/languages/' . $language . '/items/import.php';
	$keys = [...array_map(static fn($reason) => 'ITEMS_IMPORT_REASON_' . $reason, Items_Service_SourceItems::REASONS), ...array_map(static fn($state) => 'ITEMS_SOURCE_STATE_' . $state, Items_Service_SourceItems::STATES),
		...array_map(static fn($field) => 'ITEMS_SOURCE_FIELD_' . $field, array_diff(Items_Service_SourceItems::FIELDS, ['sku', 'manufacturersku'])), 'ITEMS_SOURCE_RULE_UNIT', 'ITEMS_SOURCE_NOTHING',
		...array_map(static fn($reason) => 'ITEMS_SOURCE_ATTRIBUTE_REASON_' . $reason, Items_Service_SourceAttributeImport::REASONS), ...array_map(static fn($state) => 'ITEMS_SOURCE_ATTRIBUTE_STATE_' . $state, Items_Service_SourceAttributeImport::STATES),
		...array_map(static fn($conflict) => 'ITEMS_SOURCE_ATTRIBUTE_CONFLICT_' . $conflict, Items_Service_SourceAttributeImport::CONFLICTS)];
	check(!array_diff($keys, array_keys($texts)), "Texts missing in $language: " . implode(', ', array_diff($keys, array_keys($texts))));
	$itemTexts = require $root . '/languages/' . $language . '/items/item.php';
	$newKeys = array_map(static fn($reason) => 'ITEMS_SOURCE_NEW_REASON_' . $reason, Items_Service_SourceNewItems::REASONS);
	check(!array_diff($newKeys, array_keys($itemTexts)), "New item reasons missing in $language: " . implode(', ', array_diff($newKeys, array_keys($itemTexts))));
}

echo 'PASS: ' . $checks . " source item checks on isolated MariaDB (rule and units, rights, tables, held rows, preview, R9 corrections and conflicts, saving, public item, E-2, technical attributes)\n";
