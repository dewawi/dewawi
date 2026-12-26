"""Translated website texts of items (itemtext, C8) through the real front controller.

Run with: python3 -B tests/site/item-texts-http.py (temporary MariaDB, loopback PHP server, synthetic data only).
A website in another language than the tenant's master language shows each text from the item's row for that website,
else from the row for every website of its language, else from the item itself. Codes are compared exactly, rows of
other tenants, websites or languages never apply, HTML is sanitized on saving and on output, and a list reads the texts
of all its items at once. The item form saves them per language, only for languages of the tenant's websites."""
import html as html_module
import json
import re
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'shops'))
from site_fixture import Client, Site, public  # noqa: E402

checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


def text(html):
    return re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', html))


def alts(html):
    """Alternative texts of the item pictures of a page by file name."""
    found = {}
    for tag in re.findall(r'<img\b[^>]*>', html):
        source = re.search(r'\ssrc="[^"]*/(chiller[a-z-]*)\.png', tag)
        alt = re.search(r'\salt="([^"]*)"', tag)
        if source and alt: found.setdefault(source.group(1), set()).add(html_module.unescape(alt.group(1)))
    return found


PNG = bytes.fromhex('89504e470d0a1a0a0000000d4948445200000001000000010806000000'
                    '1f15c4890000000d49444154789c6360000002000154a24f5d0000000049454e44ae426082')

site = Site()
try:
    # Pictures are shown only when their file is published in the tenant's folder.
    for name in ['chiller', 'chiller-front', 'chiller-nine', 'chiller-de']:
        image = site.work / 'm' / 'media' / '1' / '0' / '1' / 'images' / (name + '.png')
        image.parent.mkdir(parents=True, exist_ok=True)
        image.write_bytes(PNG)
    # The tenant's master language is German (installation data); its website speaks English. Website 2 is a second English
    # website of the tenant, website 3 one of another tenant.
    site.sql(f"""
INSERT INTO shop (id, title, url, language, timezone, theme, analytics, contactenabled, catalogenabled, inquiryenabled, clientid, activated, indexable) VALUES
  (1, 'Fixture site', 'http://localhost:{site.port}', 'en-US', 'Europe/Berlin', 'default', '', 1, 1, 0, 1, 1, 1),
  (2, 'Second site', 'http://second.test', 'en_US', 'Europe/Berlin', 'default', '', 1, 1, 0, 1, 1, 1),
  (3, 'Foreign site', 'http://foreign.test', 'fr_FR', 'Europe/Berlin', 'default', '', 1, 1, 0, 2, 1, 1),
  (4, 'Old site', 'http://old.test', 'nl_NL', 'Europe/Berlin', 'default', '', 1, 1, 0, 1, 1, 1);
UPDATE shop SET deleted = 1 WHERE id = 4;
INSERT INTO page (id, shopid, parentid, type, title, content, ordering, clientid, activated) VALUES (1, 1, 0, 'home', 'Start', '<p>Start</p>', 1, 1, 1);
INSERT INTO category (id, parentid, shopid, title, type, clientid, activated) VALUES (11, 0, 1, 'Chillers', 'shop', 1, 1);
INSERT INTO slug (shopid, parentid, module, controller, entityid, slug, clientid, deleted) VALUES
  (1, 0, 'shops', 'category', 11, 'chillers', 1, 0), (1, 0, 'shops', 'item', 21, 'chiller-5', 1, 0), (1, 0, 'shops', 'item', 22, 'chiller-9', 1, 0),
  (1, 0, 'shops', 'item', 23, 'chiller-de', 1, 0), (1, 0, 'shops', 'item', 24, 'chiller-other', 1, 0), (1, 0, 'shops', 'item', 25, 'chiller-old', 1, 0);
INSERT INTO item (id, catid, shopid, shopcatid, title, shoptitle, shopdescriptionshort, shopdescription, metadescription, sku, price, currency, taxid, shopenabled, lifecycle, archivepublic, clientid) VALUES
  (21, 0, 1, 11, 'Kältemaschine 5 kW', '', '<p>Kurz deutsch</p>', '<p>Lang deutsch</p>', 'Meta deutsch', 'CH-5', 100, 'EUR', 1, 1, 'active', 0, 1),
  (22, 0, 1, 11, 'Kältemaschine 9 kW', 'Shop 9 deutsch', '<p>Kurz neun</p>', '<p>Lang neun</p>', '', 'CH-9', 100, 'EUR', 1, 1, 'active', 0, 1),
  (23, 0, 1, 11, 'Kältemaschine DE', '', '<p>Kurz DE</p>', '', '', 'CH-DE', 100, 'EUR', 1, 1, 'active', 0, 1),
  (24, 0, 1, 11, 'Kältemaschine Andere', '', '<p>Kurz andere</p>', '', '', 'CH-OT', 100, 'EUR', 1, 1, 'active', 0, 1),
  (25, 0, 1, 11, 'Kältemaschine alt', '', '', '<p>Alt deutsch</p>', '', 'CH-OLD', 100, 'EUR', 1, 1, 'archived', 1, 1),
  (40, 0, 3, 0, 'Machine', '', '', '', '', 'FR-1', 100, 'EUR', 1, 1, 'active', 0, 2);
-- The feed lists only items with a picture. Images without their own description and one with it, on translated and
-- untranslated items.
INSERT INTO media (parentid, module, controller, type, title, url, ordering, clientid) VALUES (21, 'items', 'item', 'image', '', 'chiller.png', 1, 1),
  (21, 'items', 'item', 'image', 'Front view', 'chiller-front.png', 2, 1), (22, 'items', 'item', 'image', 'Bild neun', 'chiller-nine.png', 1, 1),
  (23, 'items', 'item', 'image', '', 'chiller-de.png', 1, 1);
INSERT INTO itemtext (clientid, itemid, language, shopid, shoptitle, shopdescriptionshort, shopdescription, metatitle, metadescription, created) VALUES
  (1, 21, 'en_US', 0, 'Chiller 5 kW', '<p>Short english<script>alert(1)</script></p>', '<p onclick="x()">Long english</p>', 'Chiller meta', 'Meta english', NOW()),
  (1, 21, 'en_US', 1, 'Chiller 5 kW site', '', NULL, NULL, NULL, NOW()),
  (1, 21, 'en_US', 2, 'Chiller second site', '<p>Second short</p>', NULL, NULL, NULL, NOW()),
  (1, 23, 'de_DE', 0, 'German row', '<p>German row</p>', NULL, NULL, NULL, NOW()),
  (1, 23, 'en_GB', 0, 'British row', '<p>British row</p>', NULL, NULL, NULL, NOW()),
  (1, 24, 'en_US', 4, 'Removed site row', NULL, NULL, NULL, NULL, NOW()),
  (1, 25, 'en_US', 0, 'Chiller archived', NULL, '<p>Archived english</p>', NULL, NULL, NOW()),
  (2, 40, 'en_US', 0, 'Foreign row', NULL, NULL, NULL, NULL, NOW());
""")

    # Product page: website row before language row before the item; per field.
    status, body = public(site, '/chiller-5')
    check(status == 200, f'Product page answered {status}')
    h1 = re.search(r'<h1[^>]*>(.*?)</h1>', body, re.S)
    check(h1 and 'Chiller 5 kW site' in h1.group(1), 'Website row did not win for the product name')
    check('Long english' in body and 'Lang deutsch' not in body, 'Language row did not apply to the description')
    check('<script>alert(1)' not in body and 'onclick' not in body, 'Translated HTML not sanitized on output')
    check('Meta english' in body and 'Meta deutsch' not in body, 'Translated meta description missing')
    check('Second short' not in body and 'Chiller second site' not in body, 'Row of another website applied')
    blocks = [json.loads(b) for b in re.findall(r'<script type="application/ld\+json">(.*?)</script>', body, re.S)]
    product = next((b for b in blocks if b.get('@type') == 'Product'), {})
    check(product.get('name') == 'Chiller 5 kW site', f'JSON-LD name not translated: {product.get("name")}')

    # Without rows the item's own texts apply (C7: shoptitle, else title); a row of the master language, of another code
    # (en_GB is not en_US), of a removed website or of another tenant never applies.
    status, body = public(site, '/chiller-9')
    check('Shop 9 deutsch' in body and 'Lang neun' in body, 'Item texts missing without translation')
    status, body = public(site, '/chiller-de')
    check('German row' not in body and 'British row' not in body and 'Kältemaschine DE' in body, 'Row of another language code applied')
    status, body = public(site, '/chiller-other')
    check('Removed site row' not in body and 'Kältemaschine Andere' in body, 'Row of a removed website applied')
    check(site.value("SELECT COUNT(*) FROM itemtext WHERE clientid = 1 AND itemid = 40") == '0', 'Foreign tenant row attached to the tenant')

    # The category list reads the texts of all its items with one query.
    site.sql("SET GLOBAL general_log_file = '%s'; SET GLOBAL log_output = 'FILE'; SET GLOBAL general_log = 1;" % (site.work / 'general.log'))
    status, body = public(site, '/chillers')
    site.sql('SET GLOBAL general_log = 0;')
    visible = text(body)
    check(status == 200 and 'Chiller 5 kW site' in visible and 'Short english' in visible and 'Kurz deutsch' not in visible, 'Category list not translated')
    check('alert(1)' not in body, 'Category list shows unsanitized translated HTML')
    queries = [line for line in (site.work / 'general.log').read_text(errors='replace').splitlines() if 'FROM `itemtext`' in line]
    check(len(queries) == 1, f'Category list read translations {len(queries)} times')

    # Feed in the website's language.
    status, feed = public(site, '/products-de.xml')
    entry = next((e for e in re.findall(r'<item>.*?</item>', feed, re.S) if 'CH-5' in e), '')
    check('<g:title>Chiller 5 kW site</g:title>' in entry and 'Short english' in entry and 'Kurz deutsch' not in entry, 'Feed not in the website language: ' + entry[:400])

    # Search finds a word only the translation holds and shows the translated name.
    status, body = public(site, '/search?q=english')
    check(status == 200 and 'Chiller 5 kW site' in body, 'Search did not find or show the translated text')

    # Pictures without their own description are named by the product name in the website's language (its translation,
    # else the item's own name); a picture's own description stays: product page with gallery, category list and search.
    page = public(site, '/chiller-5')[1]
    check(alts(page) == {'chiller': {'Chiller 5 kW site'}, 'chiller-front': {'Front view'}}, 'Product page picture names wrong: %s' % alts(page))
    check(alts(public(site, '/chiller-de')[1]) == {'chiller-de': {'Kältemaschine DE'}}, 'Untranslated picture name wrong: %s' % alts(public(site, '/chiller-de')[1]))
    check(alts(public(site, '/chiller-9')[1]) == {'chiller-nine': {'Bild neun'}}, 'Own picture description replaced: %s' % alts(public(site, '/chiller-9')[1]))
    listed = alts(public(site, '/chillers')[1])
    check(listed.get('chiller') == {'Chiller 5 kW site'} and listed.get('chiller-nine') == {'Bild neun'} and listed.get('chiller-de') == {'Kältemaschine DE'}, 'Category list picture names wrong: %s' % listed)
    check(alts(public(site, '/search?q=english')[1]) == {'chiller': {'Chiller 5 kW site'}}, 'Search picture name not translated: %s' % alts(public(site, '/search?q=english')[1]))
    check(alts(public(site, '/search?q=neun')[1]) == {'chiller-nine': {'Bild neun'}}, 'Search replaced the picture description: %s' % alts(public(site, '/search?q=neun')[1]))

    # The archive page of an ended item shows its translation.
    status, body = public(site, '/chiller-old')
    check(status == 200 and 'Chiller archived' in body and 'Archived english' in body, f'Archive page not translated ({status})')

    # Item form: the tab offers the website languages other than the master language (removed websites not), with the
    # item's own text as placeholder.
    admin = Client(site)
    status, body = admin.get('/items/item/edit/id/22')
    check(status == 200 and 'tabtranslations' in body, 'Translations tab missing')
    tab = body[body.index('id="tabtranslations"'):]
    check('en_US' in tab and 'nl_NL' not in tab and 'fr_FR' not in tab, 'Wrong languages offered')
    check('placeholder="Shop 9 deutsch"' in tab, 'Item text missing as placeholder')

    def save(item, values):
        admin.get('/items/item/edit/id/%d' % item)
        return admin.request('/items/item/texts/id/%d' % item, {'_csrf': admin.token, **values})

    # While another user holds the item, the save is refused and writes nothing.
    site.sql("UPDATE item SET locked = 2, lockedtime = NOW() WHERE id = 22")
    save(22, {'language': 'en_US', 'shoptitle': 'Locked title'})
    check(site.value("SELECT COUNT(*) FROM itemtext WHERE itemid = 22") == '0', 'Texts saved while another user held the item')
    site.sql("UPDATE item SET locked = 0, lockedtime = NULL WHERE id = 22")
    status, body = save(22, {'language': 'en_US', 'shoptitle': ' Chiller 9 kW ', 'shopdescription': '<p>Nine <script>x()</script>english</p><img src=x onerror=y>', 'metatitle': ''})
    check('Texte für Englisch gespeichert.' in body, 'Success message does not name the language')
    row = site.rows("SELECT shoptitle, shopdescription, metatitle, shopid, created IS NOT NULL, createdby FROM itemtext WHERE itemid = 22")
    check(row == [['Chiller 9 kW', '<p>Nine english</p>', 'NULL', '0', '1', '1']], f'Saved translation wrong: {row}')
    status, body = public(site, '/chiller-9')
    check('Chiller 9 kW' in body and 'Nine english' in body and 'Kurz neun' in body, 'Saved translation not shown, or missing field not from the item')

    # Website-specific texts are an advanced choice: a link opens an empty block for the website, with the texts of the
    # language as placeholder; only websites of the tenant with that language are accepted.
    status, body = admin.get('/items/item/edit/id/22')
    check('/textshop/2#itemtexts-en_US-2' in body and 'id="itemtexts-en_US-2"' not in body, 'Link for website texts missing or block shown without texts')
    status, body = admin.get('/items/item/edit/id/22/textshop/2')
    block = body[body.index('id="itemtexts-en_US-2"'):] if 'id="itemtexts-en_US-2"' in body else ''
    check('placeholder="Chiller 9 kW"' in block and 'name="shopid" value="2"' in block, 'Empty website block without the language texts as placeholder')
    check(site.value("SELECT COUNT(*) FROM itemtext WHERE itemid = 22 AND shopid = 2") == '0', 'Opening a website block wrote a row')
    save(22, {'language': 'en_US', 'shopid': '2', 'shoptitle': 'Second only'})
    for shop in ['3', '4', '99', '-1', 'x']:
        save(22, {'language': 'en_US', 'shopid': shop, 'shoptitle': 'Bad ' + shop})
    for language in ['de_DE', 'fr_FR', 'nl_NL', 'en_US<script>', 'e' * 40]:
        save(22, {'language': language, 'shoptitle': 'Bad language'})
    check(site.rows("SELECT language, shopid, shoptitle FROM itemtext WHERE itemid = 22 ORDER BY shopid") == [['en_US', '0', 'Chiller 9 kW'], ['en_US', '2', 'Second only']],
          'Translation saved for a foreign or removed website or an unknown language')
    # A too long text is refused, never cut; the message names the field and the input stays in the form.
    status, body = save(22, {'language': 'en_US', 'shoptitle': 'y' * 256})
    check(site.value("SELECT shoptitle FROM itemtext WHERE itemid = 22 AND shopid = 0") == 'Chiller 9 kW', 'Too long title saved or cut')
    check('höchstens 255 Zeichen.' in body and 'value="' + 'y' * 256 + '"' in body, 'Error without field or input lost')
    check('value="' + 'y' * 256 + '"' not in admin.get('/items/item/edit/id/22')[1], 'Failed input shown again on the next view')
    # Another tenant's item is never written; without CSRF nothing is written.
    save(40, {'language': 'en_US', 'shoptitle': 'Cross tenant'})
    check(site.value("SELECT shoptitle FROM itemtext WHERE itemid = 40") == 'Foreign row', 'Foreign tenant item written')
    admin.get('/items/item/edit/id/22')
    status, _ = admin.request('/items/item/texts/id/22', {'language': 'en_US', 'shoptitle': 'No token'})
    check(site.value("SELECT shoptitle FROM itemtext WHERE itemid = 22 AND shopid = 0") == 'Chiller 9 kW', 'Saved without CSRF token')
    status, _ = admin.get('/items/item/texts/id/22')
    check(status == 405, f'GET answered {status}')

    # Clearing every field removes the row; the item then shows its own texts again.
    save(22, {'language': 'en_US', 'shoptitle': '', 'shopdescriptionshort': '', 'shopdescription': '', 'metatitle': '', 'metadescription': ''})
    check(site.value("SELECT COUNT(*) FROM itemtext WHERE itemid = 22 AND shopid = 0") == '0', 'Empty translation not deleted')
    check('Shop 9 deutsch' in public(site, '/chiller-9')[1], 'Item texts not back after deleting the translation')

    # A soft-deleted item keeps its translations.
    site.sql('UPDATE item SET deleted = 1 WHERE id = 21')
    check(site.value("SELECT COUNT(*) FROM itemtext WHERE itemid = 21") == '3', 'Translations lost with the soft-deleted item')
    check(public(site, '/chiller-5')[0] == 404, 'Soft-deleted item still public')

    check(not site.errors(), 'PHP errors: ' + '\n'.join(site.errors()[:5]))
    print(f'PASS: item-texts-http, {checks} checks')
finally:
    site.close()
