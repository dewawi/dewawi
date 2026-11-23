<?php

if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$socket = $argv[1] ?? '';
require __DIR__.'/product-import-bootstrap.php';
$path = $argv[2] ?? '';
if($path !== dirname($socket).'/workbook.xlsx') throw new RuntimeException('Isolated workbook path required');
$book = (new Items_Service_ExcelImport())->read($path, 'xlsx');
$mapping = (new Items_Service_ExcelImport())->mapping($book);
$import = new Items_Service_WorkbookImport();
echo "START\n";
flush();
$preview = $import->process($book, $mapping);
$import->process($book, $mapping, $preview['fingerprint']);
echo "DONE\n";
