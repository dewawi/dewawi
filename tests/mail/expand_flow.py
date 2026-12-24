"""A message unfolded in its list over loopback HTTP with the real ACL and CSRF plugins: text, people, files, the latest of
its conversation (only the user's mailboxes), refusals, the GET that changes nothing and the read POST with the unread
numbers; then headless Chromium at 1280/390 px (unfold and fold, keyboard, read state and counter, failure, no silent update
of a list with an unfolded message) and screenshots."""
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


# 7701 works in the team mailbox with 7702; 7705 alone is a member of a further shared mailbox, which holds the latest reply of
# the conversation; 7704 works in tenant 2.
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
foreach ([7701 => 1, 7702 => 1, 7704 => 2, 7705 => 1] as $user => $client) $db->insert('user', ['id' => $user, 'name' => 'Expand flow ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$box = static function (array $values) use ($db, $now): int {
	$db->insert('mailbox', $values + ['clientid' => 1, 'type' => 'shared', 'created' => $now, 'imaphost' => 'mail.test', 'imapport' => 993, 'imapsecurity' => 'tls', 'credentialsource' => 'imap', 'syncenabled' => 1,
		'syncstatus' => 'ok', 'lastsuccess' => $now, 'foldersync' => $now]);
	$id = (int)$db->lastInsertId();
	$db->insert('mailfolder', ['clientid' => $values['clientid'] ?? 1, 'mailboxid' => $id, 'name' => 'INBOX', 'role' => 'inbox', 'pathdelimiter' => '/', 'uidvalidity' => 7, 'uidnext' => 10, 'servercount' => 1,
		'pendingcount' => 0, 'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
	return $id;
};
$team = $box(['name' => 'Aufklapp Team', 'address' => 'expandteam@mail.test', 'imapuser' => 'expandteam@mail.test']);
$other = $box(['name' => 'Aufklapp Fremd', 'address' => 'expandother@mail.test', 'imapuser' => 'expandother@mail.test']);
$tenant = $box(['clientid' => 2, 'name' => 'Aufklapp Mandant', 'address' => 'expandtenant@mail.test', 'imapuser' => 'expandtenant@mail.test']);
foreach ([[$team, 7701, 1], [$team, 7702, 1], [$other, 7705, 1], [$tenant, 7704, 2]] as [$mailbox, $user, $client]) $db->insert('mailboxuser', ['clientid' => $client, 'mailboxid' => $mailbox, 'userid' => $user, 'canwork' => 1, 'created' => $now]);
$ids = [];
$message = static function (int $mailbox, string $key, array $values, int $hoursAgo, int $client = 1) use ($db, $now, &$ids): int {
	static $uid = 0;
	$uid++;
	$db->insert('mailmessage', $values + ['clientid' => $client, 'mailboxid' => $mailbox, 'sourcekey' => hash('sha256', 'expandflow' . $uid), 'source' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => $uid,
		'fromname' => 'Kunde ' . $uid, 'fromaddress' => 'kunde' . $uid . '@kunde.test', 'searchtext' => $key, 'receivedutc' => gmdate('Y-m-d H:i:s', time() - 3600 * $hoursAgo), 'seenatimport' => 0, 'parsestatus' => 'complete',
		'rawpath' => 'files/mail/expandflow/' . $uid, 'rawsize' => 1, 'rawsha256' => str_repeat('e', 64), 'created' => $now]);
	return $ids[$key] = (int)$db->lastInsertId();
};
$message($team, 'first', ['subject' => 'Anfrage Kühlzelle', 'bodytext' => "Erste Anfrage zur Kühlzelle.\nBitte um Angebot.", 'messageid' => 'a@expand.test', 'seenatimport' => 1], 5);
$message($team, 'second', ['subject' => 'Re: Anfrage Kühlzelle', 'bodytext' => "Unser Angebot folgt morgen.\nGruß", 'messageid' => 'b@expand.test', 'inreplyto' => 'a@expand.test', 'fromaddress' => 'expandteam@mail.test', 'seenatimport' => 1], 4);
$message($team, 'third', ['subject' => 'Re: Re: Anfrage Kühlzelle', 'bodytext' => "Danke, wir warten auf das Angebot.", 'messageid' => 'c@expand.test', 'inreplyto' => 'b@expand.test', 'seenatimport' => 1], 3);
$message($team, 'current', ['subject' => 'Re: Angebot <img src=x onerror=alert(1)>', 'bodytext' => "Guten Tag,\nwann kommt das Angebot? <img src=x onerror=alert(2)>\nZeile drei\n\nViele Grüße", 'messageid' => 'd@expand.test',
	'inreplyto' => 'c@expand.test', 'threadreferences' => 'a@expand.test b@expand.test c@expand.test', 'recipients' => json_encode([['name' => 'Team', 'address' => 'expandteam@mail.test']]), 'cc' => json_encode([['name' => '', 'address' => 'chef@kunde.test']]), 'filecount' => 1], 1);
$message($other, 'foreign', ['subject' => 'Re: Angebot intern', 'bodytext' => 'Interne Antwort aus einem fremden Postfach', 'messageid' => 'e@expand.test', 'inreplyto' => 'd@expand.test'], 0);
$message($team, 'html', ['subject' => 'Newsletter Kälte', 'bodytext' => '', 'bodyhtml' => '<p>Hallo <b>Welt</b> &amp; Kälte</p><script>alert(3)</script><p>Zweiter Absatz</p>'], 2);
$message($team, 'long', ['subject' => 'Langer Bericht', 'bodytext' => str_repeat("Messwert 12,5 °C in Halle 3.\n", 900) . 'ENDE-DES-BERICHTS', 'parseissues' => 'attachment_unverified', 'filecount' => 1], 6);
$message($tenant, 'tenant', ['subject' => 'Mandant Nachricht', 'bodytext' => 'Mandant'], 1, 2);
$db->insert('mailattachment', ['clientid' => 1, 'mailmessageid' => $ids['current'], 'ordering' => 1, 'filename' => 'Aufmaß <Halle>.pdf', 'contenttype' => 'application/pdf', 'disposition' => 'attachment', 'size' => 2048, 'sha256' => str_repeat('a', 64)]);
$attachment = (int)$db->lastInsertId();
// The original of this message is not stored, so its attachment cannot be proven identical to the sent file.
$db->insert('mailattachment', ['clientid' => 1, 'mailmessageid' => $ids['long'], 'ordering' => 1, 'filename' => 'Messprotokoll.csv', 'contenttype' => 'text/csv', 'disposition' => 'attachment', 'size' => 512, 'sha256' => str_repeat('b', 64)]);
$unverified = (int)$db->lastInsertId();
echo json_encode(['team' => $team, 'other' => $other, 'tenant' => $tenant, 'ids' => $ids, 'attachment' => $attachment, 'unverified' => $unverified]);
''')
team, other, tenant, ids, attachment = seed['team'], seed['other'], seed['tenant'], seed['ids'], seed['attachment']


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Session:
    def __init__(self, actor, tenant=1, locale='de_DE'):
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.status, self.body, _ = self.get(f'/mail/index?mailbox={team}&actor={actor}&tenant={tenant}&locale={locale}')
        token = re.search(r'name="dewawi-csrf-token" content="([^"]+)"', self.body)
        self.token = token.group(1) if token else ''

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
        headers = {'Content-Type': 'application/x-www-form-urlencoded'} | ({'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': self.token} if xhr else {})
        if token and not xhr:
            fields = dict(fields, _csrf=self.token)
        return self.open(path, urllib.parse.urlencode(fields).encode(), headers)


def fingerprint():
    return php('echo json_encode(array_map(fn($row) => $row["Checksum"], $db->fetchAll("CHECKSUM TABLE mailmessage, mailmessageuser, mailfollow, mailai, mailsuggest, maildraft, mailboxlog, mailmessagelink")));')


def seen(user, message):
    return php(f'echo json_encode($db->fetchOne("SELECT seen FROM mailmessageuser WHERE userid = {int(user)} AND mailmessageid = {int(message)}") ?: null);')


member = Session(7701)
# The list offers the unfolding per row, with the list's context, and leaves it to scripts (hidden without them).
toggle = re.search(r'<button type="button" class="dw-mail-expand-toggle" aria-expanded="false" aria-controls="mail-expand-%d" data-mail-expand="([^"]+)" hidden>' % ids['current'], member.body)
check(toggle and toggle.group(1).replace('&amp;', '&').startswith(f'/mail/index/expand/id/{ids["current"]}?mailbox={team}'), 'Row offers the unfolding with the list context: ' + (toggle.group(1) if toggle else 'missing'))
check('data-mail-read="/mail/index/read"' in member.body, 'The list names the read action')
expand = toggle.group(1).replace('&amp;', '&')

# The unfolded message: people, whole text escaped, its file, the latest of its conversation in the user's mailboxes.
before = fingerprint()
status, body, headers = member.get(expand)
part = body
check(status == 200 and part.lstrip().startswith('<div class="dw-mail-expand" data-mail-expanded="%d">' % ids['current']) and '<html' not in part, f'A part without layout: {status} {part[:200]}')
check('no-store' in headers['Cache-Control'], 'Never stored')
check(fingerprint() == before and seen(7701, ids['current']) is None, 'Unfolding changes nothing, not even the read state')
check('wann kommt das Angebot? &lt;img src=x onerror=alert(2)&gt;' in part and '<img' not in part and 'Viele Grüße' in part, 'Whole text, escaped')
check('Team &lt;expandteam@mail.test&gt;' in part and 'chef@kunde.test' in part and 'Kunde 4 &lt;kunde4@kunde.test&gt;' in part, 'Sender, recipients and copy')
check(f'href="/mail/index/attachment/id/{attachment}" download>📎 Aufmaß &lt;Halle&gt;.pdf</a>' in part, 'The file opens through the attachment action')
history = part[part.index('Vorgeschichte'):]
check('Unser Angebot folgt morgen.' in history and 'Danke, wir warten auf das Angebot.' in history and 'Erste Anfrage' not in history, 'The latest two other entries of the conversation')
check('Interne Antwort' not in part and 'Re: Angebot intern' not in part, 'A reply in a mailbox without membership stays out')
check(f'/mail/index/message/id/{ids["current"]}?mailbox={team}#mail-thread">Ganzen Verlauf ansehen (4 Nachrichten)</a>' in history, 'The whole conversation on the message page, with the list context')
check(f'/mail/index/message/id/{ids["second"]}?mailbox={team}"' in history and 'Nachricht öffnen' in part and 'Formatiert ansehen' not in part, 'Ways to the messages keep the list context')
check('Vorschlag vorhanden' not in part, 'No suggestion, none announced, none requested')
status, part, _ = member.get(f'/mail/index/expand/id/{ids["html"]}?mailbox={team}')
check(status == 200 and 'Hallo Welt &amp; Kälte' in part and 'Zweiter Absatz' in part and '<b>' not in part and 'alert(3)' not in part and 'Formatiert ansehen' in part, 'An HTML message: its whole text, the formatted view on the message page')
status, part, _ = member.get(f'/mail/index/expand/id/{ids["long"]}?mailbox={team}')
check(status == 200 and 'ENDE-DES-BERICHTS' not in part and '…</div>' in part and 'Ganzen Text in der Nachricht lesen' in part, 'A very long text is cut, the rest on the message page')
check(f'#mail-attachment-{seed["unverified"]}">📎 Messprotokoll.csv</a> <span class="dw-mail-muted">in der Nachricht prüfen</span>' in part
      and f'/mail/index/attachment/id/{seed["unverified"]}' not in part and ' download>' not in part, 'An attachment that cannot be verified is offered only on the message page')
check('Expand' in Session(7701, locale='en_US').body and 'Earlier in the conversation' in Session(7701, locale='en_US').get(expand)[1], 'English')

# Refusals: other tenant, no membership, unknown, other methods.
for actor, client, message, why in [(7704, 2, ids['current'], 'another tenant'), (7705, 1, ids['current'], 'no membership'), (7701, 1, ids['foreign'], 'a mailbox without membership'),
                                    (7701, 1, ids['tenant'], 'a message of another tenant'), (7701, 1, 99999999, 'an unknown message')]:
    check(Session(actor, client).get(f'/mail/index/expand/id/{message}')[0] == 404, 'Not found for ' + why)
check(member.get('/mail/index/expand/id/x')[0] == 404 and member.get('/mail/index/expand')[0] == 404, 'Invalid id not found')
status, _, headers = member.post('/mail/index/expand', {'id': ids['current']})
check(status == 405 and headers['Allow'] == 'GET, HEAD', f'Only GET: {status}')
check(member.post('/mail/index/expand', {'id': ids['current']}, token=False)[0] == 403, 'POST without token refused first')
check(member.get(expand + '&guest=1')[0] == 302, 'Signed out: to the login')

# Read only through the POST of the message page; its answer brings the unread numbers of the navigation.
unread = lambda: php(f'mailActor(7701, 1); echo json_encode((new Mail_Model_Inbox())->unread()[{team}]["INBOX"] ?? 0);')
count = unread()
status, body, _ = Session(7702).post('/mail/index/read', {'id': ids['current']}, xhr=True)
data = json.loads(body)
check(status == 200 and data['seen'] is True and data['unread'][str(team)]['INBOX'] == count - 1 and seen(7702, ids['current']) == '1' and seen(7701, ids['current']) is None,
      f'A colleague reads only for themselves: {status} {data}')
check(member.open('/mail/index/read', urllib.parse.urlencode({'id': ids['current']}).encode(), {'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest'})[0] == 403 and seen(7701, ids['current']) is None,
      'Read without token refused')

# Headless Chromium: unfold and fold, keyboard, read state and counter, a failure, no silent update while a message is unfolded.
(work/'fixture-clock.js').write_text(r'''
window.fixtureClock=1000000;window.fixtureCalls=[];window.fixtureState=null;
Date.now=function(){return window.fixtureClock;};
var timers={},timerId=0;
window.setTimeout=function(callback,delay){var key=++timerId;timers[key]={callback:callback,due:fixtureClock+(delay||0)};return key;};
window.clearTimeout=function(key){delete timers[key];};
window.fixtureTick=function(ms){fixtureClock+=ms;Object.keys(timers).forEach(function(key){var timer=timers[key];if(timer&&timer.due<=fixtureClock){delete timers[key];timer.callback();}});};
jQuery.ajaxTransport('+*',function(options){
 if(options.url.indexOf('/mail/index/state')<0)return;
 return {send:function(headers,complete){fixtureCalls.push(options);complete(200,'OK',{text:JSON.stringify({state:fixtureState||document.querySelector('[data-mail-state]').getAttribute('data-mail-state')})},'Content-Type: application/json');},abort:function(){}};
});
''')
script = r'''
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');
 const check=(ok,message)=>{if(!ok)throw new Error(message)};let step='start';
 // A run that does not end within the virtual time still names the page it got to.
 setInterval(()=>{if(result.textContent.startsWith('PENDING'))result.textContent='PENDING at '+step;},250);
 const win=()=>frame.contentWindow,doc=()=>frame.contentDocument;
 const load=(action,name)=>new Promise((resolve,reject)=>{step=name;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step)),15000);frame.onload=()=>{clearTimeout(timer);flush();resolve();};action();});
 // The fixture clock also holds the callbacks without delay (jQuery runs its ready and then callbacks through them): they
 // run when the page has loaded and while a check waits, the delayed ones only by fixtureTick.
 const flush=()=>{if(win().fixtureTick)for(let i=0;i<20;i++)win().fixtureTick(0);};
 const until=async(test,what)=>{for(let i=0;i<400;i++){flush();if(test())return;await new Promise(r=>setTimeout(r,25));}throw new Error('Timeout: '+what);};
 const overflow=()=>doc().documentElement.scrollWidth>frame.clientWidth+1;
 const row=id=>doc().querySelector('tr[data-mail-row="'+id+'"]'),toggle=id=>row(id).querySelector('[data-mail-expand]'),open=id=>doc().getElementById('mail-expand-'+id);
 const badge=()=>{const link=doc().querySelector('[data-mail-unread="TEAM|INBOX"] .dw-mail-count');return link?+link.textContent:0;};
 try {
  await load(()=>frame.src='/mail/index?actor=7701&tenant=1&locale=de_DE&fixtureclock=1&mailbox=TEAM','list');
  const button=toggle(CURRENT);
  check(button&&!button.hidden&&button.getAttribute('aria-expanded')==='false'&&button.textContent.startsWith('Aufklappen'),'Toggle shown with scripts');
  check(getComputedStyle(button).minHeight===(frame.clientWidth<768?'44px':'24px')&&!overflow(),'Toggle size and layout');
  const unread=badge();
  check(row(CURRENT).classList.contains('is-unread')&&unread>0,'Unread before: '+unread);
  button.focus();button.click();
  await until(()=>open(CURRENT),'unfold');
  const part=open(CURRENT);
  check(part.previousElementSibling===row(CURRENT)&&part.querySelector('.dw-mail-expand__text').textContent.includes('wann kommt das Angebot?')&&!part.querySelector('img'),'Unfolded below its row, escaped');
  check(button.getAttribute('aria-expanded')==='true'&&button.textContent.startsWith('Zuklappen')&&doc().activeElement===button,'Toggle state and focus kept');
  check(part.querySelector('a[download]').getAttribute('href')==='/mail/index/attachment/id/ATTACHMENT'&&part.querySelectorAll('.dw-mail-expand__history li').length===2,'File and conversation');
  await until(()=>!row(CURRENT).classList.contains('is-unread')&&badge()===unread-1,'read and counted');
  check(!overflow()&&part.getBoundingClientRect().right<=frame.clientWidth+1,'Unfolded message within the page');
  // An unfolded message keeps the list from updating on its own; a notice offers it.
  win().fixtureState='0123456789abcdef';win().jQuery(doc()).trigger('keydown');win().fixtureTick(60000);
  check(win().fixtureCalls.length===1&&open(CURRENT)&&doc().querySelector('[data-mail-refresh]'),'No silent update while unfolded');
  win().fixtureState=null;
  button.click();
  check(!open(CURRENT)&&button.getAttribute('aria-expanded')==='false'&&button.textContent.startsWith('Aufklappen'),'Folded again');
  // A native button in the tab order (Enter and Space unfold it); a read message stays read without a second POST.
  const reads=()=>win().performance.getEntriesByType('resource').filter(e=>e.name.endsWith('/mail/index/read')).length;const before=reads();
  check(toggle(HTML).tagName==='BUTTON'&&toggle(HTML).type==='button'&&toggle(HTML).tabIndex===0,'Toggle reachable by keyboard');
  toggle(HTML).focus();toggle(HTML).click();
  await until(()=>open(HTML)&&open(HTML).textContent.includes('Zweiter Absatz'),'HTML message unfolded');
  check(open(HTML).querySelector('a[href*="/message/id/HTML"]').textContent==='Formatiert ansehen','Formatted view on the message page');
  await until(()=>reads()===before+1,'read of the unread HTML message');
  toggle(HTML).click();toggle(HTML).click();await until(()=>open(HTML),'unfold again');
  await new Promise(r=>setTimeout(r,300));check(reads()===before+1,'No second read');
  // A failure: the way to the message page instead.
  toggle(LONG).setAttribute('data-mail-expand','/mail/index/expand/id/99999999');toggle(LONG).click();
  await until(()=>open(LONG)&&open(LONG).querySelector('.dw-alert--warning'),'failure shown');
  check(open(LONG).textContent.includes('Die Nachricht konnte hier nicht geladen werden.')&&open(LONG).querySelector('a').getAttribute('href').includes('/message/id/LONG'),'Failure with the way to the message');
  result.textContent='PASS: unfold, fold, keyboard reach, read state and counter, failure, no silent update while unfolded';
 } catch (error) { result.textContent='FAIL after '+step+': '+error.message; }
})();
'''
for name, value in [('TEAM', team), ('CURRENT', ids['current']), ('ATTACHMENT', attachment), ('HTML', ids['html']), ('LONG', ids['long'])]:
    script = script.replace(name, str(value))
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
read = php(f'echo json_encode(array_map("intval", $db->fetchCol("SELECT mailmessageid FROM mailmessageuser WHERE userid = 7701 AND seen = 1")));')
for width in [1280, 390]:
    php(f'$db->delete("mailmessageuser", ["userid = 7701", "mailmessageid IN ({ids["current"]}, {ids["html"]})"]); echo "null";')
    (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:1400px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>' % (width, script))
    browser = subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server', '--virtual-time-budget=60000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-expand-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=180)
    match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
    check(match and match.group(1).startswith('PASS:'), f'Browser {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
    print(f'{width}px: {match.group(1)}')
    check(seen(7701, ids['current']) == '1' and seen(7701, ids['html']) == '1', 'Unfolded unread messages are read')
    # The list with the unfolded message, as the user sees it.
    (work/'shot.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{width:100%%;height:%dpx;border:0}</style><iframe id="f" src="/mail/index?actor=7701&tenant=1&locale=de_DE&mailbox=%d"></iframe>'
                                  '<script>document.getElementById("f").onload=function(){var d=this.contentDocument;var b=d.querySelector(\'tr[data-mail-row="%d"] [data-mail-expand]\');b.click();};</script>' % (1600 if width < 500 else 1000, team, ids['current']))
    shutil.copy(work/'shot.html', work/'browser.html')
    subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server', '--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{1000 if width > 500 else 1600}',
                    '--screenshot='+str(shots/f'expand-{width}.png'), '--user-data-dir='+str(work/f'chromium-expand-shot-{width}'), address+'/browser.html'], capture_output=True, timeout=60)
    check((shots/f'expand-{width}.png').stat().st_size > 5000, 'Screenshot expand')
(work/'fixture-clock.js').unlink()
others = set(php('echo json_encode(array_map("intval", $db->fetchCol("SELECT mailmessageid FROM mailmessageuser WHERE userid = 7701 AND seen = 1")));')) - set(read)
check(others == {ids['current'], ids['html']}, 'Only the unfolded unread messages were read: ' + str(others))
export = os.environ.get('DEWAWI_MAIL_SCREENSHOTS')
if export:
    shutil.copytree(shots, export, dirs_exist_ok=True)
print(f'PASS: {checks} unfolded message HTTP, rights, read state and browser checks')
