<?php

// Run with: python3 tests/items/attribute-conditions-db.py (isolated MariaDB only).
// Items_Service_AttributeConditions and the condition and source fields of Items_Service_AttributeSettings (PD-02 P3), and
// the titles of attributes and groups in further languages (Items_Service_AttributeTitles, VM-187):
// versioned reference conditions of the tenant, unchanged once used, switched to a new revision only with preview;
// values refer to a condition and an approved data set of their own tenant and item only.
if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if(!isset($argv[1]) || !str_starts_with($argv[1], '/tmp/dewawi-attribute-conditions-db-')) {
	echo "SKIP: start the isolated database with python3 tests/items/attribute-conditions-db.py\n";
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
$bootstrap->exec('CREATE DATABASE dewawi_attribute_conditions_test');
$bootstrap = null;

$adapter = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '',
	'dbname' => 'dewawi_attribute_conditions_test', 'charset' => 'utf8mb4']);
$schema = file_get_contents($root . '/install/config/structure.sql');
$adapter->query('SET FOREIGN_KEY_CHECKS=0');
foreach(['client', 'item', 'permission', 'itematr', 'itematrset', 'itematrcondition', 'itematrconditiontext', 'itematrtitletext', 'technicaldataset', 'itemtechnicalprofile', 'libraryversion', 'language', 'shop'] as $table) {
	if(!preg_match('/CREATE TABLE (?:IF NOT EXISTS )?`' . $table . '` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)) throw new RuntimeException('Missing schema for ' . $table);
	$adapter->query($match[0]);
}
// The foreign keys of itematr as a fresh installation creates them.
if(!preg_match('/ALTER TABLE `itematr` ADD CONSTRAINT `itematr_condition`.*?;/s', $schema, $match)) throw new RuntimeException('Missing itematr foreign keys');
$adapter->query($match[0]);
$adapter->query('SET FOREIGN_KEY_CHECKS=1');
Zend_Db_Table::setDefaultAdapter($adapter);
foreach([7, 8] as $client) $adapter->insert('client', ['id' => $client]);
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0, 'modules' => []]);
Zend_Registry::set('User', ['id' => 42, 'clientid' => 7]);
foreach([[1, 7], [2, 7], [3, 8]] as [$id, $client]) {
	$adapter->insert('item', ['id' => $id, 'sku' => 'SKU-' . $id, 'title' => 'Item ' . $id, 'catid' => 0, 'parentid' => 0, 'shopid' => 0, 'clientid' => $client]);
}
$attribute = static function(int $id, int $item, string $title, array $values = []) use ($adapter): void {
	$adapter->insert('itematr', $values + ['id' => $id, 'parentid' => $item, 'itemid' => $item, 'atrsetid' => 0, 'title' => $title, 'value' => '12.4', 'ordering' => $id, 'clientid' => 7]);
};
$attribute(1, 1, 'Kälteleistung', ['attrkey' => 'cooling_capacity', 'datatype' => 'number', 'unitcode' => 'kW']);
$attribute(2, 2, 'Kälteleistung', ['attrkey' => 'cooling_capacity', 'datatype' => 'number', 'unitcode' => 'kW']);
$attribute(3, 1, 'Farbe');
$attribute(4, 2, 'Kälteleistung alt', ['attrkey' => 'cooling_capacity_old', 'deleted' => 1]);
$conditions = new Items_Service_AttributeConditions();
$settings = new Items_Service_AttributeSettings();
$airWater = ['kind' => 'rating_point_air_water', 'title' => 'A35/W7 nach EN 14511', 'basis' => 'EN 14511', 'parameters' => ['mode' => 'cooling', 'air_in' => '35', 'water_out' => '7']];

// Reading needs the view permission, every change the edit permission.
check(refused(fn() => $conditions->all(), 'MESSAGES_ACCESS_DENIED'), 'Conditions read without permission');
$adapter->insert('permission', ['userid' => 42, 'items' => json_encode(['item' => ['view']]), 'clientid' => 7]);
check($conditions->all() === [], 'Conditions of an empty tenant');
check(refused(fn() => $conditions->create($airWater), 'MESSAGES_ACCESS_DENIED'), 'Condition created with the view permission only');
$adapter->update('permission', ['items' => json_encode(['item' => ['view', 'edit']])], 'userid = 42');

// A new condition: revision 1, key from the title, canonical parameters and the technical notation.
$a = $conditions->create($airWater);
check($a['conditionkey'] === 'a35_w7_nach_en_14511' && $a['revision'] === 1 && $a['supersedesid'] === null && $a['label'] === 'A35/W7' && $a['reference'] === 'a35_w7_nach_en_14511@1', 'New condition: ' . json_encode($a));
check($adapter->fetchOne('SELECT parameters_json FROM itematrcondition WHERE id = ?', [$a['id']]) === '{"mode":"cooling","air_in":"35","water_out":"7"}', 'Stored parameters not canonical');
check((int)$adapter->fetchOne('SELECT clientid FROM itematrcondition WHERE id = ?', [$a['id']]) === 7 && (int)$adapter->fetchOne('SELECT createdby FROM itematrcondition WHERE id = ?', [$a['id']]) === 42, 'Owner or author of a condition');
check(refused(fn() => $conditions->create($airWater), 'ITEMS_CONDITION_KEY_TAKEN'), 'A key taken twice');
check(refused(fn() => $conditions->create(['conditionkey' => 'A35'] + $airWater), 'ITEMS_CONDITION_INVALID_KEY'), 'An invalid key accepted');
check(refused(fn() => $conditions->create(['title' => ' '] + $airWater), 'ITEMS_CONDITION_TITLE_REQUIRED'), 'A condition without title');
check(refused(fn() => $conditions->create(['kind' => 'formula'] + $airWater), 'ITEMS_CONDITION_INVALID_KIND'), 'An unknown kind accepted');
check(refused(fn() => $conditions->create(['parameters' => ['mode' => 'cooling', 'air_in' => '35']] + $airWater), 'ITEMS_CONDITION_PARAMETER_REQUIRED'), 'A condition without required parameter');
check((int)$adapter->fetchOne('SELECT COUNT(*) FROM itematrcondition') === 1, 'A refused condition was stored');
$w = $conditions->create(['kind' => 'rating_point_water_water', 'title' => 'W10/W35', 'conditionkey' => 'w10w35', 'parameters' => ['mode' => 'heating', 'source_in' => '10', 'sink_out' => '35']]);

// A foreign tenant's condition is neither listed nor usable; a sound condition refers to a rating point of the tenant only.
$adapter->insert('itematrcondition', ['id' => 900, 'clientid' => 8, 'conditionkey' => 'foreign', 'revision' => 1, 'kind' => 'rating_point_air_water', 'title' => 'Fremd', 'parameters_json' => '{"mode":"cooling","air_in":"35","water_out":"7"}', 'created' => '2026-12-26 10:00:00', 'createdby' => 1]);
check(array_column($conditions->all(), 'id') === [$a['id'], $w['id']], 'Listed conditions: ' . json_encode(array_column($conditions->all(), 'id')));
check(refused(fn() => $conditions->get(900), 'ITEMS_CONDITION_NOT_FOUND') && refused(fn() => $conditions->update(900, $airWater), 'ITEMS_CONDITION_NOT_FOUND') && refused(fn() => $conditions->remove(900), 'ITEMS_CONDITION_NOT_FOUND'), 'A foreign condition reached');
$sound = ['kind' => 'sound_power', 'title' => 'Schallleistung bei A35/W7', 'parameters' => ['standard' => 'EN 12102']];
check(refused(fn() => $conditions->create(['parameters' => ['standard' => 'EN 12102', 'point' => '900']] + $sound), 'ITEMS_CONDITION_NOT_FOUND'), 'A sound condition refers to a foreign point');
$s1 = $conditions->create(['kind' => 'sound_power', 'title' => 'Schallleistung nach EN 12102', 'parameters' => ['standard' => 'EN 12102']]);
check(refused(fn() => $conditions->create(['parameters' => ['standard' => 'EN 12102', 'point' => (string)$s1['id']]] + $sound), 'ITEMS_CONDITION_INVALID_REFERENCE'), 'A sound condition refers to a sound condition');
$s = $conditions->create(['parameters' => ['standard' => 'EN 12102', 'point' => (string)$a['id']]] + $sound);
check($s['label'] === 'EN 12102, A35/W7' && $s['parameters']['point'] === (string)$a['id'], 'Sound condition with point: ' . json_encode($s));

// A revision another condition refers to is used: it keeps its meaning and is not removed.
check(refused(fn() => $conditions->update($a['id'], ['title' => 'A35/W7 geändert'] + $airWater), 'ITEMS_CONDITION_USED'), 'A referenced point changed');
check(refused(fn() => $conditions->remove($a['id']), 'ITEMS_CONDITION_USED'), 'A referenced point removed');
// An unused revision may change, its key only while it has no other revision; removing it hides it.
$changed = $conditions->update($s1['id'], ['kind' => 'sound_power', 'title' => 'Schallleistung EN ISO 3744', 'conditionkey' => 'lw_3744', 'parameters' => ['standard' => 'EN ISO 3744']]);
check($changed['conditionkey'] === 'lw_3744' && $changed['title'] === 'Schallleistung EN ISO 3744' && $changed['parameters'] === ['standard' => 'EN ISO 3744'], 'Unused revision not changed: ' . json_encode($changed));
$conditions->remove($s1['id']);
check(!in_array($s1['id'], array_column($conditions->all(), 'id'), true) && refused(fn() => $conditions->get($s1['id']), 'ITEMS_CONDITION_NOT_FOUND') && (int)$adapter->fetchOne('SELECT deleted FROM itematrcondition WHERE id = ?', [$s1['id']]) === 1, 'Removed condition still listed or erased');

// A value refers to a condition only once it has a key; unknown, foreign and removed conditions are refused.
check(refused(fn() => $settings->setAttribute(1, 3, 'conditionid', (string)$a['id']), 'ITEMS_ATTRIBUTE_REFERENCE_NEEDS_KEY'), 'A condition on a value without key');
foreach(['900' => 'ITEMS_CONDITION_NOT_FOUND', (string)$s1['id'] => 'ITEMS_CONDITION_NOT_FOUND', '99999' => 'ITEMS_CONDITION_NOT_FOUND', '1 OR 1' => 'ITEMS_ATTRIBUTE_INVALID_REFERENCE', '-1' => 'ITEMS_ATTRIBUTE_INVALID_REFERENCE', '0' => 'ITEMS_ATTRIBUTE_INVALID_REFERENCE'] as $id => $reason) {
	check(refused(fn() => $settings->setAttribute(1, 1, 'conditionid', (string)$id), $reason), "Condition $id accepted on a value");
}
check($adapter->fetchOne('SELECT conditionid FROM itematr WHERE id = 1') === null, 'A refused condition was stored on a value');
$value = $settings->setAttribute(1, 1, 'conditionid', (string)$a['id']);
check($value['condition']['id'] === $a['id'] && $value['condition']['label'] === 'A35/W7' && $value['condition']['basis'] === 'EN 14511' && $value['source'] === null, 'Value with condition: ' . json_encode($value));
$settings->setAttribute(2, 2, 'conditionid', (string)$a['id']);
check(array_column($conditions->all(), 'uses', 'id')[$a['id']] === 2, 'Uses of a condition');
$view = $settings->forItem(1);
check(isset($view['conditions']['rating_point_air_water']['conditions'][0]) && $view['conditions']['rating_point_air_water']['conditions'][0]['id'] === $a['id'] && $view['sources'] === null, 'Item page conditions or sources: ' . json_encode([$view['conditions'], $view['sources']]));
// The FK keeps the database from naming a foreign condition even past the application.
try { $adapter->update('itematr', ['conditionid' => 900], 'id = 3'); $foreign = true; } catch(Zend_Db_Exception $error) { $foreign = false; }
check(!$foreign, 'The database accepted a condition of another tenant');

// A used revision keeps its meaning: no change, no removal; the change is a new revision of the latest one.
check(refused(fn() => $conditions->update($a['id'], ['title' => 'A35/W7 geändert'] + $airWater), 'ITEMS_CONDITION_USED'), 'A used revision changed');
$a2 = $conditions->revise($a['id'], ['title' => 'A35/W7 nach EN 14511:2022', 'basis' => 'EN 14511:2022', 'parameters' => ['mode' => 'cooling', 'air_in' => '35', 'water_out' => '7', 'water_in' => '12']]);
check($a2['conditionkey'] === $a['conditionkey'] && $a2['revision'] === 2 && $a2['supersedesid'] === $a['id'] && $a2['kind'] === 'rating_point_air_water' && $a2['label'] === 'A35/W12-7', 'New revision: ' . json_encode($a2));
check($conditions->get($a['id'])['title'] === 'A35/W7 nach EN 14511' && (int)$adapter->fetchOne('SELECT conditionid FROM itematr WHERE id = 1') === $a['id'], 'A new revision changed the old one or its values');
check(refused(fn() => $conditions->revise($a['id'], $airWater), 'ITEMS_CONDITION_NOT_LATEST'), 'A second revision from an old one');
check(refused(fn() => $conditions->update($a2['id'], ['conditionkey' => 'other'] + $airWater), 'ITEMS_CONDITION_KEY_FIXED'), 'Key of a revised condition changed');
// All revisions of a key keep one kind; a condition with a single revision may still change it while unused.
check(refused(fn() => $conditions->update($a2['id'], ['kind' => 'sound_power', 'title' => 'Schallleistung', 'parameters' => ['standard' => 'EN 12102']]), 'ITEMS_CONDITION_KIND_FIXED') && $conditions->get($a2['id'])['kind'] === 'rating_point_air_water', 'Kind of a revised condition changed');
$single = $conditions->create(['kind' => 'sound_power', 'title' => 'Schallleistung einzeln', 'parameters' => ['standard' => 'EN 12102']]);
check($conditions->update($single['id'], ['title' => 'Schallleistung einzeln'] + $airWater)['kind'] === 'rating_point_air_water', 'Kind of an unused single revision not changeable');
$conditions->remove($single['id']);
check(array_column($conditions->all(), 'latest', 'id') === [$a['id'] => false, $a2['id'] => true, $w['id'] => true, $s['id'] => true], 'Latest flags: ' . json_encode(array_column($conditions->all(), 'latest', 'id')));

// The switch: preview, then exactly the previewed values move; a change in between or a wrong target is refused.
$preview = $conditions->switchPreview($a['id'], $a2['id']);
check($preview['count'] === 2 && array_column($preview['items'], 'id') === [1, 2] && $preview['to']['id'] === $a2['id'], 'Switch preview: ' . json_encode($preview));
check(refused(fn() => $conditions->switchPreview($a2['id'], $a['id']), 'ITEMS_CONDITION_SWITCH_INVALID') && refused(fn() => $conditions->switchPreview($a['id'], $w['id']), 'ITEMS_CONDITION_SWITCH_INVALID') && refused(fn() => $conditions->switchPreview($a['id'], 900), 'ITEMS_CONDITION_NOT_FOUND'), 'A switch backwards, to another key or to a foreign condition');
check(refused(fn() => $conditions->switchValues($a['id'], $a2['id'], 1), 'ITEMS_CONDITION_SWITCH_CHANGED') && (int)$adapter->fetchOne('SELECT COUNT(*) FROM itematr WHERE conditionid = ?', [$a['id']]) === 2, 'A switch moved values nobody previewed');
check($conditions->switchValues($a['id'], $a2['id'], 2) === 2 && $adapter->fetchCol('SELECT conditionid FROM itematr WHERE id IN (1, 2) ORDER BY id') === [(string)$a2['id'], (string)$a2['id']], 'Switch did not move the values');
check((int)$adapter->fetchOne('SELECT modifiedby FROM itematr WHERE id = 1') === 42, 'Switch not recorded on the value');
// The old revision stays fixed while another condition names it, and a removed value still keeps its meaning.
check(refused(fn() => $conditions->remove($a['id']), 'ITEMS_CONDITION_USED'), 'Point of a sound condition removed after the switch');

// Removing a value's condition again; a removed value keeps its revision from changing but not from being removed.
$settings->setAttribute(1, 1, 'conditionid', '');
check($adapter->fetchOne('SELECT conditionid FROM itematr WHERE id = 1') === null, 'Condition not removed from the value');
$adapter->update('itematr', ['conditionid' => $w['id']], 'id = 4');
check(refused(fn() => $conditions->update($w['id'], ['kind' => 'rating_point_water_water', 'title' => 'W10/W35 neu', 'parameters' => ['mode' => 'heating', 'source_in' => '10', 'sink_out' => '35']]), 'ITEMS_CONDITION_USED'), 'A revision a removed value names changed');
$conditions->remove($w['id']);
check((int)$adapter->fetchOne('SELECT deleted FROM itematrcondition WHERE id = ?', [$w['id']]) === 1, 'A revision only a removed value names not removable');
// The database refuses erasing a revision a value names.
try { $adapter->delete('itematrcondition', ['id = ?' => $w['id']]); $erased = true; } catch(Zend_Db_Exception $error) { $erased = false; }
check(!$erased, 'A named revision was erased');

// Sources: only with the right for technical data, only approved data sets bound to the item, never foreign ones.
$dataset = static function(int $id, int $client, string $status, ?int $fileItem = null) use ($adapter): void {
	$payload = $fileItem === null ? '{"record":{}}' : '{"record":{"file_ref":{"itemid":' . $fileItem . '}}}';
	$adapter->insert('technicaldataset', ['id' => $id, 'clientid' => $client, 'dataset_key' => 'ds' . $id, 'revision' => 1, 'dataset_type' => 'compressor_polynomial', 'schema_version' => 1, 'source_json' => '{}',
		'payload_json' => $payload, 'payload_sha256' => hash('sha256', $payload), 'status' => $status, 'created' => '2026-12-26 10:00:00', 'createdby' => 1]);
};
$dataset(50, 7, 'approved');
$dataset(51, 7, 'approved', 1);
$dataset(52, 7, 'draft', 1);
$dataset(53, 7, 'withdrawn', 1);
$dataset(54, 7, 'approved', 2);
$dataset(55, 8, 'approved', 1);
$dataset(56, 7, 'approved');
$profile = static function(int $id, int $item, int $datasetId, string $status) use ($adapter): void {
	$adapter->insert('itemtechnicalprofile', ['id' => $id, 'clientid' => 7, 'profile_key' => 'p' . $id, 'revision' => 1, 'itemid' => $item, 'datasetid' => $datasetId, 'role' => 'compressor', 'binding_json' => '{}',
		'binding_sha256' => str_repeat('a', 64), 'status' => $status, 'created' => '2026-12-26 10:00:00', 'createdby' => 1]);
};
$profile(60, 1, 50, 'approved');
$profile(61, 1, 56, 'withdrawn');
check(refused(fn() => $settings->setAttribute(1, 1, 'sourcedatasetid', '51'), 'MESSAGES_ACCESS_DENIED'), 'A source stored without the right for technical data');
$adapter->update('permission', ['items' => json_encode(['item' => ['view', 'edit'], 'technicaldataset' => ['view']])], 'userid = 42');
$view = $settings->forItem(1);
check(array_column($view['sources'], 'id') === [50, 51], 'Offered sources: ' . json_encode($view['sources']));
foreach([52 => 'draft', 53 => 'withdrawn', 54 => 'another item', 55 => 'foreign', 56 => 'withdrawn profile', 99 => 'unknown'] as $id => $why) {
	check(refused(fn() => $settings->setAttribute(1, 1, 'sourcedatasetid', (string)$id), 'ITEMS_ATTRIBUTE_SOURCE_NOT_FOUND'), "A $why data set stored as source");
}
check(refused(fn() => $settings->setAttribute(1, 3, 'sourcedatasetid', '51'), 'ITEMS_ATTRIBUTE_REFERENCE_NEEDS_KEY'), 'A source on a value without key');
$value = $settings->setAttribute(1, 1, 'sourcedatasetid', '51');
check($value['source'] === ['id' => 51, 'reference' => 'ds51@1', 'label' => 'ds51@1', 'type' => 'compressor_polynomial', 'manufacturer' => '', 'withdrawn' => false], 'Value with source: ' . json_encode($value['source']));
// A data set with manufacturer and its revision is named by them.
$adapter->update('technicaldataset', ['manufacturer_name' => 'Hersteller A', 'manufacturer_revision' => 'Datenblatt 2026-03'], 'id = 50');
check(array_column($settings->forItem(1)['sources'], 'label', 'id') === [50 => 'Hersteller A Datenblatt 2026-03', 51 => 'ds51@1'], 'Source labels');
check($settings->setAttribute(1, 1, 'sourcedatasetid', '50')['source']['id'] === 50, 'Source by profile not stored');
// A data set withdrawn later leaves the value as it is, marked internally.
$settings->setAttribute(1, 1, 'sourcedatasetid', '51');
$adapter->update('technicaldataset', ['status' => 'withdrawn'], 'id = 51');
$source = $settings->forItem(1)['groups'][0]['attributes'][0]['source'];
check($source['id'] === 51 && $source['withdrawn'] === true && (int)$adapter->fetchOne('SELECT sourcedatasetid FROM itematr WHERE id = 1') === 51, 'Withdrawn source: ' . json_encode($source));
// Without the right for technical data the page shows only that a source exists.
$adapter->update('permission', ['items' => json_encode(['item' => ['view', 'edit']])], 'userid = 42');
check($settings->forItem(1)['groups'][0]['attributes'][0]['source'] === ['id' => null, 'hidden' => true], 'Source details shown without the right');
try { $adapter->update('itematr', ['sourcedatasetid' => 55], 'id = 2'); $foreign = true; } catch(Zend_Db_Exception $error) { $foreign = false; }
check(!$foreign, 'The database accepted a data set of another tenant');

// One wording names one point: the same kind, title and basis (in any case) with other parameters is refused on create,
// change and revision, also when a revision keeps the wording; another key with the same parameters only gets a hint.
$heating = ['kind' => 'rating_point_air_water', 'title' => 'A7/W35', 'basis' => 'EN 14511', 'conditionkey' => 'a7w35', 'parameters' => ['mode' => 'heating', 'air_in' => '7', 'water_out' => '35']];
$x = $conditions->create($heating);
$other = ['conditionkey' => 'a7w35_other', 'parameters' => ['mode' => 'heating', 'air_in' => '2', 'water_out' => '35']] + $heating;
check(refused(fn() => $conditions->create($other), 'ITEMS_CONDITION_LABEL_TAKEN'), 'One wording for two points created');
check(refused(fn() => $conditions->create(['title' => 'a7/w35', 'basis' => 'en 14511'] + $other), 'ITEMS_CONDITION_LABEL_TAKEN'), 'One wording in another case for two points created');
check(refused(fn() => $conditions->revise($x['id'], $other), 'ITEMS_CONDITION_LABEL_TAKEN'), 'A revision kept the wording for other parameters');
$copy = $conditions->create(['conditionkey' => 'a7w35_copy'] + $heating);
check($copy['samePoint'] === ['a7w35@1'] && array_column($conditions->all(), 'samePoint', 'id')[$x['id']] === ['a7w35_copy@1'], 'Same point under two keys without hint: ' . json_encode($copy['samePoint']));
check($conditions->update($copy['id'], ['conditionkey' => 'a7w35_copy'] + $heating)['id'] === $copy['id'], 'An unchanged condition refused by its own wording');
check(refused(fn() => $conditions->update($copy['id'], ['conditionkey' => 'a7w35_copy'] + $other), 'ITEMS_CONDITION_LABEL_TAKEN'), 'A change gave one wording to two points');
$a2w35 = $conditions->create(['title' => 'A2/W35'] + $other);
$x2 = $conditions->revise($x['id'], ['title' => 'A7/W35 Normpunkt'] + $other);
check($x2['revision'] === 2 && $a2w35['samePoint'] === [] && $x2['samePoint'] === ['a7w35_other@1'], 'A revision with new wording or its hint: ' . json_encode($x2));
check($conditions->create(['basis' => 'EN 14511:2022', 'conditionkey' => 'a7w35_2022'] + $other)['basis'] === 'EN 14511:2022', 'Another basis is another wording');
check($conditions->create(['basis' => '', 'conditionkey' => 'a7w35_nobasis'] + $other)['basis'] === null && refused(fn() => $conditions->create(['basis' => ' ', 'conditionkey' => 'a7w35_nobasis2'] + $heating), 'ITEMS_CONDITION_LABEL_TAKEN'), 'A wording without basis names two points');
// Another tenant has its own wordings.
Zend_Registry::set('Client', ['id' => 8, 'parentid' => 0, 'modules' => []]);
Zend_Registry::set('User', ['id' => 43, 'clientid' => 8]);
$adapter->insert('permission', ['userid' => 43, 'items' => json_encode(['item' => ['view', 'edit']]), 'clientid' => 8]);
check((new Items_Service_AttributeConditions())->create($other)['conditionkey'] === 'a7w35_other' && (new Items_Service_AttributeConditions())->get((int)$adapter->fetchOne("SELECT id FROM itematrcondition WHERE clientid = 8 AND conditionkey = 'a7w35_other'"))['samePoint'] === [], 'A wording of another tenant refused or hinted');
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0, 'modules' => []]);
Zend_Registry::set('User', ['id' => 42, 'clientid' => 7]);

// A condition is internal until marked public (PIM-132 E-5); marking needs the edit permission and stays in the tenant.
check($a2['published'] === false && $conditions->get($a2['id'])['published'] === false && (int)$adapter->fetchOne('SELECT COUNT(*) FROM itematrcondition WHERE published = 1') === 0, 'A condition started public');
Zend_Registry::set('SiteContext', new class { public function getClientId(): int { return 7; } });
check(Items_Service_AttributeConditions::published([$a2['id'], $x['id']]) === [], 'An internal condition read by a site');
$adapter->update('permission', ['items' => json_encode(['item' => ['view']])], 'userid = 42');
check(refused(fn() => $conditions->publish($a2['id'], true), 'MESSAGES_ACCESS_DENIED'), 'A condition marked public with the view permission only');
$adapter->update('permission', ['items' => json_encode(['item' => ['view', 'edit']])], 'userid = 42');
check(refused(fn() => $conditions->publish(900, true), 'ITEMS_CONDITION_NOT_FOUND') && (int)$adapter->fetchOne('SELECT published FROM itematrcondition WHERE id = 900') === 0, 'A foreign condition marked public');
foreach([$a2, $x, $copy, $x2, $a2w35] as $public) check($conditions->publish($public['id'], true)['published'] === true, 'A condition not marked public');
// Marked public directly, so the checks below show that a removed or foreign condition stays out all the same.
$adapter->update('itematrcondition', ['published' => 1], 'id IN (' . (int)$w['id'] . ', 900)');
$registry = Zend_Registry::getInstance();
$registry->offsetUnset('SiteContext');

// A site page reads only kind, title and basis of its owner's public conditions that are not removed, and the opaque
// point of their parameters; the owner comes from the site context, and nothing is read without one.
try { $conditions->published([$a2['id']]); $outside = true; } catch(RuntimeException $error) { $outside = false; }
check(!$outside, 'Published conditions read without site context');
Zend_Registry::set('SiteContext', new class { public function getClientId(): int { return 7; } });
// A site page has no signed-in user and no client of the administration: the public read needs neither.
$registry = Zend_Registry::getInstance(); $admin = [$registry['User'], $registry['Client']]; unset($registry['User'], $registry['Client']);
check(array_keys(Items_Service_AttributeConditions::published([$a2['id']])) === [$a2['id']], 'Published conditions need a signed-in user');
[$registry['User'], $registry['Client']] = $admin;
$published = $conditions->published([$a2['id'], $w['id'], 900, 0, -3]);
$point = static fn(int $id): string => Items_Service_AttributeConditions::point($adapter->fetchRow('SELECT kind, parameters_json FROM itematrcondition WHERE id = ?', [$id]));
check($published === [$a2['id'] => ['kind' => 'rating_point_air_water', 'title' => 'A35/W7 nach EN 14511:2022', 'basis' => 'EN 14511:2022', 'point' => $point($a2['id']), 'facettext' => 'A35/W7 nach EN 14511:2022 (EN 14511:2022)']], 'Published conditions: ' . json_encode($published));
$points = array_column($conditions->published([$x['id'], $copy['id'], $x2['id'], $a2w35['id']]), 'point', 'title');
check(count($points) === 3 && preg_match('/^[0-9a-f]{64}$/', $points['A7/W35']) && $points['A7/W35 Normpunkt'] === $points['A2/W35'] && $points['A7/W35'] !== $points['A2/W35'], 'Points of equal and different parameters: ' . json_encode($points));
check($conditions->published([$x['id']])[$x['id']]['point'] === $conditions->published([$copy['id']])[$copy['id']]['point'] && !str_contains(json_encode($conditions->published([$x['id']])), 'water_out'), 'Point of two keys with the same parameters, or parameters in plain text');
check(Items_Service_AttributeConditions::point(['kind' => 'k', 'parameters_json' => '{"b":"1","a":"2"}']) === Items_Service_AttributeConditions::point(['kind' => 'k', 'parameters_json' => '{"a":"2","b":"1"}']) && Items_Service_AttributeConditions::point(['kind' => 'k', 'parameters_json' => '{"a":"2"}']) !== Items_Service_AttributeConditions::point(['kind' => 'j', 'parameters_json' => '{"a":"2"}']), 'Point depends on key order or ignores the kind');
check(Items_Service_AttributeConditions::publicText($published[$a2['id']]) === 'A35/W7 nach EN 14511:2022 (EN 14511:2022)' && Items_Service_AttributeConditions::publicText(['title' => ' A7/W35 ', 'basis' => null, 'point' => 'x', 'kind' => 'k']) === 'A7/W35', 'Public text of a condition');
Zend_Registry::set('SiteContext', new class { public function getClientId(): int { return 8; } });
check(array_keys($conditions->published([$a2['id'], 900])) === [900], 'A site read conditions of another owner');

// The kinds of real data sheets: part load points of EN 14825, the IPLV and an air/water point with wet bulb and
// glycol are stored canonically, labelled and offered by the form; a broken cross rule stores nothing.
Zend_Registry::set('SiteContext', new class { public function getClientId(): int { return 7; } });
$count = (int)$adapter->fetchOne('SELECT COUNT(*) FROM itematrcondition');
$tbiv = $conditions->create(['kind' => 'part_load_point', 'title' => 'Teillast 55 °C mittel Tbiv', 'conditionkey' => 'pl55_avg_tbiv', 'parameters' => ['standard' => 'EN 14825', 'climate' => 'average', 'application' => '55', 'limit' => 'bivalent']]);
$tj = $conditions->create(['kind' => 'part_load_point', 'title' => 'Teillast 55 °C mittel Tj -7', 'conditionkey' => 'pl55_avg_m7', 'parameters' => ['standard' => 'EN 14825', 'climate' => 'average', 'application' => '55', 'outdoor' => '-7,0']]);
$iplv = $conditions->create(['kind' => 'integrated_part_load', 'title' => 'IPLV', 'conditionkey' => 'iplv', 'parameters' => ['standard' => 'AHRI 551/591']]);
$brine = $conditions->create(['kind' => 'rating_point_air_water', 'title' => 'A35/W-3-8 Glykol', 'conditionkey' => 'a35_brine', 'basis' => 'EN 14511', 'parameters' => ['mode' => 'cooling', 'air_in' => '35', 'water_in' => '-3', 'water_out' => '-8', 'fluid' => 'ethylene_glycol', 'fluid_share' => '35']]);
$wet = $conditions->create(['kind' => 'rating_point_air_water', 'title' => 'A7(6)/W30-35', 'conditionkey' => 'a7_6_w35', 'basis' => 'EN 14511', 'parameters' => ['mode' => 'heating', 'air_in' => '7', 'air_wet' => '6', 'water_in' => '30', 'water_out' => '35']]);
check([$tbiv['label'], $tj['label'], $iplv['label'], $brine['label'], $wet['label']] === ['EN 14825, 55 °C, Tbiv', 'EN 14825, 55 °C, Tj -7.0 °C', 'AHRI 551/591', 'A35/W-3--8 EG 35 %', 'A7(6)/W30-35'], 'Labels of the new kinds: ' . json_encode([$tbiv['label'], $tj['label'], $iplv['label'], $brine['label'], $wet['label']]));
check($adapter->fetchOne('SELECT parameters_json FROM itematrcondition WHERE id = ?', [$brine['id']]) === '{"mode":"cooling","air_in":"35","water_out":"-8","water_in":"-3","fluid":"ethylene_glycol","fluid_share":"35"}', 'Stored glycol point not canonical');
check(refused(fn() => $conditions->create(['kind' => 'part_load_point', 'title' => 'Teillast ohne Punkt', 'parameters' => ['standard' => 'EN 14825', 'climate' => 'average', 'application' => '35']]), 'ITEMS_CONDITION_ONE_OF_PART_LOAD_POINT'), 'Part load point without Tj or reference point');
check(refused(fn() => $conditions->create(['kind' => 'rating_point_air_water', 'title' => 'Glykol ohne Anteil', 'parameters' => ['mode' => 'cooling', 'air_in' => '35', 'water_out' => '-8', 'fluid' => 'ethylene_glycol']]), 'ITEMS_CONDITION_FLUID_SHARE'), 'Glycol without share');
check((int)$adapter->fetchOne('SELECT COUNT(*) FROM itematrcondition') === $count + 5, 'A refused condition of a new kind was stored');
$kinds = $conditions->kinds();
check(array_column($kinds['part_load_point']['parameters'], 'name') === ['standard', 'climate', 'application', 'outdoor', 'limit'] && $kinds['part_load_point']['parameters'][3]['unit'] === '°C' && $kinds['integrated_part_load']['parameters'][0]['choices'] === ['AHRI 551/591' => 'AHRI 551/591']
	&& array_column($kinds['part_load_point']['parameters'], 'oneOf', 'name') === ['standard' => false, 'climate' => false, 'application' => false, 'outdoor' => true, 'limit' => true] && $kinds['part_load_point']['rule'] === 'ITEMS_CONDITION_ONE_OF_PART_LOAD_POINT' && !isset($kinds['rating_point_air_water']['rule']), 'Form of the new kinds: ' . json_encode([$kinds['part_load_point'], $kinds['integrated_part_load']]));
check(array_column($kinds['rating_point_air_water']['parameters'], 'name') === ['mode', 'air_in', 'water_out', 'water_in', 'spread', 'air_wet', 'fluid', 'fluid_share'] && $kinds['rating_point_air_water']['parameters'][7]['unit'] === '%', 'Form of the air/water point');

// A new revision starts internal, also of a public condition; marking it internal again hides it from sites.
$iplvPublic = $conditions->publish($iplv['id'], true);
$iplv2 = $conditions->revise($iplv['id'], ['title' => 'IPLV (SI)', 'parameters' => ['standard' => 'AHRI 551/591']]);
check($iplvPublic['published'] && $iplv2['revision'] === 2 && $iplv2['published'] === false && array_keys(Items_Service_AttributeConditions::published([$iplv['id'], $iplv2['id']])) === [$iplv['id']], 'A revision of a public condition started public');
check($conditions->publish($iplv['id'], false)['published'] === false && Items_Service_AttributeConditions::published([$iplv['id'], $iplv2['id']]) === [], 'A condition marked internal still read by a site');
// A condition of a kind the code does not know (stored past the application, VM-119) shows its title and the kind as
// unknown on the item page and the condition page; reading writes nothing.
$adapter->insert('itematrcondition', ['id' => 950, 'clientid' => 7, 'conditionkey' => 'legacy', 'revision' => 1, 'kind' => 'legacy_kind', 'title' => 'Alter Punkt', 'parameters_json' => '{"a":"1"}', 'created' => '2026-01-01 00:00:00', 'createdby' => 42]);
$adapter->update('itematr', ['conditionid' => 950], 'id = 3');
$state = static fn(): string => json_encode([$adapter->fetchAll('SELECT * FROM itematrcondition ORDER BY id'), $adapter->fetchAll('SELECT * FROM itematr ORDER BY id')]);
$before = $state();
$legacy = array_values(array_filter($settings->forItem(1)['groups'][0]['attributes'] ?? [], static fn(array $row): bool => $row['id'] === 3))[0]['condition'] ?? null;
$listed = array_column($conditions->all(), null, 'id')[950] ?? null;
check($legacy !== null && $legacy['id'] === 950 && $legacy['title'] === 'Alter Punkt' && $legacy['label'] === '' && $listed['kindTitle'] === 'ITEMS_CONDITION_KIND_UNKNOWN' && $listed['label'] === '' && $state() === $before, 'Unknown kind on the item or condition page: ' . json_encode([$legacy, $listed]));

// Wording in further languages (VM-93): the languages of the tenant's websites and documents besides the main one. A
// translation changes only the wording, also of a revision in use or public; a site reads it for its language, field
// by field, and filter keys keep the main-language wording.
$translated = static fn(): string => json_encode($adapter->fetchAll('SELECT * FROM itematrconditiontext ORDER BY id'));
check($conditions->languages() === [] && refused(fn() => $conditions->translate($a2['id'], ['en_US' => ['title' => 'A35/W7 to EN 14511']]), 'ITEMS_CONDITION_INVALID_LANGUAGE'), 'A translation without a further language');
foreach([[7, 'de_DE', 1], [7, 'fr_FR', 2], [8, 'nl_NL', 1]] as [$client, $code, $order]) $adapter->insert('language', ['clientid' => $client, 'code' => $code, 'name' => $code, 'ordering' => $order]);
$adapter->insert('language', ['clientid' => 7, 'code' => 'es_ES', 'name' => 'es', 'ordering' => 3, 'deleted' => 1]);
foreach([[7, 'en-US'], [7, 'de_DE'], [8, 'it_IT']] as [$client, $code]) $adapter->insert('shop', ['clientid' => $client, 'language' => $code, 'title' => 'Site ' . $code]);
$conditions = new Items_Service_AttributeConditions();
check(array_keys($conditions->languages()) === ['en_US', 'fr_FR'], 'Further languages of the tenant: ' . json_encode($conditions->languages()));
$before = json_encode($adapter->fetchRow('SELECT * FROM itematrcondition WHERE id = ?', [$a2['id']]));
check(refused(fn() => $conditions->update($a2['id'], ['title' => 'A35/W7 geändert'] + $airWater), 'ITEMS_CONDITION_USED'), 'A used revision changed');
$english = $conditions->translate($a2['id'], ['en-US' => ['title' => ' A35/W7 to EN 14511:2022 ', 'basis' => ''], 'fr_FR' => ['title' => '', 'basis' => '']]);
check($english['texts'] === ['en_US' => ['title' => 'A35/W7 to EN 14511:2022', 'basis' => null]] && json_encode($adapter->fetchRow('SELECT * FROM itematrcondition WHERE id = ?', [$a2['id']])) === $before
	&& (int)$adapter->fetchOne('SELECT createdby FROM itematrconditiontext') === 42 && (int)$adapter->fetchOne('SELECT clientid FROM itematrconditiontext') === 7, 'Translation of a used revision: ' . json_encode($english));
$site = Items_Service_AttributeConditions::published([$a2['id']], 'en-US')[$a2['id']] ?? [];
$main = Items_Service_AttributeConditions::published([$a2['id']])[$a2['id']] ?? [];
check($site['title'] === 'A35/W7 to EN 14511:2022' && $site['basis'] === 'EN 14511:2022' && $site['point'] === $main['point'] && $site['facettext'] === 'A35/W7 nach EN 14511:2022 (EN 14511:2022)' && $main['facettext'] === $site['facettext']
	&& $main['title'] === 'A35/W7 nach EN 14511:2022' && Items_Service_AttributeConditions::published([$a2['id']], 'fr_FR')[$a2['id']]['title'] === $main['title'] && Items_Service_AttributeConditions::published([$a2['id']], "en_US' OR 1=1")[$a2['id']]['title'] === $main['title'], 'Site wording per language: ' . json_encode([$site, $main]));
check(Items_Service_AttributeConditions::publicText($site) === 'A35/W7 to EN 14511:2022 (EN 14511:2022)', 'Public text of a translated condition');
$changed = $conditions->translate($a2['id'], ['en_US' => ['title' => 'A35/W7 to EN 14511:2022', 'basis' => 'EN 14511-2:2022']]);
check($changed['texts']['en_US']['basis'] === 'EN 14511-2:2022' && (int)$adapter->fetchOne('SELECT modifiedby FROM itematrconditiontext') === 42 && $adapter->fetchOne('SELECT modified FROM itematrconditiontext') !== null, 'A changed translation not recorded');
// Reading, writing and the tenant: edit permission, own conditions and own languages only, checked text.
$adapter->update('permission', ['items' => json_encode(['item' => ['view']])], 'userid = 42');
check(refused(fn() => $conditions->translate($a2['id'], ['en_US' => ['title' => 'x']]), 'MESSAGES_ACCESS_DENIED'), 'A translation with the view permission only');
$adapter->update('permission', ['items' => json_encode(['item' => ['view', 'edit']])], 'userid = 42');
$state = $translated();
check(refused(fn() => $conditions->translate(900, ['en_US' => ['title' => 'x']]), 'ITEMS_CONDITION_NOT_FOUND') && refused(fn() => $conditions->translate($a2['id'], ['it_IT' => ['title' => 'x']]), 'ITEMS_CONDITION_INVALID_LANGUAGE')
	&& refused(fn() => $conditions->translate($a2['id'], ['es_ES' => ['title' => 'x']]), 'ITEMS_CONDITION_INVALID_LANGUAGE') && refused(fn() => $conditions->translate($a2['id'], ['en_US' => ['title' => ['x']]]), 'MESSAGES_INVALID_REQUEST')
	&& refused(fn() => $conditions->translate($a2['id'], ['en_US' => ['title' => "A\x07"]]), 'ITEMS_CONDITION_INVALID_TEXT') && refused(fn() => $conditions->translate($a2['id'], 'x'), 'MESSAGES_INVALID_REQUEST')
	&& refused(fn() => $conditions->translate($a2['id'], ['en_US' => ['title' => str_repeat('x', 256)]]), 'ITEMS_CONDITION_INVALID_TEXT') && $translated() === $state, 'A refused translation was stored');
$adapter->insert('itematrconditiontext', ['clientid' => 8, 'conditionid' => 900, 'language' => 'en_US', 'title' => 'Foreign wording', 'created' => '2026-12-30 10:00:00']);
Zend_Registry::set('SiteContext', new class { public function getClientId(): int { return 8; } });
check(Items_Service_AttributeConditions::published([900, $a2['id']], 'en_US') === [900 => Items_Service_AttributeConditions::published([900], 'en_US')[900]] && Items_Service_AttributeConditions::published([900], 'en_US')[900]['title'] === 'Foreign wording', 'Wording of another tenant');
Zend_Registry::set('SiteContext', new class { public function getClientId(): int { return 7; } });
check(!in_array('Foreign wording', array_merge(...array_map(static fn(array $row): array => array_column($row['texts'], 'title'), $conditions->all())), true), 'Translations of another tenant listed');
// One wording names one point in every language: a translation may not show the wording of a condition of the same kind
// with another point, nor give a condition with the same point but another main wording the same label.
$p1 = $conditions->create(['kind' => 'rating_point_water_water', 'title' => 'W10/W35 Normpunkt', 'basis' => 'EN 14511', 'conditionkey' => 'vm93_a', 'parameters' => ['mode' => 'heating', 'source_in' => '10', 'sink_out' => '35']]);
$p2 = $conditions->create(['kind' => 'rating_point_water_water', 'title' => 'W10/W45', 'basis' => 'EN 14511', 'conditionkey' => 'vm93_b', 'parameters' => ['mode' => 'heating', 'source_in' => '10', 'sink_out' => '45'], 'texts' => ['fr_FR' => ['title' => 'W10/W45 (fr)']]]);
check($p2['texts'] === ['fr_FR' => ['title' => 'W10/W45 (fr)', 'basis' => null]] && $p1['texts'] === [], 'Translations of a new condition: ' . json_encode([$p1['texts'], $p2['texts']]));
$state = $translated();
check(refused(fn() => $conditions->translate($p2['id'], ['en_US' => ['title' => 'w10/w35 normpunkt']]), 'ITEMS_CONDITION_LABEL_TAKEN_TRANSLATION') && $translated() === $state, 'A translation names the wording of another point');
check($conditions->translate($p1['id'], ['en_US' => ['title' => 'W10/W35']])['texts']['en_US']['title'] === 'W10/W35', 'A translation of the same point with its own wording refused');
$p3 = $conditions->create(['kind' => 'rating_point_water_water', 'title' => 'W10/W35 Kopie', 'basis' => 'EN 14511', 'conditionkey' => 'vm93_d', 'parameters' => ['mode' => 'heating', 'source_in' => '10', 'sink_out' => '35']]);
$state = $translated();
check(refused(fn() => $conditions->translate($p3['id'], ['en_US' => ['title' => 'W10/W35', 'basis' => '']]), 'ITEMS_CONDITION_LABEL_TAKEN_TRANSLATION') && $translated() === $state, 'Two main wordings with one label in a language');
check(refused(fn() => $conditions->create(['kind' => 'rating_point_water_water', 'title' => 'W10/W35 Neu', 'conditionkey' => 'vm93_c', 'parameters' => ['mode' => 'heating', 'source_in' => '10', 'sink_out' => '55'], 'texts' => ['fr_FR' => ['title' => 'W10/W45 (fr)', 'basis' => 'EN 14511']]]), 'ITEMS_CONDITION_LABEL_TAKEN_TRANSLATION')
	&& (int)$adapter->fetchOne("SELECT COUNT(*) FROM itematrcondition WHERE conditionkey = 'vm93_c'") === 0, 'A new condition with the translated wording of another point');
// A change that sends a translation another point shows in that language is refused, and stores nothing.
check(refused(fn() => $conditions->update($p2['id'], ['title' => 'W10/W45', 'basis' => 'EN 14511', 'parameters' => ['mode' => 'heating', 'source_in' => '10', 'sink_out' => '45'], 'texts' => ['en_US' => ['title' => 'W10/W35']]]), 'ITEMS_CONDITION_LABEL_TAKEN_TRANSLATION') && $translated() === $state && $conditions->get($p2['id'])['title'] === 'W10/W45', 'A translation equal to the wording of another point in its language');
// A change keeps the translations unless it sends them; sent empty, they are removed.
$kept = $conditions->update($p2['id'], ['title' => 'W10/W45 Neu', 'basis' => 'EN 14511', 'parameters' => ['mode' => 'heating', 'source_in' => '10', 'sink_out' => '45']]);
check($kept['texts'] === $p2['texts'], 'A change without translations dropped them');
check($conditions->update($p2['id'], ['title' => 'W10/W45 Neu', 'basis' => 'EN 14511', 'parameters' => ['mode' => 'heating', 'source_in' => '10', 'sink_out' => '45'], 'texts' => []])['texts'] === [] && (int)$adapter->fetchOne('SELECT COUNT(*) FROM itematrconditiontext WHERE conditionid = ?', [$p2['id']]) === 0, 'Translations sent empty not removed');
// A new revision takes over the translations of the one it replaces unless it sends its own; it starts internal, so a site reads none of it.
$p1r = $conditions->revise($p1['id'], ['title' => 'W10/W35 Normpunkt 2', 'basis' => 'EN 14511', 'parameters' => ['mode' => 'heating', 'source_in' => '10', 'sink_out' => '35']]);
check($p1r['texts'] === ['en_US' => ['title' => 'W10/W35', 'basis' => null]] && $conditions->get($p1['id'])['texts'] === $p1r['texts'] && $p1r['published'] === false && Items_Service_AttributeConditions::published([$p1r['id']], 'en_US') === [], 'Translations of a new revision: ' . json_encode($p1r));
$own = $conditions->revise($p1r['id'], ['title' => 'W10/W35 Normpunkt 3', 'basis' => 'EN 14511', 'parameters' => ['mode' => 'heating', 'source_in' => '10', 'sink_out' => '35'], 'texts' => ['fr_FR' => ['title' => 'W10/W35 (fr)']]]);
check(array_keys($own['texts']) === ['fr_FR'] && array_keys($conditions->get($p1r['id'])['texts']) === ['en_US'], 'Own translations of a new revision');
// A removed condition keeps its translations; a language the tenant no longer uses keeps its rows on the next save.
$adapter->update('language', ['deleted' => 1], "code = 'fr_FR'");
$conditions = new Items_Service_AttributeConditions();
check($conditions->translate($own['id'], ['en_US' => ['title' => 'W10/W35 (en)']])['texts'] === ['en_US' => ['title' => 'W10/W35 (en)', 'basis' => null], 'fr_FR' => ['title' => 'W10/W35 (fr)', 'basis' => null]], 'A language no longer used lost its translation');
check(array_column($conditions->all(), 'texts', 'id')[$a2['id']] === ['en_US' => ['title' => 'A35/W7 to EN 14511:2022', 'basis' => 'EN 14511-2:2022']], 'Translations in the list');
// Titles in further languages (VM-187), once per tenant: an attribute by its key, a group by its main-language title,
// trimmed and compared exactly (case counts, as the import groups groups by their exact title). Only the shown title
// changes; lookups by title and keys keep the main-language wording.
$titles = new Items_Service_AttributeTitles();
$named = static fn(): string => json_encode($adapter->fetchAll('SELECT * FROM itematrtitletext ORDER BY id'));
$described = static function(int $item, string $what, int $id) use ($settings): ?array {
	foreach($settings->forItem($item)['groups'] as $group) {
		if($what === 'group' && $group['id'] === $id) return $group;
		foreach($group['attributes'] as $attribute) if($what === 'attribute' && $attribute['id'] === $id) return $attribute;
	}
	return null;
};
foreach([[50, 1, ' Leistung '], [51, 2, 'Leistung'], [52, 2, 'leistung']] as [$id, $item, $title]) $adapter->insert('itematrset', ['id' => $id, 'parentid' => $item, 'title' => $title, 'ordering' => $id, 'clientid' => 7]);
check(array_keys($titles->languages()) === ['en_US'] && array_keys($settings->forItem(1)['titleLanguages']) === ['en_US'], 'Further languages for titles');
check($described(2, 'attribute', 2)['titleTexts'] === [] && $described(2, 'group', 51)['titleTexts'] === [], 'Titles before a translation');
Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => 1, 'clientid' => 7, 'language' => 'en_US']));
$site = new Shops_Model_DbTable_Itematr();
$found = count($site->getPositionsByTitle('Kälteleistung'));
check($titles->save(1, 'attribute', 1, 'en-US', ' Cooling capacity ') === ['en_US' => 'Cooling capacity'] && $adapter->fetchRow('SELECT clientid, kind, name, language, createdby FROM itematrtitletext') == ['clientid' => 7, 'kind' => 'attribute', 'name' => 'cooling_capacity', 'language' => 'en_US', 'createdby' => 42], 'A key title saved: ' . $named());
check($described(2, 'attribute', 2)['titleTexts'] === ['en_US' => 'Cooling capacity'] && $described(2, 'attribute', 2)['title'] === 'Kälteleistung', 'The title of a key on another item of the tenant');
check($found === 2 && count($site->getPositionsByTitle('Kälteleistung')) === 2 && count($site->getPositionsByTitle('Cooling capacity')) === 0, 'A site finds its positions by the main title only');
// A group by its trimmed title, exactly: another case is another group title.
check($titles->save(1, 'group', 50, 'en_US', 'Performance') === ['en_US' => 'Performance'] && $adapter->fetchOne("SELECT name FROM itematrtitletext WHERE kind = 'group'") === 'Leistung', 'A group title saved under its trimmed title');
check($described(2, 'group', 51)['titleTexts'] === ['en_US' => 'Performance'] && $described(2, 'group', 52)['titleTexts'] === [] && $described(1, 'group', 50)['titleTexts'] === ['en_US' => 'Performance'], 'Group titles compared exactly after trimming');
check($titles->save(2, 'group', 52, 'en_US', 'performance') === ['en_US' => 'performance'] && (int)$adapter->fetchOne("SELECT COUNT(*) FROM itematrtitletext WHERE kind = 'group'") === 2, 'A title of another case is a second group title');
$output = Items_Service_AttributeTitles::titles(7, 'en-US', ['cooling_capacity', 'unknown', null], [' Leistung', 'leistung', 'Leistung ', 'Sonstiges']);
check($output === ['attribute' => ['cooling_capacity' => 'Cooling capacity'], 'group' => ['Leistung' => 'Performance', 'leistung' => 'performance']], 'Titles for output: ' . json_encode($output));
check(Items_Service_AttributeTitles::attribute($output, 'cooling_capacity', 'Kälteleistung') === 'Cooling capacity' && Items_Service_AttributeTitles::attribute($output, null, 'Farbe') === 'Farbe' && Items_Service_AttributeTitles::group($output, ' Leistung ') === 'Performance' && Items_Service_AttributeTitles::group($output, 'Sonstiges') === 'Sonstiges', 'Shown titles');
check(Items_Service_AttributeTitles::titles(8, 'en_US', ['cooling_capacity'], ['Leistung']) === ['attribute' => [], 'group' => []] && Items_Service_AttributeTitles::titles(7, null, ['cooling_capacity'], []) === ['attribute' => [], 'group' => []]
	&& Items_Service_AttributeTitles::titles(7, 'de_DE', ['cooling_capacity'], []) === ['attribute' => [], 'group' => []] && Items_Service_AttributeTitles::titles(7, "en_US' OR 1=1", ['cooling_capacity'], []) === ['attribute' => [], 'group' => []], 'Titles of another tenant, language or none');
// Refused: without a key, a foreign or removed row, a language not used, an invalid title, the view permission only.
$state = $named();
check(refused(fn() => $titles->save(1, 'attribute', 3, 'en_US', 'Colour'), 'ITEMS_ATTRIBUTE_TITLE_NO_KEY') && refused(fn() => $titles->save(1, 'attribute', 2, 'en_US', 'x'), 'ITEMS_ATTRIBUTE_NOT_FOUND')
	&& refused(fn() => $titles->save(2, 'attribute', 4, 'en_US', 'x'), 'ITEMS_ATTRIBUTE_NOT_FOUND') && refused(fn() => $titles->save(1, 'group', 51, 'en_US', 'x'), 'ITEMS_ATTRIBUTE_GROUP_NOT_FOUND')
	&& refused(fn() => $titles->save(1, 'attribute', 1, 'de_DE', 'x'), 'ITEMS_CONDITION_INVALID_LANGUAGE') && refused(fn() => $titles->save(1, 'attribute', 1, 'fr_FR', 'x'), 'ITEMS_CONDITION_INVALID_LANGUAGE')
	&& refused(fn() => $titles->save(1, 'attribute', 1, 'en_US', "A\x07"), 'ITEMS_ATTRIBUTE_TITLE_INVALID') && refused(fn() => $titles->save(1, 'attribute', 1, 'en_US', str_repeat('x', 256)), 'ITEMS_ATTRIBUTE_TITLE_INVALID')
	&& refused(fn() => $titles->save(1, 'option', 1, 'en_US', 'x'), 'MESSAGES_INVALID_REQUEST') && $named() === $state, 'A refused title was stored');
$adapter->insert('itematr', ['id' => 60, 'parentid' => 3, 'itemid' => 3, 'atrsetid' => 0, 'title' => 'Fremd', 'attrkey' => 'cooling_capacity', 'ordering' => 1, 'clientid' => 8]);
check(refused(fn() => $titles->save(3, 'attribute', 60, 'en_US', 'x'), 'ITEMS_ATTRIBUTE_NOT_FOUND') && $named() === $state, 'A title saved through a foreign item');
$adapter->update('permission', ['items' => json_encode(['item' => ['view']])], 'userid = 42');
check(refused(fn() => $titles->save(1, 'attribute', 1, 'en_US', 'x'), 'MESSAGES_ACCESS_DENIED') && $named() === $state, 'A title saved with the view permission only');
$adapter->update('permission', ['items' => json_encode(['item' => ['view', 'edit']])], 'userid = 42');
// The same title writes nothing; a changed one records who changed it; an empty one removes the translation.
check($titles->save(1, 'attribute', 1, 'en_US', 'Cooling capacity') === ['en_US' => 'Cooling capacity'] && $named() === $state, 'An unchanged title was written');
check($titles->save(2, 'attribute', 2, 'en_US', 'Cooling output') === ['en_US' => 'Cooling output'] && (int)$adapter->fetchOne("SELECT modifiedby FROM itematrtitletext WHERE kind = 'attribute'") === 42, 'A changed title');
check($titles->save(1, 'attribute', 1, 'en_US', ' ') === [] && (int)$adapter->fetchOne("SELECT COUNT(*) FROM itematrtitletext WHERE kind = 'attribute'") === 0, 'An empty title removes the translation');
// Two first saves at the same time (VM-202): another request adds its title to the free key and has not committed yet
// while this save runs; this save waits for it and then changes that row, instead of failing on the unique key or ending
// in a deadlock. The steps are handed over, not timed (VM-230): the other request tells when its row is added, and
// commits only once this save waits for it (at most 10 s). It adds the row as a save does, not after SELECT … FOR UPDATE,
// whose lock on the row just deleted above (not yet purged) does not cover the key, so this save would not wait.
$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
$pid = pcntl_fork();
if($pid === 0) {
	try {
		$other = new PDO('mysql:unix_socket=' . $socket . ';dbname=dewawi_attribute_conditions_test;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
		$other->beginTransaction();
		$other->exec("INSERT INTO itematrtitletext (clientid, kind, name, language, title, created, createdby) VALUES (7, 'attribute', 'cooling_capacity', 'en_US', 'Cooling power', NOW(), 43)");
		fwrite($pair[1], "added\n");
		for($wait = 0; $wait < 200 && !(int)$other->query("SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_state = 'LOCK WAIT'")->fetchColumn(); $wait++) usleep(50000);
		$other->commit();
	} finally {
		// Ends without closing the connection the child shares with this test.
		posix_kill(posix_getpid(), SIGKILL);
	}
}
stream_set_timeout($pair[0], 60);
check(fgets($pair[0]) === "added\n", 'The other request added its title');
$raced = $titles->save(1, 'attribute', 1, 'en_US', 'Cooling capacity');
pcntl_waitpid($pid, $status);
$row = $adapter->fetchRow("SELECT COUNT(*) AS n, MAX(title) AS title, MAX(createdby) AS createdby, MAX(modifiedby) AS modifiedby FROM itematrtitletext WHERE kind = 'attribute'");
check($raced === ['en_US' => 'Cooling capacity'] && $row == ['n' => 1, 'title' => 'Cooling capacity', 'createdby' => 43, 'modifiedby' => 42], 'Two first saves at the same time: ' . json_encode([$raced, $row]));
echo "PASS attribute-conditions-db ($checks checks)\n";
