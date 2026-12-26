<?php

// Run with: python3 tests/items/item-relation-db.py (isolated MariaDB only).
// Items_Service_ItemRelation: relations between items of one tenant, their confirmation, validity and checks.
if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if(!isset($argv[1]) || !str_starts_with($argv[1], '/tmp/dewawi-item-relation-db-')) {
	echo "SKIP: start the isolated database with python3 tests/items/item-relation-db.py\n";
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
$bootstrap->exec('CREATE DATABASE dewawi_item_relation_test');
$bootstrap = null;

$adapter = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '',
	'dbname' => 'dewawi_item_relation_test', 'charset' => 'utf8mb4']);
$schema = file_get_contents($root . '/install/config/structure.sql');
foreach(['client', 'item', 'permission', 'itemrelation', 'itemstock'] as $table) {
	if(!preg_match('/CREATE TABLE IF NOT EXISTS `' . $table . '` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)
		&& !preg_match('/CREATE TABLE `' . $table . '` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)) throw new RuntimeException('Missing schema for ' . $table);
	$adapter->query($match[0]);
}
Zend_Db_Table::setDefaultAdapter($adapter);
$adapter->insert('client', ['id' => 7]);
$adapter->insert('client', ['id' => 8]);
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0, 'modules' => []]);
Zend_Registry::set('User', ['id' => 42, 'clientid' => 7]);

$item = static function(int $id, string $lifecycle = 'active', int $parent = 0, int $client = 7, int $deleted = 0) use ($adapter): void {
	$adapter->insert('item', ['id' => $id, 'sku' => 'SKU-' . $id, 'title' => 'Item ' . $id, 'catid' => 0, 'lifecycle' => $lifecycle, 'parentid' => $parent, 'shopid' => 0, 'clientid' => $client, 'deleted' => $deleted]);
};
foreach([1 => 'discontinued', 2 => 'active', 3 => 'active', 4 => 'phasing_out'] as $id => $lifecycle) $item($id, $lifecycle);
$item(5, 'active', 1);   // a variant of item 1
$item(6, 'active', 0, 8); // foreign
$item(7, 'active', 0, 7, 1); // deleted
$rows = static fn(): array => $adapter->fetchAll('SELECT id, clientid, itemid, relateditemid, type, approved, approvedby, validfrom, validuntil, note, deleted FROM itemrelation ORDER BY id');
$relations = new Items_Service_ItemRelation();
$today = Items_Service_ItemRelation::today();
$yesterday = date('Y-m-d', strtotime('-1 day'));
$tomorrow = date('Y-m-d', strtotime('+1 day'));

// Reading needs the view permission, changing and confirming the edit permission.
check(refused(fn() => $relations->forItem(1), InvalidArgumentException::class, 'MESSAGES_ACCESS_DENIED'), 'Relations read without permission');
$adapter->insert('permission', ['userid' => 42, 'items' => json_encode(['item' => ['view']]), 'clientid' => 7]);
check($relations->forItem(1) === [] && $relations->predecessors(2) === [], 'An item without relations has none');
check(refused(fn() => $relations->add(1, 2, 'successor'), InvalidArgumentException::class, 'MESSAGES_ACCESS_DENIED'), 'A relation added with the view permission only');
$adapter->update('permission', ['items' => json_encode(['item' => ['view', 'edit']])], 'userid = 42');

// Invalid types, ids, periods and notes and items of other tenants are refused before anything is written.
foreach([
	[[1, 2, 'recommended'], InvalidArgumentException::class, 'ITEMS_RELATION_INVALID'], [[1, 2, 'option'], InvalidArgumentException::class, 'ITEMS_RELATION_INVALID'],
	[[0, 2, 'successor'], InvalidArgumentException::class, 'ITEMS_RELATION_INVALID'], [[1, -2, 'successor'], InvalidArgumentException::class, 'ITEMS_RELATION_INVALID'],
	[[1, 1, 'successor'], DomainException::class, 'ITEMS_RELATION_SELF'],
	[[1, 2, 'successor', '31.02.2027'], DomainException::class, 'ITEMS_RELATION_DATE_INVALID'], [[1, 2, 'successor', '', '2027-3-1'], DomainException::class, 'ITEMS_RELATION_DATE_INVALID'],
	[[1, 2, 'successor', '02.03.2027', '01.03.2027'], DomainException::class, 'ITEMS_RELATION_PERIOD'],
	[[1, 2, 'accessory', '', '', str_repeat('ä', 256)], DomainException::class, 'ITEMS_RELATION_NOTE_LONG'],
	[[1, 6, 'successor'], DomainException::class, 'ITEMS_RELATION_ITEM_MISSING'], [[6, 1, 'successor'], DomainException::class, 'ITEMS_RELATION_ITEM_MISSING'],
	[[1, 7, 'alternative'], DomainException::class, 'ITEMS_RELATION_ITEM_MISSING'], [[1, 99, 'alternative'], DomainException::class, 'ITEMS_RELATION_ITEM_MISSING'],
	[[1, 5, 'successor'], DomainException::class, 'ITEMS_RELATION_VARIANT'], [[5, 1, 'successor'], DomainException::class, 'ITEMS_RELATION_VARIANT'],
] as [$arguments, $class, $message]) {
	check(refused(fn() => $relations->add(...$arguments), $class, $message), 'Refused relation ' . json_encode($arguments));
}
check($rows() === [], 'A refused relation wrote data');

// A variant may be accessory or spare part of its item; a successor starts unconfirmed and does not apply yet.
$variantPart = $relations->add(1, 5, 'sparepart');
$successor = $relations->add(1, 2, 'successor', '', '', ' Same connection ');
check($rows()[1] === ['id' => (string)$successor, 'clientid' => '7', 'itemid' => '1', 'relateditemid' => '2', 'type' => 'successor', 'approved' => '0', 'approvedby' => null, 'validfrom' => null, 'validuntil' => null, 'note' => 'Same connection', 'deleted' => '0'], 'Stored successor ' . json_encode($rows()));
check($relations->confirmedSuccessors(1) === [] && $relations->predecessors(2) === [], 'An unconfirmed successor applies');
check(refused(fn() => $relations->add(1, 2, 'successor'), DomainException::class, 'ITEMS_RELATION_EXISTS'), 'A duplicate relation');
check(refused(fn() => $relations->confirm($variantPart, true), DomainException::class, 'ITEMS_RELATION_NO_CONFIRMATION'), 'A spare part was confirmed');
$relations->confirm($successor, true);
check($relations->confirmedSuccessors(1) === [2] && array_column($relations->predecessors(2), 'itemid') === ['1'], 'The confirmed successor does not apply');
check($adapter->fetchOne('SELECT approvedby FROM itemrelation WHERE id = ?', $successor) === '42', 'The confirmation does not name the user');
$forItem = $relations->forItem(1);
check(array_keys($forItem) === ['successor', 'sparepart'] && $forItem['successor'][0]['sku'] === 'SKU-2' && $forItem['successor'][0]['current'] && $forItem['sparepart'][0]['current'], 'Relations of the item ' . json_encode($forItem));
check(array_keys($relations->forItem(1, ['sparepart', 'bogus'])) === ['sparepart'] && $relations->forItem(1, ['bogus']) === [], 'Relations limited to types');
// The related item's physical stock over the warehouses of its tenant; removed rows and other tenants' rows do not count.
$adapter->insert('itemstock', ['itemid' => 5, 'warehouseid' => 1, 'quantity' => 2.5, 'clientid' => 7, 'deleted' => 0]);
$adapter->insert('itemstock', ['itemid' => 5, 'warehouseid' => 2, 'quantity' => 1, 'clientid' => 7, 'deleted' => 0]);
$adapter->insert('itemstock', ['itemid' => 5, 'warehouseid' => 3, 'quantity' => 40, 'clientid' => 7, 'deleted' => 1]);
$adapter->insert('itemstock', ['itemid' => 5, 'warehouseid' => 4, 'quantity' => 50, 'clientid' => 8, 'deleted' => 0]);
$forItem = $relations->forItem(1);
check((float)$forItem['sparepart'][0]['stock'] === 3.5 && (float)$forItem['successor'][0]['stock'] === 0.0, 'Stock of related items ' . json_encode($forItem));

// The successor chain never closes a circle, also through an unconfirmed link.
$relations->add(2, 3, 'successor');
check(refused(fn() => $relations->add(3, 1, 'successor'), DomainException::class, 'ITEMS_RELATION_CIRCLE'), 'A circle over three items');
check(refused(fn() => $relations->add(2, 1, 'successor'), DomainException::class, 'ITEMS_RELATION_CIRCLE'), 'A circle over two items');
$relations->add(3, 1, 'replacement');
check(count($rows()) === 4, 'A replacement in the other direction was refused');

// The period applies to today: a successor that ends yesterday or starts tomorrow is shown but does not apply.
$second = $relations->add(1, 4, 'successor', '', $yesterday);
$relations->confirm($second, true);
$third = $relations->add(1, 3, 'successor', $tomorrow);
$relations->confirm($third, true);
check($relations->confirmedSuccessors(1) === [2], 'Successors outside their period apply: ' . json_encode($relations->confirmedSuccessors(1)));
$states = array_column($relations->forItem(1)['successor'], 'current', 'relateditemid');
check($states === ['2' => true, '3' => false, '4' => false], 'Current states ' . json_encode($states));
$adapter->update('itemrelation', ['validuntil' => $today], ['id = ?' => $second]);
check($relations->confirmedSuccessors(1) === [2, 4], 'A successor valid until today does not apply');
// The item picker names confirmed successors and replacements that apply today, per item; unconfirmed ones stay out.
$picked = $relations->successorsOf([1, 3, 99, 0]);
check(array_keys($picked) === [1] && array_column($picked[1], 'sku') === ['SKU-2', 'SKU-4'] && array_unique(array_column($picked[1], 'type')) === ['successor'], 'Picker successors ' . json_encode($picked));
$replacement = (int)$adapter->fetchOne("SELECT id FROM itemrelation WHERE itemid = 3 AND type = 'replacement'");
$relations->confirm($replacement, true);
check(array_column($relations->successorsOf([3])[3], 'sku') === ['SKU-1'] && $relations->successorsOf([3])[3][0]['type'] === 'replacement', 'A confirmed replacement in the picker');
$relations->confirm($replacement, false);
check($relations->successorsOf([]) === [] && $relations->successorsOf([3]) === [], 'A withdrawn replacement in the picker');

// Withdrawing the confirmation stops it; a removed relation is gone and comes back unconfirmed with new values.
$relations->confirm($second, false);
check($relations->confirmedSuccessors(1) === [2] && $adapter->fetchOne('SELECT approvedby FROM itemrelation WHERE id = ?', $second) === null, 'A withdrawn confirmation applies');
$relations->remove($successor);
check($relations->confirmedSuccessors(1) === [] && !isset(array_column($relations->forItem(1)['successor'], null, 'relateditemid')[2]), 'A removed successor applies');
check(refused(fn() => $relations->remove($successor), DomainException::class, 'ITEMS_RELATION_NOT_FOUND'), 'A removed relation removed again');
check(refused(fn() => $relations->confirm($successor, true), DomainException::class, 'ITEMS_RELATION_NOT_FOUND'), 'A removed relation confirmed');
$count = count($rows());
check($relations->add(1, 2, 'successor', '01.01.2026') === $successor && count($rows()) === $count, 'A removed relation was not brought back');
$back = array_column($rows(), null, 'id')[$successor];
check($back['deleted'] === '0' && $back['approved'] === '0' && $back['validfrom'] === '2026-01-01' && $back['note'] === '', 'The relation came back with old values ' . json_encode($back));

// A related item removed later no longer appears; relations of another tenant are neither read nor changed.
$adapter->update('item', ['deleted' => 1], 'id = 4');
check(!in_array('4', array_column($relations->forItem(1)['successor'], 'relateditemid'), true), 'A deleted related item appears');
$adapter->update('itemrelation', ['approved' => 1], ['id = ?' => $second]);
check(!in_array(4, $relations->confirmedSuccessors(1), true), 'A deleted successor applies');
$adapter->update('item', ['deleted' => 0], 'id = 4');
$item(16, 'active', 0, 8);
$adapter->insert('itemrelation', ['clientid' => 8, 'itemid' => 6, 'relateditemid' => 16, 'type' => 'successor', 'approved' => 1, 'created' => date('Y-m-d H:i:s')]);
$foreign = (int)$adapter->lastInsertId();
$adapter->insert('itemrelation', ['clientid' => 8, 'itemid' => 1, 'relateditemid' => 2, 'type' => 'alternative', 'approved' => 1, 'created' => date('Y-m-d H:i:s')]);
check($relations->confirmedSuccessors(6) === [] && !isset($relations->forItem(1)['alternative']), 'Relations of another tenant are read');
check(refused(fn() => $relations->remove($foreign), DomainException::class, 'ITEMS_RELATION_NOT_FOUND') && refused(fn() => $relations->confirm($foreign, false), DomainException::class, 'ITEMS_RELATION_NOT_FOUND'), 'A foreign relation was changed');
check($adapter->fetchOne('SELECT CONCAT(approved, deleted) FROM itemrelation WHERE id = ?', $foreign) === '10', 'The foreign relation changed');
check($relations->itemOf($second) === 1 && refused(fn() => $relations->itemOf($foreign), DomainException::class, 'ITEMS_RELATION_NOT_FOUND'), 'The item of a relation');

// A reader for the tenant of a website works without signed-in user or client and reads only that tenant's confirmed
// successors; every method that checks rights refuses it, also for the own tenant.
$registered = [Zend_Registry::get('Client'), Zend_Registry::get('User')];
Zend_Registry::getInstance()->offsetUnset('Client');
Zend_Registry::getInstance()->offsetUnset('User');
$site = new Items_Service_ItemRelation(7);
check($site->confirmedSuccessors(1) === $relations->confirmedSuccessors(1) && $site->confirmedSuccessors(6) === [], 'The website reader reads other successors');
check((new Items_Service_ItemRelation(8))->confirmedSuccessors(6) === [16] && (new Items_Service_ItemRelation(8))->confirmedSuccessors(1) === [], 'The website reader of the other tenant');
foreach(['add' => fn() => $site->add(4, 3, 'alternative'), 'confirm' => fn() => $site->confirm($second, true), 'remove' => fn() => $site->remove($second), 'forItem' => fn() => $site->forItem(1),
	'predecessors' => fn() => $site->predecessors(2), 'itemOf' => fn() => $site->itemOf($second)] as $method => $call) {
	check(refused($call, LogicException::class, 'An item relation reader for a given tenant only reads related ids'), "The website reader allows $method");
}
[$client, $user] = $registered;
Zend_Registry::set('Client', $client);
Zend_Registry::set('User', $user);
check(refused(fn() => (new Items_Service_ItemRelation(8))->remove($foreign), LogicException::class, 'An item relation reader for a given tenant only reads related ids') && $adapter->fetchOne('SELECT deleted FROM itemrelation WHERE id = ?', $foreign) === '0', 'A foreign tenant reader removed a relation');

// A child tenant works on the relations of the tenant that owns the items.
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 3, 'modules' => ['items' => 7]]);
$relations->add(4, 3, 'accessory');
check($adapter->fetchOne("SELECT clientid FROM itemrelation WHERE itemid = 4 AND type = 'accessory'") === '7', 'A child tenant writes relations of another tenant');
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0, 'modules' => []]);

// Compatible applies only once confirmed, similar at once; neither is a successor. The public reader returns the related
// ids of the asked types that apply today, also for the tenant of a website, and never another tenant's.
$successorsBefore = $relations->confirmedSuccessors(2);
$compatible = $relations->add(2, 3, 'compatible');
$relations->add(2, 4, 'similar');
$relations->add(2, 1, 'similar', '', $yesterday);
$current = array_column($relations->forItem(2)['similar'], 'current', 'relateditemid');
ksort($current);
check(!$relations->forItem(2)['compatible'][0]['current'] && $current === [1 => false, 4 => true], 'Compatible applies unconfirmed or similar does not apply: ' . json_encode($current));
check($relations->related(2, ['compatible', 'similar']) === [4], 'Unconfirmed compatible or expired similar returned: ' . json_encode($relations->related(2, ['compatible', 'similar'])));
$relations->confirm($compatible, true);
check($relations->related(2, ['compatible', 'similar', 'bogus']) === [3, 4] && $relations->related(2, ['bogus']) === [], 'Related ids by type: ' . json_encode($relations->related(2, ['compatible', 'similar'])));
check($relations->confirmedSuccessors(2) === $successorsBefore, 'A compatible or similar item counts as successor');
Zend_Registry::getInstance()->offsetUnset('Client');
Zend_Registry::getInstance()->offsetUnset('User');
check((new Items_Service_ItemRelation(7))->related(2, ['similar', 'compatible']) === [3, 4] && (new Items_Service_ItemRelation(8))->related(2, ['similar', 'compatible']) === [], 'The website reader of related items');
Zend_Registry::set('Client', $client);
Zend_Registry::set('User', $user);

// Updating changes period, note and order; a changed period withdraws the confirmation, note and order keep it.
$state = static fn(int $id): array => $adapter->fetchRow('SELECT approved, approvedby, validfrom, validuntil, note, ordering, modifiedby FROM itemrelation WHERE id = ?', $id);
$relations->update($compatible, '', '', '  Nur mit Adapter  ', 5);
check($state($compatible) == ['approved' => 1, 'approvedby' => 42, 'validfrom' => null, 'validuntil' => null, 'note' => 'Nur mit Adapter', 'ordering' => 5, 'modifiedby' => 42], 'Note and order lost the confirmation: ' . json_encode($state($compatible)));
$relations->update($compatible, date('d.m.Y', strtotime($tomorrow)), '', 'Nur mit Adapter', 5);
check($state($compatible)['approved'] == 0 && $state($compatible)['approvedby'] === null && $state($compatible)['validfrom'] === $tomorrow, 'A changed period kept the confirmation');
$relations->confirm($compatible, true);
$relations->update($compatible, $tomorrow, '', 'Neu', 1);
check($state($compatible)['approved'] == 1, 'The same period in another notation withdrew the confirmation');
$before = $state($compatible);
check(refused(fn() => $relations->update($compatible, $tomorrow, $today, '', 0), DomainException::class, 'ITEMS_RELATION_PERIOD')
	&& refused(fn() => $relations->update($compatible, '', '', '', -1), InvalidArgumentException::class, 'ITEMS_RELATION_INVALID')
	&& refused(fn() => $relations->update($compatible, '', '', str_repeat('x', 256), 0), DomainException::class, 'ITEMS_RELATION_NOTE_LONG')
	&& refused(fn() => $relations->update(999999, '', '', '', 0), DomainException::class, 'ITEMS_RELATION_NOT_FOUND')
	&& refused(fn() => (new Items_Service_ItemRelation(7))->update($compatible, '', '', '', 0), LogicException::class, 'An item relation reader for a given tenant only reads related ids')
	&& $state($compatible) == $before, 'An invalid update changed the relation');
$adapter->update('permission', ['items' => json_encode(['item' => ['view']])], ['userid = ?' => 42]);
check(refused(fn() => $relations->update($compatible, '', '', '', 0), InvalidArgumentException::class, 'MESSAGES_ACCESS_DENIED') && $state($compatible) == $before, 'Updated without the edit permission');
$adapter->update('permission', ['items' => json_encode(['item' => ['view', 'edit']])], ['userid = ?' => 42]);

// Inside a caller's transaction (an import) writes join it: the caller's rollback takes them back, and a refused relation
// leaves the caller's transaction open.
$count = static fn(string $type): int => (int)$adapter->fetchOne('SELECT COUNT(*) FROM itemrelation WHERE itemid = 3 AND relateditemid = 4 AND type = ? AND deleted = 0', $type);
$adapter->beginTransaction();
$relations->add(3, 4, 'similar');
check($adapter->getConnection()->inTransaction(), 'A relation write ended the caller\'s transaction');
$adapter->rollBack();
check($count('similar') === 0, 'The caller\'s rollback kept a relation');
$adapter->beginTransaction();
$alternative = $relations->add(3, 4, 'alternative');
check(refused(fn() => $relations->add(3, 4, 'alternative'), DomainException::class, 'ITEMS_RELATION_EXISTS') && $adapter->getConnection()->inTransaction(), 'A refused relation ended the caller\'s transaction');
$relations->update($alternative, '', '', 'Import', 2);
$adapter->commit();
check($count('alternative') === 1 && $state($alternative)['note'] === 'Import', 'The caller\'s commit lost a relation');

// The read-only preview check: validate() gives the stored values or the same refusals as add(); successorConflicts()
// names the planned successor pairs a variant link or a circle would refuse, with the stored chain and placeholders for
// new items, and writes nothing.
check(Items_Service_ItemRelation::validate('similar', '01.02.2027', '', '  Hinweis ') === ['from' => '2027-02-01', 'until' => null, 'note' => 'Hinweis'], 'Validated values');
check(refused(fn() => Items_Service_ItemRelation::validate('recommended', '', '', ''), InvalidArgumentException::class, 'ITEMS_RELATION_INVALID')
	&& refused(fn() => Items_Service_ItemRelation::validate('successor', $tomorrow, $today, ''), DomainException::class, 'ITEMS_RELATION_PERIOD')
	&& refused(fn() => Items_Service_ItemRelation::validate('successor', '31.02.2027', '', ''), DomainException::class, 'ITEMS_RELATION_DATE_INVALID'), 'Validation accepted invalid values');
foreach([10, 11, 12] as $id) $item($id);
$item(13, 'active', 10);
$relations->add(10, 11, 'successor');
$removed = $relations->add(12, 10, 'successor');
$relations->remove($removed);
$before = $rows();
check($relations->successorConflicts(['a' => [11, 10], 'b' => [10, 13], 'c' => [11, 12], 'd' => [13, 10]]) === ['a' => 'ITEMS_RELATION_CIRCLE', 'b' => 'ITEMS_RELATION_VARIANT', 'd' => 'ITEMS_RELATION_VARIANT'],
	'Conflicts with the stored chain: ' . json_encode($relations->successorConflicts(['a' => [11, 10], 'b' => [10, 13], 'c' => [11, 12], 'd' => [13, 10]])));
check($relations->successorConflicts([[11, 12], [12, -1], [-1, 10]]) === [0 => 'ITEMS_RELATION_CIRCLE', 1 => 'ITEMS_RELATION_CIRCLE', 2 => 'ITEMS_RELATION_CIRCLE'], 'A circle through planned rows and a new item was not found');
check($relations->successorConflicts([[11, 12], [12, -1], [-1, -2], [6, 10]]) === [] && $relations->successorConflicts([]) === [], 'Planned rows without a circle conflict');
check($rows() === $before, 'The preview check wrote');
check(refused(fn() => (new Items_Service_ItemRelation(7))->successorConflicts([[11, 10]]), LogicException::class, 'An item relation reader for a given tenant only reads related ids'), 'A website reader checked planned successors');

echo "PASS item-relation-db ({$checks} checks)\n";
