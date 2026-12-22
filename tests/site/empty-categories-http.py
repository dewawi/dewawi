"""Categories without public products or own content in the automatic category menu and tiles, through the real front controller.

Run with: python3 -B tests/site/empty-categories-http.py (temporary MariaDB, loopback PHP server, synthetic data only).
The automatic category menu, the start page tiles and the subcategory tiles leave out categories that hold no public
product and no own text or picture, also counting their subcategories; a parent with a shown subcategory stays. The page,
its URL, its breadcrumb, the sitemap and menu items that editors link to such a category stay as they are."""
import re
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'shops'))
from site_fixture import Site, public  # noqa: E402

checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


def parts(body):
    header, _, rest = body.partition('<main')
    main, _, footer = rest.partition('<footer')
    return header, main, footer


def links(html):
    return set(re.findall(r'href="/([a-z0-9/-]+)"', html))


def tiles(html):
    return set(re.findall(r'<div class="card dw-category-card">.*?href="/([a-z0-9/-]+)"', html, re.S))


SHOWN = {'mit-produkt', 'nur-text', 'eltern', 'mit-bild'}
HIDDEN = {'leer', 'eltern-leer', 'nicht-oeffentlich', 'nur-leere-ueberschrift'}

site = Site()
try:
    site.sql(f"""
INSERT INTO shop (id, title, url, language, timezone, theme, analytics, contactenabled, catalogenabled, inquiryenabled, clientid, activated, indexable) VALUES
  (1, 'Fixture site', 'http://localhost:{site.port}', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 0, 1, 1, 1);
INSERT INTO page (id, shopid, parentid, type, title, content, ordering, clientid, activated) VALUES (1, 1, 0, 'home', 'Start', '', 1, 1, 1);
INSERT INTO category (id, parentid, shopid, title, type, description, header, ordering, clientid, activated) VALUES
  (11, 0, 1, 'Mit Produkt', 'shop', '', '', 1, 1, 1),
  (12, 0, 1, 'Leer', 'shop', '', '', 2, 1, 1),
  (13, 0, 1, 'Nur Text', 'shop', '<p>Wir beraten zu Sonderanlagen.</p>', '', 3, 1, 1),
  (14, 0, 1, 'Eltern', 'shop', '', '', 4, 1, 1),
  (15, 14, 1, 'Kind mit Produkt', 'shop', '', '', 1, 1, 1),
  (16, 0, 1, 'Eltern leer', 'shop', '', '', 5, 1, 1),
  (17, 16, 1, 'Kind leer', 'shop', '', '', 1, 1, 1),
  (18, 0, 1, 'Nicht oeffentlich', 'shop', '', '', 6, 1, 1),
  (19, 0, 1, 'Nur leere Ueberschrift', 'shop', '<h2> </h2><p>&nbsp;</p>', '', 7, 1, 1),
  (20, 0, 1, 'Mit Bild', 'shop', '', '<img src="/media/category/banner.png" alt="">', 8, 1, 1);
INSERT INTO slug (shopid, parentid, module, controller, entityid, slug, clientid, deleted) VALUES
  (1, 0, 'shops', 'category', 11, 'mit-produkt', 1, 0), (1, 0, 'shops', 'category', 12, 'leer', 1, 0),
  (1, 0, 'shops', 'category', 13, 'nur-text', 1, 0), (1, 0, 'shops', 'category', 14, 'eltern', 1, 0),
  (1, 14, 'shops', 'category', 15, 'kind', 1, 0), (1, 0, 'shops', 'category', 16, 'eltern-leer', 1, 0),
  (1, 16, 'shops', 'category', 17, 'kind-leer', 1, 0), (1, 0, 'shops', 'category', 18, 'nicht-oeffentlich', 1, 0),
  (1, 0, 'shops', 'category', 19, 'nur-leere-ueberschrift', 1, 0), (1, 0, 'shops', 'category', 20, 'mit-bild', 1, 0),
  (1, 11, 'shops', 'item', 21, 'kaltwassersatz', 1, 0), (1, 14, 'shops', 'item', 22, 'verfluessiger', 1, 0),
  (1, 18, 'shops', 'item', 23, 'versteckt', 1, 0);
INSERT INTO item (id, catid, shopid, shopcatid, title, sku, price, specialprice, currency, taxid, shopenabled, clientid) VALUES
  (21, 0, 1, 11, 'Kaltwassersatz', 'KW-1', 1000, 0, 'EUR', 1, 1, 1), (22, 0, 1, 15, 'Verfluessiger', 'VF-1', 900, 0, 'EUR', 1, 1, 1),
  (23, 0, 1, 18, 'Versteckt', 'VS-1', 800, 0, 'EUR', 1, 0, 1);
INSERT INTO menu (id, shopid, title, position, ordering, clientid, activated) VALUES (5, 1, 'Fuss', 'footer', 1, 1, 1);
INSERT INTO menuitem (id, menuid, pageid, categoryid, parentid, title, ordering, clientid, activated) VALUES (51, 5, 0, 12, 0, 'Leere Kategorie im Menue', 1, 1, 1);
""")

    status, body = public(site, '/')
    header, main, footer = parts(body)
    check(status == 200, f'Start page answers {status}')
    navigation = links(header)
    check(SHOWN <= navigation and 'eltern/kind' in navigation, f'Category menu misses a category that leads somewhere: {sorted(navigation)}')
    check(not (HIDDEN | {'eltern-leer/kind-leer'}) & navigation, f'Category menu lists an empty category: {sorted(navigation & (HIDDEN | {"eltern-leer/kind-leer"}))}')
    check(tiles(main) == SHOWN, f'Start page tiles: {sorted(tiles(main))}')
    check('leer' in links(footer) and 'Leere Kategorie im Menue' in footer, 'A menu item that links an empty category was removed')

    status, body = public(site, '/eltern')
    check(status == 200 and tiles(parts(body)[1]) == {'eltern/kind'}, f'Parent page does not tile its subcategory: {status} {tiles(parts(body)[1])}')

    for path, title in (('/leer', 'Leer'), ('/eltern-leer', 'Eltern leer'), ('/eltern-leer/kind-leer', 'Kind leer'), ('/nicht-oeffentlich', 'Nicht oeffentlich')):
        status, body = public(site, path)
        main = parts(body)[1]
        check(status == 200 and title in body, f'{path} is no longer reachable: {status}')
        check('id="subcategories"' not in main and not tiles(main), f'{path} shows tiles of empty subcategories')
        check('In dieser Kategorie sind derzeit keine Produkte veröffentlicht.' in main, f'{path} does not say that it has no products')
    status, body = public(site, '/eltern-leer/kind-leer')
    check('href="/eltern-leer"' in body, 'The breadcrumb of an empty subcategory lost its parent')
    check('Versteckt' not in public(site, '/nicht-oeffentlich')[1], 'A product that is not public is shown')

    status, sitemap = public(site, '/sitemap.xml')
    check(status == 200 and '/leer</loc>' in sitemap and '/eltern-leer/kind-leer</loc>' in sitemap, 'Empty categories left the sitemap')

    # A product published later brings the category back without any editing.
    site.sql('UPDATE item SET shopenabled = 1 WHERE id = 23')
    check('nicht-oeffentlich' in links(parts(public(site, '/')[1])[0]), 'A category with a newly published product stays hidden')
    print(f'PASS: {checks} empty category menu and tile checks')
finally:
    site.close()
