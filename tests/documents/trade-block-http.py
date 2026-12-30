"""Purchase and sales blocks of items in document positions from a temporary installation.

Run with: python3 -B tests/documents/trade-block-http.py (temporary MariaDB, Apache and PHP, synthetic data only).
An item explicitly blocked for sale (salesenabled = 0) is not taken up as a new position of a sales document or a
process, an item blocked for purchase (purchaseenabled = 0) not as a new position of a purchase document; the reason is
returned and shown by the item selection (checked in the browser at 390 and 1280 px). Not set (NULL) and 1 allow, and
each block concerns only its direction. Copies and conversions keep such positions unchanged and name the block under
the position title while the document is a draft; finalized documents stay unchanged and show no hint. A quote draft
from an inquiry leaves an article blocked for sale out, is still created and names the missing article in its message
and internal notes. An option counts with the article it is linked to: an option of an article blocked in the document's
direction is refused with the article's reason; an option without an article or with an allowed article is added. A draft
list reads the items of its positions with one query, so a further position adds no item query."""
import base64
import importlib.util
import os
import re
import sys
import time
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'tests' / 'shops'))
from site_fixture import Client, Site  # noqa: E402

spec = importlib.util.spec_from_file_location('trade_block_webdriver', ROOT / 'tests/site/accessibility-http.py')
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)

checks = 0
SALES = 'Nicht übernommen: %s ist für den Verkauf gesperrt. Die Sperre lässt sich am Artikel unter Details › Einkauf und Verkauf aufheben.'
PURCHASE = 'Nicht übernommen: %s ist für den Einkauf gesperrt. Die Sperre lässt sich am Artikel unter Details › Einkauf und Verkauf aufheben.'
SALES_HINT = 'Der Artikel ist inzwischen für den Verkauf gesperrt. Bitte prüfen, ob die Position bleiben soll.'
PURCHASE_HINT = 'Der Artikel ist inzwischen für den Einkauf gesperrt. Bitte prüfen, ob die Position bleiben soll.'
PHASING_HINT = 'Der Artikel läuft aus.'
ENDED_HINT = 'Der Artikel ist ausgelaufen. Bitte prüfen, ob die Position bleiben soll.'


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
INSERT INTO item (id, catid, shopid, title, sku, price, cost, currency, purchaseenabled, salesenabled, clientid) VALUES
  (41, 0, 0, 'Verkauf gesperrt', 'B-1', 1000, 600, 'EUR', NULL, 0, 1),
  (42, 0, 0, 'Einkauf gesperrt', 'B-2', 1000, 600, 'EUR', 0, NULL, 1),
  (43, 0, 0, 'Nicht festgelegt', 'B-3', 1000, 600, 'EUR', NULL, NULL, 1),
  (44, 0, 0, 'Ausdrücklich erlaubt', 'B-4', 1000, 600, 'EUR', 1, 1, 1);
INSERT INTO item (id, catid, shopid, title, sku, price, cost, currency, lifecycle, purchaseenabled, salesenabled, clientid) VALUES
  (45, 0, 0, 'Auslaufend', 'L-1', 1000, 600, 'EUR', 'phasing_out', NULL, NULL, 1),
  (46, 0, 0, 'Ausgelaufen gesperrt', 'L-2', 1000, 600, 'EUR', 'discontinued', NULL, 0, 1);
INSERT INTO itemopt (id, parentid, itemid, optsetid, sku, title, price, ordering, clientid, deleted) VALUES
  (85, 43, 41, 0, 'O-1', 'Zubehör verkaufsgesperrt', 100, 1, 1, 0),
  (86, 43, 42, 0, 'O-2', 'Zubehör einkaufsgesperrt', 100, 2, 1, 0),
  (87, 43, 0, 0, 'O-3', 'Option ohne Artikel', 100, 3, 1, 0),
  (88, 43, 44, 0, 'O-4', 'Zubehör erlaubt', 100, 4, 1, 0);
INSERT INTO quote (id, quoteid, title, contactid, state, templateid, language, currency, clientid, deleted) VALUES
  (51, 0, 'Angebot', 7000, 100, %(t)d, 'de_DE', 'EUR', 1, 0),
  (54, 0, 'Altes Angebot', 7000, 100, %(t)d, 'de_DE', 'EUR', 1, 0),
  (56, 0, 'Angebot mit Produktstatus', 7000, 100, %(t)d, 'de_DE', 'EUR', 1, 0);
INSERT INTO process (id, title, contactid, state, clientid, deleted) VALUES (52, 'Vorgang', 7000, 100, 1, 0);
INSERT INTO purchaseorder (id, purchaseorderid, title, contactid, state, templateid, language, currency, clientid, deleted) VALUES
  (53, 0, 'Bestellung', 7000, 100, %(t)d, 'de_DE', 'EUR', 1, 0),
  (55, 0, 'Alte Bestellung', 7000, 100, %(t)d, 'de_DE', 'EUR', 1, 0);
INSERT INTO invoice (id, invoiceid, title, contactid, state, completed, templateid, language, currency, clientid, deleted) VALUES
  (59, 900, 'Festgeschrieben', 7000, 105, 1, %(t)d, 'de_DE', 'EUR', 1, 0);
INSERT INTO quotepos (id, parentid, possetid, itemid, sku, title, price, cost, quantity, taxrate, currency, ordering, clientid, deleted) VALUES
  (91, 54, 0, 41, 'B-1', 'Verkauf gesperrt', 1000, 600, 1, 19, 'EUR', 1, 1, 0),
  (95, 56, 0, 45, 'L-1', 'Auslaufend', 1000, 600, 1, 19, 'EUR', 1, 1, 0),
  (96, 56, 0, 46, 'L-2', 'Ausgelaufen gesperrt', 1000, 600, 1, 19, 'EUR', 2, 1, 0),
  (97, 56, 0, 43, 'B-3', 'Nicht festgelegt', 1000, 600, 1, 19, 'EUR', 3, 1, 0);
INSERT INTO purchaseorderpos (id, parentid, possetid, itemid, sku, title, price, cost, quantity, taxrate, currency, ordering, clientid, deleted) VALUES
  (92, 55, 0, 42, 'B-2', 'Einkauf gesperrt', 600, 600, 1, 19, 'EUR', 1, 1, 0);
INSERT INTO invoicepos (id, parentid, possetid, itemid, sku, title, price, cost, quantity, taxrate, currency, ordering, clientid, deleted) VALUES
  (93, 59, 0, 41, 'B-1', 'Verkauf gesperrt', 1000, 600, 1, 19, 'EUR', 1, 1, 0);
INSERT INTO shopinquirydata (id, formid, shopid, token, data, contactid, clientid) VALUES
  (81, 0, 0, 't-81', '{"sku":"B-1","subject":"Anfrage gesperrt"}', 70, 1),
  (82, 0, 0, 't-82', '{"sku":"B-3","subject":"Anfrage erlaubt"}', 70, 1);
UPDATE permission SET contacts = JSON_SET(contacts, '$.inquiry', JSON_ARRAY('add', 'edit', 'view')) WHERE userid = 1;
""" % {'t': template})
    admin = Client(site)
    invoice = site.sql('SELECT invoiceid, state, subtotal, total FROM invoice WHERE id = 59; SELECT itemid, sku, title, price, total FROM invoicepos WHERE id = 93')

    def count(parent, parentid, item):
        return int(site.value('SELECT COUNT(*) FROM %spos WHERE parentid = %d AND itemid = %d AND deleted = 0' % (parent, parentid, item)))

    def add(module, parent, parentid, item):
        admin.get('/%s/%s/edit/id/%d' % (module, parent, parentid))
        before = count(parent, parentid, item)
        status, answer = admin.ajax('/%s/position/add/setid/0/parent/%s/type/pos/parentid/%d' % (module, parent, parentid), {'itemid': item})
        return status, answer, count(parent, parentid, item) - before

    def infos(module, parent, parentid):
        status, page = admin.request('/%s/position/index/parent/%s/type/pos/parentid/%d' % (module, parent, parentid), {}, {'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': admin.token})
        check(status == 200, '%s %d positions did not load: %s' % (parent, parentid, status))
        return [hint for hint in re.findall(r'<div class="dw-field__info">([^<]*)</div>', page) if 'gesperrt' in hint]

    # A new position of a blocked item is refused with its reason in its direction only; not set and 1 allow.
    for module, parent, parentid, blocked, text, allowed in [('sales', 'quote', 51, 41, SALES, [42, 43, 44]), ('processes', 'process', 52, 41, SALES, [42, 43, 44]),
                                                             ('purchases', 'purchaseorder', 53, 42, PURCHASE, [41, 43, 44])]:
        status, answer, added = add(module, parent, parentid, blocked)
        title = site.value('SELECT title FROM item WHERE id = %d' % blocked)
        check(status == 200 and answer.get('ok') is False and answer.get('detail') == text % title and added == 0, '%s %d: blocked item %d not refused: %s %s %s' % (parent, parentid, blocked, status, answer, added))
        for item in allowed:
            status, answer, added = add(module, parent, parentid, item)
            check(status == 200 and answer.get('ok') is not False and added == 1, '%s %d: allowed item %d refused: %s %s' % (parent, parentid, item, status, answer))
    check(infos('sales', 'quote', 51) == [] and infos('purchases', 'purchaseorder', 53) == [], 'Block hint shown on allowed positions')

    # An option counts with its linked article in the document's direction; without an article or with an allowed one it is added.
    def options(parent, parentid):
        return int(site.value("SELECT COUNT(*) FROM %spos WHERE parentid = %d AND sku LIKE 'O-%%' AND deleted = 0" % (parent, parentid)))

    for module, parent, parentid, blocked, text, allowed in [('sales', 'quote', 51, 85, SALES % 'Verkauf gesperrt', [86, 87, 88]), ('processes', 'process', 52, 85, SALES % 'Verkauf gesperrt', [86, 87, 88]),
                                                             ('purchases', 'purchaseorder', 53, 86, PURCHASE % 'Einkauf gesperrt', [85, 87, 88])]:
        master = int(site.value('SELECT id FROM %spos WHERE parentid = %d AND itemid = 43 AND deleted = 0 ORDER BY id LIMIT 1' % (parent, parentid)))
        admin.get('/%s/%s/edit/id/%d' % (module, parent, parentid))
        before = options(parent, parentid)
        status, answer = admin.ajax('/%s/position/add/setid/0/parent/%s/type/pos/parentid/%d/optionid/%d/masterid/%d' % (module, parent, parentid, blocked, master), {})
        check(status == 200 and answer.get('ok') is False and answer.get('detail') == text and options(parent, parentid) == before, '%s %d: option %d of a blocked article not refused: %s %s' % (parent, parentid, blocked, status, answer))
        for option in allowed:
            status, answer = admin.ajax('/%s/position/add/setid/0/parent/%s/type/pos/parentid/%d/optionid/%d/masterid/%d' % (module, parent, parentid, option, master), {})
            check(status == 200 and answer.get('ok') is not False and options(parent, parentid) == before + 1, '%s %d: allowed option %d refused: %s %s' % (parent, parentid, option, status, answer))
            before += 1

    # Existing positions of a now blocked item stay; the draft names the block, a copy and a conversion keep the position.
    check(infos('sales', 'quote', 54) == [SALES_HINT] and infos('purchases', 'purchaseorder', 55) == [PURCHASE_HINT], 'Draft does not name the block: %s %s' % (infos('sales', 'quote', 54), infos('purchases', 'purchaseorder', 55)))
    admin.get('/sales/quote/edit/id/54')
    status, answer = admin.ajax('/sales/position/copy/id/91/parent/quote/type/pos/parentid/54', {})
    check(status == 200 and answer.get('ok') is not False and count('quote', 54, 41) == 2 and infos('sales', 'quote', 54) == [SALES_HINT] * 2, 'Copy of a blocked position refused or without hint: %s %s' % (status, answer))
    before = int(site.value('SELECT IFNULL(MAX(id), 0) FROM salesorder'))
    status, _ = admin.request('/sales/quote/generate/id/54/target/salesorder', {'_csrf': admin.token}, {'X-DEWAWI-CSRF': admin.token})
    order = int(site.value('SELECT IFNULL(MAX(id), 0) FROM salesorder'))
    check(status == 200 and order > before and count('salesorder', order, 41) == 2 and infos('sales', 'salesorder', order) == [SALES_HINT] * 2, 'Conversion dropped the blocked positions or shows no hint: %s' % status)
    check(site.rows('SELECT itemid, sku, title, price FROM quotepos WHERE id = 91') == [['41', 'B-1', 'Verkauf gesperrt', '1000.0000']], 'Existing position changed')
    admin.get('/purchases/purchaseorder/edit/id/55')
    status, answer = admin.ajax('/purchases/position/copy/id/92/parent/purchaseorder/type/pos/parentid/55', {})
    check(status == 200 and answer.get('ok') is not False and count('purchaseorder', 55, 42) == 2, 'Copy of a purchase-blocked position refused: %s %s' % (status, answer))

    # A product status other than active is named on the draft position as a hint, after the block; a copy and a conversion
    # keep the positions unchanged and name it again, an active item names nothing.
    def hints(module, parent, parentid):
        status, page = admin.request('/%s/position/index/parent/%s/type/pos/parentid/%d' % (module, parent, parentid), {}, {'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': admin.token})
        check(status == 200, '%s %d positions did not load: %s' % (parent, parentid, status))
        return re.findall(r'<div class="dw-field__info">([^<]*)</div>', page)

    lifecycle_hints = [PHASING_HINT, SALES_HINT + ' ' + ENDED_HINT]
    check(hints('sales', 'quote', 56) == lifecycle_hints, 'Draft does not name the product status: %s' % hints('sales', 'quote', 56))
    admin.get('/sales/quote/edit/id/56')
    status, answer = admin.ajax('/sales/position/copy/id/95/parent/quote/type/pos/parentid/56', {})
    check(status == 200 and answer.get('ok') is not False and count('quote', 56, 45) == 2 and hints('sales', 'quote', 56).count(PHASING_HINT) == 2, 'Copy of a phasing out position refused or without hint: %s %s' % (status, answer))
    before = int(site.value('SELECT IFNULL(MAX(id), 0) FROM salesorder'))
    status, _ = admin.request('/sales/quote/generate/id/56/target/salesorder', {'_csrf': admin.token}, {'X-DEWAWI-CSRF': admin.token})
    order = int(site.value('SELECT IFNULL(MAX(id), 0) FROM salesorder'))
    check(status == 200 and order > before and [count('salesorder', order, item) for item in (45, 46, 43)] == [2, 1, 1] and sorted(hints('sales', 'salesorder', order)) == sorted([PHASING_HINT] * 2 + [SALES_HINT + ' ' + ENDED_HINT]), 'Conversion dropped positions or shows no status hint: %s %s' % (status, hints('sales', 'salesorder', order)))
    check(site.rows('SELECT itemid, sku, title, price FROM quotepos WHERE id IN (95, 96) ORDER BY id') == [['45', 'L-1', 'Auslaufend', '1000.0000'], ['46', 'L-2', 'Ausgelaufen gesperrt', '1000.0000']], 'Positions with a product status changed')

    # A draft list reads the items of its positions with one query, not one per position (VM-47): a further position adds
    # no item query, in sales, in processes and in purchases.
    def item_queries(module, parent, parentid):
        site.sql("SET GLOBAL log_output = 'TABLE'; TRUNCATE TABLE mysql.general_log; SET GLOBAL general_log = 1;", db=None)
        hints(module, parent, parentid)
        site.sql('SET GLOBAL general_log = 0;', db=None)
        return int(site.sql("SELECT COUNT(*) FROM mysql.general_log WHERE command_type IN ('Query', 'Execute') AND argument LIKE '%`item`%'", db=None).strip())

    for module, parent, parentid in [('sales', 'salesorder', order), ('processes', 'process', 52), ('purchases', 'purchaseorder', 55)]:
        first = item_queries(module, parent, parentid)
        position = int(site.value('SELECT id FROM %spos WHERE parentid = %d AND deleted = 0 ORDER BY id LIMIT 1' % (parent, parentid)))
        admin.get('/%s/%s/edit/id/%d' % (module, parent, parentid))
        status, answer = admin.ajax('/%s/position/copy/id/%d/parent/%s/type/pos/parentid/%d' % (module, position, parent, parentid), {})
        check(status == 200 and answer.get('ok') is not False, '%s %d: copy for the query count refused: %s %s' % (parent, parentid, status, answer))
        second = item_queries(module, parent, parentid)
        check(first >= 1 and second == first, '%s %d: item queries grow with the positions: %d, then %d' % (parent, parentid, first, second))

    # A quote draft from an inquiry leaves an article blocked for sale out, is still created and names the missing article.
    INQUIRY = 'Der Artikel Verkauf gesperrt (B-1) ist für den Verkauf gesperrt und wurde nicht in das Angebot übernommen. Bitte mit dem Kunden klären oder die Sperre am Artikel aufheben.'
    for inquiry, positions in [(81, []), (82, [['43', 'B-3']])]:
        admin.get('/contacts/inquiry/edit/id/%d' % inquiry)
        status, page = admin.request('/contacts/inquiry/createquote/id/%d' % inquiry, {'_csrf': admin.token}, {'X-DEWAWI-CSRF': admin.token})
        quote = int(site.value('SELECT IFNULL(quoteid, 0) FROM shopinquirydata WHERE id = %d' % inquiry))
        check(status == 200 and quote > 0, 'Inquiry %d: no quote draft created: %s' % (inquiry, status))
        check(site.rows('SELECT itemid, sku FROM quotepos WHERE parentid = %d AND deleted = 0' % quote) == positions, 'Inquiry %d: wrong positions in the draft: %s' % (inquiry, site.rows('SELECT itemid, sku FROM quotepos WHERE parentid = %d' % quote)))
        named = INQUIRY in page and INQUIRY in site.value('SELECT notes FROM quote WHERE id = %d' % quote)
        check(named if not positions else 'für den Verkauf gesperrt und wurde nicht' not in page, 'Inquiry %d: missing article %s' % (inquiry, 'not named' if not positions else 'named without a block'))

    # A finalized document shows only its stored values.
    check(infos('sales', 'invoice', 59) == [], 'Finalized invoice names the block')
    check(site.sql('SELECT invoiceid, state, subtotal, total FROM invoice WHERE id = 59; SELECT itemid, sku, title, price, total FROM invoicepos WHERE id = 93') == invoice, 'Finalized invoice changed')

    driver = browser.WebDriver()
    try:
        driver.navigate(site.erp + '/users/user/login')
        jar = next(handler.cookiejar for handler in admin.opener.handlers if isinstance(handler, urllib.request.HTTPCookieProcessor))
        for cookie in jar:
            driver.add_cookie(cookie.name, cookie.value)
        for width in [390, 1280]:
            driver.emulate_viewport(width)
            driver.navigate(site.erp + '/sales/quote/edit/id/54')
            driver.execute('window.dwErrors=[];window.addEventListener("error",function(e){dwErrors.push(String(e.message))})')
            driver.wait('return document.readyState==="complete" && !!document.querySelector("[data-tab-load=getPositions]")', 10)
            driver.click('[data-tab-load="getPositions"]')
            driver.wait('return [...document.querySelectorAll(".dw-field__info")].some(e=>e.getClientRects().length>0)', 15)
            shown = driver.execute('return [...document.querySelectorAll(".dw-field__info")].filter(e=>e.getClientRects().length>0).map(e=>[e.textContent.trim(),e.getBoundingClientRect().right<=document.documentElement.clientWidth])')
            check(shown and all(entry == [SALES_HINT, True] for entry in shown), '%d px: block hint not visible inside the page: %s' % (width, shown))
            # The item selection takes items over through applyPosition; a blocked item shows its reason and is not added.
            before = count('quote', 54, 41)
            driver.execute('applyPosition("quote", "pos", [41], 0)')
            driver.wait('return [...document.querySelectorAll("#messages li")].some(e=>e.getClientRects().length>0)', 15)
            message = driver.execute('return [...document.querySelectorAll("#messages li")].filter(e=>e.getClientRects().length>0).map(e=>[e.textContent.trim(),e.getBoundingClientRect().right<=document.documentElement.clientWidth])')
            check(message == [[SALES % 'Verkauf gesperrt', True]], '%d px: refusal not shown inside the page: %s' % (width, message))
            time.sleep(0.5)
            check(count('quote', 54, 41) == before, '%d px: blocked item added through the item selection' % width)
            check(driver.execute('return document.documentElement.scrollWidth') <= width, '%d px: page wider than the viewport' % width)
            check(driver.execute('return window.dwErrors') == [], '%d px: JavaScript errors: %s' % (width, driver.execute('return window.dwErrors')))
            # The product status hint on the positions of a draft, visible inside the page.
            driver.navigate(site.erp + '/sales/quote/edit/id/56')
            driver.execute('window.dwErrors=[];window.addEventListener("error",function(e){dwErrors.push(String(e.message))})')
            driver.wait('return document.readyState==="complete" && !!document.querySelector("[data-tab-load=getPositions]")', 10)
            driver.click('[data-tab-load="getPositions"]')
            driver.wait('return [...document.querySelectorAll(".dw-field__info")].some(e=>e.getClientRects().length>0)', 15)
            shown = driver.execute('return [...document.querySelectorAll(".dw-field__info")].filter(e=>e.getClientRects().length>0).map(e=>[e.textContent.trim(),e.getBoundingClientRect().right<=document.documentElement.clientWidth])')
            check(sorted(text for text, _ in shown) == sorted([PHASING_HINT] * 2 + [SALES_HINT + ' ' + ENDED_HINT]) and all(inside for _, inside in shown), '%d px: status hint not visible inside the page: %s' % (width, shown))
            if os.environ.get('DEWAWI_TRADE_SHOTS'):
                os.makedirs(os.environ['DEWAWI_TRADE_SHOTS'], exist_ok=True)
                driver.execute('var e=[...document.querySelectorAll(".dw-field__info")].find(e=>e.getClientRects().length>0); if(e) e.scrollIntoView({block:"center"})')
                with open(os.path.join(os.environ['DEWAWI_TRADE_SHOTS'], 'status-hint-%d.png' % width), 'wb') as shot:
                    shot.write(base64.b64decode(driver.command('GET', '/screenshot')))
            check(driver.execute('return document.documentElement.scrollWidth') <= width and driver.execute('return window.dwErrors') == [], '%d px: status hint page wider or with errors' % width)
    finally:
        driver.close()
    check(not site.errors(), 'PHP problems logged: %s' % site.errors()[:3])
    print('PASS: %d trade block checks' % checks)
finally:
    site.close()
