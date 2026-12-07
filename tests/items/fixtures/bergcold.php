<?php

// Entirely synthetic assignments; no production machine equipment is asserted.
function bergcoldCatalog(array $curves): stdClass
{
	$compressors = [];
	foreach($curves as $index => $curve) $compressors[] = (object)['instance_key' => 'compressor'.($index + 1), 'sku' => 'SYNTHETIC-compressor', 'manufacturersku' => 'SYNTHETIC-compressor',
		'polynomial' => (object)['dataset_key' => $curve['key'], 'revision' => $curve['revision'], 'sha256' => $curve['sha256']], 'condition_set' => 'standard', 'source_locator' => 'synthetic instance '.($index + 1)];
	return (object)['format' => 'dewawi-bergcold-assignments', 'format_version' => 1, 'ownerid' => 100, 'catalog_key' => 'fixture:bergcold', 'revision' => 1, 'source' => technicalSource(),
		'machines' => [(object)['sku' => 'SYNTHETIC-machine', 'manufacturersku' => 'SYNTHETIC-machine', 'stage_key' => 'full', 'source_locator' => 'synthetic full stage', 'compressors' => $compressors]]];
}

function bergcoldRequest(): stdClass
{
	return (object)['machine_sku' => 'SYNTHETIC-machine', 'stage_key' => 'full', 'operating_mode' => 'cooling', 'water_outlet_degC' => '10', 'ambient_degC' => '35'];
}

function bergcoldPolynomial(string $key, string $cooling, string $power): stdClass
{
	$r = technicalPolynomial(); $r->dataset_key = $key; $r->data->model = 'SYNTHETIC-compressor'; $r->data->condition_set = 'standard';
	$r->data->quantities = (object)[];
	foreach(['cooling_capacity' => $cooling, 'power_input' => $power] as $quantity => $constant) {
		$r->data->quantities->$quantity = (object)['unit' => 'kW', 'coefficients_C0_to_C9' => array_merge([$constant, $quantity === 'cooling_capacity' ? '0.1' : '0', $quantity === 'power_input' ? '0.01' : '0'], array_fill(0, 7, '0')), 'source_range' => 'synthetic'];
	}
	return $r;
}

function bergcoldContext(stdClass $record): stdClass
{
	return (object)['manufacturer_name' => $record->manufacturer_name, 'manufacturer_revision' => $record->manufacturer_revision, 'model' => $record->data->model,
		'refrigerant' => $record->data->refrigerant, 'conditions' => clone $record->data->conditions, 'temperature_basis' => clone $record->data->temperature_basis, 'electrical' => clone $record->data->electrical];
}
