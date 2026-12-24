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
# Who only views the record sees its documents without the controls to add or remove them, and removing is refused too.
status, body, _ = Session(4103).get('/documents/record?record=contacts/contact&recordid=4111')
check(status == 200 and 'Angebot A' in body and not re.search(r'data-record-documents-open|value="(?:upload|remove)"', body), 'Viewing the record: documents without adding or removing: ' + text(body)[:300])
uses = lambda: php("echo json_encode(array_map('intval', $db->fetchCol(\"SELECT id FROM libraryuse WHERE record = 'contacts/contact' AND recordid = 4111 ORDER BY id\")));")
before = uses()
check(before and Session(4103).post(contact, {'op': 'remove', 'use': str(before[0])})[0] == 403 and uses() == before, 'Viewing the record does not allow removing')
check(len(own('contacts/contact', 4111)) == 3, 'Refused uploads stored nothing')
# Tasks take documents the same way, never from another tenant. Tasks have no rights of their own (no permission
# module): every user of the tenant who may work on tasks adds documents there, as before.
task = '/documents/use?record=tasks/task&recordid=4131'
status, body, _ = admin.post(task, {'op': 'upload'}, [('files[]', 'Aufmaß.txt', b'Aufmass Raum 1', 'text/plain')])
check(status == 200 and '1 hinzugefügt' in text(body), 'An own file of the task: ' + text(body)[:300])
check(Session(4201).post(task, {'op': 'upload'}, [('files[]', 'fremd.txt', b'fremd', 'text/plain')])[0] == 404, 'Another tenant cannot upload to the task')
status, body, _ = Session(4102).post(task, {'op': 'upload'}, [('files[]', 'Notiz.txt', b'Notiz', 'text/plain')])
check(status == 200 and '1 hinzugefügt' in text(body), 'Any user of the tenant adds to a task: ' + text(body)[:200])
check(Session(4201).get('/record?actor=4201&record=tasks/task&id=4131')[1].count('data-record-documents-body') == 0, 'Another tenant sees no documents block of the task')
check([row['filename'] for row in own('tasks/task', 4131)] == ['Aufmaß.txt', 'Notiz.txt'] and own('tasks/task', 4231) == [], 'Only the allowed uploads stored, on their task')
# Taking a document off a task is no deleting of the task (nobody deletes tasks): whoever added it and the administrators
# of the task's tenant may; an own file is withdrawn and stays stored.
status, body, _ = Session(4102).post(task, {'op': 'upload'}, [('files[]', 'Irrtum.txt', b'falsch', 'text/plain'), ('files[]', 'Zweiter Irrtum.txt', b'auch falsch', 'text/plain')])
check(status == 200 and '2 hinzugefügt' in text(body), 'Two more files of the task: ' + text(body)[:200])
task_uses = lambda: {title: int(use) for title, use in php("echo json_encode($db->fetchPairs(\"SELECT d.title, u.id FROM libraryuse u JOIN librarydocument d ON d.clientid = u.clientid AND d.id = u.documentid WHERE u.record = 'tasks/task' AND u.recordid = 4131 ORDER BY u.id\"));").items()}
removing = lambda body: [int(use) for use in re.findall(r'name="op" value="remove"><input type="hidden" name="use" value="([0-9]+)"', body)]
ids = task_uses()
block = '/documents/record?record=tasks/task&recordid=4131'
check(sorted(removing(Session(4102).get(block)[1])) == sorted([ids['Notiz'], ids['Irrtum'], ids['Zweiter Irrtum']]), 'The one who added them may take off exactly their documents')
check(removing(Session(4103).get(block)[1]) == [] and len(removing(admin.get(block)[1])) == 4, 'Another user takes off nothing, the administrator everything')
check(Session(4102).post(task, {'op': 'remove', 'use': str(ids['Aufmaß'])})[0] == 403 and Session(4103).post(task, {'op': 'remove', 'use': str(ids['Irrtum'])})[0] == 403
      and Session(4201).post(task, {'op': 'remove', 'use': str(ids['Irrtum'])})[0] == 404 and task_uses() == ids, 'Taking off a document someone else added is refused, from another tenant not found')
status, body, _ = Session(4102).post(task, {'op': 'remove', 'use': str(ids['Irrtum'])})
check(status == 200 and 'Datei zurückgezogen.' in text(body), 'The one who added it takes it off: ' + text(body)[:200])
status, body, _ = admin.post(task, {'op': 'remove', 'use': str(ids['Zweiter Irrtum'])})
check(status == 200 and 'Datei zurückgezogen.' in text(body) and list(task_uses()) == ['Aufmaß', 'Notiz'], 'The administrator takes off a document another user added')
check(php("echo json_encode($db->fetchCol(\"SELECT v.filename FROM libraryversion v JOIN librarydocument d ON d.clientid = v.clientid AND d.id = v.knowledgeid WHERE d.record = 'tasks/task' AND d.recordid = 4131 AND v.withdrawn IS NOT NULL ORDER BY v.id\"));")
      == ['Irrtum.txt', 'Zweiter Irrtum.txt'] and php("echo json_encode((int)$db->fetchOne(\"SELECT COUNT(*) FROM task WHERE id = 4131 AND deleted = 0\"));") == 1, 'Withdrawn files stay stored, the task stays')
# A completed campaign takes documents afterwards (subsequent documentation) and is corrected the same way; its state,
# completion and every other value stay as they are.
campaign = '/documents/use?record=campaigns/campaign&recordid=4151'
state = lambda: php("echo json_encode($db->fetchRow('SELECT * FROM campaign WHERE id = 4151'));")
before = state()
status, body, _ = Session(4102).post(campaign, {'op': 'upload'}, [('files[]', 'Nachweis.txt', b'Versandnachweis', 'text/plain'), ('files[]', 'Falsch.txt', b'falsch', 'text/plain')])
check(status == 200 and '2 hinzugefügt' in text(body), 'A completed campaign takes documents: ' + text(body)[:200])
ids = {title: int(use) for title, use in php("echo json_encode($db->fetchPairs(\"SELECT d.title, u.id FROM libraryuse u JOIN librarydocument d ON d.clientid = u.clientid AND d.id = u.documentid WHERE u.record = 'campaigns/campaign' AND u.recordid = 4151\"));").items()}
check(Session(4103).post(campaign, {'op': 'remove', 'use': str(ids['Falsch'])})[0] == 403 and Session(4201).post(campaign, {'op': 'remove', 'use': str(ids['Falsch'])})[0] == 404, 'Only who added it or an administrator takes a campaign document off')
status, body, _ = Session(4102).post(campaign, {'op': 'remove', 'use': str(ids['Falsch'])})
check(status == 200 and 'Datei zurückgezogen.' in text(body) and 'Nachweis' in text(body), 'A document added by mistake is taken off the completed campaign: ' + text(body)[:200])
check(state() == before and str(before['completed']) == '1' and str(before['state']) == '105', f'The campaign is unchanged: {before} {state()}')

# --- HTTP: files or a whole folder, checked first and sent in parts ---------------------------------------------------------------
import hashlib
item = '/documents/use?record=items/item&recordid=4121'


def ask(session, url, entries):
    status, body, _ = session.post(url, {'op': 'check', 'files': json.dumps([{'path': p, 'size': len(c), 'sha': hashlib.sha256(c).hexdigest()} for p, c in entries])})
    return status, (json.loads(body) if body.startswith('{') else body)


def part(session, url, entries):
    status, body, _ = session.post(url, [('op', 'import')] + [('paths[]', p) for p, _ in entries], [('files[]', p.split('/')[-1], c, 'text/plain') for p, c in entries])
    return status, (json.loads(body) if body.startswith('{') else body)


folder = [('Pläne/Ansicht A.txt', b'Ansicht A'), ('Pläne/Details/Schnitt.txt', b'Schnitt'), ('Pläne/Kopie von A.txt', b'Ansicht A'), ('Pläne/Thumbs.db', b'x'),
          ('Pläne/skript.exe', b'MZ'), ('Pläne/leer.txt', b'')]
status, answer = ask(admin, item, folder)
check(status == 200 and [f['state'] for f in answer['files']] == ['new', 'new', 'unclear', 'skipped', 'skipped', 'skipped'] and answer['files'][2]['same'] == 0
      and [f['reason'] for f in answer['files'][3:]] == ['system', 'type', 'empty'], f'Folder checked: {answer}')
bad = [('../aussen.txt', b'a'), ('/etc/passwd', b'b'), ('C:/Windows/x.txt', b'c'), ('Pläne/\x01steuer.txt', b'd'), ('a/' * 13 + 'tief.txt', b'e'), ('Pläne/../../x.txt', b'f')]
status, answer = ask(admin, item, bad)
check(status == 200 and all(f['state'] == 'skipped' and f['reason'] == 'path' for f in answer['files']), f'Manipulated paths are refused: {answer}')
status, answer = part(admin, item, bad)
check(status == 200 and all(f['state'] == 'skipped' for f in answer['files']), f'Manipulated paths are not stored: {answer}')
status, answer = part(admin, item, folder[:2])
check(status == 200 and [f['state'] for f in answer['files']] == ['added', 'added'] and answer['halt'] is None, f'A part stored, one result per file: {answer}')
stored = own('items/item', 4121)
check([(r['title'], r['filename']) for r in stored if r['title'].startswith('Pläne')] == [('Pläne / Ansicht A', 'Ansicht A.txt'), ('Pläne / Details / Schnitt', 'Schnitt.txt')], f'Titles keep the folders: {stored}')
contents = php("echo json_encode((int)$db->fetchOne(\"SELECT COUNT(*) FROM librarycontent WHERE clientid = 41 AND sha256 = ?\", [hash('sha256', 'Ansicht A')]));")
check(contents == 1, 'The content is stored once')
status, answer = ask(admin, item, [('Pläne/Ansicht A.txt', b'Ansicht A'), ('Pläne/Details/Schnitt.txt', b'Schnitt 2'), ('Ansicht A.txt', b'Ansicht ohne Ordner')])
check([f['state'] for f in answer['files']] == ['unchanged', 'version', 'new'], f'Unchanged, a version, and the same name in another folder is another file: {answer}')
status, answer = part(admin, item, [('Pläne/Details/Schnitt.txt', b'Schnitt 2'), ('Pläne/Ansicht A.txt', b'Ansicht A')])
check([f['state'] for f in answer['files']] == ['version', 'unchanged'], f'Sent again: a version and nothing changed: {answer}')
check(Session(4201).post(item, {'op': 'check', 'files': '[]'})[0] == 404 and part(Session(4201), item, folder[:1])[0] == 404, 'Another tenant: neither check nor part')
check(ask(Session(4103), contact, folder[:1])[0] == 403 and part(Session(4103), contact, folder[:1])[0] == 403, 'Viewing the record: neither check nor part')
check(admin.post(item, {'op': 'check', 'files': '[]'}, token=False)[0] == 403 and admin.get(item + '&op=check')[0] == 405, 'Token and POST required')
check(part(admin, item, [('a.txt', b'a')] * 11)[0] == 422, 'A part holds at most 10 files')
check(len(own('items/item', 4121)) == 3, 'Refused requests stored nothing: ' + json.dumps(own('items/item', 4121)))

# --- Browser ----------------------------------------------------------------------------------------------------------------------------
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']
DRIVER = r'''<!doctype html><meta charset="utf-8"><title>START</title><style>body{margin:0}iframe{border:0;display:block}</style><iframe id="f" style="width:%dpx;height:100vh" src="%s"></iframe><script>
const STEPS=%s;const f=document.getElementById("f");const out={};let i=0,n=0;
// Chromium runs on virtual time here, which skips timers while no request is open; a request to /wait lasts 100 ms of real time.
const wait=function(){fetch("/wait").then(run,run)};
const run=function(){const d=f.contentDocument,w=f.contentWindow;if(!d||!w.jQuery){return setTimeout(run,100)}w.confirm=function(){return true};
 if(i>=STEPS.length){document.title="DONE "+(d.documentElement.scrollWidth>f.clientWidth+1?"OVERFLOW ":"FIT ")+JSON.stringify(out);return}
 const s=STEPS[i];const el=s[1]&&s[0]!=="eval"?d.querySelector(s[1]):null;
 if(s[0]!=="eval"&&!el){if(++n<150)return wait();document.title="MISSING "+i+" "+s[1];return}
 if(s[0]==="click")el.click();
 if(s[0]==="set"){el.value=s[2];el.dispatchEvent(new Event("change",{bubbles:true}))}
 if(s[0]==="files"){const dt=new DataTransfer();for(const x of s[2]){const file=new File([Uint8Array.from(atob(x[1]),c=>c.charCodeAt(0))],x[0],{type:x[2]});if(x[3])Object.defineProperty(file,"webkitRelativePath",{value:x[3]});dt.items.add(file)}el.files=dt.files;el.dispatchEvent(new Event("change",{bubbles:true}))}
 if(s[0]==="eval"){const v=(new w.Function("d","return "+s[1]))(d);if(s[3]&&!v){if(++n<150)return wait();document.title="UNTIL "+i+" "+s[1];return}out[s[2]]=v}
 if(s[0]==="wait"&&s[2]){out[s[2]]=el.textContent.trim()}
 i++;n=0;setTimeout(run,s[0]==="click"||s[0]==="files"||s[0]==="set"?400:50)};
f.onload=function(){setTimeout(run,200)};</script>'''


def drive(name, path, width, steps, shot=False):
    """Runs the steps in a page and returns what they read. The screenshot is a run of its own: with shot='before' it runs
    first (it shows a first upload; the checked run then repeats it), else after the checked run."""
    page = f'drive-{name}-{width}'
    (work/f'{page}.html').write_text(DRIVER % (width, path, json.dumps(steps)))
    profile = '--user-data-dir='+str(work/f'chromium-{name}-{width}')

    def screenshot():
        target = shots/f'{name}-{width}.png'
        subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=30000', f'--window-size={width},{900 if width > 500 else 1300}', '--screenshot='+str(target), profile + '-shot', f'{address}/{page}.html'], capture_output=True, timeout=120)
        check(target.exists() and target.stat().st_size > 5000, f'Screenshot {target.name}')
    if shot == 'before':
        screenshot()
    dom = subprocess.run(chromium + ['--virtual-time-budget=30000', '--dump-dom', profile, f'{address}/{page}.html'], capture_output=True, text=True, timeout=120).stdout
    title = html.unescape((re.search(r'<title>(.*?)</title>', dom, re.S) or [None, 'no title'])[1])
    check(title.startswith('DONE FIT'), f'{name} {width}: {title[:400]}')
    if shot is True:
        screenshot()
    return json.loads(title.split(' ', 2)[2])


def b64(data):
    return base64.b64encode(data).decode()


notice = '[data-record-documents] [data-record-documents-notice]'
rows = 'd.querySelectorAll("[data-record-documents] [data-record-documents-use]").length'
# Several files chosen in the block's own file input are checked, uploaded in one go and listed with a result each;
# withdrawing one posts its form (the data is taken before the buttons are disabled).
# Checked and, where something was to send, sent: neither the check nor a part is on its way.
idle = '(s => s.length > 0 && !s.endsWith("…"))(d.querySelector("[data-import-summary]").textContent) && !d.querySelector("[data-import-state]").textContent.endsWith("…") && !d.querySelector("[data-import-halt]:not([hidden])")'
result = drive('upload', '/record?actor=4101&record=items/item&id=4121', 1280, [
    ['files', '.dw-record-documents__upload input[name="files[]"]', [['Zeichnung 1.txt', b64(b'Zeichnung 1'), 'text/plain'], ['Zeichnung 2.txt', b64(b'Zeichnung 2'), 'text/plain']]],
    ['eval', idle, 'idle', True], ['eval', 'd.querySelector("[data-import-summary]").textContent', 'summary'], ['eval', rows + ' === 4', 'listed', True],
    ['click', '[data-record-documents-use]:last-child form[data-record-documents-form] button'], ['wait', notice, 'notice'], ['eval', rows, 'rows']])
check(result['summary'] == '2 gespeichert' and result['notice'] == 'Datei zurückgezogen.' and result['rows'] == 3, f'Uploaded and withdrawn in the browser: {result}')
check([row['filename'] for row in own('items/item', 4121) if row['filename'].startswith('Zeichnung')] == ['Zeichnung 1.txt', 'Zeichnung 2.txt'], 'Stored as own files of the item: ' + json.dumps(own('items/item', 4121)))

# A whole folder chosen in the block: checked, sent at once with progress and a result per file; the list shows it.
tree = [['Angebot/Preise.txt', b64(b'Preise 1'), 'text/plain', 'Angebot/Preise.txt'], ['Angebot/Anlagen/Plan.txt', b64(b'Plan 1'), 'text/plain', 'Angebot/Anlagen/Plan.txt'],
        ['Angebot/Anlagen/Plan Kopie.txt', b64(b'Plan 1'), 'text/plain', 'Angebot/Anlagen/Plan Kopie.txt'], ['Angebot/.DS_Store', b64(b'x'), 'application/octet-stream', 'Angebot/.DS_Store']]
folder_steps = [['eval', '!d.querySelector("[data-documents-folder-pick]").hidden', 'button', True], ['files', '[data-record-documents] input[webkitdirectory]', tree], ['eval', idle, 'idle', True],
                ['eval', 'd.querySelector("[data-import-summary]").textContent', 'summary'], ['eval', 'd.querySelector("[data-import-state]").textContent', 'state'],
                ['eval', 'Array.from(d.querySelectorAll("[data-record-documents-use] td:first-child a")).map(a => a.textContent).join("|")', 'titles'],
                ['eval', 'Array.from(d.querySelectorAll("[data-import-list] li")).map(li => li.textContent).join("|")', 'each'], ['eval', 'd.querySelector("[data-documents-folder-pick]").textContent.trim()', 'label']]
result = drive('folder-item', '/record?actor=4101&record=items/item&id=4121', 1280, folder_steps)
check(result['button'] and result['label'] == 'Ordner hochladen' and result['summary'] == '2 gespeichert · 1 inhaltsgleich, einmal gespeichert · 1 übersprungen'
      and result['state'].startswith('Fertig') and result['each'].count('|') == 3 and 'Systemdatei' in result['each'], f'A folder taken at once, every file with its result: {result}')
check('Angebot / Preise' in result['titles'] and 'Angebot / Anlagen / Plan' in result['titles'], f'The list shows the files with their folders: {result}')
for locale in ['de_DE', 'en_US']:
    for width in [1280, 390]:
        # The screenshot run takes the folder first; the checked run chooses it again: nothing is sent twice.
        result = drive(f'folder-{locale[:2]}', f'/record?actor=4101&locale={locale}&record=contacts/contact&id=4111', width, folder_steps, shot='before')
        check(result['label'] in ('Ordner hochladen', 'Upload folder') and result['summary'] in ('Unverändert: 2 · Unklar: 1 · Übersprungen: 1', 'Unchanged: 2 · Unclear: 1 · Skipped: 1') and result['state'] == '', f'Folder again {locale} {width}: {result}')
check(sorted(r['title'] for r in own('contacts/contact', 4111) if r['title'].startswith('Angebot /')) == ['Angebot / Anlagen / Plan', 'Angebot / Preise'], 'Stored once each, the copy and the system file not')
# Several files with the plain button use the same check and results.
result = drive('files-import', '/record?actor=4101&record=items/item&id=4121', 1280, [
    ['files', '.dw-record-documents__upload input[name="files[]"]', [['Zeichnung 3.txt', b64(b'Zeichnung 3'), 'text/plain'], ['Zeichnung 1.txt', b64(b'Zeichnung 1 neu'), 'text/plain']]],
    ['eval', 'd.querySelector("[data-import-state]").textContent.length > 0 && !d.querySelector("[data-import-halt]:not([hidden])")', 'idle', True],
    ['eval', 'd.querySelector("[data-import-summary]").textContent', 'summary'], ['eval', rows, 'rows']])
check(result['summary'] == '2 gespeichert' and result['rows'] == 6, f'Files uploaded with results: {result}')

# The files tab shows the documents also where the older files folder cannot be written; the frame of the older files
# only where it can, and (but at items: images, technical sources) only where the folder holds a file the manager lists.
tab = [['eval', 'd.querySelectorAll("[data-record-documents] [data-record-documents-body]").length', 'block', True], ['eval', 'd.querySelectorAll("#tabFiles iframe").length', 'frames']]
contact_folder = work/'files/contacts/4/1/41/4/1/4111'
contact_folder.mkdir(parents=True, exist_ok=True)
(contact_folder/'.DS_Store').write_bytes(b'x')
for contact_file in [None, 'Altakte.txt']:
    if contact_file:
        (contact_folder/contact_file).write_bytes(b'Synthetische Altakte')
    for record, recordid in [('items/item', 4121), ('contacts/contact', 4111)]:
        for writable in ['1', '0']:
            result = drive(f'tab-{record.split("/")[0]}-{writable}-{int(bool(contact_file))}', f'/record?actor=4101&record={record}&id={recordid}&writable={writable}', 1280, tab)
            shown = writable == '1' and (record == 'items/item' or contact_file is not None)
            check(result['block'] == 1 and result['frames'] == int(shown), f'{record} writable={writable} file={contact_file}: {result}')
# The task masks show the same block: a folder taken into a task, German and English, desktop and phone.
result = drive('task-folder', '/record?actor=4101&record=tasks/task&id=4131', 1280, folder_steps)
check(result['summary'] == '2 gespeichert · 1 inhaltsgleich, einmal gespeichert · 1 übersprungen' and 'Angebot / Anlagen / Plan' in result['titles'], f'Folder into a task: {result}')
for locale in ['de_DE', 'en_US']:
    for width in [1280, 390]:
        result = drive(f'task-{locale[:2]}', f'/record?actor=4101&locale={locale}&record=tasks/task&id=4131', width, [
            ['eval', rows, 'rows', True], ['eval', '!d.querySelector("[data-documents-folder-pick]").hidden', 'folder']], shot=True)
        check(result['rows'] == 4 and result['folder'], f'Task block {locale} {width}: {result}')
# A process (edit and view share its Files helper): the documents first, the older files of its contact below; without
# a contact no frame (the tenant's general uploads are no record's folder).
result = drive('tab-processes', '/record?actor=4101&record=processes/process&id=4141', 1280, tab)
check(result['block'] == 1 and result['frames'] == 0, f'Process files tab without contact: {result}')
result = drive('tab-processes-contact', '/record?actor=4101&record=processes/process&id=4141&contact=4111', 1280, tab + [
    ['eval', '!!(d.querySelector("[data-record-documents]").compareDocumentPosition(d.querySelector("#tabFiles iframe")) & Node.DOCUMENT_POSITION_FOLLOWING)', 'below']])
check(result['block'] == 1 and result['frames'] == 1 and result['below'], f'Process files tab with the older files of its contact: {result}')
# German and English, desktop and phone: the block with its own files and the buttons.
for locale in ['de_DE', 'en_US']:
    for width in [1280, 390]:
        result = drive(f'block-{locale[:2]}', f'/record?actor=4101&locale={locale}&record=contacts/contact&id=4111', width, [
            ['eval', rows, 'rows', True], ['eval', 'd.querySelector("[data-record-documents-open]").textContent.trim()', 'pick'],
            ['eval', 'd.querySelector("[data-record-documents] .dw-record-documents__upload label").offsetWidth', 'upload']], shot=True)
        check(result['rows'] == 4 and result['pick'] in ('Aus Unterlagen hinzufügen', 'Add from documents') and result['upload'] > 0, f'Block {locale} {width}: {result}')

# The issued documents of a contact are not part of its page: they load with the files tab, a page of 25 at a time, newest
# first, with the rights of the documents (no sales rights: none; another tenant: not found).
status, body, _ = Session(4101).open('/record?actor=4101&record=contacts/contact&id=4111')
check(status == 200 and 'data-contact-document-files' in body and '70061' not in body, 'The contact page holds no issued document, only the place they load into')
listing = '/contacts/contact/documentfiles/id/4111'
issued = lambda body: re.findall(r'>(700[0-9]{2})</a>', body)
status, body, _ = admin.get(listing)
check(status == 200 and issued(body) == [str(70061 - i) for i in range(25)] and 'Seite 1 von 3' in text(body), f'First page, newest first: {status} {issued(body)}')
status, body, _ = admin.get(listing + '?page=3')
check(issued(body) == [str(70011 - i) for i in range(11)] and 'Seite 3 von 3' in text(body), f'Last page without the deleted, the other tenant\'s and the draft: {issued(body)}')
check(issued(admin.get(listing + '?page=99')[1]) == issued(body) and issued(admin.get(listing + '?page=x')[1])[0] == '70061', 'Pages out of range or not a number')
status, body, _ = Session(4103).get(listing)
check(status == 200 and issued(body) == [], f'Without sales rights no issued document: {status} {body[:200]}')
status, body, _ = Session(4201).get('/contacts/contact/documentfiles/id/4111')
check(issued(body) == [] and 'not_found' in body, f'Another tenant: not found: {status} {body[:200]}')
first = 'd.querySelector(".dw-contact-document-files tbody tr td:nth-child(2) a")'
for locale in ['de_DE', 'en_US']:
    for width in [1280, 390]:
        result = drive(f'issued-{locale[:2]}', f'/record?actor=4101&locale={locale}&record=contacts/contact&id=4111', width, [
            ['eval', 'd.querySelectorAll(".dw-contact-document-files tbody tr").length', 'rows', True], ['eval', first + '.textContent', 'newest'],
            ['click', '[data-contact-document-page="2"]'], ['eval', first + '.textContent === "70036"', 'second', True],
            ['eval', 'd.querySelector(".dw-contact-document-files .dw-history-pages span").textContent', 'page'],
            ['eval', '(d.querySelector(".dw-contact-document-files").scrollIntoView(), true)', 'shown']], shot=True)
        check(result['rows'] == 25 and result['newest'] == '70061' and result['page'] in ('Seite 2 von 3', 'Page 2 of 3'), f'Issued documents {locale} {width}: {result}')

print(f'PASS: {checks} record documents HTTP, rights and browser checks; screenshots in {shots}')
