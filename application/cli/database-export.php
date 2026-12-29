<?php

// Background processing of the CSV and SQL database exports (Settings > Export, docs/export-database.md): continues the
// exports started on the export page while no export page is open, and clears up abandoned exports. Optional; without
// it an export goes on while its export page is open. Schedule once per installation, every minute, as the user of the
// web server (the exports are files of the installation):
//   * * * * * APPLICATION_ENV=production php /path/to/dewawi/application/cli/database-export.php --mode=run
// --mode=status changes nothing. Uses configs/database.ini (APPLICATION_ENV, default production) and honors update
// maintenance. Output: JSON with counters only, never data, names or paths.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
require_once $root . '/library/DEEC/UpdateMaintenance.php';
ini_set('display_errors', '0');
error_reporting(E_ALL & ~E_DEPRECATED);
set_error_handler(static function (int $severity): bool {
	if (!(error_reporting() & $severity)) return false;
	throw new RuntimeException('Worker runtime error');
});

try {
	$mode = 'status';
	$seconds = 50;
	foreach (array_slice($argv, 1) as $argument) {
		if ($argument === '--help') {
			echo "Background processing of the CSV and SQL database exports. Schedule once per installation every minute with --mode=run,\n"
				. "as the user of the web server. Modes: --mode=status (default; changes nothing), --mode=run. --seconds=N (10-3000, default 50)\n"
				. "limits a run. Output: JSON with counters only. See docs/export-database.md.\n";
			exit(0);
		}
		if (preg_match('/^--mode=(status|run)$/D', $argument, $match)) $mode = $match[1];
		elseif (preg_match('/^--seconds=([1-9][0-9]{1,3})$/D', $argument, $match) && $match[1] <= 3000) $seconds = (int)$match[1];
		else throw new InvalidArgumentException('Invalid arguments');
	}
	DEEC_UpdateMaintenance::protectInstallation($root);
	define('BASE_PATH', $root);
	define('APPLICATION_PATH', $root . '/application');
	set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
	spl_autoload_register(static function (string $class): void {
		if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) require_once $path;
	});
	$environment = getenv('APPLICATION_ENV') ?: 'production';
	$config = (new Zend_Config_Ini($root . '/configs/database.ini'))->get($environment);
	if (!$config) throw new RuntimeException('Database configuration missing');
	$params = array_intersect_key($config->resources->db->params->toArray(), array_flip(['host', 'port', 'unix_socket', 'username', 'password', 'dbname']));
	$db = Zend_Db::factory('Pdo_Mysql', $params + ['charset' => 'utf8mb4']);
	Zend_Db_Table::setDefaultAdapter($db);

	$started = microtime(true);
	$exports = $root . '/files/export/';
	$clients = $db->fetchPairs('SELECT id, deleted FROM client ORDER BY id');
	$tenant = static fn(int $id): DEEC_Export_Database => new DEEC_Export_Database($db, $exports . (new DEEC_Directory())->getShortUrl($id) . '/', $id);
	$present = array_filter(array_keys($clients), static fn($id) => $id > 0 && is_dir($exports . (new DEEC_Directory())->getShortUrl($id)));

	if ($mode === 'status') {
		$jobs = 0;
		foreach ($present as $id) $jobs += count($tenant((int)$id)->pending());
		echo json_encode(['mode' => 'status', 'background' => DEEC_Export_Database::background($exports), 'pending' => $jobs], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
		exit(0);
	}
	// One run at a time per database; an overlapping cron start ends without work. The name holds the database, so
	// installations on the same database server do not stop each other's runs.
	$lock = 'dewawi.export.' . substr(hash('sha256', (string)$db->fetchOne('SELECT DATABASE()')), 0, 32);
	if ((int)$db->fetchOne('SELECT GET_LOCK(?, 0)', [$lock]) !== 1) { echo json_encode(['mode' => 'run', 'status' => 'busy']) . "\n"; exit(0); }
	if (is_dir($exports)) DEEC_Export_Database::beat($exports);

	$result = ['cleaned' => 0, 'steps' => 0, 'done' => 0, 'failed' => 0, 'revoked' => 0, 'waiting' => 0, 'errors' => 0];
	// Each tenant on its own: an error of one does not stop the others. Exports of deleted tenants are only cleared up.
	$queue = [];
	foreach ($present as $id) {
		try {
			$export = $tenant((int)$id);
			$result['cleaned'] += $export->clean();
			if (empty($clients[$id])) foreach ($export->pending() as $job) $queue[] = [(int)$id, $export, $job];
		} catch (Throwable $error) {
			$result['errors']++;
		}
	}
	// One step for each export in turn until the run's time is up. An export goes on only while the administrator who
	// started it still administers the tenant; one started before this check existed is left to the export page.
	while ($queue) {
		foreach ($queue as $key => [$id, $export, $job]) {
			$left = $seconds - (microtime(true) - $started);
			if ($left < 1) break 2;
			try {
				if ($job['user'] === null) {
					$result['waiting']++;
					unset($queue[$key]);
					continue;
				}
				$account = $db->fetchRow('SELECT * FROM user WHERE id = ?', [$job['user']]);
				$client = $db->fetchRow('SELECT * FROM client WHERE id = ?', [$id]);
				if (!$account || !$client || !DEEC_SystemOperator::administers($account, $client)) {
					$export->stop($job['id'], 'revoked');
					$result['revoked']++;
					unset($queue[$key]);
					continue;
				}
				$state = $export->run($job['id'], min(10, $left));
				$result['steps']++;
				if ($state['status'] === 'done') $result['done']++;
				elseif ($state['status'] === 'failed') $result['failed']++;
				// Finished, or another request (an open export page) works on it.
				if ($state['status'] !== 'running' && $state['status'] !== 'publish') unset($queue[$key]);
			} catch (Throwable $error) {
				$result['errors']++;
				unset($queue[$key]);
			}
		}
	}
	echo json_encode(['mode' => 'run', 'status' => 'ok'] + $result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $error) {
	// A missing table or column while the database update of the installed code is pending: nothing to do until then.
	if (defined('BASE_PATH') && class_exists('Zend_Db_Table', false) && Zend_Db_Table::getDefaultAdapter() && DEEC_UpdateDatabase::schemaPending($error)) {
		echo json_encode(['mode' => $mode ?? 'status', 'status' => 'schema_pending']) . "\n";
		exit(0);
	}
	// A fixed category and what to check, never the message of the error, a path or data.
	[$kind, $hint] = match (true) {
		$error instanceof InvalidArgumentException => ['arguments', 'Run with --help.'],
		$error instanceof Zend_Db_Exception, $error instanceof PDOException => ['database', 'Check the database connection in configs/database.ini and the schema migration state.'],
		$error instanceof Error => ['application', 'A part of the application could not be loaded or run; check that all files of the installed version are present and readable.'],
		default => ['runtime', 'Check that files/export is writable for the user that runs this command.'],
	};
	fwrite(STDERR, "Database export worker failed ($kind). $hint No internal details emitted.\n");
	exit(1);
}
