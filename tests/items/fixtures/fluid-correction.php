<?php

// Synthetic planning profile with the MAXA HWA1-A reference factors (contract tests only, no machine performance claim).
function fluidCorrectionFixture(string $key = 'fixture:glycol:standard', array $skus = ['FIX-GLY-1'], array $refrigerants = ['R454B'], int $revision = 1): stdClass
{
	$rows = [];
	foreach([['10','-3.2','0.985','1.000','1.02','1.08'],['20','-7.8','0.980','0.990','1.05','1.12'],['30','-14.1','0.970','0.980','1.10','1.22'],['40','-22.3','0.965','0.970','1.14','1.25'],['50','-33.8','0.955','0.965','1.20','1.33']] as [$c,$f,$q,$p,$v,$dp])
		$rows[] = (object)['concentration_percent' => $c, 'freezing_degC' => $f, 'cooling_capacity' => $q, 'power_input' => $p, 'volume_flow' => $v, 'pressure_loss' => $dp];
	return (object)['dataset_key' => $key, 'revision' => $revision, 'dataset_type' => 'machine_fluid_correction', 'schema_version' => 1, 'requested_status' => 'draft',
		'manufacturer_name' => 'Synthetic', 'manufacturer_revision' => 'fixture', 'data_owner' => 'Synthetic test owner',
		'source' => (object)['filename' => 'synthetic-glycol.pdf', 'sha256' => str_repeat('c', 64), 'locator' => 'synthetic table'],
		'data' => (object)['contract_version' => 1, 'usage' => 'planning_estimate', 'title' => 'Synthetic glycol profile', 'reference_series' => (object)['manufacturer' => 'Synthetic', 'series' => 'Fixture', 'refrigerant' => 'R410A', 'source_locator' => 'synthetic table'],
			'mixture' => 'ethylene_glycol_water', 'concentration_basis' => 'mass_fraction', 'reference_basis' => 'water_same_outlet_temperature', 'power_input_basis' => 'unit_power_input', 'temperatures_degC' => null, 'rows' => $rows,
			'freeze_margin_K' => '3', 'fluid_outlet_degC' => (object)['min' => '-10', 'max' => '20'], 'assignment' => (object)['machine_skus' => $skus, 'refrigerants' => $refrigerants], 'missing_evidence' => ['transfer_to_other_series_unconfirmed']]];
}

function fluidMedium(string $percent = '30', string $mixture = 'ethylene_glycol_water', string $basis = 'mass_fraction'): array
{
	return ['mixture' => $mixture, 'concentration_basis' => $basis, 'concentration_percent' => $percent];
}
