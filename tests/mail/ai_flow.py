"""AI hints over loopback HTTP with the real ACL and CSRF plugins: list tags and filters, the hint area of a message, checks
requested only by POST with the CSRF token and only by editors, no content for readers of other tenants or administrators
without membership, the bounded refresh without read-state changes, marking read with AI filters, the mailbox setting with
its confirmation and log; then headless Chromium in German and English at 1280/390 px and screenshots. No model is called:
results are synthetic rows."""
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
    result = subprocess.run(['php'], input='<?php require ' + json.dumps(str(root/'tests/mail/bootstrap.php')) + '; $db = Mail_Model_Database::adapter(); ' + code,
                            capture_output=True, text=True, env=dict(os.environ, DEWAWI_MAIL_TEST=str(work)), timeout=60)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)
    return json.loads(result.stdout or 'null')


# 1701 edits, 1702 only reads, 1703 belongs to tenant 2; 4 administrates tenant 1 without membership.
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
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
		'requestedby' => 1701, 'created' => $now, 'requested' => $now]);
};
$job($ids['Ausfall Kühlanlage'], ['state' => 'done', 'category' => 'Service', 'priority' => 'dringend', 'reply' => 'ja', 'summary' => 'Die Kühlanlage im Lager ist ausgefallen; der Kunde bittet um einen schnellen Rückruf.',
	'nextstep' => 'Techniker informieren und zurückrufen', 'deadline' => 'heute bis 14 Uhr', 'model' => 'claude-haiku-5-5', 'version' => 1, 'inputtokens' => 900, 'outputtokens' => 80, 'finished' => $now]);
$job($ids['Newsletter Dezember'], ['state' => 'done', 'category' => 'Werbung', 'priority' => 'normal', 'reply' => 'nein', 'summary' => 'Monatlicher Newsletter mit Angeboten.', 'nextstep' => '', 'finished' => $now]);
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
      and 'Techniker informieren' in hint and 'Rückmeldung nötig' in hint and 'Dringend' in hint and 'claude' not in hint and '900' not in hint, 'Result shown with the check notice')
hint = area(editor.get(f'/mail/index/message/id/{FAILED}')[1])
check('fehlgeschlagen' in hint and 'Erneut versuchen' in hint and 'zusätzliche Kosten' in hint and 'name="retry" value="1"' in hint, 'Unclear failure: retry with the cost note')
hint = area(editor.get(f'/mail/index/message/id/{MANUAL}')[1])
check('Bitte manuell prüfen.' in hint and 'Zugangsdaten' in hint and '<button' not in hint, 'Manual check without transfer')
hint = area(editor.get(f'/mail/index/message/id/{NONE}?aiurgent=1')[1])
check('Mit KI prüfen' in hint and 'an Anthropic übermittelt' in hint and 'name="aiurgent" value="1"' in hint, 'Request offered with the list context')
check(area(reader.get(f'/mail/index/message/id/{NONE}')[1]) == '' and '<button' not in area(reader.get(f'/mail/index/message/id/{FAILED}')[1])
      and 'Die Kühlanlage' in area(reader.get(f'/mail/index/message/id/{URGENT}')[1]), 'Readers: results without actions')

# Requests: POST with token, editors only; a repeated click costs nothing.
check(editor.get(f'/mail/index/analyse?id={NONE}')[0] == 405 and job(NONE) is None, 'GET refused')
check(editor.post('/mail/index/analyse', {'id': NONE}, token=False)[0] == 403 and job(NONE) is None, 'No token, no request')
check(reader.post('/mail/index/analyse', {'id': NONE})[0] == 403 and foreign.post('/mail/index/analyse', {'id': NONE})[0] == 404 and admin.post('/mail/index/analyse', {'id': NONE})[0] == 404
      and job(NONE) is None, 'Readers, other tenants and administrators without membership cannot request')
check(editor.post('/mail/index/analyse', {'id': 'x'})[0] == 404, 'Manipulated id refused')
before = reads()
status, _, headers = editor.post('/mail/index/analyse', {'id': NONE, 'aiurgent': '1'})
check(status == 302 and f'/message/id/{NONE}' in headers['Location'] and 'aiurgent=1' in headers['Location'] and job(NONE)['state'] == 'waiting' and job(NONE)['requestedby'] == '1701', 'Requested, back to the message')
check(editor.post('/mail/index/analyse', {'id': NONE})[0] == 302 and job(NONE)['generation'] == '1', 'Second click: nothing new')
check(editor.post('/mail/index/analyse', {'id': FAILED})[0] == 302 and php(f'echo json_encode($db->fetchOne("SELECT state FROM mailai WHERE mailmessageid = {FAILED}"));') == 'failed', 'A failed check needs the retry button')
check(editor.post('/mail/index/analyse', {'id': FAILED, 'retry': '1'})[0] == 302 and job(FAILED)['state'] == 'waiting' and job(FAILED)['generation'] == '2', 'Retried as a new generation')
# Refresh: the hint area only, no layout, no read state; members only.
status, body, headers = editor.get(f'/mail/index/hint/id/{NONE}?aiurgent=1')
check(status == 200 and body.strip().startswith('<section') and 'data-mail-ai=' in body and 'vorgemerkt' in body and '<html' not in body and 'no-store' in headers.get('Cache-Control', ''), 'Refresh returns the area only')
check(reader.get(f'/mail/index/hint/id/{NONE}')[0] == 200 and foreign.get(f'/mail/index/hint/id/{NONE}')[0] == 404 and admin.get(f'/mail/index/hint/id/{NONE}')[0] == 404, 'Refresh for members only')
check(editor.post(f'/mail/index/hint/id/{NONE}', {})[0] in (403, 405) and reads() == before, 'Refresh changes no read state')
php(f"$db->update('mailai', ['state' => 'done', 'category' => 'Angebotsanfrage', 'priority' => 'normal', 'reply' => 'ja', 'summary' => 'Anfrage nach Preis und Lieferzeit.', 'finished' => gmdate('Y-m-d H:i:s')], ['mailmessageid = ?' => {NONE}]); echo 'null';")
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
  urgent.click();
  await load(()=>doc().querySelector('.dw-mail-filter button[type=submit]').click(),'filter');
  check(doc().querySelectorAll('tbody tr').length===1&&doc().querySelector('tbody tr').textContent.includes('Ausfall')&&!overflow(),'Filtered to the urgent message');
  await load(()=>doc().querySelector('tbody tr a').click(),'message');
  const area=doc().querySelector('#mail-ai');
  check(area&&area.textContent.includes(T.check)&&area.textContent.includes('Kühlanlage')&&area.getBoundingClientRect().width<=frame.clientWidth&&!overflow(),'Hint area with the check notice');
  await load(()=>frame.src='/mail/index/message/id/NEWID?actor=1701&tenant=1&locale=LOCALE','other message');
  const button=[...doc().querySelectorAll('#mail-ai button')].find(b=>b.textContent===T.request);
  check(button&&button.getBoundingClientRect().height>=(small?36:24)&&!overflow(),'Request button');
  await load(()=>button.click(),'request');
  check(doc().querySelector('#mail-ai[data-mail-ai]')&&doc().querySelector('#mail-ai').textContent.includes(T.waiting),'Waiting, refreshed in the background');
  await new Promise(resolve=>setTimeout(resolve,200000));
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
        browser = subprocess.run(chromium + ['--virtual-time-budget=400000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-ai-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=240)
        match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
        check(match and match.group(1).startswith('PASS:'), f'Browser {locale} {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
        outcome, refreshed = match.group(1).split('|')
        refreshed = int(refreshed)
        check(refreshed == 24 and job(fresh)['state'] == 'waiting', f'Bounded refresh: {refreshed} requests')
        print(f'{locale} {width}px: {outcome} ({refreshed} refreshes)')
        query = f'actor=1701&tenant=1&locale={locale}'
        for name, path in [('ai-list', f'/mail/index?mailbox={box}&{query}'), ('ai-message', f'/mail/index/message/id/{URGENT}?{query}'), ('ai-request', f'/mail/index/message/id/{fresh}?{query}'),
                           ('ai-manual', f'/mail/index/message/id/{MANUAL}?{query}'), ('ai-setting', f'/mail/mailbox/view/id/{box}?actor=4&tenant=1&locale={locale}&notice=ai_manual')]:
            target = shots/f'{name}-{locale[:2]}-{width}.png'
            subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{(1000 if width > 500 else 1600) * (2 if name == "ai-setting" else 1)}', '--screenshot='+str(target),
                                       '--user-data-dir='+str(work/f'chromium-ai-shot-{width}'), address+path], capture_output=True, timeout=60)
            check(target.stat().st_size > 5000, 'Screenshot ' + target.name)
export = os.environ.get('DEWAWI_MAIL_SCREENSHOTS')
if export:
    shutil.copytree(shots, export, dirs_exist_ok=True)
print(f'PASS: {checks} AI hint HTTP, CSRF, rights and browser checks')
