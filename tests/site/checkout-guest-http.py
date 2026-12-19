"""The checkout of a website for visitors without login, through the real application.

Run with: python3 -B tests/site/checkout-guest-http.py (temporary MariaDB, loopback PHP server, synthetic data only).
Visitors have no tenant or user of the administration; the checkout reads its payment and shipping settings from the
website alone, while the administration of those settings stays closed to them."""
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'shops'))
from site_fixture import Site, public  # noqa: E402

checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


site = Site()
try:
    site.sql(f"""
INSERT INTO shop (id, title, url, language, timezone, theme, analytics, contactenabled, catalogenabled, checkoutenabled, clientid, activated, indexable) VALUES
  (1, 'Fixture shop', 'http://localhost:{site.port}', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 1, 1, 1, 1);
INSERT INTO page (id, shopid, parentid, type, title, content, metatitle, ordering, clientid, activated) VALUES (1, 1, 0, 'home', 'Start', '<p>Start</p>', '', 1, 1, 1);
""")
    for path in ['/checkout', '/cart']:
        status, body = public(site, path)
        check(status == 200 and '<h1' in body, 'Visitor cannot open %s: %s %s' % (path, status, site.errors()[:3]))
    status, body = public(site, '/admin/shoppayment/index/shopid/1')
    check(status != 200 or 'shoppaymentmethod' not in body, 'Payment administration open to visitors')
    check(not site.errors(), 'PHP errors: %s' % site.errors()[:5])
    log = (site.work / 'web.log').read_text(errors='replace')
    check('No entry is registered' not in log, 'Checkout read the administration registry: %s' % log[-1500:])
    print('PASS: %d guest checkout checks' % checks)
finally:
    site.close()
