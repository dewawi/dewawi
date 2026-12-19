"""The documents of a record (a contact) over loopback HTTP with the real ACL and CSRF plugins, then headless Chromium in
German and English at 1280/390 px with screenshots. Someone without documents rights uploads files that belong to the
contact only (one twice as a new version, one type refused); the administrator adds documents of the library through the
picker (search, folder, several at once); staff see only what they read, cannot remove and do not get hidden files;
removing a library document leaves it in the library, withdrawing an own file keeps it stored. Refused: GET of changes,
no token, another tenant. Synthetic data only; nothing reaches a network."""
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
    result = subprocess.run(['php'], input='<?php require ' + json.dumps(str(root/'tests/mail/bootstrap.php')) + '; $db = Mail_Model_Database::adapter(); ' + code,
                            capture_output=True, text=True, env=dict(os.environ, DEWAWI_MAIL_TEST=str(work)), timeout=60)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)
    return json.loads(result.stdout or 'null')


# Tenant 85 of its own with the contact 8911 and tenant 86 with the contact 8912. 8901 administrates 85 and manages the
# documents; 8902 reads documents (staff) and may view and add contacts; 8903 has no documents rights but all contact
# rights; 8904 works in tenant 86. The library of 85: "Freigegeben" (staff read it) with a data sheet, a manual and a flyer, and a
# calculation for managers only.
LIBRARY = php(r'''
$now = gmdate('Y-m-d H:i:s');
foreach ([85 => 0, 86 => 0] as $client => $parent) $db->query('INSERT IGNORE INTO client (id, parentid, company, activated) VALUES (?, ?, ?, 1)', [$client, $parent, 'Flow ' . $client]);
$all = ['view', 'add', 'edit', 'delete'];
foreach ([8901 => [85, 1, $all, ['documents' => ['view', 'edit']]], 8902 => [85, 0, ['view', 'add'], ['documents' => ['view']]], 8903 => [85, 0, $all, null], 8904 => [86, 0, $all, null]] as $id => [$client, $admin, $contacts, $default]) {
	$db->insert('user', ['id' => $id, 'name' => 'Flow ' . $id, 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => 0]);
	$db->insert('permission', ['userid' => $id, 'clientid' => $client, 'deleted' => 0, 'contacts' => json_encode(['contact' => $contacts]), 'default' => $default ? json_encode($default) : null]);
}
$required = [];
foreach ($db->fetchAll("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contact' AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'") as $column) {
	$required[$column['COLUMN_NAME']] = str_contains($column['DATA_TYPE'], 'int') || in_array($column['DATA_TYPE'], ['decimal', 'float', 'double'], true) ? 0 : (in_array($column['DATA_TYPE'], ['date', 'datetime', 'timestamp'], true) ? '2026-01-01' : '');
}
foreach ([8911 => 85, 8912 => 86] as $id => $client) $db->insert('contact', ['id' => $id, 'contactid' => $id, 'catid' => 0, 'name1' => 'Flow Kunde ' . $id, 'clientid' => $client, 'deleted' => 0] + $required);
mailActor(8901, 85, 1);
$documents = new Application_Service_Documents($db, 85, 8901);
$folder = $documents->createFolder(null, 'Freigegeben');
$documents->folderRules($folder, ['readers' => 'staff', 'answers' => '', 'external' => '', 'send' => '1']);
$text = static fn(string $title) => "$title\nSynthetische Testunterlage, keine echten Daten.";
echo json_encode(['folder' => $folder, 'sheet' => $documents->add('Datenblatt Kältewerk KW-90.txt', 'text/plain', $text('Datenblatt Kältewerk KW-90'), 'text', $folder)['knowledge'],
	'manual' => $documents->add('Montageanleitung KW-90.txt', 'text/plain', $text('Montageanleitung KW-90'), 'text', $folder)['knowledge'],
	'closed' => $documents->add('Kalkulation KW-90.txt', 'text/plain', $text('Kalkulation KW-90 intern'), 'text', null)['knowledge'],
	'flyer' => $documents->add('Prospekt KW-90.txt', 'text/plain', $text('Prospekt KW-90'), 'text', $folder)['knowledge']]);
''')


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Session:
    def __init__(self, actor, tenant=85, locale='de_DE'):
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        status, body, _ = self.get(f'/recordhost/contacts/contact/8911?actor={actor}&tenant={tenant}&locale={locale}')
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

    def upload(self, path, files, token=True):
        boundary = 'flow' + secrets.token_hex(8)
        body = b''
        for name, value in [('op', 'upload')] + ([('_csrf', self.token)] if token else []):
            body += f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode()
        for filename, kind, content in files:
            body += f'--{boundary}\r\nContent-Disposition: form-data; name="files[]"; filename="{filename}"\r\nContent-Type: {kind}\r\n\r\n'.encode() + content + b'\r\n'
        body += f'--{boundary}--\r\n'.encode()
        return self.open(path, body, {'Content-Type': f'multipart/form-data; boundary={boundary}'})


text = lambda body: html.unescape(re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', body)))
one = lambda sql: php(f"echo json_encode($db->fetchOne({json.dumps(sql, ensure_ascii=False)}));")
RECORD = 'record=contacts%2Fcontact&recordid=8911'
admin, staff, plain, foreign = Session(8901), Session(8902), Session(8903), Session(8904, tenant=86)
uses = lambda body: [int(x) for x in re.findall(r'data-record-documents-use="(\d+)"', body)]

# --- Access --------------------------------------------------------------------------------------------------------------------
status, body, _ = plain.get(f'/documents/record?{RECORD}')
check(status == 200 and '<html' not in body and 'Noch keine Unterlagen' in text(body) and 'data-record-documents-files' in body and 'data-record-documents-open' not in body,
      'Without documents rights: the block without layout, upload but no choice from the documents')
check(foreign.get(f'/documents/record?{RECORD}')[0] == 404 and foreign.get('/documents/record?record=contacts%2Fcontact&recordid=8912')[0] == 200
      and plain.get('/documents/record?record=mail%2Findex&recordid=1')[0] == 404 and plain.get('/documents/record?record=contacts%2Fcontact&recordid=abc')[0] == 404,
      'Another tenant, other kinds of records and invalid ids: not found')
check('data-record-documents=' in plain.get('/recordhost/contacts/contact/8911')[1] and 'data-record-documents=' not in foreign.get('/recordhost/contacts/contact/8911')[1],
      'The mask shows the block only where the record may be seen')

# --- Own files of the contact without documents rights -------------------------------------------------------------------------------
check(plain.get(f'/documents/use?{RECORD}&op=upload')[0] == 405 and plain.upload(f'/documents/use?{RECORD}', [('Aufmaß.txt', 'text/plain', b'Aufmass 1')], token=False)[0] == 403
      and one("SELECT COUNT(*) FROM librarydocument WHERE record = 'contacts/contact' AND recordid = 8911") == '0', 'Changes: GET and no token refused')
status, body, _ = plain.upload(f'/documents/use?{RECORD}', [('Aufmaß Küche.txt', 'text/plain', 'Aufmaß Küche Stand 1'.encode()), ('Makro.docm', 'application/octet-stream', b'PK\x03\x04x')])
check(status == 200 and '1 hinzugefügt' in text(body) and '1 nicht übernommen' in text(body) and 'Aufmaß Küche' in text(body) and 'Nur hier' in text(body), 'Upload: one kept, one type refused, said so')
status, body, _ = plain.upload(f'/documents/use?{RECORD}', [('Aufmaß Küche.txt', 'text/plain', 'Aufmaß Küche Stand 2'.encode())])
check('1 als neue Version gespeichert' in text(body) and '2 Versionen' in text(body) and len(uses(body)) == 1, 'The same name again: a new version of the same file')
OWN = uses(body)[0]
status, body, headers = plain.get(f'/documents/usefile?{RECORD}&use={OWN}')
check(status == 200 and body == 'Aufmaß Küche Stand 2' and 'attachment' in headers.get('Content-Disposition', ''), 'Download of the newest version')
check(one("SELECT COUNT(*) FROM librarydocument WHERE clientid = 85 AND record IS NULL AND title LIKE 'Aufma%'") == '0', 'Own files stay out of the library')

# --- The administrator chooses from the documents ------------------------------------------------------------------------------------------
check(plain.get(f'/documents/pick?{RECORD}')[0] == 403 and staff.get(f'/documents/pick?{RECORD}')[0] == 200, 'The choice needs documents rights and the add right')
status, body, _ = admin.get(f'/documents/pick?{RECORD}')
check(status == 200 and 'Freigegeben' in body and 'data-record-documents-goto' in body, 'Top: the folders')
status, body, _ = admin.get(f'/documents/pick?{RECORD}&folder={LIBRARY["folder"]}')
check('Datenblatt Kältewerk KW-90' in text(body) and 'Montageanleitung KW-90' in text(body) and 'Kalkulation' not in text(body), 'A folder: its documents')
status, body, _ = admin.get(f'/documents/pick?{RECORD}&q=Kalkulation')
check('1 Treffer' in text(body) and 'Kalkulation KW-90' in text(body), 'Search')
check('Kalkulation KW-90' not in text(staff.get(f'/documents/pick?{RECORD}&q=Kalkulation')[1]), 'Staff do not find what they do not read')
status, body, _ = admin.post(f'/documents/use?{RECORD}', {'op': 'attach', 'ids[]': [LIBRARY['sheet'], LIBRARY['closed']]})
check(status == 200 and '2 hinzugefügt' in text(body) and 'Datenblatt Kältewerk KW-90' in text(body) and 'Kalkulation KW-90' in text(body) and 'Aus Unterlagen' in text(body), 'Several documents in one step')
check('bereits hinzugefügt' in text(admin.get(f'/documents/pick?{RECORD}&folder={LIBRARY["folder"]}')[1]), 'Used documents are marked in the choice')
check(one(f"SELECT readers FROM librarydocument WHERE id = {LIBRARY['closed']}") is None, 'Nothing is released by using it')

# --- Staff -----------------------------------------------------------------------------------------------------------------------------
status, body, _ = staff.get(f'/documents/record?{RECORD}')
check('Datenblatt Kältewerk KW-90' in text(body) and 'Kalkulation' not in text(body) and '1 weitere Unterlage ist für Sie nicht freigegeben.' in text(body) and 'Aufmaß Küche' in text(body)
      and 'Entfernen' not in text(body) and 'Zurückziehen' not in text(body), 'Staff: what they read, the own file, a count of the rest, no removing')
closed = int(one(f"SELECT id FROM libraryuse WHERE clientid = 85 AND documentid = {LIBRARY['closed']}"))
check(staff.get(f'/documents/usefile?{RECORD}&use={closed}')[0] == 404 and staff.post(f'/documents/use?{RECORD}', {'op': 'remove', 'use': OWN})[0] == 403, 'Hidden files are not served; removing needs the delete right')

# --- Removing and withdrawing ------------------------------------------------------------------------------------------------------------
sheet = int(one(f"SELECT id FROM libraryuse WHERE clientid = 85 AND documentid = {LIBRARY['sheet']}"))
status, body, _ = admin.post(f'/documents/use?{RECORD}', {'op': 'remove', 'use': sheet})
check(status == 200 and 'bleibt in den Unterlagen' in text(body) and sheet not in uses(body) and one(f"SELECT COUNT(*) FROM libraryversion WHERE knowledgeid = {LIBRARY['sheet']} AND withdrawn IS NULL") == '1',
      'Removing a library document leaves it in the library')
status, body, _ = plain.post(f'/documents/use?{RECORD}', {'op': 'remove', 'use': OWN})
check('Datei zurückgezogen.' in text(body) and OWN not in uses(body) and one(f"SELECT COUNT(*) FROM libraryversion WHERE clientid = 85 AND filename = 'Aufmaß Küche.txt' AND withdrawn IS NOT NULL") == '2'
      and plain.get(f'/documents/usefile?{RECORD}&use={OWN}')[0] == 404, 'Withdrawing an own file keeps it stored and stops serving it')
plain.upload(f'/documents/use?{RECORD}', [('Aufmaß Bad.txt', 'text/plain', 'Aufmaß Bad'.encode())])
admin.post(f'/documents/use?{RECORD}', {'op': 'attach', 'ids[]': [LIBRARY['sheet'], LIBRARY['manual']]})
english = Session(8901, locale='en_US')
check('Add from documents' in text(english.get(f'/documents/record?{RECORD}')[1]) and 'Only here' in text(english.get(f'/documents/record?{RECORD}')[1]), 'English texts')

# --- Browser: German and English, desktop and phone -----------------------------------------------------------------------------
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']


def framed(name, path, width, wait, clicks=(), then=''):
    """A screenshot once wait shows, after clicking each of clicks in turn (each once it shows) and once then shows,
    checked for overflow; the title tells the state and the label of the add button."""
    frame = work/'browser.html'
    frame.write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{border:0;display:block}</style><iframe id="f" style="width:%dpx;height:100vh" src="%s"></iframe>'
                     '<script>const W=%s,C=%s,T=%s;document.getElementById("f").onload=function(){const f=this;let n=0,step=0;const poll=function(){const d=f.contentDocument;'
                     'const sel=step<C.length?C[step]:(T||W);const o=d.querySelector(step===0&&!C.length?W:sel);'
                     'if(!o||(step===0&&!d.querySelector(W))){if(++n<80)return setTimeout(poll,100);document.title="MISSING "+sel;return}'
                     'if(step<C.length){o.click();if(o.type==="checkbox")o.dispatchEvent(new Event("change",{bubbles:true}));step++;n=0;return setTimeout(poll,300)}'
                     'o.scrollIntoView();const add=d.querySelector("[data-record-documents-add]");'
                     'document.title=(d.documentElement.scrollWidth>f.clientWidth+1?"OVERFLOW":"FIT")+" ROWS-"+d.querySelectorAll("[data-record-documents-use]").length+(add?" ADD-"+add.textContent.trim():"")};setTimeout(poll,100)}</script>'
                     % (width, path, json.dumps(wait), json.dumps(list(clicks)), json.dumps(then)))
    target = shots/f'{name}-{width}.png'
    profile = '--user-data-dir='+str(work/f'chromium-record-documents-{width}')
    subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=12000', f'--window-size={width},{1000 if width > 500 else 1400}', '--screenshot='+str(target), profile, address+'/'+frame.name],
                   capture_output=True, timeout=60)
    dom = subprocess.run(chromium + ['--virtual-time-budget=12000', '--dump-dom', profile, address+'/'+frame.name], capture_output=True, text=True, timeout=60).stdout
    title = html.unescape((re.search(r'<title>(.*?)</title>', dom) or [None, 'no title'])[1])
    check(target.stat().st_size > 5000 and title.startswith('FIT'), f'{name} {width}: {title}')
    return title


for locale in ['de_DE', 'en_US']:
    lang = locale[:2]
    for width in [1280, 390]:
        title = framed(f'record-documents-{lang}', f'/recordhost/contacts/contact/8911?actor=8901&tenant=85&locale={locale}', width, '[data-record-documents-body]')
        check('ROWS-4' in title, f'The block loads with its four documents: {title}')
        framed(f'record-documents-pick-{lang}', f'/recordhost/contacts/contact/8911?actor=8901&tenant=85&locale={locale}', width, '[data-record-documents-open]', ['[data-record-documents-open]'], '[data-record-documents-pick] [data-record-documents-goto]')
        title = framed(f'record-documents-chosen-{lang}', f'/recordhost/contacts/contact/8911?actor=8902&tenant=85&locale={locale}', width, '[data-record-documents-open]',
                       ['[data-record-documents-open]', '[data-record-documents-goto]', '[data-record-documents-pick-item]:not([disabled])'], '[data-record-documents-pick-item]:checked')
        check(('ADD-1 Unterlage hinzufügen' if lang == 'de' else 'ADD-Add 1 document') in title, f'One chosen: the button counts it: {title}')
        title = framed(f'record-documents-staff-{lang}', f'/recordhost/contacts/contact/8911?actor=8902&tenant=85&locale={locale}', width, '[data-record-documents-body]')
        check('ROWS-3' in title, f'Staff: the three they may see: {title}')
        title = framed(f'record-documents-plain-{lang}', f'/recordhost/contacts/contact/8911?actor=8903&tenant=85&locale={locale}', width, '[data-record-documents-hidden]')
        check('ROWS-1' in title, f'Without documents rights: the own file only: {title}')
print(f'PASS: {checks} record documents HTTP, CSRF, rights and browser checks; screenshots in {shots}')
