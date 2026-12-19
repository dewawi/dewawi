#!/usr/bin/env python3
"""Settings > System > File storage (Admin_StorageController) over HTTP and in Chromium: only the system operator, GET for
reading and POST with the session token for changes; the protection check through the web server in the browser (a server
that delivers files/ is judged exposed, one that refuses it protected), the move of a tenant's files from the page, new
uploads into the library once it is protected, and the page at 390 and 1280 px in German and English.
Synthetic data in the disposable fixture only."""
from pathlib import Path
import hashlib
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
                            capture_output=True, text=True, env=dict(os.environ, DEWAWI_MAIL_TEST=str(work)), timeout=120)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)
    return json.loads(result.stdout or 'null')


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Session:
    def __init__(self, actor, tenant, page):
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        status, body, _ = self.open(f'{page}?actor={actor}&tenant={tenant}&locale=de_DE')
        token = re.search(r'name="dewawi-csrf-token" content="([^"]+)"', body)
        self.token = token.group(1) if token else ''

    def open(self, path, data=None, headers=None):
        request = urllib.request.Request(address + path, data=data, headers=headers or {}, method='POST' if data is not None else 'GET')
        try:
            response = self.opener.open(request, timeout=120)
        except urllib.error.HTTPError as error:
            response = error
        return response.status, response.read().decode(errors='replace'), response.headers

    def post(self, path, fields, token=True):
        return self.open(path, urllib.parse.urlencode(dict(fields, _csrf=self.token) if token else fields).encode(), {'Content-Type': 'application/x-www-form-urlencoded'})

    def upload(self, name, content):
        boundary = 'storageflow'
        body = f'--{boundary}\r\nContent-Disposition: form-data; name="_csrf"\r\n\r\n{self.token}\r\n'.encode()
        body += f'--{boundary}\r\nContent-Disposition: form-data; name="files[]"; filename="{name}"\r\nContent-Type: text/plain\r\n\r\n'.encode() + content + f'\r\n--{boundary}--\r\n'.encode()
        return self.open('/documents/upload', body, {'Content-Type': f'multipart/form-data; boundary={boundary}'})


text = lambda body: html.unescape(re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', body)))
sha = lambda content: hashlib.sha256(content).hexdigest()
place = lambda tenant, content: php(f'echo json_encode([is_file(BASE_PATH . "/" . DEEC_Storage::library({tenant}, "{sha(content)}")), is_file(BASE_PATH . "/" . Application_Service_DocumentStorage::old({tenant}, "{sha(content)}"))]);')

# Tenant 61 with three documents in the older place, administrated by 6161; tenant 62 by 6162. Actor 4 is the operator.
php(r'''
foreach ([61, 62] as $client) $db->query('INSERT IGNORE INTO client (id, parentid, company, activated) VALUES (?, 0, ?, 1)', [$client, 'Ablagetest ' . $client]);
foreach ([6161 => 61, 6162 => 62] as $user => $client) $db->insert('user', ['id' => $user, 'name' => 'Ablage ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => 1, 'activated' => 1, 'deleted' => 0]);
mailActor(6161, 61, 1);
$documents = new Application_Service_Documents($db, 61, 6161);
foreach (['Preisliste', 'Datenblatt', 'Montage'] as $title) $documents->add($title . '.txt', 'text/plain', "$title\nSynthetische Testunterlage.", 'text', null);
echo 'null';''')
check(php('echo json_encode(DEEC_Storage::protection()["state"]);') == 'unchecked', 'The fixture starts unchecked')

# --- HTTP: rights, methods and tokens ------------------------------------------------------------------------------------
operator = Session(4, 1, '/admin/storage')
status, body, _ = operator.open('/admin/storage')
check(status == 200 and 'data-storage-protection="unchecked"' in body and 'data-storage-tenant="61"' in body and 'data-storage-check' in body, f'The operator sees the page ({status})')
row = re.search(r'<tr data-storage-tenant="61"[^>]*>', body).group(0)
check('data-old="3"' in row and 'data-library="0"' in row and 'data-storage-copy' not in body and 'Übernahme nach bestandener Schutzprüfung' in text(body), 'Unchecked: counts shown, no move offered')
check('Preisliste' not in body and 'Synthetische' not in body, 'No names or contents on the page')
for actor, tenant in [(6161, 61), (3, 1)]:
    status, body, _ = Session(actor, tenant, '/admin/storage').open('/admin/storage')
    check(status in (403, 404) and 'data-storage' not in body, f'No page without the operator identity ({actor}: {status})')
status, _, _ = operator.open('/admin/storage/check')
check(status == 405, f'Checking needs POST ({status})')
status, _, _ = operator.post('/admin/storage/check', {}, token=False)
check(status == 403, f'Checking needs the session token ({status})')
status, _, headers = operator.post('/admin/storage/copy', {'tenant': 61, 'direction': 'copy'})
check(status == 302 and 'ADMIN_STORAGE_UNPROTECTED' not in text(operator.open('/admin/storage')[1]) and place(61, b'Preisliste\nSynthetische Testunterlage.') == [False, True],
      f'No move before the check ({status})')
for fields in [{'tenant': 999, 'direction': 'copy'}, {'tenant': 61, 'direction': 'copy', 'after': '../x'}, {'tenant': 'x'}]:
    check(operator.post('/admin/storage/copy', fields)[0] == 404, 'Unknown tenant or step: ' + json.dumps(fields))
status, body, _ = operator.post('/admin/storage/check', {})
token = re.search(r'name="token" value="([a-f0-9]{32})"', body)
check(status == 200 and token and 'data-storage-probe' in body, 'The check writes a probe and asks the browser for it')
status, _, _ = operator.post('/admin/storage/judge', {'token': token.group(1), 'answers[]': ['']})
check(status == 302 and php('echo json_encode(DEEC_Storage::protection()["state"]);') == 'unchecked', 'Incomplete answers record nothing')

# --- Browser: the check and the move --------------------------------------------------------------------------------------
chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']
FLOW = r"""
const f=document.getElementById('f');let stage=0,seen=[];
f.onload=function(){
 const d=f.contentDocument,state=d.querySelector('[data-storage-protection]');
 try{
  if(state)seen.push(state.getAttribute('data-storage-protection'));
  if(stage===0&&d.querySelector('[data-storage-check]')){stage=1;d.querySelector('[data-storage-check]').click();return;}
  if(stage===1&&state&&!d.querySelector('[data-storage-probe]')){stage=2;const copy=d.querySelector('[data-storage-tenant="%(tenant)s"] [data-storage-copy]');if(%(move)s&&copy){copy.click();return;}}
  if(stage===2&&d.querySelector('[data-storage-step="done"]')){stage=3;seen.push(d.querySelector('[data-storage-step]').textContent.trim());f.src='/admin/storage';return;}
  if(stage>=2){const row=d.querySelector('[data-storage-tenant="%(tenant)s"]');document.title='DONE | '+seen.join(' | ')+' | old='+row.getAttribute('data-old')+' library='+row.getAttribute('data-library')
   +' | '+(row.querySelector('[data-storage-copy]')?'copy':'nocopy')+' | '+(d.documentElement.scrollWidth>f.clientWidth+1?'OVERFLOW':'FIT');}
 }catch(e){document.title='FAIL '+e.message;}
};
"""


def browse(width, locale, move, expose=False, shot=None):
    (work/'expose-files').unlink(missing_ok=True)
    if expose:
        (work/'expose-files').write_text('1')
    (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><title>wait</title><style>body{margin:0}iframe{border:0;display:block}</style>'
                                     f'<iframe id="f" style="width:{width}px;height:100vh" src="/admin/storage?actor=4&tenant=1&locale={locale}"></iframe><script>'
                                     + FLOW % {'tenant': 61, 'move': 'true' if move else 'false'} + '</script>')
    profile = '--user-data-dir=' + str(work/f'chromium-storage-{width}')
    dom = subprocess.run(chromium + ['--virtual-time-budget=30000', '--dump-dom', profile, address + '/browser.html'], capture_output=True, text=True, timeout=180).stdout
    (work/'expose-files').unlink(missing_ok=True)
    return html.unescape((re.search(r'<title>(.*?)</title>', dom, re.S) or [None, 'no title'])[1])


title = browse(1280, 'de_DE', move=True, expose=True)
check(title.startswith('DONE') and 'exposed' in title and 'nocopy' in title and 'old=3 library=0' in title and php('echo json_encode(DEEC_Storage::protection()["state"]);') == 'exposed',
      'A server that delivers files/ is judged exposed; nothing is moved: ' + title)
admin61 = Session(6161, 61, '/documents')
status, _, _ = admin61.upload('Offen.txt', b'Offen\nSynthetische Testunterlage.')
check(status == 302 and place(61, b'Offen\nSynthetische Testunterlage.') == [False, True], 'Exposed: a new upload stays in the older place')
title = browse(1280, 'de_DE', move=True)
check(title.startswith('DONE') and 'protected' in title and 'Übernahme' in title and '4 geprüft, 4 kopiert' in title and 'old=0 library=4' in title and 'nocopy' in title and title.endswith('FIT'),
      'The check passes and the tenant is moved from the page: ' + title)
check(all(place(61, f'{name}\nSynthetische Testunterlage.'.encode())[0] for name in ['Preisliste', 'Datenblatt', 'Montage', 'Offen']), 'All contents in the library')
check(place(61, b'Preisliste\nSynthetische Testunterlage.')[1], 'The older place is kept')
status, _, _ = admin61.upload('Neu.txt', b'Neu\nSynthetische Testunterlage.')
check(status == 302 and place(61, b'Neu\nSynthetische Testunterlage.') == [True, False], 'Protected: a new upload goes only into the library')
file_id = int(php("echo json_encode($db->fetchOne(\"SELECT id FROM mailknowledgefile WHERE clientid = 61 AND filename = 'Preisliste.txt'\"));"))
status, body, _ = admin61.open(f'/documents/file/id/{file_id}')
check(status == 200 and body.startswith('Preisliste'), f'Download read from the library ({status})')
stored = php('echo json_encode(DEEC_Storage::library(61, "' + sha(b'Preisliste\nSynthetische Testunterlage.') + '"));')
status, body, _ = admin61.open('/' + stored)
check(status == 404 and 'Preisliste' not in body, f'Not reachable through the files route of the fixture ({status})')

# --- The page in both languages and widths --------------------------------------------------------------------------------
for locale, words in [('de_DE', ['Dateiablage', 'Geschützt', 'Vollständig in der Ablage']), ('en_US', ['File storage', 'Protected', 'Completely in the storage'])]:
    for width in [1280, 390]:
        target = shots/f'storage-{locale[:2]}-{width}.png'
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><title>wait</title><style>body{margin:0}iframe{border:0;display:block}</style>'
                                         f'<iframe id="f" style="width:{width}px;height:100vh" src="/admin/storage?actor=4&tenant=1&locale={locale}"></iframe>'
                                         '<script>document.getElementById("f").onload=function(){const d=this.contentDocument;document.title=(d.documentElement.scrollWidth>this.clientWidth+1?"OVERFLOW":"FIT")+" | "+d.body.innerText.replace(/\\s+/g," ")}</script>')
        profile = '--user-data-dir=' + str(work/f'chromium-storage-{width}')
        subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{1000 if width > 500 else 1600}', '--screenshot=' + str(target), profile, address + '/browser.html'], capture_output=True, timeout=90)
        dom = subprocess.run(chromium + ['--virtual-time-budget=8000', '--dump-dom', profile, address + '/browser.html'], capture_output=True, text=True, timeout=90).stdout
        title = html.unescape((re.search(r'<title>(.*?)</title>', dom, re.S) or [None, 'no title'])[1])
        check(target.stat().st_size > 5000 and title.startswith('FIT') and all(word in title for word in words), f'Page {locale} {width}: {title[:300]}')

# The stages after this one start again from an unchecked installation.
(work/'files/library/protection.json').unlink()
print(f'PASS: {checks} file storage page checks (operator only, methods and tokens, protection check exposed and protected in the browser, move from the page, uploads, DE/EN 1280/390 px); screenshots in {shots}')
