<?php

// Run with: python3 tests/items/source-attributes-db.py (isolated MariaDB only).
// Items_Service_SourceAttributes (PIM-132 Q3): attribute, unit and operating point of the columns of a manufacturer table
// from exact template titles, catalog units and condition titles or from a format rule, models as columns, the values of
// clear cells with their source, and everything that stays unclear instead of being guessed; tenants apart. Synthetic
// tables, and one generated PDF read by DEEC_Pdf_Tables.
if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if(!isset($argv[1]) || !str_starts_with($argv[1], '/tmp/dewawi-source-attributes-db-')) {
	echo "SKIP: start the isolated database with python3 tests/items/source-attributes-db.py\n";
	exit;
}

error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
define('BASE_PATH', dirname($argv[1]));
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
require $root . '/vendor/autoload.php';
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
require __DIR__ . '/pdf-table-fixtures.php';
$checks = 0;
function check(bool $condition, string $message): void
{
	global $checks;
	if(!$condition) throw new RuntimeException($message);
	$checks++;
}

$socket = $argv[1];
$bootstrap = new PDO('mysql:unix_socket=' . $socket, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$bootstrap->exec('CREATE DATABASE dewawi_source_attributes_test');
$bootstrap = null;
$adapter = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '', 'dbname' => 'dewawi_source_attributes_test', 'charset' => 'utf8mb4']);
$schema = file_get_contents($root . '/install/config/structure.sql');
foreach(['client', 'category', 'item', 'permission', 'itematrcondition', 'itematrtemplate', 'itematrtemplateline'] as $table) {
	if(!preg_match('/CREATE TABLE (?:IF NOT EXISTS )?`' . $table . '` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)) throw new RuntimeException('Missing schema for ' . $table);
	$adapter->query($match[0]);
}
Zend_Db_Table::setDefaultAdapter($adapter);
foreach([7, 8] as $client) $adapter->insert('client', ['id' => $client]);
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0, 'modules' => []]);
Zend_Registry::set('User', ['id' => 42, 'clientid' => 7]);
foreach([[2, 7, 'Wärmepumpen'], [3, 8, 'Fremd']] as [$id, $client, $title]) $adapter->insert('category', ['id' => $id, 'parentid' => 0, 'shopid' => 0, 'title' => $title, 'type' => 'technical', 'clientid' => $client]);
// Items 1–3 in the group, 4 without group, 5 of the other tenant.
foreach([[1, 7, 2], [2, 7, 2], [3, 7, 2], [4, 7, null], [5, 8, 3]] as [$id, $client, $group]) $adapter->insert('item', ['id' => $id, 'sku' => 'SKU-' . $id, 'title' => 'Item ' . $id, 'catid' => 0, 'parentid' => 0, 'shopid' => 0, 'clientid' => $client, 'techgroupid' => $group]);
foreach([[71, 7, 2], [72, 8, 3]] as [$id, $client, $group]) $adapter->insert('itematrtemplate', ['id' => $id, 'clientid' => $client, 'categoryid' => $group, 'title' => 'Vorlage', 'created' => '2026-12-28 10:00:00', 'createdby' => 1]);
$line = static fn(int $template, int $client, string $key, string $set, string $title, string $type, ?string $unit, ?string $kind = null, string $condition = '', ?array $allowed = null, int $deleted = 0) => $adapter->insert('itematrtemplateline', [
	'clientid' => $client, 'templateid' => $template, 'attrkey' => $key, 'settitle' => $set, 'title' => $title, 'datatype' => $type, 'unitcode' => $unit, 'conditionkind' => $kind, 'conditionkey' => $condition,
	'allowed_json' => $allowed === null ? null : json_encode($allowed), 'created' => '2026-12-28 10:00:00', 'createdby' => 1, 'deleted' => $deleted]);
$air = 'rating_point_air_water';
$line(71, 7, 'heating_capacity', 'Leistung', 'Heizleistung', 'number', 'kW', $air);
$line(71, 7, 'cop', 'Leistung', 'COP', 'number', 'ratio', $air);
$line(71, 7, 'cooling_capacity', 'Leistung', 'Kälteleistung', 'number', 'kW', $air, 'a35_w7');
$line(71, 7, 'weight', 'Abmessungen', 'Gewicht', 'number', 'kg');
$line(71, 7, 'sound_power', 'Schall', 'Schallleistung', 'number', 'dBA');
$line(71, 7, 'refrigerant', 'Allgemein', 'Kältemittel', 'enum', null, null, '', ['R290' => 'R290', 'R32' => 'R32']);
$line(71, 7, 'note', 'Allgemein', 'Hinweis', 'text', null);
$line(71, 7, 'frost', 'Allgemein', 'Frostschutz', 'boolean', null);
$line(71, 7, 'old', 'Allgemein', 'Altwert', 'number', 'kg', null, '', null, 1);
$line(72, 8, 'heating_capacity', 'Leistung', 'Heizleistung', 'number', 'kW', $air);
// Overlapping names of the tenant (SEC-Q3a-1): one word and the same word twice are two template titles.
$line(71, 7, 'zz_one', 'Allgemein', 'Zz', 'text', null);
$line(71, 7, 'zz_two', 'Allgemein', 'Zz Zz', 'text', null);
$condition = static function(int $client, string $key, int $revision, string $title, string $kind = 'rating_point_air_water', ?string $basis = null, int $deleted = 0) use ($adapter): int {
	$adapter->insert('itematrcondition', ['clientid' => $client, 'conditionkey' => $key, 'revision' => $revision, 'kind' => $kind, 'title' => $title, 'basis' => $basis, 'parameters_json' => '{}', 'deleted' => $deleted, 'created' => '2026-12-28 10:00:00', 'createdby' => 1]);
	return (int)$adapter->lastInsertId();
};
$a7 = $condition(7, 'a7_w35', 1, 'A7/W35');
$a2 = $condition(7, 'a2_w35', 1, 'A2/W35');
$am7 = $condition(7, 'a_7_w35', 1, 'A-7/W35');
$a35 = $condition(7, 'a35_w7', 1, 'A35/W7');
$condition(7, 'twin_a', 1, 'A10/W45', $air, 'EN 14511');
$condition(7, 'twin_b', 1, 'A10/W45', $air, 'EN 14825');
$condition(7, 'gone', 1, 'A12/W30', $air, null, 1);
$part = $condition(7, 'pl_a', 1, 'Teillast A', 'part_load_point');
$foreign = $condition(8, 'f20', 1, 'A20/W20');

// A table in the shape of DEEC_Pdf_Tables: header levels by column, rows of cells with page, box, id and state.
$table = static function(array $headers, array $rows): array {
	$columns = [];
	foreach($headers as $index => $levels) $columns[] = ['column' => $index, 'x0' => $index * 50.0, 'x1' => $index * 50.0 + 40, 'header' => $levels, 'title' => implode(' ', $levels)];
	$out = [];
	foreach($rows as $number => $cells) {
		$list = [];
		foreach($cells as $column => $text) {
			if($text === null) continue;
			[$text, $state] = is_array($text) ? $text : [$text, 'ok'];
			$list[] = ['id' => 't1.r' . ($number + 1) . '.c' . $column, 'column' => $column, 'text' => $text, 'page' => 2, 'box' => [$column * 50.0, 100.0 + 10 * $number, $column * 50.0 + 30, 105.0 + 10 * $number], 'state' => $state];
		}
		$out[] = ['row' => $number + 1, 'page' => 2, 'cells' => $list];
	}
	return ['table' => 1, 'pages' => [2], 'columns' => $columns, 'rows' => $out];
};
$service = new Items_Service_SourceAttributes();
$short = static fn(array $result): array => array_map(static fn(array $v): array => [$v['item'], $v['attrkey'], $v['condition'], $v['value'], $v['unitcode']], $result['values']);
$reasons = static fn(array $result): array => array_map(static fn(array $u): array => [$u['item'], $u['id'], $u['reason']], $result['unclear']);

// Reading needs the view permission.
try { $service->values($table([['Modell']], []), null, []); check(false, 'Read without permission'); } catch(DomainException $error) { check($error->getMessage() === 'MESSAGES_ACCESS_DENIED', 'Permission: ' . $error->getMessage()); }
$adapter->insert('permission', ['userid' => 42, 'items' => json_encode(['item' => ['view']]), 'clientid' => 7]);

// Without rule: title, unit and point from the header levels, in one level, in brackets or one level each; values of
// clear cells with decimal comma, the unit in the cell only if it is the column's, nothing for empty and '-'.
$sheet = $table([['Modell'], ['Heizleistung kW', 'A7/W35'], ['Heizleistung [kW]', 'A2/W35'], ['Heizleistung', 'kW', 'A-7/W35'], ['COP [W/W] (A7/W35)'], ['Gewicht (kg)'], ['Schallleistung dB(A)'], ['Kältemittel'], ['Hinweis'], ['Kälteleistung kW', 'A35/W7']], [
	['HP-1', '9,1', '7,4', '5,8', '4,6', '120', '61', 'r290', 'Außengerät', '12'],
	['HP-2', '10,2 kW', '-', '', '4.8', '1.500', '62 kW', 'R600', 'x', '13,5'],
	['HP-3', ['9,9', 'unclear'], '8.25 W', '6', '4,7 / 4,5', '0,500', '+63', 'R32', '', '−1'],
]);
$result = $service->values($sheet, null, [1 => 1, 2 => 2, 3 => 3]);
check($short($result) === [
	[1, 'heating_capacity', 'a7_w35@1', '9.1', 'kW'], [1, 'heating_capacity', 'a2_w35@1', '7.4', 'kW'], [1, 'heating_capacity', 'a_7_w35@1', '5.8', 'kW'], [1, 'cop', 'a7_w35@1', '4.6', 'ratio'], [1, 'weight', null, '120', 'kg'],
	[1, 'sound_power', null, '61', 'dBA'], [1, 'refrigerant', null, 'R290', null], [1, 'note', null, 'Außengerät', null], [1, 'cooling_capacity', 'a35_w7@1', '12', 'kW'],
	[2, 'heating_capacity', 'a7_w35@1', '10.2', 'kW'], [2, 'cop', 'a7_w35@1', '4.8', 'ratio'], [2, 'note', null, 'x', null], [2, 'cooling_capacity', 'a35_w7@1', '13.5', 'kW'],
	[3, 'heating_capacity', 'a_7_w35@1', '6', 'kW'], [3, 'weight', null, '0.500', 'kg'], [3, 'sound_power', null, '63', 'dBA'], [3, 'refrigerant', null, 'R32', null], [3, 'cooling_capacity', 'a35_w7@1', '-1', 'kW'],
], 'Values without rule: ' . json_encode($short($result)));
check($reasons($result) === [
	[2, 't1.r2.c5', 'number_thousands'], [2, 't1.r2.c6', 'unit_cell'], [2, 't1.r2.c7', 'choice'],
	[3, 't1.r3.c1', 'cell_unclear'], [3, 't1.r3.c2', 'unit_cell'], [3, 't1.r3.c4', 'number'],
], 'Unclear cells without rule: ' . json_encode($reasons($result)));
$first = $result['values'][0];
check($first['set'] === 'Leistung' && $first['title'] === 'Heizleistung' && $first['datatype'] === 'number' && $first['conditionid'] === $a7 && $first['source'] === ['page' => 2, 'box' => [50.0, 100.0, 80.0, 105.0], 'id' => 't1.r1.c1'], 'Meaning and source: ' . json_encode($first));
check(!array_key_exists('allowed', $first), 'Choices leak into a value');
// The model column and any column whose header names no template line are no attribute columns.
check(!array_filter($result['values'], static fn(array $v): bool => str_starts_with($v['source']['id'], 't1.r1.c0')), 'The model column gave a value');

// Headers that name something besides a title, two units, two titles, a shared or removed condition title, a kind the
// line does not take, a point without line, a value without point where the line needs one, a unit missing or of
// another quantity, a boolean, and a unit beside a text: the column is unclear, never guessed.
$bad = $table([['Leistungsdaten', 'Heizleistung kW', 'A7/W35'], ['Heizleistung kW W'], ['Heizleistung Gewicht kg'], ['Heizleistung kW', 'A10/W45'], ['Heizleistung kW', 'A12/W30'], ['Heizleistung kW', 'Teillast A'],
	['Gewicht kg', 'A7/W35'], ['Heizleistung kW'], ['Heizleistung', 'A7/W35'], ['Gewicht kW'], ['Frostschutz'], ['Hinweis', 'kg'], ['Heizleistung kW', 'A7/W35', 'A2/W35'], ['Heizleistung kW', 'A20/W20']], [
	['1', '1', '1', '1', '1', '1', '1', '1', '1', '1', 'ja', 'x', '1', '1'],
]);
$result = $service->values($bad, null, [1 => 1]);
check($result['values'] === [], 'A value from an unclear header: ' . json_encode($short($result)));
check(array_column($result['unclear'], 'reason') === ['header_unknown', 'unit_ambiguous', 'attribute_ambiguous', 'condition_ambiguous', 'header_unknown', 'condition_kind', 'condition_line', 'condition_missing', 'unit_missing', 'unit_mismatch', 'datatype', 'unit_mismatch', 'condition_ambiguous', 'header_unknown'],
	'Reasons of unclear headers: ' . json_encode(array_column($result['unclear'], 'reason')));

// One point of an item twice in a table: unclear in both places. Rows without item, an item without group, an item of
// another tenant and a removed template line give nothing.
$twice = $table([['Heizleistung kW', 'A7/W35'], ['Heizleistung (kW)', 'A7/W35'], ['Altwert kg']], [['9', '9,5', '3'], ['8', '8', '3'], ['7', '7', '3'], ['6', '6', '3']]);
$result = $service->values($twice, null, [1 => 1, 3 => 4, 4 => 5]);
check($result['values'] === [] && $reasons($result) === [[4, 't1.r3.c0', 'item_group'], [5, 't1.r4.c0', 'item_group'], [1, 't1.r1.c0', 'point_twice'], [1, 't1.r1.c1', 'point_twice']], 'Twice, without group, foreign: ' . json_encode([$short($result), $reasons($result)]));
// The same value of one point twice, as in the Italian and the English block of a data sheet, is taken once from its first
// place, the other kept beside it: a number in any notation, a choice by its code. Another value, another unit, a third place
// that differs or a line of several values, whose equal cells may be two of them, keep all places unclear (KO VM-162, PRO).
$adapter->insert('itematrtemplateline', ['clientid' => 7, 'templateid' => 71, 'attrkey' => 'connection', 'settitle' => 'Allgemein', 'title' => 'Anschluss', 'datatype' => 'text', 'multivalue' => 1, 'created' => '2026-12-28 10:00:00', 'createdby' => 1]);
$connection = (int)$adapter->lastInsertId();
$languages = $table([['Heizleistung kW', 'A7/W35'], ['Heizleistung (kW)', 'A7/W35'], ['Gewicht kg'], ['Gewicht (g)'], ['Kältemittel'], ['Kältemittel'], ['Anschluss'], ['Anschluss'], ['Schallleistung dB(A)'], ['Schallleistung dB(A)'], ['Schallleistung dB(A)']],
	[['9,5', '9.50', '120', '120', 'R290', 'r290', 'DN 25', 'DN 25', '61', '61', '62']]);
$result = $service->values($languages, null, [1 => 1]);
check($short($result) === [[1, 'heating_capacity', 'a7_w35@1', '9.5', 'kW'], [1, 'refrigerant', null, 'R290', null]] && array_column(array_merge(...array_column($result['values'], 'also')), 'id') === ['t1.r1.c1', 't1.r1.c5']
	&& $result['values'][0]['source']['id'] === 't1.r1.c0' && $reasons($result) === [[1, 't1.r1.c2', 'point_twice'], [1, 't1.r1.c3', 'point_twice'], [1, 't1.r1.c6', 'point_twice'], [1, 't1.r1.c7', 'point_twice'], [1, 't1.r1.c8', 'point_twice'], [1, 't1.r1.c9', 'point_twice'], [1, 't1.r1.c10', 'point_twice']],
	'The same value twice taken once: ' . json_encode([$short($result), $reasons($result)]));
$adapter->update('itematrtemplateline', ['deleted' => 1], ['id = ?' => $connection]);
// The other tenant's condition title, template and items are never used.
Zend_Registry::set('Client', ['id' => 8, 'parentid' => 0, 'modules' => []]);
$result = (new Items_Service_SourceAttributes())->values($table([['Heizleistung kW', 'A20/W20']], [['5']]), null, [1 => 1]);
check($result['values'] === [] && $reasons($result) === [[1, 't1.r1.c0', 'item_group']], 'Tenant 8 read an item of tenant 7: ' . json_encode($result));
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0, 'modules' => []]);

// With a rule: header texts compared folded name attrkey, unit and condition; an unknown condition or unit and a key
// outside the template are unclear; columns the rule does not name give nothing.
$rule = ['version' => 1, 'area' => 'attribute', 'columns' => ['manufacturersku' => ['Modello']], 'attributes' => [
	['headers' => ['Potenza termica A7/W35'], 'attrkey' => 'heating_capacity', 'unit' => 'kW', 'condition' => 'a7_w35@1'],
	['headers' => ['COP  a7/w35'], 'attrkey' => 'cop', 'unit' => null, 'condition' => 'a7_w35@1'],
	['headers' => ['Peso'], 'attrkey' => 'weight', 'unit' => 'kg', 'condition' => null],
	['headers' => ['Potenza termica A9/W35'], 'attrkey' => 'heating_capacity', 'unit' => 'kW', 'condition' => 'a9_w35@1'],
	['headers' => ['Potenza termica A20/W20'], 'attrkey' => 'heating_capacity', 'unit' => 'kW', 'condition' => 'f20@1'],
	['headers' => ['Rumore'], 'attrkey' => 'sound_pressure', 'unit' => 'dBA', 'condition' => null],
	['headers' => ['Potenza'], 'attrkey' => 'heating_capacity', 'unit' => 'PS', 'condition' => null],
]];
$ruled = $table([['Modello'], ['Potenza termica', 'A7/W35'], ['COP A7/W35'], ['Peso'], ['Potenza termica A9/W35'], ['Potenza termica A20/W20'], ['Rumore'], ['Potenza'], ['Heizleistung kW', 'A2/W35']], [['0270', '72,7', '4,1', '610', '1', '1', '1', '1', '9']]);
$result = $service->values($ruled, $rule, [1 => 1]);
check($short($result) === [[1, 'heating_capacity', 'a7_w35@1', '72.7', 'kW'], [1, 'cop', 'a7_w35@1', '4.1', 'ratio'], [1, 'weight', null, '610', 'kg']], 'Values by rule: ' . json_encode($short($result)));
check(array_column($result['unclear'], 'reason') === ['condition_unknown', 'condition_unknown', 'attribute_not_in_template', 'unit_unknown'], 'Unclear by rule: ' . json_encode($reasons($result)));

// The stored form of such a rule (Items_Service_SourceFormat::check(), area attribute): item numbers as columns, each
// attribute with header texts, key, catalog unit and key@revision or none, models as one row; it reads as given.
$fails = static function(callable $run): string { try { $run(); return 'none'; } catch(Throwable $error) { return $error->getMessage(); } };
$stored = ['version' => 1, 'area' => 'attribute', 'columns' => ['manufacturersku' => [' Modello ']], 'attributes' => [...array_slice($rule['attributes'], 0, 6), ['headers' => ['Gewicht'], 'attrkey' => 'weight_net']]];
$checked = Items_Service_SourceFormat::check($stored);
check($checked === ['version' => 1, 'area' => 'attribute', 'number' => null, 'columns' => ['manufacturersku' => ['Modello']], 'attributes' => [...array_slice($rule['attributes'], 0, 6), ['headers' => ['Gewicht'], 'attrkey' => 'weight_net', 'unit' => null, 'condition' => null]], 'models' => null]
	&& in_array('attribute', Items_Service_SourceFormat::AREAS, true), 'The checked attribute rule: ' . json_encode($checked));
check($short($service->values($ruled, $checked, [1 => 1])) === [[1, 'heating_capacity', 'a7_w35@1', '72.7', 'kW'], [1, 'cop', 'a7_w35@1', '4.1', 'ratio'], [1, 'weight', null, '610', 'kg']]
	&& Items_Service_SourceFormat::check(['models' => ['row' => 0]] + $stored)['models'] === ['row' => 0], 'Values by the checked rule');
$many = static fn(int $count): array => array_map(static fn(int $index): array => ['headers' => ['H' . $index], 'attrkey' => 'k' . $index, 'unit' => null, 'condition' => null], range(1, $count));
check(count(Items_Service_SourceFormat::check(['attributes' => $many(Items_Service_SourceFormat::ATTRIBUTES)] + $stored)['attributes']) === 200, 'The most attributes of a rule');
$entry = ['headers' => ['Peso'], 'attrkey' => 'weight', 'unit' => 'kg', 'condition' => null];
foreach([['attributes' => []], ['attributes' => ['a' => $entry]], ['attributes' => $many(Items_Service_SourceFormat::ATTRIBUTES + 1)], ['attributes' => 'weight'], ['attributes' => [$entry + ['datatype' => 'number']]],
	['attributes' => [['headers' => ['Peso'], 'unit' => 'kg']]], ['attributes' => [['attrkey' => 'weight']]], ['attributes' => [['headers' => [], 'attrkey' => 'weight']]], ['attributes' => [['headers' => 'Peso', 'attrkey' => 'weight']]],
	['attributes' => [['attrkey' => 'Weight kg'] + $entry]], ['attributes' => [['attrkey' => 7] + $entry]], ['attributes' => [['unit' => 'PS'] + $entry]], ['attributes' => [['unit' => 1] + $entry]],
	['attributes' => [['condition' => 'a7_w35'] + $entry]], ['attributes' => [['condition' => 'a7_w35@0'] + $entry]], ['attributes' => [['condition' => 'A7@1'] + $entry]], ['attributes' => [['condition' => 3] + $entry]],
	// One header text names one thing; one attribute at one point once, also with another unit.
	['attributes' => [['headers' => ['MODELLO']] + $entry]], ['attributes' => [$entry, ['headers' => ['peso ']] + $entry]], ['attributes' => [$entry, ['headers' => ['Peso g'], 'unit' => 'g'] + $entry]],
	['columns' => ['manufacturersku' => ['Modello'], 'title' => ['Nome']]], ['columns' => ['title' => ['Nome']]], ['columns' => []], ['number' => ['decimal' => ',', 'thousands' => ',']], ['number' => ['decimal' => ',']], ['units' => []], ['version' => 2],
	['models' => ['row' => -1]], ['models' => ['row' => '0']], ['models' => ['row' => 0, 'column' => 1]], ['models' => 0],
	// A model row without label names its numbers as item or manufacturer numbers, and only that (KO L2).
	['models' => ['row' => 0, 'field' => 'gtin']], ['models' => ['row' => 0, 'field' => null]], ['models' => ['field' => 'sku', 'row' => 0]], ['columns' => [], 'models' => ['row' => 0]], ['columns' => [], 'models' => null]] as $change) {
	check($fails(static fn() => Items_Service_SourceFormat::check(array_merge($stored, $change))) === 'ITEMS_SOURCE_RULE', 'Refused attribute rule ' . json_encode($change));
}
check(count(Items_Service_SourceFormat::check(['attributes' => [$entry, ['headers' => ['Peso A7'], 'condition' => 'a7_w35@1'] + $entry]] + $stored)['attributes']) === 2, 'One attribute at two points');
check(Items_Service_SourceFormat::check(['columns' => [], 'models' => ['row' => 2, 'field' => 'sku']] + $stored)['models'] === ['row' => 2, 'field' => 'sku'], 'A model row without label needs no column head');
// The number format of an attribute rule (IMP Q3b): thousands signs only in its signs; 1.250 stays unclear with or without
// it, and a rule without a format reads as before.
$german = Items_Service_SourceFormat::check(['number' => ['decimal' => ',', 'thousands' => '.']] + $stored);
check(array_keys($german) === ['version', 'area', 'number', 'columns', 'attributes', 'models'] && $german['number'] === ['decimal' => ',', 'thousands' => '.'], 'The number format of an attribute rule: ' . json_encode($german));
$formatted = [$table([['Modello'], ['Peso']], [['0270', '1.250,5'], ['0280', '1.250'], ['0290', '1.250,5 kg']]), $table([['Modello'], ['Peso']], [['0270', '12,5'], ['0280', '1,250.5']])];
$read = static fn(array $rule): array => [$service->values($formatted[0], $rule, [1 => 1, 2 => 2, 3 => 3]), $service->values($formatted[1], $rule, [1 => 1, 2 => 2])];
$values = static fn(array $results): array => array_merge(...array_map(static fn(array $result): array => array_map(static fn(array $v): array => [$v['item'], $v['value'], $v['unitcode'], $v['lineunit']], $result['values']), $results));
$unclear = static fn(array $results): array => array_merge(...array_map($reasons, $results));
$results = $read($german);
check($values($results) === [[1, '1250.5', 'kg', 'kg'], [3, '1250.5', 'kg', 'kg'], [1, '12.5', 'kg', 'kg']] && $unclear($results) === [[2, 't1.r2.c1', 'decimal_ambiguous'], [2, 't1.r2.c1', 'decimal_format']],
	'Numbers under the format of the rule: ' . json_encode([$values($results), $unclear($results)]));
$results = $read($checked);
check($values($results) === [[1, '12.5', 'kg', 'kg']] && array_column($unclear($results), 2) === ['number', 'number_thousands', 'number', 'number'], 'Numbers without a format: ' . json_encode($unclear($results)));

// Models as columns: one model per column, the attribute from the row label; a row without label takes nothing.
$models = $table([['Modello'], ['0270'], ['0280'], ['0290']], [['Potenza termica A7/W35', '72,7', '78,5', '84,4'], ['Peso', '610', null, '640'], [null, '1', '2', '3'], ['Rumore', '80', '81', '82']]);
$result = $service->values($models, $rule + ['models' => ['row' => 0]], [1 => 1, 2 => 2, 3 => 3]);
check($short($result) === [[1, 'heating_capacity', 'a7_w35@1', '72.7', 'kW'], [2, 'heating_capacity', 'a7_w35@1', '78.5', 'kW'], [3, 'heating_capacity', 'a7_w35@1', '84.4', 'kW'], [1, 'weight', null, '610', 'kg'], [3, 'weight', null, '640', 'kg']],
	'Models as columns: ' . json_encode($short($result)));
check($reasons($result) === [[1, 't1.r4.c1', 'attribute_not_in_template'], [2, 't1.r4.c2', 'attribute_not_in_template'], [3, 't1.r4.c3', 'attribute_not_in_template']], 'Unclear models: ' . json_encode($reasons($result)));

// A ratio has no symbol: "W/W" names it, and so does nothing in a header of a ratio line.
check(Items_Service_AttributeUnits::fromText('W/W') === 'ratio' && Items_Service_AttributeUnits::fromText('[kW/kW]') === 'ratio' && Items_Service_AttributeUnits::fromText('w/w') === null, 'Ratio notations');
$result = $service->values($table([['COP', 'A2/W35']], [['3,5']]), null, [1 => 1]);
check($short($result) === [[1, 'cop', 'a2_w35@1', '3.5', 'ratio']], 'COP without unit text: ' . json_encode($short($result)));

// The same through a generated PDF and DEEC_Pdf_Tables: a two-level header with the point below the spanning title.
$pdf = PdfTableFixtures::pdf([array_merge([[20, 20, 'Wärmepumpe HP'], [70, 30, 'Heizleistung kW'], [120, 30, 'Heizleistung kW']], PdfTableFixtures::table([20, 70, 120], 37, [['Modell', 'A7/W35', 'A2/W35'], ['HP-1', '9,1', '7,4'], ['HP-2', '10,2', '8,0']]))]);
$read = DEEC_Pdf_Tables::read($pdf, hash('sha256', $pdf));
check($read['status'] === 'ok' && count($read['tables']) === 1, 'PDF read: ' . json_encode([$read['status'], count($read['tables'])]));
$result = $service->values($read['tables'][0], null, [1 => 1, 2 => 2]);
check($short($result) === [[1, 'heating_capacity', 'a7_w35@1', '9.1', 'kW'], [1, 'heating_capacity', 'a2_w35@1', '7.4', 'kW'], [2, 'heating_capacity', 'a7_w35@1', '10.2', 'kW'], [2, 'heating_capacity', 'a2_w35@1', '8.0', 'kW']] && $result['unclear'] === [],
	'Values from the PDF: ' . json_encode([$short($result), $result['unclear'], array_column($read['tables'][0]['columns'], 'header')]));
check($result['values'][0]['source']['page'] === 1 && str_starts_with($result['values'][0]['source']['id'], 't1.r1.c'), 'PDF source: ' . json_encode($result['values'][0]['source']));

// Overlapping names (SEC-Q3a-1): a header that splits in two ways or is longer than 16 words is unclear, and a long one
// of the repeated word costs no exponential time; a header that names one of them as a whole stays clear.
$started = microtime(true);
$result = $service->values($table([['Modell'], ['Gewicht kg', 'Zz Zz Zz'], ['Gewicht kg', implode(' ', array_fill(0, 64, 'Zz'))], ['Gewicht', implode(' ', array_fill(0, 16, 'Zz')) . ' kg'], ['Zz Zz']], [['HP-1', '1', '2', '3', 'd']]), null, [1 => 1]);
$elapsed = microtime(true) - $started;
check(array_column($result['unclear'], 'reason') === ['header_unknown', 'header_unknown', 'header_unknown'] && $short($result) === [[1, 'zz_two', null, 'd', null]] && $elapsed < 2, 'Overlapping names: ' . json_encode([$reasons($result), $short($result), round($elapsed, 2)]));

echo "PASS source-attributes-db ($checks checks)\n";
