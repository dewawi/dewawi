"""Folder import and file packages of the documents ("Unterlagen") over loopback HTTP with the real ACL and CSRF plugins,
then headless Chromium in German and English at 1280/390 px with screenshots. A manufacturer tree of 51 entries
(subfolders, umlauts, spaces, the same names in different folders, the same content twice, images, Office files, one
with macros, one damaged file, system files, an empty file) is checked first, sent in parts, interrupted, chosen again
and finished; a second import stores nothing twice and a file missing locally stays. Paths cannot leave the chosen
folder. Packages propose the valid version per language and mark what is missing, blocked or in another language,
without naming hidden documents; taking out or dissolving keeps every document. The reported case of 39 entries runs
against a storage the web server may not write, a symbolic link, a database refusing each file or all of them, a lost
answer, a triple click, two people at once, a right revoked and a tenant switched between check and sending, and
without script; in the browser it stops at the shared error, counts every file once, tries again after a recheck and
shows the folders without reloading. Synthetic data only; nothing reaches a network."""
from pathlib import Path
import base64
import hashlib
import html
import http.cookiejar
import io
import json
import os
import re
import secrets
import struct
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request
import zipfile
import zlib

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
                            + '; $db = Mail_Model_Database::adapter(); ' + code, capture_output=True, text=True, env=dict(os.environ, DEWAWI_MAIL_TEST=str(work)), timeout=120)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)
    return json.loads(result.stdout or 'null')


# Tenant 23 of its own: 6101 administrates it, 6102 reads documents (default/documents view), 6103 administrates tenant 24.
php(r'''
$now = gmdate('Y-m-d H:i:s');
foreach ([1 => 0, 23 => 0, 24 => 0] as $client => $parent) $db->query('INSERT IGNORE INTO client (id, parentid, company, activated) VALUES (?, ?, ?, 1)', [$client, $parent, 'Tenant ' . $client]);
foreach ([6101 => [23, 1], 6102 => [23, 0], 6103 => [24, 1]] as $user => [$client, $admin]) $db->insert('user', ['id' => $user, 'name' => 'Person ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => 0]);
$db->insert('permission', ['userid' => 6102, 'clientid' => 23, 'default' => json_encode(['documents' => ['view']]), 'created' => $now]);
echo 'null';''')
pdfs = php(r'''$out = [];
foreach (['sheet290' => ["DATENBLATT MAXA i-290\nWärmepumpe i-290, Artikel MX-290", "Seite 2\nKältemittel R290"], 'sheet350' => ["DATENBLATT MAXA i-350\nWärmepumpe i-350, Artikel MX-350"],
	'manual290' => ["MONTAGEANLEITUNG MAXA i-290\nAufstellung und Anschluss"], 'parts' => ["ERSATZTEILLISTE MAXA\nVentilator V-12, Platine P-7"], 'certificate' => ["KONFORMITÄTSERKLÄRUNG MAXA 2026"],
	'sheet290v2' => ["DATENBLATT MAXA i-290 Ausgabe 2\nWärmepumpe i-290, Artikel MX-290", "Seite 2\nKältemittel R290, Schalldruck 38 dB"]] as $key => $pages) $out[$key] = base64_encode(TestDocuments::pdf($pages));
for ($n = 1; $n <= 32; $n++) $out['series' . $n] = base64_encode(TestDocuments::pdf(["MAXA SERIE TYP $n\nTechnische Angaben zu Typ $n"]));
echo json_encode($out);''')
pdf = {key: base64.b64decode(value) for key, value in pdfs.items()}


def png():
    raw = b'\x00\xff\x00\x00' * 1
    chunk = lambda kind, data: struct.pack('>I', len(data)) + kind + data + struct.pack('>I', zlib.crc32(kind + data) & 0xffffffff)
    return b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', 1, 1, 8, 2, 0, 0, 0)) + chunk(b'IDAT', zlib.compress(raw)) + chunk(b'IEND', b'')


JPEG = php(r'''$image = imagecreatetruecolor(2, 2); ob_start(); imagejpeg($image); echo json_encode(base64_encode(ob_get_clean()));''')
JPEG = base64.b64decode(JPEG)


def office(parts, ods=False):
    buffer = io.BytesIO()
    with zipfile.ZipFile(buffer, 'w') as archive:
        if ods:
            archive.writestr(zipfile.ZipInfo('mimetype'), 'application/vnd.oasis.opendocument.spreadsheet')
        for name, content in parts.items():
            archive.writestr(name, content, compress_type=zipfile.ZIP_DEFLATED)
    return buffer.getvalue()


types = '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/></Types>'
DOCX = office({'[Content_Types].xml': types, 'word/document.xml': '<w:document/>'})
XLSX = office({'[Content_Types].xml': types, 'xl/workbook.xml': '<workbook/>'})
PPTX = office({'[Content_Types].xml': types, 'ppt/presentation.xml': '<presentation/>'})
ODS = office({'content.xml': '<office:document-content/>'}, ods=True)
MACROS = office({'[Content_Types].xml': types, 'xl/workbook.xml': '<workbook/>', 'xl/vbaProject.bin': 'Sub Auto_Open()'})

# --- Formats: decided by the content, which must agree with the name ------------------------------------------------------------
cases = {'a.pdf': pdf['sheet350'], 'a.txt': 'Servicehinweis\nFilter tauschen alle 6 Monate.'.encode(), 'a.png': png(), 'a.jpg': JPEG, 'a.docx': DOCX, 'a.xlsx': XLSX, 'a.pptx': PPTX, 'a.ods': ODS,
         'm.xlsx': MACROS, 'd.pdf': b'%PDX not a pdf', 'w.png': JPEG, 'z.docx': b'PK\x03\x04 broken', 'x.exe': b'MZ', 'l.xlsm': XLSX, 'e.pdf': b'', 'n.txt': b'abc\x00def'}
(work/'formats.json').write_text(json.dumps({name: base64.b64encode(content).decode() for name, content in cases.items()}))
got = php(r'''$out = []; foreach (json_decode(file_get_contents(getenv('DEWAWI_MAIL_TEST') . '/formats.json'), true) as $name => $bytes) { $format = Mail_Service_Text::format($name, '', base64_decode($bytes)); $out[$name] = $format['kind'] ?? 'no:' . $format['reason']; }
echo json_encode($out);''')
check(got == {'a.pdf': 'pdf', 'a.txt': 'text', 'a.png': 'png', 'a.jpg': 'jpeg', 'a.docx': 'docx', 'a.xlsx': 'xlsx', 'a.pptx': 'pptx', 'a.ods': 'ods', 'm.xlsx': 'no:macros', 'd.pdf': 'no:defect',
              'w.png': 'no:type', 'z.docx': 'no:defect', 'x.exe': 'no:type', 'l.xlsm': 'no:type', 'e.pdf': 'no:empty', 'n.txt': 'no:defect'}, 'Formats by content and name: ' + json.dumps(got))
check(php(r'''echo json_encode([Mail_Service_Text::extract('png', 'x')['status'], Mail_Service_Text::extract('docx', 'x')['status'], Mail_Service_Text::extract('ods', 'x')['status']]);''') == ['image', 'office', 'office'],
      'Images and Office files are stored only, never read')


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Session:
    def __init__(self, actor, tenant=23, locale='de_DE'):
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        status, body, _ = self.get(f'/documents?actor={actor}&tenant={tenant}&locale={locale}')
        token = re.search(r'name="dewawi-csrf-token" content="([^"]+)"', body)
        self.token = token.group(1) if token else ''

    def open(self, path, data=None, headers=None, method=None):
        request = urllib.request.Request(address + path, data=data, headers=headers or {}, method=method or ('POST' if data is not None else 'GET'))
        try:
            response = self.opener.open(request, timeout=120)
        except urllib.error.HTTPError as error:
            response = error
        return response.status, response.read().decode(errors='replace'), response.headers

    def get(self, path):
        return self.open(path)

    def post(self, path, fields, token=True):
        if token:
            fields = dict(fields, _csrf=self.token)
        return self.open(path, urllib.parse.urlencode(fields, doseq=True).encode(), {'Content-Type': 'application/x-www-form-urlencoded'})

    def check(self, entries, folder='', token=True):
        status, body, _ = self.post('/documents/import', {'op': 'check', 'folder': folder, 'files': json.dumps([{'path': path, 'size': len(content), 'sha': hashlib.sha256(content).hexdigest()} for path, content in entries])}, token)
        return status, (json.loads(body) if body.startswith('{') else body)

    def send(self, entries, folder='', token=True):
        boundary = 'flow' + secrets.token_hex(8)
        body = b''
        for name, value in [('folder', folder)] + [('paths[]', path) for path, _ in entries] + ([('_csrf', self.token)] if token else []):
            body += f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode()
        for path, content in entries:
            body += f'--{boundary}\r\nContent-Disposition: form-data; name="files[]"; filename="{path.split("/")[-1]}"\r\nContent-Type: application/octet-stream\r\n\r\n'.encode() + content + b'\r\n'
        body += f'--{boundary}--\r\n'.encode()
        status, answer, _ = self.open('/documents/import', body, {'Content-Type': f'multipart/form-data; boundary={boundary}'})
        return status, (json.loads(answer) if answer.startswith('{') else answer)


text = lambda body: html.unescape(re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', body)))
location = lambda answer: answer[2].get('Location') or ''
one = lambda sql: php(f"echo json_encode($db->fetchOne({json.dumps(sql, ensure_ascii=False)}));")
admin, staff, foreign = Session(6101), Session(6102), Session(6103, tenant=24)
files = lambda: int(one('SELECT COUNT(*) FROM libraryversion WHERE clientid = 23'))
folders = lambda: int(one('SELECT COUNT(*) FROM libraryfolder WHERE clientid = 23'))

# --- The manufacturer tree: 51 entries ----------------------------------------------------------------------------------------
tree = [('Maxa/i-290/Datenblatt.pdf', pdf['sheet290']), ('Maxa/i-290/Montageanleitung.pdf', pdf['manual290']), ('Maxa/i-350/Datenblatt.pdf', pdf['sheet350']),
        ('Maxa/Ersatzteile/Ersatzteilliste Übersicht.pdf', pdf['parts']), ('Maxa/Zertifikate/Konformität 2026.pdf', pdf['certificate']), ('Maxa/i-290/Foto Aufstellung.jpg', JPEG),
        ('Maxa/i-290/Schaltplan.png', png()), ('Maxa/Preise/Preisliste 2026.xlsx', XLSX), ('Maxa/Schulung/Präsentation i-290.pptx', PPTX), ('Maxa/Angebot Vorlage.docx', DOCX),
        ('Maxa/Lager Bestand.ods', ODS), ('Maxa/Preise/Rechner.xlsx', MACROS), ('Maxa/i-350/Defekt.pdf', b'%PDX damaged'), ('Maxa/.DS_Store', b'\x00\x00\x00\x01Bud1'),
        ('Maxa/i-290/Thumbs.db', b'\xd0\xcf\x11\xe0'), ('Maxa/Notizen/Leer.txt', b''), ('Maxa/Kopie/Datenblatt.pdf', pdf['sheet290']), ('Maxa/Service/Servicehinweis Filter.txt', 'Servicehinweis Maxa\nFilter alle 6 Monate tauschen.'.encode()),
        ('Maxa/Alt/Makro.xlsm', XLSX)]
tree += [(f'Maxa/Serie/Typ {n:02d}.pdf', pdf[f'series{n}']) for n in range(1, 33)]
check(len(tree) == 51, 'The tree has 51 entries')
taken = lambda answer: [entry for entry, checked in zip(tree, answer['files']) if checked['take']]

# Check first: nothing is stored or created; per file what will happen, in one summary.
before = (files(), folders())
status, answer = admin.check(tree)
states = [entry['state'] for entry in answer['files']]
check(status == 200 and (files(), folders()) == before, 'Checking stores and creates nothing')
check(answer['summary'] == 'Neu: 46 · Unklar: 1 · Übersprungen: 4' and states.count('new') == 46 and len(taken(answer)) == 46, 'Summary before sending: ' + answer['summary'])
reasons = {path: checked['text'] for (path, _), checked in zip(tree, answer['files'])}
check(reasons['Maxa/Kopie/Datenblatt.pdf'].startswith('gleicher Inhalt wie „Maxa/i-290/Datenblatt.pdf“') and reasons['Maxa/.DS_Store'] == 'übersprungen: Systemdatei'
      and reasons['Maxa/Notizen/Leer.txt'] == 'übersprungen: leere Datei' and reasons['Maxa/Alt/Makro.xlsm'] == 'übersprungen: Format nicht unterstützt', 'Each file says why it is not taken')

# Sent in parts of ten; the connection breaks after two parts.
queue = taken(answer)
results = {}
for part in [queue[0:10], queue[10:20]]:
    status, answer = admin.send(part)
    check(status == 200 and len(answer['files']) == len(part), 'One result per file of a part')
    results.update({entry['path']: entry for entry in answer['files']})
check(files() == 18, 'Interrupted after two parts: what arrived is stored: %d' % files())
check(results['Maxa/i-350/Defekt.pdf']['state'] == 'skipped' and results['Maxa/i-350/Defekt.pdf']['text'] == 'nicht übernommen: beschädigt oder Inhalt passt nicht zur Dateiendung'
      and results['Maxa/Preise/Rechner.xlsx']['text'] == 'nicht übernommen: enthält Makros oder Skripte', 'The damaged file and the one with macros are named, nothing else stops')
check(results['Maxa/i-290/Foto Aufstellung.jpg']['text'] == 'neu abgelegt · nur abgelegt: Bild, Text wird nicht erkannt (keine Texterkennung)'
      and results['Maxa/Preise/Preisliste 2026.xlsx']['text'] == 'neu abgelegt · nur abgelegt: Office-Datei, Inhalt wird nicht ausgewertet'
      and results['Maxa/i-290/Datenblatt.pdf']['text'] == 'neu abgelegt · Text gelesen', 'Read, or stored only with the reason')

# Chosen again: what arrived is unchanged and not sent; the rest continues.
status, answer = admin.check(tree)
check(answer['summary'] == 'Neu: 28 · Unverändert: 18 · Unklar: 1 · Übersprungen: 4', 'Chosen again after the break: ' + answer['summary'])
for start in range(0, len(taken(answer)), 10):
    status, part = admin.send(taken(answer)[start:start + 10])
    check(status == 200, 'Rest sent')
    results.update({entry['path']: entry for entry in part['files']})
check(files() == 44, 'Every readable or storable file once: %d' % files())
names = php(r'''echo json_encode($db->fetchCol("SELECT CONCAT(COALESCE(p.name, ''), '/', f.name) FROM libraryfolder f LEFT JOIN libraryfolder p ON p.id = f.parentid WHERE f.clientid = 23 ORDER BY f.id"));''')
# No folder for a file not taken (Kopie, Notizen, Alt).
check(sorted(names) == sorted(['/Maxa', 'Maxa/i-290', 'Maxa/i-350', 'Maxa/Ersatzteile', 'Maxa/Zertifikate', 'Maxa/Preise', 'Maxa/Schulung', 'Maxa/Service', 'Maxa/Serie']), 'The folders as on disk, each once: ' + json.dumps(names, ensure_ascii=False))
check(one("SELECT COUNT(*) FROM libraryplace p JOIN libraryfolder f ON f.id = p.folderid JOIN libraryversion v ON v.knowledgeid = p.knowledgeid WHERE p.clientid = 23 AND f.name = 'i-290' AND v.filename = 'Datenblatt.pdf'") == '1'
      and one("SELECT COUNT(*) FROM libraryplace p JOIN libraryfolder f ON f.id = p.folderid JOIN libraryversion v ON v.knowledgeid = p.knowledgeid WHERE p.clientid = 23 AND f.name = 'i-350' AND v.filename = 'Datenblatt.pdf'") == '1',
      'The same name in two folders: two documents')
check(one("SELECT GROUP_CONCAT(DISTINCT status ORDER BY status) FROM libraryversion WHERE clientid = 23") == 'image,office,ok', 'Statuses: read, image, office')
stored = php(r'''$ok = 0; foreach ($db->fetchAll('SELECT size, sha256 FROM libraryversion WHERE clientid = 23') as $row) if (DEEC_Storage::state(Application_Service_DocumentStorage::place(23, $row['sha256']), (int)$row['size'], $row['sha256']) === 'ok') $ok++;
echo json_encode($ok);''')
check(stored == files() == int(one('SELECT COUNT(DISTINCT sha256) FROM libraryversion WHERE clientid = 23')), 'Each content stored once, privately below the tenant, intact')

# A second import of the unchanged tree sends only the two files refused for their content (and refused again); sent
# anyway nothing is stored twice.
status, answer = admin.check(tree)
check(answer['summary'] == 'Neu: 2 · Unverändert: 44 · Unklar: 1 · Übersprungen: 4' and [path for path, _ in taken(answer)] == ['Maxa/Preise/Rechner.xlsx', 'Maxa/i-350/Defekt.pdf'], 'The unchanged tree again: ' + answer['summary'])
status, answer = admin.send(tree[0:3])
check(files() == 44 and [entry['state'] for entry in answer['files']] == ['unchanged', 'unchanged', 'unchanged'], 'Sent anyway: unchanged, no second version')
# A file missing locally stays; a changed one becomes a new version of the same document.
changed = [('Maxa/i-290/Datenblatt.pdf', pdf['sheet290v2'])]
status, answer = admin.check(changed)
check(answer['files'][0]['state'] == 'version' and admin.send(changed)[1]['files'][0]['state'] == 'version', 'A changed file is a new version')
check(files() == 45 and one("SELECT COUNT(DISTINCT knowledgeid) FROM libraryversion WHERE clientid = 23 AND filename = 'Datenblatt.pdf'") == '2', 'and nothing missing locally is deleted')

# Paths cannot leave the chosen folder or reach anything else.
attacks = ['../ausbruch.pdf', '/etc/ausbruch.pdf', 'C:/ausbruch.pdf', 'Maxa//ausbruch.pdf', 'Maxa/../ausbruch.pdf', 'Maxa/./ausbruch.pdf', '/'.join(['E'] * 13) + '/tief.pdf', 'Maxa/\x01/x.pdf']
status, answer = admin.check([(path, pdf['series1'] + path.encode()) for path in attacks])
check(all(entry['state'] == 'skipped' and entry['text'] == 'übersprungen: Pfad ungültig oder tiefer als 12 Ordnerebenen' for entry in answer['files']), 'Path attacks skipped in the check')
status, answer = admin.send([(path, pdf['series2'] + path.encode()) for path in attacks])
check(all(entry['state'] == 'skipped' for entry in answer['files']) and files() == 45 and folders() == 9, 'and when sent anyway: nothing stored, no folder created')
check(admin.send([(f'Maxa/Viele/{n}.pdf', pdf['series3']) for n in range(11)])[0] == 422, 'More than one part at once is refused')

# Below a chosen folder: its path counts towards the depth.
I290 = int(one("SELECT id FROM libraryfolder WHERE clientid = 23 AND name = 'i-290'"))
status, answer = admin.send([('Neu/Zubehör/Datenblatt Zubehör.txt', 'Zubehör i-290: Wandkonsole WK-2'.encode())], folder=str(I290))
check(answer['files'][0]['state'] == 'added' and one("SELECT p.name FROM libraryfolder f JOIN libraryfolder p ON p.id = f.parentid WHERE f.clientid = 23 AND f.name = 'Zubehör'") == 'Neu', 'Into a chosen folder, with subfolders')

# Who may: managers only, with the token, in their own tenant; new files are seen by managers only.
check(staff.check(tree[:1])[0] == 403 and staff.send(tree[:1])[0] == 403, 'Staff may not import')
check(admin.check(tree[:1], token=False)[0] == 403 and admin.send(tree[:1], token=False)[0] == 403, 'Without the token nothing is checked or stored')
status, _, headers = admin.get('/documents/import')
check(status == 405 and headers.get('Allow') == 'POST', 'GET is refused')
check(foreign.check(tree[:1], folder=str(I290))[0] == 404 and foreign.send(tree[:1], folder=str(I290))[0] == 404 and files() == 46, 'A folder of another tenant is not found')
check('Für Sie sind noch keine Unterlagen freigegeben.' in text(staff.get('/documents')[1]) and 'Datenblatt' not in staff.get('/documents?q=MX-290')[1], 'Imported files are seen by managers only until released')
body = admin.get(f'/documents?folder={I290}')[1]
check('webkitdirectory' in body and 'data-documents-import="/documents/import"' in body and '"files":10' in html.unescape(body) and 'Sehen dürfen neue Dateien hier: nur Verwalter.' in text(body), 'The page offers files or a folder, its limits and who sees them')

# --- Packages ------------------------------------------------------------------------------------------------------------------
doc = lambda name, folder: int(one(f"SELECT v.knowledgeid FROM libraryversion v JOIN libraryplace p ON p.knowledgeid = v.knowledgeid JOIN libraryfolder f ON f.id = p.folderid WHERE v.clientid = 23 AND v.filename = '{name}' AND f.name = '{folder}' LIMIT 1"))
SHEET, MANUAL, PRICES, SHEET350 = doc('Datenblatt.pdf', 'i-290'), doc('Montageanleitung.pdf', 'i-290'), doc('Preisliste 2026.xlsx', 'Preise'), doc('Datenblatt.pdf', 'i-350')
# The data sheet: version 2 in German released for sending, an English one; the manual German only; the price list internal.
php(f'''$db->query("UPDATE libraryversion SET language = 'de', send = 1 WHERE knowledgeid = {SHEET}");
$db->query("UPDATE libraryversion SET language = 'de', send = 1 WHERE knowledgeid = {MANUAL}");
$db->query("UPDATE libraryversion SET language = 'de', send = 0 WHERE knowledgeid = {PRICES}");
$db->query("UPDATE libraryversion SET send = 1, withdrawn = UTC_TIMESTAMP() WHERE knowledgeid = {SHEET350}");
$db->query("UPDATE libraryfolder SET readers = 'staff', send = 1 WHERE clientid = 23 AND name = 'i-290'");
echo 'null';''')
english = int(one(f'SELECT id FROM libraryversion WHERE knowledgeid = {SHEET} ORDER BY id LIMIT 1'))
php(f'''$db->query("UPDATE libraryversion SET language = 'en' WHERE id = {english}"); echo 'null';''')
newest = int(one(f'SELECT MAX(id) FROM libraryversion WHERE knowledgeid = {SHEET}'))

answer = admin.post('/documents/packages', {'op': 'add', 'package': 'new', 'name': 'K40 B · Angebotsunterlagen', 'ids[]': [SHEET, MANUAL, PRICES, SHEET350]})
PACKAGE = int(one("SELECT id FROM librarypackage WHERE clientid = 23 AND name = 'K40 B · Angebotsunterlagen'"))
check(answer[0] == 302 and f'/documents/package/id/{PACKAGE}' in location(answer) and one(f'SELECT COUNT(*) FROM librarypackageitem WHERE packageid = {PACKAGE}') == '4', 'A package from a choice of documents')
check(admin.post('/documents/packages', {'op': 'add', 'package': PACKAGE, 'ids[]': [SHEET, MANUAL]})[0] == 302 and one(f'SELECT COUNT(*) FROM librarypackageitem WHERE packageid = {PACKAGE}') == '4', 'Added again: each document once')
check('Ein Paket mit diesem Namen gibt es schon.' in text(admin.get(location(admin.post('/documents/packages', {'op': 'add', 'package': 'new', 'name': 'k40 b · angebotsunterlagen', 'ids[]': [SHEET]})).replace(address, ''))[1]),
      'The same name twice is refused with a reason')
body = admin.get(f'/documents/package/id/{PACKAGE}?language=de')[1]
state = lambda body, document: (re.search(r'data-documents-item="%d" data-state="([a-z]+)"' % document, body) or [None, 'none'])[1]
check(state(body, SHEET) == 'ok' and f'data-documents-proposed="{newest}"' in body and state(body, MANUAL) == 'ok' and state(body, PRICES) == 'blocked' and state(body, SHEET350) == 'missing',
      'German: the valid German version, the price list not sendable, the withdrawn one missing')
check('Nicht zum Versand freigegeben' in text(body) and 'Keine gültige Fassung vorhanden' in text(body) and '» Dateipaket' in text(body), 'and says so, below its place in the breadcrumb')
body = admin.get(f'/documents/package/id/{PACKAGE}?language=en')[1]
check(state(body, SHEET) == 'ok' and f'data-documents-proposed="{english}"' in body and state(body, MANUAL) == 'language' and 'Nur auf DE vorhanden' in text(body), 'English: the English version, the manual only in German')
check(staff.get(f'/documents/package/id/{PACKAGE}')[0] == 200 and 'Preisliste' not in staff.get(f'/documents/package/id/{PACKAGE}')[1]
      and 'Nicht alle Unterlagen dieses Pakets sind für Sie freigegeben.' in text(staff.get(f'/documents/package/id/{PACKAGE}')[1]) and 'data-documents-package-remove' not in staff.get(f'/documents/package/id/{PACKAGE}')[1],
      'Staff: only what they read, that it is not complete, no names of the others, no changes')
check(foreign.get(f'/documents/package/id/{PACKAGE}')[0] == 404 and staff.post('/documents/packages', {'op': 'dissolve', 'id': PACKAGE})[0] == 403
      and admin.post('/documents/packages', {'op': 'dissolve', 'id': PACKAGE}, token=False)[0] == 403 and admin.get(f'/documents/packages?op=dissolve&id={PACKAGE}')[0] == 405, 'Another tenant, staff, no token and GET are refused')
answer = admin.post('/documents/packages', {'op': 'remove', 'id': PACKAGE, 'document': PRICES, 'back': f'/documents/package/id/{PACKAGE}?language=de'})
check(answer[0] == 302 and one(f'SELECT COUNT(*) FROM librarypackageitem WHERE packageid = {PACKAGE}') == '3' and one(f'SELECT COUNT(*) FROM librarydocument WHERE id = {PRICES}') == '1', 'Taken out: the document stays')
check(admin.post('/documents/packages', {'op': 'rename', 'id': PACKAGE, 'name': 'K40 B · Unterlagen'})[0] == 302 and one(f'SELECT name FROM librarypackage WHERE id = {PACKAGE}') == 'K40 B · Unterlagen', 'Renamed')
body = admin.get(f'/documents?folder={I290}')[1]
check(f'data-documents-package-link="{PACKAGE}"' in body and 'data-documents-to-package' in body, 'Packages beside the folders and from the choice')

# --- The reported case: a chosen folder Bergcold with 39 entries while the storage or the database fails ------------------------
# Tenant 25 (admins 6105, 6106) and 26 (6107); synthetic files only. 36 PDF (one content twice), 2 XLSX, one ZIP.
php(r'''
foreach ([25, 26] as $client) $db->query('INSERT IGNORE INTO client (id, parentid, company, activated) VALUES (?, 0, ?, 1)', [$client, 'Tenant ' . $client]);
foreach ([6105 => 25, 6106 => 25, 6107 => 26] as $user => $client) $db->insert('user', ['id' => $user, 'name' => 'Person ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => 1, 'activated' => 1, 'deleted' => 0]);
echo 'null';''')
cold = {key: base64.b64decode(value) for key, value in php(r'''$out = [];
for ($n = 1; $n <= 40; $n++) $out['p' . $n] = base64_encode(TestDocuments::pdf(["BERGCOLD KÜHLZELLE TYP $n\nDatenblatt Typ $n"]));
$out['rubicon'] = base64_encode(TestDocuments::pdf(["BERGCOLD RUBICON\nVerflüssiger RBC"]));
echo json_encode($out);''').items()}
XLSX2 = office({'[Content_Types].xml': types, 'xl/workbook.xml': '<workbook><sheet name="2024"/></workbook>'})
bergcold = [(f'Bergcold/Datenblatt {n:02d}.pdf', cold[f'p{n}']) for n in range(1, 34)]
bergcold[3:3] = [('Bergcold/alt/RBC_backup.pdf', cold['rubicon']), ('Bergcold/alt/Altes Datenblatt.pdf', cold['p40']), ('Bergcold/alt/Preise 2024.xlsx', XLSX2)]
bergcold += [('Bergcold/RUBICON.pdf', cold['rubicon']), ('Bergcold/Preisliste.xlsx', XLSX), ('Bergcold/Archiv.zip', b'PK\x03\x04' + b'\x00' * 40)]
check(len(bergcold) == 39 and sum(p.endswith('.pdf') for p, _ in bergcold) == 36, 'The reported folder: 39 entries')
cold_admin, cold_second = Session(6105, tenant=25), Session(6106, tenant=25)
cold_files = lambda: int(one('SELECT COUNT(*) FROM libraryversion WHERE clientid = 25'))
cold_folders = lambda: sorted(php(r'''echo json_encode($db->fetchCol("SELECT CONCAT(COALESCE(p.name, ''), '/', f.name) FROM libraryfolder f LEFT JOIN libraryfolder p ON p.id = f.parentid WHERE f.clientid = 25"));'''))
# The tenant's storage folder: below files/library once the library is protected, before that the older place below files/mail.
store = work/php("echo json_encode(dirname(Application_Service_DocumentStorage::place(25, str_repeat('0', 64)), 2));")
log_lines = lambda: [line.split('failed: ', 1)[1] for line in (work/'http.log').read_text(errors='replace').splitlines() if 'Documents import of a file failed: ' in line]
LOGGED = re.compile(r'ref=([0-9a-f]{8}) step=(store|record|process) class=(storage|conflict|database|data|internal)(?: cause=(path|directory|write|link))?(?: sqlstate=([0-9A-Z]{5}))? type=[A-Za-z_\\]+')
status, answer = cold_admin.check(bergcold)
check(status == 200 and answer['summary'] == 'Neu: 37 · Unklar: 1 · Übersprungen: 1', 'Checked as reported: ' + answer['summary'])
twin = [entry for entry in answer['files'] if entry['state'] == 'unclear'][0]
check(twin['same'] == 3 and not twin['take'] and answer['files'][-1]['reason'] == 'type', 'The second RUBICON content follows the first; the ZIP is skipped for its format')
cold_queue = [entry for entry, checked in zip(bergcold, answer['files']) if checked['take']]
parts = [cold_queue[start:start + 10] for start in range(0, len(cold_queue), 10)]

# 1. The tenant's storage folder exists but the web server may not write below it (made by another user, e.g. the worker).
store.mkdir(parents=True, exist_ok=True)
os.chmod(store, 0o555)
logged = len(log_lines())
status, answer = cold_admin.send(parts[0])
os.chmod(store, 0o755)
states = [entry['state'] for entry in answer['files']]
check(status == 200 and states == ['failed'] + ['untried'] * 9 and [entry['path'] for entry in answer['files']] == [path for path, _ in parts[0]], 'Storage unavailable: the first file fails, the rest of the part is not tried: ' + json.dumps(states))
ref = answer['files'][0]['ref']
check(answer['halt'] == f'nicht gespeichert: Speicher nicht verfügbar. Bitte Verwaltung informieren (Ref. {ref}).' == answer['files'][0]['text'] and answer['files'][0]['reason'] == 'storage', 'The page is told to stop, with what to do and a reference')
check((cold_files(), cold_folders()) == (0, []), 'No folder and no version without the stored file')
new = log_lines()[logged:]
check(len(new) == 1 and LOGGED.fullmatch(new[0]) and LOGGED.fullmatch(new[0]).groups()[:4] == (ref, 'store', 'storage', 'directory'), 'One log line for the operator: ' + json.dumps(new))
check(not any(word in line for line in log_lines() for word in ['Bergcold', '.pdf', 'Datenblatt', str(work), 'files/mail', 'files/library']), 'The log names no file, path or content')

# 2. A symbolic link below the storage: refused like an unavailable storage, nothing written through it.
elsewhere = work/'elsewhere'
elsewhere.mkdir(exist_ok=True)
store.rmdir()
store.symlink_to(elsewhere, target_is_directory=True)
status, answer = cold_admin.send(parts[0][:2])
store.unlink()
check([entry['state'] for entry in answer['files']] == ['failed', 'untried'] and LOGGED.fullmatch(log_lines()[-1]).group(4) == 'path' and not any(elsewhere.iterdir()) and cold_files() == 0, 'A symbolic link is never followed')

# 3. The database refuses every file (data of the file): each fails on its own, all are tried, nothing is half recorded.
php(r'''$db->query("CREATE TRIGGER docstore_fail BEFORE INSERT ON libraryversion FOR EACH ROW BEGIN
	IF NEW.clientid = 25 AND NOT EXISTS (SELECT 1 FROM libraryfolder WHERE clientid = 25 AND name = 'Fehler behoben') THEN
		IF EXISTS (SELECT 1 FROM libraryfolder WHERE clientid = 25 AND name = 'Einzeln') OR NEW.filename <> 'Datenblatt 05.pdf' THEN SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT = 'refused by the test';
		ELSE SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'unavailable in the test'; END IF;
	END IF; END");
$now = gmdate('Y-m-d H:i:s'); $db->insert('libraryfolder', ['clientid' => 25, 'parentid' => null, 'name' => 'Einzeln', 'created' => $now, 'createdby' => 6105, 'modified' => $now, 'modifiedby' => 6105]); echo 'null';''')
logged = len(log_lines())
results = []
for part in parts:
    status, answer = cold_admin.send(part)
    check(status == 200 and answer['halt'] is None and len(answer['files']) == len(part), 'A failure of one file does not stop the part')
    results += answer['files']
check(len(results) == 37 and {entry['state'] for entry in results} == {'failed'} and {entry['reason'] for entry in results} == {'data'} and len({entry['ref'] for entry in results}) == 37, 'All 37 failed, each with its own reference')
check(results[0]['text'].startswith('nicht gespeichert: die Angaben zur Datei wurden nicht angenommen.') and cold_files() == 0 and cold_folders() == ['/Einzeln'], 'No folder created for files that failed')
check(all(LOGGED.fullmatch(line) and LOGGED.fullmatch(line).group(5) == '23000' for line in log_lines()[logged:]) and len(log_lines()) - logged == 37, 'Logged with the SQLSTATE only')
# The bytes were stored before the database refused: unreferenced content stays for the read-only reconciliation, never a reference without bytes.
stored_now = sorted(p.name for p in store.rglob('*') if p.is_file())
check(len(stored_now) == 37 and not any(name.endswith('.tmp') for name in stored_now), 'Stored content stays without reference; no temporary file is left: %d' % len(stored_now))

# 4. A database error of all files in the middle of a part: what came before is kept, the rest is not tried.
php(r'''$db->query("DELETE FROM libraryfolder WHERE clientid = 25 AND name = 'Einzeln'"); echo 'null';''')
php(r'''$db->query("DROP TRIGGER docstore_fail"); $db->query("CREATE TRIGGER docstore_fail BEFORE INSERT ON libraryversion FOR EACH ROW BEGIN IF NEW.clientid = 25 AND NEW.filename = 'Datenblatt 05.pdf' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'unavailable in the test'; END IF; END"); echo 'null';''')
status, answer = cold_admin.send(parts[0])
states = [entry['state'] for entry in answer['files']]
failed_at = states.index('failed')
check(states[:failed_at] == ['added'] * failed_at and states[failed_at + 1:] == ['untried'] * (9 - failed_at) and answer['files'][failed_at]['reason'] == 'database' and answer['halt'].startswith('nicht gespeichert: Datenbank nicht verfügbar.'),
      'Mixed part: kept, then the shared error, then not tried: ' + json.dumps(states))
check(cold_files() == failed_at and LOGGED.fullmatch(log_lines()[-1]).group(5) == '45000', 'Only the files before the error are recorded')
php(r'''$db->query("DROP TRIGGER docstore_fail"); echo 'null';''')

# 5. Trying again first asks what is stored: what arrived is unchanged and not sent; the last part's answer is lost after the commit.
status, answer = cold_admin.check(bergcold)
check(answer['summary'] == f'Neu: {37 - failed_at} · Unverändert: {failed_at} · Unklar: 1 · Übersprungen: 1', 'Rechecked: ' + answer['summary'])
rest = [entry for entry, checked in zip(bergcold, answer['files']) if checked['take']]
for start in range(0, len(rest), 10):
    status, part = cold_admin.send(rest[start:start + 10])
    check(status == 200 and {entry['state'] for entry in part['files']} <= {'added'}, 'Rest stored')
check(cold_files() == 37, 'Every file once')
status, answer = cold_admin.check(bergcold)
check(answer['summary'] == 'Unverändert: 37 · Unklar: 1 · Übersprungen: 1', 'The lost answer of the last part: the check shows it stored: ' + answer['summary'])
status, answer = cold_admin.send(rest[-7:])
check({entry['state'] for entry in answer['files']} == {'unchanged'} and cold_files() == 37, 'Sent again anyway: nothing twice')
check(cold_folders() == ['/Bergcold', 'Bergcold/alt'], 'The folders as on disk, alt below Bergcold: ' + json.dumps(cold_folders()))
check(one("SELECT GROUP_CONCAT(v.filename ORDER BY v.filename SEPARATOR '|') FROM libraryversion v JOIN libraryplace p ON p.knowledgeid = v.knowledgeid JOIN libraryfolder f ON f.id = p.folderid WHERE v.clientid = 25 AND f.name = 'alt'")
      == 'Altes Datenblatt.pdf|Preise 2024.xlsx|RBC_backup.pdf', 'The files of alt lie in alt')
version = int(one("SELECT id FROM libraryversion WHERE clientid = 25 AND filename = 'RBC_backup.pdf'"))
for inline in ['', '?inline=1']:
    response = cold_admin.opener.open(address + f'/documents/file/id/{version}{inline}', timeout=60)
    check(response.status == 200 and response.read() == cold['rubicon'] and response.headers.get('Content-Disposition', '').startswith('inline' if inline else 'attachment'), f'The same bytes downloaded ({inline or "download"})')
listing = cold_admin.get('/documents?folder=' + one("SELECT id FROM libraryfolder WHERE clientid = 25 AND name = 'alt'"))[1]
check('RBC_backup' in listing and 'Altes Datenblatt' in listing, 'Visible in the list after reload')

# 6. A double click and two people importing into the same new folder at once: each folder and each content once.
import threading
twice = [(f'Bergcold/neu/Doppel {n}.pdf', cold[f'p{n}'] + b'%' + str(n).encode()) for n in range(1, 6)]
outcomes = []
threads = [threading.Thread(target=lambda session: outcomes.append(session.send(twice)), args=(session,)) for session in [cold_admin, cold_admin, cold_second]]
[thread.start() for thread in threads]
[thread.join() for thread in threads]
states = sorted(entry['state'] for _, answer in outcomes for entry in answer['files'])
check(all(status == 200 for status, _ in outcomes) and states.count('added') == 5 and set(states) == {'added', 'unchanged'}, 'Sent three times at once: stored once each: ' + json.dumps(states))
check(cold_files() == 42 and cold_folders().count('Bergcold/neu') == 1, 'One new folder, five versions')
# The same name differing in case is the same folder; the same file name there is a new version.
status, answer = cold_admin.send([('bergcold/ALT/rbc_BACKUP.pdf', cold['p39'])])
check(answer['files'][0]['state'] == 'version' and cold_folders().count('Bergcold/alt') == 1, 'Names compared regardless of case')

# 7. Between the check and sending, the right is revoked or the tenant switched: nothing is stored anywhere.
status, answer = cold_second.check([('Bergcold/spät.pdf', cold['p38'])])
check(status == 200 and answer['files'][0]['take'], 'Checked while still allowed')
php(r'''$db->query("UPDATE user SET admin = 0 WHERE id = 6106"); echo 'null';''')
check(cold_second.send([('Bergcold/spät.pdf', cold['p38'])])[0] == 403 and cold_files() == 43, 'The right revoked: refused')
switch = Session(6105, tenant=25)
status, answer = switch.check([('Bergcold/anders.pdf', cold['p37'])])
switch.get('/documents?tenant=26')
check(switch.send([('Bergcold/anders.pdf', cold['p37'])])[0] == 403 and cold_files() == 43 and one('SELECT COUNT(*) FROM libraryversion WHERE clientid = 26') == '0', 'The tenant switched: refused in both')
alt = one("SELECT id FROM libraryfolder WHERE clientid = 25 AND name = 'alt'")
check(Session(6107, tenant=26).send([('x.pdf', cold['p36'])], folder=alt)[0] == 404, 'A folder of another tenant is not found')

# 8. Without script: the files are posted at once; an unavailable storage stops there and the page says what happened.
def upload(session, entries):
    boundary = 'plain' + secrets.token_hex(8)
    body = f'--{boundary}\r\nContent-Disposition: form-data; name="_csrf"\r\n\r\n{session.token}\r\n'.encode()
    for name, content in entries:
        body += f'--{boundary}\r\nContent-Disposition: form-data; name="files[]"; filename="{name}"\r\nContent-Type: application/pdf\r\n\r\n'.encode() + content + b'\r\n'
    return session.open('/documents/upload', body + f'--{boundary}--\r\n'.encode(), {'Content-Type': f'multipart/form-data; boundary={boundary}'})
# Every level is locked: a content whose first two hex digits match an existing folder is written into that folder.
locked = [store] + [path for path in store.iterdir() if path.is_dir()]
for path in locked:
    os.chmod(path, 0o555)
answer = upload(cold_admin, [('Ohne Skript 1.pdf', cold['p35']), ('Ohne Skript 2.pdf', cold['p34'])])
for path in locked:
    os.chmod(path, 0o755)
shown = text(cold_admin.get(location(answer).replace(address, ''))[1])
check(answer[0] == 302 and 'Nicht gespeichert: 1. Danach nicht versucht: 1.' in shown and re.search(r'Speicher nicht verfügbar\. Bitte Verwaltung informieren \(Ref\. [0-9a-f]{8}\)\.', shown) and cold_files() == 43, 'Without script: stopped and said why: ' + shown[:300])
answer = upload(cold_admin, [('Ohne Skript 1.pdf', cold['p35'])])
check('Neu: 1.' in text(cold_admin.get(location(answer).replace(address, ''))[1]) and cold_files() == 44, 'and stored when the storage is back')

# --- Browser: the import in German and English, desktop and phone ---------------------------------------------------------------
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']
SCRIPT = r"""
const f=document.getElementById('f');
f.onload=async function(){
 const d=f.contentDocument,w=f.contentWindow,wait=ms=>new Promise(r=>setTimeout(r,ms));
 const shown=el=>el.getClientRects().length>0;
 // Virtual time runs on while the page reads and hashes the chosen files, as that is no network work: a request holds it
 // while such work is pending, so the limit counts only waiting without progress, as for a person.
 let busy=0;const track=p=>{busy++;return p.finally(()=>busy--);},read=w.Blob.prototype.arrayBuffer,digest=w.SubtleCrypto.prototype.digest;
 w.Blob.prototype.arrayBuffer=function(){return track(read.call(this));};w.SubtleCrypto.prototype.digest=function(...args){return track(digest.apply(this,args));};
 const until=async(test,label)=>{for(let i=0;i<300;){if(test())return;if(busy){await w.fetch('/browser.html',{cache:'no-store'});continue;}await wait(50);i++;}throw new Error('timeout '+label);};
 try{
  d.querySelector('[data-documents-upload] > summary').click();
  const pick=d.getElementById('dw-documents-folder');
  await until(()=>shown(pick),'folder choice');
  if(shown(d.querySelector('[data-documents-upload-send]')))throw new Error('plain upload button shown');
  const list=new w.DataTransfer();
  for(let n=1;n<=12;n++){const file=new w.File(['Hinweis '+n+' RUN '+'%(run)s'+' Inhalt fuer den Test'],'Hinweis '+n+'.txt',{type:'text/plain'});list.items.add(file);}
  list.items.add(new w.File(['MZ'],'Werkzeug.exe',{type:'application/octet-stream'}));
  const input=d.getElementById('dw-documents-files');input.files=list.files;input.dispatchEvent(new w.Event('change',{bubbles:true}));
  const summary=d.querySelector('[data-import-summary]'),start=d.querySelector('[data-import-start]'),halt=d.querySelector('[data-import-halt]'),state=d.querySelector('[data-import-state]');
  await until(()=>shown(start),'check');
  const before=summary.textContent+' | '+start.textContent;
  start.click();halt.click();
  await until(()=>shown(start),'halt');
  const paused=state.textContent;
  start.click();
  await until(()=>!shown(start)&&!shown(halt)&&/%(done)s/.test(state.textContent),'finish');
  d.querySelector('.dw-documents__import-details').open=true;
  const skipped=d.querySelector('[data-import-state="format"] .dw-documents__import-result');
  document.title=(d.documentElement.scrollWidth>f.clientWidth+1?'OVERFLOW':'FIT')+' | '+before+' | '+paused+' | '+summary.textContent+' | '+state.textContent+' | '+(skipped?skipped.textContent:'none');
 }catch(e){document.title='FAIL '+e.message;}
};
"""
# Each Chromium call (one for the picture, one for the result) imports into a folder of its own, with its own content.
def import_page(run, width, locale, done):
    admin.post('/documents/folder', {'op': 'create', 'name': f'Browser {run}'})
    folder = int(one(f"SELECT id FROM libraryfolder WHERE clientid = 23 AND name = 'Browser {run}'"))
    (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><title>wait</title><style>body{margin:0}iframe{border:0;display:block}</style><iframe id="f" style="width:%dpx;height:100vh" src="/documents?folder=%d&actor=6101&tenant=23&locale=%s"></iframe><script>%s</script>'
                                     % (width, folder, locale, SCRIPT % {'run': run, 'done': done}))


for locale, done in [('de_DE', 'Fertig'), ('en_US', 'Done')]:
    lang = locale[:2]
    expect = {'de': ['Neu: 12 · Übersprungen: 1 | 12 Dateien übernehmen', 'Angehalten nach 10 von 12', '12 gespeichert · 1 Format übersprungen | Fertig. Ergebnis je Datei unten', 'übersprungen: Format nicht unterstützt'],
              'en': ['New: 12 · Skipped: 1 | Take 12 files', 'Stopped after 10 of 12', '12 stored · 1 format skipped | Done. Result per file below', 'skipped: format not supported']}[lang]
    for width in [1280, 390]:
        run = f'{lang}{width}'
        profile = '--user-data-dir=' + str(work/f'chromium-import-{width}')
        target = shots/f'documents-import-{lang}-{width}.png'
        import_page(run + ' picture', width, locale, done)
        subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=20000', f'--window-size={width},{1000 if width > 500 else 1500}', '--screenshot=' + str(target), profile, address + '/browser.html'], capture_output=True, timeout=120)
        import_page(run, width, locale, done)
        dom = subprocess.run(chromium + ['--virtual-time-budget=20000', '--dump-dom', profile, address + '/browser.html'], capture_output=True, text=True, timeout=120).stdout
        title = html.unescape((re.search(r'<title>(.*?)</title>', dom, re.S) or [None, 'no title'])[1])
        check(target.stat().st_size > 5000 and title.startswith('FIT'), f'Browser import {run}: {title}')
        check(all(part in title for part in expect), f'Checked, stopped after one part, continued and finished, each file with its result ({run}): {title}')
    for width in [1280, 390]:
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><title>wait</title><style>body{margin:0}iframe{border:0;display:block}</style><iframe id="f" style="width:%dpx;height:100vh" src="/documents/package/id/%d?actor=6101&tenant=23&locale=%s"></iframe>'
                                         '<script>document.getElementById("f").onload=function(){const d=this.contentDocument;document.title=(d.documentElement.scrollWidth>this.clientWidth+1?"OVERFLOW":"FIT")}</script>' % (width, PACKAGE, locale))
        target = shots/f'documents-package-{lang}-{width}.png'
        profile = '--user-data-dir=' + str(work/f'chromium-import-{width}')
        subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{900 if width > 500 else 1400}', '--screenshot=' + str(target), profile, address + '/browser.html'], capture_output=True, timeout=60)
        dom = subprocess.run(chromium + ['--virtual-time-budget=8000', '--dump-dom', profile, address + '/browser.html'], capture_output=True, text=True, timeout=60).stdout
        check(target.stat().st_size > 5000 and '<title>FIT</title>' in dom, f'Package page {lang} {width} fits')

# The reported case in the browser: the storage of all files fails (the import stops and says why), then every file fails
# on its own, then all are stored. One page throughout: counts, trying again after a recheck, the problems only, the
# folders shown without reloading. Tenants 41-48, one per Chromium call; their state comes from synthetic triggers.
php(r'''$db->query("CREATE TRIGGER docstore_browser BEFORE INSERT ON libraryversion FOR EACH ROW BEGIN
	IF NEW.clientid BETWEEN 41 AND 48 AND NOT EXISTS (SELECT 1 FROM libraryfolder WHERE clientid = NEW.clientid AND name = 'Fehler behoben') THEN
		IF EXISTS (SELECT 1 FROM libraryfolder WHERE clientid = NEW.clientid AND name = 'Einzeln') THEN SIGNAL SQLSTATE '23000' SET MESSAGE_TEXT = 'refused by the test';
		ELSE SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'unavailable in the test'; END IF;
	END IF; END");
for ($client = 41; $client <= 48; $client++) {
	$db->query('INSERT IGNORE INTO client (id, parentid, company, activated) VALUES (?, 0, ?, 1)', [$client, 'Tenant ' . $client]);
	$db->insert('user', ['id' => 6100 + $client, 'name' => 'Person ' . (6100 + $client), 'password' => 'fixture', 'clientid' => $client, 'admin' => 1, 'activated' => 1, 'deleted' => 0]);
}
echo 'null';''')
COLD = json.dumps([[path, base64.b64encode(content).decode()] for path, content in bergcold])
SCRIPT_COLD = r"""
const f=document.getElementById('f'),entries=%(entries)s;
f.onload=async function(){
 const d=f.contentDocument,w=f.contentWindow,wait=ms=>new Promise(r=>setTimeout(r,ms)),errors=[];
 w.addEventListener('error',e=>errors.push(e.message));w.addEventListener('unhandledrejection',e=>errors.push(String(e.reason)));
 const shown=el=>el&&el.getClientRects().length>0;
 // Virtual time runs on while the page reads and hashes the chosen files, as that is no network work: a request holds it
 // while such work is pending, so the limit counts only waiting without progress, as for a person.
 let busy=0;const track=p=>{busy++;return p.finally(()=>busy--);},read=w.Blob.prototype.arrayBuffer,digest=w.SubtleCrypto.prototype.digest;
 w.Blob.prototype.arrayBuffer=function(){return track(read.call(this));};w.SubtleCrypto.prototype.digest=function(...args){return track(digest.apply(this,args));};
 const until=async(test,label)=>{for(let i=0;i<600;){if(test())return;if(busy){await w.fetch('/browser.html',{cache:'no-store'});continue;}await wait(50);i++;}throw new Error('timeout '+label+' '+errors.join(';'));};
 const folder=name=>w.fetch('/documents/folder',{method:'POST',body:new w.URLSearchParams({op:'create',name:name,_csrf:d.querySelector('meta[name=dewawi-csrf-token]').content})});
 const out=[];
 try{
  d.querySelector('[data-documents-upload] > summary').click();
  const pick=d.getElementById('dw-documents-folder');
  await until(()=>shown(pick),'folder choice');
  const files=entries.map(([path,data])=>{const bytes=Uint8Array.from(atob(data),c=>c.charCodeAt(0));const file=new w.File([bytes],path.split('/').pop());Object.defineProperty(file,'webkitRelativePath',{value:path});return file;});
  Object.defineProperty(pick,'files',{value:files,configurable:true});pick.dispatchEvent(new w.Event('change',{bubbles:true}));
  const summary=d.querySelector('[data-import-summary]'),start=d.querySelector('[data-import-start]'),halt=d.querySelector('[data-import-halt]'),state=d.querySelector('[data-import-state]'),only=d.querySelector('[data-import-problems]');
  await until(()=>shown(start),'check');
  out.push(summary.textContent+' | '+start.textContent);
  start.click();
  await until(()=>shown(start)&&!shown(halt),'halt');
  start.focus();
  out.push(summary.textContent+' | '+start.textContent+' | '+state.textContent+' | '+(d.activeElement===start&&!start.disabled?'focus':'nofocus')+' | '+(d.querySelector('.dw-documents__import-details').open?'open':'closed'));
  await folder('Einzeln');start.click();
  await until(()=>/^0 .*· 37 /.test(summary.textContent)&&shown(start)&&!shown(halt),'second end');
  out.push(summary.textContent+' | '+start.textContent+' | '+state.textContent);
  only.click();
  out.push('rows '+[...d.querySelectorAll('.dw-documents__import-row')].filter(shown).length);
  if(%(upto)d>2){
   only.click();
   await folder('Fehler behoben');start.click();
   await until(()=>!shown(start)&&!shown(halt)&&/%(done)s/.test(state.textContent),'stored');
   await until(()=>[...d.querySelectorAll('[data-documents-nav] [data-documents-folder]')].some(a=>a.firstChild.textContent.trim()==='Bergcold')&&[...d.querySelectorAll('[data-documents-subfolder]')].some(a=>a.textContent.includes('Bergcold')),'tree');
   only.click();
   out.push(summary.textContent+' | '+state.textContent+' | problems '+[...d.querySelectorAll('.dw-documents__import-row')].filter(shown).length+' | tree');
  }
  document.title=(d.documentElement.scrollWidth>f.clientWidth+1?'OVERFLOW':'FIT')+' || '+out.join(' || ')+(errors.length?' || ERR '+errors.join(';'):'');
 }catch(e){document.title='FAIL '+e.message+' || '+out.join(' || ');}
};
"""
words = {'de': {'done': 'Fertig'}, 'en': {'done': 'Done'}}
expect = {'de': ['Neu: 37 · Unklar: 1 · Übersprungen: 1 | 37 Dateien übernehmen',
                 '0 gespeichert · 1 fehlgeschlagen · 36 nicht versucht · 1 inhaltsgleich, Original nicht versucht · 1 Format übersprungen | Fehlgeschlagene erneut versuchen (37) | Angehalten. nicht gespeichert: Datenbank nicht verfügbar. Später erneut versuchen, sonst Verwaltung informieren (Ref. ',
                 '0 gespeichert · 37 fehlgeschlagen · 1 inhaltsgleich, Original fehlgeschlagen · 1 Format übersprungen | Fehlgeschlagene erneut versuchen (37) | Beendet, nicht alles gespeichert.',
                 'rows 39', '37 gespeichert · 1 inhaltsgleich, einmal gespeichert · 1 Format übersprungen | Fertig. Ergebnis je Datei unten; die Liste ist aktualisiert. | problems 1 | tree'],
          'en': ['New: 37 · Unclear: 1 · Skipped: 1 | Take 37 files',
                 '0 stored · 1 failed · 36 not tried · 1 same content, original not tried · 1 format skipped | Try failed files again (37) | Stopped. not stored: database unavailable. Try again later, else inform your administrator (ref. ',
                 '0 stored · 37 failed · 1 same content, original failed · 1 format skipped | Try failed files again (37) | Finished, not everything stored.',
                 'rows 39', '37 stored · 1 same content, stored once · 1 format skipped | Done. Result per file below; the list is up to date. | problems 1 | tree']}
client = 41
for locale in ['de_DE', 'en_US']:
    lang = locale[:2]
    for width in [1280, 390]:
        profile = '--user-data-dir=' + str(work/f'chromium-cold-{width}')
        for upto in [2, 3]:
            (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><title>wait</title><style>body{margin:0}iframe{border:0;display:block}</style><iframe id="f" style="width:%dpx;height:100vh" src="/documents?actor=%d&tenant=%d&locale=%s"></iframe><script>%s</script>'
                                             % (width, 6100 + client, client, locale, SCRIPT_COLD % dict(entries=COLD, upto=upto, **words[lang])))
            if upto == 2:
                target = shots/f'documents-import-failed-{lang}-{width}.png'
                subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=60000', f'--window-size={width},{1100 if width > 500 else 1700}', '--screenshot=' + str(target), profile, address + '/browser.html'], capture_output=True, timeout=300)
                check(target.stat().st_size > 5000, f'Picture of the failed import {lang} {width}')
            else:
                dom = subprocess.run(chromium + ['--virtual-time-budget=60000', '--dump-dom', profile, address + '/browser.html'], capture_output=True, text=True, timeout=300).stdout
                title = html.unescape((re.search(r'<title>(.*?)</title>', dom, re.S) or [None, 'no title'])[1])
                got = title.split(' || ')
                check(got[0] == 'FIT' and len(got) == 6, f'Reported case in the browser {lang} {width}: {title}')
                check(got[1] == expect[lang][0] and got[2].startswith(expect[lang][1]) and re.search(r'\([Rr]ef\. [0-9a-f]{8}\)\. \| focus \| open$', got[2]), f'Stopped at the shared error, the last error and trying again reachable ({lang} {width}): {got[2]}')
                check(got[3] == expect[lang][2] + (' Was fehlt, steht je Datei unten.' if lang == 'de' else ' What is missing is listed per file below.') and got[4] == expect[lang][3], f'Every file failed on its own ({lang} {width}): {got[3]} {got[4]}')
                check(got[5] == expect[lang][4], f'Stored after trying again, the folders shown at once ({lang} {width}): {got[5]}')
                check(one(f'SELECT COUNT(*) FROM libraryversion WHERE clientid = {client}') == '37' and one(f"SELECT COUNT(*) FROM libraryfolder WHERE clientid = {client} AND name IN ('Bergcold', 'alt')") == '2',
                      f'37 versions, the folders once ({lang} {width})')
                listing = Session(6100 + client, tenant=client).get('/documents?folder=' + one(f"SELECT id FROM libraryfolder WHERE clientid = {client} AND name = 'alt'"))[1]
                check('RBC_backup' in listing and 'Preise 2024' in listing, f'Visible after reload ({lang} {width})')
            client += 1
php(r'''$db->query("DROP TRIGGER docstore_browser"); echo 'null';''')

check(admin.post('/documents/packages', {'op': 'dissolve', 'id': PACKAGE})[0] == 302 and one(f'SELECT COUNT(*) FROM librarypackage WHERE id = {PACKAGE}') == '0'
      and one(f'SELECT COUNT(*) FROM librarydocument WHERE id IN ({SHEET}, {MANUAL}, {PRICES}, {SHEET350})') == '4' and admin.get(f'/documents/package/id/{PACKAGE}')[0] == 404, 'Dissolved: the documents stay')
print(f'PASS: {checks} folder import, format, path, rights, package and browser checks; screenshots in {shots}')
