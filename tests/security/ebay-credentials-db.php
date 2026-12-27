<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Run with: python3 tests/security/ebay-credentials-db.py (isolated MariaDB, simulated SFTP clients, temporary files only).
if (!isset($argv[1])) {
	echo "SKIP: run python3 tests/security/ebay-credentials-db.py\n";
	exit;
}
$work = realpath($argv[1]);
if ($work === false || !str_starts_with(basename($work), 'dewawi-ebay-credentials-db-') || @filetype($work . '/mysql.sock') !== 'socket') {
	throw new RuntimeException('Only isolated test sockets are accepted');
}
$socket = $work . '/mysql.sock';
$app = $work . '/app';

error_reporting(E_ALL & ~E_DEPRECATED);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
	throw new ErrorException($message, 0, $severity, $file, $line);
}, E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function (string $class): void {
	if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) require_once $path;
});
define('BASE_PATH', $app);
// DEEC_Mail_Credentials as it was before eBay used it (see the runner).
require $work . '/previous-credentials.php';

$checks = 0;
function check(bool $condition, string $message): void
{
	global $checks;
	if (!$condition) throw new RuntimeException($message);
	$checks++;
}
// Message of the exception $action throws, or null.
function fails(callable $action): ?string
{
	try { $action(); return null; } catch (Throwable $exception) { return $exception->getMessage(); }
}

$pdo = new PDO('mysql:unix_socket=' . $socket, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$structure = file_get_contents($root . '/install/config/structure.sql');
// Tables of the stored-credential check; $without leaves tables out, $before drops the columns of migration 008.
$schema = static function (string $name, array $without = [], bool $before = false) use ($pdo, $structure, $socket): Zend_Db_Adapter_Abstract {
	$pdo->exec('CREATE DATABASE ' . $name . ' CHARACTER SET utf8mb4');
	$pdo->exec('USE ' . $name);
	$pdo->exec('SET foreign_key_checks = 0');
	foreach (array_diff(['ebayaccount', 'mailbox', 'user', 'config', 'shop', 'mailaiaccess'], $without) as $table) {
		check(preg_match('/CREATE TABLE (?:IF NOT EXISTS )?`' . $table . '` \(.*?\n\) ENGINE=[^;]+;/s', $structure, $match) === 1, 'Schema missing: ' . $table);
		$pdo->exec($match[0]);
	}
	if ($before) $pdo->exec('ALTER TABLE ebayaccount DROP COLUMN ftpcredential, DROP COLUMN ftphostkey, DROP COLUMN tokencredential, DROP COLUMN certcredential');
	return Zend_Db::factory('Pdo_Mysql', ['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '', 'dbname' => $name, 'charset' => 'utf8mb4']);
};
$db = $schema('ebay_credentials');
$keyFile = $app . '/configs/mail-credentials.key';
$row = static fn(int $id, ?Zend_Db_Adapter_Abstract $on = null): array => ($on ?? $db)->fetchRow('SELECT * FROM ebayaccount WHERE id = ?', [$id]);
$rows = static fn(): array => $db->fetchAssoc('SELECT * FROM ebayaccount ORDER BY id');
$insert = static function (array $values, ?Zend_Db_Adapter_Abstract $on = null) use ($db): int {
	($on ?? $db)->insert('ebayaccount', $values + ['userid' => 'seller', 'locale' => 'de_DE']);
	return (int)($on ?? $db)->lastInsertId();
};
$credentials = new DEEC_Ebay_Credentials($db);

// --- Encryption, binding and purpose separation ---
check(!is_file($keyFile) && !DEEC_Mail_Credentials::stored($db) && DEEC_Mail_Credentials::ready($db), 'Fresh installation not ready for the first credential');
$base = ['id' => 1, 'clientid' => 7, 'ftphost' => 'upload.example.test', 'ftpport' => '22', 'ftpusername' => 'seller-7', 'appid' => 'APP-7'];
$secret = 'Sftp-Pässwort 🔑 "x\' ' . bin2hex(random_bytes(6));
$sealed = DEEC_Ebay_Credentials::seal($db, 'sftp', $base, $secret);
check(is_file($keyFile) && (fileperms($keyFile) & 0777) === 0600, 'First credential did not create a private key file');
check(str_starts_with($sealed, 'v2:') && !str_contains($sealed, $secret) && $sealed !== DEEC_Ebay_Credentials::seal($db, 'sftp', $base, $secret), 'Ciphertext format, plaintext or nonce reuse');
check(DEEC_Ebay_Credentials::secret('sftp', ['ftpcredential' => $sealed] + $base) === $secret && DEEC_Ebay_Credentials::state('sftp', ['ftpcredential' => $sealed] + $base) === 'ready', 'Own SFTP password not readable');
foreach ([['ftphost' => 'UPLOAD.Example.test.'], ['ftpport' => ''], ['ftpport' => ' 22 '], ['ftpusername' => ' seller-7 '], ['appid' => 'APP-9'], ['ftptoken' => 'stale'], ['userid' => 'renamed']] as $same) {
	check(DEEC_Ebay_Credentials::secret('sftp', $same + ['ftpcredential' => $sealed] + $base) === $secret, 'Equivalent settings rejected: ' . json_encode($same));
}
foreach ([['clientid' => 9], ['id' => 2], ['ftphost' => 'attacker.example.test'], ['ftpport' => '2222'], ['ftpusername' => 'seller-9'], ['ftpusername' => 'Seller-7'], ['clientid' => 0]] as $changed) {
	check(DEEC_Ebay_Credentials::state('sftp', $changed + ['ftpcredential' => $sealed] + $base) === 'reauthorize'
		&& fails(fn() => DEEC_Ebay_Credentials::secret('sftp', $changed + ['ftpcredential' => $sealed, 'ftptoken' => $secret] + $base)) === DEEC_Ebay_Credentials::REAUTHORIZE,
		'SFTP password followed another tenant, account or server: ' . json_encode($changed));
}
check(DEEC_Ebay_Credentials::state('token', ['tokencredential' => $sealed] + $base) === 'reauthorize' && DEEC_Ebay_Credentials::state('cert', ['certcredential' => $sealed] + $base) === 'reauthorize', 'SFTP ciphertext opened as another secret');
$token = DEEC_Ebay_Credentials::seal($db, 'token', $base, 'TOKEN-7');
check(DEEC_Ebay_Credentials::secret('token', ['tokencredential' => $token, 'ftphost' => 'other.example.test', 'appid' => 'X'] + $base) === 'TOKEN-7', 'Token bound to unrelated settings');
check(DEEC_Ebay_Credentials::state('token', ['tokencredential' => $token, 'clientid' => 9] + $base) === 'reauthorize' && DEEC_Ebay_Credentials::state('token', ['tokencredential' => $token, 'id' => 2] + $base) === 'reauthorize', 'Token moved to another tenant or account');
$cert = DEEC_Ebay_Credentials::seal($db, 'cert', $base, 'CERT-7');
check(DEEC_Ebay_Credentials::secret('cert', ['certcredential' => $cert] + $base) === 'CERT-7' && DEEC_Ebay_Credentials::state('cert', ['certcredential' => $cert, 'appid' => 'APP-9'] + $base) === 'reauthorize', 'Certificate ID not bound to its application');
check(fails(fn() => DEEC_Ebay_Credentials::seal($db, 'devid', $base, 'x')) === 'Invalid eBay credential type' && fails(fn() => DEEC_Ebay_Credentials::seal($db, 'sftp', ['clientid' => 0] + $base, 'x')) === 'Invalid eBay credential owner', 'Unknown type or owner accepted');
// Purposes: an eBay ciphertext is no SMTP or IMAP ciphertext and vice versa.
$context = ['ebayaccount', 7, 1, 'sftp', ['upload.example.test', 22, 'seller-7']];
check(DEEC_Mail_Credentials::open('ebay', $context, $sealed) === $secret && fails(fn() => DEEC_Mail_Credentials::open('smtp', $context, $sealed)) === 'MAIL_CREDENTIAL_INVALID', 'eBay ciphertext readable for SMTP');
check(DEEC_Ebay_Credentials::state('sftp', ['ftpcredential' => DEEC_Mail_Credentials::seal($db, 'smtp', $context, $secret)] + $base) === 'reauthorize', 'SMTP ciphertext accepted as eBay credential');
check(DEEC_Ebay_Credentials::state('sftp', ['ftpcredential' => DEEC_Mail_Credentials::encrypt($db, 7, 1, $secret)['credential']] + $base) === 'reauthorize', 'IMAP ciphertext accepted as eBay credential');
check(DEEC_Mail_Credentials::PURPOSES === ['smtp' => 1, 'ebay' => 2, 'anthropic' => 3, 'preview' => 4] && DEEC_Mail_Credentials_Previous::PURPOSES === ['smtp' => 1], 'Key derivation ids changed or reused');
// Changed ciphertexts never fall back to a plaintext beside them.
$raw = base64_decode(substr($sealed, 3));
foreach (['flipped' => 'v2:' . base64_encode(substr($raw, 0, -1) . chr(ord($raw[-1]) ^ 1)), 'truncated' => substr($sealed, 0, -8), 'nonce' => 'v2:' . base64_encode(str_repeat("\0", 24) . substr($raw, 24)),
	'version' => 'v3:' . substr($sealed, 3), 'garbage' => 'v2:###', 'short' => 'v2:' . base64_encode(random_bytes(30)), 'plain' => $secret] as $case => $value) {
	check(fails(fn() => DEEC_Ebay_Credentials::secret('sftp', ['ftpcredential' => $value, 'ftptoken' => $secret] + $base)) === DEEC_Ebay_Credentials::REAUTHORIZE, 'Changed ciphertext accepted or plaintext used: ' . $case);
}
check(fails(fn() => DEEC_Ebay_Credentials::secret('sftp', ['ftpcredential' => null, 'ftptoken' => $secret] + $base)) === DEEC_Ebay_Credentials::CONVERSION && DEEC_Ebay_Credentials::state('sftp', ['ftpcredential' => '', 'ftptoken' => $secret] + $base) === 'conversion', 'Plaintext awaiting conversion used');
check(fails(fn() => DEEC_Ebay_Credentials::secret('sftp', ['ftptoken' => $secret] + $base)) === DEEC_Ebay_Credentials::UPDATE && DEEC_Ebay_Credentials::state('token', ['token' => 'T'] + $base) === 'update', 'Plaintext used before the database update');
check(DEEC_Ebay_Credentials::state('sftp', $base) === 'none' && DEEC_Ebay_Credentials::state('sftp', ['ftpcredential' => null] + $base) === 'none', 'Missing password not reported');
// Longest values whose ciphertexts fit the columns.
$longest = str_repeat('ü', 362) . 'x';
check(strlen($longest) === 725 && strlen(DEEC_Ebay_Credentials::seal($db, 'sftp', $base, $longest)) <= 1024 && strlen(DEEC_Ebay_Credentials::seal($db, 'cert', $base, $longest)) <= 1024, 'Longest password does not fit its column');
check(strlen(DEEC_Ebay_Credentials::seal($db, 'token', $base, str_repeat('t', 49000))) <= 65535, 'Longest token does not fit its column');
foreach (['sftp' => 726, 'cert' => 726, 'token' => 49001] as $type => $length) check(fails(fn() => DEEC_Ebay_Credentials::seal($db, $type, $base, str_repeat('x', $length))) === 'MAIL_CREDENTIAL_LENGTH', 'Too long value sealed: ' . $type);
check(fails(fn() => DEEC_Mail_Credentials::seal($db, 'smtp', $context, str_repeat('s', 726))) === 'MAIL_CREDENTIAL_LENGTH', 'SMTP length limit changed');

// --- SMTP and IMAP formats and key of the previous version stay compatible in both directions ---
$previousImap = DEEC_Mail_Credentials_Previous::encrypt($db, 7, 3, 'imap-before');
$currentImap = DEEC_Mail_Credentials::encrypt($db, 7, 3, 'imap-now');
check(DEEC_Mail_Credentials::decrypt(7, 3, $previousImap['credential'], $previousImap['credentialkey']) === 'imap-before'
	&& DEEC_Mail_Credentials_Previous::decrypt(7, 3, $currentImap['credential'], $currentImap['credentialkey']) === 'imap-now', 'IMAP format changed');
$smtpContext = ['user', 20, 'smtp.example.test', 587, 'tls', 'sender@example.test'];
check(DEEC_Mail_Credentials::open('smtp', $smtpContext, DEEC_Mail_Credentials_Previous::seal($db, 'smtp', $smtpContext, 'smtp-before')) === 'smtp-before'
	&& DEEC_Mail_Credentials_Previous::open('smtp', $smtpContext, DEEC_Mail_Credentials::seal($db, 'smtp', $smtpContext, 'smtp-now')) === 'smtp-now', 'SMTP format changed');
check(fails(fn() => DEEC_Mail_Credentials_Previous::open('ebay', $context, $sealed)) === 'Invalid credential purpose', 'Previous version reads eBay credentials');
$pdo->exec('USE ebay_credentials');
$pdo->prepare("INSERT INTO mailbox (id, clientid, name, address, created, credential) VALUES (1, 7, 'Box', 'box@example.test', NOW(), ?)")->execute([$previousImap['credential']]);
check(DEEC_Mail_Credentials::stored($db) && DEEC_Mail_Credentials_Previous::stored($db), 'Mail ciphertext not counted');
$db->delete('mailbox');

// --- Key: never replaced while only eBay ciphertexts exist; damaged keys never fall back ---
check(!DEEC_Mail_Credentials::stored($db), 'Empty installation reports stored credentials');
foreach (['ftpcredential' => $sealed, 'tokencredential' => $token, 'certcredential' => $cert] as $column => $value) {
	$id = $insert(['clientid' => 7, $column => $value]);
	check(DEEC_Mail_Credentials::stored($db), 'eBay ciphertext not counted: ' . $column);
	$db->delete('ebayaccount', ['id = ?' => $id]);
}
$id = $insert(['clientid' => 7, 'ftphost' => 'upload.example.test', 'ftpport' => '22', 'ftpusername' => 'seller-7', 'appid' => 'APP-7']);
$db->update('ebayaccount', ['ftpcredential' => DEEC_Ebay_Credentials::seal($db, 'sftp', $row($id), $secret)], ['id = ?' => $id]);
$keyBytes = file_get_contents($keyFile);
rename($keyFile, $keyFile . '.moved');
$before = $rows();
check(DEEC_Mail_Credentials::stored($db) && !DEEC_Mail_Credentials::ready($db) && DEEC_Ebay_Credentials::state('sftp', $row($id)) === 'unavailable', 'Missing key with eBay ciphertexts not reported');
check(fails(fn() => DEEC_Ebay_Credentials::seal($db, 'sftp', $row($id), 'new')) === 'MAIL_KEY_MISSING' && fails(fn() => DEEC_Mail_Credentials::encrypt($db, 7, 1, 'new')) === 'MAIL_KEY_MISSING'
	&& fails(fn() => DEEC_Mail_Credentials::seal($db, 'smtp', $smtpContext, 'new')) === 'MAIL_KEY_MISSING' && !file_exists($keyFile), 'A missing key was replaced while only eBay ciphertexts exist');
check(fails(fn() => $credentials->saveServer(7, $id, ['ftphost' => 'upload.example.test', 'ftpport' => '22', 'ftpusername' => 'seller-7'], 'new', false)) === DEEC_Ebay_Credentials::UNAVAILABLE
	&& fails(fn() => $credentials->convert($credentials->inventory()['inventory_sha256'])) === 'key_unavailable' && $credentials->secure() === null && $rows() === $before && !file_exists($keyFile), 'Missing key changed credentials or created a key');
file_put_contents($keyFile, "DEWAWI-MAIL-KEY-1 c2hvcnQ=\n");
check(DEEC_Ebay_Credentials::state('sftp', $row($id)) === 'unavailable' && fails(fn() => DEEC_Ebay_Credentials::seal($db, 'sftp', $row($id), 'new')) === 'MAIL_KEY_UNAVAILABLE'
	&& file_get_contents($keyFile) === "DEWAWI-MAIL-KEY-1 c2hvcnQ=\n", 'Damaged key used or replaced');
file_put_contents($keyFile, 'DEWAWI-MAIL-KEY-1 ' . base64_encode(random_bytes(32)) . "\n");
check(DEEC_Ebay_Credentials::state('sftp', $row($id)) === 'reauthorize', 'Another key opened a stored credential');
unlink($keyFile);
symlink($keyFile . '.moved', $keyFile);
check(DEEC_Ebay_Credentials::state('sftp', $row($id)) === 'unavailable', 'Key file link followed');
unlink($keyFile);
rename($keyFile . '.moved', $keyFile);
check(file_get_contents($keyFile) === $keyBytes && DEEC_Ebay_Credentials::secret('sftp', $row($id)) === $secret, 'Restored key does not open the credential');
$db->delete('ebayaccount');

// --- Own AI keys (purpose anthropic, E4.1a): counted alone, bound to tenant and service, never opened with another key ---
$db->query('SET foreign_key_checks = 0');
$aiKey = 'fake-ai-' . bin2hex(random_bytes(16));
$aiContext = ['client' => 7, 'service' => 'anthropic'];
$aiSealed = DEEC_Mail_Credentials::seal($db, 'anthropic', $aiContext, $aiKey);
check(str_starts_with($aiSealed, 'v2:') && !str_contains($aiSealed, $aiKey) && DEEC_Mail_Credentials::open('anthropic', $aiContext, $aiSealed) === $aiKey, 'AI key not sealed or not readable');
check(fails(fn() => DEEC_Mail_Credentials::open('anthropic', ['client' => 9, 'service' => 'anthropic'], $aiSealed)) === 'MAIL_CREDENTIAL_INVALID'
	&& fails(fn() => DEEC_Mail_Credentials::open('smtp', $aiContext, $aiSealed)) === 'MAIL_CREDENTIAL_INVALID' && fails(fn() => DEEC_Mail_Credentials::open('ebay', $aiContext, $aiSealed)) === 'MAIL_CREDENTIAL_INVALID'
	&& fails(fn() => DEEC_Mail_Credentials::open('anthropic', $aiContext, DEEC_Mail_Credentials::seal($db, 'smtp', $aiContext, $aiKey))) === 'MAIL_CREDENTIAL_INVALID', 'AI key followed another tenant or purpose');
check(fails(fn() => DEEC_Mail_Credentials_Previous::open('anthropic', $aiContext, $aiSealed)) === 'Invalid credential purpose', 'Previous version reads AI keys');
$db->insert('mailaiaccess', ['clientid' => 7, 'enabled' => 1, 'dailylimit' => 50, 'credential' => $aiSealed, 'revision' => 1, 'created' => gmdate('Y-m-d H:i:s'), 'modified' => gmdate('Y-m-d H:i:s'), 'modifiedby' => 1]);
check(DEEC_Mail_Credentials::stored($db), 'AI ciphertext alone not counted');
rename($keyFile, $keyFile . '.moved');
check(!DEEC_Mail_Credentials::ready($db) && fails(fn() => DEEC_Mail_Credentials::seal($db, 'anthropic', $aiContext, 'new-key-value-123456789')) === 'MAIL_KEY_MISSING'
	&& fails(fn() => DEEC_Mail_Credentials::open('anthropic', $aiContext, $aiSealed)) !== null && !file_exists($keyFile), 'A missing key was replaced while only AI ciphertexts exist');
file_put_contents($keyFile, 'DEWAWI-MAIL-KEY-1 ' . base64_encode(random_bytes(32)) . "\n");
check(fails(fn() => DEEC_Mail_Credentials::open('anthropic', $aiContext, $aiSealed)) === 'MAIL_CREDENTIAL_INVALID', 'Another key opened a stored AI key');
unlink($keyFile);
rename($keyFile . '.moved', $keyFile);
check(file_get_contents($keyFile) === $keyBytes && DEEC_Mail_Credentials::open('anthropic', $aiContext, $aiSealed) === $aiKey, 'Restored key does not open the AI key');
$db->delete('mailaiaccess');
$db->query('SET foreign_key_checks = 1');
// Before migration 008 (no eBay columns) and 019 (no mailaiaccess) the check works; without a mail table it fails instead of reading "nothing stored".
$old = $schema('ebay_before', ['mailaiaccess'], true);
$oldId = $insert(['clientid' => 7, 'ftphost' => 'upload.example.test', 'ftpusername' => 'u', 'ftptoken' => 'legacy-plain'], $old);
$legacy = new DEEC_Ebay_Credentials($old);
check(!DEEC_Mail_Credentials::stored($old) && !$legacy->ready() && $legacy->secure() === null && fails(fn() => $legacy->convert(str_repeat('0', 64))) === 'schema_missing', 'Schema before migration 008 not handled');
check(DEEC_Ebay_Credentials::state('sftp', $row($oldId, $old)) === 'update' && fails(fn() => $legacy->saveServer(7, $oldId, ['ftphost' => 'a.example.test', 'ftpusername' => 'u'], 'p', false)) === DEEC_Ebay_Credentials::UPDATE
	&& $row($oldId, $old)['ftptoken'] === 'legacy-plain', 'Plaintext used or changed before migration 008');
$broken = $schema('ebay_broken', ['mailbox']);
rename($keyFile, $keyFile . '.moved');
check(fails(fn() => DEEC_Mail_Credentials::stored($broken)) !== null && fails(fn() => DEEC_Ebay_Credentials::seal($broken, 'sftp', $base, 'x')) !== null && !file_exists($keyFile), 'Failed check read as nothing stored');
rename($keyFile . '.moved', $keyFile);

// --- Conversion of plaintext values of earlier versions ---
$plain = static fn(string $label): string => $label . '-' . bin2hex(random_bytes(5));
$values = ['p1' => $plain('sftp1'), 't1' => $plain('token1'), 'c1' => $plain('cert1'), 'p2' => $plain('sftp2'), 't2' => $plain('token2'), 'p3' => $plain('ready3'), 'p4' => $plain('same4'),
	'p5' => $plain('differs5'), 't6' => str_repeat('L', 50000), 'p7' => $plain('owner7'), 'p8' => $plain('incomplete8'), 'p9' => $plain('sftp9'), 'p10' => $plain('sftp10'), 'p11' => $plain('sftp11')];
$server = static fn(string $user): array => ['ftphost' => 'upload.example.test', 'ftpport' => '22', 'ftpusername' => $user];
$insert(['id' => 1, 'clientid' => 7, 'appid' => 'APP-7', 'ftptoken' => $values['p1'], 'token' => $values['t1'], 'certid' => $values['c1']] + $server('u1'));
$insert(['id' => 2, 'clientid' => 9, 'appid' => 'APP-9', 'ftptoken' => $values['p2'], 'token' => $values['t2']] + $server('u2'));
$insert(['id' => 3, 'clientid' => 7] + $server('u3'));
$db->update('ebayaccount', ['ftpcredential' => DEEC_Ebay_Credentials::seal($db, 'sftp', $row(3), $values['p3'])], ['id = ?' => 3]);
$insert(['id' => 4, 'clientid' => 7, 'ftptoken' => $values['p4']] + $server('u4'));
$db->update('ebayaccount', ['ftpcredential' => DEEC_Ebay_Credentials::seal($db, 'sftp', $row(4), $values['p4'])], ['id = ?' => 4]);
$insert(['id' => 5, 'clientid' => 7, 'ftptoken' => $values['p5']] + $server('u5'));
$db->update('ebayaccount', ['ftpcredential' => DEEC_Ebay_Credentials::seal($db, 'sftp', $row(5), 'another value')], ['id = ?' => 5]);
$insert(['id' => 6, 'clientid' => 7, 'token' => $values['t6']]);
$insert(['id' => 7, 'clientid' => 0, 'ftptoken' => $values['p7']] + $server('u7'));
$insert(['id' => 8, 'clientid' => 7, 'ftptoken' => $values['p8']]);
foreach ([9, 10, 11] as $n) $insert(['id' => $n, 'clientid' => 7, 'ftptoken' => $values['p' . $n]] + $server('u' . $n));
$inventory = $credentials->inventory();
$json = json_encode($inventory);
foreach ($values as $value) check(!str_contains($json, substr($value, 0, 40)), 'Inventory shows a secret');
check(!str_contains($json, 'v2:') && $inventory['schema'] && $inventory === $credentials->inventory(), 'Inventory shows ciphertexts or is not stable');
$states = [];
foreach ($inventory['entries'] as $entry) $states[$entry['id'] . '/' . $entry['type']] = $entry['state'];
check($states === ['1/sftp' => 'plaintext', '1/token' => 'plaintext', '1/cert' => 'plaintext', '2/sftp' => 'plaintext', '2/token' => 'plaintext', '3/sftp' => 'ready', '4/sftp' => 'inconsistent', '5/sftp' => 'inconsistent',
	'6/token' => 'plaintext', '7/sftp' => 'owner', '8/sftp' => 'plaintext', '9/sftp' => 'plaintext', '10/sftp' => 'plaintext', '11/sftp' => 'plaintext'] && $inventory['plaintext'] === 12, 'Inventory states: ' . json_encode($states));
// Ordinary use never converts: states, failed uploads and saving another account leave plaintexts in place.
$before = $rows();
DEEC_Ebay_Sftp::statuses($before);
check(fails(fn() => DEEC_Ebay_Sftp::upload($row(1), __FILE__, '/store/product/x.zip')) === DEEC_Ebay_Sftp::UNCONFIRMED && $rows() === $before, 'Ordinary use converted credentials');
check(fails(fn() => $credentials->convert(str_repeat('0', 64))) === 'inventory_changed' && $rows() === $before, 'Conversion ran for another inventory');
$holder = new PDO('mysql:unix_socket=' . $socket, 'root', '');
check((int)$holder->query("SELECT GET_LOCK('dewawi-ebay-credentials', 0)")->fetchColumn() === 1 && fails(fn() => $credentials->convert($inventory['inventory_sha256'])) === 'busy' && $rows() === $before, 'Concurrent conversion not refused');
$holder->query("SELECT RELEASE_LOCK('dewawi-ebay-credentials')");
// Interrupted run: the database refuses the write of account 10; earlier rows stay converted, later ones unchanged.
$pdo->exec('USE ebay_credentials');
$pdo->exec("CREATE TRIGGER ebay_interrupt BEFORE UPDATE ON ebayaccount FOR EACH ROW BEGIN IF NEW.id = 10 AND NEW.ftpcredential IS NOT NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'interrupted'; END IF; END");
check(str_contains((string)fails(fn() => $credentials->convert($inventory['inventory_sha256'])), 'interrupted'), 'Interruption not reported');
$after = $rows();
check($after[1]['ftptoken'] === null && $after[1]['token'] === null && $after[1]['certid'] === null && $after[9]['ftptoken'] === null && $after[9]['ftpcredential'] !== null, 'Rows before the interruption not converted');
check($after[10] === $before[10] && $after[11] === $before[11], 'Interrupted or later rows changed');
check((int)$db->fetchOne('SELECT IS_FREE_LOCK(?)', ['dewawi-ebay-credentials']) === 1, 'Interrupted conversion kept its lock');
$pdo->exec('DROP TRIGGER ebay_interrupt');
$retry = $credentials->inventory();
check($retry['inventory_sha256'] !== $inventory['inventory_sha256'] && $retry['plaintext'] === 4, 'Inventory after interruption');
$result = $credentials->convert($retry['inventory_sha256']);
check($result['counts'] === ['converted' => 2, 'inconsistent_kept' => 1, 'too_long' => 1] && $result['plaintext_remaining'] === 2, 'Conversion results: ' . json_encode($result['counts']));
$converted = $rows();
check($converted[10]['ftptoken'] === null && $converted[11]['ftptoken'] === null && DEEC_Ebay_Credentials::secret('sftp', $converted[10]) === $values['p10'], 'Remaining rows not converted after the interruption');
check(!str_contains(json_encode($result), substr($values['p10'], 0, 12)) && !str_contains(json_encode($result), 'v2:'), 'Conversion result shows secrets');
check(array_column($result['results'], 'result', 'id') === [5 => 'inconsistent_kept', 6 => 'too_long', 10 => 'converted', 11 => 'converted'], 'Conversion per value: ' . json_encode($result['results']));
foreach (['1' => ['sftp' => 'p1', 'token' => 't1', 'cert' => 'c1'], '2' => ['sftp' => 'p2', 'token' => 't2'], '8' => ['sftp' => 'p8'], '9' => ['sftp' => 'p9'], '11' => ['sftp' => 'p11']] as $id => $types) {
	foreach ($types as $type => $key) check(DEEC_Ebay_Credentials::secret($type, $converted[$id]) === $values[$key] && $converted[$id][DEEC_Ebay_Credentials::TYPES[$type][0]] === null, "Converted value $id/$type wrong or plaintext kept");
}
check($converted[4]['ftptoken'] === null && $converted[4]['ftpcredential'] === $before[4]['ftpcredential'], 'Matching plaintext beside a ciphertext not removed');
check($converted[5]['ftptoken'] === $values['p5'] && $converted[5]['ftpcredential'] === $before[5]['ftpcredential'] && DEEC_Ebay_Credentials::secret('sftp', $converted[5]) === 'another value', 'Differing plaintext beside a ciphertext changed');
check($converted[6]['token'] === $values['t6'] && $converted[6]['tokencredential'] === null && $converted[7] === $before[7] && $converted[3] === $before[3], 'Too long, owner-less or ready values changed');
check(DEEC_Ebay_Credentials::state('sftp', ['clientid' => 7] + $converted[2]) === 'reauthorize', 'Converted value moved to another tenant');
$repeat = $credentials->inventory();
$again = $credentials->convert($repeat['inventory_sha256']);
check($repeat['plaintext'] === 2 && array_column($again['results'], 'result') === ['inconsistent_kept', 'too_long'] && $rows() === $converted, 'Repeated conversion changed data');
// The update maintenance step converts without an operator decision and leaves nothing behind.
$db->update('ebayaccount', ['ftptoken' => $values['p9'], 'ftpcredential' => null], ['id = ?' => 9]);
$secured = $credentials->secure();
check(($secured['counts'] ?? null) === ['converted' => 1, 'inconsistent_kept' => 1, 'too_long' => 1] && $row(9)['ftptoken'] === null && DEEC_Ebay_Credentials::secret('sftp', $row(9)) === $values['p9'], 'Maintenance step did not convert: ' . json_encode($secured));

// --- Operator tool (mirror installation; JSON without secrets) ---
$cli = static function (array $arguments) use ($app): array {
	$process = proc_open(array_merge(['php', $app . '/application/cli/ebay-credentials.php'], $arguments), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $app, ['PATH' => getenv('PATH')]);
	$out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
	return [proc_close($process), json_decode($out ?: $err, true), $out . $err];
};
$db->update('ebayaccount', ['ftptoken' => $values['p11'], 'ftpcredential' => null], ['id = ?' => 11]);
[$code, $output, $text] = $cli([]);
check($code === 0 && $output['mode'] === 'inventory' && $output['inventory_sha256'] === $credentials->inventory()['inventory_sha256'] && $output['plaintext'] === 3, 'Operator inventory: ' . $text);
foreach ([['--mode=convert'], ['--mode=convert', '--execute=abc'], ['--mode=inventory', '--execute=' . str_repeat('0', 64)], ['--mode=drop'], ['--maintenance=x'], ['--force']] as $arguments) {
	[$code, $failed] = $cli($arguments);
	check($code === 2 && $failed['error'] === 'invalid_arguments', 'Invalid operator arguments accepted: ' . implode(' ', $arguments));
}
[$code, $failed] = $cli(['--mode=convert', '--execute=' . str_repeat('0', 64)]);
check($code === 1 && $failed['error'] === 'inventory_changed' && $row(11)['ftptoken'] === $values['p11'], 'Operator conversion of another inventory');
[$code, $failed] = $cli(['--mode=convert', '--execute=' . $output['inventory_sha256'], '--maintenance=' . str_repeat('a', 32)]);
check($code !== 0 && in_array($failed['error'], ['maintenance_required', 'maintenance_mismatch'], true) && $row(11)['ftptoken'] === $values['p11'], 'Operator conversion without active maintenance: ' . json_encode($failed));
[$code, $converted, $text] = $cli(['--mode=convert', '--execute=' . $output['inventory_sha256']]);
check($code === 0 && $converted['status'] === 'ok' && $converted['counts']['converted'] === 1 && $row(11)['ftptoken'] === null && DEEC_Ebay_Credentials::secret('sftp', $row(11)) === $values['p11'], 'Operator conversion: ' . $text);
foreach ($values as $value) check(!str_contains($text, substr($value, 0, 40)), 'Operator output shows a secret');

// --- Saving the upload server ---
$saved = $insert(['clientid' => 7, 'userid' => 'save']);
$save = static fn(array $settings, ?string $password = null, bool $remove = false, int $clientId = 7) => fails(fn() => $credentials->saveServer($clientId, $saved, $settings, $password, $remove));
$valid = ['ftphost' => 'upload.example.test', 'ftpport' => '', 'ftpusername' => 'seller'];
foreach ([['ftphost' => ''], ['ftphost' => 'bad host'], ['ftphost' => 'a..example.test'], ['ftphost' => 'single'], ['ftphost' => str_repeat('a', 254) . '.test']] as $case) check($save($case + $valid, 'p') === 'EBAY_SERVER_HOST_INVALID', 'Invalid host accepted: ' . json_encode($case));
foreach (['0', '65536', 'abc', '22a', '-1', '022'] as $port) check($save(['ftpport' => $port] + $valid, 'p') === 'EBAY_SERVER_PORT_INVALID', 'Invalid port accepted: ' . $port);
foreach (['', ' ', "sel\nler", "sel\0ler", str_repeat('u', 256)] as $user) check($save(['ftpusername' => $user] + $valid, 'p') === 'EBAY_SERVER_USER_INVALID', 'Invalid user accepted: ' . json_encode($user));
foreach ([str_repeat('p', 726), "pass\0word"] as $password) check($save($valid, $password) === 'EBAY_SERVER_PASSWORD_INVALID', 'Invalid password accepted');
check($save($valid, 'p', false, 9) === 'MESSAGES_RECORD_UNAVAILABLE' && $save($valid, 'p', false, 0) === 'MESSAGES_RECORD_UNAVAILABLE', 'Foreign tenant saved the server');
check($row($saved)['ftphost'] === null && $row($saved)['ftpcredential'] === null, 'Rejected settings were saved');
$unicode = 'Ünïcødé 🔑 ' . str_repeat('ß', 300);
check($save($valid, $unicode) === null, 'Valid settings rejected');
$stored = $row($saved);
check($stored['ftpport'] === '22' && $stored['ftptoken'] === null && DEEC_Ebay_Credentials::secret('sftp', $stored) === $unicode, 'Saved password not readable for the saved server');
$db->update('ebayaccount', ['ftphostkey' => DEEC_Ebay_Sftp::trust($stored, ['type' => 'ssh-ed25519', 'fingerprint' => 'SHA256:' . str_repeat('A', 43)])], ['id = ?' => $saved]);
check($save(['ftpport' => '22'] + $valid) === null && $row($saved)['ftpcredential'] === $stored['ftpcredential'] && $row($saved)['ftphostkey'] !== null, 'Unchanged settings without password dropped the password or key');
$kept = $row($saved);
foreach ([['ftphost' => 'other.example.test'], ['ftpport' => '2222'], ['ftpusername' => 'other']] as $moved) check($save($moved + $valid) === 'EBAY_SERVER_PASSWORD_REQUIRED' && $row($saved) === $kept, 'Password followed changed settings: ' . json_encode($moved));
check($save(['ftpusername' => 'other'] + $valid, 'new-user-password') === null && $row($saved)['ftphostkey'] !== null && DEEC_Ebay_Credentials::secret('sftp', $row($saved)) === 'new-user-password', 'Changed login with password');
check($save(['ftphost' => 'Other.Example.test', 'ftpusername' => 'other'] + $valid, 'new-server-password') === null && $row($saved)['ftphostkey'] === null && DEEC_Ebay_Credentials::secret('sftp', $row($saved)) === 'new-server-password', 'Changed server kept the confirmed key');
check($save(['ftphost' => 'other.example.test', 'ftpusername' => 'other'] + $valid, null, true) === null && $row($saved)['ftpcredential'] === null && $row($saved)['ftptoken'] === null, 'Password not removed');
$db->update('ebayaccount', ['ftptoken' => 'legacy-plain'], ['id = ?' => $saved]);
check($save($valid) === 'EBAY_SERVER_PASSWORD_REQUIRED' && $row($saved)['ftptoken'] === 'legacy-plain' && $row($saved)['ftphost'] === 'other.example.test', 'Plaintext password followed another server');
check($save(['ftphost' => 'other.example.test', 'ftpusername' => 'other'] + $valid, 'entered-again') === null && $row($saved)['ftptoken'] === null && DEEC_Ebay_Credentials::secret('sftp', $row($saved)) === 'entered-again', 'Entering the password again did not replace the plaintext');

// --- Server key: fingerprints as ssh-keygen shows them ---
$keys = [];
mkdir($work . '/keys', 0700);
foreach (['ed25519' => [], 'rsa' => ['-b', '2048'], 'ecdsa' => ['-b', '256']] as $type => $options) {
	$file = $work . '/keys/' . $type;
	exec(implode(' ', array_map('escapeshellarg', array_merge(['ssh-keygen', '-q', '-t', $type, '-N', '', '-C', 'test', '-f', $file], $options))), $ignored, $status);
	check($status === 0, 'Test key not generated: ' . $type);
	[$algorithm, $blob] = explode(' ', trim(file_get_contents($file . '.pub')));
	$listed = [];
	exec('ssh-keygen -l -E sha256 -f ' . escapeshellarg($file . '.pub'), $listed, $status);
	$expected = explode(' ', end($listed))[1];
	$key = DEEC_Ebay_Sftp::fingerprint($algorithm . ' ' . $blob);
	check($status === 0 && $key === ['type' => $algorithm, 'fingerprint' => $expected], 'Fingerprint differs from ssh-keygen: ' . $type);
	$keys[$type] = ['line' => $algorithm . ' ' . $blob] + $key;
}
check(DEEC_Ebay_Sftp::fingerprint('rsa-sha2-256 ' . explode(' ', $keys['rsa']['line'])[1]) === ['type' => 'ssh-rsa', 'fingerprint' => $keys['rsa']['fingerprint']], 'RSA key reported with an SHA-2 signature name not recognized');
foreach (['', 'ssh-ed25519', 'ssh-ed25519 ###', 'ssh-ed25519 ' . base64_encode('short'), 'ssh-ed25519 ' . base64_encode(pack('N', 200) . 'ssh-ed25519' . 'x'), 'ssh-ed25519 ' . base64_encode(pack('N', 3) . 'BAD' . 'x'), 'x ' . base64_encode(pack('N', 11) . 'ssh-ed25519')] as $line) {
	check(DEEC_Ebay_Sftp::fingerprint($line) === null, 'Malformed key accepted: ' . $line);
}
$account = ['id' => 50, 'clientid' => 7] + $server('seller');
$trusted = DEEC_Ebay_Sftp::trust($account, $keys['ed25519']);
check($trusted === 'upload.example.test 22 ssh-ed25519 ' . $keys['ed25519']['fingerprint'] && DEEC_Ebay_Sftp::trusted(['ftphostkey' => $trusted] + $account) === ['type' => 'ssh-ed25519', 'fingerprint' => $keys['ed25519']['fingerprint']], 'Confirmed key format');
foreach ([['ftphost' => 'other.example.test'], ['ftpport' => '2222'], ['ftphost' => '']] as $changed) check(DEEC_Ebay_Sftp::trusted(['ftphostkey' => $trusted] + $changed + $account) === null, 'Confirmed key applied to other settings: ' . json_encode($changed));
check(DEEC_Ebay_Sftp::trusted(['ftphostkey' => $trusted, 'ftphost' => 'UPLOAD.example.test.', 'ftpport' => ''] + $account) !== null, 'Equivalent server spelling lost the confirmation');
foreach (['', 'upload.example.test 22 ssh-ed25519', 'upload.example.test 22 ssh-ed25519 SHA256:short', $trusted . ' extra', str_replace(' 22 ', ' 99999 ', $trusted)] as $value) check(DEEC_Ebay_Sftp::trusted(['ftphostkey' => $value] + $account) === null, 'Malformed confirmation accepted: ' . $value);
foreach ([['type' => 'ssh-ed25519', 'fingerprint' => 'SHA256:x'], ['type' => 'bad type', 'fingerprint' => $keys['rsa']['fingerprint']]] as $invalid) check(fails(fn() => DEEC_Ebay_Sftp::trust($account, $invalid)) === 'Invalid server key', 'Invalid key confirmed');
check(fails(fn() => DEEC_Ebay_Sftp::trust(['ftphost' => ''] + $account, $keys['rsa'])) === 'Invalid server key', 'Key confirmed without server');

// --- Upload: the key is checked before any credential is sent ---
file_put_contents($app . '/configs/mail.ini', "[network]\nallow[] = 203.0.113.0/24\nallow[] = 2001:db8:1::/48\n");
DEEC_Mail_NetworkPolicy::reset();
DEEC_Mail_NetworkPolicy::$resolver = static fn(string $host): array => ['upload.example.test' => ['203.0.113.10'], 'other.example.test' => ['203.0.113.11'], 'internal.example.test' => ['10.1.2.3'],
	'rebind.example.test' => ['203.0.113.12', '127.0.0.1'], 'v6.example.test' => ['2001:db8:1::5']][$host] ?? [];
$uploads = $insert(['clientid' => 7, 'userid' => 'upload']);
$credentials->saveServer(7, $uploads, $server('seller'), $secret, false);
$local = $app . '/files/ebay/7/0/7/product-upload.zip';
file_put_contents($local, 'archive');
$upload = static fn(?array $changes = null) => fails(fn() => DEEC_Ebay_Sftp::upload(($changes ?? []) + $row($uploads), $local, '/store/product/product-upload.zip'));
// Without the runtime libraries of vendor/ (composer install --no-dev) nothing connects.
check(!is_file($app . '/vendor/autoload.php') && DEEC_Ebay_Sftp::library() === null, 'SFTP library unexpectedly available');
$db->update('ebayaccount', ['ftphostkey' => DEEC_Ebay_Sftp::trust($row($uploads), $keys['ed25519'])], ['id = ?' => $uploads]);
check($upload() === DEEC_Ebay_Sftp::UNAVAILABLE && fails(fn() => DEEC_Ebay_Sftp::probe($row($uploads))) === DEEC_Ebay_Sftp::UNAVAILABLE, 'Missing SFTP library not reported');
// Simulated phpseclib 3 from vendor/: records every call and presents the configured server key.
mkdir($app . '/vendor');
file_put_contents($app . '/vendor/autoload.php', "<?php\nspl_autoload_register(static function (\$class) { if (\$class === 'phpseclib3\\\\Net\\\\SFTP') require __DIR__ . '/sftp.php'; });\n");
file_put_contents($app . '/vendor/sftp.php', <<<'PHP'
<?php

namespace phpseclib3\Net;

class SFTP
{
	const SOURCE_LOCAL_FILE = 1;
	public static array $calls = [];
	public static array $script = [];

	public function __construct($host, $port = 22, $timeout = 10)
	{
		self::$calls[] = ['connect', $host, $port, $timeout];
		if ((self::$script['connect'] ?? null) === 'throw') throw new \RuntimeException('Connection refused');
		if ((self::$script['connect'] ?? null) === 'notice') user_error('Cannot connect to ' . $host, E_USER_NOTICE);
	}

	public function getServerPublicHostKey()
	{
		self::$calls[] = ['hostkey'];
		return self::$script['key'];
	}

	public function login($username, $password)
	{
		self::$calls[] = ['login', $username, $password];
		if ((self::$script['login'] ?? null) === 'throw') throw new \RuntimeException('Login failed for ' . $password);
		return self::$script['login'] ?? true;
	}

	public function put($remote, $local, $mode = 0)
	{
		self::$calls[] = ['put', $remote, $local, $mode];
		return self::$script['put'] ?? true;
	}

	public function disconnect()
	{
		self::$calls[] = ['disconnect'];
	}
}
PHP);
check(DEEC_Ebay_Sftp::library() === 'phpseclib3\Net\SFTP', 'phpseclib 3 of vendor/ not found');
$sftp = 'phpseclib3\Net\SFTP';
$run = static function (array $script, ?array $changes = null) use ($sftp, $upload): array {
	$sftp::$calls = [];
	$sftp::$script = $script + ['key' => null];
	return [$upload($changes), $sftp::$calls];
};
$connect = ['connect', '203.0.113.10', 22, DEEC_Ebay_Sftp::TIMEOUT];
[$error, $calls] = $run(['key' => $keys['ed25519']['line']]);
check($error === null && $calls === [$connect, ['hostkey'], ['login', 'seller', $secret], ['put', '/store/product/product-upload.zip', $local, 1], ['disconnect']], 'Upload with the confirmed key: ' . json_encode($calls));
[$error, $calls] = $run(['key' => $keys['ecdsa']['line']]);
check($error === DEEC_Ebay_Sftp::CHANGED && $calls === [$connect, ['hostkey'], ['disconnect']], 'Changed server key received credentials');
foreach (['false' => false, 'empty' => '', 'malformed' => 'ssh-ed25519 ###', 'null' => null] as $case => $key) {
	[$error, $calls] = $run(['key' => $key]);
	check($error === DEEC_Ebay_Sftp::CONNECTION && $calls === [$connect, ['hostkey'], ['disconnect']], 'Unproved server key received credentials: ' . $case);
}
foreach (['throw', 'notice'] as $case) {
	[$error, $calls] = $run(['key' => $keys['ed25519']['line'], 'connect' => $case]);
	check($error === DEEC_Ebay_Sftp::CONNECTION && $calls === [$connect], 'Connection failure not reported: ' . $case);
}
[$error, $calls] = $run(['key' => $keys['ed25519']['line'], 'login' => false]);
check($error === DEEC_Ebay_Sftp::LOGIN && count($calls) === 4 && $calls[3] === ['disconnect'], 'Rejected login not reported');
[$error, $calls] = $run(['key' => $keys['ed25519']['line'], 'login' => 'throw']);
check($error === DEEC_Ebay_Sftp::CONNECTION, 'Login exception not reported');
try { DEEC_Ebay_Sftp::upload($row($uploads), $local, '/store/product/product-upload.zip'); } catch (DomainException $exception) { check(!str_contains((string)$exception, $secret) && $exception->getPrevious() === null, 'Password in the exception'); }
[$error, $calls] = $run(['key' => $keys['ed25519']['line'], 'put' => false]);
check($error === DEEC_Ebay_Sftp::UPLOAD, 'Failed transfer not reported');
// Nothing connects without a confirmed key for exactly these settings, a usable password or an allowed address.
$cases = [
	'unconfirmed' => [['ftphostkey' => null], DEEC_Ebay_Sftp::UNCONFIRMED],
	'other server' => [['ftphost' => 'other.example.test'], DEEC_Ebay_Sftp::UNCONFIRMED],
	'other port' => [['ftpport' => '2222'], DEEC_Ebay_Sftp::UNCONFIRMED],
	'other login' => [['ftpusername' => 'attacker'], DEEC_Ebay_Credentials::REAUTHORIZE],
	'other tenant' => [['clientid' => 9], DEEC_Ebay_Credentials::REAUTHORIZE],
	'plaintext only' => [['ftpcredential' => null, 'ftptoken' => $secret], DEEC_Ebay_Credentials::CONVERSION],
	'no password' => [['ftpcredential' => null], DEEC_Ebay_Credentials::MISSING],
	'incomplete' => [['ftpusername' => ''], DEEC_Ebay_Sftp::INCOMPLETE],
];
foreach ($cases as $case => [$changes, $expected]) {
	[$error, $calls] = $run(['key' => $keys['ed25519']['line']], $changes);
	check($error === $expected && $calls === [], 'Upload connected or used credentials: ' . $case . ' ' . $error);
}
rename($keyFile, $keyFile . '.moved');
[$error, $calls] = $run(['key' => $keys['ed25519']['line']]);
check($error === DEEC_Ebay_Credentials::UNAVAILABLE && $calls === [], 'Upload without the key file connected');
rename($keyFile . '.moved', $keyFile);
foreach (['internal.example.test' => DEEC_Ebay_Sftp::POLICY, 'rebind.example.test' => DEEC_Ebay_Sftp::POLICY, 'unknown.example.test' => DEEC_Ebay_Sftp::CONNECTION] as $host => $expected) {
	$moved = ['ftphost' => $host];
	$moved['ftpcredential'] = DEEC_Ebay_Credentials::seal($db, 'sftp', $moved + $row($uploads), $secret);
	$moved['ftphostkey'] = DEEC_Ebay_Sftp::trust($moved + $row($uploads), $keys['ed25519']);
	[$error, $calls] = $run(['key' => $keys['ed25519']['line']], $moved);
	check($error === $expected && $calls === [], 'Network policy not applied before connecting: ' . $host);
}
$moved = ['ftphost' => 'v6.example.test'];
$moved['ftpcredential'] = DEEC_Ebay_Credentials::seal($db, 'sftp', $moved + $row($uploads), $secret);
$moved['ftphostkey'] = DEEC_Ebay_Sftp::trust($moved + $row($uploads), $keys['ed25519']);
[$error, $calls] = $run(['key' => $keys['ed25519']['line']], $moved);
check($error === null && $calls[0] === ['connect', '[2001:db8:1::5]', 22, DEEC_Ebay_Sftp::TIMEOUT], 'IPv6 address not used as checked');
// Key retrieval never logs in and works before a password is stored.
$sftp::$calls = [];
$sftp::$script = ['key' => $keys['rsa']['line']];
check(DEEC_Ebay_Sftp::probe(['ftpcredential' => null] + $row($uploads)) === ['type' => 'ssh-rsa', 'fingerprint' => $keys['rsa']['fingerprint']] && $sftp::$calls === [$connect, ['hostkey'], ['disconnect']], 'Key retrieval logged in');
check(fails(fn() => DEEC_Ebay_Sftp::probe(['ftphost' => ''] + $row($uploads))) === DEEC_Ebay_Sftp::INCOMPLETE, 'Key retrieval without server');
$sftp::$calls = [];
check(fails(fn() => DEEC_Ebay_Sftp::probe(['ftphost' => 'internal.example.test'] + $row($uploads))) === DEEC_Ebay_Sftp::POLICY && $sftp::$calls === [], 'Key retrieval ignored the network policy');
// Confirming records the key only while server and port are those the key was fetched for.
$current = $row($uploads);
$value = DEEC_Ebay_Sftp::trust($current, $keys['rsa']);
check($credentials->trust(7, $uploads, $current, $value) && $row($uploads)['ftphostkey'] === $value && $credentials->trust(7, $uploads, $current, $value), 'Confirmation not stored or not repeatable');
check(!$credentials->trust(9, $uploads, $current, 'x') && !$credentials->trust(7, $uploads, ['ftpport' => '2222'] + $current, 'x') && !$credentials->trust(7, $uploads, ['ftphost' => 'other.example.test'] + $current, 'x') && $row($uploads)['ftphostkey'] === $value, 'Confirmation stored for another tenant or other settings');
$db->update('ebayaccount', ['ftpport' => null], ['id = ?' => $uploads]);
$legacyPort = $row($uploads);
check($credentials->trust(7, $uploads, $legacyPort, DEEC_Ebay_Sftp::trust($legacyPort, $keys['ed25519'])) && DEEC_Ebay_Sftp::trusted($row($uploads)) !== null, 'Confirmation of a server without stored port');
// Status for the overview: never connects.
$sftp::$calls = [];
$statuses = DEEC_Ebay_Sftp::statuses([$row($uploads), ['id' => 90, 'clientid' => 7, 'ftpcredential' => null], ['id' => 91, 'clientid' => 7, 'ftphost' => 'upload.example.test', 'ftpcredential' => null],
	['id' => 92, 'clientid' => 7, 'ftpcredential' => null, 'ftptoken' => 'x'] + $server('s'), ['id' => 95, 'clientid' => 7, 'ftptoken' => 'x'] + $server('s')]);
check($statuses === [$uploads => 'ready', 90 => 'unconfigured', 91 => 'incomplete', 92 => 'conversion', 95 => 'update'] && DEEC_Ebay_Sftp::status(['ftphostkey' => null] + $row($uploads)) === 'unconfirmed'
	&& DEEC_Ebay_Sftp::status(['ftpusername' => 'changed'] + $row($uploads)) === 'reauthorize' && DEEC_Ebay_Sftp::status(['ftpcredential' => null] + $row($uploads)) === 'none' && $sftp::$calls === [], 'Upload server states: ' . json_encode($statuses));
rename($keyFile, $keyFile . '.moved');
check(DEEC_Ebay_Sftp::status($row($uploads)) === 'unavailable', 'Missing key not shown');
rename($keyFile . '.moved', $keyFile);

echo 'PASS: ' . $checks . " eBay credential encryption, binding, key handling, SMTP/IMAP compatibility, conversion, operator tool, server settings and SFTP host key checks\n";
