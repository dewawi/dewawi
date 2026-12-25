<?php

// Run with: python3 tests/items/stock-public-availability-db.py (isolated MariaDB only).
// Items_Service_StockPlanning::publicAvailability(): status and date of a confirmed receipt for shop feed and product pages.
if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if(!isset($argv[1]) || !str_starts_with($argv[1], '/tmp/dewawi-stock-public-availability-db-')) {
	echo "SKIP: start the isolated database with python3 tests/items/stock-public-availability-db.py\n";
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
function checkAvailability(bool $condition, string $message): void
{
	global $checks;
	if(!$condition) throw new RuntimeException($message);
	$checks++;
}

$socket = $argv[1];
$bootstrap = new PDO('mysql:unix_socket=' . $socket, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$bootstrap->exec('CREATE DATABASE dewawi_stock_public_availability_test');
$bootstrap = null;

$adapter = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '',
	'dbname' => 'dewawi_stock_public_availability_test', 'charset' => 'utf8mb4']);
$adapter->query('CREATE TABLE item (id INT PRIMARY KEY, inventory INT NOT NULL DEFAULT 0, salesenabled TINYINT(1) DEFAULT NULL, clientid INT NOT NULL, deleted TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB');
$adapter->query('CREATE TABLE itemstock (id INT AUTO_INCREMENT PRIMARY KEY, itemid INT NOT NULL, warehouseid INT NOT NULL, quantity DECIMAL(12,4), reserved DECIMAL(12,4), incoming DECIMAL(12,4), clientid INT NOT NULL, deleted TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB');
$adapter->query('CREATE TABLE stockplanning (id INT AUTO_INCREMENT PRIMARY KEY, type VARCHAR(20), itemid INT NOT NULL, warehouseid INT NOT NULL, quantity DECIMAL(12,4), fulfilled DECIMAL(12,4), planningdate DATE, dateconfirmed TINYINT NOT NULL DEFAULT 0, status VARCHAR(20), clientid INT NOT NULL, deleted TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB');

$today = date('Y-m-d');
$day = static fn(int $days): string => date('Y-m-d', strtotime($today . ' ' . ($days < 0 ? '' : '+') . $days . ' days'));
// [id, inventory, salesenabled, client, deleted]
foreach([[1, 1, null, 7, 0], [2, 1, null, 7, 0], [3, 1, 1, 7, 0], [4, 0, null, 7, 0], [5, 1, 0, 7, 0], [6, 0, 0, 7, 0], [7, 1, null, 7, 0], [8, 1, null, 7, 0],
	[9, 1, null, 7, 0], [10, 1, null, 8, 0], [11, 1, null, 7, 1], [12, 1, null, 7, 0], [13, 1, null, 7, 0], [14, 1, null, 7, 0]] as [$id, $inventory, $sales, $client, $deleted]) {
	$adapter->insert('item', ['id' => $id, 'inventory' => $inventory, 'salesenabled' => $sales, 'clientid' => $client, 'deleted' => $deleted]);
}
// [item, warehouse, quantity, client, deleted]
foreach([[1, 1, 5, 7, 0], [2, 1, 0, 7, 0], [3, 1, 0, 7, 0], [4, 1, 50, 7, 0], [5, 1, 10, 7, 0], [7, 1, -3, 7, 0], [8, 1, 2, 7, 0], [8, 2, 0, 7, 0],
	[9, 1, 1, 7, 0], [10, 3, 99, 8, 0], [11, 1, 9, 7, 0], [12, 1, 1, 7, 0], [13, 1, 40, 7, 1], [13, 1, 0, 7, 0], [14, 1, 0, 8, 0]] as [$item, $warehouse, $quantity, $client, $deleted]) {
	$adapter->insert('itemstock', ['itemid' => $item, 'warehouseid' => $warehouse, 'quantity' => $quantity, 'reserved' => 0, 'incoming' => 0, 'clientid' => $client, 'deleted' => $deleted]);
}
$plan = static fn(string $type, int $item, int $warehouse, float $quantity, float $fulfilled, ?string $date, int $confirmed, string $status = 'planned', int $client = 7, int $deleted = 0) => $adapter->insert('stockplanning', [
	'type' => $type, 'itemid' => $item, 'warehouseid' => $warehouse, 'quantity' => $quantity, 'fulfilled' => $fulfilled, 'planningdate' => $date, 'dateconfirmed' => $confirmed, 'status' => $status, 'clientid' => $client, 'deleted' => $deleted]);
// Item 2: none in stock, 4 confirmed for in three days (1 already received of 5); an unconfirmed receipt counts for no date.
$plan('incoming', 2, 1, 5, 1, $day(3), 1);
$plan('incoming', 2, 1, 9, 0, $day(1), 0);
// Item 3: only an unconfirmed receipt and a fully received one.
$plan('incoming', 3, 1, 7, 0, $day(2), 0);
$plan('incoming', 3, 1, 3, 3, $day(1), 1);
// Item 7: negative stock with a reservation; item 8: 2 in one warehouse, 1 reserved today in another.
$plan('reservation', 7, 1, 2, 0, $today, 0);
$plan('reservation', 8, 2, 1, 0, $today, 0);
// Item 9: the only piece is reserved for yesterday; item 12: cancelled, deleted and foreign reservations do not count.
$plan('reservation', 9, 1, 1, 0, $day(-1), 0);
$plan('reservation', 12, 1, 5, 0, $today, 0, 'cancelled');
$plan('reservation', 12, 1, 5, 0, $today, 0, 'planned', 7, 1);
$plan('reservation', 12, 1, 5, 0, $today, 0, 'planned', 8);
// Item 14: a confirmed receipt of another tenant does not count.
$plan('incoming', 14, 1, 5, 0, $day(2), 1, 'planned', 8);

Zend_Db_Table::setDefaultAdapter($adapter);
Zend_Registry::set('Client', ['id' => 7]);
$profiler = $adapter->getProfiler();
$profiler->setEnabled(true);
$result = (new Items_Service_StockPlanning(7))->publicAvailability(array_merge(range(1, 14), ['3', 0, -1, 1]));
$profiler->setEnabled(false);

$out = ['status' => 'out_of_stock', 'date' => null];
checkAvailability($result[1] === ['status' => 'in_stock', 'date' => null], 'Item in stock is not in_stock: ' . json_encode($result[1] ?? null));
checkAvailability($result[2] === ['status' => 'backorder', 'date' => $day(3)], 'Confirmed receipt is not a backorder with its date: ' . json_encode($result[2] ?? null));
checkAvailability($result[3] === $out, 'Unconfirmed or received receipts gave a status other than out_of_stock: ' . json_encode($result[3] ?? null));
checkAvailability(!array_key_exists(4, $result), 'An item without stock management got a status');
checkAvailability($result[5] === $out && $result[6] === $out, 'An item blocked for sale is not out_of_stock: ' . json_encode([$result[5] ?? null, $result[6] ?? null]));
checkAvailability($result[7] === $out, 'Negative stock with a reservation is not out_of_stock: ' . json_encode($result[7] ?? null));
checkAvailability($result[8] === ['status' => 'in_stock', 'date' => null], 'Stock of all warehouses is not counted together: ' . json_encode($result[8] ?? null));
checkAvailability($result[9] === $out, 'A reserved last piece is still in stock: ' . json_encode($result[9] ?? null));
checkAvailability(!array_key_exists(10, $result) && !array_key_exists(11, $result), 'A foreign or deleted item got a status');
checkAvailability($result[12] === ['status' => 'in_stock', 'date' => null], 'Cancelled, deleted or foreign reservations counted: ' . json_encode($result[12] ?? null));
checkAvailability($result[13] === $out && $result[14] === $out, 'Deleted stock or a foreign receipt counted: ' . json_encode([$result[13] ?? null, $result[14] ?? null]));
// Only status and date leave the function, never quantities.
checkAvailability(array_keys($result) === [1, 2, 3, 5, 6, 7, 8, 9, 12, 13, 14] && !array_filter($result, static fn(array $entry): bool => array_keys($entry) !== ['status', 'date']), 'Result holds other keys: ' . json_encode($result));
checkAvailability(count($profiler->getQueryProfiles() ?: []) === 3, 'Not loaded in three queries: ' . count($profiler->getQueryProfiles() ?: []));

// A long list is loaded per 1000 items, not per item.
$profiler->clear();
$profiler->setEnabled(true);
$many = (new Items_Service_StockPlanning(7))->publicAvailability(range(1, 2500));
$profiler->setEnabled(false);
checkAvailability(count($profiler->getQueryProfiles() ?: []) === 9 && $many === $result, 'A list of 2500 items is not loaded in three blocks: ' . count($profiler->getQueryProfiles() ?: []));
checkAvailability((new Items_Service_StockPlanning(7))->publicAvailability([]) === [], 'An empty list gives a status');

echo 'PASS: ' . $checks . " public availability checks (stock management, today, confirmed receipt, sale block, negative stock, warehouses, tenants, bulk loading)\n";
