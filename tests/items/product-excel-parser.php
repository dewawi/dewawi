<?php

if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/fixtures/excel-import-fixtures.php';
use PhpOffice\PhpSpreadsheet\Cell\DataType;

$directory = sys_get_temp_dir().'/dewawi-excel-parser-'.bin2hex(random_bytes(8));
mkdir($directory, 0700);
$parser = new Items_Service_ExcelImport();
$checks = 0;
function excelCheck(bool $condition, string $message): void {
	global $checks;
	if(!$condition) throw new RuntimeException($message);
	$checks++;
}
function excelInvalid(callable $run, string $message): void {
	try { $run(); }
	catch(InvalidArgumentException $e) { excelCheck(true, $message); return; }
	throw new RuntimeException('Accepted '.$message);
}
// Replaces the cells of the first sheet's XML (from line 5 on) or adds a column style up to the sheet's last column and a
// height to every row, as Excel writes them.
function excelSheetXml(string $path, ?string $cells = null): void {
	$zip = new ZipArchive();
	$zip->open($path);
	$xml = $zip->getFromName('xl/worksheets/sheet1.xml');
	if($cells !== null) $xml = str_replace('</sheetData>', $cells.'</sheetData>', preg_replace('~<row r="(?:[5-9]|[1-9][0-9]+)".*?</row>~s', '', $xml));
	else $xml = preg_replace('~<row r="([0-9]+)"(?![^>]*\bht=)~', '<row r="$1" ht="15" customHeight="1"', preg_replace('~<sheetData~', '<cols><col min="1" max="10" width="12" customWidth="1"/><col min="11" max="16384" width="9" style="0" customWidth="1"/></cols><sheetData', preg_replace('~<cols>.*?</cols>~s', '', $xml), 1));
	$zip->addFromString('xl/worksheets/sheet1.xml', $xml);
	$zip->close();
}
// Cell and worksheet problems are collected per worksheet instead of aborting the whole workbook.
function excelError(string $path, string $reason, string $message, string $format = 'xlsx'): array {
	global $parser;
	$book = $parser->read($path, $format);
	$errors = [];
	foreach($book['sheets'] as $sheet) $errors = array_merge($errors, $sheet['errors'] ?? []);
	excelCheck(in_array($reason, array_column($errors, 'reason'), true), $message.': '.json_encode($errors));
	return $book;
}
try {
	foreach(['Xls', 'Xlsx'] as $format) {
		$path = $directory.'/sample.'.strtolower($format);
		excelFixture($path, $format);
		$workbook = $parser->read($path, strtolower($format));
		$mapping = $parser->mapping($workbook);
		excelCheck($mapping === ['item' => 'Artikel', 'attribute' => 'Attribute', 'option' => 'Optionen', 'relation' => '', 'document' => '', 'supplier' => '', 'term' => ''], $format.' mapping');
		$rows = $parser->rows($workbook, $mapping);
		excelCheck($rows['item'][0]['sku'] === '000123' && $rows['item'][0]['manufacturersku'] === '000042', $format.' leading zeroes');
		excelCheck($rows['item'][0]['price'] === '12.0468', $format.' recomputed formula price');
		excelCheck($rows['item'][0]['_line'] === 4 && $rows['attribute'][0]['description'] === '12,5 kW' && str_contains($rows['item'][0]['description'], "€</p>\n"), $format.' row numbers and Unicode HTML');
		excelCheck(count($rows['option']) === 2 && $rows['option'][0]['quantity'] === '0', $format.' rows and zero values');
		excelInvalid(fn() => $parser->read($path, $format === 'Xls' ? 'xlsx' : 'xls'), 'extension/content mismatch');
	}
	$path = $directory.'/cases.xlsx';
	foreach(['=1/0', '=WEBSERVICE("https://example.invalid")', '=HYPERLINK("file:///etc/passwd")', "='[other.xlsx]Sheet1'!A1", '=INDIRECT("A1")', '=UNKNOWN(1)', '=C4'] as $formula) {
		excelFixture($path, 'Xlsx', static function($book) use ($formula) { $book->getSheet(0)->setCellValue('C4', $formula); });
		// Unsupported functions are named so the user knows what to replace; other unsafe formulas stay generic.
		$function = preg_match('/^=([A-Z]+)\(/', $formula, $m) && $m[1] !== 'ROUND' ? $m[1] : null;
		$book = excelError($path, $function ? 'excel_function' : 'excel_formula', $formula);
		if($function) excelCheck($book['sheets']['Artikel']['errors'][0]['function'] === $function && $book['sheets']['Artikel']['errors'][0]['cell'] === 'Artikel!C4', $formula.' function not named: '.json_encode($book['sheets']['Artikel']['errors']));
		excelCheck($book['sheets']['Artikel']['rows'][0]['_invalid'] && $book['sheets']['Artikel']['rows'][0]['price'] === '' && count($book['sheets']['Optionen']['rows']) === 2, $formula.' did not keep other sheets readable');
	}
	excelFixture($path, 'Xlsx', static function($book) { $book->getSheet(0)->setCellValue('C4', '=SUM(A1:DX50000)'); });
	excelInvalid(fn() => $parser->read($path, 'xlsx'), 'oversized formula range remains a workbook limit');
	foreach([null, '12.0468', '999', '#VALUE!'] as $cache) {
		excelFixture($path);
		$zip = new ZipArchive(); $zip->open($path);
		$xml = new DOMDocument(); $xml->loadXML($zip->getFromName('xl/worksheets/sheet1.xml'));
		$xpath = new DOMXPath($xml);
		$cell = $xpath->query('//*[local-name()="c" and @r="C4"]')->item(0);
		foreach(iterator_to_array($cell->childNodes) as $child) if($child->localName === 'v') $cell->removeChild($child);
		if($cache !== null) { $node = $xml->createElementNS($cell->namespaceURI, 'v'); $node->appendChild($xml->createTextNode($cache)); $cell->appendChild($node); }
		if($cache === '#VALUE!') $cell->setAttribute('t', 'e'); else $cell->removeAttribute('t');
		$zip->addFromString('xl/worksheets/sheet1.xml', $xml->saveXML()); $zip->close();
		$book = $parser->read($path, 'xlsx');
		excelCheck($book['sheets']['Artikel']['rows'][0]['price'] === '12.0468', 'Cache incorrectly trusted');
		excelCheck(($cache === '12.0468') === !$book['warnings'], 'Cached-result warning incorrect');
	}
	foreach(["='Attribute'!E2", '=round(10.1234*1.19,4)', '=IF(1=1,ROUND(10.1234*1.19,4),0)', '=TEXT(123,"000000")', '=SUM(1,2,3)'] as $formula) {
		excelFixture($path, 'Xlsx', static function($book) use ($formula) { $book->getSheet(0)->setCellValue('C4', $formula); });
		try { $book = $parser->read($path, 'xlsx'); }
		catch(Throwable $e) { throw new RuntimeException('Supported formula failed: '.$formula, 0, $e); }
		excelCheck($book['sheets']['Artikel']['rows'][0]['price'] !== '', 'Supported formula failed');
	}
	foreach([true, false] as $cycle) {
		excelFixture($path, 'Xlsx', static function($book) use ($cycle) {
			$sheet = $book->createSheet()->setTitle('Helper');
			for($i = 1; $i <= 70; $i++) $sheet->setCellValue('A'.$i, '=A'.($i + 1));
			$sheet->setCellValue('A71', $cycle ? '=A1' : 5);
			$book->getSheet(0)->setCellValue('C4', "='helper'!A1");
		});
		excelError($path, 'excel_formula', 'circular/deep formula dependencies');
	}
	foreach(['"ART"000000', '0.00'] as $format) {
		excelFixture($path, 'Xlsx', static function($book) use ($format) { $book->getSheet(0)->setCellValue('A4', 123); $book->getSheet(0)->getStyle('A4')->getNumberFormat()->setFormatCode($format); });
		$book = excelError($path, 'excel_identity', 'ambiguous formatted identifier');
		excelCheck(!$book['sheets']['Artikel']['identities'], 'Unreadable SKU kept item identities reliable');
	}
	excelFixture($path, 'Xls', static function($book) { $book->getSheet(0)->getStyle('IV65536')->getNumberFormat()->setFormatCode('0.00'); });
	excelCheck(count($parser->read($path, 'xls')['sheets']['Artikel']['rows']) === 1, 'XLS formatting-only tail');

	excelFixture($path, 'Xlsx', static function($book) {
		$s = $book->getSheet(0);
		$s->setCellValue('A4', 123); $s->getStyle('A4')->getNumberFormat()->setFormatCode('000000');
		$s->setCellValue('C4', 12.3456);
		$s->getStyle('XFD1048576')->getNumberFormat()->setFormatCode('0.00');
	});
	$book = $parser->read($path, 'xlsx');
	excelCheck($book['sheets']['Artikel']['rows'][0]['sku'] === '000123' && $book['sheets']['Artikel']['rows'][0]['price'] === '12.3456', 'Formatted zeroes/decimal/formatting-only tail');
	// Only cells with content count toward the cell limit: a column style up to the last column with a height on every row
	// is read from a copy whose styles end at the last readable column; the original is named by its SHA-256 and the copy
	// is gone afterwards.
	$copies = glob(sys_get_temp_dir().'/dewawi-xlsx-*');
	excelFixture($path, 'Xlsx', static function($book) { for($line = 5; $line <= 3500; $line++) $book->getSheet(0)->setCellValue('A'.$line, 'S'.$line); });
	excelSheetXml($path);
	$book = $parser->read($path, 'xlsx');
	excelCheck(count($book['sheets']['Artikel']['rows']) === 3497 && $book['sheets']['Artikel']['rows'][3496]['sku'] === 'S3500' && $book['sha256'] === hash_file('sha256', $path), 'Styled columns counted as cells');
	excelCheck(glob(sys_get_temp_dir().'/dewawi-xlsx-*') === $copies, 'Narrowed copy left behind');
	// The limit itself stays: one cell with content over it refuses the file, as many empty styled cells do not.
	$row = static fn(int $line, string $cell): string => '<row r="'.$line.'">'.implode('', array_map(static fn($column) => sprintf($cell, PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($column).$line), range(1, 128))).'</row>';
	$rows = static fn(string $cell): string => implode('', array_map(static fn($line) => $row($line, $cell), range(5, 4 + intdiv(Items_Service_ExcelImport::MAX_CELLS, 128))));
	excelFixture($path, 'Xlsx');
	excelSheetXml($path, $rows('<c r="%s" s="0"/>'));
	excelCheck(count($parser->read($path, 'xlsx')['sheets']['Artikel']['rows']) === 1, 'Empty styled cells refused as content');
	excelSheetXml($path, $rows('<c r="%s"><v>1</v></c>').$row(5 + intdiv(Items_Service_ExcelImport::MAX_CELLS, 128), '<c r="%s"><v>1</v></c>'));
	excelInvalid(fn() => $parser->read($path, 'xlsx'), 'more cells with content than the limit');
	// A sheet kept elsewhere in the archive is counted as well.
	$move = static function(string $path): void {
		$zip = new ZipArchive();
		$zip->open($path);
		$zip->renameName('xl/worksheets/sheet1.xml', 'xl/data/sheet1.xml');
		foreach(['xl/_rels/workbook.xml.rels' => 'worksheets/sheet1.xml', '[Content_Types].xml' => '/xl/worksheets/sheet1.xml'] as $name => $target) $zip->addFromString($name, str_replace($target, str_replace('worksheets', 'data', $target), $zip->getFromName($name)));
		$zip->close();
	};
	excelFixture($path, 'Xlsx');
	$move($path);
	excelCheck(count($parser->read($path, 'xlsx')['sheets']['Artikel']['rows']) === 1, 'Moved sheet not read');
	excelFixture($path, 'Xlsx');
	excelSheetXml($path, $rows('<c r="%s"><v>1</v></c>').$row(5 + intdiv(Items_Service_ExcelImport::MAX_CELLS, 128), '<c r="%s"><v>1</v></c>'));
	$move($path);
	excelInvalid(fn() => $parser->read($path, 'xlsx'), 'more cells with content than the limit in a moved sheet');
	// The limit holds for the cells loaded, also where the XML count cannot see them: a sheet part whose prefix has a hyphen,
	// one in UTF-16, and one part that the workbook names four times with a third of the limit each.
	$over = $rows('<c r="%s"><v>1</v></c>').$row(5 + intdiv(Items_Service_ExcelImport::MAX_CELLS, 128), '<c r="%s"><v>1</v></c>');
	$recode = static function(string $path, callable $change): void {
		$zip = new ZipArchive();
		$zip->open($path);
		$zip->addFromString('xl/data/sheet1.xml', $change($zip->getFromName('xl/data/sheet1.xml')));
		$zip->close();
	};
	excelFixture($path, 'Xlsx');
	excelSheetXml($path, $over);
	$move($path);
	$recode($path, static fn(string $xml): string => str_replace('xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"', 'xmlns:a-b="http://schemas.openxmlformats.org/spreadsheetml/2006/main"', preg_replace('~<(/?)(?![?!])([A-Za-z])~', '<$1a-b:$2', $xml)));
	excelInvalid(fn() => $parser->read($path, 'xlsx'), 'more cells than the limit in a sheet with a hyphenated prefix');
	excelFixture($path, 'Xlsx');
	excelSheetXml($path, $over);
	$move($path);
	$recode($path, static fn(string $xml): string => "\xFF\xFE".mb_convert_encoding(preg_replace('~^<\?xml[^>]*\?>~', '<?xml version="1.0" encoding="UTF-16"?>', $xml), 'UTF-16LE', 'UTF-8'));
	excelInvalid(fn() => $parser->read($path, 'xlsx'), 'more cells than the limit in a UTF-16 sheet');
	excelFixture($path, 'Xlsx');
	excelSheetXml($path, implode('', array_map(static fn($line) => $row($line, '<c r="%s"><v>1</v></c>'), range(5, 5 + intdiv(Items_Service_ExcelImport::MAX_CELLS, 3 * 128)))));
	$zip = new ZipArchive();
	$zip->open($path);
	$workbook = $zip->getFromName('xl/workbook.xml');
	preg_match('~<sheet [^>]*r:id="[^"]+"[^>]*/>~', $workbook, $first);
	$sheets = ''; $relations = '';
	for($copy = 2; $copy <= 4; $copy++) {
		$sheets .= '<sheet name="Kopie'.$copy.'" sheetId="'.(90 + $copy).'" r:id="rIdCopy'.$copy.'"/>';
		$relations .= '<Relationship Id="rIdCopy'.$copy.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>';
	}
	$zip->addFromString('xl/workbook.xml', str_replace($first[0], $first[0].$sheets, $workbook));
	$zip->addFromString('xl/_rels/workbook.xml.rels', str_replace('</Relationships>', $relations.'</Relationships>', $zip->getFromName('xl/_rels/workbook.xml.rels')));
	$zip->close();
	excelInvalid(fn() => $parser->read($path, 'xlsx'), 'one sheet part named four times with more cells than the limit');
	excelFixture($path, 'Xlsx', static function($book) { $book->getSheet(0)->setCellValueExplicit('C4', '#REF!', DataType::TYPE_ERROR); });
	excelError($path, 'excel_formula', 'error cell');
	excelFixture($path, 'Xlsx', static function($book) { $book->getSheet(0)->setCellValueExplicit('DX50001', 'outside limits', DataType::TYPE_ERROR); });
	excelInvalid(fn() => $parser->read($path, 'xlsx'), 'oversized cell');
	excelFixture($path, 'Xlsx', static function($book) { $book->getSheet(0)->getStyle('C4')->getNumberFormat()->setFormatCode('0.00%'); });
	excelError($path, 'excel_percent', 'percentage ambiguity');
	excelFixture($path, 'Xlsx', static function($book) { $book->getSheet(0)->getStyle('C4')->getNumberFormat()->setFormatCode('dd.mm.yyyy'); });
	excelError($path, 'excel_date', 'date ambiguity');
	// Known column names are recognized regardless of case; unknown names stay as written and are reported.
	$known = static fn(string $column, ?string $type = null): bool => in_array($column, ['sku', 'title', 'price', 'manufacturersku', 'description', 'parentsku', 'set', 'value', 'quantity'], true);
	excelFixture($path, 'Xlsx', static function($book) { $book->getSheet(0)->fromArray(['SKU', 'Title', 'PRICE', 'ManufacturerSKU', 'Description', 'Preis'], null, 'A3'); });
	$book = $parser->read($path, 'xlsx', [], $known);
	$row = $book['sheets']['Artikel']['rows'][0];
	excelCheck($parser->mapping($book)['item'] === 'Artikel' && $row['sku'] === '000123' && $row['price'] === '12.0468' && $row['Preis'] === 'optional' && !isset($row['PRICE']), 'Case-insensitive headers: '.json_encode($row));
	$unknown = array_values(array_filter($book['warnings'], static fn($w) => $w['message'] === 'ITEMS_EXCEL_UNKNOWN_COLUMN'));
	excelCheck(count($unknown) === 1 && $unknown[0]['column'] === 'Preis' && $unknown[0]['cells'] === ['F3'], 'Unknown column notice: '.json_encode($book['warnings']));
	excelCheck(!array_filter($parser->read($path, 'xlsx')['warnings'], static fn($w) => $w['message'] === 'ITEMS_EXCEL_UNKNOWN_COLUMN'), 'Unknown columns reported without known columns');
	excelFixture($path, 'Xlsx', static function($book) { $book->getSheet(0)->setCellValue('F3', 'Price'); });
	$errors = $parser->read($path, 'xlsx', [], $known)['sheets']['Artikel']['errors'] ?? [];
	excelCheck(array_column($errors, 'reason') === ['excel_header'], 'Duplicate header after case folding: '.json_encode($errors));
	excelFixture($path, 'Xlsx', static function($book) { $book->getSheet(0)->setCellValue('D3', 'title'); });
	$book = excelError($path, 'excel_header', 'duplicate header');
	excelCheck(!$book['sheets']['Artikel']['readable'] && $book['sheets']['Artikel']['total'] === 1 && count($book['sheets']['Attribute']['rows']) === 1, 'Unreadable worksheet counts or other sheets incorrect');
	excelFixture($path, 'Xlsx', static function($book) { $book->getSheet(0)->setTitle('Data1'); $book->getSheet(1)->setTitle('Data2'); $book->getSheet(2)->setTitle('Data3'); });
	$book = $parser->read($path, 'xlsx');
	excelCheck($parser->mapping($book)['attribute'] === '', 'Ambiguous attributes auto-assigned');
	$mapping = $parser->mapping($book, ['item' => 'Data1', 'attribute' => 'Data2', 'option' => 'Data3']);
	$book = $parser->read($path, 'xlsx', $mapping);
	excelCheck(count($parser->rows($book, $mapping)['option']) === 2, 'Manual mapping failed');
	excelInvalid(fn() => $parser->rows($book, ['item' => 'Data1', 'attribute' => 'Data1', 'option' => 'Data3']), 'duplicate mapping');
	excelInvalid(fn() => $parser->rows($book, ['item' => 'Data1', 'attribute' => '', 'option' => 'Data3']), 'missing mapping');
	excelCheck($parser->mapping($book, ['item' => 'tampered'])['item'] === '', 'Invalid explicit mapping silently replaced');
	foreach(['<!DOCTYPE worksheet [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><worksheet>&xxe;</worksheet>', str_repeat('a', 25165825)] as $xml) {
		excelFixture($path);
		$zip = new ZipArchive(); $zip->open($path); $zip->addFromString('xl/worksheets/sheet1.xml', $xml); $zip->close();
		excelInvalid(fn() => $parser->read($path, 'xlsx'), 'entity or compression bomb');
	}
	foreach(['<c r="A50001" t="inlineStr"><is><t><![CDATA[hidden data]]></t></is></c>', '<c r="A50001"><f t="shared" si="0"/></c>'] as $cellXml) {
		excelFixture($path);
		$zip = new ZipArchive(); $zip->open($path);
		$xml = $zip->getFromName('xl/worksheets/sheet1.xml');
		$xml = str_replace('</sheetData>', '<row r="50001">'.$cellXml.'</row></sheetData>', $xml);
		$zip->addFromString('xl/worksheets/sheet1.xml', $xml); $zip->close();
		excelInvalid(fn() => $parser->read($path, 'xlsx'), 'out-of-range data must never be truncated');
	}
	foreach(['formula', 'macro', 'unused-helper', 'referenced-helper'] as $mutation) {
		excelFixture($path, 'Xls', static function($book) use ($mutation) {
			if(str_ends_with($mutation, '-helper')) $book->createSheet()->setTitle('Helper')->setCellValue('A1', '=1+1');
			if($mutation === 'referenced-helper') $book->getSheet(0)->setCellValue('C4', "='Helper'!A1");
		});
		$ole = new PhpOffice\PhpSpreadsheet\Shared\OLERead(); $ole->read($path);
		$stream = $ole->getStream($ole->wrkbook); $mutated = false;
		for($offset = 0; $offset + 4 < strlen($stream); $offset += 4 + $record['size']) {
			$record = unpack('vtype/vsize', substr($stream, $offset, 4));
			if(($mutation === 'formula' || str_ends_with($mutation, '-helper') && substr($stream, $offset + 4, 4) === str_repeat(chr(0), 4)) && $record['type'] === 0x0006) { $stream[$offset + 26] = chr(0xff); $mutated = true; break; }
			if($mutation === 'macro' && $record['type'] === 0x0085) { $stream[$offset + 9] = chr(1); $mutated = true; break; }
		}
		if(!$mutated) throw new RuntimeException('XLS mutation fixture missing target');
		$entry = new PhpOffice\PhpSpreadsheet\Shared\OLE\PPS\File(PhpOffice\PhpSpreadsheet\Shared\OLE::ascToUcs('Workbook'));
		$entry->append($stream);
		$root = new PhpOffice\PhpSpreadsheet\Shared\OLE\PPS\Root(time(), time(), [$entry]);
		$handle = fopen($path, 'wb'); $root->save($handle); fclose($handle);
		if($mutation === 'formula') {
			$baseline = (new PhpOffice\PhpSpreadsheet\Reader\Xls())->load($path);
			excelCheck($baseline->getSheet(0)->getCell('C4')->getDataType() !== DataType::TYPE_FORMULA, 'XLS fallback fixture did not exercise silent cache substitution');
			$baseline->disconnectWorksheets();
		}
		if($mutation === 'unused-helper') excelCheck(count($parser->read($path, 'xls')['sheets']['Artikel']['rows']) === 1, 'Undecodable unused XLS helper blocked the import');
		elseif($mutation === 'macro') excelInvalid(fn() => $parser->read($path, 'xls'), 'XLS active content');
		else excelError($path, 'excel_formula', 'XLS '.$mutation.' cache fallback', 'xls');
	}
	foreach(['Xls', 'Xlsx'] as $format) {
		excelFixture($path, $format, static function($book) {
			$header = new PhpOffice\PhpSpreadsheet\RichText\RichText();
			$header->createText('sku');
			$book->getSheet(0)->setCellValue('A3', $header);
		});
		excelCheck(count($parser->read($path, strtolower($format))['sheets']['Artikel']['rows']) === 1, $format.' rich text header compatibility');
		excelFixture($path, $format, static function($book) {
			$helper = $book->createSheet()->setTitle('sql');
			$helper->setCellValue('A1', '=ISBLANK(A2)');
			$helper->setCellValueExplicit('A2', '#REF!', DataType::TYPE_ERROR);
			$helper->setCellValue('A3', '=WEBSERVICE("https://example.invalid")');
			$item = $book->getSheet(0);
			$item->setCellValue('G4', '=ISBLANK(A1)');
			$item->setCellValue('H4', 10);
			$item->setCellValue('C4', '=ROUND(H4*1.19,4)');
			$item->setCellValue('A4', 123);$item->getStyle('A4')->getNumberFormat()->setFormatCode('[$-409]000000');
		});
		$book = $parser->read($path, strtolower($format));
		excelCheck($book['sheets']['Artikel']['rows'][0]['price'] === '11.9' && $book['sheets']['Artikel']['rows'][0]['sku'] === '000123', $format.' unused helpers, required unheaded dependency or locale number mask');
		excelCheck(count(array_filter($book['warnings'], static fn($w) => $w['message'] === 'ITEMS_EXCEL_UNNAMED_COLUMN')) === 2, 'Unnamed columns are not disclosed: '.json_encode($book['warnings']));
		excelFixture($path, $format, static function($book) { $book->createSheet()->setTitle('sql')->setCellValue('A1', '=ISBLANK(A2)'); $book->getSheet(0)->setCellValue('C4', "='sql'!A1"); });
		excelError($path, 'excel_function', $format.' referenced unsupported helper formula', strtolower($format));
		excelFixture($path, $format, static function($book) { $book->createSheet()->setTitle('sql')->setCellValueExplicit('A1', '#VALUE!', DataType::TYPE_ERROR); $book->getSheet(0)->setCellValue('C4', "='sql'!A1"); });
		excelError($path, 'excel_formula', $format.' referenced helper error', strtolower($format));
		excelFixture($path, $format, static function($book) { $book->getSheet(0)->setCellValue('A4', 123); $book->getSheet(0)->getStyle('A4')->getNumberFormat()->setFormatCode('[$USD-409]000000'); });
		excelError($path, 'excel_identity', $format.' currency annotation in SKU must not be stripped', strtolower($format));
	}
	excelFixture($path, 'Xlsx', static function($book) {
		$book->getSheet(0)->setTitle('Data1');$book->getSheet(1)->setTitle('Data2');$book->getSheet(2)->setTitle('Data3');
		$other = $book->createSheet()->setTitle('Not selected');
		$other->fromArray(['sku','title'], null, 'A1');$other->setCellValue('A2', 'synthetic-unused');$other->setCellValue('B2', '=UNKNOWN(1)');
	});
	$metadata = $parser->read($path, 'xlsx');
	excelCheck(!$metadata['sheets']['Data1']['rows'], 'Ambiguous mapping evaluated import data before selection');
	$mapped = $parser->read($path, 'xlsx', ['item'=>'Data1','attribute'=>'Data2','option'=>'Data3']);
	excelCheck(count($mapped['sheets']['Data3']['rows']) === 2, 'Explicit selection evaluated an unused candidate sheet');
	foreach(['xl/externalLinks/externalLink1.xml', 'xl/vbaProject.bin', 'xl/embeddings/object1.bin'] as $entry) {
		excelFixture($path);
		$zip = new ZipArchive(); $zip->open($path); $zip->addFromString($entry, 'test'); $zip->close();
		excelInvalid(fn() => $parser->read($path, 'xlsx'), 'active/external content');
	}
	file_put_contents($path, '<html><table><tr><td>sku</td></tr></table></html>');
	excelInvalid(fn() => $parser->read($path, 'xls'), 'HTML disguised as XLS');
	file_put_contents($path, "PK\x03\x04broken workbook");
	excelInvalid(fn() => $parser->read($path, 'xlsx'), 'malformed ZIP');
	// Every non-empty combination of optional areas is detected without manual selection in XLS and XLSX.
	$names = ['item' => 'Artikel', 'attribute' => 'Attribute', 'option' => 'Optionen'];
	foreach(['Xls', 'Xlsx'] as $format) for($combination = 1; $combination < 8; $combination++) {
		$present = array_filter(['item' => $combination & 1, 'attribute' => $combination & 2, 'option' => $combination & 4]);
		$file = $directory.'/combination.'.strtolower($format);
		excelFixture($file, $format, static function($book) use ($present, $names) {
			foreach(array_reverse($names, true) as $type => $name) if(!isset($present[$type])) $book->removeSheetByIndex($book->getIndex($book->getSheetByName($name)));
		});
		$book = $parser->read($file, strtolower($format));
		$expected = array_map(static fn($type) => isset($present[$type]) ? $names[$type] : '', array_combine(array_keys($names), array_keys($names))) + ['relation' => '', 'document' => '', 'supplier' => '', 'term' => ''];
		excelCheck(Items_Service_ExcelImport::resolved($book['areas']) && $parser->mapping($book) === $expected, $format.' combination '.$combination.' mapping: '.json_encode($book['areas']));
		$rows = $parser->rows($book, $expected);
		foreach($names as $type => $name) excelCheck((bool)$rows[$type] === isset($present[$type]) && (isset($present[$type]) || $book['areas'][$type]['state'] === 'missing'), $format.' combination '.$combination.' rows '.$type);
	}
	// Named but unsuitable sheets are reported, never ignored; an explicit "do not import" resolves them.
	excelFixture($path, 'Xlsx', static function($book) { $book->getSheet(2)->setCellValue('A1', 'sku'); });
	$book = $parser->read($path, 'xlsx');
	excelCheck($book['areas']['option']['state'] === 'invalid' && $book['areas']['option']['columns'] === ['parentsku'] && !$book['sheets']['Artikel']['rows'], 'Invalid named option sheet ignored or evaluated');
	$book = $parser->read($path, 'xlsx', ['option' => Items_Service_ExcelImport::NONE]);
	excelCheck($book['areas']['option']['state'] === 'skipped' && $parser->mapping($book)['option'] === '' && count($book['sheets']['Artikel']['rows']) === 1, 'Explicit skip failed');
	excelFixture($path, 'Xlsx', static function($book) { $book->getSheet(2)->removeRow(1, 3); });
	excelCheck($parser->read($path, 'xlsx')['areas']['option']['state'] === 'missing', 'Empty named sheet treated as an error');
	excelFixture($path, 'Xlsx', static function($book) { $book->getSheet(2)->removeRow(2, 2); });
	$book = $parser->read($path, 'xlsx');
	excelCheck($book['areas']['option']['state'] === 'detected' && $book['sheets']['Optionen']['total'] === 0 && count($parser->rows($book, $parser->mapping($book))['item']) === 1, 'Header-only option sheet');
	excelFixture($path, 'Xlsx', static function($book) { $book->getSheet(0)->removeRow(4); $book->getSheet(1)->removeRow(2); $book->getSheet(2)->removeRow(2, 2); });
	$book = $parser->read($path, 'xlsx');
	excelInvalid(fn() => $parser->rows($book, $parser->mapping($book)), 'workbook without any data rows');
	// Unnamed helper sheets with an import signature need a decision once named import sheets exist.
	excelFixture($path, 'Xlsx', static function($book) { $book->removeSheetByIndex(2); $book->createSheet()->setTitle('alt')->fromArray(['parentsku', 'title'], null, 'A1'); });
	$book = $parser->read($path, 'xlsx');
	excelCheck($book['areas']['option']['state'] === 'ambiguous' && $book['areas']['option']['candidates'] === ['alt'] && !$book['sheets']['Artikel']['rows'], 'Unnamed helper sheet auto-imported');
	excelCheck($parser->read($path, 'xlsx', ['option' => Items_Service_ExcelImport::NONE])['areas']['option']['state'] === 'skipped', 'Helper sheet could not be excluded');
	excelFixture($path);
	$book = $parser->read($path, 'xlsx', ['item' => 'Attribute', 'attribute' => 'Attribute']);
	excelCheck($book['areas']['item']['state'] === 'invalid' && $book['areas']['attribute']['state'] === 'invalid' && $book['areas']['item']['reason'] === 'duplicate', 'Duplicate explicit selection accepted');
	excelCheck($parser->read($path, 'xlsx', ['item' => ['array']])['areas']['item']['state'] === 'invalid', 'Malformed selection accepted');
	// Independent cell errors from different worksheets are all collected; identities stay sheet-scoped.
	excelFixture($path, 'Xlsx', static function($book) {
		$book->getSheet(0)->setCellValue('C4', '=1/0');
		$book->getSheet(1)->setCellValue('E2', '=UNKNOWN(1)');
		$book->getSheet(2)->getStyle('E3')->getNumberFormat()->setFormatCode('0%');
		$book->getSheet(2)->setCellValue('E3', 0.5);
	});
	$book = $parser->read($path, 'xlsx');
	excelCheck(array_map(static fn($sheet) => array_column($sheet['errors'] ?? [], 'line'), $book['sheets']) === ['Artikel' => [4], 'Attribute' => [2], 'Optionen' => [3]], 'Errors of all worksheets not collected: '.json_encode(array_map(static fn($sheet) => $sheet['errors'] ?? [], $book['sheets'])));
	excelCheck($book['sheets']['Artikel']['errors'][0]['cell'] === 'Artikel!C4' && $book['sheets']['Artikel']['identities'] && empty($book['sheets']['Optionen']['rows'][0]['_invalid']) && $book['sheets']['Optionen']['rows'][1]['_invalid'], 'Error cell or identity reliability incorrect');
	// Numeric cells are marked for later decimal normalization; identities and text stay unchanged.
	excelFixture($path, 'Xls', static function($book) {
		$sheet = $book->getSheet(0);
		$sheet->setCellValue('C4', '=10.123456*1');
		$sheet->setCellValue('G3', 'cost')->setCellValue('G4', '=0.1+0.2');
		$sheet->setCellValue('H3', 'specialprice')->setCellValueExplicit('H4', '1.234567', DataType::TYPE_STRING);
		$sheet->setCellValue('A4', 123)->getStyle('A4')->getNumberFormat()->setFormatCode('000000');
		$sheet->setCellValue('D4', 42);
	});
	$book = $parser->read($path, 'xls');
	$row = $book['sheets']['Artikel']['rows'][0];
	excelCheck($row['price'] === '10.123456' && $row['cost'] === '0.3' && $row['specialprice'] === '1.234567' && $row['sku'] === '000123' && $row['manufacturersku'] === '42', 'Excel values were rounded early or lost: '.json_encode($row));
	excelCheck($book['sheets']['Artikel']['numeric'] === [4 => ['price' => true, 'cost' => true]], 'Numeric markers incorrect: '.json_encode($book['sheets']['Artikel']['numeric']));
	// Commercial rounding is decimal-string based, half away from zero, without binary float drift.
	foreach([['12.34565', 4, '12.3457'], ['12.34564', 4, '12.3456'], ['-12.34565', 4, '-12.3457'], ['0.00005', 4, '0.0001'], ['-0.00004', 4, '0'], ['1.23449999', 4, '1.2345'], ['9999.99995', 4, '10000'], ['99999999.99995', 4, '100000000'], ['1.005', 2, '1.01'], ['2.5', 0, '3'], ['-2.5', 0, '-3'], ['12.3', 4, '12.3'], ['12', 4, '12'], ['0.1000', 4, '0.1000'], ['abc', 4, 'abc']] as [$value, $scale, $expected]) {
		excelCheck(Items_Service_ExcelImport::round($value, $scale) === $expected, 'Rounding '.$value.' to '.$scale.' gave '.Items_Service_ExcelImport::round($value, $scale));
	}
	// Equal notices are summarized by worksheet, column and cause.
	excelFixture($path, 'Xlsx', static function($book) {
		for($line = 5; $line <= 9; $line++) $book->getSheet(0)->setCellValue('A'.$line, 'S'.$line)->setCellValue('C'.$line, '=ROUND(2*'.$line.',4)')->setCellValue('J'.$line, 'helper');
	});
	$warnings = $parser->read($path, 'xlsx')['warnings'];
	$recalculated = array_values(array_filter($warnings, static fn($w) => $w['message'] === 'ITEMS_EXCEL_RECALCULATED'));
	excelCheck(count($recalculated) === 1 && $recalculated[0]['count'] === 6 && $recalculated[0]['column'] === 'price' && count($recalculated[0]['cells']) === 3, 'Recalculation notices not summarized: '.json_encode($warnings));
	excelCheck(count($warnings) === 2 && $warnings[1]['count'] === 5 && $warnings[1]['column'] === 'J', 'Helper column notices not summarized');
	printf("PASS: %d Excel parser, format, mapping, formula and security checks\n", $checks);
} finally {
	foreach(glob($directory.'/*') as $file) unlink($file);
	rmdir($directory);
}
