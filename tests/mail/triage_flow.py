"""Inbox triage (E4.2) over loopback HTTP with the real ACL and CSRF plugins, then headless Chromium in German and English
at 1280/390 px with screenshots: the views "Was ist offen?" and "Aufräumen" of the combined inbox and of one mailbox,
"Seit meiner letzten Durchsicht", finishing a review, "Doch wichtig", done marks, the way into a message and back to the
same view, and refused requests (no token, GET, readers, other tenants, invalid values). The example of the order: the
same supplier sends 22 newsletters and a changed delivery confirmation; only the newsletters are suggested together.
No model is called and nothing is requested by showing a page: results are synthetic rows."""
from pathlib import Path
import base64
import datetime
import html
import http.cookiejar
import http.server
import json
import os
import re
import subprocess
import sys
import threading
import time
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


# 2201 owns the personal mailbox "Unterwegs" (AI hints released) and edits the shared "Kundendienst", where 2202 edits
# and 2203 reads; 2204 belongs to tenant 2. Tenant 1 has its own AI access (a sealed synthetic key that is never sent).
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 50, ?, ?, ?, 4)'
	. ' ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = 50, credential = COALESCE(credential, VALUES(credential)), modified = VALUES(modified)',
	[DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'fake-triage-flow-' . bin2hex(random_bytes(12))), $now, $now]);
foreach ([2201 => 1, 2202 => 1, 2203 => 1, 2204 => 2] as $user => $client) $db->insert('user', ['id' => $user, 'name' => 'Person ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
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
$own = $mailbox('Unterwegs', 'unterwegs@mail.test', 'personal', 2201, [2201 => 0]);
$team = $mailbox('Kundendienst', 'kundendienst@mail.test', 'shared', null, [2201 => 1, 2202 => 1, 2203 => 0]);
$ids = [];
$uid = 0;
$add = static function (int $box, string $subject, string $from, int $hours, array $values = []) use ($db, $now, &$ids, &$uid): int {
	$uid++;
	[$name, $address] = explode('|', $from);
	$db->insert('mailmessage', $values + ['clientid' => 1, 'mailboxid' => $box, 'sourcekey' => hash('sha256', 'triageflow' . $uid), 'source' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => $uid,
		'messageid' => "triageflow-$uid@mail.test", 'subject' => $subject, 'fromname' => $name, 'fromaddress' => $address, 'bodytext' => 'Text zu ' . $subject, 'receivedutc' => gmdate('Y-m-d H:i:s', time() - $hours * 3600),
		'seenatimport' => 0, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/triageflow/' . $uid, 'rawsize' => 1, 'rawsha256' => hash('sha256', 'triageflow raw' . $uid), 'bulkkind' => '', 'created' => $now]);
	return $ids[$subject] = (int)$db->lastInsertId();
};
$ai = static function (int $message, string $category, string $priority = 'normal', string $reply = 'nein', string $deadline = '', ?string $next = null, string $state = 'done') use ($db, $now): void {
	$row = $db->fetchRow('SELECT mailboxid, rawsha256 FROM mailmessage WHERE id = ?', [$message]);
	$db->insert('mailai', ['clientid' => 1, 'mailboxid' => (int)$row['mailboxid'], 'mailmessageid' => $message, 'rawsha256' => $row['rawsha256'], 'origin' => 'manual', 'requestedby' => 2201, 'state' => $state,
		'category' => $category, 'priority' => $priority, 'reply' => $reply, 'summary' => 'Zusammenfassung', 'nextstep' => $next, 'deadline' => $deadline, 'created' => $now, 'requested' => $now, 'finished' => $now, 'checked' => $state === 'done' ? $now : null]);
};
$list = hash('sha256', 'list:news.lieferant.test');
// Before the trip: a request, read, and the review before leaving.
$ai($add($own, 'Anfrage Kühlzelle 3 x 4 m', 'Kunde Nord|einkauf@kunde-nord.test', 300, ['seenatimport' => 1]), 'Angebotsanfrage', 'normal', 'ja', '', 'Angebot erstellen');
$db->insert('mailreview', ['clientid' => 1, 'userid' => 2201, 'mailboxid' => $own, 'lastid' => $ids['Anfrage Kühlzelle 3 x 4 m'], 'reviewed' => gmdate('Y-m-d H:i:s', time() - 290 * 3600)]);
// During the trip.
for ($i = 1; $i <= 22; $i++) $add($own, "Kälte-News KW $i", 'Lieferant Kälte GmbH|news@lieferant.test', 160 - $i * 6, ['bulkkind' => 'list', 'bulkkey' => $list]);
$ai($add($own, 'Geänderte Lieferbestätigung Auftrag 4711', 'Lieferant Kälte GmbH|news@lieferant.test', 70, ['bulkkind' => 'unsub']), 'Lieferung', 'normal', 'nein', 'morgen', 'Liefertermin bestätigen');
// The worker gives "morgen" the day after the mail (by now overdue); a deadline without a certain day would be one to check.
$db->query('UPDATE mailai a JOIN mailmessage m ON m.id = a.mailmessageid SET a.duedate = DATE(m.receivedutc + INTERVAL 1 DAY) WHERE a.mailmessageid = ?', [$ids['Geänderte Lieferbestätigung Auftrag 4711']]);
$ai($add($own, 'Störung Kühlraum – Temperatur steigt', 'Markt Süd|technik@markt-sued.test', 20), 'Service', 'dringend', 'ja', '', 'Techniker schicken');
$ai($add($own, 'Scan', 'Unbekannt|scan@firma.test', 40, ['attachmentcount' => 1]), 'Unklar', 'unklar', 'unklar');
$add($own, 'Rückfrage Wartungsvertrag', 'Kunde West|info@kunde-west.test', 30);
// Advertising only the AI recognized, without a list header, with a file not stored: in the group of its sender, to check.
$ai($add($own, 'Sonderangebot Kältemittel', 'Shop Nord|angebot@shop-nord.test', 35, ['seenatimport' => 1, 'attachmentcount' => 1]), 'Werbung');
// Advertising with a deadline the AI named and urgency it left unclear: to check, with both reasons (no hold).
$ai($add($own, 'Aktion Kältemittel bis Freitag', 'Shop Nord|angebot@shop-nord.test', 36, ['seenatimport' => 1]), 'Werbung', 'unklar', 'nein', 'bis Freitag');
for ($i = 1; $i <= 12; $i++) $add($own, "Backup erfolgreich $i", 'Backup|backup@system.test', 150 - $i * 10, ['bulkkind' => 'auto']);
for ($i = 1; $i <= 4; $i++) $add($own, "Gewinnspiel $i", 'Gewinner|win@spam.test', 100 - $i, ['bulkkind' => 'spam']);
$ai($add($team, 'Reklamation Verdampfer', 'Kunde Süd|qs@kunde-sued.test', 50, ['workstate' => 'open']), 'Reklamation', 'normal', 'ja');
for ($i = 1; $i <= 6; $i++) $add($team, "Verbandsnews $i", 'Fachverband|news@fachverband.test', 120 - $i, ['bulkkind' => 'list', 'bulkkey' => hash('sha256', 'list:news.fachverband.test'), 'workstate' => 'open']);
// 2205 owns "Aktionen" with a trash folder: the move bar of its list to tidy up, three clear, two to check, one urgent.
$db->insert('user', ['id' => 2205, 'name' => 'Person 2205', 'password' => 'fixture', 'clientid' => 1, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$deals = $mailbox('Aktionen', 'aktionen@mail.test', 'personal', 2205, [2205 => 0]);
$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $deals, 'name' => 'Papierkorb', 'role' => 'trash', 'pathdelimiter' => '/', 'selectable' => 1, 'created' => $now]);
for ($i = 1; $i <= 3; $i++) $ai($add($deals, "Angebot $i", 'Shop Ost|angebot@shop-ost.test', 20 + $i), 'Werbung');
$ai($add($deals, 'Angebot bis Sonntag', 'Shop Ost|angebot@shop-ost.test', 30), 'Werbung', 'unklar', 'nein', 'bis Sonntag');
$ai($add($deals, 'Angebot bis Montag', 'Shop Ost|angebot@shop-ost.test', 31), 'Werbung', 'normal', 'unklar', 'bis Montag');
$ai($add($deals, 'Angebot dringend', 'Shop Ost|angebot@shop-ost.test', 32), 'Werbung', 'dringend');
echo json_encode(['own' => $own, 'team' => $team, 'deals' => $deals, 'ids' => $ids, 'list' => $list]);
''')
own, team, deals, ids = seed['own'], seed['team'], seed['deals'], seed['ids']
GROUP = f"{own}.news.{seed['list']}"
FAULT, DELIVERY, REQUEST, UNCLEAR, PLAIN, COMPLAINT = (ids[name] for name in ['Störung Kühlraum – Temperatur steigt', 'Geänderte Lieferbestätigung Auftrag 4711', 'Anfrage Kühlzelle 3 x 4 m', 'Scan', 'Rückfrage Wartungsvertrag', 'Reklamation Verdampfer'])
NEWS = [ids[f'Kälte-News KW {i}'] for i in range(1, 23)]
fingerprint = lambda: php("echo json_encode($db->fetchOne(\"SELECT CONCAT(COUNT(*), ':', COALESCE(SUM(CRC32(CONCAT_WS('|', id, state, generation, origin))), 0)) FROM mailai\") . '/' . $db->fetchOne('SELECT COUNT(*) FROM mailaiusage'));")
marks = lambda: php(f"echo json_encode($db->fetchPairs('SELECT id, mark FROM mailmessage WHERE mark IS NOT NULL AND mailboxid IN ({own}, {team}) ORDER BY id'));")
review = lambda: php(f"echo json_encode((int)$db->fetchOne('SELECT lastid FROM mailreview WHERE userid = 2201 AND mailboxid = {own}'));")
reset = f"""$db->query('UPDATE mailmessage SET mark = NULL, markby = NULL, marked = NULL WHERE mailboxid IN ({own}, {team})');
$db->query('DELETE FROM mailreview WHERE userid = 2201'); $db->insert('mailreview', ['clientid' => 1, 'userid' => 2201, 'mailboxid' => {own}, 'lastid' => {REQUEST}, 'reviewed' => gmdate('Y-m-d H:i:s', time() - 290 * 3600)]);
$db->query("UPDATE mailmessage SET workstate = 'open', workuserid = NULL, workby = NULL WHERE id = {COMPLAINT}"); echo 'null';"""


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

    def script(self, path, fields, token=True):
        if token:
            fields = dict(fields, _csrf=self.token)
        status, body, headers = self.open(path, urllib.parse.urlencode(fields).encode(), {'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest'})
        return status, json.loads(body) if 'application/json' in (headers.get('Content-Type') or '') else body


owner, editor, reader, foreign, switched = Session(2201), Session(2202), Session(2203), Session(2204, tenant=2), Session(2201, tenant=2)
location = lambda answer: answer[2].get('Location') or ''
query = lambda url: urllib.parse.parse_qs(urllib.parse.urlparse(url).query)
before = fingerprint()

# --- Was ist offen? -------------------------------------------------------------------------------------------------
status, body, _ = owner.get('/mail/index?view=open')
order = [body.find(name) for name in ['Geänderte Lieferbestätigung', 'Störung Kühlraum', 'Reklamation Verdampfer', 'Anfrage Kühlzelle', 'Rückfrage Wartungsvertrag', 'Scan</a>']]
check(status == 200 and -1 not in order and order == sorted(order), f'Open view ranked: overdue, urgent, reply/work, to check, newest first within a rank ({order})')
check('(„morgen“, Mail vom' in body and 'Antwort erbeten – keine gesendete Antwort bekannt' in body and 'data-mail-step="ai"><span class="dw-mail-reason__src">KI</span> Techniker schicken</span>' in body and 'KI-Ergebnis unklar' in body
      and 'Noch nicht mit KI geprüft' in body, 'Reasons: deadline in its own words with the date of its message, uncertain reply, next step, to check')
# Column "Handlungsbedarf": the reason and the actions of each ranked row in a column of their own, not in the subject;
# first the next step and its day, then why, muted (Block 8 (b)); what the AI read marked "KI" where it stands; nothing
# of it in the other lists.
rows = {m.group(1): m.group(2) for m in re.finditer(r'<tr class="[^"]*" data-mail-row="(\d+)">(.*?)</tr>', body, re.S)}
cell = lambda row, name: (re.search(r'<td class="dw-mail-list__%s"[^>]*>(.*?)</td>' % name, row, re.S) or [None, None])[1]
check('<th scope="col" class="dw-mail-list__need">Handlungsbedarf</th>' in body and rows and all(cell(row, 'need') is not None and 'dw-mail-reason' not in cell(row, 'subject') for row in rows.values()),
      'Open view: every ranked row has its column "Handlungsbedarf", the subject keeps no reason')
check(all('dw-mail-row-action' not in cell(row, 'subject') for row in rows.values()) and any('dw-mail-row-action' in cell(row, 'need') for row in rows.values()), 'Its actions sit with the reason')
# The reason of a row: its lead (step, day, answer), then its why, each at most once; a step leads where there is one.
parts = lambda row: re.findall(r'<span class="dw-mail-reason__(lead|why)">', cell(row, 'need'))
check(all(cell(row, 'need').startswith('<span class="dw-mail-reason">') and parts(row) in (['lead'], ['why'], ['lead', 'why']) and 'dw-mail-reason__ai' not in cell(row, 'need')
          and cell(row, 'need').count('data-mail-step=') <= 1 and ('dw-mail-reason__step' not in cell(row, 'need') or '<span class="dw-mail-reason__lead"><span class="dw-mail-reason__step"' in cell(row, 'need')) for row in rows.values())
      and any(re.search(r'<span class="dw-mail-reason__lead"><span class="dw-mail-reason__step" data-mail-step="ai"><span class="dw-mail-reason__src">KI</span> Techniker schicken</span>', cell(row, 'need')) for row in rows.values())
      and any('data-mail-step="status" data-mail-status-check><span class="dw-mail-reason__src">KI</span> Ergebnis unbekannt: Status prüfen</span>' in cell(row, 'need') for row in rows.values())
      and any('data-mail-step="check">KI-Ergebnis unklar</span>' in cell(row, 'need') for row in rows.values()),
      'Step and day first, then why; the next step the AI named marked "KI"; the state to check and why to check as steps')
# What else the AI read follows in why after one "KI" (a reply asked for and whether an answer is known).
check(any(re.search(r'<span class="dw-mail-reason__why">(?:(?!</span></span>).)*<span class="dw-mail-reason__src">KI</span> Antwort erbeten – keine gesendete Antwort bekannt', cell(row, 'need'), re.S) for row in rows.values()),
      'The reply the AI read in why, after "KI"')
check(all(re.search(r'\S', re.sub(r'<[^>]+>', '', cell(row, 'need').split('<form')[0])) for row in rows.values()), 'No ranked row without a stated need')
# The fixture's deadline is one the AI read ("morgen", not confirmed by people): it follows "KI ·", still named as overdue.
check(re.search(r'<span class="dw-mail-reason__deadline"><span class="dw-mail-reason__src">KI</span> Frist: <time datetime="\d{4}-\d\d-\d\d">[^<]+</time> <span class="dw-mail-muted">[^<]+</span> <strong class="dw-mail-reason__due">', body)
      and not re.search(r'<span class="dw-mail-reason__deadline">Frist:', body), 'A deadline only the AI read is marked "KI", its day machine-readable, with its due state')
plain = owner.get('/mail/index?view=tidy')[1] + owner.get('/mail/index?q=' + urllib.parse.quote('Kühlzelle'))[1]
check('dw-mail-list__need' not in plain and 'Handlungsbedarf' not in plain, 'No column in the tidy view and in searches')
start = owner.get('/mail/index')[1]
tables = re.findall(r'<table class="dw-table dw-mail-list( dw-mail-list--first| dw-mail-list--tidy)?">(.*?)</table>', start, re.S)
check([kind for kind, table in tables if 'dw-mail-list__need' in table] == [' dw-mail-list--first'] and len(tables) >= 2, 'Start view: the column only in the first matters ' + str([kind for kind, _ in tables]))
# Series never read before: each once, by its newest message, to check; the rest in its tidy group; suspected spam not.
check(set(re.findall(r'(?:Kälte-News KW|Backup erfolgreich|Verbandsnews) \d+', body)) == {'Kälte-News KW 22', 'Backup erfolgreich 12', 'Verbandsnews 6'} and 'Gewinnspiel' not in body
      and body.count('Automatisch versandt – kurz prüfen, ob etwas zu tun ist') == 3 and f'href="/mail?view=tidy&amp;group={GROUP}">Ganze Reihe anzeigen</a>' in body,
      'Mass mail: each new series once, with its whole series one click away')
chip = lambda name, label, count, page=None: re.search(r'data-mail-view="%s">%s <strong class="dw-mail-views__count">%d</strong>' % (name, re.escape(label), count), body if page is None else page) is not None
check(body.count('<tr class="dw-mail-list__section ') == 4 and chip('due', 'Fällig', 1) and chip('urgent', 'Dringende Vorgänge', 1) and chip('check', 'Zu prüfen', 5) and chip('tidy', 'Aufräumen', 43)
      and 'aria-current="page" data-mail-view="open">Was ist offen?' in body and 'Aktion Kältemittel bis Freitag' not in body,
      'Sections, counts per rank and for tidying up, the active view; advertising with a deadline only under "Aufräumen" (C); the newest unread'
      ' message of each new series is open to check only, not counted under "Aufräumen"')
check('>· Kundendienst<' in body and '>· Unterwegs<' in body and 'Seit meiner letzten Durchsicht' in body and 'Durchsicht abschließen' in body, 'Combined view names the mailbox of each row; review controls')
check('Ungelesen und noch nicht mit KI geprüft in Unterwegs: 3' in body and f'mailbox={own}&amp;aistate=unchecked' in body, 'Unchecked messages point to the existing check')
since = owner.get('/mail/index?view=open&since=1')[1]
check('Anfrage Kühlzelle' not in since and 'Ältere offene Vorgänge ausgeblendet: 1.' in since and 'Störung Kühlraum' in since, 'Since the last review: the request read before is counted apart')
one = owner.get(f'/mail/index?mailbox={own}&view=open')[1]
check('Reklamation Verdampfer' not in one and 'Störung Kühlraum' in one and 'Nachrichten: 7' in one, 'One mailbox only')
check(reader.get('/mail/index?view=open')[0] == 200 and 'Reklamation Verdampfer' in reader.get('/mail/index?view=open')[1] and 'Störung Kühlraum' not in reader.get('/mail/index?view=open')[1]
      and 'name="mark"' not in reader.get('/mail/index?view=open')[1], 'A reader sees the shared open requests without actions')
check('Störung' not in foreign.get('/mail/index?view=open')[1] and switched.get('/mail/index?view=open')[0] == 403, 'Other tenant and tenant switch see nothing')
check(owner.get('/mail/index?view=open&since=2')[0] == 200 and owner.get(f'/mail/index?folder=999999&view=open')[0] == 404, 'Invalid values are ignored or not found')

# Into a message and back to the same view and page.
link = re.search(r'href="(/mail/index/message/id/%d\?[^"]+)"' % FAULT, body).group(1).replace('&amp;', '&')
message = owner.get(link)[1]
back = re.search(r'href="([^"]*\?[^"]*)">Zurück zur Liste', message).group(1).replace('&amp;', '&')
check('view=open' in link and query(back).get('view') == ['open'] and query(back).get('all') == ['1'], 'The message keeps the view for the way back')

# --- Aufräumen ------------------------------------------------------------------------------------------------------
status, tidy, _ = owner.get('/mail/index?view=tidy')
check(status == 200 and f'data-mail-group="{GROUP}"' in tidy and 'Alle 21 anzeigen' in tidy and tidy.count('data-mail-group=') == 5 and 'Geänderte Lieferbestätigung' not in tidy
      and 'Newsletter und Werbung' in tidy and 'Automatische Benachrichtigung' in tidy and 'Spam-Verdacht' in tidy and '43 Nachrichten zum Aufräumen von 5 Absendern oder Listen' in tidy
      and tidy.count('value="keep"') == 43, f'Tidy: the 43 one by one with "Behalten", five groups, 21 newsletters together (the newest is open): {tidy.count("data-mail-group=")}')
group = owner.get(f'/mail/index?view=tidy&group={urllib.parse.quote(GROUP)}')[1]
check(group.count('value="keep"') == 21 and 'Zurück zu allen Vorschlägen' in group and 'Geänderte Lieferbestätigung' not in group and 'Nachrichten: 21' in group, 'Group: 21 rows with "Behalten"')
# Why a mailbox offers no move, only "Behalten" (VM-158): "Unterwegs" has neither archive, spam nor trash folder, the owner
# may not move in the shared "Kundendienst" until it is granted, a mailbox without mail server says so; "Aktionen" with its
# trash folder needs no hint.
nomove = lambda body: sorted(re.findall(r'data-mail-nomove="(\w+)">([^<]*)</p>', body))
team_sql = lambda values: php(f"$db->update('mailbox', {values}, 'id = {team}'); echo 'null';")
check(nomove(tidy) == [('folders', 'Verschieben ist in „Unterwegs“ nicht möglich: Das Postfach hat keinen Archiv-, Spam- oder Papierkorbordner.'),
                       ('right', 'Verschieben ist in „Kundendienst“ nicht möglich: Ihnen fehlt das Recht dazu. Die Administration kann es unter „Postfächer verwalten“ vergeben.')]
      and nomove(Session(2205).get(f'/mail/index?mailbox={deals}&view=tidy')[1]) == [], f'Tidy names why a mailbox offers no move: {nomove(tidy)}')
php(f"$db->update('mailboxuser', ['canmove' => 1], 'mailboxid = {team} AND userid = 2201'); echo 'null';")
check(('folders', 'Verschieben ist in „Kundendienst“ nicht möglich: Das Postfach hat keinen Archiv-, Spam- oder Papierkorbordner.') in nomove(owner.get('/mail/index?view=tidy')[1]), 'Granted the move, only its folders are missing')
php(f"$db->update('mailboxuser', ['canmove' => 0], 'mailboxid = {team} AND userid = 2201'); echo 'null';")
team_sql("['imaphost' => null]")
check(('server', 'Verschieben ist in „Kundendienst“ nicht möglich: Das Postfach ist mit keinem Mailserver verbunden.') in nomove(owner.get('/mail/index?view=tidy')[1])
      and ('server', 'Messages in “Kundendienst” cannot be moved: the mailbox is not connected to a mail server.') in nomove(Session(2201, locale='en_US').get('/mail/index?view=tidy')[1]), 'Without a mail server, in German and English')
team_sql("['imaphost' => 'mail.test']")
OFFER = ids['Sonderangebot Kältemittel']
ADVERT = ids['Aktion Kältemittel bis Freitag']
row = lambda body, id: re.search(r'<tr class="[^"]*" data-mail-row="%d">(.*?)</tr>' % id, body, re.S).group(1)
# Advertising with a deadline the AI named and urgency it left unclear (1.3.1): to check with both reasons, no hold.
check('Zu prüfen: Frist genannt – Aktionsende? · Dringlichkeit unklar' in row(tidy, ADVERT) and 'value="keep"' in row(tidy, ADVERT), 'Advertising with a named deadline and unclear urgency: a doubt with its reasons')
single, home = owner.get('/mail/index?view=single')[1], owner.get('/mail/index')[1]
# The series never read before (22 newsletters, 12 notices, 6 shared newsletters) are not checked with AI yet: their
# headers alone decide nothing, so they are to check as well, one by one (VM-63); the newest of each is open to check
# only, and so not here.
UNCHECKED = 21 + 11 + 5
check('data-mail-tidy-switch' in tidy and 'aria-current="page" data-mail-switch="tidy">Alle <strong>43</strong></a>' in tidy and f'data-mail-switch="single">Zu prüfen <strong>{2 + UNCHECKED}</strong></a>' in tidy
      and 'Zu prüfen: Datei unbekannter Art' in row(tidy, OFFER) and tidy.count('Zu prüfen: ') == 2 + UNCHECKED and tidy.count('Zu prüfen: noch nicht mit KI geprüft') == UNCHECKED
      and 'Zu prüfen: noch nicht mit KI geprüft' in row(tidy, NEWS[0]) and 'data-mail-view="single"' not in tidy
      and home.count(f'data-mail-row="{OFFER}"') == 1 and 'Zu prüfen: Datei unbekannter Art' in row(home, OFFER),
      'Advertising only the AI recognized: in the group of its sender, its file to check with the reason, once on the start view')
check(single.count('data-mail-row="') == 2 + UNCHECKED and 'Sonderangebot Kältemittel' in single and f'aria-current="page" data-mail-switch="single">Zu prüfen <strong>{2 + UNCHECKED}</strong></a>' in single
      and 'value="keep"' in row(single, OFFER) and 'value="keep"' in row(single, NEWS[0]) and 'Spam-Verdacht' not in single, 'Its part to check: only those to check, with "Behalten"')
check(owner.get('/mail/index?view=single&group=' + urllib.parse.quote(GROUP))[0] == 200 and owner.get('/mail/index?view=single&group=' + urllib.parse.quote(GROUP))[1].count('data-mail-row="') == 2 + UNCHECKED, 'No group in the part to check')
check(owner.get('/mail/index?view=tidy&group=1.news.' + 'a' * 64)[0] == 200 and 'Zurück zu allen Vorschlägen' not in owner.get('/mail/index?view=tidy&group=x')[1]
      and 'Kälte-News' not in reader.get(f'/mail/index?view=tidy&group={urllib.parse.quote(GROUP)}')[1], 'A foreign group shows nothing, an invalid one the overview')

# --- Marks: POST with the token, rights at execution, back to the same list -------------------------------------------
fields = {'id': NEWS[3], 'mark': 'keep', 'view': 'tidy', 'group': GROUP}
refusals = {
    'GET': owner.get(f'/mail/index/mark?id={NEWS[3]}&mark=keep')[0], 'no token': owner.post('/mail/index/mark', fields, token=False)[0],
    'reader': reader.post('/mail/index/mark', {'id': COMPLAINT, 'mark': 'important'})[0], 'other tenant': foreign.post('/mail/index/mark', fields)[0],
    'non-member': editor.post('/mail/index/mark', fields)[0], 'invalid id': owner.post('/mail/index/mark', {'id': 'x', 'mark': 'important'})[0],
    'invalid mark': owner.post('/mail/index/mark', {'id': NEWS[3], 'mark': 'later'})[0], 'done shared': editor.post('/mail/index/mark', {'id': COMPLAINT, 'mark': 'done'})[0]}
check(refusals == {'GET': 405, 'no token': 403, 'reader': 403, 'other tenant': 404, 'non-member': 404, 'invalid id': 404, 'invalid mark': 404, 'done shared': 404}
      and marks() == [], f'Refused: GET, no token, reader, other tenant, non-member, invalid id or mark, done in a shared mailbox {refusals} {marks()}')
answer = owner.post('/mail/index/mark', fields)
target = query(location(answer))
check(answer[0] == 302 and target.get('view') == ['tidy'] and target.get('group') == [GROUP] and target.get('notice') == ['mark_keep'] and marks() == {str(NEWS[3]): 'keep'}, 'Behalten: back to the group')
start = owner.get('/mail/index')[1]
check(owner.get(f'/mail/index?view=tidy&group={urllib.parse.quote(GROUP)}')[1].count('value="keep"') == 20 and 'Kälte-News KW 4' not in owner.get('/mail/index?view=open')[1]
      and start.count(f'data-mail-row="{NEWS[3]}"') == 1 and start.index('Weitere Nachrichten') < start.index(f'data-mail-row="{NEWS[3]}"') and chip('tidy', 'Aufräumen', 42, start),
      'Out of tidying up, not urgent: once among the further messages of the start view, one fewer to tidy up')
# Without reloading ("Behalten" from a list to tidy up, js/mail.js): the same POST with its token answers with the text, the
# numbers and the move offers of the list it names; its undo removes the mark again.
status, undone = owner.script('/mail/index/mark', {'id': NEWS[3], 'mark': 'clear', 'view': 'tidy', 'all': '1'})
again = owner.script('/mail/index/mark', {'id': NEWS[3], 'mark': 'keep', 'view': 'tidy', 'all': '1'})
check(status == 200 and undone['ok'] is True and undone['mark'] == 'clear' and undone['counts']['tidy'] == 43 and undone['counts']['single'] == 2 + UNCHECKED and again[0] == 200 and again[1]['counts']['tidy'] == 42
      and again[1]['message'].startswith('Behalten.') and again[1]['offers'] == {'list': None, 'tidy': None} and marks() == {str(NEWS[3]): 'keep'}
      and owner.script('/mail/index/mark', {'id': NEWS[3], 'mark': 'clear', 'view': 'tidy'}, token=False)[0] == 403 and reader.script('/mail/index/mark', {'id': COMPLAINT, 'mark': 'keep'})[0] == 403
      and foreign.script('/mail/index/mark', {'id': NEWS[3], 'mark': 'clear'})[0] == 404 and marks() == {str(NEWS[3]): 'keep'}, f'Behalten and its undo without reloading: {undone} {again}')
# Why not and "Zum Aufräumen" (M-02a): a kept newsletter says why it stays; a plain request is marked to tidy up from its page
# and back again; a reader of the shared mailbox gets no such form.
kept = row(start, NEWS[3])
check('Nicht zum Aufräumen: als „Behalten“ markiert' in kept and 'Behalten aufheben' in kept and 'value="tidy"' not in kept, 'A kept newsletter names why it is not suggested')
plain = owner.get(f'/mail/index/message/id/{PLAIN}?mailbox={own}')[1]
check('class="dw-mail-mark-one"' in plain and 'name="mark" value="tidy"' in plain and '>Zum Aufräumen</button>' in plain and 'Nicht zum Aufräumen' not in plain
      and 'class="dw-mail-mark-one"' not in reader.get(f'/mail/index/message/id/{COMPLAINT}?mailbox={team}')[1], 'The message page offers "Zum Aufräumen" to who may mark, not to a reader')
answer = owner.post('/mail/index/mark', {'id': PLAIN, 'mark': 'tidy', 'mailbox': own})
tidyview = owner.get('/mail/index?view=tidy')[1]
plain = owner.get(f'/mail/index/message/id/{PLAIN}?mailbox={own}')[1]
check(answer[0] == 302 and query(location(answer)).get('notice') == ['mark_tidy'] and marks() == {str(NEWS[3]): 'keep', str(PLAIN): 'tidy'} and 'Von Hand zum Aufräumen markiert' in row(tidyview, PLAIN)
      and 'Aufräumen aufheben' in row(tidyview, PLAIN) and 'value="keep"' not in row(tidyview, PLAIN) and 'Rückfrage Wartungsvertrag' not in owner.get('/mail/index?view=open')[1]
      and 'name="mark" value="clear"' in plain and '>Aufräumen aufheben</button>' in plain and 'Von Hand zum Aufräumen markiert' in plain, 'Marked to tidy up: suggested by hand, not open, undo offered')
check('Zum Aufräumen markiert.' in owner.get(location(answer).replace(address, ''))[1], 'The notice after marking')
answer = owner.post('/mail/index/mark', {'id': PLAIN, 'mark': 'clear', 'mailbox': own})
check(answer[0] == 302 and marks() == {str(NEWS[3]): 'keep'} and 'Rückfrage Wartungsvertrag' in owner.get('/mail/index?view=open')[1], 'Undone: open again')
answer = owner.post('/mail/index/mark', {'id': PLAIN, 'mark': 'done', 'view': 'open', 'all': '1'})
check(answer[0] == 302 and query(location(answer)).get('view') == ['open'] and query(location(answer)).get('all') == ['1'] and 'folder' not in query(location(answer)) and 'Rückfrage Wartungsvertrag' not in owner.get('/mail/index?view=open')[1], 'Done: gone from the open view')
answer = editor.post('/mail/index/work', {'id': COMPLAINT, 'op': 'done', 'revision': php(f"echo json_encode((int)$db->fetchOne('SELECT workrevision FROM mailmessage WHERE id = {COMPLAINT}'));"), 'view': 'open'})
check(answer[0] == 302 and query(location(answer)).get('view') == ['open'] and 'Reklamation Verdampfer' not in owner.get('/mail/index?view=open')[1], 'A shared request done by the team leaves everybody\'s open view')

# --- Finishing a review --------------------------------------------------------------------------------------------
upto = re.search(r'name="upto" value="(\d+)"', owner.get('/mail/index?view=open&since=1')[1]).group(1)
check(owner.get('/mail/index/review')[0] == 405 and owner.post('/mail/index/review', {'upto': upto}, token=False)[0] == 403 and owner.post('/mail/index/review', {'upto': 'x'})[0] == 404
      and review() == REQUEST, 'Review refused: GET, no token, invalid mark')
answer = owner.post('/mail/index/review', {'upto': upto, 'view': 'open', 'since': '1'})
check(answer[0] == 302 and query(location(answer)).get('since') == ['1'] and query(location(answer)).get('notice') == ['reviewed'] and review() == php(f"echo json_encode((int)$db->fetchOne('SELECT MAX(id) FROM mailmessage WHERE mailboxid = {own}'));"), 'Review finished, back to the same view')
check('Seit Ihrer letzten Durchsicht ist nichts Offenes eingegangen.' in owner.get('/mail/index?view=open&since=1')[1], 'Nothing new since the review')
check(fingerprint() == before, 'No AI work item or usage changed by any page, filter, mark or review')

english = Session(2201, locale='en_US').get('/mail/index?view=open')[1]
check('What is open?' in english and 'Tidy up' in english and 'Since my last review' in english and 'Finish review' in english, 'English')

# The time of a message in the list (VM-78): the time only for today, day and month for this year, otherwise the date;
# the full date and time stay in its title.
def list_times(page):
    return re.findall(r'<td class="dw-mail-list__date"[^>]*><time datetime="[^"]+" title="([^"]+)">([^<]+)</time>', page)
def list_time_fits(title, shown, locale):
    date, clock = title.rsplit(', ', 1)
    if re.fullmatch(r'\d{1,2}:\d{2}( [AP]M)?', shown.replace('\u202f', ' ')):
        return clock == shown
    if locale == 'de' and re.fullmatch(r'(\d{1,2})\. \w+\.?', shown):
        return int(shown.split('.')[0]) == int(date.split('.')[0]) and date.endswith('.' + str(time.localtime().tm_year))
    if locale == 'en' and re.fullmatch(r'[A-Z][a-z]{2} \d{1,2}', shown):
        return date.startswith(shown + ',') and date.endswith(str(time.localtime().tm_year))
    return shown == date
# Three rows of the open view take a time of today, another day of this year and an earlier year, relative to the test date,
# so that every form is shown on every day of the year (VM-225): the other day is yesterday at noon, on 1 January tomorrow
# at noon (a message dated ahead by its sender). Their times are put back afterwards.
moved = [int(value) for value in re.findall(r'data-mail-row="(\d+)"', owner.get('/mail/index?view=open')[1])][:3]
saved = php(f"echo json_encode($db->fetchPairs('SELECT id, receivedutc FROM mailmessage WHERE id IN ({','.join(map(str, moved))})'));")
today = datetime.date.today()
other = today - datetime.timedelta(days=1) if today.timetuple().tm_yday > 1 else today + datetime.timedelta(days=1)
when = [datetime.datetime.now(datetime.timezone.utc) - datetime.timedelta(minutes=1), datetime.datetime(other.year, other.month, other.day, 11, tzinfo=datetime.timezone.utc),
        datetime.datetime(today.year - 1, 6, 15, 11, tzinfo=datetime.timezone.utc)]
for row, at in zip(moved, when):
    php(f"$db->update('mailmessage', ['receivedutc' => '{at:%Y-%m-%d %H:%M:%S}'], 'id = {row}'); echo 'null';")
german, english_times = list_times(owner.get('/mail/index?view=open')[1]), list_times(Session(2201, locale='en_US').get('/mail/index?view=open')[1])
for row, at in saved.items():
    php(f"$db->update('mailmessage', ['receivedutc' => {json.dumps(at)}], 'id = {int(row)}'); echo 'null';")
forms = lambda times: {'time' if re.fullmatch(r'\d{1,2}:\d{2}( [AP]M)?', shown.replace('\u202f', ' ')) else 'date' if re.search(r'\d{4}', shown) else 'day' for title, shown in times}
check(len(moved) == 3 and all(list_time_fits(title, shown, 'de') for title, shown in german) and all(list_time_fits(title, shown, 'en') for title, shown in english_times)
      and forms(german) == forms(english_times) == {'time', 'day', 'date'}, f'List times: short form with the full date in the title: {german[:4]} {english_times[:4]}')

# --- Headless Chromium -----------------------------------------------------------------------------------------------
script = r'''
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');const T=TEXT;
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 let step='start';const load=(action,name)=>new Promise((resolve,reject)=>{step=name||step;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step)),15000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,300)};action()});
 const doc=()=>frame.contentDocument;const overflow=()=>doc().documentElement.scrollWidth>frame.clientWidth+1;const small=frame.clientWidth<768;
 const tall=(el)=>el&&el.getBoundingClientRect().height>=(small?44:30);
 const wait=(test,name)=>new Promise((resolve,reject)=>{step=name;const end=Date.now()+15000;const poll=()=>{if(test())return setTimeout(resolve,100);if(Date.now()>end)return reject(new Error('Timeout at '+step));setTimeout(poll,100)};poll()});
 const keeps=()=>[...doc().querySelectorAll('.dw-mail-row-action button')].filter(b=>b.textContent===T.keep&&!b.closest('tr').hidden);
 try {
  await load(()=>frame.src='/mail/index?actor=2201&tenant=1&locale=LOCALE','list');
  const tab=[...doc().querySelectorAll('.dw-mail-views__item')].find(a=>a.textContent.startsWith(T.open));
  // The phone start view shows the answers at a glance in place of the tabs: there the way to the open tasks is its title.
  const answers=small&&doc().querySelector('[data-mail-answers]'),allOpen=answers&&answers.querySelector('.dw-mail-answers__all');
  check(tab&&(answers?allOpen&&allOpen.getClientRects().length>0&&allOpen.getBoundingClientRect().height>=24&&new URL(allOpen.href).searchParams.get('view')==='open'&&!tab.getClientRects().length:tall(tab))&&!overflow(),'Tabs');
  const shown=[...doc().querySelectorAll('tr[data-mail-row]')].map(r=>r.getAttribute('data-mail-row'));
  check(doc().querySelectorAll('[data-mail-groups] tr[data-mail-row]').length===10&&new Set(shown).size===shown.length,'Start view: the latest ten to tidy up, every message once');
  // The open view of this place, as its tab names it (on the phone start view the tab is not shown; its list is the same).
  await load(()=>answers?frame.src=tab.href:tab.click(),'open view');
  const rows=[...doc().querySelectorAll('.dw-mail-list tbody tr:not(.dw-mail-list__section)')];
  check(rows.length===9&&rows[0].textContent.includes('Lieferbestätigung')&&doc().querySelector('.dw-mail-list__section th').textContent===T.due&&!overflow(),'Ranked rows');
  const notes=[...doc().querySelectorAll('.dw-mail-reason__deadline .dw-mail-muted')];
  check(notes.length>0&&notes.every(n=>frame.contentWindow.getComputedStyle(n).display==='inline'),'The source of a deadline runs on in its reason line: '+notes.length);
  // Decisions of a row (block 2): one suggested decision stands out from the other row actions; the others open under
  // "Nächste Handlung" in the cell, each a touch target within it.
  const suggested=rows.map(r=>r.querySelectorAll('.dw-mail-row-action [data-mail-decision], .dw-mail-row-action[data-mail-decision]'));
  const more=doc().querySelector('.dw-mail-row-more');const view=frame.contentWindow;
  check(suggested.every(found=>found.length<=1)&&suggested.some(found=>found.length===1&&Number(view.getComputedStyle(found[0]).fontWeight)>=600)&&more&&tall(more.querySelector('summary')),'One suggested decision per row, the others folded');
  more.querySelector('summary').click();
  const cell=more.closest('td').getBoundingClientRect();const items=[...more.querySelectorAll('form button')];
  check(more.open&&items.length>2&&items.every(b=>{const box=b.getBoundingClientRect();return tall(b)&&box.left>=cell.left-1&&box.right<=cell.right+1})&&!overflow(),'Nächste Handlung opens in its cell: '+items.length);
  more.querySelector('summary').click();
  // The state of a shared row stays clear of its further decisions while they are open (VM-152 with block 2).
  const team=rows.find(r=>r.querySelector('.dw-mail-list__work .dw-mail-state')&&r.querySelector('.dw-mail-row-more'));
  team.querySelector('.dw-mail-row-more > summary').click();
  const pill=team.querySelector('.dw-mail-list__work .dw-mail-state').getBoundingClientRect();
  check([...team.querySelectorAll('.dw-mail-row-more form button')].every(b=>{const box=b.getBoundingClientRect();return box.bottom<=pill.top||pill.bottom<=box.top||box.right<=pill.left||pill.right<=box.left}),'The state clear of the open decisions of its row');
  team.querySelector('.dw-mail-row-more > summary').click();
  check(doc().body.textContent.includes(T.deadline),'Deadline in its own words');
  const link=rows[0].querySelector('a');
  await load(()=>link.click(),'message');
  const back=[...doc().querySelectorAll('a')].find(a=>a.textContent===T.back);
  await load(()=>back.click(),'back');
  check(doc().querySelector('.dw-mail-views__item.is-active').textContent.startsWith(T.open),'Back in the open view');
  const done=[...doc().querySelectorAll('.dw-mail-row-action button')].find(b=>b.textContent===T.done);
  check(done&&tall(done),'Done button');
  await load(()=>done.click(),'done');
  check(doc().querySelector('.dw-alert--success')&&doc().querySelectorAll('.dw-mail-list tbody tr:not(.dw-mail-list__section)').length===8,'Done, one fewer, still the combined list');
  const tidy=[...doc().querySelectorAll('.dw-mail-views__item')].find(a=>a.textContent.startsWith(T.tidy));
  await load(()=>tidy.click(),'tidy');
  check(doc().querySelectorAll('tbody tr[data-mail-row]').length===43&&!doc().querySelector('[data-mail-tidy-groups]').open&&doc().querySelectorAll('[data-mail-group]').length===5&&!overflow(),'Tidy: every message, the groups on demand');
  const doubt=doc().querySelector('[data-mail-doubt-reason]');
  check(doubt&&doubt.textContent.startsWith(T.doubt)&&doc().querySelector('[data-mail-tidy-switch] [aria-current="page"]'),'The one to check with its reason, the switch to the part to check');
  const advert=doc().querySelector('tr[data-mail-row="ADVERT"]'),reason=advert&&advert.querySelector('[data-mail-doubt-reason]');
  check(reason&&reason.textContent.includes(T.offer)&&reason.textContent.includes(T.urgency)&&!overflow(),'Advertising with a deadline and unclear urgency: both reasons named');
  doc().querySelector('[data-mail-tidy-groups] summary').click();
  const show=doc().querySelector('[data-mail-group="GROUP"] a.dw-btn');
  await load(()=>show.click(),'group');
  const keep=keeps();
  check(keep.length===21&&tall(keep[0])&&!overflow(),'Group rows with Behalten');
  // Behalten without reloading and without a question: the row leaves, the focus is on the next one, "Behalten. Rückgängig".
  const kept=keep[0].closest('tr'),next=keep[1].closest('tr');
  keep[0].click();
  await wait(()=>[...doc().querySelectorAll('.dw-mail-toast--done button')].some(b=>b.textContent===T.undo),'keep');
  check(kept.hidden&&next.contains(doc().activeElement)&&doc().querySelector('.dw-mail-toast--done').textContent.startsWith(T.kept)&&keeps().length===20&&!overflow(),'Kept: row gone, focus on the next row, undo offered');
  [...doc().querySelectorAll('.dw-mail-toast--done button')].find(b=>b.textContent===T.undo).click();
  await wait(()=>!kept.hidden,'undo');
  check(keeps().length===21&&kept.contains(doc().activeElement),'Undone: the row is back with the focus');
  keeps()[0].click();
  await wait(()=>[...doc().querySelectorAll('.dw-mail-toast--done button')].some(b=>b.textContent===T.undo),'keep again');
  await load(()=>frame.contentWindow.location.reload(),'reload');
  check(keeps().length===20,'One taken out, still in the group');
  await load(()=>frame.src='/mail/index?view=open&since=1&actor=2201&tenant=1&locale=LOCALE','since');
  const finish=[...doc().querySelectorAll('button')].find(b=>b.textContent===T.finish);
  await load(()=>finish.click(),'review');
  check(doc().querySelector('.dw-alert--success')&&doc().querySelector('.dw-mail-views__item.is-active')&&!overflow(),'Review finished');
  // The move bar of a list to tidy up (Aktionen of 2205): the candidates to check are never ticked by the tick of the page or
  // by "all"; one goes along only by its own tick (add); shown again, "all" holds without them. Nothing is moved here.
  const bar2=async(name)=>{await load(()=>frame.src='/mail/index?mailbox=DEALS&view=tidy&actor=2205&tenant=1&locale=LOCALE',name);const page=doc().querySelector('[data-mail-pick-all]'),form=page&&doc().getElementById(page.getAttribute('data-mail-pick-all'));
   const picks=form?[...doc().querySelectorAll('input[name="pick[]"]')].filter(p=>p.getAttribute('form')===form.id):[];return {page,form,all:form&&form.querySelector('[data-mail-move-all]'),count:()=>form.querySelector('[data-mail-move-count]').textContent,
   add:()=>form.querySelector('input[name=add]').value,doubts:picks.filter(p=>p.hasAttribute('data-mail-doubt')),plain:picks.filter(p=>!p.hasAttribute('data-mail-doubt'))};};
  let deal=await bar2('deals');
  check(deal.form&&deal.all&&deal.doubts.length===2&&deal.plain.length===3&&!doc().body.textContent.includes('Angebot dringend')&&!overflow(),'Deals: three clear, two to check, the urgent one not offered');
  deal.page.click();
  check(deal.plain.every(p=>p.checked)&&deal.doubts.every(p=>!p.checked)&&deal.count()==='3','The tick of the page leaves the two to check unticked');
  // Its label counts what it ticks and names those to check apart (P5).
  const said=(deal.page.closest('label')||{textContent:''}).textContent.match(/\d+/g)||[],apart=deal.page.closest('label')&&deal.page.closest('label').querySelector('[data-mail-pick-doubts]');
  check(said[0]==='3'&&said[1]==='2'&&apart&&apart.textContent.includes('2'),'The label of the page tick: 3, and 2 to check apart: '+said);
  deal.page.click();
  deal.all.click();
  check(deal.all.checked&&deal.plain.every(p=>p.checked)&&deal.doubts.every(p=>!p.checked)&&deal.count()==='3'&&deal.add()==='','All: the clear ones, no candidate to check');
  deal.doubts[0].click();
  check(deal.count()==='4'&&deal.add()===deal.doubts[0].value&&!deal.doubts[1].checked,'One to check ticked by itself goes along alone');
  deal.doubts[0].click();
  check(deal.count()==='3'&&deal.add()==='','Unticked again: out');
  deal=await bar2('deals again');
  check(deal.all.checked&&deal.plain.every(p=>p.checked)&&deal.doubts.every(p=>!p.checked)&&deal.count()==='3'&&deal.add()==='','Shown again: all still without the candidates to check');
  // A decision taken in a row returns to the same list with its notice where the row was; "Rückgängig" there keeps its width
  // beside or below the text (block 2) and takes the decision back.
  await load(()=>frame.src='/mail/index?view=open&actor=2201&tenant=1&locale=LOCALE','open view for a decision');
  const tomorrow=doc().querySelector('button[data-mail-decision="followup:tomorrow"]');
  check(tomorrow,'A row offers a follow-up tomorrow');
  await load(()=>tomorrow.form.requestSubmit(),'decision in the row');
  const notice=doc().getElementById('mail-decided');const undo=notice&&notice.querySelector('[data-mail-decided-undo]');
  check(notice&&undo&&tall(undo)&&undo.scrollWidth<=undo.clientWidth+1&&undo.getBoundingClientRect().height<(small?60:44)&&!overflow(),'Notice of the decision, its undo button in one line');
  check(frame.contentWindow.location.hash==='#mail-decided'&&notice.getBoundingClientRect().top>=48&&notice.getBoundingClientRect().bottom<=frame.contentWindow.innerHeight,'The notice jumped to with the list above it: '+Math.round(notice.getBoundingClientRect().top)+' px, scrolled '+Math.round(frame.contentWindow.scrollY));
  await load(()=>undo.form.requestSubmit(),'undo');
  const restored=doc().getElementById(frame.contentWindow.location.hash.slice(1));
  check(frame.contentWindow.location.search.includes('notice=decided_back')&&restored&&restored.getBoundingClientRect().top>=48,'Taken back: '+frame.contentWindow.location.search+frame.contentWindow.location.hash+' at '+(restored&&Math.round(restored.getBoundingClientRect().top))+' px, scrolled '+Math.round(frame.contentWindow.scrollY));
  // On through the open view (block 3): a message names the next open one of the same list beside the way back, on one
  // line with its subject cut; the last one says that none follows; a decision on the message page offers the way on.
  await load(()=>frame.src='/mail/index?view=open&actor=2201&tenant=1&locale=LOCALE','open view for the way on');
  const listed=[...doc().querySelectorAll('.dw-mail-list tbody tr[data-mail-row]')];
  await load(()=>listed[listed.length-1].querySelector('a[href*="/message/"]').click(),'last open message');
  const end=doc().querySelector('.dw-mail-pager [data-mail-next-end]');
  check(end&&!doc().querySelector('[data-mail-next]')&&end.getBoundingClientRect().right<=frame.contentWindow.innerWidth&&!overflow(),'The last open message: none follows');
  await load(()=>frame.src='/mail/index?view=open&actor=2201&tenant=1&locale=LOCALE','open view again');
  const before=[...doc().querySelectorAll('.dw-mail-list tbody tr[data-mail-row]')].map(row=>row.dataset.mailRow),after=before[1];
  await load(()=>doc().querySelector('.dw-mail-list tbody tr[data-mail-row] a[href*="/message/"]').click(),'first open message');
  const onward=doc().querySelector('.dw-mail-pager [data-mail-next]'),cut=onward&&onward.querySelector('.dw-mail-pager__subject'),back2=doc().querySelector('.dw-mail-pager__back');
  check(onward&&onward.dataset.mailNext===after&&onward.title!==''&&cut&&frame.contentWindow.getComputedStyle(cut).whiteSpace==='nowrap'&&onward.getBoundingClientRect().height<(small?60:32)
    &&onward.getBoundingClientRect().right<=frame.contentWindow.innerWidth&&back2&&(!small||tall(onward)&&tall(back2))&&!overflow(),'The next open message beside the way back: '+(onward&&onward.dataset.mailNext));
  await load(()=>onward.click(),'next open message');
  check(frame.contentWindow.location.pathname.includes('/id/'+after),'On at the next open message: '+frame.contentWindow.location.pathname);
  // The decisions of its row at the top of the message page (block 4): in the work bar of a shared mailbox, leading its actions
  // in one row with Erledigen on the desktop, the emphasized one first, the menu opening in place beside it and never wider than
  // a column of buttons; a decision there lands on its notice with some of the page above it, and "Rückgängig" takes it back.
  const decide=doc().querySelector('[data-mail-decide]'),lead=decide&&decide.firstElementChild,menu=decide&&decide.querySelector('.dw-mail-row-more'),opener=menu&&menu.querySelector(':scope > summary');
  const bar=decide&&decide.closest('.dw-mail-work'),workDone=bar&&[...bar.querySelectorAll('.dw-mail-work__actions > form:not(.dw-mail-work__assign) .dw-btn')].find(b=>!decide.contains(b));
  const leadButton=lead&&(lead.matches('form')?lead.querySelector('.dw-btn'):lead===menu?opener:lead);
  // Buttons side by side share top and height (also on the phone); on the desktop all three stand in one row.
  const workRow=()=>{const boxes=[leadButton,opener,workDone].map(b=>b.getBoundingClientRect());return boxes.every(a=>boxes.every(b=>a.bottom<=b.top||b.bottom<=a.top||Math.abs(a.top-b.top)<1&&Math.abs(a.height-b.height)<1))&&(small||boxes.every(b=>Math.abs(b.top-boxes[2].top)<1));};
  check(bar&&workDone&&parseFloat(frame.contentWindow.getComputedStyle(bar).borderTopWidth)>=1&&parseFloat(frame.contentWindow.getComputedStyle(decide).borderTopWidth)===0&&opener&&(lead===menu||lead.matches('.dw-mail-row-action'))&&tall(leadButton)&&tall(opener)
    &&workRow()&&!overflow(),'The decisions at the top of the message page, in one row with the work actions: '+(workDone&&workDone.textContent));
  opener.click();
  const menuItems=[...menu.querySelectorAll(':scope > form .dw-btn')],frameBox=(bar||decide).getBoundingClientRect(),opened=menu.getBoundingClientRect(),column=28*parseFloat(frame.contentWindow.getComputedStyle(doc().documentElement).fontSize);
  check(menu.open&&menuItems.length&&menuItems.every(b=>tall(b)&&b.getBoundingClientRect().right<=frameBox.right+1)&&opened.width<=column+1&&(small||lead===menu||Math.abs(opened.top-lead.getBoundingClientRect().top)<2&&Math.abs(workDone.getBoundingClientRect().top-lead.getBoundingClientRect().top)<2)&&!overflow(),'The menu open in place beside the decision: '+Math.round(opened.width)+' px');
  opener.click();
  const onPage=decide.querySelector('button[data-mail-decision="followup:tomorrow"]');
  check(onPage,'The message page offers a follow-up tomorrow among its decisions');
  await load(()=>onPage.form.requestSubmit(),'decision on the message page');
  const decided=doc().getElementById('mail-decided'),undone=decided&&decided.querySelector('[data-mail-decided-undo]');
  check(frame.contentWindow.location.pathname.includes('/id/'+after)&&frame.contentWindow.location.hash==='#mail-decided'&&undone&&decided.getBoundingClientRect().top>=48&&decided.getBoundingClientRect().bottom<=frame.contentWindow.innerHeight&&!overflow(),
    'The notice of a decision on the message page with the page above it: '+frame.contentWindow.location.pathname+frame.contentWindow.location.hash+' at '+(decided&&Math.round(decided.getBoundingClientRect().top))+' px');
  await load(()=>undone.form.requestSubmit(),'undo on the message page');
  check(frame.contentWindow.location.pathname.includes('/id/'+after)&&!doc().getElementById('mail-decided'),'Taken back on the message page: '+frame.contentWindow.location.pathname);
  const removal=()=>[...doc().querySelectorAll('.dw-mail-follow__form')].find(form=>form.elements.op.value==='followup'&&form.querySelector('button[value="none"]'));
  const later=doc().querySelector('.dw-mail-follow__form button[value="tomorrow"]');
  check(later&&!removal(),'The message offers a follow-up tomorrow and has none yet');
  const matter=later.closest('details');if(matter)matter.open=true;
  const labels=[...doc().querySelectorAll('.dw-mail-follow__form .dw-btn')];
  check(labels.length&&labels.every(b=>b.getBoundingClientRect().height>0&&b.scrollWidth<=b.clientWidth+1&&b.getBoundingClientRect().right<=frame.contentWindow.innerWidth)&&!overflow(),'The labels of the matter fit their buttons');
  await load(()=>later.form.requestSubmit(later),'follow-up on the message page');
  const way=doc().querySelector('.dw-alert > .dw-mail-notice-next');
  const spaced=a=>{const text=a.firstChild,range=doc().createRange();range.setStart(text,0);range.setEnd(text,text.textContent.trimEnd().length);return a.querySelector('[aria-hidden]').getBoundingClientRect().left-range.getBoundingClientRect().right>=2;};
  check(way&&way.dataset.mailNext!==after&&spaced(way)&&(!small||tall(way))&&way.scrollWidth<=way.clientWidth+1&&way.getBoundingClientRect().height<(small?60:32)&&!overflow(),'The notice of the decision offers the way on: '+(way&&way.dataset.mailNext));
  // The follow-up is taken away again, so the next width and language start from the same list.
  await load(()=>{const form=removal();form.requestSubmit(form.querySelector('button[value="none"]'));},'follow-up removed');
  check(!removal(),'Follow-up removed again');
  await load(()=>frame.src='/mail/index?view=open&actor=2201&tenant=1&locale=LOCALE','open view without the follow-up');
  const again=[...doc().querySelectorAll('.dw-mail-list tbody tr[data-mail-row]')];
  check(again.map(row=>row.dataset.mailRow).join()===before.join(),'Without the follow-up the open view as before: '+before.join()+' / '+again.map(row=>row.dataset.mailRow).join());
  result.textContent='PASS: tabs, ranked open view, message and back, done, tidy rows and groups, Behalten, review, move bar without doubts, a decision in a row and back, on through the open view, the decisions at the top of the message page';
 } catch (error) { result.textContent='FAIL after '+step+': '+error.message; }
})();
'''
texts = {'de_DE': {'open': 'Was ist offen?', 'tidy': 'Aufräumen', 'due': 'Überfällig oder heute fällig', 'deadline': '(„morgen“, Mail vom', 'back': 'Zurück zur Liste', 'done': 'Erledigt', 'keep': 'Behalten', 'finish': 'Durchsicht abschließen', 'kept': 'Behalten.', 'undo': 'Rückgängig', 'doubt': 'Zu prüfen: ', 'offer': 'Frist genannt – Aktionsende?', 'urgency': 'Dringlichkeit unklar'},
         'en_US': {'open': 'What is open?', 'tidy': 'Tidy up', 'due': 'Overdue or due today', 'deadline': '(“morgen”, message of', 'back': 'Back to the list', 'done': 'Done', 'keep': 'Keep', 'finish': 'Finish review', 'kept': 'Kept.', 'undo': 'Undo', 'doubt': 'To check: ', 'offer': 'deadline named – end of an offer?', 'urgency': 'urgency unclear'}}
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']


def shoot(name, path, width, height=None):
    target = shots/f'{name}-{width}.png'
    subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{height or (1300 if width > 500 else 2600)}', '--screenshot='+str(target),
                               '--user-data-dir='+str(work/f'chromium-triage-shot-{width}'), address+path], capture_output=True, timeout=60)
    check(target.stat().st_size > 5000, 'Screenshot ' + target.name)


# Opening a message marks it read for its user, which can change its place in the open view; every width and language starts
# from the read state before the first (the way on opens the last open message).
seen = base64.b64encode(json.dumps(php(f"echo json_encode($db->fetchAll('SELECT u.* FROM mailmessageuser u JOIN mailmessage m ON m.clientid = u.clientid AND m.id = u.mailmessageid WHERE u.userid = 2201 AND m.mailboxid IN ({own}, {team})'));")).encode()).decode()
unread = f"""$db->query('DELETE u FROM mailmessageuser u JOIN mailmessage m ON m.clientid = u.clientid AND m.id = u.mailmessageid WHERE u.userid = 2201 AND m.mailboxid IN ({own}, {team})');
foreach (json_decode(base64_decode('{seen}'), true) as $row) $db->insert('mailmessageuser', $row); echo 'null';"""
for locale, text in texts.items():
    for width in [1280, 390]:
        php(reset)
        php(unread)
        lang = locale[:2]
        q = f'actor=2201&tenant=1&locale={locale}'
        shoot(f'triage-open-{lang}', f'/mail/index?view=open&{q}', width)
        shoot(f'triage-tidy-{lang}', f'/mail/index?view=tidy&{q}', width)
        shoot(f'triage-group-{lang}', f'/mail/index?view=tidy&group={urllib.parse.quote(GROUP)}&{q}', width)
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:900px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>'
                                         % (width, script.replace('LOCALE', locale).replace('GROUP', GROUP).replace('ADVERT', str(ADVERT)).replace('DEALS', str(deals)).replace('TEXT', json.dumps(text, ensure_ascii=False))))
        browser = subprocess.run(chromium + ['--virtual-time-budget=60000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-triage-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=180)
        match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
        check(match and match.group(1).startswith('PASS:'), f'Browser {locale} {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
        print(f'{locale} {width}px: {match.group(1)}')
        shoot(f'triage-since-{lang}', f'/mail/index?view=open&since=1&notice=reviewed&{q}', width)
        shoot(f'triage-reader-{lang}', f'/mail/index?view=open&actor=2203&tenant=1&locale={locale}', width)
        shoot(f'triage-refused-{lang}', f'/mail/index?folder=999999&view=open&{q}', width, 700 if width > 500 else 1200)

# Load time in the browser (E3): the start, open and tidy view at 1280 and 390 px, in real time (no virtual time), from the
# request of the page to the end of loading the view in its frame (both in markup, so the page waits for it), reported to
# this check as in tests/mail/ai_load.py. The limit is that of the start view in tests/mail/timing.py (5000 ms); like there
# it is checked only when the suite runs alone (DEWAWI_MAIL_TIMING not "separate", tests/mail/timing.py runs this flow too);
# the times are always printed.
reports = []


class Report(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        reports.append(urllib.parse.unquote(self.path.split('?', 1)[1]))
        self.send_response(204)
        self.end_headers()

    def log_message(self, *args):
        pass


receiver = http.server.ThreadingHTTPServer(('127.0.0.1', 0), Report)
threading.Thread(target=receiver.serve_forever, daemon=True).start()
loads = {}
php(reset)
for width in [1280, 390]:
    for name, path in [('start', '/mail/index'), ('open', '/mail/index?view=open'), ('tidy', '/mail/index?view=tidy')]:
        reports.clear()
        (work/'browser.html').write_text(('<!doctype html><meta charset="utf-8"><script>function loaded(frame){const ms=Math.round(performance.now());let rows=-1;try{rows=frame.contentDocument.querySelectorAll("tr[data-mail-row]").length}catch(e){}'
                                       'fetch("%s?"+encodeURIComponent(JSON.stringify({ms,rows})),{mode:"no-cors"})}</script><iframe onload="loaded(this)" style="width:%dpx;height:900px;border:0" src="%s"></iframe>')
                                      % (f'http://127.0.0.1:{receiver.server_address[1]}/report', width, html.escape(f'{path}{"&" if "?" in path else "?"}actor=2201&tenant=1&locale=de_DE')))
        browser = subprocess.Popen(chromium + ['--user-data-dir='+str(work/f'chromium-triage-load-{width}'), address+'/browser.html'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        for _ in range(1200):
            if reports:
                break
            time.sleep(.05)
        browser.terminate()
        browser.wait(timeout=20)
        loads[f'{name}-{width}'] = json.loads(reports[0]) if reports else None
receiver.shutdown()
check(all(load and load['rows'] > 0 for load in loads.values()), f'Load times measured with rows shown: {loads}')
if os.environ.get('DEWAWI_MAIL_TIMING') != 'separate':
    check(all(load['ms'] < 5000 for load in loads.values()), f'The views load in the browser in time at 1280 and 390 px: {loads}')
print('load times (ms): ' + json.dumps({key: load['ms'] for key, load in loads.items()}))
check(fingerprint() == before, 'Still no AI work item or usage changed')
php(reset + "$db->query('DELETE FROM mailaiaccess WHERE clientid = 1');")
print(f'PASS: {checks} inbox triage flow checks; screenshots in {shots}')
