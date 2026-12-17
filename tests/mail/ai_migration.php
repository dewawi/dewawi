<?php

// AI hints across the update 1.2.0/018 -> 019/020, backup and restore, called by ai_migration.py in steps: "old" fills
// an installation at 018 (a shared mailbox with released hints and a waiting check, a personal mailbox with a stale
// mode, a foreign tenant), "upgraded" shows what is in effect after 019/020 before any company access exists, "setup"
// is the first own access of tenant 1 by its administrator, "release" lets the owner release the personal mailbox and
// request checks, "state" prints what each user gets (read-only), "restart" runs the worker of an isolated copy with a
// provider factory that fails on any provider it could open. Synthetic data and a synthetic key only; nothing is sent.
require __DIR__ . '/bootstrap.php';

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$db = Mail_Model_Database::adapter();
$step = $argv[1] ?? '';
$now = gmdate('Y-m-d H:i:s');
// Columns without default get a neutral value of their type, so the fixtures name only what the checks rely on.
$row = static function (string $table, array $values) use ($db): int {
	foreach ($db->fetchAll("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'", [$table]) as $column) {
		$values += [$column['COLUMN_NAME'] => match (true) { str_contains($column['DATA_TYPE'], 'int') || in_array($column['DATA_TYPE'], ['decimal', 'float', 'double'], true) => 0,
			in_array($column['DATA_TYPE'], ['date', 'datetime', 'timestamp'], true) => '2026-01-01 00:00:00', default => '' }];
	}
	$db->insert($table, $values);
	return (int)($values['id'] ?? $db->lastInsertId());
};
$message = static function (int $client, int $mailbox, string $subject) use ($row, $now): int {
	return $row('mailmessage', ['clientid' => $client, 'mailboxid' => $mailbox, 'sourcekey' => hash('sha256', $client . '/' . $mailbox . '/' . $subject), 'source' => 'imap', 'folder' => 'INBOX',
		'fromname' => 'Max Mustermann', 'fromaddress' => 'max@kunde.test', 'recipients' => '[]', 'subject' => $subject, 'receivedutc' => $now, 'bodytext' => $subject . ' – Bitte Preis und Lieferzeit',
		'parsestatus' => 'complete', 'rawpath' => 'files/mail/migration/' . hash('sha256', $subject), 'rawsize' => 1, 'rawsha256' => hash('sha256', $subject), 'created' => $now]);
};
$fails = static function (callable $run): string { try { $run(); return 'none'; } catch (Throwable $e) { return $e->getMessage() . '/' . $e->getCode(); } };
$service = static function (int $user, int $client = 1): Mail_Service_Mailbox { mailActor($user, $client, (int)in_array($user, [2201, 3201], true)); return new Mail_Service_Mailbox(); };
$inbox = static function (int $user, int $client = 1): Mail_Model_Inbox { mailActor($user, $client, (int)in_array($user, [2201, 3201], true)); return new Mail_Model_Inbox(); };
$jobs = static fn() => $db->fetchPairs('SELECT mailmessageid, CONCAT(state, \'/\', origin, \'/\', generation) FROM mailai ORDER BY mailmessageid');
$modes = static fn() => $db->fetchPairs('SELECT id, aimode FROM mailbox ORDER BY id');
$log = static fn() => array_map(static fn(array $entry) => implode('/', $entry), $db->fetchAll("SELECT mailboxid, action, actor FROM mailboxlog WHERE action LIKE 'ai\\_%' ORDER BY id"));
// The mode in effect for a member: stored modes count only with an active company access and, if personal, the release.
$effective = static fn(int $user, int $mailbox) => Mail_Service_Ai::mode(1, $service($user)->find($mailbox));
$utc = new DateTimeZone('UTC');

if ($step === 'old') {
	// Tenant 1: administrator 2201, Pia (2202) with her personal mailbox, Eva (2203) works in the shared mailbox "Info",
	// whose hints the administrator released under 018; tenant 3 is foreign with hints of its own.
	$db->query('INSERT IGNORE INTO client (id, parentid, company, activated) VALUES (1, 0, ?, 1), (3, 0, ?, 1)', ['Kältetechnik Test', 'Fremdmandant Test']);
	foreach ([2201 => ['admin', 1, 1], 2202 => ['pia', 1, 0], 2203 => ['eva', 1, 0], 3201 => ['fremd', 3, 1]] as $id => [$name, $client, $admin]) {
		$row('user', ['id' => $id, 'username' => 'migration-' . $name, 'password' => 'fixture', 'name' => ucfirst($name) . ' Test', 'admin' => $admin, 'clientid' => $client, 'activated' => 1, 'deleted' => 0]);
		$row('permission', ['userid' => $id, 'clientid' => $client, 'deleted' => 0, 'mail' => json_encode(['mailbox' => ['view', 'add', 'edit']])]);
	}
	$box = static function (int $id, int $client, string $name, string $type, ?int $owner, string $mode, array $members) use ($row, $db, $now): void {
		$row('mailbox', ['id' => $id, 'clientid' => $client, 'name' => $name, 'address' => strtolower($name) . '@firma.test', 'type' => $type, 'owneruserid' => $owner, 'imaphost' => 'mail.test', 'imapport' => 993,
			'imapsecurity' => 'tls', 'imapuser' => strtolower($name), 'aimode' => $mode, 'created' => $now]);
		foreach ($members as $user => $canWork) $db->insert('mailboxuser', ['clientid' => $client, 'mailboxid' => $id, 'userid' => $user, 'canwork' => $canWork, 'created' => $now]);
	};
	$box(1, 1, 'Info', 'shared', null, 'manual', [2203 => 1]);
	$db->insert('mailboxlog', ['clientid' => 1, 'mailboxid' => 1, 'action' => 'ai_manual', 'actor' => 2201, 'created' => $now]);
	// A stored mode without the owner's release (a copy or a manual change): never in effect.
	$box(2, 1, 'Pia', 'personal', 2202, 'auto', [2202 => 0]);
	$box(3, 3, 'Fremd', 'shared', null, 'auto', [3201 => 1]);
	$db->insert('mailboxlog', ['clientid' => 3, 'mailboxid' => 3, 'action' => 'ai_auto', 'actor' => 3201, 'created' => $now]);
	$ids = ['shared' => $message(1, 1, 'Anfrage Ventile'), 'personal' => $message(1, 2, 'Privat Pumpe'), 'foreign' => $message(3, 3, 'Fremde Anfrage')];
	foreach ([[1, 1, $ids['shared'], 'manual', 2203], [3, 3, $ids['foreign'], 'auto', null]] as [$client, $mailbox, $id, $origin, $user]) {
		$db->insert('mailai', ['clientid' => $client, 'mailboxid' => $mailbox, 'mailmessageid' => $id, 'rawsha256' => $db->fetchOne('SELECT rawsha256 FROM mailmessage WHERE id = ?', [$id]), 'origin' => $origin,
			'requestedby' => $user, 'state' => 'waiting', 'created' => $now, 'requested' => $now]);
	}
	$db->insert('mailaiusage', ['clientid' => 1, 'day' => gmdate('Y-m-d'), 'calls' => 2, 'inputtokens' => 200, 'outputtokens' => 40]);
	echo json_encode($ids), "\n";
	exit;
}

$ids = json_decode((string)($argv[2] ?? ''), true);
if (!is_array($ids)) throw new RuntimeException('Message IDs missing');

if ($step === 'upgraded') {
	// After 019/020 nothing is in effect until a company has its own access; the owner cannot release yet.
	$admin = (function () { mailActor(2201, 1, 1); return Admin_Service_Ai::current()->state(); })();
	echo json_encode(['modes' => $modes(), 'jobs' => $jobs(), 'log' => $log(),
		'effective' => ['shared' => $effective(2203, 1), 'personal' => $effective(2202, 2), 'setting' => $service(2202)->aiSetting($service(2202)->find(2))],
		'hint' => $inbox(2203)->hint($inbox(2203)->message($ids['shared'])), 'release' => $fails(fn() => $service(2202)->ai(2, 'manual', true)),
		'request' => $fails(fn() => $inbox(2203)->analyse($ids['shared'], false)),
		'admin' => ['source' => $admin['access']['source'], 'released' => array_column($admin['released'], 'name'), 'waiting' => $admin['waiting'], 'personal' => $admin['personal']],
		'status' => (new Mail_Service_AiWorker($db))->status()['tenants'] ?? null]), "\n";
	exit;
}

if ($step === 'setup') {
	// The first own access, a separate step of the administrator after the update: the shared mailboxes start from Aus.
	mailActor(2201, 1, 1);
	Admin_Service_Ai::current()->save(0, 'synthetic-migration-key-' . bin2hex(random_bytes(16)), true, '50');
	echo json_encode(['modes' => $modes(), 'jobs' => $jobs(), 'log' => $log(), 'access' => $db->fetchCol('SELECT action FROM mailaiaccesslog WHERE clientid = 1 ORDER BY id'),
		'effective' => ['shared' => $effective(2203, 1), 'personal' => $effective(2202, 2)]]), "\n";
	exit;
}

if ($step === 'release') {
	// The owner releases her mailbox (a confirmation first) and requests a check, the administrator releases "Info" again,
	// Eva requests the check dropped by the setup, and Pia starts the check of her two further existing messages.
	$refused = ['admin' => $fails(fn() => $service(2201)->ai(2, 'manual', true)), 'unconfirmed' => $fails(fn() => $service(2202)->ai(2, 'manual', false)),
		'foreign' => $fails(fn() => $service(3201, 3)->ai(2, 'manual', true))];
	$service(2202)->ai(2, 'manual', true);
	$service(2201)->ai(1, 'manual', true);
	$requested = [$inbox(2202)->analyse($ids['personal'], false), $inbox(2203)->analyse($ids['shared'], false)];
	$ids['bulk'] = [$message(1, 2, 'Privat Bestand 1'), $message(1, 2, 'Privat Bestand 2')];
	$offer = $inbox(2202)->bulkOffer(2, null, [], $utc);
	$started = $inbox(2202)->bulkStart(2, null, [], $utc, $offer['upto'], $offer['digest']);
	echo json_encode(['ids' => $ids, 'refused' => $refused, 'requested' => $requested, 'offer' => $offer['count'] ?? null, 'started' => $started, 'modes' => $modes(), 'jobs' => $jobs(), 'log' => $log()]), "\n";
	exit;
}

if ($step === 'state') {
	// What each user gets now; reads only.
	$admin = (function () { mailActor(2201, 1, 1); return Admin_Service_Ai::current()->state(); })();
	$hint = static fn(?array $hint) => $hint ? ['state' => $hint['job']['state'] ?? null, 'canrequest' => $hint['canrequest'], 'reader' => $hint['reader']] : null;
	echo json_encode(['modes' => $modes(), 'jobs' => $jobs(), 'log' => $log(), 'bulks' => $db->fetchAll('SELECT mailboxid, requestedby, state, total FROM mailaibulk ORDER BY id'),
		'owner' => ['mode' => $service(2202)->find(2)['aimode'], 'setting' => $service(2202)->aiSetting($service(2202)->find(2)), 'hint' => $hint($inbox(2202)->hint($inbox(2202)->message($ids['personal'])))],
		'editor' => $hint($inbox(2203)->hint($inbox(2203)->message($ids['shared']))),
		'others' => ['admin' => $fails(fn() => $inbox(2201)->message($ids['personal'])), 'editor' => $fails(fn() => $inbox(2203)->message($ids['personal'])), 'foreign' => $fails(fn() => $inbox(3201, 3)->message($ids['personal']))],
		'admin' => ['source' => $admin['access']['source'], 'active' => $admin['access']['active'], 'readable' => $admin['readable'], 'released' => array_column($admin['released'], 'name'), 'personal' => $admin['personal'],
			'waiting' => $admin['waiting'], 'today' => $admin['today']['calls'], 'log' => array_column($admin['log'], 'action')]]), "\n";
	exit;
}

if ($step === 'restart') {
	// The worker of an isolated copy: any provider it could open would send, so the factory refuses to hand one out.
	$opened = 0;
	$result = (new Mail_Service_AiWorker($db))->run(static function (int $client, array $access) use ($db, &$opened): ?DEEC_Ai_Provider {
		if (Mail_Service_Ai::provider($db, $client, (string)$access['keyid'])) { $opened++; throw new RuntimeException('A provider could be opened: it would send'); }
		return null;
	});
	echo json_encode(['result' => $result, 'opened' => $opened, 'jobs' => $jobs(), 'modes' => $modes(), 'stop' => Mail_Service_Ai::settings()['stop']]), "\n";
	exit;
}
throw new RuntimeException('Unknown step');
