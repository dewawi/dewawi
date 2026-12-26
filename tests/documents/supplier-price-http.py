"""Supplier prices of new purchase positions from a temporary installation.

Run with: python3 -B tests/documents/supplier-price-http.py (temporary MariaDB, Apache and PHP, synthetic data only).
An item taken up as a new position of a quote request or purchase order is priced at the price of the document's
supplier: a supplier row of the item for that contact, of the own tenant only, valid on the document date, in the
document currency and counted in the item's unit, with the highest minimum quantity reached. The supplier's order number
leads the position description. Without such a row, or with two equally fitting ones, the item's general purchase price
applies; users who may view purchase prices see under the price which one applies and why, without prices of other
suppliers. Supplier terms have no effect; manual prices, copies, conversions, finalized and existing documents stay
unchanged. Checked in the browser at 390 and 1280 px."""
import importlib.util
import re
import sys
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'tests' / 'shops'))
from site_fixture import Client, Site  # noqa: E402

spec = importlib.util.spec_from_file_location('supplier_price_webdriver', ROOT / 'tests/site/accessibility-http.py')
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)

checks = 0
OPEN = 'Preis des Lieferanten, ohne Enddatum.'
UNTIL = 'Preis des Lieferanten, gültig bis 31.12.2099.'
UNIT = 'Allgemeiner Einkaufspreis: Der Preis des Lieferanten gilt je Einheit des Artikels, die Position hat eine andere Einheit.'
DATE = 'Allgemeiner Einkaufspreis: Der Preis des Lieferanten gilt am Belegdatum nicht.'
CURRENCY = 'Allgemeiner Einkaufspreis: Der Lieferant hat keinen Preis in der Belegwährung.'
QUANTITY = 'Allgemeiner Einkaufspreis: Die Mindestmenge des Lieferanten ist nicht erreicht.'
TIE = 'Allgemeiner Einkaufspreis: Für diesen Lieferanten passen mehrere Preise gleich gut. Bitte den Preis prüfen.'
MISSING = 'Am Artikel ist kein Einkaufspreis gepflegt. Bitte Preis eintragen.'


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


site = Site()
try:
    template = int(site.sql('SELECT id FROM template WHERE clientid = 1 AND deleted = 0 ORDER BY id LIMIT 1').strip() or 0)
    site.sql("""
INSERT INTO uom (id, title, ordering, `default`, clientid, deleted) VALUES (9, 'Karton', 9, 0, 1, 1);
INSERT INTO contact (id, contactid, catid, name1, clientid, deleted) VALUES (71, 7100, 0, 'Lieferant A', 1, 0), (72, 7200, 0, 'Lieferant B', 1, 0);
INSERT INTO item (id, catid, shopid, title, sku, description, price, cost, currency, uomid, clientid) VALUES
  (41, 0, 0, 'Ventil', 'V-1', 'Messing', 150, 100, 'EUR', 1, 1),
  (42, 0, 0, 'Abgelaufen', 'V-2', '', 150, 100, 'EUR', 1, 1),
  (43, 0, 0, 'Dollar', 'V-3', '', 150, 100, 'EUR', 1, 1),
  (44, 0, 0, 'Gleichstand', 'V-4', '', 150, 100, 'EUR', 1, 1),
  (45, 0, 0, 'Mindestmenge', 'V-5', '', 150, 100, 'EUR', 1, 1),
  (46, 0, 0, 'Staffel', 'V-6', '', 150, 100, 'EUR', 1, 1),
  (47, 0, 0, 'Alte Einheit', 'V-7', '', 150, 100, 'EUR', 9, 1),
  (48, 0, 0, 'Anderer Lieferant', 'V-8', '', 150, 100, 'EUR', 1, 1),
  (49, 0, 0, 'Fremder Mandant', 'V-9', '', 150, 100, 'EUR', 1, 1),
  (50, 0, 0, 'Ohne Einheit', 'V-10', '', 150, NULL, 'EUR', 0, 1),
  (51, 0, 0, 'Künftig', 'V-11', '', 150, 100, 'EUR', 1, 1);
INSERT INTO itemsupplier (clientid, itemid, contactid, suppliersku, cost, currency, minorderqty, validfrom, validuntil, created, deleted) VALUES
  (1, 41, 71, 'A-41', 80, 'EUR', NULL, NULL, NULL, NOW(), 0),
  (1, 41, 72, 'B-41', 20, 'EUR', NULL, NULL, NULL, NOW(), 0),
  (1, 41, 71, 'A-ALT', 10, 'EUR', NULL, NULL, NULL, NOW(), 1),
  (1, 42, 71, NULL, 70, 'EUR', NULL, '2020-01-01', '2020-12-31', NOW(), 0),
  (1, 43, 71, NULL, 60, 'USD', NULL, NULL, NULL, NOW(), 0),
  (1, 44, 71, NULL, 50, 'EUR', NULL, NULL, NULL, NOW(), 0),
  (1, 44, 71, NULL, 55, 'EUR', 0, NULL, NULL, NOW(), 0),
  (1, 45, 71, NULL, 40, 'EUR', 10, NULL, NULL, NOW(), 0),
  (1, 46, 71, NULL, 48, 'EUR', 0, NULL, NULL, NOW(), 0),
  (1, 46, 71, 'A-46', 47, 'EUR', 1, NULL, '2099-12-31', NOW(), 0),
  (1, 46, 71, NULL, 30, 'EUR', 5, NULL, NULL, NOW(), 0),
  (1, 47, 71, NULL, 35, 'EUR', NULL, NULL, NULL, NOW(), 0),
  (1, 48, 72, NULL, 30, 'EUR', NULL, NULL, NULL, NOW(), 0),
  (1, 50, 71, NULL, 25, 'EUR', NULL, NULL, NULL, NOW(), 0),
  (1, 51, 71, NULL, 65, 'EUR', NULL, '2099-01-01', NULL, NOW(), 0);
SET FOREIGN_KEY_CHECKS = 0;
INSERT INTO itemsupplier (clientid, itemid, contactid, suppliersku, cost, currency, created, deleted) VALUES (2, 49, 71, 'X-49', 5, 'EUR', NOW(), 0);
SET FOREIGN_KEY_CHECKS = 1;
INSERT INTO supplierterms (clientid, contactid, type, value, created, deleted) VALUES (1, 71, 'discount', 50, NOW(), 0);
INSERT INTO purchaseorder (id, purchaseorderid, title, contactid, state, templateid, language, currency, clientid, deleted) VALUES
  (53, 0, 'Bestellung', 7100, 100, %(t)d, 'de_DE', 'EUR', 1, 0),
  (55, 900, 'Festgeschrieben', 7100, 105, %(t)d, 'de_DE', 'EUR', 1, 0),
  (56, 0, 'Englisch', 7100, 100, %(t)d, 'en_US', 'EUR', 1, 0);
INSERT INTO quoterequest (id, quoterequestid, title, contactid, state, templateid, language, currency, quoterequestdate, clientid, deleted) VALUES
  (54, 0, 'Anfrage', 7100, 100, %(t)d, 'de_DE', 'EUR', '2020-06-01', 1, 0);
INSERT INTO purchaseorderpos (id, parentid, possetid, itemid, sku, title, description, price, cost, quantity, taxrate, currency, uom, ordering, clientid, deleted) VALUES
  (91, 53, 0, 41, 'V-1', 'Ventil', 'Messing', 100, 100, 1, 19, 'EUR', 'Stück', 1, 1, 0),
  (92, 55, 0, 41, 'V-1', 'Ventil', 'Messing', 80, 80, 1, 19, 'EUR', 'Stück', 1, 1, 0);
""" % {'t': template})
    admin = Client(site)
    existing = site.sql('SELECT id, sku, description, price, cost FROM purchaseorderpos WHERE id IN (91, 92) ORDER BY id; SELECT state, subtotal, total FROM purchaseorder WHERE id = 55')

    def permit(rights):
        if rights is None:
            site.sql("UPDATE permission SET items = JSON_REMOVE(items, '$.purchaseprice') WHERE userid = 1")
        else:
            site.sql("UPDATE permission SET items = JSON_SET(items, '$.purchaseprice', JSON_ARRAY(%s)) WHERE userid = 1" % ','.join("'%s'" % right for right in rights))

    def add(parent, parentid, item):
        admin.get('/purchases/%s/edit/id/%d' % (parent, parentid))
        status, answer = admin.ajax('/purchases/position/add/setid/0/parent/%s/type/pos/parentid/%d' % (parent, parentid), {'itemid': item})
        check(status == 200 and answer.get('ok') is True, '%s %d: item %d not added: %s %s' % (parent, parentid, item, status, answer))
        return site.rows('SELECT id, price, cost, description, uom FROM %spos WHERE parentid = %d AND itemid = %d AND deleted = 0 ORDER BY id DESC LIMIT 1' % (parent, parentid, item))[0]

    def infos(parent, parentid):
        status, page = admin.request('/purchases/position/index/parent/%s/type/pos/parentid/%d' % (parent, parentid), {}, {'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': admin.token})
        check(status == 200, '%s %d positions did not load: %s' % (parent, parentid, status))
        found = {}
        for block in re.split(r'(?=<article\s+class="dw-position-card is-master")', page):
            position = re.search(r'data-id="(\d+)"', block)
            if block.startswith('<article') and position:
                found[int(position.group(1))] = re.findall(r'<div class="dw-field__info">([^<]*)</div>', block)
        return found

    # The supplier's valid price in the document currency, the highest reached minimum quantity and the order number.
    cases = [(41, '80.0000', 'Ihre Art.-Nr.: A-41\\nMessing', [OPEN]), (42, '100.0000', '', [DATE]), (43, '100.0000', '', [CURRENCY]),
             (44, '100.0000', '', [TIE]), (45, '100.0000', '', [QUANTITY]), (46, '47.0000', 'Ihre Art.-Nr.: A-46', [UNTIL]),
             (47, '100.0000', '', [UNIT]), (48, '100.0000', '', []), (49, '100.0000', '', []), (50, '25.0000', '', [OPEN]), (51, '100.0000', '', [DATE])]
    added = {}
    for item, price, description, hint in cases:
        row = add('purchaseorder', 53, item)
        added[item] = int(row[0])
        check(row[1] == price and row[2] == price and row[3] == description, 'Item %d: wrong supplier price or description: %s' % (item, row))
    check(site.rows('SELECT uom FROM purchaseorderpos WHERE id = %d' % added[47]) == [['Stück']], 'Item with an unknown unit did not get the default unit')
    shown = infos('purchaseorder', 53)
    for item, price, description, hint in cases:
        check(shown.get(added[item]) == hint, 'Item %d: wrong hint under the price: %s' % (item, shown.get(added[item])))
    check(shown.get(91) == [], 'Existing position names a supplier price: %s' % shown.get(91))
    for text in shown.values():
        check(not any(other in ' '.join(text) for other in ['20,00', '20.00', 'B-41', 'Lieferant B']), 'A hint names another supplier: %s' % text)

    # The document date decides the validity: a quote request dated 2020 takes the then valid price.
    row = add('quoterequest', 54, 42)
    check(row[1] == '70.0000' and infos('quoterequest', 54).get(int(row[0])) == ['Preis des Lieferanten, gültig bis 31.12.2020.'], 'Quote request ignores its date: %s' % row)
    # The order number follows the document language.
    row = add('purchaseorder', 56, 41)
    check(row[3] == 'Your item no.: A-41\\nMessing', 'Order number not in the document language: %s' % row)

    # Without the right to view purchase prices the price applies the same, but no hint names it.
    for rights in [[], ['edit']]:
        permit(rights)
        row = add('purchaseorder', 53, 41)
        check(row[1] == '80.0000', 'Supplier price depends on the view right: %s' % row)
        shown = infos('purchaseorder', 53)
        check(all(MISSING not in text and not any(t.startswith(('Preis des Lieferanten', 'Allgemeiner Einkaufspreis')) for t in text) for text in shown.values()), 'Supplier hint shown without the right %s: %s' % (rights, shown))
        site.sql('UPDATE purchaseorderpos SET deleted = 1 WHERE id = %s' % row[0])
    permit(['view'])

    # A manual price ends the hint; a copy and a conversion keep prices; finalized and existing positions stay unchanged.
    admin.get('/purchases/purchaseorder/edit/id/53')
    site.sql('UPDATE purchaseorderpos SET price = 77 WHERE id = %d' % added[41])
    check(infos('purchaseorder', 53).get(added[41]) == [], 'Manual price still named as the supplier price')
    status, answer = admin.ajax('/purchases/position/copy/id/91/parent/purchaseorder/type/pos/parentid/53', {})
    copied = site.rows('SELECT price, cost, description FROM purchaseorderpos WHERE parentid = 53 AND itemid = 41 AND deleted = 0 ORDER BY id DESC LIMIT 1')
    check(status == 200 and answer.get('ok') is not False and copied == [['100.0000', '100.0000', 'Messing']], 'Copy changed the price: %s %s' % (answer, copied))
    before = int(site.value('SELECT IFNULL(MAX(id), 0) FROM quoterequest'))
    status, _ = admin.request('/purchases/purchaseorder/generate/id/53/target/quoterequest', {'_csrf': admin.token}, {'X-DEWAWI-CSRF': admin.token})
    request = int(site.value('SELECT IFNULL(MAX(id), 0) FROM quoterequest'))
    converted = sorted(site.rows('SELECT itemid, price FROM quoterequestpos WHERE parentid = %d AND deleted = 0' % request))
    check(status == 200 and request > before and converted == sorted(site.rows('SELECT itemid, price FROM purchaseorderpos WHERE parentid = 53 AND deleted = 0')), 'Conversion changed prices: %s %s' % (status, converted))
    check(infos('purchaseorder', 55) == {92: []}, 'Finalized order names a supplier price: %s' % infos('purchaseorder', 55))
    check(site.sql('SELECT id, sku, description, price, cost FROM purchaseorderpos WHERE id IN (91, 92) ORDER BY id; SELECT state, subtotal, total FROM purchaseorder WHERE id = 55') == existing, 'Existing positions changed')

    driver = browser.WebDriver()
    try:
        driver.navigate(site.erp + '/users/user/login')
        jar = next(handler.cookiejar for handler in admin.opener.handlers if isinstance(handler, urllib.request.HTTPCookieProcessor))
        for cookie in jar:
            driver.add_cookie(cookie.name, cookie.value)
        for width in [390, 1280]:
            driver.emulate_viewport(width)
            driver.navigate(site.erp + '/purchases/purchaseorder/edit/id/53')
            driver.execute('window.dwErrors=[];window.addEventListener("error",function(e){dwErrors.push(String(e.message))})')
            driver.wait('return document.readyState==="complete" && !!document.querySelector("[data-tab-load=getPositions]")', 10)
            driver.click('[data-tab-load="getPositions"]')
            driver.wait('return [...document.querySelectorAll(".dw-field__info")].some(e=>e.getClientRects().length>0)', 15)
            shown = driver.execute('return [...document.querySelectorAll(".dw-field__info")].filter(e=>e.getClientRects().length>0).map(e=>[e.textContent.trim(),e.getBoundingClientRect().right<=document.documentElement.clientWidth])')
            texts = [text for text, _ in shown]
            check(all(hint in texts for hint in [UNTIL, TIE, UNIT, OPEN]) and all(inside for _, inside in shown), '%d px: hints not visible inside the page: %s' % (width, shown))
            check(driver.execute('return document.documentElement.scrollWidth') <= width and driver.execute('return window.dwErrors') == [], '%d px: page wider or with errors' % width)
    finally:
        driver.close()
    check(not site.errors(), 'PHP problems logged: %s' % site.errors()[:3])
    print('PASS: %d supplier price checks' % checks)
finally:
    site.close()
