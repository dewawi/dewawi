<?php

// Run with: python3 tests/items/supplier-terms-db.py (isolated MariaDB only).
// Items_Service_SupplierTerms: terms of the suppliers of an item, their scope taken from the item, rights and tenant limits.
if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if(!isset($argv[1]) || !str_starts_with($argv[1], '/tmp/dewawi-supplier-terms-db-')) {
	echo "SKIP: start the isolated database with python3 tests/items/supplier-terms-db.py\n";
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
$bootstrap->exec('CREATE DATABASE dewawi_supplier_terms_test');
$bootstrap = null;

$adapter = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '',
	'dbname' => 'dewawi_supplier_terms_test', 'charset' => 'utf8mb4']);
$schema = file_get_contents($root . '/install/config/structure.sql');
foreach(['client', 'item', 'permission', 'contact', 'currency', 'itemsupplier', 'supplierterms', 'manufacturer', 'brand', 'category'] as $table) {
	if(!preg_match('/CREATE TABLE IF NOT EXISTS `' . $table . '` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)
		&& !preg_match('/CREATE TABLE `' . $table . '` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)) throw new RuntimeException('Missing schema for ' . $table);
	$adapter->query($match[0]);
}
Zend_Db_Table::setDefaultAdapter($adapter);
Zend_Registry::set('Zend_Locale', 'de_DE');
foreach([7 => 0, 8 => 0] as $id => $parent) $adapter->insert('client', ['id' => $id, 'parentid' => $parent]);
Zend_Registry::set('Client', Application_Model_DbTable_Client::modules($adapter->fetchRow('SELECT * FROM client WHERE id = 7')));
Zend_Registry::set('User', ['id' => 42, 'clientid' => 7]);
foreach([7, 8] as $tenant) foreach(['EUR' => '€', 'USD' => '$'] as $code => $symbol) $adapter->insert('currency', ['clientid' => $tenant, 'code' => $code, 'symbol' => $symbol, 'name' => $code]);
$adapter->insert('manufacturer', ['id' => 3, 'name' => 'Hersteller <A>', 'clientid' => 7]);
$adapter->insert('manufacturer', ['id' => 4, 'name' => 'Hersteller B', 'clientid' => 7]);
$adapter->insert('brand', ['id' => 5, 'name' => 'Marke C', 'clientid' => 7]);
$adapter->insert('category', ['id' => 6, 'title' => 'Kategorie D', 'type' => 'item', 'parentid' => 0, 'shopid' => 0, 'clientid' => 7]);
$item = static function(int $id, array $values = []) use ($adapter): void {
	$adapter->insert('item', $values + ['id' => $id, 'sku' => 'SKU-' . $id, 'title' => 'Item ' . $id, 'catid' => 0, 'parentid' => 0, 'shopid' => 0, 'clientid' => 7, 'deleted' => 0]);
};
$item(1, ['manufacturerid' => 3, 'brandid' => 5, 'catid' => 6]);
$item(2, ['manufacturerid' => 4]);   // other manufacturer, same supplier
$item(3);                            // no supplier
$item(9, ['clientid' => 8]);         // foreign
foreach([11 => 7, 12 => 7, 16 => 8] as $id => $client) $adapter->insert('contact', ['id' => $id, 'contactid' => 1000 + $id, 'name1' => 'Lieferant ' . $id, 'catid' => 0, 'clientid' => $client, 'deleted' => 0]);
$permit = static function(array $items, array $contacts = ['contact' => ['view']]) use ($adapter): void {
	$adapter->delete('permission', 'userid = 42');
	$adapter->insert('permission', ['userid' => 42, 'items' => json_encode($items), 'contacts' => json_encode($contacts), 'clientid' => 7]);
};
$permit(['item' => ['view', 'edit'], 'purchaseprice' => ['view', 'edit']]);
$suppliers = new Items_Service_ItemSupplier();
$suppliers->add(1, ['contactid' => '11', 'isdefault' => '1']);
$suppliers->add(2, ['contactid' => '11']);
$terms = new Items_Service_SupplierTerms();
$rows = static fn(): array => $adapter->fetchAll('SELECT clientid, contactid, manufacturerid, brandid, catid, type, value, currency, validfrom, validuntil, notes, deleted FROM supplierterms ORDER BY id');
$valid = ['contactid' => '11', 'scope' => 'manufacturer', 'type' => 'discount', 'value' => '12,5', 'currency' => 'EUR', 'validfrom' => '01.01.2027', 'validuntil' => '', 'notes' => ' Jahresvereinbarung '];

// The scopes come from the item: its manufacturer, brand and category by name, and all items of the supplier.
check($terms->scopes(1) === ['all' => null, 'manufacturer' => 'Hersteller <A>', 'brand' => 'Marke C', 'category' => 'Kategorie D'], 'Scopes of item 1 ' . json_encode($terms->scopes(1)));
check($terms->scopes(3) === ['all' => null], 'Scopes of an item without manufacturer, brand and category');
check($terms->forItem(3) === [], 'Terms of an item without suppliers');

// Invalid input, a contact that is no supplier of the item, a scope the item lacks and foreign items are refused unwritten.
foreach([
	[1, ['contactid' => ''] + $valid, 'ITEMS_TERMS_SUPPLIER'], [1, ['contactid' => '12'] + $valid, 'ITEMS_TERMS_SUPPLIER'], [1, ['contactid' => '16'] + $valid, 'ITEMS_TERMS_SUPPLIER'],
	[1, ['scope' => 'shop'] + $valid, 'ITEMS_TERMS_SCOPE_INVALID'], [2, ['scope' => 'brand'] + $valid, 'ITEMS_TERMS_SCOPE_INVALID'],
	[1, ['type' => 'bonus'] + $valid, 'ITEMS_TERMS_VALUE'], [1, ['value' => ''] + $valid, 'ITEMS_TERMS_VALUE'], [1, ['value' => '0'] + $valid, 'ITEMS_TERMS_VALUE'],
	[1, ['value' => '100,5'] + $valid, 'ITEMS_TERMS_VALUE'], [1, ['value' => 'zehn'] + $valid, 'ITEMS_TERMS_VALUE'], [1, ['type' => 'net', 'value' => '-1'] + $valid, 'ITEMS_TERMS_VALUE'],
	[1, ['type' => 'net', 'value' => '9', 'currency' => 'XYZ'] + $valid, 'ITEMS_TERMS_CURRENCY'], [1, ['validuntil' => '31.12.2026'] + $valid, 'ITEMS_SUPPLIER_PERIOD'],
	[1, ['validfrom' => '31.02.2027'] + $valid, 'ITEMS_SUPPLIER_DATE'], [1, ['notes' => str_repeat('x', 2001)] + $valid, 'ITEMS_SUPPLIER_NOTES_LONG'],
	[9, $valid, 'ITEMS_SUPPLIER_INVALID'], [99, $valid, 'ITEMS_SUPPLIER_INVALID'],
] as [$itemId, $values, $message]) {
	check(refused(fn() => $terms->add($itemId, $values), DomainException::class, $message), 'Refused terms ' . $message . ' ' . json_encode([$itemId, $values['contactid'], $values['scope'], $values['value']]));
}
check($rows() === [], 'Refused terms wrote data');

// A discount for the item's manufacturer, a net price for all items of the supplier, one for the item's category; the
// identifiers come from the item, a discount keeps no currency.
$first = $terms->add(1, $valid);
$terms->add(1, ['scope' => 'all', 'type' => 'net', 'value' => '99', 'currency' => 'usd', 'validfrom' => '', 'notes' => ''] + $valid);
$terms->add(1, ['scope' => 'category', 'value' => '3'] + $valid);
check($rows() === [
	['clientid' => '7', 'contactid' => '11', 'manufacturerid' => '3', 'brandid' => null, 'catid' => null, 'type' => 'discount', 'value' => '12.5000', 'currency' => null, 'validfrom' => '2027-01-01', 'validuntil' => null, 'notes' => 'Jahresvereinbarung', 'deleted' => '0'],
	['clientid' => '7', 'contactid' => '11', 'manufacturerid' => null, 'brandid' => null, 'catid' => null, 'type' => 'net', 'value' => '99.0000', 'currency' => 'USD', 'validfrom' => null, 'validuntil' => null, 'notes' => null, 'deleted' => '0'],
	['clientid' => '7', 'contactid' => '11', 'manufacturerid' => null, 'brandid' => null, 'catid' => '6', 'type' => 'discount', 'value' => '3.0000', 'currency' => null, 'validfrom' => '2027-01-01', 'validuntil' => null, 'notes' => 'Jahresvereinbarung', 'deleted' => '0'],
], 'Stored terms ' . json_encode($rows()));

// Item 1 sees all three; item 2 of another manufacturer and category only the term for all items of the supplier.
check(array_column($terms->forItem(1), 'scope') === ['manufacturer', 'all', 'category'], 'Terms of item 1 ' . json_encode($terms->forItem(1)));
check(array_column($terms->forItem(2), 'scope') === ['all'] && $terms->forItem(2)[0]['currency'] === 'USD', 'Terms of item 2 ' . json_encode($terms->forItem(2)));
check(refused(fn() => $terms->remove(2, $first), DomainException::class, 'ITEMS_TERMS_NOT_FOUND'), 'A term removed through an item it does not apply to');

// Without the right to view contacts the supplier stays hidden and nothing may change; without the purchase price right
// nothing is read; a view right alone reads but does not change.
$permit(['item' => ['view', 'edit'], 'purchaseprice' => ['view', 'edit']], []);
check($terms->forItem(1)[0]['contactid'] === null, 'The supplier of a term shown without the right to view contacts');
check(refused(fn() => $terms->add(1, $valid), InvalidArgumentException::class, 'MESSAGES_ACCESS_DENIED'), 'Terms added without the right to view contacts');
$permit(['item' => ['view', 'edit'], 'purchaseprice' => ['view']]);
check(count($terms->forItem(1)) === 3, 'Terms not read with the purchase price view right');
check(refused(fn() => $terms->add(1, $valid), InvalidArgumentException::class, 'MESSAGES_ACCESS_DENIED'), 'Terms added with the view right only');
check(refused(fn() => $terms->remove(1, $first), InvalidArgumentException::class, 'MESSAGES_ACCESS_DENIED'), 'A term removed with the view right only');
$permit(['item' => ['view', 'edit'], 'purchaseprice' => []]);
check(refused(fn() => $terms->forItem(1), InvalidArgumentException::class, 'MESSAGES_ACCESS_DENIED'), 'Terms read without the purchase price right');
check(refused(fn() => $terms->scopes(1), InvalidArgumentException::class, 'MESSAGES_ACCESS_DENIED'), 'Scopes read without the purchase price right');

// Removing marks the term as removed for every item it applied to; a foreign tenant sees nothing of it.
$permit(['item' => ['view', 'edit'], 'purchaseprice' => ['view', 'edit']]);
$terms->remove(1, $first);
check($rows()[0]['deleted'] === '1' && array_column($terms->forItem(1), 'scope') === ['all', 'category'], 'Removed term ' . json_encode($terms->forItem(1)));
check(refused(fn() => $terms->remove(1, $first), DomainException::class, 'ITEMS_TERMS_NOT_FOUND'), 'A removed term removed again');
Zend_Registry::set('Client', Application_Model_DbTable_Client::modules($adapter->fetchRow('SELECT * FROM client WHERE id = 8')));
Zend_Registry::set('User', ['id' => 42, 'clientid' => 8]);
$adapter->update('permission', ['clientid' => 8], 'userid = 42');
check(refused(fn() => (new Items_Service_SupplierTerms())->forItem(1), DomainException::class, 'ITEMS_SUPPLIER_INVALID'), 'Terms of a foreign item read');
check((new Items_Service_SupplierTerms())->forItem(9) === [], 'A foreign tenant sees terms of its own item without suppliers');

echo "PASS supplier-terms-db ({$checks} checks)\n";
