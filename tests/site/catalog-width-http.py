"""Width of catalogue pages on wide screens, through the real front controller in Chromium.

Run with: python3 -B tests/site/catalog-width-http.py (temporary MariaDB, loopback PHP server, chromedriver, synthetic data only).
Categories, tags, search and products use 1560px from 1700px screen width, with header and footer on the same edge;
text pages keep 1320px. Category cards get a fifth column instead of growing. The product list puts its prices on the right
edge, shows the action column only with inquiries and stacks on phones. No page scrolls sideways, in German and English.
A theme that narrows the content width narrows catalogue pages too."""
import importlib.util
import sys
from pathlib import Path

root = Path(__file__).resolve().parents[2]
sys.dont_write_bytecode = True
sys.path.insert(0, str(root / 'tests' / 'shops'))
from site_fixture import Site  # noqa: E402

spec = importlib.util.spec_from_file_location('catalog_width_webdriver', root / 'tests/site/accessibility-http.py')
webdriver = importlib.util.module_from_spec(spec)
spec.loader.exec_module(webdriver)

LONG = 'Kaltwassersatz mit drehzahlgeregeltem Verdichter, integriertem Hydraulikmodul und Pufferspeicher für Dauerbetrieb 40 kW'
checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


MEASURE = """
const box = e => e ? e.getBoundingClientRect() : null;
const inner = e => { const r = e.getBoundingClientRect(), s = getComputedStyle(e);
  return {left: r.left + parseFloat(s.paddingLeft), right: r.right - parseFloat(s.paddingRight)}; };
const main = document.querySelector('main .container');
const nav = document.querySelector('.dw-site-header .navbar > .container');
const footer = document.querySelector('footer .container');
const cards = [...document.querySelectorAll('.dw-category-card')].map(c => Math.round(c.getBoundingClientRect().top));
const rows = [...document.querySelectorAll('#category .list-group-item > .row')].map(row => {
  const cols = [...row.children].map(c => box(c));
  const price = row.querySelector('.dw-product-list__price'), title = row.querySelector('.dw-product-list__price').previousElementSibling;
  return {row: inner(row.parentElement), title: box(title), price: box(price), actions: box(row.querySelector('.dw-item-actions')), align: getComputedStyle(price).textAlign,
          digits: getComputedStyle(price).fontVariantNumeric};
});
return {width: innerWidth, scroll: document.documentElement.scrollWidth, catalog: document.body.classList.contains('dw-site--catalog'),
        main: main ? box(main).width : 0, nav: nav ? inner(nav) : null, footer: footer ? box(footer) : null,
        content: main ? inner(main) : null, cards, rows, lang: document.documentElement.lang,
        text: document.body.innerText};
"""


site = Site()
driver = None
try:
    site.sql(f"""
INSERT INTO shop (id, title, url, language, timezone, theme, analytics, contactenabled, catalogenabled, inquiryenabled, clientid, activated, indexable) VALUES
  (1, 'Fixture site', 'http://localhost:{site.port}', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 0, 1, 1, 1);
INSERT INTO page (id, shopid, parentid, type, title, content, ordering, clientid, activated) VALUES
  (1, 1, 0, 'home', 'Start', '<p>Start</p>', 1, 1, 1), (2, 1, 0, '', 'Über uns', '<p>{'Wir planen Kälteanlagen. ' * 60}</p>', 2, 1, 1);
INSERT INTO category (id, parentid, shopid, title, type, description, ordering, clientid, activated) VALUES
  (11, 0, 1, 'Kältemaschinen', 'shop', '', 1, 1, 1), (12, 11, 1, 'Kompakt', 'shop', '<p>Beratung zu Kompakt.</p>', 1, 1, 1), (13, 11, 1, 'Industrie', 'shop', '<p>Beratung zu Industrie.</p>', 2, 1, 1),
  (14, 11, 1, 'Wärmepumpen', 'shop', '<p>Beratung zu Wärmepumpen.</p>', 3, 1, 1), (15, 11, 1, 'Verflüssiger', 'shop', '<p>Beratung zu Verflüssiger.</p>', 4, 1, 1), (16, 11, 1, 'Rückkühler', 'shop', '<p>Beratung zu Rückkühler.</p>', 5, 1, 1),
  (17, 11, 1, 'Zubehör', 'shop', '<p>Beratung zu Zubehör.</p>', 6, 1, 1);
INSERT INTO slug (shopid, parentid, module, controller, entityid, slug, clientid, deleted) VALUES
  (1, 0, 'shops', 'page', 2, 'ueber-uns', 1, 0), (1, 0, 'shops', 'category', 11, 'kaelte', 1, 0),
  (1, 11, 'shops', 'category', 12, 'kompakt', 1, 0), (1, 11, 'shops', 'category', 13, 'industrie', 1, 0),
  (1, 11, 'shops', 'category', 14, 'waermepumpen', 1, 0), (1, 11, 'shops', 'category', 15, 'verfluessiger', 1, 0),
  (1, 11, 'shops', 'category', 16, 'rueckkuehler', 1, 0), (1, 11, 'shops', 'category', 17, 'zubehoer', 1, 0),
  (1, 11, 'shops', 'item', 21, 'kaltwassersatz-40', 1, 0), (1, 11, 'shops', 'item', 22, 'kaltwassersatz-9', 1, 0),
  (1, 11, 'shops', 'item', 23, 'kaltwassersatz-12', 1, 0);
INSERT INTO item (id, catid, shopid, shopcatid, title, sku, price, specialprice, currency, taxid, shopenabled, clientid) VALUES
  (21, 0, 1, 11, '{LONG}', 'KW-40-HYDRO-PUFFER', 128900, 0, 'EUR', 1, 1, 1), (22, 0, 1, 11, 'Kaltwassersatz 9 kW', 'KW-9', 0, 0, 'EUR', 1, 1, 1),
  (23, 0, 1, 11, 'Kaltwassersatz 12 kW', 'KW-12', 2000, 1500, 'EUR', 1, 1, 1);
""")
    driver = webdriver.WebDriver()

    def measure(path, width):
        driver.command('POST', '/goog/cdp/execute', {'cmd': 'Emulation.setDeviceMetricsOverride',
                                                     'params': {'width': width, 'height': 900, 'deviceScaleFactor': 1, 'mobile': width < 768}})
        driver.navigate(site.public + path)
        driver.wait("return document.readyState === 'complete'")
        return driver.execute(MEASURE)

    pages = {'category': '/kaelte', 'item': '/kaelte/kaltwassersatz-40', 'search': '/search?q=kaltwassersatz'}
    for language, label in (('de_DE', 'Listenpreis'), ('en_US', 'List price')):
        site.sql(f"UPDATE shop SET language = '{language}', inquiryenabled = 0 WHERE id = 1")
        for width in (1280, 1440, 1700, 1920, 2560, 390):
            expected = 1560 if width >= 1700 else 1320 if width >= 1400 else None
            for name, path in pages.items():
                page = measure(path, width)
                where = f'{name} {language} {width}px'
                check(page['scroll'] <= page['width'], f'{where} scrolls sideways: {page["scroll"]}')
                check(page['catalog'], f'{where} is not marked as a catalogue page')
                if expected:
                    check(abs(page['main'] - expected) < 1, f'{where} content width {page["main"]}, expected {expected}')
                    check(abs(page['nav']['left'] - page['content']['left']) < 1 and abs(page['nav']['right'] - page['content']['right']) < 1,
                          f'{where} header does not share the content edge: {page["nav"]} / {page["content"]}')
                    check(abs(page['footer']['width'] - expected) < 1, f'{where} footer width {page["footer"]["width"]}')
                if name != 'category':
                    continue
                check(label in page['text'], f'{where} price label is not in the site language')
                check(len(page['rows']) == 3, f'{where} lists {len(page["rows"])} products')
                if width >= 768:
                    per_row = page['cards'].count(page['cards'][0])
                    check(per_row == (5 if width >= 1700 else 4), f'{where} shows {per_row} category cards per row')
                for row in page['rows']:
                    check(row['actions'] is None, f'{where} shows an action column without inquiries')
                    check('tabular-nums' in row['digits'], f'{where} price digits are not aligned')
                    if width >= 768:
                        check(row['align'] in ('right', 'end'), f'{where} price is not right-aligned')
                        check(abs(row['price']['right'] - row['row']['right']) < 16, f'{where} price leaves the right edge: {row["price"]} / {row["row"]}')
                        check(row['title']['right'] <= row['price']['left'] + 0.5, f'{where} long product name runs into the price')
                    else:
                        check(row['price']['top'] >= row['title']['bottom'] - 0.5 and row['price']['width'] >= row['row']['right'] - row['row']['left'] - 32,
                              f'{where} price does not stack below the name on a phone')

        # A theme that narrows the content width keeps catalogue pages proportionally narrow, or at its width when it says so.
        for theme, expected in (("--dw-site-container-width: 1140px", 1380), ("--dw-site-container-width: 1140px; --dw-site-catalog-width: var(--dw-site-container-width)", 1140)):
            measure('/kaelte', 1920)
            width = driver.execute("const s = document.createElement('style'); s.textContent = ':root { %s }'; document.head.append(s);"
                                   "return document.querySelector('main .container').getBoundingClientRect().width" % theme)
            check(abs(width - expected) < 1, f'Theme "{theme}" gives catalogue width {width}, expected {expected}')

        # Text pages keep their line length.
        page = measure('/ueber-uns', 1920)
        check(not page['catalog'] and page['scroll'] <= page['width'], 'A text page is marked as a catalogue page or scrolls sideways')
        check(abs(page['nav']['right'] - page['nav']['left'] - 1320 + 24) < 2, f'Text page header width changed: {page["nav"]}')

        # With inquiries the action column follows the price.
        site.sql("UPDATE shop SET inquiryenabled = 1 WHERE id = 1")
        for width in (1440, 1920, 390):
            page = measure('/kaelte', width)
            where = f'category with inquiries {language} {width}px'
            check(page['scroll'] <= page['width'], f'{where} scrolls sideways: {page["scroll"]}')
            for row in page['rows']:
                check(row['actions'] is not None, f'{where} misses the inquiry action')
                if width >= 768:
                    check(row['actions']['left'] >= row['price']['right'] - 0.5 and abs(row['actions']['right'] - row['row']['right']) < 16,
                          f'{where} action column is not on the right edge after the price')
                    check(row['title']['right'] <= row['price']['left'] + 0.5, f'{where} long product name runs into the price')
    print(f'PASS: {checks} catalogue width checks (1280-2560px and phone, German and English, with and without inquiries)')
finally:
    if driver:
        driver.close()
    site.close()
