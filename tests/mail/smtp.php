<?php

// Encrypted SMTP passwords: purpose and key separation, owner and endpoint binding, tampering, key loss, length limits
// and the operator conversion of plaintext passwords (inventory, approval, repetition, conflicts, lock, shop storage).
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
$db->insert('shop', ['id' => 60, 'clientid' => 3, 'title' => 'SMTP shop', 'smtphost' => 'mail.test', 'smtpuser' => 's60@mail.test', 'smtppass' => $plain['shop']]);
$db->insert('portal', ['clientid' => 3, 'smtppass' => $plain['portal']]);
$clean = static fn(string $text) => !array_filter($plain, static fn($secret) => str_contains($text, $secret)) && !str_contains($text, 'v2:') && !str_contains($text, 'ready-26');

[$code, $inventory, $text] = $cli(['--mode=inventory']);
check($code === 0 && $clean($text), 'Inventory runs read-only and shows no password or ciphertext');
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

// Shops have no password field: the operator stores a new password from standard input.
[$code, $result, $text] = $cli(['--mode=store', '--source=shop', '--id=60'], "S60-new-ä\n");
check($code === 0 && $result['state'] === 'ready' && !str_contains($text, 'S60-new') && DEEC_Mail_Smtp::password('shop', $row('shop', 60)) === 'S60-new-ä', 'Shop password stored from standard input: ' . $code . ' ' . preg_replace('/S60-new[^"]*/', '[hidden]', $text));
[$code, $result] = $cli(['--mode=store', '--source=user', '--id=20'], "x\n");
check($code === 2 && $result['error'] === 'invalid_arguments', 'Only shop passwords are stored by the tool');

$db->delete('user', 'id BETWEEN 20 AND 27');
$db->delete('config', 'id = ' . $configId);
$db->delete('shop', 'id = 60');
$db->delete('portal', 'clientid = 3');
echo "PASS: $checks SMTP credential encryption, binding and conversion checks\n";
