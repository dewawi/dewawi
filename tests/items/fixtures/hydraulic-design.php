<?php

// Synthetic machine design targets (contract tests only): temperature spread 5 K (3 to 8 K).
function hydraulicDesignFixture(string $key = 'fixture:hydraulic:design', array $skus = ['FIX-HYD-1'], array $spread = ['5', '3', '8'], int $revision = 1, string $usage = 'operator_specification', ?stdClass $pumps = null): stdClass
{
	$data = (object)['contract_version' => 1, 'usage' => $usage, 'title' => 'Synthetic design targets',
		'temperature_spread_K' => (object)['default' => $spread[0], 'min' => $spread[1], 'max' => $spread[2]], 'assignment' => (object)['machine_skus' => $skus], 'missing_evidence' => []];
	if($pumps !== null) $data->pumps = $pumps;
	return (object)['dataset_key' => $key, 'revision' => $revision, 'dataset_type' => 'machine_hydraulic_design', 'schema_version' => 1, 'requested_status' => 'draft',
		'manufacturer_name' => null, 'manufacturer_revision' => null, 'data_owner' => 'Synthetic test owner',
		'source' => (object)['filename' => 'synthetic-design-targets.txt', 'sha256' => str_repeat('d', 64), 'locator' => 'synthetic operator targets'], 'data' => $data];
}

// Pump design targets as specified for E2C.2b: P2/P3/P5 gross 2/3/5 bar, internal loss 0.5 bar; twin pumps (standby) and a
// variable-speed P3 offer the pressure of their class. Further classes (e.g. P6) are added as data only.
function hydraulicPumps(string $loss = '0.5', array $extra = []): stdClass
{
	$variant = fn(string $code, string $class, string $gross, string $arrangement = 'single', string $speed = 'fixed') => (object)['option_code' => $code, 'pressure_class' => $class, 'gross_pressure_bar' => $gross, 'arrangement' => $arrangement, 'speed_control' => $speed, 'mounting' => 'factory'];
	return (object)['internal_pressure_loss_bar' => $loss, 'variants' => array_merge([$variant('P2', 'P2', '2.0'), $variant('P3', 'P3', '3.0'), $variant('P5', 'P5', '5.0'),
		$variant('D2', 'P2', '2.0', 'twin_standby'), $variant('D3', 'P3', '3.0', 'twin_standby'), $variant('D5', 'P5', '5.0', 'twin_standby'), $variant('IP3', 'P3', '3.0', 'single', 'variable')], $extra)];
}

// The delivered fluid property tables (water, ethylene and propylene glycol).
function fluidPropertiesBundle(): stdClass
{
	return json_decode(file_get_contents(__DIR__.'/../../../docs/fluid-properties-water-glycol.json'), false, 64, JSON_THROW_ON_ERROR);
}
