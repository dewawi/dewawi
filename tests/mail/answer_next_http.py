"""On after replying (block 5) over loopback HTTP with the real ACL and CSRF plugins and the synthetic SMTP server (nothing
is relayed): Antworten on a message opened in "Was ist offen?" carries its list context (place, filter, the row's pos) in
the address through the editor and its steps to the page of the attempt, which, once the server accepted the message,
leads to the open message after that row ("Nächste offene"), at the end "Keine weitere offene Nachricht"; five messages
are answered one after the other this way. The context never reaches the draft, the attempt or the message: the same
reply with and without it is handed over byte for byte alike. Refused, partial and unclear attempts name the problem and
no way on; a prepared reply keeps "Nächste vorbereitete Antwort" as its only one; the answered message never comes back as
the next one; a repeated send finds the known attempt. Cost: at most seven queries more on the page of the attempt, none
without an open-view context. Forged places, other views, other users and tenants widen nothing. No model is called."""
from pathlib import Path
import base64
import html as markup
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


# 3951 owns the personal mailbox "Büro W" and works and sends in the shared "Team W", which 3953 reads; 3955 owns "Büro X";
# 3954 belongs to tenant 2. Both senders use the synthetic SMTP account; tenant 1 works in Europe/Berlin.
account = smtp['accounts']['documents']
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
$row = static function (string $table, array $values) use ($db): int {
	foreach ($db->fetchAll("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'", [$table]) as $column) {
		$values += [$column['COLUMN_NAME'] => match (true) { str_contains($column['DATA_TYPE'], 'int') || in_array($column['DATA_TYPE'], ['decimal', 'float', 'double'], true) => 0,
			in_array($column['DATA_TYPE'], ['date', 'datetime', 'timestamp'], true) => '2026-01-01 00:00:00', default => '' }];
	}
	$db->insert($table, $values);
	return (int)$db->lastInsertId();
};
$db->query('INSERT IGNORE INTO email_suppression_state (id, version) VALUES (1, 1)');
// AI hints of tenant 1 are shown (a stand-in key, never used: no check is requested), so the synthetic results rank.
$access = (bool)$db->fetchOne('SELECT 1 FROM mailaiaccess WHERE clientid = 1');
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 50, ?, ?, ?, 4)'
	. ' ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = 50, credential = COALESCE(credential, VALUES(credential)), modified = VALUES(modified)',
	[DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'fake-answer-' . bin2hex(random_bytes(12))), $now, $now]);
foreach ([3951 => 1, 3953 => 1, 3954 => 2, 3955 => 1] as $user => $client) {
	$row('user', ['id' => $user, 'name' => 'Person ' . $user, 'email' => "person$user@firma.test", 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
	$row('permission', ['userid' => $user, 'clientid' => $client, 'deleted' => 0, 'contacts' => json_encode(['contact' => ['view', 'add', 'edit', 'send']])]);
}
$mailbox = static function (string $name, string $address, string $type, ?int $owner, array $members) use ($db, $now): int {
	$db->insert('mailbox', ['clientid' => 1, 'name' => $name, 'address' => $address, 'type' => $type, 'owneruserid' => $owner, 'aimode' => 'manual', 'created' => $now, 'sendmode' => 'own',
		'sendaddress' => $address, 'sendername' => $name, 'sendsignature' => '<p>Gruß aus ' . $name . '</p>', 'smtphost' => 'mail.test', 'smtpport' => SMTP_PORT, 'smtpsecure' => 'ssl', 'smtpauth' => 1,
		'smtpuser' => SMTP_USER, 'imaphost' => 'mail.test', 'imapport' => 993, 'imapsecurity' => 'tls', 'imapuser' => $address, 'credentialsource' => 'imap', 'syncenabled' => 1, 'syncstatus' => 'ok',
		'lastsuccess' => $now, 'foldersync' => $now]);
	$box = (int)$db->lastInsertId();
	$db->update('mailbox', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'mailbox', $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$box]), SMTP_PASSWORD)], ['id = ?' => $box]);
	foreach ($members as $user => $canWork) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => $user, 'canwork' => $canWork, 'cansend' => $canWork, 'created' => $now]);
	$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $box, 'name' => 'INBOX', 'role' => 'inbox', 'pathdelimiter' => '/', 'uidvalidity' => 7, 'uidnext' => 900, 'servercount' => 80, 'pendingcount' => 0,
		'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
	// The owner released the hints of a personal mailbox (Mail_Service_Ai::released()).
	if ($owner) $db->insert('mailboxlog', ['clientid' => 1, 'mailboxid' => $box, 'action' => 'ai_manual', 'actor' => $owner, 'created' => $now]);
	return $box;
};
$own = $mailbox('Büro W', 'buero-w@firma.test', 'personal', 3951, [3951 => 0]);
$team = $mailbox('Team W', 'team-w@firma.test', 'shared', null, [3951 => 1, 3953 => 0]);
$other = $mailbox('Büro X', 'buero-x@firma.test', 'personal', 3955, [3955 => 0]);
$ids = [];
$uid = 0;
// Unread messages asking for a reply (synthetic AI rows), newest first in the open view.
$add = static function (int $box, string $key, string $subject, int $minutes) use ($db, $now, &$ids, &$uid): int {
	$uid++;
	$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => $box, 'sourcekey' => hash('sha256', 'answer' . $uid), 'source' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => $uid,
		'messageid' => "answer-$uid@kunde-w.test", 'subject' => $subject, 'fromname' => 'Kunde ' . $uid, 'fromaddress' => "kunde$uid@kunde-w.test",
		'recipients' => json_encode([['name' => '', 'address' => 'buero-w@firma.test']]), 'bodytext' => "Guten Tag,\nbitte um Antwort zu $subject.", 'searchtext' => $subject,
		'receivedutc' => gmdate('Y-m-d H:i:s', time() - $minutes * 60), 'seenatimport' => 0, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/answer/' . $uid, 'rawsize' => 1,
		'rawsha256' => hash('sha256', 'answer raw' . $uid), 'bulkkind' => '', 'created' => $now]);
	$message = (int)$db->lastInsertId();
	$db->insert('mailai', ['clientid' => 1, 'mailboxid' => $box, 'mailmessageid' => $message, 'rawsha256' => hash('sha256', 'answer raw' . $uid), 'origin' => 'manual', 'requestedby' => 3951, 'state' => 'done',
		'category' => 'Anfrage', 'priority' => 'normal', 'reply' => 'ja', 'summary' => 'Zusammenfassung', 'created' => $now, 'requested' => $now, 'finished' => $now, 'checked' => $now]);
	return $ids[$key] = $message;
};
foreach (['Angebot Verdampfer', 'Rückfrage Montage', 'Termin Inbetriebnahme', 'Frage Ersatzteil', 'Reklamation Lüfter'] as $n => $subject) $add($own, 'w' . ($n + 1), $subject, 10 + $n * 10);
$add($own, 'z1', 'Zweite Anfrage', 200);
$add($team, 'b1', 'Anfrage Kühlraum', 30);
$add($team, 'f1', 'Anfrage Kältemittel', 60);
$add($team, 'p1', 'Anfrage Preise', 90);
$add($team, 'p2', 'Anfrage Lieferzeit', 120);
$add($other, 'x1', 'Fremde Nachricht', 5);
// Replies prepared for 3951 (M4-3): p1 ready to be taken, p2 waiting after it.
foreach (['p1', 'p2'] as $key) $db->insert('mailsuggest', ['clientid' => 1, 'mailboxid' => $team, 'mailmessageid' => $ids[$key], 'userid' => 3951, 'rawsha256' => $db->fetchOne('SELECT rawsha256 FROM mailmessage WHERE id = ?', [$ids[$key]]),
	'tone' => 'standard', 'state' => 'done', 'text' => 'Vorbereitete Antwort', 'requested' => $now, 'finished' => $now, 'origin' => 'auto']);
echo json_encode(['own' => $own, 'team' => $team, 'other' => $other, 'ids' => $ids, 'access' => $access]);
'''.replace('SMTP_PORT', str(smtp['port'])).replace('SMTP_USER', json.dumps(account['user'])).replace('SMTP_PASSWORD', "base64_decode('" + base64.b64encode(account['password'].encode()).decode() + "')"))
own, team, other, ids = seed['own'], seed['team'], seed['other'], seed['ids']
W = [ids[f'w{n}'] for n in range(1, 6)]
Z1, B1, F1, P1, P2, X1 = (ids[key] for key in ['z1', 'b1', 'f1', 'p1', 'p2', 'x1'])
seen = lambda message: php(f"echo json_encode((int)$db->fetchOne('SELECT COALESCE(r.seen, m.seenatimport) FROM mailmessage m LEFT JOIN mailmessageuser r ON r.clientid = m.clientid AND r.mailmessageid = m.id AND r.userid = 3951 WHERE m.id = {message}'));")
selects = lambda: php("echo json_encode((int)$db->fetchRow(\"SHOW GLOBAL STATUS LIKE 'Com_select'\")['Value']);")
# Everything DEWAWI stored of the user's drafts and attempts, to find any trace of a list context in it.
stored = lambda: php("echo json_encode(['drafts' => $db->fetchAll('SELECT * FROM maildraft WHERE userid = 3951 ORDER BY id'), 'sends' => $db->fetchAll('SELECT * FROM mailsend WHERE userid = 3951 ORDER BY id'),"
                     " 'links' => $db->fetchAll('SELECT l.* FROM mailsendlink l JOIN mailsend s ON s.clientid = l.clientid AND s.id = l.mailsendid WHERE s.userid = 3951')]);")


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
        return response.status, response.read().decode(), response.headers

    def get(self, path):
        return self.open(path)

    def post(self, path, fields, headers=None):
        return self.open(path, urllib.parse.urlencode(list(fields) + [('_csrf', self.token)]).encode(), dict({'Content-Type': 'application/x-www-form-urlencoded'}, **(headers or {})))

    def upload(self, path, fields, name, content):
        boundary = uuid.uuid4().hex
        body = b''.join(f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n'.encode() for key, value in list(fields) + [('_csrf', self.token)])
        body += f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="{name}"\r\nContent-Type: application/octet-stream\r\n\r\n'.encode() + content + f'\r\n--{boundary}--\r\n'.encode()
        return self.open(path, body, {'Content-Type': 'multipart/form-data; boundary=' + boundary})


def shown(path, width, locale):
    """The way on as Chromium shows it on the page of the attempt (block 5 layout): label, subject and arrow on one line in
    the button, the subject cut with its full text in the title, inside the outcome, 44 px tall on a phone, no overflow."""
    page = path + ('&' if '?' in path else '?') + urllib.parse.urlencode({'actor': 3951, 'tenant': 1, 'locale': locale})
    (work/'browser.html').write_text('''<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:900px;border:0}</style><pre id="result">PENDING</pre>
<iframe id="f" style="width:%dpx" src="%s"></iframe><script>
const f=document.getElementById('f');f.onload=()=>setTimeout(()=>{const d=f.contentDocument,r=document.getElementById('result');try{
 const a=d.querySelector('.dw-mail-send-result a[data-mail-next]'),s=a.querySelector('.dw-mail-next-subject'),box=d.querySelector('.dw-mail-send-result').getBoundingClientRect(),b=a.getBoundingClientRect();
 const range=d.createRange();range.selectNodeContents(a);const tops=[...range.getClientRects()].filter(x=>x.width>0).map(x=>x.top),flat=Math.max(...tops)-Math.min(...tops)<8;
 const cut=getComputedStyle(s).textOverflow==='ellipsis'&&getComputedStyle(s).overflow==='hidden'&&getComputedStyle(a).whiteSpace==='nowrap';
 const ok=flat&&a.title===s.textContent&&cut&&b.left>=box.left-1&&b.right<=box.right+1&&d.documentElement.scrollWidth<=f.clientWidth+1&&(f.clientWidth>767||b.height>=44);
 r.textContent=(ok?'PASS ':'FAIL ')+JSON.stringify({flat,h:Math.round(b.height),w:Math.round(b.width),box:Math.round(box.width),title:a.title,shown:s.textContent,sw:s.scrollWidth,cw:s.clientWidth});
}catch(e){r.textContent='FAIL '+e.message}},500);
</script>''' % (width, markup.escape(page)))
    browser = subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server', '--virtual-time-budget=20000', '--dump-dom',
                              '--user-data-dir='+str(work/f'chromium-answer-next-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=120)
    match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
    return markup.unescape(match.group(1)) if match else 'FAIL ' + browser.stderr[-500:]


def editor(body):
    """The editor form's fields as the browser would post them (hidden fields, inputs, the body, checked targets)."""
    form = re.search(r'<form class="dw-mail-compose"(.*?)</form>', body, re.S).group(1)
    fields = [(n, markup.unescape(v)) for n, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', form)]
    fields += [(n, markup.unescape(v)) for n, v in re.findall(r'<input class="dw-input" id="[^"]+" name="([^"]+)"[^>]*? value="([^"]*)"', form)]
    fields += [('body', markup.unescape(re.search(r'<textarea class="editor" id="mail-body" name="body"[^>]*>(.*?)</textarea>', form, re.S).group(1)))]
    fields += [('targets[]', markup.unescape(v)) for v in re.findall(r'<input type="checkbox" name="targets\[\]" value="([^"]+)" checked>', form)]
    return fields


def replace(fields, **values):
    return [(n, values.pop(n) if n in values else v) for n, v in fields] + list(values.items())


owner, reader, foreign, stranger = Session(3951), Session(3953), Session(3954, tenant=2), Session(3955)
xhr = {'X-Requested-With': 'XMLHttpRequest'}
local = lambda url: urllib.parse.urlparse(markup.unescape(url))
relative = lambda url: (lambda part: part.path + ('?' + part.query if part.query else ''))(local(url))
query = lambda url: urllib.parse.parse_qs(local(url).query)
location = lambda answer: answer[2].get('Location') or ''
plain = lambda url: local(url).path
answers = lambda body: [markup.unescape(href) for href in re.findall(r'<a class="dw-btn[^"]*" href="([^"]*/mail/compose/edit\?kind=[^"]*)"', body)]
action = lambda body: markup.unescape(re.search(r'<form class="dw-mail-compose" method="post" action="([^"]+)"', body).group(1))
data_edit = lambda body: markup.unescape(re.search(r'data-edit="([^"]+)"', body).group(1))
result = lambda body: (re.search(r'<div class="dw-alert dw-alert--\w+ dw-mail-send-result" role="status">(.*?)</div>\n</div>', body, re.S) or [None, ''])[1]
next_link = lambda body: re.search(r'<a class="dw-btn dw-btn--primary" rel="next" data-mail-next="(\d+)" href="([^"]+)" title="([^"]*)">Nächste offene: <span class="dw-mail-next-subject">([^<]+)</span>', result(body))
ended = lambda body: 'data-mail-next-end>Keine weitere offene Nachricht</span>' in result(body)
neither = lambda body: 'data-mail-next=' not in body and 'data-mail-next-end' not in body
back = lambda body: (lambda found: markup.unescape(found.group(1)) if found else None)(re.search(r'<a class="dw-btn dw-btn--ghost" href="([^"]+)" data-mail-back-list>Zurück zur Liste</a>', body))
CONTEXT = {'folder', 'mailbox', 'all', 'view', 'pos', 'page', 'after', 'before', 'q', 'rank', 'group'}


def links(body):
    """The links of the rows of a list to their messages, in the order of the list."""
    return [(int(row), markup.unescape(href)) for row, href in re.findall(r'<tr[^>]* data-mail-row="(\d+)">.*?<a[^>]* href="([^"]*/mail/index/message/id/\1\?[^"#]*)"', body, re.S)]


def normalized(raw):
    """A handed-over message without what differs on every send: its date, its ID and the MIME boundaries."""
    text = raw.decode().replace('\r\n', '\n')
    text = re.sub(r'^(Date|Message-ID): .*\n', '', text, flags=re.M | re.I)
    for boundary in set(re.findall(r'boundary="?([^";\n]+)"?', text)):
        text = text.replace(boundary, 'BOUNDARY')
    return text


def send(session, reply, fields=None, **changes):
    """Opens the editor of an answer link and sends its prefilled state (with changes); the attempt's address."""
    status, page, _ = session.get(relative(reply))
    check(status == 200, f'Editor {reply}: {status}')
    answer = session.post(relative(action(page)), replace(fields or editor(page), **changes))
    check(answer[0] == 302 and re.fullmatch(r'/mail/compose/view/id/[0-9]+', plain(location(answer))), f'Sent, to the attempt: {location(answer)}')
    return location(answer), page


control({'op': 'configure', 'behaviour': {}})
# --- Answer five open messages one after the other -------------------------------------------------------------------------
listing = owner.get(f'/mail/index?view=open&mailbox={own}')[1]
listed = links(listing)
check([row for row, _ in listed][:5] == W and all(query(href).get('pos') for _, href in listed), f'The open view lists the five first, each link with its place: {listed}')
path, chain, pdf = relative(listed[0][1]), [], b'%PDF-1.4\n% answer next\n%%EOF\n'
for step in range(5):
    status, body, _ = owner.get(path)
    current = int(re.search(r'/mail/index/message/id/(\d+)', path).group(1))
    chain.append(current)
    reply = answers(body)[0]
    carried = {key: value for key, value in query(reply).items() if key not in ('kind', 'source')}
    check(status == 200 and query(reply)['kind'] == ['reply'] and query(reply)['source'] == [str(current)] and carried == {key: value for key, value in query(path).items() if key in CONTEXT}
          and carried.get('pos') and carried.get('view') == ['open'] and carried.get('mailbox') == [str(own)] and 'origin' not in carried, f'Antworten carries the list context of {current}: {reply}')
    check(all(query(link)['kind'] != ['reply'] or link == reply for link in answers(body)) and all({key: value for key, value in query(link).items() if key not in ('kind', 'source')} == carried for link in answers(body)),
          'Every answer link carries the same context')
    status, page, _ = owner.get(relative(reply))
    fields = editor(page)
    check(status == 200 and query(action(page)) == carried and query(data_edit(page)) == carried and all(name not in CONTEXT for name, _ in fields), f'The editor carries it in its addresses only: {action(page)}')
    if step == 2:
        # A step of the editor (a file) keeps the context; the draft exists from then on.
        answer = owner.upload(relative(action(page)).replace('/mail/compose/send', '/mail/compose/upload'), fields, 'Datenblatt.pdf', pdf)
        check(answer[0] == 302 and query(location(answer)) == dict(carried, notice=['uploaded']), f'Upload: back to the editor with the context: {location(answer)}')
        page = owner.get(relative(location(answer)))[1]
        fields = editor(page)
        check('Datenblatt.pdf' in page and query(action(page)) == carried, 'The editor after the upload carries the context on')
    before = len(received())
    answer = owner.post(relative(action(page)), fields)
    outcome = location(answer)
    check(answer[0] == 302 and re.fullmatch(r'/mail/compose/view/id/[0-9]+', plain(outcome)) and query(outcome) == carried and len(received()) == before + 1, f'Sent once, to the attempt with the context: {outcome}')
    if step == 0:
        # A repeated form finds the known attempt and keeps the context; nothing is sent again.
        again = owner.post(relative(action(page)), fields)
        check(query(location(again)) == carried and location(owner.get(relative(location(again))))
              == outcome and len(received()) == before + 1, f'Double submit: the same attempt, one message: {location(again)}')
    status, body, _ = owner.get(relative(outcome))
    found = next_link(body)
    check(status == 200 and 'Vom Mailserver angenommen' in result(body) and back(body) and query(back(body)) == {key: value for key, value in carried.items() if key != 'pos'}
          and back(body).endswith(f'#mail-row-{current}'), f'Accepted, the way back to the list: {back(body)}')
    if step < 4:
        check(found and int(found.group(1)) == W[step + 1] and int(found.group(1)) != current and markup.unescape(found.group(4)) == php(f"echo json_encode($db->fetchOne('SELECT subject FROM mailmessage WHERE id = {W[step + 1]}'));")
              and seen(W[step + 1]) == 0 and 'data-mail-next-prepared' not in body, f'Nächste offene: the message after the row, not read yet: {found and found.groups()}')
        path = relative(found.group(2))
        if step == 0:
            for locale in ['de_DE', 'en_US']:
                for width in [1280, 390]:
                    seen_as = shown(relative(outcome), width, locale)
                    check(seen_as.startswith('PASS'), f'The way on in one line, {locale} {width}: {seen_as}')
        check(query(path)['pos'] != carried['pos'] and {key: value for key, value in query(path).items() if key != 'pos'} == {key: value for key, value in carried.items() if key != 'pos'}, 'Its link carries its own place')
    else:
        check(found and int(found.group(1)) == Z1, 'After the five: the sixth message of the list')
        final = outcome
check(chain == W, f'Five answers, one after the other: {chain}')
# The answered messages never come back: the one after the last answer's row is the one that follows, the answered ones left out.
body = owner.get(relative(final))[1]
check(int(next_link(body).group(1)) not in W, 'The answered message and those before never come back as the next one')
# The sixth, the last to answer, the same way. The answered ones are open under "Wir warten" now, after every message that
# needs a reply: the way on reaches them only there, in the order of the list, never the one just answered.
outcome, _ = send(owner, answers(owner.get(relative(next_link(body).group(2)))[1])[0])
body = owner.get(relative(outcome))[1]
order = [row for row, _ in links(owner.get(f'/mail/index?view=open&mailbox={own}')[1])]
check(next_link(body) and int(next_link(body).group(1)) == order[0] == W[0] and order == W + [Z1] and 'Wir warten' in owner.get(f'/mail/index?view=open&mailbox={own}')[1],
      f'After the last reply the list goes on under Wir warten, with the first answered: {order}')
# Once those are done, the list ends.
php(f"$db->query(\"UPDATE mailmessage SET mark = 'done' WHERE id IN ({','.join(map(str, W + [Z1]))})\"); echo 'null';")
body = owner.get(relative(outcome))[1]
check(ended(body) and not next_link(body) and back(body), 'At the end of the list: Keine weitere offene Nachricht, and the way back')

# --- The context changes nothing that is sent or stored --------------------------------------------------------------------
team_rows = links(owner.get(f'/mail/index?view=open&mailbox={team}')[1])
team_place = lambda message: next(href for row, href in team_rows if row == message)
plain_reply = answers(owner.get(f'/mail/index/message/id/{B1}')[1])[0]
check(set(query(plain_reply)) == {'kind', 'source'}, f'Opened directly: Antworten carries nothing: {plain_reply}')
before = len(received())
without, _ = send(owner, plain_reply)
with_reply = answers(owner.get(relative(team_place(B1)))[1])[0]
check(query(with_reply).get('pos') and query(with_reply).get('mailbox') == [str(team)], 'Opened in the open view of the team: with the context')
within, _ = send(owner, with_reply)
first, second = received()[before:]
check(query(without) == {} and query(within).get('pos') == query(with_reply)['pos'], f'The attempt of the first has no context, the second has it: {without} {within}')
check(first['from'] == second['from'] and first['to'] == second['to'] and normalized(first['raw']) == normalized(second['raw']), 'The same reply with and without the context: the same envelope and bytes')
dump = json.dumps(stored(), ensure_ascii=False)
check(all(value not in dump for value in [query(with_reply)['pos'][0], 'view=open', 'pos=']), 'No draft, attempt or link of an attempt holds the context')
attempts = stored()['sends'][-2:]
differ = {key for key in attempts[0] if attempts[0][key] != attempts[1][key]}
check('fingerprint' not in differ and differ <= {'id', 'draftid', 'emailmessageid', 'created', 'reserved', 'started', 'finished', 'handoff', 'messageid', 'modified', 'rawpath', 'rawsha256', 'rawsize', 'copystate', 'copyattempts', 'copied', 'token'},
      f'The two attempts hold the same content (fingerprint) and differ only in what differs on every send: {sorted(differ)}')
# Its page costs at most seven queries more with the context (the place, the next message and the five reads any ranking of
# the open view makes once per request: the series, the tenant's AI access, the contact permission, the user twice), none
# without the place of a row of an open view.
number = lambda url: (lambda start: (owner.get(relative(url)), selects() - start)[1])(selects())
plainly = number(plain(within))
extra = number(within) - plainly
check(0 < extra <= 7 and next_link(owner.get(relative(within))[1]), f'At most seven queries more for the way on: {extra}')
print(f'Page of the attempt with the way on: {extra} queries more')
check(number(plain(within) + '?' + urllib.parse.urlencode({'mailbox': team, 'view': 'tidy', 'pos': query(with_reply)['pos'][0]})) - plainly == 0, 'None for another view')
check(number(plain(within) + '?' + urllib.parse.urlencode({'mailbox': team})) - plainly == 0, 'None for a list without the place of a row')

# --- Refused, partial and unclear attempts: the problem first, no way on ----------------------------------------------------
f_reply = answers(owner.get(relative(team_place(F1)))[1])[0]
for behaviour, state, text in [({'data': 'reject'}, 'rejected', 'Entwurf bearbeiten'), ({'reject': ['nebenan@kunde-w.test']}, 'partial', 'Neuer Entwurf an die abgelehnten Adressen'),
                               ({'data': 'drop'}, 'unclear', 'Geprüft: als neuen Entwurf übernehmen')]:
    control({'op': 'configure', 'behaviour': behaviour})
    outcome, _ = send(owner, f_reply, cc='nebenan@kunde-w.test', subject='AW: Anfrage Kältemittel ' + state)
    control({'op': 'configure', 'behaviour': {}})
    status, body, _ = owner.get(relative(outcome))
    check(php(f"echo json_encode($db->fetchOne('SELECT state FROM mailsend WHERE id = {plain(outcome).rsplit('/', 1)[1]}'));") == state and text in result(body) and neither(body)
          and 'data-mail-next-prepared' not in body and back(body), f'{state}: the problem and its step, no way on, the way back: {result(body)[:300]}')
    extra = number(outcome) - number(plain(outcome))
    # The place (membership) and the user of the model that checks it; no lookup of a next message.
    check(extra == 2, f'{state}: two queries more, the place: {extra}')
    if state == 'rejected':
        edit = markup.unescape(re.search(r'<a class="dw-btn dw-btn--primary" href="([^"]+)">Entwurf bearbeiten</a>', result(body)).group(1))
        check(query(edit) == query(outcome), 'Entwurf bearbeiten keeps the context')

# --- A prepared reply keeps its own way on -----------------------------------------------------------------------------------
p_reply = answers(owner.get(relative(team_place(P1)))[1])[0]
status, page, _ = owner.get(relative(p_reply))
saved = json.loads(owner.post('/mail/compose/save', replace(editor(page), subject='AW: Anfrage Preise – vorbereitet'), headers=xhr)[1])
php(f"$db->update('mailsuggest', ['draftid' => {saved['id']}], ['mailmessageid = ?' => {P1}, 'userid = ?' => 3951]); echo 'null';")
status, page, _ = owner.get(f"/mail/compose/edit/id/{saved['id']}?" + urllib.parse.urlencode({key: value[0] for key, value in query(p_reply).items() if key not in ('kind', 'source')}))
outcome = location(owner.post(relative(action(page)), editor(page)))
body = owner.get(relative(outcome))[1]
check('Vom Mailserver angenommen' in result(body) and f'/mail/index/message/id/{P2}?' in result(body) and 'data-mail-next-prepared' in result(body) and 'data-mail-next=' not in body and 'data-mail-next-end' not in body,
      'A prepared reply: Nächste vorbereitete Antwort, the only way on')

# --- Forged, foreign and other places widen nothing --------------------------------------------------------------------------
forged = '0.0.0.0.-.0.99991231235959.9999999999'
reply = f'/mail/compose/edit?kind=reply&source={F1}&' + urllib.parse.urlencode({'mailbox': other, 'view': 'open', 'pos': forged})
outcome, _ = send(owner, reply, subject='AW: gefälscht')
body = owner.get(relative(outcome))[1]
check(query(outcome).get('mailbox') is None and next_link(body) and int(next_link(body).group(1)) != X1, f'Another user\'s mailbox is dropped; the way on stays in the own lists: {outcome}')
for value in ['abc', '1.2', "1.0.0.0.-.0.20260101000000.5'--", '<b>']:
    status, body, _ = owner.get(plain(within) + '?' + urllib.parse.urlencode({'mailbox': team, 'view': 'open', 'pos': value}))
    check(status == 200 and neither(body) and not back(body) and '&lt;b&gt;' not in body, f'An invalid place is no context: {value}')
check(all(session.get(relative(within))[0] in (403, 404) for session in [stranger, foreign, reader]), 'Only the author sees the attempt, with or without a context')
check(answers(reader.get(relative(team_place(B1)))[1]) == [] and 'kind=reply' not in reader.get(f'/mail/index/message/id/{B1}')[1], 'A reader has no answer links')
php(f"""$db->query('SET SESSION foreign_key_checks = 0');
[$drafts, $sends] = [implode(',', $db->fetchCol('SELECT id FROM maildraft WHERE userid = 3951') ?: [0]), implode(',', $db->fetchCol('SELECT id FROM mailsend WHERE userid = 3951') ?: [0])];
foreach ($db->fetchCol("SELECT DISTINCT table_name FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'draftid' AND table_name LIKE 'mail%'") as $table) $db->query("DELETE FROM `$table` WHERE draftid IN ($drafts)");
foreach ($db->fetchCol("SELECT DISTINCT table_name FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'mailsendid' AND table_name LIKE 'mail%'") as $table) $db->query("DELETE FROM `$table` WHERE mailsendid IN ($sends)");
foreach ($db->fetchCol("SELECT DISTINCT table_name FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'mailboxid' AND table_name LIKE 'mail%'") as $table) $db->query("DELETE FROM `$table` WHERE mailboxid IN ({own}, {team}, {other})");
foreach ($db->fetchCol("SELECT DISTINCT table_name FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'userid' AND table_name LIKE 'mail%'") as $table) $db->query("DELETE FROM `$table` WHERE userid IN (3951, 3953, 3954, 3955)");
$db->query('DELETE FROM mailbox WHERE id IN ({own}, {team}, {other})'); $db->query('DELETE FROM permission WHERE userid IN (3951, 3953, 3954, 3955)'); $db->query('DELETE FROM user WHERE id IN (3951, 3953, 3954, 3955)');
if (!{'true' if seed['access'] else 'false'}) $db->query('DELETE FROM mailaiaccess WHERE clientid = 1');
$db->query('SET SESSION foreign_key_checks = 1'); echo 'null';""")
print(f'PASS: {checks} checks of the way on after replying')
