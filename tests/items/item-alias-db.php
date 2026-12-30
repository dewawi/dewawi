<?php

// Run with: python3 tests/items/item-alias-db.py (isolated MariaDB only).
// Items_Service_ItemAlias: former or other designations of items of one tenant, their checks, matching and search.
if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if(!isset($argv[1]) || !str_starts_with($argv[1], '/tmp/dewawi-item-alias-db-')) {
	echo "SKIP: start the isolated database with python3 tests/items/item-alias-db.py\n";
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
$bootstrap = new PDO('mysql:unix_socket=' . $socket, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$bootstrap->exec('CREATE DATABASE dewawi_item_alias_test');
$bootstrap = null;

$adapter = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '',
	'dbname' => 'dewawi_item_alias_test', 'charset' => 'utf8mb4']);
$schema = file_get_contents($root . '/install/config/structure.sql');
foreach(['client', 'item', 'permission', 'itemalias'] as $table) {
	if(!preg_match('/CREATE TABLE IF NOT EXISTS `' . $table . '` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)
		&& !preg_match('/CREATE TABLE `' . $table . '` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)) throw new RuntimeException('Missing schema for ' . $table);
	$adapter->query($match[0]);
}
Zend_Db_Table::setDefaultAdapter($adapter);
$adapter->insert('client', ['id' => 7]);
$adapter->insert('client', ['id' => 8]);
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0, 'modules' => []]);
Zend_Registry::set('User', ['id' => 42, 'clientid' => 7]);

$item = static function(int $id, int $client = 7, int $deleted = 0, array $values = []) use ($adapter): void {
	$adapter->insert('item', $values + ['id' => $id, 'sku' => 'SKU-' . $id, 'title' => 'Item ' . $id, 'catid' => 0, 'parentid' => 0, 'shopid' => 0, 'clientid' => $client, 'deleted' => $deleted]);
};
$item(1, 7, 0, ['manufacturersku' => 'OEM-1', 'gtin' => '4006381333931']);
$item(2);
$item(3);
$item(6, 8);    // foreign
$item(7, 7, 1); // deleted
$rows = static fn(): array => $adapter->fetchAll('SELECT clientid, itemid, type, value, validfrom, validuntil, source, createdby, deleted FROM itemalias ORDER BY id');
$aliases = new Items_Service_ItemAlias();

// Reading needs the view permission, changing the edit permission.
check(refused(fn() => $aliases->forItem(1), InvalidArgumentException::class, 'MESSAGES_ACCESS_DENIED'), 'Aliases read without permission');
$adapter->insert('permission', ['userid' => 42, 'items' => json_encode(['item' => ['view']]), 'clientid' => 7]);
check($aliases->forItem(1) === [] && $aliases->resolve('sku', 'OLD-1') === null && $aliases->find('OLD-1') === [], 'An item without aliases has some');
check(refused(fn() => $aliases->add(1, 'sku', 'OLD-1'), InvalidArgumentException::class, 'MESSAGES_ACCESS_DENIED'), 'An alias added with the view permission only');
$adapter->update('permission', ['items' => json_encode(['item' => ['view', 'edit']])], 'userid = 42');

// Invalid types, values, dates and the item's own current designations are refused before anything is written.
foreach([
	[[1, 'ean', 'X'], InvalidArgumentException::class, 'ITEMS_ALIAS_INVALID'], [[0, 'sku', 'X'], InvalidArgumentException::class, 'ITEMS_ALIAS_INVALID'],
	[[1, 'sku', '  '], DomainException::class, 'ITEMS_ALIAS_VALUE_EMPTY'], [[1, 'sku', str_repeat('ä', 256)], DomainException::class, 'ITEMS_ALIAS_VALUE_LONG'],
	[[1, 'gtin', '4006381333932'], DomainException::class, 'ITEMS_ALIAS_GTIN_INVALID'], [[1, 'gtin', '400638133393'], DomainException::class, 'ITEMS_ALIAS_GTIN_INVALID'],
	[[1, 'gtin', '40063813339 1'], DomainException::class, 'ITEMS_ALIAS_GTIN_INVALID'],
	[[1, 'sku', 'OLD-1', '31.02.2027'], DomainException::class, 'ITEMS_ALIAS_DATE_INVALID'], [[1, 'sku', 'OLD-1', '02.03.2027', '01.03.2027'], DomainException::class, 'ITEMS_ALIAS_PERIOD'],
	[[1, 'sku', 'OLD-1', '', '', str_repeat('x', 256)], DomainException::class, 'ITEMS_ALIAS_SOURCE_LONG'],
	[[1, 'sku', ' SKU-1 '], DomainException::class, 'ITEMS_ALIAS_CURRENT'], [[1, 'manufacturersku', 'OEM-1'], DomainException::class, 'ITEMS_ALIAS_CURRENT'],
	[[1, 'gtin', '4006381333931'], DomainException::class, 'ITEMS_ALIAS_CURRENT'],
	[[6, 'sku', 'OLD-6'], DomainException::class, 'ITEMS_ALIAS_ITEM_MISSING'], [[7, 'sku', 'OLD-7'], DomainException::class, 'ITEMS_ALIAS_ITEM_MISSING'], [[99, 'sku', 'OLD-99'], DomainException::class, 'ITEMS_ALIAS_ITEM_MISSING'],
] as [$arguments, $class, $message]) {
	check(refused(fn() => $aliases->add(...$arguments), $class, $message), 'Refused alias ' . json_encode($arguments));
}
check($rows() === [], 'A refused alias wrote data');

// Stored trimmed with dates, source and user; a duplicate on the same item is refused, the same value on another item is allowed.
$old = $aliases->add(1, 'sku', ' OLD-1 ', '01.01.2020', '2024-12-31', ' Preisliste 2024 ');
$aliases->add(1, 'gtin', '96385074');
$aliases->add(1, 'model', 'Kühler 12');
check($rows()[0] === ['clientid' => '7', 'itemid' => '1', 'type' => 'sku', 'value' => 'OLD-1', 'validfrom' => '2020-01-01', 'validuntil' => '2024-12-31', 'source' => 'Preisliste 2024', 'createdby' => '42', 'deleted' => '0'], 'Stored alias ' . json_encode($rows()));
check(refused(fn() => $aliases->add(1, 'sku', 'OLD-1'), DomainException::class, 'ITEMS_ALIAS_EXISTS'), 'A duplicate alias');
check(array_column($aliases->forItem(1), 'type') === ['gtin', 'model', 'sku'], 'Aliases not ordered by type');

// Matching: exactly one item, or none; an alias that names two items is ambiguous and never chosen.
check($aliases->resolve('sku', ' OLD-1 ') === 1 && $aliases->resolve('manufacturersku', 'OLD-1') === null && $aliases->resolve('model', 'Kühler 12') === 1, 'Alias matching');
check(refused(fn() => $aliases->resolve('serial', 'OLD-1'), InvalidArgumentException::class, 'ITEMS_ALIAS_INVALID'), 'Unknown alias type matched');
$second = $aliases->add(2, 'sku', 'OLD-1');
check(refused(fn() => $aliases->resolve('sku', 'OLD-1'), DomainException::class, 'ITEMS_ALIAS_AMBIGUOUS'), 'An ambiguous alias was resolved');
check($aliases->find('OLD-1') === [['itemid' => 1, 'type' => 'sku', 'value' => 'OLD-1'], ['itemid' => 2, 'type' => 'sku', 'value' => 'OLD-1']] && $aliases->find('OLD-1', 1) === [['itemid' => 1, 'type' => 'sku', 'value' => 'OLD-1']], 'Alias search');
$aliases->remove($second);
check($aliases->resolve('sku', 'OLD-1') === 1 && count($aliases->find('OLD-1')) === 1, 'A removed alias still matches');
check(refused(fn() => $aliases->remove($second), DomainException::class, 'ITEMS_ALIAS_NOT_FOUND'), 'A removed alias removed again');

// Other tenants and removed items: their aliases are neither listed, matched nor found, and cannot be removed.
$adapter->insert('itemalias', ['clientid' => 8, 'itemid' => 6, 'type' => 'sku', 'value' => 'FOREIGN-1', 'created' => date('Y-m-d H:i:s')]);
$foreign = (int)$adapter->lastInsertId();
check($aliases->find('FOREIGN-1') === [] && $aliases->resolve('sku', 'FOREIGN-1') === null && $aliases->forItem(6) === [], 'A foreign alias is visible');
check(refused(fn() => $aliases->remove($foreign), DomainException::class, 'ITEMS_ALIAS_NOT_FOUND') && $adapter->fetchOne('SELECT deleted FROM itemalias WHERE id = ?', [$foreign]) === '0', 'A foreign alias was removed');
$adapter->update('item', ['deleted' => 1], 'id = 3');
$adapter->insert('itemalias', ['clientid' => 7, 'itemid' => 3, 'type' => 'sku', 'value' => 'GONE-3', 'created' => date('Y-m-d H:i:s')]);
check($aliases->find('GONE-3') === [] && $aliases->resolve('sku', 'GONE-3') === null, 'An alias of a removed item matches');
// The foreign key keeps an alias on an item of its own tenant.
$crossed = false;
try { $adapter->insert('itemalias', ['clientid' => 7, 'itemid' => 6, 'type' => 'sku', 'value' => 'CROSS', 'created' => date('Y-m-d H:i:s')]); } catch(Zend_Db_Statement_Exception $error) { $crossed = str_contains($error->getMessage(), '1452'); }
check($crossed, 'The database stored an alias on an item of another tenant');

// Inside a caller's transaction (an import) the alias joins it: the caller's rollback leaves nothing behind.
$adapter->beginTransaction();
$aliases->add(2, 'sku', 'IMPORT-2');
check($adapter->getConnection()->inTransaction() && $aliases->resolve('sku', 'IMPORT-2') === 2, 'An alias inside a transaction committed it or is missing');
$adapter->rollBack();
check($aliases->resolve('sku', 'IMPORT-2') === null, 'An alias outlived the rollback of its transaction');

// A website reader only finds items of its tenant by alias and refuses everything else.
$site = new Items_Service_ItemAlias(8);
check($site->find('FOREIGN-1') === [['itemid' => 6, 'type' => 'sku', 'value' => 'FOREIGN-1']] && $site->find('OLD-1') === [], 'Website alias search');
foreach(['forItem' => fn() => $site->forItem(6), 'add' => fn() => $site->add(6, 'sku', 'X'), 'remove' => fn() => $site->remove($foreign), 'resolve' => fn() => $site->resolve('sku', 'FOREIGN-1'), 'itemOf' => fn() => $site->itemOf($foreign)] as $method => $call) {
	check(refused($call, LogicException::class, 'An item alias reader for a given tenant only finds items'), "The website reader allows $method");
}

// A child tenant works on the aliases of the tenant that owns the items.
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 3, 'modules' => ['items' => 7]]);
$aliases = new Items_Service_ItemAlias();
$aliases->add(2, 'model', 'Kühler 10');
check($adapter->fetchOne("SELECT clientid FROM itemalias WHERE itemid = 2 AND type = 'model'") === '7' && $aliases->resolve('model', 'Kühler 10') === 2, 'A child tenant writes aliases of another tenant');

echo "PASS item-alias-db ({$checks} checks)\n";
