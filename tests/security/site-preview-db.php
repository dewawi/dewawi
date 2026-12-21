<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Run with: python3 -B tests/security/site-preview-db.py (isolated MariaDB, temporary files only).
if (!isset($argv[1])) {
	echo "SKIP: run python3 -B tests/security/site-preview-db.py\n";
	exit;
}
$work = realpath($argv[1]);
if ($work === false || !str_starts_with(basename($work), 'dewawi-site-preview-db-') || @filetype($work . '/mysql.sock') !== 'socket') {
	throw new RuntimeException('Only isolated test sockets are accepted');
}
$socket = $work . '/mysql.sock';

error_reporting(E_ALL & ~E_DEPRECATED);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
	throw new ErrorException($message, 0, $severity, $file, $line);
}, E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function (string $class): void {
	if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) require_once $path;
});
define('BASE_PATH', $work . '/app');

$checks = 0;
function check(bool $condition, string $message): void
{
	global $checks;
	if (!$condition) throw new RuntimeException($message);
	$checks++;
}
function fails(callable $action): ?string
{
	try { $action(); return null; } catch (Throwable $exception) { return $exception->getMessage(); }
}

$pdo = new PDO('mysql:unix_socket=' . $socket, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE DATABASE site_preview CHARACTER SET utf8mb4');
$pdo->exec('USE site_preview');
$structure = file_get_contents($root . '/install/config/structure.sql');
foreach (['user', 'client', 'shop', 'page', 'pagedraft', 'mailbox', 'config'] as $table) {
	check(preg_match('/CREATE TABLE (?:IF NOT EXISTS )?`' . $table . '` \(.*?\n\) ENGINE=[^;]+;/s', $structure, $match) === 1, 'Schema missing: ' . $table);
	$pdo->exec($match[0]);
}
$db = Zend_Db::factory('Pdo_Mysql', ['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '', 'dbname' => 'site_preview', 'charset' => 'utf8mb4']);
Zend_Db_Table::setDefaultAdapter($db);

// Tenants: 1 with its child 2, a foreign tenant 3. Accounts: operator 10, administrator of 1 (11), of the child (12),
// an ordinary user of 1 (13), the administrator of 3 (14).
$pdo->exec("INSERT INTO client (id, parentid, company, activated, deleted) VALUES (1, 0, 'Home', 1, 0), (2, 1, 'Child', 1, 0), (3, 0, 'Foreign', 1, 0)");
$pdo->exec("INSERT INTO user (id, username, password, admin, systemoperator, clientid, activated, deleted) VALUES
	(10, 'operator', 'x', 1, 1, 1, 1, 0), (11, 'admin-home', 'x', 1, 0, 1, 1, 0), (12, 'admin-child', 'x', 1, 0, 2, 1, 0),
	(13, 'clerk', 'x', 0, 0, 1, 1, 0), (14, 'admin-foreign', 'x', 1, 0, 3, 1, 0)");
$pdo->exec("INSERT INTO shop (id, url, title, clientid, activated, deleted) VALUES
	(5, 'https://www.one.test', 'Live', 1, 1, 0), (6, 'https://new.one.test', 'Not live yet', 1, 0, 0), (7, 'https://three.test', 'Foreign', 3, 1, 0),
	(8, NULL, 'Without address', 1, 0, 0), (9, 'https://child.test/en', 'Child', 2, 0, 0)");
$pdo->exec("INSERT INTO page (id, shopid, title, clientid, activated, deleted) VALUES
	(50, 5, 'Unpublished', 1, 0, 0), (51, 6, 'New site page', 1, 0, 0), (52, 7, 'Foreign page', 3, 0, 0), (53, 5, 'Deleted', 1, 0, 1),
	(54, 8, 'No address', 1, 0, 0), (55, 9, 'Child page', 2, 0, 0)");

$context = static function (int $siteId, string $host) use ($db): DEEC_Site_Context {
	$site = $db->fetchRow('SELECT * FROM shop WHERE id = ?', [$siteId]);
	return new DEEC_Site_Context($site, ['host' => $host, 'port' => null, 'indexable' => false], []);
};
$live = $context(5, 'www.one.test');
$now = time();

// Issue: the page's website address, a token that does not show its claims, a new token each time.
$issued = DEEC_Site_Preview::issue($db, 11, 50, $now);
check($issued['action'] === 'https://www.one.test/_preview/50' && $issued['expires'] === $now + 3600 && is_string($issued['token']) && strlen($issued['token']) < 1024, 'Preview not issued for the page website');
check(!str_contains((string)base64_decode(substr($issued['token'], 3)), '"user"') && DEEC_Site_Preview::issue($db, 11, 50, $now)['token'] !== $issued['token'], 'Token readable or repeated');
check(is_file(BASE_PATH . '/configs/mail-credentials.key'), 'Installation key not created for the first token');

// Accept: exactly this website and page, checked on every request.
$claims = DEEC_Site_Preview::accept($db, $issued['token'], $live, 50, $now);
check($claims === ['v' => 1, 'client' => 1, 'site' => 5, 'page' => 50, 'user' => 11, 'expires' => $now + 3600], 'Valid preview refused');
check(DEEC_Site_Preview::accept($db, $issued['token'], $live, 51, $now) === null && DEEC_Site_Preview::accept($db, $issued['token'], $context(6, 'new.one.test'), 50, $now) === null
	&& DEEC_Site_Preview::accept($db, $issued['token'], $context(7, 'three.test'), 50, $now) === null, 'Token accepted for another page or website');
$raw = base64_decode(substr($issued['token'], 3));
foreach (['missing' => null, 'empty' => '', 'flipped' => 'v2:' . base64_encode(substr($raw, 0, -1) . chr(ord($raw[-1]) ^ 1)), 'truncated' => substr($issued['token'], 0, -8),
	'garbage' => 'v2:###', 'long' => str_repeat('A', 1025), 'claims' => json_encode($claims)] as $case => $token) {
	check(DEEC_Site_Preview::accept($db, $token, $live, 50, $now) === null, 'Changed token accepted: ' . $case);
}
// A ciphertext of another purpose with the same binding is no preview, and a preview opens for no other purpose.
$foreign = DEEC_Mail_Credentials::seal($db, 'smtp', ['site' => 5, 'page' => 50], json_encode($claims));
check(DEEC_Site_Preview::accept($db, $foreign, $live, 50, $now) === null && fails(fn() => DEEC_Mail_Credentials::open('smtp', ['site' => 5, 'page' => 50], $issued['token'])) === 'MAIL_CREDENTIAL_INVALID', 'Purposes not separated');
// Expiry, and a lifetime longer than allowed.
check(DEEC_Site_Preview::accept($db, $issued['token'], $live, 50, $now + 3599) !== null && DEEC_Site_Preview::accept($db, $issued['token'], $live, 50, $now + 3600) === null
	&& DEEC_Site_Preview::accept($db, $issued['token'], $live, 50, $now - 60) === null, 'Expiry not enforced');

// Revocation through the current state: account, administrator right, tenant, page and website.
$revoked = static function (string $sql, string $undo, string $message) use ($pdo, $db, $issued, $live, $now): void {
	$pdo->exec($sql);
	check(DEEC_Site_Preview::accept($db, $issued['token'], $live, 50, $now) === null, $message);
	$pdo->exec($undo);
	check(DEEC_Site_Preview::accept($db, $issued['token'], $live, 50, $now) !== null, 'Preview not usable again after: ' . $message);
};
$revoked('UPDATE user SET activated = 0 WHERE id = 11', 'UPDATE user SET activated = 1 WHERE id = 11', 'Deactivated issuer kept the preview');
$revoked('UPDATE user SET deleted = 1 WHERE id = 11', 'UPDATE user SET deleted = 0 WHERE id = 11', 'Deleted issuer kept the preview');
$revoked('UPDATE user SET admin = 0 WHERE id = 11', 'UPDATE user SET admin = 1 WHERE id = 11', 'Issuer without administrator right kept the preview');
$revoked('UPDATE user SET clientid = 3 WHERE id = 11', 'UPDATE user SET clientid = 1 WHERE id = 11', 'Issuer moved to another tenant kept the preview');
$revoked('UPDATE page SET deleted = 1 WHERE id = 50', 'UPDATE page SET deleted = 0 WHERE id = 50', 'Deleted page previewed');
$revoked('UPDATE page SET shopid = 6 WHERE id = 50', 'UPDATE page SET shopid = 5 WHERE id = 50', 'Page moved to another website previewed on the old one');
$revoked('UPDATE shop SET deleted = 1 WHERE id = 5', 'UPDATE shop SET deleted = 0 WHERE id = 5', 'Deleted website previewed');
$revoked('UPDATE page SET clientid = 3 WHERE id = 50', 'UPDATE page SET clientid = 1 WHERE id = 50', 'Page of another tenant previewed');
// Publishing changes nothing about the preview; the public page is then shown by the website itself.
$pdo->exec('UPDATE page SET activated = 1 WHERE id = 50');
check(DEEC_Site_Preview::accept($db, $issued['token'], $live, 50, $now) !== null, 'Published page lost its open preview');
$pdo->exec('UPDATE page SET activated = 0 WHERE id = 50');

// Who may issue: administrators of the page's tenant and its parent, the operator; never others.
foreach ([[13, 50, 'ordinary user'], [14, 50, 'administrator of a foreign tenant'], [12, 50, 'administrator of a child tenant for the parent'], [10, 53, 'deleted page'],
	[10, 54, 'website without address'], [10, 999, 'unknown page'], [0, 50, 'no account']] as [$user, $page, $case]) {
	check(fails(fn() => DEEC_Site_Preview::issue($db, $user, $page, $now)) === 'MESSAGES_PREVIEW_UNAVAILABLE', 'Preview issued for: ' . $case);
}
check(DEEC_Site_Preview::issue($db, 11, 55, $now)['action'] === 'https://child.test/en/_preview/55' && DEEC_Site_Preview::issue($db, 12, 55, $now)['action'] === 'https://child.test/en/_preview/55'
	&& DEEC_Site_Preview::issue($db, 10, 52, $now)['action'] === 'https://three.test/_preview/52', 'Administrator of the parent, the tenant or the operator refused');

// Response headers and the cookie: only the page's preview path, not readable by scripts.
$response = new Zend_Controller_Response_Http();
DEEC_Site_Preview::headers($response);
$headers = array_column($response->getHeaders(), 'value', 'name');
check($headers === ['Cache-Control' => 'private, no-store, max-age=0', 'X-Robots-Tag' => 'noindex, nofollow, noarchive', 'Referrer-Policy' => 'no-referrer'], 'Preview headers incomplete');
check(DEEC_Site_Preview::cookie($live, 50, $now + 3600, true) === ['expires' => $now + 3600, 'path' => '/_preview/50', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']
	&& DEEC_Site_Preview::cookie($context(9, 'child.test'), 55, $now, false)['path'] === '/en/_preview/55', 'Preview cookie not limited to the page preview path');

// Without the installation key (with stored passwords it is never replaced) nothing is issued or accepted.
rename(BASE_PATH . '/configs/mail-credentials.key', BASE_PATH . '/configs/key.saved');
$pdo->exec("UPDATE user SET smtpcredential = 'v2:stored' WHERE id = 13");
check(fails(fn() => DEEC_Site_Preview::issue($db, 11, 50, $now)) === 'MESSAGES_PREVIEW_UNAVAILABLE' && DEEC_Site_Preview::accept($db, $issued['token'], $live, 50, $now) === null
	&& !is_file(BASE_PATH . '/configs/mail-credentials.key'), 'Missing key replaced or ignored');
rename(BASE_PATH . '/configs/key.saved', BASE_PATH . '/configs/mail-credentials.key');
check(DEEC_Site_Preview::accept($db, $issued['token'], $live, 50, $now) !== null, 'Restored key does not open earlier tokens');

// Version 2: a page with a draft is previewed from exactly that draft. Later saves of the draft stay visible; discarding,
// publishing or replacing it ends the preview, also when the database hands out the same draft id again.
$pdo->exec("INSERT INTO pagedraft (id, pageid, data, basehash, clientid, created) VALUES (70, 50, '{}', '" . str_repeat('a', 64) . "', 1, '2026-12-19 10:00:00')");
$drafted = DEEC_Site_Preview::issue($db, 11, 50, $now);
$claims = DEEC_Site_Preview::accept($db, $drafted['token'], $live, 50, $now);
check(array_keys($claims) === ['v', 'client', 'site', 'page', 'draft', 'revision', 'user', 'expires'] && $claims['v'] === 2 && $claims['draft'] === 70
	&& preg_match('/^[0-9a-f]{64}$/D', $claims['revision']) === 1 && !str_contains((string)base64_decode(substr($drafted['token'], 3)), '"draft"'), 'Draft preview not bound to its draft');
$pdo->exec("UPDATE pagedraft SET data = '{\"title\":\"Saved later\"}', modified = '2026-12-19 10:05:00' WHERE id = 70");
check(DEEC_Site_Preview::accept($db, $drafted['token'], $live, 50, $now) == $claims, 'A later save of the same draft ended the preview');
check(DEEC_Site_Preview::accept($db, $issued['token'], $live, 50, $now) !== null, 'Version 1 preview of the page refused while a draft exists');
foreach (['basehash = \'' . str_repeat('b', 64) . '\'' => 'draft taken over again from the published page', "created = '2026-12-19 11:00:00'" => 'draft created again under the same id',
	'pageid = 51' => 'draft of another page'] as $change => $case) {
	$pdo->exec('UPDATE pagedraft SET ' . $change . ' WHERE id = 70');
	check(DEEC_Site_Preview::accept($db, $drafted['token'], $live, 50, $now) === null, 'Preview of a replaced draft accepted: ' . $case);
	$pdo->exec("UPDATE pagedraft SET pageid = 50, basehash = '" . str_repeat('a', 64) . "', created = '2026-12-19 10:00:00' WHERE id = 70");
	check(DEEC_Site_Preview::accept($db, $drafted['token'], $live, 50, $now) !== null, 'Draft preview not usable again after: ' . $case);
}
$pdo->exec('UPDATE pagedraft SET clientid = 3 WHERE id = 70');
check(DEEC_Site_Preview::accept($db, $drafted['token'], $live, 50, $now) === null, 'Draft of another tenant previewed');
$pdo->exec('DELETE FROM pagedraft WHERE id = 70');
check(DEEC_Site_Preview::accept($db, $drafted['token'], $live, 50, $now) === null, 'Discarded or published draft still previewed');
$pdo->exec("INSERT INTO pagedraft (id, pageid, data, basehash, clientid, created) VALUES (71, 50, '{}', '" . str_repeat('a', 64) . "', 1, '2026-12-19 10:00:00')");
check(DEEC_Site_Preview::accept($db, $drafted['token'], $live, 50, $now) === null && DEEC_Site_Preview::issue($db, 11, 50, $now)['action'] === $drafted['action'], 'Preview moved to a new draft');
// A version 2 token without draft claims, or a version 1 token with them, is no preview.
foreach ([['v' => 2, 'client' => 1, 'site' => 5, 'page' => 50, 'user' => 11, 'expires' => $now + 60], ['v' => 1, 'client' => 1, 'site' => 5, 'page' => 50, 'draft' => 71, 'revision' => 'x', 'user' => 11, 'expires' => $now + 60],
	['v' => 2, 'client' => 1, 'site' => 5, 'page' => 50, 'draft' => 71, 'revision' => 7, 'user' => 11, 'expires' => $now + 60],
	['v' => 2, 'client' => 1, 'site' => 5, 'page' => 50, 'draft' => 71, 'revision' => null, 'user' => 11, 'expires' => $now + 60], ['v' => '2', 'client' => 1, 'site' => 5, 'page' => 50, 'user' => 11, 'expires' => $now + 60]] as $index => $forged) {
	$token = DEEC_Mail_Credentials::seal($db, 'preview', ['site' => 5, 'page' => 50], json_encode($forged));
	check(DEEC_Site_Preview::accept($db, $token, $live, 50, $now) === null, 'Claims of the wrong shape accepted: ' . $index);
}
$pdo->exec('DELETE FROM pagedraft');

// Inactive websites answer their preview path only, when nothing else claims the address and it is no administration address.
$resolver = new DEEC_Site_Resolver();
$ini = BASE_PATH . DEEC_Site_Resolver::ADMINISTRATION_FILE;
check($resolver->resolvePreview('new.one.test', ['requestPath' => '/_preview/51']) === null, 'Inactive website resolved without an operator file naming the administration');
file_put_contents($ini, "[administration]\n");
check($resolver->resolvePreview('new.one.test', ['requestPath' => '/_preview/51']) === null, 'Inactive website resolved with an operator file naming no administration');
file_put_contents($ini, "[administration]\nurl[] = \"https://erp.one.test\"\n");
// The preview path is reserved and no page address can take it (addresses are [a-z0-9-]); the former site-preview is free.
check(DEEC_Site_Router::isReservedPath('_preview/51') && !DEEC_Site_Router::isReservedPath('site-preview') && !DEEC_Site_Router::isReservedPath('site-preview/51')
	&& DEEC_Filter::slug('_preview') === 'preview' && !DEEC_Site_Router::isRedirectablePath('_preview/x') && DEEC_Site_Router::isRedirectablePath('site-preview/x'),
	'Preview path could collide with page addresses or redirects');
$preview = $resolver->resolvePreview('new.one.test', ['requestPath' => '/_preview/51']);
check($preview instanceof DEEC_Site_Context && (int)$preview->getSiteId() === 6 && !$preview->isIndexable(), 'Inactive website not resolved for its preview');
check($resolver->resolveByHost('new.one.test', ['requestPath' => '/_preview/51']) === null, 'Inactive website resolved as public website');
foreach ([['new.one.test', '/'], ['new.one.test', '/about'], ['new.one.test', '/x/_preview/51'], ['new.one.test', '/_preview'], ['www.one.test', '/_preview/50'],
	['unknown.test', '/_preview/51'], ['child.test', '/_preview/55'], ['new.one.test:8443', '/_preview/51']] as [$host, $path]) {
	check($resolver->resolvePreview($host, ['requestPath' => $path]) === null, 'Preview resolution outside an inactive website preview path: ' . $host . $path);
}
check((int)$resolver->resolvePreview('child.test', ['requestPath' => '/en/_preview/55'])->getSiteId() === 9, 'Inactive website with base path not resolved for its preview');
$pdo->exec("INSERT INTO shop (id, url, title, clientid, activated, deleted) VALUES (20, 'https://new.one.test', 'Same address', 3, 0, 0)");
check($resolver->resolvePreview('new.one.test', ['requestPath' => '/_preview/51']) === null, 'Ambiguous inactive address resolved');
$pdo->exec('UPDATE shop SET deleted = 1 WHERE id = 20');
check($resolver->resolvePreview('new.one.test', ['requestPath' => '/_preview/51']) !== null, 'Deleted website still made the address ambiguous');
$pdo->exec("INSERT INTO shop (id, url, title, clientid, activated, deleted) VALUES (21, 'https://new.one.test/shop', 'Active below', 1, 1, 0)");
check($resolver->resolvePreview('new.one.test', ['requestPath' => '/_preview/51']) !== null && $resolver->resolvePreview('new.one.test', ['requestPath' => '/shop/_preview/51']) === null, 'Active website beside or above the preview path handled wrongly');
file_put_contents($ini, "[administration]\nurl[] = \"https://new.one.test/dewawi\"\n");
check($resolver->resolvePreview('new.one.test', ['requestPath' => '/_preview/51']) === null, 'Inactive website over the administration resolved');
file_put_contents($ini, "[administration]\nurl[] = \"https://erp.one.test\"\n");
check($resolver->resolvePreview('new.one.test', ['requestPath' => '/_preview/51']) !== null, 'Administration elsewhere blocked the preview');
// A website of a deleted tenant is not served, neither publicly nor for its preview.
$owner = (int)$pdo->query('SELECT clientid FROM shop WHERE id = 6')->fetchColumn();
$pdo->exec('UPDATE client SET deleted = 1 WHERE id = ' . $owner);
check($resolver->resolvePreview('new.one.test', ['requestPath' => '/_preview/51']) === null, 'Inactive website of a deleted tenant resolved for its preview');
$pdo->exec('UPDATE client SET deleted = 0 WHERE id = ' . $owner);
// The active website of a deleted tenant keeps its address reserved: no inactive website of another tenant is previewed there.
$pdo->exec("INSERT INTO shop (id, url, title, clientid, activated, deleted) VALUES (30, 'https://three.test', 'Reserved address', 1, 0, 0)");
check($resolver->resolvePreview('three.test', ['requestPath' => '/_preview/52']) === null, 'Inactive website previewed over an active website');
$pdo->exec('UPDATE client SET deleted = 1 WHERE id = 3');
check($resolver->resolvePreview('three.test', ['requestPath' => '/_preview/52']) === null && $resolver->resolveByHost('three.test') === null, 'Inactive website previewed at the reserved address of a deleted tenant');
$pdo->exec('UPDATE client SET deleted = 0 WHERE id = 3');
$pdo->exec('DELETE FROM shop WHERE id = 30');
file_put_contents($ini, "[administration]\nurl[] = \"not an address\"\n");
check($resolver->resolvePreview('new.one.test', ['requestPath' => '/_preview/51']) === null, 'Unclear operator file resolved an inactive website');
unlink($ini);

echo 'PASS: ' . $checks . " website preview token, revocation and inactive website resolution cases\n";
