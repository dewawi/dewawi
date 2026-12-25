"""AI hints over loopback HTTP with the real ACL and CSRF plugins: list tags and filters, the hint area of a message, checks
requested only by POST with the CSRF token and only by editors, no content for readers of other tenants or administrators
without membership, the bounded refresh without read-state changes, marking read with AI filters, the mailbox setting with
its confirmation and log; then headless Chromium in German and English at 1280/390 px and screenshots. Afterwards the
setup page of the own AI access (admin/ai, E4.1a) over HTTP and in Chromium. In between the check of existing messages
(E4.1b): offer, start, double and simultaneous starts, progress, stop, filters and rights over HTTP, then in Chromium. No model is called: results are synthetic
rows, and the connection test is only posted where it is refused before any request."""
from pathlib import Path
import http.cookiejar
import json
import os
import re
import shutil
import subprocess
import sys
import threading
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


# 1701 edits, 1702 only reads, 1703 belongs to tenant 2; 4 administrates tenant 1 without membership. Tenant 1 has its own
# AI access (a sealed synthetic key that is never sent); the setup checks below start without it.
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
$db->insert('mailaiaccess', ['clientid' => 1, 'enabled' => 1, 'dailylimit' => 50, 'credential' => DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'fake-flow-seed-' . bin2hex(random_bytes(12))),
	'created' => $now, 'modified' => $now, 'modifiedby' => 4]);
foreach ([1701 => 1, 1702 => 1, 1703 => 2] as $user => $client) $db->insert('user', ['id' => $user, 'name' => 'KI user ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Info', 'address' => 'info-ai@mail.test', 'type' => 'shared', 'aimode' => 'manual', 'created' => $now, 'imaphost' => 'mail.test', 'imapport' => 993,
	'imapsecurity' => 'tls', 'imapuser' => 'info-ai@mail.test', 'credentialsource' => 'imap', 'syncenabled' => 1, 'syncstatus' => 'ok', 'lastsuccess' => $now, 'foldersync' => $now]);
$box = (int)$db->lastInsertId();
foreach ([1701 => 1, 1702 => 0] as $user => $canWork) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => $user, 'canwork' => $canWork, 'created' => $now]);
$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $box, 'name' => 'INBOX', 'role' => 'inbox', 'pathdelimiter' => '/', 'uidvalidity' => 7, 'uidnext' => 10, 'servercount' => 6, 'pendingcount' => 0,
	'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
$ids = [];
foreach (['Ausfall Kühlanlage', 'Newsletter Dezember', 'Anfrage Ventile', 'Rückfrage Lieferung', 'Zugang Portal'] as $uid => $subject) {
	$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => $box, 'sourcekey' => hash('sha256', 'aiflow' . $uid), 'source' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => $uid + 1,
		'subject' => $subject, 'fromname' => 'Kunde ' . $uid, 'fromaddress' => 'kunde' . $uid . '@kunde.test', 'bodytext' => 'Bitte um Rückmeldung zu ' . $subject, 'receivedutc' => gmdate('Y-m-d H:i:s', time() - 3600 * $uid),
		'seenatimport' => 0, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/aiflow/' . $uid, 'rawsize' => 1, 'rawsha256' => str_repeat(dechex($uid + 1), 64), 'created' => $now, 'workstate' => 'open']);
	$ids[$subject] = (int)$db->lastInsertId();
}
$job = static function (int $id, array $values) use ($db, $box, $now): void {
	$db->insert('mailai', $values + ['clientid' => 1, 'mailboxid' => $box, 'mailmessageid' => $id, 'rawsha256' => $db->fetchOne('SELECT rawsha256 FROM mailmessage WHERE id = ?', [$id]), 'origin' => 'manual',
		'requestedby' => 1701, 'created' => $now, 'requested' => $now, 'checked' => $values['state'] === 'done' ? $now : null]);
};
$job($ids['Ausfall Kühlanlage'], ['state' => 'done', 'category' => 'Service', 'priority' => 'dringend', 'reply' => 'ja', 'summary' => 'Die Kühlanlage im Lager ist ausgefallen; der Kunde bittet um einen schnellen Rückruf.',
	'nextstep' => 'Techniker informieren und zurückrufen', 'deadline' => 'heute bis 14 Uhr', 'model' => 'claude-haiku-5-5', 'version' => 1, 'inputtokens' => 900, 'outputtokens' => 80, 'finished' => $now]);
$job($ids['Newsletter Dezember'], ['state' => 'done', 'category' => 'Werbung', 'priority' => 'normal', 'reply' => 'nein', 'summary' => 'Monatlicher Newsletter mit Angeboten.', 'nextstep' => '', 'omitted' => 'nextstep,deadline', 'finished' => $now]);
$job($ids['Rückfrage Lieferung'], ['state' => 'failed', 'error' => 'unclear', 'finished' => $now]);
$job($ids['Zugang Portal'], ['state' => 'manual', 'error' => 'credentials', 'finished' => $now]);
echo json_encode(['box' => $box, 'ids' => $ids]);
''')
box, ids = seed['box'], seed['ids']
URGENT, NEWS, NONE, FAILED, MANUAL = (ids[name] for name in ['Ausfall Kühlanlage', 'Newsletter Dezember', 'Anfrage Ventile', 'Rückfrage Lieferung', 'Zugang Portal'])
job = lambda message: php(f'echo json_encode($db->fetchRow("SELECT state, generation, origin, requestedby FROM mailai WHERE mailmessageid = {int(message)}") ?: null);')
reads = lambda: php('echo json_encode($db->fetchAll("SELECT mailmessageid, userid, seen FROM mailmessageuser ORDER BY mailmessageid, userid"));')


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Session:
    def __init__(self, actor, tenant=1, locale='de_DE'):
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        status, body, _ = self.get(f'/mail/index?actor={actor}&tenant={tenant}&locale={locale}')
        self.token = re.search(r'name="dewawi-csrf-token" content="([^"]+)"', body).group(1)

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


editor, reader, admin, foreign = Session(1701), Session(1702), Session(4), Session(1703, tenant=2)
area = lambda body: body[body.index('id="mail-ai"'):body.index('</section>', body.index('id="mail-ai"'))] if 'id="mail-ai"' in body else ''
tags = lambda body: re.findall(r'class="dw-mail-ai-tag[^"]*">([^<]+)<', body)

# List: a quiet tag beside the subject, only for results; filters combinable with the others.
status, body, _ = editor.get(f'/mail/index?mailbox={box}')
check(status == 200 and tags(body) == ['KI · Service · Dringend · Rückmeldung nötig', 'KI · Werbung'], 'List tags: ' + json.dumps(tags(body)))
check('name="aiurgent"' in body and 'name="aireply"' in body and 'name="aicategory"' in body, 'AI filters offered')
status, body, _ = editor.get(f'/mail/index?mailbox={box}&aiurgent=1')
check(status == 200 and 'Ausfall Kühlanlage' in body and 'Newsletter Dezember' not in body and 'Anfrage Ventile' not in body and 'name="aiurgent" value="1" checked' in body, 'Urgent filter')
check('Newsletter Dezember' in editor.get(f'/mail/index?mailbox={box}&aicategory=Werbung')[1] and 'Ausfall' not in editor.get(f'/mail/index?mailbox={box}&aicategory=Werbung')[1], 'Category filter')
check('Ausfall Kühlanlage' in editor.get(f'/mail/index?mailbox={box}&aireply=1&work=open&unread=1')[1], 'Combined with processing and unread filters')
status, body, _ = editor.get(f'/mail/index?mailbox={box}&aicategory=Alles')
check(status == 200 and 'Newsletter Dezember' in body, 'An invalid filter value in a list is ignored')
check(tags(reader.get(f'/mail/index?mailbox={box}')[1]) == tags(editor.get(f'/mail/index?mailbox={box}')[1]), 'Readers see the same tags')
check(foreign.get(f'/mail/index?mailbox={box}')[0] == 404 and 'Ausfall' not in foreign.get('/mail/index?aiurgent=1')[1], 'Other tenant: nothing')
check('Ausfall' not in admin.get('/mail/index?aiurgent=1')[1] and admin.get(f'/mail/index/message/id/{URGENT}')[0] == 404, 'Administrators without membership: no content, no hits')

# Message: result with check notice, unclear failure with retry and cost note, manual check, request button for editors.
status, body, _ = editor.get(f'/mail/index/message/id/{URGENT}')
hint = area(body)
check(status == 200 and 'KI-Hinweis' in hint and 'Die Kühlanlage im Lager ist ausgefallen' in hint and 'Bitte am Original prüfen.' in hint and '„heute bis 14 Uhr“' in hint
      and 'Techniker informieren' in hint and 'Rückmeldung nötig' in hint and 'Dringend' in hint and 'claude' not in hint and '900' not in re.sub(r'<[^>]+>', ' ', hint), 'Result shown with the check notice')
hint = area(editor.get(f'/mail/index/message/id/{FAILED}')[1])
check('fehlgeschlagen' in hint and 'Erneut versuchen' in hint and 'zusätzliche Kosten' in hint and 'name="seen" value="1-failed"' in hint, 'Unclear failure: retry with the cost note, bound to the state shown')
hint = area(editor.get(f'/mail/index/message/id/{MANUAL}')[1])
check('Bitte manuell prüfen.' in hint and 'Zugangsdaten' in hint and '<button' not in hint and 'href="#mail-content"' in hint, 'Manual check without transfer, with the way to the text')
body = editor.get(f'/mail/index/message/id/{NEWS}')[1]
hint = area(body)
check('data-mail-ai-omitted="nextstep,deadline"' in hint and 'Nicht sicher übernommen: nächster Schritt, genannte Frist. Bitte am Original prüfen.' in hint and 'href="#mail-content"' in hint
      and 'id="mail-content"' in body and 'Monatlicher Newsletter' in hint, 'Parts left out are named with the way to the original')
check('data-mail-ai-omitted' not in area(editor.get(f'/mail/index/message/id/{URGENT}')[1]), 'Nothing named when nothing was left out')
hint = area(editor.get(f'/mail/index/message/id/{NONE}?aiurgent=1')[1])
check('Mit KI prüfen' in hint and 'an Anthropic übermittelt' in hint and 'name="aiurgent" value="1"' in hint and 'name="seen" value="0"' in hint, 'Request offered with the list context and the state shown')
check(area(reader.get(f'/mail/index/message/id/{NONE}')[1]) == '' and '<button' not in area(reader.get(f'/mail/index/message/id/{FAILED}')[1])
      and 'Die Kühlanlage' in area(reader.get(f'/mail/index/message/id/{URGENT}')[1]), 'Readers: results without actions')

# Requests: POST with token, editors only; a repeated click costs nothing.
check(editor.get(f'/mail/index/analyse?id={NONE}')[0] == 405 and job(NONE) is None, 'GET refused')
check(editor.post('/mail/index/analyse', {'id': NONE, 'seen': '0'}, token=False)[0] == 403 and job(NONE) is None, 'No token, no request')
check(editor.post('/mail/index/analyse', {'id': NONE})[0] == 302 and editor.post('/mail/index/analyse', {'id': NONE, 'seen': '1-x'})[0] == 302 and job(NONE) is None, 'No or an invalid state shown: no request')
check(reader.post('/mail/index/analyse', {'id': NONE, 'seen': '0'})[0] == 403 and foreign.post('/mail/index/analyse', {'id': NONE, 'seen': '0'})[0] == 404 and admin.post('/mail/index/analyse', {'id': NONE, 'seen': '0'})[0] == 404
      and job(NONE) is None, 'Readers, other tenants and administrators without membership cannot request')
check(editor.post('/mail/index/analyse', {'id': 'x'})[0] == 404, 'Manipulated id refused')
before = reads()
status, _, headers = editor.post('/mail/index/analyse', {'id': NONE, 'aiurgent': '1', 'seen': '0'})
check(status == 302 and f'/message/id/{NONE}' in headers['Location'] and 'aiurgent=1' in headers['Location'] and job(NONE)['state'] == 'waiting' and job(NONE)['requestedby'] == '1701', 'Requested, back to the message')
check(editor.post('/mail/index/analyse', {'id': NONE, 'seen': '0'})[0] == 302 and job(NONE)['generation'] == '1', 'Second click: nothing new')
check(editor.post('/mail/index/analyse', {'id': FAILED, 'seen': '0'})[0] == 302 and php(f'echo json_encode($db->fetchOne("SELECT state FROM mailai WHERE mailmessageid = {FAILED}"));') == 'failed', 'A failed check is tried again only from the page showing it')
check(editor.post('/mail/index/analyse', {'id': FAILED, 'seen': '1-failed'})[0] == 302 and job(FAILED)['state'] == 'waiting' and job(FAILED)['generation'] == '2', 'Retried as a new generation')
check(editor.post('/mail/index/analyse', {'id': FAILED, 'seen': '1-failed'})[0] == 302 and job(FAILED)['generation'] == '2', 'Second click on retry: nothing new')
# Refresh: the hint area only, no layout, no read state; members only.
status, body, headers = editor.get(f'/mail/index/hint/id/{NONE}?aiurgent=1')
check(status == 200 and body.strip().startswith('<section') and 'data-mail-ai=' in body and 'vorgemerkt' in body and '<html' not in body and 'no-store' in headers.get('Cache-Control', ''), 'Refresh returns the area only')
check(reader.get(f'/mail/index/hint/id/{NONE}')[0] == 200 and foreign.get(f'/mail/index/hint/id/{NONE}')[0] == 404 and admin.get(f'/mail/index/hint/id/{NONE}')[0] == 404, 'Refresh for members only')
check(editor.post(f'/mail/index/hint/id/{NONE}', {})[0] in (403, 405) and reads() == before, 'Refresh changes no read state')
php(f"$db->update('mailai', ['state' => 'done', 'category' => 'Angebotsanfrage', 'priority' => 'normal', 'reply' => 'ja', 'summary' => 'Anfrage nach Preis und Lieferzeit.', 'finished' => gmdate('Y-m-d H:i:s'), 'checked' => gmdate('Y-m-d H:i:s')], ['mailmessageid = ?' => {NONE}]); echo 'null';")
body = editor.get(f'/mail/index/hint/id/{NONE}')[1]
check('Anfrage nach Preis und Lieferzeit.' in body and 'data-mail-ai=' not in body, 'Finished: the refresh shows the result and stops')

# Marking read: an invalid AI filter is refused, a valid one covers its hits only.
before = reads()
check(editor.post('/mail/index/readall', {'mailbox': box, 'aicategory': 'Alles'})[0] == 404 and editor.post('/mail/index/readall', {'mailbox': box, 'aiurgent': 'ja'})[0] == 404 and reads() == before, 'Invalid AI filter refused')
status, _, headers = editor.post('/mail/index/readall', {'mailbox': box, 'aiurgent': '1'})
added = [row for row in reads() if row not in before]
check(status == 302 and 'aiurgent=1' in headers['Location'] and [int(row['mailmessageid']) for row in added] == [URGENT], 'Only the urgent hit marked read: ' + json.dumps(added))

# Mailbox setting: administrators, confirmation, log; members cannot change it.
status, body, _ = admin.get(f'/mail/mailbox/view/id/{box}')
setting = body[body.index('id="mail-ai"'):body.index('</details>', body.index('id="mail-ai"'))]
check(status == 200 and 'Nur auf Anfrage' in setting and 'Neue Nachrichten automatisch prüfen' in setting and 'value="manual" checked' in setting and 'name="confirm"' not in setting, 'Setting with the current mode')
mode = lambda: php(f'echo json_encode($db->fetchOne("SELECT aimode FROM mailbox WHERE id = {box}"));')
check(admin.post(f'/mail/mailbox/ai/id/{box}', {'aimode': 'off'}, token=False)[0] == 403 and editor.post(f'/mail/mailbox/ai/id/{box}', {'aimode': 'off'})[0] in (403, 404) and mode() == 'manual', 'Only administrators with the token')
check(admin.post(f'/mail/mailbox/ai/id/{box}', {'aimode': 'off'})[2]['Location'].endswith('/notice/ai_off') and mode() == 'off' and tags(editor.get(f'/mail/index?mailbox={box}')[1]) == [], 'Switched off: tags hidden')
check(area(editor.get(f'/mail/index/message/id/{URGENT}')[1]) == '' and 'name="aiurgent"' not in editor.get(f'/mail/index?mailbox={box}')[1], 'Switched off: no area, no filters')
status, body, _ = admin.get(f'/mail/mailbox/view/id/{box}')
check('an Anthropic (Claude) übermittelt' in body and 'name="confirm"' in body, 'Transfer note before enabling')
check(admin.post(f'/mail/mailbox/ai/id/{box}', {'aimode': 'auto'})[2]['Location'].endswith('/notice/ai_confirm') and mode() == 'off', 'Enabling needs the confirmation')
check(admin.post(f'/mail/mailbox/ai/id/{box}', {'aimode': 'auto', 'confirm': '1'})[2]['Location'].endswith('/notice/ai_auto') and mode() == 'auto', 'Enabled with the confirmation')
body = admin.get(f'/mail/mailbox/view/id/{box}?notice=ai_auto')[1]
check('Neue Nachrichten werden automatisch mit KI geprüft.' in body and 'KI-Hinweise für neue Nachrichten eingeschaltet' in body and 'KI-Hinweise ausgeschaltet' in body, 'Notice and log entries')
admin.post(f'/mail/mailbox/ai/id/{box}', {'aimode': 'manual'})
check(mode() == 'manual', 'Back to on request')

# English.
english = Session(1701, locale='en_US')
check(tags(english.get(f'/mail/index?mailbox={box}')[1])[0] == 'AI · Service · Urgent · Reply needed' and 'Please check against the original.' in area(english.get(f'/mail/index/message/id/{URGENT}')[1]), 'English')
check('Die Kühlanlage im Lager' in area(english.get(f'/mail/index/message/id/{URGENT}')[1]), 'Summaries stay German; nothing is requested on a language switch')

# Headless Chromium: filter urgent hints, open the message, request a check of another message; bounded refresh.
script = r'''
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');const T=TEXT;
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 let step='start';const load=(action,name)=>new Promise((resolve,reject)=>{step=name||step;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step)),15000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,300)};action()});
 const doc=()=>frame.contentDocument;const overflow=()=>doc().documentElement.scrollWidth>frame.clientWidth+1;const small=frame.clientWidth<768;
 try {
  await load(()=>frame.src='/mail/index?mailbox=BOX&actor=1701&tenant=1&locale=LOCALE','list');
  const tag=doc().querySelector('.dw-mail-ai-tag');
  check(tag&&tag.textContent===T.tag&&tag.classList.contains('is-urgent')&&!overflow(),'Tag beside the subject');
  const urgent=doc().querySelector('input[name=aiurgent]');
  check(urgent&&urgent.closest('label').textContent.trim()===T.urgent,'Urgent filter offered');
  // The quick filter applies the ticked filter without loading the page.
  step='filter';urgent.click();
  const wait=async(test,ms)=>{for(let i=0;i<ms/100;i++){if(test())return true;await new Promise(r=>setTimeout(r,100))}return false};
  check(await wait(()=>doc().querySelectorAll('tbody tr[data-mail-row]').length===1&&frame.contentWindow.location.search.includes('aiurgent=1'),8000)&&doc().querySelector('tbody tr[data-mail-row]').textContent.includes('Ausfall')&&!overflow(),'Filtered to the urgent message');
  await load(()=>doc().querySelector('tbody tr[data-mail-row] a').click(),'message');
  // The result as a brief: beside the text on wide screens, above it on narrow ones; the original stays readable in full.
  const area=doc().querySelector('#mail-ai'),brief=doc().querySelector('.dw-mail-detail__brief'),content=doc().getElementById('mail-content');
  check(area&&area.textContent.includes(T.check)&&area.textContent.includes('Kühlanlage')&&area.getBoundingClientRect().width<=frame.clientWidth&&!overflow(),'Hint area with the check notice');
  check(brief&&brief.contains(area)&&!area.closest('details')&&(frame.clientWidth>=1100?brief.getBoundingClientRect().left>content.getBoundingClientRect().right:brief.getBoundingClientRect().bottom<=content.getBoundingClientRect().top),'The brief beside or above the text');
  await load(()=>frame.src='/mail/index/message/id/NEWID?actor=1701&tenant=1&locale=LOCALE','other message');
  const button=[...doc().querySelectorAll('#mail-ai button')].find(b=>b.textContent===T.request);
  check(button&&button.getBoundingClientRect().height>=(small?36:24)&&!overflow(),'Request button');
  // The request is sent by the page and its section replaced, without loading the page again.
  step='request';frame.contentWindow.kept=1;button.click();
  check(await wait(()=>doc().querySelector('#mail-ai[data-mail-ai]')&&doc().querySelector('#mail-ai').textContent.includes(T.waiting),15000)&&frame.contentWindow.kept===1,'Waiting, refreshed in the background, no reload');
  // 24 reads every 5 seconds, then 36 every 15 seconds (until a hanging check is ended as unclear), then none.
  await new Promise(resolve=>setTimeout(resolve,720000));
  check(doc().querySelector('#mail-ai').textContent.includes(T.waiting)&&!overflow(),'Still waiting after the bounded refresh');
  const polls=frame.contentWindow.performance.getEntriesByType('resource').filter(entry=>entry.name.includes('/mail/index/hint/')).length;
  result.textContent='PASS: tag and urgent filter, hint area with the check notice, request without a dialog, bounded refresh|'+polls;
 } catch (error) { result.textContent='FAIL after '+step+': '+error.message; }
})();
'''
texts = {'de_DE': {'tag': 'KI · Service · Dringend · Rückmeldung nötig', 'urgent': 'KI · Dringend', 'check': 'Bitte am Original prüfen.', 'request': 'Mit KI prüfen', 'waiting': 'vorgemerkt'},
         'en_US': {'tag': 'AI · Service · Urgent · Reply needed', 'urgent': 'AI · Urgent', 'check': 'Please check against the original.', 'request': 'Check with AI', 'waiting': 'queued'}}
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']
for locale, text in texts.items():
    for width in [1280, 390]:
        fresh = php(r'''$now = gmdate('Y-m-d H:i:s'); $uid = random_int(100, 1000000);
$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => ''' + str(box) + r''', 'sourcekey' => hash('sha256', 'aiflow-new' . $uid), 'source' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => $uid,
	'subject' => 'Neue Anfrage ' . $uid, 'fromname' => 'Kundin', 'fromaddress' => 'kundin@kunde.test', 'bodytext' => 'Bitte Angebot', 'receivedutc' => $now, 'parsestatus' => 'complete',
	'rawpath' => 'files/mail/aiflow/new' . $uid, 'rawsize' => 1, 'rawsha256' => str_repeat('a', 64), 'created' => $now, 'workstate' => 'open']); echo (int)$db->lastInsertId();''')
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:900px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>'
                                         % (width, script.replace('LOCALE', locale).replace('BOX', str(box)).replace('NEWID', str(fresh)).replace('TEXT', json.dumps(text))))
        browser = subprocess.run(chromium + ['--virtual-time-budget=800000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-ai-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=240)
        match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
        check(match and match.group(1).startswith('PASS:'), f'Browser {locale} {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
        outcome, refreshed = match.group(1).split('|')
        refreshed = int(refreshed)
        check(refreshed == 60 and job(fresh)['state'] == 'waiting', f'Bounded refresh: {refreshed} requests')
        print(f'{locale} {width}px: {outcome} ({refreshed} refreshes)')
        query = f'actor=1701&tenant=1&locale={locale}'
        for name, path in [('ai-list', f'/mail/index?mailbox={box}&{query}'), ('ai-message', f'/mail/index/message/id/{URGENT}?{query}'), ('ai-request', f'/mail/index/message/id/{fresh}?{query}'),
                           ('ai-manual', f'/mail/index/message/id/{MANUAL}?{query}'), ('ai-setting', f'/mail/mailbox/view/id/{box}?actor=4&tenant=1&locale={locale}&notice=ai_manual')]:
            target = shots/f'{name}-{locale[:2]}-{width}.png'
            subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{(1000 if width > 500 else 1600) * (2 if name == "ai-setting" else 1)}', '--screenshot='+str(target),
                                       '--user-data-dir='+str(work/f'chromium-ai-shot-{width}'), address+path], capture_output=True, timeout=60)
            check(target.stat().st_size > 5000, 'Screenshot ' + target.name)
# Check of existing messages (E4.1b): offered in one shared INBOX with scope, today's room and the cost note; started by
# POST with the token by editors only; the digest of the shown selection fixes it; double clicks queue once; progress and stop
# for editors. A page view creates nothing and no model is called (no worker runs here).
stock = php(r'''
$now = gmdate('Y-m-d H:i:s');
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Bestand', 'address' => 'bestand-ai@mail.test', 'type' => 'shared', 'aimode' => 'manual', 'created' => $now]);
$box = (int)$db->lastInsertId();
foreach ([1701 => 1, 1702 => 0] as $user => $canWork) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => $user, 'canwork' => $canWork, 'created' => $now]);
$message = static function (string $subject, string $folder, int $i, int $seen) use ($db, $box, $now): int {
	$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => $box, 'sourcekey' => hash('sha256', 'aibulk' . $subject), 'source' => 'import', 'folder' => $folder, 'subject' => $subject, 'fromname' => 'Kunde ' . $i,
		'fromaddress' => 'bestand' . $i . '@kunde.test', 'bodytext' => 'Bitte um Rückmeldung ' . $i, 'receivedutc' => gmdate('Y-m-d H:i:s', time() - 86400 * 30 - 60 * $i), 'seenatimport' => $seen,
		'parsestatus' => 'complete', 'rawpath' => 'files/mail/aibulk/' . $i, 'rawsize' => 1, 'rawsha256' => hash('sha256', 'aibulk' . $subject), 'created' => $now]);
	return (int)$db->lastInsertId();
};
$ids = [];
for ($i = 1; $i <= 60; $i++) $ids[] = $message('Bestandsanfrage ' . $i, 'INBOX', $i, $i <= 5 ? 1 : 0);
echo json_encode(['box' => $box, 'ids' => $ids, 'sub' => $message('Im Kundenordner', 'INBOX/Kunden', 99, 0)]);
''')
SBOX, SIDS = stock['box'], stock['ids']
totals = lambda: php(f'echo json_encode([(int)$db->fetchOne("SELECT COUNT(*) FROM mailai WHERE mailboxid = {SBOX}"), (int)$db->fetchOne("SELECT COUNT(*) FROM mailaibulk WHERE mailboxid = {SBOX}"),'
                     f' (int)$db->fetchOne("SELECT COUNT(*) FROM mailai WHERE mailboxid = {SBOX} AND state = \'queued\'")]);')
# The start of the list: newest id and digest of the shown selection, and the number of messages it covers.
offered = lambda body: (lambda m, c: (m.group(1), m.group(2), int(c.group(1))) if m and c else None)(re.search(r'name="upto" value="(\d+)"><input type="hidden" name="digest" value="([a-f0-9]{64})">', body),
                                                                         re.search(r'class="dw-mail-bulk__start"[^>]*>\s*<summary>[^<]*<span class="dw-mail-open-count">(\d+)</span>', body))
before = totals()
status, body, _ = editor.get(f'/mail/index?mailbox={SBOX}')
check(status == 200 and offered(body) and offered(body)[2] == 60 and 'Ungeprüfte Nachrichten mit KI prüfen' in body and 'Umfang: alle ungeprüften Nachrichten im Posteingang „Bestand“, über alle Seiten.' in body
      and re.search(r'Heute sind noch \d+ Prüfungen vorhandener Nachrichten möglich \(höchstens \d+ pro Tag\)', body) and 'jede Prüfung verursacht API-Kosten' in body and '<details class="dw-mail-bulk__start" data-mail-bulk-kind="unchecked">' in body
      and 'Prüfung starten (60)' in body, 'Offer of the whole inbox: 60 over two pages, scope, room and costs, closed until opened')
check(totals() == before == [0, 0, 0], 'A page view creates no work and no check: ' + json.dumps(totals()))
status, body, _ = reader.get(f'/mail/index?mailbox={SBOX}')
check(status == 200 and not offered(body) and 'dw-mail-bulk' not in body, 'Readers get no start')
allbody = editor.get('/mail/index?all=1')[1]
check(offered(allbody) and offered(allbody)[2] >= 60 and 'Umfang: alle ungeprüften Nachrichten in den Posteingängen, die Sie bearbeiten dürfen, über alle Seiten.' in allbody,
      'All inboxes offer the start over the inboxes the user may edit')
check('dw-mail-bulk' not in editor.get(f'/mail/index?mailbox={box}&aistate=failed')[1], 'Not for a selection without failed checks')
body = editor.get(f'/mail/index?mailbox={box}&aistate=manual')[1]
check('Treffer: 1' in body and f'/mail/index/message/id/{MANUAL}' in body and 'dw-mail-bulk' not in body and 'aistate=manual' in re.search(r'href="([^"]*/mail/index/message/id/\d+[^"]*)"', body).group(1),
      'Not sent to the AI: only that message, with the filter kept in its link, and no check offered for it')
status, body, _ = editor.get(f'/mail/index?mailbox={SBOX}&unread=1&page=2')
check(status == 200 and offered(body)[2] == 55 and 'Seite 2 von 2' in body and 'Treffer: 55' in body and 'die ungeprüften Nachrichten der aktuellen Treffer im Posteingang „Bestand“' in body
      and 'name="unread" value="1"><input type="hidden" name="upto"' in body, 'Filter over two pages: the start covers all 55 hits, not the page')
upto, digest, count = offered(body)
fields = {'mailbox': SBOX, 'unread': '1', 'upto': upto, 'digest': digest}
check(editor.get('/mail/index/bulk')[0] == 405 and editor.post('/mail/index/bulk', fields, token=False)[0] == 403 and reader.post('/mail/index/bulk', fields)[0] == 403
      and foreign.post('/mail/index/bulk', fields)[0] == 404 and admin.post('/mail/index/bulk', fields)[0] == 404 and Session(1701, tenant=2).post('/mail/index/bulk', fields)[0] in (403, 404)
      and 'notice=ai_bulk_changed' in editor.post('/mail/index/bulk', dict(fields, mailbox=''))[2].get('Location', '') and editor.post('/mail/index/bulk', dict(fields, aistate='alle'))[0] == 404
      and editor.post('/mail/index/bulk', dict(fields, unread='ja'))[0] == 404 and editor.post('/mail/index/bulk', dict(fields, upto='x'))[0] == 404
      and editor.post('/mail/index/bulk', dict(fields, digest='x'))[0] == 404 and editor.post('/mail/index/bulk', dict(fields, digest=digest.upper()))[0] == 404
      and editor.post('/mail/index/bulk', {k: v for k, v in fields.items() if k != 'digest'})[0] == 404 and totals() == before,
      'Refused: GET, no token, readers, other tenant, administrator without membership, tenant switch, invalid filters or digests; all inboxes with the selection of one mailbox start nothing')
status, _, headers = editor.post('/mail/index/bulk', dict(fields, digest='0' * 64))
page = editor.get(headers['Location'])[1]
check(status == 302 and 'notice=ai_bulk_changed' in headers['Location'] and totals() == before and 'Die Auswahl hat sich geändert.' in page and offered(page)[2] == 55
      and '<details class="dw-mail-bulk__start" open data-mail-bulk-kind="unchecked">' in page, 'A selection other than shown is not started; the list shows the current one, opened')
# Same number, other messages: one shown message is read meanwhile, one read message unread again.
check(editor.post('/mail/index/read', {'id': SIDS[20]})[0] == 302 and editor.post('/mail/index/unread', {'id': SIDS[0]})[0] == 302, 'Read state changed')
status, _, headers = editor.post('/mail/index/bulk', fields)
page = editor.get(headers['Location'])[1]
check(status == 302 and 'notice=ai_bulk_changed' in headers['Location'] and totals() == before and offered(page)[2] == 55 and offered(page)[1] != digest, 'A swapped selection of the same size is not started')
editor.post('/mail/index/unread', {'id': SIDS[20]})
editor.post('/mail/index/read', {'id': SIDS[0]})
check(offered(editor.get(f'/mail/index?mailbox={SBOX}&unread=1')[1])[:2] == (upto, digest), 'Restored: the same selection and digest again')
status, _, headers = editor.post('/mail/index/bulk', fields)
check(status == 302 and 'notice=ai_bulk' in headers['Location'] and 'unread=1' in headers['Location'] and f'mailbox={SBOX}' in headers['Location'] and totals() == [55, 1, 55], 'Started: 55 queued, the filter kept')
status, _, headers = editor.post('/mail/index/bulk', fields)
check(status == 302 and 'notice=ai_bulk_none' in headers['Location'] and totals() == [55, 1, 55] and 'Keine Nachricht dieser Auswahl ist mehr zu prüfen.' in editor.get(headers['Location'])[1], 'Repeated start: nothing twice')
# Two editors start the rest at the same time on their own connections, each with the selection shown to them: one
# queues, the other finds nothing left.
php(f'$db->update("mailboxuser", ["canwork" => 1], ["mailboxid = ?" => {SBOX}, "userid = ?" => 1702]); echo "null";')
second = Session(1702)
shown = {session: offered(session.get(f'/mail/index?mailbox={SBOX}')[1]) for session in [editor, second]}
answers = []
threads = [threading.Thread(target=lambda session: answers.append(session.post('/mail/index/bulk', {'mailbox': SBOX, 'upto': shown[session][0], 'digest': shown[session][1]})[2]['Location']), args=(session,)) for session in [editor, second]]
for thread in threads:
    thread.start()
for thread in threads:
    thread.join()
php(f'$db->update("mailboxuser", ["canwork" => 0], ["mailboxid = ?" => {SBOX}, "userid = ?" => 1702]); echo "null";')
check(shown[editor][2] == shown[second][2] == 5 and shown[editor][1] != shown[second][1] and sorted(re.search(r'notice=(\w+)', location).group(1) for location in answers) == ['ai_bulk', 'ai_bulk_none']
      and totals() == [60, 2, 60], 'Simultaneous starts of two editors: once: ' + json.dumps(answers))
status, body, _ = editor.get(f'/mail/index?mailbox={SBOX}')
check(not offered(body) and '0 von 60 geprüft · 60 ausstehend · 0 übersprungen · 0 fehlgeschlagen' in body and 'Restliche Prüfung beenden' in body, 'Progress and stop for editors, no start without unchecked messages')
status, body, _ = reader.get(f'/mail/index?mailbox={SBOX}')
check('0 von 60 geprüft' in body and 'Restliche Prüfung beenden' not in body, 'Readers see the progress only')
check('Treffer: 60' in editor.get(f'/mail/index?mailbox={SBOX}&aistate=pending')[1] and 'Treffer: 0' in editor.get(f'/mail/index?mailbox={SBOX}&aistate=unchecked')[1], 'Pending filter counts the queued messages')
body = editor.get(f'/mail/index/message/id/{SIDS[10]}?mailbox={SBOX}&aistate=pending')[1]
check('Für die Prüfung vorhandener Nachrichten vorgemerkt.' in area(body) and 'Jetzt prüfen' in area(body) and 'data-mail-ai=' not in area(body) and 'aistate=pending' in body,
      'Queued message: state, check now, no refresh, the way back keeps the filter')
check('Jetzt prüfen' not in area(reader.get(f'/mail/index/message/id/{SIDS[10]}')[1]) and 'vorgemerkt' in area(reader.get(f'/mail/index/message/id/{SIDS[10]}')[1]), 'Readers see the state only')
seen = re.search(r'name="seen" value="([^"]+)"', area(body)).group(1)
check(re.fullmatch(r'1-queued', seen) and editor.post('/mail/index/analyse', {'id': SIDS[10], 'seen': seen})[0] == 302 and job(SIDS[10])['state'] == 'waiting' and job(SIDS[10])['origin'] == 'manual', 'Check now takes the message out of the queue')
check(editor.get('/mail/index/bulkstop')[0] == 405 and reader.post('/mail/index/bulkstop', {'mailbox': SBOX})[0] == 403 and foreign.post('/mail/index/bulkstop', {'mailbox': SBOX})[0] == 404
      and editor.post('/mail/index/bulkstop', {'mailbox': SBOX}, token=False)[0] == 403 and totals()[2] == 59, 'Stop refused: GET, readers, other tenant, no token')
check(editor.post('/mail/index/readall', {'mailbox': SBOX, 'aistate': 'alle'})[0] == 404, 'Marking read refuses an invalid AI state filter')
english_list = Session(1701, locale='en_US').get(f'/mail/index?mailbox={SBOX}')[1]
check('Check unchecked messages with AI' not in english_list and 'AI check of existing messages' in english_list and '0 of 60 checked · 60 pending' in english_list, 'English progress')
status, _, headers = editor.post('/mail/index/bulkstop', {'mailbox': SBOX, 'unread': '1'})
body = editor.get(headers['Location'])[1]
check(status == 302 and 'notice=ai_bulk_stopped' in headers['Location'] and 'unread=1' in headers['Location'] and totals()[2] == 0 and job(SIDS[10])['state'] == 'waiting'
      and 'Die restliche Prüfung vorhandener Nachrichten ist beendet.' in body and 'Beendet am' in body and '59 übersprungen' in body, 'Stopped: queue dropped, the requested check stays')
status, body, _ = editor.get(f'/mail/index?mailbox={SBOX}&aistate=unchecked')
check('Treffer: 59' in body and 'aistate=unchecked' in re.search(r'href="([^"]*/mail/index/message/id/\d+[^"]*)"', body).group(1) and 'Seite 1 von 2' in body and offered(body)[2] == 59, 'Dropped messages are unchecked again; links keep the filter')
# Browser: the start opened from the list with scope, room and cost note; progress and stop beside it.
editor.post('/mail/index/bulk', {'mailbox': SBOX, 'unread': '1', **dict(zip(['upto', 'digest'], offered(editor.get(f'/mail/index?mailbox={SBOX}&unread=1')[1])))})
view = editor.get(f'/mail/mailbox/view/id/{SBOX}')[1]
check('data-mail-ai-status=' in view and '<strong>KI:</strong>' in view and ' offen' in view, 'The mailbox page shows its members the AI line')
bulk_script = r'''
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');const T=TEXT;
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 let step='start';const load=(action,name)=>new Promise((resolve,reject)=>{step=name||step;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step)),15000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,300)};action()});
 const doc=()=>frame.contentDocument;const overflow=()=>doc().documentElement.scrollWidth>frame.clientWidth+1;const small=frame.clientWidth<768;
 try {
  await load(()=>frame.src='/mail/index?mailbox=SBOX&actor=1701&tenant=1&locale=LOCALE','list');
  const progress=doc().querySelector('[data-mail-bulk-progress=active]');
  check(progress&&progress.textContent.includes(T.progress)&&!overflow(),'Progress');
  const line=doc().querySelector('[data-mail-ai-status]');const lineHead=line&&(line.querySelector('summary')||line);
  check(line&&line.textContent.includes(T.line)&&line.textContent.includes(T.open)&&lineHead.getBoundingClientRect().right<=frame.clientWidth&&(line.tagName!=='DETAILS'||lineHead.getBoundingClientRect().height>=(small?44:24)),'AI line of the inbox');
  const stop=[...doc().querySelectorAll('.dw-mail-bulk button')].find(b=>b.textContent===T.stop);
  check(stop&&stop.getBoundingClientRect().right<=frame.clientWidth&&stop.getBoundingClientRect().height>=(small?36:24),'Stop button');
  const details=doc().querySelector('.dw-mail-bulk__start');const summary=details&&details.querySelector('summary');
  check(details&&!details.open&&summary.textContent.includes(T.offer),'Start closed until opened');
  summary.focus();check(doc().activeElement===summary,'Reachable by keyboard');
  summary.click();
  const start=[...details.querySelectorAll('button')].find(b=>b.textContent===T.start);
  check(details.open&&start&&start.getBoundingClientRect().height>=(small?36:24)&&start.getBoundingClientRect().right<=frame.clientWidth&&details.textContent.includes(T.scope)&&details.textContent.includes(T.cost)&&!overflow(),'Opened: scope, room, cost note and start');
  const select=doc().querySelector('select[name=aistate]');
  check(select&&[...select.options].map(o=>o.textContent).join('|')===T.states,'AI state filter');
  if(location.hash==='#shot')result.style.display='none';
  result.textContent='PASS: progress with stop, start opened with scope, room and cost note, AI state filter';
 } catch (error) { result.textContent='FAIL after '+step+': '+error.message; }
})();
'''
bulk_texts = {'de_DE': {'line': 'KI:', 'open': ' offen', 'progress': '0 von 54 geprüft · 54 ausstehend', 'stop': 'Restliche Prüfung beenden', 'offer': 'Ungeprüfte Nachrichten mit KI prüfen', 'start': 'Prüfung starten (5)',
                        'scope': 'Umfang: alle ungeprüften Nachrichten im Posteingang „Bestand“', 'cost': 'API-Kosten',
                        'states': 'Alle|KI · Noch nicht geprüft|KI · Prüfung ausstehend|KI · Prüfung fehlgeschlagen|KI · Manuell prüfen (nicht an die KI gesendet)|KI · Geprüft'},
              'en_US': {'line': 'AI:', 'open': ' open', 'progress': '0 of 54 checked · 54 pending', 'stop': 'Stop the remaining check', 'offer': 'Check unchecked messages with AI', 'start': 'Start check (5)',
                        'scope': 'Scope: all unchecked messages in the inbox “Bestand”', 'cost': 'API costs', 'states': 'All|AI · Not yet checked|AI · Check pending|AI · Check failed|AI · Check manually (not sent to the AI)|AI · Checked'}}
for locale, text in bulk_texts.items():
    for width in [1280, 390]:
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:1500px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>'
                                         % (width, bulk_script.replace('LOCALE', locale).replace('SBOX', str(SBOX)).replace('TEXT', json.dumps(text))))
        browser = subprocess.run(chromium + ['--virtual-time-budget=20000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-ai-bulk-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=120)
        match = re.search(r'<pre id="result"[^>]*>(.*?)</pre>', browser.stdout, re.S)
        check(match and match.group(1).startswith('PASS:'), f'Bulk browser {locale} {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
        print(f'{locale} {width}px: {match.group(1)}')
        target = shots/f'ai-bulk-{locale[:2]}-{width}.png'
        subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=20000', f'--window-size={width},1500', '--screenshot='+str(target), '--user-data-dir='+str(work/f'chromium-ai-bulk-shot-{locale}-{width}'),
                        address+'/browser.html#shot'], capture_output=True, timeout=120)
        check(target.stat().st_size > 5000, 'Screenshot ' + target.name)
# Daily limit 1 leaves no share for checks of existing messages: the running check shows as paused and stays stoppable,
# no start is offered and a start sent anyway is refused.
limit = lambda value: php(f'$db->update("mailaiaccess", ["dailylimit" => {value}], ["clientid = ?" => 1]); echo "null";')
shown = offered(editor.get(f'/mail/index?mailbox={SBOX}')[1])
limit(1)
status, body, _ = editor.get(f'/mail/index?mailbox={SBOX}')
check(status == 200 and shown and not offered(body) and 'data-mail-bulk-none' not in body and 'dw-mail-bulk__start' not in body
      and 'Pausiert: Das Tageslimit des Unternehmens lässt keine Prüfung vorhandener Nachrichten zu.' in body and 'Restliche Prüfung beenden' in body, 'Daily limit 1: paused, stoppable, no start, said once')
status, _, headers = editor.post('/mail/index/bulk', {'mailbox': SBOX, 'upto': shown[0], 'digest': shown[1]})
check(status == 302 and 'notice=ai_bulk_share' in headers['Location'] and totals()[2] == 54 and 'Es wurde nichts gestartet.' in editor.get(headers['Location'])[1], 'Daily limit 1: a start is refused')
english_list = Session(1701, locale='en_US').get(f'/mail/index?mailbox={SBOX}')[1]
check('Paused: the company' in english_list and 'data-mail-bulk-none' not in english_list, 'English paused state')
paused_script = r'''
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');const T=TEXT;
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 try {
  await new Promise((resolve,reject)=>{const timer=setTimeout(()=>reject(new Error('load')),15000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,300)};frame.src='/mail/index?mailbox=SBOX&actor=1701&tenant=1&locale=LOCALE'});
  const doc=frame.contentDocument;const small=frame.clientWidth<768;
  const progress=doc.querySelector('[data-mail-bulk-progress=active]');
  check(progress&&progress.textContent.includes(T.paused),'Paused progress');
  const stop=[...doc.querySelectorAll('.dw-mail-bulk button')].find(b=>b.textContent===T.stop);
  check(stop&&stop.getBoundingClientRect().right<=frame.clientWidth&&stop.getBoundingClientRect().height>=(small?36:24),'Stop button');
  check(!doc.querySelector('[data-mail-bulk-none]')&&!doc.querySelector('.dw-mail-bulk__start'),'No start and the reason said once');
  check(doc.documentElement.scrollWidth<=frame.clientWidth+1,'No overflow');
  if(location.hash==='#shot')result.style.display='none';
  result.textContent='PASS: paused progress with stop, no start';
 } catch (error) { result.textContent='FAIL: '+error.message; }
})();
'''
paused_texts = {'de_DE': {'paused': 'Pausiert: Das Tageslimit', 'stop': 'Restliche Prüfung beenden'}, 'en_US': {'paused': 'Paused: the company', 'stop': 'Stop the remaining check'}}
for locale, text in paused_texts.items():
    for width in [1280, 390]:
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:1500px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>'
                                         % (width, paused_script.replace('LOCALE', locale).replace('SBOX', str(SBOX)).replace('TEXT', json.dumps(text))))
        browser = subprocess.run(chromium + ['--virtual-time-budget=20000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-ai-paused-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=120)
        match = re.search(r'<pre id="result"[^>]*>(.*?)</pre>', browser.stdout, re.S)
        check(match and match.group(1).startswith('PASS:'), f'Paused browser {locale} {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
        print(f'{locale} {width}px: {match.group(1)}')
        target = shots/f'ai-bulk-paused-{locale[:2]}-{width}.png'
        subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=20000', f'--window-size={width},1500', '--screenshot='+str(target), '--user-data-dir='+str(work/f'chromium-ai-paused-shot-{locale}-{width}'),
                        address+'/browser.html#shot'], capture_output=True, timeout=120)
        check(target.stat().st_size > 5000, 'Screenshot ' + target.name)
limit(50)
check(totals()[2] == 54, 'The browser checks queued nothing more')
editor.post('/mail/index/bulkstop', {'mailbox': SBOX})
check(totals()[2] == 0, 'Stopped again before the setup checks')
# Without a running check, daily limit 1 shows the reason in place of the start.
limit(1)
for session, text in [(editor, 'Mit dem Tageslimit von 1 Prüfung ist keine Prüfung vorhandener Nachrichten möglich'), (Session(1701, locale='en_US'), 'With a daily limit of 1 check, existing messages cannot be checked')]:
    body = session.get(f'/mail/index?mailbox={SBOX}')[1]
    check('data-mail-bulk-none' in body and text in body and not offered(body), 'Daily limit 1 without a running check: the reason instead of the start')
limit(50)
# Headless Chromium: setup page in German and English at 1280/390 px; labelled controls in keyboard order, no overflow. The
# states: first setup (key field, switched on by default, the affected mailbox named), a stored key (activation and limit
# first, the key field folded under "replace key") and a removed key.
setup_script = r"""
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');const T=TEXT;
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 try {
  await new Promise((resolve,reject)=>{const timer=setTimeout(()=>reject(new Error('load')),15000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,300)};frame.src='/admin/ai/index?actor=4&tenant=1&locale=LOCALE'});
  const doc=frame.contentDocument;
  check(doc.documentElement.scrollWidth<=frame.clientWidth+1,'No horizontal overflow');
  check(doc.querySelector('h1,h2')&&doc.body.textContent.includes(T.title),'Title');
  const key=doc.getElementById('dw-ai-key');const replace=doc.querySelector('[data-ai-replace]');const enabled=doc.querySelector('input[name=enabled]');
  check(key&&key.type==='password'&&key.value===''&&doc.querySelector('label[for=dw-ai-key]'),'Key field empty and labelled');
  if(T.state==='stored'){
   check(replace&&!replace.open&&replace.contains(key)&&!key.checkVisibility(),'Stored key: the key field is folded under "replace key"');
   check(doc.querySelector('.dw-ai-access form input:not([type=hidden])')===enabled&&enabled.checked,'Stored key: activation comes first');
   replace.querySelector('summary').click();check(replace.open&&key.checkVisibility()&&key.getBoundingClientRect().width>=Math.min(280,frame.clientWidth-40),'Replace key opens the key field');
  } else check(!replace&&key.getBoundingClientRect().width>=Math.min(280,frame.clientWidth-40)&&doc.querySelector('.dw-ai-access form input:not([type=hidden])')===key,'Key field first');
  if(T.state==='first'){const note=doc.querySelector('[data-ai-first]');check(note&&note.textContent.includes('Info')&&note.getBoundingClientRect().right<=frame.clientWidth+1&&enabled.checked,'First setup: switched on by default, the affected mailbox named');}
  else check(!doc.querySelector('[data-ai-first]'),'No first-setup notice');
  const controls=[...doc.querySelectorAll('.dw-ai-access input:not([type=hidden]),.dw-ai-access button,.dw-ai-access summary')];
  check(controls.length>=4&&controls.every(c=>c.tabIndex>=0&&!c.disabled&&(c.labels&&c.labels.length||c.tagName!=='INPUT')),'Controls reachable by keyboard and labelled');
  key.focus();check(doc.activeElement===key,'Key field focusable');
  check(doc.querySelector('[data-ai-next]').textContent.includes(T.next),'Next step');
  const table=doc.querySelector('.dw-ai-access__usage');check(table&&table.closest('.dw-table-wrap').getBoundingClientRect().right<=frame.clientWidth+1,'Usage table inside the frame');
  result.textContent='PASS';
 } catch (error) { result.textContent='FAIL: '+error.message; }
})();
"""
setup_texts = {'de_DE': {'title': 'Künstliche Intelligenz', 'key': 'API-Schlüssel', 'mailbox': 'Gemeinsames Postfach'}, 'en_US': {'title': 'Artificial intelligence', 'key': 'API key', 'mailbox': 'shared mailbox'}}


def setup_browser(state):
    for locale, text in setup_texts.items():
        text = dict(text, state=state, next=text['mailbox' if state == 'stored' else 'key'])
        for width in [1280, 390]:
            (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:1400px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>'
                                             % (width, setup_script.replace('LOCALE', locale).replace('TEXT', json.dumps(text))))
            browser = subprocess.run(chromium + ['--virtual-time-budget=20000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-ai-setup-{state}-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=120)
            match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
            check(match and match.group(1) == 'PASS', f'Setup page {state} {locale} {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
            target = shots/f'ai-setup-{state}-{locale[:2]}-{width}.png'
            subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{1300 if width > 500 else 2200}', '--screenshot='+str(target),
                                       '--user-data-dir='+str(work/f'chromium-ai-shot-{state}-{width}'), address+f'/admin/ai/index?actor=4&tenant=1&locale={locale}'], capture_output=True, timeout=60)
            check(target.stat().st_size > 5000, 'Screenshot ' + target.name)
            print(f'{locale} {width}px: setup page ({state}) PASS')


# Setup page (admin/ai): only active administrators of their home tenant; explicit POST with the token and the revision of
# the form; the key field stays empty and neither key nor ciphertext reaches the HTML. The connection test is only sent
# where it is refused before any request (no key, too early, stopped): this check runs outside the network namespace.
# The tenant starts without an entry, with a released mailbox and waiting work from before (an earlier version).
php('$db->query("DELETE FROM mailaiaccess WHERE clientid = 1"); echo "null";')
setup = Session(4)
access = lambda: php('echo json_encode($db->fetchRow("SELECT enabled, dailylimit, revision, credential IS NOT NULL AS stored, testresult FROM mailaiaccess WHERE clientid = 1") ?: null);')
ciphertext = lambda: php('echo json_encode((string)$db->fetchOne("SELECT credential FROM mailaiaccess WHERE clientid = 1"));')
revision = lambda body: re.search(r'name="revision" value="(\d+)"', body).group(1)
flash = lambda: setup.get('/admin/ai/index')[1]
status, page, headers = setup.get('/admin/ai/index')
waiting = php("echo json_encode((int)$db->fetchOne(\"SELECT COUNT(*) FROM mailai WHERE clientid = 1 AND state IN ('queued', 'waiting', 'running')\"));")
first = page[page.index('data-ai-first'):page.index('</div>', page.index('data-ai-first'))] if 'data-ai-first' in page else ''
check(status == 200 and 'no-store' in headers.get('Cache-Control', '') and 'data-ai-state="off"' in page and 'data-ai-next="key"' in page and 'name="switch"' not in page and 'Zugang des Betreibers' not in page
      and re.search(r'<input class="dw-input" type="password" id="dw-ai-key" name="key" value=""', page) and 'data-autosave="false"' in page and revision(page) == '0'
      and re.search(r'name="enabled" value="1" checked', page) and 'data-ai-replace' not in page and waiting > 0 and 'Info' in first and f'{waiting} offene Prüfung(en)' in first
      and access() is None, f'First setup: key field, switched on by default, released mailbox and open checks named: {status} {waiting} {first!r} {access()}')
setup_browser('first')
for name, session, path in [('member', editor, '/admin/ai/index'), ('reader', reader, '/admin/ai/index'), ('other tenant', foreign, '/admin/ai/index'), ('tenant switch', Session(4, tenant=2), '/admin/ai/index')]:
    status, body, _ = session.get(path)
    check(status == 403 and 'dw-ai-key' not in body, f'Setup page refused: {name} ({status})')
statuses = [setup.get(path)[0] for path in ['/admin/ai/save', '/admin/ai/test', '/admin/ai/remove', '/admin/ai/nothing']]
check(statuses == [405, 405, 405, 405] and setup.post('/admin/ai/nothing', {})[0] == 404 and setup.post('/admin/ai/index', {})[0] == 405, f'Changes by POST only; unknown actions refused: {statuses}')
key = 'fake-flow-' + os.urandom(16).hex()
check(setup.post('/admin/ai/save', {'revision': 0, 'key': key, 'enabled': '1', 'dailylimit': '20'}, token=False)[0] == 403 and access() is None, 'No token, no change')
check(editor.post('/admin/ai/save', {'revision': 0, 'key': key, 'enabled': '1', 'dailylimit': '20'})[0] == 403 and access() is None, 'Members cannot save')
php('$db->update("user", ["admin" => 0], ["id = ?" => 4]); echo "null";')
check(setup.get('/admin/ai/index')[0] == 403 and setup.post('/admin/ai/save', {'revision': 0, 'key': key, 'enabled': '1', 'dailylimit': '20'})[0] == 403 and access() is None,
      'Administrator rights revoked in the database: refused despite the session')
php('$db->update("user", ["admin" => 1], ["id = ?" => 4]); echo "null";')
check(setup.post('/admin/ai/save', {'revision': 0, 'key': 'kurz', 'enabled': '1', 'dailylimit': '20'})[0] == 302 and access() is None and 'kein gültiger API-Schlüssel' in flash(), 'Invalid key refused')
check(setup.post('/admin/ai/save', {'revision': 0, 'key': key, 'enabled': '1', 'dailylimit': '9999'})[0] == 302 and access() is None, 'Limit outside 1-5000 refused')
status, _, headers = setup.post('/admin/ai/save', {'revision': 0, 'key': key, 'enabled': '1', 'dailylimit': '20', 'clientid': '2'})
check(status == 302 and re.search(r'/admin/ai(/index)?$', headers['Location'])
      and access() == {'enabled': '1', 'dailylimit': '20', 'revision': '1', 'stored': '1', 'testresult': None} and mode() == 'off'
      and php("echo json_encode((int)$db->fetchOne(\"SELECT COUNT(*) FROM mailai WHERE clientid = 1 AND state IN ('waiting', 'running')\"));") == 0
      and php('echo json_encode($db->fetchOne("SELECT COUNT(*) FROM mailaiaccess WHERE clientid = 2"));') == '0', 'Set up without a further confirmation: key stored, mailbox off, waiting work dropped, foreign ids ignored')
cipher = ciphertext()
page = flash()
check('Gespeichert.' in page and 'data-ai-next="mailbox"' in page and 'Gespeichert (verschlüsselt)' in page and 'name="switch"' not in page and revision(page) == '1' and 'data-ai-first' not in page
      and re.search(r'<details class="dw-ai-access__more" data-ai-replace>\s*<summary>Schlüssel ersetzen</summary>', page) and re.search(r'name="key" value=""', page)
      and key not in page and cipher not in page and cipher[:24] not in page and 'Zugang eingerichtet' in page, 'Stored: state, next step, key folded under "replace key", log')
setup_browser('stored')
check(setup.post('/admin/ai/save', {'revision': 0, 'key': '', 'enabled': '0', 'dailylimit': '20'})[0] == 302 and access()['enabled'] == '1' and 'inzwischen geändert' in flash(), 'Stale form refused')
ini = work/'configs/mail.ini'
original = ini.read_text()


def refused_test(revision_value, expected):
    # Guard: a test is posted only where the service refuses it before any request (no key, too early or stopped).
    row = php('echo json_encode($db->fetchRow("SELECT credential IS NULL AS none, tested > UTC_TIMESTAMP() - INTERVAL 20 SECOND AS recent FROM mailaiaccess WHERE clientid = 1"));')
    if not (row['none'] == '1' or row['recent'] == '1' or '[ai]\nenabled = 0\n' in ini.read_text()):
        raise RuntimeError('A connection test would leave the machine; refused by the test itself')
    status, _, headers = setup.post('/admin/ai/test', {'revision': revision_value})
    check(status == 302 and re.search(r'/admin/ai(/index)?$', headers['Location']) and expected in flash(), f'Test refused: {expected}')


php('$db->update("mailaiaccess", ["tested" => gmdate("Y-m-d H:i:s"), "testresult" => "ok"], ["clientid = ?" => 1]); echo "null";')
refused_test(1, 'Bitte einen Moment warten')
check(access()['testresult'] == 'ok', 'An early repeat keeps the last result')
page = setup.get('/admin/ai/index')[1]
check(re.search(r'data-ai-test>Modell erreichbar · \d{4}-\d\d-\d\d \d\d:\d\d UTC<', page), 'Last test result shown')
# Own access on: the mailbox page shows its own setting, no pointer.
body = setup.get(f'/mail/mailbox/view/id/{box}')[1]
check('id="mail-ai-setup"' not in body and 'Nur auf Anfrage' in body, 'Own access on: the mailbox offers its own setting')
# Stop by the operator: the page tells it, the test is refused.
ini.write_text(original.replace('[ai]\nenabled = 1\n', '[ai]\nenabled = 0\n'))
page = setup.get('/admin/ai/index')[1]
check('data-ai-state="stopped"' in page and 'Vom Betreiber angehalten' in page and re.search(r'<button type="submit" class="dw-btn" disabled', page), 'Stopped: shown, test button off')
php('$db->update("mailaiaccess", ["tested" => null], ["clientid = ?" => 1]); echo "null";')
refused_test(1, 'ein Test ist nicht möglich')
ini.write_text(original)
# Off, then removed: no fallback to the operator's release; the mailbox points administrators to the setup page.
check(setup.post('/admin/ai/save', {'revision': 1, 'key': '', 'dailylimit': '20'})[0] == 302 and access()['enabled'] == '0' and access()['stored'] == '1', 'Switched off, key kept')
check(setup.post('/admin/ai/remove', {'revision': 2})[0] == 302 and access()['stored'] == '1' and 'Bitte das Entfernen bestätigen' in flash(), 'Removal needs the confirmation')
check(setup.post('/admin/ai/remove', {'revision': 2, 'confirm': '1'})[0] == 302 and access()['stored'] == '0' and 'Der Schlüssel wurde entfernt' in flash(), 'Removed')
page = setup.get('/admin/ai/index')[1]
check('data-ai-next="key"' in page and 'name="switch"' not in page and 'data-ai-test' not in page and 'Schlüssel entfernt' in page and cipher not in page, 'Removed: own access without key, no operator fallback')
refused_test(3, 'Es ist kein eigener Schlüssel gespeichert')
body = setup.get(f'/mail/mailbox/view/id/{box}')[1]
check('id="mail-ai-setup"' in body and re.search(r'href="[^"]*/admin/ai(/index)?"', body) and 'KI einrichten' in body, 'Mailbox points to the setup page')
check('id="mail-ai-setup"' not in editor.get(f'/mail/mailbox/view/id/{box}')[1], 'No pointer for members')
check(key not in php('echo json_encode([$db->fetchAll("SELECT * FROM mailaiaccess"), $db->fetchAll("SELECT * FROM mailaiaccesslog")]);').__repr__(), 'Key not in the database')

nav = php('''$ids = function (int $user, int $client, int $admin): array { mailActor($user, $client, $admin);
	return array_merge(...array_map(fn(array $group) => array_column($group['items'], 'id'), (new Admin_Service_Navigation())->groups())); };
echo json_encode([in_array('ai', $ids(4, 1, 1), true), in_array('ai', $ids(4, 2, 1), true), in_array('ai', $ids(1701, 1, 0), true)]);''')
check(nav == [True, False, False], f'Navigation: setup page for administrators of their home tenant only: {nav}')
setup_browser('removed')

export = os.environ.get('DEWAWI_MAIL_SCREENSHOTS')
if export:
    shutil.copytree(shots, export, dirs_exist_ok=True)
print(f'PASS: {checks} AI hint HTTP, CSRF, rights and browser checks')
