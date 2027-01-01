"""The hint of an empty personal mailbox (VM-226) over loopback HTTP with the real ACL and CSRF plugins: nothing open in its
start or open view while the team mailboxes of the user hold open messages names their number and the way to "Alle
Posteingänge › Was ist offen?", always the number of that tab for the same user; no hint without a team mailbox, after
leaving it, with something open in the personal mailbox, in a search, filter, other view or folder, and no number of another
tenant. One count more only in that case, none otherwise. No model is called, nothing is sent: hints are synthetic rows."""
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


# 3941 owns "Büro E" (nothing open) and edits "Team E" (two requests nobody took up); 3942 owns "Büro F" without a team
# mailbox; 3943 owns "Büro G" with an open message and edits "Team E"; 3944 owns "Büro H" and reads "Team E". 3945 works in
# tenant 2 with "Büro T" (nothing open) and "Team T" (one request).
seed = php(r"""
$now = gmdate('Y-m-d H:i:s');
$access = (bool)$db->fetchOne('SELECT 1 FROM mailaiaccess WHERE clientid = 1');
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 50, ?, ?, ?, 4)'
	. ' ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = 50, credential = COALESCE(credential, VALUES(credential)), modified = VALUES(modified)',
	[DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'fake-elsewhere-' . bin2hex(random_bytes(12))), $now, $now]);
foreach ([3941 => 1, 3942 => 1, 3943 => 1, 3944 => 1, 3945 => 2] as $user => $client) $db->insert('user', ['id' => $user, 'name' => 'Person ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$mailbox = static function (int $client, string $name, string $address, string $type, ?int $owner, array $members) use ($db, $now): int {
	$db->insert('mailbox', ['clientid' => $client, 'name' => $name, 'address' => $address, 'type' => $type, 'owneruserid' => $owner, 'aimode' => 'manual', 'created' => $now, 'imaphost' => 'mail.test', 'imapport' => 993,
		'imapsecurity' => 'tls', 'imapuser' => $address, 'credentialsource' => 'imap', 'syncenabled' => 1, 'syncstatus' => 'ok', 'lastsuccess' => $now, 'foldersync' => $now]);
	$box = (int)$db->lastInsertId();
	foreach ($members as $user => $canWork) $db->insert('mailboxuser', ['clientid' => $client, 'mailboxid' => $box, 'userid' => $user, 'canwork' => $canWork, 'created' => $now]);
	$db->insert('mailfolder', ['clientid' => $client, 'mailboxid' => $box, 'name' => 'INBOX', 'role' => 'inbox', 'pathdelimiter' => '/', 'uidvalidity' => 7, 'uidnext' => 900, 'servercount' => 80, 'pendingcount' => 0,
		'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
	// The owner's release of AI hints for the personal mailbox, as page_decide_http.py has it.
	if ($owner) $db->insert('mailboxlog', ['clientid' => $client, 'mailboxid' => $box, 'action' => 'ai_manual', 'actor' => $owner, 'created' => $now]);
	return $box;
};
$boxes = ['e' => $mailbox(1, 'Büro E', 'buero-e@mail.test', 'personal', 3941, [3941 => 0]), 'f' => $mailbox(1, 'Büro F', 'buero-f@mail.test', 'personal', 3942, [3942 => 0]),
	'g' => $mailbox(1, 'Büro G', 'buero-g@mail.test', 'personal', 3943, [3943 => 0]), 'h' => $mailbox(1, 'Büro H', 'buero-h@mail.test', 'personal', 3944, [3944 => 0]),
	'team' => $mailbox(1, 'Team E', 'team-e@mail.test', 'shared', null, [3941 => 1, 3943 => 1, 3944 => 0]),
	't' => $mailbox(2, 'Büro T', 'buero-t@mail.test', 'personal', 3945, [3945 => 0]), 'teamt' => $mailbox(2, 'Team T', 'team-t@mail.test', 'shared', null, [3945 => 1])];
$uid = 0;
$add = static function (int $client, int $box, string $subject, int $hours, array $values = []) use ($db, $now, &$uid): int {
	$uid++;
	$db->insert('mailmessage', $values + ['clientid' => $client, 'mailboxid' => $box, 'sourcekey' => hash('sha256', 'elsewhere' . $uid), 'source' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => $uid,
		'messageid' => "<elsewhere-$uid@mail.test>", 'subject' => $subject, 'fromname' => 'Kunde ' . $uid, 'fromaddress' => "kunde$uid@kunde.test", 'bodytext' => 'Text zu ' . $subject,
		'receivedutc' => gmdate('Y-m-d H:i:s', time() - $hours * 3600), 'seenatimport' => 1, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/elsewhere/' . $uid, 'rawsize' => 1,
		'rawsha256' => hash('sha256', 'elsewhere raw' . $uid), 'bulkkind' => '', 'created' => $now]);
	$message = (int)$db->lastInsertId();
	$db->insert('mailai', ['clientid' => $client, 'mailboxid' => $box, 'mailmessageid' => $message, 'rawsha256' => hash('sha256', 'elsewhere raw' . $uid), 'origin' => 'manual', 'requestedby' => 3941, 'state' => 'done',
		'category' => 'Angebotsanfrage', 'priority' => 'normal', 'reply' => 'ja', 'summary' => 'Zusammenfassung', 'created' => $now, 'requested' => $now, 'finished' => $now, 'checked' => $now]);
	return $message;
};
$add(1, $boxes['team'], 'Angebot Kühlraum', 20, ['workstate' => 'open']);
$add(1, $boxes['team'], 'Angebot Verdampfer', 10, ['workstate' => 'open']);
$add(1, $boxes['g'], 'Frage zum Angebot', 8);
$done = $add(1, $boxes['e'], 'Rechnung bezahlt', 5, ['mark' => 'done']);
$add(2, $boxes['teamt'], 'Angebot Tenant zwei', 6, ['workstate' => 'open']);
echo json_encode(['boxes' => $boxes, 'done' => $done, 'access' => $access]);
""")
boxes = seed['boxes']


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

one, other, busy, reading, foreign = Session(3941), Session(3942), Session(3943), Session(3944), Session(3945, tenant=2)
hint = lambda body: re.search(r'<p class="dw-alert dw-alert--info" role="status" data-mail-elsewhere="(\d+)">(.*?)</p>', body, re.S)
tab = lambda session: int(re.search(r'dw-mail-views__item--open[^"]*" href="[^"]*"[^>]*>[^<]*<strong class="dw-mail-views__count">(\d+)</strong>', session.get('/mail/index?all=1')[1]).group(1))
selects = lambda: php("echo json_encode((int)$db->fetchRow(\"SHOW GLOBAL STATUS LIKE 'Com_select'\")['Value']);")

# Nothing open in the own mailbox, two open requests in the team mailbox: the number of the tab and the way there, in the start
# and in the open view, linked to the open view of all inboxes, which opens and lists them.
for path in [f'/mail/index?mailbox={boxes["e"]}', f'/mail/index?mailbox={boxes["e"]}&view=open']:
    status, body, _ = one.get(path)
    found = hint(body)
    check(status == 200 and found and int(found.group(1)) == tab(one) == 2 and 'In Ihren Team-Postfächern: 2 offen.' in found.group(2)
          and 'href="/mail?all=1&amp;view=open">Alle Posteingänge ›</a>' in found.group(2) and body.count('data-mail-elsewhere=') == 1, f'Hint with the number of the tab: {path}')
status, body, _ = one.get('/mail?all=1&view=open')
check(status == 200 and 'Angebot Kühlraum' in body and 'Angebot Verdampfer' in body and not hint(body), 'The way leads to the open view of all inboxes, which shows them, without the hint')
english = Session(3941, locale='en_US')
found = hint(english.get(f'/mail/index?mailbox={boxes["e"]}')[1])
check(found and 'In your team mailboxes: 2 open.' in found.group(2) and '>All inboxes ›</a>' in found.group(2), 'English hint')

# A reader of the team mailbox: the number of the same tab for this user.
found = hint(reading.get(f'/mail/index?mailbox={boxes["h"]}')[1])
check(found and int(found.group(1)) == tab(reading), f'A reader: the number of their tab ({tab(reading)})')

# No hint: without a team mailbox, with something open in the own mailbox, in the team mailbox itself, in all inboxes, in a
# search, a filter, since the last review, the tidy view, a folder.
check(not hint(other.get(f'/mail/index?mailbox={boxes["f"]}')[1]) and not hint(other.get(f'/mail/index?mailbox={boxes["f"]}&view=open')[1]), 'No team mailbox: no hint')
check(not hint(busy.get(f'/mail/index?mailbox={boxes["g"]}')[1]), 'Something open in the own mailbox: no hint')
for path in [f'/mail/index?mailbox={boxes["team"]}', '/mail/index?all=1', f'/mail/index?mailbox={boxes["e"]}&q=Rechnung', f'/mail/index?mailbox={boxes["e"]}&unread=1',
             f'/mail/index?mailbox={boxes["e"]}&view=open&since=1', f'/mail/index?mailbox={boxes["e"]}&view=tidy', f'/mail/index?mailbox={boxes["e"]}&view=open&rank=urgent']:
    check(not hint(one.get(path)[1]), f'No hint: {path}')

# Another tenant: its own team's number, never the other tenant's; a foreign mailbox in the address shows nothing.
found = hint(foreign.get(f'/mail/index?mailbox={boxes["t"]}')[1])
check(found and int(found.group(1)) == tab(foreign) == 1, 'Other tenant: its own number only')
status, body, _ = foreign.get(f'/mail/index?mailbox={boxes["e"]}')
check(status in (403, 404) or not hint(body), 'A mailbox of another tenant in the address: no hint')

# One count more in the case of the hint, none otherwise: the same page with and without the membership in the team mailbox.
counts = []
for member in [True, False, True, False]:
    php(f"$db->delete('mailboxuser', ['mailboxid = ?' => {boxes['team']}, 'userid = ?' => 3941]);" + ("" if not member else
        f" $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => {boxes['team']}, 'userid' => 3941, 'canwork' => 1, 'created' => gmdate('Y-m-d H:i:s')]);") + " echo 'null';")
    mark = selects()
    body = one.get(f'/mail/index?mailbox={boxes["e"]}')[1]
    counts.append((selects() - mark, bool(hint(body))))
check(counts[0][1] and counts[2][1] and not counts[1][1] and not counts[3][1] and counts[0][0] - counts[1][0] == counts[2][0] - counts[3][0] == 1,
      f'After leaving the team mailbox no hint and one query less: {counts}')
check(not hint(one.get(f'/mail/index?mailbox={boxes["e"]}&view=open')[1]), 'Left the team mailbox: no hint in the open view either')

# Cleanup: the users, mailboxes and messages of this suite, and the AI access of tenant 1 as it was.
ids = ','.join(str(box) for box in boxes.values())
php(f"""$db->query('SET SESSION foreign_key_checks = 0');
foreach ($db->fetchCol("SELECT DISTINCT table_name FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'mailboxid'") as $table) $db->query("DELETE FROM `$table` WHERE mailboxid IN ({ids})");
$db->query('DELETE FROM mailbox WHERE id IN ({ids})'); $db->query('DELETE FROM user WHERE id IN (3941, 3942, 3943, 3944, 3945)');
if (!{'true' if seed['access'] else 'false'}) $db->query('DELETE FROM mailaiaccess WHERE clientid = 1');
$db->query('SET SESSION foreign_key_checks = 1'); echo 'null';""")
print(f'PASS: {checks} checks of the hint to the team mailboxes of an empty personal mailbox')
