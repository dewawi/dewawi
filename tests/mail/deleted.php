<?php

// Messages another mail program marked \Deleted on the server without expunging them (M-02d-3a, migration 1.2.2-1.3.0/002):
// the worker finds the mark with a read-only UID SEARCH DELETED under EXAMINE and records it per tenant, mailbox, folder
// and UIDVALIDITY (mailmessage.serverdeleted, mailfolder.deletedsync); lists, counters, search, open matters, the AI
// selection and moves treat such messages like removed ones, the direct view stays for members, nothing of the message
// (assignments, marks, work state) is lost and it returns once the mark is removed. Personal and shared mailboxes, a
// foreign tenant with the same folder names and UIDs, a user without access, a move to another mailbox by another client
// (Thunderbird), refused, broken and dropped searches, a failure inside the transaction, a changed UIDVALIDITY, a missing
// UIDNEXT, an expunge after the mark and a move requested before the mark. The server sees no STORE \Deleted, EXPUNGE,
// CLOSE or UNSELECT. Synthetic data only; nothing reaches a network.
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/imap_helpers.php';
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
function fails(callable $run): string { try { $run(); return 'none'; } catch (Throwable $e) { return get_class($e) . ':' . $e->getMessage() . '/' . $e->getCode(); } }

// --- The command list: the search is the only addition; deleting, expunging and closing stay impossible ---------------
check(DEEC_Mail_Imap::allowed('UID SEARCH DELETED'), 'The read-only search for \Deleted is allowed');
foreach (['UID STORE 4 +FLAGS.SILENT (\Deleted)', 'UID STORE 4 +FLAGS (\Deleted)', 'UID STORE 4 -FLAGS.SILENT (\Deleted)', 'STORE 1 +FLAGS (\Deleted)', 'EXPUNGE', 'UID EXPUNGE 4', 'CLOSE', 'UNSELECT',
	'UID SEARCH DELETED UID 1:*', 'UID SEARCH UNDELETED', 'SEARCH DELETED', 'UID SEARCH DELETED ALL'] as $command) {
	check(!DEEC_Mail_Imap::allowed($command), 'Never sent: ' . $command);
}
// Only in a folder opened with EXAMINE: after SELECT (or with no folder open) the client refuses before sending anything.
$client = (new ReflectionClass(DEEC_Mail_Imap::class))->newInstanceWithoutConstructor();
$opened = new ReflectionProperty(DEEC_Mail_Imap::class, 'opened');
foreach (['SELECT', null] as $mode) {
	$opened->setValue($client, $mode);
	check(str_starts_with(fails(static fn() => $client->deleted()), 'LogicException:'), 'No deleted search outside EXAMINE: ' . var_export($mode, true));
}

$db = Mail_Model_Database::adapter();
$ports = $fixture['ports'];
$accounts = $fixture['accounts'];
$now = gmdate('Y-m-d H:i:s');
$zone = new DateTimeZone('Europe/Berlin');
// 4801 owns the personal mailbox "Delown" and is a member of the shared "Delteam" with 4802; 4803 is a user of tenant 1
// without membership; 4804 owns "Delforeign" in tenant 2 (same folder names and UIDs as the others).
foreach ([4801 => 1, 4802 => 1, 4803 => 1, 4804 => 2] as $id => $tenant) $db->insert('user', ['id' => $id, 'name' => 'Deleted user ' . $id, 'password' => 'fixture', 'clientid' => $tenant, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$mailbox = static function (string $account, int $tenant, string $type, ?int $owner, array $members) use ($db, $now, $ports, $accounts): int {
	$db->insert('mailbox', ['clientid' => $tenant, 'name' => ucfirst($account), 'address' => $account . '@mail.test', 'created' => $now, 'type' => $type, 'owneruserid' => $owner, 'imaphost' => 'mail.test',
		'imapport' => $ports['main'], 'imapsecurity' => 'tls', 'imapuser' => $accounts[$account]['user'], 'credentialsource' => 'imap', 'syncenabled' => 1, 'aimode' => 'off']);
	$id = (int)$db->lastInsertId();
	$db->update('mailbox', DEEC_Mail_Credentials::encrypt($db, $tenant, $id, $accounts[$account]['password']), ['id = ?' => $id]);
	$row = $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$id]);
	$db->update('mailbox', ['authfingerprint' => Mail_Service_Account::fingerprint($row, 'imap', Mail_Service_Account::own($row))], ['id = ?' => $id]);
	foreach ($members as $user => [$canWork, $canMove]) $db->insert('mailboxuser', ['clientid' => $tenant, 'mailboxid' => $id, 'userid' => $user, 'canwork' => $canWork, 'canmove' => $canMove, 'created' => $now]);
	return $id;
};
imapControl(['op' => 'reset']);
imapControl(['op' => 'folders', 'mailbox' => 'delown', 'folders' => [['name' => 'INBOX'], ['name' => 'Sent', 'attributes' => ['\\Sent']], ['name' => 'Archive', 'attributes' => ['\\Archive']]]]);
imapControl(['op' => 'folders', 'mailbox' => 'delteam', 'folders' => [['name' => 'INBOX'], ['name' => 'Kunden']]]);
imapControl(['op' => 'folders', 'mailbox' => 'delforeign', 'folders' => [['name' => 'INBOX']]]);
$configure = static fn(array $flags = []) => imapControl(['op' => 'configure', 'listener' => 'main', 'flags' => ['move' => true] + $flags]);
$configure();
$own = $mailbox('delown', 1, 'personal', 4801, [4801 => [0, 0]]);
$team = $mailbox('delteam', 1, 'shared', null, [4801 => [1, 1], 4802 => [1, 1]]);
$foreign = $mailbox('delforeign', 2, 'personal', 4804, [4804 => [0, 0]]);
foreach (['delown' => 'Own', 'delteam' => 'Team', 'delforeign' => 'Foreign'] as $account => $prefix) imapControl(['op' => 'generate', 'mailbox' => $account, 'prefix' => $prefix, 'count' => 6]);
// The case of Z-32: a request with its replies, all with the number; one more mentions it only in the text.
$raw = static fn(string $subject, string $body, string $id) => "From: Kunde <kunde@kunde.test>\r\nTo: delown@mail.test\r\nSubject: $subject\r\nMessage-ID: <$id@kunde.test>\r\nDate: Tue, 15 Dec 2026 09:21:00 +0000\r\n\r\n$body\r\n";
$case = [];
foreach ([['Angebot für 2625', 'Bitte um ein Angebot.'], ['Re: Angebot für 2625', 'Danke.'], ['AW: Angebot für 2625', 'Rückfrage zur Menge.'], ['Re: AW: Angebot für 2625', 'Passt so.'], ['Rückfrage', 'Zu Ihrer Anfrage 2625 noch eine Frage.']] as $number => [$subject, $body]) {
	$case[] = imapControl(['op' => 'add', 'mailbox' => 'delown', 'data' => $raw($subject, $body, 'case-' . $number)])['uid'];
}
check($case === [7, 8, 9, 10, 11], 'Case messages follow the generated ones: ' . json_encode($case));

$sync = static function (int $box, int $tenant = 1, ?Mail_Service_Sync $service = null) use ($db): array {
	$db->update('mailbox', ['syncrequested' => gmdate('Y-m-d H:i:s'), 'nextattempt' => null], ['id = ?' => $box]);
	return ($service ?? new Mail_Service_Sync($db))->run($tenant, $box, microtime(true) + 60);
};
$id = static fn(int $box, int $uid, string $folder = 'INBOX') => (int)$db->fetchOne('SELECT id FROM mailmessage WHERE mailboxid = ? AND folder = ? AND uid = ?', [$box, $folder, $uid]);
$marked = static fn(int $box) => array_map('intval', $db->fetchCol('SELECT uid FROM mailmessage WHERE mailboxid = ? AND serverdeleted IS NOT NULL ORDER BY uid', [$box]));
$checked = static fn(int $box, string $folder = 'INBOX') => $db->fetchOne('SELECT deletedsync FROM mailfolder WHERE mailboxid = ? AND name = ?', [$box, $folder]);
$flag = static fn(string $account, array $uids, bool $set = true, string $folder = 'INBOX') => imapControl(['op' => 'flag', 'mailbox' => $account, 'folder' => $folder, 'uids' => $uids, 'flag' => '\\Deleted', 'set' => $set]);
$inbox = static function (int $user, int $tenant = 1): Mail_Model_Inbox { mailActor($user, $tenant); return new Mail_Model_Inbox(); };
$listed = static fn(int $user, ?int $box, array $filter = []) => array_map('intval', array_column($inbox($user)->messages($box, 1, Mail_Model_Inbox::filter($filter), $zone)['rows'], 'id'));
$total = static fn(int $user, ?int $box, array $filter = []) => (int)$inbox($user)->messages($box, 1, Mail_Model_Inbox::filter($filter), $zone)['total'];
$unread = static fn(int $user, int $box) => (int)($inbox($user)->unread()[$box]['INBOX'] ?? 0);
$unknown = fails(static fn() => $inbox(4801)->message(999999));

// --- First retrieval after the update: every folder is checked in full, nothing is marked ----------------------------
foreach ([[$own, 1], [$team, 1], [$foreign, 2]] as [$box, $tenant]) check($sync($box, $tenant)['status'] === 'ok', 'Retrieved: ' . $box);
check(count($db->fetchCol('SELECT id FROM mailmessage WHERE mailboxid = ?', [$own])) === 11 && $checked($own) !== null && $checked($team) !== null && $checked($foreign) !== null && $marked($own) === [] && $marked($team) === [],
	'Before the first mark every INBOX is checked (deletedsync set) and nothing is marked');
check($checked($own, 'Archive') !== null && $checked($team, 'Kunden') === null, 'A retrieved folder is checked too; a shared folder that is not retrieved stays unknown');
$state = imapControl(['op' => 'state']);
check($state['searches'] !== [] && !array_filter($state['searches'], static fn(array $search) => !$search['readonly']) && $state['violations'] === [], 'Every deleted search ran under EXAMINE: ' . json_encode($state['searches']));

// --- A mark in the personal mailbox touches only its location -----------------------------------------------------
$teamBefore = $checked($team);
$foreignBefore = $checked($foreign);
$visibleBefore = $total(4801, $own);
$unreadBefore = $unread(4801, $own);
$link = $id($own, 2);
$db->insert('mailmessagelink', ['clientid' => 1, 'mailmessageid' => $link, 'targettype' => 'contact', 'targetclientid' => 1, 'targetid' => 77, 'created' => $now, 'createdby' => 4801]);
$db->update('mailmessage', ['mark' => 'important', 'markby' => 4801, 'marked' => $now], ['id = ?' => $link]);
$assigned = static fn(int $user) => (int)$inbox($user)->assigned('m.id = ' . $link, $zone, 3)['total'];
check($assigned(4801) === 1, 'The assigned message is an open matter (contact overview, process context) before the mark');
$flag('delown', [2]);
$sync($own);
check($marked($own) === [2] && $marked($team) === [] && $marked($foreign) === [] && $checked($team) === $teamBefore && $checked($foreign) === $foreignBefore,
	'Only the marked location of this tenant, mailbox and folder is marked; the same UID elsewhere and the foreign tenant stay unchanged');
check(!in_array($link, $listed(4801, $own), true) && $total(4801, $own) === $visibleBefore - 1 && $unread(4801, $own) === $unreadBefore - 1 && $assigned(4801) === 0 && !in_array($link, $listed(4801, null), true),
	'Hidden from the list, the combined list, the unread count and the open matters');
check(in_array($link, $listed(4801, $own, ['removed' => '1']), true), 'Shown with "include messages deleted on the server"');
$message = $inbox(4801)->message($link);
check($message['serverdeleted'] !== null && $message['serverremoved'] === null && $message['mark'] === 'important' && (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessagelink WHERE mailmessageid = ?', [$link]) === 1,
	'The owner still opens it directly; its mark and assignment are kept');
check(fails(static fn() => $inbox(4803)->message($link)) === $unknown && fails(static fn() => $inbox(4804, 2)->message($link)) === $unknown && fails(static fn() => $inbox(4802)->message($link)) === $unknown,
	'A user without access, another tenant and a member of another mailbox get the answer of an unknown message');

// --- A mark in the shared mailbox: hidden for every member, the direct view stays for members -----------------------
$shared = $id($team, 3);
$flag('delteam', [3]);
$sync($team);
check($marked($team) === [3] && $marked($own) === [2], 'The shared mark touches only the shared location');
foreach ([4801, 4802] as $member) {
	check(!in_array($shared, $listed($member, $team), true) && (int)$inbox($member)->message($shared)['id'] === $shared, 'Member ' . $member . ': hidden from the list, opened directly');
}
check(fails(static fn() => $inbox(4803)->message($shared)) === $unknown && fails(static fn() => $inbox(4804, 2)->message($shared)) === $unknown, 'No hint of the shared message for outsiders');
// The AI never checks a message marked for deletion automatically.
$db->update('mailbox', ['aimode' => 'auto'], ['id = ?' => $team]);
$db->update('mailmessage', ['workstate' => 'open'], ['id = ?' => $shared]);
$db->insert('mailai', ['clientid' => 1, 'mailboxid' => $team, 'mailmessageid' => $shared, 'rawsha256' => $db->fetchOne('SELECT rawsha256 FROM mailmessage WHERE id = ?', [$shared]), 'origin' => 'auto', 'state' => 'waiting', 'created' => $now, 'requested' => $now]);
$refused = new ReflectionMethod(Mail_Service_AiWorker::class, 'refused');
$job = static fn() => $db->fetchRow('SELECT * FROM mailai WHERE mailmessageid = ?', [$shared]);
check($refused->invoke(new Mail_Service_AiWorker($db), $job(), 'waiting') === 'removed', 'An automatic AI check of a marked message is dropped as removed');

// --- The mark removed in the other program: the message returns with everything it had ------------------------------
$flag('delown', [2], false);
$sync($own);
check($marked($own) === [] && in_array($link, $listed(4801, $own), true) && $assigned(4801) === 1 && $inbox(4801)->message($link)['mark'] === 'important', 'Undeleted elsewhere: listed again, open matter again, mark kept');
$flag('delteam', [3], false);
$sync($team);
check($marked($team) === [] && $refused->invoke(new Mail_Service_AiWorker($db), $job(), 'waiting') !== 'removed', 'Undeleted in the shared mailbox: the AI check may run again');
$db->delete('mailai', ['mailmessageid = ?' => $shared]);
$db->update('mailbox', ['aimode' => 'off'], ['id = ?' => $team]);

// --- Refused, broken and dropped searches and a failing transaction change nothing ----------------------------------
$flag('delown', [4]);
$before = $checked($own);
foreach (['deleted_no', 'deleted_bad', 'deleted_drop'] as $fault) {
	$configure([$fault => true]);
	$result = $sync($own);
	check($marked($own) === [] && $checked($own) === $before, 'Nothing marked and the time of the last check kept: ' . $fault . ' ' . json_encode($result));
}
$configure();
$failing = new class($db) extends Mail_Service_Sync { protected function checking(): void { throw new RuntimeException('injected'); } };
$sync($own, 1, $failing);
check($marked($own) === [] && $checked($own) === $before, 'A failure inside the transaction writes nothing');
sleep(1);
$sync($own);
check($marked($own) === [4] && $checked($own) > $before, 'The next regular retrieval marks it and records the check');

// --- Without UIDNEXT nothing is cleared and the time stays; with it the mark is cleared again ------------------------
$flag('delown', [4], false);
$flag('delown', [5]);
$before = $checked($own);
$configure(['no_uidnext' => true]);
$sync($own);
check($marked($own) === [4, 5] && $checked($own) === $before, 'Without UIDNEXT: new marks are recorded, none is cleared, the time stays');
$configure();
$sync($own);
check($marked($own) === [5], 'With UIDNEXT again the stale mark is cleared');

// --- An expunge after the mark: removed wins, the stored copy stays ---------------------------------------------------
$expunged = $id($own, 5);
imapControl(['op' => 'expunge', 'mailbox' => 'delown', 'uid' => 5]);
$sync($own);
$row = $db->fetchRow('SELECT serverremoved, serverdeleted FROM mailmessage WHERE id = ?', [$expunged]);
check($row['serverremoved'] !== null && $row['serverdeleted'] !== null && $inbox(4801)->message($expunged)['serverremoved'] !== null && in_array($expunged, $listed(4801, $own, ['removed' => '1']), true),
	'Expunged later: marked as removed (shown with removed messages), the copy and its earlier mark are kept');

// --- Z-32: four of the five messages with the number were moved by Thunderbird (marked, not expunged) ----------------
$flag('delown', [8, 9, 10, 11]);
$sync($own);
$hits = static fn(array $filter = []) => array_map(static fn(int $message) => (int)$db->fetchOne('SELECT uid FROM mailmessage WHERE id = ?', [$message]), $listed(4801, $own, ['q' => '2625'] + $filter));
check($hits() === [7] && count($hits(['removed' => '1'])) === 5, 'Search in the INBOX: only the message still there; all five with removed messages: ' . json_encode([$hits(), $hits(['removed' => '1'])]));

// --- A move to another mailbox by another program: the source is marked, the copy is a message of its own ------------
$source = $id($own, 7);
$db->insert('mailmessagelink', ['clientid' => 1, 'mailmessageid' => $source, 'targettype' => 'contact', 'targetclientid' => 1, 'targetid' => 78, 'created' => $now, 'createdby' => 4801]);
imapControl(['op' => 'add', 'mailbox' => 'delteam', 'folder' => 'Kunden', 'data' => $raw('Angebot für 2625', 'Bitte um ein Angebot.', 'case-0')]);
$flag('delown', [7]);
$sync($own);
$sync($team);
check(in_array(7, $marked($own), true) && (int)$db->fetchOne("SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND folder = 'Kunden'", [$team]) === 0, 'Source marked; the shared customer folder is not retrieved without being enabled');
$db->update('mailfolder', ['syncenabled' => 1], ['mailboxid = ?' => $team, 'name = ?' => 'Kunden']);
$sync($team);
$copy = $id($team, 1, 'Kunden');
check($copy > 0 && $copy !== $source && (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessagelink WHERE mailmessageid = ?', [$copy]) === 0 && (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessagelink WHERE mailmessageid = ?', [$source]) === 1
	&& (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessagesource WHERE mailmessageid = ? AND mailboxid <> ?', [$source, $own]) === 0 && $checked($team, 'Kunden') !== null,
	'The copy is a new message of the shared mailbox; the source keeps its assignment; nothing is merged across mailboxes');
check((int)$inbox(4802)->message($copy)['id'] === $copy && fails(static fn() => $inbox(4802)->message($source)) === $unknown && !in_array($source, $listed(4801, $own), true), 'The shared member sees the copy, never the personal source');

// --- Moves: never of a marked message, also when the mark arrives after the request ---------------------------------
$token = static fn() => bin2hex(random_bytes(16));
check(fails(static fn() => $inbox(4801)->moveMessage($id($own, 8), 'archive', $token())) === 'DomainException:MAIL_MOVE_DELETED/0', 'A marked message is not moved, with its own reason');
$pending = $id($own, 1);
$moves = count(imapControl(['op' => 'state'])['moves']);
$job = $inbox(4801)->moveMessage($pending, 'archive', $token());
$db->update('mailmessage', ['serverdeleted' => gmdate('Y-m-d H:i:s')], ['id = ?' => $pending]);
$inbox(4801)->moveNow($own);
check($db->fetchRow('SELECT state, reason FROM mailmoveitem WHERE mailmessageid = ?', [$pending]) == ['state' => 'remaining', 'reason' => 'changed'] && count(imapControl(['op' => 'state'])['moves']) === $moves,
	'Marked between request and execution: the item stays remaining (changed), no MOVE reaches the server');
$db->update('mailmessage', ['serverdeleted' => null], ['id = ?' => $pending]);
// The message page offers no target, a ticked selection with a marked message moves nothing (a list with removed messages offers no move at all).
$marked8 = $id($own, 8);
$jobs = (int)$db->fetchOne('SELECT COUNT(*) FROM mailmove');
$select = static fn(array $picked, array $filter) => fails(static fn() => $inbox(4801)->moveStart($own, null, Mail_Model_Inbox::filter($filter), $zone, ['target' => 'archive', 'token' => $token(), 'all' => false, 'upto' => 0, 'digest' => '', 'shown' => $picked, 'picked' => $picked]));
check($inbox(4801)->moveTargets($inbox(4801)->message($marked8))['targets'] === [] && $inbox(4801)->moveTargets($inbox(4801)->message($pending))['targets'] !== []
	&& $select([$marked8], []) === 'DomainException:MAIL_MOVE_CHANGED/0' && $select([$marked8, $pending], []) === 'DomainException:MAIL_MOVE_CHANGED/0'
	&& $select([$marked8], ['removed' => '1']) === 'RuntimeException:MAIL_DENIED/403' && (int)$db->fetchOne('SELECT COUNT(*) FROM mailmove') === $jobs,
	'No move offered or accepted for a marked message: ' . json_encode([$select([$marked8], []), $select([$marked8, $pending], [])]));
// Moved to the archive, then marked there by another program: nothing is moved back.
$archived = $inbox(4801)->moveMessage($pending, 'archive', $token());
$inbox(4801)->moveNow($own);
check($db->fetchOne('SELECT folder FROM mailmessage WHERE id = ?', [$pending]) === 'Archive', 'Moved to the archive');
$db->update('mailmessage', ['serverdeleted' => gmdate('Y-m-d H:i:s')], ['id = ?' => $pending]);
$moves = count(imapControl(['op' => 'state'])['moves']);
check(fails(static fn() => $inbox(4801)->moveBack($archived['job'], $token())) === 'DomainException:MAIL_MOVE_NONE/0' && count(imapControl(['op' => 'state'])['moves']) === $moves, 'A marked message is not moved back');
$db->update('mailmessage', ['serverdeleted' => null], ['id = ?' => $pending]);
$requested = (int)$db->fetchOne('SELECT COUNT(*) FROM mailmove');
check(fails(static fn() => $inbox(4801)->moveMessage($id($team, 4), 'archive', $token())) === 'RuntimeException:MAIL_NOT_FOUND/404' && (int)$db->fetchOne('SELECT COUNT(*) FROM mailmove') === $requested,
	'A target of another mailbox cannot be named: the shared mailbox has no archive, the personal one does not count');

// --- A member removed while a retrieval runs sees nothing of the mailbox afterwards --------------------------------
$flag('delteam', [1], true, 'Kunden');
$revoking = new class($db, $team) extends Mail_Service_Sync {
	public function __construct(private Zend_Db_Adapter_Abstract $connection, private int $box) { parent::__construct($connection); }
	protected function checking(): void { $this->connection->delete('mailboxuser', ['mailboxid = ?' => $this->box, 'userid = ?' => 4802]); }
};
$db->update('mailfolder', ['syncrequested' => gmdate('Y-m-d H:i:s'), 'nextattempt' => null], ['mailboxid = ?' => $team, 'name = ?' => 'Kunden']);
$sync($team, 1, $revoking);
check($db->fetchOne('SELECT serverdeleted FROM mailmessage WHERE id = ?', [$copy]) !== null && fails(static fn() => $inbox(4802)->message($copy)) === $unknown && (int)$inbox(4801)->message($copy)['id'] === $copy
	&& fails(static fn() => $inbox(4802)->messages($team, 1, [], $zone)) === $unknown, 'Membership withdrawn during the retrieval: the mark is written, the former member reads nothing, a remaining member still opens it');

// --- A personal mailbox opened for writing read state is examined again for the search -----------------------------
imapControl(['op' => 'reset']);
$inbox(4801)->mark($id($own, 3), true);
$sync($own);
$state = imapControl(['op' => 'state']);
check($state['stores'] !== [] && $state['searches'] !== [] && !array_filter($state['searches'], static fn(array $search) => !$search['readonly']), 'After SELECT for read state the folder is examined again before the search: ' . json_encode($state['searches']));

// --- A changed UIDVALIDITY makes the state unknown; the search writes nothing in that run ---------------------------
imapControl(['op' => 'uidvalidity', 'mailbox' => 'delforeign', 'value' => 9]);
$rows = $db->fetchAll('SELECT id, serverdeleted FROM mailmessage WHERE mailboxid = ? ORDER BY id', [$foreign]);
$sync($foreign, 2);
check($checked($foreign) === null && $checked($own) !== null && $checked($team) !== null && $db->fetchAll('SELECT id, serverdeleted FROM mailmessage WHERE mailboxid = ? AND id <= ? ORDER BY id', [$foreign, (int)end($rows)['id']]) == $rows,
	'New UIDVALIDITY: only this folder becomes unknown, no mark is written');
$sync($foreign, 2);
check($checked($foreign) !== null, 'The next run checks the folder in full again');

// --- The server saw only reading commands besides the read state and the moves it was asked for ------------------
foreach (imapControl(['op' => 'state'])['log'] as $entry) check(!preg_match('/^(?:UID )?(?:STORE .*Deleted|EXPUNGE|CLOSE|UNSELECT)/i', $entry['command']), 'Never sent to the server: ' . $entry['command']);
echo "PASS: $checks server deletion mark checks\n";
