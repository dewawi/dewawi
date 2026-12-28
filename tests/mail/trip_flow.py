"""A day away in one shared mailbox (rest order 2026-12-18, part 5) over loopback HTTP with the real ACL and CSRF plugins,
the synthetic IMAP server and headless Chromium for screenshots in German and English at 1280/390 px: 400 new mails (250
advertising mails of one list, 148 other requests, a conversation whose newest mail is an urgent customer request that was
already read on the phone). The user finds the urgent request at the top of "Was ist offen?", reads the conversation at a
glance with its sources, answers in a reply draft (nothing is sent), sets a follow-up, releases the advertising mails
never checked (249: the newest, unread, stands to check in the open view), moves them from the tidy-up group in one request and takes them back, and loses the move permission between two requests. Every
user step that loads a page or posts a form counts as a click; the path and its count are printed. No model is called."""
from pathlib import Path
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
    result = subprocess.run(['php'], input='<?php require ' + json.dumps(str(root/'tests/mail/bootstrap.php')) + '; require ' + json.dumps(str(root/'tests/mail/imap_helpers.php'))
                            + '; $db = Mail_Model_Database::adapter(); ' + code, capture_output=True, text=True, env=dict(os.environ, DEWAWI_MAIL_TEST=str(work)), timeout=300)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)
    return json.loads(result.stdout or 'null')


# 3701 edits, sends and moves in the shared "Reise"; 3702 reads it; 3703 administers the tenant. The newest mail of a conversation (request, our
# answer in Sent, the urgent follow-up) carries a stored AI hint "dringend"; the mailbox's hints are on.
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
imapControl(['op' => 'configure', 'listener' => 'main', 'flags' => ['move' => true]]);
foreach ([3701 => 0, 3702 => 0, 3703 => 1] as $user => $admin) $db->insert('user', ['id' => $user, 'name' => 'Reise ' . $user, 'password' => 'fixture', 'clientid' => 1, 'admin' => $admin, 'activated' => 1, 'deleted' => 0]);
$access = $db->fetchAll('SELECT * FROM mailaiaccess WHERE clientid = 1');
$db->query('INSERT INTO mailaiaccess (clientid, enabled, dailylimit, credential, created, modified, modifiedby) VALUES (1, 1, 50, ?, ?, ?, 0) ON DUPLICATE KEY UPDATE enabled = 1, dailylimit = 50, credential = COALESCE(credential, VALUES(credential))',
	[DEEC_Mail_Credentials::seal($db, Mail_Service_Ai::PURPOSE, Mail_Service_Ai::context(1), 'fake-trip-' . bin2hex(random_bytes(12))), $now, $now]);
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Reise', 'address' => 'trip@mail.test', 'type' => 'shared', 'aimode' => 'manual', 'created' => $now, 'imaphost' => 'mail.test',
	'imapport' => $fixture['ports']['main'], 'imapsecurity' => 'tls', 'imapuser' => $fixture['accounts']['trip']['user'], 'credentialsource' => 'imap', 'syncenabled' => 1,
	'sendmode' => 'own', 'sendaddress' => 'trip@mail.test', 'sendername' => 'Reise', 'smtphost' => 'mail.test', 'smtpport' => 465, 'smtpsecure' => 'ssl', 'smtpauth' => 1, 'smtpuser' => 'trip@mail.test']);
$box = (int)$db->lastInsertId();
$db->update('mailbox', DEEC_Mail_Credentials::encrypt($db, 1, $box, $fixture['accounts']['trip']['password']), ['id = ?' => $box]);
$row = $db->fetchRow('SELECT * FROM mailbox WHERE id = ?', [$box]);
$db->update('mailbox', ['authfingerprint' => Mail_Service_Account::fingerprint($row, 'imap', Mail_Service_Account::own($row)),
	'smtpcredential' => DEEC_Mail_Smtp::seal($db, 'mailbox', $row, 'synthetic-' . bin2hex(random_bytes(6)))], ['id = ?' => $box]);
foreach ([3701 => [1, 1, 1], 3702 => [0, 0, 0]] as $user => [$work, $send, $move]) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => $user, 'canwork' => $work, 'cansend' => $send, 'canmove' => $move, 'created' => $now]);
imapControl(['op' => 'folders', 'mailbox' => 'trip', 'folders' => [['name' => 'INBOX'], ['name' => 'Sent', 'attributes' => ['\\Sent']], ['name' => 'Archive', 'attributes' => ['\\Archive']],
	['name' => 'Junk', 'attributes' => ['\\Junk']], ['name' => 'Trash', 'attributes' => ['\\Trash']]]]);
$mail = static function (string $from, string $subject, string $body, string $id, string $headers = '', string $folder = 'INBOX', array $flags = [], int $minutes = 600) {
	imapControl(['op' => 'add', 'mailbox' => 'trip', 'folder' => $folder, 'flags' => $flags, 'internaldate' => gmdate('d-M-Y H:i:s', time() - $minutes * 60) . ' +0000',
		'data' => "From: $from\r\nTo: trip@mail.test\r\nSubject: $subject\r\nMessage-ID: <$id>\r\n{$headers}Date: " . gmdate('D, d M Y H:i:s +0000', time() - $minutes * 60) . "\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n$body\r\n"]);
};
$mail('Kunde Nord <service@kunde-nord.test>', 'Wartung Kühlanlage', "Guten Tag,\nbitte bieten Sie uns die Wartung unserer Kühlanlage an.\nGruß", 'trip-1@kunde-nord.test', '', 'INBOX', ['\\Seen'], 4000);
$mail('Reise <trip@mail.test>', 'AW: Wartung Kühlanlage', "Guten Tag,\ndie Wartung kostet 480,00 EUR; Termin nach Absprache.\nGruß", 'trip-2@mail.test', "In-Reply-To: <trip-1@kunde-nord.test>\r\nReferences: <trip-1@kunde-nord.test>\r\n", 'Sent', ['\\Seen'], 3000);
for ($i = 1; $i <= 250; $i++) $mail('Angebote <news@shop.test>', "Angebot der Woche $i", "Nur heute: Rabatt $i.", "ad-$i@shop.test", "List-Id: Angebote <angebote.shop.test>\r\nList-Unsubscribe: <mailto:off@shop.test>\r\n", 'INBOX', [], 900 - $i);
for ($i = 1; $i <= 148; $i++) $mail("Firma $i <kontakt$i@firma$i.test>", "Anfrage $i", "Guten Tag,\nbitte um Informationen zu Artikel $i.\nGruß", "req-$i@firma$i.test", '', 'INBOX', [], 700 - $i);
$mail('Kunde Nord <service@kunde-nord.test>', 'AW: Wartung Kühlanlage', "Dringend: Die Kühlanlage ist ausgefallen. Bitte rufen Sie bis morgen zurück.\n\n> die Wartung kostet 480,00 EUR", 'trip-3@kunde-nord.test',
	"In-Reply-To: <trip-2@mail.test>\r\nReferences: <trip-1@kunde-nord.test> <trip-2@mail.test>\r\n", 'INBOX', ['\\Seen'], 30);
for ($run = 0; $run < 20; $run++) {
	$db->update('mailbox', ['syncrequested' => gmdate('Y-m-d H:i:s'), 'nextattempt' => null], ['id = ?' => $box]);
	// A shared mailbox retrieves only its INBOX by default: the administrator has switched on Sent, so our answer is
	// part of the conversation. Sent follows the INBOX as a further folder, possibly in a later run.
	$db->update('mailfolder', ['syncenabled' => 1], ["mailboxid = ? AND role = 'sent'" => $box]);
	if ((new Mail_Service_Sync($db))->run(1, $box, microtime(true) + 120)['status'] === 'ok'
		&& $db->fetchPairs('SELECT folder, COUNT(*) FROM mailmessage WHERE mailboxid = ? GROUP BY folder', [$box]) == ['INBOX' => 400, 'Sent' => 1]) break;
}
$urgent = (int)$db->fetchOne("SELECT id FROM mailmessage WHERE mailboxid = ? AND messageid = 'trip-3@kunde-nord.test'", [$box]);
$first = (int)$db->fetchOne("SELECT id FROM mailmessage WHERE mailboxid = ? AND messageid = 'trip-1@kunde-nord.test'", [$box]);
foreach ([[$first, 'Angebotsanfrage', 'normal', 'Bittet um ein Angebot für die Wartung der Kühlanlage.', null], [$urgent, 'Service', 'dringend', 'Kühlanlage ausgefallen; bittet bis morgen um Rückruf.', 'bis morgen']] as [$id, $category, $priority, $summary, $deadline]) {
	$db->insert('mailai', ['clientid' => 1, 'mailboxid' => $box, 'mailmessageid' => $id, 'rawsha256' => $db->fetchOne('SELECT rawsha256 FROM mailmessage WHERE id = ?', [$id]), 'origin' => 'manual', 'requestedby' => 3701,
		'state' => 'done', 'category' => $category, 'priority' => $priority, 'reply' => 'ja', 'summary' => $summary, 'nextstep' => 'Rückruf', 'deadline' => $deadline, 'created' => $now, 'requested' => $now, 'finished' => $now, 'checked' => $now]);
}
echo json_encode(['box' => $box, 'urgent' => $urgent, 'first' => $first, 'access' => $access, 'counts' => array_map('intval', $db->fetchPairs('SELECT folder, COUNT(*) FROM mailmessage WHERE mailboxid = ? GROUP BY folder', [$box])),
	'ads' => (int)$db->fetchOne("SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND bulkkind = 'list'", [$box])]);
''')
box, urgent = seed['box'], seed['urgent']
check(seed['counts'] == {'INBOX': 400, 'Sent': 1} and seed['ads'] == 250, f'400 new mails and our answer retrieved: {seed["counts"]}, {seed["ads"]} advertising mails')
server = lambda folder='INBOX': php(f"echo json_encode(count(imapControl(['op' => 'state'])['uids'][{json.dumps('trip' if folder == 'INBOX' else 'trip:' + folder)}] ?? []));")
usage = lambda: php("echo json_encode($db->fetchOne(\"SELECT CONCAT((SELECT COUNT(*) FROM mailaiusage), '/', (SELECT COUNT(*) FROM mailai WHERE state IN ('queued', 'waiting')), '/', (SELECT COUNT(*) FROM mailsuggest))\"));")
calls = usage()


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Session:
    def __init__(self, actor, locale='de_DE'):
        self.clicks = []
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        status, body, _ = self.open(f'/mail/index?actor={actor}&tenant=1&locale={locale}')
        self.token = re.search(r'name="dewawi-csrf-token" content="([^"]+)"', body).group(1)

    def open(self, path, data=None, headers=None):
        request = urllib.request.Request(address + path, data=data, headers=headers or {}, method='POST' if data is not None else 'GET')
        try:
            response = self.opener.open(request, timeout=120)
        except urllib.error.HTTPError as error:
            response = error
        return response.status, response.read().decode(), response.headers

    def click(self, what, path, fields=None):
        """One user step: a link or a form; a redirect is followed like a browser does."""
        self.clicks.append(what)
        status, body, headers = self.open(path) if fields is None else self.open(path, urllib.parse.urlencode(list(fields.items() if isinstance(fields, dict) else fields) + [('_csrf', self.token)]).encode(),
                                                                                    {'Content-Type': 'application/x-www-form-urlencoded'})
        location = headers.get('Location')
        if status == 302 and location:
            status, body, headers = self.open(location.replace(address, ''))
            return status, body, location
        return status, body, None


user = Session(3701)
# 1. "Was ist offen?" of the mailbox: the urgent read request is the first row, with its source.
status, body, _ = user.click('Was ist offen?', f'/mail/index?mailbox={box}&view=open')
rows = [int(v) for v in re.findall(r'<a href="/mail/index/message/id/(\d+)\?', body)]
check(status == 200 and rows and rows[0] == urgent and 'Dringend' in body and 'Angebot der Woche' not in body, f'Open view: the urgent request first, no advertising on its first page: {rows[:5]}')
# The advertising list was never read before: its newest mail alone is to check, with the whole series one click away.
checked = user.open(f'/mail/index?mailbox={box}&view=open&rank=check&q=Angebot')[1]
check(set(re.findall(r'Angebot der Woche \d+', checked)) == {'Angebot der Woche 250'} and 'Automatisch versandt – kurz prüfen, ob etwas zu tun ist' in checked
      and re.search(r'href="/mail\?mailbox=%d&amp;view=tidy&amp;group=%d\.news\.[0-9a-f]{64}">Ganze Reihe anzeigen</a>' % (box, box), checked), 'Of 250 unknown advertising mails only the newest is to check')
check(re.search(r'href="/mail/compose/edit\?kind=reply&amp;source=%d"[^>]*data-mail-act="reply"' % urgent, body), 'The row of the open view answers with one click')
# 2. The message: the conversation at a glance with links to its sources, the price we sent, nothing called.
status, body, _ = user.click('Nachricht öffnen', f'/mail/index/message/id/{urgent}?mailbox={box}&view=open')
overview = re.search(r'<details class="dw-mail-overview".*?</details>', body, re.S)
check(status == 200 and overview and 'Bittet um ein Angebot für die Wartung der Kühlanlage.' in overview.group(0) and f'/mail/index/message/id/{seed["first"]}' in overview.group(0)
      and 'beantwortet am' in overview.group(0) and 'Unsere Antworten' in overview.group(0) and 'Kühlanlage ausgefallen' in overview.group(0) and 'Wir sind dran' in overview.group(0),
      'Conversation at a glance: asked, our answer, wanted now, each with its source')
check(usage() == calls, 'Opening calls nothing')
# 3. Answer: a reply draft to the customer with the quote, the text added and saved; nothing is sent.
reply = re.search(r'href="(/mail/compose/edit\?kind=reply&amp;source=' + str(urgent) + r'[^"]*)"', body)
check(reply is not None, 'Reply action on the message')
status, page, _ = user.click('Antworten', html.unescape(reply.group(1)))
form = re.search(r'<form class="dw-mail-compose"(.*?)</form>', page, re.S).group(1)
fields = [(n, html.unescape(v)) for n, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', form)]
fields += [(n, html.unescape(v)) for n, v in re.findall(r'<input class="dw-input" id="[^"]+" name="([^"]+)"[^>]*? value="([^"]*)"', form)]
body_html = html.unescape(re.search(r'<textarea class="editor" id="mail-body" name="body"[^>]*>(.*?)</textarea>', form, re.S).group(1))
check('service@kunde-nord.test' in dict(fields).get('recipients', '') and 'Dringend: Die Kühlanlage' in body_html, 'Reply draft to the customer with the quote')
fields = [(n, v) for n, v in fields if n != 'body'] + [('body', '<p>Guten Tag, wir rufen Sie heute bis 16 Uhr zurück.</p>' + body_html)]
user.clicks.append('Antwort ergänzen (Text, automatisch gespeichert)')
status, saved, _ = user.open('/mail/compose/save', urllib.parse.urlencode(fields + [('_csrf', user.token)]).encode(), {'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest'})
draft = php(f"echo json_encode($db->fetchRow('SELECT state, recipients, body FROM maildraft WHERE sourceid = {urgent} AND userid = 3701'));")
check(status == 200 and draft and draft['state'] == 'open' and 'bis 16 Uhr' in draft['body'] and php(f"echo json_encode((int)$db->fetchOne('SELECT COUNT(*) FROM mailsend WHERE sourceid = {urgent}'));") == 0,
      'Answer saved as a draft; nothing sent')
# 4. Follow-up tomorrow for the team, back on the message.
status, body, _ = user.click('Wiedervorlage morgen', '/mail/index/follow', {'id': urgent, 'op': 'followup', 'value': 'tomorrow', 'revision': 0, 'view': 'open', 'mailbox': box})
check(status == 200 and php(f"echo json_encode($db->fetchOne('SELECT followup FROM mailfollow WHERE mailmessageid = {urgent} AND userid = 0'));") is not None, 'Team follow-up set')
# 5. Tidy up: the advertising list as one group, released, all of it to the archive in one request, then back. Its newest
# mail, unread and to check, stands for the series in the open view (step 1) and comes here only once read: 249.
status, body, _ = user.click('Aufräumen', f'/mail/index?mailbox={box}&view=tidy')
group = re.search(r'href="(/mail(?:/index)?\?[^"]*group=' + str(box) + r'\.news\.[0-9a-f]{64}[^"]*)"', body)
check(status == 200 and group and '249' in body, 'Tidy view: one group of 249 advertising mails')
status, body, _ = user.click('Gruppe öffnen', html.unescape(group.group(1)))
# The series was never checked with AI and never read: "all" takes none of its mails until the user releases exactly these
# 249 (VM-63); a later mail of the series is to check again (tests/mail/triage.php).
release = re.search(r'<div class="dw-alert dw-alert--info dw-mail-release" data-mail-release>.*?</div>', body, re.S)
check(release and '249 Nachrichten dieser Reihe sind noch nicht mit KI geprüft' in release.group(0) and 'Diese 249 zum Aufräumen freigeben' in release.group(0)
      and 'neue bleiben zu prüfen' in release.group(0) and 'Alle 249 Nachrichten dieser Liste auswählen' not in body, 'Not checked yet: none of them in "all", the release of these 249 offered with its scope')
fields = [(n, html.unescape(v)) for n, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', release.group(0))]
status, body, location = user.click('Diese 249 freigeben', '/mail/index/keepgroup', fields)
check(status == 200 and 'Freigegeben: 249 Nachrichten dieser Reihe gehen jetzt mit „Alle“.' in html.unescape(body) and 'data-mail-release>' not in body and 'group=' in (location or ''),
      'Released: the group shown again with the notice and its undo')
bar = re.search(r'<form class="dw-mail-move" id="mail-pick".*?</form>', body, re.S)
hidden = {n: v for n, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', bar.group(0)) if n != '_csrf'}
# "Alle auswählen" ticks every row of the page as well; a row left unticked would stay where it is.
picks = [('pick[]', v) for v in re.findall(r'form="mail-pick" name="pick\[\]" value="(\d+)"', body)]
check('Alle 249 Nachrichten dieser Liste auswählen (alle Seiten)' in body and len(picks) == 50 and 'Gemeinsames Postfach: Das Verschieben gilt auf dem Mailserver für alle Mitglieder.' in body, 'All 249 offered, the shared note')
user.clicks.append('Alle 249 auswählen')
status, body, location = user.click('Archivieren', '/mail/index/move', list(dict(hidden, target='archive', everything='1').items()) + picks)
check('Nach „Archiv“ verschoben: 249.' in body and server('Archive') == 249 and server() == 151, f'249 archived on the server in one request, the newest stays to check: {server("Archive")}')
undo = re.search(r'name="move" value="(\d+)"><input type="hidden" name="token" value="([0-9a-f]{32})"', body)
status, body, _ = user.click('Rückgängig machen', '/mail/index/moveback', {'move': undo.group(1), 'token': undo.group(2), 'mailbox': box})
check('Zurück nach „Posteingang“ verschoben: 249.' in body and server('Archive') == 0 and server() == 400, 'All 249 back in the INBOX')
# 6. The move permission is withdrawn between two requests: the next one moves nothing and the bar is gone.
status, body, _ = user.click('Aufräumen', f'/mail/index?mailbox={box}&view=tidy')
status, body, _ = user.click('Gruppe öffnen', html.unescape(group.group(1)))
bar = re.search(r'<form class="dw-mail-move" id="mail-pick".*?</form>', body, re.S)
hidden = {n: v for n, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', bar.group(0)) if n != '_csrf'}
php("mailActor(3703, 1, 1); (new Mail_Service_Mailbox())->moving(" + str(box) + ", 3701, false); echo 'null';")
answer = user.open('/mail/index/move', urllib.parse.urlencode(list(dict(hidden, target='archive', everything='1').items()) + [('_csrf', user.token)]).encode(), {'Content-Type': 'application/x-www-form-urlencoded'})
after = user.open(html.unescape(group.group(1)))[1]
check(answer[0] == 403 and server('Archive') == 0 and server() == 400 and 'action="/mail/index/move"' not in after and 'name="target"' not in after,
      f'Permission withdrawn between two requests: refused, nothing moved, no move actions left ({answer[0]})')
check(usage() == calls, 'No AI call, check or suggestion along the way')
path = user.clicks[:13]
print(f'Trip: {len(path)} clicks for urgent request, conversation, answer, follow-up, 249 released, archived and back: ' + ' → '.join(path))
# The same answer once more with an explicitly requested AI suggestion (one call of the daily limit, only on request): the
# page names what goes to the provider, the worker writes from the conversation, the suggestion names what it was written
# from, goes above the saved draft and is edited there; nothing is sent. The free path above stays as it was.
ai_start = len(user.clicks)
day_calls = lambda: php("echo json_encode((int)$db->fetchOne('SELECT COALESCE(SUM(calls), 0) FROM mailaiusage'));")
calls_before = day_calls()
status, body, _ = user.click('Nachricht öffnen', f'/mail/index/message/id/{urgent}?mailbox={box}&view=open')
sends = re.search(r'data-mail-reply-suggest-sends="(\d+)">([^<]*)<', body)
check(sends and sends.group(1) == '2' and 'An den KI-Anbieter gehen nur diese Mail, 2 weitere Nachrichten' in html.unescape(sends.group(2)) and 'Ihr Hinweis' in html.unescape(sends.group(2)),
      f'Before the request: the mail, the two messages of its line and the note go to the provider: {sends and sends.groups()}')
request = re.search(r'<form class="dw-mail-reply-suggest__request".*?</form>', body, re.S).group(0)
asked = dict(re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', request))
status, body, _ = user.click('Antwort vorschlagen', '/mail/index/suggest', dict(asked, tone='standard', instruction='Rückruf heute zusagen, Termin für den Techniker offenlassen'))
check(status == 200 and php(f"echo json_encode($db->fetchOne('SELECT state FROM mailsuggest WHERE mailmessageid = {urgent} AND userid = 3701'));") == 'queued' and day_calls() == calls_before, 'Requested; nothing called yet')
written = php(r'''
final class TripProvider implements DEEC_Ai_Provider
{
	public array $sent = [];
	public function structured(string $instruction, string $content, array $schema, int $maxTokens): array
	{
		$this->sent[] = ['failure' => str_contains($content, 'Kühlanlage ist ausgefallen'), 'price' => str_contains($content, '480,00 EUR'), 'note' => str_contains($instruction, 'Rückruf heute zusagen'),
			'ads' => str_contains($content, 'Angebot der Woche')];
		return ['status' => 'ok', 'data' => ['reply' => "Guten Tag,\n\nwir rufen Sie heute zurück. Den Termin für den Techniker nennen wir Ihnen mit [Termin]; die Wartung kostet wie angeboten 480,00 EUR.\n\nMit freundlichen Grüßen",
			'missing' => 'Termin des Technikers eintragen'], 'usage' => ['input' => 900, 'output' => 80]];
	}
	public function model(): string { return Mail_Service_Ai::MODEL; }
}
$provider = new TripProvider();
$result = (new Mail_Service_AiWorker($db))->run(static fn(int $client, array $access): ?DEEC_Ai_Provider => $provider);
echo json_encode(['result' => $result['suggested'], 'sent' => $provider->sent]);
''')
check(written['result']['calls'] == 1 and written['result']['done'] == 1 and written['sent'] == [{'failure': True, 'price': True, 'note': True, 'ads': False}],
      f'The worker writes from the mail, our earlier price and the note; no advertising: {written}')
status, body, _ = user.click('Aktualisieren', f'/mail/index/message/id/{urgent}?mailbox={box}&view=open#mail-reply-suggest')
section = re.search(r'<section class="dw-mail-reply-suggest".*?</section>', body, re.S).group(0)
check('wir rufen Sie heute zurück' in section and 'Grundlage: diese Mail und 2 weitere Nachrichten dieser Unterhaltung.' in section and 'Termin des Technikers eintragen' in section
      and 'data-mail-reply-suggest-amounts' not in section, 'The suggestion names its basis and what is missing; our own earlier price is not flagged')
take = dict(re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', re.search(r'<form class="dw-mail-reply-suggest__take".*?</form>', section, re.S).group(0)))
status, page, location = user.click('In Antwortentwurf übernehmen', '/mail/index/suggest', take)
form = re.search(r'<form class="dw-mail-compose"(.*?)</form>', page, re.S).group(1)
fields = [(n, html.unescape(v)) for n, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', form)]
fields += [(n, html.unescape(v)) for n, v in re.findall(r'<input class="dw-input" id="[^"]+" name="([^"]+)"[^>]*? value="([^"]*)"', form)]
body_html = html.unescape(re.search(r'<textarea class="editor" id="mail-body" name="body"[^>]*>(.*?)</textarea>', form, re.S).group(1))
check('/mail/compose/edit' in (location or '') and body_html.index('wir rufen Sie heute zurück') < body_html.index('bis 16 Uhr') and 'service@kunde-nord.test' in dict(fields).get('recipients', ''),
      'Into the saved draft, above its text, to the customer')
body_html = body_html.replace('[Termin]', 'Mittwoch, 10 Uhr')
user.clicks.append('Termin ergänzen (automatisch gespeichert)')
status, saved, _ = user.open('/mail/compose/save', urllib.parse.urlencode([(n, v) for n, v in fields if n != 'body'] + [('body', body_html), ('_csrf', user.token)]).encode(),
                             {'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest'})
draft = php(f"echo json_encode($db->fetchRow('SELECT state, body FROM maildraft WHERE sourceid = {urgent} AND userid = 3701'));")
check(status == 200 and draft['state'] == 'open' and 'Mittwoch, 10 Uhr' in draft['body'] and 'bis 16 Uhr' in draft['body'] and '[Termin]' not in draft['body']
      and php(f"echo json_encode((int)$db->fetchOne('SELECT COUNT(*) FROM mailsend WHERE sourceid = {urgent}'));") == 0, 'Edited and saved in the draft; nothing sent')
check(day_calls() == calls_before + 1, 'Exactly one call of the daily limit for the suggestion')
ai_path = user.clicks[ai_start:]
print(f'Trip with an AI suggestion: {len(ai_path)} clicks: ' + ' → '.join(ai_path))
# Missing rights: the reader sees the matter and its overview, keeps a private reminder, but gets no reply, move, team
# follow-up or suggestion.
reader = Session(3702)
status, body, _ = reader.open(f'/mail/index/message/id/{urgent}?mailbox={box}&view=open')
check(status == 200 and 'dw-mail-overview' in body and 'kind=reply' not in body and 'id="mail-pick"' not in body and 'id="mail-reply-suggest"' not in body
      and 'data-mail-follow-scope="team"' not in body and 'data-mail-follow-scope="private"' in body, 'Reader: the overview and a private reminder, no reply, move, team follow-up or suggestion')
# An empty list says why and what to do.
empty = f'/mail/index?mailbox={box}&q=' + urllib.parse.quote('keine-solche-anfrage')
check('Keine passenden Nachrichten gefunden. Ändern Sie die Suche oder setzen Sie die Filter zurück.' in user.open(empty)[1], 'Search without matches: what to do')

# --- Screenshots ---------------------------------------------------------------------------------------------------------
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']
php("mailActor(3703, 1, 1); (new Mail_Service_Mailbox())->moving(" + str(box) + ", 3701, true); echo 'null';")
for locale in ['de_DE', 'en_US']:
    for width in [1280, 390]:
        q = f'actor=3701&tenant=1&locale={locale}'
        for name, path, height in [('open', f'/mail/index?mailbox={box}&view=open&{q}', None), ('message', f'/mail/index/message/id/{urgent}?mailbox={box}&view=open&{q}', None),
                                   ('tidy', html.unescape(group.group(1)) + '&' + q, None), ('empty', empty + '&' + q, 900),
                                   ('reader', f'/mail/index/message/id/{urgent}?mailbox={box}&view=open&actor=3702&tenant=1&locale={locale}', None)]:
            target = shots/f'trip-{name}-{locale[:2]}-{width}.png'
            subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{height or (1300 if width > 500 else 2600)}', '--screenshot='+str(target),
                                       '--user-data-dir='+str(work/f'chromium-trip-{width}'), address + path], capture_output=True, timeout=90)
            check(target.stat().st_size > 5000, 'Screenshot ' + target.name)
english = Session(3701, 'en_US').open(f'/mail/index/message/id/{urgent}?mailbox={box}')[1]
check('Conversation at a glance' in english and 'Our answers' in english, 'English')
# Later suites start without this mailbox's hints, access or drafts.
php(f"""$db->query('DELETE FROM maildraft WHERE sourceid = {urgent}'); $db->query('DELETE FROM mailai WHERE mailboxid = {box}'); $db->update('mailbox', ['aimode' => 'off'], ['id = ?' => {box}]);
$db->query('DELETE FROM mailaiaccess WHERE clientid = 1'); foreach (json_decode({json.dumps(json.dumps(seed['access']))}, true) as $row) $db->insert('mailaiaccess', $row);
imapControl(['op' => 'configure', 'listener' => 'main', 'flags' => []]); echo 'null';""")
print(f'PASS: {checks} trip checks over 400 new mails; screenshots in {shots}')
