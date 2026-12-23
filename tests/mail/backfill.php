<?php

// Search text backfill of the minute worker (A03): 20,000 stored messages with a complete index, a few gaps and an
// interrupted older import; the cost of a run is measured with EXPLAIN, handler reads and time on the worker's own
// connection. Messages are found completely, nothing is skipped or selected again, and an unchanged stock is not read
// again on every start. Results: JSON on stdout, then PASS.
require __DIR__ . '/bootstrap.php';
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
$db = Mail_Model_Database::adapter();
$now = gmdate('Y-m-d H:i:s');
foreach ([1 => 0, 2 => 1, 3 => 0] as $client => $parent) $db->query('INSERT IGNORE INTO client (id, parentid, company, activated) VALUES (?, ?, ?, 1)', [$client, $parent, 'Tenant ' . $client]);
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Backfill', 'address' => 'backfill@mail.test', 'created' => $now, 'type' => 'shared']);
$box = (int)$db->lastInsertId();
$total = 20000;
// Stored messages of one mailbox, created in one statement; searchtext and the mass mail features as the current import
// writes them (their own backfill is checked in triage.php).
$db->query("INSERT INTO mailmessage (clientid, mailboxid, sourcekey, source, subject, fromaddress, recipients, bodytext, searchtext, bulkkind, receivedutc, parsestatus, rawpath, rawsize, rawsha256, created)"
	. " SELECT 1, ?, SHA2(CONCAT('backfill', seq), 256), 'import', CONCAT('Backfill ', seq), CONCAT('kunde', seq, '@kunde.test'), '[{\"name\":\"Team\",\"address\":\"team@mail.test\"}]',"
	. " CONCAT('Inhalt ', seq), CONCAT('Inhalt ', seq, ' Team team@mail.test'), '', ? - INTERVAL seq MINUTE, 'complete', CONCAT('files/mail/backfill/', seq), 1, REPEAT('e', 64), ? FROM seq_1_to_" . $total,
	[$box, $now, $now]);
$ids = $db->fetchCol('SELECT id FROM mailmessage WHERE mailboxid = ? ORDER BY id', [$box]);
$sync = new Mail_Service_Sync($db);
$status = static fn(): array => array_map('intval', $db->fetchPairs("SHOW SESSION STATUS WHERE Variable_name IN ('Handler_read_first', 'Handler_read_key', 'Handler_read_next', 'Handler_read_rnd_next')"));
// One backfill call as the worker makes it: rows read by the server (handler counters), statements, time and the plan.
$measure = static function () use ($db, $sync, $status): array {
	$plan = $db->fetchRow('EXPLAIN ' . Mail_Service_Sync::BACKFILL . ' LIMIT 500');
	$before = $status();
	$begin = microtime(true);
	$filled = $sync->backfill();
	$seconds = microtime(true) - $begin;
	$after = $status();
	$reads = array_sum($after) - array_sum($before);
	return ['filled' => $filled, 'rows_read' => $reads, 'ms' => round($seconds * 1000, 1), 'type' => $plan['type'], 'key' => $plan['key'], 'plan_rows' => (int)$plan['rows'], 'extra' => $plan['Extra']];
};
$pending = static fn(): int => (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND searchtext IS NULL', [$box]);
$results = ['conditions' => ['php' => PHP_VERSION, 'mariadb' => $db->fetchOne('SELECT VERSION()'), 'messages' => $total, 'limit' => 500, 'reads' => 'Handler_read_* of the worker connection']];

// 1. Complete index: every message has its search text. Repeated starts read (almost) nothing.
$results['complete'] = [$measure(), $measure()];
check($results['complete'][1]['filled'] === 0 && $results['complete'][1]['rows_read'] < 100, 'Complete index: a start reads no stock: ' . json_encode($results['complete']));

// 2. A few gaps anywhere (older imports, restored rows): filled in one run, with bounded reads.
$gaps = [$ids[0], $ids[4999], $ids[12345], $ids[$total - 1], $ids[777]];
$db->update('mailmessage', ['searchtext' => null], ['id IN (?)' => $gaps]);
$results['gaps'] = [$measure(), $measure()];
check($results['gaps'][0]['filled'] === 5 && $pending() === 0 && $results['gaps'][0]['rows_read'] < 100 && $results['gaps'][1]['filled'] === 0 && $results['gaps'][1]['rows_read'] < 100,
	'Few gaps: all filled at once, reads bounded by the gaps: ' . json_encode($results['gaps']));
$row = $db->fetchRow('SELECT bodytext, bodyhtml, recipients, cc, searchtext FROM mailmessage WHERE id = ?', [$ids[12345]]);
check($row['searchtext'] === Mail_Service_Import::searchText($row['bodytext'], $row['bodyhtml'], $row['recipients'], $row['cc']) && str_contains($row['searchtext'], 'team@mail.test'), 'Gap filled with the text the import writes');

// 3. An interrupted older import: 3,000 messages without search text. Slices of 500 per start, none skipped, then done.
$db->query('UPDATE mailmessage SET searchtext = NULL WHERE mailboxid = ? AND id >= ?', [$box, $ids[$total - 3000]]);
$runs = [];
do { $runs[] = $measure(); } while ($runs[count($runs) - 1]['filled'] > 0 && count($runs) < 20);
$results['interrupted'] = ['starts' => count($runs), 'filled' => array_sum(array_column($runs, 'filled')), 'max_rows_read' => max(array_column($runs, 'rows_read')), 'max_ms' => max(array_column($runs, 'ms')), 'last' => end($runs)];
check($results['interrupted']['filled'] === 3000 && count($runs) === 7 && $pending() === 0 && $results['interrupted']['max_rows_read'] < 2000, 'Interrupted import: filled in slices of 500, each bounded: ' . json_encode($results['interrupted']));

// 4. No visible text: the empty marker is not selected again; a message still to be processed (NULL) is.
$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => $box, 'sourcekey' => hash('sha256', 'backfill-empty'), 'source' => 'import', 'subject' => 'Ohne Text', 'receivedutc' => $now,
	'parsestatus' => 'complete', 'rawpath' => 'files/mail/backfill/empty', 'rawsize' => 1, 'rawsha256' => str_repeat('e', 64), 'created' => $now]);
$empty = (int)$db->lastInsertId();
check($measure()['filled'] === 1 && $db->fetchOne('SELECT searchtext FROM mailmessage WHERE id = ?', [$empty]) === '' && $measure()['filled'] === 0, 'No visible text: marked as processed, not selected again');

// 5. A gap that appears later below the highest id (a parallel import committing late, a restored row): not skipped.
$db->delete('mailmessage', ['id = ?' => $ids[100]]);
$db->insert('mailmessage', ['id' => $ids[100], 'clientid' => 1, 'mailboxid' => $box, 'sourcekey' => hash('sha256', 'backfill-late'), 'source' => 'import', 'subject' => 'Spät', 'bodytext' => 'Spät gespeichert',
	'receivedutc' => $now, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/backfill/late', 'rawsize' => 1, 'rawsha256' => str_repeat('e', 64), 'created' => $now]);
check($measure()['filled'] === 1 && $db->fetchOne('SELECT searchtext FROM mailmessage WHERE id = ?', [$ids[100]]) === 'Spät gespeichert', 'A later gap below the highest id is found');

// 6. The minute worker itself: a run without due mailboxes and with a complete index stays cheap.
$worker = static function () use ($work): array {
	$begin = microtime(true);
	$process = proc_open(['php', $work . '/application/cli/mail-sync.php', '--mode=run'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $work, ['APPLICATION_ENV' => 'production', 'PATH' => getenv('PATH')]);
	$output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
	return ['code' => proc_close($process), 'ms' => round((microtime(true) - $begin) * 1000), 'output' => $output];
};
$questions = static fn() => (int)$db->fetchOne("SELECT VARIABLE_VALUE FROM information_schema.GLOBAL_STATUS WHERE VARIABLE_NAME = 'QUESTIONS'");
$reads = static fn() => (int)$db->fetchOne("SELECT SUM(VARIABLE_VALUE) FROM information_schema.GLOBAL_STATUS WHERE VARIABLE_NAME IN ('HANDLER_READ_FIRST', 'HANDLER_READ_KEY', 'HANDLER_READ_NEXT', 'HANDLER_READ_RND_NEXT')");
$enabled = $db->fetchCol('SELECT id FROM mailbox WHERE syncenabled = 1');
if ($enabled) $db->update('mailbox', ['syncenabled' => 0], ['id IN (?)' => $enabled]);
// The worker heartbeat is restored afterwards: later tests describe an installation without a running worker.
$heartbeat = $db->fetchRow('SELECT * FROM mailworker WHERE id = 1');
try {
	// The messages of this test were stored without a file count, as before migration 1.2.2-1.3.0/001: earlier starts count
	// them (at most 500 each, see search.php), so this run describes a worker with nothing left to count.
	(new Mail_Model_Worker($db))->beat();
	$files = new Mail_Service_Sync($db);
	for ($i = 0; $i < 100 && (int)$db->fetchOne('SELECT COALESCE(filecursor, 0) FROM mailworker WHERE id = 1') < (int)$db->fetchOne('SELECT MAX(id) FROM mailmessage'); $i++) $files->fileBackfill();
	[$q, $r] = [$questions(), $reads()];
	$run = $worker();
	$results['worker_idle'] = ['code' => $run['code'], 'ms' => $run['ms'], 'statements' => $questions() - $q - 1, 'rows_read' => $reads() - $r];
	check($run['code'] === 0 && str_contains($run['output'], '"status": "ok"') && $results['worker_idle']['rows_read'] < 1000, 'Worker without new mail reads no message stock: ' . json_encode($results['worker_idle']));
	// A gap left while the worker did not run (update maintenance stops it before any database work, see smtp.php) is
	// filled by the next regular start.
	$db->update('mailmessage', ['searchtext' => null], ['id = ?' => $ids[200]]);
	check($pending() === 1 && $worker()['code'] === 0 && $pending() === 0, 'The next start fills a gap');
} finally {
	if ($enabled) $db->update('mailbox', ['syncenabled' => 1], ['id IN (?)' => $enabled]);
	$db->delete('mailworker', ['id = ?' => 1]);
	if ($heartbeat) $db->insert('mailworker', $heartbeat);
}
echo json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
echo "PASS: $checks search text backfill checks\n";
