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
