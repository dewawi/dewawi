<?php

// Operator tool for the documents' files: where they lie, their copy into the protected library and the way back
// (Application_Service_DocumentStorage, docs/documents.md). The same steps run without a shell on the admin page
// Settings > System > File storage. Prints counts and version ids only, never names or content; deletes nothing.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);
require_once $root . '/library/DEEC/UpdateMaintenance.php';
error_reporting(E_ALL & ~E_DEPRECATED);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function (string $class) use ($root): void {
	if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) { require_once $path; return; }
	if (preg_match('/^Application_Service_(\w+)$/D', $class, $parts) && is_file($path = $root . '/application/services/' . $parts[1] . '.php')) { require_once $path; return; }
	if (preg_match('/^Mail_(Model|Service)_(\w+)$/D', $class, $parts) && is_file($path = $root . '/application/modules/mail/' . strtolower($parts[1]) . 's/' . $parts[2] . '.php')) require_once $path;
});
const DOCUMENTS_STORAGE_HELP = <<<'TEXT'
The documents' files: inventory, copy into files/library and the way back (see docs/documents.md).
Connection (all commands): --socket=/private/mysql.sock --database=name --db-user=name; password in DEWAWI_DB_PASSWORD.
  status [--client=ID] [--verify]   where the files of each tenant lie (--verify: SHA-256 too, else the size)
  copy [--client=ID]                copy into the library, checked; only once the library is protected
  back [--client=ID]                before returning to an earlier version: copy what is only in the library back
Without --client every tenant with documents. Output is JSON with counts and version ids only.

TEXT;
try {
	$command = $argv[1] ?? '';
	if (in_array($command, ['', '--help', 'help'], true)) { echo DOCUMENTS_STORAGE_HELP; exit($command === '' ? 1 : 0); }
	if (!in_array($command, ['status', 'copy', 'back'], true)) throw new InvalidArgumentException('Unknown command; see --help');
	$args = [];
	foreach (array_slice($argv, 2) as $argument) {
		if ($argument === '--verify' && $command === 'status') { $args['verify'] = true; continue; }
		if (!preg_match('/^--(socket|database|db-user|client)=(.+)$/sD', $argument, $match) || isset($args[$match[1]])) throw new InvalidArgumentException('Invalid argument; see --help');
		$args[$match[1]] = $match[2];
	}
	foreach (['socket', 'database', 'db-user'] as $name) if (($args[$name] ?? '') === '') throw new InvalidArgumentException('Missing --' . $name);
	if (isset($args['client']) && (!preg_match('/^[1-9][0-9]{0,9}$/D', $args['client']) || (int)$args['client'] > 2147483647)) throw new InvalidArgumentException('Invalid --client');
	if (!str_starts_with($args['socket'], '/') || !preg_match('/^[A-Za-z0-9_]+$/D', $args['database'])) throw new InvalidArgumentException('Invalid database selection');

	DEEC_UpdateMaintenance::protectInstallation($root);
	define('BASE_PATH', $root);
	$db = Zend_Db::factory('Pdo_Mysql', ['host' => 'localhost', 'unix_socket' => $args['socket'], 'username' => $args['db-user'], 'password' => getenv('DEWAWI_DB_PASSWORD') ?: '', 'dbname' => $args['database'], 'charset' => 'utf8mb4']);
	$storage = new Application_Service_DocumentStorage($db);
	$tenants = array_keys($storage->tenants());
	if (isset($args['client'])) $tenants = array_values(array_intersect($tenants, [(int)$args['client']]));
	$result = ['protection' => DEEC_Storage::protection()['state'], 'tenants' => []];
	foreach ($tenants as $clientId) {
		if ($command === 'status') { $result['tenants'][$clientId] = $storage->inventory($clientId, !empty($args['verify'])); continue; }
		$total = ['checked' => 0, 'copied' => 0, 'kept' => 0, 'missing' => 0, 'conflict' => 0];
		$next = '';
		do {
			$step = $command === 'copy' ? $storage->copy($clientId, $next) : $storage->back($clientId, $next);
			foreach ($total as $key => $count) $total[$key] = $count + $step[$key];
			$next = $step['next'];
		} while (!$step['done']);
		$result['tenants'][$clientId] = $total;
	}
	echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
	$open = array_sum(array_map(static fn(array $tenant): int => (int)($tenant['missing'] ?? 0) + (int)($tenant['conflict'] ?? 0), $result['tenants']));
	exit($open ? 2 : 0);
} catch (Throwable $exception) {
	fwrite(STDERR, ($exception instanceof InvalidArgumentException || $exception instanceof DomainException ? $exception->getMessage() : 'Failed: ' . get_class($exception)) . "\n");
	exit(1);
}
