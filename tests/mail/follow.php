<?php

// Open matters decided by people and follow-ups (Mail_Service_Follow, Mail_Model_Inbox open ranks): the day an AI deadline
// names (Mail_Service_Deadline) and nothing guessed; overdue and due today first; what people decided wins over a later AI
// result; waiting with an answer that arrives before the follow-up; a sent answer alone closes nothing; confirmed and
// removed deadlines; team and private follow-ups; rights (owner, editor, reader, other tenant, administrator), revisions,
// invalid values; the history of the matter and the processing state, private entries only for their user; tidy-up
// protection; a review is finished only on an unfiltered list. Synthetic data only; nothing reaches a network.
require __DIR__ . '/bootstrap.php';

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
function fails(callable $run): string { try { $run(); return 'none'; } catch (Throwable $e) { return $e->getMessage() . '/' . $e->getCode(); } }

// --- The day a deadline names ----------------------------------------------------------------------------------------
$berlin = new DateTimeZone('Europe/Berlin');
// Wednesday, 16.12.2026, 10:00 in Berlin.
$wednesday = '2026-12-16 09:00:00';
foreach ([
	'heute bis 14 Uhr' => '2026-12-16', 'Heute Morgen' => '2026-12-16', 'morgen früh' => '2026-12-17', 'übermorgen' => '2026-12-18', 'bis Freitag' => '2026-12-18',
	'Freitag, 18.12.' => '2026-12-18', 'bis 18.12.2026' => '2026-12-18', '18.12.26' => '2026-12-18', '2027-01-08' => '2027-01-08', 'January 8th, 2027' => '2027-01-08', '8. Januar' => '2027-01-08', 'by tomorrow' => '2026-12-17',
	'Lieferung 1.240,00 EUR bis 20.12.' => '2026-12-20', '18. Dezember' => '2026-12-18',
	// A day that had passed when the message came (a reminder, a promised day) within 92 days before it, also without year.
	'bis 15.12.' => '2026-12-15', 'fällig seit 15.12.2026' => '2026-12-15', 'bis 15.9.' => '2026-09-15', '15.09.2026' => '2026-09-15',
	// Nothing guessed: a weekday that contradicts the date, the weekday of the message, "nächsten", a day more than 92 days
	// before the message, vague periods, a start instead of a deadline, two days, an impossible date, no day at all.
	'Freitag, 19.12.' => null, 'bis Mittwoch' => null, 'nächsten Freitag' => null, 'bis 14.9.' => null, '14.09.2026' => null, 'vor dem 15.12.' => null, 'ab 15.12.' => null,
	'nicht vor dem 15.12.2026' => null, 'Ende der Woche' => null, 'KW 52' => null,
	'zeitnah' => null, 'nicht vor dem 3. März 2027' => null, 'ab Montag' => null, 'bis 20.12. oder 21.12.' => null, '31.02.2027' => null, '12,5 kg' => null, 'Dezember 2026' => null, '' => null,
	// English "the day after tomorrow" is a day, not a start ("after") with tomorrow.
	'the day after tomorrow' => '2026-12-18',
	// Turkish with the endings the language attaches, in capitals (dotless and dotted i) and next to the weekday it begins.
	'bugün' => '2026-12-16', 'yarına kadar' => '2026-12-17', 'YARIN' => '2026-12-17', 'yarından sonra' => '2026-12-18', 'öbür gün' => '2026-12-18', 'cumaya kadar' => '2026-12-18',
	'Cumartesiye kadar' => '2026-12-19', 'pazartesi' => '2026-12-21', 'SALI' => '2026-12-22', 'CUMARTESİ' => '2026-12-19', "18 Aralık'a kadar" => '2026-12-18', '8 Ocak 2027' => '2027-01-08',
	'15 Mayıs 2027' => '2027-05-15', '18.12.2026 tarihine kadar' => '2026-12-18', '8 Ocak' => '2027-01-08',
	'Çarşamba' => null, 'gelecek cuma' => null, 'haftaya cuma' => null, 'ay sonu' => null, 'hafta sonuna kadar' => null, 'cumadan önce' => null,
	'pazartesiden itibaren' => null, 'en kısa sürede' => null, 'yakında' => null, 'cuma veya pazartesi' => null,
	// Only the endings Turkish attaches (after an apostrophe, a possessive, with joining y or n), never other letters: a word
	// that begins with a day, a month or a vague word is another word, and an unambiguous date next to it still counts.
	'Cuma gününe kadar' => '2026-12-18', 'perşembeye' => '2026-12-17', "Pazar'a kadar" => '2026-12-20', 'Pazar’a kadar' => '2026-12-20', 'pazar günü' => '2026-12-20',
	"Pazartesi'ye" => '2026-12-21', 'PAZARTESİYE' => '2026-12-21', 'salıya' => '2026-12-22', 'yarınki toplantı' => '2026-12-17', 'bugün içinde' => '2026-12-16',
	'31 aralığa' => '2026-12-31', "15 Ocak 2027'ye" => '2027-01-15', "8 Şubat 2027'ye" => '2027-02-08',
	'pazarlama' => null, 'pazarlık' => null, 'pazaryeri' => null, 'salıncak' => null, 'salınım' => null, 'bugünlerde' => null, 'cumaları' => null,
	'pazarlama raporu cumaya kadar' => '2026-12-18', 'pazarlık sonucu pazartesiye kadar' => '2026-12-21', 'salıncak siparişi perşembeye kadar' => '2026-12-17',
	'pazaryeri ilanı cumartesiye kadar' => '2026-12-19', 'haftalık rapor cumaya kadar' => '2026-12-18', 'başarı raporu cumaya kadar' => '2026-12-18',
	'ortak dosya cumaya kadar' => '2026-12-18', 'yakındaki depo cumaya kadar' => '2026-12-18',
	'test sonucu 15.01.2027 tarihine kadar' => '2027-01-15', 'sonuçları 15.01.2027 tarihine kadar' => '2027-01-15', 'sonuç 15.01.2027' => '2027-01-15',
	'ayın sonunda 15.01.2027' => null, 'son çeyreğinde 15.01.2027' => null, 'ayın son haftasında 15.01.2027' => null, 'ayın ortasına kadar' => null,
] as $words => $day) check(Mail_Service_Deadline::resolve($words, $wednesday, $berlin) === $day, "Deadline \"$words\": " . var_export(Mail_Service_Deadline::resolve($words, $wednesday, $berlin), true));
// Relative to the message in the tenant time zone: 23:30 UTC is already the next day in Berlin.
check(Mail_Service_Deadline::resolve('morgen', '2026-12-16 23:30:00', $berlin) === '2026-12-18' && Mail_Service_Deadline::resolve('morgen', '2026-12-16 23:30:00', new DateTimeZone('UTC')) === '2026-12-17',
	'"morgen" counts from the day of the message in the tenant time zone');
// Across the year end: a date without year before the day of the message counts in the next year within 92 days of it,
// unless it lies at most 92 days before the message: the nearer reading wins.
$december = '2026-12-29 09:00:00';
foreach ([['bis 5. Januar', $december, '2027-01-05'], ['bis zum 5.1.', $december, '2027-01-05'], ['by January 5', $december, '2027-01-05'], ['bis Freitag', $december, '2027-01-01'],
	['bis Montag', $december, '2027-01-04'], ['bis 29.12.', $december, '2026-12-29'], ['bis 5. Januar oder Freitag', $december, null], ['nächste Woche', $december, null],
	['bis 28.12.', $december, '2026-12-28'], ['bis 10.3.', '2027-03-15 09:00:00', '2027-03-10'], ['bis 20.12.', '2027-02-01 09:00:00', '2026-12-20'],
	['bis 2.11.', '2027-02-02 09:00:00', '2026-11-02'], ['bis 1.11.', '2027-02-02 09:00:00', '2027-11-01'], ['bis 10.12.', '2027-03-15 09:00:00', '2027-12-10'], ['bis 15.1.', '2026-11-30 09:00:00', '2027-01-15'],
	['bis 3.3.', '2026-12-01 09:00:00', '2027-03-03'], ['bis 4.3.', '2026-12-01 09:00:00', null], ['bis 29.2.', '2027-12-10 09:00:00', '2028-02-29'], ['bis 29.2.', '2026-12-10 09:00:00', null],
	['morgen', '2026-12-31 10:00:00', '2027-01-01'], ['heute', '2026-12-31 23:30:00', '2027-01-01'], ['bis 2.1.', '2026-12-31 23:30:00', '2027-01-02']] as [$words, $received, $day]) {
	check(Mail_Service_Deadline::resolve($words, $received, $berlin) === $day, "Deadline \"$words\" on $received: " . var_export(Mail_Service_Deadline::resolve($words, $received, $berlin), true));
}

// --- Accounts, mailboxes, messages ----------------------------------------------------------------------------------
// 2901 owns "Termine" and edits the shared "Vertrieb"; 2902 edits, 2903 reads "Vertrieb"; 2904 belongs to tenant 2;
// 2905 administrates tenant 1 without membership.
$db = Mail_Model_Database::adapter();
$now = gmdate('Y-m-d H:i:s');
$utc = new DateTimeZone('UTC');
foreach ([2901 => [1, 0], 2902 => [1, 0], 2903 => [1, 0], 2904 => [2, 0], 2905 => [1, 1]] as $id => [$client, $admin]) {
	$db->insert('user', ['id' => $id, 'name' => 'Vorgang ' . $id, 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => 0]);
}
$box = static function (string $name, string $type, ?int $owner, array $members) use ($db, $now): int {
	$db->insert('mailbox', ['clientid' => 1, 'name' => $name, 'address' => strtolower($name) . '@follow.test', 'type' => $type, 'owneruserid' => $owner, 'aimode' => 'manual', 'created' => $now,
		'imaphost' => $type === 'personal' ? 'mail.test' : null, 'imapport' => $type === 'personal' ? 993 : null, 'imapsecurity' => $type === 'personal' ? 'tls' : null, 'imapuser' => $type === 'personal' ? 'x' : null]);
	$id = (int)$db->lastInsertId();
	foreach ($members as $user => $canWork) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $id, 'userid' => $user, 'canwork' => $canWork, 'created' => $now]);
	if ($owner) $db->insert('mailboxlog', ['clientid' => 1, 'mailboxid' => $id, 'action' => 'ai_manual', 'actor' => $owner, 'created' => $now]);
	return $id;
};
$own = $box('Termine', 'personal', 2901, [2901 => 0]);
$team = $box('Vertrieb', 'shared', null, [2901 => 1, 2902 => 1, 2903 => 0]);
$counter = 0;
$import = static function (int $mailbox, string $subject, array $headers = [], string $from = 'Kunde <kunde@kunde.test>', string $body = 'Bitte um Rückmeldung.', int $hoursAgo = 2) use ($db, &$counter): int {
	$counter++;
	$raw = "From: $from\r\nTo: <x@follow.test>\r\nSubject: $subject\r\nMessage-ID: <follow-$counter@example.test>\r\nDate: " . gmdate('D, d M Y H:i:s +0000', time() - $hoursAgo * 3600) . "\r\n"
		. implode('', array_map(fn($h) => "$h\r\n", $headers)) . "Content-Type: text/plain; charset=utf-8\r\n\r\n$body\r\n";
	return (new Mail_Service_Import($db))->import(1, $mailbox, $raw, ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 1, 'uid' => 7000 + $counter, 'arrival' => true, 'seen' => false])['id'];
};
$result = static function (int $message, string $category, string $priority = 'normal', string $reply = 'nein', string $deadline = '', ?string $due = null, string $state = 'done', ?string $omitted = null) use ($db): void {
	$row = $db->fetchRow('SELECT mailboxid, rawsha256 FROM mailmessage WHERE id = ?', [$message]);
	$db->query('DELETE FROM mailai WHERE mailmessageid = ?', [$message]);
	$db->insert('mailai', ['clientid' => 1, 'mailboxid' => (int)$row['mailboxid'], 'mailmessageid' => $message, 'rawsha256' => $row['rawsha256'], 'origin' => 'manual', 'requestedby' => 2901, 'state' => $state,
		'category' => $state === 'done' ? $category : null, 'priority' => $state === 'done' ? $priority : null, 'reply' => $state === 'done' ? $reply : null, 'summary' => $state === 'done' ? 'Zusammenfassung' : null,
		'deadline' => $state === 'done' && $deadline !== '' ? $deadline : null, 'duedate' => $due, 'omitted' => $omitted, 'created' => gmdate('Y-m-d H:i:s'), 'requested' => gmdate('Y-m-d H:i:s'),
		'finished' => $state === 'done' ? gmdate('Y-m-d H:i:s') : null, 'checked' => $state === 'done' ? gmdate('Y-m-d H:i:s') : null]);
};
$inbox = static function (int $user, int $client = 1): Mail_Model_Inbox { mailActor($user, $client); return new Mail_Model_Inbox(); };
$follow = static function (int $user, int $client = 1) use ($berlin): Mail_Service_Follow { mailActor($user, $client); return new Mail_Service_Follow($berlin); };
$change = static fn(int $user, int $id, string $op, string $value, int $revision, string $waitingon = '', string $scope = 'team') => $follow($user)->change($inbox($user)->message($id), $op, $value, $revision, $waitingon, $scope);
$revision = static fn(int $id) => (int)$db->fetchOne('SELECT revision FROM mailfollow WHERE mailmessageid = ? AND userid = 0', [$id]);
$open = static fn(int $user, ?int $mailbox = null, array $filter = []) => array_column($inbox($user)->messages($mailbox, 1, ['view' => 'open'] + $filter, $berlin)['rows'], null, 'id');
$rank = static fn(int $user, int $id) => (int)($open($user)[$id]['openrank'] ?? 0);
$today = (new DateTimeImmutable('today', $berlin));
$day = static fn(int $days) => $today->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
// The tenant's own AI access (a synthetic key, never sent anywhere) and the settings of this run, restored at the end.
$ini = BASE_PATH . '/configs/mail.ini';
$original = file_get_contents($ini);
$access = $db->fetchAll('SELECT * FROM mailaiaccess WHERE clientid = 1');
// Also after a failed check: later suites expect no mailbox of these with hints switched on.
register_shutdown_function(static function () use ($ini, $original, $db, $access, $own, $team): void {
	file_put_contents($ini, $original);
	$db->query('DELETE FROM mailaiaccess WHERE clientid = 1');
	foreach ($access as $row) $db->insert('mailaiaccess', $row);
	$db->update('mailbox', ['aimode' => 'off'], ['id IN (?)' => [$own, $team]]);
	Mail_Service_Ai::reset();
});
file_put_contents($ini, preg_replace('/^\[ai\].*\z/ms', '', $original) . "[ai]\ncalls_per_run = 5\n");
$sealed = DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'test-follow-' . bin2hex(random_bytes(12)));
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 50, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), 0)'
	. ' ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = 50, credential = VALUES(credential)', [$sealed]);
Mail_Service_Ai::reset();

// --- Ranks: due first, then what people decided, then the hints -------------------------------------------------------
$overdue = $import($own, 'Angebot Kühlzelle – Frist');
$result($overdue, 'Angebotsanfrage', 'normal', 'ja', 'bis Freitag', $day(-1));
$dueToday = $import($own, 'Lieferung heute bestätigen');
$result($dueToday, 'Lieferung', 'normal', 'nein', 'heute', $day(0));
$vague = $import($own, 'Rückmeldung Ende der Woche');
$result($vague, 'Sonstiges', 'normal', 'nein', 'Ende der Woche');
$question = $import($own, 'Frage zu Pumpen');
$result($question, 'Angebotsanfrage', 'normal', 'ja');
$advert = $import($own, 'Rabattaktion', ['List-Id: <aktion.lieferant.test>']);
$result($advert, 'Werbung');
$answered = $import($own, 'Bitte um Bestätigung');
$result($answered, 'Sonstiges', 'normal', 'ja');
// Answered with another mail program: its copy in Sent refers to it.
$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => $own, 'sourcekey' => hash('sha256', 'follow-answer'), 'source' => 'imap', 'folder' => 'Sent', 'fromaddress' => 'termine@follow.test', 'subject' => 'AW: Bitte um Bestätigung',
	'inreplyto' => $db->fetchOne('SELECT messageid FROM mailmessage WHERE id = ?', [$answered]), 'messageid' => '<follow-sent@follow.test>', 'receivedutc' => gmdate('Y-m-d H:i:s', time() - 600), 'parsestatus' => 'complete',
	'rawpath' => 'files/mail/x', 'rawsize' => 1, 'rawsha256' => str_repeat('b', 64), 'bulkkind' => '', 'created' => $now]);
$rows = $open(2901, $own);
check((int)$rows[$overdue]['openrank'] === 1 && (int)$rows[$dueToday]['openrank'] === 1 && (int)$rows[$vague]['openrank'] === 7 && (int)$rows[$question]['openrank'] === 3 && !isset($rows[$advert])
	&& (int)$rows[$answered]['openrank'] === 5, 'Overdue and due today first, a vague deadline to check until confirmed, a reply needed, advertising not open, answered: waiting: ' . json_encode(array_map(fn($r) => (int)$r['openrank'], $rows)));
check(array_keys($rows)[0] === $overdue && array_keys($rows)[1] === $dueToday && $rows[$overdue]['duedate'] === $day(-1) && $rows[$vague]['duedate'] === null, 'Within a rank the earliest day first; no day for vague words');
// The kinds of the response the AI read decide rank and reason (instruction version 5, user decision E-A1): a written
// reply or a call back waits for us (3), another action or internal work without a written reply is work (4), also after
// a reply was sent; a result without kinds ranks as before, and people's decisions still come first.
$kinded = static function (string $subject, string $category, string $reply, ?string $kinds) use ($import, $result, $db, $own): int {
	$id = $import($own, $subject);
	$result($id, $category, 'normal', $reply);
	$db->update('mailai', ['replykind' => $kinds], ['mailmessageid = ?' => $id]);
	return $id;
};
$kindCases = [
	'written' => [$kinded('Art schriftlich', 'Sonstiges', 'ja', 'schriftlich'), 3, 5], 'call back' => [$kinded('Art Rückruf', 'Sonstiges', 'ja', 'rueckruf'), 3, 5],
	'action and written' => [$kinded('Art Handlung und Antwort', 'Sonstiges', 'ja', 'handlung,schriftlich'), 3, 4], 'action' => [$kinded('Art Handlung', 'Sonstiges', 'ja', 'handlung'), 4, 4],
	'internal, no reply' => [$kinded('Art intern', 'Sonstiges', 'nein', 'intern'), 4, 4], 'internal and written' => [$kinded('Art intern und Antwort', 'Sonstiges', 'ja', 'intern,schriftlich'), 3, 5],
	'action, no reply' => [$kinded('Art Download', 'Sonstiges', 'nein', 'handlung'), 4, 4], 'none needed' => [$kinded('Art keine', 'Sonstiges', 'nein', ''), 0, 0],
	'earlier result' => [$kinded('Art früher', 'Sonstiges', 'ja', null), 3, 5], 'earlier, empty list' => [$kinded('Art leer', 'Sonstiges', 'ja', ''), 3, 5],
];
$ranks = static fn() => array_map(static fn(array $case) => $rank(2901, $case[0]), $kindCases);
check($ranks() === array_map(static fn(array $case) => $case[1], $kindCases), 'Before a reply: ranks by the kinds of the response: ' . json_encode($ranks()));
$sent = 0;
foreach ($kindCases as [$id]) $db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => $own, 'sourcekey' => hash('sha256', 'follow-kind-' . ++$sent), 'source' => 'imap', 'folder' => 'Sent', 'fromaddress' => 'termine@follow.test',
	'subject' => 'AW: Art', 'inreplyto' => $db->fetchOne('SELECT messageid FROM mailmessage WHERE id = ?', [$id]), 'messageid' => "<follow-kind-$sent@follow.test>", 'receivedutc' => gmdate('Y-m-d H:i:s', time() - 300),
	'parsestatus' => 'complete', 'rawpath' => 'files/mail/x', 'rawsize' => 1, 'rawsha256' => str_repeat('c', 64), 'bulkkind' => '', 'created' => $now]);
check($ranks() === array_map(static fn(array $case) => $case[2], $kindCases), 'After a sent reply: an action stays work, a written reply or a call back waits: ' . json_encode($ranks()));
check($change(2901, $kindCases['action'][0], 'need', 'waiting', 0, 'customer') === 'follow_need' && $rank(2901, $kindCases['action'][0]) === 5, 'People decided waiting: the AI\'s action does not replace it');
// The instruction version itself decides nothing: a result of version 5 ranks as one of version 6, by its kinds.
$kindIds = array_map(static fn(array $case) => (int)$case[0], $kindCases);
$versioned = static function (int $version) use ($db, $kindIds, $ranks): array { $db->query('UPDATE mailai SET version = ? WHERE mailmessageid IN (' . implode(',', $kindIds) . ')', [$version]); return $ranks(); };
check($versioned(5) === $versioned(Mail_Service_Ai::VERSION), 'A result of version 5 ranks as one of the current version: ' . json_encode($versioned(5)));
// Done again (the owner's mark), so the later checks of this suite count as before.
$db->query("UPDATE mailmessage SET mark = 'done' WHERE clientid = 1 AND id IN (" . implode(',', $kindIds) . ')');
// A business category alone is no task (VM-193, user 30.12.): a result since version 5 naming neither a reply nor an action
// is to check with its reason, never information or a tidy-up suggestion; before version 5 it is work as before; an order
// the AI read as an action (version 6) is a task. Whatever protects a message keeps its rank: a deadline (a day people
// confirmed or the AI named), a follow-up, people's decision, a team request taken or assigned, the AI's urgency, a call
// back or another action, a written reply and the mark important.
$order = static function (string $subject, ?string $kinds, string $reply = 'nein', string $priority = 'normal', int $mailbox = 0) use ($import, $result, $db, $own): int {
	$id = $import($mailbox ?: $own, $subject, [], 'Kunde <kunde@kunde.test>', 'Hiermit bestellen wir 10 Ventile.');
	$result($id, 'Bestellung', $priority, $reply);
	$db->update('mailai', ['replykind' => $kinds], ['mailmessageid = ?' => $id]);
	return $id;
};
$orders = ['category only' => [$order('Bestellung ohne Art', ''), 7], 'action' => [$order('Bestellung Handlung', 'handlung'), 4], 'earlier result' => [$order('Bestellung früher', null), 4],
	'confirmed day' => [$order('Bestellung Termin', ''), 4], 'ai day' => [$order('Bestellung KI-Tag', ''), 4], 'follow-up' => [$order('Bestellung Wiedervorlage', ''), 5],
	'decided internal' => [$order('Bestellung intern entschieden', ''), 4], 'decided reply' => [$order('Bestellung Antwort entschieden', ''), 3],
	'team taken' => [$order('Bestellung übernommen', '', 'nein', 'normal', $team), 4], 'team assigned' => [$order('Bestellung zugewiesen', '', 'nein', 'normal', $team), 4],
	'urgent' => [$order('Bestellung dringend', '', 'nein', 'dringend'), 2], 'call back' => [$order('Bestellung Rückruf', 'rueckruf', 'ja'), 3], 'written' => [$order('Bestellung Antwort', 'schriftlich', 'ja'), 3],
	'important' => [$order('Bestellung wichtig', ''), 4]];
$change(2901, $orders['confirmed day'][0], 'deadline', $day(5), 0);
$db->update('mailai', ['deadline' => 'bis Montag', 'duedate' => $day(4)], ['mailmessageid = ?' => $orders['ai day'][0]]);
$change(2901, $orders['follow-up'][0], 'followup', $day(3), 0);
$change(2901, $orders['decided internal'][0], 'need', 'internal', 0);
$change(2901, $orders['decided reply'][0], 'need', 'reply', 0);
$db->update('mailmessage', ['workstate' => 'progress', 'workuserid' => 2901, 'workby' => 2901], ['id = ?' => $orders['team taken'][0]]);
$db->update('mailmessage', ['workstate' => 'open', 'workuserid' => 2902, 'workby' => 2901], ['id = ?' => $orders['team assigned'][0]]);
$db->update('mailmessage', ['mark' => 'important'], ['id = ?' => $orders['important'][0]]);
$orderRows = $open(2901, $own) + $open(2901, $team);
$orderRanks = array_map(static fn(array $case) => (int)($orderRows[$case[0]]['openrank'] ?? 0), $orders);
check($orderRanks === array_map(static fn(array $case) => $case[1], $orders), 'A category alone is to check; an action, an earlier result and every protected reason keep a task: ' . json_encode($orderRanks));
check(!in_array($orders['category only'][0], array_map('intval', array_column($inbox(2901)->messages($own, 1, ['view' => 'tidy'], $berlin)['rows'], 'id')), true) && $db->fetchOne('SELECT mark FROM mailmessage WHERE id = ?', [$orders['category only'][0]]) === null,
	'To check, not a tidy-up suggestion, nothing marked');
// The open view and the start view count the actual open tasks (ranks 1 to 4) first, as many as the open view lists.
$ownRanks = $inbox(2901)->ranks($own, null, [], $berlin);
$listedTasks = count(array_filter($open(2901, $own), static fn(array $row) => in_array((int)$row['openrank'], Mail_Model_Inbox::TASK_RANKS, true)));
$startOwn = $inbox(2901)->start($own, null, Mail_Model_Inbox::filter([]), $berlin)['triage'];
check(Mail_Model_Inbox::tasks($ownRanks) === $listedTasks && $listedTasks > 0 && Mail_Model_Inbox::tasks($startOwn['ranks']) === $listedTasks && array_sum($ownRanks) > $listedTasks
	&& [$startOwn['information'], $startOwn['done']] === array_values($inbox(2901)->settled($own, null, Mail_Model_Inbox::filter([]), $berlin)) && $startOwn['done'] > 0,
	'The first number is that of the open tasks, as listed; waiting and those to check apart; done and information counted alike: ' . json_encode([$ownRanks, $listedTasks, $startOwn['information'], $startOwn['done']]));
$db->query("UPDATE mailmessage SET mark = 'done', workstate = IF(mailboxid = $team, 'done', workstate) WHERE clientid = 1 AND id IN (" . implode(',', array_map(static fn(array $case) => (int)$case[0], $orders)) . ')');
// Critical cases stand out among read messages as well.
$inbox(2901)->mark($overdue, true);
check($rank(2901, $overdue) === 1, 'A read overdue matter stays first');

// --- People decide; a later AI result changes nothing of it ---------------------------------------------------------
check($change(2901, $question, 'need', 'waiting', 0, 'customer') === 'follow_need' && $rank(2901, $question) === 5, 'Waiting for the customer');
$result($question, 'Angebotsanfrage', 'dringend', 'ja', 'heute', $day(0));
// The decision comes before an unconfirmed AI deadline (user decision 28.12.): the deadline stays a hint, a confirmed one
// or a follow-up makes the matter due.
$waitRow = $open(2901)[$question] ?? [];
check($rank(2901, $question) === 5 && ($waitRow['duedate'] ?? null) === $day(0) && (int)($waitRow['openai'] ?? 0) === 1 && $db->fetchOne('SELECT need FROM mailfollow WHERE mailmessageid = ?', [$question]) === 'waiting',
	'A new AI result keeps the decision; its unconfirmed deadline today stays a hint and does not make it due');
foreach (['reply' => 3, 'internal' => 4] as $need => $expected) {
	$change(2901, $question, 'need', $need, $revision($question));
	check($rank(2901, $question) === $expected, "Decided as $need: the unconfirmed AI deadline today does not make it due");
}
$change(2901, $question, 'need', 'waiting', $revision($question), 'customer');
$change(2901, $question, 'deadline', $day(0), $revision($question));
check($rank(2901, $question) === 1 && (int)$open(2901)[$question]['openai'] === 0, 'Confirmed by a person, the same deadline makes the waiting matter due');
$change(2901, $question, 'deadline', 'none', $revision($question));
$removed = $rank(2901, $question);
$change(2901, $question, 'deadline', 'auto', $revision($question));
check($removed === 5 && $rank(2901, $question) === 5, 'Removed by a person, or the AI deadline again: waiting, not due');
$result($question, 'Angebotsanfrage', 'dringend', 'ja');
check($rank(2901, $question) === 5, 'Urgent by the AI does not override waiting');
// The customer writes before the follow-up: the answer is listed and the matter moves up.
$early = $import($own, 'AW: Frage zu Pumpen', ['In-Reply-To: <' . $db->fetchOne('SELECT messageid FROM mailmessage WHERE id = ?', [$question]) . '>'], 'Kunde <kunde@kunde.test>', 'Noch eine Frage.', 0);
$rows = $open(2901, $own);
check((int)$rows[$question]['openrank'] === 3 && (int)$rows[$question]['answered'] === 1 && isset($rows[$early]), 'An answer before the follow-up: the matter needs a reply again, the answer is listed: '
	. json_encode([$rows[$question]['openrank'] ?? null, $rows[$question]['answered'] ?? null, isset($rows[$early]), $db->fetchRow('SELECT messageid, inreplyto, threadreferences, fromaddress FROM mailmessage WHERE id = ?', [$early]), $db->fetchOne('SELECT messageid FROM mailmessage WHERE id = ?', [$question])]));
check((int)$rows[$question]['answerid'] === $early, 'The open view offers that answer, the current mail of the customer');
// Answers by full references and by time, never by the order of import; branches stay apart.
$mid = static fn(int $id) => '<' . $db->fetchOne('SELECT messageid FROM mailmessage WHERE id = ?', [$id]) . '>';
$waitFor = static fn(int $id) => $change(2901, $id, 'need', 'waiting', $revision($id), 'customer');
// Imported before its question (a later sync of the INBOX), referring to it in References only: still its answer.
$first = $import($own, 'AW: Zeichnung', [], 'Kunde <kunde@kunde.test>', 'Hier die Zeichnung.', -1);
$drawing = $import($own, 'Zeichnung', [], 'Kunde <kunde@kunde.test>', 'Bitte um Zeichnung.', 3);
$db->update('mailmessage', ['threadreferences' => 'root@example.test ' . trim($mid($drawing), '<>')], ['id = ?' => $first]);
$waitFor($drawing);
$row = $open(2901, $own)[$drawing];
check($first < $drawing && (int)$row['answered'] === 1 && (int)$row['answerid'] === $first && (int)$row['openrank'] === 3, 'Reverse import order: the answer counts by its references and time');
// An answer that came before we decided to wait closes nothing; one after it does.
$price = $import($own, 'Preisfrage', [], 'Kunde <kunde@kunde.test>', 'Was kostet das?', 4);
$old = $import($own, 'AW: Preisfrage', ['In-Reply-To: ' . $mid($price)], 'Kunde <kunde@kunde.test>', 'Ergänzung.', 2);
// Stored a minute before the decision (the same second is unclear and counts, see below).
$db->update('mailmessage', ['created' => gmdate('Y-m-d H:i:s', time() - 60)], ['id = ?' => $old]);
$waitFor($price);
check((int)$open(2901, $own)[$price]['openrank'] === 5 && $open(2901, $own)[$price]['answerid'] === null, 'An answer older than the decision to wait does not count');
$newer = $import($own, 'AW: Preisfrage', ['In-Reply-To: ' . $mid($price)], 'Kunde <kunde@kunde.test>', 'Noch eine Frage.', -1);
check((int)$open(2901, $own)[$price]['answerid'] === $newer && (int)$open(2901, $own)[$price]['openrank'] === 3, 'A newer one does, and is offered');
// The same second over two connections, in both orders: an answer fetched late (sent an hour before) and the decision to
// wait stored within one second are unclear, so the answer counts and stays visible; stored a second before the decision
// it is older and closes nothing. The seconds are set, not waited for.
$late = Zend_Db::factory('Pdo_Mysql', $db->getConfig());
$fetchLate = static function (int $asked) use ($late, $mid, &$counter, $own): int {
	$counter++;
	$raw = "From: Kunde <kunde@kunde.test>\r\nTo: <x@follow.test>\r\nSubject: AW: Liefertermin\r\nMessage-ID: <follow-$counter@example.test>\r\nIn-Reply-To: " . $mid($asked)
		. "\r\nDate: " . gmdate('D, d M Y H:i:s +0000', time() - 3600) . "\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nJa, Freitag passt.\r\n";
	return (new Mail_Service_Import($late))->import(1, $own, $raw, ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 1, 'uid' => 7000 + $counter, 'arrival' => true, 'seen' => false])['id'];
};
foreach (['decision first' => true, 'answer first' => false, 'answer a second before' => null] as $label => $decisionFirst) {
	$asked = $import($own, "Liefertermin ($label)", [], 'Kunde <kunde@kunde.test>', 'Liefern Sie bis Freitag?', 3);
	if ($decisionFirst) { $waitFor($asked); $answer = $fetchLate($asked); }
	else { $answer = $fetchLate($asked); $waitFor($asked); }
	$second = gmdate('Y-m-d H:i:s');
	$late->update('mailmessage', ['created' => $decisionFirst === null ? gmdate('Y-m-d H:i:s', strtotime("$second UTC") - 1) : $second], ['id = ?' => $answer]);
	$db->update('mailfollowlog', ['created' => $second], ['id = ?' => (int)$db->fetchOne("SELECT MAX(id) FROM mailfollowlog WHERE mailmessageid = ? AND action = 'need'", [$asked])]);
	$row = $open(2901, $own)[$asked];
	check($decisionFirst === null ? $row['answerid'] === null && (int)$row['openrank'] === 5 : (int)$row['answerid'] === $answer && (int)$row['openrank'] === 3,
		"Same second, $label: " . ($decisionFirst === null ? 'an older answer closes nothing' : 'the answer counts and is offered') . ': ' . json_encode([$row['answerid'], $row['openrank']]));
	$db->update('mailmessage', ['mark' => 'done'], ['id IN (?)' => [$asked, $answer]]);
}
$late->closeConnection();
// The customer answers our answer only (In-Reply-To of our copy, no References): still the answer to the question.
$visit = $import($own, 'Besuchstermin', [], 'Kunde <kunde@kunde.test>', 'Wann kommen Sie?', 5);
$ours = $import($own, 'AW: Besuchstermin', ['In-Reply-To: ' . $mid($visit)], 'Termine <termine@follow.test>', 'Am Montag.', 4);
$waitFor($visit);
$reply = $import($own, 'AW: AW: Besuchstermin', ['In-Reply-To: ' . $mid($ours)], 'Kunde <kunde@kunde.test>', 'Passt.', -1);
check((int)$open(2901, $own)[$visit]['answerid'] === $reply, 'An answer to our answer counts');
// Another branch of the same conversation refers to the root only: not an answer to this question.
$root = $import($own, 'Projekt', [], 'Kunde <kunde@kunde.test>', 'Projektstart.', 6);
$branch = $import($own, 'AW: Projekt – Termin', ['In-Reply-To: ' . $mid($root), 'References: ' . $mid($root)], 'Kunde <kunde@kunde.test>', 'Termin?', 5);
$waitFor($branch);
$sibling = $import($own, 'AW: Projekt – Preis', ['In-Reply-To: ' . $mid($root), 'References: ' . $mid($root)], 'Kunde <kunde@kunde.test>', 'Preis?', -1);
check($open(2901, $own)[$branch]['answerid'] === null && (int)$open(2901, $own)[$branch]['openrank'] === 5, 'A message of another branch does not answer it');
foreach ([$first, $drawing, $price, $old, $newer, $visit, $ours, $reply, $root, $branch, $sibling] as $id) $db->update('mailmessage', ['mark' => 'done'], ['id = ?' => $id]);
check($change(2901, $advert, 'need', 'internal', 0) === 'follow_need' && $rank(2901, $advert) === 4, 'A person corrects advertising to internal work');
check($change(2901, $advert, 'need', 'internal', $revision($advert)) === 'follow_unchanged' && (int)$db->fetchOne('SELECT COUNT(*) FROM mailfollowlog WHERE mailmessageid = ?', [$advert]) === 1, 'The same choice again changes nothing');
check($change(2901, $advert, 'need', 'auto', $revision($advert)) === 'follow_need' && $rank(2901, $advert) === 0, 'Back to the hints');
// Deadlines: confirm, remove (the AI words no longer count), back to the AI.
check($change(2901, $vague, 'deadline', $day(3), 0) === 'follow_deadline' && $open(2901, $own)[$vague]['duedate'] === $day(3) && $rank(2901, $vague) === 4, 'A confirmed later day is work by its day, not urgent');
check($change(2901, $vague, 'deadline', $day(-2), $revision($vague)) === 'follow_deadline' && $rank(2901, $vague) === 1, 'A confirmed day in the past is overdue');
check($change(2901, $vague, 'deadline', 'none', $revision($vague)) === 'follow_deadline' && $rank(2901, $vague) === 0, 'Removed: the AI words count no more');
check($change(2901, $vague, 'deadline', 'auto', $revision($vague)) === 'follow_deadline' && $rank(2901, $vague) === 7, 'Back to the AI words: to check again');
// The AI deadline only while the mailbox's hints are shown; a confirmed one stays when they are off.
$aiDeadline = static fn() => $follow(2901)->state($inbox(2901)->message($vague))['ai'];
$shownBefore = $aiDeadline() !== null;
$db->update('mailbox', ['aimode' => 'off'], ['id = ?' => $own]);
$hidden = $aiDeadline() === null;
$change(2901, $vague, 'deadline', $day(4), $revision($vague));
$kept = $follow(2901)->state($inbox(2901)->message($vague))['matter']['deadline'] === $day(4) && $open(2901, $own)[$vague]['duedate'] === $day(4);
$db->update('mailbox', ['aimode' => 'manual'], ['id = ?' => $own]);
check($shownBefore && $hidden && $kept && $change(2901, $vague, 'deadline', 'auto', $revision($vague)) === 'follow_deadline', 'Hints off: no AI deadline shown, the confirmed day kept');
// Follow-ups: tomorrow, today, next week, the same day again, removed. Next week starts from today, which always lies
// before the Monday of next week (on a Sunday that Monday is tomorrow).
$later = $import($own, 'Rückruf vereinbart');
$result($later, 'Sonstiges');
check($change(2901, $later, 'followup', 'tomorrow', 0) === 'follow_followup' && $open(2901, $own)[$later]['followup'] === $day(1) && $rank(2901, $later) === 5, 'Follow-up tomorrow: waiting until then');
check($change(2901, $later, 'followup', $day(0), $revision($later)) === 'follow_followup' && $rank(2901, $later) === 1, 'Due today');
$monday = $today->modify('monday next week')->format('Y-m-d');
check($change(2901, $later, 'followup', 'week', $revision($later)) === 'follow_followup' && $open(2901, $own)[$later]['followup'] === $monday, 'Next week: its Monday');
$before = [$revision($later), count($follow(2901)->state($inbox(2901)->message($later))['log'])];
check($change(2901, $later, 'followup', 'week', $revision($later)) === 'follow_unchanged' && $open(2901, $own)[$later]['followup'] === $monday
	&& [$revision($later), count($follow(2901)->state($inbox(2901)->message($later))['log'])] === $before, 'The same day again: unchanged, no new revision or history entry');
check($change(2901, $later, 'followup', 'none', $revision($later)) === 'follow_followup' && $rank(2901, $later) === 0, 'Removed');
// Done is done: a follow-up does not reopen it; reopening shows it again.
$change(2901, $later, 'followup', $day(0), $revision($later));
$inbox(2901)->flag($later, 'done');
check($rank(2901, $later) === 0, 'Done ends the matter, also with a follow-up');
$inbox(2901)->flag($later, 'clear');
check($rank(2901, $later) === 1, 'Reopened: the follow-up counts again');
$inbox(2901)->flag($later, 'done');
// A follow-up after today is a decision about a day only the AI named that passed (a pickup without news, a period that
// ended on a result that asks something): waiting until its day, due again on it; removed, the AI day counts again.
$pickup = $import($own, 'Abholung vereinbart');
$result($pickup, 'Lieferung', 'normal', 'nein', 'am ' . $day(-1), $day(-1));
$code = $import($own, 'Rückruf innerhalb einer Stunde', [], 'Kunde <kunde@kunde.test>', 'Bitte um Rückruf.', 3);
$result($code, 'Anfrage', 'normal', 'ja', 'innerhalb von 30 Minuten');
check($rank(2901, $pickup) === 1 && (int)$open(2901, $own)[$pickup]['openpast'] === 1 && $rank(2901, $code) === 1, 'A passed AI day of a result that asks something is due');
check($change(2901, $pickup, 'followup', 'tomorrow', 0) === 'follow_followup' && $rank(2901, $pickup) === 5 && $change(2901, $code, 'followup', 'week', 0) === 'follow_followup' && $rank(2901, $code) === 5,
	'Follow-up after today on a passed AI day: waiting until then');
check((int)$open(2901, $own)[$pickup]['openpast'] === 0, 'Its status is no longer to check now: people decided when');
check(!in_array($pickup, array_column($inbox(2901)->first($own, null, [], $berlin), 'id'), true), 'Waiting, it leaves the first matters');
check($change(2901, $pickup, 'followup', $day(0), $revision($pickup)) === 'follow_followup' && $rank(2901, $pickup) === 1, 'On its day due again');
check($change(2901, $pickup, 'followup', 'none', $revision($pickup)) === 'follow_followup' && $rank(2901, $pickup) === 1 && $change(2901, $code, 'followup', 'none', $revision($code)) === 'follow_followup'
	&& $rank(2901, $code) === 1, 'Removed: the AI day counts again');
check($change(2901, $pickup, 'need', 'waiting', $revision($pickup), 'supplier') === 'follow_need' && $change(2901, $pickup, 'followup', 'tomorrow', $revision($pickup)) === 'follow_followup'
	&& $rank(2901, $pickup) === 5, 'Waiting decided by people stays waiting with a follow-up');
$inbox(2901)->flag($pickup, 'done');
$inbox(2901)->flag($code, 'done');

// --- Invalid values, rights, revisions --------------------------------------------------------------------------------
foreach ([['op', 'x'], ['need', 'waiting'], ['need', 'later'], ['deadline', '2026-02-30'], ['deadline', '18.12.2026'], ['followup', $day(-1)], ['followup', $day(800)], ['deadline', $day(-800)]] as [$op, $value]) {
	$error = fails(fn() => $change(2901, $later, $op, $value, $revision($later)));
	check(in_array($error, ['MAIL_NOT_FOUND/404', 'MAIL_FOLLOW_DATE/404'], true), "Refused: $op $value ($error)");
}
check(fails(fn() => $change(2901, $later, 'need', 'reply', $revision($later), 'customer')) === 'MAIL_NOT_FOUND/404', 'Only waiting names whom we wait for');
check(fails(fn() => $change(2901, $later, 'followup', 'tomorrow', 0, '', 'private')) === 'MAIL_DENIED/403', 'A personal mailbox has no private reminder apart from the matter');
$shared = $import($team, 'Reklamation Verdampfer');
$result($shared, 'Reklamation', 'dringend', 'ja');
check($change(2902, $shared, 'need', 'waiting', 0, 'supplier') === 'follow_need' && $rank(2902, $shared) === 5 && $rank(2901, $shared) === 5 && $rank(2903, $shared) === 5, 'The matter applies to all members');
check(fails(fn() => $change(2901, $shared, 'need', 'reply', 0)) === 'MAIL_FOLLOW_CONFLICT/409' && $db->fetchOne('SELECT need FROM mailfollow WHERE mailmessageid = ? AND userid = 0', [$shared]) === 'waiting',
	'An old page never overwrites a newer decision');
check(fails(fn() => $change(2903, $shared, 'need', 'reply', $revision($shared))) === 'MAIL_DENIED/403' && fails(fn() => $change(2903, $shared, 'followup', 'tomorrow', $revision($shared))) === 'MAIL_DENIED/403',
	'Readers do not change the matter');
check(fails(fn() => $change(2904, $shared, 'need', 'reply', 0)) === 'MAIL_DENIED/403' && fails(fn() => $inbox(2904, 2)->message($shared)) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $change(2905, $shared, 'need', 'reply', 0)) === 'MAIL_NOT_FOUND/404', 'Another tenant and an administrator without membership see nothing: ' . json_encode([fails(fn() => $change(2904, $shared, 'need', 'reply', 0)), fails(fn() => $inbox(2904, 2)->message($shared)), fails(fn() => $change(2905, $shared, 'need', 'reply', 0))]));
// A private reminder: any member, seen by nobody else.
check($change(2903, $shared, 'followup', $day(0), 0, '', 'private') === 'follow_followup' && $rank(2903, $shared) === 1 && $rank(2902, $shared) === 5
	&& $open(2903)[$shared]['privatefollowup'] === $day(0) && $open(2902)[$shared]['privatefollowup'] === null, 'A private reminder is due for its member only');
check($follow(2902)->state($inbox(2902)->message($shared))['private'] === null && $follow(2903)->state($inbox(2903)->message($shared))['private']['followup'] === $day(0), 'Nobody else reads it');
// Taking over, handing over and the history.
$work = static fn(int $user, string $op, ?int $target = null) => $inbox($user)->work($shared, $op, (int)$db->fetchOne('SELECT workrevision FROM mailmessage WHERE id = ?', [$shared]), $target);
$work(2902, 'take');
$work(2902, 'assign', 2901);
$history = $follow(2902)->state($inbox(2902)->message($shared))['log'];
$actions = array_map(fn($entry) => $entry['action'] . ':' . $entry['value'] . ':' . ($entry['targetname'] ?? ''), $history);
check($actions === ['assign:2901:Vorgang 2901', 'take::', 'need:waiting.supplier:'] && $history[0]['actorname'] === 'Vorgang 2902', 'History: hand-over with its name, take-over, decision; newest first: ' . json_encode($actions));
$readerLog = $follow(2903)->state($inbox(2903)->message($shared))['log'];
check(count($readerLog) === 4 && array_map('intval', array_column($readerLog, 'userid')) === [0, 0, 2903, 0], 'The private entry only in its member\'s history');
check($open(2901)[$shared]['workuserid'] == 2901 && (int)$open(2901)[$shared]['openrank'] === 5, 'The colleague who took over is shown; the matter still waits');
$stored = json_encode($db->fetchAll('SELECT * FROM mailfollowlog'));
check(!str_contains($stored, 'Reklamation') && !str_contains($stored, 'kunde'), 'The history holds codes, no content');

// --- Tidy-up protection ------------------------------------------------------------------------------------------------
$tidy = static fn() => array_map('intval', array_column($inbox(2901)->messages($own, 1, ['view' => 'tidy'], $berlin)['rows'], 'id'));
$delay = $import($own, 'Lieferverzögerung Ihrer Bestellung', ['List-Id: <versand.lieferant.test>'], 'Lieferant <news@lieferant.test>', 'Neuer Liefertermin, bitte bis morgen bestätigen.');
$result($delay, 'Lieferung', 'normal', 'nein', 'bis morgen', $day(1));
$pending = $import($own, 'Newsletter Januar', ['List-Id: <versand.lieferant.test>'], 'Lieferant <news@lieferant.test>');
$result($pending, '', 'normal', 'nein', '', null, 'queued');
$plainNews = $import($own, 'Newsletter Februar', ['List-Id: <versand.lieferant.test>'], 'Lieferant <news@lieferant.test>');
$decided = $import($own, 'Newsletter März', ['List-Id: <versand.lieferant.test>'], 'Lieferant <news@lieferant.test>');
$change(2901, $decided, 'followup', 'tomorrow', 0);
$listed = $tidy();
// Advertising whose deadline the AI had to leave out (not found in the text): in its group to check, never with "all" or
// its group (Mail_Model_Inbox::tidyDoubt()), until a person decides.
$omitted = $import($own, 'Nur heute: Aktion', ['List-Id: <versand.lieferant.test>'], 'Lieferant <news@lieferant.test>');
$result($omitted, 'Werbung', 'normal', 'nein', '', null, 'done', 'deadline');
$longSummary = $import($own, 'Newsletter April', ['List-Id: <versand.lieferant.test>'], 'Lieferant <news@lieferant.test>');
$result($longSummary, 'Werbung', 'normal', 'nein', '', null, 'done', 'summary');
$listed = $tidy();
$doubts = static fn() => array_filter(array_column($inbox(2901)->messages($own, 1, ['view' => 'tidy'], $berlin)['rows'], 'tidydoubt', 'id'));
check(in_array($plainNews, $listed, true) && !in_array($delay, $listed, true) && !in_array($pending, $listed, true) && !in_array($decided, $listed, true) && $rank(2901, $delay) === 4
	&& in_array($omitted, $listed, true) && $doubts() == [$plainNews => 'series', $omitted => 'omitted'] && in_array($longSummary, $listed, true) && $rank(2901, $omitted) === 0,
	'A delivery delay with a deadline in newsletter layout, a message whose check is on its way and one with a follow-up are never tidied, advertising whose deadline was left out is to check under "Aufräumen" only (C); a long summary left out keeps nothing: ' . json_encode($listed));
$change(2901, $omitted, 'deadline', 'none', 0);
check($rank(2901, $omitted) === 0 && in_array($omitted, $tidy(), true) && $doubts() == [$plainNews => 'series'], 'Clarified by a person (no deadline): no longer to check, clear; a removed deadline keeps nothing');

// --- A review only on an unfiltered list -------------------------------------------------------------------------------
check(!Mail_Model_Inbox::narrowed([]) && !Mail_Model_Inbox::narrowed(['view' => 'open', 'since' => true]) && Mail_Model_Inbox::narrowed(['q' => 'Pumpe']) && Mail_Model_Inbox::narrowed(['unread' => true])
	&& Mail_Model_Inbox::narrowed(['aiurgent' => true]) && Mail_Model_Inbox::narrowed(['work' => 'open']) && Mail_Model_Inbox::narrowed(['from' => '2026-12-01']), 'Narrowing filters are recognised');

// --- The worker stores the day of the deadline its result names -------------------------------------------------------
final class DeadlineProvider implements DEEC_Ai_Provider
{
	public function structured(string $instruction, string $content, array $schema, int $maxTokens): array
	{
		return ['status' => 'ok', 'data' => ['category' => 'Lieferung', 'priority' => 'normal', 'reply' => 'ja', 'reply_kind' => ['schriftlich'], 'summary' => 'Liefertermin bestätigen', 'next_step' => '', 'deadline' => 'bis morgen'], 'usage' => ['input' => 9, 'output' => 9]];
	}
	public function model(): string { return Mail_Service_Ai::MODEL; }
}
$db->query("UPDATE mailai SET state = 'discarded' WHERE state IN ('queued', 'waiting')");
$asked = $import($own, 'Liefertermin', [], 'Kunde <kunde@kunde.test>', 'Bitte bis morgen den Liefertermin bestätigen.', 30);
check($inbox(2901)->analyse($asked, false) === 'requested', 'Requested');
(new Mail_Service_AiWorker($db))->run(fn() => new DeadlineProvider());
$zone = new DateTimeZone((string)($db->fetchOne('SELECT timezone FROM config WHERE clientid = 1 LIMIT 1') ?: 'UTC'));
$expected = Mail_Service_Deadline::resolve('bis morgen', (string)$db->fetchOne('SELECT receivedutc FROM mailmessage WHERE id = ?', [$asked]), $zone);
$job = $db->fetchRow('SELECT state, deadline, duedate FROM mailai WHERE mailmessageid = ?', [$asked]);
check($job['state'] === 'done' && $job['deadline'] === 'bis morgen' && $job['duedate'] === $expected && $expected !== null, 'The worker stores the words and the day they name: ' . json_encode($job));

// --- The days of stored AI deadlines read again (Mail_Service_Maintenance, after Turkish was added) ---------------------
// Counted in a dry run, changed with apply and reported by ids and days, repeatable; no AI call; deadlines people confirmed
// or removed stay with their AI day; only the tenant named.
$aiDay = static fn(int $id) => $db->fetchOne('SELECT duedate FROM mailai WHERE mailmessageid = ?', [$id]);
$maintenance = new Mail_Service_Maintenance($db, 1);
$before = $maintenance->deadlines(false);
// "By <weekday>" in Turkish for the next working day after the day a message came in ("cumaya kadar" a day after Thursday,
// "pazartesiye kadar" after Friday): never its own weekday, which names no day (Mail_Service_Deadline::resolve()).
$byWeekday = static function (string $receivedUtc) use ($zone): string {
	$day = (new DateTimeImmutable($receivedUtc, new DateTimeZone('UTC')))->setTimezone($zone)->modify('+1 day');
	while ((int)$day->format('N') > 5) $day = $day->modify('+1 day');
	return ['pazartesiye', 'salıya', 'çarşambaya', 'perşembeye', 'cumaya'][(int)$day->format('N') - 1] . ' kadar';
};
$receivedOf = static fn(int $id): string => (string)$db->fetchOne('SELECT receivedutc FROM mailmessage WHERE id = ?', [$id]);
$named = array_map(static fn(int $days) => Mail_Service_Deadline::resolve($byWeekday($at = gmdate('Y-m-d H:i:s', strtotime("2027-01-04 08:00:00 UTC +$days days"))), $at, $zone), range(0, 6));
check(!in_array(null, $named, true), 'The Turkish words of a day name one whatever day of the week the message came in: ' . json_encode($named));
// A message asking for a confirmation by a weekday, three hours ago, and the words the AI took from it.
$askedBy = static function (string $subject) use ($import, $own, $byWeekday, $receivedOf): array {
	$id = $import($own, $subject, [], 'Müşteri <musteri@kunde.test>', 'Teslim tarihini ' . $byWeekday(gmdate('Y-m-d H:i:s', time() - 3 * 3600)) . ' onaylar mısınız?', 3);
	return [$id, $byWeekday($receivedOf($id))];
};
[[$stale, $words], [$confirmedDay], [$removedDay]] = array_map(static fn(int $n) => $askedBy("Teslim tarihi $n"), [1, 2, 3]);
// As the reader before Turkish stored them: the words, no day.
foreach ([$stale, $confirmedDay, $removedDay] as $id) $result($id, 'Lieferung', 'normal', 'ja', $byWeekday($receivedOf($id)));
check($change(2901, $confirmedDay, 'deadline', $day(3), 0) === 'follow_deadline' && $change(2901, $removedDay, 'deadline', 'none', 0) === 'follow_deadline', 'Deadlines decided by people');
$friday = Mail_Service_Deadline::resolve($words, $receivedOf($stale), $zone);
$calls = $db->fetchOne('SELECT SUM(calls) FROM mailaiusage');
$dry = $maintenance->deadlines(false);
check($friday !== null && $dry['changes'] === $before['changes'] + 1 && $dry['confirmed'] === $before['confirmed'] + 2 && !isset($dry['changed']) && $aiDay($stale) === null,
	'A dry run counts the stale day and the decided ones, and changes nothing: ' . json_encode($dry));
$foreign = (new Mail_Service_Maintenance($db, 2))->deadlines(true);
check($foreign['checked'] === 0 && $foreign['changed'] === [] && $aiDay($stale) === null, 'Another tenant: nothing of this one is read or changed');
$applied = $maintenance->deadlines(true);
$mine = array_values(array_filter($applied['changed'], static fn(array $change) => in_array($change['message'], [$stale, $confirmedDay, $removedDay], true)));
check($applied['changes'] === $dry['changes'] && $mine === [['id' => (int)$db->fetchOne('SELECT id FROM mailai WHERE mailmessageid = ?', [$stale]), 'message' => $stale, 'from' => null, 'to' => $friday]]
	&& $aiDay($stale) === $friday && $aiDay($confirmedDay) === null && $aiDay($removedDay) === null && $open(2901, $own)[$confirmedDay]['duedate'] === $day(3),
	'Applied: the stale day is set and reported; decided deadlines stay: ' . json_encode($mine));
$again = $maintenance->deadlines(true);
check($again['changes'] === 0 && $again['changed'] === [] && $db->fetchOne('SELECT SUM(calls) FROM mailaiusage') === $calls, 'A second run changes nothing; no AI call');
// People decide between the dry run and the run with apply: the run reads again and changes only what is still the AI's.
$jobOf = static fn(int $id) => (int)$db->fetchOne('SELECT id FROM mailai WHERE mailmessageid = ?', [$id]);
$staleCase = static function (string $name) use ($askedBy, $result): int {
	[$id, $words] = $askedBy($name);
	$result($id, 'Lieferung', 'normal', 'ja', $words);
	return $id;
};
[$kept, $confirmedLater, $removedLater] = array_map($staleCase, ['Sipariş 1', 'Sipariş 2', 'Sipariş 3']);
$dry = $maintenance->deadlines(false);
check($dry['changes'] === 3 && $dry['kept'] === 0, 'The dry run counts three stale days: ' . json_encode($dry));
check($change(2901, $confirmedLater, 'deadline', $day(4), 0) === 'follow_deadline' && $change(2901, $removedLater, 'deadline', 'none', 0) === 'follow_deadline', 'Decided after the dry run');
$applied = $maintenance->deadlines(true);
check($applied['changes'] === 1 && $applied['kept'] === 0 && $applied['confirmed'] === $dry['confirmed'] + 2 && array_column($applied['changed'], 'message') === [$kept]
	&& $aiDay($kept) !== null && $aiDay($confirmedLater) === null && $aiDay($removedLater) === null && $open(2901, $own)[$confirmedLater]['duedate'] === $day(4),
	'Apply reads again: only the day still the AI\'s is changed, the two decided meanwhile stay and are counted as confirmed: ' . json_encode($applied));
// And while the run writes: right before its first write a person confirms one deadline, removes another, and the worker
// checks a third again (same words, new result). The run's condition finds each changed row, leaves it as it is and lists it.
[$first, $confirmedNow, $removedNow, $recheckedNow] = array_map($staleCase, ['Sipariş 4', 'Sipariş 5', 'Sipariş 6', 'Sipariş 7']);
$concurrent = new class($db->getConfig()) extends Zend_Db_Adapter_Pdo_Mysql {
	public ?Closure $before = null;
	public function query($sql, $bind = [])
	{
		if ($this->before && str_starts_with((string)$sql, 'UPDATE mailai')) { $before = $this->before; $this->before = null; $before(); }
		return parent::query($sql, $bind);
	}
};
$concurrent->before = static function () use ($change, $db, $day, $confirmedNow, $removedNow, $recheckedNow): void {
	$change(2901, $confirmedNow, 'deadline', $day(5), 0);
	$change(2901, $removedNow, 'deadline', 'none', 0);
	$db->query('UPDATE mailai SET checked = checked + INTERVAL 1 MINUTE WHERE mailmessageid = ?', [$recheckedNow]);
};
$during = (new Mail_Service_Maintenance($concurrent, 1))->deadlines(true);
$concurrent->closeConnection();
check($concurrent->before === null && $during['changes'] === 1 && array_column($during['changed'], 'message') === [$first] && $during['kept'] === 3
	&& $during['left'] === array_map(static fn(int $id) => ['id' => $jobOf($id), 'message' => $id], [$confirmedNow, $removedNow, $recheckedNow])
	&& $aiDay($first) !== null && $aiDay($confirmedNow) === null && $aiDay($removedNow) === null && $aiDay($recheckedNow) === null && $open(2901, $own)[$confirmedNow]['duedate'] === $day(5),
	'Changed while the run writes: confirmed, removed and checked again are never overwritten but listed as kept: ' . json_encode($during));
$after = $maintenance->deadlines(true);
check($after['changes'] === 1 && array_column($after['changed'], 'message') === [$recheckedNow] && $after['kept'] === 0, 'The next run takes the result checked again; decided ones stay: ' . json_encode($after));
// The operator command: only with a task and an existing tenant; counts without --apply; no message words in its output.
$cli = static function (array $arguments): array {
	$root = (string)getenv('DEWAWI_MAIL_TEST');
	$process = proc_open(array_merge(['php', $root . '/application/cli/mail-maintenance.php'], $arguments), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, ['PATH' => getenv('PATH')]);
	$out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]);
	return [proc_close($process), json_decode($out, true), $out . $err];
};
[$code, , $output] = $cli(['--task=deadlines']);
check($code === 1 && str_contains($output, '(arguments)') && $cli(['--task=deadlines', '--client=987654'])[0] === 1 && $cli(['--task=other', '--client=1'])[0] === 1, 'Refused without tenant, for an unknown one and an unknown task: ' . $output);
[$code, $json, $output] = $cli(['--task=deadlines', '--client=1']);
check($code === 0 && $json['status'] === 'ok' && $json['client'] === 1 && $json['apply'] === false && $json['changes'] === 0 && $json['kept'] === 0 && !isset($json['changed']) && !isset($json['left']) && !str_contains($output, 'cumaya'),
	'The command counts only, without message words: ' . $output);
// The tenant's time zone decides the day: a message received at 23:30 UTC is already the next day in Berlin, so "yarın"
// (tomorrow) names the day after that. A result not checked yet (queued, failed) is neither counted nor changed. The
// command writes only with --apply and reports what it changed by ids and days.
$zoneBefore = $db->fetchRow('SELECT clientid, timezone FROM config WHERE clientid = 1 LIMIT 1');
$zoneBefore ? $db->update('config', ['timezone' => 'Europe/Berlin'], ['clientid = ?' => 1]) : $db->insert('config', ['clientid' => 1, 'timezone' => 'Europe/Berlin']);
// Earlier results whose day differs in that zone are settled first, so the command counts the new case alone.
$maintenance->deadlines(true);
$late = $import($own, 'Teslim saati', [], 'Müşteri <musteri@kunde.test>', 'Yarın teslim edebilir misiniz?', 3);
$db->update('mailmessage', ['receivedutc' => '2026-12-10 23:30:00'], ['id = ?' => $late]);
$result($late, 'Lieferung', 'normal', 'ja', 'yarın');
$unchecked = $import($own, 'Teslim günü', [], 'Müşteri <musteri@kunde.test>', 'Yarın teslim edebilir misiniz?', 3);
$result($unchecked, 'Lieferung', 'normal', 'ja', '', null, 'failed');
$db->update('mailai', ['deadline' => 'yarın'], ['mailmessageid = ?' => $unchecked]);
[$code, $json, $output] = $cli(['--task=deadlines', '--client=1']);
check($code === 0 && $json['apply'] === false && $json['changes'] === 1 && $aiDay($late) === null && $aiDay($unchecked) === null,
	'Without --apply the command counts the stale day of the late message only and writes nothing: ' . $output);
[$code, $json, $output] = $cli(['--task=deadlines', '--client=1', '--apply']);
$lateJob = (int)$db->fetchOne('SELECT id FROM mailai WHERE mailmessageid = ?', [$late]);
check($code === 0 && $json['apply'] === true && $json['changes'] === 1 && $json['changed'] === [['id' => $lateJob, 'message' => $late, 'from' => null, 'to' => '2026-12-12']] && $json['left'] === []
	&& $aiDay($late) === '2026-12-12' && $aiDay($unchecked) === null && !str_contains($output, 'teslim') && !str_contains($output, 'Yarın'),
	'With --apply the command writes the day in the tenant\'s time zone (received 11.12. in Berlin, tomorrow is the 12th), reports it without words and leaves the unchecked result: ' . $output);
check($cli(['--task=deadlines', '--client=1', '--apply'])[1]['changes'] === 0, 'Run again with --apply: nothing left to change');
$zoneBefore ? $db->update('config', ['timezone' => $zoneBefore['timezone']], ['clientid = ?' => 1]) : $db->delete('config', ['clientid = ?' => 1]);
// --- A period of the AI's deadline that ended (VM-191) -------------------------------------------------------------------
// A sign-in link valid for ten minutes that the AI read as urgent with a reply asked for, two hours later: to check with
// the hint that another person may have asked for it, neither due nor urgent, and held back when tidying up (automatic
// mail: a validity even with a reply asked for); a call back asked for within two hours, three hours later: due on the day
// the two hours ended (the day of the message plus the period); within 24 hours: still urgent. A person's mark or
// confirmed day decides as before. Nothing is removed or done.
$received = static fn(int $id) => (string)$db->fetchOne('SELECT receivedutc FROM mailmessage WHERE id = ?', [$id]);
$ended = static fn(int $id, int $minutes) => (new DateTimeImmutable($received($id), $utc))->modify("+$minutes minutes")->setTimezone($berlin)->format('Y-m-d');
$link = $import($own, 'Ihr Anmeldelink', ['Auto-Submitted: auto-generated'], 'Dienst <noreply@dienst.test>', 'Ihr Anmeldelink ist heute nur 10 Minuten gültig.');
$result($link, 'Sonstiges', 'dringend', 'ja', 'heute nur 10 Minuten', Mail_Service_Deadline::resolve('heute nur 10 Minuten', $received($link), $berlin));
$callback = $import($own, 'Rückruf', [], 'Kunde <kunde@kunde.test>', 'Bitte innerhalb von 2 Stunden zurückrufen.', 3);
$result($callback, 'Sonstiges', 'dringend', 'ja', 'innerhalb von 2 Stunden');
$running = $import($own, 'Rückruf morgen', [], 'Kunde <kunde@kunde.test>', 'Bitte innerhalb von 24 Stunden zurückrufen.');
$result($running, 'Sonstiges', 'dringend', 'ja', 'innerhalb von 24 Stunden');
$marked = $import($own, 'Code', [], 'Kunde <kunde@kunde.test>', 'Der Code gilt 15 Min.', 3);
$result($marked, 'Sonstiges', 'dringend', 'nein', '15 Min.');
$db->update('mailmessage', ['mark' => 'important'], ['id = ?' => $marked]);
// --- A deadline that ended: an obligation when the result asks something, else to check -------------------------------
// One rule (asks()): a reply, a kind of response, or before instruction version 5 an action category. A real deadline a
// customer, an invoice or a promise named stays due when it has passed, also when it had passed before the message came
// (a reminder, "fällig seit"); the end of a code, a link or an offer on a result that asks nothing is to check, never due
// or urgent; an advert stays out. The day the words name, read as the AI worker reads it (Mail_Service_Deadline).
$date = static fn(int $days, string $format = 'd.m.Y') => $today->modify(($days >= 0 ? '+' : '') . $days . ' days')->format($format);
$ai = static function (int $id, string $category, string $reply, string $words, ?string $kinds = null) use ($result, $received, $berlin, $db): int {
	$result($id, $category, 'normal', $reply, $words, Mail_Service_Deadline::resolve($words, $received($id), $berlin));
	if ($kinds !== null) $db->update('mailai', ['replykind' => $kinds], ['mailmessageid = ?' => $id]);
	return $id;
};
$codeEnd = $ai($import($own, 'Ihr Code', [], 'Dienst <service@dienst.test>', 'Der Code gilt 10 Minuten.', 3), 'Sonstiges', 'nein', 'innerhalb von 10 Minuten');
$validUntil = $ai($import($own, 'Ihr Zugang', ['Auto-Submitted: auto-generated'], 'Dienst <noreply@dienst.test>', 'Der Link ist gültig bis gestern.'), 'Sonstiges', 'nein', 'gültig bis ' . $date(-1));
$offerEnd = $ai($import($own, 'Nur bis gestern', [], 'Shop <news@shop.test>', 'Angebot gültig bis gestern.'), 'Werbung', 'nein', 'Angebot gültig bis ' . $date(-1));
$customerDay = $ai($import($own, 'Angebot', [], 'Kunde <kunde@kunde.test>', 'Bitte Angebot bis gestern.'), 'Angebotsanfrage', 'ja', 'bis ' . $date(-1, 'j.n.'));
$customerHours = $ai($import($own, 'Rückruf Service', [], 'Kunde <kunde@kunde.test>', 'Bitte innerhalb von 24 Stunden zurückrufen.', 30), 'Service', 'ja', 'innerhalb von 24 Stunden', 'rueckruf');
$promised = $ai($import($own, 'Lieferung', [], 'Kunde <kunde@kunde.test>', 'Die Lieferung war zugesagt.'), 'Lieferung', 'ja', 'Lieferung zugesagt bis ' . $date(-3));
$invoice = $ai($import($own, 'Rechnung', [], 'Lieferant <buchhaltung@lieferant.test>', 'Zahlbar bis gestern.'), 'Buchhaltung', 'nein', 'zahlbar bis ' . $date(-1), 'handlung');
$dueSince = $ai($import($own, 'Mahnung', [], 'Lieferant <buchhaltung@lieferant.test>', 'Der Betrag ist fällig seit Tagen.'), 'Buchhaltung', 'nein', 'fällig seit ' . $date(-5), 'handlung');
// Since version 5 the kinds decide: no kind and no reply asks nothing, also in an action category.
$noKinds = $ai($import($own, 'Bestellbestätigung', [], 'Shop <bestellung@shop.test>', 'Rückgabe bis gestern.'), 'Bestellung', 'nein', 'Rückgabe bis ' . $date(-1), '');
$older = $ai($import($own, 'Anfrage alt', [], 'Kunde <kunde@kunde.test>', 'Bitte bis gestern.'), 'Angebotsanfrage', 'nein', 'bis ' . $date(-1));
// The rank, the access hint and the day of a message as the open list shows them now (read again after each decision).
$states = static fn(array $rows) => static fn(int $id) => [(int)($rows[$id]['openrank'] ?? 0), (int)($rows[$id]['aiexpired'] ?? 0), $rows[$id]['duedate'] ?? null];
$state = $states($rows = $open(2901, $own));
check($db->fetchOne('SELECT duedate FROM mailai WHERE mailmessageid = ?', [$link]) !== null && $state($link) === [7, 2, null] && $state($callback) === [1, 0, $ended($callback, 120)] && $state($running) === [2, 0, null]
	&& $state($marked) === [4, 1, null], 'A period that ended is to check, with the access hint for a sign-in link, unless the result asks something: then due on the day it ended; one still running stays urgent; a mark decides: ' . json_encode(array_map($state, [$link, $callback, $running, $marked])));
check($state($codeEnd)[0] === 7 && $state($codeEnd)[1] > 0 && $state($codeEnd)[2] === null && $state($validUntil)[0] === 7 && $state($validUntil)[1] > 0 && $state($validUntil)[2] === null && $state($offerEnd) === [0, 0, null] && $state($noKinds)[0] === 7 && $state($noKinds)[2] === null,
	'The end of a code, a link or a return period on a result that asks nothing is to check without a day; an advert stays out: ' . json_encode(array_map($state, [$codeEnd, $validUntil, $offerEnd, $noKinds])));
check($state($customerDay) === [1, 0, $date(-1, 'Y-m-d')] && $state($customerHours) === [1, 0, $ended($customerHours, 1440)] && $state($promised) === [1, 0, $date(-3, 'Y-m-d')]
	&& $state($invoice) === [1, 0, $date(-1, 'Y-m-d')] && $state($dueSince) === [1, 0, $date(-5, 'Y-m-d')] && $state($older) === [1, 0, $date(-1, 'Y-m-d')],
	'A customer deadline, a call back period, a promised day, an invoice and a day overdue before the message stay due on their day: ' . json_encode(array_map($state, [$customerDay, $customerHours, $promised, $invoice, $dueSince, $older])));
// What people decided wins as before: a confirmed day over an ended validity, a removed deadline over a customer's, waiting over an invoice.
check($change(2901, $validUntil, 'deadline', $day(2), 0) === 'follow_deadline' && $change(2901, $customerDay, 'deadline', 'none', 0) === 'follow_deadline'
	&& $change(2901, $invoice, 'need', 'waiting', 0, 'supplier') === 'follow_need', 'People decide');
$state = $states($open(2901, $own));
check($state($validUntil) === [4, 0, $day(2)] && $state($customerDay) === [3, 0, null] && $state($invoice) === [5, 0, $date(-1, 'Y-m-d')],
	'A confirmed day, a removed deadline and waiting decide over the AI deadline that ended: ' . json_encode(array_map($state, [$validUntil, $customerDay, $invoice])));
$rows = $open(2901, $own);
// Each rank of the overview lists exactly the messages of that rank and as many as its number, also those whose rank a
// pattern decides (expired()): a ? in a pattern of rank() must never be taken for a placeholder.
$ranked = array_map(static fn(array $row) => (int)$row['openrank'], $rows);
$chips = $inbox(2901)->ranks($own, null, [], $berlin);
$sorted = static function (array $ids): array { sort($ids); return $ids; };
foreach (Mail_Model_Inbox::OPEN_RANKS as $number => $key) check(($listed = $sorted(array_keys($open(2901, $own, ['rank' => $key])))) === $sorted(array_keys($ranked, $number, true)) && count($listed) === ($chips[$number] ?? 0),
	"The filter $key lists the messages of rank $number, as many as its number: " . json_encode([$listed, $chips]));
check(!in_array($link, $tidy(), true) && count($db->fetchCol('SELECT id FROM mailmessage WHERE id IN (' . (int)$link . ', ' . (int)$callback . ') AND mark IS NULL AND workstate IS NULL AND serverremoved IS NULL')) === 2,
	'Held back when tidying up; nothing removed or done');
// The reasons to check go through sprintf with the deadline words and the mail day: no other % in them.
foreach (['de_DE', 'en_US'] as $language) foreach (require BASE_PATH . "/languages/$language/mail/common.php" as $key => $text) if (str_starts_with($key, 'MAIL_OPEN_CHECK_'))
	check(!str_contains(preg_replace('/%s/', '', $text, 2), '%'), "$language $key has no other %");
check($change(2901, $callback, 'deadline', $day(0), 0) === 'follow_deadline' && $rank(2901, $callback) === 1 && (int)$open(2901, $own)[$callback]['aiexpired'] === 0, 'A day a person confirmed counts as before');
// --- The day a period ended, by the offset of the zone at that time (VM-209) -------------------------------------------
// Not today's offset: a call back period that ended at 22:30 UTC on a summer night ended at 0:30 in Berlin, the next day.
$summer = $ai($import($own, 'Rückruf Sommer', [], 'Kunde <kunde@kunde.test>', 'Bitte innerhalb von 2 Stunden zurückrufen.'), 'Service', 'ja', 'innerhalb von 2 Stunden', 'rueckruf');
$db->update('mailmessage', ['receivedutc' => '2026-07-15 20:30:00'], ['id = ?' => $summer]);
check($states($open(2901, $own))($summer) === [1, 0, '2026-07-16'] && $ended($summer, 120) === '2026-07-16', 'A period that ended at 0:30 summer time is due on that day: ' . json_encode($states($open(2901, $own))($summer)));
// Within an hour of midnight on both sides of the changes of 2027 (28.3., 31.10.), the second before and at each change,
// and every quarter of an hour around the changes of 2026 and 2027 here, in Sydney and in Santiago (whose clocks change
// at midnight), as PHP reads the same times; UTC has none.
$localDay = Closure::bind(static fn(DateTimeZone $zone, string $time): string => self::day($zone, $time), null, Mail_Model_Inbox::class);
$named = ['2027-03-27 22:30:00' => '2027-03-27', '2027-03-27 23:30:00' => '2027-03-28', '2027-03-28 21:30:00' => '2027-03-28', '2027-03-28 22:30:00' => '2027-03-29',
	'2027-10-30 21:30:00' => '2027-10-30', '2027-10-30 22:30:00' => '2027-10-31', '2027-10-31 22:30:00' => '2027-10-31', '2027-10-31 23:30:00' => '2027-11-01'];
$times = ['Europe/Berlin' => array_keys($named), 'Australia/Sydney' => [], 'America/Santiago' => [], 'UTC' => ['2027-03-28 00:30:00', '2027-10-31 23:30:00']];
foreach (['Europe/Berlin', 'Australia/Sydney', 'America/Santiago'] as $name) foreach ((new DateTimeZone($name))->getTransitions(strtotime('2026-01-01 UTC'), strtotime('2028-01-01 UTC')) as $index => $change) {
	if ($index === 0) continue;
	array_push($times[$name], gmdate('Y-m-d H:i:s', $change['ts'] - 1), gmdate('Y-m-d H:i:s', $change['ts']));
	for ($minutes = -26 * 60; $minutes <= 26 * 60; $minutes += 15) $times[$name][] = gmdate('Y-m-d H:i:s', $change['ts'] + $minutes * 60);
}
$wrong = $read = [];
foreach ($times as $name => $list) {
	$zone = new DateTimeZone($name);
	$read[$name] = $db->fetchPairs('SELECT t.at, ' . $localDay($zone, 't.at') . ' FROM (' . implode(' UNION ALL ', array_map(static fn(string $time) => 'SELECT CAST(' . $db->quote($time) . ' AS DATETIME) AS at', $list)) . ') t');
	foreach ($list as $time) if (($read[$name][$time] ?? null) !== ($day = (new DateTimeImmutable($time, $utc))->setTimezone($zone)->format('Y-m-d'))) $wrong[] = [$name, $time, $read[$name][$time] ?? null, $day];
}
check(!$wrong && count($times, COUNT_RECURSIVE) > 2000, 'The day of a time in the zone at that time, as PHP reads it: ' . json_encode(array_slice($wrong, 0, 5)));
$berlinRead = array_intersect_key($read['Europe/Berlin'], $named);
ksort($berlinRead);
ksort($named);
check($berlinRead === $named, 'Within an hour of midnight across both changes of 2027 the day of the time it ended: ' . json_encode($berlinRead));
echo "PASS: $checks open matter and follow-up checks\n";
