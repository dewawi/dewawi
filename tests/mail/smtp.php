<?php

// Encrypted SMTP passwords: purpose and key separation, owner and endpoint binding, tampering, key loss, length limits
// and the operator conversion of plaintext passwords (inventory, approval, repetition, conflicts, lock, shop storage)
// inside update maintenance only, old sessions, the sending readiness and the release of normal operation, the automatic
// steps of the release, the targeted approval and removal of stored settings, large stocks and the portal cleanup.
require __DIR__ . '/bootstrap.php';
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
function fails(callable $run): string { try { $run(); return 'none'; } catch (Throwable $e) { return $e->getMessage(); } }
$db = Mail_Model_Database::adapter();
$keyFile = $work . DEEC_Mail_Credentials::FILE;
check(is_file($keyFile), 'Earlier mail tests created the installation key');
$row = static fn(string $table, int $id) => $db->fetchRow('SELECT * FROM `' . $table . '` WHERE id = ?', [$id]);
$user = static function (int $id, array $values) use ($db): void {
	$db->insert('user', array_replace(['id' => $id, 'name' => 'SMTP ' . $id, 'password' => 'fixture', 'clientid' => 3, 'admin' => 0, 'activated' => 1, 'deleted' => 0,
		'smtphost' => 'mail.test', 'smtpuser' => "u$id@mail.test"], $values));
};

// --- Crypto: purposes, key derivation, owners and endpoints ---
$context = ['user', 3, 20, ['mail.test', 465, 'ssl', 'u20@mail.test', 'password']];
$sealed = DEEC_Mail_Credentials::seal($db, 'smtp', $context, 'Pässwört 🔑');
check(str_starts_with($sealed, 'v2:') && DEEC_Mail_Credentials::open('smtp', $context, $sealed) === 'Pässwört 🔑', 'Round trip with multibyte password');
check($sealed !== DEEC_Mail_Credentials::seal($db, 'smtp', $context, 'Pässwört 🔑'), 'Random nonce per encryption');
check(fails(fn() => DEEC_Mail_Credentials::decrypt(3, 20, $sealed, 1)) === 'MAIL_CREDENTIAL_INVALID', 'An SMTP ciphertext is no IMAP credential');
$imap = DEEC_Mail_Credentials::encrypt($db, 3, 20, 'Pässwört 🔑');
check(DEEC_Mail_Credentials::decrypt(3, 20, $imap['credential'], 1) === 'Pässwört 🔑', 'Existing IMAP format v1 still decrypts');
check(fails(fn() => DEEC_Mail_Credentials::open('smtp', $context, $imap['credential'])) === 'MAIL_CREDENTIAL_INVALID', 'An IMAP ciphertext is no SMTP credential');
check(str_contains(fails(fn() => DEEC_Mail_Credentials::open('oauth', $context, $sealed)), 'Invalid credential purpose'), 'Unknown purposes are refused');
// The same context encrypted with the installation key itself (no per-purpose key) does not open.
$master = base64_decode(trim(substr(file_get_contents($keyFile), strlen('DEWAWI-MAIL-KEY-1 '))), true);
$nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
$direct = 'v2:' . base64_encode($nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt('x', json_encode(['dewawi-credential', 2, 'smtp', $context], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $nonce, $master));
check(fails(fn() => DEEC_Mail_Credentials::open('smtp', $context, $direct)) === 'MAIL_CREDENTIAL_INVALID', 'SMTP secrets use a key derived for their purpose');
foreach (['tenant' => [0 => 'user', 1 => 4], 'owner' => [2 => 21], 'source' => [0 => 'shop'], 'endpoint' => [3 => ['mail.test', 587, 'tls', 'u20@mail.test', 'password']], 'unbound' => [3 => null]] as $label => $change)
	check(fails(fn() => DEEC_Mail_Credentials::open('smtp', array_replace($context, $change), $sealed)) === 'MAIL_CREDENTIAL_INVALID', 'Ciphertext opened for another ' . $label);
$raw = base64_decode(substr($sealed, 3));
foreach (['changed byte' => 'v2:' . base64_encode(substr($raw, 0, -1) . chr(ord(substr($raw, -1)) ^ 1)), 'truncated' => substr($sealed, 0, 40), 'other format' => 'v1:' . substr($sealed, 3), 'no base64' => 'v2:***', 'empty' => ''] as $label => $value)
	check(fails(fn() => DEEC_Mail_Credentials::open('smtp', $context, $value)) === 'MAIL_CREDENTIAL_INVALID', 'Manipulated ciphertext accepted: ' . $label);
$long = str_repeat('ü', 362) . 'x';
$longSealed = DEEC_Mail_Credentials::seal($db, 'smtp', $context, $long);
check(strlen($long) === DEEC_Mail_Credentials::MAX_PASSWORD && strlen($longSealed) <= 1024 && DEEC_Mail_Credentials::open('smtp', $context, $longSealed) === $long, 'Longest password fits the column');
check(fails(fn() => DEEC_Mail_Credentials::seal($db, 'smtp', $context, $long . 'y')) === 'MAIL_CREDENTIAL_LENGTH' && fails(fn() => DEEC_Mail_Credentials::seal($db, 'smtp', $context, '')) === 'MAIL_CREDENTIAL_LENGTH', 'Overlong or empty secrets refused');

// --- Stored rows: swapped ciphertexts, changed settings, key loss ---
$user(20, []);
$db->update('user', DEEC_Mail_Smtp::values($db, 'user', $row('user', 20), ['smtppass' => $long]), ['id = ?' => 20]);
$stored = $row('user', 20);
check($stored['smtppass'] === null && DEEC_Mail_Smtp::password('user', $stored) === $long, 'Longest multibyte password stored without truncation');
$user(21, ['smtpuser' => 'u20@mail.test']);
$db->insert('config', ['clientid' => 3, 'smtphost' => 'mail.test', 'smtpport' => 465, 'smtpsecure' => 'ssl', 'smtpuser' => 'u20@mail.test']);
$configId = (int)$db->lastInsertId();
$db->insert('shop', ['id' => 60, 'clientid' => 3, 'title' => 'SMTP shop', 'smtphost' => 'mail.test', 'smtpuser' => 'u20@mail.test']);
foreach ([['user', $row('user', 21)], ['client', $row('config', $configId)], ['shop', $row('shop', 60)], ['user', ['clientid' => 4] + $stored]] as [$source, $target])
	check(DEEC_Mail_Smtp::state($source, ['smtpcredential' => $stored['smtpcredential']] + $target) === 'reauthorize', 'Copied ciphertext accepted for ' . $source . ' ' . $target['id']);
foreach ([['smtphost' => 'MAIL.TEST'], ['smtpsecure' => 'tls', 'smtpport' => 25, 'smtpauth' => 0]] as $same) check(DEEC_Mail_Smtp::password('user', $same + $stored) === $long, 'Host case or unused user fields invalidated the password');
foreach ([['smtphost' => 'attacker.test'], ['smtpuser' => 'U20@mail.test']] as $changed) check(DEEC_Mail_Smtp::state('user', $changed + $stored) === 'reauthorize', 'Password followed a changed endpoint');
rename($keyFile, $keyFile . '.moved');
check(DEEC_Mail_Smtp::state('user', $stored) === 'unavailable' && !DEEC_Mail_Credentials::ready($db), 'Missing key reported as unavailable');
check(fails(fn() => DEEC_Mail_Smtp::values($db, 'user', $stored, ['smtppass' => 'new'])) === 'MESSAGES_SMTP_PASSWORD_UNAVAILABLE' && !file_exists($keyFile), 'A missing key is never replaced while ciphertexts exist');
file_put_contents($keyFile, 'DEWAWI-MAIL-KEY-1 ' . base64_encode(random_bytes(32)) . "\n");
check(DEEC_Mail_Smtp::state('user', $stored) === 'reauthorize', 'Another key never opens stored passwords');
unlink($keyFile);
rename($keyFile . '.moved', $keyFile);
check(DEEC_Mail_Smtp::state('user', $stored) === 'ready', 'Restored key opens stored passwords again');
$db->delete('user', 'id IN (20, 21)');
$db->delete('config', 'id = ' . $configId);
$db->delete('shop', 'id = 60');

// --- Conversion of existing plaintext passwords by the operator tool ---
$cli = static function (array $arguments, string $input = '') use ($work): array {
	$process = proc_open(array_merge(['php', $work . '/application/cli/smtp-credentials.php'], $arguments), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $work, ['PATH' => getenv('PATH')]);
	fwrite($pipes[0], $input); fclose($pipes[0]);
	$out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
	return [proc_close($process), json_decode($out ?: $err, true), $out . $err];
};
$plain = ['bound' => 'P20-' . bin2hex(random_bytes(4)), 'approve' => 'P21-' . bin2hex(random_bytes(4)), 'forged' => 'P22-' . bin2hex(random_bytes(4)), 'incomplete' => 'P23-' . bin2hex(random_bytes(4)),
	'same' => 'P24-' . bin2hex(random_bytes(4)), 'differs' => 'P25-' . bin2hex(random_bytes(4)), 'client' => 'C3-' . bin2hex(random_bytes(4)), 'shop' => 'S60-' . bin2hex(random_bytes(4)), 'portal' => 'PT-' . bin2hex(random_bytes(4))];
// Passwords saved with E1B.1 code carry an unencrypted binding (users with port 0 and their stored transport field).
$user(20, ['smtppass' => $plain['bound'], 'smtpsecure' => 'tls']);
$db->update('user', ['smtpbinding' => DEEC_Mail_Credentials::smtpBinding('user', 20, ['smtpport' => 0] + $row('user', 20))], ['id = ?' => 20]);
$user(21, ['smtppass' => $plain['approve']]);
$user(22, ['smtppass' => $plain['forged'], 'smtpbinding' => str_repeat('0', 64)]);
$user(23, ['smtppass' => $plain['incomplete'], 'smtphost' => '']);
$user(24, ['smtppass' => $plain['same']]);
$db->update('user', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'user', $row('user', 24), $plain['same'])], ['id = ?' => 24]);
$user(25, ['smtppass' => $plain['differs']]);
$db->update('user', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'user', $row('user', 25), 'something else')], ['id = ?' => 25]);
$user(26, []);
$db->update('user', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'user', $row('user', 26), 'ready-26')], ['id = ?' => 26]);
$db->insert('config', ['clientid' => 3, 'smtphost' => 'mail.test', 'smtpport' => 587, 'smtpsecure' => 'tls', 'smtpuser' => 'c3@mail.test', 'smtppass' => $plain['client']]);
$configId = (int)$db->lastInsertId();
$db->update('config', ['smtpbinding' => DEEC_Mail_Credentials::smtpBinding('client', 3, $row('config', $configId))], ['id = ?' => $configId]);
$db->insert('shop', ['id' => 60, 'clientid' => 3, 'activated' => 1, 'title' => 'SMTP shop', 'smtphost' => 'mail.test', 'smtpuser' => 's60@mail.test', 'smtppass' => $plain['shop']]);
$db->insert('portal', ['clientid' => 3, 'smtppass' => $plain['portal']]);
$clean = static fn(string $text) => !array_filter($plain, static fn($secret) => str_contains($text, $secret)) && !str_contains($text, 'v2:') && !str_contains($text, 'ready-26');

// Sessions of earlier versions held the complete user row, SMTP password included (synthetic files, PHP format).
$sessions = $work . '/session';
@mkdir($sessions, 0700);
$identity = static fn(string $secret): string => 'Zend_Auth|a:1:{s:7:"storage";O:8:"stdClass":4:{s:2:"id";i:20;s:8:"smtppass";s:' . strlen($secret) . ':"' . $secret . '";s:14:"smtpcredential";N;s:4:"name";s:7:"SMTP 20";}}';
file_put_contents($sessions . '/sess_old', $identity($plain['bound']) . 'Default|a:1:{s:4:"page";s:6:"/users";}');
file_put_contents($sessions . '/sess_new', 'Zend_Auth|a:1:{s:7:"storage";O:8:"stdClass":2:{s:2:"id";i:26;s:4:"name";s:7:"SMTP 26";}}');

[$code, $inventory, $text] = $cli(['--mode=inventory']);
check($code === 0 && $clean($text), 'Inventory runs read-only and shows no password or ciphertext');
[$code, $result] = $cli(['--mode=convert', '--execute=' . $inventory['inventory_sha256']]);
check($code === 2 && $result['error'] === 'maintenance_required' && isset($result['hint']) && $row('user', 21)['smtppass'] === $plain['approve'], 'No conversion outside update maintenance');
[$code, $result] = $cli(['--mode=readiness']);
check($code === 0 && in_array('conversion', $result['blocking'], true) && in_array('sessions', $result['blocking'], true) && $result['status'] === 'blocked', 'Plaintext and old sessions block the release');

// Update maintenance of this installation (database mode), as prepared on the update page.
require_once $work . '/tools/updates/Database.php';
$store = new DEEC_UpdateDatabase($db);
$installation = bin2hex(random_bytes(16));
$store->initialize(['format' => 1, 'installation' => $installation, 'database' => (new DewawiMigrationInspector($db, $work . '/install/config/migrations'))->databaseIdentity($installation)]);
$maintenance = bin2hex(random_bytes(16));
$store->write('maintenance', ['id' => $maintenance, 'since' => time()]);
$settings = ['adapter' => 'pdo_mysql', 'params' => $db->getConfig()];
check(fails(fn() => DEEC_UpdateDatabase::enter($settings, false)) === 'maintenance', 'Requests stay blocked during maintenance');
[$code, , $text] = $cli(['--mode=inventory']);
check($code === 1 && str_contains($text, 'Maintenance unavailable'), 'Without the maintenance id the tool is blocked like any request or worker');
$process = proc_open(['php', $work . '/application/cli/mail-sync.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $work, ['PATH' => getenv('PATH')]);
$text = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
check(proc_close($process) === 1 && str_contains($text, 'Maintenance unavailable'), 'The mail worker stays blocked during maintenance');
[$code, $result] = $cli(['--mode=convert', '--execute=' . $inventory['inventory_sha256'], '--maintenance=' . str_repeat('a', 32)]);
check($code === 1 && $result['error'] === 'maintenance_mismatch' && $row('user', 21)['smtppass'] === $plain['approve'], 'Another maintenance id is refused');
[$code, $result] = $cli(['--mode=convert', '--execute=' . $inventory['inventory_sha256'], '--maintenance=bad']);
check($code === 2 && $result['error'] === 'invalid_arguments', 'Malformed maintenance id refused');
// A running request holds the shared gate: the conversion waits for it and gives up without changes.
$request = Zend_Db::factory('Pdo_Mysql', $db->getConfig());
$request->beginTransaction();
$request->fetchOne('SELECT payload FROM ' . DEEC_UpdateDatabase::TABLE . " WHERE id = 'gate' LOCK IN SHARE MODE");
[$code, $result] = $cli(['--mode=convert', '--execute=' . $inventory['inventory_sha256'], '--maintenance=' . $maintenance]);
check($code === 1 && $result['error'] === 'busy' && $row('user', 21)['smtppass'] === $plain['approve'], 'Conversion waits for running requests: ' . json_encode($result));
$request->rollBack();
$request->closeConnection();
$normal = $cli;
$cli = static fn(array $arguments, string $input = '') => $cli(array_merge($arguments, ['--maintenance=' . $maintenance]), $input);
$entry = static function (array $inventory, string $source, int $id): array {
	foreach ($inventory['entries'] as $entry) if ($entry['source'] === $source && $entry['id'] === $id) return $entry;
	return [];
};
$expected = [['user', 20, 'bound'], ['user', 21, 'review'], ['user', 22, 'review'], ['user', 23, 'incomplete'], ['user', 24, 'inconsistent'], ['user', 25, 'inconsistent'], ['user', 26, 'ready'], ['client', $configId, 'bound'], ['shop', 60, 'review']];
foreach ($expected as [$source, $id, $state]) check(($entry($inventory, $source, $id)['state'] ?? null) === $state, "Inventory state of $source $id");
check($inventory['unused_plaintext'] === 1 && $inventory['schema'] === true && $entry($inventory, 'shop', 60)['policy'] === 'unchecked', 'Unused portal passwords and unchecked policy reported');
check($entry($inventory, 'user', 21)['host'] === 'mail.test' && $entry($inventory, 'user', 21)['port'] === 465 && $entry($inventory, 'user', 21)['user'] === 'u21@mail.test', 'Reviewed endpoint is the one used for sending');
[$code, $resolved] = $cli(['--mode=inventory', '--resolve']);
check($code === 0 && $resolved['inventory_sha256'] === $inventory['inventory_sha256'], 'Name resolution does not change the reviewed inventory');
$snapshot = static fn() => $db->fetchAll('SELECT id, smtppass, smtpbinding, smtpcredential FROM user WHERE id BETWEEN 20 AND 27 ORDER BY id');
$before = $snapshot();
[$code, $result] = $cli(['--mode=convert', '--execute=' . str_repeat('0', 64)]);
check($code === 1 && $result['error'] === 'inventory_changed' && $snapshot() === $before, 'Another inventory digest changes nothing');
$approve = $work . '/approve.txt';
file_put_contents($approve, $entry($inventory, 'user', 26)['fingerprint'] . "\n");
[$code, $result] = $cli(['--mode=convert', '--execute=' . $inventory['inventory_sha256'], '--approve-file=' . $approve]);
check($code === 1 && str_starts_with($result['error'], 'approval_invalid:') && $snapshot() === $before, 'Approval of an entry that needs none changes nothing');
file_put_contents($approve, "# reviewed by the operator\n" . $entry($inventory, 'user', 21)['fingerprint'] . "\n" . $entry($inventory, 'shop', 60)['fingerprint'] . "  # shop\n");
$other = Zend_Db::factory('Pdo_Mysql', $db->getConfig());
$other->fetchOne('SELECT GET_LOCK(?, 0)', [DEEC_Mail_SmtpConversion::LOCK]);
[$code, $result] = $cli(['--mode=convert', '--execute=' . $inventory['inventory_sha256'], '--approve-file=' . $approve]);
check($code === 1 && $result['error'] === 'busy' && $snapshot() === $before, 'A parallel conversion is refused');
$other->fetchOne('SELECT RELEASE_LOCK(?)', [DEEC_Mail_SmtpConversion::LOCK]);
[$code, $result, $text] = $cli(['--mode=convert', '--execute=' . $inventory['inventory_sha256'], '--approve-file=' . $approve]);
check($code === 0 && $clean($text), 'Conversion output shows no password: ' . $text);
$outcome = [];
foreach ($result['results'] as $item) $outcome[$item['source'] . $item['id']] = $item['result'];
check($outcome === ['user20' => 'authorized', 'user21' => 'authorized', 'user22' => 'owner_only', 'user23' => 'owner_only', 'user24' => 'plaintext_removed', 'user25' => 'inconsistent_kept',
	'client' . $configId => 'authorized', 'shop60' => 'authorized'] + array_diff_key($outcome, array_flip(['user20', 'user21', 'user22', 'user23', 'user24', 'user25', 'client' . $configId, 'shop60'])), 'Conversion results: ' . json_encode($outcome));
check($result['sessions'] === ['cleaned' => 1, 'failed' => 0] && !str_contains(file_get_contents($sessions . '/sess_old'), $plain['bound'])
	&& str_contains(file_get_contents($sessions . '/sess_old'), 's:8:"smtppass";N;s:14:"smtpcredential";N;s:4:"name";s:7:"SMTP 20";}}Default|a:1:{s:4:"page";s:6:"/users";}'), 'Old sessions lose the password and keep everything else');
check(!in_array('conversion', $result['readiness']['blocking'], true) && !in_array('sessions', $result['readiness']['blocking'], true), 'Conversion reports the readiness: ' . json_encode($result['readiness']['blocking']));
check($result['plaintext_remaining'] === 1 && (int)$db->fetchOne("SELECT COUNT(*) FROM user WHERE smtppass <> ''") === 1 && $row('user', 25)['smtppass'] === $plain['differs'], 'Only the contradictory plaintext remains for review');
check((int)$db->fetchOne("SELECT COUNT(*) FROM config WHERE smtppass <> ''") === 0 && (int)$db->fetchOne("SELECT COUNT(*) FROM shop WHERE smtppass <> ''") === 0 && (int)$db->fetchOne('SELECT COUNT(*) FROM user WHERE smtpbinding IS NOT NULL') === 0, 'No plaintext or unencrypted binding left in sending accounts');
check($db->fetchOne('SELECT smtppass FROM portal WHERE clientid = 3') === $plain['portal'], 'Unused portal data is reported, never changed');
check(DEEC_Mail_Smtp::password('user', $row('user', 20)) === $plain['bound'] && DEEC_Mail_Smtp::password('user', $row('user', 21)) === $plain['approve']
	&& DEEC_Mail_Smtp::password('client', $row('config', $configId)) === $plain['client'] && DEEC_Mail_Smtp::password('shop', $row('shop', 60)) === $plain['shop'], 'Bound and approved passwords keep working');
check(DEEC_Mail_Smtp::state('user', $row('user', 22)) === 'reauthorize' && DEEC_Mail_Smtp::pending('user', $row('user', 22)) === $plain['forged'] && DEEC_Mail_Smtp::state('user', $row('user', 23)) === 'reauthorize', 'Unapproved passwords are encrypted for their owner only');
check(DEEC_Mail_Smtp::password('user', $row('user', 24)) === $plain['same'] && $row('user', 24)['smtppass'] === null, 'Duplicate plaintext dropped after the ciphertext matched');

// Repeating changes nothing; a later approval authorizes a pending password without the plaintext.
$after = $snapshot();
[$code, $again] = $cli(['--mode=inventory']);
check($entry($again, 'user', 22)['state'] === 'pending' && $entry($again, 'user', 23)['state'] === 'pending' && $entry($again, 'user', 25)['state'] === 'inconsistent', 'Inventory after conversion');
[$code, $result] = $cli(['--mode=convert', '--execute=' . $again['inventory_sha256']]);
check($code === 0 && array_column($result['results'], 'result') === ['inconsistent_kept'] && $snapshot() === $after, 'Repeated conversion re-encrypts nothing');
file_put_contents($approve, $entry($again, 'user', 23)['fingerprint'] . "\n");
[$code, $result] = $cli(['--mode=convert', '--execute=' . $again['inventory_sha256'], '--approve-file=' . $approve]);
check($code === 1 && str_starts_with($result['error'], 'approval_invalid:'), 'An account without a complete login endpoint cannot be approved');
file_put_contents($approve, $entry($again, 'user', 22)['fingerprint'] . "\n");
[$code, $result] = $cli(['--mode=convert', '--execute=' . $again['inventory_sha256'], '--approve-file=' . $approve]);
check($code === 0 && DEEC_Mail_Smtp::password('user', $row('user', 22)) === $plain['forged'], 'Late approval authorizes the pending password');

// A row changed between inventory and conversion is left alone (interrupted or parallel saves).
$user(27, ['smtppass' => 'P27-old']);
$conversion = new DEEC_Mail_SmtpConversion($db);
$stale = $entry($conversion->inventory(), 'user', 27);
$db->update('user', ['smtphost' => 'attacker.test'], ['id = ?' => 27]);
$convertEntry = new ReflectionMethod($conversion, 'convertEntry');
check($convertEntry->invoke($conversion, $stale, true) === 'conflict' && $row('user', 27)['smtppass'] === 'P27-old' && $row('user', 27)['smtpcredential'] === null, 'Row with a changed endpoint is not converted for the approved one');
$db->update('user', ['smtphost' => 'mail.test'], ['id = ?' => 27]);
$read = $row('user', 27);
$db->update('user', ['smtppass' => 'P27-new'], ['id = ?' => 27]);
check((new ReflectionMethod($conversion, 'seal'))->invoke($conversion, 'user', $read, 'P27-old', true) === 'conflict' && $row('user', 27)['smtppass'] === 'P27-new' && $row('user', 27)['smtpcredential'] === null, 'Save between reading and writing wins');
$db->update('user', ['smtpuser' => 'U27@mail.test'], ['id = ?' => 27]);
check((new ReflectionMethod($conversion, 'update'))->invoke($conversion, 'user', ['smtppass' => 'P27-new'] + $read, ['smtppass' => null]) === false && $row('user', 27)['smtppass'] === 'P27-new', 'Compare-and-set detects a change of letter case');
$db->delete('user', 'id = 27');
$update = new ReflectionMethod($conversion, 'update');
$db->update('user', ['smtpcredential' => 'v2:other'], ['id = ?' => 25]);
check($update->invoke($conversion, 'user', $row('user', 25), ['smtppass' => null]) === true && $row('user', 25)['smtppass'] === null, 'Compare-and-set writes an unchanged row');
$db->update('user', ['smtppass' => $plain['differs'], 'smtpcredential' => DEEC_Mail_Smtp::seal($db, 'user', $row('user', 25), 'something else')], ['id = ?' => 25]);

// Shops have no password field: the operator stores a new password from standard input.
[$code, $result, $text] = $cli(['--mode=store', '--source=shop', '--id=60'], "S60-new-ä\n");
check($code === 0 && $result['state'] === 'ready' && !str_contains($text, 'S60-new') && DEEC_Mail_Smtp::password('shop', $row('shop', 60)) === 'S60-new-ä', 'Shop password stored from standard input: ' . $code . ' ' . preg_replace('/S60-new[^"]*/', '[hidden]', $text));
[$code, $result] = $cli(['--mode=store', '--source=user', '--id=20'], "x\n");
check($code === 2 && $result['error'] === 'invalid_arguments', 'Only shop passwords are stored by the tool');

// --- Sending readiness: required, unused, relay, missing, re-entry, sessions; release of normal operation ---
$user(28, []);
$user(29, ['activated' => 0, 'smtppass' => 'P29-' . bin2hex(random_bytes(4))]);
$user(30, ['deleted' => 1]);
$user(31, ['smtpuser' => '']);
$db->insert('config', ['clientid' => 2, 'smtphost' => 'relay.test', 'smtpport' => 25, 'smtpauth' => 0]);
$relayId = (int)$db->lastInsertId();
$db->insert('shop', ['id' => 61, 'clientid' => 3, 'activated' => 1, 'title' => 'Moved shop', 'smtphost' => 'mail.test', 'smtpuser' => 's61@mail.test']);
$db->update('shop', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'shop', $row('shop', 61), 'S61')], ['id = ?' => 61]);
$db->update('shop', ['smtphost' => 'other.test'], ['id = ?' => 61]);
[$code, $readiness, $text] = $cli(['--mode=readiness']);
$state = static function (string $source, int $id) use ($readiness): ?array {
	foreach ($readiness['accounts'] as $account) if ($account['source'] === $source && $account['id'] === $id) return $account;
	return null;
};
check($code === 0 && $clean($text) && !str_contains($text, 'S61'), 'Readiness shows no password');
foreach ([['user', 20, 'ready', true], ['user', 23, 'unused', false], ['user', 25, 'inconsistent', true], ['user', 28, 'missing', true], ['user', 29, 'conversion', false], ['user', 30, 'missing', false],
	['user', 31, 'incomplete', true], ['client', $relayId, 'relay', true], ['client', $configId, 'ready', true], ['shop', 60, 'ready', true], ['shop', 61, 'reauthorize', true]] as [$source, $id, $expect, $required]) {
	$account = $state($source, $id);
	if ($source === 'user' && $id === 30) { check($account['state'] === 'unused' && !$account['required'], 'Deleted users never block'); continue; }
	check($account && $account['state'] === $expect && $account['required'] === $required, "Readiness of $source $id: " . json_encode($account));
}
check(in_array('conversion', $readiness['blocking'], true) && in_array('portal:1', $readiness['attention'], true) && in_array($state('user', 28)['fingerprint'] . ':missing', $readiness['attention'], true), 'Unconverted plaintext of an inactive account still blocks; missing passwords need attention');
$inventory = $cli(['--mode=inventory'])[1];
[$code, $result] = $cli(['--mode=convert', '--execute=' . $inventory['inventory_sha256']]);
check($code === 0 && $row('user', 29)['smtppass'] === null && $result['readiness']['blocking'] === [] && $result['readiness']['status'] === 'attention', 'After the conversion only attention items remain');

// Release: blocked states always refuse, attention items need the acceptance of exactly this readiness.
mailActor(1, 3, 1);
$updates = new DewawiDatabaseUpdates($db, $work, []);
// The release cleans old sessions itself (users stay signed in); a session it cannot clean keeps blocking.
file_put_contents($sessions . '/sess_late', $identity('late-secret'));
$held = fopen($sessions . '/sess_late', 'rb'); flock($held, LOCK_SH);
check(fails(fn() => $updates->finish()) === 'smtp_blocked' && $store->read('maintenance') !== null && str_contains(file_get_contents($sessions . '/sess_late'), 'late-secret'), 'Release refused while a session still holds a password');
flock($held, LOCK_UN); fclose($held);
check(fails(fn() => $updates->finish()) === 'smtp_acceptance' && $store->read('maintenance') !== null, 'Release cleaned the session and still needs the acceptance');
check(!str_contains(file_get_contents($sessions . '/sess_late'), 'late-secret') && str_contains(file_get_contents($sessions . '/sess_late'), 's:4:"name";s:7:"SMTP 20"'), 'Cleaned session keeps the sign-in');
unlink($sessions . '/sess_late');
$smtp = $updates->status()['smtp'];
check($updates->status()['maintenance_id'] === $maintenance && $smtp['open'] === $smtp['attention'] && $smtp['attention'], 'Status lists the open attention items');
check(fails(fn() => $updates->finish()) === 'smtp_acceptance' && fails(fn() => $updates->finish(str_repeat('0', 64))) === 'smtp_acceptance' && $store->read('maintenance') !== null, 'No release without accepting the open items');
check(fails(fn() => $updates->maintained($maintenance, fn() => 'inside')) === 'none' && $updates->maintained($maintenance, fn() => 'inside') === 'inside', 'Data steps run inside the active maintenance');
$updates->finish($smtp['digest']);
$release = json_decode($db->fetchOne('SELECT payload FROM ' . DEEC_UpdateDatabase::TABLE . " WHERE id LIKE 'smtp-release:%'"), true);
check($store->read('maintenance') === null && $release['digest'] === $smtp['digest'] && $release['operator'] === 1 && $release['maintenance'] === $maintenance && $release['attention'] === $smtp['attention'], 'Explicit, traceable release ends maintenance');
check($updates->status()['smtp']['open'] === [] && fails(fn() => $updates->maintained($maintenance, fn() => null)) === 'maintenance_required', 'Accepted items stay accepted; no data step outside maintenance');
// A later maintenance needs a new acceptance only for new items.
$store->write('maintenance', ['id' => $maintenance, 'since' => time()]);
$updates->finish();
check($store->read('maintenance') === null, 'Unchanged accepted items need no new acceptance');
$store->write('maintenance', ['id' => $maintenance, 'since' => time()]);
$db->update('user', ['smtpuser' => ''], ['id = ?' => 28]);
check(fails(fn() => $updates->finish()) === 'smtp_acceptance', 'A new attention item needs a new acceptance');
$db->update('user', ['smtpuser' => 'u28@mail.test'], ['id = ?' => 28]);
check(DEEC_Mail_SmtpConversion::release(null, [], null) === null && fails(fn() => DEEC_Mail_SmtpConversion::release(['blocking' => ['conversion'], 'attention' => [], 'digest' => 'x'], [], 'x')) === 'smtp_blocked', 'Release rules');
// --- Automatic steps of the release: plaintext without an operator decision, missing key, aborted conversion ---
$plain32 = 'P32-' . bin2hex(random_bytes(4));
$user(32, ['smtppass' => $plain32]);
rename($keyFile, $keyFile . '.moved');
check(fails(fn() => $updates->finish()) === 'smtp_blocked' && $row('user', 32)['smtppass'] === $plain32 && $store->read('maintenance') !== null, 'Without the key the plaintext stays and blocks the release');
rename($keyFile . '.moved', $keyFile);
$other = Zend_Db::factory('Pdo_Mysql', $db->getConfig());
check((int)$other->fetchOne('SELECT GET_LOCK(?, 0)', [DEEC_Mail_SmtpConversion::LOCK]) === 1, 'Parallel conversion holds the lock');
check(fails(fn() => $updates->finish()) === 'smtp_blocked' && $row('user', 32)['smtppass'] === $plain32 && $store->read('maintenance') !== null, 'An aborted conversion is never reported as done');
$other->fetchOne('SELECT RELEASE_LOCK(?)', [DEEC_Mail_SmtpConversion::LOCK]);
check(fails(fn() => $updates->finish()) === 'smtp_acceptance' && $row('user', 32)['smtppass'] === null && DEEC_Mail_Smtp::pending('user', $row('user', 32)) === $plain32
	&& DEEC_Mail_Smtp::state('user', $row('user', 32)) === 'reauthorize', 'The release encrypts plaintext for its owner only, without a decision');
$updates->finish($updates->status()['smtp']['digest']);
check($store->read('maintenance') === null, 'Accepted approval item ends maintenance');

// --- eBay credentials (migration 008) are secured by the same release; a failure is never reported as done ---
$store->write('maintenance', ['id' => $maintenance, 'since' => time()]);
$ebayPlain = 'EBAY-' . bin2hex(random_bytes(4));
$db->insert('ebayaccount', ['id' => 70, 'clientid' => 3, 'userid' => 'seller', 'ftphost' => 'sftp.test', 'ftpport' => '22', 'ftpusername' => 'seller', 'ftptoken' => $ebayPlain]);
$checked = DEEC_Mail_SmtpConversion::check($db);
check(in_array('ebay_conversion', $checked['blocking'], true) && $checked['ebay'] === ['conversion' => 1] && $checked['status'] === 'blocked', 'Unconverted eBay credentials block the release');
$other->fetchOne('SELECT GET_LOCK(?, 0)', [DEEC_Ebay_Credentials::LOCK]);
$refused = fails(fn() => $updates->finish());
check($refused === 'smtp_blocked' && $db->fetchOne('SELECT ftptoken FROM ebayaccount WHERE id = 70') === $ebayPlain && $store->read('maintenance') !== null
	&& in_array('ebay_conversion', $updates->status()['smtp']['blocking'], true), 'A failed eBay conversion keeps maintenance and the readiness blocking');
$other->fetchOne('SELECT RELEASE_LOCK(?)', [DEEC_Ebay_Credentials::LOCK]);
rename($keyFile, $keyFile . '.moved');
check(in_array('ebay_unavailable', DEEC_Mail_SmtpConversion::check($db)['blocking'], true) && fails(fn() => $updates->finish()) === 'smtp_blocked'
	&& $db->fetchOne('SELECT ftptoken FROM ebayaccount WHERE id = 70') === $ebayPlain && $store->read('maintenance') !== null, 'Without the key eBay plaintext stays and blocks the release');
rename($keyFile . '.moved', $keyFile);
// A plaintext without a valid tenant is never converted: it stays for a decision and needs the explicit acceptance.
$db->insert('ebayaccount', ['id' => 71, 'clientid' => 0, 'userid' => 'orphan', 'token' => 'ORPHAN-' . bin2hex(random_bytes(4))]);
check(fails(fn() => $updates->finish()) === 'smtp_acceptance' && $db->fetchOne('SELECT ftptoken FROM ebayaccount WHERE id = 70') === null
	&& str_starts_with((string)$db->fetchOne('SELECT ftpcredential FROM ebayaccount WHERE id = 70'), 'v2:') && $store->read('maintenance') !== null, 'The release converts the eBay password and still needs the acceptance');
$smtp = $updates->status()['smtp'];
$kept = array_values(array_filter($smtp['open'], static fn(string $key): bool => str_starts_with($key, 'ebay:')));
check(!$smtp['blocking'] && count($kept) === 1 && str_ends_with($kept[0], ':owner') && !str_contains(json_encode($smtp), 'ORPHAN-') && !str_contains(json_encode($smtp), $ebayPlain), 'Kept eBay plaintext is named without its value');
$updates->finish($smtp['digest']);
check($store->read('maintenance') === null && DEEC_Ebay_Credentials::secret('sftp', $db->fetchRow('SELECT * FROM ebayaccount WHERE id = 70')) === $ebayPlain, 'Accepted eBay item ends maintenance; the converted password opens');
$db->delete('ebayaccount', 'id IN (70, 71)');
check(fails(fn() => $updates->smtpAccounts('remove', [str_repeat('0', 32)])) === 'maintenance_required', 'Removing SMTP settings belongs to the update maintenance');

// --- Targeted approval in normal operation, without the password ---
$account = static function (string $source, int $id) use ($db): ?array {
	foreach ((new DEEC_Mail_SmtpConversion($db))->readiness()['accounts'] as $a) if ($a['source'] === $source && $a['id'] === $id) return $a;
	return null;
};
foreach ([33, 34, 35, 36] as $id) {
	$user($id, []);
	$db->update('user', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'user', $row('user', $id), "P$id", false)], ['id = ?' => $id]);
}
$a32 = $account('user', 32);
check($a32['state'] === 'approval' && $a32['tenant'] === 3 && $a32['name'] === 'SMTP 32' && $a32['host'] === 'mail.test' && $a32['user'] === 'u32@mail.test', 'Pending account names owner, tenant, server and account');
$groups = DEEC_Mail_SmtpConversion::groups(array_filter((new DEEC_Mail_SmtpConversion($db))->readiness()['accounts'], static fn(array $a): bool => $a['state'] === 'approval'));
check(count($groups) === 5 && !array_filter($groups, static fn(array $g): bool => $g['count'] !== 1), 'Accounts on one server are never grouped by server alone');
$conversion = new DEEC_Mail_SmtpConversion($db);
$ready20 = $row('user', 20);
$credentials = static fn() => $db->fetchPairs('SELECT id, smtpcredential FROM user WHERE id BETWEEN 32 AND 36');
$before = $credentials();
check(fails(fn() => $conversion->approve([])) === 'selection_invalid' && fails(fn() => $conversion->approve(array_map('strval', range(1, 1001)))) === 'selection_invalid'
	&& fails(fn() => $conversion->approve([str_repeat('0', 32)])) === 'selection_changed', 'Empty, oversized or unknown selections are refused');
check(fails(fn() => $conversion->approve([$account('user', 20)['fingerprint']])) === 'selection_changed', 'Ready accounts cannot be approved again');
$other->fetchOne('SELECT GET_LOCK(?, 0)', [DEEC_Mail_SmtpConversion::LOCK]);
check(fails(fn() => $conversion->approve([$a32['fingerprint']])) === 'busy', 'Approval waits for a parallel conversion');
$other->fetchOne('SELECT RELEASE_LOCK(?)', [DEEC_Mail_SmtpConversion::LOCK]);
rename($keyFile, $keyFile . '.moved');
check(fails(fn() => $conversion->approve([$a32['fingerprint']])) === 'key_unavailable', 'Approval without the key is refused');
rename($keyFile . '.moved', $keyFile);
// The page showed the accounts; afterwards the server, the tenant or the password changed (parallel profile saves).
[$a33, $a34, $a35] = [$account('user', 33), $account('user', 34), $account('user', 35)];
$db->update('user', ['smtphost' => 'attacker.test'], ['id = ?' => 33]);
$db->update('user', ['clientid' => 4], ['id = ?' => 34]);
$db->update('user', DEEC_Mail_Smtp::values($db, 'user', $row('user', 35), ['smtppass' => 'P35-new']), ['id = ?' => 35]);
foreach ([[$a33, 'endpoint'], [$a34, 'tenant'], [$a35, 'password']] as [$stale, $label])
	check(fails(fn() => $conversion->approve([$a32['fingerprint'], $stale['fingerprint']])) === 'selection_changed', 'Approval after a changed ' . $label);
check(array_diff_key($credentials(), [35 => 1]) === array_diff_key($before, [35 => 1]) && DEEC_Mail_Smtp::password('user', $row('user', 35)) === 'P35-new', 'Refused approvals change nothing');
$db->update('user', ['smtphost' => 'mail.test'], ['id = ?' => 33]);
$db->update('user', ['clientid' => 3], ['id = ?' => 34]);
check(DEEC_Mail_Smtp::state('user', array_replace($row('user', 34), ['clientid' => 4])) === 'reauthorize', 'A credential never opens for another tenant');
check($conversion->approve([$a32['fingerprint'], $account('user', 33)['fingerprint']]) === ['approved' => 2, 'conflict' => 0], 'Selected accounts approved');
check(DEEC_Mail_Smtp::password('user', $row('user', 32)) === $plain32 && DEEC_Mail_Smtp::password('user', $row('user', 33)) === 'P33' && $row('user', 34)['smtpcredential'] === $before[34]
	&& DEEC_Mail_Smtp::state('user', $row('user', 34)) === 'reauthorize', 'Approval opens exactly the selected passwords, without re-entry');
check(fails(fn() => $conversion->approve([$a32['fingerprint']])) === 'selection_changed' && $row('user', 20) == $ready20, 'Approval is not repeated; ready accounts stay unchanged');

// --- Removal of settings that are not needed: never ready accounts, never users, tenants or shops ---
$a36 = $account('user', 36);
check(fails(fn() => $conversion->remove([$account('user', 20)['fingerprint']])) === 'selection_changed' && $row('user', 20) == $ready20, 'Ready accounts are never removed');
check($conversion->remove([$account('user', 34)['fingerprint'], $a36['fingerprint']]) === ['removed' => 2, 'conflict' => 0], 'Selected settings removed');
$removed = $row('user', 36);
check($removed && $removed['name'] === 'SMTP 36' && $removed['activated'] == 1 && $removed['smtphost'] === null && $removed['smtpuser'] === null && $removed['smtpcredential'] === null && $account('user', 36) === null,
	'Only the SMTP settings were removed, the user stays');
check(DEEC_Mail_Smtp::password('user', $row('user', 32)) === $plain32 && $row('user', 20) == $ready20, 'Other accounts unchanged by the removal');

// --- Large stocks: 2,100 tenant settings with the same old default account, converted, shown and cleaned up ---
$db->query("INSERT INTO client (id, company) SELECT seq, CONCAT('Bulk tenant ', seq) FROM seq_1000_to_3099");
$db->query("INSERT INTO config (clientid, smtphost, smtpport, smtpsecure, smtpuser, smtppass) SELECT seq, 'mail.test', 587, 'tls', 'default@mail.test', 'BULK-SECRET' FROM seq_1000_to_3099");
$started = microtime(true);
$bulk = new DEEC_Mail_SmtpConversion($db);
$bulk->convert($bulk->inventory()['inventory_sha256'], []);
check((int)$db->fetchOne("SELECT COUNT(*) FROM config WHERE clientid >= 1000 AND smtppass IS NULL AND smtpcredential LIKE 'v2:%'") === 2100, 'Bulk plaintext encrypted for the owners');
$largest = static fn() => DEEC_Mail_SmtpConversion::groups((new DEEC_Mail_SmtpConversion($db))->readiness()['accounts'])[0];
$group = $largest();
check($group['count'] === 2100 && $group['state'] === 'approval' && $group['source'] === 'client' && $group['user'] === 'default@mail.test', 'Identical settings form one group: ' . json_encode(array_diff_key($group, ['accounts' => 1])));
check(microtime(true) - $started < 60, 'Large stock handled in reasonable time: ' . round(microtime(true) - $started, 1) . ' s');
$db->update('config', ['smtpuser' => 'own@mail.test'], ['clientid = ?' => 1500]);
check(fails(fn() => $conversion->remove([$group['key']])) === 'selection_changed' && (int)$db->fetchOne('SELECT COUNT(*) FROM config WHERE clientid >= 1000 AND smtphost IS NOT NULL') === 2100,
	'A stale group selection changes nothing');
$group = $largest();
check($group['count'] === 2099 && $conversion->remove([$group['key']]) === ['removed' => 2099, 'conflict' => 0], 'Current group selection removed');
check((int)$db->fetchOne('SELECT COUNT(*) FROM config WHERE clientid >= 1000 AND smtphost IS NOT NULL') === 1 && $db->fetchOne('SELECT smtpuser FROM config WHERE clientid = 1500') === 'own@mail.test'
	&& (int)$db->fetchOne('SELECT COUNT(*) FROM config WHERE clientid >= 1000') === 2100 && (int)$db->fetchOne('SELECT COUNT(*) FROM client WHERE id >= 1000') === 2100
	&& DEEC_Mail_Smtp::password('user', $row('user', 32)) === $plain32 && $row('user', 20) == $ready20, 'Only the selected settings were removed; tenants, other and ready accounts stay');
$db->delete('config', 'clientid >= 1000');
$db->delete('client', 'id >= 1000');

// --- Separately authorized cleanup of the unused portal passwords ---
check(in_array('portal:1', (new DEEC_Mail_SmtpConversion($db))->readiness()['attention'], true), 'Portal plaintext reported');
[$code, $result] = $normal(['--mode=clear-portal']);
check($code === 2 && $result['error'] === 'invalid_arguments', 'Portal cleanup needs the expected number');
[$code, $result] = $normal(['--mode=clear-portal', '--expect=2']);
check($code === 1 && $result['error'] === 'inventory_changed' && $db->fetchOne('SELECT smtppass FROM portal WHERE clientid = 3') === $plain['portal'], 'Portal cleanup refuses another number');
[$code, $result, $text] = $normal(['--mode=clear-portal', '--expect=1']);
check($code === 0 && $result['cleared'] === 1 && $clean($text) && $db->fetchOne('SELECT smtppass FROM portal WHERE clientid = 3') === null && (int)$db->fetchOne('SELECT COUNT(*) FROM portal WHERE clientid = 3') === 1,
	'Portal plaintext emptied, the row stays');
check(!array_filter((new DEEC_Mail_SmtpConversion($db))->readiness()['attention'], static fn(string $key): bool => str_starts_with($key, 'portal:')), 'Portal no longer reported');

// --- New code on the schema before migration 004 (until the update ran): plaintext is never used or stored ---
$legacy = ['id' => 40, 'clientid' => 3, 'activated' => 1, 'smtphost' => 'mail.test', 'smtpuser' => 'u40@mail.test', 'smtppass' => 'old-plain'];
check(DEEC_Mail_Smtp::state('user', $legacy) === 'unavailable' && fails(fn() => DEEC_Mail_Smtp::config('user', $legacy)) === 'SMTP_UPDATE_PENDING', 'Plaintext of the old schema is never sent');
$db->query('ALTER TABLE shop RENAME COLUMN smtpcredential TO smtpcredential_pending');
try {
	// A new password or its removal only writes the credential column: the old schema refuses the save as a whole.
	$shop = ['id' => 60, 'clientid' => 3, 'smtphost' => 'mail.test', 'smtpuser' => 's60@mail.test', 'smtppass' => ''];
	$stored = $row('shop', 60);
	// The settings models name the pending update as the state of the password field (formState()).
	$model = ['smtpstate' => DEEC_Mail_Smtp::formState('shop', $shop)] + $shop;
	check($model['smtpstate'] === 'update' && DEEC_Mail_Smtp::formState('user', $row('user', 20)) === DEEC_Mail_Smtp::state('user', $row('user', 20)), 'Form state names the pending update');
	foreach ([['smtppass' => 'new-plain'], ['smtppassremove' => '1']] as $posted) foreach ([$shop, $model] as $current)
		check(fails(fn() => DEEC_Mail_Smtp::values($db, 'shop', $current, $posted)) === 'MESSAGES_SMTP_UPDATE_PENDING' && $row('shop', 60) == $stored, 'No password is stored before the update, with a clear message');
	check(DEEC_Mail_Smtp::values($db, 'shop', $shop, ['smtphost' => 'mail.test', 'smtppass' => '']) === ['smtphost' => 'mail.test'], 'Other settings still save before the update');
	check(DEEC_Mail_SmtpConversion::check($db) === null && fails(fn() => (new DEEC_Mail_SmtpConversion($db))->approve(['x'])) === 'schema_missing', 'Approval waits for the update');
} finally {
	$db->query('ALTER TABLE shop RENAME COLUMN smtpcredential_pending TO smtpcredential');
}
check(str_starts_with((string)DEEC_Mail_Smtp::values($db, 'shop', ['smtpstate' => 'none'] + $shop, ['smtppass' => 'after-update'])['smtpcredential'], 'v2:'), 'A settings model row stores passwords once the update ran');
$db->query('DROP TABLE ' . DEEC_UpdateDatabase::TABLE);
array_map('unlink', glob($sessions . '/sess_*'));

$db->delete('user', 'id BETWEEN 20 AND 36');
$db->delete('config', 'id IN (' . $configId . ', ' . $relayId . ')');
$db->delete('shop', 'id IN (60, 61)');
$db->delete('portal', 'clientid = 3');
echo "PASS: $checks SMTP credential encryption, binding and conversion checks\n";
