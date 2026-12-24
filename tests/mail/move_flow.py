"""Moving messages on the mail server (E4.3) over loopback HTTP with the real ACL and CSRF plugins and the synthetic IMAP
server, then headless Chromium in German and English at 1280/390 px with screenshots: the move bar of a list of one
mailbox (named, with the number selected, all messages over all pages without the unticked rows), archive, spam and
trash, the outcome with undo, one message from its page, a shared mailbox (applies to all members; readers see no
move), all inboxes together (one bar over the mailboxes the user may move in, one job each, one undo), and refused
requests (GET, no token, reader, other tenant, invalid target, id or selection, a changed list).
No model is called."""
from pathlib import Path
import http.cookiejar
import json
import os
import re
import subprocess
import sys
import time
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
    result = subprocess.run(['php'], input='<?php require ' + json.dumps(str(root/'tests/mail/bootstrap.php')) + '; require ' + json.dumps(str(root/'tests/mail/imap_helpers.php'))
                            + '; $db = Mail_Model_Database::adapter(); ' + code, capture_output=True, text=True, env=dict(os.environ, DEWAWI_MAIL_TEST=str(work)), timeout=120)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)
    return json.loads(result.stdout or 'null')


# 2401 owns the personal mailbox "Unterwegs" (60 messages, two pages); in the shared "Lager" 2402 may move and 2403 reads;
# 2404 belongs to tenant 2. Both mailboxes are retrieved from the synthetic server, which offers MOVE.
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
imapControl(['op' => 'configure', 'listener' => 'main', 'flags' => ['move' => true]]);
foreach ([2401 => 1, 2402 => 1, 2403 => 1, 2404 => 2] as $user => $client) $db->insert('user', ['id' => $user, 'name' => 'Person ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$mailbox = static function (string $account, string $name, string $type, ?int $owner, array $members) use ($db, $now, $fixture): int {
	$db->insert('mailbox', ['clientid' => 1, 'name' => $name, 'address' => $account . '@mail.test', 'type' => $type, 'owneruserid' => $owner, 'created' => $now, 'imaphost' => 'mail.test',
		'imapport' => $fixture['ports']['main'], 'imapsecurity' => 'tls', 'imapuser' => $fixture['accounts'][$account]['user'], 'credentialsource' => 'imap', 'syncenabled' => 1]);
	$box = (int)$db->lastInsertId();
	$db->update('mailbox', DEEC_Mail_Credentials::encrypt($db, 1, $box, $fixture['accounts'][$account]['password']), ['id = ?' => $box]);
	$row = $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$box]);
	$db->update('mailbox', ['authfingerprint' => Mail_Service_Account::fingerprint($row, 'imap', Mail_Service_Account::own($row))], ['id = ?' => $box]);
	foreach ($members as $user => [$canWork, $canMove]) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => $user, 'canwork' => $canWork, 'canmove' => $canMove, 'created' => $now]);
	imapControl(['op' => 'folders', 'mailbox' => $account, 'folders' => [['name' => 'INBOX'], ['name' => 'Sent', 'attributes' => ['\\Sent']], ['name' => 'Archive', 'attributes' => ['\\Archive']],
		['name' => 'Junk', 'attributes' => ['\\Junk']], ['name' => 'Trash', 'attributes' => ['\\Trash']]]]);
	for ($run = 0; $run < 10; $run++) {
		$db->update('mailbox', ['syncrequested' => gmdate('Y-m-d H:i:s'), 'nextattempt' => null], ['id = ?' => $box]);
		if ((new Mail_Service_Sync($db))->run(1, $box, microtime(true) + 60)['status'] === 'ok') break;
	}
	return $box;
};
imapControl(['op' => 'generate', 'mailbox' => 'moveflow', 'prefix' => 'Unterwegs', 'count' => 60]);
imapControl(['op' => 'generate', 'mailbox' => 'moveflowshared', 'prefix' => 'Lager', 'count' => 4]);
$own = $mailbox('moveflow', 'Unterwegs', 'personal', 2401, [2401 => [0, 0]]);
$team = $mailbox('moveflowshared', 'Lager', 'shared', null, [2402 => [1, 1], 2403 => [0, 0]]);
echo json_encode(['own' => $own, 'team' => $team, 'ids' => array_map('intval', $db->fetchCol('SELECT id FROM mailmessage WHERE mailboxid = ? ORDER BY id', [$own])),
	'teamids' => array_map('intval', $db->fetchCol('SELECT id FROM mailmessage WHERE mailboxid = ? ORDER BY id', [$team]))]);
''')
own, team, ids, teamids = seed['own'], seed['team'], seed['ids'], seed['teamids']
check(len(ids) == 60 and len(teamids) == 4, 'Retrieved from the synthetic server')
server = lambda folder='INBOX', account='moveflow': php(f"echo json_encode(imapControl(['op' => 'state'])['uids'][{json.dumps(account if folder == 'INBOX' else account + ':' + folder)}] ?? []);")
located = lambda: php(f"echo json_encode(array_map('intval', $db->fetchPairs('SELECT folder, COUNT(*) FROM mailmessage WHERE mailboxid = {own} AND serverremoved IS NULL GROUP BY folder ORDER BY folder')));")
# Requests of this flow only: tests/mail/move.php runs before it on the same fixture.
jobs = lambda: php(f"echo json_encode((int)$db->fetchOne('SELECT COUNT(*) FROM mailmove WHERE mailboxid IN ({own}, {team})'));")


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

    def post(self, path, fields, token=True, xhr=False):
        if token:
            fields = list(fields.items()) if isinstance(fields, dict) else list(fields)
            fields.append(('_csrf', self.token))
        return self.open(path, urllib.parse.urlencode(fields).encode(), {'Content-Type': 'application/x-www-form-urlencoded'} | ({'X-Requested-With': 'XMLHttpRequest'} if xhr else {}))

    def script(self, path, fields=None, token=True):
        """A request of the list's script: the JSON answer with its status."""
        status, body, headers = self.post(path, fields, token, True) if fields is not None else self.open(path, None, {'X-Requested-With': 'XMLHttpRequest'})
        return status, json.loads(body) if 'application/json' in (headers.get('Content-Type') or '') else body


def form(body):
    """Hidden fields of the move bar, its target buttons and the rows that can be ticked."""
    bar = re.search(r'<form class="dw-mail-move" id="mail-pick".*?</form>', body, re.S)
    if not bar:
        return None
    fields = {name: value for name, value in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', bar.group(0)) if name != '_csrf'}
    return {'fields': fields, 'targets': re.findall(r'name="target" value="([a-z]+)"', bar.group(0)), 'picks': [int(v) for v in re.findall(r'form="mail-pick" name="pick\[\]" value="(\d+)"', body)]}


owner, member, reader, foreign = Session(2401), Session(2402), Session(2403), Session(2404, tenant=2)
location = lambda answer: answer[2].get('Location') or ''
query = lambda url: urllib.parse.parse_qs(urllib.parse.urlparse(url).query)

# --- The bar: one named mailbox, its targets and rows -------------------------------------------------------------------
status, body, _ = owner.get(f'/mail/index?mailbox={own}')
bar = form(body)
check(status == 200 and bar and bar['targets'] == ['archive', 'junk', 'trash'] and len(bar['picks']) == 50 and 'Verschieben im Postfach „Unterwegs“' in body
      and 'Alle 60 Nachrichten dieser Liste auswählen (alle Seiten)' in body and 'Gilt für alle Mitglieder' not in body, 'Owner: the bar names the mailbox, 50 rows to tick, three targets')
# All inboxes together (the bare list now opens the inbox shown last, so the place is named): the one mailbox the owner
# may move in, named as such.
together = owner.get('/mail/index?all=1')[1]
check(form(together) and form(together)['fields'].get('all') == '1' and 'mailbox' not in form(together)['fields'] and 'Verschieben im Postfach „Unterwegs“' in together
      and form(together)['fields']['digest'] != bar['fields']['digest'], 'All inboxes together: the bar of its one mailbox')
page2 = form(owner.get(f'/mail/index?mailbox={own}&page=2')[1])
check(page2 and len(page2['picks']) == 10 and page2['fields']['digest'] == bar['fields']['digest'] and page2['fields']['upto'] == bar['fields']['upto'] and page2['fields']['token'] != bar['fields']['token'],
      'Page 2: the same list, its own rows and request token')
teambody = member.get(f'/mail/index?mailbox={team}')[1]
check(form(teambody) and 'Gemeinsames Postfach: Das Verschieben gilt auf dem Mailserver für alle Mitglieder.' in teambody, 'Member with the move permission: shared note')
check(form(reader.get(f'/mail/index?mailbox={team}')[1]) is None and 'name="pick[]"' not in reader.get(f'/mail/index?mailbox={team}')[1], 'Reader: no move')
message = owner.get(f'/mail/index/message/id/{ids[0]}?mailbox={own}')[1]
check('class="dw-mail-move-one"' in message and '>Archivieren<' in message and '>In den Papierkorb<' in message, 'Message page: single move')
check('class="dw-mail-move-one"' not in reader.get(f'/mail/index/message/id/{teamids[0]}?mailbox={team}')[1], 'Reader message page: no move')

# --- Refused requests ---------------------------------------------------------------------------------------------------
# The rows ticked are those of the page that shows them; the other page did not offer them for moving.
holder, other = (bar, page2) if str(ids[0]) in bar['fields']['shown'].split(',') else (page2, bar)
base = dict(holder['fields'], target='archive')
pick = [('pick[]', ids[0]), ('pick[]', ids[1])]
check(str(ids[1]) in holder['fields']['shown'].split(',') and str(ids[0]) not in other['fields']['shown'].split(','), 'Both ticked rows on one page')
refusals = {
    'GET': owner.get(f'/mail/index/move?mailbox={own}&target=archive&pick[]={ids[0]}')[0], 'GET back': owner.get('/mail/index/moveback?move=1')[0],
    'no token': owner.post('/mail/index/move', list(base.items()) + pick, token=False)[0], 'reader': reader.post('/mail/index/move', {'id': teamids[0], 'target': 'trash', 'token': 'a' * 32})[0],
    'reader list': reader.post('/mail/index/move', {'mailbox': team, 'target': 'trash', 'token': 'a' * 32, 'pick[]': teamids[0]})[0],
    'other tenant': foreign.post('/mail/index/move', list(base.items()) + pick)[0], 'invalid target': owner.post('/mail/index/move', list(dict(base, target='delete').items()) + pick)[0],
    'invalid id': owner.post('/mail/index/move', {'id': 'x', 'target': 'archive', 'token': 'a' * 32})[0], 'invalid token': owner.post('/mail/index/move', {'id': ids[0], 'target': 'archive', 'token': 'x'})[0],
    'invalid pick': query(location(owner.post('/mail/index/move', list(base.items()) + [('pick[]', 'x')]))).get('notice'),
    'not offered': query(location(owner.post('/mail/index/move', list(dict(other['fields'], target='archive').items()) + pick))).get('notice'), 'invalid move back': owner.post('/mail/index/moveback', {'move': 'x', 'token': 'a' * 32})[0]}
check(refusals == {'GET': 405, 'GET back': 405, 'no token': 403, 'reader': 403, 'reader list': 403, 'other tenant': 404, 'invalid target': 404, 'invalid id': 404, 'invalid token': 404, 'invalid pick': ['move_none'],
                   'not offered': ['move_mixed'], 'invalid move back': 404} and jobs() == 0 and server('Archive') == [], f'Refused without a request or a change on the server; invalid rows are no selection: {refusals}')
answer = owner.post('/mail/index/move', list(base.items()))
check(answer[0] == 302 and query(location(answer)).get('notice') == ['move_none'] and 'Keine Nachricht zum Verschieben ausgewählt.' in owner.get(location(answer).replace(address, ''))[1], 'Nothing ticked: a notice')
answer = owner.post('/mail/index/move', list(dict(base, everything='1', digest='0' * 64).items()))
check(answer[0] == 302 and query(location(answer)).get('notice') == ['move_changed'] and jobs() == 0, 'A changed list: nothing moved, a notice')

# --- Ticked rows: archived, outcome, undo --------------------------------------------------------------------------------
answer = owner.post('/mail/index/move', list(base.items()) + pick)
target = query(location(answer))
check(answer[0] == 302 and target.get('mailbox') == [str(own)] and 'moved' in target and len(server('Archive')) == 2 and located() == {'Archive': 2, 'INBOX': 58}, 'Two ticked rows archived on the server')
page = owner.get(location(answer).replace(address, ''))[1]
check('Nach „Archiv“ verschoben: 2.' in page and '>Rückgängig machen<' in page and 'dw-alert--success dw-mail-moved' in page, 'Outcome with undo')
moved = target['moved'][0]
undo = re.search(r'name="move" value="(\d+)"><input type="hidden" name="token" value="([0-9a-f]{32})"', page)
check(undo and undo.group(1) == moved and member.post('/mail/index/moveback', {'move': moved, 'token': 'b' * 32})[0] == 404, 'Undo only for the requesting user')
answer = owner.post('/mail/index/moveback', {'move': moved, 'token': undo.group(2), 'mailbox': own})
check(answer[0] == 302 and 'Zurück nach „Posteingang“ verschoben: 2.' in owner.get(location(answer).replace(address, ''))[1] and server('Archive') == [] and located() == {'INBOX': 60}, 'Moved back')
again = owner.post('/mail/index/moveback', {'move': moved, 'token': undo.group(2), 'mailbox': own})
check(again[0] == 302 and query(location(again)).get('moved') == query(location(answer)).get('moved'), 'Undo twice: the same request')

# --- All over all pages without an unticked row ----------------------------------------------------------------------------
bar = form(owner.get(f'/mail/index?mailbox={own}')[1])
shown = [int(v) for v in bar['fields']['shown'].split(',')]
answer = owner.post('/mail/index/move', list(dict(bar['fields'], target='trash', everything='1').items()) + [('pick[]', v) for v in shown[1:]])
page = owner.get(location(answer).replace(address, ''))[1]
check(answer[0] == 302 and 'Nach „Papierkorb“ verschoben: 59.' in page and len(server('Trash')) == 59 and located() == {'INBOX': 1, 'Trash': 59}, 'All 60 without the unticked one: 59 in the trash')
check('Nachrichten: 1' in page and form(page) and len(form(page)['picks']) == 1, 'The list shows what is left')
undo = re.search(r'name="move" value="(\d+)"><input type="hidden" name="token" value="([0-9a-f]{32})"', page)
owner.post('/mail/index/moveback', {'move': undo.group(1), 'token': undo.group(2), 'mailbox': own})
check(located() == {'INBOX': 60} and server('Trash') == [], 'All moved back')

# --- One message from its page; shared mailbox -----------------------------------------------------------------------------
message = owner.get(f'/mail/index/message/id/{ids[5]}?mailbox={own}')[1]
token = re.search(r'class="dw-mail-move-one".*?name="token" value="([0-9a-f]{32})"', message, re.S).group(1)
answer = owner.post('/mail/index/move', {'id': ids[5], 'target': 'junk', 'token': token, 'mailbox': own})
check(answer[0] == 302 and 'Nach „Spam“ verschoben: 1.' in owner.get(location(answer).replace(address, ''))[1] and len(server('Junk')) == 1, 'One message to spam from its page, back to its list')
check(owner.post('/mail/index/move', {'id': ids[5], 'target': 'junk', 'token': token, 'mailbox': own})[2].get('Location') == location(answer) and len(server('Junk')) == 1, 'Double click: the same request')
undo = re.search(r'name="move" value="(\d+)"><input type="hidden" name="token" value="([0-9a-f]{32})"', owner.get(location(answer).replace(address, ''))[1])
owner.post('/mail/index/moveback', {'move': undo.group(1), 'token': undo.group(2), 'mailbox': own})
teambar = form(member.get(f'/mail/index?mailbox={team}')[1])
answer = member.post('/mail/index/move', list(dict(teambar['fields'], target='archive').items()) + [('pick[]', teamids[0])])
check(answer[0] == 302 and 'Nach „Archiv“ verschoben: 1.' in member.get(location(answer).replace(address, ''))[1], 'Shared: archived by the member with the permission')
check(len(server('Archive', 'moveflowshared')) == 1 and len(server('INBOX', 'moveflowshared')) == 3 and reader.get(f'/mail/index?mailbox={team}')[1].count('dw-mail-list__subject') == 3, 'The reader no longer sees it in the INBOX')
undo = re.search(r'name="move" value="(\d+)"><input type="hidden" name="token" value="([0-9a-f]{32})"', member.get(location(answer).replace(address, ''))[1])
member.post('/mail/index/moveback', {'move': undo.group(1), 'token': undo.group(2), 'mailbox': team})
check(len(server('INBOX', 'moveflowshared')) == 4 and php(f"echo json_encode((int)$db->fetchOne('SELECT COUNT(*) FROM mailai WHERE mailboxid IN ({own}, {team})'));") == 0, 'Moved back; no AI work item')

# --- All inboxes together (b-2): one bar over the mailboxes the user may move in, one job each, one undo ------------------
grant = lambda move: php(f"$db->delete('mailboxuser', ['mailboxid = ?' => {team}, 'userid = ?' => 2401]); " + ("" if move is None else f"$db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => {team}, 'userid' => 2401, 'canwork' => 1, 'canmove' => {move}, 'created' => gmdate('Y-m-d H:i:s')]); ") + "echo 'null';")
teamlocated = lambda: php(f"echo json_encode(array_map('intval', $db->fetchPairs('SELECT folder, COUNT(*) FROM mailmessage WHERE mailboxid = {team} AND serverremoved IS NULL GROUP BY folder ORDER BY folder')));")
grant(0)
body = owner.get('/mail/index?all=1')[1]
allbar = form(body)
check(allbar and 'Verschieben im Postfach „Unterwegs“' in body and '· 4 bleiben in Postfächern ohne Berechtigung zum Verschieben' in body and not set(allbar['picks']) & set(teamids)
      and 'Alle 60 Nachrichten dieser Liste auswählen' in body, 'Without the permission in "Lager": the bar of "Unterwegs", the four named as staying, no tick for them')
grant(1)
body = owner.get('/mail/index?all=1')[1]
allbar = form(body)
ownpick, teampick = next(v for v in allbar['picks'] if v in ids), next(v for v in allbar['picks'] if v in teamids)
check('Verschieben in 2 Posteingängen' in body and 'Darunter gemeinsame Postfächer: Das Verschieben gilt dort auf dem Mailserver für alle Mitglieder.' in body and allbar['targets'] == ['archive', 'junk', 'trash']
      and 'Alle 64 Nachrichten dieser Liste auswählen (alle Seiten)' in body and allbar['fields'].get('all') == '1' and 'bleiben in Postfächern' not in body, 'With it: one bar over both inboxes, the shared one named')
english = Session(2401, locale='en_US').get('/mail/index?all=1')[1]
check('Move in 2 inboxes' in english and 'Shared mailboxes among them' in english, 'English')
before = jobs()
refused = {'reader': query(location(reader.post('/mail/index/move', list(dict(allbar['fields'], target='archive').items()) + [('pick[]', teampick)]))).get('notice'),
           'other tenant': foreign.post('/mail/index/move', list(dict(allbar['fields'], target='archive').items()) + [('pick[]', ownpick)])[0],
           'not offered': query(location(owner.post('/mail/index/move', list(dict(allbar['fields'], target='archive', shown=str(ownpick)).items()) + [('pick[]', ownpick), ('pick[]', teampick)]))).get('notice'),
           'changed': query(location(owner.post('/mail/index/move', list(dict(allbar['fields'], target='archive', everything='1', digest='0' * 64).items())))).get('notice'),
           'result of 21': owner.script('/mail/index/moveresult?move=' + ','.join(str(v) for v in range(1, 23)))[0], 'result word': owner.script('/mail/index/moveresult?move=1,x')[0]}
check(refused == {'reader': ['move_changed'], 'other tenant': 404, 'not offered': ['move_mixed'], 'changed': ['move_changed'], 'result of 21': 404, 'result word': 404} and jobs() == before,
      f'Refused without a request: {refused}')
# Ticked rows of both mailboxes, without scripts: one job each, one outcome, one undo.
answer = owner.post('/mail/index/move', list(dict(allbar['fields'], target='archive').items()) + [('pick[]', ownpick), ('pick[]', teampick)])
target = query(location(answer))
page = owner.get(location(answer).replace(address, ''))[1]
moved = target.get('moved', [''])[0]
check(answer[0] == 302 and re.fullmatch(r'\d+,\d+', moved) and target.get('all') == ['1'] and jobs() == before + 2 and located() == {'Archive': 1, 'INBOX': 59} and teamlocated() == {'Archive': 1, 'INBOX': 3}
      and 'Nach „Archiv“ verschoben: 2.' in page and len(server('Archive')) == 1 and len(server('Archive', 'moveflowshared')) == 1, f'Two ticked rows of two mailboxes archived, one job each: {target}')
check(owner.post('/mail/index/move', list(dict(allbar['fields'], target='archive').items()) + [('pick[]', ownpick), ('pick[]', teampick)])[2].get('Location') == location(answer) and jobs() == before + 2, 'Double click: the same jobs')
check('data-mail-moved' not in member.get(location(answer).replace(address, ''))[1], 'Another user sees no outcome')
undo = re.search(r'name="move" value="(\d+,\d+)"><input type="hidden" name="token" value="([0-9a-f]{32},[0-9a-f]{32})"', page)
check(undo and undo.group(1) == moved, 'One undo for both')
check(owner.post('/mail/index/moveback', {'move': moved, 'token': undo.group(2).split(',')[0], 'all': '1'})[0] == 404 and member.post('/mail/index/moveback', {'move': moved, 'token': undo.group(2), 'all': '1'})[0] == 302
      and located() == {'Archive': 1, 'INBOX': 59}, 'Undo: one token per job; another user moves nothing back')
answer = owner.post('/mail/index/moveback', {'move': moved, 'token': undo.group(2), 'all': '1'})
check(answer[0] == 302 and 'Zurück nach „Posteingang“ verschoben: 2.' in owner.get(location(answer).replace(address, ''))[1] and located() == {'INBOX': 60} and teamlocated() == {'INBOX': 4}, 'Both moved back')
# With scripts: the same over JSON, from the bar of the list shown again (a new token); all over all pages without an unticked row.
allbar = form(owner.get('/mail/index?all=1')[1])
status, result = owner.script('/mail/index/move', list(dict(allbar['fields'], target='trash').items()) + [('pick[]', ownpick), ('pick[]', teampick)])
check(status == 200 and result['state'] == 'done' and result['moved'] == 2 and re.fullmatch(r'\d+,\d+', str(result['job'])) and (result['back'] or {}).get('move') == result['job'] and result['counts']['total'] == 62
      and owner.script(f'/mail/index/moveresult?move={result["job"]}&all=1')[1]['moved'] == 2 and member.script(f'/mail/index/moveresult?move={result["job"]}')[0] == 404, f'Script: two in the trash, the outcome only for the owner: {result}')
status, back = owner.script('/mail/index/moveback', {'move': result['back']['move'], 'token': result['back']['token'], 'all': '1'})
check(status == 200 and back['state'] == 'done' and back['moved'] == 2 and located() == {'INBOX': 60} and teamlocated() == {'INBOX': 4}, f'Script undo: both back: {back}')
allbar = form(owner.get('/mail/index?all=1')[1])
shownall = [int(v) for v in allbar['fields']['shown'].split(',')]
answer = owner.post('/mail/index/move', list(dict(allbar['fields'], target='junk', everything='1').items()) + [('pick[]', v) for v in shownall if v != teampick])
page = owner.get(location(answer).replace(address, ''))[1]
check(answer[0] == 302 and 'Nach „Spam“ verschoben: 63.' in page and located() == {'Junk': 60} and teamlocated() == {'INBOX': 1, 'Junk': 3}, 'All 64 without the unticked one: 63 to spam')
undo = re.search(r'name="move" value="(\d+,\d+)"><input type="hidden" name="token" value="([0-9a-f,]+)"', page)
owner.post('/mail/index/moveback', {'move': undo.group(1), 'token': undo.group(2), 'all': '1'})
check(located() == {'INBOX': 60} and teamlocated() == {'INBOX': 4}, 'All moved back')
grant(None)

# --- Direct actions of a row: one click per message, from the location shown, with undo (order part 2) ---------------------
def acts(body):
    """Rows in page order: the hidden fields of the row's move form, its targets, the titles and whether it is shared."""
    found = {}
    for rid, html in re.findall(r'<tr class="[^"]*" data-mail-row="(\d+)">(.*?)</tr>', body, re.S):
        own_form = re.search(r'<form class="dw-mail-acts__form".*?</form>', html, re.S)
        found[int(rid)] = {'fields': {k: v for k, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', own_form.group(0)) if k != '_csrf'} if own_form else None,
                           'targets': re.findall(r'name="target" value="([a-z]+)"', own_form.group(0)) if own_form else [],
                           'titles': re.findall(r'data-mail-act="[a-z]+"', html) and re.findall(r'title="([^"]+)" aria-label', html), 'shared': 'data-mail-act-shared' in html}
    return found


chips = lambda body: {name: int(number) for name, number in re.findall(r'data-mail-view="([a-z]+)">[^<]*<strong class="dw-mail-views__count">(\d+)</strong>', body)}
listing = owner.get(f'/mail/index?mailbox={own}')[1]
rows = acts(listing)
order = list(rows)
check(len(rows) == 50 and all(r['targets'] == ['archive', 'junk', 'trash'] and r['fields']['mailbox'] == str(own) and re.fullmatch(r'[0-9a-f]{32}', r['fields']['at']) for r in rows.values())
      and len({r['fields']['token'] for r in rows.values()}) == 50 and rows[order[0]]['titles'] == ['Archivieren', 'Spam', 'Papierkorb'], 'Every row: archive, spam and trash from its location, each with its own request')
combined = acts(owner.get('/mail/index?all=1')[1])
check(len(combined) == 50 and all(r['fields'] and r['fields'].get('all') == '1' and r['targets'] == ['archive', 'junk', 'trash'] for r in combined.values()), 'All inboxes together: the actions of each row')
teamrows = acts(member.get(f'/mail/index?mailbox={team}')[1])
check(len(teamrows) == 4 and all(r['shared'] and r['titles'][0] == 'Archivieren – Gilt für alle Mitglieder' for r in teamrows.values()), 'Shared mailbox: a move applies to all members')
check(all(r['fields'] is None for r in acts(reader.get(f'/mail/index?mailbox={team}')[1]).values()) and all(r['fields'] is None for r in acts(reader.get('/mail/index?all=1')[1]).values()), 'Reader: no move in a row')
# Refused requests of the script: GET, no CSRF token, reader, other tenant, unknown move result.
teamfields = dict(teamrows[list(teamrows)[0]]['fields'], target='archive')
requested = jobs()
scripted = {'GET': owner.script('/mail/index/move?id=%d&target=archive' % order[0])[0], 'no token': owner.script('/mail/index/move', dict(rows[order[0]]['fields'], target='archive'), token=False)[0],
            'reader': reader.script('/mail/index/move', teamfields), 'other tenant': foreign.script('/mail/index/move', dict(rows[order[0]]['fields'], target='archive'))}
check(scripted['GET'] == 405 and scripted['no token'] == 403 and scripted['reader'][0] == 403 and scripted['reader'][1]['ok'] is False and scripted['other tenant'][0] == 404 and jobs() == requested and located() == {'INBOX': 60},
      f'Refused requests of the script: nothing requested: {scripted}')
# One click: the row's message to the archive, the answer of the script with the numbers of the list and the move back.
# The row leaves the page at the click; the answer confirms the move on the server (timed over loopback HTTP).
started = time.perf_counter()
status, result = owner.script('/mail/index/move', dict(rows[order[0]]['fields'], target='archive'))
confirmed = round((time.perf_counter() - started) * 1000)
check(status == 200 and result['ok'] and result['state'] == 'done' and result['message'] == 'Archiviert.' and result['moved'] == 1 and result['back'] and located() == {'Archive': 1, 'INBOX': 59}, f'Archived with one click: {result}')
after = owner.get(f'/mail/index?mailbox={own}')[1]
shown_chips = chips(after)
check(shown_chips.get('open') == result['counts']['open'] and all(shown_chips.get(name) == number for name, number in result['counts']['ranks'].items() if number) and order[0] not in acts(after),
      f'The numbers of the answer are those of the list: {result["counts"]} {shown_chips}')
check(owner.script('/mail/index/move', dict(rows[order[0]]['fields'], target='archive'))[1]['job'] == result['job'] and len(server('Archive')) == 1, 'Double click: the same request')
print(f'Row move confirmed on the synthetic IMAP server in {confirmed} ms, with the new numbers of the list')
check(member.script(f'/mail/index/moveresult?move={result["job"]}')[0] == 404 and owner.script(f'/mail/index/moveresult?move={result["job"]}&mailbox={own}')[1]['state'] == 'done', 'The outcome only for the requesting user')
status, back = owner.script('/mail/index/moveback', dict(result['back'], mailbox=own))
check(status == 200 and back['state'] == 'done' and back['message'] == 'Zurückgeholt.' and located() == {'INBOX': 60} and back['counts']['open'] == chips(owner.get(f'/mail/index?mailbox={own}')[1]).get('open'), f'Undone: {back}')
# A message moved elsewhere meanwhile (second window) stays there: the row's request finds another location.
stale = rows[order[1]]['fields']
fresh = acts(owner.get(f'/mail/index?mailbox={own}')[1])[order[1]]['fields']
status, junk = owner.script('/mail/index/move', dict(fresh, target='junk'))
status, refused = owner.script('/mail/index/move', dict(stale, target='trash', token='c' * 32))
check(junk['state'] == 'done' and status == 200 and refused['ok'] is False and refused['state'] == 'changed' and refused['message'] == 'Die Nachricht liegt inzwischen an einem anderen Ort und bleibt dort.'
      and located() == {'INBOX': 59, 'Junk': 1} and server('Trash') == [], f'Moved elsewhere meanwhile: it stays there: {refused}')
# The list with the outcome of a move that left a message (stored as the move records it), with the navigation of several
# mailboxes (2401 reads "Lager" meanwhile) and the open matters first: 1.2.0 failed there once it had named the reason.
left = php(f"""$db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => {team}, 'userid' => 2401, 'created' => gmdate('Y-m-d H:i:s')]);
    $db->insert('mailmove', ['clientid' => 1, 'mailboxid' => {own}, 'userid' => 2401, 'token' => str_repeat('d', 32), 'folder' => 'INBOX', 'target' => 'Trash', 'targetrole' => 'trash',
    'state' => 'done', 'total' => 1, 'created' => gmdate('Y-m-d H:i:s'), 'finished' => gmdate('Y-m-d H:i:s')]); $move = (int)$db->lastInsertId();
    $db->query("INSERT INTO mailmoveitem (moveid, clientid, mailmessageid, uidvalidity, uid, state, reason) SELECT ?, clientid, id, uidvalidity, uid, 'remaining', 'changed' FROM mailmessage WHERE id = ?", [$move, {ids[2]}]);
    echo json_encode($move);""")
for path in [f'/mail/index?mailbox={own}&moved={left}', f'/mail/index?moved={left}', f'/mail/index?mailbox={own}&view=open&moved={left}']:
    status, outcome, _ = owner.get(path)
    check(status == 200 and 'data-mail-moved-remaining="changed"' in outcome and 'dw-mail-nav__all' in outcome and '</html>' in outcome, f'The outcome of a move that left a message: {path} {status} {outcome[-400:]}')
php(f"$db->query('DELETE FROM mailmoveitem WHERE moveid = {left}'); $db->query('DELETE FROM mailmove WHERE id = {left}'); $db->query('DELETE FROM mailboxuser WHERE mailboxid = {team} AND userid = 2401');")
owner.script('/mail/index/moveback', dict(junk['back'], mailbox=own))
# The combined list: the move of one row of a shared mailbox, named for every member, and undone.
status, result = member.script('/mail/index/move', dict(acts(member.get('/mail/index?all=1')[1])[list(teamrows)[0]]['fields'], target='trash'))
check(result['state'] == 'done' and result['message'] == 'In den Papierkorb verschoben.' and len(server('Trash', 'moveflowshared')) == 1 and result['counts'] is not None, f'All inboxes: one row of the shared mailbox: {result}')
member.script('/mail/index/moveback', dict(result['back'], all='1'))
# Without scripts: the row's form returns to the same list and page with the outcome.
second = acts(owner.get(f'/mail/index?mailbox={own}&page=2')[1])
answer = owner.post('/mail/index/move', dict(second[list(second)[0]]['fields'], target='archive'))
target = query(location(answer))
check(answer[0] == 302 and target.get('page') == ['2'] and target.get('mailbox') == [str(own)] and 'moved' in target and 'Nach „Archiv“ verschoben: 1.' in owner.get(location(answer).replace(address, ''))[1], 'Without scripts: back to page 2 with the outcome')
undo = re.search(r'name="move" value="(\d+)"><input type="hidden" name="token" value="([0-9a-f]{32})"', owner.get(location(answer).replace(address, ''))[1])
owner.post('/mail/index/moveback', {'move': undo.group(1), 'token': undo.group(2), 'mailbox': own})
check(located() == {'INBOX': 60} and len(server('INBOX', 'moveflowshared')) == 4, 'Everything back after the row actions')

# --- Anchored pages: "Weiter" continues after the last row shown, whatever left or arrived meanwhile ----------------------
listing = owner.get(f'/mail/index?mailbox={own}')[1]
first_rows = list(acts(listing))
following = list(acts(owner.get(f'/mail/index?mailbox={own}&page=2')[1]))
next_link = re.search(r'<a class="dw-btn" href="([^"]+)" rel="next">', listing).group(1).replace('&amp;', '&')
check(len(first_rows) == 50 and len(following) == 10 and re.search(r'[?&]page=2&after=\d{14}\.\d+$', next_link), f'Page 1 links to page 2 with the key of its last row: {next_link}')
# Three rows of page 1 archived by the script (no reload) and a new message: page 2 is still exactly the rest.
gone = [owner.script('/mail/index/move', dict(acts(listing)[rid]['fields'], target='archive'))[1] for rid in first_rows[:3]]
fresh = php(f"$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => {own}, 'sourcekey' => hash('sha256', 'anchor-new'), 'source' => 'import', 'folder' => 'INBOX', 'subject' => 'Neu dazwischen',"
            f" 'fromaddress' => 'neu@kunde.test', 'receivedutc' => gmdate('Y-m-d H:i:s'), 'attachmentcount' => 0, 'seenatimport' => 0, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/anchor', 'rawsize' => 1,"
            f" 'rawsha256' => str_repeat('c', 64), 'created' => gmdate('Y-m-d H:i:s')]); echo json_encode((int)$db->lastInsertId());")
anchored = owner.get(next_link.replace(address, ''))[1]
counted = list(acts(owner.get(f'/mail/index?mailbox={own}&page=2')[1]))
check(all(g['state'] == 'done' for g in gone) and list(acts(anchored)) == following and fresh not in acts(anchored) and counted != following,
      f'After three moves and a new message page 2 continues at the same row; by its number alone it would skip rows: {list(acts(anchored))[:3]} {counted[:3]}')
check('Seite 2 von 2' in anchored and 'rel="next"' not in anchored and re.search(r'href="[^"]*mailbox=' + str(own) + r'&amp;page=1" rel="prev"', anchored), 'Page 2: its label, no next page, back to page 1 by its number')
# The way back from a message of page 2 and a row's form keep the anchor; an invalid anchor counts the page number.
message = owner.get(f'/mail/index/message/id/{following[0]}?mailbox={own}&page=2&after=' + urllib.parse.quote(query(next_link)['after'][0]))[1]
check('after=' + query(next_link)['after'][0] in message.replace('&amp;', '&') and acts(anchored)[following[0]]['fields'].get('after') == query(next_link)['after'][0], 'The way back and the row forms keep the anchor')
for bad in ['abc', '2026.1', "20261201100000.1' OR 1=1", '20261301100000.' + '9' * 11]:
    status, body, _ = owner.get(f'/mail/index?mailbox={own}&page=2&after=' + urllib.parse.quote(bad))
    check(status == 200 and list(acts(body)) == counted and 'after=' + urllib.parse.quote(bad) not in body, f'An invalid anchor is ignored: {bad}')
check(owner.get(f'/mail/index?mailbox={own}&page=2&after=' + query(next_link)['after'][0])[1].count('data-mail-row=') >= 10 and reader.get(f'/mail/index?mailbox={own}&page=2&after=' + query(next_link)['after'][0])[0] == 404,
      'An anchor opens no other mailbox')
for g in gone:
    owner.script('/mail/index/moveback', dict(g['back'], mailbox=own))
php(f"$db->query('DELETE FROM mailmessage WHERE id = {fresh}');")
check(located() == {'INBOX': 60}, 'Everything back after the anchored pages')

english = Session(2401, locale='en_US').get(f'/mail/index?mailbox={own}')[1]
check('Move in mailbox “Unterwegs”' in english and 'Select all 60 messages of this list (all pages)' in english and '>Move to trash<' in english, 'English')

# --- Headless Chromium -------------------------------------------------------------------------------------------------------
script = r'''
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');const T=TEXT;
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 let step='start';const load=(action,name)=>new Promise((resolve,reject)=>{step=name||step;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step)),15000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,300)};action()});
 const doc=()=>frame.contentDocument;const overflow=()=>doc().documentElement.scrollWidth>frame.clientWidth+1;const small=frame.clientWidth<768;
 const tall=(el)=>el&&el.getBoundingClientRect().height>=(small?44:30);
 const bar=()=>doc().querySelector('form[data-mail-pick]');const buttons=()=>[...bar().querySelectorAll('button[name=target]')];
 const count=()=>doc().querySelector('[data-mail-move-count]').textContent;const picks=()=>[...doc().querySelectorAll('input[name="pick[]"]')];
 try {
  await load(()=>frame.src='/mail/index?mailbox=OWN&actor=2401&tenant=1&locale=LOCALE','list');
  check(bar()&&bar().hidden&&count()==='0'&&buttons().every(b=>b.disabled)&&!overflow(),'No bar without a selection');
  check(picks().length===50&&picks()[0].getAttribute('aria-label').startsWith(T.pick),'Labelled rows');
  picks()[0].click();
  check(!bar().hidden&&!doc().querySelector('[data-mail-move-count-wrap]').hidden&&count()==='1'&&buttons().every(tall),'The bar appears with the first tick');
  picks()[1].click();
  check(count()==='2'&&buttons().every(b=>!b.disabled)&&!overflow(),'Two ticked');
  const all=bar().querySelector('[data-mail-move-all]');all.click();
  check(count()==='60'&&picks().every(p=>p.checked),'All over all pages');
  picks()[3].click();
  const unticked=picks()[3].value;
  const left=()=>doc().querySelector('[data-mail-move-except]'),clear=()=>doc().querySelector('[data-mail-move-clear]');
  check(count()==='59'&&!left().hidden&&left().textContent===T.left.replace('%d','1')&&!clear().hidden&&tall(clear()),'One unticked, named with the way to clear');
  // "All" with its exceptions holds over the pages of the list in this tab.
  await load(()=>doc().querySelector('a[rel=next]').click(),'page 2');
  check(bar()&&!bar().hidden&&bar().querySelector('[data-mail-move-all]').checked&&picks().length===10&&picks().every(p=>p.checked)&&count()==='59','All kept on page 2 with the exception of page 1');
  picks()[0].click();
  check(count()==='58'&&left().textContent===T.left.replace('%d','2')&&bar().querySelector('input[name=except]').value.split(',').length===2&&!overflow(),'Unticked on page 2 too');
  await load(()=>doc().querySelector('a[rel=prev]').click(),'page 1 again');
  check(count()==='58'&&!picks().find(p=>p.value===unticked).checked&&picks().filter(p=>p.checked).length===49,'Back on page 1: its exception kept');
  clear().click();
  check(count()==='0'&&picks().every(p=>!p.checked)&&!bar().querySelector('[data-mail-move-all]').checked&&bar().hidden&&Object.keys(frame.contentWindow.sessionStorage).every(k=>!k.startsWith('dewawi-mail-all:')),'Selection cleared, nothing kept');
  await load(()=>frame.contentWindow.location.reload(),'reload');
  check(count()==='0'&&picks().every(p=>!p.checked),'Nothing selected after a reload');
  picks()[0].click();picks()[1].click();
  const archive=buttons().find(b=>b.textContent===T.archive);
  await load(()=>archive.click(),'archive');
  const outcome=doc().querySelector('.dw-mail-moved');
  check(outcome&&outcome.textContent.includes(T.moved)&&!overflow(),'Outcome shown');
  const undo=[...outcome.querySelectorAll('button')].find(b=>b.textContent===T.undo);
  check(undo&&tall(undo),'Undo button');
  await load(()=>undo.click(),'undo');
  check(doc().querySelector('.dw-mail-moved').textContent.includes(T.back)&&doc().querySelector('[data-mail-move-count]').textContent==='0','Moved back, nothing ticked');
  const link=doc().querySelector('.dw-mail-list__subject a');
  await load(()=>link.click(),'message');
  const one=[...doc().querySelectorAll('.dw-mail-move-one button')];
  check(one.length===3&&one.every(tall)&&!overflow(),'Message page: three targets');
  await load(()=>one.find(b=>b.textContent===T.trash).click(),'trash');
  check(doc().querySelector('.dw-mail-moved').textContent.includes(T.trashed)&&!overflow(),'Back in the list with the outcome');
  await load(()=>[...doc().querySelectorAll('.dw-mail-moved button')].find(b=>b.textContent===T.undo).click(),'undo one');
  result.textContent='PASS: bar with count, all over all pages and unticked rows on two pages, cleared, archived with outcome, undo, one message to the trash and back';
 } catch (error) { result.textContent='FAIL after '+step+': '+error.message; }
})();
'''
texts = {'de_DE': {'pick': 'Auswählen:', 'archive': 'Archivieren', 'trash': 'In den Papierkorb', 'moved': 'Nach „Archiv“ verschoben: 2.', 'undo': 'Rückgängig machen', 'back': 'Zurück nach „Posteingang“ verschoben: 2.',
                     'trashed': 'Nach „Papierkorb“ verschoben: 1.', 'left': '· %d ausgenommen'},
         'en_US': {'pick': 'Select:', 'archive': 'Archive', 'trash': 'Move to trash', 'moved': 'Moved to “Archive”: 2.', 'undo': 'Undo', 'back': 'Moved back to “Inbox”: 2.', 'trashed': 'Moved to “Trash”: 1.', 'left': '· %d left out'}}
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']


def shoot(name, path, width, height=None):
    target = shots/f'{name}-{width}.png'
    subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{height or (1300 if width > 500 else 2600)}', '--screenshot='+str(target),
                               '--user-data-dir='+str(work/f'chromium-move-shot-{width}'), address+path], capture_output=True, timeout=60)
    check(target.stat().st_size > 5000, 'Screenshot ' + target.name)


for locale, text in texts.items():
    for width in [1280, 390]:
        lang = locale[:2]
        q = f'actor=2401&tenant=1&locale={locale}'
        shoot(f'move-list-{lang}', f'/mail/index?mailbox={own}&{q}', width)
        shoot(f'move-message-{lang}', f'/mail/index/message/id/{ids[0]}?mailbox={own}&{q}', width, 900 if width > 500 else 1800)
        shoot(f'move-shared-{lang}', f'/mail/index?mailbox={team}&actor=2402&tenant=1&locale={locale}', width, 900 if width > 500 else 1800)
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:900px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>'
                                         % (width, script.replace('LOCALE', locale).replace('OWN', str(own)).replace('TEXT', json.dumps(text, ensure_ascii=False))))
        browser = subprocess.run(chromium + ['--virtual-time-budget=60000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-move-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=180)
        match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
        check(match and match.group(1).startswith('PASS:'), f'Browser {locale} {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
        print(f'{locale} {width}px: {match.group(1)}')
        check(located() == {'INBOX': 60}, 'Everything moved back after the browser run')
        last = php("echo json_encode((int)$db->fetchOne('SELECT MAX(id) FROM mailmove WHERE restoreof IS NULL AND userid = 2401'));")
        shoot(f'move-outcome-{lang}', f'/mail/index?mailbox={own}&moved={last}&{q}', width, 900 if width > 500 else 1800)
# Direct actions of a row with scripts: the row goes at once and focus passes to the next one, the page, its scroll position
# and another tick stay, the outcome with undo for that move, a double click and a repeated submit request once.
rowscript = r"""
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');const T=TEXT;
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 let step='start';const load=(action,name)=>new Promise((resolve,reject)=>{step=name||step;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step)),15000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,300)};action()});
 const wait=(test,name)=>new Promise((resolve,reject)=>{step=name;const started=performance.now();const tick=()=>{if(test())return resolve(Math.round(performance.now()-started));if(performance.now()-started>15000)return reject(new Error('Timeout'));setTimeout(tick,10)};tick()});
 const doc=()=>frame.contentDocument;const win=()=>frame.contentWindow;const overflow=()=>doc().documentElement.scrollWidth>frame.clientWidth+1;const small=frame.clientWidth<768;
 const rows=()=>[...doc().querySelectorAll('.dw-mail-list tr[data-mail-row]')].filter(r=>!r.hidden);const act=(row,name)=>row.querySelector('[data-mail-act="'+name+'"]');
 const toasts=()=>[...doc().querySelectorAll('[data-mail-toasts] .dw-mail-toast')];const toast=(text,state)=>toasts().find(t=>t.textContent.includes(text)&&(!state||t.classList.contains('dw-mail-toast--'+state)));
 const link=(row)=>row.querySelector('.dw-mail-list__subject > a');
 const total=()=>parseInt(doc().querySelector('[data-mail-total]').textContent.replace(/\D+/g,''),10);
 const unread=(key)=>{const count=doc().querySelector('[data-mail-unread="'+key+'"] .dw-mail-count');return count?parseInt(count.textContent,10):0};
 try {
  await load(()=>frame.src='/mail/index?mailbox=OWN&actor=2401&tenant=1&locale=LOCALE','list');
  win().kept='yes';
  const [first,second,third]=rows();
  const buttons=[...first.querySelectorAll('[data-mail-act]')];
  check(buttons.length===3&&buttons.every(b=>b.getClientRects().length>0&&b.getBoundingClientRect().height>=(small?44:36)&&b.getAttribute('aria-label').length>5)&&!overflow(),'Three labelled actions visible without hover');
  third.querySelector('input[name="pick[]"]').click();
  win().scrollTo(0,small?400:150);const y=win().scrollY;
  const counted=[total(),unread('OWN|INBOX'),unread('all')],gone=first.classList.contains('is-unread')?1:0;
  act(first,'archive').click();
  check(first.hidden&&doc().activeElement===link(second)&&toast(T.pending),'The row goes at once, focus on the next row, a pending note');
  await wait(()=>toast(T.archived,'done'),'archived');
  check(total()===counted[0]-1&&unread('OWN|INBOX')===counted[1]-gone&&unread('all')===counted[2]-(counted[2]?gone:0),'The numbers of the list and the unread ones follow the move: '+[total(),unread('OWN|INBOX')]+' of '+counted);
  check(win().kept==='yes'&&third.querySelector('input[name="pick[]"]').checked&&!doc().querySelector('form[data-mail-pick]').hidden&&Math.abs(win().scrollY-y)<2&&!overflow(),'Same page, scroll position and tick');
  const undo=[...toast(T.archived).querySelectorAll('button')].find(b=>b.textContent===T.undo);
  check(undo&&undo.getBoundingClientRect().height>=(small?44:30),'Undo for this move');
  undo.click();
  await wait(()=>!first.hidden&&toast(T.back,'done'),'undo');
  check(doc().activeElement===link(first)&&total()===counted[0]&&unread('OWN|INBOX')===counted[1]&&unread('all')===counted[2],'The row is back with the focus, the numbers too');
  const form=second.querySelector('form[data-mail-act-form]'),trash=act(second,'trash');
  trash.click();trash.click();form.requestSubmit(trash);
  await wait(()=>second.hidden&&toast(T.trashed,'done'),'trash');
  [...toast(T.trashed).querySelectorAll('button')].find(b=>b.textContent===T.undo).click();
  await wait(()=>!second.hidden&&toasts().filter(t=>t.textContent.includes(T.back)).length===2,'undo trash');
  const close=toasts()[0].querySelector('.dw-mail-toast__close');close.click();
  check(toasts().length===1,'A note can be closed');
  result.textContent='PASS: one click per row, the row goes at once and comes back with undo, tick, page and scroll position stay, a double click requests once';
 } catch (error) { result.textContent='FAIL after '+step+': '+error.message; }
})();
"""
rowtexts = {'de_DE': {'pending': 'Wird verschoben', 'archived': 'Archiviert.', 'undo': 'Rückgängig machen', 'back': 'Zurückgeholt.', 'trashed': 'In den Papierkorb verschoben.'},
            'en_US': {'pending': 'Moving', 'archived': 'Archived.', 'undo': 'Undo', 'back': 'Moved back.', 'trashed': 'Moved to the trash.'}}
for locale, text in rowtexts.items():
    for width in [1280, 390]:
        requested = jobs()
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:900px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>'
                                         % (width, rowscript.replace('LOCALE', locale).replace('OWN', str(own)).replace('TEXT', json.dumps(text, ensure_ascii=False))))
        browser = subprocess.run(chromium + ['--virtual-time-budget=60000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-move-row-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=180)
        match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
        check(match and match.group(1).startswith('PASS:'), f'Row browser {locale} {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
        print(f'{locale} {width}px: {match.group(1)}')
        check(located() == {'INBOX': 60} and jobs() - requested == 4, f'Browser {locale} {width}: two moves and two moves back, nothing twice: {jobs() - requested}')
check(php("echo json_encode((int)$db->fetchOne(\"SELECT COUNT(*) FROM mailmove WHERE state = 'queued'\"));") == 0 and php(f"echo json_encode((int)$db->fetchOne('SELECT COUNT(*) FROM mailai WHERE mailboxid IN ({own}, {team})'));") == 0, 'Nothing waiting, no AI work item')

# --- One bar for moving and the AI check: each counts its own rows (follow-up of 17.12.2026) ------------------------------
# In "Lager" 2402 may move and check: an imported message without a server location may only be checked, a message whose
# check already waits may only be moved, the others both. Without scripts a move with a row it did not offer is refused
# with a notice and a check takes only the rows it offered; with scripts the bar counts both apart and a move leaves the
# rows for the check out.
mixed = php(f"""$now = gmdate('Y-m-d H:i:s');
$access = $db->fetchAll('SELECT * FROM mailaiaccess WHERE clientid = 1');
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 50, ?, ?, ?, 0) ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = 50, credential = COALESCE(credential, VALUES(credential))',
	[DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'fake-move-flow-' . bin2hex(random_bytes(12))), $now, $now]);
$db->update('mailbox', ['aimode' => 'manual'], ['id = ?' => {team}]);
$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => {team}, 'sourcekey' => hash('sha256', 'moveflow imported'), 'source' => 'import', 'subject' => 'Lager importiert', 'fromname' => 'Kunde',
	'fromaddress' => 'kunde@kunde.test', 'bodytext' => 'Importiert', 'receivedutc' => $now, 'seenatimport' => 0, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/moveflow/imported', 'rawsize' => 1,
	'rawsha256' => hash('sha256', 'moveflow imported raw'), 'created' => $now]);
echo json_encode(['access' => $access, 'imported' => (int)$db->lastInsertId()]);""")
imported = mixed['imported']
reset_ai = lambda: php(f"""$db->query('DELETE FROM mailai WHERE mailboxid = {team}');
$db->query("INSERT INTO mailai (clientid, mailboxid, mailmessageid, rawsha256, origin, requestedby, state, created, requested) SELECT clientid, mailboxid, id, rawsha256, 'manual', 2402, 'waiting', UTC_TIMESTAMP(), UTC_TIMESTAMP() FROM mailmessage WHERE id = {teamids[1]}"); echo 'null';""")
reset_ai()
ai_jobs = lambda: php(f"echo json_encode($db->fetchPairs('SELECT mailmessageid, CONCAT(origin, \\' \\', state) FROM mailai WHERE mailboxid = {team} ORDER BY mailmessageid'));")
listing = f'/mail/index?mailbox={team}'
body = member.get(listing)[1]
rows = {int(v): (bool(move), kind) for v, move, kind in re.findall(r'form="mail-pick" name="pick\[\]" value="(\d+)"( data-mail-move)?(?: data-mail-ai-kind="([a-z]+)")?', body)}
seen = dict(re.findall(r'<input type="hidden" form="mail-pick" name="(seen\[\d+\])" value="([^"]+)">', body))
check(rows == {imported: (False, 'new'), teamids[0]: (True, 'new'), teamids[1]: (True, ''), teamids[2]: (True, 'new'), teamids[3]: (True, 'new')} and 'data-mail-ai-check' in body and 'name="target"' in body,
      f'Mixed bar: rows to check only, to move only and to do both: {rows}')
teambar = form(body)
# Without scripts: the check takes only the rows offered for it; one stays a single check.
answer = member.post('/mail/index/check', list(teambar['fields'].items()) + list(seen.items()) + [('pick[]', imported), ('pick[]', teamids[1]), ('pick[]', teamids[0])])
check(query(location(answer)).get('checked') == ['2-0-0-0'] and ai_jobs() == {str(imported): 'select queued', str(teamids[0]): 'select queued', str(teamids[1]): 'manual waiting'}, f'Check without scripts: the two offered for it: {ai_jobs()}')
reset_ai()
answer = member.post('/mail/index/check', list(teambar['fields'].items()) + list(seen.items()) + [('pick[]', teamids[1]), ('pick[]', teamids[0])])
check(query(location(answer)).get('checked') == ['1-0-0-0'] and ai_jobs() == {str(teamids[0]): 'manual waiting', str(teamids[1]): 'manual waiting'}, f'A waiting row ticked too: one single check: {ai_jobs()}')
reset_ai()
# Without scripts: a move with a row offered for the check only is refused with a notice; the rows offered for moving move.
answer = member.post('/mail/index/move', list(dict(teambar['fields'], target='archive').items()) + [('pick[]', imported), ('pick[]', teamids[2])])
page = member.get(location(answer).replace(address, ''))[1]
check(query(location(answer)).get('notice') == ['move_mixed'] and 'Es wurde nichts verschoben' in page and server('Archive', 'moveflowshared') == [], 'Mixed move without scripts: refused with a notice, nothing moved')
answer = member.post('/mail/index/move', list(dict(teambar['fields'], target='archive').items()) + [('pick[]', teamids[1]), ('pick[]', teamids[2])])
check('Nach „Archiv“ verschoben: 2.' in member.get(location(answer).replace(address, ''))[1] and len(server('Archive', 'moveflowshared')) == 2, 'The rows offered for moving: moved')
undo = re.search(r'name="move" value="(\d+)"><input type="hidden" name="token" value="([0-9a-f]{32})"', member.get(location(answer).replace(address, ''))[1])
member.post('/mail/index/moveback', {'move': undo.group(1), 'token': undo.group(2), 'mailbox': team})
check(len(server('INBOX', 'moveflowshared')) == 4 and server('Archive', 'moveflowshared') == [], 'Moved back')
# With scripts: both numbers apart; a move leaves the row for the check out, a check the row for moving.
mixedscript = r"""
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 let step='start';const load=(action,name)=>new Promise((resolve,reject)=>{step=name||step;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step)),15000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,300)};action()});
 const doc=()=>frame.contentDocument;const overflow=()=>doc().documentElement.scrollWidth>frame.clientWidth+1;const visible=(el)=>el&&el.getClientRects().length>0;
 const row=(id)=>doc().querySelector('input[name="pick[]"][value="'+id+'"]');const moves=()=>doc().querySelector('[data-mail-move-count]').textContent;const checks=()=>doc().querySelector('[data-mail-ai-count]').textContent;
 const archive=()=>doc().querySelector('form[data-mail-pick] button[name=target][value=archive]');const ai=()=>doc().querySelector('[data-mail-ai-check]');
 try {
  await load(()=>frame.src='/mail/index?mailbox=TEAM&actor=2402&tenant=1&locale=LOCALE','list');
  check(!visible(doc().querySelector('form[data-mail-pick]'))&&moves()==='0'&&checks()==='0'&&archive().disabled&&ai().disabled&&!overflow(),'Nothing ticked, no bar');
  row(IMPORTED).click();
  check(visible(doc().querySelector('[data-mail-move-count-wrap]'))&&moves()==='0'&&checks()==='1'&&archive().disabled&&!ai().disabled,'Ticked for the check only: nothing to move');
  row(WAITING).click();row(BOTH).click();
  check(moves()==='2'&&checks()==='2'&&!archive().disabled&&!ai().disabled&&!overflow(),'Mixed: two to move, two to check');
  await load(()=>archive().click(),'move');
  check(doc().querySelector('.dw-mail-moved')&&doc().querySelector('.dw-mail-moved').textContent.includes('2')&&!overflow(),'Two moved');
  await load(()=>[...doc().querySelectorAll('.dw-mail-moved button')].find(b=>b.closest('form').action.includes('moveback')).click(),'undo');
  row(IMPORTED).click();row(WAITING).click();row(BOTH).click();
  await load(()=>ai().click(),'check');
  check(doc().querySelector('[data-mail-ai-checked]')&&!overflow(),'Checked');
  result.textContent='PASS: moving and checking counted apart; a move leaves the row for the check out, a check the row for moving';
 } catch (error) { result.textContent='FAIL after '+step+': '+error.message; }
})();
"""
for locale, width in [('de_DE', 1280), ('en_US', 390)]:
    reset_ai()
    (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:900px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>'
                                     % (width, mixedscript.replace('LOCALE', locale).replace('TEAM', str(team)).replace('IMPORTED', str(imported)).replace('WAITING', str(teamids[1])).replace('BOTH', str(teamids[2]))))
    browser = subprocess.run(chromium + ['--virtual-time-budget=60000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-move-mixed-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=180)
    match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
    check(match and match.group(1).startswith('PASS:'), f'Mixed browser {locale} {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
    print(f'{locale} {width}px: {match.group(1)}')
    check(ai_jobs() == {str(imported): 'select queued', str(teamids[1]): 'manual waiting', str(teamids[2]): 'select queued'} and len(server('INBOX', 'moveflowshared')) == 4 and server('Archive', 'moveflowshared') == [],
          f'Browser {locale}: the two rows moved and back, the two rows for the check requested: {ai_jobs()}')
    shoot(f'move-mixed-{locale[:2]}', f'{listing}&actor=2402&tenant=1&locale={locale}', width, 900 if width > 500 else 1800)
php(f"""$db->query('DELETE FROM mailai WHERE mailboxid = {team}'); $db->delete('mailmessage', ['id = ?' => {imported}]); $db->update('mailbox', ['aimode' => 'off'], ['id = ?' => {team}]);
$db->query('DELETE FROM mailaiaccess WHERE clientid = 1'); foreach (json_decode({json.dumps(json.dumps(mixed['access']))}, true) as $row) $db->insert('mailaiaccess', $row); $db->query('DELETE FROM mailaiusage WHERE clientid = 1'); echo 'null';""")
# --- Chromium: all inboxes together, one bar over both mailboxes, moved and back with one click each (b-2) -----------------
allscript = r"""
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');const T=TEXT;
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 let step='start';const load=(action,name)=>new Promise((resolve,reject)=>{step=name||step;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step)),15000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,300)};action()});
 const doc=()=>frame.contentDocument;const overflow=()=>doc().documentElement.scrollWidth>frame.clientWidth+1;const small=frame.clientWidth<768;
 const bar=()=>doc().getElementById('mail-pick');const pick=(id)=>doc().querySelector('input[form="mail-pick"][name="pick[]"][value="'+id+'"]');
 try {
  await load(()=>frame.src='/mail/index?all=1&actor=2401&tenant=1&locale=LOCALE','list');
  check(bar()&&bar().textContent.includes(T.scope)&&bar().textContent.includes(T.shared)&&!overflow(),'One bar over both inboxes, the shared one named');
  pick(OWNPICK).click();pick(TEAMPICK).click();
  const buttons=[...bar().querySelectorAll('button[name=target]')];
  check(!bar().hidden&&bar().querySelector('[data-mail-move-count]').textContent==='2'&&buttons.every(b=>!b.disabled&&b.getBoundingClientRect().height>=(small?44:30))&&!overflow(),'Two ticked of two mailboxes');
  await load(()=>buttons.find(b=>b.value==='archive').click(),'move');
  const moved=doc().querySelector('.dw-mail-moved');
  check(moved&&moved.textContent.includes(T.moved)&&!pick(OWNPICK)&&!pick(TEAMPICK)&&!overflow(),'Both archived, one outcome');
  await load(()=>[...moved.querySelectorAll('button')].find(b=>b.textContent===T.undo).click(),'undo');
  check(doc().querySelector('.dw-mail-moved').textContent.includes(T.back)&&pick(OWNPICK)&&pick(TEAMPICK),'Both back with one click');
  result.textContent='PASS: one bar over two inboxes, two ticked moved and back with one click each';
 } catch (error) { result.textContent='FAIL after '+step+': '+error.message; }
})();
"""
alltexts = {'de_DE': {'scope': 'Verschieben in 2 Posteingängen', 'shared': 'Darunter gemeinsame Postfächer', 'moved': 'Nach „Archiv“ verschoben: 2.', 'undo': 'Rückgängig machen', 'back': 'Zurück nach „Posteingang“ verschoben: 2.'},
            'en_US': {'scope': 'Move in 2 inboxes', 'shared': 'Shared mailboxes among them', 'moved': 'Moved to “Archive”: 2.', 'undo': 'Undo', 'back': 'Moved back to “Inbox”: 2.'}}
grant(1)
for locale, text in alltexts.items():
    for width in [1280, 390]:
        requested = jobs()
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:900px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>'
                                         % (width, allscript.replace('LOCALE', locale).replace('OWNPICK', str(ownpick)).replace('TEAMPICK', str(teampick)).replace('TEXT', json.dumps(text, ensure_ascii=False))))
        browser = subprocess.run(chromium + ['--virtual-time-budget=60000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-move-all-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=180)
        match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
        check(match and match.group(1).startswith('PASS:'), f'All inboxes browser {locale} {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
        print(f'{locale} {width}px: {match.group(1)}')
        check(located() == {'INBOX': 60} and teamlocated() == {'INBOX': 4} and jobs() - requested == 4, f'Browser {locale} {width}: two jobs and two moves back: {jobs() - requested}')
        shoot(f'move-all-{locale[:2]}', f'/mail/index?all=1&actor=2401&tenant=1&locale={locale}', width, 900 if width > 500 else 1800)
grant(None)
php("imapControl(['op' => 'configure', 'listener' => 'main', 'flags' => []]); echo 'null';")
print(f'PASS: {checks} move HTTP, CSRF, rights and browser checks; screenshots in {shots}')
