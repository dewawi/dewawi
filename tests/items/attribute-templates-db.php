<?php

// Run with: python3 tests/items/attribute-templates-db.py (isolated MariaDB only).
// Items_Service_AttributeTemplates and Items_Service_AttributeFacets (PD-02 P4): one template per technical product group
// of the tenant, lines that only pre-fill and list gaps, choices, and the filter and comparison settings for site pages.
if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if(!isset($argv[1]) || !str_starts_with($argv[1], '/tmp/dewawi-attribute-templates-db-')) {
	echo "SKIP: start the isolated database with python3 tests/items/attribute-templates-db.py\n";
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
$bootstrap->exec('CREATE DATABASE dewawi_attribute_templates_test');
$bootstrap = null;
$adapter = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '', 'dbname' => 'dewawi_attribute_templates_test', 'charset' => 'utf8mb4']);
$schema = file_get_contents($root . '/install/config/structure.sql');
foreach(['client', 'category', 'item', 'permission', 'itematr', 'itematrset', 'itematrcondition', 'itematrtemplate', 'itematrtemplateline', 'language', 'shop', 'itematrconditiontext', 'itematrtitletext'] as $table) {
	if(!preg_match('/CREATE TABLE (?:IF NOT EXISTS )?`' . $table . '` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)) throw new RuntimeException('Missing schema for ' . $table);
	$adapter->query($match[0]);
}
if(!preg_match('/ALTER TABLE `item` ADD CONSTRAINT `item_techgroup`.*?;/s', $schema, $match)) throw new RuntimeException('Missing item foreign key');
$adapter->query($match[0]);
Zend_Db_Table::setDefaultAdapter($adapter);
foreach([7, 8] as $client) $adapter->insert('client', ['id' => $client]);
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0, 'modules' => []]);
Zend_Registry::set('User', ['id' => 42, 'clientid' => 7]);
$category = static fn(int $id, int $client, string $type, string $title, int $deleted = 0) => $adapter->insert('category', ['id' => $id, 'parentid' => 0, 'shopid' => 0, 'title' => $title, 'type' => $type, 'clientid' => $client, 'deleted' => $deleted]);
$category(1, 7, 'technical', 'Kaltwassersätze');
$category(2, 7, 'technical', 'Wärmepumpen');
$category(3, 7, 'series', 'Baureihe X');
$category(4, 8, 'technical', 'Fremd');
$category(5, 7, 'technical', 'Entfernt', 1);
foreach([[1, 7, 1], [2, 7, 1], [3, 7, 2], [4, 7, 5], [5, 7, null], [6, 8, 4]] as [$id, $client, $group]) {
	$adapter->insert('item', ['id' => $id, 'sku' => 'SKU-' . $id, 'title' => 'Item ' . $id, 'catid' => 0, 'parentid' => 0, 'shopid' => 0, 'clientid' => $client, 'techgroupid' => $group]);
}
$templates = new Items_Service_AttributeTemplates();
$line = ['attrkey' => 'cooling_capacity', 'settitle' => 'Leistung', 'title' => 'Kälteleistung', 'datatype' => 'number', 'unitcode' => 'kW', 'filterable' => '1', 'comparable' => '1', 'conditionkind' => 'rating_point_air_water', 'ordering' => '1'];

// Reading needs the view permission, every change the edit permission.
check(refused(fn() => $templates->forGroup(1), 'MESSAGES_ACCESS_DENIED'), 'Template read without permission');
$adapter->insert('permission', ['userid' => 42, 'items' => json_encode(['item' => ['view']]), 'clientid' => 7]);
check($templates->forGroup(1)['template'] === null && $templates->forGroup(1)['lines'] === [], 'Empty group');
check(refused(fn() => $templates->saveLine(1, 0, $line), 'MESSAGES_ACCESS_DENIED'), 'Line saved with the view permission only');
$adapter->update('permission', ['items' => json_encode(['item' => ['view', 'edit']])], 'userid = 42');

// Only a technical group of the tenant that is not removed has a template.
foreach([3 => 'series', 4 => 'foreign', 5 => 'removed', 99 => 'unknown', 0 => 'no'] as $group => $why) {
	check(refused(fn() => $templates->forGroup($group), 'ITEMS_TEMPLATE_GROUP_NOT_FOUND') && refused(fn() => $templates->saveLine($group, 0, $line), 'ITEMS_TEMPLATE_GROUP_NOT_FOUND'), "Template of a $why group");
}
// The first line creates the template, named after the group; new values default to internal.
$cooling = $templates->saveLine(1, 0, $line);
check($cooling['attrkey'] === 'cooling_capacity' && $cooling['unitcode'] === 'kW' && $cooling['visibility'] === 'internal' && $cooling['filterable'] && $cooling['comparable'] && !$cooling['multivalue'], 'First line: ' . json_encode($cooling));
check($adapter->fetchRow('SELECT title, clientid, createdby FROM itematrtemplate WHERE categoryid = 1') === ['title' => 'Kaltwassersätze', 'clientid' => '7', 'createdby' => '42'], 'Template of the first line');
$mode = $templates->saveLine(1, 0, ['title' => 'Betriebsart', 'settitle' => 'Allgemein', 'datatype' => 'enum', 'allowed' => ['cooling' => 'Kühlen', 'heat-pump' => 'Wärmepumpe'], 'filterable' => '1', 'visibility' => 'public', 'ordering' => '2']);
check($mode['attrkey'] === 'betriebsart' && $mode['allowed'] === ['cooling' => 'Kühlen', 'heat-pump' => 'Wärmepumpe'] && $mode['visibility'] === 'public', 'Choice line: ' . json_encode($mode));
$templates->saveLine(1, 0, ['attrkey' => 'refrigerant', 'title' => 'Kältemittel', 'settitle' => 'Allgemein', 'datatype' => 'text', 'ordering' => '3']);
check(array_column($templates->forGroup(1)['lines'], 'attrkey') === ['cooling_capacity', 'betriebsart', 'refrigerant'], 'Lines in order');

// Faulty lines are refused, never stored.
foreach([
	[['datatype' => 'number', 'unitcode' => ''] + $line, 'ITEMS_ATTRIBUTE_INVALID_UNIT_MISSING'], [['unitcode' => 'PS'] + $line, 'ITEMS_ATTRIBUTE_INVALID_UNIT'], [['datatype' => 'text', 'unitcode' => 'kW'] + $line, 'ITEMS_ATTRIBUTE_INVALID_UNIT'],
	[['datatype' => 'formula'] + $line, 'ITEMS_ATTRIBUTE_INVALID_DATATYPE'], [['visibility' => 'everyone'] + $line, 'ITEMS_ATTRIBUTE_INVALID_VISIBILITY'], [['conditionkind' => 'magic'] + $line, 'ITEMS_CONDITION_INVALID_KIND'],
	[['attrkey' => 'Cooling'] + $line, 'ITEMS_ATTRIBUTE_INVALID_KEY'], [['title' => ''] + $line, 'ITEMS_TEMPLATE_TITLE_REQUIRED'], [['settitle' => ''] + $line, 'ITEMS_TEMPLATE_TITLE_REQUIRED'],
	[['attrkey' => 'colour', 'datatype' => 'text', 'unitcode' => '', 'conditionkind' => ''] + $line, 'ITEMS_TEMPLATE_TEXT_NOT_COMPARABLE'], [['filterable' => 'yes'] + $line, 'MESSAGES_INVALID_REQUEST'],
	[['attrkey' => 'mode2', 'datatype' => 'enum', 'unitcode' => '', 'allowed' => []] + $line, 'ITEMS_TEMPLATE_INVALID_CHOICES'], [['attrkey' => 'mode2', 'datatype' => 'enum', 'unitcode' => '', 'allowed' => ['Kühlen' => 'x']] + $line, 'ITEMS_TEMPLATE_INVALID_CHOICES'],
	[['attrkey' => 'mode2', 'datatype' => 'enum', 'unitcode' => '', 'allowed' => ['cooling' => "a\nb"]] + $line, 'ITEMS_TEMPLATE_INVALID_CHOICES'], [$line, 'ITEMS_TEMPLATE_LINE_DUPLICATE'],
] as $index => [$input, $reason]) check(refused(fn() => $templates->saveLine(1, 0, $input), $reason), "Faulty line $index accepted");
check((int)$adapter->fetchOne('SELECT COUNT(*) FROM itematrtemplateline') === 3, 'A refused line was stored');
// A key stays once set; the line changes in place.
check(refused(fn() => $templates->saveLine(1, $cooling['id'], ['attrkey' => 'heating_capacity'] + $line), 'ITEMS_ATTRIBUTE_KEY_FIXED'), 'Key of a line changed');
check($templates->saveLine(1, $cooling['id'], ['visibility' => 'public', 'comparable' => '0'] + $line)['visibility'] === 'public' && (int)$adapter->fetchOne('SELECT modifiedby FROM itematrtemplateline WHERE id = ?', [$cooling['id']]) === 42, 'Line not changed in place');
check(refused(fn() => $templates->saveLine(2, $cooling['id'], $line), 'ITEMS_TEMPLATE_LINE_NOT_FOUND'), 'A line changed through another group');
// Remove, then add again: the removed line comes back with the new settings, as its key stays unique.
check(refused(fn() => $templates->removeLine(2, $cooling['id']), 'ITEMS_TEMPLATE_LINE_NOT_FOUND'), 'A line removed through another group');
$templates->removeLine(1, $cooling['id']);
check(array_column($templates->forGroup(1)['lines'], 'attrkey') === ['betriebsart', 'refrigerant'] && (int)$adapter->fetchOne('SELECT deleted FROM itematrtemplateline WHERE id = ?', [$cooling['id']]) === 1, 'Removed line still listed or erased');
$again = $templates->saveLine(1, 0, ['comparable' => '1'] + $line);
check($again['id'] === $cooling['id'] && $again['comparable'] && $again['visibility'] === 'internal', 'A removed line not revived: ' . json_encode($again));

// The item: lines of its group with gaps and hints; a value is never written or changed.
$adapter->insert('itematrcondition', ['id' => 30, 'clientid' => 7, 'conditionkey' => 'a35w7', 'revision' => 1, 'kind' => 'rating_point_air_water', 'title' => 'A35/W7', 'parameters_json' => '{}', 'created' => '2026-12-26 10:00:00', 'createdby' => 42]);
$value = static fn(int $id, int $item, array $values) => $adapter->insert('itematr', $values + ['id' => $id, 'parentid' => $item, 'itemid' => $item, 'atrsetid' => 0, 'title' => 'x', 'ordering' => $id, 'clientid' => 7]);
$value(1, 1, ['attrkey' => 'cooling_capacity', 'datatype' => 'number', 'unitcode' => 'W', 'value' => '12400', 'conditionid' => 30, 'visibility' => 'public']);
$value(2, 2, ['attrkey' => 'cooling_capacity', 'datatype' => 'number', 'unitcode' => 'degC', 'value' => '12']);
$value(3, 2, ['attrkey' => 'cooling_capacity', 'instancekey' => '2', 'datatype' => null, 'value' => 'viel']);
$value(4, 1, ['attrkey' => 'betriebsart', 'datatype' => null, 'value' => 'cooling']);
$before = $adapter->fetchAll('SELECT * FROM itematr ORDER BY id');
$first = $templates->forItem(1);
check($first['group'] === ['id' => 1, 'title' => 'Kaltwassersätze'] && $first['gaps'] === 1 && array_column($first['lines'], 'missing', 'attrkey') === ['cooling_capacity' => false, 'betriebsart' => false, 'refrigerant' => true], 'Item 1 template: ' . json_encode($first));
$hints = array_column($first['lines'], 'hints', 'attrkey');
check($hints['cooling_capacity'] === [] && $hints['betriebsart'] === ['ITEMS_TEMPLATE_HINT_DATATYPE'], 'Item 1 hints: ' . json_encode($hints));
// The SQL form for item lists (PIM-132 K2) finds exactly the items forItem() shows with a gap, or with a counted value
// without the unit its line names; an item of another tenant never matches through this tenant's groups.
$sqlMatches = static function(string $when) use ($adapter, $templates): void {
	foreach([false, true] as $unit) {
		$found = array_map('intval', $adapter->fetchCol('SELECT i.id FROM item i WHERE i.clientid = 7 AND i.deleted = 0 AND ' . Items_Service_AttributeTemplates::missingCondition('i', $unit) . ' ORDER BY i.id'));
		$expected = [];
		foreach($adapter->fetchCol('SELECT id FROM item WHERE clientid = 7 AND deleted = 0 ORDER BY id') as $id) {
			$lines = $templates->forItem((int)$id)['lines'];
			$hit = $unit ? array_filter($lines, static fn(array $l): bool => $l['unitcode'] !== null && $l['present'] && (int)$adapter->fetchOne('SELECT COUNT(*) FROM itematr WHERE unitcode IS NULL AND ' . $adapter->quoteInto('id IN (?)', $l['present'])) > 0)
				: array_filter($lines, static fn(array $l): bool => $l['missing']);
			if($hit) $expected[] = (int)$id;
		}
		check($found === $expected, "SQL form $when " . ($unit ? 'unit' : 'missing') . ': ' . json_encode([$found, $expected]));
	}
	// A value of another tenant under the item's id fills no gap of this tenant (the schema keeps items on their own groups).
	$missing = static fn(): array => array_map('intval', $adapter->fetchCol('SELECT i.id FROM item i WHERE i.clientid = 7 AND ' . Items_Service_AttributeTemplates::missingCondition('i', false) . ' ORDER BY i.id'));
	$before = $missing();
	$adapter->insert('itematr', ['parentid' => 1, 'itemid' => 1, 'atrsetid' => 0, 'title' => 'Fremd', 'attrkey' => 'refrigerant', 'clientid' => 8]);
	$foreign = (int)$adapter->lastInsertId();
	check($missing() === $before, "SQL form $when counted a value of another tenant");
	$adapter->delete('itematr', ['id = ?' => $foreign]);
};
$sqlMatches('at first');
$second = array_column($templates->forItem(2)['lines'], 'hints', 'attrkey')['cooling_capacity'];
check($second === ['ITEMS_TEMPLATE_HINT_UNIT', 'ITEMS_TEMPLATE_HINT_CONDITION', 'ITEMS_TEMPLATE_HINT_DATATYPE', 'ITEMS_TEMPLATE_HINT_UNIT_MISSING', 'ITEMS_TEMPLATE_HINT_MULTIVALUE'], 'Item 2 hints: ' . json_encode($second));
check($templates->forItem(3)['lines'] === [] && $templates->forItem(3)['group']['id'] === 2, 'Group without template');
check($templates->forItem(4) === ['group' => null, 'removedGroup' => true, 'lines' => [], 'gaps' => 0], 'A removed group is not no group with hint');
check($templates->forItem(5)['group'] === null && !$templates->forItem(5)['removedGroup'], 'An item without group');
check($templates->forItem(6) === ['group' => null, 'removedGroup' => false, 'lines' => [], 'gaps' => 0], 'A foreign item\'s group read');
check($adapter->fetchAll('SELECT * FROM itematr ORDER BY id') === $before, 'Reading the template changed values');
// A retyped group counts as none, too.
$adapter->update('category', ['type' => 'series'], 'id = 2');
check($templates->forItem(3)['removedGroup'] === true, 'A retyped group still used');
$adapter->update('category', ['type' => 'technical'], 'id = 2');

// The database keeps groups and templates within the tenant of the category.
foreach([['item', ['techgroupid' => 4], 'id = 1'], ['itematrtemplate', ['categoryid' => 4], 'categoryid = 1']] as [$table, $values, $where]) {
	try { $adapter->update($table, $values, $where); $foreign = true; } catch(Zend_Db_Exception $error) { $foreign = false; }
	check(!$foreign, "The database accepted a foreign group in $table");
}
try { $adapter->delete('category', 'id = 1'); $erased = true; } catch(Zend_Db_Exception $error) { $erased = false; }
check(!$erased, 'A used group was erased');

// A choice exists at the item only where the template defines it, with its codes only.
$settings = new Items_Service_AttributeSettings();
check($settings->setAttribute(1, 4, 'datatype', 'enum')['datatype'] === 'enum' && $adapter->fetchOne('SELECT datatype FROM itematr WHERE id = 4') === 'enum', 'An allowed code not stored as choice');
$value(5, 1, ['attrkey' => 'refrigerant', 'value' => 'R290']);
check(refused(fn() => $settings->setAttribute(1, 5, 'datatype', 'enum'), 'ITEMS_ATTRIBUTE_CHOICE_WITHOUT_TEMPLATE'), 'A choice without template line');
$value(6, 2, ['attrkey' => 'betriebsart', 'value' => 'defrost']);
check(refused(fn() => $settings->setAttribute(2, 6, 'datatype', 'enum'), 'ITEMS_ATTRIBUTE_INVALID_CHOICE') && $adapter->fetchOne('SELECT datatype FROM itematr WHERE id = 6') === null, 'A code outside the choices accepted');
// The position form keeps a choice to the template's codes.
$attributesDb = new Items_Model_DbTable_Itematr();
$attributesDb->updatePosition(4, ['value' => ' heat-pump ']);
check($adapter->fetchOne('SELECT value FROM itematr WHERE id = 4') === 'heat-pump', 'An allowed code from the position form not stored');
foreach(['defrost', 'Kühlen', ''] as $index => $code) {
	if($code === '') { $attributesDb->updatePosition(4, ['value' => '']); check($adapter->fetchOne('SELECT value FROM itematr WHERE id = 4') === '', 'An empty choice not stored'); continue; }
	try { $attributesDb->updatePosition(4, ['value' => $code]); $stored = true; } catch(DEEC_Position_ConflictException $error) { $stored = false; }
	check(!$stored && $adapter->fetchOne('SELECT value FROM itematr WHERE id = 4') === 'heat-pump', "A code outside the choices from the position form stored: $code");
}
// The item import never takes the technical group: no ids in files, no unchecked group (until a checked assignment exists).
check(in_array('techgroupid', Items_Model_DbTable_Item::IMPORT_EXCLUDED, true) && !array_key_exists('techgroupid', Items_Model_DbTable_Item::IMPORT_REFERENCES), 'The item import takes the technical group');
// The attribute import keeps a choice to the template's codes as well; a choice without template line is refused.
$import = static function(array $row) use ($attributesDb): Items_Service_ImportValidation {
	$validation = new Items_Service_ImportValidation();
	try { $attributesDb->prepareImport([$row + ['_line' => 2, 'sku' => 'SKU-1', 'set' => 'Allgemein']], null, $validation); } catch(Items_Service_ImportValidation $refused) { return $refused; }
	return $validation;
};
check(!$import(['title' => 'Betriebsart', 'attrkey' => 'betriebsart', 'datatype' => 'enum', 'value' => 'cooling'])->hasErrors(), 'An allowed choice refused by the import');
foreach([[['title' => 'Betriebsart', 'attrkey' => 'betriebsart', 'datatype' => 'enum', 'value' => 'defrost'], 'value'], [['title' => 'Betriebsart', 'attrkey' => 'betriebsart', 'datatype' => 'enum', 'value' => 'Kühlen'], 'value'],
	[['title' => 'Kältemittel', 'attrkey' => 'refrigerant', 'datatype' => 'enum', 'value' => 'r290'], 'datatype'], [['title' => 'Kältemittel', 'attrkey' => 'refrigerant', 'datatype' => 'enum', 'value' => ''], 'datatype']] as [$row, $field]) {
	check($import($row)->failed($row + ['_line' => 2], $field), 'The import accepted ' . json_encode($row, JSON_UNESCAPED_UNICODE));
}
$view = $settings->forItem(1);
check($view['template']['gaps'] === 0 && $view['template']['group']['id'] === 1, 'Item page without template part');

// Site pages: filter and comparison settings of the items' groups, by key; text lines and other owners never.
try { Items_Service_AttributeFacets::definitions([1]); $outside = true; } catch(RuntimeException $error) { $outside = false; }
check(!$outside, 'Facets read without site context');
Zend_Registry::set('SiteContext', new class { public function getClientId(): int { return 7; } });
$facets = Items_Service_AttributeFacets::definitions([1, 2, 6, 99]);
check(array_keys($facets) === ['cooling_capacity', 'betriebsart'] && $facets['cooling_capacity'] === ['label' => 'Kälteleistung', 'datatype' => 'number', 'unitcode' => 'kW', 'filterable' => true, 'comparable' => true, 'conditionkind' => 'rating_point_air_water', 'allowed' => null]
	&& $facets['betriebsart']['allowed'] === ['cooling' => 'Kühlen', 'heat-pump' => 'Wärmepumpe'] && $facets['betriebsart']['comparable'] === false, 'Facets: ' . json_encode($facets));
// A key defined differently by two groups is left out; one defined alike in both filters only where both allow it.
$templates->saveLine(2, 0, ['unitcode' => 'W', 'filterable' => '0'] + $line);
$templates->saveLine(2, 0, ['title' => 'Betriebsart', 'settitle' => 'Allgemein', 'datatype' => 'enum', 'allowed' => ['cooling' => 'Kühlen'], 'filterable' => '1']);
$facets = Items_Service_AttributeFacets::definitions([1, 3]);
check(array_keys($facets) === ['cooling_capacity'] && $facets['cooling_capacity']['filterable'] === false && $facets['cooling_capacity']['comparable'] === true, 'Facets over two groups: ' . json_encode($facets));
// A value from a template line on the item page: only with a value, defaults from the line, the group by its title.
$templates->saveLine(2, 0, ['attrkey' => 'defrost', 'title' => 'Abtauung', 'settitle' => 'Allgemein', 'datatype' => 'boolean']);
$translate = new DEEC_Translate('de_DE');
$translate->loadModule('items');
Zend_Registry::set('DEEC_Translate', $translate);
$settings = new Items_Service_AttributeSettings();
$lines = array_column($templates->forItem(3)['lines'], null, 'attrkey');
Zend_Registry::set('SiteContext', null);
$registry = Zend_Registry::getInstance();
$registry->offsetUnset('SiteContext');
check(refused(fn() => $settings->addFromTemplate(3, $lines['cooling_capacity']['id'], ' '), 'ITEMS_TEMPLATE_VALUE_REQUIRED'), 'A template line saved without value');
check(refused(fn() => $settings->addFromTemplate(3, $lines['cooling_capacity']['id'], '12,4 kW'), 'ITEMS_ATTRIBUTE_INVALID_NUMBER'), 'A malformed number saved from a template line');
check(refused(fn() => $settings->addFromTemplate(3, $cooling['id'], '12'), 'ITEMS_TEMPLATE_LINE_NOT_FOUND'), 'A line of another group saved');
check(refused(fn() => $settings->addFromTemplate(3, $lines['betriebsart']['id'], 'heat-pump'), 'ITEMS_ATTRIBUTE_INVALID_CHOICE'), 'A code outside the choices saved from a template line');
check((int)$adapter->fetchOne('SELECT COUNT(*) FROM itematr WHERE parentid = 3') === 0 && (int)$adapter->fetchOne('SELECT COUNT(*) FROM itematrset WHERE parentid = 3') === 0, 'A refused template value left rows');
$added = $settings->addFromTemplate(3, $lines['cooling_capacity']['id'], '12,4');
check($added['attrkey'] === 'cooling_capacity' && $added['value'] === '12.4' && $added['unitcode'] === 'W' && $added['uom'] === 'W' && $added['visibility'] === 'internal' && $added['datatype'] === 'number' && $added['description'] === '12,4 W'
	&& $adapter->fetchOne('SELECT origin FROM itematr WHERE id = ?', [$added['id']]) === 'manual', 'Value from a template line (a hand entry, VM-169): ' . json_encode($added));
$choice = $settings->addFromTemplate(3, $lines['betriebsart']['id'], 'cooling');
$flag = $settings->addFromTemplate(3, $lines['defrost']['id'], '0');
check($flag['value'] === '0' && $flag['description'] === 'Nein' && $flag['uom'] === '', 'Boolean from a template line: ' . json_encode($flag));
check($choice['value'] === 'cooling' && $choice['description'] === 'Kühlen' && $choice['datatype'] === 'enum', 'Choice from a template line: ' . json_encode($choice));
check($adapter->fetchCol('SELECT title FROM itematrset WHERE parentid = 3 ORDER BY id') === ['Leistung', 'Allgemein'], 'Groups of template values');
check(refused(fn() => $settings->addFromTemplate(3, $lines['cooling_capacity']['id'], '13'), 'ITEMS_ATTRIBUTE_KEY_TAKEN'), 'A second value of a single-value line');
check($templates->forItem(3)['gaps'] === 0, 'Gaps after the template values');
Zend_Registry::set('SiteContext', new class { public function getClientId(): int { return 7; } });
$adapter->update('category', ['deleted' => 1], 'id = 2');
check(array_keys(Items_Service_AttributeFacets::definitions([1, 3])) === ['cooling_capacity', 'betriebsart'], 'A removed group still defines facets');
Zend_Registry::set('SiteContext', new class { public function getClientId(): int { return 8; } });
check(Items_Service_AttributeFacets::definitions([1, 6]) === [], 'A site read another owner\'s templates');

// One key with a line per operating point (PIM-132 E-6): a line names a condition by its key, with the newest revision.
$registry->offsetUnset('SiteContext');
$point = static fn(int $id, string $key, int $revision, string $kind, array $parameters, int $deleted = 0, int $client = 7) => $adapter->insert('itematrcondition', ['id' => $id, 'clientid' => $client, 'conditionkey' => $key, 'revision' => $revision,
	'kind' => $kind, 'title' => strtoupper($key), 'parameters_json' => json_encode($parameters), 'deleted' => $deleted, 'created' => '2026-12-27 10:00:00', 'createdby' => 42]);
$adapter->update('itematrcondition', ['parameters_json' => json_encode(['mode' => 'cooling', 'air_in' => '35', 'water_out' => '7'])], 'id = 30');
$point(31, 'a35w18', 1, 'rating_point_air_water', ['mode' => 'cooling', 'air_in' => '35', 'water_out' => '18']);
$point(32, 'sound', 1, 'sound_power', ['standard' => 'EN 12102']);
$point(33, 'gone', 1, 'rating_point_air_water', ['mode' => 'cooling', 'air_in' => '30', 'water_out' => '7'], 1);
$point(34, 'a7w35', 1, 'rating_point_air_water', ['mode' => 'heating', 'air_in' => '7', 'water_out' => '35'], 0, 8);
$conditions = array_column($templates->forGroup(1)['conditions'], null, 'key');
check(array_keys($conditions) === ['a35w18', 'a35w7', 'sound'] && $conditions['a35w7']['label'] !== '' && !isset($conditions['a35w7']['id']), 'Conditions of the form: ' . json_encode($conditions));
$atPoint = $templates->saveLine(1, 0, ['conditionkey' => 'a35w7'] + $line);
check($atPoint['id'] !== $cooling['id'] && $atPoint['conditionId'] === 30 && $atPoint['conditionTitle'] === 'A35/W7' && $atPoint['conditionLabel'] === $conditions['a35w7']['label'] && $atPoint['conditionActive'] === true, 'Line at a point: ' . json_encode($atPoint));
check($cooling['conditionkey'] === '' && $templates->forGroup(1)['lines'][0]['conditionActive'] === null, 'A line without condition names one');
foreach([
	[['conditionkey' => 'a35w7'] + $line, 'ITEMS_TEMPLATE_LINE_DUPLICATE'], [['conditionkey' => 'gone'] + $line, 'ITEMS_TEMPLATE_CONDITION_MISSING'], [['conditionkey' => 'a7w35'] + $line, 'ITEMS_TEMPLATE_CONDITION_MISSING'],
	[['conditionkey' => 'nowhere'] + $line, 'ITEMS_TEMPLATE_CONDITION_MISSING'], [['conditionkey' => 'sound'] + $line, 'ITEMS_TEMPLATE_CONDITION_KIND'], [['conditionkey' => 'a35w18', 'conditionkind' => ''] + $line, 'ITEMS_TEMPLATE_CONDITION_KIND'],
	[['conditionkey' => 'A35'] + $line, 'ITEMS_CONDITION_INVALID_KEY'], [['conditionkey' => 'a35w18', 'unitcode' => 'degC'] + $line, 'ITEMS_TEMPLATE_LINE_MISMATCH'], [['conditionkey' => 'a35w18', 'datatype' => 'text', 'unitcode' => '', 'filterable' => '0', 'comparable' => '0'] + $line, 'ITEMS_TEMPLATE_LINE_MISMATCH'],
	[['conditionkey' => 'a35w18', 'conditionkind' => 'sound_power'] + $line, 'ITEMS_TEMPLATE_CONDITION_KIND'],
] as $index => [$input, $reason]) check(refused(fn() => $templates->saveLine(1, 0, $input), $reason), "Faulty line at a point $index accepted");
check(refused(fn() => $templates->saveLine(1, $cooling['id'], ['unitcode' => 'degC'] + $line), 'ITEMS_TEMPLATE_LINE_MISMATCH'), 'The line without condition changed apart from its point line');
// Units of one quantity may differ; the line moves to another point only where that one is free.
$atOther = $templates->saveLine(1, 0, ['conditionkey' => 'a35w18', 'unitcode' => 'W'] + $line);
check($atOther['unitcode'] === 'W' && $atOther['conditionId'] === 31, 'A second point with a unit of the same quantity');
check(refused(fn() => $templates->saveLine(1, $atOther['id'], ['conditionkey' => 'a35w7'] + $line), 'ITEMS_TEMPLATE_LINE_DUPLICATE'), 'A line moved onto a taken point');
// The item: a value counts for the line of its condition key, at any revision; a line without condition takes every value.
$byPoint = static fn(int $item): array => array_column(array_map(static fn(array $l): array => ['k' => $l['conditionkey'] ?: '-', 'missing' => $l['missing']], array_filter($templates->forItem($item)['lines'], static fn(array $l): bool => $l['attrkey'] === 'cooling_capacity')), 'missing', 'k');
check($byPoint(1) === ['-' => false, 'a35w7' => false, 'a35w18' => true] && $byPoint(2) === ['-' => false, 'a35w7' => true, 'a35w18' => true], 'Values per point: ' . json_encode([$byPoint(1), $byPoint(2)]));
$sqlMatches('with point lines');
$point(35, 'a35w7', 2, 'rating_point_air_water', ['mode' => 'cooling', 'air_in' => '35', 'water_out' => '7', 'water_in' => '12']);
$adapter->update('itematrcondition', ['supersedesid' => 30], 'id = 35');
$revised = array_column($templates->forItem(1)['lines'], null, 'id')[$atPoint['id']];
check($revised['conditionId'] === 35 && !$revised['missing'] && $revised['conditionLabel'] !== $atPoint['conditionLabel'], 'A value at an older revision no longer counts: ' . json_encode($revised));
$lines = [['id' => $cooling['id'], 'attrkey' => 'cooling_capacity', 'conditionkey' => ''], ['id' => $atPoint['id'], 'attrkey' => 'cooling_capacity', 'conditionkey' => 'a35w7'], ['id' => $atOther['id'], 'attrkey' => 'cooling_capacity', 'conditionkey' => 'a35w18']];
check(Items_Service_AttributeTemplates::present($adapter, 7, [1, 2, 6], $lines) === [1 => [$cooling['id'] => true, $atPoint['id'] => true], 2 => [$cooling['id'] => true]]
	&& Items_Service_AttributeTemplates::present($adapter, 8, [1, 2], $lines) === [] && Items_Service_AttributeTemplates::present($adapter, 7, [], $lines) === [], 'Present values of many items');
// A value from a point line takes the newest revision and no instance where the point is free.
$fromPoint = $settings->addFromTemplate(2, $atPoint['id'], '9,5');
$stored = $adapter->fetchRow('SELECT conditionid, instancekey, unitcode FROM itematr WHERE id = ?', [$fromPoint['id']]);
check($stored === ['conditionid' => '35', 'instancekey' => null, 'unitcode' => 'kW'], 'Value from a point line: ' . json_encode($stored));
check(refused(fn() => $settings->addFromTemplate(2, $atPoint['id'], '9'), 'ITEMS_ATTRIBUTE_KEY_TAKEN'), 'A second value at the same point');
// The same key, instance and point twice: the point is taken.
$other = $settings->addFromTemplate(2, $atOther['id'], '7000');
check(refused(fn() => $settings->setAttribute(2, $other['id'], 'conditionid', '35'), 'ITEMS_ATTRIBUTE_POINT_TAKEN') && $adapter->fetchOne('SELECT conditionid FROM itematr WHERE id = ?', [$other['id']]) === '31', 'A taken point accepted');
// A removed condition: the line keeps its label and shows it, takes no new value, and can still be changed.
$adapter->update('itematrcondition', ['deleted' => 1], "conditionkey = 'a35w18'");
$removed = array_column($templates->forGroup(1)['lines'], null, 'id')[$atOther['id']];
check($removed['conditionActive'] === false && $removed['conditionId'] === null && $removed['conditionLabel'] !== '' && !array_key_exists('a35w18', array_column($templates->forGroup(1)['conditions'], null, 'key')), 'Line of a removed condition: ' . json_encode($removed));
check($templates->saveLine(1, $atOther['id'], ['conditionkey' => 'a35w18', 'unitcode' => 'W', 'ordering' => '5'] + $line)['ordering'] === 5, 'The line of a removed condition no longer changes');
check(refused(fn() => $settings->addFromTemplate(1, $atOther['id'], '7000'), 'ITEMS_TEMPLATE_CONDITION_MISSING'), 'A value at a removed condition');
// Removing and adding again revives the line of that key and point, not another one.
$templates->removeLine(1, $atPoint['id']);
check($templates->saveLine(1, 0, ['conditionkey' => 'a35w7'] + $line)['id'] === $atPoint['id'], 'The removed point line not revived');
$sqlMatches('after removed conditions and lines');

// Site pages: one definition per key over its point lines, labelled by the line without condition; filter or compare
// only where every line allows it, and a key whose lines differ is left out.
Zend_Registry::set('SiteContext', new class { public function getClientId(): int { return 7; } });
$templates->saveLine(1, $atPoint['id'], ['conditionkey' => 'a35w7', 'title' => 'Kälteleistung A35/W7', 'ordering' => '0'] + $line);
$facet = Items_Service_AttributeFacets::definitions([1])['cooling_capacity'] ?? null;
check($facet !== null && $facet['label'] === 'Kälteleistung' && $facet['unitcode'] === 'kW' && $facet['filterable'] && $facet['comparable'], 'Facet over point lines: ' . json_encode($facet));
$templates->saveLine(1, $atOther['id'], ['conditionkey' => 'a35w18', 'unitcode' => 'W', 'filterable' => '0'] + $line);
check(Items_Service_AttributeFacets::definitions([1])['cooling_capacity']['filterable'] === false, 'A point line that does not filter still filters');
$adapter->update('itematrtemplateline', ['conditionkind' => 'rating_point_water_water'], ['id = ?' => $atOther['id']]);
check(!array_key_exists('cooling_capacity', Items_Service_AttributeFacets::definitions([1])), 'Point lines of different kinds still compared');
$registry->offsetUnset('SiteContext');
echo "PASS attribute-templates-db ($checks checks)\n";
