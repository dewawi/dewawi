<?php

// Read state synchronization: in personal mailboxes the owner's explicit changes are written to the server and changes made
// elsewhere are adopted; shared mailboxes keep a read state per member and never change the server. Covers the transition
// of existing read states, failures, conflicts, identity, authorization, tenants and the IMAP command allowlist.
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/imap_helpers.php';
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
function fails(callable $run): string { try { $run(); return 'none'; } catch (Throwable $e) { return $e instanceof DomainException ? $e->getMessage() : $e->getMessage() . '/' . $e->getCode(); } }
$db = Mail_Model_Database::adapter();
$ports = $fixture['ports'];
$accounts = $fixture['accounts'];
$now = gmdate('Y-m-d H:i:s');
$zone = new DateTimeZone('Europe/Berlin');
// 51 owns a personal mailbox and shares one with 52; 53 belongs to tenant 2.
foreach ([51 => 1, 52 => 1, 53 => 2] as $id => $client) $db->insert('user', ['id' => $id, 'name' => 'Reader ' . $id, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$mailbox = static function (int $client, string $account, array $values, array $members) use ($db, $now, $ports, $accounts): int {
	$db->insert('mailbox', $values + ['clientid' => $client, 'name' => ucfirst($account), 'address' => $account . '-' . bin2hex(random_bytes(3)) . '@mail.test', 'created' => $now, 'type' => 'shared',
		'imaphost' => 'mail.test', 'imapport' => $ports['main'], 'imapsecurity' => 'tls', 'imapuser' => $accounts[$account]['user'], 'credentialsource' => 'imap', 'syncenabled' => 1]);
	$id = (int)$db->lastInsertId();
	$db->update('mailbox', DEEC_Mail_Credentials::encrypt($db, $client, $id, $accounts[$account]['password']), ['id = ?' => $id]);
	$row = $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$id]);
	$db->update('mailbox', ['authfingerprint' => Mail_Service_Account::fingerprint($row, 'imap', Mail_Service_Account::own($row))], ['id = ?' => $id]);
	foreach ($members as $user) $db->insert('mailboxuser', ['clientid' => $client, 'mailboxid' => $id, 'userid' => $user, 'created' => $now]);
	return $id;
};
$protocol = static fn() => imapControl(['op' => 'state']);
// Every command sent by the synchronization must be on the allowlist: reading, SELECT of the INBOX and \Seen on given UIDs.
$unsafe = [];
$results = [];
$run = static function (int $id, int $client = 1, array $limits = []) use ($db, $protocol, &$unsafe, &$results): array {
	imapControl(['op' => 'reset']);
	$result = (new Mail_Service_Sync($db, $limits))->run($client, $id, microtime(true) + 60);
	$state = $protocol();
	foreach ($state['log'] as $entry) {
		if ($entry['listener'] === 'main' && !preg_match('/^(CAPABILITY|AUTHENTICATE \[redacted\]|LOGIN \[redacted\]|(EXAMINE|SELECT) "INBOX"( \(CONDSTORE\))?|(LIST|LSUB) "" "\*"|UID SEARCH (ALL|UNSEEN|DELETED|UID [0-9]+:\*)'
			. '|UID FETCH [0-9,]+ \((UID|RFC822\.SIZE|FLAGS|INTERNALDATE|BODY\.PEEK\[\])( (UID|RFC822\.SIZE|FLAGS|INTERNALDATE|BODY\.PEEK\[\]))*\)|UID STORE [0-9]+(,[0-9]+)* [+-]FLAGS\.SILENT \(\\\\Seen\)|LOGOUT|NOOP)$/D', $entry['command'])) $unsafe[] = $entry['command'];
	}
	array_push($unsafe, ...array_column($state['violations'], 'command'));
	return $results[] = $result;
};
$commands = static fn() => array_values(array_map(static fn($entry) => $entry['command'], array_filter($protocol()['log'], static fn($entry) => $entry['listener'] === 'main')));
$stores = static fn() => array_values(array_map(static fn($store) => [$store['mode'], $store['uids']], array_filter($protocol()['stores'], static fn($store) => $store['listener'] === 'main')));
$flags = static fn(string $box) => $protocol()['flags'][$box];
$serverSeen = static fn(string $box) => array_map('intval', array_keys(array_filter($flags($box), static fn($list) => in_array('\\Seen', $list, true))));
$localSeen = static fn(int $box, int $user) => array_map('intval', $db->fetchCol('SELECT m.uid FROM mailmessage m LEFT JOIN mailmessageuser r ON r.clientid = m.clientid AND r.mailmessageid = m.id AND r.userid = ?'
	. ' WHERE m.mailboxid = ? AND m.serverremoved IS NULL AND m.uid IS NOT NULL AND COALESCE(r.seen, m.seenatimport) = 1 ORDER BY m.uid', [$user, $box]));
$message = static fn(int $box, int $uid) => (int)$db->fetchOne('SELECT id FROM mailmessage WHERE mailboxid = ? AND uid = ? AND serverremoved IS NULL', [$box, $uid]);
$entry = static fn(int $id, int $user) => $db->fetchRow('SELECT seen, serverstate, serverrevision, serverattempts FROM mailmessageuser WHERE mailmessageid = ? AND userid = ?', [$id, $user]) ?: null;
$inbox = static function (int $user, int $client = 1): Mail_Model_Inbox { mailActor($user, $client); return new Mail_Model_Inbox(); };
$mark = static fn(int $user, int $id, bool $seen, int $client = 1) => $inbox($user, $client)->mark($id, $seen);
$configure = static fn(array $flags = []) => imapControl(['op' => 'configure', 'listener' => 'main', 'flags' => $flags]);
$add = static fn(string $box, string $subject, array $flags = []) => imapControl(['op' => 'add', 'mailbox' => $box, 'data' => imapMessage($subject), 'flags' => $flags])['uid'];
// Another mail client (Thunderbird, webmail) on the same account.
$client = static function (string $account, array $actions) use ($fixture, $work): array {
	$process = proc_open(['python3', '-I', __DIR__ . '/thunderbird.py'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
	fwrite($pipes[0], json_encode(['port' => $fixture['ports']['thunderbird'], 'cafile' => $work . '/pki/ca.pem', 'user' => $fixture['accounts'][$account]['user'], 'password' => $fixture['accounts'][$account]['password'], 'actions' => $actions]));
	fclose($pipes[0]);
	$output = stream_get_contents($pipes[1]);
	proc_close($process);
	return json_decode($output, true) ?? [];
};
$private = static function (string $method, ...$arguments) use ($db) {
	$call = new ReflectionMethod(Mail_Service_Sync::class, $method);
	return $call->invoke(new Mail_Service_Sync($db), ...$arguments);
};

// --- Transition: read states stored before the synchronization existed are never written; the server state applies ---
imapControl(['op' => 'reset']);
foreach ([['Seen'], [], ['Flagged'], ['Seen', 'Answered'], [], []] as $number => $list) $add('personal', 'Personal flags ' . ($number + 1), array_map(static fn($flag) => '\\' . $flag, $list));
$personal = $mailbox(1, 'personal', ['type' => 'personal', 'owneruserid' => 51, 'name' => 'Personal 51'], [51]);
$shared = $mailbox(1, 'teamflags', ['name' => 'Team flags'], [51, 52]);
$result = $run($personal);
check($result['status'] === 'ok' && $result['imported'] === 6 && $result['written'] === 0 && $result['adopted'] === 0, 'Personal mailbox imported: ' . json_encode($result));
check(in_array('EXAMINE "INBOX"', $commands(), true) && !preg_grep('/^(SELECT|UID STORE)/', $commands()) && in_array('UID SEARCH UNSEEN', $commands(), true), 'Without own changes the INBOX is only examined: ' . json_encode($commands()));
check($localSeen($personal, 51) === [1, 4], 'Server \\Seen at import is the read state');
// As after the upgrade: local marks of an earlier version (no server state) and one new action before the first comparison.
foreach ([2 => 1, 5 => 1, 4 => 0] as $uid => $seen) $db->insert('mailmessageuser', ['clientid' => 1, 'mailmessageid' => $message($personal, $uid), 'userid' => 51, 'seen' => $seen, 'modified' => $now]);
$db->update('mailfolder', ['flagmodseq' => null, 'flagsync' => null], ['mailboxid = ?' => $personal]);
$serverBefore = $flags('personal');
check($localSeen($personal, 51) === [1, 2, 5] && $entry($message($personal, 2), 51)['serverstate'] === null, 'Historical local read states carry no server change');
$mark(51, $message($personal, 6), true);
check($entry($message($personal, 6), 51)['serverstate'] === 'pending', 'New action after the upgrade is registered for the server');
$result = $run($personal);
check($stores() === [['+FLAGS.SILENT', [6]]] && $result['written'] === 1 && $result['adopted'] === 3, 'Only the new action is written; historical marks are replaced by the server state: ' . json_encode([$stores(), $result]));
check($localSeen($personal, 51) === [1, 4, 6] && $serverSeen('personal') === [1, 4, 6], 'Local and server read state agree');
check($flags('personal')['3'] === ['\\Flagged'] && $flags('personal')['4'] === ['\\Answered', '\\Seen'] && array_diff_key($flags('personal'), ['6' => 1]) === array_diff_key($serverBefore, ['6' => 1]), 'No other flag or message changed');
check(in_array('SELECT "INBOX"', $commands(), true) && $entry($message($personal, 6), 51)['serverstate'] === null, 'Opened for writing only with own changes; confirmed change completed');

// --- Shared mailbox: a read state per member, the server never changes ---
foreach ([['\\Seen'], [], []] as $number => $list) $add('teamflags', 'Team flags ' . ($number + 1), $list);
check($run($shared)['imported'] === 3, 'Shared mailbox imported');
$teamBefore = $flags('teamflags');
$mark(51, $message($shared, 2), true);
$mark(52, $message($shared, 1), false);
check($entry($message($shared, 2), 51)['serverstate'] === null && $entry($message($shared, 1), 52)['serverstate'] === null, 'Shared read states are never registered for the server');
$result = $run($shared);
check($result['status'] === 'ok' && !preg_grep('/^(SELECT|UID STORE|UID SEARCH UNSEEN)/', $commands()) && $flags('teamflags') === $teamBefore && $result['written'] + $result['adopted'] === 0, 'Shared mailbox stays read-only: ' . json_encode($commands()));
check($localSeen($shared, 51) === [1, 2] && $localSeen($shared, 52) === [], 'Each member keeps an own read state');
$client('teamflags', [['seen', 3]]);
$run($shared);
check($localSeen($shared, 51) === [1, 2] && $localSeen($shared, 52) === [], 'Read elsewhere: members keep their read state');

// --- Personal mailbox: changes in DEWAWI reach the server, changes elsewhere reach DEWAWI ---
$mark(51, $message($personal, 2), true);
check($inbox(51)->message($message($personal, 2))['serverstate'] === 'pending' && $localSeen($personal, 51) === [1, 2, 4, 6], 'Marked read: immediately read in DEWAWI, server change pending');
$result = $run($personal);
check($stores() === [['+FLAGS.SILENT', [2]]] && $result['written'] === 1 && $serverSeen('personal') === [1, 2, 4, 6] && $entry($message($personal, 2), 51)['serverstate'] === null, 'Read in DEWAWI: read on the server');
$mark(51, $message($personal, 2), false);
$result = $run($personal);
check($stores() === [['-FLAGS.SILENT', [2]]] && $serverSeen('personal') === [1, 4, 6] && $localSeen($personal, 51) === [1, 4, 6], 'Unread in DEWAWI: unread on the server');
$client('personal', [['seen', 5], ['unseen', 1]]);
$uidnext = $db->fetchOne('SELECT uidnext FROM mailfolder WHERE mailboxid = ?', [$personal]);
$result = $run($personal);
check($result['adopted'] === 2 && $stores() === [] && $localSeen($personal, 51) === [4, 5, 6], 'Read and unread in another client: adopted: ' . json_encode($result));
check(array_values(preg_grep('/^UID SEARCH /', $commands())) === ['UID SEARCH UID 7:*', 'UID SEARCH UNSEEN', 'UID SEARCH DELETED'], 'Flag changes found without new messages: ' . json_encode($commands()));
check(!preg_grep('/BODY\.PEEK|^UID FETCH/', $commands()) && $db->fetchOne('SELECT uidnext FROM mailfolder WHERE mailboxid = ?', [$personal]) === $uidnext, 'Nothing downloaded; UIDNEXT and count unchanged');
$client('personal', [['read', 3]]);
check($run($personal)['adopted'] === 1 && $localSeen($personal, 51) === [3, 4, 5, 6] && $flags('personal')['3'] === ['\\Flagged', '\\Seen'], 'Opened in another client: adopted, older message included');

// --- CONDSTORE: an unchanged HIGHESTMODSEQ proves that no flag changed ---
$configure(['condstore' => true]);
$run($personal);
check(in_array('EXAMINE "INBOX" (CONDSTORE)', $commands(), true) && in_array('UID SEARCH UNSEEN', $commands(), true) && $db->fetchOne('SELECT flagmodseq FROM mailfolder WHERE mailboxid = ?', [$personal]) !== null, 'First comparison records the modification sequence');
check($run($personal)['adopted'] === 0 && !in_array('UID SEARCH UNSEEN', $commands(), true), 'Unchanged modification sequence: no flag comparison');
$client('personal', [['unseen', 3]]);
check($run($personal)['adopted'] === 1 && in_array('UID SEARCH UNSEEN', $commands(), true) && $localSeen($personal, 51) === [4, 5, 6], 'Changed modification sequence: compared and adopted');
// A server that changes a flag without a new modification sequence is still compared within FULL_CHECK.
imapControl(['op' => 'flag', 'mailbox' => 'personal', 'uids' => [4], 'set' => false, 'silent' => true]);
check($run($personal)['adopted'] === 0 && $localSeen($personal, 51) === [4, 5, 6], 'Silent change not seen before the periodic comparison');
$db->update('mailfolder', ['flagsync' => gmdate('Y-m-d H:i:s', time() - Mail_Service_Sync::FULL_CHECK - 5)], ['mailboxid = ?' => $personal]);
check($run($personal)['adopted'] === 1 && $localSeen($personal, 51) === [5, 6], 'Periodic comparison adopts the silent change');
$mark(51, $message($personal, 1), true);
check($run($personal)['written'] === 1 && in_array('SELECT "INBOX" (CONDSTORE)', $commands(), true) && $run($personal)['adopted'] === 0 && in_array('UID SEARCH UNSEEN', $commands(), true), 'Own write changes the sequence: compared once more');
$configure(['condstore' => true, 'nomodseq' => true]);
$run($personal);
check(in_array('UID SEARCH UNSEEN', $commands(), true) && $run($personal)['status'] === 'ok' && in_array('UID SEARCH UNSEEN', $commands(), true), 'Without modification sequences every run compares');
$configure();

// --- Conflicts: the newest intent wins; a confirmation of an older change never completes a newer one ---
$mark(51, $message($personal, 5), false);
$mark(51, $message($personal, 5), true);
$mark(51, $message($personal, 5), false);
$result = $run($personal);
check($stores() === [['-FLAGS.SILENT', [5]]] && $serverSeen('personal') === [1, 6], 'Rapid opposite marks: one write with the last state: ' . json_encode($stores()));
$box = $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$personal]);
$mark(51, $message($personal, 5), true);
$older = $private('changes', $box, $private('folders', $box))['INBOX'];
$mark(51, $message($personal, 5), false);
$private('settle', 1, $older, 'confirm');
check($entry($message($personal, 5), 51)['serverstate'] === 'pending' && $entry($message($personal, 5), 51)['seen'] === '0', 'Confirmation of the older revision leaves the newer change pending');
$run($personal);
check($stores() === [['-FLAGS.SILENT', [5]]] && $serverSeen('personal') === [1, 6] && $entry($message($personal, 5), 51)['serverstate'] === null, 'Newer change written');
// A pending change is never overwritten by the server state, also when its write is not confirmed.
$client('personal', [['seen', 5]]);
$mark(51, $message($personal, 5), false);
$configure(['store_ignore' => true]);
$result = $run($personal);
check($result['written'] === 0 && $result['adopted'] === 0 && $entry($message($personal, 5), 51)['serverstate'] === 'pending' && (int)$entry($message($personal, 5), 51)['serverattempts'] === 1
	&& $localSeen($personal, 51) === [1, 6], 'Unconfirmed write: change stays pending and is not replaced by the server state: ' . json_encode($result));
$configure();
check($run($personal)['written'] === 1 && $serverSeen('personal') === [1, 6], 'Written at the next run');

// --- Mark all: only the messages of the list (mailbox, search, filter); per mailbox its own rule ---
$add('personal', 'Angebot Pumpe');
$add('personal', 'Rechnung acht');
$add('teamflags', 'Angebot Team');
$run($personal);
$run($shared);
$sharedBefore = [$localSeen($shared, 51), $localSeen($shared, 52)];
check($inbox(51)->markAll(null, Mail_Model_Inbox::filter(['q' => 'Angebot']), $zone) === 2, 'Search across mailboxes: two unread matches');
check($entry($message($personal, 7), 51)['serverstate'] === 'pending' && $entry($message($shared, 4), 51)['serverstate'] === null && $entry($message($shared, 4), 52) === null, 'Personal match registered for the server, shared match only for this member');
$run($shared);
check(!preg_grep('/^(SELECT|UID STORE)/', $commands()) && !in_array('\\Seen', $flags('teamflags')['4'], true) && $localSeen($shared, 52) === $sharedBefore[1], 'Shared mailbox unchanged on the server and for the other member');
$run($personal);
check($stores() === [['+FLAGS.SILENT', [7]]] && !in_array(8, $serverSeen('personal'), true), 'Only the matching personal message written');
$unread = array_values(array_diff(array_map('intval', array_keys($flags('personal'))), $serverSeen('personal')));
check($inbox(51)->markAll($personal, Mail_Model_Inbox::filter([]), $zone) === count($unread) && $localSeen($shared, 51) === array_values(array_unique(array_merge($sharedBefore[0], [4]))), 'Selected mailbox only');
$run($personal);
$written = $stores();
sort($written[0][1]);
check(count($written) === 1 && $written[0] === ['+FLAGS.SILENT', $unread] && $serverSeen('personal') === array_map('intval', array_keys($flags('personal'))), 'All unread messages of the mailbox written at once: ' . json_encode($written));

// --- Local and server-removed messages keep their local state ---
$local = (new Mail_Service_Import($db, 51))->import(1, $personal, imapMessage('Local file only'))['id'];
$mark(51, $local, false);
$mark(51, $local, true);
check($entry($local, 51)['serverstate'] === null, 'Message without server location: local only');
$removed = $message($personal, 8);
imapControl(['op' => 'expunge', 'mailbox' => 'personal', 'uid' => 8]);
check($run($personal)['removed'] === 1, 'Removed on the server');
$mark(51, $removed, false);
check($entry($removed, 51)['serverstate'] === null && $entry($removed, 51)['seen'] === '0', 'Server-removed message: local only');
// Removed between the action and the write: the write affects nothing else, and the change ends with the removal.
$gone = $message($personal, 7);
$mark(51, $gone, false);
imapControl(['op' => 'expunge', 'mailbox' => 'personal', 'uid' => 7]);
$serverBefore = $flags('personal');
$result = $run($personal);
check($result['removed'] === 1 && $entry($gone, 51)['serverstate'] === null && $entry($gone, 51)['seen'] === '0' && $flags('personal') === $serverBefore, 'Removed before the write: nothing else changed: ' . json_encode($result));
check(array_merge([], ...array_column($stores(), 1)) === [] && ($run($personal)['written'] === 0 && $stores() === []), 'No further attempt');

// --- Failures: a change counts as written only when the server reports the intended flag afterwards ---
$target = $message($personal, 2);
$mark(51, $target, false);
$configure(['store_drop' => true]);
$result = $run($personal);
check($result['status'] !== 'ok' && $entry($target, 51)['serverstate'] === 'pending' && in_array(2, $serverSeen('personal'), true), 'Connection lost before the write: pending: ' . $result['status']);
$configure();
$db->update('mailbox', ['syncblocked' => 0], ['id = ?' => $personal]);
check($run($personal)['written'] === 1 && !in_array(2, $serverSeen('personal'), true), 'Written after the connection is back');
// A server that drops the connection on every write: refused once the attempts are used up, retrieval goes on.
$mark(51, $target, true);
$configure(['store_drop' => true]);
$statuses = [];
for ($i = 0; $i < Mail_Service_Sync::FLAG_ATTEMPTS; $i++) {
	$statuses[] = $run($personal)['status'];
	$db->update('mailbox', ['syncblocked' => 0], ['id = ?' => $personal]);
}
$add('personal', 'Arrival while writes fail');
$result = $run($personal);
check(!in_array('ok', $statuses, true) && $result['status'] === 'ok' && $result['refused'] === 1 && $result['imported'] === 1 && !preg_grep('/^UID STORE/', $commands())
	&& $entry($target, 51)['serverstate'] === 'rejected' && !in_array(2, $serverSeen('personal'), true), 'Every write dropped: refused, retrieval continues: ' . json_encode([$statuses, $result]));
$configure();
$mark(51, $target, false);
check($run($personal)['written'] === 1 && !in_array(2, $serverSeen('personal'), true), 'New action written once the server accepts writes');
$mark(51, $target, true);
$configure(['store_drop_after' => true]);
$result = $run($personal);
check($result['status'] !== 'ok' && $entry($target, 51)['serverstate'] === 'pending' && in_array(2, $serverSeen('personal'), true), 'Connection lost after the write: not counted as written');
$configure();
$db->update('mailbox', ['syncblocked' => 0], ['id = ?' => $personal]);
check($run($personal)['written'] === 1 && $stores() === [['+FLAGS.SILENT', [2]]] && $entry($target, 51)['serverstate'] === null, 'Repeated and confirmed');
foreach (['flags_missing' => false, 'flags_inverted' => true] as $fault => $seen) {
	$mark(51, $target, $seen);
	$configure([$fault => true]);
	$result = $run($personal);
	check($result['written'] === 0 && $entry($target, 51)['serverstate'] === 'pending', 'Missing or contradictory flags are no confirmation (' . $fault . ')');
	$configure();
	check($run($personal)['written'] === 1 && $entry($target, 51)['serverstate'] === null, 'Confirmed once the flags are reported (' . $fault . ')');
}
$mark(51, $target, false);
$configure(['store_no' => true]);
$refused = array_map(static fn() => $run($personal)['refused'], range(1, Mail_Service_Sync::FLAG_ATTEMPTS));
check($refused === [0, 0, 1] && $entry($target, 51)['serverstate'] === 'rejected' && in_array(2, $serverSeen('personal'), true), 'Refused write: limited attempts, then refused: ' . json_encode($refused));
check($run($personal)['refused'] === 0 && !preg_grep('/^(SELECT|UID STORE)/', $commands()) && !in_array(2, $localSeen($personal, 51), true), 'No endless retries; the local state stays');
check(array_column($inbox(51)->mailboxes(), 'refused', 'id')[$personal] === 1 && $inbox(51)->message($target)['serverstate'] === 'rejected', 'Refusal shown to the owner');
$configure();
$mark(51, $target, false);
check($run($personal)['written'] === 1 && !in_array(2, $serverSeen('personal'), true) && array_column($inbox(51)->mailboxes(), 'refused', 'id')[$personal] === 0, 'A new action is tried again');
$mark(51, $target, true);
$configure(['select_readonly' => true]);
$arrival = $add('personal', 'Read-only arrival');
$result = $run($personal);
check($result['status'] === 'ok' && $result['refused'] === 1 && $result['imported'] === 1 && !preg_grep('/^UID STORE/', $commands()) && $entry($target, 51)['serverstate'] === 'rejected', 'Read-only server: refused at once, still retrieved: ' . json_encode($result));
$configure();
$mark(51, $target, true);
check($run($personal)['written'] === 1 && in_array(2, $serverSeen('personal'), true), 'Writable again');

// --- Identity: no change is written to another UIDVALIDITY or account ---
$target = $message($personal, $arrival);
$mark(51, $target, true);
imapControl(['op' => 'uidvalidity', 'mailbox' => 'personal', 'value' => 77]);
$serverBefore = $flags('personal');
$result = $run($personal);
check($result['cancelled'] === 1 && $stores() === [] && $flags('personal') === $serverBefore && $entry($target, 51)['serverstate'] === null, 'UIDVALIDITY changed: change cancelled, nothing written: ' . json_encode($result));
check($db->fetchOne('SELECT uidvalidity FROM mailmessage WHERE id = ?', [$target]) === '77' && $localSeen($personal, 51) === $serverSeen('personal'), 'Linked again; the server state applies');
$db->insert('permission', ['userid' => 51, 'clientid' => 1, 'mail' => json_encode(['mailbox' => ['view', 'add', 'edit']])]);
$target = $message($personal, 1);
$mark(51, $target, false);
$box = $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$personal]);
mailActor(51, 1);
imapControl(['op' => 'reset']);
$changed = fails(fn() => (new Mail_Service_Mailbox())->save($personal, 'personal', ['name' => $box['name'], 'address' => $box['address'], 'imaphost' => 'mail.test', 'imapport' => $ports['main'], 'imapsecurity' => 'tls',
	'imapuser' => $accounts['teamflags']['user'], 'password' => $accounts['teamflags']['password']], '127.0.0.1'));
check($changed === 'MAIL_SETUP_ACCOUNT_CHANGED' && $stores() === [] && $db->fetchOne('SELECT imapuser FROM mailbox WHERE id = ?', [$personal]) === $accounts['personal']['user'], 'Account change with pending changes refused: ' . $changed);
$db->update('mailbox', ['imapuser' => $accounts['teamflags']['user']], ['id = ?' => $personal]);
check($run($personal)['status'] === 'credential_missing' && $protocol()['log'] === [] && $entry($target, 51)['serverstate'] === 'pending', 'Changed account outside the setup: no connection, nothing written');
$db->update('mailbox', ['imapuser' => $accounts['personal']['user'], 'syncblocked' => 0], ['id = ?' => $personal]);
check($run($personal)['written'] === 1 && !in_array(1, $serverSeen('personal'), true), 'Original account: written');

// --- Owner inactive, mailbox paused, membership revoked, changes of others ---
$mark(51, $target, true);
$db->update('user', ['activated' => 0], ['id = ?' => 51]);
check($run($personal)['status'] === 'owner_inactive' && $protocol()['log'] === [] && $entry($target, 51)['serverstate'] === 'pending', 'Inactive owner: no connection, change kept');
$db->update('user', ['activated' => 1], ['id = ?' => 51]);
$db->update('mailbox', ['syncblocked' => 0, 'syncenabled' => 0], ['id = ?' => $personal]);
check($run($personal)['status'] === 'inactive' && $protocol()['log'] === [] && $entry($target, 51)['serverstate'] === 'pending', 'Paused: change kept');
$db->update('mailbox', ['syncenabled' => 1], ['id = ?' => $personal]);
$db->delete('mailboxuser', ['mailboxid = ?' => $personal, 'userid = ?' => 51]);
check(fails(fn() => $mark(51, $target, false)) === 'MAIL_NOT_FOUND/404', 'Without membership no read state change');
check($run($personal)['written'] === 0 && $stores() === [] && $entry($target, 51)['serverstate'] === null, 'Membership revoked: change cancelled');
$db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $personal, 'userid' => 51, 'created' => $now]);
$db->insert('mailmessageuser', ['clientid' => 1, 'mailmessageid' => $target, 'userid' => 52, 'seen' => 0, 'serverstate' => 'pending', 'serverrevision' => 1, 'modified' => $now]);
check($run($personal)['written'] === 0 && $stores() === [] && $entry($target, 52)['serverstate'] === null, 'Change of somebody other than the owner is never written');
check(fails(fn() => $mark(52, $target, false)) === 'MAIL_NOT_FOUND/404' && fails(fn() => $mark(53, $target, false, 2)) === 'MAIL_NOT_FOUND/404' && $entry($target, 53) === null, 'Non-member and other tenant cannot change it');

// --- Tenants: changes are written only by the run of their own tenant and mailbox ---
$add('tenantflags', 'Tenant flags 1');
$add('tenantflags', 'Tenant flags 2');
$tenant = $mailbox(2, 'tenantflags', ['type' => 'personal', 'owneruserid' => 53], [53]);
check($run($tenant, 2)['imported'] === 2, 'Tenant 2 personal mailbox imported');
$mark(53, $message($tenant, 1), true, 2);
check(fails(fn() => $mark(51, $message($tenant, 1), true)) === 'MAIL_NOT_FOUND/404', 'Tenant 1 cannot change a tenant 2 message');
$serverBefore = $flags('personal');
check($run($tenant, 1)['status'] === 'inactive' && $protocol()['log'] === [] && $run($personal)['written'] === 0, 'Other tenant run writes nothing');
$run($tenant, 2);
check($protocol()['stores'] === [['listener' => 'main', 'mailbox' => 'tenantflags', 'folder' => 'INBOX', 'mode' => '+FLAGS.SILENT', 'flags' => '(\\Seen)', 'uids' => [1]]] && $flags('personal') === $serverBefore, 'Written to its own account only');

// --- Concurrency and maintenance: nothing is written outside a regular, exclusive run ---
$mark(51, $target, false);
$other = Zend_Db::factory('Pdo_Mysql', $db->getConfig());
$other->fetchOne('SELECT GET_LOCK(?, 0)', [Mail_Service_Sync::lock(1, $personal)]);
check($run($personal)['status'] === 'busy' && $protocol()['log'] === [] && $entry($target, 51)['serverstate'] === 'pending', 'Mailbox locked by another run: nothing written');
$other->fetchOne('SELECT RELEASE_LOCK(?)', [Mail_Service_Sync::lock(1, $personal)]);
// Update maintenance of this installation (database mode), as prepared on the update page.
require_once $work . '/tools/updates/Database.php';
$store = new DEEC_UpdateDatabase($db);
$installation = bin2hex(random_bytes(16));
$store->initialize(['format' => 1, 'installation' => $installation, 'database' => (new DewawiMigrationInspector($db, $work . '/install/config/migrations'))->databaseIdentity($installation)]);
$store->write('maintenance', ['id' => bin2hex(random_bytes(16)), 'since' => time()]);
imapControl(['op' => 'reset']);
$process = proc_open(['php', $work . '/application/cli/mail-sync.php', '--mode=run'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $work, ['PATH' => getenv('PATH')]);
$text = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
check(proc_close($process) === 1 && str_contains($text, 'Maintenance unavailable') && $protocol()['log'] === [] && $entry($target, 51)['serverstate'] === 'pending', 'Update maintenance: the worker writes nothing');
$db->query('DROP TABLE ' . DEEC_UpdateDatabase::TABLE);
check($run($personal)['written'] === 1, 'Written after maintenance');

// --- Large mark-all: bounded batches ---
imapControl(['op' => 'generate', 'mailbox' => 'largeflags', 'count' => 1200, 'prefix' => 'Large flags']);
$large = $mailbox(1, 'largeflags', ['type' => 'personal', 'owneruserid' => 52], [52]);
for ($i = 0; $i < 20 && $run($large)['status'] !== 'ok'; $i++);
check((int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ?', [$large]) === 1200, 'Large mailbox imported');
check($inbox(52)->markAll($large, Mail_Model_Inbox::filter([]), $zone) === 1200, 'All 1,200 marked read at once');
$result = $run($large);
check($result['written'] === 1200 && array_map(static fn($store) => count($store[1]), $stores()) === [500, 500, 200] && count($serverSeen('largeflags')) === 1200, 'Written in bounded batches: ' . json_encode($result));
check((int)$db->fetchOne('SELECT COUNT(*) FROM mailmessageuser WHERE serverstate IS NOT NULL AND mailmessageid IN (SELECT id FROM mailmessage WHERE mailboxid = ?)', [$large]) === 0, 'Nothing left pending');

// --- Command allowlist and output ---
check($unsafe === [], 'Only allowed IMAP commands: ' . json_encode(array_values(array_unique($unsafe))));
$text = json_encode($results, JSON_UNESCAPED_UNICODE);
check(!array_filter($accounts, static fn($account) => str_contains($text, $account['password'])) && !str_contains($text, 'Synthetic body') && !str_contains($text, 'Personal flags'), 'Results contain no secrets or content');
$db->update('mailbox', ['syncenabled' => 0, 'deleted' => 1], ['id IN (?)' => [$personal, $shared, $tenant, $large]]);
echo "PASS: $checks read state synchronization, transition, conflict, identity, tenant and allowlist checks\n";
