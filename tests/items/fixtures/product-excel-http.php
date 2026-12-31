<?php

if(PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }
$socket = (string)getenv('DEWAWI_IMPORT_TEST_SOCKET');
if(!str_starts_with($socket, '/tmp/dewawi-attribute-import-db-')) { http_response_code(404); exit; }
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if($path === '/workbook') {
	header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
	readfile(dirname($socket).'/http-workbook.xlsx');
	return;
}
if($path === '/fixture' && in_array($_GET['name'] ?? '', ['http-two-areas.xls', 'http-errors.xlsx', 'http-rounding.xlsx', 'http-keep.xlsx', 'http-visibility.xlsx', 'http-deviation.xlsx', 'http-address.xlsx', 'http-empty.xlsx', 'http-relations.xlsx', 'http-suppliers.xlsx', 'http-texts.xlsx', 'http-values.xlsx', 'http-models.xlsx'], true)) {
	header('Content-Type: application/octet-stream');
	readfile(dirname($socket).'/'.$_GET['name']);
	return;
}
if($path === '/ui.css' || $path === '/item-import.css') {
	header('Content-Type: text/css'); readfile(dirname(__DIR__, 3).'/css'.$path); return;
}
if($path === '/browser') {
	header('Content-Type: text/html; charset=UTF-8');
	readfile(__DIR__.'/product-excel-browser.html');
	return;
}
require __DIR__.'/product-import-http.php';
