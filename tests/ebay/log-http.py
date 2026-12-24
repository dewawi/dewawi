"""The eBay log page through the real front controller with a temporary database.

Run with: python3 -B tests/ebay/log-http.py (temporary MariaDB and PHP, synthetic data only).
The administrator reads the latest lines of the eBay log of the own tenant, escaped; the log of another tenant and the
shared log file of earlier versions are not shown, and the administrator of a second tenant reads only that tenant's
log. The former record actions of the log page (search,
select, add, edit, copy, lock, unlock, keepalive, validate) no longer exist, neither by GET nor by POST, and create or
change nothing; deleting keeps refusing."""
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
    logs = site.work / 'm' / 'logs'
    (logs / 'ebay-1.log').write_text('2026-12-23 erste Zeile\n2026-12-23 Angebot <b>KK-2</b> übertragen\n')
    (logs / 'ebay-2.log').write_text('2026-12-23 Angebot FREMD-7 eines anderen Mandanten\n')
    (logs / 'ebay.log').write_text('2026-12-01 Altes gemeinsames Protokoll ALT-9\n')
    admin = Client(site)
    status, page = admin.get('/ebay/log/index')
    check(status == 200 and 'Angebot &lt;b&gt;KK-2&lt;/b&gt; übertragen' in page and '<b>KK-2</b>' not in page, 'eBay log not shown escaped: %s' % status)
    check('FREMD-7' not in page and 'ALT-9' not in page, 'eBay log shows another tenant or the old shared log')
    # A tenant parameter does not choose another log.
    for path in ['/ebay/log/index/clientid/2', '/ebay/log/index?clientid=2&client=2']:
        status, page = admin.get(path)
        check(status in (200, 404) and 'FREMD-7' not in page, 'Tenant parameter opened another log: %s %s' % (path, status))
    # The administrator of the second tenant reads only the own log, neither the first tenant's nor the shared one.
    site.sql("""
CREATE TEMPORARY TABLE c AS SELECT * FROM client WHERE id = 1; UPDATE c SET id = 2, company = 'Second tenant'; INSERT INTO client SELECT * FROM c;
CREATE TEMPORARY TABLE g AS SELECT * FROM config WHERE clientid = 1; UPDATE g SET id = id + 100, clientid = 2; INSERT INTO config SELECT * FROM g;
CREATE TEMPORARY TABLE u AS SELECT * FROM user WHERE id = 1; UPDATE u SET id = 3, username = 'admin2', systemoperator = 0, clientid = 2; INSERT INTO user SELECT * FROM u;
CREATE TEMPORARY TABLE p AS SELECT * FROM permission WHERE userid = 1; UPDATE p SET id = id + 100, userid = 3, clientid = 2; INSERT INTO permission SELECT * FROM p;
""")
    status, page = Client(site, 'admin2').get('/ebay/log/index')
    check(status == 200 and 'FREMD-7' in page and 'KK-2' not in page and 'ALT-9' not in page, 'Second tenant does not see only its own eBay log: %s' % status)

    tables = "SELECT COUNT(*) FROM ebaylisting"
    before = site.value(tables)
    for action in ['search', 'select', 'add', 'edit/id/1', 'copy/id/1', 'lock/id/1', 'unlock/id/1', 'keepalive/id/1', 'validate']:
        status, _ = admin.get('/ebay/log/' + action)
        # Only reading actions reach the dispatcher by GET; the others need POST before any controller is looked up (405).
        expected = 404 if action.split('/')[0] in ('search', 'select', 'edit', 'validate') else 405
        check(status == expected, 'GET of removed eBay log action %s returned %s' % (action, status))
        status, answer = admin.ajax('/ebay/log/' + action, {'title': 'Neu', 'sku': 'KK-2', 'id': '1'})
        check(status == 404, 'POST of removed eBay log action %s returned %s %s' % (action, status, answer))
    check(site.value(tables) == before, 'A removed eBay log action created a listing')

    status, answer = admin.ajax('/ebay/log/delete', {'ids': '1'})
    check(status == 403 and answer.get('ok') is False, 'eBay log delete no longer refuses: %s %s' % (status, answer))
    status, page = admin.get('/ebay/log/index')
    check(status == 200 and 'erste Zeile' in page, 'eBay log changed after the refused actions: %s' % status)
    check(not site.errors(), 'PHP problems logged: %s' % site.errors()[:3])
    print('PASS: %d eBay log checks' % checks)
finally:
    site.close()
