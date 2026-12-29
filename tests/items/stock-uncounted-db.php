<?php

// Run with: python3 tests/items/stock-uncounted-db.py (isolated MariaDB and installation folder only).
// Stock bookings from before the stock was kept (VM-33): itemstock exists since 1.1.5, created empty, and every booking since
// writes its stock row at or after its own creation time. A booking created before the first stock row of its tenant, of a
// tenant without stock rows or without a creation time never changed the stock: it is neither taken back nor changed in its
// stock, even where the stock would allow it. A change that leaves the stock as it is stays possible; later bookings work as
// before; the stock rows of another tenant move no boundary.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$work = $argv[1] ?? '';
if (!preg_match('#^/tmp/dewawi-stock-uncounted-db-[a-zA-Z0-9_]+$#D', $work) || !is_dir($work)) { echo "SKIP: start the isolated database with python3 tests/items/stock-uncounted-db.py\n"; exit; }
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

$db = Zend_Db::factory('Pdo_Mysql', ['host' => 'localhost', 'unix_socket' => $work . '/mysql.sock', 'username' => 'root', 'password' => '', 'dbname' => 'stock_uncounted_test', 'charset' => 'utf8mb4']);
Zend_Db_Table::setDefaultAdapter($db);
Zend_Registry::set('Zend_Locale', new Zend_Locale('de_DE'));
$required = static function (string $table) use ($db): array {
	$values = [];
	foreach ($db->fetchAll("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'", [$table]) as $column) {
		$values[$column['COLUMN_NAME']] = str_contains($column['DATA_TYPE'], 'int') || in_array($column['DATA_TYPE'], ['decimal', 'float', 'double'], true) ? 0 : (in_array($column['DATA_TYPE'], ['date', 'datetime', 'timestamp'], true) ? '2026-01-01' : '');
	}
	return $values;
};

foreach ([7, 8] as $client) $db->insert('client', ['id' => $client, 'parentid' => 0, 'company' => 'Mandant ' . $client, 'activated' => 1] + $required('client'));
$as = static function (int $client) use ($db): void {
	Zend_Registry::set('User', ['id' => 70 + $client, 'clientid' => $client, 'admin' => 1]);
	Zend_Registry::set('Client', ['id' => $client, 'parentid' => 0, 'modules' => []]);
};
foreach ([[1, 7], [2, 8]] as [$id, $client]) {
	$db->insert('item', ['id' => $id, 'sku' => 'U-' . $id, 'title' => 'Artikel ' . $id, 'clientid' => $client, 'deleted' => 0] + $required('item'));
	$db->insert('warehouse', ['id' => $id, 'code' => 'W' . $id, 'title' => 'Lager ' . $id, 'clientid' => $client, 'activated' => 1, 'deleted' => 0] + $required('warehouse'));
}
$booking = static fn(string|null $created, float $quantity = 3, string $type = 'inflow'): array => ['id' => 0, 'itemid' => 1, 'warehouseid' => 1, 'type' => $type, 'reason' => 'receipt', 'quantity' => $quantity,
	'ledgerdate' => '2020-01-01 08:00:00', 'clientid' => 7, 'created' => $created, 'comment' => ''];
$stock = static fn(): string => (string)$db->fetchOne('SELECT quantity FROM itemstock WHERE clientid = 7 AND itemid = 1 AND warehouseid = 1');
$as(7);
$service = new Items_Service_Stock();

// A tenant without stock rows: every booking is old, also one created today; the stock row of tenant 8 counts for nothing.
$db->insert('itemstock', ['itemid' => 2, 'warehouseid' => 2, 'quantity' => 100, 'reserved' => 0, 'incoming' => 0, 'clientid' => 8, 'created' => '2019-01-01 00:00:00', 'deleted' => 0]);
check($service->isUncounted($booking(date('Y-m-d H:i:s'))) && fails(static fn() => $service->assertRevertable($booking(date('Y-m-d H:i:s')))) === 'MESSAGES_LEDGER_UNCOUNTED', 'A tenant without stock rows');

// The first stock row of tenant 7, less 60 s, is the boundary (VM-166): 61 s before it old, 60 s and 2 s before, the same
// second and later counted, without a time old.
$db->insert('itemstock', ['itemid' => 1, 'warehouseid' => 1, 'quantity' => 50, 'reserved' => 0, 'incoming' => 0, 'clientid' => 7, 'created' => '2026-06-01 10:00:00', 'deleted' => 0]);
check(array_map(static fn($created) => $service->isUncounted($booking($created)), ['2026-06-01 09:58:59', '2026-06-01 09:59:00', '2026-06-01 09:59:58', '2026-06-01 10:00:00', '2026-12-01 08:00:00', null, ''])
	=== [true, false, false, false, false, true, true], 'The boundary at the first stock row of the tenant');
$db->insert('itemstock', ['itemid' => 1, 'warehouseid' => 2, 'quantity' => 0, 'reserved' => 0, 'incoming' => 0, 'clientid' => 8, 'created' => '2026-12-31 00:00:00', 'deleted' => 0]);
check(!$service->isUncounted($booking('2026-06-01 10:00:00')), 'A stock row of another tenant moved the boundary');

// An old receipt with enough stock: neither taken back nor changed in its quantity or place; the stock stays.
$old = $booking('2020-01-01 08:00:00');
$db->beginTransaction();
foreach (['revert' => static fn() => $service->revert($old), 'assertRevertable' => static fn() => $service->assertRevertable($old), 'replace quantity' => static fn() => $service->replace($old, array_replace($old, ['quantity' => 2])),
	'replace kind' => static fn() => $service->replace($old, array_replace($old, ['type' => 'outflow'])), 'replace warehouse' => static fn() => $service->replace($old, array_replace($old, ['warehouseid' => 3]))] as $name => $step) {
	check(fails($step) === 'MESSAGES_LEDGER_UNCOUNTED' && $stock() === '50.0000', 'An old booking was taken back or changed: ' . $name);
}
// Saved unchanged in its stock (a comment), an old booking stays possible.
check(fails(static fn() => $service->replace($old, array_replace($old, ['comment' => 'geprüft']))) === 'none' && $stock() === '50.0000', 'An old booking unchanged in its stock was refused');
// A booking since the stock is kept works as before.
$new = $booking('2026-12-01 08:00:00', 5);
$service->revert($new);
check($stock() === '45.0000', 'A booking since the stock is kept was not taken back: ' . $stock());
$service->replace($new, array_replace($new, ['quantity' => 2]));
check($stock() === '42.0000', 'A booking since the stock is kept was not changed: ' . $stock());
$db->rollBack();

// The first request of a new tenant (VM-166): several bookings built with one creation time before their stock rows are
// written, across a second boundary; each is counted and can be taken back.
$db->insert('client', ['id' => 9, 'parentid' => 0, 'company' => 'Mandant 9', 'activated' => 1] + $required('client'));
$db->insert('warehouse', ['id' => 9, 'code' => 'W9', 'title' => 'Lager 9', 'clientid' => 9, 'activated' => 1, 'deleted' => 0] + $required('warehouse'));
foreach ([9, 10] as $id) $db->insert('item', ['id' => $id, 'sku' => 'U-' . $id, 'title' => 'Artikel ' . $id, 'clientid' => 9, 'deleted' => 0] + $required('item'));
$as(9);
$service = new Items_Service_Stock();
$built = date('Y-m-d H:i:s', time() - 2);
$first = array_map(static fn(int $id): array => ['id' => 0, 'itemid' => $id, 'warehouseid' => 9, 'type' => 'inflow', 'reason' => 'receipt', 'quantity' => 4,
	'ledgerdate' => $built, 'clientid' => 9, 'created' => $built, 'comment' => ''], [9, 10]);
check($service->isUncounted($first[0]), 'A tenant without stock rows counted a booking');
foreach ($first as $row) $service->apply($row);
check(array_map(static fn(array $row): bool => $service->isUncounted($row), $first) === [false, false], 'A booking of the first request counts as old');
foreach ($first as $row) $service->revert($row);
check($db->fetchCol('SELECT quantity FROM itemstock WHERE clientid = 9 ORDER BY itemid') === ['0.0000', '0.0000'], 'The first bookings were not taken back');

// Every text in both languages.
foreach (['de_DE', 'en_US'] as $language) {
	$texts = require $root . '/languages/' . $language . '/default/messages.php';
	check(isset($texts['MESSAGES_LEDGER_UNCOUNTED']) && !str_contains($texts['MESSAGES_LEDGER_UNCOUNTED'], 'itemstock'), 'Text missing or technical in ' . $language);
}

echo 'PASS: ' . $checks . " stock booking checks before and since the stock was kept (boundary, tenant, first request, take-back, change, texts)\n";
