"""Archive pages of products no longer sold (Z-01 T8a), through the real front controller and the item form.

Run with: python3 -B tests/shops/item-archive-http.py (temporary MariaDB, loopback PHP server, synthetic data only).
A discontinued or archived item still assigned to its website keeps its address as archive page only when released for
it (item.archivepublic): description, data sheet, downloads and contact, without price, cart, offer or product
selection, and never in category lists, search, sitemap or feed. Without the release, or no longer assigned, the
address is gone (410); hidden, deleted, unfinished and foreign items stay not found (404). The flag never changes a
product on sale, and each variant decides with its own status and flag. Confirmed successors on sale on the same
website are linked from the archive and gone pages (Z-01 T8b); without an archive page the address leads permanently
(301) to its successor when there is exactly one confirmed successor and it is on sale there."""
import json
import re
import sys
import urllib.error
import urllib.request
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
from site_fixture import Client, Site, public  # noqa: E402

PNG = bytes.fromhex('89504e470d0a1a0a0000000d4948445200000001000000010806000000'
                    '1f15c4890000000d49444154789c6360000002000154a24f5d0000000049454e44ae426082')
checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def location(site, path):
    """Status and Location header of a public request, without following a redirect."""
    try:
        with urllib.request.build_opener(NoRedirect).open(site.public + path, timeout=30) as response:
            return response.status, None
    except urllib.error.HTTPError as error:
        return error.code, error.headers.get('Location')


def structured(body):
    return [json.loads(match) for match in re.findall(r'<script type="application/ld\+json">(.*?)</script>', body, re.S)]


site = Site()
try:
    image = site.work / 'm' / 'media' / 'images' / 'archive.png'
    image.parent.mkdir(parents=True, exist_ok=True)
    image.write_bytes(PNG)
    shard = site.work / 'm' / 'media' / '1' / '0' / '1'
    for folder, name in [('downloads', 'archive-sheet.pdf'), ('download', 'category-guide.pdf'), ('downloads', 'series-sheet.pdf'), ('downloads', 'inactive-series.pdf')]:
        (shard / folder).mkdir(parents=True, exist_ok=True)
        (shard / folder / name).write_bytes(b'%PDF-1.4\nfixture\n%%EOF\n')
    site.sql(f"""
INSERT INTO shop (id, title, url, language, timezone, theme, analytics, contactenabled, catalogenabled, checkoutenabled, inquiryenabled, clientid, activated, indexable) VALUES
  (1, 'Fixture site', 'http://localhost:{site.port}', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 1, 1, 1, 1, 1),
  (2, 'Foreign site', 'http://foreign.invalid', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 1, 1, 2, 1, 1);
INSERT INTO page (id, shopid, parentid, type, title, content, ordering, clientid, activated) VALUES (1, 1, 0, 'home', 'Start', '<p>Start</p>', 1, 1, 1);
INSERT INTO category (id, parentid, shopid, title, type, clientid, activated) VALUES
  (11, 0, 1, 'Kältemaschinen', 'shop', 1, 1), (12, 0, 1, 'Altbestand', 'shop', 1, 0), (13, 0, 2, 'Fremd', 'shop', 2, 1),
  (14, 0, 0, 'Baureihe K', 'series', 1, 1), (15, 0, 0, 'Baureihe Alt', 'series', 1, 0);
INSERT INTO slug (shopid, parentid, module, controller, entityid, slug, clientid, deleted) VALUES
  (1, 0, 'shops', 'category', 11, 'chillers', 1, 0), (1, 0, 'shops', 'category', 12, 'legacy', 1, 0),
  (1, 11, 'shops', 'item', 41, 'archive-41', 1, 0), (1, 11, 'shops', 'item', 42, 'gone-42', 1, 0), (1, 11, 'shops', 'item', 43, 'sale-43', 1, 0),
  (1, 11, 'shops', 'item', 44, 'unassigned-44', 1, 0), (1, 12, 'shops', 'item', 45, 'legacy-45', 1, 0), (1, 11, 'shops', 'item', 46, 'variant-46', 1, 0),
  (1, 11, 'shops', 'item', 47, 'variant-47', 1, 0), (1, 11, 'shops', 'item', 48, 'foreign-48', 1, 0), (2, 13, 'shops', 'item', 49, 'foreign-49', 2, 0),
  (1, 11, 'shops', 'item', 50, 'deleted-50', 1, 0), (1, 11, 'shops', 'item', 51, 'draft-51', 1, 0), (1, 11, 'shops', 'item', 52, 'hidden-52', 1, 0),
  (1, 11, 'shops', 'item', 53, 'sale-43', 1, 0), (1, 11, 'shops', 'item', 54, 'gone-42', 1, 0);
INSERT INTO item (id, parentid, catid, shopid, shopcatid, title, sku, price, currency, taxid, shopenabled, lifecycle, discontinuedate, archivepublic, deleted, clientid) VALUES
  (41, 0, 0, 1, 11, 'Kältemaschine K41', 'AR-41', 999, 'EUR', 1, 1, 'discontinued', '2020-03-31', 1, 0, 1),
  (42, 0, 0, 1, 11, 'Kältemaschine K42', 'AR-42', 999, 'EUR', 1, 1, 'discontinued', NULL, 0, 0, 1),
  (43, 0, 0, 1, 11, 'Kältemaschine K43', 'AR-43', 777, 'EUR', 1, 1, 'active', NULL, 1, 0, 1),
  (44, 0, 0, 1, 11, 'Kältemaschine K44', 'AR-44', 999, 'EUR', 1, 0, 'archived', NULL, 1, 0, 1),
  (45, 0, 0, 1, 12, 'Kältemaschine K45', 'AR-45', 999, 'EUR', 1, 1, 'archived', '2099-12-31', 1, 0, 1),
  (46, 43, 0, 1, 11, 'Variante K46', 'AR-46', 999, 'EUR', 1, 1, 'discontinued', NULL, 1, 0, 1),
  (47, 43, 0, 1, 11, 'Variante K47', 'AR-47', 999, 'EUR', 1, 1, 'discontinued', NULL, 0, 0, 1),
  (48, 0, 0, 1, 11, 'Fremde Maschine K48', 'AR-48', 999, 'EUR', 1, 1, 'discontinued', NULL, 1, 0, 2),
  (49, 0, 0, 2, 13, 'Fremde Maschine K49', 'AR-49', 999, 'EUR', 1, 1, 'discontinued', NULL, 1, 0, 2),
  (50, 0, 0, 1, 11, 'Gelöschte Maschine K50', 'AR-50', 999, 'EUR', 1, 1, 'discontinued', NULL, 1, 1, 1),
  (51, 0, 0, 1, 11, 'Entwurf K51', 'AR-51', 999, 'EUR', 1, 1, 'in_development', NULL, 1, 0, 1),
  (52, 0, 0, 1, 11, 'Ausgeblendet K52', 'AR-52', 999, 'EUR', 1, 0, 'active', NULL, 1, 0, 1),
  (53, 0, 0, 1, 11, 'Doppelte Adresse K53', 'AR-53', 999, 'EUR', 1, 1, 'discontinued', NULL, 1, 0, 1),
  (54, 0, 0, 1, 11, 'Doppelte Adresse K54', 'AR-54', 999, 'EUR', 1, 1, 'discontinued', NULL, 0, 0, 1);
UPDATE item SET shopdescription = '<p>Leise Kältemaschine für Serverräume</p>' WHERE id = 41;
UPDATE item SET seriesid = 15 WHERE id = 41;
UPDATE item SET seriesid = 14 WHERE id = 45;
INSERT INTO media (parentid, module, controller, type, title, url, ordering, clientid) VALUES
  (41, 'items', 'item', 'image', '', 'archive.png', 1, 1), (41, 'items', 'item', 'download', 'Datenblatt K41', 'archive-sheet.pdf', 1, 1),
  (45, 'items', 'item', 'download', 'Datenblatt K45', 'archive-sheet.pdf', 1, 1),
  (11, 'shops', 'category', 'download', 'Leitfaden Kälte', 'category-guide.pdf', 1, 1), (12, 'shops', 'category', 'download', 'Leitfaden Alt', 'category-guide.pdf', 1, 1),
  (14, 'shops', 'category', 'download', 'Prospekt Baureihe K', 'series-sheet.pdf', 1, 1), (15, 'shops', 'category', 'download', 'Prospekt Baureihe Alt', 'inactive-series.pdf', 1, 1);
INSERT INTO itematrset (id, parentid, title, ordering, clientid) VALUES (61, 41, 'Technik', 1, 1);
INSERT INTO itematr (parentid, itemid, atrsetid, title, description, ordering, clientid) VALUES (41, 41, 61, 'Kälteleistung', '5 kW', 1, 1);
""")

    # The released archive page: same address, data sheet and downloads, contact, no price, cart, offer or selection.
    status, body = public(site, '/chillers/archive-41')
    visible = re.sub(r'<script\b.*?</script>', '', body, flags=re.S)
    check(status == 200 and 'Kältemaschine K41' in body and 'Leise Kältemaschine für Serverräume' in body, 'Archive page missing: %s' % status)
    check('Dieses Produkt ist seit 31.03.2020 nicht mehr lieferbar.' in visible, 'End of sale notice missing on the archive page')
    check('999,00' not in visible and 'Listenpreis' not in visible and 'inkl.' not in visible and 'add-to-cart' not in visible and 'data-albis' not in visible,
          'Archive page shows a price, cart or leasing')
    check('dw-selection-entry' not in visible, 'Archive page leads to the product selection')
    check('Kälteleistung' in visible and '5 kW' in visible, 'Data sheet missing on the archive page')
    check('/media/downloads/archive-sheet.pdf' in body and 'Leitfaden Kälte' in body, 'Downloads of the item or its active category missing')
    check('inactive-series.pdf' not in body, 'Download of an inactive series shown on the archive page')
    check(public(site, '/media/downloads/archive-sheet.pdf')[0] == 200, 'Archive download not served')
    check('data-show-section="inquiry"' in body and 'id="inquiry"' in body, 'Archive page lacks the contact path')
    product = next((data for data in structured(body) if data.get('@type') == 'Product'), {})
    check(product.get('sku') == 'AR-41' and 'offers' not in product, 'Archive page offers the product to search engines: %s' % product)
    # Search engines treat the archive page like a product page of the website: same robots rule, canonical at its own address.
    sale = public(site, '/chillers/sale-43')[1]
    robots = lambda page: re.findall(r'<meta name="robots" content="([^"]*)"', page)
    canonical = lambda page: [re.search(r'href="([^"]+)"', link).group(1).rsplit('/', 1)[-1] for link in re.findall(r'<link\b[^>]*rel="canonical"[^>]*>', page)]
    check(robots(body) == robots(sale) and canonical(body) == [name.replace('sale-43', 'archive-41') for name in canonical(sale)],
          'Archive page indexed unlike a product page: %s %s / %s %s' % (robots(body), canonical(body), robots(sale), canonical(sale)))
    check('ITEMS_' not in body and 'SHOPS_' not in body, 'Raw translation key on the archive page')

    # An archive page under a deactivated category: reachable, without category path or category files; no future end date.
    status, body = public(site, '/legacy/legacy-45')
    visible = re.sub(r'<script\b.*?</script>', '', body, flags=re.S)
    check(status == 200 and 'Kältemaschine K45' in body and 'Dieses Produkt ist nicht mehr lieferbar.' in visible and '2099' not in visible,
          'Archive page under a deactivated category wrong: %s' % status)
    crumbs = re.search(r'<ol class="breadcrumb.*?</ol>', body, re.S)
    check(crumbs and 'Altbestand' not in crumbs.group(0) and 'Kältemaschine K45' in crumbs.group(0) and '>item<' not in crumbs.group(0),
          'Breadcrumbs of an archive page without category: %s' % (crumbs.group(0) if crumbs else None))
    check('Datenblatt K45' in body and 'Leitfaden Alt' not in body, 'Category files of a deactivated category shown')
    downloads = re.findall(r'/media/downloads/([^"]+)"', re.search(r'<section id="downloads".*?</section>', body, re.S).group(0))
    check(downloads == ['archive-sheet.pdf', 'series-sheet.pdf'], 'Archive page without category lacks the series download after the item\'s: %s' % downloads)

    # Gone: ended without release, released but no longer assigned, and each variant on its own.
    check(public(site, '/chillers/gone-42')[0] == 404, 'Two ended products at one address not ambiguous')
    site.sql('DELETE FROM slug WHERE entityid = 54')
    for path in ['/chillers/gone-42', '/chillers/unassigned-44', '/chillers/variant-47']:
        status, body = public(site, path)
        check(status == 410 and 'noindex' in body, 'Ended product without archive page not gone: %s %s' % (path, status))
        check('AR-4' not in body and '999,00' not in body and 'Kältemaschine K' not in body and 'Variante' not in body, 'Gone page shows product data: %s' % path)
    status, body = public(site, '/chillers/variant-46')
    check(status == 200 and 'Variante K46' in body and 'add-to-cart' not in body, 'Released variant without its archive page: %s' % status)
    # The flag never changes a product on sale: price and cart stay, no archive notice. An ended product at the same
    # address never hides the product on sale; two ended products at one address stay ambiguous (not found).
    status, body = public(site, '/chillers/sale-43')
    check(status == 200 and 'K53' not in body and '777,00' in body and 'add-to-cart' in body and 'nicht mehr lieferbar' not in body, 'Product on sale changed by the archive flag: %s' % status)
    # An explicit sales block keeps the product page with its price and inquiry, only without the cart button.
    site.sql("UPDATE item SET salesenabled = 0 WHERE id = 43")
    status, body = public(site, '/chillers/sale-43')
    check(status == 200 and '777,00' in body and 'add-to-cart' not in body, 'Product blocked for sale still orderable: %s' % status)
    site.sql("UPDATE item SET salesenabled = 1 WHERE id = 43")
    status, body = public(site, '/chillers/sale-43')
    check(status == 200 and 'add-to-cart' in body, 'Product explicitly allowed for sale not orderable: %s' % status)
    site.sql("UPDATE item SET salesenabled = NULL WHERE id = 43")
    # Not found: foreign tenant (own slug row or another website), deleted, unfinished, hidden and wrong paths.
    for path in ['/chillers/foreign-48', '/foreign-49', '/chillers/deleted-50', '/chillers/draft-51', '/chillers/hidden-52', '/archive-41', '/legacy/archive-41']:
        status, body = public(site, path)
        check(status == 404 and 'Maschine K' not in body and 'Entwurf' not in body and 'Ausgeblendet' not in body, 'Item exposed or gone instead of not found: %s %s' % (path, status))
    check(public(site, '/product/48')[0] == 404 and public(site, '/product/49')[0] == 404, 'Foreign item reachable by its id')
    check(public(site, '/product/41')[0] == 200 and public(site, '/product/42')[0] == 410, 'Item id route differs from the address')

    # Never listed: category list, search, sitemap and feed only know the product on sale.
    status, body = public(site, '/chillers')
    check(status == 200 and 'Kältemaschine K43' in body and 'K41' not in body and 'K42' not in body and 'K46' not in body, 'Category list shows an ended product')
    status, body = public(site, '/search?q=K%C3%A4ltemaschine')
    check(status == 200 and 'K41' not in body and 'K45' not in body, 'Search finds an archive page: %s' % status)
    status, body = public(site, '/sitemap.xml')
    check(status == 200 and 'sale-43' in body and 'archive-41' not in body and 'legacy-45' not in body and 'variant-46' not in body, 'Sitemap lists an archive page')
    status, body = public(site, '/products-de.xml')
    check(status == 200 and 'AR-41' not in body and 'AR-46' not in body, 'Feed lists an archive product')

    # Successors (T8b): only confirmed successors that apply today and are on sale on this website, of the own tenant.
    site.sql("""
INSERT INTO slug (shopid, parentid, module, controller, entityid, slug, clientid, deleted) VALUES
  (1, 11, 'shops', 'item', 55, 'successor-55', 1, 0), (1, 11, 'shops', 'item', 56, 'successor-56', 1, 0), (1, 11, 'shops', 'item', 57, 'redirect-57', 1, 0),
  (1, 11, 'shops', 'item', 58, 'two-58', 1, 0), (1, 11, 'shops', 'item', 59, 'unconfirmed-59', 1, 0), (1, 11, 'shops', 'item', 60, 'hidden-60', 1, 0),
  (1, 11, 'shops', 'item', 61, 'mixed-61', 1, 0), (1, 11, 'shops', 'item', 62, 'foreign-62', 1, 0);
INSERT INTO item (id, parentid, catid, shopid, shopcatid, title, sku, price, currency, taxid, shopenabled, lifecycle, archivepublic, deleted, clientid) VALUES
  (55, 0, 0, 1, 11, 'Nachfolger K55', 'AR-55', 555, 'EUR', 1, 1, 'active', 0, 0, 1),
  (56, 0, 0, 1, 11, 'Nachfolger K56', 'AR-56', 556, 'EUR', 1, 1, 'phasing_out', 0, 0, 1),
  (57, 0, 0, 1, 11, 'Vorgänger K57', 'AR-57', 999, 'EUR', 1, 1, 'discontinued', 0, 0, 1),
  (58, 0, 0, 1, 11, 'Vorgänger K58', 'AR-58', 999, 'EUR', 1, 1, 'archived', 0, 0, 1),
  (59, 0, 0, 1, 11, 'Vorgänger K59', 'AR-59', 999, 'EUR', 1, 1, 'discontinued', 0, 0, 1),
  (60, 0, 0, 1, 11, 'Vorgänger K60', 'AR-60', 999, 'EUR', 1, 1, 'discontinued', 0, 0, 1),
  (61, 0, 0, 1, 11, 'Vorgänger K61', 'AR-61', 999, 'EUR', 1, 1, 'discontinued', 0, 0, 1),
  (62, 0, 0, 1, 11, 'Vorgänger K62', 'AR-62', 999, 'EUR', 1, 1, 'discontinued', 0, 0, 1);
INSERT INTO itemrelation (clientid, itemid, relateditemid, type, approved, validfrom, validuntil, created) VALUES
  (1, 41, 56, 'successor', 1, NULL, NULL, NOW()),
  (1, 57, 55, 'successor', 1, CURDATE(), NULL, NOW()),
  (1, 58, 56, 'successor', 1, NULL, NULL, NOW()), (1, 58, 55, 'successor', 1, NULL, NULL, NOW()),
  (1, 59, 55, 'successor', 0, NULL, NULL, NOW()), (1, 59, 56, 'alternative', 1, NULL, NULL, NOW()), (1, 59, 43, 'replacement', 1, NULL, NULL, NOW()),
  (1, 59, 56, 'successor', 1, NULL, DATE_SUB(CURDATE(), INTERVAL 1 DAY), NOW()), (1, 59, 43, 'successor', 1, DATE_ADD(CURDATE(), INTERVAL 1 DAY), NULL, NOW()),
  (1, 60, 52, 'successor', 1, NULL, NULL, NOW()),
  (1, 61, 52, 'successor', 1, NULL, NULL, NOW()), (1, 61, 55, 'successor', 1, NULL, NULL, NOW()),
  (2, 62, 55, 'successor', 1, NULL, NULL, NOW()), (1, 62, 49, 'successor', 1, NULL, NULL, NOW());
UPDATE itemrelation SET ordering = 1 WHERE itemid = 58 AND relateditemid = 56;
UPDATE itemrelation SET ordering = 2 WHERE itemid = 58 AND relateditemid = 55;
""")
    successor55 = 'href="/chillers/successor-55">Nachfolger K55</a>'
    successor56 = 'href="/chillers/successor-56">Nachfolger K56</a>'
    # The archive page keeps its address and links its successor, even a single one.
    status, body = public(site, '/chillers/archive-41')
    check(status == 200 and 'nicht mehr lieferbar' in body and 'Nachfolgeprodukt:' in body and successor56 in body, 'Archive page without its successor: %s' % status)
    check(location(site, '/chillers/archive-41') == (200, None), 'Archive page redirected to its successor')
    # Exactly one confirmed successor on sale: permanent redirect, also through the item id route.
    check(location(site, '/chillers/redirect-57') == (301, '/chillers/successor-55'), 'Single successor not redirected: %s' % (location(site, '/chillers/redirect-57'),))
    check(location(site, '/product/57') == (301, '/chillers/successor-55'), 'Item id route of an ended product not redirected')
    status, body = public(site, '/chillers/redirect-57')
    check(status == 200 and '555,00' in body and 'add-to-cart' in body, 'Redirect target is not the product on sale: %s' % status)
    # Two confirmed successors: gone, with both links in their order.
    status, body = public(site, '/chillers/two-58')
    check(status == 410 and 'noindex' in body and 'Nachfolgeprodukte:' in body and successor55 in body and successor56 in body, 'Gone page without its successors: %s' % status)
    check(body.index(successor56) < body.index(successor55), 'Successors not in their maintained order')
    check('AR-58' not in body and '999,00' not in body, 'Gone page with successors shows product data')
    # Unconfirmed, expired, not yet valid, other relation types: neither link nor redirect.
    status, body = public(site, '/chillers/unconfirmed-59')
    check(status == 410 and 'Nachfolge' not in body and 'K55' not in body and 'K56' not in body and 'K43' not in body, 'Unconfirmed or other relation used as successor: %s' % status)
    # A successor not on sale here is never linked; with another one on sale there is no redirect, only the link.
    status, body = public(site, '/chillers/hidden-60')
    check(status == 410 and 'Nachfolge' not in body and 'K52' not in body and 'hidden-52' not in body, 'Hidden successor linked or redirected: %s' % status)
    check(location(site, '/chillers/mixed-61') == (410, None), 'Redirect although not every confirmed successor is on sale')
    status, body = public(site, '/chillers/mixed-61')
    check('Nachfolgeprodukt:' in body and successor55 in body and 'K52' not in body, 'Successor on sale missing next to a hidden one')
    # A relation of another tenant, or to an item of another tenant, never counts.
    status, body = public(site, '/chillers/foreign-62')
    check(status == 410 and 'Nachfolge' not in body and 'K55' not in body and 'K49' not in body, 'Foreign relation used: %s' % status)
    # A product being phased out stays on sale and names its confirmed successor on sale; an active product names none.
    site.sql("""INSERT INTO itemrelation (clientid, itemid, relateditemid, type, approved, created) VALUES
  (1, 56, 55, 'successor', 1, NOW()), (1, 43, 55, 'successor', 1, NOW());""")
    status, body = public(site, '/chillers/successor-56')
    check(status == 200 and '556,00' in body and 'add-to-cart' in body and 'Nachfolgeprodukt:' in body and 'href="/chillers/successor-55">Nachfolger K55</a>' in body,
          'Phasing out product without its successor: %s' % status)
    status, body = public(site, '/chillers/sale-43')
    check(status == 200 and 'Nachfolge' not in body, 'Active product names a successor')
    # A successor that leaves the sale ends the redirect: the address is gone again.
    site.sql("UPDATE item SET shopenabled = 0 WHERE id = 55")
    check(location(site, '/chillers/redirect-57') == (410, None), 'Redirect to a successor no longer on sale')
    site.sql("UPDATE item SET shopenabled = 1 WHERE id = 55")
    # Alternatives and accessories that apply today and are on sale here, in their order and without confirmation; ended,
    # hidden, expired and foreign ones, spare parts and similar items are not shown.
    site.sql("""INSERT INTO itemrelation (clientid, itemid, relateditemid, type, approved, validfrom, validuntil, ordering, created) VALUES
  (1, 43, 56, 'alternative', 0, NULL, NULL, 2, NOW()), (1, 43, 55, 'alternative', 0, NULL, NULL, 1, NOW()), (1, 43, 52, 'alternative', 1, NULL, NULL, 3, NOW()),
  (1, 43, 41, 'accessory', 1, NULL, NULL, 1, NOW()), (1, 43, 55, 'accessory', 0, NULL, NULL, 2, NOW()),
  (1, 43, 56, 'accessory', 1, NULL, DATE_SUB(CURDATE(), INTERVAL 1 DAY), 3, NOW()), (1, 43, 49, 'accessory', 1, NULL, NULL, 4, NOW()),
  (2, 43, 56, 'accessory', 1, NULL, NULL, 5, NOW()), (1, 43, 56, 'sparepart', 1, NULL, NULL, 1, NOW()), (1, 43, 56, 'similar', 1, NULL, NULL, 1, NOW());""")
    status, body = public(site, '/chillers/sale-43')
    sections = {name: (title, content) for name, title, content in re.findall(r'<section id="(alternatives|accessories)".*?<h2[^>]*>(.*?)</h2>(.*?)</section>', body, re.S)}
    links = {name: re.findall(r'<a href="([^"]+)">([^<]*)</a>', content) for name, (title, content) in sections.items()}
    check(status == 200 and [sections[name][0] for name in ('alternatives', 'accessories') if name in sections] == ['Alternativen', 'Zubehör']
          and body.index('id="alternatives"') < body.index('id="accessories"'), 'Alternatives or accessories section missing: %s %s' % (status, sections.keys()))
    check(links.get('alternatives') == [('/chillers/successor-55', 'Nachfolger K55'), ('/chillers/successor-56', 'Nachfolger K56')], 'Alternatives wrong: %s' % links.get('alternatives'))
    check(links.get('accessories') == [('/chillers/successor-55', 'Nachfolger K55')], 'Accessories wrong: %s' % links.get('accessories'))
    check('K52' not in body and 'K41' not in body and 'K49' not in body, 'Hidden, ended or foreign related item shown')
    status, body = public(site, '/chillers/successor-55')
    check(status == 200 and 'id="alternatives"' not in body and 'id="accessories"' not in body, 'Product without relations shows related sections')

    # The item form: the release is a checkbox on the shop tab and takes effect at the address at once.
    admin = Client(site)
    status, edit = admin.get('/items/item/edit/id/42')
    check(status == 200 and 'name="archivepublic"' in edit and 'Archivseite im Shop veröffentlichen' in edit and 'ITEMS_ARCHIVE' not in edit,
          'Item form lacks the archive release: %s' % status)
    status, saved = admin.ajax('/items/item/edit/id/42', {'archivepublic': '1'})
    check(status == 200 and saved.get('ok') and site.value('SELECT archivepublic FROM item WHERE id = 42') == '1', 'Archive release not saved: %s %s' % (status, saved))
    check(public(site, '/chillers/gone-42')[0] == 200, 'Released archive page not reachable')
    status, saved = admin.ajax('/items/item/edit/id/42', {'archivepublic': '0'})
    check(saved.get('ok') and public(site, '/chillers/gone-42')[0] == 410, 'Withdrawn archive page still reachable')
    # Back on sale, the stored release is kept but has no effect.
    site.sql("UPDATE item SET lifecycle = 'active' WHERE id = 41")
    status, body = public(site, '/chillers/archive-41')
    check(status == 200 and '999,00' in body and 'nicht mehr lieferbar' not in body and site.value('SELECT archivepublic FROM item WHERE id = 41') == '1',
          'Reactivated product still shown as archive page: %s' % status)

    check(not site.errors(), 'PHP errors: %s' % site.errors()[:5])
    print('PASS: %d archive page checks' % checks)
finally:
    site.close()
