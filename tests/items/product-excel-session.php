<?php

if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root.'/library'.PATH_SEPARATOR.get_include_path());
require_once 'Zend/Loader/Autoloader.php';
Zend_Loader_Autoloader::getInstance();
require __DIR__.'/fixtures/excel-import-fixtures.php';
require $root.'/application/modules/items/services/WorkbookUpload.php';
$directory = sys_get_temp_dir().'/dewawi-excel-session-'.bin2hex(random_bytes(8));
mkdir($directory, 0700);
ini_set('session.save_path', $directory);
Zend_Registry::set('Client', ['id' => 7]);
Zend_Registry::set('User', ['id' => 11]);
$checks = 0;
function sessionCheck(bool $condition, string $message): void {
	global $checks;
	if(!$condition) throw new RuntimeException($message);
	$checks++;
}
function sessionInvalid(callable $run): void {
	try { $run(); }
	catch(InvalidArgumentException $e) { sessionCheck(true, 'Session rejected correctly'); return; }
	throw new RuntimeException('Invalid session state accepted');
}
try {
	excelFixture($directory.'/source.xlsx');
	$data = ['bytes' => file_get_contents($directory.'/source.xlsx'), 'extension' => 'xlsx'];
	$store = new Items_Service_WorkbookUpload();
	$store->store($data);
	$before = glob(sys_get_temp_dir().'/dewawi-workbook-*');
	$book = $store->read();
	sessionCheck($book['sha256'] === hash('sha256', $data['bytes']), 'Source bytes changed');
	sessionCheck($before === glob(sys_get_temp_dir().'/dewawi-workbook-*'), 'Temporary file retained after reading');
	$store->preview(['item' => 'Artikel'], ['fingerprint' => 'test fingerprint']);
	$nonce = $store->nonce();
	sessionCheck($store->confirmation($nonce)['fingerprint'] === 'test fingerprint', 'Confirmation lost');
	sessionInvalid(fn() => $store->confirmation('wrong nonce'));
	$store->invalidate();
	sessionInvalid(fn() => $store->confirmation($nonce));
	$store->preview(['item' => 'Artikel'], ['fingerprint' => 'old fingerprint']);
	$nonce = $store->nonce();
	$store->store($data);
	sessionInvalid(fn() => $store->confirmation($nonce));
	$session = new Zend_Session_Namespace('ItemWorkbook');
	$session->upload['bytes'] .= 'tampered';
	sessionInvalid(fn() => $store->read());
	$store->store($data);
	$session->upload['expires'] = time() - 1;
	$store = new Items_Service_WorkbookUpload();
	sessionInvalid(fn() => $store->read());
	$store->store($data);
	Zend_Registry::set('Client', ['id' => 8]);
	$store = new Items_Service_WorkbookUpload();
	sessionInvalid(fn() => $store->read());
	$store->store($data);
	Zend_Registry::set('User', ['id' => 12]);
	$store = new Items_Service_WorkbookUpload();
	sessionInvalid(fn() => $store->read());
	$store->store(['bytes' => 'not a workbook', 'extension' => 'xlsx']);
	sessionInvalid(fn() => $store->read());
	sessionCheck($before === glob(sys_get_temp_dir().'/dewawi-workbook-*'), 'Temporary file retained after parser error');
	$store->clear();
	sessionInvalid(fn() => $store->read());
	sessionInvalid(fn() => $store->store(['bytes' => str_repeat('x', Items_Service_ExcelImport::MAX_BYTES + 1), 'extension' => 'xlsx']));
	Zend_Session::destroy();
	printf("PASS: %d workbook session, context, expiry, binding and temporary cleanup checks\n", $checks);
} finally {
	foreach(glob($directory.'/*') as $file) unlink($file);
	rmdir($directory);
}
