"""Timing and capacity of the AI processing with the stand-in provider (ai_standin.php, a fixed provider time), a web
server of this check with several workers and the real worker code; nothing reaches a network. Measured and printed as
JSON (seconds): request to the start of the provider call, the call itself, the end of the call to the answer and to the
display in Chromium, several users of one tenant at the same time, and the background processing over simulated cron
runs (each run stands for one start of mail-ai.php) with a large selection of ticked messages, new arrivals of two
tenants and an immediate request while a run is busy. Checked as well: exactly one call per request, the slots, the order
(arrivals before the selection, tenants in turn), that requests of several users wait briefly for a free slot of their
tenant instead of the next run while only one request of a user waits, and that nothing is lost. Synthetic data only."""
from pathlib import Path
import http.cookiejar
import http.server
import html
import json
import os
import re
import socket
import statistics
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
# The provider time of the stand-in: about what a short suggestion took in production (5 s), shortened so the check stays quick.
PROVIDER = 2.0
# A longer provider time (suggestions and revisions took 5 to 10 seconds) for the rounds of eight users of one tenant.
SLOW = 6.0
USERS = list(range(3601, 3609))


def check(ok, message):
    global checks
    checks += 1
    if not ok:
        raise AssertionError(message)


def php(code):
    result = subprocess.run(['php'], input='<?php require ' + json.dumps(str(root/'tests/mail/bootstrap.php')) + '; require ' + json.dumps(str(root/'tests/mail/ai_standin.php'))
                            + '; $db = Mail_Model_Database::adapter(); ' + code, capture_output=True, text=True, env=dict(os.environ, DEWAWI_MAIL_TEST=str(work)), timeout=300)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)
    return json.loads(result.stdout or 'null')


with socket.socket() as probe:
    probe.bind(('127.0.0.1', 0))
    port = probe.getsockname()[1]
address = f'http://127.0.0.1:{port}'
log = (work/'ai-load-http.log').open('w')
server = subprocess.Popen(['php', '-S', f'127.0.0.1:{port}', str(root/'tests/mail/router.php')], env=dict(os.environ, DEWAWI_MAIL_TEST=str(work), DEWAWI_MAIL_REMOTE=address, PHP_CLI_SERVER_WORKERS='12'),
                          stdout=log, stderr=log)
# Requests sent at the same moment go each to a web server process of its own (same router, environment and sessions): a
# worker of php -S may accept two of them together and start the second only after the first has ended, which a production
# web server (the next free worker takes a connection) does not do, and which delayed a call here by the provider's time.
lanes = []
for _ in USERS:
    with socket.socket() as probe:
        probe.bind(('127.0.0.1', 0))
        lane = f'127.0.0.1:{probe.getsockname()[1]}'
    lanes.append(('http://' + lane, subprocess.Popen(['php', '-S', lane, str(root/'tests/mail/router.php')], env=dict(os.environ, DEWAWI_MAIL_TEST=str(work), DEWAWI_MAIL_REMOTE=address),
                                                     stdout=log, stderr=log)))
script, calls_log, ends_log, release = work/'ai-standin.json', work/'ai-calls.log', work/'ai-ends.log', work/'ai-release'
mail_ini = work/'configs/mail.ini'
ini = mail_ini.read_text()


def standin(*answers, default=None):
    script.write_text(json.dumps({'answers': list(answers), 'default': default or {'status': 'ok'}}))
    for path in (calls_log, ends_log, release):
        path.unlink(missing_ok=True)


def lines(path):
    return [json.loads(line) for line in path.read_text().splitlines()] if path.exists() else []


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Session:
    def __init__(self, actor, tenant=1):
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.token = re.search(r'name="dewawi-csrf-token" content="([^"]+)"', self.open(f'/mail/index?actor={actor}&tenant={tenant}&locale=de_DE')[1]).group(1)

    def open(self, path, data=None, headers=None, lane=None):
        request = urllib.request.Request((lane or address) + path, data=data, headers=headers or {}, method='POST' if data is not None else 'GET')
        try:
            response = self.opener.open(request, timeout=120)
        except urllib.error.HTTPError as error:
            response = error
        return response.status, response.read().decode(), response.headers

    def ask(self, message):
        body = self.open(f'/mail/index/message/id/{message}')[1]
        form = (re.search(r'<form[^>]*dw-mail-reply-suggest__request.*?</form>', body, re.S) or [''])[0]
        return {k: html.unescape(v) for k, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', form)}

    def suggest(self, fields, lane=None):
        return self.open('/mail/index/suggest', urllib.parse.urlencode(dict(fields, tone='standard', _csrf=self.token)).encode(),
                         {'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest'}, lane)


def cron(calls_per_run=None):
    mail_ini.write_text(ini + (f'\n[ai]\ncalls_per_run = {calls_per_run}\n' if calls_per_run else ''))
    try:
        return php('echo json_encode((new Mail_Service_AiWorker($db))->run(MailAiStandIn::factory(' + json.dumps(str(work)) + ')));')
    finally:
        mail_ini.write_text(ini)


try:
    for listening in [port] + [int(lane.rsplit(':', 1)[1]) for lane, _ in lanes]:
        for _ in range(100):
            try:
                with socket.create_connection(('127.0.0.1', listening), timeout=.2):
                    break
            except OSError:
                time.sleep(.05)
    # Tenant 1: "Last" (shared) with eight editors who may send, 8 messages to answer and 110 older ones; tenant 2: "Last B".
    # Both with their own AI access (sealed synthetic keys that are never opened: the stand-in answers).
    seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
$access = $db->fetchAll('SELECT * FROM mailaiaccess WHERE clientid IN (1, 2)');
$boxes = [];
foreach ([1 => [range(3601, 3608), 'Last'], 2 => [[3611], 'Last B']] as $client => [$users, $name]) {
	$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (?, 1, 5000, ?, ?, ?, 0)'
		. ' ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = 5000, credential = COALESCE(credential, VALUES(credential)), modified = VALUES(modified)',
		[$client, DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context($client), 'fake-load-' . bin2hex(random_bytes(12))), $now, $now]);
	foreach ($users as $user) $db->insert('user', ['id' => $user, 'name' => 'Last ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
	$address = strtolower(str_replace(' ', '', $name)) . '@load.test';
	$db->insert('mailbox', ['clientid' => $client, 'name' => $name, 'address' => $address, 'type' => 'shared', 'aimode' => 'manual', 'created' => $now, 'sendmode' => 'own', 'sendaddress' => $address,
		'sendername' => $name, 'sendsignature' => '<p>Team</p>', 'smtphost' => 'mail.test', 'smtpport' => 465, 'smtpsecure' => 'ssl', 'smtpauth' => 1, 'smtpuser' => $address, 'imaphost' => 'mail.test',
		'imapport' => 993, 'imapsecurity' => 'tls', 'imapuser' => $address, 'credentialsource' => 'imap', 'syncenabled' => 1, 'syncstatus' => 'ok', 'lastsuccess' => $now, 'foldersync' => $now]);
	$box = (int)$db->lastInsertId();
	$db->update('mailbox', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'mailbox', $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$box]), 'synthetic-load')], ['id = ?' => $box]);
	foreach ($users as $user) $db->insert('mailboxuser', ['clientid' => $client, 'mailboxid' => $box, 'userid' => $user, 'canwork' => 1, 'cansend' => 1, 'created' => $now]);
	$db->insert('mailfolder', ['clientid' => $client, 'mailboxid' => $box, 'name' => 'INBOX', 'role' => 'inbox', 'pathdelimiter' => '/', 'uidvalidity' => 9, 'uidnext' => 5000, 'servercount' => 0,
		'pendingcount' => 0, 'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
	$boxes[$client] = $box;
}
$import = static function (int $client, int $n, bool $arrival) use ($db, $boxes): int {
	$raw = "From: Kunde $n <kunde$n@kunde-load.test>\r\nTo: <x@load.test>\r\nSubject: Anfrage $n\r\nMessage-ID: <load-$client-$n@kunde-load.test>\r\nDate: " . gmdate('D, d M Y H:i:s +0000', time() - 60 * $n)
		. "\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nGuten Tag,\r\nbitte nennen Sie uns einen Termin für Anfrage $n.\r\nViele Grüße\r\nKunde $n\r\n";
	return (new Mail_Service_Import($db))->import($client, $boxes[$client], $raw, ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 9, 'uid' => $n, 'arrival' => $arrival, 'seen' => false])['id'];
};
$answer = array_map(static fn(int $n) => $import(1, $n, false), range(1, 8));
$older = array_map(static fn(int $n) => $import(1, $n, false), range(101, 210));
echo json_encode(['boxes' => $boxes, 'answer' => $answer, 'older' => $older, 'access' => $access]);
''')
    boxes, answer, older = seed['boxes'], seed['answer'], seed['older']
    usage = lambda client=1: php(f"echo json_encode((int)$db->fetchOne('SELECT calls FROM mailaiusage WHERE clientid = {client} AND day = ?', [gmdate('Y-m-d')]));")
    sessions = {user: Session(user) for user in USERS}
    measured = {}

    # --- One request: request to provider, provider, provider to answer (five requests one after another) ------------------
    singles = []
    for user, message in zip(USERS[:5], answer[:5]):
        fields = sessions[user].ask(message)
        standin({'status': 'ok', 'delay': PROVIDER})
        start = time.time()
        status, body, _ = sessions[user].suggest(fields)
        stop = time.time()
        call, end = lines(calls_log), lines(ends_log)
        check(status == 200 and 'data-mail-reply-suggest>' in body and len(call) == 1 and len(end) == 1, f'Written at once: {status} {len(call)}')
        singles.append({'to_start': call[0]['at'] - start, 'provider': end[0]['at'] - call[0]['at'], 'to_answer': stop - end[0]['at'], 'total': stop - start})
    measured['single'] = {key: round(statistics.median(item[key] for item in singles), 3) for key in singles[0]}

    # --- The same in Chromium: from the click to the text on the page, in real time (no virtual time), reported to this check
    reports = []

    class Report(http.server.BaseHTTPRequestHandler):
        def do_GET(self):
            reports.append(urllib.parse.unquote(self.path.split('?', 1)[1]))
            self.send_response(204)
            self.end_headers()

        def log_message(self, *args):
            pass
    receiver = http.server.ThreadingHTTPServer(('127.0.0.1', 0), Report)
    threading.Thread(target=receiver.serve_forever, daemon=True).start()
    flow = r"""
(async()=>{const one=document.getElementById('one');const report=v=>fetch('REPORT?'+encodeURIComponent(v),{mode:'no-cors'});
 try {
  await new Promise(resolve=>{one.onload=()=>setTimeout(resolve,300);one.src=PATH});
  const doc=()=>one.contentDocument;const form=doc().querySelector('form.dw-mail-reply-suggest__request');
  const click=Date.now();form.querySelector('button[type=submit]').click();
  let sending=0;
  for(let i=0;i<6000&&!doc().querySelector('[data-mail-reply-suggest]');i++){if(!sending&&doc().querySelector('[data-mail-reply-suggest-sending]'))sending=Date.now();await new Promise(r=>setTimeout(r,5))}
  if(!doc().querySelector('[data-mail-reply-suggest]'))throw new Error('no suggestion');
  report(JSON.stringify({click:click/1000,feedback:(sending||click)/1000,shown:Date.now()/1000}));
 } catch (error) { report('FAIL: '+error.message); }
})();
"""
    standin({'status': 'ok', 'delay': PROVIDER})
    path = f'/mail/index/message/id/{answer[5]}?actor={USERS[5]}&tenant=1&locale=de_DE'
    (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><iframe id="one" style="width:1280px;height:1200px;border:0"></iframe><script>%s</script>'
                                     % flow.replace('PATH', json.dumps(path)).replace('REPORT', f'http://127.0.0.1:{receiver.server_address[1]}/report'))
    browser = subprocess.Popen(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server', '--user-data-dir='+str(work/'chromium-load'), address+'/browser.html'],
                               stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    for _ in range(1200):
        if reports:
            break
        time.sleep(.05)
    browser.terminate()
    browser.wait(timeout=20)
    receiver.shutdown()
    check(reports and reports[0].startswith('{'), f'Browser: {reports}')
    seen, call, end = json.loads(reports[0]), lines(calls_log), lines(ends_log)
    measured['browser'] = {'click_to_feedback': round(seen['feedback'] - seen['click'], 3), 'click_to_start': round(call[0]['at'] - seen['click'], 3), 'provider': round(end[0]['at'] - call[0]['at'], 3),
                           'end_to_display': round(seen['shown'] - end[0]['at'], 3), 'click_to_display': round(seen['shown'] - seen['click'], 3)}
    check(measured['browser']['click_to_feedback'] < 1 and measured['browser']['end_to_display'] < 2, f'Feedback at once, the result shown at once: {measured["browser"]}')

    # --- Eight users of one tenant at the same moment, at the stand-in's time and at a longer one as in production: with three
    # slots of the tenant they take three rounds, and each waits in the page for a free slot (AiWorker::SLOT_WAIT) -----------
    for provider in (PROVIDER, SLOW):
        php(f"$db->query('DELETE FROM mailsuggest WHERE mailboxid = {boxes['1']}'); echo 'null';")
        forms = {user: sessions[user].ask(message) for user, message in zip(USERS, answer)}
        standin(default={'status': 'ok', 'delay': provider})
        outcome, barrier = {}, threading.Barrier(len(USERS))

        def one(user):
            barrier.wait()
            begin = time.time()
            status, body, _ = sessions[user].suggest(forms[user], lanes[USERS.index(user)][0])
            outcome[user] = {'begin': begin, 'end': time.time(), 'status': status, 'written': 'data-mail-reply-suggest>' in body,
                             'queued': 'data-mail-reply-suggest-poll' in body}
        threads = [threading.Thread(target=one, args=(user,)) for user in USERS]
        for thread in threads:
            thread.start()
        for thread in threads:
            thread.join()
        t0 = min(item['begin'] for item in outcome.values())
        starts = sorted(item['at'] - t0 for item in lines(calls_log))
        written = [user for user, item in outcome.items() if item['written']]
        queued = [user for user, item in outcome.items() if item['queued']]
        states = php(f"echo json_encode($db->fetchPairs('SELECT userid, state FROM mailsuggest WHERE mailboxid = {boxes['1']}'));")
        check(all(item['status'] == 200 for item in outcome.values()) and len(written) + len(queued) == len(USERS) and len(starts) == len(written), f'Each answered, written or queued: {outcome} {starts}')
        # A request that finds the tenant's slots taken waits briefly for one (AiWorker::SLOT_WAIT) instead of the next cron run;
        # never more calls at the same time than the tenant's slots.
        events = sorted([(item['at'], 1) for item in lines(calls_log)] + [(item['at'], -1) for item in lines(ends_log)])
        running = [sum(step for _, step in events[:index + 1]) for index in range(len(events))]
        check(len(written) == len(USERS) and max(running) <= 3 and max(item['end'] - t0 for item in outcome.values()) < 3 * provider + 2,
              f'All written within seconds, at most 3 calls of the tenant at a time: {len(written)} {max(running)}')
        left = cron()
        check(left['suggested']['calls'] == len(queued) and len(lines(calls_log)) == len(USERS) and set(php(f"echo json_encode($db->fetchCol('SELECT DISTINCT state FROM mailsuggest WHERE mailboxid = {boxes['1']}'));")) == {'done'},
              f'The cron writes the rest, each exactly once: {left["suggested"]} {states}')
        measured['parallel' if provider == PROVIDER else 'parallel_%d_s' % provider] = {'users': len(USERS), 'written_at_once': len(written), 'queued_for_cron': len(queued), 'call_starts': [round(value, 2) for value in starts],
                                'answers': sorted(round(item['end'] - t0, 2) for item in outcome.values())}

    # --- One user, three messages at the same moment (three windows): one call, one request waits for it, the third goes to
    #     the cron at once instead of keeping a web process waiting --------------------------------------------------------------
    php(f"$db->query('DELETE FROM mailsuggest WHERE mailboxid = {boxes['1']}'); echo 'null';")
    windows = [Session(USERS[0]) for _ in range(3)]
    forms = [window.ask(message) for window, message in zip(windows, answer[1:4])]
    standin(default={'status': 'ok', 'delay': PROVIDER})
    outcome, barrier = {}, threading.Barrier(3)

    def window(index):
        barrier.wait()
        begin = time.time()
        status, body, _ = windows[index].suggest(forms[index], lanes[index][0])
        outcome[index] = {'took': time.time() - begin, 'status': status, 'written': 'data-mail-reply-suggest>' in body, 'queued': 'data-mail-reply-suggest-poll' in body}
    threads = [threading.Thread(target=window, args=(index,)) for index in range(3)]
    for thread in threads:
        thread.start()
    for thread in threads:
        thread.join()
    written = sorted(item['took'] for item in outcome.values() if item['written'])
    queued = [item['took'] for item in outcome.values() if item['queued']]
    check(all(item['status'] == 200 for item in outcome.values()) and len(written) == 2 and len(queued) == 1 and queued[0] < 1 and written[1] < 2 * PROVIDER + 2
          and len(lines(calls_log)) == 2, f'One user: one call, one waiting, the third left to the cron at once: {outcome}')
    check(cron()['suggested']['calls'] == 1 and len(lines(calls_log)) == 3, 'The cron writes the third')
    measured['one_user_three_windows'] = {'written': [round(value, 2) for value in written], 'queued': [round(value, 2) for value in queued]}

    # --- Background: a selection of 110 messages, new arrivals of two tenants in every run ------------------------------------
    php(f"$db->update('mailbox', ['aimode' => 'auto'], ['id IN (?)' => [{boxes['1']}, {boxes['2']}]]); echo 'null';")
    php(f"DEEC_Mail_Access::actAs(1, {USERS[0]}, static function () use ($db) {{ foreach (array_chunk({json.dumps(older)}, Mail_Model_Inbox::PICKABLE) as $part) (new Mail_Model_Inbox($db))->check(array_fill_keys($part, '0')); }}); echo 'null';")
    arrivals = {1: [], 2: []}
    done_in = {}
    number = 1000

    def arrive(client, count):
        global number
        ids = php(f"$out = []; foreach (range({number}, {number + count - 1}) as $n) $out[] = (new Mail_Service_Import($db))->import({client}, {boxes[str(client)]}, \"From: K <k$n@kunde-load.test>\\r\\nTo: <x@load.test>\\r\\nSubject: Neu $n\\r\\n"
                  f"Message-ID: <load-new-$n@kunde-load.test>\\r\\nDate: \" . gmdate('D, d M Y H:i:s +0000') . \"\\r\\nContent-Type: text/plain; charset=utf-8\\r\\n\\r\\nBitte um Rueckruf $n.\\r\\n\", ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 9, 'uid' => $n, 'arrival' => true, 'seen' => false])['id']; echo json_encode($out);")
        number += count
        return ids

    standin()
    background, runs = [], 0
    for run in range(1, 81):
        new = {1: arrive(1, 2), 2: arrive(2, 1)} if run <= 20 else {1: [], 2: []}
        for client, ids in new.items():
            arrivals[client] += [(i, run) for i in ids]
        result = cron()
        states = php(f"echo json_encode($db->fetchPairs(\"SELECT mailmessageid, state FROM mailai WHERE mailboxid IN ({boxes['1']}, {boxes['2']}) AND state NOT IN ('waiting', 'queued')\") ?: new stdClass());")
        for message in states:
            done_in.setdefault(int(message), run)
        background.append(result['calls'])
        runs = run
        if all(int(i) in done_in for i in older) and all(i in done_in for client in arrivals for i, _ in arrivals[client]):
            break
    waits = {client: [done_in[i] - at for i, at in arrivals[client]] for client in arrivals}
    selection = sorted(done_in[i] for i in older)
    check(all(wait == 0 for client in waits for wait in waits[client]), f'Every new arrival is checked in the run after it arrived, before the selection: {waits}')
    check(len(lines(calls_log)) == sum(background) and all(calls <= 5 for calls in background), f'At most 5 calls per run, each counted: {background}')
    measured['background'] = {'calls_per_run': 5, 'runs': runs, 'calls_per_run_used': background, 'arrival_wait_runs': {str(k): max(v) for k, v in waits.items()},
                              'selection_done_after_runs': selection[-1], 'selection_per_run': round(len(older) / selection[-1], 2),
                              'hours_for_selection_at_5_minutes': round(selection[-1] * 5 / 60, 2)}

    # --- The same with 10 calls per run (the operator's setting), a fresh selection ------------------------------------------
    php(f"$db->query(\"DELETE FROM mailai WHERE mailboxid = {boxes['1']} AND mailmessageid IN ({','.join(map(str, older))})\"); echo 'null';")
    php(f"DEEC_Mail_Access::actAs(1, {USERS[0]}, static function () use ($db) {{ foreach (array_chunk({json.dumps(older)}, Mail_Model_Inbox::PICKABLE) as $part) (new Mail_Model_Inbox($db))->check(array_fill_keys($part, '0')); }}); echo 'null';")
    ten = 0
    for run in range(1, 31):
        arrive(1, 2)
        ten += 1
        cron(10)
        if not php(f"echo json_encode((int)$db->fetchOne(\"SELECT COUNT(*) FROM mailai WHERE mailboxid = {boxes['1']} AND state IN ('waiting', 'queued')\"));"):
            break
    measured['background']['runs_for_selection_at_10_calls'] = ten

    # --- An immediate request while a run is busy with the queue ------------------------------------------------------------
    php(f"$db->query('DELETE FROM mailsuggest WHERE mailboxid = {boxes['1']}'); echo 'null';")
    arrive(1, 5)
    standin(default={'status': 'ok', 'delay': 1.0})
    busy = threading.Thread(target=cron)
    busy.start()
    for _ in range(100):
        if lines(calls_log):
            break
        time.sleep(.05)
    fields = sessions[USERS[7]].ask(answer[7])
    before = len(lines(calls_log))
    start = time.time()
    status, body, _ = sessions[USERS[7]].suggest(fields)
    stop = time.time()
    busy.join()
    measured['during_run'] = {'total': round(stop - start, 3), 'run_calls_before': before}
    check(status == 200 and 'data-mail-reply-suggest-poll' not in body and stop - start < 1.0 + 3, f'Written at once while the cron is busy: {measured["during_run"]}')
    print('Measured (seconds; provider stand-in %.1f s): ' % PROVIDER + json.dumps(measured))
    print(f'PASS: {checks} AI timing, parallel use and background capacity checks')
finally:
    mail_ini.write_text(ini)
    for process in [server] + [process for _, process in lanes]:
        process.terminate()
        process.wait(timeout=20)
    script.unlink(missing_ok=True)
    if 'boxes' in globals():
        php(f"$db->query('DELETE FROM mailsuggest WHERE mailboxid IN ({boxes['1']}, {boxes['2']})'); $db->query('DELETE FROM mailai WHERE mailboxid IN ({boxes['1']}, {boxes['2']})');"
            f" $db->query('UPDATE mailbox SET aimode = \\'off\\' WHERE id IN ({boxes['1']}, {boxes['2']})'); $db->query('DELETE FROM mailaiaccess WHERE clientid IN (1, 2)');"
            f" foreach (json_decode({json.dumps(json.dumps(seed['access']))}, true) as $row) $db->insert('mailaiaccess', $row); echo 'null';")
    log.close()
