<?php

use ZipStream\CompressionMethod;
use ZipStream\ZipStream;

// Writes product data sheets row by row into a ZIP stream: an xlsx workbook of text cells or CSV files with a manifest.
// PhpSpreadsheet keeps every cell in memory (about 330 MB for the 400,000 cells the import reads), so the workbook is
// written here as plain SpreadsheetML; the import reads it with PhpSpreadsheet like any other workbook. Its cells refer to
// shared strings, which the reader keeps as plain text: an inline text cell becomes a rich text object of about 40 %
// more memory when the export is read again. The reader turns the CR line breaks of a shared string into LF, so a text
// with CR stays an inline cell, which it reads exactly.
class Items_Service_ProductWorkbook
{
	// The custom document property and the manifest name that mark a product data export.
	const PROPERTY = 'dewawi-product-data';
	// Fixed worksheet names, as in the template; CSV files are named by the sheet key.
	const TITLES = ['items' => 'Artikel', 'attributes' => 'Attribute', 'options' => 'Optionen', 'relations' => 'Beziehungen', 'documents' => 'Unterlagen', 'suppliers' => 'Lieferanten', 'terms' => 'Konditionen', 'templates' => Items_Service_ProductArchive::READ_ONLY['templates'], 'gaps' => Items_Service_ProductArchive::READ_ONLY['gaps'], 'hints' => Items_Service_ProductArchive::READ_ONLY['hints']];
	// Bounds of the index of repeated shared strings: entries, their bytes and the longest text shared.
	const INDEX_ENTRIES = 131072;
	const INDEX_BYTES = 8388608;
	const INDEX_LENGTH = 1024;

	private ZipStream $zip;
	private string $format;
	private array $sheets = [];
	private $current = null;
	// The shared strings written so far, the text cells and, within the bounds, the index of each repeated short text.
	private $strings = null;
	private int $stringCount = 0;
	private int $cellCount = 0;
	private array $stringIndex = [];
	private int $indexBytes = 0;

	// $stream receives the archive; $format is xlsx or csv.
	public function __construct($stream, string $format)
	{
		require_once dirname(__DIR__, 4).'/vendor/autoload.php';
		if(!in_array($format, ['xlsx', 'csv'], true)) throw new InvalidArgumentException('Unknown product data format');
		$this->format = $format;
		$this->zip = new ZipStream(outputStream: $stream, sendHttpHeaders: false, defaultCompressionMethod: CompressionMethod::DEFLATE, defaultEnableZeroHeader: false, enableZip64: false);
		if($format === 'xlsx') $this->strings = fopen('php://temp/maxmemory:8388608', 'w+');
	}

	// Starts a sheet with its header; the rows follow through row().
	public function sheet(string $name, array $header): void
	{
		if(!isset(self::TITLES[$name])) throw new InvalidArgumentException('Unknown product data sheet');
		$this->close();
		$this->current = fopen('php://temp/maxmemory:8388608', 'w+');
		$this->sheets[] = $name;
		if($this->format === 'csv') {
			DEEC_List::writeCsvRows($this->current, $header, [], true);
			return;
		}
		fwrite($this->current, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n".'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>');
		$this->xmlRow(1, $header);
	}

	public function row(array $values, int $line): void
	{
		if($this->format === 'csv') fputcsv($this->current, array_map(static fn($value) => DEEC_List::neutralizeFormula((string)($value ?? ''), true), $values), ';', '"', '');
		else $this->xmlRow($line, $values);
	}

	// The bytes of the current sheet so far, before compression.
	public function bytes(): int
	{
		return $this->current ? ftell($this->current) : 0;
	}

	// The bytes of the shared strings of all sheets so far, before compression.
	public function stringBytes(): int
	{
		return $this->strings ? ftell($this->strings) : 0;
	}

	// Adds the manifest or document property and ends the archive.
	public function finish(array $manifest): void
	{
		$this->close();
		$json = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
		if($this->format === 'csv') {
			$this->zip->addFile(fileName: 'manifest.json', data: $json."\n");
			$this->zip->finish();
			return;
		}
		$sheets = $relations = $types = '';
		foreach($this->sheets as $index => $name) {
			$number = $index + 1;
			$sheets .= '<sheet name="'.self::TITLES[$name].'" sheetId="'.$number.'" r:id="rId'.$number.'"/>';
			$relations .= '<Relationship Id="rId'.$number.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$number.'.xml"/>';
			$types .= '<Override PartName="/xl/worksheets/sheet'.$number.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
		}
		$head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n";
		$this->zip->addFile(fileName: '[Content_Types].xml', data: $head.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/><Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/><Override PartName="/docProps/custom.xml" ContentType="application/vnd.openxmlformats-officedocument.custom-properties+xml"/>'.$types.'</Types>');
		$this->zip->addFile(fileName: '_rels/.rels', data: $head.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/custom-properties" Target="docProps/custom.xml"/></Relationships>');
		$this->zip->addFile(fileName: 'docProps/custom.xml', data: $head.'<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/custom-properties" xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes"><property fmtid="{D5CDD505-2E9C-101B-9397-08002B2CF9AE}" pid="2" name="'.self::PROPERTY.'"><vt:lpwstr>'.self::xml($json).'</vt:lpwstr></property></Properties>');
		$this->zip->addFile(fileName: 'xl/workbook.xml', data: $head.'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'.$sheets.'</sheets></workbook>');
		$this->zip->addFile(fileName: 'xl/_rels/workbook.xml.rels', data: $head.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$relations.'<Relationship Id="rId'.(count($this->sheets) + 1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/><Relationship Id="rId'.(count($this->sheets) + 2).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/></Relationships>');
		$table = fopen('php://temp/maxmemory:8388608', 'w+');
		fwrite($table, $head.'<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="'.$this->cellCount.'" uniqueCount="'.$this->stringCount.'">');
		rewind($this->strings);
		stream_copy_to_stream($this->strings, $table);
		fwrite($table, '</sst>');
		rewind($table);
		$this->zip->addFileFromStream(fileName: 'xl/sharedStrings.xml', stream: $table);
		fclose($table);
		// Style 1 is text (@) and style 2 text with the quote prefix that keeps a spreadsheet from running a formula.
		$this->zip->addFile(fileName: 'xl/styles.xml', data: $head.'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/><xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" quotePrefix="1"/></cellXfs></styleSheet>');
		$this->zip->finish();
	}

	private function close(): void
	{
		if(!$this->current) return;
		if($this->format === 'xlsx') fwrite($this->current, '</sheetData></worksheet>');
		rewind($this->current);
		$number = count($this->sheets);
		$this->zip->addFileFromStream(fileName: $this->format === 'csv' ? $this->sheets[$number - 1].'.csv' : 'xl/worksheets/sheet'.$number.'.xml', stream: $this->current);
		fclose($this->current);
		$this->current = null;
	}

	// Every value is a text cell referring to a shared string, or inline with a CR; empty values leave no cell, like an empty
	// cell of the import.
	private function xmlRow(int $line, array $values): void
	{
		$cells = '';
		foreach(array_values($values) as $index => $value) {
			$value = (string)($value ?? '');
			if($value === '') continue;
			$style = DEEC_List::neutralizeFormula($value) === $value ? 1 : 2;
			$space = trim($value) === $value ? '' : ' xml:space="preserve"';
			if(str_contains($value, "\r")) $cells .= '<c r="'.self::column($index + 1).$line.'" t="inlineStr" s="'.$style.'"><is><t'.$space.'>'.self::xml($value).'</t></is></c>';
			else $cells .= '<c r="'.self::column($index + 1).$line.'" t="s" s="'.$style.'"><v>'.$this->string($value, $space).'</v></c>';
		}
		fwrite($this->current, '<row r="'.$line.'">'.$cells.'</row>');
	}

	// The shared string index of $value. Repeated short texts share one entry while the index stays within its bounds; any
	// other text gets an entry of its own, so the memory of the export stays bounded.
	private function string(string $value, string $space): int
	{
		$this->cellCount++;
		if(isset($this->stringIndex[$value])) return $this->stringIndex[$value];
		fwrite($this->strings, '<si><t'.$space.'>'.self::xml($value).'</t></si>');
		$index = $this->stringCount++;
		if(strlen($value) <= self::INDEX_LENGTH && count($this->stringIndex) < self::INDEX_ENTRIES && $this->indexBytes + strlen($value) <= self::INDEX_BYTES) {
			$this->stringIndex[$value] = $index;
			$this->indexBytes += strlen($value);
		}
		return $index;
	}

	public static function column(int $index): string
	{
		$name = '';
		for(; $index > 0; $index = intdiv($index - 1, 26)) $name = chr(65 + ($index - 1) % 26).$name;
		return $name;
	}

	// SpreadsheetML text: XML escapes, CR kept as a character reference, and characters XML 1.0 cannot hold (and a literal
	// _xHHHH_) in the _xHHHH_ form that spreadsheets decode; invalid UTF-8 becomes a replacement character.
	private static function xml(string $value): string
	{
		$value = preg_replace_callback('/_(?=x[0-9A-Fa-f]{4}_)|[\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]/u', static fn($match) => sprintf('_x%04X_', mb_ord($match[0], 'UTF-8')), mb_scrub($value, 'UTF-8'));
		return str_replace("\r", '&#13;', htmlspecialchars($value, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
	}
}
