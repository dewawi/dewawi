"""Dropped AI checks and their reasons over loopback HTTP with the real ACL and CSRF plugins, a web server of its own and the
stand-in provider (ai_standin.php). Automatic checks of new arrivals whose message was deleted on the server, moved out of
the inbox or handled before the cron reached them are dropped without a call and keep their reason; an unchanged arrival is
checked. A check dropped before 1.2.2 shows no invented reason. The message page names the reason and the next step (a
request by editors, the note for readers, the inbox only for a moved message), the list finds the messages with the filter
"Nicht geprüft" (messages deleted on the server only with "Auf dem Server gelöschte Nachrichten einbeziehen"), the status of
the worker counts them by reason, and the AI page of the administration groups them by reason, apart from technical
failures, without reviving anything. Browser in German and English at 1280/390 px. Synthetic data only."""
from pathlib import Path
import html
import http.cookiejar
import json
import os
import re
import socket
import subprocess
import sys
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
log = (work/'ai-skipped-http.log').open('w')
server = subprocess.Popen(['php', '-S', f'127.0.0.1:{port}', str(root/'tests/mail/router.php')], env=dict(os.environ, DEWAWI_MAIL_TEST=str(work), DEWAWI_MAIL_REMOTE=address, PHP_CLI_SERVER_WORKERS='4'),
                          stdout=log, stderr=log)
script = work/'ai-standin.json'
calls_log = work/'ai-calls.log'
baseline = 0


def calls():
    return (len(calls_log.read_text().splitlines()) if calls_log.exists() else 0) - baseline


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Session:
    def __init__(self, actor, tenant=1, locale='de_DE'):
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.get(f'/mail/index?actor={actor}&tenant={tenant}&locale={locale}')

    def get(self, path):
        try:
            response = self.opener.open(urllib.request.Request(address + path), timeout=60)
        except urllib.error.HTTPError as error:
            response = error
        return response.status, response.read().decode()


try:
    for _ in range(100):
        try:
            with socket.create_connection(('127.0.0.1', port), timeout=.2):
                break
        except OSError:
            time.sleep(.05)
    baseline = calls()
    script.write_text(json.dumps({'answers': [], 'default': {'status': 'ok'}}))
    seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
$access = $db->fetchAll('SELECT * FROM mailaiaccess WHERE clientid = 1');
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 1000, ?, ?, ?, 4)'
	. ' ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = 1000, credential = COALESCE(credential, VALUES(credential)), modified = VALUES(modified)',
	[DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'fake-skipped-' . bin2hex(random_bytes(12))), $now, $now]);
foreach ([3561 => 'Bearbeitung 3561', 3562 => 'Lesend 3562'] as $id => $name) $db->insert('user', ['id' => $id, 'name' => $name, 'password' => 'fixture', 'clientid' => 1, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Verworfen', 'address' => 'verworfen@skipped.test', 'type' => 'shared', 'aimode' => 'auto', 'created' => $now,
	'imaphost' => 'mail.test', 'imapport' => 993, 'imapsecurity' => 'tls', 'imapuser' => 'verworfen@skipped.test', 'credentialsource' => 'imap', 'syncenabled' => 1, 'syncstatus' => 'ok', 'lastsuccess' => $now, 'foldersync' => $now]);
$box = (int)$db->lastInsertId();
$db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => 3561, 'canwork' => 1, 'created' => $now]);
$db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => 3562, 'canwork' => 0, 'created' => $now]);
foreach (['INBOX' => 'inbox', 'Archiv' => null] as $name => $role) $db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $box, 'name' => $name, 'role' => $role, 'pathdelimiter' => '/', 'uidvalidity' => 21,
	'uidnext' => 900, 'servercount' => 0, 'pendingcount' => 0, 'syncenabled' => 1, 'selectable' => 1, 'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
$ids = [];
foreach (['Server gelöscht eins', 'Server gelöscht zwei', 'Server gelöscht drei', 'Ins Archiv verschoben', 'Schon erledigt', 'Altbestand verworfen', 'Regulär geprüft'] as $n => $subject) {
	$raw = "From: Kundin $n <kundin$n@kunde-skipped.test>\r\nTo: <verworfen@skipped.test>\r\nSubject: $subject\r\nMessage-ID: <skipped-$n@kunde-skipped.test>\r\nDate: " . gmdate('D, d M Y H:i:s +0000', time() - 600 * ($n + 1))
		. "\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nGuten Tag,\r\nbitte melden Sie sich wegen Auftrag $n.\r\nViele Grüße\r\n";
	$ids[] = (new Mail_Service_Import($db))->import(1, $box, $raw, ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 21, 'uid' => 800 + $n, 'arrival' => true, 'seen' => false])['id'];
}
echo json_encode(['box' => $box, 'messages' => $ids, 'access' => $access, 'states' => $db->fetchCol('SELECT state FROM mailai WHERE mailmessageid IN (' . implode(',', $ids) . ') ORDER BY mailmessageid')]);
''')
    BOX, M = seed['box'], seed['messages']
    check(seed['states'] == ['waiting'] * 7, f'Each arrival waits for its automatic check: {seed["states"]}')
    job = lambda message: php(f"echo json_encode($db->fetchRow('SELECT state, error, detail, checked FROM mailai WHERE mailmessageid = {message}'));")
    # What happened before the cron came: deleted on the server (the production case), moved, handled; one dropped by 1.2.1.
    php(f"$now = gmdate('Y-m-d H:i:s'); $db->query('UPDATE mailmessage SET serverremoved = ? WHERE id IN ({M[0]}, {M[1]}, {M[2]})', [$now]);"
        f" $db->update('mailmessage', ['folder' => 'Archiv'], ['id = ?' => {M[3]}]); $db->update('mailmessage', ['workstate' => 'done'], ['id = ?' => {M[4]}]);"
        f" $db->update('mailai', ['state' => 'discarded', 'error' => 'unclear', 'finished' => $now], ['mailmessageid = ?' => {M[5]}]); echo 'null';")
    ran = php('echo json_encode((new Mail_Service_AiWorker($db))->run(MailAiStandIn::factory($work)));')
    reasons = [job(message)['error'] for message in M[:6]]
    check(ran['discarded'] == 5 and ran['calls'] == 1 and ran['done'] == 1 and calls() == 1 and job(M[6])['state'] == 'done', f'Five dropped without a call, the unchanged arrival checked: {ran} {calls()}')
    check(reasons == ['removed', 'removed', 'removed', 'moved', 'handled', 'unclear'] and all(job(message)['state'] == 'discarded' and job(message)['checked'] is None for message in M[:6]),
          f'Each keeps its reason; the old one keeps the error of an earlier attempt (no reason, nothing invented): {reasons}')
    check(php('echo json_encode((new Mail_Service_AiWorker($db))->run(MailAiStandIn::factory($work)));')['calls'] == 0 and [job(message)['state'] for message in M[:6]] == ['discarded'] * 6,
          'Nothing is revived by the next run')
    status = php('echo json_encode((new Mail_Service_AiWorker($db))->status());')
    expected = php("echo json_encode((object)array_map('intval', $db->fetchPairs('SELECT ' . Mail_Service_AiWorker::skipped() . \" AS reason, COUNT(*) FROM mailai a WHERE state = 'discarded' GROUP BY reason\")));")
    check(status['skipped'] == expected and status['skipped'].get('removed', 0) >= 3 and status['skipped'].get('unrecorded', 0) >= 1 and set(status['skipped']) <= {'access', 'mailbox', 'mode', 'rights', 'stopped', 'deleted', 'changed', 'moved', 'removed', 'handled', 'unrecorded'},
          f'The status counts dropped checks by reason, apart from errors: {status["skipped"]}')

    editor, reader, english, admin = Session(3561), Session(3562), Session(3561, locale='en_US'), Session(4)
    section = lambda body: (re.search(r'<section class="dw-mail-ai.*?</section>', body, re.S) or [''])[0]
    text = lambda part: re.sub(r'\s+', ' ', html.unescape(re.sub(r'<[^>]+>', ' ', part))).strip()
    pages = {message: section(editor.get(f'/mail/index/message/id/{message}')[1]) for message in M[:6]}
    check('data-mail-ai-skipped="removed"' in pages[M[0]] and 'Eine frühere KI-Prüfung dieser Nachricht wurde ohne Ergebnis beendet.' in text(pages[M[0]])
          and 'auf dem Server bereits gelöscht' in text(pages[M[0]]) and '/mail/index/analyse' in pages[M[0]] and 'Mit KI prüfen' in text(pages[M[0]]), 'Deleted on the server: reason in words, a check can be requested')
    check('data-mail-ai-skipped="handled"' in pages[M[4]] and 'bereits erledigt' in text(pages[M[4]]) and '/mail/index/analyse' in pages[M[4]], 'Handled: reason and request')
    check('data-mail-ai-skipped="moved"' in pages[M[3]] and 'nicht mehr im Posteingang' in text(pages[M[3]]) and 'nur Nachrichten im Posteingang' in text(pages[M[3]])
          and '/mail/index/analyse' not in pages[M[3]], 'Moved: reason and why no check is offered here')
    check('data-mail-ai-skipped=""' in pages[M[5]] and 'Grund:' not in text(pages[M[5]]) and '/mail/index/analyse' in pages[M[5]], 'Dropped before 1.2.2: no invented reason, a check can be requested')
    read = section(reader.get(f'/mail/index/message/id/{M[0]}')[1])
    check('data-mail-ai-skipped="removed"' in read and 'Prüfen können Mitglieder mit Bearbeitungsrecht.' in text(read) and '/mail/index/analyse' not in read, 'Readers see the reason and who can check')
    check('Reason: the message had already been deleted on the server' in text(section(english.get(f'/mail/index/message/id/{M[0]}')[1])), 'English reason')
    check(not any(word in ''.join(pages.values()) for word in ['removed.', 'MAIL_AI_', 'mailai', 'serverremoved']), 'No codes or internal names in the page')

    # The list: "Nicht geprüft" finds them; messages deleted on the server only with the filter that includes them.
    listed = lambda query: text(editor.get(f'/mail/index?mailbox={BOX}&{query}')[1])
    unchecked, removed = listed('aistate=unchecked'), listed('aistate=unchecked&removed=1')
    check('Schon erledigt' in unchecked and 'Altbestand verworfen' in unchecked and 'Server gelöscht eins' not in unchecked and 'Regulär geprüft' not in unchecked, 'Not checked: dropped messages of the inbox, not the checked one')
    check(all(f'Server gelöscht {n}' in removed for n in ['eins', 'zwei', 'drei']) and 'Regulär geprüft' not in removed, 'With the deleted ones included: all three found')

    # The AI page of the administration: dropped checks by reason, apart from failures, with the way to the messages.
    status_code, body = admin.get('/admin/ai/index')
    counts = php("echo json_encode((object)array_map('intval', $db->fetchPairs('SELECT ' . Mail_Service_AiWorker::skipped() . \" AS reason, COUNT(*) FROM mailai a WHERE clientid = 1 AND state = 'discarded' AND checked IS NULL"
                 " AND COALESCE(finished, requested) >= ? GROUP BY reason\", [gmdate('Y-m-d H:i:s', time() - 30 * 86400)])));")
    causes = dict(re.findall(r'data-ai-cause="discarded:([a-z]+)"[^>]*>([0-9.]+) ×', body))
    check(status_code == 200 and {reason: int(total.replace('.', '')) for reason, total in causes.items()} == counts and 'Verworfen in den letzten 30 Tagen' in text(body)
          and 'auf dem Server gelöscht (automatische Prüfung entfällt)' in text(body) and 'Grund nicht erfasst (vor 1.2.2)' in text(body), f'Grouped by reason: {causes} {counts}')
    check(set(causes) <= {'access', 'mailbox', 'mode', 'rights', 'stopped', 'deleted', 'changed', 'moved', 'removed', 'handled', 'unrecorded'} and 'discarded:unclear' not in body, f'Only reasons of dropped checks, never an earlier error: {causes}')
    check('data-ai-skipped-help' in body and '„Nicht geprüft“' in text(body) and 'Auf dem Server gelöschte Nachrichten einbeziehen' in text(body) and 'nicht automatisch wiederholt' in text(body),
          'Help names the filters and that nothing is repeated on its own')
    check(not any(word in body for word in ['Server gelöscht eins', 'kunde-skipped.test', 'Auftrag 0']), 'No message names or contents on the administration page')
    check(Session(3561).get('/admin/ai/index')[0] in (302, 403, 404), 'Administration only for administrators')
    check([job(message)['state'] for message in M[:6]] == ['discarded'] * 6 and calls() == 1, 'Looking at it revives nothing')

    # --- Browser: the reason on the message and on the administration page, German and English, desktop and phone ------------------
    shots = work/'screenshots'
    shots.mkdir(exist_ok=True)
    chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']
    flow = r"""
(async()=>{const result=document.getElementById('result');const one=document.getElementById('one');const errors=[];
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 try {
  await new Promise(resolve=>{one.onload=()=>setTimeout(resolve,500);one.src=PATH});
  one.contentWindow.addEventListener('error',e=>errors.push(e.message));
  const doc=one.contentDocument;const target=doc.querySelector(SELECTOR);check(target,'Missing '+SELECTOR);
  if(target.closest('details'))target.closest('details').open=true;
  check(target.textContent.includes(EXPECTED),'Text: '+target.textContent.replace(/\s+/g,' ').slice(0,300));
  const box=target.getBoundingClientRect();check(box.width>0&&box.height>0,'Visible');
  check(doc.documentElement.scrollWidth<=one.clientWidth+1,'Fits the width');
  check(!errors.length,'Script errors: '+errors.join(';'));
  result.textContent='PASS';
 } catch (error) { result.textContent='FAIL: '+error.message+' '+errors.join(';'); }
})();
"""
    cases = [('de_DE', 1280, 3561, f'/mail/index/message/id/{M[0]}', '[data-mail-ai-skipped="removed"]', 'auf dem Server bereits gelöscht', 'ai-skipped-message-de-1280'),
             ('en_US', 390, 3561, f'/mail/index/message/id/{M[3]}', '[data-mail-ai-skipped="moved"]', 'no longer in the inbox', 'ai-skipped-message-en-390'),
             ('de_DE', 1280, 4, '/admin/ai/index', '[data-ai-cause="discarded:removed"]', 'auf dem Server gelöscht', 'ai-skipped-admin-de-1280'),
             ('en_US', 390, 4, '/admin/ai/index', '[data-ai-cause="discarded:removed"]', 'deleted on the server', 'ai-skipped-admin-en-390')]
    for locale, width, actor, path, selector, expected_text, name in cases:
        page = f'{path}?actor={actor}&tenant=1&locale={locale}'
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><pre id="result">PENDING</pre><iframe id="one" style="width:%dpx;height:1300px;border:0"></iframe><script>%s</script>'
                                         % (width, flow.replace('PATH', json.dumps(page)).replace('SELECTOR', json.dumps(selector)).replace('EXPECTED', json.dumps(expected_text))))
        browser = subprocess.run(chromium + ['--virtual-time-budget=20000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-{name}'), address+'/browser.html'], capture_output=True, text=True, timeout=120)
        match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
        check(match and match.group(1) == 'PASS', f'Browser {name}: ' + (match.group(1) if match else browser.stderr[-2000:]))
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{border:0;display:block}</style><iframe id="f" style="width:%dpx;height:100vh" src="%s"></iframe>'
                                         '<script>document.getElementById("f").onload=function(){const t=this.contentDocument.querySelector(%s);if(t.closest("details"))t.closest("details").open=true;'
                                         't.closest("details,section").scrollIntoView()}</script>' % (width, page, json.dumps(selector)))
        subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{900 if width > 500 else 1200}', '--screenshot='+str(shots/f'{name}.png'),
                                   '--user-data-dir='+str(work/f'chromium-shot-{name}'), address+'/browser.html'], capture_output=True, timeout=60)
    print(f'PASS: {checks} dropped AI check reason, list, message page, administration and browser checks; screenshots in {shots}')
finally:
    script.unlink(missing_ok=True)
    server.terminate()
    server.wait(timeout=20)
    if 'BOX' in globals():
        php(f"$db->query('DELETE FROM mailai WHERE mailboxid = {BOX}'); $db->update('mailbox', ['aimode' => 'off'], ['id = ?' => {BOX}]); $db->query('DELETE FROM mailaiaccess WHERE clientid = 1');"
            f" foreach (json_decode({json.dumps(json.dumps(seed['access']))}, true) as $row) $db->insert('mailaiaccess', $row); echo 'null';")
    log.close()
