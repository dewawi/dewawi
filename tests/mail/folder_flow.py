"""Folder navigation over loopback HTTP with the real ACL and CSRF plugins: folder tree, sent folder with recipients, search,
list context, folder states, retrieval on request, shared releases, foreign access; then headless Chromium at 1280/390 px
(tree, mobile navigation, back to the list, saving the mailbox settings without a leave warning) and screenshots."""
from pathlib import Path
import http.cookiejar
import json
import os
import re
import shutil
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
    """Runs fixture code with the test bootstrap against the isolated database; returns its JSON output."""
    result = subprocess.run(['php'], input='<?php require ' + json.dumps(str(root/'tests/mail/bootstrap.php')) + '; $db = Mail_Model_Database::adapter(); ' + code,
                            capture_output=True, text=True, env=dict(os.environ, DEWAWI_MAIL_TEST=str(work)), timeout=60)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)
    return json.loads(result.stdout or 'null')


# User 71 owns a personal mailbox with a folder structure and is a member of a shared one together with 72; 74 is in tenant 2.
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
foreach ([71 => 1, 72 => 1, 74 => 2] as $user => $client) $db->insert('user', ['id' => $user, 'name' => 'Folder flow ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$db->insert('permission', ['userid' => 71, 'clientid' => 1, 'mail' => json_encode(['mailbox' => ['view', 'add', 'edit']])]);
$box = static function (array $values) use ($db, $now): int {
	$db->insert('mailbox', $values + ['clientid' => 1, 'created' => $now, 'imaphost' => 'mail.test', 'imapport' => 993, 'imapsecurity' => 'tls', 'credentialsource' => 'imap', 'syncenabled' => 1,
		'syncstatus' => 'ok', 'lastsuccess' => $now, 'foldersync' => $now]);
	return (int)$db->lastInsertId();
};
$own = $box(['name' => 'Mein Postfach', 'address' => 'folderflow@mail.test', 'imapuser' => 'folderflow@mail.test', 'type' => 'personal', 'owneruserid' => 71]);
$team = $box(['name' => 'Team Ordner', 'address' => 'teamflow@mail.test', 'imapuser' => 'teamflow@mail.test', 'type' => 'shared']);
foreach ([[$own, 71], [$team, 71], [$team, 72]] as [$mailbox, $user]) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $mailbox, 'userid' => $user, 'created' => $now]);
$folders = [];
$folder = static function (int $mailbox, string $name, array $values = []) use ($db, $now, &$folders): int {
	$db->insert('mailfolder', $values + ['clientid' => 1, 'mailboxid' => $mailbox, 'name' => $name, 'pathdelimiter' => '/', 'uidvalidity' => 7, 'uidnext' => 10, 'servercount' => 1, 'pendingcount' => 0,
		'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
	return $folders[$mailbox . ':' . $name] = (int)$db->lastInsertId();
};
$folder($own, 'INBOX', ['role' => 'inbox']);
$folder($own, 'Sent', ['role' => 'sent', 'specialuse' => 1]);
$folder($own, 'Drafts', ['role' => 'drafts', 'specialuse' => 1, 'uidvalidity' => null, 'lastsync' => null, 'fullsync' => null, 'servercount' => null]);
$folder($own, 'Archive', ['role' => 'archive', 'specialuse' => 1]);
$folder($own, 'Projekte', ['selectable' => 0, 'uidvalidity' => null]);
$folder($own, 'Projekte/Kunde <img src=x onerror=alert(1)>');
$folder($own, 'Projekte/K&APY-ln');
$folder($own, 'Neu', ['uidvalidity' => null, 'lastsync' => null, 'fullsync' => null, 'servercount' => null]);
$folder($own, 'Fehler', ['failures' => 2, 'syncstatus' => 'timeout']);
$folder($own, 'Import', ['servercount' => 10, 'pendingcount' => 5, 'syncstatus' => 'importing']);
$folder($team, 'INBOX', ['role' => 'inbox']);
$folder($team, 'Projekte', ['syncenabled' => 1]);
$folder($team, 'Intern');
$ids = [];
$message = static function (int $mailbox, string $folder, int $uid, string $subject, string $received, array $values = []) use ($db, $now, &$ids): void {
	$db->insert('mailmessage', $values + ['clientid' => 1, 'mailboxid' => $mailbox, 'sourcekey' => hash('sha256', 'folderflow' . $mailbox . $folder . $uid), 'source' => 'imap', 'folder' => $folder, 'uidvalidity' => 7,
		'uid' => $uid, 'subject' => $subject, 'fromname' => 'Absender ' . $uid, 'fromaddress' => 'absender' . $uid . '@kunde.test', 'bodytext' => 'Inhalt ' . $subject, 'searchtext' => 'Inhalt ' . $subject,
		'receivedutc' => $received, 'seenatimport' => 0, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/folderflow/' . count($ids), 'rawsize' => 1, 'rawsha256' => str_repeat('e', 64), 'created' => $now]);
	$ids[$subject] = (int)$db->lastInsertId();
};
$message($own, 'INBOX', 1, 'Rechnung Pumpe', '2026-12-12 09:00:00');
$message($own, 'INBOX', 2, 'Anfrage Ventil', '2026-12-12 10:00:00');
$message($own, 'Sent', 1, 'Angebot Pumpe', '2026-12-12 11:00:00', ['fromname' => 'Ich', 'recipients' => json_encode([['name' => 'Kunde Eins', 'address' => 'eins@kunde.test'], ['name' => '', 'address' => 'zwei@kunde.test']])]);
$message($own, 'Sent', 2, 'Angebot ohne Empfänger', '2026-12-12 08:00:00', ['fromname' => 'Ich']);
$message($own, 'Archive', 1, 'Archivierte Bestellung', '2026-11-01 09:00:00');
$message($own, 'Projekte/Kunde <img src=x onerror=alert(1)>', 1, 'Projekt A Zeichnung', '2026-12-01 09:00:00');
$message($team, 'INBOX', 1, 'Team Anfrage', '2026-12-12 07:00:00');
$message($team, 'Projekte', 1, 'Team Projekt', '2026-12-11 07:00:00');
$message($team, 'Intern', 1, 'Team Intern', '2026-12-10 07:00:00');
echo json_encode(['own' => $own, 'team' => $team, 'folders' => $folders, 'ids' => $ids]);
''')
own, team, folders, ids = seed['own'], seed['team'], seed['folders'], seed['ids']
F = lambda mailbox, name: folders[f'{mailbox}:{name}']
SENT, DRAFTS, ARCHIVE, PROJECTS, KUNDE, KOELN = F(own, 'Sent'), F(own, 'Drafts'), F(own, 'Archive'), F(own, 'Projekte'), F(own, 'Projekte/Kunde <img src=x onerror=alert(1)>'), F(own, 'Projekte/K&APY-ln')
TEAM_PROJECTS, TEAM_INTERN = F(team, 'Projekte'), F(team, 'Intern')


def state(user, message):
    return php(f'echo json_encode($db->fetchRow("SELECT seen, serverstate FROM mailmessageuser WHERE userid = {int(user)} AND mailmessageid = {int(message)}") ?: null);')


def folder_row(folder):
    return php(f'echo json_encode($db->fetchRow("SELECT syncenabled, syncrequested IS NOT NULL AS requested FROM mailfolder WHERE id = {int(folder)}"));')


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


owner = Session(71)
member = Session(72)
admin = Session(4)
foreign = Session(74, tenant=2)

# Folder tree: standard folders by role, decoded and escaped names, states; the INBOX list stays the INBOX.
status, body, _ = owner.get('/mail/index')
nav = body[body.index('data-mail-nav'):body.index('class="dw-mail-main"')]
check(status == 200 and 'Alle Posteingänge' in nav and 'Mein Postfach' in nav and 'Team Ordner' in nav, 'Navigation with every mailbox of the user')
check(nav.index('Posteingang') < nav.index('Entwürfe') < nav.index('Gesendet') < nav.index('Archiv') < nav.index('Fehler'), 'Standard folders first in a fixed order')
check('Kunde &lt;img src=x onerror=alert(1)&gt;' in nav and '<img src=x' not in body and 'Köln' in nav and 'title="Projekte / Köln"' in nav, 'Names decoded for display, always escaped, full path as title')
check(re.search(r'Entwürfe <span class="dw-mail-tree__state">\(nicht abgerufen\)</span>', nav) and re.search(r'Fehler <span class="dw-mail-tree__state">\(Fehler\)</span>', nav), 'Folders not retrieved and failing folders marked')
check(re.search(r'<span class="dw-mail-tree__link is-muted">Projekte</span>', nav) and f'folder={PROJECTS}"' not in nav, 'A folder without messages of its own is no link')
check(re.search(r'Gesendet <span class="dw-mail-count" aria-label="2 ungelesen">2</span>', nav) and 'Team Intern' not in body and 'Intern' not in nav, 'Unread per folder; unreleased shared folders hidden')
check('Rechnung Pumpe' in body and 'Team Anfrage' in body and 'Angebot Pumpe' not in body and 'Archivierte Bestellung' not in body, 'Combined list shows only the INBOXes')
status, body, _ = owner.get(f'/mail/index?mailbox={own}')
check(status == 200 and 'Rechnung Pumpe' in body and 'Angebot Pumpe' not in body and 'Team Anfrage' not in body, 'Mailbox INBOX without sent messages')

# Sent folder: recipients instead of senders, search limited to the folder, list context kept in message links.
status, body, _ = owner.get(f'/mail/index?folder={SENT}')
check(status == 200 and '<h2 class="dw-mail-title">Gesendet</h2>' in body and re.search(r'<th scope="col" class="dw-mail-list__from">An</th>', body), 'Sent folder lists recipients')
check('Kunde Eins' in body and '+1' in body and 'eins@kunde.test' in body and '(ohne Empfänger)' in body and 'Absender' not in body.split('<tbody>')[1], 'Recipients shown, also without any')
check('Rechnung Pumpe' not in body and re.search(rf'class="dw-mail-tree__link is-active" href="[^"]*folder={SENT}"[^>]*aria-current="page"', body), 'Only the folder, highlighted in the tree')
status, body, _ = owner.get(f'/mail/index?folder={SENT}&q=Pumpe')
check('Treffer: 1' in body and 'Angebot Pumpe' in body and 'Rechnung Pumpe' not in body and f'name="folder" value="{SENT}"' in body, 'Search within the folder, folder kept in the search form')
link = re.search(r'href="([^"]*/mail/index/message/id/%d[^"]*)"' % ids['Angebot Pumpe'], body).group(1).replace('&amp;', '&')
check(f'folder={SENT}' in link and 'q=Pumpe' in link, 'Message link carries folder and search')
status, body, _ = owner.get(link)
check(status == 200 and 'Mein Postfach · Gesendet' in body and re.search(rf'href="/mail(?:/index)?\?folder={SENT}&amp;q=Pumpe#mail-row-{ids["Angebot Pumpe"]}">Zurück zur Liste<', body), 'Message shows its folder; back to the same list')
check(f'name="folder" value="{SENT}"' in body and 'name="q" value="Pumpe"' in body, 'Read state forms keep the list context')
status, _, headers = owner.post('/mail/index/unread', {'id': ids['Angebot Pumpe'], 'folder': SENT, 'q': 'Pumpe'})
check(status == 302 and f'folder={SENT}' in headers['Location'] and 'q=Pumpe' in headers['Location'] and state(71, ids['Angebot Pumpe']) == {'seen': '0', 'serverstate': 'pending'}, 'Unread returns to the folder list')
status, _, headers = owner.post('/mail/index/readall', {'folder': SENT})
check(status == 302 and f'folder={SENT}' in headers['Location'] and state(71, ids['Angebot ohne Empfänger'])['seen'] == '1' and state(71, ids['Rechnung Pumpe']) is None, '"Mark all as read" limited to the folder')
check(owner.post('/mail/index/readall', {'folder': TEAM_INTERN})[0] == 404 and owner.post('/mail/index/readall', {'folder': 'x'})[0] == 404, 'Mark all refused for folders the user cannot open')
check(owner.get(f'/mail/index?folder={SENT}&mailbox={team}')[0] == 200 and 'Angebot' in owner.get(f'/mail/index?folder={SENT}&mailbox={team}')[1], 'The folder decides the mailbox')

# States and retrieval on request.
status, body, _ = owner.get(f'/mail/index?folder={DRAFTS}')
check(status == 200 and 'Dieser Ordner wird nicht automatisch abgerufen.' in body and 'Ordner abrufen' in body, 'Folder not retrieved: explained with a simple action')
check(owner.get(f'/mail/index/folder?folder={DRAFTS}')[0] == 405 and owner.post('/mail/index/folder', {'folder': DRAFTS}, token=False)[0] == 403 and folder_row(DRAFTS)['syncenabled'] is None, 'Request only by POST with token')
check(member.post('/mail/index/folder', {'folder': DRAFTS})[0] == 404 and foreign.post('/mail/index/folder', {'folder': DRAFTS})[0] == 404 and folder_row(DRAFTS)['syncenabled'] is None, 'Foreign users cannot request it')
status, _, headers = owner.post('/mail/index/folder', {'folder': DRAFTS})
check(status == 302 and f'folder={DRAFTS}' in headers['Location'] and 'notice=folder' in headers['Location'] and folder_row(DRAFTS) == {'syncenabled': '1', 'requested': '1'}, 'Owner requests the folder')
status, body, _ = owner.get(headers['Location'].replace(address, ''))
check('Der Ordner wird abgerufen. Neue Nachrichten erscheinen in Kürze.' in body and 'Der Abruf dieses Ordners ist angefordert' in body and 'Ordner abrufen' not in body, 'Requested state shown')
check(owner.post('/mail/index/folder', {'folder': F(own, 'INBOX')})[0] == 404 and owner.post('/mail/index/folder', {'folder': TEAM_INTERN})[0] == 404, 'INBOX and shared folders cannot be requested by members')
for folder, text in [(F(own, 'Neu'), 'Dieser Ordner wurde noch nicht abgerufen. Der Abruf folgt automatisch.'), (F(own, 'Fehler'), 'Dieser Ordner konnte zuletzt nicht abgerufen werden.'),
                     (F(own, 'Import'), 'Der Ordner wird abgerufen: 5 von 10 Nachrichten.')]:
    check(text in owner.get(f'/mail/index?folder={folder}')[1], 'State shown: ' + text)
check('dw-mail-folder-state' not in owner.get(f'/mail/index?folder={ARCHIVE}')[1], 'No state note for current folders')
empty = owner.get(f'/mail/index?folder={F(own, "Fehler")}')[1]
check('In diesem Ordner sind keine Nachrichten vorhanden.' in empty and 'In diesem Posteingang' not in empty, 'An empty folder is not called an inbox')

# Shared mailbox: members see the INBOX and released folders only; administrators release and withdraw.
status, body, _ = member.get('/mail/index')
# The answers at a glance name "Intern erledigen" as a question, never a folder: the rest of the page names no folder Intern.
rest = re.sub(r'<section class="dw-mail-answers".*?</section>', '', body, flags=re.S)
check(status == 200 and 'Team Ordner' in body and 'Mein Postfach' not in body and 'Projekte' in body and 'Intern' not in rest and 'Team Intern' not in body
      and f'folder={TEAM_INTERN}' not in body, 'Member sees released folders only')
check(member.get(f'/mail/index?folder={TEAM_PROJECTS}')[0] == 200 and 'Team Projekt' in member.get(f'/mail/index?folder={TEAM_PROJECTS}')[1], 'Released folder opens')
for path in [f'/mail/index?folder={TEAM_INTERN}', f'/mail/index?folder={SENT}', f'/mail/index?folder={PROJECTS}', '/mail/index?folder=abc', '/mail/index?folder=999999', f'/mail/index/message/id/{ids["Team Intern"]}',
             f'/mail/index/message/id/{ids["Angebot Pumpe"]}']:
    check(member.get(path)[0] == 404, 'Not visible to the member: ' + path)
check(owner.get(f'/mail/index?folder={PROJECTS}')[0] == 404 and foreign.get(f'/mail/index?folder={TEAM_PROJECTS}')[0] == 404 and foreign.get(f'/mail/index?folder={SENT}')[0] == 404, '\\Noselect and foreign tenants: 404')
status, body, _ = admin.get(f'/mail/mailbox/view/id/{team}')
check(status == 200 and 'Für Mitglieder freigeben' in body and 'Freigabe entziehen' in body and 'nicht freigegeben' in body, 'Administrator sees the release state per folder')
check(member.post(f'/mail/mailbox/folder/id/{team}', {'folder': TEAM_INTERN, 'op': 'enable'})[0] == 403 and admin.post(f'/mail/mailbox/folder/id/{team}', {'folder': TEAM_INTERN, 'op': 'enable'}, token=False)[0] == 403
      and folder_row(TEAM_INTERN)['syncenabled'] is None, 'Release only by administrators with token')
check(admin.post(f'/mail/mailbox/folder/id/{team}', {'folder': SENT, 'op': 'enable'})[0] == 404 and folder_row(SENT)['syncenabled'] is None, 'Folder of another mailbox refused')
status, _, headers = admin.post(f'/mail/mailbox/folder/id/{team}', {'folder': TEAM_INTERN, 'op': 'enable'})
check(status == 302 and folder_row(TEAM_INTERN)['syncenabled'] == '1' and member.get(f'/mail/index?folder={TEAM_INTERN}')[0] == 200, 'Released folder visible to members')
check(admin.post(f'/mail/mailbox/folder/id/{team}', {'folder': TEAM_INTERN, 'op': 'disable'})[0] == 302 and member.get(f'/mail/index?folder={TEAM_INTERN}')[0] == 404
      and member.get(f'/mail/index/message/id/{ids["Team Intern"]}')[0] == 404, 'Withdrawn again')
check(admin.post(f'/mail/mailbox/folder/id/{own}', {'folder': ARCHIVE, 'op': 'disable'})[0] == 403, 'Administrators do not decide about personal folders')
# While the retrieval of the shared mailbox is paused, a folder that is not released still says so; the pause is named
# for the folders that are retrieved (VM-180).
statuses = lambda body: dict(re.findall(r'dw-mail-folders__name">([^<]+?) <span class="dw-mail-muted dw-mail-inline-text">([^<]+)</span>', body))
php(f'$db->update("mailbox", ["syncenabled" => 0], "id = {team}"); echo "null";')
paused = statuses(admin.get(f'/mail/mailbox/view/id/{team}')[1])
php(f'$db->update("mailbox", ["syncenabled" => 1], "id = {team}"); echo "null";')
check(paused.get('Intern') == 'nicht freigegeben' and paused.get('Projekte') == 'Abruf des Postfachs ausgeschaltet' and 'Abruf des Postfachs ausgeschaltet' in paused.values()
      and statuses(admin.get(f'/mail/mailbox/view/id/{team}')[1]).get('Intern') == 'nicht freigegeben', 'Paused shared mailbox: release state per folder stays visible: ' + str(paused))
status, body, _ = owner.get(f'/mail/mailbox/view/id/{own}')
check(status == 200 and re.search(r'Ordner \(\d+ abgerufen\)', body) and 'Nicht mehr abrufen' in body and 'Kunde &lt;img src=x onerror=alert(1)&gt;' in body and '<img src=x' not in body, 'Owner sees the folders of the mailbox')
status, _, headers = owner.post(f'/mail/mailbox/folder/id/{own}', {'folder': ARCHIVE, 'op': 'disable'})
check(status == 302 and folder_row(ARCHIVE)['syncenabled'] == '0' and 'Archivierte Bestellung' in owner.get(f'/mail/index?folder={ARCHIVE}')[1], 'Owner stops a folder, its messages stay readable')
check(owner.post(f'/mail/mailbox/folder/id/{own}', {'folder': ARCHIVE, 'op': 'enable'})[0] == 302 and folder_row(ARCHIVE)['syncenabled'] == '1', 'And retrieves it again')

# Retrieval state of the list: how current it is, out of date after a fixed limit with the mailbox named, only among the
# mailboxes of the user, the way to the details only for those who manage the mailbox, no repeated notice.
worker = php('echo json_encode($db->fetchRow("SELECT started, finished FROM mailworker WHERE id = 1") ?: null);')
def retrieved(values):
    """Sets retrieval times in seconds ago per folder ID: (lastsync, deletedsync or None); the worker runs."""
    php('$now = time(); $db->query("INSERT INTO mailworker (id, started) VALUES (1, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE started = UTC_TIMESTAMP()");'
        + ''.join(f'$db->update("mailfolder", ["lastsync" => gmdate("Y-m-d H:i:s", $now - {int(a)}), "deletedsync" => {"null" if d is None else f"gmdate(\"Y-m-d H:i:s\", $now - {int(d)})"}], ["id = ?" => {int(f)}]);' for f, (a, d) in values.items())
        + 'echo "null";')
def notice(body):
    match = re.search(r'<div class="dw-alert dw-alert--warning" role="status" data-mail-retrieval-stale="(\d+)">(.*?)</div></div>', body, re.S)
    return (int(match.group(1)), re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', match.group(2))).strip(), match.group(2)) if match else None
OWN_INBOX, TEAM_INBOX = F(own, 'INBOX'), F(team, 'INBOX')
# The owner's list without parameters opens the own personal mailbox; all inboxes are all=1.
retrieved({OWN_INBOX: (30, 30), TEAM_INBOX: (200, 100)})
status, body, _ = owner.get('/mail/index?all=1')
check(status == 200 and re.search(r'<span class="dw-mail-muted dw-mail-retrieval" title="[^"]+" data-mail-retrieval="current">Zuletzt abgerufen vor 3 Min\.</span>', body) and notice(body) is None,
      'All inboxes: the oldest current state, no notice')
check(re.search(r'data-mail-retrieval="current">Gerade abgerufen</span>', owner.get(f'/mail/index?mailbox={own}')[1]), 'One mailbox: its own state')
retrieved({OWN_INBOX: (30, 3600), TEAM_INBOX: (7300, 60)})
status, body, _ = owner.get('/mail/index?all=1')
stale = notice(body)
check(stale and stale[0] == team and stale[1].startswith('Team Ordner wurde seit 2 Std. nicht abgerufen.') and '<strong>Team Ordner</strong>' in stale[2] and 'Ein Abrufstand gilt nach 15 Minuten als veraltet.' in stale[1]
      and 'bitte die Verwaltung des Postfachs informieren' in stale[1] and '/mail/mailbox/view' not in stale[2] and 'data-mail-retrieval="stale">Zuletzt abgerufen vor 2 Std.</span>' in body,
      'All inboxes: the most overdue mailbox named, without details for a member: ' + str(stale))
stale = notice(owner.get(f'/mail/index?mailbox={own}')[1])
check(stale and stale[0] == own and stale[1].startswith('Mein Postfach wurde seit 1 Std. nicht abgerufen.') and f'/mail/mailbox/view/id/{own}"' in stale[2] and 'Abruf des Postfachs prüfen' in stale[1],
      'An old deletion check counts; the owner who manages the mailbox gets the details: ' + str(stale))
retrieved({OWN_INBOX: (18000, None), TEAM_INBOX: (7300, 60)})
status, body, _ = member.get('/mail/index')
stale = notice(body)
check(status == 200 and stale and stale[0] == team and 'Team Ordner' in stale[1] and 'Mein Postfach' not in body and '5 Std.' not in body, 'A member only sees mailboxes of their own: ' + str(stale))
check(notice(owner.get('/mail/index?all=1')[1])[0] == own, 'The owner sees the older personal mailbox named')
php(f'$db->insert("mailboxuser", ["clientid" => 1, "mailboxid" => {int(team)}, "userid" => 4, "created" => gmdate("Y-m-d H:i:s")]); echo "null";')
stale = notice(admin.get('/mail/index')[1])
check(stale and stale[0] == team and f'/mail/mailbox/view/id/{team}"' in stale[2], 'The administrator managing the shared mailbox gets the details: ' + str(stale))
php(f'$db->delete("mailboxuser", ["mailboxid = ?" => {int(team)}, "userid = 4"]); echo "null";')
check('data-mail-retrieval' not in foreign.get('/mail/index')[1], 'Nothing for a user of another tenant')
retrieved({OWN_INBOX: (30, 30), ARCHIVE: (1200, 1200), F(own, 'Fehler'): (7200, None)})
body = owner.get(f'/mail/index?folder={ARCHIVE}')[1]
check('data-mail-retrieval="current">Zuletzt abgerufen vor 20 Min.</span>' in body and notice(body) is None, 'Further folders: limit of three refresh intervals')
body = owner.get(f'/mail/index?folder={F(own, "Fehler")}')[1]
check('data-mail-retrieval="stale"' in body and 'Dieser Ordner konnte zuletzt nicht abgerufen werden.' in body and notice(body) is None, 'A failing folder keeps its own notice only')
retrieved({TEAM_INBOX: (7300, 60)})
php('$db->update("mailworker", ["started" => gmdate("Y-m-d H:i:s", time() - 7200)], ["id = ?" => 1]); echo "null";')
body = member.get('/mail/index')[1]
check('data-mail-retrieval="stale"' in body and notice(body) is None, 'Worker not running: its banner instead of a second notice')
retrieved({TEAM_INBOX: (7300, 60)})
english = Session(72, locale='en_US')
stale = notice(english.get('/mail/index')[1])
check(stale and stale[1].startswith('Team Ordner has not been retrieved for 2 h.') and 'A retrieval state counts as out of date after 15 minutes.' in stale[1] and 'please tell whoever manages the mailbox' in stale[1], 'English notice: ' + str(stale))
# The shared INBOX stays out of date for the browser checks and screenshots below, everything else current.
retrieved({OWN_INBOX: (0, 0), TEAM_INBOX: (7300, 60), ARCHIVE: (0, 0), F(own, 'Fehler'): (0, None)})

# English.
english = Session(71, locale='en_US')
status, body, _ = english.get(f'/mail/index?folder={SENT}')
check('All inboxes' in body and '<h2 class="dw-mail-title">Sent</h2>' in body and '<th scope="col" class="dw-mail-list__from">To</th>' in body and 'Drafts' in body, 'English folder names and recipient column')
check('The folder is being retrieved: 5 of 10 messages.' in english.get(f'/mail/index?folder={F(own, "Import")}')[1], 'English folder state')

# Headless Chromium: tree and mobile navigation, sent folder, search, back to the list with its context, saving the
# mailbox settings without a leave warning (and without auto-saving every field).
script = r'''
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 let step='start';const load=(action,name)=>new Promise((resolve,reject)=>{step=name||step;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step)),15000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,300)};action()});
 const doc=()=>frame.contentDocument;const overflow=()=>doc().documentElement.scrollWidth>frame.clientWidth+1;const small=frame.clientWidth<768;
 try {
  await load(()=>frame.src='/mail/index?actor=71&tenant=1&locale=de_DE','list');
  check(!overflow()&&doc().querySelector('[data-mail-retrieval-stale]')&&doc().querySelector('[data-mail-retrieval=stale]'),'List layout with the retrieval notice');
  const nav=doc().querySelector('details[data-mail-nav]');
  check(nav.open===!small,'Folder panel open on desktop, closed on mobile');
  if(small){nav.querySelector('summary').click();check(nav.open,'Folder panel opens on tap');}
  const toggle=[...doc().querySelectorAll('.dw-mail-tree__toggle')].find(b=>b.textContent.includes('Projekte'));
  check(toggle&&!toggle.hidden&&toggle.getAttribute('aria-expanded')==='false'&&doc().getElementById(toggle.getAttribute('aria-controls')).hidden,'Subfolders start collapsed');
  toggle.click();
  check(toggle.getAttribute('aria-expanded')==='true'&&!doc().getElementById(toggle.getAttribute('aria-controls')).hidden,'Subfolders expand');
  const sent=[...doc().querySelectorAll('a.dw-mail-tree__link')].find(a=>a.textContent.startsWith('Gesendet'));
  await load(()=>sent.click(),'sent');
  check(doc().querySelector('th:not(.dw-mail-list__pick)').textContent==='An'&&doc().querySelector('a.is-active[aria-current=page]').textContent.startsWith('Gesendet')&&!overflow(),'Sent folder');
  check(nav.ownerDocument!==doc()&&doc().querySelector('details[data-mail-nav]').open===!small,'Panel state after navigation');
  doc().querySelector('#mail-search').value='Pumpe';
  await load(()=>doc().querySelector('form.dw-mail-filter').submit(),'search');
  check(frame.contentWindow.location.search.includes('folder=')&&doc().querySelectorAll('tbody tr[data-mail-row]').length===1,'Search keeps the folder');
  await load(()=>doc().querySelector('tbody tr[data-mail-row] a').click(),'message');
  check(!overflow()&&doc().body.textContent.includes('Gesendet'),'Message in its folder');
  await load(()=>[...doc().querySelectorAll('a')].find(a=>a.textContent.trim()==='Zurück zur Liste').click(),'back');
  check(frame.contentWindow.location.search.includes('folder=')&&frame.contentWindow.location.search.includes('q=Pumpe')&&doc().querySelector('#mail-search').value==='Pumpe','Back to the same list');
  const kunde=[...doc().querySelectorAll('a.dw-mail-tree__link')].find(a=>a.textContent.startsWith('Kunde <img src=x onerror=alert(1)>'));
  check(kunde,'Escaped folder name shown as text');
  await load(()=>kunde.click(),'subfolder');
  const branch=[...doc().querySelectorAll('.dw-mail-tree__toggle')].find(b=>b.textContent.includes('Projekte'));
  check(branch.getAttribute('aria-expanded')==='true'&&doc().querySelectorAll('tbody tr[data-mail-row]').length===1&&!overflow(),'Branch of the selected folder open');
  await load(()=>frame.src='/mail/mailbox/edit/id/OWN','settings');
  const name=doc().querySelector('input[name=name]');name.value='Mein Postfach neu';name.dispatchEvent(new Event('input',{bubbles:true}));name.dispatchEvent(new Event('change',{bubbles:true}));
  check(frame.contentWindow.Dewawi.isDirty===true&&typeof frame.contentWindow.onbeforeunload({})==='string','Unsaved changes still protected');
  check(!frame.contentWindow.performance.getEntriesByType('resource').some(e=>e.initiatorType==='xmlhttprequest'&&e.name.includes('/mailbox/edit')),'No field saved on its own');
  let warning='unset';
  frame.contentWindow.addEventListener('submit',event=>{warning=frame.contentWindow.onbeforeunload({});event.preventDefault();});
  doc().querySelector('form[data-mail-setup] button[type=submit]').click();
  check(warning===undefined,'Saving does not warn: '+warning);
  check(!overflow(),'Settings layout');
  result.textContent='PASS: folder tree, mobile navigation, sent folder, search, back to the list, settings saved without warning';
 } catch (error) { result.textContent='FAIL after '+step+': '+error.message; }
})();
'''.replace('OWN', str(own))
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
for width in [1280, 390]:
    (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:900px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>' % (width, script))
    browser = subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server', '--virtual-time-budget=60000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-folders-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=120)
    match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
    check(match and match.group(1).startswith('PASS:'), f'Browser {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
    print(f'{width}px: {match.group(1)}')
    for name, path in [('folders', f'/mail/index?actor=71&tenant=1&locale=de_DE&folder={KUNDE}'), ('folders-sent', f'/mail/index?actor=71&tenant=1&locale=de_DE&folder={SENT}'),
                       ('folders-off', f'/mail/index?actor=71&tenant=1&locale=de_DE&folder={F(own, "Fehler")}'), ('folders-en', f'/mail/index?actor=71&tenant=1&locale=en_US&folder={F(own, "Import")}'),
                       ('folders-member', f'/mail/index?actor=72&tenant=1&locale=de_DE&folder={TEAM_PROJECTS}'), ('folders-mailbox', f'/mail/mailbox/view/id/{own}?actor=71&tenant=1&locale=de_DE'),
                       ('folders-shared', f'/mail/mailbox/view/id/{team}?actor=4&tenant=1&locale=de_DE'), ('folders-stale', '/mail/index?actor=71&tenant=1&locale=de_DE'),
                       ('folders-stale-en', '/mail/index?actor=72&tenant=1&locale=en_US')]:
        subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server', '--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{1000 if width > 500 else 1600}', '--screenshot='+str(shots/f'{name}-{width}.png'), '--user-data-dir='+str(work/f'chromium-folders-shot-{width}'), address+path], capture_output=True, timeout=60)
        check((shots/f'{name}-{width}.png').stat().st_size > 5000, 'Screenshot ' + name)
# The folders of the paused shared mailbox, opened, for the visual check of their states (VM-180).
php(f'$db->update("mailbox", ["syncenabled" => 0], "id = {team}"); echo "null";')
for width in [1280, 390]:
    subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server', '--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{1000 if width > 500 else 1600}',
                    '--screenshot='+str(shots/f'folders-paused-{width}.png'), '--user-data-dir='+str(work/f'chromium-folders-paused-{width}'), address+f'/mail/mailbox/view/id/{team}/notice/folder_off?actor=4&tenant=1&locale=de_DE'], capture_output=True, timeout=60)
    check((shots/f'folders-paused-{width}.png').stat().st_size > 5000, 'Screenshot folders-paused')
php(f'$db->update("mailbox", ["syncenabled" => 1], "id = {team}"); echo "null";')
check(php(f'echo json_encode($db->fetchOne("SELECT name FROM mailbox WHERE id = {int(own)}"));') == 'Mein Postfach', 'Nothing saved by typing alone')
retrieved({TEAM_INBOX: (0, 0)})
php('$db->delete("mailworker", ["id = ?" => 1]);' + (f'$db->insert("mailworker", ["id" => 1, "started" => {json.dumps(worker["started"])}, "finished" => {json.dumps(worker["finished"])}]);' if worker else '') + 'echo "null";')
export = os.environ.get('DEWAWI_MAIL_SCREENSHOTS')
if export:
    shutil.copytree(shots, export, dirs_exist_ok=True)
print(f'PASS: {checks} folder navigation HTTP, CSRF, rights and browser checks')
