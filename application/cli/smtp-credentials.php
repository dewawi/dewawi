<?php

// Operator tool for stored SMTP passwords (see docs/mail-inbox.md, SMTP passwords). Never run by the application.
//   --mode=inventory [--resolve]                          read-only list with fingerprints and states (default)
//   --mode=readiness [--resolve]                          read-only check whether sending can be released
//   --mode=convert --execute=<inventory_sha256> [--approve-file=PATH]
//                                                         encrypts plaintext passwords of exactly that inventory;
//                                                         PATH lists the reviewed fingerprints, one per line
//   --mode=store --source=shop --id=N                     reads a new shop password from standard input
//   --mode=clear-portal --expect=N                        empties the N plaintext SMTP passwords of the unused portal
//                                                         table (separately authorized; N from --mode=readiness)
//   --maintenance=<id>                                    runs inside that active update maintenance (required for
//                                                         convert); without it the tool runs only in normal operation
// Uses configs/database.ini (APPLICATION_ENV, default production).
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

// Next step for the operator per error code; never secrets or database details.
$hints = [
	'maintenance_required' => 'Activate update maintenance on the update page and pass its id with --maintenance.',
	'maintenance_mismatch' => 'The maintenance id does not match the active update maintenance of this installation. Copy it from the update page.',
	'maintenance_unsupported' => 'This update mode (worker) has no maintenance for data steps. Have the operator switch to database or shared update mode first.',
	'maintenance' => 'Update maintenance is active. Pass its id with --maintenance.',
	'busy' => 'A request, worker or update step still holds the installation. Wait a minute and run the command again.',
	'manual_review' => 'A migration is unsettled. Resolve it on the update page first.',
	'key_unavailable' => 'The mail key configs/mail-credentials.key is missing or unreadable. Restore it from the backup; nothing was changed.',
	'inventory_changed' => 'The stored settings changed since the inventory. Run the inventory (or readiness check) again and review it.',
	'schema_missing' => 'Run the pending database update (migrations up to 004) first.',
];
$fail = static function (string $code, int $exit = 1) use ($hints): void {
	$base = explode(':', $code, 2)[0];
	fwrite(STDERR, json_encode(['status' => 'failed', 'error' => $code] + (isset($hints[$base]) ? ['hint' => $hints[$base]] : [])) . "\n");
	exit($exit);
};
try {
	$options = ['mode' => 'inventory'];
	foreach (array_slice($argv, 1) as $argument) {
		if ($argument === '--help') {
			echo "Stored SMTP passwords: --mode=inventory|readiness [--resolve] | --mode=convert --execute=SHA256 [--approve-file=PATH]"
				. " | --mode=store --source=shop --id=N (password on standard input) | --mode=clear-portal --expect=N;"
				. " --maintenance=ID inside update maintenance"
				. " (required for convert). See docs/mail-inbox.md.\n";
			exit(0);
		}
		if (!preg_match('/^--(mode|execute|approve-file|source|id|resolve|maintenance|expect)(?:=(.+))?$/sD', $argument, $match)) $fail('invalid_arguments', 2);
		$options[$match[1]] = $match[2] ?? true;
	}
	$mode = $options['mode'];
	$maintenance = $options['maintenance'] ?? null;
	if (!in_array($mode, ['inventory', 'readiness', 'convert', 'store', 'clear-portal'], true)
		|| $maintenance !== null && (!is_string($maintenance) || !preg_match('/^[a-f0-9]{32}$/D', $maintenance))
		|| $mode === 'convert' && (!is_string($options['execute'] ?? null) || !preg_match('/^[0-9a-f]{64}$/D', $options['execute']))
		|| $mode === 'clear-portal' && !preg_match('/^[1-9][0-9]{0,8}$/D', (string)($options['expect'] ?? ''))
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
	if ($mode === 'convert' && $maintenance === null) $fail('maintenance_required', 2);
	// Normal operation: refused during maintenance like every request. Inside maintenance see $run below.
	if ($maintenance === null) DEEC_UpdateMaintenance::protectInstallation($root);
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
	$run = static fn(callable $action) => $action();
	if ($maintenance !== null) {
		// Bound to the active maintenance of this installation and database: the update gate is held exclusively, so no
		// request, worker or other update step runs meanwhile. The worker mode has no such maintenance.
		$updates = $config->get('systemUpdates') ? $config->systemUpdates->toArray() : [];
		$updateMode = DEEC_UpdateMaintenance::mode($updates);
		if ($updateMode === 'database') {
			require_once $root . '/tools/updates/Database.php';
			$service = new DewawiDatabaseUpdates($db, $root, $updates);
		} elseif ($updateMode === 'shared') {
			require_once $root . '/tools/updates/Hosting.php';
			$selection = DEEC_UpdateMaintenance::storage($updates, $root, false);
			if (!$selection || ($selection['record'] && !$selection['ready'])) $fail('maintenance_required');
			$service = new DewawiHostingUpdates($selection['path'], $db, $root . '/install/config/migrations', false, $selection);
		} else {
			$fail('maintenance_unsupported', 2);
		}
		$run = static fn(callable $action) => $service->maintained($maintenance, $action);
	}

	$result = $run(static function () use ($mode, $options, $conversion, $approved, $fail): array {
		if ($mode === 'inventory') return ['mode' => 'inventory'] + $conversion->inventory(!empty($options['resolve']));
		if ($mode === 'readiness') return ['mode' => 'readiness'] + $conversion->readiness(!empty($options['resolve']));
		if ($mode === 'clear-portal') return ['mode' => 'clear-portal', 'status' => 'ok', 'cleared' => $conversion->clearPortal((int)$options['expect'])];
		if ($mode === 'convert') return ['mode' => 'convert', 'status' => 'ok'] + $conversion->convert($options['execute'], array_values(array_unique($approved)));
		$password = stream_get_contents(STDIN);
		$password = is_string($password) ? rtrim($password, "\r\n") : '';
		if ($password === '') $fail('password_missing', 2);
		return ['mode' => 'store', 'source' => 'shop', 'id' => (int)$options['id'], 'state' => $conversion->store('shop', (int)$options['id'], $password)];
	});
	echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
} catch (RuntimeException $error) {
	// Codes only; never passwords, ciphertexts or database details.
	$code = preg_match('/^(schema_missing|key_unavailable|busy|inventory_changed|verification_failed|not_found|maintenance|maintenance_required|maintenance_mismatch|manual_review|legacy|approval_invalid:[0-9a-f,]+)$/D', $error->getMessage()) ? $error->getMessage() : 'failed';
	$fail($code);
} catch (DomainException $error) {
	$fail(str_starts_with($error->getMessage(), 'MESSAGES_SMTP_') ? $error->getMessage() : 'failed');
} catch (Throwable $error) {
	// Lock wait timeouts on the update gate: a request or worker still runs.
	$fail(class_exists('DewawiDatabaseUpdates', false) && DewawiDatabaseUpdates::code($error) === 'busy' ? 'busy' : 'failed');
}
