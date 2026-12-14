<?php

class Items_Service_BergcoldSelection
{
	public const VERSION = 'bergcold_comparison_absolute_deviation_v1';
	public const MAX_EVIDENCE_BYTES = 65536;

	public static function inputs(array $values, bool $allowUnusablePoint = false): array
	{
		foreach($values as &$value) {
			if(!is_string($value) && !is_int($value)) throw new InvalidArgumentException('Invalid BERGCOLD input');
			$value = str_replace(',', '.', trim((string)$value));
		}
		unset($value);
		// Water has no medium fields, so its inputs and evidence stay unchanged; a water-glycol mixture names all three.
		$optional = ['fluid_mixture' => Items_Service_FluidCorrection::MIXTURES, 'fluid_concentration_basis' => Items_Service_FluidCorrection::BASES, 'fluid_concentration_percent' => 'positive'];
		// Optional hydraulic details (only when stated): they change the hydraulic design values, never the cooling calculation.
		$hydraulic = ['temperature_spread_K' => 'positive', 'return_degC' => 'number', 'volume_flow_m3_h' => 'positive', 'external_pressure_bar' => 'positive'];
		$input = (new Items_Service_TechnicalSchema())->fields((object)$values, ['water_outlet_degC' => 'number', 'ambient_degC' => 'number', 'required_cooling_kW' => 'positive'], $optional + $hydraulic);
		foreach(['temperature_spread_K' => 50, 'return_degC' => 200, 'volume_flow_m3_h' => 100000, 'external_pressure_bar' => 50] as $field => $limit) if(isset($input->$field) && abs((float)$input->$field) > $limit) throw new InvalidArgumentException('BERGCOLD hydraulic input outside range');
		$medium = array_intersect_key((array)$input, $optional);
		if($medium && (count($medium) !== 3 || Items_Service_TechnicalJson::compareDecimal($medium['fluid_concentration_percent'], '100') > 0)) throw new InvalidArgumentException('Incomplete BERGCOLD medium');
		$core = new Items_Service_Bergcold();
		$request = $core->input((object)['machine_sku' => 'validation', 'stage_key' => 'validation', 'operating_mode' => 'cooling', 'water_outlet_degC' => $input->water_outlet_degC, 'ambient_degC' => $input->ambient_degC]);
		if(!$allowUnusablePoint) $core->point($request);
		return (array)$input;
	}

	// The water-glycol mixture of validated inputs, or null for water.
	public static function medium(array $input): ?array
	{
		if(!isset($input['fluid_mixture'])) return null;
		return ['mixture' => $input['fluid_mixture'], 'concentration_basis' => $input['fluid_concentration_basis'], 'concentration_percent' => $input['fluid_concentration_percent']];
	}

	public function compare(stdClass $catalog, array $values, ?callable $evaluate = null): array
	{
		$technical = new Items_Service_TechnicalDataset(); $owner = $technical->fileContext(true)['owner'];
		$catalog = (new Items_Service_Bergcold())->catalog($catalog); $input = self::inputs($values);
		if($owner !== $catalog->ownerid) throw new RuntimeException('BERGCOLD catalog owner access denied', 403);
		$result = ['method' => 'bergcold', 'eligible' => false, 'inputs' => $input, 'candidates' => [], 'rejected' => [], 'ranking' => self::VERSION];
		foreach($catalog->machines as $machine) {
			try {
				$request = $this->request($machine, $input);
				$evaluation = $evaluate ? $evaluate($catalog, $request, self::medium($input)) : $technical->evaluateBergcold($catalog, $request, 'mathematical_reference', null, self::medium($input));
				$candidate = $this->candidate($evaluation, $input);
				if($candidate === null) $result['rejected'][] = ['sku' => $machine->sku, 'stage_key' => $machine->stage_key, 'reasons' => $evaluation['reasons']];
				else $result['candidates'][] = $candidate;
			} catch(RuntimeException|InvalidArgumentException $e) {
				$result['rejected'][] = ['sku' => $machine->sku, 'stage_key' => $machine->stage_key, 'reasons' => ['assignment_or_revision_unavailable']];
			}
		}
		$result['candidates'] = $this->rank($result['candidates']);
		return $result;
	}

	public function rank(array $candidates): array
	{
		usort($candidates, static fn($a, $b) => abs($a['deviation_kW']) <=> abs($b['deviation_kW']) ?: ($a['deviation_kW'] < 0) <=> ($b['deviation_kW'] < 0) ?: strcmp($a['machine']['sku'], $b['machine']['sku']) ?: strcmp($a['stage_key'], $b['stage_key']));
		return $candidates;
	}

	public function request(stdClass $machine, array $input): stdClass
	{
		return (object)['machine_sku' => $machine->sku, 'stage_key' => $machine->stage_key, 'operating_mode' => 'cooling', 'water_outlet_degC' => $input['water_outlet_degC'], 'ambient_degC' => $input['ambient_degC']];
	}

	public function candidate(array $evaluation, array $input): ?array
	{
		if((new Items_Service_TechnicalDataset())->ownerForRead() !== $evaluation['catalog']['ownerid']) throw new RuntimeException('BERGCOLD owner access denied', 403);
		$article = $evaluation['machine_article'];
		$item = (new Items_Model_DbTable_Item())->setClientId($evaluation['catalog']['ownerid'])->getById($article['id']);
		if(!$item) throw new RuntimeException('BERGCOLD article unavailable');
		$price = $item['price'] === null ? null : (float)$item['price']; $currency = (string)$item['currency'];
		$currencyValid = $currency !== '' && Zend_Db_Table::getDefaultAdapter()->fetchOne('SELECT id FROM currency WHERE clientid = ? AND code = ? AND deleted = 0 LIMIT 1', [$evaluation['catalog']['ownerid'], $currency]);
		$commercial = ['status' => 'review_required', 'base_price' => $price !== null && $price > 0 && $currencyValid ? (string)$item['price'] : null, 'currency' => $price !== null && $price > 0 && $currencyValid ? $currency : null];
		return $this->describe($evaluation, $input, $item, $commercial);
	}

	// Callers provide an already authorized article and commercial projection.
	public function describe(array $evaluation, array $input, array $item, array $commercial): ?array
	{
		$sums = $evaluation['compressor_sums'];
		foreach(['cooling_capacity', 'power_input', 'compressor_cop'] as $key) if($sums[$key]['status'] !== 'calculated') return null;
		$article = $evaluation['machine_article'];
		if($item['sku'] !== $article['sku'] || $item['manufacturersku'] !== $article['manufacturersku']) throw new RuntimeException('BERGCOLD article unavailable');
		// Another medium is compared with its corrected capacity only; without a usable correction the machine is not a candidate.
		$medium = self::medium($input); $correction = $evaluation['fluid_correction'] ?? null;
		if($medium !== null && (($correction['status'] ?? null) !== 'calculated' || $correction['medium'] !== $medium)) return null;
		$capacity = $medium === null ? $sums['cooling_capacity']['value'] : $correction['cooling_capacity_kW'];
		$deviation = $capacity - (float)$input['required_cooling_kW'];
		$percent = $deviation / (float)$input['required_cooling_kW'] * 100;
		if(!is_finite($percent)) throw new InvalidArgumentException('BERGCOLD required capacity outside comparison range');
		$compressors = [];
		foreach($evaluation['compressors'] as $key => $instance) {
			$e = $instance['evaluation'];
			$compressors[$key] = ['article' => $e['article'], 'package' => $e['package'], 'curve' => $e['curve'], 'conditions' => $e['conditions'], 'temperature_basis' => $e['temperature_basis'], 'electrical' => $e['electrical'], 'operating_region' => $e['operating_region'], 'reasons' => $e['reasons'], 'quantities' => array_intersect_key($e['calculation']['quantities'], array_flip(['cooling_capacity', 'power_input'])), 'compressor_cop' => $e['calculation']['compressor_cop']];
		}
		$candidate = ['version' => 1, 'ranking' => self::VERSION, 'calculation_version' => $evaluation['calculation_version'], 'compressor_calculation_version' => $evaluation['compressor_calculation_version'],
			'inputs' => $input, 'approaches_K' => $evaluation['approaches_K'], 'point' => $evaluation['point'], 'catalog' => $evaluation['catalog'],
			'machine' => $article + ['title' => (string)$item['title']], 'stage_key' => $evaluation['assignment']->stage_key, 'stage_source_locator' => $evaluation['assignment']->source_locator,
			'compressor_count' => count($compressors), 'circuit_count' => $evaluation['assignment']->circuit_count ?? null, 'circuit_source_locator' => $evaluation['assignment']->circuit_source_locator ?? null,
			'compressors' => $compressors, 'cooling_capacity_kW' => $capacity, 'power_input_kW' => $medium === null ? $sums['power_input']['value'] : $correction['power_input_kW'], 'compressor_cop' => $medium === null ? $sums['compressor_cop']['value'] : null,
			'deviation_kW' => $deviation, 'deviation_percent' => $percent, 'technical' => ['status' => 'review_required', 'machine_status' => 'not_released', 'reasons' => $evaluation['reasons']], 'commercial' => $commercial, 'eligible' => false];
		// The compressor sums stay the water reference; no COP is formed from a corrected capacity and an uncorrected input.
		if($medium !== null) $candidate['fluid_correction'] = $correction;
		$candidate['hydraulics'] = (new Items_Service_FluidHydraulics())->design($evaluation['hydraulic_basis'] ?? null, $input, $capacity);
		$candidate = json_decode(self::encode($candidate), true, 32, JSON_THROW_ON_ERROR);
		$candidate['selection_sha256'] = self::digest($candidate);
		if(strlen(self::encode($candidate)) > self::MAX_EVIDENCE_BYTES) throw new RuntimeException('BERGCOLD evidence exceeds limit');
		return $candidate;
	}

	public static function encode(array $value): string
	{
		return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
	}

	public static function digest(array $value): string
	{
		// Ordinary Inquiry JSON round-trips may represent integral binary64 values as integers.
		return hash('sha256', json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
	}
}
