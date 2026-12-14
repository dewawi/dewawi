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
imapControl(['op' => 'generate', 'mailbox' => 'large', 'count' => 20000, 'prefix' => 'Large', 'internaldate' => gmdate('d-M-Y H:i:s +0000')]);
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

// Shared processing on the same 20,000 messages (shared mailbox): requests after the initial import, new arrivals, then the
// web requests of a member with 1,000 open requests and 200 of the member's own: counters, lists per filter and one takeover.
// Earlier versions without the processing state measure the counters and the list for comparison.
$processing = (bool)$db->fetchOne("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mailmessage' AND COLUMN_NAME = 'workstate'");
$db->insert('user', ['id' => 95, 'name' => 'Perf member', 'password' => 'fixture', 'clientid' => 1, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $large, 'userid' => 95, 'created' => gmdate('Y-m-d H:i:s')] + ($processing ? ['canwork' => 1] : []));
if ($processing) {
	$results['shared_work_20000']['open_after_initial_import'] = (int)$db->fetchOne("SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND workstate IS NOT NULL", [$large]);
	$runs = [];
	for ($repeat = 0; $repeat < 3; $repeat++) {
		imapControl(['op' => 'generate', 'mailbox' => 'large', 'count' => 10, 'prefix' => "LargeRequest$repeat", 'internaldate' => gmdate('d-M-Y H:i:s +0000')]);
		$due([$large]);
		$runs[] = $worker();
	}
	$results['shared_work_20000']['ten_new_requests'] = $median($runs) + ['opened' => (int)$db->fetchOne("SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND workstate = 'open'", [$large])];
	$db->query("UPDATE mailmessage SET workstate = 'open' WHERE mailboxid = ? AND workstate IS NULL ORDER BY id LIMIT 970", [$large]);
	$db->query("UPDATE mailmessage SET workstate = 'progress', workuserid = 95 WHERE mailboxid = ? AND workstate IS NULL ORDER BY id DESC LIMIT 200", [$large]);
}
mailActor(95, 1);
$timed = static function (callable $call) use ($questions): array {
	$runs = [];
	for ($i = 0; $i < 3; $i++) {
		$before = $questions();
		$begin = microtime(true);
		$call($i);
		$runs[] = ['seconds' => round(microtime(true) - $begin, 3), 'db_queries' => $questions() - $before - 1];
	}
	sort($runs);
	return $runs[1];
};
$results['shared_work_20000']['counters'] = $timed(static function () use ($db) { $inbox = new Mail_Model_Inbox($db); $inbox->folders($inbox->mailboxes()); });
$results['shared_work_20000']['list_all'] = $timed(static fn() => (new Mail_Model_Inbox($db))->messages($large, 1, Mail_Model_Inbox::filter([])));
if ($processing) {
	foreach (['open', 'mine', 'done'] as $filter) $results['shared_work_20000']['list_' . $filter] = $timed(static fn() => (new Mail_Model_Inbox($db))->messages($large, 1, Mail_Model_Inbox::filter(['work' => $filter])));
	$results['shared_work_20000']['list_open_search'] = $timed(static fn() => (new Mail_Model_Inbox($db))->messages($large, 1, Mail_Model_Inbox::filter(['work' => 'open', 'q' => 'Large'])));
	$targets = array_map('intval', $db->fetchCol("SELECT id FROM mailmessage WHERE mailboxid = ? AND workstate = 'open' ORDER BY id LIMIT 3", [$large]));
	$results['shared_work_20000']['take'] = $timed(static fn($i) => (new Mail_Model_Inbox($db))->work($targets[$i], 'take', 0));
	$results['shared_work_20000']['explain_open_list'] = array_map(static fn($row) => [$row['table'], $row['type'], $row['key'], (int)$row['rows']],
		$db->fetchAll('EXPLAIN SELECT m.id FROM mailmessage m JOIN mailbox b ON b.clientid = m.clientid AND b.id = m.mailboxid JOIN mailboxuser mu ON mu.clientid = m.clientid AND mu.mailboxid = m.mailboxid'
			. " WHERE m.clientid = 1 AND mu.userid = 95 AND b.deleted = 0 AND m.mailboxid = ? AND (m.folder = 'INBOX' OR m.folder IS NULL) AND b.type = 'shared' AND m.workstate = 'open' ORDER BY m.receivedutc DESC, m.id DESC LIMIT 50", [$large]));
}

// The same 20,000 messages as a personal mailbox: regular starts compare the read state with the server. Without the read
// state synchronization (earlier versions) the section measures the same starts for comparison.
$flagSync = class_exists('Mail_Service_Sync') && defined('Mail_Service_Sync::FLAG_LIMIT');
$db->insert('user', ['id' => 90, 'name' => 'Perf owner', 'password' => 'fixture', 'clientid' => 1, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$db->update('mailbox', ['type' => 'personal', 'owneruserid' => 90], ['id = ?' => $large]);
// The stored mailbox password is bound to the owner as well, as when a personal mailbox is set up.
$row = $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$large]);
$db->update('mailbox', ['authfingerprint' => Mail_Service_Account::fingerprint($row, 'imap', Mail_Service_Account::own($row))], ['id = ?' => $large]);
$db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $large, 'userid' => 90, 'created' => gmdate('Y-m-d H:i:s')]);
$repeat = static function (?callable $before = null) use ($worker, $due, $large, $median): array {
	$runs = [];
	for ($i = 0; $i < 3; $i++) {
		if ($before) $before($i);
		$due([$large]);
		$runs[] = $worker();
	}
	return $median($runs) + ['adopted' => array_sum(array_map(static fn($run) => array_sum(array_column($run['mailboxes'], 'adopted')), $runs))];
};
$results['personal_20000']['no_changes'] = $repeat();
if (!$results['personal_20000']['no_changes']['imap_commands']) throw new RuntimeException('Personal mailbox was not retrieved');
$results['personal_20000']['changed_elsewhere_100'] = $repeat(static fn($i) => imapControl(['op' => 'flag', 'mailbox' => 'large', 'uids' => range(1 + $i * 100, 100 + $i * 100), 'set' => true]));
imapControl(['op' => 'configure', 'listener' => 'main', 'flags' => ['condstore' => true]]);
$due([$large]);
$worker();
$results['personal_20000']['no_changes_condstore'] = $repeat();
imapControl(['op' => 'configure', 'listener' => 'main', 'flags' => []]);
if ($flagSync) {
	// Mark all as read in the web request, then the worker writes the changes in bounded runs.
	mailActor(90, 1);
	$before = $questions();
	$begin = microtime(true);
	$marked = (new Mail_Model_Inbox($db))->markAll($large, Mail_Model_Inbox::filter([]), new DateTimeZone('Europe/Berlin'));
	$request = ['messages' => $marked, 'seconds' => round(microtime(true) - $begin, 3), 'db_queries' => $questions() - $before - 1];
	$total = ['starts' => 0, 'seconds' => 0.0, 'written' => 0, 'store_commands' => 0, 'max_rss_kb' => 0];
	do {
		$due([$large]);
		$run = $worker();
		$total['starts']++;
		$total['seconds'] += $run['seconds'];
		$total['written'] += array_sum(array_column($run['mailboxes'], 'written'));
		$total['store_commands'] += count(preg_grep('/^UID STORE /', array_column(imapControl(['op' => 'state', 'brief' => true])['log'], 'command')));
		$total['max_rss_kb'] = max($total['max_rss_kb'], $run['rss_kb']);
		$open = (int)$db->fetchOne("SELECT COUNT(*) FROM mailmessageuser WHERE serverstate = 'pending' AND userid = 90");
	} while ($open && $total['starts'] < 20);
	$total['seconds'] = round($total['seconds'], 1);
	$results['personal_20000']['mark_all_read'] = ['request' => $request, 'worker' => $total];
	$results['personal_20000']['no_changes_after_mark_all'] = $repeat();
}

// One personal mailbox with 20,000 messages in five folders and 200 further folders that are not retrieved: the import of all
// folders, how soon a new INBOX message arrives while the other folders are still importing, then regular starts.
if (class_exists('Mail_Service_Folders')) {
	$structure = [['name' => 'INBOX'], ['name' => 'Sent', 'attributes' => ['\\Sent']], ['name' => 'Archive', 'attributes' => ['\\Archive']], ['name' => 'Projekte', 'attributes' => ['\\Noselect']],
		['name' => 'Projekte/A'], ['name' => 'Projekte/B']];
	for ($i = 0; $i < 200; $i++) $structure[] = ['name' => sprintf('Kunden/%03d', $i), 'subscribed' => false];
	imapControl(['op' => 'folders', 'mailbox' => 'perffolders', 'folders' => $structure]);
	$sizes = ['INBOX' => 2000, 'Sent' => 3000, 'Archive' => 12000, 'Projekte/A' => 1500, 'Projekte/B' => 1500];
	foreach ($sizes as $folder => $count) imapControl(['op' => 'generate', 'mailbox' => 'perffolders', 'folder' => $folder, 'count' => $count, 'prefix' => 'Folder ' . $folder]);
	$multi = $create('perffolders');
	$db->update('mailbox', ['type' => 'personal', 'owneruserid' => 90], ['id = ?' => $multi]);
	$row = $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$multi]);
	$db->update('mailbox', ['authfingerprint' => Mail_Service_Account::fingerprint($row, 'imap', Mail_Service_Account::own($row))], ['id = ?' => $multi]);
	$db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $multi, 'userid' => 90, 'created' => gmdate('Y-m-d H:i:s')]);
	$only([$multi]);
	$pending = static fn(string $name) => $db->fetchOne('SELECT pendingcount FROM mailfolder WHERE mailboxid = ? AND name = ? AND fullsync IS NOT NULL', [$multi, $name]);
	$total = ['starts' => 0, 'seconds' => 0.0, 'imported' => 0, 'max_rss_kb' => 0, 'db_queries' => 0, 'imap_commands' => 0, 'inbox_complete_after_seconds' => null, 'inbox_latency_during_import_seconds' => null];
	do {
		$due([$multi]);
		imapControl(['op' => 'reset']);
		$before = $questions();
		$begin = microtime(true);
		$started = $start();
		if ($total['inbox_latency_during_import_seconds'] === null) {
			// As soon as the INBOX is complete while other folders still import, a new INBOX message arrives.
			// $pending() is false until a folder is complete.
			while (proc_get_status($started[0])['running'] && $pending('INBOX') !== '0') usleep(200000);
			if (proc_get_status($started[0])['running'] && $pending('Archive') !== '0') {
				$total['inbox_complete_after_seconds'] = round($total['seconds'] + microtime(true) - $begin, 1);
				imapControl(['op' => 'add', 'mailbox' => 'perffolders', 'data' => imapMessage('Folder latency')]);
				$added = microtime(true);
				while (!$db->fetchOne('SELECT 1 FROM mailmessage WHERE mailboxid = ? AND subject = ?', [$multi, 'Folder latency']) && microtime(true) - $added < 300) usleep(100000);
				$total['inbox_latency_during_import_seconds'] = round(microtime(true) - $added, 1);
				$total['archive_stored_when_measured'] = (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND folder = ?', [$multi, 'Archive']);
			}
		}
		$run = $finish($started, $begin, $before);
		$total['starts']++;
		$total['seconds'] += $run['seconds'];
		$total['imported'] += $run['imported'];
		$total['db_queries'] += $run['db_queries'];
		$total['imap_commands'] += $run['imap_commands'];
		$total['max_rss_kb'] = max($total['max_rss_kb'], $run['rss_kb']);
		$state = $db->fetchRow('SELECT syncstatus, folderpending FROM mailbox WHERE id = ?', [$multi]);
	} while (($state['syncstatus'] !== 'ok' || (int)$state['folderpending'] > 0) && $total['starts'] < 100);
	$total['seconds'] = round($total['seconds'], 1);
	$total['stored'] = $db->fetchPairs('SELECT folder, COUNT(*) FROM mailmessage WHERE mailboxid = ? GROUP BY folder ORDER BY folder', [$multi]);
	$total['folders_recorded'] = (int)$db->fetchOne('SELECT COUNT(*) FROM mailfolder WHERE mailboxid = ?', [$multi]);
	$results['folders_20000']['initial_import'] = $total;
	$folderRuns = static function (callable $before) use ($worker, $due, $multi, $median): array {
		$runs = [];
		for ($i = 0; $i < 3; $i++) { $before($i); $due([$multi]); $runs[] = $worker(); }
		return $median($runs);
	};
	$results['folders_20000']['no_new_messages'] = $folderRuns(static fn($i) => null);
	$results['folders_20000']['one_new_inbox_message'] = $folderRuns(static fn($i) => imapControl(['op' => 'generate', 'mailbox' => 'perffolders', 'count' => 1, 'prefix' => "FolderNew$i"]));
	// Every folder due at once (their regular refresh): each is examined and compared, new copies retrieved.
	$results['folders_20000']['all_folders_due_one_new_each'] = $folderRuns(static function ($i) use ($db, $multi, $sizes) {
		foreach (array_keys($sizes) as $folder) imapControl(['op' => 'generate', 'mailbox' => 'perffolders', 'folder' => $folder, 'count' => 1, 'prefix' => "FolderDue$i $folder"]);
		$db->update('mailfolder', ['nextattempt' => null], ['mailboxid = ?' => $multi]);
	});
	// The folder list (206 folders) read again.
	$results['folders_20000']['folder_list_read_again'] = $folderRuns(static fn($i) => $db->update('mailbox', ['foldersync' => null], ['id = ?' => $multi]));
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
