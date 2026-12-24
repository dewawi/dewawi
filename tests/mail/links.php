<?php

// Assignments of stored messages to contacts and ERP objects (E2), on the service level with the real permission model:
// contact suggestions and ambiguity (A04), address roles (A05), contact capture (A06), every target type (A07), numbers
// and tenants (A08), read and change rights per role (A09), withdrawn rights and outdated views (A10), the merged history
// (A12), conversations (A13) and identity across server moves (A14). Synthetic data in the disposable mail database.
require __DIR__ . '/bootstrap.php';

// Worker process of the concurrency checks: one change at a common start time.
if (($argv[1] ?? '') === 'race') {
	[$user, $op, $id, $state] = [(int)$argv[3], $argv[4], (int)$argv[5], $argv[6]];
	mailActor($user, 1);
	@time_sleep_until((float)$argv[2]);
	try {
		$links = new Mail_Service_Links();
		echo match ($op) {
			'link' => $links->change($id, $state, Mail_Service_Links::keys([$argv[7]]), []) ? 'changed' : 'same',
			'create' => json_encode($links->create($id, $state, $argv[7], ['name1' => 'Parallel GmbH', 'firstname' => '', 'lastname' => '', 'parent' => 0, 'roles' => ['customer']])),
		};
	} catch (Throwable $exception) { echo $exception->getMessage() . '/' . $exception->getCode(); }
	exit;
}

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
function fails(callable $run): string { try { $run(); return 'none'; } catch (Throwable $e) { return $e->getMessage() . '/' . $e->getCode(); } }
$db = Zend_Db_Table::getDefaultAdapter();
$mail = Mail_Model_Database::adapter();
$now = gmdate('Y-m-d H:i:s');
$work = dirname(__DIR__, 2);

// Columns without default get a neutral value of their type, so the fixtures name only what the checks rely on.
$row = static function (string $table, array $values) use ($db): void {
	foreach ($db->fetchAll("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'", [$table]) as $column) {
		$values += [$column['COLUMN_NAME'] => match (true) { str_contains($column['DATA_TYPE'], 'int') || in_array($column['DATA_TYPE'], ['decimal', 'float', 'double'], true) => 0,
			in_array($column['DATA_TYPE'], ['date', 'datetime', 'timestamp'], true) => '2026-01-01 00:00:00', default => '' }];
	}
	$db->insert($table, $values);
};
// Tenants: 1 owns contacts and is the mail tenant, 2 is its child (shared contacts, own sales), 3 is foreign.
foreach ([1 => 0, 2 => 1, 3 => 0] as $client => $parent) $db->query('INSERT IGNORE INTO client (id, parentid, company, activated) VALUES (?, ?, ?, 1)', [$client, $parent, 'Tenant ' . $client]);
$db->query('INSERT IGNORE INTO increment (clientid, contactid, creditnoteid, deliveryorderid, invoiceid, purchaseorderid, quoteid, quoterequestid, reminderid, salesorderid) VALUES (1, 48000, 0, 0, 0, 0, 0, 0, 0, 0)');
$db->query('INSERT IGNORE INTO email_suppression_state (id, version) VALUES (1, 1)');
// Regular rights as the user administration grants them: shop inquiries (contacts/inquiry) are covered by contacts/contact.
$full = ['contacts' => ['contact' => ['view', 'add', 'edit']], 'sales' => ['quote' => ['view', 'edit'], 'salesorder' => ['view'], 'invoice' => ['view']],
	'purchases' => ['quoterequest' => ['view'], 'purchaseorder' => ['view']], 'processes' => ['process' => ['view']]];
// 1101 handles requests in "Info" and "Einkauf" and owns a personal mailbox; 1102 is a colleague in "Info"; 1103 only
// reads "Info"; 1104 administrates tenant 1 without membership; 1105 handles "Info" but may not see sales documents;
// 1106 sees quotes without any mailbox; 1107 handles "Info" with an isolated inquiry entry but no contact right; 1201
// works in the child tenant 2; 1301 in the foreign tenant 3.
$users = [1101 => [1, 0, $full], 1102 => [1, 0, $full], 1103 => [1, 0, ['contacts' => ['contact' => ['view']], 'sales' => ['quote' => ['view']]]], 1104 => [1, 1, $full],
	1105 => [1, 0, ['contacts' => ['contact' => ['view']]]], 1106 => [1, 0, ['contacts' => ['contact' => ['view']], 'sales' => ['quote' => ['view']]]],
	1107 => [1, 0, ['contacts' => ['inquiry' => ['view', 'edit']], 'sales' => ['quote' => ['view']]]], 1201 => [2, 0, $full], 1301 => [3, 0, $full]];
foreach ($users as $id => [$client, $admin, $rights]) {
	$row('user', ['id' => $id, 'name' => 'Links ' . $id, 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => 0]);
	$row('permission', ['userid' => $id, 'clientid' => $client, 'deleted' => 0] + array_map('json_encode', $rights));
}
// Contacts of tenant 1 (contact numbers 47001 to 47005), a deleted one and one of tenant 3 with a known address.
foreach ([[5001, 47001, 'Muster GmbH', 1, 0], [5002, 47002, 'Beispiel AG', 1, 0], [5003, 47003, 'Zweitfirma KG', 1, 0], [5004, 47004, 'Gelöscht GmbH', 1, 1], [5005, 47005, 'Lieferant GmbH', 1, 0],
	[5006, 5001, 'Nummer wie ID', 1, 0], [5901, 47001, 'Fremd GmbH', 3, 0]] as [$id, $number, $name, $client, $deleted]) {
	$row('contact', ['id' => $id, 'contactid' => $number, 'catid' => 0, 'name1' => $name, 'name2' => '', 'clientid' => $client, 'deleted' => $deleted]);
}
$row('contactrole', ['parentid' => 5005, 'role' => 'supplier', 'clientid' => 1, 'deleted' => 0]);
$row('contactrole', ['parentid' => 5001, 'role' => 'customer', 'clientid' => 1, 'deleted' => 0]);
$row('contactrole', ['parentid' => 5001, 'role' => 'supplier', 'clientid' => 1, 'deleted' => 0]);
$row('address', ['parentid' => 5001, 'module' => 'contacts', 'controller' => 'contact', 'type' => 'billing', 'street' => 'Hauptstraße 1', 'postcode' => '12345', 'city' => 'Musterstadt', 'clientid' => 1, 'deleted' => 0]);
$row('address', ['parentid' => 5003, 'module' => 'contacts', 'controller' => 'contact', 'type' => 'billing', 'street' => 'Nebenweg 2', 'postcode' => '54321', 'city' => 'Zweitort', 'clientid' => 1, 'deleted' => 0]);
foreach ([[5101, 5001, 'Max', 'Muster'], [5102, 5002, 'Erika', 'Beispiel'], [5103, 5004, 'Alt', 'Gelöscht']] as [$id, $parent, $first, $last]) {
	$row('contactperson', ['id' => $id, 'parentid' => $parent, 'module' => 'contacts', 'controller' => 'contact', 'firstname' => $first, 'lastname' => $last, 'clientid' => 1, 'deleted' => 0]);
}
foreach ([['contact', 5001, 'info@muster.test', 0], ['contactperson', 5101, 'max@muster.test', 0], ['contact', 5002, 'shared@zwei.test', 0], ['contact', 5003, 'shared@zwei.test', 0], ['contactperson', 5103, 'alt@geloescht.test', 0],
	['contact', 5001, 'gone@muster.test', 1], ['contact', 5005, 'vertrieb@lieferant.test', 0], ['contact', 5901, 'max@muster.test', 0]] as [$controller, $parent, $address, $deleted]) {
	$row('email', ['module' => 'contacts', 'controller' => $controller, 'parentid' => $parent, 'email' => $address, 'password' => 'fixture', 'clientid' => $controller === 'contact' && $parent === 5901 ? 3 : 1, 'deleted' => $deleted]);
}
// Documents: one quote number in two document types and three tenants, drafts, a deleted quote, objects without contact.
$doc = static function (string $table, array $values) use ($row): void { $row($table, $values + ['clientid' => 1, 'deleted' => 0, 'state' => 105]); };
// References: 6001 carries the number of quote 6002, 6002 and the foreign 6004 a project code, process 6501 a numeric one.
$doc('quote', ['id' => 6001, 'quoteid' => 47123, 'contactid' => 47001, 'title' => 'Kälteanlage Nord', 'billingname1' => 'Muster GmbH', 'quotedate' => '2026-12-01', 'reference' => '47124']);
$doc('quote', ['id' => 6002, 'quoteid' => 47124, 'contactid' => 47002, 'title' => 'Wartung', 'billingname1' => 'Beispiel AG', 'quotedate' => '2026-12-02', 'reference' => 'PRJ-4711']);
$doc('quote', ['id' => 6003, 'quoteid' => 47125, 'contactid' => 47001, 'title' => 'Alt', 'billingname1' => 'Muster GmbH', 'quotedate' => '2026-11-01', 'deleted' => 1]);
$doc('quote', ['id' => 6004, 'quoteid' => 47123, 'contactid' => 47001, 'title' => 'Fremd', 'billingname1' => 'Fremd GmbH', 'quotedate' => '2026-12-01', 'clientid' => 3, 'reference' => 'PRJ-4711']);
$doc('quote', ['id' => 6005, 'quoteid' => 47123, 'contactid' => 47001, 'title' => 'Kind', 'billingname1' => 'Muster GmbH', 'quotedate' => '2026-12-03', 'clientid' => 2]);
$doc('quote', ['id' => 6006, 'quoteid' => 0, 'contactid' => 47001, 'title' => 'Entwurf', 'billingname1' => 'Muster GmbH', 'quotedate' => null, 'state' => 100]);
$doc('salesorder', ['id' => 6101, 'salesorderid' => 47123, 'contactid' => 47001, 'title' => 'Auftrag Nord', 'billingname1' => 'Muster GmbH', 'salesorderdate' => '2026-12-05']);
$doc('invoice', ['id' => 6201, 'invoiceid' => 900, 'contactid' => 47002, 'title' => 'Rechnung', 'billingname1' => 'Beispiel AG', 'invoicedate' => '2026-12-06']);
$doc('purchaseorder', ['id' => 6301, 'purchaseorderid' => 3301, 'contactid' => 47005, 'title' => 'Verdichter', 'billingname1' => 'Lieferant GmbH', 'purchaseorderdate' => '2026-12-07']);
$doc('quoterequest', ['id' => 6401, 'quoterequestid' => 2201, 'contactid' => 47005, 'title' => 'Preisanfrage Verdichter', 'billingname1' => 'Lieferant GmbH', 'quoterequestdate' => '2026-12-04']);
$doc('process', ['id' => 6501, 'contactid' => 47001, 'title' => 'Projekt Nord', 'billingname1' => 'Muster GmbH', 'processdate' => '2026-12-01', 'reference' => '880512']);
$doc('task', ['id' => 6601, 'contactid' => 0, 'title' => 'Rückruf Kältetechnik', 'taskdate' => '2026-12-08']);
$row('shopinquirydata', ['id' => 6701, 'formid' => 1, 'shopid' => 1, 'token' => 'links-fixture', 'data' => '{}', 'status' => 'new', 'contactid' => 0, 'quoteid' => 0, 'clientid' => 1, 'created' => '2026-12-09 10:00:00', 'deleted' => 0]);
// A shop of the child tenant 2 whose customer is a contact of the parent tenant 1 (shared contacts).
$row('shopinquirydata', ['id' => 6702, 'formid' => 1, 'shopid' => 2, 'token' => 'links-child', 'data' => '{}', 'status' => 'new', 'contactid' => 5001, 'quoteid' => 0, 'clientid' => 2, 'created' => '2026-12-09 11:00:00', 'deleted' => 0]);
// Sent history of the quote (emailmessage, local times) with a failed and a blocked attempt.
foreach ([[8001, '2026-12-01 09:00:00', 'sent', 'accepted'], [8002, null, 'Connection refused', 'failed'], [8003, null, 'blocked', 'blocked']] as [$id, $sent, $response, $status]) {
	$row('emailmessage', ['id' => $id, 'contactid' => 47001, 'documentid' => 6001, 'module' => 'sales', 'controller' => 'quote', 'sender' => 'info@firma.test', 'recipient' => 'max@muster.test', 'subject' => 'Angebot 47123',
		'body' => 'Anbei das Angebot', 'clientid' => 1, 'messagesent' => $sent, 'messagesentby' => 1101, 'response' => $response, 'deliverystatus' => $status, 'deleted' => 0]);
}

// Mailboxes of tenant 1: "Info" and "Einkauf" (shared) and Anna's personal one; one of tenant 3.
$box = static function (array $values) use ($mail, $now): int { $mail->insert('mailbox', $values + ['clientid' => 1, 'created' => $now, 'type' => 'shared']); return (int)$mail->lastInsertId(); };
$info = $box(['name' => 'Info', 'address' => 'info@firma.test']);
$buy = $box(['name' => 'Einkauf', 'address' => 'einkauf@firma.test']);
$own = $box(['name' => 'Anna privat', 'address' => 'anna@firma.test', 'type' => 'personal', 'owneruserid' => 1101]);
$foreign = $box(['name' => 'Fremd', 'address' => 'info@fremd.test', 'clientid' => 3]);
$child = $box(['name' => 'Kind', 'address' => 'info@kind.test', 'clientid' => 2]);
foreach ([[$info, 1101, 1], [$buy, 1101, 1], [$own, 1101, 0], [$info, 1102, 1], [$info, 1103, 0], [$info, 1105, 1], [$info, 1107, 1]] as [$mailbox, $user, $canWork]) $mail->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $mailbox, 'userid' => $user, 'canwork' => $canWork, 'created' => $now]);
$mail->insert('mailboxuser', ['clientid' => 3, 'mailboxid' => $foreign, 'userid' => 1301, 'canwork' => 1, 'created' => $now]);
$mail->insert('mailboxuser', ['clientid' => 2, 'mailboxid' => $child, 'userid' => 1201, 'canwork' => 1, 'created' => $now]);
$mail->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $info, 'name' => 'Intern', 'syncenabled' => 0, 'created' => $now]);
$n = 0;
$message = static function (int $mailbox, array $values, int $client = 1) use ($mail, $now, &$n): int {
	$n++;
	$mail->insert('mailmessage', $values + ['clientid' => $client, 'mailboxid' => $mailbox, 'sourcekey' => hash('sha256', 'links' . $n), 'source' => 'import', 'folder' => 'INBOX', 'subject' => 'Nachricht ' . $n,
		'fromname' => '', 'fromaddress' => 'someone@extern.test', 'recipients' => json_encode([['name' => '', 'address' => 'info@firma.test']]), 'cc' => null, 'replyto' => null, 'bodytext' => 'Text ' . $n, 'searchtext' => 'Text ' . $n,
		'receivedutc' => gmdate('Y-m-d H:i:s', strtotime('2026-12-10 10:00:00 UTC') + $n * 60), 'parsestatus' => 'complete', 'rawpath' => 'files/mail/links/' . $n, 'rawsize' => 1, 'rawsha256' => str_repeat('e', 64), 'created' => $now]);
	return (int)$mail->lastInsertId();
};
$addr = static fn(string ...$list) => json_encode(array_map(fn($address) => ['name' => '', 'address' => $address], $list));
$request = $message($info, ['subject' => 'Rückfrage zu Angebot 47123', 'fromname' => 'Max Muster', 'fromaddress' => 'max@muster.test', 'messageid' => 'a@links.test', 'cc' => $addr('erika@beispiel.test', 'info@firma.test'),
	'replyto' => $addr('shared@zwei.test'), 'searchtext' => 'Rückfrage zu Angebot 47123 Kältetechnik']);
$unknown = $message($info, ['subject' => 'Anfrage Kühlung', 'fromname' => 'Neue Kundin', 'fromaddress' => 'Neu.Kundin+shop@neu.test']);
$ambiguous = $message($info, ['subject' => 'Invoice No. 900 – question', 'fromname' => 'Info Muster GmbH', 'fromaddress' => 'shared@zwei.test']);
$supplier = $message($buy, ['subject' => 'AW: Bestellung 3301', 'fromname' => 'Vertrieb', 'fromaddress' => 'vertrieb@lieferant.test', 'messageid' => 'd@links.test']);
$sent = $message($own, ['subject' => 'Re: Rückfrage zu Angebot 47123', 'fromaddress' => 'anna@firma.test', 'folder' => 'Sent', 'recipients' => $addr('max@muster.test', 'anna@firma.test', 'info@muster.test'),
	'messageid' => 'e@links.test', 'inreplyto' => 'a@links.test', 'threadreferences' => 'a@links.test']);
$reply = $message($info, ['subject' => 'Re: Re: Rückfrage zu Angebot 47123', 'fromname' => 'Max Muster', 'fromaddress' => 'max@muster.test', 'messageid' => 'f@links.test', 'inreplyto' => 'e@links.test', 'threadreferences' => 'a@links.test e@links.test']);
$hidden = $message($info, ['subject' => 'Intern: Angebot 47123', 'folder' => 'Intern', 'fromaddress' => 'max@muster.test']);
$deleted = $message($info, ['subject' => 'Frage', 'fromaddress' => 'alt@geloescht.test']);
$tricky = $message($info, ['subject' => 'Kundennummer 5001 und Angebot Nr. 47124', 'fromname' => 'Muster GmbH <info@muster.test>', 'fromaddress' => 'fake@phish.test']);
$task = $message($info, ['subject' => 'Rückruf erbeten', 'fromaddress' => 'someone@extern.test']);
$cycleA = $message($info, ['subject' => 'Kreis A', 'messageid' => 'x@links.test', 'inreplyto' => 'y@links.test', 'threadreferences' => 'y@links.test x@links.test']);
$cycleB = $message($info, ['subject' => 'Kreis B', 'messageid' => 'y@links.test', 'inreplyto' => 'x@links.test', 'threadreferences' => 'x@links.test y@links.test x@links.test']);
$foreignMessage = $message($foreign, ['subject' => 'Angebot 47123', 'fromaddress' => 'max@muster.test'], 3);
$childMessage = $message($child, ['subject' => 'Angebot 47123', 'fromaddress' => 'max@muster.test'], 2);

$as = static function (int $user, int $client = 1, int $admin = 0): Mail_Service_Links { mailActor($user, $client, $admin); return new Mail_Service_Links(); };
$inbox = static function (int $user, int $client = 1): Mail_Model_Inbox { mailActor($user, $client); return new Mail_Model_Inbox(); };
$ids = static fn(array $rows) => array_map('intval', array_column($rows, 'id'));
$keys = static fn(array $rows) => array_map(fn(array $row) => $row['type'] . ':' . $row['id'], $rows);
$state = static fn(int $user, int $id) => $as($user)->links($id)['state'];
$rows = static fn(string $table, int $id) => $db->fetchAll("SELECT * FROM $table WHERE mailmessageid = ? ORDER BY id", [$id]);
$protected = static fn() => [$mail->fetchAll('SELECT id, workstate, workuserid, workrevision, seenatimport, folder, uid FROM mailmessage ORDER BY id'), $mail->fetchAll('SELECT * FROM mailmessageuser ORDER BY clientid, mailmessageid, userid'),
	$db->fetchAll('SELECT * FROM quote ORDER BY id'), $db->fetchAll('SELECT * FROM salesorder ORDER BY id')];
$before = $protected();

// A04/A05: suggestions from the actual sender; CC and Reply-To only as labelled hints; own addresses never.
$message1 = $inbox(1101)->message($request);
$suggest = $as(1101)->suggestions($message1);
$byAddress = array_column($suggest['contacts'], null, 'address');
check(array_keys($byAddress) === ['max@muster.test', 'shared@zwei.test'] && $byAddress['max@muster.test']['role'] === 'from' && $byAddress['shared@zwei.test']['role'] === 'replyto', 'Sender suggested, reply-to only as hint, own address and unknown copy left out: ' . json_encode(array_keys($byAddress)));
check($keys($byAddress['max@muster.test']['targets']) === ['contactperson:5101'] && $byAddress['max@muster.test']['targets'][0]['name'] === 'Muster GmbH' && $byAddress['max@muster.test']['targets'][0]['detail'] === 'Max Muster', 'Unique contact person with company; foreign tenant address ignored');
check($keys($byAddress['shared@zwei.test']['targets']) === ['contact:5002', 'contact:5003'], 'Same address at two companies stays ambiguous');
check($keys($suggest['documents']) === ['quote:6001'] && $suggest['documents'][0]['number'] === '47123', 'Subject names the own quote only (not the child, foreign, deleted or other document type)');
check(isset($suggest['partners']['quote:6001']) && $suggest['partners']['quote:6001']['type'] === 'contactperson' && $suggest['partners']['quote:6001']['id'] === 5101, 'Quote and its customer offered together through the matching sender');
$plain = $as(1101)->suggestions($inbox(1101)->message($unknown));
check(count($plain['contacts']) === 1 && $plain['contacts'][0]['address'] === 'neu.kundin+shop@neu.test' && !$plain['contacts'][0]['known'] && !$plain['contacts'][0]['targets'] && !$plain['documents'], 'Unknown sender offered for creation, no plus-address merging');
$phish = $as(1101)->suggestions($inbox(1101)->message($tricky));
check($phish['contacts'][0]['address'] === 'fake@phish.test' && !$phish['contacts'][0]['targets'], 'A display name with a known address grants nothing');
check($keys($phish['documents']) === ['quote:6002', 'contact:5006'] && $phish['partners']['quote:6002']['id'] === 5002 && !isset($phish['partners']['contact:5006']), 'Contact number 5001 is the contact with that number, not the internal ID 5001: ' . json_encode([$keys($phish['documents']), $phish['partners']]));
$sentSuggest = $as(1101)->suggestions($inbox(1101)->message($sent));
check(array_column($sentSuggest['contacts'], 'address') === ['max@muster.test', 'info@muster.test'] && array_column($sentSuggest['contacts'], 'role') === ['to', 'to'], 'Sent mail suggests the external recipients, never the own address');
$deletedSuggest = $as(1101)->suggestions($inbox(1101)->message($deleted));
check($deletedSuggest['contacts'][0]['targets'] === [] && !$deletedSuggest['contacts'][0]['known'], 'Contact person of a deleted contact is not suggested');
check(Mail_Service_Links::hints('Quote #47123, invoice no. 900, PO 3301, RFQ: 2201, Aufgabe 6601 and Projekt 6501') === ['quoterequest' => [2201], 'quote' => [47123], 'purchaseorder' => [3301], 'salesorder' => [3301], 'invoice' => [900], 'process' => [6501], 'task' => [6601]], 'English and German subject hints: ' . json_encode(Mail_Service_Links::hints('Quote #47123, invoice no. 900, PO 3301, RFQ: 2201, Aufgabe 6601 and Projekt 6501')));
check(Mail_Service_Links::hints('Telefon 0711 47123 und Angebotsnummer') === [], 'Bare numbers are no hints');
$amb = $as(1101)->suggestions($inbox(1101)->message($ambiguous));
check($keys($amb['documents']) === ['invoice:6201'] && $amb['partners']['invoice:6201']['id'] === 5002, 'Ambiguous sender: the invoice offers its own customer, never another one');
$overlap = $as(1101)->search('', '47123');
check($keys($overlap) === ['quote:6001', 'salesorder:6101'], 'A number shared by two document types shows both with their type: ' . json_encode($keys($overlap)));
check($keys($as(1105)->search('', '47123')) === [] && $keys($as(1105)->suggestions($inbox(1105)->message($request))['documents']) === [], 'No sales documents for a user without sales permission');
check($keys($as(1101)->search('contact', 'Zweitort')) === ['contact:5003'] && $keys($as(1101)->search('contact', '47002')) === ['contact:5002'], 'Contacts found by place and contact number');
// DEEC references "document number/customer number" in subject or text, checked against the ERP: one document of that
// customer is suggested with the reference; the subject's document word picks one of several; several without it and a
// number of another customer suggest nothing and are named. Suggestions store nothing; rights apply as for every hint.
check(Mail_Service_Links::references('Ihr Zeichen: 47123/10045, Ref 47124 / 47002. Datum 20/12/2026, 2025/2026, Tel 0711/1234567, 12345/67890/11111, 12345/67890.5')
	=== [[47123, 10045], [47124, 47002]], 'References: two numbers of five or more digits, no dates, years, phone numbers or longer codes');
$refUnique = $message($info, ['subject' => 'Rückfrage', 'bodytext' => "Guten Tag,\nunser Zeichen 47124/47002, bitte um Rückruf."]);
$refWord = $message($info, ['subject' => 'Angebot 47123/47001']);
$refAmbiguous = $message($info, ['subject' => 'Ihr Zeichen 47123/47001']);
$refContra = $message($info, ['subject' => 'Angebot 47124/47001']);
$linksBefore = $db->fetchOne('SELECT COUNT(*) FROM mailmessagelink');
$ref = $as(1101)->suggestions($inbox(1101)->message($refUnique));
check($keys($ref['documents']) === ['quote:6002'] && $ref['documents'][0]['deec'] === '47124/47002' && $ref['partners']['quote:6002']['id'] === 5002 && $ref['references'] === [], 'Reference in the text: the quote of that customer, with its customer: ' . json_encode([$keys($ref['documents']), $ref['references']]));
$ref = $as(1101)->suggestions($inbox(1101)->message($refWord));
check($keys($ref['documents']) === ['quote:6001'] && $ref['documents'][0]['deec'] === '47123/47001' && $ref['references'] === [], 'Quote and order of the same number and customer: the document word picks the quote');
$ref = $as(1101)->suggestions($inbox(1101)->message($refAmbiguous));
check($ref['documents'] === [] && $ref['references'] === [['reference' => '47123/47001', 'reason' => 'ambiguous']], 'Several documents without a document word: nothing suggested, named as ambiguous');
$ref = $as(1101)->suggestions($inbox(1101)->message($refContra));
check($ref['documents'] === [] && $ref['references'] === [['reference' => '47124/47001', 'reason' => 'contradiction']], 'Number of another customer: the quote named in the subject is not offered either, named as contradiction: ' . json_encode([$keys($ref['documents']), $ref['references']]));
$ref = $as(1105)->suggestions($inbox(1105)->message($refUnique));
check($ref['documents'] === [] && $ref['references'] === [], 'Without the sales permission: no document and no note');
check($db->fetchOne('SELECT COUNT(*) FROM mailmessagelink') === $linksBefore && $rows('mailmessagelink', $refUnique) === [], 'Suggestions store nothing');
$mail->delete('mailmessage', $mail->quoteInto('id IN (?)', [$refUnique, $refWord, $refAmbiguous, $refContra]));
check($keys($as(1101)->search('process', 'Nord')) === ['process:6501'] && $keys($as(1101)->search('task', 'Rückruf')) === ['task:6601'] && $keys($as(1101)->search('inquiry', '6701')) === ['inquiry:6701'], 'Process by its project title, task and shop inquiry without a contact');
check($keys($as(1101)->search('', 'Nord')) === ['quote:6001', 'salesorder:6101', 'process:6501'] && $keys($as(1101)->search('', 'Verdichter')) === ['quoterequest:6401', 'purchaseorder:6301'], 'Text search over every permitted type: ' . json_encode($keys($as(1101)->search('', 'Nord'))));
check($keys($as(1101)->search('quote', 'Entwurf')) === ['quote:6006'] && $as(1101)->search('quote', 'Entwurf')[0]['number'] === null, 'A draft is found by title and shows no number');
$opened = array_column(array_merge($as(1101)->search('quote', 'Entwurf'), $as(1101)->search('quote', '47123')), 'link', 'id');
check(array_column($opened, 'action') === ['edit', 'view'] && !array_intersect(['state', 'completed', 'cancelled'], array_keys($as(1101)->search('quote', 'Entwurf')[0])),
	'An editor opens a draft for editing and an issued document in its read view, which keeps the way back');
// The reference field: found by a project code, by digits within it and as a purely numeric reference; an exact document
// number comes first and stays distinguishable from a reference with the same digits; other tenants' references stay out.
$hits = $as(1101)->search('', 'PRJ-4711');
check($keys($hits) === ['quote:6002'] && $hits[0]['reference'] === 'PRJ-4711' && (int)$hits[0]['number'] === 47124, 'A project code found only in the reference: ' . json_encode($keys($hits)));
check($keys($as(1101)->search('', '4711')) === ['quote:6002'] && $keys($as(1101)->search('', '880512')) === ['process:6501'] && $keys($as(1101)->search('process', '880512')) === ['process:6501'], 'Digits within a reference and a numeric reference');
$hits = $as(1101)->search('quote', '47124');
check($keys($hits) === ['quote:6002', 'quote:6001'] && (int)$hits[0]['number'] === 47124 && (int)$hits[1]['number'] === 47123 && $hits[1]['reference'] === '47124', 'Number before a reference with the same digits, both shown apart');
check($keys($as(1301, 3)->search('', 'PRJ-4711')) === ['quote:6004'] && $keys($as(1105)->search('', 'PRJ-4711')) === [], 'References of other tenants and without permission stay out');
check($keys($as(1101)->search('', '4712')) === [] && $keys($as(1101)->search('', 'RJ-47')) === ['quote:6002'], 'Digits match whole numbers in a reference, text matches parts');
$db->getProfiler()->setEnabled(true);
$queries = static function (string $query) use ($db, $as): int { $links = $as(1101); $db->getProfiler()->clear(); $links->search('', $query); return $db->getProfiler()->getTotalNumQueries(); };
check($queries('4711') === $queries('999999') && $queries('47124') === $queries('999999') && $queries('Nord') === $queries('Nichtsda'), 'One query per type, whatever the number of hits');
$db->getProfiler()->setEnabled(false);
check((int)$db->fetchOne('SELECT COUNT(*) FROM mailmessagelink') === 0, 'Searching stores no assignment');
// Shop inquiries with regular rights: the route contacts/inquiry is covered by contacts/contact; an isolated inquiry entry
// without the contact right grants nothing. The shop tenant and the contact tenant are resolved as the ERP does.
check($as(1101)->allowed('inquiry') && $as(1103)->allowed('inquiry') && !$as(1107)->allowed('inquiry'), 'Inquiries follow the contact right');
check($keys($as(1107)->search('inquiry', '6701')) === [] && $keys($as(1107)->search('', '6701')) === [], 'An isolated inquiry entry finds no inquiry');
check($as(1101)->action('inquiry') === 'edit' && $as(1103)->action('inquiry') === 'view' && $as(1103)->action('contact') === 'view' && $as(1101)->action('contact') === 'edit', 'Readers open inquiries and contacts in the read view');
mailActor(1201, 2);
Zend_Registry::set('Client', ['id' => 2, 'parentid' => 1, 'modules' => ['contacts' => 1, 'sales' => 2, 'shops' => 2]]);
$child = (new Mail_Service_Links())->search('inquiry', '6702');
check($keys($child) === ['inquiry:6702'] && $child[0]['name'] === 'Muster GmbH' && (int)$child[0]['contact'] === 5001 && $keys((new Mail_Service_Links())->search('inquiry', '6701')) === [], 'Shop tenant 2 with the contacts of tenant 1');
check($keys($as(1201, 2)->search('inquiry', '6702')) === [] && $keys($as(1301, 3)->search('inquiry', '6701')) === [] && $keys($as(1301, 3)->search('inquiry', '6702')) === [], 'No inquiries without the shop tenant or across tenants');

// A09: who may read and who may change.
check(!$as(1103)->links($request)['canlink'] && $as(1101)->links($request)['canlink'], 'A reader may not change, an editor may');
check(fails(fn() => $as(1104, 1, 1)->links($request)) === 'MAIL_NOT_FOUND/404', 'An administrator without membership has no access');
check(fails(fn() => $as(1102)->links($sent)) === 'MAIL_NOT_FOUND/404' && $as(1101)->links($sent)['canlink'], 'A personal message is its owner\'s only');
check(fails(fn() => $as(1101)->links($hidden)) === 'MAIL_NOT_FOUND/404', 'Messages of unreleased folders stay hidden');
check(fails(fn() => $as(1301, 3)->links($request)) === 'MAIL_NOT_FOUND/404' && fails(fn() => $as(1101)->links($foreignMessage)) === 'MAIL_NOT_FOUND/404', 'No access across tenants');
mailActor(1101, 1);
Zend_Registry::set('Client', ['id' => 2, 'parentid' => 1, 'modules' => ['contacts' => 1, 'items' => 1, 'sales' => 2]]);
check(fails(fn() => new Mail_Service_Links()) === 'MAIL_DENIED/403', 'A switched tenant grants no mailbox access');
check(fails(fn() => $as(1103)->change($request, $state(1103, $request), [['quote', 6001]], [])) === 'MAIL_LINK_DENIED/403', 'A reader cannot link');

// A07: link quote and customer together, every other target type, each on the version the user saw.
$s = $state(1101, $request);
check($as(1101)->change($request, $s, [['quote', 6001], ['contactperson', 5101]], []), 'Quote and contact person linked together');
check(!$as(1101)->change($request, $s, [['quote', 6001], ['contactperson', 5101]], []), 'A repeated click changes nothing');
check(fails(fn() => $as(1102)->change($request, $s, [['invoice', 6201]], [])) === 'MAIL_LINK_CONFLICT/409', 'A change on an outdated view is rejected');
$links = $as(1102)->links($request);
check($keys($links['targets']) === ['quote:6001', 'contactperson:5101'] && $links['canlink'], 'A colleague sees the same assignment');
check($keys($as(1103)->links($request)['targets']) === ['quote:6001', 'contactperson:5101'] && !$as(1103)->links($request)['canlink'], 'A reader sees the assignment without changing it');
check($keys($as(1105)->links($request)['targets']) === ['contactperson:5101'] && $as(1105)->links($request)['hidden'] === 1, 'Sales documents hidden and counted without sales permission');
check(fails(fn() => $as(1105)->change($request, $as(1105)->links($request)['state'], [['salesorder', 6101]], [])) === 'MAIL_NOT_FOUND/404', 'A target without permission cannot be linked');
check(fails(fn() => $as(1105)->change($request, $as(1105)->links($request)['state'], [], [['quote', 6001]])) === 'MAIL_NOT_FOUND/404', 'A hidden assignment cannot be removed');
check(fails(fn() => $as(1105)->change($request, $as(1105)->links($request)['state'], [['quote', 6001]], [])) === 'MAIL_NOT_FOUND/404', 'Adding a hidden target that is linked already does not reveal the link');
foreach ([[$supplier, [['purchaseorder', 6301], ['quoterequest', 6401], ['contact', 5005]]], [$task, [['task', 6601]]], [$unknown, [['inquiry', 6701], ['process', 6501]]], [$ambiguous, [['invoice', 6201], ['contact', 5002], ['salesorder', 6101]]]] as [$id, $targets]) {
	check($as(1101)->change($id, $state(1101, $id), $targets, []), 'Linked ' . json_encode($targets));
}
// The other side: the history of each linked record lists the message (contacts through their internal ID).
mailActor(1101, 1);
foreach ([[$supplier, 'purchaseorder', 6301], [$supplier, 'quoterequest', 6401], [$supplier, 'contact', 5005], [$task, 'task', 6601], [$unknown, 'inquiry', 6701], [$unknown, 'process', 6501],
	[$ambiguous, 'invoice', 6201], [$ambiguous, 'salesorder', 6101], [$ambiguous, 'contact', 5002], [$request, 'quote', 6001]] as [$id, $type, $target]) {
	$object = $type === 'contact' ? ['contactid' => $target] : ['documentid' => $target, 'module' => Mail_Service_Links::TYPES[$type][0], 'controller' => Mail_Service_Links::TYPES[$type][1]];
	check(in_array('mail:' . $id, array_map(fn($row) => $row['source'] . ':' . $row['id'], (new Contacts_Model_Get())->communication($object)['rows']), true), "The $type history lists the message linked to it");
}
// The inquiry from the other roles: a reader opens it read-only, the isolated inquiry entry neither sees nor links it.
$readerLinks = $as(1103)->links($unknown)['targets'];
check(in_array('inquiry:6701', $keys($readerLinks), true) && $readerLinks[array_search('inquiry:6701', $keys($readerLinks), true)]['link']['action'] === 'view', 'A reader sees the inquiry and opens its read view');
check(!in_array('inquiry:6701', $keys($as(1107)->links($unknown)['targets']), true) && $as(1107)->links($unknown)['hidden'] >= 1
	&& fails(fn() => $as(1107)->change($task, $state(1107, $task), [['inquiry', 6701]], [])) === 'MAIL_NOT_FOUND/404' && count($rows('mailmessagelink', $task)) === 1, 'Without the contact right the inquiry stays hidden and cannot be linked');
mailActor(1107, 1);
check(array_column((new Contacts_Model_Get())->communication(['documentid' => 6701, 'module' => 'contacts', 'controller' => 'inquiry'])['rows'], 'source') === [], 'Nor does its history show the message');
check(fails(fn() => $as(1101)->change($task, $state(1101, $task), [['quote', 6003]], [])) === 'MAIL_NOT_FOUND/404' && fails(fn() => $as(1101)->change($task, $state(1101, $task), [['quote', 6004]], [])) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $as(1101)->change($task, $state(1101, $task), [['quote', 6005]], [])) === 'MAIL_NOT_FOUND/404', 'Deleted, foreign and child-tenant documents cannot be linked from tenant 1');
check(fails(fn() => Mail_Service_Links::keys(['quote:1 OR 1=1'])) === 'MAIL_NOT_FOUND/404' && fails(fn() => Mail_Service_Links::keys(['User:1'])) === 'MAIL_NOT_FOUND/404' && fails(fn() => Mail_Service_Links::keys(array_map(fn($i) => 'quote:' . $i, range(1, 11)))) === 'MAIL_NOT_FOUND/404', 'Only fixed target types, valid IDs and a bounded number');
// Correction: one link replaced by another in one step; single links removed; others stay.
check($as(1101)->change($ambiguous, $state(1101, $ambiguous), [['contact', 5003]], [['contact', 5002]]), 'Wrong contact corrected');
check($as(1101)->change($ambiguous, $state(1101, $ambiguous), [], [['salesorder', 6101]]), 'Single link removed');
check($keys($as(1101)->links($ambiguous)['targets']) === ['invoice:6201', 'contact:5003'], 'Other links stay intact: ' . json_encode($keys($as(1101)->links($ambiguous)['targets'])));
check($as(1101)->suggestions($inbox(1101)->message($ambiguous))['contacts'] === [], 'A removed suggestion does not come back by itself, the linked one is not offered again');
$log = $db->fetchAll('SELECT action, targettype, targetclientid, targetid, actor FROM mailmessagelinklog WHERE mailmessageid = ? ORDER BY id', [$ambiguous]);
check(array_column($log, 'action') === ['linked', 'linked', 'linked', 'corrected', 'linked', 'unlinked'] && array_keys($log[0]) === ['action', 'targettype', 'targetclientid', 'targetid', 'actor'], 'Log of link, correction and removal without texts');
check(!array_filter($db->fetchAll('SHOW COLUMNS FROM mailmessagelinklog'), fn(array $column) => preg_match('/text|blob|char\(2|varchar\((?:[2-9][0-9]|1[0-9]{2,})/', $column['Type'])), 'The log has no text or address columns');

// Responsibility: while a colleague handles the request, only that colleague changes its assignments.
$inbox(1102)->work($task, 'take', (int)$mail->fetchOne('SELECT workrevision FROM mailmessage WHERE id = ?', [$task]));
check(!$as(1101)->links($task)['canlink'] && $as(1102)->links($task)['canlink'] && fails(fn() => $as(1101)->change($task, $state(1101, $task), [], [['task', 6601]])) === 'MAIL_LINK_DENIED/403', 'Another responsible colleague blocks changes');
$mail->update('mailboxuser', ['canwork' => 0], ['mailboxid = ?' => $info, 'userid = ?' => 1102]);
check($as(1101)->links($task)['canlink'], 'A colleague who may no longer work on it does not block');
$mail->update('mailboxuser', ['canwork' => 1], ['mailboxid = ?' => $info, 'userid = ?' => 1102]);

// A10: withdrawn membership, folder release and target permission between display and save.
$s = $state(1102, $reply);
$mail->delete('mailboxuser', ['mailboxid = ?' => $info, 'userid = ?' => 1102]);
check(fails(fn() => $as(1102)->change($reply, $s, [['quote', 6001]], [])) === 'MAIL_NOT_FOUND/404', 'Withdrawn membership: no change');
$mail->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $info, 'userid' => 1102, 'canwork' => 1, 'created' => $now]);
$db->update('permission', ['sales' => json_encode(['quote' => ['view']])], ['userid = ?' => 1102]);
$db->update('quote', ['deleted' => 1], ['id = ?' => 6002]);
check(fails(fn() => $as(1102)->change($reply, $s, [['quote', 6002]], [])) === 'MAIL_NOT_FOUND/404', 'Deleted target between display and save');
check(fails(fn() => $as(1102)->change($reply, $s, [['salesorder', 6101]], [])) === 'MAIL_NOT_FOUND/404', 'Withdrawn target permission');
$db->update('permission', ['sales' => json_encode($full['sales'])], ['userid = ?' => 1102]);
$db->update('quote', ['deleted' => 0], ['id = ?' => 6002]);
// A deleted ERP object is not blocked by its links; the link is hidden, kept and shown again after restoring.
$db->update('task', ['deleted' => 1], ['id = ?' => 6601]);
check($keys($as(1102)->links($task)['targets']) === [] && count($rows('mailmessagelink', $task)) === 1, 'Deleted target hidden, link kept');
$db->update('task', ['deleted' => 0], ['id = ?' => 6601]);

// Parallel identical changes: one change, one log entry; the other request sees it done.
$start = microtime(true) + 1.5;
$s = $state(1101, $reply);
$processes = [];
foreach (range(1, 5) as $i) $processes[] = proc_open(['php', __FILE__, 'race', (string)$start, '1101', 'link', (string)$reply, $s, 'quote:6001'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
$results = [];
foreach ($processes as $i => $process) { $results[] = stream_get_contents($pipes[$i + 1][1]) . stream_get_contents($pipes[$i + 1][2]); proc_close($process); }
sort($results);
check($results === ['changed', 'same', 'same', 'same', 'same'] && count($rows('mailmessagelink', $reply)) === 1 && count($rows('mailmessagelinklog', $reply)) === 1, 'Parallel clicks link once: ' . json_encode($results));

// A06: create a contact or contact person from a message, in the transaction of the link.
$s = $state(1101, $unknown);
$contacts = (int)$db->fetchOne('SELECT COUNT(*) FROM contact');
$db->query("CREATE TRIGGER links_fixture_failure BEFORE INSERT ON mailmessagelink FOR EACH ROW BEGIN IF NEW.targettype = 'contact' AND NEW.mailmessageid = $unknown THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture'; END IF; END");
check(str_contains(fails(fn() => $as(1101)->create($unknown, $s, 'neu.kundin+shop@neu.test', ['name1' => 'Neue Kundin', 'firstname' => '', 'lastname' => '', 'parent' => 0, 'roles' => ['customer']])), 'fixture')
	&& (int)$db->fetchOne('SELECT COUNT(*) FROM contact') === $contacts && !$db->fetchOne("SELECT id FROM email WHERE email = 'neu.kundin+shop@neu.test'") && (int)$db->fetchOne('SELECT contactid FROM increment WHERE clientid = 1') === 48000, 'A failure after creation leaves no contact, address or number behind');
$db->query('DROP TRIGGER links_fixture_failure');
check(fails(fn() => $as(1101)->create($unknown, $s, 'someone@else.test', ['name1' => 'X', 'firstname' => '', 'lastname' => '', 'parent' => 0, 'roles' => ['customer']])) === 'MAIL_NOT_FOUND/404', 'Only an address of the message can be created');
check(fails(fn() => $as(1103)->create($unknown, $state(1103, $unknown), 'neu.kundin+shop@neu.test', ['name1' => 'X', 'firstname' => '', 'lastname' => '', 'parent' => 0, 'roles' => ['customer']])) === 'MAIL_DENIED/403', 'No creation without contact edit permission');
// The address is suppressed for advertising before the contact exists; the new entry keeps the suppression.
(new DEEC_Emailsuppression($db))->suppress(1, 'neu.kundin+shop@neu.test', 'unsubscribe', 1101);
$created = $as(1101)->create($unknown, $s, 'neu.kundin+shop@neu.test', ['name1' => 'Neue Kundin', 'firstname' => '', 'lastname' => '', 'parent' => 0, 'roles' => ['customer', 'prospect']]);
$contact = $db->fetchRow('SELECT * FROM contact WHERE id = ?', [$created[1]]);
check($created[0] === 'contact' && (int)$contact['contactid'] === 48000 && $contact['name1'] === 'Neue Kundin' && (int)$db->fetchOne('SELECT contactid FROM increment WHERE clientid = 1') === 48001, 'Contact created with the next number: ' . json_encode([$created, $contact['contactid'] ?? null]));
check($db->fetchCol('SELECT role FROM contactrole WHERE parentid = ? AND deleted = 0 ORDER BY role', [$created[1]]) === ['customer', 'prospect'], 'Chosen roles stored');
check((int)$db->fetchOne("SELECT suppressed FROM email WHERE parentid = ? AND controller = 'contact' AND email = 'neu.kundin+shop@neu.test'", [$created[1]]) === 1, 'Advertising suppression stays effective');
check(in_array('contact:' . $created[1], $keys($as(1101)->links($unknown)['targets']), true), 'Created contact linked');
check(fails(fn() => $as(1101)->create($unknown, $as(1101)->links($unknown)['state'], 'neu.kundin+shop@neu.test', ['name1' => 'Doppelt', 'firstname' => '', 'lastname' => '', 'parent' => 0, 'roles' => ['customer']])) === 'MAIL_LINK_KNOWN/409', 'The same address is not created twice');
// Parallel creation for one unknown address in two messages: exactly one contact.
$first = $message($info, ['subject' => 'Erste', 'fromaddress' => 'parallel@neu.test']);
$second = $message($info, ['subject' => 'Zweite', 'fromaddress' => 'parallel@neu.test']);
$start = microtime(true) + 1.5;
$processes = [];
foreach ([$first, $second, $first] as $i => $id) $processes[] = proc_open(['php', __FILE__, 'race', (string)$start, '1101', 'create', (string)$id, $state(1101, $id), 'parallel@neu.test'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
$results = [];
foreach ($processes as $i => $process) { $results[] = stream_get_contents($pipes[$i][1]) . stream_get_contents($pipes[$i][2]); proc_close($process); }
check((int)$db->fetchOne("SELECT COUNT(*) FROM email WHERE email = 'parallel@neu.test' AND deleted = 0") === 1 && count(array_filter($results, fn($result) => str_starts_with($result, '["contact"'))) === 1, 'Parallel creation creates one contact: ' . json_encode($results));
// A contact person for an existing contact; existing addresses stay as they are.
$person = $message($info, ['subject' => 'Neu im Team', 'fromname' => 'Lena Muster', 'fromaddress' => 'lena@muster.test']);
$addresses = $db->fetchAll("SELECT * FROM email WHERE parentid IN (5001, 5101) ORDER BY id");
$created = $as(1101)->create($person, $state(1101, $person), 'lena@muster.test', ['name1' => '', 'firstname' => 'Lena', 'lastname' => 'Muster', 'parent' => 5001, 'roles' => []]);
check($created[0] === 'contactperson' && $db->fetchRow('SELECT parentid, firstname, lastname FROM contactperson WHERE id = ?', [$created[1]]) === ['parentid' => '5001', 'firstname' => 'Lena', 'lastname' => 'Muster']
	&& $db->fetchAll("SELECT * FROM email WHERE parentid IN (5001, 5101) ORDER BY id") === $addresses, 'Contact person added without touching existing addresses');
$stranger = $message($info, ['subject' => 'Hallo', 'fromaddress' => 'tom@muster.test']);
check(fails(fn() => $as(1101)->create($stranger, $state(1101, $stranger), 'tom@muster.test', ['name1' => '', 'firstname' => 'X', 'lastname' => 'Y', 'parent' => 5901, 'roles' => []])) === 'MAIL_NOT_FOUND/404', 'No contact person at a foreign contact');

// A13: conversation of visible messages only, bounded, with cycles.
$thread = $ids($inbox(1101)->thread($inbox(1101)->message($reply)));
check($thread === [$request, $sent, $reply], 'Owner sees the whole conversation: ' . json_encode($thread));
$thread = $ids($inbox(1102)->thread($inbox(1102)->message($reply)));
check($thread === [$request, $reply], 'A colleague does not see the personal reply in between: ' . json_encode($thread));
check($ids($inbox(1101)->thread($inbox(1101)->message($cycleA))) === [$cycleA, $cycleB], 'Cyclic references end');
check($inbox(1101)->thread($inbox(1101)->message($task)) === [], 'A single message has no conversation');
$conversation = $as(1102)->suggestions($inbox(1102)->message($reply), $inbox(1102)->thread($inbox(1102)->message($reply)));
check($keys($conversation['conversation']) === ['contactperson:5101'], 'Earlier assignments of the conversation offered: ' . json_encode($keys($conversation['conversation'])));

// A12: merged history of the quote and the contact; permission on the object and the message, stable paging.
mailActor(1101, 1);
$get = new Contacts_Model_Get();
$history = $get->communication(['documentid' => 6001, 'module' => 'sales', 'controller' => 'quote', 'contactid' => 47001]);
check(array_map(fn($row) => $row['source'] . ':' . $row['id'], $history['rows']) === ['sent:8003', 'sent:8002', 'mail:' . $reply, 'mail:' . $request, 'sent:8001'] && $history['total'] === 5, 'Quote history merges linked mail and sending history, attempts without sending time first: ' . json_encode(array_map(fn($row) => $row['source'] . ':' . $row['id'], $history['rows'])));
check(array_column(array_filter($history['rows'], fn($row) => $row['source'] === 'sent'), 'deliverystatus') === ['blocked', 'failed', 'accepted'], 'Real sending status kept');
$contactHistory = $get->communication(['contactid' => 5001]);
$via = [];
foreach ($contactHistory['rows'] as $row) if ($row['source'] === 'mail') $via[$row['id']] = $keys($row['via']);
check(isset($via[$request]) && $via[$request] === ['quote:6001', 'contactperson:5101'] && isset($via[$unknown]) && in_array('process:6501', $via[$unknown], true), 'Contact aggregates direct and indirect links with the object in between: ' . json_encode($via));
check(count(array_filter($contactHistory['rows'], fn($row) => $row['source'] === 'mail' && (int)$row['id'] === $request)) === 1, 'A message linked twice appears once');
mailActor(1106, 1);
check(array_column((new Contacts_Model_Get())->communication(['documentid' => 6001, 'module' => 'sales', 'controller' => 'quote'])['rows'], 'source') === ['sent', 'sent', 'sent'], 'Without mailbox access only the sending history');
mailActor(1104, 1, 1);
check(!in_array('mail', array_column((new Contacts_Model_Get())->communication(['documentid' => 6001, 'module' => 'sales', 'controller' => 'quote'])['rows'], 'source'), true), 'An administrator without membership sees no mailbox message');
$as(1101)->change($sent, $state(1101, $sent), [['quote', 6001]], []);
mailActor(1102, 1);
check(!in_array($sent, $ids((new Contacts_Model_Get())->communication(['documentid' => 6001, 'module' => 'sales', 'controller' => 'quote'])['rows']), true), 'A personal message stays its owner\'s, also at the quote');
mailActor(1101, 1);
check(in_array($sent, $ids((new Contacts_Model_Get())->communication(['documentid' => 6001, 'module' => 'sales', 'controller' => 'quote'])['rows']), true), 'The owner sees it at the quote');
// The copy from the Sent folder stays a mailbox row of its own, marked as sent, next to the unchanged sending records.
$copy = array_values(array_filter((new Contacts_Model_Get())->communication(['documentid' => 6001, 'module' => 'sales', 'controller' => 'quote'])['rows'], fn($row) => $row['source'] === 'mail' && (int)$row['id'] === $sent));
check(count($copy) === 1 && $copy[0]['direction'] === 'out' && count(array_filter((new Contacts_Model_Get())->communication(['documentid' => 6001, 'module' => 'sales', 'controller' => 'quote'])['rows'], fn($row) => $row['source'] === 'sent')) === 3,
	'A Sent copy is neither merged with nor replaces the sending records');
$pageTwo = (new Contacts_Model_Get())->communication(['documentid' => 6001, 'module' => 'sales', 'controller' => 'quote', 'page' => 2]);
check($pageTwo['page'] === 1 && $pageTwo['pages'] === 1, 'Pages are clamped to existing ones');
$search = (new Contacts_Model_Get())->communication(['documentid' => 6001, 'module' => 'sales', 'controller' => 'quote', 'keyword' => 'Kältetechnik']);
check(array_map(fn($row) => $row['source'] . ':' . $row['id'], $search['rows']) === ['mail:' . $request] && $search['total'] === 1, 'Search over the merged set');
$range = (new Contacts_Model_Get())->communication(['documentid' => 6001, 'module' => 'sales', 'controller' => 'quote', 'from' => '2026-12-01', 'to' => '2026-12-01']);
check(array_column($range['rows'], 'id') === ['8001'], 'Date range in local days; attempts without sending time fall outside');
check((new Contacts_Model_Get())->communication(['documentid' => 6601, 'module' => 'tasks', 'controller' => 'task'])['total'] === 1 && (new Contacts_Model_Get())->communication(['documentid' => 6701, 'module' => 'contacts', 'controller' => 'inquiry'])['total'] === 1,
	'Task and shop inquiry without a contact have their history');
check((new Contacts_Model_Get())->communication(['documentid' => 6001, 'module' => 'sales', 'controller' => 'invoice'])['total'] === 0, 'A mismatching object type shows nothing');
mailActor(1201, 2);
check(array_column((new Contacts_Model_Get())->communication(['documentid' => 6005, 'module' => 'sales', 'controller' => 'quote'])['rows'], 'source') === [], 'The child tenant sees no messages of the parent mail tenant');
mailActor(1101, 1);
// Same receipt time: the order is stable by source and ID.
$mail->update('mailmessage', ['receivedutc' => '2026-12-01 08:00:00'], ['id IN (?)' => [$request, $reply]]);
$same = array_column((new Contacts_Model_Get())->communication(['documentid' => 6001, 'module' => 'sales', 'controller' => 'quote'])['rows'], 'id');
check($same === array_column((new Contacts_Model_Get())->communication(['documentid' => 6001, 'module' => 'sales', 'controller' => 'quote'])['rows'], 'id') && array_search((string)$reply, $same, true) < array_search((string)$request, $same, true), 'Stable order at equal times');
check(Mail_Service_Links::localTime('t', new DateTimeZone('UTC')) === '(t + INTERVAL 0 SECOND)' && $mail->fetchOne('SELECT ' . Mail_Service_Links::localTime("CAST('2026-07-01 10:00:00' AS DATETIME)", new DateTimeZone('Europe/Berlin'))) === '2026-07-01 12:00:00'
	&& $mail->fetchOne('SELECT ' . Mail_Service_Links::localTime("CAST('2026-12-01 10:00:00' AS DATETIME)", new DateTimeZone('Europe/Berlin'))) === '2026-12-01 11:00:00', 'Local time across daylight saving');

// A14: the link belongs to the stored message: a proven move keeps it, a new import of a similar message has none.
$mail->update('mailmessage', ['folder' => 'Archiv', 'uidvalidity' => 7, 'uid' => 99], ['id = ?' => $supplier]);
check(count($rows('mailmessagelink', $supplier)) === 3, 'A moved message keeps its links');
$copy = $message($buy, ['subject' => 'AW: Bestellung 3301', 'fromaddress' => 'vertrieb@lieferant.test', 'messageid' => 'd@links.test']);
check($rows('mailmessagelink', $copy) === [], 'A similar copy gets no link');

// Nothing else changed: processing state, read states, documents.
$after = $protected();
$after[0] = array_filter($after[0], fn($row) => !in_array((int)$row['id'], [$task, $supplier, $first, $second, $person, $stranger, $copy], true));
$expected = array_filter($before[0], fn($row) => !in_array((int)$row['id'], [$task, $supplier], true));
check(array_values($after[0]) === array_values($expected) && $after[1] === $before[1] && $after[2] === $before[2] && $after[3] === $before[3], 'Work state, read states and documents unchanged');

// A15: open mail matters of a record (matters()): the open view of the inbox narrowed to the assigned messages. Starts
// from messages without any open state (read and done, so also no unanswered message of a known contact waits for
// "Rückmeldung prüfen"), then sets each kind of matter as people do.
$mail->query("UPDATE mailmessage m JOIN mailbox b ON b.clientid = m.clientid AND b.id = m.mailboxid SET m.seenatimport = 1, m.workuserid = NULL,"
	. " m.workstate = IF(b.type = 'shared', 'done', NULL), m.mark = IF(b.type = 'personal', 'done', NULL) WHERE m.clientid = 1");
$mail->query('UPDATE mailmessageuser SET seen = 1 WHERE clientid = 1');
$mail->query('DELETE FROM mailfollow WHERE clientid = 1');
$quote = ['type' => 'quote', 'id' => 6001];
check($as(1101)->matters($quote) === ['total' => 0, 'rows' => []] && $as(1101)->matters(['type' => 'contact', 'id' => 5001])['total'] === 0, 'Read and handled assigned messages are no open matter');
$follow = static function (int $mailbox, int $id, int $user, array $values) use ($mail, $now): void {
	$mail->insert('mailfollow', $values + ['clientid' => 1, 'mailboxid' => $mailbox, 'mailmessageid' => $id, 'userid' => $user, 'revision' => 1, 'changedby' => 1101, 'changed' => $now]);
};
$assign = static function (int $id) use ($as, $state, $quote): void { $as(1101)->change($id, $state(1101, $id), [[$quote['type'], $quote['id']]], []); };
$mail->update('mailmessage', ['workstate' => 'open'], ['id = ?' => $request]);
$mail->update('mailmessage', ['workstate' => null], ['id = ?' => $reply]);
$follow($info, $reply, 0, ['need' => 'reply']);
$matter = [];
foreach (['due' => [$info, []], 'mine' => [$info, []], 'done' => [$info, ['workstate' => 'done']], 'other' => [$buy, []], 'personal' => [$own, ['mark' => 'important']]] as $name => [$mailbox, $values]) {
	$matter[$name] = $message($mailbox, $values + ['subject' => 'Matter ' . $name, 'seenatimport' => 1]);
	$assign($matter[$name]);
}
$follow($info, $matter['due'], 0, ['followup' => '2026-01-05']);
$follow($info, $matter['mine'], 1102, ['followup' => '2099-01-04']);
$follow($info, $matter['done'], 0, ['need' => 'reply']);
$follow($buy, $matter['other'], 0, ['need' => 'waiting', 'waitingon' => 'customer']);
$snapshot = static fn() => [$mail->fetchAll('SELECT * FROM mailmessage WHERE clientid = 1 ORDER BY id'), $mail->fetchAll('SELECT * FROM mailfollow ORDER BY id'), $mail->fetchAll('SELECT * FROM mailmessageuser ORDER BY clientid, mailmessageid, userid'),
	$mail->fetchAll('SELECT * FROM mailmessagelink ORDER BY id'), $mail->fetchAll('SELECT * FROM mailai ORDER BY id')];
$before = $snapshot();
$open = $as(1101)->matters($quote);
check($open['total'] === 5 && $ids($open['rows']) === [$matter['due'], $reply, $matter['personal']] && array_column($open['rows'], 'rank') === ['due', 'reply', 'work'],
	'Most pressing first, at most three, with the number of all: ' . json_encode([$open['total'], $ids($open['rows']), array_column($open['rows'], 'rank')]));
check($open['rows'][0]['followup'] === '2026-01-05' && $open['rows'][1]['need'] === 'reply' && $open['rows'][0]['mailbox'] === 'Info' && $open['rows'][0]['subject'] === 'Matter due', 'A row names its day, the need and the mailbox');
$all = $as(1101)->matters($quote, 50);
check($ids($all['rows']) === [$matter['due'], $reply, $matter['personal'], $request, $matter['other']] && $all['rows'][4]['rank'] === 'waiting' && $all['rows'][4]['waitingon'] === 'customer'
	&& count($as(1101)->matters($quote, 0)['rows']) === 1, 'The order of the open view; the limit stays between 1 and 10: ' . json_encode($ids($all['rows'])));
check(!in_array($matter['done'], $ids($all['rows']), true) && !in_array($matter['mine'], $ids($all['rows']), true), 'Done ones never; a colleague\'s private reminder is no matter of this user');
$colleague = $as(1102)->matters($quote, 10);
check($ids($colleague['rows']) === [$matter['due'], $reply, $request, $matter['mine']] && $colleague['rows'][3]['rank'] === 'waiting' && $colleague['rows'][3]['followup'] === '2099-01-04',
	'The colleague sees the shared matters and their own reminder, not the personal mailbox or the mailbox they are no member of: ' . json_encode($ids($colleague['rows'])));
check($ids($as(1101)->matters(['type' => 'contact', 'id' => 5001], 10)['rows']) === $ids($all['rows']), 'The contact lists the matters of its documents once each');
check($as(1105)->matters($quote)['total'] === 0 && $as(1104, 1, 1)->matters($quote)['total'] === 0, 'Without the view of the quote, or without membership (administrator), nothing');
check($as(1201, 2)->matters($quote)['total'] === 0 && $as(1301, 3)->matters($quote)['total'] === 0, 'Nothing for the child or a foreign tenant');
check($as(1106)->matters($quote) === ['total' => 0, 'rows' => []], 'With the view of the quote but no mailbox, nothing');
$links = $as(1101);
$db->getProfiler()->setEnabled(true);
$db->getProfiler()->clear();
$mailQueries = $mail->getProfiler();
$mailQueries->setEnabled(true);
$mailQueries->clear();
$links->matters(['type' => 'contact', 'id' => 5001]);
check($mailQueries->getTotalNumQueries() + $db->getProfiler()->getTotalNumQueries() <= 12, 'A bounded number of queries: ' . ($mailQueries->getTotalNumQueries() + $db->getProfiler()->getTotalNumQueries()));
$db->getProfiler()->setEnabled(false);
$mailQueries->setEnabled(false);
check($snapshot() === $before, 'Reading the matters changes nothing');
// A15b: open matters of several records at once (mattersFor()): per record the number and the first rank of matters(),
// with its rights, in one grouped read; records without permission, without open matters or unknown are missing.
$summary = static function (int $user, array $object, int $client = 1, int $admin = 0) use ($as): ?array {
	$open = $as($user, $client, $admin)->matters($object, 1);
	return $open['total'] ? ['total' => $open['total'], 'rank' => $open['rows'][0]['rank']] : null;
};
$objects = [$quote, ['type' => 'contact', 'id' => 5001], ['type' => 'quote', 'id' => '6001'], ['type' => 'process', 'id' => 6501], ['type' => 'task', 'id' => 6601], ['type' => 'quote', 'id' => 999999], ['type' => 'quote', 'id' => 6003],
	['type' => 'unknown', 'id' => 6001], ['type' => 'contactperson', 'id' => 0]];
$many = $as(1101)->mattersFor($objects);
check($many === ['quote:6001' => $summary(1101, $quote), 'contact:5001' => $summary(1101, ['type' => 'contact', 'id' => 5001])] && $many['quote:6001'] === ['total' => 5, 'rank' => 'due'],
	'Number and first rank as matters() counts them, once per record; a message counts for each record it belongs to: ' . json_encode($many));
check($as(1102)->mattersFor([$quote]) === ['quote:6001' => $summary(1102, $quote)] && $as(1102)->mattersFor([$quote])['quote:6001']['total'] === 4, 'Per user: the colleague counts the matters they see');
check($as(1105)->mattersFor([$quote]) === [] && $as(1104, 1, 1)->mattersFor([$quote]) === [] && $as(1106)->mattersFor([$quote]) === [] && $as(1201, 2)->mattersFor([$quote]) === []
	&& $as(1301, 3)->mattersFor([$quote, ['type' => 'contact', 'id' => 5001]]) === [] && $as(1101)->mattersFor([]) === [], 'Without the view, membership, a mailbox or in another tenant nothing');
$db->getProfiler()->setEnabled(true);
$mailQueries->setEnabled(true);
$counted = static function (array $objects) use ($links, $db, $mailQueries): int {
	$db->getProfiler()->clear();
	$mailQueries->clear();
	$links->mattersFor($objects);
	return $mailQueries->getTotalNumQueries() + $db->getProfiler()->getTotalNumQueries();
};
mailActor(1101, 1);
$one = $counted([$quote]);
$two = $counted([$quote, ['type' => 'quote', 'id' => 6002], ['type' => 'quote', 'id' => 999999]]);
$db->getProfiler()->setEnabled(false);
$mailQueries->setEnabled(false);
check($two === $one && $one <= 8, 'One check per type and one grouped read, not one query per record: ' . json_encode([$one, $two]));
check($snapshot() === $before, 'Counting the matters changes nothing');
// A contact number that a second contact of the tenant carries names neither: the documents of that number leave the
// contact's matters and history, its own links and those of its contact persons stay; unique again, they return.
$historyIds = static fn() => array_map(fn($row) => (int)$row['id'], array_filter((new Contacts_Model_Get())->communication(['contactid' => 5001])['rows'], fn($row) => $row['source'] === 'mail'));
mailActor(1101, 1);
$historyBefore = $historyIds();
$db->insert('contact', ['id' => 5007, 'contactid' => 47001, 'name1' => 'Gleiche Nummer KG'] + $db->fetchRow('SELECT * FROM contact WHERE id = 5002'));
$shared = $as(1101)->matters(['type' => 'contact', 'id' => 5001], 10);
mailActor(1101, 1);
$historyShared = $historyIds();
check($ids($shared['rows']) === [$request] && $as(1101)->matters($quote, 10)['total'] === 5, 'With a shared number only the links of the contact and its persons: ' . json_encode($ids($shared['rows'])));
check(in_array($request, $historyShared, true) && !in_array($matter['due'], $historyShared, true) && in_array($matter['due'], $historyBefore, true) && !array_diff($historyShared, $historyBefore),
	'The history of the contact leaves out the documents of the shared number too: ' . json_encode([$historyBefore, $historyShared]));
$db->update('contact', ['deleted' => 1], ['id = ?' => 5007]);
check($ids($as(1101)->matters(['type' => 'contact', 'id' => 5001], 10)['rows']) === $ids($all['rows']), 'Unique again, the documents count again');

// A15c: list filters (M-02d-2). Assigned to: one object (a contact with its contact persons and documents) or the objects a
// search for a number, name or title finds, only where the user may see the target; sender, recipient, follow-up, mark
// and the worker of a shared request; nothing is changed by filtering.
$listed = static function (int $user, array $values, int $client = 1) use ($inbox, $ids): array { return $ids($inbox($user, $client)->messages(null, 1, Mail_Model_Inbox::filter($values), new DateTimeZone('UTC'))['rows']); };
// The supplier's message back in the inbox the list shows (A14 moved it to the archive).
$mail->update('mailmessage', ['folder' => 'INBOX'], ['id = ?' => $supplier]);
$filterBefore = $snapshot();
check(in_array($request, $listed(1101, ['object' => 'quote:6001']), true) && !in_array($supplier, $listed(1101, ['object' => 'quote:6001']), true)
	&& in_array($request, $listed(1101, ['object' => 'contact:5001']), true) && in_array($supplier, $listed(1101, ['object' => 'contact:5005']), true)
	&& !array_diff($listed(1101, ['object' => 'quote:6001']), array_map('intval', $mail->fetchCol("SELECT mailmessageid FROM mailmessagelink WHERE targettype = 'quote' AND targetid = 6001"))),
	'Assigned to one object: its messages, for a contact also those of its contact persons and documents: ' . json_encode([$request, $supplier, $listed(1101, ['object' => 'quote:6001']), $listed(1101, ['object' => 'contact:5001']), $listed(1101, ['object' => 'contact:5005']), $mail->fetchCol("SELECT mailmessageid FROM mailmessagelink WHERE targettype = 'quote' AND targetid = 6001")]));
check(in_array($request, $listed(1101, ['linked' => '47123']), true) && in_array($request, $listed(1101, ['linked' => 'Kälteanlage']), true) && in_array($supplier, $listed(1101, ['linked' => '3301']), true)
	&& $listed(1101, ['linked' => 'Niemand Unbekannt']) === [] && $listed(1101, ['linked' => 'x']) === [], 'Assigned to what a search for number, title or name finds; nothing found, nothing listed');
check(!in_array($request, $listed(1105, ['object' => 'quote:6001']), true) && !in_array($request, $listed(1105, ['linked' => '47123']), true) && $listed(1101, ['object' => 'quote:999999']) === []
	&& $listed(1201, ['object' => 'quote:6001'], 2) === [] && Mail_Model_Inbox::filter(['object' => 'quote:1 OR 1=1'])['object'] === '' && Mail_Model_Inbox::invalidFilter(['object' => 'user:1'])
	&& Mail_Model_Inbox::invalidFilter(['linked' => str_repeat('a', Mail_Model_Inbox::FIELD_LENGTH + 1)]) && !Mail_Model_Inbox::invalidFilter(['object' => 'quote:6001', 'linked' => '47123', 'followup' => '1', 'worker' => '1102']),
	'Without the view of the quote, an unknown or a foreign object: nothing; malformed values are no filter');
check($listed(1101, ['sender' => 'MUSTER.test']) === array_values(array_intersect($listed(1101, []), array_map('intval', $mail->fetchCol("SELECT id FROM mailmessage WHERE clientid = 1 AND (fromaddress LIKE '%muster.test%' OR fromname LIKE '%muster.test%')"))))
	&& in_array($request, $listed(1101, ['sender' => 'Max Mus']), true) && !in_array($supplier, $listed(1101, ['sender' => 'Max Mus']), true) && $listed(1101, ['sender' => '%']) === []
	&& in_array($request, $listed(1101, ['recipient' => 'INFO@firma']), true) && $listed(1101, ['recipient' => 'max@muster']) === [] && $listed(1101, ['recipient' => '_']) === [],
	'Sender and recipient: part of a name or address, a % is a character');
check(in_array($matter['due'], $listed(1101, ['followup' => '1']), true) && !in_array($matter['mine'], $listed(1101, ['followup' => '1']), true) && in_array($matter['mine'], $listed(1102, ['followup' => '1']), true)
	&& !in_array($request, $listed(1101, ['followup' => '1']), true), 'Follow-up: of the team or the own reminder, not a colleague\'s');
check(in_array($matter['personal'], $listed(1101, ['marked' => '1']), true) && !array_diff($listed(1101, ['marked' => '1']), array_map('intval', $mail->fetchCol("SELECT id FROM mailmessage WHERE mark = 'important'"))), 'Marked as important');
$taskWork = $mail->fetchRow('SELECT workstate, workuserid FROM mailmessage WHERE id = ?', [$task]);
$mail->update('mailmessage', ['workstate' => 'progress', 'workuserid' => 1102], ['id = ?' => $task]);
check($listed(1101, ['worker' => '1102']) === [$task] && $listed(1101, ['worker' => '1102', 'work' => 'done']) === [] && $listed(1101, ['worker' => '1101']) === [],
	'Worker: the requests a person works on in a shared mailbox');
check(array_column($inbox(1101)->workers(null), 'id') == [1101, 1102, 1105, 1107] && array_column($inbox(1101)->workers($own), 'id') === [] && $inbox(1301, 3)->workers(null) === [['id' => '1301', 'name' => $mail->fetchOne('SELECT name FROM user WHERE id = 1301')]],
	'People of the worker filter: members with the edit permission of the own shared mailboxes, none for a personal one, only of the tenant');
$mail->update('mailmessage', $taskWork, ['id = ?' => $task]);
check($snapshot() === $filterBefore, 'Filtering changes nothing');

// A16: the source note of a filed attachment: only the receipt time of messages the user may read, nothing of others.
$sources = $as(1101)->sources([$request, $sent, $hidden, $foreignMessage, $childMessage, $request, 0, -5, 999999]);
check($sources === [$request => $mail->fetchOne('SELECT receivedutc FROM mailmessage WHERE id = ?', [$request]), $sent => $mail->fetchOne('SELECT receivedutc FROM mailmessage WHERE id = ?', [$sent])],
	'Only the times of readable messages, once each: ' . json_encode($sources));
check(array_keys($as(1102)->sources([$request, $sent, $hidden])) === [$request], 'A colleague gets neither the personal message nor one of an unreleased folder');
check($as(1104, 1, 1)->sources([$request]) === [] && $as(1301, 3)->sources([$request]) === [] && $as(1201, 2)->sources([$request, $childMessage]) === [$childMessage => $mail->fetchOne('SELECT receivedutc FROM mailmessage WHERE id = ?', [$childMessage])],
	'An administrator without membership and a foreign tenant get nothing; the child tenant only its own message');
$gone = $message($info, ['subject' => 'Wird entfernt']);
$mail->delete('mailmessage', ['id = ?' => $gone]);
check($as(1101)->sources([$gone]) === [] && $as(1101)->sources([]) === [], 'A deleted message is missing like an unreadable one');
echo "PASS: $checks assignment, suggestion, capture, rights, history and conversation checks\n";
