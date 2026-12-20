"""Documents of records over loopback HTTP with the real ACL and CSRF plugins, then the files tab of the masks in headless
Chromium in German and English at 1280/390 px with screenshots: uploading several files through the block's own file
input, versions and unchanged content, the tab when the older files folder cannot be written. Refused: other tenants,
missing rights, no token. Synthetic data only."""
from pathlib import Path
import base64
import html
import http.cookiejar
import json
import os
import re
import subprocess
import sys
import urllib.error
import urllib.request
import uuid

work = Path(sys.argv[1]).resolve()
address = sys.argv[2]
if not re.fullmatch(r'/tmp/dewawi-library-[a-zA-Z0-9_]+', str(work)) or not re.fullmatch(r'http://127\.0\.0\.1:[0-9]+', address):
    raise RuntimeError('Only the disposable local library fixture is accepted')
root = Path(__file__).resolve().parents[2]
checks = 0


def check(ok, message):
    global checks
    checks += 1
    if not ok:
        raise AssertionError(message)


def php(code):
    result = subprocess.run(['php'], input='<?php require ' + json.dumps(str(root/'tests/library/bootstrap.php')) + '; ' + code, capture_output=True, text=True,
                            env=dict(os.environ, DEWAWI_LIBRARY_TEST=str(work)), timeout=60)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)
    return json.loads(result.stdout or 'null')


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Session:
    def __init__(self, actor, locale='de_DE'):
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        status, body, _ = self.get(f'/record?actor={actor}&locale={locale}&record=contacts/contact&id=4111')
        token = re.search(r'name="dewawi-csrf-token" content="([^"]+)"', body)
        self.token = token.group(1) if token else ''

    def open(self, path, data=None, headers=None):
        request = urllib.request.Request(address + path, data=data, headers=headers or {}, method='POST' if data is not None else 'GET')
        try:
            response = self.opener.open(request, timeout=60)
        except urllib.error.HTTPError as error:
            response = error
        return response.status, response.read().decode(errors='replace'), response.headers

    def get(self, path):
        return self.open(path, headers={'X-Requested-With': 'XMLHttpRequest'})

    def post(self, path, fields, files=(), token=True):
        boundary = uuid.uuid4().hex
        parts = []
        for name, value in (fields.items() if isinstance(fields, dict) else fields):
            parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode())
        for name, filename, content, kind in files:
            parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"; filename="{filename}"\r\nContent-Type: {kind}\r\n\r\n'.encode() + content + b'\r\n')
        headers = {'Content-Type': f'multipart/form-data; boundary={boundary}', 'X-Requested-With': 'XMLHttpRequest'}
        if token:
            headers['X-DEWAWI-CSRF'] = self.token
        return self.open(path, b''.join(parts) + f'--{boundary}--\r\n'.encode(), headers)


def text(body):
    return ' '.join(html.unescape(re.sub(r'<[^>]+>', ' ', body)).split())


def own(record, recordid):
    return php(f"echo json_encode($db->fetchAll('SELECT d.title, v.filename FROM librarydocument d JOIN libraryversion v ON v.knowledgeid = d.id WHERE d.record = ? AND d.recordid = ? ORDER BY d.id, v.id', ['{record}', {recordid}]));")


contact = '/documents/use?record=contacts/contact&recordid=4111'
admin = Session(4101)
check(admin.token != '', 'The record page carries the session token')

# --- HTTP: uploading own files of a record ---------------------------------------------------------------------------------------------
status, body, _ = admin.post(contact, {'op': 'upload'}, [('files[]', 'Angebot A.txt', b'Angebot A\nStand 1', 'text/plain'), ('files[]', 'Plan B.txt', b'Plan B', 'text/plain')])
check(status == 200 and '2 hinzugefügt' in text(body), 'Two own files added: ' + text(body)[:300])
status, body, _ = admin.post(contact, {'op': 'upload'}, [('files[]', 'Angebot A.txt', b'Angebot A\nStand 2', 'text/plain'), ('files[]', 'Plan B.txt', b'Plan B', 'text/plain')])
check(status == 200 and 'neue Version' in text(body) and 'unverändert' in text(body), 'Changed content is a version, the same content unchanged: ' + text(body)[:300])
check([row['title'] for row in own('contacts/contact', 4111)] == ['Angebot A', 'Angebot A', 'Plan B'], 'Versions of the own files')
check(admin.post(contact, {'op': 'upload'}, [('files[]', 'x.txt', b'x', 'text/plain')], token=False)[0] == 403, 'No token, no upload')
check(admin.get(contact + '&op=upload')[0] == 405, 'Uploading is never GET')
status, body, _ = admin.post(contact, {'op': 'upload'})
check(status == 200 and 'dw-alert--danger' in body, 'Nothing chosen is said in the block')
check(Session(4201).post(contact, {'op': 'upload'}, [('files[]', 'fremd.txt', b'fremd', 'text/plain')])[0] == 404, 'Another tenant cannot upload to the record')
check(Session(4103).post(contact, {'op': 'upload'}, [('files[]', 'lesen.txt', b'lesen', 'text/plain')])[0] == 403, 'Viewing the record does not allow adding')
check(len(own('contacts/contact', 4111)) == 3, 'Refused uploads stored nothing')

# --- Browser ----------------------------------------------------------------------------------------------------------------------------
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']
DRIVER = r'''<!doctype html><meta charset="utf-8"><title>START</title><style>body{margin:0}iframe{border:0;display:block}</style><iframe id="f" style="width:%dpx;height:100vh" src="%s"></iframe><script>
const STEPS=%s;const f=document.getElementById("f");const out={};let i=0,n=0;
const run=function(){const d=f.contentDocument,w=f.contentWindow;if(!d||!w.jQuery){return setTimeout(run,100)}w.confirm=function(){return true};
 if(i>=STEPS.length){document.title="DONE "+(d.documentElement.scrollWidth>f.clientWidth+1?"OVERFLOW ":"FIT ")+JSON.stringify(out);return}
 const s=STEPS[i];const el=s[1]&&s[0]!=="eval"?d.querySelector(s[1]):null;
 if(s[0]!=="eval"&&!el){if(++n<150)return setTimeout(run,100);document.title="MISSING "+i+" "+s[1];return}
 if(s[0]==="click")el.click();
 if(s[0]==="set"){el.value=s[2];el.dispatchEvent(new Event("change",{bubbles:true}))}
 if(s[0]==="files"){const dt=new DataTransfer();for(const x of s[2]){const file=new File([Uint8Array.from(atob(x[1]),c=>c.charCodeAt(0))],x[0],{type:x[2]});if(x[3])Object.defineProperty(file,"webkitRelativePath",{value:x[3]});dt.items.add(file)}el.files=dt.files;el.dispatchEvent(new Event("change",{bubbles:true}))}
 if(s[0]==="eval"){const v=(new w.Function("d","return "+s[1]))(d);if(s[3]&&!v){if(++n<150)return setTimeout(run,100);document.title="UNTIL "+i+" "+s[1];return}out[s[2]]=v}
 if(s[0]==="wait"&&s[2]){out[s[2]]=el.textContent.trim()}
 i++;n=0;setTimeout(run,s[0]==="click"||s[0]==="files"||s[0]==="set"?400:50)};
f.onload=function(){setTimeout(run,200)};</script>'''


def drive(name, path, width, steps, shot=False):
    page = f'drive-{name}-{width}'
    (work/f'{page}.html').write_text(DRIVER % (width, path, json.dumps(steps)))
    profile = '--user-data-dir='+str(work/f'chromium-{name}-{width}')
    dom = subprocess.run(chromium + ['--virtual-time-budget=30000', '--dump-dom', profile, f'{address}/{page}.html'], capture_output=True, text=True, timeout=120).stdout
    title = html.unescape((re.search(r'<title>(.*?)</title>', dom, re.S) or [None, 'no title'])[1])
    check(title.startswith('DONE FIT'), f'{name} {width}: {title[:400]}')
    if shot:
        target = shots/f'{name}-{width}.png'
        subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=30000', f'--window-size={width},{900 if width > 500 else 1300}', '--screenshot='+str(target), profile + '-shot', f'{address}/{page}.html'], capture_output=True, timeout=120)
        check(target.exists() and target.stat().st_size > 5000, f'Screenshot {target.name}')
    return json.loads(title.split(' ', 2)[2])


def b64(data):
    return base64.b64encode(data).decode()


notice = '[data-record-documents] [data-record-documents-notice]'
rows = 'd.querySelectorAll("[data-record-documents] [data-record-documents-use]").length'
# Several files chosen in the block's own file input are uploaded in one go and listed.
result = drive('upload', '/record?actor=4101&record=items/item&id=4121', 1280, [
    ['files', '[data-record-documents-files]', [['Zeichnung 1.txt', b64(b'Zeichnung 1'), 'text/plain'], ['Zeichnung 2.txt', b64(b'Zeichnung 2'), 'text/plain']]],
    ['wait', notice, 'notice'], ['eval', rows, 'rows']], shot=True)
check(result['notice'] == '2 hinzugefügt' and result['rows'] == 2, f'Uploaded in the browser: {result}')
check([row['filename'] for row in own('items/item', 4121)] == ['Zeichnung 1.txt', 'Zeichnung 2.txt'], 'Stored as own files of the item')

# The files tab shows the documents also where the older files folder cannot be written; its frame only where it can.
for record, recordid in [('items/item', 4121), ('contacts/contact', 4111)]:
    for writable in ['1', '0']:
        result = drive(f'tab-{record.split("/")[0]}-{writable}', f'/record?actor=4101&record={record}&id={recordid}&writable={writable}', 1280, [
            ['eval', 'd.querySelectorAll("[data-record-documents] [data-record-documents-body]").length', 'block', True], ['eval', 'd.querySelectorAll("#tabFiles iframe").length', 'frames']])
        check(result['block'] == 1 and result['frames'] == int(writable), f'{record} writable={writable}: {result}')
# German and English, desktop and phone: the block with its own files and the buttons.
for locale in ['de_DE', 'en_US']:
    for width in [1280, 390]:
        result = drive(f'block-{locale[:2]}', f'/record?actor=4101&locale={locale}&record=contacts/contact&id=4111', width, [
            ['eval', rows, 'rows', True], ['eval', 'd.querySelector("[data-record-documents-open]").textContent.trim()', 'pick'],
            ['eval', 'd.querySelector("[data-record-documents] .dw-record-documents__upload label").offsetWidth', 'upload']], shot=True)
        check(result['rows'] == 2 and result['pick'] in ('Aus Unterlagen hinzufügen', 'Add from documents') and result['upload'] > 0, f'Block {locale} {width}: {result}')

print(f'PASS: {checks} record documents HTTP, rights and browser checks; screenshots in {shots}')
