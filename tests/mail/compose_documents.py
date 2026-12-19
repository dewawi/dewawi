"""Documents of the tenant's store ("Unterlagen") attached in the email editor, over loopback HTTP with the real ACL and CSRF
plugins, the local test SMTP server and headless Chromium in German and English at 1280/390 px with screenshots. The
author finds documents by manufacturer, item number, term, folder and package in the language of the answer, sees why
one cannot be attached (not released, not a mail format, too large together), attaches several at once (all or none,
never twice, names kept apart) and removes one without touching the central original. Right before the handoff every
document is checked again: revoked, revoked and given back at once, superseded by a newer version, its validity ended
by a day change and changed bytes each stop the send with the draft (recipients, sender, text, own files) kept, and the
author renews or removes it; no other version is ever sent by itself. The received MIME holds exactly the attached
bytes; a send again from the history keeps the reference and is checked again. Refused: readers without the right, GET
of changes, no token, other tenants. Synthetic data only; nothing reaches a network."""
from pathlib import Path
import base64
import html
import http.cookiejar
import json
import os
import re
import socket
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
smtp = json.loads((work/'smtp-fixture.json').read_text())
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


def control(request):
    with socket.create_connection(('127.0.0.1', smtp['control']), timeout=10) as connection:
        connection.sendall((json.dumps(request) + '\n').encode())
        return json.loads(connection.makefile().readline())


def received():
    return [dict(message, raw=base64.b64decode(message['data'])) for message in control({'op': 'state'})['messages']]


# Tenant 25: 6502 administrates it and its documents; 6501 sends from "Vertrieb" and may read documents; 6503 sends from it
# without that permission (only the earlier company knowledge released for everyone with email); 6505 reads documents
# without a sender. Tenant 26: 6504 sends there and reads its documents, 6506 administrates it.
account = smtp['accounts']['documents']
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
$day = static fn(int $days) => gmdate('Y-m-d', time() + 86400 * $days);
foreach ([25, 26] as $client) $db->query('INSERT IGNORE INTO client (id, parentid, company, activated) VALUES (?, 0, ?, 1)', [$client, 'Tenant ' . $client]);
$db->query('INSERT IGNORE INTO email_suppression_state (id, version) VALUES (1, 1)');
foreach ([6501 => [25, 0], 6502 => [25, 1], 6503 => [25, 0], 6505 => [25, 0], 6504 => [26, 0], 6506 => [26, 1]] as $user => [$client, $admin]) {
	$db->insert('user', ['id' => $user, 'name' => 'Person ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => 0]);
}
$boxes = [];
foreach ([25 => 'vertrieb@docs-flow.test', 26 => 'verkauf@docs-other.test'] as $client => $address) {
	$db->insert('mailbox', ['clientid' => $client, 'name' => $client === 25 ? 'Vertrieb' : 'Verkauf', 'address' => $address, 'type' => 'shared', 'aimode' => 'off', 'created' => $now, 'sendmode' => 'own',
		'sendaddress' => $address, 'sendername' => $client === 25 ? 'Vertrieb Docs' : 'Verkauf Docs', 'sendsignature' => '<p>Ihr Vertrieb</p>', 'smtphost' => 'mail.test', 'smtpport' => SMTP_PORT, 'smtpsecure' => 'ssl',
		'smtpauth' => 1, 'smtpuser' => SMTP_USER, 'imaphost' => 'mail.test', 'imapport' => 993, 'imapsecurity' => 'tls', 'imapuser' => $address, 'credentialsource' => 'imap', 'syncenabled' => 1, 'syncstatus' => 'ok',
		'lastsuccess' => $now, 'foldersync' => $now]);
	$boxes[$client] = (int)$db->lastInsertId();
	$db->update('mailbox', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'mailbox', $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$boxes[$client]]), SMTP_PASSWORD)], ['id = ?' => $boxes[$client]]);
}
foreach ([6501 => 25, 6503 => 25, 6504 => 26] as $user => $client) $db->insert('mailboxuser', ['clientid' => $client, 'mailboxid' => $boxes[$client], 'userid' => $user, 'canwork' => 1, 'cansend' => 1, 'created' => $now]);
foreach ([6501 => 25, 6505 => 25, 6504 => 26] as $user => $client) $db->insert('permission', ['userid' => $user, 'clientid' => $client, 'default' => json_encode(['documents' => ['view']]), 'created' => $now]);
$db->insert('mailfolder', ['clientid' => 25, 'mailboxid' => $boxes[25], 'name' => 'INBOX', 'role' => 'inbox', 'pathdelimiter' => '/', 'uidvalidity' => 7, 'uidnext' => 900, 'servercount' => 1, 'pendingcount' => 0,
	'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
$raw = "From: Einkauf Ost <einkauf@kunde-docs.test>\r\nTo: <vertrieb@docs-flow.test>\r\nCc: <technik@kunde-docs.test>\r\nSubject: Anfrage K40\r\nMessage-ID: <docs-k40@kunde-docs.test>\r\nDate: "
	. gmdate('D, d M Y H:i:s +0000', time() - 3600) . "\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nBitte senden Sie uns das Datenblatt zu DEMO-40-B.\r\n";
$request = (new Mail_Service_Import($db))->import(25, $boxes[25], $raw, ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => 801, 'arrival' => true, 'seen' => false])['id'];

// The documents: two manufacturers with a "Datenblatt.pdf" each, the K40 sheet in versions 1 (B-09) and 2 (B-26) in German
// and in English, a service note as text (not a mail format), an internal price list (not released for sending), two
// large catalogues (too large together), a document of the earlier knowledge and one of the other tenant.
mailActor(6502, 25, 1);
$m = new Application_Service_Documents($db, 25, 6502);
$makers = $m->createFolder(null, 'Hersteller');
$kaltwerk = $m->createFolder($makers, 'Kaltwerk');
$nord = $m->createFolder($makers, 'Nordkälte');
$intern = $m->createFolder(null, 'Intern');
$m->folderRules($makers, ['readers' => 'staff', 'answers' => '1', 'external' => '0', 'send' => '1']);
$m->folderRules($intern, ['readers' => 'staff', 'answers' => '0', 'external' => '', 'send' => '0']);
$sheet = static fn(string $maker, string $item, int $version, string $kit, string $language = 'de') => TestDocuments::pdf([($language === 'de' ? 'DATENBLATT' : 'DATASHEET') . " $maker K40 · VERSION $version\nArtikel $item\n"
	. ($language === 'de' ? 'Montagesatz' : 'Mounting kit') . " $kit\nSynthetische Testunterlage"]);
$set = static function (int $file, string $language, string $label, ?string $from, ?string $until = null) use ($db): void {
	$db->update('libraryversion', ['language' => $language, 'label' => $label, 'validfrom' => $from, 'validuntil' => $until], ['id = ?' => $file]);
};
$v1 = $m->add('Datenblatt.pdf', 'application/pdf', $sheet('Kaltwerk', 'DEMO-40-B', 1, 'B-09'), 'pdf', $kaltwerk);
$en = $m->add('Datenblatt.pdf', 'application/pdf', $sheet('Kaltwerk', 'DEMO-40-B', 2, 'B-26', 'en'), 'pdf', $kaltwerk);
$v2 = $m->add('Datenblatt.pdf', 'application/pdf', $sheet('Kaltwerk', 'DEMO-40-B', 2, 'B-26'), 'pdf', $kaltwerk);
$set($v1['id'], 'de', '1', $day(-200));
$set($en['id'], 'en', '2', $day(-10));
$set($v2['id'], 'de', '2', $day(-10));
$m->details([$v2['knowledge']], ['title' => 'Datenblatt K40', 'manufacturer' => 'Kaltwerk', 'model' => 'K40', 'itemnumber' => 'DEMO-40-B', 'doctype' => 'datasheet'], true);
$nordSheet = $m->add('Datenblatt.pdf', 'application/pdf', $sheet('Nordkälte', 'DEMO-20-N', 1, 'N-11'), 'pdf', $nord);
$set($nordSheet['id'], 'de', '1', $day(-30));
$m->details([$nordSheet['knowledge']], ['title' => 'Datenblatt N20', 'manufacturer' => 'Nordkälte', 'model' => 'N20', 'itemnumber' => 'DEMO-20-N', 'doctype' => 'datasheet'], true);
$note = $m->add('Servicehinweis.txt', 'text/plain', "Servicehinweis K40\nNur für den Kundendienst: Wartung jährlich, Artikel DEMO-40-B.\nSynthetische Testunterlage, keine echten Daten.", 'text', $kaltwerk);
$set($note['id'], 'de', '1', null);
$prices = $m->add('Preisliste.pdf', 'application/pdf', TestDocuments::pdf(["PREISLISTE INTERN K40\nArtikel DEMO-40-B 4.711,00 EUR\nNur intern"]), 'pdf', $intern);
$set($prices['id'], 'de', '2026', null);
$m->details([$prices['knowledge']], ['manufacturer' => 'Kaltwerk', 'itemnumber' => 'DEMO-40-B', 'doctype' => 'pricelist'], true);
$big = [];
foreach (['A', 'B'] as $part) {
	$bytes = "%PDF-1.4\n" . str_repeat('% Katalog ' . $part . " Fuellung fuer die Groessenpruefung\n", 180000) . "%%EOF\n";
	$big[] = $m->add("Katalog $part.pdf", 'application/pdf', $bytes, 'pdf', $kaltwerk)['id'];
	$set(end($big), 'de', '1', null);
}
$legacy = $m->add('Altkatalog.pdf', 'application/pdf', TestDocuments::pdf(["ALTKATALOG\nArtikel DEMO-10-X"]), 'pdf', null);
$db->update('librarydocument', ['readers' => 'email', 'send' => 1], ['id = ?' => $legacy['knowledge']]);
$set($legacy['id'], 'de', '1', null);
$package = (new Application_Service_DocumentPackages($db, $m))->create('K40 Angebot', [$v2['knowledge'], $nordSheet['knowledge'], $prices['knowledge']]);
mailActor(6506, 26, 1);
$other = (new Application_Service_Documents($db, 26, 6506));
$foreignFolder = $other->createFolder(null, 'Fremd');
$other->folderRules($foreignFolder, ['readers' => 'staff', 'answers' => '1', 'external' => '0', 'send' => '1']);
$foreign = $other->add('Datenblatt.pdf', 'application/pdf', $sheet('Fremdwerk', 'DEMO-99-F', 1, 'F-01'), 'pdf', $foreignFolder);
$set($foreign['id'], 'de', '1', null);
echo json_encode(['box' => $boxes[25], 'request' => $request, 'folders' => ['makers' => $makers, 'kaltwerk' => $kaltwerk, 'nord' => $nord, 'intern' => $intern], 'package' => $package,
	'v1' => $v1['id'], 'v2' => $v2['id'], 'en' => $en['id'], 'sheet' => $v2['knowledge'], 'nord' => $nordSheet['id'], 'note' => $note['id'], 'prices' => $prices['id'], 'big' => $big,
	'legacy' => $legacy['id'], 'foreign' => $foreign['id'], 'v2bytes' => base64_encode($m->file($v2['id'])['content'])]);
'''.replace('SMTP_PORT', str(smtp['port'])).replace('SMTP_USER', json.dumps(account['user'])).replace('SMTP_PASSWORD', "base64_decode('" + base64.b64encode(account['password'].encode()).decode() + "')"))
BOX, REQUEST, F, PACKAGE = seed['box'], seed['request'], seed['folders'], seed['package']
V1, V2, EN, SHEET, NORD, NOTE, PRICES, BIG, LEGACY, FOREIGN = (seed[k] for k in ['v1', 'v2', 'en', 'sheet', 'nord', 'note', 'prices', 'big', 'legacy', 'foreign'])
V2_BYTES = base64.b64decode(seed['v2bytes'])


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Session:
    def __init__(self, actor, tenant=25, locale='de_DE', start='/mail/index'):
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        status, body, _ = self.get(f'{start}?actor={actor}&tenant={tenant}&locale={locale}')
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

    def post(self, path, fields, token=True, headers=None):
        fields = list(fields.items()) if isinstance(fields, dict) else list(fields)
        if token:
            fields.append(('_csrf', self.token))
        return self.open(path, urllib.parse.urlencode(fields).encode(), dict({'Content-Type': 'application/x-www-form-urlencoded'}, **(headers or {})))

    def json(self, query):
        status, body, headers = self.get('/mail/compose/documents?' + urllib.parse.urlencode(query))
        try:
            return status, json.loads(body), headers
        except ValueError:
            return status, body, headers


def editor(body):
    """The editor form's fields as the browser would post them (hidden fields, inputs, the body)."""
    form = re.search(r'<form class="dw-mail-compose"(.*?)</form>', body, re.S).group(1)
    fields = [(n, html.unescape(v)) for n, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', form)]
    fields += [(n, html.unescape(v)) for n, v in re.findall(r'<input class="dw-input" id="[^"]+" name="([^"]+)"[^>]*? value="([^"]*)"', form)]
    fields += [('body', html.unescape(re.search(r'<textarea class="editor" id="mail-body" name="body"[^>]*>(.*?)</textarea>', form, re.S).group(1)))]
    return fields


def replace(fields, **values):
    return [(n, values.pop(n) if n in values else v) for n, v in fields] + list(values.items())


def one(sql):
    return php(f'echo json_encode($db->fetchOne({json.dumps(sql)}));')


def rows(sql):
    return php(f'echo json_encode($db->fetchAll({json.dumps(sql)}));')


def files(draft):
    return rows(f'SELECT id, filename, size, path, mailattachmentid, knowledgefileid, knowledgerevision FROM maildraftfile WHERE draftid = {draft} ORDER BY id')


def central(file_id):
    """The stored original of a version: present and unchanged."""
    return php(f'''$row = $db->fetchRow('SELECT clientid, sha256, size FROM libraryversion WHERE id = {file_id}');
echo json_encode(DEEC_Storage::state(Application_Service_DocumentStorage::place((int)$row['clientid'], $row['sha256']), (int)$row['size'], $row['sha256']) === 'ok');''')


def location(response):
    return response[2].get('Location', '')


def edit(session, draft, notice=None):
    status, page, _ = session.get(f'/mail/compose/edit/id/{draft}' + (f'?notice={notice}' if notice else ''))
    return page, editor(page)


writer, manager, mailonly, docsonly, foreign = Session(6501), Session(6502), Session(6503), Session(6505, start='/documents'), Session(6504, 26)
control({'op': 'reset'})

# --- Offered at every kind of message -------------------------------------------------------------------------------------
for kind in ['', f'?kind=reply&source={REQUEST}', f'?kind=replyall&source={REQUEST}', f'?kind=forward&source={REQUEST}']:
    status, page, _ = writer.get('/mail/compose/edit' + kind)
    check(status == 200 and 'data-mail-docs="/mail/compose/documents"' in page and '>Aus Unterlagen</summary>' in page and 'data-mail-file' in page and 'data-language="de"' in page,
          'Beside the upload at new, reply, reply to all and forward: ' + kind)
status, page, _ = Session(6501, locale='en_US').get('/mail/compose/edit')
check('>From documents</summary>' in page and 'data-language="en"' in page, 'English editor, English documents proposed')
check('data-mail-docs=' in mailonly.get('/mail/compose/edit')[1], 'Also for the earlier company knowledge of the mailbox')

# --- The choice (JSON, GET only) ------------------------------------------------------------------------------------------
status, answer, _ = writer.json({'language': 'de'})
check(status == 200 and [f['name'] for f in answer['folders']] == ['Hersteller', 'Intern'] and [p['name'] for p in answer['packages']] == ['K40 Angebot'] and answer['items'] == [], 'Start: folders and packages: ' + str(answer))
status, answer, _ = writer.json({'language': 'de', 'folder': F['makers']})
check([f['name'] for f in answer['folders']] == ['Kaltwerk', 'Nordkälte'] and [p['name'] for p in answer['path']] == ['Hersteller'], 'Into a folder: ' + str(answer['folders']))
status, answer, _ = writer.json({'language': 'de', 'folder': F['kaltwerk']})
items = {item['title']: item for item in answer['items']}
sheet = items['Datenblatt K40']['versions']
check(len(sheet) == 1 and sheet[0]['id'] == V2 and sheet[0]['label'] == '2' and sheet[0]['language'] == 'DE' and sheet[0]['attachable'] and sheet[0]['filename'] == 'Datenblatt.pdf'
      and items['Datenblatt K40']['details'] == 'Kaltwerk · K40 · DEMO-40-B' and items['Datenblatt K40']['place'] == 'Hersteller › Kaltwerk', 'The valid version 2 in German, not version 1: ' + str(items['Datenblatt K40']))
note = [item for item in answer['items'] if item['versions'] and item['versions'][0]['id'] == NOTE][0]['versions'][0]
check(not note['attachable'] and note['state'] == 'type' and note['text'], 'A text file is stored but not sent: ' + str(note))
english = [version for item in writer.json({'language': 'en', 'folder': F['kaltwerk']})[1]['items'] if item['title'] == 'Datenblatt K40' for version in item['versions']]
check([(v['id'], v['language']) for v in english] == [(EN, 'EN')], 'English answer, English version: ' + str(english))
status, answer, _ = writer.json({'language': 'de', 'q': 'DEMO-40-B'})
found = {version['id']: version for item in answer['items'] for version in item['versions']}
check(V2 in found and PRICES in found and not found[PRICES]['attachable'] and found[PRICES]['state'] == 'blocked' and 'freigegeben' in found[PRICES]['text'] and NORD not in found and V1 not in found,
      'Item number: the sheet and the internal price list, the latter explained: ' + str(found))
status, answer, _ = writer.json({'language': 'de', 'q': 'Nordkälte'})
check([version['id'] for item in answer['items'] for version in item['versions']] == [NORD], 'Manufacturer: ' + str(answer['items']))
status, answer, _ = writer.json({'language': 'de', 'package': PACKAGE})
check(answer['title'] == 'K40 Angebot' and sorted(version['id'] for item in answer['items'] for version in item['versions']) == sorted([V2, NORD, PRICES]), 'Package: ' + str(answer))
check(writer.json({'language': 'de', 'q': 'Fremdwerk'})[1]['items'] == [] and [v['id'] for i in writer.json({'language': 'de', 'q': 'Altkatalog'})[1]['items'] for v in i['versions']] == [LEGACY],
      'Nothing of the other tenant; the earlier knowledge for everyone with email')
status, answer, _ = mailonly.json({'language': 'de'})
check(status == 200 and answer['folders'] == [] and answer['packages'] == [] and mailonly.json({'language': 'de', 'q': 'Datenblatt'})[1]['items'] == []
      and [v['id'] for i in mailonly.json({'language': 'de', 'q': 'Altkatalog'})[1]['items'] for v in i['versions']] == [LEGACY] and mailonly.json({'package': PACKAGE})[0] == 404,
      'The earlier knowledge only by search, no folders or packages')
check(docsonly.json({'q': 'Datenblatt'})[0] == 403 and docsonly.get('/mail/compose/edit')[0] == 403, 'Reading documents without a sender: no editor, no choice')
check(foreign.json({'language': 'de', 'q': 'Datenblatt'})[1]['items'][0]['versions'][0]['id'] == FOREIGN and len(foreign.json({'language': 'de', 'q': 'Datenblatt'})[1]['items']) == 1, 'Another tenant sees its own only')
status, _, headers = writer.post('/mail/compose/documents', {'q': 'x'})
check(status == 405 and headers.get('Allow') == 'GET, HEAD', 'Only GET for the choice')
for action in ['attach', 'renew']:
    status, _, headers = writer.get(f'/mail/compose/{action}')
    check(status == 405 and headers.get('Allow') == 'POST', 'GET refused: ' + action)

# --- Attaching ------------------------------------------------------------------------------------------------------------
status, page, _ = writer.get(f'/mail/compose/edit?identity=mailbox:{BOX}')
fields = replace(editor(page), recipients='einkauf@kunde-docs.test', cc='technik@kunde-docs.test', bcc='chef@docs-flow.test', subject='Datenblatt K40', body='<p>Guten Tag, anbei das Datenblatt.</p>')
drafts = lambda: int(one("SELECT COUNT(*) FROM maildraft WHERE clientid = 25 AND userid = 6501"))
status = writer.post('/mail/compose/attach', [f for f in fields if f[0] != '_csrf'] + [('documents[]', str(V2))], token=False)[0]
check(status == 403 and drafts() == 0, f'No token: nothing stored ({status}, {drafts()})')
response = writer.post('/mail/compose/attach', fields + [('documents[]', str(V2)), ('documents[]', str(NORD))])
match = re.fullmatch(r'/mail/compose/edit/id/([0-9]+)\?notice=attached', location(response))
check(response[0] == 302 and match, 'Attached in one step from a new message: ' + location(response))
DRAFT = int(match.group(1))
attached = files(DRAFT)
check([(f['filename'], f['knowledgefileid'], f['path']) for f in attached] == [('Datenblatt.pdf', str(V2), None), ('Datenblatt (Nordkälte N20).pdf', str(NORD), None)]
      and attached[0]['size'] == str(len(V2_BYTES)) and attached[0]['knowledgerevision'] is not None, 'References, no copies; the second "Datenblatt.pdf" named by its manufacturer: ' + str(attached))
check(rows(f'SELECT subject, recipients, cc, bcc FROM maildraft WHERE id = {DRAFT}')[0] == {'subject': 'Datenblatt K40', 'recipients': 'einkauf@kunde-docs.test', 'cc': 'technik@kunde-docs.test', 'bcc': 'chef@docs-flow.test'},
      'The typed input was stored with them')
check(writer.post('/mail/compose/attach', fields + [('documents[]', str(V2))])[0] == 302 and len(files(DRAFT)) == 2 and drafts() == 1, 'The same new editor submitted twice: one draft, no second copy')
page, fields = edit(writer, DRAFT, 'attached')
row = re.search(r'<li data-mail-document="%d" data-state="ok">(.*?)</li>' % V2, page, re.S)
check(row and 'Datenblatt.pdf' in row.group(1) and 'aus Unterlagen · Fassung 2 · DE' in row.group(1) and 'name="remove"' in row.group(1) and 'Unterlagen angehängt' in page
      and re.search(r'2 von 20 Dateien · [0-9,.]+ \S+ von [0-9,.]+ \S+<', page) and f'data-attached="[{V2},{NORD}]"' in html.unescape(page).replace('&quot;', '"'),
      'Listed with origin, version, language, size and the total: ' + (row.group(1) if row else page[:300]))
revision = dict(fields)['revision']
check(writer.post('/mail/compose/attach', replace(fields, revision=str(int(revision) - 1)) + [('documents[]', str(V1))])[0] == 302 and len(files(DRAFT)) == 2, 'A stale window attaches nothing')
check(writer.post('/mail/compose/attach', fields + [('documents[]', str(V2))])[0] == 302 and len(files(DRAFT)) == 2 and dict(edit(writer, DRAFT)[1])['revision'] == revision, 'Again the same version: nothing new, no new revision')
for chosen, key in [([PRICES], 'BLOCKED'), ([NOTE], 'TYPE'), ([NORD, FOREIGN], 'GONE'), (BIG, 'TOO_LARGE'), ([V1], 'SUPERSEDED'), ([NORD, PRICES], 'BLOCKED')]:
    page, fields = edit(writer, DRAFT)
    response = writer.post('/mail/compose/attach', fields + [('documents[]', str(i)) for i in chosen])
    check(re.search(r'error=MAIL_COMPOSE_(DOCUMENT_|ATTACHMENTS_)?' + key, location(response)) and len(files(DRAFT)) == 2, f'Refused, nothing attached ({key}): ' + location(response))
page, fields = edit(writer, DRAFT)
check(writer.post('/mail/compose/attach', fields + [('documents[]', 'x')])[0] == 302 and len(files(DRAFT)) == 2 and writer.post('/mail/compose/attach', fields)[0] == 302, 'Nonsense and nothing chosen: nothing')
# Removing a document from the draft never touches the central original.
nord_row = [f['id'] for f in files(DRAFT) if f['knowledgefileid'] == str(NORD)][0]
check(writer.post('/mail/compose/unfile', fields + [('remove', nord_row)])[0] == 302 and [f['knowledgefileid'] for f in files(DRAFT)] == [str(V2)] and central(NORD)
      and one(f'SELECT COUNT(*) FROM libraryversion WHERE id = {NORD} AND withdrawn IS NULL') == '1', 'Removed from the draft, the original stays')
# An uploaded file of the author's own beside it.
pdf = b'%PDF-1.4\n% eigene Anlage\n%%EOF\n'
boundary = 'docs' + os.urandom(6).hex()
page, fields = edit(writer, DRAFT)
body = b''.join(f'--{boundary}\r\nContent-Disposition: form-data; name="{n}"\r\n\r\n{v}\r\n'.encode() for n, v in fields + [('_csrf', writer.token)])
body += f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="Angebot.pdf"\r\nContent-Type: application/pdf\r\n\r\n'.encode() + pdf + f'\r\n--{boundary}--\r\n'.encode()
check('notice=uploaded' in location(writer.open('/mail/compose/upload', body, {'Content-Type': f'multipart/form-data; boundary={boundary}'})) and len(files(DRAFT)) == 2, 'Own file uploaded')

# --- Checked again right before the handoff ---------------------------------------------------------------------------------
def send(label):
    page, fields = edit(writer, DRAFT)
    before = len(received())
    response = writer.post('/mail/compose/send', fields)
    return response, len(received()) - before, page


def kept():
    draft = rows(f'SELECT state, subject, recipients, cc, bcc, mailboxid, body FROM maildraft WHERE id = {DRAFT}')[0]
    return draft['state'] == 'open' and draft['subject'] == 'Datenblatt K40' and draft['bcc'] == 'chef@docs-flow.test' and draft['mailboxid'] == str(BOX) and draft['body'] == '<p>Guten Tag, anbei das Datenblatt.</p>' \
        and [f['filename'] for f in files(DRAFT)] == ['Datenblatt.pdf', 'Angebot.pdf']


def state():
    return re.search(r'data-mail-document="[0-9]+" data-state="([a-z]+)"', edit(writer, DRAFT)[0]).group(1)


rules = lambda send: php(f"mailActor(6502, 25, 1); echo json_encode((new Application_Service_Documents($db, 25, 6502))->folderRules({F['makers']}, ['readers' => 'staff', 'answers' => '1', 'external' => '0', 'send' => '{send}']));")
# 1. Revoked.
rules('0')
response, sent, _ = send('revoked')
check('error=MAIL_COMPOSE_DOCUMENT_CHECK' in location(response) and sent == 0 and kept() and state() == 'blocked', 'Revoked: nothing sent, draft kept: ' + location(response))
page = edit(writer, DRAFT)[0]
check('Nicht zum Versand freigegeben' in page and 'formaction="/mail/compose/renew"' not in page, 'Explained, only removal offered')
# 2. Given back at once: the decision changed meanwhile; the author confirms after looking.
rules('1')
response, sent, page = send('regranted')
check('error=MAIL_COMPOSE_DOCUMENT_CHECK' in location(response) and sent == 0 and kept() and state() == 'changed', 'Revoked and given back: still checked by the author first')
page, fields = edit(writer, DRAFT)
row = re.search(r'name="renew" value="([0-9]+)"[^>]*>([^<]+)</button>', page)
check(row and row.group(2) == 'Geprüft, behalten', 'Renew offered: ' + str(row and row.group(2)))
check(writer.post('/mail/compose/renew', [f for f in fields if f[0] != '_csrf'] + [('renew', row.group(1))], token=False)[0] == 403 and state() == 'changed', 'Renew needs the token')
check('notice=renewed' in location(writer.post('/mail/compose/renew', fields + [('renew', row.group(1))])) and state() == 'ok' and kept(), 'Confirmed: sendable again')
# 3. Superseded: a newer version valid from tomorrow changes nothing today; once the day comes it replaces the attached one,
# and only the author's choice brings it in.
v3 = php(f'''mailActor(6502, 25, 1); $m = new Application_Service_Documents($db, 25, 6502);
$v3 = $m->add('Datenblatt.pdf', 'application/pdf', TestDocuments::pdf(["DATENBLATT Kaltwerk K40 · VERSION 3\\nArtikel DEMO-40-B\\nMontagesatz B-26 (neue Ausführung)"]), 'pdf', {F['kaltwerk']});
$db->update('libraryversion', ['language' => 'de', 'label' => '3', 'validfrom' => gmdate('Y-m-d', time() + 86400)], ['id = ?' => $v3['id']]);
echo json_encode($v3['id']);''')
check(state() == 'ok', 'A future version replaces nothing today')
php(f"$db->update('libraryversion', ['validfrom' => gmdate('Y-m-d')], ['id = ?' => {v3}]); echo 'null';")
response, sent, _ = send('superseded')
page, fields = edit(writer, DRAFT)
row = re.search(r'name="renew" value="([0-9]+)"[^>]*>([^<]+)</button>', page)
check('error=MAIL_COMPOSE_DOCUMENT_CHECK' in location(response) and sent == 0 and kept() and state() == 'superseded' and row and row.group(2) == 'Fassung 3 verwenden'
      and [f['knowledgefileid'] for f in files(DRAFT)][0] == str(V2), 'Superseded: not sent, never replaced by itself, the newer version offered')
check('notice=renewed' in location(writer.post('/mail/compose/renew', fields + [('renew', row.group(1))])) and [f['knowledgefileid'] for f in files(DRAFT)][0] == str(v3) and state() == 'ok' and kept(),
      'Replaced by the author: version 3')
# 4. Its validity ended (a day change).
php(f"$db->update('libraryversion', ['validuntil' => gmdate('Y-m-d', time() - 86400)], ['id = ?' => {v3}]); echo 'null';")
response, sent, _ = send('expired')
check('error=MAIL_COMPOSE_DOCUMENT_CHECK' in location(response) and sent == 0 and kept() and state() in ('invalid', 'superseded'), 'Validity ended: not sent: ' + state())
php(f"$db->update('libraryversion', ['validuntil' => null], ['id = ?' => {v3}]); echo 'null';")
# 5. The stored bytes changed or are gone: never sent. An intact copy at the older place below files/mail never stands in
# for a damaged file in the protected library.
path, older = [work/p for p in php(f"$row = $db->fetchRow('SELECT clientid, sha256 FROM libraryversion WHERE id = {v3}'); $c = (int)$row['clientid'];"
                                    " echo json_encode([Application_Service_DocumentStorage::place($c, $row['sha256']), Application_Service_DocumentStorage::old($c, $row['sha256'])]);")]
original = path.read_bytes()
if older != path:
    older.parent.mkdir(parents=True, exist_ok=True)
    older.write_bytes(original)
path.write_bytes(original[:-1] + bytes([original[-1] ^ 1]))
response, sent, _ = send('defect')
check('error=MAIL_COMPOSE_DOCUMENT_CHECK' in location(response) and sent == 0 and kept(), 'Changed bytes: not sent' + (', an intact older copy does not stand in' if older != path else ''))
if older != path:
    older.unlink()
path.unlink()
response, sent, _ = send('missing')
check('error=MAIL_COMPOSE_DOCUMENT_CHECK' in location(response) and sent == 0 and kept(), 'File gone: not sent')
path.write_bytes(original)
# The other tenant cannot attach this tenant's version to its own draft.
status, page, _ = foreign.get('/mail/compose/edit')
response = foreign.post('/mail/compose/attach', replace(editor(page), recipients='x@kunde-docs.test', subject='Fremd') + [('documents[]', str(v3))])
check('error=MAIL_COMPOSE_DOCUMENT_GONE' in location(response) and one(f'SELECT COUNT(*) FROM maildraftfile WHERE knowledgefileid = {v3} AND clientid = 26') == '0', 'Another tenant: as if missing')

# --- Sent: exactly these bytes, once ------------------------------------------------------------------------------------------
V3_BYTES = original
response, sent, page = send('ok')
outcome = location(response)
check(re.fullmatch(r'/mail/compose/view/id/[0-9]+', outcome) and sent == 1, 'Sent: ' + outcome)
check(writer.post('/mail/compose/send', editor(page))[0] == 302 and len(received()) == 1, 'A second submit sends nothing more')
message = received()[0]
raw = message['raw'].decode().replace('\r\n', '\n')
flat = raw.replace('\n', '')
check(message['to'] == ['einkauf@kunde-docs.test', 'technik@kunde-docs.test', 'chef@docs-flow.test'] and 'filename="Datenblatt.pdf"' in raw.replace('filename=Datenblatt.pdf', 'filename="Datenblatt.pdf"')
      and base64.b64encode(V3_BYTES).decode() in flat and base64.b64encode(pdf).decode() in flat and base64.b64encode(V2_BYTES).decode() not in flat and 'Content-Type: application/pdf' in raw
      and not re.search(r'^Bcc:', raw, re.M | re.I), 'Received: the renewed version 3 and the own file, never version 2')
check(central(v3) and central(V2) and one(f'SELECT COUNT(*) FROM maildraftfile WHERE draftid = {DRAFT} AND knowledgefileid = {v3} AND path IS NULL') == '1', 'Originals unchanged after sending; the reference stays')

# --- Sent again from the history: the reference is kept and checked again ------------------------------------------------------
control({'op': 'configure', 'behaviour': {'reject': ['technik@kunde-docs.test']}})
status, page, _ = writer.get(f'/mail/compose/edit?identity=mailbox:{BOX}')
fields = replace(editor(page), recipients='einkauf@kunde-docs.test, technik@kunde-docs.test', subject='Teilweise', body='<p>Anbei.</p>')
second = int(re.fullmatch(r'/mail/compose/edit/id/([0-9]+)\?notice=attached', location(writer.post('/mail/compose/attach', fields + [('documents[]', str(v3))]))).group(1))
partial = location(writer.post('/mail/compose/send', edit(writer, second)[1]))
control({'op': 'configure', 'behaviour': {}})
attempt = int(partial.rsplit('/', 1)[1])
again = location(writer.post('/mail/compose/again', {'id': str(attempt)}))
match = re.fullmatch(r'/mail/compose/edit/id/([0-9]+)\?notice=again', again)
check(match, 'A new draft for the rejected recipient: ' + again + ' ' + partial)
retry = int(match.group(1))
check([(f['knowledgefileid'], f['path']) for f in files(retry)] == [(str(v3), None)], 'The document stays a reference in the new draft')
rules('0')
before = len(received())
check('error=MAIL_COMPOSE_DOCUMENT_CHECK' in location(writer.post('/mail/compose/send', edit(writer, retry)[1])) and len(received()) == before, 'Checked again before sending again')
rules('1')
page, fields = edit(writer, retry)
writer.post('/mail/compose/renew', fields + [('renew', re.search(r'name="renew" value="([0-9]+)"', page).group(1))])
check(re.fullmatch(r'/mail/compose/view/id/[0-9]+', location(writer.post('/mail/compose/send', edit(writer, retry)[1]))) and len(received()) == before + 1, 'Sent again once confirmed')

# --- Browser: search, choose, attach; German and English, desktop and phone ---------------------------------------------------
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']
SCRIPT = r"""
const f=document.getElementById('f');
f.onload=async function(){
 const d=f.contentDocument,w=f.contentWindow,wait=ms=>new Promise(r=>setTimeout(r,ms));
 const until=async(test,label)=>{for(let i=0;i<300;i++){if(test())return;await wait(50);}throw new Error('timeout '+label);};
 const fit=()=>d.documentElement.scrollWidth>f.clientWidth+1?'OVERFLOW':'FIT';
 try{
  if(/notice=attached/.test(w.location.search)){
   const rows=[...d.querySelectorAll('[data-mail-document]')].map(li=>li.textContent.replace(/\s+/g,' ').trim());
   d.querySelector('.dw-mail-compose__filelist').scrollIntoView({block:'start'});
   document.title='DONE '+fit()+' | '+rows.join(' / ');return;
  }
  const docs=d.querySelector('[data-mail-docs]');
  docs.querySelector('summary').click();
  const list=docs.querySelector('[data-mail-docs-list]'),status=docs.querySelector('[data-mail-docs-status]'),nav=docs.querySelector('[data-mail-docs-nav]');
  await until(()=>nav.querySelectorAll('button').length>2,'start');
  const start=status.textContent;
  const q=docs.querySelector('[data-mail-docs-query]');
  q.value='DEMO-40-B';q.dispatchEvent(new w.KeyboardEvent('keydown',{key:'Enter',bubbles:true}));
  await until(()=>list.querySelectorAll('input[type=checkbox]').length>=2,'search');
  const boxes=[...list.querySelectorAll('input[type=checkbox]')];
  const off=boxes.filter(b=>b.disabled).length,usable=boxes.filter(b=>!b.disabled);
  const button=docs.querySelector('[data-mail-docs-attach]');
  const before=button.disabled;
  usable[0].click();
  const total=docs.querySelector('[data-mail-docs-total]').textContent;
  d.querySelector('.dw-mail-compose__filelist').scrollIntoView({block:'start'});
  document.title='OPEN '+fit()+' | '+start+' | '+off+' off | '+before+' '+button.disabled+' | '+button.textContent+' | '+total+' | '+(w.location.search.includes('notice')?'submitted':'stay');
  if(/attach/.test(w.location.hash)){button.click();button.click();}
 }catch(e){document.title='FAIL '+e.message;}
};
"""


def browser(target, draft, locale, width, extra, shot):
    (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><title>wait</title><style>body{margin:0}iframe{border:0;display:block}</style><iframe id="f" style="width:%dpx;height:100vh" src="/mail/compose/edit/id/%d?actor=6501&tenant=25&locale=%s%s"></iframe><script>%s</script>'
                                     % (width, draft, locale, extra, SCRIPT))
    profile = '--user-data-dir=' + str(work/f'chromium-compose-docs-{width}')
    if shot:
        subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=15000', f'--window-size={width},{1100 if width > 500 else 1700}', '--screenshot=' + str(target), profile, address + '/browser.html'], capture_output=True, timeout=120)
    dom = subprocess.run(chromium + ['--virtual-time-budget=15000', '--dump-dom', profile, address + '/browser.html'], capture_output=True, text=True, timeout=120).stdout
    return html.unescape((re.search(r'<title>(.*?)</title>', dom, re.S) or [None, 'no title'])[1])


for locale in ['de_DE', 'en_US']:
    lang = locale[:2]
    words = {'de': ['Dateipaket wählen', 'true false', '1 Unterlage anhängen', 'Gewählt: 1 (5 kB)'], 'en': ['file package, or search', 'true false', 'Attach 1 document', 'Chosen: 1 (5 kB)']}[lang]
    for width in [1280, 390]:
        status, page, _ = Session(6501, locale=locale).get(f'/mail/compose/edit?identity=mailbox:{BOX}')
        fields = replace(editor(page), recipients='einkauf@kunde-docs.test', subject=f'Browser {lang} {width}', body='<p>Text bleibt.</p>')
        response = writer.post('/mail/compose/attach', fields + [('documents[]', str(NORD))])
        draft = int(re.search(r'/id/([0-9]+)', location(response)).group(1))
        title = browser(shots/f'compose-documents-{lang}-{width}.png', draft, locale, width, '', True)
        check((shots/f'compose-documents-{lang}-{width}.png').stat().st_size > 5000 and title.startswith('OPEN FIT') and all(word in title for word in words) and re.search(r'\| [1-9] off \|', title) and title.endswith('stay'),
              f'Choice shown, explained, counted; Enter searched without submitting ({lang} {width}): {title}')
        title = browser(None, draft, locale, width, '#attach', False)
        names = [f['filename'] for f in files(draft)]
        check(title.startswith('DONE FIT') and names == ['Datenblatt.pdf', 'Datenblatt (Kaltwerk K40).pdf'], f'Attached by a double click once ({lang} {width}): {title} {names}')
        check(rows(f'SELECT subject, recipients FROM maildraft WHERE id = {draft}')[0] == {'subject': f'Browser {lang} {width}', 'recipients': 'einkauf@kunde-docs.test'}, 'Draft fields kept')
        target = shots/f'compose-documents-attached-{lang}-{width}.png'
        title = browser(target, draft, locale, width, '&notice=attached', True)
        check(target.stat().st_size > 5000 and title.startswith('DONE FIT') and ('aus Unterlagen · Fassung 3 · DE' if lang == 'de' else 'from documents · Version 2 · EN') in title, f'Attached rows ({lang} {width}): {title}')

print(f'PASS: {checks} document choice, attachment, recheck, MIME, history and browser checks; screenshots in {shots}')
