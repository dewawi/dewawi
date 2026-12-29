"""What a stored AI result shows in "Was ist offen?" for the counter-cases of the review (order T-A) over loopback HTTP
with the real ACL and CSRF plugins, then headless Chromium in German and English at 1280/390 px with screenshots: (3) a
reply asked for by email stands under "Antwort nötig" with "Antworten" emphasized; (6a) a promise of the other side is not
open in a personal mailbox and work without an emphasized reply in a shared one; (6b) a request to come back after a
check, the channel unclear, stands under "Zu prüfen" with its deadline to confirm and without an emphasized reply. A reader
gets no reply action, another tenant nothing. Stored results only: no model is called, nothing is sent."""
from pathlib import Path
import http.cookiejar
import json
import os
import re
import subprocess
import sys
import urllib.error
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


# 5711 edits and sends from the shared "Auftrag", 5712 only reads it; 5713 owns "Werkstatt" with its own sender; 5714
# belongs to tenant 2. The tenant has its own AI access (a sealed synthetic key that is never sent).
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 50, ?, ?, ?, 0)'
	. ' ON DUPLICATE KEY UPDATE enabled = 1, credential = COALESCE(credential, VALUES(credential)), modified = VALUES(modified)',
	[DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'fake-actions-flow-' . bin2hex(random_bytes(12))), $now, $now]);
foreach ([5711 => 1, 5712 => 1, 5713 => 1, 5714 => 2] as $user => $client) $db->insert('user', ['id' => $user, 'name' => 'Person ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$db->insert('permission', ['userid' => 5713, 'clientid' => 1, 'deleted' => 0, 'contacts' => json_encode(['contact' => ['view', 'add', 'edit']])]);
$mailbox = static function (string $name, string $address, string $type, ?int $owner, array $members) use ($db, $now): int {
	$db->insert('mailbox', ['clientid' => 1, 'name' => $name, 'address' => $address, 'type' => $type, 'owneruserid' => $owner, 'aimode' => 'manual', 'created' => $now, 'imaphost' => 'mail.test', 'imapport' => 993,
		'imapsecurity' => 'tls', 'imapuser' => $address, 'credentialsource' => 'imap', 'syncenabled' => 1, 'syncstatus' => 'ok', 'lastsuccess' => $now, 'foldersync' => $now,
		'sendmode' => 'own', 'sendaddress' => $address, 'sendername' => $name, 'smtphost' => 'mail.test', 'smtpport' => 465, 'smtpsecure' => 'ssl', 'smtpauth' => 1, 'smtpuser' => $address]);
	$box = (int)$db->lastInsertId();
	$db->update('mailbox', ['smtpcredential' => DEEC_Mail_Smtp::seal($db, 'mailbox', $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$box]), 'synthetic-' . bin2hex(random_bytes(6)))], ['id = ?' => $box]);
	foreach ($members as $user => [$canWork, $canSend]) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => $user, 'canwork' => $canWork, 'cansend' => $canSend, 'created' => $now]);
	$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $box, 'name' => 'INBOX', 'role' => 'inbox', 'pathdelimiter' => '/', 'uidvalidity' => 7, 'uidnext' => 900, 'servercount' => 3, 'pendingcount' => 0,
		'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
	if ($owner) $db->insert('mailboxlog', ['clientid' => 1, 'mailboxid' => $box, 'action' => 'ai_manual', 'actor' => $owner, 'created' => $now]);
	return $box;
};
$own = $mailbox('Werkstatt', 'werkstatt@mail.test', 'personal', 5713, [5713 => [0, 0]]);
$team = $mailbox('Auftrag', 'auftrag@mail.test', 'shared', null, [5711 => [1, 1], 5712 => [0, 0]]);
$uid = 0;
$add = static function (int $box, string $subject, string $from, string $body, array $result, bool $taken) use ($db, $now, &$uid): int {
	$uid++;
	[$name, $address] = explode('|', $from);
	$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => $box, 'sourcekey' => hash('sha256', 'actionsflow' . $uid), 'source' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => $uid,
		'messageid' => "<actionsflow-$uid@mail.test>", 'subject' => $subject, 'fromname' => $name, 'fromaddress' => $address, 'bodytext' => $body, 'receivedutc' => gmdate('Y-m-d H:i:s', time() - 7200 + $uid * 60),
		'seenatimport' => 0, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/actionsflow/' . $uid, 'rawsize' => 1, 'rawsha256' => hash('sha256', 'actionsflow raw' . $uid), 'bulkkind' => '', 'created' => $now]
		+ ($taken ? ['workstate' => 'progress', 'workuserid' => 5711, 'workby' => 5711, 'workchanged' => $now] : []));
	$id = (int)$db->lastInsertId();
	$db->insert('mailai', ['clientid' => 1, 'mailboxid' => $box, 'mailmessageid' => $id, 'rawsha256' => hash('sha256', 'actionsflow raw' . $uid), 'origin' => 'auto', 'state' => 'done', 'summary' => 'Zusammenfassung',
		'created' => $now, 'requested' => $now, 'finished' => $now, 'checked' => $now] + $result);
	return $id;
};
$check = ['category' => 'Service', 'priority' => 'normal', 'reply' => 'ja'];
$promise = ['category' => 'Sonstiges', 'priority' => 'normal', 'reply' => 'nein'];
$unclear = ['category' => 'Unklar', 'priority' => 'normal', 'reply' => 'unklar', 'deadline' => 'nach der Prüfung'];
$ids = [];
foreach (['team' => $team, 'own' => $own] as $key => $box) {
	$taken = $key === 'team';
	$ids[$key] = ['3' => $add($box, 'Verdampfer 2 vereist', 'Kälte Nord|service@kaelte-nord.test', "Bitte prüfen Sie, warum der Verdampfer 2 vereist, und teilen Sie uns das Ergebnis per E-Mail mit.", $check, $taken),
		'6a' => $add($box, 'Ihre Rückfrage', 'Kälte Süd|technik@kaelte-sued.test', 'Wir melden uns nach der Prüfung bei Ihnen.', $promise, $taken),
		'6b' => $add($box, 'Angebot Kühlzelle', 'Kälte Ost|info@kaelte-ost.test', 'Melden Sie sich bitte nach der Prüfung.', $unclear, $taken)];
}
echo json_encode(['ids' => $ids, 'before' => $db->fetchOne("SELECT CONCAT(COUNT(*), ':', COALESCE(SUM(CRC32(CONCAT_WS('|', id, state, generation, origin))), 0)) FROM mailai") . '/' . $db->fetchOne('SELECT COUNT(*) FROM mailaiusage') . '/' . $db->fetchOne('SELECT COUNT(*) FROM mailsuggest') . '/' . $db->fetchOne('SELECT COUNT(*) FROM mailsend')]);
''')
ids = seed['ids']
state = lambda: php("echo json_encode($db->fetchOne(\"SELECT CONCAT(COUNT(*), ':', COALESCE(SUM(CRC32(CONCAT_WS('|', id, state, generation, origin))), 0)) FROM mailai\") . '/' . $db->fetchOne('SELECT COUNT(*) FROM mailaiusage') . '/' . $db->fetchOne('SELECT COUNT(*) FROM mailsuggest') . '/' . $db->fetchOne('SELECT COUNT(*) FROM mailsend'));")


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Session:
    def __init__(self, actor, tenant=1, locale='de_DE'):
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.get(f'/mail/index?actor={actor}&tenant={tenant}&locale={locale}')

    def get(self, path):
        try:
            response = self.opener.open(urllib.request.Request(address + path), timeout=60)
        except urllib.error.HTTPError as error:
            response = error
        return response.status, response.read().decode()


def listed(page):
    """Each row of the open view with the section it stands in and its reply action: primary, ghost or none."""
    rows, section = {}, None
    for match in re.finditer(r'<tr class="dw-mail-list__section dw-mail-list__section--([a-z]+)"|<tr[^>]*data-mail-row="(\d+)"(.*?)</tr>', page, re.S):
        if match.group(1):
            section = match.group(1)
            continue
        button = re.search(r'dw-btn--(primary|ghost) dw-btn--icon dw-mail-act" href="[^"]*" title="[^"]*" aria-label="[^"]*" data-mail-act="reply"', match.group(3))
        rows[int(match.group(2))] = (section, button.group(1) if button else None)
    return rows


expected = {'team': {'3': ('reply', 'primary'), '6a': ('work', 'ghost'), '6b': ('check', 'ghost')}, 'own': {'3': ('reply', 'primary'), '6b': ('check', 'ghost')}}
for locale in ['de_DE', 'en_US']:
    for key, user in [('team', 5711), ('own', 5713)]:
        status, page = Session(user, locale=locale).get('/mail/index?view=open')
        rows = listed(page)
        got = {case: rows[ident] for case, ident in ids[key].items() if ident in rows}
        check(status == 200 and got == expected[key], f'{locale} {key}: section and emphasized reply per case: ' + json.dumps(got))
    check(('Antwort erbeten' if locale == 'de_DE' else 'Reply requested') in re.search(r'data-mail-row="%d".*?</tr>' % ids['own']['3'], page, re.S).group(0), f'{locale}: the reason of (3) names the requested reply')
    check('nach der Prüfung' in re.search(r'data-mail-row="%d".*?</tr>' % ids['own']['6b'], page, re.S).group(0), f'{locale}: the deadline of (6b) in its words, to confirm')
# The kinds of the response the AI read (instruction version 5, user decision E-A1): answering stays the emphasized main
# action only with a written reply among them; a call back alone stays in "Antwort nötig" without it, another action or
# internal work is work. A result without kinds (as above) is unchanged.
for kinds, section in [('rueckruf,schriftlich', ('reply', 'primary')), ('rueckruf', ('reply', 'ghost')), ('handlung', ('work', 'ghost')), ('intern', ('work', 'ghost'))]:
    php(f"$db->update('mailai', ['replykind' => '{kinds}'], ['mailmessageid = ?' => {ids['own']['3']}]); echo 1;")
    status, page = Session(5713).get('/mail/index?view=open')
    check(status == 200 and listed(page).get(ids['own']['3']) == section, f'Kinds {kinds}: ' + json.dumps(listed(page).get(ids['own']['3'])))
php(f"$db->update('mailai', ['replykind' => null], ['mailmessageid = ?' => {ids['own']['3']}]); echo 1;")
status, page = Session(5712).get('/mail/index?view=open')
rows = listed(page)
check(status == 200 and all(rows.get(ident, ('', None))[1] is None for ident in ids['team'].values()), 'The reader sees no reply action: ' + json.dumps({case: rows.get(ident) for case, ident in ids['team'].items()}))
status, page = Session(5714, tenant=2).get('/mail/index?view=open')
check(not set(listed(page)) & (set(ids['team'].values()) | set(ids['own'].values())) and 'kaelte-nord' not in page, f'Another tenant sees none of these ({status})')

shots = work/'screenshots'
shots.mkdir(exist_ok=True)
chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']


def shoot(name, path, width, row):
    """A screenshot of the open view, checked for horizontal overflow and for the emphasized reply of a row inside the width."""
    page = work/'browser.html'
    page.write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{border:0;display:block}</style><iframe id="f" style="width:%dpx;height:100vh" src="%s"></iframe>'
                    '<script>document.getElementById("f").onload=function(){const d=this.contentDocument;const w=this.clientWidth;'
                    'const b=d.querySelector(\'[data-mail-row="%d"] .dw-btn--primary[data-mail-act="reply"]\');const r=b&&b.getBoundingClientRect();'
                    'document.title=(d.documentElement.scrollWidth>w+1?"OVERFLOW":!r||r.width<24||r.right>w+1?"BUTTON":"FIT")}</script>' % (width, path, row))
    target = shots/f'{name}-{width}.png'
    subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{1100 if width > 500 else 1800}', '--screenshot='+str(target),
                               '--user-data-dir='+str(work/f'chromium-actions-{width}'), address+'/'+page.name], capture_output=True, timeout=60)
    dom = subprocess.run(chromium + ['--virtual-time-budget=8000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-actions-{width}'), address+'/'+page.name], capture_output=True, text=True, timeout=60).stdout
    check(target.stat().st_size > 5000 and '<title>FIT</title>' in dom, f'Screenshot {name} {width}: ' + (re.search(r'<title>(.*?)</title>', dom) or [None, 'no title'])[1])


for locale in ['de_DE', 'en_US']:
    for width in [1280, 390]:
        for key, user in [('team', 5711), ('own', 5713)]:
            shoot(f'actions-open-{key}-{locale[:2]}', f'/mail/index?view=open&actor={user}&tenant=1&locale={locale}', width, ids[key]['3'])
check(state() == seed['before'], 'Showing changed no AI result, used no call, prepared and sent nothing')
php("$db->query('DELETE FROM mailaiaccess WHERE clientid = 1'); $db->query(\"UPDATE mailbox SET aimode = 'off' WHERE address IN ('werkstatt@mail.test', 'auftrag@mail.test')\"); echo 'null';")
print(f'PASS: {checks} counter-case flow checks; screenshots in {shots}')
