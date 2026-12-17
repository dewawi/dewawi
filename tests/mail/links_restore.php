<?php

// Message assignments across upgrade, backup and restore (A16), called by links_restore.py in three steps:
// "old" fills a release 1.1.9 installation (before migrations 1.2.0/001-013), "links" grants the work right and stores
// confirmed shared and personal assignments plus a correction after the upgrade, "rights" prints what each user gets
// for the same quote, contact and message. Synthetic data in the disposable database of the calling script.
require __DIR__ . '/bootstrap.php';

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$db = Zend_Db_Table::getDefaultAdapter();
$mail = Mail_Model_Database::adapter();
$step = $argv[1] ?? '';
// Columns without default get a neutral value of their type, so the fixtures name only what the checks rely on.
$row = static function (string $table, array $values) use ($mail): int {
	foreach ($mail->fetchAll("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'", [$table]) as $column) {
		$values += [$column['COLUMN_NAME'] => match (true) { str_contains($column['DATA_TYPE'], 'int') || in_array($column['DATA_TYPE'], ['decimal', 'float', 'double'], true) => 0,
			in_array($column['DATA_TYPE'], ['date', 'datetime', 'timestamp'], true) => '2026-01-01 00:00:00', default => '' }];
	}
	$mail->insert($table, $values);
	return (int)($values['id'] ?? $mail->lastInsertId());
};
$message = static function (int $client, int $mailbox, string $subject, string $from, string $received) use ($row): int {
	return $row('mailmessage', ['clientid' => $client, 'mailboxid' => $mailbox, 'sourcekey' => hash('sha256', $client . '/' . $mailbox . '/' . $subject), 'source' => 'imap', 'folder' => 'INBOX',
		'fromname' => 'Max Mustermann', 'fromaddress' => $from, 'recipients' => '[]', 'subject' => $subject, 'receivedutc' => $received, 'bodytext' => $subject . ' – Guten Tag', 'parsestatus' => 'complete',
		'rawpath' => 'files/mail/restore/' . hash('sha256', $subject), 'rawsize' => 1, 'rawsha256' => hash('sha256', $subject), 'created' => $received]);
};

if ($step === 'old') {
	// Tenant 1 works with contacts, quotes and the shared mailbox "Info"; tenant 3 is foreign and knows the same address.
	$mail->query('INSERT IGNORE INTO client (id, parentid, company, activated) VALUES (1, 0, ?, 1), (3, 0, ?, 1)', ['Kältetechnik Test', 'Fremdmandant Test']);
	$editor = ['contacts' => ['contact' => ['view', 'add', 'edit']], 'sales' => ['quote' => ['view', 'edit']]];
	$viewer = ['contacts' => ['contact' => ['view']], 'sales' => ['quote' => ['view']]];
	// Anna handles requests, Lea reads "Info", Otto sees quotes without any mailbox, the administrator is no member,
	// Fritz works in the foreign tenant.
	foreach ([2001 => ['anna', 1, 0, $editor], 2002 => ['lea', 1, 0, $viewer], 2003 => ['otto', 1, 0, $viewer], 2004 => ['admin', 1, 1, $editor], 3001 => ['fritz', 3, 0, $editor]] as $id => [$name, $client, $admin, $rights]) {
		$row('user', ['id' => $id, 'username' => 'restore-' . $name, 'password' => 'fixture', 'name' => ucfirst($name) . ' Test', 'admin' => $admin, 'clientid' => $client, 'activated' => 1, 'deleted' => 0]);
		$row('permission', ['userid' => $id, 'clientid' => $client, 'deleted' => 0] + array_map('json_encode', $rights));
	}
	$row('contact', ['id' => 3001, 'contactid' => 31001, 'catid' => 0, 'name1' => 'Kälte & Söhne GmbH', 'name2' => '', 'clientid' => 1, 'deleted' => 0]);
	$row('contactperson', ['id' => 3011, 'parentid' => 3001, 'module' => 'contacts', 'controller' => 'contact', 'firstname' => 'Max', 'lastname' => 'Mustermann', 'clientid' => 1, 'deleted' => 0]);
	$row('email', ['module' => 'contacts', 'controller' => 'contactperson', 'parentid' => 3011, 'email' => 'max@kaelte.test', 'password' => 'fixture', 'clientid' => 1, 'deleted' => 0]);
	$row('quote', ['id' => 4001, 'quoteid' => 41123, 'contactid' => 31001, 'title' => 'Kühlzelle', 'billingname1' => 'Kälte & Söhne GmbH', 'quotedate' => '2026-11-20', 'state' => 105, 'total' => 1234.5, 'clientid' => 1, 'deleted' => 0]);
	// Sending history of the quote and of the contact, as the release stored it.
	foreach ([[8001, 4001, 'sales', 'quote', 'Ihr Angebot 41123', '2026-11-21 09:00:00'], [8002, 0, 'contacts', 'contact', 'Ihre Anfrage', '2026-11-19 09:00:00']] as [$id, $document, $module, $controller, $subject, $sent]) {
		$row('emailmessage', ['id' => $id, 'contactid' => 3001, 'documentid' => $document, 'module' => $module, 'controller' => $controller, 'sender' => 'info@kaelte-firma.test', 'recipient' => 'max@kaelte.test',
			'subject' => $subject, 'body' => 'Anbei', 'messagesent' => $sent, 'messagesentby' => 2001, 'response' => 'sent', 'clientid' => 1, 'deleted' => 0]);
	}
	$row('mailbox', ['id' => 1, 'clientid' => 1, 'name' => 'Info', 'address' => 'info@kaelte-firma.test', 'created' => '2026-11-01 08:00:00']);
	$row('mailbox', ['id' => 2, 'clientid' => 3, 'name' => 'Fremd', 'address' => 'info@fremd.test', 'created' => '2026-11-01 08:00:00']);
	foreach ([[1, 1, 2001], [1, 1, 2002], [3, 2, 3001]] as [$client, $box, $user]) $mail->insert('mailboxuser', ['clientid' => $client, 'mailboxid' => $box, 'userid' => $user, 'created' => '2026-11-01 08:00:00', 'createdby' => 2004]);
	echo json_encode(['request' => $message(1, 1, 'Rückfrage zu Angebot 41123', 'max@kaelte.test', '2026-11-22 09:00:00'), 'extra' => $message(1, 1, 'Nachtrag Maße Kühlzelle', 'max@kaelte.test', '2026-11-23 09:00:00'),
		'foreign' => $message(3, 2, 'Angebot 41123 beim Fremdmandanten', 'max@kaelte.test', '2026-11-22 10:00:00')]), "\n";
	exit;
}

$ids = json_decode((string)($argv[2] ?? ''), true);
if (!is_array($ids)) throw new RuntimeException('Message IDs missing');
$fails = static function (callable $run): string { try { $run(); return 'none'; } catch (Throwable $e) { return $e->getMessage() . '/' . $e->getCode(); } };
$as = static function (int $user, int $client = 1, int $admin = 0): Mail_Service_Links { mailActor($user, $client, $admin); return new Mail_Service_Links(); };
$state = static fn(int $user, int $id) => $as($user)->links($id)['state'];

if ($step === 'links') {
	// The administrator lets Anna work in "Info" (existing memberships read only after 1.2.0/011); Anna adds her own
	// mailbox; each runs through the regular services, which log what they change.
	mailActor(2004, 1, 1);
	(new Mail_Service_Mailbox())->permission(1, 2001, true);
	$row('mailbox', ['id' => 3, 'clientid' => 1, 'name' => 'Anna privat', 'address' => 'anna@kaelte-firma.test', 'type' => 'personal', 'owneruserid' => 2001, 'created' => '2026-12-01 08:00:00']);
	$mail->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => 3, 'userid' => 2001, 'canwork' => 1, 'created' => '2026-12-01 08:00:00', 'createdby' => 2001]);
	$personal = $message(1, 3, 'Privat: Angebot 41123', 'max@kaelte.test', '2026-12-02 09:00:00');
	$as(2001)->change($ids['request'], $state(2001, $ids['request']), Mail_Service_Links::keys(['quote:4001', 'contactperson:3011']), []);
	$as(2001)->change($ids['extra'], $state(2001, $ids['extra']), Mail_Service_Links::keys(['quote:4001', 'contact:3001']), []);
	$as(2001)->change($personal, $state(2001, $personal), Mail_Service_Links::keys(['quote:4001']), []);
	// The correction: the extra message belongs to the quote only.
	$as(2001)->change($ids['extra'], $state(2001, $ids['extra']), [], Mail_Service_Links::keys(['contact:3001']));
	// Refusals change nothing: the reader may not assign, the foreign tenant reaches neither message nor quote (also
	// as an editor of its own mailbox, for this check only).
	$mail->update('mailboxuser', ['canwork' => 1], ['clientid = ?' => 3, 'userid = ?' => 3001]);
	$refused = ['reader' => $fails(fn() => $as(2002)->change($ids['request'], $state(2002, $ids['request']), [], Mail_Service_Links::keys(['quote:4001']))),
		'foreign_message' => $fails(fn() => $as(3001, 3)->links($ids['request'])), 'foreign_target' => $fails(fn() => $as(3001, 3)->change($ids['foreign'], $as(3001, 3)->links($ids['foreign'])['state'], Mail_Service_Links::keys(['quote:4001']), [])),
		'other_tenant_message' => $fails(fn() => $as(2001)->links($ids['foreign']))];
	$mail->update('mailboxuser', ['canwork' => 0], ['clientid = ?' => 3, 'userid = ?' => 3001]);
	echo json_encode(['personal' => $personal, 'refused' => $refused]), "\n";
	exit;
}

if ($step === 'rights') {
	// What each user gets for the same quote, contact and messages; sources and subjects only, sorted as shown.
	$history = static function (int $user, int $client, int $admin, array $params): array {
		mailActor($user, $client, $admin);
		$result = (new Contacts_Model_Get())->communication($params);
		return array_map(fn(array $row) => $row['source'] . ': ' . $row['subject'], $result['rows'] ?? []);
	};
	$result = [];
	foreach (['owner' => [2001, 1, 0], 'reader' => [2002, 1, 0], 'no_mailbox' => [2003, 1, 0], 'admin' => [2004, 1, 1], 'foreign' => [3001, 3, 0]] as $role => [$user, $client, $admin]) {
		$targets = [];
		foreach (array_merge([$ids['request'], $ids['extra']], isset($ids['personal']) ? [$ids['personal']] : []) as $id) {
			try {
				mailActor($user, $client, $admin);
				$links = (new Mail_Service_Links())->links($id);
				$keys = array_map(fn(array $target) => $target['type'] . ':' . $target['id'], $links['targets']);
				sort($keys);
				$targets[$id] = ['targets' => $keys, 'canlink' => (bool)$links['canlink']];
			} catch (Throwable $e) { $targets[$id] = $e->getMessage() . '/' . $e->getCode(); }
		}
		$result[$role] = ['quote' => $history($user, $client, $admin, ['documentid' => 4001, 'module' => 'sales', 'controller' => 'quote', 'contactid' => 31001]),
			'contact' => $history($user, $client, $admin, ['contactid' => 3001]), 'messages' => $targets];
	}
	echo json_encode($result, JSON_UNESCAPED_UNICODE), "\n";
	exit;
}
throw new RuntimeException('Unknown step');
