<?php

// "Unterhaltung auf einen Blick" (Mail_Model_Inbox::overview()): the example of the order (two evaporators, then three,
// the price confirmed by us, then the delivery time asked) from the stored hints of the single messages, our answers from
// the sent copy and from DEWAWI, whose turn it is as the messages and people say, by when, a newest message without a hint
// named as unchecked, hints only where they are shown and released (shared, personal of its owner, off, tenant without
// access), private mails and reminders of others never, the same subject without references never, and no AI call or
// work item. Synthetic data only; nothing reaches a network.
require __DIR__ . '/bootstrap.php';

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }

// 3001 and 3002 edit the shared "Verkauf", 3003 reads it; 3002 also owns the personal "Privat 3002"; 3004 belongs to
// tenant 1 without membership.
$db = Mail_Model_Database::adapter();
$now = gmdate('Y-m-d H:i:s');
foreach ([3001, 3002, 3003, 3004] as $id) $db->insert('user', ['id' => $id, 'name' => 'Verkauf ' . $id, 'password' => 'fixture', 'clientid' => 1, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$box = static function (string $name, string $type, ?int $owner, array $members) use ($db, $now): int {
	$db->insert('mailbox', ['clientid' => 1, 'name' => $name, 'address' => strtolower(str_replace(' ', '', $name)) . '@overview.test', 'type' => $type, 'owneruserid' => $owner, 'aimode' => 'manual', 'created' => $now,
		'imaphost' => $type === 'personal' ? 'mail.test' : null, 'imapport' => $type === 'personal' ? 993 : null, 'imapsecurity' => $type === 'personal' ? 'tls' : null, 'imapuser' => $type === 'personal' ? 'x' : null]);
	$id = (int)$db->lastInsertId();
	foreach ($members as $user => $canWork) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $id, 'userid' => $user, 'canwork' => $canWork, 'created' => $now]);
	return $id;
};
$team = $box('Verkauf', 'shared', null, [3001 => 1, 3002 => 1, 3003 => 0]);
$private = $box('Privat 3002', 'personal', 3002, [3002 => 0]);
// The shared Sent folder is retrieved, so the copies of our answers are visible.
$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $team, 'name' => 'Sent', 'role' => 'sent', 'pathdelimiter' => '/', 'uidvalidity' => 1, 'uidnext' => 1, 'servercount' => 0, 'pendingcount' => 0,
	'syncenabled' => 1, 'syncstatus' => 'ok', 'created' => $now]);
$counter = 0;
$add = static function (int $mailbox, string $subject, int $hoursAgo, string $from = 'kunde@kunde.test', ?string $replyTo = null, string $folder = 'INBOX', array $values = []) use ($db, $now, &$counter): int {
	$counter++;
	$db->insert('mailmessage', $values + ['clientid' => 1, 'mailboxid' => $mailbox, 'sourcekey' => hash('sha256', 'overview' . $counter), 'source' => 'imap', 'folder' => $folder, 'subject' => $subject,
		'fromname' => $from === 'kunde@kunde.test' ? 'Kunde Süd' : '', 'fromaddress' => $from, 'messageid' => "overview-$counter@kunde.test", 'inreplyto' => $replyTo, 'threadreferences' => $replyTo,
		'receivedutc' => gmdate('Y-m-d H:i:s', time() - $hoursAgo * 3600), 'parsestatus' => 'complete', 'rawpath' => 'files/mail/overview/' . $counter, 'rawsize' => 1,
		'rawsha256' => hash('sha256', 'overview raw' . $counter), 'bulkkind' => '', 'workstate' => $folder === 'INBOX' && $mailbox !== 0 ? 'open' : null, 'created' => $now]);
	return (int)$db->lastInsertId();
};
$id = static fn(int $message): string => $db->fetchOne('SELECT messageid FROM mailmessage WHERE id = ?', [$message]);
$hint = static function (int $message, string $summary, string $reply = 'ja', ?string $nextstep = null, ?string $deadline = null, ?string $due = null) use ($db, $now): void {
	$row = $db->fetchRow('SELECT mailboxid, rawsha256 FROM mailmessage WHERE id = ?', [$message]);
	$db->insert('mailai', ['clientid' => 1, 'mailboxid' => (int)$row['mailboxid'], 'mailmessageid' => $message, 'rawsha256' => $row['rawsha256'], 'origin' => 'manual', 'requestedby' => 3001, 'state' => 'done',
		'category' => 'Angebotsanfrage', 'priority' => 'normal', 'reply' => $reply, 'summary' => $summary, 'nextstep' => $nextstep, 'deadline' => $deadline, 'duedate' => $due,
		'created' => $now, 'requested' => $now, 'finished' => $now, 'checked' => $now]);
};
$inbox = static function (int $user): Mail_Model_Inbox { mailActor($user, 1); return new Mail_Model_Inbox(); };
$overview = static function (int $user, int $message) use ($inbox): ?array { $model = $inbox($user); return $model->overview($model->thread($model->message($message))); };
$ids = static fn(array $events) => array_map(fn(array $event) => $event['id'], $events);

// The tenant's own AI access (a synthetic key, never sent anywhere) and the settings of this run, restored at the end.
$ini = BASE_PATH . '/configs/mail.ini';
$original = file_get_contents($ini);
$access = $db->fetchAll('SELECT * FROM mailaiaccess WHERE clientid = 1');
register_shutdown_function(static function () use ($ini, $original, $db, $access): void {
	file_put_contents($ini, $original);
	$db->query('DELETE FROM mailaiaccess WHERE clientid = 1');
	foreach ($access as $row) $db->insert('mailaiaccess', $row);
	Mail_Service_Ai::reset();
});
file_put_contents($ini, preg_replace('/^\[ai\].*\z/ms', '', $original) . "[ai]\ncalls_per_run = 5\n");
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 50, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), 0)'
	. ' ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = 50, credential = VALUES(credential)',
	[DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'test-overview-' . bin2hex(random_bytes(12)))]);
Mail_Service_Ai::reset();
$usage = fn() => $db->fetchOne("SELECT CONCAT(COUNT(*), ':', COALESCE(SUM(CRC32(CONCAT_WS('|', id, state, generation))), 0)) FROM mailai") . '/' . $db->fetchOne('SELECT COUNT(*) FROM mailaiusage');

// --- Two evaporators, then three, the price confirmed, the delivery time asked ------------------------------------------
$berlin = new DateTimeZone('Europe/Berlin');
$friday = (new DateTimeImmutable('today', $berlin))->modify('+3 days')->format('Y-m-d');
$ask = $add($team, 'Angebot Verdampfer', 96);
$hint($ask, 'Bittet um ein Angebot für 2 Verdampfer.', 'ja', 'Angebot erstellen');
$more = $add($team, 'AW: Angebot Verdampfer', 72, 'kunde@kunde.test', $id($ask));
$hint($more, 'Ändert die Anfrage auf 3 Verdampfer.', 'ja', 'Angebot anpassen');
$price = $add($team, 'AW: Angebot Verdampfer', 48, 'verkauf@overview.test', $id($more), 'Sent');
$delivery = $add($team, 'AW: Angebot Verdampfer', 20, 'kunde@kunde.test', $id($price));
$hint($delivery, 'Preis passt; fragt nach der Lieferzeit.', 'ja', 'Lieferzeit nennen', 'bis Freitag', $friday);
// Same subject, no reference: another conversation.
$other = $add($team, 'Angebot Verdampfer', 10, 'andere@kunde.test');
$hint($other, 'Eine andere Firma fragt an.');
$before = $usage();

$view = $overview(3001, $delivery);
check($view !== null && $view['asked']['id'] === $ask && $view['asked']['summary'] === 'Bittet um ein Angebot für 2 Verdampfer.' && $ids($view['since']) === [$more]
	&& $view['since'][0]['summary'] === 'Ändert die Anfrage auf 3 Verdampfer.' && $ids($view['ours']) === [$price] && $view['latest']['id'] === $delivery
	&& $view['latest']['summary'] === 'Preis passt; fragt nach der Lieferzeit.' && $view['latest']['nextstep'] === 'Lieferzeit nennen', 'Asked, changed since, our answer, wanted now: ' . json_encode($view));
check($view['turn'] === 'us' && $view['due']['id'] === $delivery && $view['due']['due'] === $friday && $view['due']['deadline'] === 'bis Freitag' && $view['followup'] === null
	&& $view['checked'] === 3 && $view['inbound'] === 3, 'Our turn, by Friday from the newest message that names a deadline, three of three hints');
check($view['asked']['answered'] === $view['ours'][0]['date'] && $view['since'][0]['answered'] === $view['ours'][0]['date'] && $view['latest']['answered'] === null, 'Answered: the first two by our price, not the newest');
check(!in_array($other, array_column($inbox(3001)->thread($inbox(3001)->message($delivery)), 'id'), true) && $overview(3001, $other) === null, 'The same subject without references is another conversation; a single message has no overview');
check($overview(3001, $ask) == $view, 'The same overview from every message of the conversation');
check($overview(3003, $delivery) == $view, 'A reader of the shared mailbox sees the same');
check((static function () use ($overview, $delivery): string { try { $overview(3004, $delivery); return 'none'; } catch (RuntimeException $e) { return $e->getMessage(); } })() === 'MAIL_NOT_FOUND', 'A non-member opens nothing');

// --- Whose turn ---------------------------------------------------------------------------------------------------------
$db->insert('mailfollow', ['clientid' => 1, 'mailboxid' => $team, 'mailmessageid' => $delivery, 'userid' => 0, 'need' => 'waiting', 'waitingon' => 'supplier', 'revision' => 1, 'followup' => $friday, 'changedby' => 3001, 'changed' => $now]);
$db->insert('mailfollow', ['clientid' => 1, 'mailboxid' => $team, 'mailmessageid' => $more, 'userid' => 3002, 'followup' => (new DateTimeImmutable('tomorrow', $berlin))->format('Y-m-d'), 'revision' => 1, 'changedby' => 3002, 'changed' => $now]);
$view = $overview(3001, $delivery);
check($view['turn'] === 'waiting' && $view['waitingon'] === 'supplier' && $view['followup']['id'] === $delivery && $view['followup']['followup'] === $friday, 'People decided we wait for the supplier; the team follow-up, never a private reminder');
check($overview(3002, $delivery)['followup']['id'] === $delivery, 'Not even its own private reminder: the overview shows the team');
// An answer sent through DEWAWI whose copy is not stored.
$db->insert('maildraft', ['clientid' => 1, 'userid' => 3002, 'mailboxid' => $team, 'kind' => 'reply', 'sourceid' => $delivery, 'state' => 'sent', 'created' => $now, 'modified' => $now]);
$db->insert('mailsend', ['clientid' => 1, 'userid' => 3002, 'draftid' => (int)$db->lastInsertId(), 'revision' => 1, 'fingerprint' => str_repeat('a', 64), 'mailboxid' => $team, 'kind' => 'reply', 'sourceid' => $delivery,
	'state' => 'accepted', 'messageid' => 'sent-overview@overview.test', 'created' => gmdate('Y-m-d H:i:s', time() - 3600), 'finished' => gmdate('Y-m-d H:i:s', time() - 3600)]);
$view = $overview(3001, $delivery);
check($view['turn'] === 'them' && count($view['ours']) === 2 && $view['ours'][1]['id'] === null && $view['ours'][1]['fromname'] === 'Verkauf 3002' && $view['latest']['answered'] === $view['ours'][1]['date'],
	'Answered through DEWAWI: their turn, our answer named with who sent it');
$db->query("UPDATE mailsend SET state = 'failed' WHERE sourceid = ?", [$delivery]);
check($overview(3001, $delivery)['turn'] === 'waiting', 'A failed send answers nothing');
// Later suites count the tenant's drafts and sends.
$db->query('DELETE FROM mailsend WHERE sourceid = ?', [$delivery]);
$db->query("DELETE FROM maildraft WHERE sourceid = ? AND userid = 3002", [$delivery]);
$db->query("UPDATE mailmessage SET workstate = 'done' WHERE id = ?", [$delivery]);
check($overview(3001, $delivery)['turn'] === 'done', 'Done');
$db->query("UPDATE mailmessage SET workstate = 'open' WHERE id = ?", [$delivery]);
$db->query('DELETE FROM mailfollow WHERE mailmessageid = ?', [$delivery]);

// --- A newer message without a hint: named as unchecked, never filled from an older one ---------------------------------
$newest = $add($team, 'AW: Angebot Verdampfer', 1, 'kunde@kunde.test', $id($delivery));
$view = $overview(3001, $delivery);
check($view['latest']['id'] === $newest && $view['latest']['summary'] === null && $ids($view['since']) === [$more, $delivery] && $view['checked'] === 3 && $view['inbound'] === 4
	&& $view['turn'] === 'us' && $view['due']['id'] === $delivery, 'The newest message is unchecked; the older hints stay where they belong, the deadline names its message');

// --- Hints only where shown and released ------------------------------------------------------------------------------
// A copy of the conversation in the personal mailbox of 3002, with a hint: only its owner sees it, and only released.
$copy = $add($private, 'AW: Angebot Verdampfer', 2, 'kunde@kunde.test', $id($delivery));
check($usage() === $before, 'No AI call and no work item by the overviews so far');
$hint($copy, 'Privat: Kunde schreibt persönlich.');
$before = $usage();
check(!in_array($copy, array_merge([$overview(3001, $delivery)['asked']['id']], $ids($overview(3001, $delivery)['since']), [$overview(3001, $delivery)['latest']['id']]), true)
	&& !str_contains(json_encode($overview(3001, $delivery)), 'Privat:'), 'A private mail of a colleague never appears');
$mine = $overview(3002, $delivery);
check(in_array($copy, $ids($mine['since']), true) && array_values(array_filter($mine['since'], fn($event) => $event['id'] === $copy))[0]['summary'] === null, 'Its owner sees the message, but no hint before releasing them');
$db->insert('mailboxlog', ['clientid' => 1, 'mailboxid' => $private, 'action' => 'ai_manual', 'actor' => 3002, 'created' => $now]);
check(str_contains(json_encode($overview(3002, $delivery), JSON_UNESCAPED_UNICODE), 'Privat: Kunde schreibt persönlich.') && !str_contains(json_encode($overview(3001, $delivery), JSON_UNESCAPED_UNICODE), 'Privat:'),
	'Released by its owner: the hint for the owner only');
$db->query("UPDATE mailbox SET aimode = 'off' WHERE id = ?", [$team]);
$view = $overview(3001, $delivery);
check($view['checked'] === 0 && $view['asked']['summary'] === null && $view['latest']['nextstep'] === null && $view['due'] === null && $view['turn'] === 'us', 'Hints off for the mailbox: subjects only, no AI deadline');
$db->query("UPDATE mailbox SET aimode = 'manual' WHERE id = ?", [$team]);
$db->query('UPDATE mailaiaccess SET enabled = 0 WHERE clientid = 1');
Mail_Service_Ai::reset();
check($overview(3001, $delivery)['checked'] === 0, 'Tenant without AI access: no hints');
$db->query('UPDATE mailaiaccess SET enabled = 1 WHERE clientid = 1');
Mail_Service_Ai::reset();
// A confirmed deadline of people wins over the AI day; a removed one leaves none.
$db->insert('mailfollow', ['clientid' => 1, 'mailboxid' => $team, 'mailmessageid' => $delivery, 'userid' => 0, 'deadlineset' => 1, 'deadline' => '2027-01-08', 'revision' => 1, 'changedby' => 3001, 'changed' => $now]);
check($overview(3001, $delivery)['due']['due'] === '2027-01-08', 'A confirmed deadline wins');
$db->query('UPDATE mailfollow SET deadline = NULL WHERE mailmessageid = ? AND userid = 0', [$delivery]);
check($overview(3001, $delivery)['due'] === null, 'A removed deadline leaves none');
check($usage() === $before, 'No AI call and no work item by any overview');

// --- Performance: a conversation at the limit -----------------------------------------------------------------------------
// Every message refers to all before it (References keeps at most 50), as mail programs do.
$previous = $delivery;
$references = [$id($ask), $id($more), $id($price), $id($delivery)];
for ($i = 0; $i < 60; $i++) {
	$previous = $add($team, 'AW: Lange Unterhaltung', 0, $i % 2 ? 'verkauf@overview.test' : 'kunde@kunde.test', $id($previous), $i % 2 ? 'Sent' : 'INBOX', ['threadreferences' => implode(' ', array_slice($references, -50))]);
	$references[] = $id($previous);
}
$begin = microtime(true);
$model = $inbox(3001);
$thread = $model->thread($model->message($previous));
$view = $model->overview($thread);
$ms = round((microtime(true) - $begin) * 1000);
check(count($thread) === Mail_Model_Inbox::THREAD_LIMIT && $view !== null && $ms < 2000, "Conversation at the thread limit: $ms ms");
// Later suites expect no mailbox of these with hints switched on.
$db->update('mailbox', ['aimode' => 'off'], ['id IN (?)' => [$team, $private]]);
echo "PASS: $checks conversation overview checks (" . Mail_Model_Inbox::THREAD_LIMIT . " messages: $ms ms)\n";
