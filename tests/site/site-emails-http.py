"""The e-mails of a website in the administration, through the real front controller.

Run with: python3 -B tests/site/site-emails-http.py (temporary MariaDB, loopback PHP server, synthetic data only).
Without own texts the website sends the default texts and the go-live check does not block. The "E-Mails" tab shows each
notification with its state; the editor saves an own text for all websites of the tenant, refuses invalid ones, keeps the
default when it is saved unchanged, previews with sample data in a sandbox and returns to the default with undo. Only
administrators of the tenant, with token, reach rows of module 'shops' of the own tenant."""
import html
import re
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'shops'))
from site_fixture import PASSWORD, Client, Site  # noqa: E402

checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


def rows(where='1'):
    return site.rows("SELECT id, clientid, controller, deleted, subject FROM emailtemplate WHERE module = 'shops' AND %s ORDER BY id" % where)


def form(client, path):
    status, body = client.get(path)
    return status, body, html.unescape(re.search(r'<input[^>]* name="subject"[^>]* value="([^"]*)"', body).group(1)), html.unescape(re.search(r'<textarea[^>]* name="body"[^>]*>(.*?)</textarea>', body, re.S).group(1))


def post(client, path, values):
    return client.request(path, {'_csrf': client.token, **values})


def headers(client, path, data=None):
    body = urllib.parse.urlencode(data).encode() if data is not None else None
    try:
        with client.opener.open(urllib.request.Request(site.erp + path, data=body), timeout=30) as response:
            return response.status, dict(response.headers), response.read().decode('utf-8', 'replace')
    except urllib.error.HTTPError as error:
        return error.code, dict(error.headers), error.read().decode('utf-8', 'replace')


site = Site()
try:
    hashed = site.sql("SELECT password FROM user WHERE id = 1").strip()
    try:
        site.sql(f"""
INSERT INTO client (id, company, activated, deleted) VALUES (2, 'Foreign tenant', 1, 0);
INSERT INTO shop (id, title, url, language, timezone, theme, analytics, contactenabled, catalogenabled, checkoutenabled, inquiryenabled, emailsender, clientid, activated, indexable) VALUES
  (1, 'Fixture site', 'http://localhost:{site.port}', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 0, 0, 'shop@example.invalid', 1, 1, 1),
  (3, 'English site', 'https://en.example.invalid', 'en_US', 'Europe/Berlin', 'default', '', 1, 1, 0, 0, 'shop@example.invalid', 1, 0, 0),
  (2, 'Foreign site', 'https://foreign.invalid', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 0, 0, 'f@example.invalid', 2, 1, 0);
INSERT INTO emailtemplate (id, userid, clientid, module, controller, subject, body, deleted) VALUES
  (90, 0, 2, 'shops', 'contact', 'Foreign', '<p>Foreign text</p>', 0),
  (91, 0, 1, 'sales', 'quote', 'Quote', '<p>Quote text</p>', 0),
  (92, 0, 1, 'shops', 'checkout', 'Old deleted', '<p>Old</p>', 1);
INSERT INTO user (id, username, password, name, admin, systemoperator, clientid, activated, deleted) VALUES
  (2, 'editor', '{hashed}', 'Editor', 0, 0, 1, 1, 0);
""")
    except subprocess.CalledProcessError as error:
        raise AssertionError('Fixture failed: %s' % error.stderr) from None
    admin = Client(site)
    foreign = rows('clientid = 2'), site.rows("SELECT * FROM emailtemplate WHERE module <> 'shops' OR deleted = 1 ORDER BY id")

    # A website without own texts: the tab lists the notifications with default texts; go-live does not ask for templates.
    status, body = admin.get('/admin/shop/edit/id/1')
    tab = re.search(r'<div id="tabemails".*?</table>', body, re.S)
    check(status == 200 and tab, 'E-mails tab missing: %d' % status)
    tab = tab.group(0)
    check('alle Websites dieses Mandanten (2)' in tab and 'English site (EN)' in tab, 'Tab does not say that own texts apply to all websites and other languages')
    check(tab.count('dw-badge--default">Standardtext<') == 3 and 'Nein – kein Bestellvorgang' in tab and 'Nein – keine Anfragen' in tab and re.search(r'Kontaktformular</a></td>\s*<td>Ja', tab), 'Tab states or use per website wrong: %s' % tab[-2500:])
    # Each notification name leads to the edit page of its text; the table has no action column.
    check(all(f'<a class="dw-site-emails__link" href="/admin/shopemail/edit/shopid/1/notification/{name}">' in tab for name in ['checkout', 'contact', 'inquiry'])
          and 'dw-row-actions' not in tab and 'dw-col-actions' not in tab, 'Notification names do not lead to their texts: %s' % tab[-2500:])
    check('/admin/shopemail/edit/shopid/1/notification/contact' in tab, 'Tab has no edit link')
    blocked = body.split('id="tabgolive"')[1].split('shop-readiness-details')[0]
    check('E-Mail-Vorlagen' not in blocked, 'Missing templates still block the go-live check: %s' % blocked[-1500:])

    # The editor shows the default in the website language; saving it unchanged keeps the default.
    edit = '/admin/shopemail/edit/shopid/1/notification/contact'
    status, body, subject, text = form(admin, edit)
    check(status == 200 and subject == 'Ihre Nachricht an uns' and 'vielen Dank für Ihre Nachricht' in text and 't#t' not in text and 'Standardtext in der Sprache dieser Website' in body, 'Editor does not show the translated default: %r %r' % (subject, text[:300]))
    check('#HELLO_NAME#' in body and 'Anrede mit Namen' in body and 'sandbox' in body and 'name="operation" value="reset"' not in body, 'Placeholders, preview or reset state wrong')
    status, body = post(admin, edit, {'operation': 'save', 'subject': subject, 'body': text})
    check(status == 200 and 'entspricht dem Standardtext' in body and rows('clientid = 1 AND deleted = 0') == [], 'Unchanged default created an own text: %s' % rows())

    # Invalid input is refused at the field and nothing is stored.
    for values, message in (({'subject': '', 'body': '<p>Text</p>'}, 'Der Betreff fehlt.'), ({'subject': 'A<b>b</b>', 'body': '<p>Text</p>'}, 'keine HTML-Tags'),
                            ({'subject': 'Hallo', 'body': '<p> </p>'}, 'Der Text ist leer.'), ({'subject': 'Hallo', 'body': '<p>#ORDER_NUMBER# #NOPE#</p>'}, '#ORDER_NUMBER#, #NOPE#')):
        admin.get(edit)
        status, body = post(admin, edit, {'operation': 'save', **values})
        check(status == 422 and message in body and 'aria-invalid="true"' in body and rows('clientid = 1 AND deleted = 0') == [], 'Invalid text not refused: %s %d %s' % (values, status, re.sub(r'\s+', ' ', re.sub(r'<script.*?</script>', '', body, flags=re.S))[-2500:]))

    # An own text is stored for the tenant, sanitized, and the tab shows it.
    admin.get(edit)
    status, body = post(admin, edit, {'operation': 'save', 'subject': 'Danke, #MESSAGES_SUBJECT#', 'body': '<p onclick="x()">Eigener Text</p><script>alert(1)</script>#USER_DETAILS#'})
    own = rows("clientid = 1 AND controller = 'contact'")
    check(status == 200 and 'Der eigene Text wurde gespeichert' in body and len(own) == 1 and own[0][1:] == ['1', 'contact', '0', 'Danke, #MESSAGES_SUBJECT#'], 'Own text not stored: %s %d' % (own, status))
    stored = site.value('SELECT body FROM emailtemplate WHERE id = %s' % own[0][0])
    check('Eigener Text' in stored and 'onclick' not in stored and 'script' not in stored and '#USER_DETAILS#' in stored, 'Own text not sanitized: %s' % stored)
    status, body = admin.get('/admin/shop/edit/id/1')
    check(re.search(r'Kontaktformular</a></td>.*?Eigener Text</span>', body, re.S), 'Tab does not show the own text: %s' % re.search(r'<div id="tabemails".*?</table>', body, re.S).group(0)[-1500:])
    status, body, subject, text = form(admin, edit)
    check(subject == 'Danke, #MESSAGES_SUBJECT#' and 'Eigener Text' in text and 'name="operation" value="reset"' in body, 'Editor does not load the own text')

    # Preview: sample data only, in a sandbox, of the stored or the posted text; nothing is stored.
    status, head, page = headers(admin, '/admin/shopemail/preview/shopid/1/notification/contact')
    policy = head.get('Content-Security-Policy', '')
    check(status == 200 and policy.startswith('sandbox') and "default-src 'none'" in policy and "frame-ancestors 'self'" in policy, 'Preview without sandbox policy: %d %s' % (status, policy))
    check('Eigener Text' in page and 'Danke, Frage zur Lieferzeit' in page and 'Maria Muster' in page and '#USER_DETAILS#' not in page, 'Preview does not render the stored text with sample data: %s' % page[:1500])
    admin.get(edit)
    before = rows()
    status, head, page = headers(admin, '/admin/shopemail/preview/shopid/1/notification/contact', {'_csrf': admin.token, 'subject': 'Entwurf', 'body': '<p>Nur Vorschau #SHOP_TITLE# #ORDER_ITEMS#</p>'})
    check(status == 200 and 'Nur Vorschau Fixture site #ORDER_ITEMS#' in page and 'Entwurf' in page and rows() == before, 'Posted preview wrong or stored')
    status, _, _ = headers(admin, '/admin/shopemail/preview/shopid/1/notification/contact', {'subject': 'x', 'body': 'x'})
    check(status == 403, 'Preview POST without token answered %d' % status)
    status, _, page = headers(admin, '/admin/shopemail/preview/shopid/1/notification/checkout')
    check(status == 200 and 'Ihre Bestellung' in page and 'Beispielartikel' in page and 'Rechnungsadresse' in page and 'Old' not in page, 'Checkout preview does not use the default with sample items (or a deleted row): %s' % page[:1500])

    # An invalid stored text (written outside the editor) is shown as invalid and blocks the go-live check; it is not replaced.
    site.sql("INSERT INTO emailtemplate (id, userid, clientid, module, controller, subject, body, deleted) VALUES (95, 0, 1, 'shops', 'inquiry', ' ', '<p>Anfrage</p>', 0)")
    site.sql("UPDATE shop SET inquiryenabled = 1 WHERE id = 1")
    status, body = admin.get('/admin/shop/edit/id/1')
    check(re.search(r'Anfragebestätigung</a></td>\s*<td>Ja</td>\s*<td><span class="dw-badge dw-badge--warning dw-badge--wrap">Ungültig: Betreff fehlt', body), 'Invalid stored text not shown in the tab: %s' % re.search(r'<div id="tabemails".*?</table>', body, re.S).group(0)[-1500:])
    blocked = body.split('id="tabgolive"')[1].split('shop-readiness-details')[0]
    check('E-Mail-Vorlagen' in blocked and 'Anfragebestätigung' in blocked and 'href="#tabemails"' in blocked, 'Invalid stored text does not block the go-live check with a link to the tab: %s' % blocked[-2000:])
    status, body = admin.get('/admin/shopemail/edit/shopid/1/notification/inquiry')
    check(status == 200 and 'Die E-Mail wird nicht gesendet' in body and 'Der Betreff fehlt.' in body, 'Editor does not explain the invalid stored text')

    # Back to the default with undo; the own row is only marked deleted.
    admin.get(edit)
    status, body = post(admin, edit, {'operation': 'reset'})
    check(status == 200 and 'Der Standardtext wird wieder verwendet.' in body and 'value="restore"' in body and rows("clientid = 1 AND controller = 'contact'")[0][3] == '1', 'Reset failed')
    _, body, subject, _ = form(admin, edit)
    check(subject == 'Ihre Nachricht an uns', 'Default not used after reset')
    status, body = post(admin, edit, {'operation': 'restore'})
    check(status == 200 and 'Der eigene Text wird wieder verwendet.' in body and rows("clientid = 1 AND controller = 'contact' AND deleted = 0")[0][4] == 'Danke, #MESSAGES_SUBJECT#', 'Undo did not restore the own text')
    status, body = post(admin, edit, {'operation': 'restore'})
    check('konnte nicht wiederhergestellt werden' in body and len(rows("clientid = 1 AND controller = 'contact'")) == 1, 'Second undo did something')

    # Refused: GET or unknown operations, requests without token, other notifications, foreign websites, users without administration.
    count = len(rows())
    status, _ = admin.get(edit + '?operation=reset')
    check(status == 200 and rows("clientid = 1 AND controller = 'contact'")[0][3] == '0', 'GET changed a text')
    status, _ = admin.request(edit, {'operation': 'reset'})
    check(status == 403 and rows("clientid = 1 AND controller = 'contact'")[0][3] == '0', 'Reset without token answered %d' % status)
    admin.get(edit)
    status, _ = post(admin, edit, {'operation': 'drop'})
    check(status == 400, 'Unknown operation answered %d' % status)
    for path in ['/admin/shopemail/edit/shopid/1/notification/offer', '/admin/shopemail/edit/shopid/1/notification/quote', '/admin/shopemail/edit/shopid/0/notification/contact',
                 '/admin/shopemail/edit/shopid/2/notification/contact', '/admin/shopemail/preview/shopid/2/notification/contact', '/admin/shopemail/delete/shopid/1/notification/contact']:
        status, body = admin.get(path)
        check(status in (403, 404, 405) and 'Foreign text' not in body, 'Refused page answered %d: %s' % (status, path))
    admin.get(edit)
    status, _ = post(admin, '/admin/shopemail/edit/shopid/2/notification/contact', {'operation': 'save', 'subject': 'Taken', 'body': '<p>Taken</p>'})
    check(status in (403, 404), 'Save for a foreign website answered %d' % status)
    editor = Client(site, 'editor', PASSWORD)
    status, body = editor.get(edit)
    check(status in (302, 403) and 'Eigener Text' not in body, 'Editor without administration opened the e-mails: %d' % status)
    editor.get('/index/index')
    status, _ = editor.request(edit, {'_csrf': editor.token, 'operation': 'reset'})
    check(status in (302, 403) and rows("clientid = 1 AND controller = 'contact'")[0][3] == '0', 'Editor without administration reset a text')
    check(len(rows()) == count and (rows('clientid = 2'), site.rows("SELECT * FROM emailtemplate WHERE module <> 'shops' OR deleted = 1 ORDER BY id")) == foreign,
          'Foreign tenant, other modules or deleted rows changed')

    # English website: the default and the editor in English.
    site.sql("DELETE FROM emailtemplate WHERE id = 95")
    _, body, subject, text = form(admin, '/admin/shopemail/edit/shopid/3/notification/inquiry')
    check(subject == 'Your inquiry' and 'thank you for your inquiry' in text, 'English website does not show the English default')

    check(not site.errors(), 'PHP errors: %s' % site.errors()[:2])
finally:
    site.close()
print('PASS: %d website e-mail administration checks' % checks)
