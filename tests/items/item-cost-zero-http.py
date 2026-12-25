"""Purchase price 0 of an item from a temporary installation.

Run with: python3 -B tests/items/item-cost-zero-http.py (temporary MariaDB, Apache and PHP, synthetic data only).
The item form stores an entered purchase price of 0 as 0, for an item deliberately bought free of charge, and an
emptied field as no purchase price (NULL); the edit page shows 0 as 0,00 and no purchase price as an empty field.
Other prices of the form keep their behavior, and items that are not saved keep their stored purchase price."""
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'tests' / 'shops'))
from site_fixture import Client, Site  # noqa: E402

checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


site = Site()
try:
    site.sql("""
INSERT INTO item (id, catid, shopid, title, sku, price, cost, currency, clientid) VALUES
  (41, 0, 0, 'Verdichter', 'EK-1', 1200, 800, 'EUR', 1),
  (42, 0, 0, 'Ohne EK', 'EK-N', 1000, NULL, 'EUR', 1),
  (43, 0, 0, 'Kostenlos', 'EK-0', 10, 0, 'EUR', 1);
""")
    admin = Client(site)

    def save(values):
        admin.get('/items/item/edit/id/41')
        status, answer = admin.ajax('/items/item/edit/id/41', values)
        check(status == 200 and answer.get('ok') is not False, 'Item not saved with %s: %s %s' % (values, status, answer))
        return site.sql('SELECT IFNULL(cost, "-"), IFNULL(price, "-") FROM item WHERE id = 41').split()

    def shown():
        status, page = admin.get('/items/item/edit/id/41')
        check(status == 200, 'Item edit page did not open: %s' % status)
        field = re.search(r'<input[^>]*name="cost"[^>]*>', page)
        check(field, 'Purchase price field missing from the edit page')
        value = re.search(r'value="([^"]*)"', field.group(0))
        return value.group(1) if value else ''

    stored = save({'cost': '0'})
    check(stored == ['0.0000', '1200.0000'], 'Purchase price 0 not stored as 0: %s' % stored)
    value = shown()
    check(value == '0,00', 'Purchase price 0 not shown as 0,00: %r' % value)
    check(save({'cost': ''}) == ['-', '1200.0000'], 'Emptied purchase price not stored as none')
    value = shown()
    check(value == '', 'No purchase price not shown as an empty field: %r' % value)
    check(save({'cost': '0,00'}) == ['0.0000', '1200.0000'], 'Purchase price 0,00 not stored as 0')
    check(save({'cost': '12,5'}) == ['12.5000', '1200.0000'], 'Purchase price 12,5 not stored')
    # The sales price keeps its behavior: an entered 0 is no sales price, as before.
    check(save({'price': '0'}) == ['12.5000', '-'], 'Sales price 0 changed its behavior')
    others = site.sql('SELECT id, IFNULL(cost, "-") FROM item WHERE id IN (42, 43) ORDER BY id').split()
    check(others == ['42', '-', '43', '0.0000'], 'Items not saved changed their purchase price: %s' % others)
    check(site.errors() == [], 'PHP errors: %s' % site.errors())
finally:
    site.close()

print('PASS: %d item purchase price checks' % checks)
