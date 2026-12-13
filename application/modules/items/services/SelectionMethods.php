<?php

// Methods are registered in reviewed server code, never by class names in stored input.
class Items_Service_SelectionMethods
{
	public const COOLING = 'compressor_polynomial_cooling';

	public static function cooling($method): bool { return in_array($method, ['bergcold', self::COOLING], true); }
	public static function resolve(string $method): string { return $method === 'bergcold' ? self::COOLING : $method; }

	protected function definitions(): array
	{
		return [self::COOLING => (new Items_Service_CompressorCoolingSelection())->definition()];
	}

	public function implementation(string $method): object
	{
		$this->definition($method);
		switch(self::resolve($method)) {
			case self::COOLING: return new Items_Service_CompressorCoolingSelection();
			default: throw new InvalidArgumentException('SELECTION_METHOD_UNKNOWN');
		}
	}

	public function definition(string $method): array
	{
		$definitions = $this->definitions(); $id = self::resolve($method);
		if(!isset($definitions[$id])) throw new InvalidArgumentException('SELECTION_METHOD_UNKNOWN');
		return $definitions[$id];
	}

	// Customer explanations of the shown values: method defaults, replaced per form by `explanations` in its selection settings
	// (text or translation key, validated with the form). Field help stays in the field's `description`.
	public function explanations(array $settings): array
	{
		$defaults = $this->definition((string)($settings['method'] ?? ''))['explanations'] ?? [];
		return array_replace($defaults, array_intersect_key(is_array($settings['explanations'] ?? null) ? $settings['explanations'] : [], $defaults));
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
