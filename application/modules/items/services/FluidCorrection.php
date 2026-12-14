<?php

// Machine corrections for water-glycol mixtures (dataset type machine_fluid_correction). A profile corrects the preliminary
// water reference result of its assigned machines; factors are interpolated linearly between documented nodes, never
// extrapolated, and a missing factor or limit stays unknown instead of being replaced by 1 or an assumed value.
class Items_Service_FluidCorrection
{
	public const VERSION = 'machine_fluid_correction_linear_v1';
	public const MIXTURES = ['ethylene_glycol_water', 'propylene_glycol_water'];
	public const BASES = ['mass_fraction', 'volume_fraction'];
	public const FACTORS = ['cooling_capacity', 'power_input', 'volume_flow', 'pressure_loss'];

	public function data(stdClass $value): stdClass
	{
		$s = new Items_Service_TechnicalSchema(); $axes = new Items_Service_FluidHydraulicSchema();
		$d = $s->fields($value, ['contract_version' => 'int', 'usage' => ['synthetic_test_only', 'planning_estimate', 'technically_confirmed'], 'title' => 'text', 'reference_series' => 'object',
			'mixture' => array_merge(self::MIXTURES, [null]), 'concentration_basis' => array_merge(self::BASES, [null]), 'reference_basis' => ['water_same_outlet_temperature', 'water_same_mean_temperature', null],
			'power_input_basis' => ['compressor_power_input', 'unit_power_input', null], 'temperatures_degC' => '?list:number', 'rows' => 'list:object', 'freeze_margin_K' => '?nonnegative',
			'fluid_outlet_degC' => '?object', 'assignment' => 'object', 'missing_evidence' => 'list:key'], ['calculation_basis' => 'longtext']);
		if($d->contract_version !== 1) throw new InvalidArgumentException('Unsupported fluid correction version');
		$d->reference_series = $s->fields($d->reference_series, ['manufacturer' => 'text', 'series' => 'text', 'refrigerant' => '?key', 'source_locator' => 'text']);
		$d->assignment = $s->fields($d->assignment, ['machine_skus' => 'list:text', 'refrigerants' => 'list:key']);
		$a = $d->assignment;
		if(count($a->machine_skus) > 500 || count($a->machine_skus) !== count(array_unique($a->machine_skus)) || count($a->refrigerants) !== count(array_unique($a->refrigerants)) || ($a->machine_skus && !$a->refrigerants)) throw new InvalidArgumentException('Invalid fluid correction assignment');
		if(count($d->missing_evidence) !== count(array_unique($d->missing_evidence))) throw new InvalidArgumentException('Duplicate fluid correction evidence');
		if($d->fluid_outlet_degC !== null) {
			$d->fluid_outlet_degC = $s->fields($d->fluid_outlet_degC, ['min' => 'number', 'max' => 'number']);
			if(Items_Service_TechnicalJson::compareDecimal($d->fluid_outlet_degC->min, $d->fluid_outlet_degC->max) > 0 || (float)$d->fluid_outlet_degC->min <= -273.15) throw new InvalidArgumentException('Invalid fluid correction temperature range');
		}
		$temperatures = $d->temperatures_degC; $columns = $temperatures === null ? 1 : count($temperatures);
		if($temperatures !== null) $axes->axis($temperatures, true);
		$row = ['concentration_percent' => 'nonnegative', 'freezing_degC' => '?number'] + array_fill_keys(self::FACTORS, '?positive') + ($temperatures === null ? [] : ['fluid_outlet_degC' => 'number']);
		if(!$d->rows || count($d->rows) % $columns) throw new InvalidArgumentException('Incomplete fluid correction table');
		foreach($d->rows as &$entry) {
			$entry = $s->fields($entry, $row);
			if(Items_Service_TechnicalJson::compareDecimal($entry->concentration_percent, '100') > 0 || ($entry->freezing_degC !== null && (float)$entry->freezing_degC <= -273.15)) throw new InvalidArgumentException('Invalid fluid correction row');
		}
		unset($entry);
		// Rows form a complete grid: concentrations ascending, each with the full temperature axis in its order.
		$concentrations = [];
		foreach(array_chunk($d->rows, $columns) as $block) {
			foreach($block as $i => $entry) {
				if($entry->concentration_percent !== $block[0]->concentration_percent || $entry->freezing_degC !== $block[0]->freezing_degC || ($temperatures !== null && $entry->fluid_outlet_degC !== $temperatures[$i])) throw new InvalidArgumentException('Incomplete fluid correction grid');
			}
			$concentrations[] = $block[0]->concentration_percent;
		}
		$axes->axis($concentrations);
		return $d;
	}

	public static function concentrations(stdClass $d): array
	{
		return array_map(fn($entry) => $entry->concentration_percent, array_values(array_filter($d->rows, fn($entry, $i) => $i % ($d->temperatures_degC === null ? 1 : count($d->temperatures_degC)) === 0, ARRAY_FILTER_USE_BOTH)));
	}

	// Linear interpolation over concentration and, if present, fluid outlet temperature; unknown cells give unknown results.
	public function factors(stdClass $d, string $percent, string $outlet): array
	{
		try { [$c0, $c1, $cw] = Items_Service_FluidProperties::bracket(self::concentrations($d), $percent); }
		catch(DomainException $e) { throw new DomainException('fluid_correction_concentration_outside_profile'); }
		$columns = 1; $t0 = $t1 = 0; $tw = 0.0;
		if($d->temperatures_degC !== null) {
			$columns = count($d->temperatures_degC);
			try { [$t0, $t1, $tw] = Items_Service_FluidProperties::bracket($d->temperatures_degC, $outlet); }
			catch(DomainException $e) { throw new DomainException('fluid_correction_temperature_outside_profile'); }
		}
		$value = function(string $key) use ($d, $columns, $c0, $c1, $cw, $t0, $t1, $tw): ?float {
			$cells = [];
			foreach([$c0, $c1] as $c) foreach([$t0, $t1] as $t) {
				$cell = $d->rows[$c * $columns + $t]->$key;
				if($cell === null) return null;
				$cells[] = (float)$cell;
			}
			return Items_Service_FluidProperties::lerp(Items_Service_FluidProperties::lerp($cells[0], $cells[1], $tw), Items_Service_FluidProperties::lerp($cells[2], $cells[3], $tw), $cw);
		};
		$factors = [];
		foreach(self::FACTORS as $key) $factors[$key] = $value($key);
		return ['factors' => $factors, 'freezing_degC' => $value('freezing_degC')];
	}

	// Corrects the reference capacity of one machine; a profile that is incomplete for this request yields reasons, not values.
	public function apply(stdClass $record, array $identity, array $medium, string $outlet, float $capacity, float $power): array
	{
		$d = $record->data; $reasons = [];
		if($d->usage === 'synthetic_test_only') $reasons[] = 'fluid_correction_synthetic_only';
		if($record->blockers) $reasons[] = 'fluid_correction_blocked';
		if($d->mixture !== $medium['mixture']) $reasons[] = $d->mixture === null ? 'fluid_correction_mixture_unknown' : 'fluid_correction_mixture_mismatch';
		if($d->concentration_basis !== $medium['concentration_basis']) $reasons[] = $d->concentration_basis === null ? 'fluid_correction_basis_unknown' : 'fluid_correction_basis_mismatch';
		if($d->reference_basis !== 'water_same_outlet_temperature') $reasons[] = $d->reference_basis === null ? 'fluid_correction_reference_basis_unknown' : 'fluid_correction_reference_basis_unsupported';
		if($d->temperatures_degC === null && $d->fluid_outlet_degC === null) $reasons[] = 'fluid_correction_temperature_limits_unknown';
		if($d->fluid_outlet_degC !== null && (Items_Service_TechnicalJson::compareDecimal($outlet, $d->fluid_outlet_degC->min) < 0 || Items_Service_TechnicalJson::compareDecimal($outlet, $d->fluid_outlet_degC->max) > 0)) $reasons[] = 'fluid_correction_temperature_outside_profile';
		$values = null;
		try { $values = $this->factors($d, $medium['concentration_percent'], $outlet); } catch(DomainException $e) { $reasons[] = $e->getMessage(); }
		if($values !== null) {
			if($values['factors']['cooling_capacity'] === null) $reasons[] = 'fluid_correction_capacity_factor_unknown';
			if($values['freezing_degC'] === null || $d->freeze_margin_K === null) $reasons[] = 'fluid_correction_freezing_limit_unknown';
			elseif((float)$outlet <= $values['freezing_degC'] || round((float)$outlet - $values['freezing_degC'], 9) < (float)$d->freeze_margin_K) $reasons[] = 'fluid_correction_freezing_limit_violated';
		}
		$level = $d->usage === 'technically_confirmed' && $identity['status'] === 'approved' ? 'confirmed' : 'planning';
		$result = ['version' => 1, 'method' => self::VERSION, 'status' => $reasons ? 'unavailable' : 'calculated', 'level' => $level, 'medium' => $medium,
			'profile' => $identity + ['usage' => $d->usage, 'title' => $d->title, 'manufacturer_name' => $record->manufacturer_name, 'manufacturer_revision' => $record->manufacturer_revision, 'data_owner' => $record->data_owner, 'reference_series' => $d->reference_series,
				'source' => array_intersect_key((array)$record->source, array_flip(['filename', 'sha256', 'locator', 'revision', 'rights_reference'])), 'missing_evidence' => $d->missing_evidence],
			'reasons' => array_values(array_unique($reasons))];
		if($reasons) return $result;
		$applyPower = $d->power_input_basis === 'compressor_power_input' && $values['factors']['power_input'] !== null;
		$corrected = $capacity * $values['factors']['cooling_capacity']; $correctedPower = $applyPower ? $power * $values['factors']['power_input'] : null;
		if(!is_finite($corrected) || $corrected <= 0 || ($correctedPower !== null && (!is_finite($correctedPower) || $correctedPower <= 0))) return array_replace($result, ['status' => 'unavailable', 'reasons' => ['fluid_correction_numeric_range']]);
		// Flow and pressure factors are documented for later hydraulic use; they do not change this result.
		return $result + ['factors' => $values['factors'], 'applied' => ['cooling_capacity' => true, 'power_input' => $applyPower], 'power_input_basis' => $d->power_input_basis, 'reference_basis' => $d->reference_basis,
			'limits' => ['fluid_outlet_degC' => $outlet, 'freezing_degC' => $values['freezing_degC'], 'freeze_margin_K' => $d->freeze_margin_K, 'temperature_range' => $d->fluid_outlet_degC, 'concentrations_percent' => [self::concentrations($d)[0], end($d->rows)->concentration_percent]],
			'reference' => ['basis' => 'water_compressor_sums', 'cooling_capacity_kW' => $capacity, 'power_input_kW' => $power],
			'cooling_capacity_kW' => $corrected, 'power_input_kW' => $correctedPower, 'open_checks' => array_values(array_unique(array_merge(['preliminary_fluid_correction'], $level === 'planning' ? ['fluid_correction_not_confirmed'] : [], $d->missing_evidence)))];
	}

	// Reasons that block a technical approval of the profile revision.
	public function readiness(stdClass $d): array
	{
		$reasons = $d->missing_evidence;
		if($d->usage !== 'technically_confirmed') $reasons[] = $d->usage === 'synthetic_test_only' ? 'synthetic_model_not_releasable' : 'planning_profile_not_releasable';
		if(in_array(null, [$d->mixture, $d->concentration_basis, $d->reference_basis, $d->power_input_basis, $d->freeze_margin_K], true) || ($d->temperatures_degC === null && $d->fluid_outlet_degC === null)) $reasons[] = 'fluid_correction_incomplete';
		foreach($d->rows as $row) if($row->cooling_capacity === null || $row->freezing_degC === null) $reasons[] = 'fluid_correction_incomplete';
		if($d->reference_basis === 'water_same_mean_temperature') $reasons[] = 'fluid_correction_reference_basis_unsupported';
		if(!$d->assignment->machine_skus) $reasons[] = 'fluid_correction_unassigned';
		return array_values(array_unique($reasons));
	}
}
