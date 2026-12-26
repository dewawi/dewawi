"""Credit notes and blocked items from a temporary installation.

Run with: python3 -B tests/documents/creditnote-block-http.py (temporary MariaDB, Apache and PHP, synthetic data only).
A credit note takes back what was sold: an item blocked for sale (also as the article of an option) is taken up as its
new position, and the draft names the block. An order, invoice or purchase document made from a credit note leaves out
the items blocked in its direction, with the options of such a position, and names them in its message and internal
notes; the credit note stays unchanged. Other sales documents still refuse the item, and a credit note made from an
invoice keeps all positions. Checked in the browser at 390 and 1280 px."""
import importlib.util
import re
import sys
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'tests' / 'shops'))
from site_fixture import Client, Site  # noqa: E402

spec = importlib.util.spec_from_file_location('creditnote_block_webdriver', ROOT / 'tests/site/accessibility-http.py')
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)

checks = 0
HINT = 'Der Artikel ist für den Verkauf gesperrt. Die Gutschrift ist möglich; ein Auftrag, eine Rechnung oder ein Einkaufsbeleg aus ihr übernimmt die Position nicht.'
SALES_LEFT = 'Nicht aus der Gutschrift übernommen, weil für den Verkauf gesperrt: Verkauf gesperrt (B-1) mit ihren Optionen, Zubehör verkaufsgesperrt (O-1)'
PURCHASE_LEFT = 'Nicht aus der Gutschrift übernommen, weil für den Einkauf gesperrt: Einkauf gesperrt (B-2)'
REFUSED = 'Nicht übernommen: Verkauf gesperrt ist für den Verkauf gesperrt. Die Sperre lässt sich am Artikel unter Details › Einkauf und Verkauf aufheben.'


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
  (43, 0, 0, 'Nicht festgelegt', 'B-3', 1000, 600, 'EUR', NULL, NULL, 1);
INSERT INTO itemopt (id, parentid, itemid, optsetid, sku, title, price, ordering, clientid, deleted) VALUES
  (85, 43, 41, 0, 'O-1', 'Zubehör verkaufsgesperrt', 100, 1, 1, 0);
INSERT INTO quote (id, quoteid, title, contactid, state, templateid, language, currency, clientid, deleted) VALUES
  (51, 0, 'Angebot', 7000, 100, %(t)d, 'de_DE', 'EUR', 1, 0);
INSERT INTO creditnote (id, creditnoteid, title, contactid, state, templateid, language, currency, notes, clientid, deleted) VALUES
  (60, 0, 'Neue Gutschrift', 7000, 100, %(t)d, 'de_DE', 'EUR', NULL, 1, 0),
  (61, 0, 'Rücknahme', 7000, 100, %(t)d, 'de_DE', 'EUR', 'Rückruf', 1, 0);
INSERT INTO invoice (id, invoiceid, title, contactid, state, templateid, language, currency, clientid, deleted) VALUES
  (59, 0, 'Rechnung', 7000, 100, %(t)d, 'de_DE', 'EUR', 1, 0);
INSERT INTO creditnotepos (id, parentid, possetid, masterid, itemid, sku, title, price, cost, quantity, taxrate, currency, ordering, clientid, deleted) VALUES
  (101, 61, 0, NULL, 41, 'B-1', 'Verkauf gesperrt', 1000, 600, 1, 19, 'EUR', 1, 1, 0),
  (102, 61, 0, 101, 43, 'O-9', 'Option der gesperrten Maschine', 100, 0, 1, 19, 'EUR', 2, 1, 0),
  (103, 61, 0, NULL, 43, 'B-3', 'Nicht festgelegt', 1000, 600, 1, 19, 'EUR', 3, 1, 0),
  (104, 61, 0, 103, 41, 'O-1', 'Zubehör verkaufsgesperrt', 100, 0, 1, 19, 'EUR', 4, 1, 0),
  (105, 61, 0, 103, 43, 'O-3', 'Option ohne Artikel', 100, 0, 1, 19, 'EUR', 5, 1, 0),
  (106, 61, 0, NULL, 42, 'B-2', 'Einkauf gesperrt', 1000, 600, 1, 19, 'EUR', 6, 1, 0);
INSERT INTO invoicepos (id, parentid, possetid, itemid, sku, title, price, cost, quantity, taxrate, currency, ordering, clientid, deleted) VALUES
  (93, 59, 0, 41, 'B-1', 'Verkauf gesperrt', 1000, 600, 1, 19, 'EUR', 1, 1, 0);
""" % {'t': template})
    admin = Client(site)
    source = site.sql('SELECT notes, state FROM creditnote WHERE id = 61; SELECT id, masterid, itemid, sku, title, price FROM creditnotepos WHERE parentid = 61 ORDER BY id')

    def notes(table, row):
        return site.value('SELECT notes FROM %s WHERE id = %d' % (table, row)).replace('\\n', '\n')

    def count(parent, parentid, item):
        return int(site.value('SELECT COUNT(*) FROM %spos WHERE parentid = %d AND itemid = %d AND deleted = 0' % (parent, parentid, item)))

    def infos(module, parent, parentid):
        status, page = admin.request('/%s/position/index/parent/%s/type/pos/parentid/%d' % (module, parent, parentid), {}, {'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': admin.token})
        check(status == 200, '%s %d positions did not load: %s' % (parent, parentid, status))
        return re.findall(r'<div class="dw-field__info">([^<]*)</div>', page)

    # A credit note takes up an item blocked for sale and an option of such an article; a quote still refuses it.
    admin.get('/sales/creditnote/edit/id/60')
    status, answer = admin.ajax('/sales/position/add/setid/0/parent/creditnote/type/pos/parentid/60', {'itemid': 41})
    check(status == 200 and answer.get('ok') is not False and count('creditnote', 60, 41) == 1, 'Credit note refused a blocked item: %s %s' % (status, answer))
    status, answer = admin.ajax('/sales/position/add/setid/0/parent/creditnote/type/pos/parentid/60', {'itemid': 43})
    master = int(site.value('SELECT id FROM creditnotepos WHERE parentid = 60 AND itemid = 43 AND deleted = 0'))
    status, answer = admin.ajax('/sales/position/add/setid/0/parent/creditnote/type/pos/parentid/60/optionid/85/masterid/%d' % master, {})
    check(status == 200 and answer.get('ok') is not False and int(site.value("SELECT COUNT(*) FROM creditnotepos WHERE parentid = 60 AND sku = 'O-1' AND deleted = 0")) == 1, 'Credit note refused an option of a blocked article: %s %s' % (status, answer))
    check(infos('sales', 'creditnote', 60).count(HINT) == 1, 'Credit note draft does not name the block: %s' % infos('sales', 'creditnote', 60))
    admin.get('/sales/quote/edit/id/51')
    status, answer = admin.ajax('/sales/position/add/setid/0/parent/quote/type/pos/parentid/51', {'itemid': 41})
    check(status == 200 and answer.get('ok') is False and answer.get('detail') == REFUSED and count('quote', 51, 41) == 0, 'Quote took up a blocked item: %s %s' % (status, answer))

    # An invoice and an order from the credit note leave out the sales-blocked items with the options of such a position.
    def generate(target):
        before = int(site.value('SELECT IFNULL(MAX(id), 0) FROM %s' % target))
        status, page = admin.request('/sales/creditnote/generate/id/61/target/%s' % target, {'_csrf': admin.token}, {'X-DEWAWI-CSRF': admin.token})
        new = int(site.value('SELECT IFNULL(MAX(id), 0) FROM %s' % target))
        check(status == 200 and new > before, '%s not generated: %s' % (target, status))
        return new, page

    made = 0
    for target, left, kept in [('invoice', SALES_LEFT, [['B-3', False], ['O-3', True], ['B-2', False]]), ('salesorder', SALES_LEFT, [['B-3', False], ['O-3', True], ['B-2', False]]),
                               ('purchaseorder', PURCHASE_LEFT, [['B-1', False], ['O-9', True], ['B-3', False], ['O-1', True], ['O-3', True]]),
                               ('quoterequest', PURCHASE_LEFT, [['B-1', False], ['O-9', True], ['B-3', False], ['O-1', True], ['O-3', True]])]:
        new, page = generate(target)
        made = new if target == 'invoice' else made
        rows = [[sku, master != 'NULL'] for sku, master in site.rows('SELECT sku, IFNULL(masterid, "NULL") FROM %spos WHERE parentid = %d AND deleted = 0 ORDER BY ordering, id' % (target, new))]
        check(sorted(rows) == sorted(kept), '%s: wrong positions taken over: %s' % (target, rows))
        check(notes(target, new) == 'Rückruf\n' + left, '%s: notes do not name the left out positions: %r' % (target, notes(target, new)))
        check(left in page, '%s: message does not name the left out positions' % target)
    check(site.sql('SELECT notes, state FROM creditnote WHERE id = 61; SELECT id, masterid, itemid, sku, title, price FROM creditnotepos WHERE parentid = 61 ORDER BY id') == source, 'Credit note changed')

    # A credit note without blocked items converts without a note; one made from an invoice keeps every position.
    site.sql('UPDATE item SET salesenabled = 1, purchaseenabled = 1 WHERE id IN (41, 42)')
    new, page = generate('invoice')
    check(count('invoice', new, 41) == 2 and notes('invoice', new) == 'Rückruf' and 'Nicht aus der Gutschrift' not in page, 'Conversion without blocked items changed')
    site.sql('UPDATE item SET salesenabled = 0, purchaseenabled = 0 WHERE id IN (41, 42)')
    before = int(site.value('SELECT IFNULL(MAX(id), 0) FROM creditnote'))
    status, _ = admin.request('/sales/invoice/generate/id/59/target/creditnote', {'_csrf': admin.token}, {'X-DEWAWI-CSRF': admin.token})
    credit = int(site.value('SELECT IFNULL(MAX(id), 0) FROM creditnote'))
    check(status == 200 and credit > before and count('creditnote', credit, 41) == 1, 'Credit note from an invoice dropped the blocked position: %s' % status)
    check(infos('sales', 'creditnote', credit) == [HINT], 'Credit note from an invoice does not name the block: %s' % infos('sales', 'creditnote', credit))

    driver = browser.WebDriver()
    try:
        driver.navigate(site.erp + '/users/user/login')
        jar = next(handler.cookiejar for handler in admin.opener.handlers if isinstance(handler, urllib.request.HTTPCookieProcessor))
        for cookie in jar:
            driver.add_cookie(cookie.name, cookie.value)
        for width in [390, 1280]:
            driver.emulate_viewport(width)
            driver.navigate(site.erp + '/sales/creditnote/edit/id/%d' % credit)
            driver.execute('window.dwErrors=[];window.addEventListener("error",function(e){dwErrors.push(String(e.message))})')
            driver.wait('return document.readyState==="complete" && !!document.querySelector("[data-tab-load=getPositions]")', 10)
            driver.click('[data-tab-load="getPositions"]')
            driver.wait('return [...document.querySelectorAll(".dw-field__info")].some(e=>e.getClientRects().length>0)', 15)
            shown = driver.execute('return [...document.querySelectorAll(".dw-field__info")].filter(e=>e.getClientRects().length>0).map(e=>[e.textContent.trim(),e.getBoundingClientRect().right<=document.documentElement.clientWidth])')
            check(shown == [[HINT, True]], '%d px: credit note hint not visible inside the page: %s' % (width, shown))
            check(driver.execute('return document.documentElement.scrollWidth') <= width and driver.execute('return window.dwErrors') == [], '%d px: credit note page wider or with errors' % width)
            # The notes of a document made from the credit note name the positions left out.
            driver.navigate(site.erp + '/sales/invoice/edit/id/%d' % made)
            driver.execute('window.dwErrors=[];window.addEventListener("error",function(e){dwErrors.push(String(e.message))})')
            driver.wait('return document.readyState==="complete" && !!document.querySelector("textarea[name=notes]")', 10)
            notes = driver.execute('var e=document.querySelector("textarea[name=notes]"); e.scrollIntoView({block:"center"}); var r=e.getBoundingClientRect(); return [e.value, e.getClientRects().length>0 || e.closest("[hidden],.hidden")!==null, r.right<=document.documentElement.clientWidth]')
            check(notes[0] == 'Rückruf\n' + SALES_LEFT and notes[2], '%d px: notes do not name the left out positions inside the page: %s' % (width, notes))
            check(driver.execute('return document.documentElement.scrollWidth') <= width and driver.execute('return window.dwErrors') == [], '%d px: invoice page wider or with errors' % width)
    finally:
        driver.close()
    check(not site.errors(), 'PHP problems logged: %s' % site.errors()[:3])
    print('PASS: %d credit note block checks' % checks)
finally:
    site.close()
