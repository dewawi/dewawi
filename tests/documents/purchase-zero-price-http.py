"""Finalizing purchase documents at price 0 from a temporary installation.

Run with: python3 -B tests/documents/purchase-zero-price-http.py (temporary MariaDB, Apache and PHP, synthetic data only).
A purchase order or request is not finalized while a position of an item without a purchase price stands at 0: the
save names the position and asks for the price or a purchase price of 0 at the item (shown in the finish tab and after
the finalize button, checked in the browser at 390 and 1280 px), the draft stays a draft and can be
finalized once the price is entered. Deliberately free positions stay possible: an item with a purchase price of 0
(entered in the item form), a price set to 0 at a position of an item with a purchase price, a position without an
item and an option position. A finalized purchase order stays unchanged."""
import importlib.util
import sys
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'tests' / 'shops'))
from site_fixture import Client, Site  # noqa: E402

spec = importlib.util.spec_from_file_location('purchase_zero_price_webdriver', ROOT / 'tests/site/accessibility-http.py')
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)

checks = 0
ERROR = 'Position %d: Für diesen Artikel ist kein Einkaufspreis gepflegt. Tragen Sie den Preis ein. Ist die Position bewusst kostenlos, pflegen Sie am Artikel den Einkaufspreis 0.'


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


site = Site()
try:
    template = int(site.sql('SELECT id FROM template WHERE clientid = 1 AND deleted = 0 ORDER BY id LIMIT 1').strip() or 0)
    documents = []
    for doc, controller in [(52, 'purchaseorder'), (53, 'quoterequest'), (54, 'purchaseorder'), (55, 'purchaseorder'), (56, 'purchaseorder'), (57, 'purchaseorder')]:
        documents.append("INSERT INTO %s (id, %sid, title, contactid, state, templateid, language, currency, clientid, deleted) VALUES (%d, 0, 'Einkauf %d', 7000, 100, %d, 'de_DE', 'EUR', 1, 0);" % (controller, controller, doc, doc, template))
    site.sql("""
INSERT INTO contact (id, contactid, catid, name1, clientid, deleted) VALUES (70, 7000, 0, 'Lieferant', 1, 0);
INSERT INTO item (id, catid, shopid, title, sku, price, cost, currency, clientid) VALUES
  (41, 0, 0, 'Verdichter mit EK', 'EK-1', 1200, 800, 'EUR', 1),
  (42, 0, 0, 'Verdichter ohne EK', 'EK-N', 1000, NULL, 'EUR', 1),
  (44, 0, 0, 'Muster', 'EK-0', 10, NULL, 'EUR', 1);
%s
INSERT INTO purchaseorder (id, purchaseorderid, title, contactid, state, completed, templateid, language, currency, clientid, deleted) VALUES (58, 900, 'Bestellt', 7000, 105, 1, %d, 'de_DE', 'EUR', 1, 0);
INSERT INTO purchaseorderpos (id, parentid, possetid, masterid, itemid, sku, title, price, cost, quantity, taxrate, currency, ordering, clientid, deleted) VALUES
  (61, 52, 0, 0, 41, 'EK-1', 'Verdichter mit EK', 800, 800, 1, 19, 'EUR', 1, 1, 0),
  (62, 52, 0, 0, 42, 'EK-N', 'Verdichter ohne EK', 0, NULL, 1, 19, 'EUR', 2, 1, 0),
  (64, 54, 0, 0, 44, 'EK-0', 'Muster', 0, 0, 1, 19, 'EUR', 1, 1, 0),
  (65, 55, 0, 0, 41, 'EK-1', 'Verdichter mit EK', 0, 800, 1, 19, 'EUR', 1, 1, 0),
  (66, 56, 0, 0, 0, '', 'Musterlieferung', 0, NULL, 1, 19, 'EUR', 1, 1, 0),
  (67, 57, 0, 0, 42, 'EK-N', 'Verdichter ohne EK', 500, NULL, 1, 19, 'EUR', 1, 1, 0),
  (68, 57, 0, 67, 42, 'OPT-N', 'Schalldämmhaube', 0, NULL, 1, 19, 'EUR', 2, 1, 0),
  (69, 58, 0, 0, 42, 'EK-N', 'Verdichter ohne EK', 0, NULL, 1, 19, 'EUR', 1, 1, 0);
INSERT INTO quoterequestpos (id, parentid, possetid, masterid, itemid, sku, title, price, cost, quantity, taxrate, currency, ordering, clientid, deleted) VALUES
  (63, 53, 0, 0, 42, 'EK-N', 'Verdichter ohne EK', 0, NULL, 1, 19, 'EUR', 1, 1, 0);
""" % ('\n'.join(documents), template))
    admin = Client(site)

    def finalize(controller, doc):
        admin.get('/purchases/%s/edit/id/%d' % (controller, doc))
        status, answer = admin.ajax('/purchases/%s/save/id/%d' % (controller, doc), {'_csrf': admin.token})
        number = site.sql('SELECT %sid FROM %s WHERE id = %d' % (controller, controller, doc)).strip()
        return status, answer, number

    # Positions of items without a purchase price block the binding document.
    for controller, doc, position in [('purchaseorder', 52, 2), ('quoterequest', 53, 1)]:
        status, answer, number = finalize(controller, doc)
        errors = [issue.get('text') for issue in answer.get('validation', {}).get('errors', [])]
        check(status == 422 and errors == [ERROR % position], '%s %d at price 0 without a purchase price not refused: %s %s' % (controller, doc, status, answer))
        check(number == '0', '%s %d got a number although it was refused: %s' % (controller, doc, number))

    # The finish tab names the position, and the finalize button leaves the request a draft.
    driver = browser.WebDriver()
    try:
        driver.navigate(site.erp + '/users/user/login')
        jar = next(handler.cookiejar for handler in admin.opener.handlers if isinstance(handler, urllib.request.HTTPCookieProcessor))
        for cookie in jar:
            driver.add_cookie(cookie.name, cookie.value)
        for width in [390, 1280]:
            driver.emulate_viewport(width)
            driver.navigate(site.erp + '/purchases/quoterequest/edit/id/53')
            driver.execute('window.dwErrors=[];window.addEventListener("error",function(e){dwErrors.push(String(e.message))})')
            driver.wait('return document.readyState==="complete" && !!document.querySelector("[data-tab-load=previewPdf]")', 10)
            driver.click('[data-tab-load="previewPdf"]')
            visible = 'return [...document.querySelectorAll(".dw-document-validation__issues li")].filter(e=>e.getClientRects().length>0).map(e=>[e.textContent.trim(),e.getBoundingClientRect().right<=document.documentElement.clientWidth])'
            driver.wait('return [...document.querySelectorAll(".dw-document-validation__issues li")].some(e=>e.getClientRects().length>0)', 15)
            shown = driver.execute(visible)
            check([ERROR % 1, True] in shown, '%d px: purchase price error not visible in the finish tab: %s' % (width, shown))
            driver.click('[data-document-finalize]')
            driver.wait('return !!document.querySelector("#messages") && document.querySelector("#messages").textContent.trim()!==""', 15)
            check([ERROR % 1, True] in driver.execute(visible), '%d px: purchase price error gone after the finalize button' % width)
            check(driver.execute('return document.documentElement.scrollWidth') <= width, '%d px: page wider than the viewport' % width)
            check(driver.execute('return window.dwErrors') == [], '%d px: JavaScript errors: %s' % (width, driver.execute('return window.dwErrors')))
    finally:
        driver.close()
    check(site.sql('SELECT quoterequestid FROM quoterequest WHERE id = 53').strip() == '0', 'Quote request got a number through the finalize button')

    # The entered price lets the order be finalized.
    admin.get('/purchases/purchaseorder/edit/id/52')
    status, answer = admin.ajax('/purchases/position/edit/id/62/parent/purchaseorder/parentid/52', {'price': '650'})
    check(status == 200 and answer.get('ok') is not False, 'Purchase price not saved: %s %s' % (status, answer))
    status, answer, number = finalize('purchaseorder', 52)
    check(status == 200 and answer.get('ok') is True and number not in ('', '0'), 'Purchase order with prices not finalized: %s %s %s' % (status, answer, number))

    # A purchase price of 0 entered in the item form makes a deliberately free position.
    admin.get('/items/item/edit/id/44')
    status, answer = admin.ajax('/items/item/edit/id/44', {'cost': '0'})
    check(status == 200 and site.sql('SELECT cost FROM item WHERE id = 44').strip() == '0.0000', 'Purchase price 0 not stored at the item: %s %s' % (status, answer))
    for doc, case in [(54, 'item with a purchase price of 0'), (55, 'price set to 0 for an item with a purchase price'), (56, 'position without an item'), (57, 'option position')]:
        status, answer, number = finalize('purchaseorder', doc)
        check(status == 200 and answer.get('ok') is True and number not in ('', '0'), 'Free position refused (%s): %s %s %s' % (case, status, answer, number))

    # A finalized purchase order is not checked again: its number, state and price 0 stay as they were.
    check(site.sql('SELECT purchaseorderid, state, completed FROM purchaseorder WHERE id = 58; SELECT price FROM purchaseorderpos WHERE id = 69').split() == ['900', '105', '1', '0.0000'], 'Finalized purchase order changed')
    check(site.errors() == [], 'PHP errors: %s' % site.errors())
finally:
    site.close()

print('PASS: %d purchase zero price checks' % checks)
