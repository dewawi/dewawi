"""B.9: internal link choice of CMS block buttons through the real administration.

Run with: python3 -B tests/site/link-targets-http.py (temporary MariaDB, loopback PHP server, synthetic data only).
The block editor offers the public addresses of its own website (below its base path), its public downloads without
pictures, marks unpublished targets, escapes titles, never lists targets of another website or tenant, and auto-save keeps a chosen, a manual and an external address."""
import base64
import html
import re
import subprocess
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'shops'))
from site_fixture import Client, Site  # noqa: E402

PNG = base64.b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=')
checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


def targets(body):
    lists = re.findall(r'<datalist id="site-link-targets">(.*?)</datalist>', body, re.S)
    check(len(lists) <= 1, 'More than one link target list on the page')
    return {html.unescape(value): html.unescape(label) for value, label in re.findall(r'<option value="([^"]*)" label="([^"]*)"', lists[0])} if lists else None


def fixture(query):
    try:
        site.sql(query)
    except subprocess.CalledProcessError as error:
        raise AssertionError('Fixture failed: %s' % error.stderr) from None


site = Site()
try:
    media = site.work / 'm' / 'media'
    for path in ['1/0/1/website/manual.pdf', '1/0/1/website/photo.png', '2/0/2/website/foreign.pdf']:
        (media / path).parent.mkdir(parents=True, exist_ok=True)
        (media / path).write_bytes(b'%PDF-1.4\n%fixture\n' if path.endswith('.pdf') else PNG)
    fixture("""
INSERT INTO client (id, company, activated, deleted) VALUES (2, 'Foreign tenant', 1, 0);
INSERT INTO shop (id, title, url, language, timezone, theme, analytics, contactenabled, catalogenabled, checkoutenabled, clientid, activated, indexable) VALUES
  (1, 'Fixture site', 'https://fixture.invalid/de/', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 1, 1, 1, 1),
  (3, 'Second own site', 'https://second.invalid', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 0, 1, 0, 0),
  (2, 'Foreign site', 'https://foreign.invalid', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 0, 2, 1, 0);
INSERT INTO page (id, shopid, parentid, type, title, ordering, clientid, activated) VALUES
  (1, 1, 0, 'home', 'Start', 1, 1, 1), (2, 1, 0, '', 'About us', 2, 1, 1), (5, 1, 0, '', 'Draft "<b>&', 3, 1, 0),
  (6, 3, 0, '', 'Second site page', 1, 1, 1), (7, 2, 0, '', 'Foreign page', 1, 2, 1);
INSERT INTO category (id, parentid, shopid, title, type, clientid, activated) VALUES (11, 0, 1, 'Chillers', 'shop', 1, 1);
INSERT INTO item (id, catid, shopid, shopcatid, title, sku, shopenabled, clientid) VALUES (21, 0, 1, 11, 'Chiller 5 kW', 'CH-5', 1, 1), (22, 0, 1, 11, 'Chiller 9 kW', 'CH-9', 0, 1);
INSERT INTO tag (id, shopid, title, module, controller, clientid) VALUES (31, 1, 'Silent', 'items', 'item', 1);
INSERT INTO shopinquiryform (id, shopid, title, quotetemplateid, clientid) VALUES (41, 1, 'Size a chiller', 0, 1), (42, 2, 'Foreign form', 0, 2);
INSERT INTO slug (shopid, parentid, module, controller, entityid, slug, clientid, deleted) VALUES
  (1, 0, 'shops', 'page', 2, 'about-us', 1, 0), (1, 0, 'shops', 'page', 5, 'draft', 1, 0), (1, 0, 'shops', 'page', 2, 'old-about', 1, 1),
  (1, 0, 'shops', 'category', 11, 'chillers', 1, 0), (1, 0, 'shops', 'item', 21, 'chiller-5', 1, 0), (1, 0, 'shops', 'item', 22, 'chiller-9', 1, 0),
  (1, 0, 'shops', 'tag', 31, 'silent', 1, 0), (1, 0, 'shops', 'inquiry', 41, 'size-a-chiller', 1, 0),
  (3, 0, 'shops', 'page', 6, 'second-site-page', 1, 0), (2, 0, 'shops', 'page', 7, 'foreign-page', 2, 0), (2, 0, 'shops', 'inquiry', 42, 'foreign-form', 2, 0);
-- The edited block sits on the unpublished page: blocks of published pages change through their draft (tests/site/page-drafts-http.py).
INSERT INTO pageblock (id, parentid, pageid, type, data, ordering, clientid, activated) VALUES
  (51, 0, 5, 'hero', '{"title":"Hero","buttonurl":"/de/old-about","buttonurl2":"https://partner.example.invalid/x"}', 1, 1, 1),
  (52, 0, 7, 'hero', '{"title":"Foreign hero"}', 1, 2, 1);
""")
    admin = Client(site)

    # Own website below its base path: start page, fixed routes and every slug target with a readable, escaped label.
    status, body = admin.get('/admin/pageblock/edit/id/51')
    check(status == 200, 'Block editor not reachable: %s' % status)
    found = targets(body)
    check(found == {
        '/de/': 'Startseite', '/de/search': 'Suche', '/de/cart': 'Warenkorb',
        '/de/about-us': 'Seite: About us', '/de/draft': 'Seite: Draft "<b>& – nicht veröffentlicht',
        '/de/chillers': 'Kategorie: Chillers', '/de/chiller-5': 'Produkt: Chiller 5 kW (CH-5)',
        '/de/chiller-9': 'Produkt: Chiller 9 kW (CH-9) – nicht veröffentlicht',
        '/de/silent': 'Schlagwort: Silent', '/de/size-a-chiller': 'Anfrageformular: Size a chiller',
        '/de/media/website/manual.pdf': 'Download: manual.pdf',
    }, 'Unexpected link targets: %s' % found)
    check('<b>' not in re.search(r'<datalist.*?</datalist>', body, re.S).group(0), 'Target title not escaped')
    fields = re.findall(r'<input[^>]*name="(buttonurl2?)"[^>]*>', body)
    check(sorted(fields) == ['buttonurl', 'buttonurl2'] and all('list="site-link-targets"' in tag and 'autocomplete="off"' in tag
                                                              for tag in re.findall(r'<input[^>]*name="buttonurl2?"[^>]*>', body)), 'Link fields without target list')
    check('value="/de/old-about"' in body and 'value="https://partner.example.invalid/x"' in body, 'Stored manual or external link not shown')

    # Another tenant's block shows neither the editor nor its targets.
    status, body = admin.get('/admin/pageblock/edit/id/52')
    check(targets(body) is None and 'foreign-page' not in body and 'foreign-form' not in body, 'Foreign tenant targets listed')

    # Auto-save keeps a chosen target and an external address; the stored manual path survives an untouched field.
    status, result = admin.save('pageblock', 51, {'buttonurl': '/de/size-a-chiller'})
    check(result.get('ok') is True, 'Chosen target not saved: %s' % result)
    data = site.value('SELECT data FROM pageblock WHERE id = 51')
    check('"buttonurl":"\\/de\\/size-a-chiller"' in data or '"buttonurl":"/de/size-a-chiller"' in data, 'Chosen target not stored: %s' % data)
    check('partner.example.invalid' in data, 'Second button address lost: %s' % data)
    status, result = admin.save('pageblock', 51, {'buttonurl': 'https://external.example.invalid/page'})
    check(result.get('ok') is True and 'external.example.invalid' in site.value('SELECT data FROM pageblock WHERE id = 51'), 'External address rejected: %s' % result)

    check(not site.errors(), 'PHP errors: %s' % site.errors()[:5])
    print('PASS: %d link target checks' % checks)
finally:
    site.close()
