<?php

// Run with: php tests/items/attribute-units.php (no database).
// Items_Service_AttributeUnits: the controlled units of PD-02 P2, complete and unique, converted only within a quantity.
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
function refused(callable $call, string $message): bool
{
	try { $call(); } catch(DomainException $error) { return $error->getMessage() === $message; }
	return false;
}

$units = Items_Service_AttributeUnits::class;
// The start list of the specification, base unit of each quantity first.
$expected = ['count' => ['count'], 'ratio' => ['ratio'], 'percent' => ['percent'], 'power' => ['W', 'kW'], 'energy' => ['kWh'], 'temperature' => ['degC'],
	'temperature_difference' => ['K'], 'pressure' => ['Pa', 'kPa', 'bar'], 'volume_flow' => ['m3_h', 'l_s', 'l_min'], 'mass_flow' => ['kg_h', 'kg_s'], 'mass' => ['kg', 'g'],
	'length' => ['mm', 'm'], 'area' => ['m2'], 'volume' => ['l', 'm3'], 'voltage' => ['V'], 'current' => ['A'], 'frequency' => ['Hz'], 'speed' => ['rpm'], 'sound_level' => ['dBA']];
foreach($expected as $quantity => $codes) check($units::codes($quantity) === $codes, 'Codes of ' . $quantity . ' differ: ' . json_encode($units::codes($quantity)));
check(count($units::UNITS) === count(array_merge(...array_values($expected))), 'The catalog has codes outside the start list');
check(count(array_unique(array_map('strtolower', array_keys($units::UNITS)))) === count($units::UNITS), 'Two codes differ only in case');
foreach($units::UNITS as $code => [$quantity, $symbol, $factor]) {
	check(preg_match('/^[A-Za-z][A-Za-z0-9_]{0,31}$/D', $code) === 1, 'A code does not fit the column: ' . $code);
	check($factor === null || ($units::codes($quantity)[0] === $code) === ($factor === '1'), 'The base unit of ' . $quantity . ' has not factor 1: ' . $code);
}
// The fixed units of the technical contract map onto codes; the contract itself stays separate.
foreach(['W' => 'W', 'kW' => 'kW', 'A' => 'A', 'kg/h' => 'kg_h', 'kg/s' => 'kg_s', 'degC' => 'degC'] as $contract => $code) {
	check($units::known($code) && ($contract === $code || $units::symbol($code) === $contract), 'A unit of the technical contract has no code: ' . $contract);
}
check($units::symbol('degC') === '°C' && $units::symbol('m3_h') === 'm³/h' && $units::symbol('rpm') === '1/min' && $units::symbol('count') === '', 'A symbol is wrong');
check(!$units::known('kw') && !$units::known('KW') && !$units::known(null) && !$units::known(''), 'A spelling is mapped to a code');

// Conversion only within a quantity with factors; never °C and K, never a level, never without factor.
foreach([['12.5', 'kW', 'W', '12500'], ['500', 'W', 'kW', '0.5'], ['1', 'bar', 'kPa', '100'], ['250', 'kPa', 'bar', '2.5'], ['1', 'l_s', 'm3_h', '3.6'], ['36', 'm3_h', 'l_s', '10'],
	['60', 'l_min', 'm3_h', '3.6'], ['1', 'kg_s', 'kg_h', '3600'], ['250', 'g', 'kg', '0.25'], ['2.5', 'm', 'mm', '2500'], ['0.2', 'm3', 'l', '200'], ['-3', 'kW', 'W', '-3000'],
	['0', 'kW', 'W', '0'], ['7', 'kW', 'kW', '7'], ['1', 'l_min', 'l_s', '0.016666666667']] as [$value, $from, $to, $result]) {
	check($units::convert($value, $from, $to) === $result, "$value $from in $to is " . $units::convert($value, $from, $to) . ", not $result");
}
foreach([['degC', 'K'], ['K', 'degC'], ['kW', 'kg'], ['dBA', 'dBA2'], ['percent', 'ratio'], ['count', 'ratio']] as [$from, $to]) {
	check(refused(static fn() => $units::convert('1', $from, $to), $to === 'dBA2' ? 'ITEMS_ATTRIBUTE_INVALID_UNIT' : 'ITEMS_ATTRIBUTE_UNIT_NOT_CONVERTIBLE'), "$from was converted to $to");
}
check($units::convert('3', 'dBA', 'dBA') === '3' && !$units::convertible('dBA', 'K'), 'A sound level is converted');
check(refused(static fn() => $units::convert('1', 'kw', 'W'), 'ITEMS_ATTRIBUTE_INVALID_UNIT'), 'An unknown code is converted');
$refused = false;
try { $units::convert('1,5', 'kW', 'W'); } catch(InvalidArgumentException $error) { $refused = true; }
check($refused, 'A value that is not a stored number is converted');

echo "PASS attribute-units ({$checks} checks)\n";
