"""Reply suggestions ("Antwort vorschlagen") and the tenant's reply guidelines over loopback HTTP with the real ACL and CSRF
plugins, then headless Chromium in German and English at 1280/390 px with screenshots: request in a tone, the worker writes
it with a stand-in model, the text is shown only to its user, escaped, and taken into a reply draft that opens in the
editor; a second click, an old form or a second window starts no further call and puts nothing in twice; with a reply and
a reply-to-all draft open the user chooses (recipients shown); changed guidelines or a withdrawn send right hide it;
a colleague who may send is told by name of a suggestion on the same basis and asks for an own one only explicitly;
replies prepared without a request once the company and the mailbox switch it on (only their administrators, by POST with
token; other forms never switch it), shown as being prepared on the page and in the list, ready on opening;
nothing is sent. Refused: GET, no token, readers, other tenants, unknown operations; guidelines only by administrators, a
stale form changes nothing. No model is called and nothing reaches a network."""
from pathlib import Path
import html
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


# 3411 edits and sends from "Service", 3412 reads it, 3413 belongs to tenant 2; actor 4 administrates tenant 1. Tenant 1 has
# its own AI access (a sealed synthetic key that is never sent).
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 50, ?, ?, ?, 4)'
	. ' ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = 50, credential = COALESCE(credential, VALUES(credential)), modified = VALUES(modified)',
	[DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'fake-suggest-flow-' . bin2hex(random_bytes(12))), $now, $now]);
foreach ([3411 => 1, 3412 => 1, 3413 => 2] as $user => $client) $db->insert('user', ['id' => $user, 'name' => 'Person ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Service', 'address' => 'service@suggest-flow.test', 'type' => 'shared', 'aimode' => 'manual', 'created' => $now, 'sendmode' => 'own',
	'sendaddress' => 'service@suggest-flow.test', 'sendername' => 'Service Firma', 'sendsignature' => '<p>Ihr Service</p>', 'smtphost' => 'mail.test', 'smtpport' => 465, 'smtpsecure' => 'ssl', 'smtpauth' => 1,
	'smtpuser' => 'service@suggest-flow.test', 'imaphost' => 'mail.test', 'imapport' => 993, 'imapsecurity' => 'tls', 'imapuser' => 'service@suggest-flow.test', 'credentialsource' => 'imap', 'syncenabled' => 1, 'syncstatus' => 'ok',
	'lastsuccess' => $now, 'foldersync' => $now]);
$box = (int)$db->lastInsertId();
$db->update('mailbox', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'mailbox', $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$box]), 'synthetic-flow')], ['id = ?' => $box]);
foreach ([3411 => [1, 1], 3412 => [0, 0]] as $user => [$canWork, $canSend]) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => $user, 'canwork' => $canWork, 'cansend' => $canSend, 'created' => $now]);
$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $box, 'name' => 'INBOX', 'role' => 'inbox', 'pathdelimiter' => '/', 'uidvalidity' => 7, 'uidnext' => 900, 'servercount' => 1, 'pendingcount' => 0,
	'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
$raw = "From: Kunde West <einkauf@kunde-west.test>\r\nTo: <service@suggest-flow.test>\r\nSubject: Wartung Kühlzelle\r\nMessage-ID: <suggest-flow-1@kunde-west.test>\r\nDate: " . gmdate('D, d M Y H:i:s +0000', time() - 7200)
	. "\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nGuten Tag,\r\nwann können Sie die jährliche Wartung unserer Kühlzelle durchführen? Bitte nennen Sie auch die Kosten.\r\nViele Grüße\r\nKunde West\r\n";
$message = (new Mail_Service_Import($db))->import(1, $box, $raw, ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => 501, 'arrival' => true, 'seen' => false])['id'];
echo json_encode(['box' => $box, 'message' => $message]);
''')
BOX, MESSAGE = seed['box'], seed['message']
REPLY = 'Guten Tag,\n\nvielen Dank für Ihre Anfrage. Die Wartung können wir am [Datum] durchführen; die Kosten nennen wir Ihnen mit [Preis]. <b>Danke</b>\n\nMit freundlichen Grüßen'
suggestion = lambda: php(f"echo json_encode($db->fetchRow('SELECT state, tone, guideline, text, draftid FROM mailsuggest WHERE mailmessageid = {MESSAGE} AND userid = 3411') ?: null);")
count = lambda table: php(f"echo json_encode((int)$db->fetchOne('SELECT COUNT(*) FROM {table}'));")
# The worker with a stand-in model; everything it received is returned without the instruction's guideline text checks.
worker = r'''
final class FlowProvider implements DEEC_Ai_Provider
{
	public array $sent = [];
	public function structured(string $instruction, string $content, array $schema, int $maxTokens): array
	{
		$this->sent[] = ['guideline' => str_contains($instruction, 'Wir siezen immer.'), 'short' => str_contains($instruction, 'höchstens drei Sätze'), 'mail' => str_contains($content, 'jährliche Wartung')];
		return ['status' => 'ok', 'data' => ['reply' => REPLY_TEXT, 'missing' => 'Termin und Preis eintragen'], 'usage' => ['input' => 500, 'output' => 90]];
	}
	public function model(): string { return Mail_Service_Ai::MODEL; }
}
$provider = new FlowProvider();
$result = (new Mail_Service_AiWorker($db))->run(static fn(int $client, array $access): ?DEEC_Ai_Provider => $client === 1 ? $provider : null);
echo json_encode(['result' => $result['suggested'], 'sent' => $provider->sent]);
'''.replace('REPLY_TEXT', json.dumps(REPLY, ensure_ascii=False))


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


editor, reader, foreign, admin = Session(3411), Session(3412), Session(3413, tenant=2), Session(4)
DRAFTS, SENDS = count('maildraft'), count('mailsend')
# The hidden fields and choices of a form of the suggestion section, as a browser would send them.
fields = lambda body, op: dict(re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', (re.search(r'<form[^>]*>(?:(?!</form>).)*name="op" value="%s".*?</form>' % op, body, re.S) or [''])[0]))
choices = lambda body: re.findall(r'<input type="radio" name="target" value="([^"]+)"', body)
location = lambda answer: answer[2].get('Location') or ''
page = lambda session: session.get(f'/mail/index/message/id/{MESSAGE}')[1]
section = lambda body: (re.search(r'<section class="dw-mail-reply-suggest".*?</section>', body, re.S) or [''])[0]

# --- Refusals -------------------------------------------------------------------------------------------------------------
status, _, headers = editor.get('/mail/index/suggest')
check(status == 404, f'GET without a message: not found ({status})')
check(editor.post('/mail/index/suggest', {'id': MESSAGE, 'op': 'request', 'tone': 'standard'}, token=False)[0] == 403 and suggestion() is None, 'No token: nothing stored')
check(reader.post('/mail/index/suggest', {'id': MESSAGE, 'op': 'request', 'tone': 'standard'})[0] == 403 and 'id="mail-reply-suggest"' not in page(reader) and suggestion() is None,
      'Readers neither see nor request a suggestion')
check(foreign.post('/mail/index/suggest', {'id': MESSAGE, 'op': 'request', 'tone': 'standard'})[0] in (403, 404) and suggestion() is None, 'Other tenant refused')
check(editor.post('/mail/index/suggest', {'id': MESSAGE, 'op': 'send', 'tone': 'standard'})[0] == 404 and editor.post('/mail/index/suggest', {'id': MESSAGE, 'op': 'request', 'tone': 'laut'})[0] == 404
      and suggestion() is None, 'Unknown operation or tone: refused')
check('notice=suggest_changed' in location(editor.post('/mail/index/suggest', {'id': MESSAGE, 'op': 'take', 'generation': 0, 'target': 'new'})) and suggestion() is None and count('maildraft') == DRAFTS,
      'Nothing to take: back to the message, nothing written')
body = section(page(editor))
check('Antwort vorschlagen' in body and 'name="tone"' in body and 'Zählt als eine KI-Anfrage des Tageslimits' in body and 'In Antwortentwurf übernehmen' not in body and 'name="generation" value="0"' in body,
      'Offered with tone, cost note and the generation shown')

# The open view offers the editor's reply also for an urgent matter that waits for it, not only in the section of replies.
php(f"$row = $db->fetchRow('SELECT mailboxid, rawsha256 FROM mailmessage WHERE id = {MESSAGE}'); $now = gmdate('Y-m-d H:i:s'); $db->insert('mailai', ['clientid' => 1, 'mailboxid' => (int)$row['mailboxid'],"
    f" 'mailmessageid' => {MESSAGE}, 'rawsha256' => $row['rawsha256'], 'origin' => 'manual', 'requestedby' => 3411, 'state' => 'done', 'category' => 'Service', 'priority' => 'dringend', 'reply' => 'ja',"
    " 'summary' => 'Fragt nach Termin und Kosten der Wartung.', 'deadline' => null, 'created' => $now, 'requested' => $now, 'finished' => $now, 'checked' => $now]); echo 'null';")
listing = editor.get(f'/mail/index?mailbox={BOX}&view=open')[1]
check('dw-mail-list__section--urgent' in listing and f'kind=reply&amp;source={MESSAGE}' in listing and 'kind=reply' not in reader.get(f'/mail/index?mailbox={BOX}&view=open')[1],
      'Open view: an urgent matter waiting for a reply offers Antworten to the editor, not to readers')

# --- Guidelines by the administrator ---------------------------------------------------------------------------------------
status, _, headers = admin.get('/admin/ai/guideline')
check(status == 405 and headers.get('Allow') == 'POST', 'Guidelines: GET refused')
refused = [admin.post('/admin/ai/guideline', {'version': 0, 'text': 'x'}, token=False)[0], editor.post('/admin/ai/guideline', {'version': 0, 'text': 'x'})[0]]
check(refused == [403, 403] and count('mailguideline') == 0, f'Guidelines: no token, no administrator, nothing stored: {refused}')
check(admin.post('/admin/ai/guideline', {'version': 0, 'text': 'Wir siezen immer.\nWartungstermine nur nach Rücksprache mit der Technik.'})[0] == 302, 'Guidelines saved')
admin_page = admin.get('/admin/ai/index')[1]
check('Antwortleitlinien wurden als neue Version gespeichert' in admin_page and 'data-ai-guideline="1"' in admin_page and 'Gültig ist Version 1' in admin_page and 'Wir siezen immer.' in admin_page
      and 'Antwortleitlinien geändert' in admin_page, 'Version 1 in effect, in the log')
check(admin.post('/admin/ai/guideline', {'version': 0, 'text': 'Veraltet'})[0] == 302 and 'inzwischen von jemand anderem geändert' in admin.get('/admin/ai/index')[1] and count('mailguideline') == 1,
      'A stale form changes nothing')

# --- Request, worker, take ------------------------------------------------------------------------------------------------
# Before the request: exactly what goes to the provider (the mail alone here) and the note, in both languages.
sends = {lang: re.search(r'data-mail-reply-suggest-sends="(\d+)">([^<]*)<', editor.get(f'/mail/index/message/id/{MESSAGE}?locale={lang}')[1]) for lang in ['de_DE', 'en_US']}
check(sends['de_DE'] and sends['de_DE'].group(1) == '0' and html.unescape(sends['de_DE'].group(2)).startswith('An den KI-Anbieter gehen nur diese Mail (ohne Zitate) und Ihr Hinweis')
      and sends['en_US'] and html.unescape(sends['en_US'].group(2)).startswith('Only this message (without quotes) and your note go to the AI provider'),
      f'What goes to the provider is named before the request: {[m and m.group(2) for m in sends.values()]}')
editor.get(f'/mail/index/message/id/{MESSAGE}?locale=de_DE')
# The form as the page shows it: it names the suggestion (generation) and the state shown (shown).
ask = fields(section(page(editor)), 'request')
check(ask.get('generation') == '0' and re.fullmatch(r'[0-9a-f]{64}', ask.get('shown', '')), f'The request form names the state shown: {ask}')
ask = {name: ask[name] for name in ('id', 'op', 'generation', 'shown')}
answer = editor.post('/mail/index/suggest', dict(ask, tone='short', mailbox=BOX))
check(answer[0] == 302 and 'notice=suggest_requested' in location(answer) and f'mailbox={BOX}' in location(answer) and suggestion()['state'] == 'queued' and suggestion()['guideline'] == '1',
      'Requested with the list context kept: ' + location(answer))
check('notice=suggest_pending' in location(editor.post('/mail/index/suggest', dict(ask, tone='formal'))) and suggestion()['tone'] == 'short', 'A second click changes nothing')
body = page(editor)
check('Antwortvorschlag angefordert' not in body and 'ist angefordert und wird gleich geschrieben' in section(body) and 'data-mail-reply-suggest-poll' in section(body) and 'Aktualisieren' in section(body) and 'name="tone"' not in section(body), 'Pending: no second request offered')
run = php(worker)
check(run['result']['calls'] == 1 and run['result']['done'] == 1 and run['sent'] == [{'guideline': True, 'short': True, 'mail': True}], f'Written by the worker: {run}')
body = section(page(editor))
check('vielen Dank für Ihre Anfrage' in body and '&lt;b&gt;Danke&lt;/b&gt;' in body and '<b>Danke</b>' not in body and 'Termin und Preis eintragen' in body and 'Version 1' in body
      and 'In Antwortentwurf übernehmen' in body and 'Neuen Vorschlag schreiben' in body, 'Shown escaped with what is missing and the guideline version')
check('id="mail-reply-suggest"' not in page(reader) and 'vielen Dank für Ihre Anfrage' not in page(reader), 'Readers see nothing of it')
# An old window that showed no suggestion yet asks again: nothing new is requested, no call follows.
check('notice=suggest_changed' in location(editor.post('/mail/index/suggest', dict(ask, tone='standard'))) and suggestion()['state'] == 'done'
      and php(worker)['result']['calls'] == 0, 'An old form renews nothing; the next run makes no call')
take = fields(body, 'take')
check(take.get('generation') == '1' and take.get('target') == 'new', f'The take form names the suggestion shown and a new draft: {take}')
answer = editor.post('/mail/index/suggest', take)
draft = int(re.search(r'/mail/compose/edit/id/(\d+)$', location(answer)).group(1)) if re.search(r'/mail/compose/edit/id/(\d+)$', location(answer)) else 0
stored = php(f"echo json_encode($db->fetchRow('SELECT userid, kind, sourceid, recipients, cc, bcc, body FROM maildraft WHERE id = {draft}') ?: null);")
check(answer[0] == 302 and stored and stored['kind'] == 'reply' and stored['userid'] == '3411' and stored['recipients'] == 'einkauf@kunde-west.test' and stored['cc'] == '' and stored['bcc'] == ''
      and stored['body'].startswith('<p>Guten Tag,</p><p>vielen Dank') and stored['body'].count('Ihr Service') == 1 and suggestion()['draftid'] == str(draft) and count('mailsend') == SENDS,
      'Taken into a new reply draft (signature once), opened in the editor, nothing sent')
again = editor.post('/mail/index/suggest', take)
check(location(again) == location(answer) and count('maildraft') == DRAFTS + 1 and php(f"echo json_encode($db->fetchOne('SELECT body FROM maildraft WHERE id = {draft}'));") == stored['body'],
      'A second click (or a second window) opens the same draft: no second draft, no text twice')
status, editor_page, _ = editor.get(location(answer))
check(status == 200 and 'vielen Dank für Ihre Anfrage' in editor_page and 'einkauf@kunde-west.test' in editor_page, 'The editor shows the draft with the suggestion')
body = section(page(editor))
check('Der Vorschlag steht bereits im Antwortentwurf.' in body and 'Entwurf öffnen' in body and f'/mail/compose/edit/id/{draft}' in body and 'name="op" value="take"' not in body, 'The message offers to open the draft')

# --- A new suggestion with a reply and a reply-to-all draft open: the user chooses ------------------------------------------
php(f"mailActor(3411, 1); $all = (new Mail_Service_Compose())->save(0, 0, ['kind' => 'replyall', 'sourceid' => {MESSAGE}, 'identity' => 'mailbox:{BOX}', 'recipients' => 'einkauf@kunde-west.test, technik@kunde-west.test',"
    " 'subject' => 'Re: Wartung', 'body' => '<p>An alle.</p>']); $db->update('maildraft', ['modified' => gmdate('Y-m-d H:i:s', time() + 60)], ['id = ?' => $all['id']]); echo json_encode($all);")
check('notice=suggest_requested' in location(editor.post('/mail/index/suggest', dict(fields(body, 'request'), tone='standard'))) and php(worker)['result']['done'] == 1, 'Renewed only on request')
body = section(page(editor))
keys = choices(body)
check(len(keys) == 3 and keys[-1] == 'another' and 'In welchen Entwurf?' in body and 'Antwort an alle: einkauf@kunde-west.test, technik@kunde-west.test' in body
      and 'Antwortentwurf an einkauf@kunde-west.test' in body and 'required' in body, f'Both drafts offered with their recipients, none chosen: {keys}')
# The reply draft still begins with the earlier suggestion exactly as it was put in: the page says it is replaced there.
check('data-mail-reply-suggest-replace="exact"' in body and 'die frühere Fassung dieses Vorschlags' in body, 'The replacement of the unchanged earlier suggestion is announced')
take = fields(body, 'take')
check('notice=suggest_choose' in location(editor.post('/mail/index/suggest', take)) and suggestion()['draftid'] is None, 'Without a choice nothing is taken')
reply_key = [key for key in keys if key.startswith(f'{draft}:')][0]
answer = editor.post('/mail/index/suggest', dict(take, target=reply_key))
check(location(answer).endswith(f'/mail/compose/edit/id/{draft}') and php(f"echo json_encode($db->fetchOne('SELECT body FROM maildraft WHERE kind = \\'replyall\\' AND sourceid = {MESSAGE}'));") == '<p>An alle.</p>'
      and count('maildraft') == DRAFTS + 2 and count('mailsend') == SENDS, 'Into the chosen reply draft; the reply-to-all draft untouched')
check(location(editor.post('/mail/index/suggest', dict(take, target=reply_key))).endswith(f'/mail/compose/edit/id/{draft}'), 'The same form again leads to the draft')
check(php(f"echo json_encode(substr_count($db->fetchOne('SELECT body FROM maildraft WHERE id = {draft}'), 'vielen Dank für Ihre Anfrage'));") == 1
      and php(f"echo json_encode(substr_count($db->fetchOne('SELECT body FROM maildraft WHERE id = {draft}'), 'Ihr Service'));") == 1,
      'The new suggestion replaced the unchanged earlier one (not put in twice), the signature stays once')

# --- Browser: German and English, desktop and phone -------------------------------------------------------------------------
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']


def framed(name, path, width, element, open_details=False):
    """A screenshot with the element scrolled into view (details opened as a click would), checked for overflow."""
    frame = work/'browser.html'
    frame.write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{border:0;display:block}</style><iframe id="f" style="width:%dpx;height:100vh" src="%s"></iframe>'
                     '<script>document.getElementById("f").onload=function(){const d=this.contentDocument;const o=d.querySelector(%s);if(!o){document.title="MISSING";return}'
                     '%so.scrollIntoView();document.title=(d.documentElement.scrollWidth>this.clientWidth+1?"OVERFLOW":"FIT")}</script>'
                     % (width, path, json.dumps(element), 'o.querySelectorAll("details").forEach(x=>x.open=true);' if open_details else ''))
    target = shots/f'{name}-{width}.png'
    profile = '--user-data-dir='+str(work/f'chromium-suggest-{width}')
    subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{1000 if width > 500 else 1400}', '--screenshot='+str(target), profile, address+'/'+frame.name],
                   capture_output=True, timeout=60)
    dom = subprocess.run(chromium + ['--virtual-time-budget=8000', '--dump-dom', profile, address+'/'+frame.name], capture_output=True, text=True, timeout=60).stdout
    check(target.stat().st_size > 5000 and '<title>FIT</title>' in dom, f'{name} {width}: ' + (re.search(r'<title>(.*?)</title>', dom) or [None, 'no title'])[1])


# A note of the full 300 characters with a long unbroken word: shown with the suggestion and typed into the request form by
# keyboard, both inside the page at 1280 and 390 px.
note = ('Bitte nur den bestätigten Preis nennen und die Lieferzeit offenlassen. Referenz ' + 'A' * 70 + ' ').ljust(300, 'x')
php(f"$db->update('mailsuggest', ['instruction' => {json.dumps(note, ensure_ascii=False)}], ['mailmessageid = ?' => {MESSAGE}]); echo 'null';")
request_script = r"""
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');const check=(ok,message)=>{if(!ok)throw new Error(message)};
 try {
  await new Promise((resolve,reject)=>{const timer=setTimeout(()=>reject(new Error('load')),15000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,300)};frame.src=PATH});
  const doc=frame.contentDocument;const form=doc.querySelector('.dw-mail-reply-suggest__request');check(form,'Request form');
  // With a suggestion shown the request form is folded under "Neu beginnen": its summary is reached by keyboard and opens it.
  const restart=form.closest('details[data-mail-reply-suggest-restart]');
  if(restart){const summary=restart.querySelector('summary');summary.focus();check(doc.activeElement===summary&&!restart.open,'Start over folded, its summary reachable by keyboard');restart.open=true;}
  const field=doc.getElementById('mail-reply-suggest-instruction');
  check(field&&field.labels.length===1&&field.labels[0].textContent.includes(LABEL)&&field.maxLength===300&&field.tabIndex>=0&&!field.disabled,'Note labelled, at most 300 characters');
  const order=[...form.querySelectorAll('select,input:not([type=hidden]),button')].map(c=>c.id||c.type).join();
  check(order==='mail-reply-suggest-tone,mail-reply-suggest-instruction,submit','Keyboard order tone, note, request: '+order);
  field.focus();check(doc.activeElement===field,'Note reachable by keyboard');field.value=NOTE;
  check(field.getBoundingClientRect().right<=frame.clientWidth+1&&doc.documentElement.scrollWidth<=frame.clientWidth+1,'A full note fits');
  const shown=doc.querySelector('.dw-mail-reply-suggest__note');
  check(shown&&shown.textContent.includes('AAAA')&&shown.getBoundingClientRect().right<=frame.clientWidth+1,'The note of the suggestion wraps inside the page');
  result.textContent='PASS';
 } catch (error) { result.textContent='FAIL: '+error.message; }
})();
"""
for locale, label in [('de_DE', 'Hinweis für diese Antwort'), ('en_US', 'Note for this answer')]:
    for width in [1280, 390]:
        path = f'/mail/index/message/id/{MESSAGE}?actor=3411&tenant=1&locale={locale}'
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:1400px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>'
                                         % (width, request_script.replace('PATH', json.dumps(path)).replace('LABEL', json.dumps(label)).replace('NOTE', json.dumps(note))))
        browser = subprocess.run(chromium + ['--virtual-time-budget=20000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-suggest-note-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=120)
        match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
        check(match and match.group(1) == 'PASS', f'Request form {locale} {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
for locale in ['de_DE', 'en_US']:
    lang = locale[:2]
    for width in [1280, 390]:
        framed(f'suggest-taken-{lang}', f'/mail/index/message/id/{MESSAGE}?actor=3411&tenant=1&locale={locale}', width, '#mail-reply-suggest')
        framed(f'suggest-admin-{lang}', f'/admin/ai/index?actor=4&tenant=1&locale={locale}', width, '[data-ai-guideline]', True)
# The choice of drafts as the user sees it (the suggestion not yet taken).
php(f"$db->update('mailsuggest', ['draftid' => null], ['mailmessageid = ?' => {MESSAGE}]); echo 'null';")
for locale in ['de_DE', 'en_US']:
    for width in [1280, 390]:
        framed(f'suggest-choice-{locale[:2]}', f'/mail/index/message/id/{MESSAGE}?actor=3411&tenant=1&locale={locale}', width, '#mail-reply-suggest')
english = Session(3411, locale='en_US')
body = section(page(english))
check('Put into reply draft' in body and 'Suggest a reply' in body and 'Into which draft?' in body and 'Reply to all: einkauf@kunde-west.test, technik@kunde-west.test' in body, 'English texts')

# --- Guidelines changed: marked, not taken, no call until the user asks ------------------------------------------------------
take = fields(section(page(editor)), 'take')
# A second window still shows the old state: its request form must not ask on the changed one.
old_ask = fields(section(page(editor)), 'request')
check(admin.post('/admin/ai/guideline', {'version': 1, 'text': 'Wir siezen immer. Neu.'})[0] == 302, 'Guidelines changed')
answer = editor.post('/mail/index/suggest', dict(old_ask, tone='standard'))
check('notice=suggest_updated' in location(answer) and suggestion()['state'] == 'done' and php(worker)['result']['calls'] == 0
      and 'Seit dem Laden der Seite hat sich die Grundlage geändert' in editor.get(urllib.parse.urlsplit(location(answer))._replace(scheme='', netloc='', fragment='').geturl())[1],
      'The old window requests nothing on the changed state; the page shows the new one: ' + location(answer))
body = section(page(editor))
check('Grundlage geändert' in body and 'name="op" value="take"' not in body and 'vielen Dank für Ihre Anfrage' not in body and 'Neuen Vorschlag schreiben' in body, 'Marked as changed basis, only a new request offered')
check('notice=suggest_basis' in location(editor.post('/mail/index/suggest', dict(take, target='another'))) and count('maildraft') == DRAFTS + 2 and php(worker)['result']['calls'] == 0, 'An old form takes nothing; no call')
for width in [1280, 390]:
    framed('suggest-basis-de', f'/mail/index/message/id/{MESSAGE}?actor=3411&tenant=1&locale=de_DE', width, '#mail-reply-suggest')
# The send right withdrawn: the suggestion is neither shown nor taken.
php(f"$db->update('mailboxuser', ['cansend' => 0], ['mailboxid = ?' => {BOX}, 'userid = ?' => 3411]); echo 'null';")
check('id="mail-reply-suggest"' not in page(editor) and editor.post('/mail/index/suggest', dict(take, target='another'))[0] == 403 and count('maildraft') == DRAFTS + 2, 'Send right withdrawn: hidden, take refused')
php(f"$db->update('mailboxuser', ['cansend' => 1], ['mailboxid = ?' => {BOX}, 'userid = ?' => 3411]); echo 'null';")
check(count('mailsend') == SENDS, 'Nothing sent at any point')
php(f"$db->update('mailsuggest', ['state' => 'queued'], ['mailmessageid = ?' => {MESSAGE}]); echo 'null';")
# "Aktualisieren" of the pending suggestion reads the page again on every click, also on the address it leads to, where
# a link with only the anchor would just scroll (1.2.0).
reload_script = r"""
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');const check=(ok,message)=>{if(!ok)throw new Error(message)};
 // Without a time limit: virtual time would pass it before a navigation starts; a click that loads nothing leaves the step
 // shown. The page's handlers are bound just after its load event (jQuery runs them asynchronously), as for a user.
 const loaded=()=>new Promise(resolve=>{frame.onload=()=>setTimeout(resolve,300)});
 try {
  let load=loaded();frame.src=PATH;await load;
  for (let click=1;click<=3;click++) {
   const link=frame.contentDocument.querySelector('#mail-reply-suggest a[href$="#mail-reply-suggest"]');check(link,'Link '+click);
   frame.contentWindow.kept=click;load=loaded();result.textContent='Click '+click+' read nothing';link.click();await load;
   check(frame.contentWindow.kept===undefined,'Click '+click+' read the page again');
   check(frame.contentWindow.location.hash==='#mail-reply-suggest'&&frame.contentDocument.querySelector('#mail-reply-suggest a[href$="#mail-reply-suggest"]'),'Still pending at the suggestion '+click);
  }
  result.textContent='PASS';
 } catch (error) { result.textContent='FAIL: '+error.message; }
})();
"""
(work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><pre id="result">PENDING</pre><iframe id="workflow" style="width:1280px;height:900px"></iframe><script>%s</script>'
                                 % reload_script.replace('PATH', json.dumps(f'/mail/index/message/id/{MESSAGE}?actor=3411&tenant=1&locale=de_DE&notice=suggest_requested')))
browser = subprocess.run(chromium + ['--virtual-time-budget=30000', '--dump-dom', '--user-data-dir='+str(work/'chromium-suggest-reload'), address+'/browser.html'], capture_output=True, text=True, timeout=120)
match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
check(match and match.group(1) == 'PASS', 'Aktualisieren reads the page again: ' + (match.group(1) if match else browser.stderr[-2000:]))
for locale in ['de_DE', 'en_US']:
    for width in [1280, 390]:
        framed(f'suggest-pending-{locale[:2]}', f'/mail/index/message/id/{MESSAGE}?actor=3411&tenant=1&locale={locale}&notice=suggest_requested', width, '#mail-reply-suggest')
# A colleague who may send (team duplicate protection): told by name that 3411 prepares a reply on the same basis, an own
# request only explicitly ("Trotzdem eigenen anfordern", secondary); nothing of 3411's suggestion is shown.
mine = lambda: php(f"echo json_encode((int)$db->fetchOne('SELECT COUNT(*) FROM mailsuggest WHERE mailmessageid = {MESSAGE} AND userid = 3412'));")
php(f"$db->update('mailboxuser', ['canwork' => 1, 'cansend' => 1], ['mailboxid = ?' => {BOX}, 'userid = ?' => 3412]); mailActor(3412, 1);"
    f" $db->update('mailsuggest', ['basis' => (new Mail_Service_Suggest())->conversation((new Mail_Model_Inbox($db))->message({MESSAGE}))['basis']], ['mailmessageid = ?' => {MESSAGE}, 'userid = ?' => 3411]); echo 'null';")
body = section(page(reader))
own = fields(body, 'request')
check('Person 3411 bereitet gerade eine Antwort vor.' in body and 'Trotzdem eigenen anfordern' in body and own.get('anyway') == '1' and 'vielen Dank für Ihre Anfrage' not in body
      and '<button class="dw-btn" type="submit" aria-describedby="mail-reply-suggest-sends">' in body, 'The colleague is named, the own request explicit and secondary, nothing of theirs shown')
plain = {name: own[name] for name in ('id', 'op', 'generation', 'shown')}
check('notice=suggest_colleague' in location(reader.post('/mail/index/suggest', dict(plain, tone='standard'))) and mine() == 0, 'Without asking for an own one: nothing requested')
for locale in ['de_DE', 'en_US']:
    for width in [1280, 390]:
        framed(f'suggest-colleague-{locale[:2]}', f'/mail/index/message/id/{MESSAGE}?actor=3412&tenant=1&locale={locale}', width, '.dw-mail-reply-suggest__colleague')
reader.post('/mail/index/suggest', dict(plain, tone='standard', anyway='1'))
check(mine() == 1, 'Asked for an own one all the same: requested')
php(f"$db->query('DELETE FROM mailsuggest WHERE mailmessageid = {MESSAGE} AND userid = 3412'); $db->update('mailboxuser', ['canwork' => 0, 'cansend' => 0], ['mailboxid = ?' => {BOX}, 'userid = ?' => 3412]); echo 'null';")
# --- Replies prepared without a request: the company's and the mailbox's switch, "wird vorbereitet", ready on opening --------
setting = lambda: php(f"echo json_encode([(int)$db->fetchOne('SELECT autosuggest FROM mailaiaccess WHERE clientid = 1'), (int)$db->fetchOne('SELECT autosuggest FROM mailbox WHERE id = {BOX}')]);")
revision = lambda: php("echo json_encode((int)$db->fetchOne('SELECT revision FROM mailaiaccess WHERE clientid = 1'));")
php(f"$db->query('DELETE FROM mailsuggest WHERE mailmessageid = {MESSAGE}'); $db->query('DELETE FROM maildraft WHERE sourceid = {MESSAGE}'); $db->query('DELETE FROM mailguideline'); echo 'null';")
got = [admin.get('/admin/ai/autosuggest')[0], admin.get(f'/mail/mailbox/reply?id={BOX}&reply=1')[0]]
check(got[0] == 405 and got[1] in (404, 405) and setting() == [0, 0], f'Switches: GET refused, both off by default {got} {setting()}')
refused = [admin.post('/admin/ai/autosuggest', {'revision': revision(), 'autosuggest': 1}, token=False)[0], editor.post('/admin/ai/autosuggest', {'revision': revision(), 'autosuggest': 1})[0],
           foreign.post('/admin/ai/autosuggest', {'revision': revision(), 'autosuggest': 1})[0], admin.post('/mail/mailbox/reply', {'id': BOX, 'reply': 1}, token=False)[0],
           editor.post('/mail/mailbox/reply', {'id': BOX, 'reply': 1})[0], foreign.post('/mail/mailbox/reply', {'id': BOX, 'reply': 1})[0]]
check(all(code in (403, 404) for code in refused) and setting() == [0, 0], f'No token, no administrator, another tenant: nothing switched {refused}')
# Other forms of the page never switch it, whatever they send.
admin.post('/mail/mailbox/ai', {'id': BOX, 'aimode': 'manual', 'confirm': 1, 'autosuggest': 1, 'reply': 1})
admin.post('/admin/ai/save', {'revision': revision(), 'enabled': 1, 'limit': 50, 'key': '', 'autosuggest': 1})
admin.post('/admin/ai/sources', {'revision': revision(), 'attachments': 0, 'autosuggest': 1})
check(setting() == [0, 0], 'Other forms of the AI and mailbox pages switch nothing')
answer = admin.post('/mail/mailbox/reply', {'id': BOX, 'reply': 1})
view = admin.get(location(answer))[1] if location(answer) else ''
check(answer[0] == 302 and setting() == [0, 1] and 'Antworten werden in diesem Postfach automatisch vorbereitet.' in view and 'data-mail-reply-setting' in view
      and 'Es wirkt erst, wenn die Administration es für das Unternehmen erlaubt.' in view, 'Mailbox switched on by its administrator; told that the company must allow it')
check(admin.post('/admin/ai/autosuggest', {'revision': revision(), 'autosuggest': 1})[0] == 302 and setting() == [1, 1], 'Company switched on')
admin_page = admin.get('/admin/ai/index')[1]
check('Antworten werden in den Postfächern vorbereitet, die es einschalten.' in admin_page and 'data-ai-autosuggest' in admin_page and 'Antworten automatisch vorbereiten eingeschaltet' in admin_page,
      'The company page names it and logs it')
check('Es wirkt erst, wenn' not in admin.get(f'/mail/mailbox/view/id/{BOX}')[1], 'The mailbox no longer warns once the company allows it')
# Taken by the editor after a check that reads a written reply is needed: shown as being prepared, then ready on opening.
php(f"$now = gmdate('Y-m-d H:i:s'); $db->update('mailai', ['checked' => $now, 'reply' => 'ja', 'replykind' => 'schriftlich', 'category' => 'Service'], ['mailmessageid = ?' => {MESSAGE}]);"
    f" $db->update('mailmessage', ['workstate' => 'progress', 'workuserid' => 3411, 'workby' => 3411, 'workchanged' => $now], ['id = ?' => {MESSAGE}]); echo 'null';")
body = section(page(editor))
listing = editor.get(f'/mail/index?mailbox={BOX}')[1]
check('data-mail-reply-suggest-state="preparing"' in body and 'Antwort wird vorbereitet' in body and 'name="tone"' not in body and 'data-mail-reply-prepared="preparing"' in listing
      and 'Antwort wird vorbereitet' in listing and 'data-mail-reply-prepared' not in reader.get(f'/mail/index?mailbox={BOX}')[1], 'Being prepared: on the page and in the list, for its user only')
for locale in ['de_DE', 'en_US']:
    for width in [1280, 390]:
        framed(f'suggest-preparing-{locale[:2]}', f'/mail/index/message/id/{MESSAGE}?actor=3411&tenant=1&locale={locale}', width, '#mail-reply-suggest')
        framed(f'suggest-preparing-list-{locale[:2]}', f'/mail/index?mailbox={BOX}&actor=3411&tenant=1&locale={locale}', width, '[data-mail-reply-prepared]')
        framed(f'suggest-reply-setting-{locale[:2]}', f'/mail/mailbox/view/id/{BOX}?actor=4&tenant=1&locale={locale}&notice=reply_on', width, '[data-mail-reply-setting]', True)
        framed(f'suggest-autosuggest-{locale[:2]}', f'/admin/ai/index?actor=4&tenant=1&locale={locale}', width, '[data-ai-autosuggest]')
run = php(worker.replace("echo json_encode(['result' => $result['suggested']", "echo json_encode(['result' => $result['prepared']"))
prepared = php(f"echo json_encode($db->fetchRow('SELECT state, origin, tone, draftid FROM mailsuggest WHERE mailmessageid = {MESSAGE} AND userid = 3411') ?: null);")
check(run['result']['calls'] == 1 and run['result']['done'] == 1 and prepared == {'state': 'done', 'origin': 'review', 'tone': 'standard', 'draftid': None} and count('mailsend') == SENDS,
      f'Prepared by the worker right after the check, nothing sent: {run["result"]} {prepared}')
body = section(page(editor))
listing = editor.get(f'/mail/index?mailbox={BOX}')[1]
check('vielen Dank für Ihre Anfrage' in body and 'Automatisch nach der KI-Prüfung vorbereitet.' in body and 'In Antwortentwurf übernehmen' in body and 'data-mail-reply-prepared="ready"' in listing
      and 'Antwortvorschlag bereit' in listing and 'vielen Dank für Ihre Anfrage' not in page(reader), 'Ready on opening, marked as prepared, editable; ready in the list')
for locale in ['de_DE', 'en_US']:
    for width in [1280, 390]:
        framed(f'suggest-prepared-{locale[:2]}', f'/mail/index/message/id/{MESSAGE}?actor=3411&tenant=1&locale={locale}', width, '#mail-reply-suggest')
check(admin.post('/admin/ai/autosuggest', {'revision': revision(), 'autosuggest': 0})[0] == 302 and admin.post('/mail/mailbox/reply', {'id': BOX, 'reply': 0})[0] == 302 and setting() == [0, 0]
      and php(f"echo json_encode($db->fetchOne('SELECT state FROM mailsuggest WHERE mailmessageid = {MESSAGE}'));") == 'done', 'Switched off again; the written suggestion stays')
php(f"$db->query('DELETE FROM mailsuggest WHERE mailmessageid = {MESSAGE}'); $db->query('DELETE FROM maildraft WHERE sourceid = {MESSAGE}'); $db->query('DELETE FROM mailguideline'); $db->query('DELETE FROM mailai WHERE mailmessageid = " + str(MESSAGE) + "');"
    " $db->update('mailbox', ['aimode' => 'off'], ['id = ?' => " + str(BOX) + "]); $db->query('DELETE FROM mailaiaccess WHERE clientid = 1'); echo 'null';")
print(f'PASS: {checks} reply suggestion HTTP, CSRF, rights and browser checks; screenshots in {shots}')
