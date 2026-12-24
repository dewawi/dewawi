"""Automatic update of the list over loopback HTTP with the real ACL and CSRF plugins: the state of a list (only what the list
shows this user at its place), its refusals and its session cache; then headless Chromium at 1280/390 px with a driven clock
(update of an unused list, notice while it is in use, hidden, idle, offline and expired pages, refusals and failures, the way
back from a message)."""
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
    """Runs fixture code with the test bootstrap against the isolated database; returns its JSON output."""
    result = subprocess.run(['php'], input='<?php require ' + json.dumps(str(root/'tests/mail/bootstrap.php')) + '; $db = Mail_Model_Database::adapter(); ' + code,
                            capture_output=True, text=True, env=dict(os.environ, DEWAWI_MAIL_TEST=str(work)), timeout=60)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)
    return json.loads(result.stdout or 'null')


# 7601 owns a personal mailbox and works in the team mailbox with 7602; 7605 alone is a member of a further shared mailbox
# of the tenant; 7603 is deactivated; 7604 works in tenant 2.
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
foreach ([7601 => [1, 1], 7602 => [1, 1], 7603 => [1, 0], 7604 => [2, 1], 7605 => [1, 1]] as $user => [$client, $active])
	$db->insert('user', ['id' => $user, 'name' => 'State flow ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => $active, 'deleted' => 0]);
$box = static function (array $values) use ($db, $now): int {
	$db->insert('mailbox', $values + ['clientid' => 1, 'created' => $now, 'imaphost' => 'mail.test', 'imapport' => 993, 'imapsecurity' => 'tls', 'credentialsource' => 'imap', 'syncenabled' => 1,
		'syncstatus' => 'ok', 'lastsuccess' => $now, 'foldersync' => $now]);
	return (int)$db->lastInsertId();
};
$own = $box(['name' => 'Stand Eigen', 'address' => 'stateown@mail.test', 'imapuser' => 'stateown@mail.test', 'type' => 'personal', 'owneruserid' => 7601]);
$team = $box(['name' => 'Stand Team', 'address' => 'stateteam@mail.test', 'imapuser' => 'stateteam@mail.test', 'type' => 'shared']);
$other = $box(['name' => 'Stand Fremd', 'address' => 'stateother@mail.test', 'imapuser' => 'stateother@mail.test', 'type' => 'shared']);
$tenant = $box(['clientid' => 2, 'name' => 'Stand Mandant', 'address' => 'statetenant@mail.test', 'imapuser' => 'statetenant@mail.test', 'type' => 'shared']);
foreach ([[$own, 7601, 1], [$team, 7601, 1], [$team, 7602, 1], [$other, 7605, 1], [$tenant, 7604, 2]] as [$mailbox, $user, $client])
	$db->insert('mailboxuser', ['clientid' => $client, 'mailboxid' => $mailbox, 'userid' => $user, 'created' => $now]);
$folders = [];
foreach ([[$own, 1], [$team, 1], [$other, 1], [$tenant, 2]] as [$mailbox, $client]) {
	$db->insert('mailfolder', ['clientid' => $client, 'mailboxid' => $mailbox, 'name' => 'INBOX', 'role' => 'inbox', 'pathdelimiter' => '/', 'uidvalidity' => 7, 'uidnext' => 10, 'servercount' => 1,
		'pendingcount' => 0, 'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
	$folders[$mailbox] = (int)$db->lastInsertId();
}
echo json_encode(['own' => $own, 'team' => $team, 'other' => $other, 'tenant' => $tenant, 'folders' => $folders]);
''')
own, team, other, tenant, folders = seed['own'], seed['team'], seed['other'], seed['tenant'], {int(key): value for key, value in seed['folders'].items()}
uid = [0]


def message(mailbox, subject, client=1):
    uid[0] += 1
    return php(f'''$db->insert('mailmessage', ['clientid' => {client}, 'mailboxid' => {mailbox}, 'sourcekey' => hash('sha256', 'stateflow{uid[0]}'), 'source' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7,
        'uid' => {uid[0]}, 'subject' => {json.dumps(subject)}, 'fromname' => 'Absender {uid[0]}', 'fromaddress' => 'absender{uid[0]}@kunde.test', 'bodytext' => 'Inhalt', 'searchtext' => 'Inhalt',
        'receivedutc' => gmdate('Y-m-d H:i:s', time() - {3600 - uid[0]}), 'seenatimport' => 0, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/stateflow/{uid[0]}', 'rawsize' => 1,
        'rawsha256' => str_repeat('e', 64), 'created' => gmdate('Y-m-d H:i:s')]); echo (int)$db->lastInsertId();''')


ownFirst, ownSecond = message(own, 'Eigene Anfrage'), message(own, 'Eigene Rechnung')
teamFirst, teamSecond = message(team, 'Team Anfrage Stand'), message(team, 'Team Lieferung Stand')
message(other, 'Fremde Anfrage')
message(tenant, 'Mandant Anfrage', client=2)


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Session:
    def __init__(self, actor, tenant=1, locale='de_DE', page='/mail/index?all=1'):
        self.actor, self.tenant = actor, tenant
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.status, self.body, _ = self.get(page + ('&' if '?' in page else '?') + f'actor={actor}&tenant={tenant}&locale={locale}')
        token = re.search(r'name="dewawi-csrf-token" content="([^"]+)"', self.body)
        self.token = token.group(1) if token else ''

    def open(self, path, data=None, headers=None, method=None):
        request = urllib.request.Request(address + path, data=data, headers=headers or {}, method=method or ('POST' if data is not None else 'GET'))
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

    def state(self, query='', context=None):
        context = f'{self.actor}:{self.tenant}' if context is None else context
        status, body, headers = self.get('/mail/index/state?' + '&'.join(part for part in [query, 'context=' + urllib.parse.quote(context) if context != '' else ''] if part))
        try:
            data = json.loads(body)
        except ValueError:
            data = None
        return status, data, headers


def live(body):
    match = re.search(r'<div class="dw-mail-changed" role="status" data-mail-state="([0-9a-f]{16})" data-mail-state-url="([^"]*)" data-context="([^"]*)"', body)
    return match and (match.group(1), match.group(2).replace('&amp;', '&'), match.group(3))


def fresh(actor=7601, query='', tenant=1):
    """The state as a new session of the user sees it (no remembered state)."""
    status, data, _ = Session(actor, tenant).state(query)
    check(status == 200 and set(data) == {'state'} and re.fullmatch(r'[0-9a-f]{16}', data['state']), f'State of {actor} {query}: {status} {data}')
    return data['state']


def fingerprint():
    return php('echo json_encode(array_map(fn($row) => $row["Checksum"], $db->fetchAll("CHECKSUM TABLE mailmessage, mailmessageuser, mailfollow, mailai, mailbox, mailboxuser, mailboxlog, mailfolder, user")));')


# The page carries the state of its list, its address (place and filter as the page shows them) and its context.
owner = Session(7601)
check(owner.status == 200 and live(owner.body) and live(owner.body)[1] == '/mail/index/state' and live(owner.body)[2] == '7601:1', 'Combined list with its state: ' + str(live(owner.body)))
# Each list's state at its address equals the page's, so an unused list is not shown anew every minute.
def same(session, body):
    page = live(body)
    status, data, _ = session.state(page[1].partition('?')[2]) if page else (0, None, None)
    check(status == 200 and data == {'state': page[0]}, f'State at the address of the list equals the page: {page} {status} {data}')
    return page


filtered = Session(7601, page=f'/mail/index?mailbox={team}&q=Anfrage&unread=1&view=open')
page = same(filtered, filtered.body)
check(page and page[1] == f'/mail/index/state?mailbox={team}&q=Anfrage&unread=1&view=open', 'State address of a filtered list: ' + str(page))
# Without parameters the page shows the place last opened (here the own mailbox) and names it in its address.
plain = Session(7601, page=f'/mail/index?mailbox={own}')
page = same(plain, plain.get('/mail/index')[1])
check(page and page[1] == f'/mail/index/state?mailbox={own}', 'The list without parameters names the mailbox it shows: ' + str(page))
folder = Session(7601, page=f'/mail/index?folder={folders[own]}')
page = same(folder, folder.body)
check(page and page[1] == f'/mail/index/state?folder={folders[own]}', 'A folder list names its folder: ' + str(page))

# Answer: only the state, as JSON that is never stored, equal to the page's; reading writes nothing.
before = fingerprint()
reader = Session(7601)
status, data, headers = reader.state()
check(status == 200 and data == {'state': live(reader.body)[0]}, f'State equals the page: {status} {data}')
check(headers['Content-Type'] == 'application/json' and 'no-store' in headers['Cache-Control'] and headers['X-Content-Type-Options'] == 'nosniff', 'JSON, not stored, not sniffed: ' + str(dict(headers)))
check(fingerprint() == before, 'Reading the state writes nothing')
status, _, headers = reader.post('/mail/index/state', {'context': '7601:1'})
check(status == 405 and headers['Allow'] == 'GET, HEAD', f'Only GET: {status} {headers["Allow"]}')
check(reader.post('/mail/index/state', {'context': '7601:1'}, token=False)[0] == 403, 'POST without token refused first')
check(reader.open('/mail/index/state?context=7601:1&guest=1')[0] == 302, 'Signed out: to the login')

# Refusals: another or no context, deactivated user, places of others.
for context in ['', '7602:1', '7601:2', '7601:1:1', '7601']:
    check(reader.state(context=context)[0] == 403, 'Context refused: ' + repr(context))
check(Session(7603).state()[0] == 403, 'Deactivated user refused')
for query in [f'mailbox={other}', f'mailbox={tenant}', f'folder={folders[other]}', f'folder={folders[tenant]}', 'mailbox=x', 'folder=0', 'mailbox=99999999']:
    status, data, _ = reader.state(query)
    check(status == 404 and data['ok'] is False and 'state' in data and data['state'] == 'error', f'Place {query} not found: {status} {data}')
check(reader.state(f'folder={folders[own]}')[0] == 200 and reader.state(f'mailbox={team}')[0] == 200, 'Own places answered')
tenantTwo = Session(7604, tenant=2)
check(tenantTwo.state(f'mailbox={tenant}')[0] == 200 and tenantTwo.state(f'mailbox={team}')[0] == 404 and tenantTwo.state(context='7604:1')[0] == 403, 'In tenant 2 only its mailboxes')

# AI results move it only where this user sees the hints: the team mailbox shows them, the own personal mailbox has not
# released them. Tenant 1 has its own AI access for this (a sealed synthetic key that is never sent).
calls = lambda: (work/'ai-calls.log').read_text().count('\n') if (work/'ai-calls.log').exists() else 0
leaks = lambda: urllib.request.urlopen(address + '/leak-count', timeout=30).read().decode()
spent = lambda: php('echo json_encode([(int)$db->fetchOne("SELECT COALESCE(SUM(calls), 0) FROM mailaiusage WHERE clientid = 1"), (int)$db->fetchOne("SELECT COUNT(*) FROM mailai WHERE clientid = 1")]);')
before_ai = (calls(), leaks(), spent())
access = php(r'''
$saved = $db->fetchRow('SELECT * FROM mailaiaccess WHERE clientid = 1') ?: null;
$now = gmdate('Y-m-d H:i:s');
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 50, ?, ?, ?, 4)'
	. ' ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = 50, credential = COALESCE(credential, VALUES(credential)), modified = VALUES(modified)',
	[DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'fake-state-flow-' . bin2hex(random_bytes(12))), $now, $now]);
$db->query("UPDATE mailbox SET aimode = 'manual' WHERE id IN (?, ?)", [''' + f'{own}, {team}' + r''']);
echo json_encode($saved);
''')
result = lambda mailbox, message: php(f'''$now = gmdate("Y-m-d H:i:s"); $db->insert("mailai", ["clientid" => 1, "mailboxid" => {mailbox}, "mailmessageid" => {message}, "rawsha256" => str_repeat("e", 64), "origin" => "auto",
    "state" => "done", "category" => "Angebotsanfrage", "priority" => "normal", "reply" => "ja", "created" => $now, "requested" => $now, "finished" => $now, "checked" => $now]); echo "null";''')
base = fresh()
result(own, ownFirst)
check(fresh() == base, 'An AI result in a mailbox whose hints the user does not see does not move it')
result(team, teamFirst)
check(fresh() != base, 'An AI result shown to the user moves it')
php("$db->query('DELETE FROM mailaiaccess WHERE clientid = 1');" + (f"$db->insert('mailaiaccess', json_decode({json.dumps(json.dumps(access))}, true));" if access else '') + "echo 'null';")

# Only what the list shows this user moves the state.
base, colleague, ownBox = fresh(), fresh(7602), fresh(query=f'mailbox={own}')
message(other, 'Noch eine fremde Anfrage')
check(fresh() == base, 'A message in a mailbox without membership does not move it')
message(tenant, 'Noch eine Mandant Anfrage', client=2)
check(fresh() == base, 'A message of another tenant does not move it')
php(f'$db->insert("mailfollow", ["clientid" => 1, "mailboxid" => {team}, "mailmessageid" => {teamFirst}, "userid" => 7602, "followup" => date("Y-m-d", time() + 86400), "revision" => 1, "changedby" => 7602, "changed" => gmdate("Y-m-d H:i:s")]); echo "null";')
check(fresh() == base, "A colleague's private reminder does not move it")
check(fresh(7602) != colleague, "The colleague's own reminder moves the colleague's state")
php(f'$db->insert("mailmessageuser", ["clientid" => 1, "mailmessageid" => {teamSecond}, "userid" => 7602, "seen" => 1, "modified" => gmdate("Y-m-d H:i:s")]); echo "null";')
check(fresh() == base, "A colleague's read state does not move it")
status, _, _ = owner.post('/mail/index/read', {'id': teamSecond})
changed = fresh()
check(status == 302 and changed != base, 'Own read state moves it')
php(f'$db->insert("mailfollow", ["clientid" => 1, "mailboxid" => {team}, "mailmessageid" => {teamFirst}, "userid" => 0, "need" => "reply", "revision" => 1, "changedby" => 7602, "changed" => gmdate("Y-m-d H:i:s")]); echo "null";')
check(fresh() not in (base, changed), 'The matter as people decided it moves it')
php(f'$db->update("mailmessage", ["workstate" => "progress", "workuserid" => 7602, "workrevision" => 1], ["id = ?" => {teamFirst}]); echo "null";')
changed = fresh()
check(fresh(query=f'mailbox={own}') == ownBox, 'Changes in the team mailbox leave the own mailbox list alone')
message(team, 'Team Neue Anfrage')
check(fresh() != changed and fresh(query=f'mailbox={own}') == ownBox, 'A new message moves the list of its place only')
php(f'$db->update("mailmessage", ["serverdeleted" => gmdate("Y-m-d H:i:s")], ["id = ?" => {ownSecond}]); echo "null";')
check(fresh(query=f'mailbox={own}') != ownBox, 'A message another program marked for deletion moves it')

# The session answers the same list again for 20 seconds, but rights and place come first.
cached = Session(7601)
first = cached.state(f'mailbox={team}')[1]['state']
message(team, 'Team Anfrage im Cache')
check(cached.state(f'mailbox={team}')[1]['state'] == first and fresh(query=f'mailbox={team}') != first, 'Remembered within 20 seconds, new for a new session')
check(cached.state()[1]['state'] != first, 'Another list is computed anew')
# The team list remembered again (the session keeps one list), so the removal below meets the remembered answer.
check(cached.state(f'mailbox={team}')[0] == 200, 'The team list remembered again')
php(f'$db->delete("mailboxuser", ["mailboxid = ?" => {team}, "userid = 7601"]); echo "null";')
status, data, _ = cached.state(f'mailbox={team}')
check(status == 404 and 'state' in data and data['state'] == 'error', f'Membership removed: refused at once, also within 20 seconds: {status} {data}')
php(f'$db->insert("mailboxuser", ["clientid" => 1, "mailboxid" => {team}, "userid" => 7601, "created" => gmdate("Y-m-d H:i:s")]); echo "null";')
check(cached.state(f'mailbox={team}')[0] == 200, 'Member again: answered')

# Headless Chromium with a driven clock: the page's script checks the state, the list itself comes from the server.
(work/'fixture-clock.js').write_text(r'''
window.fixtureClock=1000000;window.fixtureHidden=false;window.fixtureOffline=false;window.fixtureCalls=[];window.fixtureStatus=200;window.fixtureState=null;window.fixtureBody=null;
Date.now=function(){return window.fixtureClock;};
Object.defineProperty(document,'hidden',{configurable:true,get:function(){return window.fixtureHidden;}});
Object.defineProperty(navigator,'onLine',{configurable:true,get:function(){return !window.fixtureOffline;}});
var timers={},timerId=0;
window.setTimeout=function(callback,delay){var key=++timerId;timers[key]={callback:callback,due:fixtureClock+(delay||0)};return key;};
window.clearTimeout=function(key){delete timers[key];};
window.fixtureTick=function(ms){fixtureClock+=ms;Object.keys(timers).forEach(function(key){var timer=timers[key];if(timer&&timer.due<=fixtureClock){delete timers[key];timer.callback();}});};
jQuery.ajaxTransport('+*',function(options){
 if(options.url.indexOf('/mail/index/state')<0)return;
 return {send:function(headers,complete){fixtureCalls.push(options);var state=document.querySelector('[data-mail-state]');
  complete(fixtureStatus,'Fixture',{text:fixtureBody!==null?fixtureBody:JSON.stringify(fixtureStatus===200?{state:fixtureState||state.getAttribute('data-mail-state')}:{ok:false,state:'error'})},'Content-Type: application/json');},abort:function(){}};
});
''')
script = r'''
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');
 const check=(ok,message)=>{if(!ok)throw new Error(message)};let step='start';
 // A run that does not end within the virtual time still names the page it got to.
 setInterval(()=>{if(result.textContent.startsWith('PENDING'))result.textContent='PENDING at '+step;},250);
 const win=()=>frame.contentWindow,doc=()=>frame.contentDocument;
 const load=(action,name)=>new Promise((resolve,reject)=>{step=name;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step)),15000);
  frame.onload=()=>{clearTimeout(timer);const jq=win().jQuery;if(!jq||!win().fixtureTick){reject(new Error('Fixture clock missing at '+step));return;}flush();resolve();};action();});
 // The fixture clock also holds the callbacks without delay (jQuery runs its ready and then callbacks through them): they
 // run when the page has loaded and while a check waits, the delayed ones only by fixtureTick.
 const flush=()=>{for(let i=0;i<20;i++)win().fixtureTick(0);};
 const until=async(test,what)=>{for(let i=0;i<400;i++){if(win().fixtureTick)flush();if(test())return;await new Promise(r=>setTimeout(r,25));}throw new Error('Timeout: '+what);};
 const rows=()=>doc().querySelectorAll('tr[data-mail-row]').length,calls=()=>win().fixtureCalls.length,settled=()=>!doc().querySelector('.dw-mail-main[aria-busy]');
 const act=()=>win().jQuery(doc()).trigger('keydown'),overflow=()=>doc().documentElement.scrollWidth>frame.clientWidth+1;
 const list='/mail/index?actor=7601&tenant=1&locale=de_DE&fixtureclock=1&mailbox=TEAM';
 try {
  await load(()=>frame.src=list,'list');
  const state=doc().querySelector('[data-mail-state]');
  check(state&&/^[0-9a-f]{16}$/.test(state.getAttribute('data-mail-state'))&&state.getAttribute('data-context')==='7601:1'&&state.textContent==='','State on the page, no notice');
  win().fixtureMarker='same document';
  win().fixtureTick(0);check(calls()===0,'No request at once');
  win().fixtureTick(60000);check(calls()===1,'First check after a minute');
  const call=win().fixtureCalls[0];
  check(call.type==='GET'&&call.url.startsWith('/mail/index/state?mailbox=TEAM&')&&call.url.includes('context=7601%3A1')&&call.dewawiBackground===true,'Request of the state: '+call.url);
  const all=rows();check(all>=3,'Team list shown: '+all);
  win().fixtureTick(60000);check(calls()===2&&rows()===all&&settled(),'Unchanged: nothing reloaded');
  // An unused list follows at once, in place.
  doc().querySelector('tr[data-mail-row]').remove();
  win().fixtureState='0123456789abcdef';win().fixtureTick(60000);
  await until(()=>rows()===all&&settled(),'update of the unused list');
  check(win().fixtureMarker==='same document'&&win().location.search.includes('mailbox=TEAM')&&!doc().querySelector('[data-mail-refresh]'),'Updated in place without a notice');
  check(doc().querySelector('[data-mail-state]').getAttribute('data-mail-state')!=='0123456789abcdef','The new list brings its own state');
  win().fixtureState=null;
  // The new list's state applies: an unchanged answer updates nothing.
  doc().querySelector('tr[data-mail-row]').remove();act();win().fixtureTick(60000);
  check(rows()===all-1&&settled(),'The new state applies: no further update');
  win().fixtureState='0123456789abcdef';act();win().fixtureTick(60000);
  await until(()=>rows()===all&&settled(),'second update');
  win().fixtureState=null;
  // A list in use keeps everything and offers the update.
  doc().querySelector('#mail-search').focus();doc().querySelector('tr[data-mail-row]').remove();
  win().fixtureState='fedcba9876543210';act();win().fixtureTick(60000);
  const notice=doc().querySelector('.dw-mail-changed');
  check(rows()===all-1&&doc().activeElement===doc().querySelector('#mail-search')&&notice.querySelector('[data-mail-refresh]')&&notice.textContent.startsWith('Die Liste hat sich inzwischen geändert.'),'Notice while the list is in use');
  check(notice.classList.contains('dw-alert--info')&&notice.getAttribute('role')==='status'&&notice.getBoundingClientRect().right<=frame.clientWidth&&!overflow(),'Notice announced and within the page');
  act();win().fixtureTick(60000);check(notice.querySelectorAll('[data-mail-refresh]').length===1&&rows()===all-1,'One notice, still no update');
  notice.querySelector('[data-mail-refresh]').click();
  await until(()=>rows()===all&&settled()&&!doc().querySelector('[data-mail-refresh]'),'update on request');
  win().fixtureState=null;doc().activeElement.blur();
  // Hidden, idle, offline and expired pages ask nothing; activity asks once at once.
  let count=calls();
  win().fixtureHidden=true;win().jQuery(doc()).trigger('visibilitychange');win().fixtureTick(3600000);check(calls()===count,'Hidden tab kept asking');
  win().fixtureHidden=false;win().jQuery(doc()).trigger('visibilitychange');win().fixtureTick(0);check(calls()===count,'Visible again after an hour without input: nothing asked');
  act();win().fixtureTick(0);check(calls()===count+1,'Input on the page shown again: asked at once');
  win().fixtureHidden=true;win().jQuery(doc()).trigger('visibilitychange');win().fixtureTick(120000);
  win().fixtureHidden=false;win().jQuery(doc()).trigger('visibilitychange');win().fixtureTick(0);check(calls()===count+2,'Visible again after two minutes: asked at once');
  count=calls()-1;
  win().fixtureTick(300001);win().fixtureTick(3600000);check(calls()===count+1,'Idle page kept asking');
  act();win().fixtureTick(0);check(calls()===count+2,'Activity: asked once at once');
  win().fixtureOffline=true;win().jQuery(win()).trigger('offline');act();win().fixtureTick(120000);check(calls()===count+2,'Offline page kept asking');
  win().fixtureOffline=false;win().jQuery(win()).trigger('online');win().fixtureTick(0);check(calls()===count+3,'Online again: asked');
  win().Dewawi.sessionExpired=true;act();win().fixtureTick(60000);check(calls()===count+3,'Expired session kept asking');
  win().Dewawi.sessionExpired=false;act();win().fixtureTick(0);check(calls()===count+4,'Session back: asked');
  // Failures of the server: asked ever later, never in a tight loop.
  win().fixtureStatus=503;act();win().fixtureTick(60000);check(calls()===count+5,'Asked during maintenance');
  act();win().fixtureTick(60000);check(calls()===count+5,'Maintenance: no second request after a minute');
  act();win().fixtureTick(60000);check(calls()===count+6,'Maintenance: asked after two minutes');
  act();win().fixtureTick(120000);check(calls()===count+6,'Maintenance: waits longer again');
  win().fixtureStatus=200;act();win().fixtureTick(120000);check(calls()===count+7,'Asked after four minutes');
  act();win().fixtureTick(60000);check(calls()===count+8,'Back to every minute');
  // A list that changes while nobody uses it, scrolled down on a long page: it follows for five minutes and then stops;
  // neither the scrolling a list shown anew causes nor a page back online or focused counts as use.
  await load(()=>frame.src=list,'unattended');
  doc().body.style.minHeight='4000px';win().scrollTo(0,600);
  win().fixtureState='fedcba9876543210';
  for(let i=1;i<=4;i++){
   win().fixtureTick(60000);check(calls()===i,'Unattended: asked in minute '+i+': '+calls());
   await until(()=>settled()&&!doc().querySelector('[data-mail-refresh]'),'unattended update '+i);
   win().scrollTo(0,600+i);win().jQuery(doc()).trigger('scroll');win().jQuery(win()).trigger('focus');
  }
  win().fixtureTick(60000);check(calls()===4,'Unattended: nothing asked after five minutes');
  win().jQuery(win()).trigger('online');win().jQuery(win()).trigger('pageshow');win().fixtureTick(0);win().fixtureTick(3600000);
  check(calls()===4&&!overflow(),'Online, shown or scrolled without input: still nothing asked');
  win().jQuery(doc()).trigger('wheel');win().fixtureTick(0);check(calls()===5,'Turning the wheel is use: asked at once');
  win().fixtureState=null;await until(()=>settled(),'last unattended update');
  // Refusals and unknown answers end the update for this page.
  for(const [status,body] of [[401,null],[403,null],[404,null],[200,'kein JSON'],[200,'{"state":"<img src=x>"}']]){
   await load(()=>frame.src=list,'refusal '+status);
   win().fixtureStatus=status;win().fixtureBody=body;win().fixtureTick(60000);check(calls()===1,'Asked before the refusal '+status);
   win().fixtureStatus=200;win().fixtureBody=null;win().fixtureState='0123456789abcdef';
   for(let i=0;i<3;i++){act();win().fixtureTick(60000);}
   check(calls()===1&&!doc().querySelector('[data-mail-refresh]')&&!win().Dewawi.sessionExpired,'Stopped after '+status+' '+body);
  }
  // The way back from a message: the list asks again.
  await load(()=>frame.src=list,'way back');
  await load(()=>doc().querySelector('tr[data-mail-row] .dw-mail-list__subject > a').click(),'message');
  check(!doc().querySelector('[data-mail-state]')&&!overflow(),'A message page has no update of a list');
  await load(()=>win().history.back(),'back');
  win().jQuery(win()).trigger('pageshow');win().fixtureTick(60000);
  check(doc().querySelector('[data-mail-state]')&&calls()>=1&&!overflow(),'Back on the list: asked again');
  result.textContent='PASS: update of an unused list, notice in use, hidden/idle/offline/expired pages, backoff, unattended list, refusals, way back';
 } catch (error) { result.textContent='FAIL after '+step+': '+error.message; }
})();
'''.replace('TEAM', str(team))
seen = lambda: set(php('echo json_encode(array_map("intval", $db->fetchCol("SELECT mailmessageid FROM mailmessageuser WHERE userid = 7601 AND seen = 1")));'))
read = seen()
for width in [1280, 390]:
    (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:900px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>' % (width, script))
    browser = subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server', '--virtual-time-budget=60000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-state-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=180)
    match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
    check(match and match.group(1).startswith('PASS:'), f'Browser {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
    print(f'{width}px: {match.group(1)}')
(work/'fixture-clock.js').unlink()
# The update never read a message: only the one opened on the way back is read.
opened = seen() - read
check(len(opened) == 1, 'Updating the list changed no read state, only the message opened twice is read: ' + str(opened))
# The AI access served the state only: no provider was called, nothing left the fixture, no check was queued.
check((calls(), leaks(), spent()) == (before_ai[0], before_ai[1], [before_ai[2][0], before_ai[2][1] + 2]), f'No AI call, no leak, only the two inserted results: {before_ai} {(calls(), leaks(), spent())}')
print(f'PASS: {checks} list state HTTP, rights, cache and browser checks')
