<?php

// One import request of the volume measurement (product-volume-db.php) in a fresh process, as the import page runs it:
// read the uploaded file and show the preview, or read it again and save with the preview's fingerprint; read only reads
// the workbook and hashes what was read (without the file hash), for comparing two exports. Prints a JSON line with time,
// peak memory (emalloc and taken from the system) and the preview summary or the hash; a refusal or a memory limit ends it
// with a non-zero exit code. Started by product-volume-db.php only:
// php product-volume-request.php <socket> <tenant> <memory limit> preview|import|read <file> [<fingerprint>]
if(PHP_SAPI !== 'cli' || !isset($argv[5]) || !str_starts_with($argv[1], '/tmp/dewawi-attribute-import-db-') || !in_array($argv[4], ['preview', 'import', 'read'], true)) { fwrite(STDERR, "SKIP: started by product-volume-db.php\n"); exit(2); }
[, $socket, $tenant, $limit, $mode, $file] = $argv;
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root.'/library'.PATH_SEPARATOR.get_include_path());
spl_autoload_register(static function(string $class) use ($root): void {
	if($path = stream_resolve_include_path(str_replace('_', '/', $class).'.php')) { require_once $path; return; }
	$parts = explode('_', $class);
	if(count($parts) < 3) return;
	$module = array_shift($parts);
	$base = $module === 'Application' ? '/application/' : '/application/modules/'.strtolower($module).'/';
	$path = $root.$base.strtolower(array_shift($parts)).'s/'.implode('/', $parts).'.php';
	if(is_file($path)) require_once $path;
});
define('BASE_PATH', dirname($socket).'/files');
ini_set('memory_limit', $limit);
Zend_Db_Table::setDefaultAdapter(new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '', 'dbname' => 'dewawi_attribute_import_test', 'charset' => 'utf8']));
Zend_Registry::set('User', ['id' => 11]);
Zend_Registry::set('Client', ['id' => (int)$tenant]);
$start = hrtime(true);
$known = [Items_Service_WorkbookImport::class, 'known'];
$parser = new Items_Service_ExcelImport();
$book = str_ends_with($file, '.zip') ? (new Items_Service_ProductArchive())->read($file, $known) : $parser->read($file, 'xlsx', [], $known);
if($mode === 'read') {
	unset($book['sha256']);
	echo json_encode(['s' => round((hrtime(true) - $start) / 1e9, 3), 'abs_mb' => round(memory_get_peak_usage() / 1048576, 1), 'real_mb' => round(memory_get_peak_usage(true) / 1048576, 1), 'hash' => hash('sha256', serialize($book))]), "\n";
	exit;
}
$result = (new Items_Service_WorkbookImport())->process($book, $parser->mapping($book), $mode === 'import' ? ($argv[6] ?? '') : null);
echo json_encode(['s' => round((hrtime(true) - $start) / 1e9, 3), 'abs_mb' => round(memory_get_peak_usage() / 1048576, 1), 'real_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
	'saved' => $result['saved'], 'fingerprint' => $result['fingerprint'], 'summary' => array_intersect_key($result['summary'], array_flip(['newItems', 'changedItems', 'unchangedItems']))]), "\n";
