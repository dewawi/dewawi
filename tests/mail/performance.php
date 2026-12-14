<?php

// Synthetic comparison of the mail worker (run.py --performance): loopback IMAP server, disposable MariaDB, real worker
// starts. The numbers describe this fixture only, not the capacity of a production server. Results: JSON on stdout.
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/imap_helpers.php';
$db = Mail_Model_Database::adapter();
$accounts = $fixture['accounts'];
$median = static function (array $runs): array {
	$result = [];
	foreach (['seconds', 'rss_kb', 'db_queries', 'imap_commands', 'imap_bytes_sent', 'imap_bytes_received', 'imported'] as $key) {
		$values = array_column($runs, $key);
		sort($values);
		$result[$key] = $values[intdiv(count($values), 2)];
	}
	return $result;
};
$questions = static fn() => (int)$db->fetchOne("SELECT VARIABLE_VALUE FROM information_schema.GLOBAL_STATUS WHERE VARIABLE_NAME = 'QUESTIONS'");
// One worker start, measured from outside: wall time, peak memory of the PHP process, statements, IMAP traffic.
$start = static function () use ($work) {
	$process = proc_open(['/usr/bin/time', '-f', 'rss=%M', 'php', $work . '/application/cli/mail-sync.php', '--mode=run'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $work, ['APPLICATION_ENV' => 'production', 'PATH' => getenv('PATH')]);
	return [$process, $pipes];
};
$finish = static function (array $started, float $begin, int $before) use ($questions): array {
	[$process, $pipes] = $started;
	$output = stream_get_contents($pipes[1]);
	$error = stream_get_contents($pipes[2]);
	$code = proc_close($process);
	$seconds = microtime(true) - $begin;
	$json = json_decode($output, true);
	if ($code !== 0 || !$json || !preg_match('/rss=([0-9]+)/', $error, $rss)) throw new RuntimeException('Worker failed: ' . $error);
	$state = imapControl(['op' => 'state', 'brief' => true]);
	return ['seconds' => round($seconds, 3), 'rss_kb' => (int)$rss[1], 'db_queries' => $questions() - $before - 1, 'imap_commands' => count($state['log']), 'imap_bytes_sent' => $state['bytes']['sent'],
		'imap_bytes_received' => $state['bytes']['received'], 'imported' => array_sum(array_column($json['mailboxes'], 'imported')), 'runs' => count($json['mailboxes']),
		'pending' => array_sum(array_column($json['mailboxes'], 'pending')), 'mailboxes' => $json['mailboxes']];
};
$worker = static function () use ($start, $finish, $questions): array {
	imapControl(['op' => 'reset']);
	$before = $questions();
	$begin = microtime(true);
	return $finish($start(), $begin, $before);
};
$create = static function (string $account, int $client = 1) use ($db, $accounts, $fixture): int {
	$db->insert('mailbox', ['clientid' => $client, 'name' => 'Perf ' . $account, 'address' => $account . '@perf.test', 'created' => gmdate('Y-m-d H:i:s'), 'type' => 'shared', 'imaphost' => '127.0.0.1',
		'imapport' => $fixture['ports']['main'], 'imapsecurity' => 'tls', 'imapuser' => $accounts[$account]['user'], 'credentialsource' => 'imap', 'syncenabled' => 1]);
	$id = (int)$db->lastInsertId();
	$db->update('mailbox', DEEC_Mail_Credentials::encrypt($db, $client, $id, $accounts[$account]['password']), ['id = ?' => $id]);
	$row = $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$id]);
	$db->update('mailbox', ['authfingerprint' => Mail_Service_Account::fingerprint($row, 'imap', Mail_Service_Account::own($row))], ['id = ?' => $id]);
	return $id;
};
// Only the given mailboxes take part; "due" simulates that the regular interval has passed.
$only = static function (array $ids) use ($db): void {
	$db->update('mailbox', ['syncenabled' => 0], ['id <> ?' => 0]);
	if ($ids) $db->update('mailbox', ['syncenabled' => 1], ['id IN (?)' => $ids]);
};
$due = static fn(array $ids) => $db->update('mailbox', ['nextattempt' => null], ['id IN (?)' => $ids]);
$complete = static function (array $ids) use ($db, $worker, $due): array {
	$total = ['starts' => 0, 'seconds' => 0.0, 'imported' => 0, 'max_rss_kb' => 0];
	do {
		$due($ids);
		$run = $worker();
		$total['starts']++;
		$total['seconds'] += $run['seconds'];
		$total['imported'] += $run['imported'];
		$total['max_rss_kb'] = max($total['max_rss_kb'], $run['rss_kb']);
		$open = (int)$db->fetchOne('SELECT COUNT(*) FROM mailbox WHERE id IN (' . implode(',', $ids) . ') AND (syncstatus IS NULL OR syncstatus <> \'ok\')');
	} while ($open && $total['starts'] < 500);
	$total['seconds'] = round($total['seconds'], 1);
	return $total;
};
$results = ['conditions' => ['php' => PHP_VERSION, 'mariadb' => $db->fetchOne('SELECT VERSION()'), 'cpus' => (int)trim((string)shell_exec('nproc')),
	'imap' => 'synthetic Python asyncio server on loopback with TLS', 'messages' => 'about 250 bytes each', 'repetitions' => 3, 'statistic' => 'median']];

$db->insert('client', ['id' => 1, 'parentid' => 0, 'company' => 'Tenant 1', 'activated' => 1]);

// Many mailboxes: 50 with 100 messages each, imported once, then regular starts with 1, 10 and 50 of them.
$perf = [];
for ($i = 0; $i < 50; $i++) {
	imapControl(['op' => 'generate', 'mailbox' => 'perf' . $i, 'count' => 100, 'prefix' => 'Perf' . $i]);
	$perf[] = $create('perf' . $i);
}
$only($perf);
$results['initial_import_50x100'] = $complete($perf);
foreach ([1, 10, 50] as $count) {
	$ids = array_slice($perf, 0, $count);
	$only($ids);
	$scenario = [];
	foreach (['no_new_messages' => 0, 'one_new_message' => 1, 'one_new_message_per_mailbox' => $count] as $name => $new) {
		$runs = [];
		for ($repeat = 0; $repeat < 3; $repeat++) {
			for ($i = 0; $i < $new; $i++) imapControl(['op' => 'generate', 'mailbox' => 'perf' . $i, 'count' => 1, 'prefix' => "New$repeat-$name"]);
			$due($ids);
			$runs[] = $worker();
		}
		$scenario[$name] = $median($runs);
	}
	$results['mailboxes_' . $count] = $scenario;
}

// One large mailbox with 20,000 messages.
imapControl(['op' => 'generate', 'mailbox' => 'large', 'count' => 20000, 'prefix' => 'Large']);
$large = $create('large');
$only([$large]);
$results['large_initial_import_20000'] = $complete([$large]);
foreach (['no_new_messages' => 0, 'one_new_message' => 1, 'ten_new_messages' => 10] as $name => $new) {
	$runs = [];
	for ($repeat = 0; $repeat < 3; $repeat++) {
		if ($new) imapControl(['op' => 'generate', 'mailbox' => 'large', 'count' => $new, 'prefix' => "LargeNew$repeat-$name"]);
		$due([$large]);
		$runs[] = $worker();
	}
	$results['large_20000'][$name] = $median($runs);
}

// Fairness: a second large mailbox starts its initial import while ten regular mailboxes wait for one new message each.
imapControl(['op' => 'generate', 'mailbox' => 'bulk', 'count' => 20000, 'prefix' => 'Bulk']);
$bulk = $create('bulk');
$regular = array_slice($perf, 0, 10);
$only(array_merge([$bulk], $regular));
$db->update('mailbox', ['nextattempt' => gmdate('Y-m-d H:i:s', time() - 600)], ['id = ?' => $bulk]);
$db->update('mailbox', ['nextattempt' => gmdate('Y-m-d H:i:s', time() - 5)], ['id IN (?)' => $regular]);
for ($i = 0; $i < 10; $i++) imapControl(['op' => 'generate', 'mailbox' => 'perf' . $i, 'count' => 1, 'prefix' => 'Fair']);
imapControl(['op' => 'reset']);
$before = $questions();
$begin = microtime(true);
$started = $start();
// A second wave arrives while the worker may still be importing.
sleep(65);
$second = microtime(true);
for ($i = 0; $i < 10; $i++) imapControl(['op' => 'generate', 'mailbox' => 'perf' . $i, 'count' => 1, 'prefix' => 'Fair2']);
$run = $finish($started, $begin, $before);
$order = [];
foreach ($run['mailboxes'] as $position => $entry) if (in_array($entry['mailbox'], $regular, true)) $order[] = $position;
$secondWave = (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid IN (' . implode(',', $regular) . ') AND subject LIKE \'Fair2 %\'');
$results['fairness'] = ['worker_seconds' => $run['seconds'], 'bulk_imported_in_start' => array_sum(array_map(static fn($entry) => $entry['mailbox'] === $bulk ? $entry['imported'] : 0, $run['mailboxes'])),
	'positions_of_regular_runs' => $order, 'regular_runs' => count($order), 'second_wave_processed_in_same_start' => $secondWave, 'second_wave_added_after_seconds' => round($second - $begin, 1)];
echo json_encode($results, JSON_PRETTY_PRINT) . "\n";
