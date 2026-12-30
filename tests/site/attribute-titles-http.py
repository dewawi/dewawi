"""Attribute and group titles in the language of a website (VM-187), through the real front controller.

Run with: python3 -B tests/site/attribute-titles-http.py (temporary MariaDB, loopback PHP server, synthetic data only).
An English and a German website of one tenant show the same attribute: the English one under the translated titles of
the attribute (by key) and its group (by main title) on the product page, in the category list, the structured data,
the product feed, the filters and the comparison; the German one, and every title without a translation, keep the main
title. Filters keep their key, search finds a product by its main and its translated titles, and a translation never
makes an internal attribute public. Texts of another language or tenant never appear. Real Chromium at 1280/390 px."""
import importlib.util
import json
import re
import sys
import urllib.parse
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'tests' / 'shops'))
from site_fixture import Site, public  # noqa: E402

spec = importlib.util.spec_from_file_location('attribute_titles_webdriver', ROOT / 'tests/site/accessibility-http.py')
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)

PNG = bytes.fromhex('89504e470d0a1a0a0000000d4948445200000001000000010806000000'
                    '1f15c4890000000d49444154789c6360000002000154a24f5d0000000049454e44ae426082')
# Translations that must never be shown: another language, another tenant, an internal attribute.
NEVER = ['Puissance FRX', 'FOREIGNX', 'Sizing method', 'MOPTIN']
checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


def text(html):
    return re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', html))


def listed(body):
    match = re.search(r'<section id="category".*?</section>', body, re.S)
    return sorted(re.findall(r'SKU: (CH-\w+)', text(match.group(0)))) if match else []


def properties(page):
    blocks = [json.loads(b) for b in re.findall(r'<script type="application/ld\+json">(.*?)</script>', page, re.S)]
    product = next((b for b in blocks if b.get('@type') == 'Product'), {})
    return [entry['name'] for entry in product.get('additionalProperty', [])]


def details(feed, sku):
    entry = next((e for e in re.findall(r'<item>.*?</item>', feed, re.S) if '<g:id>%s</g:id>' % sku in e), '')
    return re.findall(r'<g:section_name>(.*?)</g:section_name><g:attribute_name>(.*?)</g:attribute_name><g:attribute_value>(.*?)</g:attribute_value>', entry)


def found(body):
    return sorted(re.findall(r'<article class="dw-search-result[^"]*">.*?<h2><a [^>]*>([^<]*)</a></h2>', body, re.S))


site = Site()
try:
    image = site.work / 'm' / 'media' / 'images' / 'chiller.png'
    image.parent.mkdir(parents=True, exist_ok=True)
    image.write_bytes(PNG)
    site.sql(f"""
INSERT INTO client (id, company, activated, deleted) VALUES (2, 'Foreign tenant', 1, 0);
INSERT INTO shop (id, title, url, language, timezone, theme, analytics, contactenabled, catalogenabled, inquiryenabled, clientid, activated, indexable) VALUES
  (1, 'English site', 'http://localhost:{site.port}', 'en_US', 'Europe/Berlin', 'default', '', 1, 1, 0, 1, 1, 1),
  (2, 'Deutsche Seite', 'http://de.test', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 0, 1, 1, 1);
INSERT INTO page (id, shopid, parentid, type, title, content, ordering, clientid, activated) VALUES
  (1, 1, 0, 'home', 'Start', '<p>Start</p>', 1, 1, 1), (2, 2, 0, 'home', 'Start', '<p>Start</p>', 1, 1, 1);
INSERT INTO category (id, parentid, shopid, title, type, clientid, activated) VALUES
  (11, 0, 1, 'Chillers', 'shop', 1, 1), (12, 0, 2, 'Kaltwasser', 'shop', 1, 1), (50, 0, 0, 'Chillers technical', 'technical', 1, 1);
INSERT INTO slug (shopid, parentid, module, controller, entityid, slug, clientid, deleted) VALUES
  (1, 0, 'shops', 'category', 11, 'chillers', 1, 0), (1, 0, 'shops', 'item', 21, 'chiller-5', 1, 0), (1, 0, 'shops', 'item', 22, 'chiller-9', 1, 0),
  (2, 0, 'shops', 'category', 12, 'kaltwasser', 1, 0), (2, 0, 'shops', 'item', 31, 'kaltwasser-7', 1, 0);
INSERT INTO item (id, catid, shopid, shopcatid, techgroupid, title, sku, price, currency, taxid, shopenabled, lifecycle, archivepublic, clientid) VALUES
  (21, 0, 1, 11, 50, 'Chiller 5', 'CH-5', 1000, 'EUR', 1, 1, 'active', 0, 1), (22, 0, 1, 11, 50, 'Chiller 9', 'CH-9', 1000, 'EUR', 1, 1, 'active', 0, 1),
  (31, 0, 2, 12, 50, 'Kaltwassersatz 7', 'CH-7', 1000, 'EUR', 1, 1, 'active', 0, 1);
INSERT INTO media (parentid, module, controller, type, title, url, ordering, clientid) VALUES
  (21, 'items', 'item', 'image', '', 'chiller.png', 1, 1), (22, 'items', 'item', 'image', '', 'chiller.png', 1, 1), (31, 'items', 'item', 'image', '', 'chiller.png', 1, 1);
INSERT INTO itematrset (id, parentid, title, visibility, ordering, clientid) VALUES
  (61, 21, 'Leistung', 'public', 1, 1), (62, 22, 'Leistung ', 'public', 1, 1), (71, 31, 'Leistung', 'public', 1, 1);
INSERT INTO itematr (parentid, itemid, atrsetid, title, value, description, attrkey, datatype, unitcode, uom, visibility, origin, ordering, clientid) VALUES
  (21, 21, 61, 'Kälteleistung', '5', '5 kW', 'cooling_capacity', 'number', 'kW', 'kW', 'public', 'manual', 1, 1),
  (21, 21, 61, 'Kältemittel', 'R290', 'R290', 'refrigerant', 'text', NULL, NULL, 'public', 'manual', 2, 1),
  (21, 21, 61, 'Auslegungsverfahren', 'x', 'MOPTIN', 'auslegungsverfahren', 'text', NULL, NULL, 'public', 'manual', 3, 1),
  (22, 22, 62, 'Kälteleistung', '9', '9 kW', 'cooling_capacity', 'number', 'kW', 'kW', 'public', 'manual', 1, 1),
  (31, 31, 71, 'Kälteleistung', '7', '7 kW', 'cooling_capacity', 'number', 'kW', 'kW', 'public', 'manual', 1, 1);
INSERT INTO itematrtitletext (clientid, kind, name, language, title, created, createdby) VALUES
  (1, 'attribute', 'cooling_capacity', 'en_US', 'Cooling capacity', NOW(), 1), (1, 'group', 'Leistung', 'en_US', 'Performance', NOW(), 1),
  (1, 'attribute', 'cooling_capacity', 'fr_FR', 'Puissance FRX', NOW(), 1), (1, 'attribute', 'auslegungsverfahren', 'en_US', 'Sizing method', NOW(), 1),
  (2, 'attribute', 'refrigerant', 'en_US', 'FOREIGNX', NOW(), 1);
INSERT INTO itematrtemplate (id, clientid, categoryid, title, created, createdby) VALUES (1, 1, 50, 'Chillers', NOW(), 1);
INSERT INTO itematrtemplateline (clientid, templateid, attrkey, settitle, title, datatype, unitcode, filterable, comparable, conditionkind, allowed_json, ordering, created, createdby) VALUES
  (1, 1, 'cooling_capacity', 'Leistung', 'Kälteleistung', 'number', 'kW', 1, 1, NULL, NULL, 1, NOW(), 1);
""")

    # Product page: translated titles of attribute and group (also of a group whose title has a trailing space), the main
    # title where none exists; the German site keeps the main titles.
    status, page = public(site, '/chiller-5')
    check(status == 200 and '<h3 class="h5">Performance</h3>' in page and '<th scope="row">Cooling capacity</th>' in page and '<th scope="row">Kältemittel</th>' in page,
          'English product page without its titles: %s' % text(page)[-2000:])
    check('>Kälteleistung<' not in page and '>Leistung<' not in page and not [marker for marker in NEVER if marker in page], 'English product page shows a main title or a text it must not')
    check(properties(page) == ['Cooling capacity', 'Kältemittel'], 'Structured data names wrong: %s' % properties(page))
    check('<h3 class="h5">Performance</h3>' in public(site, '/chiller-9')[1], 'Group title with a trailing space not translated')
    status, page = public(site, '/kaltwasser-7', host='de.test')
    check(status == 200 and '<h3 class="h5">Leistung</h3>' in page and '<th scope="row">Kälteleistung</th>' in page and 'Cooling capacity' not in page and 'Performance' not in page,
          'German product page left the main titles: %s' % text(page)[-2000:])
    check(properties(page) == ['Kälteleistung'], 'German structured data names wrong: %s' % properties(page))

    # Product feed: section and name in the language of its site.
    status, feed = public(site, '/products-de.xml')
    check(status == 200 and details(feed, 'CH-5') == [('Performance', 'Cooling capacity', '5 kW'), ('Performance', 'Kältemittel', 'R290')], 'English feed details wrong: %s' % details(feed, 'CH-5'))
    check(not [marker for marker in NEVER if marker in feed], 'English feed carries a text it must not')
    status, feed = public(site, '/products-de.xml', host='de.test')
    check(status == 200 and details(feed, 'CH-7') == [('Leistung', 'Kälteleistung', '7 kW')], 'German feed details wrong: %s' % details(feed, 'CH-7'))

    # Category: the filter and the comparison row carry the translated label of the template line, the filter keeps its
    # key, and the list of attributes of each product uses the translated titles.
    status, body = public(site, '/chillers')
    filters = re.search(r'<details class="dw-product-filters.*?</details>', body, re.S)
    check(status == 200 and filters and 'Cooling capacity' in text(filters.group(0)) and 'Kälteleistung' not in filters.group(0)
          and 'name="f[cooling_capacity][min]"' in filters.group(0), 'Filter label or key wrong: %s' % (filters.group(0) if filters else text(body)[-1500:]))
    check('Cooling capacity:' in text(body) and 'Kälteleistung' not in body, 'Category list without the translated titles')
    status, body = public(site, '/chillers?' + urllib.parse.urlencode({'f[cooling_capacity][min]': '6'}))
    check(status == 200 and listed(body) == ['CH-9'], 'Filter by key no longer filters: %s' % listed(body))
    status, body = public(site, '/chillers?' + urllib.parse.urlencode({'compare[]': ['21', '22']}, doseq=True))
    table = re.search(r'<section id="comparison".*?</section>', body, re.S)
    check(status == 200 and table and 'Cooling capacity kW' in text(table.group(0)) and 'Kälteleistung' not in table.group(0), 'Comparison label wrong: %s' % (text(table.group(0)) if table else ''))
    status, body = public(site, '/kaltwasser', host='de.test')
    check(status == 200 and 'Kälteleistung' in text(body) and 'Cooling capacity' not in body, 'German category left the main titles')

    # Search finds a product by its translated and its main titles on the English site; the German site has no
    # translation, and an internal attribute stays out of search under any title.
    for query, expected in [('cooling', ['Chiller 5', 'Chiller 9']), ('performance', ['Chiller 5', 'Chiller 9']), ('Kälteleistung', ['Chiller 5', 'Chiller 9']),
                            ('sizing', []), ('foreignx', []), ('puissance', [])]:
        status, body = public(site, '/search?' + urllib.parse.urlencode({'q': query}))
        check(status == 200 and found(body) == expected, f'English search for {query}: {found(body)}')
    status, body = public(site, '/search?q=cooling', host='de.test')
    check(status == 200 and found(body) == [], 'German search used an English title: %s' % found(body))

    check(not site.errors(), 'PHP errors: ' + '\n'.join(site.errors()[:5]))

    # Real browser: the translated titles are visible and nothing overflows on desktop and phone width.
    driver = browser.WebDriver()
    try:
        for width in [1280, 390]:
            driver.emulate_viewport(width)
            for path, title in [('/chiller-5', 'Cooling capacity'), ('/chillers', 'Cooling capacity')]:
                driver.navigate(f'http://localhost:{site.port}{path}')
                driver.wait("return document.readyState === 'complete'", 10)
                shown = driver.execute("""var title = arguments[0];
                    var cells = [...document.querySelectorAll('th, legend, strong')].filter(e => e.textContent.trim().replace(/:$/, '').startsWith(title));
                    var visible = cells.filter(e => { var r = e.getBoundingClientRect(); return r.width > 0 && r.height > 0 && r.right <= innerWidth + 1; });
                    if (!visible.length && document.querySelector('.dw-product-filters')) { document.querySelector('.dw-product-filters').open = true;
                        visible = [...document.querySelectorAll('legend')].filter(e => e.textContent.trim().startsWith(title) && e.getBoundingClientRect().width > 0); }
                    return {visible: visible.length, overflow: document.documentElement.scrollWidth - innerWidth};""", [title])
                check(shown['visible'] >= 1 and shown['overflow'] <= 1, f'{path} at {width}px: {shown}')
    finally:
        driver.close()

    print(f'PASS: attribute-titles-http, {checks} checks (product page, structured data, feed, filters, comparison, category list, search; 1280/390px)')
finally:
    site.close()
