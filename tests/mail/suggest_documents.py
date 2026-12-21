"""Reply suggestions with documents to send along ("Antwort vorschlagen"), over loopback HTTP with the real ACL and CSRF
plugins, a stand-in model, the local test SMTP server and headless Chromium in German and English at 1280/390 px with
screenshots. Invented case: two manufacturers with a "Datenblatt.pdf" each; the K40 sheet of variant B names the mounting
kit B-09 in version 1 and B-26 on page 2 of the valid version 2, the sheet of variant A names A-17; an operating manual
that may be sent but never goes to the external AI, an internal price list and a service note that may not be sent. The
customer asks for 2 × A, corrects to 3 × DEMO-40-B in an attached PDF (checked locally, its text released) and asks for
the datasheet, the manual and the delivery time. The page proposes the B sheet in version 2 and the manual, checked, the
others explained; the AI chooses nothing and learns nothing of the manual (proved on the request the stand-in received).
"Mit 2 Anlagen übernehmen" puts text and documents into the draft together or nothing; "Nur Text übernehmen" keeps the
draft's files. A revoked release is caught before the page, between page and take (also given back at once), at the
send (a newer version once its day comes) and at a send again from the history; the draft stays as it was each time.
An open variant preselects nothing and suggests asking back. Private, shared, foreign and switched mailboxes. Only the
local SMTP server receives anything; no model is called."""
from pathlib import Path
import base64
import html
import http.cookiejar
import json
import os
import re
import secrets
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


# Tenant 27: 6801 edits and sends from the shared "Vertrieb" and owns a personal mailbox, reads documents; 6802 administrates
# the tenant and its documents; 6803 edits "Vertrieb" without the right to read documents. Tenant 28: 6804 edits its "Verkauf"
# and reads its own documents, 6805 administrates it. Both tenants have AI access (sealed synthetic keys, never sent).
account = smtp['accounts']['documents']
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
$day = static fn(int $days) => gmdate('Y-m-d', time() + 86400 * $days);
foreach ([27, 28] as $client) {
	$db->query('INSERT IGNORE INTO client (id, parentid, company, activated) VALUES (?, 0, ?, 1)', [$client, 'Tenant ' . $client]);
	$db->insert('mailaiaccess', ['clientid' => $client, 'enabled' => 1, 'dailylimit' => 50, 'created' => $now, 'modified' => $now, 'modifiedby' => $client === 27 ? 6802 : 6805,
		'credential' => DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context($client), 'fake-suggest-documents-' . bin2hex(random_bytes(12)))]);
}
$db->query('INSERT IGNORE INTO email_suppression_state (id, version) VALUES (1, 1)');
foreach ([6801 => [27, 0], 6802 => [27, 1], 6803 => [27, 0], 6804 => [28, 0], 6805 => [28, 1]] as $user => [$client, $admin]) {
	$db->insert('user', ['id' => $user, 'name' => 'Person ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => 0]);
}
$boxes = [];
foreach (['team' => [27, 'Vertrieb', 'vertrieb@suggest-docs.test', null], 'own' => [27, 'Mein Postfach', 'person-6801@suggest-docs.test', 6801], 'other' => [28, 'Verkauf', 'verkauf@suggest-other.test', null]] as $key => [$client, $name, $address, $owner]) {
	$db->insert('mailbox', ['clientid' => $client, 'name' => $name, 'address' => $address, 'type' => $owner ? 'personal' : 'shared', 'owneruserid' => $owner, 'aimode' => 'manual', 'created' => $now, 'sendmode' => 'own',
		'sendaddress' => $address, 'sendername' => $name, 'sendsignature' => '<p>Ihr Team</p>', 'smtphost' => 'mail.test', 'smtpport' => SMTP_PORT, 'smtpsecure' => 'ssl', 'smtpauth' => 1, 'smtpuser' => SMTP_USER,
		'imaphost' => 'mail.test', 'imapport' => 993, 'imapsecurity' => 'tls', 'imapuser' => $address, 'credentialsource' => 'imap', 'syncenabled' => 1, 'syncstatus' => 'ok', 'lastsuccess' => $now, 'foldersync' => $now]);
	$boxes[$key] = (int)$db->lastInsertId();
	$db->update('mailbox', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'mailbox', $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$boxes[$key]]), SMTP_PASSWORD)], ['id = ?' => $boxes[$key]]);
	$db->insert('mailfolder', ['clientid' => $client, 'mailboxid' => $boxes[$key], 'name' => 'INBOX', 'role' => 'inbox', 'pathdelimiter' => '/', 'uidvalidity' => 7, 'uidnext' => 900, 'servercount' => 3, 'pendingcount' => 0,
		'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
}
// The owner released the hints of the personal mailbox.
$db->insert('mailboxlog', ['clientid' => 27, 'mailboxid' => $boxes['own'], 'action' => 'ai_manual', 'actor' => 6801, 'created' => $now]);
foreach ([[6801, 27, 'team', 1], [6803, 27, 'team', 1], [6804, 28, 'other', 1], [6801, 27, 'own', 0]] as [$user, $client, $box, $work]) {
	$db->insert('mailboxuser', ['clientid' => $client, 'mailboxid' => $boxes[$box], 'userid' => $user, 'canwork' => $work, 'cansend' => $work, 'created' => $now]);
}
foreach ([6801 => 27, 6804 => 28] as $user => $client) $db->insert('permission', ['userid' => $user, 'clientid' => $client, 'default' => json_encode(['documents' => ['view']]), 'deleted' => 0, 'created' => $now]
	+ ($user === 6801 ? ['contacts' => json_encode(['contact' => ['view', 'add', 'send']])] : []));
// The owner of the personal mailbox answers from it with the own account of the profile.
$db->update('user', ['smtphost' => 'mail.test', 'smtpuser' => 'person-6801@suggest-docs.test', 'emailsender' => 'Person 6801', 'emailsignature' => '<p>Persönlich</p>'], ['id = ?' => 6801]);
$db->update('user', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'user', $db->fetchRow('SELECT * FROM user WHERE id = 6801'), 'personal-6801')], ['id = ?' => 6801]);
$uid = 700;
$import = static function (string $box, int $client, string $id, string $from, string $subject, string $body, array $parents, int $ago, ?array $file = null) use ($db, $boxes, &$uid): int {
	$uid++;
	$raw = "From: $from\r\nTo: <vertrieb@suggest-docs.test>\r\nCc: <technik@kunde-sd.test>\r\nSubject: " . ($parents ? 'AW: ' : '') . "$subject\r\nMessage-ID: <$id>\r\nDate: " . gmdate('D, d M Y H:i:s +0000', time() - $ago)
		. "\r\nMIME-Version: 1.0\r\n" . ($parents ? 'In-Reply-To: <' . end($parents) . ">\r\nReferences: " . implode(' ', array_map(static fn($parent) => "<$parent>", $parents)) . "\r\n" : '');
	$raw .= $file === null ? "Content-Type: text/plain; charset=utf-8\r\n\r\n$body\r\n"
		: "Content-Type: multipart/mixed; boundary=\"b1\"\r\n\r\n--b1\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n$body\r\n--b1\r\nContent-Type: application/pdf; name=\"{$file[0]}\"\r\nContent-Disposition: attachment; filename=\"{$file[0]}\"\r\n"
		. "Content-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($file[1])) . "--b1--\r\n";
	return (new Mail_Service_Import($db))->import($client, $boxes[$box], $raw, ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => $uid, 'arrival' => true, 'seen' => false])['id'];
};
$ost = 'Einkauf Ost <einkauf@kunde-sd.test>';
$first = $import('team', 27, 'sd-k40-1@kunde-sd.test', $ost, 'Anfrage K40', "Guten Tag,\nwir benötigen 2 × K40 Variante A (DEMO-40-A).\nMit freundlichen Grüßen\nFrau Ost", [], 10800);
$second = $import('team', 27, 'sd-k40-2@kunde-sd.test', $ost, 'Anfrage K40', 'Bitte beachten Sie die korrigierte Anfrage im Anhang.', ['sd-k40-1@kunde-sd.test'], 7200,
	['Anfrage-korrigiert.pdf', TestDocuments::pdf(["Korrigierte Anfrage\nBitte liefern Sie statt 2 × Variante A nun 3 × DEMO-40-B (K40 Variante B).\nEinkauf Ost"])]);
$third = $import('team', 27, 'sd-k40-3@kunde-sd.test', $ost, 'Anfrage K40', "Guten Tag,\nbitte senden Sie uns das Datenblatt und die Bedienungsanleitung und nennen Sie uns die Lieferzeit.\nMit freundlichen Grüßen\nFrau Ost",
	['sd-k40-1@kunde-sd.test', 'sd-k40-2@kunde-sd.test'], 3600);
$open = $import('team', 27, 'sd-nord-1@kunde-sd.test', 'Technik Nord <technik@nord-sd.test>', 'Datenblatt K40', "Guten Tag,\nbitte senden Sie uns das Datenblatt zur K40 (Anfrage Nord).\nDanke und viele Grüße", [], 3000);
$private = $import('own', 27, 'sd-privat-1@kunde-sd.test', $ost, 'Datenblatt DEMO-40-B', "Guten Tag,\nbitte schicken Sie mir das Datenblatt zu DEMO-40-B (Privat).\nDanke und viele Grüße", [], 2000);
$foreign = $import('other', 28, 'sd-fremd-1@kunde-sd.test', $ost, 'Datenblatt DEMO-40-B', "Guten Tag,\nbitte senden Sie uns das Datenblatt zu DEMO-40-B (Fremd).\nDanke und viele Grüße", [], 1000);

// The documents of tenant 27, filed by its administrator.
mailActor(6802, 27, 1);
$m = new Application_Service_Documents($db, 27, 6802);
$makers = $m->createFolder(null, 'Hersteller');
$kaltwerk = $m->createFolder($makers, 'Kaltwerk');
$nord = $m->createFolder($makers, 'Nordkälte');
// The same file name in one folder is a new version of the same document: each variant has a folder of its own.
$variantA = $m->createFolder($kaltwerk, 'K40 A');
$variantB = $m->createFolder($kaltwerk, 'K40 B');
$intern = $m->createFolder(null, 'Intern');
$m->folderRules($makers, ['readers' => 'staff', 'answers' => '1', 'external' => '1', 'send' => '1']);
$m->folderRules($intern, ['readers' => 'staff', 'answers' => '0', 'external' => '', 'send' => '0']);
$set = static function (int $file, string $label, ?string $from) use ($db): void {
	$db->update('libraryversion', ['language' => 'de', 'label' => $label, 'validfrom' => $from], ['id = ?' => $file]);
};
$sheet = static fn(string $item, string $variant, int $version, string $kit) => TestDocuments::pdf(["DATENBLATT KALTWERK K40 · FASSUNG $version\nBaureihe K40, Übersicht der Varianten",
	"K40 Variante $variant\nArtikel $item\nZur Variante $variant gehört der Montagesatz $kit."]);
$v1 = $m->add('Datenblatt.pdf', 'application/pdf', $sheet('DEMO-40-B', 'B', 1, 'B-09'), 'pdf', $variantB);
$v2 = $m->add('Datenblatt.pdf', 'application/pdf', $sheet('DEMO-40-B', 'B', 2, 'B-26'), 'pdf', $variantB);
$set($v1['id'], '1', $day(-200));
$set($v2['id'], '2', $day(-10));
$m->details([$v2['knowledge']], ['title' => 'Datenblatt K40 Variante B', 'manufacturer' => 'Kaltwerk', 'model' => 'K40', 'itemnumber' => 'DEMO-40-B', 'doctype' => 'datasheet'], true);
$a = $m->add('Datenblatt.pdf', 'application/pdf', $sheet('DEMO-40-A', 'A', 2, 'A-17'), 'pdf', $variantA);
$set($a['id'], '2', $day(-10));
$m->details([$a['knowledge']], ['title' => 'Datenblatt K40 Variante A', 'manufacturer' => 'Kaltwerk', 'model' => 'K40', 'itemnumber' => 'DEMO-40-A', 'doctype' => 'datasheet'], true);
$manual = $m->add('Betriebshandbuch_K40.pdf', 'application/pdf', TestDocuments::pdf(["BETRIEBSHANDBUCH KALTWERK K40\nGilt für DEMO-40-A und DEMO-40-B.\nGEHEIMVERMERK-M7: Wartungscode 4711 nur für Fachbetriebe."]), 'pdf', $kaltwerk);
$set($manual['id'], '3', null);
$m->details([$manual['knowledge']], ['title' => 'Betriebshandbuch Kaltwerk K40', 'manufacturer' => 'Kaltwerk', 'model' => 'K40', 'itemnumber' => '', 'doctype' => 'manual'], true);
// May be sent as a file, but never passed to the external AI.
$m->documentRules([$manual['knowledge']], ['external' => '0']);
$note = $m->add('Servicehinweis_K40.pdf', 'application/pdf', TestDocuments::pdf(["SERVICEHINWEIS K40\nInterne Notiz zu DEMO-40-B: Lager prüfen."]), 'pdf', $kaltwerk);
$set($note['id'], '1', null);
$m->details([$note['knowledge']], ['title' => 'Servicehinweis K40', 'manufacturer' => 'Kaltwerk', 'model' => 'K40', 'itemnumber' => '', 'doctype' => ''], true);
$m->documentRules([$note['knowledge']], ['answers' => '0', 'send' => '0']);
$nordSheet = $m->add('Datenblatt.pdf', 'application/pdf', TestDocuments::pdf(["DATENBLATT NORDKÄLTE N77\nArtikel DEMO-77-N\nPumpe für Kälteanlagen"]), 'pdf', $nord);
$set($nordSheet['id'], '1', $day(-30));
$m->details([$nordSheet['knowledge']], ['title' => 'Datenblatt N77', 'manufacturer' => 'Nordkälte', 'model' => 'N77', 'itemnumber' => 'DEMO-77-N', 'doctype' => 'datasheet'], true);
$prices = $m->add('Preisliste_K40.pdf', 'application/pdf', TestDocuments::pdf(["PREISLISTE INTERN K40\nArtikel DEMO-40-B 4.711,00 EUR\nNur intern"]), 'pdf', $intern);
$set($prices['id'], '2026', null);
$m->details([$prices['knowledge']], ['title' => 'Preisliste K40', 'manufacturer' => 'Kaltwerk', 'model' => '', 'itemnumber' => 'DEMO-40-B', 'doctype' => 'pricelist'], true);
// Tenant 28 has a sheet of its own for the same item number.
mailActor(6805, 28, 1);
$other = new Application_Service_Documents($db, 28, 6805);
$otherFolder = $other->createFolder(null, 'Fremdwerk');
$other->folderRules($otherFolder, ['readers' => 'staff', 'answers' => '1', 'external' => '1', 'send' => '1']);
$fremd = $other->add('Datenblatt Fremdwerk.pdf', 'application/pdf', TestDocuments::pdf(["DATENBLATT FREMDWERK\nArtikel DEMO-40-B\nMontagesatz F-01"]), 'pdf', $otherFolder);
$db->update('libraryversion', ['language' => 'de', 'label' => '1'], ['id = ?' => $fremd['id']]);
$other->details([$fremd['knowledge']], ['title' => 'Datenblatt Fremdwerk', 'manufacturer' => 'Fremdwerk', 'model' => 'F40', 'itemnumber' => 'DEMO-40-B', 'doctype' => 'datasheet'], true);
echo json_encode(['boxes' => $boxes, 'messages' => [$first, $second, $third, $open, $private, $foreign], 'attachment' => (int)$db->fetchOne('SELECT id FROM mailattachment WHERE mailmessageid = ?', [$second]),
	'folders' => ['kaltwerk' => $kaltwerk, 'b' => $variantB, 'makers' => $makers], 'v1' => $v1['id'], 'v2' => $v2['id'], 'a' => $a['id'], 'manual' => $manual['id'], 'note' => $note['id'], 'nord' => $nordSheet['id'],
	'prices' => $prices['id'], 'fremd' => $fremd['id'], 'docs' => ['sheet' => $v2['knowledge'], 'manual' => $manual['knowledge']]]);
'''.replace('SMTP_PORT', str(smtp['port'])).replace('SMTP_USER', json.dumps(account['user'])).replace('SMTP_PASSWORD', "base64_decode('" + base64.b64encode(account['password'].encode()).decode() + "')"))
BOXES, (FIRST, SECOND, THIRD, OPEN, PRIVATE, FOREIGN), ATTACHMENT, F, DOCS = seed['boxes'], seed['messages'], seed['attachment'], seed['folders'], seed['docs']
V1, V2, A, MANUAL, NOTE, NORD, PRICES, FREMD = (seed[k] for k in ['v1', 'v2', 'a', 'manual', 'note', 'nord', 'prices', 'fremd'])
REPLY = ('Sehr geehrte Frau Ost,\n\nvielen Dank für Ihre korrigierte Anfrage über 3 × K40 Variante B (DEMO-40-B). Anbei erhalten Sie das Datenblatt und die Bedienungsanleitung. '
         'Zur Variante B gehört der Montagesatz B-26. Den Liefertermin nennen wir Ihnen bis [Lieferzeit].\n\nMit freundlichen Grüßen')
OPEN_REPLY = 'Guten Tag,\n\nwelche Variante der K40 meinen Sie: A oder B? Dann senden wir Ihnen gern das passende Datenblatt.\n\nViele Grüße'
SHORT = 'Guten Tag,\n\nanbei erhalten Sie das gewünschte Datenblatt.\n\nViele Grüße'
# The worker with a stand-in model; it returns what the model was given.
worker = r'''
final class DocumentsProvider implements DEEC_Ai_Provider
{
	public array $sent = [];
	public function structured(string $instruction, string $content, array $schema, int $maxTokens): array
	{
		$this->sent[] = ['instruction' => $instruction, 'content' => $content];
		$reply = str_contains($content, 'Korrigierte Anfrage') ? REPLY_TEXT : (str_contains($content, 'Anfrage Nord') ? OPEN_TEXT : SHORT_TEXT);
		return ['status' => 'ok', 'data' => ['reply' => $reply, 'missing' => str_contains($reply, '[Lieferzeit]') ? 'Liefertermin eintragen' : ''], 'usage' => ['input' => 900, 'output' => 120]];
	}
	public function model(): string { return Mail_Service_Ai::MODEL; }
}
$provider = new DocumentsProvider();
$result = (new Mail_Service_AiWorker($db))->run(static fn(int $client, array $access): ?DEEC_Ai_Provider => in_array($client, [27, 28], true) ? $provider : null);
echo json_encode(['result' => $result['suggested'], 'sent' => $provider->sent]);
'''.replace('REPLY_TEXT', json.dumps(REPLY, ensure_ascii=False)).replace('OPEN_TEXT', json.dumps(OPEN_REPLY, ensure_ascii=False)).replace('SHORT_TEXT', json.dumps(SHORT, ensure_ascii=False))


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Session:
    def __init__(self, actor, tenant=27, locale='de_DE'):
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
        fields = list(fields.items()) if isinstance(fields, dict) else list(fields)
        if token:
            fields.append(('_csrf', self.token))
        return self.open(path, urllib.parse.urlencode(fields).encode(), {'Content-Type': 'application/x-www-form-urlencoded'})


def one(sql):
    return php(f'echo json_encode($db->fetchOne({json.dumps(sql)}));')


def rows(sql):
    return php(f'echo json_encode($db->fetchAll({json.dumps(sql)}));')


def files(draft):
    return rows(f'SELECT filename, path, knowledgefileid FROM maildraftfile WHERE draftid = {draft} ORDER BY id')


def rules(document, values):
    """Decisions of one document by the administrator of tenant 27 ('' opens one: the folder decides again)."""
    php(f"mailActor(6802, 27, 1); (new Application_Service_Documents($db, 27, 6802))->documentRules([{document}], json_decode({json.dumps(json.dumps(values))}, true)); echo 'null';")


location = lambda answer: answer[2].get('Location') or ''
page = lambda session, message: session.get(f'/mail/index/message/id/{message}')[1]
section = lambda body: (re.search(r'<section class="dw-mail-reply-suggest".*?</section>', body, re.S) or [''])[0]
text = lambda body: html.unescape(re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', body)))


def form(body, op):
    """The fields of a form of the suggestion box as the browser would post them: hidden fields and checked documents."""
    part = (re.search(r'<form[^>]*>(?:(?!</form>).)*name="op" value="%s".*?</form>' % op, body, re.S) or [''])[0]
    fields = [(n, html.unescape(v)) for n, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', part)]
    return fields + [('documents[]', html.unescape(v)) for v, checked in re.findall(r'<input type="checkbox" name="documents\[\]" value="([^"]*)"( checked)?', part) if checked]


def offered(body):
    """The documents offered: title, state, checked, enabled, key."""
    return [(html.unescape(t).strip(), s, bool(c), not d, k) for s, k, c, d, t in re.findall(
        r'data-mail-reply-suggest-document="\d+" data-state="([a-z]+)"><label><input type="checkbox" name="documents\[\]" value="([^"]*)"( checked)?( disabled)?[^>]*>\s*<span>([^<]*)</span>', body)]


def editor(body):
    """The editor form's fields as the browser would post them (hidden fields, inputs, the body)."""
    part = re.search(r'<form class="dw-mail-compose"(.*?)</form>', body, re.S).group(1)
    fields = [(n, html.unescape(v)) for n, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', part)]
    fields += [(n, html.unescape(v)) for n, v in re.findall(r'<input class="dw-input" id="[^"]+" name="([^"]+)"[^>]*? value="([^"]*)"', part)]
    fields += [('body', html.unescape(re.search(r'<textarea class="editor" id="mail-body" name="body"[^>]*>(.*?)</textarea>', part, re.S).group(1)))]
    return fields


def edit(session, draft):
    body = session.get(f'/mail/compose/edit/id/{draft}')[1]
    return body, editor(body)


def take(session, body, attach, extra=()):
    fields = form(body, 'take') + list(extra)
    if attach is not None:
        fields.append(('attach', '1' if attach else '0'))
    return session.post('/mail/index/suggest', fields)


def request(session, message):
    answer = session.post('/mail/index/suggest', form(section(page(session, message)), 'request') + [('tone', 'standard')])
    check('notice=suggest_requested' in location(answer), 'Requested: ' + location(answer))


writer, plain, foreign = Session(6801), Session(6803), Session(6804, tenant=28)
control({'op': 'reset'})
DRAFTS = lambda: int(one('SELECT COUNT(*) FROM maildraft WHERE clientid = 27'))

# --- Before the attachment is checked: no document chosen ------------------------------------------------------------------
body = section(page(writer, THIRD))
check(f'data-mail-reply-suggest-unchecked="{SECOND}"' in body and 'data-mail-reply-suggest-docs' not in body, 'The correction is unchecked: nothing proposed yet')
check(writer.post('/mail/index/attachmentcheck', {'id': ATTACHMENT})[0] == 302 and php("echo json_encode(Mail_Service_AttachmentText::release($db, 27, 6802, 0, true));"), 'Attachment checked, its text released by the administrator')
request(writer, THIRD)
run = php(worker)
sent = run['sent'][0] if run['sent'] else {'content': '', 'instruction': ''}
outgoing = sent['content'] + sent['instruction']
check(run['result']['done'] == 1 and 'B-26' in sent['content'] and '3 × DEMO-40-B' in sent['content'], 'Written from the correction and version 2: ' + json.dumps(run['result']))
# The manual stays here: neither its content, its title, its file name nor anything derived from it went to the provider.
for absent in ['Betriebshandbuch', 'GEHEIMVERMERK', 'Wartungscode', '4711', 'Betriebshandbuch_K40.pdf', 'B-09', 'A-17', 'Preisliste', 'Servicehinweis', 'Nordkälte', 'Fremdwerk', 'Datenblatt.pdf']:
    check(absent not in outgoing, f'Never to the provider: {absent}')

# --- The proposal: chosen here, not by the AI ------------------------------------------------------------------------------------
SUGGESTS = int(one('SELECT COUNT(*) FROM mailsuggest WHERE clientid = 27'))
body = section(page(writer, THIRD))
docs = offered(body)
check([d[:4] for d in docs] == [('Betriebshandbuch Kaltwerk K40', 'ok', True, True), ('Datenblatt K40 Variante B', 'ok', True, True), ('Preisliste K40', 'blocked', False, False), ('Servicehinweis K40', 'blocked', False, False)],
      f'The B sheet and the manual checked, the others explained; neither variant A nor the other manufacturer: {docs}')
check(docs[1][4] == f"{V2}:{one(f'SELECT revision FROM libraryversion WHERE id = {V2}')}" and 'Datenblatt.pdf · Fassung 2 · DE' in text(body) and 'Nicht zum Versand freigegeben' in text(body),
      'Version 2 (not version 1) with name, version, language and size')
check('data-mail-reply-suggest-with' in body and '>Mit 2 Anlagen übernehmen<' in body and '>Nur Text übernehmen<' in body and 'data-mail-reply-suggest-ambiguous' not in body
      and re.search(r'data-mail-reply-suggest-mentions hidden', body), '"Mit 2 Anlagen übernehmen" and "Nur Text übernehmen"; the attachment note hidden while documents are chosen')
check(int(one('SELECT COUNT(*) FROM mailsuggest WHERE clientid = 27')) == SUGGESTS and one("SELECT COUNT(*) FROM mailsuggest WHERE clientid = 27 AND state = 'queued'") == '0', 'Showing the proposal calls nothing')
check('data-mail-reply-suggest-docs' not in section(page(plain, THIRD)), 'Another editor without the right to read documents: no proposal')

# 1. Revoked before the page: the manual is explained instead of checked.
rules(DOCS['manual'], {'send': '0'})
body = section(page(writer, THIRD))
check([d[:4] for d in offered(body)][:2] == [('Datenblatt K40 Variante B', 'ok', True, True), ('Betriebshandbuch Kaltwerk K40', 'blocked', False, False)] and '>Mit 1 Anlage übernehmen<' in body,
      'Revoked before the page: one attachment')
rules(DOCS['manual'], {'send': ''})

# Text and documents together or nothing: a stored file that changed makes the whole take fail, also the new draft.
path = work/php(f"$row = $db->fetchRow('SELECT clientid, sha256 FROM libraryversion WHERE id = {MANUAL}'); echo json_encode(Application_Service_DocumentStorage::place((int)$row['clientid'], $row['sha256']));")
original = path.read_bytes()
body = section(page(writer, THIRD))
drafts = DRAFTS()
path.write_bytes(original[:-1] + bytes([original[-1] ^ 1]))
answer = take(writer, body, True)
path.write_bytes(original)
check('notice=suggest_documents' in location(answer) and DRAFTS() == drafts and one(f'SELECT draftid FROM mailsuggest WHERE mailmessageid = {THIRD} AND userid = 6801') is None,
      'A defect document: nothing taken, no draft: ' + location(answer))
check('Nichts übernommen: Eine gewählte Unterlage ist nicht mehr so freigegeben wie angezeigt' in text(writer.get(location(answer))[1]), 'Explained on the message')

# The author's own reply draft with an own file.
status, body, _ = writer.get(f'/mail/compose/edit?kind=reply&source={THIRD}')
fields = [(n, v) for n, v in editor(body) if n != 'body'] + [('body', '<p>Eigene Notiz: Montage am Freitag.</p>'), ('_csrf', writer.token)]
boundary = 'sd' + secrets.token_hex(6)
own = b'%PDF-1.4\n% Skizze der Aufstellung\n%%EOF\n'
upload = b''.join(f'--{boundary}\r\nContent-Disposition: form-data; name="{n}"\r\n\r\n{v}\r\n'.encode() for n, v in fields)
upload += f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="Skizze.pdf"\r\nContent-Type: application/pdf\r\n\r\n'.encode() + own + f'\r\n--{boundary}--\r\n'.encode()
answer = writer.open('/mail/compose/upload', upload, {'Content-Type': f'multipart/form-data; boundary={boundary}'})
DRAFT = int(re.search(r'/mail/compose/edit/id/([0-9]+)', location(answer)).group(1))
draft_row = lambda: rows(f'SELECT revision, body, recipients, cc, mailboxid FROM maildraft WHERE id = {DRAFT}')[0]
before = draft_row()
check([f['filename'] for f in files(DRAFT)] == ['Skizze.pdf'] and before['recipients'] == 'einkauf@kunde-sd.test', 'Own draft with an own file: ' + json.dumps(before))

# 2. Revoked between the page and the take, and given back at once: the shown form no longer holds; the draft stays as it was.
# (The manual: a change of the sheet, whose text the suggestion was written from, changes its basis as before.)
body = section(page(writer, THIRD))
check('Kommt in Ihren offenen Antwortentwurf an einkauf@kunde-sd.test' in text(body), 'Into the own draft')
rules(DOCS['manual'], {'send': '0'})
rules(DOCS['manual'], {'send': ''})
answer = take(writer, body, True)
check('notice=suggest_documents' in location(answer) and draft_row() == before and [f['filename'] for f in files(DRAFT)] == ['Skizze.pdf'], 'Revoked and given back after the page: nothing taken, the draft unchanged: ' + location(answer))
# The sheet changed after the page: the suggestion written from it is outdated (basis), nothing taken either.
rules(DOCS['sheet'], {'send': '0'})
rules(DOCS['sheet'], {'send': ''})
changed = section(page(writer, THIRD))
check('data-mail-reply-suggest-basis' in changed and 'name="op" value="take"' not in changed and draft_row() == before, 'A changed release of a source: no take, a new suggestion is needed')
check('notice=suggest_basis' in location(take(writer, body, True)) and draft_row() == before, 'The earlier form: refused, the draft unchanged')
request(writer, THIRD)
php(worker)
fresh = section(page(writer, THIRD))
check([d[:4] for d in offered(fresh)][:2] == [('Betriebshandbuch Kaltwerk K40', 'ok', True, True), ('Datenblatt K40 Variante B', 'ok', True, True)] and offered(fresh)[0][4] != offered(body)[0][4],
      'The page offers the current choice')
# A key of another document or version is no choice of this proposal.
check('notice=suggest_documents' in location(take(writer, fresh, True, [('documents[]', f"{V1}:1")])) and draft_row() == before, 'A version not offered (version 1): refused')
answer = take(writer, fresh, True)
check(re.search(rf'/mail/compose/edit/id/{DRAFT}$', location(answer)), 'Taken with 2 attachments into the own draft: ' + location(answer))
after = draft_row()
check([f['filename'] for f in files(DRAFT)] == ['Skizze.pdf', 'Betriebshandbuch_K40.pdf', 'Datenblatt.pdf'] and [f['knowledgefileid'] for f in files(DRAFT)][1:] == [str(MANUAL), str(V2)]
      and all(f['path'] is None for f in files(DRAFT)[1:]) and 'B-26' in after['body'] and after['body'].endswith('<p>Eigene Notiz: Montage am Freitag.</p>')
      and after['recipients'] == before['recipients'] and after['cc'] == before['cc'] and int(after['revision']) == int(before['revision']) + 2, 'Text above the own note, two documents by reference, own file kept')
check(re.search(rf'/mail/compose/edit/id/{DRAFT}$', location(take(writer, fresh, True))) and len(files(DRAFT)) == 3, 'The same form again: the same draft, nothing twice')
body, fields = edit(writer, DRAFT)
check(re.search(r'data-mail-attachment-hint[^>]*hidden', body) and 'aus Unterlagen · Fassung 2 · DE' in text(body), 'Editor: the documents with their version; no attachment note')

# 3. At the send: a newer version whose day has come replaces nothing by itself; the author renews it.
V3 = php(f'''mailActor(6802, 27, 1); $m = new Application_Service_Documents($db, 27, 6802);
$v3 = $m->add('Datenblatt.pdf', 'application/pdf', TestDocuments::pdf(["DATENBLATT KALTWERK K40 · FASSUNG 3\\nBaureihe K40", "K40 Variante B\\nArtikel DEMO-40-B\\nZur Variante B gehört der Montagesatz B-26."]), 'pdf', {F['b']});
$db->update('libraryversion', ['language' => 'de', 'label' => '3', 'validfrom' => gmdate('Y-m-d', time() + 86400)], ['id = ?' => $v3['id']]);
echo json_encode($v3['id']);''')
php(f"$db->update('libraryversion', ['validfrom' => gmdate('Y-m-d')], ['id = ?' => {V3}]); echo 'null';")
mails = len(received())
answer = writer.post('/mail/compose/send', edit(writer, DRAFT)[1])
body, fields = edit(writer, DRAFT)
renew = re.search(r'name="renew" value="([0-9]+)"[^>]*>([^<]+)</button>', body)
check('error=MAIL_COMPOSE_DOCUMENT_CHECK' in location(answer) and len(received()) == mails and renew and renew.group(2) == 'Fassung 3 verwenden' and draft_row()['body'] == after['body']
      and [f['knowledgefileid'] for f in files(DRAFT)][2] == str(V2), 'Day change: not sent, the draft kept, version 3 offered')
check('notice=renewed' in location(writer.post('/mail/compose/renew', fields + [('renew', renew.group(1))])), 'Renewed by the author')
answer = writer.post('/mail/compose/send', edit(writer, DRAFT)[1])
check(re.fullmatch(r'/mail/compose/view/id/[0-9]+', location(answer)) and len(received()) == mails + 1, 'Sent: ' + location(answer))
message = received()[-1]
flat = message['raw'].decode().replace('\r\n', '').replace('\n', '')
content = lambda file_id: base64.b64encode(base64.b64decode(php(f"mailActor(6802, 27, 1); echo json_encode(base64_encode((new Application_Service_Documents($db, 27, 6802))->file({file_id})['content']));"))).decode()
check(message['to'] == ['einkauf@kunde-sd.test'] and content(V3) in flat and content(MANUAL) in flat and base64.b64encode(own).decode() in flat
      and content(V2) not in flat and content(V1) not in flat and content(PRICES) not in flat, 'MIME: version 3, the manual and the own file; never version 1 or 2 or the price list')

# 4. Sent again from the history: checked again; a revoked manual is named and removed by the author.
control({'op': 'configure', 'behaviour': {'reject': ['technik@kunde-sd.test']}})
status, body, _ = writer.get(f'/mail/compose/edit?kind=reply&source={THIRD}')
answer = writer.post('/mail/compose/attach', [(n, v) for n, v in editor(body) if n not in ('body', 'recipients')] + [('recipients', 'einkauf@kunde-sd.test, technik@kunde-sd.test'), ('body', '<p>Nachlieferung.</p>'),
                                               ('documents[]', str(V3)), ('documents[]', str(MANUAL))])
partial = int(re.search(r'/id/([0-9]+)', location(answer)).group(1))
attempt = location(writer.post('/mail/compose/send', edit(writer, partial)[1]))
control({'op': 'configure', 'behaviour': {}})
again = location(writer.post('/mail/compose/again', {'id': attempt.rsplit('/', 1)[1]}))
retry = int(re.fullmatch(r'/mail/compose/edit/id/([0-9]+)\?notice=again', again).group(1))
rules(DOCS['manual'], {'send': '0'})
mails = len(received())
check('error=MAIL_COMPOSE_DOCUMENT_CHECK' in location(writer.post('/mail/compose/send', edit(writer, retry)[1])) and len(received()) == mails and 'Nicht zum Versand freigegeben' in text(edit(writer, retry)[0]),
      'Sent again: the revoked manual stops it and is named')
body, fields = edit(writer, retry)
row = [f for f in rows(f'SELECT id, knowledgefileid FROM maildraftfile WHERE draftid = {retry}') if f['knowledgefileid'] == str(MANUAL)][0]
check(writer.post('/mail/compose/unfile', fields + [('remove', row['id'])])[0] == 302 and re.fullmatch(r'/mail/compose/view/id/[0-9]+', location(writer.post('/mail/compose/send', edit(writer, retry)[1])))
      and len(received()) == mails + 1 and content(V3) in received()[-1]['raw'].decode().replace('\r\n', '').replace('\n', '') and content(MANUAL) not in received()[-1]['raw'].decode().replace('\r\n', '').replace('\n', ''),
      'Removed by the author, sent with the sheet only')
rules(DOCS['manual'], {'send': ''})

# --- An open variant: nothing checked, ask back -----------------------------------------------------------------------------------
request(writer, OPEN)
run = php(worker)
body = section(page(writer, OPEN))
docs = offered(body)
check(run['result']['done'] == 1 and 'data-mail-reply-suggest-ambiguous' in body and 'am besten beim Absender nachfragen' in text(body) and not any(d[2] for d in docs)
      and {'Datenblatt K40 Variante A', 'Datenblatt K40 Variante B'} <= {d[0] for d in docs} and re.search(r'data-mail-reply-suggest-with[^>]* disabled>Mit 0 Anlagen übernehmen<', body),
      f'Variant open: both sheets listed, none checked, ask back: {docs}')
answer = take(writer, body, False)
draft = int(re.search(r'/mail/compose/edit/id/([0-9]+)$', location(answer)).group(1))
check(files(draft) == [] and 'welche Variante' in one(f'SELECT body FROM maildraft WHERE id = {draft}'), 'Text only: a new draft without files')

# --- The personal mailbox: text only keeps the draft's files; "anbei" without attachment is pointed out --------------------------------
request(writer, PRIVATE)
run = php(worker)
body = section(page(writer, PRIVATE))
check(run['result']['done'] == 1 and [d[:3] for d in offered(body)][:1] == [('Datenblatt K40 Variante B', 'ok', True)], 'Personal mailbox: the sheet proposed: ' + str(offered(body)))
answer = take(writer, body, False)
draft = int(re.search(r'/mail/compose/edit/id/([0-9]+)$', location(answer)).group(1))
edit_page = edit(writer, draft)[0]
check(files(draft) == [] and re.search(r'<p class="dw-alert dw-alert--warning" data-mail-attachment-hint data-pattern="[^"]+" role="status">', edit_page)
      and 'Der Text erwähnt eine Anlage, die Nachricht hat aber keine.' in text(edit_page), 'Text only: "anbei" without an attachment is pointed out in the editor')
PRIVATE_DRAFT = draft

# --- Another tenant: its own documents only; this tenant's keys are no choice there -------------------------------------------------
check(writer.get(f'/mail/index/message/id/{FOREIGN}')[0] == 404 and foreign.get(f'/mail/index/message/id/{THIRD}')[0] == 404, 'Messages of the other tenant: not found')
request(foreign, FOREIGN)
run = php(worker)
body = section(page(foreign, FOREIGN))
check(run['result']['done'] == 1 and [d[:3] for d in offered(body)] == [('Datenblatt Fremdwerk', 'ok', True)] and 'Kaltwerk' not in body, 'Tenant 28: only its own sheet: ' + str(offered(body)))
check('notice=suggest_documents' in location(take(foreign, body, True, [('documents[]', f"{V2}:{one(f'SELECT revision FROM libraryversion WHERE id = {V2}')}")]))
      and one(f'SELECT draftid FROM mailsuggest WHERE mailmessageid = {FOREIGN}') is None, 'A version of tenant 27 posted in tenant 28: refused')
answer = take(foreign, body, True)
draft = int(re.search(r'/mail/compose/edit/id/([0-9]+)$', location(answer)).group(1))
check([f['knowledgefileid'] for f in files(draft)] == [str(FREMD)], 'Tenant 28: taken with its own sheet')

# --- A switched mailbox: the right to edit taken away after the page: nothing taken ------------------------------------------------
request(writer, FIRST)
php(worker)
body = section(page(writer, FIRST))
php(f"$db->update('mailboxuser', ['canwork' => 0], ['mailboxid = ?' => {BOXES['team']}, 'userid = ?' => 6801]); echo 'null';")
drafts = DRAFTS()
answer = take(writer, body, True)
php(f"$db->update('mailboxuser', ['canwork' => 1], ['mailboxid = ?' => {BOXES['team']}, 'userid = ?' => 6801]); echo 'null';")
check(answer[0] == 403 and DRAFTS() == drafts and one(f'SELECT draftid FROM mailsuggest WHERE mailmessageid = {FIRST}') is None, f'No longer an editor: nothing taken ({answer[0]})')
# The page carries the token in its forms; this request leaves it out.
refused = (writer.post('/mail/index/suggest', [f for f in form(body, 'take') if f[0] != '_csrf'] + [('attach', '1')], token=False)[0], writer.get('/mail/index/suggest')[0])
# GET only reads the section for its own polling; without a message there is nothing to show.
check(refused == (403, 404) and DRAFTS() == drafts, f'No token, GET: refused {refused}')

# --- Browser: the choice in German and English, desktop and phone ------------------------------------------------------------------
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']
SCRIPT = r"""
const f=document.getElementById('f');
f.onload=async function(){
 const d=f.contentDocument,w=f.contentWindow,wait=ms=>new Promise(r=>setTimeout(r,ms));
 const until=async(test,label)=>{for(let i=0;i<300;i++){if(test())return;await wait(50);}throw new Error('timeout '+label);};
 const shown=e=>e.getClientRects().length>0;
 const fit=()=>d.documentElement.scrollWidth>f.clientWidth+1?'OVERFLOW':'FIT';
 try{
  await new Promise(r=>w.jQuery(r));
  if(/compose/.test(w.location.pathname)){
   const hint=d.querySelector('[data-mail-attachment-hint]');const before=shown(hint);
   // The picture shows the page as loaded; only the second run changes the text (it is saved).
   if(location.hash==='#shot'){hint.scrollIntoView({block:'center'});document.title='SHOT';return;}
   await until(()=>w.tinymce&&w.tinymce.get('mail-body')&&w.tinymce.get('mail-body').initialized,'editor');
   const ed=w.tinymce.get('mail-body');ed._dewawiEdited=true;ed.setContent('<p>Guten Tag, das Datenblatt folgt morgen.</p>');
   d.getElementById('mail-body').dispatchEvent(new w.Event('input',{bubbles:true}));
   await until(()=>!shown(hint),'hint');
   document.title='EDIT '+fit()+' | '+before+' '+!shown(hint);return;
  }
  const box=d.querySelector('[data-mail-reply-suggest-docs]'),with_=d.querySelector('[data-mail-reply-suggest-with]'),note=d.querySelector('[data-mail-reply-suggest-mentions]');
  box.scrollIntoView({block:'start'});
  const first=with_.textContent+' '+with_.disabled+' '+!shown(note);
  const boxes=[...box.querySelectorAll('input:checked')];boxes.forEach(b=>b.click());
  const none=with_.textContent+' '+with_.disabled+' '+!shown(note);
  boxes[0].click();
  const one=with_.textContent+' '+with_.disabled+' '+!shown(note);
  boxes[1].click();
  document.title='DOCS '+fit()+' | '+first+' | '+none+' | '+one;
 }catch(e){document.title='FAIL '+e.message;}
};
"""


def browser(target, path, width):
    (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><title>wait</title><style>body{margin:0}iframe{border:0;display:block}</style><iframe id="f" style="width:%dpx;height:100vh" src="%s"></iframe><script>%s</script>'
                                     % (width, path, SCRIPT))
    profile = '--user-data-dir=' + str(work/f'chromium-suggest-docs-{width}')
    if target:
        subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=15000', f'--window-size={width},{1100 if width > 500 else 1700}', '--screenshot=' + str(target), profile, address + '/browser.html#shot'], capture_output=True, timeout=120)
    dom = subprocess.run(chromium + ['--virtual-time-budget=15000', '--dump-dom', profile, address + '/browser.html'], capture_output=True, text=True, timeout=120).stdout
    return html.unescape((re.search(r'<title>(.*?)</title>', dom, re.S) or [None, 'no title'])[1])


# New suggestions for the pictures (the earlier ones are in drafts).
request(writer, THIRD)
request(writer, OPEN)
php(worker)
for locale in ['de_DE', 'en_US']:
    lang = locale[:2]
    words = {'de': ['Mit 2 Anlagen übernehmen false true', 'Mit 0 Anlagen übernehmen true false', 'Mit 1 Anlage übernehmen false true'],
             'en': ['Put in with 2 attachments false true', 'Put in with 0 attachments true false', 'Put in with 1 attachment false true']}[lang]
    for width in [1280, 390]:
        target = shots/f'suggest-documents-{lang}-{width}.png'
        title = browser(target, f'/mail/index/message/id/{THIRD}?actor=6801&tenant=27&locale={locale}', width)
        check(target.stat().st_size > 5000 and title.startswith('DOCS FIT') and all(word in title for word in words), f'Choice counted on the button, note while none is chosen ({lang} {width}): {title}')
        target = shots/f'suggest-documents-open-{lang}-{width}.png'
        browser(target, f'/mail/index/message/id/{OPEN}?actor=6801&tenant=27&locale={locale}#mail-reply-suggest', width)
        check(target.stat().st_size > 5000, f'Open variant shown ({lang} {width})')
title = browser(shots/'suggest-documents-hint-de-1280.png', f'/mail/compose/edit/id/{PRIVATE_DRAFT}?actor=6801&tenant=27&locale=de_DE', 1280)
check(title == 'EDIT FIT | true true', 'Editor: the note shown, gone once the text no longer says so: ' + title)
english = Session(6801, locale='en_US')
body = section(page(english, OPEN))
check('Send documents along' in text(body) and 'best ask the sender' in text(body) and 'Put in text only' in text(body), 'English texts')
php("$db->query('UPDATE mailbox SET aimode = \\'off\\' WHERE clientid IN (27, 28)'); $db->query('UPDATE mailaiaccess SET enabled = 0 WHERE clientid IN (27, 28)'); echo 'null';")
print(f'PASS: {checks} reply suggestion document, release, atomic take, MIME, tenant and browser checks; screenshots in {shots}')
