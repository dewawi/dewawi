"""Unexpected faults of an immediate AI check or reply suggestion over loopback HTTP with the real ACL and CSRF plugins, a web
server of its own and the stand-in provider (ai_standin.php): a fault of DEWAWI after the call (an exception, an error of the
program), a fault of the database after it and the time limit of PHP during it, and a fault before the call. Each ends as
a failed check with a fixed reason in words (no server error page for the page's own request, no endless "running"), the
slots are free again, an earlier result stays, exactly one call is made and counted and nothing is repeated on its own,
by the cron or by "Sofort": the user asks again (a new generation). A fault before the call counts nothing. A late
outcome of an older generation changes nothing, the cron goes on after a fault, an interrupted revision keeps its text,
the log names class and place only. Browser in German and English at 1280/390 px: the page shows the failed state after
the request ended without an answer, and the error page leads back to the message. Synthetic data only."""
from pathlib import Path
import html
import http.cookiejar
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


with socket.socket() as probe:
    probe.bind(('127.0.0.1', 0))
    port = probe.getsockname()[1]
address = f'http://127.0.0.1:{port}'
log_path = work/'ai-fault-http.log'
log = log_path.open('w')
server = subprocess.Popen(['php', '-S', f'127.0.0.1:{port}', str(root/'tests/mail/router.php')], env=dict(os.environ, DEWAWI_MAIL_TEST=str(work), DEWAWI_MAIL_REMOTE=address, PHP_CLI_SERVER_WORKERS='4'),
                          stdout=log, stderr=log)
script = work/'ai-standin.json'
calls_log = work/'ai-calls.log'
release = work/'ai-release'


def standin(*answers, default=None):
    script.write_text(json.dumps({'answers': list(answers), 'default': default or {'status': 'ok'}}))
    release.unlink(missing_ok=True)


# Calls of this check only: earlier flows of the same fixture wrote to the same log.
baseline = {}


def calls(kind=None):
    lines = [json.loads(line) for line in calls_log.read_text().splitlines()] if calls_log.exists() else []
    return len([line for line in lines if kind is None or line['kind'] == kind]) - baseline.get(kind, 0)


def wait_calls(count, seconds=30):
    for _ in range(seconds * 20):
        if calls() >= count:
            return True
        time.sleep(.05)
    return False


def until(test, seconds=20):
    for _ in range(seconds * 10):
        value = test()
        if value:
            return value
        time.sleep(.1)
    return test()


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

    def post(self, path, fields, script=False):
        headers = {'Content-Type': 'application/x-www-form-urlencoded'} | ({'X-Requested-With': 'XMLHttpRequest'} if script else {})
        return self.open(path, urllib.parse.urlencode(dict(fields, _csrf=self.token)).encode(), headers)


try:
    for _ in range(100):
        try:
            with socket.create_connection(('127.0.0.1', port), timeout=.2):
                break
        except OSError:
            time.sleep(.05)
    baseline.update({kind: calls(kind) for kind in [None, 'check', 'suggest']})
    seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
$access = $db->fetchAll('SELECT * FROM mailaiaccess WHERE clientid = 1');
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 1000, ?, ?, ?, 4)'
	. ' ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = 1000, credential = COALESCE(credential, VALUES(credential)), modified = VALUES(modified)',
	[DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'fake-now-fault-' . bin2hex(random_bytes(12))), $now, $now]);
$db->insert('user', ['id' => 3461, 'name' => 'Person 3461', 'password' => 'fixture', 'clientid' => 1, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
// A sender of its own: reply suggestions are offered only with a usable sender.
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Fehlerfall', 'address' => 'fehler@now-fault.test', 'type' => 'shared', 'aimode' => 'manual', 'created' => $now, 'sendmode' => 'own',
	'sendaddress' => 'fehler@now-fault.test', 'sendername' => 'Fehlerfall Firma', 'smtphost' => 'mail.test', 'smtpport' => 465, 'smtpsecure' => 'ssl', 'smtpauth' => 1, 'smtpuser' => 'fehler@now-fault.test',
	'imaphost' => 'mail.test', 'imapport' => 993, 'imapsecurity' => 'tls', 'imapuser' => 'fehler@now-fault.test', 'credentialsource' => 'imap', 'syncenabled' => 1, 'syncstatus' => 'ok', 'lastsuccess' => $now, 'foldersync' => $now]);
$box = (int)$db->lastInsertId();
$db->update('mailbox', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'mailbox', $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$box]), 'synthetic-fault')], ['id = ?' => $box]);
$db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => 3461, 'canwork' => 1, 'cansend' => 1, 'created' => $now]);
$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $box, 'name' => 'INBOX', 'role' => 'inbox', 'pathdelimiter' => '/', 'uidvalidity' => 11, 'uidnext' => 900, 'servercount' => 14, 'pendingcount' => 0,
	'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
$ids = [];
foreach (range(1, 14) as $n) {
	$raw = "From: Kundin $n <kundin$n@kunde-fault.test>\r\nTo: <fehler@now-fault.test>\r\nSubject: Vertrauliche Anfrage $n\r\nMessage-ID: <now-fault-$n@kunde-fault.test>\r\nDate: " . gmdate('D, d M Y H:i:s +0000', time() - 3600 * $n)
		. "\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nGuten Tag,\r\nbitte nennen Sie uns einen Termin für die Wartung Nummer $n.\r\nViele Grüße\r\nKundin $n\r\n";
	$ids[] = (new Mail_Service_Import($db))->import(1, $box, $raw, ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 11, 'uid' => 700 + $n, 'arrival' => true, 'seen' => false])['id'];
}
echo json_encode(['box' => $box, 'messages' => $ids, 'access' => $access]);
''')
    BOX, M = seed['box'], seed['messages']
    editor, english = Session(3461), Session(3461, locale='en_US')
    day = "gmdate('Y-m-d')"
    usage = lambda: php(f"echo json_encode(array_map('intval', $db->fetchRow('SELECT calls, failures FROM mailaiusage WHERE clientid = 1 AND day = ?', [{day}]) ?: ['calls' => 0, 'failures' => 0]));")
    failures = lambda: php(f"echo json_encode((object)array_map('intval', $db->fetchPairs(\"SELECT CONCAT(error, '.', detail), count FROM mailaifailure WHERE clientid = 1 AND day = ?\", [{day}])));")
    hint = lambda message: php(f"echo json_encode($db->fetchRow('SELECT id, state, error, detail, generation, attempts, nextattempt, summary, checked FROM mailai WHERE mailmessageid = {message}') ?: null);")
    suggestion = lambda message: php(f"echo json_encode($db->fetchRow('SELECT id, state, generation, error, detail, text, finished FROM mailsuggest WHERE mailmessageid = {message} AND userid = 3461') ?: null);")
    cron = lambda: php('echo json_encode((new Mail_Service_AiWorker($db))->run(MailAiStandIn::factory($work)));')
    ai_section = lambda body: (re.search(r'<section class="dw-mail-ai.*?</section>', body, re.S) or [''])[0]
    suggest_section = lambda body: (re.search(r'<section class="dw-mail-reply-suggest".*?</section>', body, re.S) or [''])[0]
    form = lambda body, marker: dict(re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', (re.search(r'<form[^>]*' + marker + r'.*?</form>', body, re.S) or [''])[0]))
    seen = lambda message: {k: html.unescape(v) for k, v in form(ai_section(editor.get(f'/mail/index/message/id/{message}')[1]), 'action="[^"]*analyse').items() if k != '_csrf'} | {'id': message}
    ask = lambda message: dict({k: html.unescape(v) for k, v in form(suggest_section(editor.get(f'/mail/index/message/id/{message}')[1]), 'dw-mail-reply-suggest__request').items() if k != '_csrf'}, tone='standard')
    base_lock = "'dewawi-ai-' . substr(hash('sha256', (string)$db->fetchOne('SELECT DATABASE()')), 0, 16)"
    free = lambda: php(f"$base = {base_lock}; $free = true; foreach (['u3461-0', 'c1-0', 'c1-1', 'c1-2', 'i-0'] as $name) {{ $free = $free && (int)$db->fetchOne('SELECT GET_LOCK(?, 0)', [$base . '-' . $name]) === 1;"
                       " $db->fetchOne('SELECT RELEASE_LOCK(?)', [$base . '-' . $name]); } echo json_encode($free);")
    INTERNAL = 'unerwarteter Fehler aufgetreten; ob die Anfrage beim KI-Dienst verarbeitet wurde, ist unklar'
    COST = 'möglicherweise schon verarbeitet und berechnet'

    # --- A fault of DEWAWI after the call: an earlier result stays, one call, counted as a failure, never repeated ---------------
    standin()
    editor.post('/mail/index/analyse', seen(M[0]), script=True)
    first = hint(M[0])
    check(first['state'] == 'done' and calls() == 1, f'A first result: {first}')
    before, failed_before = usage(), failures()
    standin({'status': 'ok', 'throw': 'runtime'})
    status, body, headers = editor.post('/mail/index/analyse', seen(M[0]), script=True)
    state = hint(M[0])
    check(status == 200 and '<html' not in body and (state['state'], state['error'], state['detail']) == ('failed', 'internal', 'runtime') and state['nextattempt'] is None
          and int(state['generation']) == int(first['generation']) + 1 and calls() == 2, f'Ended as failed/internal, returned as the section: {status} {state}')
    check(state['summary'] == first['summary'] and state['checked'] == first['checked'] and 'Der Absender bittet um einen Termin.' in body
          and 'data-mail-ai-repeat="failed"' in body and 'das bisherige Ergebnis bleibt' in body and INTERNAL in body, 'The earlier result stays, the repeat is named as failed in words')
    after = usage()
    check(after == {'calls': before['calls'] + 1, 'failures': before['failures'] + 1} and failures().get('internal.runtime', 0) == failed_before.get('internal.runtime', 0) + 1,
          f'Exactly one call counted, as a failure with its fixed reason: {before} {after} {failures()}')
    check(free(), 'All slots are free again')
    ran = cron()
    check(ran['calls'] == 0 and hint(M[0]) == state and calls() == 2, f'The cron repeats nothing: {ran}')

    # --- An error of the program without an earlier result; the user asks again: a new generation ------------------------------
    standin({'status': 'ok', 'throw': 'error'})
    status, body, _ = editor.post('/mail/index/analyse', seen(M[1]), script=True)
    state = hint(M[1])
    check((state['state'], state['error'], state['detail']) == ('failed', 'internal', 'code') and 'Die Prüfung mit KI ist fehlgeschlagen.' in body and INTERNAL in body and COST in body
          and '/mail/index/analyse' in body, f'Failed in words with the note on costs and a retry offered: {state}')
    english_body = ai_section(english.get(f'/mail/index/message/id/{M[1]}')[1])
    check('An unexpected error occurred in DEWAWI' in english_body and 'may already have been processed' in english_body, 'English reason')
    check(cron()['calls'] == 0 and hint(M[1]) == state and calls() == 3, 'The cron repeats nothing')
    standin()
    editor.post('/mail/index/analyse', seen(M[1]), script=True)
    again = hint(M[1])
    check(again['state'] == 'done' and int(again['generation']) == int(state['generation']) + 1 and calls() == 4, f'Asked again by the user: a new generation, one call {again}')

    # --- The time limit of PHP during the call: unclear at once, slots free, one call, nothing repeated ---------------------------
    before = usage()
    standin({'status': 'ok', 'fatal': True})
    status, body, _ = editor.post('/mail/index/analyse', seen(M[2]), script=True)
    state = until(lambda: (lambda row: row if row['state'] != 'running' else None)(hint(M[2])))
    check(status == 500 and state and (state['state'], state['error']) == ('failed', 'unclear') and state['nextattempt'] is None and calls() == 5,
          f'A fatal error ends the check as unclear at once, not running until the clean-up: {status} {state}')
    check(usage()['calls'] == before['calls'] + 1 and free(), 'One call counted, all slots free again')
    page = ai_section(editor.get(f'/mail/index/message/id/{M[2]}')[1])
    check('Die Prüfung mit KI ist fehlgeschlagen.' in page and COST in page and 'data-mail-ai="' not in page, 'The page shows the failed state with the note on costs')
    check(cron()['calls'] == 0 and hint(M[2]) == state, 'The cron repeats nothing')

    # --- A fault of the database after the call (a lock wait): the error page leads back; unclear, nothing repeated ---------------
    standin({'status': 'ok', 'hold': True, 'sql': 'SET SESSION innodb_lock_wait_timeout = 1'})
    answer = {}
    fields = seen(M[3])
    thread = threading.Thread(target=lambda: answer.update(page=editor.post('/mail/index/analyse', fields)))
    thread.start()
    check(wait_calls(6), 'The check reached the provider')
    holder = subprocess.Popen(['php', '-r', 'require ' + json.dumps(str(root/'tests/mail/bootstrap.php')) + '; $db = Mail_Model_Database::adapter(); $db->beginTransaction();'
                               " $db->fetchAll('SELECT * FROM mailaiusage WHERE clientid = 1 AND day = ? FOR UPDATE', [gmdate('Y-m-d')]); echo \"held\\n\"; fgets(STDIN); $db->rollBack();"],
                              stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True, env=dict(os.environ, DEWAWI_MAIL_TEST=str(work)))
    check(holder.stdout.readline().strip() == 'held', 'The usage row is locked by another connection')
    release.touch()
    thread.join(120)
    holder.stdin.write('\n')
    holder.stdin.flush()
    holder.wait(10)
    status, body, _ = answer['page']
    state = until(lambda: (lambda row: row if row['state'] != 'running' else None)(hint(M[3])))
    check(status == 500 and 'Die KI-Anfrage konnte wegen eines unerwarteten Fehlers nicht abgeschlossen werden.' in body and f'href="/mail/index/message/id/{M[3]}"' in body
          and 'Zurück zur Nachricht' in body and 'Der Posteingang konnte nicht geladen werden' not in body, f'Error page in words with the way back to the message: {status}')
    check(not any(word in body for word in ['SQLSTATE', 'Zend_Db', 'Lock wait', 'mailaiusage', 'Vertrauliche', 'Wartung Nummer']), 'No internal details on the error page')
    check(state and (state['state'], state['error']) == ('failed', 'unclear') and calls() == 6 and cron()['calls'] == 0 and hint(M[3]) == state and free(),
          f'Unclear at once, one call, nothing repeated, slots free: {state}')

    # --- A fault before the call: aborted, nothing sent or counted ---------------------------------------------------------------
    before, failed_before = usage(), failures()
    aborted = php(f"mailActor(3461, 1); (new Mail_Model_Inbox())->analyse({M[4]}, false, '0');"
                  f" echo json_encode((new Mail_Service_AiWorker($db))->now(1, 3461, {M[4]}, static function (int $client, array $access) {{ throw new RuntimeException('Fault before the call'); }}));")
    state = hint(M[4])
    check(aborted == 'failed' and (state['state'], state['error'], state['detail']) == ('failed', 'aborted', 'runtime') and usage() == before and failures() == failed_before and calls() == 6,
          f'Aborted before the call: nothing sent or counted {aborted} {state}')
    page = ai_section(editor.get(f'/mail/index/message/id/{M[4]}')[1])
    check('bevor sie an den KI-Dienst ging. Es sind keine Kosten entstanden.' in page and COST not in page and cron()['calls'] == 0, 'Named in words, without the note on costs; not repeated')

    # --- An older generation ends nothing of a newer one --------------------------------------------------------------------------
    old = php(f"$job = $db->fetchRow('SELECT * FROM mailai WHERE mailmessageid = {M[0]}');"
              f" $db->update('mailai', ['state' => 'running', 'generation' => $job['generation'] + 1, 'started' => gmdate('Y-m-d H:i:s')], ['id = ?' => $job['id']]);"
              " $worker = new Mail_Service_AiWorker($db); $internal = new ReflectionMethod($worker, 'internal'); $abandon = new ReflectionMethod($worker, 'abandon');"
              " $outcome = $internal->invoke($worker, $job, new RuntimeException('late'), false); $abandon->invoke($worker, $job);"
              f" $row = $db->fetchRow('SELECT state, error, generation FROM mailai WHERE id = ?', [$job['id']]);"
              f" $db->update('mailai', ['state' => $job['state'], 'generation' => $job['generation'], 'started' => $job['started']], ['id = ?' => $job['id']]); echo json_encode([$outcome, $row, (int)$job['generation']]);")
    check(old[0] == 'kept' and old[1]['state'] == 'running' and int(old[1]['generation']) == old[2] + 1, f'A late fault of an older generation changes nothing: {old}')

    # --- The cron goes on after a fault of one check ----------------------------------------------------------------------------
    php(f"mailActor(3461, 1); foreach ([{M[5]}, {M[6]}] as $id) (new Mail_Model_Inbox())->analyse($id, false, '0'); echo 'null';")
    standin({'status': 'ok', 'throw': 'runtime'}, {'status': 'ok'})
    ran = cron()
    states = sorted([(hint(M[5])['state'], hint(M[5])['error']), (hint(M[6])['state'], hint(M[6])['error'])], key=str)
    check(ran['calls'] == 2 and ran['failed'] == 1 and ran['done'] == 1 and states == sorted([('done', None), ('failed', 'internal')], key=str) and calls() == 8,
          f'The cron ends the faulty check and goes on: {ran} {states}')
    check(cron()['calls'] == 0, 'Not repeated by the next run')

    # --- Reply suggestions: a fault after the call, the time limit, an interrupted revision ------------------------------------------
    standin({'status': 'ok', 'throw': 'runtime'})
    status, body, _ = editor.post('/mail/index/suggest', ask(M[7]), script=True)
    row = suggestion(M[7])
    check(status == 200 and (row['state'], row['error'], row['detail']) == ('failed', 'internal', 'runtime') and 'data-mail-reply-suggest-failed="internal"' in body and INTERNAL in body
          and calls('suggest') == 1 and free(), f'A suggestion ends as failed/internal, said in words: {row}')
    check(cron()['suggested']['calls'] == 0, 'The cron writes nothing again')
    standin({'status': 'ok', 'fatal': True})
    status, body, _ = editor.post('/mail/index/suggest', ask(M[8]), script=True)
    row = until(lambda: (lambda row: row if row['state'] != 'running' else None)(suggestion(M[8])))
    check(status == 500 and row and (row['state'], row['error']) == ('failed', 'interrupted') and calls('suggest') == 2 and free() and cron()['suggested']['calls'] == 0,
          f'The time limit ends a suggestion as interrupted at once: {status} {row}')
    kept = php(f"$job = $db->fetchRow('SELECT * FROM mailsuggest WHERE mailmessageid = {M[8]} AND userid = 3461');"
               " $db->update('mailsuggest', ['state' => 'running', 'error' => null, 'text' => 'Bisheriger Vorschlag', 'finished' => '2026-12-20 10:00:00'], ['id = ?' => $job['id']]);"
               " $job = $db->fetchRow('SELECT * FROM mailsuggest WHERE id = ?', [$job['id']]); (new ReflectionMethod('Mail_Service_Suggest', 'abandon'))->invoke(null, $db, $job);"
               " echo json_encode($db->fetchRow('SELECT state, error, text, finished FROM mailsuggest WHERE id = ?', [$job['id']]));")
    check(kept == {'state': 'failed', 'error': 'interrupted', 'text': 'Bisheriger Vorschlag', 'finished': '2026-12-20 10:00:00'}, f'An interrupted revision keeps the version before: {kept}')

    # --- The log names class and place only ------------------------------------------------------------------------------------
    logged = log_path.read_text()
    check('Mail AI check ended by an internal fault: RuntimeException at ai_standin.php:' in logged and 'Mail reply suggestion ended by an internal fault: RuntimeException at ai_standin.php:' in logged,
          'The log names the class and the place')
    check(not any(word in logged for word in ['Stand-in fault', 'Vertrauliche', 'Wartung Nummer', 'kunde-fault.test', 'fake-now-fault']), 'No message, content or key in the log')

    # --- Browser: the request ends without an answer, the page shows the failed state; the error page leads back -------------------
    shots = work/'screenshots'
    shots.mkdir(exist_ok=True)
    chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']
    flow = r"""
(async()=>{const result=document.getElementById('result');const one=document.getElementById('one');const errors=[];
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 const until=async(test,what)=>{for(let i=0;i<300;i++){try{if(test())return}catch(e){}await new Promise(r=>setTimeout(r,100))}throw new Error('Waited for '+what+': '+((one.contentDocument.querySelector('#mail-ai')||{}).textContent||'').replace(/\s+/g,' ').slice(0,300))};
 try {
  await new Promise(resolve=>{one.onload=()=>setTimeout(resolve,300);one.src=PATH});
  one.contentWindow.addEventListener('error',e=>errors.push(e.message));one.contentWindow.kept=1;
  const form=one.contentDocument.querySelector('#mail-ai form[action$="/analyse"]');check(form,'Check form');
  form.querySelector('button').click();
  await until(()=>one.contentWindow.kept!==1&&one.contentDocument.querySelector('#mail-ai')&&one.contentDocument.querySelector('#mail-ai').textContent.includes(FAILED),'the failed state after the reload');
  const doc=one.contentDocument;
  check(doc.querySelector('#mail-ai').textContent.includes(COST)&&doc.querySelector('#mail-ai form[action$="/analyse"]'),'Note on costs and a retry offered');
  check(!doc.querySelector('#mail-ai[aria-busy=true]'),'Nothing left busy');
  check(doc.documentElement.scrollWidth<=one.clientWidth+1,'Fits the width');
  result.textContent='PASS';
 } catch (error) { result.textContent='FAIL: '+error.message+' '+errors.join(';'); }
})();
"""
    for n, (locale, failed_text, cost) in enumerate([('de_DE', 'Die Prüfung mit KI ist fehlgeschlagen.', 'möglicherweise schon verarbeitet'), ('en_US', 'The AI check failed.', 'may already have been processed')]):
        for k, width in enumerate([1280, 390]):
            message = M[9 + 2 * n + k]
            standin({'status': 'ok', 'fatal': True})
            path = f'/mail/index/message/id/{message}?actor=3461&tenant=1&locale={locale}'
            (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><pre id="result">PENDING</pre><iframe id="one" style="width:%dpx;height:1300px;border:0"></iframe><script>%s</script>'
                                             % (width, flow.replace('PATH', json.dumps(path)).replace('FAILED', json.dumps(failed_text)).replace('COST', json.dumps(cost))))
            browser = subprocess.run(chromium + ['--virtual-time-budget=60000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-fault-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=180)
            match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
            check(match and match.group(1) == 'PASS', f'Browser {locale} {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
            check(hint(message)['state'] == 'failed', 'Failed after the browser request')
            (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{border:0;display:block}</style><iframe id="f" style="width:%dpx;height:100vh" src="%s"></iframe>'
                                             '<script>document.getElementById("f").onload=function(){this.contentDocument.querySelector("#mail-ai").scrollIntoView()}</script>' % (width, path))
            subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{900 if width > 500 else 1200}', '--screenshot='+str(shots/f'ai-fault-{locale[:2]}-{width}.png'),
                                       '--user-data-dir='+str(work/f'chromium-fault-shot-{width}'), address+'/browser.html'], capture_output=True, timeout=60)
    # The error page of a request without the page's script, as the browser shows it (styles from the test server).
    (work/'error.html').write_text(answer['page'][1].replace('<head>', f'<head><base href="{address}/">', 1))
    for width in [1280, 390]:
        subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=4000', f'--window-size={width},{700 if width > 500 else 900}', '--screenshot='+str(shots/f'ai-fault-error-{width}.png'),
                                   '--user-data-dir='+str(work/f'chromium-fault-error-{width}'), (work/'error.html').as_uri()], capture_output=True, timeout=60)
    print(f'PASS: {checks} immediate AI fault, slot, cost, generation, cron, log and browser checks; screenshots in {shots}')
finally:
    script.unlink(missing_ok=True)
    release.touch()
    server.terminate()
    server.wait(timeout=20)
    release.unlink(missing_ok=True)
    if 'BOX' in globals():
        php(f"$db->query('DELETE FROM mailsuggest WHERE mailboxid = {BOX}'); $db->query('DELETE FROM mailai WHERE mailboxid = {BOX}'); $db->update('mailbox', ['aimode' => 'off'], ['id = ?' => {BOX}]); $db->query('DELETE FROM mailaiaccess WHERE clientid = 1');"
            f" foreach (json_decode({json.dumps(json.dumps(seed['access']))}, true) as $row) $db->insert('mailaiaccess', $row); echo 'null';")
    log.close()
