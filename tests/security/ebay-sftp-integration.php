<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Run with: python3 tests/security/ebay-sftp-integration.py (real phpseclib of vendor/ against isolated loopback SFTP
// servers with synthetic credentials). Prints one JSON object per scenario; the runner checks them with the server events.
if (!isset($argv[2])) {
	echo "SKIP: run python3 tests/security/ebay-sftp-integration.py\n";
	exit;
}
$work = realpath($argv[1]);
if ($work === false || !str_starts_with(basename($work), 'dewawi-ebay-sftp-') || !is_file($work . '/app/configs/mail.ini')) {
	throw new RuntimeException('Only isolated test directories are accepted');
}
$config = json_decode(file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);
$root = $config['root'];
error_reporting(E_ALL & ~E_DEPRECATED);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function (string $class): void {
	if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) require_once $path;
});
define('BASE_PATH', $work . '/app');
// The upload limits the socket timeout only for its own connection.
ini_set('default_socket_timeout', '45');

// Never connects: the key file exists, so sealing does not query the database.
$db = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'username' => 'none', 'password' => '', 'dbname' => 'none']);
$local = $work . '/product-seller.zip';
$id = 0;

function row(array $server, ?string $trusted, string $password): array
{
	global $db, $id;
	$row = ['id' => ++$id, 'clientid' => 1, 'ftphost' => $server['host'], 'ftpport' => (string)$server['port'], 'ftpusername' => 'seller', 'ftptoken' => null, 'ftphostkey' => null];
	$row['ftpcredential'] = DEEC_Ebay_Credentials::seal($db, 'sftp', $row, $password);
	if ($trusted !== null) $row['ftphostkey'] = DEEC_Ebay_Sftp::trust($row, ['type' => explode(' ', $trusted)[0], 'fingerprint' => explode(' ', $trusted)[1]]);
	return $row;
}

function run(string $name, callable $action): void
{
	$start = microtime(true);
	try { $result = ['result' => 'ok', 'value' => $action()]; }
	catch (DomainException $exception) { $result = ['result' => $exception->getMessage()]; }
	catch (Throwable $exception) { $result = ['result' => 'unexpected', 'class' => get_class($exception), 'message' => $exception->getMessage()]; }
	echo json_encode(['scenario' => $name, 'seconds' => round(microtime(true) - $start, 2)] + $result) . "\n";
}

$servers = $config['servers'];
$key = $config['keys'];
$password = $config['password'];
run('library', static fn() => DEEC_Ebay_Sftp::library());
foreach (['ed25519' => 'a', 'rsa' => 'rsa', 'ecdsa' => 'ecdsa'] as $type => $server) {
	run('probe-' . $type, static fn() => DEEC_Ebay_Sftp::probe(row($servers[$server], null, $password)));
}
run('upload', static fn() => DEEC_Ebay_Sftp::upload(row($servers['a'], $key['a'], $password), $local, '/store/product/product-seller.zip'));
run('upload-rsa', static fn() => DEEC_Ebay_Sftp::upload(row($servers['rsa'], $key['rsa'], $password), $local, '/store/product/product-seller.zip'));
run('changed', static fn() => DEEC_Ebay_Sftp::upload(row($servers['b'], $key['a'], $password), $local, '/store/product/product-seller.zip'));
run('badsig', static fn() => DEEC_Ebay_Sftp::upload(row($servers['badsig'], $key['a'], $password), $local, '/store/product/product-seller.zip'));
run('wrong-password', static fn() => DEEC_Ebay_Sftp::upload(row($servers['a'], $key['a'], $config['wrong']), $local, '/store/product/product-seller.zip'));
run('reconnect-other-key', static fn() => DEEC_Ebay_Sftp::upload(row($servers['swap'], $key['a'], $password), $local, '/store/product/product-seller.zip'));
run('reconnect-same-key', static fn() => DEEC_Ebay_Sftp::upload(row($servers['same'], $key['a'], $password), $local, '/store/product/product-seller.zip'));
run('unconfirmed', static fn() => DEEC_Ebay_Sftp::upload(row($servers['a'], null, $password), $local, '/store/product/product-seller.zip'));
run('policy', static fn() => DEEC_Ebay_Sftp::upload(row($servers['policy'], $key['a'], $password), $local, '/store/product/product-seller.zip'));
run('policy-probe', static fn() => DEEC_Ebay_Sftp::probe(row($servers['policy'], null, $password)));
run('refused', static fn() => DEEC_Ebay_Sftp::upload(row($servers['closed'], $key['a'], $password), $local, '/store/product/product-seller.zip'));
run('stall', static fn() => DEEC_Ebay_Sftp::upload(row($servers['stall'], $key['a'], $password), $local, '/store/product/product-seller.zip'));
run('socket-timeout', static fn() => ini_get('default_socket_timeout'));
