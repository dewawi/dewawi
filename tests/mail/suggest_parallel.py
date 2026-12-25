"""First reply suggestion requests of several users at the same moment (Mail_Service_Suggest::request()), each for another
message of the same mailbox: every one is stored, none ends with an error of the database (a locking read of a row that
does not exist yet locks the gap of the index, and two such requests then deadlocked on their inserts). A double request
of one user for one message stores one request and answers the second as pending; two editors asking for the same
message at once store one request, the other is told of the colleague's. Synthetic data only; no AI access is needed
and nothing is called."""
from pathlib import Path
import json
import os
import re
import subprocess
import sys
import time

work = Path(sys.argv[1]).resolve()
if not re.fullmatch(r'/tmp/dewawi-mail-[a-zA-Z0-9_]+', str(work)):
    raise RuntimeError('Only the disposable local mail fixture is accepted')
root = Path(__file__).resolve().parents[2]
env = dict(os.environ, DEWAWI_MAIL_TEST=str(work))
head = '<?php require ' + json.dumps(str(root/'tests/mail/bootstrap.php')) + '; $db = Mail_Model_Database::adapter(); '
USERS = list(range(3481, 3487))
ROUNDS = 12
checks = 0


def check(ok, message):
    global checks
    checks += 1
    if not ok:
        raise AssertionError(message)


def php(code):
    result = subprocess.run(['php'], input=head + code, capture_output=True, text=True, env=env, timeout=120)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)
    return json.loads(result.stdout or 'null')


seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
// The AI access of tenant 1 as found: restored at the end.
$access = $db->fetchAll('SELECT * FROM mailaiaccess WHERE clientid = 1');
foreach (range(3481, 3486) as $user) $db->insert('user', ['id' => $user, 'name' => 'Person ' . $user, 'password' => 'fixture', 'clientid' => 1, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Gleichzeitig', 'address' => 'parallel@parallel-flow.test', 'type' => 'shared', 'aimode' => 'manual', 'created' => $now, 'sendmode' => 'own',
	'sendaddress' => 'parallel@parallel-flow.test', 'sendername' => 'Parallel', 'smtphost' => 'mail.test', 'smtpport' => 465, 'smtpsecure' => 'ssl', 'smtpauth' => 1, 'smtpuser' => 'parallel@parallel-flow.test',
	'imaphost' => 'mail.test', 'imapport' => 993, 'imapsecurity' => 'tls', 'imapuser' => 'parallel@parallel-flow.test', 'credentialsource' => 'imap', 'syncenabled' => 1, 'syncstatus' => 'ok', 'lastsuccess' => $now, 'foldersync' => $now]);
$box = (int)$db->lastInsertId();
$db->update('mailbox', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'mailbox', $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$box]), 'synthetic-flow')], ['id = ?' => $box]);
foreach (range(3481, 3486) as $user) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => $user, 'canwork' => 1, 'cansend' => 1, 'created' => $now]);
$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $box, 'name' => 'INBOX', 'role' => 'inbox', 'pathdelimiter' => '/', 'uidvalidity' => 9, 'uidnext' => 900, 'servercount' => 80, 'pendingcount' => 0,
	'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 1000, ?, ?, ?, 4)'
	. ' ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = 1000, credential = COALESCE(credential, VALUES(credential)), modified = VALUES(modified)',
	[DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'fake-parallel-' . bin2hex(random_bytes(12))), $now, $now]);
$ids = [];
foreach (range(1, 12 * 6 + 2) as $n) {
	$raw = "From: Kunde $n <kunde$n@kunde-parallel.test>\r\nTo: <parallel@parallel-flow.test>\r\nSubject: Frage $n\r\nMessage-ID: <parallel-$n@kunde-parallel.test>\r\nDate: " . gmdate('D, d M Y H:i:s +0000', time() - 60 * $n)
		. "\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nGuten Tag,\r\nbitte um Rückmeldung zu Frage $n.\r\n";
	$ids[] = (new Mail_Service_Import($db))->import(1, $box, $raw, ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 9, 'uid' => 500 + $n, 'arrival' => true, 'seen' => false])['id'];
}
echo json_encode(['box' => $box, 'messages' => $ids, 'access' => $access]);
''')
BOX, M = seed['box'], seed['messages']


def at_once(pairs):
    """Each (user, message) requests in its own process, all starting at the same moment; returns each outcome."""
    start = time.time() + 1.5
    processes = [subprocess.Popen(['php'], stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True, env=env) for _ in pairs]
    for process, (user, message) in zip(processes, pairs):
        process.stdin.write(head + f'''mailActor({user}, 1); $suggest = new Mail_Service_Suggest(); $message = (new Mail_Model_Inbox($db))->message({message});
$shown = $suggest->state($message)['shown']; $db->fetchOne('SELECT 1');
time_sleep_until({start});
try {{ echo json_encode($suggest->request($message, 'standard', 0, '', $shown)); }} catch (Throwable $fault) {{ echo json_encode(get_class($fault) . ': ' . $fault->getMessage()); }}''')
        process.stdin.close()
    return [json.loads(process.stdout.read() or 'null') for process in processes if process.wait(60) is not None]


try:
    for round_ in range(ROUNDS):
        pairs = [(user, M[round_ * len(USERS) + index]) for index, user in enumerate(USERS)]
        outcomes = at_once(pairs)
        check(outcomes == ['suggest_requested'] * len(USERS), f'Round {round_ + 1}: every first request is stored without an error: {outcomes}')
    stored = php(f"echo json_encode((int)$db->fetchOne(\"SELECT COUNT(*) FROM mailsuggest WHERE mailboxid = {BOX} AND state = 'queued' AND generation = 1\"));")
    check(stored == ROUNDS * len(USERS), f'One queued request each: {stored}')
    # One user, one message, twice at the same moment (a double click in two windows): one request, the other is pending.
    twice = at_once([(USERS[0], M[-1]), (USERS[0], M[-1])])
    check(sorted(twice) == ['suggest_pending', 'suggest_requested'] or sorted(twice) == ['suggest_changed', 'suggest_requested'], f'A double request stores one: {twice}')
    check(php(f"echo json_encode((int)$db->fetchOne('SELECT COUNT(*) FROM mailsuggest WHERE mailmessageid = {M[-1]}'));") == 1, 'Exactly one row')
    # Two editors, one message, at the same moment: one request, the other learns of the colleague's (team duplicate protection).
    team = at_once([(USERS[1], M[-2]), (USERS[2], M[-2])])
    check(sorted(team) == ['suggest_colleague', 'suggest_requested'], f'Two editors at once store one: {team}')
    check(php(f"echo json_encode((int)$db->fetchOne('SELECT COUNT(*) FROM mailsuggest WHERE mailmessageid = {M[-2]}'));") == 1, 'Exactly one row of the team')
    print(f'PASS: {checks} parallel first reply suggestion requests ({ROUNDS} rounds of {len(USERS)} users) without database errors')
finally:
    php(f"$db->query('DELETE FROM mailsuggest WHERE mailboxid = {BOX}'); $db->query('DELETE FROM mailaiaccess WHERE clientid = 1');"
        f" foreach (json_decode({json.dumps(json.dumps(seed['access']))}, true) as $row) $db->insert('mailaiaccess', $row); echo 'null';")
