<?php

// AI hints for shared inboxes (docs/mail-inbox.md, "KI-Hinweise"). Schedule once per installation, every 5 minutes, after
// the operator enabled the service in configs/mail.ini [ai]:
//   */5 * * * * DEWAWI_MAIL_AI_KEY_FILE=/etc/dewawi/mail-ai.key php /path/to/dewawi/application/cli/mail-ai.php --mode=run
// The key is read only from that file: an absolute path outside the installation, a regular file that is not a symbolic
// link and not readable by others. No other variable, file or credential is used. --mode=status needs no key and no network.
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

/** The key from DEWAWI_MAIL_AI_KEY_FILE: null when the variable is not set; 'invalid' as status when the file is not acceptable. */
$key = static function (string $root): array {
	$file = getenv(Mail_Service_Ai::KEY_ENV);
	if ($file === false || $file === '') return ['missing', null];
	$real = $file[0] === '/' && !is_link($file) && is_file($file) ? realpath($file) : false;
	$base = realpath($root);
	if ($real === false || $base === false || str_starts_with($real . '/', rtrim($base, '/') . '/') || (fileperms($real) & 0o007) !== 0 || filesize($real) > 1024) return ['invalid', null];
	$value = trim((string)file_get_contents($real));
	return preg_match('/^[A-Za-z0-9_-]{20,400}$/D', $value) ? ['ok', $value] : ['invalid', null];
};

try {
	$mode = 'status';
	foreach (array_slice($argv, 1) as $argument) {
		if ($argument === '--help') {
			echo "AI hints for shared inboxes. Schedule once per installation every 5 minutes with --mode=run.\n"
				. "Modes: --mode=status (default; no key, no network access), --mode=run (key from the file named by DEWAWI_MAIL_AI_KEY_FILE).\n"
				. "Output: JSON with counters and status codes only; never message content or the key. See docs/mail-inbox.md.\n";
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

	$worker = new Mail_Service_AiWorker($db);
	[$keyState, $secret] = $mode === 'run' ? $key($root) : [getenv(Mail_Service_Ai::KEY_ENV) ? 'set' : 'missing', null];
	if ($mode === 'status') {
		echo json_encode(['mode' => 'status', 'key' => $keyState] + $worker->status(), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
		exit(0);
	}
	// One run at a time; an overlapping cron start ends without work.
	if ((int)$db->fetchOne('SELECT GET_LOCK(?, 0)', ['dewawi-mail-ai']) !== 1) { echo json_encode(['mode' => 'run', 'status' => 'busy']) . "\n"; exit(0); }
	$provider = $secret !== null ? new DEEC_Ai_Anthropic($secret, Mail_Service_Ai::MODEL) : null;
	unset($secret);
	$result = $worker->run($provider);
	echo json_encode(['mode' => 'run', 'status' => 'ok', 'key' => $keyState] + $result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $error) {
	fwrite(STDERR, "Mail AI worker failed. Check configs/database.ini, the schema migration state and the key file. No internal details emitted.\n");
	exit(1);
}
