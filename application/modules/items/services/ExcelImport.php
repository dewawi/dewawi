<?php

use PhpOffice\PhpSpreadsheet\Calculation\Calculation;
use PhpOffice\PhpSpreadsheet\Calculation\Functions;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xls;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

// Excel is an input adapter; all business validation and writes remain in the import models.
class Items_Service_ExcelImport
{
	const MAX_BYTES = 10240000;
	const MAX_ROWS = 50000;
	const MAX_COLUMNS = 128;
	const MAX_CELLS = 400000;
	const REQUIRED = ['item' => ['sku'], 'attribute' => ['sku', 'title'], 'option' => ['parentsku', 'title']];
	private int $referenceCount = 0;

	public function read(string $path, string $extension, array $selected = []): array
	{
		$autoload = dirname(__DIR__, 4).'/vendor/autoload.php';
		if(PHP_VERSION_ID < 80200 || !is_file($autoload)) throw new InvalidArgumentException('ITEMS_EXCEL_DEPENDENCIES');
		require_once $autoload;
		$this->referenceCount = 0;
		if(!is_file($path) || filesize($path) < 8 || filesize($path) > self::MAX_BYTES) throw new InvalidArgumentException('ITEMS_EXCEL_FILE');
		$magic = file_get_contents($path, false, null, 0, 8);
		if($extension === 'xlsx' && substr($magic, 0, 4) === "PK\x03\x04") {
			$this->checkZip($path);
			$reader = new Xlsx();
		} elseif($extension === 'xls' && $magic === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
			$bytes = file_get_contents($path);
			foreach(['_VBA_PROJECT', 'VBA', 'Macros'] as $marker) if(str_contains($bytes, mb_convert_encoding($marker."\0", 'UTF-16LE', 'UTF-8'))) throw new InvalidArgumentException('ITEMS_EXCEL_ACTIVE_CONTENT');
			unset($bytes);
			$reader = new class extends Xls {
				private string $formulaLocation = '';
				public array $invalidFormulas = [];
				protected function readBlank(): void
				{
					// 5.12 calls the range filter for BLANK even with readEmptyCells=false.
					$this->readDefault();
				}
				protected function readFilepass(): void { throw new InvalidArgumentException('ITEMS_EXCEL_FILE'); }
				protected function readSheet(): void
				{
					if(ord($this->data[$this->pos + 9]) === 1) throw new InvalidArgumentException('ITEMS_EXCEL_ACTIVE_CONTENT');
					parent::readSheet();
				}
				protected function readFormula(): void
				{
					$this->formulaLocation = $this->phpSheetTitle.'!'.Coordinate::stringFromColumnIndex(self::getUInt2d($this->data, $this->pos + 6) + 1).(self::getUInt2d($this->data, $this->pos + 4) + 1);
					if($this->version !== self::XLS_BIFF8) $this->invalidFormulas[$this->formulaLocation] = true;
					parent::readFormula();
				}
				protected function getFormulaFromStructure(string $formulaStructure, string $baseCell = 'A1'): string
				{
					try { return parent::getFormulaFromStructure($formulaStructure, $baseCell); }
					// Remember undecodable formulas; only an unused helper may retain the reader's cache.
					catch(Throwable $e) { $this->invalidFormulas[$this->formulaLocation] = true; throw $e; }
				}
			};
		} else throw new InvalidArgumentException('ITEMS_EXCEL_FILE');
		$deadline = microtime(true) + 45;
		$limit = trim(ini_get('memory_limit'));
		$memory = $limit === '-1' ? 536870912 : (int)$limit * (match(strtolower(substr($limit, -1))) { 'g' => 1073741824, 'm' => 1048576, 'k' => 1024, default => 1 });
		$reader->setReadEmptyCells(false)->setIncludeCharts(false)->setAllowExternalImages(false)->setIsWhitelisted(static fn(string $path): bool => false);
		$info = $reader->listWorksheetInfo($path);
		if(!$info || count($info) > 12) throw new InvalidArgumentException('ITEMS_EXCEL_LIMIT');
		$reader->setReadFilter(new class($deadline, $reader instanceof Xlsx, $memory - 33554432) implements IReadFilter {
			private int $count = 0;
			public function __construct(private float $deadline, private bool $checkedXml, private int $memory) {}
			public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
			{
				if(++$this->count > Items_Service_ExcelImport::MAX_CELLS || microtime(true) > $this->deadline || memory_get_usage(true) > $this->memory) throw new InvalidArgumentException('ITEMS_EXCEL_LIMIT');
				if($row > Items_Service_ExcelImport::MAX_ROWS || Coordinate::columnIndexFromString($columnAddress) > Items_Service_ExcelImport::MAX_COLUMNS) {
					if($this->checkedXml) return false;
					throw new InvalidArgumentException('ITEMS_EXCEL_LIMIT');
				}
				return true;
			}
		});
		$book = null;
		try {
			$book = $reader->load($path);
			if($book->hasMacros()) throw new InvalidArgumentException('ITEMS_EXCEL_ACTIVE_CONTENT');
			$calculation = Calculation::getInstance($book);
			$calculation->cyclicFormulaCount = 0;
			$calculation->setInstanceArrayReturnType(Calculation::RETURN_ARRAY_AS_ARRAY);
			$sheets = []; $headers = []; $warnings = [];
			foreach($book->getAllSheets() as $sheet) {
				$header = $headers[$sheet->getTitle()] = $this->header($sheet);
				$sheets[$sheet->getTitle()] = ['columns' => array_values($header['columns']), 'rows' => [], 'header' => $header['line']];
			}
			$mapping = $this->mapping(['sheets' => $sheets], $selected);
			if(in_array('', $mapping, true) || count(array_unique($mapping)) !== 3) return ['sheets' => $sheets, 'warnings' => [], 'sha256' => hash_file('sha256', $path)];
			foreach($mapping as $name) if($headers[$name]['error']) throw new InvalidArgumentException($name.': '.$headers[$name]['error']);
			$invalid = $reader instanceof Xls ? $reader->invalidFormulas : [];
			$this->checkDependencies($book, $headers, $mapping, $invalid);
			foreach($mapping as $name) {
				$sheet = $book->getSheetByName($name);
				$header = $headers[$name];
				$records = [$header['line'] => $header['columns']]; $identityRisks = []; $ignored = [];
				foreach($sheet->getCellCollection()->getCoordinates() as $address) {
					if(microtime(true) > $deadline || memory_get_usage(true) > $memory - 33554432) throw new InvalidArgumentException('ITEMS_EXCEL_LIMIT');
					$cell = $sheet->getCell($address);
					[$column, $line] = Coordinate::coordinateFromString($address);
					$location = $sheet->getTitle().'!'.$address;
					$index = Coordinate::columnIndexFromString($column);
					if($line <= $header['line']) continue;
					if(!isset($header['columns'][$index])) {
						if(!isset($ignored[$index]) && (isset($invalid[$location]) || $cell->getValue() !== null && $cell->getValue() !== '')) {
							$ignored[$index] = true;
							if(count($warnings) < 30) $warnings[] = ['location' => $location, 'message' => 'ITEMS_EXCEL_UNNAMED_COLUMN'];
						}
						continue;
					}
					$value = $cell->getValue();
					if($cell->getDataType() === DataType::TYPE_FORMULA) {
						try { $value = $calculation->calculateCellValue($cell); }
						catch(Throwable $e) { throw new InvalidArgumentException($location.': ITEMS_EXCEL_FORMULA', 0, $e); }
						if(is_array($value)) {
							$values = Functions::flattenArray($value);
							if(count($values) !== 1) throw new InvalidArgumentException($location.': ITEMS_EXCEL_FORMULA');
							$value = $values[0];
						}
						if($cell->getOldCalculatedValue() === null || (string)$cell->getOldCalculatedValue() !== (string)$value) {
							if(count($warnings) < 30) $warnings[] = ['location' => $location, 'message' => 'ITEMS_EXCEL_RECALCULATED'];
						}
					}
					if($value instanceof RichText) $value = $value->getPlainText();
					if($cell->getDataType() === DataType::TYPE_ERROR || !is_scalar($value) && $value !== null || is_string($value) && preg_match('/^#(?:REF!|VALUE!|DIV\/0!|N\/A|NAME\?|NUM!|NULL!|SPILL!|CALC!|GETTING_DATA|Not Yet Implemented)/i', $value) || is_float($value) && !is_finite($value)) throw new InvalidArgumentException($location.': ITEMS_EXCEL_FORMULA');
					$format = preg_replace('/\[\$-[0-9a-f]+\]/i', '', $cell->getStyle()->getNumberFormat()->getFormatCode());
					if(is_int($value) || is_float($value)) {
						if(Date::isDateTimeFormatCode($format) || str_contains($format, '%')) throw new InvalidArgumentException($location.': ITEMS_EXCEL_NUMBER_FORMAT');
						if(!in_array($format, ['General', '@'], true) && !preg_match('/^0+$/D', $format) || abs($value) >= 1e15 || preg_match('/^00+$/D', $format) && floor($value) !== (float)$value) $identityRisks[$line][Coordinate::columnIndexFromString($column)] = true;
						// Pure zero masks carry significant leading zeroes (for example SKU 000123).
						$value = preg_match('/^00+$/D', $format) && floor($value) === (float)$value ? NumberFormat::toFormattedString($value, $format) : $this->number($value);
					}
					if(is_bool($value)) $value = $value ? '1' : '0';
					$value = (string)$value;
					if(strlen($value) > 131072 || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) throw new InvalidArgumentException($location.': ITEMS_EXCEL_CELL');
					if($value !== '') $records[$line][Coordinate::columnIndexFromString($column)] = $value;
				}
				ksort($records);
				try { $sheets[$sheet->getTitle()] = $this->table($records, $identityRisks); }
				catch(InvalidArgumentException $e) { throw new InvalidArgumentException($sheet->getTitle().': '.$e->getMessage(), 0, $e); }
			}
			return ['sheets' => $sheets, 'warnings' => $warnings, 'sha256' => hash_file('sha256', $path)];
		} finally {
			if($book) $book->disconnectWorksheets();
		}
	}

	private function number(int|float $value): string
	{
		// Excel stores at most 15 significant digits; avoid exposing binary float tails.
		$text = sprintf('%.15g', $value);
		if(!preg_match('/^(-?)([0-9]+)(?:\.([0-9]+))?[eE]([+-]?[0-9]+)$/D', $text, $m)) return $text;
		$digits = $m[2].($m[3] ?? '');
		$point = strlen($m[2]) + (int)$m[4];
		if($point <= 0) return $m[1].'0.'.str_repeat('0', -$point).$digits;
		if($point >= strlen($digits)) return $m[1].$digits.str_repeat('0', $point - strlen($digits));
		return $m[1].substr($digits, 0, $point).'.'.substr($digits, $point);
	}

	private function checkZip(string $path): void
	{
		$zip = new ZipArchive();
		if($zip->open($path, ZipArchive::RDONLY) !== true) throw new InvalidArgumentException('ITEMS_EXCEL_FILE');
		try {
			if($zip->numFiles > 1500 || $zip->locateName('xl/workbook.xml') === false || $zip->locateName('[Content_Types].xml') === false) throw new InvalidArgumentException('ITEMS_EXCEL_FILE');
			$total = 0; $names = [];
			for($i = 0; $i < $zip->numFiles; $i++) {
				$entry = $zip->statIndex($i);
				$name = $entry['name'];
				$total += $entry['size'];
				if(isset($names[$name]) || str_contains($name, '..') || str_contains($name, '\\') || str_starts_with($name, '/') || $entry['size'] > 25165824 || $total > 67108864 || $entry['size'] > max(1, $entry['comp_size']) * 1000 || ($entry['encryption_method'] ?? 0) !== 0) throw new InvalidArgumentException('ITEMS_EXCEL_LIMIT');
				$names[$name] = true;
				if(preg_match('~(?:vbaProject|externalLinks/|embeddings/|macrosheets/|activeX/)~i', $name)) throw new InvalidArgumentException('ITEMS_EXCEL_ACTIVE_CONTENT');
				if(preg_match('/\.(?:xml|rels)$/i', $name)) {
					$xml = $zip->getFromIndex($i);
					if($xml === false || preg_match('/<!\s*(?:DOCTYPE|ENTITY)/i', $xml)) throw new InvalidArgumentException('ITEMS_EXCEL_FILE');
					if($name === '[Content_Types].xml' && preg_match('/macroEnabled|vbaProject|macroSheet/i', $xml)) throw new InvalidArgumentException('ITEMS_EXCEL_ACTIVE_CONTENT');
					if(preg_match('~^xl/worksheets/[^/]+\.xml$~D', $name)) $this->checkXmlCells($xml);
					if($name === 'xl/styles.xml' && (strlen($xml) > 2097152 || substr_count($xml, '<xf') > 5000) || $name === 'xl/sharedStrings.xml' && strlen($xml) > 12582912) throw new InvalidArgumentException('ITEMS_EXCEL_LIMIT');
				}
			}
		} finally { $zip->close(); }
	}

	private function checkXmlCells(string $xml): void
	{
		$reader = new XMLReader();
		$reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT);
		try {
			while($reader->read()) {
				if($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'c') continue;
				$address = $reader->getAttribute('r');
				if(!$address || !preg_match('/^([A-Z]+)([1-9][0-9]*)$/D', $address, $m)) throw new InvalidArgumentException('ITEMS_EXCEL_CELL');
				if((int)$m[2] <= self::MAX_ROWS && Coordinate::columnIndexFromString($m[1]) <= self::MAX_COLUMNS) continue;
				$cell = new XMLReader();
				$cell->XML($reader->readOuterXml(), null, LIBXML_NONET | LIBXML_COMPACT);
				try {
					while($cell->read()) if($cell->nodeType === XMLReader::ELEMENT && ($cell->localName === 'f' || in_array($cell->localName, ['v', 't'], true) && trim($cell->readString()) !== '')) throw new InvalidArgumentException($address.': ITEMS_EXCEL_LIMIT');
				} finally { $cell->close(); }
			}
		} finally { $reader->close(); }
	}

	private function checkFormula(string $formula, string $sheet, string $address, $book): array
	{
		$location = $sheet.'!'.$address;
		if(strlen($formula) > 2048 || substr($formula, 0, 1) !== '=' || trim(substr($formula, 1)) === '') throw new InvalidArgumentException($location.': ITEMS_EXCEL_FORMULA');
		$functions = ['SUM', 'ROUND', 'ROUNDUP', 'ROUNDDOWN', 'MIN', 'MAX', 'ABS', 'IF', 'IFERROR', 'AND', 'OR', 'NOT', 'CONCATENATE', 'CONCAT', 'SUBSTITUTE', 'TRIM', 'LEFT', 'RIGHT', 'MID', 'LEN', 'TEXT', 'VALUE'];
		$offset = 1; $references = [];
		while($offset < strlen($formula)) {
			$rest = substr($formula, $offset);
			if(preg_match('/\A(?:\s+|"(?:[^"]|"")*"|(?:\d+(?:\.\d*)?|\.\d+)(?:[Ee][+-]?\d+)?|TRUE\b|FALSE\b)/i', $rest, $m)) { $offset += strlen($m[0]); continue; }
			if(preg_match('/\A([A-Z][A-Z0-9.]*)\s*\(/i', $rest, $m)) {
				if(!in_array(strtoupper($m[1]), $functions, true)) throw new InvalidArgumentException($location.': ITEMS_EXCEL_FORMULA');
				$offset += strlen($m[0]); continue;
			}
			if(preg_match("/\\A(?:(?:'(?:[^']|'')+'|[\\pL_][\\pL\\pN_.]*)!)?\\$?([A-Z]{1,3})\\$?([1-9][0-9]*)(?::\\$?([A-Z]{1,3})\\$?([1-9][0-9]*))?/iu", $rest, $m)) {
				$m[1] = strtoupper($m[1]);
				if(isset($m[3])) $m[3] = strtoupper($m[3]);
				if(Coordinate::columnIndexFromString($m[1]) > self::MAX_COLUMNS || (int)$m[2] > self::MAX_ROWS || isset($m[3]) && (Coordinate::columnIndexFromString($m[3]) > self::MAX_COLUMNS || (int)$m[4] > self::MAX_ROWS || abs(Coordinate::columnIndexFromString($m[3]) - Coordinate::columnIndexFromString($m[1]) + 1) * abs((int)$m[4] - (int)$m[2] + 1) > 20000)) throw new InvalidArgumentException($location.': ITEMS_EXCEL_LIMIT');
				$target = $sheet;
				if(($bang = strrpos($m[0], '!')) !== false) $target = str_replace("''", "'", trim(substr($m[0], 0, $bang), "'"));
				if(strpbrk($target, '[]:/\\') !== false || !$book->getSheetByName($target)) throw new InvalidArgumentException($location.': ITEMS_EXCEL_FORMULA');
				$target = $book->getSheetByName($target)->getTitle();
				$startColumn = Coordinate::columnIndexFromString(strtoupper($m[1]));
				$endColumn = isset($m[3]) ? Coordinate::columnIndexFromString(strtoupper($m[3])) : $startColumn;
				$endRow = (int)($m[4] ?? $m[2]);
				for($c = min($startColumn, $endColumn); $c <= max($startColumn, $endColumn); $c++) for($r = min((int)$m[2], $endRow); $r <= max((int)$m[2], $endRow); $r++) {
					if(++$this->referenceCount > 200000) throw new InvalidArgumentException($location.': ITEMS_EXCEL_LIMIT');
					$references[] = $target.'!'.Coordinate::stringFromColumnIndex($c).$r;
				}
				$offset += strlen($m[0]); continue;
			}
			if(preg_match('/\A[+*\/^&=<>(),%\-]/', $rest, $m)) { $offset++; continue; }
			throw new InvalidArgumentException($location.': ITEMS_EXCEL_FORMULA');
		}
		return $references;
	}

	private function header($sheet): array
	{
		foreach($sheet->getCellCollection()->getSortedCoordinates() as $address) {
			$value = $sheet->getCell($address)->getValue();
			if($value instanceof RichText) $value = $value->getPlainText();
			if(!is_string($value) || !in_array(trim($value), ['sku', 'parentsku'], true)) continue;
			[, $line] = Coordinate::coordinateFromString($address);
			$columns = []; $error = '';
			for($index = 1; $index <= self::MAX_COLUMNS; $index++) {
				$cellAddress = Coordinate::stringFromColumnIndex($index).$line;
				if(!$sheet->cellExists($cellAddress)) continue;
				$cell = $sheet->getCell($cellAddress);
				$field = $cell->getValue();
				if($field instanceof RichText) $field = $field->getPlainText();
				if($field === null || trim((string)$field) === '') continue;
				if(!is_string($field) || $cell->getDataType() === DataType::TYPE_FORMULA) { $error = $cellAddress.': ITEMS_EXCEL_HEADER'; continue; }
				$field = trim($field);
				if(in_array($field, $columns, true) || str_starts_with($field, '_')) $error = $cellAddress.': ITEMS_EXCEL_HEADER';
				$columns[$index] = $field;
			}
			return ['line' => $line, 'columns' => $columns, 'error' => $error];
		}
		return ['line' => null, 'columns' => [], 'error' => ''];
	}

	private function checkDependencies($book, array $headers, array $mapping, array $invalid): void
	{
		$depths = []; $visiting = []; $formulas = 0;
		$visit = function($sheet, string $address, int $depth) use (&$visit, &$depths, &$visiting, &$formulas, $book, $invalid): int {
			$location = $sheet->getTitle().'!'.$address;
			if(isset($visiting[$location]) || $depth > 64 || isset($invalid[$location])) throw new InvalidArgumentException($location.': ITEMS_EXCEL_FORMULA');
			if(isset($depths[$location])) return $depths[$location];
			if(!$sheet->cellExists($address)) return 0;
			$cell = $sheet->getCell($address);
			if($cell->getDataType() === DataType::TYPE_ERROR) throw new InvalidArgumentException($location.': ITEMS_EXCEL_FORMULA');
			if($cell->getDataType() !== DataType::TYPE_FORMULA) return $depths[$location] = 0;
			if(++$formulas > 20000) throw new InvalidArgumentException('ITEMS_EXCEL_LIMIT');
			$visiting[$location] = true;
			$references = $this->checkFormula((string)$cell->getValue(), $sheet->getTitle(), $address, $book);
			$length = 1;
			foreach($references as $reference) {
				$bang = strrpos($reference, '!');
				$length = max($length, 1 + $visit($book->getSheetByName(substr($reference, 0, $bang)), substr($reference, $bang + 1), $depth + 1));
			}
			unset($visiting[$location]);
			if($length > 64) throw new InvalidArgumentException($location.': ITEMS_EXCEL_FORMULA');
			return $depths[$location] = $length;
		};
		// Validate import cells and their complete dependency closure before executing a formula.
		foreach($mapping as $name) {
			$sheet = $book->getSheetByName($name); $header = $headers[$name];
			foreach($sheet->getCellCollection()->getCoordinates() as $address) {
				[$column, $line] = Coordinate::coordinateFromString($address);
				if($line > $header['line'] && isset($header['columns'][Coordinate::columnIndexFromString($column)])) $visit($sheet, $address, 1);
			}
		}
	}

	private function table(array $records, array $identityRisks): array
	{
		$headerLine = null; $columns = [];
		foreach($records as $line => $record) {
			$header = array_map('trim', $record);
			if(in_array('sku', $header, true) || in_array('parentsku', $header, true)) {
				foreach($header as $index => $field) {
					if($field === '') continue;
					if(in_array($field, $columns, true) || str_starts_with($field, '_')) throw new InvalidArgumentException('ITEMS_EXCEL_HEADER');
					$columns[$index] = $field;
				}
				$headerLine = $line;
				break;
			}
		}
		$rows = [];
		if($headerLine !== null) foreach($records as $line => $record) {
			if($line <= $headerLine || !array_filter($record, static fn($v) => trim($v) !== '')) continue;
			$row = [];
			foreach($columns as $index => $field) {
				if(isset($identityRisks[$line][$index]) && in_array($field, ['sku', 'parentsku', 'manufacturersku'], true)) throw new InvalidArgumentException('Row '.$line.': '.$field.' / ITEMS_EXCEL_NUMBER_FORMAT');
				$row[$field] = $record[$index] ?? '';
			}
			$row['_line'] = $line;
			$rows[] = $row;
		}
		return ['columns' => array_values($columns), 'rows' => $rows, 'header' => $headerLine];
	}

	public function mapping(array $workbook, array $selected = []): array
	{
		$mapping = [];
		foreach(self::REQUIRED as $type => $required) {
			if(array_key_exists($type, $selected)) {
				$name = $selected[$type];
				$mapping[$type] = is_string($name) && isset($workbook['sheets'][$name]) && !array_diff($required, $workbook['sheets'][$name]['columns']) ? $name : '';
				continue;
			}
			$candidates = [];
			foreach($workbook['sheets'] as $name => $sheet) {
				$columns = $sheet['columns'];
				if(array_diff($required, $columns)) continue;
				if($type !== 'option' && in_array('parentsku', $columns, true)) continue;
				if($type === 'item' && array_intersect(['value', 'set'], $columns)) continue;
				$candidates[] = (string)$name;
			}
			if(count($candidates) === 1) $mapping[$type] = $candidates[0];
			else {
				$aliases = ['item' => ['artikel', 'items', 'products', 'produkte'], 'attribute' => ['attribute', 'attributes', 'eigenschaften'], 'option' => ['optionen', 'options']];
				$named = array_values(array_filter($candidates, static fn($name) => in_array(mb_strtolower(trim($name)), $aliases[$type], true)));
				$mapping[$type] = count($named) === 1 ? $named[0] : '';
			}
		}
		return $mapping;
	}

	public function rows(array $workbook, array $mapping): array
	{
		if(count($mapping) !== 3 || count(array_unique($mapping)) !== 3) throw new InvalidArgumentException('ITEMS_EXCEL_MAPPING');
		$result = [];
		foreach(self::REQUIRED as $type => $required) {
			$name = $mapping[$type] ?? '';
			$sheet = $workbook['sheets'][$name] ?? null;
			if(!$sheet || array_diff($required, $sheet['columns'])) throw new InvalidArgumentException('ITEMS_EXCEL_MAPPING');
			foreach($sheet['rows'] as $row) foreach($required as $field) if(trim($row[$field]) === '') throw new InvalidArgumentException($name.'!'.$row['_line'].': '.$field.' / ITEMS_EXCEL_REQUIRED');
			$result[$type] = $sheet['rows'];
		}
		if(!$result['item']) throw new InvalidArgumentException('ITEMS_EXCEL_EMPTY');
		return $result;
	}
}
