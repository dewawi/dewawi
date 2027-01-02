"""Start view of the inbox (order "Posteingang, zentrale Unterlagen und KI-Antworten") over loopback HTTP with the real ACL
and CSRF plugins, then headless Chromium in German and English at 1280/390 px with screenshots. "Alle Posteingänge" and one
mailbox show the numbers of what is open per rank and what can be tidied up, the first matters above the list (never a
second time in it), and a number shows exactly its messages until "Alle" undoes it. No first matters while searching, on
another page or in another folder; the bar for ticked rows appears only once a row is ticked. Rights: a reader, another
tenant. No model is called and nothing is requested by showing a page: results are synthetic rows."""
from pathlib import Path
import base64
import html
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
                            capture_output=True, text=True, env=dict(os.environ, DEWAWI_MAIL_TEST=str(work)), timeout=120)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)
    return json.loads(result.stdout or 'null')


# 4501 owns "Vertrieb" and edits and moves in the shared "Team"; 4502 reads "Team"; 4503 belongs to tenant 2. Both
# mailboxes have the standard folders on the (synthetic) server.
access = php("echo json_encode($db->fetchAll('SELECT * FROM mailaiaccess WHERE clientid = 1'));")
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
$berlin = new DateTimeZone('Europe/Berlin');
foreach ([4501 => 1, 4502 => 1, 4503 => 2, 4504 => 1] as $user => $client) $db->insert('user', ['id' => $user, 'name' => 'Start ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
// The members may see contacts ("Rückmeldung prüfen" names the sender a contact).
foreach ([4501, 4502] as $user) $db->insert('permission', ['userid' => $user, 'clientid' => 1, 'deleted' => 0, 'contacts' => json_encode(['contact' => ['view']])]);
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 50, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), 0) ON DUPLICATE KEY UPDATE enabled = 1, credential = COALESCE(credential, VALUES(credential))',
	[DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'start-flow-' . bin2hex(random_bytes(12)))]);
$box = function (string $name, string $type, ?int $owner, array $members) use ($db, $now): int {
	$db->insert('mailbox', ['clientid' => 1, 'name' => $name, 'address' => strtolower($name) . '@startflow.test', 'type' => $type, 'owneruserid' => $owner, 'aimode' => 'manual', 'imaphost' => 'mail.test', 'imapport' => 993,
		'imapsecurity' => 'tls', 'imapuser' => 'x', 'created' => $now]);
	$id = (int)$db->lastInsertId();
	foreach ($members as $user => [$work, $move]) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $id, 'userid' => $user, 'canwork' => $work, 'canmove' => $move, 'created' => $now]);
	if ($owner) $db->insert('mailboxlog', ['clientid' => 1, 'mailboxid' => $id, 'action' => 'ai_manual', 'actor' => $owner, 'created' => $now]);
	foreach (['INBOX' => 'inbox', 'Archiv' => 'archive', 'Spam' => 'junk', 'Papierkorb' => 'trash'] as $folder => $role)
		$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $id, 'name' => $folder, 'pathdelimiter' => '/', 'role' => $role, 'specialuse' => $role !== 'inbox' ? 1 : 0, 'syncenabled' => 1, 'uidvalidity' => 1, 'created' => $now]);
	return $id;
};
$sales = $box('Vertrieb', 'personal', 4501, [4501 => [0, 0]]);
$team = $box('Team', 'shared', null, [4501 => [1, 1], 4502 => [0, 0]]);
$n = 0;
$import = function (int $mailbox, string $from, string $subject, int $minutesAgo, string $body = 'Text', array $headers = [], bool $seen = false) use ($db, &$n): int {
	$n++;
	$raw = "From: $from\r\nTo: <x@startflow.test>\r\nSubject: $subject\r\nMessage-ID: <startflow-$n@example.test>\r\nDate: " . gmdate('D, d M Y H:i:s +0000', time() - $minutesAgo * 60) . "\r\n"
		. implode('', array_map(fn($h) => "$h\r\n", $headers)) . "Content-Type: text/plain; charset=utf-8\r\n\r\n$body\r\n";
	return (new Mail_Service_Import($db))->import(1, $mailbox, $raw, ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 1, 'uid' => 60000 + $n, 'arrival' => true, 'seen' => $seen])['id'];
};
$result = function (int $message, string $category, string $priority = 'normal', string $reply = 'nein', string $deadline = '', ?string $due = null) use ($db): void {
	$row = $db->fetchRow('SELECT mailboxid, rawsha256 FROM mailmessage WHERE id = ?', [$message]);
	$db->insert('mailai', ['clientid' => 1, 'mailboxid' => (int)$row['mailboxid'], 'mailmessageid' => $message, 'rawsha256' => $row['rawsha256'], 'origin' => 'manual', 'requestedby' => 4501, 'state' => 'done',
		'category' => $category, 'priority' => $priority, 'reply' => $reply, 'summary' => 'Zusammenfassung', 'deadline' => $deadline !== '' ? $deadline : null, 'duedate' => $due,
		'created' => gmdate('Y-m-d H:i:s'), 'requested' => gmdate('Y-m-d H:i:s'), 'finished' => gmdate('Y-m-d H:i:s'), 'checked' => gmdate('Y-m-d H:i:s')]);
};
$change = function (int $id, string $op, string $value, string $waitingon = '') use ($db, $berlin) {
	mailActor(4501, 1);
	(new Mail_Service_Follow($berlin))->change((new Mail_Model_Inbox())->message($id), $op, $value, 0, $waitingon);
};
// Older read routine mail, so the list has a second page.
$ids = [];
for ($i = 1; $i <= 60; $i++) $result($ids['routine'][] = $import($sales, 'Info <info@routine.test>', "Rundschreiben $i", 3000 + $i, 'Text', [], true), 'Sonstiges');
// One of them is marked done (Erledigt in the start view).
$db->update('mailmessage', ['mark' => 'done'], ['id = ?' => $ids['routine'][0]]);
$ids['overdue'] = $import($sales, 'Planungsbüro Ost <lena@buero-ost.test>', 'Angebot K40 bis gestern', 600, "Guten Tag,\nbitte senden Sie das Angebot bis gestern.");
$result($ids['overdue'], 'Angebotsanfrage', 'normal', 'ja', 'bis gestern');
$change($ids['overdue'], 'deadline', (new DateTimeImmutable('yesterday', $berlin))->format('Y-m-d'));
$ids['urgent'] = $import($team, 'Markt Süd <technik@markt-sued.test>', 'Störung Kühlraum', 500);
$result($ids['urgent'], 'Service', 'dringend', 'ja');
$ids['reply'] = $import($team, 'Technik West <info@technik-west.test>', 'Rückfrage zur Abholung', 400, 'Können wir die Geräte nächste Woche bei Ihnen abholen?');
$result($ids['reply'], 'Sonstiges', 'normal', 'ja');
$ids['later'] = $import($sales, 'Lieferant <verkauf@lieferant.test>', 'Liefertermin nächste Woche', 300);
$result($ids['later'], 'Lieferung', 'normal', 'nein', 'nächsten Freitag', (new DateTimeImmutable('today', $berlin))->modify('+7 days')->format('Y-m-d'));
$ids['waiting'] = $import($sales, 'Lieferant <verkauf@lieferant.test>', 'Preisanfrage Verdichter', 250);
$change($ids['waiting'], 'need', 'waiting', 'supplier');
$ids['unclear'] = $import($sales, 'Kunde Nord <einkauf@kunde-nord.test>', 'Rückmeldung Ende nächster Woche', 200);
$result($ids['unclear'], 'Sonstiges', 'normal', 'nein', 'Ende nächster Woche');
// Two newsletter groups of two, and a real request from the sender of one of them.
foreach (['Technik aktuell <news@technik-aktuell.test>' => 'technik-aktuell', 'Messeforum <news@messeforum.test>' => 'messeforum'] as $from => $list)
	foreach (['Winterausgabe', 'Messekalender'] as $index => $subject) $ids['news'][] = $import($sales, $from, "$subject $list", 150 - $index, 'Neues', ["List-Id: <$list.test>"]);
$ids['request'] = $import($sales, 'Technik aktuell <news@technik-aktuell.test>', 'Anfrage Standfläche', 100, 'Bitte um ein Angebot für eine Standfläche.');
$result($ids['request'], 'Angebotsanfrage', 'normal', 'ja');
// Read and done with, for the preview: a long text with greeting, closing, signature and quote, and a scan without text.
$ids['long'] = $import($sales, 'Kunde West <anna@kunde-west.test>', 'Ausführliche Anfrage', 2000, "Hallo zusammen,\n\n" . str_repeat('Wir benötigen für das Projekt Nord eine Übersicht der Ersatzteile. ', 20)
	. "\n\nViele Grüße\nAnna West\n\nAm 01.12.2026 schrieb Vertrieb:\n> Zitat aus der alten Nachricht", [], true);
$result($ids['long'], 'Sonstiges');
$raw = "From: Scanner <scan@kunde-west.test>\r\nTo: <x@startflow.test>\r\nSubject: Scan 0815\r\nMessage-ID: <startflow-scan@example.test>\r\nDate: " . gmdate('D, d M Y H:i:s +0000', time() - 2100 * 60)
	. "\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"scan\"\r\n\r\n--scan\r\nContent-Type: application/pdf; name=\"scan.pdf\"\r\nContent-Disposition: attachment; filename=\"scan.pdf\"\r\n"
	. "Content-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode("%PDF-1.4\n% scan\n")) . "--scan--\r\n";
// In a mailbox of its own: a short period the AI named that has run out on an automatic notice, as a rule the validity of
// a link or code (Mail_Model_Inbox::expired()), and a customer's call back asked for within the same period, which stays
// an obligation: due on the day the period ended.
$short = $box('Kurz', 'personal', 4504, [4504 => [0, 0]]);
$ids['expired'] = $import($short, 'Serviceportal Ost <noreply@portal-ost.test>', 'Rückruf erbeten', 180, 'Text', ['Auto-Submitted: auto-generated']);
$ids['callback'] = $import($short, 'Kunde Ost <einkauf@kunde-ost.test>', 'Bitte um Anruf', 180);
foreach (['expired', 'callback'] as $case) {
	$db->update('mailmessage', ['receivedutc' => gmdate('Y-m-d H:i:s', time() - 3 * 3600)], ['id = ?' => $ids[$case]]);
	$result($ids[$case], 'Service', 'dringend', 'ja', 'innerhalb von 2 Stunden');
}
$ids['scan'] = (new Mail_Service_Import($db))->import(1, $sales, $raw, ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 1, 'uid' => 69999, 'arrival' => true, 'seen' => true])['id'];
$result($ids['scan'], 'Sonstiges');
// A known contact waited two weeks without an answer and wrote again (Rückmeldung prüfen, a conversation of two).
$db->insert('contact', ['catid' => 0, 'clientid' => 1, 'contactid' => 94501, 'name1' => 'Kunde Süd GmbH', 'deleted' => 0]);
$db->insert('email', ['module' => 'contacts', 'controller' => 'contact', 'parentid' => (int)$db->lastInsertId(), 'email' => 'warten@kunde-sued.test', 'password' => 'fixture', 'clientid' => 1, 'deleted' => 0]);
$ids['response'] = $import($sales, 'Kunde Süd <warten@kunde-sued.test>', 'Frage zum Wartungsvertrag', 20000, 'Wie verlängern wir den Vertrag?', [], true);
$ids['again'] = $import($sales, 'Kunde Süd <warten@kunde-sued.test>', 'Re: Frage zum Wartungsvertrag', 19000, 'Noch eine Ergänzung.', ["In-Reply-To: <startflow-$n@example.test>"], true);
echo json_encode(['sales' => $sales, 'team' => $team, 'ids' => $ids]);
''')
ids, sales, team = seed['ids'], seed['sales'], seed['team']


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


def section(body, name):
    match = re.search(r'<section class="dw-mail-first"[^>]*data-mail-first>(.*?)</section>', body, re.S) if name == 'first' else None
    return match.group(1) if match else ''


rowids = lambda html: [int(v) for v in re.findall(r'data-mail-row="(\d+)"', html)]
CHIP = re.compile(r'<a class="dw-mail-views__item(?: dw-mail-views__item--[a-z]+)?( is-active)?"[^>]*data-mail-view="([a-z]*)">[^<]*(?:<strong class="dw-mail-views__count">(\d+)</strong>)?')
chips = lambda body: {name: (int(count) if count else None, bool(active)) for active, name, count in CHIP.findall(body)}
owner, reader, foreign = Session(4501), Session(4502), Session(4503, tenant=2)

# --- The start view of "Alle Posteingänge" ---------------------------------------------------------------------------
status, body, _ = owner.get('/mail/index')
first = rowids(section(body, 'first'))
listed = rowids(body.split('data-mail-first>', 1)[-1].split('</section>', 1)[-1])
counts = chips(body)
check(status == 200 and first == [ids['overdue'], ids['urgent'], ids['request'], ids['reply']] and 'Zuerst bearbeiten' in body and 'Weitere Nachrichten' in body,
      f'The first matters on top: overdue, urgent, then the replies ({first})')
check(not set(first) & set(listed) and len(first) + len(listed) >= 50, 'The list below does not repeat them')
tidied = rowids(re.search(r'<section class="dw-mail-groups"[^>]*data-mail-groups>(.*?)</section>', body, re.S).group(1))
# The latest issue of each new newsletter is open to check (below), so only the earlier ones are to tidy up.
check(sorted(tidied) == sorted([ids['news'][0], ids['news'][2]]) and len(rowids(body)) == len(set(rowids(body))) and ids['request'] not in tidied,
      f'The earlier newsletters one by one to tidy up, every message once on the page, the request of the same sender among the first: {tidied}')
check(counts.get('') == (None, True) and counts.get('due') == (1, False) and counts.get('urgent') == (1, False) and counts.get('reply') == (2, False) and counts.get('work') == (1, False)
      and counts.get('waiting') == (1, False) and counts.get('response') == (2, False) and counts.get('check') == (3, False) and counts.get('open') == (5, False) and counts.get('tidy') == (2, False), f'Numbers per rank and for tidying up, what is open not counted again: {counts}')
# Each group apart: the open tasks (ranks due to work), waiting, those to review (response and check), information,
# done and the tidy-up suggestions. The open view lists the eleven messages of the ranks once each, and with the rest of
# both mailboxes the groups hold every message of the inbox exactly once.
settled = dict((name, int(number)) for name, number in re.findall(r'data-mail-settled="([a-z]+)">[^<]*<strong class="dw-mail-views__count">(\d+)</strong>', body))
ranked = {name: rowids(owner.get(f'/mail/index?view=open&rank={name}')[1]) for name in ['due', 'urgent', 'reply', 'work', 'waiting', 'response', 'check']}
groups = {'tasks': [i for name in ['due', 'urgent', 'reply', 'work'] for i in ranked[name]], 'waiting': ranked['waiting'], 'review': ranked['response'] + ranked['check']}
ranks = [ids['overdue'], ids['urgent'], ids['reply'], ids['request'], ids['later'], ids['waiting'], ids['unclear'], ids['news'][1], ids['news'][3], ids['response'], ids['again']]
inbox = php(f"echo json_encode((int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid IN ({sales}, {team})'));")
check(all(len(ranked[name]) == counts[name][0] for name in ranked) and len(groups['tasks']) == counts['open'][0] == 5 and len(groups['waiting']) == 1 and len(groups['review']) == 5
      and sorted(sum(groups.values(), [])) == sorted(ranks) and not set(ranks) & set(tidied) and settled == {'information': 61, 'done': 1}
      and len(ranks) + len(tidied) + settled['information'] + settled['done'] == inbox == 75,
      f'Open tasks 5, waiting 1, to review 5: the eleven ranked messages once each, with information, done and tidying up all {inbox}: {groups} {settled}')
check('Heute fällig' in section(body, 'first') or 'Überfällig' in section(body, 'first'), 'The first matter says why')
check('Datum prüfen' not in section(body, 'first'), 'An unclear deadline is no first matter')

# "Rückmeldung prüfen": the customer waited a working day without an answer; no AI result, nothing sent, nothing changed.
status, waiting, _ = owner.get('/mail/index?view=open&rank=response')
check(status == 200 and sorted(rowids(waiting)) == sorted([ids['response'], ids['again']]) and 'Rückmeldung prüfen' in waiting and 'Seit mehr als einem Arbeitstag ohne Antwort' in waiting,
      'Rückmeldung prüfen lists the two messages of the waiting customer and names the rule')
# Unbeantwortet and Ohne Zuordnung narrow every list; the list by receipt has its day sections; a row names its conversation.
status, unanswered, _ = owner.get(f'/mail/index?mailbox={sales}&unanswered=1&q=Wartungsvertrag')
check(status == 200 and sorted(rowids(unanswered)) == sorted([ids['response'], ids['again']]) and 'name="unanswered" value="1" checked' in unanswered, 'Unbeantwortet, kept in the form')
status, unlinked, _ = owner.get(f'/mail/index?mailbox={sales}&unlinked=1&q=Wartungsvertrag')
check(status == 200 and sorted(rowids(unlinked)) == sorted([ids['response'], ids['again']]) and 'name="unlinked" value="1" checked' in unlinked, 'Ohne Zuordnung')
# A list action takes only 1 for both, as for the other filters (here the AI check of a list; the digest never matches).
bulk = {'mailbox': str(sales), 'upto': '1', 'digest': '0' * 64}
refused = [owner.post('/mail/index/bulk', dict(bulk, **extra))[0] for extra in [{'unanswered': '2'}, {'unanswered[]': '1'}, {'unlinked': 'x'}, {'unlinked[]': '1'}]]
check(refused == [404] * 4 and owner.post('/mail/index/bulk', dict(bulk, unanswered='1', unlinked='1'))[0] != 404, f'Invalid values of Unbeantwortet and Ohne Zuordnung refused: {refused}')
status, listing, _ = owner.get(f'/mail/index?mailbox={sales}&q=Wartungsvertrag')
days = re.findall(r'<tr class="dw-mail-list__section dw-mail-list__section--day"><th[^>]*>([^<]+)</th>', listing)
more = re.findall(r'<a class="dw-mail-inline-text dw-mail-thread-more" href="([^"]+)" data-mail-thread-more>([^<]+)</a>', listing)
check(status == 200 and len(days) == len(set(days)) >= 1 and len(more) == 2 and all(text == '1 weitere in dieser Unterhaltung' and href.endswith('#mail-thread') for href, text in more),
      f'Day sections and the conversation of each row: {days} {more}')
check('id="mail-thread"' in owner.get(f'/mail/index/message/id/{ids["again"]}')[1], 'The link leads to the conversation of the message page')
check('dw-mail-list__section--day' not in owner.get('/mail/index?view=open')[1], 'The open view keeps its sections by rank')

# A number shows exactly its messages; "Alle" undoes it.
link = re.search(r'href="([^"]+)"[^>]*data-mail-view="reply"', body).group(1).replace('&amp;', '&')
status, replies, _ = owner.get(link)
check(status == 200 and 'rank=reply' in link and sorted(rowids(replies)) == sorted([ids['reply'], ids['request']]) and chips(replies).get('reply') == (2, True) and 'data-mail-first' not in replies,
      'The number of "Antwort nötig" lists exactly those two, marked as chosen')
back = re.search(r'href="([^"]+)"[^>]*data-mail-view=""', replies).group(1).replace('&amp;', '&')
check(owner.get(back)[1].count('data-mail-first') == 1 and 'view=' not in back, '"Alle" goes back to the start view')
deadline = owner.get('/mail/index?view=open&rank=check')[1]
check(sorted(rowids(deadline)) == sorted([ids['unclear'], ids['news'][1], ids['news'][3]]) and 'Datum prüfen' in deadline and deadline.count('Automatisch versandt – kurz prüfen') == 2,
      'An unclear deadline: "Datum prüfen"; of each new newsletter only the latest issue, to check')
later = owner.get('/mail/index?view=open&rank=work')[1]
check(rowids(later) == [ids['later']] and 'Frist: ' in later and 'Überfällig' not in later, 'A later deadline is work with its day, not due')
# An AI period that has run out: to check with its words, its AI tag no longer urgent; the list and the quick filter keep the AI's rating.
short = Session(4504)
tag = lambda page: (found.groups() if (found := re.search(r'data-mail-row="%d".*?<span class="dw-mail-ai-tag([^"]*)">([^<]*)<' % ids['expired'], page, re.S)) else None)
expired = short.get('/mail/index?view=open&rank=check')[1]
rated = short.get('/mail/index?aiurgent=1')[1]
check(rowids(expired) == [ids['expired']] and 'Frist „innerhalb von 2 Stunden“ abgelaufen' in html.unescape(expired) and tag(expired) == ('', 'KI · Service · Rückmeldung nötig')
      and ids['expired'] in rowids(rated) and tag(rated)[0] == ' is-urgent' and 'Dringend' in tag(rated)[1], f'Expired: to check, not marked urgent; urgent where the AI rating is asked for: {tag(expired)} {tag(rated)}')
due = short.get('/mail/index?view=open&rank=due')[1]
called = (re.search(r'<tr [^>]*data-mail-row="%d">(.*?)</tr>' % ids['callback'], due, re.S) or [None, ''])[1]
check(rowids(due) == [ids['callback']] and 'dw-mail-reason__deadline' in called, f'A call back asked for within two hours that ended: due on that day, with its deadline: {rowids(due)} {called[:600]}')
# In a list without ranks the row names its state too (VM-194), but no deadline of the period that ran out; its tag keeps the AI's rating.
plain = short.get('/mail/index?q=' + urllib.parse.quote('Rückruf'))[1]
row = (re.search(r'<tr [^>]*data-mail-row="%d">(.*?)</tr>' % ids['expired'], plain, re.S) or [None, ''])[1]
check(ids['expired'] in rowids(plain) and 'dw-mail-list__need' not in plain and tag(plain)[0] == ' is-urgent' and 'Dringend' in tag(plain)[1] and 'dw-mail-reason__deadline' not in row
      and 'innerhalb von 2 Stunden' not in row and 'Antwort erbeten – keine gesendete Antwort bekannt' in row, f'Expired in a list without ranks: no deadline, the reply state, the AI rating: {tag(plain)} {row[:600]}')

# No first matters while searching, on another page or in another folder; numbers follow the search.
search = owner.get('/mail/index?q=Angebot')[1]
check('data-mail-first' not in search and chips(search).get('due') == (1, False) and 'reply' in chips(search) and 'Angebot K40' in search, 'Search: numbers of the hits, no first matters')
page = owner.get('/mail/index?page=2')[1]
check('data-mail-first' not in page and 'dw-mail-views' in page and rowids(page), 'Page 2: the list only')
archive = php(f"echo json_encode((int)$db->fetchOne(\"SELECT id FROM mailfolder WHERE mailboxid = {sales} AND name = 'Archiv'\"));")
folder = owner.get(f'/mail/index?folder={archive}')[1]
check('data-mail-first' not in folder and 'data-mail-views' not in folder, 'Another folder: neither numbers nor first matters')
one = owner.get(f'/mail/index?mailbox={team}')[1]
check(rowids(section(one, 'first')) == [ids['urgent'], ids['reply']] and chips(one).get('due') is None, 'One mailbox: only its matters and numbers')
unknown = owner.get('/mail/index?view=open&rank=x')
check(unknown[0] == 200 and chips(unknown[1]).get('open') == (5, True), 'An unknown rank is ignored: ' + repr(chips(unknown[1])))

# A preview line from the stored own text under the subject, a longer limited preview, "Inhalt im Anhang" for a scan;
# showing the list changes no read state. Each row offers its moves, each from the location shown.
row = lambda body, id: re.search(r'<tr class="[^"]*" data-mail-row="%d">(.*?)</tr>' % id, body, re.S).group(1)
reads = lambda: php("echo json_encode((int)$db->fetchOne('SELECT COUNT(*) FROM mailmessageuser WHERE userid = 4501'));")
before = reads()
status, body, _ = owner.get('/mail/index')
check('<p class="dw-mail-preview">bitte senden Sie das Angebot bis gestern.</p>' in row(body, ids['overdue']), 'Preview line without the greeting')
long = row(body, ids['long'])
line = re.search(r'<p class="dw-mail-preview">(.*?) <button class="dw-mail-preview__more"', long, re.S)
peek = re.search(r'<p class="dw-mail-peek" id="mail-peek-%d" hidden>(.*?)</p>' % ids['long'], long, re.S)
check(line and line.group(1).startswith('Wir benötigen für das Projekt Nord') and line.group(1).endswith('…') and peek and len(peek.group(1)) <= 650 and 'Hallo' not in long and 'Grüße' not in long and 'Zitat' not in long
      and 'aria-controls="mail-peek-%d"' % ids['long'] in long, 'A long text: a line and a limited preview, without greeting, closing and quote')
check('Inhalt im Anhang' in row(body, ids['scan']) and '📎 1' in row(body, ids['scan']), 'A scan without text: "Inhalt im Anhang"')
check(reads() == before, 'Showing previews changes no read state')
# A code in the own text hides the preview, said so (the stored text stays); HTML source sent as plain text shows its
# visible text, without tags, styles or the image.
code, source = 'Ihr Bestätigungscode lautet 482913.', '<!DOCTYPE html><html><head><style>p{color:red}</style></head><body><p>Die Lieferung kommt am <b>Freitag</b>.</p><img src="https://tracker.test/x.gif"></body></html>'
php(f"$db->update('mailmessage', ['bodytext' => json_decode({json.dumps(json.dumps(code))})], ['id = ?' => {ids['later']}]); $db->update('mailmessage', ['bodytext' => json_decode({json.dumps(json.dumps(source))})], ['id = ?' => {ids['waiting']}]); echo 1;")
status, body, _ = owner.get('/mail/index')
check('<p class="dw-mail-preview dw-mail-muted">Vorschau ausgeblendet: Zugangsdaten oder Code vermutet</p>' in row(body, ids['later']) and '482913' not in row(body, ids['later'])
      and php(f"echo json_encode($db->fetchOne('SELECT bodytext FROM mailmessage WHERE id = {ids['later']}'));") == code, 'A code: preview hidden, said so; the stored text unchanged')
check('<p class="dw-mail-preview">Die Lieferung kommt am Freitag.</p>' in row(body, ids['waiting']) and 'tracker' not in row(body, ids['waiting']) and 'color' not in row(body, ids['waiting']), 'HTML source as plain text: its visible text')
check(reads() == before, 'And no read state either')
# The kinds of the response beside the subject (instruction version 5); a result before it says "Rückmeldung nötig".
php(f"$db->update('mailai', ['replykind' => 'rueckruf,schriftlich'], ['mailmessageid = ?' => {ids['request']}]); echo 1;")
status, body, _ = owner.get('/mail/index')
# Among the first matters of the start view the reason names the kinds (VM-130), so the AI tag beside the subject
# leaves them out; a plain list (here a search) shows them there. A result before version 5 says "Rückmeldung nötig".
found = owner.get('/mail/index?q=Standfl%C3%A4che')[1]
check('Rückruf erbeten' in row(body, ids['request']) and 'KI · Angebotsanfrage<' in row(body, ids['request'])
      and 'KI · Angebotsanfrage · Rückruf · schriftlich antworten<' in row(found, ids['request']) and 'Rückmeldung nötig' not in row(found, ids['request'])
      and 'KI · Sonstiges · Rückmeldung nötig<' in row(body, ids['reply']), 'The kinds in the reason of a first matter, beside the subject in a list; "Rückmeldung nötig" for an earlier result')
# The kinds decide the reason (user decision E-A1): a call back alone is "Rückruf erbeten", another action or internal
# work is work to do; a written reply among them keeps "Antwort erbeten" (the row actions: actions_flow.py).
openbody = owner.get('/mail/index?view=open')[1]
check('Antwort erbeten' in row(openbody, ids['request']) and 'Rückruf erbeten' in row(openbody, ids['request']), 'Call back and written reply: both named')
# Named once (VM-130): the AI tag of the ranked row leaves out the kinds its reason names.
check('KI · Angebotsanfrage<' in row(openbody, ids['request']) and row(openbody, ids['request']).count('Rückruf') == 1 and 'schriftlich antworten' not in row(openbody, ids['request']),
      'The kinds once, in the reason, not again beside the subject')
for kinds, reason in [('rueckruf', 'Rückruf erbeten'), ('handlung', 'Handlung offen'), ('intern', 'intern zu erledigen')]:
    php(f"$db->update('mailai', ['replykind' => '{kinds}'], ['mailmessageid = ?' => {ids['request']}]); echo 1;")
    openbody = owner.get('/mail/index?view=open')[1]
    check(reason in row(openbody, ids['request']) and 'Antwort erbeten' not in row(openbody, ids['request']), f'Only {kinds}: "{reason}", no reply asked for')
php(f"$db->update('mailai', ['replykind' => 'rueckruf,schriftlich'], ['mailmessageid = ?' => {ids['request']}]); echo 1;")
status, body, _ = owner.get('/mail/index')
acts = re.findall(r'data-mail-act="([a-z]+)"', row(body, ids['overdue']))
at = re.search(r'name="at" value="([0-9a-f]{32})"', row(body, ids['overdue']))
check(acts == ['archive', 'junk', 'trash'] and at and 'name="all" value="1"' in row(body, ids['overdue']), f'The row of all inboxes offers its moves from the location shown: {acts}')

# Rights: the reader sees the team's matters without actions; another tenant sees nothing of them.
status, readerbody, _ = reader.get('/mail/index')
check(status == 200 and ids['overdue'] not in rowids(readerbody) and rowids(section(readerbody, 'first')) == [ids['urgent'], ids['reply']] and 'name="mark"' not in section(readerbody, 'first')
      and 'kind=reply' not in readerbody and 'data-mail-act=' not in readerbody, 'A reader: the team\'s first matters, no actions')
status, foreignbody, _ = foreign.get('/mail/index')
check(status == 200 and not set(rowids(foreignbody)) & set(ids['news'] + [ids['overdue'], ids['urgent']]) and 'data-mail-first' not in foreignbody, 'Another tenant: nothing')

# Each message once over the pages (P5): a first matter older than every row of the first page stands above the list and on
# no page of it, following "Weiter" over all inboxes, one mailbox, its INBOX folder and the shared mailbox; "Weitere
# Nachrichten" counts the list without the first matters, the number of the inbox stays.
received = php(f"echo json_encode($db->fetchOne('SELECT receivedutc FROM mailmessage WHERE id = {ids['overdue']}'));")
php(f"$db->update('mailmessage', ['receivedutc' => gmdate('Y-m-d H:i:s', time() - 10000 * 60)], ['id = ?' => {ids['overdue']}]); echo 1;")
inboxFolder = php(f"echo json_encode((int)$db->fetchOne(\"SELECT id FROM mailfolder WHERE mailboxid = {sales} AND name = 'INBOX'\"));")
held = lambda boxes: sorted(php(f"echo json_encode(array_map('intval', $db->fetchCol(\"SELECT id FROM mailmessage WHERE mailboxid IN ({boxes}) AND folder = 'INBOX'\")));"))
part = lambda body, name: (re.search(r'<section class="dw-mail-%s"[^>]*>(.*?)</section>' % name, body, re.S) or [None, ''])[1]
for place, boxes, paged in [('', f'{sales}, {team}', True), (f'mailbox={sales}', str(sales), True), (f'folder={inboxFolder}', str(sales), True), (f'mailbox={team}', str(team), False)]:
    body = start = owner.get('/mail/index?' + place)[1]
    above, tidied = rowids(part(body, 'first')), rowids(part(body, 'groups'))
    more = re.search(r'Weitere Nachrichten <span class="dw-mail-open-count">(\d+)</span>', body)
    total = int(re.search(r'data-mail-total="[^"]*">[^<0-9]*(\d+)', body).group(1))
    pages = [[i for i in rowids(body) if i not in above and i not in tidied]]
    while (onward := re.search(r'<a class="dw-btn" href="([^"]+)" rel="next"', body)) and len(pages) < 5:
        body = owner.get(html.unescape(onward.group(1)))[1]
        pages.append(rowids(body))
    shown, inbox = above + tidied + sum(pages, []), held(boxes)
    check(len(shown) == len(set(shown)) and sorted(shown) == inbox and total == len(inbox) and (len(pages) == 2 and ids['overdue'] in above if paged else len(pages) == 1)
          and (int(more.group(1)) == len(sum(pages, [])) if more else not sum(pages, [])) and 'data-mail-empty' not in start,
          f'Each message once over the pages of {place or "all inboxes"}: {len(shown)} shown, {len(set(shown))} different, {len(inbox)} in the inbox, number {total}; pages {[len(p) for p in pages]}, first {above}, more {more and more.group(1)}')
php(f"$db->update('mailmessage', ['receivedutc' => json_decode({json.dumps(json.dumps(received))})], ['id = ?' => {ids['overdue']}]); echo 1;")

# --- Headless Chromium ---------------------------------------------------------------------------------------------
script = r'''
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');const T=TEXT;
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 let step='start';const load=(action,name)=>new Promise((resolve,reject)=>{step=name||step;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step)),15000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,300)};action()});
 const doc=()=>frame.contentDocument;const overflow=()=>doc().documentElement.scrollWidth>frame.clientWidth+1;const small=frame.clientWidth<768;
 const tall=(el)=>el&&el.getBoundingClientRect().height>=(small?44:30);const visible=(el)=>el&&el.getClientRects().length>0;
 try {
  // Where the first message starts, measured from the top of the page (VM-21: at 390 px without scrolling).
  const first=()=>Math.round(doc().querySelector('[data-mail-row]').getBoundingClientRect().top+frame.contentWindow.scrollY);
  await load(()=>frame.src='/mail/index?view=open&actor=4501&tenant=1&locale=LOCALE','open');
  const open=first();
  await load(()=>frame.src='/mail/index?mailbox=SALES&actor=4501&tenant=1&locale=LOCALE','start');
  const start=first();
  // On a phone (390 × 844) the first message of the start view begins in the first screen; "Was ist offen?" carries the review
  // and the tick of the page above its list and stays within about a screen and a quarter.
  check(!small||start<844&&open<1024,'First message near the top: '+start+' px (start), '+open+' px (open)');
  if(small){
   // The ticks of the search and the AI quick filters wait in "Weitere Filter"; its summary and the buttons are full targets.
   const more=doc().querySelector('.dw-mail-filter__more'),summary=more.querySelector('summary'),ticks=[...doc().querySelectorAll('.dw-mail-filter__main > .dw-mail-check')],quick=doc().querySelector('.dw-mail-quick');
   check(!more.open&&ticks.length===3&&ticks.every(t=>!visible(t))&&quick&&!visible(quick),'Ticks and AI filters folded');
   check([summary,doc().querySelector('.dw-mail-filter__main > .dw-btn'),...doc().querySelectorAll('.dw-mail-summary .dw-btn')].every(tall),'Full targets');
   summary.focus();summary.click();
   check(more.open&&doc().activeElement===summary&&ticks.every(t=>visible(t)&&tall(t))&&visible(quick)&&!overflow(),'Shown with "Weitere Filter"');
   summary.click();
   await load(()=>frame.src='/mail/index?mailbox=SALES&unanswered=1&actor=4501&tenant=1&locale=LOCALE','unanswered');
   check(visible(doc().querySelector('.dw-mail-filter__main input[name=unanswered]').closest('label'))&&!visible(doc().querySelector('.dw-mail-filter__main input[name=unread]').closest('label')),'A set tick stays in view');
   await load(()=>frame.src='/mail/index?mailbox=SALES&actor=4501&tenant=1&locale=LOCALE','start');
  }
  // The phone start view shows the answers at a glance in place of the tabs: each question, the ways to responses and to
  // those to check are full targets, the title to all open and the unchecked line a line each; the tabs stay on the open view.
  const answers=small&&doc().querySelector('[data-mail-answers]');
  const tabsOpen=()=>load(()=>frame.src='/mail/index?mailbox=SALES&view=open&actor=4501&tenant=1&locale=LOCALE','tabs');
  if(answers){
   const ways=[...answers.querySelectorAll('.dw-mail-answers__link, .dw-mail-answers__more')],lines=[...answers.querySelectorAll('.dw-mail-answers__all, .dw-mail-answers__unchecked a')];
   check(![...doc().querySelectorAll('.dw-mail-views__item')].some(visible)&&ways.length>=10&&ways.every(w=>visible(w)&&tall(w))&&lines.length>=1&&lines.every(w=>visible(w)&&w.getBoundingClientRect().height>=24)&&!overflow(),
    'Answers as buttons in place of the tabs: '+ways.map(w=>Math.round(w.getBoundingClientRect().height))+' / '+lines.map(w=>Math.round(w.getBoundingClientRect().height)));
   lines[0].focus();
   check(doc().activeElement===lines[0],'Keyboard reaches the answers');
   await tabsOpen();
   const tabs=[...doc().querySelectorAll('.dw-mail-views__item')];
   check(tabs.length>=6&&tabs.every(tall)&&!overflow(),'Numbers as buttons on the open view');
   await load(()=>frame.src='/mail/index?mailbox=SALES&actor=4501&tenant=1&locale=LOCALE','start');
  }
  let chips=[...doc().querySelectorAll('.dw-mail-views__item')];
  check(answers||chips.length>=6&&chips.every(tall)&&!overflow(),'Numbers as buttons');
  check(doc().querySelector('[data-mail-first] h3').textContent===T.first&&doc().querySelectorAll('[data-mail-first] [data-mail-row]').length===2,'First matters');
  const bar=doc().getElementById('mail-pick');
  check(bar&&!visible(bar),'No bar before a tick');
  const pick=doc().querySelector('[data-mail-first] input[name="pick[]"]');
  pick.click();
  check(visible(bar)&&bar.querySelector('[data-mail-move-count]').textContent==='1'&&[...bar.querySelectorAll('button[name=target]')].every(tall)&&!overflow(),'The bar appears with the tick');
  pick.click();
  check(!visible(bar),'And goes with the last one');
  // P5: the tick of the list below the first matters ticks that list only, as many as its label says; the first matters have
  // a tick of their own, and the bar counts what is ticked.
  const firstPicks=[...doc().querySelectorAll('[data-mail-first] input[name="pick[]"]')],listPicks=[...doc().querySelectorAll('input[name="pick[]"][form="mail-pick"]')].filter(p=>!p.closest('[data-mail-first]'));
  const listTick=[...doc().querySelectorAll('[data-mail-pick-all="mail-pick"]')].find(t=>visible(t)&&!t.closest('[data-mail-first]')),firstTick=doc().querySelector('[data-mail-first] [data-mail-pick-all="mail-pick"]');
  const label=doc().querySelector('.dw-mail-pick-page > [data-mail-pick-all="mail-pick"]'),said=label&&parseInt(label.parentNode.textContent.match(/\d+/)[0],10);
  listTick.click();
  check(listPicks.length>1&&listPicks.every(p=>p.checked)&&!firstPicks.some(p=>p.checked)&&said===listPicks.length&&bar.querySelector('[data-mail-move-count]').textContent===String(listPicks.length)&&visible(bar)&&!overflow(),
   'The tick of the list: '+said+' said, '+listPicks.filter(p=>p.checked).length+' of '+listPicks.length+' ticked, first matters '+firstPicks.filter(p=>p.checked).length);
  firstTick.click();
  check(firstPicks.length>1&&firstPicks.every(p=>p.checked)&&firstTick.checked&&listTick.checked&&bar.querySelector('[data-mail-move-count]').textContent===String(listPicks.length+firstPicks.length),'The first matters by their own tick');
  firstPicks[0].click();
  check(firstTick.indeterminate&&listTick.checked&&!listTick.indeterminate,'Partly ticked, each tick for its own part');
  firstPicks[0].click();firstTick.click();listTick.click();
  check(![...firstPicks,...listPicks].some(p=>p.checked)&&!visible(bar),'All unticked');
  if(answers){await tabsOpen();chips=[...doc().querySelectorAll('.dw-mail-views__item')];}
  chips[0].focus();
  check(doc().activeElement===chips[0],'Keyboard reaches the numbers');
  const reply=chips.find(a=>a.dataset.mailView==='reply');const number=parseInt(reply.querySelector('strong').textContent,10);
  await load(()=>reply.click(),'reply');
  const views=doc().querySelector('[data-mail-views]').getBoundingClientRect(),chosen=doc().querySelector('.dw-mail-views__item.is-active').getBoundingClientRect();
  check(chosen.left>=views.left-1&&chosen.right<=views.right+1,'The chosen view in its row');
  check(doc().querySelector('.dw-mail-views__item.is-active').dataset.mailView==='reply'&&doc().querySelectorAll('.dw-mail-list tbody tr[data-mail-row]').length===number&&!doc().querySelector('[data-mail-first]'),'Exactly the replies counted');
  await load(()=>doc().querySelector('.dw-mail-views__item[data-mail-view=""]').click(),'all');
  check(doc().querySelector('[data-mail-first]')&&!overflow(),'Back to the start view');
  let widths='';
  if(!small){
   // VM-52: in the first matters of all inboxes (with the column of the processing) the subject keeps at least the width of
   // "Handlungsbedarf" beside a long reason; the columns share the room, the reason does not push the subject together.
   await load(()=>frame.src='/mail/index?actor=4501&tenant=1&locale=LOCALE','all inboxes');
   const cell=n=>doc().querySelector('[data-mail-first] tr[data-mail-row] td.dw-mail-list__'+n).getBoundingClientRect().width,subject=cell('subject'),need=cell('need');
   check(doc().querySelector('[data-mail-first] th.dw-mail-list__work')&&subject>=150&&subject>=need-1,'Subject column '+subject+' px beside '+need+' px');
   widths='; subject '+Math.round(subject)+' px beside '+Math.round(need)+' px';
   await load(()=>frame.src='/mail/index?mailbox=SALES&actor=4501&tenant=1&locale=LOCALE','start');
  }
  // Block 8 (b): the need leads with the next step and its day, side by side while they fit, the step in the colour and weight
  // of the text, the source "KI" small and muted; why follows muted below. The summary keeps one line until it is opened, by
  // keyboard too, a full line to tap on a phone; "Offen" in the work column is quiet text, a request taken on keeps its badge.
  await load(()=>frame.src='/mail/index?view=open&actor=4501&tenant=1&locale=LOCALE','need');
  const paint=value=>{const probe=doc().body.appendChild(doc().createElement('span'));probe.style.color=value;const color=getComputedStyle(probe).color;probe.remove();return color};
  const ink=paint('var(--dw-color-text)'),muted=paint('var(--dw-color-text-muted)'),css=el=>getComputedStyle(el),box=el=>el.getBoundingClientRect();
  const reasons=[...doc().querySelectorAll('td.dw-mail-list__need .dw-mail-reason')],part=(r,name)=>r.querySelector(':scope > .dw-mail-reason__'+name);
  const leads=reasons.map(r=>part(r,'lead')).filter(Boolean),whys=reasons.map(r=>part(r,'why')).filter(Boolean),both=reasons.filter(r=>part(r,'lead')&&part(r,'why'));
  check(leads.length>=4&&both.length>=1&&reasons.every(r=>[...r.children].every(c=>c.matches('.dw-mail-reason__lead, .dw-mail-reason__why'))),'The need in its two parts: '+leads.length+' leads, '+whys.length+' whys');
  check(both.every(r=>box(part(r,'why')).top>=box(part(r,'lead')).bottom-1)&&whys.every(w=>css(w).display==='block'&&css(w).color===muted),'Why muted below the lead');
  const wraps=leads.filter(lead=>{const parts=[...lead.children].map(box),gap=parseFloat(css(lead).columnGap)||0;return parts.some((b,i)=>i&&b.top>parts[i-1].top+1&&parts[i-1].right+gap+b.width<=box(lead).right+1)});
  const pairs=leads.filter(lead=>lead.children.length>=2);
  check(leads.every(l=>css(l).display==='flex')&&!wraps.length&&pairs.length,'The lead on one line while it fits: '+wraps.map(l=>l.textContent).join(' | ')
   +' / '+pairs.map(l=>[...l.children].map(c=>Math.round(box(c).width)).join('+')+' of '+Math.round(box(l).width)).join(' | '));
  const steps=[...doc().querySelectorAll('.dw-mail-reason__lead > .dw-mail-reason__step')],sources=[...doc().querySelectorAll('td.dw-mail-list__need .dw-mail-reason__src')];
  check(steps.length>=2&&steps.every(s=>parseInt(css(s).fontWeight,10)>=600&&css(s).color===ink),'The step bold in the colour of the text: '+steps.map(s=>css(s).fontWeight+' '+css(s).color));
  check(sources.length>=2&&sources.every(s=>parseFloat(css(s).fontSize)<parseFloat(css(s.parentNode).fontSize)&&css(s).color===muted),'"KI" small and muted where it stands');
  const about=doc().querySelector('tr[data-mail-row="REPLY"] details.dw-mail-about'),line=about&&about.querySelector(':scope > summary.dw-mail-about__line');
  check(line&&!about.open&&css(line).whiteSpace==='nowrap'&&css(line).textOverflow==='ellipsis'&&line.scrollWidth>line.clientWidth+1,'The summary closed to one cut line');
  const closed=box(line).height;
  check(!small||closed>=24,'The summary a line to tap: '+Math.round(closed)+' px');
  line.focus();
  check(doc().activeElement===line&&line.matches(':focus-visible')&&css(line).outlineStyle!=='none','Keyboard reaches the summary');
  const here=frame.contentWindow.location.href;
  line.click();
  check(about.open&&box(line).height>closed*1.5&&!overflow()&&frame.contentWindow.location.href===here,'Opened it shows the whole summary: '+Math.round(closed)+' → '+Math.round(box(line).height)+' px');
  line.click();
  check(!about.open&&Math.abs(box(line).height-closed)<=1,'And closes to its line again');
  const quiet=[...doc().querySelectorAll('td.dw-mail-list__work .dw-mail-state--open')];
  check(quiet.length>=1&&quiet.every(s=>css(s).backgroundColor==='rgba(0, 0, 0, 0)'&&parseFloat(css(s).paddingLeft)===0&&css(s).color===muted&&parseInt(css(s).fontWeight,10)<600),'"Offen" as quiet text: '+quiet.length);
  const taken=quiet[0].parentNode.appendChild(doc().createElement('span'));taken.className='dw-mail-state dw-mail-state--progress';taken.textContent='x';
  const badge=css(taken).backgroundColor!=='rgba(0, 0, 0, 0)'&&parseInt(css(taken).fontWeight,10)>=600;taken.remove();
  check(badge&&!overflow(),'A request taken on keeps its badge');
  await load(()=>frame.src='/mail/index?mailbox=SALES&actor=4501&tenant=1&locale=LOCALE','start');
  // The longer preview: on focus without moving the list, Escape closes it; "Mehr" opens it in the row (touch).
  const peek=doc().getElementById('mail-peek-LONG'),row=peek.closest('tr'),link=row.querySelector('.dw-mail-list__subject > a'),next=row.nextElementSibling;
  const gap=()=>next.getBoundingClientRect().top-row.getBoundingClientRect().top,top=gap(),address=frame.contentWindow.location.href;
  check(peek.hidden&&row.querySelectorAll('[data-mail-act]').length===3&&[...row.querySelectorAll('[data-mail-act]')].every(b=>visible(b)&&b.getBoundingClientRect().height>=(small?44:36)),'Preview closed, the actions visible');
  link.focus();
  check(!peek.hidden,'The preview on focus');
  check(getComputedStyle(peek).position==='absolute'&&gap()===top&&!peek.textContent.includes('Zitat'),'The list stays');
  doc().dispatchEvent(new KeyboardEvent('keydown',{key:'Escape',bubbles:true}));
  check(peek.hidden&&doc().activeElement===link,'Escape closes it');
  const more=row.querySelector('.dw-mail-preview__more');
  check(visible(more)&&more.getAttribute('aria-expanded')==='false','"Mehr" for touch');
  more.click();
  check(!peek.hidden&&peek.classList.contains('is-inline')&&more.getAttribute('aria-expanded')==='true','Opened in the row');
  more.click();
  check(peek.hidden&&frame.contentWindow.location.href===address,'Closed again; the message was not opened');
  result.textContent='PASS: numbers, first matters, bar on a tick, keyboard, one number and back, need led by step and day, summary on a line, quiet "Offen", preview on focus and with "Mehr"; first message at '+start+' px (start), '+open+' px (open)'+(small?'; ticks and AI filters in "Weitere Filter", the chosen view in its row':widths);
 } catch (error) { result.textContent='FAIL after '+step+': '+error.message; }
})();
'''
# A summary longer than a line, to fold (Block 8 (b)); the column holds 300 characters.
php(f"$db->update('mailai', ['summary' => '{'Technik West fragt, ob die Geräte nächste Woche abgeholt werden können, und bittet um einen Termin mit Uhrzeit und Ansprechpartner vor Ort. ' * 2}'], ['mailmessageid = ?' => {ids['reply']}]); echo 1;")
texts = {'de_DE': {'first': 'Zuerst bearbeiten'}, 'en_US': {'first': 'Do first'}}
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']


# Tall enough at 1280 to show the first matters and the rows below them with their kinds (VM-131).
def shoot(name, path, width, height=None):
    target = shots/f'{name}-{width}.png'
    subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{height or (2000 if width > 500 else 2400)}', '--screenshot='+str(target),
                               '--user-data-dir='+str(work/f'chromium-start-shot-{width}'), address+path], capture_output=True, timeout=60)
    check(target.stat().st_size > 5000, 'Screenshot ' + target.name)


english = Session(4501, locale='en_US').get('/mail/index')[1]
check('Do first' in english and 'More messages' in english and 'data-mail-view="reply">Reply needed' in english and 'data-mail-view="response">Check for a response' in english and ' Unanswered</label>' in english and ' Not assigned</label>' in english, 'English')
check('1 more in this conversation' in Session(4501, locale='en_US').get(f'/mail/index?mailbox={sales}&q=Wartungsvertrag')[1], 'English conversation hint')
for locale, text in texts.items():
    for width in [1280, 390]:
        lang = locale[:2]
        q = f'actor=4501&tenant=1&locale={locale}'
        shoot(f'start-all-{lang}', f'/mail/index?{q}', width)
        shoot(f'start-mailbox-{lang}', f'/mail/index?mailbox={sales}&{q}', width)
        shoot(f'start-open-{lang}', f'/mail/index?view=open&{q}', width)
        shoot(f'start-reply-{lang}', f'/mail/index?view=open&rank=reply&{q}', width)
        shoot(f'start-response-{lang}', f'/mail/index?view=open&rank=response&{q}', width)
        shoot(f'start-days-{lang}', f'/mail/index?mailbox={sales}&unanswered=1&{q}', width)
        # The preview hidden for a code and the visible text of HTML source sent as plain text.
        shoot(f'start-preview-code-{lang}', f'/mail/index?mailbox={sales}&q=Liefertermin&{q}', width)
        shoot(f'start-preview-html-{lang}', f'/mail/index?mailbox={sales}&q=Verdichter&{q}', width)
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:900px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>'
                                         % (width, script.replace('LOCALE', locale).replace('SALES', str(sales)).replace('LONG', str(ids['long'])).replace('REPLY', str(ids['reply'])).replace('TEXT', json.dumps(text, ensure_ascii=False))))
        browser = subprocess.run(chromium + ['--virtual-time-budget=60000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-start-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=180)
        match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
        check(match and match.group(1).startswith('PASS:'), f'Browser {locale} {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
        print(f'{locale} {width}px: {match.group(1)}')
check(reads() == before, 'The browser runs changed no read state')
php(f"$db->query('DELETE FROM mailaiaccess WHERE clientid = 1'); foreach (json_decode(base64_decode('{base64.b64encode(json.dumps(access).encode()).decode()}'), true) as $row) $db->insert('mailaiaccess', $row);"
    " $db->query(\"UPDATE mailbox SET aimode = 'off' WHERE address LIKE '%@startflow.test'\"); echo 'null';")
print(f'PASS: {checks} start view flow checks; screenshots in {shots}')
