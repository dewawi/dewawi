"""Answering a message in its unfolded list row (P3) over loopback HTTP with the real ACL and CSRF plugins, on the fixture of
compose_flow.py (writer 2701 sends as "Vertrieb Flow", 2702 only reads): the form offers only the text and the follow-up,
the GET changes nothing; "Senden und erledigen", "Senden und warten bis" (counterpart derived from the contact or chosen,
+3 working days) and "Nur senden" send once through the synthetic SMTP server (nothing relayed) with recipients, sender
and subject of the server only; fields of the list for recipients, sender, subject or files are ignored; a refused
follow-up sends nothing; a send not accepted by every recipient leaves the message open; a repeated request sends
nothing again. Then headless Chromium in German and English at 1280 and 390 px with screenshots. The editor opened directly
without a usable sender names the reason (VM-176), as does a saved draft whose senders are no longer
usable (VM-207)."""
from pathlib import Path
import base64
import datetime
import email
import email.policy
import html
import http.cookiejar
import json
import os
import re
import shutil
import socket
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
smtp = json.loads((work/'smtp-fixture.json').read_text())
BOX = json.loads((work/'compose-flow.json').read_text())['box']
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


def control(request):
    with socket.create_connection(('127.0.0.1', smtp['control']), timeout=10) as connection:
        connection.sendall((json.dumps(request) + '\n').encode())
        return json.loads(connection.makefile().readline())


def received():
    return [dict(message, raw=base64.b64decode(message['data'])) for message in control({'op': 'state'})['messages']]


# Messages of the shared mailbox "Vertrieb Flow": from the contact 2751 (a customer), from an unknown sender whose Reply-To
# is new to the conversation, with a Reply-To of two addresses (one refused by the SMTP server), and one per browser check.
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
$box = ''' + str(BOX) + r''';
$db->update('mailboxuser', ['canwork' => 1, 'cansend' => 1], ['mailboxid = ?' => $box, 'userid = ?' => 2701]);
$db->query("INSERT IGNORE INTO contactrole (parentid, role, clientid, created, createdby, deleted) VALUES (2751, 'customer', 1, ?, 0, 0)", [$now]);
$n = 0;
$add = static function (string $subject, array $values = []) use ($db, $now, $box, &$n): int {
	$n++;
	$db->insert('mailmessage', $values + ['clientid' => 1, 'mailboxid' => $box, 'sourcekey' => hash('sha256', 'replyflow' . $n), 'source' => 'import', 'folder' => 'INBOX', 'subject' => $subject, 'fromname' => 'Eva Einkauf',
		'fromaddress' => 'einkauf@flow-kaelte.test', 'recipients' => json_encode([['name' => '', 'address' => 'vertrieb-flow@firma.test']]), 'messageid' => 'antwort' . $n . '@flow-kaelte.test',
		'bodytext' => "Guten Tag,\nbitte um Rückmeldung zu {$subject}.", 'searchtext' => $subject, 'receivedutc' => gmdate('Y-m-d H:i:s', time() - 3600 * $n), 'seenatimport' => 0,
		'parsestatus' => 'complete', 'rawpath' => 'files/mail/replyflow/' . $n, 'rawsize' => 1, 'rawsha256' => str_repeat('d', 64), 'created' => $now]);
	return (int)$db->lastInsertId();
};
$unknown = static fn(string $who) => ['fromname' => 'Neu', 'fromaddress' => "$who@unbekannt.test", 'replyto' => json_encode([['name' => '', 'address' => "andere-$who@unbekannt.test"]])];
$ids = ['done' => $add('Antwort und erledigen'), 'wait' => $add('Antwort und warten'), 'ask' => $add('Antwort an Unbekannt', $unknown('frage')), 'plain' => $add('Nur senden bitte'),
	'partial' => $add('Antwort an zwei', ['replyto' => json_encode([['name' => '', 'address' => 'einkauf@flow-kaelte.test'], ['name' => '', 'address' => 'abgelehnt@flow-kaelte.test']])]),
	'refuse' => $add('Antwort mit Ablehnungen'), 'thread' => $add('Antwort mit neuer Nachricht')];
foreach (['de_DE', 'en_US'] as $locale) foreach ([1280, 390] as $width) {
	$ids["ask$locale$width"] = $add("Frage im Browser $locale $width", $unknown("browser-$width-" . substr($locale, 0, 2)));
	$ids["done$locale$width"] = $add("Erledigen im Browser $locale $width");
}
echo json_encode($ids);
''')
ids = seed


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Session:
    def __init__(self, actor, tenant=1, locale='de_DE'):
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        status, body, _ = self.get(f'/mail/index?mailbox={BOX}&actor={actor}&tenant={tenant}&locale={locale}')
        token = re.search(r'name="dewawi-csrf-token" content="([^"]+)"', body)
        self.token = token.group(1) if token else ''

    def open(self, path, data=None, headers=None):
        request = urllib.request.Request(address + path, data=data, headers=headers or {}, method='POST' if data is not None else 'GET')
        try:
            response = self.opener.open(request, timeout=90)
        except urllib.error.HTTPError as error:
            response = error
        return response.status, response.read().decode(), response.headers

    def get(self, path):
        return self.open(path)

    def post(self, path, fields, token=True, xhr=True):
        fields = list(fields.items()) if isinstance(fields, dict) else list(fields)
        headers = {'Content-Type': 'application/x-www-form-urlencoded'}
        if token:
            headers['X-DEWAWI-CSRF'] = self.token
        if xhr:
            headers['X-Requested-With'] = 'XMLHttpRequest'
        return self.open(path, urllib.parse.urlencode(fields).encode(), headers)


def expand(session, message):
    status, body, _ = session.get(f'/mail/index/expand/id/{message}?mailbox={BOX}')
    check(status == 200, f'Unfolded: {status}')
    return body


def form(body):
    """The reply form of an unfolded row: its hidden fields, the offered follow-ups and its other controls."""
    match = re.search(r'<form class="dw-mail-reply"(.*?)</form>', body, re.S)
    if not match:
        return None
    part = match.group(1)
    return {'fields': {n: html.unescape(v) for n, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', part)},
            'after': re.findall(r'name="after" value="([a-z]+)"', part), 'day': (re.findall(r'type="date" name="day" value="([^"]*)" min="([^"]*)"', part) or [None])[0],
            'waitingon': 'name="waitingon"' in part, 'names': sorted(set(re.findall(r'name="([^"]+)"', part))), 'html': part}


def reply(session, message, after, text='Vielen Dank, wir melden uns.', extra=(), **values):
    shown = form(expand(session, message))
    fields = dict(shown['fields'], text=text, after=after, **values)
    if after == 'wait' and 'day' not in values:
        fields['day'] = shown['day'][0]
    status, body, _ = session.post('/mail/index/reply', list(fields.items()) + list(extra))
    return status, (json.loads(body) if body.startswith('{') else body), shown


def state(message):
    return php(f"echo json_encode($db->fetchRow('SELECT m.workstate, m.workrevision, f.need, f.waitingon, f.followup, f.revision FROM mailmessage m LEFT JOIN mailfollow f ON f.clientid = m.clientid AND f.mailmessageid = m.id AND f.userid = 0 WHERE m.id = {int(message)}'));")


def counts():
    return php("echo json_encode(array_map('intval', $db->fetchRow('SELECT (SELECT COUNT(*) FROM maildraft) AS drafts, (SELECT COUNT(*) FROM mailsend) AS sends, (SELECT COUNT(*) FROM mailfollowlog) AS log')));") | {'smtp': len(received())}


def fingerprint():
    return php('echo json_encode(array_map(fn($row) => $row["Checksum"], $db->fetchAll("CHECKSUM TABLE mailmessage, mailmessageuser, mailfollow, mailfollowlog, maildraft, maildraftfile, mailsend, emailmessage")));')


control({'op': 'configure', 'behaviour': {}})
writer = Session(2701)
check(writer.token != '', 'Signed in')

# The unfolded row offers the reply, which changes nothing: the editor token is only a random value until the reply is sent.
before, sums = counts(), fingerprint()
body = expand(writer, ids['done'])
shown = form(body)
check(shown and fingerprint() == sums and counts() == before, 'Unfolding with the reply form changes nothing')
check(shown['after'] == ['done', 'wait', 'none'] and not shown['waitingon'] and shown['names'] == sorted(set(['_csrf', 'after', 'day', 'text', 'id', 'token', 'bound', 'seen', 'workrevision', 'followrevision', 'mailbox']))
      and re.fullmatch(r'[0-9a-f]{32}', shown['fields']['token']) and re.fullmatch(r'[0-9a-f]{64}', shown['fields']['bound']), 'Only the text, the follow-up and its day; no recipients, sender, subject or files: ' + str(shown['names']))
check('An: einkauf@flow-kaelte.test · Absender: Vertrieb Flow GmbH &lt;vertrieb-flow@firma.test&gt;' in shown['html'] and 'dw-mail-reply__newcomer' not in shown['html'],
      'Recipient and sender named, nothing new in the conversation: ' + str(re.findall(r'<p class="[^"]*dw-mail-reply__(?:people|newcomer)[^>]*>.*?</p>', shown['html'], re.S)))
day, minimum = shown['day']
offset = (datetime.date.fromisoformat(day) - datetime.date.fromisoformat(minimum)).days
check(datetime.date.fromisoformat(day).isoweekday() <= 5 and 3 <= offset <= 5, f'+3 working days, from today on: {day} {minimum}')
check(form(expand(writer, ids['done']))['fields']['token'] != shown['fields']['token'], 'A new token per unfolding')
check(form(expand(Session(2702), ids['done'])) is None and 'data-mail-reply' not in expand(Session(2702), ids['done']), 'A reader without the send permission is offered no reply')
# VM-176: the editor opened directly (kind=reply) without a usable sender names the reason of each allowed sender with
# its next step, a new message without one the missing permission; without the mailbox (no member) or outside the
# account's own tenant the refusal stays as it was. Nothing is stored.
alert = lambda page: re.sub(r'\s+', ' ', html.unescape(re.sub(r'<[^>]+>', ' ', (re.search(r'<(?:div|p) class="dw-alert dw-alert--danger" role="alert">.*?</(?:div|p)>(?=\s*<p><a)', page, re.S) or re.match('', '')).group(0)))).strip()
direct = f'/mail/compose/edit?kind=reply&source={ids["done"]}'
drafts = "echo $db->fetchOne('SELECT COUNT(*) FROM maildraft WHERE clientid = 1');"
stored = php(drafts)
status, page, _ = Session(2702).get(direct)
check(status == 403 and alert(page) == 'Diese E-Mail kann noch nicht geschrieben werden, weil kein Absender nutzbar ist: Vertrieb Flow: Für dieses Postfach fehlt Ihnen das Senderecht. Es vergibt die Verwaltung des Postfachs.'
      and 'data-mail-compose' not in page, 'Direct reply without a usable sender names the reason: ' + str((status, alert(page))))
status, page, _ = Session(2702, locale='en_US').get(direct)
check(status == 403 and alert(page) == "This email cannot be written yet because no sender can be used: Vertrieb Flow: You do not have the permission to send as this mailbox. The mailbox's administrators grant it.",
      'Reason in English: ' + str((status, alert(page))))
status, page, _ = Session(2703).get('/mail/compose/edit')
check(status == 403 and alert(page) == 'Diese E-Mail kann noch nicht geschrieben werden, weil kein Absender nutzbar ist: Ihnen fehlt die Berechtigung zum Senden von E-Mails.', 'New message without the send permission names it: ' + str((status, alert(page))))
status, page, _ = Session(2703).get(direct)
check(status == 404 and alert(page) == 'Die Nachricht oder der Anhang ist nicht vorhanden oder für Sie nicht freigegeben.', 'Without the mailbox the message stays unknown: ' + str((status, alert(page))))
status, page, _ = Session(2701, 3).get(direct)
check(status == 403 and alert(page) == 'Sie haben keinen Zugriff auf den Posteingang.', 'Outside the own tenant: no access, no sender named: ' + str((status, alert(page))))
check(php(drafts) == stored, 'A refused editor stores nothing')
# VM-207: a saved reply whose sender is no longer usable (no send permission for the mailbox) names the cause above the
# reason of each sender with its mailbox, one below the other in one alert, like the refusal above; nothing is stored.
DRAFT = int(php("$db->insert('maildraft', ['clientid' => 1, 'userid' => 2702, 'kind' => 'reply', 'sourceid' => " + str(ids['done']) + ", 'subject' => 'Ohne Absender', 'recipients' => 'eva@flow-kaelte.test', 'cc' => '', 'bcc' => '', 'body' => '<p>Gespeichert</p>', 'state' => 'open', 'revision' => 1, 'created' => gmdate('Y-m-d H:i:s'), 'modified' => gmdate('Y-m-d H:i:s')]); echo $db->lastInsertId();"))
reasons = lambda page: [re.sub(r'\s+', ' ', html.unescape(re.sub(r'<[^>]+>', '', text))).strip() for text in re.findall(r'<p>(.*?)</p>', (re.search(r'<div class="dw-alert dw-alert--danger" role="alert"><div class="dw-mail-alert">(.*?)</div></div>', page, re.S) or re.match('', '')).group(0), re.S)]
stored = php(drafts)
status, page, _ = Session(2702).get(f'/mail/compose/edit/id/{DRAFT}')
shown = reasons(page)
check(status == 200 and len(shown) >= 2 and shown[0] == 'Diese E-Mail kann noch nicht geschrieben werden, weil kein Absender nutzbar ist:' and 'Vertrieb Flow: Für dieses Postfach fehlt Ihnen das Senderecht. Es vergibt die Verwaltung des Postfachs.' in shown[1:]
      and page.count('dw-alert--danger') == 1 and 'Gespeichert' in page, 'Saved draft without a usable sender: cause and reasons with their mailbox: ' + str((status, shown)))
check(php(drafts) == stored, 'Opening it stores nothing')

# Senden und erledigen, with foreign fields that must not reach the message: only the text counts, escaped, in the body only.
foreign = [('to', 'evil@evil.test'), ('recipients', 'evil@evil.test'), ('cc', 'cc@evil.test'), ('bcc', 'bcc@evil.test'), ('subject', 'Gefälscht'), ('identity', 'user'), ('attachments[]', '1'), ('targets[]', 'contact:1')]
text = "Guten Tag,\r\n<script>alert(1)</script> & <b>fett</b>\r\nBcc: boss@evil.test\r\n\r\nViele Grüße"
before = counts()
status, result, shown = reply(writer, ids['done'], 'done', text, foreign)
check(status == 200 and result['ok'] and result['state'] == 'done' and result['message'] == 'Gesendet an einkauf@flow-kaelte.test und erledigt.' and re.fullmatch(r'/mail/compose/view/id/\d+', result['view']),
      f'Sent and done: {status} {result}')
sent = received()[-1]
mime = email.message_from_bytes(sent['raw'], policy=email.policy.default)
content = mime.get_body(('html',)).get_content()
check(counts() == before | {'drafts': before['drafts'] + 1, 'sends': before['sends'] + 1, 'smtp': before['smtp'] + 1, 'log': before['log'] + 1}, 'Exactly one draft, one attempt, one message and one entry of the history')
check(sent['to'] == ['einkauf@flow-kaelte.test'] and mime['To'] == 'einkauf@flow-kaelte.test' and mime['Cc'] is None and mime['Bcc'] is None and 'vertrieb-flow@firma.test' in mime['From']
      and mime['Subject'] == 'AW: Antwort und erledigen' and not any('evil' in str(value) for _, value in mime.items()) and 'Gefälscht' not in sent['raw'].decode('utf-8', errors='replace'),
      'Recipient, sender and subject of the server only: ' + str((sent['to'], mime['To'], mime['Subject'])))
check(re.search(r'&lt;script&gt;alert\(1\)&lt;/script&gt; &amp; &lt;b&gt;fett&lt;/b&gt;<br\s*/?>\s*Bcc: boss@evil\.test</p>\s*<p>Viele Grüße</p>', content) and '<script' not in content and '<b>fett' not in content
      and 'Ihr Vertrieb' in content and 'bitte um Rückmeldung zu Antwort und erledigen' in content and not [part for part in mime.iter_attachments()], 'The text escaped in front of signature and quote, header-like text only in the body, no files')
check(state(ids['done'])['workstate'] == 'done' and php(f"echo json_encode($db->fetchOne(\"SELECT action FROM mailfollowlog WHERE mailmessageid = {ids['done']} ORDER BY id DESC LIMIT 1\"));") == 'done', 'Marked done, in its history')
# The same request again (a second click, a lost answer): the attempt is reported, nothing is sent or changed again.
before = counts()
again = writer.post('/mail/index/reply', list(dict(shown['fields'], text=text, after='done').items()))
check(again[0] == 200 and json.loads(again[1])['state'] == 'sent' and json.loads(again[1])['view'] == result['view'] and counts() == before,
      f'Repeated: the same attempt, nothing sent or changed again: {again[0]} {again[1][:400]} {counts()} {before}')

# Senden und warten bis: the counterpart from the contact's role (customer), the follow-up day, one change of the matter.
before = counts()
status, result, shown = reply(writer, ids['wait'], 'wait')
matter = state(ids['wait'])
check(status == 200 and result['state'] == 'wait' and result['message'].startswith('Gesendet an einkauf@flow-kaelte.test. Wiedervorlage am ') and matter['need'] == 'waiting' and matter['waitingon'] == 'customer'
      and matter['followup'] == shown['day'][0] and matter['revision'] == '1' and matter['workstate'] in (None, 'open') and counts()['log'] == before['log'] + 2 and counts()['smtp'] == before['smtp'] + 1, f'Sent and waiting for the customer: {result} {matter}')

# A Reply-To new to the conversation is named, with what goes along; with whom we wait is not certain: chosen, never guessed.
body = expand(writer, ids['ask'])
shown = form(body)
check('<p class="dw-alert dw-alert--warning dw-mail-reply__newcomer" role="status">Antwort geht an <strong>andere-frage@unbekannt.test</strong>, bisher nicht in dieser Unterhaltung, mit Zitat der Nachricht.</p>' in shown['html']
      and shown['waitingon'] and re.search(r'<option value="">Wir warten auf</option>\s*<option value="customer">Kunde</option><option value="supplier">Lieferant</option><option value="internal">Intern</option>', shown['html']),
      'New recipient named; the counterpart offered without a choice: ' + str(re.findall(r'<p class="[^"]*dw-mail-reply__newcomer[^>]*>.*?</p>|<select.*?</select>', shown['html'], re.S)))
before = counts()
status, result, _ = reply(writer, ids['ask'], 'wait')
check(status == 200 and not result['ok'] and result['field'] == 'waitingon' and result['message'] == 'Nicht gesendet. Bitte wählen, auf wen wir warten.' and counts() == before, f'Without a counterpart nothing is sent or stored: {result}')
status, result, _ = reply(writer, ids['ask'], 'wait', waitingon='supplier', day=(datetime.date.fromisoformat(shown['day'][1]) - datetime.timedelta(days=1)).isoformat())
check(not result['ok'] and result['field'] == 'day' and counts() == before, f'A day before today: nothing sent: {result}')
status, result, _ = reply(writer, ids['ask'], 'wait', waitingon='nobody')
check(not result['ok'] and result['field'] == 'waitingon' and counts() == before, 'An unknown counterpart: nothing sent')
status, result, _ = reply(writer, ids['ask'], 'wait', waitingon='supplier')
check(result['state'] == 'wait' and state(ids['ask'])['waitingon'] == 'supplier' and received()[-1]['to'] == ['andere-frage@unbekannt.test'], f'Sent to the Reply-To, waiting for the supplier: {result}')

# Nur senden: the message's state stays as it was.
status, result, _ = reply(writer, ids['plain'], 'none')
check(result['state'] == 'sent' and result['message'] == 'Gesendet an einkauf@flow-kaelte.test.' and state(ids['plain']) == {'workstate': None, 'workrevision': '0', 'need': None, 'waitingon': None, 'followup': None, 'revision': None},
      f'Sent only, nothing else changed: {result} {state(ids["plain"])}')

# Not accepted by every recipient: sent, the message stays open, nothing is sent again.
control({'op': 'configure', 'behaviour': {'reject': ['abgelehnt@flow-kaelte.test']}})
before = counts()
status, result, _ = reply(writer, ids['partial'], 'done')
control({'op': 'configure', 'behaviour': {}})
check(result['ok'] and result['state'] == 'open' and 'Die Nachricht bleibt offen: Der Versand ist nicht für alle Empfänger bestätigt.' in result['message'] and result['view'] and state(ids['partial'])['workstate'] is None
      and counts()['sends'] == before['sends'] + 1 and counts()['log'] == before['log'], f'Partly refused: not done: {result}')

# Refusals before sending: nothing is sent, nothing stored.
shown = form(expand(writer, ids['refuse']))
base = dict(shown['fields'], text='Antwort', after='done')
post = lambda **values: writer.post('/mail/index/reply', list(dict(base, **values).items()))
before = counts()
for values, why in [({'bound': '0' * 64}, 'a binding that does not fit'), ({'text': ' \x01\r\n '}, 'an empty text'), ({'text': 'a' * (2097152 - 10)}, 'a text too long with the quotation'), ({'workrevision': '7'}, 'an outdated processing state'), ({'after': 'wait', 'day': shown['day'][0], 'followrevision': '3'}, 'an outdated matter')]:
    status, body, _ = post(**values)
    data = json.loads(body)
    check(status == 200 and not data['ok'] and data['editor'] and counts() == before, f'Not sent with {why}: {data}')
check(json.loads(post(bound='0' * 64)[1])['message'] == 'Nicht gesendet: Die Nachricht oder ihre Unterhaltung hat sich geändert. Bitte im Editor prüfen.', 'Changed: to the editor')
php(f"$db->update('mailboxuser', ['canwork' => 0], ['mailboxid = ?' => {BOX}, 'userid = ?' => 2701]); echo 'null';")
check(form(expand(writer, ids['refuse']))['after'] == ['none'], 'Without the edit permission only "Nur senden" is offered')
data = json.loads(post()[1])
check(not data['ok'] and data['message'] == 'Nicht gesendet. Ihnen fehlt die Berechtigung, den Stand zu ändern.' and counts() == before, f'No right to mark done: nothing sent: {data}')
data = json.loads(post(after='wait', day=shown['day'][0])[1])
check(not data['ok'] and data['message'] == 'Nicht gesendet. Ihnen fehlt die Berechtigung, den Stand zu ändern.' and counts() == before, f'No right to wait: nothing sent: {data}')
php(f"$db->update('mailboxuser', ['canwork' => 1], ['mailboxid = ?' => {BOX}, 'userid = ?' => 2701]); echo 'null';")
for status, why in [(post(after='later')[0], 'an unknown follow-up'), (post(token='x')[0], 'an invalid token'), (post(seen='x')[0], 'an invalid seen'), (post(id='99999999')[0], 'an unknown message')]:
    check(status == 404 and counts() == before, f'Not found with {why}: {status}')
check(writer.post('/mail/index/reply', [(n, v) for n, v in base.items() if n != '_csrf'], token=False)[0] == 403 and counts() == before, 'Without the CSRF token (header or field) refused')
status, _, headers = writer.get(f'/mail/index/reply?id={ids["refuse"]}')
check(status == 405 and headers['Allow'] == 'POST', 'Only POST')
for actor, tenant, why in [(2703, 1, 'no membership'), (2704, 3, 'another tenant')]:
    check(Session(actor, tenant).post('/mail/index/reply', list(base.items()))[0] in (403, 404) and counts() == before, 'Refused for ' + why)
status, _, headers = writer.post('/mail/index/reply', list(dict(base, bound='0' * 64).items()), xhr=False)
location = urllib.parse.urlsplit(headers.get('Location') or '')
check(status == 302 and location.path in ('/mail', '/mail/index', '/mail/index/index') and urllib.parse.parse_qs(location.query) == {'mailbox': [str(BOX)], 'notice': ['reply_changed']} and counts() == before,
      'Without scripts back to the same list, which names the outcome: ' + str(headers.get('Location')))
# A message that arrived in the conversation since the row was unfolded: to the editor, nothing sent.
shown = form(expand(writer, ids['thread']))
php(f"""$db->insert('mailmessage', ['clientid' => 1, 'mailboxid' => {BOX}, 'sourcekey' => hash('sha256', 'replyflow-late'), 'source' => 'import', 'folder' => 'INBOX', 'subject' => 'Re: Antwort mit neuer Nachricht', 'fromaddress' => 'einkauf@flow-kaelte.test',
	'recipients' => '[]', 'messageid' => 'spaet@flow-kaelte.test', 'inreplyto' => $db->fetchOne('SELECT messageid FROM mailmessage WHERE id = {ids['thread']}'), 'bodytext' => 'Noch etwas', 'searchtext' => 'x', 'receivedutc' => gmdate('Y-m-d H:i:s'),
	'parsestatus' => 'complete', 'rawpath' => 'files/mail/replyflow/late', 'rawsize' => 1, 'rawsha256' => str_repeat('d', 64), 'created' => gmdate('Y-m-d H:i:s')]); echo 'null';""")
before = counts()
data = json.loads(writer.post('/mail/index/reply', list(dict(shown['fields'], text='Antwort', after='none').items()))[1])
check(data['state'] == 'changed' and counts() == before, f'A newer message of the conversation: nothing sent: {data}')
# An open draft of the author is continued in the editor; the list never overwrites it.
draft = php(f"mailActor(2701, 1); $c = new Mail_Service_Compose(); echo json_encode($c->save(0, 0, ['kind' => 'reply', 'sourceid' => {ids['refuse']}] + $c->prefill('reply', {ids['refuse']}))['id']);")
part = expand(writer, ids['refuse'])
check(form(part) is None and f'/mail/compose/edit/id/{draft}"' in part and 'Ihr Antwortentwurf vom ' in part, 'The open draft is offered instead of the form')
before = counts()
check(json.loads(post()[1])['state'] == 'changed' and counts() == before, 'A form from before the draft: nothing sent, the draft unchanged')
english = expand(Session(2701, locale='en_US'), ids['thread'])
check('Send and mark done' in english and 'Send and wait until' in english and '>Send only<' in english and 'Open in editor' in english, 'English')

# Headless Chromium: the counterpart missing at the field (no request), then waiting; marking done leaves the list.
script = r'''
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');
 const check=(ok,message)=>{if(!ok)throw new Error(message)};let step='start';
 const win=()=>frame.contentWindow,doc=()=>frame.contentDocument;
 const load=(action,name)=>new Promise((resolve,reject)=>{step=name;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step)),15000);frame.onload=()=>{clearTimeout(timer);win().jQuery(()=>resolve());};action();});
 const until=async(test,what)=>{for(let i=0;i<600;i++){if(test())return;await new Promise(r=>setTimeout(r,25));}throw new Error('Timeout: '+what);};
 const overflow=()=>doc().documentElement.scrollWidth>frame.clientWidth+1;
 const row=id=>doc().querySelector('tr[data-mail-row="'+id+'"]'),open=id=>doc().getElementById('mail-expand-'+id);
 const unfold=async id=>{row(id).querySelector('[data-mail-expand]').click();await until(()=>open(id)&&open(id).querySelector('form[data-mail-reply]'),'reply form of '+id);return open(id).querySelector('form[data-mail-reply]');};
 const posts=()=>win().performance.getEntriesByType('resource').filter(e=>e.name.endsWith('/mail/index/reply')).length;
 const errors=[];
 try {
  await load(()=>frame.src='/mail/index?actor=2701&tenant=1&locale=LOCALE&mailbox=BOX','list');
  win().addEventListener('error',e=>errors.push(e.message));
  let form=await unfold(ASK);
  const text=form.querySelector('textarea[name=text]'),buttons=[...form.querySelectorAll('button[name=after]')];
  check(buttons.map(b=>b.value).join()==='done,wait,none'&&form.querySelector('.dw-mail-reply__newcomer')&&form.querySelector('select[name=waitingon]').value==='','Three actions, the warning, no counterpart chosen');
  if(frame.clientWidth<768)check(buttons.every(b=>b.getBoundingClientRect().height>=44&&b.getBoundingClientRect().width>=form.getBoundingClientRect().width-40),'Stacked, 44 px at 390 px');
  check(!overflow(),'No horizontal scrolling');
  text.focus();text.value='Danke für Ihre Nachricht.\n'.repeat(20);text.dispatchEvent(new Event('input',{bubbles:true}));
  const height=text.getBoundingClientRect().height;check(height>100&&height<parseFloat(getComputedStyle(text).lineHeight)*12+40,'The text field grows up to about 12 lines: '+height);
  const sent=posts();
  buttons[1].click();
  await until(()=>!form.querySelector('[data-mail-reply-error]').hidden,'counterpart required');
  check(posts()===sent&&doc().activeElement===form.querySelector('select[name=waitingon]')&&form.querySelector('[data-mail-reply-error]').textContent==='WAITINGON','Asked at the field, nothing sent');
  form.querySelector('select[name=waitingon]').value='customer';
  buttons[1].click();
  check(buttons.every(b=>b.disabled),'Locked while sending');
  await until(()=>!open(ASK),'sent and closed');
  const toast=doc().querySelector('.dw-mail-toast');
  check(toast&&toast.textContent.includes('SENTTO')&&toast.querySelector('a').getAttribute('href').startsWith('/mail/compose/view/id/')&&!row(ASK).hidden&&doc().activeElement===row(ASK).querySelector('[data-mail-expand]'),'Outcome with the way to the attempt, the row stays, focus on its toggle');
  form=await unfold(DONE);
  form.querySelector('textarea[name=text]').value='Erledigt, danke.';
  form.querySelector('button[value=done]').click();
  await until(()=>!open(DONE)&&row(DONE).hidden,'done and left');
  check(doc().activeElement.closest('tr[data-mail-row]:not([hidden])')&&[...doc().querySelectorAll('.dw-mail-toast')].some(t=>t.querySelector('a[href^="/mail/compose/view/id/"]')&&!t.closest('[hidden]')),'Focus on the next row, the outcome stays visible');
  check(errors.length===0&&!overflow(),'No script error: '+errors.join());
  result.textContent='PASS: asked for the counterpart at the field, sent and waiting, locked while sending, outcome with its link, done leaves the list';
 } catch (error) { result.textContent='FAIL after '+step+': '+error.message; }
})();
'''
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
for locale, waiting, sent_to in [('de_DE', 'Bitte wählen, auf wen wir warten.', 'Gesendet an andere-browser'), ('en_US', 'Please choose whom we are waiting for.', 'Sent to andere-browser')]:
    for width in [1280, 390]:
        page = script
        for name, value in [('LOCALE', locale), ('BOX', BOX), ('ASK', ids[f'ask{locale}{width}']), ('DONE', ids[f'done{locale}{width}']), ('WAITINGON', waiting), ('SENTTO', sent_to)]:
            page = page.replace(name, str(value))
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:1600px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>' % (width, page))
        browser = subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server', '--virtual-time-budget=90000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-reply-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=240)
        match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
        check(match and match.group(1).startswith('PASS:'), f'Browser {locale} {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
        print(f'{locale} {width}px: {match.group(1)}')
        check(state(ids[f'done{locale}{width}'])['workstate'] == 'done' and state(ids[f'ask{locale}{width}'])['waitingon'] == 'customer', 'Browser outcomes stored')
        # The unfolded row with a written reply, as the user sees it.
        target = ids['thread'] if locale == 'de_DE' else ids['plain']
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{width:100%%;height:%dpx;border:0}</style><iframe id="f" src="/mail/index?actor=2701&tenant=1&locale=%s&mailbox=%d"></iframe>'
                                         '<script>document.getElementById("f").onload=function(){var d=this.contentDocument,w=this.contentWindow;var b=d.querySelector(\'tr[data-mail-row="%d"] [data-mail-expand]\');b.click();'
                                         'var t=setInterval(function(){var a=d.querySelector(\'#mail-expand-%d textarea\');if(a){clearInterval(t);a.value="Guten Tag,\\nvielen Dank, das Angebot folgt morgen.";a.dispatchEvent(new Event("input",{bubbles:true}));a.scrollIntoView();}},50);};</script>'
                                         % (1800 if width < 500 else 1100, locale, BOX, target, target))
        subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server', '--hide-scrollbars', '--virtual-time-budget=10000', f'--window-size={width},{1100 if width > 500 else 1800}',
                        '--screenshot='+str(shots/f'reply-{locale}-{width}.png'), '--user-data-dir='+str(work/f'chromium-reply-shot-{locale}-{width}'), address+'/browser.html'], capture_output=True, timeout=90)
        check((shots/f'reply-{locale}-{width}.png').stat().st_size > 5000, 'Screenshot reply')
# The refusal of VM-176 as the reader sees it: one alert, the reason below the cause, within the width, the way back, no editor.
for locale in ['de_DE', 'en_US']:
    for width in [1280, 390]:
        path = f'/mail/compose/edit?kind=reply&source={ids["done"]}&actor=2702&tenant=1&locale={locale}'
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:900px;border:0}</style><pre id="result">PENDING</pre><iframe id="f" style="width:%dpx" src="%s"></iframe>'
                                         '<script>document.getElementById("f").onload=function(){var d=this.contentDocument,a=d.querySelector(".dw-alert--danger"),r=a?a.getBoundingClientRect():null,b=d.querySelector(".dw-alert--danger + p a"),p=a?[...a.querySelectorAll("p")].map(e=>e.getBoundingClientRect()):[];'
                                         'document.getElementById("result").textContent=JSON.stringify({alerts:d.querySelectorAll(".dw-alert--danger").length,reasons:p.length,stacked:p.length===2&&p[1].top>=p[0].bottom&&p[1].left===p[0].left,left:r?r.left:-1,right:r?r.right:1e9,'
                                         'width:d.documentElement.clientWidth,scroll:d.documentElement.scrollWidth,back:b?b.textContent.trim():null,editor:!!d.querySelector("[data-mail-compose]")});};</script>' % (width, path))
        browser = subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server', '--virtual-time-budget=20000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-denied-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=120)
        match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
        shown = json.loads(html.unescape(match.group(1))) if match and match.group(1).startswith('{') else None
        check(shown and shown['alerts'] == 1 and shown['reasons'] == 2 and shown['stacked'] and shown['left'] >= 0 and shown['right'] <= shown['width'] and shown['scroll'] <= shown['width'] and shown['back'] and not shown['editor'],
              f'Refusal {locale} {width}: ' + str(shown or browser.stderr[-2000:]))
        subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server', '--hide-scrollbars', '--virtual-time-budget=10000', f'--window-size={width},900',
                        '--screenshot='+str(shots/f'compose-denied-{locale}-{width}.png'), '--user-data-dir='+str(work/f'chromium-denied-shot-{locale}-{width}'), address+path], capture_output=True, timeout=90)
        check((shots/f'compose-denied-{locale}-{width}.png').stat().st_size > 5000, 'Screenshot refusal')
# VM-207 as the reader sees it: the cause and the reasons of the saved draft one below the other within the width.
for locale in ['de_DE', 'en_US']:
    for width in [1280, 390]:
        path = f'/mail/compose/edit/id/{DRAFT}?actor=2702&tenant=1&locale={locale}'
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:900px;border:0}</style><pre id="result">PENDING</pre><iframe id="f" style="width:%dpx" src="%s"></iframe>'
                                         '<script>document.getElementById("f").onload=function(){var d=this.contentDocument,a=d.querySelector(".dw-alert--danger"),r=a?a.getBoundingClientRect():null,p=a?[...a.querySelectorAll("p")].map(e=>e.getBoundingClientRect()):[];'
                                         'document.getElementById("result").textContent=JSON.stringify({alerts:d.querySelectorAll(".dw-alert--danger").length,reasons:p.length,stacked:p.length>=2&&p.every((e,i)=>i===0||(e.top>=p[i-1].bottom&&e.left===p[0].left)),'
                                         'inside:p.every(e=>r&&e.right<=r.right),left:r?r.left:-1,right:r?r.right:1e9,width:d.documentElement.clientWidth,scroll:d.documentElement.scrollWidth});};</script>' % (width, path))
        browser = subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server', '--virtual-time-budget=20000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-nosender-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=120)
        match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
        shown = json.loads(html.unescape(match.group(1))) if match and match.group(1).startswith('{') else None
        check(shown and shown['alerts'] == 1 and shown['reasons'] >= 2 and shown['stacked'] and shown['inside'] and shown['left'] >= 0 and shown['right'] <= shown['width'] and shown['scroll'] <= shown['width'],
              f'Draft without sender {locale} {width}: ' + str(shown or browser.stderr[-2000:]))
        subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server', '--hide-scrollbars', '--virtual-time-budget=10000', f'--window-size={width},900',
                        '--screenshot='+str(shots/f'compose-nosender-{locale}-{width}.png'), '--user-data-dir='+str(work/f'chromium-nosender-shot-{locale}-{width}'), address+path], capture_output=True, timeout=90)
        check((shots/f'compose-nosender-{locale}-{width}.png').stat().st_size > 5000, 'Screenshot draft without sender')
export = os.environ.get('DEWAWI_MAIL_SCREENSHOTS')
if export:
    shutil.copytree(shots, export, dirs_exist_ok=True)
print(f'PASS: {checks} reply in the list HTTP, sending, follow-up, refusals and browser checks')
