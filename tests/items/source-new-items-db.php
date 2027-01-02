<?php

// Run with: python3 tests/items/source-new-items-db.py (isolated MariaDB and installation folder only).
// New items proposed from rows of a read manufacturer document without an item (Items_Service_SourceNewItems): the item
// number of the row or, by choice, its manufacturer number; numbers, former numbers and GTINs of other items held back;
// rows of one number with other values held back; the preview without writes; the creation through the item import with
// the chosen category and tax rate, status in development, no shop release, the manufacturer of the rule and the records
// of the fields taken; the models of an attribute rule (P-C) with item numbers from series and model by choice and numbers entered; the fingerprint, the required choices, rights and tenants. The rows are given as the reading of
// Items_Service_SourceItems::newRows() would return them.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$work = $argv[1] ?? '';
if (!preg_match('#^/tmp/dewawi-source-new-items-db-[a-zA-Z0-9_]+$#D', $work) || !is_dir($work)) { echo "SKIP: start the isolated database with python3 tests/items/source-new-items-db.py\n"; exit; }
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
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });

$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) { fwrite(STDERR, "FAIL: $message\n"); exit(1); } }
function fails(callable $run): string { try { $run(); return 'none'; } catch (Throwable $e) { return $e->getMessage(); } }

$db = Zend_Db::factory('Pdo_Mysql', ['host' => 'localhost', 'unix_socket' => $work . '/mysql.sock', 'username' => 'root', 'password' => '', 'dbname' => 'source_new_items_test', 'charset' => 'utf8mb4']);
Zend_Db_Table::setDefaultAdapter($db);
Zend_Registry::set('Zend_Locale', new Zend_Locale('de_DE'));
$required = static function (string $table) use ($db): array {
	$values = [];
	foreach ($db->fetchAll("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'", [$table]) as $column) {
		$values[$column['COLUMN_NAME']] = str_contains($column['DATA_TYPE'], 'int') || in_array($column['DATA_TYPE'], ['decimal', 'float', 'double'], true) ? 0 : (in_array($column['DATA_TYPE'], ['date', 'datetime', 'timestamp'], true) ? '2026-01-01' : '');
	}
	return $values;
};

// Tenant 7 with 71 (items to add and edit), 73 (items only to edit) and 77 (items only to view); tenant 8 with 81.
foreach ([7, 8] as $client) $db->insert('client', ['id' => $client, 'parentid' => 0, 'company' => 'Mandant ' . $client, 'activated' => 1] + $required('client'));
foreach ([71 => [7, ['view', 'add', 'edit']], 73 => [7, ['view', 'edit']], 77 => [7, ['view']], 81 => [8, ['view', 'add', 'edit']]] as $id => [$client, $rights]) {
	$db->insert('user', ['id' => $id, 'name' => 'Konto ' . $id, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0] + $required('user'));
	$db->insert('permission', ['userid' => $id, 'clientid' => $client, 'deleted' => 0, 'items' => json_encode(['item' => $rights])]);
}
$as = static function (int $user) use ($db): void {
	$client = (int)$db->fetchOne('SELECT clientid FROM user WHERE id = ?', [$user]);
	Zend_Registry::set('User', ['id' => $user, 'clientid' => $client, 'admin' => 0]);
	Zend_Registry::set('Client', ['id' => $client, 'parentid' => 0, 'modules' => []]);
};
foreach ([[3, 7], [5, 8]] as [$id, $client]) $db->insert('manufacturer', ['id' => $id, 'name' => 'Hersteller ' . $id, 'clientid' => $client, 'deleted' => 0] + $required('manufacturer'));
// Item category 30 (active), 31 (inactive), series 32, technical groups 33 (active) and 34 (inactive), the foreign category 40
// and technical group 41; tax rates 5 and 6, the foreign 9.
foreach ([[30, 'item', 1, 7], [31, 'item', 0, 7], [32, 'series', 1, 7], [33, 'technical', 1, 7], [34, 'technical', 0, 7], [40, 'item', 1, 8], [41, 'technical', 1, 8]] as [$id, $type, $active, $client]) {
	$db->insert('category', ['id' => $id, 'parentid' => 0, 'type' => $type, 'title' => 'Kategorie ' . $id, 'activated' => $active, 'ordering' => $id, 'shopid' => 0, 'clientid' => $client, 'deleted' => 0] + $required('category'));
}
foreach ([[5, 19, 7, 1], [6, 7, 7, 2], [9, 19, 8, 1]] as [$id, $rate, $client, $order]) $db->insert('taxrate', ['id' => $id, 'name' => 'MwSt.', 'rate' => $rate, 'ordering' => $order, 'clientid' => $client, 'deleted' => 0] + $required('taxrate'));
$item = static function (int $id, string $sku, array $values = [], int $client = 7) use ($db, $required): void {
	$db->insert('item', $values + ['id' => $id, 'clientid' => $client, 'sku' => $sku, 'title' => 'Artikel ' . $id, 'manufacturerid' => 3, 'currency' => 'EUR', 'deleted' => 0] + $required('item'));
};
$item(1, 'A-1', ['manufacturersku' => 'MX-1']);
$item(2, 'A-2', ['gtin' => '04006381333931']);
$item(3, 'A-3');
$item(4, 'MX-77', [], 8);
$db->insert('itemalias', ['clientid' => 7, 'itemid' => 3, 'type' => 'sku', 'value' => 'OLD-3', 'created' => '2026-01-01 10:00:00']);
// The job and read file of tenant 7 the records of the fields taken refer to.
$db->query('INSERT INTO librarycontent (clientid, sha256, size, contenttype, created) VALUES (7, ?, 1, ?, NOW())', [str_repeat('a', 64), 'application/pdf']);
$db->insert('librarydocument', ['clientid' => 7, 'title' => 'Ricambi', 'created' => '2026-01-01 10:00:00', 'createdby' => 71] + $required('librarydocument'));
$db->insert('libraryversion', ['clientid' => 7, 'knowledgeid' => (int)$db->lastInsertId(), 'filename' => 'ricambi.pdf', 'contenttype' => 'application/pdf', 'size' => 1, 'sha256' => str_repeat('a', 64), 'status' => 'ok',
	'created' => '2026-01-01 10:00:00', 'createdby' => 71, 'modified' => '2026-01-01 10:00:00', 'modifiedby' => 71] + $required('libraryversion'));
$version = (int)$db->lastInsertId();
$db->insert('sourcejob', ['clientid' => 7, 'title' => 'Ricambi', 'manufacturerid' => 3, 'created' => '2026-01-01 10:00:00', 'createdby' => 71, 'modified' => '2026-01-01 10:00:00', 'modifiedby' => 71]);
$job = (int)$db->lastInsertId();
$db->insert('sourcejobfile', ['clientid' => 7, 'jobid' => $job, 'sourceclientid' => 7, 'versionid' => $version, 'sha256' => str_repeat('a', 64), 'kind' => 'pdf', 'state' => 'done', 'created' => '2026-01-01 10:00:00', 'createdby' => 71, 'modified' => '2026-01-01 10:00:00']);
$file = (int)$db->lastInsertId();

// The rows without an item as the reading gives them; $context changes when the document or rule changes.
$new = [
	['line' => 2, 'page' => 1, 'sku' => 'N-10', 'manufacturersku' => 'MX-10', 'gtin' => '', 'values' => ['title' => 'Kühler 10', 'weight' => '9.5000', 'length' => '120.5000']],
	['line' => 3, 'page' => 1, 'sku' => '', 'manufacturersku' => 'MX-11', 'gtin' => '', 'values' => ['title' => 'Kühler 11']],
	['line' => 4, 'page' => 1, 'sku' => 'N-12', 'manufacturersku' => '', 'gtin' => '', 'values' => ['description' => 'Ohne Titel']],
	['line' => 5, 'page' => 2, 'sku' => 'a-3', 'manufacturersku' => 'MX-13', 'gtin' => '', 'values' => ['title' => 'Nummer vergeben']],
	['line' => 6, 'page' => 2, 'sku' => 'old-3', 'manufacturersku' => '', 'gtin' => '', 'values' => ['title' => 'Alte Nummer']],
	['line' => 7, 'page' => 2, 'sku' => 'N-15', 'manufacturersku' => '', 'gtin' => '4006381333931', 'values' => ['title' => 'GTIN vergeben', 'gtin' => '4006381333931']],
	['line' => 8, 'page' => 2, 'sku' => 'N-16', 'manufacturersku' => 'MX-16', 'gtin' => '', 'values' => ['title' => 'Doppelt']],
	['line' => 9, 'page' => 3, 'sku' => 'N-16', 'manufacturersku' => 'MX-16', 'gtin' => '', 'values' => ['title' => 'Doppelt']],
	['line' => 10, 'page' => 3, 'sku' => 'N-17', 'manufacturersku' => '', 'gtin' => '', 'values' => ['title' => 'Abweichend A']],
	['line' => 11, 'page' => 3, 'sku' => 'n-17', 'manufacturersku' => '', 'gtin' => '', 'values' => ['title' => 'Abweichend B']],
	['line' => 12, 'page' => 3, 'sku' => '', 'manufacturersku' => 'A-2', 'gtin' => '', 'values' => ['title' => 'Herstellernummer vergeben']],
	['line' => 13, 'page' => 3, 'sku' => '', 'manufacturersku' => 'MX-77', 'gtin' => '', 'values' => ['title' => 'Nummer nur im fremden Mandanten']],
];
$context = ['file' => $file];
$reader = static function (int $fileId, int $formatId, bool $lock) use (&$new, &$context, $job, $file): array {
	check($fileId === $file && $formatId === 4, 'The reading is asked for the given file and rule');
	return ['new' => $new, 'manufacturerid' => 3, 'document' => ['jobid' => $job, 'fileid' => $file], 'context' => $context];
};
$rows = static fn(): array => $db->fetchAll('SELECT * FROM item ORDER BY id');
$records = static fn(): array => $db->fetchAll('SELECT itemid, field, value, page, createdby FROM sourcejobvalue ORDER BY id');
$before = $rows();

// --- Rights: proposals need the rights to add and to edit items ---------------------------------------------------------
foreach ([73, 77] as $user) {
	$as($user);
	check(fails(static fn() => (new Items_Service_SourceNewItems($reader))->preview($file, 4, false)) === 'MESSAGES_ACCESS_DENIED', 'Proposals without the right to add items, user ' . $user);
	check(fails(static fn() => (new Items_Service_SourceNewItems($reader))->create($file, 4, ['catid' => 30, 'taxid' => 5, 'take' => [2]], str_repeat('0', 64))) === 'MESSAGES_ACCESS_DENIED', 'Creating without the right to add items, user ' . $user);
}
$as(71);
$service = new Items_Service_SourceNewItems($reader);

// --- The preview: own number or nothing; numbers, former numbers and GTINs in use held; rows of one number counted once --
$preview = $service->preview($file, 4, false);
$reasons = array_column($preview['held'], 'reason', 'line');
check(array_column($preview['proposals'], 'sku') === ['N-10', 'N-16'] && $preview['proposals'][1]['duplicates'] === [9], 'The proposals ' . json_encode($preview['proposals']));
check($preview['proposals'][0]['fields'] === ['length' => '120.5000', 'manufacturersku' => 'MX-10', 'title' => 'Kühler 10', 'weight' => '9.5000'], 'The fields of a proposal ' . json_encode($preview['proposals'][0]));
check($reasons === [3 => 'nosku', 4 => 'title', 5 => 'sku_taken', 6 => 'sku_taken', 7 => 'gtin_taken', 10 => 'duplicate_identity', 11 => 'duplicate_identity', 12 => 'nosku', 13 => 'nosku'], 'The rows held back ' . json_encode($reasons));
$held = array_column($preview['held'], null, 'line');
check($held[5]['items'] === [['id' => 3, 'sku' => 'A-3']] && $held[6]['items'] === [['id' => 3, 'sku' => 'A-3']] && $held[7]['items'] === [['id' => 2, 'sku' => 'A-2']] && $held[10]['lines'] === [11], 'The items and lines named with a held row ' . json_encode($held));
check($preview['choice'] === true && $preview['usemanufacturersku'] === false && $preview['summary'] === ['rows' => 12, 'proposals' => 2, 'held' => 9, 'nosku' => 3, 'title' => 1, 'unclear' => 0, 'value' => 0, 'sku_taken' => 2, 'gtin_taken' => 1, 'duplicate_identity' => 2], 'The summary ' . json_encode($preview['summary']));
check($preview['categories'] === ['30' => 'Kategorie 30'] && $preview['techgroups'] === [33 => 'Kategorie 33'] && array_keys($preview['taxrates']) === [5, 6] && $preview['taxrates'][5] === 'MwSt. (19 %)', 'Only the active item categories, technical groups and the tax rates of the tenant ' . json_encode([$preview['categories'], $preview['techgroups'], $preview['taxrates']]));
check($rows() === $before && $records() === [], 'The preview wrote data');

// The manufacturer number as item number by choice: free numbers are proposed, a number in use is held back, never made unique.
$chosen = $service->preview($file, 4, true);
$reasons = array_column($chosen['held'], 'reason', 'line');
check(array_column($chosen['proposals'], 'sku') === ['N-10', 'MX-11', 'N-16', 'MX-77'] && $reasons[12] === 'sku_taken' && $chosen['held'][array_search(12, array_column($chosen['held'], 'line'), true)]['items'] === [['id' => 2, 'sku' => 'A-2']]
	&& !isset($reasons[3]) && !isset($reasons[13]) && $chosen['fingerprint'] !== $preview['fingerprint'], 'Manufacturer numbers as item numbers ' . json_encode($chosen));
check($chosen['proposals'][1]['fields'] === ['manufacturersku' => 'MX-11', 'title' => 'Kühler 11'], 'The manufacturer number stays the manufacturer number ' . json_encode($chosen['proposals'][1]));

// --- Creating: category and tax rate required, the fingerprint must still match, only the lines taken ----------------------
foreach ([[[], 'ITEMS_SOURCE_NEW_REQUIRED'], [['catid' => 30], 'ITEMS_SOURCE_NEW_REQUIRED'], [['catid' => 31, 'taxid' => 5], 'ITEMS_SOURCE_NEW_REQUIRED'], [['catid' => 32, 'taxid' => 5], 'ITEMS_SOURCE_NEW_REQUIRED'],
	[['catid' => 40, 'taxid' => 5], 'ITEMS_SOURCE_NEW_REQUIRED'], [['catid' => 30, 'taxid' => 9], 'ITEMS_SOURCE_NEW_REQUIRED'], [['catid' => '3x', 'taxid' => 5], 'ITEMS_SOURCE_NEW_REQUIRED'], [['catid' => 30, 'taxid' => 5, 'take' => []], 'ITEMS_SOURCE_NOTHING'],
	[['catid' => 30, 'taxid' => 5, 'take' => [3, 4]], 'ITEMS_SOURCE_NOTHING'], [['catid' => 30, 'taxid' => 5, 'techgroupid' => 34, 'take' => [2]], 'ITEMS_SOURCE_NEW_REQUIRED'],
	[['catid' => 30, 'taxid' => 5, 'techgroupid' => 41, 'take' => [2]], 'ITEMS_SOURCE_NEW_REQUIRED'], [['catid' => 30, 'taxid' => 5, 'techgroupid' => 30, 'take' => [2]], 'ITEMS_SOURCE_NEW_REQUIRED'],
	[['catid' => 30, 'taxid' => 5, 'techgroupid' => 'x', 'take' => [2]], 'ITEMS_SOURCE_NEW_REQUIRED'], [['catid' => 30, 'taxid' => 5, 'techgroupid' => ['33'], 'take' => [2]], 'ITEMS_SOURCE_NEW_REQUIRED']] as [$choice, $message]) {
	check(fails(static fn() => $service->create($file, 4, $choice, $preview['fingerprint'])) === $message, 'Refused choice ' . json_encode($choice));
}
check(fails(static fn() => $service->create($file, 4, ['catid' => 30, 'taxid' => 5, 'take' => [2], 'usemanufacturersku' => '1'], $preview['fingerprint'])) === 'ITEMS_EXCEL_CHANGED', 'Another choice than previewed');
// A number taken after the preview changes the plan: nothing is created.
$item(20, 'N-10');
check(fails(static fn() => $service->create($file, 4, ['catid' => 30, 'taxid' => 5, 'take' => [2, 8]], $preview['fingerprint'])) === 'ITEMS_EXCEL_CHANGED', 'A number taken since the preview');
$db->delete('item', 'id = 20');
$context = ['file' => $file, 'rule' => 2];
check(fails(static fn() => $service->create($file, 4, ['catid' => 30, 'taxid' => 5, 'take' => [2, 8]], $preview['fingerprint'])) === 'ITEMS_EXCEL_CHANGED', 'Another reading since the preview');
$context = ['file' => $file];
check($rows() === $before && $records() === [], 'A refused creation wrote data');

$preview = $service->preview($file, 4, true);
$result = $service->create($file, 4, ['catid' => '30', 'taxid' => '6', 'take' => ['2', '3', '13'], 'usemanufacturersku' => '1'], $preview['fingerprint']);
check(array_diff_key($result, ['log' => true]) === ['created' => 3, 'skipped' => 1, 'held' => 7], 'The creation result ' . json_encode($result));
$created = $db->fetchAll("SELECT id, sku, title, manufacturerid, manufacturersku, catid, taxid, techgroupid, lifecycle, shopenabled, shopid, weight, length FROM item WHERE sku IN ('N-10', 'MX-11', 'MX-77') AND clientid = 7 ORDER BY sku");
$bySku = array_column($created, null, 'sku');
check(count($created) === 3 && !$db->fetchOne("SELECT COUNT(*) FROM item WHERE sku = 'N-16'"), 'Only the lines taken were created ' . json_encode($created));
// B2: one entry of the product import log names exactly the items created.
$ids = array_column($created, 'id');
sort($ids);
$logged = static fn(?int $log, int $of): ?array => ($row = $db->fetchRow('SELECT format, areas, counts, sha256, clientid FROM productimportlog WHERE id = ?', [(int)$log]))
	&& $row['clientid'] === '7' && $row['sha256'] === $db->fetchOne('SELECT sha256 FROM sourcejobfile WHERE id = ?', [$of])
	? [$row['format'], $row['areas'], $row['counts'], $db->fetchCol('SELECT itemid FROM productimportitem WHERE clientid = 7 AND logid = ? ORDER BY itemid', [(int)$log])] : null;
$entries = static fn(): int => (int)$db->fetchOne('SELECT COUNT(*) FROM productimportlog');
check($logged($result['log'], $file) === ['source', 'item', '{"newItems":3}', $ids] && $entries() === 1, 'The new items are logged: ' . json_encode($logged($result['log'], $file)));
foreach ($created as $row) check($row['manufacturerid'] === '3' && $row['catid'] === '30' && $row['taxid'] === '6' && $row['lifecycle'] === 'in_development' && $row['shopenabled'] === '0' && $row['shopid'] === '0' && $row['techgroupid'] === null, 'The defaults of a new item ' . json_encode($row));
check($bySku['N-10']['title'] === 'Kühler 10' && $bySku['N-10']['manufacturersku'] === 'MX-10' && (float)$bySku['N-10']['weight'] === 9.5 && (float)$bySku['N-10']['length'] === 120.5 && $bySku['MX-11']['manufacturersku'] === 'MX-11', 'The fields of the new items ' . json_encode($bySku));
check((int)$db->fetchOne('SELECT COUNT(*) FROM itemstock') === 0 && (int)$db->fetchOne('SELECT COUNT(*) FROM itemsupplier') === 0 && (int)$db->fetchOne('SELECT COUNT(*) FROM itemlifecyclelog WHERE previous IS NOT NULL AND previous <> \'\'') === 0, 'Stock, suppliers or status history were touched');
$recorded = array_map(static fn(array $row) => [$row['itemid'], $row['field'], $row['value'], $row['page'], $row['createdby']], $records());
$id = static fn(string $sku): string => (string)$bySku[$sku]['id'];
check($recorded === [[$id('N-10'), 'length', '120.5000', '1', '71'], [$id('N-10'), 'manufacturersku', 'MX-10', '1', '71'], [$id('N-10'), 'title', 'Kühler 10', '1', '71'], [$id('N-10'), 'weight', '9.5000', '1', '71'],
	[$id('MX-11'), 'manufacturersku', 'MX-11', '1', '71'], [$id('MX-11'), 'title', 'Kühler 11', '1', '71'], [$id('MX-77'), 'manufacturersku', 'MX-77', '3', '71'], [$id('MX-77'), 'title', 'Nummer nur im fremden Mandanten', '3', '71']], 'The records of the fields taken ' . json_encode($recorded));
check(array_filter($rows(), static fn(array $row) => (int)$row['id'] <= 4) === $before, 'Existing items changed');
// Created items now have a number: the same rows propose nothing again.
$again = $service->preview($file, 4, true);
check(array_column($again['proposals'], 'sku') === ['N-16'] && array_column(array_filter($again['held'], static fn(array $row) => $row['reason'] === 'sku_taken'), 'line') === [2, 3, 5, 6, 12, 13], 'Proposals after the creation ' . json_encode($again));
// A further run with a technical group: only its items get the group, so their data sheet values can be taken over. The group
// must stick on every new item, else nothing is created (VM-147): first an item that refuses it, then one created with it
// already (the update then changes no row, and the takeover still counts).
$take = ['catid' => 30, 'taxid' => 5, 'techgroupid' => '33', 'take' => [$again['proposals'][0]['line']], 'usemanufacturersku' => '1'];
$db->query("CREATE TRIGGER vm147_keep BEFORE UPDATE ON item FOR EACH ROW SET NEW.techgroupid = IF(OLD.sku = 'N-16', OLD.techgroupid, NEW.techgroupid)");
check(fails(static fn() => $service->create($file, 4, $take, $again['fingerprint'])) === 'The technical group was not set on all new items'
	&& $db->fetchOne("SELECT COUNT(*) FROM item WHERE sku = 'N-16'") === '0', 'A takeover whose technical group did not stick was kept');
$db->query('DROP TRIGGER vm147_keep');
$db->query("CREATE TRIGGER vm147_set BEFORE INSERT ON item FOR EACH ROW SET NEW.techgroupid = IF(NEW.sku = 'N-16', 33, NEW.techgroupid)");
$grouped = $service->create($file, 4, ['catid' => 30, 'taxid' => 5, 'techgroupid' => '33', 'take' => [$again['proposals'][0]['line']], 'usemanufacturersku' => '1'], $again['fingerprint']);
check($grouped['created'] === 1 && $db->fetchPairs("SELECT sku, techgroupid FROM item WHERE clientid = 7 AND id > 4 ORDER BY sku") === ['MX-11' => null, 'MX-77' => null, 'N-10' => null, 'N-16' => '33'], 'The technical group of the items of a run '
	. json_encode($db->fetchPairs('SELECT sku, techgroupid FROM item WHERE clientid = 7 AND id > 4')));
$db->query('DROP TRIGGER vm147_set');

// --- Models of an attribute rule (P-C): numbered by item or manufacturer number, titled with the series; sizes held ----
// The model numbers without an item as Items_Service_SourceAttributeImport::newModels() gives them for rule 6 of series 32.
$models = [
	['page' => 4, 'cell' => 't1.h.c2', 'identifier' => 'KV-20', 'table' => 1, 'field' => 'sku'],
	['page' => 4, 'cell' => 't1.h.c3', 'identifier' => 'MXK-21', 'table' => 1, 'field' => 'manufacturersku'],
	['page' => 4, 'cell' => 't1.h.c4', 'identifier' => '25', 'table' => 1, 'field' => 'model'],
	['page' => 5, 'cell' => 't2.r0.c1', 'identifier' => 'n-16', 'table' => 2, 'field' => 'sku'],
	['page' => 5, 'cell' => 't2.r0.c2', 'identifier' => 'A-1', 'table' => 2, 'field' => 'sku'],
];
$modelContext = ['rule' => 6];
$maker = 3;
$series = 32;
$modelReader = static function (int $fileId, int $formatId, bool $lock) use (&$models, &$modelContext, &$maker, &$series, $job, $file): array {
	check($fileId === $file && $formatId === 6, 'The models are asked for the given file and attribute rule');
	return ['new' => $models, 'manufacturerid' => $maker, 'series' => $series, 'document' => ['jobid' => $job, 'fileid' => $file], 'context' => $modelContext];
};
$as(71);
$service = new Items_Service_SourceNewItems($reader, $modelReader);
$itemsBefore = $rows();
$recordsBefore = count($records());
$only = $service->preview($file, null, false, 6);
$heldModels = array_map(static fn(array $row) => [$row['model'], $row['identifier'], $row['reason'], $row['cell']], $only['held']);
check(count($only['proposals']) === 1 && $only['proposals'][0]['sku'] === 'KV-20' && $only['proposals'][0]['model'] === 1 && $only['proposals'][0]['cell'] === 't1.h.c2' && $only['proposals'][0]['page'] === 4
	&& $only['proposals'][0]['fields'] === ['title' => 'Kategorie 32 KV-20'] && $only['proposals'][0]['seriesid'] === 32 && $only['proposals'][0]['manufacturerid'] === 3 && $only['modelrule'] === 6, 'The model proposals ' . json_encode($only['proposals']));
check($heldModels === [[2, 'MXK-21', 'nosku', 't1.h.c3'], [3, '25', 'nosku', 't1.h.c4'], [4, 'n-16', 'sku_taken', 't2.r0.c1'], [5, 'A-1', 'sku_taken', 't2.r0.c2']] && $only['choice'] === true && $only['summary']['rows'] === 5, 'The models held back ' . json_encode($only['held']));
// By choice the manufacturer number becomes the item number; a size or model name never does.
$chosen = $service->preview($file, null, true, 6);
check(array_column($chosen['proposals'], 'sku') === ['KV-20', 'MXK-21'] && $chosen['proposals'][1]['fields'] === ['manufacturersku' => 'MXK-21', 'title' => 'Kategorie 32 MXK-21']
	&& in_array([3, '25', 'nosku'], array_map(static fn(array $row) => [$row['model'], $row['identifier'], $row['reason']], $chosen['held']), true), 'Models with the manufacturer number as item number ' . json_encode($chosen));
// With the rows of the item rule: rows first, a number both name is proposed by its row only.
$both = $service->preview($file, 4, true, 6);
check(array_column($both['proposals'], 'sku') === ['KV-20', 'MXK-21'] && !in_array('n-16', array_column($both['held'], 'identifier'), true) && $both['fingerprint'] !== $chosen['fingerprint'], 'Rows and models together ' . json_encode($both));
$models[] = ['page' => 6, 'cell' => 't3.h.c1', 'identifier' => 'MX-10', 'table' => 3, 'field' => 'manufacturersku'];
$named = static fn(array $preview): array => array_merge(array_column($preview['proposals'], 'sku'), array_column($preview['held'], 'identifier'));
check(!in_array('MX-10', $named($service->preview($file, 4, true, 6)), true) && in_array('MX-10', $named($service->preview($file, null, true, 6)), true), 'A manufacturer number a row names is left to the row');
array_pop($models);
check(fails(static function () use ($reader, $modelReader, &$series, $file) { $series = 99; try { (new Items_Service_SourceNewItems($reader, $modelReader))->preview($file, null, true, 6); } finally { $series = 32; } }) === 'ITEMS_SOURCE_RULE_SERIES_MISSING', 'A series that no longer exists');
check($rows() === $itemsBefore && count($records()) === $recordsBefore, 'The model preview wrote data');

// Creating models: only numbers of the reading under the lock, with the same reading and rule as previewed.
$take = ['catid' => 30, 'taxid' => 5, 'models' => [1, 2], 'usemanufacturersku' => '1'];
check(fails(static fn() => $service->create($file, null, ['models' => [9]] + $take, $chosen['fingerprint'], 6)) === 'ITEMS_SOURCE_NOTHING', 'A model number that is not proposed');
check(fails(static fn() => $service->create($file, null, ['models' => [3]] + $take, $chosen['fingerprint'], 6)) === 'ITEMS_SOURCE_NOTHING', 'A size without item number is never created');
check(fails(static fn() => $service->create($file, null, $take, $chosen['fingerprint'])) === 'ITEMS_EXCEL_CHANGED' && fails(static fn() => $service->create($file, 4, $take, $chosen['fingerprint'])) === 'ITEMS_EXCEL_CHANGED', 'Models without their attribute rule');
$models[0]['identifier'] = 'KV-20X';
check(fails(static fn() => $service->create($file, null, $take, $chosen['fingerprint'], 6)) === 'ITEMS_EXCEL_CHANGED', 'A model number changed since the preview');
$models[0]['identifier'] = 'KV-20';
$modelContext = ['rule' => 6, 'changed' => true];
check(fails(static fn() => $service->create($file, null, $take, $chosen['fingerprint'], 6)) === 'ITEMS_EXCEL_CHANGED', 'Another reading since the preview');
$modelContext = ['rule' => 6];
// A manufacturer of another tenant is never assigned: nothing is created.
$maker = 5;
$foreignMaker = $service->preview($file, null, true, 6);
check(fails(static fn() => $service->create($file, null, $take, $foreignMaker['fingerprint'], 6)) !== 'none' && $rows() === $itemsBefore, 'A manufacturer of another tenant');
$maker = 3;
check($rows() === $itemsBefore && count($records()) === $recordsBefore, 'A refused model creation wrote data');
$result = $service->create($file, null, ['catid' => '30', 'taxid' => '5', 'models' => ['1', '2'], 'usemanufacturersku' => '1'], $chosen['fingerprint'], 6);
check(array_diff_key($result, ['log' => true]) === ['created' => 2, 'skipped' => 0, 'held' => 3], 'The model creation result ' . json_encode($result));
$made = $db->fetchAll("SELECT id, sku, title, manufacturerid, manufacturersku, seriesid, catid, taxid, lifecycle, shopenabled FROM item WHERE clientid = 7 AND sku IN ('KV-20', 'MXK-21', '25') ORDER BY sku");
check(array_map(static fn(array $row) => [$row['sku'], $row['title'], $row['manufacturerid'], $row['manufacturersku'], $row['seriesid'], $row['catid'], $row['taxid'], $row['lifecycle'], $row['shopenabled']], $made)
	=== [['KV-20', 'Kategorie 32 KV-20', '3', null, '32', '30', '5', 'in_development', '0'], ['MXK-21', 'Kategorie 32 MXK-21', '3', 'MXK-21', '32', '30', '5', 'in_development', '0']], 'The new model items ' . json_encode($made));
$ids = array_column($made, 'id');
sort($ids);
check($logged($result['log'], $file) === ['source', 'item', '{"newItems":2}', $ids], 'The new model items are logged: ' . json_encode($logged($result['log'], $file)));
check(!$db->fetchOne("SELECT COUNT(*) FROM item WHERE clientid = 7 AND (sku = '25' OR title LIKE '% 25')") && !$db->fetchOne("SELECT COUNT(*) FROM itemalias WHERE value = '25'"), 'A size became an item or an item number');
$made = array_column($made, 'id', 'sku');
check(array_map(static fn(array $row) => [$row['itemid'], $row['field'], $row['value'], $row['page']], array_slice($records(), $recordsBefore)) === [[$made['MXK-21'], 'manufacturersku', 'MXK-21', '4']], 'Only what was read is recorded for models '
	. json_encode(array_slice($records(), $recordsBefore)));
check(array_column(array_filter($service->preview($file, null, true, 6)['held'], static fn(array $row) => $row['reason'] === 'sku_taken'), 'identifier') === ['KV-20', 'MXK-21', 'n-16', 'A-1'], 'Models created propose nothing again');

// --- Item numbers from series and model name, by choice; every number can be changed before the confirmation ---------
$models = [
	['page' => 7, 'cell' => 't4.h.c1', 'identifier' => '25', 'table' => 4, 'field' => 'model'],
	['page' => 7, 'cell' => 't4.h.c2', 'identifier' => '32', 'table' => 4, 'field' => 'model'],
	['page' => 7, 'cell' => 't4.h.c3', 'identifier' => '40', 'table' => 4, 'field' => 'model'],
	// A cell of footnote stars only is no model, with or without a series.
	['page' => 7, 'cell' => 't4.h.c4', 'identifier' => '**', 'table' => 4, 'field' => 'model'],
];
$item(900, 'Kategorie 32-40');
$item(901, 'T8-ONLY', [], 8);
$itemsBefore = $rows();
$recordsBefore = count($records());
$sizes = $service->preview($file, null, true, 6);
check(!$sizes['proposals'] && array_column($sizes['held'], 'reason') === ['nosku', 'nosku', 'nosku'] && $sizes['buildable'] === true && $sizes['example'] === 'Kategorie 32-25' && $sizes['buildsku'] === false, 'Sizes without the choice stay held ' . json_encode($sizes));
$built = $service->preview($file, null, true, 6, true);
check(array_map(static fn(array $row) => [$row['key'], $row['sku'], $row['alias'], $row['fields']['title']], $built['proposals']) === [['m1', 'Kategorie 32-25', '25', 'Kategorie 32 25'], ['m2', 'Kategorie 32-32', '32', 'Kategorie 32 32']]
	&& array_map(static fn(array $row) => [$row['identifier'], $row['reason']], $built['held']) === [['Kategorie 32-40', 'sku_taken']] && $built['fingerprint'] !== $sizes['fingerprint'], 'Item numbers from series and model, a taken one held ' . json_encode($built));
$series = null;
$plain = $service->preview($file, null, true, 6, true);
// Without a series a size is proposed for a number to enter: none made up, titled and aliased by its model name (P-C c).
check(array_map(static fn(array $row) => [$row['key'], $row['sku'], $row['alias'], $row['fields'], $row['enter'] ?? false, isset($row['seriesid'])], $plain['proposals'])
	=== [['m1', '', '25', ['title' => '25'], true, false], ['m2', '', '32', ['title' => '32'], true, false], ['m3', '', '40', ['title' => '40'], true, false]]
	&& !$plain['held'] && $plain['buildable'] === false && $plain['fingerprint'] !== $built['fingerprint'], 'Without a series a size gets a number to enter ' . json_encode($plain));
$series = 32;
check($rows() === $itemsBefore && count($records()) === $recordsBefore, 'The previews wrote data');
$take = ['catid' => 30, 'taxid' => 5, 'models' => [1, 2], 'usemanufacturersku' => '1', 'buildsku' => '1'];
check(fails(static fn() => $service->create($file, null, ['buildsku' => ''] + $take, $built['fingerprint'], 6)) === 'ITEMS_EXCEL_CHANGED', 'Another choice of numbers than previewed');
// Numbers entered: refused as a whole with the rows named and the numbers kept; never made unique.
foreach ([[['m1' => 'K-32', 'm2' => 'k-32'], ['m1' => 'sku_twice', 'm2' => 'sku_twice']], [['m1' => 'Kategorie 32-32'], ['m1' => 'sku_twice', 'm2' => 'sku_twice']], [['m1' => 'A-1'], ['m1' => 'sku_taken']],
	[['m1' => 'old-3'], ['m1' => 'sku_taken']], [['m2' => 'Kategorie 32-40'], ['m2' => 'sku_taken']], [['m1' => ' '], ['m1' => 'sku_invalid']], [['m1' => "K\t25"], ['m1' => 'sku_invalid']], [['m1' => str_repeat('K', 256)], ['m1' => 'sku_invalid']]] as [$entered, $expected]) {
	$refused = $service->create($file, null, $take + ['sku' => $entered], $built['fingerprint'], 6);
	check($refused['created'] === 0 && $refused['conflicts'] === $expected && array_keys($refused['entered']) === ['m1', 'm2'] && $refused['entered']['m1'] === trim($entered['m1'] ?? 'Kategorie 32-25'), 'Numbers entered refused ' . json_encode([$entered, $refused]));
}
check($rows() === $itemsBefore && count($records()) === $recordsBefore && !$db->fetchOne("SELECT COUNT(*) FROM itemalias WHERE type = 'model'"), 'A refused confirmation wrote data');
// A number of another tenant is free here; the number entered is used, the model name stays the model name.
$result = $service->create($file, null, $take + ['sku' => ['m1' => ' K-25 ', 'm2' => 'T8-ONLY']], $built['fingerprint'], 6);
check(array_diff_key($result, ['log' => true]) === ['created' => 2, 'skipped' => 0, 'held' => 1], 'The creation with numbers entered ' . json_encode($result));
$made = $db->fetchAll("SELECT i.id, i.sku, i.title, i.seriesid, i.manufacturerid, i.manufacturersku, a.value AS alias, a.source FROM item i LEFT JOIN itemalias a ON a.clientid = i.clientid AND a.itemid = i.id AND a.type = 'model' AND a.deleted = 0 WHERE i.clientid = 7 AND i.sku IN ('K-25', 'T8-ONLY') ORDER BY i.sku");
check(array_map(static fn(array $row) => array_slice($row, 1), $made) === [['sku' => 'K-25', 'title' => 'Kategorie 32 25', 'seriesid' => '32', 'manufacturerid' => '3', 'manufacturersku' => null, 'alias' => '25', 'source' => 'ricambi.pdf'],
	['sku' => 'T8-ONLY', 'title' => 'Kategorie 32 32', 'seriesid' => '32', 'manufacturerid' => '3', 'manufacturersku' => null, 'alias' => '32', 'source' => 'ricambi.pdf']], 'The new items of sizes ' . json_encode($made));
$ids = array_column($made, 'id');
sort($ids);
check($logged($result['log'], $file) === ['source', 'item', '{"newItems":2}', $ids], 'The new items of sizes are logged: ' . json_encode($logged($result['log'], $file)));
check(count($records()) === $recordsBefore && $db->fetchOne("SELECT sku FROM item WHERE id = 901") === 'T8-ONLY' && $db->fetchOne("SELECT clientid FROM item WHERE id = 901") === '8', 'An entered number recorded, or the other tenant touched');
// The next reading finds them by their series and model name, and no number changes (ItemIdentity, as newModels() reads).
$found = (new Items_Service_ItemIdentity($db, 7))->resolve([['sku' => '', 'manufacturersku' => '', 'model' => '25', 'gtin' => ''], ['sku' => '', 'manufacturersku' => '', 'model' => '32', 'gtin' => '']], 3, '', ['series' => 32])['results'];
check(array_map(static fn(array $row) => [$row['state'], (int)($row['itemid'] ?? 0)], $found) === [['unique', (int)$made[0]['id']], ['unique', (int)$made[1]['id']]], 'The new items found by their model name ' . json_encode($found));
check($db->fetchPairs("SELECT id, sku FROM item WHERE clientid = 7 AND id IN (" . (int)$made[0]['id'] . ', ' . (int)$made[1]['id'] . ')') === [$made[0]['id'] => 'K-25', $made[1]['id'] => 'T8-ONLY'], 'A number changed');

// --- Sizes under a rule without series (P-C c): the item number is entered; a ticked row without one refuses the whole ---
$series = null;
$models = [
	['page' => 8, 'cell' => 't5.h.c1', 'identifier' => '63', 'table' => 5, 'field' => 'model'],
	['page' => 8, 'cell' => 't5.h.c2', 'identifier' => '80 **', 'table' => 5, 'field' => 'model'],
	['page' => 8, 'cell' => 't5.h.c3', 'identifier' => '100', 'table' => 5, 'field' => 'model'],
];
$itemsBefore = $rows();
$recordsBefore = count($records());
$open = $service->preview($file, null, false, 6);
check(array_column($open['proposals'], 'key') === ['m1', 'm2', 'm3'] && array_column($open['proposals'], 'sku') === ['', '', ''] && array_column(array_column($open['proposals'], 'fields'), 'title') === ['63', '80', '100'] && array_column($open['proposals'], 'alias') === ['63', '80', '100'] && !$open['held'] && $open['choice'] === false && $open['summary']['proposals'] === 3,
	'Sizes without series proposed for a number ' . json_encode($open));
$take = ['catid' => 30, 'taxid' => 5, 'models' => [1, 2]];
foreach ([[['m1' => 'N-63'], ['m2' => 'sku_missing'], ['m1' => 'N-63', 'm2' => '']], [[], ['m1' => 'sku_missing', 'm2' => 'sku_missing'], ['m1' => '', 'm2' => '']],
	[['m1' => 'N-63', 'm2' => 'n-63'], ['m1' => 'sku_twice', 'm2' => 'sku_twice'], ['m1' => 'N-63', 'm2' => 'n-63']], [['m1' => 'K-25', 'm2' => 'N-80'], ['m1' => 'sku_taken'], ['m1' => 'K-25', 'm2' => 'N-80']],
	[['m1' => "N\t63", 'm2' => 'N-80'], ['m1' => 'sku_invalid'], ['m1' => "N\t63", 'm2' => 'N-80']]] as [$entered, $expected, $kept]) {
	$refused = $service->create($file, null, $take + ['sku' => $entered], $open['fingerprint'], 6);
	check($refused['created'] === 0 && $refused['conflicts'] === $expected && $refused['entered'] === $kept, 'Numbers for sizes refused ' . json_encode([$entered, $refused]));
}
check($rows() === $itemsBefore && count($records()) === $recordsBefore, 'A refused confirmation of sizes wrote data');
$result = $service->create($file, null, $take + ['sku' => ['m1' => ' N-63 ', 'm2' => 'N-80', 'm3' => 'N-100']], $open['fingerprint'], 6);
check(array_diff_key($result, ['log' => true]) === ['created' => 2, 'skipped' => 1, 'held' => 0], 'The creation of sizes with numbers entered ' . json_encode($result));
$made = $db->fetchAll("SELECT i.id, i.sku, i.title, i.seriesid, i.manufacturerid, i.manufacturersku, i.lifecycle, i.shopenabled, a.value AS alias, a.source FROM item i LEFT JOIN itemalias a ON a.clientid = i.clientid AND a.itemid = i.id AND a.type = 'model' AND a.deleted = 0 WHERE i.clientid = 7 AND i.sku IN ('N-63', 'N-80', 'N-100') ORDER BY i.sku DESC");
check(array_map(static fn(array $row) => array_slice($row, 1), $made) === [['sku' => 'N-80', 'title' => '80', 'seriesid' => null, 'manufacturerid' => '3', 'manufacturersku' => null, 'lifecycle' => 'in_development', 'shopenabled' => '0', 'alias' => '80', 'source' => 'ricambi.pdf'],
	['sku' => 'N-63', 'title' => '63', 'seriesid' => null, 'manufacturerid' => '3', 'manufacturersku' => null, 'lifecycle' => 'in_development', 'shopenabled' => '0', 'alias' => '63', 'source' => 'ricambi.pdf']], 'The new items of sizes without series ' . json_encode($made));
check(count($records()) === $recordsBefore, 'An entered number or a made-up title recorded as read');
// The next reading finds them by their model name among the manufacturer's items, and no number changes.
$found = (new Items_Service_ItemIdentity($db, 7))->resolve([['sku' => '', 'manufacturersku' => '', 'model' => '63', 'gtin' => ''], ['sku' => '', 'manufacturersku' => '', 'model' => '80', 'gtin' => '']], 3, '', ['series' => null])['results'];
check(array_map(static fn(array $row) => [$row['state'], (int)($row['itemid'] ?? 0)], $found) === [['unique', (int)$made[1]['id']], ['unique', (int)$made[0]['id']]], 'The new items of sizes found by their model name ' . json_encode($found));
$series = 32;

// --- Another tenant: its own categories and tax rates, never tenant 7's numbers ---------------------------------------
$as(81);
$foreign = (new Items_Service_SourceNewItems($reader))->preview($file, 4, true);
check($foreign['categories'] === ['40' => 'Kategorie 40'] && $foreign['techgroups'] === [41 => 'Kategorie 41'] && array_keys($foreign['taxrates']) === [9] && in_array('sku_taken', array_column(array_filter($foreign['held'], static fn(array $row) => $row['line'] === 13), 'reason'), true)
	&& in_array('N-10', array_column($foreign['proposals'], 'sku'), true), 'Another tenant ' . json_encode($foreign));
check(fails(static fn() => (new Items_Service_SourceNewItems($reader))->create($file, 4, ['catid' => 30, 'taxid' => 5, 'take' => [2], 'usemanufacturersku' => '1'], $foreign['fingerprint'])) === 'ITEMS_SOURCE_NEW_REQUIRED', 'Another tenant cannot use the category and tax rate of tenant 7');
check(fails(static fn() => (new Items_Service_SourceNewItems($reader))->create($file, 4, ['catid' => 40, 'taxid' => 9, 'techgroupid' => 33, 'take' => [2], 'usemanufacturersku' => '1'], $foreign['fingerprint'])) === 'ITEMS_SOURCE_NEW_REQUIRED', 'Another tenant cannot use the technical group of tenant 7');

echo "PASS: {$checks} source new item proposal, model, choice, technical group, conflict, creation, record, right and tenant checks\n";
