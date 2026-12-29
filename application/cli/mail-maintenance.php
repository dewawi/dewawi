<?php

// Explicit maintenance of stored mail data for one tenant (docs/mail-inbox.md, "Wartung"), started by an operator, never by
// an update, a request or a schedule:
//   APPLICATION_ENV=production php /path/to/dewawi/application/cli/mail-maintenance.php --task=deadlines --client=1
// counts what would change (dry run); add --apply to read again and change it. Keep the output: it lists each change by its
// ids and values, and each row left as it is because a person or the worker changed it meanwhile.
// Tasks: deadlines (the day of AI deadlines read again from their stored words; no AI call; confirmed or removed deadlines
// stay). Repeatable; one run at a time; refused during update maintenance.
// Uses configs/database.ini (APPLICATION_ENV, default production).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
require_once $root . '/library/DEEC/UpdateMaintenance.php';
ini_set('display_errors', '0');
ini_set('log_errors', '0');
error_reporting(E_ALL & ~E_DEPRECATED);
set_error_handler(static function (int $severity): bool {
	if (!(error_reporting() & $severity)) return false;
	throw new RuntimeException('Maintenance runtime error');
});

try {
	$task = null;
	$client = null;
	$apply = false;
	foreach (array_slice($argv, 1) as $argument) {
		if ($argument === '--help') {
			echo "Explicit maintenance of stored mail data for one tenant: --task=deadlines --client=<id> [--apply].\n"
				. "Without --apply only counts are shown. Output: JSON with counts, and with --apply each change by ids and values and each row\n"
				. "left as it is because it changed meanwhile (kept, left); never content.\n";
			exit(0);
		}
		if ($argument === '--apply') $apply = true;
		elseif (preg_match('/^--task=(deadlines)$/D', $argument, $match)) $task = $match[1];
		elseif (preg_match('/^--client=([1-9]\d{0,9})$/D', $argument, $match)) $client = (int)$match[1];
		else throw new InvalidArgumentException('Invalid arguments');
	}
	if ($task === null || $client === null) throw new InvalidArgumentException('Invalid arguments');
	DEEC_UpdateMaintenance::protectInstallation($root);
	define('BASE_PATH', $root);
	define('APPLICATION_PATH', $root . '/application');
	set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
	spl_autoload_register(static function (string $class) use ($root): void {
		$path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php');
		if (!$path && preg_match('/^Mail_Service_(\w+)$/D', $class, $parts)) $path = $root . '/application/modules/mail/services/' . $parts[1] . '.php';
		if ($path && is_file($path)) require_once $path;
	});
	$environment = getenv('APPLICATION_ENV') ?: 'production';
	$config = (new Zend_Config_Ini($root . '/configs/database.ini'))->get($environment);
	if (!$config) throw new RuntimeException('Database configuration missing');
	$params = array_intersect_key($config->resources->db->params->toArray(), array_flip(['host', 'port', 'unix_socket', 'username', 'password', 'dbname']));
	$db = Zend_Db::factory('Pdo_Mysql', $params + ['charset' => 'utf8mb4']);
	if (!$db->fetchOne('SELECT 1 FROM client WHERE id = ?', [$client])) throw new InvalidArgumentException('Unknown client');
	if ((int)$db->fetchOne('SELECT GET_LOCK(?, 0)', ['dewawi-mail-maintenance']) !== 1) { echo json_encode(['task' => $task, 'status' => 'busy']) . "\n"; exit(0); }
	$result = (new Mail_Service_Maintenance($db, $client))->$task($apply);
	echo json_encode(['status' => 'ok', 'client' => $client, 'at' => gmdate('Y-m-d H:i:s')] + $result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $error) {
	// A fixed category and what to check, never the message of the error, a path or content.
	[$kind, $hint] = match (true) {
		$error instanceof InvalidArgumentException => ['arguments', 'Run with --help; the client must exist.'],
		$error instanceof Zend_Db_Exception, $error instanceof PDOException => ['database', 'Check the database connection in configs/database.ini and the schema migration state.'],
		default => ['application', 'Check that all files of the installed version are present and readable.'],
	};
	fwrite(STDERR, "Mail maintenance failed ($kind). $hint No internal details emitted.\n");
	exit(1);
}
