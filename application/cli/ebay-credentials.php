<?php

// Operator tool for stored eBay credentials (see docs/ebay-credentials.md). Never run by the application.
//   --mode=inventory                         read-only list with fingerprints and states (default)
//   --mode=convert --execute=<inventory_sha256>
//                                            encrypts the plaintext values of exactly that inventory and removes them
//                                            only after the ciphertext was verified; repeatable
//   --maintenance=<id>                       runs inside that active update maintenance; without it the tool runs only
//                                            in normal operation
// Uses configs/database.ini (APPLICATION_ENV, default production).
// Output: JSON without secrets or ciphertexts.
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
	'maintenance_required' => 'The update maintenance is not active or not ready. Check the update page.',
	'maintenance_mismatch' => 'The maintenance id does not match the active update maintenance of this installation. Copy it from the update page.',
	'maintenance_unsupported' => 'This update mode (worker) has no maintenance for data steps. Run the tool without --maintenance in normal operation.',
	'maintenance' => 'Update maintenance is active. Pass its id with --maintenance.',
	'busy' => 'Another conversion, request or update step still holds the installation. Wait a minute and run the command again.',
	'manual_review' => 'A migration is unsettled. Resolve it on the update page first.',
	'key_unavailable' => 'The credential key configs/mail-credentials.key is missing or unreadable while encrypted credentials exist. Restore it from the backup; nothing was changed.',
	'inventory_changed' => 'The stored settings changed since the inventory. Run the inventory again and review it.',
	'schema_missing' => 'Run the pending database update (migration 1.1.9-1.2.0/008) first.',
];
$fail = static function (string $code, int $exit = 1) use ($hints): void {
	fwrite(STDERR, json_encode(['status' => 'failed', 'error' => $code] + (isset($hints[$code]) ? ['hint' => $hints[$code]] : [])) . "\n");
	exit($exit);
};
try {
	$options = ['mode' => 'inventory'];
	foreach (array_slice($argv, 1) as $argument) {
		if ($argument === '--help') {
			echo "Stored eBay credentials: --mode=inventory | --mode=convert --execute=SHA256; --maintenance=ID inside update maintenance."
				. " See docs/ebay-credentials.md.\n";
			exit(0);
		}
		if (!preg_match('/^--(mode|execute|maintenance)=(.+)$/sD', $argument, $match)) $fail('invalid_arguments', 2);
		$options[$match[1]] = $match[2];
	}
	$mode = $options['mode'];
	$maintenance = $options['maintenance'] ?? null;
	if (!in_array($mode, ['inventory', 'convert'], true)
		|| $maintenance !== null && !preg_match('/^[a-f0-9]{32}$/D', $maintenance)
		|| ($mode === 'convert') !== isset($options['execute'])
		|| $mode === 'convert' && !preg_match('/^[0-9a-f]{64}$/D', $options['execute'])) $fail('invalid_arguments', 2);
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
	$credentials = new DEEC_Ebay_Credentials($db);
	$run = static fn(callable $action) => $action();
	if ($maintenance !== null) {
		// Bound to the active maintenance of this installation and database (update gate held exclusively).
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

	$result = $run(static function () use ($mode, $options, $credentials): array {
		if ($mode === 'inventory') return ['mode' => 'inventory'] + $credentials->inventory();
		return ['mode' => 'convert', 'status' => 'ok'] + $credentials->convert($options['execute']);
	});
	echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
} catch (RuntimeException $error) {
	// Codes only; never secrets, ciphertexts or database details.
	$code = preg_match('/^(schema_missing|key_unavailable|busy|inventory_changed|verification_failed|maintenance|maintenance_required|maintenance_mismatch|manual_review)$/D', $error->getMessage()) ? $error->getMessage() : 'failed';
	$fail($code);
} catch (Throwable $error) {
	// Lock wait timeouts on the update gate: a request or worker still runs.
	$fail(class_exists('DewawiDatabaseUpdates', false) && DewawiDatabaseUpdates::code($error) === 'busy' ? 'busy' : 'failed');
}
