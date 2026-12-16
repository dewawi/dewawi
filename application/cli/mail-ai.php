<?php

// AI hints for shared inboxes (docs/mail-inbox.md, "KI-Hinweise"). Schedule once per installation, every 5 minutes:
//   */5 * * * * APPLICATION_ENV=production php /path/to/dewawi/application/cli/mail-ai.php --mode=run
// Each item is sent with the access of its tenant: the own key its administrator stored in DEWAWI (decrypted with
// configs/mail-credentials.key only for that tenant), or, for tenants the operator released earlier in configs/mail.ini
// [ai] clients[], the key from the file named by DEWAWI_MAIL_AI_KEY_FILE: an absolute path outside the installation, a
// regular file that is not a symbolic link and not readable by others, read only when such an item is due. No other
// variable, file or credential is used. --mode=status needs no key and no network.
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

/** The operator's key from DEWAWI_MAIL_AI_KEY_FILE: null when the variable is not set; 'invalid' as status when the file is not acceptable. */
$key = static function (string $root): array {
	$file = getenv(Mail_Service_Ai::KEY_ENV);
	if ($file === false || $file === '') return ['missing', null];
	$real = $file[0] === '/' && !is_link($file) && is_file($file) ? realpath($file) : false;
	$base = realpath($root);
	if ($real === false || $base === false || str_starts_with($real . '/', rtrim($base, '/') . '/') || (fileperms($real) & 0o007) !== 0 || filesize($real) > 1024) return ['invalid', null];
	$value = trim((string)file_get_contents($real));
	return DEEC_Ai_Anthropic::valid($value) ? ['ok', $value] : ['invalid', null];
};

try {
	$mode = 'status';
	foreach (array_slice($argv, 1) as $argument) {
		if ($argument === '--help') {
			echo "AI hints for shared inboxes. Schedule once per installation every 5 minutes with --mode=run; the IMAP schedule stays separate.\n"
				. "Modes: --mode=status (default; no key, no network access), --mode=run (the only mode that sends messages for analysis).\n"
				. "Keys: the own key a tenant's administrator stored in DEWAWI; for tenants released earlier in configs/mail.ini [ai], the file named by DEWAWI_MAIL_AI_KEY_FILE.\n"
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
		if (!$path && preg_match('/^Mail_(Model|Service)_(\w+)$/D', $class, $parts)) $path = $root . '/application/modules/mail/' . strtolower($parts[1]) . 's/' . $parts[2] . '.php';
		if ($path && is_file($path)) require_once $path;
	});
	$environment = getenv('APPLICATION_ENV') ?: 'production';
	$config = (new Zend_Config_Ini($root . '/configs/database.ini'))->get($environment);
	if (!$config) throw new RuntimeException('Database configuration missing');
	$params = array_intersect_key($config->resources->db->params->toArray(), array_flip(['host', 'port', 'unix_socket', 'username', 'password', 'dbname']));
	$db = Zend_Db::factory('Pdo_Mysql', $params + ['charset' => 'utf8mb4']);

	Zend_Db_Table::setDefaultAdapter($db);

	$worker = new Mail_Service_AiWorker($db);
	if ($mode === 'status') {
		// Only whether the operator's key file is named; it is neither read nor checked, and own keys do not depend on it.
		echo json_encode(['mode' => 'status', 'legacy_key' => getenv(Mail_Service_Ai::KEY_ENV) ? 'set' : 'missing'] + $worker->status(), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
		exit(0);
	}
	// One run at a time; an overlapping cron start ends without work.
	if ((int)$db->fetchOne('SELECT GET_LOCK(?, 0)', ['dewawi-mail-ai']) !== 1) { echo json_encode(['mode' => 'run', 'status' => 'busy']) . "\n"; exit(0); }
	// The operator's key is read once and only when an item of a tenant released for it is due; own keys per tenant and stored key.
	$legacyState = 'unused';
	$legacy = null;
	$providers = static function (int $clientId, array $access) use ($db, $key, $root, &$legacyState, &$legacy): ?DEEC_Ai_Provider {
		if ($access['source'] !== 'legacy') return Mail_Service_Ai::provider($db, $clientId, (string)$access['keyid']);
		if ($legacyState === 'unused') {
			[$legacyState, $secret] = $key($root);
			$legacy = $secret !== null ? new DEEC_Ai_Anthropic($secret, Mail_Service_Ai::MODEL) : null;
			unset($secret);
		}
		return $legacy;
	};
	$result = $worker->run($providers);
	echo json_encode(['mode' => 'run', 'status' => 'ok', 'legacy_key' => $legacyState] + $result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
} catch (Throwable $error) {
	fwrite(STDERR, "Mail AI worker failed. Check configs/database.ini and the schema migration state. No internal details emitted.\n");
	exit(1);
}
