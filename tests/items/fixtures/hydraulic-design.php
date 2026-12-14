<?php

// Synthetic machine design targets (contract tests only): temperature spread 5 K (3 to 8 K).
function hydraulicDesignFixture(string $key = 'fixture:hydraulic:design', array $skus = ['FIX-HYD-1'], array $spread = ['5', '3', '8'], int $revision = 1, string $usage = 'operator_specification'): stdClass
{
	return (object)['dataset_key' => $key, 'revision' => $revision, 'dataset_type' => 'machine_hydraulic_design', 'schema_version' => 1, 'requested_status' => 'draft',
		'manufacturer_name' => null, 'manufacturer_revision' => null, 'data_owner' => 'Synthetic test owner',
		'source' => (object)['filename' => 'synthetic-design-targets.txt', 'sha256' => str_repeat('d', 64), 'locator' => 'synthetic operator targets'],
		'data' => (object)['contract_version' => 1, 'usage' => $usage, 'title' => 'Synthetic design targets',
			'temperature_spread_K' => (object)['default' => $spread[0], 'min' => $spread[1], 'max' => $spread[2]], 'assignment' => (object)['machine_skus' => $skus], 'missing_evidence' => []]];
}

// The delivered fluid property tables (water, ethylene and propylene glycol).
function fluidPropertiesBundle(): stdClass
{
	return json_decode(file_get_contents(__DIR__.'/../../../docs/fluid-properties-water-glycol.json'), false, 64, JSON_THROW_ON_ERROR);
}
