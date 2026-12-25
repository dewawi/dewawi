<?php

// AI hints for shared inboxes and personal inboxes their owners released (docs/mail-inbox.md, "KI-Hinweise"). Schedule
// once per installation, every minute (a run that starts while another one runs ends busy; each call counts against the
// tenant's daily limit, so the costs of a day do not change; an existing 5-minute entry keeps working, with a slower background):
//   * * * * * APPLICATION_ENV=production php /path/to/dewawi/application/cli/mail-ai.php --mode=run
// Each item is sent with the own key its tenant's administrator stored in DEWAWI, decrypted with
// configs/mail-credentials.key only for that tenant. No variable, other file or credential of the server is used for a key.
// --mode=status needs no key and no network.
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
			echo "AI hints for shared inboxes and personal inboxes their owners released. Schedule once per installation every minute with --mode=run;\n"
				. "the IMAP schedule (mail-sync.php, every minute) stays separate. Both kinds of mailbox share the access and daily limit of their company.\n"
				. "Modes: --mode=status (default; no key, no network access), --mode=run (the only mode that sends messages for analysis).\n"
				. "Keys: only the own key a tenant's administrator stored in DEWAWI (Settings > Company and users > Artificial intelligence).\n"
				. "Output: JSON with counters and status codes only; never message content or a key. See docs/mail-inbox.md.\n";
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
		// Models and services of the application and its modules as the application maps them (Mail_Service_Suggest,
		// Users_Model_DbTable_User, Application_Service_Documents): a reply suggestion is written with the access of the
		// user who asked for it (DEEC_Mail_Access::actAs()) and may cite the company documents released to it.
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
	// No session: a user's access is set for single requests only (DEEC_Mail_Access::actAs()).
	Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());

	$worker = new Mail_Service_AiWorker($db);
	if ($mode === 'status') {
		echo json_encode(['mode' => 'status'] + $worker->status(), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
		exit(0);
	}
	// One run at a time; an overlapping cron start ends without work.
	if ((int)$db->fetchOne('SELECT GET_LOCK(?, 0)', ['dewawi-mail-ai']) !== 1) { echo json_encode(['mode' => 'run', 'status' => 'busy']) . "\n"; exit(0); }
	// The heartbeat of the background check (Mail_Model_Worker::AI), which the inbox shows when it stops.
	$beat = new Mail_Model_Worker($db);
	$beat->beat(false, Mail_Model_Worker::AI);
	// The own key of a tenant, opened once per run and stored key.
	$result = $worker->run(Mail_Service_Ai::providers($db));
	$beat->beat(true, Mail_Model_Worker::AI);
	echo json_encode(['mode' => 'run', 'status' => 'ok'] + $result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $error) {
	// A fixed category and what to check, never the message of the error, a path, content or a key.
	[$kind, $hint] = match (true) {
		$error instanceof Zend_Db_Exception, $error instanceof PDOException => ['database', 'Check the database connection in configs/database.ini and the schema migration state.'],
		$error instanceof Error => ['application', 'A part of the application could not be loaded or run; check that all files of the installed version are present and readable.'],
		default => ['runtime', 'Check private file access (configs/mail-credentials.key) and run --mode=status.'],
	};
	fwrite(STDERR, "Mail AI worker failed ($kind). $hint No internal details emitted.\n");
	exit(1);
}
