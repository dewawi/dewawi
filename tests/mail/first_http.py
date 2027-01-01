"""On from "Zuerst bearbeiten" (block 6) over loopback HTTP with the real ACL and CSRF plugins: the first matters of the
start view carry their place among them (view=open, first=1, pos); their message names the next one in the order of the
start view (openfirst) among ranks 1 to 3 only, also beyond the five shown, and at their end "Keine weitere dringende
Nachricht" with the way to "Was ist offen?"; the way back, "Erledigt" and every way to the list lead to the start view. A
decision on the message page (block 4) and a reply sent from it (block 5) keep the place. The message page costs at most
three queries more than without it. Refused or ignored: first=1 without an open view or a valid place, forged places,
another tenant, another user's mailbox; a reader moves on within their list only. No model is called; the one reply goes
to the synthetic SMTP server of the fixture, nothing is relayed."""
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


# 3961 owns the personal mailbox "Büro F" and works and sends in the shared "Team F", which 3963 reads; 3965 owns "Büro G";
# 3964 belongs to tenant 2. Tenant 1 works in Europe/Berlin (tests/mail/bootstrap.php).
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
	[DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'fake-first-' . bin2hex(random_bytes(12))), $now, $now]);
foreach ([3961 => 1, 3963 => 1, 3964 => 2, 3965 => 1] as $user => $client) {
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
$own = $mailbox('Büro F', 'buero-f@firma.test', 'personal', 3961, [3961 => 0]);
$team = $mailbox('Team F', 'team-f@firma.test', 'shared', null, [3961 => 1, 3963 => 0]);
$other = $mailbox('Büro G', 'buero-g@firma.test', 'personal', 3965, [3965 => 0]);
$ids = [];
$uid = 0;
// Unread messages with synthetic AI rows: $ai sets priority and reply, $follow the matter people decided, $mark a mark.
$add = static function (int $box, string $key, string $subject, int $hours, array $ai = [], ?array $follow = null, ?string $mark = null) use ($db, $now, &$ids, &$uid): int {
	$uid++;
	$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => $box, 'sourcekey' => hash('sha256', 'first' . $uid), 'source' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => $uid,
		'messageid' => "first-$uid@kunde-f.test", 'subject' => $subject, 'fromname' => 'Kunde ' . $uid, 'fromaddress' => "kunde$uid@kunde-f.test",
		'recipients' => json_encode([['name' => '', 'address' => 'buero-f@firma.test']]), 'bodytext' => "Guten Tag,\nbitte um Antwort zu $subject.", 'searchtext' => $subject,
		'receivedutc' => gmdate('Y-m-d H:i:s', time() - $hours * 3600), 'seenatimport' => 0, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/first/' . $uid, 'rawsize' => 1,
		'rawsha256' => hash('sha256', 'first raw' . $uid), 'bulkkind' => '', 'mark' => $mark, 'created' => $now]);
	$message = (int)$db->lastInsertId();
	$db->insert('mailai', $ai + ['clientid' => 1, 'mailboxid' => $box, 'mailmessageid' => $message, 'rawsha256' => hash('sha256', 'first raw' . $uid), 'origin' => 'manual', 'requestedby' => 3961, 'state' => 'done',
		'category' => 'Anfrage', 'priority' => 'normal', 'reply' => 'ja', 'summary' => 'Zusammenfassung', 'created' => $now, 'requested' => $now, 'finished' => $now, 'checked' => $now]);
	if ($follow !== null) $db->insert('mailfollow', $follow + ['clientid' => 1, 'mailboxid' => $box, 'mailmessageid' => $message, 'userid' => 0, 'changedby' => 3961, 'changed' => $now]);
	return $ids[$key] = $message;
};
$berlin = new DateTimeZone('Europe/Berlin');
$day = static fn(string $at) => (new DateTimeImmutable($at, $berlin))->format('Y-m-d');
// Nine first matters: two due by people, a pickup whose AI day passed (due, but after the urgent ones among the first matters,
// Mail_Model_Inbox::passed()), two urgent, four to answer; then work and waiting, which are no first matters.
$add($own, 'd1', 'Rückfrage Lieferschein', 50, [], ['deadlineset' => 1, 'deadline' => $day('yesterday')]);
$add($own, 'd2', 'Termin Wartung', 3, [], ['deadlineset' => 1, 'deadline' => $day('today')]);
$add($own, 'a1', 'Abholung Palette', 72, ['reply' => 'nein', 'replykind' => 'handlung', 'category' => 'Service', 'deadline' => 'am Montag', 'duedate' => $day('-2 days'), 'nextstep' => 'Palette bereitstellen']);
$add($own, 'u1', 'Störung Kühlzelle', 8, ['priority' => 'dringend', 'reply' => 'nein']);
$add($own, 'u2', 'Ausfall Verdichter', 30, ['priority' => 'dringend', 'reply' => 'nein']);
foreach (['Frage zum Angebot', 'Bitte um Preis', 'Rückfrage Montage', 'Frage Ersatzteil'] as $n => $subject) $add($own, 'r' . ($n + 1), $subject, 4 + $n * 6);
$add($own, 'k1', 'Wichtige Unterlage', 2, ['reply' => 'nein'], null, 'important');
$add($own, 'k2', 'Warten auf Freigabe', 1, [], ['need' => 'waiting', 'waitingon' => 'customer']);
$add($team, 't1', 'Anfrage Kühlraum', 12);
$add($team, 't2', 'Anfrage Kältemittel', 24);
$add($other, 'o1', 'Fremde Nachricht', 1);
// The first matters in the order of the start view, beyond the five it shows: the open view of the place in the order of its
// first matters (openfirst), its ranks 1 to 3, as the start view reads them (Mail_Model_Inbox::first()).
mailActor(3961, 1);
$inbox = new Mail_Model_Inbox();
$order = static fn(int $box): array => array_map(static fn(array $row) => (int)$row['id'], array_values(array_filter($inbox->messages($box, 1, ['view' => 'open', 'first' => true] + Mail_Model_Inbox::filter([]), $berlin)['rows'],
	static fn(array $row) => $row['openrank'] >= 1 && $row['openrank'] <= 3)));
$open = $inbox->messages($own, 1, ['view' => 'open'] + Mail_Model_Inbox::filter([]), $berlin)['rows'];
$ranks = array_map(static fn(array $row) => (int)$row['openrank'], array_column($open, null, 'id'));
echo json_encode(['openorder' => array_map(static fn(array $row) => (int)$row['id'], array_values(array_filter($open, static fn(array $row) => $row['openrank'] <= 3))), 'own' => $own, 'team' => $team, 'other' => $other, 'ids' => $ids, 'access' => $access, 'order' => $order($own), 'teamorder' => $order($team), 'ranks' => $ranks]);
'''.replace('SMTP_PORT', str(smtp['port'])).replace('SMTP_USER', json.dumps(account['user'])).replace('SMTP_PASSWORD', "base64_decode('" + base64.b64encode(account['password'].encode()).decode() + "')"))
own, team, other, ids, ORDER, TEAM = seed['own'], seed['team'], seed['other'], seed['ids'], seed['order'], seed['teamorder']
RANKS = {int(key): value for key, value in seed['ranks'].items()}
D1, D2, A1, U1, U2, K1, K2, T1, T2, O1 = (ids[key] for key in ['d1', 'd2', 'a1', 'u1', 'u2', 'k1', 'k2', 't1', 't2', 'o1'])
R = [ids[f'r{n}'] for n in range(1, 5)]
check(sorted(ORDER) == sorted([D1, D2, A1, U1, U2] + R) and RANKS[A1] == 1 and RANKS[K1] == 4 and RANKS[K2] == 5 and {RANKS[m] for m in ORDER} == {1, 2, 3},
      f'The fixture: nine first matters of ranks 1 to 3, one to work on, one waiting: {ORDER} {RANKS}')
# The two orders differ: Was ist offen? lists the passed pickup with its rank before the urgent ones, the first matters after them.
check(sorted(seed['openorder']) == sorted(ORDER) and seed['openorder'] != ORDER and ORDER.index(A1) > ORDER.index(U2) and seed['openorder'].index(A1) < seed['openorder'].index(U1),
      f'The order of the first matters is not that of Was ist offen?: {ORDER} against {seed["openorder"]}')
seen = lambda message: php(f"echo json_encode((int)$db->fetchOne('SELECT COALESCE(r.seen, m.seenatimport) FROM mailmessage m LEFT JOIN mailmessageuser r ON r.clientid = m.clientid AND r.mailmessageid = m.id AND r.userid = 3961 WHERE m.id = {message}'));")
selects = lambda: php("echo json_encode((int)$db->fetchRow(\"SHOW GLOBAL STATUS LIKE 'Com_select'\")['Value']);")
revision = lambda message: php(f"echo json_encode((int)$db->fetchOne('SELECT workrevision FROM mailmessage WHERE id = {message}'));")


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

    def post(self, path, fields):
        return self.open(path, urllib.parse.urlencode(list(fields.items() if isinstance(fields, dict) else fields) + [('_csrf', self.token)]).encode(), {'Content-Type': 'application/x-www-form-urlencoded'})


owner, reader, foreign, stranger = Session(3961), Session(3963), Session(3964, tenant=2), Session(3965)
# Addresses from attributes are HTML-escaped; a Location header is not (unescaping it would read "&not…" as "¬…").
local = lambda url: urllib.parse.urlparse(markup.unescape(url) if '&amp;' in url else url)
relative = lambda url: (lambda part: part.path + ('?' + part.query if part.query else ''))(local(url))
query = lambda url: urllib.parse.parse_qs(local(url).query)
flat = lambda url: dict(urllib.parse.parse_qsl(local(url).query))
# The address of the list (the route names the index action /mail).
listed = lambda url: local(url).path in ('/mail', '/mail/index')
location = lambda answer: answer[2].get('Location') or ''
pager = lambda body: (re.search(r'<nav class="dw-mail-pager" aria-label="[^"]+">(.*?)</nav>', body, re.S) or [None, ''])[1]
next_link = lambda body: re.search(r'<a class="dw-mail-pager__next" rel="next" data-mail-next="(\d+)" href="([^"]+)" title="([^"]*)"><span class="dw-mail-pager__label">([^<]+)</span>', pager(body))
notice_link = lambda body: re.search(r'<a class="dw-mail-notice-next" data-mail-next="(\d+)" href="([^"]+)">([^<]+) <span aria-hidden="true">›</span></a>', body)
open_link = lambda body: re.search(r'<a class="dw-mail-pager__next" data-mail-next-open href="([^"]+)">([^<]+) <span aria-hidden="true">›</span></a>', pager(body))
back_link = lambda body: (lambda found: found.group(1) if found else None)(re.search(r'<a class="dw-mail-pager__back" href="([^"]+)">', pager(body)))
ended = lambda body: 'data-mail-next-end>Keine weitere dringende Nachricht</span>' in pager(body)
neither = lambda body: 'dw-mail-pager__next' not in body and 'data-mail-next-end' not in body and 'dw-mail-notice-next' not in body
answers = lambda body: [markup.unescape(href) for href in re.findall(r'<a class="dw-btn[^"]*" href="([^"]*/mail/compose/edit\?kind=reply[^"]*)"', body)]
PLACE = {'view': ['open'], 'first': ['1']}


def links(body):
    """The links of the rows of a list to their messages, in the order of the list."""
    return [(int(row), markup.unescape(href)) for row, href in re.findall(r'<tr[^>]* data-mail-row="(\d+)">.*?<a[^>]* href="([^"]*/mail/index/message/id/\1\?[^"#]*)"', body, re.S)]


def carries(url, mailbox):
    """The address carries the place among the first matters of the mailbox: view=open, first=1 and a key in their order."""
    values = query(url)
    return all(values.get(key) == value for key, value in PLACE.items()) and values.get('mailbox') == [str(mailbox)] \
        and bool(re.fullmatch(r'\d+\.\d+\.\d+\.(?:\d{8}|-)\.\d+\.\d{14}\.\d+', (values.get('pos') or [''])[0]))


# --- The first matters of the start view carry their place among them ---------------------------------------------------------
start = owner.get(f'/mail/index?mailbox={own}')[1]
rows = links(start)
first = [(row, href) for row, href in rows if 'first=1' in href]
check([row for row, _ in first] == ORDER[:5] and all(carries(href, own) for _, href in first), f'Zuerst bearbeiten: the first five in their order, each with its place: {first}')
check(all('pos' not in query(href) for row, href in rows if row not in ORDER[:5]) and {K1, K2} <= {row for row, _ in rows}, 'Other rows of the start view carry no place')
listed_open = links(owner.get(f'/mail/index?mailbox={own}&view=open')[1])
check(all('first' not in query(href) and query(href).get('pos') for _, href in listed_open), 'Was ist offen? keeps its own place, without first=1')

# --- Work through them: past the fifth, ranks 1 to 3 only, then the end ----------------------------------------------------------
path, chain, body = relative(first[0][1]), [], None
for step in range(12):
    status, body, _ = owner.get(path)
    check(status == 200, f'Message page {path}: {status}')
    chain.append(int(re.search(r'/mail/index/message/id/(\d+)', path).group(1)))
    back = back_link(body)
    check(back and listed(back) and flat(back) == {'mailbox': str(own)} and local(markup.unescape(back)).fragment == f'mail-row-{chain[-1]}',
          f'The way back leads to the start view, to the row: {back}')
    found = next_link(body)
    if not found:
        break
    check(carries(found.group(2), own) and found.group(4) == 'Nächste offene:' and seen(int(found.group(1))) == 0, f'The next one carries its place among the first matters: {found.group(2)}')
    path = relative(found.group(2))
check(chain == ORDER and K1 not in chain and K2 not in chain, f'Nächste offene follows the order of the start view past the fifth, ranks 1 to 3 only: {chain} (expected {ORDER})')
check(ended(body) and open_link(body) and listed(open_link(body).group(1)) and flat(open_link(body).group(1)) == {'mailbox': str(own), 'view': 'open'}
      and open_link(body).group(2) == 'Was ist offen?', 'At their end: Keine weitere dringende Nachricht and the way to Was ist offen?')
check(all(seen(message) == 0 for message in chain), 'Opening and moving on store nothing: the read state stays as it was')
english = Session(3961, locale='en_US').get(path)[1]
check('No further urgent message' in english and 'What is open?' in english, 'English texts')
last = path
place = {row: flat(href) for row, href in first}

# --- The message page costs at most three queries more than without the place ---------------------------------------------------
direct = f'/mail/index/message/id/{ORDER[2]}'
plain = f'{direct}?' + urllib.parse.urlencode({'mailbox': own})
placed = f'{direct}?' + urllib.parse.urlencode(place[ORDER[2]])
owner.get(placed)
counts = []
for url in [plain, placed, plain, placed]:
    mark = selects()
    owner.get(url)
    counts.append(selects() - mark)
check(0 < counts[1] - counts[0] <= 3 and counts[3] - counts[2] == counts[1] - counts[0], f'The next one among the first matters costs at most three queries: {counts}')
print(f'Message page with the place among the first matters: {counts[1] - counts[0]} queries more')

# --- Block 4: a decision at the top of the page keeps the place and the next one ------------------------------------------------
page = owner.get(relative(first[0][1]))[1]
form = re.search(r'<form class="dw-mail-inline[^"]*" method="post" action="/mail/index/follow">((?:(?!</form>).)*?data-mail-decision="followup:tomorrow".*?)</form>', page, re.S)
fields = dict(re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', markup.unescape(form.group(1)))) if form else {}
check(form and fields.get('return') == 'message' and fields.get('first') == '1' and fields.get('pos') == place[ORDER[0]]['pos'], f'The decision carries the place: {fields}')
answer = owner.post('/mail/index/follow', {key: value for key, value in fields.items() if key != '_csrf'})
check(answer[0] == 302 and local(location(answer)).path == f'/mail/index/message/id/{ORDER[0]}' and carries(location(answer), own), f'Back to the message with its place: {location(answer)}')
body = owner.get(relative(location(answer)))[1]
check(next_link(body) and int(next_link(body).group(1)) == ORDER[1] and set(re.findall(r'data-mail-next="(\d+)"', body)) == {str(ORDER[1])} and 'id="mail-decided"' in body,
      f'After the decision (its notice on the page) the next one is still the one after its place: {re.findall(r"data-mail-next=.(\d+)", body)} {ORDER[1]}')
undo = re.search(r'<form[^>]*action="/mail/index/follow"[^>]*>((?:(?!</form>).)*?name="op" value="undo".*?)</form>', body, re.S)
answer = owner.post('/mail/index/follow', {k: v for k, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', markup.unescape(undo.group(1))) if k != '_csrf'}) if undo else (0, '', {})
check(answer[0] == 302 and carries(location(answer), own), f'Rückgängig keeps the place as well: {location(answer)}')

# --- Block 5: a reply sent from it offers the next one of the first matters ---------------------------------------------------------
control({'op': 'configure', 'behaviour': {}})


def sent(message, path):
    """Antworten on the message page at path, Senden in the editor: the page of the attempt and its result."""
    reply = answers(owner.get(path)[1])[0]
    check(carries(reply, own) and query(reply)['source'] == [str(message)], f'Antworten carries the place: {reply}')
    editor_page = owner.get(relative(reply))[1]
    action = markup.unescape(re.search(r'<form class="dw-mail-compose" method="post" action="([^"]+)"', editor_page).group(1))
    form = re.search(r'<form class="dw-mail-compose"(.*?)</form>', editor_page, re.S).group(1)
    fields = [(n, markup.unescape(v)) for n, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', form)]
    fields += [(n, markup.unescape(v)) for n, v in re.findall(r'<input class="dw-input" id="[^"]+" name="([^"]+)"[^>]*? value="([^"]*)"', form)]
    fields += [('body', 'Danke, wir melden uns.')] + [('targets[]', markup.unescape(v)) for v in re.findall(r'<input type="checkbox" name="targets\[\]" value="([^"]+)" checked>', form)]
    check(carries(action, own), f'The editor sends with the place: {action}')
    answer = owner.post(relative(action), [(n, v) for n, v in fields if n != '_csrf'])
    check(answer[0] == 302 and re.fullmatch(r'/mail/compose/view/id/\d+', local(location(answer)).path) and carries(location(answer), own), f'Sent, to the attempt with its place: {location(answer)}')
    body = owner.get(relative(location(answer)))[1]
    return body, (re.search(r'<div class="dw-alert dw-alert--\w+ dw-mail-send-result" role="status">(.*?)</div>\n</div>', body, re.S) or [None, ''])[1]


body, result = sent(ORDER[0], relative(first[0][1]))
sent_next = re.search(r'data-mail-next="(\d+)" href="([^"]+)"', result)
check('Vom Mailserver angenommen' in result and sent_next and int(sent_next.group(1)) == ORDER[1] and carries(sent_next.group(2), own), f'After sending: the next first matter: {result[:400]}')
back = re.search(r'<a class="dw-btn dw-btn--ghost" href="([^"]+)" data-mail-back-list>', body)
check(back and flat(back.group(1)) == {'mailbox': str(own)} and local(markup.unescape(back.group(1))).fragment == f'mail-row-{ORDER[0]}', 'Zurück zur Liste leads to the start view')
# The last of the first matters answered: the page of the attempt names no next one but their end and Was ist offen?.
body, result = sent(ORDER[-1], last)
onward = re.search(r'<a class="dw-btn dw-btn--ghost" data-mail-next-open href="([^"]+)">([^<]+) <span aria-hidden="true">›</span></a>', result)
check('Vom Mailserver angenommen' in result and 'data-mail-next=' not in result and 'data-mail-next-end>Keine weitere dringende Nachricht</span>' in result
      and onward and listed(onward.group(1)) and flat(onward.group(1)) == {'mailbox': str(own), 'view': 'open'} and onward.group(2) == 'Was ist offen?',
      f'After the last one: Keine weitere dringende Nachricht and the way to Was ist offen?: {result[:600]}')

# --- Erledigt of a team request on its page: the start view with the way on among its first matters -----------------------------
team_first = [(row, href) for row, href in links(owner.get(f'/mail/index?mailbox={team}')[1]) if 'first=1' in href]
check([row for row, _ in team_first] == TEAM == [T1, T2] and all(carries(href, team) for _, href in team_first), f'The team start view: {team_first}')
answer = owner.post('/mail/index/work', {'id': T1, 'op': 'done', 'revision': revision(T1), **flat(team_first[0][1])})
target = location(answer)
check(answer[0] == 302 and listed(target) and 'view' not in query(target) and query(target).get('first') == ['1'] and query(target).get('notice') == ['work_done'],
      f'Erledigt returns to the start view, not to Was ist offen?: {target}')
body = owner.get(relative(target))[1]
found = notice_link(body)
check('Zuerst bearbeiten' in body and found and int(found.group(1)) == T2 and carries(found.group(2), team), 'Weiter zur nächsten leads to the next first matter, with its place')
answer = owner.post('/mail/index/work', {'id': T2, 'op': 'done', 'revision': revision(T2), **flat(found.group(2))})
check(neither(owner.get(relative(location(answer)))[1]), 'At their end the notice offers nothing')
check('dw-mail-notice-next' not in owner.get(f'/mail/index?mailbox={team}&first=1&pos=' + place[ORDER[0]]['pos'])[1], 'Without a done notice the start view offers no way on')

# --- Refused or ignored -----------------------------------------------------------------------------------------------------------
target = ORDER[3]
for values in [{'mailbox': own, 'first': '1', 'pos': place[target]['pos']}, {'mailbox': own, 'view': 'tidy', 'first': '1', 'pos': place[target]['pos']},
               {'mailbox': own, 'view': 'open', 'first': '1'}]:
    body = owner.get(f'/mail/index/message/id/{target}?' + urllib.parse.urlencode(values))[1]
    check(neither(body) and 'first=1' not in pager(body), f'first=1 counts only with an open view and its place: {values}')
body = owner.get(f'/mail/index/message/id/{target}?' + urllib.parse.urlencode({'mailbox': own, 'view': 'open', 'pos': place[target]['pos']}))[1]
check('first=1' not in body and 'Keine weitere dringende' not in body, 'Without first=1 the place is one of Was ist offen?')
for value in ['abc', '1.2', '1.0.0.-.0.20260101000000.5.9', "1.0.0.-.0.20260101000000.5'--", '<b>']:
    status, body, _ = owner.get(f'/mail/index/message/id/{target}?' + urllib.parse.urlencode({'mailbox': own, 'view': 'open', 'first': '1', 'pos': value}))
    check(status == 200 and neither(body) and '&lt;b&gt;' not in body and 'first=1' not in pager(body), f'An invalid place is no place: {value}')
forged = '0.0.0.-.0.99991231235959.9999999999'
body = owner.get(f'/mail/index/message/id/{target}?' + urllib.parse.urlencode({'mailbox': other, 'view': 'open', 'first': '1', 'pos': forged}))[1]
check(next_link(body) and int(next_link(body).group(1)) in ORDER + TEAM and int(next_link(body).group(1)) != O1, 'A forged place and another user\'s mailbox: at most another first matter of the own lists')
body = owner.get(f'/mail/index/message/id/{K1}?' + urllib.parse.urlencode({'mailbox': own, 'view': 'open', 'first': '1', 'pos': forged}))[1]
check(next_link(body) and int(next_link(body).group(1)) == ORDER[0], 'A place before every first matter leads to the first one, never to work or waiting')
body = stranger.get(f'/mail/index/message/id/{O1}?' + urllib.parse.urlencode({'mailbox': own, 'view': 'open', 'first': '1', 'pos': forged}))[1]
check(not next_link(body) and 'data-mail-next-end' in body, 'Another user with a foreign mailbox in the context: only the own list, where nothing follows')
check(stranger.get(f'/mail/index/message/id/{ORDER[0]}?' + urllib.parse.urlencode(place[ORDER[0]]))[0] == 404 and foreign.get(f'/mail/index/message/id/{ORDER[0]}?' + urllib.parse.urlencode(place[ORDER[0]]))[0] == 404,
      'Another user and another tenant do not open the message, with or without a place')
php("""$db->query('UPDATE mailmessage SET workstate = \\'open\\', workuserid = NULL WHERE id IN (%d, %d)'); echo 'null';""" % (T1, T2))
reader_first = [(row, href) for row, href in links(reader.get(f'/mail/index?mailbox={team}')[1]) if 'first=1' in href]
body = reader.get(relative(reader_first[0][1]))[1] if reader_first else ''
check([row for row, _ in reader_first] == [T1, T2] and next_link(body) and int(next_link(body).group(1)) == T2 and 'action="/mail/index/work"' not in body,
      'A reader moves on within the team\'s first matters and decides nothing of the team')
php(f"""$db->query('SET SESSION foreign_key_checks = 0');
[$drafts, $sends] = [implode(',', $db->fetchCol('SELECT id FROM maildraft WHERE userid = 3961') ?: [0]), implode(',', $db->fetchCol('SELECT id FROM mailsend WHERE userid = 3961') ?: [0])];
foreach ($db->fetchCol("SELECT DISTINCT table_name FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'draftid' AND table_name LIKE 'mail%'") as $table) $db->query("DELETE FROM `$table` WHERE draftid IN ($drafts)");
foreach ($db->fetchCol("SELECT DISTINCT table_name FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'mailsendid' AND table_name LIKE 'mail%'") as $table) $db->query("DELETE FROM `$table` WHERE mailsendid IN ($sends)");
foreach ($db->fetchCol("SELECT DISTINCT table_name FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'mailboxid' AND table_name LIKE 'mail%'") as $table) $db->query("DELETE FROM `$table` WHERE mailboxid IN ({own}, {team}, {other})");
foreach ($db->fetchCol("SELECT DISTINCT table_name FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'userid' AND table_name LIKE 'mail%'") as $table) $db->query("DELETE FROM `$table` WHERE userid IN (3961, 3963, 3964, 3965)");
$db->query('DELETE FROM mailbox WHERE id IN ({own}, {team}, {other})'); $db->query('DELETE FROM permission WHERE userid IN (3961, 3963, 3964, 3965)'); $db->query('DELETE FROM user WHERE id IN (3961, 3963, 3964, 3965)');
if (!{'true' if seed['access'] else 'false'}) $db->query('DELETE FROM mailaiaccess WHERE clientid = 1');
$db->query('SET SESSION foreign_key_checks = 1'); echo 'null';""")
print(f'PASS: {checks} checks of the way on from Zuerst bearbeiten')
