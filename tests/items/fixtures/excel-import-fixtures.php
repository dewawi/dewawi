<?php

require_once dirname(__DIR__, 3).'/vendor/autoload.php';
// The documents sheet takes its columns and names from the documents list of the library.
require_once dirname(__DIR__, 3).'/application/services/DocumentList.php';
require_once dirname(__DIR__, 3).'/application/modules/items/services/ExcelImport.php';
// The workbook reader recognises the product data export by its marker.
foreach(['ProductWorkbook', 'ProductArchive'] as $service) require_once dirname(__DIR__, 3).'/application/modules/items/services/'.$service.'.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

function excelFixture(string $path, string $format = 'Xlsx', ?callable $change = null, int $options = 2): void
{
	$book = new Spreadsheet();
	$item = $book->getActiveSheet()->setTitle('Artikel');
	$item->setCellValue('A1', 'Synthetic workbook; no customer data');
	$item->fromArray(['sku', 'title', 'price', 'manufacturersku', 'description', 'technical'], null, 'A3');
	$item->setCellValueExplicit('A4', '000123', DataType::TYPE_STRING);
	$item->setCellValue('B4', 'Gerät #Nennleistung# #sku#');
	$item->setCellValue('C4', '=ROUND(10.1234*1.19,4)');
	$item->setCellValueExplicit('D4', '000042', DataType::TYPE_STRING);
	$item->setCellValue('E4', "<p>Größe & Kühlung €</p>\nSecond line");
	$item->setCellValue('F4', 'optional');
	$attribute = $book->createSheet()->setTitle('Attribute');
	$attribute->fromArray(['sku', 'title', 'description', 'set', 'value'], null, 'A1');
	$attribute->fromArray(['000123', 'Nennleistung', '12,5 kW', 'Technik', '12,5'], null, 'A2');
	$attribute->setCellValueExplicit('A2', '000123', DataType::TYPE_STRING);
	$option = $book->createSheet()->setTitle('Optionen');
	$option->fromArray(['parentsku', 'sku', 'title', 'set', 'price', 'quantity'], null, 'A1');
	for($i = 1; $i <= $options; $i++) {
		$option->fromArray(['000123', 'OPT'.$i, 'Zubehör #Nennleistung# '.$i, 'Gruppe '.($i % 12), '2,5000', '0'], null, 'A'.($i + 1));
		$option->setCellValueExplicit('A'.($i + 1), '000123', DataType::TYPE_STRING);
	}
	if($change) $change($book);
	$class = 'PhpOffice\\PhpSpreadsheet\\Writer\\'.$format;
	$writer = new $class($book);
	$writer->setPreCalculateFormulas(false);
	$writer->save($path);
	$book->disconnectWorksheets();
}
