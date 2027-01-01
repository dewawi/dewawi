"""Assignments of mailbox messages to contacts and ERP objects over loopback HTTP with the real ACL and CSRF plugins (E2):
the acceptance story (shared inbox, recognised contact person, quote from the subject, both assigned together, the quote's
history with the message and its sending history, the way back), rights of readers, colleagues without mailbox access,
administrators and personal mailboxes, rejected requests (A11), contact creation, tasks without a customer, and headless
Chromium in German and English at 1280 and 390 pixels with screenshots."""
from pathlib import Path
import html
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
    result = subprocess.run(['php'], input='<?php require ' + json.dumps(str(root/'tests/mail/bootstrap.php')) + '; $db = Mail_Model_Database::adapter(); ' + code,
                            capture_output=True, text=True, env=dict(os.environ, DEWAWI_MAIL_TEST=str(work)), timeout=60)
    if result.returncode:
        raise RuntimeError(result.stdout + result.stderr)
    return json.loads(result.stdout or 'null')


# 1501 handles the shared "Info Flow" mailbox and owns a personal one; 1502 reads "Info Flow" only; 1503 sees quotes and
# contacts without any mailbox; actor 4 is an administrator without membership. Contact 55001 with contact person Max,
# quote 55123 with a sent copy, a task without a customer and 30 older messages already assigned to the quote.
seed = php(r'''
$now = gmdate('Y-m-d H:i:s');
foreach ([1 => 0, 2 => 1, 3 => 0] as $client => $parent) $db->query('INSERT IGNORE INTO client (id, parentid, company, activated) VALUES (?, ?, ?, 1)', [$client, $parent, 'Tenant ' . $client]);
$db->query('INSERT IGNORE INTO increment (clientid, contactid, creditnoteid, deliveryorderid, invoiceid, purchaseorderid, quoteid, quoterequestid, reminderid, salesorderid) VALUES (1, 48000, 0, 0, 0, 0, 0, 0, 0, 0)');
$db->query('INSERT IGNORE INTO email_suppression_state (id, version) VALUES (1, 1)');
$row = static function (string $table, array $values) use ($db): int {
	foreach ($db->fetchAll("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'", [$table]) as $column) {
		$values += [$column['COLUMN_NAME'] => match (true) { str_contains($column['DATA_TYPE'], 'int') || in_array($column['DATA_TYPE'], ['decimal', 'float', 'double'], true) => 0,
			in_array($column['DATA_TYPE'], ['date', 'datetime', 'timestamp'], true) => '2026-01-01 00:00:00', default => '' }];
	}
	$db->insert($table, $values);
	return (int)$db->lastInsertId();
};
$full = ['contacts' => ['contact' => ['view', 'add', 'edit']], 'sales' => ['quote' => ['view', 'edit']]];
// Regular rights without an extra inquiry entry; 1504 handles "Info Flow" with an isolated inquiry entry but no contact right.
foreach ([1501 => $full, 1502 => $full, 1503 => ['contacts' => ['contact' => ['view']], 'sales' => ['quote' => ['view']]], 1504 => ['contacts' => ['inquiry' => ['view', 'edit']], 'sales' => ['quote' => ['view']]]] as $id => $rights) {
	$row('user', ['id' => $id, 'name' => 'Flow ' . $id, 'password' => 'fixture', 'clientid' => 1, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
	$row('permission', ['userid' => $id, 'clientid' => 1, 'deleted' => 0] + array_map('json_encode', $rights));
}
$row('contact', ['id' => 5501, 'contactid' => 55001, 'catid' => 0, 'name1' => 'Kälte & Söhne GmbH', 'clientid' => 1, 'deleted' => 0]);
$row('contactperson', ['id' => 5511, 'parentid' => 5501, 'module' => 'contacts', 'controller' => 'contact', 'firstname' => 'Max', 'lastname' => 'Mustermann', 'clientid' => 1, 'deleted' => 0]);
$row('email', ['module' => 'contacts', 'controller' => 'contactperson', 'parentid' => 5511, 'email' => 'max@kaelte.test', 'password' => 'fixture', 'clientid' => 1, 'deleted' => 0]);
$row('quote', ['id' => 6801, 'quoteid' => 55123, 'contactid' => 55001, 'title' => 'Kühlzelle', 'billingname1' => 'Kälte & Söhne GmbH', 'quotedate' => '2026-12-01', 'clientid' => 1, 'state' => 105, 'deleted' => 0]);
$row('task', ['id' => 6802, 'contactid' => 0, 'title' => 'Rückruf Kühlraum', 'taskdate' => '2026-12-08', 'clientid' => 1, 'deleted' => 0]);
// A shop inquiry without a customer and its notification to the customer, which stays in the inquiry's own list.
$row('shopinquirydata', ['id' => 6803, 'formid' => 1, 'shopid' => 1, 'token' => 'links-flow', 'data' => '{}', 'status' => 'new', 'contactid' => 0, 'quoteid' => 0, 'clientid' => 1, 'created' => '2026-12-09 10:00:00', 'deleted' => 0]);
$row('emailmessage', ['id' => 8802, 'contactid' => 0, 'documentid' => 6803, 'module' => 'shops', 'controller' => 'inquiry', 'sender' => 'shop@firma.test', 'recipient' => 'kunde@shop.test', 'subject' => 'Ihre Shop-Anfrage',
	'body' => 'Danke', 'clientid' => 1, 'messagesent' => '2026-12-09 10:01:00', 'response' => 'sent', 'deleted' => 0]);
$row('emailmessage', ['id' => 8801, 'contactid' => 55001, 'documentid' => 6801, 'module' => 'sales', 'controller' => 'quote', 'sender' => 'info-flow@firma.test', 'recipient' => 'max@kaelte.test', 'subject' => 'Ihr Angebot 55123',
	'body' => 'Anbei', 'clientid' => 1, 'messagesent' => '2026-12-01 09:00:00', 'messagesentby' => 1501, 'response' => 'sent', 'deliverystatus' => 'accepted', 'deleted' => 0]);
$box = static function (array $values) use ($db, $now): int { $db->insert('mailbox', $values + ['clientid' => 1, 'created' => $now]); return (int)$db->lastInsertId(); };
$info = $box(['name' => 'Info Flow', 'address' => 'info-flow@firma.test', 'type' => 'shared']);
$own = $box(['name' => 'Privat Flow', 'address' => 'privat-flow@firma.test', 'type' => 'personal', 'owneruserid' => 1501]);
foreach ([[$info, 1501, 1], [$own, 1501, 0], [$info, 1502, 0], [$info, 1504, 1]] as [$mailbox, $user, $canWork]) $db->insert('mailboxuser', ['clientid' => 1, 'mailboxid' => $mailbox, 'userid' => $user, 'canwork' => $canWork, 'created' => $now]);
$n = 0;
$add = static function (int $mailbox, string $subject, array $values = []) use ($db, $now, &$n): int {
	$n++;
	$db->insert('mailmessage', $values + ['clientid' => 1, 'mailboxid' => $mailbox, 'sourcekey' => hash('sha256', 'linkflow' . $n), 'source' => 'import', 'folder' => 'INBOX', 'subject' => $subject, 'fromname' => 'Max Mustermann',
		'fromaddress' => 'max@kaelte.test', 'recipients' => json_encode([['name' => '', 'address' => 'info-flow@firma.test']]), 'bodytext' => 'Guten Tag, ' . $subject, 'searchtext' => $subject . ' Guten Tag',
		'receivedutc' => gmdate('Y-m-d H:i:s', strtotime('2026-12-14 08:00:00 UTC') + $n * 60), 'seenatimport' => 0, 'parsestatus' => 'complete', 'rawpath' => 'files/mail/linkflow/' . $n, 'rawsize' => 1, 'rawsha256' => str_repeat('f', 64), 'created' => $now]);
	return (int)$db->lastInsertId();
};
$older = [];
for ($i = 0; $i < 30; $i++) {
	$older[] = $id = $add($info, 'Frühere Abstimmung ' . $i, ['receivedutc' => gmdate('Y-m-d H:i:s', strtotime('2026-11-01 08:00:00 UTC') + $i * 3600)]);
	$db->insert('mailmessagelink', ['clientid' => 1, 'mailmessageid' => $id, 'targettype' => 'quote', 'targetclientid' => 1, 'targetid' => 6801, 'created' => $now, 'createdby' => 1501]);
}
$reply = $add($info, 'Re: Rückfrage zu Angebot 55123', ['messageid' => 'reply@flow.test', 'inreplyto' => 'request@flow.test', 'threadreferences' => 'request@flow.test']);
$request = $add($info, 'Rückfrage zu Angebot 55123 – Kälte 😀 <b>fett</b> ' . str_repeat('sehr lange Betreffzeile ', 8), ['messageid' => 'request@flow.test', 'attachmentcount' => 1]);
$unknown = $add($info, 'Anfrage Kühlraum', ['fromname' => 'Nora Neu', 'fromaddress' => 'nora@neu-flow.test']);
$call = $add($info, 'Bitte um Rückruf', ['fromname' => '', 'fromaddress' => 'anonym@extern-flow.test']);
$personal = $add($own, 'Privat: Angebot 55123');
// Sent from the shared mailbox to two unknown recipients: a new contact person must get the address chosen for it.
$two = $add($info, 'Unser Angebot an zwei Empfänger', ['fromname' => 'Info Flow', 'fromaddress' => 'info-flow@firma.test',
	'recipients' => json_encode([['name' => '', 'address' => 'erste@zwei-flow.test'], ['name' => 'Zora Zweite', 'address' => 'zweite@zwei-flow.test']])]);
// Untouched for the screenshots: an unknown sender and a request with quote and contact person suggested together.
$stranger = $add($info, 'Frage zur Wartung', ['fromname' => 'Lea Lange', 'fromaddress' => 'lea@neu-flow.test']);
$pending = $add($info, 'AW: Angebot Nr. 55123 – Termin');
$browser = [];
foreach (['de_DE', 'en_US'] as $locale) foreach ([1280, 390] as $width) $browser[$locale . $width] = $add($info, 'Rückfrage zu Angebot 55123 (' . $locale . ' ' . $width . ')');
echo json_encode(compact('info', 'own', 'older', 'reply', 'request', 'unknown', 'call', 'personal', 'two', 'stranger', 'pending', 'browser'));
''')
INFO, REQUEST, REPLY, UNKNOWN, CALL, PERSONAL, TWO = seed['info'], seed['request'], seed['reply'], seed['unknown'], seed['call'], seed['personal'], seed['two']


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


class Session:
    def __init__(self, actor, tenant=1, locale='de_DE'):
        self.opener = urllib.request.build_opener(NoRedirect, urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        status, body, _ = self.get(f'/mail/index?actor={actor}&tenant={tenant}&locale={locale}')
        self.token = re.search(r'name="dewawi-csrf-token" content="([^"]+)"', body).group(1)

    def open(self, path, data=None, headers=None):
        request = urllib.request.Request(address + path, data=data, headers=dict({'Content-Type': 'application/x-www-form-urlencoded'} if data is not None else {}, **(headers or {})), method='POST' if data is not None else 'GET')
        try:
            response = self.opener.open(request, timeout=60)
        except urllib.error.HTTPError as error:
            response = error
        return response.status, response.read().decode(), response.headers

    def get(self, path):
        return self.open(path)

    def post(self, path, fields, token=True, headers=None):
        fields = list(fields.items()) if isinstance(fields, dict) else list(fields)
        return self.open(path, urllib.parse.urlencode(fields + ([('_csrf', self.token)] if token else [])).encode(), headers)


def state():
    """Everything a request may change: links, log, contacts, persons, addresses, read and work state."""
    return php(r'''echo json_encode([$db->fetchAll('SELECT mailmessageid, targettype, targetid FROM mailmessagelink ORDER BY id'), $db->fetchOne('SELECT COUNT(*) FROM mailmessagelinklog'),
        $db->fetchOne('SELECT COUNT(*) FROM contact'), $db->fetchOne('SELECT COUNT(*) FROM contactperson'), $db->fetchOne('SELECT COUNT(*) FROM email'), $db->fetchAll('SELECT * FROM mailmessageuser ORDER BY mailmessageid, userid'),
        $db->fetchAll('SELECT id, workstate, workuserid, workrevision FROM mailmessage ORDER BY id')]);''')


def form(body, button):
    """Fields of the form whose submit button reads exactly `button`."""
    for match in re.finditer(r'<form[^>]*action="([^"]+)"[^>]*>(.*?)</form>', body, re.S):
        if re.search(r'<button[^>]*type="submit"[^>]*>' + re.escape(html.escape(button, quote=False)) + '</button>', match.group(2)):
            return html.unescape(match.group(1)), [(html.unescape(n), html.unescape(v)) for n, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', match.group(2)) if n != '_csrf']
    raise AssertionError('No form with the button ' + button)


def form_with(body, field):
    """Action and fields of the form that carries the hidden field `field` (name, value)."""
    for match in re.finditer(r'<form[^>]*action="([^"]+)"[^>]*>(.*?)</form>', body, re.S):
        fields = [(html.unescape(n), html.unescape(v)) for n, v in re.findall(r'<input type="hidden" name="([^"]+)" value="([^"]*)"', match.group(2)) if n != '_csrf']
        if field in fields:
            return html.unescape(match.group(1)), fields
    raise AssertionError('No form with ' + str(field))


def history(session, fields):
    return session.post('/contacts/email/index/contactid/' + str(fields.pop('contactid', 0)), fields, token=False, headers={'X-Requested-With': 'XMLHttpRequest'})


anna, reader, sales, isolated = Session(1501), Session(1502), Session(1503), Session(1504)
before = state()

# Section 1: open the request from all inboxes with a search; contact person and quote are recognised.
status, body, _ = anna.get('/mail/index?all=1&q=' + urllib.parse.quote('Rückfrage') + '&actor=1501')
check(status == 200 and f'/mail/index/message/id/{REQUEST}?' in body, 'Request listed in all inboxes')
status, page, _ = anna.get(f'/mail/index/message/id/{REQUEST}?all=1&q=' + urllib.parse.quote('Rückfrage'))
check(status == 200 and 'Angebot 55123' in page and 'Max Mustermann' in page and 'Kälte &amp; Söhne GmbH' in page, 'Quote and contact person recognised')
check('😀 &lt;b&gt;fett&lt;/b&gt;' in page and '<b>fett</b>' not in page, 'Subject with emoji and HTML shown as text')
check(state() == before, 'Opening the message changes nothing, not even the read state')
action, fields = form(page, 'Angebot 55123 und Max Mustermann zuordnen')
check(action == '/mail/index/link' and ('add[]', 'quote:6801') in fields and ('add[]', 'contactperson:5511') in fields and ('all', '1') in fields and ('q', 'Rückfrage') in fields, 'One click assigns quote and contact person, keeping the list context')

# A11: rejected without login, token, POST, valid types, IDs; nothing changes.
guest = Session(1501)
status, _, headers = guest.post(action + '?guest=1', fields)
check(status == 302 and headers['Location'] == '/users/user/login', 'No login, no change')
check(anna.post(action, fields, token=False)[0] == 403 and anna.post(action, fields + [('_csrf', 'wrong')], token=False)[0] == 403, 'Missing or wrong CSRF token rejected')
check(anna.get(action + '?' + urllib.parse.urlencode(fields))[0] in (403, 405), 'GET on the write action rejected')
for broken in [[('add[]', 'user:1')], [('add[]', 'quote:abc')], [('add[]', 'quote:0')], [('add[]', 'quote:999999')], [('add[]', 'Quote:6801')], [('add[]', 'quote:6801 OR 1=1')], [('add[][x]', 'quote:6801')]]:
    status, _, _ = anna.post(action, [(n, v) for n, v in fields if n != 'add[]'] + broken)
    check(status == 404, f'Invalid target rejected: {broken} {status}')
check(anna.post(action, [(n, v) for n, v in fields if n != 'id'] + [('id', str(PERSONAL + 1000))])[0] == 404, 'Unknown message rejected')
status, _, headers = anna.post(action, [(n, v) for n, v in fields if n not in ('state',)] + [('state', 'x' * 16), ('origin', 'javascript:alert(1)'), ('return', 'https://evil.test/')])
check(status == 302 and 'notice=link_conflict' in headers['Location'] and 'evil' not in headers['Location'] and 'javascript' not in headers['Location'], 'Outdated version reported, foreign return targets ignored')
status, _, headers = reader.post(action, fields)
check(status == 302 and headers['Location'].startswith(f'/mail/index/message/id/{REQUEST}?') and 'notice=link_denied' in headers['Location'], 'A reader cannot assign and returns to the message with the reason')
check(state() == before, 'No rejected request changed anything')

# Assign both; the way back keeps all inboxes and the search.
status, _, headers = anna.post(action, fields)
check(status == 302 and headers['Location'].startswith(f'/mail/index/message/id/{REQUEST}?') and 'all=1' in headers['Location'] and 'notice=link_added' in headers['Location'], 'Assigned, back to the message with its context')
status, page, _ = anna.get(headers['Location'])
check('Zugeordnet.' in page and page.count('>Korrigieren</a>') == 2, 'Both assignments shown with their actions')
check(f'href="/mail?all=1&amp;q=R%C3%BCckfrage#mail-row-{REQUEST}">Zurück zur Liste' in page, 'Way back to the same list and search, to the row of the message')
check(anna.post(action, fields)[2]['Location'].endswith('notice=link_unchanged'), 'Repeating the same click on the old page links nothing twice')
check(php(f'echo $db->fetchOne("SELECT COUNT(*) FROM mailmessagelink WHERE mailmessageid = {REQUEST}");') == 2, 'Each target linked once')
status, page, _ = anna.get(f'/mail/index/message/id/{REPLY}')
check('<details class="dw-mail-thread" id="mail-thread">' in page and 'Unterhaltung (2 Nachrichten)' in page, 'Reply received before the original shows the conversation')
action2, fields2 = form(page, 'Zuordnen')
check(('add[]', 'quote:6801') in fields2 or ('add[]', 'contactperson:5511') in fields2, 'Earlier assignments of the conversation offered')

# Visibility: a reader sees the same assignments read-only; an administrator without membership nothing.
status, page, _ = reader.get(f'/mail/index/message/id/{REQUEST}')
check(status == 200 and 'Angebot 55123' in page and 'Nur lesbar' in page and '/mail/index/link' not in page, 'Reader sees the assignment without changing it')
admin = Session(4)
check(admin.get(f'/mail/index/message/id/{REQUEST}')[0] == 404, 'An administrator without membership sees nothing')
check(Session(1501, 2).get(f'/mail/index/message/id/{REQUEST}')[0] in (403, 404), 'Another tenant context grants nothing')

# The quote's history: assigned messages together with the sending history, newest first, paged.
quote = {'contactid': 55001, 'documentid': 6801, 'module': 'sales', 'controller': 'quote', '_csrf': anna.token}
status, body, _ = history(anna, dict(quote))
order = re.findall(r'message/id/([0-9]+)\?origin=quote%3A6801|(Ihr Angebot 55123)', body)
check(status == 200 and [int(m) if m else 'sent' for m, sent in order][:3] == [REQUEST, 'sent', seed['older'][-1]], 'Newest first across both sources: request, sent quote, older messages')
check('Seite 1 von 2' in body and 'data-history-page="2"' in body, 'Paged: 32 entries, 25 per page')
status, body, _ = history(anna, dict(quote, page='2'))
check('Ihr Angebot 55123' not in body and 'Frühere Abstimmung 0<' in body and body.count('dw-row--mailbox') == 7 and 'data-history-page="1"' in body, 'Second page with the 7 oldest messages')
status, body, _ = history(anna, dict(quote, historyq='Kälte'))
check(body.count('dw-row--mailbox') == 1 and f'/mail/index/message/id/{REQUEST}?' in body and 'Ihr Angebot' not in body, 'Search over the merged history')
status, body, _ = history(sales, dict(quote, _csrf=sales.token))
check(status == 200 and 'dw-row--mailbox' not in body and 'Ihr Angebot 55123' in body, 'Without mailbox access only the sending history')
status, body, _ = history(reader, dict(quote, _csrf=reader.token))
check(f'/mail/index/message/id/{REQUEST}?' in body and 'data-history-link' not in body, 'Reader sees the message at the quote')
php(f"$db->insert('mailmessagelink', ['clientid' => 1, 'mailmessageid' => {PERSONAL}, 'targettype' => 'quote', 'targetclientid' => 1, 'targetid' => 6801, 'created' => gmdate('Y-m-d H:i:s'), 'createdby' => 1501]); echo 'null';")
check(f'/mail/index/message/id/{PERSONAL}?' in history(anna, dict(quote))[1] and f'/mail/index/message/id/{PERSONAL}?' not in history(reader, dict(quote, _csrf=reader.token))[1], 'A personal message only for its owner')
check(history(anna, dict(quote, _csrf='wrong'))[0] == 403 and history(anna, {'contactid': 55001, 'documentid': 6801, 'module': 'sales', 'controller': 'invoice', '_csrf': anna.token})[1].count('dw-row--mailbox') == 0, 'History rejects a wrong token, a wrong object type shows nothing')
status, body, _ = history(anna, {'contactid': 5501, '_csrf': anna.token})
check(f'/mail/index/message/id/{REQUEST}?origin=contact%3A5501' in body and 'über' in body and 'Angebot 55123' in body, 'The contact shows the message with the quote in between')

# Open from the quote and back.
status, page, _ = anna.get(f'/mail/index/message/id/{REQUEST}?origin=quote:6801')
check('href="/sales/quote/view/id/6801">Zurück zu Angebot 55123</a>' in page, 'Way back to the quote')
status, page, _ = anna.get(f'/mail/index/message/id/{REQUEST}?origin=quote:999')
check('Zurück zu Angebot' not in page and 'Zurück zur Liste' in page, 'An invalid origin falls back to the list')

# Correct one assignment, remove one; the other stays. The search text is posted, never part of the URL.
status, page, _ = anna.get(f'/mail/index/message/id/{REQUEST}?replace=contactperson:5511&kind=contact&find=55001')
check(status == 200 and 'Stattdessen zuordnen' not in page and 'Ersetzt die Zuordnung zu Ansprechpartner' in page, 'A search text in the URL is ignored')
check(re.search(rf'<form class="dw-mail-links__find" method="post" action="/mail/index/message/id/{REQUEST}\?mailbox={INFO}#mail-link-search">', page) and 'name="find"' in page, 'The search form posts to the message with its list context')
check(anna.post(f'/mail/index/message/id/{REQUEST}?replace=contactperson:5511&kind=contact', {'replace': 'contactperson:5511', 'kind': 'contact', 'find': '55001'}, token=False)[0] == 403, 'The search needs the CSRF token')
status, page, _ = anna.post(f'/mail/index/message/id/{REQUEST}?replace=contactperson:5511&kind=contact', {'replace': 'contactperson:5511', 'kind': 'contact', 'find': '55001'})
action3, fields3 = form(page, 'Stattdessen zuordnen')
check(('add[]', 'contact:5501') in fields3 and ('remove[]', 'contactperson:5511') in fields3, 'Correction offers the contact instead of the contact person')
check('notice=link_corrected' in anna.post(action3, fields3)[2]['Location'], 'Corrected')
status, page, _ = anna.get(f'/mail/index/message/id/{REQUEST}')
action4, fields4 = form(page, 'Entfernen')
check('notice=link_removed' in anna.post(action4, fields4)[2]['Location'] and php(f'echo $db->fetchOne("SELECT COUNT(*) FROM mailmessagelink WHERE mailmessageid = {REQUEST}");') == 1, 'One assignment removed, one kept')

# Unknown sender: create a contact and link it; cancelling leaves nothing; repeating does not create twice.
status, page, _ = anna.get(f'/mail/index/message/id/{UNKNOWN}')
check('nora@neu-flow.test' in page and 'Kontakt anlegen' in page and 'value="Nora Neu"' in page, 'Unknown sender offered for creation with the display name')
counts = php("echo json_encode([$db->fetchOne('SELECT COUNT(*) FROM contact'), $db->fetchOne('SELECT COUNT(*) FROM email')]);")
action5, fields5 = form(page, 'Anlegen und zuordnen')
check(anna.post(action5, fields5 + [('name1', ''), ('roles[]', 'customer')])[2]['Location'].endswith('notice=link_invalid') and anna.post(action5, fields5 + [('name1', 'X'), ('roles[]', 'admin')])[0] == 404, 'Missing name or unknown role refused')
check(php("echo json_encode([$db->fetchOne('SELECT COUNT(*) FROM contact'), $db->fetchOne('SELECT COUNT(*) FROM email')]);") == counts, 'Nothing created before a valid request')
check('notice=contact_created' in anna.post(action5, fields5 + [('name1', 'Nora Neu GmbH'), ('roles[]', 'customer')])[2]['Location'], 'Contact created')
check(anna.post(action5, fields5 + [('name1', 'Nora Neu GmbH'), ('roles[]', 'customer')])[2]['Location'].endswith(('notice=link_conflict', 'notice=link_known')), 'Double submit creates nothing more')
check(php("echo $db->fetchOne(\"SELECT COUNT(*) FROM email WHERE email = 'nora@neu-flow.test' AND deleted = 0\");") == 1, 'One contact for the address')
check(Session(1503).post(action5, fields5 + [('name1', 'X'), ('roles[]', 'customer')])[0] in (403, 404) and php("echo $db->fetchOne(\"SELECT COUNT(*) FROM contact WHERE name1 = 'X'\");") == 0, 'Without mailbox access no creation')

# A task without a customer: assign from the task's history, then it shows there.
task = {'contactid': 0, 'documentid': 6802, 'module': 'tasks', 'controller': 'task', '_csrf': anna.token}
status, body, _ = history(anna, dict(task, assignq='Rückruf'))
match = re.search(r'data-history-link="([0-9]+)" data-history-state="([0-9a-f]+)" data-history-target="task:6802"', body)
check(match and int(match.group(1)) == CALL, 'Task offers the matching message')
status, body, _ = anna.post('/mail/index/link', {'id': match.group(1), 'state': match.group(2), 'add[]': 'task:6802'}, headers={'X-Requested-With': 'XMLHttpRequest'})
check(status == 200 and json.loads(body)['ok'] and json.loads(body)['message'] == 'Zugeordnet.', 'Assigned from the task through the same write path')
check(f'/mail/index/message/id/{CALL}?origin=task%3A6802' in history(anna, dict(task))[1], 'Task history shows it')
status, body, _ = reader.post('/mail/index/link', {'id': str(REQUEST), 'state': '0' * 16, 'add[]': 'task:6802'}, headers={'X-Requested-With': 'XMLHttpRequest'})
check(status == 403 and not json.loads(body)['ok'], 'A reader is refused with a short message')

# A shop inquiry without a customer: the same message is assigned to it as well; its history lists the mailbox message
# but not the inquiry's notification, which stays in the inquiry's notification list. Without the inquiry right: nothing.
inquiry = {'contactid': 0, 'documentid': 6803, 'module': 'contacts', 'controller': 'inquiry', '_csrf': anna.token}
status, body, _ = history(anna, dict(inquiry, assignq='Rückruf'))
match = re.search(r'data-history-link="([0-9]+)" data-history-state="([0-9a-f]+)" data-history-target="inquiry:6803"', body)
check(status == 200 and match and int(match.group(1)) == CALL, 'Inquiry offers the matching message')
status, body, _ = anna.post('/mail/index/link', {'id': match.group(1), 'state': match.group(2), 'add[]': 'inquiry:6803'}, headers={'X-Requested-With': 'XMLHttpRequest'})
check(status == 200 and json.loads(body)['ok'], 'Assigned from the inquiry')
body = history(anna, dict(inquiry))[1]
check(f'/mail/index/message/id/{CALL}?origin=inquiry%3A6803' in body and 'Ihre Shop-Anfrage' not in body, 'Inquiry history shows the mailbox message, not the notification')
body = history(reader, dict(inquiry, _csrf=reader.token))[1]
check(f'/mail/index/message/id/{CALL}?origin=inquiry%3A6803' in body and 'data-history-link' not in body, 'A reader with the regular contact right sees it without assigning')
check(f'/mail/index/message/id/{CALL}' not in history(isolated, dict(inquiry, _csrf=isolated.token))[1] and f'/mail/index/message/id/{CALL}' not in history(sales, dict(inquiry, _csrf=sales.token))[1]
      and f'/mail/index/message/id/{CALL}' not in history(Session(1501, 3), dict(inquiry, _csrf=Session(1501, 3).token))[1], 'Neither an isolated inquiry entry, nor no mailbox, nor another tenant')
# The other direction: from the message, found by its number and shown with the way to the inquiry (read view for readers).
before_inquiry = state()
status, page, _ = anna.post(f'/mail/index/message/id/{UNKNOWN}', {'kind': 'inquiry', 'find': '6803'})
action7, fields7 = form_with(page, ('add[]', 'inquiry:6803'))
check('Shop-Anfrage 6803' in page, 'The message finds the shop inquiry without a customer')
check('notice=link_added' in anna.post(action7, fields7)[2]['Location'], 'Assigned from the message')
check('href="/contacts/inquiry/edit/id/6803">Shop-Anfrage 6803</a>' in anna.get(f'/mail/index/message/id/{UNKNOWN}')[1] and 'Shop-Anfrage 6803</a>' in reader.get(f'/mail/index/message/id/{UNKNOWN}')[1], 'Shown at the message with the way to the inquiry')
page = isolated.get(f'/mail/index/message/id/{UNKNOWN}')[1]
check('Shop-Anfrage 6803' not in page and isolated.post('/mail/index/link', {'id': str(UNKNOWN), 'state': re.search(r'name="state" value="([0-9a-f]{16})"', page).group(1), 'add[]': 'task:6802'}, headers={'X-Requested-With': 'XMLHttpRequest'})[0] == 200
      and isolated.post('/mail/index/link', {'id': str(UNKNOWN), 'state': re.search(r'name="state" value="([0-9a-f]{16})"', isolated.get(f'/mail/index/message/id/{UNKNOWN}')[1]).group(1), 'add[]': 'inquiry:6803'}, headers={'X-Requested-With': 'XMLHttpRequest'})[0] == 404
      and 'Shop-Anfrage 6803' not in isolated.post(f'/mail/index/message/id/{UNKNOWN}', {'kind': 'inquiry', 'find': '6803'})[1], 'An isolated inquiry entry neither finds nor assigns it')
check(len(state()[0]) == len(before_inquiry[0]) + 2, 'Only the inquiry and the permitted task were assigned')

# A new contact person for one of two recipients: the address is named by its place in the message, never in a URL.
counts = php("echo json_encode([$db->fetchOne('SELECT COUNT(*) FROM contactperson'), $db->fetchOne('SELECT COUNT(*) FROM email')]);")
status, page, _ = anna.get(f'/mail/index/message/id/{TWO}?all=1')
attributes = lambda body: re.findall(r'(?:href|action)="([^"]*)"', body)
leaks = lambda values: [v for v in values if re.search(r'zwei-flow|erste|zweite|%40|@', urllib.parse.unquote(v), re.I) or re.search(r'%40', v)]
check('erste@zwei-flow.test' in page and 'zweite@zwei-flow.test' in page and not leaks(attributes(page)), 'Both recipients offered, no address in any link: ' + str(leaks(attributes(page))))
persons = re.findall(r'<a class="dw-mail-links__person" href="([^"]+)"', page)
check([html.unescape(p) for p in persons] == [f'/mail/index/message/id/{TWO}?all=1&person=1&kind=contact#mail-link-search', f'/mail/index/message/id/{TWO}?all=1&person=2&kind=contact#mail-link-search'], 'Each address by its position: ' + str(persons))
status, page, _ = anna.get(html.unescape(persons[1]).split('#')[0])
check('<p class="dw-mail-muted">zweite@zwei-flow.test · <a href' in page and 'name="person" value="2"' in page and not leaks(attributes(page)), 'The second address chosen, carried by its position')
for wrong in ['0', '3', 'zweite@zwei-flow.test', '1e0']:
    check('name="person"' not in anna.get(f'/mail/index/message/id/{TWO}?person={urllib.parse.quote(wrong)}&kind=contact')[1], 'Unknown position ignored: ' + wrong)
status, page, _ = anna.post(f'/mail/index/message/id/{TWO}?all=1', {'person': '2', 'kind': 'contact', 'find': 'max@kaelte.test'})
action8, fields8 = form(page, 'Ansprechpartner anlegen und zuordnen')
check(('address', 'zweite@zwei-flow.test') in fields8 and ('parent', '5501') in fields8 and not leaks(attributes(page)), 'Contact found by an email address; the form keeps the chosen address in its body')
# Cancelled: back to the message, nothing created, the address no longer chosen.
cancel = re.search(r'zweite@zwei-flow.test · <a href="([^"]+)"', page).group(1)
status, page, _ = anna.get(html.unescape(cancel))
check(status == 200 and 'name="person"' not in page and php("echo json_encode([$db->fetchOne('SELECT COUNT(*) FROM contactperson'), $db->fetchOne('SELECT COUNT(*) FROM email')]);") == counts, 'Cancelling leaves nothing behind')
# Then created after a new search by name: the second address, once, in one transaction with its assignment.
status, page, _ = anna.post(f'/mail/index/message/id/{TWO}?all=1', {'person': '2', 'kind': 'contact', 'find': 'Kälte'})
action8, fields8 = form(page, 'Ansprechpartner anlegen und zuordnen')
status, _, headers = anna.post(action8, fields8 + [('firstname', 'Zora'), ('lastname', 'Zweite')])
check(status == 302 and 'notice=person_created' in headers['Location'] and not leaks([headers['Location']]) and 'all=1' in headers['Location'], 'Created, back without the address in the redirect')
check(php("echo json_encode($db->fetchAll(\"SELECT e.email, p.parentid, p.lastname FROM email e JOIN contactperson p ON p.id = e.parentid WHERE e.controller = 'contactperson' AND e.email LIKE '%zwei-flow.test' AND e.deleted = 0\"));")
      == [{'email': 'zweite@zwei-flow.test', 'parentid': '5501', 'lastname': 'Zweite'}], 'Only the chosen address became a contact person of the found contact')
check(anna.post(action8, fields8 + [('firstname', 'Zora'), ('lastname', 'Zweite')])[2]['Location'].endswith(('notice=link_conflict', 'notice=link_known')), 'A repeated submit creates nothing more')
check(not [line for line in (work/'http.log').read_text().splitlines() if leaks([line.split(': ', 1)[-1]]) and ('GET' in line or 'POST' in line)], 'No address in any request line of the access log')

# Headless Chromium: assign from the message, open the quote's history, search and page there, assign from the quote.
script = r'''
(async()=>{const result=document.getElementById('result');const frame=document.getElementById('workflow');const T=TEXT;
 const check=(ok,message)=>{if(!ok)throw new Error(message)};
 let step='start';const load=(action,name)=>new Promise((resolve,reject)=>{step=name||step;const timer=setTimeout(()=>reject(new Error('Page load timeout at '+step)),15000);frame.onload=()=>{clearTimeout(timer);setTimeout(resolve,300)};action()});
 const wait=async(test,name)=>{step=name;for(let i=0;i<100;i++){if(test())return;await new Promise(r=>setTimeout(r,100))}throw new Error('Timeout at '+name+': '+(doc().querySelector('#emailmessages')||{}).innerHTML+' '+doc().body.textContent.replace(/\s+/g,' ').slice(0,300))};
 const doc=()=>frame.contentDocument;const overflow=()=>doc().documentElement.scrollWidth>frame.clientWidth+1;
 try {
  await load(()=>frame.src='/mail/index/message/id/MESSAGE?actor=1501&tenant=1&locale=LOCALE&all=1','message');
  const both=[...doc().querySelectorAll('.dw-mail-links button')].find(b=>b.textContent===T.both);
  check(both&&both.classList.contains('dw-btn--primary')&&!overflow(),'Combined assignment offered first');
  both.focus();check(doc().activeElement===both,'Reachable by keyboard');
  await load(()=>both.click(),'assign');
  check(doc().body.textContent.includes(T.assigned)&&doc().querySelectorAll('.dw-mail-links > .dw-mail-links__list li').length===2&&!overflow(),'Both assigned');
  await load(()=>frame.src='/host/sales/quote/6801/contact/55001','quote');
  await wait(()=>doc().querySelector('#emailmessages .dw-history-filter'),'history');
  const rows=()=>[...doc().querySelectorAll('#emailmessages tr.dw-row--mailbox')];
  check(rows().length>0&&rows()[0].textContent.includes('LABEL')&&!overflow(),'Newest message first at the quote');
  const search=doc().querySelector('#emailmessages [data-history-filter] input[name=historyq]');search.value='LABEL';
  doc().querySelector('#emailmessages [data-history-filter] button').click();
  await wait(()=>rows().length===1,'search');
  check(doc().querySelector('#emailmessages [data-history-filter] input[name=historyq]').value==='LABEL','Search kept');
  search.value='';doc().querySelector('#emailmessages [data-history-filter] input[name=historyq]').value='';doc().querySelector('#emailmessages [data-history-filter] button').click();
  await wait(()=>doc().querySelector('#emailmessages [data-history-page]'),'pages');
  doc().querySelector('#emailmessages [data-history-page]').click();
  await wait(()=>doc().querySelector('#emailmessages').textContent.includes(T.page2),'page 2');
  const assign=doc().querySelector('#emailmessages details.dw-history-assign');assign.open=true;
  assign.querySelector('input[name=assignq]').value='Kühlraum';assign.querySelector('button').click();
  await wait(()=>doc().querySelector('#emailmessages [data-history-link]'),'candidates');
  doc().querySelector('#emailmessages [data-history-link]').click();
  await wait(()=>[...doc().querySelectorAll('#emailmessages tr.dw-row--mailbox')].some(r=>r.textContent.includes('Kühlraum')),'assigned from the quote');
  check(!overflow(),'No horizontal overflow');
  const link=[...doc().querySelectorAll('#emailmessages tr.dw-row--mailbox a.dw-email-subject__value')].find(a=>a.textContent.includes('LABEL'));
  await load(()=>link.click(),'open from the quote');
  const back=[...doc().querySelectorAll('a')].find(a=>a.textContent===T.back);
  check(back&&/^\/sales\/quote\/view\/id\/6801\?back=[0-9a-f]{16}$/.test(back.getAttribute('href')),'Back to the quote with the token of its history page');
  result.textContent='PASS: assigned in one click, history searched and paged, assigned from the quote, opened with the way back';
 } catch (error) { result.textContent='FAIL after '+step+': '+error.message; }
})();
'''
texts = {'de_DE': {'both': 'Angebot 55123 und Max Mustermann zuordnen', 'assigned': 'Zugeordnet.', 'page2': 'Seite 2 von', 'back': 'Zurück zu Angebot 55123'},
         'en_US': {'both': 'Assign Quote 55123 and Max Mustermann', 'assigned': 'Assigned.', 'page2': 'Page 2 of', 'back': 'Back to Quote 55123'}}
shots = work/'screenshots'
shots.mkdir(exist_ok=True)
chromium = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-proxy-server']
for locale, text in texts.items():
    for width in [1280, 390]:
        message = seed['browser'][locale + str(width)]
        label = f'({locale} {width})'
        # The previous run's assignment from the quote is undone, so the candidate is offered again.
        php(f"$db->delete('mailmessagelink', ['mailmessageid = ?' => {UNKNOWN}, 'targettype = ?' => 'quote']); echo 'null';")
        (work/'browser.html').write_text('<!doctype html><meta charset="utf-8"><style>body{margin:0}iframe{height:900px;border:0}</style><pre id="result">PENDING</pre><iframe id="workflow" style="width:%dpx"></iframe><script>%s</script>'
                                         % (width, script.replace('LOCALE', locale).replace('MESSAGE', str(message)).replace('LABEL', label).replace('TEXT', json.dumps(text))))
        browser = subprocess.run(chromium + ['--virtual-time-budget=90000', '--dump-dom', '--user-data-dir='+str(work/f'chromium-links-{locale}-{width}'), address+'/browser.html'], capture_output=True, text=True, timeout=180)
        match = re.search(r'<pre id="result">(.*?)</pre>', browser.stdout, re.S)
        check(match and match.group(1).startswith('PASS:'), f'Browser {locale} {width}: ' + (match.group(1) if match else browser.stderr[-2000:]))
        print(f'{locale} {width}px: {match.group(1)}')
        query = f'actor=1501&tenant=1&locale={locale}'
        for name, path in [('links-suggest', f'/mail/index/message/id/{seed["stranger"]}?{query}'), ('links-both', f'/mail/index/message/id/{seed["pending"]}?{query}'), ('links-assigned', f'/mail/index/message/id/{message}?{query}&origin=quote:6801'),
                           ('links-reader', f'/mail/index/message/id/{REQUEST}?actor=1502&tenant=1&locale={locale}'), ('links-search', f'/mail/index/message/id/{REPLY}?{query}&kind=quote'),
                           ('links-history', f'/host/sales/quote/6801/contact/55001?{query}'), ('links-contact', f'/host/contacts/contact/5501?{query}')]:
            target = shots/f'{name}-{locale[:2]}-{width}.png'
            subprocess.run(chromium + ['--hide-scrollbars', '--virtual-time-budget=8000', f'--window-size={width},{1000 if width > 500 and name != "links-search" else 1800}', '--screenshot='+str(target),
                                       '--user-data-dir='+str(work/f'chromium-links-shot-{width}'), address+path], capture_output=True, timeout=60)
            check(target.stat().st_size > 5000, 'Screenshot ' + target.name)
export = os.environ.get('DEWAWI_MAIL_SCREENSHOTS')
if export:
    shutil.copytree(shots, export, dirs_exist_ok=True)
print(f'PASS: {checks} assignment HTTP, CSRF, rights, history and browser checks')
