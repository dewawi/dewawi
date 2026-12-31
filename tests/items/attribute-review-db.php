<?php

// Run with: python3 tests/items/attribute-review-db.py (isolated MariaDB only).
// PE-7a: origin and check of technical attribute values. Only the explicit action of a person with the edit right checks
// or unchecks a value, with time and person from the session; the check binds the hash of the value, so any later change
// on any write path shows the value as changed. Imports give origin import (a value from AI stays AI) and never check;
// copies drop the check; naming an approved data set makes a value of dataset origin.
if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if(!isset($argv[1]) || !str_starts_with($argv[1], '/tmp/dewawi-attribute-review-db-')) {
	echo "SKIP: start the isolated database with python3 tests/items/attribute-review-db.py\n";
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
$bootstrap->exec('CREATE DATABASE dewawi_attribute_review_test');
$bootstrap = null;
$adapter = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '',
	'dbname' => 'dewawi_attribute_review_test', 'charset' => 'utf8mb4']);
$schema = file_get_contents($root . '/install/config/structure.sql');
foreach(['client', 'user', 'item', 'permission', 'itematr', 'itematrset', 'itematrcondition', 'technicaldataset', 'itemtechnicalprofile', 'language', 'shop', 'itematrconditiontext', 'itematrtitletext'] as $table) {
	if(!preg_match('/CREATE TABLE IF NOT EXISTS `' . $table . '` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)
		&& !preg_match('/CREATE TABLE `' . $table . '` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)) throw new RuntimeException('Missing schema for ' . $table);
	$adapter->query($match[0]);
}
Zend_Db_Table::setDefaultAdapter($adapter);
foreach([7, 8] as $client) $adapter->insert('client', ['id' => $client]);
foreach([[42, 7, 'Prüferin'], [43, 7, null], [44, 8, 'Fremdes Konto']] as [$id, $client, $name]) $adapter->insert('user', ['id' => $id, 'name' => $name, 'password' => 'x', 'clientid' => $client]);
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0, 'modules' => []]);
Zend_Registry::set('User', ['id' => 42, 'clientid' => 7]);
foreach([[1, 7], [2, 7], [3, 8]] as [$id, $client]) $adapter->insert('item', ['id' => $id, 'sku' => 'SKU-' . $id, 'title' => 'Item ' . $id, 'catid' => 0, 'parentid' => 0, 'shopid' => 0, 'clientid' => $client]);
$attribute = static function(int $id, int $item, string $title, string $value, array $values = []) use ($adapter): void {
	$adapter->insert('itematr', $values + ['id' => $id, 'parentid' => $item, 'itemid' => $item, 'atrsetid' => 0, 'sku' => 'SKU-' . $item, 'title' => $title, 'value' => $value, 'ordering' => $id, 'clientid' => 7]);
};
$attribute(1, 1, 'Kälteleistung', '12.5', ['attrkey' => 'cooling_capacity', 'datatype' => 'number', 'unitcode' => 'kW', 'origin' => 'import']);
$attribute(2, 1, 'Kältemittel', 'R290', ['origin' => 'ai']);
$attribute(3, 1, 'Farbe', 'grau');
$attribute(4, 1, 'Alt', 'x', ['deleted' => 1]);
$attribute(30, 3, 'Fremd', 'y', ['clientid' => 8]);
$settings = new Items_Service_AttributeSettings();
$find = static function(int $id) use ($settings): array {
	foreach($settings->forItem(1)['groups'] as $group) foreach($group['attributes'] as $described) if($described['id'] === $id) return $described;
	throw new RuntimeException('Attribute ' . $id . ' is missing');
};
$check = static fn(int $id): array => $adapter->fetchRow('SELECT reviewed, reviewedby, reviewhash, origin FROM itematr WHERE id = ?', [$id]);
$row = static fn(int $id): array => $adapter->fetchRow('SELECT * FROM itematr WHERE id = ?', [$id]);

// The hash covers the canonical state: identity, data type, unit, title, value and texts, condition and sources; an empty
// text equals NULL, and fields outside the state (level, order, check itself) do not count.
$base = $row(1);
$hash = Items_Service_AttributeReview::hash($base);
check(preg_match('/^[0-9a-f]{64}$/D', $hash) === 1 && $hash === Items_Service_AttributeReview::hash(['description' => ''] + $base) && $hash === Items_Service_AttributeReview::hash(['visibility' => 'internal', 'ordering' => 9, 'reviewed' => '2026-01-01 00:00:00'] + $base), 'The hash depends on fields outside the state');
foreach(['attrkey' => 'other', 'instancekey' => '2', 'datatype' => 'text', 'unitcode' => 'W', 'title' => 'Leistung', 'value' => '12.6', 'uom' => 'kW', 'conditionid' => '5', 'sourceversionid' => '9', 'sourcepage' => '3'] as $field => $value) {
	check(Items_Service_AttributeReview::hash([$field => $value] + $base) !== $hash, 'The hash ignores ' . $field);
}
check(Items_Service_AttributeReview::state($base) === 'unchecked' && Items_Service_AttributeReview::state($row(2)) === 'unchecked' && Items_Service_AttributeReview::state($row(3)) === ''
	&& Items_Service_AttributeReview::state(['origin' => 'manual'] + $row(3)) === '', 'Unchecked origins are wrong');
check(Items_Service_AttributeReview::imported(null) === 'import' && Items_Service_AttributeReview::imported(['origin' => 'ai']) === 'ai' && Items_Service_AttributeReview::imported(['origin' => 'document']) === 'import', 'The import origin is wrong');

// Checking needs the edit right; the view right shows the state only.
$adapter->insert('permission', ['userid' => 42, 'items' => json_encode(['item' => ['view']]), 'clientid' => 7]);
$described = $find(1);
check($described['reviewState'] === 'unchecked' && $described['reviewedAt'] === null && $described['reviewedAtText'] === null && $described['reviewedBy'] === null && $described['sourceKind'] === 'import' && $described['sourceLabel'] === '', 'An unchecked import is described wrongly: ' . json_encode(array_intersect_key($described, array_flip(['reviewState', 'reviewedAt', 'reviewedBy', 'sourceKind', 'sourceLabel']))));
check(refused(fn() => $settings->review(1, 1, true), 'MESSAGES_ACCESS_DENIED') && $check(1)['reviewed'] === null, 'A value was checked with the view right only');
$adapter->update('permission', ['items' => json_encode(['item' => ['view', 'edit']])], 'userid = 42');

// The check stores time and person of the session and the hash of the stored value; nothing else changes.
$before = $row(1);
$marked = $settings->review(1, 1, true);
$stored = $check(1);
check($marked['reviewState'] === 'checked' && $marked['reviewedBy'] === 'Prüferin' && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/D', (string)$marked['reviewedAt']) === 1, 'A check is described wrongly: ' . json_encode($marked));
check((int)$stored['reviewedby'] === 42 && $stored['reviewhash'] === $hash && abs(strtotime($stored['reviewed']) - time()) < 120 && $stored['origin'] === 'import', 'A check stored the wrong values: ' . json_encode($stored));
check(array_diff_assoc($row(1), $before) === array_intersect_key($row(1), array_flip(['reviewed', 'reviewedby', 'reviewhash'])), 'A check changed the value or its record');
check(refused(fn() => $settings->setAttribute(1, 1, 'reviewed', '2026-01-01 00:00:00'), 'MESSAGES_INVALID_REQUEST') && refused(fn() => $settings->setAttribute(1, 1, 'reviewhash', $hash), 'MESSAGES_INVALID_REQUEST')
	&& refused(fn() => $settings->setAttribute(1, 1, 'origin', 'manual'), 'MESSAGES_INVALID_REQUEST') && $check(1) === $stored, 'A check or origin was written as a field');

// Every change of the value shows it as changed since the check: the item page fields and the position form alike.
$settings->setAttribute(1, 1, 'unitcode', 'W');
check($find(1)['reviewState'] === 'changed' && $find(1)['reviewedBy'] === 'Prüferin' && $check(1)['origin'] === 'manual', 'A unit change kept the value checked or its origin');
$settings->setAttribute(1, 1, 'unitcode', 'kW');
check($find(1)['reviewState'] === 'checked', 'The value is not checked again when its state is back');
(new Items_Model_DbTable_Itematr())->updatePosition(1, ['value' => '13']);
check($find(1)['reviewState'] === 'changed', 'A value change from the position form kept the value checked');
$settings->review(1, 1, true);
check($find(1)['reviewState'] === 'checked' && $check(1)['reviewhash'] === Items_Service_AttributeReview::hash($row(1)), 'A new check did not bind the current value');
$settings->setAttribute(1, 1, 'visibility', 'internal');
check($find(1)['reviewState'] === 'checked', 'A level change touched the check');

// Unchecking removes time, person and hash; an imported value is unchecked again.
$adapter->update('itematr', ['origin' => 'import'], 'id = 1');
$unmarked = $settings->review(1, 1, false);
check($unmarked['reviewState'] === 'unchecked' && $unmarked['reviewedAt'] === null && $unmarked['reviewedBy'] === null && $check(1) === ['reviewed' => null, 'reviewedby' => null, 'reviewhash' => null, 'origin' => 'import'], 'Unchecking left a check');

// Accounts of other clients, unnamed and removed accounts are never empty and never named.
foreach([43, 44, 99] as $user) {
	$adapter->update('itematr', ['reviewed' => '2026-01-02 08:30:00', 'reviewedby' => $user, 'reviewhash' => Items_Service_AttributeReview::hash($row(3))], 'id = 3');
	check($find(3)['reviewState'] === 'checked' && $find(3)['reviewedBy'] === 'ITEMS_ATTRIBUTE_REVIEWER_UNKNOWN' && $find(3)['reviewedAt'] === '2026-01-02 08:30', 'An account without a readable name is shown: ' . $user);
}

// The time of a check is also given in the user's language, so pages show it like every other date.
$locale = Zend_Registry::isRegistered('Zend_Locale') ? Zend_Registry::get('Zend_Locale') : null;
Zend_Registry::set('Zend_Locale', new Zend_Locale('de_DE'));
check($find(3)['reviewedAtText'] === '02.01.2026 08:30', 'A German check time is formatted wrongly: ' . json_encode($find(3)['reviewedAtText']));
Zend_Registry::set('Zend_Locale', new Zend_Locale('en_US'));
check(preg_match('/^Jan 2, 2026 8:30\s?AM$/uD', (string)$find(3)['reviewedAtText']) === 1, 'An English check time is formatted wrongly: ' . json_encode($find(3)['reviewedAtText']));
if($locale === null) Zend_Registry::getInstance()->offsetUnset('Zend_Locale'); else Zend_Registry::set('Zend_Locale', $locale);

// Only the attributes of the item of the tenant; removed rows are gone.
check(refused(fn() => $settings->review(2, 1, true), 'ITEMS_ATTRIBUTE_NOT_FOUND') && refused(fn() => $settings->review(1, 4, true), 'ITEMS_ATTRIBUTE_NOT_FOUND')
	&& refused(fn() => $settings->review(3, 30, true), 'ITEMS_ATTRIBUTE_NOT_FOUND') && $check(30)['reviewed'] === null && $check(4)['reviewed'] === null, 'A foreign or removed value was checked');

// A copy is a new value: never checked, of the same origin.
$settings->review(1, 2, true);
$copy = (new Items_Model_DbTable_Itematr())->copyPosition(2);
check($check($copy) === ['reviewed' => null, 'reviewedby' => null, 'reviewhash' => null, 'origin' => 'ai'] && $check(2)['reviewed'] !== null, 'A copy kept the check or lost its origin: ' . json_encode($check($copy)));
$adapter->update('itematr', ['deleted' => 1], ['id = ?' => $copy]);

// Imports never check; a value the import writes anew is of import origin, a value from AI keeps that origin; an
// unchanged value keeps its row and its check.
$model = new Items_Model_DbTable_Itematr();
$import = static function(string $csv, string $mode = 'add') use ($adapter, $model): array {
	$stream = fopen('php://temp', 'w+');
	fwrite($stream, $csv);
	rewind($stream);
	$validation = new Items_Service_ImportValidation();
	$rows = Items_Service_CsvImport::read($stream, ';', '"', ['sku', 'title'], $validation);
	fclose($stream);
	return Items_Service_CsvImport::transaction($adapter, 7, ['itematr', 'itematrset'], static fn(): array => $model->saveImport($model->prepareImport($rows, null, $validation, true, $mode), [], $mode));
};
$active = static fn(string $title): array => $adapter->fetchRow('SELECT id, value, origin, reviewed, reviewhash FROM itematr WHERE clientid = 7 AND parentid = 1 AND title = ? AND deleted = 0', [$title]);
$checked = $active('Kältemittel');
$same = $import("sku;title;value\nSKU-1;Kältemittel;R290\n");
check($same['unchanged'] === 1 && $active('Kältemittel') === $checked && $find(2)['reviewState'] === 'checked', 'An unchanged import touched a checked value');
$import("sku;title;value\nSKU-1;Kältemittel;R600a\nSKU-1;Gewicht;80\n");
$changed = $active('Kältemittel');
$new = $active('Gewicht');
check($changed['value'] === 'R600a' && $changed['origin'] === 'ai' && $changed['reviewed'] === null && $new['origin'] === 'import' && $new['reviewed'] === null, 'An import checked a value or changed an AI origin: ' . json_encode([$changed, $new]));
check($adapter->fetchOne('SELECT COUNT(*) FROM itematr WHERE clientid = 7 AND reviewed IS NOT NULL AND reviewedby IS NULL') === '0', 'A check without person was stored');

// Naming an approved data set of the item makes the value of dataset origin; the short line names the data set.
$adapter->insert('permission', ['userid' => 42, 'items' => json_encode(['item' => ['view', 'edit'], 'technicaldataset' => ['view']]), 'clientid' => 7]);
$adapter->delete('permission', ['userid = 42', "items NOT LIKE '%technicaldataset%'"]);
$adapter->insert('technicaldataset', ['id' => 50, 'clientid' => 7, 'dataset_key' => 'compressor-a', 'revision' => 1, 'dataset_type' => 'compressor', 'schema_version' => 1, 'source_json' => '{}',
	'payload_json' => json_encode(['record' => ['file_ref' => ['itemid' => 1]]]), 'payload_sha256' => str_repeat('a', 64), 'manufacturer_name' => 'Hersteller', 'manufacturer_revision' => 'R1', 'status' => 'approved',
	'created' => '2026-01-01 00:00:00', 'createdby' => 42]);
$sourced = $settings->setAttribute(1, 1, 'sourcedatasetid', '50');
check($sourced['sourceKind'] === 'dataset' && $sourced['sourceLabel'] === 'Hersteller R1' && $check(1)['origin'] === 'dataset' && $sourced['reviewState'] === 'unchecked', 'A data set source did not set the origin: ' . json_encode($sourced));
$settings->review(1, 1, true);
$settings->setAttribute(1, 1, 'sourcedatasetid', '');
check($find(1)['reviewState'] === 'changed' && $check(1)['origin'] === 'dataset', 'Removing the source kept the check or changed the origin');

// PIM-132: a person changing the value, display text or display unit in the position form makes the value a hand entry;
// its source stays as what it was derived from. A title change or an unchanged save keeps the origin, and the import
// path of the model alone sets none.
Zend_Layout::startMvc();
Zend_Controller_Front::getInstance()->setParam('noViewRenderer', true);
require_once $root . '/application/modules/items/controllers/PositionController.php';
$editor = new class(new Zend_Controller_Request_Http(), new Zend_Controller_Response_Http()) extends Items_PositionController {
	public function init() {}
	public function save(int $id, array $values): void
	{
		$params = ['parent' => 'item', 'type' => 'atr', 'id' => $id];
		$before = $this->getPositionSnapshot($params);
		$this->getPositionDb()->updatePosition($id, $values);
		$this->validatePositionChange($params, $before);
	}
};
$editor->getRequest()->setModuleName('items')->setParams(['parent' => 'item', 'type' => 'atr']);
$settings->setAttribute(1, 1, 'sourcedatasetid', '50');
$editor->save(1, ['title' => 'Kälteleistung brutto']);
$editor->save(1, ['value' => $row(1)['value'], 'description' => $row(1)['description'], 'uom' => $row(1)['uom']]);
check($check(1)['origin'] === 'dataset', 'A title change or an unchanged save made the value a hand entry');
(new Items_Model_DbTable_Itematr())->updatePosition(1, ['value' => '15']);
check($check(1)['origin'] === 'dataset', 'The model alone set an origin');
$editor->save(1, ['value' => '14']);
$derived = $find(1);
check($check(1)['origin'] === 'manual' && (int)$row(1)['sourcedatasetid'] === 50 && $derived['sourceKind'] === 'manual' && $derived['sourceLabel'] === 'ITEMS_ORIGIN_DERIVED' && $derived['reviewState'] === 'changed',
	'A hand change is no hand entry or lost its source: ' . json_encode([$check(1), $derived]));
foreach(['description' => '14 kW (Hand)', 'uom' => 'W'] as $field => $value) {
	$adapter->update('itematr', ['origin' => 'document'], 'id = 3');
	$editor->save(3, [$field => $value]);
	check($check(3)['origin'] === 'manual', "A change of $field is no hand entry");
}
$adapter->update('itematr', ['origin' => 'ai'], 'id = 3');
$editor->save(3, ['value' => $row(3)['value']]);
check($check(3)['origin'] === 'ai' && $find(3)['sourceLabel'] === '', 'An unchanged value became a hand entry');
$adapter->update('itematr', ['sourcedatasetid' => null, 'origin' => 'dataset'], 'id = 1');
$adapter->update('itematr', ['origin' => null], 'id = 3');

// A document source is only accepted through the documents of the item (tests/library/item-documents.php covers the
// allowed versions); without them nothing is written, and an invalid reference is refused before any lookup.
$before = $row(3);
foreach(['abc', '0', '5:0', '5:70000', '-1'] as $value) check(refused(fn() => $settings->setAttribute(1, 3, 'source', $value), 'ITEMS_ATTRIBUTE_INVALID_REFERENCE'), 'An invalid document reference was accepted: ' . $value);
check($row(3) === $before && $settings->setAttribute(1, 3, 'source', '')['sourceKind'] === null && $row(3) === $before, 'A refused or empty document reference wrote the value');

// PIM-132 L4: an incoming value contradicts a stored one only when it changes a checked value, or a value from a document
// or data set without coming from that very source; an equal value, a field it does not carry or a plain update does not.
$stored = ['attrkey' => 'heating_capacity', 'title' => 'Heizleistung', 'value' => '9.5', 'unitcode' => 'kW', 'conditionid' => 4, 'origin' => 'dataset', 'sourcedatasetid' => 51];
$checkedRow = ['origin' => 'manual', 'sourcedatasetid' => null, 'reviewed' => '2026-12-01 10:00:00'] + $stored;
$checkedRow['reviewhash'] = Items_Service_AttributeReview::hash($checkedRow);
check(Items_Service_AttributeReview::conflict($stored, ['value' => '9.5', 'unitcode' => 'kW']) === null && Items_Service_AttributeReview::conflict($stored, ['visibility' => 'internal']) === null, 'An unchanged value is a contradiction');
check(Items_Service_AttributeReview::conflict($stored, ['value' => '9.8']) === 'source' && Items_Service_AttributeReview::conflict($stored, ['value' => '9.8', 'origin' => 'dataset', 'sourcedatasetid' => '51']) === null, 'A data set value changed by another source, or by its own');
check(Items_Service_AttributeReview::conflict($stored, ['conditionid' => 5, 'origin' => 'dataset', 'sourcedatasetid' => 52]) === 'source', 'Another data set changed the operating point unnoticed');
check(Items_Service_AttributeReview::conflict($checkedRow, ['value' => '9.8', 'origin' => 'manual']) === 'checked' && Items_Service_AttributeReview::conflict($checkedRow, ['unitcode' => 'W']) === 'checked', 'A checked value changed without contradiction');
check(Items_Service_AttributeReview::conflict(['origin' => 'import'] + $stored, ['value' => '9.8']) === null && Items_Service_AttributeReview::conflict(['origin' => null] + $stored, ['value' => '']) === null, 'A plain update named a contradiction');
check(Items_Service_AttributeReview::conflict(['origin' => 'document', 'sourceclientid' => 7, 'sourceversionid' => 3, 'sourcepage' => 2] + $stored, ['value' => '9.8', 'origin' => 'document', 'sourceclientid' => 7, 'sourceversionid' => 3, 'sourcepage' => 4]) === 'source', 'Another page of a document is the same source');

echo "PASS attribute-review-db ({$checks} checks)\n";
