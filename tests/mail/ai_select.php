<?php

// AI checks of chosen messages (practical test of 17.12.2026): the reason of every failed call as a fixed code with
// counters per day, without any content; checks of existing messages newest first by date of receipt, also for checks
// already queued; ticked messages checked on purpose, a successful result checked again on request while it stays shown
// until a valid new one replaces it, rights (owner, editor without the move permission, reader, other tenant,
// revocation between request and call), double clicks and stale pages, and the daily limits. The model is an in-process
// stand-in. Results: JSON on stdout (queries and calls), then PASS. Nothing reaches a network.
require __DIR__ . '/bootstrap.php';

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
function fails(callable $run): string { try { $run(); return 'none'; } catch (Throwable $e) { return $e instanceof DomainException ? $e->getMessage() : $e->getMessage() . '/' . $e->getCode(); } }

const VALID = ['category' => 'Angebotsanfrage', 'priority' => 'normal', 'reply' => 'ja', 'reply_kind' => ['schriftlich'], 'summary' => 'Anfrage nach Preis und Lieferzeit.', 'next_step' => 'Angebot prüfen', 'deadline' => ''];
// Stand-in for the model: scripted answers (then a valid one; a closure runs during the call and gives the answer), the contents it received.
final class ScriptedProvider implements DEEC_Ai_Provider
{
	public array $answers = [];
	public array $sent = [];
	public function structured(string $instruction, string $content, array $schema, int $maxTokens): array
	{
		$this->sent[] = $content;
		$answer = array_shift($this->answers) ?? ['status' => 'ok', 'data' => VALID, 'usage' => ['input' => 300, 'output' => 40]];
		return $answer instanceof Closure ? $answer() : $answer;
	}
	public function model(): string { return Mail_Service_Ai::MODEL; }
}

$db = Mail_Model_Database::adapter();
$now = gmdate('Y-m-d H:i:s');
$today = gmdate('Y-m-d');
$ini = BASE_PATH . '/configs/mail.ini';
$original = file_get_contents($ini);
$settings = static function (string $ai) use ($ini, $original): void { file_put_contents($ini, preg_replace('/^\[ai\].*\z/ms', '', $original) . $ai); Mail_Service_Ai::reset(); };
$access = $db->fetchAll('SELECT * FROM mailaiaccess');
$grant = static function (int $daily, int $client = 1) use ($db): void {
	$sealed = DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context($client), 'test-select-' . bin2hex(random_bytes(12)));
	$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (?, 1, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), 0)'
		. ' ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = VALUES(dailylimit), credential = COALESCE(credential, VALUES(credential))', [$client, $daily, $sealed]);
	Mail_Service_Ai::reset();
};
foreach (['mailai', 'mailaibulk', 'mailaiusage', 'mailaifailure'] as $table) $db->query("DELETE FROM $table");
$settings("[ai]\ncalls_per_run = 50\n");
$grant(500);
$grant(500, 2);
$measure = [];

// --- Accounts, mailboxes, messages ----------------------------------------------------------------------------------
// 2601 owns the personal mailbox "Eigene" and edits the shared "Vertrieb" without the move permission; 2602 edits it
// with the move permission; 2603 reads it; 2604 belongs to tenant 2 and edits "Fremd" there; 2605 administrates tenant 1
// without membership.
foreach ([2601 => [1, 0], 2602 => [1, 0], 2603 => [1, 0], 2604 => [2, 0], 2605 => [1, 1]] as $id => [$client, $admin]) {
	$db->insert('user', ['id' => $id, 'name' => 'Auswahl ' . $id, 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => 0]);
}
$box = static function (string $name, string $type, ?int $owner, array $members, int $client = 1) use ($db, $now): int {
	$personal = $type === 'personal';
	$db->insert('mailbox', ['clientid' => $client, 'name' => $name, 'address' => strtolower($name) . '@select.test', 'type' => $type, 'owneruserid' => $owner, 'aimode' => 'manual',
		'imaphost' => $personal ? 'mail.test' : null, 'imapport' => $personal ? 993 : null, 'imapsecurity' => $personal ? 'tls' : null, 'imapuser' => $personal ? 'x' : null, 'created' => $now]);
	$id = (int)$db->lastInsertId();
	foreach ($members as $user => [$canWork, $canMove]) $db->insert('mailboxuser', ['clientid' => $client, 'mailboxid' => $id, 'userid' => $user, 'canwork' => $canWork, 'canmove' => $canMove, 'created' => $now]);
	// The owner's own release of AI hints (Mail_Service_Ai::released()).
	if ($owner) $db->insert('mailboxlog', ['clientid' => $client, 'mailboxid' => $id, 'action' => 'ai_manual', 'actor' => $owner, 'created' => $now]);
	return $id;
};
$own = $box('Eigene', 'personal', 2601, [2601 => [0, 0]]);
$team = $box('Vertrieb', 'shared', null, [2601 => [1, 0], 2602 => [1, 1], 2603 => [0, 0]]);
$foreign = $box('Fremd', 'shared', null, [2604 => [1, 1]], 2);
$counter = 0;
// A message received at $date (the server's date of receipt, independent of the order of storing).
$import = static function (int $mailbox, string $subject, string $date = 'Tue, 15 Dec 2026 09:00:00 +0000', int $client = 1) use ($db, &$counter): int {
	$counter++;
	$raw = "From: Kunde <kunde$counter@example.test>\r\nTo: x@select.test\r\nSubject: $subject\r\nMessage-ID: <select-$counter@example.test>\r\nDate: $date\r\n"
		. "Content-Type: text/plain; charset=utf-8\r\n\r\nBitte senden Sie Preis und Lieferzeit für die Anfrage $counter.\r\n";
	return (new Mail_Service_Import($db))->import($client, $mailbox, $raw, ['folder' => 'INBOX', 'internaldate' => new DateTimeImmutable($date)])['id'];
};
$inbox = static function (int $user, int $client = 1): Mail_Model_Inbox { mailActor($user, $client); return new Mail_Model_Inbox(); };
$worker = static fn() => new Mail_Service_AiWorker($db);
$job = static fn(int $message) => $db->fetchRow('SELECT * FROM mailai WHERE mailmessageid = ?', [$message]) ?: null;
$fake = new ScriptedProvider();

// --- Reasons of unusable answers ---------------------------------------------------------------------------------------
$response = static fn(array $content, string $stop = 'end_turn', string $model = Mail_Service_Ai::MODEL) => json_encode(['type' => 'message', 'model' => $model, 'content' => $content, 'stop_reason' => $stop,
	'usage' => ['input_tokens' => 5, 'output_tokens' => 7]]);
$text = static fn(string $value) => ['type' => 'text', 'text' => $value];
foreach (['body' => '<html>proxy</html>', 'shape' => json_encode(['type' => 'error', 'error' => ['type' => 'overloaded_error']]), 'model' => $response([$text('{}')], 'end_turn', 'claude-other'),
	'max_tokens' => $response([['type' => 'thinking', 'thinking' => '', 'signature' => 'x'], $text('{"category":')], 'max_tokens'), 'stop' => $response([$text('{}')], 'pause_turn'),
	'block' => $response([['type' => 'tool_use', 'id' => 'x', 'name' => 'y', 'input' => []]]), 'blocks' => $response([$text('{}'), $text('{}')]), 'json' => $response([$text('Service')]),
	'object' => $response([$text('["Service"]')])] as $reason => $body) {
	$read = DEEC_Ai_Anthropic::read($body, Mail_Service_Ai::MODEL);
	check($read['status'] === 'invalid' && $read['reason'] === $reason && !array_key_exists('data', $read), "Unusable answer: $reason " . json_encode($read));
}
check(DEEC_Ai_Anthropic::read($response([$text(json_encode(VALID))]), Mail_Service_Ai::MODEL) === ['status' => 'ok', 'data' => VALID, 'usage' => ['input' => 5, 'output' => 7]]
	&& DEEC_Ai_Anthropic::read($response([], 'refusal'), Mail_Service_Ai::MODEL)['status'] === 'refused', 'A usable answer and a refusal carry no reason');
foreach (['fields' => VALID + ['score' => '1'], 'type' => ['reply' => true] + VALID, 'value' => ['category' => 'Spam'] + VALID, 'summary_empty' => ['summary' => ' '] + VALID] as $reason => $data) {
	$found = 'none';
	check(Mail_Service_Ai::validate($data, 'x', $found) === null && $found === $reason, "Result against the contract: $reason");
}
$found = 'none';
check(Mail_Service_Ai::validate(VALID, 'x', $found) !== null && $found === null && Mail_Service_Ai::validate(VALID, 'x') !== null, 'A valid result has no reason; the reason is optional');

// --- Worker: reason per message and counters per day ---------------------------------------------------------------------
$failing = [];
foreach (['Abgeschnitten', 'Feldwert', 'Modell', 'Abgelehnt', 'Zeitüberschreitung'] as $subject) $failing[$subject] = $import($team, "Vertraulich $subject");
foreach ($failing as $id) check($inbox(2601)->analyse($id, false) === 'requested', 'Requested');
$fake->answers = [['status' => 'invalid', 'reason' => 'max_tokens', 'usage' => ['input' => 900, 'output' => 2048]], ['status' => 'ok', 'data' => ['category' => 'Spam'] + VALID, 'usage' => ['input' => 900, 'output' => 60]],
	['status' => 'invalid', 'reason' => 'model'], ['status' => 'refused', 'usage' => ['input' => 900, 'output' => 3]], ['status' => 'timeout']];
$result = $worker()->run(fn() => $fake);
$states = array_map(fn(int $id) => [$job($id)['state'], $job($id)['error'], $job($id)['detail']], $failing);
check($states === ['Abgeschnitten' => ['failed', 'invalid', 'max_tokens'], 'Feldwert' => ['failed', 'invalid', 'value'], 'Modell' => ['failed', 'invalid', 'model'], 'Abgelehnt' => ['failed', 'refused', null],
	'Zeitüberschreitung' => ['waiting', 'timeout', null]], 'The reason of an unusable answer is kept with the message: ' . json_encode([$states, $result]));
$counted = $db->fetchAll('SELECT clientid, day, error, detail, count FROM mailaifailure ORDER BY error, detail');
check($counted === [['clientid' => '1', 'day' => $today, 'error' => 'invalid', 'detail' => 'max_tokens', 'count' => '1'], ['clientid' => '1', 'day' => $today, 'error' => 'invalid', 'detail' => 'model', 'count' => '1'],
	['clientid' => '1', 'day' => $today, 'error' => 'invalid', 'detail' => 'value', 'count' => '1'], ['clientid' => '1', 'day' => $today, 'error' => 'refused', 'detail' => '', 'count' => '1'],
	['clientid' => '1', 'day' => $today, 'error' => 'timeout', 'detail' => '', 'count' => '1']], 'Counted per tenant, day, error and reason: ' . json_encode($counted));
check((int)$db->fetchOne('SELECT failures FROM mailaiusage WHERE clientid = 1 AND day = ?', [$today]) === (int)$db->fetchOne('SELECT SUM(count) FROM mailaifailure WHERE clientid = 1 AND day = ?', [$today]),
	'The counters add up to the failures of the day');
// The retry after the pause gets a cut-off answer: the counter grows, the item takes this reason.
$db->update('mailai', ['nextattempt' => $now, 'finished' => gmdate('Y-m-d H:i:s', time() - 900)], ['mailmessageid = ?' => $failing['Zeitüberschreitung']]);
$fake->answers = [['status' => 'invalid', 'reason' => 'max_tokens']];
$worker()->run(fn() => $fake);
check([$job($failing['Zeitüberschreitung'])['state'], $job($failing['Zeitüberschreitung'])['detail']] === ['failed', 'max_tokens']
	&& (int)$db->fetchOne("SELECT count FROM mailaifailure WHERE clientid = 1 AND error = 'invalid' AND detail = 'max_tokens'") === 2, 'A retry that fails differently keeps its own reason');
check($inbox(2601)->analyse($failing['Abgeschnitten'], true) === 'requested' && $job($failing['Abgeschnitten'])['detail'] === null && $job($failing['Abgeschnitten'])['error'] === null, 'A new attempt clears the reason');
$worker()->run(fn() => $fake);
check($job($failing['Abgeschnitten'])['state'] === 'done' && $job($failing['Abgeschnitten'])['detail'] === null, 'A result has no reason');
$status = $worker()->status();
check($status['reasons'] === ['invalid.max_tokens' => 1, 'invalid.model' => 1, 'invalid.value' => 1] && $status['tenants']['1']['failures_today'] === ['invalid.max_tokens' => 2, 'invalid.model' => 1, 'invalid.value' => 1,
	'refused' => 1, 'timeout' => 1] && ($status['tenants']['2']['failures_today'] ?? null) === [], 'Status: failed items and today\'s calls by reason, per tenant: ' . json_encode([$status['reasons'], $status['tenants']]));
// Nothing of the message, the sender or the answer is stored or shown with a reason.
$stored = json_encode([$db->fetchAll('SELECT * FROM mailaifailure'), $db->fetchAll("SELECT error, detail FROM mailai WHERE state = 'failed'"), $status]);
foreach (['Vertraulich', 'kunde', 'Preis', 'Spam', 'claude-other', 'Lieferzeit'] as $needle) check(!str_contains($stored, $needle), "No content with the reasons: $needle");
check(!$db->fetchOne("SELECT 1 FROM mailai WHERE detail IS NOT NULL AND detail NOT IN ('status', 'size', 'body', 'shape', 'model', 'max_tokens', 'stop', 'block', 'blocks', 'json', 'object', 'fields', 'type', 'value', 'length', 'summary_empty', 'summary_long')")
	&& !$db->fetchOne("SELECT 1 FROM mailaifailure WHERE detail <> '' AND error <> 'invalid'"), 'Only fixed reasons, only for unusable answers');
// The administrator of the tenant sees the reasons on the setup page, the other tenant none.
mailActor(2605, 1, 1);
$state = Admin_Service_Ai::current()->state();
check($state['reasons']['today'] === ['invalid.max_tokens' => 2, 'invalid.model' => 1, 'invalid.value' => 1, 'refused' => 1, 'timeout' => 1] && $state['reasons']['month'] === $state['reasons']['today'],
	'Setup page: today and this month by reason, most frequent first: ' . json_encode($state['reasons']));
check($state['failed'] === (int)$db->fetchOne("SELECT COUNT(*) FROM mailai WHERE clientid = 1 AND state = 'failed' AND checked IS NULL") && $state['failed'] >= 3
	&& $state['manual'] === (int)$db->fetchOne("SELECT COUNT(*) FROM mailai WHERE clientid = 1 AND state = 'manual' AND checked IS NULL"), 'Setup page: failed and manual messages apart from failed calls: ' . json_encode([$state['failed'], $state['manual']]));
$db->insert('mailaifailure', ['clientid' => 2, 'day' => $today, 'error' => 'invalid', 'detail' => 'json', 'count' => 3]);
check(Admin_Service_Ai::current()->state()['reasons']['today'] === $state['reasons']['today'], 'Another tenant\'s failures stay there');
$db->query('DELETE FROM mailaifailure WHERE clientid = 2');

// --- Check of existing messages by date of receipt ----------------------------------------------------------------------
// An initial import may store old mail after recent mail: the order of the list (date of receipt, newest first, ties:
// the latest stored) decides what a check takes and what the worker sends first, not the order of storing.
$utc = new DateTimeZone('UTC');
$sent = static function () use ($fake): array {
	$subjects = array_map(fn(string $content) => json_decode(substr($content, strpos($content, "\n") + 1), true)['subject'], $fake->sent);
	$fake->sent = [];
	return $subjects;
};
$settings("[ai]\ncalls_per_run = 2\n");
$stock = $box('Bestand', 'shared', null, [2602 => [1, 1]]);
$order = [];
foreach (['Neu Mittag' => 'Wed, 16 Dec 2026 12:00:00 +0000', 'Neu Morgen' => 'Wed, 16 Dec 2026 08:00:00 +0000', 'Alt 2019' => 'Mon, 04 Mar 2019 10:00:00 +0000',
	'Alt 2024 A' => 'Fri, 05 Jul 2024 10:00:00 +0000', 'Alt 2024 B' => 'Fri, 05 Jul 2024 10:00:00 +0000', 'Alt 2021' => 'Tue, 09 Nov 2021 10:00:00 +0000'] as $subject => $date) {
	$order[$subject] = $import($stock, $subject, $date);
}
$sent();
$offer = $inbox(2602)->bulkOffer($stock, null, [], $utc);
check($offer['count'] === 6 && $offer['take'] === 6 && $inbox(2602)->bulkStart($stock, null, [], $utc, $offer['upto'], $offer['digest']) === 6, 'Check of existing messages started');
$worker()->run(fn() => $fake);
check($sent() === ['Neu Mittag', 'Neu Morgen'], 'The newest by date of receipt first, though stored before the old ones');
// A request during the check keeps its priority; the check goes on by date (ties: the latest stored first).
$asked = $import($stock, 'Rückfrage', 'Thu, 17 Dec 2026 07:00:00 +0000');
check($inbox(2602)->analyse($asked, false) === 'requested', 'Requested during the check');
$worker()->run(fn() => $fake);
check($sent() === ['Rückfrage', 'Alt 2024 B'], 'A requested check comes first, then the check of existing messages goes on by date');
$worker()->run(fn() => $fake);
$worker()->run(fn() => $fake);
check($sent() === ['Alt 2024 A', 'Alt 2021', 'Alt 2019'] && (int)$db->fetchOne("SELECT COUNT(*) FROM mailai WHERE mailboxid = ? AND state = 'done'", [$stock]) === 7, 'All taken, the oldest last');
// A check queued before this order (its items stored by descending id, as earlier versions took them) keeps its messages
// and results and is now sent by date as well.
$earlier = $box('Altbestand', 'shared', null, [2602 => [1, 1]]);
$kept = [];
foreach (['Früh Neu' => 'Tue, 15 Dec 2026 10:00:00 +0000', 'Früh Alt' => 'Wed, 01 Feb 2023 10:00:00 +0000', 'Früh Mitte' => 'Fri, 01 Mar 2024 10:00:00 +0000'] as $subject => $date) $kept[$subject] = $import($earlier, $subject, $date);
$db->insert('mailaibulk', ['clientid' => 1, 'mailboxid' => $earlier, 'requestedby' => 2602, 'state' => 'active', 'total' => 3, 'created' => $now]);
$running = (int)$db->lastInsertId();
foreach (array_reverse($kept) as $message) {
	$db->query("INSERT INTO mailai (clientid, mailboxid, mailmessageid, rawsha256, origin, requestedby, bulkid, state, created, requested) SELECT clientid, mailboxid, id, rawsha256, 'bulk', 2602, ?, 'queued', ?, ? FROM mailmessage WHERE id = ?",
		[$running, $now, $now, $message]);
}
$sent();
$worker()->run(fn() => $fake);
$worker()->run(fn() => $fake);
$order = $sent();
check($order === ['Früh Neu', 'Früh Mitte', 'Früh Alt'] && $db->fetchCol('SELECT state FROM mailai WHERE bulkid = ? ORDER BY id', [$running]) === ['done', 'done', 'done'], 'A check already running continues by date: ' . json_encode($order));

// At most BULK_MAX: the newest by date of receipt, here those stored first.
$large = $box('Gross', 'shared', null, [2602 => [1, 1]]);
$db->query("INSERT INTO mailmessage (clientid, mailboxid, sourcekey, source, folder, fromname, fromaddress, subject, receivedutc, bodytext, parsestatus, rawpath, rawsize, rawsha256, created)"
	. " SELECT 1, ?, SHA2(CONCAT('select large', seq), 256), 'import', 'INBOX', 'Kunde', 'gross@example.test', CONCAT('Gross ', seq), DATE_SUB(UTC_TIMESTAMP(), INTERVAL seq MINUTE), 'Text', 'ok',"
	. " CONCAT('files/mail/select/', seq), 10, SHA2(CONCAT('select large raw', seq), 256), UTC_TIMESTAMP() FROM seq_1_to_" . (Mail_Service_Ai::BULK_MAX + 3), [$large]);
// The plan checked below is read from exact statistics of this state, taken once (VM-51): InnoDB samples a few pages per
// index, so the estimates varied by run, and the 5,000 rows the start queues would start its recalculation in the
// background, whose timing decided the plan. Every page is read and the recalculation waits until the plan is read.
$db->query('ALTER TABLE mailmessage STATS_SAMPLE_PAGES = 10000, STATS_AUTO_RECALC = 0');
$db->query('ALTER TABLE mailai STATS_SAMPLE_PAGES = 10000, STATS_AUTO_RECALC = 0');
try {
	$db->query('ANALYZE TABLE mailmessage, mailai');
	$start = microtime(true);
	$offer = $inbox(2602)->bulkOffer($large, null, [], $utc);
	$measure['offer 5,003'] = round(microtime(true) - $start, 3);
	$start = microtime(true);
	$queued = $inbox(2602)->bulkStart($large, null, [], $utc, $offer['upto'], $offer['digest']);
	$measure['start 5,000'] = round(microtime(true) - $start, 3);
	$left = $db->fetchCol('SELECT m.subject FROM mailmessage m LEFT JOIN mailai a ON a.mailmessageid = m.id WHERE m.mailboxid = ? AND a.id IS NULL ORDER BY m.id', [$large]);
	check($offer['count'] === Mail_Service_Ai::BULK_MAX + 3 && $offer['take'] === Mail_Service_Ai::BULK_MAX && $queued === Mail_Service_Ai::BULK_MAX
		&& $left === ['Gross ' . (Mail_Service_Ai::BULK_MAX + 1), 'Gross ' . (Mail_Service_Ai::BULK_MAX + 2), 'Gross ' . (Mail_Service_Ai::BULK_MAX + 3)], '5,003 hits: the 5,000 newest by date taken, the three oldest left: ' . json_encode($left));
	$start = microtime(true);
	$db->getProfiler()->setEnabled(true);
	$worker()->run(fn() => $fake);
	$measure['worker with 5,000 queued'] = round(microtime(true) - $start, 3);
	// The query the worker actually ran to pick a queued message: ticked before existing ones, the newest by date first.
	$picks = array_values(array_filter($db->getProfiler()->getQueryProfiles() ?: [], static fn($profile) => str_contains($profile->getQuery(), "ORDER BY a.origin = 'bulk', m.receivedutc DESC, m.id DESC")));
	$db->getProfiler()->setEnabled(false);
	check($sent() === ['Gross 1', 'Gross 2'], 'With 5,000 queued the newest first');
	check($measure['offer 5,003'] < 2.0 && $measure['start 5,000'] < 5.0 && $measure['worker with 5,000 queued'] < 2.0, 'Offer, start and worker stay short: ' . json_encode($measure));
	// Its plan depends on the share of queued rows: here nearly all rows of the table are queued and a scan is right; with
	// the history of a real installation the indexes due or client_message are used (measured separately). The time is bounded above.
	$plan = $picks ? $db->fetchAll('EXPLAIN ' . $picks[0]->getQuery(), array_values($picks[0]->getQueryParams())) : [];
	check($picks && ($plan[0]['table'] ?? '') === 'a' && count($plan) === 2, 'The worker picked with its query, sorted by origin and date: ' . json_encode($plan));
} finally {
	$db->query('ALTER TABLE mailmessage STATS_SAMPLE_PAGES = DEFAULT, STATS_AUTO_RECALC = DEFAULT');
	$db->query('ALTER TABLE mailai STATS_SAMPLE_PAGES = DEFAULT, STATS_AUTO_RECALC = DEFAULT');
}

// --- Mit KI prüfen for ticked messages, and checking a result again ---------------------------------------------------
// Earlier checks of this file end here, so the worker sees only what follows.
$db->query("UPDATE mailai SET state = 'discarded' WHERE state IN ('queued', 'waiting')");
$db->query("UPDATE mailaibulk SET state = 'stopped' WHERE state = 'active'");
$db->query('DELETE FROM mailaiusage');
$settings("[ai]\ncalls_per_run = 50\n");
$grant(500);
// The state a page shows for each message (Mail_Model_Inbox::seen()), as a list or message page loaded now shows it.
$view = static fn(array $ids) => array_combine($ids, array_map(fn(int $id) => Mail_Model_Inbox::seen($job($id)), $ids));
$fresh = static fn(int $id) => Mail_Model_Inbox::seen($job($id));
$answer = static fn(string $summary) => ['status' => 'ok', 'data' => ['summary' => $summary] + VALID, 'usage' => ['input' => 300, 'output' => 40]];
$picks = [];
for ($i = 1; $i <= 6; $i++) $picks[$i] = $import($team, "Auswahl $i", 'Thu, 17 Dec 2026 0' . $i . ':00:00 +0000');
$others = array_map(fn(int $i) => $import($team, "Nicht ausgewählt $i"), [1, 2]);
$inbox(2601)->mark($picks[2], true);
$in = implode(',', $picks);
$snapshot = static fn() => json_encode([$db->fetchAll("SELECT mailmessageid, userid, seen FROM mailmessageuser WHERE mailmessageid IN ($in) ORDER BY mailmessageid, userid"),
	$db->fetchAll("SELECT id, mailboxid, folder, uidvalidity, uid, serverremoved, workstate, workrevision, mark FROM mailmessage WHERE id IN ($in) ORDER BY id")]);
$before = $snapshot();
// Hints and ticks as the list computes them for its rows.
$listed = static fn(int $user, array $filter = []) => $inbox($user)->messages($team, 1, Mail_Model_Inbox::filter($filter))['rows'];
$kinds = static fn(int $user) => array_map(fn(array $check) => $check['kind'], $inbox($user)->checkable($listed($user)));
$taken = [$picks[1], $picks[2], $picks[3]];
// 2601 edits "Vertrieb" without the move permission: three ticked, exactly these three, within the share.
$page = $view($taken);
$outcome = $inbox(2601)->check($page);
$rows = $db->fetchAll('SELECT mailmessageid, origin, state, requestedby FROM mailai WHERE mailboxid = ? ORDER BY mailmessageid', [$team]);
check($outcome === ['new' => 3, 'repeat' => 0, 'pending' => 0, 'skipped' => 0] && array_map('intval', array_column(array_filter($rows, fn(array $row) => $row['state'] === 'queued'), 'mailmessageid')) === $taken
	&& !array_filter($rows, fn(array $row) => in_array((int)$row['mailmessageid'], $others, true)) && array_unique(array_column(array_filter($rows, fn(array $row) => $row['state'] === 'queued'), 'origin')) === ['select'],
	'Three ticked, exactly these three queued within the share: ' . json_encode([$outcome, $rows]));
check($snapshot() === $before, 'Read state, folder and processing stay');
// A double click, a reload of the request and a second editor add nothing.
$generations = $db->fetchPairs('SELECT mailmessageid, generation FROM mailai WHERE mailmessageid IN (' . implode(',', $taken) . ')');
check($inbox(2601)->check($page) === ['new' => 0, 'repeat' => 0, 'pending' => 3, 'skipped' => 0] && $inbox(2602)->check($page) === ['new' => 0, 'repeat' => 0, 'pending' => 3, 'skipped' => 0]
	&& $inbox(2602)->check($view($taken)) === ['new' => 0, 'repeat' => 0, 'pending' => 3, 'skipped' => 0]
	&& $db->fetchPairs('SELECT mailmessageid, generation FROM mailai WHERE mailmessageid IN (' . implode(',', $taken) . ')') === $generations
	&& (int)$db->fetchOne('SELECT COUNT(*) FROM mailai WHERE mailmessageid IN (' . implode(',', $taken) . ')') === 3,
	'Repeated and parallel requests: one work item per message');
check($kinds(2601)[$picks[1]] === 'pending' && $kinds(2603) === [] && $kinds(2602)[$picks[4]] === 'new', 'Ticks for checks: editors with or without the move permission, not readers');
// Rights: a reader, another tenant, the personal mailbox of another user; one allowed among denied ones goes on.
$private = $import($own, 'Privat Auswahl');
check(fails(fn() => $inbox(2603)->check($view([$picks[4], $picks[5]]))) === 'MAIL_DENIED/403' && fails(fn() => $inbox(2604, 2)->check($view([$picks[4], $picks[5]]))) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $inbox(2602)->check($view([$private]))) === 'MAIL_NOT_FOUND/404' && !$job($picks[4]) && !$job($private), 'Reader, other tenant, other user\'s personal mailbox: nothing requested');
check($inbox(2601)->check($view([$private])) === ['new' => 1, 'repeat' => 0, 'pending' => 0, 'skipped' => 0] && $job($private)['origin'] === 'manual' && $job($private)['state'] === 'waiting',
	'The owner\'s released personal mailbox; one ticked message is requested as on its page');
$foreignMessage = $import($foreign, 'Fremde Auswahl', 'Tue, 15 Dec 2026 09:00:00 +0000', 2);
check($inbox(2602)->check($view([$picks[4], $foreignMessage, 2147483647])) === ['new' => 1, 'repeat' => 0, 'pending' => 0, 'skipped' => 2] && !$job($foreignMessage), 'Denied ones among the ticked are skipped');
// The share: with a daily limit of 5 (share 4) the selection waits behind a single request and a new arrival keeps room.
$grant(5);
$single = $import($team, 'Einzeln angefordert');
check($inbox(2602)->analyse($single, false) === 'requested', 'Single request');
$fake->sent = [];
$result = $worker()->run(fn() => $fake);
$order = $sent();
check($result['calls'] === 4 && $order === ['Privat Auswahl', 'Einzeln angefordert', 'Auswahl 4', 'Auswahl 3'] && $result['limited'] === 2
	&& (int)$db->fetchOne("SELECT COUNT(*) FROM mailai WHERE origin = 'select' AND state = 'queued'") === 2, 'Single requests first, the selection within the share of the daily limit: ' . json_encode([$order, $result]));
check(fails(fn() => $inbox(2602)->check($view([$picks[5], $picks[6]]))) === 'none', 'Several queued beyond today\'s share wait');
$grant(1);
check(fails(fn() => $inbox(2602)->check($view([$others[0], $others[1]]))) === 'MAIL_AI_SELECT_SHARE' && !$job($others[0]) && $inbox(2602)->check($view([$others[0]]))['new'] === 1
	&& fails(fn() => $inbox(2602)->check([])) === 'MAIL_AI_SELECT_NONE',
	'Daily limit 1: several are refused, one is requested');
$grant(500);
$db->query('DELETE FROM mailaiusage');
$worker()->run(fn() => $fake);
$sent();
check((int)$db->fetchOne("SELECT COUNT(*) FROM mailai WHERE mailboxid = ? AND state IN ('queued', 'waiting')", [$team]) === 0, 'All done');
// Checking a result again: only explicitly and only from the state shown; the result stays until the new one.
$target = $picks[1];
$first = $job($target);
$db->update('mailai', ['checked' => gmdate('Y-m-d H:i:s', time() - 120)], ['mailmessageid = ?' => $target]);
check($inbox(2601)->analyse($target, true) === 'done' && $inbox(2601)->check($page) === ['new' => 0, 'repeat' => 0, 'pending' => 0, 'skipped' => 3] && $job($target)['state'] === 'done'
	&& (int)$job($target)['generation'] === (int)$first['generation'], 'A result is not checked again without asking, nor from a page that showed an earlier state');
check($kinds(2601)[$target] === 'repeat' && $kinds(2601)[$others[1]] === 'new', 'Offered as a repeat');
$stamp = $job($target)['checked'];
$again = $view([$target, $others[1], $picks[2]]);
$outcome = $inbox(2601)->check($again);
$repeat = $job($target);
check($outcome === ['new' => 1, 'repeat' => 2, 'pending' => 0, 'skipped' => 0], 'Mixed: new and again counted apart: ' . json_encode($outcome));
check($repeat['state'] === 'queued' && $repeat['origin'] === 'select' && $repeat['summary'] === $first['summary'] && $repeat['checked'] === $stamp
	&& (int)$repeat['generation'] === (int)$first['generation'] + 1 && isset($inbox(2601)->hints($listed(2601))[$target]), 'During the repeat the result stays shown');
check($inbox(2601)->check($again) === ['new' => 0, 'repeat' => 0, 'pending' => 3, 'skipped' => 0] && $inbox(2601)->check($view([$target, $picks[2]])) === ['new' => 0, 'repeat' => 0, 'pending' => 2, 'skipped' => 0], 'A reload repeats nothing');
check(!in_array($target, array_map('intval', array_column($listed(2601, ['aistate' => 'unchecked']), 'id')), true) && in_array($target, array_map('intval', array_column($listed(2601, ['aicategory' => 'Angebotsanfrage']), 'id')), true),
	'A result checked again is no unchecked message and stays in the AI filters');
// The repeat fails: the result and its time stay, the failure is shown with it.
$fake->answers = [['status' => 'invalid', 'reason' => 'max_tokens'], ['status' => 'invalid', 'reason' => 'max_tokens']];
$worker()->run(fn() => $fake);
$sent();
$failed = $job($target);
check($failed['state'] === 'failed' && $failed['detail'] === 'max_tokens' && $failed['summary'] === $first['summary'] && $failed['checked'] === $repeat['checked'] && $failed['category'] === $first['category'], 'A failed repeat keeps the result');
check(!in_array($target, array_map('intval', array_column($listed(2601, ['aistate' => 'unchecked']), 'id')), true), 'Still no unchecked message');
// Again from the message page; a late result of an older attempt never replaces a newer check.
check($inbox(2601)->analyse($target, false, $fresh($target)) === 'repeated' && $job($target)['origin'] === 'manual' && $job($target)['state'] === 'waiting', 'Again from the message page');
$fake->answers = [function () use ($db, $inbox, $target, $answer, $fresh) {
	$db->update('mailai', ['state' => 'discarded'], ['mailmessageid = ?' => $target]);
	check($inbox(2602)->analyse($target, false, $fresh($target)) === 'repeated', 'Requested again by a second editor during the call');
	return $answer('Späte Antwort');
}, $answer('Neue Zusammenfassung')];
$worker()->run(fn() => $fake);
$late = $job($target);
check($late['summary'] !== 'Späte Antwort' && in_array($late['state'], ['waiting', 'done'], true), 'The late result is dropped: ' . json_encode([$late['state'], $late['summary']]));
$worker()->run(fn() => $fake);
$sent();
$new = $job($target);
check($new['state'] === 'done' && $new['summary'] === 'Neue Zusammenfassung' && $new['checked'] > $repeat['checked'], 'The newer check replaces the result: ' . json_encode([$new['summary'], $new['checked']]));
// A right revoked between ticking and sending: the queued messages of that user are dropped, the result stays.
check($inbox(2601)->check($view([$picks[3], $picks[6]]))['repeat'] === 2, 'Queued again');
$db->beginTransaction();
$db->update('mailboxuser', ['canwork' => 0], ['mailboxid = ?' => $team, 'userid = ?' => 2601]);
Mail_Service_Ai::revoke($db, 1, 2601, $team, 2605);
$db->commit();
check($job($picks[3])['state'] === 'discarded' && $job($picks[3])['summary'] !== null && $job($picks[6])['state'] === 'discarded' && $worker()->run(fn() => $fake)['calls'] === 0
	&& fails(fn() => $inbox(2601)->check($view([$picks[3]]))) === 'MAIL_DENIED/403', 'Revoked: dropped, nothing sent, the results stay, no new request');
check($kinds(2602)[$picks[3]] === 'repeat', 'A dropped repeat still has its result');
$db->update('mailboxuser', ['canwork' => 1], ['mailboxid = ?' => $team, 'userid = ?' => 2601]);
// Revoked without the administration (a change on another connection): the worker drops it before sending.
check($inbox(2601)->check($view([$picks[3], $picks[6]]))['repeat'] === 2, 'Queued again');
$db->update('mailboxuser', ['canwork' => 0], ['mailboxid = ?' => $team, 'userid = ?' => 2601]);
$result = $worker()->run(fn() => $fake);
check($result['calls'] === 0 && $job($picks[3])['state'] === 'discarded' && $job($picks[3])['summary'] !== null, 'The worker checks the right before sending: ' . json_encode($result));
$db->update('mailboxuser', ['canwork' => 1], ['mailboxid = ?' => $team, 'userid = ?' => 2601]);
$state = (function () use ($db) { mailActor(2605, 1, 1); return Admin_Service_Ai::current()->state(); })();
check($state['done'] === (int)$db->fetchOne('SELECT COUNT(*) FROM mailai WHERE clientid = 1 AND checked IS NOT NULL') && $state['done'] > (int)$db->fetchOne("SELECT COUNT(*) FROM mailai WHERE clientid = 1 AND state = 'done'"),
	'The setup page counts results also while their repeat was dropped');

// --- Bound to the state shown (follow-up of 17.12.2026) ----------------------------------------------------------------
// Every request of a page carries the state it showed for the message: a double click, a second editor, an old form
// after a result, a failure or a stop request nothing and send nothing; from a refreshed page exactly one new check.
$calls = static fn() => [(int)$db->fetchOne('SELECT COALESCE(SUM(calls), 0) FROM mailaiusage WHERE clientid = 1'), count($fake->sent)];
$generation = static fn(int $id) => (int)($job($id)['generation'] ?? 0);
$run = static function () use ($worker, $fake, $calls): array { $before = $calls(); $worker()->run(fn() => $fake); $after = $calls(); return [$after[0] - $before[0], $after[1] - $before[1]]; };
$fake->sent = [];
$fake->answers = [];
$run();
$base = $calls();
$bound = [];
foreach (['Doppelt', 'Erfolg', 'Fehler neu', 'Fehler erneut', 'Zwischenergebnis', 'Auswahl'] as $subject) $bound[$subject] = $import($team, "Gebunden $subject");
// Two editors who saw the same new message and a double click: one work item, one generation, one call.
$id = $bound['Doppelt'];
$shown = $fresh($id);
check($shown === '0' && $inbox(2601)->analyse($id, false, $shown) === 'requested' && $inbox(2601)->analyse($id, false, $shown) === 'pending' && $inbox(2602)->analyse($id, false, $shown) === 'pending'
	&& $inbox(2602)->check([$id => $shown]) === ['new' => 0, 'repeat' => 0, 'pending' => 1, 'skipped' => 0] && $generation($id) === 1, 'Double click and a second editor with the same page: one request');
check($run() === [1, 1] && $job($id)['state'] === 'done' && $inbox(2602)->analyse($id, false, $shown) === 'stale' && $run() === [0, 0] && $generation($id) === 1, 'One call; the old form afterwards requests nothing');
// Two editors on their own connections at the same moment, both with the page showing no check: both wait for the
// lock of the message, one requests, the other finds it planned.
$id = $import($team, 'Gebunden Verbindungen');
$db->beginTransaction();
$db->fetchOne('SELECT id FROM mailmessage WHERE id = ? FOR UPDATE', [$id]);
$children = $pipes = [];
foreach ([2601, 2602] as $user) $children[$user] = proc_open(['php', '-r', 'require ' . var_export(__DIR__ . '/bootstrap.php', true) . "; mailActor($user, 1); echo (new Mail_Model_Inbox())->analyse($id, false, '0');"],
	[1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$user]);
$blocked = 0;
for ($i = 0; $i < 200 && ($blocked = (int)$db->fetchOne("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND INFO LIKE 'SELECT id FROM mailmessage WHERE clientid = % FOR UPDATE'")) < 2; $i++) usleep(50000);
$db->commit();
$outcomes = [];
foreach ($children as $user => $child) { $outcomes[] = stream_get_contents($pipes[$user][1]) . stream_get_contents($pipes[$user][2]); proc_close($child); }
sort($outcomes);
check($blocked === 2 && $outcomes === ['pending', 'requested'] && $generation($id) === 1 && (int)$db->fetchOne('SELECT COUNT(*) FROM mailai WHERE mailmessageid = ?', [$id]) === 1 && $run() === [1, 1],
	'Two connections at once: one request, one call: ' . json_encode([$blocked, $outcomes]));
// An old form after a result in the same second (the time of the result equals the time of the page).
$id = $bound['Erfolg'];
$list = $fresh($id);
check($inbox(2601)->analyse($id, false, $list) === 'requested', 'Requested');
$waiting = $fresh($id);
check($run() === [1, 1], 'One call');
$db->update('mailai', ['checked' => gmdate('Y-m-d H:i:s'), 'requested' => gmdate('Y-m-d H:i:s')], ['mailmessageid = ?' => $id]);
$result = $fresh($id);
check($waiting === '1-waiting' && $result === '1-done' && $inbox(2601)->analyse($id, false, $list) === 'stale' && $inbox(2601)->analyse($id, false, $waiting) === 'stale'
	&& $inbox(2602)->check([$id => $list]) === ['new' => 0, 'repeat' => 0, 'pending' => 0, 'skipped' => 1] && $run() === [0, 0] && $generation($id) === 1, 'Old forms after a result of the same second: nothing');
check($inbox(2601)->analyse($id, false, $result) === 'repeated' && $inbox(2601)->analyse($id, false, $result) === 'pending' && $inbox(2602)->analyse($id, false, $result) === 'pending' && $generation($id) === 2
	&& $run() === [1, 1] && $generation($id) === 2, 'Again from the refreshed page: exactly one new generation and one call');
// An old form after a failure, without a result before: the failure is shown, only the page showing it tries again.
$id = $bound['Fehler neu'];
$list = $fresh($id);
check($inbox(2601)->analyse($id, false, $list) === 'requested', 'Requested');
$fake->answers = [['status' => 'invalid', 'reason' => 'max_tokens', 'usage' => ['input' => 300, 'output' => 2048]]];
check($run() === [1, 1] && $job($id)['state'] === 'failed' && $job($id)['checked'] === null, 'Failed');
check($inbox(2601)->analyse($id, false, $list) === 'stale' && $inbox(2601)->check([$id => $list, $bound['Doppelt'] => '1-waiting']) === ['new' => 0, 'repeat' => 0, 'pending' => 0, 'skipped' => 2] && $run() === [0, 0]
	&& $generation($id) === 1 && $kinds(2601)[$id] === 'new', 'Old forms after the failure: nothing; the list offers it again');
check($inbox(2601)->analyse($id, false, $fresh($id)) === 'requested' && $generation($id) === 2 && $inbox(2601)->analyse($id, false, '1-failed') === 'pending' && $run() === [1, 1] && $job($id)['state'] === 'done', 'From the page showing the failure: one new attempt');
// An old form after a failed repeat: the result, its date and its filters stay; only the page showing the failure repeats.
$id = $bound['Fehler erneut'];
check($inbox(2601)->analyse($id, false, '0') === 'requested' && $run() === [1, 1], 'A result');
$first = $job($id);
$done = $fresh($id);
check($inbox(2601)->analyse($id, false, $done) === 'repeated', 'Again');
$fake->answers = [['status' => 'invalid', 'reason' => 'max_tokens', 'usage' => ['input' => 300, 'output' => 2048]]];
check($run() === [1, 1] && $job($id)['state'] === 'failed', 'The repeat failed');
$failed = $fresh($id);
check($inbox(2601)->analyse($id, false, $done) === 'stale' && $inbox(2601)->analyse($id, false, '0') === 'stale' && $inbox(2602)->check([$id => $done]) === ['new' => 0, 'repeat' => 0, 'pending' => 0, 'skipped' => 1]
	&& $run() === [0, 0] && $generation($id) === 2 && $job($id)['summary'] === $first['summary'] && $job($id)['checked'] === $first['checked']
	&& in_array($id, array_map('intval', array_column($listed(2601, ['aicategory' => 'Angebotsanfrage']), 'id')), true) && !in_array($id, array_map('intval', array_column($listed(2601, ['aistate' => 'unchecked']), 'id')), true)
	&& $kinds(2601)[$id] === 'repeat', 'Old forms after a failed repeat: nothing; the result, its date and its filters stay');
check($inbox(2601)->check([$id => $failed]) === ['new' => 0, 'repeat' => 1, 'pending' => 0, 'skipped' => 0] && $generation($id) === 3 && $inbox(2601)->check([$id => $failed])['pending'] === 1 && $run() === [1, 1]
	&& $job($id)['state'] === 'done', 'From the list showing the failure: one repeat');
// A result arrived meanwhile: the page that showed the check as planned or waiting requests nothing more.
$id = $bound['Zwischenergebnis'];
check($inbox(2601)->check([$id => '0', $bound['Auswahl'] => '0']) === ['new' => 2, 'repeat' => 0, 'pending' => 0, 'skipped' => 0] && $job($id)['origin'] === 'select', 'Queued with another');
$queued = $fresh($id);
check($run() === [2, 2] && $inbox(2601)->analyse($id, false, $queued) === 'stale' && $inbox(2601)->analyse($bound['Auswahl'], false, '1-queued') === 'stale' && $run() === [0, 0] && $generation($id) === 1,
	'The message page that offered to check it now: nothing after the result');
// A stop: the page that showed the check of existing messages planned requests nothing; the refreshed page may.
$stopped = $box('Gestoppt', 'shared', null, [2602 => [1, 1]]);
$halt = [$import($stopped, 'Gestoppt 1'), $import($stopped, 'Gestoppt 2')];
$offer = $inbox(2602)->bulkOffer($stopped, null, [], $utc);
check($inbox(2602)->bulkStart($stopped, null, [], $utc, $offer['upto'], $offer['digest']) === 2, 'Check of existing messages');
$planned = $fresh($halt[0]);
check($inbox(2602)->bulkStop($stopped) === 2 && $inbox(2602)->analyse($halt[0], false, $planned) === 'stale' && $run() === [0, 0] && $job($halt[0])['state'] === 'discarded', 'Old form after a stop: nothing');
check($inbox(2602)->analyse($halt[0], false, $fresh($halt[0])) === 'requested' && $generation($halt[0]) === 2 && $run() === [1, 1] && $job($halt[1])['state'] === 'discarded', 'From the refreshed page: this one only');
// Invalid states shown are no request either.
check($inbox(2601)->analyse($bound['Auswahl'], false, '') === 'stale' && $inbox(2601)->analyse($bound['Auswahl'], false, '9-done') === 'stale' && $run() === [0, 0], 'A missing or invented state requests nothing');
check($calls()[0] - $base[0] === $calls()[1] - $base[1] && $calls()[1] - $base[1] === 12, 'Each call counted once in the daily usage, twelve in all: ' . json_encode([$base, $calls()]));

// --- The end of rights ends single checks as well (follow-up of 17.12.2026) ---------------------------------------------
// A message checked on its own (ticked alone or from its page) ends with the requester's rights like a selection: in
// the same transaction, before or during the call, also when the right is given back in the same second; another
// editor's checks and automatic checks of arrivals stay, nothing old is revived.
$admin = static function (): Mail_Service_Mailbox { mailActor(2605, 1, 1); return new Mail_Service_Mailbox(); };
$single = [];
foreach (['Liste', 'Seite', 'Mehrere 1', 'Mehrere 2', 'Kollege', 'Eingang'] as $subject) $single[$subject] = $import($team, "Entzug $subject");
$request = static function () use ($inbox, $single, $fresh, $db, $job, $now): void {
	foreach ($single as $id) if ($job($id)) $db->delete('mailai', ['mailmessageid = ?' => $id]);
	check($inbox(2601)->check([$single['Liste'] => '0'])['new'] === 1 && $inbox(2601)->analyse($single['Seite'], false, '0') === 'requested'
		&& $inbox(2601)->check([$single['Mehrere 1'] => '0', $single['Mehrere 2'] => '0'])['new'] === 2 && $inbox(2602)->analyse($single['Kollege'], false, '0') === 'requested', 'Requested');
	$db->query("INSERT INTO mailai (clientid, mailboxid, mailmessageid, rawsha256, origin, state, created, requested) SELECT clientid, mailboxid, id, rawsha256, 'auto', 'waiting', ?, ? FROM mailmessage WHERE id = ?",
		[$now, $now, $single['Eingang']]);
};
$states = static fn() => array_map(fn(int $id) => $job($id) ? $job($id)['origin'] . ' ' . $job($id)['state'] . ' ' . $job($id)['generation'] : 'none', $single);
$ended = ['Liste' => 'manual discarded 1', 'Seite' => 'manual discarded 1', 'Mehrere 1' => 'select discarded 1', 'Mehrere 2' => 'select discarded 1', 'Kollege' => 'manual waiting 1', 'Eingang' => 'auto waiting 1'];
$rights = static fn() => json_encode($db->fetchAll('SELECT mailboxid, userid, canwork, canmove FROM mailboxuser WHERE userid IN (2602, 2603) ORDER BY mailboxid, userid'));
$others = $rights();
// Revoked and given back in the same second, before the call: ended in the same transaction, nothing sent or revived.
$request();
$admin()->permission($team, 2601, false);
$admin()->permission($team, 2601, true);
check($states() === $ended && $rights() === $others, 'Edit permission revoked and given back: the single, page and selected checks end, the colleague\'s and the automatic stay: ' . json_encode($states()));
$db->delete('mailai', ['mailmessageid = ?' => $single['Eingang']]);
check($run() === [1, 1] && $job($single['Kollege'])['state'] === 'done' && array_slice($states(), 0, 4) === array_slice($ended, 0, 4), 'Only the colleague\'s check is sent; nothing revived');
// Rolled back with the surrounding transaction: nothing ends.
$request();
$waiting = $states();
$db->beginTransaction();
$db->update('mailboxuser', ['canwork' => 0], ['mailboxid = ?' => $team, 'userid = ?' => 2601]);
check(Mail_Service_Ai::revoke($db, 1, 2601, $team, 2605) === 4, 'Four ended in the transaction');
$db->rollBack();
check($states() === $waiting && $waiting['Liste'] === 'manual waiting 1' && (int)$db->fetchOne('SELECT canwork FROM mailboxuser WHERE mailboxid = ? AND userid = 2601', [$team]) === 1, 'Rolled back: nothing ends');
// Revoked and given back during a call under way: the late result is dropped, the call counted, the rest ended.
$db->delete('mailai', ['mailmessageid IN (?)' => [$single['Kollege'], $single['Eingang']]]);
$db->delete('mailai', ['mailmessageid IN (?)' => [$single['Mehrere 1'], $single['Mehrere 2']]]);
$fake->answers = [function () use ($admin, $team, $answer) { $admin()->permission($team, 2601, false); $admin()->permission($team, 2601, true); return $answer('Zu spät'); }];
check($run() === [1, 1] && $job($single['Liste'])['state'] === 'discarded' && $job($single['Seite'])['state'] === 'discarded' && $job($single['Liste'])['summary'] === null && $job($single['Seite'])['summary'] === null
	&& $run() === [0, 0], 'Revoked during the call: the result dropped, the call counted once, nothing revived: ' . json_encode($states()));
// Removed from the mailbox, deactivated, deleted, moved to another home tenant: the requester's single checks end.
foreach (['removed' => fn() => $admin()->member($team, 2601, false, false), 'deactivated' => fn() => $db->update('user', ['activated' => 0], ['id = ?' => 2601]),
	'deleted' => fn() => $db->update('user', ['deleted' => 1], ['id = ?' => 2601]), 'moved' => fn() => $db->update('user', ['clientid' => 2], ['id = ?' => 2601])] as $case => $change) {
	$request();
	// The administration changes the account and ends its checks in one transaction; a removal runs in its own.
	if ($case === 'removed') $change();
	else {
		$db->beginTransaction();
		$change();
		Mail_Service_Ai::revoke($db, 1, 2601, null, 2605);
		$db->commit();
	}
	check($states() === $ended && $rights() === $others, "Account $case: its checks end, the others stay: " . json_encode($states()));
	if ($case === 'removed') $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $team, 'userid' => 2601, 'canwork' => 1, 'canmove' => 0, 'created' => $now]);
	else $db->update('user', ['activated' => 1, 'deleted' => 0, 'clientid' => 1], ['id = ?' => 2601]);
	$db->delete('mailai', ['mailmessageid = ?' => $single['Eingang']]);
	check($run() === [1, 1] && array_slice($states(), 0, 4) === array_slice($ended, 0, 4), "Account $case and back: only the colleague's check sent, nothing revived");
}

// --- Progress of a check of existing messages and "Was ist offen?" (follow-up of 17.12.2026) ------------------------
// A message the check had finished keeps that outcome in its progress when it is checked again on its own; the later
// check is neither ended by the stop nor revives the check. Unchecked counts exclude dropped repeats that keep a result.
$progressBox = $box('Fortschritt', 'shared', null, [2602 => [1, 1]]);
$step = [];
foreach (['A', 'B'] as $name) $step[$name] = $import($progressBox, "Fortschritt $name");
$progress = static fn() => array_intersect_key($inbox(2602)->bulkOffer($progressBox, null, [], $utc)['progress'] ?? [], array_flip(['state', 'total', 'processed', 'remaining', 'skipped', 'failed', 'unknown']));
$offer = $inbox(2602)->bulkOffer($progressBox, null, [], $utc);
// The worker marks a check done at its next run.
check($inbox(2602)->bulkStart($progressBox, null, [], $utc, $offer['upto'], $offer['digest']) === 2 && $run() === [2, 2] && $run() === [0, 0], 'Two checked');
$twoOfTwo = ['state' => 'done', 'total' => 2, 'processed' => 2, 'remaining' => 0, 'skipped' => 0, 'failed' => 0, 'unknown' => 0];
check($progress() === $twoOfTwo, 'Finished: 2 of 2: ' . json_encode($progress()));
check($inbox(2602)->analyse($step['A'], false, $fresh($step['A'])) === 'repeated' && $progress() === $twoOfTwo && $job($step['A'])['bulkstate'] === 'done', 'Checked again on its own: still 2 of 2: ' . json_encode($progress()));
$fake->answers = [['status' => 'invalid', 'reason' => 'max_tokens', 'usage' => ['input' => 300, 'output' => 2048]]];
check($run() === [1, 1] && $job($step['A'])['state'] === 'failed' && $progress() === $twoOfTwo && $inbox(2602)->analyse($step['A'], false, $fresh($step['A'])) === 'repeated' && $run() === [1, 1] && $progress() === $twoOfTwo,
	'A failed and a successful repeat on its own: still 2 of 2');
// A check with a result, a failure and a planned message; checked again on their own, then stopped.
$db->query("UPDATE mailaibulk SET created = DATE_SUB(created, INTERVAL 1 HOUR), finished = DATE_SUB(finished, INTERVAL 1 HOUR) WHERE mailboxid = ? AND state = 'done'", [$progressBox]);
foreach (['C', 'D', 'E'] as $name) $step[$name] = $import($progressBox, "Fortschritt $name");
$offer = $inbox(2602)->bulkOffer($progressBox, null, [], $utc);
check($inbox(2602)->bulkStart($progressBox, null, [], $utc, $offer['upto'], $offer['digest']) === 3, 'Three queued');
$settings("[ai]\ncalls_per_run = 2\n");
$fake->answers = [$answer('C'), ['status' => 'invalid', 'reason' => 'max_tokens', 'usage' => ['input' => 300, 'output' => 2048]]];
$order = $run();
$settings("[ai]\ncalls_per_run = 50\n");
[$doneOne, $failedOne, $plannedOne] = array_map(fn(string $summary) => (int)$db->fetchOne('SELECT mailmessageid FROM mailai WHERE mailboxid = ? AND bulkid IS NOT NULL AND ' . $summary . ' ORDER BY id DESC LIMIT 1', [$progressBox]),
	["state = 'done' AND summary = 'C'", "state = 'failed'", "state = 'queued'"]);
$running = ['state' => 'active', 'total' => 3, 'processed' => 1, 'remaining' => 1, 'skipped' => 0, 'failed' => 1, 'unknown' => 0];
check($order === [2, 2] && $progress() === $running, 'Running: 1 of 3, 1 failed, 1 pending: ' . json_encode($progress()));
check($inbox(2602)->analyse($failedOne, false, $fresh($failedOne)) === 'requested' && $inbox(2602)->analyse($doneOne, false, $fresh($doneOne)) === 'repeated' && $progress() === $running
	&& $job($failedOne)['bulkstate'] === 'failed' && $job($doneOne)['bulkstate'] === 'done', 'Checked again on their own during the check: its progress stays: ' . json_encode($progress()));
$afterStop = ['state' => 'stopped', 'total' => 3, 'processed' => 1, 'remaining' => 0, 'skipped' => 1, 'failed' => 1, 'unknown' => 0];
check($inbox(2602)->bulkStop($progressBox) === 1 && $progress() === $afterStop && $job($failedOne)['state'] === 'waiting' && $job($doneOne)['state'] === 'waiting' && $job($plannedOne)['state'] === 'discarded',
	'Stopped: the planned message skipped, the checks on their own go on: ' . json_encode($progress()));
check($run() === [2, 2] && $job($failedOne)['state'] === 'done' && $progress() === $afterStop && $inbox(2602)->analyse($plannedOne, false, $fresh($plannedOne)) === 'requested' && $progress() === $afterStop
	&& $run() === [1, 1] && $progress() === $afterStop && $db->fetchOne('SELECT state FROM mailaibulk WHERE mailboxid = ? ORDER BY id DESC LIMIT 1', [$progressBox]) === 'stopped', 'A new check on its own revives nothing; the progress stays');
// Earlier versions detached a message checked again: shown as no longer traceable, nothing invented.
$db->update('mailai', ['bulkid' => null, 'bulkstate' => null], ['mailmessageid = ?' => $doneOne]);
check($progress() === array_replace($afterStop, ['processed' => 0, 'unknown' => 1]), 'A detached message counts as no longer traceable: ' . json_encode($progress()));
// "Was ist offen?": a dropped repeat keeps its result and is no unchecked message; the same scope as the filter "Ungeprüft".
$step['F'] = $import($progressBox, 'Fortschritt F');
$step['G'] = $import($progressBox, 'Fortschritt G');
$db->query("INSERT INTO mailai (clientid, mailboxid, mailmessageid, rawsha256, origin, requestedby, state, created, requested) SELECT clientid, mailboxid, id, rawsha256, 'manual', 2602, 'discarded', ?, ? FROM mailmessage WHERE id = ?", [$now, $now, $step['G']]);
check($inbox(2602)->analyse($step['B'], false, $fresh($step['B'])) === 'repeated', 'Repeat');
$db->update('mailai', ['state' => 'discarded'], ['mailmessageid = ?' => $step['B']]);
$unchecked = static fn(array $filter) => array_map('intval', array_column($inbox(2602)->messages($progressBox, 1, Mail_Model_Inbox::filter(['view' => 'open', 'aistate' => 'unchecked'] + $filter), $utc)['rows'], 'id'));
foreach ([[], ['unread' => '1'], ['q' => 'Fortschritt']] as $filter) {
	$open = $inbox(2602)->triage($progressBox, null, Mail_Model_Inbox::filter($filter), $utc)['unchecked'][$progressBox] ?? 0;
	$listedUnchecked = $unchecked($filter);
	sort($listedUnchecked);
	check($open === count($listedUnchecked) && $listedUnchecked === [$step['F'], $step['G']] && $job($step['B'])['checked'] !== null, '"Was ist offen?" counts as the filter "Ungeprüft": ' . json_encode([$filter, $open, $listedUnchecked]));
}

// --- Checks of existing messages over all inboxes, failed checks again, results again (1.2.1) -----------------------
// 2602 edits "Sammel A" and "Sammel B" and reads "Sammel C"; "Sammel aus" has hints off; 2603 only reads A. The filter
// keeps the earlier mailboxes of 2602 out of these numbers.
// The earlier checks of this file lie an hour back, as they would in use: a start is told apart by its user and time.
$db->query("UPDATE mailaibulk SET state = 'stopped', finished = COALESCE(finished, created) WHERE state = 'active'");
$db->query('UPDATE mailaibulk SET created = DATE_SUB(created, INTERVAL 1 HOUR), finished = DATE_SUB(finished, INTERVAL 1 HOUR)');
$db->query("UPDATE mailai SET state = 'discarded' WHERE state IN ('queued', 'waiting')");
$db->query('DELETE FROM mailaiusage');
$grant(500);
$listA = $box('Sammel A', 'shared', null, [2602 => [1, 0], 2603 => [0, 0]]);
$listB = $box('Sammel B', 'shared', null, [2602 => [1, 0]]);
$listC = $box('Sammel C', 'shared', null, [2602 => [0, 0]]);
$listOff = $box('Sammel aus', 'shared', null, [2602 => [1, 0]]);
$db->update('mailbox', ['aimode' => 'off'], ['id = ?' => $listOff]);
$gather = [];
foreach ([$listA => 3, $listB => 2, $listC => 4, $listOff => 1] as $mailbox => $number) for ($i = 1; $i <= $number; $i++) $gather[$mailbox][] = $import($mailbox, "Sammelliste $mailbox-$i");
$scope = ['q' => 'Sammelliste'];
$items = static fn(int $mailbox) => (int)$db->fetchOne('SELECT COUNT(*) FROM mailai WHERE mailboxid = ?', [$mailbox]);
$all = $inbox(2602)->bulkOffer(null, null, $scope, $utc);
check($all['mailbox'] === null && $all['kind'] === 'unchecked' && $all['canwork'] && $all['count'] === 5 && $all['take'] === 5 && $all['readonly'] === 4 && $all['kept'] === 0 && ($all['progress']['state'] ?? 'none') !== 'active',
	'All inboxes: 5 messages of the two mailboxes 2602 edits, 4 of the read-only one named apart (an earlier ended check may still be shown): ' . json_encode($all));
// The list explains the missing ticks: a mailbox only read, hints off; nothing is requested by showing it.
$rows = $inbox(2602)->messages(null, 1, Mail_Model_Inbox::filter($scope), $utc)['rows'];
$reasons = $inbox(2602)->uncheckable($rows);
check(count($rows) === 10 && array_count_values($reasons) == ['reader' => 4, 'off' => 1] && count(array_filter($inbox(2602)->checkable($rows), fn(array $c) => $c['kind'] === 'new')) === 5 && $items($listA) + $items($listB) + $items($listC) === 0,
	'Ticks over all inboxes: 5 to check, 4 only readable, 1 with hints off: ' . json_encode(array_count_values($reasons)));
// Refused: a reader, another tenant, a changed selection or a manipulated digest; nothing is queued.
$reader = $inbox(2603)->bulkOffer(null, null, $scope, $utc);
check($reader['canwork'] === false && $reader['count'] === 0 && fails(fn() => $inbox(2603)->bulkStart(null, null, $scope, $utc, $all['upto'], $all['digest'])) === 'MAIL_DENIED/403'
	&& fails(fn() => $inbox(2603)->bulkStop(null)) === 'MAIL_DENIED/403', 'A reader of all inboxes: no start, no stop');
// Another tenant's editor is refused whatever its own mailboxes offer (none there, or no share of the daily limit).
$refused = [fails(fn() => $inbox(2604, 2)->bulkStart(null, null, $scope, $utc, $all['upto'], $all['digest'])), fails(fn() => $inbox(2602, 2)->bulkStart(null, null, $scope, $utc, $all['upto'], $all['digest'])),
	fails(fn() => $inbox(2602)->bulkStart(null, null, $scope, $utc, $all['upto'], str_repeat('a', 64))), fails(fn() => $inbox(2602)->bulkStart(null, null, $scope, $utc, $all['upto'] - 1, $all['digest'])),
	fails(fn() => $inbox(2602)->bulkStart(null, null, ['q' => 'Sammelliste ' . $listA], $utc, $all['upto'], $all['digest']))];
check($refused[0] !== 'none' && array_slice($refused, 1) === ['MAIL_DENIED/403', 'MAIL_AI_BULK_CHANGED', 'MAIL_AI_BULK_CHANGED', 'MAIL_AI_BULK_CHANGED']
	&& $items($listA) + $items($listB) + $items($listC) + $items($listOff) === 0, 'Other tenant, tenant switch, manipulated digest, another newest message or filter: nothing queued: ' . json_encode($refused));
// A message removed meanwhile changes the selection; restored, the same selection starts.
$db->update('mailmessage', ['serverremoved' => $now], ['id = ?' => $gather[$listB][0]]);
check(fails(fn() => $inbox(2602)->bulkStart(null, null, $scope, $utc, $all['upto'], $all['digest'])) === 'MAIL_AI_BULK_CHANGED', 'A message removed meanwhile: the selection changed');
$db->update('mailmessage', ['serverremoved' => null], ['id = ?' => $gather[$listB][0]]);
check($inbox(2602)->bulkStart(null, null, $scope, $utc, $all['upto'], $all['digest']) === 5 && $items($listA) === 3 && $items($listB) === 2 && $items($listC) === 0 && $items($listOff) === 0
	&& (int)$db->fetchOne("SELECT COUNT(*) FROM mailaibulk WHERE mailboxid IN ($listA, $listB) AND state = 'active' AND requestedby = 2602") === 2
	&& (int)$db->fetchOne("SELECT COUNT(*) FROM mailai WHERE mailboxid IN ($listA, $listB) AND origin = 'bulk' AND state = 'queued' AND bulkid IS NOT NULL") === 5,
	'Started over all inboxes: one check per editable mailbox, 5 queued, nothing in the read-only mailbox or with hints off');
check(fails(fn() => $inbox(2602)->bulkStart(null, null, $scope, $utc, $all['upto'], $all['digest'])) === 'MAIL_AI_BULK_NONE' && array_count_values(array_map(fn(array $c) => $c['kind'], $inbox(2602)->checkable($rows))) === ['pending' => 5],
	'A second start queues nothing; the rows show the pending checks');
$allProgress = static fn() => array_intersect_key($inbox(2602)->bulkOffer(null, null, $scope, $utc)['progress'] ?? [], array_flip(['state', 'total', 'processed', 'remaining', 'skipped', 'failed', 'failures']));
check($allProgress() === ['state' => 'active', 'total' => 5, 'processed' => 0, 'remaining' => 5, 'skipped' => 0, 'failed' => 0, 'failures' => []], 'Progress over all inboxes: ' . json_encode($allProgress()));
// The edit permission in B is withdrawn before the worker runs: its check is dropped there. A: one result, an unusable
// answer and a refusal for the message.
$db->update('mailboxuser', ['canwork' => 0], ['mailboxid = ?' => $listB, 'userid = ?' => 2602]);
$fake->answers = [$answer('Sammel 1'), ['status' => 'invalid', 'reason' => 'json', 'usage' => ['input' => 300, 'output' => 40]], ['status' => 'refused', 'usage' => ['input' => 300, 'output' => 0]]];
$run();
$db->update('mailboxuser', ['canwork' => 1], ['mailboxid = ?' => $listB, 'userid = ?' => 2602]);
// The worker stopped the check in B at once; the check in A ends at its next run. Both are shown together, as stopped.
$run();
check($allProgress() === ['state' => 'stopped', 'total' => 5, 'processed' => 1, 'remaining' => 0, 'skipped' => 2, 'failed' => 2, 'failures' => ['answer' => 1, 'message' => 1]],
	'Withdrawn in B: stopped and skipped there; A: 1 checked, the failures by what happened: ' . json_encode($allProgress()));
// Failed ones again: only the unusable answer; the refusal for the message stays and is named.
$failed = $inbox(2602)->bulkOffer(null, null, $scope + ['aistate' => 'failed'], $utc);
$refusedOne = (int)$db->fetchOne("SELECT mailmessageid FROM mailai WHERE mailboxid = ? AND error = 'refused'", [$listA]);
check($failed['kind'] === 'failed' && $failed['count'] === 1 && $failed['kept'] === 1 && $inbox(2602)->bulkStart(null, null, $scope + ['aistate' => 'failed'], $utc, $failed['upto'], $failed['digest']) === 1
	&& $job($refusedOne)['state'] === 'failed' && (int)$db->fetchOne("SELECT COUNT(*) FROM mailai WHERE mailboxid = ? AND state = 'queued'", [$listA]) === 1, 'Failed ones again: 1 queued, the refusal for the message kept: ' . json_encode($failed));
$fake->answers = [$answer('Sammel 2')];
$run();
check($inbox(2602)->bulkOffer(null, null, $scope + ['aistate' => 'failed'], $utc)['count'] === 0 && $inbox(2602)->analyse($refusedOne, false, $fresh($refusedOne)) === 'requested', 'Retried: done; the refused one can still be requested on its own');
$db->update('mailai', ['state' => 'failed'], ['mailmessageid = ?' => $refusedOne]);
// Results again: both results stay shown while they are checked again; a failed repeat keeps the result.
$checked = $inbox(2602)->bulkOffer(null, null, $scope + ['aistate' => 'checked'], $utc);
check($checked['kind'] === 'checked' && $checked['count'] === 2 && $inbox(2602)->bulkStart(null, null, $scope + ['aistate' => 'checked'], $utc, $checked['upto'], $checked['digest']) === 2
	&& $db->fetchCol("SELECT summary FROM mailai WHERE mailboxid = ? AND state = 'queued' ORDER BY summary", [$listA]) === ['Sammel 1', 'Sammel 2'], 'Results again: queued with their results kept: ' . json_encode($checked));
$fake->answers = [['status' => 'invalid', 'reason' => 'json', 'usage' => ['input' => 300, 'output' => 40]], $answer('Sammel neu')];
$run();
check($db->fetchCol("SELECT summary FROM mailai WHERE mailboxid = ? AND checked IS NOT NULL ORDER BY summary", [$listA]) === ['Sammel 1', 'Sammel neu'] || $db->fetchCol("SELECT summary FROM mailai WHERE mailboxid = ? AND checked IS NOT NULL ORDER BY summary", [$listA]) === ['Sammel 2', 'Sammel neu'],
	'One repeat failed and kept its result, the other replaced it: ' . json_encode($db->fetchCol("SELECT summary FROM mailai WHERE mailboxid = ? AND checked IS NOT NULL", [$listA])));
// Stop over all inboxes: only the mailboxes 2602 edits.
$rest = $inbox(2602)->bulkOffer(null, null, $scope, $utc);
check($rest['count'] === 2 && $inbox(2602)->bulkStart(null, null, $scope, $utc, $rest['upto'], $rest['digest']) === 2 && $inbox(2602)->bulkStop(null) === 2
	&& (int)$db->fetchOne("SELECT COUNT(*) FROM mailai WHERE mailboxid IN ($listA, $listB) AND state = 'queued'") === 0 && $items($listC) === 0 && $items($listOff) === 0, 'Stopped over all inboxes; read-only and switched-off mailboxes untouched');
$db->update('mailbox', ['aimode' => 'off'], ['id IN (?)' => [$listA, $listB, $listC]]);

// Clean up: work items, usage, the access and the settings as found; messages and mailboxes stay as fixtures, their AI
// hints off, so later checks of the tenant's setup see no released mailbox.
foreach (['mailai', 'mailaibulk', 'mailaiusage', 'mailaifailure', 'mailaiaccess'] as $table) $db->query("DELETE FROM $table");
foreach ($access as $row) $db->insert('mailaiaccess', $row);
$db->update('mailbox', ['aimode' => 'off'], ['id IN (?)' => [$own, $team, $foreign, $stock, $earlier, $large, $stopped, $progressBox]]);
file_put_contents($ini, $original);
Mail_Service_Ai::reset();
echo json_encode($measure, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
echo "PASS: $checks checks of AI checks of chosen messages\n";
