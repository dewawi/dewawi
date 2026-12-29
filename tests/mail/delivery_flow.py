"""Delivery reports (RFC 3464) over loopback HTTP with the real ACL and CSRF plugins, then headless Chromium in German and
English at 1280/390 px with screenshots: a report that failed for one of two recipients shows each recipient with what the
report says and links the message it concerns, which in turn names the report; the open view lists the report under
"Zu prüfen" with its badge; the send state stays; another tenant sees nothing. Synthetic messages only; nothing is sent."""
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


# 4951 owns the personal mailbox "Versand"; 4952 belongs to tenant 2. The offer was sent from the mailbox, the report names
# it in its header part; one recipient failed, the other was delivered.
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
foreach ([4951 => 1, 4952 => 2] as $user => $client) $db->insert('user', ['id' => $user, 'name' => 'Person ' . $user, 'password' => 'fixture', 'clientid' => $client, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Versand', 'address' => 'versand@mail.test', 'type' => 'personal', 'owneruserid' => 4951, 'aimode' => 'off', 'created' => $now, 'imaphost' => 'mail.test',
	'imapport' => 993, 'imapsecurity' => 'tls', 'imapuser' => 'versand@mail.test', 'credentialsource' => 'imap', 'syncenabled' => 1, 'syncstatus' => 'ok', 'lastsuccess' => $now, 'foldersync' => $now]);
$box = (int)$db->lastInsertId();
$db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $box, 'userid' => 4951, 'canwork' => 0, 'created' => $now]);
$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $box, 'name' => 'INBOX', 'role' => 'inbox', 'pathdelimiter' => '/', 'uidvalidity' => 7, 'uidnext' => 900, 'servercount' => 2, 'pendingcount' => 0,
	'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
$import = static fn(string $raw, int $uid) => (new Mail_Service_Import($db))->import(1, $box, $raw, ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => $uid, 'arrival' => true, 'seen' => false])['id'];
$date = gmdate('D, d M Y H:i:s +0000', time() - 3600);
$offer = $import("From: Versand <versand@mail.test>\r\nTo: <einkauf@kunde-nord.test>, <technik@kunde-nord.test>\r\nSubject: Angebot 4711\r\nMessage-ID: <offer-4711@mail.test>\r\nDate: $date\r\n"
	. "Content-Type: text/plain; charset=utf-8\r\n\r\nAnbei unser Angebot.\r\n", 1);
$status = "Reporting-MTA: dns; relay.test\r\n\r\nFinal-Recipient: rfc822; einkauf@kunde-nord.test\r\nAction: failed\r\nStatus: 5.1.1\r\n\r\n"
	. "Final-Recipient: rfc822; technik@kunde-nord.test\r\nAction: delivered\r\nStatus: 2.0.0\r\n";
$report = $import("From: Mail Delivery System <mailer-daemon@relay.test>\r\nTo: <versand@mail.test>\r\nSubject: Unzustellbar: Angebot 4711\r\nMessage-ID: <report-1@relay.test>\r\n"
	. "Date: " . gmdate('D, d M Y H:i:s +0000') . "\r\nMIME-Version: 1.0\r\nContent-Type: multipart/report; report-type=delivery-status; boundary=\"r\"\r\n\r\n"
	. "--r\r\nContent-Type: text/plain\r\n\r\nDie Nachricht konnte nicht an alle Empfänger zugestellt werden.\r\n--r\r\nContent-Type: message/delivery-status\r\n\r\n$status\r\n"
	. "--r\r\nContent-Type: text/rfc822-headers\r\n\r\nMessage-ID: <offer-4711@mail.test>\r\nSubject: Angebot 4711\r\n\r\n--r--\r\n", 2);
// A second mailbox of the same owner gets a report with the same subject naming the offer of "Versand", its recipient text
// markup; reports in "Versand" name a Message-ID with other than ASCII, of 501 and of 513 characters.
$db->insert('mailbox', ['clientid' => 1, 'name' => 'Lager', 'address' => 'lager@mail.test', 'type' => 'personal', 'owneruserid' => 4951, 'aimode' => 'off', 'created' => $now, 'imaphost' => 'mail.test',
	'imapport' => 993, 'imapsecurity' => 'tls', 'imapuser' => 'lager@mail.test', 'credentialsource' => 'imap', 'syncenabled' => 1, 'syncstatus' => 'ok', 'lastsuccess' => $now, 'foldersync' => $now]);
$other = (int)$db->lastInsertId();
$db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $other, 'userid' => 4951, 'canwork' => 0, 'created' => $now]);
$db->insert('mailfolder', ['clientid' => 1, 'mailboxid' => $other, 'name' => 'INBOX', 'role' => 'inbox', 'pathdelimiter' => '/', 'uidvalidity' => 7, 'uidnext' => 900, 'servercount' => 1, 'pendingcount' => 0,
	'lastsync' => $now, 'fullsync' => $now, 'syncstatus' => 'ok', 'created' => $now]);
$dsn = static fn(int $n, string $recipient, string $reported, string $action = 'failed') => "From: Mail Delivery System <mailer-daemon@relay.test>\r\nTo: <versand@mail.test>\r\nSubject: Unzustellbar: Angebot 4711\r\n"
	. "Message-ID: <report-$n@relay.test>\r\nDate: " . gmdate('D, d M Y H:i:s +0000') . "\r\nMIME-Version: 1.0\r\nContent-Type: multipart/report; report-type=delivery-status; boundary=\"r\"\r\n\r\n"
	. "--r\r\nContent-Type: text/plain\r\n\r\nReport.\r\n--r\r\nContent-Type: message/delivery-status\r\n\r\nReporting-MTA: dns; relay.test\r\n\r\nFinal-Recipient: rfc822; $recipient\r\nAction: $action\r\nStatus: 5.1.1\r\n\r\n"
	. "--r\r\nContent-Type: text/rfc822-headers\r\n\r\nMessage-ID: <$reported>\r\nSubject: Angebot 4711\r\n\r\n--r--\r\n";
$foreign = (new Mail_Service_Import($db))->import(1, $other, $dsn(2, '<img src=x onerror=alert(1)>@kunde-nord.test', 'offer-4711@mail.test'), ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => 1, 'arrival' => true, 'seen' => false])['id'];
$odd = [$import($dsn(3, 'einkauf@kunde-nord.test', 'angebot-büro@mail.test'), 3), $import($dsn(4, 'einkauf@kunde-nord.test', str_repeat('a', 491) . '@mail.test'), 4),
	$import($dsn(5, 'einkauf@kunde-nord.test', str_repeat('a', 503) . '@mail.test'), 5)];
// Only a report naming a message sent from its mailbox is to check (KO 28.12., backscatter): here one sent through DEWAWI
// without a stored copy, in reply to a received request. Reports naming that received request, an unknown Message-ID or an
// own message of "Lager" only carry their badge; a status part attached to an ordinary message is no report.
$received = $import("From: Einkauf <einkauf@kunde-nord.test>\r\nTo: <versand@mail.test>\r\nSubject: Anfrage 4712\r\nMessage-ID: <anfrage-4712@kunde-nord.test>\r\nDate: $date\r\n"
	. "Content-Type: text/plain; charset=utf-8\r\n\r\nBitte um ein Angebot.\r\n", 6);
$db->insert('maildraft', ['clientid' => 1, 'userid' => 4951, 'mailboxid' => $box, 'kind' => 'reply', 'sourceid' => $received, 'state' => 'sent', 'created' => $now, 'modified' => $now]);
$db->insert('mailsend', ['clientid' => 1, 'userid' => 4951, 'draftid' => (int)$db->lastInsertId(), 'revision' => 1, 'fingerprint' => str_repeat('f', 64), 'mailboxid' => $box, 'kind' => 'reply', 'sourceid' => $received,
	'state' => 'accepted', 'messageid' => 'sent-4712@mail.test', 'created' => $now, 'finished' => $now]);
(new Mail_Service_Import($db))->import(1, $other, "From: Lager <lager@mail.test>\r\nTo: <einkauf@kunde-nord.test>\r\nSubject: Lieferschein 4711\r\nMessage-ID: <lager-4711@mail.test>\r\nDate: $date\r\n"
	. "Content-Type: text/plain; charset=utf-8\r\n\r\nAnbei der Lieferschein.\r\n", ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => 2, 'arrival' => true, 'seen' => true]);
// The binding to the mailbox itself: in "Lager" a copy from the address of "Versand" (Bcc) and a message sent through DEWAWI
// from "Lager"; reports in "Versand" naming either only carry their badge. A report that all was delivered or relayed
// (other) names our own reply sent through DEWAWI and is no matter to check either.
(new Mail_Service_Import($db))->import(1, $other, "From: Versand <versand@mail.test>\r\nTo: <einkauf@kunde-nord.test>\r\nBcc: <lager@mail.test>\r\nSubject: Angebot 4713\r\nMessage-ID: <bcc-4713@mail.test>\r\nDate: $date\r\n"
	. "Content-Type: text/plain; charset=utf-8\r\n\r\nAnbei unser Angebot.\r\n", ['type' => 'imap', 'folder' => 'INBOX', 'uidvalidity' => 7, 'uid' => 3, 'arrival' => true, 'seen' => true]);
$db->insert('maildraft', ['clientid' => 1, 'userid' => 4951, 'mailboxid' => $other, 'kind' => 'new', 'state' => 'sent', 'created' => $now, 'modified' => $now]);
$db->insert('mailsend', ['clientid' => 1, 'userid' => 4951, 'draftid' => (int)$db->lastInsertId(), 'revision' => 1, 'fingerprint' => str_repeat('e', 64), 'mailboxid' => $other, 'kind' => 'new',
	'state' => 'accepted', 'messageid' => 'lager-sent-1@mail.test', 'created' => $now, 'finished' => $now]);
$signs = ['sent' => $import($dsn(6, 'einkauf@kunde-nord.test', 'sent-4712@mail.test'), 7), 'received' => $import($dsn(7, 'einkauf@kunde-nord.test', 'anfrage-4712@kunde-nord.test'), 8),
	'unknown' => $import($dsn(8, 'einkauf@kunde-nord.test', 'unknown-1@relay.test'), 9), 'other' => $import($dsn(9, 'einkauf@kunde-nord.test', 'lager-4711@mail.test'), 10),
	'bcc' => $import($dsn(10, 'einkauf@kunde-nord.test', 'bcc-4713@mail.test'), 12), 'othersent' => $import($dsn(11, 'einkauf@kunde-nord.test', 'lager-sent-1@mail.test'), 13),
	'delivered' => $import($dsn(12, 'einkauf@kunde-nord.test', 'sent-4712@mail.test', 'delivered'), 14)];
$attached = $import("From: Kollege <kollege@kunde-nord.test>\r\nTo: <versand@mail.test>\r\nSubject: Unzustellbar: Angebot 4711\r\nMessage-ID: <attached-1@kunde-nord.test>\r\nDate: $date\r\n"
	. "MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"a\"\r\n\r\n--a\r\nContent-Type: text/plain\r\n\r\nSiehe Anhang.\r\n--a\r\nContent-Type: message/delivery-status\r\n"
	. "Content-Disposition: attachment; filename=\"status.dsn\"\r\n\r\nReporting-MTA: dns; relay.test\r\n\r\nFinal-Recipient: rfc822; einkauf@kunde-nord.test\r\nAction: failed\r\nStatus: 5.1.1\r\n\r\n"
	. "--a\r\nContent-Type: text/rfc822-headers\r\n\r\nMessage-ID: <offer-4711@mail.test>\r\n\r\n--a--\r\n", 11);
$ids = [$offer, $report, $foreign, ...$odd, $received, ...array_values($signs), $attached];
$list = implode(',', array_map('intval', $ids));
echo json_encode(['box' => $box, 'offer' => $offer, 'report' => $report, 'foreign' => $foreign, 'signs' => $signs, 'attached' => $attached, 'stored' => $db->fetchRow('SELECT deliveryreport, deliveryfor FROM mailmessage WHERE id = ?', [$report]),
	'others' => $db->fetchAll('SELECT deliveryreport, deliveryfor FROM mailmessage WHERE id IN (?, ?, ?, ?) ORDER BY id', [$foreign, ...$odd]), 'ids' => $ids,
	'attachedStored' => $db->fetchRow('SELECT deliveryreport, deliveryfor FROM mailmessage WHERE id = ?', [$attached]),
	'before' => [$db->fetchAll("SELECT id, workstate, bulkkind, folder FROM mailmessage WHERE id IN ($list) ORDER BY id"), (int)$db->fetchOne('SELECT COUNT(*) FROM mailsend')]]);
''')
OFFER, REPORT, FOREIGN, IDS, SIGNS, ATTACHED = seed['offer'], seed['report'], seed['foreign'], seed['ids'], seed['signs'], seed['attached']
check(seed['stored'] == {'deliveryreport': 'partial', 'deliveryfor': 'offer-4711@mail.test'}, 'Stored outcome and reported message: ' + json.dumps(seed['stored']))
check(seed['others'] == [{'deliveryreport': 'failed', 'deliveryfor': 'offer-4711@mail.test'}] + [{'deliveryreport': 'failed', 'deliveryfor': None}] * 3,
      'A Message-ID with other than ASCII or of more than 500 characters is stored as none, never shortened: ' + json.dumps(seed['others']))
check(seed['attachedStored'] == {'deliveryreport': None, 'deliveryfor': None}, 'A status part attached to an ordinary message is no report: ' + json.dumps(seed['attachedStored']))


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


owner, foreign = Session(4951), Session(4952, tenant=2)
status, page = owner.get(f'/mail/index/message/id/{REPORT}')
section = re.search(r'<section class="dw-mail-delivery".*?</section>', page, re.S)
check(status == 200 and section and 'data-mail-delivery="partial"' in section.group(0) and 'Zustellung teilweise fehlgeschlagen' in section.group(0), 'The report names its outcome')
check(re.search(r'einkauf@kunde-nord\.test: <strong>nicht zugestellt</strong> <span class="dw-mail-muted">\(5\.1\.1\)', section.group(0))
      and re.search(r'technik@kunde-nord\.test: <strong>zugestellt</strong> <span class="dw-mail-muted">\(2\.0\.0\)', section.group(0)), 'Each recipient with what the report says and its code')
check(f'/mail/index/message/id/{OFFER}"' in section.group(0) and 'Versandstatus und Vorgang bleiben unverändert' in section.group(0), 'The report links the message it concerns and changes nothing')
status, page = owner.get(f'/mail/index/message/id/{OFFER}')
check(status == 200 and re.search(r'data-mail-delivery-report="partial"[^>]*><span>Zustellung teilweise fehlgeschlagen – Zustellbericht vom .*?zu dieser Nachricht oder einer Antwort darauf\.\s*<a href="[^"]*/mail/index/message/id/%d"' % REPORT, page, re.S),
      'The message it concerns names the report and links it')
check(page.count('data-mail-delivery-report=') == 1 and f'/mail/index/message/id/{FOREIGN}"' not in page, 'Only the report of its own mailbox is named at the message')
status, page = owner.get(f'/mail/index/message/id/{FOREIGN}')
section = re.search(r'<section class="dw-mail-delivery".*?</section>', page, re.S)
check(status == 200 and section and f'/mail/index/message/id/{OFFER}"' not in section.group(0) and 'data-mail-delivery="failed"' in section.group(0),
      'A report in another mailbox links nothing there and shows nothing of it, even with the same Message-ID and subject')
check('&lt;img src=x onerror=alert(1)&gt;@kunde-nord.test' in section.group(0) and '<img src=x' not in page, 'What a report says is shown escaped')
status, page = owner.get('/mail/index?view=open')
row = re.search(r'data-mail-row="%d".*?</tr>' % REPORT, page, re.S)
check(status == 200 and row and 'data-mail-delivery="partial"' in row.group(0) and 'Zustellbericht – prüfen, welche Empfänger betroffen sind' in row.group(0), 'Listed to check with its badge and reason')
rows = {i: (re.search(r'data-mail-row="%d".*?</tr>' % i, page, re.S) or re.match('', '')).group(0) for i in [*SIGNS.values(), FOREIGN, ATTACHED]}
reason = 'Zustellbericht – prüfen, welche Empfänger betroffen sind'
check(reason in rows[SIGNS['sent']], 'A report naming a message sent through DEWAWI is to check')
check(not any(reason in rows[i] for i in [SIGNS['received'], SIGNS['unknown'], SIGNS['other'], FOREIGN, ATTACHED]),
      'Reports naming a received message, an unknown one or an own message of another mailbox, and a status part as an attachment, are not to check as a report')
check(not any(reason in rows[SIGNS[k]] for k in ['bcc', 'othersent', 'delivered']),
      'Only a message of the report\'s own mailbox counts, a copy from its address or a sending elsewhere does not; a report that all was delivered is no matter to check')
status, page = owner.get('/mail/index')
listed = {i: (re.search(r'data-mail-row="%d".*?</tr>' % i, page, re.S) or re.match('', '')).group(0) for i in [*SIGNS.values(), ATTACHED]}
check(status == 200 and all('data-mail-delivery="failed"' in listed[SIGNS[k]] for k in SIGNS if k != 'delivered') and 'data-mail-delivery="other"' in listed[SIGNS['delivered']]
      and listed[ATTACHED] and 'data-mail-delivery' not in listed[ATTACHED],
      'Every report keeps its badge, the attachment gets none')
status, page = foreign.get(f'/mail/index/message/id/{REPORT}')
check('dw-mail-delivery' not in page and 'kunde-nord' not in page, f'Another tenant sees nothing of the report ({status})')
english = Session(4951, locale='en_US').get(f'/mail/index/message/id/{REPORT}')[1]
check('Delivery partly failed' in english, 'English report')

shots = work/'screenshots'
shots.mkdir(exist_ok=True)
chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']


def shoot(name, path, width):
    """A screenshot of a page, checked for horizontal overflow (the page in a frame of the width, as a phone shows it)."""
    page = work/'browser.html'
    page.write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{border:0;display:block}</style><iframe id="f" style="width:%dpx;height:100vh" src="%s"></iframe>'
                    '<script>document.getElementById("f").onload=function(){const d=this.contentDocument;'
                    'document.title=(d.documentElement.scrollWidth>this.clientWidth+1?"OVERFLOW":"FIT")}</script>' % (width, path))
    target = shots/f'{name}-{width}.png'
    subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{1100 if width > 500 else 1600}', '--screenshot='+str(target),
                               '--user-data-dir='+str(work/f'chromium-delivery-{width}'), address+'/'+page.name], capture_output=True, timeout=60)
    dom = subprocess.run(chromium + ['--virtual-time-budget=8000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-delivery-{width}'), address+'/'+page.name], capture_output=True, text=True, timeout=60).stdout
    check(target.stat().st_size > 5000 and '<title>FIT</title>' in dom, f'Screenshot {name} {width}: ' + (re.search(r'<title>(.*?)</title>', dom) or [None, 'no title'])[1])


for locale in ['de_DE', 'en_US']:
    for width in [1280, 390]:
        q = f'actor=4951&tenant=1&locale={locale}'
        shoot(f'delivery-report-{locale[:2]}', f'/mail/index/message/id/{REPORT}?{q}', width)
        shoot(f'delivery-offer-{locale[:2]}', f'/mail/index/message/id/{OFFER}?{q}', width)
        # Unread again: once read, a report leaves "Was ist offen?" and is to check under "Aufräumen".
        php(f"$db->update('mailmessageuser', ['seen' => 0], ['mailmessageid = ?' => {REPORT}]); echo 'null';")
        shoot(f'delivery-open-{locale[:2]}', f'/mail/index?view=open&{q}', width)
after = php(f"echo json_encode([$db->fetchAll('SELECT id, workstate, bulkkind, folder FROM mailmessage WHERE id IN ({','.join(map(str, IDS))}) ORDER BY id'), (int)$db->fetchOne('SELECT COUNT(*) FROM mailsend')]);")
check(after == seed['before'], 'Reading and showing the reports changed no message and sent nothing: ' + json.dumps(after))
# Later suites start without these mailboxes to retrieve.
php("$db->update('mailbox', ['syncenabled' => 0], ['clientid = 1', 'address IN (?)' => ['versand@mail.test', 'lager@mail.test']]); echo 'null';")
print(f'PASS: {checks} delivery report flow checks; screenshots in {shots}')
