"""Immediate AI processing over loopback HTTP with the real ACL and CSRF plugins and a web server of its own with several
workers, then headless Chromium in German and English at 1280/390 px: a reply suggestion and a check of one message are
written at once (no cron) by the stand-in provider (ai_standin.php), the section is replaced without a reload, and a
second window shows the result by reading the section again. Exactly one provider call for a double click, a second
window, the cron at the same time and a request whose answer never reached the browser (504); the daily limit and the
slots are kept (the item stays for the cron, nothing is counted), provider errors and time limits are shown in words and
nothing is repeated on its own, a right withdrawn during the call drops the result, drafts stay as they are, nothing is
sent and the AI text stays inert. Refused: no token, readers, other tenants, guests. Times are measured without the
provider's own time. Synthetic data only; nothing reaches a network."""
from pathlib import Path
import html
import http.cookiejar
import http.server
import json
import os
import re
import socket
import subprocess
import sys
import threading
import time
import urllib.error
import urllib.parse
import urllib.request

work = Path(sys.argv[1]).resolve()
if not re.fullmatch(r'/tmp/dewawi-mail-[a-zA-Z0-9_]+', str(work)) or not re.fullmatch(r'http://127\.0\.0\.1:[0-9]+', sys.argv[2]):
    raise RuntimeError('Only the disposable local mail fixture is accepted')
root = Path(__file__).resolve().parents[2]
checks = 0


def check(ok, message):
    global checks
    checks += 1
    if not ok:
        raise AssertionError(message)


def php(code):
    result = subprocess.run(['php'], input='<?php require ' + json.dumps(str(root/'tests/mail/bootstrap.php')) + '; require ' + json.dumps(str(root/'tests/mail/ai_standin.php'))
                            + '; $db = Mail_Model_Database::adapter(); ' + code, capture_output=True, text=True, env=dict(os.environ, DEWAWI_MAIL_TEST=str(work)), timeout=120)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)
    return json.loads(result.stdout or 'null')


# A web server of this check with several workers, so a request may wait for the provider while others are answered.
with socket.socket() as probe:
    probe.bind(('127.0.0.1', 0))
    port = probe.getsockname()[1]
address = f'http://127.0.0.1:{port}'
log = (work/'ai-now-http.log').open('w')
server = subprocess.Popen(['php', '-S', f'127.0.0.1:{port}', str(root/'tests/mail/router.php')], env=dict(os.environ, DEWAWI_MAIL_TEST=str(work), DEWAWI_MAIL_REMOTE=address, PHP_CLI_SERVER_WORKERS='6'),
                          stdout=log, stderr=log)
script = work/'ai-standin.json'
calls_log = work/'ai-calls.log'
release = work/'ai-release'


def standin(*answers, default=None):
    script.write_text(json.dumps({'answers': list(answers), 'default': default or {'status': 'ok'}}))
    release.unlink(missing_ok=True)


def calls(kind=None):
    lines = [json.loads(line) for line in calls_log.read_text().splitlines()] if calls_log.exists() else []
    return len([line for line in lines if kind is None or line['kind'] == kind])


def wait_calls(count, kind=None, seconds=30):
    for _ in range(seconds * 20):
        if calls(kind) >= count:
            return True
        time.sleep(.05)
    return False


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Session:
    def __init__(self, actor, tenant=1, locale='de_DE'):
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        status, body, _ = self.get(f'/mail/index?actor={actor}&tenant={tenant}&locale={locale}')
        self.token = re.search(r'name="dewawi-csrf-token" content="([^"]+)"', body).group(1)

    def open(self, path, data=None, headers=None, timeout=60):
        request = urllib.request.Request(address + path, data=data, headers=headers or {}, method='POST' if data is not None else 'GET')
        try:
            response = self.opener.open(request, timeout=timeout)
        except urllib.error.HTTPError as error:
            response = error
        return response.status, response.read().decode(), response.headers

    def get(self, path):
        return self.open(path)

    def post(self, path, fields, token=True, script=False, timeout=60):
        if token:
            fields = dict(fields, _csrf=self.token)
        headers = {'Content-Type': 'application/x-www-form-urlencoded'} | ({'X-Requested-With': 'XMLHttpRequest'} if script else {})
        return self.open(path, urllib.parse.urlencode(fields).encode(), headers, timeout)


try:
    for _ in range(100):
        try:
            with socket.create_connection(('127.0.0.1', port), timeout=.2):
                break
        except OSError:
            time.sleep(.05)
    # 3451 edits and sends from "Sofort", 3452 reads it, 3453 belongs to tenant 2. Tenant 1 has its own AI access (a sealed
    # synthetic key that is never opened here: the stand-in answers).
    seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
// The AI access of tenant 1 as found: restored at the end.
$access = $db->fetchAll('SELECT * FROM mailaiaccess WHERE clientid = 1');
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 1000, ?, ?, ?, 4)'
	. ' ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = 1000, credential = COALESCE(credential, VALUES(credential)), modified = VALUES(modified)',
	[DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'fake-now-flow-' . bin2hex(random_bytes(12))), $now, $now]);
foreach ([3451 => 1, 3452 => 1, 3453 => 2] as $user => $client) $db->insert('user', ['id' => $user, 'name' => 'Person ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Sofort', 'address' => 'sofort@now-flow.test', 'type' => 'shared', 'aimode' => 'manual', 'created' => $now, 'sendmode' => 'own',
	'sendaddress' => 'sofort@now-flow.test', 'sendername' => 'Sofort Firma', 'sendsignature' => '<p>Ihr Team</p>', 'smtphost' => 'mail.test', 'smtpport' => 465, 'smtpsecure' => 'ssl', 'smtpauth' => 1,
	'smtpuser' => 'sofort@now-flow.test', 'imaphost' => 'mail.test', 'imapport' => 993, 'imapsecurity' => 'tls', 'imapuser' => 'sofort@now-flow.test', 'credentialsource' => 'imap', 'syncenabled' => 1, 'syncstatus' => 'ok',
	'lastsuccess' => $now, 'foldersync' => $now]);
$box = (int)$db->lastInsertId();
$db->update('mailbox', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'mailbox', $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$box]), 'synthetic-flow')], ['id = ?' => $box]);
foreach ([3451 => [1, 1], 3452 => [0, 0]] as $user => [$canWork, $canSend]) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => $user, 'canwork' => $canWork, 'cansend' => $canSend, 'created' => $now]);
$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $box, 'name' => 'INBOX', 'role' => 'inbox', 'pathdelimiter' => '/', 'uidvalidity' => 9, 'uidnext' => 900, 'servercount' => 12, 'pendingcount' => 0,
	'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
$ids = [];
foreach (range(1, 16) as $n) {
	$raw = "From: Kunde $n <kunde$n@kunde-now.test>\r\nTo: <sofort@now-flow.test>\r\nSubject: Termin Wartung $n\r\nMessage-ID: <now-flow-$n@kunde-now.test>\r\nDate: " . gmdate('D, d M Y H:i:s +0000', time() - 3600 * $n)
		. "\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nGuten Tag,\r\nbitte nennen Sie uns einen Termin für die Wartung Nummer $n.\r\nViele Grüße\r\nKunde $n\r\n";
	$ids[] = (new Mail_Service_Import($db))->import(1, $box, $raw, ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 9, 'uid' => 600 + $n, 'arrival' => true, 'seen' => false])['id'];
}
echo json_encode(['box' => $box, 'messages' => $ids, 'access' => $access, 'today' => (int)$db->fetchOne('SELECT calls FROM mailaiusage WHERE clientid = 1 AND day = ?', [gmdate('Y-m-d')])]);
''')
    BOX, M = seed['box'], seed['messages']
    editor, reader, foreign = Session(3451), Session(3452), Session(3453, tenant=2)
    english = Session(3451, locale='en_US')
    DRAFTS, SENDS = php("echo json_encode((int)$db->fetchOne('SELECT COUNT(*) FROM maildraft'));"), php("echo json_encode((int)$db->fetchOne('SELECT COUNT(*) FROM mailsend'));")
    usage = lambda: php("echo json_encode((int)$db->fetchOne('SELECT calls FROM mailaiusage WHERE clientid = 1 AND day = ?', [gmdate('Y-m-d')]));")
    suggestion = lambda message: php(f"echo json_encode($db->fetchRow('SELECT state, generation, error, detail, text FROM mailsuggest WHERE mailmessageid = {message} AND userid = 3451') ?: null);")
    hint = lambda message: php(f"echo json_encode($db->fetchRow('SELECT state, origin, attempts, error, summary, generation, nextattempt FROM mailai WHERE mailmessageid = {message}') ?: null);")
    cron = lambda: php('echo json_encode((new Mail_Service_AiWorker($db))->run(MailAiStandIn::factory($work)));')
    section = lambda body: (re.search(r'<section class="dw-mail-reply-suggest".*?</section>', body, re.S) or [''])[0]
    ai_section = lambda body: (re.search(r'<section class="dw-mail-ai.*?</section>', body, re.S) or [''])[0]
    form = lambda body, marker: dict(re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', (re.search(r'<form[^>]*' + marker + r'.*?</form>', body, re.S) or [''])[0]))
    ask = lambda message, session=editor: {k: html.unescape(v) for k, v in form(section(session.get(f'/mail/index/message/id/{message}')[1]), 'dw-mail-reply-suggest__request').items() if k != '_csrf'}
    seen = lambda message, session=editor: {k: html.unescape(v) for k, v in form(ai_section(session.get(f'/mail/index/message/id/{message}')[1]), 'action="[^"]*analyse').items() if k != '_csrf'}
    measured = {}

    # --- A reply suggestion at once ------------------------------------------------------------------------------------------
    standin()
    start = time.time()
    status, body, headers = editor.post('/mail/index/suggest', dict(ask(M[0]), tone='standard'), script=True)
    measured['suggestion_total'] = time.time() - start
    first = json.loads(calls_log.read_text().splitlines()[-1])['at']
    measured['suggestion_to_provider'] = first - start
    check(status == 200 and 'vielen Dank für Ihre Nachricht' in body and 'In Antwortentwurf übernehmen' in body and 'data-mail-reply-suggest-poll' not in body and '<html' not in body
          and headers.get('Cache-Control') == 'no-store' and suggestion(M[0])['state'] == 'done' and calls('suggest') == 1 and usage() == seed['today'] + 1,
          f'Written at once without the cron and returned as the section: {status} {suggestion(M[0])} {calls()}')
    check('name="_csrf"' in body and 'name="op" value="take"' in body, 'The returned section carries its forms with the token')
    check(cron()['suggested']['calls'] == 0, 'The cron finds nothing left to write')
    # A new suggestion in another tone without a script of the page: written at once too, back to the message.
    status, body, headers = editor.post('/mail/index/suggest', dict(ask(M[0]), tone='short'))
    check(status == 302 and 'notice=' not in headers.get('Location', '') and suggestion(M[0])['state'] == 'done' and suggestion(M[0])['generation'] == '2' and calls('suggest') == 2,
          f'A new suggestion is written at once as well: {headers.get("Location")} {suggestion(M[0])}')

    # --- Double click, a second window and the cron while the provider writes ----------------------------------------------------
    standin({'status': 'ok', 'hold': True})
    form1 = dict(ask(M[1]), tone='standard')
    answers = {}
    thread = threading.Thread(target=lambda: answers.update(first=editor.post('/mail/index/suggest', form1, script=True)))
    thread.start()
    check(wait_calls(3, 'suggest'), 'The first request reached the provider')
    second = editor.post('/mail/index/suggest', form1, script=True)
    other = Session(3451)
    window = other.post('/mail/index/suggest', form1, script=True)
    poll = editor.get(f'/mail/index/suggest/id/{M[1]}')
    check(second[0] == 200 and 'data-mail-reply-suggest-notice="suggest_pending"' in second[1] and 'data-mail-reply-suggest-state="running"' in second[1]
          and 'data-mail-reply-suggest-notice="suggest_pending"' in window[1], 'A double click and a second window start nothing: the section says it is being written')
    check(poll[0] == 200 and poll[2].get('Cache-Control') == 'no-store' and 'data-mail-reply-suggest-poll' in poll[1] and 'data-mail-reply-suggest-state="running"' in poll[1],
          'Reading the section again shows it is being written; never cached')
    during = cron()
    check(during['suggested']['calls'] == 0 and during['calls'] == 0, f'The cron at the same time makes no call: {during}')
    release.touch()
    thread.join(60)
    check(answers['first'][0] == 200 and 'vielen Dank für Ihre Nachricht' in answers['first'][1] and calls('suggest') == 3 and suggestion(M[1])['state'] == 'done',
          f'Exactly one call for the request, the double click, the second window and the cron: {calls("suggest")}')

    # --- No answer reaches the browser (a time limit of a proxy): the request is written, reading again shows it -------------
    standin({'status': 'ok', 'hold': True})
    form2 = dict(ask(M[2]), tone='standard')
    lost = {}

    def impatient():
        try:
            lost['answer'] = editor.post('/mail/index/suggest', form2, script=True, timeout=1)
        except (TimeoutError, socket.timeout, urllib.error.URLError) as error:
            lost['error'] = type(error).__name__
    thread = threading.Thread(target=impatient)
    thread.start()
    thread.join(10)
    check('error' in lost and wait_calls(4, 'suggest'), f'The browser gave up waiting: {lost}')
    release.touch()
    for _ in range(200):
        if suggestion(M[2])['state'] == 'done':
            break
        time.sleep(.05)
    poll = editor.get(f'/mail/index/suggest/id/{M[2]}')
    check('vielen Dank für Ihre Nachricht' in poll[1] and 'data-mail-reply-suggest-poll' not in poll[1] and calls('suggest') == 4 and cron()['suggested']['calls'] == 0,
          'Written although the answer was lost; reading again shows it; still exactly one call')

    # --- Daily limit and slots: the request stays for the cron, nothing is counted ------------------------------------------------
    standin()
    today = usage()
    php(f"$db->update('mailaiaccess', ['dailylimit' => {today}], ['clientid = ?' => 1]); echo 'null';")
    status, body, _ = editor.post('/mail/index/suggest', dict(ask(M[3]), tone='standard'), script=True)
    check(status == 200 and 'data-mail-reply-suggest-delay="limit"' in body and 'Tageskontingent ist ausgeschöpft' in body and 'ist angefordert.' in body and 'gleich geschrieben' not in body and 'data-mail-reply-suggest-poll' in body
          and suggestion(M[3])['state'] == 'queued' and calls('suggest') == 4 and usage() == today, 'Daily limit reached: queued with the reason, no call, nothing counted')
    php(f"$db->update('mailaiaccess', ['dailylimit' => 1000], ['clientid = ?' => 1]); echo 'null';")
    check(cron()['suggested']['done'] == 1 and suggestion(M[3])['state'] == 'done' and calls('suggest') == 5, 'The cron writes it once there is room')
    # All slots of the tenant, then of the installation taken by other requests (named locks of a second connection): queued,
    # said so, nothing reserved or counted, and the slot of the user taken first is free again.
    base_lock = "'dewawi-ai-' . substr(hash('sha256', (string)$db->fetchOne('SELECT DATABASE()')), 0, 16)"
    def hold(kind, count):
        holder = subprocess.Popen(['php', '-r', 'require ' + json.dumps(str(root/'tests/mail/bootstrap.php')) + f"; $db = Mail_Model_Database::adapter(); $base = {base_lock};"
                                   f" foreach (range(0, {count} - 1) as $slot) $db->fetchOne('SELECT GET_LOCK(?, 0)', [$base . '-{kind}-' . $slot]); echo \"held\\n\"; fgets(STDIN);"],
                                  stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True, env=dict(os.environ, DEWAWI_MAIL_TEST=str(work)))
        check(holder.stdout.readline().strip() == 'held', 'Slots taken: ' + kind)
        return holder
    free = lambda name: php(f"$base = {base_lock}; $free = (int)$db->fetchOne('SELECT GET_LOCK(?, 0)', [$base . '-{name}']); $db->fetchOne('SELECT RELEASE_LOCK(?)', [$base . '-{name}']); echo json_encode($free === 1);")
    for kind, count, nth in [('c1', 3, 5), ('i', 6, 5)]:
        holder = hold(kind, count)
        before = usage()
        status, body, _ = editor.post('/mail/index/suggest', dict(ask(M[4]), tone='standard'), script=True)
        check('data-mail-reply-suggest-notice="suggest_busy"' in body and 'im Hintergrund geschrieben' in body and suggestion(M[4])['state'] == 'queued' and calls('suggest') == nth
              and usage() == before, f'No free slot ({kind}): queued for the cron, said so, no call, nothing counted')
        check(free('u3451-0') and (kind == 'i' or free('c1-0') is False), f'No free slot ({kind}): the slot of the user taken first is free again')
        holder.stdin.write('\n')
        holder.stdin.flush()
        holder.wait(10)
        if kind == 'c1':
            php(f"$db->query('DELETE FROM mailsuggest WHERE mailmessageid = {M[4]}'); echo 'null';")
    check(cron()['suggested']['done'] == 1 and calls('suggest') == 6, 'The cron writes it')

    # --- Provider errors: shown in words, offered again, never repeated on its own ---------------------------------------------
    standin({'status': 'timeout'}, {'status': 'auth'})
    status, body, _ = editor.post('/mail/index/suggest', dict(ask(M[5]), tone='standard'), script=True)
    check(suggestion(M[5])['state'] == 'failed' and suggestion(M[5])['error'] == 'timeout' and 'data-mail-reply-suggest-failed="timeout"' in body
          and 'nicht rechtzeitig geantwortet' in body and 'name="op" value="request"' in body and calls('suggest') == 7, 'A time limit: failed, said so, asked again by the user only')
    status, body, _ = editor.post('/mail/index/suggest', dict(ask(M[5]), tone='standard'), script=True)
    check(suggestion(M[5])['error'] == 'auth' and 'Bitte die Administration informieren' in body and calls('suggest') == 8 and cron()['suggested']['calls'] == 0,
          'Access refused: failed with the hint for the administrator; the cron repeats nothing')
    english_body = section(english.get(f'/mail/index/message/id/{M[5]}')[1])
    check('Please inform your administrator' in english_body and 'could not be written' in english_body.lower() or 'Please inform your administrator' in english_body, 'English reason')

    # --- A right withdrawn during the call: the text is dropped; drafts stay; nothing is sent ----------------------------------
    php(f"mailActor(3451, 1); (new Mail_Service_Compose())->save(0, 0, ['kind' => 'reply', 'sourceid' => {M[6]}, 'identity' => 'mailbox:{BOX}', 'recipients' => 'kunde7@kunde-now.test', 'subject' => 'Re: Termin', 'body' => '<p>Mein Text.</p>']); echo 'null';")
    drafts = php(f"echo json_encode($db->fetchAll('SELECT id, body, revision FROM maildraft WHERE sourceid = {M[6]}'));")
    standin({'status': 'ok', 'sql': f'UPDATE mailboxuser SET canwork = 0 WHERE mailboxid = {BOX} AND userid = 3451'})
    status, body, _ = editor.post('/mail/index/suggest', dict(ask(M[6]), tone='standard'), script=True)
    check(suggestion(M[6])['state'] == 'discarded' and suggestion(M[6])['text'] is None and calls('suggest') == 9, f'Right withdrawn during the call: result dropped {suggestion(M[6])}')
    php(f"$db->update('mailboxuser', ['canwork' => 1], ['mailboxid = ?' => {BOX}, 'userid = ?' => 3451]); echo 'null';")
    standin()
    editor.post('/mail/index/suggest', dict(ask(M[6]), tone='standard'), script=True)
    check(suggestion(M[6])['state'] == 'done' and php(f"echo json_encode($db->fetchAll('SELECT id, body, revision FROM maildraft WHERE sourceid = {M[6]}'));") == drafts
          and php("echo json_encode((int)$db->fetchOne('SELECT COUNT(*) FROM mailsend'));") == SENDS, 'The open draft is untouched by a suggestion; nothing is sent')

    # --- The AI text stays inert in the page and in the draft -----------------------------------------------------------------
    payload = 'Guten Tag,\n<script>alert(1)</script> <img src=x onerror=alert(2)> [Termin](javascript:alert(3)) <a href="javascript:alert(4)">hier</a>\nMit freundlichen Grüßen'
    standin({'status': 'ok', 'data': {'reply': payload, 'missing': '<b>fett</b>'}})
    status, body, _ = editor.post('/mail/index/suggest', dict(ask(M[7]), tone='standard'), script=True)
    stored = suggestion(M[7])
    if stored['state'] == 'done':
        check('<script>alert' not in body and '<img src=x' not in body and 'href="javascript' not in body and '&lt;script&gt;' in body and '<b>fett' not in body, 'AI text shown escaped')
        take = {k: html.unescape(v) for k, v in form(section(editor.get(f'/mail/index/message/id/{M[7]}')[1]), 'dw-mail-reply-suggest__take').items() if k != '_csrf'}
        editor.post('/mail/index/suggest', take)
        draft = php(f"echo json_encode($db->fetchOne('SELECT body FROM maildraft WHERE sourceid = {M[7]} ORDER BY id DESC LIMIT 1'));") or ''
        check('<script' not in draft and '<img' not in draft and 'javascript:' not in draft.replace('javascript:alert(3)', '').replace('&quot;javascript:alert(4)&quot;', '') and '&lt;script&gt;' in draft,
              'Taken into the draft as text, nothing active: ' + draft[:200])
    else:
        check(stored['state'] == 'failed' and stored['error'] == 'invalid', f'Refused as unusable instead: {stored}')

    # --- Refusals ------------------------------------------------------------------------------------------------------------
    standin()
    before = calls()
    check(editor.post('/mail/index/suggest', dict(ask(M[8]), tone='standard'), token=False, script=True)[0] == 403 and suggestion(M[8]) is None, 'No token: refused, nothing stored')
    check(reader.post('/mail/index/suggest', {'id': M[8], 'op': 'request', 'tone': 'standard'}, script=True)[0] == 403 and reader.get(f'/mail/index/suggest/id/{M[8]}')[0] == 404, 'Readers: refused, nothing to read')
    check(foreign.post('/mail/index/suggest', {'id': M[8], 'op': 'request', 'tone': 'standard'}, script=True)[0] in (403, 404) and foreign.get(f'/mail/index/suggest/id/{M[0]}')[0] in (403, 404),
          'Other tenant: refused, nothing to read')
    guest = Session(3451)
    check(guest.get(f'/mail/index/suggest/id/{M[0]}?guest=1')[0] == 302, 'Signed out: to the login')
    php(f"$db->update('mailboxuser', ['canwork' => 0], ['mailboxid = ?' => {BOX}, 'userid = ?' => 3451]); echo 'null';")
    check(editor.get(f'/mail/index/suggest/id/{M[0]}')[0] == 404, 'A right withdrawn: the section is no longer read')
    php(f"$db->update('mailboxuser', ['canwork' => 1], ['mailboxid = ?' => {BOX}, 'userid = ?' => 3451]); echo 'null';")
    check(Session(3451, tenant=2).get(f'/mail/index/suggest/id/{M[0]}')[0] in (403, 404), 'Switched to another company: nothing to read')
    check(calls() == before, 'No call for any refused request')
    # Reading the section (the page polls it) changes nothing, whatever its state, and offers only GET, HEAD and POST.
    sums = lambda: php("echo json_encode($db->fetchAll('CHECKSUM TABLE mailsuggest, mailai, mailaiusage, mailaifailure, maildraft, mailsend, mailmessage, mailmessageuser, mailboxuser'));")
    taken = sums()
    for message in [M[0], M[1], M[5]]:
        check(editor.get(f'/mail/index/suggest/id/{message}')[0] == 200, 'Section read')
    # A GET with the fields of a request, even with the token, still only reads; without a message it finds nothing.
    check(editor.get(f'/mail/index/suggest/id/{M[2]}?' + urllib.parse.urlencode({'op': 'request', 'tone': 'standard', 'generation': 0, 'shown': 'x', '_csrf': editor.token}))[0] == 200 and editor.get('/mail/index/suggest')[0] == 404, 'GET with request fields reads only')
    check(sums() == taken and calls() == before, 'Reading done and failed suggestions writes nothing and calls nothing')
    request = urllib.request.Request(f'{address}/mail/index/suggest/id/{M[0]}', data=b'', method='PUT')
    try:
        editor.opener.open(request, timeout=30)
        put = None
    except urllib.error.HTTPError as error:
        put = error
    # Other methods end before the controller (application/plugins/Csrf.php, for every route: 405, Allow POST).
    head = urllib.request.Request(f'{address}/mail/index/suggest/id/{M[0]}', method='HEAD')
    check(put is not None and put.code == 405 and editor.opener.open(head, timeout=30).status == 200 and sums() == taken, 'Other methods refused, HEAD answered, nothing written')

    # --- A check of one message at once ---------------------------------------------------------------------------------------
    standin()
    start = time.time()
    status, body, headers = editor.post('/mail/index/analyse', seen(M[8]) | {'id': M[8]}, script=True)
    measured['check_total'] = time.time() - start
    measured['check_to_provider'] = json.loads(calls_log.read_text().splitlines()[-1])['at'] - start
    check(status == 200 and 'Der Absender bittet um einen Termin.' in body and hint(M[8])['state'] == 'done' and calls('check') == 1 and headers.get('Cache-Control') == 'no-store',
          f'Checked at once and returned as the section: {hint(M[8])}')
    again = editor.post('/mail/index/analyse', seen(M[8]) | {'id': M[8]}, script=True)
    check(hint(M[8])['state'] == 'done' and calls('check') == 2 and 'Der Absender bittet um einen Termin.' in again[1], 'Checked again at once on request')
    old = {'id': M[9]} | seen(M[9])
    standin({'status': 'ok', 'hold': True})
    thread = threading.Thread(target=lambda: answers.update(check=editor.post('/mail/index/analyse', old, script=True)))
    thread.start()
    check(wait_calls(3, 'check'), 'The check reached the provider')
    double = editor.post('/mail/index/analyse', old, script=True)
    during = cron()
    release.touch()
    thread.join(60)
    check(double[0] == 200 and during['calls'] == 0 and calls('check') == 3 and hint(M[9])['state'] == 'done', f'Double click and the cron during the call: one call {during}')
    standin({'status': 'timeout'})
    editor.post('/mail/index/analyse', seen(M[10]) | {'id': M[10]}, script=True)
    state = hint(M[10])
    check(state['state'] == 'waiting' and state['error'] == 'timeout' and state['nextattempt'] is not None and calls('check') == 4, f'A time limit: the usual later retry, none at once: {state}')
    check(reader.post('/mail/index/analyse', seen(M[11], editor) | {'id': M[11]}, script=True)[0] == 403 and editor.post('/mail/index/analyse', seen(M[11]) | {'id': M[11]}, token=False, script=True)[0] == 403
          and hint(M[11]) is None and calls('check') == 4, 'Readers and requests without token check nothing')

    # --- The list: state of open and failed checks beside the subject, AI quick filters -----------------------------------------
    row = lambda body, n: (re.search(r'<tr[^>]*>(?:(?!</tr>).)*Termin Wartung ' + str(n) + r'</a>.*?</tr>', body, re.S) or [''])[0]
    status, body, _ = editor.get(f'/mail/index?mailbox={BOX}')
    check(status == 200 and 'data-mail-ai-state="pending">KI · Prüfung wartet<' in row(body, 11) and 'data-mail-ai-state' not in row(body, 10)
          and 'KI · Service' in row(body, 10) and 'data-mail-ai-state' not in row(body, 12), 'List: a waiting check named beside the subject, a result as before, an unchecked row without a tag')
    php(f"$db->update('mailai', ['state' => 'failed', 'nextattempt' => null], ['mailmessageid = ?' => {M[10]}]); echo 'null';")
    quick = dict((name, html.unescape(href)) for href, name in re.findall(r'href="([^"]*)" aria-pressed="false" data-mail-quick="([a-z]+)"', editor.get(f'/mail/index?mailbox={BOX}')[1]))
    check(sorted(quick) == ['failed', 'reply', 'unchecked', 'urgent', 'werbung'] and 'aistate=failed' in quick['failed'] and 'aicategory=Werbung' in quick['werbung'] and f'mailbox={BOX}' in quick['unchecked'],
          f'Quick filters offered: {quick}')
    status, body, _ = editor.get(quick['failed'])
    pressed = re.findall(r'href="([^"]*)" aria-pressed="true" data-mail-quick="([a-z]+)"', body)
    check(status == 200 and 'data-mail-ai-state="failed">KI · Prüfung fehlgeschlagen<' in row(body, 11) and row(body, 10) == '' and row(body, 12) == ''
          and len(pressed) == 1 and pressed[0][1] == 'failed' and 'aistate' not in html.unescape(pressed[0][0]), f'Quick filter "failed": the failed check only, a second click clears it {pressed}')
    check(f'mailbox={BOX}' in html.unescape(dict((n, h) for h, n in re.findall(r'href="([^"]*)" aria-pressed="false" data-mail-quick="([a-z]+)"', editor.get(f'/mail/index?mailbox={BOX}&q=Wartung')[1]))['unchecked'])
          and 'q=Wartung' in html.unescape(dict((n, h) for h, n in re.findall(r'href="([^"]*)" aria-pressed="false" data-mail-quick="([a-z]+)"', editor.get(f'/mail/index?mailbox={BOX}&q=Wartung')[1]))['unchecked']),
          'Quick filters keep the search')
    check('data-mail-ai-state="failed"' in row(reader.get(f'/mail/index?mailbox={BOX}')[1], 11) and 'data-mail-quick' in reader.get(f'/mail/index?mailbox={BOX}')[1], 'Readers see the same state and filters')
    check('data-mail-ai-state="failed">AI · check failed<' in row(english.get(f'/mail/index?mailbox={BOX}')[1], 11), 'English state')
    php(f"$db->update('mailbox', ['aimode' => 'off'], ['id = ?' => {BOX}]); echo 'null';")
    check('data-mail-ai-state' not in editor.get(f'/mail/index?mailbox={BOX}')[1], 'Hints off: no state shown')
    php(f"$db->update('mailbox', ['aimode' => 'manual'], ['id = ?' => {BOX}]); echo 'null';")

    # The time limit of the check above paused the company for 5 minutes (as the cron would): requests wait meanwhile. A change
    # of the access (the administrator stores a key or saves) ends the pause.
    check(php('echo json_encode(Mail_Service_AiWorker::pauses($db)[1][\'reason\'] ?? null);') == 'timeout', 'A time limit pauses the company')
    php("$db->update('mailaiaccess', ['modified' => gmdate('Y-m-d H:i:s', time() + 1)], ['clientid = ?' => 1]); echo 'null';")
    time.sleep(1.2)
    check(php('echo json_encode(Mail_Service_AiWorker::pauses($db));') == [], 'The pause ends with a change of the access')
    # --- Browser: request on the page, the section replaced, a second window reads it again --------------------------------------
    shots = work/'screenshots'
    shots.mkdir(exist_ok=True)
    chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']
    flow_script = r"""
(async()=>{const result=document.getElementById('result');const one=document.getElementById('one');const two=document.getElementById('two');const errors=[];
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 const loaded=(frame)=>new Promise(resolve=>{frame.onload=()=>setTimeout(resolve,300)});
 const until=async(test,what)=>{for(let i=0;i<400;i++){if(test())return;await new Promise(r=>setTimeout(r,100))}throw new Error('Waited for '+what+': '+[...document.querySelectorAll('iframe')].map(f=>((f.contentDocument.querySelector('#mail-reply-suggest')||{}).textContent||'').replace(/\s+/g,' ').slice(0,300)).join(' | ')+' AJAX: '+(window.ajaxLog||[]).join(' ; '))};
 try {
  let load=loaded(one);one.src=PATH;await load;one.contentWindow.addEventListener('error',e=>errors.push(e.message));
  window.ajaxLog=[];one.contentWindow.jQuery(one.contentDocument).on('ajaxComplete',(e,xhr,s)=>window.ajaxLog.push(s.type+' '+s.url.replace(/^.*\/mail\//,'')+' '+xhr.status+' '+(xhr.responseText||'').replace(/\s+/g,' ').slice(0,120)));
  const doc=()=>one.contentDocument;one.contentWindow.kept=1;
  const formOne=doc().querySelector('form.dw-mail-reply-suggest__request');check(formOne,'Request form');
  const called=async(after)=>Number(await (await fetch(CALLED+'?after='+after,{cache:'no-store'})).text());const before=await called(-1);
  formOne.querySelector('button[type=submit]').click();
  await until(()=>doc().querySelector('[data-mail-reply-suggest-sending]'),'the status while writing');
  check(doc().querySelector('[data-mail-reply-suggest-sending]').textContent.includes(WRITING)&&formOne.hidden,'Status shown, no second request offered');
  // The status is the page's own, shown before its request reaches the server: the second window reads the page once the
  // held request called the stand-in, so its pending suggestion is stored; else it may read the page first.
  check(await called(before)>before,'The request reached the server');
  load=loaded(two);two.src=PATH;await load;
  check(two.contentDocument.querySelector('#mail-reply-suggest[data-mail-reply-suggest-poll]'),'The second window shows it is being written');
  await fetch('/ai-release');
  await until(()=>doc().querySelector('[data-mail-reply-suggest]'),'the suggestion in the first window');
  check(one.contentWindow.kept===1,'No reload of the first window');
  check(doc().querySelector('[data-mail-reply-suggest]').textContent.includes(TEXT),'The suggestion is shown');
  await until(()=>two.contentDocument.querySelector('[data-mail-reply-suggest]'),'the suggestion in the second window');
  const ai=doc().querySelector('#mail-ai form');check(ai,'Check form');
  ai.querySelector('button').click();
  await until(()=>doc().querySelector('#mail-ai .dw-mail-ai__summary'),'the check result');
  check(one.contentWindow.kept===1&&!errors.length,'Checked without a reload, no script errors '+errors.join(';'));
  check(doc().documentElement.scrollWidth<=one.clientWidth+1,'Fits the width');
  result.textContent='PASS';
 } catch (error) { result.textContent='FAIL: '+error.message+' '+errors.join(';'); }
 fetch(REPORT+'?'+encodeURIComponent(result.textContent),{mode:'no-cors'});
})();
"""
    # In real time, its result reported to this check (as in tests/mail/triage_flow.py): headless Chromium holds its virtual
    # time while a request is open, so with the held request the page's timers, the second window and the release would
    # wait for its answer, and the second window could read the suggestion already written. The page waits for the call of
    # the stand-in here too (/called: the number of calls once it exceeds ?after, at most 60 s, as a held answer), not at the
    # test web server: a worker of the PHP web server may take a request that arrives with the held one and answer it only
    # after that.
    reports = []

    class Report(http.server.BaseHTTPRequestHandler):
        def do_GET(self):
            if self.path.startswith('/called?'):
                after = int(urllib.parse.parse_qs(self.path.split('?', 1)[1])['after'][0])
                for _ in range(600):
                    if calls() > after:
                        break
                    time.sleep(.1)
                self.send_response(200)
                self.send_header('Access-Control-Allow-Origin', '*')
                self.send_header('Content-Type', 'text/plain')
                self.end_headers()
                self.wfile.write(str(calls()).encode())
                return
            reports.append(urllib.parse.unquote(self.path.split('?', 1)[1]))
            self.send_response(204)
            self.end_headers()

        def log_message(self, *args):
            pass

    receiver = http.server.ThreadingHTTPServer(('127.0.0.1', 0), Report)
    threading.Thread(target=receiver.serve_forever, daemon=True).start()
    browsers = [0, 1, 2, 3]
    for locale, writing, text in [('de_DE', 'Vorschlag wird geschrieben', 'vielen Dank'), ('en_US', 'Writing the suggestion', 'vielen Dank')]:
        for width in [1280, 390]:
            message = M[12 + browsers.pop(0)]
            # Held until the second window showed that it is being written, however long loading takes on a busy machine.
            standin({'status': 'ok', 'hold': True})
            path = f'/mail/index/message/id/{message}?actor=3451&tenant=1&locale={locale}'
            (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><pre id="result">PENDING</pre><iframe id="one" style="width:%dpx;height:1300px;border:0"></iframe><iframe id="two" style="width:%dpx;height:400px;border:0"></iframe><script>%s</script>'
                                             % (width, width, flow_script.replace('PATH', json.dumps(path)).replace('WRITING', json.dumps(writing)).replace('TEXT', json.dumps(text))
                                                .replace('REPORT', json.dumps(f'http://127.0.0.1:{receiver.server_address[1]}/report'))
                                                .replace('CALLED', json.dumps(f'http://127.0.0.1:{receiver.server_address[1]}/called'))))
            reports.clear()
            browser = subprocess.Popen(chromium + ['--user-data-dir='+str(work/f'chromium-now-{locale}-{width}'), address+'/browser.html'], stdout=subprocess.DEVNULL, stderr=subprocess.PIPE, text=True)
            for _ in range(3600):
                if reports:
                    break
                time.sleep(.05)
            browser.terminate()
            stderr = browser.communicate(timeout=20)[1]
            check(reports and reports[0] == 'PASS', f'Browser {locale} {width}: ' + (reports[0] if reports else stderr[-2000:]))
            frame = work/'browser.html'
            frame.write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{border:0;display:block}</style><iframe id="f" style="width:%dpx;height:100vh" src="%s"></iframe>'
                             '<script>document.getElementById("f").onload=function(){this.contentDocument.querySelector("#mail-reply-suggest").scrollIntoView()}</script>' % (width, path))
            subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{1000 if width > 500 else 1400}', '--screenshot='+str(shots/f'ai-now-{locale[:2]}-{width}.png'),
                                       '--user-data-dir='+str(work/f'chromium-now-shot-{width}'), address+'/browser.html'], capture_output=True, timeout=60)
    receiver.shutdown()
    quick_script = r"""
(async()=>{const result=document.getElementById('result');const one=document.getElementById('one');const errors=[];
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 const until=async(test,what)=>{for(let i=0;i<300;i++){if(test())return;await new Promise(r=>setTimeout(r,100))}throw new Error('Waited for '+what+': '+[...document.querySelectorAll('iframe')].map(f=>((f.contentDocument.querySelector('#mail-reply-suggest')||{}).textContent||'').replace(/\s+/g,' ').slice(0,300)).join(' | ')+' AJAX: '+(window.ajaxLog||[]).join(' ; '))};
 try {
  await new Promise(resolve=>{one.onload=()=>setTimeout(resolve,300);one.src=PATH});
  const win=one.contentWindow,doc=()=>one.contentDocument;win.kept=1;win.addEventListener('error',e=>errors.push(e.message));
  const subjects=()=>[...doc().querySelectorAll('tbody tr[data-mail-row]')].map(r=>r.textContent).join('|');
  check(subjects().includes('Termin Wartung 12'),'The whole list first');
  doc().querySelector('[data-mail-quick=failed]').click();
  await until(()=>win.location.search.includes('aistate=failed')&&!subjects().includes('Termin Wartung 12'),'the failed checks');
  const chip=doc().querySelector('[data-mail-quick=failed]');
  check(win.kept===1&&subjects().includes('Termin Wartung 11')&&chip.getAttribute('aria-pressed')==='true'&&doc().activeElement===chip,'Filtered without a reload, the filter keeps the focus');
  const tick=[...doc().querySelectorAll('tbody tr[data-mail-row]')].find(r=>r.textContent.includes('Termin Wartung 11')).querySelector('input[name="pick[]"]');
  check(tick&&!tick.disabled,'The row can be ticked for a further step');
  check(doc().documentElement.scrollWidth<=one.clientWidth+1,'Fits the width');
  chip.click();
  await until(()=>!win.location.search.includes('aistate')&&subjects().includes('Termin Wartung 12'),'the whole list again');
  check(win.kept===1&&!errors.length,'Cleared without a reload, no script errors '+errors.join(';'));
  result.textContent='PASS';
 } catch (error) { result.textContent='FAIL: '+error.message+' '+errors.join(';'); }
})();
"""
    for width in [1280, 390]:
        path = f'/mail/index?mailbox={BOX}&actor=3451&tenant=1&locale=de_DE'
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><pre id="result">PENDING</pre><iframe id="one" style="width:%dpx;height:1200px;border:0"></iframe><script>%s</script>'
                                       % (width, quick_script.replace('PATH', json.dumps(path))))
        browser = subprocess.run(chromium + ['--virtual-time-budget=40000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-quick-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=180)
        match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
        check(match and match.group(1) == 'PASS', f'Quick filter browser {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{border:0;display:block}</style><iframe style="width:%dpx;height:100vh" src="%s"></iframe>' % (width, path.replace('?', '?aistate=failed&')))
        subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{1000 if width > 500 else 1400}', '--screenshot='+str(shots/f'ai-quick-{width}.png'),
                                   '--user-data-dir='+str(work/f'chromium-now-shot-{width}'), address+'/browser.html'], capture_output=True, timeout=60)
    # --- Administration: failed and manual messages by cause, earlier failures apart from new ones (states as on 17.12) -------
    php(f"$db->query(\"UPDATE mailai SET state = 'failed', error = 'invalid', detail = NULL, checked = NULL, finished = '2026-12-17 09:00:00' WHERE mailmessageid IN ({M[13]}, {M[12]})\");"
        f" $db->query(\"UPDATE mailai SET state = 'failed', error = 'invalid', detail = 'length', checked = NULL, finished = '2026-12-17 20:00:00' WHERE mailmessageid = {M[14]}\");"
        f" $db->query(\"UPDATE mailai SET state = 'failed', error = 'invalid', detail = 'json', checked = NULL, finished = '2026-12-21 08:00:00' WHERE mailmessageid = {M[10]}\");"
        f" $db->query(\"UPDATE mailai SET state = 'manual', error = 'attachment', detail = NULL, checked = NULL, finished = '2026-12-20 08:00:00' WHERE mailmessageid = {M[15]}\"); echo 'null';")
    # Failed and manual messages that earlier suites of this run left in the tenant are set aside for the comparison only.
    seeded = ', '.join(str(M[i]) for i in (10, 12, 13, 14, 15))
    aside = php(f"echo json_encode($db->fetchPairs(\"SELECT id, state FROM mailai WHERE clientid = 1 AND state IN ('failed', 'manual') AND checked IS NULL AND mailmessageid NOT IN ({seeded})\") ?: new stdClass());")
    if aside:
        php(f"$db->query(\"UPDATE mailai SET state = 'discarded' WHERE id IN ({', '.join(aside)})\"); echo 'null';")
    try:
        admin = Session(4)
        status, page, _ = admin.get('/admin/ai/index')
    finally:
        for job, state in aside.items():
            php(f"$db->update('mailai', ['state' => '{state}'], ['id = ?' => {int(job)}]); echo 'null';")
    # Dropped checks are listed apart (tests/mail/ai_skipped.py); here the failed and manual ones.
    causes = {cause: earlier for cause, earlier in re.findall(r'<li data-ai-cause="([^"]+)"( data-ai-earlier)?>', page) if not cause.startswith('discarded:')}
    check(status == 200 and causes == {'failed:invalid': ' data-ai-earlier', 'failed:invalid.length': ' data-ai-earlier', 'failed:invalid.json': '', 'manual:attachment': ''}
          and '2 × Antwort nicht verwendbar (zuletzt 2026-12-17)' in page and 'Grund wurde vor 1.2.0 noch nicht erfasst' in page and 'werden seit 1.2.0 weggelassen' in page
          and '1 × Inhalt nur im Anhang (zuletzt 2026-12-20)' in page and 'keine Anfrage verbraucht' in page and 'data-ai-causes open' in page, f'Administration: causes apart, earlier failures named {causes}')
    check('Termin Wartung' not in page and 'kunde-now.test' not in page, 'Administration: no message content')
    body = editor.get(f'/mail/index?mailbox={BOX}')[1]
    check('data-mail-ai-state="manual" data-mail-ai-reason="attachment">KI · manuell prüfen: Inhalt nur im Anhang<' in row(body, 16) and 'data-mail-ai-state="failed"' in row(body, 15),
          'List: manual apart from failed, with its reason')
    # Each known reason in short; an unknown one keeps the general text (never the stored detail).
    try:
        for error, text in (('credentials', 'manuell prüfen: Zugangsdaten vermutet, nicht an die KI gesendet'), ('empty', 'manuell prüfen: kein eigener Text'), ('other', 'manuell prüfen, nicht an die KI gesendet')):
            php(f"$db->update('mailai', ['error' => '{error}'], ['mailmessageid = ?' => {M[15]}]); echo 'null';")
            listed = row(editor.get(f'/mail/index?mailbox={BOX}')[1], 16)
            check(f'data-mail-ai-state="manual"{"" if error == "other" else f" data-mail-ai-reason=\"{error}\""}>KI · {text}<' in listed, f'List: manual reason {error}')
    finally:
        php(f"$db->update('mailai', ['error' => 'attachment'], ['mailmessageid = ?' => {M[15]}]); echo 'null';")
    check(editor.get(f'/admin/ai/index')[0] in (302, 403, 404), 'Administration only for administrators')
    # Every page of the flow without a PHP warning, notice or deprecation (the server log is printed only on a failure).
    warnings = [line for line in (work/'ai-now-http.log').read_text().splitlines() if any(kind in line for kind in ('PHP Warning', 'PHP Notice', 'PHP Deprecated'))]
    check(not warnings, f'{len(warnings)} PHP warnings of the pages: ' + '\n'.join(warnings[:5]))
    print('Measured (seconds, stand-in without delay): ' + json.dumps({key: round(value, 3) for key, value in measured.items()}))
    print(f'PASS: {checks} immediate AI processing HTTP, concurrency, limit, error, rights and browser checks; screenshots in {shots}')
finally:
    # Also after a failed check, so the following flows find the shared fixture as before (no AI access of tenant 1).
    script.unlink(missing_ok=True)
    release.touch()
    server.terminate()
    server.wait(timeout=20)
    release.unlink(missing_ok=True)
    if 'BOX' in globals():
        php(f"$db->query('DELETE FROM mailsuggest WHERE mailboxid = {BOX}'); $db->query('DELETE FROM mailai WHERE mailboxid = {BOX}'); $db->update('mailbox', ['aimode' => 'off'], ['id = ?' => {BOX}]); $db->query('DELETE FROM mailaiaccess WHERE clientid = 1');"
            f" foreach (json_decode({json.dumps(json.dumps(seed['access']))}, true) as $row) $db->insert('mailaiaccess', $row); echo 'null';")
    log.close()
