"""Inbox search, filters, read state and status banners over loopback HTTP with the real ACL and CSRF plugins, then headless Chromium at 1280/390 px."""
from pathlib import Path
import http.cookiejar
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


# Users 41 (member of both mailboxes) and 42 (first mailbox only); the second mailbox has a sign-in problem. User 8 is an
# active user of the tenant without any mailbox (also created by mailbox.php, so it is added only when missing).
seed = php(r'''
$now = date('Y-m-d H:i:s');
foreach ([41, 42] as $user) $db->insert('user', ['id' => $user, 'name' => 'Inbox ' . $user, 'password' => 'fixture', 'clientid' => 1, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$db->query("INSERT IGNORE INTO user (id, name, password, clientid, admin, activated, deleted) VALUES (8, 'Outsider', 'fixture', 1, 0, 1, 0)");
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Vertrieb Inbox', 'address' => 'vertrieb-flow@mail.test', 'created' => $now]);
$sales = (int)$db->lastInsertId();
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Service Inbox', 'address' => 'service-flow@mail.test', 'created' => $now, 'imaphost' => 'mail.test', 'imapport' => 993, 'imapsecurity' => 'tls',
	'imapuser' => 'service-flow@mail.test', 'syncenabled' => 1, 'syncblocked' => 1, 'syncstatus' => 'auth', 'failures' => 1]);
$service = (int)$db->lastInsertId();
foreach ([[$sales, 41], [$sales, 42], [$service, 41]] as [$box, $user]) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => $user, 'created' => $now]);
$ids = [];
foreach ([['Angebot Kompressor', 0, 2, null, '2026-12-10 09:00:00', $sales], ['Lieferschein 4711', 1, 0, null, '2026-12-09 09:00:00', $sales], ['Alte Anfrage', 0, 0, $now, '2026-12-08 09:00:00', $sales],
	['Störung Wartung', 0, 0, null, '2026-12-07 09:00:00', $service]] as $n => [$subject, $seen, $attachments, $removed, $received, $box]) {
	$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => $box, 'sourcekey' => hash('sha256', 'flow' . $n), 'source' => 'import', 'subject' => $subject, 'fromname' => 'Kunde ' . $n,
		'fromaddress' => 'kunde' . $n . '@kunde.test', 'bodytext' => 'Inhalt ' . $subject, 'searchtext' => 'Inhalt ' . $subject, 'receivedutc' => $received, 'attachmentcount' => $attachments,
		'seenatimport' => $seen, 'serverremoved' => $removed, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/flow/' . $n, 'rawsize' => 1, 'rawsha256' => str_repeat('c', 64), 'created' => $now]);
	$ids[] = (int)$db->lastInsertId();
}
$db->query('DELETE FROM mailworker');
echo json_encode(['sales' => $sales, 'service' => $service, 'ids' => $ids]);
''')
offer, delivery, old, fault = seed['ids']
sales, service = seed['sales'], seed['service']
# Message links carry the list context (folder, search, filters, page) as query parameters.
linked = lambda body, message: re.search(rf'/mail/index/message/id/{message}["?]', body) is not None


def seen(user, message):
    return php(f'$seen = $db->fetchOne("SELECT seen FROM mailmessageuser WHERE userid = {int(user)} AND mailmessageid = {int(message)}"); echo json_encode($seen === false ? null : $seen);')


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

    def post(self, path, fields, token=True, headers=None):
        if token:
            fields = dict(fields, _csrf=self.token)
        return self.open(path, urllib.parse.urlencode(fields).encode(), dict({'Content-Type': 'application/x-www-form-urlencoded'}, **(headers or {})))


reader = Session(41)
colleague = Session(42)
outsider = Session(8)
nobody = Session(9)  # no user row, so no mail context at all

# List, counters and status banners.
status, body, headers = reader.get('/mail/index')
check(status == 200 and 'private, no-store' in headers.get('Cache-Control', ''), 'Inbox list')
check(re.search(r'Vertrieb Inbox <.*?Posteingang <span class="dw-mail-count" aria-label="1 ungelesen">1</span>', body, re.S) and re.search(r'Service Inbox <.*?Posteingang <span class="dw-mail-count"[^>]*>1</span>', body, re.S), 'Unread counters per mailbox')
check('Alle Posteingänge <span class="dw-mail-count" aria-label="2 ungelesen">2</span>' in body, 'Unread total')
check('Service Inbox:</strong> Anmeldung abgelehnt' in body and f'/mail/mailbox/view/id/{service}' in body, 'Sign-in problem banner with link to the mailbox')
check('der automatische Abruf ist derzeit nicht aktiv' in body, 'Worker banner while retrieval is not running')
check('mail-sync.php' not in body, 'No server command for ordinary users')
check('Postfächer verwalten' in body, 'Link to mailbox management')
check(body.count('class="is-unread"') == 2 and not linked(body, old) and 'Nachrichten: 3' in body, 'Unread rows; server-removed hidden by default')
status, body, _ = colleague.get('/mail/index')
check('Service Inbox' not in body and 'Anmeldung abgelehnt' not in body and 'dw-alert--warning' not in body, 'Banners only for own mailboxes')

# Search and filters keep their state in the URL; input is escaped.
status, body, _ = reader.get('/mail/index?q=' + urllib.parse.quote('Kompressor'))
check(status == 200 and linked(body, offer) and not linked(body, delivery) and 'Treffer: 1' in body and 'value="Kompressor"' in body, 'Search result and preserved query')
status, body, _ = reader.get('/mail/index?q=' + urllib.parse.quote('"><script>alert(1)</script>'))
check(status == 200 and '<script>alert(1)</script>' not in body and '&quot;&gt;&lt;script&gt;' in body and 'Keine passenden Nachrichten' in body, 'Search input escaped; empty result explained')
status, body, _ = reader.get(f'/mail/index?mailbox={sales}&unread=1')
check(linked(body, offer) and not linked(body, delivery) and 'name="unread" value="1" checked' in body, 'Unread filter')
status, body, _ = reader.get(f'/mail/index?mailbox={sales}&attachments=1&from=2026-12-01&to=2026-12-31')
check(linked(body, offer) and not linked(body, delivery) and '<details class="dw-mail-filter__more" open>' in body, 'Attachment and date filters open the advanced filters')
status, body, _ = reader.get(f'/mail/index?mailbox={sales}&removed=1')
check(linked(body, old) and 'Auf dem Server gelöscht' in body, 'Server-removed messages on request')
check(reader.get(f'/mail/index?mailbox={service}&q=x')[0] == 200 and colleague.get(f'/mail/index?mailbox={service}')[0] == 404, 'Mailbox filter only for members')
check(reader.get('/mail/index?from=garbage&to=2026-99-99&q[]=x')[0] == 200, 'Invalid filter values ignored')

# Reading stores nothing; read state changes only through POST with the session token.
status, body, _ = reader.get(f'/mail/index/message/id/{offer}')
check(status == 200 and 'data-mail-autoread' in body and 'Als gelesen markieren' in body and re.search(r'data-mail-unread hidden', body), 'Unread message offers the read form')
check(seen(41, offer) is None and reader.get('/mail/index').__getitem__(1).count('class="is-unread"') == 2, 'Opening a message changes nothing')
for path in [f'/mail/index/read/id/{offer}', f'/mail/index/unread/id/{offer}', '/mail/index/readall']:
    check(reader.get(path)[0] == 405, 'GET cannot change read state: ' + path)
check(reader.post('/mail/index/read', {'id': offer}, token=False)[0] == 403 and seen(41, offer) is None, 'POST without token rejected')
status, body, headers = reader.post('/mail/index/read', {'id': offer})
check(status == 302 and headers['Location'].endswith(f'/mail/index/message/id/{offer}') and seen(41, offer) == '1', 'No-script read form')
check(seen(42, offer) is None and 'class="is-unread"' in colleague.get('/mail/index')[1], 'Read state is personal')
status, body, headers = reader.post('/mail/index/unread', {'id': offer})
check(status == 302 and f'mailbox={sales}' in headers['Location'] and 'notice=unread' in headers['Location'] and seen(41, offer) == '0', 'Mark unread returns to the mailbox')
status, body, headers = reader.post('/mail/index/read', {'id': offer}, token=False, headers={'X-DEWAWI-CSRF': reader.token, 'X-Requested-With': 'XMLHttpRequest'})
check(status == 200 and json.loads(body)['seen'] is True and isinstance(json.loads(body)['unread'], dict) and seen(41, offer) == '1', 'Background read request, with the unread numbers per folder')
check(colleague.post('/mail/index/read', {'id': fault})[0] == 404 and outsider.post('/mail/index/read', {'id': offer})[0] == 404 and seen(42, fault) is None and seen(8, offer) is None, 'Foreign messages cannot be marked')
check(reader.post('/mail/index/read', {'id': 'abc'})[0] == 404, 'Invalid id')
present, missing = nobody.post('/mail/index/read', {'id': offer}), nobody.post('/mail/index/read', {'id': 999999})
check(present[0] == missing[0] == 403 and 'keinen Zugriff auf den Posteingang' in present[1] and present[1] == missing[1] and seen(9, offer) is None
      and php('echo json_encode((int)$db->fetchOne("SELECT COUNT(*) FROM mailmessageuser WHERE userid = 9"));') == 0, 'Without mail context the same refusal for an existing and a missing message')
status, body, headers = reader.post('/mail/index/readall', {'q': 'Störung', 'mailbox': service})
check(status == 302 and 'q=St%C3%B6rung' in headers['Location'] and 'notice=readall' in headers['Location'] and seen(41, fault) == '1', 'Mark search results read keeps the list state')
check(reader.post('/mail/index/unread', {'id': fault})[0] == 302, 'Reset for the browser check')
status, body, _ = Session(41, locale='en_US').get('/mail/index')
check('Unread only' in body and 'More filters' in body and 'Service Inbox:</strong> Login rejected' in body and 'automatic retrieval is currently not active' in body, 'English inbox')

# Personal IMAP mailbox of user 43, who is also a member of the shared sales mailbox: own read state changes are registered
# for the mail server, shared ones never; pending and refused changes are shown where relevant.
own = php(r"""
$now = date('Y-m-d H:i:s');
$db->insert('user', ['id' => 43, 'name' => 'Inbox 43', 'password' => 'fixture', 'clientid' => 1, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Mein Postfach 43', 'address' => 'own43-flow@mail.test', 'created' => $now, 'type' => 'personal', 'owneruserid' => 43, 'imaphost' => 'mail.test', 'imapport' => 993,
	'imapsecurity' => 'tls', 'imapuser' => 'own43-flow@mail.test', 'credentialsource' => 'imap', 'syncenabled' => 1, 'syncstatus' => 'ok', 'lastsuccess' => gmdate('Y-m-d H:i:s')]);
$box = (int)$db->lastInsertId();
foreach ([$box, %d] as $member) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $member, 'userid' => 43, 'created' => $now]);
$ids = [];
foreach (['Eigene Anfrage', 'Eigene Rechnung', 'Eigene Notiz'] as $n => $subject) {
	$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => $box, 'sourcekey' => hash('sha256', 'own' . $n), 'source' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 5, 'uid' => $n + 1, 'subject' => $subject,
		'fromaddress' => 'partner@kunde.test', 'bodytext' => 'Inhalt', 'searchtext' => 'Inhalt', 'receivedutc' => '2026-12-11 0' . $n . ':00:00', 'seenatimport' => 0, 'parsestatus' => 'complete',
		'rawpath' => 'files/mail/flow/own' . $n, 'rawsize' => 1, 'rawsha256' => str_repeat('d', 64), 'created' => $now]);
	$ids[] = (int)$db->lastInsertId();
}
echo json_encode(['box' => $box, 'ids' => $ids]);
""" % sales)
own_box = own['box']
first, second, third = own['ids']


def state(user, message):
    return php(f'echo json_encode($db->fetchRow("SELECT seen, serverstate FROM mailmessageuser WHERE userid = {int(user)} AND mailmessageid = {int(message)}") ?: null);')


owner = Session(43)
check(owner.post('/mail/index/read', {'id': first})[0] == 302 and state(43, first) == {'seen': '1', 'serverstate': 'pending'}, 'Personal mailbox: read state registered for the mail server')
check('Der Lesestatus wird beim nächsten Abruf auf dem Mailserver übernommen.' in owner.get(f'/mail/index/message/id/{first}')[1], 'Pending server change noted on the message')
check(owner.post('/mail/index/unread', {'id': offer})[0] == 302 and state(43, offer) == {'seen': '0', 'serverstate': None}, 'Shared mailbox: read state of this member only')
check(colleague.post('/mail/index/read', {'id': second})[0] == 404 and reader.post('/mail/index/unread', {'id': second})[0] == 404 and outsider.post('/mail/index/read', {'id': second})[0] == 404
      and state(42, second) is None and state(41, second) is None and state(8, second) is None, 'Foreign personal messages cannot be marked')
check(owner.get(f'/mail/index/read/id/{second}')[0] == 405 and owner.post('/mail/index/read', {'id': second}, token=False)[0] == 403 and state(43, second) is None, 'Personal read state only by POST with token')
status, body, headers = owner.post('/mail/index/readall', {})
check(status == 302 and state(43, second)['serverstate'] == 'pending' and state(43, third)['serverstate'] == 'pending' and state(43, offer) == {'seen': '1', 'serverstate': None} and state(41, offer)['seen'] == '1',
      'Mark all in the combined list: per mailbox its own rule')
php(f'$db->update("mailmessageuser", ["serverstate" => "rejected"], ["userid = ?" => 43, "mailmessageid = ?" => {first}]); echo "null";')
status, body, _ = owner.get('/mail/index')
check(status == 200 and 'Mein Postfach 43: Der Mailserver hat den Lesestatus nicht übernommen (Nachrichten: 1).' in body and body.count('Lesestatus nicht übernommen') == 1, 'Refused read state shown once for the mailbox')
check('Der Mailserver hat den Lesestatus dieser Nachricht nicht übernommen.' in owner.get(f'/mail/index/message/id/{first}')[1], 'Refusal explained on the message')
check('Mit dem Mailserver abgeglichen · 2 noch zu übertragen, 1 vom Server abgelehnt' in owner.get(f'/mail/mailbox/view/id/{own_box}')[1], 'Mailbox details: rule and open changes')
check('Mein Postfach 43' not in reader.get('/mail/index')[1] and 'Lesestatus nicht übernommen' not in reader.get('/mail/index')[1], 'Refusals only for their owner')
english = Session(43, locale='en_US')
check('Mein Postfach 43: the mail server did not accept the read state (messages: 1).' in english.get('/mail/index')[1] and 'did not accept the read state of this message' in english.get(f'/mail/index/message/id/{first}')[1]
      and 'Kept in step with the mail server · 2 still to be written, 1 refused by the server' in english.get(f'/mail/mailbox/view/id/{own_box}')[1], 'English read state notes')

# Start view: the list without parameters opens the inbox shown last in this session, else the own personal mailbox, else
# all inboxes; a remembered mailbox counts only while the user is still its member, and nothing passes to another user.
class Fresh(Session):
    def __init__(self, actor):
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.signin(actor)

    def signin(self, actor):
        # The mailbox page sets the test user without showing a list.
        check(self.get(f'/mail/mailbox?actor={actor}&tenant=1&locale=de_DE')[0] == 200, 'Sign-in page')


def place(body):
    found = re.search(r'<form class="dw-mail-filter"[^>]*>\s*(?:<input type="hidden" name="(mailbox|folder)" value="([0-9]+)">)?', body)
    return found.groups() if found else 'no list'


starter = Fresh(43)
status, body, _ = starter.get('/mail/index')
check(status == 200 and place(body) == ('mailbox', str(own_box)) and 'aria-current="page"' in body, 'Start view: the own personal mailbox')
status, body, _ = starter.get('/mail/index?all=1')
check(status == 200 and place(body) == (None, None) and re.search(r'dw-mail-nav__all is-active" href="[^"]*/mail(?:/index)?\?all=1"', body), 'All inboxes through their own link')
check(place(starter.get('/mail/index')[1]) == (None, None), 'The start view remembers all inboxes')
check(place(starter.get(f'/mail/index?mailbox={sales}&q=Angebot')[1]) == ('mailbox', str(sales)) and place(starter.get('/mail/index')[1]) == ('mailbox', str(sales)), 'The start view remembers a shared mailbox')
check(starter.get(f'/mail/index?mailbox={service}')[0] == 404 and place(starter.get('/mail/index')[1]) == ('mailbox', str(sales)), 'A refused place changes nothing')
php(f'$db->delete("mailboxuser", ["mailboxid = ?" => {sales}, "userid = ?" => 43]); echo "null";')
check(place(starter.get('/mail/index')[1]) == ('mailbox', str(own_box)), 'A withdrawn membership falls back to the personal mailbox')
php(f'$db->insert("mailboxuser", ["clientid" => 1, "mailboxid" => {sales}, "userid" => 43, "created" => date("Y-m-d H:i:s")]); echo "null";')
check(place(starter.get(f'/mail/index?mailbox={own_box}')[1]) == ('mailbox', str(own_box)), 'Own mailbox again')
starter.signin(42)
status, body = starter.get('/mail/index')[:2]
check(status == 200 and place(body) == (None, None) and 'Mein Postfach 43' not in body, 'Another user in the same browser: no place of the previous user, no personal mailbox: all inboxes')

# Headless Chromium: automatic read marking through the page script, layouts without horizontal overflow, screenshots.
script = r'''
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 let step='start';const load=(action,name)=>new Promise((resolve,reject)=>{step=name||step;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step)),15000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,300)};action()});
 const doc=()=>frame.contentDocument;const overflow=()=>doc().documentElement.scrollWidth>frame.clientWidth+1;
 const wait=async(test,ms)=>{for(let i=0;i<ms/100;i++){if(test())return true;await new Promise(r=>setTimeout(r,100))}return false};
 try {
  await load(()=>frame.src='/mail/index?actor=41&tenant=1&locale=de_DE','list');
  check(!overflow(),'List layout');
  check(!doc().querySelector('details.dw-mail-filter__more').open,'Advanced filters collapsed');
  const unread=doc().querySelectorAll('tr.is-unread').length;check(unread===1,'One unread in the list: '+unread);
  // Quick filter: the list follows the search without loading the page; the newest request wins; reset from the empty list.
  const rows=doc().querySelectorAll('tbody tr[data-mail-row]').length;frame.contentWindow.kept=1;
  const quick=doc().querySelector('#mail-search');quick.focus();quick.value='Störung';quick.dispatchEvent(new Event('input',{bubbles:true}));
  check(await wait(()=>doc().querySelectorAll('tbody tr[data-mail-row]').length===1&&frame.contentWindow.location.search.includes('q=St%C3%B6rung')&&doc().querySelector('[data-mail-filter-status]').textContent.includes('Treffer: 1'),8000),'Quick filter shows the match');
  check(frame.contentWindow.kept===1&&doc().querySelector('#mail-search')===quick&&doc().activeElement===quick&&!doc().querySelector('.dw-mail-main.is-loading')&&doc().querySelector('.dw-mail-filter [data-mail-filter-reset]'),'Quick filter keeps the page, the form and its focus');
  const form=doc().querySelector('form.dw-mail-filter');quick.value='Lieferung';form.requestSubmit();quick.value='keinetrefferxyz';form.requestSubmit();
  check(await wait(()=>doc().querySelector('[data-mail-empty] [data-mail-filter-reset]')&&frame.contentWindow.location.search.includes('q=keinetrefferxyz'),8000),'Newest request wins; the empty list offers the reset');
  check(!overflow()&&frame.contentWindow.kept===1,'Empty list layout');
  doc().querySelector('[data-mail-empty] [data-mail-filter-reset]').click();
  check(await wait(()=>doc().querySelectorAll('tbody tr[data-mail-row]').length===rows&&doc().querySelector('#mail-search').value===''&&!frame.contentWindow.location.search.includes('q='),8000),'Reset shows the whole list');
  check(frame.contentWindow.kept===1&&doc().activeElement===doc().querySelector('#mail-search')&&!doc().querySelector('.dw-mail-filter [data-mail-filter-reset]'),'Reset without reload, focus in the search');
  // A sender typed under "Weitere Filter": the list follows while typing and names the filter as a chip; one click on it removes it.
  doc().querySelector('details.dw-mail-filter__more').open=true;
  const sender=doc().querySelector('form.dw-mail-filter [name=sender]');sender.focus();sender.value='kunde1@';sender.dispatchEvent(new Event('input',{bubbles:true}));
  check(await wait(()=>frame.contentWindow.location.search.includes('sender=kunde1%40')&&doc().querySelector('[data-mail-chip=sender]')&&doc().querySelectorAll('tbody tr[data-mail-row]').length===1,8000),'Sender filter while typing, named as a chip: '+JSON.stringify([frame.contentWindow.location.search,!!doc().querySelector('[data-mail-chip=sender]'),doc().querySelectorAll('tbody tr[data-mail-row]').length,sender.value,!!doc().querySelector('form.dw-mail-filter [name=sender]')]));
  const chip=doc().querySelector('[data-mail-chip=sender]');
  check(!overflow()&&chip.getBoundingClientRect().height>=(frame.clientWidth<768?44:30)&&chip.getBoundingClientRect().right<=frame.clientWidth&&chip.getAttribute('aria-label')==='Filter entfernen: Absender: kunde1@'
    &&doc().activeElement===sender&&frame.contentWindow.kept===1,'The chip at full height without overflow; typing keeps the page and the focus');
  chip.click();
  check(await wait(()=>!frame.contentWindow.location.search.includes('sender=')&&!doc().querySelector('[data-mail-chips]')&&doc().querySelectorAll('tbody tr[data-mail-row]').length===rows,8000)&&frame.contentWindow.kept===1,'One click on the chip removes the filter, without reload');
  const search=doc().querySelector('#mail-search');search.value='Störung';
  await load(()=>doc().querySelector('form.dw-mail-filter').submit(),'search');
  check(frame.contentWindow.location.search.includes('q=St%C3%B6rung')&&doc().querySelectorAll('tbody tr[data-mail-row]').length===1&&!overflow(),'Search through the form');
  await load(()=>doc().querySelector('tbody tr[data-mail-row] a').click(),'message');
  check(await wait(()=>doc().querySelector('form[data-mail-autoread]').hidden&&!doc().querySelector('form[data-mail-unread]').hidden,8000),'Opened message is marked read in the background');
  check(!overflow(),'Message layout');
  await load(()=>frame.src='/mail/index','back');
  check(doc().querySelectorAll('tr.is-unread').length===0,'List reflects the read state');
  await load(()=>doc().querySelector('tbody tr[data-mail-row] a').click(),'message again');
  await load(()=>doc().querySelector('form[data-mail-unread] button').click(),'unread');
  check(doc().querySelectorAll('tr.is-unread').length===1&&doc().querySelector('.dw-alert--success'),'Mark unread from the message');
  result.textContent='PASS: list, quick filter, sender filter with its chip, search form, automatic read marking, unread and layouts';
 } catch (error) { result.textContent='FAIL: '+error.message; }
})();
'''
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
for width in [1280, 390]:
    php(f'$db->query("DELETE FROM mailmessageuser WHERE userid = 41"); $db->update("mailmessage", ["seenatimport" => 1], ["id IN (?)" => [{offer}, {delivery}]]); echo "null";')
    (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:900px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>' % (width, script))
    browser = subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server', '--virtual-time-budget=60000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-inbox-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=120)
    match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
    check(match and match.group(1).startswith('PASS:'), f'Browser {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
    print(f'{width}px: {match.group(1)}')
    php(f'$db->update("mailmessage", ["seenatimport" => 0], ["id = ?" => {offer}]); $db->query("DELETE FROM mailmessageuser WHERE userid = 41"); echo "null";')
    for name, path in [('inbox', '/mail/index?actor=41&tenant=1&locale=de_DE'), ('inbox-filter', f'/mail/index?actor=41&tenant=1&locale=de_DE&mailbox={sales}&removed=1&from=2026-12-01&sender=kunde'),
                       ('message', f'/mail/index/message/id/{offer}?actor=41&tenant=1&locale=de_DE'), ('inbox-en', '/mail/index?actor=41&tenant=1&locale=en_US'),
                       ('inbox-refused', '/mail/index?actor=43&tenant=1&locale=de_DE'), ('message-refused', f'/mail/index/message/id/{first}?actor=43&tenant=1&locale=de_DE'),
                       ('message-pending', f'/mail/index/message/id/{second}?actor=43&tenant=1&locale=en_US')]:
        subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server', '--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{1000 if width > 500 else 1600}', '--screenshot='+str(shots/f'{name}-{width}.png'), '--user-data-dir='+str(work/f'chromium-inbox-shot-{width}'), address+path], capture_output=True, timeout=60)
        check((shots/f'{name}-{width}.png').stat().st_size > 5000, 'Screenshot ' + name)
notes = r'''
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');
 const load=src=>new Promise((resolve,reject)=>{const timer=setTimeout(()=>reject(new Error('Page load timeout '+src)),15000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,300)};frame.src=src});
 const doc=()=>frame.contentDocument;const overflow=()=>doc().documentElement.scrollWidth>frame.clientWidth+1;
 try {
  await load('/mail/index?actor=43&tenant=1&locale=de_DE');
  if(overflow()||[...doc().querySelectorAll('.dw-alert--warning')].filter(e=>e.textContent.includes('Lesestatus nicht übernommen')).length!==1)throw new Error('List with refusal banner');
  await load('/mail/index/message/id/%d');
  if(overflow()||!doc().querySelector('.dw-alert--warning[role=status]'))throw new Error('Message with refusal');
  await load('/mail/index/message/id/%d');
  if(overflow()||!doc().querySelector('p.dw-mail-muted[role=status]'))throw new Error('Message with pending note');
  result.textContent='PASS: read state notes without overflow';
 } catch (error) { result.textContent='FAIL: '+error.message; }
})();
''' % (first, second)
for width in [1280, 390]:
    (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:900px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>' % (width, notes))
    browser = subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server', '--virtual-time-budget=30000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-notes-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=120)
    match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
    check(match and match.group(1).startswith('PASS:'), f'Browser notes {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
    print(f'{width}px: {match.group(1)}')
export = os.environ.get('DEWAWI_MAIL_SCREENSHOTS')
if export:
    shutil.copytree(shots, export, dirs_exist_ok=True)
print(f'PASS: {checks} inbox HTTP, CSRF, read state and browser checks')
