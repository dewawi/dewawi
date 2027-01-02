<?php

// Inbox triage (E4.2): "Was ist offen?" ranks what needs work (urgent, a deadline named, a reply or work needed, to
// check), "Aufräumen" groups mass mail by declared features and stored AI results, "Seit meiner letzten Durchsicht" moves
// only when a user finishes a review, and marks correct both. The example of the order after a trip: the same supplier
// sends 22 newsletters and a changed delivery confirmation; only the newsletters are suggested together, while a request
// read before the trip, an urgent fault report and an unclear message with an attachment stay findable. Rights (owner,
// editor, reader, other tenant, administrator, tenant switch, revocation), the backfill of existing messages, no AI call
// from opening or filtering, the daily limits 50 and 500, and the cost of the queries on a larger stock. Aufräumen keeps the
// candidates to check in their groups with their reason, the start view shows each message once, and "Behalten" takes one
// out of tidying up for good or until undone. Results: JSON
// on stdout (how many messages a user has to look at in each view), then PASS. Nothing reaches a network.
require __DIR__ . '/bootstrap.php';

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
function fails(callable $run): string { try { $run(); return 'none'; } catch (Throwable $e) { return $e->getMessage() . '/' . $e->getCode(); } }

final class CountingProvider implements DEEC_Ai_Provider
{
	public static int $calls = 0;
	public function structured(string $instruction, string $content, array $schema, int $maxTokens): array
	{
		self::$calls++;
		return ['status' => 'ok', 'data' => ['category' => 'Sonstiges', 'priority' => 'normal', 'reply' => 'nein', 'reply_kind' => [], 'summary' => 'Test', 'next_step' => '', 'deadline' => ''], 'usage' => ['input' => 10, 'output' => 5]];
	}
	public function model(): string { return Mail_Service_Ai::MODEL; }
}

$db = Mail_Model_Database::adapter();
$now = gmdate('Y-m-d H:i:s');
$utc = new DateTimeZone('UTC');
$ini = BASE_PATH . '/configs/mail.ini';
$original = file_get_contents($ini);
$settings = static function (string $ai) use ($ini, $original): void { file_put_contents($ini, preg_replace('/^\[ai\].*\z/ms', '', $original) . $ai); Mail_Service_Ai::reset(); };
$access = $db->fetchAll('SELECT * FROM mailaiaccess');
$grant = static function (int $daily) use ($db): void {
	$sealed = DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'test-triage-' . bin2hex(random_bytes(12)));
	$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), 0)'
		. ' ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = VALUES(dailylimit), credential = COALESCE(credential, VALUES(credential))', [$daily, $sealed]);
	Mail_Service_Ai::reset();
};
foreach (['mailai', 'mailaibulk', 'mailaiusage'] as $table) $db->query("DELETE FROM $table");
$settings("[ai]\ncalls_per_run = 50\n");
$grant(500);

// --- Header features of mass mail -----------------------------------------------------------------------------------
$head = static fn(string $headers) => "From: a@b.test\r\nSubject: x\r\n" . $headers . "\r\nbody\r\nList-Id: <not.a.header>\r\n";
$list = hash('sha256', 'list:news.lieferant.test');
foreach ([
	["List-Id: Kälte News <News.Lieferant.Test>\r\nList-Unsubscribe: <mailto:u@l.test>\r\n", 'list', $list],
	["List-Id: news.lieferant.test\r\n", 'list', $list],
	["Precedence: bulk\r\n", 'list', null], ["Precedence: Junk\r\n", 'list', null], ["Precedence: first-class\r\n", '', null],
	["Auto-Submitted: auto-generated\r\nList-Id: <x.test>\r\n", 'list', hash('sha256', 'list:x.test')], ["Auto-Submitted: auto-replied\r\n", 'auto', null], ["Auto-Submitted: no\r\n", '', null],
	["X-Autoreply: yes\r\n", 'auto', null], ["X-Spam-Flag: YES\r\nList-Id: <x.test>\r\n", 'spam', null], ["X-Spam-Status: Yes, score=9.1\r\n", 'spam', null],
	["X-Spam-Status: No, score=0.1\r\n", '', null], ["List-Unsubscribe: <https://l.test/u>\r\n", 'unsub', null], ['', '', null],
] as [$headers, $kind, $key]) {
	$found = DEEC_Mail_Parser::bulk($head($headers));
	check($found === ['kind' => $kind, 'key' => $key] && DEEC_Mail_Parser::parse($head($headers))['bulk'] === $found, 'Mass mail features: ' . json_encode([$headers, $found]));
}
check(DEEC_Mail_Parser::bulk("From: a@b.test\r\n" . str_repeat("X-Pad: " . str_repeat('a', 900) . "\r\n", 400) . "List-Id: <late.test>\r\n\r\n")['kind'] === '', 'A head beyond the header limit is not read further');

// --- Accounts, mailboxes, messages ----------------------------------------------------------------------------------
// 2101 owns the personal mailbox "Reise" and edits the shared "Service"; 2102 edits and 2103 reads "Service"; 2104 belongs
// to tenant 2; 2105 administrates tenant 1 without membership; 2106 owns another personal mailbox.
foreach ([2101 => [1, 0], 2102 => [1, 0], 2103 => [1, 0], 2104 => [2, 0], 2105 => [1, 1], 2106 => [1, 0]] as $id => [$client, $admin]) {
	$db->insert('user', ['id' => $id, 'name' => 'Triage ' . $id, 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => 0]);
}
$box = static function (string $name, string $type, ?int $owner, array $members) use ($db, $now): int {
	$db->insert('mailbox', ['clientid' => 1, 'name' => $name, 'address' => strtolower($name) . '@triage.test', 'type' => $type, 'owneruserid' => $owner, 'aimode' => 'manual', 'imaphost' => $type === 'personal' ? 'mail.test' : null,
		'imapport' => $type === 'personal' ? 993 : null, 'imapsecurity' => $type === 'personal' ? 'tls' : null, 'imapuser' => $type === 'personal' ? 'x' : null, 'created' => $now]);
	$id = (int)$db->lastInsertId();
	foreach ($members as $user => $canWork) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $id, 'userid' => $user, 'canwork' => $canWork, 'created' => $now]);
	// The owner's own release of AI hints (Mail_Service_Ai::released()).
	if ($owner) $db->insert('mailboxlog', ['clientid' => 1, 'mailboxid' => $id, 'action' => 'ai_manual', 'actor' => $owner, 'created' => $now]);
	return $id;
};
$trip = $box('Reise', 'personal', 2101, [2101 => 0]);
$team = $box('Service', 'shared', null, [2101 => 1, 2102 => 1, 2103 => 0]);
$other = $box('Andere', 'personal', 2106, [2106 => 0]);
$counter = 0;
$raw = static function (string $from, string $subject, string $date, array $headers = [], string $body = 'Text', bool $attachment = false) use (&$counter): string {
	$counter++;
	$head = "From: $from\r\nTo: <reise@triage.test>\r\nSubject: $subject\r\nMessage-ID: <triage-$counter@example.test>\r\nDate: $date\r\n" . implode('', array_map(fn($h) => "$h\r\n", $headers));
	if (!$attachment) return $head . "Content-Type: text/plain; charset=utf-8\r\n\r\n$body\r\n";
	return $head . "MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"b$counter\"\r\n\r\n--b$counter\r\nContent-Type: application/pdf; name=\"scan.pdf\"\r\nContent-Disposition: attachment; filename=\"scan.pdf\"\r\n"
		. "Content-Transfer-Encoding: base64\r\n\r\n" . base64_encode('%PDF-1.4 scan ' . $counter) . "\r\n--b$counter--\r\n";
};
$import = static function (int $mailbox, string $raw, bool $seen = false, string $folder = 'INBOX') use ($db): int {
	return (new Mail_Service_Import($db))->import(1, $mailbox, $raw, ['type' => 'imap', 'folder' => $folder, 'uidvalidity' => 1, 'uid' => crc32($raw), 'arrival' => $folder === 'INBOX', 'seen' => $seen])['id'];
};
$result = static function (int $message, string $category, string $priority = 'normal', string $reply = 'nein', string $deadline = '', string $next = '', string $state = 'done') use ($db): void {
	$row = $db->fetchRow('SELECT mailboxid, rawsha256 FROM mailmessage WHERE id = ?', [$message]);
	$db->insert('mailai', ['clientid' => 1, 'mailboxid' => (int)$row['mailboxid'], 'mailmessageid' => $message, 'rawsha256' => $row['rawsha256'], 'origin' => 'manual', 'requestedby' => 2101, 'state' => $state,
		'category' => $state === 'done' ? $category : null, 'priority' => $state === 'done' ? $priority : null, 'reply' => $state === 'done' ? $reply : null, 'summary' => $state === 'done' ? 'Zusammenfassung' : null,
		'nextstep' => $next !== '' ? $next : null, 'deadline' => $state === 'done' ? $deadline : null, 'error' => $state === 'manual' ? 'attachment' : null, 'created' => gmdate('Y-m-d H:i:s'),
		'requested' => gmdate('Y-m-d H:i:s'), 'finished' => gmdate('Y-m-d H:i:s'), 'checked' => $state === 'done' ? gmdate('Y-m-d H:i:s') : null]);
};
$date = static fn(int $hoursAgo) => gmdate('D, d M Y H:i:s +0000', time() - $hoursAgo * 3600);
$inbox = static function (int $user, int $client = 1): Mail_Model_Inbox { mailActor($user, $client); return new Mail_Model_Inbox(); };

// Before the trip (12 days ago): a customer request, read; five read routine messages. Then the review before leaving.
$request = $import($trip, $raw('Kunde Nord <einkauf@kunde-nord.test>', 'Anfrage Kühlzelle 3 x 4 m', $date(290)), true);
$result($request, 'Angebotsanfrage', 'normal', 'ja', '', 'Angebot erstellen');
for ($i = 1; $i <= 5; $i++) $result($import($trip, $raw('Kollege <kollege@triage.test>', "Info $i", $date(300 - $i)), true), 'Sonstiges');
// Read and archived before the trip: three issues of each list and notification series; they are routine (Inbox::routine()).
$read = static function (int $mailbox, string $from, array $headers) use ($import, $raw, $date): void {
	for ($i = 1; $i <= 3; $i++) $import($mailbox, $raw($from, 'Frühere Ausgabe ' . $i, $date(400 + $i), $headers), true, 'Archiv');
};
$read($trip, 'Lieferant Kälte GmbH <news@lieferant.test>', ['List-Id: Kälte News <news.lieferant.test>']);
foreach (['monitor', 'shop', 'backup'] as $system) $read($trip, ucfirst($system) . " <$system@system.test>", ['Auto-Submitted: auto-generated']);
for ($l = 1; $l <= 6; $l++) $read($trip, "Verlag $l <info@verlaglist$l.test>", ["List-Id: <list$l.verlag.test>"]);
$read($team, 'Fachverband <news@fachverband.test>', ['List-Id: <news.fachverband.test>']);
check($inbox(2101)->review(null, null, PHP_INT_MAX >> 32) === 1, 'Review before the trip: the personal mailbox (the shared one has no message yet)');
$reviewedBefore = (int)$db->fetchOne('SELECT lastid FROM mailreview WHERE userid = 2101 AND mailboxid = ?', [$trip]);

// During the trip (the last seven days), unread, in a fixed shuffled order of arrival.
mt_srand(42);
$plan = [];
for ($i = 1; $i <= 22; $i++) $plan[] = ['news', "Kälte-News KW $i"];
$plan[] = ['delivery', 'Geänderte Lieferbestätigung Auftrag 4711'];
$plan[] = ['fault', 'Störung Kühlraum – Temperatur steigt'];
$plan[] = ['unclear', 'Scan'];
$plan[] = ['listscan', 'Ihr Dokument'];
$plan[] = ['order', 'Bestellung 100 Filter'];
$plan[] = ['order', 'Bestellung Ersatzteile'];
foreach (['monitor', 'shop', 'backup'] as $system) for ($i = 1; $i <= 40; $i++) $plan[] = ['auto', "$system $i"];
for ($l = 1; $l <= 6; $l++) for ($i = 1; $i <= 25; $i++) $plan[] = ['list' . $l, "Liste $l Ausgabe $i"];
for ($i = 1; $i <= 15; $i++) $plan[] = ['spam', "Gewinn $i"];
for ($i = 1; $i <= 30; $i++) $plan[] = ['routine', "Rundschreiben $i"];
for ($i = 1; $i <= 5; $i++) $plan[] = ['plain', "Rückfrage $i"];
shuffle($plan);
$ids = ['news' => []];
$supplier = 'Lieferant Kälte GmbH <news@lieferant.test>';
foreach ($plan as $index => [$kind, $subject]) {
	$when = $date(168 - intdiv($index * 168, count($plan)));
	$id = match (true) {
		$kind === 'news' => $import($trip, $raw($supplier, $subject, $when, ['List-Id: Kälte News <news.lieferant.test>', 'List-Unsubscribe: <https://lieferant.test/u>'])),
		// The same supplier, with an unsubscribe link of its mail system, but no mailing list.
		$kind === 'delivery' => $import($trip, $raw($supplier, $subject, $when, ['List-Unsubscribe: <https://lieferant.test/u>'], 'Liefertermin verschoben, bitte bis morgen bestätigen.')),
		$kind === 'fault' => $import($trip, $raw('Markt Süd <technik@markt-sued.test>', $subject, $when)),
		$kind === 'unclear' => $import($trip, $raw('Unbekannt <scan@firma.test>', $subject, $when, [], '', true)),
		// A document from a mailing system, not checked yet: in the group of its list, to check before it is moved.
		$kind === 'listscan' => $import($trip, $raw($supplier, $subject, $when, ['List-Id: Kälte News <news.lieferant.test>'], '', true)),
		$kind === 'order' => $import($trip, $raw('Kunde Ost <einkauf@kunde-ost.test>', $subject, $when)),
		$kind === 'auto' => $import($trip, $raw(ucfirst(strtok($subject, ' ')) . ' <' . strtok($subject, ' ') . '@system.test>', $subject, $when, ['Auto-Submitted: auto-generated'])),
		str_starts_with($kind, 'list') => $import($trip, $raw('Verlag ' . substr($kind, 4) . " <info@verlag{$kind}.test>", $subject, $when, ["List-Id: <$kind.verlag.test>"])),
		$kind === 'spam' => $import($trip, $raw('Gewinner <win@spam.test>', $subject, $when, ['X-Spam-Flag: YES'])),
		$kind === 'routine' => $import($trip, $raw('Verband <info@verband.test>', $subject, $when)),
		default => $import($trip, $raw('Kunde West <info@kunde-west.test>', $subject, $when)),
	};
	$ids[$kind][] = $id;
}
[$delivery, $fault, $unclear, $listscan] = [$ids['delivery'][0], $ids['fault'][0], $ids['unclear'][0], $ids['listscan'][0]];
foreach (array_slice($ids['news'], 0, 10) as $id) $result($id, 'Werbung');
$result($delivery, 'Lieferung', 'normal', 'nein', 'morgen', 'Liefertermin bestätigen');
// The worker gives "morgen" the day after the mail (by now overdue); a deadline without a certain day would be one to check.
$db->query('UPDATE mailai a JOIN mailmessage m ON m.id = a.mailmessageid SET a.duedate = DATE(m.receivedutc + INTERVAL 1 DAY) WHERE a.mailmessageid = ?', [$delivery]);
$result($fault, 'Service', 'dringend', 'ja', '', 'Techniker schicken');
$result($unclear, 'Unklar', 'unklar', 'unklar');
foreach ($ids['order'] as $id) $result($id, 'Bestellung', 'normal', 'ja', '', 'Auftrag anlegen');
foreach ($ids['routine'] as $id) $result($id, 'Sonstiges');
// One order was answered with another mail program: its copy in the sent folder refers to it.
$answered = $ids['order'][0];
$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => $trip, 'sourcekey' => hash('sha256', 'triage-answer'), 'source' => 'imap', 'folder' => 'Sent', 'fromaddress' => 'reise@triage.test', 'subject' => 'AW: Bestellung',
	'inreplyto' => $db->fetchOne('SELECT messageid FROM mailmessage WHERE id = ?', [$answered]), 'receivedutc' => gmdate('Y-m-d H:i:s', time() - 3600), 'parsestatus' => 'complete', 'rawpath' => 'files/mail/x',
	'rawsize' => 1, 'rawsha256' => str_repeat('a', 64), 'bulkkind' => '', 'created' => $now]);

// The shared mailbox: requests open by arrival, ten newsletters of one list (open by arrival too), one of them reopened by a person.
$complaint = $import($team, $raw('Kunde Süd <qs@kunde-sued.test>', 'Reklamation Verdampfer', $date(50)));
$result($complaint, 'Reklamation', 'normal', 'ja');
$taken = $import($team, $raw('Kunde Süd <qs@kunde-sued.test>', 'Rückruf erbeten', $date(40)));
$finished = $import($team, $raw('Kunde Süd <qs@kunde-sued.test>', 'Danke', $date(30)));
$teamNews = [];
for ($i = 1; $i <= 10; $i++) $teamNews[] = $import($team, $raw('Fachverband <news@fachverband.test>', "Verbandsnews $i", $date(100 - $i), ['List-Id: <news.fachverband.test>']));
$rev = static fn(int $id) => (int)$db->fetchOne('SELECT workrevision FROM mailmessage WHERE id = ?', [$id]);
$inbox(2102)->work($taken, 'take', $rev($taken));
$inbox(2102)->work($finished, 'done', $rev($finished));
$inbox(2102)->work($teamNews[0], 'done', $rev($teamNews[0]));
$inbox(2102)->work($teamNews[0], 'reopen', $rev($teamNews[0]));
// A message of another user's personal mailbox never appears.
$foreign = $import($other, $raw('Kunde <x@y.test>', 'Fremd dringend', $date(5)));
$result($foreign, 'Service', 'dringend', 'ja');

$fingerprint = static fn() => $db->fetchOne("SELECT CONCAT(COUNT(*), ':', COALESCE(SUM(CRC32(CONCAT_WS('|', id, state, generation, attempts, origin, requested))), 0)) FROM mailai") . '/' . $db->fetchOne('SELECT COUNT(*) FROM mailaiusage');
$before = $fingerprint();

// --- Was ist offen? -------------------------------------------------------------------------------------------------
$open = static fn(int $user, array $filter = [], ?int $mailbox = null, int $page = 1) => $inbox($user)->messages($mailbox, $page, ['view' => 'open'] + $filter, $utc);
$listed = $open(2101);
$rows = array_column($listed['rows'], null, 'id');
$ranks = array_map('intval', array_column($listed['rows'], 'openrank', 'id'));
// The answered order still needs its order entered (internal work); a sent answer alone closes nothing.
$expected = [$fault => 2, $delivery => 1, $request => 3, $ids['order'][0] => 4, $ids['order'][1] => 3, $complaint => 3, $taken => 4, $teamNews[0] => 4, end($teamNews) => 7, $unclear => 7, $listscan => 7]
	+ array_fill_keys($ids['plain'], 7);
ksort($expected);
ksort($ranks);
// A person reopened one issue of the team's newsletter: the series mattered, so its newest issue is to check (Inbox::representatives()).
check($ranks === $expected && $listed['total'] === 16, 'Open: overdue, urgent or a deadline, a reply, internal work, to check, nothing else: ' . json_encode($ranks));
$sorted = array_map('intval', array_column($listed['rows'], 'openrank'));
$ascending = $sorted;
sort($ascending);
$top = [(int)$listed['rows'][0]['id'], (int)$listed['rows'][1]['id']];
sort($top);
$pair = [$fault, $delivery];
sort($pair);
check($sorted === $ascending && $top === $pair, 'Ranked: the overdue deadline and the urgent fault first; ranks never go back down the list');
check(!isset($rows[$finished]) && !isset($rows[$foreign]) && !array_intersect(array_keys($rows), array_merge($ids['news'], $ids['auto'], $ids['spam'], $ids['routine'], array_slice($teamNews, 1, 8))),
	'Not open: done requests, another user\'s mailbox, newsletters, notifications, spam, routine messages');
$hints = $inbox(2101)->hints($listed['rows']);
check($hints[$delivery]['deadline'] === 'morgen' && $rows[$delivery]['receivedutc'] !== null && (int)$rows[$request]['seen'] === 1 && $rows[$taken]['workstate'] === 'progress' && (int)$rows[$taken]['workuserid'] === 2102,
	'The deadline keeps its own words ("morgen", shown with the date of its message); the request read before the trip is open; the team sees who works on a request');
check($rows[$answered]['replied'] !== '' && $rows[$ids['order'][1]]['replied'] === '' && $rows[$unclear]['aistate'] === 'done' && (int)$rows[$listscan]['aiexpected'] === 1 && $rows[$listscan]['aistate'] === null,
	'A known answer is shown, a missing one stays uncertain; to check: unclear result, not checked yet');
check($inbox(2101)->messages($trip, 1, ['view' => 'open'], $utc)['total'] === 12 && $inbox(2101)->messages($team, 1, ['view' => 'open'], $utc)['total'] === 4, 'One mailbox at a time: 12 personal, 4 shared');
$triage = $inbox(2101)->triage(null, null, [], $utc);
check($triage['ranks'] === [1 => 1, 2 => 1, 3 => 3, 4 => 3, 7 => 8] && $triage['older'] === 0 && $triage['unchecked'] == [$trip => 6, $team => 3] && $triage['upto'] === end($teamNews),
	'Overview: counts per rank, unchecked messages per mailbox, newest message: ' . json_encode($triage));

// Since the last review: the request read before the trip is older, but still counted and listed without the selection.
$since = $open(2101, ['since' => true]);
$triageSince = $inbox(2101)->triage(null, null, ['since' => true], $utc);
check($since['total'] === 15 && !in_array($request, array_column($since['rows'], 'id')) && $triageSince['older'] === 1 && $triageSince['reviewed'] !== null, 'Since the review: 15 new, the older request counted apart');
// Opening, reading, a new retrieval and colleagues' work move nothing; a newer arrival appears.
$inbox(2101)->mark($fault, true);
$inbox(2101)->message($delivery);
$inbox(2102)->work($complaint, 'take', $rev($complaint));
$inbox(2102)->review(null, null, $triage['upto']);
$late = $import($trip, $raw('Kunde Nord <einkauf@kunde-nord.test>', 'Nachtrag zur Anfrage', $date(0)));
check((int)$db->fetchOne('SELECT lastid FROM mailreview WHERE userid = 2101 AND mailboxid = ?', [$trip]) === $reviewedBefore && $open(2101, ['since' => true])['total'] === 16,
	'Opening, reading, a colleague\'s work and review and a new arrival do not move this user\'s review');
// Finishing the review with the list shown before the late arrival: the late one stays new.
$inbox(2101)->review(null, null, $triage['upto']);
$after = $open(2101, ['since' => true]);
check($after['total'] === 1 && (int)$after['rows'][0]['id'] === $late && $inbox(2101)->triage(null, null, ['since' => true], $utc)['older'] === 16, 'After the review only the late arrival is new; older open ones stay findable');
$inbox(2101)->review(null, null, 1);
check($open(2101, ['since' => true])['total'] === 1, 'A review never goes back');

// --- Aufräumen ------------------------------------------------------------------------------------------------------
$tidy = $inbox(2101)->tidy(null, null, [], $utc);
$groups = array_column($tidy['groups'], null, 'id');
$newsGroup = $trip . '.news.' . $list;
check(count($tidy['groups']) === 12 && $tidy['count'] === 12 && $tidy['more'] === 0 && isset($groups[$newsGroup]) && (int)$groups[$newsGroup]['total'] === 22 && (int)$groups[$newsGroup]['unread'] === 22 && $tidy['single'] === 8,
	'Tidy: 12 groups, the supplier\'s 22 newsletters as one; to check the eight earlier shared newsletters of a series a person worked on (VM-63); the unread document and the newest of the series are to check in the open view only: '
	. json_encode([array_map(fn($g) => [$g['kind'], (int)$g['total']], $tidy['groups']), $tidy['single']]));
$members = static fn(string $group, int $user = 2101) => array_map('intval', array_column($inbox($user)->messages(null, 1, ['view' => 'tidy', 'group' => $group], $utc)['rows'], 'id'));
$news = $members($newsGroup);
sort($news);
$listed = $ids['news'];
sort($listed);
$newsDoubts = array_column($inbox(2101)->messages(null, 1, ['view' => 'tidy', 'group' => $newsGroup], $utc)['rows'], 'tidydoubt', 'id');
check($news === $listed && !array_filter($newsDoubts),
	'Exactly the 22 newsletters of the list, not the delivery confirmation of the same sender, nor the unread document listed open');
// No message in both views: read, the document leaves the open view and is to check in the group of its list; unread again,
// it is open again and out of the group.
$readBy = static fn(int $id, int $user, int $seen) => $db->query('INSERT INTO mailmessageuser (clientid, mailmessageid, userid, seen, modified) VALUES (1, ?, ?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE seen = VALUES(seen)', [$id, $user, $seen]);
$placed = static fn() => [in_array($listscan, array_map('intval', array_column($open(2101)['rows'], 'id')), true),
	array_column($inbox(2101)->messages(null, 1, ['view' => 'tidy', 'group' => $newsGroup], $utc)['rows'], 'tidydoubt', 'id')[$listscan] ?? null];
$readBy($listscan, 2101, 1);
$whenRead = $placed();
$readBy($listscan, 2101, 0);
check($whenRead === [false, 'document'] && $placed() === [true, null], 'The document: open while unread, to check in its group once read: ' . json_encode([$whenRead, $placed()]));
$all = [];
foreach ($tidy['groups'] as $group) $all = array_merge($all, $members($group['id']));
check(!array_intersect($all, [$delivery, $fault, $unclear, $request, $teamNews[0], $answered, ...$ids['order'], ...$ids['plain'], ...$ids['routine']]) && count($all) === $tidy['total']
	&& $tidy['total'] === 22 + 150 + 120 + 15 + 8, 'No business message, unclear message with a file, reopened request or routine message in any group');
$kinds = array_count_values(array_column($tidy['groups'], 'kind'));
check($kinds == ['news' => 8, 'auto' => 3, 'spam' => 1] && (int)$groups[$team . '.news.' . hash('sha256', 'list:news.fachverband.test')]['total'] === 8
	&& count($groups[$newsGroup]['examples']) === 3 && $groups[$newsGroup]['first'] < $groups[$newsGroup]['last'], 'Kinds, the shared newsletters without the reopened one and the newest one, which is open, examples and period');
// "Doch wichtig" takes one out of its group and lists it as open; removing the mark puts both back.
$inbox(2101)->flag($ids['news'][3], 'important');
// The mark makes the series one that mattered: its newest unread newsletter is to check in the open view, and so out of the group too.
check(count($members($newsGroup)) === 20 && (int)array_column($open(2101)['rows'], 'openrank', 'id')[$ids['news'][3]] === 4 && $open(2101)['total'] === 19, 'Important after all: out of the group, open');
$inbox(2101)->flag($ids['news'][3], 'clear');
check(count($members($newsGroup)) === 22, 'Mark removed: back in its group');
// No downgrade because a check is missing: the 12 unchecked newsletters are in the group by their list, unchecked plain
// messages are not.
check(count(array_intersect($news, array_slice($ids['news'], 10))) === 12 && !array_intersect($all, $ids['plain']), 'Grouped by declared features, unchecked plain messages stay open');

// --- Marks and rights -----------------------------------------------------------------------------------------------
check(fails(fn() => $inbox(2103)->flag($complaint, 'important')) === 'MAIL_DENIED/403' && fails(fn() => $inbox(2102)->flag($complaint, 'done')) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $inbox(2102)->flag($request, 'important')) === 'MAIL_NOT_FOUND/404' && fails(fn() => $inbox(2105)->flag($request, 'done')) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $inbox(2106)->flag($request, 'done')) === 'MAIL_NOT_FOUND/404' && fails(fn() => $inbox(2104, 2)->flag($request, 'done')) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $inbox(2101, 2)) === 'MAIL_DENIED/403' && fails(fn() => $inbox(2101)->flag($request, 'later')) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $inbox(2101)->flag(2147483647, 'done')) === 'MAIL_NOT_FOUND/404', 'Reader, done in a shared mailbox, non-members, administrator, other owner, other tenant, tenant switch, invalid mark and id refused');
// Only the mailboxes of this test: earlier suites of the run may leave marks of their own.
check($db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid IN (?, ?, ?) AND mark IS NOT NULL', [$trip, $team, $other]) == 0, 'Refused marks change nothing');
$inbox(2102)->flag($complaint, 'important');
$inbox(2101)->flag($request, 'done');
check(!in_array($request, array_column($open(2101)['rows'], 'id')) && $db->fetchRow('SELECT mark, markby FROM mailmessage WHERE id = ?', [$complaint]) == ['mark' => 'important', 'markby' => 2102],
	'The owner finishes a personal request; an editor marks a shared one');
// The edit permission revoked between showing and marking: refused at execution.
$db->update('mailboxuser', ['canwork' => 0], ['mailboxid = ?' => $team, 'userid = ?' => 2102]);
check(fails(fn() => $inbox(2102)->flag($complaint, 'clear')) === 'MAIL_DENIED/403', 'Revoked edit permission: refused');
$db->update('mailboxuser', ['canwork' => 1], ['mailboxid = ?' => $team, 'userid = ?' => 2102]);
$inbox(2101)->flag($request, 'clear');
check(in_array($request, array_column($open(2101)['rows'], 'id')), 'Reopened by removing the mark');
// Other users see only their mailboxes; the reader sees the shared open requests but cannot mark them.
check($open(2103)['total'] === 4 && $open(2106)['total'] === 1 && $inbox(2104, 2)->messages(null, 1, ['view' => 'open'], $utc)['total'] === 0 && fails(fn() => $open(2105)) === 'none' && $open(2105)['total'] === 0, 'Each user sees the open matters of the own mailboxes only');
check($inbox(2103)->tidy(null, null, [], $utc)['count'] === 1 && $inbox(2106)->tidy(null, null, [], $utc)['count'] === 0, 'Tidy groups of the own mailboxes only');
check(fails(fn() => $inbox(2103)->messages($trip, 1, ['view' => 'open'], $utc)) === 'MAIL_NOT_FOUND/404' && $members($newsGroup, 2103) === [], 'A foreign mailbox or group stays closed');

// --- Filters --------------------------------------------------------------------------------------------------------
check(Mail_Model_Inbox::filter(['view' => 'tidy', 'group' => $newsGroup, 'since' => '1'])['group'] === $newsGroup && Mail_Model_Inbox::filter(['view' => 'open', 'group' => $newsGroup])['group'] === ''
	&& Mail_Model_Inbox::filter(['view' => 'x'])['view'] === '' && Mail_Model_Inbox::filter(['view' => 'tidy', 'group' => '0.news.' . $list])['group'] === '', 'View, selection and group are normalized');
check(Mail_Model_Inbox::invalidFilter(['view' => 'x']) && Mail_Model_Inbox::invalidFilter(['since' => '2']) && Mail_Model_Inbox::invalidFilter(['view' => 'tidy', 'group' => 'x'])
	&& !Mail_Model_Inbox::invalidFilter(['view' => 'tidy', 'group' => $newsGroup, 'since' => '1']), 'Invalid view, selection or group refused for list actions');
check($inbox(2101)->messages($trip, 1, ['view' => 'open'], $utc, ['id' => $trip, 'folder' => 'Sent', 'serverremoved' => null])['total'] === 0, 'The views belong to the INBOX');

// --- Opening, listing, filtering and paging request no AI check ------------------------------------------------------
foreach ([[], ['since' => true], ['q' => 'Bestellung'], ['unread' => true]] as $filter) { $open(2101, $filter); $inbox(2101)->triage(null, null, $filter, $utc); $inbox(2101)->tidy(null, null, $filter, $utc); }
foreach ($tidy['groups'] as $group) $members($group['id']);
$inbox(2101)->message($unclear);
$inbox(2101)->hint($inbox(2101)->message($unclear));
check($fingerprint() === $before && CountingProvider::$calls === 0, 'No work item, retry or usage changed by any view, filter, page or opening');

// --- Backfill of existing messages -----------------------------------------------------------------------------------
// Messages of other tests' fixtures count as classified already (the worker does the same with any stock).
$db->query('UPDATE mailmessage SET bulkkind = \'\' WHERE bulkkind IS NULL AND mailboxid NOT IN (?, ?, ?)', [$trip, $team, $other]);
$sample = array_merge(array_slice($ids['news'], 0, 3), array_slice($ids['spam'], 0, 2), array_slice($ids['auto'], 0, 2), [$delivery, $fault]);
$stored = $db->fetchPairs('SELECT id, CONCAT(bulkkind, "|", COALESCE(bulkkey, "")) FROM mailmessage WHERE id IN (' . implode(',', $sample) . ')');
$db->query('UPDATE mailmessage SET bulkkind = NULL, bulkkey = NULL WHERE id IN (' . implode(',', $sample) . ')');
$db->query("UPDATE mailmessage SET bulkkind = NULL WHERE id = ?", [$ids['spam'][5]]);
$path = $db->fetchOne('SELECT rawpath FROM mailmessage WHERE id = ?', [$ids['spam'][6]]);
$db->query("UPDATE mailmessage SET bulkkind = NULL, rawpath = 'files/mail/elsewhere.eml' WHERE id = ?", [$ids['spam'][6]]);
$pending = (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE bulkkind IS NULL');
$sync = new Mail_Service_Sync($db);
check($sync->bulkBackfill() === $pending && $sync->bulkBackfill() === 0 && $db->fetchPairs('SELECT id, CONCAT(bulkkind, "|", COALESCE(bulkkey, "")) FROM mailmessage WHERE id IN (' . implode(',', $sample) . ')') == $stored
	&& $db->fetchOne('SELECT bulkkind FROM mailmessage WHERE id = ?', [$ids['spam'][5]]) === 'spam' && $db->fetchOne('SELECT bulkkind FROM mailmessage WHERE id = ?', [$ids['spam'][6]]) === '',
	'Backfill: features read again from the stored originals, a path that is not the expected one gives none, nothing selected twice');
$db->query("UPDATE mailmessage SET rawpath = ?, bulkkind = 'spam' WHERE id = ?", [$path, $ids['spam'][6]]);

// --- What a user has to look at: all messages by date against the open view -------------------------------------------
$important = ['urgent fault' => $fault, 'changed delivery confirmation' => $delivery, 'request read before the trip' => $request, 'unclear message with attachment' => $unclear];
$position = static function (array $views) use ($important): array {
	$found = [];
	foreach ($important as $name => $id) $found[$name] = ($index = array_search($id, $views, true)) === false ? null : $index + 1;
	return $found;
};
$everything = [];
for ($page = 1, $pages = 1; $page <= $pages; $page++) { $chunk = $inbox(2101)->messages(null, $page, [], $utc); $pages = $chunk['pages']; $everything = array_merge($everything, array_map('intval', array_column($chunk['rows'], 'id'))); }
$openIds = array_map('intval', array_column($open(2101)['rows'], 'id'));
$measure = ['inbox' => count($everything), 'all_view' => $position($everything), 'all_pages' => (int)ceil(count($everything) / Mail_Model_Inbox::PAGE_SIZE), 'open_view' => $position($openIds),
	'open_rows' => count($openIds), 'tidy_groups' => $tidy['count'], 'tidy_messages' => $tidy['total'], 'ai_calls_by_views' => CountingProvider::$calls];
check(max($measure['open_view']) <= 17 && $measure['open_view']['changed delivery confirmation'] === 1 && $measure['open_view']['urgent fault'] === 2 && !in_array(null, $measure['open_view'], true) && max($measure['all_view']) > 300, 'The open view finds all four on its first page: ' . json_encode($measure));

// --- Daily limits 500 and 50: four fifths for checks of existing messages, the rest for single checks ------------------
$stock = $box('Bestand', 'shared', null, [2102 => 1]);
$stockIds = [];
for ($i = 1; $i <= 220; $i++) $stockIds[] = $import($stock, $raw('Kunde <k@stock.test>', "Bestand $i", $date(500 + $i)));
$today = gmdate('Y-m-d');
$db->query('DELETE FROM mailaiusage');
$db->insert('mailaiusage', ['clientid' => 1, 'day' => $today, 'calls' => 350]);
$offer = $inbox(2102)->bulkOffer($stock, null, [], $utc);
check($offer['share'] === 400 && $offer['room'] === 50 && $offer['count'] === 220, 'Limit 500 with 350 used: room for 50 in checks of existing messages');
check($inbox(2102)->bulkStart($stock, null, [], $utc, $offer['upto'], $offer['digest']) === 220, 'The check of 220 is queued, nothing sent');
$worker = new Mail_Service_AiWorker($db);
$provider = static fn() => new CountingProvider();
$sentBulk = 0;
do { $run = $worker->run($provider); $sentBulk += $run['calls']; } while ($run['calls'] > 0);
check($sentBulk === 50 && (int)$db->fetchOne('SELECT calls FROM mailaiusage WHERE clientid = 1 AND day = ?', [$today]) === 400, 'At most 50 calls of the check: ' . $sentBulk);
foreach (array_map('intval', $db->fetchCol("SELECT mailmessageid FROM mailai WHERE mailboxid = ? AND state = 'queued' ORDER BY mailmessageid LIMIT 120", [$stock])) as $id) $inbox(2102)->analyse($id, false);
$sentSingle = 0;
do { $run = $worker->run($provider); $sentSingle += $run['calls']; } while ($run['calls'] > 0);
check($sentSingle === 100 && $sentBulk + $sentSingle === 150 && (int)$db->fetchOne('SELECT calls FROM mailaiusage WHERE clientid = 1 AND day = ?', [$today]) === 500 && CountingProvider::$calls === 150,
	'Single checks use the remaining 100: 150 calls in all, then the limit holds');
// Limit 50 on a new day: the rest dropped and offered again, 40 calls of the check, then 10 single checks.
$db->query('DELETE FROM mailaiusage');
$db->query("UPDATE mailai SET state = 'discarded' WHERE mailboxid = ? AND state IN ('queued', 'waiting')", [$stock]);
$grant(50);
$offer = $inbox(2102)->bulkOffer($stock, null, [], $utc);
check($offer['share'] === 40 && $offer['room'] === 40 && $offer['count'] === 70 && $inbox(2102)->bulkStart($stock, null, [], $utc, $offer['upto'], $offer['digest']) === 70, 'Limit 50: 70 left, room for 40');
$calls = CountingProvider::$calls;
do { $run = $worker->run($provider); } while ($run['calls'] > 0);
$bulk50 = CountingProvider::$calls - $calls;
foreach (array_map('intval', $db->fetchCol("SELECT mailmessageid FROM mailai WHERE mailboxid = ? AND state = 'queued' ORDER BY mailmessageid LIMIT 15", [$stock])) as $id) $inbox(2102)->analyse($id, false);
do { $run = $worker->run($provider); } while ($run['calls'] > 0);
check($bulk50 === 40 && CountingProvider::$calls - $calls === 50, 'Limit 50: 40 calls of the check, 50 in all');
$measure['limits'] = ['500_with_350_used' => ['bulk' => $sentBulk, 'all' => $sentBulk + $sentSingle], '50' => ['bulk' => $bulk50, 'all' => CountingProvider::$calls - $calls]];


// No message shown twice (E1): over all pages, for each user, each of their mailboxes and all inboxes together, a message
// of "Was ist offen?" is never one of "Aufräumen", without exception; an unread one to check (rank 7) is open only. The
// views are counted, and the unread ones to check too, so an empty view proves nothing; so are the messages open as they
// arrived in a shared mailbox that the AI read as nothing to do (Block 8 (a)), which are information and never open: exactly
// as many as the fixture's own columns give (fits(), not the model), so none of the open ones may turn into one unnoticed.
$fits = static function (int $user, ?int $box) use ($db): int {
	return (int)$db->fetchOne("SELECT COUNT(*) FROM mailmessage m JOIN mailbox b ON b.clientid = m.clientid AND b.id = m.mailboxid AND b.type = 'shared' AND b.aimode <> 'off' AND b.deleted = 0"
		. ' JOIN mailboxuser mu ON mu.clientid = m.clientid AND mu.mailboxid = m.mailboxid AND mu.userid = ? JOIN mailai a ON a.clientid = m.clientid AND a.mailmessageid = m.id'
		. " WHERE m.clientid = 1 AND (m.folder = 'INBOX' OR m.folder IS NULL) AND m.serverremoved IS NULL AND m.serverdeleted IS NULL AND m.workstate = 'open' AND m.workby IS NULL"
		. " AND m.mark IS NULL AND COALESCE(m.bulkkind, '') = '' AND COALESCE(m.inreplyto, '') = '' AND COALESCE(m.threadreferences, '') = '' AND a.checked IS NOT NULL AND a.reply = 'nein'"
		. " AND COALESCE(a.replykind, '') = '' AND a.priority = 'normal' AND a.category NOT IN ('Unklar', 'Werbung', 'Angebotsanfrage', 'Bestellung', 'Service', 'Reklamation')"
		. " AND COALESCE(a.deadline, '') = '' AND a.duedate IS NULL AND NOT EXISTS (SELECT 1 FROM mailfollow f WHERE f.clientid = m.clientid AND f.mailmessageid = m.id AND f.userid IN (0, ?))"
		. ($box !== null ? ' AND m.mailboxid = ' . $box : ''), [$user, $user]);
};
$inBoth = static function (array $users, array $skip = []) use ($inbox, $utc, $db, $fits): array {
	$pages = static function (int $user, ?int $box, array $filter) use ($inbox, $utc): array {
		$rows = [];
		for ($page = 1, $last = 1; $page <= $last; $page++) { $chunk = $inbox($user)->messages($box, $page, $filter, $utc); $last = $chunk['pages']; foreach ($chunk['rows'] as $row) $rows[(int)$row['id']] = $row; }
		return $rows;
	};
	$found = ['places' => 0, 'open' => 0, 'tidy' => 0, 'check' => 0, 'idle' => 0, 'fits' => 0, 'both' => [], 'idleopen' => []];
	foreach ($users as $user) {
		$boxes = array_map('intval', $db->fetchCol('SELECT mailboxid FROM mailboxuser WHERE clientid = 1 AND userid = ?', [$user]));
		foreach (array_intersect($boxes, $skip) ? array_diff($boxes, $skip) : [null, ...$boxes] as $box) {
			$open = $pages($user, $box, ['view' => 'open']);
			$tidy = $pages($user, $box, ['view' => 'tidy']);
			$unread = $pages($user, $box, Mail_Model_Inbox::filter(['view' => 'open', 'unread' => '1']));
			$idle = array_filter($pages($user, $box, Mail_Model_Inbox::rest([], null)), static fn(array $row) => !empty($row['aiidle']));
			$found['idle'] += count($idle);
			$found['fits'] += $fits($user, $box);
			foreach (array_keys(array_intersect_key($open, $idle)) as $id) $found['idleopen'][] = [$user, $box, $id];
			$found['places']++;
			$found['open'] += count($open);
			$found['tidy'] += count($tidy);
			$found['check'] += count(array_filter(array_intersect_key($open, $unread), static fn(array $row) => (int)$row['openrank'] === 7));
			foreach (array_keys(array_intersect_key($open, $tidy)) as $id) $found['both'][] = [$user, $box, $id, $open[$id]['openrank'], $tidy[$id]['tidydoubt'] ?? null];
		}
	}
	return $found;
};
$overlap = $inBoth([2101, 2102, 2103, 2106]);
check(!$overlap['both'] && !$overlap['idleopen'] && $overlap['places'] === 10 && $overlap['idle'] === $overlap['fits'] && $overlap['fits'] > 0 && $overlap['open'] > 450 - $overlap['fits']
	&& $overlap['tidy'] > 500 && $overlap['check'] > 0,
	'No message in both views, an unread one to check open only: ' . json_encode($overlap));
// --- A larger stock: 20,000 older read messages in the personal mailbox ----------------------------------------------
$db->query("INSERT INTO mailmessage (clientid, mailboxid, sourcekey, source, folder, fromname, fromaddress, subject, receivedutc, bodytext, searchtext, parsestatus, rawpath, rawsize, rawsha256, seenatimport, bulkkind, bulkkey, created)"
	. " SELECT 1, ?, SHA2(CONCAT('triage-stock', seq), 256), 'imap', 'INBOX', 'Archiv', CONCAT('archiv', seq MOD 400, '@stock.test'), CONCAT('Archiv ', seq), UTC_TIMESTAMP() - INTERVAL (400 + seq) HOUR,"
	. " 'Text', 'Text', 'complete', CONCAT('files/mail/stock/', seq), 1, REPEAT('b', 64), 1, IF(seq MOD 3 = 0, 'list', ''), IF(seq MOD 3 = 0, SHA2(CONCAT('list:stock', seq MOD 40), 256), NULL), UTC_TIMESTAMP() FROM seq_1_to_20000", [$trip]);
$timing = [];
foreach (['open' => fn() => $open(2101), 'triage' => fn() => $inbox(2101)->triage(null, null, [], $utc), 'tidy' => fn() => $inbox(2101)->tidy(null, null, [], $utc),
	'group' => fn() => $members($newsGroup), 'since' => fn() => $open(2101, ['since' => true]), 'rest' => fn() => $inbox(2101)->messages(null, 1, Mail_Model_Inbox::rest([], null), $utc)] as $name => $run) {
	$begin = microtime(true);
	$value = $run();
	$timing[$name] = round((microtime(true) - $begin) * 1000);
}
$bigTidy = $inbox(2101)->tidy(null, null, [], $utc);
// The views read every message of the place once (linear in the mailbox size, no AI call); the bound only catches a broken
// plan. In the complete suite the isolated server holds about 64,000 messages in a 32 MB buffer pool, which costs several seconds.
check($open(2101)['total'] === 17 && $bigTidy['count'] === 52 && count($bigTidy['groups']) === Mail_Model_Inbox::TIDY_GROUPS && $bigTidy['more'] === 2 && max($timing) < 20000,
	'20,000 older messages: the open view is unchanged, tidy groups are bounded: ' . json_encode([$timing, $bigTidy['count']]));
$measure['timing_ms_with_20000_more'] = $timing;
$db->query("DELETE FROM mailmessage WHERE mailboxid = ? AND rawsha256 = REPEAT('b', 64)", [$trip]);

// --- Automatic notifications and mailing lists without an AI check: open to check unless they are routine ---------------
// 2107 owns "Anlage". A series (the list, else the sender) is routine only after three read earlier messages within 30
// days none of which led to something; until then, and whenever a part of it mattered, the next message is one to check.
$db->insert('user', ['id' => 2107, 'name' => 'Triage 2107', 'password' => 'fixture', 'clientid' => 1, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$plant = $box('Anlage', 'personal', 2107, [2107 => 0]);
$callsBefore = CountingProvider::$calls;
$auto = ['Auto-Submitted: auto-generated'];
$series = static function (string $name, int $read, array $headers = [], int $hoursAgo = 48) use ($import, $raw, $date, $plant): array {
	$ids = [];
	for ($i = 1; $i <= $read; $i++) $ids[] = $import($plant, $raw(ucfirst($name) . " <$name@anlage.test>", "$name früher $i", $date($hoursAgo + $i), $headers), true, 'Archiv');
	return $ids;
};
$next = static fn(string $name, array $headers = [], bool $attachment = false) => $import($plant, $raw(ucfirst($name) . " <$name@anlage.test>", "$name neu", $date(2), $headers, 'Text', $attachment));
$series('bericht', 3, $auto);
$routine = $next('bericht', $auto);
$withFile = $next('bericht', $auto, true);
$series('alarm', 2, $auto);
$young = $next('alarm', $auto);
$mattered = $series('stoerung', 3, $auto);
$db->update('mailmessage', ['mark' => 'important'], ['id = ?' => $mattered[1]]);
$marked = $next('stoerung', $auto);
$asked = $series('wartung', 3, $auto);
$result($asked[0], 'Service', 'normal', 'ja', '', 'Termin vereinbaren');
$service = $next('wartung', $auto);
$series('alt', 3, $auto, 24 * 40);
$stale = $next('alt', $auto);
$series('rundbrief', 3, ['List-Id: <rundbrief.anlage.test>']);
$issue = $next('rundbrief', ['List-Id: <rundbrief.anlage.test>']);
// The same sender, but another list: a series of its own, read only once.
$series('rundbrief', 1, ['List-Id: <technik.anlage.test>'], 100);
$otherList = $next('rundbrief', ['List-Id: <technik.anlage.test>']);
// Three unread messages of a new series, stored newest first as a retrieval may do: the newest by receipt stands for the
// series, the earlier two wait in its tidy group.
$burst = [];
foreach ([3, 4, 5] as $hours) $burst[] = $import($plant, $raw('Melder <melder@anlage.test>', "Meldung vor $hours Stunden", $date($hours), $auto));
$junk = $next('gewinn', ['X-Spam-Flag: YES']);
$plain = $next('kunde');
// Stored before mass mail features were read (bulkkind NULL, Sync::bulkBackfill()): an ordinary message to check.
$db->update('mailmessage', ['bulkkind' => null], ['id = ?' => $plain]);
// A shared mailbox: what the member reads in a folder not released to members (visible()) never makes a series routine,
// what they read in a released folder does.
$desk = $box('Leitstelle', 'shared', null, [2107 => 0]);
$deskNext = [];
foreach (['Intern' => ['pumpe', 0], 'Freigabe' => ['tor', 1]] as $folder => [$name, $released]) {
	$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $desk, 'name' => $folder, 'pathdelimiter' => '/', 'syncenabled' => $released, 'created' => $now]);
	for ($i = 1; $i <= 3; $i++) $import($desk, $raw(ucfirst($name) . " <$name@leitstelle.test>", "$name früher $i", $date(48 + $i), $auto), true, $folder);
	$deskNext[$folder] = $import($desk, $raw(ucfirst($name) . " <$name@leitstelle.test>", "$name neu", $date(2), $auto));
}
$openRows = array_column($open(2107)['rows'], null, 'id');
$openRank = static fn(int $id) => isset($openRows[$id]) ? (int)$openRows[$id]['openrank'] : 0;
check(!isset($openRows[$routine]) && !isset($openRows[$issue]), 'A routine notification and a routine newsletter are not open');
check($openRank($young) === 7 && $openRows[$young]['seriesgroup'] === $plant . '.auto.' . hash('sha256', 'from:alarm@anlage.test') && $openRank($otherList) === 7
	&& $openRows[$otherList]['seriesgroup'] === $plant . '.news.' . hash('sha256', 'list:technik.anlage.test'),
	'A notification or list read fewer than three times before: to check, known as sent automatically');
check($openRank($marked) === 7 && $openRank($service) === 7, 'A series of which a message was marked important or asked for work stays to check');
check($openRank($stale) === 7, 'Messages read more than 30 days ago make no routine');
check($openRank($withFile) === 7 && $openRank($plain) === 7, 'With an attachment, or not automatic: to check');
check($openRank($burst[0]) === 7 && !isset($openRows[$burst[1]]) && !isset($openRows[$burst[2]]), 'A series of unread messages is to check once, by its newest');
$burstGroup = $openRows[$burst[0]]['seriesgroup'];
check($burstGroup === $plant . '.auto.' . hash('sha256', 'from:melder@anlage.test') && $members($burstGroup, 2107) === array_slice($burst, 1) && $openRows[$plain]['seriesgroup'] === null,
	'Its tidy group holds the rest of the series, the newest is open only');
check($openRank($deskNext['Intern']) === 7 && !isset($openRows[$deskNext['Freigabe']]), 'Read messages in a folder the member does not see make no routine, in a released one they do');
check(!isset($openRows[$junk]) && $open(2107)['total'] === 9, 'Suspected spam stays out; nine messages to check: ' . json_encode(array_keys($openRows)));
// Read, the newest no longer stands for the series: the one before it does.
$inbox(2107)->mark($burst[0], true);
$openRows = array_column($open(2107)['rows'], null, 'id');
$openRank = static fn(int $id) => isset($openRows[$id]) ? (int)$openRows[$id]['openrank'] : 0;
check(!isset($openRows[$burst[0]]) && $openRank($burst[1]) === 7 && !isset($openRows[$burst[2]]), 'Once the newest is read, the one before it stands for the series');
// Routine messages stay findable: in the list of the mailbox, among the unread, and in Aufräumen.
$listed = array_map('intval', array_column($inbox(2107)->messages($plant, 1, [], $utc)['rows'], 'id'));
$unread = array_map('intval', array_column($inbox(2107)->messages($plant, 1, ['unread' => true], $utc)['rows'], 'id'));
$series = static fn(string $kind, string $key) => $members($plant . '.' . $kind . '.' . $key, 2107);
// The report of the same series with a document is open to check while unread, so not in its group (read, it is there,
// unticked with the reason: Mail_Model_Inbox::tidyDoubt()).
$bericht = array_column($inbox(2107)->messages(null, 1, ['view' => 'tidy', 'group' => $plant . '.auto.' . hash('sha256', 'from:bericht@anlage.test')], $utc)['rows'], 'tidydoubt', 'id');
check(in_array($routine, $listed, true) && in_array($issue, $unread, true) && $series('auto', hash('sha256', 'from:bericht@anlage.test')) === [$routine] && $bericht === [$routine => null] && $openRank($withFile) === 7
	&& $series('news', hash('sha256', 'list:rundbrief.anlage.test')) === [$issue], 'Routine messages are listed, unread and in the tidy group of their series; the one with a document is open to check: ' . json_encode($bericht));
check(CountingProvider::$calls === $callsBefore && (int)$db->fetchOne('SELECT COUNT(*) FROM mailai WHERE mailboxid = ?', [$plant]) === 1
	&& (int)$db->fetchOne("SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND folder = 'INBOX'", [$plant]) === 13, 'No AI request, nothing moved: the series are judged by what people did');

// --- Aufräumen with candidates to check (M-01, E1): every message once, "Behalten" ----------------------------------------
// 2108 owns "Postkorb" and edits the shared "Zentrale", which 2109 reads. Advertising only the AI recognized (a single
// advertisement, twelve shops with one each) is tidied up in the group of its sender, like newsletters of one list,
// notifications and suspected spam. A doubt (Mail_Model_Inbox::tidyDoubt()) keeps a candidate in its group, to be checked
// with its reason, unticked and no part of "all" or of moving its group: an unclear priority, the deadline of plain
// advertising (the end of an offer?). Advertising that asks for a reply is in none. Older read stock fills more than one page.
foreach ([2108, 2109] as $user) $db->insert('user', ['id' => $user, 'name' => 'Triage ' . $user, 'password' => 'fixture', 'clientid' => 1, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$tray = $box('Postkorb', 'personal', 2108, [2108 => 0]);
$hub = $box('Zentrale', 'shared', null, [2108 => 1, 2109 => 0]);
foreach (['INBOX' => 'inbox', 'Papierkorb' => 'trash'] as $folder => $role) $db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $tray, 'name' => $folder, 'role' => $role, 'pathdelimiter' => '/', 'selectable' => 1, 'created' => $now]);
$in = static fn(string $from, string $subject, int $hours, array $headers = [], bool $seen = false) => $import($tray, $raw($from, $subject, $date($hours), $headers), $seen);
$ad = $in('Möbelhaus <angebot@moebelhaus.test>', 'Sonderangebot Sofa', 3);
$result($ad, 'Werbung');
$letters = [];
for ($i = 1; $i <= 3; $i++) $letters[] = $in('Blatt <news@blatt.test>', "Blatt $i", 10 + $i, ['List-Id: <blatt.test>']);
// Read three times before (archived): a routine list, so its new issues without an AI result go with "all" (VM-63).
for ($i = 1; $i <= 3; $i++) $import($tray, $raw('Blatt <news@blatt.test>', "Blatt früher $i", $date(48 + $i), ['List-Id: <blatt.test>']), true, 'Archiv');
$shops = [];
for ($i = 1; $i <= 12; $i++) { $shops[] = $id = $in("Shop $i <info@shop$i.test>", "Rabatt $i", 20 + $i); $result($id, 'Werbung'); }
$conflicts = [$in('Messe <info@messe.test>', 'Einladung mit Rückmeldung', 4), $in('Agentur <info@agentur.test>', 'Angebot vielleicht wichtig', 5), $in('Blatt <news@blatt.test>', 'Blatt Gewinnspiel bis Freitag', 6, ['List-Id: <blatt.test>'])];
$result($conflicts[0], 'Werbung', 'normal', 'ja');
$result($conflicts[1], 'Werbung', 'unklar');
$result($conflicts[2], 'Werbung', 'normal', 'nein', 'Freitag');
$junkOne = $in('Gewinner <win@gewinn.test>', 'Sie haben gewonnen', 7, ['X-Spam-Flag: YES']);
$asking = $in('Kunde Nord <einkauf@kunde-nord.test>', 'Anfrage Tiefkühlzelle', 2);
$result($asking, 'Angebotsanfrage', 'normal', 'ja', '', 'Angebot erstellen');
$stack = [];
for ($i = 1; $i <= 60; $i++) $stack[] = $in('Verlag Neun <info@verlag9.test>', "Verlag Neun $i", 200 + $i, ['List-Id: <neun.verlag.test>'], true);
for ($i = 1; $i <= 110; $i++) $in('Kollege <kollege@triage.test>', "Notiz $i", 300 + $i, [], true);
$teamOnes = [];
for ($i = 1; $i <= 2; $i++) $teamOnes[] = $import($hub, $raw('Zeitung <news@zeitung.test>', "Zeitung $i", $date(30 + $i), ['List-Id: <zeitung.test>']));
// Read already, so neither stands for its series in the open view: both are candidates to tidy up.
$db->update('mailmessage', ['seenatimport' => 1], ['id IN (?)' => $teamOnes]);
$allPages = static function (int $user, ?int $mailbox, array $filter) use ($inbox, $utc): array {
	$ids = [];
	for ($page = 1, $last = 1; $page <= $last; $page++) { $chunk = $inbox($user)->messages($mailbox, $page, $filter, $utc); $last = $chunk['pages']; $ids = array_merge($ids, array_map('intval', array_column($chunk['rows'], 'id'))); }
	return $ids;
};
$adverts = array_merge([$ad], $shops);
$doubts = [$conflicts[1], $conflicts[2]];
$grouped = array_merge([$junkOne], $letters, $stack, $adverts);
$candidates = array_merge($grouped, $doubts);
$blatt = $tray . '.news.' . hash('sha256', 'list:blatt.test');
$tidyTray = $inbox(2108)->tidy($tray, null, [], $utc);
$trayGroups = array_column($tidyTray['groups'], null, 'id');
check($tidyTray['total'] === 79 && $tidyTray['count'] === 17 && $tidyTray['single'] === 2 && (int)$trayGroups[$blatt]['total'] === 4 && (int)$trayGroups[$tray . '.news.' . hash('sha256', 'from:angebot@moebelhaus.test')]['total'] === 1
	&& (int)$trayGroups[$tray . '.news.' . hash('sha256', 'from:info@shop1.test')]['total'] === 1 && (int)$trayGroups[$tray . '.news.' . hash('sha256', 'from:info@agentur.test')]['total'] === 1,
	'Tidy: the newsletters of one list together, with the advertisement of the list; advertising only the AI recognized in the group of its sender; two to check: ' . json_encode([$tidyTray['total'], $tidyTray['count'], $tidyTray['single']]));
$tidied = $allPages(2108, $tray, ['view' => 'tidy']);
$checkOne = $allPages(2108, $tray, ['view' => 'single']);
sort($tidied);
sort($checkOne);
$expectedTidy = $candidates;
sort($expectedTidy);
$expectedDoubts = $doubts;
sort($expectedDoubts);
check($tidied === $expectedTidy && $checkOne === $expectedDoubts && !array_intersect($tidied, [$conflicts[0], $asking]),
	'Every candidate once in the tidy view, those to check also in its part to check; advertising that asks for a reply, and the request, in none');
$offerTidy = $inbox(2108)->moveOffer($tray, null, ['view' => 'tidy'] + Mail_Model_Inbox::filter([]), $utc);
$offerDoubts = $inbox(2108)->moveOffer($tray, null, ['view' => 'single'] + Mail_Model_Inbox::filter([]), $utc);
$rowsSingle = $inbox(2108)->messages($tray, 1, ['view' => 'single'], $utc)['rows'];
$blattMove = $inbox(2108)->groupMoves($tray, null, [$trayGroups[$blatt]], [], $utc)[$blatt];
check(array_column($rowsSingle, 'tidydoubt', 'id') == [$conflicts[1] => 'unclear', $conflicts[2] => 'deadline'] && array_unique(array_column($rowsSingle, 'tidykind')) === ['news'] && array_unique(array_column($rowsSingle, 'tidybasis')) === ['ai', 'list']
	&& $offerTidy['count'] === 77 && $offerTidy['doubts'] === 2 && array_diff_key($offerDoubts, ['token' => 1]) === array_diff_key($offerTidy, ['token' => 1])
	&& $blattMove['count'] === 3 && $blattMove['doubt'] === [$conflicts[2]] && !in_array($conflicts[2], $blattMove['ids'], true)
	&& Mail_Model_Inbox::filter(['view' => 'single', 'group' => $tray . '.news.' . hash('sha256', 'x')])['group'] === '',
	'To check: each with its reason and kind, no part of "all" or of moving its group, counted apart; its part offers the move of the whole list: ' . json_encode([$offerTidy['count'], $offerTidy['doubts'], $blattMove['count']]));
$firstTidy = $inbox(2108)->tidyFirst($tray, null, [], $utc);
$received = array_column($firstTidy, 'receivedutc');
$byTime = $received;
rsort($byTime);
check(count($firstTidy) === Mail_Model_Inbox::TIDY_FIRST && $received === $byTime && array_map('intval', array_column($firstTidy, 'id')) === [$ad, $conflicts[1], $conflicts[2], $junkOne, ...$letters, ...array_slice($shops, 0, 3)]
	&& array_column($firstTidy, 'tidykind', 'id')[$junkOne] === 'spam' && array_column($firstTidy, 'tidykind', 'id')[$ad] === 'news' && array_column($firstTidy, 'tidydoubt', 'id')[$conflicts[1]] === 'unclear'
	&& array_column($firstTidy, 'tidydoubt', 'id')[$ad] === null, 'The start view: the latest ten to tidy up, each with its kind, those to check with their reason');
$firstRows = array_map('intval', array_column($inbox(2108)->first($tray, null, [], $utc), 'id'));
$rest = $allPages(2108, $tray, Mail_Model_Inbox::rest([], null));
$whole = $allPages(2108, $tray, []);
$together = array_merge($rest, $candidates);
sort($together);
sort($whole);
check(count($rest) === count(array_unique($rest)) && !array_intersect($rest, $candidates) && $together === $whole && count($whole) > 2 * Mail_Model_Inbox::PAGE_SIZE
	&& in_array($asking, $firstRows, true) && !array_intersect($firstRows, $candidates) && array_values(array_intersect($conflicts, $rest)) === [$conflicts[0]],
	'The further messages leave out every candidate on every page; with them they are the whole INBOX; first matters are no candidates');
// Rows per page a device chose (VM-196): the further messages, the tidy view and the open view list the same messages in
// the same order with every size, walked forward and back by the anchors the list links; any other size lists 50.
$walk = static function (int $user, ?int $mailbox, array $filter, int $size) use ($inbox, $utc): array {
	$model = $inbox($user);
	$model->pageSize($size);
	$ids = static fn(array $page): array => array_map('intval', array_column($page['rows'], 'id'));
	$pages = [$model->messages($mailbox, 1, $filter, $utc)];
	while (($last = end($pages))['next'] !== null) $pages[] = $model->messages($mailbox, $last['page'] + 1, $filter, $utc, null, $model->anchor(['after' => $last['next']], $filter));
	$back = [];
	for ($page = end($pages); ; $page = $model->messages($mailbox, $page['page'] - 1, $filter, $utc, null, $page['previous'] !== null ? $model->anchor(['before' => $page['previous']], $filter) : null)) {
		$back = array_merge($ids($page), $back);
		if ($page['page'] === 1) break;
	}
	return ['size' => $model->pageSize(), 'forward' => array_merge(...array_map($ids, $pages)), 'back' => $back, 'rows' => array_map(static fn(array $page) => count($page['rows']), $pages), 'pages' => $pages[0]['pages']];
};
// 100 older notes more make the further messages of the tray longer than a page of 200; removed after these checks.
$extra = [];
for ($i = 1; $i <= 100; $i++) {
	$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => $tray, 'sourcekey' => hash('sha256', 'triage-size-' . $i), 'source' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 1, 'uid' => 90000 + $i,
		'subject' => "Ältere Notiz $i", 'fromname' => 'Kollege', 'fromaddress' => 'kollege@triage.test', 'bodytext' => 'Notiz', 'receivedutc' => gmdate('Y-m-d H:i:s', time() - 3600 * (1000 + $i)),
		'seenatimport' => 1, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/triage-size/' . $i, 'rawsize' => 1, 'rawsha256' => hash('sha256', 'triage-size raw ' . $i), 'created' => $now]);
	$extra[] = (int)$db->lastInsertId();
}
$sizes = [];
foreach ([[2108, $tray, 'rest', Mail_Model_Inbox::rest([], null)], [2108, $tray, 'tidy', ['view' => 'tidy'] + Mail_Model_Inbox::filter([])], [2108, $tray, 'open', ['view' => 'open'] + Mail_Model_Inbox::filter([])],
	[2101, null, 'all inboxes', Mail_Model_Inbox::rest([], null)]] as [$user, $place, $name, $filter]) {
	$listed = $allPages($user, $place, $filter);
	foreach (Mail_Model_Inbox::PAGE_SIZES as $size) {
		$seen = $walk($user, $place, $filter, $size);
		$sizes[$name][$size] = $seen['rows'];
		check($seen['size'] === $size && $seen['forward'] === $listed && $seen['back'] === $listed && $seen['pages'] === max(1, (int)ceil(count($listed) / $size))
			&& !array_filter(array_slice($seen['rows'], 0, -1), static fn(int $count) => $count !== $size), "$size rows per page, $name: every message once, forward and back: " . json_encode([count($listed), $seen['rows']]));
	}
}
check(count($sizes['rest'][200]) > 1, 'The further messages of the tray have more than one page of 200: ' . json_encode($sizes));
// The start view shows a full page of the chosen size without the first matters above it; its next page continues where it
// ends and leaves them out too.
foreach (Mail_Model_Inbox::PAGE_SIZES as $size) {
	$model = $inbox(2108);
	$model->pageSize($size);
	$view = $model->start($tray, null, Mail_Model_Inbox::filter([]), $utc);
	$restFilter = Mail_Model_Inbox::rest(Mail_Model_Inbox::filter([]), null);
	$above = array_map(static fn(array $row) => (int)$row['id'], $view['first']);
	$second = $model->messages($tray, 2, $restFilter, $utc, null, $model->anchor(['after' => $view['list']['next']], $restFilter), $above);
	$listed = array_values(array_diff($allPages(2108, $tray, $restFilter), $above));
	check(array_map('intval', array_column($view['list']['rows'], 'id')) === array_slice($listed, 0, $size) && array_map('intval', array_column($second['rows'], 'id')) === array_slice($listed, $size, $size)
		&& $view['list']['pages'] === (int)ceil(count($listed) / $size) && $view['list']['pages'] > 1, "Start view with $size rows per page and its next page");
}
$db->query('DELETE FROM mailmessage WHERE id IN (' . implode(',', $extra) . ')');
$model = $inbox(2108);
check([$model->pageSize(), $model->pageSize(75), $model->pageSize(0), $model->pageSize(200), $model->pageSize(-50), $model->pageSize(100), $model->pageSize(PHP_INT_MAX)] === [50, 50, 50, 200, 50, 100, 50],
	'Only 50, 100 and 200 rows per page; anything else lists 50');
$restPlace = Mail_Model_Inbox::rest(['q' => 'Sonderangebot'], null);
$restTidy = Mail_Model_Inbox::rest(['view' => 'tidy'], null);
$restFolder = Mail_Model_Inbox::rest([], ['folder' => 'Archiv']);
check(!$restPlace['rest'] && !$restTidy['rest'] && !$restFolder['rest'] && Mail_Model_Inbox::rest(['unread' => true], null)['rest'] === false && Mail_Model_Inbox::filter(['rest' => '1'])['rest'] === false
	&& in_array($ad, $allPages(2108, $tray, $restPlace), true) && in_array($ad, $allPages(2108, null, ['q' => 'Sofa']), true), 'Search, filters, the tidy view and other folders keep every message; the request cannot ask for it');
// "Behalten": out of tidying up with one click, into the further messages, not urgent; it holds when the message is checked
// again; removing the mark makes it a candidate again. A selection shown before a message of it is kept moves nothing.
$offer = $inbox(2108)->moveOffer($tray, null, ['view' => 'tidy'] + Mail_Model_Inbox::filter([]), $utc);
$shownIds = array_map('intval', array_column($firstTidy, 'id'));
$inbox(2108)->flag($ad, 'keep');
$openTray = array_map('intval', array_column($inbox(2108)->messages($tray, 1, ['view' => 'open'], $utc)['rows'], 'id'));
check($inbox(2108)->tidy($tray, null, [], $utc, 0)['total'] === 78 && !in_array($ad, $allPages(2108, $tray, ['view' => 'tidy']), true) && in_array($ad, $allPages(2108, $tray, Mail_Model_Inbox::rest([], null)), true)
	&& !in_array($ad, $openTray, true) && $db->fetchRow('SELECT mark, markby FROM mailmessage WHERE id = ?', [$ad]) == ['mark' => 'keep', 'markby' => 2108], 'Kept: among the further messages, not open, recorded');
$inbox(2108)->flag($letters[0], 'keep');
$moveRequest = static fn(array $more) => $more + ['token' => bin2hex(random_bytes(16)), 'target' => 'trash', 'all' => false, 'upto' => 0, 'digest' => '', 'shown' => [], 'picked' => []];
check(fails(fn() => $inbox(2108)->moveStart($tray, null, ['view' => 'tidy'], $utc, $moveRequest(['all' => true, 'upto' => $offer['upto'], 'digest' => $offer['digest'], 'shown' => $shownIds]))) === 'MAIL_MOVE_CHANGED/0'
	&& fails(fn() => $inbox(2108)->moveStart($tray, null, ['view' => 'tidy'], $utc, $moveRequest(['picked' => [$letters[0], $letters[1]], 'shown' => $shownIds]))) === 'MAIL_MOVE_CHANGED/0'
	&& (int)$db->fetchOne('SELECT COUNT(*) FROM mailmove WHERE mailboxid = ?', [$tray]) === 0, 'A selection shown before keeping moves nothing, all of them or ticked');
$inbox(2108)->flag($letters[0], 'clear');
$db->update('mailai', ['checked' => gmdate('Y-m-d H:i:s'), 'summary' => 'Erneut geprüft'], ['mailmessageid = ?' => $ad]);
check(!in_array($ad, $allPages(2108, $tray, ['view' => 'tidy']), true), 'Checked again with the same result: still kept');
$inbox(2108)->flag($ad, 'clear');
check($inbox(2108)->tidy($tray, null, [], $utc, 0)['total'] === 79 && (int)$inbox(2108)->messages($tray, 1, ['view' => 'tidy'], $utc)['rows'][0]['id'] === $ad, 'Mark removed: to tidy up again');
// A candidate to check goes along with "all" only when ticked by itself (add, or ticked on the page shown), and only while
// it is one of the list the server determines under the lock: any other id, an id twice, one held or kept meanwhile, a
// later one, another location or a user who may not move there moves nothing. Nothing reaches the mail server here.
$allOf = static fn(array $offer, array $more) => $moveRequest($more + ['all' => true, 'upto' => $offer['upto'], 'digest' => $offer['digest'], 'shown' => [], 'picked' => []]);
$offerTidy = $inbox(2108)->moveOffer($tray, null, ['view' => 'tidy'] + Mail_Model_Inbox::filter([]), $utc);
$elsewhere = $import($trip, $raw('Agentur <info@agentur.test>', 'Angebot anderswo', $date(5)));
$result($elsewhere, 'Werbung', 'unklar');
check(fails(fn() => $inbox(2108)->moveStart($tray, null, ['view' => 'tidy'], $utc, $allOf($offerTidy, ['add' => [$junkOne]]))) === 'MAIL_MOVE_CHANGED/0'
	&& fails(fn() => $inbox(2108)->moveStart($tray, null, ['view' => 'tidy'], $utc, $allOf($offerTidy, ['add' => [$conflicts[1], $conflicts[1]]]))) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $inbox(2108)->moveStart($tray, null, ['view' => 'tidy'], $utc, $allOf($offerTidy, ['add' => [$conflicts[1], $teamOnes[0]]]))) === 'MAIL_MOVE_CHANGED/0'
	&& fails(fn() => $inbox(2108)->moveStart($tray, null, ['view' => 'tidy'], $utc, $allOf($offerTidy, ['add' => [$elsewhere]]))) === 'MAIL_MOVE_CHANGED/0'
	&& fails(fn() => $inbox(2108)->moveStart($tray, null, ['view' => 'tidy'], $utc, $allOf($offerTidy, ['add' => [2147483647]]))) === 'MAIL_MOVE_CHANGED/0'
	&& in_array(fails(fn() => $inbox(2108)->moveStart($tray, ['id' => $tray, 'folder' => 'Papierkorb', 'serverremoved' => null], ['view' => 'tidy'], $utc, $allOf($offerTidy, ['add' => [$conflicts[1]]]))), ['MAIL_DENIED/403', 'MAIL_NOT_FOUND/404', 'MAIL_MOVE_CHANGED/0'], true)
	&& fails(fn() => $inbox(2109)->moveStart($tray, null, ['view' => 'tidy'], $utc, $allOf($offerTidy, ['add' => [$conflicts[1]]]))) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $inbox(2109)->moveStart($hub, null, ['view' => 'tidy'], $utc, $allOf($offerTidy, ['add' => [$teamOnes[0]]]))) === 'MAIL_DENIED/403'
	&& fails(fn() => $inbox(2104, 2)->moveStart($tray, null, ['view' => 'tidy'], $utc, $allOf($offerTidy, ['add' => [$conflicts[1]]]))) === 'MAIL_NOT_FOUND/404'
	&& (int)$db->fetchOne('SELECT COUNT(*) FROM mailmove WHERE mailboxid = ?', [$tray]) === 0,
	'Add refused: a clear one, an id twice, a message of another mailbox, one of another mailbox to check, a later or unknown id, another location, a user without the mailbox or without moving there, another tenant');
// Added by its tick: all clear ones but those left out, with exactly the one to check ticked (add, or ticked on the page
// shown); the other stays. The request only (Mail_Service_Move runs it later): its job is removed again here.
$job = $inbox(2108)->moveStart($tray, null, ['view' => 'tidy'], $utc, $allOf($offerTidy, ['except' => [$junkOne], 'add' => [$conflicts[1]]]));
$items = array_map('intval', $db->fetchCol('SELECT mailmessageid FROM mailmoveitem WHERE moveid = ?', [$job['job']]));
$ticked = $inbox(2108)->moveStart($tray, null, ['view' => 'tidy'], $utc, $allOf($offerTidy, ['shown' => [$conflicts[2], $ad], 'picked' => [$conflicts[2]]]));
$tickedItems = array_map('intval', $db->fetchCol('SELECT mailmessageid FROM mailmoveitem WHERE moveid = ?', [$ticked['job']]));
foreach ([$job['job'], $ticked['job']] as $id) { $db->delete('mailmoveitem', ['moveid = ?' => $id]); $db->delete('mailmove', ['id = ?' => $id]); }
check(count($items) === 77 && in_array($conflicts[1], $items, true) && !in_array($conflicts[2], $items, true) && !in_array($junkOne, $items, true)
	&& count($tickedItems) === 77 && in_array($conflicts[2], $tickedItems, true) && !in_array($conflicts[1], $tickedItems, true) && !in_array($ad, $tickedItems, true),
	'A candidate to check goes along only when ticked by itself, the other stays: ' . json_encode([count($items), count($tickedItems)]));
// Held meanwhile (the AI asks for a reply now), or kept: the list changed, nothing moves, also when it is not added.
$db->update('mailai', ['reply' => 'ja'], ['mailmessageid = ?' => $conflicts[1]]);
check(fails(fn() => $inbox(2108)->moveStart($tray, null, ['view' => 'tidy'], $utc, $allOf($offerTidy, ['add' => [$conflicts[1]]]))) === 'MAIL_MOVE_CHANGED/0'
	&& fails(fn() => $inbox(2108)->moveStart($tray, null, ['view' => 'tidy'], $utc, $allOf($offerTidy, []))) === 'MAIL_MOVE_CHANGED/0'
	&& $inbox(2108)->tidy($tray, null, [], $utc, 0)['single'] === 1, 'Held meanwhile: nothing moves');
$db->update('mailai', ['reply' => 'nein'], ['mailmessageid = ?' => $conflicts[1]]);
$inbox(2108)->flag($conflicts[2], 'keep');
check(fails(fn() => $inbox(2108)->moveStart($tray, null, ['view' => 'tidy'], $utc, $allOf($offerTidy, ['add' => [$conflicts[2]]]))) === 'MAIL_MOVE_CHANGED/0'
	&& (int)$db->fetchOne('SELECT COUNT(*) FROM mailmove WHERE mailboxid = ?', [$tray]) === 0, 'Kept meanwhile: nothing moves');
$inbox(2108)->flag($conflicts[2], 'clear');
foreach (['mailmessagelinklog', 'mailmessagelink', 'mailmessageuser', 'mailmessagesource', 'mailattachment', 'mailai'] as $table) $db->delete($table, ['mailmessageid = ?' => $elsewhere]);
$db->delete('mailmessage', ['id = ?' => $elsewhere]);
// Rights: the shared mailbox's editor keeps, its reader, a non-member and another tenant cannot; the reader still sees them.
check(fails(fn() => $inbox(2109)->flag($teamOnes[0], 'keep')) === 'MAIL_DENIED/403' && fails(fn() => $inbox(2106)->flag($teamOnes[0], 'keep')) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $inbox(2104, 2)->flag($ad, 'keep')) === 'MAIL_NOT_FOUND/404' && fails(fn() => $inbox(2109)->flag($ad, 'keep')) === 'MAIL_NOT_FOUND/404'
	&& $db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid IN (?, ?) AND mark IS NOT NULL', [$tray, $hub]) == 0, 'Keep refused: reader, non-member, other tenant, foreign personal mailbox');
check(array_map('intval', array_column($inbox(2109)->tidyFirst($hub, null, [], $utc), 'id')) === $teamOnes && $inbox(2109)->moveOffer($hub, null, ['view' => 'tidy'] + Mail_Model_Inbox::filter([]), $utc) === null,
	'The reader sees the shared candidates, without moving them');
$inbox(2108)->flag($teamOnes[0], 'keep');
check(array_map('intval', array_column($inbox(2109)->tidyFirst($hub, null, [], $utc), 'id')) === [$teamOnes[1]], 'Kept by an editor of the shared mailbox: for its members');
// The membership withdrawn between showing and keeping: refused at execution.
$db->delete('mailboxuser', ['mailboxid = ?' => $hub, 'userid = ?' => 2108]);
check(fails(fn() => $inbox(2108)->flag($teamOnes[1], 'keep')) === 'MAIL_NOT_FOUND/404', 'Membership withdrawn: refused');
$db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $hub, 'userid' => 2108, 'canwork' => 1, 'created' => $now]);
$db->update('mailmessage', ['mark' => null, 'markby' => null, 'marked' => null], ['mailboxid = ?' => $hub]);
// A series of which a person kept a message is no routine: its next unread message is one to check again.
$nextIssue = $in('Verlag Neun <info@verlag9.test>', 'Verlag Neun neu', 1, ['List-Id: <neun.verlag.test>']);
$openIds = static fn() => array_map('intval', array_column($inbox(2108)->messages($tray, 1, ['view' => 'open'], $utc)['rows'], 'id'));
$routineBefore = !in_array($nextIssue, $openIds(), true);
$inbox(2108)->flag($stack[0], 'keep');
check($routineBefore && in_array($nextIssue, $openIds(), true), 'Kept one of a routine series: its next message is to check');
$inbox(2108)->flag($stack[0], 'clear');
// "Alle behalten" for a whole group (P4): exactly the messages the page counted, those to check too (keeping moves nothing),
// each marked and logged in one transaction; a changed group keeps nothing; undo removes only the marks the user set and
// may still set.
$zeitung = $hub . '.news.' . hash('sha256', 'list:zeitung.test');
$groupFilter = static fn(string $group) => ['view' => 'tidy', 'group' => $group] + Mail_Model_Inbox::filter([]);
$keeps = $inbox(2108)->groupKeeps($tidyTray['groups'], [], $utc);
$keep = $keeps[$blatt];
$marks = static fn(int $box) => (int)$db->fetchOne("SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND mark IS NOT NULL", [$box]);
$keepLogs = static fn() => (int)$db->fetchOne("SELECT COUNT(*) FROM mailfollowlog WHERE mailboxid IN (?, ?) AND action = 'mark'", [$tray, $hub]);
$logsBefore = $keepLogs();
$blattAll = [...$letters, $conflicts[2]];
sort($blattAll);
check(array_keys($keep) === ['count', 'upto', 'digest'] && $keep['count'] === 4 && $keep['upto'] === max($blattAll) && count($keeps) === count($tidyTray['groups'])
	&& $inbox(2109)->groupKeeps($inbox(2109)->tidy($hub, null, [], $utc)['groups'], [], $utc) === [] && isset($inbox(2108)->groupKeeps($inbox(2108)->tidy($hub, null, [], $utc)['groups'], [], $utc)[$zeitung]),
	'Keep offered per group with its number and digest, no ids; not to the reader of the shared mailbox, to its editor');
check(fails(fn() => $inbox(2108)->keepGroup($groupFilter($blatt), $utc, $keep['upto'], str_repeat('0', 64))) === 'MAIL_KEEP_CHANGED/0'
	&& fails(fn() => $inbox(2108)->keepGroup(['view' => 'tidy', 'group' => ''] + Mail_Model_Inbox::filter([]), $utc, $keep['upto'], $keep['digest'])) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $inbox(2108)->keepGroup(['view' => 'single', 'group' => $blatt] + Mail_Model_Inbox::filter([]), $utc, $keep['upto'], $keep['digest'])) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $inbox(2109)->keepGroup($groupFilter($zeitung), $utc, max($teamOnes), $keep['digest'])) === 'MAIL_DENIED/403'
	&& fails(fn() => $inbox(2106)->keepGroup($groupFilter($blatt), $utc, $keep['upto'], $keep['digest'])) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $inbox(2104, 2)->keepGroup($groupFilter($blatt), $utc, $keep['upto'], $keep['digest'])) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $inbox(2101)->keepGroup($groupFilter($blatt), $utc, $keep['upto'], $keep['digest'])) === 'MAIL_NOT_FOUND/404'
	&& $marks($tray) === 0 && $marks($hub) === 0 && $keepLogs() === $logsBefore, 'Refused: another digest, no group, another view, reader, non-member, other tenant, other owner; nothing marked');
// Meanwhile one of the group is marked "Doch wichtig": the group changed, nothing is kept; a later arrival is no part.
$inbox(2108)->flag($letters[1], 'important');
check(fails(fn() => $inbox(2108)->keepGroup($groupFilter($blatt), $utc, $keep['upto'], $keep['digest'])) === 'MAIL_KEEP_CHANGED/0' && $marks($tray) === 1, 'Changed meanwhile: nothing kept');
$inbox(2108)->flag($letters[1], 'clear');
$lateIssue = $in('Blatt <news@blatt.test>', 'Blatt spät', 0, ['List-Id: <blatt.test>']);
$logsBefore = $keepLogs();
$kept = $inbox(2108)->keepGroup($groupFilter($blatt), $utc, $keep['upto'], $keep['digest']);
sort($kept);
check($kept === $blattAll && $db->fetchPairs("SELECT id, CONCAT(mark, ':', markby) FROM mailmessage WHERE id IN (" . implode(',', $blattAll) . ')') == array_fill_keys($blattAll, 'keep:2108')
	&& $db->fetchOne('SELECT mark FROM mailmessage WHERE id = ?', [$lateIssue]) === null && $keepLogs() === $logsBefore + 4
	&& !array_intersect($blattAll, $allPages(2108, $tray, ['view' => 'tidy'])) && !array_diff($blattAll, $allPages(2108, $tray, Mail_Model_Inbox::rest([], null))),
	'Kept: exactly the four the page counted, the one to check too, logged, among the further messages; the later arrival is no part');
check(fails(fn() => $inbox(2108)->keepGroup($groupFilter($blatt), $utc, $keep['upto'], $keep['digest'])) === 'MAIL_KEEP_CHANGED/0', 'A second click keeps nothing more');
// Undo: only marks this user set; another user's mark on one of them and the late issue stay.
$db->update('mailmessage', ['markby' => 2101], ['id = ?' => $letters[2]]);
$logsBefore = $keepLogs();
check($inbox(2109)->unkeep($blattAll) === 0 && $inbox(2108)->unkeep([...$blattAll, $lateIssue, 2147483647, -1]) === 3 && $db->fetchOne('SELECT mark FROM mailmessage WHERE id = ?', [$letters[2]]) === 'keep'
	&& $db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE id IN (?, ?, ?) AND mark IS NULL', [$letters[0], $letters[1], $conflicts[2]]) == 3 && $keepLogs() === $logsBefore + 3 && $inbox(2108)->unkeep([]) === 0,
	'Undo: only the own marks, logged; another user and other ids untouched');
$db->update('mailmessage', ['mark' => null, 'markby' => null, 'marked' => null], ['id = ?' => $letters[2]]);
// The membership withdrawn after keeping in the shared mailbox: undo removes nothing there.
$teamKeep = $inbox(2108)->groupKeeps($inbox(2108)->tidy($hub, null, [], $utc)['groups'], [], $utc)[$zeitung];
$teamKept = $inbox(2108)->keepGroup($groupFilter($zeitung), $utc, $teamKeep['upto'], $teamKeep['digest']);
$db->update('mailboxuser', ['canwork' => 0], ['mailboxid = ?' => $hub, 'userid = ?' => 2108]);
check(count($teamKept) === 2 && $inbox(2108)->unkeep($teamKept) === 0 && $marks($hub) === 2, 'Edit permission withdrawn: undo removes nothing');
$db->update('mailboxuser', ['canwork' => 1], ['mailboxid = ?' => $hub, 'userid = ?' => 2108]);
check($inbox(2108)->unkeep($teamKept) === 2 && $marks($hub) === 0 && $marks($tray) === 0, 'With the permission back: undone');
// The late issue is removed with its rows that keep a message (source, user state), as an imported one has them.
foreach (['mailmessagelinklog', 'mailmessagelink', 'mailmessageuser', 'mailmessagesource', 'mailattachment'] as $table) $db->delete($table, ['mailmessageid = ?' => $lateIssue]);
$db->delete('mailmessage', ['id = ?' => $lateIssue]);
check(CountingProvider::$calls === $callsBefore && (int)$db->fetchOne("SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND folder NOT IN ('INBOX', 'Archiv')", [$tray]) === 0, 'No AI request, nothing moved by keeping or listing');

// --- Reasons, known contacts and "Zum Aufräumen" (M-02a) ---------------------------------------------------------------
// Each suggestion names its basis, each message that looks like mass mail and is not suggested names why, in the order of
// the rules, and each candidate to check names its doubt. Notifications and lists of a known contact stay to check until a
// check or a person decides; that the sender is a contact is named only to users who may see contacts. A person marks a single message to tidy up: that overrides
// headers, files and the AI result, never work on it, an assignment or a matter, and only for those who may mark.
$rowsOf = static function (int $user, int $mailbox, array $filter) use ($inbox, $utc): array {
	$rows = [];
	for ($page = 1, $last = 1; $page <= $last; $page++) { $chunk = $inbox($user)->messages($mailbox, $page, $filter, $utc); $last = $chunk['pages']; foreach ($chunk['rows'] as $row) $rows[(int)$row['id']] = $row; }
	return $rows;
};
$holds = static fn(int $user, int $mailbox) => array_column($rowsOf($user, $mailbox, Mail_Model_Inbox::rest([], null)), 'tidyhold', 'id');
$basis = static fn(int $user, int $mailbox) => array_column($rowsOf($user, $mailbox, ['view' => 'tidy']), 'tidybasis', 'id');
$doubtsOf = static fn(int $user, int $mailbox) => array_filter(array_column($rowsOf($user, $mailbox, ['view' => 'tidy']), 'tidydoubt', 'id'));
$callsBefore = CountingProvider::$calls;
$note = (int)$db->fetchOne("SELECT id FROM mailmessage WHERE mailboxid = ? AND subject = 'Notiz 1'", [$tray]);
// Read, so the notification and the newsletter with a file are to tidy up, not open (unread they are open to check only).
$notice = $in('Shop System <system@shop.test>', 'Versand bestätigt', 8, ['Auto-Submitted: auto-generated'], true);
$unsub = $in('Portal <info@portal.test>', 'Neuigkeiten', 9, ['List-Unsubscribe: <https://portal.test/u>']);
$filed = $import($tray, $raw('Blatt <news@blatt.test>', 'Blatt mit Beilage', $date(9), ['List-Id: <blatt.test>'], 'Text', true), true);
$queued = $in('Blatt <news@blatt.test>', 'Blatt Sonderheft', 9, ['List-Id: <blatt.test>']);
$result($queued, '', 'normal', 'nein', '', '', 'queued');
$tidyBasis = $basis(2108, $tray);
$restHolds = $holds(2108, $tray);
$tidyDoubts = $doubtsOf(2108, $tray);
check($tidyBasis[$ad] === 'ai' && $tidyBasis[$junkOne] === 'spam' && $tidyBasis[$letters[0]] === 'list' && $tidyBasis[$notice] === 'auto' && $tidyBasis[$filed] === 'list', 'Each suggestion names its basis: ' . json_encode([$tidyBasis[$ad], $tidyBasis[$notice]]));
check($restHolds[$conflicts[0]] === 'reply' && $restHolds[$unsub] === 'unsub' && $restHolds[$queued] === 'pending' && $restHolds[$asking] === null && $restHolds[$note] === null
	&& !array_intersect_key($restHolds, array_flip([$ad, $conflicts[1], $conflicts[2], $filed])), 'Why mass mail is not suggested: ' . json_encode(array_intersect_key($restHolds, array_flip([...$conflicts, $unsub, $filed, $queued]))));
// A notification of a series never read before is not checked yet: its headers alone decide nothing (VM-63).
check($tidyDoubts == [$conflicts[1] => 'unclear', $conflicts[2] => 'deadline', $filed => 'document', $notice => 'unchecked'], 'Why a candidate is to check: ' . json_encode($tidyDoubts));
$inbox(2108)->flag($letters[1], 'keep');
check($holds(2108, $tray)[$letters[1]] === 'keep', 'Kept: named as the reason');
$inbox(2108)->flag($letters[1], 'clear');
// Known contacts of the tenant, also through a contact person and in another case; a deleted address and one of another
// tenant are none; suspected spam stays spam.
$db->insert('contact', ['catid' => 0, 'clientid' => 1, 'contactid' => 92001, 'name1' => 'Kälte Partner GmbH', 'deleted' => 0]);
$partner = (int)$db->lastInsertId();
$db->insert('contactperson', ['parentid' => $partner, 'module' => 'contacts', 'controller' => 'contact', 'firstname' => 'Paula', 'lastname' => 'Partner', 'clientid' => 1, 'deleted' => 0]);
$person = (int)$db->lastInsertId();
$db->insert('contact', ['catid' => 0, 'clientid' => 2, 'contactid' => 92002, 'name1' => 'Fremd GmbH', 'deleted' => 0]);
$foreignContact = (int)$db->lastInsertId();
foreach ([['contact', $partner, 'news@partner.test', 1, 0], ['contactperson', $person, 'paula@partner.test', 1, 0], ['contact', $partner, 'alt@partner.test', 1, 1], ['contact', $foreignContact, 'fremd@partner.test', 2, 0]] as [$controller, $parent, $address, $client, $deleted])
	$db->insert('email', ['module' => 'contacts', 'controller' => $controller, 'parentid' => $parent, 'email' => $address, 'password' => 'fixture', 'clientid' => $client, 'deleted' => $deleted]);
$partnerNews = $in('Kälte Partner <news@partner.test>', 'Partner News', 2, ['List-Id: <partner.test>']);
$partnerAuto = $in('Paula Partner <Paula@Partner.test>', 'Abwesend', 2, ['Auto-Submitted: auto-replied']);
$oldAddress = $in('Alt <alt@partner.test>', 'Alte Liste', 2, ['List-Id: <alt.partner.test>']);
$foreignList = $in('Fremd <fremd@partner.test>', 'Fremde Liste', 2, ['List-Id: <fremd.partner.test>']);
$partnerSpam = $in('Kälte Partner <news@partner.test>', 'Gewinn', 2, ['X-Spam-Flag: YES']);
$tidyBasis = $basis(2108, $tray);
$tidyDoubts = $doubtsOf(2108, $tray);
$openRows = $rowsOf(2108, $tray, ['view' => 'open']);
$unreadOnes = [$partnerNews, $partnerAuto, $oldAddress, $foreignList];
check(!array_intersect_key($tidyBasis, array_flip($unreadOnes)) && $tidyBasis[$partnerSpam] === 'spam' && !isset($tidyDoubts[$partnerSpam]) && !isset($openRows[$partnerSpam])
	&& array_map(static fn(int $id) => (int)($openRows[$id]['openrank'] ?? 0), $unreadOnes) === [7, 7, 7, 7],
	'Unread, a known contact\'s list and notification and the new lists are open to check only, in no group; spam is clear and not open');
check($openRows[$partnerNews]['knowncontact'] === 'hidden' && $openRows[$partnerNews]['seriesgroup'] === null, 'To check; without the contact permission the contact is not named');
// Read, they are in their groups, to check before a check; deleted and foreign addresses are no contact (new lists: not
// checked yet, VM-63).
$seenBy = static fn(array $ids, int $seen) => array_map(static fn(int $id) => $db->query('INSERT INTO mailmessageuser (clientid, mailmessageid, userid, seen, modified) VALUES (1, ?, 2108, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE seen = VALUES(seen)', [$id, $seen]), $ids);
$seenBy($unreadOnes, 1);
$tidyBasis = $basis(2108, $tray);
$tidyDoubts = $doubtsOf(2108, $tray);
$seenBy($unreadOnes, 0);
check($tidyBasis[$partnerNews] === 'list' && $tidyBasis[$partnerAuto] === 'auto' && $tidyBasis[$oldAddress] === 'list' && $tidyBasis[$foreignList] === 'list'
	&& array_map(static fn(int $id) => $tidyDoubts[$id] ?? null, $unreadOnes) === ['unchecked', 'unchecked', 'unchecked', 'unchecked'],
	'Read: a known contact\'s list and notification and the new lists are in their groups, to check: ' . json_encode([$tidyBasis, $tidyDoubts]));
$db->insert('permission', ['userid' => 2108, 'clientid' => 1, 'deleted' => 0, 'contacts' => json_encode(['contact' => ['view']])]);
$openRows = $rowsOf(2108, $tray, ['view' => 'open']);
$seenBy([$partnerNews], 1);
$contactDoubt = $doubtsOf(2108, $tray)[$partnerNews] ?? null;
$seenBy([$partnerNews], 0);
check($contactDoubt === 'contact' && $inbox(2108)->tidyState($inbox(2108)->message($partnerAuto))['doubt'] === 'contact' && $openRows[$partnerNews]['knowncontact'] === 'contact' && $openRows[$partnerAuto]['knowncontact'] === 'contact',
	'With the contact permission the reason names the known contact');
$result($partnerNews, 'Werbung');
$result($partnerAuto, 'Sonstiges');
$tidyBasis = $basis(2108, $tray);
$openRows = $rowsOf(2108, $tray, ['view' => 'open']);
check($tidyBasis[$partnerNews] === 'list' && $tidyBasis[$partnerAuto] === 'auto' && !isset($doubtsOf(2108, $tray)[$partnerNews]) && !isset($openRows[$partnerNews])
	&& $doubtsOf(2108, $tray)[$partnerAuto] === 'notadvert' && !isset($openRows[$partnerAuto]),
	'Checked: advertising is clear like any other; no advertising stays to check before tidying up, no open matter (VM-63)');
// "Zum Aufräumen": a reply asked for, an attachment, a plain note; the open view no longer lists them; removing the mark
// restores the rule.
foreach ([$conflicts[0], $filed, $asking] as $id) $inbox(2108)->flag($id, 'tidy');
$tidyRows = $rowsOf(2108, $tray, ['view' => 'tidy']);
$openIds = array_keys($rowsOf(2108, $tray, ['view' => 'open']));
check($tidyRows[$conflicts[0]]['tidybasis'] === 'manual' && $tidyRows[$conflicts[0]]['tidykind'] === 'news' && $tidyRows[$filed]['tidybasis'] === 'manual' && $tidyRows[$filed]['tidydoubt'] === null && $tidyRows[$asking]['tidykind'] === 'news'
	&& !array_intersect([$conflicts[0], $asking], $openIds) && $db->fetchRow('SELECT mark, markby FROM mailmessage WHERE id = ?', [$asking]) == ['mark' => 'tidy', 'markby' => 2108]
	&& $db->fetchOne("SELECT value FROM mailfollowlog WHERE mailmessageid = ? AND action = 'mark' ORDER BY id DESC LIMIT 1", [$asking]) === 'tidy', 'Marked to tidy up: suggested by hand, nothing open, logged');
$state = $inbox(2108)->tidyState($inbox(2108)->message($asking));
check($state == ['kind' => 'news', 'basis' => 'manual', 'doubt' => null, 'unclear' => [], 'hold' => null, 'markable' => true] && $inbox(2108)->tidyState($inbox(2108)->message($conflicts[1])) == ['kind' => 'news', 'basis' => 'ai', 'doubt' => 'unclear', 'unclear' => ['priority'], 'hold' => null, 'markable' => true]
	&& $inbox(2108)->tidyState($inbox(2108)->message($note)) == ['kind' => null, 'basis' => null, 'doubt' => null, 'unclear' => [], 'hold' => null, 'markable' => true], 'The message page knows kind, basis, doubt and reason: ' . json_encode($state));
$inbox(2108)->flag($asking, 'clear');
check(!isset($rowsOf(2108, $tray, ['view' => 'tidy'])[$asking]) && in_array($asking, array_keys($rowsOf(2108, $tray, ['view' => 'open'])), true), 'Mark removed: open again, not suggested');
// Work on a message, an assignment and a matter keep it, whatever the mark; the reasons say so.
$db->update('mailmessage', ['workstate' => 'progress', 'workuserid' => 2108, 'workby' => 2108], ['id = ?' => $teamOnes[1]]);
$inbox(2108)->flag($teamOnes[1], 'tidy');
$db->insert('mailmessagelink', ['clientid' => 1, 'mailmessageid' => $letters[2], 'targettype' => 'contact', 'targetclientid' => 1, 'targetid' => $partner, 'created' => $now, 'createdby' => 2108]);
$inbox(2108)->flag($letters[2], 'tidy');
check(!isset($rowsOf(2108, $hub, ['view' => 'tidy'])[$teamOnes[1]]) && $holds(2108, $hub)[$teamOnes[1]] === 'work' && $inbox(2108)->tidyState($inbox(2108)->message($teamOnes[1]))['hold'] === 'work'
	&& !isset($rowsOf(2108, $tray, ['view' => 'tidy'])[$letters[2]]) && $holds(2108, $tray)[$letters[2]] === 'link', 'Work and an assignment outweigh the tidy mark');
check(in_array('work', Mail_Model_Inbox::TIDY_BOUND, true) && in_array('link', Mail_Model_Inbox::TIDY_BOUND, true) && in_array('matter', Mail_Model_Inbox::TIDY_BOUND, true), 'Bound reasons offer no tidy mark');
// Rights: the reader of the shared mailbox and other tenants cannot mark; the reader's page offers nothing.
check(fails(fn() => $inbox(2109)->flag($teamOnes[0], 'tidy')) === 'MAIL_DENIED/403' && fails(fn() => $inbox(2104, 2)->flag($note, 'tidy')) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $inbox(2106)->flag($note, 'tidy')) === 'MAIL_NOT_FOUND/404' && $db->fetchOne('SELECT mark FROM mailmessage WHERE id = ?', [$note]) === null
	&& $inbox(2109)->tidyState($inbox(2109)->message($teamOnes[0]))['markable'] === false, 'Tidy mark refused: reader, other tenant, foreign mailbox');
$db->delete('mailmessagelink', ['mailmessageid = ?' => $letters[2]]);
$db->update('mailmessage', ['workstate' => null, 'workuserid' => null, 'workby' => null, 'mark' => null, 'markby' => null, 'marked' => null], ['id IN (?)' => [$teamOnes[1], $letters[2], $conflicts[0], $filed]]);
$db->delete('permission', ['userid = ?' => 2108]);
// Only active protection (M-02a-1b): a long summary or next step the AI left out keeps nothing, a deadline it left out is
// to check until a person confirms or removes it. A matter emptied again (its row and history stay) keeps nothing; a need, a day a
// person confirmed, a follow-up of the team and an own reminder keep the message.
$follow = static function (int $message, array $values, int $user = 0) use ($db, $tray, $now): void {
	$db->insert('mailfollow', $values + ['clientid' => 1, 'mailboxid' => $tray, 'mailmessageid' => $message, 'userid' => $user, 'deadlineset' => 0, 'revision' => 2, 'changedby' => 2108, 'changed' => $now]);
};
$messe = [];
foreach (['long', 'lost', 'emptied', 'removed', 'need', 'day', 'followup', 'own', 'answer'] as $i => $name) {
	$messe[$name] = $in('Messeforum <info@messeforum-reisen.test>', "Delegationsreise $i", 4);
	$result($messe[$name], 'Werbung', 'normal', $name === 'answer' ? 'ja' : 'nein', $name === 'removed' ? 'Anmeldung bis Freitag' : '');
}
$db->update('mailai', ['summary' => '', 'nextstep' => null, 'omitted' => 'summary,nextstep'], ['mailmessageid = ?' => $messe['long']]);
$db->update('mailai', ['omitted' => 'summary,deadline'], ['mailmessageid = ?' => $messe['lost']]);
$follow($messe['emptied'], ['need' => null, 'followup' => null]);
$follow($messe['removed'], ['deadlineset' => 1, 'deadline' => null]);
$follow($messe['need'], ['need' => 'reply']);
$follow($messe['day'], ['deadlineset' => 1, 'deadline' => '2027-01-15']);
$follow($messe['followup'], ['followup' => '2027-01-08']);
$follow($messe['own'], ['followup' => '2027-01-09'], 2108);
$follow($messe['answer'], ['need' => null]);
$tidyBasis = $basis(2108, $tray);
$restHolds = $holds(2108, $tray);
$tidyDoubts = $doubtsOf(2108, $tray);
check(($tidyBasis[$messe['long']] ?? null) === 'ai' && ($tidyBasis[$messe['emptied']] ?? null) === 'ai' && ($tidyBasis[$messe['removed']] ?? null) === 'ai'
	&& !array_intersect_key($tidyDoubts, array_flip([$messe['long'], $messe['emptied'], $messe['removed']])),
	'A long part left out, an emptied matter and a deadline a person removed keep nothing and leave no doubt: ' . json_encode(array_intersect_key($restHolds, array_flip($messe))));
check(($tidyDoubts[$messe['lost']] ?? null) === 'omitted' && !isset($restHolds[$messe['lost']]) && $restHolds[$messe['need']] === 'matter' && $restHolds[$messe['day']] === 'matter' && $restHolds[$messe['followup']] === 'matter'
	&& $restHolds[$messe['own']] === 'matter' && $restHolds[$messe['answer']] === 'reply', 'A deadline left out is to check, active matters still keep the message: ' . json_encode(array_intersect_key($restHolds, array_flip($messe))));
$openRows = $rowsOf(2108, $tray, ['view' => 'open']);
check(!isset($openRows[$messe['lost']]) && !isset($openRows[$messe['long']]), 'The deadline left out of advertising is to check under "Aufräumen" only, never open as well (C)');
// The person decides on the deadline: removed, the message is suggested; confirmed, it is a matter.
$follow($messe['lost'], ['deadlineset' => 1, 'deadline' => null]);
check(($basis(2108, $tray)[$messe['lost']] ?? null) === 'ai' && !isset($doubtsOf(2108, $tray)[$messe['lost']]), 'Deadline left out and removed by a person: suggested, nothing to check');
$db->update('mailfollow', ['deadline' => '2027-01-20'], ['mailmessageid = ?' => $messe['lost']]);
check($holds(2108, $tray)[$messe['lost']] === 'matter', 'Deadline left out and confirmed by a person: kept as a matter');
// An emptied matter binds no mark: the message asking for a reply can be marked to tidy up by hand.
check($inbox(2108)->tidyState($inbox(2108)->message($messe['answer'])) == ['kind' => null, 'basis' => null, 'doubt' => null, 'unclear' => [], 'hold' => 'reply', 'markable' => true], 'Emptied matter: the reason is the reply');
$inbox(2108)->flag($messe['answer'], 'tidy');
check(($basis(2108, $tray)[$messe['answer']] ?? null) === 'manual', 'Emptied matter: marked to tidy up by hand');
check((int)$db->fetchOne('SELECT COUNT(*) FROM mailfollow WHERE mailmessageid IN (' . implode(',', array_map('intval', $messe)) . ')') === 8, 'The rows and their history stay (no row for the long summary)');
// Advertising with a deadline (E1b P1/P2): every AI advertisement that asks for no reply and is not urgent, also where the
// AI left reply or urgency unclear, is suggested for tidying; its deadline no person confirmed is a doubt that names what
// is unclear ("Frist genannt – Aktionsende? · Dringlichkeit unklar"), never part of "all" or of moving its group. A reply
// asked for, urgency and a deadline a person confirmed keep it out as before; a list mail of another category with a
// deadline too. From the stored results alone, without a new AI request.
$offers = $box('Aktionen', 'personal', 2108, [2108 => 0]);
foreach (['INBOX' => 'inbox', 'Papierkorb' => 'trash'] as $folder => $role) $db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $offers, 'name' => $folder, 'role' => $role, 'pathdelimiter' => '/', 'selectable' => 1, 'created' => $now]);
$matrix = $expected = [];
foreach (['nein', 'unklar', 'ja'] as $reply) foreach (['normal', 'unklar', 'dringend'] as $priority) foreach (['none', 'open', 'confirmed'] as $deadline) {
	$key = "$reply/$priority/$deadline";
	$matrix[$key] = $id = $import($offers, $raw('Aktion <info@aktion.test>', "Aktion $key", $date(3)));
	$result($id, 'Werbung', $priority, $reply, $deadline === 'none' ? '' : 'nur bis 31.12.');
	if ($deadline === 'confirmed') $db->insert('mailfollow', ['clientid' => 1, 'mailboxid' => $offers, 'mailmessageid' => $id, 'userid' => 0, 'deadlineset' => 1, 'deadline' => '2027-01-15', 'revision' => 2, 'changedby' => 2108, 'changed' => $now]);
	$unclear = array_keys(array_filter(['reply' => $reply === 'unklar', 'priority' => $priority === 'unklar']));
	$expected[$key] = match (true) {
		// A deadline a person confirmed is a matter, named before urgency and a reply (holds()).
		$deadline === 'confirmed' => ['hold' => 'matter'], $priority === 'dringend' => ['hold' => 'urgent'], $reply === 'ja' => ['hold' => 'reply'],
		$deadline === 'open' => ['doubt' => 'deadline', 'unclear' => $unclear], default => $unclear ? ['doubt' => 'unclear', 'unclear' => $unclear] : ['doubt' => null, 'unclear' => []],
	};
}
$listOther = $import($offers, $raw('Blatt <news@blatt.test>', 'Blatt Messe bis Freitag', $date(3), ['List-Id: <blatt.test>']));
$result($listOther, 'Sonstiges', 'normal', 'nein', 'bis Freitag');
$listAdvert = $import($offers, $raw('Blatt <news@blatt.test>', 'Blatt Rabatt bis Freitag', $date(3), ['List-Id: <blatt.test>']));
$result($listAdvert, 'Werbung', 'unklar', 'nein', 'bis Freitag');
$tidyRows = $rowsOf(2108, $offers, ['view' => 'tidy']);
$restHolds = $holds(2108, $offers);
$seen = [];
foreach ($matrix as $key => $id) {
	$seen[$key] = isset($expected[$key]['hold']) ? ['hold' => $restHolds[$id] ?? null] + (isset($tidyRows[$id]) ? ['listed' => true] : [])
		: (isset($tidyRows[$id]) ? ['doubt' => $tidyRows[$id]['tidydoubt'], 'unclear' => $tidyRows[$id]['tidyunclear']] : ['missing' => true]);
}
check($seen === $expected, 'Reply × urgency × deadline of advertising: suggested with its doubt, or kept by its hold: ' . json_encode(array_filter($seen, fn($value, $key) => $value !== $expected[$key], ARRAY_FILTER_USE_BOTH)));
check(($restHolds[$listOther] ?? null) === 'deadline' && !isset($tidyRows[$listOther]) && $tidyRows[$listAdvert]['tidydoubt'] === 'deadline' && $tidyRows[$listAdvert]['tidyunclear'] === ['priority'] && $tidyRows[$listAdvert]['tidybasis'] === 'list',
	'A list mail of another category with a deadline stays kept; one the AI found advertising is to check like it');
$state = $inbox(2108)->tidyState($inbox(2108)->message($matrix['unklar/unklar/open']));
check($state == ['kind' => 'news', 'basis' => 'ai', 'doubt' => 'deadline', 'unclear' => ['reply', 'priority'], 'hold' => null, 'markable' => true]
	&& $inbox(2108)->tidyState($inbox(2108)->message($matrix['nein/normal/none']))['unclear'] === [] && $inbox(2108)->tidyState($inbox(2108)->message($matrix['unklar/normal/confirmed']))['hold'] === 'matter',
	'The message page names the same doubt and what is unclear: ' . json_encode($state));
// No double handling (C): advertising the AI asks nothing for is open nowhere, also with its deadline or an unclear field,
// which are a doubt under "Aufräumen" only. Urgency, a reply asked for and a deadline a person confirmed keep it open.
$openOffers = array_map(static fn(array $row) => (int)$row['openrank'], $rowsOf(2108, $offers, ['view' => 'open']));
$rankSeen = $rankExpected = [];
foreach ($matrix as $key => $id) {
	[$reply, $priority, $deadline] = explode('/', $key);
	$rankSeen[$key] = $openOffers[$id] ?? 0;
	$rankExpected[$key] = match (true) { $priority === 'dringend' => 2, $deadline === 'confirmed' => $reply === 'ja' ? 3 : 4, $reply === 'ja' => $deadline === 'open' ? 7 : 3, default => 0 };
}
check($rankSeen === $rankExpected && ($openOffers[$listAdvert] ?? 0) === 0 && ($openOffers[$listOther] ?? 0) === 7,
	'Reply × urgency × deadline of advertising: open only for urgency, a reply or a confirmed deadline: ' . json_encode(array_diff_assoc($rankSeen, $rankExpected)));
// The AI's day of an advertisement (the end of an offer) is never due, the same day of another message is; a person's
// mark "important" keeps an advertisement open; in a shared mailbox it is open once somebody took it, not before. A user of
// its own (2112), so the other lists of 2108 stay as they are.
$db->insert('user', ['id' => 2112, 'name' => 'Triage 2112', 'password' => 'fixture', 'clientid' => 1, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$dated = $box('Werbetag', 'personal', 2112, [2112 => 0]);
$adTeam = $box('Werbeteam', 'shared', null, [2112 => 1]);
$todayAdvert = $import($dated, $raw('Aktion <info@tag.test>', 'Nur heute', $date(2)));
$todayOther = $import($dated, $raw('Lieferant <lager@tag.test>', 'Abholung heute', $date(2)));
$importantAdvert = $import($dated, $raw('Aktion <info@tag.test>', 'Aktion für uns', $date(2)));
$teamAdvert = $import($adTeam, $raw('Aktion <info@tag.test>', 'Aktion Team', $date(2)));
$takenAdvert = $import($adTeam, $raw('Aktion <info@tag.test>', 'Aktion übernommen', $date(2)));
$result($todayAdvert, 'Werbung', 'normal', 'nein', 'nur heute');
$result($todayOther, 'Sonstiges', 'normal', 'nein', 'heute');
foreach ([$importantAdvert, $teamAdvert, $takenAdvert] as $id) $result($id, 'Werbung');
$db->query('UPDATE mailai SET duedate = ? WHERE mailmessageid IN (?, ?)', [gmdate('Y-m-d'), $todayAdvert, $todayOther]);
$db->update('mailmessage', ['mark' => 'important', 'markby' => 2112, 'marked' => $now], ['id = ?' => $importantAdvert]);
$db->update('mailmessage', ['workstate' => 'open'], ['id IN (?)' => [$teamAdvert, $takenAdvert]]);
$db->update('mailmessage', ['workby' => 2112, 'workuserid' => 2112, 'workchanged' => $now], ['id = ?' => $takenAdvert]);
$datedRanks = array_map(static fn(array $row) => (int)$row['openrank'], $rowsOf(2112, $dated, ['view' => 'open']) + $rowsOf(2112, $adTeam, ['view' => 'open']));
$datedSeen = array_map(static fn(int $id) => $datedRanks[$id] ?? 0, ['today advert' => $todayAdvert, 'today other' => $todayOther, 'important' => $importantAdvert, 'team' => $teamAdvert, 'taken' => $takenAdvert]);
check($datedSeen === ['today advert' => 0, 'today other' => 1, 'important' => 4, 'team' => 0, 'taken' => 4],
	'Advertising with the AI day today is not due, another message is; important and taken advertising stays open: ' . json_encode($datedSeen));
// Block 8 (a): open as it arrived in a shared mailbox (workby empty) is no work where the AI read nothing to do (no reply,
// no kinds, normal, not unclear); a person's decision always is (taken up, reopened, a confirmed deadline, important), and
// a reply asked for, an unclear result, a request category alone and a message in a conversation (an answer) keep their
// ranks; another category with nothing to do (a delivery notice) is information, as in a personal mailbox.
$quiet = $box('Teamruhe', 'shared', null, [2112 => 1]);
$quietIds = [];
foreach (['idle', 'reopened', 'taken', 'deadline', 'important', 'reply', 'unclear', 'category', 'none', 'info'] as $n => $name) $quietIds[$name] = $import($quiet, $raw('Partner <info@ruhe.test>', 'Ruhe ' . $name, $date(3 + $n)));
$quietIds['threaded'] = $import($quiet, $raw('Partner <info@ruhe.test>', 'AW: Ruhe none', $date(2), ['In-Reply-To: <' . $db->fetchOne('SELECT messageid FROM mailmessage WHERE id = ?', [$quietIds['none']]) . '>']));
foreach (['idle', 'reopened', 'taken', 'deadline', 'important', 'threaded'] as $name) $result($quietIds[$name], 'Sonstiges');
$result($quietIds['reply'], 'Sonstiges', 'normal', 'ja');
$result($quietIds['unclear'], 'Sonstiges', 'unklar');
$result($quietIds['category'], 'Bestellung');
$result($quietIds['info'], 'Lieferung');
$db->update('mailmessage', ['workstate' => 'open', 'workuserid' => null, 'workby' => null], ['id IN (?)' => array_values($quietIds)]);
$db->update('mailmessage', ['workby' => 2112, 'workchanged' => $now], ['id = ?' => $quietIds['reopened']]);
$db->update('mailmessage', ['workstate' => 'progress', 'workuserid' => 2112, 'workby' => 2112, 'workchanged' => $now], ['id = ?' => $quietIds['taken']]);
$db->update('mailmessage', ['mark' => 'important', 'markby' => 2112, 'marked' => $now], ['id = ?' => $quietIds['important']]);
$db->update('mailai', ['replykind' => ''], ['mailmessageid IN (?)' => [$quietIds['idle'], $quietIds['category'], $quietIds['threaded'], $quietIds['info']]]);
$db->insert('mailfollow', ['clientid' => 1, 'mailboxid' => $quiet, 'mailmessageid' => $quietIds['deadline'], 'userid' => 0, 'deadlineset' => 1, 'deadline' => gmdate('Y-m-d', time() + 5 * 86400), 'revision' => 1, 'changedby' => 2112, 'changed' => $now]);
$quietRanks = array_map(static fn(array $row) => (int)$row['openrank'], $rowsOf(2112, $quiet, ['view' => 'open']));
$quietSeen = array_map(static fn(int $id) => $quietRanks[$id] ?? 0, $quietIds);
check($quietSeen['idle'] === 0 && $quietSeen['none'] > 0 && $quietSeen['reopened'] === 4 && $quietSeen['taken'] === 4 && $quietSeen['deadline'] > 0 && $quietSeen['important'] === 4 && $quietSeen['reply'] === 3
	&& $quietSeen['unclear'] > 0 && $quietSeen['category'] === 7 && $quietSeen['threaded'] === 4 && $quietSeen['info'] === 0, 'Open on arrival with nothing to do for the AI is no work; every decision of a person and every other reading keeps its rank: ' . json_encode($quietSeen));
$quietStart = $inbox(2112)->start($quiet, null, [], $utc);
$quietTriage = $inbox(2112)->triage($quiet, null, [], $utc);
$quietIdle = array_keys(array_filter($rowsOf(2112, $quiet, Mail_Model_Inbox::rest([], null)), static fn(array $row) => !empty($row['aiidle'])));
sort($quietIdle);
check($quietStart['triage']['ranks'] === $quietTriage['ranks'] && array_sum($quietTriage['ranks']) === count(array_filter($quietSeen)) && $quietStart['triage']['information'] >= 1
	&& $quietIdle === [$quietIds['idle'], $quietIds['info']], 'Counted as ranked: the idle one with the information, not among the tasks, and the list names it alone: '
	. json_encode([$quietTriage['ranks'], $quietStart['triage']['information'], $quietIdle]));
// Stored results of the instruction version 3 (release 1.3.2, kept and never asked again) count like current ones: the
// same doubt, hold and open rank from their stored fields as checked above, without a new AI request or a change to them.
$stored = [...array_values($matrix), $listOther, $listAdvert, $todayAdvert, $todayOther, $importantAdvert, $teamAdvert, $takenAdvert];
$storedRows = static fn() => $db->fetchAll('SELECT mailmessageid, state, category, priority, reply, summary, deadline, duedate, checked FROM mailai WHERE mailmessageid IN ('
	. implode(',', $stored) . ') ORDER BY mailmessageid');
[$storedBefore, $storedJobs, $storedCalls, $byVersion] = [$storedRows(), $fingerprint(), CountingProvider::$calls, []];
foreach ([null, Mail_Service_Ai::VERSION, 3] as $version) {
	$db->update('mailai', ['version' => $version], ['mailmessageid IN (?)' => $stored]);
	[$tidyNow, $holdsNow, $openNow] = [$rowsOf(2108, $offers, ['view' => 'tidy']), $holds(2108, $offers), $rowsOf(2108, $offers, ['view' => 'open'])];
	$datedNow = $rowsOf(2112, $dated, ['view' => 'open']) + $rowsOf(2112, $adTeam, ['view' => 'open']);
	$byVersion[(int)$version] = array_map(static fn(int $id) => [$tidyNow[$id]['tidydoubt'] ?? null, $tidyNow[$id]['tidyunclear'] ?? null, $holdsNow[$id] ?? null,
		(int)($openNow[$id]['openrank'] ?? $datedNow[$id]['openrank'] ?? 0)], $stored);
}
$db->update('mailai', ['version' => null], ['mailmessageid IN (?)' => $stored]);
$storedSame = ['current' => $byVersion[Mail_Service_Ai::VERSION] === $byVersion[0], 'version 3' => $byVersion[3] === $byVersion[0], 'ranks' => array_column($byVersion[0], 3) === [...array_values($rankSeen),
	(int)($openOffers[$listOther] ?? 0), (int)($openOffers[$listAdvert] ?? 0), ...array_values($datedSeen)], 'results' => $storedRows() === $storedBefore, 'jobs' => $fingerprint() === $storedJobs, 'calls' => CountingProvider::$calls === $storedCalls];
check(!in_array(false, $storedSame, true), 'Results of version 3 are ranked, kept and checked like current ones, without a new request: ' . json_encode($storedSame));
// What the reason says, in both languages.
$texts = static function (string $language, array $keys): string { $all = require BASE_PATH . "/languages/$language/mail/common.php"; return implode(' · ', array_map(static fn(string $key) => $all[$key], $keys)); };
check(Mail_Model_Inbox::doubtKeys('deadline', ['priority']) === ['MAIL_TIDY_DOUBT_DEADLINE', 'MAIL_TIDY_DOUBT_PRIORITY'] && Mail_Model_Inbox::doubtKeys('unclear', ['reply']) === ['MAIL_TIDY_DOUBT_REPLY']
	&& Mail_Model_Inbox::doubtKeys('unclear', []) === ['MAIL_TIDY_DOUBT_UNCLEAR'] && Mail_Model_Inbox::doubtKeys('contact', ['reply']) === ['MAIL_TIDY_DOUBT_CONTACT']
	&& $texts('de_DE', Mail_Model_Inbox::doubtKeys('deadline', ['reply', 'priority'])) === 'Frist genannt – Aktionsende? · Rückmeldung unklar · Dringlichkeit unklar'
	&& $texts('en_US', Mail_Model_Inbox::doubtKeys('unclear', ['priority'])) === 'urgency unclear', 'The reason names the deadline and the unclear fields');
// Doubts move only one by one: never with "all" or with their group.
$groups = array_column($inbox(2108)->tidy($offers, null, [], $utc)['groups'], null, 'id');
$group = $offers . '.news.' . hash('sha256', 'from:info@aktion.test');
$move = $inbox(2108)->groupMoves($offers, null, [$groups[$group]], [], $utc)[$group];
$doubtful = array_values(array_map(fn(string $key) => $matrix[$key], array_keys(array_filter($expected, fn(array $value) => ($value['doubt'] ?? null) !== null))));
$offer = $inbox(2108)->moveOffer($offers, null, ['view' => 'tidy'] + Mail_Model_Inbox::filter([]), $utc);
sort($doubtful);
$moveDoubt = $move['doubt'];
sort($moveDoubt);
check($move['ids'] === [$matrix['nein/normal/none']] && $moveDoubt === $doubtful && count($doubtful) === 7 && $offer['doubts'] === 8 && !array_intersect($move['ids'], $doubtful),
	'Only the clear one moves with its group; the seven to check and the list mail stay out of every move of all: ' . json_encode([$move['ids'], $moveDoubt, $offer['doubts']]));
// The same over all inboxes and again after the move (the page shown anew): "all" of every mailbox to tidy up leaves
// out the candidates to check of each mailbox and every hold; a double click gives the same jobs; once the clear ones
// left, "all" again moves nothing, the candidates stay to check; one ticked by itself goes along alone.
$everyFilter = ['view' => 'tidy'] + Mail_Model_Inbox::filter([]);
$everyOffer = $inbox(2108)->moveOffer(null, null, $everyFilter, $utc);
$singles = $allPages(2108, null, ['view' => 'single']);
// Only the mailboxes the user may move in are offered; the shared newsletters not checked yet stay where they are.
$placeSingles = array_merge(...array_map(fn(int $mailbox) => $allPages(2108, $mailbox, ['view' => 'single']), $everyOffer['mailboxes']));
$held = array_values(array_map(fn(string $key) => $matrix[$key], array_keys(array_filter($expected, fn(array $value) => isset($value['hold'])))));
$jobItems = static fn(array $start) => array_map('intval', $db->fetchCol('SELECT mailmessageid FROM mailmoveitem WHERE moveid IN (' . implode(',', array_map('intval', $start['jobs'])) . ')'));
$dropJobs = static function (array $start) use ($db): void { foreach ($start['jobs'] as $id) { $db->delete('mailmoveitem', ['moveid = ?' => $id]); $db->delete('mailmove', ['id = ?' => $id]); } };
$everyRequest = $allOf($everyOffer, []);
$every = $inbox(2108)->moveStart(null, null, ['view' => 'tidy'], $utc, $everyRequest);
$twice = $inbox(2108)->moveStart(null, null, ['view' => 'tidy'], $utc, $everyRequest);
$everyItems = $jobItems($every);
$dropJobs($every);
// As if the jobs ran: the clear ones left the INBOX.
$db->query("UPDATE mailmessage SET folder = 'Papierkorb' WHERE id IN (" . implode(',', $everyItems) . ')');
$shownAgain = $inbox(2108)->moveOffer(null, null, $everyFilter, $utc);
$nothing = fails(fn() => $inbox(2108)->moveStart(null, null, ['view' => 'tidy'], $utc, $allOf($shownAgain, [])));
$alone = $inbox(2108)->moveStart(null, null, ['view' => 'tidy'], $utc, $allOf($shownAgain, ['add' => [$matrix['unklar/unklar/open']]]));
$aloneItems = $jobItems($alone);
$dropJobs($alone);
$db->query("UPDATE mailmessage SET folder = 'INBOX' WHERE id IN (" . implode(',', $everyItems) . ')');
check(count($everyOffer['mailboxes']) > 1 && in_array($offers, $everyOffer['mailboxes'], true) && in_array($tray, $everyOffer['mailboxes'], true)
	&& $everyOffer['doubts'] === count($placeSingles) && !array_diff(array_diff($singles, $placeSingles), $teamOnes) && !array_diff($doubtful, $singles) && in_array($listAdvert, $singles, true) && in_array($conflicts[1], $singles, true)
	&& count($everyItems) === $everyOffer['count'] && !array_intersect($everyItems, $singles) && !array_intersect($everyItems, $held) && in_array($matrix['nein/normal/none'], $everyItems, true)
	&& $twice['jobs'] === $every['jobs'] && $shownAgain['count'] === 0 && $shownAgain['doubts'] === count($placeSingles) && $nothing === 'MAIL_MOVE_NONE/0'
	&& $aloneItems === [$matrix['unklar/unklar/open']] && $allPages(2108, null, ['view' => 'single']) === $singles,
	'All inboxes: "all" moves no candidate to check and no hold, a double click no second job; again after the move nothing, one ticked alone: '
	. json_encode([$everyOffer['mailboxes'], $everyOffer['count'], $everyOffer['doubts'], count($singles), array_values(array_intersect($everyItems, array_merge($singles, $held))), $shownAgain['count'] ?? null, $nothing, $aloneItems]));
// The server refuses the tidy mark where the page offers none: an own message and one outside the INBOX.
$ownNote = $in('Postkorb <postkorb@triage.test>', 'Eigene Notiz', 1);
$filedAway = $in('Messeforum <info@messeforum-reisen.test>', 'Delegationsreise abgelegt', 4);
$db->update('mailmessage', ['folder' => 'Archiv'], ['id = ?' => $filedAway]);
check(fails(fn() => $inbox(2108)->flag($ownNote, 'tidy')) === 'MAIL_NOT_FOUND/404' && fails(fn() => $inbox(2108)->flag($filedAway, 'tidy')) === 'MAIL_NOT_FOUND/404'
	&& $db->fetchCol('SELECT mark FROM mailmessage WHERE id IN (' . $ownNote . ', ' . $filedAway . ')') === [null, null] && $inbox(2108)->tidyState($inbox(2108)->message($ownNote))['markable'] === false,
	'Tidy mark refused for an own message and outside the INBOX');
$db->update('mailmessage', ['folder' => 'INBOX'], ['id = ?' => $filedAway]);
$db->delete('mailfollow', ['mailmessageid IN (?)' => array_values($messe)]);
$db->update('mailmessage', ['mark' => null, 'markby' => null, 'marked' => null], ['id = ?' => $messe['answer']]);
check(CountingProvider::$calls === $callsBefore && (int)$db->fetchOne("SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND folder NOT IN ('INBOX', 'Archiv')", [$tray]) === 0, 'No AI request, nothing moved by reasons or marks');

// --- Signs of business of notifications and lists (VM-63) -----------------------------------------------------------
// Headers alone never make a notification or list message part of "all": a reply to an own message (by In-Reply-To or the
// first or last reference, to a copy from the mailbox's address or a message sent through DEWAWI), a sender the mailbox
// answered, a series of which a message led to something, and an AI result Sonstiges make it a candidate to check, and keep
// it under "to check" while unread; advertising the AI found stays clear unless it replies to an own message (E-A4), and
// suspected spam stays clear. Without an AI result and any
// sign, only a routine series (three read messages within 30 days) is clear; any other is "not checked with AI yet". Only
// the stored data of the user's own mailbox and tenant counts. No AI request.
foreach ([2110, 2111] as $user) $db->insert('user', ['id' => $user, 'name' => 'Triage ' . $user, 'password' => 'fixture', 'clientid' => 1, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$platform = $box('Plattform', 'personal', 2110, [2110 => 0]);
foreach (['INBOX' => 'inbox', 'Papierkorb' => 'trash'] as $folder => $role) $db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $platform, 'name' => $folder, 'role' => $role, 'pathdelimiter' => '/', 'selectable' => 1, 'created' => $now]);
$elsewhere = $box('Woanders', 'personal', 2111, [2111 => 0]);
$callsBefore = CountingProvider::$calls;
$at = static fn(int $mailbox, string $from, string $subject, int $hours, array $headers = [], bool $seen = false, string $folder = 'INBOX') => $import($mailbox, $raw($from, $subject, $date($hours), $headers), $seen, $folder);
$mid = static fn(int $id): string => (string)$db->fetchOne('SELECT messageid FROM mailmessage WHERE id = ?', [$id]);
$sentBy = static function (int $client, int $mailbox, string $kind, ?int $source, string $messageid) use ($db, $now): void {
	$db->insert('maildraft', ['clientid' => $client, 'userid' => 2110, 'mailboxid' => $mailbox, 'kind' => $kind, 'sourceid' => $source, 'state' => 'sent', 'created' => $now, 'modified' => $now]);
	$db->insert('mailsend', ['clientid' => $client, 'userid' => 2110, 'draftid' => (int)$db->lastInsertId(), 'revision' => 1, 'fingerprint' => str_repeat('b', 64), 'mailboxid' => $mailbox, 'kind' => $kind,
		'sourceid' => $source, 'state' => 'accepted', 'messageid' => $messageid, 'created' => $now, 'finished' => $now]);
};
$heads = ['list' => 'List-Id: <portal.test>', 'bulk' => 'Precedence: bulk', 'auto' => 'Auto-Submitted: auto-generated'];
$expect = [];
$clear = [];
$routineNews = [];
$thirdRead = [];
// A reply to an own message: the mailbox's copy in its sent folder, a message sent through DEWAWI; another mailbox's copy
// is none (not checked yet).
$ownCopy = $at($platform, 'Plattform <plattform@triage.test>', 'Unsere Bestellung 4711', 60, [], true, 'Gesendet');
$sentBy(1, $platform, 'new', null, 'dewawi-sent-1@triage.test');
$otherCopy = $at($elsewhere, 'Woanders <woanders@triage.test>', 'Bestellung anderswo', 60, [], true, 'Gesendet');
foreach ($heads as $name => $head) {
	$expect[$at($platform, "Portal <ticket-$name@portal.test>", "Ticket $name aktualisiert", 3, [$head, 'In-Reply-To: <' . $mid($ownCopy) . '>'])] = 'answer';
	$expect[$at($platform, "Portal <status-$name@portal.test>", "Status $name", 3, [$head, 'References: <' . $mid($ownCopy) . '> <zwischen@portal.test>'])] = 'answer';
	$expect[$at($platform, "Portal <shop-$name@portal.test>", "Versand $name", 3, [$head, 'References: <erst@portal.test> <dewawi-sent-1@triage.test>'])] = 'answer';
	$expect[$at($platform, "Portal <fremd-$name@portal.test>", "Fremd $name", 3, [$name === 'list' ? 'List-Id: <fremd.portal.test>' : $head, 'In-Reply-To: <' . $mid($otherCopy) . '>'])] = 'unchecked';
}
$answerAdvert = $at($platform, 'Portal <aktion@portal.test>', 'Aktion zur Bestellung', 3, [$heads['list'], 'In-Reply-To: <' . $mid($ownCopy) . '>']);
$result($answerAdvert, 'Werbung');
$expect[$answerAdvert] = 'answer';
$answerSpam = $at($platform, 'Portal <gewinn@portal.test>', 'Gewinn zur Bestellung', 3, ['X-Spam-Flag: YES', 'In-Reply-To: <' . $mid($ownCopy) . '>']);
$clear[] = $answerSpam;
// A sender the mailbox answered: from its own address (any case of the address) or through DEWAWI, also with an AI result
// Sonstiges; one answered only in another mailbox or by another tenant is none.
$asked = $at($platform, 'Lieferant <vertrieb@lieferant.test>', 'Rückfrage Lieferung', 80, [], true);
$at($platform, 'Plattform <plattform@triage.test>', 'AW: Rückfrage Lieferung', 79, ['In-Reply-To: <' . $mid($asked) . '>'], true, 'Gesendet');
$expect[$at($platform, 'Lieferant <Vertrieb@Lieferant.test>', 'Lieferant News', 2, [$heads['list']])] = 'correspondence';
$question = $at($platform, 'Hersteller <info@hersteller.test>', 'Frage zum Gerät', 90, [], true);
$sentBy(1, $platform, 'reply', $question, 'dewawi-sent-2@triage.test');
$expect[$portalOrder = $at($platform, 'Hersteller <info@hersteller.test>', 'Ihre Bestellung im Portal', 2, [$heads['auto']])] = 'correspondence';
$result($portalOrder, 'Sonstiges');
$foreignAsked = $at($elsewhere, 'Fremdbox <info@fremdbox.test>', 'Frage anderswo', 90, [], true);
$at($elsewhere, 'Woanders <woanders@triage.test>', 'AW: Frage anderswo', 89, ['In-Reply-To: <' . $mid($foreignAsked) . '>'], true, 'Gesendet');
$expect[$at($platform, 'Fremdbox <info@fremdbox.test>', 'Fremdbox News', 2, [$heads['bulk']])] = 'unchecked';
$tenantAsked = $at($platform, 'Anderer <info@anderer-mandant.test>', 'Frage', 90, [], true);
$sentBy(2, $platform, 'reply', $tenantAsked, 'dewawi-sent-3@triage.test');
$expect[$at($platform, 'Anderer <info@anderer-mandant.test>', 'Anderer News', 2, ['List-Id: <anderer-mandant.test>'])] = 'unchecked';
// A series of which a message (also archived) was assigned, kept, given a matter or checked as business; the same series
// in another mailbox counts there only.
$link = static fn(int $message) => $db->insert('mailmessagelink', ['clientid' => 1, 'mailmessageid' => $message, 'targettype' => 'contact', 'targetclientid' => 1, 'targetid' => 1, 'created' => $now, 'createdby' => 2110]);
$link($at($platform, 'Shop <news@shop-x.test>', 'Shop News 1', 200, ['List-Id: <news.shop-x.test>'], true, 'Archiv'));
$expect[$at($platform, 'Shop <news@shop-x.test>', 'Shop News 2', 2, ['List-Id: <news.shop-x.test>'])] = 'series';
$db->update('mailmessage', ['mark' => 'keep', 'markby' => 2110, 'marked' => $now], ['id = ?' => $at($platform, 'Dienst <status@dienst.test>', 'Status 1', 200, [$heads['auto']], true)]);
$expect[$at($platform, 'Dienst <status@dienst.test>', 'Status 2', 2, [$heads['auto']])] = 'series';
$db->insert('mailfollow', ['clientid' => 1, 'mailboxid' => $platform, 'mailmessageid' => $at($platform, 'Verband <info@verband.test>', 'Rundschreiben 1', 200, ['List-Id: <verband.test>'], true, 'Archiv'), 'userid' => 0, 'need' => 'internal', 'changedby' => 2110, 'changed' => $now]);
$expect[$at($platform, 'Verband <info@verband.test>', 'Rundschreiben 2', 2, ['List-Id: <verband.test>'])] = 'series';
$result($at($platform, 'Logistik <versand@logistik.test>', 'Sendung 1', 200, [$heads['bulk']], true), 'Lieferung');
$expect[$at($platform, 'Logistik <versand@logistik.test>', 'Sendung 2', 2, [$heads['bulk']])] = 'series';
$link($at($elsewhere, 'Messe <news@messe-x.test>', 'Messe News 1', 200, ['List-Id: <news.messe-x.test>'], true));
$expect[$at($platform, 'Messe <news@messe-x.test>', 'Messe News 2', 2, ['List-Id: <news.messe-x.test>'])] = 'unchecked';
// The AI found no advertising; advertising stays clear, and so does a routine series without a result: read three times
// within 30 days. Read twice, or earlier, it is not checked yet.
foreach ($heads as $name => $head) {
	$result($none = $at($platform, "Info <info-$name@info.test>", "Info $name", 3, [$head]), 'Sonstiges');
	$expect[$none] = 'notadvert';
	$result($clear[] = $at($platform, "Werbung <werbung-$name@info.test>", "Werbung $name", 3, [$head]), 'Werbung');
	foreach ([['ohne', 3, 48], ['neu', 2, 48], ['alt', 3, 24 * 40]] as [$sender, $read, $hours]) {
		$own = $name === 'list' ? "List-Id: <$sender.info.test>" : $head;
		for ($i = 1; $i <= $read; $i++) $at($platform, "Info <$sender-$name@info.test>", "$sender $name früher $i", $hours + $i, [$own], true, 'Archiv');
		$next = $at($platform, "Info <$sender-$name@info.test>", "$sender $name", 3, [$own]);
		if ($sender === 'ohne') $clear[] = $routineNews[] = $next; else $expect[$next] = 'unchecked';
		if ($sender === 'neu') $thirdRead[] = $next;
	}
}
ksort($expect);
$tidyRows = $rowsOf(2110, $platform, ['view' => 'tidy']);
$found = array_filter(array_column($tidyRows, 'tidydoubt', 'id'));
ksort($found);
$openRows = $rowsOf(2110, $platform, ['view' => 'open']);
$opened = array_map(static fn(int $id) => [(int)($openRows[$id]['openrank'] ?? 0), $openRows[$id]['businesssign'] ?? null], array_keys($expect));
// Unread, a candidate with a sign is open to check only (below); in Aufräumen only those with no advertising by the AI.
$notAdvert = array_filter($expect, static fn(string $sign) => $sign === 'notadvert');
check($found === $notAdvert && !array_diff($clear, array_keys($tidyRows)) && !array_filter(array_intersect_key(array_column($tidyRows, 'tidydoubt', 'id'), array_flip($clear))),
	'Each sign makes a notification or list message a candidate to check, open while unread; the others stay clear: ' . json_encode(array_diff_assoc($found, $notAdvert) + array_diff_assoc($notAdvert, $found)));
// Open: a reply to an own message, also one the AI read as advertising, and a sender answered before; a series as before
// by its newest message; no advertising by the AI is no open matter.
check($opened === array_map(static fn(string $sign) => $sign === 'notadvert' ? [0, null] : [7, $sign], array_values($expect)) && !isset($openRows[$answerSpam])
	&& !array_intersect($clear, array_keys($openRows)), 'Unread with a sign: to check in the open view with the same reason; advertising, spam and no advertising by the AI are not: ' . json_encode(array_combine(array_keys($expect), $opened)));
$state = $inbox(2110)->tidyState($inbox(2110)->message($portalOrder));
$offer = $inbox(2110)->moveOffer($platform, null, ['view' => 'tidy'] + Mail_Model_Inbox::filter([]), $utc);
$start = $inbox(2110)->moveStart($platform, null, ['view' => 'tidy'], $utc, $allOf($offer, []));
$moved = array_map('intval', $db->fetchCol('SELECT mailmessageid FROM mailmoveitem WHERE moveid = ?', [(int)$start['job']]));
$db->delete('mailmoveitem', ['moveid = ?' => (int)$start['job']]);
$db->delete('mailmove', ['id = ?' => (int)$start['job']]);
check($state['doubt'] === 'correspondence' && $offer['doubts'] === count($notAdvert) && !array_intersect($moved, array_keys($expect)) && !array_diff(array_diff($clear, [$answerSpam]), $moved)
	&& count(array_intersect($routineNews, $moved)) === count($heads) && $texts('de_DE', Mail_Model_Inbox::doubtKeys('notadvert', [])) === 'KI: keine Werbung'
	&& $texts('en_US', Mail_Model_Inbox::doubtKeys('answer', [])) === 'reply to an own message' && $texts('de_DE', Mail_Model_Inbox::doubtKeys('unchecked', [])) === 'noch nicht mit KI geprüft'
	&& $texts('en_US', Mail_Model_Inbox::doubtKeys('unchecked', [])) === 'not checked with AI yet',
	'"All" moves the clear ones only, routine series without an AI result too; the message page names the same reason: ' . json_encode([$state['doubt'], $offer['doubts'], array_values(array_intersect($moved, array_keys($expect)))]));
// Read: no longer open, still to check before a move; a series read the third time is routine now.
foreach (array_keys($expect) as $id) $inbox(2110)->mark($id, true);
$readDoubts = array_filter(array_column($rowsOf(2110, $platform, ['view' => 'tidy']), 'tidydoubt', 'id'));
$readExpect = array_diff_key($expect, array_flip($thirdRead));
check(!array_intersect(array_keys($expect), array_keys($rowsOf(2110, $platform, ['view' => 'open'])))
	&& array_filter(array_column($rowsOf(2110, $platform, ['view' => 'tidy']), 'tidydoubt', 'id')) == array_diff_key($expect, array_flip($thirdRead))
	&& CountingProvider::$calls === $callsBefore && (int)$db->fetchOne("SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND folder NOT IN ('INBOX', 'Gesendet', 'Archiv')", [$platform]) === 0,
	'Read: no longer open, still to check; no AI request, nothing moved: ' . json_encode([array_diff_assoc($readDoubts, $readExpect) + array_diff_assoc($readExpect, $readDoubts), CountingProvider::$calls - $callsBefore]));

// --- Business correspondence without AI (M2) ------------------------------------------------------------------------
// From the company of a known contact: the sender's domain is that of a stored address of the contact (or of one of its
// contact persons) and the host of its stored website. A domain without such a website (free mail, also of a single
// contact), a website of another domain, a subdomain, the tenant's own address or website, the mailbox's own domain, a
// contact of another tenant and a deleted website or contact count for no one. The company is named only to users who may
// see contacts; to them a message from it that waited a working day without an answer is a response to check. No AI.
$firmBox = $box('Firma', 'personal', 2110, [2110 => 0]);
foreach (['INBOX' => 'inbox', 'Papierkorb' => 'trash'] as $folder => $role) $db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $firmBox, 'name' => $folder, 'role' => $role, 'pathdelimiter' => '/', 'selectable' => 1, 'created' => $now]);
$firmOwn = (string)$db->fetchOne('SELECT address FROM mailbox WHERE id = ?', [$firmBox]);
$tenant = $db->fetchRow('SELECT email, website FROM client WHERE id = 1');
$db->update('client', ['email' => 'buero@eigen-mail.test', 'website' => 'https://www.eigen-firma.test/'], ['id = ?' => 1]);
$firms = [];
$firm = static function (int $client, string $name, array $addresses, array $sites, array $people = [], int $deleted = 0, int $siteDeleted = 0) use ($db, &$firms): void {
	$db->insert('contact', ['catid' => 0, 'clientid' => $client, 'contactid' => 92100 + count($firms), 'name1' => $name, 'deleted' => $deleted]);
	$firms[] = $id = (int)$db->lastInsertId();
	foreach ($addresses as $address) $db->insert('email', ['module' => 'contacts', 'controller' => 'contact', 'parentid' => $id, 'email' => $address, 'password' => 'fixture', 'clientid' => $client, 'deleted' => 0]);
	foreach ($people as $address) {
		$db->insert('contactperson', ['parentid' => $id, 'module' => 'contacts', 'controller' => 'contact', 'firstname' => 'Lea', 'lastname' => $name, 'clientid' => $client, 'deleted' => 0]);
		$db->insert('email', ['module' => 'contacts', 'controller' => 'contactperson', 'parentid' => (int)$db->lastInsertId(), 'email' => $address, 'password' => 'fixture', 'clientid' => $client, 'deleted' => 0]);
	}
	foreach ($sites as $site) $db->insert('internet', ['module' => 'contacts', 'controller' => 'contact', 'parentid' => $id, 'internet' => $site, 'clientid' => $client, 'deleted' => $siteDeleted]);
};
$firm(1, 'Kunde Firma', ['einkauf@kunde-firma.test'], ['https://www.Kunde-Firma.test/kontakt']);
$firm(1, 'Werk Nord', [], ['werk-nord.test'], ['leiter@werk-nord.test']);
$firm(1, 'Einzel', ['einzel@freemail.test'], []);
$firm(1, 'Einzel Zwei', ['zwei@freemail.test'], ['www.einzel-zwei.test']);
$firm(1, 'Haupt', ['info@haupt.test'], ['haupt.test']);
$firm(1, 'Eigen Firma', ['info@eigen-firma.test'], ['eigen-firma.test']);
$firm(1, 'Eigen Mail', ['info@eigen-mail.test'], ['eigen-mail.test']);
$firm(1, 'Postfach', ['info@triage.test'], ['triage.test']);
$firm(2, 'Fremd Firma', ['a@fremd-firma.test'], ['fremd-firma.test']);
$firm(1, 'Alt Firma', ['a@alt-firma.test'], ['alt-firma.test'], [], 0, 1);
$firm(1, 'Weg Firma', ['a@weg-firma.test'], ['weg-firma.test'], [], 1);
$senders = ['company' => 'neu@kunde-firma.test', 'company person' => 'neu@werk-nord.test', 'free mail' => 'jemand@freemail.test', 'subdomain' => 'x@mail.haupt.test',
	'own website' => 'kollege@eigen-firma.test', 'own address' => 'kollege@eigen-mail.test', 'mailbox domain' => 'kollegin@triage.test', 'other tenant' => 'b@fremd-firma.test',
	'deleted website' => 'b@alt-firma.test', 'deleted contact' => 'b@weg-firma.test'];
$firmMails = [];
foreach ($senders as $name => $address) $firmMails[$name] = $at($firmBox, "Absender <$address>", "Mitteilung $name", 3, ['List-Id: <' . str_replace(' ', '-', $name) . '.liste.test>']);
$expectSigns = array_map(static fn(string $name) => str_starts_with($name, 'company') ? 'company' : 'unchecked', array_combine(array_keys($senders), array_keys($senders)));
$responses = ['company' => $at($firmBox, 'Kunde <anfrage@kunde-firma.test>', 'Anfrage Angebot', 120), 'free mail' => $at($firmBox, 'Jemand <jemand@freemail.test>', 'Anfrage privat', 120)];
$signsOf = static function () use ($rowsOf, $firmBox, $firmMails, $responses): array {
	$open = $rowsOf(2110, $firmBox, ['view' => 'open']);
	return [array_map(static fn(int $id) => [(int)($open[$id]['openrank'] ?? 0), $open[$id]['businesssign'] ?? null], $firmMails), array_map(static fn(int $id) => (int)($open[$id]['openrank'] ?? 0), $responses)];
};
$readDoubtsOf = static function () use ($inbox, $rowsOf, $firmBox, $firmMails): array {
	foreach ($firmMails as $id) $inbox(2110)->mark($id, true);
	$doubts = array_column($rowsOf(2110, $firmBox, ['view' => 'tidy']), 'tidydoubt', 'id');
	foreach ($firmMails as $id) $inbox(2110)->mark($id, false);
	return array_map(static fn(int $id) => $doubts[$id] ?? null, $firmMails);
};
[$withoutSigns, $withoutRanks] = $signsOf();
$withoutDoubts = $readDoubtsOf();
$db->insert('permission', ['userid' => 2110, 'clientid' => 1, 'deleted' => 0, 'contacts' => json_encode(['contact' => ['view']])]);
[$withSigns, $withRanks] = $signsOf();
// Each rank of the overview lists exactly the messages of that rank and as many as its number, also those a contact's
// company (a pattern of the website's host) decides.
$firmRanks = array_map(static fn(array $row) => (int)$row['openrank'], $rowsOf(2110, $firmBox, ['view' => 'open']));
$firmChips = $inbox(2110)->ranks($firmBox, null, [], $utc);
foreach (Mail_Model_Inbox::OPEN_RANKS as $number => $key) {
	$listed = array_keys($rowsOf(2110, $firmBox, ['view' => 'open', 'rank' => $key]));
	sort($listed);
	$ranked = array_keys($firmRanks, $number, true);
	sort($ranked);
	check($listed === $ranked && count($listed) === ($firmChips[$number] ?? 0), "The filter $key lists the messages of rank $number, as many as its number: " . json_encode([$listed, $firmChips]));
}
$withDoubts = $readDoubtsOf();
$companyState = $inbox(2110)->tidyState($inbox(2110)->message($firmMails['company']));
check($tenant !== false && $withSigns === array_map(static fn(string $sign) => [7, $sign], $expectSigns) && $withDoubts === $expectSigns && $withRanks === ['company' => 6, 'free mail' => 7],
	'A contact\'s company by address domain and website: to check, also through a contact person; free mail, another domain, a subdomain, the own tenant and mailbox, another tenant and deleted entries are none: '
	. json_encode([array_diff_assoc(array_column($withSigns, 1), $expectSigns), array_diff_assoc($withDoubts, $expectSigns), $withRanks]));
check($withoutSigns === array_map(static fn(string $sign) => [7, $sign === 'company' ? null : $sign], $expectSigns) && $withoutDoubts === array_fill_keys(array_keys($senders), 'unchecked')
	&& $withoutRanks === ['company' => 7, 'free mail' => 7] && $companyState['doubt'] === 'company' && $texts('de_DE', Mail_Model_Inbox::doubtKeys('company', [])) === 'Absender aus der Firma eines bekannten Kontakts, noch nicht mit KI geprüft',
	'Without the contact permission the company is not named and no response is due: ' . json_encode([array_column($withoutSigns, 1), $withoutDoubts, $withoutRanks]));
// A reply in a conversation of the mailbox of which a message is assigned, has a matter of the team or a reminder of the
// user: never suggested for tidying up, the reason named; unread, to check. A colleague's reminder and a conversation of
// another mailbox keep nothing.
$roots = [];
foreach (['linked', 'team matter', 'own reminder', 'colleague reminder', 'unread'] as $name) $roots[$name] = $at($firmBox, 'Kunde <kunde@fall.test>', "Anfrage $name", 30, [], true);
$roots['other mailbox'] = $at($elsewhere, 'Kunde <kunde@fall.test>', 'Anfrage anderswo', 30, [], true);
foreach (['linked', 'unread', 'other mailbox'] as $name) $link($roots[$name]);
$matter = static fn(int $message, int $user, array $values) => $db->insert('mailfollow', $values + ['clientid' => 1, 'mailboxid' => (int)$db->fetchOne('SELECT mailboxid FROM mailmessage WHERE id = ?', [$message]), 'mailmessageid' => $message, 'userid' => $user, 'deadlineset' => 0, 'revision' => 1, 'changedby' => 2110, 'changed' => $now]);
$matter($roots['team matter'], 0, ['need' => 'reply']);
$matter($roots['own reminder'], 2110, ['followup' => '2027-01-20']);
$matter($roots['colleague reminder'], 2111, ['followup' => '2027-01-20']);
$replies = [];
foreach ($roots as $name => $root) $replies[$name] = $at($firmBox, 'Portal <ticket@fall-portal.test>', "Ticket $name", 2, ['List-Id: <' . str_replace(' ', '-', $name) . '.fall-portal.test>', $name === 'team matter' ? 'References: <beginn@fall-portal.test> <' . $mid($root) . '>' : 'In-Reply-To: <' . $mid($root) . '>'], $name !== 'unread');
$caseHolds = $holds(2110, $firmBox);
$caseTidy = array_column($rowsOf(2110, $firmBox, ['view' => 'tidy']), 'tidydoubt', 'id');
$caseOpen = $rowsOf(2110, $firmBox, ['view' => 'open']);
$held = ['linked', 'team matter', 'own reminder'];
check(array_map(static fn(string $name) => $caseHolds[$replies[$name]] ?? null, $held) === ['case', 'case', 'case'] && !array_intersect_key($caseTidy, array_flip(array_intersect_key($replies, array_flip([...$held, 'unread']))))
	&& ($caseTidy[$replies['colleague reminder']] ?? null) === 'unchecked' && ($caseTidy[$replies['other mailbox']] ?? null) === 'unchecked'
	&& [(int)($caseOpen[$replies['unread']]['openrank'] ?? 0), $caseOpen[$replies['unread']]['businesssign'] ?? null] === [7, 'case']
	&& $inbox(2110)->tidyState($inbox(2110)->message($replies['linked']))['hold'] === 'case' && $texts('de_DE', ['MAIL_TIDY_HOLD_CASE']) === 'Antwort in einer zugeordneten Unterhaltung',
	'A reply in an assigned conversation or one with a matter is held, unread to check; a colleague\'s reminder and another mailbox keep nothing: ' . json_encode([array_intersect_key($caseHolds, array_flip($replies)), array_intersect_key($caseTidy, array_flip($replies))]));
check(CountingProvider::$calls === $callsBefore, 'No AI request for the signs of business correspondence');
$db->delete('permission', ['userid = ?' => 2110]);
$db->update('client', $tenant, ['id = ?' => 1]);
foreach (['internet', 'email'] as $table) $db->delete($table, ['parentid IN (?)' => $firms, 'controller = ?' => 'contact']);
$db->query("DELETE e FROM email e JOIN contactperson p ON p.id = e.parentid WHERE e.controller = 'contactperson' AND p.parentid IN (" . implode(',', $firms) . ')');
$db->delete('contactperson', ['parentid IN (?)' => $firms]);
$db->delete('contact', ['id IN (?)' => $firms]);

// Required cases of the user's addendum (synthetic): personal messages through a platform, a question about opening hours,
// a supplier's holidays and a project reference sent as notifications or list messages are never part of "all"; an
// uncertain result is checked one by one; an automatic business message the AI found as Sonstiges without reply is to
// check, not open. Held (a reply asked, business, a deadline) means no tidy-up suggestion at all.
$addendum = $box('Nachtrag', 'personal', 2110, [2110 => 0]);
foreach (['INBOX' => 'inbox', 'Papierkorb' => 'trash'] as $folder => $role) $db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $addendum, 'name' => $folder, 'role' => $role, 'pathdelimiter' => '/', 'selectable' => 1, 'created' => $now]);
$addOwn = (string)$db->fetchOne('SELECT address FROM mailbox WHERE id = ?', [$addendum]);
$addSent = $at($addendum, "Nachtrag <$addOwn>", 'Angebot Projekt Halle 7', 70, [], true, 'Gesendet');
$supplierAsked = $at($addendum, 'Lieferant <service@zulieferer.test>', 'Liefertermin Pumpen', 90, [], true);
$at($addendum, "Nachtrag <$addOwn>", 'AW: Liefertermin Pumpen', 89, ['In-Reply-To: <' . $mid($supplierAsked) . '>'], true, 'Gesendet');
// A routine series of the platform (read three times) goes with "all" without a result; a personal message the AI found
// asking for a reply is held, and then its own series is one with an action, never routine.
for ($i = 1; $i <= 3; $i++) $at($addendum, 'Marktplatz <bewertung@marktplatz.test>', "Bewertung $i", 48 + $i, [$heads['auto']], true, 'Archiv');
$cases = [
	'platform routine' => [$at($addendum, 'Marktplatz <bewertung@marktplatz.test>', 'Ihre Bewertung ist online', 4, [$heads['auto']]), null, 'clear'],
	'platform personal' => [$at($addendum, 'Marktplatz <nachrichten@marktplatz.test>', 'Neue Nachricht eines Käufers zu Ihrem Angebot', 3, [$heads['auto']]), ['Angebotsanfrage', 'normal', 'ja'], 'hold'],
	'platform unchecked' => [$at($addendum, 'Portal <nachricht@handwerkerportal.test>', 'Sie haben eine persönliche Nachricht', 3, [$heads['auto']]), null, 'unchecked'],
	'opening hours' => [$at($addendum, 'Formular <formular@website.test>', 'Anfrage: Öffnungszeiten zwischen den Feiertagen', 3, [$heads['auto']]), ['Sonstiges', 'normal', 'ja'], 'hold'],
	'opening hours unchecked' => [$at($addendum, 'Kontakt <kontakt@website.test>', 'Frage zu Ihren Öffnungszeiten', 3, [$heads['auto']]), null, 'unchecked'],
	'supplier holidays' => [$at($addendum, 'Lieferant <service@zulieferer.test>', 'Betriebsferien vom 23.12. bis 02.01.', 3, [$heads['list']]), null, 'correspondence'],
	'supplier holidays deadline' => [$at($addendum, 'Großhandel <info@grosshandel.test>', 'Betriebsferien und letzte Bestellannahme', 3, [$heads['list']]), ['Sonstiges', 'normal', 'nein', '19.12.2026'], 'hold'],
	'project reference' => [$at($addendum, 'Projektraum <projekt@projektraum.test>', 'Neues Dokument im Projekt Halle 7', 3, [$heads['auto'], 'References: <' . $mid($addSent) . '>']), ['Sonstiges'], 'answer'],
	'uncertain' => [$at($addendum, 'Info <info@verband-x.test>', 'Rundschreiben Dezember', 3, [$heads['list']]), ['Sonstiges', 'unklar', 'nein'], 'unclear'],
	'business notice' => [$at($addendum, 'Bank <service@bank.test>', 'Ihr Kontoauszug ist verfügbar', 3, [$heads['auto']]), ['Sonstiges'], 'notadvert'],
];
foreach ($cases as [$id, $ai]) if ($ai !== null) $result($id, ...$ai);
$addTidy = array_column($rowsOf(2110, $addendum, ['view' => 'tidy']), 'tidydoubt', 'id');
$addOpen = $rowsOf(2110, $addendum, ['view' => 'open']);
$addGot = static fn(array $tidy) => array_map(static fn(array $case) => array_key_exists($case[0], $tidy) ? ($tidy[$case[0]] ?? 'clear') : 'hold', $cases);
// Unread, what is to check (other than no advertising by the AI) is open to check only, and so held here until read.
$addUnread = array_map(static fn(array $case) => in_array($case[2], ['clear', 'notadvert', 'hold'], true) ? $case[2] : 'hold', $cases);
$toCheck = array_filter($cases, static fn(array $case) => !in_array($case[2], ['clear', 'notadvert', 'hold'], true));
check($addGot($addTidy) === $addUnread && !array_diff(array_column($toCheck, 0), array_keys($addOpen)), 'Addendum: platform messages, opening hours, supplier holidays and project references are held or open to check: ' . json_encode($addGot($addTidy)));
$addOffer = $inbox(2110)->moveOffer($addendum, null, ['view' => 'tidy'] + Mail_Model_Inbox::filter([]), $utc);
$addStart = $inbox(2110)->moveStart($addendum, null, ['view' => 'tidy'], $utc, $allOf($addOffer, []));
$addMoved = array_map('intval', $db->fetchCol('SELECT mailmessageid FROM mailmoveitem WHERE moveid = ?', [(int)$addStart['job']]));
$db->delete('mailmoveitem', ['moveid = ?' => (int)$addStart['job']]);
$db->delete('mailmove', ['id = ?' => (int)$addStart['job']]);
check($addMoved === [$cases['platform routine'][0]], '"All" moves only the routine series without a result: ' . json_encode($addMoved));
check(isset($addOpen[$cases['platform personal'][0]], $addOpen[$cases['opening hours'][0]], $addOpen[$cases['platform unchecked'][0]], $addOpen[$cases['supplier holidays'][0]], $addOpen[$cases['project reference'][0]])
	&& !isset($addOpen[$cases['business notice'][0]]), 'Addendum: what asks a reply or may be business is open; an automatic business message without reply is not');
// Read: what is to check comes to Aufräumen with its reason, what is held stays held. An unclear AI result is open to
// check whether read or not, so it stays there and is in no tidy-up suggestion.
foreach (array_column($cases, 0) as $id) $inbox(2110)->mark($id, true);
$addRead = $addGot(array_column($rowsOf(2110, $addendum, ['view' => 'tidy']), 'tidydoubt', 'id'));
check($addRead === array_replace(array_map(static fn(array $case) => $case[2], $cases), ['uncertain' => 'hold']) && isset($rowsOf(2110, $addendum, ['view' => 'open'])[$cases['uncertain'][0]]),
	'Addendum, read: the messages to check are in Aufräumen with their reason, an unclear AI result stays open: ' . json_encode($addRead));

// A reply to an own message is never mere advertising by the AI's reading alone (user decision 28.12., E-A4), also a
// personal message without bulk headers: its technical reference (In-Reply-To, the first or last of its References, to a
// copy from the mailbox's address or a message sent through DEWAWI) keeps it open to check while unread and out of "all"
// once read, in personal and shared mailboxes. The same sender and subject without that reference, a reference to another
// mailbox's message and suspected spam stay advertising. Stored results, no AI request.
$replyBox = $box('Rueckantwort', 'personal', 2110, [2110 => 0]);
$replyTeam = $box('Rueckteam', 'shared', null, [2110 => 1]);
foreach ([$replyBox, $replyTeam] as $mailbox) foreach (['INBOX' => 'inbox', 'Papierkorb' => 'trash'] as $folder => $role)
	$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $mailbox, 'name' => $folder, 'role' => $role, 'pathdelimiter' => '/', 'selectable' => 1, 'created' => $now]);
$callsBefore = CountingProvider::$calls;
$replyCopy = $at($replyBox, 'Rueckantwort <rueckantwort@triage.test>', 'Anfrage Pumpen 3 bar', 50, [], true, 'Gesendet');
$sentBy(1, $replyBox, 'new', null, 'dewawi-ea4@triage.test');
$teamCopy = $at($replyTeam, 'Rueckteam <rueckteam@triage.test>', 'Anfrage Ventile', 50, [], true, 'Gesendet');
$replyCases = [
	'in-reply-to' => [$at($replyBox, 'Vertrieb <vertrieb@anbieter-ea4.test>', 'AW: Anfrage Pumpen 3 bar', 3, ['In-Reply-To: <' . $mid($replyCopy) . '>']), 'answer'],
	'references sent' => [$at($replyBox, 'Shop <angebote@shop-ea4.test>', 'Ihr Angebot', 3, ['References: <start@shop-ea4.test> <dewawi-ea4@triage.test>']), 'answer'],
	'first reference' => [$at($replyBox, 'Händler <info@haendler-ea4.test>', 'Neue Preise', 3, ['References: <' . $mid($replyCopy) . '> <mitte@haendler-ea4.test> <letzte@haendler-ea4.test>']), 'answer'],
	'subject and sender only' => [$at($replyBox, 'Vertrieb <vertrieb@anbieter-ea4.test>', 'AW: Anfrage Pumpen 3 bar', 3), 'clear'],
	'middle reference only' => [$at($replyBox, 'Händler <info@haendler-ea4.test>', 'Mehr Preise', 3, ['References: <start@haendler-ea4.test> <' . $mid($replyCopy) . '> <ende@haendler-ea4.test>']), 'clear'],
	'other mailbox' => [$at($replyBox, 'Agentur <info@agentur-ea4.test>', 'AW: Bestellung anderswo', 3, ['In-Reply-To: <' . $mid($otherCopy) . '>']), 'clear'],
	'spam' => [$at($replyBox, 'Gewinn <gewinn@spam-ea4.test>', 'AW: Anfrage Pumpen 3 bar', 3, ['X-Spam-Flag: YES', 'In-Reply-To: <' . $mid($replyCopy) . '>']), 'clear'],
];
foreach ($replyCases as [$id]) $result($id, 'Werbung');
$teamAnswer = $at($replyTeam, 'Vertrieb <vertrieb@ventile-ea4.test>', 'AW: Anfrage Ventile', 3, ['In-Reply-To: <' . $mid($teamCopy) . '>']);
$teamAdvert = $at($replyTeam, 'Vertrieb <vertrieb@ventile-ea4.test>', 'AW: Anfrage Ventile', 3);
foreach ([$teamAnswer, $teamAdvert] as $id) $result($id, 'Werbung');
$replyOpen = $rowsOf(2110, $replyBox, ['view' => 'open']);
$replyGot = array_map(static fn(array $case) => isset($replyOpen[$case[0]]) ? [(int)$replyOpen[$case[0]]['openrank'], $replyOpen[$case[0]]['businesssign']] : 'clear', $replyCases);
check($replyGot === array_map(static fn(array $case) => $case[1] === 'answer' ? [7, 'answer'] : 'clear', $replyCases)
	&& $texts('de_DE', ['MAIL_OPEN_CHECK_ANSWER']) === 'Antwort auf eine eigene Nachricht – kurz prüfen, ob etwas zu tun ist'
	&& $texts('en_US', ['MAIL_OPEN_CHECK_ANSWER']) === 'A reply to an own message – check briefly whether anything is to be done',
	'Advertising by the AI that replies to an own message is open to check while unread; subject and sender alone, another mailbox and spam are not: ' . json_encode($replyGot));
$teamOpen = $rowsOf(2110, $replyTeam, ['view' => 'open']);
check(isset($teamOpen[$teamAnswer]) && !isset($teamOpen[$teamAdvert]), 'Shared mailbox: the reply is an open request, the same subject and sender without reference is advertising: ' . json_encode(array_keys($teamOpen)));
// Read: the replies are to check under Aufräumen ("Antwort auf eigene Nachricht"), never moved with "all"; the others go.
foreach (array_column($replyCases, 0) as $id) $inbox(2110)->mark($id, true);
$replyTidy = array_column($rowsOf(2110, $replyBox, ['view' => 'tidy']), 'tidydoubt', 'id');
$replyOffer = $inbox(2110)->moveOffer($replyBox, null, ['view' => 'tidy'] + Mail_Model_Inbox::filter([]), $utc);
$replyStart = $inbox(2110)->moveStart($replyBox, null, ['view' => 'tidy'], $utc, $allOf($replyOffer, []));
$replyMoved = array_map('intval', $db->fetchCol('SELECT mailmessageid FROM mailmoveitem WHERE moveid = ? ORDER BY mailmessageid', [(int)$replyStart['job']]));
$db->delete('mailmoveitem', ['moveid = ?' => (int)$replyStart['job']]);
$db->delete('mailmove', ['id = ?' => (int)$replyStart['job']]);
$answers = array_column(array_filter($replyCases, static fn(array $case) => $case[1] === 'answer'), 0);
$advertising = array_column(array_filter($replyCases, static fn(array $case) => $case[1] === 'clear'), 0);
sort($advertising);
check(array_map(static fn(int $id) => $replyTidy[$id] ?? 'missing', $answers) === ['answer', 'answer', 'answer'] && $replyOffer['doubts'] === 3 && $replyMoved === $advertising
	&& !array_key_exists($replyCases['spam'][0], array_filter($replyTidy)) && array_key_exists($replyCases['spam'][0], $replyTidy)
	&& !array_intersect(array_keys($rowsOf(2110, $replyBox, ['view' => 'open'])), $answers) && $inbox(2110)->tidyState($inbox(2110)->message($answers[0]))['doubt'] === 'answer',
	'Read: the replies are to check one by one and never part of "all"; the advertising without reference goes: ' . json_encode([array_intersect_key($replyTidy, array_flip($answers)), $replyOffer['doubts'], $replyMoved]));
check(CountingProvider::$calls === $callsBefore && (int)$db->fetchOne("SELECT COUNT(*) FROM mailmessage WHERE mailboxid IN (?, ?) AND folder NOT IN ('INBOX', 'Gesendet')", [$replyBox, $replyTeam]) === 0,
	'Replies to own messages: no AI request, nothing moved');

// What instruction version 4 returns for platform advertising, file transfers and account messages of a platform takes
// effect through the existing holds and doubts only (B+D): advertising of a partner is clear, with a deadline or an unclear
// reply it is to check; a transfer of files to us with its expiry and an own transfer that failed are held; an own transfer
// that was downloaded is no advertising and to check, never part of "all"; an invoice of a platform is held as business.
// Stored results, no AI request.
$v4Box = $box('Version 4', 'personal', 2110, [2110 => 0]);
foreach (['INBOX' => 'inbox', 'Papierkorb' => 'trash'] as $folder => $role) $db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $v4Box, 'name' => $folder, 'role' => $role, 'pathdelimiter' => '/', 'selectable' => 1, 'created' => $now]);
$callsBefore = CountingProvider::$calls;
$v4Cases = [
	'partner offer' => [$at($v4Box, 'Marktplatz <partner@marktplatz-v4.test>', 'Empfehlungen unserer Partner für Sie', 3, [$heads['list']]), ['Werbung', 'normal', 'nein'], 'clear'],
	'sponsor deadline' => [$at($v4Box, 'Verband <sponsor@verband-v4.test>', 'Sponsorenangebot nur bis Freitag', 3, [$heads['bulk']]), ['Werbung', 'normal', 'nein', 'nur bis Freitag'], 'deadline'],
	'circular unclear' => [$at($v4Box, 'Verband <rundschreiben@verband-v4.test>', 'Rundschreiben Januar', 3, [$heads['list']]), ['Werbung', 'normal', 'unklar'], 'unclear'],
	'transfer to us' => [$at($v4Box, 'Transfer <noreply@transfer-v4.test>', 'Dateien für Sie bereit', 3, [$heads['auto']]), ['Sonstiges', 'normal', 'nein', '03.01.2027'], 'hold'],
	'own transfer downloaded' => [$at($v4Box, 'Transfer <status@transfer-v4.test>', 'Ihre Dateien wurden heruntergeladen', 3, [$heads['auto']]), ['Sonstiges', 'normal', 'nein'], 'notadvert'],
	'own transfer failed' => [$at($v4Box, 'Transfer <fehler@transfer-v4.test>', 'Übertragung fehlgeschlagen', 3, [$heads['auto']]), ['Sonstiges', 'normal', 'ja'], 'hold'],
	'platform invoice' => [$at($v4Box, 'Marktplatz <rechnung@marktplatz-v4.test>', 'Ihre Rechnung ist verfügbar', 3, [$heads['auto']]), ['Buchhaltung', 'normal', 'nein'], 'hold'],
];
foreach ($v4Cases as [$id, $ai]) $result($id, ...$ai);
$v4Tidy = array_column($rowsOf(2110, $v4Box, ['view' => 'tidy']), 'tidydoubt', 'id');
$v4Got = array_map(static fn(array $case) => array_key_exists($case[0], $v4Tidy) ? ($v4Tidy[$case[0]] ?? 'clear') : 'hold', $v4Cases);
check($v4Got === array_map(static fn(array $case) => $case[2], $v4Cases), 'Version 4: partner advertising clear, with a deadline or unclear to check, transfers and platform invoices held or to check: ' . json_encode($v4Got));
$v4Offer = $inbox(2110)->moveOffer($v4Box, null, ['view' => 'tidy'] + Mail_Model_Inbox::filter([]), $utc);
$v4Start = $inbox(2110)->moveStart($v4Box, null, ['view' => 'tidy'], $utc, $allOf($v4Offer, []));
$v4Moved = array_map('intval', $db->fetchCol('SELECT mailmessageid FROM mailmoveitem WHERE moveid = ?', [(int)$v4Start['job']]));
$db->delete('mailmoveitem', ['moveid = ?' => (int)$v4Start['job']]);
$db->delete('mailmove', ['id = ?' => (int)$v4Start['job']]);
$v4Open = $rowsOf(2110, $v4Box, ['view' => 'open']);
check($v4Moved === [$v4Cases['partner offer'][0]] && isset($v4Open[$v4Cases['transfer to us'][0]], $v4Open[$v4Cases['own transfer failed'][0]])
	&& !array_intersect_key($v4Open, array_flip([$v4Cases['partner offer'][0], $v4Cases['sponsor deadline'][0], $v4Cases['circular unclear'][0], $v4Cases['own transfer downloaded'][0]]))
	&& CountingProvider::$calls === $callsBefore, 'Version 4: "all" moves the partner advertising only; the transfer to us and the failed one are open, advertising and the download are not: ' . json_encode([$v4Moved, array_keys($v4Open)]));

// Released by a person (the user's option 2 for VM-63): a series not checked yet goes with "all" only once a person released
// exactly the messages it has now, bound by number and digest; a later message of the series is to check again, every other
// doubt stays, an AI result arriving later holds as always, only the owner or an editor releases, and the undo takes back
// only the own release. "Behalten" of the group also takes released messages. No AI request, nothing moved.
// The List-Id alone lifts only the doubt "not checked yet": a document and a reply to an own message of the same series keep
// theirs, and a message with a need for action in it holds and makes the whole series one to check again (KO, VM-63 (a)).
// The release asks no AI check: no work item, bulk run, usage or provider call (KO, VM-63 (b)).
$releaseBox = $box('Freigabe', 'personal', 2110, [2110 => 0]);
foreach (['INBOX' => 'inbox', 'Papierkorb' => 'trash'] as $folder => $role) $db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $releaseBox, 'name' => $folder, 'role' => $role, 'pathdelimiter' => '/', 'selectable' => 1, 'created' => $now]);
$callsBefore = CountingProvider::$calls;
$unchecked = [];
for ($i = 1; $i <= 4; $i++) $unchecked[] = $at($releaseBox, 'Aktion <news@aktion-y.test>', "Aktion $i", 10 + $i, ['List-Id: <aktion-y.test>']);
sort($unchecked);
$result($releaseDeadline = $at($releaseBox, 'Aktion <news@aktion-y.test>', 'Aktion mit Frist', 9, ['List-Id: <aktion-y.test>']), 'Werbung', 'normal', 'nein', '31.12.2026');
$releaseOwn = $at($releaseBox, 'Freigabe <freigabe@triage.test>', 'Unsere Bestellung 4712', 40, [], true, 'Gesendet');
$releaseFile = $import($releaseBox, $raw('Aktion <news@aktion-y.test>', 'Aktion mit Datei', $date(15), ['List-Id: <aktion-y.test>'], 'Text', true));
$releaseAnswer = $at($releaseBox, 'Aktion <news@aktion-y.test>', 'Aktion zur Bestellung 4712', 16, ['List-Id: <aktion-y.test>', 'In-Reply-To: <' . $mid($releaseOwn) . '>']);
$releaseKept = [$releaseFile => 'document', $releaseAnswer => 'answer'];
$releaseGroup = $releaseBox . '.news.' . hash('sha256', 'list:aktion-y.test');
$releaseGroups = array_column($inbox(2110)->tidy($releaseBox, null, [], $utc)['groups'], null, 'id');
$releaseOffer = isset($releaseGroups[$releaseGroup]) ? $inbox(2110)->groupKeeps([$releaseGroups[$releaseGroup]], [], $utc, 'release')[$releaseGroup] ?? null : null;
$releaseDoubts = static fn() => array_filter(array_column($rowsOf(2110, $releaseBox, ['view' => 'tidy']), 'tidydoubt', 'id'));
$releaseLogs = static fn() => (int)$db->fetchOne("SELECT COUNT(*) FROM mailfollowlog WHERE mailboxid = ? AND action = 'mark' AND value = 'release'", [$releaseBox]);
$releaseOpen = array_keys($rowsOf(2110, $releaseBox, ['view' => 'open']));
sort($releaseOpen);
$releaseOpenExpected = array_keys($releaseKept);
sort($releaseOpenExpected);
check(($releaseOffer['count'] ?? 0) === 4 && $releaseDoubts() == array_fill_keys($unchecked, 'unchecked') + [$releaseDeadline => 'deadline']
	&& $inbox(2110)->groupMoves($releaseBox, null, [$releaseGroups[$releaseGroup]], [], $utc) === [] && $releaseOpen === $releaseOpenExpected,
	'Before: four not checked yet, one with a deadline, a document and a reply to an own message to check, no move of the group; open the document and the reply each on their own, the deadline of'
	. ' advertising is to check under "Aufräumen" only (C); release offered for the four only: '
	. json_encode([$releaseOffer['count'] ?? null, $releaseDoubts(), $releaseOpen]));
// Read, the document and the reply are no longer open and to check under "Aufräumen" with their reasons.
foreach (array_keys($releaseKept) as $id) $inbox(2110)->mark($id, true);
check($releaseDoubts() == array_fill_keys($unchecked, 'unchecked') + [$releaseDeadline => 'deadline'] + $releaseKept && !array_intersect_key($rowsOf(2110, $releaseBox, ['view' => 'open']), $releaseKept),
	'Read: the document and the reply to an own message are to check under "Aufräumen", not open: ' . json_encode($releaseDoubts()));
check(fails(fn() => $inbox(2110)->keepGroup($groupFilter($releaseGroup), $utc, $releaseOffer['upto'], str_repeat('0', 64), 'release')) === 'MAIL_KEEP_CHANGED/0'
	&& fails(fn() => $inbox(2110)->keepGroup($groupFilter($releaseGroup), $utc, $releaseOffer['upto'], $releaseOffer['digest'])) === 'MAIL_KEEP_CHANGED/0'
	&& fails(fn() => $inbox(2110)->keepGroup($groupFilter($releaseGroup), $utc, $releaseOffer['upto'], $releaseOffer['digest'], 'tidy')) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $inbox(2111)->keepGroup($groupFilter($releaseGroup), $utc, $releaseOffer['upto'], $releaseOffer['digest'], 'release')) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $inbox(2104, 2)->keepGroup($groupFilter($releaseGroup), $utc, $releaseOffer['upto'], $releaseOffer['digest'], 'release')) === 'MAIL_NOT_FOUND/404'
	&& $inbox(2111)->groupKeeps([$releaseGroups[$releaseGroup]], [], $utc, 'release') === [] && $marks($releaseBox) === 0 && $releaseLogs() === 0,
	'Refused: another digest, the digest of keeping, another mark, a non-member, another tenant; nothing marked');
$aiRows = static fn() => $db->fetchRow('SELECT (SELECT COUNT(*) FROM mailai WHERE clientid = 1) AS ai, (SELECT COUNT(*) FROM mailaibulk WHERE clientid = 1) AS bulk,'
	. ' (SELECT COALESCE(SUM(calls), 0) FROM mailaiusage WHERE clientid = 1) AS used');
$aiBefore = $aiRows();
$released = $inbox(2110)->keepGroup($groupFilter($releaseGroup), $utc, $releaseOffer['upto'], $releaseOffer['digest'], 'release');
sort($released);
check($aiRows() == $aiBefore && CountingProvider::$calls === $callsBefore, 'The release asks no AI check: no work item, bulk run, usage or provider call (VM-63 (b))');
check(!array_intersect(array_keys($releaseKept), $released) && $db->fetchCol('SELECT id FROM mailmessage WHERE id IN (' . implode(',', array_keys($releaseKept)) . ') AND mark IS NOT NULL') === [],
	'The List-Id alone releases nothing but the doubt of not checked yet: the document and the reply to an own message of the series stay unmarked (VM-63 (a))');
$releaseLate = $at($releaseBox, 'Aktion <news@aktion-y.test>', 'Aktion 5', 1, ['List-Id: <aktion-y.test>']);
$releaseMove = $inbox(2110)->groupMoves($releaseBox, null, [$releaseGroups[$releaseGroup]], [], $utc)[$releaseGroup] ?? [];
$releaseAll = $inbox(2110)->moveOffer($releaseBox, null, ['view' => 'tidy'] + Mail_Model_Inbox::filter([]), $utc);
$releaseIds = $releaseMove['ids'] ?? [];
sort($releaseIds);
check($released === $unchecked && $db->fetchPairs('SELECT id, CONCAT(mark, \':\', markby) FROM mailmessage WHERE id IN (' . implode(',', $unchecked) . ')') == array_fill_keys($unchecked, 'release:2110') && $releaseLogs() === 4
	&& $releaseDoubts() == [$releaseDeadline => 'deadline'] + $releaseKept && $releaseIds === $unchecked && $releaseAll['count'] === 4 && $releaseAll['doubts'] === 3
	&& !array_intersect($unchecked, array_keys($rowsOf(2110, $releaseBox, ['view' => 'open']))) && isset($rowsOf(2110, $releaseBox, ['view' => 'open'])[$releaseLate]),
	'Released: exactly the four, logged; they go with "all" and with their group, not open; the deadline stays to check, the later arrival is open to check while unread: ' . json_encode([$released, $releaseDoubts(), $releaseIds, $releaseAll['count']]));
check(fails(fn() => $inbox(2110)->keepGroup($groupFilter($releaseGroup), $utc, $releaseOffer['upto'], $releaseOffer['digest'], 'release')) === 'MAIL_KEEP_CHANGED/0' && $releaseLogs() === 4, 'A second click releases nothing more');
// An AI result arriving later decides as always: urgent holds the released message.
$result($unchecked[0], 'Sonstiges', 'dringend');
check(!array_key_exists($unchecked[0], $rowsOf(2110, $releaseBox, ['view' => 'tidy'])) && isset($rowsOf(2110, $releaseBox, ['view' => 'open'])[$unchecked[0]]), 'Released, then checked urgent: held and open');
$db->delete('mailai', ['mailmessageid = ?' => $unchecked[0]]);
// A business message with a need for action in the same series (an order with a question, as from a platform): held and
// open, and as the series led to something the released ones are to check again; no release is offered (VM-63 (a)).
$result($releaseLate, 'Bestellung', 'normal', 'ja');
check(!array_key_exists($releaseLate, $rowsOf(2110, $releaseBox, ['view' => 'tidy'])) && isset($rowsOf(2110, $releaseBox, ['view' => 'open'])[$releaseLate])
	&& array_intersect_key($releaseDoubts(), array_flip($unchecked)) == array_fill_keys($unchecked, 'series') && $inbox(2110)->groupMoves($releaseBox, null, [$releaseGroups[$releaseGroup]], [], $utc) === []
	&& $inbox(2110)->moveOffer($releaseBox, null, ['view' => 'tidy'] + Mail_Model_Inbox::filter([]), $utc)['count'] === 0
	&& ($inbox(2110)->groupKeeps([$releaseGroups[$releaseGroup]], [], $utc, 'release')[$releaseGroup]['count'] ?? 0) === 0,
	'Released, then a business message with a reply asked in the series: held and open, the released ones to check again, nothing goes with "all", no release offered: ' . json_encode($releaseDoubts()));
$db->delete('mailai', ['mailmessageid = ?' => $releaseLate]);
// Undo: only the own release; another user's mark stays.
$db->update('mailmessage', ['markby' => 2111], ['id = ?' => $unchecked[3]]);
check($inbox(2111)->unkeep($unchecked, 'release') === 0 && $inbox(2110)->unkeep($unchecked) === 0 && $inbox(2110)->unkeep($unchecked, 'release') === 3
	&& $releaseDoubts() == array_fill_keys(array_slice($unchecked, 0, 3), 'unchecked') + [$releaseDeadline => 'deadline'] + $releaseKept && $releaseLogs() === 4,
	'Undo: only the own release, then to check again; undoing a keep takes no release');
// "Behalten" of the group takes the released one with the others; undone again, it is not checked yet. The later arrival,
// unread, is open to check and so no member of the group.
$groupKeep = $inbox(2110)->groupKeeps([$releaseGroups[$releaseGroup]], [], $utc)[$releaseGroup];
$keptGroup = $inbox(2110)->keepGroup($groupFilter($releaseGroup), $utc, $groupKeep['upto'], $groupKeep['digest']);
sort($keptGroup);
$groupMembers = [...$unchecked, $releaseDeadline, ...array_keys($releaseKept)];
sort($groupMembers);
check($groupKeep['count'] === 7 && $keptGroup === $groupMembers && $inbox(2110)->unkeep($keptGroup) === 7
	&& $releaseDoubts() == array_fill_keys($unchecked, 'unchecked') + [$releaseDeadline => 'deadline'] + $releaseKept && isset($rowsOf(2110, $releaseBox, ['view' => 'open'])[$releaseLate])
	&& CountingProvider::$calls === $callsBefore && (int)$db->fetchOne("SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND folder NOT IN ('INBOX', 'Gesendet')", [$releaseBox]) === 0,
	'Kept as a group: the released one too; undone, all to check again; no AI request, nothing moved');

// --- A notice about an account or its security (L1) -------------------------------------------------------------------
// A list or advertising message that names a password, a sign-in, a code to confirm, two factors or access nobody asked for
// in its subject or the start of its text is checked one by one: never part of "all", whatever the AI found and also after
// a release of its series; plain advertising goes as before, suspected spam stays spam. Own mailboxes of 2113, personal
// and shared; neutral texts in German, English and Turkish.
$db->insert('user', ['id' => 2113, 'name' => 'Triage 2113', 'password' => 'fixture', 'clientid' => 1, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$accountBoxes = ['personal' => $box('Konten', 'personal', 2113, [2113 => 0]), 'shared' => $box('Kontenteam', 'shared', null, [2113 => 1])];
// The shared one on the server, with the right to move: "all" is offered in both.
$db->update('mailbox', ['imaphost' => 'mail.test', 'imapport' => 993, 'imapsecurity' => 'tls', 'imapuser' => 'x'], ['id = ?' => $accountBoxes['shared']]);
$db->update('mailboxuser', ['canmove' => 1], ['mailboxid = ?' => $accountBoxes['shared']]);
foreach ($accountBoxes as $mailbox) foreach (['INBOX' => 'inbox', 'Papierkorb' => 'trash'] as $folder => $role)
	$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $mailbox, 'name' => $folder, 'role' => $role, 'pathdelimiter' => '/', 'selectable' => 1, 'created' => $now]);
foreach ($accountBoxes as $type => $accountBox) {
	$series = 0;
	$news = static function (string $subject, string $body = 'Text', array $headers = []) use ($import, $raw, $date, $accountBox, $type, &$series): int {
		$series++;
		return $import($accountBox, $raw("Dienst <news$series@dienst.test>", $subject, $date(5), $headers ?: ["List-Id: <s$series.$type.dienst.test>"], $body), true);
	};
	$cases = ['advert' => $news('Winteraktion: 20 % auf Zubehör'), 'valves' => $news('Sicherheitsventile im Angebot'), 'header' => $news('Unser Dezember', "Mein Konto | Login | Warenkorb\nNeue Modelle im Shop"),
		'late' => $news('Neuheiten', str_repeat('Neue Modelle im Shop. ', 80) . 'Passwort vergessen?'), 'signin' => $news('Neue Anmeldung bei Ihrem Kundenportal'),
		'text' => $news('Information', "Guten Tag,\nIhr Passwort wurde soeben geändert."), 'english' => $news('Security alert for your account', 'Text', ['Auto-Submitted: auto-generated']),
		'turkish' => $news('ŞÜPHELİ GİRİŞ DENEMESİ'), 'released' => $news('Ihr Bestätigungscode'), 'plainreleased' => $news('Wochenangebote'),
		'spam' => $news('Passwort abgelaufen', 'Text', ['X-Spam-Flag: YES'])];
	foreach (['advert', 'valves', 'header', 'late', 'signin', 'text', 'turkish'] as $name) $result($cases[$name], 'Werbung');
	$db->update('mailmessage', ['mark' => 'release', 'markby' => 2113, 'marked' => $now], ['id IN (?)' => [$cases['released'], $cases['plainreleased']]]);
	$accountRows = $rowsOf(2113, $accountBox, ['view' => 'tidy']);
	$accountDoubts = array_map(static fn(int $id) => array_key_exists($id, $accountRows) ? $accountRows[$id]['tidydoubt'] : 'missing', $cases);
	$accountOffer = $inbox(2113)->moveOffer($accountBox, null, ['view' => 'tidy'] + Mail_Model_Inbox::filter([]), $utc);
	$accountState = $inbox(2113)->tidyState($inbox(2113)->message($cases['text']));
	check($accountDoubts === ['advert' => null, 'valves' => null, 'header' => null, 'late' => null, 'signin' => 'account', 'text' => 'account', 'english' => 'account', 'turkish' => 'account',
		'released' => 'account', 'plainreleased' => null, 'spam' => null] && $accountRows[$cases['spam']]['tidykind'] === 'spam' && $accountOffer['count'] === 6 && $accountOffer['doubts'] === 5
		&& $accountState['doubt'] === 'account' && Mail_Model_Inbox::doubtKeys('account', []) === ['MAIL_TIDY_DOUBT_ACCOUNT'],
		"A notice about an account is to check one by one, not part of \"all\" ($type): " . json_encode([$accountDoubts, $accountOffer['count'] ?? null, $accountOffer['doubts'] ?? null]));
}

// Business mail sent through a list or a service is never part of "all" (block 1 of 1.3.4), in both kinds of mailbox: a
// request, a file transfer of a person, an order confirmation forwarded without own text (manual check), and advertising
// with a deadline a person confirmed (an open obligation). Real advertising series stay selectable together.
foreach ($accountBoxes as $type => $accountBox) {
	$series = 100;
	$listed = static function (string $subject, string $body = 'Text', array $headers = [], bool $attachment = false) use ($import, $raw, $date, $accountBox, $type, &$series): int {
		$series++;
		return $import($accountBox, $raw("Dienst <news$series@dienst.test>", $subject, $date(6), $headers ?: ["List-Id: <s$series.$type.dienst.test>"], $body, $attachment), true);
	};
	$business = ['request' => $listed('Anfrage: Angebot für drei Verdampfer'), 'transfer' => $listed('Sie haben 3 Dateien erhalten', 'Ein Kunde hat Ihnen Zeichnungen übertragen.', ['Auto-Submitted: auto-generated']),
		'forward' => $listed('WG: Auftragsbestätigung', '', [], true), 'obligation' => $listed('Aktion: Messestand buchen'), 'advert' => $listed('Neue Modelle im Shop'), 'advert2' => $listed('Sonderpreise im Januar')];
	$result($business['request'], 'Angebotsanfrage', 'normal', 'ja');
	$result($business['transfer'], 'Sonstiges');
	$result($business['forward'], '', 'normal', 'nein', '', '', 'manual');
	$result($business['obligation'], 'Werbung');
	$result($business['advert'], 'Werbung');
	$result($business['advert2'], 'Werbung');
	$db->insert('mailfollow', ['clientid' => 1, 'mailboxid' => $accountBox, 'mailmessageid' => $business['obligation'], 'userid' => 0, 'deadline' => gmdate('Y-m-d', time() + 86400), 'deadlineset' => 1, 'revision' => 1,
		'changedby' => 2113, 'changed' => $now]);
	$tidyBusiness = $rowsOf(2113, $accountBox, ['view' => 'tidy']);
	$place = static fn(int $id) => !array_key_exists($id, $tidyBusiness) ? 'held' : ($tidyBusiness[$id]['tidydoubt'] === null ? 'all' : 'single');
	$places = array_map($place, $business);
	check($places['request'] === 'held' && $places['obligation'] === 'held' && in_array($places['transfer'], ['held', 'single'], true) && in_array($places['forward'], ['held', 'single'], true)
		&& $places['advert'] === 'all' && $places['advert2'] === 'all',
		"Business mail through a list or a service is held or checked one by one, never in \"all\"; advertising stays selectable ($type): " . json_encode($places));
}


// --- A failure named without an AI result, and urgency on the same day (Block 8) ---------------------------------------
// A message without an AI result whose own words name a failure or standstill leads its rank of work (shared mailbox) or
// to check (personal) with its reason; its rank, the counts and the first matters stay as they are. The noun alone, a text
// that says it is over, mass mail, an own message and a message with an AI result carry no sign. On the same due day the
// message the AI rated urgent comes first, also among the first matters. Own mailboxes of 2114.
$db->insert('user', ['id' => 2114, 'name' => 'Triage 2114', 'password' => 'fixture', 'clientid' => 1, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$signBoxes = ['personal' => $box('Meldungen', 'personal', 2114, [2114 => 0]), 'shared' => $box('Meldeteam', 'shared', null, [2114 => 1])];
$signs = [];
foreach ($signBoxes as $type => $signBox) {
	$mail = static fn(string $from, string $subject, string $body, int $hours, array $headers = []) => $import($signBox, $raw($from, $subject, $date($hours), $headers, $body));
	$signs[$type] = ['failure' => $mail('Markt Ost <technik@markt-ost.test>', 'Kühlraum', 'Die Kühlanlage ist ausgefallen. Bitte melden Sie sich.', 5),
		'plain' => $mail('Kunde West <kunde@west.test>', 'Frage', 'Haben Sie noch Termine frei?', 1),
		'cleared' => $mail('Markt Süd <technik@markt-sued.test>', 'Störung behoben', 'Die Anlage ist ausgefallen, die Störung ist inzwischen behoben.', 2),
		'noun' => $mail('Kältedienst <rechnung@kaeltedienst.test>', 'Rechnung', 'Anbei die Rechnung für den Ausfall letzte Woche und den Störungsdienst.', 3),
		'list' => $mail('Technik News <news@technik-news.test>', 'Anlage ausgefallen?', 'So steht Ihre Anlage nie still.', 4, ['List-Id: <news.technik-news.test>']),
		'checked' => $mail('Markt Nord <technik@markt-nord.test>', 'Kühlung steht still', 'Unsere Kühlung steht still.', 6),
		'own' => $mail(ucfirst($type === 'personal' ? 'meldungen' : 'meldeteam') . ' <' . ($type === 'personal' ? 'meldungen' : 'meldeteam') . '@triage.test>', 'Anlage ausgefallen', 'Die Anlage ist ausgefallen.', 7)];
	$result($signs[$type]['checked'], 'Service');
	$rows = $rowsOf(2114, $signBox, ['view' => 'open']);
	$rank = $type === 'personal' ? 7 : 4;
	$sign = array_map(static fn(int $id) => (int)($rows[$id]['opensign'] ?? -1), $signs[$type]);
	check((int)$rows[$signs[$type]['failure']]['openrank'] === $rank && (int)$rows[$signs[$type]['plain']]['openrank'] === $rank
		&& array_key_first(array_filter($rows, static fn(array $row) => (int)$row['openrank'] === $rank)) === $signs[$type]['failure'],
		"The failure without an AI result leads its rank ($type): " . json_encode(array_map(static fn(array $row) => [(int)$row['id'], (int)$row['openrank'], (int)$row['opensign']], array_values($rows))));
	check($sign['failure'] === 1 && $sign['plain'] === 0 && in_array($sign['cleared'], [0, -1], true) && in_array($sign['noun'], [0, -1], true) && in_array($sign['list'], [0, -1], true)
		&& in_array($sign['checked'], [0, -1], true) && in_array($sign['own'], [0, -1], true), "Only the failure in its own words carries the sign ($type): " . json_encode($sign));
	$counts = $inbox(2114)->start($signBox, null, Mail_Model_Inbox::filter([]), $utc);
	check(!in_array($signs[$type]['failure'], array_map('intval', array_column($counts['first'], 'id')), true), "The sign is no first matter ($type)");
}
// On the same due day the urgent one first: the calm one arrived later and came first before.
$dueBox = $signBoxes['shared'];
$calm = $import($dueBox, $raw('Bauleitung <bau@bauleitung.test>', 'Protokoll', $date(1), [], 'Bitte senden Sie das Protokoll heute.'));
$hasty = $import($dueBox, $raw('Werk Ost <werk@werk-ost.test>', 'Dichtungen', $date(3), [], 'Wir brauchen die Dichtungen heute, sonst steht die Montage.'));
$result($calm, 'Service', 'normal', 'nein', 'heute');
$result($hasty, 'Reklamation', 'dringend', 'nein', 'heute');
$db->query('UPDATE mailai SET duedate = ? WHERE mailmessageid IN (?, ?)', [gmdate('Y-m-d'), $calm, $hasty]);
$dueRows = array_keys(array_filter($rowsOf(2114, $dueBox, ['view' => 'open']), static fn(array $row) => (int)$row['openrank'] === 1));
$firstIds = array_map('intval', array_column($inbox(2114)->first($dueBox, null, [], $utc), 'id'));
$startFirst = array_map('intval', array_column($inbox(2114)->start($dueBox, null, Mail_Model_Inbox::filter([]), $utc)['first'], 'id'));
check($dueRows === [$hasty, $calm] && array_slice($firstIds, 0, 2) === [$hasty, $calm] && array_slice($startFirst, 0, 2) === [$hasty, $calm],
	'On the same due day the urgent one first, in the view, the first matters and the start view: ' . json_encode([$dueRows, $firstIds, $startFirst]));
// A security notice about an account (a new sign-in, a changed password), unread, is to check with its reason, also where
// it is no longer the newest of its series and after an AI result that found nothing to do; a code or link asked for, a
// notice read already and suspected spam carry no such sign, and the notice is in no tidy group as safe (Block 8).
$keyBox = $box('Sicherheitspost', 'personal', 2114, [2114 => 0]);
$key = static fn(string $subject, string $body, int $hours, array $headers = ['Auto-Submitted: auto-generated'], bool $seen = false, string $from = 'Portal <konto@portal.test>')
	=> $import($keyBox, $raw($from, $subject, $date($hours), $headers, $body), $seen);
$keys = ['code' => $key('Ihr Anmeldecode', 'Ihr Code lautet 482913. Er ist zehn Minuten gültig.', 1),
	'link' => $key('Ihr Anmeldelink', 'Mit diesem Link melden Sie sich an. Er ist 15 Minuten gültig.', 2),
	'alert' => $key('Neue Anmeldung bei Ihrem Konto', 'Wir haben eine neue Anmeldung von einem unbekannten Gerät festgestellt.', 3),
	'alertEn' => $key('Security alert', 'We noticed a new sign-in to your account from a new device.', 4),
	'changed' => $key('Kontoänderung', 'Das Passwort für Ihr Konto wurde geändert.', 5),
	'read' => $key('Neue Anmeldung bei Ihrem Konto', 'Wir haben eine neue Anmeldung festgestellt.', 6, ['Auto-Submitted: auto-generated'], true),
	'spam' => $key('Sicherheitswarnung: Konto gesperrt', 'Bestätigen Sie sofort Ihre Daten.', 7, ['X-Spam-Flag: YES'], false, 'Bank <info@bank-konto.test>')];
$result($keys['changed'], 'Sonstiges');
$keyRows = $rowsOf(2114, $keyBox, ['view' => 'open']);
$keyRank = array_map(static fn(int $id) => (int)($keyRows[$id]['openrank'] ?? -1), $keys);
$keySign = array_map(static fn(int $id) => (int)($keyRows[$id]['opensecurity'] ?? -1), $keys);
check($keyRank['alert'] === 7 && $keyRank['alertEn'] === 7 && $keyRank['changed'] === 7 && in_array($keyRank['link'], [0, -1], true) && in_array($keyRank['read'], [0, -1], true) && in_array($keyRank['spam'], [0, -1], true),
	'A security notice, unread, is to check; a link asked for and a read notice are not: ' . json_encode($keyRank));
check($keySign['alert'] === 1 && $keySign['alertEn'] === 1 && $keySign['changed'] === 1 && $keySign['code'] === 0 && in_array($keySign['link'], [0, -1], true)
	&& in_array($keySign['read'], [0, -1], true) && in_array($keySign['spam'], [0, -1], true), 'Only the security notices carry their reason: ' . json_encode($keySign));
$keyTidy = $allPages(2114, $keyBox, ['view' => 'tidy']);
check(!array_intersect([$keys['alert'], $keys['alertEn'], $keys['changed']], $keyTidy), 'No unread security notice is offered to tidy: ' . json_encode($keyTidy));
// The same at the end, in the mailboxes of the later cases (the personal mailbox of 2101 then holds 20,000 more).
$overlap = $inBoth([2102, 2103, 2106, 2107, 2108, 2109, 2110, 2111, 2112], [$trip]);
check(!$overlap['both'] && !$overlap['idleopen'] && $overlap['idle'] === $overlap['fits'] && $overlap['fits'] > 0 && $overlap['open'] > 300 - $overlap['fits'] && $overlap['tidy'] > 200
	&& $overlap['check'] > 0, 'Also in the later mailboxes: ' . json_encode($overlap));
// Clean up: work items, usage, the access and the settings as found; messages and mailboxes stay as fixtures, their AI
// hints off, so later checks of the tenant's setup see no released mailbox.
foreach (['mailai', 'mailaibulk', 'mailaiusage', 'mailaiaccess'] as $table) $db->query("DELETE FROM $table");
foreach ($access as $row) $db->insert('mailaiaccess', $row);
// The sent replies of the business signs are this suite's own: later flows count the drafts and sends of tenant 1.
$db->query('DELETE FROM mailsend WHERE userid = 2110 AND clientid IN (1, 2)');
$db->query('DELETE FROM maildraft WHERE userid = 2110 AND clientid IN (1, 2)');
check(!$db->fetchOne('SELECT COUNT(*) FROM maildraft WHERE userid = 2110') && !$db->fetchOne('SELECT COUNT(*) FROM mailsend WHERE userid = 2110'), 'The suite leaves no sent replies of its own');
$db->update('mailbox', ['aimode' => 'off'], ["clientid = 1 AND address LIKE '%@triage.test'"]);
file_put_contents($ini, $original);
Mail_Service_Ai::reset();
echo json_encode($measure, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
echo "PASS: $checks inbox triage checks\n";
