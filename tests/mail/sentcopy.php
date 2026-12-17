<?php

// The copy of a sent message in Sent (E3-10, E3-11) against a provider that stores copies itself, at fixed moments
// (tests/mail/smtp_server.py `provider`), with the synthetic IMAP server. Every case counts the server copies with a
// second, independent reading connection (tests/mail/imap_reader.py, Python's imaplib) besides the worker's APPEND log,
// and records SMTP messages, APPENDs, server copies and ERP history entries. Tenant 9 only; synthetic data only.
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/imap_helpers.php';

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
$row = static function (string $table, array $values) use ($db): int {
	foreach ($db->fetchAll("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'", [$table]) as $column) {
		$values += [$column['COLUMN_NAME'] => match (true) { str_contains($column['DATA_TYPE'], 'int') || in_array($column['DATA_TYPE'], ['decimal', 'float', 'double'], true) => 0,
			in_array($column['DATA_TYPE'], ['date', 'datetime', 'timestamp'], true) => '2026-01-01 00:00:00', default => '' }];
	}
	$db->insert($table, $values);
	return (int)$db->lastInsertId();
};
$db->query('INSERT IGNORE INTO client (id, parentid, company, activated) VALUES (9, 0, ?, 1)', ['Kopie 9']);
$db->query('INSERT IGNORE INTO email_suppression_state (id, version) VALUES (1, 1)');
// 9611 writes from "Kopie"; 9612 administrates; 9613 is a member who only reads, with the right to see contacts.
$send = ['contacts' => ['contact' => ['view', 'add', 'edit']]];
foreach ([9611 => [0, $send], 9612 => [1, $send], 9613 => [0, ['contacts' => ['contact' => ['view']]]]] as $id => [$isAdmin, $rights]) {
	$row('user', ['id' => $id, 'name' => 'Kopie ' . $id, 'email' => "user$id@firma.test", 'password' => 'fixture', 'clientid' => 9, 'admin' => $isAdmin, 'activated' => 1, 'deleted' => 0]);
	$row('permission', ['userid' => $id, 'clientid' => 9, 'deleted' => 0] + array_map('json_encode', $rights));
}
$row('contact', ['id' => 9901, 'contactid' => 9901, 'catid' => 0, 'name1' => 'Kunde West GmbH', 'name2' => '', 'clientid' => 9, 'deleted' => 0]);
$row('email', ['module' => 'contacts', 'controller' => 'contact', 'parentid' => 9901, 'email' => 'west@kunde.test', 'password' => 'fixture', 'clientid' => 9, 'deleted' => 0]);
foreach (['composecopy', 'composeother'] as $name) imapControl(['op' => 'folders', 'mailbox' => $name, 'folders' => [['name' => 'INBOX'], ['name' => 'Sent', 'attributes' => ['\\Sent']], ['name' => 'Archiv']]]);
$db->insert('mailbox', ['clientid' => 9, 'name' => 'Kopie', 'address' => 'kopie@mail.test', 'created' => $now, 'type' => 'shared', 'imaphost' => 'mail.test', 'imapport' => $fixture['ports']['main'], 'imapsecurity' => 'tls',
	'imapuser' => $fixture['accounts']['composecopy']['user'], 'credentialsource' => 'imap', 'syncenabled' => 1]);
$box = (int)$db->lastInsertId();
// Puts the mailbox on an IMAP account (encrypted password and its authorization, as Mail_Service_Mailbox::save() does).
$account = static function (string $name, string $host = 'mail.test') use ($db, $box, $fixture): void {
	$db->update('mailbox', ['imaphost' => $host, 'imapuser' => $fixture['accounts'][$name]['user']] + DEEC_Mail_Credentials::encrypt($db, 9, $box, $fixture['accounts'][$name]['password']), ['id = ?' => $box]);
	$current = $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$box]);
	$db->update('mailbox', ['authfingerprint' => Mail_Service_Account::fingerprint($current, 'imap', Mail_Service_Account::own($current))], ['id = ?' => $box]);
};
$account('composecopy');
$admin = static function (): Mail_Service_Mailbox { mailActor(9612, 9, 1); return new Mail_Service_Mailbox(); };
$admin()->member($box, 9611, true, false, true, true);
$admin()->member($box, 9613, true, false);
$admin()->saveSender($box, ['sendmode' => 'own', 'sendaddress' => 'kopie@mail.test', 'sendername' => 'Kopie Firma', 'smtphost' => 'mail.test', 'smtpport' => $smtpFixture['port'], 'smtpsecure' => 'ssl',
	'smtpuser' => $smtpFixture['accounts']['second']['user'], 'smtppass' => $smtpFixture['accounts']['second']['password']], '127.0.0.1');
check($db->fetchOne('SELECT sendmode FROM mailbox WHERE id = ?', [$box]) === 'own', 'Sender of "Kopie" set up');

$sync = static function (array $flags = []) use ($db, $box): array {
	imapControl(['op' => 'reset']);
	imapControl(['op' => 'configure', 'listener' => 'main', 'flags' => $flags]);
	// The regular retrieval of every released folder is due (its interval passed).
	$db->update('mailbox', ['nextattempt' => null], ['id = ?' => $box]);
	$db->update('mailfolder', ['nextattempt' => null], ['mailboxid = ?' => $box]);
	try { return (new Mail_Service_Sync($db))->run(9, $box, microtime(true) + 60); }
	finally { imapControl(['op' => 'configure', 'listener' => 'main', 'flags' => []]); }
};
$discover = static function () use ($db, $box, $sync): void { $db->update('mailbox', ['syncrequested' => gmdate('Y-m-d H:i:s')], ['id = ?' => $box]); $sync(); };
$appends = static fn() => count(preg_grep('/^APPEND /', array_column(array_filter(imapControl(['op' => 'state'])['log'], fn($entry) => $entry['listener'] === 'main'), 'command')));
$fetched = static fn(int $uid) => count(preg_grep('/^UID FETCH ' . $uid . ' \(UID BODY\.PEEK\[\]\)$/', array_column(imapControl(['op' => 'state'])['log'], 'command')));
// Copies on the server, counted by Python's imaplib over its own connection: Message-ID => UIDs in the folder.
$reader = static function (string $folder, string $id, string $name = 'composecopy') use ($work): array {
	$output = shell_exec(implode(' ', array_map('escapeshellarg', ['python3', '-I', __DIR__ . '/imap_reader.py', $work, $name, $folder, $id])) . ' 2>&1');
	$result = json_decode((string)$output, true);
	if (!is_array($result)) throw new RuntimeException('Reader failed');
	return $result;
};
$provider = static fn(?array $provider) => smtpControl(['op' => 'configure', 'behaviour' => $provider ? ['provider' => $provider + ['control' => $fixture['control'], 'mailbox' => 'composecopy', 'folder' => 'Sent']] : []]);
$transport = "Received: from client.firma.test (127.0.0.1) by mail.test with ESMTPSA; Wed, 16 Dec 2026 10:00:00 +0000\r\nReturn-Path: <kopie@mail.test>\r\nBcc: geheim@kunde.test\r\nX-Provider-Id: 4711\r\n";
$compose = static function (int $user): Mail_Service_Compose { mailActor($user, 9, $user === 9612 ? 1 : 0); return new Mail_Service_Compose(); };
$write = static function (string $subject, array $extra = []) use ($compose, $box): array {
	$draft = $compose(9611)->save(0, 0, $extra + ['kind' => 'new', 'identity' => 'mailbox:' . $box, 'recipients' => 'west@kunde.test', 'subject' => $subject, 'body' => '<p>' . $subject . ' Inhalt</p>', 'targets' => ['contact:9901']]);
	return (new Mail_Service_Send($compose(9611)))->send($draft['id'], $draft['revision']);
};
$state = static fn(int $id) => $db->fetchRow('SELECT state, copystate, copyfolder, copyuidvalidity, copyuidnext, copyuid, copyattempts, mailmessageid, messageid FROM mailsend WHERE id = ?', [$id]);
$smtpCount = static fn() => count(smtpControl(['op' => 'state'])['messages']);
// SMTP submissions of one message (its Message-ID in the received bytes).
$smtpFor = static fn(array $send) => count(array_filter(smtpControl(['op' => 'state'])['messages'], fn($message) => str_contains(base64_decode($message['data']), 'Message-ID: <' . $send['messageid'] . '>')));
// History of contact 9901 for a user: entries of the merged history (sent attempts of the author and stored messages).
$history = static function (int $user): array {
	mailActor($user, 9);
	$links = new Mail_Service_Links();
	$zone = new DateTimeZone('UTC');
	$sends = $links->sends(['type' => 'contact', 'id' => 9901], '', null, null, $zone);
	$messages = $links->history(['type' => 'contact', 'id' => 9901], '', null, null, $zone);
	$ids = static fn(?Zend_Db_Select $select, string $column) => $select ? array_map('intval', Mail_Model_Database::adapter()->fetchCol($select->reset(Zend_Db_Select::COLUMNS)->columns($column))) : [];
	return ['send' => $ids($sends, 's.id'), 'mail' => $ids($messages, 'm.id')];
};
$entries = static function (int $user, array $send) use ($history, $db, $box): int {
	$found = $history($user);
	$copies = $db->fetchCol('SELECT id FROM mailmessage WHERE clientid = 9 AND mailboxid = ? AND messageid = ?', [$box, $send['messageid']]);
	return count(array_intersect($found['send'], [(int)$send['id']])) + count(array_intersect($found['mail'], array_map('intval', $copies)));
};
$report = [];
$record = static function (string $case, array $values) use (&$report): void { $report[$case] = $values; };

// Folders known, the Sent folder retrieved and released to the members.
$discover();
$sentFolder = $db->fetchRow("SELECT * FROM mailfolder WHERE mailboxid = ? AND name = 'Sent'", [$box]);
$admin()->folder($box, (int)$sentFolder['id'], true);
$sync();

// --- Case 1: the provider stores its own copy, the extra copy is off ---
$admin()->sentCopy($box, false, null);
$provider(['when' => 'accept', 'headers' => $transport]);
$smtpBefore = $smtpCount();
$one = $write('Fall eins', ['bcc' => 'geheim@kunde.test']);
check($one['state'] === 'accepted' && $one['copystate'] === null && $smtpCount() === $smtpBefore + 1, 'Case 1: sent once, no copy planned');
$sync();
$appended = $appends();
$sync();
$server = $reader('Sent', $one['messageid']);
$imported = $db->fetchRow("SELECT * FROM mailmessage WHERE mailboxid = ? AND folder = 'Sent' AND messageid = ?", [$box, $one['messageid']]);
check($appended === 0 && $appends() === 0 && count($server['ids'][$one['messageid']]) === 1 && $imported, 'Case 1: no APPEND by DEWAWI, the provider\'s copy retrieved as usual: ' . json_encode([$appended, $server, (bool)$imported, $one['messageid'], smtpControl(['op' => 'state'])['held'] ?? null]));
check($state($one['id'])['mailmessageid'] === null && !$db->fetchOne('SELECT 1 FROM mailmessagelink WHERE mailmessageid = ?', [$imported['id']]) && $entries(9611, $one) === 1,
	'Case 1: the provider copy appears once in the ERP history (the send), no assignment transferred without a copy being planned');
$record('1 provider stores, extra copy off', ['smtp' => $smtpFor($one), 'append' => 0, 'server copies' => count($server['ids'][$one['messageid']]), 'erp entries' => $entries(9611, $one)]);

// Privacy of the provider copy with its own Bcc field and transport fields: never shown, searched, quoted or forwarded.
$secret = 'geheim';
foreach (['recipients', 'cc', 'replyto', 'subject', 'bodytext', 'bodyhtml', 'searchtext', 'fromaddress', 'fromname'] as $field) check(!str_contains((string)$imported[$field], $secret), 'Bcc not stored in ' . $field);
check((int)$imported['attachmentcount'] === 0 && (int)$imported['seenatimport'] === 1, 'No attachment from the header, the copy stays read');
mailActor(9613, 9);
$inbox = new Mail_Model_Inbox();
$view = $inbox->message((int)$imported['id']);
check(!str_contains(json_encode($view), $secret) && $inbox->messages(null, 1, ['q' => $secret], null, $inbox->folder((int)$sentFolder['id']))['rows'] === [], 'Other members neither see nor find the Bcc recipient');
foreach (['reply', 'replyall', 'forward'] as $kind) check(!str_contains(json_encode($compose(9611)->prefill($kind, (int)$imported['id'])), $secret), 'No Bcc recipient in ' . $kind);
$raw = Mail_Model_Database::read((string)$imported['rawpath'], (int)$imported['rawsize'], (string)$imported['rawsha256']);
check(str_contains($raw, 'Bcc: geheim@kunde.test') && str_contains($raw, 'Received: from client.firma.test'), 'The protected original keeps the provider\'s fields unchanged');

// --- Case 2: a proven provider copy exists before the worker, the extra copy is on ---
$admin()->sentCopy($box, true, null);
$two = $write('Fall zwei', ['bcc' => 'geheim@kunde.test']);
check($two['copystate'] === 'pending' && $reader('Sent', $two['messageid'])['ids'][$two['messageid']] !== [], 'Case 2: the provider stored its copy before the worker ran');
$sync();
$after = $state($two['id']);
$server = $reader('Sent', $two['messageid']);
check($appends() === 0 && $after['copystate'] === 'done' && [(int)$after['copyuid']] === $server['ids'][$two['messageid']] && (int)$after['copyuidvalidity'] === $server['uidvalidity'],
	'Case 2: no further APPEND, the provider copy proven by its content: ' . json_encode([$after, $server]));
$sync();
$copy = $db->fetchRow("SELECT * FROM mailmessage WHERE mailboxid = ? AND folder = 'Sent' AND uid = ?", [$box, $after['copyuid']]);
check($appends() === 0 && count($reader('Sent', $two['messageid'])['ids'][$two['messageid']]) === 1 && (int)$state($two['id'])['mailmessageid'] === (int)$copy['id'], 'Case 2: exactly one server copy, matched later without a new APPEND');
check($db->fetchOne("SELECT 1 FROM mailmessagelink WHERE mailmessageid = ? AND targettype = 'contact' AND targetid = 9901", [$copy['id']]) && $entries(9611, $two) === 1 && !in_array((int)$two['id'], $history(9611)['send'], true),
	'Case 2: the copy carries the assignment and appears once in the history, instead of the send');
mailActor(9613, 9);
check(in_array((int)$copy['id'], $history(9613)['mail'], true) && !str_contains(json_encode((new Mail_Model_Inbox())->message((int)$copy['id'])), $secret), 'Case 2: members see the copy in the history, never its Bcc recipient');
$record('2 proven provider copy before the worker, extra copy on', ['smtp' => $smtpFor($two), 'append' => 0, 'server copies' => 1, 'erp entries' => $entries(9611, $two)]);

// Local source: a provider copy already stored in DEWAWI is compared without reading it from the server again.
$local = $write('Fall zwei lokal');
$db->update('mailsend', ['copystate' => 'wait'], ['id = ?' => $local['id']]);
$sync();
$stored = $db->fetchRow("SELECT id, uid FROM mailmessage WHERE mailboxid = ? AND folder = 'Sent' AND messageid = ?", [$box, $local['messageid']]);
$db->update('mailsend', ['copystate' => 'pending'], ['id = ?' => $local['id']]);
$sync();
check($stored && $state($local['id'])['copystate'] === 'done' && (int)$state($local['id'])['copyuid'] === (int)$stored['uid'] && $appends() === 0 && $fetched((int)$stored['uid']) === 0, 'Stored provider copy proven locally, not read again');
$provider(null);

// --- Case 3: the provider stores nothing; on: one confirmed APPEND, off: only the local record ---
$three = $write('Fall drei');
$sync();
$after = $state($three['id']);
$server = $reader('Sent', $three['messageid']);
check($appends() === 1 && $after['copystate'] === 'done' && $after['copyfolder'] === 'Sent' && $server['ids'][$three['messageid']] === [(int)$after['copyuid']], 'Case 3: one confirmed APPEND into Sent');
$sync();
check($appends() === 0 && count($reader('Sent', $three['messageid'])['ids'][$three['messageid']]) === 1 && $state($three['id'])['mailmessageid'] !== null && $entries(9611, $three) === 1, 'Case 3: matched later, not written again');
$record('3 provider stores nothing, extra copy on', ['smtp' => $smtpFor($three), 'append' => 1, 'server copies' => 1, 'erp entries' => $entries(9611, $three)]);
$admin()->sentCopy($box, false, null);
$threeOff = $write('Fall drei aus');
$sync();
mailActor(9611, 9);
$status = (new Mail_Service_Send($compose(9611)))->status((int)$threeOff['id']);
check($threeOff['copystate'] === null && $appends() === 0 && $reader('Sent', $threeOff['messageid'])['ids'][$threeOff['messageid']] === [] && $status['state'] === 'accepted' && $entries(9611, $threeOff) === 1,
	'Case 3 off: only the local record, nothing on the server');
$record('3 provider stores nothing, extra copy off', ['smtp' => $smtpFor($threeOff), 'append' => 0, 'server copies' => 0, 'erp entries' => $entries(9611, $threeOff)]);
$admin()->sentCopy($box, true, null);

// --- Case 4: the APPEND answer is lost, more than 200 other messages arrived first ---
imapControl(['op' => 'generate', 'mailbox' => 'composecopy', 'folder' => 'Sent', 'count' => 250, 'prefix' => 'Fremd']);
$four = $write('Fall vier');
// The server reports an outdated UIDNEXT, as when 250 messages of another client arrive while the copy is written.
fails(fn() => $sync(['append_drop' => true, 'uidnext_offset' => -250]));
$after = $state($four['id']);
check($after['copystate'] === 'append' && $appends() === 1, 'Case 4: answer lost, the copy stays to be searched');
$uids = $reader('Sent', $four['messageid']);
check(count($uids['ids'][$four['messageid']]) === 1 && $uids['ids'][$four['messageid']][0] - (int)$after['copyuidnext'] >= 250, 'Case 4: the copy lies behind more than 200 newer messages');
$sync();
$after = $state($four['id']);
check($appends() === 0 && $after['copystate'] === 'done' && [(int)$after['copyuid']] === $reader('Sent', $four['messageid'])['ids'][$four['messageid']], 'Case 4: found by its Message-ID and content, no second APPEND');
$record('4 lost APPEND answer behind 250 messages', ['smtp' => $smtpFor($four), 'append' => 1, 'server copies' => 1, 'erp entries' => $entries(9611, $four)]);
// The time budget ends during the search: nothing is decided, nothing written; the next run finishes it.
$budget = $write('Fall vier Zeit');
fails(fn() => $sync(['append_drop' => true]));
check($state($budget['id'])['copystate'] === 'append', 'Lost answer before the budget check');
imapControl(['op' => 'reset']);
imapControl(['op' => 'configure', 'listener' => 'main', 'flags' => ['delay' => 0.25]]);
$current = $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$box]);
$imap = DEEC_Mail_Imap::open('mail.test', (int)$current['imapport'], 'tls', ['deadline' => microtime(true) + 60]);
$imap->login($fixture['accounts']['composecopy']['user'], $fixture['accounts']['composecopy']['password']);
$counts = (new Mail_Service_SentCopy($db))->run($imap, $current, microtime(true) + 5.5);
$imap->logout();
imapControl(['op' => 'configure', 'listener' => 'main', 'flags' => []]);
check($state($budget['id'])['copystate'] === 'append' && $counts === ['copied' => 0, 'copyfailed' => 0] && $appends() === 0, 'Time budget ended: still to be searched, no APPEND, no state invented');
$sync();
check($state($budget['id'])['copystate'] === 'done' && $appends() === 0 && count($reader('Sent', $budget['messageid'])['ids'][$budget['messageid']]) === 1, 'Next run finishes the search');
// A refused search cannot show that no copy exists: unclear, no APPEND.
$refusedSearch = $write('Fall vier Suche');
$sync(['no_header_search' => true]);
check($state($refusedSearch['id'])['copystate'] === 'unclear' && $appends() === 0 && $reader('Sent', $refusedSearch['messageid'])['ids'][$refusedSearch['messageid']] === [], 'Refused search: unclear, nothing written');

// --- Case 5: late provider copy, duplicate Message-ID, changed content, moved copy, new UIDVALIDITY ---
// The provider stores only after DEWAWI's confirmed APPEND: two physical copies, never merged.
$provider(['when' => 'hold', 'headers' => $transport]);
$late = $write('Fall fünf spät');
$sync();
$after = $state($late['id']);
check($after['copystate'] === 'done' && $appends() === 1, 'Late provider: DEWAWI wrote its copy first');
check(smtpControl(['op' => 'release'])['released'] === 1, 'Provider stores its copy now');
$sync();
$server = $reader('Sent', $late['messageid'])['ids'][$late['messageid']];
$providerCopy = $db->fetchRow("SELECT id FROM mailmessage WHERE mailboxid = ? AND folder = 'Sent' AND messageid = ? AND uid <> ?", [$box, $late['messageid'], $after['copyuid']]);
check(count($server) === 2 && $appends() === 0 && (int)$state($late['id'])['copyuid'] === (int)$after['copyuid'] && $providerCopy && !$db->fetchOne('SELECT 1 FROM mailmessagelink WHERE mailmessageid = ?', [$providerCopy['id']])
	&& $entries(9611, $late) === 1, 'Late provider copy: two physical copies, the confirmed one stays matched, the other gets no assignment');
$record('5 provider stores after the confirmed APPEND', ['smtp' => $smtpFor($late), 'append' => 1, 'server copies' => 2, 'erp entries' => $entries(9611, $late)]);
// A copy with changed content and the same Message-ID: no identity, no APPEND.
$provider(['when' => 'accept', 'headers' => $transport, 'alter' => "\r\nVom Anbieter angehängt\r\n"]);
$altered = $write('Fall fünf verändert');
$sync();
$sync();
$alteredCopy = $db->fetchRow("SELECT id FROM mailmessage WHERE mailboxid = ? AND folder = 'Sent' AND messageid = ?", [$box, $altered['messageid']]);
check($state($altered['id'])['copystate'] === 'unclear' && $appends() === 0 && count($reader('Sent', $altered['messageid'])['ids'][$altered['messageid']]) === 1 && $state($altered['id'])['mailmessageid'] === null
	&& !$db->fetchOne('SELECT 1 FROM mailmessagelink WHERE mailmessageid = ?', [$alteredCopy['id']]) && $entries(9611, $altered) === 1, 'Changed content: unclear, no APPEND, no assignment transferred');
$record('5 provider copy with changed content', ['smtp' => $smtpFor($altered), 'append' => 0, 'server copies' => 1, 'erp entries' => $entries(9611, $altered)]);
// Two proven copies with the same Message-ID: no choice by chance.
$provider(['when' => 'hold', 'headers' => $transport]);
$twice = $write('Fall fünf doppelt');
$held = smtpControl(['op' => 'state'])['messages'];
imapControl(['op' => 'add', 'mailbox' => 'composecopy', 'folder' => 'Sent', 'data64' => base64_encode("Received: from relay.mail.test\r\n" . base64_decode(end($held)['data'])), 'flags' => ['\\Seen']]);
smtpControl(['op' => 'release']);
$sync();
check($state($twice['id'])['copystate'] === 'unclear' && $appends() === 0 && count($reader('Sent', $twice['messageid'])['ids'][$twice['messageid']]) === 2, 'Two candidates: unclear, no APPEND');
$record('5 two proven copies with one Message-ID', ['smtp' => $smtpFor($twice), 'append' => 0, 'server copies' => 2, 'erp entries' => $entries(9611, $twice)]);
$provider(null);
// The copy is moved to another folder by another client: its location stays, nothing is assigned anew.
$moved = $write('Fall fünf verschoben');
$sync();
$location = $state($moved['id']);
imapControl(['op' => 'move', 'mailbox' => 'composecopy', 'from' => 'Sent', 'to' => 'Archiv', 'uid' => (int)$location['copyuid']]);
$sync();
check($state($moved['id'])['copyuid'] === $location['copyuid'] && $appends() === 0 && $reader('Archiv', $moved['messageid'])['ids'][$moved['messageid']] !== [] && $reader('Sent', $moved['messageid'])['ids'][$moved['messageid']] === []
	&& !$db->fetchOne("SELECT 1 FROM mailmessage m JOIN mailmessagelink l ON l.mailmessageid = m.id WHERE m.mailboxid = ? AND m.folder = 'Archiv' AND m.messageid = ?", [$box, $moved['messageid']]), 'Moved copy: not written again, not assigned anew');
// New UIDVALIDITY after a lost answer: unclear, never matched by Message-ID.
$validity = $write('Fall fünf UIDVALIDITY');
fails(fn() => $sync(['append_drop' => true]));
imapControl(['op' => 'uidvalidity', 'mailbox' => 'composecopy', 'folder' => 'Sent', 'value' => 9090]);
$sync();
check($state($validity['id'])['copystate'] === 'unclear' && $appends() === 0 && $state($validity['id'])['mailmessageid'] === null, 'New UIDVALIDITY: unclear, no second APPEND, no assignment');
$discover();
// The target folder renamed while a copy waits: the old basis is not used.
$renamed = $write('Fall fünf Ordner');
imapControl(['op' => 'rename', 'mailbox' => 'composecopy', 'from' => 'Sent', 'to' => 'Gesendet']);
$discover();
check($state($renamed['id'])['copystate'] === 'skipped' && $appends() === 0, 'Renamed folder: not written');
imapControl(['op' => 'rename', 'mailbox' => 'composecopy', 'from' => 'Gesendet', 'to' => 'Sent']);
$discover();

// --- Case 6: option off, right withdrawn, account changed or folder ambiguous while a copy waits ---
$waiting = static function (string $subject) use ($write, $state): array { $sent = $write($subject); check($state($sent['id'])['copystate'] === 'pending', $subject . ' waits'); return $sent; };
$off = $waiting('Fall sechs aus');
$admin()->sentCopy($box, false, null);
$sync();
check($state($off['id'])['copystate'] === 'skipped' && $appends() === 0 && $reader('Sent', $off['messageid'])['ids'][$off['messageid']] === [], 'Switched off while waiting: not written');
$admin()->sentCopy($box, true, null);
$revoked = $waiting('Fall sechs Recht');
$admin()->sending($box, 9611, false, false);
$sync();
check($state($revoked['id'])['copystate'] === 'skipped' && $appends() === 0, 'Send right withdrawn while waiting: not written');
$admin()->sending($box, 9611, true, false);
$changed = $waiting('Fall sechs Konto');
$account('composeother');
$sync();
check($state($changed['id'])['copystate'] === 'skipped' && $appends() === 0 && $reader('Sent', $changed['messageid'], 'composeother')['ids'][$changed['messageid']] === [] && $reader('Sent', $changed['messageid'])['ids'][$changed['messageid']] === [],
	'Account changed while waiting: written neither into the new nor the old account');
$account('composecopy');
$host = $waiting('Fall sechs Server');
$account('composecopy', 'imap.provider.test');
$sync();
check($state($host['id'])['copystate'] === 'skipped' && $appends() === 0, 'Server name changed while waiting: not written');
$account('composecopy');
imapControl(['op' => 'folders', 'mailbox' => 'composecopy', 'folders' => [['name' => 'INBOX'], ['name' => 'Sent', 'attributes' => ['\\Sent']], ['name' => 'Gesendet', 'attributes' => ['\\Sent']], ['name' => 'Archiv']]]);
$ambiguous = $waiting('Fall sechs mehrdeutig');
$discover();
check($state($ambiguous['id'])['copystate'] === 'skipped' && $appends() === 0, 'Second Sent folder while waiting: no choice by chance');
$noTarget = $write('Fall sechs ohne Ziel');
check($noTarget['copystate'] === 'pending' && $noTarget['copyfolder'] === null, 'Several Sent folders: no target chosen');
$sync();
check($state($noTarget['id'])['copystate'] === 'missing' && $appends() === 0, 'Without a unique Sent folder: missing');
$admin()->sentCopy($box, true, (int)$sentFolder['id']);
$chosen = $write('Fall sechs gewählt');
$sync();
check($state($chosen['id'])['copystate'] === 'done' && $state($chosen['id'])['copyfolder'] === 'Sent' && $appends() === 1, 'An explicitly chosen folder is used');
imapControl(['op' => 'folders', 'mailbox' => 'composecopy', 'folders' => [['name' => 'INBOX'], ['name' => 'Sent', 'attributes' => ['\\Sent']], ['name' => 'Archiv']]]);
$discover();
$admin()->sentCopy($box, true, null);
mailActor(9611, 9);
foreach ([$off, $revoked, $changed, $host, $ambiguous] as $sent) {
	$status = (new Mail_Service_Send($compose(9611)))->status((int)$sent['id']);
	check($status['state'] === 'accepted' && $status['subject'] !== '' && $db->fetchOne('SELECT response FROM emailmessage WHERE id = ?', [$status['emailmessageid']]) === 'sent', 'The message stays traceable locally');
}
foreach (['off' => $off, 'right withdrawn' => $revoked, 'account changed' => $changed, 'server changed' => $host, 'second Sent folder' => $ambiguous] as $name => $sent)
	$record('6 ' . $name . ' while waiting', ['smtp' => $smtpFor($sent), 'append' => 0, 'server copies' => count($reader('Sent', $sent['messageid'])['ids'][$sent['messageid']]), 'erp entries' => $entries(9611, $sent)]);

// --- Refused copy: only the copy may be written again, by the author, never a new SMTP attempt ---
$refused = $write('Kopie abgelehnt');
for ($i = 0; $i < 3; $i++) $sync(['append_no' => true]);
check($state($refused['id'])['copystate'] === 'failed', 'Refused three times: failed');
$smtpBefore = $smtpCount();
check(fails(fn() => (new Mail_Service_Send($compose(9613)))->copyAgain((int)$refused['id'])) === 'MAIL_NOT_FOUND/404', 'Only the author may store it again');
check(fails(fn() => (new Mail_Service_Send($compose(9611)))->copyAgain((int)$three['id'])) === 'MAIL_NOT_FOUND/404', 'A stored copy is never written again');
(new Mail_Service_Send($compose(9611)))->copyAgain((int)$refused['id']);
check($state($refused['id'])['copystate'] === 'pending' && (int)$state($refused['id'])['copyattempts'] === 0 && $state($refused['id'])['state'] === 'accepted', 'Copy allowed again, send state unchanged');
$sync();
check($state($refused['id'])['copystate'] === 'done' && $appends() === 1 && $smtpCount() === $smtpBefore && count($reader('Sent', $refused['messageid'])['ids'][$refused['messageid']]) === 1, 'Stored once, no new SMTP attempt');

// --- Personal mailbox: only its owner switches the copy on; it goes to the own Sent folder only, as a message of the owner ---
$db->insert('mailbox', ['clientid' => 9, 'name' => 'Eigen', 'address' => 'eigen@mail.test', 'created' => $now, 'type' => 'personal', 'owneruserid' => 9611, 'imaphost' => 'mail.test', 'imapport' => $fixture['ports']['main'],
	'imapsecurity' => 'tls', 'imapuser' => $fixture['accounts']['composeother']['user'], 'credentialsource' => 'imap', 'syncenabled' => 1]);
$own = (int)$db->lastInsertId();
$db->insert('mailboxuser', ['clientid' => 9, 'mailboxid' => $own, 'userid' => 9611, 'created' => $now]);
$db->update('mailbox', DEEC_Mail_Credentials::encrypt($db, 9, $own, $fixture['accounts']['composeother']['password']), ['id = ?' => $own]);
$current = $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$own]);
$db->update('mailbox', ['authfingerprint' => Mail_Service_Account::fingerprint($current, 'imap', Mail_Service_Account::own($current))], ['id = ?' => $own]);
// Setting up the own sender needs the edit permission for mailboxes.
$db->update('permission', ['mail' => json_encode(['mailbox' => ['view', 'add', 'edit']])], ['userid = ?' => 9611, 'clientid = ?' => 9]);
$owner = static function (int $user = 9611): Mail_Service_Mailbox { mailActor($user, 9, $user === 9612 ? 1 : 0); return new Mail_Service_Mailbox(); };
$owner()->saveSender($own, ['sendmode' => 'own', 'sendaddress' => 'eigen@mail.test', 'sendername' => 'Eigen', 'smtphost' => 'mail.test', 'smtpport' => $smtpFixture['port'], 'smtpsecure' => 'ssl',
	'smtpuser' => $smtpFixture['accounts']['senderd']['user'], 'smtppass' => $smtpFixture['accounts']['senderd']['password']], '127.0.0.1');
$ownSync = static function () use ($db, $own): array {
	imapControl(['op' => 'reset']);
	$db->update('mailbox', ['nextattempt' => null], ['id = ?' => $own]);
	$db->update('mailfolder', ['nextattempt' => null], ['mailboxid = ?' => $own]);
	return (new Mail_Service_Sync($db))->run(9, $own, microtime(true) + 60);
};
$db->update('mailbox', ['syncrequested' => gmdate('Y-m-d H:i:s')], ['id = ?' => $own]);
$ownSync();
check(fails(fn() => $owner(9612)->sentCopy($own, true, null)) === 'MAIL_DENIED/403' && fails(fn() => $owner(9613)->sentCopy($own, true, null)) === 'MAIL_DENIED/403'
	&& $db->fetchOne('SELECT sentcopy FROM mailbox WHERE id = ?', [$own]) === '0', 'Personal: off by default; neither the administrator nor another user switches the copy on');
$owner()->sentCopy($own, true, null);
$provider(null);
$writeOwn = static function (string $subject) use ($compose, $own): array {
	$draft = $compose(9611)->save(0, 0, ['kind' => 'new', 'identity' => 'mailbox:' . $own, 'recipients' => 'west@kunde.test', 'subject' => $subject, 'body' => '<p>' . $subject . '</p>']);
	return (new Mail_Service_Send($compose(9611)))->send($draft['id'], $draft['revision']);
};
$personal = $writeOwn('Persönlich mit Kopie');
check($personal['state'] === 'accepted' && $personal['copystate'] === 'pending' && $personal['copyfolder'] === 'Sent', 'Personal: sent, copy planned for the own Sent folder: ' . json_encode($state($personal['id'])));
$ownSync();
$ownSync();
$copy = $db->fetchRow("SELECT id, workstate, folder FROM mailmessage WHERE mailboxid = ? AND messageid = ?", [$own, $personal['messageid']]);
check($state($personal['id'])['copystate'] === 'done' && count($reader('Sent', $personal['messageid'], 'composeother')['ids'][$personal['messageid']]) === 1
	&& $reader('Sent', $personal['messageid'])['ids'][$personal['messageid']] === [] && $copy && $copy['folder'] === 'Sent' && $copy['workstate'] === null
	&& !$db->fetchOne('SELECT 1 FROM mailai WHERE mailmessageid = ?', [$copy['id']]), 'Personal: one copy in the own Sent folder only, retrieved without work state or AI check');
$owner()->sentCopy($own, false, null);
$plain = $writeOwn('Persönlich ohne Kopie');
$ownSync();
check($plain['copystate'] === null && $reader('Sent', $plain['messageid'], 'composeother')['ids'][$plain['messageid']] === [], 'Personal, switched off: no copy');

// Content proof: the same fields and body with added transport fields only.
$message = "From: Kopie <kopie@mail.test>\r\nTo: west@kunde.test\r\nSubject: Probe\r\nMessage-ID: <p@mail.test>\r\n\r\nInhalt\r\n";
check(Mail_Service_SentCopy::proof($message, $transport . $message) && Mail_Service_SentCopy::proof($message, str_replace("Subject: Probe", "Subject:   Probe", $message)), 'Transport fields and white space accepted');
check(!Mail_Service_SentCopy::proof($message, $message . 'x') && !Mail_Service_SentCopy::proof($message, "Comments: x\r\n" . $message) && !Mail_Service_SentCopy::proof($message, str_replace('To: west', 'To: nord', $message))
	&& !Mail_Service_SentCopy::proof($message, str_replace("Subject: Probe\r\n", '', $message)), 'Changed body, other added fields, changed or missing fields are no proof');
check(Mail_Service_SentCopy::folder($db, 9, $box, null) === 'Sent', 'One Sent folder again');

file_put_contents($work . '/sentcopy-report.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo "PASS: $checks sent copy checks (6 cases with a second reading connection, and a personal mailbox)\n";
