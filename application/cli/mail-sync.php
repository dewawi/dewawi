<?php

// Installation-wide IMAP inbox worker. Schedule exactly once per installation, every minute:
//   * * * * * php /path/to/dewawi/application/cli/mail-sync.php --mode=run
// An existing 5-minute entry keeps working, with retrieval every 5 minutes.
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
			echo "IMAP inbox worker (read-only). Schedule once per installation every minute with --mode=run.\n"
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
		// Accounts, tenants and permissions, for the author's access when a copy in Sent takes over assignments.
		if (!$path && preg_match('/^(Application|Users)_Model_(\w+)$/D', $class, $parts)) $path = $root . '/application/' . ($parts[1] === 'Users' ? 'modules/users/' : '') . 'models/' . str_replace('_', '/', $parts[2]) . '.php';
		if ($path && is_file($path)) require_once $path;
	});
	$environment = getenv('APPLICATION_ENV') ?: 'production';
	$config = (new Zend_Config_Ini($root . '/configs/database.ini'))->get($environment);
	if (!$config) throw new RuntimeException('Database configuration missing');
	$params = array_intersect_key($config->resources->db->params->toArray(), array_flip(['host', 'port', 'unix_socket', 'username', 'password', 'dbname']));
	$db = Zend_Db::factory('Pdo_Mysql', $params + ['charset' => 'utf8mb4']);
	Zend_Db_Table::setDefaultAdapter($db);
	// No session: an author's access is set for single checks only (DEEC_Mail_Access::actAs()).
	Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());

	$worker = new Mail_Model_Worker($db);
	if ($mode === 'status') {
		echo json_encode(['mode' => 'status'] + $worker->summary(), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
		exit(0);
	}
	// While the database update of the installed code is pending, the worker retrieves and counts nothing (see the catch).
	$db->fetchOne('SELECT m.filecount, m.serverdeleted, w.filecursor, f.deletedsync FROM mailmessage m, mailworker w, mailfolder f LIMIT 0');
	// One run at a time; an overlapping cron start ends without work.
	if ((int)$db->fetchOne('SELECT GET_LOCK(?, 0)', ['dewawi-mail-worker']) !== 1) { echo json_encode(['mode' => 'run', 'status' => 'busy']) . "\n"; exit(0); }
	$started = microtime(true);
	$worker->beat();
	$sync = new Mail_Service_Sync($db);
	$results = $skip = [];
	// The next due mailbox, until none is due or the run time is used up: requested retrievals come first and an
	// import continues in short slices between regular retrievals. No mailbox starts in the last 30 seconds.
	$end = $started + Mail_Service_Sync::RUNTIME;
	while (microtime(true) < $end - 30 && ($mailbox = $sync->due(1, $skip)[0] ?? null)) {
		$slice = $mailbox['importing'] ? Mail_Service_Sync::IMPORT_SLICE : Mail_Service_Sync::SLICE;
		$results[] = $result = $sync->run($mailbox['clientid'], $mailbox['id'], min($end, microtime(true) + $slice));
		// Locked by an account change or no longer active: not again in this run.
		if (in_array($result['status'], ['busy', 'inactive'], true)) $skip[] = $mailbox['id'];
	}
	$sync->backfill();
	$sync->bulkBackfill();
	$sync->fileBackfill();
	$worker->beat(true);
	echo json_encode(['mode' => 'run', 'status' => 'ok', 'mailboxes' => $results], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $error) {
	// A missing table or column while the database update of the installed code is pending: nothing to do until then.
	if (defined('BASE_PATH') && class_exists('Zend_Db_Table', false) && Zend_Db_Table::getDefaultAdapter() && DEEC_UpdateDatabase::schemaPending($error)) {
		echo json_encode(['mode' => $mode ?? 'status', 'status' => 'schema_pending']) . "\n";
		exit(0);
	}
	fwrite(STDERR, "Mail worker failed. Check configs/database.ini, the schema migration state and private file access. No internal details emitted.\n");
	exit(1);
}
