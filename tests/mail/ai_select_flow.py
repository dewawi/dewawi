"""Mit KI prüfen for ticked messages and checking a result again (practical test of 17.12.2026) over loopback HTTP with
the real ACL and CSRF plugins, then headless Chromium in German and English at 1280/390 px with screenshots: ticks for
editors without the move permission, exactly the ticked messages (filter and page kept, read state and folder
unchanged), a reload and a second editor adding nothing, new and repeated checks counted apart with the note on cost,
the result kept while it is checked again, a result newer than the page not repeated, the owner of a personal mailbox,
the share of the daily limit, and refused requests (GET, no token, reader, other tenant, revoked permission, invalid
selection). No model is called: requests are only queued."""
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
import threading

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


# 2801 edits the shared "Vertrieb KI" without the move permission and owns the released personal "Eigenes KI"; 2802
# edits "Vertrieb KI" too, 2803 reads it, 2804 belongs to tenant 2. Tenant 1 has its own access (a sealed synthetic key
# that is never sent). "Vertrieb KI" holds 60 unread messages (two pages), two with a result and one checked now.
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
$access = $db->fetchAll('SELECT * FROM mailaiaccess WHERE clientid = 1');
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 50, ?, ?, ?, 0) ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = 50, credential = COALESCE(credential, VALUES(credential))',
	[DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'fake-select-flow-' . bin2hex(random_bytes(12))), $now, $now]);
foreach ([2801 => 1, 2802 => 1, 2803 => 1, 2804 => 2] as $user => $client) $db->insert('user', ['id' => $user, 'name' => 'Auswahl ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$mailbox = static function (string $name, string $type, ?int $owner, array $members, int $count) use ($db, $now): array {
	$db->insert('mailbox', ['clientid' => 1, 'name' => $name, 'address' => strtolower(str_replace(' ', '', $name)) . '@select-flow.test', 'type' => $type, 'owneruserid' => $owner, 'aimode' => 'manual', 'created' => $now,
		'imaphost' => 'mail.test', 'imapport' => 993, 'imapsecurity' => 'tls', 'imapuser' => 'x', 'credentialsource' => 'imap', 'syncenabled' => 1, 'syncstatus' => 'ok', 'lastsuccess' => $now, 'foldersync' => $now]);
	$box = (int)$db->lastInsertId();
	foreach ($members as $user => $canWork) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => $user, 'canwork' => $canWork, 'canmove' => 0, 'created' => $now]);
	if ($owner) $db->insert('mailboxlog', ['clientid' => 1, 'mailboxid' => $box, 'action' => 'ai_manual', 'actor' => $owner, 'created' => $now]);
	$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $box, 'name' => 'INBOX', 'role' => 'inbox', 'pathdelimiter' => '/', 'uidvalidity' => 7, 'uidnext' => $count + 1, 'servercount' => $count, 'pendingcount' => 0,
		'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
	$ids = [];
	for ($i = 1; $i <= $count; $i++) {
		$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => $box, 'sourcekey' => hash('sha256', 'selectflow' . $box . '-' . $i), 'source' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => $i,
			'subject' => "$name Anfrage $i", 'fromname' => 'Kunde ' . $i, 'fromaddress' => 'kunde' . $i . '@kunde.test', 'bodytext' => 'Bitte um Angebot ' . $i, 'receivedutc' => gmdate('Y-m-d H:i:s', time() - 600 * $i),
			'seenatimport' => 0, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/selectflow/' . $box . '-' . $i, 'rawsize' => 1, 'rawsha256' => hash('sha256', 'selectflow raw' . $box . '-' . $i), 'created' => $now]);
		$ids[] = (int)$db->lastInsertId();
	}
	return [$box, $ids];
};
[$team, $ids] = $mailbox('Vertrieb KI', 'shared', null, [2801 => 1, 2802 => 1, 2803 => 0], 60);
[$own, $ownIds] = $mailbox('Eigenes KI', 'personal', 2801, [2801 => 0], 3);
echo json_encode(['team' => $team, 'ids' => $ids, 'own' => $own, 'ownids' => $ownIds, 'access' => $access]);
''')
team, ids, own, ownids, access = seed['team'], seed['ids'], seed['own'], seed['ownids'], seed['access']
# Results of messages 51 and 52 (page 2), the one of 51 an hour old; message 53 is being checked. Run again before each browser pass.
results = (r'''$db->query("DELETE FROM mailai WHERE mailboxid IN (TEAM, OWN)"); $old = gmdate('Y-m-d H:i:s', time() - 3600);
foreach ([[IDS[50], 'Service', 'Kühlanlage ausgefallen, Rückruf erbeten.', $old], [IDS[51], 'Angebotsanfrage', 'Anfrage nach Preis und Lieferzeit.', $old]] as [$id, $category, $summary, $at])
	$db->insert('mailai', ['clientid' => 1, 'mailboxid' => TEAM, 'mailmessageid' => $id, 'rawsha256' => $db->fetchOne('SELECT rawsha256 FROM mailmessage WHERE id = ?', [$id]), 'origin' => 'manual', 'requestedby' => 2802,
		'state' => 'done', 'category' => $category, 'priority' => 'normal', 'reply' => 'ja', 'summary' => $summary, 'nextstep' => 'Angebot erstellen', 'created' => $at, 'requested' => $at, 'finished' => $at, 'checked' => $at]);
$db->insert('mailai', ['clientid' => 1, 'mailboxid' => TEAM, 'mailmessageid' => IDS[52], 'rawsha256' => $db->fetchOne('SELECT rawsha256 FROM mailmessage WHERE id = ?', [IDS[52]]), 'origin' => 'manual', 'requestedby' => 2802,
	'state' => 'running', 'created' => $old, 'requested' => $old, 'started' => gmdate('Y-m-d H:i:s')]);
$db->query('DELETE FROM mailaiusage WHERE clientid = 1'); $db->update('mailaiaccess', ['dailylimit' => 50], ['clientid = ?' => 1]);
$db->query('DELETE FROM mailmessageuser WHERE mailmessageid IN (SELECT id FROM mailmessage WHERE mailboxid IN (TEAM, OWN))'); echo 'null';'''
           .replace('TEAM', str(team)).replace('OWN', str(own)).replace('IDS', json.dumps(ids)))
php(results)
jobs = lambda: [dict(row, mailmessageid=int(row['mailmessageid']), generation=int(row['generation'])) for row in
                php(f"echo json_encode($db->fetchAll('SELECT mailmessageid, origin, state, generation, summary, checked FROM mailai WHERE mailboxid IN ({team}, {own}) ORDER BY mailmessageid'));")]
# Read state and server location of the listed messages (the browser opens message 52, which marks it read).
untouched = lambda: php(f"echo json_encode([$db->fetchAll('SELECT mailmessageid, userid, seen FROM mailmessageuser WHERE mailmessageid IN (SELECT id FROM mailmessage WHERE mailboxid IN ({team}, {own})) AND mailmessageid <> {ids[51]}'),"
                        f" $db->fetchAll('SELECT folder, uid, serverremoved, workstate, mark, COUNT(*) AS n FROM mailmessage WHERE mailboxid IN ({team}, {own}) GROUP BY folder, uid, serverremoved, workstate, mark ORDER BY uid')]);")
before = untouched()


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
        fields = list(fields.items()) if isinstance(fields, dict) else list(fields)
        if token:
            fields.append(('_csrf', self.token))
        return self.open(path, urllib.parse.urlencode(fields).encode(), {'Content-Type': 'application/x-www-form-urlencoded'})


def form(body):
    """Hidden fields of the selection bar, its buttons and the rows to tick with what a check would do."""
    bar = re.search(r'<form class="dw-mail-move" id="mail-pick".*?</form>', body, re.S)
    if not bar:
        return None
    return {'fields': {name: value for name, value in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', bar.group(0)) if name != '_csrf'},
            'targets': re.findall(r'name="target" value="([a-z]+)"', bar.group(0)), 'check': 'data-mail-ai-check' in bar.group(0),
            'picks': {int(v): kind for v, kind in re.findall(r'form="mail-pick" name="pick\[\]" value="(\d+)"(?: data-mail-move)?(?: data-mail-ai-kind="([a-z]+)")?', body)},
            'seen': {int(v): token for v, token in re.findall(r'<input type="hidden" form="mail-pick" name="seen\[(\d+)\]" value="([^"]+)">', body)}}


def submit(bar, picks, **extra):
    """What the browser sends for the bar: its fields, the state shown of every row it offers to check, the ticked rows."""
    return list(dict(bar['fields'], **extra).items()) + [(f'seen[{i}]', token) for i, token in bar['seen'].items()] + [('pick[]', i) for i in picks]


editor, second, reader, foreign = Session(2801), Session(2802), Session(2803), Session(2804, tenant=2)
location = lambda answer: answer[2].get('Location') or ''
query = lambda url: urllib.parse.parse_qs(urllib.parse.urlparse(url).query)
listing = f'/mail/index?mailbox={team}&unread=1&page=2'

# --- Ticks and the button -----------------------------------------------------------------------------------------------
status, body, _ = editor.get(listing)
bar = form(body)
check(status == 200 and bar and bar['targets'] == [] and bar['check'] and len(bar['picks']) == 9 and ids[52] not in bar['picks']
      and bar['picks'][ids[50]] == 'repeat' and bar['picks'][ids[51]] == 'repeat' and bar['picks'][ids[53]] == 'new', f'Editor without the move permission: ticks for checks only, the running one left out: {bar and bar["picks"]}')
check(bar['fields'].get('page') == '2' and bar['fields'].get('unread') == '1' and bar['fields'].get('mailbox') == str(team) and 'asof' not in bar['fields']
      and set(bar['seen']) == set(bar['picks']) and bar['seen'][ids[53]] == '0' and bar['seen'][ids[50]] == '1-done', f'The bar carries place, filter and page, each row the state shown: {bar["fields"]} {bar["seen"]}')
check('>Mit KI prüfen (<span data-mail-ai-count>0</span>)<' in body and 'Erneute Prüfungen sind weitere kostenpflichtige Aufrufe' in body and 'name="everything"' not in body,
      'Button with its count, the note on repeats, no "all hits"')
check(form(reader.get(listing)[1]) is None and 'name="pick[]"' not in reader.get(listing)[1], 'Reader: no ticks')
# Why a row offers no tick: the running check, named in the row (linked to its disabled tick) and counted above the list;
# the page tick and the number of the ticked rows of the page. A reader learns why the page offers none.
check(f'<input type="checkbox" disabled aria-label="Auswählen: Vertrieb KI Anfrage 53" aria-describedby="mail-why-{ids[52]}">' in body
      and f'<span class="dw-mail-why" id="mail-why-{ids[52]}">KI-Prüfung läuft</span>' in body and 'Nicht auswählbar auf dieser Seite: 1 mit laufender KI-Prüfung' in body
      and body.count('data-mail-pick-all') == 2 and 'von 9 ausgewählt · 1 nicht auswählbar' in body, 'Reason, counts and the page tick')
check('Keine Nachricht dieser Seite ist für eine KI-Prüfung auswählbar: 10 nur lesbar' in reader.get(listing)[1] and 'dw-mail-why' not in reader.get(listing)[1], 'Reader: why there are no ticks, once above the list')
check('data-mail-ai-check' in editor.get(f'/mail/index?mailbox={own}')[1], 'Owner of a released personal mailbox: ticks')

# --- Refused requests -----------------------------------------------------------------------------------------------------
fields = dict(bar['fields'])
pick = [('pick[]', ids[53]), ('pick[]', ids[54]), (f'seen[{ids[53]}]', '0'), (f'seen[{ids[54]}]', '0')]
status, _, headers = editor.get(f'/mail/index/check?mailbox={team}&pick[]={ids[53]}')
refusals = {'GET': (status, headers.get('Allow')), 'no token': editor.post('/mail/index/check', list(fields.items()) + pick, token=False)[0],
            'reader': reader.post('/mail/index/check', list(fields.items()) + pick)[0], 'other tenant': foreign.post('/mail/index/check', list(fields.items()) + pick)[0],
            'nothing ticked': editor.post('/mail/index/check', fields)[0], 'invalid pick': editor.post('/mail/index/check', list(fields.items()) + [('pick[]', 'x')])[0],
            'no state list': editor.post('/mail/index/check', list(fields.items()) + pick[:2] + [('seen', '0')])[0],
            'more than a page shows': editor.post('/mail/index/check', list(fields.items()) + [('pick[]', i) for i in range(1, 217)])[0]}
# More rows to check than one click checks (Mail_Model_Inbox::PICKABLE): back to the list with a notice, nothing requested.
many = location(editor.post('/mail/index/check', list(fields.items()) + [('pick[]', i) for i in ids[:56]] + [(f'seen[{i}]', '0') for i in ids[:56]]))
check(refusals == {'GET': (405, 'POST'), 'no token': 403, 'reader': 403, 'other tenant': 404, 'nothing ticked': 404, 'invalid pick': 404, 'no state list': 404, 'more than a page shows': 404}
      and 'notice=ai_select_many' in many and f'mailbox={team}' in many and len(jobs()) == 3, f'Refused without a work item: {refusals} {many}')

# --- Three ticked: exactly these, filter and page kept, nothing else changed ------------------------------------------------
taken = [ids[53], ids[55], ids[57]]
answer = editor.post('/mail/index/check', submit(bar, taken))
target = query(location(answer))
check(answer[0] == 302 and target.get('checked') == ['3-0-0-0'] and target.get('page') == ['2'] and target.get('unread') == ['1'] and target.get('mailbox') == [str(team)], f'Back to the same list and page: {location(answer)}')
queued = [row for row in jobs() if row['origin'] == 'select']
check([row['mailmessageid'] for row in queued] == taken and {row['state'] for row in queued} == {'queued'} and untouched() == before, 'Exactly the three ticked, queued; read state and folder unchanged')
page = editor.get(location(answer).replace(address, ''))[1]
check('data-mail-ai-checked' in page and 'Prüfung mit KI angefordert: <span data-mail-ai-checked-new>3 neu</span>' in page and 'Die Prüfung läuft im Hintergrund' in page, 'Outcome shown')
check(editor.post('/mail/index/check', submit(bar, taken))[2].get('Location', '').endswith('checked=0-0-3-0')
      and second.post('/mail/index/check', submit(form(second.get(listing)[1]), taken))[0] == 302 and len(jobs()) == 6
      and [r['generation'] for r in jobs() if r['mailmessageid'] in taken] == [1, 1, 1], 'A reload and a second editor add nothing')

# --- Again: new and repeated apart; the result stays; a newer result is not repeated ----------------------------------------
answer = editor.post('/mail/index/check', submit(bar, [ids[50], ids[54]]))
check(query(location(answer)).get('checked') == ['1-1-0-0'], f'One new, one again: {location(answer)}')
message = editor.get(f'/mail/index/message/id/{ids[50]}?mailbox={team}')[1]
check('Kühlanlage ausgefallen, Rückruf erbeten.' in message and 'Mit weiteren ausgewählten Nachrichten zur Prüfung vorgemerkt.' in message and '>Jetzt prüfen<' in message, 'During the repeat the result stays shown')
check(query(location(editor.post('/mail/index/check', list(fields.items()) + [('pick[]', ids[51]), (f'seen[{ids[51]}]', '0')]))).get('checked') == ['0-0-0-1'], 'A result newer than the page shown is not repeated')
message = editor.get(f'/mail/index/message/id/{ids[51]}?mailbox={team}')[1]
check('>Erneut mit KI prüfen<' in message and 'Eine erneute Prüfung ist ein weiterer kostenpflichtiger Aufruf' in message and 'Anfrage nach Preis und Lieferzeit.' in message, 'Message page: check again')
seen = re.search(r'name="seen" value="([^"]+)"', message).group(1)
answer = editor.post('/mail/index/analyse', {'id': ids[51], 'seen': seen, 'mailbox': team})
message = editor.get(location(answer).replace(address, ''))[1]
check(answer[0] == 302 and 'Erneute Prüfung vorgemerkt; bis dahin gilt das bisherige Ergebnis.' in message and 'Anfrage nach Preis und Lieferzeit.' in message and 'data-mail-ai="' in message, 'Requested again from the message page; refreshed while it waits')
check(seen == '1-done' and editor.post('/mail/index/analyse', {'id': ids[51], 'seen': seen, 'mailbox': team})[0] == 302 and [r['generation'] for r in jobs() if r['mailmessageid'] == ids[51]] == [2], 'A double click adds nothing')
# The repeat fails: the refreshed part shows the failure with the result and carries that state; the old form adds nothing.
php(f'$db->update("mailai", ["state" => "failed", "error" => "unclear"], ["mailmessageid = ?" => {ids[51]}]); echo "null";')
refresh = editor.get(f'/mail/index/hint/id/{ids[51]}?mailbox={team}')[1]
check('name="seen" value="2-failed"' in refresh and 'Anfrage nach Preis und Lieferzeit.' in refresh, 'The refreshed part carries the state it shows')
check(editor.post('/mail/index/analyse', {'id': ids[51], 'seen': seen, 'mailbox': team})[0] == 302 and [(r['state'], r['generation']) for r in jobs() if r['mailmessageid'] == ids[51]] == [('failed', 2)], 'The old form after the failure adds nothing')
check(editor.post('/mail/index/analyse', {'id': ids[51], 'seen': '2-failed', 'mailbox': team})[0] == 302 and [(r['state'], r['generation']) for r in jobs() if r['mailmessageid'] == ids[51]] == [('waiting', 3)], 'From the refreshed part: one new check')

# --- Personal mailbox, the share, a revoked permission ------------------------------------------------------------------------
ownbar = form(editor.get(f'/mail/index?mailbox={own}')[1])
check(query(location(editor.post('/mail/index/check', submit(ownbar, [ownids[0]])))).get('checked') == ['1-0-0-0']
      and [r['origin'] for r in jobs() if r['mailmessageid'] == ownids[0]] == ['manual'], 'Personal mailbox: one ticked message, requested as on its page')
php('$db->update("mailaiaccess", ["dailylimit" => 1], ["clientid = ?" => 1]); echo "null";')
answer = editor.post('/mail/index/check', submit(bar, [ids[58], ids[59]]))
check(query(location(answer)).get('notice') == ['ai_select_share'] and 'Mehrere Nachrichten lassen sich beim Tageslimit des Unternehmens nicht gemeinsam prüfen' in editor.get(location(answer).replace(address, ''))[1]
      and not [r for r in jobs() if r['mailmessageid'] in (ids[58], ids[59])], 'Daily limit 1: several are refused with a notice')
php('$db->update("mailaiaccess", ["dailylimit" => 50], ["clientid = ?" => 1]); echo "null";')
stale = form(editor.get(listing)[1])
php(f'$db->update("mailboxuser", ["canwork" => 0], ["mailboxid = ?" => {team}, "userid = ?" => 2801]); echo "null";')
check(editor.post('/mail/index/check', submit(stale, [ids[58]]))[0] == 403 and not [r for r in jobs() if r['mailmessageid'] == ids[58]], 'Permission revoked after the page was shown: refused')
php(f'$db->update("mailboxuser", ["canwork" => 1], ["mailboxid = ?" => {team}, "userid = ?" => 2801]); echo "null";')
check(query(location(editor.post('/mail/index/check', submit(bar, [ids[58], 2147483647]) + [('seen[2147483647]', '0')]))).get('checked') == ['1-0-0-1'], 'A message not visible among the ticked is skipped')

english = Session(2801, locale='en_US').get(listing)[1]
check('>Check with AI (<span data-mail-ai-count>0</span>)<' in english and 'Checking again means further charged requests' in english, 'English')

# --- One selection on the server, also without JavaScript ------------------------------------------------------------------
# Rows ticked only for moving or already waiting carry no state shown: they neither enlarge the selection nor turn one
# message into several; "all pages" is for moving only.
bar = form(editor.get(listing)[1])
check(ids[52] not in bar['seen'] and query(location(editor.post('/mail/index/check', submit(bar, [ids[52], ids[56]])))).get('checked') == ['1-0-0-0']
      and [(r['origin'], r['state'], r['generation']) for r in jobs() if r['mailmessageid'] in (ids[52], ids[56])] == [('manual', 'running', 1), ('manual', 'waiting', 1)], 'A waiting row among the ticked: one message, checked on its own')
answer = editor.post('/mail/index/check', submit(bar, [ids[59]], everything='1'))
check(query(location(answer)).get('notice') == ['ai_select_all'] and '„Alle Seiten“ gilt nur für das Verschieben' in editor.get(location(answer).replace(address, ''))[1]
      and not [r for r in jobs() if r['mailmessageid'] == ids[59]], '"All pages" checks nothing')
answer = editor.post('/mail/index/check', submit(bar, [ids[52]]))
check(query(location(answer)).get('notice') == ['ai_select_none'] and 'Keine der markierten Nachrichten lässt sich jetzt mit KI prüfen' in editor.get(location(answer).replace(address, ''))[1], 'Only a waiting row ticked: a notice, nothing requested')
# Two editors on two connections and double clicks at the same moment: one work item, one generation.
pages = [form(session.get(listing)[1]) for session in (editor, second)]
gate = threading.Barrier(4)
outcomes = []
def click(session, page):
    gate.wait()
    outcomes.append(session.post('/mail/index/check', submit(page, [ids[59]]))[0])
threads = [threading.Thread(target=click, args=(session, page)) for session, page in [(editor, pages[0]), (editor, pages[0]), (second, pages[1]), (second, pages[1])]]
for thread in threads: thread.start()
for thread in threads: thread.join()
check(outcomes == [302] * 4 and [(r['origin'], r['state'], r['generation']) for r in jobs() if r['mailmessageid'] == ids[59]] == [('manual', 'waiting', 1)], f'Simultaneous clicks of two editors: one request: {outcomes}')

# --- Check of existing messages over all inboxes (1.2.1) ----------------------------------------------------------------------
# The editor's two mailboxes; the reader sees no start. The selection shown is bound to its digest; the stop covers all.
php(results)
allbody = editor.get('/mail/index?all=1&unread=1')[1]
offer = re.search(r'<details class="dw-mail-bulk__start"[^>]*data-mail-bulk-kind="unchecked">.*?</details>', allbody, re.S)
check(offer and 'Umfang: die ungeprüften Nachrichten der aktuellen Treffer in den Posteingängen, die Sie bearbeiten dürfen, über alle Seiten.' in offer.group(0)
      and 'Prüfung starten (60)' in offer.group(0) and 'name="all" value="1"' in offer.group(0), 'All inboxes: the offer over the editable mailboxes (57 + 3 unchecked)')
fields = dict(re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', offer.group(0)))
check('data-mail-bulk-kind' not in reader.get('/mail/index?all=1&unread=1')[1] and reader.post('/mail/index/bulk', fields)[0] == 403
      and foreign.post('/mail/index/bulk', fields)[0] in (302, 404) and not [r for r in jobs() if r['origin'] == 'bulk'], 'Reader and other tenant start nothing over all inboxes')
answer = editor.post('/mail/index/bulk', dict(fields, digest='0' * 64))
check(query(location(answer)).get('notice') == ['ai_bulk_changed'] and not [r for r in jobs() if r['origin'] == 'bulk'], 'A manipulated digest starts nothing')
answer = editor.post('/mail/index/bulk', fields)
bulked = [r for r in jobs() if r['origin'] == 'bulk']
check(query(location(answer)).get('notice') == ['ai_bulk'] and query(location(answer)).get('all') == ['1'] and len(bulked) == 60 and untouched() == before, f'Started over all inboxes: 60 queued, nothing else changed: {location(answer)}')
progress = editor.get(location(answer).replace(address, ''))[1]
check('0 von 60 geprüft · 60 ausstehend' in progress and 'Restliche Prüfung beenden' in progress, 'Progress over all inboxes with the stop')
check(reader.post('/mail/index/bulkstop', {'all': '1'})[0] == 403 and len([r for r in jobs() if r['origin'] == 'bulk' and r['state'] == 'queued']) == 60, 'A reader cannot stop it')
answer = editor.post('/mail/index/bulkstop', {'all': '1', 'unread': '1'})
check(query(location(answer)).get('notice') == ['ai_bulk_stopped'] and not [r for r in jobs() if r['origin'] == 'bulk' and r['state'] == 'queued'], 'Stopped over all inboxes')
php(results)
php(f'$db->query("DELETE FROM mailaibulk WHERE mailboxid IN ({team}, {own})"); echo "null";')

# --- Headless Chromium -----------------------------------------------------------------------------------------------------
script = r'''
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');const T=TEXT;
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 let step='start';const load=(action,name)=>new Promise((resolve,reject)=>{step=name||step;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step)),15000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,300)};action()});
 const doc=()=>frame.contentDocument;const overflow=()=>doc().documentElement.scrollWidth>frame.clientWidth+1;const small=frame.clientWidth<768;
 const tall=(el)=>el&&el.getBoundingClientRect().height>=(small?44:30);
 const button=()=>doc().querySelector('[data-mail-ai-check]');const counts=()=>doc().querySelector('[data-mail-ai-counts]');const visible=(el)=>el&&el.getClientRects().length>0;
 const row=(id)=>doc().querySelector('input[name="pick[]"][value="'+id+'"]');
 try {
  await load(()=>frame.src='/mail/index?mailbox=TEAM&unread=1&page=2&actor=2801&tenant=1&locale=LOCALE','list');
  check(button()&&button().disabled&&!visible(button())&&button().textContent===T.button+' (0)'&&!visible(counts())&&!overflow(),'No bar before a tick');
  check(row(NEW1).getAttribute('aria-label').startsWith(T.pick),'Labelled rows');
  const why=doc().getElementById('mail-why-RUNNING');
  check(visible(why)&&why.textContent===T.why,'The reason of the row without a tick is visible');
  const all=[...doc().querySelectorAll('[data-mail-pick-all]')].find(visible);const rows=[...doc().querySelectorAll('input[name="pick[]"]')];
  check(all&&!all.checked&&tall(all.closest('label')||all.closest('th')),'Page tick shown');
  all.click();
  check(rows.every(r=>r.checked)&&doc().querySelector('[data-mail-pick-count]').textContent===String(rows.length)&&button().textContent===T.button+' ('+rows.length+')','The page tick ticks every row of the page');
  row(NEW1).click();
  check(all.indeterminate&&!all.checked,'Partly ticked');
  all.click();check(all.checked&&rows.every(r=>r.checked),'All again');
  all.click();check(!all.checked&&rows.every(r=>!r.checked)&&!visible(button()),'None: the bar goes');
  row(NEW1).click();row(NEW2).click();
  check(tall(button())&&!button().disabled&&button().textContent===T.button+' (2)'&&!visible(counts()),'Two new: the bar appears, no note');
  row(REPEAT).click();
  check(button().textContent===T.button+' (3)'&&visible(counts())&&counts().textContent.startsWith(T.counts)&&counts().textContent.includes(T.cost)&&!overflow(),'One again: counted apart with the note on cost');
  check(!visible(doc().querySelector('[data-mail-move-count-wrap]')),'No number to move without the move permission');
  await load(()=>button().click(),'check');
  const outcome=doc().querySelector('[data-mail-ai-checked]');
  check(outcome&&outcome.children.length===1&&outcome.textContent.includes(T.done)&&frame.contentWindow.location.search.includes('page=2')&&frame.contentWindow.location.search.includes('unread=1')&&!overflow(),'Outcome on the same page and filter');
  check(button().disabled&&!row(NEW1)&&!row(REPEAT),'Requested rows wait for their result');
  const link=[...doc().querySelectorAll('.dw-mail-list__subject a')].find(a=>a.textContent.includes(T.subject));
  await load(()=>link.click(),'message');
  const again=[...doc().querySelectorAll('#mail-ai button')].find(b=>b.textContent===T.again);
  check(again&&tall(again)&&doc().querySelector('#mail-ai').textContent.includes(T.summary)&&!overflow(),'Message page: check again, result shown');
  // Sent by the page, its section replaced without a reload.
  step='again';frame.contentWindow.kept=1;again.click();
  const wait=async(test,ms)=>{for(let i=0;i<ms/100;i++){if(test())return true;await new Promise(r=>setTimeout(r,100))}return false};
  check(await wait(()=>doc().querySelector('[data-mail-ai-repeat=waiting]'),15000)&&frame.contentWindow.kept===1,'Requested again without a reload');
  check(doc().querySelector('[data-mail-ai-repeat=waiting]')&&doc().querySelector('#mail-ai').textContent.includes(T.summary)&&!overflow(),'Requested again; the result stays');
  result.textContent='PASS: ticks with count, new and again apart with the note on cost, outcome on the same page and filter, checked again on the message page with the result kept';
 } catch (error) { result.textContent='FAIL after '+step+': '+error.message; }
})();
'''
texts = {'de_DE': {'why': 'KI-Prüfung läuft', 'pick': 'Auswählen:', 'button': 'Mit KI prüfen', 'counts': '2 neu · 1 erneut', 'cost': 'kostenpflichtige', 'done': '2 neu · 1 erneut', 'again': 'Erneut mit KI prüfen',
                   'subject': 'Anfrage 52', 'summary': 'Anfrage nach Preis und Lieferzeit.'},
         'en_US': {'why': 'AI check under way', 'pick': 'Select:', 'button': 'Check with AI', 'counts': '2 new · 1 again', 'cost': 'charged', 'done': '2 new · 1 again', 'again': 'Check again with AI',
                   'subject': 'Anfrage 52', 'summary': 'Anfrage nach Preis und Lieferzeit.'}}
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']


def shoot(name, path, width, height=None):
    target = shots/f'{name}-{width}.png'
    subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{height or (1300 if width > 500 else 2600)}', '--screenshot='+str(target),
                               '--user-data-dir='+str(work/f'chromium-select-shot-{width}'), address+path], capture_output=True, timeout=60)
    check(target.stat().st_size > 5000, 'Screenshot ' + target.name)


for locale, text in texts.items():
    for width in [1280, 390]:
        php(results)
        lang = locale[:2]
        q = f'actor=2801&tenant=1&locale={locale}'
        shoot(f'ai-select-list-{lang}', f'{listing}&{q}', width)
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:900px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>'
                                         % (width, script.replace('LOCALE', locale).replace('TEAM', str(team)).replace('NEW1', str(ids[53])).replace('NEW2', str(ids[54])).replace('REPEAT', str(ids[50])).replace('RUNNING', str(ids[52]))
                                            .replace('TEXT', json.dumps(text, ensure_ascii=False))))
        browser = subprocess.run(chromium + ['--virtual-time-budget=60000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-select-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=180)
        match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
        check(match and match.group(1).startswith('PASS:'), f'Browser {locale} {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
        print(f'{locale} {width}px: {match.group(1)}')
        check([r['origin'] for r in jobs() if r['state'] == 'queued'] == ['select', 'select', 'select'] and untouched() == before, 'Exactly the ticked three queued, nothing else changed')
        shoot(f'ai-select-outcome-{lang}', f'{listing}&checked=2-1-0-0&{q}', width, 900 if width > 500 else 1800)
        shoot(f'ai-select-repeat-{lang}', f'/mail/index/message/id/{ids[51]}?mailbox={team}&{q}', width, 1100 if width > 500 else 2200)

# Clean up: the work items of this flow, the access as found, hints off.
php(f'$db->query("DELETE FROM mailai WHERE mailboxid IN ({team}, {own})"); $db->query("DELETE FROM mailaiaccess WHERE clientid = 1"); foreach (json_decode({json.dumps(json.dumps(access))}, true) as $row) $db->insert("mailaiaccess", $row);'
    f' $db->query("DELETE FROM mailaiusage WHERE clientid = 1"); $db->update("mailbox", ["aimode" => "off"], ["id IN (?)" => [{team}, {own}]]); echo "null";')
print(f'PASS: {checks} AI selection HTTP, CSRF, rights and browser checks; screenshots in {shots}')
