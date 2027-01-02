"""At a glance (block 8, acceptance target 8) over loopback HTTP with the real ACL and CSRF plugins: the start view answers
ten questions above its controls (today, urgent, next deadline / reply, call back, internal / waiting, information, tidy up,
done) over every mailbox the user sees, also with one mailbox open, each with its number as Mail_Model_Inbox::glance()
counts it, a link to its list and its first entries linked to their messages; work the AI did not check yet is named apart.
Only on the start view: not on another view, a search or a later page. A reader sees their mailboxes only, another tenant
nothing, a user without open mail ten empty questions in place. German and English. No model is called, nothing is sent."""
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
ORDER = ['today', 'important', 'deadline', 'reply', 'callback', 'internal', 'waiting', 'info', 'tidy', 'done']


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


# 3991 owns "Büro A" and works in the shared "Team A", which 3993 reads; 3996 owns "Büro Leer" without open mail; 3995 belongs
# to tenant 2. One message per question, some in the team mailbox, one team request the AI did not check yet.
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
$access = (bool)$db->fetchOne('SELECT 1 FROM mailaiaccess WHERE clientid = 1');
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 50, ?, ?, ?, 4)'
	. ' ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = 50, credential = COALESCE(credential, VALUES(credential)), modified = VALUES(modified)',
	[DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'fake-glance-' . bin2hex(random_bytes(12))), $now, $now]);
foreach ([3991 => 1, 3993 => 1, 3995 => 2, 3996 => 1] as $user => $client) {
	$row('user', ['id' => $user, 'name' => 'Person ' . $user, 'email' => "person$user@firma.test", 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
	$row('permission', ['userid' => $user, 'clientid' => $client, 'deleted' => 0, 'contacts' => json_encode(['contact' => ['view']])]);
}
$mailbox = static function (string $name, string $address, string $type, ?int $owner, array $members) use ($db, $now): int {
	$db->insert('mailbox', ['clientid' => 1, 'name' => $name, 'address' => $address, 'type' => $type, 'owneruserid' => $owner, 'aimode' => 'manual', 'created' => $now,
		'imaphost' => 'mail.test', 'imapport' => 993, 'imapsecurity' => 'tls', 'imapuser' => $address, 'syncenabled' => 1, 'syncstatus' => 'ok', 'lastsuccess' => $now, 'foldersync' => $now]);
	$box = (int)$db->lastInsertId();
	foreach ($members as $user => $canWork) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => $user, 'canwork' => $canWork, 'created' => $now]);
	$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $box, 'name' => 'INBOX', 'role' => 'inbox', 'pathdelimiter' => '/', 'uidvalidity' => 7, 'uidnext' => 900, 'servercount' => 20, 'pendingcount' => 0,
		'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
	if ($owner) $db->insert('mailboxlog', ['clientid' => 1, 'mailboxid' => $box, 'action' => 'ai_manual', 'actor' => $owner, 'created' => $now]);
	return $box;
};
$own = $mailbox('Büro A', 'buero-a@firma.test', 'personal', 3991, [3991 => 0]);
$team = $mailbox('Team A', 'team-a@firma.test', 'shared', null, [3991 => 1, 3993 => 0]);
$empty = $mailbox('Büro Leer', 'buero-leer@firma.test', 'personal', 3996, [3996 => 0]);
$ids = [];
$uid = 0;
// A message with a synthetic AI row ($ai, null: none), the matter people decided ($follow), its mark and whether it was read.
$add = static function (int $box, string $key, string $subject, int $hours, ?array $ai = [], ?array $follow = null, ?string $mark = null, bool $seen = false, string $bulk = '') use ($db, $now, &$ids, &$uid): int {
	$uid++;
	$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => $box, 'sourcekey' => hash('sha256', 'glance' . $uid), 'source' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => $uid,
		'messageid' => "glance-$uid@kunde-a.test", 'subject' => $subject, 'fromname' => 'Kunde ' . chr(64 + $uid), 'fromaddress' => "kunde$uid@kunde-a.test",
		'recipients' => json_encode([['name' => '', 'address' => 'buero-a@firma.test']]), 'bodytext' => "Guten Tag,\n$subject.", 'searchtext' => $subject,
		'receivedutc' => gmdate('Y-m-d H:i:s', time() - $hours * 3600), 'seenatimport' => $seen ? 1 : 0, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/glance/' . $uid, 'rawsize' => 1,
		'rawsha256' => hash('sha256', 'glance raw' . $uid), 'bulkkind' => $bulk, 'mark' => $mark, 'created' => $now]);
	$message = (int)$db->lastInsertId();
	if ($ai !== null) $db->insert('mailai', $ai + ['clientid' => 1, 'mailboxid' => $box, 'mailmessageid' => $message, 'rawsha256' => hash('sha256', 'glance raw' . $uid), 'origin' => 'manual', 'requestedby' => 3991,
		'state' => 'done', 'category' => 'Service', 'priority' => 'normal', 'reply' => 'ja', 'summary' => 'Zusammenfassung', 'created' => $now, 'requested' => $now, 'finished' => $now, 'checked' => $now]);
	if ($follow !== null) $db->insert('mailfollow', $follow + ['clientid' => 1, 'mailboxid' => $box, 'mailmessageid' => $message, 'userid' => 0, 'changedby' => 3991, 'changed' => $now]);
	return $ids[$key] = $message;
};
$berlin = new DateTimeZone('Europe/Berlin');
$day = static fn(string $at) => (new DateTimeImmutable($at, $berlin))->format('Y-m-d');
$add($own, 'today', 'Prüfprotokoll heute', 3, [], ['deadlineset' => 1, 'deadline' => $day('today')]);
$add($team, 'overdue', 'Unterlagen seit gestern fällig', 30, [], ['deadlineset' => 1, 'deadline' => $day('yesterday')]);
$add($own, 'urgent', 'Kühlzelle ausgefallen', 2, ['priority' => 'dringend', 'reply' => 'nein']);
$add($own, 'later', 'Ersatzteile bis Freitag', 5, ['reply' => 'nein', 'replykind' => 'handlung', 'deadline' => 'in drei Tagen', 'duedate' => $day('+3 days')]);
$add($own, 'latest', 'Vertrag bis nächste Woche', 6, ['reply' => 'nein', 'replykind' => 'handlung', 'deadline' => 'in fünf Tagen', 'duedate' => $day('+5 days')]);
$add($own, 'reply', 'Frage zum Angebot', 4);
$add($own, 'callback', 'Bitte um Rückruf', 7, ['replykind' => 'rueckruf']);
$add($team, 'internal', 'Lager prüfen', 8, ['reply' => 'nein'], ['need' => 'internal']);
$add($team, 'unchecked', 'Neue Anfrage ohne Prüfung', 1, null);
$add($own, 'waiting', 'Freigabe Zeichnung', 9, [], ['need' => 'waiting', 'waitingon' => 'customer']);
$add($own, 'info', 'Preisliste zur Kenntnis', 20, ['category' => 'Sonstiges', 'reply' => 'nein'], null, null, true);
$add($own, 'news', 'Newsletter Januar', 22, ['category' => 'Werbung', 'reply' => 'nein'], null, null, true, 'list');
$add($own, 'done', 'Danke für die Lieferung', 24, ['category' => 'Sonstiges', 'reply' => 'nein'], null, 'done', true);
$add($team, 'teamreply', 'Anfrage Team', 10);
// A known contact waiting for an answer for more than a working day, without an AI result: "Rückmeldung prüfen".
$contact = $row('contact', ['catid' => 0, 'clientid' => 1, 'contactid' => 93991, 'name1' => 'Rückmeldung Kunde GmbH', 'deleted' => 0]);
$row('email', ['module' => 'contacts', 'controller' => 'contact', 'parentid' => $contact, 'email' => 'kunde@rueckmeldung-a.test', 'password' => 'fixture', 'clientid' => 1, 'deleted' => 0]);
$db->update('mailmessage', ['fromaddress' => 'kunde@rueckmeldung-a.test'], ['id = ?' => $add($own, 'response', 'Stand der Bestellung', 200, null, null, null, true)]);
$answers = static function (int $user, int $client = 1) use ($berlin): array { mailActor($user, $client); return (new Mail_Model_Inbox())->start(null, null, Mail_Model_Inbox::filter([]), $berlin)['answers']; };
echo json_encode(['own' => $own, 'team' => $team, 'empty' => $empty, 'contact' => $contact, 'ids' => $ids, 'access' => $access, 'owner' => $answers(3991), 'reader' => $answers(3993), 'nobody' => $answers(3996),
	'foreign' => $answers(3995, 2), 'deadline' => $day('+3 days')]);
''')
ids, own, team = seed['ids'], seed['own'], seed['team']


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Session:
    def __init__(self, actor, tenant=1, locale='de_DE'):
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.entry = f'actor={actor}&tenant={tenant}&locale={locale}'

    def get(self, path):
        request = urllib.request.Request(address + path + ('&' if '?' in path else '?') + self.entry)
        try:
            response = self.opener.open(request, timeout=60)
        except urllib.error.HTTPError as error:
            response = error
        return response.status, response.read().decode()


def block(body):
    """The answer block as the page shows it: per question its number, emptiness, link, label, day and entries."""
    found = re.search(r'<section class="dw-mail-answers" data-mail-answers[^>]*>(.*?)</section>', body, re.S)
    if not found:
        return None
    inner = found.group(1)
    items = {}
    for name, attributes, content in re.findall(r'<li class="dw-mail-answers__item" data-mail-answer="([a-z]+)"([^>]*)>(.*?)</li>\s*(?=<li class="dw-mail-answers__item"|</ul>)', inner, re.S):
        link = re.search(r'<a class="dw-mail-answers__link" href="([^"]*)"><span class="dw-mail-answers__label">([^<]*)</span>', content)
        items[name] = {'count': int(re.search(r'data-mail-answer-count="(\d+)"', attributes).group(1)), 'empty': 'data-mail-answer-empty' in attributes,
                       'href': markup.unescape(link.group(1)) if link else None, 'label': markup.unescape(link.group(2)) if link else None,
                       'shown': (re.search(r'<strong class="dw-mail-answers__count">(\d+)</strong>', content) or [None, None])[1],
                       'day': (re.search(r'<time class="dw-mail-answers__when" datetime="([0-9-]+)">', content) or [None, None])[1],
                       'entries': [int(n) for n in re.findall(r'<a class="dw-mail-answers__first" href="[^"]*/mail/index/message/id/(\d+)"', content)],
                       'more': {rank: {'href': markup.unescape(href), 'count': int(count), 'label': markup.unescape(label), 'shown': shown}
                                for href, rank, count, label, shown in re.findall(r'<a class="dw-mail-answers__more" href="([^"]*)" data-mail-answers-more="([a-z]+)" data-mail-answers-more-count="(\d+)">([^<]*) <strong class="dw-mail-answers__count">(\d+)</strong></a>', content)}}
    unchecked = re.search(r'data-mail-answers-unchecked="(\d+)"', inner)
    title = re.search(r'<h2 class="dw-mail-answers__title"[^>]*><a class="dw-mail-answers__all" href="([^"]*)" data-mail-answers-open="(\d+)">([^<]*)<span class="dw-mail-answers__open">([^<]*)</span></a>', inner)
    return {'order': re.findall(r'data-mail-answer="([a-z]+)"', inner), 'items': items, 'unchecked': int(unchecked.group(1)) if unchecked else 0,
            'title': markup.unescape(title.group(3)).strip() if title else '', 'scope': 'dw-mail-answers__scope' in inner, 'before': body.find('data-mail-answers') < body.find('data-mail-views'),
            'all': {'href': markup.unescape(title.group(1)), 'count': int(title.group(2)), 'text': markup.unescape(title.group(4))} if title else None,
            'more': {rank: (name, way) for name, item in items.items() for rank, way in item['more'].items()}}


def agrees(shown, model, who):
    """The page shows exactly what the model counts (Mail_Model_Inbox::glance())."""
    for name in ORDER:
        item, expected = shown['items'][name], model['questions'][name]
        check(item['count'] == expected['count'] and item['entries'] == [entry['id'] for entry in expected['entries']] and item['empty'] == (expected['count'] == 0 if name != 'deadline' else expected['day'] is None)
              and (item['day'] == expected['day'] if name == 'deadline' else item['shown'] == str(expected['count'])), f'{who}: {name} as counted: {item} against {expected}')
    check(shown['unchecked'] == model['unchecked'], f'{who}: unchecked apart: {shown["unchecked"]} against {model["unchecked"]}')
    # The ways of the tabs the phone start view shows in the block: the title to all open, responses and those to check
    # in the cell nearest to them, each only with one at least.
    check(shown['all'] is not None and shown['all']['count'] == model['open'] and shown['all']['text'].endswith(f' {model["open"]} ' + ('offen' if shown['title'] == 'Auf einen Blick' else 'open'))
          and dict(urllib.parse.parse_qsl(urllib.parse.urlparse(shown['all']['href']).query)) == {'all': '1', 'view': 'open'}, f'{who}: the title leads to all open: {shown["all"]} against {model["open"]}')
    for rank, cell in [('response', 'reply'), ('check', 'important')]:
        way = shown['more'].get(rank)
        check((way is None) if model[rank] == 0 else (way is not None and way[0] == cell and way[1]['count'] == model[rank] and way[1]['shown'] == str(model[rank])
              and dict(urllib.parse.parse_qsl(urllib.parse.urlparse(way[1]['href']).query)) == {'all': '1', 'view': 'open', 'rank': rank}), f'{who}: {rank} one tap away with {model[rank]}: {way}')


def tabs(body):
    """The numbers of the tabs of a page, by their name."""
    return {name: int(number) for name, number in re.findall(r'data-mail-view="([a-z]*)">[^<]*<strong class="dw-mail-views__count">(\d+)</strong>', body)}


owner = Session(3991)
status, body = owner.get('/mail/index?all=1')
shown = block(body)
check(status == 200 and shown is not None and shown['order'] == ORDER and shown['before'] and shown['title'] == 'Auf einen Blick' and not shown['scope'], f'The ten questions before the controls: {status} {shown and shown["order"]}')
agrees(shown, seed['owner'], 'All mailboxes')
q = seed['owner']['questions']
first = lambda name: [entry['id'] for entry in q[name]['entries']]
check(q['today']['count'] == 2 and set(first('today')) == {ids['today'], ids['overdue']} and first('important') == [ids['urgent']] and first('callback') == [ids['callback']]
      and ids['reply'] in first('reply') and ids['teamreply'] in first('reply') and ids['callback'] not in first('reply') and first('waiting') == [ids['waiting']]
      and q['deadline']['day'] == seed['deadline'] and first('deadline')[:2] == [ids['later'], ids['latest']] and first('info') == [ids['info']] and first('tidy') == [ids['news']] and first('done') == [ids['done']],
      f'Each question names its messages: {json.dumps({name: first(name) for name in ORDER})}')
check(ids['unchecked'] not in sum((first(name) for name in ORDER), []) and (seed['owner']['unchecked'] == 1) == (q['internal']['count'] == 1), f'Work the AI did not check is named apart only: {seed["owner"]["unchecked"]} {q["internal"]}')
links = {name: dict(urllib.parse.parse_qsl(urllib.parse.urlparse(shown['items'][name]['href']).query)) for name in ORDER}
check(links['today'] == {'all': '1', 'view': 'open', 'rank': 'due'} and links['important']['rank'] == 'urgent' and links['reply']['rank'] == 'reply' and links['internal']['rank'] == 'work'
      and links['waiting']['rank'] == 'waiting' and links['tidy'] == {'all': '1', 'view': 'tidy'} and links['info'] == {'all': '1'}, f'Each question links to its list over all mailboxes: {links}')
# The three ways carry the numbers of their tabs on the open view of all inboxes.
listed = tabs(owner.get('/mail/index?all=1&view=open')[1])
check(seed['owner']['open'] == listed['open'] and seed['owner']['response'] == listed.get('response', 0) == 1 and seed['owner']['check'] == listed.get('check', 0) and seed['owner']['check'] > 0,
      f'All open, responses and those to check as their tabs: {[seed["owner"][key] for key in ["open", "response", "check"]]} against {listed}')
check(shown['more']['check'][1]['label'] == 'Zu prüfen' and shown['more']['response'][1]['label'] == 'Rückmeldung prüfen', f'The ways are named as their tabs: {shown["more"]}')
# Every number is that of its list.
for name, rank in [('today', 'due'), ('important', 'urgent'), ('waiting', 'waiting')]:
    listed = re.findall(r'<tr[^>]* data-mail-row="(\d+)"', owner.get(f'/mail/index?all=1&view=open&rank={rank}')[1])
    check(len(listed) == q[name]['count'], f'{name}: the list behind it holds its number: {listed}')
# With one mailbox open: the same answers over all, named as such.
own_view = block(owner.get(f'/mail/index?mailbox={own}')[1])
check(own_view is not None and own_view['scope'], 'With one mailbox open the block says it covers all of them')
agrees(own_view, seed['owner'], 'One mailbox open')
# Only on the start view.
for path in ['/mail/index?all=1&view=open', '/mail/index?all=1&q=Angebot', '/mail/index?all=1&view=tidy']:
    check(block(owner.get(path)[1]) is None, f'No block on {path}')
# English.
english = block(Session(3991, locale='en_US').get('/mail/index?all=1')[1])
check(english['title'] == 'At a glance' and english['items']['callback']['label'] == 'Call back' and english['items']['tidy']['label'] == 'Safe to tidy up' and not re.search(r'MAIL_[A-Z_]+', json.dumps(english)),
      f'English: {english["title"]} {english["items"]["callback"]["label"]}')
# A reader of the team: the team only.
reader = block(Session(3993).get('/mail/index?all=1')[1])
agrees(reader, seed['reader'], 'Reader')
reader_ids = sum((entry for entry in (item['entries'] for item in reader['items'].values())), [])
check(reader_ids and not set(reader_ids) & {ids[key] for key in ['today', 'urgent', 'reply', 'callback', 'waiting', 'info', 'news', 'done', 'later', 'latest']}, f'A reader sees the team only: {reader_ids}')
# Nothing open: ten empty questions in place; another tenant sees none of tenant 1.
nobody = block(Session(3996).get('/mail/index?all=1')[1])
check(nobody['order'] == ORDER and all(item['empty'] and not item['entries'] for item in nobody['items'].values()) and nobody['all']['count'] == 0 and not nobody['more'],
      f'Nothing open: ten empty questions, no way to check: {nobody["items"]} {nobody["all"]}')
foreign = seed['foreign']
check(all(question['count'] == 0 and not question['entries'] for question in foreign['questions'].values()), f'Another tenant: nothing: {foreign}')

php(r'''
$ids = json_decode(base64_decode('IDS'), true);
$db->query('DELETE FROM mailai WHERE mailmessageid IN (' . implode(',', array_map('intval', $ids)) . ')');
$db->query('DELETE FROM mailfollow WHERE mailmessageid IN (' . implode(',', array_map('intval', $ids)) . ')');
$db->query('DELETE FROM mailmessageuser WHERE mailmessageid IN (' . implode(',', array_map('intval', $ids)) . ')');
$db->query('DELETE FROM mailmessage WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')');
foreach ([OWN, TEAM, EMPTY] as $box) { $db->query('DELETE FROM mailfolder WHERE mailboxid = ?', [$box]); $db->query('DELETE FROM mailboxlog WHERE mailboxid = ?', [$box]); $db->query('DELETE FROM mailboxuser WHERE mailboxid = ?', [$box]); $db->query('DELETE FROM mailbox WHERE id = ?', [$box]); }
$db->query("DELETE FROM email WHERE module = 'contacts' AND parentid = ?", [CONTACT]);
$db->query('DELETE FROM contact WHERE id = ?', [CONTACT]);
$db->query('DELETE FROM permission WHERE userid IN (3991, 3993, 3995, 3996)');
$db->query('DELETE FROM user WHERE id IN (3991, 3993, 3995, 3996)');
if (!ACCESS) $db->query('DELETE FROM mailaiaccess WHERE clientid = 1');
echo 'null';
'''.replace('IDS', __import__('base64').b64encode(json.dumps(list(ids.values())).encode()).decode()).replace('OWN', str(own)).replace('TEAM', str(team)).replace('EMPTY', str(seed['empty'])).replace('CONTACT', str(seed['contact'])).replace('ACCESS', 'true' if seed['access'] else 'false'))
print(f'PASS: {checks} at-a-glance checks (ten questions, numbers as counted, links, entries, one mailbox open, start view only, English, reader, nothing open, other tenant)')
