"""Decisions in a row of "Was ist offen?" and of the first matters (block 2) over loopback HTTP with the real ACL and CSRF
plugins: the one action a row's reason suggests and "Nächste Handlung" with the others, the way back to the same list
before the row that followed, the notice with where the message is now, "Rückgängig" bound to the session and the
revision, and the refusals: no token, GET, readers, other tenants, an old row, a return to a foreign address, an undo of
another user or with values from the request. No model is called, nothing is sent: hints are synthetic rows."""
from pathlib import Path
import http.cookiejar
import json
import os
import re
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request

work = Path(sys.argv[1]).resolve()
address = sys.argv[2]
if not re.fullmatch(r'/tmp/dewawi-mail-[a-zA-Z0-9_]+', str(work)) or not re.fullmatch(r'http://127\.0\.0\.1:[0-9]+', address):
    raise RuntimeError('Only the disposable local mail fixture is accepted')
root = Path(__file__).resolve().parents[2]
checks = 0


def check(ok, message):
    global checks
    checks += 1
    if not ok:
        raise AssertionError(message)


def php(code):
    result = subprocess.run(['php'], input='<?php require ' + json.dumps(str(root/'tests/mail/bootstrap.php')) + '; $db = Mail_Model_Database::adapter(); ' + code,
                            capture_output=True, text=True, env=dict(os.environ, DEWAWI_MAIL_TEST=str(work)), timeout=60)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)
    return json.loads(result.stdout or 'null')


# 3901 owns the personal mailbox "Büro D" and edits the shared "Team D", where 3902 edits and 3903 reads; 3904 belongs to
# tenant 2. Tenant 1 works in Europe/Berlin (tests/mail/bootstrap.php).
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
$access = (bool)$db->fetchOne('SELECT 1 FROM mailaiaccess WHERE clientid = 1');
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 50, ?, ?, ?, 4)'
	. ' ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = 50, credential = COALESCE(credential, VALUES(credential)), modified = VALUES(modified)',
	[DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'fake-decide-' . bin2hex(random_bytes(12))), $now, $now]);
foreach ([3901 => 1, 3902 => 1, 3903 => 1, 3904 => 2] as $user => $client) $db->insert('user', ['id' => $user, 'name' => 'Person ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$mailbox = static function (string $name, string $address, string $type, ?int $owner, array $members) use ($db, $now): int {
	$db->insert('mailbox', ['clientid' => 1, 'name' => $name, 'address' => $address, 'type' => $type, 'owneruserid' => $owner, 'aimode' => 'manual', 'created' => $now, 'imaphost' => 'mail.test', 'imapport' => 993,
		'imapsecurity' => 'tls', 'imapuser' => $address, 'credentialsource' => 'imap', 'syncenabled' => 1, 'syncstatus' => 'ok', 'lastsuccess' => $now, 'foldersync' => $now]);
	$box = (int)$db->lastInsertId();
	foreach ($members as $user => $canWork) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => $user, 'canwork' => $canWork, 'created' => $now]);
	$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $box, 'name' => 'INBOX', 'role' => 'inbox', 'pathdelimiter' => '/', 'uidvalidity' => 7, 'uidnext' => 900, 'servercount' => 80, 'pendingcount' => 0,
		'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
	if ($owner) $db->insert('mailboxlog', ['clientid' => 1, 'mailboxid' => $box, 'action' => 'ai_manual', 'actor' => $owner, 'created' => $now]);
	return $box;
};
$own = $mailbox('Büro D', 'buero-d@mail.test', 'personal', 3901, [3901 => 0]);
$team = $mailbox('Team D', 'team-d@mail.test', 'shared', null, [3901 => 1, 3902 => 1, 3903 => 0]);
$ids = [];
$uid = 0;
$add = static function (int $box, string $key, string $subject, int $hours, array $values = []) use ($db, $now, &$ids, &$uid): int {
	$uid++;
	$db->insert('mailmessage', $values + ['clientid' => 1, 'mailboxid' => $box, 'sourcekey' => hash('sha256', 'decide' . $uid), 'source' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => $uid,
		'messageid' => "<decide-$uid@mail.test>", 'subject' => $subject, 'fromname' => 'Kunde ' . $uid, 'fromaddress' => "kunde$uid@kunde.test", 'bodytext' => 'Text zu ' . $subject,
		'receivedutc' => gmdate('Y-m-d H:i:s', time() - $hours * 3600), 'seenatimport' => 1, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/decide/' . $uid, 'rawsize' => 1,
		'rawsha256' => hash('sha256', 'decide raw' . $uid), 'bulkkind' => '', 'created' => $now]);
	return $ids[$key] = (int)$db->lastInsertId();
};
$ai = static function (int $message, string $category, string $reply = 'nein', string $deadline = '', ?string $due = null) use ($db, $now): void {
	$row = $db->fetchRow('SELECT mailboxid, rawsha256 FROM mailmessage WHERE id = ?', [$message]);
	$db->insert('mailai', ['clientid' => 1, 'mailboxid' => (int)$row['mailboxid'], 'mailmessageid' => $message, 'rawsha256' => $row['rawsha256'], 'origin' => 'manual', 'requestedby' => 3901, 'state' => 'done',
		'category' => $category, 'priority' => 'normal', 'reply' => $reply, 'summary' => 'Zusammenfassung', 'deadline' => $deadline !== '' ? $deadline : null, 'duedate' => $due, 'created' => $now, 'requested' => $now,
		'finished' => $now, 'checked' => $now]);
};
$berlin = new DateTimeZone('Europe/Berlin');
$day = static fn(string $at) => (new DateTimeImmutable($at, $berlin))->format('Y-m-d');
// A pickup whose day passed without news, an AI day after today nobody confirmed, a request of the team nobody took up, and
// further open messages that follow them in the list.
$ai($add($own, 'past', 'Abholung Kühlregal', 50), 'Lieferung', 'nein', 'am ' . $day('yesterday'), $day('yesterday'));
$ai($add($own, 'proposal', 'Lieferung Kompressor', 40), 'Lieferung', 'nein', 'bis ' . $day('+3 days'), $day('+3 days'));
$ai($add($own, 'reply', 'Frage zur Rechnung', 30), 'Buchhaltung', 'ja');
$ai($add($team, 'request', 'Angebot Kühlzelle 2 x 3 m', 20, ['workstate' => 'open']), 'Angebotsanfrage', 'ja');
$ai($add($team, 'request2', 'Angebot Tiefkühlzelle', 10, ['workstate' => 'open']), 'Angebotsanfrage', 'ja');
echo json_encode(['own' => $own, 'team' => $team, 'ids' => $ids, 'access' => $access, 'today' => $day('today'), 'tomorrow' => $day('tomorrow'), 'in3' => $day('+3 days')]);
''')
own, team, ids = seed['own'], seed['team'], seed['ids']
PAST, PROPOSAL, REPLY, REQUEST, REQUEST2 = (ids[key] for key in ['past', 'proposal', 'reply', 'request', 'request2'])
fingerprint = lambda: php("echo json_encode($db->fetchOne(\"SELECT CONCAT(COUNT(*), ':', COALESCE(SUM(CRC32(CONCAT_WS('|', id, state, generation, origin))), 0)) FROM mailai\") . '/'"
                          " . $db->fetchOne('SELECT COUNT(*) FROM mailaiusage') . '/' . $db->fetchOne('SELECT COUNT(*) FROM maildraft'));")
matter = lambda message: php(f"$row = $db->fetchRow('SELECT need, waitingon, deadlineset, deadline, followup, revision FROM mailfollow WHERE mailmessageid = {message} AND userid = 0');"
                             " echo json_encode($row ? ['deadlineset' => (int)$row['deadlineset'], 'revision' => (int)$row['revision']] + $row : null);")
logs = lambda message: php(f"echo json_encode($db->fetchAll('SELECT actor, action, value FROM mailfollowlog WHERE mailmessageid = {message} ORDER BY id'));")
work_state = lambda message: php(f"echo json_encode($db->fetchRow('SELECT workstate, workuserid, workby, workrevision FROM mailmessage WHERE id = {message}'));")


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Session:
    def __init__(self, actor, tenant=1, locale='de_DE'):
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        status, body, _ = self.get(f'/mail/index?actor={actor}&tenant={tenant}&locale={locale}')
        self.token = re.search(r'name="dewawi-csrf-token" content="([^"]+)"', body).group(1)

    def open(self, path, data=None, headers=None):
        request = urllib.request.Request(address + path, data=data, headers=headers or {}, method='POST' if data is not None else 'GET')
        try:
            response = self.opener.open(request, timeout=60)
        except urllib.error.HTTPError as error:
            response = error
        return response.status, response.read().decode(), response.headers

    def get(self, path):
        return self.open(path)

    def post(self, path, fields, token=True):
        if token:
            fields = dict(fields, _csrf=self.token)
        return self.open(path, urllib.parse.urlencode(fields).encode(), {'Content-Type': 'application/x-www-form-urlencoded'})


owner, editor, reader, foreign = Session(3901), Session(3902), Session(3903), Session(3904, tenant=2)
location = lambda answer: answer[2].get('Location') or ''
query = lambda url: urllib.parse.parse_qs(urllib.parse.urlparse(url).query)
follow = lambda session, message, op, value, revision, **extra: session.post('/mail/index/follow', {'id': message, 'op': op, 'value': value, 'revision': revision, 'return': 'list', **extra})
undo = lambda session, message, **extra: session.post('/mail/index/follow', {'id': message, 'op': 'undo', **extra})
before = fingerprint()


def cell(body, message):
    """The column "Handlungsbedarf" of a message's row."""
    match = re.search(r'<tr[^>]* data-mail-row="%d">.*?<td class="dw-mail-list__need"[^>]*>(.*?)</td>' % message, body, re.S)
    return match.group(1) if match else ''


def follow_page(answer, session=owner):
    """The page a redirect of the list leads to, with the fragment it names."""
    url = location(answer)
    path = urllib.parse.urlparse(url)
    return session.get(path.path + ('?' + path.query if path.query else ''))[1], path.fragment


# --- The offers of a row -----------------------------------------------------------------------------------------------
body = owner.get(f'/mail/index?view=open&mailbox={own}')[1]
main = lambda part: re.findall(r'<form class="dw-mail-inline dw-mail-row-action"[^>]*>(?:(?!</form>).)*data-mail-decision="([^"]+)"', part, re.S)
more = lambda part: re.findall(r'data-mail-decision="([^"]+)"', (re.search(r'<details class="dw-mail-row-more">.*?</details>', part, re.S) or [''])[0])
past, proposal, reply = cell(body, PAST), cell(body, PROPOSAL), cell(body, REPLY)
check(main(past) == ['followup:tomorrow'] and 'Wiedervorlage morgen' in past and 'Ergebnis unbekannt: Status prüfen' in past
      and more(past) == ['deadline:confirm', 'deadline:none', 'followup:week', 'need:reply', 'need:internal', 'need:waiting.customer', 'need:waiting.supplier', 'need:waiting.internal']
      and '<summary>Nächste Handlung</summary>' in past and past.count('<hr class="dw-mail-row-more__sep">') == 2, f'Past action: follow up tomorrow, the rest under Nächste Handlung {main(past)} {more(past)}')
check(main(proposal) == ['deadline:confirm'] and f'name="value" value="{seed["in3"]}"' in proposal and 'Frist bestätigen' in proposal and 'followup:tomorrow' in more(proposal),
      f'An AI day nobody confirmed: confirm it {main(proposal)}')
check(main(reply) == [] and 'deadline:confirm' not in more(reply) and 'need:reply' in more(reply), f'A reply needed: no emphasized decision, Antworten stays the main action {main(reply)}')
# A reply prepared for this user and ready: the row links to the suggestion at its message; nothing is taken into a draft.
php(f"$row = $db->fetchRow('SELECT mailboxid, rawsha256 FROM mailmessage WHERE id = {REPLY}'); $db->insert('mailsuggest', ['clientid' => 1, 'mailboxid' => (int)$row['mailboxid'], 'mailmessageid' => {REPLY},"
    " 'userid' => 3901, 'rawsha256' => $row['rawsha256'], 'tone' => 'neutral', 'state' => 'done', 'text' => 'Vorschlag', 'origin' => 'select', 'requested' => gmdate('Y-m-d H:i:s'), 'finished' => gmdate('Y-m-d H:i:s')]); echo 'null';")
ready = cell(owner.get(f'/mail/index?view=open&mailbox={own}')[1], REPLY)
check(re.search(r'<a class="dw-btn dw-btn--ghost dw-mail-row-action" href="[^"]*/mail/index/message/id/%d[^"]*#mail-reply-suggest" data-mail-decision="suggestion">Vorschlag öffnen</a>' % REPLY, ready)
      and main(ready) == [] and 'need:reply' in more(ready), 'A prepared reply: Vorschlag öffnen leads to the suggestion at its message')
php(f"$db->query('DELETE FROM mailsuggest WHERE mailmessageid = {REPLY}'); echo 'null';")
check(f'name="nextrow" value="{REPLY}"' in past and 'name="return" value="list"' in past and 'name="view" value="open"' in past and f'name="mailbox" value="{own}"' in past,
      'Each form names the list it returns to and the row that follows')
team_body = owner.get(f'/mail/index?view=open&mailbox={team}')[1]
check(main(cell(team_body, REQUEST)) == ['take'] and 'Übernehmen' in cell(team_body, REQUEST), 'A request of the team nobody took up: take it up')
read = reader.get(f'/mail/index?view=open&mailbox={team}')[1]
check(REQUEST in [int(m) for m in re.findall(r'data-mail-row="(\d+)"', read)] and 'data-mail-decision' not in read and 'dw-mail-row-more' not in read, 'A reader sees the rows without any decision')
start = owner.get(f'/mail/index?mailbox={own}')[1]
check(main(cell(start, PAST)) == ['followup:tomorrow'], 'The first matters of the start view offer the same decisions')

# --- Refused -------------------------------------------------------------------------------------------------------------
decision = {'id': PAST, 'op': 'followup', 'value': 'tomorrow', 'revision': 0, 'return': 'list', 'view': 'open'}
refusals = {'GET': owner.get(f'/mail/index/follow?' + urllib.parse.urlencode(decision))[0], 'no token': owner.post('/mail/index/follow', decision, token=False)[0],
            'reader': reader.post('/mail/index/follow', dict(decision, id=REQUEST))[0], 'other tenant': foreign.post('/mail/index/follow', decision)[0],
            'reader take': reader.post('/mail/index/work', {'id': REQUEST, 'op': 'take', 'revision': 0, 'return': 'list'})[0],
            'other tenant undo': foreign.post('/mail/index/follow', {'id': PAST, 'op': 'undo'})[0]}
check(refusals == {'GET': 405, 'no token': 403, 'reader': 403, 'other tenant': 404, 'reader take': 403, 'other tenant undo': 302} and matter(PAST) is None and matter(REQUEST) is None
      and work_state(REQUEST)['workstate'] == 'open', f'Refused: {refusals}')

# A return never leaves the list of this mail module: foreign addresses in any field are dropped or ignored.
evil = {'back': 'https://evil.test/x', 'origin': '//evil.test', 'folder': '//evil.test', 'mailbox': 'https://evil.test', 'nextrow': '//evil.test', 'page': 'https://evil.test', 'q': 'x'}
answer = follow(owner, PAST, 'followup', 'tomorrow', 0, view='open', **evil)
url = location(answer)
parsed = urllib.parse.urlparse(url)
check(answer[0] == 302 and parsed.netloc in ('', urllib.parse.urlparse(address).netloc) and parsed.path in ('/mail', '/mail/index') and 'evil' not in parsed.path + parsed.fragment
      and all('evil' not in value for values in query(url).values() for value in values if value != 'x') and parsed.fragment == 'mail-decided',
      f'A foreign address never becomes the way back: {url}')
check(matter(PAST)['followup'] == seed['tomorrow'], 'The decision itself was stored')
php(f"$db->query('DELETE FROM mailfollowlog WHERE mailmessageid = {PAST}'); $db->query('DELETE FROM mailfollow WHERE mailmessageid = {PAST}'); echo 'null';")

# --- Follow up tomorrow, back to the list where the row was, and undo ---------------------------------------------------
answer = follow(owner, PAST, 'followup', 'tomorrow', 0, view='open', mailbox=own, nextrow=REPLY)
target = query(location(answer))
check(answer[0] == 302 and target.get('view') == ['open'] and target.get('mailbox') == [str(own)] and target.get('decided') == [str(PAST)] and urllib.parse.urlparse(location(answer)).fragment == 'mail-decided'
      and matter(PAST)['followup'] == seed['tomorrow'] and matter(PAST)['revision'] == 1, f'Follow-up tomorrow: back to the same list {location(answer)} {matter(PAST)}')
html, _ = follow_page(answer)
notice = re.search(r'<tr class="dw-mail-decided"><td colspan="\d+">(<div class="dw-alert dw-alert--success dw-mail-moved" role="status" id="mail-decided" data-mail-decided="%d">.*?</div>)</td></tr>\s*(?:<tr class="dw-mail-list__section[^"]*">.*?</tr>\s*)?<tr[^>]* data-mail-row="%d"' % (PAST, REPLY), html, re.S)
check(notice and 'Abholung Kühlregal</strong>: Wiedervorlage gespeichert. Jetzt unter „Wir warten“.' in notice.group(1) and 'name="op" value="undo"' in notice.group(1) and 'Rückgängig' in notice.group(1)
      and html.count('data-mail-decided=') == 1, 'The notice stands before the row that followed, names the message, what was stored and where it is now, with Rückgängig: '
      + re.sub(r'\s+', ' ', html[max(0, html.find('data-mail-decided=') - 300):html.find('data-mail-decided=') + 900]))
check(owner.get(f'/mail/index?view=open&mailbox={own}')[1].count('data-mail-decided=') == 0, 'Without decided the list shows no notice')
check(editor.get(f'/mail/index?view=open&decided={PAST}')[1].count('data-mail-decided=') == 0, 'The notice of one user never shows to another')
check(undo(editor, PAST, view='open')[0] == 302 and matter(PAST)['followup'] == seed['tomorrow'], 'Another user cannot take it back: the undo lives in the session of the one who decided')
answer = undo(owner, PAST, view='open', mailbox=own, followup='2027-01-01', need='reply', values='x', revision=99)
check(answer[0] == 302 and query(location(answer)).get('notice') == ['decided_back'] and urllib.parse.urlparse(location(answer)).fragment == f'mail-row-{PAST}'
      and matter(PAST) == {'need': None, 'waitingon': None, 'deadlineset': 0, 'deadline': None, 'followup': None, 'revision': 2}, f'Undone with the values of the session, not of the request: {matter(PAST)}')
check([row['value'] for row in logs(PAST)] == [seed['tomorrow'], 'none'] and 'Rückgängig gemacht.' in follow_page(answer)[0], 'Both steps stay in the history; the notice says so')
check(query(location(undo(owner, PAST, view='open')))['notice'] == ['decided_gone'] and matter(PAST)['revision'] == 2, 'A second undo finds nothing to take back')

# --- Status prüfen → Wiedervorlage morgen moves the row and brings it back on its day ---------------------------------------
def section(body, message):
    at = body.find(f'data-mail-row="{message}"')
    heads = re.findall(r'<tr class="dw-mail-list__section[^"]*"><th[^>]*>([^<]+)</th>', body[:at]) if at >= 0 else []
    return heads[-1] if heads else None
overdue_list = owner.get(f"/mail/index?view=open&mailbox={own}")[1]
check(section(overdue_list, PAST) == 'Überfällig oder heute fällig' and 'Ergebnis unbekannt: Status prüfen' in cell(overdue_list, PAST), f'Before: the pickup is overdue, status to check ({section(overdue_list, PAST)})')
follow(owner, PAST, 'followup', 'tomorrow', 2, view='open', mailbox=own, nextrow=REPLY)
waiting = owner.get(f'/mail/index?view=open&mailbox={own}')[1]
start_waiting = owner.get(f'/mail/index?mailbox={own}')[1]
# The first matters of the start view carry decisions; the rest of its list is not ranked and has none.
check(section(waiting, PAST) == 'Wir warten' and main(cell(waiting, PAST)) == [] and 'followup:week' in more(cell(waiting, PAST)) and more(cell(start_waiting, PAST)) == [],
      f'Follow-up tomorrow: the row waits until then and leaves the first matters ({section(waiting, PAST)})')
# The next day, by moving the stored days back by one (the AI day and the follow-up): due again, first under the overdue ones.
php(f"$db->query('UPDATE mailai SET duedate = duedate - INTERVAL 1 DAY WHERE mailmessageid = {PAST}'); $db->query('UPDATE mailfollow SET followup = followup - INTERVAL 1 DAY WHERE mailmessageid = {PAST} AND userid = 0'); echo 'null';")
next_day = owner.get(f'/mail/index?view=open&mailbox={own}')[1]
check(section(next_day, PAST) == 'Überfällig oder heute fällig' and matter(PAST)['followup'] == seed['today'], f'On the day of the follow-up the row is due again ({section(next_day, PAST)})')
php(f"$db->query('UPDATE mailai SET duedate = duedate + INTERVAL 1 DAY WHERE mailmessageid = {PAST}'); $db->query('DELETE FROM mailfollowlog WHERE mailmessageid = {PAST}'); $db->query('DELETE FROM mailfollow WHERE mailmessageid = {PAST}'); echo 'null';")

# --- An old row changes nothing; a change since the decision keeps the undo from overwriting it ---------------------------
answer = follow(owner, PROPOSAL, 'deadline', seed['in3'], 4, view='open', mailbox=own)
html, _ = follow_page(answer)
check(matter(PROPOSAL) is None and 'data-mail-decided="%d"' % PROPOSAL in html and 'dw-alert--warning' in html and 'Rückgängig</button>' not in html.split('data-mail-decided')[1].split('</div>')[0],
      'An old row: conflict, nothing stored, no undo')
answer = follow(owner, PROPOSAL, 'deadline', seed['in3'], 0, view='open', mailbox=own)
html, _ = follow_page(answer)
check(matter(PROPOSAL)['deadlineset'] == 1 and matter(PROPOSAL)['deadline'] == seed['in3'] and 'Frist gespeichert. Jetzt unter „Bearbeiten“.' in html, 'Deadline confirmed, the message stays work')
php(f"$db->query('UPDATE mailfollow SET followup = ?, revision = revision + 1 WHERE mailmessageid = {PROPOSAL} AND userid = 0', ['{seed['in3']}']); echo 'null';")
check(query(location(undo(owner, PROPOSAL, view='open')))['notice'] == ['decided_changed'] and matter(PROPOSAL)['deadline'] == seed['in3'] and matter(PROPOSAL)['followup'] == seed['in3'],
      'A change since the decision stays: not undone')

# --- Waiting for the customer: no longer a task, named as such -----------------------------------------------------------
answer = follow(owner, REPLY, 'need', 'waiting.customer', 0, view='open', mailbox=own)
check(matter(REPLY)['need'] == 'waiting' and matter(REPLY)['waitingon'] == 'customer' and 'Gespeichert: Was zu tun ist. Jetzt unter „Wir warten“.' in follow_page(answer)[0], 'We wait for the customer')

# --- Taking up a request of the team, and undo restores exactly the state before ------------------------------------------
before_take = work_state(REQUEST)
answer = owner.post('/mail/index/work', {'id': REQUEST, 'op': 'take', 'revision': before_take['workrevision'], 'return': 'list', 'view': 'open', 'mailbox': team, 'nextrow': REQUEST2})
html, fragment = follow_page(answer)
check(work_state(REQUEST)['workstate'] == 'progress' and work_state(REQUEST)['workuserid'] == '3901' and fragment == 'mail-decided'
      and re.search(r'data-mail-decided="%d">.*?Sie bearbeiten diese Anfrage\.' % REQUEST, html, re.S), f'Taken up from the row: {work_state(REQUEST)}')
check(query(location(undo(owner, REQUEST, view='open', mailbox=team)))['notice'] == ['decided_back']
      and {k: v for k, v in work_state(REQUEST).items() if k != 'workrevision'} == {k: v for k, v in before_take.items() if k != 'workrevision'}, f'Undo restores the state before, nobody named: {work_state(REQUEST)}')
check(work_state(REQUEST2)['workstate'] == 'open' and owner.post('/mail/index/work', {'id': REQUEST2, 'op': 'take', 'revision': work_state(REQUEST2)['workrevision'], 'return': 'list', 'view': 'open'})[0] == 302
      and editor.post('/mail/index/work', {'id': REQUEST2, 'op': 'take', 'revision': work_state(REQUEST2)['workrevision']})[0] == 302 and work_state(REQUEST2)['workuserid'] == '3902', 'A colleague takes it over')
check(query(location(undo(owner, REQUEST2, view='open')))['notice'] == ['decided_changed'] and work_state(REQUEST2)['workuserid'] == '3902', 'The colleague keeps it: not undone')
check(query(location(owner.post('/mail/index/work', {'id': REQUEST, 'op': 'take', 'revision': 99, 'return': 'list', 'view': 'open'})))['decided'] == [str(REQUEST)] and work_state(REQUEST)['workstate'] == 'open',
      'An old row: nothing taken up')

check(fingerprint() == before, 'No AI work item, usage or draft changed')
php(f"""$db->query('SET SESSION foreign_key_checks = 0');
foreach ($db->fetchCol("SELECT DISTINCT table_name FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'mailboxid'") as $table) $db->query("DELETE FROM `$table` WHERE mailboxid IN ({own}, {team})");
$db->query('DELETE FROM mailbox WHERE id IN ({own}, {team})'); $db->query('DELETE FROM user WHERE id IN (3901, 3902, 3903, 3904)');
if (!{'true' if seed['access'] else 'false'}) $db->query('DELETE FROM mailaiaccess WHERE clientid = 1');
$db->query('SET SESSION foreign_key_checks = 1'); echo 'null';""")
print(f'PASS: {checks} decision checks in the rows of the open view')
