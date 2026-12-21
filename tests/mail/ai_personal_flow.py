"""AI hints in a personal mailbox over loopback HTTP with the real ACL and CSRF plugins, then headless Chromium in German and
English at 1280/390 px with screenshots: the owner's first release with the transfer note and confirmation, a check of one
message, result, failure and retry, the check of existing messages with progress and stop, the paused access with its
reason and switching off; nothing of it for administrators, other users or other tenants. Beside it a shared mailbox: the
note for readers instead of an unusable button, a member moved to another tenant ("Ohne Zugriff", removable) and the
company page with the personal mailboxes only as a number. No model is called: results are synthetic rows."""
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


# 1901 owns the personal mailbox "Mein Postfach", 1902 is another employee; 1903 reads and 1904 edits the shared "Team KI",
# 1905 was a member there and now belongs to tenant 2; 4 administrates tenant 1. Tenant 1 has its own AI access (a sealed
# synthetic key that is never sent).
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 50, ?, ?, ?, 4)'
	. ' ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = 50, credential = COALESCE(credential, VALUES(credential)), modified = VALUES(modified)',
	[DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'fake-personal-flow-' . bin2hex(random_bytes(12))), $now, $now]);
foreach ([1901 => 1, 1902 => 1, 1903 => 1, 1904 => 1, 1905 => 2] as $user => $client) $db->insert('user', ['id' => $user, 'name' => 'Person ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
foreach ([1901, 1902] as $user) $db->insert('permission', ['userid' => $user, 'clientid' => 1, 'mail' => json_encode(['mailbox' => ['view', 'add', 'edit']])]);
$mailbox = static function (string $name, string $address, string $type, ?int $owner, string $mode, array $members) use ($db, $now): int {
	$db->insert('mailbox', ['clientid' => 1, 'name' => $name, 'address' => $address, 'type' => $type, 'owneruserid' => $owner, 'aimode' => $mode, 'created' => $now, 'imaphost' => 'mail.test', 'imapport' => 993,
		'imapsecurity' => 'tls', 'imapuser' => $address, 'credentialsource' => 'imap', 'syncenabled' => 1, 'syncstatus' => 'ok', 'lastsuccess' => $now, 'foldersync' => $now]);
	$box = (int)$db->lastInsertId();
	foreach ($members as $user => $canWork) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => $user, 'canwork' => $canWork, 'created' => $now]);
	$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $box, 'name' => 'INBOX', 'role' => 'inbox', 'pathdelimiter' => '/', 'uidvalidity' => 7, 'uidnext' => 100, 'servercount' => 12, 'pendingcount' => 0,
		'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
	return $box;
};
$own = $mailbox('Mein Postfach', 'person-1901@mail.test', 'personal', 1901, 'off', [1901 => 0]);
$team = $mailbox('Team KI', 'team-ki@mail.test', 'shared', null, 'manual', [1903 => 0, 1904 => 1, 1905 => 0]);
$ids = [];
$add = static function (int $box, string $subject, int $i, int $age) use ($db, $now, &$ids): void {
	$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => $box, 'sourcekey' => hash('sha256', 'aipersonalflow' . $subject), 'source' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => $i,
		'subject' => $subject, 'fromname' => 'Kunde ' . $i, 'fromaddress' => 'kunde' . $i . '@kunde.test', 'bodytext' => 'Bitte um Rückmeldung zu ' . $subject, 'receivedutc' => gmdate('Y-m-d H:i:s', time() - $age),
		'seenatimport' => 0, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/aipersonalflow/' . $i, 'rawsize' => 1, 'rawsha256' => hash('sha256', 'aipersonalflow' . $subject), 'created' => $now]);
	$ids[$subject] = (int)$db->lastInsertId();
};
foreach (['Anfrage Ventile', 'Ausfall Kühlanlage', 'Rückfrage Lieferung'] as $i => $subject) $add($own, $subject, $i + 1, 600 * ($i + 1));
for ($i = 1; $i <= 6; $i++) $add($own, "Ältere Nachricht $i", 10 + $i, 86400 * (20 + $i));
$add($team, 'Team Rückfrage', 50, 900);
$db->insert('mailai', ['clientid' => 1, 'mailboxid' => $team, 'mailmessageid' => $ids['Team Rückfrage'], 'rawsha256' => hash('sha256', 'aipersonalflowTeam Rückfrage'), 'origin' => 'manual',
	'requestedby' => 1904, 'state' => 'failed', 'error' => 'unclear', 'created' => $now, 'requested' => $now, 'finished' => $now]);
echo json_encode(['own' => $own, 'team' => $team, 'ids' => $ids]);
''')
own, team, ids = seed['own'], seed['team'], seed['ids']
REQUEST, RESULT, FAILED, TEAM = (ids[name] for name in ['Anfrage Ventile', 'Ausfall Kühlanlage', 'Rückfrage Lieferung', 'Team Rückfrage'])
mode = lambda: php(f'echo json_encode($db->fetchOne("SELECT aimode FROM mailbox WHERE id = {own}"));')
job = lambda message: php(f'echo json_encode($db->fetchRow("SELECT state, generation, origin, requestedby FROM mailai WHERE mailmessageid = {int(message)}") ?: null);')
jobs = lambda: php(f'echo json_encode((int)$db->fetchOne("SELECT COUNT(*) FROM mailai WHERE mailboxid = {own}"));')
reads = lambda: php('echo json_encode($db->fetchAll("SELECT mailmessageid, userid, seen FROM mailmessageuser ORDER BY mailmessageid, userid"));')
access = lambda enabled: php(f"$db->update('mailaiaccess', ['enabled' => {int(enabled)}, 'modified' => gmdate('Y-m-d H:i:s')], ['clientid = ?' => 1]); echo 'null';")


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


owner, other, admin, reader, editor, switched = Session(1901), Session(1902), Session(4), Session(1903), Session(1904), Session(1901, tenant=2)
area = lambda body: body[body.index('id="mail-ai"'):body.index('</section>', body.index('id="mail-ai"'))] if 'id="mail-ai"' in body else ''
setting = lambda body: body[body.index('id="mail-ai"'):body.index('</details>', body.index('id="mail-ai"'))] if 'id="mail-ai"' in body else ''
location = lambda answer: answer[2].get('Location') or ''

# --- Setting: the owner alone, off by default, the transfer note and a deliberate release ---
status, body, _ = owner.get(f'/mail/mailbox/view/id/{own}')
part = setting(body)
check(status == 200 and 'value="off" checked' in part and 'Ihres Posteingangs' in part and 'an Anthropic (Claude) übermittelt' in part and 'name="confirm"' in part, 'Owner: off, personal help, transfer note, confirmation')
status, body, _ = admin.get(f'/mail/mailbox/view/id/{own}')
check(status in (200, 404) and setting(body) == '', f'Administrator: no AI setting of a personal mailbox ({status})')
check(other.get(f'/mail/mailbox/view/id/{own}')[0] == 404 and switched.get(f'/mail/mailbox/view/id/{own}')[0] in (403, 404), 'Other users and a tenant switch see nothing')
check(area(owner.get(f'/mail/index/message/id/{REQUEST}')[1]) == '' and 'name="aiurgent"' not in owner.get(f'/mail/index?mailbox={own}')[1], 'Off: no hint area, no AI filters')
check(owner.post(f'/mail/mailbox/ai/id/{own}', {'aimode': 'manual', 'confirm': '1'}, token=False)[0] == 403 and admin.post(f'/mail/mailbox/ai/id/{own}', {'aimode': 'manual', 'confirm': '1'})[0] in (403, 404)
      and other.post(f'/mail/mailbox/ai/id/{own}', {'aimode': 'manual', 'confirm': '1'})[0] == 404 and mode() == 'off', 'No release without the token, by administrators or other users')
check(location(owner.post(f'/mail/mailbox/ai/id/{own}', {'aimode': 'manual'})).endswith('/notice/ai_confirm') and mode() == 'off', 'Release needs the confirmation')
check(location(owner.post(f'/mail/mailbox/ai/id/{own}', {'aimode': 'manual', 'confirm': '1'})).endswith('/notice/ai_manual') and mode() == 'manual', 'Released on request only')
body = owner.get(f'/mail/mailbox/view/id/{own}?notice=ai_manual')[1]
check('value="manual" checked' in setting(body) and 'name="confirm"' not in setting(body) and 'KI-Hinweise nur auf Anfrage' in body, 'Released: mode shown, logged for the owner')
history = lambda session: ''.join(re.findall(r'<ul class="dw-mail-history">.*?</ul>', session.get(f'/mail/mailbox/view/id/{own}')[1], re.S))
check('KI-Hinweise nur auf Anfrage' in history(owner) and 'KI-Hinweise' not in history(admin), 'The AI choices in the owner\'s history, not in the administrator\'s view')

# --- Requests: by the owner with the token only; showing a page requests nothing; no read state changes ---
before = reads()
status, body, _ = owner.get(f'/mail/index/message/id/{REQUEST}')
check(status == 200 and 'Mit KI prüfen' in area(body) and jobs() == 0, 'Owner: "Mit KI prüfen", nothing requested by showing it')
check(admin.get(f'/mail/index/message/id/{REQUEST}')[0] == 404 and other.get(f'/mail/index/message/id/{REQUEST}')[0] == 404 and admin.get(f'/mail/index/hint/id/{REQUEST}')[0] == 404, 'No message or hint for others')
check(owner.post('/mail/index/analyse', {'id': REQUEST, 'seen': '0'}, token=False)[0] == 403 and admin.post('/mail/index/analyse', {'id': REQUEST, 'seen': '0'})[0] in (403, 404)
      and other.post('/mail/index/analyse', {'id': REQUEST, 'seen': '0'})[0] in (403, 404) and switched.post('/mail/index/analyse', {'id': REQUEST, 'seen': '0'})[0] in (403, 404) and jobs() == 0, 'No request without the token or by others')
check('name="seen" value="0"' in area(body) and owner.post('/mail/index/analyse', {'id': REQUEST, 'seen': '0'})[0] == 302 and job(REQUEST) == {'state': 'waiting', 'generation': '1', 'origin': 'manual', 'requestedby': '1901'}, 'Requested by the owner')
check('vorgemerkt' in area(owner.get(f'/mail/index/message/id/{REQUEST}')[1]) and owner.get(f'/mail/index/hint/id/{REQUEST}')[0] == 200, 'Waiting, refreshable by the owner')
php(f"""$now = gmdate('Y-m-d H:i:s');
$db->insert('mailai', ['clientid' => 1, 'mailboxid' => {own}, 'mailmessageid' => {RESULT}, 'rawsha256' => hash('sha256', 'aipersonalflowAusfall Kühlanlage'), 'origin' => 'manual', 'requestedby' => 1901, 'state' => 'done',
	'category' => 'Service', 'priority' => 'dringend', 'reply' => 'ja', 'summary' => 'Die Kühlanlage ist ausgefallen; der Kunde bittet um Rückruf.', 'nextstep' => 'Techniker informieren', 'deadline' => 'heute',
	'created' => $now, 'requested' => $now, 'finished' => $now, 'checked' => $now]);
$db->insert('mailai', ['clientid' => 1, 'mailboxid' => {own}, 'mailmessageid' => {FAILED}, 'rawsha256' => hash('sha256', 'aipersonalflowRückfrage Lieferung'), 'origin' => 'manual', 'requestedby' => 1901, 'state' => 'failed',
	'error' => 'unclear', 'created' => $now, 'requested' => $now, 'finished' => $now]); echo 'null';""")
body = owner.get(f'/mail/index?mailbox={own}')[1]
check('KI · Service · Dringend · Rückmeldung nötig' in body and 'name="aiurgent"' in body, 'Result tag and AI filters for the owner')
check('Die Kühlanlage ist ausgefallen' in area(owner.get(f'/mail/index/message/id/{RESULT}')[1]) and 'Erneut versuchen' in area(owner.get(f'/mail/index/message/id/{FAILED}')[1]), 'Result and "Erneut versuchen"')
check(owner.post('/mail/index/analyse', {'id': FAILED, 'seen': '1-failed'})[0] == 302 and job(FAILED)['state'] == 'waiting' and job(FAILED)['generation'] == '2', 'Retried as a new generation')
check(reads() == before and php(f'echo json_encode($db->fetchOne("SELECT COUNT(*) FROM mailmessage WHERE mailboxid = {own} AND workstate IS NOT NULL"));') == '0', 'No read state or work state changed')

# --- Check of existing messages: offered, started and stopped by the owner only ---
body = owner.get(f'/mail/index?mailbox={own}')[1]
form = re.search(r'<form class="dw-mail-inline" method="post" action="(/mail/index/bulk)">(.*?)</form>', body, re.S)
fields = dict(re.findall(r'name="([a-z]+)" value="([^"]*)"', form.group(2))) if form else {}
check(form and 'Ungeprüfte Nachrichten mit KI prüfen' in body and fields.get('mailbox') == str(own) and 'Prüfung starten (6)' in body, 'Offer for the 6 unchecked messages of the own INBOX')
check(other.post('/mail/index/bulk', fields)[0] in (403, 404) and admin.post('/mail/index/bulk', fields)[0] in (403, 404) and owner.post('/mail/index/bulk', fields, token=False)[0] == 403
      and php(f'echo json_encode((int)$db->fetchOne("SELECT COUNT(*) FROM mailaibulk WHERE mailboxid = {own}"));') == 0, 'Nobody else starts it; never without the token')
check(owner.post('/mail/index/bulk', fields)[0] == 302 and php(f"echo json_encode((int)$db->fetchOne(\"SELECT COUNT(*) FROM mailai WHERE mailboxid = {own} AND origin = 'bulk' AND state = 'queued'\"));") == 6, 'Started: 6 queued')
body = owner.get(f'/mail/index?mailbox={own}')[1]
check('0 von 6 geprüft · 6 ausstehend' in body and 'Restliche Prüfung beenden' in body, 'Progress with the stop button')
check(other.post('/mail/index/bulkstop', {'mailbox': own})[0] in (403, 404) and admin.post('/mail/index/bulkstop', {'mailbox': own})[0] in (403, 404) and 'Restliche Prüfung beenden' in owner.get(f'/mail/index?mailbox={own}')[1],
      'Nobody else stops it')

# --- Shared mailbox: readers learn why they cannot check; a member of another tenant can only be removed ---
check('Prüfen können Mitglieder mit Bearbeitungsrecht.' in area(reader.get(f'/mail/index/message/id/{TEAM}')[1]) and 'Erneut versuchen' not in area(reader.get(f'/mail/index/message/id/{TEAM}')[1])
      and 'Erneut versuchen' in area(editor.get(f'/mail/index/message/id/{TEAM}')[1]), 'Readers see the note instead of an unusable button; editors may retry')
body = admin.get(f'/mail/mailbox/view/id/{team}')[1]
moved = re.search(r'<li><span>Konto eines anderen Mandanten.*?</li>', body, re.S)
check(moved and 'Ohne Zugriff' in moved.group(0) and 'Entfernen' in moved.group(0) and 'Nur lesen' not in moved.group(0) and 'Person 1905' not in body, 'Member of another tenant: no access, no profile data, only removal')

# --- Company page: combined usage, personal mailboxes only as a number ---
body = admin.get('/admin/ai/index?actor=4&tenant=1')[1]
check('Persönliche Postfächer, von ihren Eigentümern freigegeben: 1' in body and 'Mein Postfach' not in body and 'Ausfall Kühlanlage' not in body, 'Company page: the count only')

# --- Paused access: the reason, the kept mode, switching off; switching on refused ---
access(False)
part = setting(owner.get(f'/mail/mailbox/view/id/{own}')[1])
check('Der KI-Zugang des Unternehmens ist ausgeschaltet.' in part and 'Bitte wenden Sie sich an die Administration.' in part and '„Nur auf Anfrage“ bleibt erhalten' in part and 'KI-Hinweise ausschalten' in part
      and 'KI einrichten' not in part and 'name="confirm"' not in part, 'Paused: reason, next step, kept mode and switching off')
check(location(owner.post(f'/mail/mailbox/ai/id/{own}', {'aimode': 'auto'})).endswith('/notice/ai_unavailable') and mode() == 'manual', 'Paused: no other mode')
check(location(owner.post(f'/mail/mailbox/ai/id/{own}', {'aimode': 'off'})).endswith('/notice/ai_off') and mode() == 'off' and php(f"echo json_encode((int)$db->fetchOne(\"SELECT COUNT(*) FROM mailai WHERE mailboxid = {own} AND state IN ('queued', 'waiting')\"));") == 0,
      'Switched off during the pause: all checks dropped')
access(True)
check('value="off" checked' in setting(owner.get(f'/mail/mailbox/view/id/{own}')[1]), 'Back on: still off until released again')

# English.
english = Session(1901, locale='en_US')
part = setting(english.get(f'/mail/mailbox/view/id/{own}')[1])
check('your inbox' in part.lower() and 'Anthropic (Claude)' in part, 'English setting')

# --- Headless Chromium: first release with the transfer note, request, then the states as screenshots ---
script = r'''
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');const T=TEXT;
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 let step='start';const load=(action,name)=>new Promise((resolve,reject)=>{step=name||step;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step)),15000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,300)};action()});
 const doc=()=>frame.contentDocument;const overflow=()=>doc().documentElement.scrollWidth>frame.clientWidth+1;const small=frame.clientWidth<768;
 try {
  await load(()=>frame.src='/mail/mailbox/view/id/OWN?actor=1901&tenant=1&locale=LOCALE','setting');
  const details=doc().querySelector('#mail-ai');details.open=true;
  check(details&&details.textContent.includes(T.transfer)&&!overflow(),'Setting with the transfer note');
  doc().querySelector('#mail-ai input[value=manual]').click();
  await load(()=>doc().querySelector('#mail-ai button[type=submit]').click(),'without confirmation');
  check(doc().querySelector('.dw-alert--warning')&&doc().querySelector('.dw-alert--warning').textContent.includes(T.confirm),'Confirmation asked');
  doc().querySelector('#mail-ai input[value=manual]').click();doc().querySelector('#mail-ai input[name=confirm]').click();
  await load(()=>doc().querySelector('#mail-ai button[type=submit]').click(),'release');
  check(doc().querySelector('#mail-ai input[value=manual]').checked&&!doc().querySelector('#mail-ai input[name=confirm]')&&!overflow(),'Released');
  await load(()=>frame.src='/mail/index/message/id/REQUEST?actor=1901&tenant=1&locale=LOCALE','message');
  const button=[...doc().querySelectorAll('#mail-ai button')].find(b=>b.textContent===T.request);
  check(button&&button.getBoundingClientRect().height>=(small?36:24)&&!overflow(),'Request button');
  // The request is sent by the page and its section replaced, without loading the page again.
  step='request';frame.contentWindow.kept=1;button.click();
  const wait=async(test,ms)=>{for(let i=0;i<ms/100;i++){if(test())return true;await new Promise(r=>setTimeout(r,100))}return false};
  check(await wait(()=>doc().querySelector('#mail-ai').textContent.includes(T.waiting),15000)&&frame.contentWindow.kept===1&&!overflow(),'Waiting, no reload');
  await load(()=>frame.src='/mail/index?mailbox=OWN&actor=1901&tenant=1&locale=LOCALE','list');
  const offer=doc().querySelector('.dw-mail-bulk__start summary');
  check(offer&&offer.textContent.includes(T.offer)&&!overflow(),'Offer in the list');
  result.textContent='PASS: first release with confirmation, request without a dialog, offer in the own inbox';
 } catch (error) { result.textContent='FAIL after '+step+': '+error.message; }
})();
'''
texts = {'de_DE': {'transfer': 'an Anthropic (Claude) übermittelt', 'confirm': 'Bitte den Hinweis zur Übermittlung bestätigen', 'request': 'Mit KI prüfen', 'waiting': 'vorgemerkt', 'offer': 'Ungeprüfte Nachrichten mit KI prüfen'},
         'en_US': {'transfer': 'Anthropic (Claude)', 'confirm': 'Please confirm', 'request': 'Check with AI', 'waiting': 'queued', 'offer': 'Check unchecked messages with AI'}}
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']


def shoot(name, path, width, height=None):
    target = shots/f'{name}-{width}.png'
    subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{height or (1100 if width > 500 else 1900)}', '--screenshot='+str(target),
                               '--user-data-dir='+str(work/f'chromium-aipersonal-shot-{width}'), address+path], capture_output=True, timeout=60)
    check(target.stat().st_size > 5000, 'Screenshot ' + target.name)


reset = f"""$db->query("UPDATE mailai SET state = 'discarded' WHERE mailboxid = {own} AND state IN ('queued', 'waiting', 'running')");
$db->query("UPDATE mailaibulk SET state = 'stopped', finished = UTC_TIMESTAMP() WHERE mailboxid = {own} AND state = 'active'");
$db->query("DELETE FROM mailai WHERE mailboxid = {own} AND origin = 'bulk'"); $db->query("DELETE FROM mailaibulk WHERE mailboxid = {own}");
$db->query("DELETE FROM mailai WHERE mailmessageid = {REQUEST}"); echo 'null';"""
for locale, text in texts.items():
    for width in [1280, 390]:
        php(reset)
        check(mode() == 'off', 'Starts off')
        query = f'actor=1901&tenant=1&locale={locale}'
        lang = locale[:2]
        shoot(f'ai-personal-first-{lang}', f'/mail/mailbox/view/id/{own}?{query}&notice=ai_confirm', width, 1600 if width > 500 else 2600)
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:900px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>'
                                         % (width, script.replace('LOCALE', locale).replace('OWN', str(own)).replace('REQUEST', str(REQUEST)).replace('TEXT', json.dumps(text))))
        browser = subprocess.run(chromium + ['--virtual-time-budget=60000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-aipersonal-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=180)
        match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
        check(match and match.group(1).startswith('PASS:'), f'Browser {locale} {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
        check(mode() == 'manual' and job(REQUEST)['state'] == 'waiting', 'Released and requested in the browser')
        print(f'{locale} {width}px: {match.group(1)}')
        shoot(f'ai-personal-waiting-{lang}', f'/mail/index/message/id/{REQUEST}?{query}', width)
        shoot(f'ai-personal-result-{lang}', f'/mail/index/message/id/{RESULT}?{query}', width)
        php(f"$db->update('mailai', ['state' => 'failed', 'error' => 'unclear', 'finished' => gmdate('Y-m-d H:i:s')], ['mailmessageid = ?' => {FAILED}]); echo 'null';")
        shoot(f'ai-personal-failed-{lang}', f'/mail/index/message/id/{FAILED}?{query}', width)
        shoot(f'ai-personal-offer-{lang}', f'/mail/index?mailbox={own}&{query}', width)
        body = owner.get(f'/mail/index?mailbox={own}')[1]
        fields = dict(re.findall(r'name="([a-z]+)" value="([^"]*)"', re.search(r'action="/mail/index/bulk">(.*?)</form>', body, re.S).group(1)))
        check(owner.post('/mail/index/bulk', fields)[0] == 302, 'Started for the screenshot')
        shoot(f'ai-personal-running-{lang}', f'/mail/index?mailbox={own}&{query}', width)
        # A service error pauses the access: waiting checks explain the pause.
        php(f"""$now = gmdate('Y-m-d H:i:s'); $db->query("UPDATE mailai SET error = 'server', attempts = 1, finished = ? WHERE mailmessageid = {REQUEST}", [$now]); echo 'null';""")
        shoot(f'ai-personal-paused-{lang}', f'/mail/index/message/id/{REQUEST}?{query}', width)
        php(f"$db->query(\"UPDATE mailai SET error = NULL, finished = NULL WHERE mailmessageid = {REQUEST}\"); echo 'null';")
        check(owner.post('/mail/index/bulkstop', {'mailbox': own})[0] == 302, 'Stopped')
        shoot(f'ai-personal-stopped-{lang}', f'/mail/index?mailbox={own}&{query}', width)
        access(False)
        shoot(f'ai-personal-unavailable-{lang}', f'/mail/mailbox/view/id/{own}?{query}', width, 1600 if width > 500 else 2600)
        access(True)
        shoot(f'ai-shared-reader-{lang}', f'/mail/index/message/id/{TEAM}?actor=1903&tenant=1&locale={locale}', width)
        shoot(f'ai-shared-members-{lang}', f'/mail/mailbox/view/id/{team}?actor=4&tenant=1&locale={locale}', width, 1600 if width > 500 else 2600)
        shoot(f'ai-company-{lang}', f'/admin/ai/index?actor=4&tenant=1&locale={locale}', width, 1300 if width > 500 else 2200)
        check(location(owner.post(f'/mail/mailbox/ai/id/{own}', {'aimode': 'off'})).endswith('/notice/ai_off') and mode() == 'off', 'Switched off again')
php(f"$db->query('DELETE FROM mailaiaccess WHERE clientid = 1'); echo 'null';")
print(f'PASS: {checks} personal AI flow checks; screenshots in {shots}')
