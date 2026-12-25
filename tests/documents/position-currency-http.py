"""Position currency hint of documents from a temporary installation.

Run with: python3 -B tests/documents/position-currency-http.py (temporary MariaDB, Apache and PHP, synthetic data only).
Prices are never converted. An item in another currency than its document is taken over unchanged, and its position
shows a hint under the price in quotes and purchase orders, also once the document is finalized; a position in the
document currency shows none. The hint is checked in the browser at 390 and 1280 px."""
import importlib.util
import os
import re
import sys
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
""")
    admin = Client(site)
    for module, parent, parentid in [('sales', 'quote', 51), ('purchases', 'purchaseorder', 52)]:
        admin.get('/%s/%s/edit/id/%d' % (module, parent, parentid))
        for item in [41, 42]:
            status, answer = admin.ajax('/%s/position/add/setid/0/parent/%s/type/pos/parentid/%d' % (module, parent, parentid), {'itemid': item})
            check(status == 200 and answer.get('ok') is not False, '%s: item %d not added: %s %s' % (parent, item, status, answer))
        stored = site.sql('SELECT itemid, price, currency FROM %spos WHERE parentid = %d AND deleted = 0 ORDER BY itemid' % (parent, parentid)).split()
        # Sales documents take the sales price, purchase documents the purchase price, both unconverted.
        expected = ['41', '1200.0000', 'USD', '42', '1000.0000', 'EUR'] if module == 'sales' else ['41', '800.0000', 'USD', '42', '700.0000', 'EUR']
        check(stored == expected, '%s: prices or currencies changed when taken over: %s' % (parent, stored))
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
            check(driver.execute('return document.documentElement.scrollWidth') <= width, '%d px: page wider than the viewport' % width)
            check(driver.execute('return window.dwErrors') == [], '%d px: JavaScript errors: %s' % (width, driver.execute('return window.dwErrors')))
            if os.environ.get('DEWAWI_SCREENSHOTS'):
                import base64
                Path(os.environ['DEWAWI_SCREENSHOTS'], 'position-currency-%d.png' % width).write_bytes(base64.b64decode(driver.command('GET', '/screenshot')))
    finally:
        driver.close()
    check(not site.errors(), 'PHP problems logged: %s' % site.errors()[:3])
    print('PASS: %d position currency checks' % checks)
finally:
    site.close()
