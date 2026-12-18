"""The documents ("Unterlagen") over loopback HTTP with the real ACL and CSRF plugins, then headless Chromium in German and
English at 1280/390 px with screenshots. The administrator creates a folder, uploads into it (one file twice, one Word
file left out), decides once for the folder who sees it and what may be used, and files a document into a stricter
folder and back, which asks first. A staff member sees nothing before, then finds, opens, reads and downloads it; the
file is shown sandboxed. Refused: users without email, changes by staff, GET of changes, no token, another tenant,
names of hidden documents. Synthetic data only; nothing reaches a network."""
from pathlib import Path
import html
import http.cookiejar
import json
import os
import re
import secrets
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
    result = subprocess.run(['php'], input='<?php require ' + json.dumps(str(root/'tests/mail/bootstrap.php')) + '; require ' + json.dumps(str(root/'tests/mail/documents.php'))
                            + '; $db = Mail_Model_Database::adapter(); ' + code, capture_output=True, text=True, env=dict(os.environ, DEWAWI_MAIL_TEST=str(work)), timeout=60)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)
    return json.loads(result.stdout or 'null')


# A tenant of its own (21), so documents of earlier tests of the suite do not count: 5904 administrates it, 5901 may read
# documents (permission default/documents view) without any mailbox, 5906 manages them (edit) without being an
# administrator, 5905 works in its mailbox "Technik" without that permission, 5902 is a user of it without either;
# 5903 administrates tenant 2.
php(r'''
$now = gmdate('Y-m-d H:i:s');
foreach ([1 => 0, 2 => 1, 21 => 0] as $client => $parent) $db->query('INSERT IGNORE INTO client (id, parentid, company, activated) VALUES (?, ?, ?, 1)', [$client, $parent, 'Tenant ' . $client]);
foreach ([5904 => [21, 1], 5901 => [21, 0], 5902 => [21, 0], 5903 => [2, 1], 5905 => [21, 0], 5906 => [21, 0]] as $user => [$client, $admin]) $db->insert('user', ['id' => $user, 'name' => 'Person ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => 0]);
$db->insert('mailbox', ['clientid' => 21, 'name' => 'Technik', 'address' => 'technik@documents-flow.test', 'type' => 'shared', 'aimode' => 'off', 'created' => $now, 'sendmode' => 'own',
	'sendaddress' => 'technik@documents-flow.test', 'sendername' => 'Technik', 'smtphost' => 'mail.test', 'smtpport' => 465, 'smtpsecure' => 'ssl', 'smtpauth' => 1, 'smtpuser' => 'technik@documents-flow.test']);
$db->insert('mailboxuser', ['clientid' => 21, 'mailboxid' => (int)$db->lastInsertId(), 'userid' => 5905, 'canwork' => 1, 'cansend' => 1, 'created' => $now]);
foreach ([5901 => ['view'], 5906 => ['view', 'edit'], 5905 => []] as $user => $granted) $db->insert('permission', ['userid' => $user, 'clientid' => 21, 'default' => json_encode($granted ? ['documents' => $granted] : ['index' => ['view']]), 'created' => $now]);
echo 'null';''')
SHEET = php(r'''echo json_encode(base64_encode(TestDocuments::pdf(["DATENBLATT KW-70\nKältewerk KW-70 · Artikel DEMO-70-K\nKältemittel R290, Leistung 7 kW", "Seite 2\nMontagesatz M-71 gehört dazu."]))); ''')


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Session:
    def __init__(self, actor, tenant=21, locale='de_DE'):
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        status, body, _ = self.get(f'/documents?actor={actor}&tenant={tenant}&locale={locale}')
        token = re.search(r'name="dewawi-csrf-token" content="([^"]+)"', body)
        self.token = token.group(1) if token else ''

    def open(self, path, data=None, headers=None, method=None):
        request = urllib.request.Request(address + path, data=data, headers=headers or {}, method=method or ('POST' if data is not None else 'GET'))
        try:
            response = self.opener.open(request, timeout=60)
        except urllib.error.HTTPError as error:
            response = error
        return response.status, response.read().decode(errors='replace'), response.headers

    def get(self, path):
        return self.open(path)

    def post(self, path, fields, token=True):
        if token:
            fields = dict(fields, _csrf=self.token)
        return self.open(path, urllib.parse.urlencode(fields, doseq=True).encode(), {'Content-Type': 'application/x-www-form-urlencoded'})

    def upload(self, path, fields, files):
        boundary = 'flow' + secrets.token_hex(8)
        body = b''
        for name, value in list(fields.items()) + [('_csrf', self.token)]:
            body += f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode()
        for filename, kind, content in files:
            body += f'--{boundary}\r\nContent-Disposition: form-data; name="files[]"; filename="{filename}"\r\nContent-Type: {kind}\r\n\r\n'.encode() + content + b'\r\n'
        body += f'--{boundary}--\r\n'.encode()
        return self.open(path, body, {'Content-Type': f'multipart/form-data; boundary={boundary}'})


text = lambda body: html.unescape(re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', body)))
location = lambda answer: answer[2].get('Location') or ''
one = lambda sql: php(f"echo json_encode($db->fetchOne({json.dumps(sql, ensure_ascii=False)}));")
admin, staff, outsider, foreign, member, keeper = Session(5904), Session(5901), Session(5902), Session(5903, tenant=2), Session(5905), Session(5906)
menu = lambda body: bool(re.search(r'class="dw-nav-link[^"]*" href="/documents"', body))

# --- Access: a permission of its own, without mailbox or AI ------------------------------------------------------------------
check(outsider.get('/documents')[0] == 403 and outsider.get(f'/documents/file?id=1')[0] == 403 and not menu(outsider.get('/documents')[1]), 'Without the permission: no documents and no menu entry')
status, body, _ = member.get('/documents')
check(status == 403 and 'Das Recht vergibt ein Administrator' in text(body) and not menu(member.get('/mail/index')[1]), 'A mailbox alone gives no documents page and no menu entry')
check(menu(staff.get('/documents')[1]) and not re.search(r'class="dw-nav-link[^"]*" href="/mail', staff.get('/documents')[1]), 'Reading without a mailbox: the menu shows Documents, not Email')

status, body, _ = admin.get('/documents')
check(status == 200 and 'Noch keine Unterlagen. Legen Sie einen Ordner an' in text(body) and 'data-documents-folder-manage' in body, 'Empty: what to do first')
check(staff.get('/documents')[0] == 200 and 'Für Sie sind noch keine Unterlagen freigegeben.' in text(staff.get('/documents')[1]) and 'data-documents-folder-manage' not in staff.get('/documents')[1],
      'Staff: empty, no management')

# --- Folder and upload ---------------------------------------------------------------------------------------------------------
status, _, headers = admin.get('/documents/folder?op=create&name=X')
check(status == 405 and headers.get('Allow') == 'POST' and admin.post('/documents/folder', {'op': 'create', 'name': 'X'}, token=False)[0] == 403
      and staff.post('/documents/folder', {'op': 'create', 'name': 'X'})[0] == 403 and one('SELECT COUNT(*) FROM mailknowledgefolder WHERE clientid = 21 AND name = \'X\'') == '0', 'Changes: GET, no token and staff refused')
answer = admin.post('/documents/folder', {'op': 'create', 'name': 'Datenblätter'})
SHEETS = int(one("SELECT id FROM mailknowledgefolder WHERE clientid = 21 AND name = 'Datenblätter'"))
check(answer[0] == 302 and f'folder={SHEETS}' in location(answer) and 'notice=folder_created' in location(answer), 'Folder created; back in it')
answer = admin.post('/documents/folder', {'op': 'create', 'name': 'Intern', 'parent': SHEETS})
INTERNAL = int(one("SELECT id FROM mailknowledgefolder WHERE clientid = 21 AND name = 'Intern'"))
check(answer[0] == 302 and 'Diesen Namen gibt es an dieser Stelle schon.' in text(admin.get(location(admin.post('/documents/folder', {'op': 'create', 'name': 'intern', 'parent': SHEETS})).replace(address, ''))[1]),
      'A second "Intern" next to it is refused with a reason')
body = admin.get(f'/documents?folder={SHEETS}')[1]
check('data-documents-new-readers="managers"' in body and 'Sehen dürfen neue Dateien hier: nur Verwalter.' in text(body), 'Before the upload: who will see new files')
import base64
sheet = base64.b64decode(SHEET)
answer = admin.upload('/documents/upload', {'folder': SHEETS}, [('Datenblatt KW-70.pdf', 'application/pdf', sheet), ('Angebot.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', b'PK\x03\x04docx'),
                                                                     ('Servicehinweis KW-70.txt', 'text/plain', 'Servicehinweis KW-70\nFilter alle 6 Monate tauschen.'.encode())])
body = admin.get(location(answer).replace(address, ''))[1]
check(answer[0] == 302 and 'Hochgeladen. Neu: 2. Nicht übernommen (Format nicht erkannt, beschädigt oder mit Makros): 1.' in text(body) and 'Datenblatt KW-70' in body and body.count('data-documents-document=') == 2, 'Uploaded into the folder; the Word file named')
DOC = int(one("SELECT knowledgeid FROM mailknowledgefile WHERE clientid = 21 AND filename = 'Datenblatt KW-70.pdf'"))
FILE = int(one("SELECT id FROM mailknowledgefile WHERE clientid = 21 AND filename = 'Datenblatt KW-70.pdf'"))
check(one(f'SELECT doctype FROM mailknowledge WHERE id = {DOC}') == 'datasheet', 'The kind prefilled from the name')
answer = admin.upload('/documents/upload', {'folder': SHEETS}, [('Kopie.pdf', 'application/pdf', sheet)])
check('Schon vorhanden: 1.' in text(admin.get(location(answer).replace(address, ''))[1]) and one('SELECT COUNT(*) FROM mailknowledgefile WHERE clientid = 21 AND sha256 = (SELECT sha256 FROM mailknowledgefile WHERE id = %d)' % FILE) == '1',
      'The same file again: not stored twice')

# --- Before the folder decides: staff see nothing, not even names ------------------------------------------------------------------
for path in ['/documents', f'/documents?folder={SHEETS}', '/documents?folder=0', '/documents?q=KW-70']:
    status, body, _ = staff.get(path)
    check('Datenblatt' not in body and 'Servicehinweis' not in body and 'Datenblätter' not in body and 'data-documents-document' not in body and 'data-documents-hit=' not in body and 'dw-mail-count' not in body,
          f'Staff see no name or count: {path} {status}')
check(staff.get(f'/documents/view/id/{DOC}')[0] == 404 and staff.get(f'/documents/file?id={FILE}')[0] == 404 and foreign.get(f'/documents/view/id/{DOC}')[0] == 404
      and foreign.get(f'/documents/file?id={FILE}')[0] == 404, 'Hidden: not found for staff and another tenant')

# --- Decide once for the folder ----------------------------------------------------------------------------------------------------
body = admin.get(f'/documents?folder={SHEETS}')[1]
check('Betrifft 2 Dateien und 1 Unterordner sowie alle neuen Dateien hier.' in text(body) and 'Für 2 Dateien übernehmen' in text(body), 'The folder says what its decisions reach')
answer = admin.post('/documents/folder', {'op': 'rules', 'id': SHEETS, 'readers': 'staff', 'answers': '1', 'external': '', 'send': '1'})
check(answer[0] == 302 and 'notice=rules_saved' in location(answer) and 'Freigaben gespeichert (2 Dateien).' in text(admin.get(location(answer).replace(address, ''))[1]), 'Decided for the folder')
admin.post('/documents/folder', {'op': 'rules', 'id': INTERNAL, 'readers': 'managers', 'answers': '', 'external': '', 'send': ''})
status, body, _ = staff.get(f'/documents?folder={SHEETS}')
row = (re.search(r'<tr data-documents-document="%d".*?</tr>' % DOC, body, re.S) or [''])[0]
check(status == 200 and 'Datenblatt KW-70' in row and 'data-documents-use="answers" data-allowed="1"' in row and 'data-documents-use="external" data-allowed="0"' in row and 'data-documents-use="send" data-allowed="1"' in row
      and 'data-documents-pick' not in body and 'Intern' not in text(body), 'Staff: the files with what holds for each, no selection, no hidden subfolder')
status, body, _ = staff.get('/documents?q=M-71')
check(status == 200 and f'/documents/view/id/{DOC}?file={FILE}#page-2' in body and 'Seite 2' in text(body), 'Found by a word on page 2, linked to the page')
status, body, _ = staff.get(f'/documents/view/id/{DOC}?folder={SHEETS}')
check(status == 200 and 'id="page-2"' in body and 'Montagesatz M-71' in body and 'Zurück zum Ordner' in text(body) and 'data-documents-own' not in body and 'Zurückziehen' not in text(body), 'The document: its text page by page, nothing to change')
status, body, headers = staff.get(f'/documents/file?id={FILE}')
check(status == 200 and 'attachment' in (headers.get('Content-Disposition') or '') and headers.get('Cache-Control') == 'private, no-store', 'Download')
status, body, headers = staff.get(f'/documents/file?id={FILE}&inline=1')
check(status == 200 and headers.get('Content-Type') == 'application/pdf' and (headers.get('Content-Disposition') or '').startswith('inline') and 'sandbox' in (headers.get('Content-Security-Policy') or '')
      and headers.get('X-Content-Type-Options') == 'nosniff', 'Shown in the browser: sandboxed, not sniffed')
check(staff.post('/documents/place', {'ids[]': [DOC], 'folder': INTERNAL})[0] == 403 and staff.post('/documents/rules', {'ids[]': [DOC], 'readers': 'managers'})[0] == 403
      and staff.post('/documents/withdraw', {'id': FILE, 'revision': 1, 'confirm': '1'})[0] == 403, 'Staff change nothing')

# --- Filing: stricter at once, wider only after confirmation ----------------------------------------------------------------------
answer = admin.post('/documents/place', {'ids[]': [DOC], 'folder': INTERNAL, 'mode': 'move', 'from': SHEETS, 'back': f'/documents?folder={SHEETS}'})
check(answer[0] == 302 and 'notice=moved' in location(answer) and staff.get(f'/documents/view/id/{DOC}')[0] == 404, 'Moved into "Intern": hidden from staff at once')
status, body, _ = admin.post('/documents/place', {'ids[]': [DOC], 'folder': SHEETS, 'mode': 'move', 'from': INTERNAL, 'back': f'/documents?folder={INTERNAL}'})
check(status == 200 and '1 Unterlagen werden für alle mit Leserecht sichtbar' in text(body) and 'name="confirm" value="1"' in body and 'Abbrechen' in text(body)
      and staff.get(f'/documents/view/id/{DOC}')[0] == 404, 'Back into "Datenblätter" widens: asked first, nothing changed yet')
confirm = dict(re.findall(r'<input type="hidden" name="([^"\[]+)" value="([^"]*)"', body))
confirm['ids[]'] = re.findall(r'name="ids\[\]" value="(\d+)"', body)
answer = admin.post('/documents/place', confirm)
check(answer[0] == 302 and staff.get(f'/documents/view/id/{DOC}')[0] == 200, 'Confirmed: staff see it again')

# --- Withdraw a version from the document page -----------------------------------------------------------------------------------
body = admin.get(f'/documents/view/id/{DOC}')[1]
form = dict(re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', (re.search(r'<form[^>]*data-documents-withdraw.*?</form>', body, re.S) or [''])[0]))
check(form.get('id') == str(FILE) and admin.post('/documents/withdraw', form)[0] == 302 and one(f'SELECT withdrawn FROM mailknowledgefile WHERE id = {FILE}') is None, 'Without the confirmation nothing is withdrawn')
check('Bitte das Zurückziehen bestätigen.' in text(admin.get(f'/documents/view/id/{DOC}?notice=error&error=DOCSTORE_CONFIRM')[1]), 'and the page says why')

# --- Browser: German and English, desktop and phone -----------------------------------------------------------------------------
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']


def framed(name, path, width, element, click=''):
    """A screenshot with the element scrolled into view (after an optional click on a selector), checked for overflow."""
    frame = work/'browser.html'
    frame.write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{border:0;display:block}</style><iframe id="f" style="width:%dpx;height:100vh" src="%s"></iframe>'
                     '<script>document.getElementById("f").onload=function(){const f=this;setTimeout(function(){const d=f.contentDocument;const o=d.querySelector(%s);if(!o){document.title="MISSING";return}'
                     'const c=%s?d.querySelector(%s):null;if(c)c.click();o.scrollIntoView();const bar=d.querySelector("[data-documents-bulk]");'
                     'document.title=(d.documentElement.scrollWidth>f.clientWidth+1?"OVERFLOW":"FIT")+(bar?(bar.hidden?" BAR-HIDDEN":" BAR-SHOWN"):"")},300)}</script>'
                     % (width, path, json.dumps(element), json.dumps(bool(click)), json.dumps(click or 'x')))
    target = shots/f'{name}-{width}.png'
    profile = '--user-data-dir='+str(work/f'chromium-documents-{width}')
    subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{1000 if width > 500 else 1400}', '--screenshot='+str(target), profile, address+'/'+frame.name],
                   capture_output=True, timeout=60)
    dom = subprocess.run(chromium + ['--virtual-time-budget=8000', '--dump-dom', profile, address+'/'+frame.name], capture_output=True, text=True, timeout=60).stdout
    title = (re.search(r'<title>(.*?)</title>', dom) or [None, 'no title'])[1]
    check(target.stat().st_size > 5000 and title.startswith('FIT'), f'{name} {width}: {title}')
    return title


for locale in ['de_DE', 'en_US']:
    lang = locale[:2]
    for width in [1280, 390]:
        title = framed(f'documents-folder-{lang}', f'/documents?folder={SHEETS}&actor=5904&tenant=21&locale={locale}', width, '.dw-documents__table')
        check('BAR-HIDDEN' in title, f'No selection, no bar: {title}')
        title = framed(f'documents-chosen-{lang}', f'/documents?folder={SHEETS}&actor=5904&tenant=21&locale={locale}', width, '[data-documents-bulk]', '[data-documents-pick]')
        check('BAR-SHOWN' in title, f'One chosen: the bar shows: {title}')
        framed(f'documents-rules-{lang}', f'/documents?folder={SHEETS}&actor=5904&tenant=21&locale={locale}', width, '[data-documents-rules]', '[data-documents-rules] > summary')
        framed(f'documents-staff-{lang}', f'/documents?folder={SHEETS}&actor=5901&tenant=21&locale={locale}', width, '.dw-documents__table')
        framed(f'documents-document-{lang}', f'/documents/view/id/{DOC}?actor=5904&tenant=21&locale={locale}', width, '.dw-documents__shown')
        framed(f'documents-search-{lang}', f'/documents?q=M-71&actor=5901&tenant=21&locale={locale}', width, '.dw-documents__hits')
english = Session(5901, locale='en_US')
check('Customer answer' in text(english.get(f'/documents?folder={SHEETS}')[1]) and 'Download' in text(english.get(f'/documents/view/id/{DOC}')[1]), 'English texts')
check(menu(admin.get('/documents')[1]) and keeper.post('/documents/folder', {'op': 'create', 'name': 'Verwaltet'})[0] == 302 and one("SELECT COUNT(*) FROM mailknowledgefolder WHERE clientid = 21 AND name = 'Verwaltet'") == '1'
      and 'data-documents-folder-manage' in keeper.get('/documents')[1], 'Managing by permission, without being an administrator')
print(f'PASS: {checks} documents HTTP, CSRF, rights and browser checks; screenshots in {shots}')
