<?php

// IMAP client (reading, and only \Seen on listed UIDs as its single change), network policy and credential protection
// against the synthetic loopback server.
require __DIR__ . '/bootstrap.php';
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
function category(callable $call): string { try { $call(); return 'none'; } catch (DEEC_Mail_ImapException $e) { return $e->category(); } }
require __DIR__ . '/imap_helpers.php';
$ports = $fixture['ports'];
$control = 'imapControl';
$open = static fn(string $listener, string $security = 'tls', string $host = 'mail.test', array $options = []) => DEEC_Mail_Imap::open($host, $ports[$listener], $security, $options + ['deadline' => microtime(true) + 20]);
$account = $fixture['accounts']['client'];
// Three synthetic messages; UIDVALIDITY 7 renumbers them 1..3 as after a server-side folder rebuild.
foreach ([['\\Seen'], [], []] as $index => $flags) {
	$number = ['one', 'two', 'three'][$index];
	$control(['op' => 'add', 'mailbox' => 'client', 'flags' => $flags, 'internaldate' => sprintf('01-Dec-2026 %02d:00:00 +0100', 9 + $index), 'data' => "From: Sender <sender@mail.test>\r\nTo: client@mail.test\r\nSubject: Synthetic IMAP $number\r\nMessage-ID: <$number@mail.test>\r\nDate: Tue, 01 Dec 2026 10:00:00 +0000\r\n\r\nBody $number\r\n"]);
}
$control(['op' => 'uidvalidity', 'mailbox' => 'client', 'value' => 7]);

// --- Command allowlist ---
foreach (['CAPABILITY', 'STARTTLS', 'NOOP', 'LOGOUT', 'LOGIN {5}', 'AUTHENTICATE PLAIN', 'AUTHENTICATE PLAIN AGFiAGM=', 'EXAMINE "INBOX"', 'UID SEARCH ALL', 'UID SEARCH UID 5:*', 'UID FETCH 1,2,3 (UID RFC822.SIZE FLAGS INTERNALDATE)', 'UID FETCH 7 (UID BODY.PEEK[])',
	'EXAMINE "INBOX" (CONDSTORE)', 'UID SEARCH UNSEEN', 'UID SEARCH DELETED', 'UID FETCH 1,2 (UID FLAGS)'] as $command) check(DEEC_Mail_Imap::allowed($command), 'Read-only command rejected: ' . $command);
// The only changes: opening the INBOX for writing and \Seen on explicitly listed UIDs.
foreach (['SELECT "INBOX"', 'SELECT "INBOX" (CONDSTORE)', 'UID STORE 1,2 +FLAGS.SILENT (\\Seen)', 'UID STORE 3 -FLAGS.SILENT (\\Seen)'] as $command) check(DEEC_Mail_Imap::allowed($command), 'Read state command rejected: ' . $command);
foreach (['UID STORE 1 +FLAGS.SILENT (\\Deleted)', 'UID STORE 1 -FLAGS.SILENT (\\Flagged)', 'UID STORE 1 +FLAGS.SILENT (\\Answered)', 'UID STORE 1 FLAGS.SILENT (\\Seen)', 'UID STORE 1:* +FLAGS.SILENT (\\Seen)',
	'UID STORE * +FLAGS.SILENT (\\Seen)', 'UID STORE 1 +FLAGS.SILENT (\\Seen \\Deleted)', 'UID STORE 1 +FLAGS.SILENT (Seen)', 'STORE 1 +FLAGS.SILENT (\\Seen)', "UID STORE 1 +FLAGS.SILENT (\\Seen)\r\nEXPUNGE",
	'UID STORE 1 +FLAGS.SILENT (\\Seen) UNCHANGEDSINCE 5', 'SELECT "INBOX" (QRESYNC (1 2))', 'UID SEARCH UNSEEN DELETED', 'UID SEARCH SEEN'] as $command) check(!DEEC_Mail_Imap::allowed($command), 'Unsafe change allowed: ' . $command);
// Folders: listed with fixed arguments only, opened by a quoted printable ASCII name; nothing that creates, renames,
// deletes or subscribes folders, no literals, no status or extended list commands.
foreach (['LIST "" "*"', 'LSUB "" "*"', 'EXAMINE "Sent"', 'EXAMINE "Entw&APw-rfe"', 'SELECT "Sent" (CONDSTORE)', 'EXAMINE "a \\"quoted\\" \\\\ name"', 'EXAMINE "INBOX/Sub folder"'] as $command)
	check(DEEC_Mail_Imap::allowed($command), 'Folder command rejected: ' . $command);
foreach (['LIST "" "%"', 'LIST "INBOX" "*"', 'LIST (SUBSCRIBED) "" "*"', 'LIST "" "*" RETURN (SPECIAL-USE)', 'XLIST "" "*"', 'EXAMINE {5}', 'EXAMINE "a"b"', 'EXAMINE ""', "EXAMINE \"a\r\nDELETE x\"", "EXAMINE \"\xc3\xa4\"",
	'SELECT Sent', 'STATUS "Sent" (MESSAGES)', 'EXAMINE "' . str_repeat('a', 600) . '"', 'CREATE "Sent"', 'RENAME "a" "b"', 'DELETE "Sent"', 'SUBSCRIBE "x"', 'UNSUBSCRIBE "x"', 'EXAMINE "a\\"', 'EXAMINE "Sent" (QRESYNC (1 2))'] as $command)
	check(!DEEC_Mail_Imap::allowed($command), 'Unsafe folder command allowed: ' . $command);
foreach (['SELECT INBOX', 'UID STORE 1 +FLAGS (\\Seen)', 'STORE 1 +FLAGS (\\Seen)', 'EXPUNGE', 'UID EXPUNGE 1', 'CLOSE', 'COPY 1 Trash', 'UID MOVE 1 Trash', 'APPEND INBOX {3}', 'CREATE x', 'DELETE x', 'RENAME a b', 'SUBSCRIBE x',
	'UID FETCH 1 (BODY[])', 'UID FETCH 1 (RFC822)', 'UID FETCH 1 (RFC822.TEXT)', 'FETCH 1 (BODY.PEEK[])', 'UID FETCH 1:* (FLAGS)', 'UID FETCH 1 (BODY.PEEK[]) EXPUNGE', 'LOGIN user pass', "NOOP\r\nEXPUNGE", 'UID FETCH 1 (BODY[TEXT])', 'ENABLE QRESYNC', 'UID SEARCH UID *:1', 'UID SEARCH UID 1:* DELETED', "UID SEARCH UID 1:*\r\nEXPUNGE", 'SEARCH UID 1:*'] as $command) check(!DEEC_Mail_Imap::allowed($command), 'Write or unsafe command allowed: ' . $command);
// Moving (E4.3): UID MOVE of listed UIDs into one quoted folder; never a range, a copy, a plain MOVE or a second command.
foreach (['UID MOVE 1,2 "Archive"', 'UID MOVE 7 "INBOX"', 'UID MOVE 3 "Gel&APY-scht"'] as $command) check(DEEC_Mail_Imap::allowed($command), 'Move command rejected: ' . $command);
foreach (['UID MOVE 1:* "x"', 'UID MOVE * "x"', 'UID MOVE 1:3 "x"', 'MOVE 1 "x"', "UID MOVE 1 \"x\"\r\nEXPUNGE", 'UID COPY 1 "x"', 'UID MOVE 1 x', 'UID MOVE 1 {1}', 'UID MOVE 1 ""', 'UID MOVE 1 "a" "b"'] as $command)
	check(!DEEC_Mail_Imap::allowed($command), 'Unsafe move allowed: ' . $command);

// --- Network policy ---
foreach (['Mail.Test.' => 'mail.test', ' imap.example.com ' => 'imap.example.com', 'bücher.example' => 'xn--bcher-kva.example', '127.0.0.1' => '127.0.0.1', '::1' => '::1'] as $input => $expected) check(DEEC_Mail_NetworkPolicy::host($input) === $expected, 'Host normalization: ' . $input);
foreach (['', 'nodot', 'a..b', '-a.example', 'a_b.example', 'mail.test/x', 'mail.test:993', str_repeat('a', 64) . '.example', "mail\n.test"] as $invalid) check(DEEC_Mail_NetworkPolicy::host($invalid) === null, 'Invalid host accepted: ' . json_encode($invalid));
foreach (['10.1.2.3', '169.254.169.254', '100.64.0.1', '172.16.5.5', '192.168.1.1', '0.0.0.0', '224.0.0.1', '255.255.255.255', '::1', 'fc00::1', 'fe80::1', '::ffff:10.0.0.1', '::ffff:169.254.169.254', '2002:a00:1::1', '64:ff9b::a00:1'] as $ip) check(!DEEC_Mail_NetworkPolicy::allowed($ip), 'Internal address allowed: ' . $ip);
foreach (['93.184.216.34', '2a00:1450:4001::1', '127.0.0.1', '127.9.9.9', '::ffff:127.0.0.1'] as $ip) check(DEEC_Mail_NetworkPolicy::allowed($ip), 'Allowed address rejected: ' . $ip);
rename($work . '/configs/mail.ini', $work . '/configs/mail.ini.off');
DEEC_Mail_NetworkPolicy::reset();
check(!DEEC_Mail_NetworkPolicy::allowed('127.0.0.1') && DEEC_Mail_NetworkPolicy::settings()['ports'] === [993, 143] && DEEC_Mail_NetworkPolicy::settings()['cafile'] === null, 'Default policy blocks loopback and extra ports');
check(category(fn() => DEEC_Mail_NetworkPolicy::target('mail.test', $ports['main'])) === 'policy', 'Non-standard port needs operator approval');
rename($work . '/configs/mail.ini.off', $work . '/configs/mail.ini');
DEEC_Mail_NetworkPolicy::reset();
check(category(fn() => DEEC_Mail_NetworkPolicy::target('mixed.test', 993)) === 'policy', 'A name with any internal address is rejected');
check(category(fn() => DEEC_Mail_NetworkPolicy::target('metadata.test', 993)) === 'policy', 'Cloud metadata address rejected');
check(category(fn() => DEEC_Mail_NetworkPolicy::target('unknown.test', 993)) === 'unreachable', 'Unresolvable name');
check(category(fn() => DEEC_Mail_NetworkPolicy::target('mail.test', 25)) === 'policy', 'SMTP port rejected');
check(DEEC_Mail_NetworkPolicy::target('mail.test', 993) === ['host' => 'mail.test', 'ip' => '127.0.0.1', 'port' => 993], 'Checked address returned for pinning');
check(DEEC_Mail_NetworkPolicy::services('provider.test') === [['host' => 'imap.provider.test', 'port' => 993, 'security' => 'tls']], 'RFC 6186 discovery');
check(DEEC_Mail_NetworkPolicy::trusted('Mail.Test', 'mail.test', 993, 'tls') && DEEC_Mail_NetworkPolicy::trusted('mail.test', 'mail.test', 143, 'starttls'), 'Same host is trusted');
check(DEEC_Mail_NetworkPolicy::trusted('smtp.provider.test', 'imap.provider.test', $ports['main'], 'tls'), 'Operator mapping is trusted');
foreach ([['smtp.provider.test', 'imap.provider.test', 993, 'tls'], ['smtp.provider.test', 'imap.provider.test', $ports['main'], 'starttls'], ['mail.test', 'attacker.test', 993, 'tls'], ['smtp.mail.test', 'imap.mail.test', 993, 'tls'], ['mail.test', 'mail.test', 993, 'plain'], ['', 'mail.test', 993, 'tls']] as [$smtp, $imap, $port, $security])
	check(!DEEC_Mail_NetworkPolicy::trusted($smtp, $imap, $port, $security), "Untrusted endpoint accepted: $smtp => $imap:$port:$security");

// --- Read-only session ---
$control(['op' => 'reset']);
$before = $control(['op' => 'state'])['flags'];
$imap = $open('main');
check(in_array('AUTH=PLAIN', $imap->capabilities(), true), 'Capabilities after TLS');
$imap->login($account['user'], $account['password']);
$folder = $imap->examine();
check($folder['uidvalidity'] === 7 && $folder['exists'] === 3 && $folder['uidnext'] === 4, 'EXAMINE state: ' . json_encode($folder));
check($imap->search() === [1, 2, 3], 'UID SEARCH');
$meta = $imap->metadata([1, 2, 3]);
check(count($meta) === 3 && $meta[1]['seen'] === true && $meta[2]['seen'] === false && $meta[2]['size'] > 0 && $meta[2]['internaldate']->format('Y-m-d H:i:s') === '2026-12-01 09:00:00', 'Metadata: ' . json_encode($meta));
$body = $imap->body(2);
check(strlen($body) === $meta[2]['size'] && str_contains($body, 'Subject: Synthetic IMAP two'), 'BODY.PEEK fetch is byte exact');
$imap->logout();
$state = $control(['op' => 'state']);
$imap = $open('main'); $imap->login($account['user'], $account['password']); $imap->examine();
check($imap->search(2) === [2, 3] && $imap->search(9) === [3], 'UID SEARCH from a UID (the newest message is always included)');
$imap->logout();
// A large mailbox answers with one line of 20,000 UIDs; a malformed or missing result is a protocol error, never an empty folder.
$control(['op' => 'generate', 'mailbox' => 'huge', 'count' => 20000, 'prefix' => 'Huge']);
$huge = $fixture['accounts']['huge'];
$imap = $open('main'); $imap->login($huge['user'], $huge['password']); $imap->examine();
check($imap->search() === range(1, 20000) && $imap->search(19990) === range(19990, 20000), 'UID SEARCH with 20,000 results');
foreach (['bad_search', 'no_search'] as $flag) {
	$control(['op' => 'configure', 'listener' => 'main', 'flags' => [$flag => true]]);
	try { $imap->search(); $category = null; } catch (DEEC_Mail_ImapException $exception) { $category = $exception->category(); }
	check($category === 'protocol', 'Unusable SEARCH result is a protocol error: ' . $flag);
	$imap = $open('main'); $imap->login($huge['user'], $huge['password']); $imap->examine();
}
$control(['op' => 'configure', 'listener' => 'main', 'flags' => []]);
$imap->logout();

// --- Read state: \Seen on listed UIDs only, other flags and messages unchanged, success only from the flags read again ---
foreach (['one', 'two', 'three'] as $number) $control(['op' => 'add', 'mailbox' => 'imapflags', 'data' => "Subject: Flags $number\r\n\r\nBody\r\n"]);
$control(['op' => 'flag', 'mailbox' => 'imapflags', 'uids' => [2], 'flag' => '\\Flagged']);
$control(['op' => 'flag', 'mailbox' => 'imapflags', 'uids' => [3], 'flag' => '\\Answered']);
$flagged = $fixture['accounts']['imapflags'];
$session = static function (array $flags = []) use ($control, $open, $flagged): DEEC_Mail_Imap {
	$control(['op' => 'configure', 'listener' => 'main', 'flags' => $flags]);
	$imap = $open('main');
	$imap->login($flagged['user'], $flagged['password']);
	return $imap;
};
$control(['op' => 'reset']);
$imap = $session();
$selected = $imap->select();
check($selected['writable'] === true && $selected['exists'] === 3 && $selected['highestmodseq'] === null, 'SELECT grants writing: ' . json_encode($selected));
check($imap->unseen() === [1, 2, 3] && $imap->flags([1, 2, 3]) === [1 => false, 2 => false, 3 => false], 'Unseen UIDs and flags');
check($imap->seen([2, 3], true) && $imap->flags([1, 2, 3]) === [1 => false, 2 => true, 3 => true] && $imap->unseen() === [1], 'Seen set on the listed UIDs only');
check($imap->seen([3], false) && $imap->flags([3]) === [3 => false], 'Seen removed');
$check = $control(['op' => 'state']);
$imap->logout();
check($check['flags']['imapflags'] === ['1' => [], '2' => ['\\Flagged', '\\Seen'], '3' => ['\\Answered']] && $check['violations'] === [], 'Other flags kept: ' . json_encode($check['flags']['imapflags']));
check(array_map(static fn($s) => [$s['mode'], $s['uids']], $check['stores']) === [['+FLAGS.SILENT', [2, 3]], ['-FLAGS.SILENT', [3]]], 'Exactly the listed UIDs changed');
check(count($check['flags']['imapflags']) === 3 && !preg_grep('/EXPUNGE|CLOSE|COPY|MOVE|APPEND/', array_column($check['log'], 'command')), 'Nothing deleted, closed or moved');
// A refusal is reported, not thrown, and the session stays usable; a dropped connection is an error.
$imap = $session(['store_no' => true]);
$imap->select();
check($imap->seen([1], true) === false && $imap->flags([1]) === [1 => false], 'Refused STORE: reported and nothing changed');
$imap->logout();
$imap = $session(['select_readonly' => true]);
check($imap->select()['writable'] === false, 'A read-only INBOX is reported as not writable');
$imap->logout();
$imap = $session(['store_drop' => true]);
$imap->select();
check(category(fn() => $imap->seen([1], true)) === 'unreachable', 'Connection lost during STORE');
$imap = $session(['flags_missing' => true]);
$imap->select();
check($imap->flags([1, 2]) === [], 'FLAGS missing in the answer: unknown, never assumed');
$imap->logout();
// CONDSTORE: HIGHESTMODSEQ changes with every flag change; NOMODSEQ or no capability means no value.
$imap = $session(['condstore' => true]);
$first = $imap->examine()['highestmodseq'];
$imap->logout();
$control(['op' => 'flag', 'mailbox' => 'imapflags', 'uids' => [1]]);
$imap = $session(['condstore' => true]);
check(is_int($first) && $imap->examine()['highestmodseq'] > $first, 'HIGHESTMODSEQ reported and increased by a flag change');
$imap->logout();
$imap = $session(['condstore' => true, 'nomodseq' => true]);
check($imap->examine()['highestmodseq'] === null, 'NOMODSEQ: no value');
$imap->logout();
$log = array_column($control(['op' => 'state'])['log'], 'command');
check(in_array('EXAMINE "INBOX" (CONDSTORE)', $log, true) && in_array('SELECT "INBOX"', $log, true), 'CONDSTORE requested only when announced');
$control(['op' => 'configure', 'listener' => 'main', 'flags' => []]);
check($state['flags'] === $before && $state['violations'] === [], 'Server flags unchanged and no write command: ' . json_encode($state['violations']));
check(array_column($state['log'], 'command') === ['CAPABILITY', 'AUTHENTICATE [redacted]', 'CAPABILITY', 'EXAMINE "INBOX"', 'UID SEARCH ALL', 'UID FETCH 1,2,3 (UID RFC822.SIZE FLAGS INTERNALDATE)', 'UID FETCH 2 (UID BODY.PEEK[])', 'LOGOUT'], 'Exact read-only command sequence: ' . json_encode(array_column($state['log'], 'command')));
$encoded = json_encode($state);
check(!str_contains($encoded, $account['password']) && !str_contains($encoded, 'Synthetic IMAP two') && !str_contains($encoded, base64_encode("\0" . $account['user'] . "\0" . $account['password'])), 'Server protocol contains no password or message content');

// LOGIN with literals, AUTHENTICATE with continuation, STARTTLS and IP literal with certificate SAN.
$control(['op' => 'configure', 'listener' => 'main', 'flags' => ['capabilities' => ['IMAP4rev1']]]);
$imap = $open('main'); $imap->login($account['user'], $account['password']); check($imap->examine()['exists'] === 3, 'LOGIN with literals'); $imap->logout();
$control(['op' => 'configure', 'listener' => 'main', 'flags' => ['capabilities' => ['IMAP4rev1', 'AUTH=PLAIN']]]);
$imap = $open('main'); $imap->login($account['user'], $account['password']); $imap->logout();
$imap = $open('starttls', 'starttls'); $imap->login($account['user'], $account['password']); check($imap->examine()['uidvalidity'] === 7, 'STARTTLS session'); $imap->logout();
$imap = $open('main', 'tls', '127.0.0.1'); $imap->logout();
$control(['op' => 'configure', 'listener' => 'main', 'flags' => []]);
check($control(['op' => 'state'])['violations'] === [], 'Login variants stay read-only');

// --- Failures (all before credentials reach an unverified peer) ---
$control(['op' => 'reset']);
check(category(fn() => $open('plain', 'starttls')) === 'tls_unavailable', 'Missing STARTTLS is never downgraded');
check(category(fn() => $open('plain', 'tls')) === 'tls_unavailable', 'Plain server on TLS port');
check(category(fn() => $open('starttls', 'none')) === 'tls_unavailable', 'Unencrypted mode refused');
check(category(fn() => $open('wrongname')) === 'certificate', 'Certificate for another name');
check(category(fn() => $open('expired')) === 'certificate', 'Expired certificate');
check(category(fn() => $open('main', 'tls', 'mail.test', ['cafile' => $work . '/pki/valid.pem'])) === 'certificate', 'Untrusted issuer');
check(category(fn() => DEEC_Mail_Imap::open('mail.test', $ports['closed'], 'tls')) === 'unreachable', 'Closed port');
$state = $control(['op' => 'state']);
check(array_sum($state['logins']) === 0 && array_sum($state['marker']) === 0, 'No credential sent on failed TLS');
$failures = [
	[['capabilities' => ['IMAP4rev1', 'LOGINDISABLED', 'AUTH=XOAUTH2']], 'oauth_only', fn($i) => $i->login($account['user'], $account['password'])],
	[['auth_fail' => true], 'auth', fn($i) => $i->login($account['user'], $account['password'])],
	[['no_readonly' => true], 'readonly', function ($i) use ($account) { $i->login($account['user'], $account['password']); $i->examine(); }],
	[['malformed' => true], 'protocol', function ($i) use ($account) { $i->login($account['user'], $account['password']); $i->examine(); $i->body(2); }],
	[['drop_literal' => true], 'unreachable', function ($i) use ($account) { $i->login($account['user'], $account['password']); $i->examine(); $i->body(2); }],
	[['huge_literal' => true], 'too_large', function ($i) use ($account) { $i->login($account['user'], $account['password']); $i->examine(); $i->body(2); }],
	[['bye_after_login' => true], 'unreachable', function ($i) use ($account) { $i->login($account['user'], $account['password']); $i->examine(); }],
];
foreach ($failures as [$flags, $expected, $call]) {
	$control(['op' => 'configure', 'listener' => 'main', 'flags' => $flags]);
	check(category(function () use ($open, $call) { $call($open('main')); }) === $expected, 'Failure category ' . $expected . ' for ' . json_encode($flags));
}
$control(['op' => 'configure', 'listener' => 'main', 'flags' => ['longline' => true]]);
check(category(fn() => $open('main')) === 'protocol', 'Overlong response line');
$control(['op' => 'configure', 'listener' => 'main', 'flags' => ['greeting' => '* PREAUTH welcome']]);
check(category(fn() => $open('main')) === 'protocol', 'Pre-authenticated greeting refused');
$control(['op' => 'configure', 'listener' => 'main', 'flags' => ['delay' => 3]]);
$started = microtime(true);
check(category(fn() => $open('main', 'tls', 'mail.test', ['deadline' => microtime(true) + 2])) === 'timeout' && microtime(true) - $started < 4, 'Deadline bounds slow servers');
$control(['op' => 'configure', 'listener' => 'main', 'flags' => []]);
check($control(['op' => 'state'])['violations'] === [], 'Failure handling issues no write command');

// --- Credential protection ---
$db = Mail_Model_Database::adapter();
$keyFile = $work . DEEC_Mail_Credentials::FILE;
check(DEEC_Mail_Credentials::available() && !is_file($keyFile), 'Key is created on first use only');
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Crypto', 'address' => 'crypto@example.invalid', 'created' => '2026-12-01 00:00:00']);
$cryptoBox = (int)$db->lastInsertId();
$sealed = DEEC_Mail_Credentials::encrypt($db, 1, $cryptoBox, 'Pässwörd-🔑');
check(is_file($keyFile) && (fileperms($keyFile) & 0777) === 0600 && str_starts_with(file_get_contents($keyFile), 'DEWAWI-MAIL-KEY-1 '), 'Key file is private');
check(!str_contains($sealed['credential'], 'Pässwörd') && $sealed['credentialkey'] === 1 && DEEC_Mail_Credentials::decrypt(1, $cryptoBox, $sealed['credential'], 1) === 'Pässwörd-🔑', 'Round trip');
check(DEEC_Mail_Credentials::encrypt($db, 1, $cryptoBox, 'x')['credential'] !== DEEC_Mail_Credentials::encrypt($db, 1, $cryptoBox, 'x')['credential'], 'Random nonce');
$denied = static function (callable $call): string { try { $call(); return 'none'; } catch (RuntimeException $e) { return $e->getMessage(); } };
check($denied(fn() => DEEC_Mail_Credentials::decrypt(1, $cryptoBox + 1, $sealed['credential'], 1)) === 'MAIL_CREDENTIAL_INVALID', 'Ciphertext bound to mailbox');
check($denied(fn() => DEEC_Mail_Credentials::decrypt(2, $cryptoBox, $sealed['credential'], 1)) === 'MAIL_CREDENTIAL_INVALID', 'Ciphertext bound to tenant');
check($denied(fn() => DEEC_Mail_Credentials::decrypt(1, $cryptoBox, substr($sealed['credential'], 0, -4) . 'AAA=', 1)) === 'MAIL_CREDENTIAL_INVALID', 'Tampering detected');
check($denied(fn() => DEEC_Mail_Credentials::decrypt(1, $cryptoBox, $sealed['credential'], 2)) === 'MAIL_CREDENTIAL_INVALID', 'Unknown key version');
$db->update('mailbox', $sealed, ['id = ?' => $cryptoBox]);
$key = file_get_contents($keyFile);
rename($keyFile, $keyFile . '.backup');
check($denied(fn() => DEEC_Mail_Credentials::encrypt($db, 1, $cryptoBox, 'new')) === 'MAIL_KEY_MISSING' && !is_file($keyFile), 'No replacement key while ciphertexts exist');
check($denied(fn() => DEEC_Mail_Credentials::decrypt(1, $cryptoBox, $sealed['credential'], 1)) === 'MAIL_KEY_MISSING', 'Missing key reported');
symlink($keyFile . '.backup', $keyFile);
check($denied(fn() => DEEC_Mail_Credentials::decrypt(1, $cryptoBox, $sealed['credential'], 1)) === 'MAIL_KEY_UNAVAILABLE', 'Symlinked key refused');
unlink($keyFile);
rename($keyFile . '.backup', $keyFile);
check(file_get_contents($keyFile) === $key && DEEC_Mail_Credentials::decrypt(1, $cryptoBox, $sealed['credential'], 1) === 'Pässwörd-🔑', 'Restored key decrypts again');
$db->delete('mailbox', ['id = ?' => $cryptoBox]);
$parts = ['source' => 'user_smtp', 'account' => 'Owner@Mail.Test', 'smtphost' => 'mail.test', 'imaphost' => 'mail.test', 'port' => 993, 'security' => 'tls', 'imapuser' => 'owner@mail.test'];
check(DEEC_Mail_Credentials::fingerprint($parts) === DEEC_Mail_Credentials::fingerprint(['account' => ' OWNER@mail.test '] + array_reverse($parts)), 'Fingerprint ignores case, spacing and order');
foreach (['account' => 'other@mail.test', 'smtphost' => 'attacker.test', 'imaphost' => 'attacker.test', 'port' => 143, 'security' => 'starttls', 'imapuser' => 'x@mail.test', 'source' => 'client_smtp'] as $field => $value)
	check(DEEC_Mail_Credentials::fingerprint([$field => $value] + $parts) !== DEEC_Mail_Credentials::fingerprint($parts), 'Fingerprint covers ' . $field);
echo "PASS: $checks IMAP client, read-only, TLS, network policy and credential checks\n";
