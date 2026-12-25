"""Position currency hint of documents from a temporary installation.

Run with: python3 -B tests/documents/position-currency-http.py (temporary MariaDB, Apache and PHP, synthetic data only).
Prices are never converted. An item or option priced in another currency than its document is not added to quotes and
purchase orders: the answer names it with both currencies, the item selection shows that text (checked in the browser at
390 and 1280 px), and no position is stored. Items and options in the document currency are added unchanged, also through the item selection. A position
that already stands in another currency shows a hint under the price, also once the document is finalized; a position in
the document currency shows none. The hint is checked in the browser at 390 and 1280 px."""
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

spec = importlib.util.spec_from_file_location('position_currency_webdriver', ROOT / 'tests/site/accessibility-http.py')
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)

checks = 0
HINT = 'Preis in USD, Beleg in EUR: wird nicht umgerechnet. Bitte Preis prüfen.'
BLOCKED = 'Nicht übernommen: %s hat seinen Preis in USD, der Beleg ist in EUR. DEWAWI rechnet Preise nicht um. Legen Sie den Beleg in USD an oder pflegen Sie den Preis in EUR.'


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


def positions(client, module, parent, parentid):
    status, page = client.request('/%s/position/index/parent/%s/type/pos/parentid/%d' % (module, parent, parentid), {}, {'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': client.token})
    check(status == 200, '%s positions did not load: %s' % (parent, status))
    return page


def hints(page):
    return re.findall(r'<div class="dw-field__info">([^<]*)</div>', page)


site = Site()
try:
    site.sql("""
INSERT INTO item (id, catid, shopid, title, sku, price, cost, currency, clientid) VALUES
  (41, 0, 0, 'Kältemodul US', 'US-1', 1200, 800, 'USD', 1),
  (42, 0, 0, 'Kältemodul EU', 'EU-1', 1000, 700, 'EUR', 1);
INSERT INTO quote (id, quoteid, title, contactid, state, templateid, language, currency, clientid, deleted) VALUES (51, 0, 'Währungen', 0, 100, 0, 'de_DE', 'EUR', 1, 0);
INSERT INTO purchaseorder (id, purchaseorderid, title, contactid, state, templateid, language, currency, clientid, deleted) VALUES (52, 0, 'Währungen', 0, 100, 0, 'de_DE', 'EUR', 1, 0);
INSERT INTO itemopt (id, parentid, optsetid, sku, title, price, currency, ordering, clientid, deleted) VALUES
  (71, 42, 0, 'OPT-US', 'Haube US', 90, 'USD', 1, 1, 0), (72, 42, 0, 'OPT-EU', 'Haube EU', 80, NULL, 2, 1, 0);
INSERT INTO quotepos (id, parentid, possetid, itemid, sku, title, price, cost, quantity, currency, ordering, clientid, deleted) VALUES
  (61, 51, 0, 41, 'US-1', 'Kältemodul US', 1200, 800, 1, 'USD', 1, 1, 0);
INSERT INTO purchaseorderpos (id, parentid, possetid, itemid, sku, title, price, cost, quantity, currency, ordering, clientid, deleted) VALUES
  (62, 52, 0, 41, 'US-1', 'Kältemodul US', 800, 800, 1, 'USD', 1, 1, 0);
""")
    admin = Client(site)
    for module, parent, parentid in [('sales', 'quote', 51), ('purchases', 'purchaseorder', 52)]:
        admin.get('/%s/%s/edit/id/%d' % (module, parent, parentid))
        add = '/%s/position/add/setid/0/parent/%s/type/pos/parentid/%d' % (module, parent, parentid)
        before = site.sql('SELECT COUNT(*) FROM %spos WHERE parentid = %d' % (parent, parentid)).strip()
        status, answer = admin.ajax(add, {'itemid': 41})
        check(status == 200 and answer.get('ok') is False and answer.get('message') == 'POSITIONS_CURRENCY_BLOCKED' and answer.get('detail') == BLOCKED % 'Kältemodul US', '%s: item in USD not refused: %s %s' % (parent, status, answer))
        check(site.sql('SELECT COUNT(*) FROM %spos WHERE parentid = %d' % (parent, parentid)).strip() == before, '%s: refused item stored a position' % parent)
        status, answer = admin.ajax(add, {'itemid': 42})
        check(status == 200 and answer.get('ok') is not False, '%s: item in EUR not added: %s %s' % (parent, status, answer))
        master = site.sql('SELECT id FROM %spos WHERE parentid = %d AND itemid = 42 AND deleted = 0' % (parent, parentid)).strip()
        status, answer = admin.ajax('%s/optionid/71/masterid/%s' % (add, master), {})
        check(status == 200 and answer.get('ok') is False and answer.get('detail') == BLOCKED % 'Haube US', '%s: option in USD not refused: %s %s' % (parent, status, answer))
        status, answer = admin.ajax('%s/optionid/72/masterid/%s' % (add, master), {})
        check(status == 200 and answer.get('ok') is not False, '%s: option in the document currency not added: %s %s' % (parent, status, answer))
        stored = site.rows('SELECT sku, price, currency FROM %spos WHERE parentid = %d AND deleted = 0 ORDER BY id' % (parent, parentid))
        # Sales documents take the sales price, purchase documents the purchase price, both unconverted.
        sales = module == 'sales'
        expected = [['US-1', '1200.0000' if sales else '800.0000', 'USD'], ['EU-1', '1000.0000' if sales else '700.0000', 'EUR'], ['OPT-EU', '80.0000' if sales else '0.0000', 'EUR']]
        check(stored == expected, '%s: positions, prices or currencies changed: %s' % (parent, stored))
        page = positions(admin, module, parent, parentid)
        check(hints(page) == [HINT], '%s: currency hint missing or shown for the document currency: %s' % (parent, hints(page)))

    # A finalized quote keeps the hint in its read-only positions; the stored values stay.
    site.sql('UPDATE quote SET state = 105 WHERE id = 51')
    page = positions(admin, 'sales', 'quote', 51)
    check(hints(page) == [HINT], 'Finalized quote lost the currency hint: %s' % hints(page))
    site.sql('UPDATE quote SET state = 100 WHERE id = 51')

    driver = browser.WebDriver()
    try:
        driver.navigate(site.erp + '/users/user/login')
        # The browser takes over the session of the HTTP client that is already logged in.
        jar = next(handler.cookiejar for handler in admin.opener.handlers if isinstance(handler, urllib.request.HTTPCookieProcessor))
        for cookie in jar:
            driver.add_cookie(cookie.name, cookie.value)
        for width in [390, 1280]:
            driver.emulate_viewport(width)
            driver.navigate(site.erp + '/sales/quote/edit/id/51')
            driver.execute('window.dwErrors=[];window.addEventListener("error",function(e){dwErrors.push(String(e.message))})')
            driver.wait('return document.readyState==="complete" && !!document.querySelector("[data-tab-load=getPositions]")', 10)
            driver.click('[data-tab-load="getPositions"]')
            try:
                driver.wait('return [...document.querySelectorAll(".dw-field__info")].some(e=>e.getClientRects().length>0)', 15)
            except AssertionError:
                raise AssertionError('%d px: no visible hint on %s: %s' % (width, driver.execute('return location.href'), driver.execute('return document.body ? document.body.innerText.slice(0, 600) : ""')))
            shown = driver.execute('return [...document.querySelectorAll(".dw-field__info")].filter(e=>e.getClientRects().length>0).map(e=>[e.textContent.trim(),e.getBoundingClientRect().right<=document.documentElement.clientWidth])')
            check(shown == [[HINT, True]], '%d px: hint not visible inside the page: %s' % (width, shown))
            # The item selection takes items over through applyPosition; a refused item shows its reason.
            driver.execute('applyPosition("quote", "pos", [41], 0)')
            driver.wait('return [...document.querySelectorAll("#messages li")].some(e=>e.getClientRects().length>0)', 15)
            message = driver.execute('return [...document.querySelectorAll("#messages li")].filter(e=>e.getClientRects().length>0).map(e=>[e.textContent.trim(),e.getBoundingClientRect().right<=document.documentElement.clientWidth])')
            check(message == [[BLOCKED % 'Kältemodul US', True]], '%d px: refusal not shown inside the page: %s' % (width, message))
            # An item in the document currency is still taken over by the item selection and shown in the positions.
            count = int(site.sql('SELECT COUNT(*) FROM quotepos WHERE parentid = 51 AND itemid = 42 AND deleted = 0').strip())
            driver.execute('applyPosition("quote", "pos", [42], 0)')
            added = lambda: int(site.sql('SELECT COUNT(*) FROM quotepos WHERE parentid = 51 AND itemid = 42 AND deleted = 0').strip())
            deadline = time.time() + 15
            while added() == count and time.time() < deadline:
                time.sleep(0.2)
            check(added() == count + 1, '%d px: item selection did not add the item in the document currency' % width)
            driver.wait('return !!window.jQuery && jQuery.active === 0', 15)
            check(not [e for e in driver.execute('return [...document.querySelectorAll("#messages .dw-alert--danger li")].map(e=>e.textContent.trim())') if e != BLOCKED % 'Kältemodul US'], '%d px: item selection reported an error for an item in the document currency' % width)
            check(driver.execute('return document.documentElement.scrollWidth') <= width, '%d px: page wider than the viewport' % width)
            check(driver.execute('return window.dwErrors') == [], '%d px: JavaScript errors: %s' % (width, driver.execute('return window.dwErrors')))
            if os.environ.get('DEWAWI_SCREENSHOTS'):
                import base64
                Path(os.environ['DEWAWI_SCREENSHOTS'], 'position-currency-%d.png' % width).write_bytes(base64.b64decode(driver.command('GET', '/screenshot')))
    finally:
        driver.close()
    check(site.sql('SELECT COUNT(*) FROM quotepos WHERE parentid = 51 AND itemid = 41').strip() == '1', 'Item selection stored a refused item')
    check(not site.errors(), 'PHP problems logged: %s' % site.errors()[:3])
    print('PASS: %d position currency checks' % checks)
finally:
    site.close()
