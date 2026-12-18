"""Open matters and follow-ups ("Wiedervorlage") over loopback HTTP with the real ACL and CSRF plugins, then headless
Chromium in German and English at 1280/390 px with screenshots. The example of the order: we wait for the supplier, the
customer writes earlier, a colleague takes over, the deadline expires. Also: a delivery delay with a deadline in a
newsletter layout stays in "Was ist offen?" and out of "Aufräumen"; a private reminder nobody else sees; refused requests
(GET, no token, readers, other tenants, invalid values, an old page). No model is called: hints are synthetic rows."""
from pathlib import Path
import hashlib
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


# 2301 owns the personal mailbox "Büro" and edits the shared "Einkauf", where 2302 edits and 2303 reads; 2304 belongs to
# tenant 2. Tenant 1 works in Europe/Berlin (tests/mail/bootstrap.php) and has its own AI access (a sealed synthetic key that is never sent).
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 50, ?, ?, ?, 4)'
	. ' ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = 50, credential = COALESCE(credential, VALUES(credential)), modified = VALUES(modified)',
	[DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'fake-follow-flow-' . bin2hex(random_bytes(12))), $now, $now]);
foreach ([2301 => 1, 2302 => 1, 2303 => 1, 2304 => 2] as $user => $client) $db->insert('user', ['id' => $user, 'name' => 'Person ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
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
$own = $mailbox('Büro', 'buero@mail.test', 'personal', 2301, [2301 => 0]);
$team = $mailbox('Einkauf', 'einkauf@mail.test', 'shared', null, [2301 => 1, 2302 => 1, 2303 => 0]);
$ids = [];
$uid = 0;
$add = static function (int $box, string $subject, string $from, int $hours, array $values = []) use ($db, $now, &$ids, &$uid): int {
	$uid++;
	[$name, $address] = explode('|', $from);
	$db->insert('mailmessage', $values + ['clientid' => 1, 'mailboxid' => $box, 'sourcekey' => hash('sha256', 'followflow' . $uid), 'source' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => $uid,
		'messageid' => "<followflow-$uid@mail.test>", 'subject' => $subject, 'fromname' => $name, 'fromaddress' => $address, 'bodytext' => 'Text zu ' . $subject, 'receivedutc' => gmdate('Y-m-d H:i:s', time() - $hours * 3600),
		'seenatimport' => 1, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/followflow/' . $uid, 'rawsize' => 1, 'rawsha256' => hash('sha256', 'followflow raw' . $uid), 'bulkkind' => '', 'created' => $now]);
	return $ids[$subject] = (int)$db->lastInsertId();
};
$ai = static function (int $message, string $category, string $priority = 'normal', string $reply = 'nein', string $deadline = '', ?string $due = null) use ($db, $now): void {
	$row = $db->fetchRow('SELECT mailboxid, rawsha256 FROM mailmessage WHERE id = ?', [$message]);
	$db->insert('mailai', ['clientid' => 1, 'mailboxid' => (int)$row['mailboxid'], 'mailmessageid' => $message, 'rawsha256' => $row['rawsha256'], 'origin' => 'manual', 'requestedby' => 2301, 'state' => 'done',
		'category' => $category, 'priority' => $priority, 'reply' => $reply, 'summary' => 'Zusammenfassung', 'deadline' => $deadline !== '' ? $deadline : null, 'duedate' => $due, 'created' => $now, 'requested' => $now, 'finished' => $now, 'checked' => $now]);
};
$berlin = new DateTimeZone('Europe/Berlin');
$in2 = (new DateTimeImmutable('today', $berlin))->modify('+2 days');
$ai($add($team, 'Kühlzelle 3 x 4 m – Lieferzeit?', 'Kunde Nord|einkauf@kunde-nord.test', 30, ['workstate' => 'open']), 'Angebotsanfrage', 'normal', 'ja');
// A delivery delay with a deadline, sent in the layout of a newsletter.
$ai($add($own, 'Kälte-News: Lieferverzug Verdichter', 'Lieferant Kälte GmbH|news@lieferant.test', 20, ['bulkkind' => 'list', 'bulkkey' => hash('sha256', 'list:news.lieferant.test')]), 'Lieferung', 'normal', 'nein',
	'bis ' . $in2->format('d.m.'), $in2->format('Y-m-d'));
for ($i = 1; $i <= 5; $i++) $add($own, "Kälte-News KW $i", 'Lieferant Kälte GmbH|news@lieferant.test', 100 - $i, ['bulkkind' => 'list', 'bulkkey' => hash('sha256', 'list:news.lieferant.test')]);
echo json_encode(['own' => $own, 'team' => $team, 'ids' => $ids, 'in2' => $in2->format('Y-m-d'), 'today' => (new DateTimeImmutable('today', $berlin))->format('Y-m-d'),
	'yesterday' => (new DateTimeImmutable('yesterday', $berlin))->format('Y-m-d'), 'tomorrow' => (new DateTimeImmutable('tomorrow', $berlin))->format('Y-m-d')]);
''')
own, team, ids = seed['own'], seed['team'], seed['ids']
REQUEST, DELAY = ids['Kühlzelle 3 x 4 m – Lieferzeit?'], ids['Kälte-News: Lieferverzug Verdichter']
fingerprint = lambda: php("echo json_encode($db->fetchOne(\"SELECT CONCAT(COUNT(*), ':', COALESCE(SUM(CRC32(CONCAT_WS('|', id, state, generation, origin))), 0)) FROM mailai\") . '/' . $db->fetchOne('SELECT COUNT(*) FROM mailaiusage'));")
matter = lambda user=0: php(f"$row = $db->fetchRow('SELECT need, waitingon, deadlineset, deadline, followup, revision FROM mailfollow WHERE mailmessageid = {REQUEST} AND userid = {user}');"
                            " echo json_encode($row ? ['deadlineset' => (int)$row['deadlineset'], 'revision' => (int)$row['revision']] + $row : null);")
logs = lambda: php(f"echo json_encode(array_map(fn($row) => ['userid' => (int)$row['userid'], 'actor' => (int)$row['actor']] + $row, $db->fetchAll('SELECT userid, actor, action, value FROM mailfollowlog WHERE mailmessageid = {REQUEST} ORDER BY id')));")
workrevision = lambda: php(f"echo json_encode((int)$db->fetchOne('SELECT workrevision FROM mailmessage WHERE id = {REQUEST}'));")
reset = f"""$db->query('DELETE FROM mailfollowlog WHERE mailmessageid = {REQUEST}'); $db->query('DELETE FROM mailfollow WHERE mailmessageid = {REQUEST}');
$db->query("DELETE FROM mailmessage WHERE messageid = '<followflow-early@mail.test>'");
$db->query("UPDATE mailmessage SET workstate = 'open', workuserid = NULL, workby = NULL WHERE id = {REQUEST}"); echo 'null';"""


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


owner, editor, reader, foreign = Session(2301), Session(2302), Session(2303), Session(2304, tenant=2)
location = lambda answer: answer[2].get('Location') or ''
query = lambda url: urllib.parse.parse_qs(urllib.parse.urlparse(url).query)
page = lambda session, message=REQUEST: session.get(f'/mail/index/message/id/{message}')[1]
section = lambda body: (re.search(r'<details class="dw-mail-follow" id="mail-follow".*?</details>\s*</div>\s*</details>', body, re.S) or re.search(r'<details class="dw-mail-follow".*', body, re.S)).group(0)
rows = lambda body: re.findall(r'<tr class="dw-mail-list__section dw-mail-list__section--(\w+)"|/mail/index/message/id/(\d+)\?', body)


def order(body):
    """The open view as (rank, message id) in the order shown."""
    result, rank = [], None
    for name, message in rows(body):
        if name:
            rank = name
        elif (rank, int(message)) not in result:
            result.append((rank, int(message)))
    return result


before = fingerprint()

# --- Was ist offen?: the delivery delay in a newsletter layout stays open, out of Aufräumen ----------------------------
body = owner.get('/mail/index?view=open')[1]
check(order(body) == [('urgent', DELAY), ('reply', REQUEST)], f'Open view: the deadline first, then the reply ({order(body)})')
day = php(f"echo json_encode(IntlDateFormatter::formatObject(new DateTimeImmutable('{seed['in2']}'), 'EEE, ' . (new IntlDateFormatter('de_DE', IntlDateFormatter::MEDIUM, IntlDateFormatter::NONE))->getPattern(), 'de_DE'));")
check(f'Frist: {day}' in body and '(„bis ' in body, 'The deadline as a day with its words and the date of its message')
group = f"{own}.news.{hashlib.sha256(b'list:news.lieferant.test').hexdigest()}"
tidy = owner.get('/mail/index?view=tidy')[1] + owner.get(f'/mail/index?view=tidy&group={urllib.parse.quote(group)}')[1]
check('Alle 5 anzeigen' in tidy and 'Kälte-News KW 1' in tidy and 'Lieferverzug Verdichter' not in tidy, 'Aufräumen offers the newsletters, never the delivery delay with a deadline')

# A filtered pass hides other messages: it finishes no review, the unfiltered view does.
reviews = lambda: php("echo json_encode((int)$db->fetchOne('SELECT COUNT(*) FROM mailreview WHERE userid = 2301'));")
answer = owner.post('/mail/index/review', {'upto': DELAY, 'view': 'open', 'q': 'Kühlzelle'})
filtered = owner.get('/mail/index?view=open&q=K%C3%BChlzelle')[1]
check(answer[0] == 302 and query(location(answer)).get('notice') == ['review_narrowed'] and reviews() == 0 and 'name="upto"' not in filtered and 'data-mail-review-narrowed' in filtered
      and 'Durchsicht nur ohne Filter' not in owner.get('/mail/index?view=open')[1] and 'Durchsicht abschließen' in owner.get('/mail/index?view=open')[1],
      'A filtered pass stores no review and offers the unfiltered view')
check(owner.post('/mail/index/review', {'upto': DELAY, 'view': 'open', 'aireply': '1'})[0] == 302 and reviews() == 0, 'Any filter counts')

# --- The message page: the matter, folded ------------------------------------------------------------------------------
html = page(owner)
part = section(html)
check('<details class="dw-mail-follow" id="mail-follow">' in html and 'Vorgang' in part and 'Nach den Hinweisen; keine Frist und keine Wiedervorlage festgelegt' in part
      and 'name="op" value="need"' in part and part.count('data-mail-follow-scope=') == 2 and 'Es werden keine Erinnerungsmails versendet.' in part, 'Owner: folded matter with need, deadline, team and private follow-up')
check(html.find('id="mail-follow"') < html.find('id="mail-content"'), 'The matter comes before the message text')
read = page(reader)
check('id="mail-follow"' in read and 'name="op" value="need"' not in read and 'data-mail-follow-scope="private"' in read and 'data-mail-follow-scope="team"' not in read, 'Reader: no change of the matter, a private reminder')
check(owner.get(f'/mail/index/message/id/{DELAY}')[1].count('data-mail-follow-scope=') == 1 and f'value="{seed["in2"]}"' in section(owner.get(f'/mail/index/message/id/{DELAY}')[1])
      and 'Vorschlag:' in owner.get(f'/mail/index/message/id/{DELAY}')[1], 'Personal mailbox: the AI day is a proposal to confirm, no private reminder')

# --- Refused --------------------------------------------------------------------------------------------------------------
need = {'id': REQUEST, 'op': 'need', 'value': 'waiting.supplier', 'revision': 0}
refusals = {
    'GET': owner.get(f'/mail/index/follow?id={REQUEST}&op=need&value=reply&revision=0')[0], 'no token': owner.post('/mail/index/follow', need, token=False)[0],
    'reader': reader.post('/mail/index/follow', need)[0], 'other tenant': foreign.post('/mail/index/follow', need)[0],
    'invalid id': owner.post('/mail/index/follow', dict(need, id='x'))[0], 'invalid op': owner.post('/mail/index/follow', dict(need, op='close'))[0],
    'invalid need': owner.post('/mail/index/follow', dict(need, value='waiting.nobody'))[0], 'invalid revision': owner.post('/mail/index/follow', dict(need, revision='x'))[0],
    'personal reminder': owner.post('/mail/index/follow', {'id': DELAY, 'op': 'followup', 'value': 'tomorrow', 'revision': 0, 'scope': 'private'})[0]}
check(refusals == {'GET': 405, 'no token': 403, 'reader': 403, 'other tenant': 404, 'invalid id': 404, 'invalid op': 404, 'invalid need': 404, 'invalid revision': 404, 'personal reminder': 403}
      and matter() is None and logs() == [], f'Refused: {refusals}')

# --- We wait for the supplier --------------------------------------------------------------------------------------------
answer = owner.post('/mail/index/follow', dict(need, view='open'))
target = query(location(answer))
check(answer[0] == 302 and target.get('notice') == ['follow_need'] and target.get('view') == ['open'] and f'/message/id/{REQUEST}' in location(answer)
      and matter() == {'need': 'waiting', 'waitingon': 'supplier', 'deadlineset': 0, 'deadline': None, 'followup': None, 'revision': 1}, f'Waiting for the supplier, back to the message in the same view {answer[0]} {location(answer)} {matter()}')
html = owner.get(location(answer)[len(address):] if location(answer).startswith('http') else location(answer))[1]
check('<details class="dw-mail-follow" id="mail-follow" open>' in html and 'Gespeichert: Was zu tun ist.' in html and 'Wir warten auf den Lieferanten</span>' in html
      and 'value="waiting.supplier" selected' in html, 'The page opens the matter with the notice and the new state')
check(order(owner.get('/mail/index?view=open')[1])[-1] == ('waiting', REQUEST), 'Open view: we are waiting comes after the work')
stale = editor.post('/mail/index/follow', dict(need, value='reply'))
check(stale[0] == 302 and query(location(stale)).get('notice') == ['conflict'] and matter()['need'] == 'waiting', 'An old page changes nothing: conflict')
answer = owner.post('/mail/index/follow', {'id': REQUEST, 'op': 'followup', 'value': 'week', 'revision': 1})
monday = php("echo json_encode((new DateTimeImmutable('today', new DateTimeZone('Europe/Berlin')))->modify('monday next week')->format('Y-m-d'));")
check(query(location(answer)).get('notice') == ['follow_followup'] and matter()['followup'] == monday and matter()['revision'] == 2, 'Follow-up next week: the Monday of the tenant time zone')
check(query(location(owner.post('/mail/index/follow', {'id': REQUEST, 'op': 'followup', 'value': 'week', 'revision': 2})))['notice'] == ['follow_unchanged']
      and query(location(owner.post('/mail/index/follow', {'id': REQUEST, 'op': 'followup', 'value': seed['yesterday'], 'revision': 2})))['notice'] == ['follow_date']
      and query(location(owner.post('/mail/index/follow', {'id': REQUEST, 'op': 'deadline', 'value': '2026-02-30', 'revision': 2})))['notice'] == ['follow_date']
      and matter()['revision'] == 2, 'The same again changes nothing; a past follow-up or an invalid day is refused with a notice')
check('Bitte ein gültiges Datum wählen' in owner.get(f'/mail/index/message/id/{REQUEST}?notice=follow_date')[1], 'Date notice shown')

# A private reminder of the reader: nobody else sees it.
answer = reader.post('/mail/index/follow', {'id': REQUEST, 'op': 'followup', 'value': 'tomorrow', 'revision': 0, 'scope': 'private'})
check(answer[0] == 302 and matter(2303)['followup'] == seed['tomorrow'] and matter()['revision'] == 2, 'A reader keeps a private reminder; the matter stays')
check('Meine Erinnerung' in section(page(reader)) and 'Privat: Wiedervorlage' in page(reader) and 'Privat:' not in page(owner) and 'Meine Erinnerung' not in section(page(owner))
      and 'Meine Erinnerung' not in owner.get('/mail/index?view=open')[1], 'Only the reader sees the reminder and its history')

# --- The customer writes earlier ------------------------------------------------------------------------------------------
php(f"""$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => {team}, 'sourcekey' => hash('sha256', 'followflow early'), 'source' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => 500,
  'messageid' => '<followflow-early@mail.test>', 'inreplyto' => '<followflow-1@mail.test>', 'subject' => 'AW: Kühlzelle 3 x 4 m – Lieferzeit?', 'fromname' => 'Kunde Nord', 'fromaddress' => 'einkauf@kunde-nord.test',
  'bodytext' => 'Gibt es schon etwas Neues?', 'receivedutc' => gmdate('Y-m-d H:i:s', time() - 600), 'seenatimport' => 0, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/followflow/early', 'rawsize' => 1,
  'rawsha256' => hash('sha256', 'followflow early raw'), 'bulkkind' => '', 'workstate' => 'open', 'created' => gmdate('Y-m-d H:i:s')]); echo 'null';""")
body = owner.get('/mail/index?view=open')[1]
check(('reply', REQUEST) in order(body) and ('waiting', REQUEST) not in order(body) and 'Neue Nachricht im Verlauf eingegangen' in body, 'The early answer brings the matter back as a reply')

# --- A colleague takes over ----------------------------------------------------------------------------------------------
answer = editor.post('/mail/index/work', {'id': REQUEST, 'op': 'take', 'revision': workrevision(), 'view': 'open'})
check(answer[0] == 302 and 'Person 2302' in owner.get('/mail/index?view=open')[1] and 'Übernommen' in page(owner) and matter()['need'] == 'waiting', 'Taken over: the list names who, the history says so, the matter stays')

# --- The deadline expires ------------------------------------------------------------------------------------------------
answer = editor.post('/mail/index/follow', {'id': REQUEST, 'op': 'deadline', 'value': seed['tomorrow'], 'revision': 2})
check(query(location(answer)).get('notice') == ['follow_deadline'] and matter()['deadlineset'] == 1 and matter()['deadline'] == seed['tomorrow'], 'A colleague confirms a deadline')
php(f"$db->query(\"UPDATE mailfollow SET deadline = '{seed['yesterday']}' WHERE mailmessageid = {REQUEST} AND userid = 0\"); echo 'null';")
body = owner.get('/mail/index?view=open')[1]
check(order(body)[0] == ('due', REQUEST) and 'überfällig' in body, 'Expired: first, marked overdue')
check('überfällig' in re.search(r'data-mail-follow-summary>([^<]*)<', page(owner)).group(1), 'The message page says overdue as well')
check([(entry['userid'], entry['actor'], entry['action']) for entry in logs()] == [(0, 2301, 'need'), (0, 2301, 'followup'), (2303, 2303, 'followup'), (0, 2302, 'take'), (0, 2302, 'deadline')]
      and all(re.fullmatch(r'[a-z0-9.\-]+', entry['value'] or 'x') for entry in logs()), 'History: who changed what, codes and days only')
answer = editor.post('/mail/index/work', {'id': REQUEST, 'op': 'done', 'revision': workrevision(), 'view': 'open'})
check(answer[0] == 302 and REQUEST not in [message for _, message in order(owner.get('/mail/index?view=open')[1])], 'Done by the colleague: gone from the open view of everybody')
check(fingerprint() == before, 'No AI work item or usage changed by any page or change')

english = Session(2301, locale='en_US').get(f'/mail/index/message/id/{DELAY}')[1]
check('>Matter<' in english and 'Confirm' in english and 'Proposal:' in english, 'English')

# --- Headless Chromium ---------------------------------------------------------------------------------------------------
script = r'''
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');const T=TEXT;
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 let step='start';const load=(action,name)=>new Promise((resolve,reject)=>{step=name||step;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step)),15000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,300)};action()});
 const doc=()=>frame.contentDocument;const overflow=()=>doc().documentElement.scrollWidth>frame.clientWidth+1;const small=frame.clientWidth<768;
 const tall=(el)=>el&&el.getBoundingClientRect().height>=(small?44:30);
 const summary=()=>doc().querySelector('[data-mail-follow-summary]').textContent;
 try {
  await load(()=>frame.src='/mail/index/message/id/REQUEST?actor=2301&tenant=1&locale=LOCALE','message');
  const box=doc().getElementById('mail-follow');
  check(box&&!box.open&&summary()===T.none&&!overflow(),'Folded with its summary');
  box.querySelector('summary').click();
  check(box.open,'Opens');
  const select=box.querySelector('select[name=value]');
  check(tall(select)&&doc().getElementById(select.getAttribute('aria-labelledby')),'Need select with its label');
  select.value='waiting.supplier';
  await load(()=>select.form.querySelector('button').click(),'need');
  check(doc().getElementById('mail-follow').open&&summary().startsWith(T.waiting)&&doc().querySelector('.dw-alert--success')&&!overflow(),'Need saved, open, summary');
  const tomorrow=[...doc().querySelectorAll('[data-mail-follow-scope=team] button')].find(b=>b.textContent===T.tomorrow);
  check(tall(tomorrow),'Tomorrow button');
  await load(()=>tomorrow.click(),'follow-up');
  check(summary().includes(T.followup)&&doc().querySelectorAll('.dw-mail-follow__log li').length===2,'Follow-up in the summary and the history');
  const remove=[...doc().querySelectorAll('[data-mail-follow-scope=team] button')].find(b=>b.textContent===T.remove);
  await load(()=>remove.click(),'remove');
  check(!summary().includes(T.followup)&&!overflow(),'Removed again');
  await load(()=>frame.src='/mail/index?view=open&actor=2301&tenant=1&locale=LOCALE','open view');
  const sections=[...doc().querySelectorAll('.dw-mail-list__section th')].map(th=>th.textContent);
  check(sections.join('|')===T.sections&&!overflow(),'Sections: '+sections.join('|'));
  result.textContent='PASS: folded matter, need, follow-up and removal, history, open view sections';
 } catch (error) { result.textContent='FAIL after '+step+': '+error.message; }
})();
'''
texts = {'de_DE': {'none': 'Nach den Hinweisen; keine Frist und keine Wiedervorlage festgelegt', 'waiting': 'Wir warten auf den Lieferanten', 'tomorrow': 'Morgen', 'followup': 'Wiedervorlage', 'remove': 'Entfernen',
                   'sections': 'Dringend oder Frist|Wir warten'},
         'en_US': {'none': 'As the hints say; no deadline and no follow-up set', 'waiting': 'We are waiting for the supplier', 'tomorrow': 'Tomorrow', 'followup': 'Follow-up', 'remove': 'Remove',
                   'sections': 'Urgent or deadline|We are waiting'}}
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']


def shoot(name, path, width, height=None):
    target = shots/f'{name}-{width}.png'
    subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{height or (1300 if width > 500 else 2600)}', '--screenshot='+str(target),
                               '--user-data-dir='+str(work/f'chromium-follow-shot-{width}'), address+path], capture_output=True, timeout=60)
    check(target.stat().st_size > 5000, 'Screenshot ' + target.name)


for locale, text in texts.items():
    for width in [1280, 390]:
        php(reset)
        lang = locale[:2]
        q = f'actor=2301&tenant=1&locale={locale}'
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:900px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>'
                                         % (width, script.replace('LOCALE', locale).replace('REQUEST', str(REQUEST)).replace('TEXT', json.dumps(text, ensure_ascii=False))))
        browser = subprocess.run(chromium + ['--virtual-time-budget=60000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-follow-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=180)
        match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
        check(match and match.group(1).startswith('PASS:'), f'Browser {locale} {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
        print(f'{locale} {width}px: {match.group(1)}')
        # The state of the example for the pictures: waiting, answered early, taken over, overdue.
        php(reset.replace("echo 'null';", '') + f"""$db->insert('mailfollow', ['clientid' => 1, 'mailboxid' => {team}, 'mailmessageid' => {REQUEST}, 'userid' => 0, 'need' => 'waiting', 'waitingon' => 'supplier', 'deadlineset' => 1,
          'deadline' => '{seed['yesterday']}', 'followup' => '{seed['tomorrow']}', 'revision' => 3, 'changedby' => 2301, 'changed' => gmdate('Y-m-d H:i:s')]);
          foreach ([['need', 'waiting.supplier', 2301], ['take', null, 2302], ['deadline', '{seed['yesterday']}', 2302]] as [$action, $value, $actor])
          $db->insert('mailfollowlog', ['clientid' => 1, 'mailboxid' => {team}, 'mailmessageid' => {REQUEST}, 'userid' => 0, 'actor' => $actor, 'action' => $action, 'value' => $value, 'created' => gmdate('Y-m-d H:i:s')]);
          $db->query("UPDATE mailmessage SET workstate = 'progress', workuserid = 2302 WHERE id = {REQUEST}"); echo 'null';""")
        shoot(f'follow-message-{lang}', f'/mail/index/message/id/{REQUEST}?notice=follow_deadline&{q}', width)
        shoot(f'follow-open-{lang}', f'/mail/index?view=open&{q}', width)
        shoot(f'follow-proposal-{lang}', f'/mail/index/message/id/{DELAY}?notice=follow_need&{q}', width)
        shoot(f'follow-reader-{lang}', f'/mail/index/message/id/{REQUEST}?notice=follow_followup&actor=2303&tenant=1&locale={locale}', width)
check(fingerprint() == before, 'Still no AI work item or usage changed')
php(reset + "$db->query('DELETE FROM mailaiaccess WHERE clientid = 1');")
print(f'PASS: {checks} follow-up flow checks; screenshots in {shots}')
