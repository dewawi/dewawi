"""Writing and answering email over loopback HTTP with the real ACL and CSRF plugins (E3): the sender of a shared mailbox
set up by an administrator (connection test without sending), the explicit send permission, the reply editor with
autosave and revisions, attachments, sending exactly once into the synthetic SMTP server (nothing relayed), the outcome
page, the reply state at the message and the contact's history, rejected requests (E3-13: no login, wrong token, GET on
changes, foreign drafts and tenants), and headless Chromium in German and English at 1280 and 390 pixels with screenshots."""
from pathlib import Path
import base64
import email
import email.policy
import html
import http.cookiejar
import json
import os
import re
import shutil
import socket
import subprocess
import sys
import threading
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid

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
    result = subprocess.run(['php'], input='<?php require ' + json.dumps(str(root/'tests/mail/bootstrap.php')) + '; $db = Mail_Model_Database::adapter(); ' + code,
                            capture_output=True, text=True, env=dict(os.environ, DEWAWI_MAIL_TEST=str(work)), timeout=60)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)
    return json.loads(result.stdout or 'null')


def control(request):
    with socket.create_connection(('127.0.0.1', smtp['control']), timeout=10) as connection:
        connection.sendall((json.dumps(request) + '\n').encode())
        return json.loads(connection.makefile().readline())


def received():
    return [dict(message, raw=base64.b64decode(message['data'])) for message in control({'op': 'state'})['messages']]


# 2701 sends as "Vertrieb Flow" (granted over HTTP below); 2702 reads it only; 2703 has no rights; actor 4 administrates
# tenant 1 without membership. Contact 2751 (number 27051) wrote a request that is assigned to it.
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
foreach ([1 => 0, 3 => 0] as $client => $parent) $db->query('INSERT IGNORE INTO client (id, parentid, company, activated) VALUES (?, ?, ?, 1)', [$client, $parent, 'Tenant ' . $client]);
$db->query('INSERT IGNORE INTO email_suppression_state (id, version) VALUES (1, 1)');
$row = static function (string $table, array $values) use ($db): int {
	foreach ($db->fetchAll("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'", [$table]) as $column) {
		$values += [$column['COLUMN_NAME'] => match (true) { str_contains($column['DATA_TYPE'], 'int') || in_array($column['DATA_TYPE'], ['decimal', 'float', 'double'], true) => 0,
			in_array($column['DATA_TYPE'], ['date', 'datetime', 'timestamp'], true) => '2026-01-01 00:00:00', default => '' }];
	}
	$db->insert($table, $values);
	return (int)$db->lastInsertId();
};
$edit = ['contacts' => ['contact' => ['view', 'add', 'edit']]];
// Only 2701 may also send with a personal account (contacts send permission); the shared mailbox needs only its own send permission.
foreach ([2701 => [1, ['contacts' => ['contact' => ['view', 'add', 'edit', 'send']]]], 2702 => [1, ['contacts' => ['contact' => ['view']]]], 2703 => [1, []], 2704 => [3, $edit]] as $id => [$client, $rights]) {
	$row('user', ['id' => $id, 'name' => 'Schreiber ' . $id, 'email' => "user$id@firma.test", 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
	if ($rights) $row('permission', ['userid' => $id, 'clientid' => $client, 'deleted' => 0] + array_map('json_encode', $rights));
}
// The tenant administrator of the fixture (actor 4), unless an earlier flow created it.
if (!$db->fetchOne('SELECT 1 FROM user WHERE id = 4')) $row('user', ['id' => 4, 'name' => 'Admin 4', 'password' => 'fixture', 'clientid' => 1, 'admin' => 1, 'activated' => 1, 'deleted' => 0]);
// 2701 also has a personal account in the profile (port 465 is not served here; only the editor uses it).
$db->update('user', ['smtphost' => 'mail.test', 'smtpuser' => 'schreiber@firma.test', 'emailsender' => 'Schreiber 2701', 'emailsignature' => '<p>Persönlich 2701</p>'], ['id = ?' => 2701]);
$db->update('user', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'user', $db->fetchRow('SELECT * FROM user WHERE id = 2701'), 'personal-2701')], ['id = ?' => 2701]);
$row('contact', ['id' => 2751, 'contactid' => 27051, 'catid' => 0, 'name1' => 'Flow Kälte GmbH', 'clientid' => 1, 'deleted' => 0]);
$row('email', ['module' => 'contacts', 'controller' => 'contact', 'parentid' => 2751, 'email' => 'einkauf@flow-kaelte.test', 'password' => 'fixture', 'clientid' => 1, 'deleted' => 0]);
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Vertrieb Flow', 'address' => 'vertrieb-flow@firma.test', 'type' => 'shared', 'created' => $now]);
$box = (int)$db->lastInsertId();
$db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => 2702, 'canwork' => 0, 'created' => $now]);
$n = 0;
$add = static function (string $subject) use ($db, $now, $box, &$n): int {
	$n++;
	$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => $box, 'sourcekey' => hash('sha256', 'composeflow' . $n), 'source' => 'import', 'folder' => 'INBOX', 'subject' => $subject, 'fromname' => 'Eva Einkauf',
		'fromaddress' => 'einkauf@flow-kaelte.test', 'recipients' => json_encode([['name' => '', 'address' => 'vertrieb-flow@firma.test']]), 'messageid' => 'anfrage' . $n . '@flow-kaelte.test',
		'bodytext' => "Guten Tag,\nbitte ein Angebot für {name}.", 'searchtext' => $subject, 'receivedutc' => gmdate('Y-m-d H:i:s', strtotime('2026-12-14 09:00:00 UTC') + $n * 60), 'seenatimport' => 0,
		'parsestatus' => 'complete', 'rawpath' => 'files/mail/composeflow/' . $n, 'rawsize' => 1, 'rawsha256' => str_repeat('c', 64), 'created' => $now]);
	$id = (int)$db->lastInsertId();
	$db->insert('mailmessagelink', ['clientid' => 1, 'mailmessageid' => $id, 'targettype' => 'contact', 'targetclientid' => 1, 'targetid' => 2751, 'created' => $now, 'createdby' => 2702]);
	return $id;
};
$request = $add('Anfrage Kälteanlage');
$browser = [];
foreach (['de_DE', 'en_US'] as $locale) foreach ([1280, 390] as $width) $browser[$locale . $width] = $add('Anfrage Kühlzelle (' . $locale . ' ' . $width . ')');
echo json_encode(compact('box', 'request', 'browser'));
''')
BOX, REQUEST = seed['box'], seed['request']
# The browser checks of lost connections (compose_offline.py) continue on this fixture.
(work/'compose-flow.json').write_text(json.dumps({'box': BOX, 'request': REQUEST}))


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Session:
    def __init__(self, actor, tenant=1, locale='de_DE', base=None):
        self.base = base or address
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        status, body, _ = self.get(f'/mail/index?actor={actor}&tenant={tenant}&locale={locale}')
        self.token = re.search(r'name="dewawi-csrf-token" content="([^"]+)"', body).group(1)

    def open(self, path, data=None, headers=None):
        request = urllib.request.Request(self.base + path, data=data, headers=headers or {}, method='POST' if data is not None else 'GET')
        try:
            response = self.opener.open(request, timeout=60)
        except urllib.error.HTTPError as error:
            response = error
        return response.status, response.read().decode(), response.headers

    def get(self, path):
        return self.open(path)

    def post(self, path, fields, token=True, headers=None):
        fields = list(fields.items()) if isinstance(fields, dict) else list(fields)
        return self.open(path, urllib.parse.urlencode(fields + ([('_csrf', self.token)] if token else [])).encode(), dict({'Content-Type': 'application/x-www-form-urlencoded'}, **(headers or {})))

    def upload(self, path, fields, name, content):
        boundary = uuid.uuid4().hex
        body = b''.join(f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n'.encode() for key, value in list(fields) + [('_csrf', self.token)])
        body += f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="{name}"\r\nContent-Type: application/octet-stream\r\n\r\n'.encode() + content + f'\r\n--{boundary}--\r\n'.encode()
        return self.open(path, body, {'Content-Type': 'multipart/form-data; boundary=' + boundary})


def editor(body):
    """The editor form's fields as the browser would post them (hidden fields, inputs, the body, checked targets)."""
    form = re.search(r'<form class="dw-mail-compose"(.*?)</form>', body, re.S).group(1)
    fields = [(n, html.unescape(v)) for n, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', form)]
    fields += [(n, html.unescape(v)) for n, v in re.findall(r'<input class="dw-input" id="[^"]+" name="([^"]+)"[^>]*? value="([^"]*)"', form)]
    fields += [('body', html.unescape(re.search(r'<textarea class="editor" id="mail-body" name="body"[^>]*>(.*?)</textarea>', form, re.S).group(1)))]
    fields += [('targets[]', html.unescape(v)) for v in re.findall(r'<input type="checkbox" name="targets\[\]" value="([^"]+)" checked>', form)]
    return fields


def replace(fields, **values):
    return [(n, values.pop(n) if n in values else v) for n, v in fields] + list(values.items())


def drafts():
    return php("echo json_encode($db->fetchAll('SELECT id, userid, revision, state, subject FROM maildraft WHERE clientid = 1 ORDER BY id'));")


xhr = {'X-Requested-With': 'XMLHttpRequest'}
admin, writer, reader, nobody = Session(4), Session(2701), Session(2702), Session(2703)
control({'op': 'reset'})

# E3-03 over the real route: an added member works without sending; only the explicit operation grants it.
right = lambda user: php(f"echo json_encode($db->fetchRow('SELECT canwork, cansend FROM mailboxuser WHERE mailboxid = {BOX} AND userid = {user}') ?: null);")
check(admin.get(f'/mail/mailbox/member/id/{BOX}')[0] == 405 and admin.post(f'/mail/mailbox/member/id/{BOX}', {'user': '2701', 'op': 'add', 'canwork': '1'}, token=False)[0] == 403 and right(2701) is None,
      'Member changes only by POST with the token')
status, _, headers = admin.post(f'/mail/mailbox/member/id/{BOX}', {'user': '2701', 'op': 'add', 'canwork': '1'})
check(status == 302 and right(2701) == {'canwork': '1', 'cansend': '0'}, 'Added without the send permission (form without the field): ' + str((status, headers.get('Location'), right(2701))))
admin.post(f'/mail/mailbox/member/id/{BOX}', {'user': '2701', 'op': 'send'})
check(right(2701) == {'canwork': '1', 'cansend': '1'} and right(2702) == {'canwork': '0', 'cansend': '0'}, 'Explicit send permission for one member')
check(writer.post(f'/mail/mailbox/member/id/{BOX}', {'user': '2702', 'op': 'send'})[0] in (403, 404) and right(2702)['cansend'] == '0', 'Members cannot grant the permission')

# E3-04 over the real route: the shared sender with its own account, tested by login only, the password never shown.
account = smtp['accounts']['second']
sender = {'sendmode': 'own', 'sendaddress': 'vertrieb-flow@firma.test', 'sendername': 'Vertrieb Flow GmbH', 'sendsignature': '<p>Ihr Vertrieb</p>', 'smtphost': 'mail.test', 'smtpport': str(smtp['port']),
          'smtpsecure': 'ssl', 'smtpuser': account['user']}
check(admin.get(f'/mail/mailbox/sender/id/{BOX}')[0] == 405 and writer.post(f'/mail/mailbox/sender/id/{BOX}', sender | {'smtppass': account['password']})[0] in (403, 404), 'Only administrators set a sender, by POST')
status, _, headers = admin.post(f'/mail/mailbox/sender/id/{BOX}', sender | {'smtppass': 'wrong-password'})
check(status == 302 and 'sender_failed' in headers['Location'] and php(f"echo json_encode($db->fetchOne('SELECT sendmode FROM mailbox WHERE id = {BOX}'));") is None, 'Refused login: nothing stored')
status, _, headers = admin.post(f'/mail/mailbox/sender/id/{BOX}', sender | {'smtppass': account['password']})
state = control({'op': 'state'})
check(status == 302 and 'sender_failed' not in headers['Location'] and not state['messages'] and not [line for line in state['log'] if re.match(r'(MAIL|RCPT|DATA)', line)], 'Tested by login, nothing sent')
status, page, _ = admin.get(f'/mail/mailbox/view/id/{BOX}')
check(status == 200 and 'vertrieb-flow@firma.test' in page and account['password'] not in page and 'v2:' not in page, 'Sender shown without its password')

# E3-13: no login, wrong token, GET on changes, rights.
reply = f'/mail/compose/edit?kind=reply&source={REQUEST}'
check(Session(2701).get(reply + '&guest=1')[0] == 302, 'No login: to the sign-in page')
for action in ['save', 'upload', 'unfile', 'discard', 'adopt', 'send', 'again', 'copy', 'contacts', 'hints']:
    status, _, headers = writer.get(f'/mail/compose/{action}')
    check(status == 405 and headers.get('Allow') == 'POST', 'GET refused: ' + action + ' ' + str((status, headers.get('Allow'))))
check(writer.post('/mail/compose/save', {'id': '0', 'revision': '0', 'subject': 'x'}, token=False)[0] == 403 and writer.post('/mail/compose/save', {'id': '0', 'subject': 'x', '_csrf': 'wrong'}, token=False)[0] == 403 and not drafts(),
      'Wrong or missing token: nothing stored')
check(nobody.get('/mail/compose/edit')[0] == 403 and reader.get(reply)[0] == 403 and reader.post('/mail/compose/save', {'id': '0', 'revision': '0', 'kind': 'new', 'subject': 'x'}, headers=xhr)[0] == 403,
      'No sender, no editor; readers cannot answer')

# The reply editor: prefilled from the message, the sender shown, the message's assignment suggested but not chosen
# (5.2), the answers sent so far remembered, nothing stored yet.
status, page, _ = writer.get(reply)
fields = editor(page)
check(status == 200 and ('recipients', 'einkauf@flow-kaelte.test') in fields and ('subject', 'AW: Anfrage Kälteanlage') in fields and ('targets[]', 'contact:2751') not in fields
      and 'name="targets[]" value="contact:2751">' in page and ('seen', '0') in fields and ('identity', f'mailbox:{BOX}') in fields
      and 'Vertrieb Flow GmbH &lt;vertrieb-flow@firma.test&gt;' in page and 'Ihr Vertrieb' in page and not drafts(), 'Reply prefilled: ' + str(fields))
check('{name}' in page and 'vertrieb-flow@firma.test' not in dict(fields)['recipients'], 'Quote untouched, placeholders not replaced, own address never a recipient')
# E3-06 hints in the editor: a pure marketing suppression is named next to the address (prefilled or typed), a bounce as
# blocked; the request carries the addresses in its body only and needs the token and a usable sender.
marketing = php(f'''
$protection = new DEEC_Emailsuppression($db);
$protection->suppress(1, 'werbung@flow-kaelte.test', 'unsubscribe');
$protection->suppress(1, 'bounce@flow-kaelte.test', 'bounce');
$row = $db->fetchRow('SELECT * FROM mailmessage WHERE id = {REQUEST}');
unset($row['id']);
$db->insert('mailmessage', array_replace($row, ['sourcekey' => hash('sha256', 'composeflow-werbung'), 'fromaddress' => 'werbung@flow-kaelte.test', 'messageid' => 'werbung@flow-kaelte.test', 'subject' => 'Frage zur Lieferung']));
echo json_encode((int)$db->lastInsertId());
''')
status, page, _ = writer.get(f'/mail/compose/edit?kind=reply&source={marketing}')
check(status == 200 and re.search(r'data-mail-hints="recipients"[^>]*>\s*<li class="dw-mail-hint dw-mail-hint--marketing">werbung@flow-kaelte.test: Für diese Adresse ist Werbung gesperrt.</li>', page)
      and 'data-mail-hints="cc"' in page and not drafts(), 'Prefilled reply shows the marketing hint next to the address')
status, body, _ = writer.post('/mail/compose/hints', {'recipients': 'Werbung@Flow-Kaelte.test, einkauf@flow-kaelte.test', 'cc': '', 'bcc': 'bounce@flow-kaelte.test'}, headers=xhr)
hints = json.loads(body)['hints'] if status == 200 else body
check(hints == [{'field': 'recipients', 'address': 'werbung@flow-kaelte.test', 'state': 'marketing', 'text': 'Für diese Adresse ist Werbung gesperrt.'},
                {'field': 'bcc', 'address': 'bounce@flow-kaelte.test', 'state': 'blocked', 'text': 'Gesperrt wegen eines Zustellfehlers, einer Beschwerde oder eines ungeklärten Grunds – an diese Adresse wird nicht versendet.'}], 'Hints by field: ' + str(hints))
check(writer.post('/mail/compose/hints', {'recipients': 'werbung@flow-kaelte.test'}, token=False)[0] == 403 and reader.post('/mail/compose/hints', {'recipients': 'werbung@flow-kaelte.test'}, headers=xhr)[0] == 403
      and nobody.post('/mail/compose/hints', {'recipients': 'werbung@flow-kaelte.test'}, headers=xhr)[0] == 403 and Session(2704, 3).post('/mail/compose/hints', {'recipients': 'werbung@flow-kaelte.test'}, headers=xhr)[0] == 403,
      'Hints only with the token and a usable sender of the own tenant')
# Autosave: nothing for an untouched new message, then the first change creates the draft; a stale revision is refused.
status, page, _ = writer.get('/mail/compose/edit')
status, body, _ = writer.post('/mail/compose/save', editor(page), headers=xhr)
check(status == 200 and json.loads(body)['id'] == 0 and not drafts(), 'A new message with only its signature is never stored')
status, body, _ = writer.post('/mail/compose/save', replace(fields, subject='AW: Anfrage Kälteanlage – Angebot'), headers=xhr)
saved = json.loads(body)
check(status == 200 and saved['ok'] and saved['revision'] == 1 and drafts()[0]['userid'] == '2701', 'First change stores the draft')
DRAFT = saved['id']
fields = replace(fields, id=str(DRAFT), revision='1', subject='AW: Anfrage Kälteanlage – Angebot')
status, body, _ = writer.post('/mail/compose/save', replace(fields, cc='technik@flow-kaelte.test'), headers=xhr)
check(json.loads(body)['revision'] == 2, 'Next revision')
status, body, _ = writer.post('/mail/compose/save', replace(fields, subject='Später Stand'), headers=xhr)
check(status == 409 and json.loads(body)['error'] == 'MAIL_DRAFT_CONFLICT' and drafts()[0]['subject'] == 'AW: Anfrage Kälteanlage – Angebot', 'A late or second window never overwrites the newer state')
# Foreign drafts and tenants: indistinguishable from missing ones.
check(reader.get(f'/mail/compose/edit/id/{DRAFT}')[0] in (403, 404) and admin.get(f'/mail/compose/edit/id/{DRAFT}')[0] in (403, 404) and Session(2704, 3).get(f'/mail/compose/edit/id/{DRAFT}')[0] in (403, 404)
      and Session(2701, 3).get(f'/mail/compose/edit/id/{DRAFT}')[0] == 403, 'Foreign users and tenants never open the draft: ' + str([reader.get(f'/mail/compose/edit/id/{DRAFT}')[0], admin.get(f'/mail/compose/edit/id/{DRAFT}')[0],
      Session(2704, 3).get(f'/mail/compose/edit/id/{DRAFT}')[0], Session(2701, 3).get(f'/mail/compose/edit/id/{DRAFT}')[0]]))
check(Session(2704, 3).post('/mail/compose/discard', {'id': str(DRAFT), 'revision': '2'})[0] in (403, 404) and drafts()[0]['state'] == 'open', 'Nor discard it')
# Resumed after a new sign-in: the stored state with its revision.
status, page, _ = Session(2701).get(f'/mail/compose/edit/id/{DRAFT}')
fields = editor(page)
check(('revision', '2') in fields and ('cc', 'technik@flow-kaelte.test') in fields and 'Entwurf gespeichert' in page, 'Resumed with the saved state')

# Attachments: a selected file is stored with the shown state; removing it deletes only the draft's own file.
pdf = b'%PDF-1.4\n% compose flow\n%%EOF\n'
status, _, headers = writer.upload('/mail/compose/upload', replace(fields, subject='Mit Anlage'), 'Angebot 27051.pdf', pdf)
check(status == 302 and headers['Location'] == f'/mail/compose/edit/id/{DRAFT}?notice=uploaded', 'Uploaded: ' + headers.get('Location', ''))
status, page, _ = writer.get(f'/mail/compose/edit/id/{DRAFT}?notice=uploaded')
fields = editor(page)
check('Angebot 27051.pdf' in page and ('subject', 'Mit Anlage') in fields and ('revision', '4') in fields, 'Input kept, file listed: ' + str(dict(fields)['revision']))
status, _, headers = writer.upload('/mail/compose/upload', fields, 'programm.exe', b'MZ\x90\x00')
check('error=MAIL_COMPOSE_' in headers.get('Location', '') and 'programm.exe' not in writer.get(f'/mail/compose/edit/id/{DRAFT}')[1], 'Unsupported file refused')
status, page, _ = writer.get(f'/mail/compose/edit/id/{DRAFT}')
fields = editor(page)
file_id = re.search(r'name="remove" value="([0-9]+)"', page).group(1)
writer.upload('/mail/compose/upload', fields, 'Zweite Anlage.pdf', pdf + b'% 2\n')
status, page, _ = writer.get(f'/mail/compose/edit/id/{DRAFT}')
fields = editor(page)
second = [v for v in re.findall(r'name="remove" value="([0-9]+)"', page) if v != file_id][0]
paths = php(f"echo json_encode($db->fetchCol('SELECT path FROM maildraftfile WHERE draftid = {DRAFT} ORDER BY id'));")
status, _, headers = writer.post('/mail/compose/unfile', fields + [('remove', second)])
check(status == 302 and 'notice=unfiled' in headers['Location'] and not (work/paths[1]).exists() and (work/paths[0]).exists(), 'Removed file deleted, the other kept')
check(not str(paths[0]).startswith(('public', 'files/public')) and writer.get('/' + paths[0])[0] == 404, 'Private files never served directly')

# Sending: exactly the shown state, once; a repeated request answers with the known attempt.
status, page, _ = writer.get(f'/mail/compose/edit/id/{DRAFT}')
# The suggested assignment chosen explicitly by the author.
fields = replace(editor(page), bcc='Chef@Flow-Kaelte.test, einkauf@flow-kaelte.test', subject='AW: Anfrage Kälteanlage – Ihr Angebot') + [('targets[]', 'contact:2751')]
status, _, headers = writer.post('/mail/compose/send', fields)
location = headers.get('Location', '')
check(status == 302 and re.fullmatch(r'/mail/compose/view/id/[0-9]+', location), 'Sent, to the outcome: ' + location)
# The repeated form names the revision before sending; the draft is closed meanwhile and leads to its attempt.
again = writer.post('/mail/compose/send', fields)[2].get('Location', '')
check(again == f'/mail/compose/edit/id/{DRAFT}' and writer.get(again)[2].get('Location') == location and len(received()) == 1, 'Double submit: one message, the same outcome: ' + again)
SEND = int(location.rsplit('/', 1)[1])
message = received()[0]
raw = message['raw'].decode().replace('\r\n', '\n')
check(message['to'] == ['einkauf@flow-kaelte.test', 'technik@flow-kaelte.test', 'chef@flow-kaelte.test'] and message['from'] == 'vertrieb-flow@firma.test', 'Envelope: ' + str(message['to']))
check(re.search(r'^From: Vertrieb Flow GmbH <vertrieb-flow@firma.test>$', raw, re.M) and 'Subject: =?utf-8?' in raw.replace('UTF-8', 'utf-8') and 'In-Reply-To: <anfrage1@flow-kaelte.test>' in raw
      and not re.search(r'^(Bcc|X-DEWAWI)', raw, re.M | re.I) and 'chef@' not in raw.lower() and 'Angebot 27051.pdf' in raw and base64.b64encode(pdf).decode() in raw.replace('\n', ''), 'Received bytes')
status, page, _ = writer.get(location)
check(status == 200 and 'Vom Mailserver angenommen' in page and 'Chef@Flow-Kaelte.test'.lower() in page.lower(), 'Outcome with the accepted state, Bcc shown to the author')
check(reader.get(location)[0] == 404 and admin.get(location)[0] in (403, 404) and Session(2704, 3).get(location)[0] in (403, 404), 'Only the author sees the attempt')
check(writer.get(f'/mail/compose/edit/id/{DRAFT}')[2].get('Location') == location and writer.post('/mail/compose/save', replace(fields, subject='Nachher'), headers=xhr)[0] == 410, 'Sent draft closed, no revival')
# The reply is shown at the message for every reader; the author's history of the contact lists the send, others' do not.
status, page, _ = reader.get(f'/mail/index/message/id/{REQUEST}')
check('Beantwortet von Schreiber 2701' in page and 'kind=reply' not in page, 'Reply state for readers, no answer links without the send permission')
check('kind=reply' in writer.get(f'/mail/index/message/id/{REQUEST}')[1], 'Answer links for the sender')
# The contact page names the contact by its record ID (js/global.js).
history = lambda session: session.post('/contacts/email/index/contactid/2751', {}, headers=xhr)[1]
check(f'/mail/compose/view/id/{SEND}' in history(writer) and f'/mail/compose/view/id/{SEND}' not in history(reader), 'History: the author sees the sent message, a colleague does not')
check(not [line for line in (work/'http.log').read_text().splitlines() if re.search(r'flow-kaelte|%40|@', line.split(': ', 1)[-1]) and ('GET' in line or 'POST' in line)], 'No address in any request line')

# The message as sent cannot be stored (the send folder below files/mail replaced by a link): nothing is handed over, the
# outcome names the cause and offers the draft (DE/EN, 1280/390 px); after the correction it is sent again, accepted once.
folder = work/php("echo json_encode('files/mail/' . (new DEEC_Directory())->getShortUrl(1) . '/send');")
folder.rename(folder.with_name('send.kept'))
(work/'elsewhere-flow').mkdir()
folder.symlink_to(work/'elsewhere-flow', target_is_directory=True)
before = len(received())
status, page, _ = writer.get(f'/mail/compose/edit?identity=mailbox:{BOX}')
status, _, headers = writer.post('/mail/compose/send', replace(editor(page), identity=f'mailbox:{BOX}', recipients='einkauf@flow-kaelte.test', subject='Ohne Ablage', body='<p>Ablage fehlt</p>'))
stopped = headers.get('Location', '')
status, page, _ = writer.get(stopped)
reopen = re.search(r'href="(/mail/compose/edit/id/[0-9]+)"', page)
alert = re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', (re.search(r'dw-mail-send-result.*?</div>', page, re.S) or re.search('', '')).group(0)))
check(status == 200 and 'Nicht gesendet' in alert and 'Die Nachricht konnte vor dem Versand nicht gespeichert werden' in alert and 'Versandkontext' not in alert and 'Entwurf bearbeiten' in alert and reopen
      and len(received()) == before and not list((work/'elsewhere-flow').iterdir()), 'Storage unavailable: nothing handed over, the cause named, the draft offered: ' + str([stopped, status, len(received()) - before, alert[:300]]))
for locale in ['de_DE', 'en_US']:
    for width in [1280, 390]:
        target = work/'screenshots'/f'compose-storage-{locale[:2]}-{width}.png'
        target.parent.mkdir(exist_ok=True)
        subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server', '--hide-scrollbars', '--virtual-time-budget=10000',
                        f'--window-size={width},{900 if width > 500 else 1400}', '--screenshot='+str(target), '--user-data-dir='+str(work/f'chromium-compose-storage-{width}'),
                        address+f'{stopped}?actor=2701&tenant=1&locale={locale}'], capture_output=True, timeout=90)
        check(target.stat().st_size > 5000, 'Screenshot ' + target.name)
check('could not be stored before sending' in Session(2701, 1, 'en_US').get(stopped)[1], 'The same in English')
folder.unlink()
folder.with_name('send.kept').rename(folder)
status, page, _ = writer.get(reopen.group(1))
status, _, headers = writer.post('/mail/compose/send', editor(page))
check(status == 302 and 'Vom Mailserver angenommen' in writer.get(headers.get('Location', ''))[1] and len(received()) == before + 1, 'After the correction the draft is sent again, accepted once')

# E3-09: a new message sent at once, before any save. The editor names it with its token: a repeated request, a lost
# answer and parallel requests (a second PHP server with several worker processes, two sessions of the same user) give
# one draft, one attempt and one handoff; a form without the token or a changed state under a sent release is stored as
# a draft and never sent; two messages begun separately with the same content are sent twice.
def first_send(subject):
    status, page, _ = writer.get(f'/mail/compose/edit?identity=mailbox:{BOX}')
    fields = replace(editor(page), identity=f'mailbox:{BOX}', recipients='einkauf@flow-kaelte.test', subject=subject, body='<p>Sofort gesendet</p>')
    return fields, dict(fields)['token']


def by_token(token):
    return php(f"echo json_encode($db->fetchAll('SELECT d.id, d.state, d.revision, (SELECT COUNT(*) FROM mailsend s WHERE s.draftid = d.id) AS sends FROM maildraft d WHERE d.token = ?', ['{token}']));")


def follow(session, location):
    seen = [location]
    while location and not re.fullmatch(r'/mail/compose/view/id/[0-9]+', location.split('?')[0]) and len(seen) < 5:
        location = session.get(location)[2].get('Location', '')
        seen.append(location)
    return seen[-1]


control({'op': 'reset'})
fields, token = first_send('Sofort nacheinander')
check(re.fullmatch(r'[0-9a-f]{32}', token) and dict(fields)['id'] == '0' and not by_token(token), 'A new editor carries its token and stores nothing')
first = writer.post('/mail/compose/send', fields)[2].get('Location', '')
second = writer.post('/mail/compose/send', fields)[2].get('Location', '')
rows = by_token(token)
check(re.fullmatch(r'/mail/compose/view/id/[0-9]+', first) and follow(writer, second) == first and len(rows) == 1 and rows[0]['state'] == 'sent' and rows[0]['sends'] == '1' and len(received()) == 1,
      'The same unsaved form twice: one draft, one attempt, one handoff: ' + str((first, second, rows)))
status, _, headers = writer.post('/mail/compose/send', replace(fields, subject='Sofort nacheinander – geändert'))
copy = re.fullmatch(r'/mail/compose/edit/id/([0-9]+)\?notice=copied', headers.get('Location', ''))
check(copy and int(copy.group(1)) != int(rows[0]['id']) and 'gesendet wurde nichts davon' in writer.get(headers['Location'])[1] and len(received()) == 1, 'A changed state under the sent release is kept as a new draft, not sent')
status, _, headers = writer.post('/mail/compose/send', [(n, v) for n, v in first_send('Ohne Kennung')[0] if n != 'token'])
check(re.fullmatch(r'/mail/compose/edit/id/[0-9]+\?notice=resend', headers.get('Location', '')) and len(received()) == 1, 'Without the token: stored, shown, not sent: ' + headers.get('Location', ''))
# The answer is lost: the connection closes before the response; the repeated request finds the known attempt.
fields, token = first_send('Antwort verloren')
body = urllib.parse.urlencode(fields + [('_csrf', writer.token)]).encode()
jar = next(h.cookiejar for h in writer.opener.handlers if isinstance(h, urllib.request.HTTPCookieProcessor))
with socket.create_connection(('127.0.0.1', int(address.rsplit(':', 1)[1])), timeout=10) as raw:
    raw.sendall(b'POST /mail/compose/send HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Type: application/x-www-form-urlencoded\r\nContent-Length: ' + str(len(body)).encode()
                + b'\r\nCookie: ' + '; '.join(f'{c.name}={c.value}' for c in jar).encode() + b'\r\nConnection: close\r\n\r\n' + body)
for _ in range(100):
    if by_token(token) and by_token(token)[0]['state'] == 'sent':
        break
    time.sleep(.1)
again = follow(writer, writer.post('/mail/compose/send', fields)[2].get('Location', ''))
rows = by_token(token)
check(len(rows) == 1 and rows[0]['sends'] == '1' and re.fullmatch(r'/mail/compose/view/id/[0-9]+', again) and len(received()) == 2, 'Lost answer, request repeated: the known attempt, no second handoff: ' + str((again, rows)))
# Real parallelism: the same fixture in a PHP server with five worker processes.
with socket.socket() as probe:
    probe.bind(('127.0.0.1', 0))
    parallel_port = probe.getsockname()[1]
parallel = subprocess.Popen(['php', '-S', f'127.0.0.1:{parallel_port}', str(root/'tests/mail/router.php')], env=dict(os.environ, DEWAWI_MAIL_TEST=str(work), DEWAWI_MAIL_REMOTE=address, PHP_CLI_SERVER_WORKERS='5'),
                            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
try:
    for _ in range(100):
        try:
            socket.create_connection(('127.0.0.1', parallel_port), timeout=.2).close()
            break
        except OSError:
            time.sleep(.05)
    base = f'http://127.0.0.1:{parallel_port}'
    sessions = [Session(2701, base=base), Session(2701, base=base)]
    check(sessions[0].token != sessions[1].token, 'Two independent sessions of the same user')

    def burst(count, subject, autosave=False):
        status, page, _ = sessions[0].get(f'/mail/compose/edit?identity=mailbox:{BOX}')
        fields = replace(editor(page), identity=f'mailbox:{BOX}', recipients='einkauf@flow-kaelte.test', subject=subject, body='<p>Parallel</p>')
        results, spans, gate = [None] * count, [None] * count, threading.Barrier(count)

        def run(index):
            session = sessions[index % 2]
            gate.wait()
            started = time.monotonic()
            if autosave and index == 0:
                results[index] = session.post('/mail/compose/save', replace(fields, body='<p>Parallel (Autosave)</p>'), headers=xhr)[0]
            else:
                results[index] = session.post('/mail/compose/send', fields)[2].get('Location', '')
            spans[index] = (started, time.monotonic())
        threads = [threading.Thread(target=run, args=(i,)) for i in range(count)]
        [thread.start() for thread in threads]
        [thread.join() for thread in threads]
        overlap = max(start for start, _ in spans) < min(end for _, end in spans)
        return dict(fields)['token'], results, overlap

    for count in [2, 5]:
        before = len(received())
        token, results, overlap = burst(count, f'Parallel {count}')
        rows = by_token(token)
        views = {follow(sessions[i % 2], location) for i, location in enumerate(results)}
        check(overlap and len(rows) == 1 and rows[0]['state'] == 'sent' and rows[0]['sends'] == '1' and len(views) == 1 and len(received()) - before == 1,
              f'{count} parallel first sends in two sessions: one draft, one attempt, one handoff: ' + str((overlap, rows, results)))
    before = len(received())
    token, results, overlap = burst(3, 'Parallel mit Autosave', autosave=True)
    rows = by_token(token)
    sent = received()[before:]
    check(overlap and len(rows) == 1 and rows[0]['sends'] == '1' and len(sent) == 1 and results[0] in (200, 409, 410), 'Autosave overlapping two sends: one draft, one handoff: ' + str((rows, results)))
    # Two messages begun separately with the same content: two handoffs.
    before = len(received())
    for _ in range(2):
        status, page, _ = sessions[0].get(f'/mail/compose/edit?identity=mailbox:{BOX}')
        sessions[0].post('/mail/compose/send', replace(editor(page), identity=f'mailbox:{BOX}', recipients='einkauf@flow-kaelte.test', subject='Zweimal gleich', body='<p>Gleich</p>'))
    check(len(received()) - before == 2, 'Two separately begun identical messages: two handoffs')
finally:
    parallel.terminate()
    parallel.wait(timeout=10)
print(f'First send before any save: {len(received())} handoffs in total, parallel server with 5 workers')

# Further personal senders over the real routes: 2706 has the profile's account and the setup permission; its personal
# IMAP mailbox "Lena Flow D" has no sender of its own, so an answer from it needs a deliberate choice.
lena = php(r'''
$now = gmdate('Y-m-d H:i:s');
$db->insert('user', ['id' => 2706, 'name' => 'Lena Flow', 'email' => 'user2706@firma.test', 'password' => 'fixture', 'clientid' => 1, 'admin' => 0, 'activated' => 1, 'deleted' => 0, 'created' => $now]);
$db->insert('permission', ['userid' => 2706, 'clientid' => 1, 'deleted' => 0, 'contacts' => json_encode(['contact' => ['view', 'add', 'edit', 'send']]), 'mail' => json_encode(['mailbox' => ['view', 'add', 'edit']])]);
$db->update('user', ['smtphost' => 'mail.test', 'smtpuser' => 'lena-flow@firma.test', 'emailsender' => 'Lena Flow', 'emailsignature' => '<p>Lena persönlich</p>'], ['id = ?' => 2706]);
$db->update('user', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'user', $db->fetchRow('SELECT * FROM user WHERE id = 2706'), 'personal-2706')], ['id = ?' => 2706]);
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Lena Flow D', 'address' => 'lena-d@firma.test', 'type' => 'personal', 'owneruserid' => 2706, 'imaphost' => 'mail.test', 'imapport' => 993, 'imapsecurity' => 'tls',
	'imapuser' => 'lena-d@firma.test', 'syncenabled' => 0, 'created' => $now]);
$box = (int)$db->lastInsertId();
$db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => 2706, 'created' => $now]);
$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => $box, 'sourcekey' => hash('sha256', 'composeflow-lena'), 'source' => 'import', 'folder' => 'INBOX', 'subject' => 'Frage an Lena D', 'fromname' => 'Eva Einkauf',
	'fromaddress' => 'einkauf@flow-kaelte.test', 'recipients' => json_encode([['name' => '', 'address' => 'lena-d@firma.test']]), 'messageid' => 'lena-d@flow-kaelte.test', 'bodytext' => 'Frage', 'searchtext' => 'Frage',
	'receivedutc' => $now, 'seenatimport' => 0, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/composeflow/lena', 'rawsize' => 1, 'rawsha256' => str_repeat('d', 64), 'created' => $now]);
echo json_encode(['box' => $box, 'message' => (int)$db->lastInsertId()]);
''')
LENA = Session(2706)
status, page, _ = LENA.get('/mail/mailbox/index')
check(status == 200 and '/mail/mailbox/edit/type/sender' in page and '/mail/mailbox/edit/type/sender' not in reader.get('/mail/mailbox/index')[1], 'Further sender offered to users with the setup permission only')
status, page, _ = LENA.get('/mail/mailbox/edit/type/sender')
check(status == 200 and 'action="/mail/mailbox/sender"' in page and 'name="sendmode" value="own"' in page and 'value="client"' not in page and 'required' in page, 'Form of a further sender: own account only')
account = smtp['accounts']['sendera']
further = {'sendaddress': 'lena-vertrieb@firma.test', 'sendername': 'Lena Vertrieb', 'smtphost': 'mail.test', 'smtpport': str(smtp['port']), 'smtpsecure': 'ssl', 'smtpuser': account['user']}
created = lambda: php("echo json_encode($db->fetchOne(\"SELECT id FROM mailbox WHERE address = 'lena-vertrieb@firma.test'\") ?: null);")
check(LENA.get('/mail/mailbox/sender')[0] == 405 and LENA.post('/mail/mailbox/sender', further | {'smtppass': account['password']}, token=False)[0] == 403
      and writer.post('/mail/mailbox/sender', further | {'smtppass': account['password']})[0] == 403 and created() is None, 'Only by POST with the token and the setup permission')
status, page, _ = LENA.post('/mail/mailbox/sender', further | {'smtppass': 'falsch-' + account['password'][:4]})
check(status == 422 and 'lena-vertrieb@firma.test' in page and account['password'][:4] not in page and created() is None, 'Refused login: the form again with its inputs, without the password, nothing stored')
status, _, headers = LENA.post('/mail/mailbox/sender', further | {'smtppass': account['password']})
FURTHER = created()
check(status == 302 and headers['Location'].startswith(f'/mail/mailbox/view/id/{FURTHER}'), 'Further sender created after its connection test: ' + str((status, headers.get('Location'))))
status, page, _ = LENA.get(f'/mail/mailbox/view/id/{FURTHER}')
check(status == 200 and 'Nur Versand' in page and 'id="mail-sender"' in page and 'value="client"' not in page and account['password'] not in page and 'v2:' not in page, 'Shown as sending only, with its sender form, without secrets')
status, page, _ = LENA.get('/mail/compose/edit')
options = re.findall(r'<option value="([^"]*)"[^>]*?( selected)?>', re.search(r'<select[^>]*id="mail-identity".*?</select>', page, re.S).group(0))
check(options == [('user', ' selected'), (f'mailbox:{FURTHER}', '')], 'New message: the profile preselected, the further sender offered: ' + str(options))
status, page, _ = LENA.get(f'/mail/compose/edit?kind=reply&source={lena["message"]}')
select = re.search(r'<select[^>]*id="mail-identity"[^>]*>.*?</select>', page, re.S).group(0)
check('required' in select and re.findall(r'<option value="([^"]*)"[^>]*?( selected)?>', select) == [('', ' selected'), ('user', ''), (f'mailbox:{FURTHER}', '')], 'Answer from an unassigned mailbox: nothing preselected, a choice required')
fields = editor(page)
status, body, _ = LENA.post('/mail/compose/save', replace(fields, identity='', subject='Re: Frage an Lena D'), headers=xhr)
check(status == 422 and json.loads(body)['error'] == 'MAIL_COMPOSE_SENDER_CHOOSE' and 'Absender' in json.loads(body)['message'], 'Saving without a sender asks for one')
before = len(received())
status, _, headers = LENA.post('/mail/compose/send', replace(fields, identity=f'mailbox:{FURTHER}', body='<p>Antwort mit gewähltem Absender</p>'))
sent = received()[before:]
check(status == 302 and len(sent) == 1 and sent[0]['from'] == 'lena-vertrieb@firma.test' and b'In-Reply-To: <lena-d@flow-kaelte.test>' in sent[0]['raw'], 'Sent once with the chosen sender: ' + str((status, headers.get('Location'))))
CHOOSE = lena['message']

# Section 4: a copy in Sent the mail server refused may be stored again by its author only; the message is never sent again.
copy = lambda: php(f"echo json_encode($db->fetchRow('SELECT state, copystate, copyattempts FROM mailsend WHERE id = {SEND}'));")
php(f"$db->update('mailsend', ['copystate' => 'failed', 'copyattempts' => 3, 'copymailboxid' => {BOX}, 'copyfolder' => 'Sent'], ['id = ?' => {SEND}]);")
status, page, _ = writer.get(location)
check(status == 200 and 'Kopie in „Gesendet“ konnte nicht abgelegt werden' in page and 'action="/mail/compose/copy"' in page and 'Kopie erneut ablegen' in page, 'Refused copy: the author may store it again')
check('Kopie erneut ablegen' not in reader.get(location)[1] and reader.post('/mail/compose/copy', {'id': str(SEND)})[0] == 404 and writer.post('/mail/compose/copy', {'id': str(SEND)}, token=False)[0] == 403
      and copy()['copystate'] == 'failed', 'Only the author, only with the token')
before = len(received())
status, _, headers = writer.post('/mail/compose/copy', {'id': str(SEND)})
check(status == 302 and headers.get('Location') == location and copy() == {'state': 'accepted', 'copystate': 'pending', 'copyattempts': '0'} and len(received()) == before, 'Stored again with the next retrieval, the send state kept, no new SMTP attempt')
check(writer.post('/mail/compose/copy', {'id': str(SEND)})[0] == 404 and 'Kopie erneut ablegen' not in writer.get(location)[1], 'Only a refused copy, only once')
php(f"$db->update('mailsend', ['copystate' => 'failed'], ['id = ?' => {SEND}]);")

# 5.2: with the send permission alone (no edit permission) the suggestions are locked with their reason; a forged
# assignment is refused before any SMTP attempt and the text stays as a draft.
php(f"$db->update('mailboxuser', ['cansend' => 1], ['mailboxid = ?' => {BOX}, 'userid = ?' => 2702]);")
status, page, _ = reader.get(reply)
check(status == 200 and 'name="targets[]" value="contact:2751" disabled>' in page and 'data-mail-targets-locked>' in page and 'nur zum Senden nutzen' in page, 'Pure sender: suggestions locked, the reason shown')
before = len(received())
status, _, headers = reader.post('/mail/compose/send', replace(editor(page), body='<p>Nur gesendet</p>') + [('targets[]', 'contact:2751')])
check(status == 302 and 'error=MAIL_COMPOSE_TARGET_DENIED' in headers.get('Location', '') and len(received()) == before, 'Forged assignment of a pure sender: not sent: ' + str((status, headers.get('Location'))))
status, page, _ = reader.get(headers['Location'])
check(status == 200 and 'Nur gesendet' in page and 'dürfen Sie nichts im Verlauf zuordnen' in page, 'The text kept, the reason and the way out named')
php(f"$db->update('mailboxuser', ['cansend' => 0], ['mailboxid = ?' => {BOX}, 'userid = ?' => 2702]);")

# 5.4: the files as sent come from the stored message, for the author only; both lists page beyond 100 drafts and 20
# sends, also after a new sign-in.
file_url = f'/mail/compose/file/id/{SEND}/part/1'
status, page, _ = writer.get(location)
check(status == 200 and f'href="{file_url}"' in page and 'Angebot 27051.pdf' in page, 'Sent file listed on the outcome page')
status, body, headers = writer.get(file_url)
check(status == 200 and body.encode() == pdf and headers['Content-Type'] == 'application/octet-stream' and headers['Content-Disposition'].startswith('attachment;') and 'no-store' in headers['Cache-Control'],
      'Sent file downloaded byte for byte: ' + str((status, headers.get('Content-Type'))))
check(reader.get(file_url)[0] == 404 and admin.get(file_url)[0] in (403, 404) and Session(2704, 3).get(file_url)[0] in (403, 404) and writer.get(f'/mail/compose/file/id/{SEND}/part/2')[0] == 404
      and writer.post(file_url, {})[0] == 405, 'Only the author, only existing files, only by GET')
seeded = php(r"""
$drafts = $sends = [];
for ($i = 1; $i <= 101; $i++) {
	$db->insert('maildraft', ['clientid' => 1, 'userid' => 2701, 'kind' => 'new', 'subject' => 'Seite Entwurf ' . $i, 'recipients' => 'seite@flow-kaelte.test', 'cc' => '', 'bcc' => '', 'body' => '<p>x</p>', 'state' => 'open', 'revision' => 1,
		'created' => gmdate('Y-m-d H:i:s', strtotime('2026-01-01 UTC') + $i * 60), 'modified' => gmdate('Y-m-d H:i:s', strtotime('2026-01-01 UTC') + $i * 60)]);
	$drafts[] = (int)$db->lastInsertId();
}
$template = $db->fetchRow('SELECT e.* FROM emailmessage e JOIN mailsend s ON s.emailmessageid = e.id WHERE s.id = SEND');
unset($template['id']);
for ($i = 1; $i <= 21; $i++) {
	$db->insert('emailmessage', array_replace($template, ['subject' => 'Seite Versand ' . $i]));
	$db->insert('mailsend', ['clientid' => 1, 'userid' => 2701, 'draftid' => $drafts[0], 'revision' => $i, 'fingerprint' => str_repeat('f', 64), 'mailboxid' => BOX, 'kind' => 'new', 'emailmessageid' => (int)$db->lastInsertId(),
		'state' => 'accepted', 'messageid' => 'seite' . $i . '@flow-kaelte.test', 'created' => gmdate('Y-m-d H:i:s')]);
	$sends[] = (int)$db->lastInsertId();
}
echo json_encode(compact('drafts', 'sends'));
""".replace('SEND', str(SEND)).replace('BOX', str(BOX)))
fresh = Session(2701)
status, page, _ = fresh.get('/mail/compose/index')
check(status == 200 and 'Seite 1 von 2' in page and 'href="/mail/compose/index/page/2"' in page and 'href="/mail/compose/index/sent/2"' in page and '>Seite Entwurf 1</a>' not in page
      and '>Seite Entwurf 101</a>' in page and '>Seite Versand 21</a>' in page and '>Seite Versand 1</a>' not in page, 'First pages with their navigation after a new sign-in')
status, page, _ = fresh.get('/mail/compose/index/page/2')
check(status == 200 and '>Seite Entwurf 1</a>' in page and f'/mail/compose/edit/id/{seeded["drafts"][0]}' in page and 'href="/mail/compose/index/page/2/sent/2"' in page and 'href="/mail/compose"' in page,
      'The 101st draft on page 2; the other list keeps its page: ' + str(re.findall(r'href="(/mail/compose/index[^"]*)"', page)))
status, page, _ = fresh.get('/mail/compose/index/page/2/sent/2')
check(status == 200 and '>Seite Entwurf 1</a>' in page and '>Seite Versand 1</a>' in page and fresh.get(f'/mail/compose/edit/id/{seeded["drafts"][0]}')[0] == 200, 'The 21st send on page 2 of its list, the draft opens')
check(fresh.get('/mail/compose/index/page/99')[0] == 200 and '>Seite Entwurf 1</a>' in fresh.get('/mail/compose/index/page/99')[1] and '>Seite Entwurf' not in reader.get('/mail/compose/index/page/2')[1],
      'A page beyond the end shows the last one; others never see these drafts')
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']
for locale in ['de_DE', 'en_US']:
    for width in [1280, 390]:
        target = shots/f'compose-pages-{locale[:2]}-{width}.png'
        subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=10000', f'--window-size={width},{1100 if width > 500 else 2000}', '--screenshot='+str(target),
                                   '--user-data-dir='+str(work/f'chromium-compose-shot-{width}'), address+f'/mail/compose/index/page/2?actor=2701&tenant=1&locale={locale}'], capture_output=True, timeout=90)
        check(target.stat().st_size > 5000, 'Screenshot ' + target.name)
php(f"$db->delete('mailsend', ['id IN (?)' => {seeded['sends']}]); $db->delete('maildraft', ['id IN (?)' => {seeded['drafts']}]);")

# Headless Chromium: answer from the message, autosave, reload, send by double click, outcome.
script = r'''
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');const T=TEXT;
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 let step='start';const load=(action,name)=>new Promise((resolve,reject)=>{step=name||step;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step)),20000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,500)};action()});
 const wait=async(test,name)=>{step=name;for(let i=0;i<150;i++){if(test())return;await new Promise(r=>setTimeout(r,100))}throw new Error('Timeout at '+name+': '+doc().body.textContent.replace(/\s+/g,' ').slice(0,300))};
 const doc=()=>frame.contentDocument;const overflow=()=>doc().documentElement.scrollWidth>frame.clientWidth+1;
 // Phones: the buttons of the page head and of the outcome are 44 px high like the other controls of mail (VM-211).
 const tappable=()=>{const buttons=[...doc().querySelectorAll('.dw-mail-header .dw-mail-actions .dw-btn, .dw-mail-send-result .dw-mail-actions .dw-btn')];return buttons.length>0&&(frame.clientWidth>767||buttons.every(b=>b.getBoundingClientRect().height>=44))};
 try {
  await load(()=>frame.src='/mail/index/message/id/MESSAGE?actor=2701&tenant=1&locale=LOCALE','message');
  const answer=[...doc().querySelectorAll('.dw-mail-answer a')].find(a=>a.textContent.trim()===T.reply);
  check(answer&&!overflow(),'Reply offered at the message');
  await load(()=>answer.click(),'editor');
  await wait(()=>frame.contentWindow.tinymce&&frame.contentWindow.tinymce.get('mail-body'),'editor ready');
  const d=doc();check(d.querySelector('#mail-to').value==='einkauf@flow-kaelte.test'&&d.querySelector('#mail-identity').textContent.includes('vertrieb-flow@firma.test')&&!overflow(),'Prefilled with the sender shown');
  check(tappable(),'Buttons of the editor head easy to tap');
  check(d.querySelector('input[name=id]').value==='0','Nothing stored before a change');
  const subject=d.querySelector('#mail-subject');subject.value=subject.value+' LABEL';subject.dispatchEvent(new Event('input',{bubbles:true}));
  check(d.querySelector('[data-mail-save-state]').textContent!==T.saved,'Unsaved state shown');
  await wait(()=>d.querySelector('[data-mail-save-state]').textContent===T.saved&&d.querySelector('input[name=id]').value!=='0','autosave');
  const id=d.querySelector('input[name=id]').value;
  check(frame.contentWindow.location.pathname==='/mail/compose/edit/id/'+id,'Address of the stored draft');
  await load(()=>frame.contentWindow.location.reload(),'reload');
  await wait(()=>frame.contentWindow.tinymce&&frame.contentWindow.tinymce.get('mail-body'),'editor again');
  check(doc().querySelector('#mail-subject').value.endsWith('LABEL')&&doc().querySelector('input[name=id]').value===id,'Resumed after reload');
  const ed=frame.contentWindow.tinymce.get('mail-body');ed.setContent('<p>Danke für Ihre Anfrage (LABEL).</p>'+ed.getContent());ed.fire('input');
  const send=doc().querySelector('[data-mail-send]');send.focus();check(doc().activeElement===send,'Send reachable by keyboard');
  await load(()=>{send.click();send.click();},'send');
  await wait(()=>doc().body.textContent.includes(T.accepted),'outcome');
  check(/^\/mail\/compose\/view\/id\/[0-9]+$/.test(frame.contentWindow.location.pathname)&&!overflow(),'Outcome page without overflow');
  check(tappable(),'Buttons of the outcome easy to tap');
  await load(()=>frame.src='/mail/compose/edit?actor=2701&tenant=1&locale=LOCALE','new message');
  await wait(()=>frame.contentWindow.tinymce&&frame.contentWindow.tinymce.get('mail-body'),'new editor');
  const select=doc().querySelector('[data-mail-identity]'),editor=frame.contentWindow.tinymce.get('mail-body');
  check(select&&select.options.length===2&&editor.getBody().textContent.includes('Persönlich 2701'),'Both senders offered, the personal one first');
  select.value=select.options[1].value;select.dispatchEvent(new Event('change',{bubbles:true}));
  const content=editor.getContent(),text=editor.getBody().textContent;
  check((content.match(/dw-signature/g)||[]).length===1&&text.includes('Ihr Vertrieb')&&!text.includes('Persönlich 2701'),'Signature replaced once: '+content);
  await new Promise(r=>setTimeout(r,2600));
  check(doc().querySelector('input[name=id]').value==='0','A new message with only a signature is not stored');
  const to=doc().querySelector('#mail-to'),list=doc().querySelector('[data-mail-hints=recipients]'),type=value=>{to.value=value;to.dispatchEvent(new Event('input',{bubbles:true}))};
  type('werbung@flow-kaelte.test');
  await wait(()=>!list.hidden&&list.textContent==='werbung@flow-kaelte.test: '+T.marketing,'typed marketing hint');
  check(!overflow(),'Hint without overflow');
  // An earlier question still running when the address changes again: its answer never replaces the newer one.
  // The answer for the earlier address is held back until after the newer one has arrived.
  const jq=frame.contentWindow.jQuery,ajax=jq.ajax;
  jq.ajax=function(options){const request=ajax.apply(this,arguments);if(!String(options.url).includes('hints')||!String((options.data||{}).recipients).includes('bounce'))return request;
   const late=jq.Deferred();request.done(function(){const args=arguments;setTimeout(()=>late.resolve.apply(late,args),1500)});return late.promise();};
  type('bounce@flow-kaelte.test');await new Promise(r=>setTimeout(r,450));type('einkauf@flow-kaelte.test');
  await new Promise(r=>setTimeout(r,2600));jq.ajax=ajax;
  check(list.hidden&&list.textContent==='','No hint after the address changed: '+list.textContent);
  // An answer from a personal mailbox without its own sender: nothing is sent before the author chose one.
  await load(()=>frame.src='/mail/compose/edit?kind=reply&source=CHOOSE&actor=2706&tenant=1&locale=LOCALE','choose');
  await wait(()=>frame.contentWindow.tinymce&&frame.contentWindow.tinymce.get('mail-body'),'choose editor');
  const choose=doc().querySelector('[data-mail-identity]'),path=frame.contentWindow.location.pathname+frame.contentWindow.location.search;
  check(choose.required&&choose.value===''&&!choose.checkValidity()&&!overflow(),'A sender must be chosen');
  doc().querySelector('[data-mail-send]').click();await new Promise(r=>setTimeout(r,800));
  check(frame.contentWindow.location.pathname+frame.contentWindow.location.search===path&&doc().querySelector('input[name=id]').value==='0','Not sent and not stored without a sender');
  choose.value='user';choose.dispatchEvent(new Event('change',{bubbles:true}));
  check(choose.checkValidity()&&frame.contentWindow.tinymce.get('mail-body').getBody().textContent.includes('Lena persönlich'),'Chosen: its signature inserted');
  result.textContent='PASS: answered from the message, saved automatically, resumed after reload, sent once by double click, signature replaced on a change of sender, hint shown and replaced, sender chosen deliberately, head and outcome buttons easy to tap';
 } catch (error) { result.textContent='FAIL after '+step+': '+error.message; }
})();
'''
texts = {'de_DE': {'reply': 'Antworten', 'saved': 'Entwurf gespeichert', 'accepted': 'Vom Mailserver angenommen', 'marketing': 'Für diese Adresse ist Werbung gesperrt.'},
         'en_US': {'reply': 'Reply', 'saved': 'Draft saved', 'accepted': 'Accepted by the mail server', 'marketing': 'Marketing is blocked for this address.'}}
for locale, text in texts.items():
    for width in [1280, 390]:
        message = seed['browser'][locale + str(width)]
        label = f'{locale} {width}'
        before = len(received())
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:1100px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>'
                                         % (width, script.replace('LOCALE', locale).replace('MESSAGE', str(message)).replace('LABEL', label).replace('TEXT', json.dumps(text)).replace('CHOOSE', str(CHOOSE))))
        browser = subprocess.run(chromium + ['--virtual-time-budget=120000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-compose-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=240)
        match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
        check(match and match.group(1).startswith('PASS:'), f'Browser {locale} {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
        sent = received()[before:]
        parsed = email.message_from_bytes(sent[0]['raw'], policy=email.policy.default) if len(sent) == 1 else None
        check(parsed and parsed['subject'].endswith(label) and 'Danke für Ihre Anfrage (' + label + ')' in parsed.get_body(('plain',)).get_content(), f'Browser {label}: exactly one message with the shown content')
        print(f'{locale} {width}px: {match.group(1)}')
        query = f'actor=2701&tenant=1&locale={locale}'
        for name, path in [('compose-reply', f'/mail/compose/edit?kind=reply&source={REQUEST}&{query}'), ('compose-hint', f'/mail/compose/edit?kind=reply&source={marketing}&{query}'), ('compose-new', f'/mail/compose/edit?{query}'), ('compose-outcome', f'/mail/compose/view/id/{SEND}?{query}'),
                           ('compose-drafts', f'/mail/compose/index?{query}'), ('compose-message', f'/mail/index/message/id/{message}?{query}'), ('compose-sender', f'/mail/mailbox/view/id/{BOX}?actor=4&tenant=1&locale={locale}'),
                           ('compose-history', f'/host/contacts/contact/2751?{query}'), ('compose-choose', f'/mail/compose/edit?kind=reply&source={CHOOSE}&actor=2706&tenant=1&locale={locale}'),
                           ('mailbox-sender-new', f'/mail/mailbox/edit/type/sender?actor=2706&tenant=1&locale={locale}'), ('mailbox-sender-personal', f'/mail/mailbox/view/id/{FURTHER}?actor=2706&tenant=1&locale={locale}'),
                           ('mail-inbox-senders', f'/mail/index?actor=2706&tenant=1&locale={locale}'), ('mailbox-list-senders', f'/mail/mailbox/index?actor=2706&tenant=1&locale={locale}')]:
            target = shots/f'{name}-{locale[:2]}-{width}.png'
            subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=10000', f'--window-size={width},{1100 if width > 500 else 2000}', '--screenshot='+str(target),
                                       '--user-data-dir='+str(work/f'chromium-compose-shot-{width}'), address+path], capture_output=True, timeout=90)
            check(target.stat().st_size > 5000, 'Screenshot ' + target.name)
check(int(urllib.request.urlopen(address + '/leak-count', timeout=10).read()) == 0, 'No external image or script of a quoted message was loaded')
export = os.environ.get('DEWAWI_MAIL_SCREENSHOTS')
if export:
    shutil.copytree(shots, export, dirs_exist_ok=True)
print(f'PASS: {checks} compose HTTP, CSRF, rights, autosave, sending and browser checks')
