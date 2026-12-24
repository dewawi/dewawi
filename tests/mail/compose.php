<?php

// Writing, answering and forwarding (E3) on the service level with the real permission model, the synthetic SMTP server
// (tests/mail/smtp_server.py, nothing relayed) and the synthetic IMAP server: senders and rights (E3-01 to E3-04), the
// content of the received bytes (E3-05), recipients and the suppression list (E3-06), drafts and revisions (E3-07),
// parallel answers (E3-08), outcomes of a send (E3-09), the copy in Sent (E3-10, E3-11) and the history (E3-12).
// Tenant 5 is the mail tenant, 6 its child, 7 a foreign one. Synthetic data only.
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/imap_helpers.php';

// Worker process of the concurrency checks: one send of the same draft revision at a common start time.
if (($argv[1] ?? '') === 'race') {
	mailActor((int)$argv[3], 5);
	@time_sleep_until((float)$argv[2]);
	try { echo (new Mail_Service_Send(new Mail_Service_Compose()))->send((int)$argv[4], (int)$argv[5])['id']; }
	catch (Throwable $exception) { echo get_class($exception) . ':' . $exception->getMessage(); }
	exit;
}
// The same, for a form that does not know its draft yet: the editor's token names it (Mail_Service_Compose::claim()).
if (($argv[1] ?? '') === 'claim') {
	mailActor((int)$argv[3], 5);
	@time_sleep_until((float)$argv[2]);
	try {
		$compose = new Mail_Service_Compose();
		$draft = $compose->claim($argv[4], json_decode($argv[5], true));
		// A request that starts after another one sent this state is led to its attempt, as the controller does (edit, then view).
		if ($draft['state'] === 'closed') echo $compose->db()->fetchOne('SELECT id FROM mailsend WHERE clientid = ? AND draftid = ? AND userid = ? ORDER BY id DESC LIMIT 1', [$compose->clientId(), $draft['id'], $compose->userId()]);
		else echo $draft['state'] ?? (new Mail_Service_Send($compose))->send($draft['id'], $draft['revision'])['id'];
	} catch (Throwable $exception) { echo get_class($exception) . ':' . $exception->getMessage(); }
	exit;
}
// The same token saved by an autosave only (the save request of the editor).
if (($argv[1] ?? '') === 'autosave') {
	mailActor((int)$argv[3], 5);
	@time_sleep_until((float)$argv[2]);
	try { echo 'saved:' . ((new Mail_Service_Compose())->claim($argv[4], json_decode($argv[5], true))['state'] ?? 'open'); }
	catch (Throwable $exception) { echo get_class($exception) . ':' . $exception->getMessage(); }
	exit;
}

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
function fails(callable $run): string { try { $run(); return 'none'; } catch (Throwable $e) { return $e->getMessage() . ($e instanceof DomainException ? '' : '/' . $e->getCode()); } }
$smtpFixture = json_decode(file_get_contents($work . '/smtp-fixture.json'), true);
function smtpControl(array $request): array {
	global $smtpFixture;
	$socket = stream_socket_client('tcp://127.0.0.1:' . $smtpFixture['control'], $errno, $error, 5);
	fwrite($socket, json_encode($request) . "\n");
	$response = json_decode(fgets($socket), true);
	fclose($socket);
	return $response;
}
$db = Mail_Model_Database::adapter();
$now = gmdate('Y-m-d H:i:s');
$secrets = array_merge(array_column($smtpFixture['accounts'], 'password'), array_column($fixture['accounts'], 'password'));
$row = static function (string $table, array $values) use ($db): int {
	foreach ($db->fetchAll("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'", [$table]) as $column) {
		$values += [$column['COLUMN_NAME'] => match (true) { str_contains($column['DATA_TYPE'], 'int') || in_array($column['DATA_TYPE'], ['decimal', 'float', 'double'], true) => 0,
			in_array($column['DATA_TYPE'], ['date', 'datetime', 'timestamp'], true) => '2026-01-01 00:00:00', default => '' }];
	}
	$db->insert($table, $values);
	return (int)$db->lastInsertId();
};
foreach ([5 => 0, 6 => 5, 7 => 0] as $client => $parent) $db->query('INSERT IGNORE INTO client (id, parentid, company, activated) VALUES (?, ?, ?, 1)', [$client, $parent, 'Compose ' . $client]);
$db->query('INSERT IGNORE INTO email_suppression_state (id, version) VALUES (1, 1)');
// 501 administrates tenant 5 without membership; 502 sends personally; 503 and 507 send as "Team" and work on it; 504
// only reads "Team"; 505 has no rights; 506's profile uses the address of "Team"; 601 sends in the child tenant 6.
$send = ['contacts' => ['contact' => ['view', 'add', 'edit']]];
// 508 has the profile's account, further personal senders and Info; 509 only a further personal sender.
$sendSetup = $send + ['mail' => ['mailbox' => ['view', 'add', 'edit']]];
$users = [501 => [5, 1, $send], 502 => [5, 0, $send], 503 => [5, 0, $send], 504 => [5, 0, ['contacts' => ['contact' => ['view']]]], 505 => [5, 0, []], 506 => [5, 0, $send], 507 => [5, 0, $send], 508 => [5, 0, $sendSetup], 509 => [5, 0, $sendSetup],
	601 => [6, 0, $send], 701 => [7, 0, $send]];
foreach ($users as $id => [$client, $admin, $rights]) {
	$row('user', ['id' => $id, 'name' => 'Compose ' . $id, 'email' => "user$id@firma.test", 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => 0]);
	if ($rights) $row('permission', ['userid' => $id, 'clientid' => $client, 'deleted' => 0] + array_map('json_encode', $rights));
}
// Personal accounts: the fixed port 465 of personal sending is not served here, so a send fails safely before any data.
foreach ([502 => 'anna@firma.test', 506 => 'team@mail.test', 508 => 'lena@firma.test', 601 => 'kind@firma.test', 701 => 'fremd@firma.test'] as $id => $address) {
	$db->update('user', ['smtphost' => 'mail.test', 'smtpuser' => $address, 'emailsender' => 'Compose ' . $id, 'emailsignature' => '<p>Gruß <b>' . $id . '</b><img src="http://127.0.0.1:9/track.gif"></p>'], ['id = ?' => $id]);
	$user = $db->fetchRow('SELECT * FROM user WHERE id = ?', [$id]);
	$db->update('user', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'user', $user, 'personal-' . $id)], ['id = ?' => $id]);
}
// The tenant account (config) on the synthetic server.
$config = $row('config', ['clientid' => 5, 'smtphost' => 'mail.test', 'smtpport' => $smtpFixture['port'], 'smtpauth' => 1, 'smtpsecure' => 'ssl', 'smtpuser' => $smtpFixture['accounts']['tenant']['user']]);
$db->update('config', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'client', $db->fetchRow('SELECT * FROM config WHERE id = ?', [$config]), $smtpFixture['accounts']['tenant']['password'])], ['id = ?' => $config]);
foreach ([[9001, 'Kunde Nord GmbH', 'nord@kunde.test'], [9002, 'Kunde Süd AG', 'sued@kunde.test'], [9003, 'Gesperrt KG', 'gesperrt@kunde.test']] as [$id, $name, $address]) {
	$row('contact', ['id' => $id, 'contactid' => $id, 'catid' => 0, 'name1' => $name, 'name2' => '', 'clientid' => 5, 'deleted' => 0]);
	$row('email', ['module' => 'contacts', 'controller' => 'contact', 'parentid' => $id, 'email' => $address, 'password' => 'fixture', 'clientid' => 5, 'deleted' => 0]);
}
$row('contact', ['id' => 9701, 'contactid' => 9701, 'catid' => 0, 'name1' => 'Fremdkunde Nord', 'name2' => '', 'clientid' => 7, 'deleted' => 0]);
$row('email', ['module' => 'contacts', 'controller' => 'contact', 'parentid' => 9701, 'email' => 'nord@fremd.test', 'password' => 'fixture', 'clientid' => 7, 'deleted' => 0]);
// "Team" (shared, IMAP account compose with a Sent folder, own SMTP account) and "Info" (shared, tenant account).
imapControl(['op' => 'folders', 'mailbox' => 'compose', 'folders' => [['name' => 'INBOX'], ['name' => 'Sent', 'attributes' => ['\\Sent']], ['name' => 'Archiv']]]);
$db->insert('mailbox', ['clientid' => 5, 'name' => 'Team', 'address' => 'team@mail.test', 'created' => $now, 'type' => 'shared', 'imaphost' => 'mail.test', 'imapport' => $fixture['ports']['main'], 'imapsecurity' => 'tls',
	'imapuser' => $fixture['accounts']['compose']['user'], 'credentialsource' => 'imap', 'syncenabled' => 1]);
$team = (int)$db->lastInsertId();
$db->update('mailbox', DEEC_Mail_Credentials::encrypt($db, 5, $team, $fixture['accounts']['compose']['password']), ['id = ?' => $team]);
$teamRow = $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$team]);
$db->update('mailbox', ['authfingerprint' => Mail_Service_Account::fingerprint($teamRow, 'imap', Mail_Service_Account::own($teamRow))], ['id = ?' => $team]);
$db->insert('mailbox', ['clientid' => 5, 'name' => 'Info', 'address' => 'info@firma.test', 'created' => $now, 'type' => 'shared']);
$info = (int)$db->lastInsertId();
$db->insert('mailbox', ['clientid' => 6, 'name' => 'Kind', 'address' => 'info@kind.test', 'created' => $now, 'type' => 'shared']);
$childBox = (int)$db->lastInsertId();
$admin = static function (): Mail_Service_Mailbox { mailActor(501, 5, 1); return new Mail_Service_Mailbox(); };
$compose = static function (int $user, int $client = 5): Mail_Service_Compose { mailActor($user, $client, $user === 501 ? 1 : 0); return new Mail_Service_Compose(); };
$sender = static fn(int $user, int $client = 5) => new Mail_Service_Send($compose($user, $client));
$log = static fn(int $box, int $user) => $db->fetchCol('SELECT action FROM mailboxlog WHERE mailboxid = ? AND userid = ? ORDER BY id', [$box, $user]);
$right = static fn(int $box, int $user) => $db->fetchRow('SELECT canwork, cansend FROM mailboxuser WHERE mailboxid = ? AND userid = ?', [$box, $user]) ?: null;
$received = static function (): array { return array_map(static fn(array $message) => ['raw' => base64_decode($message['data'])] + $message, smtpControl(['op' => 'state'])['messages']); };
$problems = static fn(array $identities) => array_column($identities, 'problem', 'key');

// --- E3-03: members, the separate send permission and its log ---
$admin()->member($team, 503, true, false, true, true);
$admin()->member($team, 504, true, false);
$admin()->member($team, 507, true, false, true);
check($right($team, 503) == ['canwork' => 1, 'cansend' => 1] && $log($team, 503) === ['member_added', 'member_work_granted', 'member_send_granted'], 'Explicit send permission on addition, logged');
check($right($team, 504)['cansend'] == 0 && $right($team, 507)['cansend'] == 0, 'New members never send by default (old forms without the field)');
$admin()->member($team, 504, true, false, true, true);
$admin()->permission($team, 504, true);
$admin()->permission($team, 504, false);
check($right($team, 504)['cansend'] == 0 && !in_array('member_send_granted', $log($team, 504), true), 'Repeated addition and edit permission changes never grant sending');
$admin()->sending($team, 507, true, false);
$admin()->sending($team, 507, true, false);
check($right($team, 507)['cansend'] == 1 && array_count_values($log($team, 507))['member_send_granted'] === 1, 'Granted once, repeated grants not logged');
$admin()->sending($team, 507, false, false);
check($right($team, 507)['cansend'] == 0 && in_array('member_send_revoked', $log($team, 507), true) && $right($team, 507)['canwork'] == 1, 'Revoked independently of working together');
$admin()->sending($team, 507, true, false);
check(fails(fn() => $admin()->sending($team, 505, true, false)) === 'MAIL_MEMBER_INVALID', 'Non-members get no send permission');
check(fails(fn() => $admin()->sending($team, 701, true, false)) === 'MAIL_MEMBER_INVALID', 'Foreign users get no send permission');
$admin()->member($team, 501, true, true);
check(fails(fn() => $admin()->sending($team, 501, true, false)) === 'MAIL_MEMBER_SEND_SELF_CONFIRM' && $right($team, 501)['cansend'] == 0, 'Self grant needs the confirmation');
$admin()->sending($team, 501, true, true);
check($log($team, 501) === ['member_self_added', 'member_send_self'], 'Self grant logged as such: ' . json_encode($log($team, 501)));
$admin()->member($team, 501, false, false);
$admin()->member($team, 501, true, true);
check($right($team, 501)['cansend'] == 0, 'Removal ends the send permission; a new membership starts without it');
$admin()->member($info, 503, true, false, false, true);
check(fails(fn() => (function () use ($team) { mailActor(503, 5); (new Mail_Service_Mailbox())->sending($team, 503, true, true); })()) !== 'none', 'Members cannot grant themselves');

// --- E3-04: the sender of a shared mailbox, tested before it is stored, bound to its endpoint ---
$teamSender = ['sendmode' => 'own', 'sendaddress' => 'team@mail.test', 'sendername' => 'Team Firma', 'sendsignature' => '<p>Ihr Team</p><script>x()</script>', 'smtphost' => 'mail.test', 'smtpport' => $smtpFixture['port'],
	'smtpsecure' => 'ssl', 'smtpuser' => $smtpFixture['accounts']['team']['user']];
smtpControl(['op' => 'reset']);
check(fails(fn() => $admin()->saveSender($team, $teamSender + ['smtppass' => 'wrong'], '127.0.0.1')) === 'MAIL_SENDER_TEST_FAILED' && $db->fetchOne('SELECT sendmode FROM mailbox WHERE id = ?', [$team]) === null, 'Failed login stores nothing');
$admin()->saveSender($team, $teamSender + ['smtppass' => $smtpFixture['accounts']['team']['password']], '127.0.0.1');
$state = smtpControl(['op' => 'state']);
check($state['logins'] === 1 && !$state['messages'] && !preg_grep('/^(MAIL|RCPT|DATA)/', $state['log']), 'Connection test logs in without sending: ' . json_encode($state['log']));
$stored = $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$team]);
check(str_starts_with((string)$stored['smtpcredential'], 'v2:') && !str_contains(json_encode($stored), $smtpFixture['accounts']['team']['password']) && $stored['sendsignature'] === '<p>Ihr Team</p>', 'Password only encrypted, signature sanitized');
check(!array_intersect_key($admin()->find($team), ['smtpcredential' => 1, 'sendbinding' => 1, 'credential' => 1]), 'Mailbox views never carry secrets');
check(fails(fn() => $admin()->saveSender($info, ['sendmode' => 'own', 'sendaddress' => 'team@mail.test'] + $teamSender, '127.0.0.1')) === 'MAIL_SENDER_ADDRESS_FOREIGN', 'Address of another mailbox refused');
$admin()->saveSender($info, ['sendmode' => 'client', 'sendaddress' => 'info@firma.test', 'sendername' => 'Info'], '127.0.0.1');
check($db->fetchOne('SELECT sendbinding FROM mailbox WHERE id = ?', [$info]) !== null && in_array('sender_client', $db->fetchCol('SELECT action FROM mailboxlog WHERE mailboxid = ?', [$info]), true), 'Tenant account approved and logged');
check(fails(fn() => (function () use ($team) { mailActor(503, 5); (new Mail_Service_Mailbox())->saveSender($team, ['sendmode' => ''], '127.0.0.1'); })()) !== 'none', 'Only administrators configure senders');

// --- E3-01 and E3-02: who may write with which sender ---
check($problems($compose(502)->identities()) === ['user' => null] && $compose(502)->available() && (mailActor(502, 5) || true) && DEEC_Mail_Access::visible(new DEEC_Permission(Zend_Registry::get('User'))), 'Personal sender without IMAP, with navigation');
check($problems($compose(505)->identities()) === ['user' => 'permission'] && !$compose(505)->available() && (mailActor(505, 5) || true) && !DEEC_Mail_Access::visible(new DEEC_Permission(Zend_Registry::get('User'))), 'SMTP alone without the send permission gives no access');
check(fails(fn() => $compose(505)->prefill('new', null)) === 'MAIL_COMPOSE_DENIED/403', 'No editor without a usable sender');
check($problems($compose(503)->identities()) === ['user' => 'missing', 'mailbox:' . $info => null, 'mailbox:' . $team => null], 'Member sends as Info and Team: ' . json_encode($problems($compose(503)->identities())));
check($problems($compose(504)->identities()) === ['user' => 'permission'], 'Read-only member writes nothing');
check($problems($compose(506)->identities())['user'] === 'conflict', 'Shared address in a profile is a conflict, not a way around the send permission');
check($compose(506)->personal()['conflict'] === 'Team' && in_array('Compose 506', $admin()->sender($team)['conflicts'], true), 'Conflict shown to user and administrator');
check(fails(fn() => new Mail_Service_Compose()) === 'none' && fails(fn() => (function () { mailActor(503, 6); return new Mail_Service_Compose(); })()) === 'MAIL_DENIED/403', 'No E3 rights in another tenant');
$teamIdentity = array_values(array_filter($compose(503)->identities(), fn($identity) => $identity['key'] === 'mailbox:' . $team))[0];
check($teamIdentity['address'] === 'team@mail.test' && $teamIdentity['name'] === 'Team Firma', 'Sender of Team as configured');

// Contacts suggestions: only visible contacts, only with the contacts permission, never another tenant.
check(array_column($compose(503)->contacts('nord'), 'address') === ['nord@kunde.test'] && $compose(505)->contacts('nord') === [] && $compose(503)->contacts('n') === [], 'Recipient search in visible contacts only');

// --- Messages of Team for answers ---
$n = 0;
$message = static function (int $mailbox, array $values) use ($db, $now, &$n): int {
	$n++;
	$db->insert('mailmessage', $values + ['clientid' => 5, 'mailboxid' => $mailbox, 'sourcekey' => hash('sha256', 'compose' . $n), 'source' => 'import', 'folder' => 'INBOX', 'subject' => 'Nachricht ' . $n,
		'fromname' => '', 'fromaddress' => 'nord@kunde.test', 'recipients' => json_encode([['name' => '', 'address' => 'team@mail.test']]), 'cc' => null, 'replyto' => null, 'bodytext' => 'Text ' . $n, 'searchtext' => 'Text ' . $n,
		'receivedutc' => gmdate('Y-m-d H:i:s', strtotime('2026-12-10 10:00:00 UTC') + $n * 60), 'parsestatus' => 'complete', 'rawpath' => 'files/mail/compose/' . $n, 'rawsize' => 1, 'rawsha256' => str_repeat('e', 64), 'created' => $now]);
	return (int)$db->lastInsertId();
};
$addr = static fn(string ...$list) => json_encode(array_map(fn($address) => ['name' => '', 'address' => $address], $list));
$question = $message($team, ['subject' => 'AW: Re:  Anfrage Kühlung', 'fromname' => 'Nord', 'fromaddress' => 'nord@kunde.test', 'replyto' => $addr('einkauf@kunde.test'), 'cc' => $addr('sued@kunde.test', 'team@mail.test', 'user503@firma.test'),
	'recipients' => $addr('team@mail.test', 'info@firma.test'), 'messageid' => 'q1@kunde.test', 'inreplyto' => 'q0@kunde.test', 'threadreferences' => 'q0@kunde.test', 'bodytext' => "Bitte {name} ersetzen?\n<script>x</script>",
	'bodyhtml' => '<p>Bitte {name} ersetzen?</p><img src="http://127.0.0.1:9/track.gif"><script>fetch("/xss")</script>']);
$ownSent = $message($team, ['subject' => 'Angebot', 'fromaddress' => 'team@mail.test', 'folder' => null, 'recipients' => $addr('sued@kunde.test'), 'messageid' => 'own1@mail.test']);
$pdf = "%PDF-1.4\n% forwarded\n%%EOF\n";
$withFile = (int)(new Mail_Service_Import($db, 0))->import(5, $team, "From: Nord <nord@kunde.test>\r\nTo: team@mail.test\r\nSubject: Unterlagen\r\nMessage-ID: <file1@kunde.test>\r\nDate: Tue, 01 Dec 2026 10:00:00 +0000\r\n"
	. "MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"b1\"\r\n\r\n--b1\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nAnbei.\r\n--b1\r\nContent-Type: application/pdf; name=\"Unterlagen.pdf\"\r\n"
	. "Content-Disposition: attachment; filename=\"Unterlagen.pdf\"\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($pdf)) . "--b1\r\nContent-Type: text/html\r\nContent-Disposition: attachment; filename=\"roh.html\"\r\n\r\n<b>x</b>\r\n--b1--\r\n")['id'];

// --- E3-05: prefill of answers and forwards ---
$reply = $compose(503)->prefill('reply', $question);
check($reply['recipients'] === 'einkauf@kunde.test' && $reply['cc'] === '' && $reply['identity'] === 'mailbox:' . $team, 'Reply-To before From, sender of the message mailbox');
check(substr_count($reply['subject'], ':') === 1 && str_starts_with($reply['subject'], 'Re: Anfrage Kühlung'), 'Exactly one prefix: ' . $reply['subject']);
check(substr_count($reply['body'], 'dw-signature') === 1 && str_contains($reply['body'], 'Ihr Team') && str_contains($reply['body'], 'Bitte {name} ersetzen?') && !preg_match('/track\.gif|<script|fetch/', $reply['body']), 'Signature once, quote sanitized and untouched');
$all = $compose(503)->prefill('replyall', $question);
check($all['recipients'] === 'einkauf@kunde.test' && $all['cc'] === 'sued@kunde.test', 'Reply all without own addresses, aliases (Info, Team, the user\'s address) and duplicates: ' . $all['cc']);
$other = $compose(507)->prefill('replyall', $question);
check($other['cc'] === 'info@firma.test, sued@kunde.test, user503@firma.test', 'Addresses the user cannot send as stay recipients: ' . json_encode([$other['recipients'], $other['cc']]));
check($compose(503)->prefill('reply', $ownSent)['recipients'] === 'sued@kunde.test', 'Own sent message answered to the partner');
$forward = $compose(503)->prefill('forward', $withFile);
check($forward['recipients'] === '' && $forward['cc'] === '' && str_starts_with($forward['subject'], 'Fwd: Unterlagen') && count($compose(503)->forwardable($compose(503)->source($withFile))) === 1, 'Forward with empty recipients and verified parts');
check(fails(fn() => $compose(504)->prefill('reply', $question)) === 'MAIL_COMPOSE_DENIED/403' && fails(fn() => $compose(502)->prefill('reply', $question)) !== 'none', 'Readers and non-members cannot answer');
[$inReplyTo, $references] = Mail_Service_Send::references($compose(503)->source($question));
check($inReplyTo === 'q1@kunde.test' && $references === ['q0@kunde.test', 'q1@kunde.test'], 'Conversation headers from stored IDs');
$long = ['messageid' => 'last@x.test', 'threadreferences' => implode(' ', array_map(fn($i) => str_repeat('r', 60) . $i . '@x.test', range(1, 40))), 'inreplyto' => null];
[, $chain] = Mail_Service_Send::references($long);
check(strlen('<' . implode('> <', $chain) . '>') <= Mail_Service_Compose::MAX_REFERENCES && $chain[0] === str_repeat('r', 60) . '1@x.test' && end($chain) === 'last@x.test', 'Long chain bounded, first and newest kept');
check(Mail_Service_Send::references(['messageid' => "bad\r\nBcc: x@y.test", 'threadreferences' => '', 'inreplyto' => null]) === [null, []], 'Injected IDs are never used');
check(Mail_Service_Compose::addresses("Nord <nord@kunde.test>; x@BÜCHER.test\nnot an address, y@kunde.test\r\nBcc: z@z.test")[1] === ['not an address', 'Bcc: z@z.test'], 'Invalid addresses reported, not dropped');

// A message imported before the parser read multipart/related; type="text/html" correctly: its HTML was stored as the
// whole related part (boundaries, part headers, encoded content) and its regular attachment at the first position. It is
// shown, quoted and forwarded from its verified original, its stored values stay as they are; without the original the
// text alternative is quoted.
$png = "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGNgZGQEAAAKAARnd4kv\r\nAAAAAElFTkSuQmCC";
$legacyRaw = "From: Nord <nord@kunde.test>\r\nTo: team@mail.test\r\nSubject: Mit Logo\r\nMessage-ID: <logo1@kunde.test>\r\nDate: Tue, 01 Dec 2026 11:00:00 +0000\r\nMIME-Version: 1.0\r\n"
	. "Content-Type: multipart/mixed; boundary=\"m1\"\r\n\r\n--m1\r\nContent-Type: multipart/alternative; boundary=\"b1=_demo\"\r\n\r\n--b1=_demo\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nTextalternative\r\n"
	. "--b1=_demo\r\nContent-Type: multipart/related;\r\n boundary=\"b2=_demo\";\r\n type=\"text/html\"\r\n\r\n--b2=_demo\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
	. base64_encode('<p>Testantwort</p><img src="cid:test-logo" alt="Logo">') . "\r\n--b2=_demo\r\nContent-Type: image/png; name=\"logo.png\"\r\nContent-ID: <test-logo>\r\nContent-Disposition: inline; filename=\"logo.png\"\r\n"
	. "Content-Transfer-Encoding: base64\r\n\r\n$png\r\n--b2=_demo--\r\n--b1=_demo--\r\n--m1\r\nContent-Type: application/pdf; name=\"Plan.pdf\"\r\nContent-Disposition: attachment; filename=\"Plan.pdf\"\r\n"
	. "Content-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($pdf)) . "--m1--\r\n";
$legacy = (int)(new Mail_Service_Import($db, 0))->import(5, $team, $legacyRaw)['id'];
Zend_Mime_Decode::splitMessage($legacyRaw, $legacyHeaders, $legacyBody);
$brokenHtml = Zend_Mime_Decode::splitMessageStruct(Zend_Mime_Decode::splitMessageStruct($legacyBody, 'm1')[0]['body'], 'b1=_demo')[1]['body'];
$db->update('mailmessage', ['bodyhtml' => $brokenHtml, 'attachmentcount' => 1, 'parseissues' => null], ['id = ?' => $legacy]);
$db->delete('mailattachment', ['mailmessageid = ?' => $legacy]);
$db->insert('mailattachment', ['clientid' => 5, 'mailmessageid' => $legacy, 'ordering' => 1, 'filename' => 'Plan.pdf', 'contenttype' => 'application/pdf', 'disposition' => 'attachment', 'size' => strlen($pdf), 'sha256' => hash('sha256', $pdf)]);
$legacyFile = (int)$db->lastInsertId();
$stored = $db->fetchRow('SELECT * FROM mailmessage WHERE id = ?', [$legacy]);
$mime = static fn(string $text) => (bool)preg_match('/b2=_demo|Content-(Type|Transfer-Encoding|ID):|iVBORw0KGgo|PHA\+VGVzdGFudHdvcnQ/i', $text);
check(str_contains($brokenHtml, 'Content-Type: image/png') && $compose(503)->source($legacy)['bodyhtml'] === '<p>Testantwort</p><img src="cid:test-logo" alt="Logo">', 'Stored broken HTML read again from the verified original');
$legacyReply = $compose(503)->prefill('replyall', $legacy);
$legacyForward = $compose(503)->prefill('forward', $legacy);
check(str_contains($legacyReply['body'], 'Testantwort') && !$mime($legacyReply['body']) && str_contains($legacyForward['body'], 'Testantwort') && !$mime($legacyForward['body']), 'Reply all and forward quote the HTML, never MIME');
mailActor(503, 5);
check((new Mail_Model_Inbox($db))->attachment($legacyFile)['content'] === $pdf && array_column($compose(503)->forwardable($compose(503)->source($legacy)), 'filename') === ['Plan.pdf']
	&& (new Mail_Model_Inbox($db))->unverifiedAttachments((new Mail_Model_Inbox($db))->message($legacy)) === [], 'Its attachment, stored at another position, is still delivered and forwarded with verified bytes');
$db->update('mailmessage', ['rawsha256' => str_repeat('f', 64)], ['id = ?' => $legacy]);
$withoutOriginal = $compose(503)->prefill('reply', $legacy);
check($compose(503)->source($legacy)['bodyhtml'] === null && str_contains($withoutOriginal['body'], 'Textalternative') && !$mime($withoutOriginal['body']), 'Without a readable original the text alternative is quoted');
$db->update('mailmessage', ['rawsha256' => $stored['rawsha256']], ['id = ?' => $legacy]);
check($db->fetchRow('SELECT * FROM mailmessage WHERE id = ?', [$legacy]) == $stored && (int)$db->fetchOne('SELECT COUNT(*) FROM mailattachment WHERE mailmessageid = ?', [$legacy]) === 1, 'Stored values unchanged');
$db->delete('mailattachment', ['mailmessageid = ?' => $legacy]);
$db->delete('mailmessage', ['id = ?' => $legacy]);

// A reply sent as Team over the synthetic server: the received bytes.
smtpControl(['op' => 'reset']);
$c = $compose(503);
$draft = $c->save(0, 0, ['kind' => 'reply', 'sourceid' => $question, 'identity' => 'mailbox:' . $team, 'targets' => ['contact:9001']] + $reply);
$draft = $c->save($draft['id'], $draft['revision'], ['bcc' => 'geheim@kunde.test, EINKAUF@kunde.test', 'cc' => 'sued@kunde.test', 'targets' => ['contact:9001']] + $reply);
$result = $sender(503)->send($draft['id'], $draft['revision']);
$messages = $received();
check($result['state'] === 'accepted' && count($messages) === 1, 'Accepted once: ' . json_encode([$result['state'], $result['error']]));
$raw = $messages[0]['raw'];
check(str_contains($raw, "Message-ID: <" . $result['messageid'] . ">") && str_contains($raw, 'In-Reply-To: <q1@kunde.test>') && str_contains($raw, 'References: <q0@kunde.test> <q1@kunde.test>'), 'Own Message-ID and conversation headers');
check(!preg_match('/^(Bcc|X-DEWAWI|X-Mailer):/mi', $raw) && !str_contains($raw, 'geheim@kunde.test') && preg_match('/^From: Team Firma <team@mail.test>/m', $raw), 'No Bcc, internal ID or mailer header in the message');
check($messages[0]['to'] === ['einkauf@kunde.test', 'sued@kunde.test', 'geheim@kunde.test'] && $messages[0]['from'] === 'team@mail.test', 'Envelope: every address once, the Bcc only there: ' . json_encode($messages[0]['to']));
check(str_contains($raw, 'multipart/alternative') && str_contains($raw, 'text/plain'), 'Text alternative');
$stored = Mail_Model_Database::read($db->fetchOne('SELECT rawpath FROM mailsend WHERE id = ?', [$result['id']]), (int)$db->fetchOne('SELECT rawsize FROM mailsend WHERE id = ?', [$result['id']]), $db->fetchOne('SELECT rawsha256 FROM mailsend WHERE id = ?', [$result['id']]));
check($stored === $raw && hash('sha256', $stored) === $messages[0]['sha256'], 'Stored message is byte for byte the transmitted one');
$email = $db->fetchRow('SELECT * FROM emailmessage WHERE id = ?', [$result['emailmessageid']]);
check($email['module'] === 'mail' && $email['purpose'] === 'correspondence' && $email['response'] === 'sent' && (int)$email['senderclientid'] === 5 && $email['bcc'] === 'geheim@kunde.test', 'Message stored with E3 context: ' . json_encode(array_intersect_key($email, ['module' => 1, 'purpose' => 1, 'response' => 1, 'bcc' => 1])));
check($c->draft($draft['id'])['state'] === 'sent' && fails(fn() => $c->save($draft['id'], $draft['revision'], $reply)) === 'MAIL_DRAFT_CLOSED/410', 'Sent draft closed for good');
check(Mail_Service_Send::replies($db, 5, $question)[0]['state'] === 'accepted', 'Reply fact for all readers');
check(fails(fn() => $sender(504)->status($result['id'])) === 'MAIL_NOT_FOUND/404' && fails(fn() => $sender(507)->status($result['id'])) === 'MAIL_NOT_FOUND/404', 'Only the author sees the attempt');

// --- E3-09: the same revision again, parallel requests ---
check($sender(503)->send($draft['id'], $draft['revision'])['id'] === $result['id'] && count($received()) === 1, 'Repeated request returns the known attempt, nothing sent again');
smtpControl(['op' => 'reset']);
$c = $compose(503);
$draft = $c->save(0, 0, ['kind' => 'new', 'identity' => 'mailbox:' . $team, 'recipients' => 'nord@kunde.test', 'subject' => 'Parallel', 'body' => '<p>Einmal</p>']);
$start = microtime(true) + 1.5;
$processes = [];
for ($i = 0; $i < 5; $i++) $processes[] = proc_open([PHP_BINARY, __FILE__, 'race', (string)$start, '503', (string)$draft['id'], (string)$draft['revision']], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
$outputs = [];
foreach ($processes as $i => $process) { $outputs[] = trim(stream_get_contents($pipes[$i][1]) . stream_get_contents($pipes[$i][2])); proc_close($process); }
check(count(array_unique($outputs)) === 1 && ctype_digit($outputs[0]) && count($received()) === 1 && (int)$db->fetchOne('SELECT COUNT(*) FROM mailsend WHERE draftid = ?', [$draft['id']]) === 1, 'Five parallel requests, one handoff: ' . json_encode($outputs));

// --- E3-09: the first send before any save, named by the editor's token: one draft and at most one handoff per release ---
$form = ['kind' => 'new', 'identity' => 'mailbox:' . $team, 'recipients' => 'nord@kunde.test', 'subject' => 'Sofort', 'body' => '<p>Sofort gesendet</p>'];
$drafts = static fn(string $token) => $db->fetchAll('SELECT id, revision, state, subject FROM maildraft WHERE clientid = 5 AND token = ?', [$token]);
$claim = static function (int $user, string $token, array $input, int $count) use ($compose): array {
	$start = microtime(true) + 1.5;
	$processes = $pipes = $outputs = [];
	for ($i = 0; $i < $count; $i++) $processes[] = proc_open([PHP_BINARY, __FILE__, 'claim', (string)$start, (string)$user, $token, json_encode($input)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
	foreach ($processes as $i => $process) { $outputs[] = trim(stream_get_contents($pipes[$i][1]) . stream_get_contents($pipes[$i][2])); proc_close($process); }
	return $outputs;
};
check(fails(fn() => $compose(503)->claim('nicht-hex', $form)) === 'MAIL_NOT_FOUND/404' && fails(fn() => $compose(503)->claim(str_repeat('A', 32), $form)) === 'MAIL_NOT_FOUND/404', 'Only a well-formed token names a message');
foreach ([2, 5] as $count) {
	smtpControl(['op' => 'reset']);
	$token = Mail_Service_Compose::token();
	$outputs = $claim(503, $token, ['subject' => "Sofort $count"] + $form, $count);
	$rows = $drafts($token);
	check(count(array_unique($outputs)) === 1 && ctype_digit($outputs[0]) && count($rows) === 1 && $rows[0]['state'] === 'sent' && count($received()) === 1
		&& (int)$db->fetchOne('SELECT COUNT(*) FROM mailsend WHERE draftid = ?', [$rows[0]['id']]) === 1, "$count parallel first sends: one draft, one attempt, one handoff: " . json_encode($outputs));
	$repeat = $compose(503)->claim($token, ['subject' => "Sofort $count"] + $form);
	$changed = $compose(503)->claim($token, ['subject' => "Sofort $count geändert"] + $form);
	check($repeat === ['id' => (int)$rows[0]['id'], 'revision' => 1, 'state' => 'closed'] && $changed['state'] === 'copy' && $changed['id'] !== (int)$rows[0]['id']
		&& $c->draft($changed['id'])['token'] === null && $c->draft($changed['id'])['subject'] === "Sofort $count geändert" && $c->draft($changed['id'])['state'] === 'open' && count($received()) === 1,
		'The same release again leads to the known attempt; a different state under it becomes a new, unsent draft: ' . json_encode([$repeat, $changed, $rows]));
}
// An autosave of the editor between two first sends: never a deadlock (the draft is locked in the order every change takes).
$unexpected = [];
for ($round = 0; $round < 40; $round++) {
	$token = Mail_Service_Compose::token();
	$start = microtime(true) + 0.5;
	$processes = $pipes = $outputs = [];
	foreach (['autosave', 'claim', 'claim'] as $i => $mode) $processes[] = proc_open([PHP_BINARY, __FILE__, $mode, (string)$start, '503', $token, json_encode(['subject' => "Autosave $round", 'body' => $mode === 'autosave' ? '<p>Autosave</p>' : $form['body']] + $form)],
		[1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
	foreach ($processes as $i => $process) { $outputs[] = trim(stream_get_contents($pipes[$i][1]) . stream_get_contents($pipes[$i][2])); proc_close($process); }
	// Without the controller's repetition a request may find its revision changed (409) or the message sent (410, closed).
	foreach ($outputs as $output) if (!preg_match('/^(saved:\w+|\d+|RuntimeException:MAIL_DRAFT_(CLOSED|CONFLICT))$/D', $output)) $unexpected[] = $output;
	$rows = $drafts($token);
	if (count($rows) !== 1 || (int)$db->fetchOne('SELECT COUNT(*) FROM mailsend WHERE draftid = ?', [$rows[0]['id']]) > 1) $unexpected[] = 'round ' . $round . ': ' . json_encode($rows);
}
check($unexpected === [], 'Autosave between two first sends, 40 rounds: one draft, at most one attempt, no other failure: ' . json_encode(array_slice(array_unique($unexpected), 0, 3)));
// A first send that finds the draft open while a parallel one sends it is led to that attempt as well, never closed (410).
$unexpected = [];
for ($round = 0; $round < 30; $round++) {
	smtpControl(['op' => 'reset']);
	$token = Mail_Service_Compose::token();
	$start = microtime(true) + 0.5;
	$processes = $pipes = $outputs = [];
	for ($i = 0; $i < 4; $i++) $processes[] = proc_open([PHP_BINARY, __FILE__, 'claim', (string)$start, '503', $token, json_encode(['subject' => "Parallel $round"] + $form)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
	foreach ($processes as $i => $process) { $outputs[] = trim(stream_get_contents($pipes[$i][1]) . stream_get_contents($pipes[$i][2])); proc_close($process); }
	$rows = $drafts($token);
	if (count(array_unique($outputs)) !== 1 || !ctype_digit($outputs[0]) || count($rows) !== 1 || count($received()) !== 1) $unexpected[] = json_encode($outputs);
}
check($unexpected === [], 'Parallel first sends, 30 rounds: always the one attempt: ' . json_encode(array_slice(array_unique($unexpected), 0, 3)));
// Continuing before the id is known: the latest state counts (sender, recipients, text); another message's input never
// lands in it; another author's token is a different message.
$token = Mail_Service_Compose::token();
$first = $compose(503)->claim($token, $form);
$next = $compose(503)->claim($token, ['recipients' => 'sued@kunde.test', 'identity' => 'mailbox:' . $info, 'body' => '<p>Neu</p>'] + $form);
$stored = $c->draft($first['id']);
check($first['state'] === null && $next === ['id' => $first['id'], 'revision' => 2, 'state' => null] && $stored['recipients'] === 'sued@kunde.test' && (int)$stored['mailboxid'] === $info && $stored['body'] === '<p>Neu</p>', 'The latest state of the editor counts');
$other = $compose(503)->claim($token, ['kind' => 'reply', 'sourceid' => $question] + $form);
$foreign = $compose(507)->claim($token, $form);
check($other['state'] === 'copy' && $other['id'] !== $first['id'] && $foreign['state'] === null && $foreign['id'] !== $first['id'] && (int)$db->fetchOne('SELECT userid FROM maildraft WHERE id = ?', [$foreign['id']]) === 507
	&& $c->draft($first['id'])['body'] === '<p>Neu</p>', 'Input of another message or author never changes the draft');
// Two messages begun separately with the same content are two messages: two handoffs.
smtpControl(['op' => 'reset']);
$outputs = [$claim(503, Mail_Service_Compose::token(), ['subject' => 'Zweimal'] + $form, 1)[0], $claim(503, Mail_Service_Compose::token(), ['subject' => 'Zweimal'] + $form, 1)[0]];
check(ctype_digit($outputs[0]) && ctype_digit($outputs[1]) && $outputs[0] !== $outputs[1] && count($received()) === 2, 'Two separately begun identical messages: two handoffs');
// An autosave of the same editor overlapping with the send: the later state is sent, an older one never.
smtpControl(['op' => 'reset']);
$token = Mail_Service_Compose::token();
$draft = $compose(503)->claim($token, ['subject' => 'Autosave'] + $form);
$late = $compose(503)->claim($token, ['subject' => 'Autosave', 'body' => '<p>Älterer Stand</p>'] + $form);
$result = $sender(503)->send($late['id'], $late['revision']);
check($late === ['id' => $draft['id'], 'revision' => 2, 'state' => null] && $result['state'] === 'accepted' && str_contains((string)$db->fetchOne('SELECT body FROM emailmessage WHERE id = ?', [$result['emailmessageid']]), 'Älterer Stand') && count($received()) === 1, 'The revision holding the sent state is the one sent');

// Outcomes: rejected, partial, connection lost after the content, not reachable, stale attempts.
$attempt = static function (string $recipients, array $behaviour, string $subject) use ($compose, $sender, $team): array {
	smtpControl(['op' => 'configure', 'behaviour' => $behaviour]);
	$c = $compose(503);
	$draft = $c->save(0, 0, ['kind' => 'new', 'identity' => 'mailbox:' . $team, 'recipients' => $recipients, 'subject' => $subject, 'body' => '<p>' . $subject . '</p>']);
	$result = $sender(503)->send($draft['id'], $draft['revision']);
	smtpControl(['op' => 'configure', 'behaviour' => []]);
	return [$result, $c->draft($draft['id'])];
};
smtpControl(['op' => 'reset']);
[$result, $after] = $attempt('weg@kunde.test', ['reject' => ['weg@kunde.test']], 'Abgelehnt');
check($result['state'] === 'rejected' && $result['rejected'] === ['weg@kunde.test'] && $after['state'] === 'open' && (int)$after['revision'] === 2 && !$received(), 'All recipients refused: nothing sent, draft editable again');
[$result, $after] = $attempt('nord@kunde.test, weg@kunde.test', ['reject' => ['weg@kunde.test']], 'Teilweise');
check($result['state'] === 'partial' && $result['rejected'] === ['weg@kunde.test'] && $after['state'] === 'sent' && count($received()) === 1, 'Partial acceptance with the refused address');
$again = $sender(503)->again($result['id']);
check($compose(503)->draft($again)['recipients'] === 'weg@kunde.test' && $compose(503)->draft($again)['state'] === 'open', 'Deliberate retry only for the refused address');
// With an uploaded attachment: the retry carries it, the accepted part is not sent again.
$c = $compose(503);
$withPdf = $c->save(0, 0, ['kind' => 'new', 'identity' => 'mailbox:' . $team, 'recipients' => 'nord@kunde.test, weg@kunde.test', 'subject' => 'Teilweise mit Anlage', 'body' => '<p>Anlage</p>']);
$tmp = tempnam(sys_get_temp_dir(), 'e3');
file_put_contents($tmp, "%PDF-1.4\n% partial\n%%EOF\n");
$withPdf = $c->upload($withPdf['id'], $withPdf['revision'], 'Anlage.pdf', $tmp);
smtpControl(['op' => 'configure', 'behaviour' => ['reject' => ['weg@kunde.test']]]);
$partial = $sender(503)->send($withPdf['id'], $withPdf['revision']);
smtpControl(['op' => 'configure', 'behaviour' => []]);
$retry = $compose(503)->draft($sender(503)->again($partial['id']));
check($partial['state'] === 'partial' && $retry['recipients'] === 'weg@kunde.test' && array_column($retry['files'], 'filename') === ['Anlage.pdf'], 'Retry for the refused address keeps the uploaded attachment');
// E3-08: refused Cc and Bcc addresses go back into their own field; a Bcc address is never shown to anybody else, a
// retry to Bcc only works, accepted recipients get nothing again; an address of unclear field goes back as Bcc.
$quick = static function (array $values) use ($compose, $sender, $team): array {
	$draft = $compose(503)->save(0, 0, ['kind' => 'new', 'identity' => 'mailbox:' . $team, 'body' => '<p>Bcc bleibt privat</p>'] + $values);
	return $sender(503)->send($draft['id'], $draft['revision']);
};
smtpControl(['op' => 'reset']);
smtpControl(['op' => 'configure', 'behaviour' => ['reject' => ['weg-an@kunde.test', 'weg-cc@kunde.test', 'weg-bcc@kunde.test']]]);
$mixed = $quick(['recipients' => 'nord@kunde.test, Weg-An@kunde.test', 'cc' => 'sued@kunde.test, weg-cc@kunde.test', 'bcc' => 'chef@kunde.test, weg-bcc@kunde.test', 'subject' => 'Gemischt abgelehnt']);
smtpControl(['op' => 'configure', 'behaviour' => []]);
$retry = $compose(503)->draft($sender(503)->again($mixed['id']));
check($mixed['state'] === 'partial' && $mixed['rejected'] === ['weg-an@kunde.test', 'weg-cc@kunde.test', 'weg-bcc@kunde.test'] && count($received()) === 1
	&& [$retry['recipients'], $retry['cc'], $retry['bcc']] === ['weg-an@kunde.test', 'weg-cc@kunde.test', 'weg-bcc@kunde.test'], 'Retry draft keeps each refused address in its field: ' . json_encode([$retry['recipients'], $retry['cc'], $retry['bcc']]));
smtpControl(['op' => 'reset']);
$second = $sender(503)->send($retry['id'], (int)$retry['revision']);
$messages = $received();
$raw = $messages[0]['raw'] ?? '';
check($second['state'] === 'accepted' && count($messages) === 1 && $messages[0]['to'] === ['weg-an@kunde.test', 'weg-cc@kunde.test', 'weg-bcc@kunde.test']
	&& preg_match('/^To: weg-an@kunde.test\r?$/m', $raw) && preg_match('/^Cc: weg-cc@kunde.test\r?$/m', $raw) && !str_contains($raw, 'weg-bcc') && !preg_match('/^Bcc:/mi', $raw)
	&& !preg_match('/nord@|sued@|chef@/', implode(',', $messages[0]['to'])), 'Second handoff only to the refused addresses, the Bcc only in the envelope: ' . json_encode($messages[0]['to'] ?? null));
$stored = Mail_Model_Database::read($db->fetchOne('SELECT rawpath FROM mailsend WHERE id = ?', [$second['id']]), (int)$db->fetchOne('SELECT rawsize FROM mailsend WHERE id = ?', [$second['id']]), $db->fetchOne('SELECT rawsha256 FROM mailsend WHERE id = ?', [$second['id']]));
check(!str_contains($stored, 'weg-bcc') && fails(fn() => $sender(507)->status($second['id'])) === 'MAIL_NOT_FOUND/404', 'The copy for Sent and every team view of the retry carry no Bcc');
// Only Bcc refused: a retry to Bcc alone, without a To address.
smtpControl(['op' => 'configure', 'behaviour' => ['reject' => ['nur-bcc@kunde.test']]]);
$onlyBcc = $quick(['recipients' => 'nord@kunde.test', 'bcc' => 'nur-bcc@kunde.test', 'subject' => 'Nur Bcc abgelehnt']);
smtpControl(['op' => 'configure', 'behaviour' => []]);
smtpControl(['op' => 'reset']);
$retry = $compose(503)->draft($sender(503)->again($onlyBcc['id']));
$second = $sender(503)->send($retry['id'], (int)$retry['revision']);
$messages = $received();
check($onlyBcc['state'] === 'partial' && [$retry['recipients'], $retry['cc'], $retry['bcc']] === ['', '', 'nur-bcc@kunde.test'] && $second['state'] === 'accepted' && count($messages) === 1
	&& $messages[0]['to'] === ['nur-bcc@kunde.test'] && !str_contains($messages[0]['raw'], 'nur-bcc'), 'A retry to Bcc only works and shows the address nowhere');
// The field of a refused address cannot be told (not in the sent message): it goes back as Bcc, never visible.
smtpControl(['op' => 'configure', 'behaviour' => ['reject' => ['unklar-feld@kunde.test']]]);
$unclear = $quick(['recipients' => 'nord@kunde.test, unklar-feld@kunde.test', 'subject' => 'Feld unklar']);
smtpControl(['op' => 'configure', 'behaviour' => []]);
$db->update('emailmessage', ['recipient' => 'nord@kunde.test'], ['id = ?' => $unclear['emailmessageid']]);
$retry = $compose(503)->draft($sender(503)->again($unclear['id']));
check([$retry['recipients'], $retry['cc'], $retry['bcc']] === ['', '', 'unklar-feld@kunde.test'], 'An address of unclear field goes back as Bcc');
smtpControl(['op' => 'reset']);
[$result, $after] = $attempt('nord@kunde.test', ['data' => 'reject'], 'Inhalt abgelehnt');
check($result['state'] === 'rejected' && $after['state'] === 'open' && !$received(), 'Content refused: safe failure');
[$result, $after] = $attempt('nord@kunde.test', ['data' => 'drop'], 'Abbruch');
check($result['state'] === 'unclear' && $result['error'] === 'MAIL_SEND_UNCLEAR' && $after['state'] === 'sending' && count($received()) === 1, 'Lost after the content: unclear, draft locked');
check(fails(fn() => $sender(503)->send($after['id'], (int)$after['revision'] + 1)) === 'MAIL_DRAFT_CLOSED/410' && $sender(503)->send($after['id'], (int)$after['revision'])['state'] === 'unclear', 'No normal resend of an unclear attempt');
$retry = $sender(503)->again($result['id']);
check($compose(503)->draft($retry)['recipients'] === 'nord@kunde.test' && count($received()) === 1, 'A checked retry is a new draft, nothing sent automatically');
[$result, $after] = $attempt('nord@kunde.test', ['data' => 'before'], 'Vor Daten');
check($result['state'] === 'failed' && $after['state'] === 'open' && count($received()) === 1, 'Lost before the content: safe failure');
smtpControl(['op' => 'configure', 'behaviour' => ['auth' => 'fail']]);
$c = $compose(503);
$draft = $c->save(0, 0, ['kind' => 'new', 'identity' => 'mailbox:' . $team, 'recipients' => 'nord@kunde.test', 'subject' => 'Login', 'body' => '<p>x</p>']);
$result = $sender(503)->send($draft['id'], $draft['revision']);
smtpControl(['op' => 'configure', 'behaviour' => []]);
check($result['state'] === 'failed' && $c->draft($draft['id'])['state'] === 'open' && !str_contains(json_encode($result), 'Authentication'), 'Refused login: safe failure without server text');
// Personal sending of 502: port 465 is not served, so nothing reaches any server.
$c = $compose(502);
$draft = $c->save(0, 0, ['kind' => 'new', 'identity' => 'user', 'recipients' => 'nord@kunde.test', 'subject' => 'Persönlich', 'body' => '<p>x</p>']);
$result = $sender(502)->send($draft['id'], $draft['revision']);
check($result['state'] === 'failed' && $result['sender'] === 'anna@firma.test' && $c->draft($draft['id'])['state'] === 'open', 'Personal sender used; unreachable server is a safe failure');
// An attempt left behind by an aborted request settles.
$db->insert('mailsend', ['clientid' => 5, 'userid' => 503, 'draftid' => $retry, 'revision' => 1, 'fingerprint' => str_repeat('a', 64), 'mailboxid' => $team, 'kind' => 'new', 'emailmessageid' => $result['emailmessageid'], 'state' => 'handoff',
	'messageid' => 'stale@mail.test', 'created' => gmdate('Y-m-d H:i:s', time() - Mail_Service_Send::STALE - 5)]);
$stale = (int)$db->lastInsertId();
$db->update('maildraft', ['state' => 'sending'], ['id = ?' => $retry]);
check($sender(503)->status($stale)['state'] === 'unclear' && $compose(503)->draft($retry)['state'] === 'sending', 'Interrupted handoff settles as unclear, the draft stays locked');

// --- E3-04: changed endpoints, withdrawn approval, missing password ---
$db->update('config', ['smtpport' => 1], ['id = ?' => $config]);
check($problems($compose(503)->identities())['mailbox:' . $info] === 'sender_reapprove', 'Changed tenant endpoint needs a new approval');
$db->update('config', ['smtpport' => $smtpFixture['port']], ['id = ?' => $config]);
$db->update('mailbox', ['smtpuser' => 'other@mail.test'], ['id = ?' => $team]);
check($problems($compose(503)->identities())['mailbox:' . $team] === 'sender_password', 'Changed own account needs its password again');
$db->update('mailbox', ['smtpuser' => $smtpFixture['accounts']['team']['user']], ['id = ?' => $team]);
check($problems($compose(503)->identities())['mailbox:' . $team] === null, 'Restored endpoint works again');
$db->update('mailboxuser', ['cansend' => 0], ['mailboxid = ?' => $team, 'userid = ?' => 507]);
$c = $compose(507);
check(fails(fn() => $c->save(0, 0, ['kind' => 'new', 'identity' => 'mailbox:' . $team, 'recipients' => 'x@kunde.test'])) === 'MAIL_COMPOSE_DENIED/403', 'Withdrawn permission: no draft with that sender');
$db->update('mailboxuser', ['cansend' => 1], ['mailboxid = ?' => $team, 'userid = ?' => 507]);
$draft = $compose(507)->save(0, 0, ['kind' => 'new', 'identity' => 'mailbox:' . $team, 'recipients' => 'x@kunde.test', 'subject' => 'Entzug', 'body' => '<p>x</p>']);
$db->update('mailboxuser', ['cansend' => 0], ['mailboxid = ?' => $team, 'userid = ?' => 507]);
smtpControl(['op' => 'reset']);
$denied = fails(fn() => $sender(507)->send($draft["id"], $draft["revision"]));
check($denied === "MAIL_SENDER_SEND_DENIED" && !$received(), $denied . ": " . 'Permission checked again right before sending, never another sender');
$db->update('mailboxuser', ['cansend' => 1], ['mailboxid = ?' => $team, 'userid = ?' => 507]);

// --- E3-06: suppression list. Correspondence written here passes a pure marketing suppression (manual, unsubscribe)
// in every field; campaigns stay blocked; bounces, complaints and unclear states block correspondence too ---
$protection = new DEEC_Emailsuppression($db);
$teamSmtp = Mail_Service_Compose::senderSmtp($db, $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$team]));
// A campaign message to the address (the campaigns module's context), sent through the same protection.
$campaign = static function (string $address) use ($db, $teamSmtp): array {
	$db->insert('emailmessage', DEEC_Email::prepareMessageData(['purpose' => 'marketing', 'senderclientid' => 5, 'campaignid' => 77, 'module' => 'campaigns', 'controller' => 'campaign', 'sender' => 'team@mail.test',
		'recipient' => $address, 'subject' => 'Kampagne', 'body' => '<p>Angebot</p>']) + ['clientid' => 5, 'messagesentby' => 503, 'deleted' => 0]);
	return DEEC_Email::sendMessage($teamSmtp, ['fromEmail' => 'team@mail.test', 'to' => [$address], 'subject' => 'Kampagne', 'body' => '<p>Angebot</p>', 'emailmessageId' => (int)$db->lastInsertId()], ['clientid' => 5, 'connection' => $db]);
};
$suppression = static fn(string $address) => [$db->fetchRow('SELECT active, reason, suppressedat, releasedat FROM email_suppression WHERE clientid = 5 AND email = ?', [$address]),
	$db->fetchAll('SELECT action, reason, created FROM email_suppression_event WHERE clientid = 5 AND email = ? ORDER BY id', [$address])];
$write = static function (int $box, array $values, string $kind = 'new', ?int $source = null) use ($compose, $sender): array {
	$c = $compose(503);
	$prefill = $source ? $c->prefill($kind, $source) : [];
	$draft = $c->save(0, 0, array_merge($prefill, ['kind' => $kind, 'sourceid' => $source, 'identity' => 'mailbox:' . $box, 'body' => '<p>Ihr Liefertermin</p>'], $values));
	return $sender(503)->send($draft['id'], $draft['revision']);
};
$sentTo = static fn(array $messages) => array_merge(...array_map(fn(array $message) => $message['to'], $messages ?: [['to' => []]]));
foreach (['manual', 'unsubscribe'] as $reason) {
	$address = "werbung-$reason@kunde.test";
	$protection->suppress(5, $address, $reason);
	$before = $suppression($address);
	smtpControl(['op' => 'reset']);
	$blocked = $campaign($address);
	check(!empty($blocked['blocked']) && $blocked['error'] === 'MESSAGES_EMAIL_BLOCKED_SUPPRESSED' && !$received(), "$reason: the campaign is blocked before SMTP");
	$question = $message($info, ['subject' => 'Liefertermin ' . $reason, 'fromaddress' => $address, 'recipients' => $addr('info@firma.test'), 'messageid' => "liefer-$reason@kunde.test"]);
	$reply = $write($info, [], 'reply', $question);
	$single = $write($team, ['recipients' => $address, 'subject' => 'Ihr Auftrag']);
	$colleague = $message($info, ['subject' => 'Rückfrage ' . $reason, 'fromaddress' => 'nord@kunde.test', 'recipients' => $addr('info@firma.test'), 'cc' => $addr($address), 'messageid' => "rueck-$reason@kunde.test"]);
	$all = $write($info, [], 'replyall', $colleague);
	$forward = $write($info, ['recipients' => 'nord@kunde.test', 'bcc' => $address], 'forward', $question);
	$messages = $received();
	check(array_column([$reply, $single, $all, $forward], 'state') === ['accepted', 'accepted', 'accepted', 'accepted'] && count($messages) === 4
		&& count(array_keys($sentTo($messages), $address)) === 4, "$reason: reply from Info, a new single message, reply all (Cc) and a forward (Bcc) are sent: " . json_encode(array_column([$reply, $single, $all, $forward], 'error')));
	check(!preg_grep('/gesperrt|suppress/i', array_column($messages, 'raw')), "$reason: the notice never reaches the message");
	smtpControl(['op' => 'reset']);
	$again = $campaign($address);
	check(!empty($again['blocked']) && $again['error'] === 'MESSAGES_EMAIL_BLOCKED_SUPPRESSED' && !$received() && $suppression($address) == $before, "$reason: the next campaign is blocked again, suppression and its log unchanged");
}
// Bounce and complaint are never weakened by a later unsubscribe or manual suppression; a documented release followed by a
// pure marketing suppression is correspondence again; an active row without its events is unclear and blocks.
$cases = [['hart-bounce@kunde.test', ['bounce', 'unsubscribe'], 'blocked'], ['hart-complaint@kunde.test', ['complaint', 'manual'], 'blocked'],
	['frei@kunde.test', ['bounce', 'release', 'unsubscribe'], 'marketing'], ['unklar@kunde.test', [], 'blocked']];
foreach ($cases as [$address, $steps, $expected]) {
	foreach ($steps as $step) $step === 'release' ? $protection->release(5, $address, 'Zustellung wieder geprüft', 501) : $protection->suppress(5, $address, $step);
	if (!$steps) $db->insert('email_suppression', ['clientid' => 5, 'email' => $address, 'active' => 1, 'reason' => 'manual', 'suppressedat' => $now, 'suppressedby' => 0]);
	smtpControl(['op' => 'reset']);
	$result = $write($team, ['recipients' => $address, 'subject' => 'Rückfrage']);
	check($protection->correspondence(5, $address) === $expected && ($expected === 'blocked' ? $result['state'] === 'blocked' && $result['error'] === 'MESSAGES_EMAIL_BLOCKED_DELIVERY' && !$received()
		: $result['state'] === 'accepted' && count($received()) === 1), 'Correspondence after ' . (implode(', ', $steps) ?: 'an active row without events') . ': ' . $expected . ' (' . $result['state'] . ')');
}
// Mixed fields: a pure marketing suppression in To does not hide a bounce in Cc or Bcc; the whole message is blocked.
foreach (['cc', 'bcc'] as $field) {
	smtpControl(['op' => 'reset']);
	$result = $write($team, ['recipients' => 'werbung-manual@kunde.test', $field => 'Hart-Bounce@Kunde.test', 'subject' => 'Gemischt ' . $field]);
	check($result['state'] === 'blocked' && $result['error'] === 'MESSAGES_EMAIL_BLOCKED_DELIVERY' && !$received(), 'A bounce in ' . $field . ' blocks the whole message');
}
// The suppression changes while the editor is open: checked again right before SMTP, no question for a pure marketing one.
$c = $compose(503);
$open = [$c->save(0, 0, ['kind' => 'new', 'identity' => 'mailbox:' . $team, 'recipients' => 'spaeter-werbung@kunde.test', 'subject' => 'Offen 1', 'body' => '<p>x</p>']),
	$c->save(0, 0, ['kind' => 'new', 'identity' => 'mailbox:' . $team, 'recipients' => 'spaeter-bounce@kunde.test', 'subject' => 'Offen 2', 'body' => '<p>x</p>'])];
$protection->suppress(5, 'spaeter-werbung@kunde.test', 'unsubscribe');
$protection->suppress(5, 'spaeter-bounce@kunde.test', 'bounce');
smtpControl(['op' => 'reset']);
$late = [$sender(503)->send($open[0]['id'], $open[0]['revision']), $sender(503)->send($open[1]['id'], $open[1]['revision'])];
check($late[0]['state'] === 'accepted' && $late[1]['state'] === 'blocked' && count($received()) === 1 && $c->draft($open[1]['id'])['state'] === 'open', 'Suppression set while writing: checked at sending time');
// A suppression set in parallel: the send waits for the lock of the address and then sees the bounce.
$parallel = $c->save(0, 0, ['kind' => 'new', 'identity' => 'mailbox:' . $team, 'recipients' => 'parallel@kunde.test', 'subject' => 'Parallel gesperrt', 'body' => '<p>x</p>']);
$other = Zend_Db::factory('Pdo_Mysql', $db->getConfig());
$lock = hash('sha256', $db->fetchOne('SELECT DATABASE()') . '|email|5|parallel@kunde.test');
$other->fetchOne('SELECT GET_LOCK(?, 5)', [$lock]);
smtpControl(['op' => 'reset']);
$process = proc_open([PHP_BINARY, __FILE__, 'race', (string)microtime(true), '503', (string)$parallel['id'], (string)$parallel['revision']], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
usleep(800000);
(new DEEC_Emailsuppression($other))->suppress(5, 'parallel@kunde.test', 'bounce');
$other->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);
$output = trim(stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]));
proc_close($process);
check(ctype_digit($output) && $db->fetchOne('SELECT state FROM mailsend WHERE id = ?', [(int)$output]) === 'blocked' && !$received(), 'A bounce set in parallel is seen by the waiting send: ' . $output);
// A retry after a partial acceptance to a marketing-suppressed address is correspondence as well.
smtpControl(['op' => 'configure', 'behaviour' => ['reject' => ['werbung-manual@kunde.test']]]);
$first = $write($team, ['recipients' => 'nord@kunde.test, werbung-manual@kunde.test', 'subject' => 'Teil mit Sperre']);
smtpControl(['op' => 'configure', 'behaviour' => []]);
smtpControl(['op' => 'reset']);
$retry = $c->draft($sender(503)->again($first['id']));
$second = $sender(503)->send($retry['id'], (int)$retry['revision']);
check($first['state'] === 'partial' && $second['state'] === 'accepted' && $sentTo($received()) === ['werbung-manual@kunde.test'], 'Retry after partial acceptance to a marketing-suppressed address is sent once');
// The purpose is proven by the reserved attempt of the author's own draft: forged or contradicting contexts are blocked.
$forged = static function (array $values) use ($db, $teamSmtp): array {
	$db->insert('emailmessage', DEEC_Email::prepareMessageData($values + ['purpose' => 'correspondence', 'senderclientid' => 5, 'module' => 'mail', 'controller' => 'compose', 'sender' => 'team@mail.test',
		'recipient' => 'werbung-manual@kunde.test', 'subject' => 'Gefälscht', 'body' => '<p>x</p>']) + ['clientid' => 5, 'messagesentby' => 503, 'deleted' => 0]);
	return DEEC_Email::sendMessage($teamSmtp, ['fromEmail' => 'team@mail.test', 'to' => ['werbung-manual@kunde.test'], 'subject' => 'Gefälscht', 'body' => '<p>x</p>', 'emailmessageId' => (int)$db->lastInsertId()], ['clientid' => 5, 'connection' => $db]);
};
smtpControl(['op' => 'reset']);
$contexts = [$forged([]), $forged(['module' => 'contacts', 'controller' => 'contact']), $forged(['campaignid' => 77]), $forged(['module' => 'campaigns', 'controller' => 'campaign'])];
check(array_column($contexts, 'error') === array_fill(0, 4, 'MESSAGES_EMAIL_BLOCKED_CONTEXT') && !$received(), 'Correspondence without its attempt, outside the mail module or with a campaign is blocked');
// The editor's hints: one per address in its first field, the same decision as at sending time; an unreadable state is
// 'unknown'; no hint for unsuppressed or invalid addresses.
$db->insert('email_suppression', ['clientid' => 5, 'email' => 'kaputt@kunde.test', 'active' => 0, 'reason' => 'manual', 'suppressedat' => $now, 'suppressedby' => 0]);
$hints = $compose(503)->notices(['recipients' => 'Werbung-Manual@Kunde.test, nord@kunde.test, kein-adresse', 'cc' => 'werbung-manual@kunde.test, hart-bounce@kunde.test', 'bcc' => 'werbung-unsubscribe@kunde.test; kaputt@kunde.test; frei@kunde.test']);
check($hints === [['field' => 'recipients', 'address' => 'werbung-manual@kunde.test', 'state' => 'marketing'], ['field' => 'cc', 'address' => 'hart-bounce@kunde.test', 'state' => 'blocked'],
	['field' => 'bcc', 'address' => 'werbung-unsubscribe@kunde.test', 'state' => 'marketing'], ['field' => 'bcc', 'address' => 'kaputt@kunde.test', 'state' => 'unknown'], ['field' => 'bcc', 'address' => 'frei@kunde.test', 'state' => 'marketing']]
	&& $compose(503)->notices([]) === [] && $compose(503)->notices(['recipients' => ['x']]) === [], 'Editor hints by field: marketing, blocked and unknown, nothing for unsuppressed addresses: ' . json_encode($hints));
$db->delete('email_suppression', ['clientid = 5', "email = 'kaputt@kunde.test'"]);
$db->insert('mailboxuser', ['clientid' => 6, 'mailboxid' => $childBox, 'userid' => 601, 'cansend' => 1, 'created' => $now]);
$c = $compose(601, 6);
$draft = $c->save(0, 0, ['kind' => 'new', 'identity' => 'user', 'recipients' => 'nord@kunde.test', 'subject' => 'Kind', 'body' => '<p>x</p>']);
$result = $sender(601, 6)->send($draft['id'], $draft['revision']);
check($result['state'] === 'blocked' && $result['error'] === 'MESSAGES_EMAIL_BLOCKED_SHARED', 'Child tenant blocked by the marketing scope (service replies too)');

// --- E3-07: drafts, revisions and files ---
$c = $compose(503);
$first = $c->save(0, 0, ['kind' => 'new', 'identity' => 'mailbox:' . $team, 'subject' => 'Entwurf', 'body' => '<p>eins</p>']);
$second = $c->save($first['id'], 1, ['subject' => 'Entwurf', 'body' => '<p>zwei</p>', 'identity' => 'mailbox:' . $team]);
check(fails(fn() => $c->save($first['id'], 1, ['subject' => 'Spät', 'body' => '<p>alt</p>', 'identity' => 'mailbox:' . $team])) === 'MAIL_DRAFT_CONFLICT/409' && $c->draft($first['id'])['body'] === '<p>zwei</p>', 'Late response or second window never overwrites');
check($c->current($first['id'], 2, ['subject' => 'Entwurf', 'body' => '<p>zwei</p>', 'identity' => 'mailbox:' . $team]) === 2 && $c->current($first['id'], 2, ['subject' => 'Entwurf', 'body' => '<p>drei</p>', 'identity' => 'mailbox:' . $team]) === 3, 'The shown state becomes the sent revision');
check(Mail_Service_Compose::blank(['body' => $reply['body'] === '' ? '' : Mail_Service_Compose::signature('<p>Sig</p>')]) && !Mail_Service_Compose::blank(['subject' => 'x']), 'An untouched new message is not stored');
check(fails(fn() => $compose(507)->draft($first['id'])) === 'MAIL_NOT_FOUND/404' && !in_array($first['id'], array_column($compose(507)->drafts(), 'id')), 'Drafts are private');
$tmp = tempnam(sys_get_temp_dir(), 'dw');
file_put_contents($tmp, "%PDF-1.4\n% upload\n%%EOF\n");
$c->upload($first['id'], 3, 'Angebot.pdf', $tmp);
$file = $c->draft($first['id'])['files'][0];
check(str_contains($file['path'], '/draft/' . $first['id'] . '/') && is_file($work . '/' . $file['path']), 'Private file below the draft');
file_put_contents($tmp, '<?php echo 1;');
check(fails(fn() => $c->upload($first['id'], 4, 'x.php', $tmp)) === 'MAIL_COMPOSE_UPLOAD_INVALID', 'Unsafe uploads refused');
$other = $compose(507)->save(0, 0, ['kind' => 'new', 'identity' => 'mailbox:' . $team, 'subject' => 'Fremd', 'body' => '<p>x</p>']);
check(fails(fn() => $compose(507)->removeFile($other['id'], 1, (int)$file['id'])) === 'MAIL_NOT_FOUND/404' && is_file($work . '/' . $file['path']), 'Files of other drafts cannot be removed');
$c->discard($first['id'], 4);
check(!is_file($work . '/' . $file['path']) && fails(fn() => $c->save($first['id'], 5, ['subject' => 'wieder'])) === 'MAIL_DRAFT_CLOSED/410' && $c->draft($first['id'])['state'] === 'discarded', 'Discarded for good, own files removed');
// A forward carries the verified original part; a changed original stops the send.
$c = $compose(503);
$fwd = $c->save(0, 0, ['kind' => 'forward', 'sourceid' => $withFile, 'identity' => 'mailbox:' . $team, 'recipients' => 'sued@kunde.test'] + array_diff_key($forward, ['kind' => 1, 'sourceid' => 1, 'identity' => 1, 'recipients' => 1]));
check(count($c->draft($fwd['id'])['files']) === 1 && $c->draft($fwd['id'])['files'][0]['path'] === null, 'Forwarded part referenced, not copied');
$db->update('mailattachment', ['sha256' => str_repeat('0', 64)], ['mailmessageid = ?' => $withFile]);
smtpControl(['op' => 'reset']);
check(fails(fn() => $sender(503)->send($fwd['id'], 1)) === 'MAIL_COMPOSE_ATTACHMENT_CHANGED' && !$received(), 'Changed original attachment stops the forward');
$db->update('mailattachment', ['sha256' => hash('sha256', $pdf)], ['mailmessageid = ?' => $withFile]);
$result = $sender(503)->send($fwd['id'], 1);
$raw = $received()[0]['raw'];
check($result['state'] === 'accepted' && str_contains($raw, 'Unterlagen.pdf') && str_contains($raw, chunk_split(base64_encode($pdf), 76, "\r\n")) && !str_contains($raw, 'In-Reply-To'), 'Forward with the original bytes, no reply headers');

// --- E3-08: parallel answers ---
$late = $message($team, ['subject' => 'Zweite Frage', 'messageid' => 'q2@kunde.test']);
$a = $compose(503)->save(0, 0, ['kind' => 'reply', 'sourceid' => $late, 'identity' => 'mailbox:' . $team] + $compose(503)->prefill('reply', $late));
$b = $compose(507)->save(0, 0, ['kind' => 'reply', 'sourceid' => $late, 'identity' => 'mailbox:' . $team] + $compose(507)->prefill('reply', $late));
check($sender(503)->send($a['id'], 1)['state'] === 'accepted', 'First answer sent');
check(fails(fn() => $sender(507)->send($b['id'], 1)) === 'MAIL_REPLY_EXISTS/409' && $compose(507)->draft($b['id'])['state'] === 'open', 'Second answer stopped, its text kept');
check($sender(507)->send($b['id'], 1, true)['state'] === 'accepted', 'Deliberate follow-up possible');
$third = $message($team, ['subject' => 'Dritte Frage', 'messageid' => 'q3@kunde.test', 'workstate' => 'progress', 'workuserid' => 507, 'workby' => 507, 'workchanged' => $now]);
$d = $compose(503)->save(0, 0, ['kind' => 'reply', 'sourceid' => $third, 'identity' => 'mailbox:' . $team] + $compose(503)->prefill('reply', $third));
check(fails(fn() => $sender(503)->send($d['id'], 1)) === 'MAIL_REPLY_RESPONSIBLE/409', 'Request of an active colleague: no answer without taking it over');
$db->insert('mailsend', ['clientid' => 5, 'userid' => 507, 'draftid' => $b['id'], 'revision' => 99, 'fingerprint' => str_repeat('b', 64), 'mailboxid' => $team, 'kind' => 'reply', 'sourceid' => $late, 'emailmessageid' => 1, 'state' => 'reserved',
	'messageid' => 'running@mail.test', 'created' => $now]);
$e = $compose(503)->save(0, 0, ['kind' => 'reply', 'sourceid' => $late, 'identity' => 'mailbox:' . $team] + $compose(503)->prefill('reply', $late));
check(fails(fn() => $sender(503)->send($e['id'], 1, true)) === 'MAIL_REPLY_RUNNING/409', 'No answer while another one is being sent');
$db->delete('mailsend', ['messageid = ?' => 'running@mail.test']);

// --- E3-10 and E3-11: the copy in Sent ---
$sync = static function () use ($db, $team): array { imapControl(['op' => 'reset']); return (new Mail_Service_Sync($db))->run(5, $team, microtime(true) + 60); };
$sync();
$sentFolder = $db->fetchRow("SELECT * FROM mailfolder WHERE mailboxid = ? AND name = 'Sent'", [$team]);
check($sentFolder['role'] === 'sent' && (int)$sentFolder['specialuse'] === 1, 'Sent folder known from the server');
check(fails(fn() => $admin()->sentCopy($team, true, (int)$db->fetchOne("SELECT id FROM mailfolder WHERE mailboxid = ? AND name = 'INBOX'", [$team]))) === 'MAIL_NOT_FOUND/404', 'The INBOX is never a copy target');
$admin()->sentCopy($team, true, null);
$admin()->folder($team, (int)$sentFolder['id'], true);
$copy = static function (string $subject, array $targets = []) use ($compose, $sender, $team): array {
	$c = $compose(503);
	$draft = $c->save(0, 0, ['kind' => 'new', 'identity' => 'mailbox:' . $team, 'recipients' => 'nord@kunde.test', 'subject' => $subject, 'body' => '<p>' . $subject . '</p>', 'targets' => $targets]);
	return $sender(503)->send($draft['id'], $draft['revision']);
};
$sentUids = static fn() => imapControl(['op' => 'state'])['uids']['compose:Sent'] ?? [];
$result = $copy('Mit Kopie', ['contact:9001']);
check($result['copystate'] === 'pending' && $result['copyfolder'] === 'Sent', 'Copy due after acceptance');
$sync();
$send = $db->fetchRow('SELECT * FROM mailsend WHERE id = ?', [$result['id']]);
$state = imapControl(['op' => 'state']);
check($send['copystate'] === 'done' && count($sentUids()) === 1 && (int)$send['copyuid'] === $sentUids()[0] && !$state['violations'], 'One APPEND, location from APPENDUID: ' . json_encode($state['violations']));
check(preg_grep('/^APPEND "Sent" \(\\\\Seen\) \[literal\]$/', array_column($state['log'], 'command')) && !preg_grep('/^APPEND "INBOX"/', array_column($state['log'], 'command')), 'Only APPEND to Sent, marked read');
$sync();
$copied = $db->fetchRow("SELECT * FROM mailmessage WHERE mailboxid = ? AND folder = 'Sent' AND uid = ?", [$team, $send['copyuid']]);
check(count($sentUids()) === 1 && $copied && (int)$db->fetchOne('SELECT mailmessageid FROM mailsend WHERE id = ?', [$result['id']]) === (int)$copied['id'] && $copied['rawsha256'] === $send['rawsha256'], 'Imported copy matched once, same bytes');
check(!str_contains((string)$copied['bodytext'] . $copied['subject'], 'X-DEWAWI') && $db->fetchOne('SELECT 1 FROM mailmessagelink WHERE mailmessageid = ? AND targettype = ? AND targetid = 9001', [$copied['id'], 'contact']), 'Copy carries the chosen assignment');
check(fails(fn() => (function () use ($copied) { mailActor(504, 5); return (new Mail_Model_Inbox())->message((int)$copied['id']); })()) === 'none', 'Members see the copy through the released Sent folder');
$admin()->folder($team, (int)$sentFolder['id'], false);
check(fails(fn() => (function () use ($copied) { mailActor(504, 5); return (new Mail_Model_Inbox())->message((int)$copied['id']); })()) === 'MAIL_NOT_FOUND/404', 'Withdrawn release hides the copy again');
$admin()->folder($team, (int)$sentFolder['id'], true);
// Refused, stored without location, connection lost after the content, UIDVALIDITY changed.
$configure = static fn(array $flags) => imapControl(['op' => 'configure', 'listener' => 'main', 'flags' => $flags]);
$configure(['append_no' => true]);
$refused = $copy('Kopie abgelehnt');
for ($i = 0; $i < 3; $i++) { $db->update('mailbox', ['nextattempt' => null], ['id = ?' => $team]); $sync(); }
check($db->fetchOne('SELECT copystate FROM mailsend WHERE id = ?', [$refused['id']]) === 'failed' && count($sentUids()) === 1, 'Refused three times: failed, nothing stored, message itself sent');
$configure(['append_nouid' => true]);
$nouid = $copy('Kopie ohne UID');
$sync();
$row = $db->fetchRow('SELECT copystate, copyuid FROM mailsend WHERE id = ?', [$nouid['id']]);
check($row['copystate'] === 'done' && (int)$row['copyuid'] === max($sentUids()) && count($sentUids()) === 2, 'Location found by content without APPENDUID');
$configure(['append_drop' => true]);
$dropped = $copy('Kopie Abbruch');
fails(fn() => $sync());
check($db->fetchOne('SELECT copystate FROM mailsend WHERE id = ?', [$dropped['id']]) === 'append' && count($sentUids()) === 3, 'Lost answer: reconciled later, not appended again');
$configure([]);
$sync();
check($db->fetchOne('SELECT copystate FROM mailsend WHERE id = ?', [$dropped['id']]) === 'done' && count($sentUids()) === 3, 'Reconciled by content, no second copy');
$configure(['append_drop' => true]);
$changed = $copy('Kopie UIDVALIDITY');
fails(fn() => $sync());
imapControl(['op' => 'uidvalidity', 'mailbox' => 'compose', 'folder' => 'Sent', 'value' => 777]);
$configure([]);
$sync();
check($db->fetchOne('SELECT copystate FROM mailsend WHERE id = ?', [$changed['id']]) === 'unclear', 'Changed UIDVALIDITY: unclear, never matched by Message-ID');
$admin()->sentCopy($team, false, null);
$off = $copy('Ohne Kopie');
check($off['copystate'] === null, 'Copy off: nothing is stored on the server');

// --- E3-12: history of the ERP object ---
mailActor(503, 5);
$links = new Mail_Service_Links();
$history = static fn(int $user) => (function () use ($user) { mailActor($user, 5); $s = (new Mail_Service_Links())->sends(['type' => 'contact', 'id' => 9001], '', null, null, new DateTimeZone('UTC')); return $s ? array_map('intval', Mail_Model_Database::adapter()->fetchCol($s->reset(Zend_Db_Select::COLUMNS)->columns('s.id'))) : []; })();
$withoutCopy = $copy('Verlauf ohne Kopie', ['contact:9001']);
check(in_array((int)$withoutCopy['id'], $history(503), true) && !in_array((int)$result['id'], $history(503), true), 'Author sees the send in the history; one with a visible copy appears as that copy only: ' . json_encode([$withoutCopy['id'], $result['id'], $history(503)]));
check($history(507) === [] && $history(504) === [], 'Other users never see the author\'s send');
check(!$db->fetchOne("SELECT COUNT(*) FROM emailmessage WHERE module = 'mail' AND documentid > 0"), 'No document is touched');
// The tenant export (admin/export) leaves out messages written in the mail module, but keeps all others.
require_once dirname(__DIR__, 2) . '/application/modules/admin/controllers/ExportController.php';
$db->insert('emailmessage', ['clientid' => 5, 'contactid' => 9001, 'module' => 'contacts', 'controller' => 'email', 'documentid' => 0, 'recipient' => 'export@kunde.test', 'subject' => 'Export']);
$export = (new ReflectionClass('Admin_ExportController'))->newInstanceWithoutConstructor();
(new ReflectionProperty($export, '_user'))->setValue($export, ['id' => 503, 'clientid' => 5]);
$exported = Zend_Db_Table::getDefaultAdapter()->fetchAll((new ReflectionMethod($export, 'selectTable'))->invoke($export, 'emailmessage'));
check($exported && !in_array('mail', array_column($exported, 'module'), true) && in_array('export@kunde.test', array_column($exported, 'recipient'), true), 'Export without the mail module\'s messages (and their Bcc)');

// --- 5.2: assignments only by a deliberate choice with the current right; the send permission alone shares none ---
$admin()->member($team, 502, true, false, false, true);
$draftFor = static fn(int $user, array $input) => $compose($user)->save(0, 0, $input + ['kind' => 'new', 'identity' => 'mailbox:' . $team, 'recipients' => 'nord@kunde.test', 'body' => '<p>' . ($input['subject'] ?? 'Text') . '</p>']);
$revise = static fn(int $user, array $draft, array $input) => $compose($user)->save($draft['id'], $draft['revision'], $input + ['recipients' => 'nord@kunde.test', 'body' => '<p>' . $input['subject'] . '</p>']);
check(!$compose(502)->linkable($team) && $compose(503)->linkable($team) && $compose(502)->linkable(null) && !$compose(504)->linkable($team), 'Assignments with Team only for members with the edit permission; the profile always');
$before = count($received());
$pure = $draftFor(502, ['subject' => 'Nur Senderecht', 'targets' => ['contact:9001']]);
check(fails(fn() => $sender(502)->send($pure['id'], $pure['revision'])) === 'MAIL_COMPOSE_TARGET_DENIED' && count($received()) === $before && $compose(502)->draft($pure['id'])['state'] === 'open',
	'Send permission alone with an assignment: not sent, the draft kept');
$pure = $revise(502, $pure, ['subject' => 'Nur Senderecht', 'targets' => []]);
check($sender(502)->send($pure['id'], $pure['revision'])['state'] === 'accepted' && !$db->fetchOne('SELECT 1 FROM mailsendlink l JOIN mailsend s ON s.id = l.mailsendid WHERE s.draftid = ?', [$pure['id']]),
	'Without the assignment it is sent');
$forged = $draftFor(503, ['subject' => 'Fremdes Ziel', 'targets' => ['contact:9701']]);
check(fails(fn() => $sender(503)->send($forged['id'], $forged['revision'])) === 'MAIL_COMPOSE_TARGET_INVALID', 'A foreign or invented target: not sent');
$stale = $draftFor(503, ['subject' => 'Rechte entzogen', 'targets' => ['contact:9001']]);
$db->update('permission', ['contacts' => json_encode(['contact' => []])], ['userid = ?' => 503]);
check(fails(fn() => $sender(503)->send($stale['id'], $stale['revision'])) === 'MAIL_COMPOSE_TARGET_INVALID', 'Object right withdrawn after the editor: not sent');
$db->update('permission', ['contacts' => json_encode(['contact' => ['view', 'add', 'edit']])], ['userid = ?' => 503]);
$admin()->permission($team, 503, false);
check(fails(fn() => $sender(503)->send($stale['id'], $stale['revision'])) === 'MAIL_COMPOSE_TARGET_DENIED', 'Edit permission withdrawn after the editor: not sent');
$stale = $revise(503, $stale, ['subject' => 'Rechte entzogen', 'targets' => []]);
check($sender(503)->send($stale['id'], $stale['revision'])['state'] === 'accepted', 'Without the assignment it is still sent');
$admin()->permission($team, 503, true);
// Rights withdrawn between the accepted send and the import of its copy: the copy gets no assignment, the send stays.
$resync = static function () use ($db, $team, $sync): void { $db->update('mailbox', ['nextattempt' => null], ['id = ?' => $team]); $db->update('mailfolder', ['nextattempt' => null], ['mailboxid = ?' => $team]); $sync(); };
$admin()->sentCopy($team, true, null);
$imported = static function (array $sent) use ($db, $resync): ?array { $resync(); $resync(); return $db->fetchRow('SELECT state, copystate, mailmessageid FROM mailsend WHERE id = ?', [$sent['id']]) ?: null; };
$assigned = static fn(?array $copied) => $copied && $copied['mailmessageid'] !== null && (bool)$db->fetchOne('SELECT 1 FROM mailmessagelink WHERE mailmessageid = ?', [$copied['mailmessageid']]);
$late = $copy('Entzug vor Import', ['contact:9001']);
$admin()->permission($team, 503, false);
$after = $imported($late);
check($after['state'] === 'accepted' && $after['copystate'] === 'done' && $after['mailmessageid'] !== null && !$assigned($after) && !$db->fetchOne('SELECT 1 FROM mailmessagelinklog WHERE mailmessageid = ?', [$after['mailmessageid']]),
	'Edit permission withdrawn before the import: the copy gets no assignment, the accepted send stays: ' . json_encode($after));
$admin()->permission($team, 503, true);
check(in_array((int)$late['id'], $history(503), true), 'The author keeps the sent message in the history while the copy carries no assignment');
$late = $copy('Objektrecht vor Import', ['contact:9001']);
$db->update('permission', ['contacts' => json_encode(['contact' => []])], ['userid = ?' => 503]);
$after = $imported($late);
$db->update('permission', ['contacts' => json_encode(['contact' => ['view', 'add', 'edit']])], ['userid = ?' => 503]);
check($after['mailmessageid'] !== null && !$assigned($after), 'Object right withdrawn before the import: no assignment on the copy');
$late = $copy('Mit Rechten', ['contact:9001']);
$after = $imported($late);
check($assigned($after) && !in_array((int)$late['id'], $history(503), true), 'With the rights unchanged the copy carries it and replaces the sent message in the history');
// The same take-over in a process with only the worker's class loading and error handling and without a session
// (application/cli/mail-sync.php; its own server connection cannot reach the synthetic host names).
$db->delete('mailmessagelinklog', ['mailmessageid = ?' => $after['mailmessageid']]);
$db->delete('mailmessagelink', ['mailmessageid = ?' => $after['mailmessageid']]);
$db->update('mailsend', ['mailmessageid' => null], ['id = ?' => $late['id']]);
$cli = file_get_contents(dirname(__DIR__, 2) . '/application/cli/mail-sync.php');
check(preg_match('/\tspl_autoload_register\(.*?\n\t\}\);\n/s', $cli, $loader) === 1 && str_contains($cli, 'Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());'), 'Worker class loading found');
file_put_contents($work . '/worker-match.php', '<?php $root = ' . var_export(dirname(__DIR__, 2), true) . '; error_reporting(E_ALL & ~E_DEPRECATED);'
	. ' set_error_handler(static function (int $severity, string $message): bool { throw new RuntimeException($message); });'
	. ' define("BASE_PATH", $root); define("APPLICATION_PATH", $root . "/application"); set_include_path($root . "/library" . PATH_SEPARATOR . get_include_path());' . "\n" . $loader[0]
	. ' $db = Zend_Db::factory("Pdo_Mysql", ["host" => "localhost", "unix_socket" => ' . var_export($work . '/mysql.sock', true) . ', "username" => "root", "password" => "", "dbname" => "mail_test", "charset" => "utf8mb4"]);'
	. ' Zend_Db_Table::setDefaultAdapter($db); Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());'
	. ' echo (new Mail_Service_SentCopy($db))->match(5, ' . $team . ');');
$process = proc_open(['php', $work . '/worker-match.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $work, ['PATH' => getenv('PATH')]);
$output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
check(proc_close($process) === 0 && $output === '1' && $assigned($db->fetchRow('SELECT mailmessageid FROM mailsend WHERE id = ?', [$late['id']]))
	&& $db->fetchOne('SELECT action FROM mailmessagelinklog WHERE mailmessageid = ?', [$after['mailmessageid']]) === 'sent', 'Taken over in the worker process with the author\'s access: ' . substr($output, 0, 300));
$admin()->sentCopy($team, false, null);
// An answer a colleague sent after the editor was opened, before its first save, is recognized when sending; nothing is taken over or finished.
$open = $message($team, ['subject' => 'Gleichzeitig beantwortet', 'messageid' => 'parallel@kunde.test']);
$state = static fn() => $db->fetchRow('SELECT workstate, workuserid FROM mailmessage WHERE id = ?', [$open]);
$workBefore = $state();
$seen = $compose(503)->latest($open);
$other = $compose(507)->save(0, 0, ['kind' => 'reply', 'sourceid' => $open, 'identity' => 'mailbox:' . $team] + $compose(507)->prefill('reply', $open));
check($sender(507)->send($other['id'], 1)['state'] === 'accepted', 'A colleague answers after the editor was opened');
$mine = $compose(503)->save(0, 0, ['kind' => 'reply', 'sourceid' => $open, 'identity' => 'mailbox:' . $team, 'seen' => (string)$seen] + $compose(503)->prefill('reply', $open));
check(fails(fn() => $sender(503)->send($mine['id'], 1)) === 'MAIL_REPLY_EXISTS/409' && $compose(503)->draft($mine['id'])['state'] === 'open' && $state() == $workBefore, 'Recognized when sending, the text kept, nothing taken over');
check($sender(503)->send($mine['id'], 1, true)['state'] === 'accepted' && $state() == $workBefore, 'Sent after the deliberate follow-up; the request is neither taken over nor finished');
$raised = $compose(503)->save(0, 0, ['kind' => 'reply', 'sourceid' => $open, 'identity' => 'mailbox:' . $team, 'seen' => '999999999'] + $compose(503)->prefill('reply', $open));
check((int)$compose(503)->draft($raised['id'])['sourceseen'] === $compose(503)->latest($open), 'A raised value never hides answers sent later');
// The edit permission without the send permission: assignments, but no answer; another colleague's active request stays protected.
$admin()->sending($team, 507, false, false);
check(fails(fn() => $compose(507)->prefill('reply', $open)) === 'MAIL_COMPOSE_DENIED/403' && $compose(507)->linkable($team), 'Edit permission without the send permission: no answer');
$admin()->sending($team, 507, true, false);
mailActor(503, 5);
check((new Mail_Service_Links())->access($third)['canlink'] === false, 'A request an active colleague is responsible for: no assignment by others');

// --- E3 senders: further personal senders of one user (A without IMAP, B and D with IMAP), the profile as default, Info ---
$boxes = static function (int $user): Mail_Service_Mailbox { mailActor($user, 5); return new Mail_Service_Mailbox(); };
$account = static fn(string $name) => ['smtphost' => 'mail.test', 'smtpport' => $smtpFixture['port'], 'smtpsecure' => 'ssl', 'smtpuser' => $smtpFixture['accounts'][$name]['user'], 'smtppass' => $smtpFixture['accounts'][$name]['password']];
$admin()->member($info, 508, true, false, false, true);
smtpControl(['op' => 'reset']);
check(fails(fn() => $boxes(503)->createSender(['sendaddress' => 'x@firma.test'] + $account('sendera'), '127.0.0.1')) === 'MAIL_DENIED/403', 'Further senders need the mailbox setup permission');
check(fails(fn() => $boxes(508)->createSender(['sendaddress' => 'INFO@firma.test'] + $account('sendera'), '127.0.0.1')) === 'MAIL_SENDER_ADDRESS_FOREIGN'
	&& fails(fn() => $boxes(508)->createSender(['sendaddress' => 'team@mail.test'] + $account('sendera'), '127.0.0.1')) === 'MAIL_SENDER_ADDRESS_FOREIGN', 'Addresses of Info and Team are never a personal sender');
check(fails(fn() => $boxes(508)->createSender(['sendaddress' => 'vertrieb@firma.test', 'smtppass' => ''] + $account('sendera'), '127.0.0.1')) === 'MAIL_SENDER_PASSWORD_REQUIRED', 'A new sender needs its password');
check(fails(fn() => $boxes(508)->createSender(['sendaddress' => 'vertrieb@firma.test', 'smtppass' => 'falsch'] + $account('sendera'), '127.0.0.1')) === 'MAIL_SENDER_TEST_FAILED'
	&& !$db->fetchOne("SELECT 1 FROM mailbox WHERE address = 'vertrieb@firma.test'"), 'Failed login stores no sender');
foreach ($smtpFixture['listeners'] as $certificate => $port) check(fails(fn() => $boxes(508)->createSender(['sendaddress' => 'vertrieb@firma.test', 'smtpport' => $port] + $account('sendera'), '127.0.0.4')) === 'MAIL_SENDER_TEST_FAILED', 'Certificate ' . $certificate . ' refused');
check(smtpControl(['op' => 'state'])['logins'] === 0, 'Refused addresses, certificates and a missing password never reach a login');
$a = $boxes(508)->createSender(['sendaddress' => 'Vertrieb@Firma.test', 'sendername' => 'Lena Vertrieb', 'sendsignature' => '<p>Vertrieb</p><script>x()</script>'] + $account('sendera'), '127.0.0.1');
$rowA = $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$a]);
check($rowA['type'] === 'personal' && (int)$rowA['owneruserid'] === 508 && $rowA['imaphost'] === null && $rowA['sendmode'] === 'own' && $rowA['address'] === 'vertrieb@firma.test' && $rowA['sendsignature'] === '<p>Vertrieb</p>'
	&& str_starts_with((string)$rowA['smtpcredential'], 'v2:') && !str_contains(json_encode($rowA), $smtpFixture['accounts']['sendera']['password']) && $right($a, 508) !== null, 'Sender A without IMAP: own personal mailbox, password only encrypted');
check($db->fetchCol('SELECT action FROM mailboxlog WHERE mailboxid = ? ORDER BY id', [$a]) === ['created', 'sender_own'] && smtpControl(['op' => 'state'])['messages'] === [], 'Created and logged after a login without sending');
check(array_column(array_filter($boxes(508)->overview(), fn($box) => (int)$box['id'] === $a), 'status') === ['sendonly'] && !array_filter($boxes(503)->overview(), fn($box) => (int)$box['id'] === $a), 'Listed as sending only, for its owner only');
check(fails(fn() => $boxes(508)->createSender(['sendaddress' => 'vertrieb@firma.test'] + $account('sendera'), '127.0.0.1')) === 'MAIL_SENDER_ADDRESS_FOREIGN', 'One sender per address');
// B and D: personal IMAP mailboxes of 508 (B gets its own sender, D none); E has the profile's address.
$personalBox = static function (string $name, string $address) use ($db, $now, $fixture): int {
	$db->insert('mailbox', ['clientid' => 5, 'name' => $name, 'address' => $address, 'created' => $now, 'type' => 'personal', 'owneruserid' => 508, 'imaphost' => 'mail.test', 'imapport' => $fixture['ports']['main'],
		'imapsecurity' => 'tls', 'imapuser' => $address, 'credentialsource' => 'imap', 'syncenabled' => 0]);
	$id = (int)$db->lastInsertId();
	$db->insert('mailboxuser', ['clientid' => 5, 'mailboxid' => $id, 'userid' => 508, 'created' => $now]);
	return $id;
};
[$b, $d, $e] = [$personalBox('Lena B', 'lena.b@firma.test'), $personalBox('Lena D', 'lena.d@firma.test'), $personalBox('Lena', 'lena@firma.test')];
check(fails(fn() => $boxes(508)->saveSender($b, ['sendmode' => 'client'], '127.0.0.1')) === 'MAIL_SENDER_INVALID', 'Personal senders never use the tenant account');
check(fails(fn() => $boxes(503)->saveSender($b, ['sendmode' => 'own'] + $account('senderb'), '127.0.0.1')) === 'MAIL_NOT_FOUND/404' && fails(fn() => $admin()->saveSender($b, ['sendmode' => 'own'] + $account('senderb'), '127.0.0.1')) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $admin()->sender($b)) === 'MAIL_NOT_FOUND/404', 'Only the owner configures a personal sender, administrators neither');
$boxes(508)->saveSender($b, ['sendmode' => 'own', 'sendername' => 'Lena B'] + $account('senderb'), '127.0.0.1');
$view = $boxes(508)->sender($b);
check($view['address'] === 'lena.b@firma.test' && $view['problem'] === null && !$view['shared'] && $view['client'] === null && $view['conflicts'] === [] && !isset($view['smtpcredential']), 'Sender B as configured, without secrets');
check($problems($compose(508)->identities()) === ['user' => null, 'mailbox:' . $b => null, 'mailbox:' . $a => null, 'mailbox:' . $info => null], 'Profile, personal senders by name, then shared: ' . json_encode($problems($compose(508)->identities())));
check($compose(508)->prefill('new', null)['identity'] === 'user' && $compose(508)->prefill('new', null, 'mailbox:' . $a)['identity'] === 'mailbox:' . $a && str_contains($compose(508)->prefill('new', null, 'mailbox:' . $a)['body'], 'Vertrieb'), 'The profile stays the default; another sender only when chosen');
check($compose(503)->prefill('new', null)['identity'] === '' && $compose(503)->prefill('new', null, 'mailbox:' . $team)['identity'] === 'mailbox:' . $team, 'Without a usable profile account no shared sender is chosen because of its position');
$to = static fn(string $address) => ['recipients' => json_encode([['name' => '', 'address' => $address]])];
[$fromB, $fromD, $fromE, $fromInfo] = [$message($b, $to('lena.b@firma.test') + ['subject' => 'Frage an B', 'messageid' => 'b1@kunde.test']), $message($d, $to('lena.d@firma.test') + ['subject' => 'Frage an D']),
	$message($e, $to('lena@firma.test') + ['subject' => 'Frage an Lena']), $message($info, $to('info@firma.test') + ['subject' => 'Frage an Info'])];
$keys = static fn(int $source) => (fn(Mail_Service_Compose $c) => array_column($c->allowed('reply', $c->source($source)), 'key'))($compose(508));
check($keys($fromB) === ['mailbox:' . $b] && $compose(508)->prefill('reply', $fromB)['identity'] === 'mailbox:' . $b, 'Mailbox B answers as B only');
check($keys($fromE) === ['user'] && $compose(508)->prefill('reply', $fromE)['identity'] === 'user', 'A mailbox with the profile\'s address answers with the profile');
check($keys($fromD) === ['user', 'mailbox:' . $b, 'mailbox:' . $a] && $compose(508)->prefill('reply', $fromD)['identity'] === '', 'Without an assignment the author chooses among the personal senders');
check($keys($fromInfo) === ['mailbox:' . $info], 'Info answers as Info only');
$replyD = $compose(508)->prefill('reply', $fromD);
check(fails(fn() => $compose(508)->save(0, 0, ['kind' => 'reply', 'sourceid' => $fromD] + $replyD)) === 'MAIL_COMPOSE_SENDER_CHOOSE', 'No draft without a chosen sender');
check(fails(fn() => $compose(508)->save(0, 0, ['kind' => 'reply', 'sourceid' => $fromD, 'identity' => 'mailbox:' . $info] + $replyD)) === 'MAIL_COMPOSE_DENIED/403'
	&& fails(fn() => $compose(508)->save(0, 0, ['kind' => 'reply', 'sourceid' => $fromB, 'identity' => 'mailbox:' . $a] + $replyD)) === 'MAIL_COMPOSE_DENIED/403'
	&& fails(fn() => $compose(508)->save(0, 0, ['kind' => 'reply', 'sourceid' => $fromB, 'identity' => 'user'] + $replyD)) === 'MAIL_COMPOSE_DENIED/403', 'Neither Info nor another personal sender answers for B, Info never for D');
check(fails(fn() => $compose(503)->prefill('reply', $fromB)) === 'MAIL_NOT_FOUND/404', 'Other users never answer from a personal mailbox');
// Sending with A (no IMAP), B and, chosen for D, A; 509 only through a further personal sender C.
smtpControl(['op' => 'reset']);
$write = static function (int $user, array $input) use ($compose, $sender): array {
	$c = $compose($user);
	$draft = $c->save(0, 0, $input + ['recipients' => 'kunde@kunde.test', 'body' => '<p>Text</p>']);
	return $sender($user)->send($draft['id'], $draft['revision']);
};
$sentA = $write(508, ['kind' => 'new', 'identity' => 'mailbox:' . $a, 'subject' => 'Von A']);
$sentB = $write(508, ['kind' => 'reply', 'sourceid' => $fromB, 'identity' => 'mailbox:' . $b, 'subject' => 'Re: Frage an B']);
$sentD = $write(508, ['kind' => 'reply', 'sourceid' => $fromD, 'identity' => 'mailbox:' . $a, 'subject' => 'Re: Frage an D']);
$c = $boxes(509)->createSender(['sendaddress' => 'otto@firma.test'] + $account('senderc'), '127.0.0.1');
check($problems($compose(509)->identities()) === ['user' => 'missing', 'mailbox:' . $c => null] && $compose(509)->prefill('new', null)['identity'] === 'mailbox:' . $c
	&& (mailActor(509, 5) || true) && DEEC_Mail_Access::visible(new DEEC_Permission(Zend_Registry::get('User'))), 'Access with a further personal sender only, with navigation');
$sentC = $write(509, ['kind' => 'new', 'identity' => 'mailbox:' . $c, 'subject' => 'Von C']);
$messages = $received();
$from = array_map(static fn(array $message) => preg_match('/^From: .*<([^>]+)>/m', $message['raw'], $match) ? $match[1] : null, $messages);
check(array_column([$sentA, $sentB, $sentD, $sentC], 'state') === ['accepted', 'accepted', 'accepted', 'accepted'] && $from === ['vertrieb@firma.test', 'lena.b@firma.test', 'vertrieb@firma.test', 'otto@firma.test']
	&& array_column($messages, 'from') === $from, 'Each sent with its sender: ' . json_encode($from));
check(str_contains($messages[1]['raw'], 'In-Reply-To: <b1@kunde.test>') && array_map('intval', array_column([$sentA, $sentB, $sentD, $sentC], 'mailboxid')) === [$a, $b, $a, $c], 'Answer of B in its conversation; the sender is stored');
check($sentA['copystate'] === null && fails(fn() => $sender(503)->status((int)$sentA['id'])) === 'MAIL_NOT_FOUND/404' && $sender(508)->status((int)$sentA['id'])['id'] === $sentA['id'], 'No copy without IMAP; only the author sees the send');
// A problem of B never sends through A, the profile or Info; neither do withdrawn rights or a removed sender.
smtpControl(['op' => 'reset']);
$draftB = $compose(508)->save(0, 0, ['kind' => 'reply', 'sourceid' => $fromB, 'identity' => 'mailbox:' . $b, 'recipients' => 'nord@kunde.test', 'subject' => 'Re: Frage an B', 'body' => '<p>Zweite</p>']);
$db->update('mailbox', ['smtpuser' => $smtpFixture['accounts']['sendera']['user']], ['id = ?' => $b]);
check($problems($compose(508)->identities())['mailbox:' . $b] === 'sender_password' && fails(fn() => $sender(508)->send($draftB['id'], $draftB['revision'])) === 'MAIL_SENDER_PASSWORD'
	&& fails(fn() => $compose(508)->prefill('reply', $fromB)) === 'MAIL_COMPOSE_DENIED/403', 'Changed account of B: its password no longer counts, no other sender is used');
$db->update('mailbox', ['smtpuser' => $smtpFixture['accounts']['senderb']['user']], ['id = ?' => $b]);
$db->update('mailbox', ['sendaddress' => 'info@firma.test'], ['id = ?' => $b]);
check($problems($compose(508)->identities())['mailbox:' . $b] === 'shared_conflict' && fails(fn() => $sender(508)->send($draftB['id'], $draftB['revision'])) === 'MAIL_SENDER_SHARED_CONFLICT', 'A personal sender with Info\'s address never sends');
$db->update('mailbox', ['sendaddress' => 'lena.b@firma.test'], ['id = ?' => $b]);
$draftA = $compose(508)->save(0, 0, ['kind' => 'new', 'identity' => 'mailbox:' . $a, 'recipients' => 'nord@kunde.test', 'subject' => 'Rechte', 'body' => '<p>Rechte</p>']);
$db->update('permission', ['contacts' => json_encode(['contact' => ['view']])], ['userid = ?' => 508]);
check($problems($compose(508)->identities()) === ['user' => 'permission', 'mailbox:' . $b => 'permission', 'mailbox:' . $a => 'permission', 'mailbox:' . $info => null]
	&& fails(fn() => $sender(508)->send($draftA['id'], $draftA['revision'])) === 'MAIL_SENDER_PERMISSION' && fails(fn() => $sender(508)->send($draftB['id'], $draftB['revision'])) === 'MAIL_SENDER_PERMISSION', 'Without the send permission no personal sender sends');
$db->update('permission', ['contacts' => json_encode($sendSetup['contacts'])], ['userid = ?' => 508]);
$boxes(508)->remove($a);
check(!isset($problems($compose(508)->identities())['mailbox:' . $a]) && fails(fn() => $sender(508)->send($draftA['id'], $draftA['revision'])) === 'MAIL_SENDER_SEND_DENIED', 'A removed sender is gone, its draft is not sent by another one');
check(smtpControl(['op' => 'state'])['logins'] === 0 && $compose(508)->draft($draftA['id'])['mailboxid'] == $a && $compose(508)->draft($draftB['id'])['state'] === 'open', 'Nothing reached the server; drafts keep their sender and stay open');
check(Mail_Service_Compose::identityKey(['mailboxid' => null]) === 'user' && Mail_Service_Compose::identityKey(['mailboxid' => (string)$team]) === 'mailbox:' . $team, 'Stored drafts keep their meaning');

// --- 5.1: a request repeated after a lost answer stores nothing twice; a late save never brings a closed message back;
// a draft whose original was withdrawn keeps only the author's own text and files ---
$offC = $compose(503);
$offDraft = $offC->save(0, 0, ['kind' => 'new', 'identity' => 'mailbox:' . $team, 'subject' => 'Verbindung', 'body' => '<p>eins</p>']);
$offInput = ['subject' => 'Verbindung', 'body' => '<p>zwei</p>', 'identity' => 'mailbox:' . $team];
$offStored = $offC->save($offDraft['id'], 1, $offInput);
check($offC->save($offDraft['id'], 1, $offInput) === $offStored && $offC->save($offDraft['id'], 2, $offInput) === $offStored && (int)$offC->draft($offDraft['id'])['revision'] === 2
	&& $offC->current($offDraft['id'], 1, $offInput) === 2 && fails(fn() => $offC->save($offDraft['id'], 1, ['body' => '<p>drei</p>'] + $offInput)) === 'MAIL_DRAFT_CONFLICT/409',
	'A repeated save learns the revision holding its state and writes nothing; a different state of an older revision still conflicts');
$offTmp = tempnam(sys_get_temp_dir(), 'dw');
file_put_contents($offTmp, "%PDF-1.4\n% repeated\n%%EOF\n");
$offFile = $offC->upload($offDraft['id'], 2, 'Wiederholt.pdf', $offTmp);
check($offC->upload($offDraft['id'], 2, 'Wiederholt.pdf', $offTmp) === $offFile && count($offC->draft($offDraft['id'])['files']) === 1
	&& $offC->upload($offDraft['id'], 3, 'Andere.pdf', $offTmp)['revision'] === 4 && count($offC->draft($offDraft['id'])['files']) === 2, 'The same file repeated after a lost answer is attached once; another name is another file');
$offToken = Mail_Service_Compose::token();
$offForm = ['kind' => 'new', 'identity' => 'mailbox:' . $team, 'recipients' => 'nord@kunde.test', 'subject' => 'Spät', 'body' => '<p>gesendet</p>'];
$offSent = $offC->claim($offToken, $offForm);
smtpControl(['op' => 'reset']);
$sender(503)->send($offSent['id'], $offSent['revision']);
$offCount = static fn() => (int)$db->fetchOne('SELECT COUNT(*) FROM maildraft WHERE clientid = 5 AND userid = 503');
$offBefore = $offCount();
check(count($received()) === 1 && fails(fn() => $offC->claim($offToken, ['body' => '<p>später</p>'] + $offForm, false)) === 'MAIL_DRAFT_CLOSED/410' && $offCount() === $offBefore
	&& $offC->claim($offToken, ['body' => '<p>später</p>'] + $offForm)['state'] === 'copy' && $offCount() === $offBefore + 1, 'A late save of the script after sending brings nothing back; only the form itself keeps a different state as a new draft');
// Own text: what precedes the signature, without one what precedes the quote and its header; never the quote.
$offSignature = Mail_Service_Compose::signature('<p>Team Grüße</p>');
$offOwn = Mail_Service_Compose::ownText('<p>Eigene Antwort äöü</p>' . $offSignature . '<p>Am 1.12. schrieb Nord &lt;nord@kunde.test&gt;:</p><blockquote class="dw-quote"><p>Geheimer Originaltext</p></blockquote><p>Unten</p>');
check(str_contains($offOwn, 'Eigene Antwort äöü') && str_contains($offOwn, 'dw-signature') && str_contains($offOwn, 'Team Grüße') && !str_contains($offOwn, 'nord@kunde.test') && !str_contains($offOwn, 'Geheim'), 'Own text up to the signature: ' . $offOwn);
check(Mail_Service_Compose::ownText('<p>Ohne Signatur</p><p>Am 1.12. schrieb Nord:</p><blockquote class="dw-quote"><p>Geheim</p></blockquote>') === '<p>Ohne Signatur</p>'
	&& Mail_Service_Compose::ownText('<p>a</p><p>Am 1.12. schrieb Nord:</p><div><blockquote class="x dw-quote"><p>Geheim</p></blockquote></div>') === '<p>a</p>' && Mail_Service_Compose::ownText('<p>Nur eigen</p>') === '<p>Nur eigen</p>'
	&& Mail_Service_Compose::ownText('<p>Eigen</p><p>-------- Weitergeleitete Nachricht --------<br>Von: nord@kunde.test</p><div class="dw-quote"><p>Geheim</p></div>') === '<p>Eigen</p>', 'Without a signature the quote and its header are left out');
// A reply with an own file and a forward with the original's part; then the membership of Team ends.
$offSource = $message($team, ['subject' => 'Vertraulich', 'fromaddress' => 'nord@kunde.test', 'messageid' => 'offline1@kunde.test', 'bodyhtml' => '<p>Geheimer Originaltext</p>']);
$offReply = $offC->save(0, 0, ['kind' => 'reply', 'sourceid' => $offSource, 'identity' => 'mailbox:' . $team, 'recipients' => 'nord@kunde.test', 'subject' => 'AW: Vertraulich',
	'body' => '<p>Eigene Antwort</p>' . $offSignature . Mail_Service_Compose::quote($offC->source($offSource), 'reply')]);
$offReply = $offC->upload($offReply['id'], 1, 'Eigene Notiz.pdf', $offTmp);
$offForward = $offC->save(0, 0, ['kind' => 'forward', 'sourceid' => $withFile, 'identity' => 'mailbox:' . $team, 'recipients' => 'sued@kunde.test', 'subject' => 'WG: Unterlagen',
	'body' => '<p>Eigene Weiterleitung</p>' . Mail_Service_Compose::quote($offC->source($withFile), 'forward')]);
check(count($offC->draft($offForward['id'])['files']) === 1 && $offC->readable($offReply['id']) && $offC->readable($offDraft['id']), 'Both originals readable, the forward carries the original part');
$offMember = $db->fetchRow('SELECT * FROM mailboxuser WHERE clientid = 5 AND mailboxid = ? AND userid = 503', [$team]);
$db->delete('mailboxuser', ['clientid = 5', 'mailboxid = ?' => $team, 'userid = 503']);
$offList = array_column($compose(503)->drafts(), 'readable', 'id');
check(!$offC->readable($offReply['id']) && !$offC->readable($offForward['id']) && $offC->readable($offDraft['id']) && (int)$offList[$offReply['id']] === 0 && (int)$offList[$offForward['id']] === 0 && (int)$offList[$offDraft['id']] === 1,
	'Without the membership both originals are withdrawn in the list and for the draft; a new message is not affected');
check(fails(fn() => $compose(507)->adopt($offReply['id'], 2)) === 'MAIL_NOT_FOUND/404' && fails(fn() => $offC->adopt($offDraft['id'], 4)) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $offC->adopt($offReply['id'], 1)) === 'MAIL_DRAFT_CONFLICT/409', 'Only the author, only a withdrawn original, only the shown revision');
$offC->adopt($offReply['id'], 2);
$offC->adopt($offForward['id'], 1);
$offAdopted = $offC->draft($offReply['id']);
$offForwarded = $offC->draft($offForward['id']);
check($offAdopted['kind'] === 'new' && $offAdopted['sourceid'] === null && $offAdopted['subject'] === '' && $offAdopted['recipients'] === '' && (int)$offAdopted['revision'] === 3
	&& str_contains($offAdopted['body'], 'Eigene Antwort') && !str_contains($offAdopted['body'], 'Geheim') && !str_contains($offAdopted['body'], 'nord@kunde.test') && array_column($offAdopted['files'], 'filename') === ['Eigene Notiz.pdf']
	&& $offForwarded['files'] === [] && str_contains($offForwarded['body'], 'Eigene Weiterleitung') && !str_contains($offForwarded['body'], 'Unterlagen') && $offForwarded['kind'] === 'new',
	'Taken over as new messages: own text and own files only, nothing of the originals');
$db->insert('mailboxuser', $offMember);

// --- 5.4: the local lists page beyond 100 drafts and 20 sends; the files as sent come from the stored message only ---
$before = $compose(502)->draftCount();
$made = [];
for ($i = 1; $i <= 101; $i++) $made[] = $compose(502)->save(0, 0, ['kind' => 'new', 'identity' => 'user', 'recipients' => 'nord@kunde.test', 'subject' => 'Entwurf ' . $i, 'body' => '<p>' . $i . '</p>'])['id'];
$total = $before + 101;
$listed = array_merge(...array_map(fn(int $page) => array_column($compose(502)->drafts('open', $page), 'id'), range(1, (int)ceil($total / Mail_Service_Compose::DRAFTS_PAGE))));
check($compose(502)->draftCount() === $total && count($compose(502)->drafts()) === 100 && count($listed) === $total && count(array_unique($listed)) === $total && !array_diff($made, $listed)
	&& $compose(502)->drafts('open', 99) === [] && !array_intersect($made, array_column($compose(507)->drafts(), 'id')), 'All drafts reachable over the pages, each once, only the author\'s: ' . $total);
$sends = (new Mail_Service_Send($compose(503)))->sentCount();
$seeded = [];
$template = $db->fetchRow('SELECT e.* FROM emailmessage e JOIN mailsend s ON s.emailmessageid = e.id WHERE s.userid = 503 ORDER BY s.id LIMIT 1');
unset($template['id']);
for ($i = 1; $i <= 21; $i++) {
	$db->insert('emailmessage', array_replace($template, ['subject' => 'Versand ' . $i]));
	$db->insert('mailsend', ['clientid' => 5, 'userid' => 503, 'draftid' => $made[0], 'revision' => $i, 'fingerprint' => str_repeat('f', 64), 'mailboxid' => $team, 'kind' => 'new', 'emailmessageid' => (int)$db->lastInsertId(),
		'state' => 'accepted', 'messageid' => 'liste' . $i . '@mail.test', 'created' => $now]);
	$seeded[] = (int)$db->lastInsertId();
}
$s = new Mail_Service_Send($compose(503));
$pages = (int)ceil(($sends + 21) / Mail_Service_Send::RECENT_PAGE);
$listed = array_merge(...array_map(fn(int $page) => array_map('intval', array_column($s->recent($page), 'id')), range(1, $pages)));
check($s->sentCount() === $sends + 21 && count($s->recent()) === 20 && count(array_unique($listed)) === $sends + 21 && !array_diff($seeded, $listed) && (new Mail_Service_Send($compose(507)))->recent() !== $s->recent(),
	'All sends reachable over the pages, each once');
$admin()->member($team, 503, false, false);
check(!array_intersect($seeded, array_map('intval', array_column((new Mail_Service_Send($compose(503)))->recent(), 'id'))), 'Sends of a shared sender leave the list with the membership');
$admin()->member($team, 503, true, false, true, true);
foreach ($seeded as $id) $db->delete('mailsend', ['id = ?' => $id]);
foreach ($made as $id) $db->delete('maildraft', ['id = ?' => $id]);
// The files as handed over, read from the stored message: only the author, byte for byte, never a second copy.
$c = $compose(503);
$withFile = $c->save(0, 0, ['kind' => 'new', 'identity' => 'mailbox:' . $team, 'recipients' => 'nord@kunde.test', 'subject' => 'Mit Datei', 'body' => '<p>Datei</p>']);
$pdf = "%PDF-1.4\n% gesendet " . bin2hex(random_bytes(8)) . "\n%%EOF\n";
file_put_contents($tmp, $pdf);
$withFile = $c->upload($withFile['id'], $withFile['revision'], 'Angebot gesendet.pdf', $tmp);
$sentFile = $sender(503)->send($withFile['id'], $withFile['revision']);
$storage = static fn() => iterator_count(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work . '/files', FilesystemIterator::SKIP_DOTS)));
$filesBefore = $storage();
$files = $sender(503)->files((int)$sentFile['id']);
check($sentFile['state'] === 'accepted' && count($files) === 1 && $files[0]['filename'] === 'Angebot gesendet.pdf' && $files[0]['exact'] && $sender(503)->file((int)$sentFile['id'], 1)['content'] === $pdf,
	'The sent file from the stored message, byte for byte');
check(fails(fn() => $sender(507)->file((int)$sentFile['id'], 1)) === 'MAIL_NOT_FOUND/404' && fails(fn() => $sender(504)->files((int)$sentFile['id'])) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $sender(701, 7)->file((int)$sentFile['id'], 1)) === 'MAIL_NOT_FOUND/404' && fails(fn() => $sender(503)->file((int)$sentFile['id'], 2)) === 'MAIL_NOT_FOUND/404', 'Colleagues, readers, other tenants and other positions: not found');
$admin()->member($team, 503, false, false);
check(fails(fn() => $sender(503)->file((int)$sentFile['id'], 1)) === 'MAIL_NOT_FOUND/404', 'No longer after the membership ended');
$admin()->member($team, 503, true, false, true, true);
$raw = $db->fetchRow('SELECT rawpath FROM mailsend WHERE id = ?', [$sentFile['id']]);
$path = $work . '/' . $raw['rawpath'];
$original = file_get_contents($path);
file_put_contents($path, str_replace('Datei', 'Dat3i', $original));
check(fails(fn() => $sender(503)->file((int)$sentFile['id'], 1)) === 'MAIL_ORIGINAL_UNAVAILABLE/404', 'A changed stored message delivers nothing');
file_put_contents($path, $original);
check($storage() === $filesBefore, 'Read from the one stored message, no second file storage');

// A reply from the list (Mail_Service_Compose::quick(), P3): only with exactly one usable sender, which is never chosen for
// the author; bound to sender, recipients, subject, the original and its conversation; nothing is stored.
$listed = $message($team, ['subject' => 'Antwort aus der Liste', 'messageid' => 'list@kunde.test', 'fromaddress' => 'liste@kunde.test', 'replyto' => $addr('neu@kunde.test')]);
$c = $compose(503);
$drafts = (int)$db->fetchOne('SELECT COUNT(*) FROM maildraft');
$quick = $c->quick($c->source($listed), []);
check($quick['state'] === 'ready' && $quick['to'] === ['neu@kunde.test'] && $quick['newcomers'] === ['neu@kunde.test'] && preg_match('/^[0-9a-f]{64}$/D', $quick['bound'])
	&& $quick['values']['identity'] === 'mailbox:' . $team && str_starts_with($quick['values']['body'], '<p></p>') && (int)$db->fetchOne('SELECT COUNT(*) FROM maildraft') === $drafts, 'A reply from the list: one sender, Reply-To named as new, nothing stored');
check($c->quick($c->source($listed), [['id' => 99, 'fromaddress' => 'neu@kunde.test']])['bound'] !== $quick['bound'] && $c->quick($c->source($listed), [['id' => 99, 'fromaddress' => 'neu@kunde.test']])['newcomers'] === [],
	'A further entry of the conversation changes the binding; a known address is not new');
$two = new class extends Mail_Service_Compose {
	public function allowed(string $kind, ?array $source): array { return [...parent::allowed($kind, $source), ['key' => 'user', 'mailboxid' => null, 'address' => 'zweite@firma.test', 'name' => 'Zweite', 'signature' => '', 'problem' => null, 'conflict' => null]]; }
};
check($two->quick($c->source($listed), [])['state'] === 'editor', 'Two usable senders: only the editor answers, no sender is chosen');
check($compose(504)->quick($compose(504)->source($listed), [])['state'] === 'none', 'A reader without the send permission gets no reply in the list');
check(Mail_Service_Compose::replyText("<b>Hallo</b> & <script>x</script>\r\nBcc: chef@evil.test\0\x01\r\n\r\n\r\nGruß\t!") === '<p>&lt;b&gt;Hallo&lt;/b&gt; &amp; &lt;script&gt;x&lt;/script&gt;<br>Bcc: chef@evil.test</p><p>Gruß' . "\t" . '!</p>'
	&& fails(fn() => Mail_Service_Compose::replyText(" \x01\r\n ")) === 'MAIL_REPLY_TEXT_EMPTY' && fails(fn() => Mail_Service_Compose::replyText("a\xff")) === 'MAIL_COMPOSE_INVALID'
	&& fails(fn() => Mail_Service_Compose::replyText(str_repeat('a', Mail_Service_Compose::MAX_BODY))) === 'MAIL_COMPOSE_BODY_TOO_LONG', 'The text escaped, line breaks normalized, control characters removed, its length limited');
$open = $c->save(0, 0, ['kind' => 'reply', 'sourceid' => $listed] + $c->prefill('reply', $listed));
check($c->quick($c->source($listed), [])['state'] === 'draft' && (int)$c->quick($c->source($listed), [])['draft']['id'] === $open['id'], 'An open reply draft is continued in the editor, never overwritten');
$db->delete('maildraft', ['id = ?' => $open['id']]);

// Nothing of a password, ciphertext or private content reached a log or output of these checks.
$server = smtpControl(['op' => 'state']);
foreach ($secrets as $secret) check(!str_contains(json_encode($server['log']), $secret), 'SMTP log without secrets');
printf("Compose checks passed: %d\n", $checks);
