"""Filing a received attachment with an assigned record ("Beim Datensatz ablegen") over loopback HTTP with the real ACL and
CSRF plugins, then headless Chromium in German and English at 1280/390 px with screenshots. Invented case: a customer sends a
delivery note twice (the second time corrected), a photo, attachments named or made to harm and a part that cannot be proven identical to the original. The
user who handles the mailbox and may add files to the customer files the note (added), again (unchanged) and the corrected
one (new version) and the photo with another customer; the harmful names and contents follow the record's own upload rules
(cleaned names, only document formats, stored by content, never served as markup); the unverifiable part offers nothing and is refused. Refused: GET, no
token, a reader of the mailbox without the right to add files, a user with that right outside the mailbox, another tenant,
a record not assigned to the message. The message, its assignments and the mailbox memberships stay as they were. No model
is called and nothing reaches a network."""
from pathlib import Path
import hashlib
import html
import http.cookiejar
import json
import os
import re
import shutil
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
                            + '; $db = Mail_Model_Database::adapter(); ' + code,
                            capture_output=True, text=True, env=dict(os.environ, DEWAWI_MAIL_TEST=str(work)), timeout=60)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)
    return json.loads(result.stdout or 'null')


NOTE1 = 'Lieferschein 49001\nPosition 1: 4 × DEMO-49-A\nSynthetische Testdaten.\n'
NOTE2 = 'Lieferschein 49001 (korrigiert)\nPosition 1: 5 × DEMO-49-A\nSynthetische Testdaten.\n'
# 3491 handles "Ablage" and may add files to contacts; 3492 reads "Ablage" and may only view contacts; 3494 may add files to
# contacts without any mailbox; 3493 works in tenant 2. Contacts 49101 and 49102 are assigned to the first message, 49103 to
# none; the second message (the corrected note) only to 49101. A third message with names and contents a sender may choose to
# harm (a path, server configuration, scripts, markup, control characters, an overlong name) is assigned to 49104. A browser
# message per locale and width.
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
foreach ([1 => 0, 2 => 1] as $client => $parent) $db->query('INSERT IGNORE INTO client (id, parentid, company, activated) VALUES (?, ?, ?, 1)', [$client, $parent, 'Tenant ' . $client]);
$row = static function (string $table, array $values) use ($db): int {
	foreach ($db->fetchAll("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'", [$table]) as $column) {
		$values += [$column['COLUMN_NAME'] => match (true) { str_contains($column['DATA_TYPE'], 'int') || in_array($column['DATA_TYPE'], ['decimal', 'float', 'double'], true) => 0,
			in_array($column['DATA_TYPE'], ['date', 'datetime', 'timestamp'], true) => '2026-01-01 00:00:00', default => '' }];
	}
	$db->insert($table, $values);
	return (int)$db->lastInsertId();
};
foreach ([3491 => [1, ['view', 'add']], 3492 => [1, ['view']], 3493 => [2, ['view', 'add']], 3494 => [1, ['view', 'add']]] as $user => [$client, $rights]) {
	$row('user', ['id' => $user, 'name' => 'Ablage ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
	$row('permission', ['userid' => $user, 'clientid' => $client, 'deleted' => 0, 'contacts' => json_encode(['contact' => $rights])]);
}
foreach ([4911 => 49101, 4912 => 49102, 4913 => 49103, 4914 => 49104] as $id => $number) $row('contact', ['id' => $id, 'contactid' => $number, 'catid' => 0, 'name1' => 'Ablagekunde ' . $number, 'clientid' => 1, 'deleted' => 0]);
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Ablage', 'address' => 'ablage@file-flow.test', 'type' => 'shared', 'created' => $now, 'imaphost' => 'mail.test', 'imapport' => 993, 'imapsecurity' => 'tls',
	'imapuser' => 'ablage@file-flow.test', 'syncenabled' => 1, 'syncstatus' => 'ok', 'lastsuccess' => $now, 'foldersync' => $now]);
$box = (int)$db->lastInsertId();
foreach ([3491 => 1, 3492 => 0] as $user => $canWork) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => $user, 'canwork' => $canWork, 'cansend' => 0, 'created' => $now]);
$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $box, 'name' => 'INBOX', 'role' => 'inbox', 'pathdelimiter' => '/', 'uidvalidity' => 9, 'uidnext' => 900, 'servercount' => 0, 'pendingcount' => 0,
	'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
$uid = 700;
// Parts: [filename, content type, bytes] or, for a part that cannot be verified, [filename, content type, null, raw body].
$import = static function (string $id, string $subject, array $parts, array $contacts) use ($db, $box, &$uid, $now): int {
	$uid++;
	$raw = "From: Kunde Ablage <kunde@ablage-flow.test>\r\nTo: <ablage@file-flow.test>\r\nSubject: $subject\r\nMessage-ID: <$id>\r\nDate: " . gmdate('D, d M Y H:i:s +0000', time() - 3600 + $uid)
		. "\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"b1\"\r\n\r\n--b1\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nAnbei die Unterlagen.\r\n";
	foreach ($parts as [$name, $type, $bytes, $body]) $raw .= "--b1\r\nContent-Type: $type; name=\"$name\"\r\nContent-Disposition: attachment; filename=\"$name\"\r\nContent-Transfer-Encoding: base64\r\n\r\n"
		. ($bytes !== null ? chunk_split(base64_encode($bytes)) : $body . "\r\n");
	$message = (new Mail_Service_Import($db))->import(1, $box, $raw . "--b1--\r\n", ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 9, 'uid' => $uid, 'arrival' => true, 'seen' => false])['id'];
	foreach ($contacts as $contact) $db->insert('mailmessagelink', ['clientid' => 1, 'mailmessageid' => $message, 'targettype' => 'contact', 'targetclientid' => 1, 'targetid' => $contact, 'created' => $now, 'createdby' => 3491]);
	return $message;
};
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$first = $import('file-flow-1@ablage-flow.test', 'Lieferschein 49001', [['Lieferschein 49001.txt', 'text/plain', NOTE1, null], ['Foto.png', 'image/png', $png, null], ['Kaputt.txt', 'text/plain', null, 'VGV4dA*!==']], [4911, 4912]);
$second = $import('file-flow-2@ablage-flow.test', 'Lieferschein 49001 korrigiert', [['Lieferschein 49001.txt', 'text/plain', NOTE2, null]], [4911]);
$pdf = TestDocuments::pdf(["Lieferschein 49001\nSynthetisch."]);
$traps = $import('file-flow-traps@ablage-flow.test', 'Anlagen', [['../../x.pdf', 'application/pdf', $pdf, null], ['.htaccess', 'text/plain', "Options +ExecCGI\nAddHandler cgi-script .txt\n", null],
	['x.php', 'text/plain', '<?php echo "ausgefuehrt";', null], ['a.pdf.php', 'application/pdf', $pdf, null], ['x.svg', 'image/svg+xml', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', null],
	['x.html', 'text/html', '<html><script>alert(1)</script></html>', null], ["a\x01b.txt", 'text/plain', "Steuerzeichen im Namen\n", null], [str_repeat('L', 300) . '.txt', 'text/plain', "Langer Name\n", null],
	['skript.txt', 'text/plain', "<html><body><script>alert(1)</script></body></html>\n", null]], [4914]);
$browser = [];
foreach (['de_DE1280', 'de_DE390', 'en_US1280', 'en_US390'] as $key) $browser[$key] = $import("file-flow-$key@ablage-flow.test", "Lieferschein $key", [["Lieferschein $key.txt", 'text/plain', "Lieferschein $key\nSynthetisch.\n", null]], [4911]);
$attachments = $db->fetchPairs('SELECT filename, id FROM mailattachment WHERE mailmessageid = ?', [$first]);
echo json_encode(['box' => $box, 'first' => $first, 'second' => $second, 'note' => (int)$attachments['Lieferschein 49001.txt'], 'photo' => (int)$attachments['Foto.png'], 'broken' => (int)$attachments['Kaputt.txt'],
	'corrected' => (int)$db->fetchOne('SELECT id FROM mailattachment WHERE mailmessageid = ?', [$second]), 'traps' => $db->fetchPairs('SELECT id, filename FROM mailattachment WHERE mailmessageid = ? ORDER BY ordering', [$traps]),
	'browser' => $browser]);
'''.replace('NOTE1', json.dumps(NOTE1, ensure_ascii=False)).replace('NOTE2', json.dumps(NOTE2, ensure_ascii=False)))
FIRST, SECOND, NOTE, PHOTO, BROKEN, CORRECTED = seed['first'], seed['second'], seed['note'], seed['photo'], seed['broken'], seed['corrected']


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


text = lambda body: html.unescape(re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', body)))
item = lambda body, attachment: (re.search(r'<li id="mail-attachment-%d">.*?</li>' % attachment, body, re.S) or [''])[0]
forms = lambda body: re.findall(r'<form class="dw-mail-inline dw-mail-attachments__file[^"]*"[^>]*>.*?</form>', body, re.S)
files = lambda: php("echo json_encode($db->fetchAll(\"SELECT d.recordid, v.filename, v.sha256 FROM librarydocument d JOIN libraryversion v ON v.clientid = d.clientid AND v.knowledgeid = d.id"
                    " WHERE d.clientid = 1 AND d.record = 'contacts/contact' AND d.recordid IN (4911, 4912, 4913) ORDER BY v.id\"));")
mail = lambda: php(f"echo json_encode([$db->fetchAll('SELECT mailmessageid, targettype, targetid FROM mailmessagelink WHERE mailmessageid IN ({FIRST}, {SECOND}) ORDER BY id'),"
                   f" $db->fetchAll('SELECT userid, canwork, cansend FROM mailboxuser WHERE mailboxid = {seed['box']} ORDER BY userid'),"
                   f" $db->fetchAll('SELECT id, mailboxid, folder, attachmentcount, workstate, mark, serverremoved FROM mailmessage WHERE id IN ({FIRST}, {SECOND}) ORDER BY id'),"
                   " $db->fetchOne('SELECT COUNT(*) FROM mailattachment'), $db->fetchOne('SELECT COUNT(*) FROM mailmessagelinklog')]);")
sha = lambda value: hashlib.sha256(value.encode()).hexdigest()

user, reader, outsider, foreign = Session(3491), Session(3492), Session(3494), Session(3493, tenant=2)
MAIL = mail()

# --- What the message offers ----------------------------------------------------------------------------------------------
status, body, _ = user.get(f'/mail/index/message/id/{FIRST}')
note = item(body, NOTE)
check(status == 200 and len(forms(note)) == 1 and 'name="target"' in note and '<select' in note and 'value="contact:4911"' in note and 'value="contact:4912"' in note
      and 'contact:4913' not in note and 'Ablegen bei' in note and f'name="attachment" value="{NOTE}"' in note, 'Two assigned customers: the user chooses where to file')
check(forms(item(body, PHOTO)) and 'Kaputt.txt' in item(body, BROKEN) and not forms(item(body, BROKEN)), 'An attachment that cannot be verified offers nothing: ' + text(item(body, BROKEN)))
status, body, _ = user.get(f'/mail/index/message/id/{SECOND}')
check(status == 200 and '<select' not in item(body, CORRECTED) and 'value="contact:4911"' in item(body, CORRECTED) and 'Bei Kontakt 49101 ablegen' in text(item(body, CORRECTED)),
      'One assigned customer: its name on the button: ' + text(item(body, CORRECTED)))
status, body, _ = reader.get(f'/mail/index/message/id/{FIRST}')
check(status == 200 and 'Lieferschein 49001.txt' in body and not forms(body), 'A reader without the right to add files is offered nothing')

# --- Refused -----------------------------------------------------------------------------------------------------------------
fields = {'attachment': NOTE, 'target': 'contact:4911'}
status, _, headers = user.get('/mail/index/file')
check(status == 405 and headers.get('Allow') == 'POST', 'GET refused with Allow: POST')
refused = [user.post('/mail/index/file', fields, token=False)[0], reader.post('/mail/index/file', fields)[0], outsider.post('/mail/index/file', fields)[0], foreign.post('/mail/index/file', fields)[0],
           user.post('/mail/index/file', dict(fields, target='contact:4913'))[0], user.post('/mail/index/file', dict(fields, target='quote:4911'))[0], user.post('/mail/index/file', dict(fields, target='4911'))[0],
           user.post('/mail/index/file', dict(fields, attachment=BROKEN))[0], user.post('/mail/index/file', {'attachment': NOTE})[0]]
check(refused == [403, 404, 404, 404, 404, 404, 404, 409, 404] and files() == [], f'No token, reader, user outside the mailbox, other tenant, record not assigned, wrong type, unverified part, no target: {refused}')

# --- Filed ---------------------------------------------------------------------------------------------------------------------
status, _, headers = user.post('/mail/index/file', dict(fields, all='1'))
location = headers.get('Location') or ''
check(status == 302 and location.startswith(f'/mail/index/message/id/{FIRST}') and 'notice=file_added' in location and 'all=1' in location, 'Filed, back to the message in its context: ' + location)
check(files() == [{'recordid': '4911', 'filename': 'Lieferschein 49001.txt', 'sha256': sha(NOTE1)}], f'The verified bytes lie with the chosen customer only: {files()}')
check('Der Anhang liegt jetzt bei den Dokumenten des Datensatzes.' in text(user.get(location)[1]), 'The page says where the file went')
status, _, headers = user.post('/mail/index/file', fields)
check(status == 302 and 'notice=file_unchanged' in headers['Location'] and len(files()) == 1, 'The same file again: left as it is')
check('bereits unverändert' in text(user.get(headers['Location'])[1]), 'The page says it was already there')
status, _, headers = user.post('/mail/index/file', {'attachment': CORRECTED, 'target': 'contact:4911'})
check(status == 302 and f'/id/{SECOND}' in headers['Location'] and 'notice=file_version' in headers['Location'] and [f['sha256'] for f in files()] == [sha(NOTE1), sha(NOTE2)], 'The corrected note becomes the new version')
sources = php("echo json_encode($db->fetchCol(\"SELECT v.mailmessageid FROM librarydocument d JOIN libraryversion v ON v.clientid = d.clientid AND v.knowledgeid = d.id"
               " WHERE d.clientid = 1 AND d.record = 'contacts/contact' AND d.recordid = 4911 ORDER BY v.id\"));")
check([str(source) for source in sources] == [str(FIRST), str(SECOND)], f'Each version keeps only the ID of the message it was taken from: {sources}')
status, _, headers = user.post('/mail/index/file', {'attachment': PHOTO, 'target': 'contact:4912'})
check(status == 302 and 'notice=file_added' in headers['Location'] and [f['recordid'] for f in files()] == ['4911', '4911', '4912'], 'The photo lies with the other customer')

# --- Names and contents from the sender: the record's own upload rules, stored by content, never served as markup ----------------
traps = {name: int(key) for key, name in seed['traps'].items()}
long_name = next(name for name in traps if name.startswith('LLL'))
check(set(traps) == {'x.pdf', 'htaccess', 'x.php', 'a.pdf.php', 'x.svg', 'x.html', 'a b.txt', long_name, 'skript.txt'} and len(long_name) == 150 and long_name.endswith('.txt'),
      f'Names were cleaned on receipt (path, leading dot, control character, length): {sorted(traps)}')
outcome = {}
for name, attachment in traps.items():
    status, _, headers = user.post('/mail/index/file', {'attachment': attachment, 'target': 'contact:4914'})
    outcome[name] = re.search(r'notice=file_([a-z]+)', headers.get('Location') or '').group(1) if status == 302 else status
check({name: outcome[name] for name in ['htaccess', 'x.php', 'a.pdf.php', 'x.svg', 'x.html']} == dict.fromkeys(['htaccess', 'x.php', 'a.pdf.php', 'x.svg', 'x.html'], 'skipped')
      and outcome['x.pdf'] == outcome['a b.txt'] == outcome[long_name] == 'added' and outcome['skript.txt'] in ('added', 'skipped'), f'Only the formats the documents take: {outcome}')
check('dw-alert--warning' in user.get(f"/mail/index/message/id/{FIRST}?notice=file_skipped")[1], 'A file not taken is shown as a warning')
stored = php("echo json_encode($db->fetchAll(\"SELECT u.id AS use_id, v.filename, v.contenttype, v.createdby, (SELECT COUNT(*) FROM librarylog l WHERE l.fileid = v.id AND l.actor = 3491 AND l.action = 'uploaded') AS logged"
             " FROM librarydocument d JOIN libraryuse u ON u.clientid = d.clientid AND u.documentid = d.id JOIN libraryversion v ON v.clientid = d.clientid AND v.knowledgeid = d.id"
             " WHERE d.clientid = 1 AND d.record = 'contacts/contact' AND d.recordid = 4914 ORDER BY v.id\"));")
names = sorted(row['filename'] for row in stored)
check(names == sorted(['x.pdf', 'a b.txt', long_name] + (['skript.txt'] if outcome['skript.txt'] == 'added' else [])) and all(row['createdby'] == '3491' and row['logged'] == '1' for row in stored)
      and {row['contenttype'] for row in stored} <= {'application/pdf', 'text/plain'}, f'Stored under the cleaned names with a type of the documents, filed by the user: {stored}')
on_disk = [str(path) for path in (work/'files').rglob('*') if path.is_file() and re.search(r'x\.(?:php|svg|html|pdf)$|htaccess|ab\.txt|LLLL|skript', path.name)]
check(not on_disk, f'No file on disk carries a name from the sender: {on_disk}')
for row in stored:
    record = f"/documents/usefile?record=contacts%2Fcontact&recordid=4914&use={row['use_id']}"
    status, _, headers = user.get(record + '&inline=1')
    kind = headers.get('Content-Type', '')
    check(status == 200 and kind.split(';')[0] in ('application/pdf', 'text/plain') and headers.get('X-Content-Type-Options') == 'nosniff' and 'sandbox' in headers.get('Content-Security-Policy', ''),
          f"{row['filename'][:20]} shown only as PDF or plain text, sandboxed: {kind}")
    status, _, headers = user.get(record)
    check(status == 200 and headers.get('Content-Disposition', '').startswith('attachment'), f"{row['filename'][:20]} downloaded as a file")
check(mail() == MAIL, 'Message, assignments, memberships and attachments unchanged')
check(reader.post('/mail/index/file', {'attachment': NOTE, 'target': 'contact:4911'})[0] == 404 and php("echo json_encode((int)$db->fetchOne('SELECT COUNT(*) FROM mailboxuser WHERE userid IN (3492, 3494)'));") == 1,
      'Filing gives no one more rights')

# --- Headless Chromium: file from the message, see the result, no overflow ------------------------------------------------------
script = r'''
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');const T=TEXT;
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 let step='start';const load=(action,name)=>new Promise((resolve,reject)=>{step=name||step;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step)),15000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,300)};action()});
 const doc=()=>frame.contentDocument;const overflow=()=>doc().documentElement.scrollWidth>frame.clientWidth+1;
 try {
  await load(()=>frame.src='/mail/index/message/id/MESSAGE?actor=3491&tenant=1&locale=LOCALE','message');
  const button=[...doc().querySelectorAll('.dw-mail-attachments__file button')].find(b=>b.textContent===T.button);
  check(button&&!overflow(),'Button offered without overflow');
  button.focus();check(doc().activeElement===button,'Reachable by keyboard');
  await load(()=>button.click(),'file');
  check(doc().body.textContent.includes(T.added)&&!overflow(),'Filed and said so');
  result.textContent='PASS: filed with one click, result shown';
 } catch (error) { result.textContent='FAIL after '+step+': '+error.message; }
})();
'''
texts = {'de_DE': {'button': 'Bei Kontakt 49101 ablegen', 'added': 'Der Anhang liegt jetzt bei den Dokumenten des Datensatzes.'},
         'en_US': {'button': 'File with Contact 49101', 'added': 'The attachment is now among the documents of the record.'}}
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']
for locale, words in texts.items():
    for width in [1280, 390]:
        message = seed['browser'][locale + str(width)]
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:900px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>'
                                         % (width, script.replace('LOCALE', locale).replace('MESSAGE', str(message)).replace('TEXT', json.dumps(words))))
        browser = subprocess.run(chromium + ['--virtual-time-budget=60000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-file-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=180)
        match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
        check(match and match.group(1).startswith('PASS:'), f'Browser {locale} {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
        print(f'{locale} {width}px: {match.group(1)}')
        for name, path in [('file-choose', f'/mail/index/message/id/{FIRST}?actor=3491&tenant=1&locale={locale}#mail-attachment-{NOTE}'),
                           ('file-added', f'/mail/index/message/id/{message}?actor=3491&tenant=1&locale={locale}&notice=file_added')]:
            target = shots/f'{name}-{locale[:2]}-{width}.png'
            subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{1000 if width > 500 else 1800}', '--screenshot='+str(target),
                                       '--user-data-dir='+str(work/f'chromium-file-shot-{width}'), address+path], capture_output=True, timeout=60)
            check(target.stat().st_size > 5000, 'Screenshot ' + target.name)
check(len(files()) == 7, 'One file per browser run')
export = os.environ.get('DEWAWI_MAIL_SCREENSHOTS')
if export:
    shutil.copytree(shots, export, dirs_exist_ok=True)
print(f'PASS: {checks} filing HTTP, CSRF, rights and browser checks; screenshots in {shots}')
