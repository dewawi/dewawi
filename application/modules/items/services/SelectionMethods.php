<?php

// Methods are registered in reviewed server code, never by class names in stored input.
class Items_Service_SelectionMethods
{
	public const COOLING = 'compressor_polynomial_cooling';

	public static function cooling($method): bool { return in_array($method, ['bergcold', self::COOLING], true); }
	public static function resolve(string $method): string { return $method === 'bergcold' ? self::COOLING : $method; }

	protected function definitions(): array
	{
		return [self::COOLING => ['id' => self::COOLING, 'version' => Items_Service_Bergcold::VERSION, 'product_type' => 'cooling_machine',
			'parameters' => ['water_outlet_degC' => ['type' => 'number', 'unit' => 'degC', 'minimum_exclusive' => '-273.15', 'default' => [-10,25]],
				'ambient_degC' => ['type' => 'number', 'unit' => 'degC', 'minimum_exclusive' => '-273.15', 'default' => [-20,45]],
				'required_cooling_kW' => ['type' => 'number', 'unit' => 'kW', 'minimum_exclusive' => '0', 'default' => [0.1,1000]]],
			'required_fields' => ['model','cooling_capacity','deviation','compressor_count','stages','power_input','compressor_cop'],
			'optional_fields' => ['description','circuit_count','price']]];
	}

	public function definition(string $method): array
	{
		$definitions = $this->definitions(); $id = self::resolve($method);
		if(!isset($definitions[$id])) throw new InvalidArgumentException('SELECTION_METHOD_UNKNOWN');
		return $definitions[$id];
	}

	public function configuration(string $method, array $input): array
	{
		$definition = $this->definition($method);
		if(array_diff(array_keys($input), ['enabled','items','parameters','output_fields']) || !in_array($input['enabled'] ?? null, [0,1,'0','1'], true)) throw new InvalidArgumentException('SELECTION_INPUT');
		$items = $input['items'] ?? [];
		if(!is_array($items) || !array_is_list($items) || count($items) > 100) throw new InvalidArgumentException('SELECTION_ITEMS');
		$schema = new Items_Service_TechnicalSchema();
		$items = $schema->fields((object)['items' => $items], ['items' => 'list:int'])->items;
		if(count($items) !== count(array_unique($items)) || ($input['enabled'] && !$items)) throw new InvalidArgumentException('SELECTION_ITEMS');
		sort($items, SORT_NUMERIC);
		$ranges = $schema->fields(json_decode(json_encode($input['parameters'] ?? [], JSON_THROW_ON_ERROR)), array_fill_keys(array_keys($definition['parameters']), 'object'));
		foreach($ranges as $name => &$range) {
			$parameter = $definition['parameters'][$name];
			if(($parameter['type'] ?? '') === 'enum') {
				$range = $schema->fields($range, ['values' => 'list:text']);
				if(array_diff($range->values, $parameter['values']) || count($range->values) !== count(array_unique($range->values))) throw new InvalidArgumentException('SELECTION_INPUT');
				continue;
			}
			if(($parameter['type'] ?? '') !== 'number') throw new InvalidArgumentException('SELECTION_INPUT');
			$range = $schema->fields($range, ['min' => 'number', 'max' => 'number']);
			$minimum = $definition['parameters'][$name]['minimum_exclusive'] ?? null;
			if(!is_finite((float)$range->min) || !is_finite((float)$range->max) || Items_Service_TechnicalJson::compareDecimal($range->min, $range->max) >= 0 || ($minimum !== null && Items_Service_TechnicalJson::compareDecimal($range->min, $minimum) <= 0)) throw new InvalidArgumentException('SELECTION_INPUT');
		}
		unset($range);
		$fields = $schema->fields((object)['fields' => $input['output_fields'] ?? []], ['fields' => 'list:text'])->fields;
		if(array_diff($fields, array_merge($definition['required_fields'], $definition['optional_fields'])) || count($fields) !== count(array_unique($fields))) throw new InvalidArgumentException('SELECTION_INPUT');
		return ['enabled' => (int)$input['enabled'], 'items' => $items, 'parameters' => $ranges, 'output_fields' => array_values(array_unique(array_merge($definition['required_fields'], $fields)))];
	}
}
