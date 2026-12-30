<?php

// Run with: python3 tests/items/source-relations-db.py (isolated MariaDB and installation folder only).
// Spare parts and accessories of one device from manufacturer documents read on the source path (Items_Service_SourceFormat
// area relation, Items_Service_SourceRelations, P-D): the rule schema, the device entered once per file and proposed only
// from exactly one item the file name names, parts found like the rows of a price list, rows held back with their reason,
// the preview without writes, saving only new relations through Items_Service_ItemRelation with the fingerprint, never
// changing or removing one, rights and tenants. Synthetic PDFs.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$work = $argv[1] ?? '';
if (!preg_match('#^/tmp/dewawi-source-relations-db-[a-zA-Z0-9_]+$#D', $work) || !is_dir($work)) { echo "SKIP: start the isolated database with python3 tests/items/source-relations-db.py\n"; exit; }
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

$db = Zend_Db::factory('Pdo_Mysql', ['host' => 'localhost', 'unix_socket' => $work . '/mysql.sock', 'username' => 'root', 'password' => '', 'dbname' => 'source_relations_test', 'charset' => 'utf8mb4']);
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
// The device 1 (FH-09) of manufacturer 3; its parts 2 to 6, the other manufacturer's 7, two items 8 and 9 under one number,
// the foreign tenant's 10 under the number of part 4.
$item(1, 'FH-09', 3, 7, ['title' => 'Gerät <FH 09>']);
foreach ([2 => 'P-100', 3 => 'P-200', 4 => 'P-300', 5 => 'P-400', 6 => 'P-500', 8 => 'DUP-1', 9 => 'DUP-1', 11 => 'P-600'] as $id => $number) $item($id, $number);
$item(7, 'OT-1', 4);
$item(10, 'P-300', 5, 8);
// Part 5 is a spare part of the device already, with its own note; part 6 was one and was removed.
$relation = static function (int $item, int $related, string $type, string $note, int $deleted) use ($db, $required): void {
	$db->insert('itemrelation', ['clientid' => 7, 'itemid' => $item, 'relateditemid' => $related, 'type' => $type, 'note' => $note, 'created' => '2026-01-01 10:00:00', 'createdby' => 71, 'modified' => '2026-01-02 10:00:00', 'modifiedby' => 71, 'deleted' => $deleted] + $required('itemrelation'));
};
$relation(1, 5, 'sparepart', 'Von Hand', 0);
$relation(1, 6, 'sparepart', 'Alt', 1);
$relations = static fn(): array => $db->fetchAll('SELECT itemid, relateditemid, type, approved, note, deleted FROM itemrelation ORDER BY id');
$untouched = $db->fetchAll('SELECT * FROM itemrelation WHERE relateditemid = 5');
$money = static fn(): array => $db->fetchAll('SELECT id, cost, price FROM item ORDER BY id');
$before = $money();

// --- The rule of area relation: the numbers of the parts, quantity and recommendation as text, the type of the parts ------
$rule = ['version' => 1, 'area' => 'relation', 'type' => 'sparepart', 'columns' => ['manufacturersku' => [' Teilenummer '], 'quantity' => ['Menge'], 'recommended' => ['Empfohlen']]];
$checked = Items_Service_SourceFormat::check($rule);
check($checked === ['version' => 1, 'area' => 'relation', 'type' => 'sparepart', 'columns' => ['manufacturersku' => ['Teilenummer'], 'quantity' => ['Menge'], 'recommended' => ['Empfohlen']]]
	&& in_array('relation', Items_Service_SourceFormat::AREAS, true), 'The checked rule ' . json_encode($checked));
check(Items_Service_SourceFormat::check(['type' => 'accessory', 'columns' => ['sku' => ['Art.']]] + $rule)['columns'] === ['sku' => ['Art.']], 'Only an item number is needed');
foreach ([['type' => 'successor'], ['type' => 'compatible'], ['type' => null], ['type' => ['sparepart']], ['columns' => ['quantity' => ['Menge']]], ['columns' => ['listprice' => ['Preis']] + $rule['columns']],
	['columns' => ['title' => ['Beschreibung']] + $rule['columns']], ['number' => null], ['units' => []], ['version' => 2], ['area' => 'relations'], ['columns' => ['quantity' => ['Teilenummer']] + $rule['columns']]] as $change) {
	check(fails(static fn() => Items_Service_SourceFormat::check(array_merge($rule, $change))) === 'ITEMS_SOURCE_RULE', 'Refused rule ' . json_encode($change));
}
check(fails(static fn() => Items_Service_SourceFormat::check(array_diff_key($rule, ['type' => true]))) === 'ITEMS_SOURCE_RULE', 'A rule without type');
// The rule form gives the same rule from the meanings of the heads, and starts from it again.
$form = Items_Service_SourceRuleForm::rule('relation', ['meaning' => [0 => '', 1 => 'manufacturersku', 2 => '', 3 => 'quantity', 4 => 'recommended'], 'type' => 'sparepart', 'decimal' => ','],
	['Pos.', 'Teilenummer', 'Beschreibung', 'Menge', 'Empfohlen']);
check(Items_Service_SourceFormat::check($form) === $checked && Items_Service_SourceRuleForm::start($checked)['type'] === 'sparepart' && Items_Service_SourceRuleForm::start(null)['type'] === 'sparepart'
	&& array_keys(Items_Service_SourceRuleForm::fields('relation')) === ['sku', 'manufacturersku', 'quantity', 'recommended'], 'The rule from the form: ' . json_encode($form));
$as(71);
$formats = new Items_Service_SourceFormat();
$spare = $formats->save(3, 'Ersatzteile', $rule);
$formats->review($spare);
$accessory = $formats->save(3, 'Zubehör', ['type' => 'accessory'] + $rule);
$formats->review($accessory);
$item3 = $formats->save(3, 'Felder', ['version' => 1, 'area' => 'item', 'units' => [], 'columns' => ['manufacturersku' => ['Teilenummer'], 'title' => ['Beschreibung']]]);
$formats->review($item3);
$unreviewed = $formats->save(3, 'Offen', $rule + ['columns' => ['manufacturersku' => ['Teilenummer']]]);
check($formats->rule($spare, 'relation')['rule'] === $checked && fails(static fn() => $formats->rule($spare, 'item')) === 'ITEMS_SOURCE_RULE_NOT_FOUND' && fails(static fn() => $formats->rule($item3, 'relation')) === 'ITEMS_SOURCE_RULE_NOT_FOUND'
	&& fails(static fn() => $formats->rule($unreviewed, 'relation')) === 'ITEMS_SOURCE_RULE_NOT_FOUND', 'A relation rule is used only in its area and reviewed');

// --- A spare-part list of the device, read by the worker -----------------------------------------------------------------
$list = PdfTableFixtures::pdf([
	array_merge([[20, 20, 'Ersatzteilliste F-H 09']], PdfTableFixtures::table([20, 40, 80, 140, 165], 40, [['Pos.', 'Teilenummer', 'Beschreibung', 'Menge', 'Empfohlen'],
		['1', 'P-100', 'Ventil', '2', 'SI/YES'], ['2', 'P-200', 'Dichtung', '1', 'NO'], ['3', 'P-200', 'Dichtung', '4', 'NO'], ['4', 'P-300', 'Filter <A>', '1 Satz', 'SI/YES'], ['5', 'P-400', 'Motor', '1', null],
		['6', 'P-500', 'Lüfter', '1', 'NO'], ['7', 'P-999', 'Fremd', '1', 'NO'], ['8', 'OT-1', 'Anderer Hersteller', '1', 'NO'], ['9', 'DUP-1', 'Doppelt', '1', 'NO'], ['10', 'FH-09', 'Gerät', '1', 'NO'],
		['11', null, 'Ohne Nummer', '1', 'NO'], ['12', 'P-100', 'Ventil', '2', 'SI/YES']])),
	PdfTableFixtures::table([30, 60, 110], 40, [['Pos.', 'Teilenummer', 'Beschreibung'], ['13', 'p 600', 'Schraube']]),
]);
$source = new Items_Service_Source();
$job = $source->create('Ersatzteile FH 09', 3);
$db->query('INSERT INTO librarycontent (clientid, sha256, size, contenttype, created) VALUES (7, ?, ?, ?, NOW())', [hash('sha256', $list), strlen($list), 'application/pdf']);
$path = DEEC_Storage::library(7, hash('sha256', $list));
mkdir(dirname(BASE_PATH . '/' . $path), 0770, true);
file_put_contents(BASE_PATH . '/' . $path, $list);
$db->insert('librarydocument', ['clientid' => 7, 'title' => 'Ersatzteile', 'created' => '2026-01-01 10:00:00', 'createdby' => 71]);
$db->insert('libraryversion', ['clientid' => 7, 'knowledgeid' => (int)$db->lastInsertId(), 'filename' => 'synth-ersatzteile-fh09.pdf', 'contenttype' => 'application/pdf', 'size' => strlen($list), 'sha256' => hash('sha256', $list), 'status' => 'ok',
	'created' => '2026-01-01 10:00:00', 'createdby' => 71, 'modified' => '2026-01-01 10:00:00', 'modifiedby' => 71]);
$version = (int)$db->lastInsertId();
$file = $source->capture($job, $version);
$service = new Items_Service_SourceRelations();
$text = static fn(string $key, array $args = []): string => $key . ($args ? '(' . implode('|', $args) . ')' : '');
check(fails(static fn() => $service->preview($file, $spare, 'FH-09', $text)) === 'ITEMS_SOURCE_UNREAD', 'A file not read yet gives no parts');
$run = (new Items_Service_SourceWorker($db))->run(60);
check($run['done'] === 1, 'The worker read the list: ' . json_encode($run));

// The device: proposed from the file name only when exactly one item of the manufacturer fits; entered by its item number,
// its manufacturer number also written otherwise, never an item of another manufacturer.
check($service->proposal($file, $spare) === 'FH-09', 'The device the file name names');
$db->update('item', ['manufacturersku' => 'fh 09'], 'id = 11');
check($service->proposal($file, $spare) === '', 'No proposal when two items fit');
$db->update('item', ['manufacturersku' => 'P-600'], 'id = 11');
$db->update('libraryversion', ['filename' => 'synth-ersatzteile.pdf'], 'id = ' . $version);
check($service->proposal($file, $spare) === '', 'No proposal when the name names no item');
$db->update('libraryversion', ['filename' => 'synth-ersatzteile-fh09.pdf'], 'id = ' . $version);
$device = static fn(string $device): string => fails(static fn() => $service->preview($file, $spare, $device, $text)['device']['id']);
check($device('') === 'ITEMS_SOURCE_RELATION_DEVICE' && $device('A-1') === 'none' && $device('fh 09') === 'none' && $device('A-7') === 'ITEMS_SOURCE_RELATION_DEVICE_MISSING' && $device('OT-1') === 'ITEMS_SOURCE_RELATION_DEVICE_MISSING'
	&& $device('X-1') === 'ITEMS_SOURCE_RELATION_DEVICE_MISSING' && $device('DUP-1') === 'ITEMS_SOURCE_RELATION_DEVICE_AMBIGUOUS' && $service->preview($file, $spare, 'fh 09', $text)['device'] === ['id' => 1, 'sku' => 'A-1', 'title' => 'Gerät <FH 09>', 'text' => 'fh 09'],
	'The device as entered');

// --- The preview: new and existing parts, rows held back; nothing written ---------------------------------------------------
$stored = $relations();
$preview = $service->preview($file, $spare, 'FH-09', $text);
$shown = static fn(array $preview): array => array_map(static fn(array $row): array => [$row['line'], $row['page'], $row['itemid'], $row['quantity'], $row['recommended'], $row['state'], $row['duplicates']], $preview['relations']);
check($shown($preview) === [[1, 1, 2, '2', true, 'new', [12]], [4, 1, 4, '1 Satz', true, 'new', []], [5, 1, 5, '1', null, 'existing', []], [6, 1, 6, '1', false, 'new', []], [13, 2, 11, '', null, 'new', []]],
	'The parts: ' . json_encode($shown($preview)));
check(array_map(static fn(array $row): array => [$row['line'], $row['identifier'], $row['reason'], $row['lines'] ?? null, array_column($row['items'] ?? [], 'id') ?: null], $preview['held']) === [
	[2, 'P-200', 'part_twice', [3], null], [3, 'P-200', 'part_twice', [2], null], [7, 'P-999', 'missing', null, null], [8, 'OT-1', 'missing', null, null], [9, 'DUP-1', 'ambiguous', null, [8, 9]], [10, 'FH-09', 'device', null, null],
	[11, '', 'identifier', null, null]] && $preview['heldcount'] === 7, 'Rows held back: ' . json_encode($preview['held']));
check($preview['summary'] === ['rows' => 13, 'new' => 4, 'existing' => 1, 'duplicates' => 1, 'held' => 7, 'missing' => 2] && $preview['type'] === 'sparepart' && !$preview['partial'] && !isset($preview['document'])
	&& $preview['tables'] === [['table' => 1, 'pages' => [1], 'state' => 'used'], ['table' => 2, 'pages' => [2], 'state' => 'used']], 'Summary: ' . json_encode([$preview['summary'], $preview['tables']]));
check(array_column($preview['relations'], 'note') === ['ITEMS_SOURCE_RELATION_NOTE(synth-ersatzteile-fh09.pdf|1) · ITEMS_SOURCE_RELATION_NOTE_QUANTITY(2) · ITEMS_SOURCE_RELATION_NOTE_RECOMMENDED',
	'ITEMS_SOURCE_RELATION_NOTE(synth-ersatzteile-fh09.pdf|1) · ITEMS_SOURCE_RELATION_NOTE_QUANTITY(1 Satz) · ITEMS_SOURCE_RELATION_NOTE_RECOMMENDED', 'ITEMS_SOURCE_RELATION_NOTE(synth-ersatzteile-fh09.pdf|1) · ITEMS_SOURCE_RELATION_NOTE_QUANTITY(1)',
	'ITEMS_SOURCE_RELATION_NOTE(synth-ersatzteile-fh09.pdf|1) · ITEMS_SOURCE_RELATION_NOTE_QUANTITY(1)', 'ITEMS_SOURCE_RELATION_NOTE(synth-ersatzteile-fh09.pdf|2)'], 'The notes: ' . json_encode(array_column($preview['relations'], 'note')));
check($relations() === $stored && $money() === $before && $preview === $service->preview($file, $spare, 'FH-09', $text), 'The preview wrote something or changed');
check($service->preview($file, $spare, 'A-1', $text)['fingerprint'] !== $preview['fingerprint'] && $service->preview($file, $accessory, 'FH-09', $text)['fingerprint'] !== $preview['fingerprint'], 'The device text and the rule are part of the fingerprint');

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
$words = static fn(string $key, array $args = []): string => (string)$view->translate($key, $args);
$german = $service->preview($file, $spare, 'FH-09', $words);
check($german['relations'][0]['note'] === 'Aus „synth-ersatzteile-fh09.pdf“, Seite 1 · Menge 2 · empfohlen' && $german['relations'][4]['note'] === 'Aus „synth-ersatzteile-fh09.pdf“, Seite 2', 'The German notes: ' . json_encode(array_column($german['relations'], 'note')));
$view->sourceRelations = $german;
$html = $view->render('partials/source-relations.phtml');
check(str_contains($html, 'Gerät &lt;FH 09&gt;') && !str_contains($html, 'Gerät <FH') && !preg_match('/ITEMS_[A-Z_]+/', $html) && str_contains($html, 'Ersatzteile für') && str_contains($html, 'Neue Teile: 4') && str_contains($html, 'Schon eingetragen: 1')
	&& str_contains($html, 'Zurückgestellte Zeilen (7)') && str_contains($html, 'gelten nach der Übernahme sofort') && str_contains($html, 'Das Teil steht mehrmals') && str_contains($html, 'Die Zeile nennt das Gerät selbst') && str_contains($html, '1 Satz')
	&& str_contains($html, 'Formatregel „Ersatzteile“, Revision 1') && substr_count($html, '<tr>') === 6 + 8, 'The preview page: ' . $html);
if (isset($argv[2])) file_put_contents($argv[2], $html);
foreach (['de_DE', 'en_US'] as $language) {
	$texts = require $root . '/languages/' . $language . '/items/import.php';
	foreach (array_merge(array_map(static fn(string $reason) => 'ITEMS_IMPORT_REASON_' . $reason, Items_Service_SourceRelations::REASONS), ['ITEMS_SOURCE_RELATIONS', 'ITEMS_SOURCE_RULE_AREA_relation', 'ITEMS_SOURCE_RULE_TYPE', 'ITEMS_SOURCE_TAKEOVER_SAVED_relation',
		'ITEMS_SOURCE_RELATION_DEVICE', 'ITEMS_SOURCE_RELATION_DEVICE_MISSING', 'ITEMS_SOURCE_RELATION_DEVICE_AMBIGUOUS', 'ITEMS_SOURCE_RELATION_DEVICE_LABEL', 'ITEMS_SOURCE_RELATION_DEVICE_HINT', 'ITEMS_SOURCE_FIELD_quantity', 'ITEMS_SOURCE_FIELD_recommended', 'ITEMS_SOURCE_RELATION_FOR_sparepart', 'ITEMS_SOURCE_RELATION_FOR_accessory']) as $key)
		check(isset($texts[$key]), $language . ' text ' . $key);
}

// --- Saving: only the new relations, through the relations of the items, with the fingerprint shown ----------------------------
check(fails(static fn() => $service->save($file, $spare, 'FH-09', $words, str_repeat('0', 64))) === 'ITEMS_EXCEL_CHANGED' && $relations() === $stored, 'Another fingerprint writes nothing');
check(fails(static fn() => $service->save($file, $spare, 'A-1', $words, $german['fingerprint'])) === 'ITEMS_EXCEL_CHANGED' && $relations() === $stored, 'Another device writes nothing');
$as(77);
check(fails(static fn() => (new Items_Service_SourceRelations())->save($file, $spare, 'FH-09', $words, $german['fingerprint'])) === 'MESSAGES_ACCESS_DENIED' && fails(static fn() => (new Items_Service_SourceRelations())->preview($file, $spare, 'FH-09', $words)) === 'MESSAGES_ACCESS_DENIED'
	&& fails(static fn() => (new Items_Service_SourceRelations())->proposal($file, $spare)) === 'MESSAGES_ACCESS_DENIED' && $relations() === $stored, 'Without the right to edit items nothing is read or written');
$as(81);
check(fails(static fn() => (new Items_Service_SourceRelations())->preview($file, $spare, 'FH-09', $words)) === 'ITEMS_SOURCE_RULE_NOT_FOUND' && fails(static fn() => (new Items_Service_SourceRelations())->save($file, $spare, 'FH-09', $words, $german['fingerprint'])) === 'ITEMS_SOURCE_RULE_NOT_FOUND'
	&& $relations() === $stored, 'Another tenant reads and writes nothing');
$as(71);
$saved = $service->save($file, $spare, 'FH-09', $words, $german['fingerprint']);
check($saved === $german['summary'], 'The counts of the take-over: ' . json_encode($saved));
check($relations() === [
	['itemid' => '1', 'relateditemid' => '5', 'type' => 'sparepart', 'approved' => '0', 'note' => 'Von Hand', 'deleted' => '0'],
	['itemid' => '1', 'relateditemid' => '6', 'type' => 'sparepart', 'approved' => '0', 'note' => 'Aus „synth-ersatzteile-fh09.pdf“, Seite 1 · Menge 1', 'deleted' => '0'],
	['itemid' => '1', 'relateditemid' => '2', 'type' => 'sparepart', 'approved' => '0', 'note' => 'Aus „synth-ersatzteile-fh09.pdf“, Seite 1 · Menge 2 · empfohlen', 'deleted' => '0'],
	['itemid' => '1', 'relateditemid' => '4', 'type' => 'sparepart', 'approved' => '0', 'note' => 'Aus „synth-ersatzteile-fh09.pdf“, Seite 1 · Menge 1 Satz · empfohlen', 'deleted' => '0'],
	['itemid' => '1', 'relateditemid' => '11', 'type' => 'sparepart', 'approved' => '0', 'note' => 'Aus „synth-ersatzteile-fh09.pdf“, Seite 2', 'deleted' => '0']], 'The relations after the take-over: ' . json_encode($relations()));
check($db->fetchAll('SELECT * FROM itemrelation WHERE relateditemid = 5') === $untouched && $money() === $before && !$db->fetchOne('SELECT COUNT(*) FROM itemrelation WHERE clientid <> 7 OR itemid <> 1'), 'An existing relation, prices and other items stay');
// Spare parts apply at once: the item page lists them without a confirmation.
$applying = (new Items_Service_ItemRelation())->related(1, ['sparepart']);
sort($applying);
check($applying === [2, 4, 5, 6, 11], 'The spare parts of the device: ' . json_encode($applying));
$again = $service->preview($file, $spare, 'FH-09', $words);
check($again['summary']['new'] === 0 && $again['summary']['existing'] === 5 && fails(static fn() => $service->save($file, $spare, 'FH-09', $words, $again['fingerprint'])) === 'ITEMS_SOURCE_NOTHING', 'A second take-over adds nothing');
// The same list as accessories gives relations of that type, beside the spare parts.
$accessories = $service->preview($file, $accessory, 'FH-09', $words);
check($accessories['type'] === 'accessory' && $accessories['summary']['new'] === 5 && $accessories['summary']['existing'] === 0, 'Accessories are another type: ' . json_encode($accessories['summary']));
$service->save($file, $accessory, 'FH-09', $words, $accessories['fingerprint']);
check(array_count_values(array_column($relations(), 'type')) === ['sparepart' => 5, 'accessory' => 5], 'Spare parts and accessories');
// A relation removed by hand after the take-over is proposed again only by a new take-over, never restored by itself.
$db->update('itemrelation', ['deleted' => 1], "relateditemid = 2 AND type = 'accessory'");
check($service->preview($file, $accessory, 'FH-09', $words)['summary']['new'] === 1 && (int)$db->fetchOne("SELECT deleted FROM itemrelation WHERE relateditemid = 2 AND type = 'accessory'") === 1, 'A removed relation is only proposed');

// The file of a case of manufacturer 3 is not read by another manufacturer's rule.
$foreign = $formats->save(4, 'Ersatzteile', $rule);
$formats->review($foreign);
check(fails(static fn() => $service->preview($file, $foreign, 'OT-1', $words)) === 'ITEMS_SOURCE_RULE_MANUFACTURER', 'A rule of another manufacturer');
echo "PASS: $checks checks\n";
