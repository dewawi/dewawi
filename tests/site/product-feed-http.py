"""Product feed (/products-de.xml) and product structured data through the real front controller.

Run with: python3 -B tests/site/product-feed-http.py (temporary MariaDB, loopback PHP server, synthetic data only).
Both carry only values the item really has: no assumed stock, quantity, condition or shipping costs, the website name is
no brand and the manufacturer no brand of its own; a price only with amount and currency, formatted with two decimals.
The product list states no delivery time either. The brand comes only from the tenant's own brands and the series only
from its active series; a phasing out product says so, with its planned end of sale while that lies ahead."""
import json
import re
import sys
from datetime import datetime, timedelta
from pathlib import Path
from zoneinfo import ZoneInfo

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'shops'))
from site_fixture import Site, public  # noqa: E402

PNG = bytes.fromhex('89504e470d0a1a0a0000000d4948445200000001000000010806000000'
                    '1f15c4890000000d49444154789c6360000002000154a24f5d0000000049454e44ae426082')
checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


site = Site()
# Validity counts in the website's time zone: valid until today still shows, until yesterday or from tomorrow does not.
today = datetime.now(ZoneInfo('Europe/Berlin')).date()
yesterday, tomorrow = today - timedelta(days=1), today + timedelta(days=1)
try:
    image = site.work / 'm' / 'media' / 'images' / 'chiller.png'
    image.parent.mkdir(parents=True, exist_ok=True)
    image.write_bytes(PNG)
    # Item downloads live in downloads/, category downloads in the legacy download/ folder of the tenant.
    shard = site.work / 'm' / 'media' / '1' / '0' / '1'
    for folder, name in [('downloads', 'datasheet.pdf'), ('downloads', 'legacy-file.pdf'), ('downloads', 'shared.pdf'), ('downloads', 'foreign.pdf'),
                         ('downloads', 'hidden.pdf'), ('downloads', 'script.pdf'), ('downloads', 'untitled.pdf'), ('download', 'category-guide.pdf'), ('download', 'shared.pdf'),
                         ('downloads', 'english.pdf'), ('downloads', 'german.pdf'), ('downloads', 'expired.pdf'), ('downloads', 'future.pdf'), ('downloads', 'valid.pdf'), ('downloads', 'last-day.pdf'),
                         ('downloads', 'series.pdf'), ('downloads', 'inactive-series.pdf'), ('downloads', 'foreign-series.pdf')]:
        (shard / folder).mkdir(parents=True, exist_ok=True)
        (shard / folder / name).write_bytes(b'%PDF-1.4\nfixture\n%%EOF\n')
    # A private library document must never become reachable through a stored download URL.
    private = site.work / 'm' / 'files' / 'library' / 'secret.pdf'
    private.parent.mkdir(parents=True, exist_ok=True)
    private.write_bytes(b'%PDF-1.4\nprivate\n%%EOF\n')
    site.sql(f"""
INSERT INTO shop (id, title, url, language, timezone, theme, analytics, contactenabled, catalogenabled, inquiryenabled, clientid, activated, indexable) VALUES
  (1, 'Fixture site', 'http://localhost:{site.port}', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 0, 1, 1, 1);
INSERT INTO page (id, shopid, parentid, type, title, content, ordering, clientid, activated) VALUES (1, 1, 0, 'home', 'Start', '<p>Start</p>', 1, 1, 1);
INSERT INTO slug (shopid, parentid, module, controller, entityid, slug, clientid, deleted) VALUES
  (1, 0, 'shops', 'category', 11, 'chillers', 1, 0), (1, 0, 'shops', 'item', 21, 'chiller-5', 1, 0), (1, 0, 'shops', 'item', 22, 'chiller-9', 1, 0),
  (1, 0, 'shops', 'item', 23, 'chiller-manual', 1, 0), (1, 0, 'shops', 'category', 12, 'pumps', 1, 0), (1, 0, 'shops', 'item', 24, 'pump-1', 1, 0),
  (1, 0, 'shops', 'item', 25, 'chiller-archived', 1, 0), (1, 0, 'shops', 'item', 26, 'chiller-offline', 1, 0),
  (1, 0, 'shops', 'item', 27, 'chiller-untaxed', 1, 0), (1, 0, 'shops', 'item', 28, 'chiller-foreign-tax', 1, 0);
INSERT INTO category (id, parentid, shopid, title, type, clientid, activated) VALUES (11, 0, 1, 'Chillers', 'shop', 1, 1), (12, 0, 1, 'Pumps', 'shop', 1, 1);
INSERT INTO manufacturer (id, name, clientid) VALUES (5, 'Fixture Maker', 1);
INSERT INTO item (id, catid, shopid, shopcatid, title, sku, price, currency, manufacturerid, shopenabled, clientid) VALUES
  (21, 0, 1, 11, 'Chiller 5 kW', 'CH-5', 1234.5, 'EUR', 5, 1, 1), (22, 0, 1, 11, 'Chiller 9 kW', 'CH-9', 0, 'EUR', 5, 1, 1),
  (23, 0, 1, 11, 'Chiller manual', 'CH-M', 10, 'EUR', 5, 1, 1), (24, 0, 1, 12, 'Pump 1', 'PU-1', 10, 'EUR', 5, 1, 1),
  (26, 0, 1, 11, 'Chiller offline', 'CH-OFF', 10, 'EUR', 5, 0, 1);
INSERT INTO item (id, catid, shopid, shopcatid, title, sku, price, currency, manufacturerid, shopenabled, lifecycle, clientid) VALUES
  (25, 0, 1, 11, 'Chiller archived', 'CH-ARC', 10, 'EUR', 5, 1, 'archived', 1);
-- An explicit 0 % is a valid rate; without a rate of the tenant the item has no gross price and is offered on request.
-- The installation data holds rate 1 (19 %) of the tenant.
INSERT INTO taxrate (id, name, rate, clientid) VALUES (31, 'Ohne', 0, 1), (33, 'Fremd', 19, 2);
UPDATE item SET taxid = 31 WHERE id = 21;
UPDATE item SET taxid = 1 WHERE id IN (22, 23, 24, 25, 26);
INSERT INTO item (id, catid, shopid, shopcatid, title, sku, price, specialprice, currency, manufacturerid, shopenabled, taxid, clientid) VALUES
  (27, 0, 1, 11, 'Chiller untaxed', 'CH-NT', 500, 450, 'EUR', 5, 1, NULL, 1), (28, 0, 1, 11, 'Chiller foreign tax', 'CH-FT', 600, NULL, 'EUR', 5, 1, 33, 1);
INSERT INTO media (parentid, module, controller, type, title, url, ordering, clientid) VALUES
  (21, 'items', 'item', 'image', '', 'chiller.png', 1, 1), (22, 'items', 'item', 'image', '', 'chiller.png', 1, 1),
  (21, 'items', 'item', 'download', 'Datenblatt', 'datasheet.pdf', 1, 1), (21, 'items', 'item', 'download', '  ', 'untitled.pdf', 2, 1), (21, 'items', 'item', 'file', 'Alt', 'legacy-file.pdf', 2, 1),
  (21, 'items', 'item', 'download', 'Fehlt', 'missing.pdf', 3, 1), (21, 'items', 'item', 'download', 'Gemeinsam', 'shared.pdf', 4, 1),
  (21, 'items', 'item', 'download', 'Fremd', 'foreign.pdf', 5, 2), (21, 'items', 'item', 'download', 'Geheim', '../../files/library/secret.pdf', 6, 1),
  (21, 'items', 'item', 'download', 'Pfad', '/etc/passwd', 7, 1), (21, 'items', 'item', 'download', 'Skript', 'javascript:alert(1)', 8, 1),
  (21, 'items', 'item', 'download', '<script>alert(1)</script>', 'script.pdf', 9, 1),
  (25, 'items', 'item', 'download', 'Archiviert', 'hidden.pdf', 1, 1), (26, 'items', 'item', 'download', 'Offline', 'hidden.pdf', 1, 1),
  (11, 'shops', 'category', 'download', 'Kategorie-Kopie', 'shared.pdf', 1, 1), (11, 'shops', 'category', 'download', 'Kategorie-Leitfaden', 'category-guide.pdf', 2, 1),
  (23, 'items', 'item', 'download', 'Handbuch', 'datasheet.pdf', 1, 1), (24, 'items', 'item', 'image', '', 'chiller.png', 1, 1),
  (27, 'items', 'item', 'image', '', 'chiller.png', 1, 1), (28, 'items', 'item', 'image', '', 'chiller.png', 1, 1);
-- Kind, language, revision and validity of downloads only narrow what is linked: another language than the website's,
-- an expired or a future download is left out, also before it could hide a valid download of the same file.
INSERT INTO media (parentid, module, controller, type, title, url, ordering, clientid, doctype, language, revision, validfrom, validuntil) VALUES
  (21, 'items', 'item', 'download', 'English', 'english.pdf', 10, 1, NULL, 'en_US', NULL, NULL, NULL), (21, 'items', 'item', 'download', 'Deutsch', 'german.pdf', 11, 1, NULL, 'de-DE', NULL, NULL, NULL),
  (21, 'items', 'item', 'download', 'Abgelaufen', 'expired.pdf', 12, 1, NULL, NULL, NULL, NULL, '{yesterday}'), (21, 'items', 'item', 'download', 'Künftig', 'future.pdf', 13, 1, NULL, NULL, NULL, '{tomorrow}', NULL),
  (21, 'items', 'item', 'download', 'Gültig', 'valid.pdf', 14, 1, 'datasheet', 'de_DE', 'B <1>', '2000-01-01', '2099-12-31'),
  (21, 'items', 'item', 'download', 'Letzter Tag', 'last-day.pdf', 15, 1, NULL, NULL, 'Rev. C', '{today}', '{today}'),
  (21, 'items', 'item', 'download', 'Alter Leitfaden', 'category-guide.pdf', 16, 1, 'kind', NULL, NULL, NULL, '{yesterday}'),
  (11, 'shops', 'category', 'download', 'Category guide', 'english.pdf', 3, 1, NULL, 'en_US', NULL, NULL, NULL), (11, 'shops', 'category', 'download', 'Leitfaden alt', 'expired.pdf', 4, 1, 'manual', NULL, NULL, NULL, '{yesterday}'),
  (11, 'shops', 'category', 'download', 'Fehlender Leitfaden', 'missing-guide.pdf', 5, 1, NULL, NULL, NULL, NULL, NULL);
-- Downloads of a series follow the item's own: only for an active series of the tenant shown on the page, each file once.
INSERT INTO media (parentid, module, controller, type, title, url, ordering, clientid) VALUES
  (31, 'shops', 'category', 'download', 'Baureihen-Prospekt', 'series.pdf', 1, 1), (31, 'shops', 'category', 'download', 'Baureihen-Kopie', 'shared.pdf', 2, 1),
  (32, 'shops', 'category', 'download', 'Inaktive Baureihe', 'inactive-series.pdf', 1, 1), (33, 'shops', 'category', 'download', 'Fremde Baureihe', 'foreign-series.pdf', 1, 1);
INSERT INTO brand (id, name, clientid, deleted) VALUES (7, 'Fixture Brand', 1, 0), (8, 'Foreign Brand', 2, 0), (9, 'Deleted Brand', 1, 1), (10, 'Pump <Brand> & Co', 1, 0);
INSERT INTO category (id, parentid, shopid, title, type, clientid, activated) VALUES
  (31, 0, 0, 'Serie Polar', 'series', 1, 1), (32, 0, 0, 'Serie Inaktiv', 'series', 1, 0), (33, 0, 0, 'Serie Fremd', 'series', 2, 1);
UPDATE item SET brandid = 7, seriesid = 31, discontinuedate = '2099-12-31' WHERE id = 21;
UPDATE item SET brandid = 8, seriesid = 32, lifecycle = 'phasing_out', discontinuedate = '2000-01-01' WHERE id = 22;
UPDATE item SET brandid = 10 WHERE id = 23;
UPDATE item SET brandid = 9, seriesid = 33, lifecycle = 'phasing_out', discontinuedate = '2099-12-31' WHERE id = 24;
UPDATE item SET shopdescriptionshort = '<p> </p>', shopdescription = '<h2>Kühlung</h2><p>Leise &amp; sparsam</p>', description = 'Interne Notiz Walross' WHERE id = 21;
UPDATE item SET description = 'Nur die Beschreibung' WHERE id = 22;
UPDATE item SET shopdescriptionshort = REPEAT('Pumpe ', 1200) WHERE id = 24;
-- Trade identifiers: a valid own GTIN, an invalid one behind a valid manufacturer GTIN, and none to invent.
UPDATE item SET gtin = '4006381333931', manufacturergtin = '12345670', manufacturersku = 'MPN-5 <&>' WHERE id = 21;
UPDATE item SET gtin = '4006381333932', manufacturergtin = ' 12345670 ', manufacturersku = '  ' WHERE id = 22;
-- The name a product is sold under on the website; blank shop titles fall back to the title.
UPDATE item SET shoptitle = 'Kältemaschine 5 kW <leise>' WHERE id = 21;
UPDATE item SET shoptitle = '  ' WHERE id = 22;
UPDATE item SET gtin = '12345678', manufacturergtin = NULL, manufacturersku = NULL WHERE id = 24;
""")

    status, feed = public(site, '/products-de.xml')
    items = re.findall(r'<item>.*?</item>', feed)
    check(status == 200 and sorted(re.findall(r'<g:id>(.*?)</g:id>', feed)) == ['CH-5', 'CH-9', 'PU-1'], 'Feed without exactly the pictured products: %s %s' % (status, feed[:500]))
    check('CH-NT' not in feed and 'CH-FT' not in feed, 'Feed lists an item without a valid tax rate of the tenant')
    for tag in ['g:availability', 'g:quantity', 'g:condition', 'g:shipping', 'Fixture Maker', 'Foreign Brand', 'Deleted Brand']:
        check(tag not in feed, 'Feed invents or adds %s: %s' % (tag, feed[:800]))
    priced = next(entry for entry in items if 'CH-5' in entry)
    unpriced = next(entry for entry in items if 'CH-9' in entry)
    check('<g:price>1234.50 EUR</g:price>' in priced, 'Price missing or unformatted: %s' % priced)
    check('<g:price>' not in unpriced, 'Price offered for an item without price: %s' % unpriced)
    # Only the tenant's own, undeleted brand; the manufacturer never stands in for it.
    check(re.findall(r'<g:brand>(.*?)</g:brand>', feed) == ['Fixture Brand'] and '<g:brand>Fixture Brand</g:brand>' in priced, 'Feed brand wrong: %s' % feed[:1500])
    # A website that states a known condition gives it to every product, in the feed and in the offer of the structured data;
    # an unknown stored value is never passed on.
    def offer_condition():
        body = public(site, '/chiller-5')[1]
        product = next((data for data in (json.loads(m) for m in re.findall(r'<script type="application/ld\+json">(.*?)</script>', body, re.S)) if data.get('@type') == 'Product'), {})
        return product.get('offers', {}).get('itemCondition', 'none') if 'offers' in product else 'no offer'
    check(offer_condition() == 'none', 'Structured data invents a condition: %s' % offer_condition())
    site.sql("UPDATE shop SET feedcondition = 'used' WHERE id = 1")
    conditioned = public(site, '/products-de.xml')[1]
    check(re.findall(r'<g:condition>(.*?)</g:condition>', conditioned) == ['used'] * 3, 'Website condition not stated for each product: %s' % conditioned[:800])
    check(offer_condition() == 'https://schema.org/UsedCondition', 'Website condition missing in the structured data: %s' % offer_condition())
    site.sql("UPDATE shop SET feedcondition = 'refurbished' WHERE id = 1")
    check(offer_condition() == 'https://schema.org/RefurbishedCondition', 'Refurbished condition wrong in the structured data: %s' % offer_condition())
    site.sql("UPDATE shop SET feedcondition = 'broken<' WHERE id = 1")
    check('g:condition' not in public(site, '/products-de.xml')[1], 'Unknown website condition passed to the feed')
    check(offer_condition() == 'none', 'Unknown website condition passed to the structured data: %s' % offer_condition())
    site.sql("UPDATE shop SET feedcondition = NULL WHERE id = 1")
    # A GTIN only with a valid check digit, the own one first; the manufacturer's part number as MPN; nothing invented.
    pump = next(entry for entry in items if 'PU-1' in entry)
    check('<g:gtin>4006381333931</g:gtin><g:mpn>MPN-5 &lt;&amp;&gt;</g:mpn>' in priced, 'Valid GTIN or MPN missing: %s' % priced)
    check('<g:gtin>12345670</g:gtin>' in unpriced and '4006381333932' not in feed and '<g:mpn>' not in unpriced, 'Invalid GTIN listed or manufacturer GTIN missing: %s' % unpriced)
    check('<g:gtin>' not in pump and '<g:mpn>' not in pump and 'identifier_exists' not in feed, 'Identifier invented: %s' % pump[:500])
    check('<g:image_link>' in priced and '/media/images/chiller.png' in priced, 'Product picture missing: %s' % priced)
    # The feed describes a product with the plain text of its page description, never the internal description behind it.
    descriptions = dict(re.findall(r'<g:id>(.*?)</g:id>.*?<g:description>(.*?)</g:description>', feed, re.S))
    check(descriptions.get('CH-5') == 'Kühlung Leise &amp; sparsam' and 'Walross' not in feed, 'Feed description not the page text: %s' % descriptions.get('CH-5'))
    check(descriptions.get('CH-9') == 'Nur die Beschreibung', 'Feed description without the description fallback: %s' % descriptions.get('CH-9'))
    long = descriptions.get('PU-1', '')
    check(len(long) <= 5000 and long.endswith('Pumpe…') and long.startswith('Pumpe Pumpe'), 'Long feed description not cut at a word: %d %s' % (len(long), long[-20:]))
    # Downloads are no pictures: no image link for them, and an item with only a download is no feed product.
    check('.pdf' not in feed and 'additional_image_link' not in priced and 'CH-M' not in feed, 'Downloads listed as feed pictures: %s' % feed[:1500])

    status, body = public(site, '/chillers/chiller-5')
    if status == 404:
        status, body = public(site, '/chiller-5')
    blocks = [json.loads(match) for match in re.findall(r'<script type="application/ld\+json">(.*?)</script>', body, re.S)]
    product = next((data for data in blocks if data.get('@type') == 'Product'), None)
    check(status == 200 and product and product.get('sku') == 'CH-5', 'Product data missing: %s %s' % (status, blocks))
    check(product.get('gtin') == '4006381333931' and product.get('mpn') == 'MPN-5 <&>', 'Product data without its trade identifiers: %s' % product)
    title = re.search(r'<title>(.*?)</title>', body, re.S)
    check(re.search(r'<h1>\s*Kältemaschine 5 kW &lt;leise&gt;\s*</h1>', body) and title and title.group(1).startswith('Kältemaschine 5 kW') and 'Chiller' not in title.group(1)
          and product.get('name') == 'Kältemaschine 5 kW <leise>' and '<g:title>Kältemaschine 5 kW &lt;leise&gt;</g:title>' in priced and '<g:title>Chiller 9 kW</g:title>' in unpriced
          and re.search(r'<li class="breadcrumb-item active"[^>]*>\s*Kältemaschine 5 kW &lt;leise&gt;\s*</li>', body) and 'Chiller 5 kW' not in body,
          'Shop title not used as heading and page title: %s %s' % (title.group(1) if title else None, product.get('name')))
    check(product.get('brand') == {'@type': 'Brand', 'name': 'Fixture Brand'}, 'Brand missing or taken from the manufacturer: %s' % product)
    check('Marke: Fixture Brand' in body and 'Baureihe: Serie Polar' in body, 'Brand or series missing on the product page')
    check('Auslaufmodell' not in body and '31.12.2099' not in body, 'Active product marked as phasing out or its internal end date shown')
    meta = re.search(r'<meta name="description" content="([^"]*)"', body)
    check(meta and meta.group(1) == 'Kühlung Leise &amp; sparsam' and product.get('description') == 'Kühlung Leise & sparsam' and 'Walross' not in body, 'Product description differs from the feed: %s' % (meta.group(0) if meta else None))
    # The item's own downloads first, then its series' and the category's; each file once, only files that are really served.
    section = re.search(r'<section id="downloads".*?</section>', body, re.S)
    links = re.findall(r'<a href="([^"]+)" target="_blank" rel="noopener">\s*([^<]*?)</a>', section.group(0)) if section else []
    check([(href.rsplit('/media/', 1)[-1], text) for href, text in links] == [('downloads/datasheet.pdf', 'Datenblatt'), ('downloads/untitled.pdf', 'untitled.pdf'),
          ('downloads/shared.pdf', 'Gemeinsam'), ('downloads/script.pdf', '&lt;script&gt;alert(1)&lt;/script&gt;'), ('downloads/german.pdf', 'Deutsch'),
          ('downloads/valid.pdf', 'Gültig (Datenblatt, Rev. B &lt;1&gt;)'), ('downloads/last-day.pdf', 'Letzter Tag (Rev. C)'), ('downloads/series.pdf', 'Baureihen-Prospekt'),
          ('downloads/category-guide.pdf', 'Kategorie-Leitfaden')],
          'Item page downloads wrong: %s' % links)
    check('<script>alert(1)' not in body and 'secret.pdf' not in body and 'passwd' not in body and 'javascript:' not in body and 'foreign.pdf' not in body and 'legacy-file.pdf' not in body,
          'Unsafe, private, foreign or unpublished legacy file reached the page')
    check(public(site, '/media/downloads/../../files/library/secret.pdf')[0] != 200 and 'private' not in public(site, '/media/downloads/..%2F..%2Ffiles/library/secret.pdf')[1],
          'Private library file reachable through the public download path')
    # An archived product without archive page is gone (410) at its address; a hidden one and wrong paths are not found.
    for path, expected in [('/chillers/chiller-archived', 404), ('/chiller-archived', 410), ('/chillers/chiller-offline', 404), ('/chiller-offline', 404)]:
        status, hidden = public(site, path)
        check(status == expected and 'hidden.pdf' not in hidden, 'Hidden product page or its download shown: %s %s' % (path, status))
    for href, _ in links:
        check(public(site, href.split(str(site.port), 1)[-1])[0] == 200, 'Listed download is not served: %s' % href)
    status, body = public(site, '/pumps/pump-1')
    if status == 404:
        status, body = public(site, '/pump-1')
    check(status == 200 and 'Pump 1' in body and 'id="downloads"' not in body, 'Download section shown without downloads: %s' % status)
    # Search engines get at most 160 characters, cut after a whole word.
    for name in [r'name="description"', r'property="og:description"']:
        meta = re.search(r'<meta ' + name + r' content="([^"]*)"', body)
        check(meta and len(meta.group(1)) <= 160 and meta.group(1).endswith('Pumpe…') and 'Pumpe Pump…' not in meta.group(1), 'Long meta description not cut at a word: %s' % (meta.group(0) if meta else None))
    # Phasing out with a planned end of sale ahead; a deleted brand and another tenant's series stay hidden.
    check('Auslaufmodell, lieferbar bis 31.12.2099' in body, 'Phasing out product without its end of sale')
    check('Marke:' not in body and 'Baureihe:' not in body and 'Deleted Brand' not in body and 'Serie Fremd' not in body, 'Deleted brand or foreign series shown')
    # An empty or misspelled website time zone does not break the product page.
    for zone in ['', 'Europe/Berln']:
        site.sql("UPDATE shop SET timezone = '%s' WHERE id = 1" % zone)
        status, body = public(site, '/pumps/pump-1')
        if status == 404:
            status, body = public(site, '/pump-1')
        check(status == 200 and 'Auslaufmodell, lieferbar bis 31.12.2099' in body, 'Product page fails with website time zone %r: %s' % (zone, status))
    site.sql("UPDATE shop SET timezone = 'Europe/Berlin' WHERE id = 1")
    status, body = public(site, '/chillers/chiller-9')
    if status == 404:
        status, body = public(site, '/chiller-9')
    product = next((data for data in (json.loads(m) for m in re.findall(r'<script type="application/ld\+json">(.*?)</script>', body, re.S)) if data.get('@type') == 'Product'), {})
    check(status == 200 and re.search(r'>\s*Auslaufmodell\s*<', body) and 'lieferbar bis' not in body, 'Past end of sale shown or phasing out notice missing: %s' % status)
    check(re.search(r'<h1>\s*Chiller 9 kW\s*</h1>', body) and product.get('name') == 'Chiller 9 kW', 'Blank shop title did not fall back to the title')
    check('Marke:' not in body and 'Baureihe:' not in body and 'Foreign Brand' not in body and 'Serie Inaktiv' not in body and 'brand' not in product
          and 'inactive-series.pdf' not in body, 'Foreign brand, inactive series or its download shown')
    # A maintained meta title and description are the page's search engine texts; heading and structured data keep the name.
    site.sql("UPDATE item SET metatitle = '  Chiller 9 kW & Zubehör   kaufen ', metadescription = 'Leise Kälte \"für\" Labore' WHERE id = 22")
    status, body = public(site, '/chillers/chiller-9')
    if status == 404:
        status, body = public(site, '/chiller-9')
    product = next((data for data in (json.loads(m) for m in re.findall(r'<script type="application/ld\+json">(.*?)</script>', body, re.S)) if data.get('@type') == 'Product'), {})
    title = re.search(r'<title>(.*?)</title>', body, re.S)
    metas = {name: re.search(r'<meta ' + name + r' content="([^"]*)"', body) for name in [r'name="description"', r'property="og:description"', r'property="og:title"']}
    check(status == 200 and title and title.group(1).startswith('Chiller 9 kW &amp; Zubehör kaufen') and metas['property="og:title"'] and metas['property="og:title"'].group(1).startswith('Chiller 9 kW &amp; Zubehör kaufen')
          and all(metas[name] and metas[name].group(1) == 'Leise Kälte &quot;für&quot; Labore' for name in [r'name="description"', r'property="og:description"']),
          'Meta title or description not used: %s %s' % (title.group(1) if title else None, {k: v.group(1) if v else None for k, v in metas.items()}))
    check(re.search(r'<h1>\s*Chiller 9 kW\s*</h1>', body) and product.get('name') == 'Chiller 9 kW' and product.get('description') != 'Leise Kälte "für" Labore',
          'Meta title or description replaced the heading or the structured data: %s' % product)
    site.sql("UPDATE item SET metatitle = '   ', metadescription = NULL WHERE id = 22")
    status, body = public(site, '/chillers/chiller-9')
    if status == 404:
        status, body = public(site, '/chiller-9')
    title = re.search(r'<title>(.*?)</title>', body, re.S)
    check(status == 200 and title and title.group(1).startswith('Chiller 9 kW') and 'kaufen' not in body, 'Blank meta title did not fall back to the name: %s' % (title.group(1) if title else None))
    # A special price applies only within its period, counted in the website's time zone with both days included; an invalid
    # one never applies. Product page, structured data, product list and feed agree on the same price.
    for start, end, special, applies in [(today, None, '1000', True), (None, today, '1000', True), (yesterday, yesterday, '1000', False),
                                         (tomorrow, None, '1000', False), (None, None, '-5', False)]:
        site.sql("UPDATE item SET specialprice = %s, specialpricefrom = %s, specialpriceuntil = %s WHERE id = 21"
                 % (special, "'%s'" % start if start else 'NULL', "'%s'" % end if end else 'NULL'))
        status, body = public(site, '/chiller-5')
        product = next((data for data in (json.loads(m) for m in re.findall(r'<script type="application/ld\+json">(.*?)</script>', body, re.S)) if data.get('@type') == 'Product'), {})
        visible = re.sub(r'<script\b.*?</script>', '', body, flags=re.S)
        entry = next((e for e in re.findall(r'<item>.*?</item>', public(site, '/products-de.xml')[1]) if 'CH-5' in e), '')
        card = re.search(re.escape('<strong>Kältemaschine 5 kW &lt;leise&gt;</strong>') + r'.*?dw-product-list__price">(.*?)</div>', public(site, '/chillers')[1], re.S)
        expected = 1000.0 if applies else 1234.5
        check(status == 200 and product.get('offers', {}).get('price') == expected and ('<g:price>%.2f EUR</g:price>' % expected) in entry
              and ('Sonderpreis' in visible) == applies and card and ('Sonderpreis' in card.group(1)) == applies,
              'Special price %s from %s until %s applied wrongly: %s' % (special, start, end, [product.get('offers'), re.findall(r'<g:price>.*?</g:price>', entry), card.group(1)[:300] if card else None]))
    site.sql("UPDATE item SET specialprice = NULL, specialpricefrom = NULL, specialpriceuntil = NULL WHERE id = 21")
    # Availability only for items with stock management: in stock today, on backorder with the date of a confirmed receipt,
    # otherwise out of stock; never quantities and never stock or receipts of another tenant. An item blocked for sale is out
    # of stock and stays listed; without stock management or without a price no availability is stated.
    later = (today + timedelta(days=3)).isoformat()
    site.sql(f"""INSERT INTO itemstock (id, itemid, warehouseid, quantity, clientid) VALUES (901, 21, 1, 3, 1), (902, 21, 1, 9, 2);
INSERT INTO stockplanning (id, type, itemid, warehouseid, quantity, planningdate, dateconfirmed, status, clientid) VALUES
  (901, 'incoming', 21, 1, 5, '{later}', 1, 'planned', 1), (902, 'incoming', 21, 1, 5, '{tomorrow}', 1, 'planned', 2);""")
    for setup, google, schema, date in [
            ('inventory = 0', None, None, None),
            ('inventory = 1', 'in_stock', 'InStock', None),
            ('inventory = 1', 'backorder', 'BackOrder', later),
            ('inventory = 1', 'out_of_stock', 'OutOfStock', None),
            ('inventory = 0, salesenabled = 0', 'out_of_stock', 'OutOfStock', None),
            ('inventory = 1, price = NULL', None, None, None)]:
        if google == 'backorder': site.sql('UPDATE itemstock SET deleted = 1 WHERE id = 901')
        if google == 'out_of_stock': site.sql('UPDATE stockplanning SET deleted = 1 WHERE id = 901')
        site.sql('UPDATE item SET %s WHERE id = 21' % setup)
        status, body = public(site, '/chiller-5')
        product = next((data for data in (json.loads(m) for m in re.findall(r'<script type="application/ld\+json">(.*?)</script>', body, re.S)) if data.get('@type') == 'Product'), {})
        offer = product.get('offers', {})
        entry = next((e for e in re.findall(r'<item>.*?</item>', public(site, '/products-de.xml')[1]) if 'CH-5' in e), '')
        expected = ('<g:availability>%s</g:availability>' % google if google else '') + ('<g:availability_date>%s</g:availability_date>' % date if date else '')
        check(status == 200 and entry and ''.join(re.findall(r'<g:availability(?:_date)?>.*?</g:availability(?:_date)?>', entry)) == expected
              and offer.get('availability') == ('https://schema.org/' + schema if schema else None) and offer.get('availabilityStarts') == date
              and ('price' in offer) == ('price = NULL' not in setup) and not re.search(r'quantity|stock_quantity|<g:quantity', entry + json.dumps(offer)),
              'Availability with %s wrong: %s %s' % (setup, re.findall(r'<g:(?:price|availability[a-z_]*)>.*?</g:', entry), offer))
        site.sql('UPDATE item SET inventory = 0, salesenabled = NULL, price = 1234.5 WHERE id = 21')
    site.sql('DELETE FROM itemstock WHERE id IN (901, 902); DELETE FROM stockplanning WHERE id IN (901, 902)')
    # Names are text: escaped on the page, plain in the structured data.
    status, body = public(site, '/chillers/chiller-manual')
    if status == 404:
        status, body = public(site, '/chiller-manual')
    product = next((data for data in (json.loads(m) for m in re.findall(r'<script type="application/ld\+json">(.*?)</script>', body, re.S)) if data.get('@type') == 'Product'), {})
    visible = re.sub(r'<script\b.*?</script>', '', body, flags=re.S)
    check(status == 200 and 'Marke: Pump &lt;Brand&gt; &amp; Co' in visible and '<Brand>' not in visible and product.get('brand', {}).get('name') == 'Pump <Brand> & Co',
          'Brand name not escaped or altered: %s %s' % (status, product))

    # The product list claims no delivery time or stock either.
    status, body = public(site, '/chillers')
    # The list shows the shop title; the title stays internal.
    check(status == 200 and '<strong>Kältemaschine 5 kW &lt;leise&gt;</strong>' in body and 'Chiller 5 kW' not in body and 'Lieferzeit' not in body and 'Auf Lager' not in body, 'Category list invents availability: %s' % status)
    # The category's own downloads follow the same rules: published, in the website's language and valid today.
    section = re.search(r'<section id="downloads">.*?</section>', body, re.S)
    listed = re.findall(r'/media/downloads/([^"]+)" target="_blank" rel="noopener">\s*([^<]*?)\s*</a>', section.group(0)) if section else []
    check(listed == [('shared.pdf', 'Kategorie-Kopie'), ('category-guide.pdf', 'Kategorie-Leitfaden')], 'Category page downloads wrong: %s' % listed)
    # Without a valid tax rate: no net price passed off as gross, no special price, no offer for search engines, only on request.
    cards = {title: re.search(re.escape('<strong>%s</strong>' % title) + r'.*?dw-product-list__price">(.*?)</div>', body, re.S).group(1) for title in ['Chiller untaxed', 'Chiller foreign tax', 'Kältemaschine 5 kW &lt;leise&gt;']}
    for title in ['Chiller untaxed', 'Chiller foreign tax']:
        check('Auf Anfrage' in cards[title] and 'inkl.' not in cards[title] and '500,00' not in cards[title] and '450,00' not in cards[title] and '600,00' not in cards[title],
              'List shows a price without tax rate: %s' % cards[title][:600])
    named = cards['Kältemaschine 5 kW &lt;leise&gt;']
    check('1.234,50' in named and 'Auf Anfrage' not in named, 'Explicit 0 %% rate lost its price in the list: %s' % named[:600])
    for slug, sku in [('chiller-untaxed', 'CH-NT'), ('chiller-foreign-tax', 'CH-FT')]:
        status, body = public(site, '/chillers/' + slug)
        if status == 404:
            status, body = public(site, '/' + slug)
        product = next((data for data in (json.loads(m) for m in re.findall(r'<script type="application/ld\+json">(.*?)</script>', body, re.S)) if data.get('@type') == 'Product'), {})
        visible = re.sub(r'<script\b.*?</script>', '', body, flags=re.S)
        check(status == 200 and product.get('sku') == sku and 'offers' not in product, 'Product without tax rate has a structured offer: %s %s' % (status, product))
        check('Auf Anfrage' in visible and 'inkl.' not in visible and 'Sonderpreis' not in visible and 'add-to-cart' not in visible, 'Product page without tax rate shows a price or cart button: %s' % slug)

    # The feed reads its items, images and public paths in batches (VM-198): thirty more listed items ask no further query.
    def feed_queries():
        site.sql("SET GLOBAL log_output = 'TABLE'; TRUNCATE mysql.general_log; SET GLOBAL general_log = 1;")
        status, body = public(site, '/products-de.xml')
        site.sql('SET GLOBAL general_log = 0;')
        return status, body, int(site.value("SELECT COUNT(*) FROM mysql.general_log WHERE command_type = 'Query'"))
    status, before, queries = feed_queries()
    site.sql('\n'.join([
        'INSERT INTO item (id, catid, shopid, shopcatid, title, sku, price, currency, taxid, shopenabled, lifecycle, archivepublic, clientid) VALUES '
        + ', '.join("(%d, 0, 1, 11, 'Bulk %d', 'BULK-%d', 100, 'EUR', 1, 1, 'active', 0, 1)" % (i, i, i) for i in range(901, 931)) + ';',
        'INSERT INTO slug (shopid, parentid, module, controller, entityid, slug, clientid, deleted) VALUES '
        + ', '.join("(1, 11, 'shops', 'item', %d, 'bulk-%d', 1, 0)" % (i, i) for i in range(901, 931)) + ';',
        'INSERT INTO media (parentid, module, controller, type, title, url, ordering, clientid) VALUES '
        + ', '.join("(%d, 'items', 'item', 'image', '', 'chiller.png', 1, 1)" % i for i in range(901, 931)) + ';']))
    status, after, more = feed_queries()
    check(status == 200 and after.count('<item>') == before.count('<item>') + 30 and '<g:id>BULK-930</g:id>' in after,
          'Bulk items missing from the feed: %s %d %d' % (status, before.count('<item>'), after.count('<item>')))
    check(more == queries, 'Feed asks queries per item: %d queries before, %d with thirty more items' % (queries, more))
    check(not site.errors(), 'PHP errors: %s' % site.errors()[:5])
    print('PASS: %d product feed checks' % checks)
finally:
    site.close()
