"""Public media over loopback HTTP with the real ACL and CSRF plugins, then fields of a form in headless Chromium in German
and English at 1280/390 px with screenshots: choosing, changing and removing a picture (saved by the form's autosave),
uploading in the dialog, several pictures in one field, a value no longer available, publishing a document with its
confirmation. Refused: other tenants, non-administrators, GET of changes, no token, manipulated references, markup.
Also the documents before their update (503 with a hint, in the layout) on a database without their tables."""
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
import urllib.parse
import urllib.request
import uuid

work = Path(sys.argv[1]).resolve()
address, old = sys.argv[2], sys.argv[3]
if not re.fullmatch(r'/tmp/dewawi-media-[a-zA-Z0-9_]+', str(work)) or not all(re.fullmatch(r'http://127\.0\.0\.1:[0-9]+', a) for a in [address, old]):
    raise RuntimeError('Only the disposable local media fixture is accepted')
root = Path(__file__).resolve().parents[2]
media = work/'media/3/1/31'
checks = 0


def check(ok, message):
    global checks
    checks += 1
    if not ok:
        raise AssertionError(message)


def php(code, database='media_test'):
    result = subprocess.run(['php'], input='<?php require ' + json.dumps(str(root/'tests/media/bootstrap.php')) + '; ' + code, capture_output=True, text=True,
                            env=dict(os.environ, DEWAWI_MEDIA_TEST=str(work), DEWAWI_MEDIA_DB=database), timeout=60)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)
    return json.loads(result.stdout or 'null')


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Session:
    def __init__(self, actor, tenant=31, locale='de_DE', base=None):
        self.base = base or address
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        status, body, _ = self.get(f'/fieldhost?actor={actor}&tenant={tenant}&locale={locale}')
        token = re.search(r'name="dewawi-csrf-token" content="([^"]+)"', body)
        self.token = token.group(1) if token else ''

    def open(self, path, data=None, headers=None, method=None):
        request = urllib.request.Request(self.base + path, data=data, headers=headers or {}, method=method or ('POST' if data is not None else 'GET'))
        try:
            response = self.opener.open(request, timeout=60)
        except urllib.error.HTTPError as error:
            response = error
        return response.status, response.read().decode(errors='replace'), response.headers

    def get(self, path, xhr=False):
        return self.open(path, headers={'X-Requested-With': 'XMLHttpRequest'} if xhr else {})

    def post(self, path, fields, files=(), token=True):
        boundary = uuid.uuid4().hex
        parts = []
        for name, value in fields.items():
            parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode())
        for name, filename, content, kind in files:
            parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"; filename="{filename}"\r\nContent-Type: {kind}\r\n\r\n'.encode() + content + b'\r\n')
        headers = {'Content-Type': f'multipart/form-data; boundary={boundary}', 'X-Requested-With': 'XMLHttpRequest'}
        if token:
            headers['X-DEWAWI-CSRF'] = self.token
        return self.open(path, b''.join(parts) + f'--{boundary}--\r\n'.encode(), headers)


def text(body):
    return html.unescape(re.sub(r'<[^>]+>', ' ', body))


png = (media/'images/pumpe.png').read_bytes()
admin = Session(3101)
check(admin.token != '', 'The administrator gets a page with the session token')

# --- Reading: the selection, what fields show, previews --------------------------------------------------------------------------
status, body, _ = admin.get('/admin/media/select?kind=image', True)
check(status == 200 and 'dw-media-grid' in body and 'Neues Bild hochladen' in body and 'data-media-choose' in body, 'The selection lists pictures and offers the upload')
check('media/3/1/31' not in body and '/files/' not in body, 'The selection never shows stored paths')
check('Aus Unterlagen veröffentlichen' in body, 'A manager of the documents may publish from them')
status, body, _ = admin.get('/admin/media/select?kind=image&q=pumpe', True)
check(status == 200 and body.count('data-media-choose=') == 1 and 'pumpe' in body, 'Search narrows the selection')
status, body, _ = admin.get('/admin/media/select?kind=file&show=document', True)
check(status == 200 and 'datenblatt' in body.lower() and 'pumpe.png' not in body, 'File fields filter documents')
status, body, _ = admin.get('/admin/media/select?kind=image&base=header', True)
check(status == 200 and body.count('data-media-choose=') == 1 and '&quot;ref&quot;:&quot;logo.png&quot;' in body, 'A field bound to a folder lists it with names below it')
status, body, _ = admin.get('/admin/media/get?' + urllib.parse.urlencode([('kind', 'image'), ('values[]', '/media/images/pumpe.png'), ('values[]', '/media/3/2/32/images/fremd.png'), ('values[]', '../../files/x')]), True)
items = json.loads(body)['items']
check(status == 200 and items[0]['available'] and items[0]['title'] == 'pumpe' and items[0]['preview'] and not items[1]['available'] and not items[2]['available'], 'Fields show their file or that it is unavailable')
check(all('stored' not in item for item in items), 'No stored path reaches the browser')
status, body, headers = admin.get('/admin/media/preview?' + urllib.parse.urlencode({'ref': '/media/images/pumpe.png'}))
check(status == 200 and headers['Content-Type'] == 'image/png' and 'sandbox' in headers.get('Content-Security-Policy', '') and headers['X-Content-Type-Options'] == 'nosniff', 'Preview of an own picture, sandboxed')
for ref in ['/media/downloads/datenblatt.pdf', '/media/3/2/32/images/fremd.png', '/media/../files/library/x', '/files/library/x', 'https://evil.test/a.png']:
    check(admin.get('/admin/media/preview?' + urllib.parse.urlencode({'ref': ref}))[0] == 404, f'No preview of {ref}')

# --- Refused ----------------------------------------------------------------------------------------------------------------------
staff = Session(3103)
check(staff.get('/admin/media/select?kind=image', True)[0] == 403 and staff.get('/admin/media/get?kind=image', True)[0] == 403, 'Not an administrator: no media selection')
check(admin.get('/admin/media/upload')[0] == 405 and admin.get('/admin/media/withdraw?ref=/media/website/blatt.pdf')[0] == 405, 'Changes are never GET')
check(admin.post('/admin/media/upload', {'kind': 'image'}, [('files[]', 'ohne.png', png, 'image/png')], token=False)[0] == 403, 'No token, no upload')
check(admin.post('/admin/media/select', {'kind': 'image'})[0] == 405, 'The selection is no change')
other = Session(3102, 32)
status, body, _ = other.get('/admin/media/select?kind=image', True)
check(status == 200 and 'pumpe' not in body and 'fremd' in body, 'Another tenant sees only its own media')
status, body, _ = other.get('/admin/media/get?' + urllib.parse.urlencode([('kind', 'file'), ('values[]', '/media/website/blatt.pdf'), ('values[]', '/media/3/1/31/website/blatt.pdf')]), True)
check(not any(item['available'] for item in json.loads(body)['items']), 'Another tenant cannot use the files of 31, by name or tenant folder')
status, body, _ = other.post('/admin/media/withdraw', {'ref': '/media/3/1/31/website/blatt.pdf'})
check(status == 200 and 'nicht verfügbar' in text(body) and (media/'website/blatt.pdf').exists(), 'Another tenant cannot withdraw it')
check('Aus Unterlagen' in other.get('/admin/media/select?kind=file', True)[1], 'The other administrator publishes only from the own documents')

# --- Uploading, publishing, withdrawing ---------------------------------------------------------------------------------------------
status, body, _ = admin.post('/admin/media/upload', {'kind': 'image', 'base': '', 'multiple': '0'}, [('files[]', 'Neues Hero.png', png, 'image/png')])
chosen = json.loads(html.unescape(re.search(r'data-media-chosen="([^"]*)"', body).group(1)))
check(status == 200 and 'wurde hochgeladen' in text(body) and [item['ref'] for item in chosen] == ['/media/website/Neues-Hero.png'], 'Uploaded into the website folder and chosen: ' + json.dumps(chosen))
status, body, _ = admin.post('/admin/media/upload', {'kind': 'image'}, [('files[]', 'Noch einmal.png', png, 'image/png')])
check('war schon vorhanden' in text(body) and not (media/'website/Noch-einmal.png').exists(), 'The same content again is reused')
status, body, _ = admin.post('/admin/media/upload', {'kind': 'image'}, [('files[]', 'skript.php', b'<?php echo 1;', 'image/png'), ('files[]', 'seite.html', b'<html><script>1</script></html>', 'text/html')])
check(status == 200 and text(body).count('passt nicht') == 2 and not (media/'website/skript.php').exists() and not (media/'website/seite-1.html').exists(), 'Scripts and markup are refused')
status, body, _ = admin.post('/admin/media/upload', {'kind': 'image'}, [('files[]', 'blatt.pdf', b'%PDF-1.4\n%%EOF\n', 'application/pdf')])
check('passt nicht' in text(body), 'A document is no picture')
documents = php("mediaActor(3101, 31, 1); echo json_encode(array_map(fn($row) => (int)$row, $db->fetchCol(\"SELECT id FROM librarydocument WHERE clientid = 31 AND title LIKE 'Datenblatt%'\")));")
status, body, _ = admin.get('/admin/media/select?kind=file&source=documents&q=Datenblatt', True)
check(status == 200 and f'data-media-document="{documents[0]}"' in body, 'Documents to publish are found')
status, body, _ = admin.get(f'/admin/media/select?kind=file&source=documents&document={documents[0]}', True)
check(status == 200 and 'öffentlich gezeigt werden darf' in text(body) and 'name="confirm"' in body, 'Publishing asks for the decision')
status, body, _ = admin.post('/admin/media/publish', {'kind': 'file', 'document': documents[0]})
check(status == 200 and 'bestätigen' in text(body) and not (media/'website/Datenblatt-KW-90.pdf').exists(), 'Without confirmation nothing is published')
status, body, _ = staff.post('/admin/media/publish', {'kind': 'file', 'document': documents[0], 'confirm': '1'})
check(status == 403 and not (media/'website/Datenblatt-KW-90.pdf').exists(), 'Staff cannot publish')
status, body, _ = admin.post('/admin/media/publish', {'kind': 'file', 'document': documents[0], 'confirm': '1'})
check(status == 200 and 'ist jetzt öffentlich' in text(body) and (media/'website/Datenblatt-KW-90.pdf').exists(), 'Published with confirmation')
status, body, _ = admin.post('/admin/media/withdraw', {'ref': '/media/website/Ae-Bild-neu-1.png'})
check(status == 200 and 'wird noch verwendet' in text(body) and 'Startseite' in text(body) and (media/'website/Ae-Bild-neu-1.png').exists(), 'A used file is not withdrawn; the page using it is named')
status, body, _ = admin.post('/admin/media/withdraw', {'ref': '/media/website/Entwurf-Seite.png'})
check(status == 200 and 'Startseite (Entwurf)' in text(body) and (media/'website/Entwurf-Seite.png').exists(), 'A file only in a draft is not withdrawn; the draft is named as such')
status, body, _ = admin.post('/admin/media/withdraw', {'ref': '/media/header/logo.png'})
check(status == 200 and 'Datensatz' in text(body) and (media/'header/logo.png').exists(), 'Files of records are not withdrawn here')

# --- Public delivery of the sites: existing addresses stay, nothing private, nothing of other tenants --------------------------------
status, _, headers = admin.get('/site/31/media/images/pumpe.png')
check(status == 200 and 'public' in headers.get('Cache-Control', ''), 'An existing address of the site is delivered')
check(admin.get('/site/31/media/3/1/31/website/Datenblatt-KW-90.pdf')[0] == 200, 'A published document is delivered')
for path in ['/site/32/media/website/Datenblatt-KW-90.pdf', '/site/31/media/website/seite.html', '/site/31/media/3/2/32/images/fremd.png', '/site/31/media/website/.versteckt.png']:
    check(admin.get(path)[0] in (403, 404), f'Not delivered: {path}')
status, body, _ = admin.post('/admin/media/withdraw', {'ref': '/media/website/Datenblatt-KW-90.pdf'})
check(status == 200 and 'nicht mehr öffentlich' in text(body), 'Withdrawn')
check(admin.get('/site/31/media/website/Datenblatt-KW-90.pdf')[0] == 404, 'The withdrawn document is no longer delivered')

# --- The documents before their update ---------------------------------------------------------------------------------------------
php(r'''
$db->query('INSERT INTO client (id, parentid, company, activated) VALUES (31, 0, "Old", 1)');
foreach ([3101 => 1, 3103 => 0] as $id => $admin) {
	$db->insert('user', ['id' => $id, 'name' => 'Old ' . $id, 'password' => 'x', 'clientid' => 31, 'admin' => $admin, 'activated' => 1, 'deleted' => 0]);
	$db->insert('permission', ['userid' => $id, 'clientid' => 31, 'deleted' => 0, 'contacts' => json_encode(['contact' => ['view']]), 'default' => $admin ? null : json_encode(['documents' => ['view']])]);
}
$required = [];
foreach ($db->fetchAll("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'contact' AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'") as $column) {
	$required[$column['COLUMN_NAME']] = str_contains($column['DATA_TYPE'], 'int') || in_array($column['DATA_TYPE'], ['decimal', 'float', 'double'], true) ? 0 : (in_array($column['DATA_TYPE'], ['date', 'datetime', 'timestamp'], true) ? '2026-01-01' : '');
}
// The operator of the installation (where the user table marks one) is offered the update.
if ($db->fetchOne("SHOW COLUMNS FROM user LIKE 'systemoperator'")) $db->update('user', ['systemoperator' => 1], 'id = 3101');
$db->insert('contact', ['id' => 3111, 'contactid' => 3111, 'catid' => 0, 'name1' => 'Alt Kunde', 'clientid' => 31, 'deleted' => 0] + $required);
echo 'null';
''', 'media_old')
for actor, link in [(3101, True), (3103, False)]:
    before = Session(actor, base=old)
    status, body, headers = before.get('/documents/index')
    check(status == 503 and headers.get('Retry-After') == '60' and 'no-store' in headers.get('Cache-Control', '') and 'nach dem ausstehenden Datenbank-Update' in text(body), f'{actor}: the documents page says the update is pending ({status})')
    check('dewawi-csrf-token' in body and 'dw-alert--warning' in body and ('admin/updates' in body) == link, f'{actor}: in the layout, the update link for the operator only')
    status, body, headers = before.get('/documents/record?record=contacts/contact&recordid=3111', True)
    check(status == 503 and 'dw-alert' in body and 'Datenbank-Update' in text(body) and '<html' not in body, f'{actor}: the documents of a record say so in their block ({status})')
php("$db->query('CREATE TABLE dewawi_schema_migration (migration_id varchar(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY, status varchar(16) NOT NULL)'); "
    "$db->insert('dewawi_schema_migration', ['migration_id' => Application_Service_Documents::MIGRATION, 'status' => 'completed']); echo 'null';", 'media_old')
check(Session(3101, base=old).get('/documents/index')[0] == 500, 'Tables missing after the migration: an error, not hidden as pending')

# --- Browser: German and English, desktop and phone -----------------------------------------------------------------------------------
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
 if(s[0]!=="value"&&s[0]!=="eval"&&!el){if(++n<100)return wait();document.title="MISSING "+i+" "+s[1];return}
 if(s[0]==="click")el.click();
 if(s[0]==="set"){el.value=s[2];el.dispatchEvent(new Event("change",{bubbles:true}))}
 if(s[0]==="submit")w.jQuery(el).trigger("submit");
 if(s[0]==="check"){el.checked=true}
 if(s[0]==="file"){const dt=new DataTransfer();dt.items.add(new File([Uint8Array.from(atob(s[3]),c=>c.charCodeAt(0))],s[2],{type:s[4]}));el.files=dt.files;el.dispatchEvent(new Event("change",{bubbles:true}))}
 if(s[0]==="value")out[s[2]]=d.querySelector(s[1])?d.querySelector(s[1]).value:null;
 if(s[0]==="eval")out[s[2]]=(new w.Function("d","return "+s[1]))(d);
 if(s[0]==="until"&&el.textContent.trim()!==s[2]){if(++n<100)return wait();document.title="UNTIL "+i+" "+el.textContent.trim();return}
 if(s[0]==="wait"&&s[2]){out[s[2]]=el.textContent.trim()}
 i++;n=0;setTimeout(run,s[0]==="click"||s[0]==="submit"||s[0]==="file"||s[0]==="set"?400:50)};
f.onload=function(){setTimeout(run,200)};</script>'''


def drive(name, path, width, steps, shot=False):
    page = f'drive-{name}-{width}'
    (work/f'{page}.html').write_text(DRIVER % (width, path, json.dumps(steps)))
    profile = '--user-data-dir='+str(work/f'chromium-{name}-{width}')
    if shot:
        target = shots/f'{name}-{width}.png'
        subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=20000', f'--window-size={width},{900 if width > 500 else 1300}', '--screenshot='+str(target), profile + '-shot', f'{address}/{page}.html'], capture_output=True, timeout=90)
        check(target.exists() and target.stat().st_size > 5000, f'Screenshot {target.name}')
    dom = subprocess.run(chromium + ['--virtual-time-budget=20000', '--dump-dom', profile, f'{address}/{page}.html'], capture_output=True, text=True, timeout=90).stdout
    title = html.unescape((re.search(r'<title>(.*?)</title>', dom, re.S) or [None, 'no title'])[1])
    check(title.startswith('DONE FIT'), f'{name} {width}: {title[:400]}')
    return json.loads(title.split(' ', 2)[2])


def autosaved():
    return json.loads(admin.get('/autosave-log')[1])


new_png = php(r'''$image = imagecreatetruecolor(48, 24); imagefill($image, 0, 0, imagecolorallocate($image, 30, 160, 90)); ob_start(); imagepng($image); echo json_encode(base64_encode(ob_get_clean()));''')
for locale in ['de_DE', 'en_US']:
    lang = locale[:2]
    host = f'/fieldhost?actor=3101&tenant=31&locale={locale}&image=/media/images/pumpe.png'
    for width in [1280, 390]:
        # The fields as cards: a picture with its name, the logo of its folder, empty fields.
        result = drive(f'fields-{lang}', host, width, [['wait', '#image + .dw-media-card .dw-media-card__name', 'image'], ['wait', '#logo + .dw-media-card .dw-media-card__name', 'logo'],
                                                         ['wait', '#download + .dw-media-card [data-media-empty]', 'empty'], ['eval', 'd.getElementById("image").offsetWidth', 'hidden'],
                                                         ['eval', 'd.querySelector("#download + .dw-media-card [data-media-clear]").offsetWidth + d.querySelector("#gallery + .dw-media-card [data-media-clear]").offsetWidth', 'clear']], shot=True)
        check(result['image'] == 'pumpe' and result['logo'] == 'logo' and result['empty'] in ('Nichts ausgewählt', 'Nothing chosen') and result['hidden'] <= 1 and result['clear'] == 0, f'Cards {lang} {width}: {result}')
        # The dialog of the picture field.
        result = drive(f'dialog-{lang}', host, width, [['click', '#image + .dw-media-card [data-media-open]'], ['wait', '#dw-media-dialog [data-media-choose]'],
                                                         ['eval', 'd.querySelectorAll("#dw-media-dialog [data-media-choose]").length', 'tiles'], ['eval', 'd.querySelector("#dw-media-dialog h3").textContent', 'heading']], shot=True)
        check(result['tiles'] >= 2 and result['heading'] in ('Datei auswählen', 'Choose a file'), f'Dialog {lang} {width}: {result}')
    # Choosing another picture is saved by the form at once; removing saves the empty value.
    before = len(autosaved())
    result = drive(f'choose-{lang}', host, 1280, [['click', '#image + .dw-media-card [data-media-open]'], ['set', '#dw-media-dialog [name=folder]', 'header'],
                                                    ['click', '#dw-media-dialog [data-media-choose*="logo.png"]'], ['until', '#image + .dw-media-card .dw-media-card__name', 'logo'], ['wait', '#image + .dw-media-card .dw-media-card__name', 'name'], ['value', '#image', 'value'],
                                                    ['eval', '!!d.querySelector("#dw-media-dialog[aria-hidden=false]")', 'open']])
    saved = autosaved()[before:]
    check(result['value'] == '/media/header/logo.png' and result['name'] == 'logo' and not result['open'], f'Chosen and dialog closed: {result}')
    check(any(entry['id'] == 801 and entry['post'].get('image') == '/media/header/logo.png' for entry in saved), f'The form saved the choice: {saved}')
    before = len(autosaved())
    result = drive(f'remove-{lang}', host, 1280, [['click', '#image + .dw-media-card [data-media-clear]'], ['wait', '#image + .dw-media-card [data-media-empty]:not([hidden])'], ['value', '#image', 'value']])
    check(result['value'] == '' and any(entry['post'].get('image') == '' for entry in autosaved()[before:]), f'Removed and saved: {result}')
# Uploading in the dialog chooses the new picture at once.
result = drive('upload', '/fieldhost?actor=3101&tenant=31&image=', 1280, [['click', '#image + .dw-media-card [data-media-open]'], ['wait', '#dw-media-dialog [data-media-files]'],
                                                                         ['file', '#dw-media-dialog [data-media-files]', 'Grünes Bild.png', new_png, 'image/png'],
                                                                         ['until', '#image + .dw-media-card .dw-media-card__name', 'Gruenes Bild'], ['value', '#image', 'value']])
check(result['value'] == '/media/website/Gruenes-Bild.png' and (media/'website/Gruenes-Bild.png').exists(), f'Uploaded and chosen: {result}')
# Several pictures in one field, in the order chosen; one taken out again.
result = drive('gallery', '/fieldhost?actor=3101&tenant=31', 1280, [['click', '#gallery + .dw-media-card [data-media-open]'], ['set', '#dw-media-dialog [name=folder]', 'gallery'],
                                                                    ['click', '#dw-media-dialog [data-media-choose*="bild-45.png"]'], ['click', '#dw-media-dialog [data-media-choose*="bild-44.png"]'],
                                                                    ['wait', '#dw-media-dialog [data-media-apply]:not([disabled])', 'apply'], ['click', '#dw-media-dialog [data-media-apply]'],
                                                                    ['wait', '#gallery + .dw-media-card [data-media-remove="0"]'], ['value', '#gallery', 'chosen'], ['click', '#gallery + .dw-media-card [data-media-remove="0"]'],
                                                                    ['value', '#gallery', 'left']], shot=True)
check(result['apply'] == '2 übernehmen' and result['chosen'] == '/media/gallery/bild-45.png\n/media/gallery/bild-44.png' and result['left'] == '/media/gallery/bild-44.png', f'Several pictures: {result}')
# A value whose file is gone shows so and can be changed.
for locale in ['de_DE', 'en_US']:
    result = drive(f'unavailable-{locale[:2]}', f'/fieldhost?actor=3101&tenant=31&locale={locale}&image=/media/website/Datenblatt-KW-90.pdf', 390,
                   [['wait', '#image + .dw-media-card .is-unavailable .dw-media-card__name', 'name']], shot=True)
    check(result['name'] in ('Nicht verfügbar', 'Not available'), f'Unavailable value: {result}')
# Publishing a document from the dialog of a file field, with the decision.
result = drive('publish', '/fieldhost?actor=3101&tenant=31', 1280, [['click', '#download + .dw-media-card [data-media-open]'], ['click', '#dw-media-dialog [data-media-source="documents"]'],
                                                                    ['set', '#dw-media-dialog input[name=q]', 'Datenblatt'], ['submit', '#dw-media-dialog form[data-media-browse]'],
                                                                    ['click', f'#dw-media-dialog [data-media-document="{documents[0]}"]'], ['check', '#dw-media-dialog [name=confirm]'],
                                                                    ['submit', '#dw-media-dialog form[data-media-change]'], ['until', '#download + .dw-media-card .dw-media-card__name', 'Datenblatt KW 90'], ['value', '#download', 'value']])
check(result['value'] == '/media/website/Datenblatt-KW-90.pdf' and (media/'website/Datenblatt-KW-90.pdf').exists(), f'Published and chosen: {result}')
drive('publish-confirm', '/fieldhost?actor=3101&tenant=31', 390, [['click', '#download + .dw-media-card [data-media-open]'], ['click', '#dw-media-dialog [data-media-source="documents"]'],
                                                                   ['set', '#dw-media-dialog input[name=q]', 'Datenblatt'], ['submit', '#dw-media-dialog form[data-media-browse]'],
                                                                   ['click', f'#dw-media-dialog [data-media-document="{documents[0]}"]'], ['wait', '#dw-media-dialog [name=confirm]']], shot=True)
print(f'PASS: {checks} public media HTTP, rights, delivery and browser checks; screenshots in {shots}')
