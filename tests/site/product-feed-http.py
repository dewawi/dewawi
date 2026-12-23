"""Product feed (/products-de.xml) and product structured data through the real front controller.

Run with: python3 -B tests/site/product-feed-http.py (temporary MariaDB, loopback PHP server, synthetic data only).
Both carry only values the item really has: no assumed stock, quantity, condition or shipping costs, the website name is
no brand and the manufacturer no brand of its own; a price only with amount and currency, formatted with two decimals.
The product list states no delivery time either."""
import json
import re
import sys
from pathlib import Path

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
try:
    image = site.work / 'm' / 'media' / 'images' / 'chiller.png'
    image.parent.mkdir(parents=True, exist_ok=True)
    image.write_bytes(PNG)
    # Item downloads live in downloads/, category downloads in the legacy download/ folder of the tenant.
    shard = site.work / 'm' / 'media' / '1' / '0' / '1'
    for folder, name in [('downloads', 'datasheet.pdf'), ('downloads', 'legacy-file.pdf'), ('downloads', 'shared.pdf'), ('downloads', 'foreign.pdf'),
                         ('downloads', 'hidden.pdf'), ('downloads', 'script.pdf'), ('downloads', 'untitled.pdf'), ('download', 'category-guide.pdf'), ('download', 'shared.pdf')]:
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
  (1, 0, 'shops', 'item', 25, 'chiller-archived', 1, 0), (1, 0, 'shops', 'item', 26, 'chiller-offline', 1, 0);
INSERT INTO category (id, parentid, shopid, title, type, clientid, activated) VALUES (11, 0, 1, 'Chillers', 'shop', 1, 1), (12, 0, 1, 'Pumps', 'shop', 1, 1);
INSERT INTO manufacturer (id, name, clientid) VALUES (5, 'Fixture Maker', 1);
INSERT INTO item (id, catid, shopid, shopcatid, title, sku, price, currency, manufacturerid, shopenabled, clientid) VALUES
  (21, 0, 1, 11, 'Chiller 5 kW', 'CH-5', 1234.5, 'EUR', 5, 1, 1), (22, 0, 1, 11, 'Chiller 9 kW', 'CH-9', 0, 'EUR', 5, 1, 1),
  (23, 0, 1, 11, 'Chiller manual', 'CH-M', 10, 'EUR', 5, 1, 1), (24, 0, 1, 12, 'Pump 1', 'PU-1', 10, 'EUR', 5, 1, 1),
  (26, 0, 1, 11, 'Chiller offline', 'CH-OFF', 10, 'EUR', 5, 0, 1);
INSERT INTO item (id, catid, shopid, shopcatid, title, sku, price, currency, manufacturerid, shopenabled, lifecycle, clientid) VALUES
  (25, 0, 1, 11, 'Chiller archived', 'CH-ARC', 10, 'EUR', 5, 1, 'archived', 1);
INSERT INTO media (parentid, module, controller, type, title, url, ordering, clientid) VALUES
  (21, 'items', 'item', 'image', '', 'chiller.png', 1, 1), (22, 'items', 'item', 'image', '', 'chiller.png', 1, 1),
  (21, 'items', 'item', 'download', 'Datenblatt', 'datasheet.pdf', 1, 1), (21, 'items', 'item', 'download', '  ', 'untitled.pdf', 2, 1), (21, 'items', 'item', 'file', 'Alt', 'legacy-file.pdf', 2, 1),
  (21, 'items', 'item', 'download', 'Fehlt', 'missing.pdf', 3, 1), (21, 'items', 'item', 'download', 'Gemeinsam', 'shared.pdf', 4, 1),
  (21, 'items', 'item', 'download', 'Fremd', 'foreign.pdf', 5, 2), (21, 'items', 'item', 'download', 'Geheim', '../../files/library/secret.pdf', 6, 1),
  (21, 'items', 'item', 'download', 'Pfad', '/etc/passwd', 7, 1), (21, 'items', 'item', 'download', 'Skript', 'javascript:alert(1)', 8, 1),
  (21, 'items', 'item', 'download', '<script>alert(1)</script>', 'script.pdf', 9, 1),
  (25, 'items', 'item', 'download', 'Archiviert', 'hidden.pdf', 1, 1), (26, 'items', 'item', 'download', 'Offline', 'hidden.pdf', 1, 1),
  (11, 'shops', 'category', 'download', 'Kategorie-Kopie', 'shared.pdf', 1, 1), (11, 'shops', 'category', 'download', 'Kategorie-Leitfaden', 'category-guide.pdf', 2, 1),
  (23, 'items', 'item', 'download', 'Handbuch', 'datasheet.pdf', 1, 1), (24, 'items', 'item', 'image', '', 'chiller.png', 1, 1);
""")

    status, feed = public(site, '/products-de.xml')
    items = re.findall(r'<item>.*?</item>', feed)
    check(status == 200 and sorted(re.findall(r'<g:id>(.*?)</g:id>', feed)) == ['CH-5', 'CH-9', 'PU-1'], 'Feed without exactly the pictured products: %s %s' % (status, feed[:500]))
    for tag in ['g:availability', 'g:quantity', 'g:brand', 'g:condition', 'g:shipping', 'Fixture Maker']:
        check(tag not in feed, 'Feed invents or adds %s: %s' % (tag, feed[:800]))
    priced = next(entry for entry in items if 'CH-5' in entry)
    unpriced = next(entry for entry in items if 'CH-9' in entry)
    check('<g:price>1234.50 EUR</g:price>' in priced, 'Price missing or unformatted: %s' % priced)
    check('<g:price>' not in unpriced, 'Price offered for an item without price: %s' % unpriced)
    check('<g:image_link>' in priced and '/media/images/chiller.png' in priced, 'Product picture missing: %s' % priced)
    # Downloads are no pictures: no image link for them, and an item with only a download is no feed product.
    check('.pdf' not in feed and 'additional_image_link' not in priced and 'CH-M' not in feed, 'Downloads listed as feed pictures: %s' % feed[:1500])

    status, body = public(site, '/chillers/chiller-5')
    if status == 404:
        status, body = public(site, '/chiller-5')
    blocks = [json.loads(match) for match in re.findall(r'<script type="application/ld\+json">(.*?)</script>', body, re.S)]
    product = next((data for data in blocks if data.get('@type') == 'Product'), None)
    check(status == 200 and product and product.get('sku') == 'CH-5', 'Product data missing: %s %s' % (status, blocks))
    check('brand' not in product, 'Manufacturer given as brand: %s' % product)
    # The item's own downloads first, then the category's; each file once, only files that are really served.
    section = re.search(r'<section id="downloads".*?</section>', body, re.S)
    links = re.findall(r'<a href="([^"]+)" target="_blank" rel="noopener">\s*([^<]*?)</a>', section.group(0)) if section else []
    check([(href.rsplit('/media/', 1)[-1], text) for href, text in links] == [('downloads/datasheet.pdf', 'Datenblatt'), ('downloads/untitled.pdf', 'untitled.pdf'),
          ('downloads/shared.pdf', 'Gemeinsam'), ('downloads/script.pdf', '&lt;script&gt;alert(1)&lt;/script&gt;'), ('downloads/category-guide.pdf', 'Kategorie-Leitfaden')],
          'Item page downloads wrong: %s' % links)
    check('<script>alert(1)' not in body and 'secret.pdf' not in body and 'passwd' not in body and 'javascript:' not in body and 'foreign.pdf' not in body and 'legacy-file.pdf' not in body,
          'Unsafe, private, foreign or unpublished legacy file reached the page')
    check(public(site, '/media/downloads/../../files/library/secret.pdf')[0] != 200 and 'private' not in public(site, '/media/downloads/..%2F..%2Ffiles/library/secret.pdf')[1],
          'Private library file reachable through the public download path')
    for path in ['/chillers/chiller-archived', '/chiller-archived', '/chillers/chiller-offline', '/chiller-offline']:
        status, hidden = public(site, path)
        check(status == 404 and 'hidden.pdf' not in hidden, 'Hidden product page or its download shown: %s %s' % (path, status))
    for href, _ in links:
        check(public(site, href.split(str(site.port), 1)[-1])[0] == 200, 'Listed download is not served: %s' % href)
    status, body = public(site, '/pumps/pump-1')
    if status == 404:
        status, body = public(site, '/pump-1')
    check(status == 200 and 'Pump 1' in body and 'id="downloads"' not in body, 'Download section shown without downloads: %s' % status)

    # The product list claims no delivery time or stock either.
    status, body = public(site, '/chillers')
    check(status == 200 and 'Chiller 5 kW' in body and 'Lieferzeit' not in body and 'Auf Lager' not in body, 'Category list invents availability: %s' % status)

    check(not site.errors(), 'PHP errors: %s' % site.errors()[:5])
    print('PASS: %d product feed checks' % checks)
finally:
    site.close()
