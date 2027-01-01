"""On through the open view without a decision (block 7) over loopback HTTP with the real ACL and CSRF plugins: a message
of Was ist offen? counts as decided when a person took or reopened its request (also a colleague), confirmed a day or chose
no deadline, set a follow-up (the matter's or the user's own) or a need; an emptied matter, an AI day alone, a mark, an
assignment or reading decide nothing, and another user's private reminder never counts. The open view names the first one
without a decision above its rows ("Nächste ohne Entscheidung"), and the end of the first matters (block 6) names it beside
"Was ist offen?", on the message page and after sending. From it, undecided=1 with the place of the row leads on through
such messages only, in the order of the open view, to "Keine offene Nachricht ohne Entscheidung mehr". A decision on the
page (block 4), a reply sent from it (block 5) and Erledigt keep the way. The list itself is unchanged. Costs are bounded:
the message page at most three queries more, the end of the first matters one, the open view one only when none of its
rows is without a decision. Refused or ignored: undecided=1 without an open view or a valid place, together with first=1,
forged places, another tenant, another user's mailbox; a reader moves on within their list only. No model is called; the
replies go to the synthetic SMTP server of the fixture, nothing is relayed."""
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


# 3981 owns the personal mailboxes "Büro U" and "Büro M" and works and sends in the shared "Team U", where 3982 works too and
# 3983 reads; 3985 owns "Büro V"; 3984 belongs to tenant 2. Tenant 1 works in Europe/Berlin (tests/mail/bootstrap.php).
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
	[DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'fake-undecided-' . bin2hex(random_bytes(12))), $now, $now]);
foreach ([3981 => 1, 3982 => 1, 3983 => 1, 3984 => 2, 3985 => 1] as $user => $client) {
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
$own = $mailbox('Büro U', 'buero-u@firma.test', 'personal', 3981, [3981 => 0]);
$team = $mailbox('Team U', 'team-u@firma.test', 'shared', null, [3981 => 1, 3982 => 1, 3983 => 0]);
$many = $mailbox('Büro M', 'buero-m@firma.test', 'personal', 3981, [3981 => 0]);
$other = $mailbox('Büro V', 'buero-v@firma.test', 'personal', 3985, [3985 => 0]);
$ids = [];
$uid = 0;
// Unread messages with synthetic AI rows: $ai sets priority and reply, $follow the team matter people decided, $message the
// columns of the message (mark, work state).
$add = static function (int $box, string $key, string $subject, int $hours, array $ai = [], ?array $follow = null, array $message = []) use ($db, $now, &$ids, &$uid): int {
	$uid++;
	$db->insert('mailmessage', $message + ['clientid' => 1, 'mailboxid' => $box, 'sourcekey' => hash('sha256', 'undecided' . $uid), 'source' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => $uid,
		'messageid' => "undecided-$uid@kunde-u.test", 'subject' => $subject, 'fromname' => 'Kunde ' . $uid, 'fromaddress' => "kunde$uid@kunde-u.test",
		'recipients' => json_encode([['name' => '', 'address' => 'buero-u@firma.test']]), 'bodytext' => "Guten Tag,\nbitte um Antwort zu $subject.", 'searchtext' => $subject,
		'receivedutc' => gmdate('Y-m-d H:i:s', time() - $hours * 3600), 'seenatimport' => 0, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/undecided/' . $uid, 'rawsize' => 1,
		'rawsha256' => hash('sha256', 'undecided raw' . $uid), 'bulkkind' => '', 'created' => $now]);
	$id = (int)$db->lastInsertId();
	$db->insert('mailai', $ai + ['clientid' => 1, 'mailboxid' => $box, 'mailmessageid' => $id, 'rawsha256' => hash('sha256', 'undecided raw' . $uid), 'origin' => 'manual', 'requestedby' => 3981, 'state' => 'done',
		'category' => 'Angebotsanfrage', 'priority' => 'normal', 'reply' => 'ja', 'summary' => 'Zusammenfassung', 'created' => $now, 'requested' => $now, 'finished' => $now, 'checked' => $now]);
	if ($follow !== null) $db->insert('mailfollow', $follow + ['clientid' => 1, 'mailboxid' => $box, 'mailmessageid' => $id, 'userid' => 0, 'changedby' => 3981, 'changed' => $now]);
	return $ids[$key] = $id;
};
$berlin = new DateTimeZone('Europe/Berlin');
$day = static fn(string $at) => (new DateTimeImmutable($at, $berlin))->format('Y-m-d');
// Büro U: without a decision (n: plain, e: matter emptied again, x: another user's private reminder, i: marked important,
// l: assigned, a: an AI day alone, r: read, u: urgent) and decided (c: no deadline, p: own private reminder, w: need set,
// d: day confirmed).
$add($own, 'n1', 'Frage Lieferzeit', 2);
$add($own, 'c1', 'Angebot ohne Frist', 3, [], ['deadlineset' => 1, 'deadline' => null]);
$add($own, 'e1', 'Vorgang geleert', 4, [], ['deadlineset' => 0]);
$add($own, 'p1', 'Eigene Wiedervorlage', 5);
$add($own, 'x1', 'Fremde Wiedervorlage', 6);
$add($own, 'i1', 'Wichtige Unterlage', 7, ['reply' => 'nein'], null, ['mark' => 'important']);
$add($own, 'l1', 'Zugeordnete Anfrage', 8);
$add($own, 'a1', 'Abholung Palette', 9, ['reply' => 'nein', 'replykind' => 'handlung', 'category' => 'Service', 'deadline' => 'am Montag', 'duedate' => $day('+3 days'), 'nextstep' => 'Palette bereitstellen']);
$add($own, 'r1', 'Gelesene Frage', 10);
$add($own, 'w1', 'Antwort nötig gesetzt', 11, [], ['need' => 'reply']);
$add($own, 'd1', 'Frist bestätigt', 12, [], ['deadlineset' => 1, 'deadline' => $day('+2 days')]);
$add($own, 'u1', 'Störung Kühlzelle', 13, ['priority' => 'dringend', 'reply' => 'nein']);
$db->insert('mailfollow', ['clientid' => 1, 'mailboxid' => $own, 'mailmessageid' => $ids['p1'], 'userid' => 3981, 'followup' => $day('+4 days'), 'changedby' => 3981, 'changed' => $now]);
$db->insert('mailfollow', ['clientid' => 1, 'mailboxid' => $own, 'mailmessageid' => $ids['x1'], 'userid' => 3982, 'followup' => $day('+4 days'), 'changedby' => 3982, 'changed' => $now]);
$db->insert('mailmessagelink', ['clientid' => 1, 'mailmessageid' => $ids['l1'], 'targettype' => 'contact', 'targetclientid' => 1, 'targetid' => 1, 'created' => $now, 'createdby' => 3981]);
$db->insert('mailmessageuser', ['clientid' => 1, 'mailmessageid' => $ids['r1'], 'userid' => 3981, 'seen' => 1, 'modified' => $now]);
// Team U: taken by the colleague and reopened by a person (decided), two new requests nobody took (without a decision).
$add($team, 't1', 'Anfrage übernommen', 2, [], null, ['workstate' => 'progress', 'workuserid' => 3982, 'workby' => 3982]);
$add($team, 't2', 'Anfrage Kühlraum', 3, [], null, ['workstate' => 'open']);
$add($team, 't3', 'Anfrage wieder geöffnet', 4, [], null, ['workstate' => 'open', 'workby' => 3982]);
$add($team, 't4', 'Anfrage Kältemittel', 5, [], null, ['workstate' => 'open']);
$add($other, 'o1', 'Fremde Nachricht', 1);
// Büro M: more than a page of decided messages, the newest of them without a decision until the cost check decides it, and
// one without a decision on the second page.
$add($many, 'm0', 'Neueste Anfrage', 1);
for ($n = 1; $n <= 51; $n++) $add($many, 'm' . $n, 'Anfrage ' . $n, 1 + $n, [], ['need' => 'reply']);
$add($many, 'mz', 'Älteste Anfrage', 60);
mailActor(3981, 1);
$inbox = new Mail_Model_Inbox();
$open = static fn(int $box): array => array_map(static fn(array $row) => ['id' => (int)$row['id'], 'rank' => (int)$row['openrank']], $inbox->messages($box, 1, ['view' => 'open'] + Mail_Model_Inbox::filter([]), $berlin)['rows']);
echo json_encode(['own' => $own, 'team' => $team, 'many' => $many, 'other' => $other, 'ids' => $ids, 'access' => $access, 'open' => $open($own), 'teamopen' => $open($team)]);
'''.replace('SMTP_PORT', str(smtp['port'])).replace('SMTP_USER', json.dumps(account['user'])).replace('SMTP_PASSWORD', "base64_decode('" + base64.b64encode(account['password'].encode()).decode() + "')"))
own, team, many, other, ids = seed['own'], seed['team'], seed['many'], seed['other'], seed['ids']
key = {value: name for name, value in ids.items()}
OPEN = [row['id'] for row in seed['open']]
TEAMOPEN = [row['id'] for row in seed['teamopen']]
RANKS = {row['id']: row['rank'] for row in seed['open'] + seed['teamopen']}
# The messages without a decision in the order of Was ist offen?, as the rule of block 7 names them, not as the code finds them.
UNDECIDED = [m for m in OPEN if key[m] in {'n1', 'e1', 'x1', 'i1', 'l1', 'a1', 'r1', 'u1'}]
TEAMUNDECIDED = [m for m in TEAMOPEN if key[m] in {'t2', 't4'}]
check(sorted(OPEN) == sorted(ids[k] for k in ['n1', 'c1', 'e1', 'p1', 'x1', 'i1', 'l1', 'a1', 'r1', 'w1', 'd1', 'u1']) and sorted(TEAMOPEN) == sorted(ids[k] for k in ['t1', 't2', 't3', 't4']),
      f'The fixture: every message, decided or not, is in Was ist offen?: {[key[m] for m in OPEN]} {[key[m] for m in TEAMOPEN]}')
check(len(UNDECIDED) == 8 and UNDECIDED != sorted(UNDECIDED) and len(TEAMUNDECIDED) == 2, f'Without a decision: {[key[m] for m in UNDECIDED]}')
seen = lambda message: php(f"echo json_encode((int)$db->fetchOne('SELECT COALESCE(r.seen, m.seenatimport) FROM mailmessage m LEFT JOIN mailmessageuser r ON r.clientid = m.clientid AND r.mailmessageid = m.id AND r.userid = 3981 WHERE m.id = {message}'));")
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


owner, reader, foreign, stranger = Session(3981), Session(3983), Session(3984, tenant=2), Session(3985)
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
# The first one without a decision: above the open view, at the end of the first matters (message page), after sending.
entry = lambda body: re.search(r'<p class="dw-mail-triage__undecided"><a data-mail-next-undecided="(\d+)" href="([^"]+)" title="([^"]*)"><span>([^<]+)</span>', body)
end_link = lambda body: re.search(r'<a class="dw-mail-pager__next" data-mail-next-undecided="(\d+)" href="([^"]+)" title="([^"]*)"><span class="dw-mail-pager__label">([^<]+)</span>', pager(body))
back_link = lambda body: (lambda found: found.group(1) if found else None)(re.search(r'<a class="dw-mail-pager__back" href="([^"]+)">', pager(body)))
ended = lambda body: 'data-mail-next-end>Keine offene Nachricht ohne Entscheidung mehr</span>' in pager(body)
neither = lambda body: 'dw-mail-pager__next' not in body and 'data-mail-next-end' not in body and 'dw-mail-notice-next' not in body and 'name="undecided"' not in body
answers = lambda body: [markup.unescape(href) for href in re.findall(r'<a class="dw-btn[^"]*" href="([^"]*/mail/compose/edit\?kind=reply[^"]*)"', body)]
LABEL = 'Nächste ohne Entscheidung:'


def links(body):
    """The links of the rows of a list to their messages, in the order of the list."""
    return [(int(row), markup.unescape(href)) for row, href in re.findall(r'<tr[^>]* data-mail-row="(\d+)">.*?<a[^>]* href="([^"]*/mail/index/message/id/\1\?[^"#]*)"', body, re.S)]


def carries(url, mailbox):
    """The address carries the way without a decision through the open view of the mailbox: view=open, undecided=1, a place."""
    values = query(url)
    return values.get('view') == ['open'] and values.get('undecided') == ['1'] and 'first' not in values and values.get('mailbox') == [str(mailbox)] \
        and bool(re.fullmatch(r'\d+\.\d+\.\d+\.\d+\.(?:\d{8}|-)\.\d+\.\d{14}\.\d+', (values.get('pos') or [''])[0]))


def walk(path, mailbox, steps=12):
    """Nächste ohne Entscheidung from the page at path to the end: the messages on the way and the last page."""
    chain, body = [], None
    for step in range(steps):
        status, body, _ = owner.get(path)
        check(status == 200, f'Message page {path}: {status}')
        chain.append(int(re.search(r'/mail/index/message/id/(\d+)', path).group(1)))
        back = back_link(body)
        check(back and listed(back) and flat(back) == {'mailbox': str(mailbox), 'view': 'open'} and local(markup.unescape(back)).fragment == f'mail-row-{chain[-1]}',
              f'The way back leads to Was ist offen?, to the row: {back}')
        found = next_link(body)
        if not found:
            break
        check(carries(found.group(2), mailbox) and found.group(4) == LABEL and (seen(int(found.group(1))) == 0 or key[int(found.group(1))] == 'r1'),
              f'The next one carries the way without a decision: {found.group(2)} {found.group(4)}')
        path = relative(found.group(2))
    return chain, body, path


# --- Was ist offen? names the first one without a decision; the list is unchanged ------------------------------------------------
listing = owner.get(f'/mail/index?mailbox={own}&view=open')[1]
rows = links(listing)
place = {row: flat(href) for row, href in rows}
found = entry(listing)
check([row for row, _ in rows] == OPEN and found and int(found.group(1)) == UNDECIDED[0] and found.group(4) == LABEL and carries(found.group(2), own)
      and flat(found.group(2))['pos'] == place[UNDECIDED[0]]['pos'], f'Above Was ist offen?: the first one without a decision, with the place of its row: {found and found.groups()}')
check(all('undecided' not in query(href) for _, href in rows), 'The rows keep their own place, without undecided=1')
check(links(owner.get(f'/mail/index?mailbox={own}&view=open&undecided=1&pos=' + urllib.parse.quote(place[OPEN[0]]['pos']))[1]) == rows, 'undecided=1 changes nothing of the list')

# --- Through all of them, in the order of Was ist offen?, then the end -------------------------------------------------------------
chain, body, last = walk(relative(found.group(2)), own)
check(chain == UNDECIDED, f'Nächste ohne Entscheidung: every message without a decision and no decided one, in order: {[key[m] for m in chain]} (expected {[key[m] for m in UNDECIDED]})')
check(ended(body) and open_link(body) and listed(open_link(body).group(1)) and flat(open_link(body).group(1)) == {'mailbox': str(own), 'view': 'open'} and open_link(body).group(2) == 'Was ist offen?',
      'At the end: Keine offene Nachricht ohne Entscheidung mehr and the way to Was ist offen?')
english = Session(3981, locale='en_US')
check('No open message without a decision left' in english.get(last)[1] and 'Next without a decision:' in english.get(relative(found.group(2)))[1]
      and 'Next without a decision:' in english.get(f'/mail/index?mailbox={own}&view=open')[1], 'English texts')
team_listing = owner.get(f'/mail/index?mailbox={team}&view=open')[1]
team_entry = entry(team_listing)
check(team_entry and int(team_entry.group(1)) == TEAMUNDECIDED[0] and carries(team_entry.group(2), team), f'Team U: its first request nobody took: {team_entry and team_entry.groups()}')
team_chain, body, _ = walk(relative(team_entry.group(2)), team)
check(team_chain == TEAMUNDECIDED and ended(body), f'Team U: taken by the colleague and reopened are decided, the new requests not: {[key[m] for m in team_chain]}')

# --- The end of the first matters (block 6) names it, leaving out the message open there -------------------------------------------
start = owner.get(f'/mail/index?mailbox={own}')[1]
first = [(row, href) for row, href in links(start) if 'first=1' in href]
path, firsts = relative(first[0][1]), []
for step in range(14):
    body = owner.get(path)[1]
    firsts.append(int(re.search(r'/mail/index/message/id/(\d+)', path).group(1)))
    if not next_link(body):
        break
    path = relative(next_link(body).group(2))
expected = [m for m in UNDECIDED if m != firsts[-1]][0]
found = end_link(body)
check('Keine weitere dringende Nachricht' in body and open_link(body) and found and int(found.group(1)) == expected and found.group(4) == LABEL and carries(found.group(2), own)
      and flat(found.group(2))['pos'] == place[expected]['pos'], f'At the end of the first matters: Was ist offen? and the first one without a decision there: {found and found.groups()} {key[firsts[-1]]}')
check(next_link(owner.get(relative(found.group(2)))[1]).group(4) == LABEL, 'From there on the way without a decision')
last_first = path
body = owner.get(relative(first[0][1]))[1]
check(not end_link(body) and next_link(body) and next_link(body).group(4) == 'Nächste offene:', 'Before the end of the first matters nothing more')

# --- Costs: the message page at most three more, the end of the first matters one, the open view one only past its rows ---------
direct = f'/mail/index/message/id/{UNDECIDED[2]}'
plain = f'{direct}?' + urllib.parse.urlencode({'mailbox': own})
placed = f'{direct}?' + urllib.parse.urlencode({**place[UNDECIDED[2]], 'undecided': '1'})
owner.get(placed)
counts = []
for url in [plain, placed, plain, placed]:
    mark = selects()
    owner.get(url)
    counts.append(selects() - mark)
check(0 < counts[1] - counts[0] <= 3 and counts[3] - counts[2] == counts[1] - counts[0], f'The next one without a decision costs at most three queries: {counts}')
print(f'Message page on the way without a decision: {counts[1] - counts[0]} queries more')
ending = relative(last_first)
middle = f'/mail/index/message/id/{firsts[-1]}?' + urllib.parse.urlencode({**flat(first[0][1])})
counts = []
for url in [middle, ending, middle, ending]:
    mark = selects()
    owner.get(url)
    counts.append(selects() - mark)
check(counts[1] - counts[0] == 1 and counts[3] - counts[2] == 1, f'The end of the first matters costs one query more: {counts}')
owner.get(f'/mail/index?mailbox={many}&view=open')
counts = []
for decided in [False, True]:
    if decided:
        php(f"$db->insert('mailfollow', ['clientid' => 1, 'mailboxid' => {many}, 'mailmessageid' => {ids['m0']}, 'userid' => 0, 'need' => 'reply', 'changedby' => 3981, 'changed' => gmdate('Y-m-d H:i:s')]); echo 'null';")
    for repeat in range(2):
        mark = selects()
        body = owner.get(f'/mail/index?mailbox={many}&view=open')[1]
        counts.append(selects() - mark)
    found = entry(body)
    check(found and int(found.group(1)) == ids['mz' if decided else 'm0'] and carries(found.group(2), many), f'Büro M: the first one without a decision, on page {2 if decided else 1}: {found and found.groups()}')
check(counts[0] == counts[1] and counts[2] == counts[3] == counts[0] + 1, f'From the rows of the page without a query, one query only when none of them is: {counts}')
print(f'Open view: {counts[2] - counts[0]} query more when no row of its page is without a decision')

# --- Block 4: a decision at the top of the page keeps the way, and the message counts as decided at once -------------------------
page = owner.get(f'/mail/index/message/id/{UNDECIDED[0]}?' + urllib.parse.urlencode({**place[UNDECIDED[0]], 'undecided': '1'}))[1]
form = re.search(r'<form class="dw-mail-inline[^"]*" method="post" action="/mail/index/follow">((?:(?!</form>).)*?data-mail-decision="followup:tomorrow".*?)</form>', page, re.S)
fields = dict(re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', markup.unescape(form.group(1)))) if form else {}
check(form and fields.get('return') == 'message' and fields.get('undecided') == '1' and fields.get('pos') == place[UNDECIDED[0]]['pos'], f'The decision carries the way: {fields}')
answer = owner.post('/mail/index/follow', {k: v for k, v in fields.items() if k != '_csrf'})
check(answer[0] == 302 and local(location(answer)).path == f'/mail/index/message/id/{UNDECIDED[0]}' and carries(location(answer), own), f'Back to the message with the way: {location(answer)}')
body = owner.get(relative(location(answer)))[1]
check(next_link(body) and int(next_link(body).group(1)) == UNDECIDED[1] and next_link(body).group(4) == LABEL and 'id="mail-decided"' in body, 'After the decision the next one without a decision follows its place')
found = entry(owner.get(f'/mail/index?mailbox={own}&view=open')[1])
check(found and int(found.group(1)) == UNDECIDED[1], 'Decided now, it is no longer named above Was ist offen?')
undo = re.search(r'<form[^>]*action="/mail/index/follow"[^>]*>((?:(?!</form>).)*?name="op" value="undo".*?)</form>', body, re.S)
answer = owner.post('/mail/index/follow', {k: v for k, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', markup.unescape(undo.group(1))) if k != '_csrf'}) if undo else (0, '', {})
check(answer[0] == 302 and carries(location(answer), own) and int(entry(owner.get(f'/mail/index?mailbox={own}&view=open')[1]).group(1)) == UNDECIDED[0], f'Rückgängig keeps the way, and the message is without a decision again: {location(answer)}')

# --- Block 5: after sending, the next one without a decision; at the end of the first matters the first one ---------------------
control({'op': 'configure', 'behaviour': {}})


def sent(message, path, carried):
    """Antworten on the message page at path, Senden in the editor: the page of the attempt and its result."""
    reply = answers(owner.get(path)[1])[0]
    check(carried(reply) and query(reply)['source'] == [str(message)], f'Antworten carries the way: {reply}')
    editor_page = owner.get(relative(reply))[1]
    action = markup.unescape(re.search(r'<form class="dw-mail-compose" method="post" action="([^"]+)"', editor_page).group(1))
    form = re.search(r'<form class="dw-mail-compose"(.*?)</form>', editor_page, re.S).group(1)
    fields = [(n, markup.unescape(v)) for n, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', form)]
    fields += [(n, markup.unescape(v)) for n, v in re.findall(r'<input class="dw-input" id="[^"]+" name="([^"]+)"[^>]*? value="([^"]*)"', form)]
    fields += [('body', 'Danke, wir melden uns.')] + [('targets[]', markup.unescape(v)) for v in re.findall(r'<input type="checkbox" name="targets\[\]" value="([^"]+)" checked>', form)]
    check(carried(action), f'The editor sends with the way: {action}')
    answer = owner.post(relative(action), [(n, v) for n, v in fields if n != '_csrf'])
    check(answer[0] == 302 and re.fullmatch(r'/mail/compose/view/id/\d+', local(location(answer)).path) and carried(location(answer)), f'Sent, to the attempt with the way: {location(answer)}')
    body = owner.get(relative(location(answer)))[1]
    return body, (re.search(r'<div class="dw-alert dw-alert--\w+ dw-mail-send-result" role="status">(.*?)</div>\n</div>', body, re.S) or [None, ''])[1]


firstly = lambda url: query(url).get('first') == ['1'] and query(url).get('view') == ['open']
body, result = sent(firsts[-1], last_first, firstly)
found = re.search(r'<a class="dw-btn dw-btn--primary" data-mail-next-undecided="(\d+)" href="([^"]+)" title="([^"]*)">([^<]+) <span class="dw-mail-next-subject">', result)
check('Vom Mailserver angenommen' in result and 'Keine weitere dringende Nachricht' in result and 'data-mail-next=' not in result and found and int(found.group(1)) == expected
      and found.group(4) == LABEL and carries(found.group(2), own), f'After the last first matter: the first one without a decision: {result[:700]}')
rest = [m for m in UNDECIDED if m != firsts[-1]]
body, result = sent(rest[0], f'/mail/index/message/id/{rest[0]}?' + urllib.parse.urlencode({**place[rest[0]], 'undecided': '1'}), lambda url: carries(url, own))
found = re.search(r'<a class="dw-btn dw-btn--primary" rel="next" data-mail-next="(\d+)" href="([^"]+)" title="([^"]*)">([^<]+) <span class="dw-mail-next-subject">', result)
check('Vom Mailserver angenommen' in result and found and int(found.group(1)) == rest[1] and found.group(4) == LABEL and carries(found.group(2), own), f'After sending: the next one without a decision: {result[:500]}')
back = re.search(r'<a class="dw-btn dw-btn--ghost" href="([^"]+)" data-mail-back-list>', body)
check(back and flat(back.group(1)) == {'mailbox': str(own), 'view': 'open'}, 'Zurück zur Liste leads to Was ist offen?')

# --- Erledigt of a team request on its page keeps the way ------------------------------------------------------------------------
answer = owner.post('/mail/index/work', {'id': TEAMUNDECIDED[0], 'op': 'done', 'revision': revision(TEAMUNDECIDED[0]), **flat(team_entry.group(2))})
target = location(answer)
check(answer[0] == 302 and listed(target) and query(target).get('view') == ['open'] and query(target).get('undecided') == ['1'] and query(target).get('notice') == ['work_done'], f'Erledigt returns to Was ist offen?: {target}')
found = notice_link(owner.get(relative(target))[1])
check(found and int(found.group(1)) == TEAMUNDECIDED[1] and carries(found.group(2), team), 'Weiter zur nächsten leads to the next one without a decision')
answer = owner.post('/mail/index/work', {'id': TEAMUNDECIDED[1], 'op': 'done', 'revision': revision(TEAMUNDECIDED[1]), **flat(found.group(2))})
body = owner.get(relative(location(answer)))[1]
check('dw-mail-notice-next' not in body and not entry(body), 'At the end the notice offers nothing, and no request without a decision is named')

# --- Refused or ignored -----------------------------------------------------------------------------------------------------------
target = UNDECIDED[3]
for values in [{'mailbox': own, 'undecided': '1', 'pos': place[target]['pos']}, {'mailbox': own, 'view': 'tidy', 'undecided': '1', 'pos': place[target]['pos']},
               {'mailbox': own, 'view': 'open', 'undecided': '1'}]:
    body = owner.get(f'/mail/index/message/id/{target}?' + urllib.parse.urlencode(values))[1]
    check(neither(body) and LABEL not in body, f'undecided=1 counts only with an open view and its place: {values}')
for value in ['abc', '1.2', '1.0.0.0.-.0.20260101000000.5.9', "1.0.0.0.-.0.20260101000000.5'--", '<b>']:
    status, body, _ = owner.get(f'/mail/index/message/id/{target}?' + urllib.parse.urlencode({'mailbox': own, 'view': 'open', 'undecided': '1', 'pos': value}))
    check(status == 200 and neither(body) and '&lt;b&gt;' not in body and LABEL not in body, f'An invalid place is no place: {value}')
firstplace = {row: flat(href) for row, href in first}
body = owner.get(f'/mail/index/message/id/{first[0][0]}?' + urllib.parse.urlencode({**firstplace[first[0][0]], 'undecided': '1'}))[1]
check(next_link(body) and next_link(body).group(4) == 'Nächste offene:' and 'undecided' not in query(next_link(body).group(2)) and 'name="undecided"' not in body, 'Together with first=1 only the first matters count')
forged = '0.0.0.0.-.0.99991231235959.9999999999'
body = owner.get(f'/mail/index/message/id/{ids["c1"]}?' + urllib.parse.urlencode({'mailbox': own, 'view': 'open', 'undecided': '1', 'pos': forged}))[1]
now_first = int(entry(owner.get(f'/mail/index?mailbox={own}&view=open')[1]).group(1))
check(next_link(body) and int(next_link(body).group(1)) == now_first and next_link(body).group(4) == LABEL, f'A place before every row leads to the first one without a decision: {next_link(body) and next_link(body).groups()}')
body = owner.get(f'/mail/index/message/id/{target}?' + urllib.parse.urlencode({'mailbox': other, 'view': 'open', 'undecided': '1', 'pos': forged}))[1]
check(next_link(body) and int(next_link(body).group(1)) in UNDECIDED + TEAMUNDECIDED + [ids['mz']] and int(next_link(body).group(1)) != ids['o1'], 'A forged place and another user\'s mailbox: at most one of the own lists')
body = stranger.get(f'/mail/index/message/id/{ids["o1"]}?' + urllib.parse.urlencode({'mailbox': own, 'view': 'open', 'undecided': '1', 'pos': forged}))[1]
check(not next_link(body) and ended(body), 'Another user with a foreign mailbox in the context: only the own list, where nothing follows')
check(stranger.get(f'{direct}?' + urllib.parse.urlencode({**place[UNDECIDED[2]], 'undecided': '1'}))[0] == 404 and foreign.get(f'{direct}?' + urllib.parse.urlencode({**place[UNDECIDED[2]], 'undecided': '1'}))[0] == 404,
      'Another user and another tenant do not open the message, with or without the way')
php("""$db->query('UPDATE mailmessage SET workstate = \\'open\\', workuserid = NULL, workby = NULL WHERE id IN (%d, %d)'); echo 'null';""" % tuple(TEAMUNDECIDED))
found = entry(reader.get(f'/mail/index?mailbox={team}&view=open')[1])
body = reader.get(relative(found.group(2)))[1] if found else ''
check(found and int(found.group(1)) == TEAMUNDECIDED[0] and next_link(body) and int(next_link(body).group(1)) == TEAMUNDECIDED[1] and 'action="/mail/index/work"' not in body,
      'A reader moves on within the team\'s requests without a decision and decides nothing of the team')
php(f"""$db->query('SET SESSION foreign_key_checks = 0');
[$drafts, $sends] = [implode(',', $db->fetchCol('SELECT id FROM maildraft WHERE userid = 3981') ?: [0]), implode(',', $db->fetchCol('SELECT id FROM mailsend WHERE userid = 3981') ?: [0])];
foreach ($db->fetchCol("SELECT DISTINCT table_name FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'draftid' AND table_name LIKE 'mail%'") as $table) $db->query("DELETE FROM `$table` WHERE draftid IN ($drafts)");
foreach ($db->fetchCol("SELECT DISTINCT table_name FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'mailsendid' AND table_name LIKE 'mail%'") as $table) $db->query("DELETE FROM `$table` WHERE mailsendid IN ($sends)");
$messages = implode(',', $db->fetchCol('SELECT id FROM mailmessage WHERE mailboxid IN ({own}, {team}, {many}, {other})') ?: [0]);
foreach ($db->fetchCol("SELECT DISTINCT table_name FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'mailmessageid' AND table_name LIKE 'mail%'") as $table) $db->query("DELETE FROM `$table` WHERE mailmessageid IN ($messages)");
foreach ($db->fetchCol("SELECT DISTINCT table_name FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'mailboxid' AND table_name LIKE 'mail%'") as $table) $db->query("DELETE FROM `$table` WHERE mailboxid IN ({own}, {team}, {many}, {other})");
foreach ($db->fetchCol("SELECT DISTINCT table_name FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'userid' AND table_name LIKE 'mail%'") as $table) $db->query("DELETE FROM `$table` WHERE userid IN (3981, 3982, 3983, 3984, 3985)");
$db->query('DELETE FROM mailbox WHERE id IN ({own}, {team}, {many}, {other})'); $db->query('DELETE FROM permission WHERE userid IN (3981, 3982, 3983, 3984, 3985)'); $db->query('DELETE FROM user WHERE id IN (3981, 3982, 3983, 3984, 3985)');
if (!{'true' if seed['access'] else 'false'}) $db->query('DELETE FROM mailaiaccess WHERE clientid = 1');
$db->query('SET SESSION foreign_key_checks = 1'); echo 'null';""")
print(f'PASS: {checks} checks of the way on without a decision')
