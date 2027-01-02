<?php

// Start view of the inbox (order "Posteingang, zentrale Unterlagen und KI-Antworten", part 1): 400 mixed new mails after a
// trip on top of 20,000 existing ones. An overdue offer, a follow-up due today, an urgent fault, today's request for a
// reply, a customer answer while we wait, a later deadline, an unclear deadline, an internal task, advertising, a single
// case without a check, a failed check and a done mail. Checks the order of the open view, a later deadline apart from
// the due ones, the first matters of the start view, the number per rank against exactly the messages behind it,
// findability over all pages, private reminders, rights (reader, other tenant, administrator without membership) and the
// cost of the start view (queries and time) on the large stock; the time limits are
// skipped when DEWAWI_MAIL_TIMING is exactly "separate" (tests/mail/timing.py checks them alone). Results: JSON on stdout, then PASS. Nothing reaches a network.
require __DIR__ . '/bootstrap.php';

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
// The wall-clock limits run in tests/mail/timing.py, alone on the machine, when tests/run.py says so (exactly "separate");
// the query bounds always run here.
$timed = getenv('DEWAWI_MAIL_TIMING') !== 'separate';

$db = Mail_Model_Database::adapter();
$now = gmdate('Y-m-d H:i:s');
$berlin = new DateTimeZone('Europe/Berlin');
$today = new DateTimeImmutable('today', $berlin);
$day = static fn(int $days) => $today->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
$access = $db->fetchAll('SELECT * FROM mailaiaccess WHERE clientid = 1');
register_shutdown_function(static function () use ($db, $access): void {
	$db->query('DELETE FROM mailaiaccess WHERE clientid = 1');
	foreach ($access as $row) $db->insert('mailaiaccess', $row);
	$db->query("UPDATE mailbox SET aimode = 'off' WHERE address LIKE '%@start.test'");
	// The large stock would only slow down the later tests.
	$db->query("DELETE m FROM mailmessage m JOIN mailbox b ON b.id = m.mailboxid WHERE b.address LIKE '%@start.test' AND m.fromaddress LIKE '%@stock.test'");
});
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 50, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), 0)'
	. ' ON DUPLICATE KEY UPDATE enabled = 1, credential = COALESCE(credential, VALUES(credential))', [DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'start-' . bin2hex(random_bytes(12)))]);
Mail_Service_Ai::reset();

// 4401 owns "Vertrieb" and edits the shared "Team"; 4402 edits and 4403 reads "Team"; 4404 belongs to tenant 2; 4405
// administrates tenant 1 without membership.
foreach ([4401 => [1, 0], 4402 => [1, 0], 4403 => [1, 0], 4404 => [2, 0], 4405 => [1, 1]] as $id => [$client, $admin])
	$db->insert('user', ['id' => $id, 'name' => 'Start ' . $id, 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => 0]);
$box = static function (string $name, string $type, ?int $owner, array $members) use ($db, $now): int {
	$db->insert('mailbox', ['clientid' => 1, 'name' => $name, 'address' => strtolower($name) . '@start.test', 'type' => $type, 'owneruserid' => $owner, 'aimode' => 'manual',
		'imaphost' => $owner ? 'mail.test' : null, 'imapport' => $owner ? 993 : null, 'imapsecurity' => $owner ? 'tls' : null, 'imapuser' => $owner ? 'x' : null, 'created' => $now]);
	$id = (int)$db->lastInsertId();
	foreach ($members as $user => $canWork) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $id, 'userid' => $user, 'canwork' => $canWork, 'created' => $now]);
	if ($owner) $db->insert('mailboxlog', ['clientid' => 1, 'mailboxid' => $id, 'action' => 'ai_manual', 'actor' => $owner, 'created' => $now]);
	return $id;
};
$sales = $box('Vertrieb', 'personal', 4401, [4401 => 0]);
$team = $box('Team', 'shared', null, [4401 => 1, 4402 => 1, 4403 => 0]);
$counter = 0;
$import = static function (int $mailbox, string $from, string $subject, int $minutesAgo, array $headers = [], string $body = 'Text', bool $seen = false) use ($db, &$counter): int {
	$counter++;
	$raw = "From: $from\r\nTo: <x@start.test>\r\nSubject: $subject\r\nMessage-ID: <start-$counter@example.test>\r\nDate: " . gmdate('D, d M Y H:i:s +0000', time() - $minutesAgo * 60) . "\r\n"
		. implode('', array_map(fn($h) => "$h\r\n", $headers)) . "Content-Type: text/plain; charset=utf-8\r\n\r\n$body\r\n";
	return (new Mail_Service_Import($db))->import(1, $mailbox, $raw, ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 1, 'uid' => 50000 + $counter, 'arrival' => true, 'seen' => $seen])['id'];
};
$result = static function (int $message, string $category, string $priority = 'normal', string $reply = 'nein', string $deadline = '', ?string $due = null, string $state = 'done') use ($db): void {
	$row = $db->fetchRow('SELECT mailboxid, rawsha256 FROM mailmessage WHERE id = ?', [$message]);
	$done = $state === 'done';
	$db->insert('mailai', ['clientid' => 1, 'mailboxid' => (int)$row['mailboxid'], 'mailmessageid' => $message, 'rawsha256' => $row['rawsha256'], 'origin' => 'manual', 'requestedby' => 4401, 'state' => $state,
		'category' => $done ? $category : null, 'priority' => $done ? $priority : null, 'reply' => $done ? $reply : null, 'summary' => $done ? 'Zusammenfassung' : null, 'deadline' => $done && $deadline !== '' ? $deadline : null,
		'duedate' => $due, 'error' => $state === 'failed' ? 'timeout' : null, 'created' => gmdate('Y-m-d H:i:s'), 'requested' => gmdate('Y-m-d H:i:s'), 'finished' => gmdate('Y-m-d H:i:s'), 'checked' => $done ? gmdate('Y-m-d H:i:s') : null]);
};
$inbox = static function (int $user, int $client = 1): Mail_Model_Inbox { mailActor($user, $client); return new Mail_Model_Inbox(); };
$follow = static function (int $user) use ($berlin): Mail_Service_Follow { mailActor($user, 1); return new Mail_Service_Follow($berlin); };
$change = static fn(int $user, int $id, string $op, string $value, string $waitingon = '', string $scope = 'team') => $follow($user)->change($inbox($user)->message($id), $op, $value,
	(int)$db->fetchOne('SELECT revision FROM mailfollow WHERE mailmessageid = ? AND userid = ?', [$id, $scope === 'private' ? 4401 : 0]), $waitingon, $scope);

// --- 20,000 existing mails, read and done with, older than the trip -----------------------------------------------
$started = microtime(true);
foreach ([$sales => 14000, $team => 6000] as $mailbox => $number) {
	$db->query("INSERT INTO mailmessage (clientid, mailboxid, sourcekey, source, folder, fromname, fromaddress, subject, receivedutc, parsestatus, rawpath, rawsize, rawsha256, bulkkind, seenatimport, created, bodytext)"
		. " SELECT 1, ?, SHA2(CONCAT('start-stock-', ?, '-', seq), 256), 'imap', 'INBOX', CONCAT('Kunde ', seq MOD 400), CONCAT('kunde', seq MOD 400, '@stock.test'), CONCAT('Vorgang ', seq),"
		. " UTC_TIMESTAMP() - INTERVAL (20 + seq MOD 700) DAY - INTERVAL seq SECOND, 'complete', 'files/mail/x', 1, REPEAT('a', 64), '', 1, UTC_TIMESTAMP(), CONCAT('Guten Tag, zu Vorgang ', seq, ' anbei die Unterlagen.')"
		. " FROM seq_1_to_$number", [$mailbox, $mailbox]);
}
check((int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid IN (?, ?)', [$sales, $team]) === 20000, '20,000 existing mails');
$stocked = round(microtime(true) - $started, 2);

// --- 400 new mails during the trip ----------------------------------------------------------------------------------
$minutes = 7 * 24 * 60;
$ids = [];
$add = static function (string $kind, int $mailbox, string $from, string $subject, array $headers = [], string $body = 'Text', bool $seen = false) use (&$ids, &$minutes, $import): int {
	$minutes -= 25;
	return $ids[$kind][] = $import($mailbox, $from, $subject, $minutes, $headers, $body, $seen);
};
for ($i = 1; $i <= 150; $i++) $add('ads', $sales, 'Angebote <news@shop.test>', "Angebot der Woche $i", ['List-Id: <angebote.shop.test>']);
for ($i = 1; $i <= 120; $i++) $add('ads', $team, 'Fachverband <news@verband.test>', "Verbandsnews $i", ['List-Id: <news.verband.test>']);
$overdue = $add('overdue', $sales, 'Kunde Nord <einkauf@kunde-nord.test>', 'Angebot Kühlzelle – bis gestern erbeten', [], 'Bitte senden Sie uns das Angebot bis gestern.');
$result($overdue, 'Angebotsanfrage', 'normal', 'ja', 'bis gestern');
$change(4401, $overdue, 'deadline', $day(-1));
$dueToday = $add('today', $team, 'Kunde Ost <service@kunde-ost.test>', 'Wartungstermin bestätigen');
$change(4401, $dueToday, 'followup', $day(0));
$urgent = $add('urgent', $team, 'Markt Süd <technik@markt-sued.test>', 'Störung Kühlraum – Temperatur steigt');
$result($urgent, 'Service', 'dringend', 'ja');
$replyToday = $add('reply', $sales, 'Kunde West <info@kunde-west.test>', 'Rückfrage zur Abholung', [], 'Können wir die Geräte nächste Woche abholen?');
$result($replyToday, 'Sonstiges', 'normal', 'ja');
// We waited for a customer: our request was answered.
$waited = $add('waited', $team, 'Kunde Süd <einkauf@kunde-sued.test>', 'Freigabe Zeichnung');
$change(4401, $waited, 'need', 'waiting', 'customer');
$waitedId = $db->fetchOne('SELECT messageid FROM mailmessage WHERE id = ?', [$waited]);
$answer = $add('answer', $team, 'Kunde Süd <einkauf@kunde-sued.test>', 'AW: Freigabe Zeichnung', ["In-Reply-To: <$waitedId>", "References: <$waitedId>"], 'Freigegeben.');
$result($answer, 'Sonstiges');
$waiting = $add('waiting', $sales, 'Lieferant <verkauf@lieferant.test>', 'Preisanfrage Verdichter');
$change(4401, $waiting, 'need', 'waiting', 'supplier');
$later = $add('later', $sales, 'Lieferant <verkauf@lieferant.test>', 'Liefertermin nächste Woche bestätigen', [], 'Bitte bestätigen Sie den Liefertermin bis nächsten Freitag.');
$result($later, 'Lieferung', 'normal', 'nein', 'bis nächsten Freitag', $day(7));
$laterSoon = $add('later', $sales, 'Lieferant <verkauf@lieferant.test>', 'Abholung übermorgen', [], 'Abholung übermorgen.');
$result($laterSoon, 'Lieferung', 'normal', 'nein', 'übermorgen', $day(2));
$unclear = $add('unclear', $sales, 'Kunde Nord <einkauf@kunde-nord.test>', 'Rückmeldung Ende nächster Woche', [], 'Melden Sie sich Ende nächster Woche.');
$result($unclear, 'Sonstiges', 'normal', 'nein', 'Ende nächster Woche');
$internal = $add('internal', $team, 'Kollegin <kollegin@start.test>', 'Bitte Rechnung prüfen');
$change(4401, $internal, 'need', 'internal');
$single = $add('single', $sales, 'Unbekannt <info@neu.test>', 'Kurze Frage');
$failed = $add('failed', $sales, 'Unbekannt <info@neu2.test>', 'Anhang folgt');
$result($failed, '', 'normal', 'nein', '', null, 'failed');
$done = $add('done', $sales, 'Kunde Nord <einkauf@kunde-nord.test>', 'Danke für das Angebot');
$result($done, 'Angebotsanfrage', 'normal', 'ja');
$inbox(4401)->flag($done, 'done');
// A private reminder of 4401 in the shared mailbox: due for 4401 only.
$reminded = $add('reminded', $team, 'Kunde Ost <service@kunde-ost.test>', 'Ersatzteilliste');
$result($reminded, 'Sonstiges');
$change(4401, $reminded, 'followup', $day(0), '', 'private');
// An urgent AI hint does not replace what people decided: waiting stays waiting.
$decided = $add('decided', $sales, 'Kunde West <info@kunde-west.test>', 'Dringend: Termin', [], 'Dringend!');
$result($decided, 'Service', 'dringend', 'ja');
$change(4401, $decided, 'need', 'waiting', 'customer');
// Routine mail of the personal mailbox, read and checked, nothing to do (an arrival in the shared one is an open request).
while (count(array_merge(...array_values($ids))) < 380) $result($add('routine', $sales, 'Info <info@routine.test>', 'Rundschreiben ' . count($ids['routine'] ?? []), [], 'Text', true), 'Sonstiges');
// Unread, not checked yet: to check without AI.
while (count(array_merge(...array_values($ids))) < 400) $add('unchecked', $sales, 'Neu <neu@kunden.test>', 'Neue Nachricht ' . count($ids['unchecked'] ?? []));
check(count(array_merge(...array_values($ids))) === 400, '400 new mails');
$unchecked = count($ids['unchecked']);

// --- Order of "Was ist offen?" and the first matters -----------------------------------------------------------------
$open = $inbox(4401)->messages(null, 1, ['view' => 'open'], $berlin);
$rows = array_column($open['rows'], null, 'id');
$rank = static fn(int $id) => (int)($rows[$id]['openrank'] ?? 0);
check($rank($overdue) === 1 && $rank($dueToday) === 1 && $rank($reminded) === 1 && $rank($urgent) === 2 && $rank($replyToday) === 3 && $rank($waited) === 3 && $rank($later) === 4 && $rank($laterSoon) === 4
	&& $rank($internal) === 4 && $rank($answer) === 4 && $rank($waiting) === 5 && $rank($decided) === 5 && $rank($unclear) === 7 && $rank($single) === 7 && $rank($failed) === 7 && !isset($rows[$done])
	&& array_values(array_intersect(array_keys($rows), $ids['ads'])) === [$ids['ads'][269], $ids['ads'][149]] && $rank($ids['ads'][149]) === 7 && $rank($ids['ads'][269]) === 7 && !array_intersect(array_keys($rows), $ids['routine']),
	'Ranks: overdue, due today and a private reminder due; urgent; replies (also the matter whose customer answered while we waited); later deadlines, internal work and the team\'s open answer; waiting; to check'
	. ' (each of the two new lists once, by its newest issue); done, routine and the earlier issues not open: '
	. json_encode(array_map('intval', array_column($open['rows'], 'openrank', 'id'))));
$order = array_map('intval', array_column($open['rows'], 'id'));
check(array_search($laterSoon, $order) < array_search($later, $order) && array_search($later, $order) < array_search($internal, $order), 'Within "Bearbeiten" the earliest deadline first, then the rest');
check($open['total'] === 17 + $unchecked, 'Open: 15 matters, the newest issues of two lists and the unread unchecked ones: ' . $open['total']);
$first = $inbox(4401)->first(null, null, [], $berlin);
check(array_map('intval', array_column($first, 'id')) === array_slice($order, 0, 5) && count($first) === Mail_Model_Inbox::FIRST && (int)$first[0]['openrank'] === 1
	&& max(array_map('intval', array_column($first, 'openrank'))) <= 3, 'The first matters: the top of the open view, due before urgent before a reply, at most five');
$hint = $inbox(4401)->hints($open['rows']);
check($hint[$unclear]['duedate'] === null && (string)$hint[$unclear]['deadline'] === 'Ende nächster Woche', 'An unclear deadline has no day; the list says "Datum prüfen"');

// --- Numbers per rank are exactly the messages behind them -------------------------------------------------------------
$triage = $inbox(4401)->triage(null, null, [], $berlin);
check($triage['ranks'] === [1 => 3, 2 => 1, 3 => 2, 4 => 4, 5 => 2, 7 => 5 + $unchecked], 'Counted per rank: ' . json_encode($triage['ranks']));
$all = [];
foreach (Mail_Model_Inbox::OPEN_RANKS as $number => $name) {
	$set = $inbox(4401)->messages(null, 1, Mail_Model_Inbox::filter(['view' => 'open', 'rank' => $name]), $berlin);
	// A rank without messages here (response) lists none.
	check($set['total'] === ($triage['ranks'][$number] ?? 0) && ($set['total'] === 0 ? $set['rows'] === [] : array_unique(array_map('intval', array_column($set['rows'], 'openrank'))) == [$number]),
		"The number of $name shows exactly its messages");
	$all = array_merge($all, array_map('intval', array_column($set['rows'], 'id')));
}
sort($all);
$sorted = $order;
sort($sorted);
check($all === $sorted, 'The ranks together are the open view, each message once');
check(Mail_Model_Inbox::filter(['view' => '', 'rank' => 'reply'])['rank'] === '' && Mail_Model_Inbox::filter(['view' => 'open', 'rank' => 'first'])['rank'] === ''
	&& Mail_Model_Inbox::invalidFilter(['view' => 'open', 'rank' => 'x']) && Mail_Model_Inbox::narrowed(Mail_Model_Inbox::filter(['view' => 'open', 'rank' => 'due'])),
	'A rank only with the open view and only a known one; a rank narrows (no review of a part)');
// The same numbers within a search, also per mailbox.
$searched = $inbox(4401)->triage(null, null, Mail_Model_Inbox::filter(['q' => 'Kühlzelle']), $berlin);
check($searched['ranks'] === [1 => 1], 'With a search the numbers count the hits only: ' . json_encode($searched['ranks']));
$teamOnly = $inbox(4401)->triage($team, null, [], $berlin);
check(array_sum($teamOnly['ranks']) === count(array_filter($open['rows'], static fn($row) => (int)$row['mailboxid'] === $team))
	&& array_map('intval', array_column($inbox(4401)->first($team, null, [], $berlin), 'id')) === [$reminded, $dueToday, $urgent, $waited], 'One mailbox at a time: its first matters');

// --- At a glance (Block 8): the ten questions over every mailbox the user sees, the same with one mailbox open ----------
$whole = $inbox(4401)->start(null, null, [], $berlin);
$glance = $whole['answers'];
$answer = static fn(string $name) => $glance['questions'][$name];
$entryIds = static fn(string $name, ?array $of = null) => array_column(($of ?? $glance)['questions'][$name]['entries'], 'id');
$salesView = $inbox(4401)->start($sales, null, [], $berlin);
check(array_keys($glance['questions']) === Mail_Model_Inbox::ANSWERS && $salesView['answers'] === $glance, 'With one mailbox open the same ten answers over all: ' . json_encode($salesView['answers']['questions']['today']));
check($salesView['triage']['ranks'] === $inbox(4401)->triage($sales, null, [], $berlin)['ranks'] && $salesView['list']['total'] === $inbox(4401)->messages($sales, 1, Mail_Model_Inbox::rest([], null), $berlin)['total'],
	'The rest of the start view still counts its place: ' . json_encode($salesView['triage']['ranks']));
$rankIds = static fn(int $number) => array_values(array_filter($order, static fn(int $id) => $rank($id) === $number));
check($answer('today')['count'] === $triage['ranks'][1] && $answer('important')['count'] === $triage['ranks'][2] && $answer('reply')['count'] + $answer('callback')['count'] === $triage['ranks'][3]
	&& $answer('internal')['count'] + $glance['unchecked'] === $triage['ranks'][4] && $answer('waiting')['count'] === $triage['ranks'][5], 'Counted as the ranks: ' . json_encode(array_map(static fn(array $q) => $q['count'], $glance['questions'])));
// The ways of the tabs the phone start view shows in the block: all open tasks, responses and those to check, as the tabs.
check($glance['open'] === Mail_Model_Inbox::tasks($triage['ranks']) && $glance['open'] > 0 && $glance['response'] === ($triage['ranks'][6] ?? 0) && $glance['check'] === ($triage['ranks'][7] ?? 0) && $glance['response'] + $glance['check'] > 0,
	'All open, responses and those to check as their tabs: ' . json_encode([$glance['open'], $glance['response'], $glance['check'], $triage['ranks']]));
check($entryIds('today') === array_slice($rankIds(1), 0, 3) && $entryIds('important') === [$urgent] && $entryIds('reply') === $rankIds(3) && $entryIds('waiting') === $rankIds(5)
	&& count($answer('internal')['entries']) === 3, 'The first entries of each question as the open view orders them: ' . json_encode(array_map(static fn(array $q) => array_column($q['entries'], 'id'), $glance['questions'])));
check($answer('deadline')['day'] === $day(2) && $answer('deadline')['count'] === 2 && $entryIds('deadline') === [$laterSoon, $later], 'The next deadline after today and the open messages with a later one: ' . json_encode($answer('deadline')));
check($answer('info')['count'] === $whole['triage']['information'] && $answer('done')['count'] === $whole['triage']['done'] && $entryIds('done') === [$done]
	&& $answer('tidy')['count'] === $whole['tidy']['total'] - $whole['tidy']['single'] && count($answer('tidy')['entries']) === min(1, $answer('tidy')['count']), 'Information, done and what can go without a doubt: ' . json_encode([$answer('info'), $answer('tidy'), $answer('done')]));
check($answer('today')['entries'][0] === ['id' => $overdue, 'mailboxid' => $sales, 'name' => 'Kunde Nord', 'subject' => 'Angebot Kühlzelle – bis gestern erbeten'], 'An entry names its sender and subject: ' . json_encode($answer('today')['entries'][0]));
// A call back only, without a written reply: asked apart; a decision of people (reply) stays a reply.
$db->query("UPDATE mailai SET replykind = 'rueckruf' WHERE mailmessageid = ?", [$replyToday]);
$called = $inbox(4401)->start(null, null, [], $berlin)['answers'];
$db->query("UPDATE mailai SET replykind = 'schriftlich,rueckruf' WHERE mailmessageid = ?", [$replyToday]);
$both = $inbox(4401)->start(null, null, [], $berlin)['answers'];
$db->query('UPDATE mailai SET replykind = NULL WHERE mailmessageid = ?', [$replyToday]);
check($entryIds('callback', $called) === [$replyToday] && $entryIds('reply', $called) === [$waited] && $entryIds('callback', $both) === [] && $entryIds('reply', $both) === $rankIds(3),
	'A call back only is asked apart, a written reply with it stays a reply: ' . json_encode([$called['questions']['callback'], $both['questions']['callback']]));
// Rights: a reader of the team sees the team only, another tenant nothing, an administrator without membership nothing.
$reader = $inbox(4403)->start(null, null, [], $berlin)['answers'];
$readerIds = array_merge(...array_map(static fn(array $q) => array_column($q['entries'], 'mailboxid'), array_values($reader['questions'])));
check($readerIds && !array_diff($readerIds, [$team]) && $reader['questions']['today']['count'] === (int)($inbox(4403)->triage(null, null, [], $berlin)['ranks'][1] ?? 0)
	&& !in_array($reminded, array_column($reader['questions']['today']['entries'], 'id'), true) && $reader['open'] === Mail_Model_Inbox::tasks($inbox(4403)->triage(null, null, [], $berlin)['ranks']),
	'A reader of the team sees the team only, without another user\'s private reminder: ' . json_encode($reader['questions']['today']));
foreach ([[4404, 2], [4405, 1]] as [$user, $client]) {
	$none = $inbox($user, $client)->start(null, null, [], $berlin)['answers'];
	check(!array_filter($none['questions'], static fn(array $q) => $q['count'] > 0 || $q['entries'] || ($q['day'] ?? null) !== null) && $none['unchecked'] + $none['open'] + $none['response'] + $none['check'] === 0, "Nothing at a glance for $user");
}

// --- Situations of daily work, synthetic (a user and mailbox of their own, so the numbers above stay) --------------------
$db->insert('user', ['id' => 4406, 'name' => 'Start 4406', 'password' => 'fixture', 'clientid' => 1, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$cases = $box('Fristen', 'personal', 4406, [4406 => 0]);
$midOf = static fn(int $id) => $db->fetchOne('SELECT messageid FROM mailmessage WHERE id = ?', [$id]);
$openOf = static fn() => array_map('intval', array_column($inbox(4406)->messages(null, 1, ['view' => 'open'], $berlin)['rows'], 'openrank', 'id'));
$allOf = static fn() => array_map('intval', array_column($inbox(4406)->messages(null, 1, [], $berlin)['rows'], 'id'));
// Several older deadlines only the AI named, a deadline a person confirmed for today, a follow-up due today and a new urgent
// message (binding acceptance case, user decision 28.12.): all three current matters are among the first matters, before
// the AI deadlines; within "fällig" what people set comes first, then the AI deadlines by their day. Nothing is hidden or
// done with: the AI deadlines stay due.
$aiOnly = [];
foreach ([12, 10, 9, 8, 6] as $daysAgo) {
	$aiOnly[] = $id = $import($cases, 'Lieferant <termin@fristen-lieferant.test>', "Termin $daysAgo", $daysAgo * 1440);
	$result($id, 'Lieferung', 'normal', 'nein', 'in drei Tagen', $day(3 - $daysAgo));
}
$confirmedToday = $import($cases, 'Kunde <einkauf@fristen-kunde.test>', 'Angebot bis heute', 120);
$result($confirmedToday, 'Angebotsanfrage');
$change(4406, $confirmedToday, 'deadline', $day(0));
$followToday = $import($cases, 'Kunde <einkauf@fristen-kunde.test>', 'Rückruf vereinbart', 180);
$change(4406, $followToday, 'followup', $day(0));
$alarm = $import($cases, 'Anlage <technik@fristen-anlage.test>', 'Störung Anlage 7 (Meldung 4711)', 10);
$result($alarm, 'Service', 'dringend', 'ja');
$caseOrder = array_keys($openOf());
$firstCases = array_map('intval', array_column($inbox(4406)->first(null, null, [], $berlin), 'id'));
check($firstCases === [$confirmedToday, $followToday, $alarm, $aiOnly[0], $aiOnly[1]] && array_slice($caseOrder, 0, 8) === [$confirmedToday, $followToday, ...$aiOnly, $alarm]
	&& array_slice($openOf(), 0, 8, true) === [$confirmedToday => 1, $followToday => 1] + array_fill_keys($aiOnly, 1) + [$alarm => 2],
	'Today\'s confirmed deadline, the follow-up and the urgent message come first, before five older AI deadlines, which stay due: ' . json_encode([$firstCases, $openOf()]));
// Waiting decided by people comes before an unconfirmed AI deadline; the deadline is still shown, its day kept.
$waitedAi = $import($cases, 'Kunde <einkauf@fristen-kunde.test>', 'Rückmeldung zur Zeichnung', 240);
$result($waitedAi, 'Angebotsanfrage', 'normal', 'ja', 'bis gestern', $day(-1));
$change(4406, $waitedAi, 'need', 'waiting', 'customer');
$waitedRow = array_column($inbox(4406)->messages(null, 1, ['view' => 'open'], $berlin)['rows'], null, 'id')[$waitedAi] ?? [];
check((int)($waitedRow['openrank'] ?? 0) === 5 && ($waitedRow['duedate'] ?? null) === $day(-1) && !in_array($waitedAi, array_map('intval', array_column($inbox(4406)->first(null, null, [], $berlin), 'id')), true),
	'Waiting decided: an unconfirmed AI deadline of yesterday does not make it due, its day stays shown: ' . json_encode([$waitedRow['openrank'] ?? null, $waitedRow['duedate'] ?? null]));
// --- What is to be done today (block 1 of 1.3.4), synthetic: a user and mailbox of their own ------------------------------
$db->insert('user', ['id' => 4407, 'name' => 'Start 4407', 'password' => 'fixture', 'clientid' => 1, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$today7 = $box('Heute', 'personal', 4407, [4407 => 0]);
$kinds = static fn(int $id, string $kinds) => $db->update('mailai', ['replykind' => $kinds], ['mailmessageid = ?' => $id]);
$open7 = static fn() => array_column($inbox(4407)->messages(null, 1, ['view' => 'open'], $berlin)['rows'], null, 'id');
$first7 = static fn() => array_map('intval', array_column($inbox(4407)->first(null, null, [], $berlin), 'id'));
// Five equally urgent matters without a day and one order whose customer asks for it today (an obligation of today, the AI
// read its day): the order is among the first matters, before urgency without a day, as is a call back whose AI day passed
// (still owed, overdue first). Urgency words alone name no day.
$urgentNoDay = [];
foreach ([20, 30, 40, 50, 60] as $minutes) {
	$urgentNoDay[] = $id = $import($today7, 'Service <technik@heute-anlage.test>', "Störung Halle $minutes", $minutes);
	$result($id, 'Service', 'dringend', 'ja', 'sofort');
}
$orderToday = $import($today7, 'Kunde <einkauf@heute-kunde.test>', 'Bestellung Lieferung heute', 90);
$result($orderToday, 'Bestellung', 'normal', 'ja', 'heute bis 14 Uhr', $day(0));
$kinds($orderToday, 'handlung');
$passed = $import($today7, 'Kunde <einkauf@heute-kunde.test>', 'Rückruf vorgestern erbeten', 600);
$result($passed, 'Service', 'normal', 'ja', 'bis vorgestern', $day(-2));
$kinds($passed, 'rueckruf');
$rows7 = $open7();
check(Mail_Service_Deadline::resolve('sofort', gmdate('Y-m-d H:i:s'), $berlin) === null && Mail_Service_Deadline::resolve('dringend, umgehend, asap', gmdate('Y-m-d H:i:s'), $berlin) === null
	&& $rows7[$urgentNoDay[0]]['duedate'] === null && (int)$rows7[$urgentNoDay[0]]['openrank'] === 2, 'Urgency words alone name no day');
check($first7() === [$passed, $orderToday, ...array_slice($urgentNoDay, 0, 3)] && (int)$rows7[$orderToday]['openrank'] === 1 && $rows7[$orderToday]['duedate'] === $day(0)
	&& (int)$rows7[$passed]['openrank'] === 1 && $rows7[$passed]['duedate'] === $day(-2) && (int)$rows7[$passed]['openpast'] === 0,
	'An obligation of today and an overdue call back come before five urgent matters without a day: ' . json_encode($first7()));
$start7 = $inbox(4407)->start($today7, null, Mail_Model_Inbox::filter([]), $berlin);
check(array_map('intval', array_column($start7['first'], 'id')) === $first7() && $start7['triage']['ranks'][1] === 2 && $start7['triage']['ranks'][2] === 5,
	'The start view lists the same first matters and counts the ranks as before: ' . json_encode([array_column($start7['first'], 'id'), $start7['triage']['ranks']]));
// What people set still comes first: a follow-up today puts a reply before the order of today.
$followed7 = $import($today7, 'Kunde <einkauf@heute-kunde.test>', 'Angebot nachfassen', 700);
$result($followed7, 'Angebotsanfrage', 'normal', 'ja');
$change(4407, $followed7, 'followup', $day(0));
check($first7() === [$followed7, $passed, $orderToday, ...array_slice($urgentNoDay, 0, 2)], 'A follow-up of today before the AI deadlines: ' . json_encode($first7()));
// Login links with a day and a time: never overdue nor due today, also on an old result whose category asks something
// (before instruction version 5, Buchhaltung) or one that names an action; the notice about the account stays to check.
$linkYesterday = $import($today7, 'Portal <noreply@heute-portal.test>', 'Ihr Anmeldelink', 1500, ['Auto-Submitted: auto-generated'], 'Ihr Anmeldelink ist gültig bis gestern 10:15 Uhr.');
$result($linkYesterday, 'Buchhaltung', 'normal', 'nein', 'gültig bis ' . (new DateTimeImmutable($day(-1)))->format('d.m.Y') . ' 10:15', $day(-1));
$db->update('mailai', ['replykind' => null], ['mailmessageid = ?' => $linkYesterday]);
$linkToday = $import($today7, 'Portal <noreply@heute-portal.test>', 'Neue Anmeldung: Ihr Bestätigungscode', 30, [], 'Ihr Bestätigungscode ist heute bis 18:30 Uhr gültig.');
$result($linkToday, 'Sonstiges', 'normal', 'nein', 'heute bis 18:30', $day(0));
$kinds($linkToday, 'handlung');
// A real order with a short deadline of today from the same kind of sender stays due today.
$shortOrder = $import($today7, 'Portal <noreply@heute-portal.test>', 'Auftrag 77: Freigabe erforderlich', 45, [], 'Bitte geben Sie den Auftrag heute bis 16 Uhr frei.');
$result($shortOrder, 'Bestellung', 'normal', 'ja', 'heute bis 16 Uhr', $day(0));
$kinds($shortOrder, 'handlung');
$rows7 = $open7();
$state7 = static fn(int $id) => [(int)($rows7[$id]['openrank'] ?? 0), (int)($rows7[$id]['aiexpired'] ?? 0), $rows7[$id]['duedate'] ?? null];
check($state7($linkYesterday) === [7, 2, null] && $state7($linkToday) === [7, 2, null] && $state7($shortOrder) === [1, 0, $day(0)]
	&& !array_intersect([$linkYesterday, $linkToday], $first7()) && in_array($shortOrder, $first7(), true),
	'A login link of yesterday or today with a time is no task, its account notice stays to check; a short order of today stays due: ' . json_encode(array_map($state7, [$linkYesterday, $linkToday, $shortOrder])));
// The conversation: a pickup the AI read for two days ago; the carrier's reply to it (by In-Reply-To) names a new day, so that
// day counts and the earlier one names none (no second task). A reply without a day, a message with the same subject but no
// header link, and our own answer change nothing: the passed day stays, its state to check (openpast), after the urgent ones.
$pickup = $import($today7, 'Spedition <dispo@heute-spedition.test>', 'Abholung Palette 12', 4 * 1440, [], 'Abholung am Montag zwischen 10 und 12 Uhr.');
$result($pickup, 'Lieferung', 'normal', 'nein', 'Abholung ' . (new DateTimeImmutable($day(-2)))->format('d.m.'), $day(-2));
$kinds($pickup, 'handlung');
$moved = $import($today7, 'Spedition <dispo@heute-spedition.test>', 'AW: Abholung Palette 12', 2 * 1440, ['In-Reply-To: <' . trim((string)$midOf($pickup), '<>') . '>'], 'Die Abholung verschieben wir.');
$result($moved, 'Lieferung', 'normal', 'nein', 'neuer Termin ' . (new DateTimeImmutable($day(3)))->format('d.m.'), $day(3));
$kinds($moved, 'handlung');
$stale = $import($today7, 'Spedition <dispo@heute-spedition.test>', 'Abholung Palette 14', 4 * 1440, [], 'Abholung am Montag.');
$result($stale, 'Lieferung', 'normal', 'nein', 'Abholung ' . (new DateTimeImmutable($day(-2)))->format('d.m.'), $day(-2));
$kinds($stale, 'handlung');
$noDay = $import($today7, 'Spedition <dispo@heute-spedition.test>', 'AW: Abholung Palette 14', 2 * 1440, ['In-Reply-To: <' . trim((string)$midOf($stale), '<>') . '>'], 'Wir melden uns.');
$result($noDay, 'Lieferung', 'normal', 'nein');
$sameSubject = $import($today7, 'Spedition <dispo@heute-spedition.test>', 'AW: Abholung Palette 14', 1440, [], 'Neuer Termin folgt.');
$result($sameSubject, 'Lieferung', 'normal', 'nein', 'neuer Termin ' . (new DateTimeImmutable($day(4)))->format('d.m.'), $day(4));
$rows7 = $open7();
$state7 = static fn(int $id) => [(int)($rows7[$id]['openrank'] ?? 0), (int)($rows7[$id]['aiexpired'] ?? 0), $rows7[$id]['duedate'] ?? null];
check($state7($moved) === [4, 0, $day(3)] && ($rows7[$pickup]['duedate'] ?? null) === null && (int)($rows7[$pickup]['openrank'] ?? 0) !== 1
	&& $state7($stale) === [1, 0, $day(-2)] && (int)$rows7[$stale]['openpast'] === 1 && !in_array($stale, $first7(), true) && $state7($sameSubject) === [4, 0, $day(4)],
	'A new day in a reply by its headers takes the place of the earlier one; without a day or by the subject alone the passed day stays: ' . json_encode(array_map($state7, [$pickup, $moved, $stale, $noDay, $sameSubject])));
// A later reply with a day that was deleted on the server, or one in a folder of a shared mailbox not released to its
// members, takes nothing away; once the folder is released, its day counts.
$gone = $import($today7, 'Spedition <dispo@heute-spedition.test>', 'AW: Abholung Palette 14', 600, ['In-Reply-To: <' . trim((string)$midOf($stale), '<>') . '>'], 'Neuer Termin.');
$result($gone, 'Lieferung', 'normal', 'nein', 'neuer Termin ' . (new DateTimeImmutable($day(5)))->format('d.m.'), $day(5));
$db->update('mailmessage', ['serverdeleted' => gmdate('Y-m-d H:i:s')], ['id = ?' => $gone]);
$team7 = $box('Heuteteam', 'shared', null, [4407 => 1]);
$teamPickup = $import($team7, 'Spedition <dispo@heute-spedition.test>', 'Abholung Palette 16', 4 * 1440, [], 'Abholung am Montag.');
$result($teamPickup, 'Lieferung', 'normal', 'nein', 'Abholung ' . (new DateTimeImmutable($day(-2)))->format('d.m.'), $day(-2));
$kinds($teamPickup, 'handlung');
$teamMoved = $import($team7, 'Spedition <dispo@heute-spedition.test>', 'AW: Abholung Palette 16', 2 * 1440, ['In-Reply-To: <' . trim((string)$midOf($teamPickup), '<>') . '>'], 'Die Abholung verschieben wir.');
$result($teamMoved, 'Lieferung', 'normal', 'nein', 'neuer Termin ' . (new DateTimeImmutable($day(3)))->format('d.m.'), $day(3));
$db->update('mailmessage', ['folder' => 'Spedition'], ['id = ?' => $teamMoved]);
$stateIn = static fn(array $rows, int $id) => [(int)($rows[$id]['openrank'] ?? 0), (int)($rows[$id]['aiexpired'] ?? 0), $rows[$id]['duedate'] ?? null];
$rows7 = $open7();
$hidden = [$stateIn($rows7, $stale), $stateIn($rows7, $teamPickup)];
$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $team7, 'name' => 'Spedition', 'pathdelimiter' => '/', 'syncenabled' => 1, 'selectable' => 1, 'created' => $now]);
$rows7 = $open7();
check($hidden === [[1, 0, $day(-2)], [1, 0, $day(-2)]] && ($rows7[$teamPickup]['duedate'] ?? null) === null,
	'A deleted reply or one in a folder not released takes no day away; a released one does: ' . json_encode([$hidden, $stateIn($rows7, $teamPickup)]));
// The reply may also answer our answer: one sent through DEWAWI (accepted; a failed send links nothing) or our own answer
// found in the mailbox from its address. Its new day takes the place of the earlier one as well (each link, VM-227).
$answered = $drafts = [];
foreach (['sent' => 'accepted', 'failed' => 'failed', 'found' => null] as $way => $sendState) {
	$asked = $import($today7, 'Spedition <dispo@heute-spedition.test>', "Abholung Palette $way", 4 * 1440, [], 'Abholung am Montag.');
	$result($asked, 'Lieferung', 'normal', 'nein', 'Abholung ' . (new DateTimeImmutable($day(-2)))->format('d.m.'), $day(-2));
	$kinds($asked, 'handlung');
	if ($sendState !== null) {
		$db->insert('maildraft', ['clientid' => 1, 'userid' => 4407, 'mailboxid' => $today7, 'kind' => 'reply', 'sourceid' => $asked, 'state' => 'sent', 'created' => $now, 'modified' => $now]);
		$drafts[] = (int)$db->lastInsertId();
		$db->insert('mailsend', ['clientid' => 1, 'userid' => 4407, 'draftid' => end($drafts), 'revision' => 1, 'fingerprint' => str_repeat('b', 64), 'mailboxid' => $today7, 'kind' => 'reply', 'sourceid' => $asked,
			'state' => $sendState, 'messageid' => "answer-$way@start.test", 'created' => gmdate('Y-m-d H:i:s', time() - 3 * 86400), 'finished' => gmdate('Y-m-d H:i:s', time() - 3 * 86400)]);
		$ours = "answer-$way@start.test";
	} else $ours = trim((string)$midOf($import($today7, 'Heute <heute@start.test>', "AW: Abholung Palette $way", 3 * 1440, ['In-Reply-To: <' . trim((string)$midOf($asked), '<>') . '>'], 'Wir holen am Montag ab.', true)), '<>');
	$reply = $import($today7, 'Spedition <dispo@heute-spedition.test>', "AW: AW: Abholung Palette $way", 2 * 1440, ["In-Reply-To: <$ours>"], 'Die Abholung verschieben wir.');
	$result($reply, 'Lieferung', 'normal', 'nein', 'neuer Termin ' . (new DateTimeImmutable($day(3)))->format('d.m.'), $day(3));
	$answered[$way] = $asked;
}
$rows7 = $open7();
check(isset($rows7[$answered['sent']], $rows7[$answered['found']]) && $rows7[$answered['sent']]['duedate'] === null && $rows7[$answered['found']]['duedate'] === null
	&& (int)$rows7[$answered['sent']]['openrank'] !== 1 && (int)$rows7[$answered['found']]['openrank'] !== 1 && $stateIn($rows7, $answered['failed']) === [1, 0, $day(-2)],
	'A new day in the reply to our answer takes the place of the earlier one; after a failed send it does not: ' . json_encode(array_map(static fn(int $id) => $stateIn($rows7, $id), $answered)));
// The compose flows expect no drafts of their own client: the sent ones of this case go again.
$db->delete('mailsend', 'draftid IN (' . implode(',', $drafts) . ')');
$db->delete('maildraft', 'id IN (' . implode(',', $drafts) . ')');
// In a shared mailbox a sign-in notice whose link ended is to be checked as in a personal one: open on its arrival is
// nobody's action; once a person takes it up, it is their work. Done with afterwards.
$teamLink = $import($team7, 'Portal <noreply@heute-portal.test>', 'Ihr Anmeldelink', 1500, [], 'Ihr Anmeldelink ist gültig bis gestern 10:15 Uhr.');
$result($teamLink, 'Buchhaltung', 'normal', 'nein', 'gültig bis ' . (new DateTimeImmutable($day(-1)))->format('d.m.Y') . ' 10:15', $day(-1));
$db->update('mailai', ['replykind' => null], ['mailmessageid = ?' => $teamLink]);
$arrived = [$db->fetchOne('SELECT workstate FROM mailmessage WHERE id = ?', [$teamLink]), $stateIn($open7(), $teamLink)];
$db->update('mailmessage', ['workstate' => 'progress', 'workuserid' => 4407, 'workby' => 4407], ['id = ?' => $teamLink]);
$taken = $stateIn($open7(), $teamLink);
$db->update('mailmessage', ['workstate' => 'done'], ['id = ?' => $teamLink]);
check($arrived === ['open', [7, 2, null]] && $taken === [4, 2, null] && !in_array($teamLink, $first7(), true),
	'A login link that ended in a shared mailbox is to be checked, taken up it is work: ' . json_encode([$arrived, $taken]));
// An obligation of its own stays: the earlier message also asked for a written reply, which the new day does not answer.
$db->update('mailai', ['reply' => 'ja', 'replykind' => 'handlung,schriftlich'], ['mailmessageid = ?' => $pickup]);
check((int)($open7()[$pickup]['openrank'] ?? 0) === 3 && $open7()[$pickup]['duedate'] === null, 'Its own reply stays open without the earlier day');
// Our answer sent, then delivery reports (failed, delayed, partly delivered) and a message with a similar subject without any
// reference: none is answered, sent again, linked or done with, the answered message keeps its place; all stay findable.
$asked = $import($cases, 'Kunde <einkauf@fristen-kunde.test>', 'Anfrage Kälteanlage', 300);
$result($asked, 'Sonstiges', 'normal', 'ja');
$unanswered = $openOf()[$asked] ?? 0;
$ours = $import($cases, 'Fristen <fristen@start.test>', 'AW: Anfrage Kälteanlage', 200, ['In-Reply-To: <' . $midOf($asked) . '>', 'References: <' . $midOf($asked) . '>'], 'Angebot anbei.', true);
$after = static fn() => [$openOf()[$asked] ?? 0, $db->fetchRow("SELECT workstate, mark FROM mailmessage WHERE id = ?", [$asked]), (int)$db->fetchOne('SELECT COUNT(*) FROM mailsend WHERE clientid = 1'),
	(int)$db->fetchOne('SELECT COUNT(*) FROM mailmessagelink WHERE clientid = 1 AND mailmessageid IN (SELECT id FROM mailmessage WHERE mailboxid = ?)', [$cases]), $db->fetchAll('SELECT * FROM mailfollow WHERE mailmessageid = ?', [$asked])];
$answeredState = $after();
$report = static function (string $action, string $status, string $subject) use ($db, $cases, &$counter, $midOf, $ours): int {
	$counter++;
	$raw = "From: Mail Delivery System <mailer-daemon@relay.test>\r\nTo: <fristen@start.test>\r\nSubject: $subject\r\nMessage-ID: <report-$counter@relay.test>\r\nAuto-Submitted: auto-replied\r\nDate: "
		. gmdate('D, d M Y H:i:s +0000', time() - 60) . "\r\nMIME-Version: 1.0\r\nContent-Type: multipart/report; report-type=delivery-status; boundary=\"r$counter\"\r\n\r\n--r$counter\r\n"
		. "Content-Type: text/plain; charset=utf-8\r\n\r\nDelivery report.\r\n--r$counter\r\nContent-Type: message/delivery-status\r\n\r\nReporting-MTA: dns; relay.test\r\n\r\nFinal-Recipient: rfc822; einkauf@fristen-kunde.test\r\n"
		. "Action: $action\r\nStatus: $status\r\n\r\n--r$counter\r\nContent-Type: text/rfc822-headers\r\n\r\nMessage-ID: <" . $midOf($ours) . ">\r\nSubject: AW: Anfrage Kälteanlage\r\n\r\n--r$counter--\r\n";
	return (new Mail_Service_Import($db))->import(1, $cases, $raw, ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 1, 'uid' => 50000 + $counter, 'arrival' => true, 'seen' => false])['id'];
};
$reports = [$report('failed', '5.1.1', 'Unzustellbar: AW: Anfrage Kälteanlage'), $report('delayed', '4.4.7', 'Verzögert: AW: Anfrage Kälteanlage'),
	$report('failed', '5.2.2', 'Teilweise zugestellt: AW: Anfrage Kälteanlage'), $import($cases, 'Kollege <kollege@fristen-kunde.test>', 'Unzustellbar: AW: Anfrage Kälteanlage', 5)];
check($unanswered === 3 && $answeredState[0] !== 3 && $after() === $answeredState && !array_diff($reports, $allOf()),
	'Delivery reports and a similar subject change nothing of the answered message, send and link nothing, and stay findable: ' . json_encode([$unanswered, $answeredState[0], $after()[0]]));
// What the reports say comes from their status part only (U4, user decision 28.12.): failed, delayed and failed for the one
// recipient of the third, whatever its subject says; the message with a similar subject is none. Each names our answer:
// its page and the answered message show the reports as a hint, nothing else changes. Unread they are to check one by one.
$deliveryRows = $db->fetchAssoc('SELECT id, deliveryreport, deliveryfor FROM mailmessage WHERE id IN (' . implode(',', $reports) . ')');
$reportRows = array_column($inbox(4406)->messages(null, 1, ['view' => 'open'], $berlin)['rows'], null, 'id');
$aboutAsked = array_column($inbox(4406)->deliveryReports($inbox(4406)->message($asked)), 'report', 'id');
$firstReport = $inbox(4406)->delivery($inbox(4406)->message($reports[0]));
check(array_column($deliveryRows, 'deliveryreport', 'id') == [$reports[0] => 'failed', $reports[1] => 'delayed', $reports[2] => 'failed', $reports[3] => null]
	&& array_column(array_slice($deliveryRows, 0, 3), 'deliveryfor') === array_fill(0, 3, $midOf($ours)) && $deliveryRows[$reports[3]]['deliveryfor'] === null
	&& $firstReport == ['report' => 'failed', 'recipients' => [['recipient' => 'einkauf@fristen-kunde.test', 'action' => 'failed', 'status' => '5.1.1']], 'reported' => $ours]
	&& $aboutAsked == [$reports[0] => 'failed', $reports[1] => 'delayed', $reports[2] => 'failed'] && array_keys($inbox(4406)->deliveryReports($inbox(4406)->message($ours))) === [0, 1, 2]
	&& $inbox(4406)->deliveryReports($inbox(4406)->message($reports[3])) === [] && $inbox(4406)->delivery($inbox(4406)->message($reports[3])) === null
	&& array_map(static fn(int $id) => [(int)($reportRows[$id]['openrank'] ?? 0), $reportRows[$id]['businesssign'] ?? null], array_slice($reports, 0, 3)) === array_fill(0, 3, [7, 'delivery'])
	&& $after() === $answeredState, 'Delivery reports: read from their status part, linked to our answer by its Message-ID, a hint at the answered message, to check one by one; nothing else changes: '
	. json_encode([$deliveryRows, $aboutAsked, $firstReport]));
// A corrected version with and without a reference, a fault and its all-clear with the same and another number, and two
// equal messages with different technical identities: each stays a message of its own, nothing is done with, hidden or
// merged automatically, the fault stays urgent.
$offer = $import($cases, 'Lieferant <preise@fristen-lieferant.test>', 'Preisliste 2027', 400);
$result($offer, 'Angebot');
$offerRank = $openOf()[$offer] ?? 0;
$variants = [$import($cases, 'Lieferant <preise@fristen-lieferant.test>', 'Korrektur: Preisliste 2027', 30, ['In-Reply-To: <' . $midOf($offer) . '>', 'References: <' . $midOf($offer) . '>']),
	$import($cases, 'Lieferant <preise@fristen-lieferant.test>', 'Korrektur: Preisliste 2027', 20), $import($cases, 'Anlage <technik@fristen-anlage.test>', 'Entwarnung Anlage 7 (Meldung 4711)', 8),
	$import($cases, 'Anlage <technik@fristen-anlage.test>', 'Entwarnung Anlage 7 (Meldung 4712)', 7), $import($cases, 'Info <info@fristen-info.test>', 'Hinweis', 6), $import($cases, 'Info <info@fristen-info.test>', 'Hinweis', 6)];
foreach (array_slice($variants, 2, 2) as $id) $result($id, 'Sonstiges');
check(count(array_unique($variants)) === 6 && !array_diff([$offer, $alarm, ...$variants], $allOf()) && ($openOf()[$offer] ?? 0) === $offerRank && ($openOf()[$alarm] ?? 0) === 2
	&& !$db->fetchOne("SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND (workstate IS NOT NULL OR mark IS NOT NULL)", [$cases]),
	'Corrections, an all-clear and equal messages stay separate; nothing is done with, hidden or merged; the fault stays urgent');

// --- Findability over all pages: every new mail once in "Alle", the first matters within the first page ----------------
$seen = [];
for ($page = 1; $page <= 9; $page++) foreach ($inbox(4401)->messages(null, $page, [], $berlin)['rows'] as $row) $seen[] = (int)$row['id'];
$new = array_merge(...array_values($ids));
check(count($seen) === count(array_unique($seen)) && !array_diff($new, $seen), 'Every new mail is found once over the pages of "Alle"');

// --- Rights --------------------------------------------------------------------------------------------------------
$reader = $inbox(4403)->triage(null, null, [], $berlin);
$readerOpen = array_map('intval', array_column($inbox(4403)->messages(null, 1, ['view' => 'open'], $berlin)['rows'], 'id'));
$readerRanks = array_map('intval', array_column($inbox(4403)->messages(null, 1, ['view' => 'open'], $berlin)['rows'], 'openrank', 'id'));
// The reminder is 4401's own: for the reader the message is as it arrived, and the AI read nothing to do (Block 8 (a)), so
// it is information, not open, exactly as without the reminder.
check(!in_array($overdue, $readerOpen, true) && !isset($readerRanks[$reminded]) && in_array($urgent, $readerOpen, true) && in_array($dueToday, $readerOpen, true)
	&& !array_intersect(array_map('intval', array_column($inbox(4403)->first(null, null, [], $berlin), 'id')), [$overdue, $replyToday]),
	'A reader of the team sees its matters, never the personal mailbox; another user\'s private reminder makes nothing due for the reader');
check((int)($inbox(4402)->triage(null, null, [], $berlin)['ranks'][1] ?? 0) === 1, 'A colleague: only the team follow-up is due, not 4401\'s private reminder');
check(array_sum($inbox(4404, 2)->triage(null, null, [], $berlin)['ranks']) === 0 && $inbox(4404, 2)->first(null, null, [], $berlin) === [] && array_sum($inbox(4405)->triage(null, null, [], $berlin)['ranks']) === 0
	&& $inbox(4405)->tidy(null, null, [], $berlin, 0)['total'] === 0, 'Other tenant and an administrator without membership see no numbers and no matters');

// --- Without AI: decisions, follow-ups and unchecked mail stay findable --------------------------------------------
$db->update('mailaiaccess', ['enabled' => 0], ['clientid = ?' => 1]);
Mail_Service_Ai::reset();
$plain = $inbox(4401)->triage(null, null, [], $berlin);
check(($plain['ranks'][1] ?? 0) === 3 && ($plain['ranks'][4] ?? 0) === 3 && ($plain['ranks'][5] ?? 0) === 2 && $inbox(4401)->messages(null, 1, ['q' => 'Anhang folgt'], $berlin)['total'] === 1,
	'Without AI the decided deadline, follow-ups, internal work and waiting stay; every mail is still found: ' . json_encode($plain['ranks']));
$db->update('mailaiaccess', ['enabled' => 1], ['clientid = ?' => 1]);
Mail_Service_Ai::reset();

// --- Preview of a row (part 2): the sender's own words from the stored text, nothing else -----------------------------
$preview = static fn(string $text, string $html = '', int $attachments = 0) => Mail_Model_Inbox::preview($text, $html, $attachments);
$reply = $preview("Hallo Frau Berg,\n\nkönnen Sie uns bis Freitag ein Angebot für 3 Pumpen K40 schicken?\nDanke!\n\nMit freundlichen Grüßen\nMax Muster\nTel. 0123 456\n\n"
	. "Am 12.12.2026 um 10:00 schrieb Lena Berg <lena@buero.test>:\n> Wir haben die Unterlagen.\n> Gruß Lena");
check($reply === ['line' => 'können Sie uns bis Freitag ein Angebot für 3 Pumpen K40 schicken? Danke!', 'more' => '', 'attachment' => false, 'secret' => false], 'Preview without greeting, closing, signature and quote: ' . json_encode($reply, JSON_UNESCAPED_UNICODE));
$forward = $preview("Bitte prüfen.\n\n-----Ursprüngliche Nachricht-----\nVon: Lieferant\nBetreff: Preise");
check($forward['line'] === 'Bitte prüfen.', 'Preview without forwarded history');
$turkish = $preview("Merhaba Ayşe Hanım,\n\nCumaya kadar 3 pompa için teklif gönderebilir misiniz?\n\nSaygılarımla\nÖrnek Ltd.\n\n"
	. "2 Ara 2026 Pzt, 10:15 tarihinde Ayşe <ayse@ornek.test> şunu yazdı:\n> Belgeler bizde.");
check($turkish['line'] === 'Cumaya kadar 3 pompa için teklif gönderebilir misiniz?', 'Turkish preview without greeting, closing, signature and quote: ' . json_encode($turkish, JSON_UNESCAPED_UNICODE));
$html = $preview('', '<html><head><title>Newsletter</title><style>p{color:red}</style></head><body><p>Hello,</p><p>please send the <b>datasheet</b> &amp; price.</p>'
	. '<img src="https://tracker.test/open.gif"><script>alert(1)</script><blockquote>old text</blockquote></body></html>');
check($html['line'] === 'please send the datasheet & price.' && !preg_match('/tracker|alert|old text|Newsletter|color/', json_encode($html)), 'HTML only: visible plain text, no image, script, style or quote: ' . json_encode($html));
check($preview('', '', 2) === ['line' => '', 'more' => '', 'attachment' => true, 'secret' => false] && $preview("> nur Zitat\n", '', 1)['attachment'] && $preview('', '', 0) === ['line' => '', 'more' => '', 'attachment' => false, 'secret' => false],
	'Only attachments: said so; nothing at all: no preview');
$long = $preview(str_repeat('Lieferung der Ersatzteile für die Anlage wie besprochen. ', 40));
check(mb_strlen($long['line']) <= Mail_Model_Inbox::PREVIEW_LINE && mb_strlen($long['line']) > 140 && str_ends_with($long['line'], '…') && mb_strlen($long['more']) <= Mail_Model_Inbox::PREVIEW && mb_strlen($long['more']) > 560 && str_ends_with($long['more'], '…'),
	'A long text: a line and a limited longer preview');
check($preview("Text \u{202E}mit\u{0007} Steuerzeichen")['line'] === 'Text mit Steuerzeichen', 'No control or direction characters');
// Credentials or a code (the same check as before the AI): no preview at all, said so; the stored text stays.
foreach (["Ihr Bestätigungscode lautet 482913. Er ist 10 Minuten gültig.", "Hallo,\n\ndas neue WLAN-Passwort ist Sommer2027!\n\nGruß", "Your code\n\n4 8 2 9 1 3"] as $text) {
	$hidden = $preview($text);
	check($hidden === ['line' => '', 'more' => '', 'attachment' => false, 'secret' => true], 'Preview hidden for credentials: ' . json_encode($hidden, JSON_UNESCAPED_UNICODE));
}
check($preview("Unser Rabattcode SOMMER2027 gilt bis Sonntag.")['line'] === 'Unser Rabattcode SOMMER2027 gilt bis Sonntag.' && $preview("Bitte liefern Sie Bestellung 4711 bis Freitag.")['line'] === 'Bitte liefern Sie Bestellung 4711 bis Freitag.',
	'Vouchers and numbers of business stay visible');
check(!$preview("Bitte prüfen.\n\nAm 12.12.2026 um 10:00 schrieb Bank <a@b.test>:\n> Ihr Code lautet 482913")['secret'], 'A code only in the quoted history hides nothing (it is not shown)');
// Credentials are looked for only where a preview can come from (VM-111): a value across the edge of the longer preview,
// or shown before a code word behind the edge, still hides it; a code far behind it neither hides the preview nor shows in
// it (the check before the AI still reads the whole text); rows full of such words no longer cost seconds per list.
$filler = static fn(int $words): string => implode(' ', array_fill(0, $words, 'Lieferung'));
$across = $filler(57) . ' Passwort: Sommer2027!xyz-mit-langem-Wert';
$before = $filler(57) . ' 48291307 und so weiter, das ist der neue Code.';
check(mb_strpos($across, 'Sommer') < Mail_Model_Inbox::PREVIEW && mb_strlen($across) > Mail_Model_Inbox::PREVIEW && $preview($across)['secret']
	&& mb_strpos($before, '48291307') < Mail_Model_Inbox::PREVIEW && mb_strpos($before, 'Code') > Mail_Model_Inbox::PREVIEW && $preview($before)['secret'],
	'A password across the edge of the longer preview, a code shown before its word behind the edge: preview hidden');
$far = $filler(400) . "\n\nIhr Bestätigungscode lautet 482913.";
$farPreview = $preview($far);
check(!$farPreview['secret'] && $farPreview['more'] !== '' && !str_contains(json_encode($farPreview), '482913') && Mail_Service_Ai::secret($far),
	'A code far behind the preview: the preview stays and does not show it; the check before the AI still finds it');
$prepared = '<p>' . str_repeat('Code PIN TAN Passwort Kennwort ', 1000) . '</p>';
$normal = "Guten Tag,\n\nanbei die Unterlagen zu Vorgang 4711 wie besprochen.\n\nMit freundlichen Grüßen\nMax Muster";
$timer = static function (callable $row): float { $start = hrtime(true); for ($i = 0; $i < 200; $i++) $row(); return round((hrtime(true) - $start) / 1e6, 1); };
$secretCost = ['prepared_200' => $timer(static fn() => $preview('', $prepared)), 'normal_200' => $timer(static fn() => $preview($normal)),
	'whole_text_200' => $timer(static fn() => Mail_Service_Ai::secret(Mail_Service_Ai::own(Mail_Service_Ai::plain(Mail_Service_Ai::visible($prepared))))), 'prepared_length' => mb_strlen($prepared)];
echo json_encode(['preview_secret' => $secretCost]) . "\n";
check(!$preview('', $prepared)['secret'] && Mail_Service_Ai::secret(Mail_Service_Ai::visible($prepared)), 'A text full of code words: its preview shows no value and is shown; the check before the AI keeps it back');
if ($timed) check($secretCost['prepared_200'] < 1000, 'Previews of 200 rows full of code words in under a second: ' . json_encode($secretCost));
// The margin stays wider than what it covers (VM-204), measured with one-byte filler: the greeting a preview takes off and
// every reach of secret() from a value to its word, before or after it. A wider window or greeting fails here first.
$widest = static function (callable $hit): int { for ($found = -1, $gap = 0; $gap <= 1000; $gap++) if ($hit(str_repeat('x', $gap))) $found = $gap; return $found; };
$reach = [];
foreach (['482913', '4829130748291307'] as $value) {
	$reach["before $value"] = strlen("$value  Code") + $widest(static fn($gap) => Mail_Service_Ai::secret("$value $gap Code"));
	$reach["after $value"] = strlen("Code  $value") + $widest(static fn($gap) => Mail_Service_Ai::secret("Code $gap $value"));
	$reach["password $value"] = strlen("Passwort  $value") + $widest(static fn($gap) => Mail_Service_Ai::secret("Passwort $gap $value"));
}
foreach (['Hallo', 'Sehr geehrter', 'good afternoon', 'İyi akşamlar'] as $greeting) {
	$reach["greeting $greeting"] = mb_strlen("$greeting \n") + $widest(static fn($gap) => !str_starts_with($preview("$greeting $gap\nBitte liefern Sie 4711.")['line'], mb_substr($greeting, 0, 3)));
}
check(min($reach) > 60 && max($reach) <= Mail_Model_Inbox::PREVIEW_MARGIN, 'The preview margin covers the greeting taken off and every window of secret(): ' . json_encode($reach, JSON_UNESCAPED_UNICODE));
// HTML source sent as plain text: its visible text, never tags, styles, scripts or images; real plain text unchanged.
$source = $preview('<!DOCTYPE html><html><head><style>body{color:red}</style></head><body><table><tr><td><p>Guten Tag,</p><p>anbei die <b>Rechnung</b> &amp; der Lieferschein.</p>'
	. '<img src="https://tracker.test/open.gif"><script>alert(1)</script></td></tr></table></body></html>');
check($source['line'] === 'anbei die Rechnung & der Lieferschein.' && !preg_match('/<|tracker|alert|color/', json_encode($source)), 'HTML source in the text part: visible text only: ' . json_encode($source, JSON_UNESCAPED_UNICODE));
$tags = $preview("Danke für die <b>schnelle</b> Antwort.<br>\n<p>Wir <i>bestellen</i> die <span>Pumpen</span>.</p>");
check($tags['line'] === 'Danke für die schnelle Antwort. Wir bestellen die Pumpen.', 'Several common tags without a document start: visible text: ' . json_encode($tags, JSON_UNESCAPED_UNICODE));
$style = $preview("body { margin: 0; padding: 0; }\n.header td { font-family: Arial, sans-serif; color: #333333; }\n@media only screen and (max-width: 600px) { .col { width: 100% !important; } }\nIhre Bestellung ist unterwegs.");
check($style['line'] === 'Ihre Bestellung ist unterwegs.', 'CSS rules at the start of a text part are left out: ' . json_encode($style, JSON_UNESCAPED_UNICODE));
foreach (["Ist 3 < 5 und 7 > 2? Dann <Name> bitte prüfen.", "Bitte {siehe: unten} beachten; der Wert a{b} bleibt.", "Preis: 10 € <netto> zzgl. Fracht", "Hallo {Anrede: Herr Muster}, wie besprochen."] as $text)
	check($preview($text)['line'] === $text, 'Real plain text is not changed: ' . $text);
// From the stored text of listed messages in one query; the mail files (missing here) are never read; only this tenant.
$profiler = $db->getProfiler();
$profiler->setEnabled(true);
$profiler->clear();
$stock = array_map('intval', $db->fetchCol('SELECT id FROM mailmessage WHERE mailboxid = ? ORDER BY id LIMIT 50', [$sales]));
$profiler->clear();
$listed = $inbox(4401)->previews($stock);
check($profiler->getTotalNumQueries() === 1 && count($listed) === 50 && $listed[$stock[0]]['line'] === 'Guten Tag, zu Vorgang 1 anbei die Unterlagen.', 'Previews of 50 rows: one query from the stored text');
$profiler->setEnabled(false);
check($inbox(4404, 2)->previews($stock) === [], 'Other tenant: no preview');
check((int)$db->fetchOne('SELECT COUNT(*) FROM mailmessageuser WHERE mailmessageid IN (' . implode(',', $stock) . ')') === 0, 'Previews change no read state');
// Every row of a list names its deadline, what people decided and the reply state as a ranked one does, and its AI hint
// the stored summary (VM-194); a summary or next step that looks like credentials is not listed; nothing is guessed.
$rowed = $import($sales, 'Kunde Zeile <zeile@kunde.test>', 'Zeileninhalt Verflüssiger', 5, [], 'Bitte um Angebot für zwei Verflüssiger.', true);
$secretRow = $import($sales, 'Kunde Zeile <zeile@kunde.test>', 'Zeileninhalt Portal', 6, [], 'Der Zugang zum Portal.', true);
$bare = $import($sales, 'Kunde Zeile <zeile@kunde.test>', 'Zeileninhalt ohne alles', 7, [], 'Nur zur Info.', true);
$result($rowed, 'Angebotsanfrage', 'normal', 'ja');
$result($secretRow, 'Sonstiges');
$db->query("UPDATE mailai SET summary = 'Angebot für zwei Verflüssiger erbeten', nextstep = 'Angebot erstellen' WHERE mailmessageid = ?", [$rowed]);
$db->query("UPDATE mailai SET summary = 'Passwort: Sommer2027!xyz', nextstep = 'Code 48291307 eingeben' WHERE mailmessageid = ?", [$secretRow]);
$db->insert('mailfollow', ['clientid' => 1, 'mailboxid' => $sales, 'mailmessageid' => $rowed, 'userid' => 0, 'need' => 'waiting', 'waitingon' => 'customer', 'deadlineset' => 1, 'deadline' => $day(3), 'changedby' => 4401, 'changed' => $now]);
$searched = array_column($inbox(4401)->messages($sales, 1, ['q' => 'Zeileninhalt'], $berlin)['rows'], null, 'id');
$rowHints = $inbox(4401)->hints(array_values($searched));
$fields = static fn(array $row): array => array_intersect_key($row, array_flip(['duedate', 'deadlineset', 'need', 'waitingon', 'replied', 'answerid', 'aiexpired', 'teamfollowup', 'privatefollowup']));
check(count($searched) === 3 && !isset($searched[$rowed]['openrank']) && $fields($searched[$rowed]) == ['duedate' => $day(3), 'deadlineset' => 1, 'need' => 'waiting', 'waitingon' => 'customer', 'replied' => '', 'answerid' => null,
	'aiexpired' => 0, 'teamfollowup' => null, 'privatefollowup' => null] && $fields($searched[$bare]) == ['duedate' => null, 'deadlineset' => null, 'need' => null, 'waitingon' => null, 'replied' => '', 'answerid' => null,
	'aiexpired' => 0, 'teamfollowup' => null, 'privatefollowup' => null], 'A search row names its deadline, decision and reply state; one without any names none: ' . json_encode(array_map($fields, $searched)));
check($rowHints[$rowed]['summary'] === 'Angebot für zwei Verflüssiger erbeten' && $rowHints[$rowed]['nextstep'] === 'Angebot erstellen' && $rowHints[$secretRow]['summary'] === null && $rowHints[$secretRow]['nextstep'] === null
	&& !isset($rowHints[$bare]), 'The summary and next step of a row, none that looks like credentials, none without a result: ' . json_encode($rowHints, JSON_UNESCAPED_UNICODE));
foreach (['mailmessagelinklog', 'mailmessagelink', 'mailmessageuser', 'mailmessagesource', 'mailattachment'] as $table) $db->query("DELETE FROM $table WHERE mailmessageid IN ($rowed, $secretRow, $bare)");
$db->query("DELETE FROM mailmessage WHERE id IN ($rowed, $secretRow, $bare)");
// Direct actions: the targets per mailbox of the rows (not per row); without the move permission none.
check($inbox(4401)->rowMoves([['mailboxid' => $sales, 'mailboxtype' => 'personal'], ['mailboxid' => $team, 'mailboxtype' => 'shared']]) === [], 'Without a mail server folder of the targets: no row move');

// --- Cost of the start view on the large stock ------------------------------------------------------------------------
$profile = static function (callable $run) use ($db): array {
	$profiler = $db->getProfiler();
	$profiler->setEnabled(true);
	$profiler->clear();
	$started = microtime(true);
	$run();
	$time = (int)round((microtime(true) - $started) * 1000);
	$queries = $profiler->getTotalNumQueries();
	$profiler->setEnabled(false);
	return ['ms' => $time, 'queries' => $queries];
};
// --- "Rückmeldung prüfen", "unbeantwortet", "ohne Zuordnung" and the conversation of a row (M-02d-1) ---
// One working day: 8 hours Monday to Friday between 8 and 16 o'clock in the user's time zone, evenings and weekends apart.
$since = static fn(string $now) => Mail_Model_Inbox::responseSince(new DateTimeImmutable($now, $berlin), $berlin);
check($since('2026-12-22 10:00') === '2026-12-21 09:00:00' && $since('2026-12-28 12:00') === '2026-12-25 11:00:00' && $since('2026-12-28 07:00') === '2026-12-25 07:00:00'
	&& $since('2026-12-26 10:00') === '2026-12-25 07:00:00' && $since('2026-12-25 20:00') === '2026-12-25 07:00:00' && $since('2026-12-22 08:30') === '2026-12-21 07:30:00'
	&& $since('2026-03-30 10:00') === '2026-03-27 09:00:00', 'One working day back: Tuesday 10:00 from Monday 10:00, Monday from Friday, weekend and evening from Friday 8:00, Tuesday 8:30 from Monday 8:30, across the change to summer time');
$db->insert('contact', ['catid' => 0, 'clientid' => 1, 'contactid' => 94001, 'name1' => 'Rückmeldung Kunde GmbH', 'deleted' => 0]);
$respContact = (int)$db->lastInsertId();
$db->insert('email', ['module' => 'contacts', 'controller' => 'contact', 'parentid' => $respContact, 'email' => 'kunde@resp.test', 'password' => 'fixture', 'clientid' => 1, 'deleted' => 0]);
$respIds = [];
$old = 14400;
foreach (['waits' => ['Kunde <kunde@resp.test>', $old], 'young' => ['Kunde <kunde@resp.test>', 5], 'answered' => ['Kunde <kunde@resp.test>', $old], 'stranger' => ['Fremd <fremd@resp.test>', $old],
	'checked' => ['Kunde <kunde@resp.test>', $old], 'done' => ['Kunde <kunde@resp.test>', $old], 'auto' => ['Kunde <kunde@resp.test>', $old, ['Auto-Submitted: auto-generated']],
	'month' => ['Kunde <kunde@resp.test>', 31 * 1440], 'year' => ['Kunde <kunde@resp.test>', 366 * 1440], 'moved' => ['Kunde <kunde@resp.test>', $old]] as $name => $spec)
	$respIds[$name] = $import($sales, $spec[0], 'Rückmeldung ' . $name, $spec[1], $spec[2] ?? [], 'Text', true);
$messageId = static fn(int $id) => '<' . $db->fetchOne('SELECT messageid FROM mailmessage WHERE id = ?', [$id]) . '>';
$respIds['reply'] = $import($sales, 'Vertrieb <vertrieb@start.test>', 'Re: Rückmeldung answered', $old - 60, ['In-Reply-To: ' . $messageId($respIds['answered'])], 'Antwort', true);
$result($respIds['checked'], 'Information');
$db->update('mailmessage', ['mark' => 'done'], ['id = ?' => $respIds['done']]);
// Moved out of the INBOX on the server (retrieved there again under the new folder).
$db->update('mailmessage', ['folder' => 'Archiv'], ['id = ?' => $respIds['moved']]);
// The rank tells that the sender is a contact: without the view of contacts (no permission row yet) no message has it.
$withoutView = array_column($inbox(4401)->messages($sales, 1, ['view' => 'open'], $berlin)['rows'], 'openrank', 'id');
check(!in_array(6, array_map('intval', array_intersect_key($withoutView, array_flip($respIds))), true) && !isset($inbox(4401)->triage($sales, null, [], $berlin)['ranks'][6])
	&& (int)$inbox(4401)->messages($sales, 1, Mail_Model_Inbox::filter(['view' => 'open', 'rank' => 'response']), $berlin)['total'] === 0, 'Without the view of contacts no "Rückmeldung prüfen" and no count');
$db->insert('permission', ['userid' => 4401, 'clientid' => 1, 'deleted' => 0, 'contacts' => json_encode(['contact' => ['view']])]);
$respRows = array_column($inbox(4401)->messages($sales, 1, ['view' => 'open'], $berlin)['rows'], 'openrank', 'id');
$respRank = static fn(string $name) => (int)($respRows[$respIds[$name]] ?? 0);
check($respRank('waits') === 6 && $respRank('month') === 6 && $respRank('year') === 6 && !$respRank('moved') && Mail_Model_Inbox::OPEN_RANKS[6] === 'response' && !$respRank('young') && !$respRank('answered') && !$respRank('stranger') && !$respRank('checked') && !$respRank('done')
	&& !$respRank('auto') && !$respRank('reply'), 'Rückmeldung prüfen: a known contact without an AI result and without an answer after one working day, however old; not moved, done or excluded: ' . json_encode(array_map($respRank, array_combine(array_keys($respIds), array_keys($respIds)))));
check(($inbox(4401)->triage($sales, null, [], $berlin)['ranks'][6] ?? 0) >= 1 && array_column($inbox(4401)->messages($sales, 1, Mail_Model_Inbox::filter(['view' => 'open', 'rank' => 'response']), $berlin)['rows'], 'id') == [$respIds['waits'], $respIds['month'], $respIds['year']],
	'The rank has its own count and chip');
$respGlance = $inbox(4401)->start(null, null, [], $berlin)['answers'];
check($respGlance['response'] === ($inbox(4401)->triage(null, null, [], $berlin)['ranks'][6] ?? 0) && $respGlance['response'] >= 3, 'At a glance: "Rückmeldung prüfen" with the number of its tab: ' . $respGlance['response']);
$listed = static fn(array $input) => array_values(array_intersect(array_map('intval', array_column($inbox(4401)->messages($sales, 1, Mail_Model_Inbox::filter($input + ['q' => 'Rückmeldung']), $berlin)['rows'], 'id')), $respIds));
$sorted = static function (array $ids): array { sort($ids); return $ids; };
check($sorted($listed(['unanswered' => '1'])) === $sorted([$respIds['young'], $respIds['stranger'], $respIds['checked'], $respIds['waits'], $respIds['month'], $respIds['year']]),
	'Unbeantwortet: from others, no notification, not done and no answer known: ' . json_encode($listed(['unanswered' => '1'])));
$db->insert('mailmessagelink', ['clientid' => 1, 'mailmessageid' => $respIds['waits'], 'targettype' => 'contact', 'targetclientid' => 1, 'targetid' => $respContact, 'created' => $now, 'createdby' => 4401]);
check(!in_array($respIds['waits'], $listed(['unlinked' => '1']), true) && in_array($respIds['stranger'], $listed(['unlinked' => '1']), true) && in_array($respIds['waits'], $listed([]), true)
	&& !in_array($respIds['waits'], $listed(['unlinked' => '1', 'unanswered' => '1']), true), 'Ohne Zuordnung: no link to a contact, process or document');
check(Mail_Model_Inbox::narrowed(Mail_Model_Inbox::filter(['unanswered' => '1'])) && Mail_Model_Inbox::narrowed(Mail_Model_Inbox::filter(['unlinked' => '1'])) && Mail_Model_Inbox::invalidFilter(['unanswered' => 'x'])
	&& !Mail_Model_Inbox::invalidFilter(['unlinked' => '1']) && Mail_Model_Inbox::filter(['unanswered' => ['1']])['unanswered'] === false && Mail_Model_Inbox::invalidFilter(['unanswered' => '2'])
	&& Mail_Model_Inbox::invalidFilter(['unanswered' => ['1']]) && Mail_Model_Inbox::invalidFilter(['unlinked' => ['1']]) && Mail_Model_Inbox::invalidFilter(['unlinked' => '0']), 'The filters narrow the list and accept only 1');
// The conversation of a row: the other visible messages of its thread, as the message page lists them, in a few queries per page.
$respIds['answer'] = $import($sales, 'Kunde <kunde@resp.test>', 'Re: Re: Rückmeldung answered', $old - 120, ['In-Reply-To: ' . $messageId($respIds['reply']), 'References: ' . $messageId($respIds['answered']) . ' ' . $messageId($respIds['reply'])], 'Danke', true);
$conversations = $inbox(4401)->conversations([$respIds['answer'], $respIds['answered'], $respIds['waits']]);
check($conversations === [$respIds['answer'] => 2, $respIds['answered'] => 2] && count($inbox(4401)->thread($inbox(4401)->message($respIds['answered']))) === 3, 'n more in this conversation: ' . json_encode($conversations));
check($inbox(4403)->conversations([$respIds['answer']]) === [] && $inbox(4404, 2)->conversations([$respIds['answer']]) === [] && $inbox(4401)->conversations([]) === [], 'Only visible messages: another member, another tenant, no rows');
// Neither answers nor links nor messages of a conversation count across mailboxes or tenants: a mailbox of the same tenant
// without membership, one of another tenant and a folder of the shared mailbox that is not retrieved hold an answer from
// the address of "Vertrieb" and a message of the conversation; another tenant's sent answer names the message. (A link of
// another tenant cannot name it: mailmessagelink references the message by tenant and id.)
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Andere', 'address' => 'andere@start.test', 'type' => 'personal', 'owneruserid' => 4402, 'aimode' => 'off', 'created' => $now]);
$elsewhere = (int)$db->lastInsertId();
$db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $elsewhere, 'userid' => 4402, 'canwork' => 0, 'created' => $now]);
$db->insert('mailbox', ['clientid' => 2, 'name' => 'Fremd', 'address' => 'vertrieb@start.test', 'type' => 'personal', 'owneruserid' => 4404, 'aimode' => 'off', 'created' => $now]);
$foreignBox = (int)$db->lastInsertId();
$db->insert('mailboxuser', ['clientid' => 2, 'mailboxid' => $foreignBox, 'userid' => 4404, 'canwork' => 0, 'created' => $now]);
$plain = static function (int $client, int $mailbox, string $folder, string $inReplyTo, string $messageId) use ($db, $now): int {
	$db->insert('mailmessage', ['clientid' => $client, 'mailboxid' => $mailbox, 'sourcekey' => hash('sha256', 'start-elsewhere-' . $messageId), 'source' => 'imap', 'folder' => $folder, 'fromname' => 'Vertrieb',
		'fromaddress' => 'vertrieb@start.test', 'subject' => 'Re: Rückmeldung', 'receivedutc' => $now, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/x', 'rawsize' => 1, 'rawsha256' => str_repeat('c', 64),
		'seenatimport' => 1, 'created' => $now, 'messageid' => $messageId, 'inreplyto' => $inReplyTo]);
	return (int)$db->lastInsertId();
};
$bare = static fn(int $id) => trim($messageId($id), '<>');
$others = [];
foreach ([[1, $elsewhere, 'INBOX'], [2, $foreignBox, 'INBOX'], [1, $team, 'Intern']] as $n => [$client, $mailbox, $folder]) {
	$others[] = $plain($client, $mailbox, $folder, $bare($respIds['waits']), 'elsewhere-waits-' . $n . '@start.test');
	$others[] = $plain($client, $mailbox, $folder, $bare($respIds['answered']), 'elsewhere-answered-' . $n . '@start.test');
}
$db->insert('maildraft', ['clientid' => 2, 'userid' => 4404, 'mailboxid' => $foreignBox, 'kind' => 'reply', 'state' => 'sent', 'created' => $now, 'modified' => $now]);
$foreignDraft = (int)$db->lastInsertId();
$db->insert('mailsend', ['clientid' => 2, 'userid' => 4404, 'draftid' => $foreignDraft, 'revision' => 1, 'fingerprint' => str_repeat('d', 64), 'mailboxid' => $foreignBox, 'kind' => 'reply', 'sourceid' => $respIds['waits'],
	'state' => 'accepted', 'messageid' => 'foreign-send@start.test', 'created' => $now, 'finished' => $now]);
check((int)(array_column($inbox(4401)->messages($sales, 1, ['view' => 'open'], $berlin)['rows'], 'openrank', 'id')[$respIds['waits']] ?? 0) === 6
	&& in_array($respIds['waits'], $listed(['unanswered' => '1']), true) && in_array($respIds['stranger'], $listed(['unlinked' => '1']), true)
	&& $inbox(4401)->conversations([$respIds['answer'], $respIds['answered'], $respIds['waits']]) === $conversations, 'Answers, sent answers and conversations of other mailboxes and tenants count for nothing');
$db->query("DELETE FROM mailsend WHERE messageid = 'foreign-send@start.test'");
$db->query('DELETE FROM maildraft WHERE id = ?', [$foreignDraft]);
$db->query('DELETE FROM mailmessage WHERE id IN (' . implode(',', $others) . ')');
$db->query('DELETE FROM mailboxuser WHERE mailboxid IN (?, ?)', [$elsewhere, $foreignBox]);
$db->query('DELETE FROM mailbox WHERE id IN (?, ?)', [$elsewhere, $foreignBox]);
// An answer to a later message of the other side that replies to m (In-Reply-To) answers m as well, as the conversation
// overview counts it (M3): from the mailbox's own address or sent through DEWAWI, after m, in m's mailbox, one step.
// Only the reply state changes: m's own deadline, action and AI hint stay, and nothing is completed.
$customer = 'Kunde <kunde@resp.test>';
$follow3 = [];
foreach (['own', 'sent', 'early', 'chain', 'mailbox', 'deadline', 'action', 'hint'] as $name) {
	$follow3[$name] = $import($sales, $customer, 'Rückmeldung Folge ' . $name, $old, [], 'Text', true);
	$follow3[$name . '-b'] = $import($name === 'mailbox' ? $team : $sales, $customer, 'Re: Rückmeldung Folge ' . $name, $old - 60, ['In-Reply-To: ' . $messageId($follow3[$name])], 'Noch etwas', true);
}
$follow3['chain-c'] = $import($sales, $customer, 'Re: Re: Rückmeldung Folge chain', $old - 70, ['In-Reply-To: ' . $messageId($follow3['chain-b']),
	'References: ' . $messageId($follow3['chain']) . ' ' . $messageId($follow3['chain-b'])], 'Und noch etwas', true);
$change(4401, $follow3['deadline'], 'deadline', $day(-1));
$result($follow3['action'], 'Reklamation', 'normal', 'ja');
$result($follow3['hint'], 'Information', 'normal', 'ja');
$respIds += $follow3;
$state3 = static function () use ($inbox, $sales, $berlin, $follow3): array {
	$rows = array_column($inbox(4401)->messages($sales, 1, ['view' => 'open'], $berlin)['rows'], null, 'id');
	return array_map(static fn(int $id) => [(int)($rows[$id]['openrank'] ?? 0), (string)($rows[$id]['replied'] ?? ''), $rows[$id]['duedate'] ?? null], $follow3);
};
$unanswered3 = static fn() => array_values(array_intersect(array_map('intval', array_column($inbox(4401)->messages($sales, 1, Mail_Model_Inbox::filter(['unanswered' => '1', 'q' => 'Rückmeldung Folge']), $berlin)['rows'], 'id')), $follow3));
$before3 = $state3();
check($before3['own'][0] === 6 && $before3['sent'][0] === 6 && $before3['early'][0] === 6 && $before3['chain'][0] === 6 && $before3['mailbox'][0] === 6 && $before3['deadline'] === [1, '', $day(-1)]
	&& $before3['action'][0] === 3 && $before3['hint'][0] === 3 && $sorted($unanswered3()) === $sorted(array_values(array_diff_key($follow3, ['mailbox-b' => 0]))),
	'Before any answer: the earlier messages and their follow-ups wait for an answer: ' . json_encode($before3));
$ours3 = static fn(int $mailbox, string $address, int $to, int $minutesAgo) => $import($mailbox, $address, 'Re: Rückmeldung', $minutesAgo, ['In-Reply-To: ' . $messageId($to)], 'Antwort', true);
foreach (['own-b', 'chain-c', 'deadline-b', 'action-b', 'hint-b'] as $name) $respIds['ours-' . $name] = $ours3($sales, 'Vertrieb <vertrieb@start.test>', $follow3[$name], $old - 90);
$respIds['ours-mailbox-b'] = $ours3($team, 'Team <team@start.test>', $follow3['mailbox-b'], $old - 90);
// Sent through DEWAWI to the follow-up: after m (sent), and once before m's receipt (a clock or import order cannot make it an answer to m).
$sent3 = [];
foreach (['sent' => gmdate('Y-m-d H:i:s'), 'early' => (string)$db->fetchOne('SELECT receivedutc - INTERVAL 1 DAY FROM mailmessage WHERE id = ?', [$follow3['early']])] as $name => $finished) {
	$db->insert('maildraft', ['clientid' => 1, 'userid' => 4401, 'mailboxid' => $sales, 'kind' => 'reply', 'state' => 'sent', 'created' => $now, 'modified' => $now]);
	$draft3 = (int)$db->lastInsertId();
	$db->insert('mailsend', ['clientid' => 1, 'userid' => 4401, 'draftid' => $draft3, 'revision' => 1, 'fingerprint' => str_repeat('e', 64), 'mailboxid' => $sales, 'kind' => 'reply', 'sourceid' => $follow3[$name . '-b'],
		'state' => 'accepted', 'messageid' => "follow-$name@start.test", 'created' => $now, 'finished' => $finished]);
	$sent3[] = $draft3;
}
$after3 = $state3();
// Read, without an AI result or anything else open, an answered message leaves the open view and "Unbeantwortet".
$answered3 = static fn(string $name) => $after3[$name][0] === 0 && !in_array($follow3[$name], $unanswered3(), true);
check($answered3('own') && $answered3('sent') && $answered3('own-b') && $answered3('sent-b') && $answered3('chain-b') && $answered3('chain-c'),
	'An answer to the follow-up answers the earlier message: from the own address or sent through DEWAWI: ' . json_encode($after3));
check($after3['early'][0] === 6 && $after3['early'][1] === '' && $after3['early-b'][0] === 0 && $after3['chain'][0] === 6 && $after3['mailbox'][0] === 6 && $after3['mailbox'][1] === ''
	&& $sorted($unanswered3()) === $sorted([$follow3['early'], $follow3['chain'], $follow3['mailbox']]),
	'Not an answer to the earlier message: sent before it, two steps away (overview only), or in another mailbox: ' . json_encode($after3));
check($after3['deadline'][0] === 1 && $after3['deadline'][2] === $day(-1) && $after3['deadline'][1] !== '' && $after3['action'][0] === 4 && $after3['hint'][0] === 5
	&& (int)$db->fetchOne('SELECT COUNT(*) FROM mailfollow WHERE mailmessageid = ? AND deadlineset = 1', [$follow3['deadline']]) === 1
	&& $db->fetchOne('SELECT workstate FROM mailmessage WHERE id = ?', [$follow3['action']]) === null,
	'Its own deadline, action and AI hint stay listed and nothing is completed; only the reply state changed: ' . json_encode($after3));
// One row per conversation (M3 point 2): an earlier message whose only reason is its need of a reply is listed with the
// later message of the other side that replies to it (In-Reply-To), asks a reply by its AI result and is open, one step;
// that row names it. Its own reasons keep it listed: work by its category, a deadline, a decision, an unclear result, a
// team request; also when the later one asks nothing, is advertising, is done or is in another mailbox. Our own reply in
// the inbox answers it (replied(), 5).
// Nothing is completed: it stays in the inbox and under "Unbeantwortet".
$fold4 = [];
foreach (['fold' => $sales, 'noai' => $sales, 'advert' => $sales, 'done' => $sales, 'action' => $sales, 'unclear' => $sales, 'deadline' => $sales, 'response' => $sales, 'other' => $sales, 'own' => $sales,
	'shared' => $team] as $name => $mailbox) {
	$fold4[$name] = $import($mailbox, $customer, 'Unterhaltung Folge ' . $name, $old, [], 'Text', true);
	$fold4[$name . '-b'] = $import($name === 'other' ? $team : $mailbox, $name === 'own' ? 'Vertrieb <vertrieb@start.test>' : $customer, 'Re: Unterhaltung Folge ' . $name, $old - 60,
		['In-Reply-To: ' . $messageId($fold4[$name])], 'Noch eine Frage', true);
	if ($name !== 'response') $result($fold4[$name], $name === 'action' ? 'Reklamation' : 'Sonstiges', $name === 'unclear' ? 'unklar' : 'normal', 'ja');
	if ($name !== 'noai') $result($fold4[$name . '-b'], $name === 'advert' ? 'Werbung' : 'Sonstiges', 'normal', 'ja');
}
$db->update('mailmessage', ['mark' => 'done', 'markby' => 4401, 'marked' => $now], ['id = ?' => $fold4['done-b']]);
$change(4401, $fold4['deadline'], 'deadline', $day(5));
$respIds += $fold4;
$rows4 = static function () use ($inbox, $sales, $team, $berlin): array {
	$rows = [];
	foreach ([$sales, $team] as $mailbox) for ($page = 1, $last = 1; $page <= $last; $page++) {
		$chunk = $inbox(4401)->messages($mailbox, $page, ['view' => 'open'], $berlin);
		$last = $chunk['pages'];
		foreach ($chunk['rows'] as $row) $rows[(int)$row['id']] = $row;
	}
	return $rows;
};
$open4 = $rows4();
$rank4 = array_map(static fn(int $id) => (int)($open4[$id]['openrank'] ?? 0), $fold4);
$earlier4 = array_filter(array_map(static fn(int $id) => $open4[$id]['earlier'] ?? null, $fold4));
check(['fold' => $rank4['fold'], 'fold-b' => $rank4['fold-b'], 'response' => $rank4['response'], 'response-b' => $rank4['response-b']] === ['fold' => 0, 'fold-b' => 3, 'response' => 0, 'response-b' => 3]
	&& $earlier4 === ['fold-b' => $fold4['fold'], 'response-b' => $fold4['response']],
	'One row per conversation: the earlier message, asked a reply by the AI or a contact\'s waiting one, is listed with the later one, which names it: ' . json_encode([$rank4, $earlier4]));
check(['noai' => $rank4['noai'], 'advert' => $rank4['advert'], 'done' => $rank4['done'], 'other' => $rank4['other'], 'own' => $rank4['own'], 'action' => $rank4['action'], 'unclear' => $rank4['unclear'],
	'deadline' => $rank4['deadline'], 'shared' => $rank4['shared']] === ['noai' => 3, 'advert' => 3, 'done' => 3, 'other' => 3, 'own' => 5, 'action' => 3, 'unclear' => 3, 'deadline' => 3, 'shared' => 3],
	'Listed on its own: the later one asks nothing, is advertising, done or in another mailbox (our own answers it); its action, an unclear result, its deadline or a team request: ' . json_encode($rank4));
$inboxIds4 = array_map('intval', array_column($inbox(4401)->messages($sales, 1, Mail_Model_Inbox::filter(['q' => 'Unterhaltung Folge fold']), $berlin)['rows'], 'id'));
$unanswered4 = array_map('intval', array_column($inbox(4401)->messages($sales, 1, Mail_Model_Inbox::filter(['unanswered' => '1', 'q' => 'Unterhaltung Folge fold']), $berlin)['rows'], 'id'));
check(in_array($fold4['fold'], $inboxIds4, true) && in_array($fold4['fold'], $unanswered4, true) && $db->fetchOne('SELECT mark FROM mailmessage WHERE id = ?', [$fold4['fold']]) === null
	&& (int)$db->fetchOne('SELECT COUNT(*) FROM mailfollow WHERE mailmessageid = ?', [$fold4['fold']]) === 0,
	'Nothing is completed: the earlier message stays in the inbox and under "Unbeantwortet", without a mark or decision');
// Without hints of the mailbox shown to the user (switched off, or the owner's release no longer the latest), the stored
// result of the later message folds and names nothing: the contact's waiting message stays a response to check.
$mode4 = $db->fetchOne('SELECT aimode FROM mailbox WHERE id = ?', [$sales]);
$db->update('mailbox', ['aimode' => 'off'], ['id = ?' => $sales]);
$hidden4 = ['off' => $rows4()];
$db->update('mailbox', ['aimode' => $mode4], ['id = ?' => $sales]);
$db->insert('mailboxlog', ['clientid' => 1, 'mailboxid' => $sales, 'action' => 'ai_' . $mode4, 'actor' => 4402, 'created' => $now]);
$log4 = (int)$db->lastInsertId();
$hidden4['unreleased'] = $rows4();
$db->delete('mailboxlog', ['id = ?' => $log4]);
$hidden4 = array_map(static fn(array $rows) => [array_map(static fn(int $id) => (int)($rows[$id]['openrank'] ?? 0), $fold4), array_filter(array_map(static fn(int $id) => $rows[$id]['earlier'] ?? null, $fold4))], $hidden4);
check(array_map(static fn(array $case) => [$case[0]['response'], $case[0]['fold'] > 0, $case[1]], $hidden4) === ['off' => [6, true, []], 'unreleased' => [6, true, []]] && $rows4()[$fold4['response-b']]['earlier'] === $fold4['response'],
	'Hints of the mailbox not shown: nothing folded or named by a stored result, the waiting message is a response to check again: ' . json_encode($hidden4));
// Once the later message is done, the earlier one is listed again on its own.
$db->update('mailmessage', ['mark' => 'done', 'markby' => 4401, 'marked' => $now], ['id = ?' => $fold4['fold-b']]);
$back4 = $rows4();
check((int)($back4[$fold4['fold']]['openrank'] ?? 0) === 3 && !isset($back4[$fold4['fold-b']]) && ($back4[$fold4['response-b']]['earlier'] ?? null) === $fold4['response'],
	'The later message done: the earlier one is listed again; the other conversation stays named: ' . json_encode([(int)($back4[$fold4['fold']]['openrank'] ?? 0), isset($back4[$fold4['fold-b']])]));
// Every number of the overview counts the folded conversation once, as listed.
$chips4 = $inbox(4401)->ranks($sales, null, [], $berlin);
$listed4 = array_count_values(array_map(static fn(array $row) => (int)$row['openrank'], array_filter($rows4(), static fn(array $row) => (int)$row['mailboxid'] === $sales)));
ksort($listed4);
check($chips4 === $listed4, 'The numbers per rank are those listed: ' . json_encode([$chips4, $listed4]));
foreach (['mailfollowlog', 'mailfollow', 'mailai'] as $table) $db->query("DELETE FROM $table WHERE mailmessageid IN (" . implode(',', $fold4) . ')');
$db->query("DELETE FROM mailsend WHERE messageid IN ('follow-sent@start.test', 'follow-early@start.test')");
$db->query('DELETE FROM maildraft WHERE id IN (' . implode(',', $sent3) . ')');
foreach (['mailfollowlog', 'mailfollow', 'mailai'] as $table) $db->query("DELETE FROM $table WHERE mailmessageid IN (" . implode(',', $follow3) . ')');
foreach (['mailmessagelinklog', 'mailmessagelink', 'mailmessageuser', 'mailmessagesource', 'mailattachment'] as $table) $db->query("DELETE FROM $table WHERE mailmessageid IN (" . implode(',', $respIds) . ')');
$db->query('DELETE FROM mailmessage WHERE id IN (' . implode(',', $respIds) . ')');
$db->query('DELETE FROM email WHERE parentid = ? AND module = ?', [$respContact, 'contacts']);
$db->query('DELETE FROM contact WHERE id = ?', [$respContact]);

$start = static function (int $size = Mail_Model_Inbox::PAGE_SIZE) use ($inbox, $berlin): void {
	$model = $inbox(4401);
	$model->pageSize($size);
	// As the controller builds it in one pass: the rest below the start view, the first matters, the latest messages to
	// tidy up, the counts and the state of the list.
	$view = $model->start(null, null, [], $berlin);
	$rows = array_merge($view['first'], $view['tidyFirst'], $view['list']['rows']);
	$model->hints($rows);
	$model->previews(array_column($rows, 'id'));
	$model->conversations(array_column($rows, 'id'));
	$model->rowMoves($rows);
};
// The start view as the separate queries build it, which start() builds in one pass; the state without its hour.
$separate = static function (Mail_Model_Inbox $model, ?int $mailbox) use ($berlin): array {
	// The list leaves out the first matters shown above it, on every page (messages()).
	$first = $model->first($mailbox, null, [], $berlin);
	return ['list' => $model->messages($mailbox, 1, Mail_Model_Inbox::rest([], null), $berlin, null, null, array_map(static fn(array $row) => (int)$row['id'], $first)), 'first' => $first, 'tidyFirst' => $model->tidyFirst($mailbox, null, [], $berlin),
		'triage' => $model->triage($mailbox, null, [], $berlin) + $model->settled($mailbox, null, [], $berlin), 'tidy' => $model->tidy($mailbox, null, [], $berlin, 0), 'state' => substr($model->state($mailbox, null, [], $berlin), 0, -14)];
};
// The answers at a glance have no separate query; they are checked on their own ("At a glance").
$onePass = static fn(Mail_Model_Inbox $model, ?int $mailbox): array => ['state' => substr(($view = $model->start($mailbox, null, [], $berlin))['state'], 0, -14)] + array_diff_key($view, ['answers' => true]);
$start();
$measure = ['stock' => 20000, 'new' => 400, 'stock_seconds' => $stocked, 'start_view' => $profile($start), 'open_view' => $profile(static fn() => $inbox(4401)->messages(null, 1, ['view' => 'open'], $berlin)),
	'tidy_view' => $profile(static function () use ($inbox, $berlin): void { $model = $inbox(4401); $tidy = $model->tidy(null, null, ['view' => 'tidy'], $berlin); $model->groupMoves(null, null, $tidy['groups'], ['view' => 'tidy'], $berlin); }),
	'page_9' => $profile(static fn() => $inbox(4401)->messages(null, 9, Mail_Model_Inbox::rest([], null), $berlin)), 'search' => $profile(static fn() => $inbox(4401)->messages(null, 1, ['q' => 'Vorgang 12345'], $berlin))];
// The open message after the first row of the open view, as a message page opened from it names it (block 3): the reads of
// a page of that view (series, contact permission) and one lookup.
$openFilter = Mail_Model_Inbox::filter(['view' => 'open']);
$openRows = $inbox(4401)->messages(null, 1, $openFilter, $berlin)['rows'];
$position = $inbox(4401)->anchor(['after' => $openRows[0]['position']], $openFilter)[1];
$measure['next_open'] = $profile(static function () use ($inbox, $openFilter, $berlin, $position, $openRows, &$following): void { $following = $inbox(4401)->nextOpen(null, null, $openFilter, $berlin, $position, (int)$openRows[0]['id']); });
check(($following['id'] ?? null) === (int)$openRows[1]['id'] && $following['position'] === $openRows[1]['position'], 'The next open message after the first row is the second row of the open view');
// The decisions of a message at the top of its page (block 4): its row of the open view and its prepared reply
// (Mail_Model_Inbox::openRow(), prepared()) opened directly, with nothing read before in the request; opened from the open
// view, after its way on read the series; for a reader no query and no decisions.
$decisionRow = static function (Mail_Model_Inbox $model, array $message) use ($berlin): ?array { $row = $model->openRow($message, $berlin); if ($row) $model->prepared([$row]); return $row; };
$direct = $inbox(4401);
$openMessage = $direct->message((int)$openRows[0]['id']);
$measure['message_row'] = $profile(static function () use ($decisionRow, $direct, $openMessage, &$pageRow): void { $pageRow = $decisionRow($direct, $openMessage); });
check(($pageRow['id'] ?? null) === $openRows[0]['id'] && $pageRow['openrank'] === $openRows[0]['openrank'], 'The page reads the row of its message as the open view shows it');
$fromList = $inbox(4401);
$fromList->nextOpen(null, null, $openFilter, $berlin, $position, (int)$openRows[0]['id']);
$measure['message_row_listed'] = $profile(static fn() => $decisionRow($fromList, $openMessage));
$teamRow = current(array_filter($openRows, static fn(array $row) => $row['mailboxtype'] === 'shared'));
$reading = $inbox(4403);
$readMessage = $reading->message((int)$teamRow['id']);
$measure['message_row_reader'] = $profile(static function () use ($decisionRow, $reading, $readMessage, &$readerRow): void { $readerRow = $decisionRow($reading, $readMessage); });
check($teamRow && $readerRow === null, 'A reader: no row to decide on');
// The page of an accepted attempt answered from the open view (block 5, ComposeController::carried()): its list context
// checked again and the open message after the row, with nothing read before in the request, so the reads every ranking of
// the open view makes once per request (the series) count here.
$answering = $inbox(4401);
$measure['answered_next'] = $profile(static function () use ($answering, $berlin, $openRows, &$answeredNext): void {
	$carried = $answering->context(['view' => 'open', 'all' => '1', 'pos' => $openRows[0]['position']], $list);
	$answeredNext = $answering->following($list['mailbox'], $list['folder'], $list['filter'], $berlin, $carried['pos'] ?? '', (int)$openRows[0]['id']);
});
check(($answeredNext['id'] ?? null) === (int)$openRows[1]['id'], 'After answering the first row: the second row of the open view');
// The way without a decision (block 7): the next open message nobody decided about after the first row, as its page names
// it, and the first one of the open view, as the end of the first matters names it; one lookup each, with nothing read before.
$undecidedFilter = ['undecided' => true] + $openFilter;
$measure['next_undecided'] = $profile(static function () use ($inbox, $undecidedFilter, $berlin, $position, $openRows, &$undecidedNext): void { $undecidedNext = $inbox(4401)->nextOpen(null, null, $undecidedFilter, $berlin, $position, (int)$openRows[0]['id']); });
$measure['first_undecided'] = $profile(static function () use ($inbox, $openFilter, $berlin, $openRows, &$undecidedFirst): void { $undecidedFirst = $inbox(4401)->firstUndecided(null, null, $openFilter, $berlin, (int)$openRows[0]['id']); });
$withoutDecision = array_values(array_filter(array_slice($openRows, 1), static fn(array $row) => !(int)$row['decided']));
check($withoutDecision && ($undecidedNext['id'] ?? null) === (int)$withoutDecision[0]['id'] && ($undecidedFirst['id'] ?? null) === (int)$withoutDecision[0]['id'],
	'The way without a decision: the next and the first one are the first row after the first one that nobody decided about');
// What is open in all inboxes, as the hint of an empty personal mailbox names it (IndexController::elsewhere(), VM-226): one
// count after the page read its own counts (triage(), which reads the series once per request), the number of the tab of all
// inboxes.
$hinting = $inbox(4401);
$tab = Mail_Model_Inbox::tasks($hinting->triage(null, null, Mail_Model_Inbox::filter([]), $berlin)['ranks']);
$measure['elsewhere'] = $profile(static function () use ($hinting, $berlin, &$elsewhere): void { $elsewhere = Mail_Model_Inbox::tasks($hinting->ranks(null, null, Mail_Model_Inbox::filter([]), $berlin)); });
check($elsewhere > 0 && $elsewhere === $tab, 'The hint counts what the tab of all inboxes shows');
// Queries do not grow with the rows shown: no query per row.
check($measure['start_view']['queries'] > 0 && $measure['start_view']['queries'] <= 25 && $measure['open_view']['queries'] <= 3 && $measure['page_9']['queries'] <= 3 && $measure['next_open']['queries'] <= 3
	&& $measure['message_row']['queries'] <= 4 && $measure['message_row_listed']['queries'] <= 3 && $measure['message_row_reader']['queries'] === 0 && $measure['elsewhere']['queries'] === 1 && $measure['answered_next']['queries'] <= 3 && $measure['next_undecided']['queries'] <= 3 && $measure['first_undecided']['queries'] <= 3, 'Bounded queries: ' . json_encode($measure));
if ($timed) check($measure['start_view']['ms'] < 5000 && $measure['tidy_view']['ms'] < 5000, 'The start and the tidy view on 20,400 mails are built in time: ' . json_encode($measure));
// The way without a decision (block 7) costs what the way on costs: at most a fifth more than next_open, never above 250 ms.
if ($timed) check(max($measure['next_undecided']['ms'], $measure['first_undecided']['ms']) <= 250 && max($measure['next_undecided']['ms'], $measure['first_undecided']['ms']) <= 1.2 * $measure['next_open']['ms'],
	'The way without a decision in time: ' . json_encode($measure));
// The way on after answering (block 5) costs what the way on of the message page costs (block 3): at most a fifth more than
// next_open in the same run and never above 250 ms.
if ($timed) check($measure['answered_next']['ms'] <= 250 && $measure['answered_next']['ms'] <= 1.2 * $measure['next_open']['ms'], 'The way on after answering in time: ' . json_encode($measure));
else echo "timing: runs in tests/mail/timing.py\n";
echo json_encode($measure) . "\n";
// 200 rows per page (VM-196): the same queries, the start view looking among more of the newest messages; the time against
// the 50 above is reported, its limit is the one of the start view.
$sized = static function (int $size) use ($inbox): Mail_Model_Inbox { $model = $inbox(4401); $model->pageSize($size); return $model; };
$large = ['start_view' => $profile(static fn() => $start(200)), 'open_view' => $profile(static fn() => $sized(200)->messages(null, 1, ['view' => 'open'], $berlin)),
	'list' => $profile(static fn() => $sized(200)->messages(null, 1, Mail_Model_Inbox::rest([], null), $berlin)), 'page_9' => $profile(static fn() => $sized(200)->messages(null, 9, Mail_Model_Inbox::rest([], null), $berlin))];
$startRows = count($sized(200)->start(null, null, [], $berlin)['list']['rows']);
check($startRows === 200 && $large['start_view']['queries'] <= 25 && $large['open_view']['queries'] <= 3 && $large['list']['queries'] <= 3 && $large['page_9']['queries'] <= 3,
	'200 rows per page in the same queries: ' . json_encode(['rows' => $startRows, 'size_200' => $large]));
if ($timed) check($large['start_view']['ms'] < 5000, 'The start view with 200 rows per page on 20,400 mails in time: ' . json_encode($large));
echo json_encode(['size_200' => $large]) . "\n";
// Every join of a message to its AI result and to the decisions on it goes by its unique key (VM-159).
$plans = mailJoinPlans($db, $start);
check($plans && array_unique(array_merge(...array_values($plans))) === ['eq_ref'], 'Start view: AI results and decisions joined by their unique keys: ' . json_encode($plans));
// The state of the list for its automatic update (Mail_Model_Inbox::state()): one aggregate over the place, the same for
// the same list.
$state = static fn() => $inbox(4401)->state(null, null, [], $berlin);
$listState = ['list_state' => $profile(static function () use ($state): void { $state(); })];
check($listState['list_state']['queries'] <= 3 && $state() === $state(), 'The state of the list on 20,400 mails in few queries: ' . json_encode($listState));
if ($timed) check($listState['list_state']['ms'] < 5000, 'The state of the list on 20,400 mails in time: ' . json_encode($listState));
echo json_encode($listState) . "\n";
// Share of the rank "Rückmeldung prüfen" in the start view, measured only (no limit): the same view in the same run
// without it, for the same user without the view of contacts, which leaves the rank out of every query and changes
// nothing else of the view. Per query its time in ms, in the order the view runs them.
$responseShare = static function () use ($db, $start, $inbox, $berlin): array {
	$detail = static function () use ($db, $start): array {
		$profiler = $db->getProfiler();
		$profiler->setEnabled(true);
		$profiler->clear();
		$started = microtime(true);
		$start();
		$time = (int)round((microtime(true) - $started) * 1000);
		$queries = array_map(static fn(Zend_Db_Profiler_Query $query) => (int)round($query->getElapsedSecs() * 1000), $profiler->getQueryProfiles() ?: []);
		$profiler->setEnabled(false);
		return ['ms' => $time, 'queries' => $queries];
	};
	$with = $detail();
	$db->update('permission', ['contacts' => json_encode(['contact' => []])], ['userid = ?' => 4401, 'clientid = ?' => 1]);
	try {
		check(!isset($inbox(4401)->ranks(null, null, [], $berlin)[6]), 'Measured without the rank: no response to check without the view of contacts');
		$without = $detail();
	} finally { $db->update('permission', ['contacts' => json_encode(['contact' => ['view']])], ['userid = ?' => 4401, 'clientid = ?' => 1]); }
	return ['with' => $with, 'without' => $without, 'rank_ms' => $with['ms'] - $without['ms'], 'rank_percent' => round(100 * ($with['ms'] - $without['ms']) / max(1, $with['ms']), 1)];
};
// The open view by its definition, for this comparison only: every message of the place but its own whose rank is open,
// without the first selection of scoped() and with the rank computed anew for each condition. The view, its first
// matters, its counts per rank and its pages equal it for every user.
$defined = static function (Mail_Model_Inbox $model) use ($berlin): array { return Closure::bind(function () use ($berlin): array {
	$filter = ['view' => 'open', 'rank' => '', 'group' => ''] + self::filter([]);
	$select = $this->scoped(null, null, ['view' => '', 'rest' => false] + $filter, $berlin)
		->joinLeft(['ait' => 'mailai'], 'ait.clientid = m.clientid AND ait.mailmessageid = m.id', [])
		->joinLeft(['mf' => 'mailfollow'], 'mf.clientid = m.clientid AND mf.mailmessageid = m.id AND mf.userid = 0', [])
		->joinLeft(['mp' => 'mailfollow'], $this->db->quoteInto('mp.clientid = m.clientid AND mp.mailmessageid = m.id AND mp.userid = ?', $this->userId), [])
		->where('NOT (m.fromaddress <=> b.address)')->where($this->rank($berlin) . ' > 0');
	$ranks = array_map('intval', $this->db->fetchPairs((clone $select)->columns(['openrank' => new Zend_Db_Expr($this->rank($berlin)), 'total' => new Zend_Db_Expr('COUNT(*)')])->group('openrank')));
	ksort($ranks);
	$rows = fn(Zend_Db_Select $query, int $limit, int $offset): array => array_map(static fn(array $row) => [(int)$row['id'], (int)$row['openrank']], $this->rows($query, $berlin, true, $filter, $limit, $offset));
	$last = min(200, max(1, (int)ceil(array_sum($ranks) / self::PAGE_SIZE)));
	return ['ranks' => $ranks, 'total' => array_sum($ranks), 'first' => $rows((clone $select)->having('openrank <= 3'), self::FIRST, 0),
		'page_1' => $rows(clone $select, self::PAGE_SIZE, 0), 'page_200' => $rows(clone $select, self::PAGE_SIZE, ($last - 1) * self::PAGE_SIZE)];
}, $model, Mail_Model_Inbox::class)(); };
$shown = static function (Mail_Model_Inbox $model) use ($berlin): array {
	$rows = static fn(array $list): array => array_map(static fn(array $row) => [(int)$row['id'], (int)$row['openrank']], $list);
	$page = $model->messages(null, 1, ['view' => 'open'], $berlin);
	return ['ranks' => $model->ranks(null, null, [], $berlin), 'total' => (int)$page['total'], 'first' => $rows($model->first(null, null, [], $berlin)),
		'page_1' => $rows($page['rows']), 'page_200' => $rows($model->messages(null, 200, ['view' => 'open'], $berlin)['rows'])];
};
$sameView = static function (string $stock) use ($inbox, $defined, $shown, $separate, $onePass, $sales): void {
	foreach ([[4401, 1], [4402, 1], [4403, 1], [4405, 1], [4404, 2]] as [$user, $client]) {
		$model = $inbox($user, $client);
		$expected = $defined($model);
		$actual = $shown($model);
		check($actual === $expected, "Open view of $user ($stock) as defined: " . json_encode(['expected' => $expected['ranks'], 'actual' => $actual['ranks']]));
		// The start view in one pass equals the separate queries, of all inboxes and of one.
		foreach ($user === 4401 ? [null, $sales] : [null] as $mailbox) {
			$expected = $separate($model, $mailbox);
			$actual = array_merge($expected, $onePass($model, $mailbox));
			check($actual === $expected, "Start view of $user ($stock, mailbox " . ($mailbox ?? 'all') . ') in one pass: ' . json_encode(array_keys(array_filter($expected, static fn($part, $key) => $actual[$key] !== $part, ARRAY_FILTER_USE_BOTH))));
		}
	}
};
$sameView('before the known contacts');
// When the newest messages are mostly to tidy up, the start view finds the latest of the rest further back: the same as
// the separate queries (temporarily declared spam, restored afterwards).
$flood = $db->fetchPairs("SELECT id, bulkkind FROM mailmessage WHERE mailboxid = ? AND COALESCE(bulkkind, '') = '' ORDER BY receivedutc DESC, id DESC LIMIT 400", [$sales]);
$db->query("UPDATE mailmessage SET bulkkind = 'spam' WHERE id IN (" . implode(',', array_keys($flood)) . ')');
try {
	$model = $inbox(4401);
	$expected = $separate($model, $sales);
	check($expected['tidy']['total'] >= 300 && array_merge($expected, $onePass($model, $sales)) === $expected, 'Start view in one pass when the newest messages are mostly to tidy up: ' . json_encode($expected['tidy']));
} finally { foreach ($flood as $id => $kind) $db->update('mailmessage', ['bulkkind' => $kind], ['id = ?' => $id]); }
echo json_encode(['response_share' => ['answers' => 0], 'start_view' => $responseShare()]) . "\n";

// --- "Rückmeldung prüfen" without an age limit on the large stock -------------------------------------------------------
// The worst case: all 20,000 old read mails come from known contacts, a quarter of those in "Vertrieb" answered from the
// mailbox's own address. The rank holds every unanswered one however old, its count is exact, and the list stays paged.
$before = $inbox(4401)->ranks(null, null, [], $berlin)[6] ?? 0;
$db->insert('contact', ['catid' => 0, 'clientid' => 1, 'contactid' => 94002, 'name1' => 'Bestand Kunde GmbH', 'deleted' => 0]);
$stockContact = (int)$db->lastInsertId();
$db->query("INSERT INTO email (module, controller, parentid, email, password, clientid, deleted) SELECT 'contacts', 'contact', ?, CONCAT('kunde', seq, '@stock.test'), 'fixture', 1, 0 FROM seq_0_to_399", [$stockContact]);
$db->query("UPDATE mailmessage SET messageid = CONCAT('stock-', id, '@stock.test') WHERE mailboxid IN (?, ?) AND fromaddress LIKE '%@stock.test'", [$sales, $team]);
$db->query("INSERT INTO mailmessage (clientid, mailboxid, sourcekey, source, folder, fromname, fromaddress, subject, receivedutc, parsestatus, rawpath, rawsize, rawsha256, bulkkind, seenatimport, created, inreplyto)"
	. " SELECT 1, mailboxid, SHA2(CONCAT('start-stock-reply-', id), 256), 'imap', 'Gesendet', 'Vertrieb', 'vertrieb@start.test', CONCAT('Re: ', subject), receivedutc + INTERVAL 1 HOUR, 'complete', 'files/mail/x', 1,"
	. " REPEAT('b', 64), '', 1, UTC_TIMESTAMP(), messageid FROM mailmessage WHERE mailboxid = ? AND fromaddress LIKE '%@stock.test' AND id MOD 4 = 0", [$sales]);
$answered = (int)$db->fetchOne("SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND folder = 'Gesendet' AND inreplyto LIKE 'stock-%'", [$sales]);
$profiler->setEnabled(true);
$profiler->clear();
$counted = microtime(true);
$ranks = $inbox(4401)->ranks(null, null, [], $berlin);
$counted = (int)round((microtime(true) - $counted) * 1000);
$profiles = $profiler->getQueryProfiles();
$countQuery = end($profiles)->getQuery();
$profiler->setEnabled(false);
$plan = array_map(static fn(array $row) => array_intersect_key($row, array_flip(['select_type', 'table', 'type', 'key', 'rows'])), $db->fetchAll('EXPLAIN ' . $countQuery));
$response = ['answered' => $answered, 'count' => ($ranks[6] ?? 0) - $before, 'count_ms' => $counted,
	'rank_page_1' => $profile(static fn() => $inbox(4401)->messages(null, 1, Mail_Model_Inbox::filter(['view' => 'open', 'rank' => 'response']), $berlin)),
	'rank_page_200' => $profile(static fn() => $inbox(4401)->messages(null, 200, Mail_Model_Inbox::filter(['view' => 'open', 'rank' => 'response']), $berlin)),
	'open_view' => $profile(static fn() => $inbox(4401)->messages(null, 1, ['view' => 'open'], $berlin)), 'start_view' => $profile($start), 'plan' => $plan];
$page = $inbox(4401)->messages(null, 1, Mail_Model_Inbox::filter(['view' => 'open', 'rank' => 'response']), $berlin);
check($answered >= 3000 && $response['count'] === 20000 - $answered && (int)$page['total'] === ($ranks[6] ?? 0) && count($page['rows']) === 50, 'Every unanswered old mail of a known contact is a response to check, counted exactly and paged: ' . json_encode($response));
check($response['rank_page_1']['queries'] <= 3, 'Bounded queries on 20,000 old mails of known contacts: ' . json_encode($response));
if ($timed) check($response['count_ms'] < 5000 && $response['rank_page_1']['ms'] < 5000 && $response['rank_page_200']['ms'] < 5000 && $response['start_view']['ms'] < 8000,
	'In time on 20,000 old mails of known contacts: ' . json_encode($response));
echo json_encode($response) . "\n";
$sameView('20,000 old mails of known contacts, ' . $answered . ' answered');
echo json_encode(['response_share' => ['answers' => $answered], 'start_view' => $responseShare()]) . "\n";
$db->query("DELETE FROM mailmessage WHERE mailboxid = ? AND folder = 'Gesendet' AND inreplyto LIKE 'stock-%'", [$sales]);
$db->query('DELETE FROM email WHERE parentid = ? AND module = ?', [$stockContact, 'contacts']);
$db->query('DELETE FROM contact WHERE id = ?', [$stockContact]);
echo "PASS: $checks start view checks\n";
