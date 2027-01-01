"""On to the next open message (block 3) over loopback HTTP with the real ACL and CSRF plugins: the links of "Was ist
offen?" carry the place of their row (pos), the message page names the open message after it in the same list, at the
end "Keine weitere offene Nachricht"; after a decision on the message page that moves the message, the next one stays
the one after the place it was opened at; "Erledigt" back in the list offers the way on. Nothing is marked as read but
what is opened, and the message page costs one query more. Refused or ignored: no list context, invalid or forged places,
another view, another tenant, another user's mailbox; readers get the way on within their list only. No model is called,
nothing is sent: hints are synthetic rows."""
from pathlib import Path
import html as markup
import http.cookiejar
import json
import os
import re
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
    result = subprocess.run(['php'], input='<?php require ' + json.dumps(str(root/'tests/mail/bootstrap.php')) + '; $db = Mail_Model_Database::adapter(); ' + code,
                            capture_output=True, text=True, env=dict(os.environ, DEWAWI_MAIL_TEST=str(work)), timeout=60)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)
    return json.loads(result.stdout or 'null')


# 3911 owns the personal mailbox "Büro N" and edits the shared "Team N", which 3913 reads; 3915 owns "Büro O"; 3914 belongs
# to tenant 2. Tenant 1 works in Europe/Berlin (tests/mail/bootstrap.php).
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
// AI hints of tenant 1 are shown (a stand-in key, never used: no check is requested), so the synthetic results rank.
$access = (bool)$db->fetchOne('SELECT 1 FROM mailaiaccess WHERE clientid = 1');
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 50, ?, ?, ?, 4)'
	. ' ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = 50, credential = COALESCE(credential, VALUES(credential)), modified = VALUES(modified)',
	[DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'fake-next-' . bin2hex(random_bytes(12))), $now, $now]);
foreach ([3911 => 1, 3913 => 1, 3914 => 2, 3915 => 1] as $user => $client) $db->insert('user', ['id' => $user, 'name' => 'Person ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$mailbox = static function (string $name, string $address, string $type, ?int $owner, array $members) use ($db, $now): int {
	$db->insert('mailbox', ['clientid' => 1, 'name' => $name, 'address' => $address, 'type' => $type, 'owneruserid' => $owner, 'aimode' => 'manual', 'created' => $now, 'imaphost' => 'mail.test', 'imapport' => 993,
		'imapsecurity' => 'tls', 'imapuser' => $address, 'credentialsource' => 'imap', 'syncenabled' => 1, 'syncstatus' => 'ok', 'lastsuccess' => $now, 'foldersync' => $now]);
	$box = (int)$db->lastInsertId();
	foreach ($members as $user => $canWork) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => $user, 'canwork' => $canWork, 'created' => $now]);
	$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $box, 'name' => 'INBOX', 'role' => 'inbox', 'pathdelimiter' => '/', 'uidvalidity' => 7, 'uidnext' => 900, 'servercount' => 80, 'pendingcount' => 0,
		'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
	// The owner released the hints of a personal mailbox (Mail_Service_Ai::released()).
	if ($owner) $db->insert('mailboxlog', ['clientid' => 1, 'mailboxid' => $box, 'action' => 'ai_manual', 'actor' => $owner, 'created' => $now]);
	return $box;
};
$own = $mailbox('Büro N', 'buero-n@mail.test', 'personal', 3911, [3911 => 0]);
$team = $mailbox('Team N', 'team-n@mail.test', 'shared', null, [3911 => 1, 3913 => 0]);
$other = $mailbox('Büro O', 'buero-o@mail.test', 'personal', 3915, [3915 => 0]);
$ids = [];
$uid = 0;
// Unread messages asking for a reply (synthetic AI rows); a deadline people set puts one under "Überfällig oder heute fällig".
$add = static function (int $box, string $key, string $subject, int $hours, ?string $deadline = null) use ($db, $now, &$ids, &$uid): int {
	$uid++;
	$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => $box, 'sourcekey' => hash('sha256', 'next' . $uid), 'source' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => $uid,
		'messageid' => "<next-$uid@mail.test>", 'subject' => $subject, 'fromname' => 'Kunde ' . $uid, 'fromaddress' => "kunde$uid@kunde.test", 'bodytext' => 'Text zu ' . $subject,
		'receivedutc' => gmdate('Y-m-d H:i:s', time() - $hours * 3600), 'seenatimport' => 0, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/next/' . $uid, 'rawsize' => 1,
		'rawsha256' => hash('sha256', 'next raw' . $uid), 'bulkkind' => '', 'created' => $now]);
	$message = (int)$db->lastInsertId();
	$db->insert('mailai', ['clientid' => 1, 'mailboxid' => $box, 'mailmessageid' => $message, 'rawsha256' => hash('sha256', 'next raw' . $uid), 'origin' => 'manual', 'requestedby' => 3911, 'state' => 'done',
		'category' => 'Anfrage', 'priority' => 'normal', 'reply' => 'ja', 'summary' => 'Zusammenfassung', 'created' => $now, 'requested' => $now, 'finished' => $now, 'checked' => $now]);
	if ($deadline !== null) $db->insert('mailfollow', ['clientid' => 1, 'mailboxid' => $box, 'mailmessageid' => $message, 'userid' => 0, 'deadlineset' => 1, 'deadline' => $deadline, 'changedby' => 3911, 'changed' => $now]);
	return $ids[$key] = $message;
};
$berlin = new DateTimeZone('Europe/Berlin');
$day = static fn(string $at) => (new DateTimeImmutable($at, $berlin))->format('Y-m-d');
// The list: 1 and 2 due (yesterday, today; 2 the newest of all), then 3, 4, 5 to answer, newest first.
$add($own, 'm1', 'Rückfrage Lieferschein', 40, $day('yesterday'));
$add($own, 'm2', 'Termin Wartung', 5, $day('today'));
$add($own, 'm3', 'Frage zum Angebot', 10);
$add($own, 'm4', 'Bitte um Rückruf', 20);
$add($own, 'm5', 'Reklamation Ventil', 30);
$add($team, 't1', 'Anfrage Kühlraum', 12);
$add($team, 't2', 'Anfrage Kältemittel', 24);
$add($other, 'o1', 'Fremde Nachricht', 1);
echo json_encode(['own' => $own, 'team' => $team, 'other' => $other, 'ids' => $ids, 'access' => $access]);
''')
own, team, other, ids = seed['own'], seed['team'], seed['other'], seed['ids']
M1, M2, M3, M4, M5, T1, T2, O1 = (ids[key] for key in ['m1', 'm2', 'm3', 'm4', 'm5', 't1', 't2', 'o1'])
seen = lambda message: php(f"echo json_encode((int)$db->fetchOne('SELECT COALESCE(r.seen, m.seenatimport) FROM mailmessage m LEFT JOIN mailmessageuser r ON r.clientid = m.clientid AND r.mailmessageid = m.id AND r.userid = 3911 WHERE m.id = {message}'));")
matter = lambda message: php(f"echo json_encode($db->fetchRow('SELECT deadlineset, deadline, followup, revision FROM mailfollow WHERE mailmessageid = {message} AND userid = 0') ?: null);")
fingerprint = lambda: php("echo json_encode($db->fetchOne(\"SELECT CONCAT(COUNT(*), ':', COALESCE(SUM(CRC32(CONCAT_WS('|', id, state, generation, origin))), 0)) FROM mailai\") . '/'"
                          " . $db->fetchOne('SELECT COUNT(*) FROM mailaiusage') . '/' . $db->fetchOne('SELECT COUNT(*) FROM maildraft'));")
selects = lambda: php("echo json_encode((int)$db->fetchRow(\"SHOW GLOBAL STATUS LIKE 'Com_select'\")['Value']);")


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
        return self.open(path, urllib.parse.urlencode(dict(fields, _csrf=self.token)).encode(), {'Content-Type': 'application/x-www-form-urlencoded'})


owner, reader, foreign, stranger = Session(3911), Session(3913), Session(3914, tenant=2), Session(3915)
# Addresses from attributes are HTML-escaped; a Location header is not (unescaping it would read "&not…" as "¬…").
local = lambda url: urllib.parse.urlparse(markup.unescape(url) if '&amp;' in url else url)
relative = lambda url: (lambda part: part.path + ('?' + part.query if part.query else ''))(local(url))
query = lambda url: urllib.parse.parse_qs(local(url).query)
location = lambda answer: answer[2].get('Location') or ''
pager = lambda body: (re.search(r'<nav class="dw-mail-pager" aria-label="[^"]+">(.*?)</nav>', body, re.S) or [None, ''])[1]
next_link = lambda body: re.search(r'<a class="dw-mail-pager__next" rel="next" data-mail-next="(\d+)" href="([^"]+)" title="([^"]*)"><span class="dw-mail-pager__label">([^<]+)</span> <span class="dw-mail-pager__subject">([^<]+)</span>', pager(body))
notice_link = lambda body: re.search(r'<a class="dw-mail-notice-next" data-mail-next="(\d+)" href="([^"]+)">([^<]+) <span aria-hidden="true">›</span></a>', body)
ended = lambda body: 'data-mail-next-end>Keine weitere offene Nachricht</span>' in pager(body)
neither = lambda body: 'dw-mail-pager__next' not in body and 'data-mail-next-end' not in body and 'dw-mail-notice-next' not in body
before = fingerprint()


def links(body):
    """The links of the rows of a list to their messages, in the order of the list."""
    return [(int(row), markup.unescape(href)) for row, href in re.findall(r'<tr[^>]* data-mail-row="(\d+)">.*?<a[^>]* href="([^"]*/mail/index/message/id/\1\?[^"#]*)"', body, re.S)]


# --- The rows of the open view carry their place ------------------------------------------------------------------------
listing = owner.get(f'/mail/index?view=open&mailbox={own}')[1]
listed = links(listing)
check([row for row, _ in listed] == [M1, M2, M3, M4, M5] and all(query(href).get('pos') and query(href).get('view') == ['open'] for _, href in listed),
      f'The open view lists 1…5 and each link carries pos: {listed}')
check(all(re.fullmatch(r'\d+\.\d+\.\d+\.\d+\.(?:\d{8}|-)\.\d+\.\d{14}\.\d+', query(href)['pos'][0]) for _, href in listed), 'A place is the key of the row in the order of the list')
start = owner.get(f'/mail/index?mailbox={own}')[1]
# Block 6: the rows of "Zuerst bearbeiten" carry the place among the first matters (tests/mail/first_http.py); no other row one.
start_links = links(start)
check(start_links and all(query(href).get('first') == ['1'] and query(href).get('view') == ['open'] and query(href).get('pos') if f'id="mail-row-{row}"' in start else 'pos' not in query(href) for row, href in start_links)
      and all('first' in query(href) for _, href in start_links if 'pos' in query(href)), 'The start view: the first matters carry view=open, first=1 and pos, no row pos without first=1')
check(all('pos' not in query(href) for _, href in links(owner.get(f'/mail/index?mailbox={own}&view=tidy')[1])), 'Nor does another view')

# --- Work through five open messages: one click each, nothing else read -----------------------------------------------------
path, body, chain = relative(listed[0][1]), None, []
for step in range(6):
    status, body, _ = owner.get(path)
    check(status == 200, f'Message page {path}: {status}')
    chain.append(int(re.search(r'/mail/index/message/id/(\d+)', path).group(1)))
    # The page reads only its own message, by the read form its script submits (data-mail-autoread).
    check([re.search(r'name="id" value="(\d+)"', form).group(1) for form in re.findall(r'<form class="dw-mail-read"[^>]*data-mail-autoread>(.*?)</form>', body, re.S)] == [str(chain[-1])],
          f'Only {chain[-1]} is to be read on its page')
    found = next_link(body)
    if not found:
        break
    check(seen(int(found.group(1))) == 0, f'The next message {found.group(1)} stays unread until it is opened')
    path = relative(found.group(2))
check(chain == [M1, M2, M3, M4, M5] and ended(body) and not next_link(body), f'Nächste offene leads 1→2→3→4→5, then Keine weitere offene Nachricht: {chain}')
check(all(seen(message) == 0 for message in chain), 'Opening and moving on store nothing: the read state stays as it was')
answer = owner.post('/mail/index/read', {'id': M1, **dict(urllib.parse.parse_qsl(local(listed[0][1]).query))})
check(answer[0] == 302 and seen(M1) == 1 and seen(M2) == 0 and query(location(answer)).get('pos') == query(listed[0][1])['pos'], 'Reading 1 marks 1 alone and keeps its place')
first = owner.get(relative(listed[0][1]))[1]
link = next_link(first)
check(link and link.group(4) == 'Nächste offene:' and link.group(5) == 'Termin Wartung' and link.group(3) == 'Termin Wartung' and int(link.group(1)) == M2
      and query(link.group(2)).get('pos') == query(listed[1][1])['pos'] and query(link.group(2)).get('mailbox') == [str(own)], 'The link names the subject and carries the place of the next row')
back = re.search(r'<a class="dw-mail-pager__back" href="([^"]+)">Zurück zur Liste</a>', pager(first))
check(back and 'pos' not in query(back.group(1)) and query(back.group(1)).get('view') == ['open'] and query(back.group(1)).get('mailbox') == [str(own)]
      and urllib.parse.urlsplit(back.group(1)).fragment == f'mail-row-{M1}' and f'id="mail-row-{M1}"' in listing,
      'The way back leads to the same list, without the place, to the row of the message')
english = Session(3911, locale='en_US').get(relative(listed[0][1]))[1]
check('<span class="dw-mail-pager__label">Next open:</span>' in english and 'aria-label="On through the list"' in english
      and 'No further open message' in Session(3911, locale='en_US').get(relative(listed[4][1]))[1], 'English texts')

# --- The message page: the lookup and the two reads the rank of the open view makes once per request ----------------------
direct = f'/mail/index/message/id/{M3}'
plain = f'{direct}?' + urllib.parse.urlencode({'mailbox': own, 'view': 'open'})
owner.get(relative(listed[2][1]))
counts = []
for url in [plain, relative(listed[2][1]), plain, relative(listed[2][1])]:
    mark = selects()
    owner.get(url)
    counts.append(selects() - mark)
# The contact permission and the series of notifications (Mail_Model_Inbox::representatives()), read once, and the lookup.
check(0 < counts[1] - counts[0] <= 3 and counts[3] - counts[2] == counts[1] - counts[0], f'The next one costs at most three queries on the message page: {counts}')

# --- A decision on the message page: the next one stays the one after the place ----------------------------------------
place = lambda message: dict(urllib.parse.parse_qsl(local(dict(listed)[message]).query))
# Dropping the deadline of 2 makes it the newest message to answer: first after its old place, and left out as the current one.
answer = owner.post('/mail/index/follow', {'id': M2, 'op': 'deadline', 'value': 'none', 'scope': 'team', 'revision': 0, **place(M2)})
check(answer[0] == 302 and query(location(answer)).get('pos') == [place(M2)['pos']] and query(location(answer)).get('notice') == ['follow_deadline'], f'The decision returns to the message with its place: {location(answer)}')
body = owner.get(relative(location(answer)))[1]
check([row for row, _ in links(owner.get(f'/mail/index?view=open&mailbox={own}')[1])] == [M1, M2, M3, M4, M5] and matter(M2)['deadline'] is None,
      'Without its deadline 2 sorts as the newest message to answer, right after its old place')
check(next_link(body) and int(next_link(body).group(1)) == M3 and notice_link(body) and int(notice_link(body).group(1)) == M3 and notice_link(body).group(3) == 'Weiter zur nächsten'
      and re.search(r'role="status"><span>Frist gespeichert\.</span> <a class="dw-mail-notice-next"', body), 'After the decision: Nächste offene and Weiter zur nächsten lead to 3, not back to 2')
# Dropping the deadline of 1 makes it the oldest message to answer, at the end of the list; the one after its place is still 2.
answer = owner.post('/mail/index/follow', {'id': M1, 'op': 'deadline', 'value': 'none', 'scope': 'team', 'revision': 0, **place(M1)})
body = owner.get(relative(location(answer)))[1]
order = [row for row, _ in links(owner.get(f'/mail/index?view=open&mailbox={own}')[1])]
check(order == [M2, M3, M4, M5, M1] and next_link(body) and int(next_link(body).group(1)) == M2 and int(notice_link(body).group(1)) == M2, f'1 moved to the end {order}, the next one after its place is still 2')
check(owner.get(f'/mail/index/message/id/{M4}?' + urllib.parse.urlencode(place(M4)))[1].count('dw-mail-notice-next') == 0, 'Without a notice of a decision there is no Weiter zur nächsten')

# A reader moves on within the team's list and decides nothing of the team there (a private reminder stays theirs).
team_links = links(reader.get(f'/mail/index?view=open&mailbox={team}')[1])
body = reader.get(relative(team_links[0][1]))[1]
check([row for row, _ in team_links] == [T1, T2] and next_link(body) and int(next_link(body).group(1)) == T2 and 'action="/mail/index/work"' not in body and 'name="scope" value="team"' not in body,
      'A reader moves on within the team list and decides nothing of the team there')

# --- Erledigt of a team request on its page, back in the list: the notice offers the way on ------------------------------
team_rows = links(owner.get(f'/mail/index?view=open&mailbox={team}')[1])
team_place = lambda message: dict(urllib.parse.parse_qsl(local(dict(team_rows)[message]).query))
revision = lambda message: php(f"echo json_encode((int)$db->fetchOne('SELECT workrevision FROM mailmessage WHERE id = {message}'));")
page = owner.get(relative(dict(team_rows)[T1]))[1]
check([row for row, _ in team_rows] == [T1, T2] and re.search(r'name="op" value="done"', page), 'The team request offers Erledigt on its page')
check(page.count('Übernehmen</button>') == 1 and 'Speichern</button>' in page, 'One "Übernehmen" on the page: taking up the request; the matter\'s choice is saved with "Speichern"')
answer = owner.post('/mail/index/work', {'id': T1, 'op': 'done', 'revision': revision(T1), **team_place(T1)})
check(answer[0] == 302 and query(location(answer)).get('notice') == ['work_done'] and query(location(answer)).get('pos') == [team_place(T1)['pos']], f'Erledigt returns to the list: {location(answer)}')
body = owner.get(relative(location(answer)))[1]
found = notice_link(body)
check(found and int(found.group(1)) == T2 and query(found.group(2)).get('pos') == [team_place(T2)['pos']] and re.search(r'data-mail-notice="work_done"><span>Die Anfrage ist erledigt\.</span>', body),
      'Erledigt: Weiter zur nächsten leads to the next request')
answer = owner.post('/mail/index/work', {'id': T2, 'op': 'done', 'revision': revision(T2), **team_place(T2)})
body = owner.get(relative(location(answer)))[1]
check('data-mail-notice="work_done">Die Anfrage ist erledigt.' in body and neither(body), 'At the end of the list the notice offers nothing')
# A row's own Erledigt (personal mailbox, block 2) carries no place: its notice stays as it was.
answer = owner.post('/mail/index/mark', {'id': M4, 'mark': 'done', 'view': 'open', 'mailbox': own})
check(answer[0] == 302 and neither(owner.get(relative(location(answer)))[1]), 'Erledigt in the row: no way on in the notice')

# --- Refused or ignored ------------------------------------------------------------------------------------------------------
check(neither(owner.get(direct)[1]) and '<nav class="dw-mail-pager"' in owner.get(direct)[1], 'No list context: only the way back')
for value in ['abc', '1.2', '1.0.0.0.-.0.20260101000000.5.9', '1.0.0.0.2026-01-01.0.20260101000000.5', "1.0.0.0.-.0.20260101000000.5'--", '<b>', '-.-.-.-.-.-.-.-', '1.0.0.-.20260101000000.5']:
    status, body, _ = owner.get(f'{direct}?' + urllib.parse.urlencode({'mailbox': own, 'view': 'open', 'pos': value}))
    check(status == 200 and neither(body) and '&lt;b&gt;' not in body and 'pos=' not in pager(body), f'An invalid place is no place: {value}')
for view in ['', 'tidy']:
    check(neither(owner.get(f'{direct}?' + urllib.parse.urlencode({'mailbox': own, 'view': view, 'pos': place(M3)['pos']}))[1]), f'Only an open view has a next one ({view!r})')
# A forged place before every row leads to the first open message of the user's own list; a foreign mailbox in the context is dropped.
forged = '0.0.0.0.-.0.99991231235959.9999999999'
body = owner.get(f'{direct}?' + urllib.parse.urlencode({'mailbox': other, 'view': 'open', 'pos': forged}))[1]
check(next_link(body) and int(next_link(body).group(1)) in {M2, M3, T1, T2} and int(next_link(body).group(1)) != O1, 'A forged place and another user\'s mailbox: at most another message of the own lists')
body = owner.get(f'{direct}?' + urllib.parse.urlencode({'all': '1', 'view': 'open', 'pos': forged}))[1]
check(next_link(body) and int(next_link(body).group(1)) != O1, 'All inboxes are the user\'s own')
body = stranger.get(f'/mail/index/message/id/{O1}?' + urllib.parse.urlencode({'mailbox': own, 'view': 'open', 'pos': forged}))[1]
check(ended(body) and not next_link(body), 'Another user with a foreign mailbox in the context: only the own list, where nothing follows')
check(stranger.get(f'/mail/index/message/id/{M3}?' + urllib.parse.urlencode(place(M3)))[0] == 404 and foreign.get(f'/mail/index/message/id/{M3}?' + urllib.parse.urlencode(place(M3)))[0] == 404,
      'Another user and another tenant do not open the message, with or without a place')
check(fingerprint() == before, 'No AI work item, usage or draft changed')
php(f"""$db->query('SET SESSION foreign_key_checks = 0');
foreach ($db->fetchCol("SELECT DISTINCT table_name FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'mailboxid'") as $table) $db->query("DELETE FROM `$table` WHERE mailboxid IN ({own}, {team}, {other})");
$db->query('DELETE FROM mailbox WHERE id IN ({own}, {team}, {other})'); $db->query('DELETE FROM mailmessageuser WHERE userid IN (3911, 3913, 3914, 3915)'); $db->query('DELETE FROM user WHERE id IN (3911, 3913, 3914, 3915)');
if (!{'true' if seed['access'] else 'false'}) $db->query('DELETE FROM mailaiaccess WHERE clientid = 1');
$db->query('SET SESSION foreign_key_checks = 1'); echo 'null';""")
print(f'PASS: {checks} checks of the way on to the next open message')
