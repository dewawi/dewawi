<?php

// Start view of the inbox (order "Posteingang, zentrale Unterlagen und KI-Antworten", part 1): 400 mixed new mails after a
// trip on top of 20,000 existing ones. An overdue offer, a follow-up due today, an urgent fault, today's request for a
// reply, a customer answer while we wait, a later deadline, an unclear deadline, an internal task, advertising, a single
// case without a check, a failed check and a done mail. Checks the order of the open view, a later deadline apart from
// the due ones, the first matters of the start view, the number per rank against exactly the messages behind it,
// findability over all pages, private reminders, rights (reader, other tenant, administrator without membership) and the
// cost of the start view (queries and time) on the large stock. Results: JSON on stdout, then PASS. Nothing reaches a network.
require __DIR__ . '/bootstrap.php';

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }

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
	&& $rank($internal) === 4 && $rank($answer) === 4 && $rank($waiting) === 5 && $rank($decided) === 5 && $rank($unclear) === 6 && $rank($single) === 6 && $rank($failed) === 6 && !isset($rows[$done])
	&& array_values(array_intersect(array_keys($rows), $ids['ads'])) === [$ids['ads'][269], $ids['ads'][149]] && $rank($ids['ads'][149]) === 6 && $rank($ids['ads'][269]) === 6 && !array_intersect(array_keys($rows), $ids['routine']),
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
check($triage['ranks'] === [1 => 3, 2 => 1, 3 => 2, 4 => 4, 5 => 2, 6 => 5 + $unchecked], 'Counted per rank: ' . json_encode($triage['ranks']));
$all = [];
foreach (Mail_Model_Inbox::OPEN_RANKS as $number => $name) {
	$set = $inbox(4401)->messages(null, 1, Mail_Model_Inbox::filter(['view' => 'open', 'rank' => $name]), $berlin);
	check($set['total'] === ($triage['ranks'][$number] ?? 0) && array_unique(array_map('intval', array_column($set['rows'], 'openrank'))) == [$number], "The number of $name shows exactly its messages");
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

// --- Findability over all pages: every new mail once in "Alle", the first matters within the first page ----------------
$seen = [];
for ($page = 1; $page <= 9; $page++) foreach ($inbox(4401)->messages(null, $page, [], $berlin)['rows'] as $row) $seen[] = (int)$row['id'];
$new = array_merge(...array_values($ids));
check(count($seen) === count(array_unique($seen)) && !array_diff($new, $seen), 'Every new mail is found once over the pages of "Alle"');

// --- Rights --------------------------------------------------------------------------------------------------------
$reader = $inbox(4403)->triage(null, null, [], $berlin);
$readerOpen = array_map('intval', array_column($inbox(4403)->messages(null, 1, ['view' => 'open'], $berlin)['rows'], 'id'));
$readerRanks = array_map('intval', array_column($inbox(4403)->messages(null, 1, ['view' => 'open'], $berlin)['rows'], 'openrank', 'id'));
check(!in_array($overdue, $readerOpen, true) && ($readerRanks[$reminded] ?? 0) === 4 && in_array($urgent, $readerOpen, true) && in_array($dueToday, $readerOpen, true)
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
check($reply === ['line' => 'können Sie uns bis Freitag ein Angebot für 3 Pumpen K40 schicken? Danke!', 'more' => '', 'attachment' => false], 'Preview without greeting, closing, signature and quote: ' . json_encode($reply, JSON_UNESCAPED_UNICODE));
$forward = $preview("Bitte prüfen.\n\n-----Ursprüngliche Nachricht-----\nVon: Lieferant\nBetreff: Preise");
check($forward['line'] === 'Bitte prüfen.', 'Preview without forwarded history');
$html = $preview('', '<html><head><title>Newsletter</title><style>p{color:red}</style></head><body><p>Hello,</p><p>please send the <b>datasheet</b> &amp; price.</p>'
	. '<img src="https://tracker.test/open.gif"><script>alert(1)</script><blockquote>old text</blockquote></body></html>');
check($html['line'] === 'please send the datasheet & price.' && !preg_match('/tracker|alert|old text|Newsletter|color/', json_encode($html)), 'HTML only: visible plain text, no image, script, style or quote: ' . json_encode($html));
check($preview('', '', 2) === ['line' => '', 'more' => '', 'attachment' => true] && $preview("> nur Zitat\n", '', 1)['attachment'] && $preview('', '', 0) === ['line' => '', 'more' => '', 'attachment' => false],
	'Only attachments: said so; nothing at all: no preview');
$long = $preview(str_repeat('Lieferung der Ersatzteile für die Anlage wie besprochen. ', 40));
check(mb_strlen($long['line']) <= Mail_Model_Inbox::PREVIEW_LINE && mb_strlen($long['line']) > 140 && str_ends_with($long['line'], '…') && mb_strlen($long['more']) <= Mail_Model_Inbox::PREVIEW && mb_strlen($long['more']) > 560 && str_ends_with($long['more'], '…'),
	'A long text: a line and a limited longer preview');
check($preview("Text \u{202E}mit\u{0007} Steuerzeichen")['line'] === 'Text mit Steuerzeichen', 'No control or direction characters');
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
$start = static function () use ($inbox, $berlin): void {
	$model = $inbox(4401);
	// As the controller builds it: the rest below the start view, the first matters, the latest messages to tidy up.
	$list = $model->messages(null, 1, Mail_Model_Inbox::rest([], null), $berlin);
	$first = $model->first(null, null, [], $berlin);
	$tidyFirst = $model->tidyFirst(null, null, [], $berlin);
	$rows = array_merge($first, $tidyFirst, $list['rows']);
	$model->hints($rows);
	$model->previews(array_column($rows, 'id'));
	$model->rowMoves($rows);
	$model->triage(null, null, [], $berlin);
	$model->tidy(null, null, [], $berlin, 0);
};
$start();
$measure = ['stock' => 20000, 'new' => 400, 'stock_seconds' => $stocked, 'start_view' => $profile($start), 'open_view' => $profile(static fn() => $inbox(4401)->messages(null, 1, ['view' => 'open'], $berlin)),
	'tidy_view' => $profile(static function () use ($inbox, $berlin): void { $model = $inbox(4401); $tidy = $model->tidy(null, null, ['view' => 'tidy'], $berlin); $model->groupMoves(null, null, $tidy['groups'], ['view' => 'tidy'], $berlin); }),
	'page_9' => $profile(static fn() => $inbox(4401)->messages(null, 9, Mail_Model_Inbox::rest([], null), $berlin)), 'search' => $profile(static fn() => $inbox(4401)->messages(null, 1, ['q' => 'Vorgang 12345'], $berlin))];
// Queries do not grow with the rows shown: no query per row.
check($measure['start_view']['queries'] > 0 && $measure['start_view']['queries'] <= 25 && $measure['open_view']['queries'] <= 3 && $measure['page_9']['queries'] <= 3, 'Bounded queries: ' . json_encode($measure));
check($measure['start_view']['ms'] < 5000 && $measure['tidy_view']['ms'] < 5000, 'The start and the tidy view on 20,400 mails are built in time: ' . json_encode($measure));
echo json_encode($measure) . "\n";
echo "PASS: $checks start view checks\n";
