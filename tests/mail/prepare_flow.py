"""Antworten vorbereiten (M4-2) over loopback HTTP with the real ACL and CSRF plugins, then headless Chromium in German and
English at 1280/390 px with screenshots: older business mail after an absence (checked and taken two weeks ago, so nothing
was prepared automatically). The link is shown only in "Was ist offen?", only with AI hints and only to who may have replies
prepared; the page names how many and why the others are left out and requests nothing; one POST starts them for the
responsible editor (a double click or a changed selection adds nothing); the notices carry their class; a stand-in model
writes them, the list shows them ready and the message page how they were requested; nothing is sent or drafted. Working
through them (M4-3): the filter "Antwort vorbereitet" lists them, a reply taken leads in the editor and, once sent, on the page
of the sent message to the next one (none after the last). Refused:
readers without the send right (neither link nor page), no token, a stale digest, no share of the daily limit left. No model
is called and nothing reaches a network."""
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
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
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


# 3511 edits and sends from "Vertrieb Abwesenheit", 3512 reads it. Tenant 1 has its own AI access (a sealed synthetic key that
# is never sent) with both switches on. Five messages of two weeks ago expect a reply: two taken by 3511 (one with a deadline
# tomorrow), one taken by nobody, a call back and an advertisement. What tenant 1's access was is restored at the end.
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
$away = gmdate('Y-m-d H:i:s', time() - 14 * 86400);
$before = $db->fetchRow('SELECT enabled, dailylimit, autosuggest FROM mailaiaccess WHERE clientid = 1') ?: null;
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby, autosuggest) VALUES (1, 1, 50, ?, ?, ?, 4, 1)'
	. ' ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = 50, autosuggest = 1, credential = COALESCE(credential, VALUES(credential)), modified = VALUES(modified)',
	[DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'fake-prepare-flow-' . bin2hex(random_bytes(12))), $now, $now]);
foreach ([3511, 3512] as $user) $db->insert('user', ['id' => $user, 'name' => 'Person ' . $user, 'password' => 'fixture', 'clientid' => 1, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Vertrieb Abwesenheit', 'address' => 'vertrieb@prepare-flow.test', 'type' => 'shared', 'aimode' => 'manual', 'autosuggest' => 1, 'created' => $now, 'sendmode' => 'own',
	'sendaddress' => 'vertrieb@prepare-flow.test', 'sendername' => 'Vertrieb', 'smtphost' => 'mail.test', 'smtpport' => 465, 'smtpsecure' => 'ssl', 'smtpauth' => 1,
	'smtpuser' => 'vertrieb@prepare-flow.test', 'imaphost' => 'mail.test', 'imapport' => 993, 'imapsecurity' => 'tls', 'imapuser' => 'vertrieb@prepare-flow.test', 'credentialsource' => 'imap', 'syncenabled' => 1, 'syncstatus' => 'ok',
	'lastsuccess' => $now, 'foldersync' => $now]);
$box = (int)$db->lastInsertId();
$db->update('mailbox', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'mailbox', $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$box]), 'synthetic-flow')], ['id = ?' => $box]);
foreach ([3511 => [1, 1], 3512 => [0, 0]] as $user => [$canWork, $canSend]) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => $user, 'canwork' => $canWork, 'cansend' => $canSend, 'created' => $now]);
$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $box, 'name' => 'INBOX', 'role' => 'inbox', 'pathdelimiter' => '/', 'uidvalidity' => 9, 'uidnext' => 900, 'servercount' => 5, 'pendingcount' => 0,
	'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
$ids = [];
foreach ([['Angebot Verflüssiger', 'schriftlich', 'Angebotsanfrage', true], ['Angebot Kältemittel', 'schriftlich', 'Angebotsanfrage', true], ['Angebot Regler', 'schriftlich', 'Angebotsanfrage', false],
	['Rückruf Kompressor', 'rueckruf', 'Angebotsanfrage', true], ['Neue Kataloge', 'schriftlich', 'Werbung', true]] as $n => [$subject, $kinds, $category, $take]) {
	$raw = "From: Einkauf Nord <einkauf@nord-flow.test>\r\nTo: <vertrieb@prepare-flow.test>\r\nSubject: $subject\r\nMessage-ID: <prepare-flow-$n@nord-flow.test>\r\nDate: " . gmdate('D, d M Y H:i:s +0000', time() - 14 * 86400)
		. "\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nGuten Tag,\r\nbitte senden Sie uns ein Angebot.\r\nGruß\r\n";
	$id = (new Mail_Service_Import($db))->import(1, $box, $raw, ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 9, 'uid' => 600 + $n, 'arrival' => true, 'seen' => false])['id'];
	$db->insert('mailai', ['clientid' => 1, 'mailboxid' => $box, 'mailmessageid' => $id, 'rawsha256' => $db->fetchOne('SELECT rawsha256 FROM mailmessage WHERE id = ?', [$id]), 'origin' => 'auto', 'state' => 'done',
		'category' => $category, 'priority' => 'normal', 'reply' => 'ja', 'replykind' => $kinds, 'summary' => 'Bittet um ein Angebot.', 'created' => $away, 'requested' => $away, 'finished' => $away, 'checked' => $away]);
	if ($take) { mailActor(3511, 1); (new Mail_Model_Inbox())->work($id, 'take', (int)$db->fetchOne('SELECT workrevision FROM mailmessage WHERE id = ?', [$id])); }
	$db->update('mailmessage', ['receivedutc' => gmdate('Y-m-d H:i:s', time() - (14 - $n) * 86400), 'workchanged' => $away], ['id = ?' => $id]);
	$ids[] = $id;
}
// A deadline tomorrow puts the second before the first.
mailActor(3511, 1);
$zone = new DateTimeZone('Europe/Berlin');
$item = (new Mail_Model_Inbox())->message($ids[1]);
(new Mail_Service_Follow($zone))->change($item, 'deadline', (new DateTimeImmutable('tomorrow', $zone))->format('Y-m-d'), (int)$db->fetchOne('SELECT revision FROM mailfollow WHERE mailmessageid = ? AND userid = 0', [$ids[1]]));
echo json_encode(['box' => $box, 'ids' => $ids, 'before' => $before, 'usage' => $db->fetchOne('SELECT calls FROM mailaiusage WHERE clientid = 1 AND day = ?', [gmdate('Y-m-d')]),
	'drafts' => (int)$db->fetchOne('SELECT COUNT(*) FROM maildraft'), 'sends' => (int)$db->fetchOne('SELECT COUNT(*) FROM mailsend')]);
''')
BOX, IDS = seed['box'], seed['ids']
worker = r'''
final class FlowProvider implements DEEC_Ai_Provider
{
	public int $calls = 0;
	public function structured(string $instruction, string $content, array $schema, int $maxTokens): array
	{
		$this->calls++;
		return ['status' => 'ok', 'data' => ['reply' => "Guten Tag,\n\nvielen Dank, das Angebot folgt.\n\nMit freundlichen Grüßen", 'missing' => ''], 'usage' => ['input' => 400, 'output' => 40]];
	}
	public function model(): string { return Mail_Service_Ai::MODEL; }
}
$provider = new FlowProvider();
(new Mail_Service_AiWorker($db))->run(static fn(int $client, array $access): ?DEEC_Ai_Provider => $client === 1 ? $provider : null);
echo json_encode($provider->calls);
'''
rows = lambda: php(f"echo json_encode($db->fetchAll('SELECT mailmessageid, userid, origin, state, draftid FROM mailsuggest WHERE mailmessageid IN ({','.join(map(str, IDS))}) ORDER BY mailmessageid'));")
usage = lambda calls: php(f"$db->query('INSERT INTO mailaiusage (clientid, day, calls) VALUES (1, ?, {calls}) ON DUPLICATE KEY UPDATE calls = {calls}', [gmdate('Y-m-d')]); echo 'null';")
# Suites before this one in the full run use tenant 1's calls of today (398 in run 9143, limit 50): start from none used,
# as the checks below count the remaining calls; the usage of before is restored at the end.
usage(0)


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Session:
    def __init__(self, actor, locale='de_DE'):
        self.actor, self.locale = actor, locale
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.token = re.search(r'name="dewawi-csrf-token" content="([^"]+)"', self.get('/mail/index')[1]).group(1)

    def open(self, path, data=None):
        path += ('&' if '?' in path else '?') + f'actor={self.actor}&tenant=1&locale={self.locale}'
        request = urllib.request.Request(address + path, data=data, headers={'Content-Type': 'application/x-www-form-urlencoded'} if data is not None else {}, method='POST' if data is not None else 'GET')
        try:
            response = self.opener.open(request, timeout=60)
        except urllib.error.HTTPError as error:
            response = error
        return response.status, response.read().decode(), response.headers

    def get(self, path):
        return self.open(path)

    def post(self, path, fields, token=True):
        return self.open(path, urllib.parse.urlencode(dict(fields, _csrf=self.token) if token else fields).encode())


editor, reader = Session(3511), Session(3512)
listing = f'/mail/index?mailbox={BOX}&view=open'
offer = lambda body: re.search(r'data-mail-prepare-offer><a href="([^"]+)"', body)
# The start form as a browser sends it, without the token the CSRF plugin adds to every form (sent or left out below).
form = lambda body: {k: v for k, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', (re.search(r'<form method="post"[^>]*/mail/index/prepare".*?</form>', body, re.S) or [''])[0]) if k != '_csrf'}
notice = lambda answer: (re.search(r'notice=([a-z_]+)', answer[2].get('Location') or '') or [None, None])[1]

# --- The link: only in "Was ist offen?", only with AI hints, only for who may have replies prepared ------------------------
status, body, _ = editor.get(listing)
link = offer(body)
check(status == 200 and link, f'The open view links to the preparation ({status})')
prepare = link.group(1).replace('&amp;', '&')
check(prepare.startswith('/mail/index/prepare?') and f'mailbox={BOX}' in prepare and 'view=open' in prepare, 'The link keeps place and view: ' + prepare)
check(not offer(editor.get(f'/mail/index?mailbox={BOX}')[1]), 'Not in the other views')
check(not offer(reader.get(listing)[1]) and reader.get(prepare)[0] == 404, 'Readers without the send right: neither link nor page')
php(f"$db->update('mailbox', ['aimode' => 'off'], ['id = ?' => {BOX}]); echo 'null';")
check(not offer(editor.get(listing)[1]) and editor.get(prepare)[0] == 404, 'Hints off: neither link nor page')
php(f"$db->update('mailbox', ['aimode' => 'manual'], ['id = ?' => {BOX}]); echo 'null';")

# --- The page: how many, which first, why the others not; reading it requests nothing ---------------------------------------
status, page, _ = editor.get(prepare)
fields = form(page)
check(status == 200 and 'data-mail-prepare-count="2"' in page and 'data-mail-prepare-take="2"' in page and '2 Antworten vorbereiten' in page and {'upto', 'digest', 'view', 'mailbox'} <= set(fields),
      f'The page offers two ({status})')
check(re.findall(r'data-mail-prepare-reason="([a-z]+)"', page) == ['nobody', 'kind', 'advert'], 'The others with their reason: ' + str(re.findall(r'data-mail-prepare-reason="([a-z]+)"', page)))
check('kostenpflichtige KI-Anfrage' in page and 'Nichts wird gesendet' in page, 'Cost and what does not happen are named')
check(not rows() and editor.get(f'/mail/index/prepare?mailbox={BOX}&view=')[0] == 404, 'Reading requests nothing; other views: not found')
status, _, headers = editor.open('/mail/index/prepare?mailbox=%d&view=open' % BOX, b'')
check(status == 403 and not rows(), f'POST without a token: refused ({status})')
check(reader.post('/mail/index/prepare', fields)[0] == 404 and not rows(), 'A reader starts nothing')
check(notice(editor.post('/mail/index/prepare', dict(fields, digest='a' * 64))) == 'prepare_changed' and not rows(), 'Another digest: nothing (changed)')
usage(40)
limited = editor.get(prepare)[1]
check('data-mail-prepare-room' in limited and not form(limited), 'No share of the daily limit left: the page says so and offers no start')
check(notice(editor.post('/mail/index/prepare', fields)) == 'prepare_limit' and not rows(), 'The form shown before: nothing (limit)')
usage(0)
# Every notice with its class.
for key, kind in [('prepare_started', 'success'), ('prepare_partial', 'warning'), ('prepare_limit', 'warning'), ('prepare_changed', 'warning'), ('prepare_none', 'info')]:
    body = editor.get(f'{listing}&notice={key}')[1]
    check(f'dw-alert--{kind}" role="status" data-mail-notice="{key}"' in body and 'MAIL_NOTICE' not in body, f'Notice {key} as {kind}')

# --- Chromium: page and list at 1280/390 in German and English, then the start through the form ---------------------------
chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']
script = r"""
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');const T=TEXT;
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 try {
  const loaded=name=>new Promise((resolve,reject)=>{const timer=setTimeout(()=>reject(new Error(name)),15000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,300)}});
  let next=loaded('load');frame.src=T.url;await next;
  const doc=frame.contentDocument;const width=frame.clientWidth;
  check(doc.documentElement.scrollWidth<=width+1,'No horizontal overflow: '+doc.documentElement.scrollWidth+' > '+width);
  check(!/MAIL_PREPARE|MAIL_NOTICE|MAIL_SUGGEST/.test(doc.body.textContent),'No raw text keys');
  if(T.kind==='page'){
   const section=doc.querySelector('.dw-mail-prepare');check(section&&section.querySelector('h2').textContent===T.title,'The page and its title');
   const button=section.querySelector('[data-mail-prepare-start]');check(button&&button.textContent===T.start,'The start button: '+(button&&button.textContent));
   const r=button.getBoundingClientRect();check(r.right<=width+1&&r.height>=32,'The button inside the page and large enough');
   check(section.querySelectorAll('[data-mail-prepare-reason]').length===3,'Three reasons listed');
   if(T.go){
    next=loaded('after the start');button.click();button.click();await next;
    const notice=frame.contentDocument.querySelector('[data-mail-notice]');
    check(notice&&notice.dataset.mailNotice==='prepare_started'&&notice.checkVisibility(),'Back in the list with the notice: '+(notice&&notice.dataset.mailNotice));
   }
  } else if(T.kind==='editor'){
   const next=doc.querySelector('[data-mail-next-prepared]');check(next&&next.checkVisibility()&&next.textContent===T.next,'The way to the next prepared reply');
   const r=next.getBoundingClientRect();check(r.right<=width+1&&r.height>=32,'Inside the page and large enough');
  } else {
   const offer=doc.querySelector('[data-mail-prepare-offer] a');check(offer&&offer.checkVisibility()&&offer.textContent===T.link,'The link in the open view');
   const r=offer.getBoundingClientRect();check(r.right<=width+1&&(width>500||r.height>=44),'The link inside the page, on a phone a touch target of 44 px: '+r.height);
   if(T.ready)check(doc.querySelectorAll('[data-mail-reply-prepared="ready"]').length===2&&doc.body.textContent.includes(T.ready),'The prepared replies are shown ready');
  }
  result.textContent='PASS';
 } catch (error) { result.textContent='FAIL: '+error.message; }
})();
"""
texts = {'de_DE': {'title': 'Antworten vorbereiten', 'start': '2 Antworten vorbereiten', 'link': 'Antworten für diese Ansicht vorbereiten …', 'readytext': 'Antwortvorschlag bereit', 'next': 'Nächste vorbereitete Antwort'},
         'en_US': {'title': 'Prepare replies', 'start': 'Prepare 2 replies', 'link': 'Prepare replies for this view …', 'readytext': 'Reply suggestion ready', 'next': 'Next prepared reply'}}


def browse(kind, locale, width, url, name, go=False, ready=False):
    url += ('&' if '?' in url else '?') + f'actor=3511&tenant=1&locale={locale}'
    text = dict(texts[locale], kind=kind, url=url, go=go, ready=texts[locale]['readytext'] if ready else None)
    (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:2400px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>'
                                     % (width, script.replace('TEXT', json.dumps(text))))
    browser = subprocess.run(chromium + ['--virtual-time-budget=20000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-{name}'), address+'/browser.html'], capture_output=True, text=True, timeout=120)
    match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
    check(match and match.group(1) == 'PASS', f'{name}: ' + (match.group(1) if match else browser.stderr[-2000:]))
    target = shots/f'{name}.png'
    subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{1600 if width < 500 else 1000}', '--screenshot='+str(target),
                               '--user-data-dir='+str(work/f'chromium-shot-{name}'), address+url], capture_output=True, timeout=60)
    check(target.stat().st_size > 5000, 'Screenshot ' + target.name)
    print(f'{name} PASS')


for locale in ['de_DE', 'en_US']:
    for width in [1280, 390]:
        browse('page', locale, width, prepare, f'prepare-{locale}-{width}')
        browse('list', locale, width, listing, f'prepare-list-{locale}-{width}')
check(not rows(), 'Showing the pages requested nothing')
# The start through the page's form, clicked twice: queued once, for the editor, the deadline first.
browse('page', 'de_DE', 1280, prepare, 'prepare-start', go=True)
queued = rows()
check([(r['origin'], r['state'], int(r['userid'])) for r in queued] == [('select', 'queued', 3511)] * 2 and {int(r['mailmessageid']) for r in queued} == {IDS[0], IDS[1]}, 'Queued once for the editor: ' + json.dumps(queued))
# The old form again (a second window): all of it was requested, so nothing is left (none).
check(notice(editor.post('/mail/index/prepare', fields)) == 'prepare_none' and len(rows()) == 2, 'The old form again: nothing more (none)')
check('data-mail-prepare-none' in editor.get(prepare)[1], 'The page now says nothing is left')

# --- Written by a stand-in model: ready in the list, named on the message page; nothing sent or drafted ----------------------
check(php(worker) == 2, 'The stand-in writes both')
check([r['state'] for r in rows()] == ['done', 'done'] and all(r['draftid'] is None for r in rows()), 'Written, in no draft')
check(php("echo json_encode([(int)$db->fetchOne('SELECT COUNT(*) FROM maildraft'), (int)$db->fetchOne('SELECT COUNT(*) FROM mailsend')]);") == [seed['drafts'], seed['sends']], 'Nothing drafted, nothing sent')
for width in [1280, 390]:
    browse('list', 'de_DE', width, listing, f'prepare-ready-{width}', ready=True)
for locale, label in [('de_DE', 'Mit „Antworten vorbereiten“ angefordert.'), ('en_US', 'Requested with “Prepare replies”.')]:
    message = Session(3511, locale).get(f'/mail/index/message/id/{IDS[0]}')[1]
    check('data-mail-reply-suggest-origin="select"' in message and label in message, f'The message page names how it was requested ({locale})')
check('data-mail-reply-suggest-origin' not in reader.get(f'/mail/index/message/id/{IDS[0]}')[1], 'Not shown to a reader')
check(php(worker) == 0, 'No further call')

# --- Working through them (M4-3): the filter lists the ready ones; a reply taken leads to the next, the last to none ----------
status, body, _ = editor.get('/mail/index?all=1&view=open&prepared=1')
check(status == 200 and 'Angebot Verflüssiger' in body and 'Angebot Kältemittel' in body and 'Angebot Regler' not in body and 'Neue Kataloge' not in body
      and re.search(r'aria-pressed="true" data-mail-quick="prepared"', body), 'The filter lists the prepared replies, its quick filter pressed')
check('Angebot Verflüssiger' not in reader.get('/mail/index?all=1&view=open&prepared=1')[1], 'Not for a reader')
take = lambda id: {k: v for k, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', (re.search(r'<form[^>]*>(?:(?!</form>).)*name="op" value="take".*?</form>', editor.get(f'/mail/index/message/id/{id}')[1], re.S) or [''])[0]) if k != '_csrf'}
edited = lambda answer: (re.search(r'/mail/compose/edit/id/(\d+)$', answer[2].get('Location') or '') or [None, None])[1]
first = edited(editor.post('/mail/index/suggest', take(IDS[1])))
check(first is not None, 'The first prepared reply taken into a draft')
status, body, _ = editor.get(f'/mail/compose/edit/id/{first}')
check(status == 200 and re.search(r'href="/mail/index/message/id/%d\?all=1&amp;view=open&amp;prepared=1" data-mail-next-prepared' % IDS[0], body), 'The editor leads to the next prepared reply')
for locale in ['de_DE', 'en_US']:
    for width in [1280, 390]:
        browse('editor', locale, width, f'/mail/compose/edit/id/{first}', f'prepare-next-{locale}-{width}')
# Sent from that draft (a recorded send; nothing reaches a server): the page of the sent message leads on as well, the page
# of a failed one does not.
sent = php(f"$db->insert('emailmessage', ['contactid' => 0, 'documentid' => 0, 'clientid' => 1, 'subject' => 'Antwort', 'body' => '', 'response' => 'sent']); $e = (int)$db->lastInsertId();"
           + f" $d = $db->fetchRow('SELECT mailboxid, revision FROM maildraft WHERE id = ?', [{first}]); $now = gmdate('Y-m-d H:i:s');"
           + f" $db->insert('mailsend', ['clientid' => 1, 'userid' => 3511, 'draftid' => {first}, 'revision' => (int)$d['revision'], 'fingerprint' => str_repeat('f', 64), 'mailboxid' => (int)$d['mailboxid'], 'kind' => 'reply',"
           + " 'emailmessageid' => $e, 'state' => 'accepted', 'messageid' => 'prepare-next@prepare-flow.test', 'created' => $now, 'finished' => $now]); echo json_encode([(int)$db->lastInsertId(), $e]);")
status, body, _ = editor.get(f'/mail/compose/view/id/{sent[0]}')
check(status == 200 and re.search(r'class="dw-btn dw-btn--primary" href="/mail/index/message/id/%d\?all=1&amp;view=open&amp;prepared=1" data-mail-next-prepared' % IDS[0], body), 'After sending: the next prepared reply')
for locale in ['de_DE', 'en_US']:
    for width in [1280, 390]:
        browse('editor', locale, width, f'/mail/compose/view/id/{sent[0]}', f'prepare-next-sent-{locale}-{width}')
php(f"$db->update('mailsend', ['state' => 'failed', 'error' => 'MAIL_SEND_FAILED'], ['id = ?' => {sent[0]}]); echo 'null';")
status, body, _ = editor.get(f'/mail/compose/view/id/{sent[0]}')
check(status == 200 and 'data-mail-next-prepared' not in body, 'Not sent: no way on from the page of the failed message')
php(f"$db->delete('mailsend', ['id = ?' => {sent[0]}]); $db->delete('emailmessage', ['id = ?' => {sent[1]}]); echo 'null';")
second = edited(editor.post('/mail/index/suggest', take(IDS[0])))
check(second is not None and 'data-mail-next-prepared' not in editor.get(f'/mail/compose/edit/id/{second}')[1], 'After the last one: no further way')
check('Angebot Verflüssiger' not in editor.get('/mail/index?all=1&view=open&prepared=1')[1], 'Taken ones leave the filter')
check(php("echo json_encode([(int)$db->fetchOne('SELECT COUNT(*) FROM mailsend')]);") == [seed['sends']] and php(worker) == 0, 'Nothing sent, no call')

# Later checks start without this mailbox's hints and with tenant 1's access as it was.
before = seed['before']
php(f"$db->update('mailbox', ['aimode' => 'off', 'autosuggest' => 0], ['id = ?' => {BOX}]);"
    + (f"$db->update('mailaiaccess', ['enabled' => {int(before['enabled'])}, 'dailylimit' => {int(before['dailylimit'])}, 'autosuggest' => {int(before['autosuggest'])}], ['clientid = ?' => 1]);" if before else "$db->delete('mailaiaccess', ['clientid = ?' => 1]);")
    + (f"$db->update('mailaiusage', ['calls' => {int(seed['usage'])}], ['clientid = ?' => 1, 'day = ?' => gmdate('Y-m-d')]);" if seed['usage'] is not None else "$db->delete('mailaiusage', ['clientid = ?' => 1, 'day = ?' => gmdate('Y-m-d')]);")
    + " echo 'null';")
print(f'PASS: {checks} reply preparation checks (link, page, start, notices, readers, Chromium de/en 1280/390, stand-in model only)')
