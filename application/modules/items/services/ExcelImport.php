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
	// A column style of a sheet (<col min="11" max="16384" …/>) with its first and last column.
	private const COLUMN_STYLE = '/<(?:\w+:)?col\b(?=[^>]*\bmin=["\']([0-9]+)["\'])(?=[^>]*\bmax=["\']([0-9]+)["\'])[^>]*?(?:\/>|>\s*<\/(?:\w+:)?col>)/';
	// Uncompressed bytes of the shared strings of a workbook.
	const MAX_SHARED_STRINGS = 12582912;
	const REQUIRED = ['item' => ['sku'], 'attribute' => ['sku', 'title'], 'option' => ['parentsku', 'title'], 'relation' => ['sku', 'type', 'relatedsku'], 'document' => Application_Service_DocumentList::REQUIRED, 'supplier' => ['sku', 'supplier'], 'term' => ['supplier', 'type', 'value']];
	const ALIASES = ['item' => ['artikel', 'items', 'products', 'produkte'], 'attribute' => ['attribute', 'attributes', 'eigenschaften'], 'option' => ['optionen', 'options'], 'relation' => ['beziehungen', 'relations'], 'document' => Application_Service_DocumentList::ALIASES, 'supplier' => ['lieferanten', 'suppliers'], 'term' => ['konditionen', 'terms', 'lieferantenkonditionen']];
	const IDENTITIES = ['sku', 'parentsku', 'manufacturersku', 'relatedsku'];
	// Column names the parser itself relies on; further known names come from the import models.
	const CORE = ['sku', 'parentsku', 'title', 'set', 'value'];
	// Excel forbids brackets in sheet names, so this explicit "do not import" choice never names a sheet.
	const NONE = '[none]';
	// The export's attribute templates are read only: their sheet is never imported, only named in a notice.
	const READ_ONLY = ['merkmalsvorlagen', 'attribute templates', 'templates', 'lücken', 'gaps', 'hinweise', 'hints'];
	private int $referenceCount = 0;
	private array $functions = [];
	// fn(string $column, ?string $area = null): bool tells known import columns (all areas for null).
	private $known = null;
	private array $required;
	private array $aliases;
	private array $columns = [];
	private array $versioned = [];

	// The areas of an import with their required columns and sheet names; the product import's by default. The first required
	// column of each area marks its header row. $columns are further fixed names of a column (field => names), read as the
	// field regardless of case; a file naming one field twice is refused as before. A fixed name of a $versioned field may be
	// followed by the version of the file ("Listino 2027", "Listenpreis 2027_1", "Preis 4.2027").
	public function __construct(array $required = self::REQUIRED, array $aliases = self::ALIASES, array $columns = [], array $versioned = [])
	{
		$this->required = $required;
		$this->aliases = array_intersect_key($aliases, $required);
		foreach($columns as $field => $names) foreach($names as $name) $this->columns[mb_strtolower($name)] = $field;
		$this->versioned = $versioned;
	}

	public function required(): array { return $this->required; }

	// The field a column name stands for: one of the fixed names, otherwise the name itself. A version holds a four-digit year,
	// so a numbered column ("Preis 2") stays unread.
	public function column(string $name): string
	{
		$key = mb_strtolower(trim($name));
		if(isset($this->columns[$key])) return $this->columns[$key];
		if($this->versioned && preg_match('~^(.+?)[ _]+(?:[0-9]{1,2}[._/-])*(?:19|20)[0-9]{2}(?:[._/-][0-9]{1,2})*$~uD', $key, $match) && in_array($this->columns[$match[1]] ?? null, $this->versioned, true)) return $this->columns[$match[1]];
		return $name;
	}

	// The rows of each imported sheet are serialized while the workbook is read: its many small objects and the rows built
	// beside them share memory pages, and the rows alone would keep those pages taken after the workbook is freed (about
	// 100 MB above the memory in use for a catalog of 535 items). Unpacked once the workbook is freed, they fill few pages.
	public function read(string $path, string $extension, array $selected = [], ?callable $known = null): array
	{
		$result = $this->load($path, $extension, $selected, $known);
		gc_collect_cycles();
		gc_mem_caches();
		foreach($result['sheets'] as $name => $sheet) if(is_string($sheet)) $result['sheets'][$name] = unserialize($sheet, ['allowed_classes' => false]);
		return $result;
	}

	private function load(string $path, string $extension, array $selected, ?callable $known): array
	{
		$this->known = $known;
		$autoload = dirname(__DIR__, 4).'/vendor/autoload.php';
		if(PHP_VERSION_ID < 80200 || !is_file($autoload)) throw new InvalidArgumentException('ITEMS_EXCEL_DEPENDENCIES');
		require_once $autoload;
		$this->referenceCount = 0;
		$this->functions = [];
		if(!is_file($path) || filesize($path) < 8 || filesize($path) > self::MAX_BYTES) throw new InvalidArgumentException('ITEMS_EXCEL_FILE');
		$magic = file_get_contents($path, false, null, 0, 8);
		$wide = [];
		if($extension === 'xlsx' && substr($magic, 0, 4) === "PK\x03\x04") {
			$wide = $this->checkZip($path);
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
		// The reader checks each styled column against each row: a style up to the sheet's last column, as Excel writes it, would
		// cost millions of checks without a cell. A copy whose column styles end at the last readable column is read instead.
		$copy = $wide ? tempnam(sys_get_temp_dir(), 'dewawi-xlsx-') : false;
		try {
			return $this->book($reader, $path, $copy === false ? $path : $this->narrow($path, $copy, $wide), $selected, $known, $deadline, $memory);
		} finally {
			if($copy !== false && is_file($copy)) unlink($copy);
		}
	}

	// Reads the workbook from $source, a narrowed copy of $path or $path itself; the result names the SHA-256 of $path.
	private function book($reader, string $path, string $source, array $selected, ?callable $known, float $deadline, int $memory): array
	{
		$info = $reader->listWorksheetInfo($source);
		if(!$info || count($info) > 12) throw new InvalidArgumentException('ITEMS_EXCEL_LIMIT');
		$reader->setReadFilter(new class($deadline, $reader instanceof Xlsx, $memory - 33554432) implements IReadFilter {
			private int $count = 0;
			public function __construct(private float $deadline, private bool $checkedXml, private int $memory) {}
			public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
			{
				// The cells of an xlsx file are counted in its XML: the checks of styled columns and rows here are no cells.
				if(!$this->checkedXml && ++$this->count > Items_Service_ExcelImport::MAX_CELLS || microtime(true) > $this->deadline || memory_get_usage(true) > $this->memory) throw new InvalidArgumentException('ITEMS_EXCEL_LIMIT');
				if($row > Items_Service_ExcelImport::MAX_ROWS || Coordinate::columnIndexFromString($columnAddress) > Items_Service_ExcelImport::MAX_COLUMNS) {
					if($this->checkedXml) return false;
					throw new InvalidArgumentException('ITEMS_EXCEL_LIMIT');
				}
				return true;
			}
		});
		$book = null;
		try {
			$book = $reader->load($source);
			// The XML count above is the early check; the cells actually loaded are the limit, whatever path, prefix or
			// encoding a sheet part has and however often the workbook names it.
			$cells = 0;
			foreach($book->getAllSheets() as $sheet) if(($cells += count($sheet->getCellCollection()->getCoordinates())) > self::MAX_CELLS) throw new InvalidArgumentException('ITEMS_EXCEL_LIMIT');
			if($book->hasMacros()) throw new InvalidArgumentException('ITEMS_EXCEL_ACTIVE_CONTENT');
			$calculation = Calculation::getInstance($book);
			$calculation->cyclicFormulaCount = 0;
			$calculation->setInstanceArrayReturnType(Calculation::RETURN_ARRAY_AS_ARRAY);
			$sheets = []; $headers = [];
			foreach($book->getAllSheets() as $sheet) {
				$header = $headers[$sheet->getTitle()] = $this->header($sheet);
				$sheets[$sheet->getTitle()] = ['columns' => array_values($header['columns']), 'rows' => [], 'header' => $header['line'], 'content' => $header['content']] + ($header['renamed'] ? ['renamed' => $header['renamed']] : []);
			}
			$areas = $this->areas(['sheets' => $sheets], $selected);
			$warnings = [];
			foreach(array_keys($sheets) as $name) if($this->isReadOnly((string)$name)) self::readOnly($warnings, (string)$name);
			$result = ['sheets' => $sheets, 'areas' => $areas, 'warnings' => array_values($warnings), 'sha256' => hash_file('sha256', $path)] + self::exported($book->getProperties()->getCustomPropertyValue(Items_Service_ProductWorkbook::PROPERTY));
			// Ambiguous or invalid areas are resolved by the user before any import cell is evaluated.
			if(!self::resolved($areas)) return $result;
			$mapping = array_filter($this->mapping($result));
			$invalid = $reader instanceof Xls ? $reader->invalidFormulas : [];
			$failed = $this->checkDependencies($book, $headers, $mapping, $invalid);
			foreach($mapping as $type => $name) {
				$sheet = $book->getSheetByName($name);
				$header = $headers[$name];
				$records = []; $errors = []; $numeric = []; $identityRisks = [];
				foreach($sheet->getCellCollection()->getCoordinates() as $address) {
					if(microtime(true) > $deadline || memory_get_usage(true) > $memory - 33554432) throw new InvalidArgumentException('ITEMS_EXCEL_LIMIT');
					[$column, $line] = Coordinate::coordinateFromString($address);
					if($line <= $header['line']) continue;
					$cell = $sheet->getCell($address);
					$location = $sheet->getTitle().'!'.$address;
					$index = Coordinate::columnIndexFromString($column);
					if($header['error'] !== '') {
						// Unreliable headers make the sheet unreadable; only its data lines are counted.
						if(isset($invalid[$location]) || $cell->getValue() !== null && $cell->getValue() !== '') $records[$line] = [];
						continue;
					}
					if(!isset($header['columns'][$index])) {
						if(isset($invalid[$location]) || $cell->getValue() !== null && $cell->getValue() !== '') self::warn($warnings, $name, $column, $address, 'ITEMS_EXCEL_UNNAMED_COLUMN');
						continue;
					}
					if(isset($failed[$location])) { $errors[$line][$index] = $failed[$location]; continue; }
					[$value, $reason] = $this->value($cell, $calculation, $warnings, $name, $header['columns'][$index], $address);
					if($reason === null && (is_int($value) || is_float($value))) {
						$format = preg_replace('/\[\$-[0-9a-f]+\]/i', '', $cell->getStyle()->getNumberFormat()->getFormatCode());
						if(Date::isDateTimeFormatCode($format)) $reason = 'excel_date';
						elseif(str_contains($format, '%')) $reason = 'excel_percent';
						else {
							if(!in_array($format, ['General', '@'], true) && !preg_match('/^0+$/D', $format) || abs($value) >= 1e15 || preg_match('/^00+$/D', $format) && floor($value) !== (float)$value) $identityRisks[$line][$index] = true;
							// Pure zero masks carry significant leading zeroes (for example SKU 000123).
							if(preg_match('/^00+$/D', $format) && floor($value) === (float)$value) $value = NumberFormat::toFormattedString($value, $format);
							else { $value = $this->number($value); $numeric[$line][$index] = true; }
						}
					}
					if($reason === null) {
						if(is_bool($value)) $value = $value ? '1' : '0';
						$value = (string)$value;
						if(strlen($value) > 131072 || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) $reason = 'excel_cell';
					}
					if($reason !== null) $errors[$line][$index] = ['reason' => $reason, 'cell' => $location];
					elseif($value !== '') $records[$line][$index] = $value;
					else $records[$line] ??= [];
				}
				$sheets[$name] = $this->table($sheets[$name], $type, $name, $header, $records, $errors, $numeric, $identityRisks);
				if($known && $header['error'] === '') $this->unknown($warnings, $sheets[$name], $type, $name, $header);
				$sheets[$name] = serialize($sheets[$name]);
			}
			return ['sheets' => $sheets, 'warnings' => array_values($warnings)] + $result;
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
		if($point >= strlen($digits)) return $m[1].$digits.str_repeat('0', $point - strlen($digits));
		// PHP writes for example -4.0e-5; the mantissa's trailing zero is not a significant decimal place.
		$digits = rtrim($digits, '0');
		if($point <= 0) return $m[1].'0.'.str_repeat('0', -$point).$digits;
		return $m[1].substr($digits, 0, $point).'.'.substr($digits, $point);
	}

	// Unknown columns are reported once with their header cell.
	private function unknown(array &$warnings, array $sheet, string $type, string $name, array $header): void
	{
		foreach(self::unknownColumns($header['columns'], $sheet['rows'], $type, $this->known) as $index => $column) self::warn($warnings, $name, $column, Coordinate::stringFromColumnIndex($index).$header['line'], 'ITEMS_EXCEL_UNKNOWN_COLUMN');
	}

	// Columns that no import of the area reads; item columns used as #placeholders# are known.
	public static function unknownColumns(array $columns, array $rows, string $type, callable $known): array
	{
		$result = [];
		foreach($columns as $index => $column) {
			if($known($column, $type)) continue;
			if($type === 'item') foreach($rows as $row) foreach($row as $value) if(is_string($value) && str_contains($value, '#'.$column.'#')) continue 3;
			$result[$index] = $column;
		}
		return $result;
	}

	// Checks the archive and the cells of its sheets; gives the sheets whose column styles go beyond the readable columns.
	private function checkZip(string $path): array
	{
		$zip = new ZipArchive();
		if($zip->open($path, ZipArchive::RDONLY) !== true) throw new InvalidArgumentException('ITEMS_EXCEL_FILE');
		try {
			if($zip->numFiles > 1500 || $zip->locateName('xl/workbook.xml') === false || $zip->locateName('[Content_Types].xml') === false) throw new InvalidArgumentException('ITEMS_EXCEL_FILE');
			$total = 0; $names = []; $cells = 0; $wide = [];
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
					// Every part with sheet data is checked, wherever the workbook keeps it.
					if(preg_match('~^xl/worksheets/[^/]+\.xml$~D', $name) || preg_match('/<(?:\w+:)?sheetData\b/', $xml)) {
						if(($cells += $this->checkXmlCells($xml)) > self::MAX_CELLS) throw new InvalidArgumentException('ITEMS_EXCEL_LIMIT');
						if(preg_match_all(self::COLUMN_STYLE, $xml, $styles) && max(array_map('intval', $styles[2])) > self::MAX_COLUMNS) $wide[] = $name;
					}
					if($name === 'xl/styles.xml' && (strlen($xml) > 2097152 || substr_count($xml, '<xf') > 5000) || $name === 'xl/sharedStrings.xml' && strlen($xml) > self::MAX_SHARED_STRINGS) throw new InvalidArgumentException('ITEMS_EXCEL_LIMIT');
				}
			}
		} finally { $zip->close(); }
		return $wide;
	}

	// Writes the file to $copy with every column style cut at the last readable column; styles that start behind it are left out.
	private function narrow(string $path, string $copy, array $sheets): string
	{
		$zip = new ZipArchive();
		if(!copy($path, $copy) || $zip->open($copy) !== true) throw new InvalidArgumentException('ITEMS_EXCEL_FILE');
		foreach($sheets as $name) {
			$xml = preg_replace_callback(self::COLUMN_STYLE, static fn(array $m): string => (int)$m[1] > self::MAX_COLUMNS ? ''
				: preg_replace('/\bmax=["\'][0-9]+["\']/', 'max="'.min((int)$m[2], self::MAX_COLUMNS).'"', $m[0], 1), (string)$zip->getFromName($name));
			if($xml === null || !$zip->addFromString($name, $xml)) throw new InvalidArgumentException('ITEMS_EXCEL_FILE');
		}
		if(!$zip->close()) throw new InvalidArgumentException('ITEMS_EXCEL_FILE');
		return $copy;
	}

	// Checks the cells of a sheet beyond the readable area and counts its cells with content (an empty, only styled cell is none).
	private function checkXmlCells(string $xml): int
	{
		$cells = 0;
		$reader = new XMLReader();
		$reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT);
		try {
			while($reader->read()) {
				if($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'c') continue;
				$address = $reader->getAttribute('r');
				if(!$address || !preg_match('/^([A-Z]+)([1-9][0-9]*)$/D', $address, $m)) throw new InvalidArgumentException('ITEMS_EXCEL_CELL');
				if((int)$m[2] <= self::MAX_ROWS && Coordinate::columnIndexFromString($m[1]) <= self::MAX_COLUMNS) { if(!$reader->isEmptyElement) $cells++; continue; }
				$cell = new XMLReader();
				$cell->XML($reader->readOuterXml(), null, LIBXML_NONET | LIBXML_COMPACT);
				try {
					while($cell->read()) if($cell->nodeType === XMLReader::ELEMENT && ($cell->localName === 'f' || in_array($cell->localName, ['v', 't'], true) && trim($cell->readString()) !== '')) throw new InvalidArgumentException($address.': ITEMS_EXCEL_LIMIT');
				} finally { $cell->close(); }
			}
		} finally { $reader->close(); }
		return $cells;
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
				if(!in_array(strtoupper($m[1]), $functions, true)) {
					$this->functions[$location] = strtoupper($m[1]);
					throw new InvalidArgumentException($location.': ITEMS_EXCEL_FUNCTION');
				}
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
		$content = false;
		foreach($sheet->getCellCollection()->getSortedCoordinates() as $address) {
			$value = $sheet->getCell($address)->getValue();
			if($value instanceof RichText) $value = $value->getPlainText();
			if($value !== null && $value !== '') $content = true;
			if(!is_string($value) || !in_array(mb_strtolower(trim($this->column($value))), array_column($this->required, 0), true)) continue;
			[, $line] = Coordinate::coordinateFromString($address);
			$columns = []; $renamed = []; $error = '';
			for($index = 1; $index <= self::MAX_COLUMNS; $index++) {
				$cellAddress = Coordinate::stringFromColumnIndex($index).$line;
				if(!$sheet->cellExists($cellAddress)) continue;
				$cell = $sheet->getCell($cellAddress);
				$field = $cell->getValue();
				if($field instanceof RichText) $field = $field->getPlainText();
				if($field === null || trim((string)$field) === '') continue;
				if(!is_string($field) || $cell->getDataType() === DataType::TYPE_FORMULA) { $error = $sheet->getTitle().'!'.$cellAddress; continue; }
				$field = trim($field);
				if(($name = $this->column($field)) !== $field) { $renamed[$name] = $field; $field = $name; }
				// Known names are matched regardless of case (SKU, Title, PRICE); a name that then occurs twice is ambiguous.
				$lower = mb_strtolower($field);
				if($lower !== $field && (in_array($lower, self::CORE, true) || $this->known && ($this->known)($lower))) $field = $lower;
				if(in_array($field, $columns, true) || str_starts_with($field, '_')) $error = $sheet->getTitle().'!'.$cellAddress;
				$columns[$index] = $field;
			}
			return ['line' => $line, 'columns' => $columns, 'renamed' => $renamed, 'error' => $error, 'content' => true];
		}
		return ['line' => null, 'columns' => [], 'renamed' => [], 'error' => '', 'content' => $content];
	}

	private function value($cell, Calculation $calculation, array &$warnings, string $sheet, string $field, string $address): array
	{
		$value = $cell->getValue();
		$formula = $cell->getDataType() === DataType::TYPE_FORMULA;
		if($formula) {
			try { $value = $calculation->calculateCellValue($cell); }
			catch(Throwable $e) { return [null, 'excel_formula']; }
			if(is_array($value)) {
				$values = Functions::flattenArray($value);
				if(count($values) !== 1) return [null, 'excel_formula'];
				$value = $values[0];
			}
		}
		if($value instanceof RichText) $value = $value->getPlainText();
		if($cell->getDataType() === DataType::TYPE_ERROR || !is_scalar($value) && $value !== null || is_string($value) && preg_match('/^#(?:REF!|VALUE!|DIV\/0!|N\/A|NAME\?|NUM!|NULL!|SPILL!|CALC!|GETTING_DATA|Not Yet Implemented)/i', $value) || is_float($value) && !is_finite($value)) return [null, 'excel_formula'];
		if($formula && ($cell->getOldCalculatedValue() === null || (string)$cell->getOldCalculatedValue() !== (string)$value)) self::warn($warnings, $sheet, $field, $address, 'ITEMS_EXCEL_RECALCULATED');
		return [$value, null];
	}

	// The templates sheet of a product data workbook; other imports (such as price lists) have none.
	private function isReadOnly(string $name): bool { return isset($this->required['attribute']) && in_array(mb_strtolower(trim($name)), self::READ_ONLY, true); }

	// A read-only sheet is named once, without columns or cells.
	public static function readOnly(array &$warnings, string $sheet): void
	{
		$warnings[$sheet."\0\0ITEMS_EXCEL_READ_ONLY"] = ['sheet' => $sheet, 'column' => '', 'message' => 'ITEMS_EXCEL_READ_ONLY', 'count' => 0, 'cells' => []];
	}

	// Equal non-blocking notices are summarized per worksheet, column and cause.
	private static function warn(array &$warnings, string $sheet, string $column, string $address, string $message): void
	{
		$key = $sheet."\0".$column."\0".$message;
		$warnings[$key] ??= ['sheet' => $sheet, 'column' => $column, 'message' => $message, 'count' => 0, 'cells' => []];
		$warnings[$key]['count']++;
		if(count($warnings[$key]['cells']) < 3) $warnings[$key]['cells'][] = $address;
	}

	private function checkDependencies($book, array $headers, array $mapping, array $invalid): array
	{
		$depths = []; $visiting = []; $broken = []; $failed = []; $formulas = 0;
		$visit = function($sheet, string $address, int $depth) use (&$visit, &$depths, &$visiting, &$broken, &$formulas, $book, $invalid): int {
			$location = $sheet->getTitle().'!'.$address;
			if(isset($broken[$location])) throw new InvalidArgumentException($broken[$location]);
			// Depth is relative to the evaluated import cell and therefore never cached as broken.
			if($depth > 64) throw new InvalidArgumentException($location.': ITEMS_EXCEL_DEPTH');
			if(isset($visiting[$location]) || isset($invalid[$location])) throw new InvalidArgumentException($location.': ITEMS_EXCEL_FORMULA');
			if(isset($depths[$location])) return $depths[$location];
			if(!$sheet->cellExists($address)) return 0;
			$cell = $sheet->getCell($address);
			if($cell->getDataType() === DataType::TYPE_ERROR) throw new InvalidArgumentException($location.': ITEMS_EXCEL_FORMULA');
			if($cell->getDataType() !== DataType::TYPE_FORMULA) return $depths[$location] = 0;
			if(++$formulas > 20000) throw new InvalidArgumentException('ITEMS_EXCEL_LIMIT');
			$visiting[$location] = true;
			try {
				$references = $this->checkFormula((string)$cell->getValue(), $sheet->getTitle(), $address, $book);
				$length = 1;
				foreach($references as $reference) {
					$bang = strrpos($reference, '!');
					$length = max($length, 1 + $visit($book->getSheetByName(substr($reference, 0, $bang)), substr($reference, $bang + 1), $depth + 1));
				}
				if($length > 64) throw new InvalidArgumentException($location.': ITEMS_EXCEL_FORMULA');
			} catch(InvalidArgumentException $e) {
				if(preg_match('/: ITEMS_EXCEL_(?:FORMULA|FUNCTION)$/D', $e->getMessage())) $broken[$location] = $e->getMessage();
				throw $e;
			} finally { unset($visiting[$location]); }
			return $depths[$location] = $length;
		};
		// Validate each import cell and its complete dependency closure before executing a formula.
		foreach($mapping as $name) {
			$sheet = $book->getSheetByName($name); $header = $headers[$name];
			if($header['error'] !== '') continue;
			foreach($sheet->getCellCollection()->getCoordinates() as $address) {
				[$column, $line] = Coordinate::coordinateFromString($address);
				if($line <= $header['line'] || !isset($header['columns'][Coordinate::columnIndexFromString($column)])) continue;
				try { $visit($sheet, $address, 1); }
				catch(InvalidArgumentException $e) {
					if(str_ends_with($e->getMessage(), 'ITEMS_EXCEL_LIMIT')) throw $e;
					$cell = strstr($e->getMessage(), ': ', true);
					$failed[$sheet->getTitle().'!'.$address] = str_ends_with($e->getMessage(), 'ITEMS_EXCEL_FUNCTION') ? ['reason' => 'excel_function', 'cell' => $cell, 'function' => $this->functions[$cell]] : ['reason' => 'excel_formula', 'cell' => $cell];
				}
			}
		}
		return $failed;
	}

	private function table(array $sheet, string $type, string $name, array $header, array $records, array $errors, array $numeric, array $identityRisks): array
	{
		$columns = $header['columns'];
		$sheet += ['errors' => [], 'numeric' => [], 'readable' => $header['error'] === '', 'identities' => $header['error'] === ''];
		if($header['error'] !== '') {
			$sheet['errors'][] = ['line' => $header['line'], 'field' => '', 'reason' => 'excel_header', 'cell' => $header['error']];
			$sheet['total'] = count($records);
			return $sheet;
		}
		$lines = array_keys($records + $errors);
		sort($lines);
		foreach($lines as $line) {
			$record = $records[$line] ?? [];
			if(!isset($errors[$line]) && !array_filter($record, static fn($v) => trim($v) !== '')) continue;
			foreach($columns as $index => $field) {
				if(isset($identityRisks[$line][$index]) && in_array($field, self::IDENTITIES, true)) $errors[$line][$index] ??= ['reason' => 'excel_identity', 'cell' => $name.'!'.Coordinate::stringFromColumnIndex($index).$line];
			}
			$row = [];
			foreach($columns as $index => $field) $row[$field] = isset($errors[$line][$index]) ? '' : ($record[$index] ?? '');
			$row['_line'] = $line;
			if(isset($errors[$line])) {
				// Rows with unreadable cells are reported but excluded from business checks.
				$row['_invalid'] = true;
				ksort($errors[$line]);
				foreach($errors[$line] as $index => $error) {
					$sheet['errors'][] = ['line' => $line, 'field' => $columns[$index], 'reason' => $error['reason'], 'cell' => $error['cell']] + array_intersect_key($error, ['function' => true]);
					if($columns[$index] === $this->required[$type][0]) $sheet['identities'] = false;
				}
			}
			if(isset($numeric[$line])) ksort($numeric[$line]);
			foreach($numeric[$line] ?? [] as $index => $true) if(!in_array($columns[$index], self::IDENTITIES, true)) $sheet['numeric'][$line][$columns[$index]] = true;
			$sheet['rows'][] = $row;
		}
		$sheet['total'] = count($sheet['rows']);
		return $sheet;
	}

	// Areas are optional: detected, selected, skipped and missing areas are resolved; ambiguous or invalid ones need a choice.
	public function areas(array $workbook, array $selected = []): array
	{
		$sheets = $workbook['sheets'];
		$areas = []; $named = []; $taken = [];
		foreach($sheets as $name => $sheet) foreach($this->aliases as $type => $aliases) if(in_array(mb_strtolower(trim((string)$name)), $aliases, true)) $named[$type][] = (string)$name;
		foreach($this->required as $type => $required) {
			if(!array_key_exists($type, $selected) || $selected[$type] === '') continue;
			$name = $selected[$type];
			if($name === self::NONE) $areas[$type] = ['state' => 'skipped', 'sheet' => ''];
			elseif(is_string($name) && isset($sheets[$name]) && !array_diff($required, $sheets[$name]['columns'])) $areas[$type] = ['state' => 'selected', 'sheet' => $name];
			else $areas[$type] = ['state' => 'invalid', 'sheet' => '', 'reason' => 'selection'];
		}
		foreach($areas as $area) if($area['sheet'] !== '') $taken[$area['sheet']] = true;
		foreach($named as $type => $names) if(!isset($areas[$type])) foreach($names as $name) $taken[$name] = true;
		foreach($this->required as $type => $required) {
			if(isset($areas[$type])) continue;
			$names = $named[$type] ?? [];
			if(count($names) > 1) $areas[$type] = ['state' => 'ambiguous', 'sheet' => '', 'candidates' => $names];
			elseif($names) {
				$sheet = $sheets[$names[0]];
				if(!array_diff($required, $sheet['columns'])) $areas[$type] = ['state' => 'detected', 'sheet' => $names[0]];
				elseif($sheet['header'] === null && !$sheet['content']) $areas[$type] = ['state' => 'missing', 'sheet' => ''];
				// A worksheet named for this area is never ignored silently.
				else $areas[$type] = ['state' => 'invalid', 'sheet' => '', 'reason' => 'columns', 'source' => $names[0], 'columns' => array_values(array_diff($required, $sheet['columns']))];
			} else {
				$candidates = [];
				foreach($sheets as $name => $sheet) if(!isset($taken[(string)$name]) && !$this->isReadOnly((string)$name) && $this->fits($type, $sheet['columns'])) $candidates[] = (string)$name;
				// Unnamed candidates are only trusted in workbooks without any named import sheet.
				if(!$candidates) $areas[$type] = ['state' => 'missing', 'sheet' => ''];
				elseif(count($candidates) === 1 && !$named) $areas[$type] = ['state' => 'detected', 'sheet' => $candidates[0]];
				else $areas[$type] = ['state' => 'ambiguous', 'sheet' => '', 'candidates' => $candidates];
			}
		}
		$used = [];
		foreach($areas as $type => $area) if($area['sheet'] !== '') $used[$area['sheet']][] = $type;
		foreach($used as $name => $types) if(count($types) > 1) foreach($types as $type) $areas[$type] = ['state' => $areas[$type]['state'] === 'selected' ? 'invalid' : 'ambiguous', 'sheet' => '', 'reason' => 'duplicate', 'candidates' => [$name]];
		return array_merge(array_fill_keys(array_keys($this->required), null), $areas);
	}

	private function fits(string $type, array $columns): bool
	{
		if(array_diff($this->required[$type], $columns)) return false;
		if($type !== 'option' && in_array('parentsku', $columns, true)) return false;
		if($type !== 'relation' && in_array('relatedsku', $columns, true)) return false;
		if($type !== 'document' && in_array('document', $columns, true)) return false;
		if(!in_array($type, ['supplier', 'term'], true) && in_array('supplier', $columns, true)) return false;
		return $type !== 'item' || !array_intersect(['value', 'set'], $columns);
	}

	public static function resolved(array $areas): bool
	{
		foreach($areas as $area) if(in_array($area['state'], ['ambiguous', 'invalid'], true)) return false;
		return true;
	}

	// The product data export marks its workbook with a document property; an unreadable or foreign value is no marker.
	// 'export' and the profile of the export (see profile()).
	private static function exported($value): array
	{
		$none = ['export' => false, 'profile' => null];
		if(!is_string($value) || strlen($value) > Items_Service_ProductArchive::MANIFEST_BYTES) return $none;
		try { $manifest = json_decode($value, true, 8, JSON_THROW_ON_ERROR); } catch(JsonException $e) { return $none; }
		if(!is_array($manifest) || ($manifest['format'] ?? null) !== Items_Service_ProductWorkbook::PROPERTY || ($manifest['version'] ?? null) !== 1) return $none;
		return ['export' => true, 'profile' => self::profile($manifest)];
	}

	// The profile a product data manifest names: only 'ai' is read, and only to store changed values as from AI and
	// unchecked, which grants nothing; any other or missing profile imports as before.
	public static function profile(array $manifest): ?string
	{
		return ($manifest['profile'] ?? null) === 'ai' ? 'ai' : null;
	}

	// Imported areas map to their worksheet, every other area to an empty string.
	public function mapping(array $workbook, array $selected = []): array
	{
		$areas = $selected || !isset($workbook['areas']) ? $this->areas($workbook, $selected) : $workbook['areas'];
		return array_map(static fn($area) => in_array($area['state'], ['detected', 'selected'], true) ? $area['sheet'] : '', $areas);
	}

	public static function selection(array $mapping): array
	{
		return array_map(static fn($sheet) => $sheet === '' ? self::NONE : $sheet, $mapping);
	}

	public function rows(array $workbook, array $mapping): array
	{
		if(!isset($workbook['areas']) || !self::resolved($workbook['areas']) || $mapping !== $this->mapping($workbook)) throw new InvalidArgumentException('ITEMS_EXCEL_MAPPING');
		$result = []; $data = false;
		foreach($mapping as $type => $name) {
			$result[$type] = $name === '' ? [] : $workbook['sheets'][$name]['rows'];
			if($name !== '' && $workbook['sheets'][$name]['total'] > 0) $data = true;
		}
		if(!$data) throw new InvalidArgumentException('ITEMS_EXCEL_EMPTY');
		return $result;
	}

	// Commercial rounding (half away from zero) of an already normalized decimal string.
	public static function round(string $value, int $scale): string
	{
		if(!preg_match('/^(-?)([0-9]+)\.([0-9]+)$/D', $value, $m) || strlen($m[3]) <= $scale) return $value;
		$digits = $m[2].substr($m[3], 0, $scale);
		if($m[3][$scale] >= '5') {
			for($i = strlen($digits) - 1; $i >= 0 && $digits[$i] === '9'; $i--) $digits[$i] = '0';
			$digits = $i < 0 ? '1'.$digits : substr_replace($digits, (string)($digits[$i] + 1), $i, 1);
		}
		$integer = ltrim($scale ? substr($digits, 0, -$scale) : $digits, '0') ?: '0';
		$fraction = rtrim($scale ? substr($digits, -$scale) : '', '0');
		$result = $integer.($fraction !== '' ? '.'.$fraction : '');
		return ($result !== '0' ? $m[1] : '').$result;
	}
}
