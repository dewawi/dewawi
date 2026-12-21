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
    site.sql(f"""
INSERT INTO shop (id, title, url, language, timezone, theme, analytics, contactenabled, catalogenabled, inquiryenabled, clientid, activated, indexable) VALUES
  (1, 'Fixture site', 'http://localhost:{site.port}', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 0, 1, 1, 1);
INSERT INTO page (id, shopid, parentid, type, title, content, ordering, clientid, activated) VALUES (1, 1, 0, 'home', 'Start', '<p>Start</p>', 1, 1, 1);
INSERT INTO slug (shopid, parentid, module, controller, entityid, slug, clientid, deleted) VALUES
  (1, 0, 'shops', 'category', 11, 'chillers', 1, 0), (1, 0, 'shops', 'item', 21, 'chiller-5', 1, 0), (1, 0, 'shops', 'item', 22, 'chiller-9', 1, 0);
INSERT INTO category (id, parentid, shopid, title, type, clientid, activated) VALUES (11, 0, 1, 'Chillers', 'shop', 1, 1);
INSERT INTO manufacturer (id, name, clientid) VALUES (5, 'Fixture Maker', 1);
INSERT INTO item (id, catid, shopid, shopcatid, title, sku, price, currency, manufacturerid, shopenabled, clientid) VALUES
  (21, 0, 1, 11, 'Chiller 5 kW', 'CH-5', 1234.5, 'EUR', 5, 1, 1), (22, 0, 1, 11, 'Chiller 9 kW', 'CH-9', 0, 'EUR', 5, 1, 1);
INSERT INTO media (parentid, module, controller, type, title, url, ordering, clientid) VALUES
  (21, 'items', 'item', 'image', '', 'chiller.png', 1, 1), (22, 'items', 'item', 'image', '', 'chiller.png', 1, 1);
""")

    status, feed = public(site, '/products-de.xml')
    items = re.findall(r'<item>.*?</item>', feed)
    check(status == 200 and len(items) == 2, 'Feed without both products: %s %s' % (status, feed[:500]))
    for tag in ['g:availability', 'g:quantity', 'g:brand', 'g:condition', 'g:shipping', 'Fixture Maker']:
        check(tag not in feed, 'Feed invents or adds %s: %s' % (tag, feed[:800]))
    priced = next(entry for entry in items if 'CH-5' in entry)
    unpriced = next(entry for entry in items if 'CH-9' in entry)
    check('<g:price>1234.50 EUR</g:price>' in priced, 'Price missing or unformatted: %s' % priced)
    check('<g:price>' not in unpriced, 'Price offered for an item without price: %s' % unpriced)
    check('<g:image_link>' in priced and '/media/images/chiller.png' in priced, 'Product picture missing: %s' % priced)

    status, body = public(site, '/chillers/chiller-5')
    if status == 404:
        status, body = public(site, '/chiller-5')
    blocks = [json.loads(match) for match in re.findall(r'<script type="application/ld\+json">(.*?)</script>', body, re.S)]
    product = next((data for data in blocks if data.get('@type') == 'Product'), None)
    check(status == 200 and product and product.get('sku') == 'CH-5', 'Product data missing: %s %s' % (status, blocks))
    check('brand' not in product, 'Manufacturer given as brand: %s' % product)

    # The product list claims no delivery time or stock either.
    status, body = public(site, '/chillers')
    check(status == 200 and 'Chiller 5 kW' in body and 'Lieferzeit' not in body and 'Auf Lager' not in body, 'Category list invents availability: %s' % status)

    check(not site.errors(), 'PHP errors: %s' % site.errors()[:5])
    print('PASS: %d product feed checks' % checks)
finally:
    site.close()
