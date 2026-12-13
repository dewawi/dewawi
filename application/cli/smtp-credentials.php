<?php

// Operator tool for stored SMTP passwords (see docs/mail-inbox.md, SMTP passwords). Never run by the application.
//   --mode=inventory [--resolve]                          read-only list with fingerprints and states (default)
//   --mode=convert --execute=<inventory_sha256> [--approve-file=PATH]
//                                                         encrypts plaintext passwords of exactly that inventory;
//                                                         PATH lists the reviewed fingerprints, one per line
//   --mode=store --source=shop --id=N                     reads a new shop password from standard input
// Uses configs/database.ini (APPLICATION_ENV, default production) and honors update maintenance.
// Output: JSON without passwords or ciphertexts; it names servers and accounts, so keep it confidential.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
require_once $root . '/library/DEEC/UpdateMaintenance.php';
ini_set('display_errors', '0');
ini_set('log_errors', '0');
error_reporting(E_ALL & ~E_DEPRECATED);
set_error_handler(static function (int $severity): bool {
	if (!(error_reporting() & $severity)) return false;
	throw new RuntimeException('runtime_error');
});

$fail = static function (string $code, int $exit = 1): void {
	fwrite(STDERR, json_encode(['status' => 'failed', 'error' => $code]) . "\n");
	exit($exit);
};
try {
	$options = ['mode' => 'inventory'];
	foreach (array_slice($argv, 1) as $argument) {
		if ($argument === '--help') {
			echo "Stored SMTP passwords: --mode=inventory [--resolve] | --mode=convert --execute=SHA256 [--approve-file=PATH]"
				. " | --mode=store --source=shop --id=N (password on standard input). See docs/mail-inbox.md.\n";
			exit(0);
		}
		if (!preg_match('/^--(mode|execute|approve-file|source|id|resolve)(?:=(.+))?$/sD', $argument, $match)) $fail('invalid_arguments', 2);
		$options[$match[1]] = $match[2] ?? true;
	}
	$mode = $options['mode'];
	if (!in_array($mode, ['inventory', 'convert', 'store'], true)
		|| $mode === 'convert' && (!is_string($options['execute'] ?? null) || !preg_match('/^[0-9a-f]{64}$/D', $options['execute']))
		|| $mode === 'store' && (($options['source'] ?? '') !== 'shop' || !ctype_digit((string)($options['id'] ?? '')))) $fail('invalid_arguments', 2);
	$approved = [];
	if (isset($options['approve-file'])) {
		$path = (string)$options['approve-file'];
		if ($mode !== 'convert' || !is_file($path) || is_link($path) || !is_readable($path)) $fail('approve_file_unreadable', 2);
		foreach (file($path, FILE_IGNORE_NEW_LINES) as $line) {
			$line = trim(preg_replace('/#.*$/', '', $line));
			if ($line === '') continue;
			if (!preg_match('/^[0-9a-f]{16}$/D', $line)) $fail('approve_file_invalid', 2);
			$approved[] = $line;
		}
	}
	DEEC_UpdateMaintenance::protectInstallation($root);
	define('BASE_PATH', $root);
	define('APPLICATION_PATH', $root . '/application');
	set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
	spl_autoload_register(static function (string $class): void {
		$path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php');
		if ($path && is_file($path)) require_once $path;
	});
	$environment = getenv('APPLICATION_ENV') ?: 'production';
	$config = (new Zend_Config_Ini($root . '/configs/database.ini'))->get($environment);
	if (!$config) $fail('configuration');
	$params = array_intersect_key($config->resources->db->params->toArray(), array_flip(['host', 'port', 'unix_socket', 'username', 'password', 'dbname']));
	$db = Zend_Db::factory('Pdo_Mysql', $params + ['charset' => 'utf8mb4']);
	$conversion = new DEEC_Mail_SmtpConversion($db);

	if ($mode === 'inventory') {
		$result = ['mode' => 'inventory'] + $conversion->inventory(!empty($options['resolve']));
	} elseif ($mode === 'convert') {
		$result = ['mode' => 'convert', 'status' => 'ok'] + $conversion->convert($options['execute'], array_values(array_unique($approved)));
	} else {
		$password = stream_get_contents(STDIN);
		$password = is_string($password) ? rtrim($password, "\r\n") : '';
		if ($password === '') $fail('password_missing', 2);
		$result = ['mode' => 'store', 'source' => 'shop', 'id' => (int)$options['id'], 'state' => $conversion->store('shop', (int)$options['id'], $password)];
		$password = null;
	}
	echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
} catch (RuntimeException $error) {
	// Codes only; never passwords, ciphertexts or database details.
	$code = preg_match('/^(schema_missing|key_unavailable|busy|inventory_changed|verification_failed|not_found|approval_invalid:[0-9a-f,]+)$/D', $error->getMessage()) ? $error->getMessage() : 'failed';
	$fail($code);
} catch (DomainException $error) {
	$fail(str_starts_with($error->getMessage(), 'MESSAGES_SMTP_') ? $error->getMessage() : 'failed');
} catch (Throwable $error) {
	$fail('failed');
}
