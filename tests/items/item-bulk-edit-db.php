<?php

// Run with: python3 tests/items/item-bulk-edit-db.py (isolated MariaDB only).
// Items_Service_BulkEdit: preview and apply of bulk changes of status, end-of-sale date, brand, series, technical product group, approvals and the usual supplier.
if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if(!isset($argv[1]) || !str_starts_with($argv[1], '/tmp/dewawi-item-bulk-edit-db-')) {
	echo "SKIP: start the isolated database with python3 tests/items/item-bulk-edit-db.py\n";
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
function checkBulk(bool $condition, string $message): void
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
$bootstrap->exec('CREATE DATABASE dewawi_item_bulk_edit_test');
$bootstrap = null;

$adapter = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '',
	'dbname' => 'dewawi_item_bulk_edit_test', 'charset' => 'utf8mb4']);
$schema = file_get_contents($root . '/install/config/structure.sql');
foreach(['item', 'itemstock', 'category', 'tag', 'tagentity', 'permission', 'brand', 'itemlifecyclelog', 'itemalias', 'client', 'contact', 'itemsupplier'] as $table) {
	if(!preg_match('/CREATE TABLE IF NOT EXISTS `' . $table . '` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)
		&& !preg_match('/CREATE TABLE `' . $table . '` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)) throw new RuntimeException('Missing schema for ' . $table);
	$adapter->query($match[0]);
}
Zend_Db_Table::setDefaultAdapter($adapter);
Zend_Session::$_unitTestEnabled = true;
// The front controller registers the action helpers; the service uses the editor lock rule of the Access helper.
Zend_Controller_Action_HelperBroker::addPath($root . '/application/controllers/helpers', 'Application_Controller_Action_Helper_');
foreach([7, 8] as $tenant) $adapter->insert('client', ['id' => $tenant, 'parentid' => 0]);
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0, 'modules' => []]);
Zend_Registry::set('User', ['id' => 42, 'clientid' => 7]);

// Brand 50 and the series 34 of the tenant; brand 51 is foreign, series 35 inactive.
$adapter->insert('brand', ['id' => 50, 'name' => 'Brand fifty', 'clientid' => 7]);
$adapter->insert('brand', ['id' => 51, 'name' => 'Foreign brand', 'clientid' => 8]);
foreach([[30, 'item', 1, 7], [34, 'series', 1, 7], [35, 'series', 0, 7]] as [$id, $type, $active, $client]) {
	$adapter->insert('category', ['id' => $id, 'parentid' => 0, 'type' => $type, 'title' => 'Category ' . $id, 'activated' => $active, 'ordering' => $id, 'shopid' => 0, 'clientid' => $client]);
}
$item = static function(int $id, string $lifecycle, ?int $brand, int $parent = 0, int $client = 7, int $deleted = 0, int $manufacturer = 9) use ($adapter): void {
	$adapter->insert('item', ['id' => $id, 'sku' => 'SKU-' . $id, 'title' => 'Item ' . $id, 'catid' => 30, 'lifecycle' => $lifecycle, 'brandid' => $brand, 'manufacturerid' => $manufacturer,
		'parentid' => $parent, 'shopid' => 0, 'clientid' => $client, 'deleted' => $deleted]);
};
$item(1, 'active', null);
$item(2, 'phasing_out', 50);
$item(3, 'archived', null);
$item(4, 'active', null, 1);
$item(5, 'active', null, 0, 7, 1);
$item(6, 'active', null, 0, 8);
$item(8, 'active', null, 1, 7, 0, 0);
$adapter->insert('itemstock', ['itemid' => 1, 'warehouseid' => 1, 'quantity' => 7, 'clientid' => 7]);
$stock = static fn(): array => $adapter->fetchAll('SELECT * FROM itemstock ORDER BY id');
$stockBefore = $stock();
// Item 3 is open in the editor of user 99.
$adapter->update('item', ['locked' => 99, 'lockedtime' => date('Y-m-d H:i:s')], 'id = 3');

$state = static fn(): array => $adapter->fetchAll('SELECT id, lifecycle, discontinuedate, brandid, seriesid, modifiedby FROM item ORDER BY id');
$log = static fn(): array => $adapter->fetchAll('SELECT itemid, previous, lifecycle, source, createdby, clientid FROM itemlifecyclelog ORDER BY id');
$session = new Zend_Session_Namespace('ItemBulkEditTest');
$bulk = new Items_Service_BulkEdit($session);
$scope = ['ids' => [1, 2, 3, 4, 5, 6]];
$change = ['lifecycle' => 'discontinued', 'discontinuedate' => '01.03.2027', 'brandid' => '50'];

// Only users who may edit items plan or apply a bulk change.
checkBulk(refused(fn() => $bulk->preview($scope, $change), InvalidArgumentException::class, 'MESSAGES_ACCESS_DENIED'), 'A preview without any item permission');
$adapter->insert('permission', ['userid' => 42, 'items' => json_encode(['item' => ['view']]), 'clientid' => 7]);
checkBulk(refused(fn() => $bulk->preview($scope, $change), InvalidArgumentException::class, 'MESSAGES_ACCESS_DENIED'), 'A preview with the view permission only');
checkBulk(refused(fn() => $bulk->apply('x'), InvalidArgumentException::class, 'MESSAGES_ACCESS_DENIED'), 'Applying with the view permission only');
$adapter->update('permission', ['items' => json_encode(['item' => ['view', 'edit']])], 'userid = 42');

// Invalid target values, references of other tenants, inactive series and other shapes are refused before anything is planned.
foreach([
	[['lifecycle' => 'bogus'], 'ITEMS_BULK_INVALID'], [['lifecycle' => ['active']], 'ITEMS_BULK_INVALID'], [['brandid' => '51'], 'ITEMS_BULK_INVALID'],
	[['brandid' => '5x'], 'ITEMS_BULK_INVALID'], [['brandid' => '-1'], 'ITEMS_BULK_INVALID'], [['seriesid' => '35'], 'ITEMS_BULK_INVALID'], [['seriesid' => '30'], 'ITEMS_BULK_INVALID'],
	[['discontinuedate' => '31.02.2027'], 'ITEMS_BULK_DATE_INVALID'], [['discontinuedate' => '2027-3-1'], 'ITEMS_BULK_DATE_INVALID'], [['discontinuedate' => 'invalid'], 'ITEMS_BULK_DATE_INVALID'],
	[[], 'ITEMS_BULK_NOTHING'], [['lifecycle' => '', 'brandid' => ' '], 'ITEMS_BULK_NOTHING'],
] as [$values, $message]) {
	checkBulk(refused(fn() => $bulk->preview($scope, $values), InvalidArgumentException::class, $message), 'Refused input ' . json_encode($values));
}
checkBulk(refused(fn() => $bulk->preview(['ids' => [[5]]], $change), InvalidArgumentException::class, 'Invalid item selection'), 'A non-scalar id is refused');
checkBulk(refused(fn() => $bulk->preview(['ids' => [5, 6]], $change), DomainException::class, 'ITEMS_BULK_EMPTY'), 'Deleted and foreign items select nothing');
checkBulk(refused(fn() => $bulk->preview(['ids' => range(1, Items_Service_BulkEdit::LIMIT + 1)], $change), DomainException::class, 'ITEMS_BULK_TOO_MANY'), 'More items than the limit');
checkBulk(refused(fn() => $bulk->preview(['filter' => ['keyword' => ['x']]], $change), InvalidArgumentException::class, 'Invalid item selection'), 'A non-scalar filter value');
$before = $state();

// The preview plans the changes only: no write, the locked item skipped, the variant without brand, its siblings following.
$preview = $bulk->preview($scope, $change);
$plan = $preview['plan'];
checkBulk($state() === $before && $log() === [], 'The preview wrote data');
checkBulk(array_keys($plan['changes']) === [1, 2, 4], 'Planned items ' . json_encode(array_keys($plan['changes'])));
checkBulk($plan['changes'][1] === ['lifecycle' => ['active', 'discontinued'], 'discontinuedate' => [null, '2027-03-01'], 'brandid' => [null, 50]], 'Changes of the main item ' . json_encode($plan['changes'][1]));
checkBulk($plan['changes'][2] === ['lifecycle' => ['phasing_out', 'discontinued'], 'discontinuedate' => [null, '2027-03-01']], 'An unchanged brand is no change');
checkBulk($plan['changes'][4] === ['lifecycle' => ['active', 'discontinued'], 'discontinuedate' => [null, '2027-03-01']], 'A variant takes no brand of its own');
checkBulk($plan['skipped'] === [3 => 'locked'] && $plan['unchanged'] === [] && $plan['variants'] === [1 => [4, 8]], 'Skipped, unchanged and variants ' . json_encode([$plan['skipped'], $plan['unchanged'], $plan['variants']]));
checkBulk($plan['items'][1] === ['SKU-1', 'Item 1'] && !isset($plan['items'][5]) && !isset($plan['items'][6]), 'Item labels of the plan');
checkBulk(strlen($preview['token']) === 64 && $session->plan['token'] === $preview['token'], 'The preview keeps its token');

// Only the token of the preview applies it, once.
checkBulk(refused(fn() => $bulk->apply(''), DomainException::class, 'ITEMS_BULK_EXPIRED'), 'An empty token');
checkBulk(refused(fn() => $bulk->apply(str_repeat('0', 64)), DomainException::class, 'ITEMS_BULK_EXPIRED'), 'A wrong token');
checkBulk($state() === $before, 'A refused token wrote data');
$result = $bulk->apply($preview['token']);
checkBulk($result === ['changed' => 3, 'variants' => 2, 'skipped' => 1, 'created' => 0], 'Apply result ' . json_encode($result));
$after = array_column($state(), null, 'id');
checkBulk($after[1]['lifecycle'] === 'discontinued' && $after[1]['discontinuedate'] === '2027-03-01' && (int)$after[1]['brandid'] === 50 && (int)$after[1]['modifiedby'] === 42, 'Main item written');
checkBulk($after[2]['lifecycle'] === 'discontinued' && (int)$after[2]['brandid'] === 50, 'Second item written');
checkBulk($after[4]['lifecycle'] === 'discontinued' && (int)$after[4]['brandid'] === 50 && $after[8]['lifecycle'] === 'active' && (int)$after[8]['brandid'] === 50 && $after[8]['discontinuedate'] === null, 'Variants follow the brand, keep their own status');
checkBulk($after[3] == array_column($before, null, 'id')[3] && $after[5] == array_column($before, null, 'id')[5] && $after[6] == array_column($before, null, 'id')[6], 'Locked, deleted and foreign items unchanged');
checkBulk($log() === [
	['itemid' => '1', 'previous' => 'active', 'lifecycle' => 'discontinued', 'source' => 'bulk', 'createdby' => '42', 'clientid' => '7'],
	['itemid' => '2', 'previous' => 'phasing_out', 'lifecycle' => 'discontinued', 'source' => 'bulk', 'createdby' => '42', 'clientid' => '7'],
	['itemid' => '4', 'previous' => 'active', 'lifecycle' => 'discontinued', 'source' => 'bulk', 'createdby' => '42', 'clientid' => '7'],
], 'Status log ' . json_encode($log()));
checkBulk(refused(fn() => $bulk->apply($preview['token']), DomainException::class, 'ITEMS_BULK_EXPIRED'), 'A token applies once');

// A change after the preview refuses the whole plan; nothing is written and the preview has to be shown again.
$before = $state();
$logBefore = $log();
$preview = $bulk->preview(['ids' => [1, 2]], ['lifecycle' => 'archived', 'seriesid' => '34']);
$adapter->update('item', ['lifecycle' => 'archived'], 'id = 2');
checkBulk(refused(fn() => $bulk->apply($preview['token']), DomainException::class, 'ITEMS_BULK_CHANGED'), 'A changed item refuses the plan');
$expected = array_column($before, null, 'id');
$expected[2]['lifecycle'] = 'archived';
checkBulk(array_column($state(), null, 'id') == $expected && $log() === $logBefore, 'A refused plan wrote data');
checkBulk(refused(fn() => $bulk->apply($preview['token']), DomainException::class, 'ITEMS_BULK_EXPIRED'), 'A refused plan is gone');
// So does an editor lock taken after the preview.
$preview = $bulk->preview(['ids' => [1]], ['seriesid' => '34']);
$adapter->update('item', ['locked' => 99, 'lockedtime' => date('Y-m-d H:i:s')], 'id = 1');
checkBulk(refused(fn() => $bulk->apply($preview['token']), DomainException::class, 'ITEMS_BULK_CHANGED'), 'A new editor lock refuses the plan');
$adapter->update('item', ['locked' => 0, 'lockedtime' => null], 'id = 1');

// Expired previews and previews of another user or tenant do not apply.
$preview = $bulk->preview(['ids' => [1]], ['seriesid' => '34']);
$session->plan = ['expires' => time() - 1] + $session->plan;
checkBulk(refused(fn() => $bulk->apply($preview['token']), DomainException::class, 'ITEMS_BULK_EXPIRED'), 'An expired preview');
$preview = $bulk->preview(['ids' => [1]], ['seriesid' => '34']);
$adapter->insert('permission', ['userid' => 43, 'items' => json_encode(['item' => ['view', 'edit']]), 'clientid' => 7]);
Zend_Registry::set('User', ['id' => 43, 'clientid' => 7]);
checkBulk(refused(fn() => (new Items_Service_BulkEdit($session))->apply($preview['token']), DomainException::class, 'ITEMS_BULK_EXPIRED'), 'Another user applies the preview');
Zend_Registry::set('User', ['id' => 42, 'clientid' => 7]);

// Series, removal of brand and date, variants selected alone and all filter matches.
$preview = $bulk->preview(['ids' => [8]], ['brandid' => '0', 'seriesid' => '34']);
checkBulk($preview['plan']['changes'] === [] && $preview['plan']['skipped'] === [8 => 'variant'], 'A variant alone takes no brand or series');
$bulk->apply($preview['token']);
checkBulk((int)array_column($state(), null, 'id')[8]['brandid'] === 50, 'A skipped variant unchanged');
$preview = $bulk->preview(['filter' => ['manufacturerid' => '9', 'lifecycle' => 'all', 'catid' => 'all']], ['brandid' => '0', 'discontinuedate' => 'clear', 'seriesid' => '34']);
checkBulk(array_keys($preview['plan']['changes']) === [1, 2, 4] && $preview['plan']['skipped'] === [3 => 'locked'] && $preview['plan']['changes'][4] === ['discontinuedate' => ['2027-03-01', null]], 'All filter matches ' . json_encode([array_keys($preview['plan']['changes']), $preview['plan']['skipped']]));
checkBulk($preview['plan']['changes'][1] === ['discontinuedate' => ['2027-03-01', null], 'brandid' => [50, null], 'seriesid' => [null, 34]], 'Clearing changes ' . json_encode($preview['plan']['changes'][1]));
$bulk->apply($preview['token']);
$after = array_column($state(), null, 'id');
checkBulk($after[1]['brandid'] === null && $after[1]['discontinuedate'] === null && (int)$after[1]['seriesid'] === 34 && $after[8]['brandid'] === null && (int)$after[8]['seriesid'] === 34 && $after[4]['discontinuedate'] === null && $after[8]['discontinuedate'] === null, 'Cleared values and following variants');
checkBulk(count($log()) === 3, 'No status change, no status log');

// A child tenant works on the items of the tenant that owns them; the request plugin has set that tenant as the client.
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 3, 'modules' => ['items' => 7]]);
$preview = $bulk->preview(['ids' => [1]], ['lifecycle' => 'archived']);
checkBulk(array_keys($preview['plan']['changes']) === [1], 'A child tenant plans the items of the owner');
$bulk->apply($preview['token']);
checkBulk(array_column($state(), null, 'id')[1]['lifecycle'] === 'archived', 'A child tenant writes the items of the owner');
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0, 'modules' => []]);

// The archive page is a choice of each item, also of a variant; only 0 and 1 are accepted, and nothing else changes.
foreach(['2', 'yes', '-1', ' 1x'] as $value) checkBulk(refused(fn() => $bulk->preview(['ids' => [1]], ['archivepublic' => $value]), InvalidArgumentException::class, 'ITEMS_BULK_INVALID'), 'Archive page value ' . json_encode($value));
checkBulk(refused(fn() => $bulk->preview(['ids' => [1]], ['archivepublic' => ['1']]), InvalidArgumentException::class, 'ITEMS_BULK_INVALID'), 'A non-scalar archive page value');
$archive = static fn(): array => array_map('intval', $adapter->fetchPairs('SELECT id, archivepublic FROM item WHERE id IN (1, 2, 4) ORDER BY id'));
$before = $state();
$logged = count($log());
$preview = $bulk->preview(['ids' => [1, 2, 4]], ['archivepublic' => '1']);
checkBulk($preview['plan']['changes'] === [1 => ['archivepublic' => [0, 1]], 2 => ['archivepublic' => [0, 1]], 4 => ['archivepublic' => [0, 1]]] && $preview['plan']['variants'] === [], 'Archive page plan ' . json_encode($preview['plan']));
checkBulk($archive() === [1 => 0, 2 => 0, 4 => 0], 'The archive page preview wrote data');
$bulk->apply($preview['token']);
$after = array_column($state(), null, 'id');
checkBulk($archive() === [1 => 1, 2 => 1, 4 => 1] && $after[1]['lifecycle'] === $before[0]['lifecycle'] && $after[1]['modifiedby'] === '42' && count($log()) === $logged, 'Publishing the archive page ' . json_encode($archive()));
$preview = $bulk->preview(['ids' => [1, 2]], ['archivepublic' => '1']);
checkBulk($preview['plan']['changes'] === [] && $preview['plan']['unchanged'] === [1, 2], 'An archive page already published is no change');
$preview = $bulk->preview(['ids' => [2]], ['archivepublic' => '0']);
$bulk->apply($preview['token']);
checkBulk($archive() === [1 => 1, 2 => 0, 4 => 1], 'Withdrawing the archive page ' . json_encode($archive()));

// Purchase and sales approval: blocked is 0, allowed NULL as on the item page (a stored 1 is already allowed); each item and
// variant keeps its own approval, a main item passes nothing to its variants, and only 'allow' and '0' are accepted.
foreach(['1', 'yes', '', ' 0x'] as $value) if($value !== '') checkBulk(refused(fn() => $bulk->preview(['ids' => [1]], ['salesenabled' => $value]), InvalidArgumentException::class, 'ITEMS_BULK_INVALID'), 'Approval value ' . json_encode($value));
$trade = static fn(): array => $adapter->fetchAll('SELECT id, purchaseenabled, salesenabled FROM item WHERE id IN (1, 2, 4, 8) ORDER BY id');
$adapter->update('item', ['purchaseenabled' => 1], 'id = 2');
$before = $state();
$logged = count($log());
$preview = $bulk->preview(['ids' => [1, 2, 4]], ['salesenabled' => '0', 'purchaseenabled' => 'allow']);
checkBulk($preview['plan']['changes'] === [1 => ['salesenabled' => [null, 0]], 2 => ['salesenabled' => [null, 0]], 4 => ['salesenabled' => [null, 0]]] && $preview['plan']['variants'] === [], 'Approval plan ' . json_encode($preview['plan']));
$bulk->apply($preview['token']);
checkBulk($trade() === [['id' => '1', 'purchaseenabled' => null, 'salesenabled' => '0'], ['id' => '2', 'purchaseenabled' => '1', 'salesenabled' => '0'], ['id' => '4', 'purchaseenabled' => null, 'salesenabled' => '0'], ['id' => '8', 'purchaseenabled' => null, 'salesenabled' => null]]
	&& array_map(static fn(array $row): array => array_diff_key($row, ['modifiedby' => 0]), $state()) == array_map(static fn(array $row): array => array_diff_key($row, ['modifiedby' => 0]), $before) && count($log()) === $logged, 'Blocking for sale ' . json_encode($trade()));
$preview = $bulk->preview(['ids' => [1, 8]], ['salesenabled' => 'allow', 'purchaseenabled' => '0']);
checkBulk($preview['plan']['changes'] === [1 => ['purchaseenabled' => [null, 0], 'salesenabled' => [0, null]], 8 => ['purchaseenabled' => [null, 0]]], 'Allowing again, a variant alone ' . json_encode($preview['plan']['changes']));
$bulk->apply($preview['token']);
checkBulk(array_column($trade(), null, 'id')[1] === ['id' => '1', 'purchaseenabled' => '0', 'salesenabled' => null] && array_column($trade(), null, 'id')[8]['purchaseenabled'] === '0', 'Allowed again ' . json_encode($trade()));

// The usual supplier: a contact of the tenant becomes the usual supplier of each item; an item without it as supplier gets
// a row without price or order number, an existing row only the mark. Rows, prices and the items themselves stay; foreign,
// removed or unknown contacts and users without purchase price edit and contact view rights are refused.
foreach([11 => [7, 0], 12 => [7, 0], 13 => [7, 1], 16 => [8, 0]] as $id => [$client, $deleted]) $adapter->insert('contact', ['id' => $id, 'contactid' => 1000 + $id, 'name1' => 'Lieferant ' . $id, 'catid' => 0, 'clientid' => $client, 'deleted' => $deleted]);
$adapter->insert('itemsupplier', ['itemid' => 1, 'contactid' => 12, 'suppliersku' => 'A-1', 'isdefault' => 1, 'cost' => 5, 'currency' => 'EUR', 'clientid' => 7, 'deleted' => 0, 'created' => '2026-12-01 08:00:00']);
$adapter->insert('itemsupplier', ['itemid' => 2, 'contactid' => 11, 'suppliersku' => 'B-2', 'isdefault' => 0, 'cost' => 3, 'currency' => 'EUR', 'deliverydays' => 4, 'clientid' => 7, 'deleted' => 0, 'created' => '2026-12-01 08:00:00']);
$suppliers = static fn(): array => $adapter->fetchAll('SELECT itemid, contactid, suppliersku, isdefault, cost, currency, minorderqty, deliverydays, validfrom, validuntil, notes, clientid, deleted FROM itemsupplier ORDER BY id');
$supplierRows = $suppliers();
$permit = static fn(array $items, array $contacts) => $adapter->update('permission', ['items' => json_encode($items), 'contacts' => json_encode($contacts)], 'userid = 42');
$permit(['item' => ['view', 'edit'], 'purchaseprice' => ['view']], ['contact' => ['view']]);
checkBulk(refused(fn() => $bulk->preview(['ids' => [1]], ['supplier' => '11']), InvalidArgumentException::class, 'MESSAGES_ACCESS_DENIED'), 'A usual supplier without the purchase price edit right');
$permit(['item' => ['view', 'edit'], 'purchaseprice' => ['view', 'edit']], []);
checkBulk(refused(fn() => $bulk->preview(['ids' => [1]], ['supplier' => '11']), InvalidArgumentException::class, 'MESSAGES_ACCESS_DENIED'), 'A usual supplier without the contact view right');
$permit(['item' => ['view', 'edit'], 'purchaseprice' => ['view', 'edit']], ['contact' => ['view']]);
foreach(['16', '13', '99', '0', 'x', ' 11x', ['11']] as $value) checkBulk(refused(fn() => $bulk->preview(['ids' => [1]], ['supplier' => $value]), InvalidArgumentException::class, 'ITEMS_BULK_INVALID'), 'Supplier value ' . json_encode($value));
checkBulk($suppliers() === $supplierRows, 'A refused supplier wrote supplier rows');
$items = static fn(): array => $adapter->fetchAll('SELECT * FROM item ORDER BY id');
$itemsBefore = $items();
$preview = $bulk->preview(['ids' => [1, 2, 4, 6]], ['supplier' => ' 11 ']);
checkBulk($preview['plan']['changes'] === [1 => ['supplier' => [12, 11]], 2 => ['supplier' => [null, 11]], 4 => ['supplier' => [null, 11]]] && $preview['plan']['created'] === [1, 4] && $preview['plan']['variants'] === [], 'Supplier plan ' . json_encode($preview['plan']));
checkBulk($suppliers() === $supplierRows, 'The supplier preview wrote data');
// A supplier row added after the preview changes the plan: nothing is written.
$adapter->insert('itemsupplier', ['itemid' => 4, 'contactid' => 11, 'isdefault' => 0, 'clientid' => 7, 'deleted' => 0, 'created' => '2026-12-01 08:00:00']);
checkBulk(refused(fn() => $bulk->apply($preview['token']), DomainException::class, 'ITEMS_BULK_CHANGED'), 'A supplier row added after the preview');
$adapter->delete('itemsupplier', 'itemid = 4');
checkBulk($suppliers() === $supplierRows, 'A changed supplier plan wrote data');
$preview = $bulk->preview(['ids' => [1, 2, 4, 6]], ['supplier' => '11']);
$result = $bulk->apply($preview['token']);
$after = $suppliers();
$new = ['contactid' => '11', 'suppliersku' => null, 'isdefault' => '1', 'cost' => null, 'currency' => null, 'minorderqty' => null, 'deliverydays' => null, 'validfrom' => null, 'validuntil' => null, 'notes' => null, 'clientid' => '7', 'deleted' => '0'];
checkBulk($result['changed'] === 3 && $result['created'] === 2 && count($after) === 4
	&& $after[0] === array_replace($supplierRows[0], ['isdefault' => '0']) && $after[1] === array_replace($supplierRows[1], ['isdefault' => '1'])
	&& $after[2] === ['itemid' => '1'] + $new && $after[3] === ['itemid' => '4'] + $new, 'Setting the usual supplier ' . json_encode([$result, $after]));
checkBulk($items() === $itemsBefore && $stock() === $stockBefore, 'Setting the usual supplier changed items or stock');
$preview = $bulk->preview(['ids' => [1, 2, 4]], ['supplier' => '11']);
checkBulk($preview['plan']['changes'] === [] && $preview['plan']['created'] === [] && $preview['plan']['unchanged'] === [1, 2, 4], 'The usual supplier already set is no change');
$preview = $bulk->preview(['ids' => [1]], ['supplier' => '12', 'salesenabled' => '0']);
$result = $bulk->apply($preview['token']);
checkBulk($result['created'] === 0 && array_column($suppliers(), 'isdefault') === ['1', '1', '0', '1'] && count($suppliers()) === 4 && $adapter->fetchOne('SELECT salesenabled FROM item WHERE id = 1') === '0', 'Supplier with another field ' . json_encode($suppliers()));

// The technical product group: only an active group of type technical of the tenant; foreign, inactive and other category
// types are refused. Each variant keeps its own group, a main item passes nothing on; locked and foreign items stay unchanged.
foreach([[36, 7, 1], [37, 8, 1], [38, 7, 0]] as [$id, $client, $active]) $adapter->insert('category', ['id' => $id, 'parentid' => 0, 'type' => 'technical', 'title' => 'Group ' . $id, 'activated' => $active, 'ordering' => $id, 'shopid' => 0, 'clientid' => $client]);
$groups = static fn(): array => $adapter->fetchPairs('SELECT id, techgroupid FROM item ORDER BY id');
$groupsBefore = $groups();
foreach(['37', '38', '34', '30', '99', '3x', '-1', ['36']] as $value) checkBulk(refused(fn() => $bulk->preview(['ids' => [1]], ['techgroupid' => $value]), InvalidArgumentException::class, 'ITEMS_BULK_INVALID'), 'Group value ' . json_encode($value));
checkBulk($groups() === $groupsBefore, 'A refused group wrote data');
$adapter->update('item', ['locked' => 99, 'lockedtime' => date('Y-m-d H:i:s')], 'id = 2');
$preview = $bulk->preview(['ids' => [1, 2, 6]], ['techgroupid' => '36']);
checkBulk($preview['plan']['changes'] === [1 => ['techgroupid' => [null, 36]]] && $preview['plan']['skipped'] === [2 => 'locked'] && $preview['plan']['variants'] === [] && !isset($preview['plan']['items'][6]), 'Group plan ' . json_encode($preview['plan']));
checkBulk($groups() === $groupsBefore, 'The group preview wrote data');
// A group removed after the preview is refused when applying; nothing is written.
$adapter->update('category', ['deleted' => 1], 'id = 36');
$fresh = new Items_Service_BulkEdit($session);
checkBulk(refused(fn() => $fresh->apply($preview['token']), InvalidArgumentException::class, 'ITEMS_BULK_INVALID'), 'A group removed after the preview');
checkBulk($groups() === $groupsBefore, 'A removed group wrote data');
$adapter->update('category', ['deleted' => 0], 'id = 36');
$fresh = new Items_Service_BulkEdit($session);
$preview = $fresh->preview(['ids' => [1, 2, 6]], ['techgroupid' => '36']);
$result = $fresh->apply($preview['token']);
$after = $groups();
checkBulk($result['changed'] === 1 && $result['variants'] === 0 && $after[1] === '36' && $after[2] === null && $after[4] === null && $after[6] === null, 'Setting the group ' . json_encode([$result, $after]));
$adapter->update('item', ['locked' => 0, 'lockedtime' => null], 'id = 2');
// The list filter selects items of a group or without one; a variant is chosen on its own.
$preview = $fresh->preview(['filter' => ['techgroupid' => 'none', 'lifecycle' => 'all', 'catid' => 'all']], ['techgroupid' => '36']);
checkBulk(!isset($preview['plan']['changes'][1]) && isset($preview['plan']['changes'][2], $preview['plan']['changes'][4]) && !isset($preview['plan']['items'][6]), 'Items without a group ' . json_encode(array_keys($preview['plan']['changes'])));
$fresh->apply($preview['token']);
$preview = $fresh->preview(['filter' => ['techgroupid' => '36', 'lifecycle' => 'all', 'catid' => 'all']], ['techgroupid' => '0']);
$result = $fresh->apply($preview['token']);
$after = $groups();
checkBulk($result['changed'] >= 3 && $after[1] === null && $after[2] === null && $after[4] === null && $after[6] === null, 'Removing the group by the filter ' . json_encode([$result, $after]));

// Status changes and every other bulk change never book stock.
checkBulk($stock() === $stockBefore, 'A bulk change changed stock');

echo "PASS item-bulk-edit-db ({$checks} checks)\n";
