"""Decisions at the top of the message page (block 4) over loopback HTTP with the real ACL and CSRF plugins: the same
decisions, emphasis and labels as the message's row in "Was ist offen?" (index/decisions.phtml), back to the same page with
the notice of where the message is now and "Rückgängig", the way on to the next open message unchanged, Übernehmen once,
the matter below the text with the same names for the same actions; and the refusals: no token, readers (no decisions,
nothing changed), other tenants, an old page, a foreign return target, an undo of another user. No model is called,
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


# 3931 owns the personal mailbox "Büro P" and edits the shared "Team P", where 3932 edits and 3933 reads; 3934 belongs to
# tenant 2. Tenant 1 works in Europe/Berlin (tests/mail/bootstrap.php).
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
$access = (bool)$db->fetchOne('SELECT 1 FROM mailaiaccess WHERE clientid = 1');
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 50, ?, ?, ?, 4)'
	. ' ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = 50, credential = COALESCE(credential, VALUES(credential)), modified = VALUES(modified)',
	[DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'fake-page-decide-' . bin2hex(random_bytes(12))), $now, $now]);
foreach ([3931 => 1, 3932 => 1, 3933 => 1, 3934 => 2] as $user => $client) $db->insert('user', ['id' => $user, 'name' => 'Person ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$mailbox = static function (string $name, string $address, string $type, ?int $owner, array $members) use ($db, $now): int {
	$db->insert('mailbox', ['clientid' => 1, 'name' => $name, 'address' => $address, 'type' => $type, 'owneruserid' => $owner, 'aimode' => 'manual', 'created' => $now, 'imaphost' => 'mail.test', 'imapport' => 993,
		'imapsecurity' => 'tls', 'imapuser' => $address, 'credentialsource' => 'imap', 'syncenabled' => 1, 'syncstatus' => 'ok', 'lastsuccess' => $now, 'foldersync' => $now]);
	$box = (int)$db->lastInsertId();
	foreach ($members as $user => $canWork) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => $user, 'canwork' => $canWork, 'created' => $now]);
	$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $box, 'name' => 'INBOX', 'role' => 'inbox', 'pathdelimiter' => '/', 'uidvalidity' => 7, 'uidnext' => 900, 'servercount' => 80, 'pendingcount' => 0,
		'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
	if ($owner) $db->insert('mailboxlog', ['clientid' => 1, 'mailboxid' => $box, 'action' => 'ai_manual', 'actor' => $owner, 'created' => $now]);
	return $box;
};
$own = $mailbox('Büro P', 'buero-p@mail.test', 'personal', 3931, [3931 => 0]);
$team = $mailbox('Team P', 'team-p@mail.test', 'shared', null, [3931 => 1, 3932 => 1, 3933 => 0]);
$ids = [];
$uid = 0;
$add = static function (int $box, string $key, string $subject, int $hours, array $values = []) use ($db, $now, &$ids, &$uid): int {
	$uid++;
	$db->insert('mailmessage', $values + ['clientid' => 1, 'mailboxid' => $box, 'sourcekey' => hash('sha256', 'page decide' . $uid), 'source' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => $uid,
		'messageid' => "<page-decide-$uid@mail.test>", 'subject' => $subject, 'fromname' => 'Kunde ' . $uid, 'fromaddress' => "kunde$uid@kunde.test", 'bodytext' => 'Text zu ' . $subject,
		'receivedutc' => gmdate('Y-m-d H:i:s', time() - $hours * 3600), 'seenatimport' => 1, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/page-decide/' . $uid, 'rawsize' => 1,
		'rawsha256' => hash('sha256', 'page decide raw' . $uid), 'bulkkind' => '', 'created' => $now]);
	return $ids[$key] = (int)$db->lastInsertId();
};
$ai = static function (int $message, string $category, string $reply = 'nein', string $deadline = '', ?string $due = null) use ($db, $now): void {
	$row = $db->fetchRow('SELECT mailboxid, rawsha256 FROM mailmessage WHERE id = ?', [$message]);
	$db->insert('mailai', ['clientid' => 1, 'mailboxid' => (int)$row['mailboxid'], 'mailmessageid' => $message, 'rawsha256' => $row['rawsha256'], 'origin' => 'manual', 'requestedby' => 3931, 'state' => 'done',
		'category' => $category, 'priority' => 'normal', 'reply' => $reply, 'summary' => 'Zusammenfassung', 'deadline' => $deadline !== '' ? $deadline : null, 'duedate' => $due, 'created' => $now, 'requested' => $now,
		'finished' => $now, 'checked' => $now]);
};
$berlin = new DateTimeZone('Europe/Berlin');
$day = static fn(string $at) => (new DateTimeImmutable($at, $berlin))->format('Y-m-d');
// A pickup whose day passed without news, an AI day after today nobody confirmed, a request of the team nobody took up, and
// further open messages that follow them in the list.
$ai($add($own, 'past', 'Abholung Kühlregal', 50), 'Lieferung', 'nein', 'am ' . $day('yesterday'), $day('yesterday'));
$ai($add($own, 'proposal', 'Lieferung Kompressor', 40), 'Lieferung', 'nein', 'bis ' . $day('+3 days'), $day('+3 days'));
$ai($add($own, 'reply', 'Frage zur Rechnung', 30), 'Buchhaltung', 'ja');
$ai($add($team, 'request', 'Angebot Kühlzelle 2 x 3 m', 20, ['workstate' => 'open']), 'Angebotsanfrage', 'ja');
$ai($add($team, 'request2', 'Angebot Tiefkühlzelle', 10, ['workstate' => 'open']), 'Angebotsanfrage', 'ja');
// Done and no longer open: its page offers the matter below the text only.
$ai($add($own, 'closed', 'Rechnung bezahlt', 5, ['mark' => 'done']), 'Buchhaltung', 'nein');
echo json_encode(['own' => $own, 'team' => $team, 'ids' => $ids, 'access' => $access, 'today' => $day('today'), 'tomorrow' => $day('tomorrow'), 'in3' => $day('+3 days')]);
''')
own, team, ids = seed['own'], seed['team'], seed['ids']
PAST, PROPOSAL, REPLY, REQUEST, REQUEST2, CLOSED = (ids[key] for key in ['past', 'proposal', 'reply', 'request', 'request2', 'closed'])
fingerprint = lambda: php("echo json_encode($db->fetchOne(\"SELECT CONCAT(COUNT(*), ':', COALESCE(SUM(CRC32(CONCAT_WS('|', id, state, generation, origin))), 0)) FROM mailai\") . '/'"
                          " . $db->fetchOne('SELECT COUNT(*) FROM mailaiusage') . '/' . $db->fetchOne('SELECT COUNT(*) FROM maildraft'));")
matter = lambda message: php(f"$row = $db->fetchRow('SELECT need, waitingon, deadlineset, deadline, followup, revision FROM mailfollow WHERE mailmessageid = {message} AND userid = 0');"
                             " echo json_encode($row ? ['deadlineset' => (int)$row['deadlineset'], 'revision' => (int)$row['revision']] + $row : null);")
logs = lambda message: php(f"echo json_encode($db->fetchAll('SELECT actor, action, value FROM mailfollowlog WHERE mailmessageid = {message} ORDER BY id'));")
work_state = lambda message: php(f"echo json_encode($db->fetchRow('SELECT workstate, workuserid, workby, workrevision FROM mailmessage WHERE id = {message}'));")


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

    def post(self, path, fields, token=True):
        if token:
            fields = dict(fields, _csrf=self.token)
        return self.open(path, urllib.parse.urlencode(fields).encode(), {'Content-Type': 'application/x-www-form-urlencoded'})


owner, editor, reader, foreign = Session(3931), Session(3932), Session(3933), Session(3934, tenant=2)
location = lambda answer: answer[2].get('Location') or ''
query = lambda url: urllib.parse.parse_qs(urllib.parse.urlparse(url).query)
follow = lambda session, message, op, value, revision, **extra: session.post('/mail/index/follow', {'id': message, 'op': op, 'value': value, 'revision': revision, 'return': 'message', **extra})
undo = lambda session, message, **extra: session.post('/mail/index/follow', {'id': message, 'op': 'undo', 'return': 'message', **extra})
before = fingerprint()


def cell(body, message):
    """The column "Handlungsbedarf" of a message's row."""
    match = re.search(r'<tr[^>]* data-mail-row="%d">.*?<td class="dw-mail-list__need"[^>]*>(.*?)</td>' % message, body, re.S)
    return match.group(1) if match else ''


def bar(body):
    """The decisions at the top of a message page."""
    match = re.search(r'<section class="dw-mail-decide"[^>]*data-mail-decide>(.*?)</section>', body, re.S)
    return match.group(1) if match else ''


def link(body, message):
    """The address a row of the list opens its message with (its list context and place)."""
    match = re.search(r'<tr[^>]* data-mail-row="%d">.*?<a href="([^"]*/mail/index/message/id/%d(?:\?[^"#]*)?)">' % (message, message), body, re.S)
    return markup.unescape(match.group(1)) if match else None


def page(answer, session=owner):
    """The page a redirect leads to, with the fragment it names."""
    url = location(answer)
    path = urllib.parse.urlparse(url)
    return session.get(path.path + ('?' + path.query if path.query else ''))[1], path.fragment


# The emphasized decision and the others under "Nächste Handlung", each with its name, as the row or the page shows them.
main = lambda part: re.findall(r'class="dw-btn dw-btn--ghost" type="submit" data-mail-decision="([^"]+)">([^<]+)<', (re.search(r'<form class="dw-mail-inline dw-mail-row-action".*?</form>', part, re.S) or [''])[0]) \
    + re.findall(r'<a class="dw-btn dw-btn--ghost dw-mail-row-action" href="[^"]*" data-mail-decision="([^"]+)">([^<]+)<', part)
more = lambda part: re.findall(r'data-mail-decision="([^"]+)">([^<]+)<', (re.search(r'<details class="dw-mail-row-more">.*?</details>', part, re.S) or [''])[0])
vorgang = lambda body: (re.search(r'<details class="dw-mail-follow" id="mail-follow".*?</details>\s*</div>\s*</details>', body, re.S) or re.search(r'<details class="dw-mail-follow".*', body, re.S)).group(0)
buttons = lambda part: [markup.unescape(label) for label in re.findall(r'<button class="dw-btn[^"]*" type="submit"[^>]*>([^<]+)</button>', part)]

# --- The same decisions in the row and at the top of the page ------------------------------------------------------------
# A ready reply prepared for the owner, so the suggestion is among the compared decisions as well.
php(f"$row = $db->fetchRow('SELECT mailboxid, rawsha256 FROM mailmessage WHERE id = {REPLY}'); $db->insert('mailsuggest', ['clientid' => 1, 'mailboxid' => (int)$row['mailboxid'], 'mailmessageid' => {REPLY},"
    " 'userid' => 3931, 'rawsha256' => $row['rawsha256'], 'tone' => 'neutral', 'state' => 'done', 'text' => 'Vorschlag', 'origin' => 'select', 'requested' => gmdate('Y-m-d H:i:s'), 'finished' => gmdate('Y-m-d H:i:s')]); echo 'null';")
compared = {}
for locale, session in [('de_DE', owner), ('en_US', Session(3931, locale='en_US'))]:
    for box, messages in [(own, [PAST, PROPOSAL, REPLY]), (team, [REQUEST, REQUEST2])]:
        listing = session.get(f'/mail/index?view=open&mailbox={box}')[1]
        for message in messages:
            row, opened = cell(listing, message), session.get(link(listing, message) or '/missing')[1]
            top = bar(opened)
            compared[(locale, message)] = (main(row), main(top))
            check(main(row) == main(top) and more(row) == more(top) and main(top) + more(top), f'{locale} {message}: the page offers what the row offers, with the same names: {main(row)} {more(row)} / {main(top)} {more(top)}')
            check(-1 < opened.find('data-mail-decide') < opened.find('id="mail-content"') and opened.find('id="mail-content"') < opened.find('id="mail-follow"'), f'{message}: the decisions above the text, the matter below it')
            check('name="return" value="message"' in top and 'name="return" value="list"' not in top and 'name="view" value="open"' in top and f'name="mailbox" value="{box}"' in top
                  and 'name="pos" value="' in top and 'nextrow' not in top, f'{message}: each form returns to this page with its list context')
check([pair[0] for pair in compared[('de_DE', PAST)][1]] == ['followup:tomorrow'] and compared[('de_DE', PAST)][1] == [('followup:tomorrow', 'Wiedervorlage morgen')]
      and compared[('en_US', PAST)][1] == [('followup:tomorrow', 'Follow up tomorrow')] and compared[('de_DE', PROPOSAL)][1] == [('deadline:confirm', 'Frist bestätigen')]
      and compared[('de_DE', REPLY)][1] == [('suggestion', 'Vorschlag öffnen')] and compared[('de_DE', REQUEST)][1] == [('take', 'Übernehmen')], f'The emphasized decisions: {compared}')
ready = owner.get(f'/mail/index/message/id/{REPLY}')[1]
check('<a class="dw-btn dw-btn--ghost dw-mail-row-action" href="#mail-reply-suggest" data-mail-decision="suggestion">' in bar(ready),
      'Vorschlag öffnen leads to the suggestion on the same page; nothing is taken into a draft')
php(f"$db->query('DELETE FROM mailsuggest WHERE mailmessageid = {REPLY}'); echo 'null';")
# Übernehmen once: at the top, not a second time among the work actions.
request = owner.get(f'/mail/index/message/id/{REQUEST}')[1]
check(request.count('Übernehmen</button>') == 1 and 'Übernehmen' in bar(request) and 'name="op" value="done"' in request.split('class="dw-mail-work"')[1], 'Übernehmen once, at the top; Erledigt stays with the work')
# One row of actions: in a shared mailbox the decisions come first in the row of the work actions, in a personal one alone.
personal = owner.get(f'/mail/index/message/id/{PAST}')[1]
check(re.search(r'<div class="dw-mail-work__actions">\s*<section class="dw-mail-decide"', request) and request.count('data-mail-decide>') == 1
      and 'class="dw-mail-work"' not in personal and personal.count('data-mail-decide>') == 1, 'The decisions in the row of the work actions, alone without them')
# Opened without a list, from a search or from the tidy view: the same decisions, back to that context; no way on.
for context in ['', '?' + urllib.parse.urlencode({'q': 'Kühlregal', 'mailbox': own}), f'?view=tidy&mailbox={own}']:
    opened = owner.get(f'/mail/index/message/id/{PAST}{context}')[1]
    check(main(bar(opened)) == compared[('de_DE', PAST)][1] and 'data-mail-next' not in opened and 'name="pos"' not in bar(opened)
          and ('name="q" value="Kühlregal"' in bar(opened) if 'q=' in context else True) and ('name="view" value="tidy"' in bar(opened) if 'tidy' in context else True), f'Opened with {context!r}: the same decisions')
# Not open any more, and for readers: no decisions at the top; the matter stays below the text.
closed = owner.get(f'/mail/index/message/id/{CLOSED}')[1]
check('data-mail-decide' not in closed and 'data-mail-decision' not in closed and 'id="mail-follow"' in closed and 'name="op" value="need"' in vorgang(closed), 'A message no longer open: the matter below the text only')
read = reader.get(f'/mail/index/message/id/{REQUEST}')[1]
check('data-mail-decide' not in read and 'data-mail-decision' not in read and 'name="return"' not in read, 'A reader: no decisions')

# --- One name per action: the matter below the text names what the top offers as the top does -----------------------------
team_matter, own_matter = vorgang(request), vorgang(owner.get(f'/mail/index/message/id/{PROPOSAL}')[1])
team_row = team_matter.split('data-mail-follow-scope="team"')[1].split('data-mail-follow-scope="private"')[0]
private_row = team_matter.split('data-mail-follow-scope="private"')[1]
check(buttons(team_row) == ['Wiedervorlage morgen', 'Nächste Woche vorlegen', 'Setzen'] and buttons(private_row)[:3] == ['Morgen', 'Nächste Woche', 'Setzen']
      and 'Frist bestätigen' in buttons(own_matter) and 'Keine Frist' in buttons(own_matter) and 'Bestätigen' not in buttons(own_matter),
      f'The team follow-up and the deadline carry the names of the top; the private reminder, another action, keeps its own: {buttons(team_row)} {buttons(private_row)} {buttons(own_matter)}')
options = [markup.unescape(label) for label in re.findall(r'<option value="[^"]+"[^>]*>([^<]+)</option>', own_matter.split('name="op" value="need"')[1].split('</select>')[0])]
check(options == ['Nach den Hinweisen', 'Antwort nötig', 'Intern bearbeiten', 'Warten auf Kunden', 'Warten auf Lieferanten', 'Warten auf intern'], f'The need choices as the top names them: {options}')

# --- Cost ------------------------------------------------------------------------------------------------------------------
# The decisions read the row of the message, the series and the contact permission once per request, also for a message no
# longer open, and for an open one its prepared reply (two reads, Mail_Service_Suggest::prepared()): the page of an open
# message costs exactly those two more than the page of one no longer open (tests/mail/start.php bounds the model alone).
selects = lambda: php("echo json_encode((int)$db->fetchRow(\"SHOW GLOBAL STATUS LIKE 'Com_select'\")['Value']);")
counts = []
for message in [PAST, CLOSED, PAST, CLOSED]:
    mark = selects()
    owner.get(f'/mail/index/message/id/{message}')
    counts.append(selects() - mark)
check(counts[0] - counts[1] == counts[2] - counts[3] == 2, f'An open message: its prepared reply read in two queries more: {counts}')

# --- Refused -------------------------------------------------------------------------------------------------------------
decision = {'id': PAST, 'op': 'followup', 'value': 'tomorrow', 'revision': 0, 'return': 'message', 'view': 'open'}
refusals = {'GET': owner.get(f'/mail/index/follow?' + urllib.parse.urlencode(decision))[0], 'no token': owner.post('/mail/index/follow', decision, token=False)[0],
            'reader': reader.post('/mail/index/follow', dict(decision, id=REQUEST))[0], 'other tenant': foreign.post('/mail/index/follow', decision)[0],
            'reader take': reader.post('/mail/index/work', {'id': REQUEST, 'op': 'take', 'revision': 0, 'return': 'message'})[0],
            'other tenant take': foreign.post('/mail/index/work', {'id': REQUEST, 'op': 'take', 'revision': 0, 'return': 'message'})[0]}
check(refusals == {'GET': 405, 'no token': 403, 'reader': 403, 'other tenant': 404, 'reader take': 403, 'other tenant take': 404} and matter(PAST) is None and matter(REQUEST) is None
      and work_state(REQUEST)['workstate'] == 'open', f'Refused: {refusals}')
# Another return target than list or message: the decision is stored and the page of the message follows with its notice,
# without an undo; foreign addresses in any field never become the way back.
evil = {'back': 'https://evil.test/x', 'origin': '//evil.test', 'folder': '//evil.test', 'mailbox': 'https://evil.test', 'nextrow': '//evil.test', 'page': 'https://evil.test', 'pos': '//evil.test'}
for target in ['https://evil.test/', '//evil.test', 'index', 'message ']:
    php(f"$db->query('DELETE FROM mailfollowlog WHERE mailmessageid = {PAST}'); $db->query('DELETE FROM mailfollow WHERE mailmessageid = {PAST}'); echo 'null';")
    answer = follow(owner, PAST, 'followup', 'tomorrow', 0, view='open', **dict(evil, **{'return': target}))
    url, parsed = location(answer), urllib.parse.urlparse(location(answer))
    check(answer[0] == 302 and parsed.netloc in ('', urllib.parse.urlparse(address).netloc) and parsed.path == f'/mail/index/message/id/{PAST}' and 'evil' not in url and 'decided' not in query(url)
          and query(url).get('notice') == ['follow_followup'] and parsed.fragment == '', f'Return {target!r}: back to the message with its notice only: {url}')
php(f"$db->query('DELETE FROM mailfollowlog WHERE mailmessageid = {PAST}'); $db->query('DELETE FROM mailfollow WHERE mailmessageid = {PAST}'); echo 'null';")
answer = follow(owner, PAST, 'followup', 'tomorrow', 0, view='open', **evil)
url, parsed = location(answer), urllib.parse.urlparse(location(answer))
check(answer[0] == 302 and parsed.path == f'/mail/index/message/id/{PAST}' and 'evil' not in url and query(url).get('decided') == [str(PAST)] and parsed.fragment == 'mail-decided', f'return=message never leaves the message: {url}')
php(f"$db->query('DELETE FROM mailfollowlog WHERE mailmessageid = {PAST}'); $db->query('DELETE FROM mailfollow WHERE mailmessageid = {PAST}'); echo 'null';")

# --- Status prüfen → Wiedervorlage morgen on the page: back to it, where it is now, the way on unchanged, and undo ----------------
listing = owner.get(f'/mail/index?view=open&mailbox={own}')[1]
opened = owner.get(link(listing, PAST))[1]
onward = re.search(r'data-mail-next="(\d+)"', opened)
check(onward and int(onward.group(1)) != PAST, 'Opened from the open view: the way on to the next open message')
fields = dict(re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)">', re.search(r'<form[^>]*>(?:(?!</form>).)*data-mail-decision="followup:tomorrow".*?</form>', bar(opened), re.S).group(0)))
answer = owner.post('/mail/index/follow', {name: markup.unescape(value) for name, value in fields.items()})
target = query(location(answer))
check(answer[0] == 302 and urllib.parse.urlparse(location(answer)).path == f'/mail/index/message/id/{PAST}' and target.get('decided') == [str(PAST)] and target.get('view') == ['open']
      and target.get('mailbox') == [str(own)] and target.get('pos') == [markup.unescape(fields['pos'])] and urllib.parse.urlparse(location(answer)).fragment == 'mail-decided'
      and matter(PAST)['followup'] == seed['tomorrow'] and matter(PAST)['revision'] == 1, f'Follow-up tomorrow: back to the page with its context {location(answer)} {matter(PAST)}')
html, _ = page(answer)
notice = re.search(r'<div class="dw-alert dw-alert--success dw-mail-moved" role="status" id="mail-decided" data-mail-decided="%d">.*?</div>' % PAST, html, re.S)
check(notice and 'Abholung Kühlregal</strong>: Wiedervorlage gespeichert. Jetzt unter „Wir warten“.' in notice.group(0) and 'name="op" value="undo"' in notice.group(0)
      and 'name="return" value="message"' in notice.group(0) and html.count('data-mail-decided=') == 1 and html.find('id="mail-decided"') < html.find('id="mail-content"'),
      'The notice at the top names what was stored and where the message is now, with Rückgängig: ' + (notice.group(0) if notice else re.sub(r'\s+', ' ', html[:3000])))
check(re.search(r'data-mail-next="(\d+)"', html) and re.search(r'data-mail-next="(\d+)"', html).group(1) == onward.group(1), 'The way on still leads to the message after the place it was opened at')
check(main(bar(html)) == [] and ('followup:week', 'Nächste Woche vorlegen') in more(bar(html)), f'The top now offers what the row offers now: {main(bar(html))} {more(bar(html))}')
check(owner.get(f'/mail/index/message/id/{PAST}')[1].count('data-mail-decided=') == 0 and editor.get(f'/mail/index/message/id/{PAST}?decided={PAST}')[1].count('data-mail-decided=') == 0,
      'Without decided, and for another user, no notice')
check(undo(editor, PAST, view='open')[0] == 302 and matter(PAST)['followup'] == seed['tomorrow'], 'Another user cannot take it back')
answer = undo(owner, PAST, view='open', mailbox=own, followup='2027-01-01', need='reply', values='x', revision=99)
check(answer[0] == 302 and urllib.parse.urlparse(location(answer)).path == f'/mail/index/message/id/{PAST}' and query(location(answer)).get('notice') == ['decided_back']
      and matter(PAST) == {'need': None, 'waitingon': None, 'deadlineset': 0, 'deadline': None, 'followup': None, 'revision': 2}, f'Undone with the values of the session, back to the page: {location(answer)} {matter(PAST)}')
check('Rückgängig gemacht.' in page(answer)[0] and [row['value'] for row in logs(PAST)] == [seed['tomorrow'], 'none'], 'The page says so; both steps stay in the history')
gone = undo(owner, PAST, view='open')
check(query(location(gone))['notice'] == ['decided_gone'] and matter(PAST)['revision'] == 2 and 'dw-alert--info' in page(gone)[0], 'A second undo finds nothing to take back')
php(f"$db->query('DELETE FROM mailfollowlog WHERE mailmessageid = {PAST}'); $db->query('DELETE FROM mailfollow WHERE mailmessageid = {PAST}'); echo 'null';")

# --- An old page changes nothing; a deadline confirmed keeps the message a task ---------------------------------------------
answer = follow(owner, PROPOSAL, 'deadline', seed['in3'], 4, view='open', mailbox=own)
html, _ = page(answer)
check(matter(PROPOSAL) is None and 'data-mail-decided="%d"' % PROPOSAL in html and 'dw-alert--warning' in html and 'Rückgängig</button>' not in html.split('data-mail-decided')[1].split('</div>')[0],
      'An old page: conflict, nothing stored, no undo')
answer = follow(owner, PROPOSAL, 'deadline', seed['in3'], 0, view='open', mailbox=own)
check(matter(PROPOSAL)['deadlineset'] == 1 and 'Frist gespeichert. Jetzt unter „Bearbeiten“.' in page(answer)[0], 'Deadline confirmed on the page, the message stays work')
answer = follow(owner, REPLY, 'need', 'waiting.customer', 0, view='open', mailbox=own)
check(matter(REPLY)['need'] == 'waiting' and 'Gespeichert: Was zu tun ist. Jetzt unter „Wir warten“.' in page(answer)[0], 'We wait for the customer')

# --- Taking up a request of the team on its page, and undo restores exactly the state before --------------------------------
before_take = work_state(REQUEST)
answer = owner.post('/mail/index/work', {'id': REQUEST, 'op': 'take', 'revision': before_take['workrevision'], 'return': 'message', 'view': 'open', 'mailbox': team})
html, fragment = page(answer)
check(work_state(REQUEST)['workstate'] == 'progress' and work_state(REQUEST)['workuserid'] == '3931' and fragment == 'mail-decided' and urllib.parse.urlparse(location(answer)).path == f'/mail/index/message/id/{REQUEST}'
      and re.search(r'data-mail-decided="%d">.*?Sie bearbeiten diese Anfrage\.' % REQUEST, html, re.S) and 'Übernehmen</button>' not in html and 'name="op" value="done"' in html
      and -1 < html.find('id="mail-decided"') < html.find('class="dw-mail-work"'), f'Taken up on the page: {work_state(REQUEST)}')
check(query(location(undo(owner, REQUEST, view='open', mailbox=team)))['notice'] == ['decided_back']
      and {k: v for k, v in work_state(REQUEST).items() if k != 'workrevision'} == {k: v for k, v in before_take.items() if k != 'workrevision'}, f'Undo restores the state before: {work_state(REQUEST)}')
check(owner.post('/mail/index/work', {'id': REQUEST, 'op': 'take', 'revision': 99, 'return': 'message', 'view': 'open'})[0] == 302 and work_state(REQUEST)['workstate'] == 'open', 'An old page: nothing taken up')
# The work actions without a return target keep their way: Erledigt leads to the list.
check(urllib.parse.urlparse(location(owner.post('/mail/index/work', {'id': REQUEST2, 'op': 'done', 'revision': work_state(REQUEST2)['workrevision']}))).path in ('/mail', '/mail/index'), 'Erledigt still leads to the list')

check(fingerprint() == before, 'No AI work item, usage or draft changed')
php(f"""$db->query('SET SESSION foreign_key_checks = 0');
foreach ($db->fetchCol("SELECT DISTINCT table_name FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'mailboxid'") as $table) $db->query("DELETE FROM `$table` WHERE mailboxid IN ({own}, {team})");
$db->query('DELETE FROM mailbox WHERE id IN ({own}, {team})'); $db->query('DELETE FROM user WHERE id IN (3931, 3932, 3933, 3934)');
if (!{'true' if seed['access'] else 'false'}) $db->query('DELETE FROM mailaiaccess WHERE clientid = 1');
$db->query('SET SESSION foreign_key_checks = 1'); echo 'null';""")
print(f'PASS: {checks} decision checks at the top of the message page')
