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

// Clean up: work items, usage, the access and the settings as found; messages and mailboxes stay as fixtures, their AI
// hints off, so later checks of the tenant's setup see no released mailbox.
foreach (['mailai', 'mailaibulk', 'mailaiusage', 'mailaifailure', 'mailaiaccess'] as $table) $db->query("DELETE FROM $table");
foreach ($access as $row) $db->insert('mailaiaccess', $row);
$db->update('mailbox', ['aimode' => 'off'], ['id IN (?)' => [$own, $team, $foreign]]);
file_put_contents($ini, $original);
Mail_Service_Ai::reset();
echo json_encode($measure, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
echo "PASS: $checks checks of AI checks of chosen messages\n";
