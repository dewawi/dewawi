<?php

// IMAP synchronization, identity, coexistence with another client, credential reuse and worker checks.
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/imap_helpers.php';
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
$db = Mail_Model_Database::adapter();
$ports = $fixture['ports'];
$accounts = $fixture['accounts'];
$now = gmdate('Y-m-d H:i:s');
$sync = static fn(int $mailbox, array $limits = []) => (new Mail_Service_Sync($db, $limits))->run(1, $mailbox, microtime(true) + 60);
$row = static fn(int $mailbox) => $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$mailbox]);
$messages = static fn(int $mailbox) => $db->fetchAll('SELECT * FROM mailmessage WHERE mailboxid = ? ORDER BY id', [$mailbox]);
$add = static function (string $mailbox, string $raw, int $hour, array $flags = []): int {
	return imapControl(['op' => 'add', 'mailbox' => $mailbox, 'data' => $raw, 'flags' => $flags, 'internaldate' => sprintf('02-Dec-2026 %02d:%02d:00 +0000', intdiv($hour, 60), $hour % 60)])['uid'];
};
$mailbox = static function (array $values) use ($db, $now, $ports): int {
	$db->insert('mailbox', $values + ['clientid' => 1, 'name' => 'IMAP', 'address' => 'box-' . bin2hex(random_bytes(4)) . '@mail.test', 'created' => $now, 'type' => 'shared', 'imaphost' => 'mail.test', 'imapport' => $ports['main'],
		'imapsecurity' => 'tls', 'syncenabled' => 1]);
	return (int)$db->lastInsertId();
};
$protocol = static fn() => imapControl(['op' => 'state']);
// Every command the synchronization sent on an audited listener must be read-only.
$readOnly = static function () use ($protocol): bool {
	$state = $protocol();
	foreach ($state['log'] as $entry) {
		if ($entry['listener'] === 'thunderbird') continue;
		if (!preg_match('/^(CAPABILITY|AUTHENTICATE \[redacted\]|LOGIN \[redacted\]|EXAMINE "INBOX"|LIST "" "\*"|LSUB "" "\*"|UID SEARCH ALL|UID SEARCH DELETED|UID SEARCH UID [0-9]+:\*|UID FETCH [0-9,]+ \((UID|RFC822\.SIZE|FLAGS|INTERNALDATE|BODY\.PEEK\[\])( (UID|RFC822\.SIZE|FLAGS|INTERNALDATE|BODY\.PEEK\[\]))*\)|LOGOUT|NOOP)$/D', $entry['command'])) return false;
	}
	return $state['violations'] === [];
};

// --- Initial import: newest first, bounded, resumable ---
imapControl(['op' => 'reset']);
$shared = $mailbox(['name' => 'Shared IMAP', 'imapuser' => $accounts['shared']['user'], 'credentialsource' => 'imap']);
$own = static function (int $id, string $password) use ($db, $row): void {
	$db->update('mailbox', DEEC_Mail_Credentials::encrypt($db, 1, $id, $password), ['id = ?' => $id]);
	$db->update('mailbox', ['authfingerprint' => Mail_Service_Account::fingerprint($row($id), 'imap', Mail_Service_Account::own($row($id)))], ['id = ?' => $id]);
};
$own($shared, $accounts['shared']['password']);
for ($i = 1; $i <= 5; $i++) $add('shared', imapMessage("Sync $i", "Body $i searchable" . str_repeat(' text', $i)), 60 + $i, $i === 2 ? ['\\Seen'] : []);
imapControl(['op' => 'uidvalidity', 'mailbox' => 'shared', 'value' => 41]);
$flags = $protocol()['flags']['shared'];
$first = $sync($shared, ['messages' => 2]);
check($first['status'] === 'importing' && $first['imported'] === 2 && $first['pending'] === 3, 'First bounded run: ' . json_encode($first));
check(array_column($messages($shared), 'uid') === ['5', '4'], 'Newest messages first');
$state = $row($shared);
check($state['syncstatus'] === 'importing' && $state['nextattempt'] <= gmdate('Y-m-d H:i:s') && (int)$state['failures'] === 0 && $state['lastsuccess'] !== null, 'Initial import continues at the next worker run');
check($sync($shared, ['messages' => 2])['imported'] === 2 && ($done = $sync($shared, ['messages' => 2]))['status'] === 'ok' && $done['imported'] === 1 && $done['pending'] === 0, 'Resumed until complete');
$stored = $messages($shared);
check(count($stored) === 5 && abs(strtotime($row($shared)['nextattempt'] . ' UTC') - time() - Mail_Service_Sync::INTERVAL) < 5, 'All messages stored; next check after the one-minute interval');
$byUid = array_column($stored, null, 'uid');
check($byUid[2]['seenatimport'] === '1' && $byUid[3]['seenatimport'] === '0', 'Server \\Seen at import becomes the initial read state');
check($byUid[3]['receivedutc'] === '2026-12-02 01:03:00' && $byUid[3]['source'] === 'imap' && $byUid[3]['folder'] === 'INBOX' && $byUid[3]['uidvalidity'] === '41', 'INTERNALDATE is the received time');
check($byUid[3]['sourcekey'] === hash('sha256', "imap\0INBOX\0" . "41\0" . '3') && str_contains($byUid[3]['searchtext'], 'Body 3 searchable'), 'Source key and search text');
check((int)$db->fetchOne('SELECT COUNT(*) FROM mailmessagesource WHERE mailboxid = ?', [$shared]) === 5, 'IMAP locations recorded');
$folder = $db->fetchRow('SELECT * FROM mailfolder WHERE mailboxid = ?', [$shared]);
check($folder['uidvalidity'] === '41' && $folder['servercount'] === '5' && $folder['pendingcount'] === '0', 'Folder progress');
check($sync($shared)['imported'] === 0 && count($messages($shared)) === 5, 'Repeated run imports nothing twice');
check($protocol()['flags']['shared'] === $flags && $readOnly(), 'Server flags unchanged; only read-only commands sent');

// --- Another mail client (Thunderbird) on the same mailbox ---
$thunderbird = static function (array $actions) use ($fixture, $work): array {
	$process = proc_open(['python3', '-I', __DIR__ . '/thunderbird.py'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
	fwrite($pipes[0], json_encode(['port' => $fixture['ports']['thunderbird'], 'cafile' => $work . '/pki/ca.pem', 'user' => $fixture['accounts']['shared']['user'], 'password' => $fixture['accounts']['shared']['password'], 'actions' => $actions]));
	fclose($pipes[0]);
	$output = stream_get_contents($pipes[1]);
	proc_close($process);
	return json_decode($output, true) ?? [];
};
check($thunderbird([['read', 3], ['delete', 4]])['uids'] === [1, 2, 3, 5], 'Other client read and deleted messages');
check($protocol()['flags']['shared']['3'] === ['\\Seen'], 'Other client marked a message as read on the server');
$result = $sync($shared);
$stored = array_column($messages($shared), null, 'uid');
check($result['removed'] === 1 && $stored[4]['serverremoved'] !== null && $stored[3]['serverremoved'] === null && count($stored) === 5, 'Deleted on the server: kept and marked locally');
check($stored[3]['seenatimport'] === '0', 'Later server flag changes do not change the local read state');
check($readOnly(), 'Coexistence: synchronization stayed read-only');
check($add('shared', imapMessage('Sync 6'), 66) === 6 && $sync($shared)['imported'] === 1, 'New arrival imported');

// --- Identical copies are never merged by checksum ---
$copy = imapMessage('Identical copy');
$add('shared', $copy, 70);
$add('shared', $copy, 70);
check($sync($shared)['imported'] === 2 && (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND rawsha256 = ?', [$shared, hash('sha256', $copy)]) === 2, 'Two server copies stay two messages');

// --- UIDVALIDITY change: unique matches are linked, ambiguous ones are kept separately ---
$before = count($messages($shared));
imapControl(['op' => 'uidvalidity', 'mailbox' => 'shared', 'value' => 42]);
$result = $sync($shared);
check($result['linked'] === 5 && $result['ambiguous'] === 2 && $result['imported'] === 2 && $result['removed'] === 2 && $result['pending'] === 0, 'UIDVALIDITY change: ' . json_encode($result));
$all = $messages($shared);
check(count($all) === $before + 2, 'No message lost or merged');
$current = array_filter($all, static fn($m) => $m['uidvalidity'] === '42' && $m['serverremoved'] === null);
check(count($current) === 7 && count(array_unique(array_column($current, 'uid'))) === 7, 'Each server copy maps to exactly one local message');
check(count(array_filter($all, static fn($m) => $m['uidvalidity'] === '41' && $m['serverremoved'] !== null)) === 3, 'Unmatched earlier copies kept and marked');
check((int)$db->fetchOne('SELECT ambiguouscount FROM mailfolder WHERE mailboxid = ?', [$shared]) === 2, 'Ambiguous matches counted');
$linked = $db->fetchRow('SELECT * FROM mailmessage WHERE mailboxid = ? AND subject = ?', [$shared, 'Sync 3']);
check($linked['uidvalidity'] === '42' && $linked['sourcekey'] === hash('sha256', "imap\0INBOX\0" . "41\0" . '3') && (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessagesource WHERE mailmessageid = ?', [$linked['id']]) === 2, 'Linked message keeps its identity and gains the new location');
check($sync($shared)['imported'] === 0, 'Stable after UIDVALIDITY change');

// --- An imported .eml file and the same server copy are linked under the same rules ---
$eml = imapMessage('Imported first', 'Uploaded as file');
$imported = (new Mail_Service_Import($db, 1))->import(1, $shared, $eml);
$add('shared', $eml, 80);
$result = $sync($shared);
$file = $db->fetchRow('SELECT * FROM mailmessage WHERE id = ?', [$imported['id']]);
check($result['linked'] === 1 && $result['imported'] === 0 && $file['source'] === 'import' && $file['folder'] === 'INBOX' && $file['uidvalidity'] === '42', 'File import linked to its server copy');
$importedAgain = (new Mail_Service_Import($db, 1))->import(1, $shared, $eml);
check($importedAgain['id'] === $imported['id'] && !$importedAgain['created'], 'Re-import of the file still finds it');

// --- Linking needs a unique match on both sides, also across runs and budgets ---
$rec = $mailbox(['name' => 'Reconcile', 'imapuser' => $accounts['reconcile']['user'], 'credentialsource' => 'imap']);
$own($rec, $accounts['reconcile']['password']);
check(strlen($accounts['reconcile']['password']) === DEEC_Mail_Credentials::MAX_PASSWORD && strlen($row($rec)['credential']) <= 1024, 'Longest multibyte password encrypted within the column');
imapControl(['op' => 'uidvalidity', 'mailbox' => 'reconcile', 'value' => 500]);
// Same subject length: equal sizes, so pending server copies are compared by content.
[$unique, $twice, $two] = [imapMessage('Reconcile U'), imapMessage('Reconcile D'), imapMessage('Reconcile E')];
$add('reconcile', $unique, 200);
$add('reconcile', $twice, 201);
$add('reconcile', $two, 202);
$add('reconcile', $two, 202);
check($sync($rec)['imported'] === 4, 'Reconcile mailbox imported');
$old = static fn(string $raw) => array_map('intval', $db->fetchCol('SELECT id FROM mailmessage WHERE mailboxid = ? AND rawsha256 = ? AND uidvalidity = 500 ORDER BY id', [$rec, hash('sha256', $raw)]));
[$oldUnique, $oldTwice, $oldTwo] = [$old($unique)[0], $old($twice)[0], $old($two)];
foreach ([$oldUnique, $oldTwice] as $id) $db->insert('mailmessageuser', ['clientid' => 1, 'mailmessageid' => $id, 'userid' => 1, 'seen' => 1, 'modified' => gmdate('Y-m-d H:i:s')]);
$file = imapMessage('Reconcile F');
$fileId = (new Mail_Service_Import($db, 1))->import(1, $rec, $file)['id'];
// New UIDVALIDITY: one old copy and two identical new ones, two old and one new, a file and two server copies.
imapControl(['op' => 'uidvalidity', 'mailbox' => 'reconcile', 'value' => 501]);
imapControl(['op' => 'expunge', 'mailbox' => 'reconcile', 'uid' => 4]);
$add('reconcile', $twice, 201);
$add('reconcile', $file, 203);
$add('reconcile', $file, 204);
$total = ['imported' => 0, 'linked' => 0, 'ambiguous' => 0, 'removed' => 0];
for ($run = 0; $run < 5 && ($result = $sync($rec, ['messages' => 2]))['pending'] >= 0; $run++) {
	foreach ($total as $key => $value) $total[$key] += $result[$key];
	if ($result['pending'] === 0) break;
}
check($run === 2 && $total === ['imported' => 5, 'linked' => 1, 'ambiguous' => 5, 'removed' => 3], 'Bounded runs over a UIDVALIDITY change: ' . json_encode($total + ['runs' => $run + 1]));
$message = static fn(int $id) => $db->fetchRow('SELECT * FROM mailmessage WHERE id = ?', [$id]);
check($message($oldUnique)['uidvalidity'] === '501' && $message($oldUnique)['serverremoved'] === null && (int)$db->fetchOne('SELECT seen FROM mailmessageuser WHERE mailmessageid = ?', [$oldUnique]) === 1,
	'Unique copy linked despite server copies of the same size; read state kept');
check($message($oldTwice)['uidvalidity'] === '500' && $message($oldTwice)['serverremoved'] !== null && (int)$db->fetchOne('SELECT seen FROM mailmessageuser WHERE mailmessageid = ?', [$oldTwice]) === 1,
	'One old and two identical new copies: not linked, old copy kept and marked, read state kept');
check(array_map(static fn($id) => $message($id)['serverremoved'] !== null && $message($id)['uidvalidity'] === '500', $oldTwo) === [true, true], 'Two old and one new copy: both old copies kept and marked');
check($message($fileId)['source'] === 'import' && $message($fileId)['folder'] === null, 'File with two identical server copies stays unlinked');
$current = $db->fetchCol('SELECT uid FROM mailmessage WHERE mailboxid = ? AND uidvalidity = 501 AND serverremoved IS NULL ORDER BY uid', [$rec]);
check($current === ['1', '2', '3', '5', '6', '7'] && (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ?', [$rec]) === 10, 'Each server copy maps to exactly one local message; nothing deleted');
check(($again = $sync($rec))['imported'] === 0 && $again['linked'] === 0 && $again['removed'] === 0, 'Repeated run changes nothing');
check((int)$db->fetchOne('SELECT ambiguouscount FROM mailfolder WHERE mailboxid = ?', [$rec]) === 5, 'Ambiguous copies counted');
// Another change: the unique message is linked again, every copy with a twin stays separate.
imapControl(['op' => 'uidvalidity', 'mailbox' => 'reconcile', 'value' => 502]);
$result = $sync($rec);
check($result['linked'] === 1 && $result['ambiguous'] === 5 && $message($oldUnique)['uidvalidity'] === '502', 'Second change: ' . json_encode($result));
check($readOnly(), 'Reconciliation stayed read-only');

// --- Oversized and unreadable server copies are skipped once, without retry loops ---
file_put_contents($work . '/large.eml', imapMessage('Large', str_repeat("0123456789abcdef\r\n", 1200000)));
$large = imapControl(['op' => 'add', 'mailbox' => 'shared', 'path' => $work . '/large.eml'])['uid'];
$broken = $add('shared', "garbage without headers\r\n", 90);
imapControl(['op' => 'reset']);
$result = $sync($shared);
$log = array_column($protocol()['log'], 'command');
check($result['skipped'] === 2 && $result['imported'] === 0, 'Skipped: ' . json_encode($result));
check(!in_array("UID FETCH $large (UID BODY.PEEK[])", $log, true) && in_array("UID FETCH $broken (UID BODY.PEEK[])", $log, true), 'Oversized message never downloaded');
check($db->fetchPairs('SELECT uid, reason FROM mailskip ORDER BY uid') === [$large => 'too_large', $broken => 'invalid'], 'Skip reasons recorded');
imapControl(['op' => 'reset']);
check($sync($shared)['skipped'] === 0 && !preg_grep('/BODY\.PEEK/', array_column($protocol()['log'], 'command')), 'Skipped messages are not retried');
check((int)$db->fetchOne('SELECT skippedcount FROM mailfolder WHERE mailboxid = ?', [$shared]) === 2, 'Skipped count shown');
imapControl(['op' => 'expunge', 'mailbox' => 'shared', 'uid' => $large]);
$sync($shared);
check((int)$db->fetchOne('SELECT skippedcount FROM mailfolder WHERE mailboxid = ?', [$shared]) === 1, 'Skip entries of removed server copies are cleared');

// --- Incremental retrieval: only new server copies between complete comparisons ---
$inc = $mailbox(['name' => 'Incremental', 'imapuser' => $accounts['incremental']['user'], 'credentialsource' => 'imap']);
$own($inc, $accounts['incremental']['password']);
$folderOf = static fn(int $id) => $db->fetchRow('SELECT * FROM mailfolder WHERE mailboxid = ?', [$id]);
$commands = static fn() => array_values(array_map(static fn($entry) => $entry['command'], array_filter($protocol()['log'], static fn($entry) => $entry['listener'] === 'main')));
$searches = static fn() => array_values(preg_grep('/^UID SEARCH (?!DELETED$)/', $commands()));
$fetches = static fn() => array_values(preg_grep('/^UID FETCH /', $commands()));
$run = static function (int $id, array $limits = []) use ($sync): array { imapControl(['op' => 'reset']); return $sync($id, $limits); };
// Local copies of the current server UIDs: stored messages and skipped server copies.
$uids = static fn(int $id) => array_map('intval', $db->fetchCol('SELECT m.uid FROM mailmessage m JOIN mailfolder f ON f.mailboxid = m.mailboxid AND f.uidvalidity = m.uidvalidity WHERE m.mailboxid = ? AND m.serverremoved IS NULL'
	. ' UNION SELECT s.uid FROM mailskip s JOIN mailfolder f ON f.id = s.mailfolderid AND f.uidvalidity = s.uidvalidity WHERE f.mailboxid = ? ORDER BY uid', [$id, $id]));
$server = static fn(string $box) => $protocol()['uids'][$box];
for ($i = 1; $i <= 3; $i++) $add('incremental', imapMessage("Inc $i"), 300 + $i);
$result = $run($inc);
$state = $folderOf($inc);
check($result['imported'] === 3 && $searches() === ['UID SEARCH ALL'] && $state['uidnext'] === '4' && $state['servercount'] === '3' && $state['fullsync'] !== null, 'First run compares completely and records the state: ' . json_encode($state));
$fullsync = $state['fullsync'];
$result = $run($inc);
check($result['status'] === 'ok' && $result['imported'] + $result['removed'] === 0 && $searches() === ['UID SEARCH UID 4:*'] && $fetches() === [] && $folderOf($inc)['fullsync'] === $fullsync,
	'Nothing new: one search from the recorded UIDNEXT, nothing fetched: ' . json_encode($commands()));
$add('incremental', imapMessage('Inc 4'), 304);
$result = $run($inc);
check($result['imported'] === 1 && $searches() === ['UID SEARCH UID 4:*'] && $fetches() === ['UID FETCH 4 (UID RFC822.SIZE FLAGS INTERNALDATE)', 'UID FETCH 4 (UID BODY.PEEK[])'] && $folderOf($inc)['uidnext'] === '5',
	'One new message: only its UID is fetched: ' . json_encode($commands()));
foreach ([5, 6, 7] as $n) $add('incremental', imapMessage("Inc $n"), 300 + $n);
$result = $run($inc);
check($result['imported'] === 3 && $searches() === ['UID SEARCH UID 5:*'] && $db->fetchCol('SELECT uid FROM mailmessage WHERE mailboxid = ? ORDER BY id DESC LIMIT 3', [$inc]) === ['5', '6', '7'] && $folderOf($inc)['servercount'] === '7',
	'Several new messages at once, newest first');
// A copy that left is noticed by the message count, also when a new one arrives at the same time.
imapControl(['op' => 'expunge', 'mailbox' => 'incremental', 'uid' => 2]);
$result = $run($inc);
check($result['removed'] === 1 && $result['imported'] === 0 && $searches() === ['UID SEARCH UID 8:*', 'UID SEARCH ALL'] && !in_array(2, $uids($inc), true), 'Deleted on the server: complete comparison marks it');
imapControl(['op' => 'expunge', 'mailbox' => 'incremental', 'uid' => 3]);
$add('incremental', imapMessage('Inc 8'), 308);
$result = $run($inc);
check($result['removed'] === 1 && $result['imported'] === 1 && $searches() === ['UID SEARCH UID 8:*', 'UID SEARCH ALL'] && $uids($inc) === $server('incremental'), 'Deletion and arrival together: UIDNEXT alone would hide the deletion');
// Moved out of the INBOX and back: the same message gets a new UID and stays one local message with its read state.
$moved = $db->fetchRow('SELECT * FROM mailmessage WHERE mailboxid = ? AND uid = 5', [$inc]);
$db->insert('mailmessageuser', ['clientid' => 1, 'mailmessageid' => $moved['id'], 'userid' => 1, 'seen' => 1, 'modified' => gmdate('Y-m-d H:i:s')]);
$count = (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ?', [$inc]);
imapControl(['op' => 'expunge', 'mailbox' => 'incremental', 'uid' => 5]);
$add('incremental', imapMessage('Inc 5'), 305);
$result = $run($inc);
$after = $db->fetchRow('SELECT * FROM mailmessage WHERE id = ?', [$moved['id']]);
check($result['linked'] === 1 && $result['imported'] === 0 && $after['uid'] === '9' && $after['serverremoved'] === null && (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ?', [$inc]) === $count
	&& (int)$db->fetchOne('SELECT seen FROM mailmessageuser WHERE mailmessageid = ?', [$moved['id']]) === 1, 'Moved back: linked, not duplicated, read state kept: ' . json_encode($result));
// Budget exhausted: the rest continues with a complete comparison, then incrementally again.
for ($i = 10; $i <= 14; $i++) $add('incremental', imapMessage("Inc $i"), 300 + $i);
$result = $run($inc, ['messages' => 2]);
$state = $folderOf($inc);
check($result['status'] === 'importing' && $result['imported'] === 2 && $result['pending'] === 3 && $searches() === ['UID SEARCH UID 10:*'] && $state['uidnext'] === null && $state['pendingcount'] === '3', 'Partial run leaves no incremental state');
check(($result = $run($inc, ['messages' => 2]))['pending'] === 1 && $searches() === ['UID SEARCH ALL'] && ($result = $run($inc))['pending'] === 0 && $result['imported'] === 1 && $folderOf($inc)['uidnext'] === '15', 'Import completed by complete comparisons');
check($run($inc)['imported'] === 0 && $searches() === ['UID SEARCH UID 15:*'] && $uids($inc) === $server('incremental'), 'Incremental again after the import');
// A run that stopped before recording its state: the recorded UIDNEXT still covers every copy it may have missed.
$keep = static fn(array $folder) => array_intersect_key($folder, array_flip(['uidvalidity', 'uidnext', 'servercount', 'pendingcount', 'lastsync', 'fullsync']));
$saved = $keep($folderOf($inc));
for ($i = 15; $i <= 17; $i++) $add('incremental', imapMessage("Inc $i"), 300 + $i);
$run($inc, ['messages' => 1]);
$db->update('mailfolder', $saved, ['mailboxid = ?' => $inc]);
$result = $run($inc);
check($result['imported'] === 2 && $searches() === ['UID SEARCH UID 15:*'] && $uids($inc) === $server('incremental') && (int)$db->fetchOne('SELECT COUNT(DISTINCT rawsha256) FROM mailmessage WHERE mailboxid = ? AND uid >= 15', [$inc]) === 3, 'Interrupted run resumed without duplicates');
$saved = $keep($folderOf($inc));
for ($i = 18; $i <= 22; $i++) $add('incremental', imapMessage("Inc $i"), 300 + $i);
$run($inc, ['messages' => 3]);
$db->update('mailfolder', $saved, ['mailboxid = ?' => $inc]);
// Imported newest first: the two oldest new copies are missing locally while two old ones leave, so the count alone would match.
imapControl(['op' => 'expunge', 'mailbox' => 'incremental', 'uid' => 1]);
imapControl(['op' => 'expunge', 'mailbox' => 'incremental', 'uid' => 4]);
$result = $run($inc);
check($result['imported'] === 2 && $result['removed'] === 2 && $searches() === ['UID SEARCH UID 18:*', 'UID SEARCH ALL'] && $uids($inc) === $server('incremental'), 'Interrupted run with deletions: nothing missed: ' . json_encode($result));
// Skipped and identical new copies behave as in a complete comparison.
$broken = $add('incremental', "garbage without headers\r\n", 330);
$copy = imapMessage('Inc copy');
$add('incremental', $copy, 331);
$add('incremental', $copy, 331);
$skippedBefore = (int)$folderOf($inc)['skippedcount'];
$result = $run($inc);
check($result['skipped'] === 1 && $result['imported'] === 2 && $searches() === ['UID SEARCH UID 23:*'] && (int)$folderOf($inc)['skippedcount'] === $skippedBefore + 1
	&& (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND rawsha256 = ?', [$inc, hash('sha256', $copy)]) === 2, 'New skipped and identical copies: ' . json_encode($result));
check($run($inc)['skipped'] === 0 && $fetches() === [], 'Skipped copy not fetched again');
// Every doubt falls back to the complete comparison: UIDVALIDITY, missing or contradictory metadata, the periodic check, a request.
imapControl(['op' => 'uidvalidity', 'mailbox' => 'incremental', 'value' => 7]);
$count = (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ?', [$inc]);
$result = $run($inc);
check($searches() === ['UID SEARCH ALL'] && $result['imported'] === 2 && $result['ambiguous'] === 2 && $result['skipped'] === 1 && $result['linked'] === count($server('incremental')) - 3 && (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ?', [$inc]) === $count + 2
	&& $folderOf($inc)['uidvalidity'] === '7', 'UIDVALIDITY change: complete comparison, identical copies kept apart: ' . json_encode($result));
check($run($inc)['imported'] === 0 && $searches() === ['UID SEARCH UID ' . (count($server('incremental')) + 1) . ':*'], 'Incremental after the UIDVALIDITY change');
foreach (['no_uidnext' => true, 'uidnext_offset' => -3, 'exists_offset' => 1] as $flag => $value) {
	imapControl(['op' => 'configure', 'listener' => 'main', 'flags' => [$flag => $value]]);
	$add('incremental', imapMessage('Inc ' . $flag), 340);
	$result = $run($inc);
	check($result['imported'] === 1 && in_array('UID SEARCH ALL', $searches(), true) && $uids($inc) === $server('incremental'), 'Missing or contradictory metadata (' . $flag . '): complete comparison: ' . json_encode([$result, $searches()]));
	imapControl(['op' => 'configure', 'listener' => 'main', 'flags' => []]);
}
check($run($inc)['imported'] === 0 && preg_match('/^UID SEARCH UID [0-9]+:\*$/D', implode('|', $searches())), 'Incremental again with plausible metadata');
$db->update('mailfolder', ['fullsync' => gmdate('Y-m-d H:i:s', time() - Mail_Service_Sync::FULL_CHECK - 5)], ['mailboxid = ?' => $inc]);
check($run($inc)['status'] === 'ok' && $searches() === ['UID SEARCH ALL'] && strtotime($folderOf($inc)['fullsync'] . ' UTC') >= time() - 5, 'Periodic complete comparison');
$db->update('mailbox', ['syncrequested' => gmdate('Y-m-d H:i:s')], ['id = ?' => $inc]);
check($run($inc)['status'] === 'ok' && $searches() === ['UID SEARCH ALL'] && $row($inc)['syncrequested'] === null, 'Requested retrieval compares completely');
$db->update('mailbox', ['syncrequested' => gmdate('Y-m-d H:i:s', time() + 30)], ['id = ?' => $inc]);
check($run($inc)['status'] === 'ok' && $row($inc)['syncrequested'] !== null && (new Mail_Service_Sync($db))->due()[0]['id'] === $inc, 'A request made during a run is kept for the next run');
$db->update('mailbox', ['syncrequested' => null], ['id = ?' => $inc]);
// Mailboxes and tenants keep separate states: a new copy for one account reaches only its mailbox.
$tenantBox = $mailbox(['clientid' => 2, 'name' => 'Child IMAP', 'imapuser' => $accounts['tenant']['user'], 'credentialsource' => 'imap']);
$db->update('mailbox', DEEC_Mail_Credentials::encrypt($db, 2, $tenantBox, $accounts['tenant']['password']), ['id = ?' => $tenantBox]);
$db->update('mailbox', ['authfingerprint' => Mail_Service_Account::fingerprint($row($tenantBox), 'imap', Mail_Service_Account::own($row($tenantBox)))], ['id = ?' => $tenantBox]);
$add('tenant', imapMessage('Child 1'), 400);
$childRun = static fn() => (new Mail_Service_Sync($db))->run(2, $tenantBox, microtime(true) + 60);
check($childRun()['imported'] === 1 && $sync($tenantBox)['status'] === 'inactive', 'Child tenant mailbox only runs for its tenant');
$before = (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ?', [$inc]);
$add('tenant', imapMessage('Child 2'), 401);
$childResult = $childRun();
check($childResult['imported'] === 1 && $run($inc)['imported'] === 0 && (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ?', [$inc]) === $before
	&& $db->fetchCol('SELECT DISTINCT clientid FROM mailmessage WHERE mailboxid = ?', [$tenantBox]) === ['2'] && $folderOf($tenantBox)['uidnext'] === '3' && $folderOf($tenantBox)['clientid'] === '2', 'States and messages stay per mailbox and tenant');
// More than about 9,000 UIDs exceeded the former pattern of the SEARCH parser: the folder looked empty and stored
// copies were marked as removed. Thousands of UIDs are read completely, and imports of such mailboxes resume.
imapControl(['op' => 'generate', 'mailbox' => 'many', 'count' => 12000, 'prefix' => 'Many']);
$many = $mailbox(['name' => 'Many', 'imapuser' => $accounts['many']['user'], 'credentialsource' => 'imap']);
$own($many, $accounts['many']['password']);
$first = $run($many, ['messages' => 50]);
$second = $run($many, ['messages' => 50]);
check($first['imported'] === 50 && $first['pending'] === 11950 && $second['imported'] === 50 && $second['removed'] === 0 && $second['pending'] === 11900
	&& !$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND serverremoved IS NOT NULL', [$many]) && $uids($many) === range(11901, 12000), 'Mailbox with 12,000 messages: ' . json_encode([$first, $second]));
$db->update('mailbox', ['syncenabled' => 0], ['id = ?' => $many]);
check($readOnly(), 'Incremental retrieval stayed read-only');

// --- Errors: permanent ones wait for a person, transient ones back off ---
imapControl(['op' => 'configure', 'listener' => 'main', 'flags' => ['auth_fail' => true]]);
$result = $sync($shared);
$state = $row($shared);
check($result['status'] === 'auth' && $state['syncblocked'] === '1' && $state['syncstatus'] === 'auth', 'Rejected login blocks automatic retries');
check(!in_array($shared, array_column((new Mail_Service_Sync($db))->due(), 'id'), true) && $sync($shared)['status'] === 'inactive', 'Blocked mailbox is not retried');
imapControl(['op' => 'configure', 'listener' => 'main', 'flags' => []]);
$db->update('mailbox', ['syncblocked' => 0, 'imapport' => $ports['closed']], ['id = ?' => $shared]);
$own($shared, $accounts['shared']['password']);
$result = $sync($shared);
$state = $row($shared);
check($result['status'] === 'unreachable' && $state['syncblocked'] === '0' && (int)$state['failures'] === 2 && abs(strtotime($state['nextattempt'] . ' UTC') - time() - 600) < 30, 'Transient failure backs off: ' . json_encode($state['nextattempt']));
$db->update('mailbox', ['failures' => 9], ['id = ?' => $shared]);
$sync($shared);
check(abs(strtotime($row($shared)['nextattempt'] . ' UTC') - time() - 21600) < 30, 'Backoff is capped at six hours');
$db->update('mailbox', ['imapport' => $ports['main'], 'failures' => 0], ['id = ?' => $shared]);
$own($shared, $accounts['shared']['password']);
check($sync($shared)['status'] === 'ok' && (int)$row($shared)['failures'] === 0, 'Recovers after the server is reachable again');

// --- Stored key missing: no new key, credentials must be entered again ---
$keyFile = $work . DEEC_Mail_Credentials::FILE;
rename($keyFile, $keyFile . '.away');
check($sync($shared)['status'] === 'credential_missing' && $row($shared)['syncblocked'] === '1' && !is_file($keyFile), 'Missing key blocks without creating a new one');
rename($keyFile . '.away', $keyFile);
$db->update('mailbox', ['syncblocked' => 0], ['id = ?' => $shared]);

// A stored mailbox password is never sent to a changed endpoint.
$db->update('mailbox', ['imaphost' => 'attacker.test', 'imapport' => $ports['attacker']], ['id = ?' => $shared]);
imapControl(['op' => 'reset']);
check($sync($shared)['status'] === 'credential_missing' && $protocol()['log'] === [], 'Changed endpoint of a stored mailbox password needs the password again');
$db->update('mailbox', ['imaphost' => 'mail.test', 'imapport' => $ports['main'], 'syncblocked' => 0], ['id = ?' => $shared]);
check($sync($shared)['status'] === 'ok', 'Original endpoint works again');

// --- Concurrency: one run per mailbox ---
$other = Zend_Db::factory('Pdo_Mysql', $db->getConfig());
$other->fetchOne('SELECT GET_LOCK(?, 0)', ['dewawi-mail-sync-1-' . $shared]);
check($sync($shared)['status'] === 'busy', 'Parallel run of the same mailbox is refused');
$other->fetchOne('SELECT RELEASE_LOCK(?)', ['dewawi-mail-sync-1-' . $shared]);

// --- Reuse of a stored sending password ---
$marker = $fixture['marker'];
$markerSum = static fn(string $listener) => $protocol()['marker'][$listener];
$db->update('user', ['smtphost' => 'mail.test', 'smtpuser' => 'smtp-owner@mail.test'], ['id = ?' => 2]);
// As when the password is saved in the profile: encrypted for the server and account it was entered for.
$bindUser = static fn(string $password = '') => $db->update('user', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'user', $db->fetchRow('SELECT * FROM user WHERE id = 2'), $password === '' ? $marker : $password)], ['id = ?' => 2]);
$bindUser();
$personal = $mailbox(['name' => 'Personal', 'type' => 'personal', 'owneruserid' => 2, 'imapuser' => 'smtp-owner@mail.test', 'credentialsource' => 'user_smtp']);
$authorize = static function (int $id) use ($db, $row): void {
	$box = $row($id);
	$db->update('mailbox', ['authfingerprint' => Mail_Service_Account::fingerprint($box, $box['credentialsource'], Mail_Service_Account::smtp($db, $box, $box['credentialsource'])), 'syncblocked' => 0], ['id = ?' => $id]);
};
imapControl(['op' => 'reset']);
check($sync($personal)['status'] === 'authorization_required' && $markerSum('main') === 0, 'Without recorded authorization the sending password is never sent');
$authorize($personal);
$add('owner', imapMessage('Personal 1'), 100);
check($sync($personal)['status'] === 'ok' && $markerSum('main') === 1 && count($messages($personal)) === 1, 'Authorized reuse on the same host');
$bindUser('changed-' . $marker);
check(Mail_Service_Account::password($db, $row($personal)) === 'changed-' . $marker, 'Changed password of the same account is used without re-authorization');
$bindUser();
// Forged or changed targets: the attacker listener has a valid certificate and must never receive the marker.
$attempts = [
	'changed SMTP host' => ['user', ['smtphost' => 'attacker.test']],
	'changed SMTP account' => ['user', ['smtpuser' => 'smtp-shared@mail.test']],
	'changed IMAP endpoint' => ['mailbox', ['imaphost' => 'attacker.test', 'imapport' => $ports['attacker']]],
	'changed IMAP user' => ['mailbox', ['imapuser' => 'smtp-shared@mail.test']],
	'changed security' => ['mailbox', ['imapsecurity' => 'starttls', 'imapport' => $ports['starttls']]],
	'other owner' => ['mailbox', ['owneruserid' => 1]],
];
foreach ($attempts as $label => [$table, $values]) {
	$userBefore = $db->fetchRow('SELECT smtphost, smtpuser FROM user WHERE id = 2');
	$boxBefore = array_intersect_key($row($personal), $values);
	$table === 'user' ? $db->update('user', $values, ['id = ?' => 2]) : $db->update('mailbox', $values, ['id = ?' => $personal]);
	imapControl(['op' => 'reset']);
	check($sync($personal)['status'] === 'authorization_required' && array_sum($protocol()['marker']) === 0 && $protocol()['log'] === [], 'No connection and no password after ' . $label);
	check($row($personal)['syncblocked'] === '1' && $row($personal)['syncstatus'] === 'authorization_required', 'Confirmation required after ' . $label);
	$db->update('user', $userBefore, ['id = ?' => 2]);
	$db->update('mailbox', $boxBefore + ['syncblocked' => 0], ['id = ?' => $personal]);
}
// Review finding A: the sending host changed in the profile without entering the password again. Even an authorization
// recorded for exactly this state, as the earlier host comparison allowed, never sends the password to that host.
$db->update('user', ['smtphost' => 'attacker.test'], ['id = ?' => 2]);
$db->update('mailbox', ['imaphost' => 'attacker.test', 'imapport' => $ports['attacker']], ['id = ?' => $personal]);
$db->update('mailbox', ['authfingerprint' => Mail_Service_Account::fingerprint($row($personal), 'user_smtp', ['host' => 'attacker.test', 'user' => 'smtp-owner@mail.test']), 'syncblocked' => 0], ['id = ?' => $personal]);
imapControl(['op' => 'reset']);
check($sync($personal)['status'] === 'authorization_required' && array_sum($protocol()['marker']) === 0 && $protocol()['log'] === [], 'Changed sending host without the password: matching host names are no proof');
$db->update('user', ['smtphost' => 'mail.test'], ['id = ?' => 2]);
$db->update('mailbox', ['imaphost' => 'mail.test', 'imapport' => $ports['main'], 'syncblocked' => 0], ['id = ?' => $personal]);
// Even a fresh authorization cannot send the password to a host the rules do not allow.
$db->update('mailbox', ['imaphost' => 'attacker.test', 'imapport' => $ports['attacker']], ['id = ?' => $personal]);
$authorize($personal);
imapControl(['op' => 'reset']);
check($sync($personal)['status'] === 'authorization_required' && $markerSum('attacker') === 0, 'Untrusted host never receives the sending password');
// Operator mapping in configs/mail.ini allows a different IMAP host once the password was saved for the mapped sending host.
$db->update('user', ['smtphost' => 'smtp.provider.test'], ['id = ?' => 2]);
$bindUser();
$db->update('mailbox', ['imaphost' => 'imap.provider.test', 'imapport' => $ports['main']], ['id = ?' => $personal]);
$authorize($personal);
imapControl(['op' => 'reset']);
check($sync($personal)['status'] === 'ok' && $markerSum('main') === 1 && $markerSum('attacker') === 0, 'Operator-mapped host receives the password');
// Shared mailboxes may only reuse the tenant sending account, personal ones only the owner's.
check(Mail_Service_Account::smtp($db, ['type' => 'shared', 'owneruserid' => 2, 'clientid' => 1] + $row($personal), 'user_smtp') === null && Mail_Service_Account::smtp($db, $row($personal), 'client_smtp') === null, 'Sending account source bound to mailbox type');
// Inactive owner: no connection at all.
$db->update('user', ['activated' => 0], ['id = ?' => 2]);
imapControl(['op' => 'reset']);
check($sync($personal)['status'] === 'owner_inactive' && $protocol()['log'] === [] && $row($personal)['syncblocked'] === '1', 'Inactive owner stops retrieval');
$db->update('user', ['activated' => 1], ['id = ?' => 2]);
check($readOnly(), 'All personal mailbox runs stayed read-only');

// --- Search text backfill for messages stored before E1B ---
$db->query('UPDATE mailmessage SET searchtext = NULL WHERE mailboxid = ?', [$shared]);
check((new Mail_Service_Sync($db))->backfill(1000) > 0 && !$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE searchtext IS NULL'), 'Search text backfilled');
check(Mail_Service_Import::searchText(null, '<style>p{}</style><p>Hallo&nbsp;<b>Welt</b></p><script>x()</script>') === 'Hallo Welt', 'Visible HTML text only');
check(Mail_Service_Import::searchText('Body', null, '[{"name":"Jörg Empfänger","address":"joerg@example.test"}]', '[{"name":"","address":"cc@example.test"}]') === 'Jörg Empfänger joerg@example.test cc@example.test Body', 'Recipient and CC names and addresses are searchable without JSON field names');

// --- Worker CLI: one installation-wide cron entry with heartbeat ---
$cli = static function (string $mode) use ($work): array {
	$process = proc_open(['php', $work . '/application/cli/mail-sync.php', '--mode=' . $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $work, ['APPLICATION_ENV' => 'production', 'PATH' => getenv('PATH')]);
	$output = stream_get_contents($pipes[1]);
	$error = stream_get_contents($pipes[2]);
	$code = proc_close($process);
	return ['code' => $code, 'output' => $output, 'error' => $error, 'json' => json_decode($output, true)];
};
$db->query('DELETE FROM mailworker');
$status = $cli('status');
check($status['code'] === 0 && $status['json']['worker'] === 'missing', 'Worker status without heartbeat: ' . $status['output'] . $status['error']);
$db->update('mailbox', ['syncenabled' => 0], ['id <> ?' => 0]);
$cliBox = $mailbox(['name' => 'Worker', 'imaphost' => '127.0.0.1', 'imapuser' => $accounts['client']['user'], 'credentialsource' => 'imap']);
$own($cliBox, $accounts['client']['password']);
imapControl(['op' => 'reset']);
$run = $cli('run');
check($run['code'] === 0 && $run['json']['mailboxes'][0]['mailbox'] === $cliBox && $run['json']['mailboxes'][0]['status'] === 'ok' && $run['json']['mailboxes'][0]['imported'] === 3, 'Worker run: ' . $run['output'] . $run['error']);
check(!str_contains($run['output'] . $run['error'], $accounts['client']['password']) && !str_contains($run['output'], 'Synthetic IMAP'), 'Worker output has no secrets or content');
check($cli('status')['json']['worker'] === 'active' && $db->fetchOne('SELECT finished FROM mailworker') !== null, 'Heartbeat recorded');
check($cli('run')['json']['mailboxes'] === [] && $readOnly(), 'Nothing due right after a complete run');
$db->update('mailworker', ['started' => gmdate('Y-m-d H:i:s', time() - 1200)], ['id = ?' => 1]);
check($cli('status')['json']['worker'] === 'stale' && (new Mail_Model_Worker($db))->state() === 'stale', 'Missed runs are detected');
$other->fetchOne('SELECT GET_LOCK(?, 0)', ['dewawi-mail-worker']);
check($cli('run')['json']['status'] === 'busy', 'Overlapping worker start ends without work');
$other->fetchOne('SELECT RELEASE_LOCK(?)', ['dewawi-mail-worker']);
check($cli('bogus')['code'] === 1 && str_contains($cli('bogus')['error'], 'No internal details'), 'Invalid arguments rejected');
// Installed code before its database update (1.2.2-1.3.0/001 pending): the worker ends quietly and retrieves nothing.
$db->query('ALTER TABLE mailworker DROP COLUMN filecursor');
$beat = $db->fetchRow('SELECT * FROM mailworker');
$pending = $cli('run');
check($pending['code'] === 0 && $pending['json'] === ['mode' => 'run', 'status' => 'schema_pending'] && $pending['error'] === '' && $db->fetchRow('SELECT * FROM mailworker') === $beat,
	'Pending database update: no run, no heartbeat, no error: ' . $pending['output'] . $pending['error']);
$db->query('ALTER TABLE mailworker ADD COLUMN filecursor int(11) DEFAULT NULL');
// The same before 1.2.2-1.3.0/002: without either column for marks of another mail program the worker retrieves and
// marks nothing, so no mark is half done.
foreach (['mailmessage' => 'serverdeleted', 'mailfolder' => 'deletedsync'] as $table => $column) {
	$db->query("ALTER TABLE $table DROP COLUMN $column");
	$tables = $db->fetchAll('CHECKSUM TABLE mailmessage, mailfolder, mailworker');
	$pending = $cli('run');
	check($pending['code'] === 0 && $pending['json'] === ['mode' => 'run', 'status' => 'schema_pending'] && $pending['error'] === '' && $db->fetchAll('CHECKSUM TABLE mailmessage, mailfolder, mailworker') === $tables,
		"Pending database update without $table.$column: no run, nothing written, no error: " . $pending['output'] . $pending['error']);
	$db->query("ALTER TABLE $table ADD COLUMN $column datetime DEFAULT NULL");
}

// --- Worker scheduling: requests first, regular retrievals before imports, imports in slices within one start ---
$bulk = $mailbox(['name' => 'Bulk', 'imaphost' => '127.0.0.1', 'imapuser' => $accounts['bulk']['user'], 'credentialsource' => 'imap']);
$own($bulk, $accounts['bulk']['password']);
imapControl(['op' => 'generate', 'mailbox' => 'bulk', 'count' => 450, 'prefix' => 'Bulk']);
$add('client', imapMessage('Worker new'), 500);
$db->update('mailbox', ['nextattempt' => gmdate('Y-m-d H:i:s', time() - 120)], ['id = ?' => $bulk]);
$db->update('mailbox', ['nextattempt' => gmdate('Y-m-d H:i:s', time() - 5)], ['id = ?' => $cliBox]);
$due = (new Mail_Service_Sync($db))->due();
check(array_column($due, 'id') === [$cliBox, $bulk] && array_column($due, 'importing') === [false, true], 'Regular retrieval before a longer waiting import: ' . json_encode($due));
$db->update('mailbox', ['syncrequested' => gmdate('Y-m-d H:i:s')], ['id = ?' => $bulk]);
check(array_column((new Mail_Service_Sync($db))->due(), 'id') === [$bulk, $cliBox] && array_column((new Mail_Service_Sync($db))->due(5, [$bulk]), 'id') === [$cliBox], 'Requested retrieval first; excluded mailboxes are left out');
$db->update('mailbox', ['syncrequested' => null], ['id = ?' => $bulk]);
imapControl(['op' => 'reset']);
$run = $cli('run');
$steps = array_map(static fn($result) => [$result['mailbox'], $result['status'], $result['imported']], $run['json']['mailboxes'] ?? []);
check($run['code'] === 0 && $steps === [[$cliBox, 'ok', 1], [$bulk, 'importing', 200], [$bulk, 'importing', 200], [$bulk, 'ok', 50]], 'One worker start: regular retrieval first, then the import in slices: ' . json_encode($steps));
check((int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ?', [$bulk]) === 450 && $folderOf($bulk)['uidnext'] === '451' && $cli('run')['json']['mailboxes'] === [] && $readOnly(), 'Import complete; nothing due afterwards');
// A mailbox locked by an account change is skipped for the rest of the run instead of being retried in a loop.
$other->fetchOne('SELECT GET_LOCK(?, 0)', [Mail_Service_Sync::lock(1, $cliBox)]);
$db->update('mailbox', ['nextattempt' => null], ['id = ?' => $cliBox]);
$run = $cli('run');
check($run['code'] === 0 && array_map(static fn($result) => [$result['mailbox'], $result['status']], $run['json']['mailboxes']) === [[$cliBox, 'busy']], 'Locked mailbox skipped once: ' . $run['output']);
$other->fetchOne('SELECT RELEASE_LOCK(?)', [Mail_Service_Sync::lock(1, $cliBox)]);
check($cli('run')['json']['mailboxes'][0]['status'] === 'ok', 'Locked mailbox retrieved at the next start');
// The browser checks that follow expect a worker that stopped, as before these runs.
$db->update('mailworker', ['started' => gmdate('Y-m-d H:i:s', time() - 1200)], ['id = ?' => 1]);
echo "PASS: $checks IMAP synchronization, identity, coexistence, credential reuse and worker checks\n";
