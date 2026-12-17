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

const VALID = ['category' => 'Angebotsanfrage', 'priority' => 'normal', 'reply' => 'ja', 'summary' => 'Anfrage nach Preis und Lieferzeit.', 'next_step' => 'Angebot prüfen', 'deadline' => ''];
// Stand-in for the model: scripted answers (then a valid one), the contents it received.
final class ScriptedProvider implements DEEC_Ai_Provider
{
	public array $answers = [];
	public array $sent = [];
	public function structured(string $instruction, string $content, array $schema, int $maxTokens): array
	{
		$this->sent[] = $content;
		return array_shift($this->answers) ?? ['status' => 'ok', 'data' => VALID, 'usage' => ['input' => 300, 'output' => 40]];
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
foreach (['fields' => VALID + ['score' => '1'], 'type' => ['reply' => true] + VALID, 'value' => ['category' => 'Spam'] + VALID, 'length' => ['summary' => ' '] + VALID] as $reason => $data) {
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
check(!$db->fetchOne("SELECT 1 FROM mailai WHERE detail IS NOT NULL AND detail NOT IN ('status', 'size', 'body', 'shape', 'model', 'max_tokens', 'stop', 'block', 'blocks', 'json', 'object', 'fields', 'type', 'value', 'length')")
	&& !$db->fetchOne("SELECT 1 FROM mailaifailure WHERE detail <> '' AND error <> 'invalid'"), 'Only fixed reasons, only for unusable answers');
// The administrator of the tenant sees the reasons on the setup page, the other tenant none.
mailActor(2605, 1, 1);
$state = Admin_Service_Ai::current()->state();
check($state['reasons']['today'] === ['invalid.max_tokens' => 2, 'invalid.model' => 1, 'invalid.value' => 1, 'refused' => 1, 'timeout' => 1] && $state['reasons']['month'] === $state['reasons']['today'],
	'Setup page: today and this month by reason, most frequent first: ' . json_encode($state['reasons']));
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
$worker()->run(fn() => $fake);
$measure['worker with 5,000 queued'] = round(microtime(true) - $start, 3);
check($sent() === ['Gross 1', 'Gross 2'], 'With 5,000 queued the newest first');
check($measure['offer 5,003'] < 2.0 && $measure['start 5,000'] < 5.0 && $measure['worker with 5,000 queued'] < 2.0, 'Offer, start and worker stay short: ' . json_encode($measure));
$plan = json_encode($db->fetchAll("EXPLAIN SELECT a.id FROM mailai a JOIN mailmessage m ON m.clientid = a.clientid AND m.id = a.mailmessageid WHERE a.clientid = 1 AND a.state = 'queued' ORDER BY m.receivedutc DESC, m.id DESC LIMIT 1"));
check(!str_contains($plan, '"type":"ALL"'), 'The worker finds queued items on an index: ' . $plan);

// Clean up: work items, usage, the access and the settings as found; messages and mailboxes stay as fixtures, their AI
// hints off, so later checks of the tenant's setup see no released mailbox.
foreach (['mailai', 'mailaibulk', 'mailaiusage', 'mailaifailure', 'mailaiaccess'] as $table) $db->query("DELETE FROM $table");
foreach ($access as $row) $db->insert('mailaiaccess', $row);
$db->update('mailbox', ['aimode' => 'off'], ['id IN (?)' => [$own, $team, $foreign, $stock, $earlier, $large]]);
file_put_contents($ini, $original);
Mail_Service_Ai::reset();
echo json_encode($measure, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
echo "PASS: $checks checks of AI checks of chosen messages\n";
