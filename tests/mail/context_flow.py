"""Way back to the list a message was opened from (A01): all inboxes of two shared and one personal mailbox, search, processing
filter and page 2, across opening, text view, read state, processing and conflicts; single folders and direct links keep
their way back. Real ACL and CSRF plugins over loopback HTTP."""
from pathlib import Path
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


# 901 works in both shared mailboxes and owns a personal one; 902 reads the first shared mailbox only.
# 70 requests matching "Rückfrage", alternating between the shared mailboxes, newest first: page 2 holds both.
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
// Tenants as tests/mail/inbox.php creates them, so this flow also runs on its own.
foreach ([1 => 0, 2 => 1, 3 => 0] as $client => $parent) $db->query('INSERT IGNORE INTO client (id, parentid, company, activated) VALUES (?, ?, ?, 1)', [$client, $parent, 'Tenant ' . $client]);
foreach ([901, 902] as $user) $db->insert('user', ['id' => $user, 'name' => 'Context ' . $user, 'password' => 'fixture', 'clientid' => 1, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$box = static function (array $values) use ($db, $now): int { $db->insert('mailbox', $values + ['clientid' => 1, 'created' => $now]); return (int)$db->lastInsertId(); };
$alpha = $box(['name' => 'Kontext Vertrieb', 'address' => 'kontext-vertrieb@mail.test', 'type' => 'shared']);
$beta = $box(['name' => 'Kontext Service', 'address' => 'kontext-service@mail.test', 'type' => 'shared']);
$own = $box(['name' => 'Kontext Eigen', 'address' => 'kontext-eigen@mail.test', 'type' => 'personal', 'owneruserid' => 901]);
foreach ([[$alpha, 901, 1], [$beta, 901, 1], [$own, 901, 0], [$alpha, 902, 0]] as [$mailbox, $user, $canWork]) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $mailbox, 'userid' => $user, 'canwork' => $canWork, 'created' => $now]);
$ids = [];
$add = static function (int $mailbox, int $n, string $subject, array $values = []) use ($db, $now, &$ids): int {
	$db->insert('mailmessage', $values + ['clientid' => 1, 'mailboxid' => $mailbox, 'sourcekey' => hash('sha256', 'context' . $mailbox . '-' . $n), 'source' => 'import', 'subject' => $subject,
		'fromname' => 'Kunde ' . $n, 'fromaddress' => 'kunde' . $n . '@kunde.test', 'bodytext' => $subject, 'bodyhtml' => '<p>' . $subject . '</p>', 'searchtext' => $subject, 'receivedutc' => gmdate('Y-m-d H:i:s', strtotime('2026-12-14 12:00:00 UTC') - $n * 600),
		'seenatimport' => 0, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/context/' . $mailbox . '-' . $n, 'rawsize' => 1, 'rawsha256' => str_repeat('d', 64), 'created' => $now]);
	return (int)$db->lastInsertId();
};
for ($n = 0; $n < 70; $n++) $ids[] = ['id' => $add($n % 2 ? $beta : $alpha, $n, 'Rückfrage Auftrag ' . (1000 + $n), ['workstate' => 'open']), 'mailbox' => $n % 2 ? $beta : $alpha];
$personal = $add($own, 200, 'Rückfrage privat');
$other = $add($alpha, 201, 'Lieferschein ohne Bezug', ['workstate' => 'open']);
echo json_encode(['alpha' => $alpha, 'beta' => $beta, 'own' => $own, 'ids' => $ids, 'personal' => $personal, 'other' => $other]);
''')
alpha, beta, own, personal, other = seed['alpha'], seed['beta'], seed['own'], seed['personal'], seed['other']
mailbox_of = {row['id']: row['mailbox'] for row in seed['ids']}


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Session:
    def __init__(self, actor, tenant=1, locale='de_DE'):
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        status, body, _ = self.get(f'/mail/index?actor={actor}&tenant={tenant}&locale={locale}')
        self.token = re.search(r'name="dewawi-csrf-token" content="([^"]+)"', body).group(1)

    def open(self, path, data=None):
        request = urllib.request.Request(address + path, data=data, headers={'Content-Type': 'application/x-www-form-urlencoded'} if data is not None else {}, method='POST' if data is not None else 'GET')
        try:
            response = self.opener.open(request, timeout=60)
        except urllib.error.HTTPError as error:
            response = error
        return response.status, response.read().decode(), response.headers

    def get(self, path):
        return self.open(path)

    def post(self, path, fields):
        return self.open(path, urllib.parse.urlencode(dict(fields, _csrf=self.token)).encode())


def rows(body):
    """Messages actually listed, in order."""
    return [int(value) for value in re.findall(r'href="/mail/index/message/id/([0-9]+)[?"]', body)]


def follow(session, location):
    parsed = urllib.parse.urlsplit(location)
    return session.get(parsed.path + ('?' + parsed.query if parsed.query else ''))


def selection(body):
    """The list state the user sees: active place, search text, processing filter and page."""
    place = re.search(r'<a class="dw-mail-tree__link dw-mail-nav__all( is-active)?"', body)
    search = re.search(r'id="mail-search" name="q" type="search"[^>]*value="([^"]*)"', body)
    work = re.search(r'class="dw-mail-work-filter__item is-active"[^>]*aria-current="page">([^<]+?)\s*<', body)
    page = re.search(r'Seite ([0-9]+) von ([0-9]+)', body)
    return {'all': bool(place and place.group(1)), 'q': search.group(1) if search else None, 'work': work.group(1) if work else None, 'page': page.groups() if page else None}


worker = Session(901)
query = urllib.parse.urlencode({'q': 'Rückfrage', 'work': 'open', 'page': 2})
status, listing, _ = worker.get('/mail/index?' + query)
expected = rows(listing)
check(status == 200 and len(expected) == 20 and {mailbox_of[i] for i in expected} == {alpha, beta} and personal not in expected and other not in expected, 'Page 2 of all inboxes holds requests of both shared mailboxes')
check(selection(listing) == {'all': True, 'q': 'Rückfrage', 'work': 'Offen', 'page': ('2', '2')}, 'All inboxes, search, open filter and page 2 selected')
chosen = next(i for i in expected if mailbox_of[i] == beta)
link = re.search(rf'href="(/mail/index/message/id/{chosen}\?[^"]+)"', listing).group(1).replace('&amp;', '&')

# Open the message from the list and go back: the same list, not the folder of the message.
status, body, _ = worker.get(link)
back = re.search(r'<a class="dw-mail-pager__back" href="([^"]+)">Zurück zur Liste</a>', body).group(1).replace('&amp;', '&')
status, again, _ = worker.get(back)
check(rows(again) == expected and selection(again) == selection(listing), 'Back from the message returns to all inboxes, search, filter and page 2: ' + back)
# The text view keeps the way back too.
status, text, _ = worker.get(re.search(r'href="([^"]+format/text[^"]*)"', body).group(1).replace('&amp;', '&'))
back = re.search(r'<a class="dw-mail-pager__back" href="([^"]+)">Zurück zur Liste</a>', text).group(1).replace('&amp;', '&')
check(rows(worker.get(back)[1]) == expected, 'Back from the text view keeps the list')

context = dict(urllib.parse.parse_qsl(urllib.parse.urlsplit(link).query))
# Mark as unread: back to the same list.
status, _, headers = worker.post('/mail/index/unread', dict(context, id=chosen))
status, after, _ = follow(worker, headers['Location'])
check(status == 200 and rows(after) == expected and selection(after) == selection(listing) and 'notice=unread' in headers['Location'], 'Mark as unread returns to all inboxes: ' + headers['Location'])

# Take the request: the message stays open with the way back to the list.
revision = lambda message: int(php(f'echo json_encode($db->fetchOne("SELECT workrevision FROM mailmessage WHERE id = {int(message)}"));'))
status, _, headers = worker.post('/mail/index/work', dict(context, id=chosen, op='take', revision=revision(chosen)))
status, body, _ = follow(worker, headers['Location'])
back = re.search(r'<a class="dw-mail-pager__back" href="([^"]+)">Zurück zur Liste</a>', body).group(1).replace('&amp;', '&')
status, taken, _ = worker.get(back)
remaining = [i for i in expected if i != chosen]
check(rows(taken)[:19] == remaining[:19] and chosen not in rows(taken) and selection(taken)['all'], 'After taking, the list keeps its selection without the taken request')
# A conflict (an outdated revision) shows the message with the way back to the same list.
status, _, headers = worker.post('/mail/index/work', dict(context, id=chosen, op='done', revision=0))
status, body, _ = follow(worker, headers['Location'])
check('notice=conflict' in headers['Location'] and 'all=1' in headers['Location'] and 'q=R' in headers['Location'], 'Conflict keeps the list context: ' + headers['Location'])
# Done: back to the list; the request left the open filter, the page still shows the remaining requests of both mailboxes.
status, _, headers = worker.post('/mail/index/work', dict(context, id=chosen, op='done', revision=revision(chosen)))
status, done, _ = follow(worker, headers['Location'])
check(status == 200 and 'notice=work_done' in headers['Location'] and selection(done)['all'] and selection(done)['q'] == 'Rückfrage' and selection(done)['work'] == 'Offen'
      and chosen not in rows(done) and {mailbox_of[i] for i in rows(done)} == {alpha, beta}, 'Done returns to all inboxes with search and filter: ' + headers['Location'])
# Finishing the last requests of page 2 leaves a valid page instead of an empty one.
for message in rows(done):
    worker.post('/mail/index/work', dict(context, id=message, op='done', revision=revision(message)))
status, last, _ = worker.get('/mail/index?' + query)
check(status == 200 and len(rows(last)) == 50 and selection(last)['page'] is None and selection(last)['all'], 'A page that ran empty shows the remaining valid page')

# Single folders and direct links keep their way back.
status, body, _ = worker.get(f'/mail/index/message/id/{personal}')
back = re.search(r'<a class="dw-mail-pager__back" href="([^"]+)">Zurück zur Liste</a>', body).group(1)
check(back.endswith(f'?mailbox={own}#mail-row-{personal}'), 'Direct link leads back to the mailbox of the message, at its row: ' + back)
status, listing, _ = worker.get(f'/mail/index?mailbox={beta}&q=R%C3%BCckfrage')
link = re.search(r'href="(/mail/index/message/id/[0-9]+\?[^"]+)"', listing).group(1).replace('&amp;', '&')
check('mailbox=' + str(beta) in link and 'all=' not in link, 'Message link of a single mailbox carries that mailbox')
status, body, _ = worker.get(link)
check(f'mailbox={beta}' in re.search(r'<a class="dw-mail-pager__back" href="([^"]+)">Zurück zur Liste</a>', body).group(1), 'Back to the single mailbox')

# Manipulated context never widens the selection or an action; a withdrawn membership is checked again.
reader = Session(902)
status, body, _ = reader.get(f'/mail/index/message/id/{chosen}?all=1')
check(status == 404, 'all=1 grants no access to a message of another mailbox')
status, body, _ = reader.get(f'/mail/index?all=1&mailbox={beta}')
check(status == 404, 'all=1 does not widen to a mailbox without membership')
mine = next(i for i in expected if mailbox_of[i] == alpha)
status, body, _ = reader.get(f'/mail/index/message/id/{mine}?all=2&mailbox={beta}')
back = re.search(r'<a class="dw-mail-pager__back" href="([^"]+)">Zurück zur Liste</a>', body).group(1)
check(status == 200 and 'all=' not in back and f'mailbox={alpha}' in back, 'Invalid context falls back to the mailbox of the message')
php(f"$db->delete('mailboxuser', ['mailboxid = ?' => {beta}, 'userid = ?' => 901]); echo 'null';")
status, listing, _ = worker.get('/mail/index?all=1&' + urllib.parse.urlencode({'q': 'Rückfrage'}))
check(status == 200 and rows(listing) and all(mailbox_of.get(i) != beta for i in rows(listing)), 'Withdrawn membership: no messages of that mailbox in all inboxes')
print(f'PASS: {checks} list context checks across all inboxes, single mailboxes and direct links', flush=True)
