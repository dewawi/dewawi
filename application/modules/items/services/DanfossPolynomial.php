<?php

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\Xls;

// A closed Coolselector export adapter. Source formulas are never evaluated.
class Items_Service_DanfossPolynomial
{
	public const CONDITION_SETS = ['Standardbedingungen' => 'standard', 'Ausgewählte Bedingungen' => 'selected', 'Standard conditions' => 'standard', 'Selected conditions' => 'selected'];
	public function read(string $path, string $filename, string $keyPrefix, int $revision): array
	{
		require_once dirname(__DIR__, 4).'/vendor/autoload.php';
		if(!is_file($path) || filesize($path) < 8 || filesize($path) > 2097152 || file_get_contents($path, false, null, 0, 8) !== "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") throw new InvalidArgumentException('Invalid Danfoss XLS');
		$reader = new class extends Xls {
			protected function readFilepass(): void { throw new InvalidArgumentException('Encrypted technical XLS'); }
			protected function readFormula(): void { throw new InvalidArgumentException('Technical source formulas are not supported'); }
			protected function readSheet(): void
			{
				if(ord($this->data[$this->pos + 9]) === 1) throw new InvalidArgumentException('Technical XLS macro sheet');
				parent::readSheet();
			}
		};
		try { $info = $reader->listWorksheetInfo($path); }
		catch(\PhpOffice\PhpSpreadsheet\Exception $e) { throw new InvalidArgumentException('Invalid Danfoss XLS structure', 0, $e); }
		if(count($info) !== 2) throw new InvalidArgumentException('Expected standard and selected Danfoss conditions');
		foreach($info as $sheet) if($sheet['totalRows'] > 50 || $sheet['totalColumns'] > 64) throw new InvalidArgumentException('Unsupported Danfoss worksheet dimensions');
		$reader->setReadDataOnly(true);
		try { $book = $reader->load($path); }
		catch(\PhpOffice\PhpSpreadsheet\Exception $e) { throw new InvalidArgumentException('Invalid Danfoss XLS structure', 0, $e); }
		try {
			if($book->hasMacros()) throw new InvalidArgumentException('Technical XLS macros are not supported');
			$datasets = []; $identity = null; $sets = [];
			foreach($book->getAllSheets() as $sheet) {
				$name = $sheet->getTitle();
				$set = self::CONDITION_SETS[$name] ?? null;
				if(!$set || isset($sets[$set])) throw new InvalidArgumentException('Unknown or duplicate Danfoss condition set');
				$sets[$set] = true;
				$get = static fn($address) => $sheet->getCell($address)->getValue();
				if(!str_contains((string)$get('A3'), 'Coolselector') || !str_contains((string)$get('A9'), '[°C]') || !str_contains((string)$get('A10'), '[°C]')) throw new InvalidArgumentException('Unsupported Danfoss temperature units');
				$equation = preg_replace('/\s+/u', '', (string)$get('A13'));
				if($equation !== 'Y=C0+C1*Te+C2*Tc+C3*Te^2+C4*Te*Tc+C5*Tc^2+C6*Te^3+C7*Tc*Te^2+C8*Te*Tc^2+C9*Tc^3') throw new InvalidArgumentException('Unsupported Danfoss polynomial equation');
				foreach(['A' => 'Compressor', 'B' => 'Refrigerant', 'C' => 'Speed [rpm]', 'D' => 'Frequency [Hz]', 'E' => 'Superheat [K]', 'F' => 'RGT [°C]', 'G' => 'Subcooling [K]', 'H' => 'Poly. version'] as $col => $label) if($get($col.'16') !== $label) throw new InvalidArgumentException('Unsupported Danfoss column layout');
				$model = trim((string)$get('A17')); $refrigerant = trim((string)$get('B17'));
				if($identity !== null && $identity !== [$model, $refrigerant]) throw new InvalidArgumentException('Mixed Danfoss model or refrigerant');
				$identity = [$model, $refrigerant];
				$source = (object)['filename' => $filename, 'sha256' => hash_file('sha256', $path), 'sheet' => $name, 'locator' => $name.'!A16:BF17', 'software' => (string)$get('A3').' '.(string)$get('B3')];
				$sh = $this->number($get('E17'), true); $rgt = $this->number($get('F17'), true);
				if($sh === null && $rgt === null) throw new InvalidArgumentException('Missing Danfoss suction condition');
				$data = (object)['model' => $model, 'refrigerant' => $refrigerant, 'condition_set' => $name, 'equation_id' => 'te_tc_cubic_c0_c9_v1', 'temperature_unit' => 'degC', 'temperature_basis' => (object)['Te' => null, 'Tc' => null],
					'conditions' => (object)['speed_rpm' => $this->number($get('C17'), true), 'frequency_Hz' => $this->number($get('D17'), true), 'superheat_K' => $sh, 'return_gas_temperature_degC' => $rgt, 'subcooling_K' => $this->number($get('G17'), true), 'suction_condition_mode' => $sh !== null ? 'superheat' : 'RGT'],
					'electrical' => (object)['voltage_V' => null, 'phases' => null, 'execution_code' => null], 'operating_envelope' => null, 'quantities' => new stdClass()];
				if($refrigerant === 'R410A' && in_array($model, Items_Service_TechnicalSchema::HRH_R454B_MODELS, true)) {
					$data->refrigerant = 'R454B';
					$data->refrigerant_assignment = (object)['source_refrigerant' => 'R410A', 'rule' => 'project_hrh_r410a_r454b_v1'];
				}
				$labels = ['Q' => 'cooling_capacity', 'P' => 'power_input', 'I' => 'current', 'M' => 'refrigerant_mass_flow', 'T_disc' => 'discharge_temperature'];
				for($column = 9; $column <= Coordinate::columnIndexFromString($sheet->getHighestDataColumn()); $column += 10) {
					$start = Coordinate::stringFromColumnIndex($column); $label = (string)$get($start.'15');
					if(!preg_match('/^(Q|P|I|M|T_disc) \[([^]]+)\]$/D', $label, $m)) throw new InvalidArgumentException('Unknown Danfoss quantity or unit');
					$quantity = $labels[$m[1]];
					if(isset($data->quantities->$quantity)) throw new InvalidArgumentException('Duplicate Danfoss quantity');
					$coefficients = [];
					for($i = 0; $i < 10; $i++) {
						$col = Coordinate::stringFromColumnIndex($column + $i);
						if($get($col.'16') !== 'C'.$i) throw new InvalidArgumentException('Invalid Danfoss coefficient order');
						$coefficients[] = $this->number($get($col.'17'));
					}
					$data->quantities->$quantity = (object)['unit' => $m[2] === '°C' ? 'degC' : $m[2], 'coefficients_C0_to_C9' => $coefficients, 'source_range' => $start.'17:'.$col.'17'];
				}
				// Unknown populated rows/columns must not be silently dropped.
				foreach($sheet->getCellCollection()->getCoordinates() as $address) {
					[$col, $row] = Coordinate::coordinateFromString($address);
					if($row > 17 && $get($address) !== null && $get($address) !== '') throw new InvalidArgumentException('Unsupported Danfoss reference rows');
				}
				$record = (object)['dataset_key' => $keyPrefix.':'.$set, 'revision' => $revision, 'dataset_type' => 'compressor_polynomial', 'schema_version' => 1, 'requested_status' => 'draft', 'manufacturer_name' => 'Danfoss', 'manufacturer_revision' => trim((string)$get('H17')) ?: null, 'data_owner' => 'Danfoss', 'source' => $source, 'data' => $data, 'blockers' => []];
				$datasets[] = (new Items_Service_TechnicalSchema())->dataset($record);
			}
			return $datasets;
		} finally { $book->disconnectWorksheets(); }
	}

	private function number($value, bool $nullable = false): ?string
	{
		if($nullable && ($value === null || $value === '')) return null;
		if(is_float($value)) $value = sprintf('%.17g', $value);
		return Items_Service_TechnicalJson::decimal($value);
	}
}
