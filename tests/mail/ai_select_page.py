"""Mit KI prüfen for everything one start view offers to tick (production finding of 21.12.2026), over loopback HTTP with the
real ACL and CSRF plugins, then headless Chromium: the first open matters above the list and the 50 rows of the first page
of a personal INBOX are 55 different messages; ticking the whole page and checking requests exactly the rows the button
counts, rows only to be moved or already waiting are left out, and one click checks at most Mail_Model_Inbox::PICKABLE
rows: more are refused as a whole with a notice, and the page says so before sending. Also 50, 51 and 55 ticked, a mixed
selection, rows changed after the page was shown, manipulated requests (more than a page shows, foreign, unticked states,
no token, GET) and the rows per page of a device (VM-196: 50 until a person chooses, cookie mail-limit, the form with
its button, also without scripts). No model is called: requests are only queued."""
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
    result = subprocess.run(['php'], input='<?php require ' + json.dumps(str(root/'tests/mail/bootstrap.php')) + '; $db = Mail_Model_Database::adapter(); ' + code,
                            capture_output=True, text=True, env=dict(os.environ, DEWAWI_MAIL_TEST=str(work)), timeout=60)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)
    return json.loads(result.stdout or 'null')


# 4701 owns the released personal "Start KI" of tenant 1 with 60 unread messages in its INBOX, 4703 belongs to tenant 2.
# Messages 51-55 carry a result asking for a reply: they lead the start view (first open matters) but lie on page 2 of the
# list, so the start view shows 55 different messages. Messages 1 and 2 are to be checked by a person, 3 is waiting.
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
$access = $db->fetchAll('SELECT * FROM mailaiaccess WHERE clientid = 1');
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 1000, ?, ?, ?, 0) ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = 1000, credential = COALESCE(credential, VALUES(credential))',
	[DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'fake-select-page-' . bin2hex(random_bytes(12))), $now, $now]);
foreach ([4701 => 1, 4703 => 2] as $user => $client) $db->insert('user', ['id' => $user, 'name' => 'Startseite ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Start KI', 'address' => 'start-ki@select-page.test', 'type' => 'personal', 'owneruserid' => 4701, 'aimode' => 'manual', 'created' => $now,
	'imaphost' => 'mail.test', 'imapport' => 993, 'imapsecurity' => 'tls', 'imapuser' => 'x', 'credentialsource' => 'imap', 'syncenabled' => 1, 'syncstatus' => 'ok', 'lastsuccess' => $now, 'foldersync' => $now]);
$box = (int)$db->lastInsertId();
$db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => 4701, 'canwork' => 0, 'created' => $now]);
$db->insert('mailboxlog', ['clientid' => 1, 'mailboxid' => $box, 'action' => 'ai_manual', 'actor' => 4701, 'created' => $now]);
$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $box, 'name' => 'INBOX', 'role' => 'inbox', 'pathdelimiter' => '/', 'uidvalidity' => 7, 'uidnext' => 61, 'servercount' => 60, 'pendingcount' => 0,
	'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
// An archive folder lets the owner tick every row for moving, including those that cannot be checked.
$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $box, 'name' => 'Archiv', 'role' => 'archive', 'pathdelimiter' => '/', 'uidvalidity' => 8, 'uidnext' => 1, 'servercount' => 0, 'pendingcount' => 0,
	'syncstatus' => 'ok', 'created' => $now]);
$ids = [];
for ($i = 1; $i <= 60; $i++) {
	$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => $box, 'sourcekey' => hash('sha256', 'selectpage' . $box . '-' . $i), 'source' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => $i,
		'subject' => "Start KI Anfrage $i", 'fromname' => 'Kunde ' . $i, 'fromaddress' => 'kunde' . $i . '@kunde.test', 'bodytext' => 'Bitte um Angebot ' . $i, 'receivedutc' => gmdate('Y-m-d H:i:s', time() - 600 * $i),
		'seenatimport' => 0, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/selectpage/' . $box . '-' . $i, 'rawsize' => 1, 'rawsha256' => hash('sha256', 'selectpage raw' . $box . '-' . $i), 'created' => $now]);
	$ids[] = (int)$db->lastInsertId();
}
echo json_encode(['box' => $box, 'ids' => $ids, 'access' => $access]);
''')
box, ids, access = seed['box'], seed['ids'], seed['access']
# The states of the start view, set again before each request: results for 51-55, a manual one for 1 and 2, 3 waiting.
reset = (r'''$db->query("DELETE FROM mailai WHERE mailboxid = BOX"); $old = gmdate('Y-m-d H:i:s', time() - 3600);
$row = static fn(int $id, array $values) => $db->insert('mailai', $values + ['clientid' => 1, 'mailboxid' => BOX, 'mailmessageid' => $id, 'rawsha256' => $db->fetchOne('SELECT rawsha256 FROM mailmessage WHERE id = ?', [$id]),
	'origin' => 'manual', 'requestedby' => 4701, 'created' => $old, 'requested' => $old]);
foreach (array_slice(IDS, 50, 5) as $id) $row($id, ['state' => 'done', 'category' => 'Angebotsanfrage', 'priority' => 'normal', 'reply' => 'ja', 'summary' => 'Bitte um Antwort.', 'nextstep' => 'Antworten', 'finished' => $old, 'checked' => $old]);
foreach ([IDS[0], IDS[1]] as $id) $row($id, ['state' => 'manual', 'error' => 'attachment', 'finished' => $old]);
$row(IDS[2], ['state' => 'queued']);
$db->query('DELETE FROM mailaiusage WHERE clientid = 1'); echo 'null';'''.replace('BOX', str(box)).replace('IDS', json.dumps(ids)))
jobs = lambda: {int(row['mailmessageid']): (row['origin'], row['state'], int(row['generation'])) for row in
                php(f"echo json_encode($db->fetchAll('SELECT mailmessageid, origin, state, generation FROM mailai WHERE mailboxid = {box}'));")}
# Messages requested by the page: planned or waiting, apart from the row that was already waiting before.
requested = lambda: sorted(i for i, (origin, state, generation) in jobs().items() if state in ('queued', 'waiting') and i != ids[2])


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Session:
    def __init__(self, actor, tenant=1, locale='de_DE'):
        self.jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(self.jar))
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
        fields = list(fields)
        if token:
            fields.append(('_csrf', self.token))
        return self.open(path, urllib.parse.urlencode(fields).encode(), {'Content-Type': 'application/x-www-form-urlencoded'})


def form(body):
    """Hidden fields of the selection bar, the rows to tick (in page order, with what a check would do) and their states."""
    bar = re.search(r'<form class="dw-mail-move" id="mail-pick".*?</form>', body, re.S)
    return {'fields': [(name, value) for name, value in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', bar.group(0)) if name != '_csrf'],
            'picks': [(int(v), kind) for v, kind in re.findall(r'form="mail-pick" name="pick\[\]" value="(\d+)"(?: data-mail-move)?(?: data-mail-ai-kind="([a-z]+)")?', body)],
            'seen': {int(v): token for v, token in re.findall(r'<input type="hidden" form="mail-pick" name="seen\[(\d+)\]" value="([^"]+)">', body)}}


def submit(bar, picks):
    """What the browser sends: the bar's fields, the state shown of every row it offers to check, the ticked rows."""
    return bar['fields'] + [(f'seen[{i}]', token) for i, token in bar['seen'].items()] + [('pick[]', i) for i in picks]


owner, foreign = Session(4701), Session(4703, tenant=2)
start = f'/mail/index?mailbox={box}'
location = lambda answer: answer[2].get('Location') or ''
checked = lambda answer: urllib.parse.parse_qs(urllib.parse.urlparse(location(answer)).query).get('checked', [None])[0]
counted = lambda bar, picks: sum(1 for i, kind in bar['picks'] if i in picks and kind in ('new', 'repeat'))

# --- The start view: 55 different messages to tick --------------------------------------------------------------------------
php(reset)
status, body, _ = owner.get(start)
bar = form(body)
offered = [i for i, _ in bar['picks']]
check(status == 200 and len(offered) == 55 and len(set(offered)) == 55 and offered[:5] == ids[50:55] and offered[5:] == ids[:50] and 'data-mail-pick-all' in body,
      f'Start view: the five first matters and the 50 rows of the list, all different: {len(offered)} {len(set(offered))}')
check(set(bar['seen']) == set(ids[3:55]) and {kind for i, kind in bar['picks'] if i in ids[:3]} == {''} and counted(bar, offered) == 52,
      'States for the 52 rows a check would request; the two to be checked by a person and the waiting one carry none')

# --- 50, 51 and 55 ticked: exactly the counted rows -------------------------------------------------------------------------
for name, picks, expected in [('50 of the list', ids[:50], '47-0-0-0'), ('51', ids[:50] + [ids[50]], '47-1-0-0'), ('55', offered, '47-5-0-0')]:
    php(reset)
    answer = owner.post('/mail/index/check', submit(bar, picks))
    check(answer[0] == 302 and checked(answer) == expected and len(requested()) == counted(bar, picks), f'{name} ticked: {answer[0]} {location(answer)} {len(requested())}')
    check(jobs()[ids[2]] == ('manual', 'queued', 1) and jobs()[ids[0]][1] == 'manual', f'{name} ticked: the waiting row and those for a person unchanged')
page = owner.get(location(answer).replace(address, ''))[1]
check('<span data-mail-ai-checked-new>47 neu</span> · <span data-mail-ai-checked-repeat>5 erneut</span>' in page and 'MAIL_NOT_FOUND' not in page, 'Outcome of the whole page shown as counted')
# The same request again (a reload): nothing more, the 52 are counted as already planned.
answer = owner.post('/mail/index/check', submit(bar, offered))
check(checked(answer) == '0-0-52-0' and len(requested()) == 52 and {generation for i, (_, _, generation) in jobs().items() if i in ids[50:55]} == {2}, f'Sent again: no duplicate work item: {location(answer)}')

# --- A mixed selection, rows changed after the page -------------------------------------------------------------------------
php(reset)
answer = owner.post('/mail/index/check', submit(bar, ids[:3] + [ids[9], ids[52]]))
check(checked(answer) == '1-1-0-0' and requested() == sorted([ids[9], ids[52]]), f'Ticked to move or waiting: left out, the two others requested: {location(answer)}')
php(reset)
php(f"$db->insert('mailai', ['clientid' => 1, 'mailboxid' => {box}, 'mailmessageid' => {ids[19]}, 'rawsha256' => $db->fetchOne('SELECT rawsha256 FROM mailmessage WHERE id = ?', [{ids[19]}]), 'origin' => 'manual',"
    f" 'requestedby' => 4701, 'state' => 'done', 'category' => 'Service', 'priority' => 'normal', 'reply' => 'nein', 'summary' => 'Neu.', 'created' => gmdate('Y-m-d H:i:s'), 'requested' => gmdate('Y-m-d H:i:s'),"
    f" 'finished' => gmdate('Y-m-d H:i:s'), 'checked' => gmdate('Y-m-d H:i:s')]); echo 'null';")
answer = owner.post('/mail/index/check', submit(bar, offered))
page = owner.get(location(answer).replace(address, ''))[1]
check(checked(answer) == '46-5-0-1' and len(requested()) == 51 and '1 nicht angefordert (Ergebnis inzwischen neuer' in page, f'A result newer than the page: not repeated, named in the outcome: {location(answer)}')

# --- Manipulated requests: nothing requested ----------------------------------------------------------------------------------
php(reset)
fields = bar['fields'] + [(f'seen[{i}]', token) for i, token in bar['seen'].items()]
status, _, headers = owner.get(f'/mail/index/check?mailbox={box}&pick[]={ids[9]}')
refusals = {'GET': (status, headers.get('Allow')), 'no token': owner.post('/mail/index/check', submit(bar, offered), token=False)[0],
            'other tenant': foreign.post('/mail/index/check', submit(bar, offered))[0],
            'more than a page shows': owner.post('/mail/index/check', fields + [('pick[]', i) for i in range(1, 217)])[0]}
check(refusals == {'GET': (405, 'POST'), 'no token': 403, 'other tenant': 404, 'more than a page shows': 404} and requested() == [], f'Refused without a work item: {refusals}')
# One click checks at most 55 rows (Mail_Model_Inbox::PICKABLE): 55 are requested, 56 refused as a whole with a notice.
answer = owner.post('/mail/index/check', fields + [('pick[]', i) for i in ids[:58]] + [(f'seen[{i}]', '0') for i in ids[55:58]])
check(checked(answer) == '50-5-0-0' and len(requested()) == 55, f'55 rows to check ticked (with 3 of page 2): all requested: {location(answer)} {len(requested())}')
php(reset)
answer = owner.post('/mail/index/check', fields + [('pick[]', i) for i in ids[:59]] + [(f'seen[{i}]', '0') for i in ids[55:59]])
notice = urllib.parse.parse_qs(urllib.parse.urlparse(location(answer)).query)
page = owner.get(location(answer).replace(address, ''))[1]
check(answer[0] == 302 and notice.get('notice') == ['ai_select_many'] and notice.get('mailbox') == [str(box)] and requested() == [] and jobs()[ids[2]] == ('manual', 'queued', 1)
      and 'data-mail-notice="ai_select_many">Höchstens 55 Nachrichten auf einmal mit KI prüfen' in page and 'es wurde keine Prüfung gestartet.' in page,
      f'56 rows to check ticked: nothing requested, the same list says why: {answer[0]} {location(answer)} {len(requested())}')
# The same rows twice count once; a state of an unticked row requests nothing; a message nobody shows is skipped.
answer = owner.post('/mail/index/check', fields + [('pick[]', i) for i in offered + offered] + [(f'seen[{ids[57]}]', '0')])
check(checked(answer) == '47-5-0-0' and ids[57] not in requested() and len(requested()) == 52, f'Repeated rows and an unticked state: {location(answer)}')
php(reset)
answer = owner.post('/mail/index/check', fields + [('pick[]', ids[9]), ('pick[]', 2147483647), ('seen[2147483647]', '0')])
check(checked(answer) == '1-0-0-1' and requested() == [ids[9]], f'A message not visible: skipped: {location(answer)}')

# --- Rows per page of a device (VM-196) --------------------------------------------------------------------------------------
php(reset)
cookie = lambda: {c.name: c for c in owner.jar}.get('mail-limit')
values = lambda body: [int(v) for v in re.findall(r'form="mail-pick" name="pick\[\]" value="(\d+)"', body)]
status, body, _ = owner.get(start)
check(status == 200 and cookie() is None and len(values(body)) == 55 and re.search(r'<select class="dw-select" id="mail-size" name="limit"><option value="50" selected>50</option><option value="100">100</option><option value="200">200</option></select></label>\s*<button class="dw-btn dw-btn--ghost" type="submit">Übernehmen</button>', body)
      and 'data-mail-ai-many="55"' in body, 'Without a choice the server lists 50 and offers 50, 100 and 200')
# The form without scripts: only the cookie changes, the same list (place and filter) starts again at its first page.
for value in ['75', '0', '-50', 'abc', '100.0', '']:
    answer = owner.get(f'/mail/index?mailbox={box}&unread=1&page=2&after=x&limit={urllib.parse.quote(value)}')
    check(answer[0] == 302 and 'Set-Cookie' not in answer[2] and cookie() is None and urllib.parse.parse_qs(urllib.parse.urlparse(location(answer)).query) == {'mailbox': [str(box)], 'unread': ['1']},
          f'An invalid size {value!r}: no cookie, back to the first page of the list: {answer[0]} {location(answer)} {answer[2].get("Set-Cookie")}')
answer = owner.get(f'/mail/index?mailbox={box}&unread=1&page=2&after=x&limit=100')
check(answer[0] == 302 and urllib.parse.parse_qs(urllib.parse.urlparse(location(answer)).query) == {'mailbox': [str(box)], 'unread': ['1']} and cookie() is not None and cookie().value == '100'
      and cookie().path == '/' and 'samesite=lax' in answer[2].get('Set-Cookie', '').lower() and cookie().expires > time.time() + 360 * 86400, f'100 chosen: cookie for a year, first page of the same list: {location(answer)} {answer[2].get("Set-Cookie")}')
status, body, _ = owner.get(start)
shown = values(body)
check(status == 200 and len(shown) == 60 and shown[:5] == ids[50:55] and shown[5:] == ids[:50] + ids[55:] and '<option value="100" selected>100</option>' in body and requested() == [],
      f'The cookie lists 100: the five first matters and the other 55 rows of the list, each once: {status} {[ids.index(i) if i in ids else i for i in shown]} {requested()}')
# Everything one page of 100 offers to tick is more than one click checks: refused, nothing requested.
bar100 = form(body)
answer = owner.post('/mail/index/check', submit(bar100, shown))
check(answer[0] == 302 and 'notice=ai_select_many' in location(answer) and requested() == [], f'The whole page of 100 ticked: refused with the notice: {location(answer)}')
answer = owner.get(f'/mail/index?mailbox={box}&limit=50')
check(answer[0] == 302 and cookie().value == '50' and len(values(owner.get(start)[1])) == 55, 'Back to 50')


# --- Headless Chromium: tick the whole start view and check ------------------------------------------------------------------
script = r'''
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');const T=TEXT;
 const check=(ok,message)=>{if(!ok)throw new Error(message)};const errors=[];
 let step='start';const load=(action,name)=>new Promise((resolve,reject)=>{step=name||step;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step)),20000);frame.onload=()=>{clearTimeout(timer);frame.contentWindow.addEventListener('error',e=>errors.push(e.message));setTimeout(resolve,300)};action()});
 const doc=()=>frame.contentDocument;const visible=(el)=>el&&el.getClientRects().length>0;const overflow=()=>doc().documentElement.scrollWidth>frame.clientWidth+1;
 const button=()=>doc().querySelector('[data-mail-ai-check]');
 try {
  await load(()=>frame.src='/mail/index?mailbox=BOX&actor=4701&tenant=1&locale=LOCALE','start');
  const rows=[...doc().querySelectorAll('input[name="pick[]"]')];
  check(rows.length===55&&doc().querySelectorAll('input[name="pick[]"][data-mail-ai-kind]').length===52,'55 rows to tick on the start view: '+rows.length);
  // Each part has its own tick (the first matters, the list below them); a first matter without a visible tick of its
  // part (on a phone) is ticked by itself.
  const alls=[...doc().querySelectorAll('[data-mail-pick-all]')].filter(visible);
  check(alls.length&&alls.every(a=>!a.checked),'Page ticks shown: '+alls.length);
  alls.forEach(a=>a.click());
  check(rows.filter(r=>!r.closest('[data-mail-first]')).every(r=>r.checked),'The tick of the list ticks its rows');
  rows.filter(r=>!r.checked).forEach(r=>r.click());
  check(rows.every(r=>r.checked)&&button().textContent===T.button+' (52)'&&!button().disabled&&visible(button())&&!overflow(),'Whole page ticked, the button counts 52: '+button().textContent);
  await load(()=>button().click(),'check');
  const outcome=doc().querySelector('[data-mail-ai-checked]');
  check(outcome&&outcome.textContent.includes(T.done)&&!doc().body.textContent.includes(T.missing)&&!overflow(),'Outcome as counted, no error: '+(outcome?outcome.textContent:doc().body.textContent.slice(0,200)));
  check(!errors.length,'No script errors: '+errors.join(';'));
  result.textContent='PASS: whole start view ticked, 52 counted and requested, outcome shown';
 } catch (error) { result.textContent='FAIL after '+step+': '+error.message; }
})();
'''
# The rows per page (VM-196) on the start view with its states as before: 50 until a person chooses, at every width, the
# pages and the size in one row (below the pages on a phone), 100 chosen with its button: everything one click would check
# is more than 55, so the button waits until fewer are ticked; back to 50; nothing is requested.
sizes = r'''
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');const T=TEXT;
 const check=(ok,message)=>{if(!ok)throw new Error(message)};const errors=[];
 let step='start';const load=(action,name)=>new Promise((resolve,reject)=>{step=name||step;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step)),20000);frame.onload=()=>{clearTimeout(timer);frame.contentWindow.addEventListener('error',e=>errors.push(e.message));setTimeout(resolve,300)};action()});
 const doc=()=>frame.contentDocument;const visible=(el)=>el&&el.getClientRects().length>0;const overflow=()=>doc().documentElement.scrollWidth>frame.clientWidth+1;
 const button=()=>doc().querySelector('[data-mail-ai-check]');
 try {
  // Rows per page (VM-196): 50 until a person chooses, at every width; one cookie for the whole installation.
  await load(()=>frame.src='/mail/index?mailbox=BOX&actor=4701&tenant=1&locale=LOCALE','start');
  check(!doc().cookie.includes('mail-limit=')&&doc().querySelectorAll('input[name="pick[]"]').length===55,'No size before a choice, 50 rows and the first matters: '+doc().cookie);
  const paging=()=>{const nav=doc().querySelector('.dw-mail-paging .dw-mail-pages'),form=doc().querySelector('.dw-mail-paging form[data-mail-size]');return {nav,form,select:form&&form.querySelector('select[name=limit]'),apply:form&&form.querySelector('button[type=submit]')}};
  let p=paging();
  const box=(el)=>el.getBoundingClientRect();
  check(p.nav&&p.form&&visible(p.select)&&p.select.value==='50'&&visible(p.apply)&&p.apply.textContent.trim()===T.apply&&(WIDE?box(p.form).top<box(p.nav).bottom&&box(p.form).left>box(p.nav).right:box(p.form).top>=box(p.nav).bottom),
        'Pages and the size: '+(WIDE?'one row':'the size below the pages')+(p.nav&&p.form?' '+JSON.stringify([box(p.nav),box(p.form)]):''));
  p.select.value='100';
  await load(()=>p.apply.click(),'size 100');
  p=paging();
  const many=doc().querySelector('[data-mail-ai-many]');
  const page=[...doc().querySelectorAll('input[name="pick[]"]')];
  check(!p.nav&&p.select&&p.select.value==='100'&&page.length===60&&many&&!visible(many)&&doc().cookie.includes('mail-limit=100')&&!overflow(),'100 chosen: 60 rows on one page: '+page.length+' '+doc().cookie);
  [...doc().querySelectorAll('[data-mail-pick-all]')].filter(visible).forEach(a=>a.click());
  page.filter(r=>!r.checked).forEach(r=>r.click());
  check(button().textContent===T.button+' (57)'&&button().disabled&&visible(many)&&many.textContent.includes(T.many)&&!overflow(),'57 to check: the button waits, the bar says why: '+button().textContent);
  page.filter(r=>r.dataset.mailAiKind==='new').slice(-2).forEach(r=>r.click());
  check(button().textContent===T.button+' (55)'&&!button().disabled&&!visible(many),'55 to check: the button is ready: '+button().textContent);
  p.select.value='50';
  await load(()=>p.apply.click(),'size 50');
  check(doc().querySelectorAll('input[name="pick[]"]').length===55&&doc().querySelector('select[name=limit]').value==='50'&&(doc().cookie.match(/(?:^|; )mail-limit=/g)||[]).length===1&&doc().cookie.includes('mail-limit=50')
        &&!doc().querySelector('[data-mail-notice]'),'50 chosen: the start view again with 55 rows, one cookie: '+doc().cookie);
  check(!errors.length,'No script errors: '+errors.join(';'));
  result.textContent='PASS: 50 until chosen, pages and size placed, 100 rows: 57 to check wait, 55 ready; back to 50';
 } catch (error) { result.textContent='FAIL after '+step+': '+error.message; }
})();
'''
texts = {'de_DE': {'button': 'Mit KI prüfen', 'done': '47 neu · 5 erneut', 'missing': 'nicht vorhanden oder für Sie nicht freigegeben', 'many': 'Höchstens 55 Nachrichten auf einmal mit KI prüfen', 'apply': 'Übernehmen'},
         'en_US': {'button': 'Check with AI', 'done': '47 new · 5 again', 'missing': 'does not exist or has not been shared with you', 'many': 'Check at most 55 messages with AI at once', 'apply': 'Apply'}}
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']
for locale, width in [('de_DE', 1280), ('de_DE', 390), ('en_US', 1280)]:
    php(reset)
    (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:900px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>'
                                     % (width, script.replace('LOCALE', locale).replace('WIDE', 'true' if width > 767 else 'false').replace('BOX', str(box)).replace('TEXT', json.dumps(texts[locale], ensure_ascii=False))))
    browser = subprocess.run(chromium + ['--virtual-time-budget=60000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-select-page-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=180)
    match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
    check(match and match.group(1).startswith('PASS:'), f'Browser {locale} {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
    check(len(requested()) == 52 and jobs()[ids[2]] == ('manual', 'queued', 1), f'Browser {locale} {width}: the 52 counted rows requested, nothing else')
    print(f'{locale} {width}px: {match.group(1)}')
    php(reset)
    (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:900px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>'
                                     % (width, sizes.replace('LOCALE', locale).replace('WIDE', 'true' if width > 767 else 'false').replace('BOX', str(box)).replace('TEXT', json.dumps(texts[locale], ensure_ascii=False))))
    browser = subprocess.run(chromium + ['--virtual-time-budget=60000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-select-size-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=180)
    match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
    check(match and match.group(1).startswith('PASS:') and requested() == [], f'Browser sizes {locale} {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
    print(f'{locale} {width}px: {match.group(1)}')
    subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{1300 if width > 500 else 2600}', '--screenshot='+str(shots/f'ai-select-page-{locale[:2]}-{width}.png'),
                               '--user-data-dir='+str(work/f'chromium-select-page-shot-{locale}-{width}'), f'{address}{start}&checked=47-5-0-0&actor=4701&tenant=1&locale={locale}'], capture_output=True, timeout=60)

# Clean up: the work items of this flow, the access as found, hints off.
php(f'$db->query("DELETE FROM mailai WHERE mailboxid = {box}"); $db->query("DELETE FROM mailaiaccess WHERE clientid = 1"); foreach (json_decode({json.dumps(json.dumps(access))}, true) as $row) $db->insert("mailaiaccess", $row);'
    f' $db->query("DELETE FROM mailaiusage WHERE clientid = 1"); $db->update("mailbox", ["aimode" => "off"], ["id = ?" => {box}]); echo "null";')
print(f'PASS: {checks} AI checks of a whole start view (55 rows) HTTP, CSRF, limit and browser checks; screenshots in {shots}')
