<?php

// Optional local OEM verification. Never print or commit original coefficients.
if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
require_once $root.'/vendor/autoload.php';
foreach(['TechnicalJson', 'TechnicalSchema', 'DanfossPolynomial', 'CompressorPolynomial'] as $class) require_once $root.'/application/modules/items/services/'.$class.'.php';
$directory = realpath($argv[1] ?? '/home/remzi/dewawi-selection-sources/danfoss');
if(!$directory || $directory === $root || str_starts_with($directory, $root.'/')) throw new RuntimeException('Supply the private Danfoss directory outside the repository');
$files = glob($directory.'/*.xls');
if(count($files) !== 26) throw new RuntimeException('Expected all 26 private Danfoss exports');
$schema = new Items_Service_TechnicalSchema(); $core = new Items_Service_CompressorPolynomial();
$coefficients = 0; $sets = 0; $assignments = []; $references = 0;
$point = (object)['Te_degC' => '5', 'Tc_degC' => '50', 'temperature_unit' => 'degC'];
foreach($files as $path) {
	$hash = hash_file('sha256', $path);
	$records = (new Items_Service_DanfossPolynomial())->read($path, basename($path), 'test:private', 1);
	$reader = new PhpOffice\PhpSpreadsheet\Reader\Xls(); $reader->setReadDataOnly(true); $book = $reader->load($path);
	try {
		foreach($records as $record) {
			$sheet = $book->getSheetByName($record->source->sheet);
			if($record->source->sha256 !== $hash || $record->data->model !== $sheet->getCell('A17')->getValue()) throw new RuntimeException('Private source identity mismatch');
			$sourceRefrigerant = $sheet->getCell('B17')->getValue();
			if(isset($record->data->refrigerant_assignment)) {
				if(!in_array($record->data->model, Items_Service_TechnicalSchema::HRH_R454B_MODELS, true) || $sourceRefrigerant !== 'R410A' || $record->data->refrigerant !== 'R454B') throw new RuntimeException('Unexpected refrigerant assignment');
				$assignments[$record->data->model] = true;
			} elseif($record->data->refrigerant !== $sourceRefrigerant) throw new RuntimeException('Source refrigerant changed');
			$normalized = $schema->dataset(Items_Service_TechnicalJson::decode(Items_Service_TechnicalJson::encode($record)));
			$actual = $core->evaluate($normalized, $point);
			if($actual != $core->evaluate($record, $point)) throw new RuntimeException('JSON normalization changed D3 results');
			$sourceRecord = clone $record; $sourceRecord->data = clone $record->data;
			unset($sourceRecord->data->refrigerant_assignment); $sourceRecord->data->refrigerant = $sourceRefrigerant;
			if($actual != $core->evaluate($sourceRecord, $point)) throw new RuntimeException('Refrigerant assignment changed D3 numbers');
			foreach($record->data->quantities as $quantity => $curve) {
				preg_match('/^([A-Z]+)17:/D', $curve->source_range, $range);
				$start = PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($range[1]);
				$raw = [];
				foreach($curve->coefficients_C0_to_C9 as $i => $coefficient) {
					$raw[] = (float)$sheet->getCell([$start + $i, 17])->getValue();
					if((float)$coefficient !== $raw[$i]) throw new RuntimeException('Original coefficient changed');
					$coefficients++;
				}
				// Independent substitution in the documented C0..C9 order, in native source units.
				$terms = [1, 5, 50, 25, 250, 2500, 125, 1250, 12500, 125000];
				$expected = array_sum(array_map(fn($c, $t) => $c * $t, $raw, $terms));
				if(abs($actual['quantities'][$quantity]['value'] - $expected) > max(1e-8, abs($expected) * 1e-11)) throw new RuntimeException('Independent polynomial substitution differs');
				$references++;
			}
			$sets++;
		}
	} finally { $book->disconnectWorksheets(); }
	if(hash_file('sha256', $path) !== $hash) throw new RuntimeException('Original XLS changed during verification');
}
if(count($assignments) !== 5) throw new RuntimeException('Missing project HRH source models');
echo json_encode(['status' => 'PASS', 'files' => count($files), 'condition_sets' => $sets, 'original_coefficients_compared' => $coefficients, 'independent_polynomial_substitutions' => $references, 'project_models' => array_keys($assignments), 'source_files_modified' => false, 'independent_manufacturer_reference_points' => 0, 'database_used' => false], JSON_THROW_ON_ERROR)."\n";
