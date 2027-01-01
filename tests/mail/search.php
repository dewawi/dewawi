<?php

// Inbox search, filters, per-user read state and their isolation, then list performance with 20,000 synthetic messages.
require __DIR__ . '/bootstrap.php';
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
function fails(callable $run): string { try { $run(); return 'none'; } catch (Throwable $e) { return $e->getMessage() . '/' . $e->getCode(); } }
$db = Mail_Model_Database::adapter();
$zone = new DateTimeZone('Europe/Berlin');
$now = date('Y-m-d H:i:s');
// Users 31/32 share mailbox A, 31 alone has B; 33 is an active user without membership; 34 belongs to tenant 2.
foreach ([31 => 1, 32 => 1, 33 => 1, 34 => 2] as $user => $client) $db->insert('user', ['id' => $user, 'name' => 'Reader ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$box = static function (int $client, string $name) use ($db, $now): int {
	$db->insert('mailbox', ['clientid' => $client, 'name' => $name, 'address' => bin2hex(random_bytes(6)) . '@search.test', 'created' => $now]);
	return (int)$db->lastInsertId();
};
[$a, $b, $c] = [$box(1, 'Search A'), $box(1, 'Search B'), $box(2, 'Search C')];
foreach ([[$a, 31, 1], [$a, 32, 1], [$b, 31, 1], [$c, 34, 2]] as [$mailbox, $user, $client]) $db->insert('mailboxuser', ['clientid' => $client, 'mailboxid' => $mailbox, 'userid' => $user, 'created' => $now]);
$message = static function (int $mailbox, array $fields) use ($db, $now): int {
	static $n = 0; $n++;
	$client = (int)$db->fetchOne('SELECT clientid FROM mailbox WHERE id = ?', [$mailbox]);
	$fields += ['subject' => 'Message ' . $n, 'fromname' => null, 'fromaddress' => 'sender@search.test', 'recipients' => null, 'cc' => null, 'bodytext' => null, 'receivedutc' => '2026-12-05 10:00:00',
		'attachmentcount' => 0, 'seenatimport' => 0, 'serverremoved' => null];
	$fields['searchtext'] ??= Mail_Service_Import::searchText($fields['bodytext'], null, $fields['recipients'], $fields['cc']);
	$db->insert('mailmessage', $fields + ['clientid' => $client, 'mailboxid' => $mailbox, 'sourcekey' => hash('sha256', 'search' . $n . random_bytes(8)), 'source' => 'import', 'parsestatus' => 'complete',
		'rawpath' => 'files/mail/search/' . $n, 'rawsize' => 1, 'rawsha256' => str_repeat('a', 64), 'created' => $now]);
	return (int)$db->lastInsertId();
};
$recipient = json_encode([['name' => 'Jörg Empfänger', 'address' => 'joerg@kunde.test']], JSON_UNESCAPED_UNICODE);
$offer = $message($a, ['subject' => 'Angebot Pumpenanlage', 'fromname' => 'Anna Kundin', 'fromaddress' => 'anna@kunde.test', 'recipients' => $recipient, 'bodytext' => 'Bitte um Preis für Förderpumpe.', 'attachmentcount' => 2]);
$greeting = $message($a, ['subject' => 'Grüße aus Köln', 'fromaddress' => 'koeln@example.test', 'receivedutc' => '2026-11-30 23:30:00', 'seenatimport' => 1]);
$percent = $message($a, ['subject' => 'Rabatt 100% sofort', 'receivedutc' => '2026-12-02 08:00:00']);
$underscore = $message($a, ['subject' => 'file_name check', 'receivedutc' => '2026-12-03 08:00:00']);
$removed = $message($a, ['subject' => 'Angebot zurückgezogen', 'serverremoved' => $now]);
$second = $message($b, ['subject' => 'Angebot Zweitpostfach', 'cc' => json_encode([['name' => '', 'address' => 'kopie@kunde.test']])]);
$foreign = $message($c, ['subject' => 'Angebot Fremdmandant']);
$ids = static fn(array $list) => array_map('intval', array_column($list['rows'], 'id'));
$find = static function (array $input, ?int $mailbox = null) use ($zone, $ids): array { return $ids((new Mail_Model_Inbox())->messages($mailbox, 1, Mail_Model_Inbox::filter($input), $zone)); };

// --- Search: scoping first, full-text words, prefix, umlauts, recipients, body; no JSON field names ---
mailActor(31, 1);
check($find([]) === [$second, $offer, $underscore, $percent, $greeting], 'Default list: memberships only, server-removed hidden, newest first');
check($find(['q' => 'angebot']) === [$second, $offer], 'Subject word across member mailboxes, case-insensitive');
check($find(['q' => 'Angebot'], $a) === [$offer], 'Search within one mailbox');
check($find(['q' => 'Pump']) === [$offer] && $find(['q' => 'förderpumpe']) === [$offer], 'Prefix and umlaut body search');
check($find(['q' => 'anna@kunde.test']) === [$offer] && $find(['q' => 'Jörg']) === [$offer] && $find(['q' => 'joerg@kunde.test']) === [$offer], 'Sender and recipient name/address');
check($find(['q' => 'kopie']) === [$second], 'CC address');
check($find(['q' => 'Grüße Köln']) === [$greeting] && $find(['q' => 'Angebot Köln']) === [], 'All words required');
check($find(['q' => 'name']) === [] && $find(['q' => 'address']) === [], 'Stored JSON field names match nothing');
check($find(['q' => 'the Angebot']) === [$second, $offer], 'Stopwords ignored next to real words');
check($find(['q' => '%']) === [$percent] && $find(['q' => '_']) === [$underscore], 'Short queries: LIKE wildcards escaped');
check($find(['q' => '+angebot -pumpenanlage "x* (y) ~z <w> @']) === [$offer], 'Boolean operators are not interpreted: words stay required');
check($find(['q' => "' OR 1=1 -- "]) === [] && $find(['q' => str_repeat('Angebot ', 200)]) === [$second, $offer], 'Injection text and overlong queries are harmless');
check(mb_strlen(Mail_Model_Inbox::filter(['q' => str_repeat('ä', 500)])['q']) === Mail_Model_Inbox::QUERY_LENGTH && Mail_Model_Inbox::filter(['q' => ['x']])['q'] === '', 'Query length limit and type check');
check($find(['q' => 'Fremdmandant']) === [] && $find(['q' => 'zurückgezogen']) === [], 'Foreign tenant and server-removed messages are not found');
check($find(['q' => 'zurückgezogen', 'removed' => '1']) === [$removed] && in_array($removed, $find(['removed' => '1']), true), 'Server-removed messages on request');

// --- Filters: unread, attachments, tenant-local date range ---
check($find(['unread' => '1']) === [$second, $offer, $underscore, $percent], 'Unread: initial state from import');
check($find(['attachments' => '1']) === [$offer], 'Attachments filter');
check($find(['from' => '2026-12-01', 'to' => '2026-12-01']) === [$greeting], 'Dates are days in the tenant time zone (23:30 UTC = next day in Berlin)');
check($find(['from' => '2026-12-02', 'to' => '2026-12-03']) === [$underscore, $percent], 'Inclusive date range');
check(Mail_Model_Inbox::filter(['from' => '2026-02-30', 'to' => '12/01/2026', 'unread' => 'yes'])['from'] === null && Mail_Model_Inbox::filter(['to' => '12/01/2026'])['to'] === null && !Mail_Model_Inbox::filter(['unread' => 'yes'])['unread'], 'Invalid filter values ignored');
check(fails(fn() => (new Mail_Model_Inbox())->messages($c, 1)) === 'MAIL_NOT_FOUND/404', 'Foreign mailbox filter rejected');

// --- Read state: per user, POST-only changes in the model, nothing stored by reading ---
$rows = static fn() => (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessageuser WHERE mailmessageid IN (?, ?, ?, ?, ?, ?, ?)', [$offer, $greeting, $percent, $underscore, $removed, $second, $foreign]);
$inbox = new Mail_Model_Inbox();
check((int)$inbox->message($offer)['seen'] === 0 && (int)$inbox->message($greeting)['seen'] === 1 && $rows() === 0, 'Reading a message stores nothing');
$unread = static fn(): array => array_column((new Mail_Model_Inbox())->mailboxes(), 'unread', 'id');
check($unread() === [$a => 3, $b => 1], 'Unread counters per mailbox exclude server-removed and read messages');
$inbox->mark($offer, true);
$inbox->mark($greeting, false);
check((int)$inbox->message($offer)['seen'] === 1 && (int)$inbox->message($greeting)['seen'] === 0 && $unread() === [$a => 3, $b => 1], 'Read and unread per message');
check(fails(fn() => $inbox->mark($foreign, true)) === 'MAIL_NOT_FOUND/404' && fails(fn() => $inbox->mark(999999, true)) === 'MAIL_NOT_FOUND/404', 'Foreign and missing messages cannot be marked');
mailActor(32, 1);
check((int)(new Mail_Model_Inbox())->message($offer)['seen'] === 0 && (int)(new Mail_Model_Inbox())->message($greeting)['seen'] === 1 && $unread() === [$a => 3], 'Read state is per user');
check(fails(fn() => (new Mail_Model_Inbox())->mark($second, true)) === 'MAIL_NOT_FOUND/404', 'Member of A cannot mark messages of B');
mailActor(31, 1);
check((new Mail_Model_Inbox())->markAll(null, Mail_Model_Inbox::filter(['q' => 'Angebot']), $zone) === 1 && $unread() === [$a => 3, $b => 0], 'Mark all read follows the search');
check((new Mail_Model_Inbox())->markAll($a, Mail_Model_Inbox::filter([]), $zone) === 3 && $unread() === [$a => 0, $b => 0], 'Mark all read in one mailbox');
check((int)$db->fetchOne('SELECT COUNT(*) FROM mailmessageuser WHERE mailmessageid IN (?, ?)', [$removed, $foreign]) === 0 && !$db->fetchOne('SELECT 1 FROM mailmessageuser WHERE userid <> 31 AND mailmessageid IN (?, ?, ?)', [$offer, $greeting, $second]), 'Mark all touches neither hidden, foreign nor other users\' state');
foreach ([[33, 1, 0], [4, 1, 1], [34, 2, 0], [31, 2, 0]] as [$user, $client, $admin]) {
	mailActor($user, $client, $admin);
	// A member switched to another tenant has no mail access there at all.
	check(fails(fn() => (new Mail_Model_Inbox())->mark($offer, true)) === ($user === 31 ? 'MAIL_DENIED/403' : 'MAIL_NOT_FOUND/404'), 'Non-members, administrators and other tenants cannot mark: ' . $user . '/' . $client);
}
mailActor(33, 1);
check((new Mail_Model_Inbox())->markAll(null, [], $zone) === 0, 'Mark all without membership changes nothing');
mailActor(34, 2);
check($find(['q' => 'Angebot']) === [$foreign] && (new Mail_Model_Inbox())->markAll(null, [], $zone) === 1 && (int)$db->fetchOne('SELECT seen FROM mailmessageuser WHERE userid = 34 AND mailmessageid = ?', [$foreign]) === 1
	&& (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessageuser WHERE userid = 34') === 1, 'Tenant 2 member sees and marks only own tenant');

// --- Performance: 20,000 synthetic messages in mailbox A ---
$words = ['Angebot', 'Rechnung', 'Lieferung', 'Anfrage', 'Reklamation', 'Termin', 'Bestellung', 'Pumpe', 'Ventil', 'Wartung'];
$started = microtime(true);
for ($chunk = 0; $chunk < 40; $chunk++) {
	$values = [];
	for ($i = 0; $i < 500; $i++) {
		$n = $chunk * 500 + $i;
		$subject = $words[$n % 10] . ' ' . $words[($n * 7) % 10] . ' Nr. ' . $n;
		$values[] = $db->quoteInto('(1, ?, ', $a) . $db->quote(hash('sha256', 'perf' . $n)) . ", 'import', " . $db->quote($subject) . ", 'Kunde " . ($n % 300) . "', 'kunde" . ($n % 300) . "@perf.test', "
			. $db->quote(gmdate('Y-m-d H:i:s', 1764547200 + $n * 600)) . ', ' . ($n % 4 === 0 ? 1 : 0) . ', ' . ($n % 3 === 0 ? 1 : 0) . ', ' . ($n % 97 === 0 ? "'2026-12-01 00:00:00'" : 'NULL') . ', '
			. $db->quote('empfaenger' . ($n % 50) . '@perf.test Text ' . $words[($n * 3) % 10] . ' Vorgang ' . $n) . ", 'complete', 'files/mail/perf', 1, REPEAT('b', 64), NOW())";
	}
	$db->query('INSERT INTO mailmessage (clientid, mailboxid, sourcekey, source, subject, fromname, fromaddress, receivedutc, attachmentcount, seenatimport, serverremoved, searchtext, parsestatus, rawpath, rawsize, rawsha256, created) VALUES ' . implode(', ', $values));
}
mailAnalyze($db, 'mailmessage, mailmessageuser', $a, 'Angebot');
printf("Inserted 20,000 messages in %.1f s\n", microtime(true) - $started);
mailActor(31, 1);
$timings = [];
$time = static function (string $label, callable $run) use (&$timings) {
	$best = INF;
	for ($i = 0; $i < 3; $i++) { $start = microtime(true); $result = $run(); $best = min($best, microtime(true) - $start); }
	$timings[$label] = $best;
	return $result;
};
$inbox = new Mail_Model_Inbox();
$list = $time('list all mailboxes', fn() => $inbox->messages(null, 1, [], $zone));
check($list['total'] === 20000 - 207 + 5 && count($list['rows']) === 50, 'Large list total and page size: ' . $list['total']);
$time('list page 200', fn() => $inbox->messages($a, 200, [], $zone));
// Anchored pages (Mail_Model_Inbox::messages()): the next page continues after the last row shown and the previous one before
// the first, so messages that arrived or left meanwhile neither repeat nor skip a row; the open view compares its own order.
$anchorOf = static fn(string $side, ?string $key, array $filter = []) => $inbox->anchor([$side => (string)$key], $filter);
foreach (['' => [], 'open' => ['view' => 'open']] as $name => $input) {
	$filter = Mail_Model_Inbox::filter($input);
	[$one, $two, $three] = [$inbox->messages($a, 1, $filter, $zone), $inbox->messages($a, 2, $filter, $zone), $inbox->messages($a, 3, $filter, $zone)];
	check($one['previous'] === null && preg_match($name === 'open' ? '/^\d\.[01]\.[01]\.[01]\.(\d{8}|-)\.[01]\.\d{14}\.\d+$/D' : '/^\d{14}\.\d+$/D', (string)$one['next']) === 1 && $two['previous'] === null && $three['previous'] !== null,
		"Anchors of the pages ($name): " . $one['next']);
	check($ids($inbox->messages($a, 2, $filter, $zone, null, $anchorOf('after', $one['next'], $filter))) === $ids($two)
		&& $ids($inbox->messages($a, 2, $filter, $zone, null, $anchorOf('before', $three['previous'], $filter))) === $ids($two), "After and before an anchor: the same rows as counted ($name)");
	$arrived = [$message($a, ['subject' => 'Neu A', 'receivedutc' => '2026-12-20 08:00:00']), $message($a, ['subject' => 'Neu B', 'receivedutc' => '2026-12-20 08:00:00'])];
	$left = array_slice($ids($one), 0, 3);
	$db->update('mailmessage', ['serverremoved' => $now], ['id IN (?)' => $left]);
	$after = $inbox->messages($a, 2, $filter, $zone, null, $anchorOf('after', $one['next'], $filter));
	$before = $inbox->messages($a, 2, $filter, $zone, null, $anchorOf('before', $three['previous'], $filter));
	// Nothing repeats or is skipped: in the list by receipt the arrivals come first and leave page 2 alone; the open view ranks
	// by state, which the arrivals may change for others (a newer message of a series stands for it), so its anchored pages are
	// exactly the rows its own order now places after the last row of page 1 and before the first row of page 3.
	$order = array_merge(...array_map(fn(int $page) => $ids($inbox->messages($a, $page, $filter, $zone)), [1, 2, 3, 4]));
	$at = static fn(array $page, int $index) => array_search((int)$page['rows'][$index]['id'], $order, true);
	$expected = $name === '' ? [$ids($two), $ids($two)] : [array_slice($order, $at($one, -1 + count($one['rows'])) + 1, 50), array_slice($order, max(0, $at($three, 0) - 50), min(50, $at($three, 0)))];
	check($at($one, count($one['rows']) - 1) !== false && $at($three, 0) !== false && $ids($after) === $expected[0] && $ids($before) === $expected[1]
		&& !array_intersect($ids($after), $ids($one)) && !array_intersect($ids($before), $ids($three)), "Two arrivals and three departures meanwhile: page 2 after page 1 and before page 3 repeats and skips nothing ($name): "
		. json_encode(['after' => [array_slice($ids($after), 0, 4), array_slice($expected[0], 0, 4), array_slice($ids($after), -2), array_slice($expected[1] ? $expected[0] : [], -2)], 'before' => [array_slice($ids($before), 0, 3), array_slice($expected[1], 0, 3), array_slice($ids($before), -3), array_slice($expected[1], -3)],
		'counts' => [count($ids($after)), count($ids($before)), count($order)], 'arrived' => $arrived, 'left' => $left, 'anchor' => [$one['next'], $three['previous']],
		'rows' => array_map(static fn($row) => array_intersect_key($row, array_flip(['id', 'openrank', 'opennone', 'opendue', 'sortreceived'])), array_merge(array_slice($after['rows'], 0, 2), array_slice($before['rows'], -2)))]));
	check($after['page'] === 2 && $ids($inbox->messages($a, 2, $filter, $zone)) !== $ids($two), "The counted page 2 moved meanwhile, the anchored one kept its number ($name)");
	$db->update('mailmessage', ['serverremoved' => null], ['id IN (?)' => $left]);
	$db->delete('mailmessage', ['id IN (?)' => $arrived]);
}
$open = Mail_Model_Inbox::filter(['view' => 'open']);
check($anchorOf('after', 'abc') === null && $anchorOf('after', '20261201100000') === null && $anchorOf('after', "20261201100000.1' OR 1=1") === null && $anchorOf('after', '20261201100000.12345678901') === null
	&& $anchorOf('after', '6.0.0.1.-.0.20261201100000.5', $open) === ['after', ['6', '0', '0', '1', null, '0', '2026-12-01 10:00:00', '5']] && $anchorOf('after', '6.0.0.1.x.0.20261201100000.5', $open) === null
	&& $anchorOf('after', '6.0.1.-.20261201100000.5', $open) === null
	&& $anchorOf('after', '6.1.-.20261201100000.5', $open) === null
	&& $anchorOf('before', '20261201100000.7') === ['before', ['2026-12-01 10:00:00', '7']] && $anchorOf('after', '20261201100000.7', $open) === null, 'Only anchors in the form of the list order');
check($ids($inbox->messages($a, 3, [], $zone, null, ['after', ['2000-01-01 00:00:00', '1']])) === $ids($inbox->messages($a, 3, [], $zone)), 'Nothing after the anchor any more: the page number counts');
$time('unanswered, not assigned', fn() => $inbox->messages(null, 1, Mail_Model_Inbox::filter(['unanswered' => '1', 'unlinked' => '1']), $zone));
$time('open view with responses', fn() => $inbox->messages(null, 1, Mail_Model_Inbox::filter(['view' => 'open']), $zone));
$time('conversations of a page', fn() => $inbox->conversations(array_column($list['rows'], 'id')));
$time('list page 200 by anchor', fn() => $inbox->messages($a, 200, [], $zone, null, $anchorOf('after', $inbox->messages($a, 199, [], $zone)['next'])));
$time('unread filter', fn() => $inbox->messages($a, 1, Mail_Model_Inbox::filter(['unread' => '1']), $zone));
$common = $time('search common word', fn() => $inbox->messages(null, 1, Mail_Model_Inbox::filter(['q' => 'Angebot']), $zone));
$rare = $time('search rare words', fn() => $inbox->messages(null, 1, Mail_Model_Inbox::filter(['q' => 'Vorgang 12345']), $zone));
check($common['total'] > 1500 && $rare['total'] === 1, 'Search results on large data: ' . $common['total'] . '/' . $rare['total']);
$time('search address', fn() => $inbox->messages(null, 1, Mail_Model_Inbox::filter(['q' => 'kunde17@perf.test']), $zone));
$time('short query (LIKE)', fn() => $inbox->messages(null, 1, Mail_Model_Inbox::filter(['q' => 'Nr']), $zone));
$time('date range and attachments', fn() => $inbox->messages(null, 1, Mail_Model_Inbox::filter(['from' => '2026-12-10', 'to' => '2026-12-20', 'attachments' => '1']), $zone));
$time('attachments, not yet counted', fn() => $inbox->messages(null, 1, Mail_Model_Inbox::filter(['attachments' => '1']), $zone));
// The worker's file count (Mail_Service_Sync::fileBackfill()) over the 20,000 messages stored without one, then the same filter.
$heartbeat = $db->fetchAll('SELECT * FROM mailworker');
(new Mail_Model_Worker($db))->beat();
$db->update('mailworker', ['filecursor' => null], ['id = ?' => 1]);
$sync = new Mail_Service_Sync($db);
$start = microtime(true);
$sync->fileBackfill();
$timings['file count, one start'] = microtime(true) - $start;
$last = (int)$db->fetchOne('SELECT MAX(id) FROM mailmessage');
for ($i = 0; $i < 100 && (int)$db->fetchOne('SELECT filecursor FROM mailworker WHERE id = 1') < $last; $i++) $sync->fileBackfill();
check(!$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE filecount IS NULL') && (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage m WHERE m.filecount <> m.attachmentcount AND NOT EXISTS (SELECT 1 FROM mailattachment a WHERE a.mailmessageid = m.id)') === 0,
	'Every message counted; without stored parts the files equal the parts');
$time('attachments, counted', fn() => $inbox->messages(null, 1, Mail_Model_Inbox::filter(['attachments' => '1']), $zone));
$db->query('DELETE FROM mailworker');
foreach ($heartbeat as $row) $db->insert('mailworker', $row);
$counts = $time('unread counters', fn() => (new Mail_Model_Inbox())->mailboxes());
check(array_column($counts, 'unread', 'id')[$a] > 10000, 'Unread counter on large data');
$start = microtime(true);
$marked = $inbox->markAll($a, Mail_Model_Inbox::filter(['q' => 'Rechnung']), $zone);
$timings['mark search results read'] = microtime(true) - $start;
check($marked > 1000 && $inbox->messages($a, 1, Mail_Model_Inbox::filter(['q' => 'Rechnung', 'unread' => '1']), $zone)['total'] === 0, 'Mark all on large data');
// Messages without a processing state (shared mailbox A): two statements per page however many rows, an index on m, no full scan.
$db->query("UPDATE mailmessage SET workstate = IF(id % 3 = 0, 'done', 'open') WHERE mailboxid = ? AND (id % 3 = 0 OR id % 5 = 0)", [$a]);
$db->query('ANALYZE TABLE mailmessage');
$none = Mail_Model_Inbox::filter(['work' => 'none']);
$profiler = $db->getProfiler();
$profiler->setEnabled(true);
$stateless = $time('without processing state', fn() => $inbox->messages(null, 1, $none, $zone));
$statements = $profiler->getQueryProfiles(null, true) ?: [];
$profiler->setEnabled(false);
$time('without state, page 100', fn() => $inbox->messages(null, 100, $none, $zone));
$expected = $db->fetchCol("SELECT m.id FROM mailmessage m JOIN mailbox b ON b.clientid = m.clientid AND b.id = m.mailboxid JOIN mailboxuser mu ON mu.mailboxid = m.mailboxid AND mu.userid = 31"
	. " WHERE m.clientid = 1 AND b.type = 'shared' AND b.deleted = 0 AND m.workstate IS NULL AND m.serverremoved IS NULL AND (m.folder = 'INBOX' OR m.folder IS NULL) ORDER BY m.id DESC");
check($stateless['total'] === count($expected) && array_column($stateless['rows'], 'id') === array_slice($expected, 0, 50) && count($statements) === 6, 'Without a state: latest stored first, 2 statements per page: '
	. json_encode([$stateless['total'], count($expected), count($statements)]));
$plan = $db->fetchAll('EXPLAIN ' . end($statements)->getQuery(), end($statements)->getQueryParams());
$message = array_values(array_filter($plan, static fn($step) => $step['table'] === 'm'))[0];
printf("  plan of the list without state: %s\n", implode(' | ', array_map(static fn($step) => $step['table'] . ':' . $step['type'] . ':' . ($step['key'] ?? '-') . ':' . $step['rows'], $plan)));
check($message['type'] !== 'ALL' && $message['key'] !== null, 'Messages read by index: ' . json_encode($message));
$db->query('UPDATE mailmessage SET workstate = NULL WHERE mailboxid = ?', [$a]);
foreach ($timings as $label => $seconds) printf("  %-28s %6.1f ms\n", $label, $seconds * 1000);
check(max($timings) < 2.0, 'Every list operation stays below 2 s on 20,000 messages');

// Leave the shared fixture as it was for the HTTP checks.
$db->query('DELETE FROM mailmessageuser WHERE userid IN (31, 32, 33, 34)');
$db->query('DELETE FROM mailmessage WHERE mailboxid IN (?, ?, ?)', [$a, $b, $c]);
$db->query('DELETE FROM mailboxuser WHERE mailboxid IN (?, ?, ?)', [$a, $b, $c]);
$db->query('DELETE FROM mailbox WHERE id IN (?, ?, ?)', [$a, $b, $c]);
$db->query('DELETE FROM user WHERE id IN (31, 32, 33, 34)');
echo "PASS: $checks inbox search, filter, read state and performance checks\n";
