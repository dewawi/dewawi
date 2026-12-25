"""Purchase prices of purchase documents from a temporary installation.

Run with: python3 -B tests/documents/purchase-price-http.py (temporary MariaDB, Apache and PHP, synthetic data only).
An item taken into a purchase order is priced at its purchase price; without a purchase price the price stays to be
entered, the sales price is never taken over, and the position asks for the price under its price field until one is
entered (checked in the browser at 390 and 1280 px). A purchase order or request made from a quote prices its positions at
their purchase price, without the sales price rules; the quote keeps its positions. Sales documents keep the sales price
and its price rules, when an item is added and when a sales order is made from the quote. A sales order or invoice made
from a purchase order prices its positions at the sales price of their item or option, keeps the purchase price as cost
and drops the purchase price rules; positions without a sales price stay at 0. In the editable sales order an item or
option position at 0 without a sales price asks for the price (checked in the browser at 390 and 1280 px), standard
equipment and positions without an item do not, and a finalized document shows no hint. An option of a configured quote
whose open price the configuration notes already name gets no second hint. The purchase order keeps its positions."""
import importlib.util
import re
import subprocess
import sys
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'tests' / 'shops'))
from site_fixture import Client, Site  # noqa: E402

spec = importlib.util.spec_from_file_location('purchase_price_webdriver', ROOT / 'tests/site/accessibility-http.py')
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)

checks = 0
HINT = 'Am Artikel ist kein Einkaufspreis gepflegt. Bitte Preis eintragen.'


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


def prices(site, table, parentid):
    rows = site.sql('SELECT itemid, price, IFNULL(cost, "-") FROM %s WHERE parentid = %d AND deleted = 0 ORDER BY itemid' % (table, parentid)).split()
    return [rows[i:i + 3] for i in range(0, len(rows), 3)]


def hints(client):
    status, page = client.request('/purchases/position/index/parent/purchaseorder/type/pos/parentid/52', {}, {'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': client.token})
    check(status == 200, 'Purchase order positions did not load: %s' % status)
    return re.findall(r'<div class="dw-field__info">([^<]*)</div>', page)


site = Site()
try:
    site.sql("""
INSERT INTO item (id, catid, shopid, title, sku, price, cost, currency, clientid) VALUES
  (41, 0, 0, 'Verdichter mit EK', 'EK-1', 1200, 800, 'EUR', 1),
  (42, 0, 0, 'Verdichter ohne EK', 'EK-0', 1000, NULL, 'EUR', 1),
  (43, 0, 0, 'Ersatzteil ohne VK', 'VK-0', NULL, 20, 'EUR', 1);
INSERT INTO quote (id, quoteid, title, contactid, state, templateid, language, currency, clientid, deleted) VALUES (51, 0, 'Angebot', 0, 100, 0, 'de_DE', 'EUR', 1, 0);
INSERT INTO purchaseorder (id, purchaseorderid, title, contactid, state, templateid, language, currency, clientid, deleted) VALUES (52, 0, 'Bestellung', 0, 100, 0, 'de_DE', 'EUR', 1, 0);
INSERT INTO quotepos (id, parentid, possetid, itemid, sku, title, price, cost, quantity, currency, ordering, clientid, deleted) VALUES
  (61, 51, 0, 41, 'EK-1', 'Verdichter mit EK', 1200, 800, 1, 'EUR', 1, 1, 0),
  (62, 51, 0, 42, 'EK-0', 'Verdichter ohne EK', 1000, NULL, 1, 'EUR', 2, 1, 0);
INSERT INTO pricerulepos (module, controller, parentid, masterid, possetid, amount, action, ordering, clientid, deleted) VALUES ('sales', 'quotepos', 61, 0, 0, 10, 'bypercent', 1, 1, 0);
""")
    admin = Client(site)

    # Items added to a purchase order: purchase price, or a price to be entered.
    admin.get('/purchases/purchaseorder/edit/id/52')
    for item in [41, 42]:
        status, answer = admin.ajax('/purchases/position/add/setid/0/parent/purchaseorder/type/pos/parentid/52', {'itemid': item})
        check(status == 200 and answer.get('ok') is not False, 'Item %d not added to the purchase order: %s %s' % (item, status, answer))
    check(prices(site, 'purchaseorderpos', 52) == [['41', '800.0000', '800.0000'], ['42', '0.0000', '-']], 'Purchase order positions not priced at the purchase price: %s' % prices(site, 'purchaseorderpos', 52))

    check(hints(admin) == [HINT], 'Missing purchase price not pointed out once: %s' % hints(admin))

    driver = browser.WebDriver()
    try:
        driver.navigate(site.erp + '/users/user/login')
        jar = next(handler.cookiejar for handler in admin.opener.handlers if isinstance(handler, urllib.request.HTTPCookieProcessor))
        for cookie in jar:
            driver.add_cookie(cookie.name, cookie.value)
        for width in [390, 1280]:
            driver.emulate_viewport(width)
            driver.navigate(site.erp + '/purchases/purchaseorder/edit/id/52')
            driver.execute('window.dwErrors=[];window.addEventListener("error",function(e){dwErrors.push(String(e.message))})')
            driver.wait('return document.readyState==="complete" && !!document.querySelector("[data-tab-load=getPositions]")', 10)
            driver.click('[data-tab-load="getPositions"]')
            driver.wait('return [...document.querySelectorAll(".dw-field__info")].some(e=>e.getClientRects().length>0)', 15)
            shown = driver.execute('return [...document.querySelectorAll(".dw-field__info")].filter(e=>e.getClientRects().length>0).map(e=>[e.textContent.trim(),e.getBoundingClientRect().right<=document.documentElement.clientWidth])')
            check(shown == [[HINT, True]], '%d px: hint not visible inside the page: %s' % (width, shown))
            check(driver.execute('return document.documentElement.scrollWidth') <= width, '%d px: page wider than the viewport' % width)
            check(driver.execute('return window.dwErrors') == [], '%d px: JavaScript errors: %s' % (width, driver.execute('return window.dwErrors')))
    finally:
        driver.close()

    # The entered price ends the hint.
    missing = int(site.sql('SELECT id FROM purchaseorderpos WHERE parentid = 52 AND itemid = 42').strip())
    admin.get('/purchases/purchaseorder/edit/id/52')
    status, answer = admin.ajax('/purchases/position/edit/id/%d/parent/purchaseorder/parentid/52' % missing, {'price': '650'})
    check(status == 200 and answer.get('ok') is not False, 'Purchase price not saved: %s %s' % (status, answer))
    check(hints(admin) == [], 'Hint stayed after the price was entered: %s' % hints(admin))

    # A quote position keeps the sales price.
    admin.get('/sales/quote/edit/id/51')
    status, answer = admin.ajax('/sales/position/add/setid/0/parent/quote/type/pos/parentid/51', {'itemid': 41})
    check(status == 200 and answer.get('ok') is not False, 'Item not added to the quote: %s %s' % (status, answer))
    added = site.sql('SELECT price, cost FROM quotepos WHERE parentid = 51 AND id NOT IN (61, 62) AND deleted = 0').split()
    check(added == ['1200.0000', '800.0000'], 'Quote position lost the sales price: %s' % added)
    site.sql('DELETE FROM quotepos WHERE parentid = 51 AND id NOT IN (61, 62)')
    quote = prices(site, 'quotepos', 51)

    def generate(target, table):
        admin.get('/sales/quote/edit/id/51')
        before = int(site.sql('SELECT IFNULL(MAX(id), 0) FROM %s' % table).strip())
        status, _ = admin.request('/sales/quote/generate/id/51/target/%s' % target, {'_csrf': admin.token}, {'X-DEWAWI-CSRF': admin.token})
        created = int(site.sql('SELECT IFNULL(MAX(id), 0) FROM %s' % table).strip())
        check(status == 200 and created > before, '%s not made from the quote: %s' % (target, status))
        return created

    for target in ['purchaseorder', 'quoterequest']:
        made = generate(target, target)
        check(prices(site, target + 'pos', made) == [['41', '800.0000', '800.0000'], ['42', '0.0000', '-']], '%s from the quote not priced at the purchase price: %s' % (target, prices(site, target + 'pos', made)))
        ids = site.sql('SELECT GROUP_CONCAT(id) FROM %spos WHERE parentid = %d' % (target, made)).strip()
        check(site.sql("SELECT COUNT(*) FROM pricerulepos WHERE module = 'purchases' AND controller = '%spos' AND parentid IN (%s)" % (target, ids)).strip() == '0', '%s took over the sales price rules' % target)
        total = site.sql('SELECT subtotal FROM %s WHERE id = %d' % (target, made)).strip()
        check(float(total) == 800, '%s subtotal not from the purchase prices: %s' % (target, total))
    check(prices(site, 'quotepos', 51) == quote, 'Quote positions changed: %s' % prices(site, 'quotepos', 51))

    made = generate('salesorder', 'salesorder')
    check(prices(site, 'salesorderpos', made) == [['41', '1200.0000', '800.0000'], ['42', '1000.0000', '-']], 'Sales order from the quote lost the sales prices: %s' % prices(site, 'salesorderpos', made))
    first = site.sql('SELECT id FROM salesorderpos WHERE parentid = %d AND itemid = 41' % made).strip()
    check(site.sql("SELECT COUNT(*) FROM pricerulepos WHERE module = 'sales' AND controller = 'salesorderpos' AND parentid = %s" % first).strip() == '1', 'Sales order lost the price rule of its position')

    # Purchase order to sales: sales prices of items and options, the purchase price as cost, no purchase price rules.
    sql = """
INSERT INTO itemopt (parentid, optsetid, sku, title, price, ordering, clientid, deleted) VALUES
  (41, 0, 'OPT-A', 'Schalldämmhaube', 90, 1, 1, 0), (41, 0, 'OPT-I', 'Serienregler', 0, 2, 1, 0);
INSERT INTO purchaseorder (id, purchaseorderid, title, contactid, state, templateid, language, currency, clientid, deleted) VALUES
  (81, 0, 'Einkauf gemischt', 0, 100, 0, 'de_DE', 'EUR', 1, 0), (82, 0, 'Einkauf Artikel', 0, 100, 0, 'de_DE', 'EUR', 1, 0);
INSERT INTO purchaseorderpos (id, parentid, possetid, masterid, itemid, sku, title, price, cost, quantity, currency, ordering, clientid, deleted) VALUES
  (71, 81, 0, NULL, 41, 'EK-1', 'Verdichter mit EK', 800, 800, 1, 'EUR', 1, 1, 0),
  (72, 81, 0, NULL, 0, '', 'Montage Fremdfirma', 300, NULL, 1, 'EUR', 2, 1, 0),
  (73, 81, 0, 71, 41, 'OPT-A', 'Schalldämmhaube', 50, NULL, 1, 'EUR', 1, 1, 0),
  (74, 81, 0, 71, 41, 'OPT-X', 'Entfallene Option', 40, NULL, 1, 'EUR', 2, 1, 0),
  (76, 81, 0, NULL, 43, 'VK-0', 'Ersatzteil ohne VK', 20, 20, 1, 'EUR', 3, 1, 0),
  (77, 81, 0, 71, 41, 'OPT-I', 'Serienregler', 15, NULL, 1, 'EUR', 3, 1, 0),
  (75, 82, 0, NULL, 41, 'EK-1', 'Verdichter mit EK', 800, 800, 1, 'EUR', 1, 1, 0);
INSERT INTO pricerulepos (module, controller, parentid, masterid, possetid, amount, action, ordering, clientid, deleted) VALUES ('purchases', 'purchaseorderpos', 71, 0, 0, 5, 'bypercent', 1, 1, 0);
"""
    try:
        site.sql(sql)
    except subprocess.CalledProcessError as error:
        raise AssertionError('Purchase order fixture rejected: %s' % error.stderr)

    def sales(table, parentid):
        rows = site.sql('SELECT sku, title, price, IFNULL(cost, "-") FROM %s WHERE parentid = %d AND deleted = 0 ORDER BY id' % (table, parentid))
        return [line.split('\t') for line in rows.strip().split('\n') if line]

    def generate_from(source, target):
        admin.get('/purchases/purchaseorder/edit/id/%d' % source)
        before = int(site.sql('SELECT IFNULL(MAX(id), 0) FROM %s' % target).strip())
        status, _ = admin.request('/purchases/purchaseorder/generate/id/%d/target/%s' % (source, target), {'_csrf': admin.token}, {'X-DEWAWI-CSRF': admin.token})
        created = int(site.sql('SELECT IFNULL(MAX(id), 0) FROM %s' % target).strip())
        check(status == 200 and created > before, '%s not made from purchase order %d: %s' % (target, source, status))
        return created

    purchase = sales('purchaseorderpos', 81)
    made = [generate_from(81, 'salesorder')]
    for order in made:
        check(sales('salesorderpos', order) == [['EK-1', 'Verdichter mit EK', '1200.0000', '800.0000'], ['', 'Montage Fremdfirma', '0.0000', '-'],
                                                 ['VK-0', 'Ersatzteil ohne VK', '0.0000', '20.0000'], ['OPT-A', 'Schalldämmhaube', '90.0000', '-'],
                                                 ['OPT-X', 'Entfallene Option', '0.0000', '-'], ['OPT-I', 'Serienregler', '0.0000', '-']],
              'Sales order from the purchase order not priced at the sales prices: %s' % sales('salesorderpos', order))
        ids = site.sql('SELECT GROUP_CONCAT(id) FROM salesorderpos WHERE parentid = %d' % order).strip()
        check(site.sql("SELECT COUNT(*) FROM pricerulepos WHERE module = 'sales' AND parentid IN (%s)" % ids).strip() == '0', 'Sales order took over the purchase price rules')
    check(sales('purchaseorderpos', 81) == purchase and site.sql("SELECT COUNT(*) FROM pricerulepos WHERE module = 'purchases' AND parentid = 71").strip() == '1', 'Purchase order positions changed')

    # The editable sales order asks for the missing sales prices of the item and the unknown option only.
    order = made[0]
    SALES_HINT = 'Am Artikel ist kein Verkaufspreis gepflegt. Bitte Preis eintragen.'

    def sales_hints():
        status, page = admin.request('/sales/position/index/parent/salesorder/type/pos/parentid/%d' % order, {}, {'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': admin.token})
        check(status == 200, 'Sales order positions did not load: %s' % status)
        return re.findall(r'<div class="dw-field__info">([^<]*)</div>', page)

    admin.get('/sales/salesorder/edit/id/%d' % order)
    check(sales_hints() == [SALES_HINT, SALES_HINT], 'Missing sales prices not pointed out for the item and the unknown option only: %s' % sales_hints())
    driver = browser.WebDriver()
    try:
        driver.navigate(site.erp + '/users/user/login')
        for cookie in jar:
            driver.add_cookie(cookie.name, cookie.value)
        for width in [390, 1280]:
            driver.emulate_viewport(width)
            driver.navigate(site.erp + '/sales/salesorder/edit/id/%d' % order)
            driver.execute('window.dwErrors=[];window.addEventListener("error",function(e){dwErrors.push(String(e.message))})')
            driver.wait('return document.readyState==="complete" && !!document.querySelector("[data-tab-load=getPositions]")', 10)
            driver.click('[data-tab-load="getPositions"]')
            driver.wait('return [...document.querySelectorAll(".dw-field__info")].some(e=>e.getClientRects().length>0)', 15)
            shown = driver.execute('return [...document.querySelectorAll(".dw-field__info")].filter(e=>e.getClientRects().length>0).map(e=>[e.textContent.trim(),e.getBoundingClientRect().right<=document.documentElement.clientWidth])')
            check(shown == [[SALES_HINT, True], [SALES_HINT, True]], '%d px: sales price hints not visible inside the page: %s' % (width, shown))
            check(driver.execute('return document.documentElement.scrollWidth') <= width, '%d px: page wider than the viewport' % width)
            check(driver.execute('return window.dwErrors') == [], '%d px: JavaScript errors: %s' % (width, driver.execute('return window.dwErrors')))
    finally:
        driver.close()
    site.sql('UPDATE salesorder SET state = 105 WHERE id = %d' % order)
    check(sales_hints() == [], 'Finalized sales order still asks for prices: %s' % sales_hints())

    # A configured quote names the open price of an option on request in its configuration notes only.
    site.sql("""
INSERT INTO itemopt (parentid, optsetid, sku, title, price, ordering, clientid, deleted) VALUES (41, 0, 'OPT-R', 'Sonderlackierung', -1, 3, 1, 0);
INSERT INTO quote (id, quoteid, title, contactid, state, templateid, language, currency, clientid, deleted) VALUES (91, 0, 'Konfiguriert', 0, 100, 0, 'de_DE', 'EUR', 1, 0);
INSERT INTO quotepos (id, parentid, possetid, masterid, itemid, sku, title, price, cost, quantity, currency, ordering, clientid, deleted) VALUES
  (95, 91, 0, NULL, 41, 'EK-1', 'Verdichter mit EK', 1200, 800, 1, 'EUR', 1, 1, 0),
  (96, 91, 0, 95, 41, 'OPT-R', 'Sonderlackierung', 0, NULL, 1, 'EUR', 1, 1, 0);
""")
    admin.get('/sales/quote/edit/id/91')
    status, page = admin.request('/sales/position/index/parent/quote/type/pos/parentid/91', {}, {'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': admin.token})
    check(status == 200 and 'Preis für Sonderlackierung (OPT-R) noch offen.' in page, 'Configuration note of the open option price missing: %s' % status)
    check(re.findall(r'<div class="dw-field__info">([^<]*)</div>', page) == [], 'Option on request got a second hint: %s' % re.findall(r'<div class="dw-field__info">([^<]*)</div>', page))

    invoice = generate_from(82, 'invoice')
    check(sales('invoicepos', invoice) == [['EK-1', 'Verdichter mit EK', '1200.0000', '800.0000']], 'Invoice from the purchase order not priced at the sales price: %s' % sales('invoicepos', invoice))

    check(not site.errors(), 'PHP problems logged: %s' % site.errors()[:3])
    print('PASS: %d purchase price checks' % checks)
finally:
    site.close()
