<?php

// Run with: python3 tests/items/stock-references-db.py (isolated MariaDB only).
// Items_Service_StockPlanning::forReferences(): the stock planning of documents for the case, document and task pages.
if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if(!isset($argv[1]) || !str_starts_with($argv[1], '/tmp/dewawi-stock-references-db-')) {
	echo "SKIP: start the isolated database with python3 tests/items/stock-references-db.py\n";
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
function checkReferences(bool $condition, string $message): void
{
	global $checks;
	if(!$condition) throw new RuntimeException($message);
	$checks++;
}

$socket = $argv[1];
$bootstrap = new PDO('mysql:unix_socket=' . $socket, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$bootstrap->exec('CREATE DATABASE dewawi_stock_references_test');
$bootstrap = null;

$adapter = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '',
	'dbname' => 'dewawi_stock_references_test', 'charset' => 'utf8mb4']);
$adapter->query('CREATE TABLE item (id INT PRIMARY KEY, sku VARCHAR(100), title VARCHAR(255), clientid INT NOT NULL, deleted TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB');
$adapter->query('CREATE TABLE warehouse (id INT PRIMARY KEY, code VARCHAR(100), title VARCHAR(255), clientid INT NOT NULL, deleted TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB');
$adapter->query('CREATE TABLE itemstock (id INT AUTO_INCREMENT PRIMARY KEY, itemid INT NOT NULL, warehouseid INT NOT NULL, quantity DECIMAL(12,4), reserved DECIMAL(12,4), incoming DECIMAL(12,4), clientid INT NOT NULL, deleted TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB');
$adapter->query('CREATE TABLE stockplanning (id INT PRIMARY KEY, type VARCHAR(20), itemid INT NOT NULL, warehouseid INT NOT NULL, quantity DECIMAL(12,4), fulfilled DECIMAL(12,4), planningdate DATE, dateconfirmed TINYINT NOT NULL DEFAULT 0, status VARCHAR(20), referencemodule VARCHAR(50), referencetype VARCHAR(50), referenceid INT, referencepositionid INT, externalnumber VARCHAR(255), clientid INT NOT NULL, deleted TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB');
$adapter->query('CREATE TABLE permission (id INT AUTO_INCREMENT PRIMARY KEY, userid INT NOT NULL, items TEXT, sales TEXT, purchases TEXT, clientid INT NOT NULL, deleted TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB');

$today = date('Y-m-d');
$day = static fn(int $days): string => date('Y-m-d', strtotime($today . ' +' . $days . ' days'));
foreach([[1, 'A-100', 'Alpha', 7], [2, 'B-200', 'Beta', 7], [3, 'FOREIGN', 'Foreign', 8]] as [$id, $sku, $title, $client]) $adapter->insert('item', compact('id', 'sku', 'title') + ['clientid' => $client]);
foreach([[1, 'Main warehouse', 7], [2, 'Other warehouse', 7], [3, 'Foreign warehouse', 8]] as [$id, $title, $client]) $adapter->insert('warehouse', ['id' => $id, 'code' => 'W' . $id, 'title' => $title, 'clientid' => $client]);
foreach([[1, 1, 10, 7], [2, 2, 1, 7], [3, 3, 999, 8]] as [$item, $warehouse, $quantity, $client]) $adapter->insert('itemstock', ['itemid' => $item, 'warehouseid' => $warehouse, 'quantity' => $quantity, 'reserved' => 0, 'incoming' => 0, 'clientid' => $client]);
$plan = static function(int $id, string $type, int $item, int $warehouse, float $quantity, float $fulfilled, ?string $date, int $confirmed, string $status, string $reference, int $referenceId, int $client = 7, int $deleted = 0) use ($adapter): void {
	[$module, $controller] = $reference === '' ? ['', ''] : explode(':', $reference);
	$adapter->insert('stockplanning', ['id' => $id, 'type' => $type, 'itemid' => $item, 'warehouseid' => $warehouse, 'quantity' => $quantity, 'fulfilled' => $fulfilled,
		'planningdate' => $date, 'dateconfirmed' => $confirmed, 'status' => $status, 'referencemodule' => $module, 'referencetype' => $controller, 'referenceid' => $referenceId,
		'clientid' => $client, 'deleted' => $deleted]);
};
// Order 100 reserves 15 of Alpha in five days and 3 of Beta today; order 200 is another document's reservation.
$plan(20, 'reservation', 1, 1, 15, 0, $day(5), 0, 'planned', 'sales:salesorder', 100);
$plan(21, 'reservation', 1, 1, 4, 1, $day(10), 0, 'planned', 'sales:salesorder', 200);
// Purchase order 300: 12 ordered with a confirmed date in three days, 2 received so far.
$plan(22, 'incoming', 1, 1, 12, 2, $day(3), 1, 'planned', 'purchases:purchaseorder', 300);
// A receipt that is only planned, without date or document.
$plan(23, 'incoming', 1, 1, 5, 0, null, 0, 'planned', '', 0);
$plan(24, 'reservation', 3, 3, 50, 0, $day(1), 0, 'planned', 'sales:salesorder', 100, 8);
$plan(25, 'reservation', 1, 1, 50, 0, $day(1), 0, 'planned', 'sales:salesorder', 100, 7, 1);
$plan(26, 'reservation', 1, 1, 2, 2, $day(-3), 0, 'completed', 'sales:salesorder', 100);
$plan(27, 'reservation', 2, 2, 3, 0, $today, 0, 'planned', 'sales:salesorder', 100);
$plan(28, 'reservation', 1, 1, 1, 0, $day(2), 0, 'cancelled', 'sales:salesorder', 101);

Zend_Db_Table::setDefaultAdapter($adapter);
Zend_Registry::set('Client', ['id' => 7]);
$refs = ['sales:salesorder' => [100 => 4711, 101 => 4712, 0 => 1], 'purchases:purchaseorder' => [300 => 9001], 'contacts:contact' => [1 => 1]];

// Without the permission to view stock planning there is nothing; with it only the reference types of stock planning count.
Zend_Registry::set('User', ['id' => 42, 'clientid' => 7]);
checkReferences((new Items_Service_StockPlanning(7))->forReferences($refs, $today) === null, 'Stock planning without the view permission');
$adapter->insert('permission', ['userid' => 42, 'items' => json_encode(['stockplanning' => ['view']]), 'sales' => json_encode(['salesorder' => ['view']]), 'clientid' => 7]);
checkReferences((new Items_Service_StockPlanning(7))->forReferences(['contacts:contact' => [1 => 1]], $today) === null, 'Stock planning for a reference that has none');
// Documents the user may not view are left out even when a caller passes them.
checkReferences((new Items_Service_StockPlanning(7))->forReferences(['purchases:purchaseorder' => [300 => 9001]], $today) === null, 'Purchase orders without the view permission');
$withoutPurchases = (new Items_Service_StockPlanning(7))->forReferences($refs, $today);
checkReferences(!in_array(22, array_column($withoutPurchases['entries'], 'id'), true) && !isset($withoutPurchases['unplanned']['purchases:purchaseorder']), 'Purchase order entries without the view permission');
$adapter->update('permission', ['purchases' => json_encode(['purchaseorder' => ['view']])], 'userid = 42');
// The stock itself is shown only with the permission to view items or stock; shortage and receipts stay.
$planningOnly = (new Items_Service_StockPlanning(7))->forReferences($refs, $today);
checkReferences($planningOnly['stock'] && !array_filter($planningOnly['stock'], static fn(array $values) => array_intersect_key($values, ['physical' => 1, 'reserved' => 1, 'free' => 1]))
	&& array_column($planningOnly['stock'], 'shortage', 'itemid') == [1 => 0.0, 2 => 2.0], 'Stock quantities without the permission to view items or stock');
$adapter->update('permission', ['items' => json_encode(['stockplanning' => ['view'], 'stock' => ['view']])], 'userid = 42');

$result = (new Items_Service_StockPlanning(7))->forReferences($refs, $today);
$entries = array_column($result['entries'], null, 'id');
checkReferences($result['total'] === 4 && array_keys($entries) === [27, 22, 20, 26], 'Entries or their order are wrong: ' . json_encode(array_keys($entries)));
checkReferences(!isset($entries[24]) && !isset($entries[25]) && !isset($entries[21]) && !isset($entries[28]), 'Foreign, deleted, cancelled or other documents\' entries are listed');
checkReferences($entries[20]['number'] === 4711 && $entries[22]['number'] === 9001 && $entries[22]['warehouse'] === 'Main warehouse' && $entries[22]['sku'] === 'A-100', 'Document numbers or item data are wrong');
checkReferences($entries[22]['partial'] === true && (float)$entries[22]['remaining'] === 10.0 && $entries[20]['partial'] === false, 'Partly received receipt is not marked');
checkReferences($entries[20]['availability'] === ['shortage' => 0.0, 'earliestDate' => $day(3)], 'Reservation availability is wrong: ' . json_encode($entries[20]['availability']));
checkReferences($entries[27]['availability'] === ['shortage' => 2.0, 'earliestDate' => null] && $entries[22]['availability'] === null && $entries[26]['availability'] === null, 'Availability of other entries is wrong');
checkReferences($result['unplanned'] === ['sales:salesorder' => [101 => 4712]], 'Unplanned references are wrong: ' . json_encode($result['unplanned']));

$stock = array_column($result['stock'], null, 'itemid');
checkReferences(count($stock) === 2 && $stock[1]['warehouse'] === 'Main warehouse' && $stock[1]['physical'] === 10.0 && $stock[1]['free'] === 10.0, 'Stock of the items is wrong');
checkReferences($stock[1]['incoming_planned'] === 5.0 && $stock[1]['incoming_confirmed'] === 10.0 && $stock[1]['incoming_partial'] === 2.0, 'Planned, confirmed or partly received receipts are wrong: ' . json_encode($stock[1]));
// 15 are asked for in five days: 10 in stock and 10 confirmed in three days; the other document's reservation comes later.
checkReferences($stock[1]['requested'] === 15.0 && $stock[1]['shortage'] === 0.0 && $stock[1]['earliestDate'] === $day(3), 'Shortage or earliest date of Alpha is wrong: ' . json_encode($stock[1]));
checkReferences($stock[2]['requested'] === 3.0 && $stock[2]['shortage'] === 2.0 && $stock[2]['earliestDate'] === null, 'Shortage of Beta is wrong: ' . json_encode($stock[2]));

// The tenant that owns items is the one the service reads: the foreign tenant sees only its own entry.
$foreign = (new Items_Service_StockPlanning(8))->forReferences(['sales:salesorder' => [100 => 4711]], $today);
checkReferences($foreign['total'] === 1 && $foreign['entries'][0]['id'] === 24 && $foreign['stock'][0]['physical'] === 999.0, 'Another tenant\'s stock planning is mixed in');

// Invalid dates are refused; the reading changes nothing.
try {
	(new Items_Service_StockPlanning(7))->forReferences($refs, '2026-02-30');
	checkReferences(false, 'An invalid date was accepted');
} catch(InvalidArgumentException $exception) {
	checkReferences($exception->getMessage() === 'ITEMS_PLANNING_INVALID_DATE', 'Wrong error for an invalid date');
}
checkReferences((int)$adapter->fetchOne('SELECT COUNT(*) FROM stockplanning') === 9 && (float)$adapter->fetchOne('SELECT SUM(fulfilled) FROM stockplanning') === 5.0, 'Reading changed the stock planning');

echo "PASS: {$checks} stock planning reference checks (permission, tenant, order, numbers, partial receipts, planned/confirmed receipts, shortage, unplanned)\n";
