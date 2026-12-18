<?php

// The AI worker under load: 5,000 queued checks of existing messages, new arrivals, a single check and reply suggestions
// asked for at the same time in two tenants. Suggestions take at most half of a run first; checks follow (new arrivals
// and single checks before existing messages, tenants in turn), then what is left of the run goes to further
// suggestions. Nothing waits for good, checks of existing messages stay within four fifths of the daily limit, viewing
// calls nothing. Runtimes, calls and waiting (in runs) are printed. Synthetic data and an in-process stand-in only.
require __DIR__ . '/bootstrap.php';

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }

// Stand-in for the model of one tenant: answers a check or a suggestion by the schema it is given and notes which.
final class QueueProvider implements DEEC_Ai_Provider
{
	public static array $log = [];
	public function __construct(private int $client) {}
	public function structured(string $instruction, string $content, array $schema, int $maxTokens): array
	{
		$suggest = in_array('missing', $schema['required'], true);
		self::$log[] = [$this->client, $suggest ? 'suggest' : 'check'];
		return ['status' => 'ok', 'usage' => ['input' => 800, 'output' => 60], 'data' => $suggest ? ['reply' => "Guten Tag,\n\nvielen Dank. [Lieferzeit]\n\nMit freundlichen Grüßen", 'missing' => 'Lieferzeit']
			: ['category' => 'Angebotsanfrage', 'priority' => 'normal', 'reply' => 'ja', 'summary' => 'Bittet um ein Angebot.', 'next_step' => '', 'deadline' => '']];
	}
	public function model(): string { return Mail_Service_Ai::MODEL; }
}

$db = Mail_Model_Database::adapter();
$now = gmdate('Y-m-d H:i:s');
check((bool)$db->fetchOne('SELECT COUNT(*) FROM client WHERE id = 2'), 'The fixture has a second tenant');
$ini = BASE_PATH . '/configs/mail.ini';
$original = file_get_contents($ini);
$access = $db->fetchAll('SELECT * FROM mailaiaccess');
$usage = $db->fetchAll('SELECT * FROM mailaiusage');
register_shutdown_function(static function () use ($ini, $original, $db, $access, $usage): void {
	file_put_contents($ini, $original);
	$db->query('DELETE FROM mailaiaccess');
	foreach ($access as $row) $db->insert('mailaiaccess', $row);
	$db->query('DELETE FROM mailaiusage');
	foreach ($usage as $row) $db->insert('mailaiusage', $row);
	Mail_Service_Ai::reset();
});
file_put_contents($ini, preg_replace('/^\[ai\].*\z/ms', '', $original) . "[ai]\ncalls_per_run = 10\n");
$db->query('DELETE FROM mailaiusage');
foreach ([1 => 60, 2 => 20] as $client => $daily) {
	$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (?, 1, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), 0)'
		. ' ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = VALUES(dailylimit), credential = VALUES(credential)',
		[$client, $daily, DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context($client), 'test-queue-' . bin2hex(random_bytes(12)))]);
}
Mail_Service_Ai::reset();

// 3801 and 3802 edit and send from "Warteschlange" of tenant 1, 3803 from "Warteschlange 2" of tenant 2. Both mailboxes
// check new arrivals automatically.
foreach ([3801 => 1, 3802 => 1, 3803 => 2] as $id => $client) $db->insert('user', ['id' => $id, 'name' => 'Queue ' . $id, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$box = static function (int $client, string $name, array $members) use ($db, $now): int {
	$address = strtolower(str_replace(' ', '', $name)) . '@queue.test';
	$db->insert('mailbox', ['clientid' => $client, 'name' => $name, 'address' => $address, 'type' => 'shared', 'aimode' => 'auto', 'created' => $now, 'sendmode' => 'own', 'sendaddress' => $address,
		'sendername' => $name, 'smtphost' => 'mail.test', 'smtpport' => 465, 'smtpsecure' => 'ssl', 'smtpauth' => 1, 'smtpuser' => $address]);
	$id = (int)$db->lastInsertId();
	$db->update('mailbox', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'mailbox', $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$id]), 'synthetic-' . bin2hex(random_bytes(6)))], ['id = ?' => $id]);
	foreach ($members as $user) $db->insert('mailboxuser', ['clientid' => $client, 'mailboxid' => $id, 'userid' => $user, 'canwork' => 1, 'cansend' => 1, 'created' => $now]);
	return $id;
};
$one = $box(1, 'Warteschlange', [3801, 3802]);
$two = $box(2, 'Warteschlange 2', [3803]);
// 5,000 existing messages of tenant 1, checked as one check of existing messages.
$db->query("INSERT INTO mailmessage (clientid, mailboxid, sourcekey, source, folder, fromname, fromaddress, subject, receivedutc, bodytext, parsestatus, rawpath, rawsize, rawsha256, created)"
	. " SELECT 1, ?, SHA2(CONCAT('queue', seq), 256), 'import', 'INBOX', 'Kunde', CONCAT('q', seq, '@example.test'), CONCAT('Bestand ', seq), DATE_SUB(UTC_TIMESTAMP(), INTERVAL seq + 60 MINUTE), 'Text', 'ok',"
	. " CONCAT('files/mail/queue/', seq), 10, SHA2(CONCAT('queue raw', seq), 256), DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY) FROM seq_1_to_5000", [$one]);
$utc = new DateTimeZone('UTC');
mailActor(3801, 1);
$inbox = new Mail_Model_Inbox();
$offer = $inbox->bulkOffer($one, null, [], $utc);
check($inbox->bulkStart($one, null, [], $utc, $offer['upto'], $offer['digest']) === 5000, '5,000 existing messages queued');
// New mail: suggestions asked for by three users of two tenants at the same time, three new arrivals and one single check.
$uid = 0;
$import = static function (int $client, int $mailbox, string $subject, bool $arrival) use ($db, &$uid): int {
	$uid++;
	$raw = "From: <kunde$uid@kunde.test>\r\nTo: <x@queue.test>\r\nSubject: $subject\r\nMessage-ID: <queue-$uid@kunde.test>\r\nDate: " . gmdate('D, d M Y H:i:s +0000', time() - 600 + $uid)
		. "\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nGuten Tag,\nbitte senden Sie ein Angebot über $uid Verdampfer. Wann können Sie liefern?\r\n";
	return (new Mail_Service_Import($db))->import($client, $mailbox, $raw, ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 1, 'uid' => 9500 + $uid, 'arrival' => $arrival, 'seen' => false])['id'];
};
$asked = [];
foreach ([[3801, 1, $one], [3802, 1, $one], [3803, 2, $two]] as [$user, $client, $mailbox]) for ($i = 0; $i < ($client === 1 ? 6 : 3); $i++) {
	$id = $import($client, $mailbox, "Anfrage $user/$i", false);
	mailActor($user, $client);
	check((new Mail_Service_Suggest())->request((new Mail_Model_Inbox())->message($id), 'standard', 0) === 'suggest_requested', 'Suggestion requested');
	$asked[$id] = $client;
}
$arrivals = [$import(1, $one, 'Neu 1', true), $import(1, $one, 'Neu 2', true), $import(1, $one, 'Neu 3', true), $import(2, $two, 'Neu 4', true)];
check((int)$db->fetchOne("SELECT COUNT(*) FROM mailai WHERE origin = 'auto' AND state = 'waiting' AND mailmessageid IN (" . implode(',', $arrivals) . ')') === 4, 'New arrivals queued automatically');
$single = $import(1, $one, 'Einzeln', false);
$db->insert('mailai', ['clientid' => 1, 'mailboxid' => $one, 'mailmessageid' => $single, 'rawsha256' => $db->fetchOne('SELECT rawsha256 FROM mailmessage WHERE id = ?', [$single]), 'origin' => 'manual',
	'requestedby' => 3802, 'state' => 'waiting', 'created' => $now, 'requested' => $now]);
// Viewing a message and its suggestion state calls nothing.
mailActor(3801, 1);
$first = array_key_first($asked);
(new Mail_Service_Suggest())->state((new Mail_Model_Inbox())->message($first));
check(QueueProvider::$log === [] && !$db->fetchOne('SELECT COUNT(*) FROM mailaiusage'), 'Viewing calls nothing');

// --- Runs of the worker ---------------------------------------------------------------------------------------------------
$providers = static fn(int $client, array $access): DEEC_Ai_Provider => new QueueProvider($client);
$state = static fn(string $table, array $ids) => $db->fetchPairs("SELECT mailmessageid, state FROM $table WHERE mailmessageid IN (" . implode(',', $ids) . ')');
$doneIn = [];
$runs = [];
for ($run = 1; $run <= 12; $run++) {
	QueueProvider::$log = [];
	$start = microtime(true);
	$result = (new Mail_Service_AiWorker($db))->run($providers);
	$seconds = round(microtime(true) - $start, 3);
	foreach ($state('mailsuggest', array_keys($asked)) + $state('mailai', array_merge($arrivals, [$single])) as $id => $value) if ($value === 'done') $doneIn[$id] ??= $run;
	$count = static fn(int $client, string $kind) => count(array_filter(QueueProvider::$log, fn(array $call) => $call === [$client, $kind]));
	$runs[$run] = ['s' => $seconds, 'calls' => $result['calls'], 'suggest' => [1 => $count(1, 'suggest'), 2 => $count(2, 'suggest')], 'check' => [1 => $count(1, 'check'), 2 => $count(2, 'check')],
		'bulk' => (int)$db->fetchOne("SELECT COUNT(*) FROM mailai WHERE clientid = 1 AND origin = 'bulk' AND state = 'done'"), 'today' => $db->fetchPairs('SELECT clientid, calls FROM mailaiusage')];
	check($seconds < 3.0, "Run $run with 5,000 queued stays short: $seconds s");
	check($result['calls'] <= 10 && $runs[$run]['suggest'][1] + $runs[$run]['suggest'][2] <= 10, "Run $run within the calls per run");
	if ($result['calls'] === 0) break;
}
$r1 = $runs[1];
check($r1['suggest'][1] + $r1['suggest'][2] === 5 && $r1['suggest'][2] >= 2 && $r1['check'][1] + $r1['check'][2] === 5,
	'First run: half for suggestions, the second tenant in turn, half for checks: ' . json_encode($r1));
check(max(array_map(fn(int $id) => $doneIn[$id] ?? 99, array_merge($arrivals, [$single]))) === 1, 'New arrivals of both tenants and the single check in the first run, before existing messages: '
	. json_encode(['done' => array_map(fn(int $id) => $doneIn[$id] ?? null, array_merge($arrivals, [$single])), 'jobs' => $db->fetchAll('SELECT mailmessageid, origin, state, error, detail, attempts FROM mailai WHERE mailmessageid IN (' . implode(',', array_merge($arrivals, [$single])) . ')'), 'runs' => array_slice($runs, 0, 2, true)]));
check(max(array_map(fn(int $id) => $doneIn[$id] ?? 99, array_keys(array_filter($asked, fn(int $client) => $client === 2)))) === 2
	&& max(array_map(fn(int $id) => $doneIn[$id] ?? 99, array_keys($asked))) === 3, 'Suggestions: the second tenant done by the second run, all 15 by the third');
$bulkCalls = end($runs)['bulk'];
$today = $db->fetchPairs('SELECT clientid, calls FROM mailaiusage');
check($bulkCalls === Mail_Service_Ai::bulkDaily(60) - 12 - 4 && (int)$today[1] === Mail_Service_Ai::bulkDaily(60) && (int)$today[2] === 4,
	'Existing messages stop at four fifths of the daily limit (48 of 60) counting all calls of the day: ' . json_encode(['bulk' => $bulkCalls, 'today' => $today]));
// The last fifth stays for new mail: an arrival and a suggestion after the share is used are still written.
$late = $import(1, $one, 'Spät', true);
$lateAsk = $import(1, $one, 'Später Vorschlag', false);
mailActor(3801, 1);
(new Mail_Service_Suggest())->request((new Mail_Model_Inbox())->message($lateAsk), 'short', 0);
$result = (new Mail_Service_AiWorker($db))->run($providers);
check($result['calls'] === 2 && $state('mailai', [$late])[$late] === 'done' && $state('mailsuggest', [$lateAsk])[$lateAsk] === 'done'
	&& (int)$db->fetchOne("SELECT COUNT(*) FROM mailai WHERE clientid = 1 AND origin = 'bulk' AND state = 'done'") === $bulkCalls, 'After the share: the new arrival and the new suggestion, no further existing message');
$status = (new Mail_Service_AiWorker($db))->status();
check(($status['suggestions']['done'] ?? 0) >= 16 && !str_contains(json_encode($status), 'Verdampfer'), 'Status counts, without content');

// Later suites start without these mailboxes' work and with the hints off.
$inbox->bulkStop($one);
$db->query('DELETE FROM mailsuggest WHERE mailboxid IN (?, ?)', [$one, $two]);
$db->query("DELETE FROM mailai WHERE mailboxid IN (?, ?)", [$one, $two]);
$db->query('DELETE FROM mailaibulk WHERE mailboxid = ?', [$one]);
$db->query('DELETE s FROM mailmessagesource s JOIN mailmessage m ON m.clientid = s.clientid AND m.id = s.mailmessageid WHERE m.mailboxid IN (?, ?)', [$one, $two]);
$db->query('DELETE FROM mailmessage WHERE mailboxid IN (?, ?)', [$one, $two]);
$db->update('mailbox', ['aimode' => 'off'], ['id IN (?)' => [$one, $two]]);
$waits = array_count_values(array_map(fn(int $id) => $doneIn[$id], array_keys($asked)));
echo "PASS: $checks queue checks; runs " . json_encode(array_map(fn(array $run) => [$run['s'], $run['calls'], $run['suggest'], $run['check'], $run['bulk']], $runs)) . '; suggestions done per run ' . json_encode($waits) . "\n";
