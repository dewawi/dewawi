<?php

// Personal sending over port 465 (E3 3.2), run by port465.py inside a network namespace of its own where the synthetic
// SMTP server serves 127.0.0.1:465 with implicit TLS: argv[1] names its certificate (valid, wrongname, expired),
// argv[2] its control port. The profile's account (fixed 465/TLS) and a further personal sender on 465 send through the
// application's code, which verifies the certificate against the test CA; a wrong or expired certificate refuses the
// connection before any login. Tenant 5 of compose.php, users 520 and 521. Synthetic data only.
require __DIR__ . '/bootstrap.php';

[, $cert, $control] = $argv;
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
function fails(callable $run): string { try { $run(); return 'none'; } catch (Throwable $e) { return $e->getMessage() . ($e instanceof DomainException ? '' : '/' . $e->getCode()); } }
$smtp = static function (array $request) use ($control): array {
	$socket = stream_socket_client('tcp://127.0.0.1:' . $control, $errno, $error, 5);
	fwrite($socket, json_encode($request) . "\n");
	$response = json_decode(fgets($socket), true);
	fclose($socket);
	return $response;
};
$db = Mail_Model_Database::adapter();
$accounts = json_decode(file_get_contents($work . '/smtp-fixture.json'), true)['accounts'];
$compose = static function (int $user): Mail_Service_Compose { mailActor($user, 5); return new Mail_Service_Compose(); };
$mailboxes = static function (int $user): Mail_Service_Mailbox { mailActor($user, 5); return new Mail_Service_Mailbox(); };
$senderA = ['sendaddress' => 'vertrieb465@firma.test', 'sendername' => 'Vertrieb 465', 'smtphost' => 'mail.test', 'smtpport' => 465, 'smtpsecure' => 'ssl', 'smtpuser' => $accounts['senderd']['user'],
	'smtppass' => $accounts['senderd']['password']];

if ($cert === 'valid') {
	// 520 sends with the profile's account and a further personal sender; 521 only through a further personal sender.
	foreach ([520, 521] as $id) {
		$values = ['id' => $id, 'name' => 'Port ' . $id, 'email' => "port$id@firma.test", 'password' => 'fixture', 'clientid' => 5, 'admin' => 0, 'activated' => 1, 'deleted' => 0];
		// Required columns without a default get neutral values, as in compose.php.
		foreach ($db->fetchAll("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user' AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'") as $column)
			$values += [$column['COLUMN_NAME'] => str_contains($column['DATA_TYPE'], 'int') ? 0 : (in_array($column['DATA_TYPE'], ['date', 'datetime', 'timestamp'], true) ? '2026-01-01 00:00:00' : '')];
		$db->insert('user', $values);
		$db->insert('permission', ['userid' => $id, 'clientid' => 5, 'deleted' => 0, 'contacts' => json_encode(['contact' => ['view', 'add', 'edit']]), 'mail' => json_encode(['mailbox' => ['view', 'add', 'edit']])]);
	}
	$db->update('user', ['smtphost' => 'mail.test', 'smtpuser' => $accounts['profile']['user'], 'emailsender' => 'Profil 520'], ['id = ?' => 520]);
	$db->update('user', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'user', $db->fetchRow('SELECT * FROM user WHERE id = 520'), $accounts['profile']['password'])], ['id = ?' => 520]);
}
$send = static function (int $user, string $identity, string $subject) use ($compose): array {
	$c = $compose($user);
	$draft = $c->save(0, 0, ['kind' => 'new', 'identity' => $identity, 'recipients' => 'kunde465@kunde.test', 'subject' => $subject, 'body' => '<p>' . $subject . '</p>']);
	return (new Mail_Service_Send($c))->send($draft['id'], $draft['revision']);
};

$smtp(['op' => 'reset']);
if ($cert === 'valid') {
	// The further sender is tested on 465 before it is stored: login without any message.
	$a = $mailboxes(520)->createSender($senderA, '127.0.0.1');
	$state = $smtp(['op' => 'state']);
	check($state['logins'] === 1 && !$state['messages'] && !preg_grep('/^(MAIL|RCPT|DATA)/', $state['log']), 'Sender tested on 465 without sending: ' . json_encode($state['log']));
	$c = $mailboxes(521)->createSender(['sendaddress' => 'nur465@firma.test', 'smtpuser' => $accounts['senderc']['user'], 'smtppass' => $accounts['senderc']['password']] + $senderA, '127.0.0.1');
	$smtp(['op' => 'reset']);
	$profile = $send(520, 'user', 'Profil über 465');
	$further = $send(520, 'mailbox:' . $a, 'Weiterer Absender über 465');
	$only = $send(521, 'mailbox:' . $c, 'Nur weiterer Absender über 465');
	$state = $smtp(['op' => 'state']);
	check($profile['state'] === 'accepted' && $further['state'] === 'accepted' && $only['state'] === 'accepted', 'Sent over 465: ' . json_encode([$profile['state'], $further['state'], $only['state']]));
	$from = array_map(static fn(array $message) => preg_match('/^From: .*<([^>]+)>/m', base64_decode($message['data']), $match) ? $match[1] : null, $state['messages']);
	check($from === [$accounts['profile']['user'], 'vertrieb465@firma.test', 'nur465@firma.test'] && array_column($state['messages'], 'from') === $from && $state['logins'] === 3, 'Each with its own account and From: ' . json_encode($from));
	check(!str_contains(json_encode($state['log']), $accounts['profile']['password']) && !str_contains(json_encode([$profile, $further, $only]), $accounts['senderd']['password']), 'No password in logs or results');
	check($compose(521)->prefill('new', null)['identity'] === 'mailbox:' . $c, 'Only further sender preselected when the profile has none');

	// The profile's account to its own address with the signature, and an answer from the user's personal mailbox to
	// another address quoting an HTML message with an embedded logo (multipart/related; type="text/html").
	$own = $accounts['profile']['user'];
	$db->update('user', ['emailsignature' => '<p>Viele Grüße<br>Profil 520</p>'], ['id = ?' => 520]);
	$now = date('Y-m-d H:i:s');
	$db->insert('mailbox', ['clientid' => 5, 'name' => 'Profil 520', 'address' => $own, 'created' => $now, 'type' => 'personal', 'owneruserid' => 520, 'syncenabled' => 0]);
	$box = (int)$db->lastInsertId();
	$db->insert('mailboxuser', ['clientid' => 5, 'mailboxid' => $box, 'userid' => 520, 'created' => $now]);
	$logo = "From: Kunde <kunde465@kunde.test>\r\nTo: $own\r\nSubject: Testanfrage\r\nMessage-ID: <logo465@kunde.test>\r\nDate: Wed, 16 Dec 2026 10:00:00 +0100\r\nMIME-Version: 1.0\r\n"
		. "Content-Type: multipart/alternative; boundary=\"b1=_demo\"\r\n\r\n--b1=_demo\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nTextalternative\r\n--b1=_demo\r\n"
		. "Content-Type: multipart/related;\r\n boundary=\"b2=_demo\";\r\n type=\"text/html\"\r\n\r\n--b2=_demo\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
		. base64_encode('<p>Testantwort</p><img src="cid:test-logo" alt="Logo">') . "\r\n--b2=_demo\r\nContent-Type: image/png; name=\"logo.png\"\r\nContent-ID: <test-logo>\r\n"
		. "Content-Disposition: inline; filename=\"logo.png\"\r\nContent-Transfer-Encoding: base64\r\n\r\niVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGNgZGQEAAAKAARnd4kv\r\nAAAAAElFTkSuQmCC\r\n--b2=_demo--\r\n--b1=_demo--\r\n";
	$question = (new Mail_Service_Import($db, 0))->import(5, $box, $logo)['id'];
	$smtp(['op' => 'reset']);
	$c = $compose(520);
	$fresh = $c->prefill('new', null);
	$draft = $c->save(0, 0, ['kind' => 'new', 'identity' => 'user', 'recipients' => $own, 'subject' => 'An mich selbst', 'body' => '<p>Notiz</p>' . $fresh['body']]);
	$self = (new Mail_Service_Send($c))->send($draft['id'], $draft['revision']);
	$answer = $c->prefill('reply', $question, 'user');
	$draft = $c->save(0, 0, ['kind' => 'reply', 'sourceid' => $question, 'identity' => 'user', 'recipients' => 'andere465@kunde.test'] + array_intersect_key($answer, ['subject' => 1, 'body' => 1]));
	$reopened = $c->draft($draft['id'])['body'];
	$reply = (new Mail_Service_Send($c))->send($draft['id'], $draft['revision']);
	$state = $smtp(['op' => 'state']);
	$sent = array_map(static fn(array $message) => DEEC_Mail_Parser::parse(base64_decode($message['data'])), $state['messages']);
	$raw = static fn(string $text) => (bool)preg_match('/b2=_demo|Content-(Type|Transfer-Encoding|ID):|iVBORw0KGgo|PHA\+VGVzdGFudHdvcnQ/i', $text);
	check($self['state'] === 'accepted' && $reply['state'] === 'accepted' && count($state['messages']) === 2 && array_column($state['messages'], 'to') === [[$own], ['andere465@kunde.test']]
		&& $db->fetchOne('SELECT COUNT(*) FROM mailsend WHERE id IN (?, ?) AND handoff IS NOT NULL', [$self['id'], $reply['id']]) == 2, 'Profile to itself with signature and an answer to another address, each accepted once: ' . json_encode([$self['state'], $self['error'], $reply['state'], $reply['error']]));
	check(str_contains((string)$sent[0]['html'], 'Viele Grüße') && str_contains((string)$sent[0]['html'], 'Notiz'), 'Signature in the message to the own address');
	check(str_contains($answer['body'], 'Testantwort') && str_contains($reopened, 'Testantwort') && str_contains((string)$sent[1]['html'], 'Testantwort') && str_contains((string)$sent[1]['text'], 'Testantwort')
		&& !$raw($answer['body']) && !$raw($reopened) && !$raw((string)$sent[1]['html']) && !$raw((string)$sent[1]['text']), 'Quote of the HTML part, never MIME boundaries, part headers or encoded content');

	// The message as sent cannot be stored (the send folder below files/mail is a link): nothing is handed over, the
	// draft stays editable and says why; after the correction a deliberate new send is accepted exactly once.
	$folder = $work . '/files/mail/' . (new DEEC_Directory())->getShortUrl(5) . '/send';
	rename($folder, $folder . '.kept');
	mkdir($work . '/elsewhere');
	symlink($work . '/elsewhere', $folder);
	$smtp(['op' => 'reset']);
	$draft = $c->save(0, 0, ['kind' => 'new', 'identity' => 'user', 'recipients' => $own, 'subject' => 'Ohne Ablage', 'body' => '<p>Ablage fehlt</p>' . $fresh['body']]);
	$stopped = (new Mail_Service_Send($c))->send($draft['id'], $draft['revision']);
	$state = $smtp(['op' => 'state']);
	$reopenedDraft = $c->draft($draft['id']);
	check($stopped['state'] === 'blocked' && $stopped['error'] === 'MAIL_SEND_STORAGE' && !$state['messages'] && !preg_grep('/^(MAIL|RCPT|DATA)/', $state['log'])
		&& $db->fetchOne('SELECT handoff FROM mailsend WHERE id = ?', [$stopped['id']]) === null && $reopenedDraft['state'] === 'open' && (int)$reopenedDraft['revision'] === $draft['revision'] + 1
		&& !glob($work . '/elsewhere/*'), 'Storage unavailable: stopped before the transport with its own message, draft editable: ' . json_encode([$stopped['state'], $stopped['error'], $state['log']]));
	unlink($folder);
	rename($folder . '.kept', $folder);
	$again = (new Mail_Service_Send($c))->send($draft['id'], $draft['revision'] + 1);
	$state = $smtp(['op' => 'state']);
	check($again['state'] === 'accepted' && count($state['messages']) === 1 && $again['id'] !== $stopped['id'], 'After the correction the new send is accepted once: ' . json_encode([$again['state'], count($state['messages'])]));
	echo "port 465 valid: $checks checks\n";
	exit;
}

// Another name or an expired certificate: refused in the handshake, before any login or message.
$a = (int)$db->fetchOne("SELECT id FROM mailbox WHERE clientid = 5 AND address = 'vertrieb465@firma.test'");
$stored = $db->fetchRow('SELECT smtphost, smtpport, smtpuser, smtpcredential, sendauthorized FROM mailbox WHERE id = ?', [$a]);
// Connection tests are limited per user and address: each refused certificate is tried from its own loopback address.
$remote = $cert === 'wrongname' ? '127.0.0.2' : '127.0.0.3';
$profile = $send(520, 'user', 'Profil ' . $cert);
$further = $send(520, 'mailbox:' . $a, 'Weiterer ' . $cert);
$state = $smtp(['op' => 'state']);
check(!in_array($profile['state'], Mail_Service_Send::SENT, true) && !in_array($further['state'], Mail_Service_Send::SENT, true) && $profile['state'] !== 'unclear' && $further['state'] !== 'unclear',
	'Certificate ' . $cert . ' refused: ' . json_encode([$profile['state'], $further['state']]));
check($state['logins'] === 0 && !$state['messages'] && !preg_grep('/^(AUTH|MAIL|RCPT|DATA)/', $state['log']), 'Nothing after the refused handshake: ' . json_encode($state['log']));
check($db->fetchOne('SELECT state FROM maildraft WHERE id = ?', [$profile['draftid']]) === 'open', 'Draft editable again: nothing can have been delivered');
check(fails(fn() => $mailboxes(520)->createSender(['sendaddress' => 'neu-' . $cert . '@firma.test'] + $senderA, $remote)) === 'MAIL_SENDER_TEST_FAILED'
	&& !$db->fetchOne('SELECT 1 FROM mailbox WHERE address = ?', ['neu-' . $cert . '@firma.test']), 'A new sender is not stored after a refused certificate');
check(fails(fn() => $mailboxes(520)->saveSender($a, ['sendmode' => 'own', 'test' => '1', 'smtppass' => ''] + $senderA, $remote)) === 'MAIL_SENDER_TEST_FAILED'
	&& $db->fetchRow('SELECT smtphost, smtpport, smtpuser, smtpcredential, sendauthorized FROM mailbox WHERE id = ?', [$a]) == $stored, 'A stored sender stays unchanged');
echo "port 465 $cert: $checks checks (profile {$profile['state']}, further sender {$further['state']})\n";
