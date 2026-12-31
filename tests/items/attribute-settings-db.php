<?php

// Run with: python3 tests/items/attribute-settings-db.py (isolated MariaDB only).
// Items_Service_AttributeSettings: key, level and data type of the attributes of an item and the level of its groups,
// saved one field at a time under the item lock, with the effective visibility per channel (PD-02 P1).
if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if(!isset($argv[1]) || !str_starts_with($argv[1], '/tmp/dewawi-attribute-settings-db-')) {
	echo "SKIP: start the isolated database with python3 tests/items/attribute-settings-db.py\n";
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
$bootstrap->exec('CREATE DATABASE dewawi_attribute_settings_test');
$bootstrap = null;

$adapter = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '',
	'dbname' => 'dewawi_attribute_settings_test', 'charset' => 'utf8mb4']);
$schema = file_get_contents($root . '/install/config/structure.sql');
foreach(['client', 'item', 'permission', 'itematr', 'itematrset', 'itematrcondition', 'language', 'shop', 'itematrconditiontext', 'itematrtitletext'] as $table) {
	if(!preg_match('/CREATE TABLE IF NOT EXISTS `' . $table . '` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)
		&& !preg_match('/CREATE TABLE `' . $table . '` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)) throw new RuntimeException('Missing schema for ' . $table);
	$adapter->query($match[0]);
}
Zend_Db_Table::setDefaultAdapter($adapter);
foreach([7, 8] as $client) $adapter->insert('client', ['id' => $client]);
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0, 'modules' => []]);
Zend_Registry::set('User', ['id' => 42, 'clientid' => 7]);
foreach([[1, 7], [2, 7], [3, 8]] as [$id, $client]) {
	$adapter->insert('item', ['id' => $id, 'sku' => 'SKU-' . $id, 'title' => 'Item ' . $id, 'catid' => 0, 'parentid' => 0, 'shopid' => 0, 'clientid' => $client]);
}
$adapter->insert('itematrset', ['id' => 10, 'parentid' => 1, 'title' => 'Technik', 'ordering' => 1, 'clientid' => 7]);
$adapter->insert('itematrset', ['id' => 11, 'parentid' => 1, 'title' => 'Maschinenaufbau', 'ordering' => 2, 'clientid' => 7]);
$adapter->insert('itematrset', ['id' => 12, 'parentid' => 2, 'title' => 'Technik', 'ordering' => 1, 'clientid' => 7]);
$attribute = static function(int $id, int $item, int $set, string $title, string $value, array $values = []) use ($adapter): void {
	$adapter->insert('itematr', $values + ['id' => $id, 'parentid' => $item, 'itemid' => $item, 'atrsetid' => $set, 'title' => $title, 'value' => $value, 'description' => $value . ' (Anzeige)',
		'ordering' => $id, 'clientid' => 7]);
};
$attribute(1, 1, 10, 'Anschluss', 'G 1/2');
$attribute(2, 1, 10, 'Anschluss', 'G 3/4');
$attribute(3, 1, 10, 'Kälteleistung', '12,5');
$attribute(4, 1, 11, 'Auslegungsverfahren', 'A');
$attribute(5, 1, 0, 'Gewicht', '80', ['uom' => 'kg']);
$attribute(6, 1, 10, 'Alt', 'x', ['deleted' => 1]);
// Keys of the tenant for the same title; the foreign tenant's and removed rows' keys are never offered.
$attribute(20, 2, 12, 'anschluss ', 'G 1', ['attrkey' => 'water_connection']);
$attribute(21, 2, 12, 'Anschluss', 'G 2', ['attrkey' => 'old_connection', 'deleted' => 1]);
$attribute(30, 3, 0, 'Anschluss', 'G 1', ['clientid' => 8, 'attrkey' => 'foreign_connection']);
$settings = new Items_Service_AttributeSettings();
$find = static function(array $view, int $id): array {
	foreach($view['groups'] as $group) foreach($group['attributes'] as $attribute) if($attribute['id'] === $id) return $attribute;
	throw new RuntimeException('Attribute ' . $id . ' is missing');
};
$visible = static fn(array $attribute): array => array_column($attribute['channels'], 'visible', 'key');
$stamp = static fn(int $id): array => $adapter->fetchRow('SELECT attrkey, instancekey, datatype, visibility, value, description, modified FROM itematr WHERE id = ?', [$id]);

// Reading needs the view permission, saving the edit permission.
check(refused(fn() => $settings->forItem(1), 'MESSAGES_ACCESS_DENIED'), 'Attributes read without permission');
$adapter->insert('permission', ['userid' => 42, 'items' => json_encode(['item' => ['view']]), 'clientid' => 7]);
check(refused(fn() => $settings->setAttribute(1, 1, 'visibility', 'internal'), 'MESSAGES_ACCESS_DENIED'), 'A level saved with the view permission only');
check(refused(fn() => $settings->setGroup(1, 10, 'internal'), 'MESSAGES_ACCESS_DENIED'), 'A group level saved with the view permission only');
$adapter->update('permission', ['items' => json_encode(['item' => ['view', 'edit']])], 'userid = 42');

// The first display: groups in order, attributes without group last, nothing removed or foreign.
$view = $settings->forItem(1);
check(array_column($view['groups'], 'id') === [10, 11, 0] && array_map(fn($group) => array_column($group['attributes'], 'id'), $view['groups']) === [[1, 2, 3], [4], [5]], 'Groups or attributes are wrong: ' . json_encode($view['groups']));
check(array_keys($view['levels']) === ['', 'public', 'documents', 'internal'] && array_keys($view['datatypes']) === ['', 'number', 'boolean'], 'Levels or data types are wrong');
check($view['groups'][2]['title'] === 'ITEMS_ATTRIBUTE_NO_GROUP', 'The title without group is wrong');
$connection = $find($view, 1);
check($connection['keyPreview'] === 'anschluss' && $connection['keySuggestions'] === ['water_connection'], 'Key preview or suggestions are wrong: ' . json_encode($connection));
check($connection['attrkey'] === null && $connection['datatypeLabel'] === 'ITEMS_ATTRIBUTE_DATATYPE_TEXT' && $connection['suggestedDatatype'] === null, 'A text attribute is described wrongly');
check($connection['uom'] === '' && $find($view, 5)['uom'] === 'kg', 'The unit is missing');
check($find($view, 3)['suggestedDatatype'] === 'number' && $find($view, 3)['keyPreview'] === 'kaelteleistung', 'A number is not suggested or the umlaut key is wrong');
check(array_column($connection['channels'], 'key') === ['website', 'search', 'inquiry', 'documents', 'marketplace', 'ai'] && !in_array(false, $visible($connection), true), 'Without levels an attribute is hidden somewhere');
check($connection['reason'] === 'ITEMS_ATTRIBUTE_REASON_LEGACY' && $connection['summary'] === 'ITEMS_ATTRIBUTE_SUMMARY', 'The common reason or summary is missing');
$marker = $find($view, 4);
check($visible($marker) === ['website' => false, 'search' => false, 'inquiry' => false, 'documents' => true, 'marketplace' => false, 'ai' => false] && $marker['reason'] === null
	&& $marker['channels'][0]['reason'] === 'ITEMS_ATTRIBUTE_REASON_TITLE' && $marker['channels'][3]['reason'] === 'ITEMS_ATTRIBUTE_REASON_LEGACY', 'The internal marker is described wrongly: ' . json_encode($marker['channels']));

// A key is set once; a second value of the key on the item gets the next free instance; a set key stays.
$first = $settings->setAttribute(1, 1, 'attrkey', 'water_connection');
check($first['attrkey'] === 'water_connection' && $first['instancekey'] === null && $first['keyPreview'] === null && $first['keySuggestions'] === [], 'The first value of a key is not stored as the identity');
$second = $settings->setAttribute(1, 2, 'attrkey', 'water_connection');
check($second['attrkey'] === 'water_connection' && $second['instancekey'] === '2', 'A second value of a key did not get instance 2');
$before = $stamp(1);
check($settings->setAttribute(1, 1, 'attrkey', ' water_connection ')['attrkey'] === 'water_connection' && $stamp(1) === $before, 'Saving the same key wrote the row');
check(refused(fn() => $settings->setAttribute(1, 1, 'attrkey', 'connection'), 'ITEMS_ATTRIBUTE_KEY_FIXED') && $stamp(1) === $before, 'A set key was changed');
check(refused(fn() => $settings->setAttribute(1, 3, 'attrkey', 'Kälte'), 'ITEMS_ATTRIBUTE_INVALID_KEY'), 'An invalid key was stored');
check(refused(fn() => $settings->setAttribute(1, 3, 'attrkey', ''), 'ITEMS_ATTRIBUTE_KEY_REQUIRED'), 'An empty key was accepted');
check(refused(fn() => $settings->setAttribute(1, 3, 'instancekey', '2'), 'MESSAGES_INVALID_REQUEST'), 'The instance was set directly');

// Levels: the attribute's level decides, the stricter of attribute and group applies, an internal title stays internal.
$documents = $settings->setAttribute(1, 1, 'visibility', 'documents');
check($visible($documents) === ['website' => false, 'search' => false, 'inquiry' => false, 'documents' => true, 'marketplace' => false, 'ai' => false]
	&& $documents['reason'] === 'ITEMS_ATTRIBUTE_REASON_ATTRIBUTE' && $stamp(1)['visibility'] === 'documents', 'A documents level is not applied: ' . json_encode($documents['channels']));
check(refused(fn() => $settings->setAttribute(1, 1, 'visibility', 'extern'), 'ITEMS_ATTRIBUTE_INVALID_VISIBILITY') && $stamp(1)['visibility'] === 'documents', 'An unknown level was stored');
check($settings->setAttribute(1, 1, 'visibility', '')['visibility'] === null && $stamp(1)['visibility'] === null, 'A level was not removed');
check($visible($settings->setAttribute(1, 4, 'visibility', 'public'))['website'] === false, 'A public level showed the internal marker');
$group = $settings->setGroup(1, 10, 'internal');
check($group['id'] === 10 && $group['visibility'] === 'internal' && array_column($group['attributes'], 'id') === [1, 2, 3], 'The group answer lacks its attributes');
foreach($group['attributes'] as $member) {
	check($visible($member) === ['website' => false, 'search' => false, 'inquiry' => false, 'documents' => false, 'marketplace' => false, 'ai' => false] && $member['reason'] === 'ITEMS_ATTRIBUTE_REASON_GROUP', 'An internal group showed an attribute: ' . $member['id']);
}
check($visible($settings->setAttribute(1, 2, 'visibility', 'public'))['website'] === false, 'A public attribute escaped its internal group');
check($settings->setGroup(1, 10, '')['visibility'] === null && $visible($find($settings->forItem(1), 2))['website'] === true, 'A group level was not removed');
check(refused(fn() => $settings->setGroup(1, 10, 'secret'), 'ITEMS_ATTRIBUTE_INVALID_VISIBILITY'), 'An unknown group level was stored');

// Data type: the stored value takes the form of the type, the display text stays; a value that does not fit is refused.
$number = $settings->setAttribute(1, 3, 'datatype', 'number');
check($number['datatype'] === 'number' && $number['datatypeLabel'] === 'ITEMS_ATTRIBUTE_DATATYPE_NUMBER' && $stamp(3)['value'] === '12.5' && $stamp(3)['description'] === '12,5 (Anzeige)', 'A number was not stored in its form');
check(refused(fn() => $settings->setAttribute(1, 3, 'datatype', 'boolean'), 'ITEMS_ATTRIBUTE_INVALID_BOOLEAN') && $stamp(3)['datatype'] === 'number', 'A number became a boolean');
$before = $stamp(1);
check(refused(fn() => $settings->setAttribute(1, 1, 'datatype', 'number'), 'ITEMS_ATTRIBUTE_INVALID_NUMBER') && $stamp(1) === $before, 'A text became a number');
check(refused(fn() => $settings->setAttribute(1, 5, 'datatype', 'date'), 'ITEMS_ATTRIBUTE_INVALID_DATATYPE'), 'An unknown data type was stored');
// A choice needs the template of a technical group (PD-02 P4); the item has none.
check(refused(fn() => $settings->setAttribute(1, 5, 'datatype', 'enum'), 'ITEMS_ATTRIBUTE_CHOICE_WITHOUT_TEMPLATE'), 'A choice stored without template');

// Unit (PD-02 P2): a catalog code only; the display text uom stays; a number without unit is pointed out, not refused.
check($number['unitcode'] === null && $number['unitSymbol'] === '' && $number['unitHint'] === true, 'A number without unit is not pointed out');
$units = $settings->forItem(1)['units'];
check(array_keys($units['power']['units']) === ['W', 'kW'] && $units['power']['title'] === 'ITEMS_UNIT_QUANTITY_POWER' && $units['temperature']['units'] === ['degC' => '°C']
	&& $units['count']['units'] === ['count' => 'ITEMS_UNIT_QUANTITY_COUNT'] && array_sum(array_map('count', array_column($units, 'units'))) === count(Items_Service_AttributeUnits::UNITS), 'The unit list is wrong');
$uom = $adapter->fetchOne('SELECT uom FROM itematr WHERE id = 3');
$withUnit = $settings->setAttribute(1, 3, 'unitcode', 'kW');
check($withUnit['unitcode'] === 'kW' && $withUnit['unitSymbol'] === 'kW' && $withUnit['unitHint'] === false && $adapter->fetchOne('SELECT unitcode FROM itematr WHERE id = 3') === 'kW'
	&& $adapter->fetchOne('SELECT uom FROM itematr WHERE id = 3') === $uom && $stamp(3)['value'] === '12.5', 'A unit was not stored, or it changed the value or the display text');
foreach(['kw', '°C', 'm³/h', 'liter'] as $code) check(refused(fn() => $settings->setAttribute(1, 3, 'unitcode', $code), 'ITEMS_ATTRIBUTE_INVALID_UNIT') && $adapter->fetchOne('SELECT unitcode FROM itematr WHERE id = 3') === 'kW', 'A unit outside the catalog was stored: ' . $code);
$cleared = $settings->setAttribute(1, 3, 'unitcode', '');
check($cleared['unitcode'] === null && $cleared['unitHint'] === true && $adapter->fetchOne('SELECT unitcode FROM itematr WHERE id = 3') === null, 'A unit was not cleared');
check($settings->setAttribute(1, 3, 'unitcode', 'degC')['unitSymbol'] === '°C', 'The symbol of a unit is not shown');
$text = $settings->setAttribute(1, 3, 'datatype', '');
check($text['datatype'] === null && $text['unitHint'] === false && $text['unitcode'] === 'degC' && $stamp(3)['value'] === '12.5', 'Back to text the value or unit changed, or a text was pointed out');
check($settings->setAttribute(1, 5, 'datatype', 'text')['datatype'] === null && $stamp(5)['datatype'] === null, 'Text was stored as a type');
check($settings->forItem(1)['groups'][0]['attributes'][0]['attrkey'] === 'water_connection' && $stamp(3)['attrkey'] === null, 'A level or data type change set a key');

// Only the attributes and groups of the item of the tenant; removed rows are gone.
check(refused(fn() => $settings->setAttribute(2, 1, 'visibility', 'internal'), 'ITEMS_ATTRIBUTE_NOT_FOUND'), 'An attribute was saved through another item');
check(refused(fn() => $settings->setAttribute(1, 6, 'visibility', 'internal'), 'ITEMS_ATTRIBUTE_NOT_FOUND'), 'A removed attribute was saved');
check(refused(fn() => $settings->setAttribute(3, 30, 'visibility', 'public'), 'ITEMS_ATTRIBUTE_NOT_FOUND') && $adapter->fetchOne('SELECT visibility FROM itematr WHERE id = 30') === null, 'A foreign attribute was saved');
check(refused(fn() => $settings->setGroup(1, 12, 'internal'), 'ITEMS_ATTRIBUTE_GROUP_NOT_FOUND'), 'A group was saved through another item');
check($settings->forItem(3)['groups'] === [], 'A foreign item showed attributes');
check($adapter->fetchOne('SELECT COUNT(*) FROM itematr WHERE modifiedby = 42 AND id NOT IN (1, 2, 3, 4)') === '0', 'Another row was written');
// A value at an operating point is its own identity (PIM-132 E-6): no instance beside a value of the key at another
// point or none; a second value at the same point gets one.
$adapter->insert('itematrcondition', ['id' => 40, 'clientid' => 7, 'conditionkey' => 'a35w7', 'revision' => 1, 'kind' => 'rating_point_air_water', 'title' => 'A35/W7',
	'parameters_json' => json_encode(['mode' => 'cooling', 'air_in' => '35', 'water_out' => '7']), 'created' => '2026-12-27 10:00:00', 'createdby' => 42]);
$attribute(22, 2, 12, 'Anschluss', 'G 1', ['conditionid' => 40]);
$attribute(23, 2, 12, 'Anschluss', 'G 2', ['conditionid' => 40]);
check($settings->setAttribute(2, 22, 'attrkey', 'water_connection')['instancekey'] === null && $settings->setAttribute(2, 23, 'attrkey', 'water_connection')['instancekey'] === '2', 'Instances across operating points');

// A child tenant works on the attributes of the tenant that owns the items, like on the item itself: the client plugin
// gives the items module the owner's id.
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 3, 'modules' => ['items' => 7]]);
$child = new Items_Service_AttributeSettings();
check($child->setAttribute(1, 5, 'visibility', 'internal')['visibility'] === 'internal' && $adapter->fetchOne('SELECT CONCAT(clientid, visibility) FROM itematr WHERE id = 5') === '7internal', 'A child tenant does not save the owner\'s attribute');

echo "PASS attribute-settings-db ({$checks} checks)\n";
