<?php

// Shared processing of requests in shared mailboxes: new requests only for messages that arrive in the INBOX after a
// complete retrieval (no initial imports, archives, own messages, moved-in or copied messages, unclear identities), the
// state transitions and their atomic checks (take, explicit takeover, done, reopen, release, hand over), concurrent
// takeovers, outdated views, read and edit permissions, revoked and deactivated members, foreign tenants and folders,
// external moves, UIDVALIDITY changes, filters and counters, independent read states and no server change at all.
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/imap_helpers.php';

// Worker process of the concurrency check: takes one request at a common start time with the revision it saw.
if (($argv[1] ?? '') === 'race') {
	mailActor((int)$argv[3], 1);
	@time_sleep_until((float)$argv[4]);
	try { (new Mail_Model_Inbox())->work((int)$argv[2], 'take', (int)$argv[5]); echo 'ok'; } catch (RuntimeException $exception) { echo $exception->getCode(); }
	exit;
}

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
function fails(callable $run): string { try { $run(); return 'none'; } catch (Throwable $e) { return $e instanceof DomainException ? $e->getMessage() : $e->getMessage() . '/' . $e->getCode(); } }
$db = Mail_Model_Database::adapter();
$ports = $fixture['ports'];
$accounts = $fixture['accounts'];
$now = gmdate('Y-m-d H:i:s');
// 81, 82, 86 and 88 edit, 83 only reads, 84 belongs to tenant 2, 85 administrates tenant 1 without membership, 87 owns a
// personal mailbox.
foreach ([81 => [1, 0], 82 => [1, 0], 83 => [1, 0], 84 => [2, 0], 85 => [1, 1], 86 => [1, 0], 87 => [1, 0], 88 => [1, 0]] as $id => [$client, $admin]) {
	$db->insert('user', ['id' => $id, 'name' => 'Work user ' . $id, 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => 0]);
}
$mailbox = static function (int $client, string $account, array $values, array $members) use ($db, $now, $ports, $accounts): int {
	$db->insert('mailbox', $values + ['clientid' => $client, 'name' => ucfirst($account), 'address' => $account . '@mail.test', 'created' => $now, 'type' => 'shared',
		'imaphost' => 'mail.test', 'imapport' => $ports['main'], 'imapsecurity' => 'tls', 'imapuser' => $accounts[$account]['user'], 'credentialsource' => 'imap', 'syncenabled' => 1]);
	$id = (int)$db->lastInsertId();
	$db->update('mailbox', DEEC_Mail_Credentials::encrypt($db, $client, $id, $accounts[$account]['password']), ['id = ?' => $id]);
	$row = $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$id]);
	$db->update('mailbox', ['authfingerprint' => Mail_Service_Account::fingerprint($row, 'imap', Mail_Service_Account::own($row))], ['id = ?' => $id]);
	foreach ($members as $user => $canWork) $db->insert('mailboxuser', ['clientid' => $client, 'mailboxid' => $id, 'userid' => $user, 'canwork' => $canWork, 'created' => $now]);
	return $id;
};
$protocol = static fn() => imapControl(['op' => 'state']);
// Reading only: a shared mailbox never selects a folder for writing and never stores a flag.
$writes = [];
$run = static function (int $id, array $limits = []) use ($db, $protocol, &$writes): array {
	imapControl(['op' => 'reset']);
	// Further folders are due in every run here; the INBOX keeps its usual (incremental) retrieval.
	$db->update('mailfolder', ['nextattempt' => null], ['mailboxid = ?' => $id]);
	$result = (new Mail_Service_Sync($db, $limits))->run(1, $id, microtime(true) + 60);
	$state = $protocol();
	foreach ($state['log'] as $entry) {
		if ($entry['listener'] === 'main' && !preg_match('/^(CAPABILITY|AUTHENTICATE \[redacted\]|LOGIN \[redacted\]|EXAMINE "(?:[^"\\\\]|\\\\["\\\\])+"( \(CONDSTORE\))?|(LIST|LSUB) "" "\*"|UID SEARCH (ALL|UNSEEN|DELETED|UID [0-9]+:\*)'
			. '|UID FETCH [0-9,]+ \((UID|RFC822\.SIZE|FLAGS|INTERNALDATE|BODY\.PEEK\[\])( (UID|RFC822\.SIZE|FLAGS|INTERNALDATE|BODY\.PEEK\[\]))*\)|LOGOUT|NOOP)$/D', $entry['command'])) $writes[] = $entry['command'];
	}
	array_push($writes, ...array_column($state['violations'], 'command'), ...array_column(array_filter($state['stores'], static fn($store) => $store['listener'] === 'main'), 'folder'));
	return $result;
};
$recent = static fn(int $ago = 0) => gmdate('d-M-Y H:i:s +0000', time() - $ago);
$add = static fn(string $account, string $folder, string $subject, array $extra = []) => imapControl(['op' => 'add', 'mailbox' => $account, 'folder' => $folder, 'data' => imapMessage($subject)] + $extra)['uid'];
$list = static fn(string $account, array $items) => imapControl(['op' => 'folders', 'mailbox' => $account, 'delimiter' => '/', 'folders' => $items]);
$folderRow = static fn(int $box, string $name) => $db->fetchRow('SELECT * FROM mailfolder WHERE mailboxid = ? AND name = ?', [$box, $name]) ?: null;
$row = static fn(int $box, string $subject) => $db->fetchRow('SELECT id, folder, uid, uidvalidity, serverremoved, workstate, workuserid, workby, workchanged, workrevision FROM mailmessage WHERE mailboxid = ? AND subject = ? ORDER BY id DESC', [$box, $subject]) ?: null;
$id = static fn(int $box, string $subject) => (int)$row($box, $subject)['id'];
$state = static fn(int $box, string $subject) => $row($box, $subject)['workstate'];
$opened = static fn(int $box) => (int)$db->fetchOne("SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND workstate = 'open'", [$box]);
$inbox = static function (int $user, int $client = 1): Mail_Model_Inbox { mailActor($user, $client); return new Mail_Model_Inbox(); };
$service = static function (int $user, int $client = 1): Mail_Service_Mailbox { mailActor($user, $client, $user === 85 ? 1 : 0); return new Mail_Service_Mailbox(); };
$revision = static fn(int $message) => (int)$db->fetchOne('SELECT workrevision FROM mailmessage WHERE id = ?', [$message]);
$work = static fn(int $user, int $message, string $action, ?int $target = null, ?int $seen = null) => fails(fn() => $inbox($user)->work($message, $action, $seen ?? $revision($message), $target));
$counts = static function (int $user, int $box, string $name = 'INBOX') use ($inbox): ?array {
	$model = $inbox($user);
	$row = array_values(array_filter($model->folders($model->mailboxes())[$box] ?? [], static fn($folder) => $folder['name'] === $name))[0] ?? null;
	return $row ? [$row['open'], $row['mine']] : null;
};
$total = static function (int $user, int $box, array $filter, ?int $folder = null) use ($inbox): int { $model = $inbox($user); return $model->messages($box, 1, $filter, null, $folder ? $model->folder($folder) : null)['total']; };

// --- Initial retrieval: existing messages are no requests, whatever their arrival time ---
$list('work', [['name' => 'INBOX'], ['name' => 'Sent', 'attributes' => ['\\Sent']], ['name' => 'Archiv']]);
$add('work', 'INBOX', 'Bestand eins', ['internaldate' => $recent(60)]);
$add('work', 'INBOX', 'Bestand zwei', ['internaldate' => $recent(30)]);
$add('work', 'Archiv', 'Archiv alt', ['internaldate' => $recent(20)]);
$box = $mailbox(1, 'work', [], [81 => 1, 82 => 1, 83 => 0, 86 => 1, 88 => 1]);
$run($box);
$inboxFolder = $folderRow($box, 'INBOX');
check($state($box, 'Bestand eins') === null && $state($box, 'Bestand zwei') === null && (int)$inboxFolder['arrivaluid'] === 3 && $inboxFolder['arrivalsince'] !== null,
	'Initial import: no request, the arrival boundary starts after it: ' . json_encode($inboxFolder));
$archiv = (int)$folderRow($box, 'Archiv')['id'];
$service(85)->folder($box, $archiv, true);
$run($box);
check($state($box, 'Archiv alt') === null && $folderRow($box, 'Archiv')['arrivaluid'] !== null, 'Released folder retrieved without requests');

// --- New arrivals: only new messages of the INBOX from others ---
$add('work', 'INBOX', 'Neue Anfrage', ['internaldate' => $recent()]);
$add('work', 'INBOX', 'Alte verschobene Nachricht', ['internaldate' => '01-Dec-2026 10:00:00 +0000']);
imapControl(['op' => 'add', 'mailbox' => 'work', 'folder' => 'INBOX', 'internaldate' => $recent(), 'data' => "From: Team <WORK@mail.test>\r\nTo: kunde@mail.test\r\nSubject: Eigene Nachricht\r\nMessage-ID: <own@mail.test>\r\n\r\nText\r\n"]);
$add('work', 'INBOX', 'Archiv alt', ['internaldate' => $recent(20)]);
$add('work', 'INBOX', 'Leicht verspätet', ['internaldate' => $recent(1800)]);
$add('work', 'INBOX', 'Stark verspätet', ['internaldate' => $recent(10800)]);
$add('work', 'Archiv', 'Archiv neu', ['internaldate' => $recent()]);
$add('work', 'Sent', 'Gesendet neu', ['internaldate' => $recent()]);
$run($box);
check($state($box, 'Neue Anfrage') === 'open' && $state($box, 'Leicht verspätet') === 'open', 'New message of the shared INBOX is open, a server clock behind by minutes tolerated');
check($state($box, 'Alte verschobene Nachricht') === null && $state($box, 'Stark verspätet') === null, 'Messages older than the boundary (moved in by another client) are no requests');
check($state($box, 'Eigene Nachricht') === null && $row($box, 'Eigene Nachricht') !== null, 'Messages sent from the mailbox address itself are no requests');
check($state($box, 'Archiv alt') === null && count($db->fetchAll('SELECT id FROM mailmessage WHERE mailboxid = ? AND subject = ?', [$box, 'Archiv alt'])) === 2, 'A copy of a stored message (from another folder) is no new request');
check($state($box, 'Archiv neu') === null && $row($box, 'Gesendet neu') === null, 'Other folders never create requests');
$file = (new Mail_Service_Import($db, 81))->import(1, $box, imapMessage('Importierte Datei'), []);
check($db->fetchOne('SELECT workstate FROM mailmessage WHERE id = ?', [$file['id']]) === null, 'Imported files are no requests');

// --- Retrieval in several runs: pending arrivals stay new until the INBOX is complete ---
$boundary = (int)$folderRow($box, 'INBOX')['arrivaluid'];
foreach (range(1, 5) as $number) $add('work', 'INBOX', 'Schub ' . $number, ['internaldate' => $recent()]);
$run($box, ['messages' => 2]);
$partial = $folderRow($box, 'INBOX');
check((int)$partial['arrivaluid'] === $boundary && (int)$partial['pendingcount'] === 3 && $partial['uidnext'] === null, 'Boundary kept while copies are pending');
$run($box);
$schub = array_map(static fn($number) => $state($box, 'Schub ' . $number), range(1, 5));
check($schub === array_fill(0, 5, 'open') && (int)$folderRow($box, 'INBOX')['arrivaluid'] > $boundary, 'Every arrival of the interrupted retrieval is open: ' . json_encode($schub));

// --- Large initial import with current arrival times: no request at all, then new ones as usual ---
$list('workbig', [['name' => 'INBOX']]);
imapControl(['op' => 'generate', 'mailbox' => 'workbig', 'count' => 450, 'prefix' => 'Altbestand', 'internaldate' => $recent()]);
$big = $mailbox(1, 'workbig', [], [81 => 1]);
for ($i = 0; $i < 5 && ($folderRow($big, 'INBOX')['pendingcount'] ?? 1) !== '0'; $i++) $run($big);
check((int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ?', [$big]) === 450 && $opened($big) === 0, 'Initial import of 450 current messages over several runs: no request');
$add('workbig', 'INBOX', 'Erste neue Anfrage', ['internaldate' => $recent()]);
$run($big);
check($opened($big) === 1 && $state($big, 'Erste neue Anfrage') === 'open', 'Afterwards new messages are open');

// --- Personal mailboxes: no requests, no actions ---
$list('workpersonal', [['name' => 'INBOX']]);
$add('workpersonal', 'INBOX', 'Persönlich alt', ['internaldate' => $recent()]);
$personal = $mailbox(1, 'workpersonal', ['type' => 'personal', 'owneruserid' => 87], [87 => 0]);
$run($personal);
$add('workpersonal', 'INBOX', 'Persönlich neu', ['internaldate' => $recent()]);
$run($personal);
$own = $id($personal, 'Persönlich neu');
check($state($personal, 'Persönlich neu') === null && $folderRow($personal, 'INBOX')['arrivaluid'] !== null, 'Personal mailbox: no request');
check(!$inbox(87)->message($own)['canwork'] && $work(87, $own, 'take') === 'MAIL_DENIED/403' && $inbox(87)->editors($inbox(87)->message($own)) === [] && $total(87, $personal, ['work' => 'open']) === 0,
	'Personal mailbox: no actions, filters empty');

// --- Retrieved late: a new UID whose server arrival time lies far before the boundary and before the whole stock ---
// It stays without a state (no request), is found first under "without a processing state" and can be taken manually.
$db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $big, 'userid' => 82, 'canwork' => 1, 'created' => $now]);
$db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $big, 'userid' => 87, 'canwork' => 0, 'created' => $now]);
$add('workbig', 'INBOX', 'Spät abgerufen', ['internaldate' => '20-Nov-2026 10:00:00 +0000']);
$add('workbig', 'INBOX', 'Regulär neu', ['internaldate' => $recent()]);
imapControl(['op' => 'expunge', 'mailbox' => 'workbig', 'uid' => 1]);
$run($big);
$lateId = $id($big, 'Spät abgerufen');
$none = Mail_Model_Inbox::filter(['work' => 'none']);
$removed = (int)$db->fetchOne('SELECT id FROM mailmessage WHERE mailboxid = ? AND serverremoved IS NOT NULL', [$big]);
check($state($big, 'Spät abgerufen') === null && $state($big, 'Regulär neu') === 'open' && $removed > 0, 'Late retrieval stays without a state, a regular arrival is open');
$first = $inbox(81)->messages($big, 1, $none);
check($first['rows'][0]['id'] === (string)$lateId && $first['total'] === 450 && $first['pages'] === 9 && count($first['rows']) === Mail_Model_Inbox::PAGE_SIZE
	&& array_column($first['rows'], 'id') === array_map('strval', array_slice($db->fetchCol("SELECT id FROM mailmessage WHERE mailboxid = ? AND workstate IS NULL AND serverremoved IS NULL ORDER BY id DESC", [$big]), 0, Mail_Model_Inbox::PAGE_SIZE)),
	'Filter without a state: latest stored first, one page of 50 among 450: ' . json_encode([$first['total'], $first['rows'][0]['subject']]));
$all = $inbox(81)->messages($big, 1, []);
check(!in_array((string)$lateId, array_column($all['rows'], 'id'), true) && in_array('Spät abgerufen', array_column($inbox(81)->messages($big, $all['pages'], [])['rows'], 'subject'), true),
	'The usual list keeps the server arrival order: the late message is on the last page');
$open = array_column($inbox(81)->messages($big, 1, ['work' => 'open'])['rows'], 'subject');
sort($open);
check($open === ['Erste neue Anfrage', 'Regulär neu'] && !in_array('Regulär neu', array_column($first['rows'], 'subject'), true), 'Open stays separate from messages without a state');
check($inbox(81)->messages($big, 1, ['removed' => '1'] + $none)['total'] === 451 && !in_array((string)$removed, array_column($inbox(81)->messages($big, 9, $none)['rows'], 'id'), true),
	'Messages removed from the server only with the removed filter');
check($inbox(81)->messages($big, 1, ['q' => 'abgerufen'] + $none)['total'] === 1 && $inbox(81)->messages($big, 1, ['to' => '2026-11-20'] + $none)['total'] === 1
	&& $inbox(81)->messages($big, 1, ['from' => '2026-11-21'] + $none)['total'] === 449 && $inbox(81)->messages($big, 1, ['q' => 'nichtvorhanden'] + $none)['total'] === 0,
	'Search and the date filters (server arrival) combine, an empty hit list stays empty');
// Overall view of a reader with a personal mailbox: only shared mailboxes, never the personal one.
$overall = $inbox(87)->messages(null, 1, $none);
check($overall['total'] === 450 && $overall['rows'][0]['id'] === (string)$lateId && !in_array('personal', array_column($overall['rows'], 'mailboxtype'), true) && $total(87, $personal, $none) === 0,
	'All inboxes: shared mailboxes only, personal messages excluded');
check($work(87, $lateId, 'take') === 'MAIL_DENIED/403' && $state($big, 'Spät abgerufen') === null, 'Readers may filter, but not take over');
check(fails(fn() => $inbox(83)->messages($big, 1, $none)) === 'MAIL_NOT_FOUND/404' && $inbox(83)->messages(null, 1, $none)['total'] === (int)$db->fetchOne(
	"SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND workstate IS NULL AND serverremoved IS NULL AND (folder = 'INBOX' OR folder IS NULL)", [$box])
	&& fails(fn() => $inbox(85)->messages($big, 1, $none)) === 'MAIL_NOT_FOUND/404' && fails(fn() => $inbox(84, 2)->messages($big, 1, $none)) === 'MAIL_NOT_FOUND/404'
	&& $inbox(84, 2)->messages(null, 1, $none)['total'] === 0, 'Without membership or in another tenant nothing is found');
// Marking the hits as read: only the own read state of matching messages; no personal message, no other user, no state, no server write.
$inbox(81)->mark($lateId, false);
$snapshot = static fn() => [$db->fetchAll('SELECT mailmessageid, seen, serverstate FROM mailmessageuser WHERE userid <> 87 ORDER BY mailmessageid, userid'),
	$db->fetchAll('SELECT id, workstate, workrevision FROM mailmessage ORDER BY id'), (int)$db->fetchOne("SELECT COUNT(*) FROM mailmessageuser WHERE serverstate IS NOT NULL")];
$before = $snapshot();
$marked = $inbox(87)->markAll(null, $none, new DateTimeZone('UTC'));
$seen87 = $db->fetchCol('SELECT mailmessageid FROM mailmessageuser WHERE userid = 87 AND seen = 1 ORDER BY mailmessageid');
check($marked === 450 && $seen87 === $db->fetchCol("SELECT id FROM mailmessage WHERE mailboxid = ? AND workstate IS NULL AND serverremoved IS NULL ORDER BY id", [$big]) && $snapshot() === $before
	&& $total(87, $personal, ['unread' => '1']) === 2 && $total(87, $big, ['unread' => '1', 'work' => 'open']) === 2,
	'Marked as read: only own read states of matching shared messages: ' . json_encode([$marked, count($seen87)]));
check($inbox(87)->markAll(null, $none, new DateTimeZone('UTC')) === 0, 'Nothing left to mark');
// Taken over: leaves the selection, appears in the own processing; an outdated view of a colleague conflicts.
check($work(81, $lateId, 'take') === 'none' && $work(82, $lateId, 'take', null, 0) === 'MAIL_WORK_CONFLICT/409' && $row($big, 'Spät abgerufen')['workuserid'] === '81', 'Late message taken over manually');
$after = $inbox(81)->messages($big, 1, $none);
check($after['total'] === 449 && !in_array((string)$lateId, array_column($after['rows'], 'id'), true) && array_column($inbox(81)->messages($big, 1, ['work' => 'mine'])['rows'], 'id') === [(string)$lateId],
	'After the takeover: gone from the selection, listed in the own processing');

// --- Permissions: readers, foreign tenants, administrators without membership, tenant switching ---
$request = $id($box, 'Neue Anfrage');
$reader = $inbox(83)->message($request);
check($reader['workstate'] === 'open' && !$reader['canwork'] && $inbox(83)->editors($reader) === [], 'Reader sees the state without actions');
foreach (['take', 'done', 'release', 'reopen'] as $action) check($work(83, $request, $action) === 'MAIL_DENIED/403', 'Reader cannot ' . $action);
check($work(83, $request, 'assign', 83) === 'MAIL_DENIED/403' && $work(85, $request, 'take') === 'MAIL_NOT_FOUND/404' && fails(fn() => $inbox(84, 2)->work($request, 'take', 0)) === 'MAIL_NOT_FOUND/404',
	'Assigning to oneself as reader, administrator without membership and other tenants refused');
Zend_Registry::set('User', ['id' => 84, 'name' => 'Switched', 'clientid' => 2, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
Zend_Registry::set('Client', ['id' => 1, 'parentid' => 0, 'modules' => []]);
check(fails(fn() => new Mail_Model_Inbox()) === 'MAIL_DENIED/403', 'Tenant switching gives no mail access');
// A membership row of a user of another tenant (manipulated) gives no edit permission either.
$db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => 84, 'canwork' => 1, 'created' => $now]);
check($work(82, $request, 'assign', 84) === 'MAIL_WORK_CONFLICT/409', 'No handover to a user of another tenant');
$db->delete('mailboxuser', ['mailboxid = ?' => $box, 'userid = ?' => 84]);
$invalid = [$work(81, $request, 'close'), $work(81, $request, 'take', 82), fails(fn() => $inbox(81)->work($request, 'assign', $revision($request), 0)), $work(81, 999999, 'take'), $state($box, 'Neue Anfrage')];
check($invalid === ['MAIL_NOT_FOUND/404', 'MAIL_NOT_FOUND/404', 'MAIL_WORK_CONFLICT/409', 'MAIL_NOT_FOUND/404', 'open'], 'Invalid actions, targets and messages change nothing: ' . json_encode($invalid));

// --- Reading never takes over or finishes ---
$inbox(81)->message($request);
$inbox(81)->mark($request, true);
$inbox(82)->markAll($box, [], new DateTimeZone('UTC'));
check($row($box, 'Neue Anfrage')['workstate'] === 'open' && $row($box, 'Neue Anfrage')['workrevision'] === '0', 'Reading and marking as read leave the request open');

// --- Transitions ---
check($work(81, $request, 'take') === 'none', 'Take');
$taken = $row($box, 'Neue Anfrage');
check($taken['workstate'] === 'progress' && $taken['workuserid'] === '81' && $taken['workby'] === '81' && $taken['workchanged'] !== null && $taken['workrevision'] === '1', 'Responsible employee and change recorded: ' . json_encode($taken));
check($work(82, $request, 'take', null, 0) === 'MAIL_WORK_CONFLICT/409' && $row($box, 'Neue Anfrage')['workuserid'] === '81', 'Outdated view cannot take over');
check($work(82, $request, 'done') === 'MAIL_WORK_CONFLICT/409' && $work(82, $request, 'release') === 'MAIL_WORK_CONFLICT/409' && $work(82, $request, 'assign', 86) === 'MAIL_WORK_CONFLICT/409',
	'A colleague cannot finish, release or hand over an active request without taking it over');
check($work(81, $request, 'take') === 'MAIL_WORK_CONFLICT/409' && $work(81, $request, 'reopen') === 'MAIL_WORK_CONFLICT/409', 'Taking an own request again or reopening an active one is no change');
check($work(82, $request, 'take') === 'none' && $row($box, 'Neue Anfrage')['workuserid'] === '82', 'Explicit takeover by a colleague');
check($work(81, $request, 'done', null, 1) === 'MAIL_WORK_CONFLICT/409' && $row($box, 'Neue Anfrage')['workstate'] === 'progress', 'Outdated view of the former employee cannot finish');
check($work(82, $request, 'assign', 83) === 'MAIL_WORK_CONFLICT/409' && $work(82, $request, 'assign', 85) === 'MAIL_WORK_CONFLICT/409' && $work(82, $request, 'assign', 4242) === 'MAIL_WORK_CONFLICT/409'
	&& $work(82, $request, 'assign', 82) === 'MAIL_WORK_CONFLICT/409', 'Handover only to another active editor of this mailbox');
check($work(82, $request, 'assign', 81) === 'none' && $row($box, 'Neue Anfrage')['workuserid'] === '81' && $row($box, 'Neue Anfrage')['workby'] === '82', 'Handover to another editor');
check($work(81, $request, 'release') === 'none' && $row($box, 'Neue Anfrage')['workstate'] === 'open' && $row($box, 'Neue Anfrage')['workuserid'] === null, 'Release: open again without anybody responsible');
check($work(81, $request, 'release') === 'MAIL_WORK_CONFLICT/409', 'An open request cannot be released');
check($work(82, $request, 'done') === 'none' && $row($box, 'Neue Anfrage')['workstate'] === 'done' && $row($box, 'Neue Anfrage')['workuserid'] === '82', 'An open request is finished directly');
check($work(81, $request, 'done') === 'MAIL_WORK_CONFLICT/409' && $work(81, $request, 'take') === 'MAIL_WORK_CONFLICT/409' && $work(81, $request, 'assign', 82) === 'MAIL_WORK_CONFLICT/409', 'A done request must be reopened first');
check($work(81, $request, 'reopen') === 'none' && $row($box, 'Neue Anfrage')['workstate'] === 'open' && $row($box, 'Neue Anfrage')['workuserid'] === null && $row($box, 'Neue Anfrage')['workrevision'] === '6', 'Reopen');
$historical = $id($box, 'Bestand eins');
check($work(82, $historical, 'take') === 'none' && $state($box, 'Bestand eins') === 'progress', 'Messages without a state (before the upgrade) can be taken manually');
check($work(81, $id($box, 'Archiv neu'), 'done') === 'none' && $state($box, 'Archiv neu') === 'done', 'Messages of released folders can be finished');

// --- Concurrent takeover: exactly one of several simultaneous attempts wins per request ---
$races = [];
foreach (range(1, 5) as $number) {
	$message = $id($box, 'Schub ' . $number);
	$start = microtime(true) + 3;
	$processes = [];
	foreach ([81, 82, 86, 81] as $user) {
		$process = proc_open([PHP_BINARY, __FILE__, 'race', (string)$message, (string)$user, sprintf('%.6F', $start), '0'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
		$processes[] = [$process, $pipes];
	}
	$results = [];
	foreach ($processes as [$process, $pipes]) { $results[] = trim(stream_get_contents($pipes[1])); stream_get_contents($pipes[2]); proc_close($process); }
	check(microtime(true) > $start, 'Attempts started together');
	sort($results);
	$races[] = $results;
	$after = $row($box, 'Schub ' . $number);
	check($results === ['409', '409', '409', 'ok'] && $after['workstate'] === 'progress' && $after['workrevision'] === '1', 'One winner: ' . json_encode($results) . ' ' . json_encode($after));
}

// --- Filters, counters and search ---
// Requests now: Schub 1-5 in progress (various), Leicht verspätet open, Neue Anfrage open, Bestand eins progress (82), Archiv neu done.
$mine81 = (int)$db->fetchOne("SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND workstate = 'progress' AND workuserid = 81 AND folder = 'INBOX'", [$box]);
check($counts(81, $box) === [2, $mine81] && $counts(83, $box) === [2, 0] && $counts(81, $box, 'Archiv') === [0, 0], 'Counters per folder: ' . json_encode([$counts(81, $box), $mine81]));
check($total(81, $box, ['work' => 'open']) === 2 && $total(81, $box, ['work' => 'mine']) === $mine81 && $total(82, $box, ['work' => 'mine']) === 6 - $mine81 - (int)$db->fetchOne("SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND workuserid = 86 AND workstate = 'progress'", [$box])
	&& $total(81, $box, ['work' => 'done']) === 0 && $total(81, $box, ['work' => 'done'], $archiv) === 1, 'Filters per state and folder');
check($total(81, $box, ['work' => 'open', 'q' => 'Anfrage']) === 1 && $total(81, $box, ['work' => 'open', 'q' => 'Schub']) === 0 && $total(81, $box, ['work' => 'open', 'unread' => '1']) === 1, 'Filters combine with search and unread');
check(Mail_Model_Inbox::filter(['work' => 'bogus'])['work'] === '' && Mail_Model_Inbox::filter(['work' => ['open']])['work'] === '' && Mail_Model_Inbox::filter(['work' => 'mine'])['work'] === 'mine', 'Unknown filter values ignored');
$rows = $inbox(81)->messages($box, 1, ['work' => 'open'])['rows'];
check(array_column($rows, 'workstate') === ['open', 'open'] && $rows[0]['mailboxtype'] === 'shared', 'List rows carry the state');
$listed = array_column($inbox(81)->messages($box, 1, [])['rows'], null, 'subject');
check($listed['Bestand eins']['workname'] === 'Work user 82' && $listed['Bestand eins']['workavailable'] === '1', 'List rows carry the employee responsible');
check($inbox(83)->markAll($box, ['work' => 'open'], new DateTimeZone('UTC')) === 2 && $total(83, $box, ['unread' => '1', 'work' => 'open']) === 0 && $total(83, $box, ['unread' => '1']) > 0,
	'Marking all as read follows the request filter');
check($total(81, $box, ['work' => 'open', 'unread' => '1']) === 1 && $db->fetchOne("SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND workstate = 'open'", [$box]) === '2', 'Read states stay individual and change no request');

// --- Removed from the server: still to be done ---
$late = $row($box, 'Leicht verspätet');
imapControl(['op' => 'expunge', 'mailbox' => 'work', 'uid' => (int)$late['uid']]);
$run($box);
check($row($box, 'Leicht verspätet')['serverremoved'] !== null && $state($box, 'Leicht verspätet') === 'open' && $counts(81, $box)[0] === 2 && $total(81, $box, ['work' => 'open']) === 2
	&& !in_array('Leicht verspätet', array_column($inbox(81)->messages($box, 1, [])['rows'], 'subject'), true), 'A removed open request stays open and listed among requests, not in the folder');
check($work(81, (int)$late['id'], 'done') === 'none', 'And can be finished');

// --- External moves: proven moves keep state and employee; withdrawn releases hide both ---
$movedRow = $row($box, 'Schub 1');
$movedUid = imapControl(['op' => 'move', 'mailbox' => 'work', 'from' => 'INBOX', 'to' => 'Archiv', 'uid' => (int)$movedRow['uid']])['uid'];
$run($box);
$moved = $row($box, 'Schub 1');
check($moved['id'] === $movedRow['id'] && $moved['folder'] === 'Archiv' && (int)$moved['uid'] === $movedUid && $moved['workstate'] === 'progress' && $moved['workuserid'] === $movedRow['workuserid'] && $moved['serverremoved'] === null,
	'Proven move keeps state and employee: ' . json_encode($moved));
check($counts(81, $box, 'Archiv')[0] === 0 && $total((int)$moved['workuserid'], $box, ['work' => 'mine'], $archiv) === 1, 'Counted in the new folder');
$archivNone = $total(81, $box, ['work' => 'none'], $archiv);
check($archivNone > 0 && $archivNone === (int)$db->fetchOne("SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND folder = 'Archiv' AND workstate IS NULL AND serverremoved IS NULL", [$box]), 'Released folder: messages without a state are found');
$service(85)->folder($box, $archiv, false);
check(fails(fn() => $inbox(81)->folder($archiv)) === 'MAIL_NOT_FOUND/404', 'Withdrawn folder: its messages are no longer found');
$holder = (int)$moved['workuserid'];
$model = $inbox($holder);
$visibleMine = array_sum(array_map(static fn($folder) => $folder['mine'], $model->folders($model->mailboxes())[$box]));
check(fails(fn() => $inbox(81)->message((int)$moved['id'])) === 'MAIL_NOT_FOUND/404' && $work($holder, (int)$moved['id'], 'done') === 'MAIL_NOT_FOUND/404' && $counts(81, $box, 'Archiv') === null
	&& $visibleMine === (int)$db->fetchOne("SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND workstate = 'progress' AND workuserid = ?", [$box, $holder]) - 1, 'Withdrawn release hides the request and its counts');
$service(85)->folder($box, $archiv, true);
// Two identical copies moved into the INBOX: the identity is unclear, nothing is transferred and nothing becomes open.
$twin = imapMessage('Zwilling');
$twinDate = $recent();
foreach ([1, 2] as $copy) imapControl(['op' => 'add', 'mailbox' => 'work', 'folder' => 'Archiv', 'internaldate' => $twinDate, 'data' => $twin]);
$run($box);
$twins = $db->fetchAll('SELECT id, uid FROM mailmessage WHERE mailboxid = ? AND subject = ? ORDER BY id', [$box, 'Zwilling']);
foreach ($twins as $copy) $db->update('mailmessage', ['workstate' => 'progress', 'workuserid' => 86], ['id = ?' => $copy['id']]);
foreach ($twins as $copy) imapControl(['op' => 'move', 'mailbox' => 'work', 'from' => 'Archiv', 'to' => 'INBOX', 'uid' => (int)$copy['uid']]);
$run($box);
$copies = $db->fetchAll('SELECT folder, serverremoved IS NULL AS present, workstate, workuserid FROM mailmessage WHERE mailboxid = ? AND subject = ? ORDER BY id', [$box, 'Zwilling']);
check(array_map(static fn($copy) => [$copy['folder'], (int)$copy['present'], $copy['workstate']], $copies) === [['Archiv', 0, 'progress'], ['Archiv', 0, 'progress'], ['INBOX', 1, null], ['INBOX', 1, null]],
	'Ambiguous copies: nothing transferred, no new request, the old state kept with its history: ' . json_encode($copies));

// --- UIDVALIDITY change: relinked messages keep their state, nothing becomes a new request ---
$before = $db->fetchPairs("SELECT id, CONCAT(COALESCE(workstate, '-'), ':', COALESCE(workuserid, '-')) FROM mailmessage WHERE mailboxid = ? AND folder = 'INBOX' AND serverremoved IS NULL ORDER BY id", [$box]);
$openBefore = $opened($box);
imapControl(['op' => 'uidvalidity', 'mailbox' => 'work', 'value' => 4711]);
$run($box);
$after = $db->fetchPairs("SELECT id, CONCAT(COALESCE(workstate, '-'), ':', COALESCE(workuserid, '-')) FROM mailmessage WHERE mailboxid = ? AND folder = 'INBOX' AND serverremoved IS NULL AND uidvalidity = 4711 ORDER BY id", [$box]);
$relinked = array_intersect_key($after, $before);
check($opened($box) === $openBefore && $relinked === array_intersect_key($before, $after) && count($relinked) >= count($before) - 2 && (int)$folderRow($box, 'INBOX')['uidvalidity'] === 4711,
	'New UIDVALIDITY: state kept where linked, no new requests: ' . json_encode([count($before), count($after), count($relinked)]));
$add('work', 'INBOX', 'Nach UIDVALIDITY', ['internaldate' => $recent()]);
$run($box);
check($state($box, 'Nach UIDVALIDITY') === 'open', 'New requests again after the complete retrieval of the new UIDVALIDITY');

// --- Deactivated, revoked and removed employees: requests stay workable for the others ---
$held = $id($box, 'Nach UIDVALIDITY');
check($work(86, $held, 'take') === 'none', 'Employee 86 takes a request');
$db->update('user', ['activated' => 0], ['id = ?' => 86]);
$shown = array_column($inbox(81)->messages($box, 1, [])['rows'], null, 'id')[$held];
check($shown['workname'] === 'Work user 86' && $shown['workavailable'] === '0', 'Deactivated employee still shown, marked unavailable');
check($work(81, $held, 'release') === 'none' && $state($box, 'Nach UIDVALIDITY') === 'open', 'Others release a request of a deactivated employee');
check($work(81, $held, 'assign', 86) === 'MAIL_WORK_CONFLICT/409', 'No handover to a deactivated employee');
$db->update('user', ['activated' => 1], ['id = ?' => 86]);
check($work(86, $held, 'take') === 'none', 'Taken again');
$service(85)->permission($box, 86, false);
check($db->fetchOne('SELECT action FROM mailboxlog WHERE mailboxid = ? ORDER BY id DESC', [$box]) === 'member_work_revoked' && $work(86, $held, 'done') === 'MAIL_DENIED/403' && $inbox(86)->message($held)['workuserid'] === '86',
	'Revoked edit permission: reading only, the request still shows its employee');
check($work(82, $held, 'assign', 81) === 'none' && $row($box, 'Nach UIDVALIDITY')['workuserid'] === '81', 'Others hand over a request of an employee without edit permission');
check($work(88, $held, 'take') === 'none', 'Employee 88 takes it over');
$service(85)->member($box, 88, false, false);
check(fails(fn() => $inbox(88)->message($held)) === 'MAIL_NOT_FOUND/404' && $work(88, $held, 'done') === 'MAIL_NOT_FOUND/404', 'Removed member: neither reading nor editing');
check($work(81, $held, 'done') === 'none' && $state($box, 'Nach UIDVALIDITY') === 'done', 'Others finish a request of a removed member directly');

// --- Membership administration: edit permission per member ---
$admin = static fn() => $service(85);
$admin()->member($box, 88, true, false, true);
check($db->fetchOne('SELECT canwork FROM mailboxuser WHERE mailboxid = ? AND userid = 88', [$box]) === '1'
	&& $db->fetchCol('SELECT action FROM mailboxlog WHERE mailboxid = ? AND userid = 88 ORDER BY id DESC LIMIT 2', [$box]) === ['member_work_granted', 'member_added'], 'Added with the edit permission, both logged');
$admin()->member($box, 88, false, false);
$admin()->member($box, 88, true, false);
check($db->fetchOne('SELECT canwork FROM mailboxuser WHERE mailboxid = ? AND userid = 88', [$box]) === '0' && $db->fetchOne('SELECT action FROM mailboxlog WHERE mailboxid = ? ORDER BY id DESC', [$box]) === 'member_added', 'Added for reading only');
$admin()->member($box, 88, true, false, true);
check($db->fetchOne('SELECT canwork FROM mailboxuser WHERE mailboxid = ? AND userid = 88', [$box]) === '0', 'Adding an existing member changes no permission');
$logs = (int)$db->fetchOne('SELECT COUNT(*) FROM mailboxlog WHERE mailboxid = ?', [$box]);
$admin()->permission($box, 88, true);
$admin()->permission($box, 88, true);
check($db->fetchOne('SELECT canwork FROM mailboxuser WHERE mailboxid = ? AND userid = 88', [$box]) === '1' && (int)$db->fetchOne('SELECT COUNT(*) FROM mailboxlog WHERE mailboxid = ?', [$box]) === $logs + 1, 'Granted once, logged once');
$admin()->member($box, 88, true, false);
check($db->fetchOne('SELECT canwork FROM mailboxuser WHERE mailboxid = ? AND userid = 88', [$box]) === '1', 'Adding an existing member again (older form) keeps a granted permission');
$permissions = array_column($admin()->members($box)['members'], 'canwork', 'id');
check($permissions === [81 => '1', 82 => '1', 83 => '0', 86 => '0', 88 => '1'], 'Members list their permission: ' . json_encode($permissions));
check(fails(fn() => $admin()->permission($box, 87, true)) === 'MAIL_MEMBER_INVALID' && fails(fn() => $admin()->permission($box, 84, true)) === 'MAIL_MEMBER_INVALID'
	&& fails(fn() => $service(81)->permission($box, 83, true)) === 'MAIL_NOT_FOUND/404' && fails(fn() => $service(84, 2)->permission($box, 83, true)) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $admin()->permission($personal, 87, true)) === 'MAIL_DENIED/403' && $db->fetchOne('SELECT canwork FROM mailboxuser WHERE mailboxid = ? AND userid = 83', [$box]) === '0', 'Permission only for members, by administrators of the tenant, in shared mailboxes');
$db->update('user', ['activated' => 0], ['id = ?' => 83]);
check(fails(fn() => $admin()->permission($box, 83, true)) === 'MAIL_MEMBER_INVALID', 'No edit permission for deactivated users');
$db->update('user', ['activated' => 1], ['id = ?' => 83]);
$admin()->permission($box, 83, true);
check($work(83, $id($box, 'Bestand zwei'), 'take') === 'none', 'Granted permission applies at once');
$admin()->permission($box, 83, false);
check($work(83, $id($box, 'Bestand zwei'), 'release') === 'MAIL_DENIED/403' && $inbox(83)->message($id($box, 'Bestand zwei'))['workuserid'] === '83', 'Revoked permission applies at once');

// --- Upgrade: the migration sets the arrival boundary only for folders retrieved completely ---
$sql = file_get_contents(__DIR__ . '/../../install/config/migrations/1.1.9-1.2.0/011-mail-shared-work.sql');
check(preg_match('/^UPDATE `mailfolder` SET .+?;$/ms', $sql, $update) === 1, 'Migration sets the arrival boundary');
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Probe', 'address' => 'probe@mail.test', 'created' => $now, 'type' => 'shared']);
$probe = (int)$db->lastInsertId();
$probeFolder = static function (string $name, array $values) use ($db, $probe, $now): int {
	$db->insert('mailfolder', $values + ['clientid' => 1, 'mailboxid' => $probe, 'name' => $name, 'pathdelimiter' => '/', 'uidvalidity' => 7, 'uidnext' => 10, 'servercount' => 9, 'pendingcount' => 0,
		'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
	return (int)$db->lastInsertId();
};
$complete = $probeFolder('INBOX', []);
$importing = $probeFolder('Import', ['uidnext' => null, 'pendingcount' => 3]);
$never = $probeFolder('Neu', ['uidvalidity' => null, 'uidnext' => null, 'lastsync' => null, 'fullsync' => null, 'pendingcount' => null]);
$gone = $probeFolder('Weg', ['serverremoved' => $now]);
$saved = $db->fetchAll('SELECT id, arrivaluid, arrivalsince FROM mailfolder WHERE mailboxid <> ?', [$probe]);
$db->query($update[0]);
foreach ($saved as $folder) $db->update('mailfolder', ['arrivaluid' => $folder['arrivaluid'], 'arrivalsince' => $folder['arrivalsince']], ['id = ?' => $folder['id']]);
$boundaries = $db->fetchPairs('SELECT id, CONCAT(COALESCE(arrivaluid, \'-\'), \':\', arrivalsince IS NOT NULL) FROM mailfolder WHERE mailboxid = ?', [$probe]);
check($boundaries === [$complete => '10:1', $importing => '-:0', $never => '-:0', $gone => '-:0'], 'Boundary only for complete folders: ' . json_encode($boundaries));

check($writes === [], 'Nothing written to the server: ' . json_encode(array_slice($writes, 0, 5)));
echo "PASS: $checks shared processing checks\n";
