"""Special prices of sales positions from a temporary installation.

Run with: python3 -B tests/documents/special-price-http.py (temporary MariaDB, Apache and PHP, synthetic data only).
An item a user adds as a main position of a sales document takes its special price when it is valid on the document
date (else today; both days of the period count, an empty end is open) and cheaper than the list price with the
customer's price rule. Special price and customer rule never combine: the position gets either the special price
without a rule or the list price with the rule "Kundenrabatt", whichever is cheaper. A position at the special price
names the list price under its price field while the document is a draft (checked in the browser at 390 and 1280 px);
a finalized document shows only its stored values. Outside the period, and for an invalid negative special price, the
list price applies. Purchase documents keep the purchase price, a sales order made from the quote keeps the prices of
the quote, and a finalized invoice stays unchanged."""
import importlib.util
import re
import sys
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'tests' / 'shops'))
from site_fixture import Client, Site  # noqa: E402

spec = importlib.util.spec_from_file_location('special_price_webdriver', ROOT / 'tests/site/accessibility-http.py')
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)

checks = 0
HINT = 'Sonderpreis, Listenpreis 1.000,00.'


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


site = Site()
try:
    template = int(site.sql('SELECT id FROM template WHERE clientid = 1 AND deleted = 0 ORDER BY id LIMIT 1').strip() or 0)
    quotes = []
    for doc, contact, date in [(51, 7000, '2026-12-01'), (52, 7000, '2026-12-31'), (53, 7000, '2027-01-01'), (54, 7000, '2026-11-30'), (55, 7001, '2026-12-15'), (56, 7002, '2026-12-15'), (57, 7000, None)]:
        quotes.append("INSERT INTO quote (id, quoteid, title, contactid, quotedate, state, templateid, language, currency, clientid, deleted) VALUES (%d, 0, 'Angebot %d', %d, %s, 100, %d, 'de_DE', 'EUR', 1, 0);" % (doc, doc, contact, "'%s'" % date if date else 'NULL', template))
    site.sql("""
INSERT INTO contact (id, contactid, catid, name1, priceruleamount, priceruleaction, clientid, deleted) VALUES
  (70, 7000, 0, 'Ohne Regel', NULL, NULL, 1, 0),
  (71, 7001, 0, 'Kleiner Rabatt', 10, 'bypercent', 1, 0),
  (72, 7002, 0, 'Großer Rabatt', 20, 'bypercent', 1, 0);
INSERT INTO item (id, catid, shopid, title, sku, price, specialprice, specialpricefrom, specialpriceuntil, cost, currency, clientid) VALUES
  (41, 0, 0, 'Verdichter Aktion', 'S-1', 1000, 850, '2026-12-01', '2026-12-31', 600, 'EUR', 1),
  (42, 0, 0, 'Verdichter offen', 'S-2', 1000, 900, NULL, NULL, 600, 'EUR', 1),
  (43, 0, 0, 'Teurer Sonderpreis', 'S-3', 1000, 1100, NULL, NULL, 600, 'EUR', 1),
  (44, 0, 0, 'Negativer Sonderpreis', 'S-4', 1000, -50, NULL, NULL, 600, 'EUR', 1);
%s
INSERT INTO purchaseorder (id, purchaseorderid, title, contactid, state, templateid, language, currency, clientid, deleted) VALUES (58, 0, 'Einkauf', 7000, 100, %d, 'de_DE', 'EUR', 1, 0);
INSERT INTO invoice (id, invoiceid, title, contactid, state, completed, templateid, language, currency, clientid, deleted) VALUES (59, 900, 'Festgeschrieben', 7000, 105, 1, %d, 'de_DE', 'EUR', 1, 0);
INSERT INTO invoice (id, invoiceid, title, contactid, state, completed, templateid, language, currency, clientid, deleted) VALUES (60, 901, 'Festgeschrieben zum Sonderpreis', 7000, 105, 1, %d, 'de_DE', 'EUR', 1, 0);
INSERT INTO invoicepos (id, parentid, possetid, itemid, sku, title, price, cost, quantity, taxrate, currency, ordering, clientid, deleted) VALUES
  (91, 59, 0, 41, 'S-1', 'Verdichter Aktion', 1000, 600, 1, 19, 'EUR', 1, 1, 0),
  (92, 60, 0, 42, 'S-2', 'Verdichter offen', 900, 600, 1, 19, 'EUR', 1, 1, 0);
""" % ('\n'.join(quotes), template, template, template))
    admin = Client(site)
    invoice = site.sql('SELECT invoiceid, state, subtotal, total FROM invoice WHERE id = 59; SELECT price, total FROM invoicepos WHERE id = 91')

    def add(module, parent, parentid, item):
        admin.get('/%s/%s/edit/id/%d' % (module, parent, parentid))
        status, answer = admin.ajax('/%s/position/add/setid/0/parent/%s/type/pos/parentid/%d' % (module, parent, parentid), {'itemid': item})
        check(status == 200 and answer.get('ok') is not False, '%s %d: item %d not added: %s %s' % (parent, parentid, item, status, answer))
        row = site.rows('SELECT id, price FROM %spos WHERE parentid = %d AND itemid = %d AND deleted = 0 ORDER BY id DESC LIMIT 1' % (parent, parentid, item))[0]
        rules = site.rows("SELECT IFNULL(title, '-'), amount, action FROM pricerulepos WHERE controller = '%spos' AND parentid = %s AND deleted = 0" % (parent, row[0]))
        return row[1], rules

    def hints(module, parent, parentid):
        status, page = admin.request('/%s/position/index/parent/%s/type/pos/parentid/%d' % (module, parent, parentid), {}, {'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': admin.token})
        check(status == 200, '%s %d positions did not load: %s' % (parent, parentid, status))
        return re.findall(r'<div class="dw-field__info">([^<]*)</div>', page)

    # The special price applies on both days of its period and not outside; an open period has no end.
    for doc, expected in [(51, '850.0000'), (52, '850.0000'), (53, '1000.0000'), (54, '1000.0000')]:
        price, rules = add('sales', 'quote', doc, 41)
        check(price == expected and rules == [], 'Quote %d: special price %s on its date: %s %s' % (doc, 'not applied' if expected == '850.0000' else 'applied outside its period', price, rules))
    price, rules = add('sales', 'quote', 57, 42)
    check(price == '900.0000' and rules == [], 'Quote without a date: open special price not applied today: %s %s' % (price, rules))
    price, rules = add('sales', 'quote', 57, 43)
    check(price == '1000.0000' and rules == [], 'A special price above the list price was taken: %s %s' % (price, rules))
    price, rules = add('sales', 'quote', 57, 44)
    check(price == '1000.0000' and rules == [], 'A negative special price was taken: %s %s' % (price, rules))
    # The hint is derived from the current item, so only drafts show it; a finalized document shows its stored values.
    check(hints('sales', 'quote', 57) == [HINT] and hints('sales', 'invoice', 60) == [], 'Special price hint missing in the draft or shown in the finalized invoice: %s %s' % (hints('sales', 'quote', 57), hints('sales', 'invoice', 60)))
    check(hints('sales', 'quote', 51) == [HINT] and hints('sales', 'quote', 53) == [], 'Special price hint missing or shown at the list price: %s %s' % (hints('sales', 'quote', 51), hints('sales', 'quote', 53)))

    # Special price against customer rule: the cheaper way, never both.
    price, rules = add('sales', 'quote', 55, 41)
    check(price == '850.0000' and rules == [], 'Special price 850 not preferred to 10 percent off 1000: %s %s' % (price, rules))
    price, rules = add('sales', 'quote', 56, 41)
    check(price == '1000.0000' and rules == [['Kundenrabatt', '20.0000', 'bypercent']], 'Customer rule of 20 percent not preferred to special price 850: %s %s' % (price, rules))
    check(hints('sales', 'quote', 56) == [], 'Special price hint shown at the list price with the customer rule: %s' % hints('sales', 'quote', 56))

    # The price stays editable by hand.
    position = site.value('SELECT id FROM quotepos WHERE parentid = 51 AND deleted = 0')
    admin.get('/sales/quote/edit/id/51')
    status, answer = admin.ajax('/sales/position/edit/id/%s/parent/quote/parentid/51' % position, {'price': '800'})
    check(status == 200 and answer.get('ok') is not False and site.value('SELECT price FROM quotepos WHERE id = %s' % position) == '800.0000', 'Special price not editable by hand: %s %s' % (status, answer))
    check(hints('sales', 'quote', 51) == [], 'Special price hint stayed after a price was entered: %s' % hints('sales', 'quote', 51))
    admin.ajax('/sales/position/edit/id/%s/parent/quote/parentid/51' % position, {'price': '850'})

    # Purchase documents keep the purchase price; a sales order made from the quote keeps its prices; finalized stays.
    price, rules = add('purchases', 'purchaseorder', 58, 41)
    check(price == '600.0000' and hints('purchases', 'purchaseorder', 58) == [], 'Purchase order took the special price: %s' % price)
    before = int(site.value('SELECT IFNULL(MAX(id), 0) FROM salesorder'))
    status, _ = admin.request('/sales/quote/generate/id/51/target/salesorder', {'_csrf': admin.token}, {'X-DEWAWI-CSRF': admin.token})
    order = int(site.value('SELECT IFNULL(MAX(id), 0) FROM salesorder'))
    check(status == 200 and order > before and site.rows('SELECT price FROM salesorderpos WHERE parentid = %d AND deleted = 0' % order) == [['850.0000']], 'Sales order from the quote changed the price: %s' % site.rows('SELECT price FROM salesorderpos WHERE parentid = %d' % order))
    check(site.sql('SELECT invoiceid, state, subtotal, total FROM invoice WHERE id = 59; SELECT price, total FROM invoicepos WHERE id = 91') == invoice, 'Finalized invoice changed')

    driver = browser.WebDriver()
    try:
        driver.navigate(site.erp + '/users/user/login')
        jar = next(handler.cookiejar for handler in admin.opener.handlers if isinstance(handler, urllib.request.HTTPCookieProcessor))
        for cookie in jar:
            driver.add_cookie(cookie.name, cookie.value)
        for width in [390, 1280]:
            driver.emulate_viewport(width)
            driver.navigate(site.erp + '/sales/quote/edit/id/52')
            driver.execute('window.dwErrors=[];window.addEventListener("error",function(e){dwErrors.push(String(e.message))})')
            driver.wait('return document.readyState==="complete" && !!document.querySelector("[data-tab-load=getPositions]")', 10)
            driver.click('[data-tab-load="getPositions"]')
            driver.wait('return [...document.querySelectorAll(".dw-field__info")].some(e=>e.getClientRects().length>0)', 15)
            shown = driver.execute('return [...document.querySelectorAll(".dw-field__info")].filter(e=>e.getClientRects().length>0).map(e=>[e.textContent.trim(),e.getBoundingClientRect().right<=document.documentElement.clientWidth])')
            check(shown == [[HINT, True]], '%d px: special price hint not visible inside the page: %s' % (width, shown))
            check(driver.execute('return document.documentElement.scrollWidth') <= width, '%d px: page wider than the viewport' % width)
            check(driver.execute('return window.dwErrors') == [], '%d px: JavaScript errors: %s' % (width, driver.execute('return window.dwErrors')))
    finally:
        driver.close()
    check(not site.errors(), 'PHP problems logged: %s' % site.errors()[:3])
    print('PASS: %d special price checks' % checks)
finally:
    site.close()
