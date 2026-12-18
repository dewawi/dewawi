"""Attachments and company knowledge over loopback HTTP with the real ACL and CSRF plugins, then headless Chromium in German
and English at 1280/390 px with screenshots: the administrator uploads files (one unsupported, one twice), sees title and
version prefilled and the pages read, releases a version for customer answers and for external AI with the revision the
form showed, and releases checked attachment text on the AI page; the user opens the customer's correction, checks its
attachment ("Anhang prüfen", local, free), sees before the request which sources would go to the provider, requests a
suggestion that the worker writes with a stand-in model from the attachment and page 2 of the catalogue, sees its sources
with title, version, page and snippet, takes it into a draft and, after the administrator withdraws the version, sees the
draft kept and marked for review. Refused: GET of changes, no token, readers of the admin pages, other tenants, a stale
form. No model is called and nothing reaches a network."""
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


# 3431 edits and sends from "Einkauf", 3432 reads it, 3433 belongs to tenant 2; actor 4 administrates tenant 1, which has its
# own AI access (a sealed synthetic key that is never sent). The customer asks for variant A, corrects to 3 × DEMO-50-B in an
# attached PDF and asks which mounting kit belongs to it. The documents to upload are written into the fixture directory.
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
// The tenants and the administrator of the suite, also when this flow runs alone.
foreach ([1 => 0, 2 => 1] as $client => $parent) $db->query('INSERT IGNORE INTO client (id, parentid, company, activated) VALUES (?, ?, ?, 1)', [$client, $parent, 'Tenant ' . $client]);
$db->query("INSERT IGNORE INTO user (id, name, password, clientid, admin, activated, deleted) VALUES (4, 'Admin 4', 'fixture', 1, 1, 1, 0)");
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 50, ?, ?, ?, 4)'
	. ' ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = 50, credential = COALESCE(credential, VALUES(credential)), modified = VALUES(modified)',
	[DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'fake-knowledge-flow-' . bin2hex(random_bytes(12))), $now, $now]);
foreach ([3431 => 1, 3432 => 1, 3433 => 2] as $user => $client) $db->insert('user', ['id' => $user, 'name' => 'Person ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Einkauf', 'address' => 'einkauf@knowledge-flow.test', 'type' => 'shared', 'aimode' => 'manual', 'created' => $now, 'sendmode' => 'own',
	'sendaddress' => 'einkauf@knowledge-flow.test', 'sendername' => 'Einkauf Firma', 'sendsignature' => '<p>Ihr Einkauf</p>', 'smtphost' => 'mail.test', 'smtpport' => 465, 'smtpsecure' => 'ssl', 'smtpauth' => 1,
	'smtpuser' => 'einkauf@knowledge-flow.test', 'imaphost' => 'mail.test', 'imapport' => 993, 'imapsecurity' => 'tls', 'imapuser' => 'einkauf@knowledge-flow.test', 'credentialsource' => 'imap', 'syncenabled' => 1,
	'syncstatus' => 'ok', 'lastsuccess' => $now, 'foldersync' => $now]);
$box = (int)$db->lastInsertId();
$db->update('mailbox', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'mailbox', $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$box]), 'synthetic-flow')], ['id = ?' => $box]);
foreach ([3431 => [1, 1], 3432 => [0, 0]] as $user => [$canWork, $canSend]) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => $user, 'canwork' => $canWork, 'cansend' => $canSend, 'created' => $now]);
// Both may read documents (permission default/documents view), granted explicitly like every permission.
foreach ([3431, 3432] as $user) $db->insert('permission', ['userid' => $user, 'clientid' => 1, 'default' => json_encode(['documents' => ['view']]), 'created' => $now]);
$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $box, 'name' => 'INBOX', 'role' => 'inbox', 'pathdelimiter' => '/', 'uidvalidity' => 7, 'uidnext' => 900, 'servercount' => 3, 'pendingcount' => 0,
	'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
$uid = 600;
$import = static function (string $id, string $body, array $parents, int $ago, ?array $file = null) use ($db, $box, &$uid): int {
	$uid++;
	$raw = "From: Einkauf Ost <einkauf@ost-flow.test>\r\nTo: <einkauf@knowledge-flow.test>\r\nSubject: " . ($parents ? 'AW: ' : '') . "Anfrage K50\r\nMessage-ID: <$id>\r\nDate: " . gmdate('D, d M Y H:i:s +0000', time() - $ago)
		. "\r\nMIME-Version: 1.0\r\n" . ($parents ? 'In-Reply-To: <' . end($parents) . ">\r\nReferences: " . implode(' ', array_map(static fn($parent) => "<$parent>", $parents)) . "\r\n" : '');
	$raw .= $file === null ? "Content-Type: text/plain; charset=utf-8\r\n\r\n$body\r\n"
		: "Content-Type: multipart/mixed; boundary=\"b1\"\r\n\r\n--b1\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n$body\r\n--b1\r\nContent-Type: application/pdf; name=\"{$file[0]}\"\r\nContent-Disposition: attachment; filename=\"{$file[0]}\"\r\n"
		. "Content-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($file[1])) . "--b1--\r\n";
	return (new Mail_Service_Import($db))->import(1, $box, $raw, ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => $uid, 'arrival' => true, 'seen' => false])['id'];
};
$first = $import('flow-k50-1@ost-flow.test', "Guten Tag,\nwir benötigen 2 × K50 Variante A (DEMO-50-A).\nFrau Ost", [], 10800);
$second = $import('flow-k50-2@ost-flow.test', 'Bitte beachten Sie die korrigierte Anfrage im Anhang.', ['flow-k50-1@ost-flow.test'], 7200,
	['Anfrage-korrigiert.pdf', TestDocuments::pdf(["Korrigierte Anfrage\nBitte liefern Sie statt 2 × Variante A nun 3 × DEMO-50-B (K50 Variante B).\nEinkauf Ost"])]);
$third = $import('flow-k50-3@ost-flow.test', 'Welcher Montagesatz gehört dazu und wann können Sie liefern?', ['flow-k50-1@ost-flow.test', 'flow-k50-2@ost-flow.test'], 3600);
$catalog = TestDocuments::pdf(["DEWAWI / FLOWKATALOG / K50 / VERSION 2\nK50 · Variante A\nArtikel DEMO-50-A\nZur Variante A gehört der Montagesatz A-27.\nKarton KA-50",
	"DEWAWI / FLOWKATALOG / K50 / VERSION 2\nK50 · Variante B\nArtikel DEMO-50-B\nZur Variante B gehört der Montagesatz B-36.\nKarton KB-50"]);
file_put_contents(BASE_PATH . '/upload-catalog.pdf', $catalog);
echo json_encode(['box' => $box, 'messages' => [$first, $second, $third], 'attachment' => (int)$db->fetchOne('SELECT id FROM mailattachment WHERE mailmessageid = ?', [$second])]);
''')
BOX, (FIRST, SECOND, THIRD), ATTACHMENT = seed['box'], seed['messages'], seed['attachment']
CATALOG = (work/'upload-catalog.pdf').read_bytes()
REPLY = 'Sehr geehrte Frau Ost,\n\nvielen Dank für Ihre korrigierte Anfrage über 3 × K50 Variante B (DEMO-50-B). Zur Variante B gehört der Montagesatz B-36. Den Liefertermin nennen wir Ihnen bis [Lieferzeit].\n\nMit freundlichen Grüßen'
suggestion = lambda: php(f"echo json_encode($db->fetchRow('SELECT state, error, text, draftid, sources FROM mailsuggest WHERE mailmessageid = {THIRD} AND userid = 3431') ?: null);")
count = lambda table: php(f"echo json_encode((int)$db->fetchOne('SELECT COUNT(*) FROM {table}'));")
# The worker with a stand-in model; it returns what the model was given.
worker = r'''
final class FlowProvider implements DEEC_Ai_Provider
{
	public array $sent = [];
	public function structured(string $instruction, string $content, array $schema, int $maxTokens): array
	{
		$this->sent[] = ['instruction' => $instruction, 'content' => $content];
		return ['status' => 'ok', 'data' => ['reply' => REPLY_TEXT, 'missing' => 'Liefertermin eintragen'], 'usage' => ['input' => 900, 'output' => 120]];
	}
	public function model(): string { return Mail_Service_Ai::MODEL; }
}
$provider = new FlowProvider();
$result = (new Mail_Service_AiWorker($db))->run(static fn(int $client, array $access): ?DEEC_Ai_Provider => $client === 1 ? $provider : null);
echo json_encode(['result' => $result['suggested'], 'sent' => $provider->sent]);
'''.replace('REPLY_TEXT', json.dumps(REPLY, ensure_ascii=False))


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Session:
    def __init__(self, actor, tenant=1, locale='de_DE'):
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        status, body, _ = self.get(f'/mail/index?actor={actor}&tenant={tenant}&locale={locale}')
        self.token = re.search(r'name="dewawi-csrf-token" content="([^"]+)"', body).group(1)

    def open(self, path, data=None, headers=None):
        request = urllib.request.Request(address + path, data=data, headers=headers or {}, method='POST' if data is not None else 'GET')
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
        for name, value in ([('_csrf', self.token)] if token else []):
            body += f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode()
        for filename, kind, content in files:
            body += f'--{boundary}\r\nContent-Disposition: form-data; name="files[]"; filename="{filename}"\r\nContent-Type: {kind}\r\n\r\n'.encode() + content + b'\r\n'
        body += f'--{boundary}--\r\n'.encode()
        return self.open(path, body, {'Content-Type': f'multipart/form-data; boundary={boundary}'})


editor, reader, foreign, admin = Session(3431), Session(3432), Session(3433, tenant=2), Session(4)
DRAFTS, SENDS = count('maildraft'), count('mailsend')
location = lambda answer: answer[2].get('Location') or ''
page = lambda session, message: session.get(f'/mail/index/message/id/{message}')[1]
section = lambda body: (re.search(r'<section class="dw-mail-reply-suggest".*?</section>', body, re.S) or [''])[0]
fields = lambda body, op: dict(re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', (re.search(r'<form[^>]*>(?:(?!</form>).)*name="op" value="%s".*?</form>' % op, body, re.S) or [''])[0]))
version = lambda body, file: dict(re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', (re.search(r'<form[^>]*action="[^"]*/knowledge/update"[^>]*>(?:(?!</form>).)*?name="id" value="%d">.*?</form>' % file, body, re.S) or [''])[0]))
text = lambda body: html.unescape(re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', body)))

# --- Company knowledge by the administrator ----------------------------------------------------------------------------------
check(editor.get('/admin/knowledge/index')[0] == 403 and reader.get('/admin/knowledge/index')[0] == 403 and foreign.get('/admin/knowledge/index')[0] == 403, 'Only administrators manage company knowledge')
FILES = count('mailknowledgefile')
status, body, _ = admin.get('/admin/knowledge/index')
check(status == 200 and ('Noch keine Unterlagen.' in body) == (FILES == 0) and 'name="files[]"' in body and 'data-knowledge-folder' in body and 'webkitdirectory' not in body and 'data-knowledge-reader' not in body, 'Empty page with upload of files or a folder')
status, _, headers = admin.get('/admin/knowledge/upload')
check(status == 405 and headers.get('Allow') == 'POST' and admin.post('/admin/knowledge/withdraw', {'id': 1, 'revision': 1, 'confirm': 1}, token=False)[0] == 403, 'Changes: GET and missing token refused')
check(admin.upload('/admin/knowledge/upload', [('Flowkatalog K50 v2.pdf', 'application/pdf', CATALOG)], token=False)[0] == 403 and count('mailknowledgefile') == FILES, 'Upload without token stores nothing')
answer = admin.upload('/admin/knowledge/upload', [('Flowkatalog K50 v2.pdf', 'application/pdf', CATALOG), ('Angebot.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', b'PK\x03\x04docx'),
                                                  ('Einkaufspreise K50.txt', 'text/plain', 'Interne Einkaufspreise K50\nDEMO-50-B Einkaufspreis 512,00 EUR\nNur für den Einkauf.'.encode())])
status, body, _ = admin.get('/admin/knowledge/index')
plain = text(body)
CATALOG_ID = php("echo json_encode((int)$db->fetchOne(\"SELECT id FROM mailknowledgefile WHERE clientid = 1 AND filename = 'Flowkatalog K50 v2.pdf'\"));")
row = (re.search(r'<tr data-knowledge-file="%d".*?</tr>' % CATALOG_ID, body, re.S) or [''])[0]
check(answer[0] == 302 and '2 Unterlagen gelesen. Noch nicht freigegeben und zunächst nur für Verwalter sichtbar.' in plain and 'Nicht unterstütztes Format, nicht übernommen: Angebot.docx' in plain and 'Flowkatalog K50' in plain
      and '2 Seiten gelesen' in text(row) and 'nur intern' in text(row) and 'data-knowledge-current="0"' in row and text(row).startswith(' 2 '), 'Uploaded: read, prefilled, internal; the Word file named and left out: ' + text(row))
check(admin.upload('/admin/knowledge/upload', [('Kopie.pdf', 'application/pdf', CATALOG)])[0] == 302 and 'Bereits vorhanden: Kopie.pdf' in text(admin.get('/admin/knowledge/index')[1]) and count('mailknowledgefile') == FILES + 2,
      'The same file again: named, not stored twice')
form = version(body, CATALOG_ID)
check(form.get('revision') == '1', f'The form names the revision it shows: {form}')
answer = admin.post('/admin/knowledge/update', dict(form, title='Flowkatalog K50', label='2', language='de', validfrom='', validuntil='', audience='customer', external='1'))
body = admin.get('/admin/knowledge/index')[1]
check(answer[0] == 302 and 'Gespeichert.' in text(body) and 'für Kundenantworten und externe KI' in text(body) and f'data-knowledge-file="{CATALOG_ID}" data-knowledge-current="1"' in body, 'Released for customer answers and external AI')
check(admin.post('/admin/knowledge/update', dict(form, title='Alt', audience='internal'))[0] == 302 and 'Die Fassung wurde inzwischen geändert' in text(admin.get('/admin/knowledge/index')[1])
      and php(f"echo json_encode($db->fetchOne('SELECT audience FROM mailknowledgefile WHERE id = {CATALOG_ID}'));") == 'customer', 'A stale form changes nothing')
download = admin.get(f'/admin/knowledge/file/id/{CATALOG_ID}')
check(download[0] == 200 and editor.get(f'/admin/knowledge/file/id/{CATALOG_ID}')[0] == 403 and foreign.get(f'/admin/knowledge/file/id/{CATALOG_ID}')[0] == 403, 'The original only for administrators')
# A version stored while the server had no PDF reader: read again in place once it has one (here it has).
INTERNAL_ID = php("echo json_encode((int)$db->fetchOne(\"SELECT id FROM mailknowledgefile WHERE clientid = 1 AND filename = 'Einkaufspreise K50.txt'\"));")
php(f"$db->update('mailknowledgefile', ['status' => 'unavailable', 'pages' => 0], ['id = ?' => {INTERNAL_ID}]); $db->delete('mailknowledgepassage', ['fileid = ?' => {INTERNAL_ID}]); echo 'null';")
body = admin.get('/admin/knowledge/index')[1]
row = (re.search(r'<tr data-knowledge-file="%d".*?</tr>' % INTERNAL_ID, body, re.S) or [''])[0]
reread = {name: value for name, value in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', (re.search(r'<form[^>]*action="[^"]*/reread"[^>]*>.*?</form>', row, re.S) or [''])[0]) if name != '_csrf'}
check('Nicht gelesen: kein PDF-Leser' in text(row) and 'data-knowledge-reread' in row and reread.get('id') == str(INTERNAL_ID), f'Not read for want of a reader: "Jetzt lesen" offered: {reread}')
refused = [admin.post('/admin/knowledge/reread', reread, token=False)[0], editor.post('/admin/knowledge/reread', reread)[0], foreign.post('/admin/knowledge/reread', reread)[0], admin.get('/admin/knowledge/reread')[0]]
check(refused == [403, 403, 403, 405] and php(f"echo json_encode($db->fetchOne('SELECT status FROM mailknowledgefile WHERE id = {INTERNAL_ID}'));") == 'unavailable', f'Read again: no token, no administrator, another tenant, GET refused: {refused}')
files = count('mailknowledgefile')
answer = admin.post('/admin/knowledge/reread', reread)
stored = php(f"echo json_encode($db->fetchRow('SELECT status, audience, (SELECT COUNT(*) FROM mailknowledgepassage WHERE fileid = {INTERNAL_ID}) AS passages FROM mailknowledgefile WHERE id = {INTERNAL_ID}'));")
check(answer[0] == 302 and 'Die Datei wurde gelesen' in text(admin.get('/admin/knowledge/index')[1]) and stored == {'status': 'ok', 'audience': None, 'passages': '1'} and count('mailknowledgefile') == files,
      f'Read in place: the same version, its text, still not released: {stored}')
check(admin.post('/admin/knowledge/reread', reread)[0] == 302 and 'Die Fassung wurde inzwischen geändert' in text(admin.get('/admin/knowledge/index')[1]), 'The same form again changes nothing')
# The release of checked attachment text on the AI page: off until an administrator turns it on.
ai = admin.get('/admin/ai/index')[1]
check('data-ai-sources="off"' in ai and re.search(r'Firmenwissen: \d+ Fassungen, davon \d+ für Kundenantworten und \d+ für externe KI freigegeben\. Firmenwissen verwalten', text(ai)), 'AI page: attachments off, the knowledge counted')
check(editor.post('/admin/ai/sources', {'revision': 0, 'attachments': '1'})[0] == 403 and admin.post('/admin/ai/sources', {'revision': 0, 'attachments': '1'}, token=False)[0] == 403, 'Attachment release: administrators with token only')

# New documents are seen by managers only until they lie in a folder for everyone allowed to read documents ("Unterlagen"):
# the administrator files them there in two steps, confirming that those readers now see them.
answer = admin.post('/documents/folder', {'op': 'create', 'name': 'Kataloge'})
FOLDER = php("echo json_encode((int)$db->fetchOne(\"SELECT id FROM mailknowledgefolder WHERE clientid = 1 AND name = 'Kataloge'\"));")
rules = admin.post('/documents/folder', {'op': 'rules', 'id': FOLDER, 'readers': 'staff', 'answers': '', 'external': '', 'send': ''})
check(answer[0] == 302 and FOLDER and rules[0] == 302, f'A folder for all staff: {answer[0]} {FOLDER} {rules[0]} {text(rules[1])[:300]}')
# This flow's documents: new, without folder and not yet for staff (earlier tests of the suite keep their own).
IDS = php("echo json_encode(array_map('strval', $db->fetchCol('SELECT k.id FROM mailknowledge k WHERE k.clientid = 1 AND k.readers IS NULL AND NOT EXISTS (SELECT 1 FROM mailknowledgeplace p WHERE p.knowledgeid = k.id) ORDER BY k.id')));")
status, body, _ = admin.post('/documents/place', {'ids[]': IDS, 'folder': FOLDER, 'mode': 'move', 'back': '/documents?folder=0'})
check(status == 200 and 'data-documents-confirm' in body and f'{len(IDS)} Unterlagen werden für alle mit Leserecht sichtbar' in text(body), 'Filing them: what staff will see is confirmed first')
answer = admin.post('/documents/place', {'ids[]': IDS, 'folder': FOLDER, 'mode': 'move', 'back': '/documents?folder=0', 'confirm': '1'})
check(answer[0] == 302 and php(f"echo json_encode((int)$db->fetchOne('SELECT COUNT(*) FROM mailknowledgeplace WHERE folderid = {FOLDER}'));") == len(IDS), 'Confirmed: filed')

# --- The message: check the attachment, see the sources, request, take ----------------------------------------------------------
body = section(page(editor, THIRD))
check(f'data-mail-reply-suggest-unchecked="{SECOND}"' in body and 'Ein Anhang im Verlauf ist noch nicht geprüft' in text(body) and 'data-mail-reply-suggest-sources' not in body,
      'Before the check: the suggestion asks to check the attachment of the correction first, no document chosen')
second = page(editor, SECOND)
check('data-mail-attachment-next' in second and f'data-mail-attachment-check="{ATTACHMENT}"' in second and 'Anhang prüfen: Anfrage-korrigiert.pdf' in text(second)
      and 'kostenlos, nichts wird gesendet' in text(second), '"im Anhang": the check of the one PDF offered first')
status, _, headers = editor.get('/mail/index/attachmentcheck')
check(status == 405 and headers.get('Allow') == 'POST', 'Attachment check: GET refused')
CHECKS = count('mailattachmenttext')
check(editor.post('/mail/index/attachmentcheck', {'id': ATTACHMENT}, token=False)[0] == 403 and foreign.post('/mail/index/attachmentcheck', {'id': ATTACHMENT})[0] == 404
      and count('mailattachmenttext') == CHECKS, 'No token or another tenant: nothing read')
answer = editor.post('/mail/index/attachmentcheck', {'id': ATTACHMENT})
second = page(editor, SECOND)
check(answer[0] == 302 and 'notice=attachment_checked' in location(answer) and 'data-mail-attachment-text="ok"' in second and 'Text gelesen: 1 Seite' in text(second) and '3 × DEMO-50-B' in second
      and 'data-mail-attachment-next' not in second, 'Checked: read locally, the text shown folded')
check('data-mail-attachment-text="ok"' in page(reader, SECOND), 'A reader sees the result of the check')
body = section(page(editor, THIRD))
sources = re.findall(r'data-mail-reply-suggest-source="([^"]+)" data-sends="(\d)"', body)
# The variant B is named only in the attachment that stays here: its page is shown, but stays here too.
check([s[1] for s in sources] == ['0', '0'] and 'Anlage des Absenders: Anfrage-korrigiert.pdf (1 S.)' in text(body) and 'Flowkatalog K50, Fassung 2, Seite 2' in text(body)
      and 'bleibt im Unternehmen (Anhänge nicht für KI freigegeben)' in text(body) and 'markierte' not in text(body) and 'data-mail-reply-suggest-withheld' in body
      and 'sie gehen aber nicht an die KI' in text(body) and 'B-36' in body and 'A-27' not in body and 'Einkaufspreis' not in body,
      f'Sources before the request: both stay here while the attachment is not released: {sources}')
check(admin.post('/admin/ai/sources', {'revision': 0, 'attachments': '1'})[0] == 302 and 'data-ai-sources="on"' in admin.get('/admin/ai/index')[1], 'Attachments released by the administrator')
body = section(page(editor, THIRD))
check(re.findall(r'data-sends="(\d)"', body) == ['1', '1'] and 'Dazu 2 markierte Auszüge aus Unterlagen.' in text(body) and 'data-mail-reply-suggest-withheld' not in body, 'Now both excerpts are named as going to the provider')
# Search and passage pages for staff: no AI call; internal documents marked; another tenant sees nothing.
search = editor.get(f'/mail/index/message/id/{THIRD}?knowledge=DEMO-50-B')[1]
check('Flowkatalog K50' in text(search) and 'Einkaufspreise K50' in text(search) and 'nur intern' in text(search), 'Staff search finds current and internal documents, marked')
search = reader.get(f'/mail/index/message/id/{FIRST}?knowledge=DEMO-50-B')[1]
check('Flowkatalog K50' in text(search) and 'id="mail-knowledge"' in search and 'id="mail-reply-suggest"' not in search, 'A reader searches the knowledge without a suggestion box')
passage = int(re.search(r'/mail/index/knowledge/id/(\d+)', body).group(1))
check(editor.get(f'/mail/index/knowledge/id/{passage}?message={THIRD}')[0] == 200 and 'Zur Variante B gehört der Montagesatz B-36.' in text(editor.get(f'/mail/index/knowledge/id/{passage}')[1])
      and foreign.get(f'/mail/index/knowledge/id/{passage}')[0] in (403, 404) and editor.post(f'/mail/index/knowledge/id/{passage}', {})[0] == 405, 'Passage view: staff of the tenant only, read only')
answer = editor.post('/mail/index/suggest', dict(fields(body, 'request'), tone='standard'))
check('notice=suggest_requested' in location(answer) and len(json.loads(suggestion()['sources'])) == 2, 'Requested with its two sources')
run = php(worker)
sent = run['sent'][0] if run['sent'] else {'content': '', 'instruction': ''}
check(run['result']['calls'] == 1 and run['result']['done'] == 1 and 'Anlage des Absenders: Anfrage-korrigiert.pdf' in sent['content'] and 'Flowkatalog K50, Fassung 2, Seite 2' in sent['content']
      and '3 × DEMO-50-B' in sent['content'] and 'B-36' in sent['content'] and 'A-27' not in sent['content'] and '512' not in sent['content'] and 'einkauf@ost-flow.test' not in sent['content'],
      f"Written from the attachment and page 2, nothing internal: {run['result']}")
body = section(page(editor, THIRD))
check('Quellen dieses Vorschlags' in text(body) and 'data-mail-reply-suggest-used' in body and 'Zur Variante B gehört der Montagesatz B-36.' in text(body) and '3 × K50 Variante B' in text(body)
      and '[Lieferzeit]' in body and body.count('data-mail-reply-suggest-source=') == 2 and 'data-mail-reply-suggest-sources' not in body, 'Shown with the sources it was written from, listed once')
answer = editor.post('/mail/index/suggest', fields(body, 'take'))
draft = int(re.search(r'/mail/compose/edit/id/(\d+)$', location(answer)).group(1))
check('B-36' in editor.get(location(answer))[1] and 'data-mail-suggest-stale' not in editor.get(location(answer))[1] and count('mailsend') == SENDS, 'Taken into a draft, nothing sent')

# --- Withdrawn: the draft stays and asks for a review; the suggestion is outdated ---------------------------------------------
body = admin.get('/admin/knowledge/index')[1]
withdraw = dict(re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', re.search(r'<form[^>]*action="[^"]*/knowledge/withdraw"[^>]*>(?:(?!</form>).)*?name="id" value="%d">.*?</form>' % CATALOG_ID, body, re.S)[0]))
check(admin.post('/admin/knowledge/withdraw', withdraw)[0] == 302 and 'Bitte das Zurückziehen bestätigen.' in text(admin.get('/admin/knowledge/index')[1])
      and php(f"echo json_encode($db->fetchOne('SELECT withdrawn FROM mailknowledgefile WHERE id = {CATALOG_ID}'));") is None, 'Withdrawal needs the confirmation')
check(admin.post('/admin/knowledge/withdraw', dict(withdraw, confirm='1'))[0] == 302 and 'Fassung zurückgezogen.' in text(admin.get('/admin/knowledge/index')[1]), 'Withdrawn')
edit_page = editor.get(f'/mail/compose/edit/id/{draft}')[1]
check('data-mail-suggest-stale' in edit_page and 'Bitte den Text vor dem Senden prüfen.' in text(edit_page) and 'B-36' in edit_page, 'The draft keeps its text and asks for a review')
check(editor.get(f'/mail/index/knowledge/id/{passage}')[0] == 404 and 'Flowkatalog K50' not in text(editor.get(f'/mail/index/message/id/{THIRD}?knowledge=B-36')[1]), 'Out of search and passages at once')

# --- Browser: German and English, desktop and phone ---------------------------------------------------------------------------
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']


def framed(name, path, width, element, open_details=False):
    """A screenshot with the element scrolled into view (details opened as a click would), checked for overflow."""
    frame = work/'browser.html'
    frame.write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{border:0;display:block}</style><iframe id="f" style="width:%dpx;height:100vh" src="%s"></iframe>'
                     '<script>document.getElementById("f").onload=function(){const d=this.contentDocument;const o=d.querySelector(%s);if(!o){document.title="MISSING";return}'
                     '%so.scrollIntoView();document.title=(d.documentElement.scrollWidth>this.clientWidth+1?"OVERFLOW":"FIT")}</script>'
                     % (width, path, json.dumps(element), 'o.querySelectorAll("details").forEach(x=>x.open=true);' if open_details else ''))
    target = shots/f'{name}-{width}.png'
    profile = '--user-data-dir='+str(work/f'chromium-knowledge-{width}')
    subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{1000 if width > 500 else 1400}', '--screenshot='+str(target), profile, address+'/'+frame.name],
                   capture_output=True, timeout=60)
    dom = subprocess.run(chromium + ['--virtual-time-budget=8000', '--dump-dom', profile, address+'/'+frame.name], capture_output=True, text=True, timeout=60).stdout
    check(target.stat().st_size > 5000 and '<title>FIT</title>' in dom, f'{name} {width}: ' + (re.search(r'<title>(.*?)</title>', dom) or [None, 'no title'])[1])


# A second version released again so the pages show sources; the suggestion written again for the screenshots.
php(r'''$k = new Mail_Service_Knowledge($db, 1, 4); $id = $k->add('Flowkatalog K50 v3.pdf', 'application/pdf', TestDocuments::pdf(["DEWAWI / FLOWKATALOG / K50 / VERSION 3\nK50 · Variante A\nArtikel DEMO-50-A\nZur Variante A gehört der Montagesatz A-27.",
	"DEWAWI / FLOWKATALOG / K50 / VERSION 3\nK50 · Variante B\nArtikel DEMO-50-B\nZur Variante B gehört der Montagesatz B-36. Lieferumfang mit Karton KB-50 und einer ausführlichen Montageanleitung in deutscher und englischer Sprache."]), 'pdf')['id'];
$k->update($id, 1, ['title' => 'Flowkatalog K50', 'label' => '3', 'language' => 'de', 'audience' => 'customer', 'external' => '1']); echo 'null';''')
answer = editor.post('/mail/index/suggest', dict(fields(section(page(editor, THIRD)), 'request'), tone='standard'))
check('notice=suggest_requested' in location(answer) and php(worker)['result']['done'] == 1, 'Written again with version 3')
for locale in ['de_DE', 'en_US']:
    lang = locale[:2]
    for width in [1280, 390]:
        framed(f'knowledge-admin-{lang}', f'/admin/knowledge/index?actor=4&tenant=1&locale={locale}', width, '.dw-knowledge', True)
        framed(f'knowledge-sources-ai-{lang}', f'/admin/ai/index?actor=4&tenant=1&locale={locale}', width, '[data-ai-sources]')
        framed(f'knowledge-attachment-{lang}', f'/mail/index/message/id/{SECOND}?actor=3431&tenant=1&locale={locale}', width, '[data-mail-attachment-text]', True)
        framed(f'knowledge-suggest-{lang}', f'/mail/index/message/id/{THIRD}?actor=3431&tenant=1&locale={locale}', width, '#mail-reply-suggest')
        framed(f'knowledge-stale-{lang}', f'/mail/compose/edit/id/{draft}?actor=3431&tenant=1&locale={locale}', width, '[data-mail-suggest-stale]')
        framed(f'knowledge-search-{lang}', f'/mail/index/message/id/{FIRST}?actor=3432&tenant=1&locale={locale}&knowledge=DEMO-50-B', width, '#mail-knowledge')
# The hint before the check, as the user sees it, on a fresh correction.
php(f"$db->query('DELETE FROM mailattachmenttext WHERE mailattachmentid = {ATTACHMENT}'); $db->query('DELETE FROM mailsuggest WHERE mailmessageid = {THIRD}'); echo 'null';")
for locale in ['de_DE', 'en_US']:
    for width in [1280, 390]:
        framed(f'knowledge-unchecked-{locale[:2]}', f'/mail/index/message/id/{THIRD}?actor=3431&tenant=1&locale={locale}', width, '[data-mail-reply-suggest-unchecked]')
        framed(f'knowledge-check-{locale[:2]}', f'/mail/index/message/id/{SECOND}?actor=3431&tenant=1&locale={locale}', width, '[data-mail-attachment-next]')
english = Session(3431, locale='en_US')
check('Check attachment: Anfrage-korrigiert.pdf' in text(page(english, SECOND)) and 'An attachment in this conversation has not been checked yet' in text(section(page(english, THIRD))), 'English texts')
check(count('mailsend') == SENDS, 'Nothing sent at any point')
php(f"$db->query('DELETE FROM mailsuggest WHERE mailmessageid IN ({FIRST}, {SECOND}, {THIRD})'); $db->query('DELETE FROM maildraft WHERE sourceid IN ({FIRST}, {SECOND}, {THIRD})');"
    f" $db->update('mailbox', ['aimode' => 'off'], ['id = ?' => {BOX}]); $db->query('DELETE FROM mailaisource WHERE clientid = 1'); $db->query('DELETE FROM mailaiaccess WHERE clientid = 1'); echo 'null';")
print(f'PASS: {checks} attachment and company knowledge HTTP, CSRF, rights and browser checks; screenshots in {shots}')
