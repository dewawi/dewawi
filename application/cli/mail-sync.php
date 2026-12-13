<?php

// Installation-wide IMAP inbox worker. Schedule exactly once per installation, every 5 minutes:
//   */5 * * * * php /path/to/dewawi/application/cli/mail-sync.php --mode=run
// Uses configs/database.ini (APPLICATION_ENV, default production) and honors update maintenance.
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
	$mode = 'status';
	foreach (array_slice($argv, 1) as $argument) {
		if ($argument === '--help') {
			echo "IMAP inbox worker (read-only). Schedule once per installation every 5 minutes with --mode=run.\n"
				. "Modes: --mode=status (default; no network access), --mode=run.\n"
				. "Output: JSON with identifiers, counters and status codes only. See docs/mail-inbox.md.\n";
			exit(0);
		}
		if (!preg_match('/^--mode=(status|run)$/D', $argument, $match)) throw new InvalidArgumentException('Invalid arguments');
		$mode = $match[1];
	}
	DEEC_UpdateMaintenance::protectInstallation($root);
	define('BASE_PATH', $root);
	define('APPLICATION_PATH', $root . '/application');
	set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
	spl_autoload_register(static function (string $class) use ($root): void {
		$path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php');
		if (!$path && preg_match('/^Mail_(Model|Service)_(\w+)$/D', $class, $parts)) $path = $root . '/application/modules/mail/' . strtolower($parts[1]) . 's/' . $parts[2] . '.php';
		if ($path && is_file($path)) require_once $path;
	});
	$environment = getenv('APPLICATION_ENV') ?: 'production';
	$config = (new Zend_Config_Ini($root . '/configs/database.ini'))->get($environment);
	if (!$config) throw new RuntimeException('Database configuration missing');
	$params = array_intersect_key($config->resources->db->params->toArray(), array_flip(['host', 'port', 'unix_socket', 'username', 'password', 'dbname']));
	$db = Zend_Db::factory('Pdo_Mysql', $params + ['charset' => 'utf8mb4']);
	Zend_Db_Table::setDefaultAdapter($db);

	$worker = new Mail_Model_Worker($db);
	if ($mode === 'status') {
		echo json_encode(['mode' => 'status'] + $worker->summary(), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
		exit(0);
	}
	// One run at a time; an overlapping cron start ends without work.
	if ((int)$db->fetchOne('SELECT GET_LOCK(?, 0)', ['dewawi-mail-worker']) !== 1) { echo json_encode(['mode' => 'run', 'status' => 'busy']) . "\n"; exit(0); }
	$started = microtime(true);
	$worker->beat();
	$sync = new Mail_Service_Sync($db);
	$results = [];
	// Stay well inside the 5-minute interval; each mailbox gets the time that remains.
	$end = $started + Mail_Service_Sync::INTERVAL - 30;
	foreach ($sync->due() as $mailbox) {
		if (microtime(true) > $end - 30) break;
		$results[] = $sync->run($mailbox['clientid'], $mailbox['id'], min($end, microtime(true) + 120));
	}
	$sync->backfill();
	$worker->beat(true);
	echo json_encode(['mode' => 'run', 'status' => 'ok', 'mailboxes' => $results], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $error) {
	fwrite(STDERR, "Mail worker failed. Check configs/database.ini, the schema migration state and private file access. No internal details emitted.\n");
	exit(1);
}
