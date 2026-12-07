<?php

class Items_Service_Bergcold
{
	public const VERSION = 'bergcold_fixed_approaches_compressor_sums_v1';

	public function catalog(stdClass $catalog): stdClass
	{
		$schema = new Items_Service_TechnicalSchema();
		$c = $schema->fields($catalog, ['format' => ['dewawi-bergcold-assignments'], 'format_version' => 'int', 'ownerid' => 'int', 'catalog_key' => 'key', 'revision' => 'int', 'source' => 'object', 'machines' => 'list:object']);
		if($c->format_version !== 1 || count($c->machines) > 100) throw new InvalidArgumentException('Invalid BERGCOLD catalog version or size');
		$c->source = $schema->source($c->source); $seen = [];
		foreach($c->machines as &$machine) {
			$machine = $schema->fields($machine, ['sku' => 'text', 'manufacturersku' => 'text', 'stage_key' => 'key', 'source_locator' => 'text', 'compressors' => 'list:object'], ['circuit_count' => 'int', 'circuit_source_locator' => 'text']);
			if(isset($machine->circuit_count) !== isset($machine->circuit_source_locator) || ($machine->circuit_count ?? 1) > 100) throw new InvalidArgumentException('Verified BERGCOLD circuit count requires a source');
			$key = Items_Service_TechnicalJson::encode([$machine->sku, $machine->stage_key]);
			if(isset($seen[$key])) throw new InvalidArgumentException('Ambiguous BERGCOLD machine assignment');
			$seen[$key] = true; $instances = [];
			if(!$machine->compressors || count($machine->compressors) > 100) throw new InvalidArgumentException('BERGCOLD compressor assignment missing or oversized');
			foreach($machine->compressors as &$compressor) {
				$compressor = $schema->fields($compressor, ['instance_key' => 'key', 'sku' => 'text', 'manufacturersku' => 'text', 'polynomial' => 'object', 'condition_set' => 'text', 'source_locator' => 'text']);
				$compressor->polynomial = $schema->fields($compressor->polynomial, ['dataset_key' => 'key', 'revision' => 'int', 'sha256' => 'hash']);
				if(isset($instances[$compressor->instance_key])) throw new InvalidArgumentException('Duplicate BERGCOLD compressor instance');
				$instances[$compressor->instance_key] = true;
			}
			unset($compressor);
		}
		unset($machine);
		return $c;
	}

	public function input(stdClass $request): stdClass
	{
		$input = (new Items_Service_TechnicalSchema())->fields($request, ['machine_sku' => 'text', 'stage_key' => 'key', 'operating_mode' => ['cooling'], 'water_outlet_degC' => 'number', 'ambient_degC' => 'number'], ['compressor_contexts' => 'object']);
		foreach(['water_outlet_degC', 'ambient_degC'] as $field) {
			$value = $input->$field;
			if((float)$value <= -273.15) throw new InvalidArgumentException('Invalid BERGCOLD temperatures');
			if(Items_Service_TechnicalJson::decimal(json_encode((float)$value, JSON_THROW_ON_ERROR)) !== $value) throw new InvalidArgumentException('BERGCOLD temperature precision exceeds binary64 input');
		}
		return $input;
	}

	public function assignment(stdClass $catalog, stdClass $input): stdClass
	{
		foreach($catalog->machines as $machine) if($machine->sku === $input->machine_sku && $machine->stage_key === $input->stage_key) return $machine;
		throw new InvalidArgumentException('BERGCOLD machine or stage assignment missing');
	}

	public function point(stdClass $input): stdClass
	{
		return (new Items_Service_CompressorPolynomial())->point((object)['Te_degC' => json_encode((float)$input->water_outlet_degC - 5.0, JSON_THROW_ON_ERROR), 'Tc_degC' => json_encode((float)$input->ambient_degC + 15.0, JSON_THROW_ON_ERROR), 'temperature_unit' => 'degC']);
	}

	// The callback must supply the existing authorized D3 evaluation for each pinned article/curve.
	public function evaluate(stdClass $catalog, stdClass $request, callable $compressor, string $mode = 'technical'): array
	{
		if(!in_array($mode, ['technical', 'mathematical_reference'], true)) throw new InvalidArgumentException('Unknown BERGCOLD evaluation mode');
		$catalog = $this->catalog($catalog); $input = $this->input($request); $machine = $this->assignment($catalog, $input);
		$point = $this->point($input);
		$contexts = (array)($input->compressor_contexts ?? new stdClass());
		if(array_diff(array_keys($contexts), array_column($machine->compressors, 'instance_key'))) throw new InvalidArgumentException('BERGCOLD context requires an assigned compressor instance');
		foreach($contexts as $context) if(!$context instanceof stdClass) throw new InvalidArgumentException('Invalid BERGCOLD compressor context');
		$instances = []; $reasons = ['fixed_temperature_approaches_are_assumptions', 'machine_performance_not_released', 'auxiliary_power_unknown']; $violations = [];
		foreach($machine->compressors as $entry) {
			$evaluation = $compressor($entry, $point, $contexts[$entry->instance_key] ?? null);
			$instances[$entry->instance_key] = ['assignment' => $entry, 'evaluation' => $evaluation];
			foreach($evaluation['reasons'] as $reason) $reasons[] = $entry->instance_key.':'.$reason;
			foreach($evaluation['violations'] ?? [] as $reason) if($reason !== 'operating_context_required') $violations[] = $entry->instance_key.':'.$reason;
			if(($evaluation['operating_region']['status'] ?? null) === 'outside') $violations[] = $entry->instance_key.':outside_operating_envelope';
		}
		$sums = (new Items_Service_MachineStage())->aggregate(array_column($instances, 'evaluation'), $mode === 'mathematical_reference');
		if($mode === 'mathematical_reference') $reasons[] = 'mathematical_reference_only';
		return ['result_version' => 1, 'calculation_version' => self::VERSION, 'compressor_calculation_version' => Items_Service_CompressorPolynomial::VERSION, 'evaluation_mode' => $mode,
			'scope' => 'bergcold_fixed_approaches_compressor_contributions_only', 'status' => $violations ? 'unsuitable' : 'review_required', 'eligible' => false,
			'technical_machine_status' => 'not_released', 'inputs' => $input, 'point' => $point, 'approaches_K' => ['water' => 5, 'air' => 15],
			'catalog' => ['catalog_key' => $catalog->catalog_key, 'revision' => $catalog->revision, 'ownerid' => $catalog->ownerid, 'source' => $catalog->source, 'sha256' => hash('sha256', Items_Service_TechnicalJson::encode($catalog))],
			'assignment' => $machine, 'compressors' => $instances, 'compressor_sums' => $sums,
			'useful_machine_cooling_capacity' => ['status' => 'not_available', 'value' => null, 'unit' => 'kW'],
			'violations' => array_values(array_unique($violations)), 'reasons' => array_values(array_unique(array_merge($reasons, $sums['reasons'])))];
	}
}
