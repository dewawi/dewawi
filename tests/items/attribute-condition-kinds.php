<?php

// Run with: php tests/items/attribute-condition-kinds.php
// Items_Service_AttributeConditionKinds: the registered kinds of reference conditions, their typed parameters and the
// technical notation (PD-02 P3, PE-3f). Nothing a user enters becomes a kind, a parameter or a formula.
if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
require_once $root . '/application/modules/items/services/AttributeConditionKinds.php';
require_once $root . '/application/modules/items/services/AttributeConditions.php';
require_once $root . '/application/modules/items/services/AttributeIdentity.php';
require_once $root . '/application/modules/items/services/AttributeUnits.php';

$checks = 0;
function check(bool $condition, string $message): void
{
	global $checks;
	if(!$condition) { echo "FAIL: $message\n"; exit(1); }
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
$k = Items_Service_AttributeConditionKinds::class;

// The registered kinds, each with known units; nothing else is a kind.
check(array_keys($k::KINDS) === ['rating_point_air_water', 'rating_point_water_water', 'seasonal_efficiency', 'part_load_point', 'integrated_part_load', 'sound_power', 'sound_pressure', 'electrical_supply'], 'Kinds changed');
foreach($k::KINDS as $kind => $parameters) {
	foreach($parameters as $name => $definition) {
		check(preg_match('/^[a-z][a-z_]*$/D', $name) === 1, "Parameter name $kind.$name");
		check(in_array($definition[0], ['choice', 'number', 'condition', 'text'], true), "Parameter type $kind.$name");
		if($definition[0] === 'number') check(Items_Service_AttributeUnits::known($definition[2]) && (float)$definition[3] < (float)$definition[4], "Unit and range of $kind.$name");
		if($definition[0] === 'condition') check(array_diff($definition[2], array_keys($k::KINDS)) === [] && !array_filter($definition[2], static fn(string $target): bool => (bool)array_filter($k::KINDS[$target], static fn(array $d): bool => $d[0] === 'condition')), "A reference of $kind.$name could form a cycle");
	}
}
foreach($k::ONE_OF as $kind => $names) {
	check(count($names) > 1 && !array_filter($names, static fn(string $name): bool => !isset($k::KINDS[$kind][$name]) || $k::KINDS[$kind][$name][1]), "One-of parameters of $kind must be optional parameters of the kind");
}
foreach(['', 'formula', 'RATING_POINT_AIR_WATER', 'rating_point_air_water ', 'constructor'] as $kind) {
	check(!$k::known($kind) && refused(fn() => $k::normalize($kind, []), 'ITEMS_CONDITION_INVALID_KIND'), "Unknown kind accepted: '$kind'");
	check($k::label($kind, ['standard' => 'EN 14511']) === '', "Notation of an unknown kind: '$kind'");
}

// Canonical parameters in schema order; a comma is the decimal separator, optional ones are left out when empty.
$point = $k::normalize('rating_point_air_water', ['water_out' => ' 7 ', 'air_in' => '35', 'mode' => 'cooling', 'water_in' => '', 'spread' => null]);
check($point === ['mode' => 'cooling', 'air_in' => '35', 'water_out' => '7'], 'Air/water point not canonical: ' . json_encode($point));
check($k::label('rating_point_air_water', $point) === 'A35/W7', 'Label of A35/W7');
check($k::normalize('rating_point_air_water', ['mode' => 'heating', 'air_in' => '-7', 'water_out' => '35', 'water_in' => '30'])['water_in'] === '30', 'Water inlet');
check($k::label('rating_point_air_water', ['mode' => 'heating', 'air_in' => '-7', 'water_out' => '35', 'water_in' => '30']) === 'A-7/W30-35', 'Label with inlet');
check($k::label('rating_point_air_water', $k::normalize('rating_point_air_water', ['mode' => 'heating', 'air_in' => '7', 'water_out' => '35', 'spread' => '5'])) === 'A7/W35 ΔT 5 K', 'Label with spread');
check($k::normalize('rating_point_air_water', ['mode' => 'cooling', 'air_in' => '27,5', 'water_out' => '7'])['air_in'] === '27.5', 'Comma not read as decimal separator');
check(refused(fn() => $k::normalize('rating_point_air_water', ['mode' => 'cooling', 'air_in' => '35', 'water_out' => '7', 'water_in' => '12', 'spread' => '5']), 'ITEMS_CONDITION_INLET_OR_SPREAD'), 'Inlet and spread together accepted');
check($k::label('rating_point_water_water', $k::normalize('rating_point_water_water', ['mode' => 'heating', 'source_in' => '10', 'sink_out' => '35'])) === 'W10/W35', 'Water/water label');
check($k::label('rating_point_water_water', $k::normalize('rating_point_water_water', ['mode' => 'heating', 'source_in' => '10', 'source_out' => '7', 'sink_in' => '30', 'sink_out' => '35'])) === 'W10-7/W30-35', 'Water/water label with outlets');
check($k::label('seasonal_efficiency', $k::normalize('seasonal_efficiency', ['standard' => 'EN 14825', 'climate' => 'average', 'application' => '35'])) === 'EN 14825, 35 °C', 'Seasonal label');
check($k::label('electrical_supply', $k::normalize('electrical_supply', ['voltage' => '400', 'phases' => '3', 'frequency' => '50'])) === '3~ 400 V 50 Hz', 'Supply label');

// Required, unknown, out of range and malformed parameters are refused, never guessed.
check(refused(fn() => $k::normalize('rating_point_air_water', ['mode' => 'cooling', 'air_in' => '35']), 'ITEMS_CONDITION_PARAMETER_REQUIRED'), 'Missing water outlet accepted');
check(refused(fn() => $k::normalize('rating_point_air_water', ['mode' => 'cooling', 'air_in' => '35', 'water_out' => '7', 'formula' => 'x']), 'ITEMS_CONDITION_INVALID_PARAMETER'), 'Unknown parameter accepted');
check(refused(fn() => $k::normalize('rating_point_air_water', ['mode' => 'defrost', 'air_in' => '35', 'water_out' => '7']), 'ITEMS_CONDITION_INVALID_PARAMETER'), 'Unknown mode accepted');
check(refused(fn() => $k::normalize('rating_point_air_water', ['mode' => 'cooling', 'air_in' => '135', 'water_out' => '7']), 'ITEMS_CONDITION_PARAMETER_RANGE'), 'Air temperature out of range accepted');
foreach(['1e3', '1.250,5', '0x10', '35 °C', 'NaN', '+35', '035', '1.2.3', '١٢'] as $number) {
	check(refused(fn() => $k::normalize('rating_point_air_water', ['mode' => 'cooling', 'air_in' => $number, 'water_out' => '7']), 'ITEMS_CONDITION_INVALID_PARAMETER'), "Malformed number accepted: $number");
}
check(refused(fn() => $k::normalize('rating_point_air_water', ['mode' => ['cooling'], 'air_in' => '35', 'water_out' => '7']), 'ITEMS_CONDITION_INVALID_PARAMETER'), 'Array parameter accepted');
check(refused(fn() => $k::normalize('electrical_supply', ['voltage' => '400', 'phases' => '2', 'frequency' => '50']), 'ITEMS_CONDITION_INVALID_PARAMETER'), 'Two phases accepted');

// Sound refers to a rating point by id only; text is bounded and free of control characters.
$sound = $k::normalize('sound_pressure', ['standard' => 'EN ISO 3744', 'point' => '12', 'distance' => '10', 'field' => 'Q2', 'load' => 'Volllast']);
check($sound === ['standard' => 'EN ISO 3744', 'point' => '12', 'load' => 'Volllast', 'distance' => '10', 'field' => 'Q2'], 'Sound pressure not canonical: ' . json_encode($sound));
check($k::references('sound_pressure', $sound) === ['point' => 12] && $k::references('rating_point_air_water', $point) === [], 'References');
check($k::referenceKinds('sound_pressure', 'point') === ['rating_point_air_water', 'rating_point_water_water'], 'Reference kinds');
check($k::label('sound_pressure', $sound, [12 => 'A35/W7']) === 'EN ISO 3744, 10 m Q2, A35/W7', 'Sound label with point');
check($k::label('sound_pressure', $sound) === 'EN ISO 3744, 10 m Q2', 'Sound label without known point');
foreach(['0', '-1', '12a', '1 OR 1=1', '99999999999'] as $id) {
	check(refused(fn() => $k::normalize('sound_power', ['standard' => 'EN 12102', 'point' => $id]), 'ITEMS_CONDITION_INVALID_PARAMETER'), "Malformed reference accepted: $id");
}
foreach([str_repeat('x', 65), "Voll\nlast", "Voll\x00last", "\xC3\x28"] as $text) {
	check(refused(fn() => $k::normalize('sound_power', ['standard' => 'EN 12102', 'load' => $text]), 'ITEMS_CONDITION_INVALID_PARAMETER'), 'Bad load text accepted: ' . bin2hex($text));
}
check($k::normalize('sound_power', ['standard' => 'EN 12102', 'load' => '<b>Teillast</b>'])['load'] === '<b>Teillast</b>', 'Text is stored as entered and escaped on output');

// The contract only grows: the parameters of the start list keep their place, type, requirement and range, so stored
// conditions keep their canonical form and point.
$start = [
	'rating_point_air_water' => ['mode' => ['choice', true, ['cooling', 'heating']], 'air_in' => ['number', true, 'degC', '-50', '60'], 'water_out' => ['number', true, 'degC', '-20', '100'], 'water_in' => ['number', false, 'degC', '-20', '100'], 'spread' => ['number', false, 'K', '0', '50']],
	'seasonal_efficiency' => ['standard' => ['choice', true, ['EN 14825']], 'climate' => ['choice', true, ['warmer', 'average', 'colder']], 'application' => ['number', true, 'degC', '-20', '100']],
];
foreach($start as $kind => $parameters) {
	check(array_slice($k::KINDS[$kind], 0, count($parameters), true) === $parameters, "Start parameters of $kind changed");
	foreach(array_slice($k::KINDS[$kind], count($parameters), null, true) as $name => $definition) check($definition[1] === false, "New parameter $kind.$name is required");
}
check($k::normalize('rating_point_air_water', ['mode' => 'cooling', 'air_in' => '35', 'water_out' => '7']) === ['mode' => 'cooling', 'air_in' => '35', 'water_out' => '7'], 'Stored point changed its canonical form');

// Wet bulb and fluid of an air/water point (EN 14511: dry bulb 7 °C, wet bulb 6 °C; brine with 35 % ethylene glycol).
$wet = $k::normalize('rating_point_air_water', ['mode' => 'heating', 'air_in' => '7', 'air_wet' => '6', 'water_in' => '30', 'water_out' => '35']);
check($wet === ['mode' => 'heating', 'air_in' => '7', 'water_out' => '35', 'water_in' => '30', 'air_wet' => '6'] && $k::label('rating_point_air_water', $wet) === 'A7(6)/W30-35', 'Wet bulb point');
check($k::normalize('rating_point_air_water', ['mode' => 'heating', 'air_in' => '-7', 'air_wet' => '-7', 'water_out' => '35'])['air_wet'] === '-7', 'Wet bulb equal to dry bulb');
check(refused(fn() => $k::normalize('rating_point_air_water', ['mode' => 'heating', 'air_in' => '7', 'air_wet' => '8', 'water_out' => '35']), 'ITEMS_CONDITION_PARAMETER_RANGE'), 'Wet bulb above dry bulb accepted');
$brine = $k::normalize('rating_point_air_water', ['mode' => 'cooling', 'air_in' => '35', 'water_in' => '-3', 'water_out' => '-8', 'fluid' => 'ethylene_glycol', 'fluid_share' => '35']);
check($brine['fluid'] === 'ethylene_glycol' && $brine['fluid_share'] === '35' && $k::label('rating_point_air_water', $brine) === 'A35/W-3--8 EG 35 %', 'Glycol point');
check($k::label('rating_point_air_water', $k::normalize('rating_point_air_water', ['mode' => 'cooling', 'air_in' => '35', 'water_out' => '7', 'fluid' => 'water'])) === 'A35/W7', 'Water as fluid');
$point = static fn(array $parameters): string => Items_Service_AttributeConditions::point(['kind' => 'rating_point_air_water', 'parameters_json' => json_encode($k::normalize('rating_point_air_water', $parameters))]);
check($point(['mode' => 'cooling', 'air_in' => '35', 'water_out' => '7', 'fluid' => 'water']) !== $point(['mode' => 'cooling', 'air_in' => '35', 'water_out' => '7']), 'Water given and fluid not given are one point');
foreach([['fluid' => 'ethylene_glycol'], ['fluid' => 'propylene_glycol', 'fluid_share' => ''], ['fluid' => 'water', 'fluid_share' => '20'], ['fluid_share' => '35']] as $fluid) {
	check(refused(fn() => $k::normalize('rating_point_air_water', ['mode' => 'cooling', 'air_in' => '35', 'water_out' => '7'] + $fluid), 'ITEMS_CONDITION_FLUID_SHARE'), 'Fluid share rule: ' . json_encode($fluid));
}
check(refused(fn() => $k::normalize('rating_point_air_water', ['mode' => 'cooling', 'air_in' => '35', 'water_out' => '7', 'fluid' => 'brine']), 'ITEMS_CONDITION_INVALID_PARAMETER'), 'Unknown fluid accepted');
check(refused(fn() => $k::normalize('rating_point_air_water', ['mode' => 'cooling', 'air_in' => '35', 'water_out' => '7', 'fluid' => 'ethylene_glycol', 'fluid_share' => '0']), 'ITEMS_CONDITION_PARAMETER_RANGE'), 'Glycol share 0 accepted');

// Part load points of EN 14825: a temperature Tj or the bivalent point or the operation limit, never both or none.
$tj = $k::normalize('part_load_point', ['standard' => 'EN 14825', 'climate' => 'average', 'application' => '55', 'outdoor' => '-7']);
check($tj === ['standard' => 'EN 14825', 'climate' => 'average', 'application' => '55', 'outdoor' => '-7'] && $k::label('part_load_point', $tj) === 'EN 14825, 55 °C, Tj -7 °C', 'Part load at Tj');
check($k::label('part_load_point', $k::normalize('part_load_point', ['standard' => 'EN 14825', 'climate' => 'colder', 'application' => '35', 'limit' => 'bivalent'])) === 'EN 14825, 35 °C, Tbiv', 'Part load at the bivalent point');
check($k::label('part_load_point', $k::normalize('part_load_point', ['standard' => 'EN 14825', 'climate' => 'warmer', 'application' => '35', 'limit' => 'operation_limit'])) === 'EN 14825, 35 °C, TOL', 'Part load at the operation limit');
foreach([[], ['outdoor' => '-7', 'limit' => 'bivalent'], ['outdoor' => '', 'limit' => '']] as $point) {
	check(refused(fn() => $k::normalize('part_load_point', ['standard' => 'EN 14825', 'climate' => 'average', 'application' => '35'] + $point), 'ITEMS_CONDITION_ONE_OF_PART_LOAD_POINT'), 'Part load point rule: ' . json_encode($point));
}
check(refused(fn() => $k::normalize('part_load_point', ['standard' => 'EN 14825', 'climate' => 'average', 'application' => '35', 'limit' => 'TOL']), 'ITEMS_CONDITION_INVALID_PARAMETER'), 'Unknown reference point accepted');
check(refused(fn() => $k::normalize('part_load_point', ['standard' => 'EN 14825', 'climate' => 'average', 'application' => '35', 'outdoor' => '25']), 'ITEMS_CONDITION_PARAMETER_RANGE'), 'Tj above the heating season accepted');
check(refused(fn() => $k::normalize('part_load_point', ['standard' => 'EN 14825', 'application' => '35', 'outdoor' => '2']), 'ITEMS_CONDITION_PARAMETER_REQUIRED'), 'Part load without climate accepted');

// The integrated part load value of chillers needs its standard only.
check($k::label('integrated_part_load', $k::normalize('integrated_part_load', ['standard' => 'AHRI 551/591'])) === 'AHRI 551/591', 'IPLV');
check(refused(fn() => $k::normalize('integrated_part_load', ['standard' => 'AHRI 550/590']), 'ITEMS_CONDITION_INVALID_PARAMETER'), 'Other AHRI standard accepted');
check(refused(fn() => $k::normalize('integrated_part_load', ['standard' => 'AHRI 551/591', 'climate' => 'average']), 'ITEMS_CONDITION_INVALID_PARAMETER'), 'IPLV with climate accepted');

echo "PASS attribute-condition-kinds ($checks checks)\n";
