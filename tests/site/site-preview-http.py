"""Preview of drafts and unpublished pages on the website's own address, through the real administration and website.

Run with: python3 -B tests/site/site-preview-http.py (temporary MariaDB, loopback PHP server, synthetic data only).
The page editor issues a preview token in a POST with the CSRF token and hands it to the website in a POST body; the
website keeps it in a cookie of this one preview path, shows the draft through the normal templates, marks the preview,
never caches, indexes or counts it, and shows nothing without a valid token. Websites that are not active yet answer
their preview path only, and only where configs/site.ini names the administration."""
import http.client
import re
import subprocess
import sys
import urllib.parse
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'shops'))
from site_fixture import Client, Site, public  # noqa: E402

checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


def fixture(query):
    try:
        site.sql(query)
    except subprocess.CalledProcessError as error:
        raise AssertionError('Fixture failed: %s' % error.stderr) from None


def raw(method, path, host, data=None, cookie=None):
    """One request to the website without following redirects: status, headers (lower-case, all values) and body."""
    connection = http.client.HTTPConnection('127.0.0.1', site.port, timeout=30)
    headers = {'Host': host}
    if cookie:
        headers['Cookie'] = cookie
    body = None
    if data is not None:
        body = urllib.parse.urlencode(data)
        headers['Content-Type'] = 'application/x-www-form-urlencoded'
    connection.request(method, path, body=body, headers=headers)
    response = connection.getresponse()
    result = response.status, {}, response.read().decode('utf-8', 'replace')
    for name, value in response.getheaders():
        result[1].setdefault(name.lower(), []).append(value)
    connection.close()
    return result


def preview_form(page):
    """Opens the preview of a page as the editor's button does; returns the status and the form for the website."""
    status, body = admin.get('/admin/page/edit/id/%d' % page)
    button = re.search(r'<form method="post" target="_blank" action="/admin/page/preview/id/%d">\s*<input type="hidden" name="_csrf" value="([^"]+)"' % page, body)
    check(button is not None, 'Preview button missing for page %d' % page)
    status, body = admin.request('/admin/page/preview/id/%d' % page, {'_csrf': button.group(1)})
    form = re.search(r'<form id="dw-preview" method="post" action="([^"]+)" data-dewawi-csrf="none">\s*<input type="hidden" name="token" value="([^"]+)">', body)
    return status, body, (form.group(1), form.group(2)) if form else None


def open_preview(page, host):
    """The browser posts the token to the website and follows the redirect with the preview cookie."""
    status, body, form = preview_form(page)
    check(status == 200 and form is not None, 'Preview not issued for page %d: %s %s' % (page, status, body[:300]))
    action = urllib.parse.urlsplit(form[0])
    status, headers, body = raw('POST', action.path, host, {'token': form[1]})
    check(status == 303 and headers.get('location') == [action.path], 'Token not accepted for page %d: %s %s' % (page, status, headers))
    cookie = next((value for value in headers.get('set-cookie', []) if value.startswith('dewawi_preview=')), '')
    check( 'path=%s;' % action.path in cookie.lower() + ';' and 'httponly' in cookie.lower()
          and 'samesite=lax' in cookie.lower() and form[1] not in headers['location'][0], 'Preview cookie not limited: %s' % cookie)
    return form, cookie.split(';')[0]


def preview_cookie_set(headers):
    return any(value.startswith('dewawi_preview=') for value in headers.get('set-cookie', []))


def no_store(headers):
    return headers.get('cache-control') == ['private, no-store, max-age=0'] and headers.get('x-robots-tag') == ['noindex, nofollow, noarchive'] \
        and headers.get('referrer-policy') == ['no-referrer']


site = Site()
try:
    host = 'localhost:%d' % site.port
    new_host = 'new.test:%d' % site.port
    fixture(f"""
INSERT INTO client (id, company, activated, deleted) VALUES (2, 'Foreign tenant', 1, 0);
INSERT INTO shop (id, title, url, language, timezone, theme, analytics, contactenabled, catalogenabled, clientid, activated, indexable) VALUES
  (1, 'Fixture site', 'http://localhost:{site.port}', 'de_DE', 'Europe/Berlin', 'default', '<script>trackFixture()</script>', 1, 1, 1, 1, 1),
  (2, 'Foreign site', 'https://foreign.invalid', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 2, 1, 0),
  (3, 'Coming soon', 'http://new.test:{site.port}', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 1, 0, 1),
  (4, 'No address', '', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 1, 0, 1);
INSERT INTO page (id, shopid, parentid, type, title, content, metatitle, ordering, clientid, activated) VALUES
  (1, 1, 0, 'home', 'Start', '<p>Live start</p>', '', 1, 1, 1), (2, 1, 0, '', 'About us', '<p>Live content</p>', 'Live meta', 2, 1, 1),
  (3, 1, 0, '', 'Prepared', '<p>Prepared content</p>', '', 3, 1, 0), (7, 2, 0, '', 'Foreign page', '', '', 1, 2, 0),
  (8, 3, 0, '', 'Coming page', '<p>Coming content</p>', '', 1, 1, 0), (9, 4, 0, '', 'Nowhere', '', '', 1, 1, 0),
  (10, 1, 0, '', 'Older page', '<p>Older page content</p>', '', 4, 1, 1);
INSERT INTO slug (shopid, parentid, module, controller, entityid, slug, clientid, deleted) VALUES
  (1, 0, 'shops', 'page', 2, 'about-us', 1, 0), (1, 0, 'shops', 'page', 3, 'prepared', 1, 0), (3, 0, 'shops', 'page', 8, 'coming', 1, 0),
  (1, 0, 'shops', 'page', 10, 'site-preview', 1, 0);
INSERT INTO pageblock (id, parentid, pageid, type, data, ordering, clientid, activated) VALUES
  (51, 0, 2, 'hero', '{{"title":"Live hero"}}', 1, 1, 1), (52, 0, 2, 'cards', '{{"title":"Live cards"}}', 2, 1, 1),
  (53, 52, 2, 'card', '{{"title":"Live card A"}}', 1, 1, 1), (54, 52, 2, 'card', '{{"title":"Live card B"}}', 2, 1, 1),
  (61, 0, 3, 'text', '{{"title":"Prepared text"}}', 1, 1, 1), (11, 0, 1, 'hero', '{{"title":"Live start hero"}}', 1, 1, 1);
""")
    admin = Client(site)

    # The editor of a published page: preview button with website, state and what the preview shows; the draft is changed.
    status, body = admin.get('/admin/page/edit/id/2')
    check('Vorschau öffnen' in body and 'Website „Fixture site“ (aktiv).' in body and 'entspricht der veröffentlichten Fassung' in body
          and 'Öffentliche Seite ansehen' in body, 'Preview button or state missing in the editor')
    hero = int(site.value('SELECT id FROM pagedraftblock WHERE liveid = 51'))
    card_b = int(site.value('SELECT id FROM pagedraftblock WHERE liveid = 54'))
    check(admin.save('page', 2, {'title': 'About us (draft)', 'metatitle': 'Draft meta'})[1].get('ok') is True
          and admin.save('pagedraftblock', hero, {'title': 'Draft hero'})[1].get('ok') is True
          and admin.save('pagedraftblock', card_b, {'activated': '0'})[1].get('ok') is True, 'Draft not changed')
    status, body = admin.get('/admin/page/edit/id/2')
    check('den Entwurf mit den unveröffentlichten Änderungen' in body, 'Editor does not say that the preview shows the changes')

    # Issuing: POST with the CSRF token only; the answer hands the token on in a form body, never in an address.
    check(admin.request('/admin/page/preview/id/2')[0] == 405, 'Preview issued over GET')
    check(admin.request('/admin/page/preview/id/2', {'_csrf': 'wrong'})[0] == 403, 'Preview issued without the CSRF token')
    status, body, form = preview_form(2)
    check(status == 200 and form is not None and form[0] == 'http://localhost:%d/_preview/2' % site.port and '_csrf' not in body
          and '<body onload="document.getElementById(\'dw-preview\').submit()">' in body and 'noindex' in body, 'Preview form wrong: %s %s' % (status, body[:400]))
    status, issued, _ = raw('GET', '/_preview/2', host)
    check(status == 403, 'Preview shown without token: %s' % status)

    # The website: token accepted once from the POST, then from the cookie; draft shown through the normal templates.
    form, cookie = open_preview(2, host)
    status, headers, body = raw('GET', '/_preview/2', host, cookie=cookie)
    check(status == 200 and no_store(headers), 'Preview not shown or cacheable: %s %s' % (status, headers))
    check('<title>Draft meta' in body and 'Draft hero' in body and 'Live card A' in body and 'Live card B' not in body and 'Live hero' not in body,
          'Preview does not show exactly the draft: %s' % [text for text in ['<title>Draft meta', 'Draft hero', 'Live card A', 'Live card B', 'Live hero'] if text in body])
    check('class="dw-preview-bar" role="status"' in body and 'Sie sehen den Entwurf dieser Seite' in body, 'Preview not marked')
    check('aria-current="page">About us (draft)</li>' in body, 'Breadcrumb does not name the previewed page')
    check(re.search(r'<meta name="robots" content="noindex, nofollow"', body) is not None and 'rel="canonical"' not in body
          and 'trackFixture' not in body and 'site-consent-panel' not in body, 'Preview indexable, canonical or counted')
    check(form[1] not in body and 'dewawi_preview' not in body, 'Token appears in the page')
    status, body = public(site, '/about-us')
    check(status == 200 and 'Live hero' in body and 'Draft hero' not in body and 'site-consent-panel' in body and 'dw-preview-bar' not in body,
          'Public page changed or analytics missing')
    status, headers, body = raw('HEAD', '/_preview/2', host, cookie=cookie)
    check(status == 200 and no_store(headers) and body == '', 'HEAD of the preview wrong')

    # Refused: wrong page, other methods, forged or foreign tokens; nothing of the page or the website is shown.
    for path, value in [('/_preview/3', cookie), ('/_preview/2', 'dewawi_preview=v2%3Aforged'), ('/_preview/2', None)]:
        status, headers, body = raw('GET', path, host, cookie=value)
        check(status == 403 and no_store(headers) and 'Vorschau nicht mehr gültig' in body and 'öffnen Sie die Vorschau erneut' in body
              and 'Fixture site' not in body and 'About us' not in body and 'Prepared' not in body, 'Refused preview shows content: %s %s' % (path, status))
    status, headers, body = raw('POST', '/_preview/2', host, {'token': form[1] + 'x'})
    check(status == 403 and not preview_cookie_set(headers) and no_store(headers), 'Changed token accepted: %s %s' % (status, headers))
    status, headers, body = raw('POST', '/_preview/3', host, {'token': form[1]})
    check(status == 403 and not preview_cookie_set(headers), 'Token accepted for another page')
    status, headers, body = raw('PUT', '/_preview/2', host, cookie=cookie)
    check(status == 405 and headers.get('allow') == ['GET, HEAD, POST'] and no_store(headers) and 'Draft hero' not in body and 'Fixture site' not in body, 'Other request method shows the preview: %s %s' % (status, body[:300]))

    # No page can take the preview address: addresses keep letters, digits and hyphens only.
    status, result = admin.save('page', 3, {'slug': '_preview'})
    check(site.value("SELECT slug FROM slug WHERE controller = 'page' AND entityid = 3 AND deleted = 0") in ('prepared', 'preview'), 'Preview address usable as page address: %s' % result)
    admin.save('page', 3, {'slug': 'prepared'})

    # Discarding ends the preview of the draft; the new draft needs a new preview.
    status, body = admin.get('/admin/page/edit/id/2')
    token = re.search(r'action="/admin/page/discard/id/2">\s*<input type="hidden" name="_csrf" value="([^"]+)"', body)
    admin.request('/admin/page/discard/id/2', {'_csrf': token.group(1)})
    check(site.value('SELECT title FROM page WHERE id = 2') == 'About us', 'Discarding changed the page')
    admin.get('/admin/page/edit/id/2')
    check(raw('GET', '/_preview/2', host, cookie=cookie)[0] == 403, 'Discarded draft still previewed')
    form, cookie = open_preview(2, host)
    status, headers, body = raw('GET', '/_preview/2', host, cookie=cookie)
    check(status == 200 and 'Live hero' in body and 'Draft meta' not in body, 'New draft not previewed')

    # An unpublished page is previewed itself (no draft), and the start page through the start page template.
    status, body = admin.get('/admin/page/edit/id/3')
    check('die nicht veröffentlichte Seite' in body, 'Editor of an unpublished page does not say what the preview shows')
    form, cookie = open_preview(3, host)
    status, headers, body = raw('GET', '/_preview/3', host, cookie=cookie)
    check(status == 200 and 'Prepared text' in body and 'Sie sehen eine Seite, die nicht veröffentlicht ist' in body, 'Unpublished page not previewed')
    check(public(site, '/prepared')[0] == 404, 'Unpublished page became public')
    form, cookie = open_preview(1, host)
    status, headers, body = raw('GET', '/_preview/1', host, cookie=cookie)
    check(status == 200 and 'Live start hero' in body and 'dw-site-header home' in body, 'Start page not previewed through its template')

    # A website that is not active yet: no preview until the operator file names the administration; then its preview
    # path only, marked as not active, while every other address of it stays unknown.
    status, body = admin.get('/admin/page/edit/id/8')
    check('Website „Coming soon“ (noch nicht aktiv).' in body and 'Vorschau nicht möglich' in body and '/admin/page/preview/id/8' not in body,
          'Missing set-up of inactive website previews not explained')
    (site.work / 'm/configs/site.ini').write_text('[administration]\nurl[] = "http://127.0.0.1:%d"\n' % site.port)
    form, cookie = open_preview(8, new_host)
    check(form[0] == 'http://new.test:%d/_preview/8' % site.port, 'Inactive website preview address wrong: %s' % form[0])
    status, headers, body = raw('GET', '/_preview/8', new_host, cookie=cookie)
    check(status == 200 and 'Coming content' in body and 'Die Website ist noch nicht aktiv.' in body and no_store(headers), 'Inactive website not previewed')
    for path in ['/', '/coming', '/_preview/3']:
        status, headers, body = raw('GET', path, new_host, cookie=cookie)
        # As before: other paths of an address without active website are no website (the administration answers).
        check(status in (302, 403, 404) and 'Coming content' not in body and 'Coming soon' not in body, 'Inactive website answers %s: %s' % (path, status))
    status, body = admin.get('/admin/page/edit/id/9')
    check('Die Website hat noch keine Adresse' in body and '/admin/page/preview/id/9' not in body, 'Website without address offers a preview')

    # A page that already had the address site-preview before the preview existed stays public; no page can take _preview.
    status, headers, body = raw('GET', '/site-preview', host)
    check(status == 200 and 'Older page content' in body and 'dw-preview-bar' not in body, 'Existing page site-preview lost: %s' % status)

    # Pages of other tenants: no token.
    status, body = admin.request('/admin/page/preview/id/7', {'_csrf': admin.token})
    check(status == 409 and 'name="token"' not in body, 'Preview issued for a page of another tenant: %s' % status)

    check(not site.errors(), 'PHP errors: %s' % site.errors()[:5])
    print('PASS: %d website preview checks' % checks)
finally:
    site.close()
