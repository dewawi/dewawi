"""Customer price rule of sales positions from a temporary installation.

Run with: python3 -B tests/documents/customer-discount-http.py (temporary MariaDB, Apache and PHP, synthetic data only).
An item a user adds as a main position of a sales document gets the price rule of the document's customer once, as the
position rule "Kundenrabatt", shown in the price rules of the position (checked in the browser at 390 and 1280 px) and
counted in the totals. Saving the position again adds none. Option positions follow only through the main position
setting; purchase documents, copies, conversions and sales orders taken over from a shop order get no customer rule.
A customer without a rule, a rule amount of 0, a discount above 100 percent, a fixed discount of at least the list
price, a deleted contact and a contact of another client give none. A child client takes the rule from the contacts it
shares with its parent. A change of the customer recalculates nothing, a finalized document stays unchanged, and the
contact form stores the rule amount as a number between 0 and 99999999.99 (shown with its stored value as before, an
emptied field is none) and refuses text."""
import importlib.util
import json
import re
import sys
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'tests' / 'shops'))
from site_fixture import Client, Site  # noqa: E402

spec = importlib.util.spec_from_file_location('customer_discount_webdriver', ROOT / 'tests/site/accessibility-http.py')
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)

checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


def rules(site, controller, positions):
    if not positions:
        return []
    return site.rows("SELECT parentid, IFNULL(title, '-'), amount, action FROM pricerulepos WHERE module = 'sales' AND controller = '%s' AND parentid IN (%s) AND deleted = 0 ORDER BY parentid, id" % (controller, ','.join(map(str, positions))))


def ids(site, table, parentid, where=''):
    return [int(value) for value in site.sql('SELECT id FROM %s WHERE parentid = %d AND deleted = 0 %s ORDER BY id' % (table, parentid, where)).split()]


site = Site()
try:
    template = int(site.sql('SELECT id FROM template WHERE clientid = 1 AND deleted = 0 ORDER BY id LIMIT 1').strip() or 0)
    documents = []
    for doc, table, contact in [(51, 'quote', 7000), (53, 'quote', 7001), (54, 'quote', 7002), (55, 'quote', 7003), (56, 'quote', 7100), (58, 'quote', 7005), (60, 'quote', 7006), (62, 'quote', 7007), (63, 'quote', 7008)]:
        documents.append("INSERT INTO %s (id, %sid, title, contactid, state, templateid, language, currency, clientid, deleted) VALUES (%d, 0, 'Kunde %d', %d, 100, %d, 'de_DE', 'EUR', 1, 0);" % (table, table, doc, contact, contact, template))
    site.sql("""
INSERT INTO contact (id, contactid, catid, name1, priceruleamount, priceruleaction, clientid, deleted) VALUES
  (70, 7000, 0, 'Rabattkunde', 10, 'bypercent', 1, 0),
  (71, 7001, 0, 'Ohne Regel', NULL, NULL, 1, 0),
  (72, 7002, 0, 'Regel 0', 0, 'bypercent', 1, 0),
  (73, 7003, 0, 'Gelöscht', 10, 'bypercent', 1, 1),
  (74, 7004, 0, 'Neuer Kunde', 20, 'bypercent', 1, 0),
  (75, 7100, 0, 'Fremder Kunde', 30, 'bypercent', 2, 0),
  (76, 7005, 0, 'Über 100 Prozent', 150, 'bypercent', 1, 0),
  (79, 7006, 0, 'Betrag gleich Listenpreis', 1000, 'byfixed', 1, 0),
  (80, 7007, 0, 'Betrag über Listenpreis', 1200, 'byfixed', 1, 0),
  (81, 7008, 0, 'Fester Rabatt', 100, 'byfixed', 1, 0);
INSERT INTO item (id, catid, shopid, title, sku, price, cost, currency, clientid) VALUES
  (41, 0, 0, 'Verdichter', 'K-1', 1000, 600, 'EUR', 1);
INSERT INTO itemopt (id, parentid, optsetid, sku, title, price, ordering, clientid, deleted) VALUES (81, 41, 0, 'OPT-H', 'Haube', 200, 1, 1, 0);
%s
INSERT INTO purchaseorder (id, purchaseorderid, title, contactid, state, templateid, language, currency, clientid, deleted) VALUES (52, 0, 'Einkauf', 7000, 100, %d, 'de_DE', 'EUR', 1, 0);
INSERT INTO invoice (id, invoiceid, title, contactid, state, completed, templateid, language, currency, clientid, deleted) VALUES (57, 900, 'Festgeschrieben', 7000, 105, 1, %d, 'de_DE', 'EUR', 1, 0);
INSERT INTO invoicepos (id, parentid, possetid, itemid, sku, title, price, cost, quantity, taxrate, currency, ordering, clientid, deleted) VALUES (91, 57, 0, 41, 'K-1', 'Verdichter', 1000, 600, 1, 19, 'EUR', 1, 1, 0);
""" % ('\n'.join(documents), template, template))
    admin = Client(site)
    invoice = site.sql('SELECT invoiceid, state, completed, subtotal, total FROM invoice WHERE id = 57; SELECT price, total FROM invoicepos WHERE id = 91')

    def add(module, parent, parentid, values, path=''):
        admin.get('/%s/%s/edit/id/%d' % (module, parent, parentid))
        status, answer = admin.ajax('/%s/position/add/setid/0/parent/%s/type/pos/parentid/%d%s' % (module, parent, parentid, path), values)
        check(status == 200 and answer.get('ok') is not False, '%s %d: position not added: %s %s' % (parent, parentid, status, answer))

    # The customer's rule becomes the rule of the added item position, once, and counts in the totals.
    add('sales', 'quote', 51, {'itemid': 41})
    [first] = ids(site, 'quotepos', 51)
    check(rules(site, 'quotepos', [first]) == [[str(first), 'Kundenrabatt', '10.0000', 'bypercent']], 'Customer rule not taken over once: %s' % rules(site, 'quotepos', [first]))
    check(float(site.sql('SELECT subtotal FROM quote WHERE id = 51').strip()) == 900, 'Customer rule not counted in the quote: %s' % site.sql('SELECT subtotal FROM quote WHERE id = 51'))
    admin.get('/sales/quote/edit/id/51')
    status, answer = admin.ajax('/sales/position/edit/id/%d/parent/quote/parentid/51' % first, {'quantity': '2'})
    check(status == 200 and answer.get('ok') is not False and len(rules(site, 'quotepos', [first])) == 1, 'Saving the position changed its rules: %s %s' % (answer, rules(site, 'quotepos', [first])))

    # An option position follows only through the main position setting.
    add('sales', 'quote', 51, {}, '/optionid/81/masterid/%d' % first)
    option = [position for position in ids(site, 'quotepos', 51) if position != first]
    check(len(option) == 1 and rules(site, 'quotepos', option) == [], 'Option position got its own rule: %s' % rules(site, 'quotepos', option))

    # No rule from a customer without one, a rule of 0, a deleted contact or a contact of another client.
    for doc, case in [(53, 'customer without a rule'), (54, 'rule amount 0'), (55, 'deleted contact'), (56, 'contact of another client'), (58, 'discount above 100 percent'), (60, 'fixed discount equal to the list price'), (62, 'fixed discount above the list price')]:
        add('sales', 'quote', doc, {'itemid': 41})
        check(rules(site, 'quotepos', ids(site, 'quotepos', doc)) == [], 'Rule taken over from a %s' % case)

    # A fixed discount below the list price is taken over.
    add('sales', 'quote', 63, {'itemid': 41})
    check([row[1:] for row in rules(site, 'quotepos', ids(site, 'quotepos', 63))] == [['Kundenrabatt', '100.0000', 'byfixed']], 'Fixed discount below the list price not taken over: %s' % rules(site, 'quotepos', ids(site, 'quotepos', 63)))

    # Purchase documents never get a customer rule.
    add('purchases', 'purchaseorder', 52, {'itemid': 41})
    check(site.sql("SELECT COUNT(*) FROM pricerulepos WHERE controller = 'purchaseorderpos' AND deleted = 0").strip() == '0', 'Purchase order got a customer rule')

    # A copied position keeps its one rule, and a sales order made from the quote takes the rules over without a second.
    admin.get('/sales/quote/edit/id/51')
    status, answer = admin.ajax('/sales/position/copy/id/%d/parent/quote/type/pos/parentid/51' % first, {})
    check(status == 200 and answer.get('ok') is not False, 'Position not copied: %s %s' % (status, answer))
    copies = [position for position in ids(site, 'quotepos', 51, 'AND IFNULL(masterid, 0) = 0') if position != first]
    check(len(copies) == 1 and [row[1:] for row in rules(site, 'quotepos', copies)] == [['Kundenrabatt', '10.0000', 'bypercent']], 'Copy did not keep exactly one rule: %s' % rules(site, 'quotepos', copies))
    before = int(site.sql('SELECT IFNULL(MAX(id), 0) FROM salesorder').strip())
    status, _ = admin.request('/sales/quote/generate/id/51/target/salesorder', {'_csrf': admin.token}, {'X-DEWAWI-CSRF': admin.token})
    order = int(site.sql('SELECT IFNULL(MAX(id), 0) FROM salesorder').strip())
    check(status == 200 and order > before, 'Sales order not made from the quote: %s' % status)
    masters = ids(site, 'salesorderpos', order, 'AND IFNULL(masterid, 0) = 0')
    check(len(masters) == 2 and [row[1:] for row in rules(site, 'salesorderpos', masters)] == [['Kundenrabatt', '10.0000', 'bypercent']] * 2, 'Conversion did not take over exactly one rule per position: %s' % rules(site, 'salesorderpos', masters))

    # A change of the customer recalculates nothing; the finalized invoice stays unchanged.
    admin.get('/sales/quote/edit/id/51')
    status, answer = admin.ajax('/sales/quote/edit/id/51', {'contactid': '7004'})
    stored = site.sql('SELECT contactid FROM quote WHERE id = 51').strip()
    check(rules(site, 'quotepos', [first]) == [[str(first), 'Kundenrabatt', '10.0000', 'bypercent']], 'Customer change changed the rules: %s %s %s' % (stored, answer, rules(site, 'quotepos', [first])))
    check(rules(site, 'invoicepos', [91]) == [] and site.sql('SELECT invoiceid, state, completed, subtotal, total FROM invoice WHERE id = 57; SELECT price, total FROM invoicepos WHERE id = 91') == invoice, 'Finalized invoice changed')

    # A sales order taken over from a shop order keeps the shop price and gets no customer rule.
    snapshot = {'version': 1, 'price_basis': 'net', 'shop': {'id': 9, 'clientid': 1}, 'message': '', 'email': 'kunde@example.test',
                'billing': {'name': 'Rabattkunde', 'company': '', 'department': '', 'phone': '', 'street': 'Weg 1', 'postcode': '12345', 'city': 'Stadt', 'country': 'DE'},
                'shipping': {'name': 'Rabattkunde', 'company': '', 'department': '', 'phone': '', 'street': 'Weg 1', 'postcode': '12345', 'city': 'Stadt', 'country': 'DE'}}
    position = {'version': 1, 'sku': 'K-1', 'title': 'Verdichter', 'description': '', 'uom': '', 'currency': 'EUR', 'taxrate': 19}
    escape = lambda value: json.dumps(value).replace('\\', '\\\\').replace("'", "\\'")
    site.sql("""
INSERT INTO shop (id, title, clientid) VALUES (9, 'Shop', 1);
INSERT INTO shoporder (id, shopid, orderid, invoiceid, total, taxes, grosstotal, currency, orderdate, status, snapshot, clientid, deleted) VALUES
  (61, '9', 'W-1', 0, 950, 180.5, 1130.5, 'EUR', '2026-12-20', 'new', '%s', 1, 0);
INSERT INTO shoporderpos (shopid, orderid, shoporderid, itemid, price, quantity, total, snapshot, clientid, deleted) VALUES
  ('9', 'W-1', 61, 41, 950, 1, 950, '%s', 1, 0);
""" % (escape(snapshot), escape(position)))
    status, page = admin.get('/shops/order/view/id/61')
    token = re.search(r'name="csrf" value="([^"]+)"', page)
    check(status == 200 and token, 'Shop order view did not offer the transfer: %s' % status)
    status, _ = admin.request('/shops/order/createsalesorder/id/61', {'csrf': token.group(1), 'contactid': '70', 'invoice_reviewed': '0'}, {'X-DEWAWI-CSRF': admin.token})
    shop = int(site.sql('SELECT IFNULL(salesorderid, 0) FROM shoporder WHERE id = 61').strip())
    check(shop > 0, 'Shop order not taken over: %s %s' % (status, site.sql('SELECT status FROM shoporder WHERE id = 61')))
    check(site.rows('SELECT price FROM salesorderpos WHERE parentid = %d AND deleted = 0' % shop) == [['950.0000']] and rules(site, 'salesorderpos', ids(site, 'salesorderpos', shop)) == [], 'Shop order took over a customer rule')

    # The contact form stores the rule amount as a number between 0 and 99999999.99 (shown with its stored value as before, an emptied field is none) and refuses text.
    admin.get('/contacts/contact/edit/id/74')
    status, answer = admin.ajax('/contacts/contact/edit/id/74', {'priceruleamount': '12.5'})
    check(status == 200 and answer.get('ok') is not False and site.sql('SELECT priceruleamount FROM contact WHERE id = 74').strip() == '12.5000', 'Rule amount 12.5 not stored as a number: %s %s' % (status, answer))
    for value in ['zehn', '-5', '100000000']:
        status, answer = admin.ajax('/contacts/contact/edit/id/74', {'priceruleamount': value})
        check(answer.get('ok') is False and site.sql('SELECT priceruleamount FROM contact WHERE id = 74').strip() == '12.5000', 'Rule amount %s accepted: %s %s' % (value, status, answer))
    status, page = admin.get('/contacts/contact/edit/id/74')
    field = re.search(r'<input[^>]*name="priceruleamount"[^>]*>', page)
    shown = re.search(r'value="([^"]*)"', field.group(0)) if field else None
    check(field and 'type="number"' in field.group(0) and shown and float(shown.group(1)) == 12.5, 'Rule amount not shown as 12.5 in a number field: %s' % (field.group(0) if field else None))
    # An emptied field stores no price rule (NULL), as before.
    status, answer = admin.ajax('/contacts/contact/edit/id/74', {'priceruleamount': ''})
    check(status == 200 and answer.get('ok') is not False and site.sql('SELECT IFNULL(priceruleamount, "-") FROM contact WHERE id = 74').strip() == '-', 'Emptied rule amount not stored as none: %s %s' % (status, answer))
    status, answer = admin.ajax('/contacts/contact/edit/id/74', {'priceruleamount': '12.5'})
    check(status == 200 and site.sql('SELECT priceruleamount FROM contact WHERE id = 74').strip() == '12.5000', 'Rule amount not stored again: %s %s' % (status, answer))

    # A child client takes the rule from the contacts it shares with its parent, never from an old own contact row.
    site.sql("""
INSERT INTO client (id, parentid, company, activated, deleted) VALUES (902, 0, 'Mutter', 1, 0);
INSERT INTO contact (id, contactid, catid, name1, priceruleamount, priceruleaction, clientid, deleted) VALUES
  (77, 7200, 0, 'Gemeinsamer Kunde', 15, 'bypercent', 902, 0), (78, 7200, 0, 'Alte eigene Zeile', 50, 'bypercent', 1, 0);
INSERT INTO quote (id, quoteid, title, contactid, state, templateid, language, currency, clientid, deleted) VALUES (59, 0, 'Kind', 7200, 100, %d, 'de_DE', 'EUR', 1, 0);
UPDATE client SET parentid = 902 WHERE id = 1;
""" % template)
    try:
        add('sales', 'quote', 59, {'itemid': 41})
        check([row[1:] for row in rules(site, 'quotepos', ids(site, 'quotepos', 59))] == [['Kundenrabatt', '15.0000', 'bypercent']], 'Child client did not take the rule of the shared contact: %s' % rules(site, 'quotepos', ids(site, 'quotepos', 59)))
    finally:
        site.sql('UPDATE client SET parentid = 0 WHERE id = 1')

    # The rule shows in the price rules of the position.
    driver = browser.WebDriver()
    try:
        driver.navigate(site.erp + '/users/user/login')
        jar = next(handler.cookiejar for handler in admin.opener.handlers if isinstance(handler, urllib.request.HTTPCookieProcessor))
        for cookie in jar:
            driver.add_cookie(cookie.name, cookie.value)
        for width in [390, 1280]:
            driver.emulate_viewport(width)
            driver.navigate(site.erp + '/sales/quote/edit/id/51')
            driver.execute('window.dwErrors=[];window.addEventListener("error",function(e){dwErrors.push(String(e.message))})')
            driver.wait('return document.readyState==="complete" && !!document.querySelector("[data-tab-load=getPositions]")', 10)
            driver.click('[data-tab-load="getPositions"]')
            visible = 'return [...document.querySelectorAll(".dw-position-field--rules [name=amount]")].filter(e=>e.getClientRects().length>0).map(e=>[e.value,e.getBoundingClientRect().right<=document.documentElement.clientWidth])'
            driver.wait('return [...document.querySelectorAll(".dw-position-field--rules [name=amount]")].some(e=>e.getClientRects().length>0)', 15)
            shown = driver.execute(visible)
            check(len(shown) >= 2 and all(inside for _, inside in shown) and all(value.startswith('10') for value, _ in shown), '%d px: rule not visible in the price rules of the positions: %s' % (width, shown))
            check(driver.execute('return document.documentElement.scrollWidth') <= width, '%d px: page wider than the viewport' % width)
            check(driver.execute('return window.dwErrors') == [], '%d px: JavaScript errors: %s' % (width, driver.execute('return window.dwErrors')))
            # The contact keeps its rule amount in a number field of the payment tab.
            driver.navigate(site.erp + '/contacts/contact/edit/id/74')
            driver.wait('return document.readyState==="complete" && !!document.querySelector("a[href=\'#tabpayment\']")', 10)
            driver.click("a[href='#tabpayment']")
            driver.wait('return !!document.querySelector("[name=priceruleamount]") && document.querySelector("[name=priceruleamount]").getClientRects().length>0', 10)
            field = driver.execute('var e=document.querySelector("[name=priceruleamount]");return [e.type,e.value,e.getBoundingClientRect().right<=document.documentElement.clientWidth]')
            check(field[0] == 'number' and float(field[1]) == 12.5 and field[2], '%d px: rule amount field not shown as a number inside the page: %s' % (width, field))
            check(driver.execute('return document.documentElement.scrollWidth') <= width, '%d px: contact page wider than the viewport' % width)
    finally:
        driver.close()
    check(not site.errors(), 'PHP problems logged: %s' % site.errors()[:3])
    print('PASS: %d customer discount checks' % checks)
finally:
    site.close()
