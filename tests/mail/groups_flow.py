"""Tidying up (Posteingang, Arbeitspaket 3; Aufräumen M-01) over loopback HTTP with the real ACL and CSRF plugins and the
synthetic IMAP server, then headless Chromium in German and English at 1280/390 px with screenshots: the start view lists
every message to tidy up once, one by one, with its kind, "Behalten", its tick and one way out, before the further messages
(never a second time there); ticked rows move together, "Behalten" takes one out with one click and back. The tidy view
lists them all and offers the groups (sender, number, examples, "Beide anzeigen") on demand. One click moves exactly the
messages of the group the page counted, in its mailbox: a request of the same sender, a later arrival of the group and a
ticked other message stay; one click on "Rückgängig machen" brings them back. "Alle behalten" keeps exactly the messages
of the group the page counted (also for an editor without the move permission) and is undone with one click. A changed selection moves nothing, a member
without the move permission sees no action, and refused requests (GET, no token, member without the right, other
tenant) request or mark nothing. No model is called."""
from pathlib import Path
import base64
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
    result = subprocess.run(['php'], input='<?php require ' + json.dumps(str(root/'tests/mail/bootstrap.php')) + '; require ' + json.dumps(str(root/'tests/mail/imap_helpers.php'))
                            + '; $db = Mail_Model_Database::adapter(); ' + code, capture_output=True, text=True, env=dict(os.environ, DEWAWI_MAIL_TEST=str(work)), timeout=120)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)
    return json.loads(result.stdout or 'null')


# 2501 owns "Rundbriefe" (8 messages on the synthetic server): two newsletters of "Technik aktuell", two of "Messeforum",
# a real request of the same sender as the first group and three other messages. In the shared "Team" 2502 may work but
# not move; 2503 belongs to tenant 2.
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
imapControl(['op' => 'configure', 'listener' => 'main', 'flags' => ['move' => true]]);
foreach ([2501 => 1, 2502 => 1, 2503 => 2] as $user => $client) $db->insert('user', ['id' => $user, 'name' => 'Person ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$mailbox = static function (string $account, string $name, string $type, ?int $owner, array $members) use ($db, $now, $fixture): int {
	$db->insert('mailbox', ['clientid' => 1, 'name' => $name, 'address' => $account . '@mail.test', 'type' => $type, 'owneruserid' => $owner, 'created' => $now, 'imaphost' => 'mail.test',
		'imapport' => $fixture['ports']['main'], 'imapsecurity' => 'tls', 'imapuser' => $fixture['accounts'][$account]['user'], 'credentialsource' => 'imap', 'syncenabled' => 1]);
	$box = (int)$db->lastInsertId();
	$db->update('mailbox', DEEC_Mail_Credentials::encrypt($db, 1, $box, $fixture['accounts'][$account]['password']), ['id = ?' => $box]);
	$row = $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$box]);
	$db->update('mailbox', ['authfingerprint' => Mail_Service_Account::fingerprint($row, 'imap', Mail_Service_Account::own($row))], ['id = ?' => $box]);
	foreach ($members as $user => [$canWork, $canMove]) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => $user, 'canwork' => $canWork, 'canmove' => $canMove, 'created' => $now]);
	imapControl(['op' => 'folders', 'mailbox' => $account, 'folders' => [['name' => 'INBOX'], ['name' => 'Sent', 'attributes' => ['\\Sent']], ['name' => 'Archive', 'attributes' => ['\\Archive']],
		['name' => 'Junk', 'attributes' => ['\\Junk']], ['name' => 'Trash', 'attributes' => ['\\Trash']]]]);
	for ($run = 0; $run < 10; $run++) {
		$db->update('mailbox', ['syncrequested' => gmdate('Y-m-d H:i:s'), 'nextattempt' => null], ['id = ?' => $box]);
		if ((new Mail_Service_Sync($db))->run(1, $box, microtime(true) + 60)['status'] === 'ok') break;
	}
	return $box;
};
imapControl(['op' => 'generate', 'mailbox' => 'groupflow', 'prefix' => 'Rundbriefe', 'count' => 8]);
imapControl(['op' => 'generate', 'mailbox' => 'groupflowshared', 'prefix' => 'Team', 'count' => 2]);
$own = $mailbox('groupflow', 'Rundbriefe', 'personal', 2501, [2501 => [0, 0]]);
$team = $mailbox('groupflowshared', 'Team', 'shared', null, [2502 => [1, 0]]);
$ids = array_map('intval', $db->fetchCol('SELECT id FROM mailmessage WHERE mailboxid = ? ORDER BY id', [$own]));
$teamids = array_map('intval', $db->fetchCol('SELECT id FROM mailmessage WHERE mailboxid = ? ORDER BY id', [$team]));
$letter = static function (int $id, string $name, string $address, string $list, string $subject) use ($db): void {
	$db->update('mailmessage', ['fromname' => $name, 'fromaddress' => $address, 'bulkkind' => 'list', 'bulkkey' => hash('sha256', 'list:' . $list), 'subject' => $subject, 'seenatimport' => 1], ['id = ?' => $id]);
};
$letter($ids[0], 'Technik aktuell', 'news@technik-aktuell.test', 'technik', 'Winterausgabe');
$letter($ids[1], 'Technik aktuell', 'news@technik-aktuell.test', 'technik', 'Messekalender');
$letter($ids[2], 'Messeforum', 'news@messeforum.test', 'messe', 'Neuheiten im Dezember');
$letter($ids[3], 'Messeforum', 'news@messeforum.test', 'messe', 'Aussteller gesucht');
$db->update('mailmessage', ['fromname' => 'Technik aktuell', 'fromaddress' => 'news@technik-aktuell.test', 'subject' => 'Anfrage Standfläche', 'bulkkind' => null], ['id = ?' => $ids[4]]);
foreach ($teamids as $index => $id) $letter($id, 'Lieferant', 'info@lieferant.test', 'lieferant', 'Lieferant ' . $index);
// Three earlier issues of each list read within 30 days (since deleted on the server): routine series, which go with "all"
// (VM-63).
$earlier = 0;
foreach ([[$own, 'Technik aktuell', 'news@technik-aktuell.test', 'technik'], [$own, 'Messeforum', 'news@messeforum.test', 'messe'], [$team, 'Lieferant', 'info@lieferant.test', 'lieferant']] as [$box, $name, $address, $list])
	for ($i = 1; $i <= 3; $i++) {
		$earlier++;
		$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => $box, 'sourcekey' => hash('sha256', 'groupflow earlier ' . $earlier), 'source' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 1, 'uid' => 900000 + $earlier,
			'messageid' => "groupflow-earlier-$earlier@mail.test", 'subject' => "$name früher $i", 'fromname' => $name, 'fromaddress' => $address, 'bulkkind' => 'list', 'bulkkey' => hash('sha256', 'list:' . $list),
			'receivedutc' => gmdate('Y-m-d H:i:s', time() - (240 + $i) * 3600), 'seenatimport' => 1, 'serverremoved' => gmdate('Y-m-d H:i:s', time() - 200 * 3600), 'parsestatus' => 'complete',
			'rawpath' => 'files/mail/groupflow/earlier' . $earlier, 'rawsize' => 1, 'rawsha256' => hash('sha256', 'groupflow earlier raw' . $earlier), 'created' => $now]);
	}
echo json_encode(['own' => $own, 'team' => $team, 'ids' => $ids, 'teamids' => $teamids]);
''')
own, team, ids, teamids = seed['own'], seed['team'], seed['ids'], seed['teamids']
check(len(ids) == 8 and len(teamids) == 2, 'Retrieved from the synthetic server')
group = lambda name: f"{own}.news.{php('echo json_encode(hash(\"sha256\", \"list:' + name + '\"));')}"
technik, messe = group('technik'), group('messe')
located = lambda: php(f"echo json_encode(array_map('intval', $db->fetchPairs('SELECT folder, COUNT(*) FROM mailmessage WHERE mailboxid = {own} AND serverremoved IS NULL GROUP BY folder ORDER BY folder')));")
where = lambda *messages: php(f"echo json_encode(array_map('strval', $db->fetchCol('SELECT folder FROM mailmessage WHERE id IN ({','.join(map(str, messages))}) ORDER BY id')));")
jobs = lambda: php(f"echo json_encode((int)$db->fetchOne('SELECT COUNT(*) FROM mailmove WHERE mailboxid IN ({own}, {team})'));")
server = lambda folder='INBOX', account='groupflow': php(f"echo json_encode(imapControl(['op' => 'state'])['uids'][{json.dumps(account if folder == 'INBOX' else account + ':' + folder)}] ?? []);")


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

    def post(self, path, fields, token=True, xhr=False):
        fields = list(fields.items()) if isinstance(fields, dict) else list(fields)
        if token:
            fields.append(('_csrf', self.token))
        return self.open(path, urllib.parse.urlencode(fields).encode(), {'Content-Type': 'application/x-www-form-urlencoded'} | ({'X-Requested-With': 'XMLHttpRequest'} if xhr else {}))

    def script(self, path, fields=None, token=True):
        status, body, headers = self.post(path, fields, token, True) if fields is not None else self.open(path, None, {'X-Requested-With': 'XMLHttpRequest'})
        return status, json.loads(body) if 'application/json' in (headers.get('Content-Type') or '') else body


def groups(body):
    """Tidy groups of a page (start card or tidy view): the rows of the page they take along, the hidden fields of their
    form (without the CSRF field), their buttons and the link to the group's list."""
    found = {}
    for tag, gid, rows, html in re.findall(r'<(li|tr) (?:class="dw-mail-group" )?data-mail-group="([^"]+)" data-mail-act-item="[^"]+" data-mail-act-rows="([\d,]*)">(.*?)</\1>', body, re.S):
        own_form = re.search(r'<form class="dw-mail-acts__form"[^>]*data-mail-act-form.*?</form>', html, re.S)
        keep_form = re.search(r'<form class="dw-mail-acts__form"[^>]*action="[^"]*/keepgroup".*?</form>', html, re.S)
        found[gid] = {'card': tag == 'li', 'rows': [int(v) for v in rows.split(',') if v], 'text': re.sub(r'<[^>]+>', ' ', html),
                      'fields': {k: v for k, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', own_form.group(0)) if k != '_csrf'} if own_form else None,
                      'keep': {k: v for k, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', keep_form.group(0)) if k != '_csrf'} if keep_form else None,
                      'keeplabel': re.findall(r'data-mail-keep-group>([^<]+)</button>', html),
                      'buttons': re.findall(r'name="target" value="([a-z]+)"[^>]*>([^<]+)</button>', html), 'show': re.findall(r'data-mail-act-focus>([^<]+)</a>', html)}
    return found


owner, member, foreign = Session(2501), Session(2502), Session(2503, tenant=2)
location = lambda answer: answer[2].get('Location') or ''
query = lambda url: urllib.parse.parse_qs(urllib.parse.urlparse(url).query)

def tidied(body):
    """The start view's messages to tidy up: their rows (id: html) and the hidden fields of their pick form."""
    match = re.search(r'<section class="dw-mail-groups"[^>]*data-mail-groups>(.*?)</section>', body, re.S)
    html = match.group(1) if match else ''
    rows = dict((int(i), r) for r, i in re.findall(r'(<tr [^>]*data-mail-row="(\d+)">.*?</tr>)', html, re.S))
    form = re.search(r'<form class="dw-mail-move" id="mail-pick-tidy".*?</form>', html, re.S)
    return rows, ({k: v for k, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', form.group(0)) if k != '_csrf'} if form else None), html


# --- The start view: every message to tidy up once, one by one, before the further messages ---------------------------
status, start, _ = owner.get(f'/mail/index?mailbox={own}')
rows, pick, html = tidied(start)
listed = [int(v) for v in re.findall(r'data-mail-row="(\d+)"', start)]
check(status == 200 and 'Zum Aufräumen' in start and sorted(rows) == sorted(ids[:4]) and groups(start) == {} and sorted(listed) == sorted(ids) and len(listed) == len(set(listed)),
      f'Start view: the four newsletters one by one, every message once, no group cards: {sorted(rows)} {listed}')
check(start.index('Zum Aufräumen') < start.index('Weitere Nachrichten') < start.index('Anfrage Standfläche') and ids[4] not in rows and 'data-mail-tidy-count>4<' in html and 'Nach Absender gruppiert' in html
      and 'Nachrichten: 8' in start and re.search(r'Weitere Nachrichten <span class="dw-mail-open-count">4</span>', start), 'The request of the same sender among the further messages; the numbers and the way to the groups')
check(all('Behalten' in r and 'Newsletter und Werbung' in r and re.findall(r'data-mail-act="([a-z]+)"', r) == ['trash'] and 'form="mail-pick-tidy"' in r and 'kind=reply' not in r for r in rows.values()),
      'Each with its kind, "Behalten", its tick and one way out, no reply')
check(pick and pick['view'] == 'tidy' and pick['listview'] == 'start' and pick['mailbox'] == str(own) and pick['upto'] == str(max(ids[:4])) and re.fullmatch(r'[0-9a-f]{64}', pick['digest'])
      and sorted(map(int, pick['shown'].split(','))) == sorted(ids[:4]) and 'group' not in pick and 'Alle 4 Nachrichten zum Aufräumen' in html, f'The pick form of the section: {pick}')
english = tidied(Session(2501, locale='en_US').get(f'/mail/index?mailbox={own}')[1])
check('To tidy up' in english[2] and all('Keep' in r and 'Newsletters and advertising' in r for r in english[0].values()) and 'Grouped by sender' in english[2], 'English')
overview = owner.get(f'/mail/index?mailbox={own}&view=tidy')[1]
cards = groups(overview)
card = cards[technik]
check(set(cards) == {technik, messe} and [b[0] for b in card['buttons']] == ['archive', 'junk', 'trash'] and card['fields']['listview'] == 'tidy' and not card['card']
      and '4 Nachrichten zum Aufräumen von 2 Absendern oder Listen' in overview and 'Nach Absender und Liste gruppiert (2)' in overview, 'The tidy view: every message, and the groups with archive, spam and trash on demand')
check('Technik aktuell' in card['text'] and 'Winterausgabe' in card['text'] and 'Messekalender' in card['text'] and card['show'] == ['Beide anzeigen'] and card['buttons'][2] == ('trash', '2 in den Papierkorb')
      and sorted(card['rows']) == sorted(ids[:2]) and ids[4] not in card['rows'] and card['fields']['group'] == technik and card['fields']['everything'] == '1' and card['fields']['upto'] == str(ids[1])
      and card['fields']['mailbox'] == str(own) and re.fullmatch(r'[0-9a-f]{64}', card['fields']['digest']) and re.fullmatch(r'[0-9a-f]{32}', card['fields']['token']),
      f'A group: sender, examples, its newest message and the digest of exactly its messages; the request of the same sender is no part: {card}')
check(sorted(int(v) for v in re.findall(r'data-mail-row="(\d+)"', overview)) == sorted(ids[:4]), 'The tidy view lists the four, not the request')
english = groups(Session(2501, locale='en_US').get(f'/mail/index?mailbox={own}&view=tidy')[1])[technik]
check(english['show'] == ['Show both'] and english['buttons'][1:] == [('junk', '2 to spam'), ('trash', '2 to the trash')], f'English groups: {english}')
teamrows, teampick, _ = tidied(member.get(f'/mail/index?mailbox={team}')[1])
teamview = groups(member.get(f'/mail/index?mailbox={team}&view=tidy')[1])
check(sorted(teamrows) == sorted(teamids) and teampick is None and all('Behalten' in r and 'data-mail-act=' not in r and 'name="pick[]"' not in r for r in teamrows.values()),
      'Without the move permission: the messages with "Behalten" (an editor), no tick, no move')
check(len(teamview) == 1 and all(g['fields'] is None and g['buttons'] == [] and g['show'] and g['keeplabel'] == ['Alle 2 behalten'] for g in teamview.values()),
      'Without the move permission: the group, no move, only keeping it')

# --- Ticked rows of the section, without scripts: exactly those, back to the start view; one click brings them back ---
answer = owner.post('/mail/index/move', list(pick.items()) + [('pick[]', ids[0]), ('pick[]', ids[2]), ('target', 'trash')])
target = location(answer)
check(answer[0] == 302 and query(target).get('moved') and 'view' not in query(target) and query(target).get('mailbox') == [str(own)] and where(*ids[:4]) == ['Trash', 'INBOX', 'Trash', 'INBOX'],
      f'Two ticked: exactly those to the trash, back to the start view: {target}')
undo = re.search(r'name="move" value="(\d+)"><input type="hidden" name="token" value="([0-9a-f]{32})"', owner.get(target.replace(address, ''))[1])
owner.post('/mail/index/moveback', {'move': undo.group(1), 'token': undo.group(2), 'mailbox': own})
check(located() == {'INBOX': 8}, 'Moved back')

# --- "Behalten": one click takes the message out of tidying up, into the further messages; a move of all then changes --
rows, pick, html = tidied(owner.get(f'/mail/index?mailbox={own}')[1])
keepform = [f for f in re.findall(r'<form class="dw-mail-inline dw-mail-row-action".*?</form>', rows[ids[3]], re.S) if 'name="mark" value="keep"' in f]
keep = {k: v for k, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', keepform[0]) if k != '_csrf'}
answer = owner.post('/mail/index/mark', keep)
kept = owner.get(location(answer).replace(address, ''))[1]
check(answer[0] == 302 and keep == {'id': str(ids[3]), 'mark': 'keep', 'mailbox': str(own)} and 'Die Nachricht wird nicht mehr zum Aufräumen vorgeschlagen' in kept, f'Kept with one click: {keep}')
krows = tidied(kept)[0]
klisted = [int(v) for v in re.findall(r'data-mail-row="(\d+)"', kept)]
check(sorted(krows) == sorted(ids[:3]) and ids[3] in klisted and len(klisted) == len(set(klisted)) and 'Behalten aufheben' in kept, f'Out of tidying up, once among the further messages, with a way back: {sorted(krows)}')
status, changed = owner.script('/mail/index/move', dict(pick, everything='1', target='trash'))
check(status == 200 and changed['ok'] is False and changed['state'] == 'changed' and located() == {'INBOX': 8}, f'All of the earlier page meanwhile one kept: nothing moved: {changed}')
php(f"$db->update('mailmessage', ['mark' => null, 'markby' => null, 'marked' => null], ['id = ?' => {ids[3]}]); echo 'null';")

# --- Refused requests request nothing ---------------------------------------------------------------------------------
before = jobs()
teamgroup = list(teamview)[0]
forged = {'mailbox': team, 'view': 'tidy', 'group': teamgroup, 'everything': '1', 'upto': str(teamids[-1]), 'digest': '0' * 64, 'token': 'b' * 32, 'target': 'trash'}
refused = {'GET': owner.get(f'/mail/index/move?mailbox={own}&view=tidy&group={technik}&everything=1&target=trash')[0], 'no token': owner.script('/mail/index/move', dict(card['fields'], target='trash'), token=False)[0],
           'no right': member.script('/mail/index/move', forged)[0], 'other tenant': foreign.script('/mail/index/move', dict(card['fields'], target='trash'))[0],
           'invalid target': owner.script('/mail/index/move', dict(card['fields'], target='delete'))[0],
           'keep GET': owner.get(f'/mail/index/mark?id={ids[0]}&mark=keep&mailbox={own}')[0], 'keep no token': owner.script('/mail/index/mark', {'id': ids[0], 'mark': 'keep'}, token=False)[0],
           'keep other tenant': foreign.script('/mail/index/mark', {'id': ids[0], 'mark': 'keep'})[0], 'keep no member': owner.script('/mail/index/mark', {'id': teamids[0], 'mark': 'keep'})[0]}
marks = php(f"echo json_encode((int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid IN ({own}, {team}) AND mark IS NOT NULL'));")
check(refused == {'GET': 405, 'no token': 403, 'no right': 403, 'other tenant': 404, 'invalid target': 404, 'keep GET': 405, 'keep no token': 403, 'keep other tenant': 404, 'keep no member': 404}
      and jobs() == before and located() == {'INBOX': 8} and marks == 0, f'Refused, nothing requested or marked: {refused}')

# --- One click: exactly the two of the group, a later arrival stays; one click brings them back ------------------------
late = php(f"""$row = $db->fetchRow('SELECT uidvalidity, MAX(uid) AS uid FROM mailmessage WHERE mailboxid = {own} GROUP BY uidvalidity');
$now = gmdate('Y-m-d H:i:s');
$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => {own}, 'sourcekey' => hash('sha256', 'groupflow late'), 'source' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => $row['uidvalidity'], 'uid' => (int)$row['uid'] + 100,
	'subject' => 'Nachzügler', 'fromname' => 'Technik aktuell', 'fromaddress' => 'news@technik-aktuell.test', 'bulkkind' => 'list', 'bulkkey' => hash('sha256', 'list:technik'), 'bodytext' => 'Neu',
	'receivedutc' => $now, 'seenatimport' => 1, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/groupflow/late', 'rawsize' => 1, 'rawsha256' => hash('sha256', 'groupflow late raw'), 'created' => $now]);
echo json_encode((int)$db->lastInsertId());""")
status, result = owner.script('/mail/index/move', dict(card['fields'], target='trash'))
check(status == 200 and result['state'] == 'done' and result['moved'] == 2 and result['message'] == 'Nach „Papierkorb“ verschoben: 2.' and result['back'] and result['counts']['tidy'] == 3,
      f'One click: the two of the group to the trash; the later arrival stays to tidy up: {result}')
check(where(*ids[:2]) == ['Trash', 'Trash'] and where(ids[4], late) == ['INBOX', 'INBOX'] and len(server('Trash')) == 2 and located() == {'INBOX': 7, 'Trash': 2},
      'Exactly those two moved on the server; the request of the same sender and the later arrival stay')
check(owner.script('/mail/index/move', dict(card['fields'], target='trash'))[1]['job'] == result['job'] and len(server('Trash')) == 2, 'Double click: the same request')
status, back = owner.script('/mail/index/moveback', dict({k: v for k, v in card['fields'].items() if k not in ('everything', 'upto', 'digest', 'token', 'listview')}, move=result['back']['move'], token=result['back']['token']))
check(status == 200 and back['state'] == 'done' and back['moved'] == 2 and back['message'] == 'Zurück nach „Posteingang“ verschoben: 2.' and located() == {'INBOX': 9} and server('Trash') == [],
      f'One click on undo: both back: {back}')
php(f"$db->delete('mailmessage', ['id = ?' => {late}]); echo 'null';")

# --- A changed group moves nothing; without scripts back to the view it came from ------------------------------------
cards = groups(owner.get(f'/mail/index?mailbox={own}&view=tidy')[1])
php(f"$db->update('mailmessage', ['mark' => 'important', 'markby' => 2501, 'marked' => gmdate('Y-m-d H:i:s')], ['id = ?' => {ids[3]}]); echo 'null';")
status, changed = owner.script('/mail/index/move', dict(cards[messe]['fields'], target='junk'))
check(status == 200 and changed['ok'] is False and changed['state'] == 'changed' and 'nichts verschoben' in changed['message'] and located() == {'INBOX': 8},
      f'"Doch wichtig" for one of the group meanwhile: nothing moved: {changed}')
php(f"$db->update('mailmessage', ['mark' => null], ['id = ?' => {ids[3]}]); echo 'null';")
cards = groups(owner.get('/mail/index?all=1&view=tidy')[1])
check(cards[technik]['fields'].get('all') == '1' and 'mailbox' not in cards[technik]['fields'], 'All inboxes: the group in its mailbox')
answer = owner.post('/mail/index/move', dict(cards[technik]['fields'], target='junk'))
target = location(answer)
check(answer[0] == 302 and query(target).get('moved') and query(target).get('view') == ['tidy'] and 'group' not in query(target) and query(target).get('all') == ['1'] and where(*ids[:2]) == ['Junk', 'Junk'],
      f'Without scripts: moved, back to the tidy view of all inboxes: {target}')
outcome = owner.get(target.replace(address, ''))[1]
check('Nach „Spam“ verschoben: 2.' in outcome and 'Rückgängig machen' in outcome, 'The outcome with undo')
undo = re.search(r'name="move" value="(\d+)"><input type="hidden" name="token" value="([0-9a-f]{32})"', outcome)
owner.post('/mail/index/moveback', {'move': undo.group(1), 'token': undo.group(2), 'all': '1'})
check(located() == {'INBOX': 8}, 'Moved back without scripts')
answer = owner.post('/mail/index/move', dict(groups(owner.get(f'/mail/index?mailbox={own}&view=tidy')[1])[messe]['fields'], target='archive'))
check('view=tidy' in location(answer) and 'group=' not in location(answer) and where(*ids[2:4]) == ['Archive', 'Archive'], 'From the tidy view back to the tidy view')
undo = re.search(r'name="move" value="(\d+)"><input type="hidden" name="token" value="([0-9a-f]{32})"', owner.get(location(answer).replace(address, ''))[1])
owner.post('/mail/index/moveback', {'move': undo.group(1), 'token': undo.group(2), 'mailbox': own})
check(located() == {'INBOX': 8}, 'Moved back')

# --- "Alle behalten" (P4): one click keeps exactly the messages of the group the page counted; undo brings them back ----
marked = lambda: php(f"echo json_encode((object)array_map('strval', $db->fetchPairs('SELECT id, CONCAT(mark, \":\", markby) FROM mailmessage WHERE mailboxid IN ({own}, {team}) AND mark IS NOT NULL ORDER BY id')));")
before = jobs()  # the moves above requested jobs; keeping requests none
cards = groups(owner.get(f'/mail/index?mailbox={own}&view=tidy')[1])
keepcard = cards[technik]
check(keepcard['keeplabel'] == ['Alle 2 behalten'] and keepcard['keep'] and {k: keepcard['keep'][k] for k in ('mailbox', 'view', 'group', 'upto', 'listview')} == {'mailbox': str(own), 'view': 'tidy', 'group': technik, 'upto': str(ids[1]), 'listview': 'tidy'}
      and re.fullmatch(r'[0-9a-f]{64}', keepcard['keep']['digest']) and 'token' not in keepcard['keep'] and 'everything' not in keepcard['keep'], f'The group offers keeping all of it: {keepcard["keep"]}')
check(groups(Session(2501, locale='en_US').get(f'/mail/index?mailbox={own}&view=tidy')[1])[technik]['keeplabel'] == ['Keep all 2'], 'English')
refused = {'GET': owner.get('/mail/index/keepgroup?' + urllib.parse.urlencode(keepcard['keep']))[0], 'no token': owner.post('/mail/index/keepgroup', keepcard['keep'], token=False)[0],
           'other tenant': foreign.post('/mail/index/keepgroup', keepcard['keep'])[0], 'reader of another mailbox': member.post('/mail/index/keepgroup', keepcard['keep'])[0],
           'invalid upto': owner.post('/mail/index/keepgroup', dict(keepcard['keep'], upto='x'))[0], 'invalid digest': owner.post('/mail/index/keepgroup', dict(keepcard['keep'], digest='abc'))[0],
           'back GET': owner.get(f'/mail/index/keepback?mailbox={own}')[0], 'back no token': owner.post('/mail/index/keepback', {'mailbox': own}, token=False)[0]}
check(refused == {'GET': 405, 'no token': 403, 'other tenant': 404, 'reader of another mailbox': 404, 'invalid upto': 404, 'invalid digest': 404, 'back GET': 405, 'back no token': 403} and marked() == {},
      f'Refused, nothing kept: {refused}')
answer = owner.post('/mail/index/keepgroup', dict(keepcard['keep'], digest='0' * 64))
check(answer[0] == 302 and query(location(answer)).get('notice') == ['keep_changed'] and 'Die Gruppe hat sich inzwischen geändert' in owner.get(location(answer).replace(address, ''))[1] and marked() == {},
      'Another digest: nothing kept, the notice')
answer = owner.post('/mail/index/keepgroup', keepcard['keep'])
target = location(answer)
page = owner.get(target.replace(address, ''))[1]
check(answer[0] == 302 and query(target).get('kept') == ['1'] and query(target).get('view') == ['tidy'] and 'group' not in query(target) and query(target).get('mailbox') == [str(own)]
      and marked() == {str(ids[0]): 'keep:2501', str(ids[1]): 'keep:2501'} and 'Behalten: 2 Nachrichten' in page and technik not in groups(page) and messe in groups(page) and located() == {'INBOX': 8},
      f'Kept with one click: exactly the two, the group gone, nothing moved: {target}')
check('data-mail-kept' not in member.get(target.replace(address, ''))[1], 'Another user with the same address sees no outcome')
check(query(location(owner.post('/mail/index/keepgroup', keepcard['keep']))).get('notice') == ['keep_changed'] and len(marked()) == 2, 'A second click keeps nothing more')
undo = re.search(r'<div class="dw-alert[^"]*"[^>]*data-mail-kept>.*?</div>', page, re.S).group(0)
fields = {k: v for k, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', undo) if k != '_csrf'}
check('/mail/index/keepback' in undo and 'Rückgängig machen' in undo and fields.get('view') == 'tidy' and fields.get('mailbox') == str(own), f'The undo: {fields}')
answer = owner.post('/mail/index/keepback', fields)
check(answer[0] == 302 and query(location(answer)).get('notice') == ['keep_back'] and marked() == {} and technik in groups(owner.get(location(answer).replace(address, ''))[1]), 'Undone with one click: the group back')
answer = owner.post('/mail/index/keepback', fields)
check(query(location(answer)).get('notice') == ['keep_gone'] and 'nichts mehr rückgängig' in owner.get(location(answer).replace(address, ''))[1] and marked() == {}, 'Nothing left to undo')
owner.post('/mail/index/mark', {'id': ids[0], 'mark': 'keep', 'mailbox': own})
answer = owner.post('/mail/index/keepback', [('mailbox', own), ('ids[]', ids[0]), ('ids', ids[0])])
check(query(location(answer)).get('notice') == ['keep_gone'] and marked() == {str(ids[0]): 'keep:2501'}, 'Undo takes only what the session kept, never ids of the request')
owner.post('/mail/index/mark', {'id': ids[0], 'mark': 'clear', 'mailbox': own})
teamkeep = list(teamview.values())[0]['keep']
answer = member.post('/mail/index/keepgroup', teamkeep)
check(answer[0] == 302 and query(location(answer)).get('kept') == ['1'] and len(marked()) == 2 and set(marked().values()) == {'keep:2502'}, 'The editor without the move permission keeps the shared group')
member.post('/mail/index/keepback', {'mailbox': team})
check(marked() == {} and jobs() == before, 'Undone; no move requested by keeping')

# "Freigeben" of a series not checked yet (VM-63): the group view offers it for exactly its messages; refused without POST,
# token or membership and with another mark; then the group view offers them for "all"; undone with one click.
# The newest unread issue stands for the series in the open view and so is in no group: a third one, newest.
saved = php(f"echo json_encode($db->fetchAll('SELECT id, fromname, fromaddress, bulkkind, bulkkey, seenatimport FROM mailmessage WHERE id IN ({ids[5]}, {ids[6]}, {ids[7]})'));")
php(f"$db->update('mailmessage', ['fromname' => 'Neu im Netz', 'fromaddress' => 'news@neu-im-netz.test', 'bulkkind' => 'list', 'bulkkey' => hash('sha256', 'list:neu'), 'seenatimport' => 0], ['id IN (?)' => [{ids[5]}, {ids[6]}, {ids[7]}]]); echo 'null';")
neu = group('neu')
page = owner.get(f'/mail/index?mailbox={own}&view=tidy&group={neu}')[1]
offered = re.search(r'<div class="dw-alert dw-alert--info dw-mail-release" data-mail-release>.*?</div>', page, re.S)
release = {k: v for k, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', offered.group(0)) if k != '_csrf'} if offered else {}
check(offered and '2 Nachrichten dieser Reihe sind noch nicht mit KI geprüft' in offered.group(0) and 'Diese 2 zum Aufräumen freigeben' in offered.group(0) and 'Alle 2 Nachrichten dieser Liste auswählen' not in page
      and {k: release.get(k) for k in ('mailbox', 'view', 'group', 'upto', 'mark', 'listview')} == {'mailbox': str(own), 'view': 'tidy', 'group': neu, 'upto': str(ids[6]), 'mark': 'release', 'listview': 'tidy'}
      and 'Release these 2 for tidying up' in Session(2501, locale='en_US').get(f'/mail/index?mailbox={own}&view=tidy&group={neu}')[1] and 'data-mail-release>' not in owner.get(f'/mail/index?mailbox={own}&view=tidy&group={technik}')[1],
      f'The group view offers the release of the two, a routine one none: {release}')
(work/'screenshots').mkdir(exist_ok=True)
for width in [1280, 390]:
    target = work/'screenshots'/f'groups-release-de-{width}.png'
    subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server', '--hide-scrollbars', '--virtual-time-budget=8000',
                    f'--window-size={width},{900 if width > 500 else 1600}', '--screenshot='+str(target), '--user-data-dir='+str(work/f'chromium-groups-release-{width}'),
                    address + f'/mail/index?mailbox={own}&view=tidy&group={neu}&actor=2501&tenant=1&locale=de_DE'], capture_output=True, timeout=60)
    check(target.stat().st_size > 5000, 'Screenshot ' + target.name)
refused = {'GET': owner.get('/mail/index/keepgroup?' + urllib.parse.urlencode(release))[0], 'no token': owner.post('/mail/index/keepgroup', release, token=False)[0],
           'other tenant': foreign.post('/mail/index/keepgroup', release)[0], 'reader of another mailbox': member.post('/mail/index/keepgroup', release)[0],
           'other mark': owner.post('/mail/index/keepgroup', dict(release, mark='tidy'))[0]}
check(refused == {'GET': 405, 'no token': 403, 'other tenant': 404, 'reader of another mailbox': 404, 'other mark': 404} and marked() == {}, f'Refused, nothing released: {refused}')
answer = owner.post('/mail/index/keepgroup', dict(release, digest='0' * 64))
check(query(location(answer)).get('notice') == ['release_changed'] and 'nichts wurde freigegeben' in owner.get(location(answer).replace(address, ''))[1] and marked() == {}, 'Another digest: nothing released, the notice')
answer = owner.post('/mail/index/keepgroup', release)
target = location(answer)
page = owner.get(target.replace(address, ''))[1]
check(answer[0] == 302 and query(target).get('kept') == ['1'] and query(target).get('group') == [neu] and marked() == {str(ids[5]): 'release:2501', str(ids[6]): 'release:2501'}
      and 'Freigegeben: 2 Nachrichten dieser Reihe' in page and 'data-mail-released' in page and 'data-mail-release>' not in page and 'Alle 2 Nachrichten dieser Liste auswählen' in page and located() == {'INBOX': 8},
      f'Released with one click: exactly the two, now offered for "all", nothing moved: {target}')
undo = re.search(r'<div class="dw-alert[^"]*"[^>]*data-mail-kept>.*?</div>', page, re.S).group(0)
fields = {k: v for k, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', undo) if k != '_csrf'}
answer = owner.post('/mail/index/keepback', fields)
check(query(location(answer)).get('notice') == ['release_back'] and marked() == {} and 'wieder zu prüfen' in owner.get(location(answer).replace(address, ''))[1], 'Undone with one click: to check again')
php("foreach (json_decode(base64_decode('" + base64.b64encode(json.dumps(saved).encode()).decode() + "'), true) as $row) $db->update('mailmessage', array_diff_key($row, ['id' => 1]), ['id = ?' => (int)$row['id']]); echo 'null';")
check(jobs() == before, 'No move requested by releasing')

# --- Chromium: the start view ticks into its own bar, "Behalten" and back; in the tidy view one click per group, its rows
# and the group leave, a ticked other row stays; undo brings them back ----------------------------------------------------
chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
script = r"""
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');const T=TEXT;
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 let step='start';const load=(action,name)=>new Promise((resolve,reject)=>{step=name||step;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step)),15000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,300)};action()});
 const wait=(test,name)=>new Promise((resolve,reject)=>{step=name;const started=performance.now();const tick=()=>{if(test())return resolve();if(performance.now()-started>15000)return reject(new Error('Timeout'));setTimeout(tick,10)};tick()});
 const doc=()=>frame.contentDocument;const win=()=>frame.contentWindow;const overflow=()=>doc().documentElement.scrollWidth>frame.clientWidth+1;const small=frame.clientWidth<768;
 const visible=(el)=>el&&el.getClientRects().length>0;const button=(scope,text)=>[...scope.querySelectorAll('button')].find(b=>b.textContent.trim()===text);
 const row=(id)=>doc().querySelector('tr[data-mail-row="'+id+'"]');const card=(id)=>doc().querySelector('tr[data-mail-group="'+id+'"]');
 const tidy=(id)=>doc().querySelector('[data-mail-groups] tr[data-mail-row="'+id+'"]');const once=(id)=>doc().querySelectorAll('tr[data-mail-row="'+id+'"]').length===1;
 const toast=(text,state)=>[...doc().querySelectorAll('[data-mail-toasts] .dw-mail-toast')].find(t=>t.textContent.includes(text)&&(!state||t.classList.contains('dw-mail-toast--'+state)));
 try {
  await load(()=>frame.src='/mail/index?mailbox=OWN&actor=2501&tenant=1&locale=LOCALE','start');
  const bar=doc().getElementById('mail-pick-tidy'),main=doc().getElementById('mail-pick');
  check(tidy(LETTER1)&&tidy(LETTER2)&&!tidy(REQUEST)&&[LETTER1,LETTER2,REQUEST,OTHER].every(once)&&!overflow(),'Start: the newsletters once to tidy up, the request once below, nothing wider than the page');
  check(!visible(bar)&&!visible(main),'No bar before a tick');
  tidy(LETTER1).querySelector('input[name="pick[]"]').click();
  check(visible(bar)&&bar.querySelector('[data-mail-move-count]').textContent==='1'&&!visible(main)&&[...bar.querySelectorAll('button[name=target]')].every(b=>b.getBoundingClientRect().height>=(small?44:30)),'The bar of the section with its tick, not the other one');
  const all=[...doc().querySelectorAll('[data-mail-pick-all="mail-pick-tidy"]')].find(visible);
  all.click();
  check(bar.querySelector('[data-mail-move-count]').textContent==='4'&&!doc().querySelectorAll('input[form="mail-pick"]:checked').length&&!visible(main),'Its tick of the page: its four, nothing of the list below');
  all.click();tidy(LETTER1).querySelector('input[name="pick[]"]').click();
  await load(()=>bar.querySelector('button[name=target][value=trash]').click(),'tidy move');
  check(!row(LETTER1)&&tidy(LETTER2)&&doc().querySelector('.dw-mail-moved').textContent.includes(T.movedone),'The ticked one moved, the outcome');
  await load(()=>button(doc().querySelector('.dw-mail-moved'),T.undo).click(),'undo tidy');
  check(tidy(LETTER1),'Back to tidy up');
  // "Behalten" without reloading (js/mail.js): the row leaves with "Rückgängig"; read again, it is among the further messages.
  button(tidy(LETTER2),T.keep).click();
  await wait(()=>toast(doc().querySelector('.dw-mail-main').dataset.labelKept,'done'),'keep');
  check(!visible(tidy(LETTER2))&&!overflow(),'Kept without reloading: the row leaves, with a way back');
  await load(()=>frame.src='/mail/index?mailbox=OWN','kept');
  check(!tidy(LETTER2)&&once(LETTER2)&&button(row(LETTER2),T.unkeep)&&!overflow(),'Kept: once among the further messages, with a way back');
  await load(()=>button(row(LETTER2),T.unkeep).click(),'unkeep');
  check(tidy(LETTER2)&&once(LETTER2),'To tidy up again');
  await load(()=>frame.src='/mail/index?mailbox=OWN&view=tidy','tidy view');
  win().kept='yes';
  doc().querySelector('[data-mail-tidy-groups]').open=true;
  const group=card('TECHNIK'),trash=group.querySelector('[data-mail-act="trash"]');
  check(trash&&trash.textContent===T.trash&&trash.getBoundingClientRect().height>=(small?44:36)&&!overflow(),'The group with its actions, nothing wider than the page');
  check(row(LETTER1)&&row(LETTER2)&&!row(REQUEST),'The rows of the group in the list, the request not');
  row(OTHER).querySelector('input[name="pick[]"]').click();
  trash.click();
  check(group.hidden&&row(LETTER1).hidden&&row(LETTER2).hidden&&!row(OTHER).hidden&&doc().activeElement===card('MESSE').querySelector('[data-mail-act-focus]'),'The group and its two rows leave at once, focus on the next group');
  await wait(()=>toast(T.moved,'done'),'moved');
  check(win().kept==='yes'&&row(OTHER).querySelector('input[name="pick[]"]').checked&&!row(OTHER).hidden,'The other ticked row stays ticked');
  button(toast(T.moved),T.undo).click();
  await wait(()=>!group.hidden&&toast(T.back,'done'),'undo');
  check(!row(LETTER1).hidden&&!row(LETTER2).hidden&&doc().activeElement===group.querySelector('[data-mail-act-focus]'),'Group and rows back with the focus');
  card('MESSE').querySelector('[data-mail-act="junk"]').click();
  await wait(()=>toast(T.junk,'done'),'junk');
  button(toast(T.junk),T.undo).click();
  await wait(()=>!card('MESSE').hidden&&[...doc().querySelectorAll('.dw-mail-toast--done')].filter(t=>t.textContent.includes(T.back)).length===2,'undo junk');
  await load(()=>card('TECHNIK').querySelector('[data-mail-keep-group]').click(),'keep group');
  const kept=doc().querySelector('[data-mail-kept]');
  check(kept&&kept.textContent.includes(T.kept)&&!card('TECHNIK')&&card('MESSE')&&!overflow(),'Kept the group: the outcome, the group gone');
  doc().querySelector('[data-mail-tidy-groups]').open=true;
  check(card('MESSE').querySelector('[data-mail-keep-group]').getBoundingClientRect().height>=(small?44:30),'Keep all: a button of full height');
  await load(()=>button(kept,T.undo).click(),'undo keep');
  check(card('TECHNIK')&&doc().querySelector('.dw-alert--success').textContent.includes(T.keepback),'Undone: the group back');
  result.textContent='PASS: the start view ticks into its own bar, keep and back; one click per group, its rows go along, another tick stays, undo brings them back; keep all of a group and back';
 } catch (error) { result.textContent='FAIL after '+step+': '+error.message; }
})();
"""
# The message page: actions and subject at the top, the text without scrolling at 1280x800, the details below it; on a
# phone the actions come before the details. Back to the list at the place it was left, with the message focused.
detail = r"""
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 let step='start';const load=(action,name)=>new Promise((resolve,reject)=>{step=name||step;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step)),15000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,300)};action()});
 const doc=()=>frame.contentDocument;const win=()=>frame.contentWindow;const small=frame.clientWidth<768;const top=(el)=>el.getBoundingClientRect().top+win().scrollY;
 try {
  // The router keeps the test user in cookies; the list is then opened as staff open it, without them in the address.
  await load(()=>frame.src='/mail/index?mailbox=OWN&actor=2501&tenant=1&locale=LOCALE','sign-in');
  await load(()=>frame.src='/mail/index?mailbox=OWN','list');
  const link=doc().querySelector('tr[data-mail-row="REQUEST"] .dw-mail-list__subject > a');
  link.scrollIntoView();win().scrollBy(0,-120);const y=win().scrollY,at=link.getBoundingClientRect().top;
  check(y>0||small===false,'The list scrolled');
  await load(()=>link.click(),'message');
  const content=doc().getElementById('mail-content'),toolbar=doc().querySelector('.dw-mail-toolbar'),more=doc().querySelector('.dw-mail-detail__more');
  const subject=link.textContent.trim(),headings=[...doc().querySelectorAll('h1,h2,h3')].filter(h=>h.textContent.includes(subject));
  check(headings.length===1&&doc().querySelector('.dw-mail-detail__subject').textContent.includes(subject),'The subject once, as the title of the message');
  check(toolbar.querySelector('button[name=target][value=archive]')&&top(toolbar)<top(doc().querySelector('.dw-mail-detail__subject'))&&top(toolbar)<top(content)&&top(content)<top(more),'Actions first, then subject and text, the details after the text');
  if(!small)check(content.getBoundingClientRect().top<800-60,'At 1280x800 the text begins without scrolling: '+Math.round(content.getBoundingClientRect().top));
  const fold=doc().getElementById('mail-links-fold');
  check(!doc().querySelector('.dw-mail-recipients').open&&!fold.open,'Recipients and assignments on demand: an unknown sender is no match to decide on');
  check(doc().documentElement.scrollWidth<=frame.clientWidth+1,'Nothing wider than the page');
  await load(()=>doc().querySelector('.dw-mail-pager__back').click(),'back');
  const back=doc().activeElement;check(back&&back.closest('tr[data-mail-row="REQUEST"]')&&Math.abs(back.getBoundingClientRect().top-at)<3&&(win().scrollY>0||y===0),'Back at the same place of the list, the message focused: '+(back?Math.round(back.getBoundingClientRect().top):'-')+' '+Math.round(at));
  result.textContent='PASS: actions, subject and text first, details on demand, back to the same place of the list';
 } catch (error) { result.textContent='FAIL after '+step+': '+error.message; }
})();
"""
texts = {'de_DE': {'trash': '2 in den Papierkorb', 'moved': 'Nach „Papierkorb“ verschoben: 2.', 'junk': 'Nach „Spam“ verschoben: 2.', 'undo': 'Rückgängig machen', 'back': 'Zurück nach „Posteingang“ verschoben: 2.',
                   'movedone': 'Nach „Papierkorb“ verschoben: 1.', 'keep': 'Behalten', 'unkeep': 'Behalten aufheben', 'kept': 'Behalten: 2 Nachrichten', 'keepback': 'Rückgängig gemacht'},
         'en_US': {'trash': '2 to the trash', 'moved': 'Moved to “Trash”: 2.', 'junk': 'Moved to “Junk”: 2.', 'undo': 'Undo', 'back': 'Moved back to “Inbox”: 2.',
                   'movedone': 'Moved to “Trash”: 1.', 'keep': 'Keep', 'unkeep': 'Undo keep', 'kept': 'Kept: 2 messages', 'keepback': 'Undone'}}
# Medium width: the sender's address breaks after its @ or before a dot, never within a word (Z-16).
check('news@<wbr>technik-aktuell<wbr>.test</span>' in start, 'The sender address offers its breaks')
target = shots/'groups-start-de-1024.png'
subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', '--window-size=1024,900', '--screenshot='+str(target), '--user-data-dir='+str(work/'chromium-groups-shot-1024'),
                           address + f'/mail/index?mailbox={own}&actor=2501&tenant=1&locale=de_DE'], capture_output=True, timeout=60)
check(target.stat().st_size > 5000, 'Screenshot ' + target.name)
for locale, text in texts.items():
    for width in [1280, 390]:
        lang = locale[:2]
        requested = jobs()
        for name, path in [(f'groups-start-{lang}', f'/mail/index?mailbox={own}'), (f'groups-tidy-{lang}', f'/mail/index?mailbox={own}&view=tidy')]:
            target = shots/f'{name}-{width}.png'
            subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{900 if width > 500 else 2000}', '--screenshot='+str(target),
                                       '--user-data-dir='+str(work/f'chromium-groups-shot-{width}'), address + path + f'&actor=2501&tenant=1&locale={locale}'], capture_output=True, timeout=60)
            check(target.stat().st_size > 5000, 'Screenshot ' + target.name)
        page = script
        for key, value in {'LOCALE': locale, 'OWN': own, 'TECHNIK': technik, 'MESSE': messe, 'LETTER1': ids[0], 'LETTER2': ids[1], 'REQUEST': ids[4], 'OTHER': ids[2], 'TEXT': json.dumps(text, ensure_ascii=False)}.items():
            page = page.replace(key, str(value))
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:900px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>' % (width, page))
        browser = subprocess.run(chromium + ['--virtual-time-budget=60000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-groups-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=180)
        match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
        check(match and match.group(1).startswith('PASS:'), f'Browser {locale} {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
        print(f'{locale} {width}px: {match.group(1)}')
        check(located() == {'INBOX': 8} and jobs() - requested == 6 and php(f"echo json_encode((int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid = {own} AND mark IS NOT NULL'));") == 0,
          f'Browser {locale} {width}: a ticked one and two groups moved and back, nothing twice, no mark left: {jobs() - requested}')
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx;height:%dpx"></iframe><script>%s</script>'
                                         % (width, 800 if width > 500 else 844, detail.replace('LOCALE', locale).replace('OWN', str(own)).replace('REQUEST', str(ids[4]))))
        browser = subprocess.run(chromium + ['--virtual-time-budget=60000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-groups-detail-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=180)
        match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
        check(match and match.group(1).startswith('PASS:'), f'Message browser {locale} {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
        print(f'{locale} {width}px: {match.group(1)}')
        target = shots/f'groups-message-{lang}-{width}.png'
        subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{800 if width > 500 else 1600}', '--screenshot='+str(target),
                                   '--user-data-dir='+str(work/f'chromium-groups-shot-{width}'), address + f'/mail/index/message/id/{ids[4]}?mailbox={own}&actor=2501&tenant=1&locale={locale}'], capture_output=True, timeout=60)
        check(target.stat().st_size > 5000, 'Screenshot ' + target.name)
check(php("echo json_encode((int)$db->fetchOne(\"SELECT COUNT(*) FROM mailmove WHERE state = 'queued'\"));") == 0, 'Nothing waiting')
print(f'PASS: {checks} tidy group HTTP, CSRF, rights and browser checks; screenshots in {shots}')
