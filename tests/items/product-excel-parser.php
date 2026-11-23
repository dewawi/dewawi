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
try {
	foreach(['Xls', 'Xlsx'] as $format) {
		$path = $directory.'/sample.'.strtolower($format);
		excelFixture($path, $format);
		$workbook = $parser->read($path, strtolower($format));
		$mapping = $parser->mapping($workbook);
		excelCheck($mapping === ['item' => 'Artikel', 'attribute' => 'Attribute', 'option' => 'Optionen'], $format.' mapping');
		$rows = $parser->rows($workbook, $mapping);
		excelCheck($rows['item'][0]['sku'] === '000123' && $rows['item'][0]['manufacturersku'] === '000042', $format.' leading zeroes');
		excelCheck($rows['item'][0]['price'] === '12.0468', $format.' recomputed formula price');
		excelCheck($rows['item'][0]['_line'] === 4 && $rows['attribute'][0]['description'] === '12,5 kW' && str_contains($rows['item'][0]['description'], "€</p>\n"), $format.' row numbers and Unicode HTML');
		excelCheck(count($rows['option']) === 2 && $rows['option'][0]['quantity'] === '0', $format.' rows and zero values');
		excelInvalid(fn() => $parser->read($path, $format === 'Xls' ? 'xlsx' : 'xls'), 'extension/content mismatch');
	}
	$path = $directory.'/cases.xlsx';
	foreach(['=1/0', '=WEBSERVICE("https://example.invalid")', '=HYPERLINK("file:///etc/passwd")', "='[other.xlsx]Sheet1'!A1", '=INDIRECT("A1")', '=UNKNOWN(1)', '=C4', '=SUM(A1:DX50000)'] as $formula) {
		excelFixture($path, 'Xlsx', static function($book) use ($formula) { $book->getSheet(0)->setCellValue('C4', $formula); });
		excelInvalid(fn() => $parser->read($path, 'xlsx'), $formula);
	}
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
		excelInvalid(fn() => $parser->read($path, 'xlsx'), 'circular/deep formula dependencies');
	}
	foreach(['"ART"000000', '0.00'] as $format) {
		excelFixture($path, 'Xlsx', static function($book) use ($format) { $book->getSheet(0)->setCellValue('A4', 123); $book->getSheet(0)->getStyle('A4')->getNumberFormat()->setFormatCode($format); });
		excelInvalid(fn() => $parser->read($path, 'xlsx'), 'ambiguous formatted identifier');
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
	foreach(['C4' => '#REF!', 'DX50001' => 'outside limits'] as $cell => $value) {
		excelFixture($path, 'Xlsx', static function($book) use ($cell, $value) { $book->getSheet(0)->setCellValueExplicit($cell, $value, DataType::TYPE_ERROR); });
		excelInvalid(fn() => $parser->read($path, 'xlsx'), 'error or oversized cell');
	}
	excelFixture($path, 'Xlsx', static function($book) { $book->getSheet(0)->getStyle('C4')->getNumberFormat()->setFormatCode('0.00%'); });
	excelInvalid(fn() => $parser->read($path, 'xlsx'), 'percentage ambiguity');
	excelFixture($path, 'Xlsx', static function($book) { $book->getSheet(0)->setCellValue('D3', 'title'); });
	excelInvalid(fn() => $parser->read($path, 'xlsx'), 'duplicate header');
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
		else excelInvalid(fn() => $parser->read($path, 'xls'), 'XLS '.$mutation.' cache fallback/active content');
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
		excelInvalid(fn() => $parser->read($path, strtolower($format)), $format.' referenced unsupported helper formula');
		excelFixture($path, $format, static function($book) { $book->createSheet()->setTitle('sql')->setCellValueExplicit('A1', '#VALUE!', DataType::TYPE_ERROR); $book->getSheet(0)->setCellValue('C4', "='sql'!A1"); });
		excelInvalid(fn() => $parser->read($path, strtolower($format)), $format.' referenced helper error');
		excelFixture($path, $format, static function($book) { $book->getSheet(0)->setCellValue('A4', 123); $book->getSheet(0)->getStyle('A4')->getNumberFormat()->setFormatCode('[$USD-409]000000'); });
		excelInvalid(fn() => $parser->read($path, strtolower($format)), $format.' currency annotation in SKU must not be stripped');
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
	printf("PASS: %d Excel parser, format, mapping, formula and security checks\n", $checks);
} finally {
	foreach(glob($directory.'/*') as $file) unlink($file);
	rmdir($directory);
}
