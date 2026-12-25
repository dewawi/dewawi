<?php

// Run with: python3 tests/items/item-selection-db.py (isolated MariaDB only).
// Items_Service_ItemSelection: the items of a selection or of all matches of the item list filter.
if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if(!isset($argv[1]) || !str_starts_with($argv[1], '/tmp/dewawi-item-selection-db-')) {
	echo "SKIP: start the isolated database with python3 tests/items/item-selection-db.py\n";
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
function checkSelection(bool $condition, string $message): void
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
$bootstrap->exec('CREATE DATABASE dewawi_item_selection_test');
$bootstrap = null;

$adapter = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '',
	'dbname' => 'dewawi_item_selection_test', 'charset' => 'utf8mb4']);
$schema = file_get_contents($root . '/install/config/structure.sql');
foreach(['item', 'itemstock', 'category', 'tag', 'tagentity', 'permission', 'itemalias'] as $table) {
	if(!preg_match('/CREATE TABLE (?:IF NOT EXISTS )?`' . $table . '` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)) throw new RuntimeException('Missing schema for ' . $table);
	$adapter->query($match[0]);
}
Zend_Db_Table::setDefaultAdapter($adapter);
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0, 'modules' => []]);
Zend_Registry::set('User', ['id' => 42, 'clientid' => 7]);

// Item categories: 30 with the subcategory 31, and 32; the same tree exists for the foreign tenant 8.
foreach([[30, 0, 7], [31, 30, 7], [32, 0, 7], [33, 0, 8]] as [$id, $parent, $client]) {
	$adapter->insert('category', ['id' => $id, 'parentid' => $parent, 'type' => 'item', 'title' => 'Category ' . $id, 'activated' => 1, 'ordering' => $id, 'shopid' => 0, 'clientid' => $client]);
}
$item = static function(int $id, string $title, int $category, string $lifecycle, int $manufacturer, int $parent = 0, int $client = 7, int $deleted = 0) use ($adapter): void {
	$adapter->insert('item', ['id' => $id, 'sku' => 'SKU-' . $id, 'title' => $title, 'catid' => $category, 'lifecycle' => $lifecycle, 'manufacturerid' => $manufacturer,
		'parentid' => $parent, 'shopid' => 0, 'clientid' => $client, 'deleted' => $deleted]);
};
$item(1, 'Alpha pump', 30, 'active', 9);
$item(2, 'Beta pump', 31, 'phasing_out', 9);
$item(3, 'Gamma valve', 32, 'archived', 9);
$item(4, 'Alpha pump variant', 30, 'active', 0, 1);
$item(5, 'Deleted pump', 30, 'active', 9, 0, 7, 1);
$item(6, 'Foreign pump', 30, 'active', 9, 0, 8);
$item(7, 'Delta', 0, 'active', 0);
$adapter->insert('category', ['id' => 34, 'parentid' => 0, 'type' => 'series', 'title' => 'Series 34', 'activated' => 1, 'ordering' => 34, 'shopid' => 0, 'clientid' => 7]);
$adapter->update('item', ['seriesid' => 34], 'id = 2');
$adapter->insert('tag', ['id' => 40, 'module' => 'items', 'controller' => 'item', 'title' => 'Pilot', 'shopid' => 0, 'clientid' => 7]);
$adapter->insert('tagentity', ['tagid' => 40, 'entityid' => 7, 'module' => 'items', 'controller' => 'item', 'clientid' => 7]);

// The mutant restores the item list's behaviour for unknown categories; the run must then fail.
$selection = getenv('DEWAWI_SELECTION_MUTANT') === 'category' ? new class extends Items_Service_ItemSelection {
	protected function applyCategoryFilter($select, $catid, array $categories, array $filter, array $config): void { DEEC_List_Query::applyCategoryFilter($select, $catid, $categories, $filter, $config); }
} : new Items_Service_ItemSelection();
checkSelection(refused(fn() => $selection->resolve(['ids' => [1]], 10), InvalidArgumentException::class, 'MESSAGES_ACCESS_DENIED'), 'A selection without the permission to view items');
$adapter->insert('permission', ['userid' => 42, 'items' => json_encode(['item' => ['view']]), 'clientid' => 7]);

// All matches of a filter are exactly the matches of the item list for the same parameters.
$listIds = static function(array $params): array {
	$config = ['module' => 'items', 'controller' => 'item'] + Items_Model_Entity_Item::listConfig();
	[$items] = (new DEEC_List_Query())->fetch($params + ['_export' => true], [], $config);
	$ids = array_map(static fn($row) => (int)$row['id'], $items instanceof Traversable ? iterator_to_array($items) : (array)$items);
	sort($ids);
	return $ids;
};
$cases = [
	[['catid' => '30'], [1, 2, 4]],
	[['catid' => '31'], [2]],
	[['manufacturerid' => 9], [1, 2, 3]],
	[['manufacturerid' => 9, 'lifecycle' => 'current'], [1, 2]],
	[['keyword' => 'pump'], [1, 2, 4]],
	[['keyword' => 'pump', 'lifecycle' => 'phasing_out'], [2]],
	[['tagid' => 40], [7]],
	[['seriesid' => '34'], [2]],
	[[], [1, 2, 3, 4, 7]],
];
foreach($cases as [$params, $expected]) {
	$result = $selection->resolve(['filter' => $params], 100);
	checkSelection($result === ['ids' => $expected, 'total' => count($expected), 'limited' => false], 'Filter ' . json_encode($params) . ' gives ' . json_encode($result));
	checkSelection($listIds($params) === $expected, 'The item list differs for ' . json_encode($params) . ': ' . json_encode($listIds($params)));
}

// Selected ids: foreign, deleted and invalid ids are dropped; variants on request, without duplicates.
checkSelection($selection->resolve(['ids' => [3, 1, 6, 5, 0, -1, 'x', 1]], 10) === ['ids' => [1, 3], 'total' => 2, 'limited' => false], 'Foreign, deleted or invalid ids are selected');
checkSelection($selection->resolve(['ids' => []], 10) === ['ids' => [], 'total' => 0, 'limited' => false], 'An empty selection');
checkSelection($selection->resolve(['ids' => [1]], 10, true) === ['ids' => [1, 4], 'total' => 2, 'limited' => false], 'Variants of a selected item are missing');
checkSelection($selection->resolve(['ids' => [1, 4]], 10, true) === ['ids' => [1, 4], 'total' => 2, 'limited' => false], 'A selected variant is counted twice');
checkSelection($selection->resolve(['filter' => ['manufacturerid' => 9]], 10, true)['ids'] === [1, 2, 3, 4], 'Variants of filter matches are missing');

// A category or series the tenant does not have selects nothing, although the item list then shows everything.
foreach([['catid' => '999'], ['seriesid' => '999'], ['catid' => '33'], ['seriesid' => '30']] as $params) {
	checkSelection($selection->resolve(['filter' => $params], 100) === ['ids' => [], 'total' => 0, 'limited' => false], 'An unknown category widens the selection: ' . json_encode($params));
}
checkSelection($listIds(['catid' => '999']) === [1, 2, 3, 4, 7], 'The item list changed for unknown categories');
// Filter values other than single values are refused before any query.
foreach([['brandid' => [1, 2]], ['catid' => ['30']], ['keyword' => ['pump']]] as $params) {
	checkSelection(refused(fn() => $selection->resolve(['filter' => $params], 100), InvalidArgumentException::class, 'Invalid item selection'), 'A list value is accepted: ' . json_encode($params));
}

// Above the limit nothing is returned, only the count.
checkSelection($selection->resolve(['ids' => [1, 2, 3, 3]], 2) === ['ids' => [], 'total' => 3, 'limited' => true], 'Selected ids above the limit');
checkSelection($selection->resolve(['filter' => ['catid' => '30']], 2) === ['ids' => [], 'total' => 3, 'limited' => true], 'A selection above the limit returns ids');
checkSelection(refused(fn() => $selection->resolve(['ids' => [1], 'filter' => []], 10), InvalidArgumentException::class, 'Invalid item selection')
	&& refused(fn() => $selection->resolve(['filter' => 'catid=30'], 10), InvalidArgumentException::class, 'Invalid item selection')
	&& refused(fn() => $selection->resolve([], 10), InvalidArgumentException::class, 'Invalid item selection')
	&& refused(fn() => $selection->resolve(['ids' => [1]], 0), InvalidArgumentException::class, 'Invalid item selection limit'), 'An invalid selection is accepted');

// Locking is for writers: with the edit permission, inside a transaction, in the tenant.
checkSelection(refused(fn() => $selection->lock([1]), InvalidArgumentException::class, 'MESSAGES_ACCESS_DENIED'), 'Locking without the edit permission');
$adapter->update('permission', ['items' => json_encode(['item' => ['view', 'edit']])], 'userid = 42');
checkSelection(refused(fn() => $selection->lock([1]), LogicException::class, 'Lock the item selection inside a transaction'), 'Locking outside a transaction');
checkSelection(refused(fn() => $selection->lock(range(1, Items_Service_ItemSelection::LOCK_LIMIT + 1)), InvalidArgumentException::class, 'Too many items to lock at once'), 'Locking more than the lock limit');
$adapter->beginTransaction();
checkSelection($selection->lock([3, 1, 6, 5, 1]) === [1, 3], 'Locking includes foreign or deleted items');
$adapter->commit();

// Another tenant resolves its own items only.
Zend_Registry::set('Client', ['id' => 8, 'parentid' => 0, 'modules' => []]);
Zend_Registry::set('User', ['id' => 43, 'clientid' => 8]);
$adapter->insert('permission', ['userid' => 43, 'items' => json_encode(['item' => ['view']]), 'clientid' => 8]);
checkSelection($selection->resolve(['filter' => ['manufacturerid' => 9]], 10)['ids'] === [6] && $selection->resolve(['ids' => [1, 6]], 10)['ids'] === [6], 'Another tenant\'s items are selected');
// A foreign category selects nothing, while the item list of that tenant shows its own items.
checkSelection($selection->resolve(['filter' => ['catid' => '30']], 10)['ids'] === [] && $listIds(['catid' => '30']) === [6], 'A foreign category widens the selection');

// The child tenant of a parent works on the items of the tenant that owns items.
Zend_Registry::set('Client', ['id' => 9, 'parentid' => 7, 'modules' => ['items' => 7]]);
Zend_Registry::set('User', ['id' => 44, 'clientid' => 9]);
$adapter->insert('permission', ['userid' => 44, 'items' => json_encode(['item' => ['view']]), 'clientid' => 9]);
checkSelection($selection->resolve(['filter' => ['catid' => '30']], 10)['ids'] === [1, 2, 4], 'The child tenant does not see the items of the owner');

checkSelection((int)$adapter->fetchOne('SELECT COUNT(*) FROM item') === 7, 'Resolving changed items');
echo "PASS: {$checks} item selection checks (list parity, categories with subcategories, unknown categories select nothing, manufacturer, status, tags, ids, variants, limit, lock, rights, tenants)\n";
