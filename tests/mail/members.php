<?php

// Membership log of shared mailboxes (A02): only changes that really happened are logged, repeated, parallel and self
// additions, permission changes and removals included; a failing log entry leaves no unlogged change behind; older log
// entries stay untouched.
require __DIR__ . '/bootstrap.php';

// Worker process of the concurrency checks: one membership operation at a common start time.
if (($argv[1] ?? '') === 'race') {
	mailActor(101, 1, 1);
	@time_sleep_until((float)$argv[2]);
	$service = new Mail_Service_Mailbox();
	[$op, $box, $user] = [$argv[3], (int)$argv[4], (int)$argv[5]];
	try {
		match ($op) {
			'add' => $service->member($box, $user, true, false, true),
			'remove' => $service->member($box, $user, false, false),
			'grant' => $service->permission($box, $user, true),
			'revoke' => $service->permission($box, $user, false),
		};
		echo 'ok';
	} catch (Throwable $exception) { echo get_class($exception); }
	exit;
}

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
function fails(callable $run): string { try { $run(); return 'none'; } catch (Throwable $e) { return $e instanceof DomainException ? $e->getMessage() : get_class($e); } }
$db = Mail_Model_Database::adapter();
$now = gmdate('Y-m-d H:i:s');
foreach ([1 => 0, 2 => 1, 3 => 0] as $client => $parent) $db->query('INSERT IGNORE INTO client (id, parentid, company, activated) VALUES (?, ?, ?, 1)', [$client, $parent, 'Tenant ' . $client]);
// 101 administrates tenant 1 without membership; 102 to 104 are employees of tenant 1.
foreach ([101 => 1, 102 => 0, 103 => 0, 104 => 0] as $id => $admin) $db->insert('user', ['id' => $id, 'name' => 'Member log ' . $id, 'password' => 'fixture', 'clientid' => 1, 'admin' => $admin, 'activated' => 1, 'deleted' => 0]);
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Protokoll', 'address' => 'protokoll@mail.test', 'created' => $now, 'type' => 'shared']);
$box = (int)$db->lastInsertId();
// An older entry, as written before this change; it must stay as it is.
$db->insert('mailboxlog', ['clientid' => 1, 'mailboxid' => $box, 'action' => 'member_added', 'userid' => 102, 'actor' => 101, 'created' => '2026-01-01 00:00:00']);
$history = $db->fetchAll('SELECT * FROM mailboxlog WHERE mailboxid = ? ORDER BY id', [$box]);
$admin = static function (): Mail_Service_Mailbox { mailActor(101, 1, 1); return new Mail_Service_Mailbox(); };
$log = static fn(?int $user = null): array => $db->fetchCol('SELECT action FROM mailboxlog WHERE mailboxid = ? AND id > ?' . ($user ? ' AND userid = ' . (int)$user : '') . ' ORDER BY id', [$box, (int)$history[0]['id']]);
$member = static fn(int $user) => $db->fetchOne('SELECT canwork FROM mailboxuser WHERE mailboxid = ? AND userid = ?', [$box, $user]);
$race = static function (string $op, int $user, int $count = 6) use ($box): array {
	$start = microtime(true) + 1.5;
	$processes = [];
	for ($i = 0; $i < $count; $i++) $processes[] = proc_open([PHP_BINARY, __FILE__, 'race', (string)$start, $op, (string)$box, (string)$user], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
	$results = [];
	foreach ($processes as $i => $process) { $results[] = trim(stream_get_contents($pipes[$i][1]) . stream_get_contents($pipes[$i][2])); proc_close($process); }
	sort($results);
	return $results;
};

// Repeated additions: one membership, one entry; an existing membership keeps its permission.
$admin()->member($box, 102, true, false);
$admin()->member($box, 102, true, false);
$admin()->member($box, 102, true, false, true);
check($member(102) === '0' && $log(102) === ['member_added'], 'Added once for reading, repeated additions neither log nor grant: ' . json_encode($log(102)));

// First addition with the edit permission: membership and grant both traceable.
$admin()->member($box, 103, true, false, true);
check($member(103) === '1' && $log(103) === ['member_added', 'member_work_granted'], 'Addition with the edit permission logs membership and grant');

// Parallel additions (double click, several tabs): one membership, one entry each.
$results = $race('add', 104);
check($member(104) === '1' && $log(104) === ['member_added', 'member_work_granted'] && $results === array_fill(0, 6, 'ok'), 'Parallel additions: one membership, logged once: ' . json_encode([$log(104), $results]));

// Self-addition needs the confirmation; a refused or repeated one logs nothing.
check(fails(fn() => $admin()->member($box, 101, true, false)) === 'MAIL_MEMBER_SELF_CONFIRM' && $member(101) === false && $log(101) === [], 'Unconfirmed self-addition: no change, no entry');
$admin()->member($box, 101, true, true);
$admin()->member($box, 101, true, true);
check($member(101) === '0' && $log(101) === ['member_self_added'], 'Confirmed self-addition logged once, for reading');

// Permission changes: only effective ones are logged, also in parallel.
$admin()->permission($box, 102, false);
check($log(102) === ['member_added'], 'Unchanged permission: no entry');
$results = $race('grant', 102);
check($member(102) === '1' && $log(102) === ['member_added', 'member_work_granted'] && $results === array_fill(0, 6, 'ok'), 'Parallel grants: granted and logged once: ' . json_encode([$log(102), $results]));
$results = $race('revoke', 102);
check($member(102) === '0' && $log(102) === ['member_added', 'member_work_granted', 'member_work_revoked'], 'Parallel revocations: logged once: ' . json_encode([$log(102), $results]));

// Removals: twice, in parallel and of a user who is no member log only the actual removal.
$admin()->member($box, 103, false, false);
$admin()->member($box, 103, false, false);
check($member(103) === false && $log(103) === ['member_added', 'member_work_granted', 'member_removed'], 'Removed twice: logged once');
$results = $race('remove', 104);
check($member(104) === false && $log(104) === ['member_added', 'member_work_granted', 'member_removed'] && $results === array_fill(0, 6, 'ok'), 'Parallel removals: logged once: ' . json_encode([$log(104), $results]));
$before = count($log());
$admin()->member($box, 999, false, false);
check(count($log()) === $before, 'Removing a user who is no member logs nothing');
check(fails(fn() => $admin()->permission($box, 103, true)) === 'MAIL_MEMBER_INVALID' && $member(103) === false, 'No permission for a removed member');

// A log entry that cannot be written leaves no change behind: change and log stay consistent.
$db->query("CREATE TRIGGER mailboxlog_fixture_failure BEFORE INSERT ON mailboxlog FOR EACH ROW BEGIN IF NEW.userid = 103 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture'; END IF; END");
try {
	check(fails(fn() => $admin()->member($box, 103, true, false, true)) !== 'none' && $member(103) === false, 'Failed log entry: the addition is rolled back');
	$admin()->member($box, 102, true, false);
	$db->update('mailboxuser', ['canwork' => 0], ['mailboxid = ?' => $box, 'userid = ?' => 102]);
	$db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => 103, 'canwork' => 0, 'created' => $now]);
	check(fails(fn() => $admin()->permission($box, 103, true)) !== 'none' && $member(103) === '0', 'Failed log entry: the grant is rolled back');
	check(fails(fn() => $admin()->member($box, 103, false, false)) !== 'none' && $member(103) === '0', 'Failed log entry: the removal is rolled back');
} finally {
	$db->query('DROP TRIGGER mailboxlog_fixture_failure');
}
$db->delete('mailboxuser', ['mailboxid = ?' => $box, 'userid = ?' => 103]);

check($db->fetchAll('SELECT * FROM mailboxlog WHERE mailboxid = ? AND id <= ? ORDER BY id', [$box, (int)$history[0]['id']]) === $history, 'Older log entries unchanged');
check(array_column($admin()->history($box), 'action') === array_reverse(array_merge(array_column($history, 'action'), $log())), 'The history view lists exactly the logged changes');

// A member moved to another tenant (A to B) keeps the entry here, without access and without any profile data from B, also
// after a change of name and address in B; back in A the account has access again; the entry can be removed safely.
$admin()->member($box, 104, true, false, true);
$db->update('user', ['clientid' => 2], ['id = ?' => 104]);
$db->update('user', ['name' => 'Neuer Name in B', 'email' => 'neu@tenant-b.test'], ['id = ?' => 104]);
$moved = array_values(array_filter($admin()->members($box)['members'], static fn(array $row) => (int)$row['id'] === 104));
$seen = json_encode([$admin()->members($box), $admin()->history($box)]);
check(count($moved) === 1 && $moved[0]['name'] === null && $moved[0]['email'] === null && !(int)$moved[0]['active'] && !str_contains($seen, 'Neuer Name') && !str_contains($seen, 'tenant-b')
	&& !in_array(104, array_map('intval', array_column($admin()->members($box)['candidates'], 'id')), true), 'Moved to tenant B: listed without access and without B\'s profile data: ' . json_encode($moved));
$db->update('user', ['clientid' => 1], ['id = ?' => 104]);
$back = array_values(array_filter($admin()->members($box)['members'], static fn(array $row) => (int)$row['id'] === 104));
check($back[0]['name'] === 'Neuer Name in B' && (int)$back[0]['active'] === 1 && in_array('Neuer Name in B', array_column($admin()->history($box), 'username'), true), 'Back in tenant A: access and name again');
$db->update('user', ['clientid' => 2], ['id = ?' => 104]);
$admin()->member($box, 104, false, false);
check($member(104) === false && array_slice($log(104), -1) === ['member_removed'] && !str_contains(json_encode($admin()->history($box)), 'Neuer Name'), 'The moved account is removed safely, logged without its name');
$db->update('user', ['clientid' => 1, 'name' => 'Member log 104', 'email' => null], ['id = ?' => 104]);

echo "PASS: $checks membership log checks\n";
