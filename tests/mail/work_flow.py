"""Shared processing over loopback HTTP with the real ACL and CSRF plugins: actions only by POST with the CSRF token, readers,
foreign tenants and administrators without membership, outdated views (conflict with the current state), manipulated
values, the edit permission per member; then headless Chromium in German and English at 1280/390 px (quick filters,
counters, take over and finish from the message without a dialog) and screenshots."""
from pathlib import Path
import http.cookiejar
import html
import json
import os
import re
import shutil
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
    """Runs fixture code with the test bootstrap against the isolated database; returns its JSON output."""
    result = subprocess.run(['php'], input='<?php require ' + json.dumps(str(root/'tests/mail/bootstrap.php')) + '; $db = Mail_Model_Database::adapter(); ' + code,
                            capture_output=True, text=True, env=dict(os.environ, DEWAWI_MAIL_TEST=str(work)), timeout=60)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)
    return json.loads(result.stdout or 'null')


# 91 and 92 work on requests of the shared mailbox, 93 only reads, 94 belongs to tenant 2; 91 also owns a personal mailbox.
# 95 to 97 are users of tenant 1 without membership, to be added by the administrator.
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
foreach ([91 => 1, 92 => 1, 93 => 1, 94 => 2, 95 => 1, 96 => 1, 97 => 1] as $user => $client) $db->insert('user', ['id' => $user, 'name' => 'Flow user ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$box = static function (array $values) use ($db, $now): int {
	$db->insert('mailbox', $values + ['clientid' => 1, 'created' => $now, 'imaphost' => 'mail.test', 'imapport' => 993, 'imapsecurity' => 'tls', 'credentialsource' => 'imap', 'syncenabled' => 1,
		'syncstatus' => 'ok', 'lastsuccess' => $now, 'foldersync' => $now]);
	return (int)$db->lastInsertId();
};
$team = $box(['name' => 'Service', 'address' => 'service@mail.test', 'imapuser' => 'service@mail.test', 'type' => 'shared']);
$own = $box(['name' => 'Eigenes Postfach', 'address' => 'flow91@mail.test', 'imapuser' => 'flow91@mail.test', 'type' => 'personal', 'owneruserid' => 91]);
foreach ([[$team, 91, 1], [$team, 92, 1], [$team, 93, 0], [$own, 91, 0]] as [$mailbox, $user, $canWork]) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $mailbox, 'userid' => $user, 'canwork' => $canWork, 'created' => $now]);
foreach ([$team, $own] as $mailbox) $db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $mailbox, 'name' => 'INBOX', 'role' => 'inbox', 'pathdelimiter' => '/', 'uidvalidity' => 7, 'uidnext' => 10,
	'servercount' => 6, 'pendingcount' => 0, 'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
$ids = [];
$message = static function (int $mailbox, int $uid, string $subject, string $received, array $values = []) use ($db, $now, &$ids): void {
	$db->insert('mailmessage', $values + ['clientid' => 1, 'mailboxid' => $mailbox, 'sourcekey' => hash('sha256', 'workflow' . $mailbox . $uid), 'source' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7,
		'uid' => $uid, 'subject' => $subject, 'fromname' => 'Kunde ' . $uid, 'fromaddress' => 'kunde' . $uid . '@kunde.test', 'bodytext' => 'Bitte um Rückmeldung zu ' . $subject, 'searchtext' => 'Rückmeldung ' . $subject,
		'receivedutc' => $received, 'seenatimport' => 0, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/workflow/' . count($ids), 'rawsize' => 1, 'rawsha256' => str_repeat('f', 64), 'created' => $now]);
	$ids[$subject] = (int)$db->lastInsertId();
};
$message($team, 1, 'Anfrage Pumpe', '2026-12-13 09:00:00', ['workstate' => 'open']);
$message($team, 2, 'Anfrage Ventil', '2026-12-13 08:00:00', ['workstate' => 'open']);
$message($team, 3, 'Reklamation Lager', '2026-12-12 15:00:00', ['workstate' => 'progress', 'workuserid' => 92, 'workby' => 92, 'workchanged' => '2026-12-12 16:00:00', 'workrevision' => 1]);
$message($team, 4, 'Bestellung erledigt', '2026-12-12 10:00:00', ['workstate' => 'done', 'workuserid' => 91, 'workby' => 91, 'workchanged' => '2026-12-12 11:00:00', 'workrevision' => 2]);
$message($team, 5, 'Newsletter alt', '2026-12-01 10:00:00');
$message($team, 6, 'Anfrage entfernt', '2026-12-11 10:00:00', ['workstate' => 'open', 'serverremoved' => $now]);
$message($own, 1, 'Persönliche Nachricht', '2026-12-13 07:00:00');
// Retrieved last, with a server arrival time older than all others: no request.
$message($team, 7, 'Spät abgerufen', '2026-11-20 10:00:00');
echo json_encode(['team' => $team, 'own' => $own, 'ids' => $ids]);
''')
team, own, ids = seed['team'], seed['own'], seed['ids']
PUMPE, VENTIL, LAGER, DONE, OLD, PERSONAL, LATE = (ids[name] for name in ['Anfrage Pumpe', 'Anfrage Ventil', 'Reklamation Lager', 'Bestellung erledigt', 'Newsletter alt', 'Persönliche Nachricht', 'Spät abgerufen'])


def state(message):
    return php(f'echo json_encode($db->fetchRow("SELECT workstate, workuserid, workby, workrevision FROM mailmessage WHERE id = {int(message)}"));')


def reset():
    php(f'''$db->update('mailmessage', ['workstate' => 'open', 'workuserid' => null, 'workby' => null, 'workchanged' => null, 'workrevision' => 0], ['id IN (?)' => [{PUMPE}, {VENTIL}]]);
$db->update('mailmessage', ['workstate' => null, 'workuserid' => null, 'workby' => null, 'workchanged' => null, 'workrevision' => 0], ['id = ?' => {LATE}]);
$db->update('mailboxuser', ['canwork' => 0], ['mailboxid = ?' => {team}, 'userid = ?' => 93]); echo 'null';''')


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


one, two, reader, admin = Session(91), Session(92), Session(93), Session(4)
foreign = Session(94, tenant=2)
action = lambda session, message, op, revision, **extra: session.post('/mail/index/work', {'id': message, 'op': op, 'revision': revision, **extra})
filters = lambda body: re.findall(r'class="dw-mail-work-filter__item[^"]*"[^>]*>([^<]+?)\s*<', body)
# The work section without the decisions that lead its row of actions (their own section, see decide below).
section = lambda body: (lambda rest: rest[rest.index('class="dw-mail-work"'):rest.index('</section>', rest.index('class="dw-mail-work"'))] if 'class="dw-mail-work"' in rest else '')(re.sub(r'<section class="dw-mail-decide".*?</section>', '', body, flags=re.S))
# An open request not yet taken is taken at the top of the page, as in its row of the open view (Block 4).
decide = lambda body: body[body.index('class="dw-mail-decide"'):body.index('</section>', body.index('class="dw-mail-decide"'))] if 'class="dw-mail-decide"' in body else ''

# List: quick filters with counters (open, own), state and employee responsible per row; personal mailboxes stay plain.
status, body, _ = one.get('/mail/index')
nav = body[body.index('class="dw-mail-work-filter"'):body.index('</nav>', body.index('class="dw-mail-work-filter"'))]
check(status == 200 and filters(nav) == ['Alle', 'Offen', 'Meine Bearbeitung', 'Erledigt', 'Ohne Bearbeitungsstatus'] and 'aria-label="3 offene Anfragen">3<' in nav, 'Quick filters with the open count')
check('<th scope="col" class="dw-mail-list__work">Bearbeitung</th>' in body and 'Flow user 92' in body and 'aria-label="3 offene Anfragen"' in body[:body.index('class="dw-mail-main"')], 'State column and open count in the folder navigation')
check(re.search(r'<tr class="is-unread is-open" data-mail-row="\d+">', body) and 'dw-mail-state--done' in body, 'Open requests marked')
status, body, _ = one.get('/mail/index?work=open')
check(status == 200 and all(subject in body for subject in ['Anfrage Pumpe', 'Anfrage Ventil', 'Anfrage entfernt']) and 'Reklamation Lager' not in body and 'Newsletter alt' not in body, 'Open filter, including requests no longer on the server')
check('Keine offenen Anfragen.' in one.get('/mail/index?work=mine')[1] or 'Sie bearbeiten derzeit keine Anfragen.' in one.get('/mail/index?work=mine')[1], 'Empty own requests')
check('Reklamation Lager' in two.get('/mail/index?work=mine')[1] and 'Bestellung erledigt' in one.get('/mail/index?work=done&q=Bestellung')[1], 'Own and done filters, combined with search')
status, body, _ = one.get(f'/mail/index?mailbox={own}')
check(status == 200 and 'dw-mail-work-filter' not in body and 'dw-mail-list__work' not in body, 'Personal mailbox without processing')
check('dw-mail-work' not in one.get(f'/mail/index/message/id/{PERSONAL}')[1], 'Personal message without processing')

# Only POST with the CSRF token; readers, other tenants and administrators without membership change nothing.
status, _, headers = one.get(f'/mail/index/work?id={PUMPE}&op=take&revision=0')
check(status == 405 and state(PUMPE)['workstate'] == 'open', 'GET refused')
check(one.post('/mail/index/work', {'id': PUMPE, 'op': 'take', 'revision': 0}, token=False)[0] == 403, 'No token, no change')
check(action(reader, PUMPE, 'take', 0)[0] == 403 and action(foreign, PUMPE, 'take', 0)[0] == 404 and action(admin, PUMPE, 'take', 0)[0] == 404 and state(PUMPE)['workstate'] == 'open', 'Reader, other tenant, administrator without membership')
status, body, _ = reader.get(f'/mail/index/message/id/{PUMPE}')
check(status == 200 and 'Offen' in section(body) and '/mail/index/work' not in body, 'Reader sees the state without actions')
for fields in [{'op': 'close', 'revision': 0}, {'op': 'take', 'revision': 'x'}, {'op': 'take', 'revision': -1}, {'op': 'assign', 'revision': 0, 'user': 'x'}, {'op': 'take', 'revision': 0, 'id': 'x'}]:
    check(one.post('/mail/index/work', {'id': PUMPE, **fields})[0] == 404, 'Manipulated values refused: ' + json.dumps(fields))
check(state(PUMPE)['workstate'] == 'open', 'Nothing changed by manipulated values')

# Take over, outdated view, handover, done; every step one POST without a dialog.
status, body, _ = one.get(f'/mail/index/message/id/{PUMPE}?work=open')
check('Übernehmen</button>' in decide(body) and 'Übernehmen</button>' not in section(body) and 'name="revision" value="0"' in decide(body) and 'name="work" value="open"' in decide(body),
      'Take offered once, at the top with the revision shown and the list context')
status, _, headers = action(one, PUMPE, 'take', 0, work='open')
check(status == 302 and f'/message/id/{PUMPE}' in headers['Location'] and 'work_take' in headers['Location'] and 'work=open' in headers['Location'] and state(PUMPE)['workuserid'] == '91', 'Taken, back to the message')
status, body, _ = one.get(headers['Location'][len(address):] if headers['Location'].startswith('http') else headers['Location'])
work_section = section(body)
check('Sie bearbeiten diese Anfrage.' in body and 'In Bearbeitung' in work_section and '>Sie<' in work_section and 'Erledigen</button>' in work_section and 'Zuständigkeit freigeben' in work_section
      and '<option value="92">Flow user 92</option>' in work_section and 'value="93"' not in work_section and 'value="91"' not in work_section and 'Übernehmen' not in work_section, 'Actions of the employee responsible')
status, _, headers = action(two, PUMPE, 'take', 0)
check(status == 302 and 'conflict' in headers['Location'] and state(PUMPE)['workuserid'] == '91', 'Outdated view: conflict')
status, body, _ = two.get(f'/mail/index/message/id/{PUMPE}?notice=conflict')
check('Diese Anfrage wurde inzwischen geändert.' in body and 'Flow user 91' in section(body) and 'Zuletzt geändert von Flow user 91' in body and 'Übernehmen</button>' in section(body) and 'Erledigen' not in section(body),
      'Conflict shows the current employee; a colleague may only take over')
check('conflict' in action(one, PUMPE, 'assign', 1, user=93)[2]['Location'] and 'conflict' in action(one, PUMPE, 'assign', 1, user=94)[2]['Location'] and state(PUMPE)['workuserid'] == '91', 'Handover only to editors of the mailbox')
check('work_assign' in action(one, PUMPE, 'assign', 1, user=92)[2]['Location'] and state(PUMPE)['workuserid'] == '92', 'Handed over')
status, _, headers = action(two, PUMPE, 'done', 2)
check(status == 302 and 'work_done' in headers['Location'] and '/message/' not in headers['Location'] and state(PUMPE)['workstate'] == 'done', 'Done, back to the list: ' + headers['Location'])
check('Die Anfrage ist erledigt.' in two.get(headers['Location'][len(address):] if headers['Location'].startswith('http') else headers['Location'])[1], 'Done notice in the list')
check('work_reopen' in action(reader, PUMPE, 'reopen', 3)[2].get('Location', '') or action(reader, PUMPE, 'reopen', 3)[0] == 403, 'Reader cannot reopen')
check(state(PUMPE)['workstate'] == 'done' and 'work_reopen' in action(one, PUMPE, 'reopen', 3)[2]['Location'] and state(PUMPE)['workstate'] == 'open', 'Reopened')
status, body, _ = one.get(f'/mail/index/message/id/{OLD}')
check('Ohne Bearbeitungsstatus' in section(body) and 'Übernehmen</button>' in section(body), 'Messages without a state can be taken')
check(state(OLD)['workstate'] is None and one.post(f'/mail/index/read/id/{OLD}', {})[0] in (200, 302) and state(OLD)['workstate'] is None, 'Reading does not take over')

# Without a processing state: messages of shared mailboxes only, latest retrieved first, no counter; readers may filter.
canwork = lambda user: php(f'echo json_encode($db->fetchOne("SELECT canwork FROM mailboxuser WHERE mailboxid = {team} AND userid = {int(user)}"));')
reads = lambda: php('echo json_encode($db->fetchAll("SELECT mailmessageid, userid, seen, serverstate FROM mailmessageuser ORDER BY mailmessageid, userid"));')
rows = lambda body: re.findall(r'/mail/index/message/id/(\d+)', body[body.index('<tbody'):]) if '<tbody' in body else []
status, body, _ = one.get('/mail/index?work=none')
nav = body[body.index('class="dw-mail-work-filter"'):body.index('</nav>', body.index('class="dw-mail-work-filter"'))]
check(status == 200 and re.search(r'is-active" href="[^"]*work=none" aria-current="page">Ohne Bearbeitungsstatus</a>', nav) and 'zuletzt abgerufene zuerst' in body, 'Filter without a state active, its order explained, no counter')
listed = list(dict.fromkeys(rows(body)))
check(listed == [str(LATE), str(OLD)], 'Late message first, the personal message and all requests excluded: ' + json.dumps(listed))
status, body, _ = reader.get('/mail/index?work=none')
check(status == 200 and list(dict.fromkeys(rows(body))) == [str(LATE), str(OLD)], 'Readers may filter')
status, body, _ = reader.get(f'/mail/index/message/id/{LATE}?work=none')
check('/mail/index/work' not in body and action(reader, LATE, 'take', 0)[0] == 403 and state(LATE)['workstate'] is None, 'Readers cannot take over')
status, body, _ = one.get('/mail/index?work=none&q=nichtvorhanden')
check(status == 200 and 'Keine passenden Nachrichten gefunden.' in body and not rows(body) and 'name="work" value="none"' in body, 'Empty hit list keeps the selection')
php(f"$db->update('mailmessage', ['workstate' => 'done'], ['id IN (?)' => [{OLD}, {LATE}]]); echo 'null';")
status, body, _ = one.get('/mail/index?work=none')
check(status == 200 and 'Keine Nachrichten ohne Bearbeitungsstatus.' in body and 'zuletzt abgerufene zuerst' not in body, 'Empty selection explained')
php(f"$db->update('mailmessage', ['workstate' => null], ['id IN (?)' => [{OLD}, {LATE}]]); echo 'null';")
check(foreign.get('/mail/index?work=none')[0] == 200 and not rows(foreign.get('/mail/index?work=none')[1]) and 'dw-mail-work-filter' not in foreign.get('/mail/index')[1], 'Other tenant: no filter, nothing found')
check(not rows(one.get(f'/mail/index?mailbox={own}&work=none')[1]), 'Personal mailbox: nothing without a processing state')
# Back from a message to the same selection; taken over, the message leaves it and appears in the own processing.
status, body, _ = one.get(f'/mail/index/message/id/{LATE}?work=none&q=abgerufen')
back = re.search(r'<a class="dw-mail-pager__back" href="(/mail[^"?]*\?[^"]*)">Zurück zur Liste</a>', body)
check(status == 200 and back and 'work=none' in back.group(1) and 'q=abgerufen' in back.group(1) and 'name="work" value="none"' in section(body), 'Return to the selection kept')
check(list(dict.fromkeys(rows(one.get(html.unescape(back.group(1)))[1]))) == [str(LATE)], 'Return lists the same selection')
status, _, headers = action(one, LATE, 'take', 0, work='none')
check(status == 302 and 'work_take' in headers['Location'] and 'work=none' in headers['Location'] and state(LATE)['workuserid'] == '91', 'Taken over from the selection')
check(action(two, LATE, 'take', 0)[2]['Location'].find('conflict') > 0 and state(LATE)['workuserid'] == '91', 'Outdated view of a colleague: conflict')
check(list(dict.fromkeys(rows(one.get('/mail/index?work=none')[1]))) == [str(OLD)] and str(LATE) in rows(one.get('/mail/index?work=mine')[1]), 'Gone from the selection, in the own processing')
reset()
# Marking the hits as read: same subset, own read state only; an invalid filter is refused instead of widening the action.
php(f"$db->delete('mailmessageuser', ['mailmessageid IN (?)' => [{OLD}, {LATE}]]); echo 'null';")
before = reads()
check(one.post('/mail/index/readall', {'work': 'bogus'})[0] == 404 and one.post('/mail/index/readall', {'work[]': 'none'})[0] == 404 and reads() == before, 'Invalid filter refused, nothing marked')
check(one.post('/mail/index/readall', {'work': 'none'}, token=False)[0] == 403 and reads() == before, 'No token, nothing marked')
status, _, headers = one.post('/mail/index/readall', {'work': 'none'})
after = reads()
added = [row for row in after if row not in before]
check(status == 302 and 'work=none' in headers['Location'] and 'notice=readall' in headers['Location'] and sorted(int(row['mailmessageid']) for row in added) == sorted([OLD, LATE])
      and all(row['userid'] == '91' and row['seen'] == '1' and row['serverstate'] is None for row in added) and all(row in after for row in before), 'Only own read states of the selection, no server change: ' + json.dumps(added))
check(all(state(message)['workstate'] is None for message in [OLD, LATE]) and state(PUMPE)['workstate'] == 'open' and 'is-unread' in one.get(f'/mail/index?mailbox={own}')[1], 'No state changed, personal message still unread')

# Edit permission per member: administrators only, POST with the token.
status, body, _ = admin.get(f'/mail/mailbox/view/id/{team}')
members = body[body.index('Flow user 91'):]
check(status == 200 and 'Lesen und gemeinsam bearbeiten' in members and '>Lesen<' in members and 'Bearbeiten erlauben' in members and 'Nur lesen' in members
      and '<input type="checkbox" name="canwork" value="1"> Darf Anfragen gemeinsam bearbeiten' in body and 'name="canwork" value="1" checked' not in body, 'Members with their permission, add form for reading only by default')
check(admin.post(f'/mail/mailbox/member/id/{team}', {'op': 'work', 'user': 93}, token=False)[0] == 403 and one.post(f'/mail/mailbox/member/id/{team}', {'op': 'work', 'user': 93})[0] in (403, 404)
      and php(f'echo json_encode($db->fetchOne("SELECT canwork FROM mailboxuser WHERE mailboxid = {team} AND userid = 93"));') == '0', 'Only administrators with the token change permissions')
check(admin.post(f'/mail/mailbox/member/id/{team}', {'op': 'work', 'user': 93})[0] == 302 and php(f'echo json_encode($db->fetchOne("SELECT canwork FROM mailboxuser WHERE mailboxid = {team} AND userid = 93"));') == '1', 'Edit permission granted')
check('Übernehmen</button>' in decide(reader.get(f'/mail/index/message/id/{VENTIL}')[1]), 'Granted permission shows the actions, taking at the top')
check(admin.post(f'/mail/mailbox/member/id/{team}', {'op': 'read', 'user': 93})[0] == 302 and action(reader, VENTIL, 'take', 0)[0] == 403, 'Withdrawn at once')
check(admin.post(f'/mail/mailbox/member/id/{team}', {'op': 'work', 'user': 94})[0] == 302 and php(f'echo json_encode($db->fetchOne("SELECT COUNT(*) FROM mailboxuser WHERE mailboxid = {team} AND userid = 94"));') == '0', 'No permission for non-members')
# A member without access (deactivated, deleted or moved to another tenant) stays listed until removed: marked, removal only.
php("$db->update('user', ['activated' => 0], ['id = ?' => 93]); echo 'null';")
for locale, mark, grant, remove in [('de_DE', 'Ohne Zugriff', 'Bearbeiten erlauben', 'Entfernen'), ('en_US', 'No access', 'Allow working on requests', 'Remove')]:
    item = re.search(r'<li><span>Flow user 93.*?</li>', Session(4, locale=locale).get(f'/mail/mailbox/view/id/{team}')[1], re.S)
    check(item is not None and mark in item.group(0) and grant not in item.group(0) and '>' + remove + '<' in item.group(0), 'Member without access not marked: ' + locale)
php("$db->update('user', ['activated' => 1], ['id = ?' => 93]); echo 'null';")

# Adding members: reading only unless the edit permission is chosen explicitly; an existing membership keeps its permission.
member = lambda fields, session=admin, token=True: session.post(f'/mail/mailbox/member/id/{team}', fields, token)
logs = lambda user: php(f'echo json_encode($db->fetchCol("SELECT action FROM mailboxlog WHERE mailboxid = {team} AND userid = {int(user)} ORDER BY id"));')
check(member({'op': 'add', 'user': 95})[0] == 302 and canwork(95) == '0' and logs(95) == ['member_added'], 'Added without the field: reading only')
check(member({'user': 96, 'canwork': '1'})[0] == 302 and canwork(96) == '1' and logs(96) == ['member_added', 'member_work_granted'], 'Explicit choice grants the edit permission, logged')
for value in ['yes', '2', 'on', ' 1', '']:
    check(member({'op': 'add', 'user': 97, 'canwork': value})[0] == 302 and canwork(97) == '0' and member({'op': 'remove', 'user': 97})[0] == 302 and canwork(97) is False, f'Invalid value {value!r} grants nothing')
check(member({'op': 'add', 'user': 97, 'canwork[]': '1'})[0] == 302 and canwork(97) == '0', 'Array value grants nothing')
check(member({'op': 'bogus', 'user': 95, 'canwork': '1'})[0] == 404 and member({'op': ['add'], 'user': 95})[0] in (302, 404) and canwork(95) == '0', 'Unknown operation changes nothing')
check(member({'op': 'add', 'user': 96})[0] == 302 and canwork(96) == '1' and member({'op': 'add', 'user': 95, 'canwork': '1'})[0] == 302 and canwork(95) == '0', 'Re-adding (older form) keeps the permission either way')
check(member({'op': 'read', 'user': 96})[0] == 302 and canwork(96) == '0' and logs(96)[-1] == 'member_work_revoked', 'Revoked')
check(member({'op': 'add', 'user': 95}, token=False)[0] == 403 and member({'op': 'add', 'user': 97, 'canwork': '1'}, one)[0] in (403, 404) and member({'op': 'add', 'user': 97, 'canwork': '1'}, foreign)[0] in (403, 404)
      and canwork(97) == '0', 'Without token, administrator rights or tenant nothing changes')
status, _, headers = member({'op': 'add', 'user': 4, 'canwork': '1'})
check(status == 302 and headers['Location'].endswith('/notice/self') and canwork(4) is False, 'Adding oneself needs the confirmation')
check(member({'op': 'add', 'user': 4, 'confirmself': '1'})[0] == 302 and canwork(4) == '0' and logs(4) == ['member_self_added'], 'Self-added after confirmation, reading only')
for user in [4, 95, 96, 97]:
    member({'op': 'remove', 'user': user})
check(php(f'echo json_encode($db->fetchCol("SELECT userid FROM mailboxuser WHERE mailboxid = {team} ORDER BY userid"));') == ['91', '92', '93'], 'Members restored')

# English.
english = Session(91, locale='en_US')
status, body, _ = english.get(f'/mail/index/message/id/{VENTIL}')
check(status == 200 and 'Assign to me</button>' in decide(body) and 'Open' in section(body), 'English actions')
check(filters(english.get('/mail/index')[1]) == ['All', 'Open', 'Assigned to me', 'Done', 'No processing state'], 'English quick filters')

# Headless Chromium: quick filter, open the request, take it over and finish it, back in the filtered list.
script = r'''
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');const T=TEXT;
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 let step='start';const load=(action,name)=>new Promise((resolve,reject)=>{step=name||step;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step)),15000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,300)};action()});
 const doc=()=>frame.contentDocument;const overflow=()=>doc().documentElement.scrollWidth>frame.clientWidth+1;const small=frame.clientWidth<768;
 const tap=(element)=>{const box=element.getBoundingClientRect();return box.height>=(small?40:24)};
 try {
  await load(()=>frame.src='/mail/index?actor=91&tenant=1&locale=LOCALE','list');
  check(!overflow(),'List layout');
  const filters=[...doc().querySelectorAll('.dw-mail-work-filter__item')];
  check(filters.length===5&&filters[0].classList.contains('is-active')&&filters[1].textContent.includes(T.open)&&filters[1].querySelector('.dw-mail-open-count').textContent==='3','Quick filters');
  check(filters.every(tap),'Quick filters easy to tap');
  await load(()=>filters[1].click(),'open filter');
  check(doc().querySelectorAll('tbody tr[data-mail-row]').length===3&&doc().querySelectorAll('tbody tr[data-mail-row].is-open').length===3&&!overflow(),'Open requests listed');
  const link=[...doc().querySelectorAll('tbody tr[data-mail-row] a')].find(a=>a.textContent.includes('Anfrage Ventil'));
  await load(()=>link.click(),'message');
  const take=[...doc().querySelectorAll('.dw-mail-decide button')].find(b=>b.textContent===T.take);
  check(take&&take.closest('.dw-mail-row-action')&&tap(take)&&take.closest('.dw-mail-work__actions')&&![...doc().querySelectorAll('.dw-mail-work button')].some(b=>b.textContent===T.take&&!b.closest('.dw-mail-decide'))&&!overflow(),'Take offered once, at the top');
  await load(()=>take.click(),'take');
  const work=doc().querySelector('.dw-mail-work');
  check(doc().body.textContent.includes(T.taken)&&work.textContent.includes(T.progress)&&work.textContent.includes(T.you)&&!overflow(),'Taken without a dialog');
  check(doc().querySelector('#mail-work-user')&&[...doc().querySelectorAll('#mail-work-user option')].map(o=>o.textContent).join()==='Flow user 92','Handover to the colleague');
  const done=[...work.querySelectorAll('button')].find(b=>b.textContent===T.done);
  check(done&&done.classList.contains('dw-btn--primary'),'Finish offered');
  await load(()=>done.click(),'done');
  check(frame.contentWindow.location.pathname.startsWith('/mail')&&!frame.contentWindow.location.pathname.includes('message')&&doc().body.textContent.includes(T.finished),'Back to the list');
  check(doc().querySelector('.dw-mail-work-filter__item.is-active').textContent.startsWith(T.open)&&doc().querySelectorAll('tbody tr[data-mail-row]').length===2&&!overflow(),'Same filter, one request less');
  result.textContent='PASS: quick filter, take over and finish without a dialog, back to the filtered list';
 } catch (error) { result.textContent='FAIL after '+step+': '+error.message; }
})();
'''
# Second flow: messages without a state (late retrieval first), take over, back to the selection; then add members as administrator.
script_none = r'''
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');const T=TEXT;
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 let step='start';const load=(action,name)=>new Promise((resolve,reject)=>{step=name||step;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step)),15000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,300)};action()});
 const doc=()=>frame.contentDocument;const overflow=()=>doc().documentElement.scrollWidth>frame.clientWidth+1;const small=frame.clientWidth<768;
 const subjects=()=>[...doc().querySelectorAll('tbody tr[data-mail-row]')].map(r=>r.textContent.includes('Spät abgerufen')?'late':r.textContent.includes('Newsletter alt')?'old':'other');
 try {
  await load(()=>frame.src='/mail/index?actor=91&tenant=1&locale=LOCALE','list');
  const none=[...doc().querySelectorAll('.dw-mail-work-filter__item')].find(a=>a.textContent.trim()===T.none);
  check(none&&!none.querySelector('.dw-mail-open-count')&&none.getBoundingClientRect().height>=(small?40:24),'Filter offered without a counter');
  await load(()=>none.click(),'none filter');
  const order=doc().querySelector('.dw-mail-summary__order');
  check(doc().querySelector('.dw-mail-work-filter__item.is-active').textContent.trim()===T.none&&order&&order.textContent.includes(T.order)&&order.getBoundingClientRect().width>0,'Order explained');
  check(subjects().join()==='late,old'&&!overflow(),'Late retrieval first: '+subjects().join());
  const link=[...doc().querySelectorAll('tbody tr[data-mail-row] a')].find(a=>a.textContent.includes('Spät abgerufen'));
  await load(()=>link.click(),'message');
  const take=[...doc().querySelectorAll('.dw-mail-work button')].find(b=>b.textContent===T.take);
  check(take&&!overflow(),'Take offered');
  await load(()=>take.click(),'take');
  check(doc().body.textContent.includes(T.taken),'Taken');
  const back=[...doc().querySelectorAll('a')].find(a=>a.textContent===T.back);
  await load(()=>back.click(),'back');
  check(doc().querySelector('.dw-mail-work-filter__item.is-active').textContent.trim()===T.none&&subjects().join()==='old'&&!overflow(),'Back to the selection, the message left it');
  await load(()=>frame.src='/mail/mailbox/view/id/TEAM?actor=4&tenant=1&locale=LOCALE','members');
  const form=doc().querySelector('.dw-mail-member-add');const box=form.querySelector('input[name=canwork]');
  check(!box.checked&&!overflow(),'Reading only preselected');
  form.querySelector('select[name=user]').value='95';
  await load(()=>form.querySelector('button[type=submit]').click(),'add reader');
  const right=(name)=>{const item=[...doc().querySelectorAll('.dw-mail-members li')].find(li=>li.textContent.includes(name));return item&&item.querySelector('.dw-mail-member-right').textContent.trim()};
  check(right('Flow user 95')===T.read,'Added for reading');
  const again=doc().querySelector('.dw-mail-member-add');
  check(!again.querySelector('input[name=canwork]').checked,'Form reset to reading only');
  again.querySelector('select[name=user]').value='96';again.querySelector('input[name=canwork]').click();
  await load(()=>again.querySelector('button[type=submit]').click(),'add editor');
  check(right('Flow user 96')===T.work&&right('Flow user 95')===T.read&&!overflow(),'Explicitly granted');
  result.textContent='PASS: late retrieval found first, taken over, back to the selection; members added for reading unless chosen';
 } catch (error) { result.textContent='FAIL after '+step+': '+error.message; }
})();
'''
none_texts = {'de_DE': {'none': 'Ohne Bearbeitungsstatus', 'order': 'zuletzt abgerufene zuerst', 'take': 'Übernehmen', 'taken': 'Sie bearbeiten diese Anfrage.', 'back': 'Zurück zur Liste',
                        'read': 'Lesen', 'work': 'Lesen und gemeinsam bearbeiten'},
              'en_US': {'none': 'No processing state', 'order': 'most recently retrieved first', 'take': 'Assign to me', 'taken': 'This request is now assigned to you.', 'back': 'Back to the list',
                        'read': 'Read', 'work': 'Read and work on requests'}}
unmember = lambda: php(f"$db->delete('mailboxuser', ['mailboxid = ?' => {team}, 'userid IN (?)' => [95, 96]]); echo 'null';")
texts = {'de_DE': {'open': 'Offen', 'take': 'Übernehmen', 'taken': 'Sie bearbeiten diese Anfrage.', 'progress': 'In Bearbeitung', 'you': 'Sie', 'done': 'Erledigen', 'finished': 'Die Anfrage ist erledigt.'},
         'en_US': {'open': 'Open', 'take': 'Assign to me', 'taken': 'This request is now assigned to you.', 'progress': 'In progress', 'you': 'You', 'done': 'Mark as done', 'finished': 'The request is marked as done.'}}
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']
for locale, text in texts.items():
    for width in [1280, 390]:
        reset()
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:900px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>'
                                         % (width, script.replace('LOCALE', locale).replace('TEXT', json.dumps(text))))
        browser = subprocess.run(chromium + ['--virtual-time-budget=60000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-work-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=120)
        match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
        check(match and match.group(1).startswith('PASS:'), f'Browser {locale} {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
        print(f'{locale} {width}px: {match.group(1)}')
        reset()
        unmember()
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:900px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>'
                                         % (width, script_none.replace('LOCALE', locale).replace('TEAM', str(team)).replace('TEXT', json.dumps(none_texts[locale]))))
        browser = subprocess.run(chromium + ['--virtual-time-budget=60000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-none-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=120)
        match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
        check(match and match.group(1).startswith('PASS:'), f'Browser {locale} {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
        print(f'{locale} {width}px: {match.group(1)}')
        reset()
        unmember()
        php(f"$db->update('mailmessage', ['workstate' => 'progress', 'workuserid' => 91, 'workby' => 92, 'workchanged' => '2026-12-13 10:00:00', 'workrevision' => 1], ['id = ?' => {VENTIL}]); echo 'null';")
        query = f'actor=91&tenant=1&locale={locale}'
        for name, path in [('work-list', f'/mail/index?{query}'), ('work-open', f'/mail/index?{query}&work=open'), ('work-message', f'/mail/index/message/id/{VENTIL}?{query}'),
                           ('work-take', f'/mail/index/message/id/{PUMPE}?{query}'), ('work-reader', f'/mail/index/message/id/{LAGER}?actor=93&tenant=1&locale={locale}'),
                           ('work-conflict', f'/mail/index/message/id/{LAGER}?{query}&notice=conflict'), ('work-members', f'/mail/mailbox/view/id/{team}?actor=4&tenant=1&locale={locale}'),
                           ('work-none', f'/mail/index?{query}&work=none')]:
            target = shots/f'{name}-{locale[:2]}-{width}.png'
            subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{1000 if width > 500 else 1600}', '--screenshot='+str(target),
                                       '--user-data-dir='+str(work/f'chromium-work-shot-{width}'), address+path], capture_output=True, timeout=60)
            check(target.stat().st_size > 5000, 'Screenshot ' + target.name)
reset()
export = os.environ.get('DEWAWI_MAIL_SCREENSHOTS')
if export:
    shutil.copytree(shots, export, dirs_exist_ok=True)
print(f'PASS: {checks} shared processing HTTP, CSRF, rights and browser checks')
