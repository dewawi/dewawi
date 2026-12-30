<?php

// Run with: python3 tests/items/source-relations-db.py (isolated MariaDB and installation folder only).
// Spare parts and accessories of devices from manufacturer documents read on the source path (Items_Service_SourceFormat
// area relation, Items_Service_SourceRelations, P-D, P-D2): the rule schema, the device entered once per file and proposed
// only from exactly one item the file name names, or named per part in a column or as columns, parts found like the rows of a price list, rows held back with their reason,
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
	&& array_keys(Items_Service_SourceRuleForm::fields('relation')) === ['sku', 'manufacturersku', 'quantity', 'recommended', 'fits'] && Items_Service_SourceRuleForm::start($checked)['devices'] === '', 'The rule from the form: ' . json_encode($form));
// The devices of the parts (P-D2): one per file, a column "fits" of the rows, or every device a column; a stored rule
// without them keeps its form.
$matrixRule = ['devices' => 'matrix'] + $rule;
check(Items_Service_SourceFormat::check($matrixRule) === ['version' => 1, 'area' => 'relation', 'type' => 'sparepart', 'devices' => 'matrix', 'columns' => $checked['columns']]
	&& Items_Service_SourceRelations::mode($checked) === 'file' && Items_Service_SourceRelations::mode(Items_Service_SourceFormat::check($matrixRule)) === 'matrix'
	&& Items_Service_SourceRelations::mode(Items_Service_SourceFormat::check(['columns' => $rule['columns'] + ['fits' => ['Passend für']]] + $rule)) === 'column', 'The devices of a rule');
foreach ([['devices' => 'rows'], ['devices' => ''], ['devices' => null], ['devices' => ['matrix']], ['devices' => 'matrix', 'columns' => $rule['columns'] + ['fits' => ['Passend für']]]] as $change)
	check(fails(static fn() => Items_Service_SourceFormat::check(array_merge($rule, $change))) === 'ITEMS_SOURCE_RULE', 'Refused devices ' . json_encode($change));
$form = Items_Service_SourceRuleForm::rule('relation', ['meaning' => [1 => 'manufacturersku', 3 => 'quantity', 4 => 'recommended'], 'type' => 'sparepart', 'devices' => 'matrix'], ['Pos.', 'Teilenummer', 'Beschreibung', 'Menge', 'Empfohlen']);
check(Items_Service_SourceFormat::check($form) === Items_Service_SourceFormat::check($matrixRule) && Items_Service_SourceRuleForm::start(Items_Service_SourceFormat::check($matrixRule))['devices'] === 'matrix', 'Devices as columns from the form: ' . json_encode($form));
// A matrix saved as the next revision of a rule with a "fits" column keeps that rule's other heads but not the "fits"
// column, and the reverse keeps no matrix (DAT on P-D2); a "fits" column chosen together with the matrix is refused, and
// the page names it (source-takeover-http.py).
$fitsBase = Items_Service_SourceFormat::check(['columns' => $rule['columns'] + ['fits' => ['Passend für']]] + $rule);
$next = Items_Service_SourceFormat::check(Items_Service_SourceRuleForm::rule('relation', ['meaning' => [0 => 'manufacturersku', 1 => ''], 'type' => 'sparepart', 'devices' => 'matrix'], ['Teilenummer', 'FH-09'], $fitsBase));
check($next['devices'] === 'matrix' && $next['columns'] === ['manufacturersku' => ['Teilenummer'], 'quantity' => ['Menge'], 'recommended' => ['Empfohlen']], 'The matrix after a rule with "fits": ' . json_encode($next));
$back = Items_Service_SourceFormat::check(Items_Service_SourceRuleForm::rule('relation', ['meaning' => [0 => 'manufacturersku', 1 => 'fits'], 'type' => 'sparepart'], ['Teilenummer', 'Passend für'], $next));
check(!isset($back['devices']) && Items_Service_SourceRelations::mode($back) === 'column', 'The "fits" column after a matrix: ' . json_encode($back));
$both = Items_Service_SourceRuleForm::rule('relation', ['meaning' => [0 => 'manufacturersku', 1 => 'fits'], 'type' => 'sparepart', 'devices' => 'matrix'], ['Teilenummer', 'Passend für']);
check($both['devices'] === 'matrix' && isset($both['columns']['fits']) && Items_Service_SourceRuleForm::start($both)['devices'] === 'matrix' && fails(static fn() => Items_Service_SourceFormat::check($both)) === 'ITEMS_SOURCE_RULE',
	'A "fits" column with the devices as columns stays as entered for the editor and is refused');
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
$capture = static function (string $pdf, string $filename) use ($db, $source, $job): array {
	$db->query('INSERT IGNORE INTO librarycontent (clientid, sha256, size, contenttype, created) VALUES (7, ?, ?, ?, NOW())', [hash('sha256', $pdf), strlen($pdf), 'application/pdf']);
	$path = DEEC_Storage::library(7, hash('sha256', $pdf));
	if (!is_dir(dirname(BASE_PATH . '/' . $path))) mkdir(dirname(BASE_PATH . '/' . $path), 0770, true);
	file_put_contents(BASE_PATH . '/' . $path, $pdf);
	$db->insert('librarydocument', ['clientid' => 7, 'title' => $filename, 'created' => '2026-01-01 10:00:00', 'createdby' => 71]);
	$db->insert('libraryversion', ['clientid' => 7, 'knowledgeid' => (int)$db->lastInsertId(), 'filename' => $filename, 'contenttype' => 'application/pdf', 'size' => strlen($pdf), 'sha256' => hash('sha256', $pdf), 'status' => 'ok',
		'created' => '2026-01-01 10:00:00', 'createdby' => 71, 'modified' => '2026-01-01 10:00:00', 'modifiedby' => 71]);
	$version = (int)$db->lastInsertId();
	return [$source->capture($job, $version), $version];
};
[$file, $version] = $capture($list, 'synth-ersatzteile-fh09.pdf');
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
check($preview['summary'] === ['rows' => 13, 'new' => 4, 'existing' => 1, 'duplicates' => 1, 'held' => 7, 'missing' => 2, 'devices' => 1] && $preview['mode'] === 'file' && !$preview['unread'] && $preview['type'] === 'sparepart' && !$preview['partial'] && !isset($preview['document'])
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
		'ITEMS_SOURCE_RELATION_DEVICE', 'ITEMS_SOURCE_RELATION_DEVICE_MISSING', 'ITEMS_SOURCE_RELATION_DEVICE_AMBIGUOUS', 'ITEMS_SOURCE_RELATION_DEVICE_LABEL', 'ITEMS_SOURCE_RELATION_DEVICE_HINT', 'ITEMS_SOURCE_FIELD_quantity', 'ITEMS_SOURCE_FIELD_recommended', 'ITEMS_SOURCE_RELATION_FOR_sparepart', 'ITEMS_SOURCE_RELATION_FOR_accessory',
		'ITEMS_SOURCE_FIELD_fits', 'ITEMS_SOURCE_RELATION_FOR_ROWS_sparepart', 'ITEMS_SOURCE_RELATION_FOR_ROWS_accessory', 'ITEMS_SOURCE_RELATION_FITS', 'ITEMS_SOURCE_RELATION_COUNT_devices', 'ITEMS_SOURCE_RELATION_UNREAD', 'ITEMS_SOURCE_RULE_DEVICES',
		'ITEMS_SOURCE_RULE_DEVICES_rows', 'ITEMS_SOURCE_RULE_DEVICES_matrix', 'ITEMS_SOURCE_RULE_DEVICES_HINT', 'ITEMS_SOURCE_RULE_DEVICES_FITS']) as $key)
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
$logged = static fn(?int $log, int $of): ?array => ($row = $db->fetchRow('SELECT format, areas, counts, sha256, clientid FROM productimportlog WHERE id = ?', [(int)$log]))
	&& $row['clientid'] === '7' && $row['sha256'] === $db->fetchOne('SELECT sha256 FROM sourcejobfile WHERE id = ?', [$of])
	? [$row['format'], $row['areas'], $row['counts'], $db->fetchCol('SELECT itemid FROM productimportitem WHERE clientid = 7 AND logid = ? ORDER BY itemid', [(int)$log])] : null;
$entries = static fn(): int => (int)$db->fetchOne('SELECT COUNT(*) FROM productimportlog');
check($entries() === 0, 'Nothing logged before the take-over');
$saved = $service->save($file, $spare, 'FH-09', $words, $german['fingerprint']);
check(array_diff_key($saved, ['log' => true]) === $german['summary'], 'The counts of the take-over: ' . json_encode($saved));
// B2: logged are the device and the parts of the new relations, not the part of the relation that existed.
check($logged($saved['log'], $file) === ['source', 'relation', '{"sourceParts":4}', ['1', '2', '4', '6', '11']] && $entries() === 1, 'The relation take-over is logged with its items: ' . json_encode($logged($saved['log'], $file)));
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

// --- P-D2: the devices named per part, in a column or as columns ----------------------------------------------------------
// The devices 12 (FH-12) and 13 (FH-15) beside 1 (FH-09).
$item(12, 'FH-12');
$item(13, 'FH-15');
$before = $money();
$fits = $formats->save(3, 'Passend', ['columns' => ['manufacturersku' => ['Teilenummer'], 'quantity' => ['Menge'], 'fits' => ['Passend für']]] + $rule);
$formats->review($fits);
$byColumn = PdfTableFixtures::pdf([array_merge([[20, 20, 'Ersatzteile Baureihe FH']], PdfTableFixtures::table([20, 40, 80, 120, 140], 40, [['Pos.', 'Teilenummer', 'Beschreibung', 'Menge', 'Passend für'],
	['1', 'P-100', 'Ventil', '2', 'FH-09, FH-12'], ['2', 'P-200', 'Dichtung', '1', 'FH-12 / FH-15'], ['3', 'P-300', 'Filter', '1', 'FH-99'], ['4', 'P-400', 'Motor', '1', null], ['5', 'P-500', 'Lüfter', '1', 'DUP-1'],
	['6', 'FH-12', 'Gerät', '1', 'FH-12'], ['7', 'P-100', 'Ventil', '3', 'FH-12']]))]);
[$columnFile] = $capture($byColumn, 'synth-passend.pdf');
$byMatrix = PdfTableFixtures::pdf([array_merge([[20, 20, 'Zubehör Baureihe FH']], PdfTableFixtures::table([20, 40, 80, 110, 130, 150, 170], 40, [['Pos.', 'Teilenummer', 'Beschreibung', 'FH-09', 'FH-12', 'FH-15', 'Bemerkung'],
	['1', 'P-400', 'Motor', 'x', '2', null, 'a'], ['2', 'P-500', 'Lüfter', '-', 'ja', '?', null], ['3', 'P-600', 'Schraube', null, null, null, 'b']]))]);
[$matrixFile] = $capture($byMatrix, 'synth-matrix.pdf');
$run = (new Items_Service_SourceWorker($db))->run(60);
check($run['done'] === 2, 'The worker read both lists: ' . json_encode($run));
$stored = $relations();
$pairs = static fn(array $preview): array => array_map(static fn(array $row): array => [$row['line'], $row['itemid'], $row['device']['id'], $row['quantity'], $row['state']], $preview['relations']);
$heldRows = static fn(array $preview): array => array_map(static fn(array $row): array => [$row['line'], $row['identifier'], $row['reason'], $row['fits'] ?? null, $row['lines'] ?? null], $preview['held']);
// A column "fits": the device entered is not used; each device text names one item of the manufacturer, else its parts wait.
$column = $service->preview($columnFile, $fits, '', $words);
check($column['mode'] === 'column' && $column['device'] === null && $pairs($column) === [[1, 2, 1, '2', 'existing'], [2, 3, 12, '1', 'new'], [2, 3, 13, '1', 'new']], 'Parts per device: ' . json_encode($pairs($column)));
check($heldRows($column) === [[1, 'P-100', 'part_twice', 'FH-12', [7]], [3, 'P-300', 'device_missing', 'FH-99', null], [4, 'P-400', 'fits_empty', null, null], [5, 'P-500', 'device_ambiguous', 'DUP-1', null],
	[6, 'FH-12', 'device', 'FH-12', null], [7, 'P-100', 'part_twice', 'FH-12', [1]]], 'Held per device: ' . json_encode($heldRows($column)));
check($column['summary'] === ['rows' => 7, 'new' => 2, 'existing' => 1, 'duplicates' => 0, 'held' => 6, 'missing' => 0, 'devices' => 3] && $column === $service->preview($columnFile, $fits, 'FH-09', $words) && $relations() === $stored,
	'The column summary, the device field unused, nothing written: ' . json_encode($column['summary']));
// Devices as columns: a mark takes the quantity of the row, a number is the quantity, a dash or an empty cell names no device,
// anything else waits; heads naming no device are named.
$matrixId = $formats->save(3, 'Matrix', ['type' => 'accessory', 'devices' => 'matrix', 'columns' => ['manufacturersku' => ['Teilenummer']]] + $rule);
$formats->review($matrixId);
$matrix = $service->preview($matrixFile, $matrixId, '', $words);
check($matrix['mode'] === 'matrix' && $pairs($matrix) === [[1, 5, 1, '', 'existing'], [1, 5, 12, '2', 'new'], [2, 6, 12, '', 'new']] && $heldRows($matrix) === [[2, 'P-500', 'unclear', 'FH-15', null], [3, 'P-600', 'fits_empty', null, null]]
	&& $matrix['unread'] === ['Pos.', 'Beschreibung', 'Bemerkung'] && $matrix['summary'] === ['rows' => 3, 'new' => 2, 'existing' => 1, 'duplicates' => 0, 'held' => 2, 'missing' => 0, 'devices' => 2],
	'The matrix: ' . json_encode([$pairs($matrix), $heldRows($matrix), $matrix['unread'], $matrix['summary']]));
// The pages: each part names its device, the held rows the device they name.
foreach ([[$column, ['Ersatzteile für die Geräte, die die Liste je Teil nennt.', 'Geräte: 3', 'für FH-99', 'für DUP-1', 'Die Zeile nennt kein Gerät', 'Zu diesem Gerät gibt es keinen Artikel', 'Mehrere Artikel passen zu diesem Gerät', '>vorhanden<', '>neu<']],
	[$matrix, ['Empfohlenes Zubehör für die Geräte', 'Geräte: 2', 'werden nicht gelesen: Pos., Beschreibung, Bemerkung', 'für FH-15']]] as [$shownPreview, $parts]) {
	$view->sourceRelations = $shownPreview;
	$page = $view->render('partials/source-relations.phtml');
	foreach ($parts as $part) check(str_contains($page, $part), 'The page shows ' . $part . ': ' . $page);
	check(!preg_match('/ITEMS_[A-Z_]+/', $page) && substr_count($page, '>für</') + substr_count($page, 'für <a') === count($shownPreview['relations']) && !str_contains($page, 'source-relation-device'), 'The page names the device of each part: ' . $page);
}
// Saving adds the relation of each part to its device only.
$service->save($columnFile, $fits, '', $words, $column['fingerprint']);
$service->save($matrixFile, $matrixId, '', $words, $matrix['fingerprint']);
check(array_slice($relations(), count($stored)) === [
	['itemid' => '12', 'relateditemid' => '3', 'type' => 'sparepart', 'approved' => '0', 'note' => 'Aus „synth-passend.pdf“, Seite 1 · Menge 1', 'deleted' => '0'],
	['itemid' => '13', 'relateditemid' => '3', 'type' => 'sparepart', 'approved' => '0', 'note' => 'Aus „synth-passend.pdf“, Seite 1 · Menge 1', 'deleted' => '0'],
	['itemid' => '12', 'relateditemid' => '5', 'type' => 'accessory', 'approved' => '0', 'note' => 'Aus „synth-matrix.pdf“, Seite 1 · Menge 2', 'deleted' => '0'],
	['itemid' => '12', 'relateditemid' => '6', 'type' => 'accessory', 'approved' => '0', 'note' => 'Aus „synth-matrix.pdf“, Seite 1', 'deleted' => '0']] && array_slice($relations(), 0, count($stored)) === $stored && $money() === $before,
	'The relations per device: ' . json_encode(array_slice($relations(), count($stored))));
check($service->preview($columnFile, $fits, '', $words)['summary']['new'] === 0 && fails(static fn() => $service->save($matrixFile, $matrixId, '', $words, $service->preview($matrixFile, $matrixId, '', $words)['fingerprint'])) === 'ITEMS_SOURCE_NOTHING', 'Taken over once');

// --- P-D2 on the documents of the third maker (DAT, source-third-maker-fixtures.php): devices written otherwise, a number
// with a slash, devices over two lines, a head written otherwise and bullets as marks, as expected.json names them ---------
$synth = json_decode(file_get_contents($work . '/synth-f/expected.json'), true, 16, JSON_THROW_ON_ERROR);
// The devices of manufacturer 6, FH-06 twice as two variants; its parts E-1001 to E-8001.
$ids = [];
foreach (['FH-09' => 20, 'FH-09/2' => 21, 'FH-12' => 22, 'FH-15' => 23, 'FH-06' => 24] as $number => $id) { $item($id, $number, 6); $ids[$number] = $id; }
$item(25, 'FH-06', 6);
$numbers = [];
foreach ([30 => 'E-1001', 31 => 'E-2001', 32 => 'E-3001', 33 => 'E-4001', 34 => 'E-6001', 35 => 'E-7001', 36 => 'E-8001'] as $id => $number) { $item($id, $number, 6); $numbers[$id] = $number; }
$ids += ['F-H 15' => 23, 'F-H 12' => 22];
$synthFits = $formats->save(6, 'Passend', ['columns' => ['manufacturersku' => ['Teilenummer'], 'quantity' => ['Menge'], 'recommended' => ['Empfohlen'], 'fits' => ['Passend für']]] + $rule);
$formats->review($synthFits);
$synthMatrix = $formats->save(6, 'Matrix', ['devices' => 'matrix', 'columns' => ['manufacturersku' => ['Teilenummer']]] + $rule);
$formats->review($synthMatrix);
$synthJob = $source->create('Synth-F', 6);
$synthFile = static function (string $name) use ($db, $source, $synthJob, $work): int {
	$pdf = file_get_contents($work . '/synth-f/' . $name);
	$db->query('INSERT IGNORE INTO librarycontent (clientid, sha256, size, contenttype, created) VALUES (7, ?, ?, ?, NOW())', [hash('sha256', $pdf), strlen($pdf), 'application/pdf']);
	$path = DEEC_Storage::library(7, hash('sha256', $pdf));
	if (!is_dir(dirname(BASE_PATH . '/' . $path))) mkdir(dirname(BASE_PATH . '/' . $path), 0770, true);
	file_put_contents(BASE_PATH . '/' . $path, $pdf);
	$db->insert('librarydocument', ['clientid' => 7, 'title' => $name, 'created' => '2026-01-01 10:00:00', 'createdby' => 71]);
	$db->insert('libraryversion', ['clientid' => 7, 'knowledgeid' => (int)$db->lastInsertId(), 'filename' => $name, 'contenttype' => 'application/pdf', 'size' => strlen($pdf), 'sha256' => hash('sha256', $pdf), 'status' => 'ok',
		'created' => '2026-01-01 10:00:00', 'createdby' => 71, 'modified' => '2026-01-01 10:00:00', 'modifiedby' => 71]);
	return $source->capture($synthJob, (int)$db->lastInsertId());
};
$fitsFile = $synthFile($synth['fits']['file']);
$matrixFile = $synthFile($synth['matrix']['file']);
$run = (new Items_Service_SourceWorker($db))->run(60);
check($run['done'] === 2, 'The worker read the third maker: ' . json_encode($run));
$got = static fn(array $preview): array => array_map(static fn(array $row): array => [$numbers[$row['itemid']], $row['device']['id'], $row['quantity']], $preview['relations']);
$sorted = static function (array $rows): array { sort($rows); return $rows; };
$heldBy = static fn(array $preview): array => array_map(static fn(array $row): array => [$row['identifier'], $row['fits'] ?? null, $row['reason']], $preview['held']);
// (a) the column "Passend für": each device of a cell as written, FH-99 with no item, FH-06 of two items, a part without one.
$quantities = array_column($synth['fits']['parts'], 'quantity', 'part');
$want = [];
foreach ($synth['fits']['pairs'] as $part => $devices) foreach ($devices as $name) $want[] = [$part, $ids[$name], $quantities[$part]];
$fitsPreview = $service->preview($fitsFile, $synthFits, '', $words);
check($sorted($got($fitsPreview)) === $sorted($want) && array_sum(array_map('count', $synth['fits']['pairs'])) === 7, 'Third maker, parts per device: ' . json_encode($got($fitsPreview)));
check($heldBy($fitsPreview) === [['E-3001', 'FH-99', 'device_missing'], ['E-6001', 'FH-06', 'device_ambiguous'], ['E-8001', null, 'fits_empty']]
	&& array_keys($synth['fits']['held']) === ['E-3001', 'E-6001'] && $synth['fits']['held']['E-3001'] === ['FH-99' => 'unknown'] && $synth['fits']['held']['E-6001'] === ['FH-06' => 'ambiguous'],
	'Third maker, held per device: ' . json_encode($heldBy($fitsPreview)));
check(array_column(array_filter($fitsPreview['relations'], static fn(array $row): bool => $row['itemid'] === 30), 'recommended') === [true, true, true], 'The recommendation of a part for each of its devices');
// (b) the matrix: heads as devices, F-H 12 written otherwise, Bemerkung not read, "?" held back for its device only.
$want = [];
foreach ($synth['matrix']['pairs'] as $part => $devices) foreach ($devices as $name => $quantity) $want[] = [$part, $ids[$name], $quantity];
$matrixPreview = $service->preview($matrixFile, $synthMatrix, '', $words);
check($sorted($got($matrixPreview)) === $sorted($want) && $heldBy($matrixPreview) === [['E-3001', 'F-H 12', 'unclear']] && $synth['matrix']['held'] === ['E-3001' => ['F-H 12' => '?']]
	&& $matrixPreview['unread'] === ['Beschreibung', 'Bemerkung'] && in_array('Bemerkung', $synth['matrix']['nodevice'], true) && $matrixPreview['summary']['devices'] === 3,
	'Third maker, the matrix: ' . json_encode([$got($matrixPreview), $heldBy($matrixPreview), $matrixPreview['unread']]));

// The file of a case of manufacturer 3 is not read by another manufacturer's rule.
$foreign = $formats->save(4, 'Ersatzteile', $rule);
$formats->review($foreign);
check(fails(static fn() => $service->preview($file, $foreign, 'OT-1', $words)) === 'ITEMS_SOURCE_RULE_MANUFACTURER', 'A rule of another manufacturer');
echo "PASS: $checks checks\n";
