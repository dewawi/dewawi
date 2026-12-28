<?php

// The kinds of reference conditions of technical attribute values (PD-02 P3, PE-3f), registered here and extended by
// code review only, each with a test: every parameter has a type, a unit of the catalog, a range and whether it is
// required. Parameters are never formulas or schemas entered by users. normalize() accepts exactly these parameters
// and returns them in canonical form; label() formats them for display, e.g. "A35/W7".
// The contract of a kind only grows: new kinds, new optional parameters and new choices; a parameter is never renamed,
// narrowed in range or choices, or made required, so every stored condition stays valid and keeps its point. A changed
// meaning becomes a new kind.
class Items_Service_AttributeConditionKinds
{
	// Parameter: [type, required, unit or choices or kinds, min, max]; number values are canonical strings.
	public const KINDS = [
		'rating_point_air_water' => [
			'mode' => ['choice', true, ['cooling', 'heating']],
			'air_in' => ['number', true, 'degC', '-50', '60'],
			'water_out' => ['number', true, 'degC', '-20', '100'],
			'water_in' => ['number', false, 'degC', '-20', '100'],
			'spread' => ['number', false, 'K', '0', '50'],
			// Wet bulb temperature of the outdoor air, at most its dry bulb temperature (air_in).
			'air_wet' => ['number', false, 'degC', '-50', '60'],
			// The fluid of the water side; left out, the source does not say. Glycol needs its share, water none.
			'fluid' => ['choice', false, ['water', 'ethylene_glycol', 'propylene_glycol']],
			'fluid_share' => ['number', false, 'percent', '1', '100'],
		],
		'rating_point_water_water' => [
			'mode' => ['choice', true, ['cooling', 'heating']],
			'source_in' => ['number', true, 'degC', '-30', '100'],
			'source_out' => ['number', false, 'degC', '-30', '100'],
			'sink_in' => ['number', false, 'degC', '-20', '100'],
			'sink_out' => ['number', true, 'degC', '-20', '100'],
		],
		'seasonal_efficiency' => [
			'standard' => ['choice', true, ['EN 14825']],
			'climate' => ['choice', true, ['warmer', 'average', 'colder']],
			'application' => ['number', true, 'degC', '-20', '100'],
		],
		// A part load point of the heating season (EN 14825): the outdoor temperature Tj, or the bivalent temperature or
		// the operation limit, whose value the item names in attributes of its own.
		'part_load_point' => [
			'standard' => ['choice', true, ['EN 14825']],
			'climate' => ['choice', true, ['warmer', 'average', 'colder']],
			'application' => ['number', true, 'degC', '-20', '100'],
			'outdoor' => ['number', false, 'degC', '-30', '20'],
			'limit' => ['choice', false, ['bivalent', 'operation_limit']],
		],
		// A part load value of chillers whose rating conditions the standard fixes, e.g. the IPLV.
		'integrated_part_load' => [
			'standard' => ['choice', true, ['AHRI 551/591']],
		],
		'sound_power' => [
			'standard' => ['choice', true, ['EN ISO 9614', 'EN ISO 3744', 'EN 12102']],
			'point' => ['condition', false, ['rating_point_air_water', 'rating_point_water_water']],
			'load' => ['text', false, 64],
		],
		'sound_pressure' => [
			'standard' => ['choice', true, ['EN ISO 9614', 'EN ISO 3744', 'EN 12102']],
			'point' => ['condition', false, ['rating_point_air_water', 'rating_point_water_water']],
			'load' => ['text', false, 64],
			'distance' => ['number', true, 'm', '0.1', '100'],
			'field' => ['choice', true, ['free', 'Q2', 'Q4', 'Q8']],
		],
		'electrical_supply' => [
			'voltage' => ['number', true, 'V', '1', '1000'],
			'phases' => ['choice', true, ['1', '3']],
			'frequency' => ['choice', true, ['50', '60']],
		],
	];

	// Parameters of which a condition names exactly one; the form shows the rule ITEMS_CONDITION_ONE_OF_<KIND> with them.
	public const ONE_OF = ['part_load_point' => ['outdoor', 'limit']];

	public static function known(?string $kind): bool
	{
		return $kind !== null && isset(self::KINDS[$kind]);
	}

	// The parameters of a kind in canonical form and schema order, or ITEMS_CONDITION_INVALID_*; a condition reference
	// is a positive id here and checked against the tenant by Items_Service_AttributeConditions.
	public static function normalize(string $kind, array $parameters): array
	{
		if(!self::known($kind)) throw new DomainException('ITEMS_CONDITION_INVALID_KIND');
		$schema = self::KINDS[$kind];
		foreach(array_keys($parameters) as $name) if(!isset($schema[$name])) throw new DomainException('ITEMS_CONDITION_INVALID_PARAMETER');
		$result = [];
		foreach($schema as $name => $definition) {
			$value = $parameters[$name] ?? null;
			$value = is_string($value) ? trim($value) : $value;
			if($value === null || $value === '') {
				if($definition[1]) throw new DomainException('ITEMS_CONDITION_PARAMETER_REQUIRED');
				continue;
			}
			if(!is_string($value) && !is_int($value) && !is_float($value)) throw new DomainException('ITEMS_CONDITION_INVALID_PARAMETER');
			$result[$name] = self::parameter($definition, (string)$value);
		}
		if($kind === 'rating_point_air_water') {
			if(isset($result['water_in'], $result['spread'])) throw new DomainException('ITEMS_CONDITION_INLET_OR_SPREAD');
			if(isset($result['air_wet']) && (float)$result['air_wet'] > (float)$result['air_in']) throw new DomainException('ITEMS_CONDITION_PARAMETER_RANGE');
			if(isset($result['fluid_share']) !== (isset($result['fluid']) && $result['fluid'] !== 'water')) throw new DomainException('ITEMS_CONDITION_FLUID_SHARE');
		}
		if(isset(self::ONE_OF[$kind]) && count(array_intersect_key($result, array_flip(self::ONE_OF[$kind]))) !== 1) throw new DomainException('ITEMS_CONDITION_ONE_OF_' . strtoupper($kind));
		return $result;
	}

	// The condition references among the parameters, name => id.
	public static function references(string $kind, array $parameters): array
	{
		$references = [];
		foreach(self::KINDS[$kind] ?? [] as $name => $definition) if($definition[0] === 'condition' && isset($parameters[$name])) $references[$name] = (int)$parameters[$name];
		return $references;
	}

	// The kinds a reference parameter accepts.
	public static function referenceKinds(string $kind, string $name): array
	{
		return self::KINDS[$kind][$name][2] ?? [];
	}

	// The short technical notation of the parameters (language independent); $points gives the label of referenced
	// conditions by id, an unknown reference is left out. A kind the code does not know (stored by another path) has no
	// notation; the page then shows the title and the kind as unknown instead of failing.
	public static function label(string $kind, array $p, array $points = []): string
	{
		$n = static fn(string $name): string => (string)($p[$name] ?? '');
		switch($kind) {
			case 'rating_point_air_water':
				$water = isset($p['water_in']) ? $n('water_in') . '-' . $n('water_out') : $n('water_out');
				$fluid = ['ethylene_glycol' => ' EG ', 'propylene_glycol' => ' PG '][$p['fluid'] ?? ''] ?? null;
				return 'A' . $n('air_in') . (isset($p['air_wet']) ? '(' . $n('air_wet') . ')' : '') . '/W' . $water . (isset($p['spread']) ? ' ΔT ' . $n('spread') . ' K' : '')
					. ($fluid !== null ? $fluid . $n('fluid_share') . ' %' : '');
			case 'rating_point_water_water':
				$source = isset($p['source_out']) ? $n('source_in') . '-' . $n('source_out') : $n('source_in');
				$sink = isset($p['sink_in']) ? $n('sink_in') . '-' . $n('sink_out') : $n('sink_out');
				return 'W' . $source . '/W' . $sink;
			case 'seasonal_efficiency':
				return $n('standard') . ', ' . $n('application') . ' °C';
			case 'part_load_point':
				$point = isset($p['outdoor']) ? 'Tj ' . $n('outdoor') . ' °C' : ['bivalent' => 'Tbiv', 'operation_limit' => 'TOL'][$p['limit'] ?? ''] ?? '';
				return $n('standard') . ', ' . $n('application') . ' °C, ' . $point;
			case 'integrated_part_load':
				return $n('standard');
			case 'sound_power':
			case 'sound_pressure':
				$parts = [$n('standard')];
				if($kind === 'sound_pressure') $parts[] = $n('distance') . ' m ' . $n('field');
				if(isset($p['point'], $points[(int)$p['point']])) $parts[] = $points[(int)$p['point']];
				return implode(', ', $parts);
			case 'electrical_supply':
				return $n('phases') . '~ ' . $n('voltage') . ' V ' . $n('frequency') . ' Hz';
		}
		return '';
	}

	private static function parameter(array $definition, string $value): string
	{
		switch($definition[0]) {
			case 'choice':
				if(!in_array($value, $definition[2], true)) throw new DomainException('ITEMS_CONDITION_INVALID_PARAMETER');
				return $value;
			case 'number':
				// The stored form of attribute numbers: a point, no exponent, no thousands separator.
				$value = str_replace(',', '.', $value);
				if(!preg_match(Items_Service_AttributeIdentity::NUMBER, $value) || strlen($value) > 20) throw new DomainException('ITEMS_CONDITION_INVALID_PARAMETER');
				if((float)$value < (float)$definition[3] || (float)$value > (float)$definition[4]) throw new DomainException('ITEMS_CONDITION_PARAMETER_RANGE');
				return $value;
			case 'condition':
				if(!preg_match('/^[1-9][0-9]{0,9}$/D', $value)) throw new DomainException('ITEMS_CONDITION_INVALID_PARAMETER');
				return $value;
			case 'text':
				if(mb_strlen($value, 'UTF-8') > $definition[2] || preg_match('/[\x00-\x1F\x7F]/u', $value) || !mb_check_encoding($value, 'UTF-8')) throw new DomainException('ITEMS_CONDITION_INVALID_PARAMETER');
				return $value;
		}
		throw new LogicException('Unknown condition parameter type');
	}
}
