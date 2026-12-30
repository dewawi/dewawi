<?php

// Moving messages on the mail server (E4.3): archive, junk, trash and back, only on a user's request, with UID MOVE on
// the synthetic IMAP server. Rights (owner, other user, reader, editor, member with the move permission, administrator,
// other tenant, tenant switch, revocation between request and execution), one message and lists over several pages
// (all without the unticked rows, ticked rows, double click, new arrivals and changed lists while selecting, two members
// at once), the real effect on the server and the move back, kept identity (attachments, ERP link, work state, AI result,
// read state), no new arrival and no AI check after a move or a move back, and the failures: no MOVE, a missing target,
// a changed UIDVALIDITY, a second client, partial moves, a connection lost before and during the command, a missing
// answer, expiry. Every further command is checked again (a right withdrawn, a message marked important, taken over, assigned or
// given a deadline or follow-up since the request, also over all inboxes, a UID changed, a
// new UIDVALIDITY after reopening between two commands of more than 200 messages), "all pages" is bound to the ordered ids
// (a swap that keeps number, bound, sum and checksum moves nothing), three folders of one role offer none, and a
// comparison that runs out of time keeps its findings. Results: JSON on stdout (commands per move, messages to open, AI calls), then PASS. Nothing reaches a network.
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/imap_helpers.php';
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
function fails(callable $run): string { try { $run(); return 'none'; } catch (Throwable $e) { return $e->getMessage() . '/' . $e->getCode(); } }

$db = Mail_Model_Database::adapter();
$ports = $fixture['ports'];
$accounts = $fixture['accounts'];
$now = gmdate('Y-m-d H:i:s');
$utc = new DateTimeZone('UTC');
// 2301 owns the personal mailbox "Move"; in the shared "Moveshared" 2302 and 2308 may move, 2303 edits, 2304 reads; 2305
// belongs to tenant 2, 2306 administrates tenant 1 without membership, 2307 is a user of tenant 1 without membership.
foreach ([2301 => [1, 0], 2302 => [1, 0], 2303 => [1, 0], 2304 => [1, 0], 2305 => [2, 0], 2306 => [1, 1], 2307 => [1, 0], 2308 => [1, 0]] as $id => [$client, $admin]) {
	$db->insert('user', ['id' => $id, 'name' => 'Move user ' . $id, 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => 0]);
}
$mailbox = static function (string $account, string $type, ?int $owner, array $members) use ($db, $now, $ports, $accounts): int {
	$db->insert('mailbox', ['clientid' => 1, 'name' => ucfirst($account), 'address' => $account . '@mail.test', 'created' => $now, 'type' => $type, 'owneruserid' => $owner, 'imaphost' => 'mail.test',
		'imapport' => $ports['main'], 'imapsecurity' => 'tls', 'imapuser' => $accounts[$account]['user'], 'credentialsource' => 'imap', 'syncenabled' => 1]);
	$id = (int)$db->lastInsertId();
	$db->update('mailbox', DEEC_Mail_Credentials::encrypt($db, 1, $id, $accounts[$account]['password']), ['id = ?' => $id]);
	$row = $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$id]);
	$db->update('mailbox', ['authfingerprint' => Mail_Service_Account::fingerprint($row, 'imap', Mail_Service_Account::own($row))], ['id = ?' => $id]);
	foreach ($members as $user => [$canWork, $canMove]) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $id, 'userid' => $user, 'canwork' => $canWork, 'canmove' => $canMove, 'created' => $now]);
	return $id;
};
$standard = [['name' => 'INBOX'], ['name' => 'Sent', 'attributes' => ['\\Sent']], ['name' => 'Archive', 'attributes' => ['\\Archive']], ['name' => 'Junk', 'attributes' => ['\\Junk']], ['name' => 'Trash', 'attributes' => ['\\Trash']]];
foreach (['move' => $standard, 'moveshared' => [['name' => 'INBOX'], ['name' => 'Archiv'], ['name' => 'Papierkorb', 'attributes' => ['\\Trash']]], 'moveother' => $standard] as $account => $folders)
	imapControl(['op' => 'folders', 'mailbox' => $account, 'folders' => $folders]);
$configure = static fn(array $flags = []) => imapControl(['op' => 'configure', 'listener' => 'main', 'flags' => $flags]);
$configure(['move' => true]);
$own = $mailbox('move', 'personal', 2301, [2301 => [0, 0]]);
$team = $mailbox('moveshared', 'shared', null, [2302 => [1, 1], 2303 => [1, 0], 2304 => [0, 0], 2308 => [0, 1]]);
$other = $mailbox('moveother', 'personal', 2301, [2301 => [0, 0]]);
check($db->fetchPairs('SELECT userid, canmove FROM mailboxuser WHERE mailboxid = ? ORDER BY userid', [$team]) === ['2302' => '1', '2303' => '0', '2304' => '0', '2308' => '1']
	&& (int)$db->fetchOne("SELECT COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mailboxuser' AND COLUMN_NAME = 'canmove'") === 0, 'Move permission explicit, default withdrawn');

// The tenant checks new arrivals of the shared mailbox automatically: a positive control shows that a real arrival is
// checked, while moved and moved-back messages are not.
$ini = BASE_PATH . '/configs/mail.ini';
$original = file_get_contents($ini);
file_put_contents($ini, preg_replace('/^\[ai\].*\z/ms', '', $original) . "[ai]\ncalls_per_run = 50\n");
Mail_Service_Ai::reset();
$access = $db->fetchAll('SELECT * FROM mailaiaccess');
$sealed = DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'test-move-' . bin2hex(random_bytes(12)));
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 500, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), 0)'
	. ' ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = 500, credential = COALESCE(credential, VALUES(credential))', [$sealed]);
Mail_Service_Ai::reset();
$aiRows = static fn() => (int)$db->fetchOne('SELECT COUNT(*) FROM mailai WHERE mailboxid IN (?, ?, ?)', [$own, $team, $other]);
$usage = static fn() => (int)$db->fetchOne('SELECT COALESCE(SUM(calls), 0) FROM mailaiusage WHERE clientid = 1');
$usageBefore = $usage();

$attachment = "From: Lieferant <lieferant@mail.test>\r\nTo: move@mail.test\r\nSubject: Rechnung mit Anhang\r\nMessage-ID: <rechnung-anhang@mail.test>\r\nDate: Tue, 01 Dec 2026 10:00:00 +0000\r\n"
	. "MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"b1\"\r\n\r\n--b1\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nAnbei die Rechnung.\r\n--b1\r\n"
	. "Content-Type: application/pdf; name=\"rechnung.pdf\"\r\nContent-Disposition: attachment; filename=\"rechnung.pdf\"\r\nContent-Transfer-Encoding: base64\r\n\r\n" . base64_encode('%PDF-1.4 synthetic') . "\r\n--b1--\r\n";
imapControl(['op' => 'add', 'mailbox' => 'move', 'data' => $attachment]);
imapControl(['op' => 'generate', 'mailbox' => 'move', 'prefix' => 'Move', 'count' => 449]);
imapControl(['op' => 'generate', 'mailbox' => 'moveshared', 'prefix' => 'Team', 'count' => 12]);
imapControl(['op' => 'generate', 'mailbox' => 'moveother', 'prefix' => 'Other', 'count' => 8]);
// A requested retrieval, repeated while the import of a large list continues; counters of all runs.
$sync = static function (int $box) use ($db): array {
	$total = [];
	for ($run = 0; $run < 20; $run++) {
		$db->update('mailbox', ['syncrequested' => gmdate('Y-m-d H:i:s'), 'nextattempt' => null], ['id = ?' => $box]);
		$result = (new Mail_Service_Sync($db))->run(1, $box, microtime(true) + 60);
		foreach ($result as $key => $value) $total[$key] = is_int($value) && $key !== 'mailbox' && $key !== 'client' ? ($total[$key] ?? 0) + $value : $value;
		if ($result['status'] !== 'importing') return $total;
	}
	return $total;
};
foreach ([$own, $team, $other] as $box) check(($status = $sync($box)['status']) === 'ok', 'Initial retrieval: ' . $status);
$db->update('mailbox', ['aimode' => 'auto'], ['id = ?' => $team]);
$inbox = static function (int $user, int $client = 1): Mail_Model_Inbox { mailActor($user, $client, $user === 2306 ? 1 : 0); return new Mail_Model_Inbox(); };
$state = static fn() => imapControl(['op' => 'state']);
$uids = static fn(string $account, string $folder = 'INBOX') => $state()['uids'][$account === '' ? $folder : ($folder === 'INBOX' ? $account : "$account:$folder")] ?? [];
$commands = static fn() => array_values(array_map(static fn($entry) => $entry['command'], array_filter($state()['log'], static fn($entry) => $entry['listener'] === 'main')));
$moves = static fn() => preg_grep('/^UID MOVE /', $commands());
$unsafe = static fn() => preg_grep('/^(UID )?(COPY|EXPUNGE|STORE .*Deleted|CREATE|DELETE|CLOSE|APPEND)|^MOVE /', $commands());
$message = static fn(int $id) => $db->fetchRow('SELECT id, folder, uidvalidity, uid, serverremoved, rawpath, rawsha256, attachmentcount, workstate, workuserid FROM mailmessage WHERE id = ?', [$id]);
$bySubject = static fn(int $box, string $subject) => (int)$db->fetchOne('SELECT id FROM mailmessage WHERE mailboxid = ? AND subject = ?', [$box, $subject]);
$count = static fn(int $box) => (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ?', [$box]);
$token = static fn() => bin2hex(random_bytes(16));
$items = static fn(int $job) => $db->fetchPairs('SELECT mailmessageid, CONCAT(state, IFNULL(CONCAT(\'/\', reason), \'\')) FROM mailmoveitem WHERE moveid = ? ORDER BY mailmessageid', [$job]);
$result = static fn(int $user, int $job) => $inbox($user)->moveResult($job);
$offer = static fn(int $user, ?int $box, array $filter = [], ?array $folder = null) => $inbox($user)->moveOffer($box, $folder, $filter, $utc);
// Ticked rows were offered for moving on the page shown unless a request names the rows shown itself.
$start = static fn(int $user, int $box, array $request, array $filter = []) => $inbox($user)->moveStart($box, null, $filter, $utc, $request + ['token' => bin2hex(random_bytes(16)), 'all' => false, 'upto' => 0, 'digest' => '', 'shown' => $request['picked'] ?? [], 'picked' => []]);
check($count($own) === 450 && $count($team) === 12 && $aiRows() === 0, 'Retrieved without AI checks of the first import');
$measure = [];

// --- Rights --------------------------------------------------------------------------------------------------------
$allowed = static fn(int $box, int $user) => Mail_Service_Move::allowed($db, 1, $box, $user);
check($allowed($own, 2301) && !$allowed($own, 2307) && !$allowed($own, 2306) && $allowed($team, 2302) && $allowed($team, 2308) && !$allowed($team, 2303) && !$allowed($team, 2304)
	&& !$allowed($team, 2306) && !Mail_Service_Move::allowed($db, 2, $team, 2305), 'Owner and members with the move permission only; reading, editing and administrating never imply it');
check(array_keys(Mail_Service_Move::targets($db, 1, $own)) === ['inbox', 'archive', 'junk', 'trash'] && array_keys(Mail_Service_Move::targets($db, 1, $team)) === ['inbox', 'archive', 'trash'],
	'Targets: the standard folders the account has, declared or recognized by name; no junk folder, no junk target: ' . json_encode(Mail_Service_Move::targets($db, 1, $team)));
$offerOwn = $offer(2301, $own);
check($offerOwn !== null && $offerOwn['count'] === 450 && $offerOwn['source'] === 'INBOX' && $offerOwn['targets'] === ['archive', 'junk', 'trash'] && !$offerOwn['shared'] && $offerOwn['name'] === 'Move',
	'Owner: move offered for the whole list of the named mailbox: ' . json_encode($offerOwn));
check($offer(2301, null)['mailboxes'] === [$own, $other] && $offer(2303, null) === null && $offer(2303, $team) === null && $offer(2304, $team) === null && $offer(2306, $own) === null && $offer(2306, null) === null,
	'All inboxes together: the mailboxes the user may move in; none for readers, editors or administrators');
check($offer(2307, $own) === null && $offer(2302, $own) === null, 'Non-members get no offer');
$teamOffer = $offer(2302, $team);
check($teamOffer['shared'] && $teamOffer['count'] === 12 && $teamOffer['targets'] === ['archive', 'trash'], 'Member with the permission: shared mailbox named, its move applies for everybody');
$teamIds = array_map('intval', $db->fetchCol('SELECT id FROM mailmessage WHERE mailboxid = ? ORDER BY id', [$team]));
foreach ([2303 => 'MAIL_DENIED/403', 2304 => 'MAIL_DENIED/403', 2307 => 'MAIL_NOT_FOUND/404', 2306 => 'MAIL_NOT_FOUND/404'] as $user => $expected)
	check(fails(fn() => $start($user, $team, ['target' => 'trash', 'picked' => [$teamIds[0]]])) === $expected, "Refused request of $user");
check(fails(fn() => $inbox(2303)->moveMessage($teamIds[0], 'trash', $token())) === 'MAIL_DENIED/403' && fails(fn() => $inbox(2304)->moveMessage($teamIds[0], 'trash', $token())) === 'MAIL_DENIED/403'
	&& fails(fn() => $inbox(2307)->moveMessage($teamIds[0], 'trash', $token())) === 'MAIL_NOT_FOUND/404' && fails(fn() => $inbox(2305, 2)->moveMessage($teamIds[0], 'trash', $token())) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $inbox(2301, 2)) === 'MAIL_DENIED/403', 'One message: editor and reader refused, foreign and other-tenant users see nothing, a switched tenant has no access');
$ownIds = array_map('intval', $db->fetchCol("SELECT id FROM mailmessage WHERE mailboxid = ? ORDER BY id", [$own]));
check(fails(fn() => $inbox(2301)->moveMessage(999999999, 'archive', $token())) === 'MAIL_NOT_FOUND/404' && fails(fn() => $inbox(2301)->moveMessage($ownIds[1], 'nowhere', $token())) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $inbox(2301)->moveMessage($ownIds[1], 'inbox', $token())) === 'MAIL_NOT_FOUND/404' && fails(fn() => $inbox(2301)->moveMessage($ownIds[1], 'archive', 'x')) === 'MAIL_NOT_FOUND/404'
	&& fails(fn() => $inbox(2301)->moveBack(999999999, $token())) === 'MAIL_NOT_FOUND/404', 'Invalid ids, targets and tokens refused');
check($inbox(2303)->moveTargets($inbox(2303)->message($teamIds[0]))['targets'] === [] && $inbox(2304)->moveTargets($inbox(2304)->message($teamIds[0]))['targets'] === []
	&& $inbox(2302)->moveTargets($inbox(2302)->message($teamIds[0]))['targets'] === ['archive', 'trash'] && $inbox(2301)->moveTargets($inbox(2301)->message($ownIds[1]))['targets'] === ['archive', 'junk', 'trash'],
	'Targets of one message by right');
check((int)$db->fetchOne('SELECT COUNT(*) FROM mailmove') === 0 && $moves() === [], 'Refusals left no request and sent nothing');

// --- One message: archived, kept identity, no arrival, moved back ----------------------------------------------------
$invoice = $bySubject($own, 'Rechnung mit Anhang');
$db->insert('mailmessagelink', ['clientid' => 1, 'mailmessageid' => $invoice, 'targettype' => 'contact', 'targetclientid' => 1, 'targetid' => 1, 'created' => $now, 'createdby' => 2301]);
$db->insert('mailmessageuser', ['clientid' => 1, 'mailmessageid' => $invoice, 'userid' => 2301, 'seen' => 1, 'modified' => $now, 'serverstate' => 'pending', 'serverrevision' => 1]);
$before = $message($invoice);
$attachments = $db->fetchAll('SELECT id, filename, sha256 FROM mailattachment WHERE mailmessageid = ? ORDER BY id', [$invoice]);
check((int)$before['attachmentcount'] === 1 && count($attachments) === 1, 'Fixture with attachment');
imapControl(['op' => 'reset']);
$tokenOne = $token();
$job = $inbox(2301)->moveMessage($invoice, 'archive', $tokenOne);
check($job['mailbox'] === $own && $inbox(2301)->moveMessage($invoice, 'archive', $tokenOne) === $job && (int)$db->fetchOne('SELECT COUNT(*) FROM mailmove') === 1, 'Double click: the same request');
check($inbox(2301)->moveNow($own), 'Executed at once');
$after = $message($invoice);
$archived = $uids('move', 'Archive');
check($after['folder'] === 'Archive' && in_array((int)$after['uid'], $archived, true) && !in_array((int)$before['uid'], $uids('move'), true) && $after['serverremoved'] === null
	&& array_diff_key($after, ['folder' => 1, 'uid' => 1, 'uidvalidity' => 1]) === array_diff_key($before, ['folder' => 1, 'uid' => 1, 'uidvalidity' => 1]), 'Moved on the server; the local message only took the new location');
check(array_values($moves()) === ['UID MOVE ' . $before['uid'] . ' "Archive"'] && !$unsafe() && !preg_grep('/^(EXAMINE|UID SEARCH|UID FETCH)/', $commands()),
	'One UID MOVE of the listed UID, its reported location taken over without searching; nothing copied, expunged or created: ' . json_encode($commands()));
$measure['one_message_commands'] = count($commands());
check($db->fetchAll('SELECT id, filename, sha256 FROM mailattachment WHERE mailmessageid = ? ORDER BY id', [$invoice]) === $attachments
	&& (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessagelink WHERE mailmessageid = ?', [$invoice]) === 1
	&& $db->fetchRow('SELECT seen, serverstate FROM mailmessageuser WHERE mailmessageid = ? AND userid = 2301', [$invoice]) === ['seen' => '1', 'serverstate' => null], 'Attachment, ERP link and read state kept; the change waiting for the old location dropped');
$res = $result(2301, $job['job']);
check($res['moved'] === 1 && $res['remaining'] === [] && $res['unclear'] === 0 && $res['waiting'] === 0 && $res['back'] && $res['target']['name'] === 'Archive' && $res['state'] === 'done', 'Outcome: moved, can be moved back');
check($result(2302, $job['job']) === null && $result(2307, $job['job']) === null, 'Outcome only for the requesting user');
$sync($own);
check($count($own) === 450 && $message($invoice)['folder'] === 'Archive' && (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND messageid = ?', [$own, 'rechnung-anhang@mail.test']) <= 1, 'Retrieval afterwards: known in the archive, no new message');
check(fails(fn() => $inbox(2307)->moveBack($job['job'], $token())) === 'MAIL_NOT_FOUND/404' && fails(fn() => $inbox(2302)->moveBack($job['job'], $token())) === 'MAIL_NOT_FOUND/404', 'Only the requesting user moves back');
imapControl(['op' => 'reset']);
$backToken = $token();
$back = $inbox(2301)->moveBack($job['job'], $backToken);
check($inbox(2301)->moveBack($job['job'], $backToken) === $back, 'Double click on undo: the same request');
$inbox(2301)->moveNow($own);
$restored = $message($invoice);
check($restored['folder'] === 'INBOX' && in_array((int)$restored['uid'], $uids('move'), true) && !in_array((int)$after['uid'], $uids('move', 'Archive'), true) && (int)$restored['id'] === $invoice
	&& array_values($moves()) === ['UID MOVE ' . $after['uid'] . ' "INBOX"'], 'Moved back: same message, new UID in the INBOX');
$resBack = $result(2301, $back['job']);
check($resBack['restore'] && $resBack['moved'] === 1 && !$resBack['back'] && fails(fn() => $inbox(2301)->moveBack($back['job'], $token())) === 'MAIL_NOT_FOUND/404', 'A move back is not moved back again');
check(fails(fn() => $inbox(2301)->moveBack($job['job'], $token())) === 'MAIL_MOVE_NONE/0' && !$result(2301, $job['job'])['back'], 'Undo twice: nothing left at the archived location, no undo offered');
$sync($own);
check($count($own) === 450 && $message($invoice)['folder'] === 'INBOX' && $message($invoice)['serverremoved'] === null, 'Retrieval after the move back: no new arrival');

// --- Lists over several pages: all without the unticked rows -----------------------------------------------------------
$page1 = $inbox(2301)->messages($own, 1, [], $utc);
$page2 = $inbox(2301)->messages($own, 2, [], $utc);
$offer1 = $offer(2301, $own);
$offer2 = $offer(2301, $own);
check($page1['pages'] === 9 && $offer1['digest'] === $offer2['digest'] && $offer1['upto'] === $offer2['upto'] && $offer1['token'] !== $offer2['token'] && $offer1['count'] === 450, 'The same scope on every page; a new token per page');
$shown = array_map(static fn($row) => (int)$row['id'], $page2['rows']);
// Unticked on another page of the same selection (except): taken away; an id of another mailbox or none at all adds nothing.
$except = array_map(static fn($row) => (int)$row['id'], array_slice($page1['rows'], 0, 2));
$keep = array_merge(array_slice($shown, 0, 3), $except);
// New arrivals while the user selects: listed later, never part of this request.
imapControl(['op' => 'generate', 'mailbox' => 'move', 'prefix' => 'Late', 'count' => 3]);
$sync($own);
$late = array_map('intval', $db->fetchCol("SELECT id FROM mailmessage WHERE mailboxid = ? AND subject LIKE 'Late %'", [$own]));
check(count($late) === 3 && min($late) > $offer1['upto'], 'Late arrivals have higher ids');
imapControl(['op' => 'reset']);
$bulkToken = $token();
$bulkRequest = ['target' => 'trash', 'token' => $bulkToken, 'all' => true, 'upto' => $offer1['upto'], 'digest' => $offer1['digest'], 'shown' => $shown, 'picked' => array_slice($shown, 3), 'except' => [...$except, $teamIds[0], 2147483000]];
$bulk = $start(2301, $own, $bulkRequest);
check($start(2301, $own, $bulkRequest) === $bulk && (int)$db->fetchOne('SELECT total FROM mailmove WHERE id = ?', [$bulk['job']]) === 445
	&& !array_intersect(array_keys($items($bulk['job'])), array_merge($keep, $late, [$teamIds[0]])), 'All over all pages, without the 3 rows unticked here, the 2 on page 1 and the 3 late arrivals; a repetition adds nothing');
$begin = microtime(true);
$inbox(2301)->moveNow($own);
$measure['bulk_445'] = ['ms' => round((microtime(true) - $begin) * 1000), 'commands' => count($commands()), 'uid_move' => count($moves())];
$resBulk = $result(2301, $bulk['job']);
check($resBulk['moved'] === 445 && count($uids('move', 'Trash')) === 445 && count($uids('move')) === 8 && count($moves()) === 3 && !$unsafe() && !preg_grep('/^(EXAMINE|UID SEARCH|UID FETCH)/', $commands()),
	'445 messages in 3 commands of at most 200 UIDs, 5 kept and 3 late ones stay: ' . json_encode([$resBulk, count($uids('move'))]));
check(!array_diff($keep, array_map('intval', $db->fetchCol("SELECT id FROM mailmessage WHERE mailboxid = ? AND folder = 'INBOX'", [$own])))
	&& !array_diff($late, array_map('intval', $db->fetchCol("SELECT id FROM mailmessage WHERE mailboxid = ? AND folder = 'INBOX'", [$own]))), 'Unticked and late messages untouched');
$sync($own);
check($count($own) === 453, 'No duplicates after retrieving');
// Undo of the whole list.
imapControl(['op' => 'reset']);
$undo = $inbox(2301)->moveBack($bulk['job'], $token());
$inbox(2301)->moveNow($own);
check($result(2301, $undo['job'])['moved'] === 445 && count($uids('move')) === 453 && $uids('move', 'Trash') === [] && count($moves()) === 3, 'Whole list moved back');
$sync($own);
check($count($own) === 453 && (int)$db->fetchOne("SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND folder = 'INBOX' AND serverremoved IS NULL", [$own]) === 453, 'Restored without new arrivals');

// --- Changed lists, ticked rows, limits ----------------------------------------------------------------------------------
$offer3 = $offer(2301, $own);
$gone = $ownIds[5];
imapControl(['op' => 'expunge', 'mailbox' => 'move', 'uid' => (int)$message($gone)['uid']]);
$sync($own);
check($message($gone)['serverremoved'] !== null, 'Another client removed a listed message');
check(fails(fn() => $start(2301, $own, ['target' => 'archive', 'all' => true, 'upto' => $offer3['upto'], 'digest' => $offer3['digest']])) === 'MAIL_MOVE_CHANGED/0'
	&& fails(fn() => $start(2301, $own, ['target' => 'archive', 'all' => true, 'upto' => $offer3['upto'], 'digest' => str_repeat('0', 64)])) === 'MAIL_MOVE_CHANGED/0', 'All: a changed list moves nothing');
check(fails(fn() => $start(2301, $own, ['target' => 'archive', 'all' => true, 'upto' => $offer3['upto'] + 10, 'digest' => $offer3['digest']])) === 'MAIL_MOVE_CHANGED/0', 'All: another bound is another list');
check(fails(fn() => $start(2301, $own, ['target' => 'archive', 'picked' => [$ownIds[6], $gone]])) === 'MAIL_MOVE_CHANGED/0' && fails(fn() => $start(2301, $own, ['target' => 'archive', 'picked' => [$ownIds[6], $teamIds[0]]])) === 'MAIL_MOVE_CHANGED/0'
	&& fails(fn() => $start(2301, $own, ['target' => 'archive', 'picked' => []])) === 'MAIL_MOVE_NONE/0' && fails(fn() => $start(2301, $own, ['target' => 'inbox', 'picked' => [$ownIds[6]]])) === 'MAIL_NOT_FOUND/404',
	'Ticked rows: one no longer listed, one of another mailbox, none, or the folder itself refused');
check(fails(fn() => $start(2301, $own, ['target' => 'archive', 'all' => true, 'upto' => $offer3['upto'], 'digest' => $offer3['digest']], ['removed' => '1'])) === 'MAIL_DENIED/403', 'Lists with removed messages offer no move');
check((int)$db->fetchOne('SELECT COUNT(*) FROM mailmove WHERE mailboxid = ?', [$own]) === 4, 'Refused requests leave no job');
// A filtered list: only the search results.
$filtered = $offer(2301, $own, Mail_Model_Inbox::filter(['q' => 'Late']));
$jobLate = $start(2301, $own, ['target' => 'junk', 'all' => true, 'upto' => $filtered['upto'], 'digest' => $filtered['digest']], Mail_Model_Inbox::filter(['q' => 'Late']));
check($filtered['count'] === 3 && (int)$db->fetchOne('SELECT total FROM mailmove WHERE id = ?', [$jobLate['job']]) === 3, 'A filtered list moves its results only');
$inbox(2301)->moveNow($own);
check(count($uids('move', 'Junk')) === 3 && $result(2301, $jobLate['job'])['moved'] === 3, 'Moved to spam');

// --- Shared mailbox: two members at once, revocation, no AI check ---------------------------------------------------------
$db->insert('mailai', ['clientid' => 1, 'mailboxid' => $team, 'mailmessageid' => $teamIds[0], 'rawsha256' => $db->fetchOne('SELECT rawsha256 FROM mailmessage WHERE id = ?', [$teamIds[0]]), 'origin' => 'manual',
	'requestedby' => 2302, 'state' => 'done', 'category' => 'Sonstiges', 'priority' => 'normal', 'reply' => 'nein', 'summary' => 'Test', 'created' => $now, 'requested' => $now, 'finished' => $now, 'checked' => $now]);
$db->update('mailmessage', ['workstate' => 'progress', 'workuserid' => 2302], ['id = ?' => $teamIds[0]]);
$aiBefore = $db->fetchRow('SELECT * FROM mailai WHERE mailmessageid = ?', [$teamIds[0]]);
// A retrieval holds the mailbox: requests wait for the worker.
$holder = Zend_Db::factory('Pdo_Mysql', ['host' => 'localhost', 'unix_socket' => $work . '/mysql.sock', 'username' => 'root', 'password' => '', 'dbname' => 'mail_test', 'charset' => 'utf8']);
$holder->fetchOne('SELECT GET_LOCK(?, 0)', [Mail_Service_Sync::lock(1, $team)]);
imapControl(['op' => 'reset']);
$first = $inbox(2302)->moveMessage($teamIds[0], 'trash', $token());
$second = $start(2308, $team, ['target' => 'trash', 'picked' => [$teamIds[0], $teamIds[1]]]);
check(!$inbox(2302)->moveNow($team) && !$inbox(2308)->moveNow($team) && $moves() === [] && $result(2302, $first['job'])['waiting'] === 1, 'Busy mailbox: requests wait, nothing sent');
$revoked = $inbox(2302)->moveMessage($teamIds[2], 'trash', $token());
mailActor(2306, 1, 1);
(new Mail_Service_Mailbox())->moving($team, 2302, false);
(new Mail_Service_Mailbox())->moving($team, 2302, false);
$holder->fetchOne('SELECT RELEASE_LOCK(?)', [Mail_Service_Sync::lock(1, $team)]);
check($db->fetchOne("SELECT COUNT(*) FROM mailboxlog WHERE mailboxid = ? AND action = 'member_move_revoked'", [$team]) === '1', 'Revocation logged once');
$run = $sync($team);
check($run['status'] === 'ok' && $run['moved'] === 2 && $run['remaining'] === 2, 'The worker executes waiting requests in order: ' . json_encode($run));
check($items($first['job']) == [$teamIds[0] => 'remaining/denied'], 'The first member lost the permission before execution: nothing moved for that request');
check($items($second['job']) == [$teamIds[0] => 'moved', $teamIds[1] => 'moved'] && $items($revoked['job']) == [$teamIds[2] => 'remaining/denied'], 'The second member\'s request moved both: ' . json_encode([$items($first['job']), $items($second['job'])]));
check(count($moves()) === 1 && count($uids('moveshared', 'Papierkorb')) === 2 && !$unsafe(), 'One command for the executed request');
check($db->fetchRow('SELECT * FROM mailai WHERE mailmessageid = ?', [$teamIds[0]]) == $aiBefore && $message($teamIds[0])['workstate'] === 'progress' && (int)$message($teamIds[0])['workuserid'] === 2302, 'AI result and work state kept');
$res2 = $result(2302, $first['job']);
check($res2['remaining'] === ['denied' => 1] && !$res2['back'], 'Outcome names the reason');
// A move back by the member who still may: no new arrival, no AI check; a real arrival is checked.
$aiCount = $aiRows();
$teamBack = $inbox(2308)->moveBack($second['job'], $token());
$inbox(2308)->moveNow($team);
$sync($team);
check($result(2308, $teamBack['job'])['moved'] === 2 && $aiRows() === $aiCount && $count($team) === 12, 'Moved back into the INBOX: no new message, no AI check');
imapControl(['op' => 'generate', 'mailbox' => 'moveshared', 'prefix' => 'Neu', 'count' => 1, 'internaldate' => gmdate('d-M-Y H:i:s') . ' +0000']);
$sync($team);
check($aiRows() === $aiCount + 1 && $count($team) === 13, 'Positive control: a real arrival is checked');
$teamUsage = $usage();

// --- All inboxes together (b-2): one job per mailbox under the locks of all, the same rules as in one mailbox -------------
// 2301 joins "Moveshared" first without, then with the move permission.
$countsBefore = [$count($own), $count($team), $count($other)];
$db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $team, 'userid' => 2301, 'canwork' => 1, 'canmove' => 0, 'created' => $now]);
$single = static fn(int $box) => $offer(2301, $box)['count'];
$allOffer = $offer(2301, null);
check($allOffer['mailboxes'] === [$own, $other] && $allOffer['count'] === $single($own) + $single($other) && $allOffer['left'] === $count($team) && !$allOffer['shared'] && $allOffer['mailbox'] === null
	&& $allOffer['targets'] === ['archive', 'junk', 'trash'], 'Without the permission in the shared mailbox: its messages stay, named: ' . json_encode(array_diff_key($allOffer, ['digest' => 1, 'token' => 1])));
$db->update('mailboxuser', ['canmove' => 1], ['mailboxid = ?' => $team, 'userid = ?' => 2301]);
$allOffer = $offer(2301, null);
check($allOffer['mailboxes'] === [$own, $team, $other] && $allOffer['count'] === $single($own) + $single($team) + $single($other) && $allOffer['left'] === 0 && $allOffer['shared']
	&& $allOffer['targets'] === ['archive', 'trash'] && $offer(2301, null)['digest'] === $allOffer['digest'], 'With it: three mailboxes, the targets all of them have, shared named');
$startAll = static fn(int $user, array $request, array $filter = []) => $inbox($user)->moveStart(null, null, $filter, $utc, $request + ['token' => bin2hex(random_bytes(16)), 'all' => false, 'upto' => 0, 'digest' => '',
	'shown' => $request['picked'] ?? [], 'picked' => []]);
$jobsBefore = (int)$db->fetchOne('SELECT COUNT(*) FROM mailmove');
$inboxOf = static fn(int $box) => array_map('intval', $db->fetchCol("SELECT id FROM mailmessage WHERE mailboxid = ? AND folder = 'INBOX' AND serverremoved IS NULL ORDER BY id", [$box]));
[$pickOwn, $pickTeam, $pickOther] = [$inboxOf($own)[0], $inboxOf($team)[0], $inboxOf($other)[0]];
$refused = ['role' => fails(fn() => $startAll(2301, ['target' => 'junk', 'picked' => [$pickOwn, $pickTeam]])),
	'tick' => fails(fn() => $startAll(2301, ['target' => 'archive', 'picked' => [$pickOwn, $pickTeam], 'shown' => [$pickOwn]])),
	'permission' => fails(fn() => $startAll(2302, ['target' => 'archive', 'picked' => [$pickTeam]])), 'unknown' => fails(fn() => $startAll(2301, ['target' => 'archive', 'picked' => [$pickOwn, 999999999]])),
	'token' => fails(fn() => $startAll(2301, ['target' => 'archive', 'picked' => [$pickOwn], 'token' => 'x'])), 'target' => fails(fn() => $startAll(2301, ['target' => 'nowhere', 'picked' => [$pickOwn]])),
	'tenant' => fails(fn() => $inbox(2305, 2)->moveStart(null, null, [], $utc, ['target' => 'archive', 'token' => bin2hex(random_bytes(16)), 'all' => false, 'upto' => 0, 'digest' => '', 'shown' => [$pickOwn], 'picked' => [$pickOwn]])),
	'digest' => fails(fn() => $startAll(2301, ['target' => 'archive', 'all' => true, 'upto' => $allOffer['upto'], 'digest' => str_repeat('0', 64)]))];
check($refused === ['role' => 'MAIL_MOVE_CHANGED/0', 'tick' => 'MAIL_MOVE_MIXED/0', 'permission' => 'MAIL_MOVE_CHANGED/0', 'unknown' => 'MAIL_MOVE_CHANGED/0', 'token' => 'MAIL_NOT_FOUND/404',
	'target' => 'MAIL_NOT_FOUND/404', 'tenant' => 'MAIL_NOT_FOUND/404', 'digest' => 'MAIL_MOVE_CHANGED/0'] && (int)$db->fetchOne('SELECT COUNT(*) FROM mailmove') === $jobsBefore,
	'Refused, no job: a role one of them lacks, a tick not offered, a mailbox without the permission, an unknown id, a bad token, target or tenant, another digest: ' . json_encode($refused));
// Ticked rows of three mailboxes: one job each; a double click finds them; the outcome sums them; one undo for all.
imapControl(['op' => 'reset']);
$picks = ['target' => 'archive', 'picked' => [$pickOwn, $pickTeam, $pickOther], 'token' => $allToken = $token()];
$three = $startAll(2301, $picks);
check(count($three['jobs']) === 3 && $three['mailboxes'] === [$own, $team, $other] && $startAll(2301, $picks)['jobs'] === $three['jobs']
	&& $db->fetchPairs('SELECT mailboxid, total FROM mailmove WHERE id IN (' . implode(',', $three['jobs']) . ') AND userid = 2301') == [$own => 1, $team => 1, $other => 1], 'Three ticked rows: one job per mailbox, a double click the same');
foreach ($three['mailboxes'] as $box) $inbox(2301)->moveNow($box);
$sum = $inbox(2301)->moveResults($three['jobs']);
check($sum['moved'] === 3 && $sum['id'] === implode(',', $three['jobs']) && $sum['back'] && count(explode(',', $sum['token'])) === 3 && $sum['backid'] === $sum['id'] && count($moves()) === 3
	&& $inbox(2302)->moveResults($three['jobs']) === null && $inbox(2301)->moveResults([...$three['jobs'], $second['job']])['moved'] === 3, 'Summed outcome only of own jobs, a foreign job passes over');
check(fails(fn() => $inbox(2302)->moveBackAll($three['jobs'], array_fill(0, 3, $token()))) === 'MAIL_MOVE_NONE/0', 'Another user moves nothing back');
$backAll = $inbox(2301)->moveBackAll([...$three['jobs'], $second['job']], [...explode(',', $sum['token']), $token()]);
foreach ($backAll['mailboxes'] as $box) $inbox(2301)->moveNow($box);
check(count($backAll['jobs']) === 3 && $backAll['skipped'] === 1 && $inbox(2301)->moveResults($backAll['jobs'])['moved'] === 3 && in_array($pickTeam, $inboxOf($team), true) && in_array($pickOther, $inboxOf($other), true),
	'One undo for all three; the foreign job passed over');
check(fails(fn() => $inbox(2301)->moveBackAll($three['jobs'], [$token(), $token(), $token()])) === 'MAIL_MOVE_NONE/0', 'Nothing left to move back');
// Taken up by people between the request of all inboxes and its execution: taken over in the shared mailbox, given a
// confirmed deadline of the team, assigned to an ERP record, given the requesting user's follow-up, or checked by the AI
// as urgent, as business or with a deadline that is not one of advertising (VM-60). Each stays with the reason protected,
// the rest is moved: also advertising with a deadline, a doubt the request decided, and a result finished before it. In the third mailbox nothing is moved: its order on the server stays as later
// checks expect it (a new UIDVALIDITY there numbers the messages anew). A request taken over before the request was the user's choice and a colleague's
// private reminder is not the user's: both move; the move back of all is never held.
[$takenTeam, $deadlineTeam, $earlierTeam, $colleagueTeam] = array_slice($inboxOf($team), 3, 4);
[$linkedOwn, $followOwn, $plainOwn] = array_slice($inboxOf($own), 3, 3);
[$urgentOwn, $businessOwn, $deadlineOwn, $advertOwn, $earlierOwn] = $checkedOwn = array_slice($inboxOf($own), 6, 5);
$linkedOther = $inboxOf($other)[3];
$checked = static fn(int $id, string $at, string $category, string $priority = 'normal', string $deadline = '', string $reply = 'nein') => $db->insert('mailai', ['clientid' => 1, 'mailboxid' => $own, 'mailmessageid' => $id,
	'rawsha256' => $db->fetchOne('SELECT rawsha256 FROM mailmessage WHERE id = ?', [$id]), 'origin' => 'manual', 'requestedby' => 2301, 'state' => 'done', 'category' => $category, 'priority' => $priority,
	'reply' => $reply, 'summary' => 'Test', 'deadline' => $deadline, 'created' => $at, 'requested' => $at, 'finished' => $at, 'checked' => $at]);
$checked($earlierOwn, gmdate('Y-m-d H:i:s', time() - 60), 'Sonstiges', 'dringend');
$db->update('mailmessage', ['workstate' => 'progress', 'workuserid' => 2302, 'workby' => 2302, 'workchanged' => gmdate('Y-m-d H:i:s', time() - 60)], ['id = ?' => $earlierTeam]);
$protect = $startAll(2301, ['target' => 'trash', 'picked' => $protectIds = [$takenTeam, $deadlineTeam, $earlierTeam, $colleagueTeam, $linkedOwn, $followOwn, $plainOwn, ...$checkedOwn, $linkedOther]]);
// Taken after the request, as the protection compares with the time of the request.
$later = gmdate('Y-m-d H:i:s', time() + 1);
$db->update('mailmessage', ['workstate' => 'progress', 'workuserid' => 2303, 'workby' => 2302, 'workchanged' => $later], ['id = ?' => $takenTeam]);
$follow = static fn(int $id, int $box, int $user, array $values) => $db->insert('mailfollow', ['clientid' => 1, 'mailboxid' => $box, 'mailmessageid' => $id, 'userid' => $user, 'changedby' => 2302, 'changed' => $later] + $values);
$follow($deadlineTeam, $team, 0, ['deadlineset' => 1, 'deadline' => '2027-01-15']);
$follow($colleagueTeam, $team, 2302, ['followup' => '2027-01-11']);
$follow($followOwn, $own, 2301, ['followup' => '2027-01-12']);
$checked($urgentOwn, $later, 'Sonstiges', 'dringend');
$checked($businessOwn, $later, 'Lieferung');
$checked($deadlineOwn, $later, 'Sonstiges', 'normal', 'bis Freitag');
$checked($advertOwn, $later, 'Werbung', 'normal', 'bis Freitag');
foreach ([$linkedOwn, $linkedOther] as $id) $db->insert('mailmessagelink', ['clientid' => 1, 'mailmessageid' => $id, 'targettype' => 'contact', 'targetclientid' => 1, 'targetid' => 1, 'created' => $later, 'createdby' => 2301]);
imapControl(['op' => 'reset']);
foreach ($protect['mailboxes'] as $box) $inbox(2301)->moveNow($box);
$protectItems = array_replace(...array_map($items, $protect['jobs']));
$protectSum = $inbox(2301)->moveResults($protect['jobs']);
check($protectItems == [$takenTeam => 'remaining/protected', $deadlineTeam => 'remaining/protected', $earlierTeam => 'moved', $colleagueTeam => 'moved', $linkedOwn => 'remaining/protected', $followOwn => 'remaining/protected',
	$plainOwn => 'moved', $urgentOwn => 'remaining/protected', $businessOwn => 'remaining/protected', $deadlineOwn => 'remaining/protected', $advertOwn => 'moved', $earlierOwn => 'moved',
	$linkedOther => 'remaining/protected'] && $protectSum['moved'] === 5 && $protectSum['remaining'] === ['protected' => 8] && count($moves()) === 2
	&& !array_diff([$takenTeam, $deadlineTeam, $linkedOwn, $followOwn, $urgentOwn, $businessOwn, $deadlineOwn, $linkedOther], [...$inboxOf($own), ...$inboxOf($team), ...$inboxOf($other)]), 'Taken up since the request of all inboxes: protected, counted, still in the INBOX: ' . json_encode($protectItems));
$protectBack = $inbox(2301)->moveBackAll(explode(',', $protectSum['backid']), explode(',', $protectSum['token']));
foreach ($protectBack['mailboxes'] as $box) $inbox(2301)->moveNow($box);
check($inbox(2301)->moveResults($protectBack['jobs'])['moved'] === 5 && !array_diff($protectIds, [...$inboxOf($own), ...$inboxOf($team), ...$inboxOf($other)]), 'The move back of all is never held, a request taken over included');
$db->update('mailmessage', ['workstate' => null, 'workuserid' => null, 'workby' => null, 'workchanged' => null], ['id IN (?)' => [$takenTeam, $earlierTeam]]);
$db->delete('mailfollow', ['mailmessageid IN (?)' => [$deadlineTeam, $colleagueTeam, $followOwn]]);
$db->delete('mailmessagelink', ['mailmessageid IN (?)' => [$linkedOwn, $linkedOther]]);
$db->delete('mailai', ['mailmessageid IN (?)' => $checkedOwn]);
// Assigned or given the team's matter since the request in the conversation a message replies in (M2): it stays; one
// replying to a message of another mailbox assigned since moves.
[$caseRoot, $matterRoot] = array_slice($inboxOf($own), 0, 2);
$otherRoot = $inboxOf($team)[0];
$caseReplies = array_combine(array_slice($inboxOf($own), 3, 3), [$caseRoot, $matterRoot, $otherRoot]);
$caseBefore = $db->fetchPairs('SELECT id, inreplyto FROM mailmessage WHERE id IN (' . implode(',', array_keys($caseReplies)) . ')');
$messageIdOf = static fn(int $id): string => (string)$db->fetchOne('SELECT messageid FROM mailmessage WHERE id = ?', [$id]);
foreach ($caseReplies as $reply => $root) $db->update('mailmessage', ['inreplyto' => $messageIdOf($root)], ['id = ?' => $reply]);
$caseJob = $startAll(2301, ['target' => 'trash', 'picked' => array_keys($caseReplies)]);
$later = gmdate('Y-m-d H:i:s', time() + 1);
foreach ([$caseRoot, $otherRoot] as $id) $db->insert('mailmessagelink', ['clientid' => 1, 'mailmessageid' => $id, 'targettype' => 'contact', 'targetclientid' => 1, 'targetid' => 1, 'created' => $later, 'createdby' => 2301]);
$follow($matterRoot, $own, 0, ['need' => 'reply']);
imapControl(['op' => 'reset']);
foreach ($caseJob['mailboxes'] as $box) $inbox(2301)->moveNow($box);
$caseItems = array_replace(...array_map($items, $caseJob['jobs']));
[$replyLinked, $replyMatter, $replyOther] = array_keys($caseReplies);
check($caseItems == [$replyLinked => 'remaining/protected', $replyMatter => 'remaining/protected', $replyOther => 'moved'] && !in_array($messageIdOf($otherRoot), array_map($messageIdOf, $inboxOf($own)), true)
	&& !array_diff([$replyLinked, $replyMatter], $inboxOf($own)), 'Assigned or given a matter since in its conversation: protected; another mailbox\'s conversation is none: ' . json_encode($caseItems));
$caseSum = $inbox(2301)->moveResults($caseJob['jobs']);
$caseBack = $inbox(2301)->moveBackAll(explode(',', (string)($caseSum['backid'] ?? $caseSum['id'])), explode(',', $caseSum['token']));
foreach ($caseBack['mailboxes'] as $box) $inbox(2301)->moveNow($box);
check(!array_diff(array_keys($caseReplies), $inboxOf($own)), 'The moved reply is back');
foreach ($caseBefore as $id => $inReplyTo) $db->update('mailmessage', ['inreplyto' => $inReplyTo], ['id = ?' => (int)$id]);
$db->delete('mailmessagelink', ['mailmessageid IN (?)' => [$caseRoot, $otherRoot]]);
$db->delete('mailfollow', ['mailmessageid = ?' => $matterRoot]);
// A tidy group (VM-60): three list messages of a series a person released (VM-63: the list header alone never makes them
// part of "all"); between the request and its execution a check of one again finds a reply asked for: it stays protected,
// the two others move; the move back is never held.
// The newest unread message of the series stands for it in the open view and so is in no tidy group: a fourth.
[$groupIds, $groupNewest] = [array_slice($inboxOf($own), 11, 3), $inboxOf($own)[14]];
$listKey = hash('sha256', 'list:vm60.test');
$db->update('mailmessage', ['bulkkind' => 'list', 'bulkkey' => $listKey], ['id IN (?)' => [...$groupIds, $groupNewest]]);
foreach ($groupIds as $id) $checked($id, gmdate('Y-m-d H:i:s', time() - 60), 'Werbung');
$groupId = $own . '.news.' . $listKey;
$ownGroups = array_column($inbox(2301)->tidy($own, null, [], $utc)['groups'], null, 'id');
$groupRelease = isset($ownGroups[$groupId]) ? $inbox(2301)->groupKeeps([$ownGroups[$groupId]], [], $utc, 'release')[$groupId] ?? null : null;
$groupReleased = $groupRelease ? $inbox(2301)->keepGroup(['view' => 'tidy', 'group' => $groupId] + Mail_Model_Inbox::filter([]), $utc, $groupRelease['upto'], $groupRelease['digest'], 'release') : [];
sort($groupReleased);
$groupMove = isset($ownGroups[$groupId]) ? $inbox(2301)->groupMoves($own, null, [$ownGroups[$groupId]], [], $utc)[$groupId] ?? null : null;
check($groupReleased === $groupIds && ($groupMove['count'] ?? 0) === 3, 'The released list is a tidy group of three: ' . json_encode([array_keys($ownGroups), $groupReleased]));
$groupJob = $start(2301, $own, ['target' => 'trash', 'all' => true, 'upto' => $groupMove['upto'], 'digest' => $groupMove['digest']], ['view' => 'tidy', 'group' => $groupId] + Mail_Model_Inbox::filter([]));
$db->update('mailai', ['reply' => 'ja', 'checked' => gmdate('Y-m-d H:i:s', time() + 1)], ['mailmessageid = ?' => $groupIds[1]]);
imapControl(['op' => 'reset']);
$inbox(2301)->moveNow($own);
$groupItems = $items($groupJob['job']);
check($groupItems == [$groupIds[0] => 'moved', $groupIds[1] => 'remaining/protected', $groupIds[2] => 'moved'] && in_array($groupIds[1], $inboxOf($own), true), 'A group: the one checked again asking for a reply stays: ' . json_encode($groupItems));
$groupBack = $inbox(2301)->moveBack($groupJob['job'], $token());
$inbox(2301)->moveNow($own);
check($result(2301, $groupBack['job'])['moved'] === 2 && !array_diff($groupIds, $inboxOf($own)), 'The move back of the group is never held');
$db->update('mailmessage', ['bulkkind' => null, 'bulkkey' => null, 'mark' => null, 'markby' => null, 'marked' => null], ['id IN (?)' => $groupIds]);
$db->delete('mailai', ['mailmessageid IN (?)' => $groupIds]);
// Another user with the same token: own jobs, never the other user's.
$otherToken = $token();
$teamOnly = $startAll(2308, ['target' => 'archive', 'picked' => [$inboxOf($team)[1]], 'token' => $otherToken]);
$mine = $startAll(2301, ['target' => 'archive', 'picked' => [$inboxOf($own)[1]], 'token' => $otherToken]);
check($teamOnly['mailboxes'] === [$team] && $mine['mailboxes'] === [$own] && !array_intersect($mine['jobs'], $teamOnly['jobs'])
	&& $db->fetchCol('SELECT DISTINCT userid FROM mailmove WHERE id IN (' . implode(',', $mine['jobs']) . ')') == [2301], 'The same token of another user finds no job of that user');
$db->update('mailmove', ['state' => 'done', 'finished' => $now], ['id IN (?)' => [...$mine['jobs'], ...$teamOnly['jobs']]]);
$db->update('mailmoveitem', ['state' => 'remaining', 'reason' => 'changed'], ['moveid IN (?)' => [...$mine['jobs'], ...$teamOnly['jobs']]]);
// All over all pages of three mailboxes, without the unticked rows; the permission withdrawn or a mailbox with no result
// joining or leaving between offer and start changes the list.
$filterOther = Mail_Model_Inbox::filter(['q' => 'Other']);
$fewOffer = $offer(2301, null, $filterOther);
$db->update('mailboxuser', ['canmove' => 0], ['mailboxid = ?' => $team, 'userid = ?' => 2301]);
check($fewOffer['count'] === 8 && $fewOffer['mailboxes'] === [$own, $team, $other] && fails(fn() => $startAll(2301, ['target' => 'trash', 'all' => true, 'upto' => $fewOffer['upto'], 'digest' => $fewOffer['digest']], $filterOther)) === 'MAIL_MOVE_CHANGED/0'
	&& (int)$db->fetchOne('SELECT COUNT(*) FROM mailmove WHERE userid = 2301 AND id > ?', [max($mine['jobs'])]) === 0, 'A mailbox without results leaving: changed, nothing requested');
$db->update('mailboxuser', ['canmove' => 1], ['mailboxid = ?' => $team, 'userid = ?' => 2301]);
$allOffer = $offer(2301, null);
$db->update('mailboxuser', ['canmove' => 0], ['mailboxid = ?' => $team, 'userid = ?' => 2301]);
check(fails(fn() => $startAll(2301, ['target' => 'trash', 'all' => true, 'upto' => $allOffer['upto'], 'digest' => $allOffer['digest']])) === 'MAIL_MOVE_CHANGED/0', 'The permission withdrawn: changed');
$db->update('mailboxuser', ['canmove' => 1], ['mailboxid = ?' => $team, 'userid = ?' => 2301]);
$unticked = [$inboxOf($own)[2], $inboxOf($team)[2]];
$everything = $startAll(2301, ['target' => 'trash', 'all' => true, 'upto' => $allOffer['upto'], 'digest' => $allOffer['digest'], 'shown' => $unticked, 'picked' => [], 'except' => [$inboxOf($other)[2], 2147483000]]);
check($everything['mailboxes'] === [$own, $team, $other] && (int)$db->fetchOne('SELECT SUM(total) FROM mailmove WHERE id IN (' . implode(',', $everything['jobs']) . ')') === $allOffer['count'] - 3
	&& !$db->fetchOne('SELECT 1 FROM mailmoveitem WHERE moveid IN (' . implode(',', $everything['jobs']) . ') AND mailmessageid IN (' . implode(',', array_map('intval', [...$unticked, $inboxOf($other)[2]])) . ')'), 'All of three mailboxes without the three unticked');
$db->update('mailmove', ['state' => 'done', 'finished' => $now], ['id IN (?)' => $everything['jobs']]);
$db->update('mailmoveitem', ['state' => 'remaining', 'reason' => 'changed'], ['moveid IN (?)' => $everything['jobs']]);
// Two requests over overlapping mailboxes wait for each other: a session holding the shared mailbox row holds the move of all.
$waitBefore = (int)$db->fetchOne('SELECT @@innodb_lock_wait_timeout');
$db->query('SET SESSION innodb_lock_wait_timeout = 1');
$holder->beginTransaction();
$holder->fetchOne('SELECT id FROM mailbox WHERE clientid = 1 AND id = ? FOR UPDATE', [$team]);
$held = fails(fn() => $startAll(2301, ['target' => 'archive', 'picked' => [$inboxOf($own)[3]]]));
$holder->rollBack();
$db->query('SET SESSION innodb_lock_wait_timeout = ' . $waitBefore);
check(str_contains($held, 'Lock wait timeout') && (int)$db->fetchOne('SELECT COUNT(*) FROM mailmove WHERE userid = 2301 AND id > ?', [max($everything['jobs'])]) === 0, 'Held by another session: the move of all waits and requests nothing: ' . $held);
$db->delete('mailboxuser', ['mailboxid = ?' => $team, 'userid = ?' => 2301]);
check($offer(2301, null)['mailboxes'] === [$own, $other], 'Membership gone: two mailboxes again');
foreach ([$own, $team, $other] as $box) $sync($box);
check([$count($own), $count($team), $count($other)] === $countsBefore && (int)$db->fetchOne("SELECT COUNT(*) FROM mailmove WHERE state = 'queued'") === 0, 'Moved and back without new arrivals, nothing waiting');

// --- Failures: no MOVE, missing target, UIDVALIDITY, second client, partial, lost connections, no answer, expiry ---------
$otherIds = array_map('intval', $db->fetchCol('SELECT id FROM mailmessage WHERE mailboxid = ? ORDER BY id', [$other]));
$runOther = static function (array $flags) use ($configure, $inbox, $other): bool { $configure($flags); $ok = $inbox(2301)->moveNow($other); $configure(['move' => true]); return $ok; };
imapControl(['op' => 'reset']);
$noMove = $inbox(2301)->moveMessage($otherIds[0], 'archive', $token());
$runOther([]);
check($items($noMove['job']) == [$otherIds[0] => 'remaining/unsupported'] && $moves() === [] && !$unsafe() && $message($otherIds[0])['folder'] === 'INBOX', 'Without MOVE nothing is moved, copied or deleted; the reason is shown');
// The target folder was removed on the server after the folder list was read: refused with TRYCREATE, nothing created.
imapControl(['op' => 'folders', 'mailbox' => 'moveother', 'folders' => array_values(array_filter($standard, static fn($f) => $f['name'] !== 'Junk'))]);
imapControl(['op' => 'reset']);
$noTarget = $inbox(2301)->moveMessage($otherIds[0], 'junk', $token());
$inbox(2301)->moveNow($other);
check($items($noTarget['job']) == [$otherIds[0] => 'remaining/refused'] && count($moves()) === 1 && in_array((int)$message($otherIds[0])['uid'], $uids('moveother'), true), 'Missing target on the server: refused, the message stays');
$sync($other);
check(!isset(Mail_Service_Move::targets($db, 1, $other)['junk']) && fails(fn() => $inbox(2301)->moveMessage($otherIds[0], 'junk', $token())) === 'MAIL_NOT_FOUND/404'
	&& !in_array('junk', $offer(2301, $other)['targets'], true), 'Once the folder list is read again, the target is no longer offered');
// UIDVALIDITY of the source changed between request and execution: nothing sent.
$validity = $inbox(2301)->moveMessage($otherIds[1], 'archive', $token());
$uidsBefore = $uids('moveother');
imapControl(['op' => 'uidvalidity', 'mailbox' => 'moveother', 'value' => 77]);
imapControl(['op' => 'reset']);
$inbox(2301)->moveNow($other);
check($items($validity['job']) == [$otherIds[1] => 'remaining/changed'] && $moves() === [] && count($uids('moveother')) === count($uidsBefore), 'Changed UIDVALIDITY: nothing moved');
imapControl(['op' => 'uidvalidity', 'mailbox' => 'moveother', 'value' => 1]);
$sync($other);
// A second client moved the message first: to the same target (found there by its content) or elsewhere (unclear).
$msgA = $message($otherIds[2]);
$msgB = $message($otherIds[3]);
$same = $inbox(2301)->moveMessage($otherIds[2], 'archive', $token());
$elsewhere = $inbox(2301)->moveMessage($otherIds[3], 'archive', $token());
$movedA = imapControl(['op' => 'move', 'mailbox' => 'moveother', 'from' => 'INBOX', 'to' => 'Archive', 'uid' => (int)$msgA['uid']])['uid'];
imapControl(['op' => 'move', 'mailbox' => 'moveother', 'from' => 'INBOX', 'to' => 'Trash', 'uid' => (int)$msgB['uid']]);
imapControl(['op' => 'reset']);
$inbox(2301)->moveNow($other);
check($items($same['job']) == [$otherIds[2] => 'moved'] && (int)$message($otherIds[2])['uid'] === $movedA && $message($otherIds[2])['folder'] === 'Archive', 'Moved by a second client into the target: found by content, taken over');
check($items($elsewhere['job']) == [$otherIds[3] => 'unclear/gone'] && $result(2301, $elsewhere['job'])['unclear'] === 1 && $message($otherIds[3])['folder'] === 'INBOX', 'Moved elsewhere by a second client: unclear, never reported as moved');
$sync($other);
check($message($otherIds[3])['serverremoved'] !== null || $message($otherIds[3])['folder'] !== 'INBOX', 'The retrieval follows the unclear message');
// Partial move: the server moved one of three and refused the rest.
imapControl(['op' => 'reset']);
$partial = $start(2301, $other, ['target' => 'archive', 'picked' => [$otherIds[4], $otherIds[5], $otherIds[6]]]);
$runOther(['move' => true, 'move_partial' => true]);
$partialItems = $items($partial['job']);
$refused = array_keys($partialItems, 'remaining/refused');
check(count($refused) === 2 && count(array_keys($partialItems, 'moved')) === 1 && count($moves()) === 1, 'Partial: moved, remaining and no blind retry: ' . json_encode([$partialItems, $moves()]));
$resPartial = $result(2301, $partial['job']);
check($resPartial['moved'] === 1 && $resPartial['remaining'] === ['refused' => 2] && $resPartial['back'], 'Outcome separated: moved, remaining');
// The connection ends after the server moved the messages, before any answer: compared on the next run, never sent again.
imapControl(['op' => 'reset']);
$dropped = $start(2301, $other, ['target' => 'archive', 'picked' => $refused]);
check(!$runOther(['move' => true, 'move_drop' => true]) && $result(2301, $dropped['job'])['waiting'] === 2 && $items($dropped['job']) == array_fill_keys($refused, 'sent'), 'Lost connection during the command: unclear, waiting for comparison');
$sync($other);
check($items($dropped['job']) == array_fill_keys($refused, 'moved') && count($moves()) === 1 && $message($refused[0])['folder'] === 'Archive', 'Compared with source and target: moved; one command only');
// The connection ends before the command reached the server: compared, still in the source, not sent again.
imapControl(['op' => 'reset']);
$before7 = $message($otherIds[7]);
$early = $inbox(2301)->moveMessage($otherIds[7], 'archive', $token());
check(!$runOther(['move' => true, 'move_drop_before' => true]), 'Lost connection before the answer');
$sync($other);
check($items($early['job']) == [$otherIds[7] => 'remaining/refused'] && count($moves()) === 1 && $message($otherIds[7]) == $before7, 'Still in the source: not moved, no blind retry');
// No COPYUID in the answer: the target is searched.
imapControl(['op' => 'reset']);
$noUid = $inbox(2301)->moveMessage($otherIds[7], 'archive', $token());
$runOther(['move' => true, 'move_nouid' => true]);
check($items($noUid['job']) == [$otherIds[7] => 'moved'] && $message($otherIds[7])['folder'] === 'Archive' && in_array((int)$message($otherIds[7])['uid'], $uids('moveother', 'Archive'), true), 'Without COPYUID: found in the target');
// A request that waited too long ends without moving; a message marked important since the request stays.
$expired = $inbox(2301)->moveMessage($ownIds[10], 'archive', $token());
$important = $inbox(2301)->moveMessage($ownIds[11], 'archive', $token());
$db->update('mailmove', ['created' => gmdate('Y-m-d H:i:s', time() - Mail_Service_Move::EXPIRY - 60)], ['id = ?' => $expired['job']]);
$db->update('mailmessage', ['mark' => 'important', 'markby' => 2301, 'marked' => gmdate('Y-m-d H:i:s', time() + 1)], ['id = ?' => $ownIds[11]]);
imapControl(['op' => 'reset']);
$inbox(2301)->moveNow($own);
check($items($expired['job']) == [$ownIds[10] => 'remaining/expired'] && $items($important['job']) == [$ownIds[11] => 'remaining/changed'] && $moves() === [], 'Expired and since marked important: nothing moved');
$db->update('mailmessage', ['mark' => null, 'markby' => null, 'marked' => null], ['id = ?' => $ownIds[11]]);
// "Behalten" since the request ("Zum Aufräumen", Inbox::flag()): the message stays too.
$kept = $inbox(2301)->moveMessage($ownIds[11], 'archive', $token());
$db->update('mailmessage', ['mark' => 'keep', 'markby' => 2301, 'marked' => gmdate('Y-m-d H:i:s', time() + 1)], ['id = ?' => $ownIds[11]]);
imapControl(['op' => 'reset']);
$inbox(2301)->moveNow($own);
check($items($kept['job']) == [$ownIds[11] => 'remaining/changed'] && $moves() === [], 'Kept since the request: nothing moved');
$db->update('mailmessage', ['mark' => null, 'markby' => null, 'marked' => null], ['id = ?' => $ownIds[11]]);
check((int)$db->fetchOne("SELECT COUNT(*) FROM mailmove WHERE state = 'queued'") === 0, 'No request left waiting');

// --- Cost: no AI call, no message opened -------------------------------------------------------------------------------------
check($usage() === $usageBefore && $teamUsage === $usageBefore, 'No AI call for any move');
$measure['messages_to_open'] = 0;
$measure['ai_calls'] = $usage() - $usageBefore;
$measure['commands_per_list'] = 'login, SELECT of the source folder, one UID MOVE per 200 messages; comparison (EXAMINE, FETCH, SEARCH) only for messages without a reported location';

// --- Each command checked again: rights, marks, UIDs, UIDVALIDITY between two commands; the bound list; roles -----------
// A connection whose hooks change the world right before a query of the move runs, e.g. before the check of the right
// that precedes every further command.
final class MoveHookDb extends Zend_Db_Adapter_Pdo_Mysql
{
	public array $hooks = [];
	private array $seen = [];
	public function query($sql, $bind = [])
	{
		$text = (string)$sql;
		foreach ($this->hooks as $index => [$pattern, $nth, $run]) {
			if (!preg_match($pattern, $text)) continue;
			$this->seen[$index] = ($this->seen[$index] ?? 0) + 1;
			if ($this->seen[$index] === $nth) $run();
		}
		return parent::query($sql, $bind);
	}
}
$hooked = static function (array $hooks) use ($db): MoveHookDb { $adapter = new MoveHookDb($db->getConfig()); $adapter->hooks = $hooks; return $adapter; };
$beforeCommand = static fn(int $nth, callable $run) => ['/JOIN mailboxuser mu ON mu\.clientid = b\.clientid/', $nth, $run];
$batches = static fn() => array_map(static fn($command) => array_map('intval', explode(',', explode(' ', $command)[2])), array_values($moves()));
$configure(['move' => true]);
$db->update('mailbox', ['aimode' => 'off'], ['id = ?' => $team]);

// The ids themselves bind "all pages": {12,15,19} and {13,14,19} agree in number, largest id, sum and XOR of CRC32, so the
// former digest could not tell them apart; a swap of this kind within a list refuses the move.
check(count([12, 15, 19]) === count([13, 14, 19]) && max([12, 15, 19]) === max([13, 14, 19]) && array_sum([12, 15, 19]) === array_sum([13, 14, 19])
	&& (crc32('12') ^ crc32('15') ^ crc32('19')) === (crc32('13') ^ crc32('14') ^ crc32('19')), 'The former digest collides for these sets');
// For ids of the same length CRC32 is affine, so the XOR of two checksums depends on the XOR of the digits only: ids ending
// in 2 and 5 and ids ending in 3 and 4 of the same decade (like 12, 15 and 13, 14) collide in every former component.
imapControl(['op' => 'generate', 'mailbox' => 'move', 'prefix' => 'Swap', 'count' => 14]);
$sync($own);
$swap = array_map('intval', $db->fetchCol("SELECT id FROM mailmessage WHERE mailboxid = ? AND subject LIKE 'Swap %' ORDER BY id", [$own]));
check(count($swap) === 14 && $swap[13] - $swap[0] === 13, 'Consecutive ids for the swap');
$at = array_search(2, array_map(static fn($id) => $id % 10, array_slice($swap, 0, 10)), true);
[$setA, $setB] = [[$swap[$at], $swap[$at + 3], $swap[13]], [$swap[$at + 1], $swap[$at + 2], $swap[13]]];
$former = static fn(array $ids) => [count($ids), max($ids), array_sum($ids), array_reduce($ids, static fn($carry, $id) => $carry ^ crc32((string)$id), 0)];
check($former($setA) === $former($setB), 'These sets collide in number, bound, sum and checksum: ' . json_encode([$setA, $setB]));
$swapFilter = Mail_Model_Inbox::filter(['q' => 'Swap']);
$shape = static fn(array $listed) => $db->query('UPDATE mailmessage SET serverremoved = IF(id IN (' . implode(',', $listed) . '), NULL, UTC_TIMESTAMP()) WHERE id IN (' . implode(',', $swap) . ')');
$shape($setA);
$offerA = $offer(2301, $own, $swapFilter);
$shape($setB);
$offerB = $offer(2301, $own, $swapFilter);
check($offerA['count'] === 3 && $offerB['count'] === 3 && $offerA['upto'] === $offerB['upto'] && $offerA['digest'] !== $offerB['digest'], 'Same former components: other digest');
imapControl(['op' => 'reset']);
$jobsBefore = (int)$db->fetchOne('SELECT COUNT(*) FROM mailmove');
check(fails(fn() => $start(2301, $own, ['target' => 'archive', 'all' => true, 'upto' => $offerA['upto'], 'digest' => $offerA['digest']], $swapFilter)) === 'MAIL_MOVE_CHANGED/0'
	&& (int)$db->fetchOne('SELECT COUNT(*) FROM mailmove') === $jobsBefore && !$commands(), 'Swapped list: nothing requested, nothing sent');
$shape($swap);

// Shared mailbox, 263 messages: the right is withdrawn after the first command; the next one is never sent, undo after granting again.
imapControl(['op' => 'generate', 'mailbox' => 'moveshared', 'prefix' => 'Big', 'count' => 250]);
check($sync($team)['status'] === 'ok', 'Shared mailbox retrieved');
$teamAll = $offer(2308, $team);
$teamJob = $start(2308, $team, ['target' => 'archive', 'all' => true, 'upto' => $teamAll['upto'], 'digest' => $teamAll['digest'], 'token' => $teamToken = $token()]);
check($teamAll['count'] === 263 && $start(2308, $team, ['target' => 'archive', 'all' => true, 'upto' => $teamAll['upto'], 'digest' => $teamAll['digest'], 'token' => $teamToken]) === $teamJob, 'Double click on all: one request for 263');
imapControl(['op' => 'reset']);
check(!Mail_Service_Move::now($db, 2, $team) && !$commands() && $db->fetchOne('SELECT state FROM mailmove WHERE id = ?', [$teamJob['job']]) === 'queued', 'Another tenant executes nothing of this mailbox');
check(Mail_Service_Move::now($hooked([$beforeCommand(2, static function () use ($team) { mailActor(2306, 1, 1); (new Mail_Service_Mailbox())->moving($team, 2308, false); })]), 1, $team), 'Executed');
$teamItems = array_count_values($items($teamJob['job']));
check($teamItems == ['moved' => 200, 'remaining/denied' => 63] && count($moves()) === 1 && count($uids('moveshared', 'Archiv')) === 200 && !$unsafe(), 'Withdrawn between two commands: one command only, the rest stays: ' . json_encode([$teamItems, $moves()]));
mailActor(2306, 1, 1);
(new Mail_Service_Mailbox())->moving($team, 2308, true);
imapControl(['op' => 'reset']);
$teamUndo = $inbox(2308)->moveBack($teamJob['job'], $token());
$inbox(2308)->moveNow($team);
check($result(2308, $teamUndo['job'])['moved'] === 200 && $uids('moveshared', 'Archiv') === [] && count($uids('moveshared')) === 263 && count($moves()) === 1, 'Undo after granting again');
check($sync($team)['status'] === 'ok' && $count($team) === 263, 'No new arrival after the undo');

// Own mailbox, all of the INBOX: between the commands one message is marked important and one gets another UID locally (the
// retrieval found it elsewhere); both and one marked before the third command stay, the rest is moved, no UID twice.
$all = $offer(2301, $own);
$ownJob = $start(2301, $own, ['target' => 'archive', 'all' => true, 'upto' => $all['upto'], 'digest' => $all['digest']]);
$ownItems = array_keys($items($ownJob['job']));
check(count($ownItems) === $all['count'] && $all['count'] > 400, 'Job over three commands: ' . $all['count']);
[$marked, $reUid, $markedLater, $linkedLater, $followLater, $replyLater, $urgentLater] = [$ownItems[250], $ownItems[260], $ownItems[410], $ownItems[300], $ownItems[420], $ownItems[310], $ownItems[430]];
$reUidBefore = (int)$message($reUid)['uid'];
$uidOf = array_map('intval', $db->fetchPairs('SELECT mailmessageid, uid FROM mailmoveitem WHERE moveid = ?', [$ownJob['job']]));
$mark = static fn(int $id) => $db->update('mailmessage', ['mark' => 'important', 'markby' => 2301, 'marked' => gmdate('Y-m-d H:i:s')], ['id = ?' => $id]);
imapControl(['op' => 'reset']);
// Between the commands too: one assigned to an ERP record and one checked by the AI asking for a reply before the second, one
// given a follow-up and one checked urgent before the third (protected, VM-60: also over all pages and in part done).
$now2 = static fn() => gmdate('Y-m-d H:i:s');
check(Mail_Service_Move::now($hooked([$beforeCommand(2, static function () use ($mark, $marked, $reUid, $reUidBefore, $linkedLater, $replyLater, $checked, $now2, $db) { $mark($marked); $db->update('mailmessage', ['uid' => $reUidBefore + 100000], ['id = ?' => $reUid]);
		$db->insert('mailmessagelink', ['clientid' => 1, 'mailmessageid' => $linkedLater, 'targettype' => 'contact', 'targetclientid' => 1, 'targetid' => 1, 'created' => $now2(), 'createdby' => 2301]);
		$checked($replyLater, $now2(), 'Sonstiges', 'normal', '', 'ja'); }),
	$beforeCommand(3, static function () use ($mark, $markedLater, $followLater, $urgentLater, $checked, $own, $now2, $db) { $mark($markedLater); $checked($urgentLater, $now2(), 'Sonstiges', 'dringend');
		$db->insert('mailfollow', ['clientid' => 1, 'mailboxid' => $own, 'mailmessageid' => $followLater, 'userid' => 2301, 'followup' => '2027-01-12', 'changedby' => 2301, 'changed' => $now2()]); })]), 1, $own), 'Executed');
$ownResult = $items($ownJob['job']);
$sent = $batches();
check(array_count_values($ownResult) == ['moved' => count($ownItems) - 7, 'remaining/changed' => 3, 'remaining/protected' => 4] && $ownResult[$marked] === 'remaining/changed' && $ownResult[$reUid] === 'remaining/changed' && $ownResult[$markedLater] === 'remaining/changed'
	&& $ownResult[$linkedLater] === 'remaining/protected' && $ownResult[$followLater] === 'remaining/protected' && $ownResult[$replyLater] === 'remaining/protected' && $ownResult[$urgentLater] === 'remaining/protected', 'Marked, changed and protected messages stay: ' . json_encode(array_count_values($ownResult)));
check(count($sent) === 3 && max(array_map('count', $sent)) <= 200 && count(array_merge(...$sent)) === count($ownItems) - 7 && count(array_unique(array_merge(...$sent))) === count($ownItems) - 7
	&& !array_intersect([$uidOf[$marked], $uidOf[$reUid], $uidOf[$markedLater], $uidOf[$linkedLater], $uidOf[$followLater], $uidOf[$replyLater], $uidOf[$urgentLater]], array_merge(...$sent)) && !$unsafe(), 'Commands sent: the UIDs of moved messages only, each once, none deleted');
check(in_array($reUidBefore, $uids('move'), true) && in_array($uidOf[$marked], $uids('move'), true) && in_array($uidOf[$linkedLater], $uids('move'), true) && in_array($uidOf[$replyLater], $uids('move'), true) && count($uids('move', 'Archive')) === count($ownItems) - 7, 'Server: the seven stay in the INBOX');
$db->delete('mailmessagelink', ['mailmessageid = ?' => $linkedLater]);
$db->delete('mailfollow', ['mailmessageid = ?' => $followLater]);
$db->delete('mailai', ['mailmessageid IN (?)' => [$replyLater, $urgentLater]]);
$db->update('mailmessage', ['uid' => $reUidBefore], ['id = ?' => $reUid]);
$db->update('mailmessage', ['mark' => null, 'markby' => null, 'marked' => null], ['id IN (?)' => [$marked, $markedLater]]);
imapControl(['op' => 'reset']);
$ownUndo = $inbox(2301)->moveBack($ownJob['job'], $token());
$inbox(2301)->moveNow($own);
check($result(2301, $ownUndo['job'])['moved'] === count($ownItems) - 7 && $uids('move', 'Archive') === [] && count($uids('move')) === count($ownItems) && count($moves()) === 3, 'Undo of the moved ones');

// Interrupted comparison: the server gives no locations; the first message was moved elsewhere by another client (unclear),
// two are found, then time runs out: what was found stays, the others stay sent and are compared by the next run, never sent again.
$six = array_slice(array_map('intval', $db->fetchCol("SELECT id FROM mailmessage WHERE mailboxid = ? AND folder = 'INBOX' AND serverremoved IS NULL ORDER BY id", [$own])), 0, 6);
$slow = $start(2301, $own, ['target' => 'archive', 'picked' => $six]);
imapControl(['op' => 'move', 'mailbox' => 'move', 'from' => 'INBOX', 'to' => 'Junk', 'uid' => (int)$message($six[0])['uid']]);
imapControl(['op' => 'reset']);
$configure(['move' => true, 'move_nouid' => true]);
$deadline = microtime(true) + 11;
$box = $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$own]);
$imap = DEEC_Mail_Imap::open((string)$box['imaphost'], (int)$box['imapport'], (string)$box['imapsecurity'], ['deadline' => $deadline]);
$imap->login((string)$box['imapuser'], Mail_Service_Account::password($db, $box));
(new Mail_Service_Move($hooked([['/^UPDATE `mailmoveitem` SET `state` = \?, `reason` = \?, `targetvalidity`/', 2, static function () use ($deadline) { while (microtime(true) <= $deadline - 5) usleep(100000); }]])))->run($imap, $box, $deadline);
$imap->logout();
unset($imap);
$configure(['move' => true]);
$slowItems = $items($slow['job']);
check($slowItems == [$six[0] => 'unclear/gone', $six[1] => 'moved', $six[2] => 'moved', $six[3] => 'sent', $six[4] => 'sent', $six[5] => 'sent'] && $result(2301, $slow['job'])['waiting'] === 3,
	'Out of time: found and unclear kept, the rest waits for comparison: ' . json_encode($slowItems));
$inbox(2301)->moveNow($own);
check(array_count_values($items($slow['job'])) == ['unclear/gone' => 1, 'moved' => 5] && count($moves()) === 1 && $db->fetchOne('SELECT state FROM mailmove WHERE id = ?', [$slow['job']]) === 'done', 'The next run compares the rest: one command only');
$sync($own);

// Three folders of one role: none of them is a target.
imapControl(['op' => 'folders', 'mailbox' => 'moveother', 'folders' => [['name' => 'INBOX'], ['name' => 'Archive', 'attributes' => ['\\Archive']], ['name' => 'Archive2', 'attributes' => ['\\Archive']], ['name' => 'Old', 'attributes' => ['\\Archive']], ['name' => 'Trash', 'attributes' => ['\\Trash']]]]);
$sync($other);
// A message the server still holds in the INBOX (the moves of all inboxes above moved some of $otherIds and back).
$inInbox = (int)$db->fetchOne("SELECT id FROM mailmessage WHERE mailboxid = ? AND folder = 'INBOX' AND uid IS NOT NULL AND serverremoved IS NULL AND serverdeleted IS NULL ORDER BY id", [$other]);
$archived = fails(fn() => $inbox(2301)->moveMessage($inInbox, 'archive', $token()));
check(array_keys(Mail_Service_Move::targets($db, 1, $other)) === ['inbox', 'trash'] && !in_array('archive', $offer(2301, $other)['targets'], true) && $archived === 'MAIL_NOT_FOUND/404',
	'Three archive folders: no archive target: ' . json_encode([Mail_Service_Move::targets($db, 1, $other), $offer(2301, $other)['targets'], $archived]));
imapControl(['op' => 'folders', 'mailbox' => 'moveother', 'folders' => array_values(array_filter($standard, static fn($f) => $f['name'] !== 'Junk'))]);
$sync($other);
check(isset(Mail_Service_Move::targets($db, 1, $other)['archive']), 'One archive folder again: offered');

// UIDVALIDITY of the source changes after the first command (seen when it is opened again): nothing more is sent.
$all = $offer(2301, $own);
$validityJob = $start(2301, $own, ['target' => 'archive', 'all' => true, 'upto' => $all['upto'], 'digest' => $all['digest']]);
imapControl(['op' => 'reset']);
Mail_Service_Move::now($hooked([$beforeCommand(2, static fn() => imapControl(['op' => 'uidvalidity', 'mailbox' => 'move', 'value' => 99]))]), 1, $own);
check(array_count_values($items($validityJob['job'])) == ['moved' => 200, 'remaining/changed' => $all['count'] - 200] && count($moves()) === 1 && count($uids('move', 'Archive')) >= 200
	&& preg_grep('/^SELECT "INBOX"/', $commands()) && !$unsafe(), 'Changed UIDVALIDITY after reopening: one command only: ' . json_encode(array_count_values($items($validityJob['job']))));
$measure['checked_commands'] = ['shared_263' => 1, 'own_all' => count($sent), 'uidvalidity' => 1];

foreach (['mailai', 'mailaiusage', 'mailaiaccess'] as $table) $db->query("DELETE FROM $table");
foreach ($access as $row) $db->insert('mailaiaccess', $row);
$db->update('mailbox', ['aimode' => 'off'], ['id IN (?)' => [$own, $team, $other]]);
file_put_contents($ini, $original);
Mail_Service_Ai::reset();
$configure();
echo json_encode($measure, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
echo "PASS: $checks move checks\n";
