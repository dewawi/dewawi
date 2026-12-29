<?php

// Background reader of large manufacturer documents (docs/documents.md, "Large manufacturer documents"). Schedule once
// per installation, every minute (a run that starts while another one runs ends busy):
//   * * * * * APPLICATION_ENV=production php /path/to/dewawi/application/cli/source-worker.php
// Stores complete uploads of the browser in the documents and their case, then reads the files of open processing cases
// in parts of five pages, at most --seconds (default 50) per run, or one part of the queue with --once. No network, no
// AI. Uses configs/database.ini (APPLICATION_ENV, default production) and honors update maintenance. Run it as the user
// of the web server, not as root.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
require_once $root . '/library/DEEC/UpdateMaintenance.php';
ini_set('display_errors', '0');
ini_set('log_errors', '0');
error_reporting(E_ALL & ~E_DEPRECATED);
set_error_handler(static function (int $severity): bool {
	if (!(error_reporting() & $severity)) return false;
	throw new RuntimeException('Worker runtime error');
});

try {
	$seconds = 50;
	$once = false;
	foreach (array_slice($argv, 1) as $argument) {
		if ($argument === '--help') {
			echo "Background reader of large manufacturer documents. Schedule once per installation every minute.\n"
				. "Options: --seconds=N (1 to 3600, default 50) reads for at most N seconds, --once reads one slice of the queue.\n"
				. "Output: JSON with counters and ids only; never document content or a path. See docs/documents.md.\n";
			exit(0);
		}
		if ($argument === '--once') { $once = true; continue; }
		if (!preg_match('/^--seconds=([1-9]\d{0,3})$/D', $argument, $match) || (int)$match[1] > 3600) throw new InvalidArgumentException('Invalid arguments');
		$seconds = (int)$match[1];
	}
	// The reader parses documents of others: never as root (process limits are no sandbox).
	if (!function_exists('posix_geteuid') || posix_geteuid() === 0) {
		fwrite(STDERR, "Source worker refused (user). Run it as the user of the web server, not as root.\n");
		exit(1);
	}
	DEEC_UpdateMaintenance::protectInstallation($root);
	define('BASE_PATH', $root);
	define('APPLICATION_PATH', $root . '/application');
	set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
	spl_autoload_register(static function (string $class) use ($root): void {
		$path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php');
		// Models and services of the application and its modules as the application maps them (Items_Service_SourceWorker,
		// Application_Service_Documents, Mail_Service_Knowledge for the rights of the documents).
		if (!$path && preg_match('/^([A-Z][a-z]+)_(Model|Service)_(\w+)$/D', $class, $parts)) $path = $root . '/application/' . ($parts[1] === 'Application' ? '' : 'modules/' . strtolower($parts[1]) . '/')
			. strtolower($parts[2]) . 's/' . str_replace('_', '/', $parts[3]) . '.php';
		if ($path && is_file($path)) require_once $path;
	});
	$environment = getenv('APPLICATION_ENV') ?: 'production';
	$config = (new Zend_Config_Ini($root . '/configs/database.ini'))->get($environment);
	if (!$config) throw new RuntimeException('Database configuration missing');
	$params = array_intersect_key($config->resources->db->params->toArray(), array_flip(['host', 'port', 'unix_socket', 'username', 'password', 'dbname']));
	$db = Zend_Db::factory('Pdo_Mysql', $params + ['charset' => 'utf8mb4']);
	Zend_Db_Table::setDefaultAdapter($db);
	Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());

	// One run per installation and database; no transaction is open while the reader runs.
	if ((int)$db->fetchOne('SELECT GET_LOCK(?, 0)', ['dewawi.source.' . substr(hash('sha256', (string)$db->fetchOne('SELECT DATABASE()')), 0, 32)]) !== 1) {
		echo json_encode(['status' => 'busy']) . "\n";
		exit(0);
	}
	// Uploads of the browser first: a file is held in memory once to be stored (and once more while its checksum is written).
	$memory = (string)ini_get('memory_limit');
	if ($memory !== '-1' && (int)$memory < 512 && !str_ends_with(strtoupper($memory), 'G')) ini_set('memory_limit', '512M');
	$worker = new Items_Service_SourceWorker($db);
	$uploads = $worker->uploads();
	echo json_encode($worker->run($seconds, $once) + ['uploads' => $uploads], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $error) {
	// A fixed category and what to check, never the message of the error, a path or content.
	[$kind, $hint] = match (true) {
		$error instanceof Zend_Db_Exception, $error instanceof PDOException => ['database', 'Check the database connection in configs/database.ini and the schema migration state.'],
		$error instanceof InvalidArgumentException => ['arguments', 'See --help.'],
		$error instanceof Error => ['application', 'A part of the application could not be loaded or run; check that all files of the installed version are present and readable.'],
		default => ['runtime', 'Check that the stored documents are readable for this user.'],
	};
	fwrite(STDERR, "Source worker failed ($kind). $hint No internal details emitted.\n");
	exit(1);
}
