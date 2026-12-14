<?php

// Hydraulic design values of the product selection: delivered fluid tables, design profile contract and the flow calculation.
foreach(['TechnicalJson','TechnicalSchema','FluidHydraulicSchema','FluidProperties','FluidCorrection','FluidHydraulics','BergcoldSelection','CompressorPolynomial','Bergcold'] as $class) require_once __DIR__.'/../../application/modules/items/services/'.$class.'.php';
require_once __DIR__.'/fixtures/hydraulic-design.php';
$count = 0; $check = function(bool $ok, string $message) use (&$count): void { $count++; if(!$ok) throw new RuntimeException($message); };
$reject = function(callable $work, string $message) use ($check): void { try { $work(); } catch(InvalidArgumentException|DomainException $e) { $check(true, $message); return; } throw new RuntimeException('Expected rejection: '.$message); };
$relative = fn($a, $b, $tol) => is_float($a) && abs($a - $b) <= abs($b) * $tol;
$schema = new Items_Service_TechnicalSchema(); $fluids = [];
foreach(fluidPropertiesBundle()->datasets as $record) $fluids[$record->data->mixture] = $schema->dataset($record);
$check(array_keys($fluids) === ['water', 'ethylene_glycol_water', 'propylene_glycol_water'], 'Delivered fluid tables incomplete');
foreach($fluids as $record) $check($record->data->usage === 'source_documented' && $record->data->concentration_basis === 'mass_fraction' && $record->data->freezing_degC !== null && $record->data->missing_evidence === [] && $record->source->sha256 !== str_repeat('0', 64), 'Fluid table provenance incomplete: '.$record->dataset_key);
$profile = $schema->dataset(hydraulicDesignFixture());
$basis = fn(string $mixture = 'water', ?stdClass $design = null) => ['profile' => ['identity' => ['dataset_key' => 'fixture:hydraulic:design', 'revision' => 1], 'record' => $design ?? $profile], 'fluid' => ['identity' => ['dataset_key' => $fluids[$mixture]->dataset_key, 'revision' => 1], 'record' => $fluids[$mixture]], 'reasons' => []];
$input = fn(array $extra = [], string $outlet = '7', string $demand = '20') => ['water_outlet_degC' => $outlet, 'ambient_degC' => '35', 'required_cooling_kW' => $demand] + $extra;
$glycol = fn(string $percent, string $mixture) => ['fluid_mixture' => $mixture, 'fluid_concentration_basis' => 'mass_fraction', 'fluid_concentration_percent' => $percent];
$hydraulics = new Items_Service_FluidHydraulics(); $f = new Items_Service_FluidProperties();

// Fluid tables against independent CoolProp 8.1.0 point values (not the tables): interpolation between nodes.
$composition = fn(string $fraction) => (object)['basis' => 'mass_fraction', 'fraction' => $fraction, 'volume_reference_degC' => null];
foreach([['water', '0', '9.3', 999.808, 4195.945], ['ethylene_glycol_water', '0.33', '-10', 1052.517, 3557.435], ['propylene_glycol_water', '0.42', '3.7', 1042.534, 3618.338]] as [$mixture, $x, $t, $rho, $cp]) {
	$state = $f->state($fluids[$mixture]->data, $composition($x), $t);
	$check($relative($state['density_kg_m3'], $rho, 5e-4) && $relative($state['specific_heat_J_kg_K'], $cp, 3e-3), 'Interpolated properties deviate: '.$mixture.' '.$x.' '.$t);
}
// Freezing temperatures by glycol type: a liquid state at or below the interpolated freezing temperature is rejected.
foreach([['ethylene_glycol_water', '0.3', -14.576], ['propylene_glycol_water', '0.3', -12.789]] as [$mixture, $x, $freezing]) {
	$state = $f->state($fluids[$mixture]->data, $composition($x), (string)($freezing + 0.1));
	$check(abs($state['freezing_degC'] - $freezing) < 0.01, 'Freezing temperature of '.$mixture);
	$reject(fn() => $f->state($fluids[$mixture]->data, $composition($x), (string)($freezing - 0.1)), 'Frozen state accepted: '.$mixture);
}
$reject(fn() => $f->state($fluids['ethylene_glycol_water']->data, $composition('0.65'), '0'), 'Concentration extrapolated');
$reject(fn() => $f->state($fluids['water']->data, $composition('0'), '61'), 'Temperature extrapolated');

// Reference values: water with 999 kg/m3 and 4.18 kJ/(kg K) approximately, temperature-dependent values within 0.05 % of CoolProp.
foreach([3 => 5.718095, 5 => 3.432215, 8 => 2.146258] as $spread => $reference) {
	$r = $hydraulics->design($basis(), $input(['temperature_spread_K' => (string)$spread]), 20.0);
	$check($r['status'] === 'calculated' && $relative($r['required']['volume_flow_m3_h'], 3600 * 20 / (999 * 4.18 * $spread), 1e-2) && $relative($r['required']['volume_flow_m3_h'], $reference, 5e-4), 'Water flow at '.$spread.' K: '.json_encode($r['required']));
	$check($r['temperature_spread_K']['source'] === 'temperature_spread' && $r['return_degC'] === 7.0 + $spread, 'Return temperature at '.$spread.' K');
}
// ARION 2400 at 22.85 kW and the standard 5 K: the machine design flow and its 3 to 8 K range.
$r = $hydraulics->design($basis(), $input(), 22.85);
$check($r['temperature_spread_K'] === ['value' => 5.0, 'source' => 'profile_default', 'default' => 5.0, 'min' => 3.0, 'max' => 8.0] && $r['return_degC'] === 12.0, 'Standard spread not taken from the profile');
$check($relative($r['machine']['volume_flow_m3_h'], 3600 * 22.85 / (999 * 4.18 * 5), 1e-2) && $relative($r['machine']['volume_flow_m3_h'], 3.921305, 5e-4), 'ARION design flow: '.$r['machine']['volume_flow_m3_h']);
$check($relative($r['machine_range']['volume_flow_min_m3_h'], 2.452099, 5e-4) && $relative($r['machine_range']['volume_flow_max_m3_h'], 6.532924, 5e-4) && $r['flow_status'] === 'inside' && $r['hints'] === [], 'ARION flow range');
$check($relative($r['required']['volume_flow_m3_h'], 3.432215, 5e-4) && $r['required']['known'] === false && $r['density_reference'] === 'supply_temperature', 'Demand flow differs from the machine flow basis');

// Water-glycol with the real mixture properties only: corrected capacity, no additional glycol volume flow factor.
foreach([['ethylene_glycol_water', '3e1', '-5', 20.0, 3.770516], ['ethylene_glycol_water', '3e1', '-5', 22.1645, 4.178580], ['propylene_glycol_water', '35', '0', 20.0, 3.719321]] as [$mixture, $percent, $outlet, $capacity, $reference]) {
	$r = $hydraulics->design($basis($mixture), $input($glycol($percent, $mixture), $outlet, '20'), $capacity);
	$check($r['status'] === 'calculated' && $relative($r['machine']['volume_flow_m3_h'], $reference, 5e-4) && $r['composition']['fraction'] === (string)((float)$percent / 100), 'Glycol design flow '.$mixture.' '.$capacity.': '.json_encode($r['machine'] ?? $r['reasons']));
}
$water = $hydraulics->design($basis(), $input([], '7'), 20.0)['machine']['volume_flow_m3_h'];
$eg = $hydraulics->design($basis('ethylene_glycol_water'), $input($glycol('30', 'ethylene_glycol_water'), '7'), 20.0)['machine']['volume_flow_m3_h'];
$check($eg > $water * 1.05 && $eg < $water * 1.15, 'Glycol flow not derived from the mixture properties');

// Customer details: return temperature, known flow and their agreement; contradictions leave the values unavailable.
$r = $hydraulics->design($basis(), $input(['return_degC' => '13']), 22.85);
$check($r['temperature_spread_K']['value'] === 6.0 && $r['temperature_spread_K']['source'] === 'return_temperature' && $r['return_degC'] === 13.0 && $r['machine']['temperature_spread_K'] === 6.0, 'Return temperature not used');
$r = $hydraulics->design($basis(), $input(['volume_flow_m3_h' => '3.432215']), 22.85);
$check(abs($r['temperature_spread_K']['value'] - 5.0) < 1e-3 && $r['temperature_spread_K']['source'] === 'volume_flow' && $r['required']['known'] === true && $r['required']['volume_flow_m3_h'] === 3.432215, 'Known flow not used: '.json_encode($r['temperature_spread_K'] ?? $r['reasons']));
$r = $hydraulics->design($basis(), $input(['temperature_spread_K' => '5', 'return_degC' => '12.05', 'volume_flow_m3_h' => '3.43']), 22.85);
$check($r['status'] === 'calculated' && $r['temperature_spread_K']['source'] === 'temperature_spread', 'Consistent details rejected');
foreach([['temperature_spread_K' => '5', 'return_degC' => '14'], ['temperature_spread_K' => '5', 'volume_flow_m3_h' => '5'], ['return_degC' => '7'], ['return_degC' => '5']] as $details) {
	$r = $hydraulics->design($basis(), $input($details), 22.85);
	$check($r['status'] === 'unavailable' && $r['reasons'] === ['hydraulic_inputs_contradictory'] && !isset($r['machine']), 'Contradictory details accepted: '.json_encode($details));
}
// Outside the machine's design range: values for the nearest limit and a hint, never a rejection of the machine.
$r = $hydraulics->design($basis(), $input(['temperature_spread_K' => '10']), 22.85);
$check($r['status'] === 'calculated' && $r['machine']['temperature_spread_K'] === 8.0 && $r['return_degC'] === 17.0 && in_array('temperature_spread_outside_design_range', $r['hints'], true) && $r['flow_status'] === 'below' && in_array('hydraulic_adjustment_required', $r['hints'], true), 'Spread above the design range');
$r = $hydraulics->design($basis(), $input([], '7', '5'), 22.85);
// Part load: a demand flow derived at a spread inside the range is below the machine's range without an adjustment hint.
$check($r['flow_status'] === 'part_load' && $r['hints'] === [] && $r['required']['known'] === false, 'Part load marked for hydraulic adjustment');
$r = $hydraulics->design($basis(), $input(['temperature_spread_K' => '6'], '7', '5'), 22.85);
$check($r['flow_status'] === 'part_load' && $r['hints'] === [], 'Part load at a stated spread marked for hydraulic adjustment');
$r = $hydraulics->design($basis(), $input(['volume_flow_m3_h' => '0.8'], '7', '5'), 22.85);
$check($r['flow_status'] === 'below' && $r['hints'] === ['hydraulic_adjustment_required'] && $r['required']['known'] === true, 'Stated flow below the range without hint');
$r = $hydraulics->design($basis(), $input(['volume_flow_m3_h' => '9']), 22.85);
$check($r['flow_status'] === 'above' && in_array('hydraulic_adjustment_required', $r['hints'], true), 'Flow above the design range');
$r = $hydraulics->design($basis(), $input(['temperature_spread_K' => '3'], '7', '22.85'), 22.85);
$check($r['flow_status'] === 'inside' && $r['hints'] === [], 'Range limit treated as outside');

// Missing data or conditions outside the fluid tables: unavailable with the reason, nothing invented.
$check($hydraulics->design(null, $input(), 22.85)['reasons'] === ['hydraulic_basis_missing'], 'Missing basis');
$check($hydraulics->design(['profile' => null, 'fluid' => null, 'reasons' => ['hydraulic_design_profile_missing']], $input(), 22.85)['status'] === 'unavailable', 'Missing profile calculated');
$r = $hydraulics->design($basis(), $input(['temperature_spread_K' => '30'], '35'), 22.85);
$check($r['status'] === 'unavailable' && $r['reasons'] === ['fluid_or_hydraulic_extrapolation_forbidden'], 'Fluid table extrapolated: '.json_encode($r['reasons']));
$r = $hydraulics->design($basis('ethylene_glycol_water'), $input($glycol('30', 'ethylene_glycol_water'), '-16'), 20.0);
$check($r['status'] === 'unavailable' && $r['reasons'] === ['fluid_freezing_limit_violated'], 'Frozen supply calculated');
// Another design profile changes the default and the range only.
$r = $hydraulics->design($basis('water', $schema->dataset(hydraulicDesignFixture('fixture:other', ['FIX-HYD-1'], ['6', '4', '10']))), $input(), 22.85);
$check($r['temperature_spread_K']['value'] === 6.0 && $r['return_degC'] === 13.0 && $relative($r['machine_range']['volume_flow_max_m3_h'], 3.921305 * 5 / 4, 3e-3), 'Profile spread not applied');

// Design profile contract: ordered range, plausible values and unique assignment.
foreach([['5', '6', '8'], ['5', '3', '4'], ['5', '3', '51'], ['0', '3', '8']] as $spread) $reject(fn() => $schema->dataset(hydraulicDesignFixture('fixture:bad', ['A'], $spread)), 'Invalid spread range '.implode('/', $spread));
$reject(fn() => $schema->dataset(hydraulicDesignFixture('fixture:bad', ['A', 'A'])), 'Duplicate assignment');
$bad = hydraulicDesignFixture(); $bad->data->pump_curve = 'derived'; $reject(fn() => $schema->dataset($bad), 'Unknown profile field');
$bad = hydraulicDesignFixture(); $bad->file_ref = (object)[]; $reject(fn() => $schema->dataset($bad), 'File-bound design profile');

// Input contract: optional details only when stated, within plausible limits.
$check(!array_key_exists('temperature_spread_K', Items_Service_BergcoldSelection::inputs($input(), true)), 'Empty spread stored');
$check(Items_Service_BergcoldSelection::inputs($input(['temperature_spread_K' => '6,5', 'return_degC' => '13,5', 'volume_flow_m3_h' => '4']), true)['temperature_spread_K'] === '6.5', 'Decimal comma not accepted');
foreach([['temperature_spread_K' => '0'], ['temperature_spread_K' => '51'], ['volume_flow_m3_h' => '-1'], ['return_degC' => 'warm'], ['volume_flow_m3_h' => '100001']] as $details) $reject(fn() => Items_Service_BergcoldSelection::inputs($input($details), true), 'Invalid detail accepted: '.json_encode($details));

// Pump design targets: available = gross - internal loss at the design flow; twin pumps and speed control keep the class value.
$pumped = fn(array $extra = [], string $loss = '0.5', array $more = []) => $hydraulics->design($basis('water', $schema->dataset(hydraulicDesignFixture('fixture:pumps', ['FIX-HYD-1'], ['5', '3', '8'], 1, 'operator_specification', hydraulicPumps($loss, $more)))), $input($extra), 22.85);
$r = $pumped();
$classes = array_column($r['pumps']['classes'], null, 'pressure_class');
$check(array_map(fn($c) => $c['available_pressure_bar'], $classes) === ['P2' => 1.5, 'P3' => 2.5, 'P5' => 4.5] && array_column($classes, 'gross_pressure_bar') === [2.0, 3.0, 5.0], 'P2/P3/P5 available pressures');
$check(array_column($classes['P3']['options'], 'option_code') === ['P3', 'D3', 'IP3'] && array_column($classes['P3']['options'], 'arrangement') === ['single', 'twin_standby', 'single'] && array_column($classes['P3']['options'], 'speed_control') === ['fixed', 'fixed', 'variable'], 'Twin and variable-speed pumps not in their pressure class');
$check($r['pumps']['internal_pressure_loss_bar'] === 0.5 && $r['pumps']['status'] === 'not_stated' && $r['pumps']['suggested_class'] === null && $r['pumps']['basis'] === 'design_target', 'Pump result without stated pressure');
// A stated external differential pressure suggests the smallest sufficient class; boundary values included; above all classes: none.
foreach(['0.2' => 'P2', '1.5' => 'P2', '1.51' => 'P3', '2.5' => 'P3', '4.5' => 'P5'] as $pressure => $class) {
	$r = $pumped(['external_pressure_bar' => $pressure]);
	$check($r['pumps']['suggested_class'] === $class && $r['pumps']['status'] === 'covered' && $r['pumps']['required_external_bar'] === (float)$pressure, 'Pressure class for '.$pressure.' bar: '.$r['pumps']['suggested_class']);
}
$r = $pumped(['external_pressure_bar' => '4.6']);
$check($r['pumps']['suggested_class'] === null && $r['pumps']['status'] === 'above_classes' && $r['machine'] === $pumped()['machine'], 'Pressure above all classes');
// Further classes by data only; another internal loss (machine or series) changes every class.
$r = $pumped(['external_pressure_bar' => '5'], '0.5', [(object)['option_code' => 'P6', 'pressure_class' => 'P6', 'gross_pressure_bar' => '6.0', 'arrangement' => 'single', 'speed_control' => 'fixed', 'mounting' => 'external']]);
$check($r['pumps']['suggested_class'] === 'P6' && end($r['pumps']['classes'])['available_pressure_bar'] === 5.5 && end($r['pumps']['classes'])['options'][0]['mounting'] === 'external', 'Pressure class added by data');
$check(array_column($pumped([], '0.7')['pumps']['classes'], 'available_pressure_bar') === [1.3, 2.3, 4.3], 'Internal loss of the profile');
// Pump targets never change the cooling or flow values; a profile without pumps has no pump result.
$check(array_diff_key($pumped(['external_pressure_bar' => '2']), ['pumps' => 1]) === array_diff_key($hydraulics->design($basis(), $input(), 22.85), ['pumps' => 1]) && !isset($hydraulics->design($basis(), $input(), 22.85)['pumps']), 'Pump data changed the hydraulic values');
// Contract: unique codes, one gross pressure per class, positive available pressure, known enumerations, at least one variant.
$variant = fn(array $change) => (object)(array_replace(['option_code' => 'P9', 'pressure_class' => 'P9', 'gross_pressure_bar' => '9', 'arrangement' => 'single', 'speed_control' => 'fixed', 'mounting' => 'factory'], $change));
foreach(['duplicate code' => [$variant(['option_code' => 'P3'])], 'class pressure differs' => [$variant(['pressure_class' => 'P3'])], 'gross not above loss' => [$variant(['gross_pressure_bar' => '0.5'])],
	'gross too high' => [$variant(['gross_pressure_bar' => '51'])], 'unknown arrangement' => [$variant(['arrangement' => 'parallel_doubled'])], 'unknown speed control' => [$variant(['speed_control' => 'auto'])], 'missing mounting' => [(object)['option_code' => 'P9', 'pressure_class' => 'P9', 'gross_pressure_bar' => '9', 'arrangement' => 'single', 'speed_control' => 'fixed']]] as $case => $extra)
	$reject(fn() => $schema->dataset(hydraulicDesignFixture('fixture:bad', ['A'], ['5', '3', '8'], 1, 'operator_specification', hydraulicPumps('0.5', $extra))), 'Invalid pump data accepted: '.$case);
$reject(fn() => $schema->dataset(hydraulicDesignFixture('fixture:bad', ['A'], ['5', '3', '8'], 1, 'operator_specification', (object)['internal_pressure_loss_bar' => '0.5', 'variants' => []])), 'Empty pump variants');
$reject(fn() => $schema->dataset(hydraulicDesignFixture('fixture:bad', ['A'], ['5', '3', '8'], 1, 'operator_specification', (object)['internal_pressure_loss_bar' => '-0.1', 'variants' => hydraulicPumps()->variants])), 'Negative internal loss');
$reject(fn() => $schema->dataset(hydraulicDesignFixture('fixture:bad', ['A'], ['5', '3', '8'], 1, 'operator_specification', (object)['internal_pressure_loss_bar' => '0.5', 'variants' => hydraulicPumps()->variants, 'price' => '100'])), 'Pump price in the design profile');
foreach([['external_pressure_bar' => '0'], ['external_pressure_bar' => '51'], ['external_pressure_bar' => 'hoch']] as $details) $reject(fn() => Items_Service_BergcoldSelection::inputs($input($details), true), 'Invalid pressure accepted: '.json_encode($details));
$check(Items_Service_BergcoldSelection::inputs($input(['external_pressure_bar' => '2,5']), true)['external_pressure_bar'] === '2.5', 'Pressure input');
// The delivered BERGCOLD profile: spread 5 K (3 to 8 K), P2/P3/P5 with 0.5 bar internal loss.
$bergcold = json_decode(file_get_contents(__DIR__.'/../../docs/machine-hydraulic-design-bergcold.json'), false, 64, JSON_THROW_ON_ERROR)->datasets[0];
$bergcold->data->assignment->machine_skus = ['FIX-HYD-1']; $r = $hydraulics->design($basis('water', $schema->dataset($bergcold)), $input(['external_pressure_bar' => '2']), 22.85);
$check(array_column($r['pumps']['classes'], 'available_pressure_bar', 'pressure_class') === ['P2' => 1.5, 'P3' => 2.5, 'P5' => 4.5] && $r['pumps']['suggested_class'] === 'P3' && $r['temperature_spread_K']['default'] === 5.0, 'Delivered BERGCOLD profile');

echo "PASS: hydraulic design values ({$count} assertions)\n";
