<?php

// Run with: python3 tests/items/item-supplier-db.py (isolated MariaDB only).
// Items_Service_ItemSupplier: suppliers of items of one tenant, their rights, checks, usual supplier and tenant limits.
if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if(!isset($argv[1]) || !str_starts_with($argv[1], '/tmp/dewawi-item-supplier-db-')) {
	echo "SKIP: start the isolated database with python3 tests/items/item-supplier-db.py\n";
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
function check(bool $condition, string $message): void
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
$socket = $argv[1];
$bootstrap = new PDO('mysql:unix_socket=' . $socket, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$bootstrap->exec('CREATE DATABASE dewawi_item_supplier_test');
$bootstrap = null;

$adapter = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '',
	'dbname' => 'dewawi_item_supplier_test', 'charset' => 'utf8mb4']);
$schema = file_get_contents($root . '/install/config/structure.sql');
foreach(['client', 'item', 'permission', 'contact', 'currency', 'itemsupplier'] as $table) {
	if(!preg_match('/CREATE TABLE IF NOT EXISTS `' . $table . '` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)
		&& !preg_match('/CREATE TABLE `' . $table . '` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)) throw new RuntimeException('Missing schema for ' . $table);
	$adapter->query($match[0]);
}
Zend_Db_Table::setDefaultAdapter($adapter);
Zend_Registry::set('Zend_Locale', 'de_DE');
foreach([7 => 0, 8 => 0, 9 => 7] as $id => $parent) $adapter->insert('client', ['id' => $id, 'parentid' => $parent]);
$client = static fn(int $id): array => Application_Model_DbTable_Client::modules($adapter->fetchRow('SELECT * FROM client WHERE id = ?', [$id]));
Zend_Registry::set('Client', $client(7));
Zend_Registry::set('User', ['id' => 42, 'clientid' => 7]);
foreach([7, 8] as $tenant) foreach(['EUR' => '€', 'USD' => '$'] as $code => $symbol) $adapter->insert('currency', ['clientid' => $tenant, 'code' => $code, 'symbol' => $symbol, 'name' => $code]);

$item = static function(int $id, int $client = 7, int $deleted = 0) use ($adapter): void {
	$adapter->insert('item', ['id' => $id, 'sku' => 'SKU-' . $id, 'title' => 'Item ' . $id, 'catid' => 0, 'parentid' => 0, 'shopid' => 0, 'clientid' => $client, 'deleted' => $deleted, 'cost' => 5]);
};
$item(1);
$item(2);
$item(6, 8);    // foreign
$item(7, 7, 1); // deleted
$contact = static fn(int $id, int $client = 7, int $deleted = 0) => $adapter->insert('contact', ['id' => $id, 'contactid' => 1000 + $id, 'name1' => 'Lieferant ' . $id, 'catid' => 0, 'clientid' => $client, 'deleted' => $deleted]);
$contact(11);
$contact(12);
$contact(13);
$contact(16, 8);    // foreign
$contact(17, 7, 1); // removed
$contact(19, 9);    // own contact of the child tenant
$rows = static fn(): array => $adapter->fetchAll('SELECT clientid, itemid, contactid, suppliersku, isdefault, cost, currency, minorderqty, deliverydays, validfrom, validuntil, notes, createdby, deleted FROM itemsupplier ORDER BY id');
$permit = static function(array $items, array $contacts = ['contact' => ['view']]) use ($adapter): void {
	$adapter->delete('permission', 'userid = 42');
	$adapter->insert('permission', ['userid' => 42, 'items' => json_encode($items), 'contacts' => json_encode($contacts), 'clientid' => 7]);
};
$suppliers = new Items_Service_ItemSupplier();
$valid = ['contactid' => '11', 'suppliersku' => ' L-4711 ', 'cost' => '1.234,5', 'currency' => 'eur', 'minorderqty' => '10', 'deliverydays' => '5', 'validfrom' => '01.01.2027', 'validuntil' => '2027-12-31', 'notes' => ' Rahmenvertrag ', 'isdefault' => '1'];

// Reading needs the purchase price right, changing its edit right and the right to view contacts; a role without a
// separate purchase price right keeps the item rights for it.
$permit(['item' => ['view', 'edit'], 'purchaseprice' => []]);
check(refused(fn() => $suppliers->forItem(1), InvalidArgumentException::class, 'MESSAGES_ACCESS_DENIED'), 'Suppliers read without the purchase price right');
check(refused(fn() => $suppliers->forItems([1]), InvalidArgumentException::class, 'MESSAGES_ACCESS_DENIED'), 'Batch read without the purchase price right');
$permit(['item' => ['view', 'edit'], 'purchaseprice' => ['view']]);
check($suppliers->forItem(1) === [], 'An item without suppliers has some');
check(refused(fn() => $suppliers->add(1, $valid), InvalidArgumentException::class, 'MESSAGES_ACCESS_DENIED'), 'A supplier added with the purchase price view right only');
$permit(['item' => ['view', 'edit'], 'purchaseprice' => ['view', 'edit']], []);
check(refused(fn() => $suppliers->add(1, $valid), InvalidArgumentException::class, 'MESSAGES_ACCESS_DENIED'), 'A supplier added without the right to view contacts');
$permit(['item' => ['view', 'edit'], 'purchaseprice' => ['view', 'edit']]);

// Invalid values, foreign, removed or unknown items and contacts are refused before anything is written.
foreach([
	[1, ['contactid' => ''] + $valid, 'ITEMS_SUPPLIER_PICK'], [1, ['contactid' => '-1'] + $valid, 'ITEMS_SUPPLIER_PICK'], [1, ['contactid' => ['11']] + $valid, 'ITEMS_SUPPLIER_PICK'],
	[1, ['contactid' => '16'] + $valid, 'ITEMS_SUPPLIER_INVALID'], [1, ['contactid' => '17'] + $valid, 'ITEMS_SUPPLIER_INVALID'], [1, ['contactid' => '999'] + $valid, 'ITEMS_SUPPLIER_INVALID'],
	[1, ['contactid' => '19'] + $valid, 'ITEMS_SUPPLIER_INVALID'],
	[6, $valid, 'ITEMS_SUPPLIER_INVALID'], [7, $valid, 'ITEMS_SUPPLIER_INVALID'], [99, $valid, 'ITEMS_SUPPLIER_INVALID'], [0, $valid, 'ITEMS_SUPPLIER_INVALID'],
	[1, ['suppliersku' => str_repeat('ä', 256)] + $valid, 'ITEMS_SUPPLIER_SKU_LONG'], [1, ['cost' => '-1'] + $valid, 'ITEMS_SUPPLIER_NUMBER'], [1, ['cost' => 'zehn'] + $valid, 'ITEMS_SUPPLIER_NUMBER'],
	[1, ['cost' => '100000000'] + $valid, 'ITEMS_SUPPLIER_NUMBER'], [1, ['minorderqty' => '-2'] + $valid, 'ITEMS_SUPPLIER_NUMBER'], [1, ['deliverydays' => '2,5'] + $valid, 'ITEMS_SUPPLIER_NUMBER'],
	[1, ['deliverydays' => '-1'] + $valid, 'ITEMS_SUPPLIER_NUMBER'], [1, ['currency' => 'XYZ'] + $valid, 'ITEMS_SUPPLIER_CURRENCY_INVALID'], [1, ['currency' => ''] + $valid, 'ITEMS_SUPPLIER_CURRENCY_INVALID'],
	[1, ['validfrom' => '31.02.2027'] + $valid, 'ITEMS_SUPPLIER_DATE'], [1, ['validfrom' => '02.01.2028'] + $valid, 'ITEMS_SUPPLIER_PERIOD'], [1, ['notes' => str_repeat('x', 2001)] + $valid, 'ITEMS_SUPPLIER_NOTES_LONG'],
] as [$itemId, $values, $message]) {
	check(refused(fn() => $suppliers->add($itemId, $values), DomainException::class, $message), 'Refused supplier ' . $message . ' ' . json_encode([$itemId, $values['contactid']]));
}
check($rows() === [], 'A refused supplier wrote data');
// The product import checks its rows with the same public values(): normalised without writing, the same refusals.
$checked = $suppliers->values($valid);
check($checked['contactid'] === 11 && $checked['cost'] === 1234.5 && $checked['currency'] === 'EUR' && $checked['validfrom'] === '2027-01-01' && $rows() === [], 'values() did not normalise without writing ' . json_encode($checked));
check(refused(fn() => $suppliers->values(['validfrom' => '02.01.2028'] + $valid), DomainException::class, 'ITEMS_SUPPLIER_PERIOD'), 'values() accepted a reversed period');

// Stored trimmed and normalised with the user; clientid comes from the tenant, never from input.
$first = $suppliers->add(1, $valid + ['clientid' => 8, 'itemid' => 6, 'createdby' => 1]);
check($rows() === [['clientid' => '7', 'itemid' => '1', 'contactid' => '11', 'suppliersku' => 'L-4711', 'isdefault' => '1', 'cost' => '1234.5000', 'currency' => 'EUR', 'minorderqty' => '10.0000',
	'deliverydays' => '5', 'validfrom' => '2027-01-01', 'validuntil' => '2027-12-31', 'notes' => 'Rahmenvertrag', 'createdby' => '42', 'deleted' => '0']], 'Stored supplier ' . json_encode($rows()));
$second = $suppliers->add(1, ['contactid' => '12']);
check($rows()[1]['cost'] === null && $rows()[1]['currency'] === null && $rows()[1]['isdefault'] === '0', 'A supplier without terms ' . json_encode($rows()[1]));
check($adapter->fetchOne('SELECT cost FROM item WHERE id = 1') === '5.0000', 'The own purchase price changed');

// One usual supplier per item: a new usual supplier or makeDefault() moves the mark; other items keep theirs.
$other = $suppliers->add(2, ['contactid' => '11', 'isdefault' => 'on']);
$third = $suppliers->add(1, ['contactid' => '13', 'isdefault' => '1']);
$defaults = static fn(): array => $adapter->fetchPairs('SELECT id, isdefault FROM itemsupplier ORDER BY id');
check($defaults() === [$first => '0', $second => '0', $other => '1', $third => '1'], 'A new usual supplier ' . json_encode($defaults()));
$suppliers->makeDefault($second);
check($defaults() === [$first => '0', $second => '1', $other => '1', $third => '0'], 'makeDefault ' . json_encode($defaults()));
check(array_column($suppliers->forItem(1), 'id') === [(string)$second, (string)$first, (string)$third], 'The usual supplier is not first');
check($suppliers->forItem(1)[1]['supplier'] === '1011 · Lieferant 11' && $suppliers->itemOf($third) === 1, 'Supplier name or item');

// The batch read for the product exchange: per item its suppliers in forItem() order with the contact number, foreign and
// unknown items without; contact numbers map to the contacts of the tenant's contact client only, a shared number to all.
$adapter->insert('contact', ['id' => 21, 'contactid' => 1012, 'name1' => 'Lieferant 21', 'catid' => 0, 'clientid' => 7, 'deleted' => 0]);
$batch = $suppliers->forItems([1, '2', 1, 6, 99, 0]);
check(array_keys($batch) === [1, 2] && array_column($batch[1], 'id') === [(string)$second, (string)$first, (string)$third] && $batch[1][1]['contactnumber'] === '1011'
	&& $batch[1][1]['contactid'] === '11' && $batch[1][1]['supplier'] === '1011 · Lieferant 11' && $batch[1][1]['suppliersku'] === 'L-4711' && $batch[2][0]['itemid'] === '2', 'forItems ' . json_encode($batch));
check($suppliers->contactIds(['1011', ' 1012 ', 1016, '1017', '1019', '', 'x', ['1011']]) === ['1011' => [11], '1012' => [12, 21]], 'contactIds ' . json_encode($suppliers->contactIds(['1011', ' 1012 ', 1016, '1017', '1019'])));

// A supplier contact removed later is no longer named; without the right to view contacts nothing is named.
$adapter->update('contact', ['deleted' => 1], 'id = 13');
check($suppliers->forItem(1)[2]['supplier'] === null, 'A removed contact is named');
$adapter->update('contact', ['deleted' => 0], 'id = 13');
$permit(['item' => ['view', 'edit'], 'purchaseprice' => ['view']], []);
check(array_unique(array_column($suppliers->forItem(1), 'supplier')) === [null] && array_unique(array_column($suppliers->forItem(1), 'contactid')) === [null], 'Suppliers named without the right to view contacts');
check(refused(fn() => $suppliers->makeDefault($first), InvalidArgumentException::class, 'MESSAGES_ACCESS_DENIED') && refused(fn() => $suppliers->remove($first), InvalidArgumentException::class, 'MESSAGES_ACCESS_DENIED'), 'Changed without the edit rights');
check(array_unique(array_column($suppliers->forItems([1])[1], 'contactid')) === [null] && array_unique(array_column($suppliers->forItems([1])[1], 'supplier')) === [null]
	&& refused(fn() => $suppliers->contactIds(['1011']), InvalidArgumentException::class, 'MESSAGES_ACCESS_DENIED'), 'Batch read or contact numbers without the right to view contacts');
$permit(['item' => ['view', 'edit'], 'purchaseprice' => ['view', 'edit']]);

// Removing marks the row, clears its usual mark and hides it; it cannot be removed again.
$suppliers->remove($second);
check(array_column($suppliers->forItem(1), 'id') === [(string)$first, (string)$third] && $defaults()[$second] === '0', 'A removed supplier is listed');
check(refused(fn() => $suppliers->remove($second), DomainException::class, 'ITEMS_SUPPLIER_NOT_FOUND') && refused(fn() => $suppliers->makeDefault($second), DomainException::class, 'ITEMS_SUPPLIER_NOT_FOUND'), 'A removed supplier changed again');

// Rows of another tenant, or of a removed item, are never read or changed; the key keeps a row on its tenant's item.
$adapter->insert('itemsupplier', ['clientid' => 8, 'itemid' => 6, 'contactid' => 16, 'isdefault' => 0, 'created' => date('Y-m-d H:i:s')]);
$foreign = (int)$adapter->lastInsertId();
$adapter->insert('itemsupplier', ['clientid' => 7, 'itemid' => 7, 'contactid' => 11, 'isdefault' => 0, 'created' => date('Y-m-d H:i:s')]);
$gone = (int)$adapter->lastInsertId();
foreach([$foreign, $gone, 999] as $id) {
	check(refused(fn() => $suppliers->itemOf($id), DomainException::class, 'ITEMS_SUPPLIER_NOT_FOUND') && refused(fn() => $suppliers->remove($id), DomainException::class, 'ITEMS_SUPPLIER_NOT_FOUND')
		&& refused(fn() => $suppliers->update($id, $valid), DomainException::class, 'ITEMS_SUPPLIER_NOT_FOUND'), "Supplier row $id reached");
}
check(refused(fn() => $suppliers->forItem(6), DomainException::class, 'ITEMS_SUPPLIER_INVALID'), 'Suppliers of a foreign item read');
$crossed = false;
try { $adapter->insert('itemsupplier', ['clientid' => 7, 'itemid' => 6, 'contactid' => 11, 'created' => date('Y-m-d H:i:s')]); } catch(Zend_Db_Statement_Exception $error) { $crossed = str_contains($error->getMessage(), '1452'); }
check($crossed, 'A supplier row on an item of another tenant');
$restricted = false;
try { $adapter->delete('item', 'id = 1'); } catch(Zend_Db_Statement_Exception $error) { $restricted = str_contains($error->getMessage(), '1451'); }
check($restricted, 'An item with suppliers was deleted');

// update() keeps the row and its item, rechecks everything and moves the usual mark like add().
$suppliers->update($third, ['contactid' => '12', 'cost' => '9.99', 'currency' => 'USD', 'isdefault' => '1']);
check($adapter->fetchRow('SELECT itemid, contactid, cost, currency, isdefault, modifiedby FROM itemsupplier WHERE id = ?', [$third]) === ['itemid' => '1', 'contactid' => '12', 'cost' => '9.9900', 'currency' => 'USD', 'isdefault' => '1', 'modifiedby' => '42'] && $defaults()[$first] === '0', 'Updated supplier');
check(refused(fn() => $suppliers->update($third, ['contactid' => '16']), DomainException::class, 'ITEMS_SUPPLIER_INVALID'), 'Updated to a foreign contact');

// A refused write inside a caller's transaction leaves the caller's transaction open; a failure rolls back the cleared mark.
$adapter->beginTransaction();
check(refused(fn() => $suppliers->add(1, ['contactid' => '16', 'isdefault' => '1']), DomainException::class, 'ITEMS_SUPPLIER_INVALID') && $adapter->getConnection()->inTransaction(), 'The caller transaction ended');
$adapter->rollBack();
check($defaults()[$third] === '1', 'A refused usual supplier cleared the mark');

// Changing the usual supplier locks the item row first, so two concurrent changes of one item wait for each other.
$other = new PDO('mysql:unix_socket=' . $socket . ';dbname=dewawi_item_supplier_test', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$other->beginTransaction();
$other->query('SELECT id FROM item WHERE id = 1 FOR UPDATE')->fetchAll();
$adapter->query('SET SESSION innodb_lock_wait_timeout = 1');
$waited = false;
try { $suppliers->makeDefault($first); } catch(Zend_Db_Statement_Exception $error) { $waited = str_contains($error->getMessage(), '1205'); }
$other->rollBack();
check($waited && $defaults()[$third] === '1' && !$adapter->getConnection()->inTransaction(), 'makeDefault did not wait for the item lock');
$suppliers->makeDefault($first);
check($defaults()[$first] === '1' && $defaults()[$third] === '0', 'makeDefault after the lock');

// A child tenant works on the suppliers of the items of its parent with the parent's contacts.
Zend_Registry::set('Client', ['id' => 7] + $client(9));
$child = new Items_Service_ItemSupplier();
check(refused(fn() => $child->add(2, ['contactid' => '19']), DomainException::class, 'ITEMS_SUPPLIER_INVALID'), 'A child tenant used its own contact on the parent item');
$child->add(2, ['contactid' => '12']);
check($adapter->fetchOne('SELECT clientid FROM itemsupplier WHERE itemid = 2 AND contactid = 12') === '7' && count($child->forItem(2)) === 2, 'A child tenant wrote suppliers of another tenant');

echo "PASS item-supplier-db ({$checks} checks)\n";
