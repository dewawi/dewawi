<?php

// The email an attachment filed with a record was taken from (RecordDocuments::upload() with a message, run.py, argument:
// the address of the router): only the ID of a message of the record's tenant the filer may read now is kept; the block
// links its date only for those who may read it now, others see that it came from an email and nothing else of it. The
// file stays when the message is gone. Synthetic mailboxes and messages only; nothing is fetched or sent.
require __DIR__ . '/bootstrap.php';
$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
	if (!$condition) { fwrite(STDERR, $message . "\n"); exit(1); }
	$checks++;
};
$address = $argv[1] ?? '';
if (!preg_match('#^http://127\.0\.0\.1:[0-9]+$#D', $address)) { fwrite(STDERR, "The router address is missing\n"); exit(1); }
$required = static function (string $table) use ($db): array {
	$values = [];
	foreach ($db->fetchAll("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'", [$table]) as $column) {
		$values[$column['COLUMN_NAME']] = str_contains($column['DATA_TYPE'], 'int') ? 0 : (in_array($column['DATA_TYPE'], ['date', 'datetime', 'timestamp'], true) ? '2026-01-01' : '');
	}
	return $values;
};

// Mailboxes: 4191 of tenant 41 with 4101 as member, 4192 of tenant 41 without, 4291 of tenant 42, 4391 of tenant 43 (4301).
foreach ([4191 => [41, [4101]], 4192 => [41, [4103]], 4291 => [42, [4201]], 4391 => [43, [4301]]] as $box => [$client, $members]) {
	$db->insert('mailbox', ['id' => $box, 'clientid' => $client, 'name' => 'Postfach ' . $box, 'address' => $box . '@mail.test', 'type' => 'shared', 'created' => '2026-12-01 08:00:00', 'deleted' => 0] + $required('mailbox'));
	foreach ($members as $user) $db->insert('mailboxuser', ['clientid' => $client, 'mailboxid' => $box, 'userid' => $user] + $required('mailboxuser'));
}
$message = static function (int $id, int $box, int $client, ?string $folder = 'INBOX') use ($db, $required): int {
	$db->insert('mailmessage', ['id' => $id, 'clientid' => $client, 'mailboxid' => $box, 'sourcekey' => hash('sha256', 'origin' . $id), 'source' => 'import', 'folder' => $folder,
		'subject' => 'Vertraulicher Betreff ' . $id, 'fromaddress' => 'absender' . $id . '@mail.test', 'fromname' => 'Geheimer Absender ' . $id, 'receivedutc' => '2026-12-03 09:30:00'] + $required('mailmessage'));
	return $id;
};
[$readable, $other, $foreign, $child, $hidden, $gone] = [$message(41901, 4191, 41), $message(41902, 4192, 41), $message(42901, 4291, 42), $message(43901, 4391, 43), $message(41903, 4191, 41, 'Archiv'), $message(41904, 4191, 41)];
$origin = static fn(int $version) => $db->fetchOne('SELECT mailmessageid FROM libraryversion WHERE id = ?', [$version]);
$mails = static fn(Application_Service_RecordDocuments $record) => array_column($record->all()['items'], 'mail', 'title');

libraryActor(4101);
$contact = Application_Service_RecordDocuments::open('contacts', 'contact', 4111);
$filed = $contact->upload('Lieferschein.txt', 'text/plain', 'aus der E-Mail', $readable);
$check($filed['result'] === 'added' && (int)$origin($filed['version']) === $readable, 'The message of a filed attachment is not kept: ' . json_encode($filed));
$check($contact->upload('Lieferschein.txt', 'text/plain', 'aus der E-Mail', $gone)['result'] === 'unchanged' && (int)$origin($filed['version']) === $readable, 'The same file again changes its source');
$corrected = $contact->upload('Lieferschein.txt', 'text/plain', 'korrigiert', $gone);
$check($corrected['result'] === 'version' && (int)$origin($corrected['version']) === $gone && (int)$origin($filed['version']) === $readable, 'A new version does not keep its own message');
// Not kept: a message of a mailbox the filer is not a member of, of another tenant, in a folder not released, an unknown one.
foreach (['Fremdes Postfach.txt' => $other, 'Anderer Mandant.txt' => $foreign, 'Archiv.txt' => $hidden, 'Unbekannt.txt' => 49999, 'Null.txt' => 0, 'Negativ.txt' => -1] as $name => $id) {
	$result = $contact->upload($name, 'text/plain', 'Inhalt ' . $name, $id);
	$check($result['result'] === 'added' && $origin($result['version']) === null, "A message the filer may not read is kept for $name");
}
$plain = $contact->upload('Hochgeladen.txt', 'text/plain', 'ohne E-Mail');
$check($origin($plain['version']) === null, 'An ordinary upload has a source');
$shown = $mails($contact);
$check($shown['Lieferschein'] === ['id' => $gone, 'received' => '2026-12-03 09:30:00'] && $shown['Hochgeladen'] === null && $shown['Fremdes Postfach'] === null,
	'The filer sees the source of the shown version: ' . json_encode($shown));

// A child tenant files a message of its own mailbox with a task of its parent: not kept, it is not of the task's tenant.
libraryActor(4301);
Zend_Registry::set('Client', ['id' => 43, 'parentid' => 41, 'modules' => ['tasks' => 41]]);
$check((new Mail_Service_Links())->sources([$child]) === [$child => '2026-12-03 09:30:00'], 'The child administrator does not read its own message');
$task = Application_Service_RecordDocuments::open('tasks', 'task', 4131);
$result = $task->upload('Aus dem Kindmandanten.txt', 'text/plain', 'Kind', $child);
$check($result['result'] === 'added' && $origin($result['version']) === null, 'A message of another tenant than the task\'s is kept');

// Who may not read the message sees only that the file came from an email; without the mail access at all the same.
libraryActor(4103);
$check($mails(Application_Service_RecordDocuments::open('contacts', 'contact', 4111))['Lieferschein'] === [], 'A user outside the mailbox learns more than the email origin');
libraryActor(4102);
$contact = Application_Service_RecordDocuments::open('contacts', 'contact', 4111);
Zend_Auth::getInstance()->clearIdentity();
$check(DEEC_Mail_Access::context() === null && $mails($contact)['Lieferschein'] === [], 'Without mail access the email origin fails or tells more');

// The block as rendered: the filer gets the date linked to the message, the others a neutral text; nobody the subject or sender.
$source = static fn(string $body) => preg_match_all('#<span[^>]*data-record-documents-mail.*?</span>#s', $body, $found) ? implode(' | ', $found[0]) : substr(strip_tags($body), 0, 300);
$block = static function (int $actor) use ($address): string {
	$body = file_get_contents($address . '/documents/record?actor=' . $actor . '&record=contacts/contact&recordid=4111', false, stream_context_create(['http' => ['header' => "X-Requested-With: XMLHttpRequest\r\n"]]));
	return $body === false ? '' : $body;
};
$filer = $block(4101);
$check(substr_count($filer, 'data-record-documents-mail') === 1 && str_contains($filer, 'href="/mail/index/message/id/' . $gone . '">Aus E-Mail vom 03.12.2026</a>'), 'The filer is not shown the linked date: ' . $source($filer));
$outside = $block(4103);
$check(substr_count($outside, 'data-record-documents-mail>Aus einer E-Mail übernommen</span>') === 1 && !str_contains($outside, '/mail/index/message') && !str_contains($outside, '03.12.2026'), 'A user outside the mailbox is shown more than the email origin: ' . $source($outside));
foreach ([$filer, $outside] as $body) $check(!preg_match('/Vertraulicher Betreff|Geheimer Absender|absender[0-9]+@/', $body), 'Subject or sender of a message reach the block');

// The message is gone later (removed with its mailbox here): the file stays, and its source says only that it came from an email.
$db->query('DELETE FROM mailboxuser WHERE mailboxid = 4191');
$db->query('DELETE FROM mailmessage WHERE mailboxid = 4191');
$db->query('DELETE FROM mailbox WHERE id = 4191');
libraryActor(4101);
$contact = Application_Service_RecordDocuments::open('contacts', 'contact', 4111);
$check($mails($contact)['Lieferschein'] === [] && $contact->file($corrected['use'])['filename'] === 'Lieferschein.txt', 'The file or its source is lost with the message');
$after = $block(4101);
$check(str_contains($after, 'data-record-documents-mail>Aus einer E-Mail übernommen</span>') && !str_contains($after, '/mail/index/message'), 'A removed message is still linked: ' . $source($after));

// Rows without a source and those of the library stay as they were.
$check((int)$db->fetchOne('SELECT COUNT(*) FROM libraryversion WHERE mailmessageid IS NOT NULL') === 2, 'More sources are kept than filed');
echo "PASS: $checks checks of the email source of filed attachments\n";
