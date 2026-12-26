<?php

// Run with: python3 tests/items/attribute-unit-suggestions-db.py (isolated MariaDB only).
// Items_Service_AttributeUnitSuggestions and Items_Service_AttributeUnits::fromText (PIM-132 K3a): numbers without unit
// whose display text names exactly one catalog unit get it only on confirmation, per display text, within the tenant,
// without touching value, display text, origin or check, never converted.
if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if(!isset($argv[1]) || !str_starts_with($argv[1], '/tmp/dewawi-attribute-unit-suggestions-db-')) {
	echo "SKIP: start the isolated database with python3 tests/items/attribute-unit-suggestions-db.py\n";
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
function refused(callable $call, string $message): bool
{
	try {
		$call();
	} catch(DomainException $error) {
		return $error->getMessage() === $message;
	}
	return false;
}

$socket = $argv[1];
$bootstrap = new PDO('mysql:unix_socket=' . $socket, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$bootstrap->exec('CREATE DATABASE dewawi_attribute_units_test');
$bootstrap = null;

$adapter = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '',
	'dbname' => 'dewawi_attribute_units_test', 'charset' => 'utf8mb4']);
$schema = file_get_contents($root . '/install/config/structure.sql');
$adapter->query('SET FOREIGN_KEY_CHECKS=0');
foreach(['client', 'item', 'permission', 'itematr'] as $table) {
	if(!preg_match('/CREATE TABLE (?:IF NOT EXISTS )?`' . $table . '` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)) throw new RuntimeException('Missing schema for ' . $table);
	$adapter->query($match[0]);
}
Zend_Db_Table::setDefaultAdapter($adapter);
// The front controller registers the action helpers; the service uses the editor lock rule of the Access helper.
Zend_Controller_Action_HelperBroker::addPath($root . '/application/controllers/helpers', 'Application_Controller_Action_Helper_');
foreach([7, 8] as $client) $adapter->insert('client', ['id' => $client]);
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0, 'modules' => []]);
Zend_Registry::set('User', ['id' => 42, 'clientid' => 7]);
foreach([[1, 7, 0], [2, 7, 0], [3, 8, 0], [4, 7, 1]] as [$id, $client, $deleted]) {
	$adapter->insert('item', ['id' => $id, 'sku' => 'SKU-' . $id, 'title' => 'Item ' . $id, 'catid' => 0, 'parentid' => 0, 'shopid' => 0, 'clientid' => $client, 'deleted' => $deleted]);
}
$row = 0;
$attribute = static function(int $item, string $uom, array $values = []) use ($adapter, &$row): int {
	$row++;
	$adapter->insert('itematr', $values + ['id' => $row, 'parentid' => $item, 'itemid' => $item, 'atrsetid' => 0, 'title' => 'Wert ' . $row, 'value' => '12.4', 'uom' => $uom,
		'datatype' => 'number', 'ordering' => $row, 'clientid' => (int)$adapter->fetchOne('SELECT clientid FROM item WHERE id = ?', [$item])]);
	return $row;
};
$kw1 = $attribute(1, 'kW', ['origin' => 'ai']);
$kw2 = $attribute(2, 'kW', ['origin' => 'manual', 'reviewed' => '2026-12-01 10:00:00', 'reviewedby' => 42, 'reviewhash' => str_repeat('a', 64)]);
$kwSpaced = $attribute(1, ' kW ');
$upper = $attribute(1, 'KW');
$kelvin = $attribute(2, 'K');
$rpm = $attribute(2, 'U/min');
$flow = $attribute(2, 'm3/h');
$withUnit = $attribute(1, 'kW', ['unitcode' => 'W']);
$text = $attribute(1, 'kW', ['datatype' => 'text']);
$noType = $attribute(1, 'kW', ['datatype' => null]);
$removed = $attribute(1, 'kW', ['deleted' => 1]);
$removedItem = $attribute(4, 'kW');
$foreign = $attribute(3, 'kW');
$empty = $attribute(1, '');
$before = $adapter->fetchAssoc('SELECT * FROM itematr ORDER BY id');
$suggestions = new Items_Service_AttributeUnitSuggestions();

// The catalog reads a display text only when it names exactly one unit; case, K and texts outside the catalog name none.
foreach(['kW' => 'kW', ' kW ' => 'kW', '[kW]' => 'kW', '(dB(A))' => 'dBA', 'dB (A)' => 'dBA', 'm3/h' => 'm3_h', 'm³/h' => 'm3_h', '°C' => 'degC', '1/min' => 'rpm', '%' => 'percent',
	'KW' => null, 'K' => null, 'U/min' => null, 'Stk' => null, '' => null, 'w' => null, 'kW/h' => null, 'kW kW' => null] as $input => $expected) {
	check(Items_Service_AttributeUnits::fromText((string)$input) === $expected, 'Unit of display text ' . var_export($input, true) . ': ' . var_export(Items_Service_AttributeUnits::fromText((string)$input), true));
}

// Reading needs the view permission, confirming the edit permission.
check(refused(fn() => $suggestions->overview(), 'MESSAGES_ACCESS_DENIED'), 'Suggestions read without permission');
$adapter->insert('permission', ['userid' => 42, 'items' => json_encode(['item' => ['view']]), 'clientid' => 7]);
$overview = array_column($suggestions->overview(), null, 'uom');
check(array_keys($overview) === ['kW', ' kW ', 'K', 'KW', 'U/min', 'm3/h'], 'Display texts of the tenant: ' . json_encode(array_keys($overview)));
check($overview['kW'] === ['uom' => 'kW', 'unitcode' => 'kW', 'unitSymbol' => 'kW', 'attributes' => 2, 'items' => 2, 'checked' => 1], 'kW group: ' . json_encode($overview['kW']));
check($overview['KW']['unitcode'] === null && $overview['K']['unitcode'] === null && $overview['U/min']['unitcode'] === null && $overview['m3/h']['unitcode'] === 'm3_h', 'Ambiguous texts suggested');
check(refused(fn() => $suggestions->confirm('kW'), 'MESSAGES_ACCESS_DENIED') && $adapter->fetchAssoc('SELECT * FROM itematr ORDER BY id') === $before, 'Confirmed with the view permission only');
$adapter->update('permission', ['items' => json_encode(['item' => ['view', 'edit']])], 'userid = 42');

// The unit comes from the display text on the server; a text that names none, or names it with doubt, changes nothing.
foreach(['KW', 'K', 'U/min', '', 'Stk'] as $refusedText) check(refused(fn() => $suggestions->confirm($refusedText), 'ITEMS_ATTRIBUTE_UNIT_NO_SUGGESTION'), 'Confirmed a text without suggestion: ' . $refusedText);
check($adapter->fetchAssoc('SELECT * FROM itematr ORDER BY id') === $before, 'A refused confirmation wrote');

// Confirming one display text gives its unit to exactly the numbers without unit of the tenant with that very text.
$item2Lock = ['locked' => 99, 'lockedtime' => date('Y-m-d H:i:s')];
$adapter->update('item', $item2Lock, 'id = 2');
$result = $suggestions->confirm('kW');
check($result === ['unitcode' => 'kW', 'confirmed' => 1, 'locked' => 1, 'remaining' => 1, 'more' => false], 'Confirmation with a locked item: ' . json_encode($result));
$adapter->update('item', ['locked' => 0, 'lockedtime' => null], 'id = 2');
check($suggestions->confirm('kW') === ['unitcode' => 'kW', 'confirmed' => 1, 'locked' => 0, 'remaining' => 0, 'more' => false], 'Second step after the lock');
$after = $adapter->fetchAssoc('SELECT * FROM itematr ORDER BY id');
foreach([$kw1, $kw2] as $id) {
	check($after[$id]['unitcode'] === 'kW' && $after[$id]['value'] === '12.4' && $after[$id]['uom'] === 'kW' && (int)$after[$id]['modifiedby'] === 42, 'Confirmed value ' . $id . ': ' . json_encode($after[$id]));
	check($after[$id]['origin'] === $before[$id]['origin'] && $after[$id]['reviewed'] === $before[$id]['reviewed'] && $after[$id]['reviewedby'] === $before[$id]['reviewedby'] && $after[$id]['reviewhash'] === $before[$id]['reviewhash'], 'Origin or check changed by a confirmation');
}
check(Items_Service_AttributeReview::state($after[$kw2]) === 'changed', 'A checked value given a unit is not shown as changed since its check');
foreach([$kwSpaced, $upper, $kelvin, $rpm, $flow, $withUnit, $text, $noType, $removed, $removedItem, $foreign, $empty] as $id) {
	$unchanged = $after[$id]; $was = $before[$id];
	check($unchanged === $was, 'A value outside the confirmed text changed: ' . $id);
}
check($suggestions->confirm(' kW ')['confirmed'] === 1 && $adapter->fetchOne('SELECT unitcode FROM itematr WHERE id = ?', [$kwSpaced]) === 'kW', 'A text with spaces confirmed apart');
check((int)$adapter->fetchOne('SELECT COUNT(*) FROM itematr WHERE clientid = 8 AND unitcode IS NOT NULL') === 0 && $adapter->fetchOne('SELECT unitcode FROM itematr WHERE id = ?', [$withUnit]) === 'W', 'Another tenant or a stored unit changed');

// At most LIMIT values per step; the rest stays for the next one.
$many = Items_Service_AttributeUnitSuggestions::LIMIT + 3;
for($i = 0; $i < $many; $i++) $attribute(1, 'bar');
check($suggestions->confirm('bar') === ['unitcode' => 'bar', 'confirmed' => Items_Service_AttributeUnitSuggestions::LIMIT, 'locked' => 0, 'remaining' => 3, 'more' => true], 'First step of many values');
check($suggestions->confirm('bar') === ['unitcode' => 'bar', 'confirmed' => 3, 'locked' => 0, 'remaining' => 0, 'more' => false], 'Last step of many values');

// The item page offers the unit of the display text for a number without unit, and nothing otherwise.
$adapter->query('SET FOREIGN_KEY_CHECKS=0');
foreach(['itematrset', 'itematrcondition', 'technicaldataset', 'itemtechnicalprofile', 'libraryversion', 'itematrtemplate', 'itematrtemplateline', 'category', 'user'] as $table) {
	if(preg_match('/CREATE TABLE (?:IF NOT EXISTS )?`' . $table . '` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)) $adapter->query($match[0]);
}
$attributes = array_column(array_merge(...array_column((new Items_Service_AttributeSettings())->forItem(1)['groups'], 'attributes')), 'unitSuggestion', 'id');
check($attributes[$upper] === null && $attributes[$withUnit] === null && $attributes[$text] === null && $attributes[$noType] === null && $attributes[$empty] === null && $attributes[$kw1] === null, 'Item page suggestion where none belongs: ' . json_encode($attributes));
$adapter->update('itematr', ['unitcode' => null], 'id = ' . $kw1);
$attributes = array_column(array_merge(...array_column((new Items_Service_AttributeSettings())->forItem(1)['groups'], 'attributes')), 'unitSuggestion', 'id');
check($attributes[$kw1] === 'kW' && $adapter->fetchOne('SELECT unitcode FROM itematr WHERE id = ?', [$kw1]) === null, 'Item page without suggestion, or it wrote');

echo "PASS attribute-unit-suggestions-db ($checks checks)\n";
