"""Purchase price, gross profit and margin of document positions by the purchase price permission, temporary installation.

Run with: python3 -B tests/documents/purchase-price-permission-http.py (temporary MariaDB, Apache and PHP, synthetic data
only). The positions of quotes, processes and purchase orders show the purchase price, gross profit and margin of each
position only to users with the view permission for purchase prices; without an own entry the item permission decides,
as before. The price of a purchase order position stays the document price and stays visible. A position save never
writes a purchase price, and the positions of another tenant's document stay out of reach. Checked in the browser at 390
and 1280 px."""
import importlib.util
import sys
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'tests' / 'shops'))
from site_fixture import Client, Site  # noqa: E402

spec = importlib.util.spec_from_file_location('purchase_price_permission_webdriver', ROOT / 'tests/site/accessibility-http.py')
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)

checks = 0
COST = '617,00'
DOCUMENTS = [('sales', 'quote', 51), ('processes', 'process', 52), ('purchases', 'purchaseorder', 53)]


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


site = Site()
try:
    template = int(site.sql('SELECT id FROM template WHERE clientid = 1 AND deleted = 0 ORDER BY id LIMIT 1').strip() or 0)
    site.sql("""
INSERT INTO contact (id, contactid, catid, name1, clientid, deleted) VALUES (70, 7000, 0, 'Kunde', 1, 0);
INSERT INTO item (id, catid, shopid, title, sku, price, cost, currency, clientid) VALUES (41, 0, 0, 'Verdichter', 'K-1', 1000, 617, 'EUR', 1);
INSERT INTO quote (id, quoteid, title, contactid, state, templateid, language, currency, clientid, deleted) VALUES
  (51, 0, 'Angebot', 7000, 100, %(t)d, 'de_DE', 'EUR', 1, 0),
  (54, 0, 'Fremdes Angebot', 7000, 100, %(t)d, 'de_DE', 'EUR', 2, 0);
INSERT INTO process (id, title, contactid, state, clientid, deleted) VALUES (52, 'Vorgang', 7000, 100, 1, 0);
INSERT INTO purchaseorder (id, purchaseorderid, title, contactid, state, templateid, language, currency, clientid, deleted) VALUES
  (53, 0, 'Bestellung', 7000, 100, %(t)d, 'de_DE', 'EUR', 1, 0);
INSERT INTO quotepos (id, parentid, possetid, itemid, sku, title, price, cost, quantity, taxrate, currency, ordering, clientid, deleted) VALUES
  (91, 51, 0, 41, 'K-1', 'Verdichter', 1000, 617, 1, 19, 'EUR', 1, 1, 0),
  (94, 54, 0, 41, 'K-1', 'Verdichter', 1000, 617, 1, 19, 'EUR', 1, 2, 0);
INSERT INTO processpos (id, parentid, possetid, itemid, sku, title, price, cost, quantity, taxrate, currency, ordering, clientid, deleted) VALUES
  (92, 52, 0, 41, 'K-1', 'Verdichter', 1000, 617, 1, 19, 'EUR', 1, 1, 0);
INSERT INTO purchaseorderpos (id, parentid, possetid, itemid, sku, title, price, cost, quantity, taxrate, currency, ordering, clientid, deleted) VALUES
  (93, 53, 0, 41, 'K-1', 'Verdichter', 588, 617, 1, 19, 'EUR', 1, 1, 0);
""" % {'t': template})
    admin = Client(site)

    def permit(rights):
        if rights is None:
            site.sql("UPDATE permission SET items = JSON_REMOVE(items, '$.purchaseprice') WHERE userid = 1")
        else:
            site.sql("UPDATE permission SET items = JSON_SET(items, '$.purchaseprice', JSON_ARRAY(%s)) WHERE userid = 1" % ','.join("'%s'" % right for right in rights))

    def positions(module, parent, parentid):
        admin.get('/%s/%s/edit/id/%d' % (module, parent, parentid))
        status, page = admin.request('/%s/position/index/parent/%s/type/pos/parentid/%d' % (module, parent, parentid), {}, {'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': admin.token})
        return status, page

    # Without an own entry the item permission decides, as before: everyone with items sees purchase price and margin.
    for rights, visible, case in [(None, True, 'without an own entry'), (['view'], True, 'with the view permission'), ([], False, 'without the permission'), (['edit'], False, 'with edit but without view')]:
        permit(rights)
        for module, parent, parentid in DOCUMENTS:
            status, page = positions(module, parent, parentid)
            check(status == 200, '%s %d: positions did not load %s: %s' % (parent, parentid, case, status))
            shown = 'dw-position-calculation' in page and COST in page and 'Marge' in page
            hidden = 'dw-position-calculation' not in page and COST not in page and 'Rohertrag' not in page and 'Einkaufspreis fehlt' not in page
            check(shown if visible else hidden, '%s %d: purchase price and margin %s %s' % (parent, parentid, 'missing' if visible else 'shown', case))
    # The price of a purchase order position is the document price and stays visible.
    status, page = positions('purchases', 'purchaseorder', 53)
    check('588.0000' in page or '588,00' in page, 'Purchase order position price not shown without the purchase price permission')

    # A position save never writes the purchase price, with or without the permission: the field is refused as unknown.
    for rights in [[], ['view', 'edit']]:
        permit(rights)
        admin.get('/sales/quote/edit/id/51')
        status, answer = admin.ajax('/sales/position/edit/id/91/parent/quote/parentid/51', {'cost': '1', 'quantity': '2'})
        check(status in (200, 403) and answer.get('ok') is not True and site.value('SELECT cost FROM quotepos WHERE id = 91') == '617.0000', 'Position save wrote the purchase price: %s %s' % (status, answer))

    # Another tenant's document shows no positions and no purchase price.
    permit(['view'])
    status, page = positions('sales', 'quote', 54)
    check(COST not in page and 'Verdichter' not in page, "Another tenant's positions or purchase price shown: %s" % status)

    driver = browser.WebDriver()
    try:
        driver.navigate(site.erp + '/users/user/login')
        jar = next(handler.cookiejar for handler in admin.opener.handlers if isinstance(handler, urllib.request.HTTPCookieProcessor))
        for cookie in jar:
            driver.add_cookie(cookie.name, cookie.value)
        for rights, visible in [([], False), (['view'], True)]:
            permit(rights)
            for width in [390, 1280]:
                driver.emulate_viewport(width)
                driver.navigate(site.erp + '/sales/quote/edit/id/51')
                driver.execute('window.dwErrors=[];window.addEventListener("error",function(e){dwErrors.push(String(e.message))})')
                driver.wait('return document.readyState==="complete" && !!document.querySelector("[data-tab-load=getPositions]")', 10)
                driver.click('[data-tab-load="getPositions"]')
                driver.wait('return !!document.querySelector(".dw-position-total")', 15)
                shown = driver.execute('return [...document.querySelectorAll(".dw-position-calculation")].filter(e=>e.getClientRects().length>0).map(e=>e.getBoundingClientRect().right<=document.documentElement.clientWidth)')
                check(shown == ([True] if visible else []), '%d px: purchase price block %s: %s' % (width, 'not visible inside the page' if visible else 'shown without the permission', shown))
                check(driver.execute('return document.documentElement.scrollWidth') <= width, '%d px: page wider than the viewport' % width)
                check(driver.execute('return window.dwErrors') == [], '%d px: JavaScript errors: %s' % (width, driver.execute('return window.dwErrors')))
    finally:
        driver.close()
    check(not site.errors(), 'PHP problems logged: %s' % site.errors()[:3])
    print('PASS: %d purchase price permission checks' % checks)
finally:
    site.close()
