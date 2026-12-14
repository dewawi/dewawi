<?php

foreach(['TechnicalJson','TechnicalSchema','FluidHydraulicSchema','FluidProperties','FluidCorrection'] as $class) require_once __DIR__.'/../../application/modules/items/services/'.$class.'.php';
require_once __DIR__.'/fixtures/fluid-correction.php';
$count = 0; $check = function(bool $ok, string $message) use (&$count): void { $count++; if(!$ok) throw new RuntimeException($message); };
$reject = function(callable $work, string $message) use ($check): void { try { $work(); } catch(InvalidArgumentException|DomainException $e) { $check(true, $message); return; } throw new RuntimeException('Expected rejection: '.$message); };
$near = fn($a, $b, $tol = 1e-9) => $a !== null && abs($a - $b) <= $tol; $clone = fn($v) => unserialize(serialize($v));
$schema = new Items_Service_TechnicalSchema(); $core = new Items_Service_FluidCorrection();
$record = $schema->dataset(fluidCorrectionFixture()); $d = $record->data; $identity = ['id' => 1, 'dataset_key' => $record->dataset_key, 'revision' => 1, 'payload_sha256' => str_repeat('a', 64), 'status' => 'draft'];

// Exact nodes and the documented 35 percent interpolation contract.
foreach(['10' => [0.985,1.0,1.02,1.08,-3.2], '30' => [0.97,0.98,1.10,1.22,-14.1], '50' => [0.955,0.965,1.20,1.33,-33.8]] as $c => $expected) {
	$v = $core->factors($d, (string)$c, '7');
	$check($near($v['factors']['cooling_capacity'], $expected[0]) && $near($v['factors']['power_input'], $expected[1]) && $near($v['factors']['volume_flow'], $expected[2]) && $near($v['factors']['pressure_loss'], $expected[3]) && $near($v['freezing_degC'], $expected[4]), 'Exact node '.$c);
}
$v = $core->factors($d, '35', '7')['factors'];
$check($near($v['cooling_capacity'], 0.9675) && $near($v['power_input'], 0.975) && $near($v['volume_flow'], 1.12) && $near($v['pressure_loss'], 1.235), '35 percent interpolation');
$check($near($core->factors($d, '25', '7')['freezing_degC'], -10.95), 'Freezing interpolation');
foreach(['9.99', '50.0001', '0', '100'] as $c) $reject(fn() => $core->factors($d, $c, '7'), 'Concentration extrapolation '.$c);

// Reference capacity correction: 22.85 kW water reference, 30 % -> 22.1645 kW.
$r = $core->apply($record, $identity, fluidMedium('30'), '7', 22.85, 6.1);
$check($r['status'] === 'calculated' && $near($r['cooling_capacity_kW'], 22.1645, 1e-9), '30 percent corrected capacity');
$check($near($r['cooling_capacity_kW'] - 20, 2.1645, 1e-9) && $near(($r['cooling_capacity_kW'] - 20) / 20 * 100, 10.8225, 1e-9), '30 percent reserve');
$check($r['reference']['cooling_capacity_kW'] === 22.85 && $r['reference']['power_input_kW'] === 6.1 && $r['level'] === 'planning', 'Reference values kept separately');
$check($r['power_input_kW'] === null && $r['applied']['power_input'] === false && $near($r['factors']['power_input'], 0.98), 'Unit power factor applied to compressor input');
$check(in_array('preliminary_fluid_correction', $r['open_checks'], true) && in_array('fluid_correction_not_confirmed', $r['open_checks'], true) && in_array('transfer_to_other_series_unconfirmed', $r['open_checks'], true), 'Open checks missing');
$check($r['profile']['dataset_key'] === 'fixture:glycol:standard' && $r['profile']['revision'] === 1 && $r['profile']['source']['sha256'] === str_repeat('c', 64), 'Profile identity missing');
$compressor = $clone($record); $compressor->data->power_input_basis = 'compressor_power_input';
$r = $core->apply($compressor, $identity, fluidMedium('35'), '7', 22.85, 6.1);
$check($near($r['power_input_kW'], 6.1 * 0.975) && $r['applied']['power_input'] === true && $near($r['cooling_capacity_kW'], 22.85 * 0.9675), 'Compressor power factor');
$check(!array_key_exists('compressor_cop', $r), 'COP formed by correction');
$approved = $core->apply($record, ['status' => 'approved'] + $identity, fluidMedium(), '7', 22.85, 6.1);
$check($approved['level'] === 'planning', 'Planning profile treated as confirmed');
$confirmed = $clone($record); $confirmed->data->usage = 'technically_confirmed';
$check($core->apply($confirmed, ['status' => 'approved'] + $identity, fluidMedium(), '7', 22.85, 6.1)['level'] === 'confirmed' && $core->apply($confirmed, $identity, fluidMedium(), '7', 22.85, 6.1)['level'] === 'planning', 'Confirmation needs an approved confirmed profile');

// Every unknown or unsuitable input blocks the profile with a reason instead of a substitute value.
$blocked = function(stdClass $profile, array $medium, string $outlet, string $reason) use ($core, $identity, $check): void {
	$r = $core->apply($profile, $identity, $medium, $outlet, 22.85, 6.1);
	$check($r['status'] === 'unavailable' && in_array($reason, $r['reasons'], true) && !isset($r['cooling_capacity_kW']), 'Expected '.$reason.' got '.implode(',', $r['reasons']));
};
$blocked($record, fluidMedium('30', 'propylene_glycol_water'), '7', 'fluid_correction_mixture_mismatch');
$blocked($record, fluidMedium('30', 'ethylene_glycol_water', 'volume_fraction'), '7', 'fluid_correction_basis_mismatch');
$blocked($record, fluidMedium('55'), '7', 'fluid_correction_concentration_outside_profile');
$blocked($record, fluidMedium('5'), '7', 'fluid_correction_concentration_outside_profile');
$blocked($record, fluidMedium('30'), '21', 'fluid_correction_temperature_outside_profile');
$blocked($record, fluidMedium('10'), '-1', 'fluid_correction_freezing_limit_violated');
$blocked($record, fluidMedium('10'), '-0.21', 'fluid_correction_freezing_limit_violated');
$check($core->apply($record, $identity, fluidMedium('10'), '-0.19', 22.85, 6.1)['status'] === 'calculated', 'Freeze margin boundary');
foreach(['mixture' => 'fluid_correction_mixture_unknown', 'concentration_basis' => 'fluid_correction_basis_unknown', 'reference_basis' => 'fluid_correction_reference_basis_unknown', 'freeze_margin_K' => 'fluid_correction_freezing_limit_unknown'] as $field => $reason) { $p = $clone($record); $p->data->$field = null; $blocked($p, fluidMedium(), '7', $reason); }
$p = $clone($record); $p->data->fluid_outlet_degC = null; $blocked($p, fluidMedium(), '7', 'fluid_correction_temperature_limits_unknown');
$p = $clone($record); $p->data->reference_basis = 'water_same_mean_temperature'; $blocked($p, fluidMedium(), '7', 'fluid_correction_reference_basis_unsupported');
$p = $clone($record); $p->data->rows[2]->cooling_capacity = null; $blocked($p, fluidMedium('30'), '7', 'fluid_correction_capacity_factor_unknown'); $blocked($p, fluidMedium('35'), '7', 'fluid_correction_capacity_factor_unknown');
$check($core->apply($p, $identity, fluidMedium('20'), '7', 22.85, 6.1)['status'] === 'calculated', 'Unknown cell blocked an unrelated interval');
$p = $clone($record); $p->data->rows[2]->freezing_degC = null; $blocked($p, fluidMedium('30'), '7', 'fluid_correction_freezing_limit_unknown');
$p = $clone($record); $p->data->usage = 'synthetic_test_only'; $blocked($p, fluidMedium(), '7', 'fluid_correction_synthetic_only');
$p = $clone($record); $p->blockers = ['source_dispute']; $blocked($p, fluidMedium(), '7', 'fluid_correction_blocked');
$p = $clone($record); $p->data->rows[2]->volume_flow = null; $r = $core->apply($p, $identity, fluidMedium('30'), '7', 22.85, 6.1);
$check($r['status'] === 'calculated' && $r['factors']['volume_flow'] === null, 'Unknown hydraulic factor invented or blocking');

// Optional temperature axis: bilinear, complete grid, no extrapolation.
$t = $clone(fluidCorrectionFixture()); $t->data->temperatures_degC = ['0', '10']; $rows = [];
foreach($t->data->rows as $row) foreach(['0' => 0.0, '10' => 0.01] as $temperature => $offset) { $r = clone $row; $r->fluid_outlet_degC = $temperature; $r->cooling_capacity = (string)((float)$row->cooling_capacity + $offset); $rows[] = $r; }
$t->data->rows = $rows; $t = $schema->dataset($t);
$check($near($core->factors($t->data, '35', '5')['factors']['cooling_capacity'], 0.9725), 'Bilinear temperature interpolation');
$check($near($core->factors($t->data, '30', '10')['factors']['cooling_capacity'], 0.98), 'Exact temperature node');
$reject(fn() => $core->factors($t->data, '30', '11'), 'Temperature extrapolation');
$check($core->apply($t, $identity, fluidMedium(), '11', 22.85, 6.1)['status'] === 'unavailable', 'Temperature axis ignored');

// Contract validation.
$invalid = ['version' => fn($p) => $p->data->contract_version = 2, 'usage' => fn($p) => $p->data->usage = 'released', 'mixture' => fn($p) => $p->data->mixture = 'brine', 'factor_zero' => fn($p) => $p->data->rows[0]->cooling_capacity = '0',
	'factor_negative' => fn($p) => $p->data->rows[0]->cooling_capacity = '-1', 'order' => fn($p) => [$p->data->rows[0], $p->data->rows[1]] = [$p->data->rows[1], $p->data->rows[0]], 'duplicate' => fn($p) => $p->data->rows[1]->concentration_percent = '10',
	'over_100' => fn($p) => $p->data->rows[4]->concentration_percent = '101', 'empty' => fn($p) => $p->data->rows = [], 'unknown_field' => fn($p) => $p->data->formula = 'x*0.97', 'unknown_row_field' => fn($p) => $p->data->rows[0]->eval = '1',
	'skus_without_refrigerant' => fn($p) => $p->data->assignment->refrigerants = [], 'duplicate_sku' => fn($p) => $p->data->assignment->machine_skus = ['A', 'A'], 'range' => fn($p) => $p->data->fluid_outlet_degC = (object)['min' => '10', 'max' => '0'],
	'temperature_without_axis' => fn($p) => $p->data->rows[0]->fluid_outlet_degC = '7', 'file_ref' => fn($p) => $p->file_ref = (object)['itemid' => 1, 'revision' => 1, 'sha256' => str_repeat('d', 64)], 'missing_factor_key' => function($p) { unset($p->data->rows[0]->pressure_loss); }];
foreach($invalid as $case => $change) { $p = fluidCorrectionFixture(); $change($p); $reject(fn() => $schema->dataset($p), 'Invalid contract '.$case); }
$p = $clone(fluidCorrectionFixture()); $p->data->temperatures_degC = ['0', '10']; $reject(fn() => $schema->dataset($p), 'Incomplete temperature grid');

// Approval readiness: planning profiles and open evidence are never released.
$check(in_array('planning_profile_not_releasable', $core->readiness($d), true) && in_array('transfer_to_other_series_unconfirmed', $core->readiness($d), true), 'Planning profile releasable');
$c = $clone($d); $c->usage = 'technically_confirmed'; $c->missing_evidence = []; $c->power_input_basis = 'compressor_power_input';
$check($core->readiness($c) === [], 'Complete confirmed profile not releasable: '.implode(',', $core->readiness($c)));
$c->assignment->machine_skus = []; $check($core->readiness($c) === ['fluid_correction_unassigned'], 'Unassigned profile releasable');

// The delivered MAXA reference keeps its open points visible and cannot be imported with the checksum placeholder.
$bundle = json_decode(file_get_contents(__DIR__.'/../../docs/machine-fluid-correction-reference.json'));
$reference = $bundle->datasets[0];
$reject(fn() => $schema->dataset($clone($reference)), 'Checksum placeholder accepted');
$filled = $clone($reference); $filled->source->sha256 = str_repeat('e', 64); $filled = $schema->dataset($filled);
$check($filled->data->mixture === null && $filled->data->concentration_basis === null && $filled->data->power_input_basis === null && $filled->data_owner === null && $filled->data->assignment->machine_skus === [], 'Reference claims unconfirmed data');
$check($bundle->production_import_allowed === false && $filled->data->reference_series->refrigerant === 'R410A', 'Reference release scope');
$v = $core->factors($filled->data, '35', '7')['factors'];
$check($near($v['cooling_capacity'], 0.9675) && $near($v['power_input'], 0.975) && $near($v['volume_flow'], 1.12) && $near($v['pressure_loss'], 1.235), 'Reference 35 percent interpolation');
$r = $core->apply($filled, $identity, fluidMedium(), '7', 22.85, 6.1);
$check($r['status'] === 'unavailable' && !array_diff(['fluid_correction_mixture_unknown', 'fluid_correction_basis_unknown', 'fluid_correction_reference_basis_unknown', 'fluid_correction_temperature_limits_unknown', 'fluid_correction_freezing_limit_unknown'], $r['reasons']), 'Reference profile calculated with unknown data');

// The delivered planning profiles calculate after a one-time machine assignment, separately per glycol and by mass only.
$planning = json_decode(file_get_contents(__DIR__.'/../../docs/machine-fluid-correction-glycol-planning.json'));
$check(!isset($planning->production_import_allowed) && count($planning->datasets) === 2, 'Planning bundle release scope');
$profiles = [];
foreach($planning->datasets as $dataset) {
	$check($dataset->data->assignment->machine_skus === [] && $dataset->data->usage === 'planning_estimate', 'Planning profile ships with machines or as confirmed data');
	$dataset->data->assignment->machine_skus = ['FIX-GLY-1']; $profiles[$dataset->data->mixture] = $schema->dataset($dataset);
}
$eg = $profiles['ethylene_glycol_water']; $pg = $profiles['propylene_glycol_water'];
$medium = fn($mixture, $percent) => fluidMedium($percent, $mixture);
$r = $core->apply($eg, $identity, $medium('ethylene_glycol_water', '30'), '7', 22.85, 6.1);
$check($r['status'] === 'calculated' && $near($r['cooling_capacity_kW'], 22.85 * 0.976) && $near($r['power_input_kW'], 6.1 * 0.996) && $r['level'] === 'planning' && $r['factors']['volume_flow'] === null && $near($r['factors']['pressure_loss'], 1.135), 'Ethylene glycol planning profile');
$r = $core->apply($pg, $identity, $medium('propylene_glycol_water', '35'), '7', 22.85, 6.1);
$check($r['status'] === 'calculated' && $near($r['cooling_capacity_kW'], 22.85 * 0.95) && $near($r['power_input_kW'], 6.1 * 0.986), 'Propylene glycol planning profile');
$r = $core->apply($pg, $identity, $medium('propylene_glycol_water', '32.5'), '7', 22.85, 6.1);
$check($near($r['factors']['cooling_capacity'], 0.955) && $near($core->factors($pg->data, '32.5', '7')['freezing_degC'], -14.55), 'Propylene glycol interpolation');
// Freezing limits differ per glycol: Airedale prints one table for both; each row keeps the warmer glycol-specific value.
$check($near($core->factors($eg->data, '30', '7')['freezing_degC'], -14.1) && $near($core->factors($pg->data, '30', '7')['freezing_degC'], -12.7) && $near($core->factors($pg->data, '50', '7')['freezing_degC'], -32.7), 'Glycol-specific freezing points');
$check($core->apply($pg, $identity, $medium('propylene_glycol_water', '30'), '-7.7', 22.85, 6.1)['status'] === 'calculated' && in_array('fluid_correction_freezing_limit_violated', $core->apply($pg, $identity, $medium('propylene_glycol_water', '30'), '-7.8', 22.85, 6.1)['reasons'], true), 'Propylene glycol freeze margin');
$check(in_array('fluid_correction_mixture_mismatch', $core->apply($eg, $identity, $medium('propylene_glycol_water', '30'), '7', 22.85, 6.1)['reasons'], true) && in_array('fluid_correction_basis_mismatch', $core->apply($eg, $identity, fluidMedium('30', 'ethylene_glycol_water', 'volume_fraction'), '7', 22.85, 6.1)['reasons'], true), 'Planning profile used for another medium');
$check(in_array('fluid_correction_concentration_outside_profile', $core->apply($eg, $identity, $medium('ethylene_glycol_water', '4'), '7', 22.85, 6.1)['reasons'], true) && in_array('fluid_correction_temperature_outside_profile', $core->apply($eg, $identity, $medium('ethylene_glycol_water', '30'), '21', 22.85, 6.1)['reasons'], true), 'Planning profile extrapolated');
$check(!array_diff(['planning_profile_not_releasable', 'transfer_to_bergcold_r454b_unconfirmed', 'source_rights_unconfirmed'], $core->readiness($eg->data)) && !in_array('fluid_correction_incomplete', $core->readiness($eg->data), true), 'Planning profile readiness');
echo "PASS: $count fluid correction contract, interpolation, reference and planning profile assertions\n";
