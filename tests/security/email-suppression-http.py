#!/usr/bin/env python3
"""Manual advertising suppression of contact addresses over HTTP: real ACL, CSRF, controller, isolated MariaDB, Chromium."""
from pathlib import Path
import http.cookiejar
import json
import os
import re
import shutil
import signal
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

root = Path(__file__).resolve().parents[2]
front = root / 'tests/security/fixtures/email-suppression-http.php'
work = Path(tempfile.mkdtemp(prefix='dewawi-suppression-http-'))
database = web = None
checks = 0


def check(ok, message):
    global checks
    if not ok:
        raise AssertionError(message)
    checks += 1


def php(*args):
    return json.loads(subprocess.check_output(['php', str(front), str(work), *args], text=True) or 'null')


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Session:
    def __init__(self, user=None, parent=100):
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.csrf = self.token = ''
        if user:
            assert self.get(f'/fixture/login/{user}')[1] == '{"ok":true}'
            self.page('contact', parent)

    def open(self, path, data=None, headers=None, method=None):
        request = urllib.request.Request(address + path, data=data, headers=headers or {}, method=method or ('POST' if data is not None else 'GET'))
        try:
            response = self.opener.open(request, timeout=30)
        except urllib.error.HTTPError as error:
            response = error
        return response.status, response.read().decode(), response.headers

    def get(self, path, headers=None):
        return self.open(path, headers=headers)[:2]

    def page(self, kind='contact', parent=100):
        status, body = self.get(f'/fixture/page/{kind}/{parent}')
        if status == 200:
            self.csrf = re.search(r'name="dewawi-csrf-token" content="([a-f0-9]{64})"', body).group(1)
            self.token = re.search(r'data-csrf="([a-f0-9]{64})"', body).group(1)
        return status, body

    # As js/global.js sends it: AJAX, session token in the header, suppression token and fields in the body.
    def suppression(self, fields, header=True, ajax=True, method='POST', path='/contacts/email/suppression'):
        headers = {'Content-Type': 'application/x-www-form-urlencoded'}
        if ajax:
            headers['X-Requested-With'] = 'XMLHttpRequest'
        if header is True:
            headers['X-DEWAWI-CSRF'] = self.csrf
        elif header:
            headers['X-DEWAWI-CSRF'] = header
        body = urllib.parse.urlencode(fields, doseq=True).encode()
        if method == 'GET':
            return self.open(path + '?' + body.decode(), headers=headers)
        return self.open(path, body, headers)


def fields(session, email_id, operation, reason='', **extra):
    return {'id': email_id, 'operation': operation, 'reason': reason, 'csrf': session.token, **extra}


try:
    # Disposable MariaDB with the tables of the flow; synthetic tenants, users, contacts and addresses only.
    result = subprocess.run(['mariadb-install-db', '--no-defaults', '--datadir=' + str(work / 'data'), '--tmpdir=' + str(work), '--auth-root-authentication-method=normal', '--skip-test-db'], stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
    if result.returncode:
        raise RuntimeError(result.stdout)
    database = subprocess.Popen(['mariadbd', '--no-defaults', '--datadir=' + str(work / 'data'), '--socket=' + str(work / 'mysql.sock'), '--skip-networking', '--tmpdir=' + str(work), '--pid-file=' + str(work / 'server.pid'),
                                 '--log-error=' + str(work / 'server.log'), '--innodb-buffer-pool-size=32M', '--innodb-log-file-size=8M'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    for _ in range(200):
        if database.poll() is not None:
            raise RuntimeError((work / 'server.log').read_text())
        if subprocess.run(['mariadb-admin', '--no-defaults', '--socket=' + str(work / 'mysql.sock'), '--user=root', 'ping'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL).returncode == 0:
            break
        time.sleep(.1)
    subprocess.run(['mariadb', '--no-defaults', '--socket=' + str(work / 'mysql.sock'), '--user=root', '-e', 'CREATE DATABASE suppression_http'], check=True)
    (work / 'session').mkdir()
    # In-memory test transport in place of PHPMailer: nothing is delivered.
    (work / 'library/PHPMailer').mkdir(parents=True)
    shutil.copyfile(root / 'tests/security/fixtures/suppression-mailer.php', work / 'library/PHPMailer/PHPMailer.php')
    for name in ['SMTP.php', 'Exception.php']:
        (work / 'library/PHPMailer' / name).write_text('<?php // Test transport only.\n')
    emails = php('seed')
    CONTACT, PERSON, OTHER, FOREIGN, ORPHAN, STAFF = (emails[key] for key in ['contact', 'person', 'other', 'foreign', 'orphan', 'user'])
    with socket.socket() as probe:
        probe.bind(('127.0.0.1', 0))
        port = probe.getsockname()[1]
    address = f'http://127.0.0.1:{port}'
    web = subprocess.Popen(['php', '-S', f'127.0.0.1:{port}', str(front)], env=dict(os.environ, DEWAWI_SUPPRESSION_HTTP=str(work)), stdout=subprocess.DEVNULL, stderr=open(work / 'http.log', 'w'))
    for _ in range(100):
        try:
            socket.create_connection(('127.0.0.1', port), timeout=.1).close()
            break
        except OSError:
            time.sleep(.05)

    state = lambda: php('state')
    flags = lambda: {int(row['id']): (row['suppressed'], row['suppressionreason']) for row in state()['email']}
    editor, reader, foreign, child, admin = Session(41), Session(42), Session(43, 200), Session(44), Session(46)

    # Rejections first: the stored state and its history stay exactly as they are.
    before = state()
    unchanged = lambda message: check(state() == before, message + ': state or history changed')
    status, body, headers = reader.suppression(fields(reader, CONTACT, 'suppress'))
    check(status == 403 and json.loads(body)['ok'] is False, f'Reader (view only) refused: {status}')
    status, _, headers = reader.suppression(fields(reader, CONTACT, 'suppress'), ajax=False)
    check(status == 403 and headers['X-Fixture-Rejected'] == 'default/error/forbidden', f'Reader without AJAX refused before the controller: {status}')
    check(admin.suppression(fields(admin, CONTACT, 'suppress'))[0] == 403, 'Administrator with view only refused, no blanket admin release')
    guest = Session()
    guest.csrf, guest.token = editor.csrf, editor.token
    check(guest.suppression(fields(guest, CONTACT, 'suppress'))[0] == 401, 'Without login refused')
    unchanged('Reader, administrator, guest')

    status, body, headers = editor.suppression(fields(editor, CONTACT, 'suppress'))
    check(status == 200 and json.loads(body) == {'ok': True}, f'Editor suppresses through the real route: {status} {body[:200]}, rejected by {headers.get("X-Fixture-Rejected")}')
    after = state()
    record = [row for row in after['suppression'] if row['clientid'] == '7' and row['email'] == 'kunde@example.invalid']
    check(len(record) == 1 and record[0]['active'] == '1' and record[0]['reason'] == 'manual' and record[0]['suppressedby'] == '41', 'Durable suppression with user: ' + json.dumps(record))
    check(after['events'][-1] == {'clientid': '7', 'email': 'kunde@example.invalid', 'action': 'suppress', 'reason': 'manual', 'createdby': '41'}, 'History entry with user')
    flag = flags()
    check(flag[CONTACT] == ('1', 'manual') and flag[PERSON] == ('1', 'manual') and flag[OTHER] == ('0', None) and flag[FOREIGN] == ('0', None), 'Same address of the same tenant marked, others unchanged: ' + json.dumps(flag))
    check(php('send') == {'sent': False, 'blocked': True, 'envelopes': 0}, 'Active suppression blocks advertising (test transport)')

    # Every refused release or manipulated request leaves the suppression and its history untouched.
    before = state()
    cases = [
        ('reader release', reader, fields(reader, CONTACT, 'release', 'Synthetic reason'), {}, 403),
        ('admin with view only', admin, fields(admin, CONTACT, 'release', 'Synthetic reason'), {}, 403),
        ('other tenant', foreign, fields(foreign, CONTACT, 'release', 'Synthetic reason'), {}, 400),
        ('own tenant parent missing', editor, fields(editor, ORPHAN, 'suppress'), {}, 400),
        ('non-contact parent', editor, fields(editor, STAFF, 'suppress'), {}, 400),
        ('other tenant address', editor, fields(editor, FOREIGN, 'suppress'), {}, 400),
        ('empty reason', editor, fields(editor, CONTACT, 'release', ''), {}, 400),
        ('blank reason', editor, fields(editor, CONTACT, 'release', '   '), {}, 400),
        ('reason as list', editor, {'id': CONTACT, 'operation': 'release', 'reason[]': ['a', 'b'], 'csrf': editor.token}, {}, 400),
        ('invalid operation', editor, fields(editor, CONTACT, 'delete', 'Synthetic reason'), {}, 400),
        ('missing operation', editor, {'id': CONTACT, 'reason': 'Synthetic reason', 'csrf': editor.token}, {}, 400),
        ('invalid id', editor, fields(editor, 'x', 'release', 'Synthetic reason'), {}, 400),
        ('missing suppression token', editor, {'id': CONTACT, 'operation': 'release', 'reason': 'Synthetic reason'}, {}, 400),
        ('invalid suppression token', editor, {**fields(editor, CONTACT, 'release', 'Synthetic reason'), 'csrf': 'f' * 64}, {}, 400),
        ('missing session token', editor, fields(editor, CONTACT, 'release', 'Synthetic reason'), {'header': False}, 403),
        ('invalid session token', editor, fields(editor, CONTACT, 'release', 'Synthetic reason'), {'header': 'e' * 64}, 403),
        ('GET', editor, fields(editor, CONTACT, 'release', 'Synthetic reason'), {'method': 'GET'}, 405),
        ('unknown action', editor, fields(editor, CONTACT, 'release', 'Synthetic reason'), {'path': '/contacts/email/suppressionx'}, 403),
    ]
    for name, session, payload, options, expected in cases:
        status, body, _ = session.suppression(payload, **options)
        check(status == expected, f'{name}: status {status}, expected {expected}')
        check(state() == before, f'{name}: state or history changed')
    # Ordinary auto-save of the address keeps the suppression.
    status, body, _ = editor.open(f'/contacts/email/edit/id/{CONTACT}', urllib.parse.urlencode({'email': 'Kunde@example.invalid', 'suppressed': '0', 'suppressionreason': ''}).encode(),
                                  {'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': editor.csrf})
    check(status == 200 and json.loads(body)['ok'] and state()['suppression'] == before['suppression'] and flags()[CONTACT] == ('1', 'manual'), f'Auto-save does not release: {status} {body[:200]}')

    # The release with an explicit reason, from the contact person (same stored address), by the editor.
    editor.page('contactperson', 300)
    status, body, _ = editor.suppression(fields(editor, PERSON, 'release', '  Synthetic consent renewed  '))
    check(status == 200 and json.loads(body) == {'ok': True}, f'Release with reason: {status} {body[:200]}')
    after = state()
    record = [row for row in after['suppression'] if row['clientid'] == '7' and row['email'] == 'kunde@example.invalid'][0]
    check(record['active'] == '0' and record['releasedby'] == '41' and record['releasereason'] == 'Synthetic consent renewed', 'Release stored with user and reason: ' + json.dumps(record))
    check(after['events'][-1] == {'clientid': '7', 'email': 'kunde@example.invalid', 'action': 'release', 'reason': 'Synthetic consent renewed', 'createdby': '41'}, 'Release history with user and reason')
    check(flags()[CONTACT] == ('0', None) and flags()[PERSON] == ('0', None), 'Both stored copies released')
    sent = php('send'); check(sent == {'sent': True, 'blocked': False, 'envelopes': 1}, 'Released address receives advertising again (test transport): ' + json.dumps(sent))

    # Shared parent contacts: the child tenant works on the parent's stored address, never on another tenant.
    status, body, _ = child.suppression(fields(child, CONTACT, 'suppress'))
    child_status = status
    if status == 200:
        check(state()['events'][-1]['clientid'] == '7' and state()['events'][-1]['createdby'] == '44' and flags()[FOREIGN] == ('0', None), 'Child suppression stays in the contact tenant')
        check(child.suppression(fields(child, CONTACT, 'release', 'Synthetic child reason'))[0] == 200 and flags()[CONTACT] == ('0', None), 'Child releases the shared address with a reason')
    check(foreign.suppression(fields(foreign, FOREIGN, 'suppress'))[0] == 200 and flags()[FOREIGN] == ('1', 'manual') and flags()[CONTACT] == ('0', None), 'Other tenant changes only its own address')
    check(foreign.suppression(fields(foreign, FOREIGN, 'release', 'Synthetic foreign reason'))[0] == 200 and flags()[FOREIGN] == ('0', None), 'Other tenant releases its own address')

    # Chromium: contact and contact person page with the real global.js; suppress, reload, cancel, release with reason.
    script = r'''
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('page');let step='start';
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 const load=(action,name)=>new Promise((resolve,reject)=>{step=name;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step+' '+((frame.contentDocument.getElementById('messages')||{}).textContent||''))),15000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,200)};action()});
 const row=(address)=>frame.contentDocument.querySelector('[data-address="'+address+'"]');
 const button=(address)=>row(address).querySelector('[data-email-suppression]');
 const fits=(element)=>{const box=element.getBoundingClientRect();return box.width>0&&box.left>=0&&box.right<=frame.clientWidth&&frame.contentDocument.documentElement.scrollWidth<=frame.clientWidth+1};
 const answer=(confirmed,reason)=>{frame.contentWindow.confirm=()=>confirmed;frame.contentWindow.prompt=()=>reason};
 const settle=()=>new Promise(resolve=>setTimeout(resolve,1200));
 try {
  // The browser logs in as the editor with its own session.
  await load(()=>frame.src='/fixture/login/41','login');
  for (const [kind,id] of [['contact',100],['contactperson',300]]) {
   await load(()=>frame.src='/fixture/page/'+kind+'/'+id,kind);
   check(row('kunde@example.invalid').dataset.state==='open'&&button('kunde@example.invalid').dataset.operation==='suppress'&&fits(button('kunde@example.invalid')),kind+': open address offered for suppression');
   answer(false,null);button('kunde@example.invalid').click();await settle();
   check(row('kunde@example.invalid').dataset.state==='open'&&!button('kunde@example.invalid').disabled,kind+': cancelled suppression changes nothing');
   answer(true,null);await load(()=>button('kunde@example.invalid').click(),kind+' suppress');
   check(row('kunde@example.invalid').dataset.state==='suppressed'&&button('kunde@example.invalid').dataset.operation==='release',kind+': suppressed after reload');
   await load(()=>frame.contentWindow.location.reload(),kind+' reload');
   check(row('kunde@example.invalid').dataset.state==='suppressed',kind+': suppression kept after reload');
   answer(true,null);button('kunde@example.invalid').click();await settle();
   check(row('kunde@example.invalid').dataset.state==='suppressed',kind+': cancelled release changes nothing');
   answer(true,'   ');button('kunde@example.invalid').click();await settle();
   check(row('kunde@example.invalid').dataset.state==='suppressed',kind+': empty reason releases nothing');
   answer(true,'Synthetic browser reason '+kind);await load(()=>button('kunde@example.invalid').click(),kind+' release');
   check(row('kunde@example.invalid').dataset.state==='open'&&fits(button('kunde@example.invalid')),kind+': released with reason');
  }
  result.textContent='PASS';
 } catch (error) { result.textContent='FAIL after '+step+': '+error.message; }
})();
'''
    chromium = shutil.which('chromium')
    if not chromium:
        raise SystemExit('Chromium is required for the suppression browser checks')
    for width in [1280, 390]:
        events_before = len(state()['events'])
        (work / f'browser-{width}.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:700px;border:0}</style><pre id="result">PENDING</pre>'
                                                    '<iframe id="page" style="width:%dpx"></iframe><script>%s</script>' % (width, script))
        browser = subprocess.run([chromium, '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--no-proxy-server', '--virtual-time-budget=60000',
                                  '--user-data-dir=' + str(work / f'chromium-{width}'), '--dump-dom', f'{address}/fixture/browser-{width}.html'], capture_output=True, text=True, timeout=120)
        match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
        check(match and match.group(1) == 'PASS', f'Chromium {width}px: ' + (match.group(1) if match else browser.stderr[-1500:]))
        events = state()['events'][events_before:]
        check([(e['action'], e['createdby']) for e in events] == [('suppress', '41'), ('release', '41'), ('suppress', '41'), ('release', '41')]
              and events[1]['reason'] == 'Synthetic browser reason contact' and events[3]['reason'] == 'Synthetic browser reason contactperson', f'Browser history {width}px: ' + json.dumps(events))
        print(f'PASS: Chromium {width}px contact and contact person: suppress, reload, cancel, empty reason, release with reason')
    print(f'PASS: {checks} suppression HTTP, ACL, CSRF, tenant, history, auto-save, transport and browser checks (child tenant: status {child_status})')
finally:
    for process in [web, database]:
        if process:
            process.terminate()
            process.wait(timeout=20)
    if os.environ.get('DEWAWI_SUPPRESSION_KEEP'):
        print('Kept: ' + str(work))
    else:
        shutil.rmtree(work)
