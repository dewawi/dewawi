<?php

// Run with: php tests/items/attribute-identity.php (no database).
// Items_Service_AttributeIdentity: key, instance, data type, unit, level and value form of PD-02 P1/P2 for every write path.
if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
require $root . '/application/modules/items/services/ImportValueError.php';
require $root . '/application/modules/items/services/AttributeVisibility.php';
require $root . '/application/modules/items/services/AttributeIdentity.php';
require $root . '/application/modules/items/services/AttributeUnits.php';
$checks = 0;
function check(bool $condition, string $message): void
{
	global $checks;
	if(!$condition) throw new RuntimeException($message);
	$checks++;
}
function reason(callable $call): ?string
{
	try { $call(); } catch(Items_Service_ImportValueError $error) { return $error->field . ':' . $error->reason; }
	return null;
}

$identity = Items_Service_AttributeIdentity::class;
check($identity::normalize(['attrkey' => ' water_connection ', 'instancekey' => '', 'datatype' => null, 'visibility' => 'documents'])
	=== ['attrkey' => 'water_connection', 'instancekey' => null, 'datatype' => null, 'visibility' => 'documents'], 'Values are not normalized');
check($identity::normalize(['title' => 'Länge']) === ['title' => 'Länge'], 'Fields outside the identity are touched');
foreach(['Water' => 'attrkey:attribute_key', '1st' => 'attrkey:attribute_key', 'a-b' => 'attrkey:attribute_key', str_repeat('a', 65) => 'attrkey:attribute_key', "a\n" => null] as $key => $expected) {
	check(reason(static fn() => $identity::normalize(['attrkey' => $key])) === $expected, 'Key check failed for ' . json_encode($key));
}
check($identity::normalize(['attrkey' => str_repeat('a', 64)])['attrkey'] === str_repeat('a', 64), 'A key of 64 characters is refused');
foreach(['2' => null, 'left' => null, 'a-1_b' => null, '-1' => 'instancekey:attribute_instance', 'A' => 'instancekey:attribute_instance', str_repeat('1', 65) => 'instancekey:attribute_instance'] as $instance => $expected) {
	check(reason(static fn() => $identity::normalize(['attrkey' => 'port', 'instancekey' => (string)$instance])) === $expected, 'Instance check failed for ' . json_encode($instance));
}
check(reason(static fn() => $identity::normalize(['attrkey' => '', 'instancekey' => '2'])) === 'instancekey:attribute_instance_without_key', 'An instance without key is accepted');
check(reason(static fn() => $identity::normalize(['instancekey' => '2'])) === null, 'An instance alone is refused although the stored key is not part of the change');
foreach(['text' => null, 'number' => null, 'boolean' => null, 'enum' => null, 'date' => 'datatype:attribute_datatype', 'Number' => 'datatype:attribute_datatype'] as $type => $expected) {
	check(reason(static fn() => $identity::normalize(['datatype' => $type])) === $expected, 'Data type check failed for ' . $type);
}
// A choice (PD-02 P4) stores a code; which codes are allowed, the template of the item's group says.
check($identity::value('enum', ' heat-pump ') === 'heat-pump' && reason(static fn() => $identity::value('enum', 'Wärmepumpe')) === 'value:attribute_choice' && reason(static fn() => $identity::value('enum', 'a b')) === 'value:attribute_choice', 'Choice code check failed');
// Units are catalog codes only, never display symbols; a number stated with an empty unit is refused (import).
foreach(['kW' => null, 'degC' => null, 'm3_h' => null, 'count' => null, 'kw' => 'unitcode:attribute_unit', '°C' => 'unitcode:attribute_unit', 'm³/h' => 'unitcode:attribute_unit', 'KW ' => 'unitcode:attribute_unit'] as $code => $expected) {
	check(reason(static fn() => $identity::normalize(['unitcode' => (string)$code])) === $expected, 'Unit check failed for ' . json_encode($code));
}
check($identity::normalize(['unitcode' => ' kW '])['unitcode'] === 'kW' && $identity::normalize(['unitcode' => ''])['unitcode'] === null, 'A unit is not normalized');
check(reason(static fn() => $identity::normalize(['datatype' => 'number', 'unitcode' => '', 'value' => '5'])) === 'unitcode:attribute_unit_missing', 'A number with an empty unit is accepted');
check($identity::normalize(['datatype' => 'number', 'unitcode' => 'count', 'value' => '5'])['value'] === '5' && reason(static fn() => $identity::normalize(['datatype' => 'number', 'value' => '5'])) === null
	&& reason(static fn() => $identity::normalize(['datatype' => 'text', 'unitcode' => ''])) === null, 'The unit rule refuses a value it does not concern');
foreach(['public', 'documents', 'internal'] as $level) check($identity::normalize(['visibility' => $level])['visibility'] === $level, 'A level is refused: ' . $level);
foreach(['extern', 'Public', '0'] as $level) check(reason(static fn() => $identity::normalize(['visibility' => $level])) === 'visibility:attribute_visibility', 'An unknown level is accepted: ' . $level);

// Numbers are stored with a point; an ambiguous separator is refused, never guessed.
foreach(['12' => '12', '12,5' => '12.5', '12.5' => '12.5', '0,125' => '0.125', '-3,25' => '-3.25', '0' => '0', ' 7 ' => '7', '1234,5' => '1234.5'] as $input => $stored) {
	check($identity::value('number', (string)$input) === $stored, 'Number not stored canonically: ' . $input);
}
foreach(['1.250' => 'attribute_number_ambiguous', '1,250' => 'attribute_number_ambiguous', '-12,500' => 'attribute_number_ambiguous', '1.250,5' => 'attribute_number', '1e3' => 'attribute_number',
	'01' => 'attribute_number', '+1' => 'attribute_number', '12 kW' => 'attribute_number', ',5' => 'attribute_number', '5.' => 'attribute_number', 'NaN' => 'attribute_number'] as $input => $reason) {
	check(reason(static fn() => $identity::value('number', (string)$input)) === 'value:' . $reason, 'Number accepted or wrong reason: ' . $input);
}
check($identity::value('boolean', '1') === '1' && $identity::value('boolean', '0') === '0', 'A boolean is refused');
foreach(['ja', 'true', '2', ''] as $input) check(reason(static fn() => $identity::value('boolean', $input)) === 'value:attribute_boolean', 'A boolean is accepted: ' . $input);
check($identity::value('text', ' 1.250 ') === '1.250', 'A text value is changed beyond trimming');
check($identity::normalize(['datatype' => 'number', 'value' => '2,5'])['value'] === '2.5', 'normalize() does not store the number form');
check($identity::normalize(['datatype' => null, 'value' => '2,5'])['value'] === '2,5', 'A text value is converted');
check($identity::normalize(['datatype' => 'number', 'value' => ''])['value'] === '', 'An empty value is checked as a number');
check(reason(static fn() => $identity::normalize(['datatype' => 'number', 'value' => 'viel'])) === 'value:attribute_number', 'A text in a number is accepted');

// Keys derived from titles, as the item form offers them.
foreach(['Wasseranschluss' => 'wasseranschluss', 'Kälteleistung (kW)' => 'kaelteleistung_kw', 'Größe / Maß' => 'groesse_mass', '  Über  ' => 'ueber',
	'2. Kreis' => 'kreis', 'Café' => 'cafe', '123' => null, '' => null, '---' => null] as $title => $key) {
	check($identity::keyFromTitle((string)$title) === $key, 'Key from title failed for ' . json_encode($title) . ': ' . json_encode($identity::keyFromTitle((string)$title)));
}
check(strlen((string)$identity::keyFromTitle(str_repeat('ab ', 40))) <= 64 && preg_match($identity::KEY, (string)$identity::keyFromTitle(str_repeat('ab ', 40))) === 1, 'A long title gives an invalid key');

// The unique key's refusal is recognized through wrapped exceptions only by its name.
check($identity::duplicate(new RuntimeException('outer', 0, new PDOException("SQLSTATE[23000]: 1062 Duplicate entry '7-5:port:' for key 'itematr_active_identity'"))), 'The duplicate identity is not recognized');
check(!$identity::duplicate(new PDOException("1062 Duplicate entry '1' for key 'PRIMARY'")), 'Another duplicate counts as identity');

// Named attributes of a reader: by key first, then by trimmed exact title; a key of no field falls back to the title.
$fields = ['Verdichteranzahl' => 'verdichteranzahl', 'Kältemittel' => 'kaeltemittel'];
foreach([[['attrkey' => 'verdichteranzahl', 'title' => 'Anzahl der Verdichter'], 'Verdichteranzahl'], [['attrkey' => null, 'title' => ' Kältemittel '], 'Kältemittel'],
	[['attrkey' => 'kaeltemittel', 'title' => 'Verdichteranzahl'], 'Kältemittel'], [['attrkey' => 'other', 'title' => 'Kältemittel'], 'Kältemittel'],
	[['title' => 'kältemittel'], null], [['attrkey' => 'verdichteranzahl', 'title' => 'Alt'], 'Verdichteranzahl'], [['attrkey' => 'other', 'title' => 'Other'], null], [['attrkey' => '', 'title' => ''], null], [[], null]] as $index => [$row, $field]) {
	check($identity::field($row, $fields) === $field, "Field $index found as " . json_encode($identity::field($row, $fields)));
}

check($identity::field(['attrkey' => 'anything', 'title' => 'Alt'], ['Alt' => null]) === 'Alt' && $identity::field(['attrkey' => 'alt', 'title' => 'Neu'], ['Alt' => null]) === null, 'A field without key not found by its title alone');

echo "PASS attribute-identity ({$checks} checks)\n";
