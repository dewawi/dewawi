"""Real public controller actions on the existing isolated import database."""
import json
import os
from pathlib import Path
import socket
import subprocess
import sys
import time
import urllib.error
import urllib.request

socket_path = sys.argv[1]
assert socket_path.startswith('/tmp/dewawi-attribute-import-db-')
work = Path(socket_path).parent
with socket.socket() as probe:
    probe.bind(('127.0.0.1', 0))
    port = probe.getsockname()[1]
fixture = Path(__file__).with_name('fixtures') / 'public-visibility-http.php'
env = dict(os.environ, DEWAWI_IMPORT_TEST_SOCKET=socket_path)
checks = 0

def check(value, message):
    global checks
    checks += 1
    if not value:
        raise AssertionError(message)

def sql(query):
    return subprocess.check_output(['mariadb', '--no-defaults', '--socket='+socket_path, '-uroot', '--batch', '--skip-column-names', 'dewawi_attribute_import_test', '-e', query], text=True).strip()

def request(path):
    req = urllib.request.Request(f'http://127.0.0.1:{port}/'+path, headers={'Accept': 'application/json'})
    try:
        response = urllib.request.urlopen(req, timeout=15)
    except urllib.error.HTTPError as error:
        response = error
    return response.status, response.read().decode(), response.headers

with (work/'public-visibility-http.log').open('w+') as log:
    server = subprocess.Popen(['php', '-d', 'display_errors=0', '-S', f'127.0.0.1:{port}', str(fixture)], env=env, stdout=log, stderr=log)
    try:
        for _ in range(100):
            try:
                request('search?q=exposurefixture&type=item')
                break
            except OSError:
                time.sleep(.05)
        enabled_id = sql("SELECT id FROM item WHERE sku = 'EXPOSURE-1-1'")
        hidden_id = sql("SELECT id FROM item WHERE sku = 'EXPOSURE-0-1'")
        for path in ['product/'+hidden_id, 'sku/EXPOSURE-0-1', 'exposure-fixtures/exposure-0-1', 'old-exposure']:
            status, body, headers = request(path)
            check(status == 404 and 'EXPOSURE' not in body, 'Disabled route exposed: '+path+' '+body[:300])
            check(headers.get('Cache-Control') == 'private, no-store', 'Disabled response cached')
        for path in ['product/'+enabled_id, 'sku/EXPOSURE-1-1', 'exposure-fixtures/exposure-1-1']:
            status, body, headers = request(path)
            check(status == 200 and json.loads(body)['sku'] == 'EXPOSURE-1-1', 'Enabled route failed: '+path+' '+body[:300])
            check(headers.get('Cache-Control') == 'private, no-store', 'Enabled response cached')
        status, body, _ = request('search?q=exposurefixture&type=item')
        check(status == 200 and json.loads(body)['total'] == 25 and 'EXPOSURE-0-' not in body, 'HTTP search exposed disabled products')
        status, body, _ = request('sitemap.xml')
        check(status == 200 and 'exposure-1-1<' in body and 'exposure-0-' not in body, 'HTTP sitemap visibility failed')
        status, body, _ = request('products.xml')
        check(status == 200 and 'EXPOSURE-1-1' in body and 'EXPOSURE-0-' not in body and 'EXPOSURE-1-0<' not in body, 'HTTP feed visibility failed: '+body[:300])
        # A public product without a valid tax rate has no gross price: reachable, but not in the feed.
        untaxed = request('sku/UNTAXED-1')
        check(untaxed[0] == 200 and json.loads(untaxed[1])['sku'] == 'UNTAXED-1' and 'UNTAXED-1' not in body, 'Product without tax rate hidden or listed in the feed')
        # Manufacturer list prices are purchase data: no public product, search or feed answer carries them (PE-4e, C5).
        sql("INSERT INTO pricelist (clientid, title, pricedate, currency, sha256, created) SELECT clientid, 'LISTPRICE-MARKER', '2027-01-01', 'EUR', REPEAT('d', 64), NOW() FROM item WHERE sku = 'EXPOSURE-1-1'")
        sql("INSERT INTO itemprice (clientid, itemid, type, amount, currency, validfrom, pricelistid, created) SELECT i.clientid, i.id, 'listprice', 987.6543, 'EUR', '2027-01-01', l.id, NOW() FROM item i JOIN pricelist l ON l.clientid = i.clientid AND l.title = 'LISTPRICE-MARKER' WHERE i.sku = 'EXPOSURE-1-1'")
        for path in ['product/'+enabled_id, 'sku/EXPOSURE-1-1', 'exposure-fixtures/exposure-1-1', 'search?q=exposurefixture&type=item', 'products.xml']:
            status, body, _ = request(path)
            check(status == 200 and not any(marker in body for marker in ['987.65', '987,65', 'LISTPRICE-MARKER', 'listprice']), 'Public answer carries a manufacturer list price: '+path)
        sql("DELETE FROM itemprice WHERE amount = 987.6543")
        sql("DELETE FROM pricelist WHERE title = 'LISTPRICE-MARKER'")
        sql("UPDATE item SET shopenabled=0 WHERE sku='EXPOSURE-1-1'")
        check(request('product/'+enabled_id)[0] == 404, 'Previously fetched product remained public')
        check(json.loads(request('search?q=exposurefixture&type=item')[1])['total'] == 24, 'HTTP search reused stale results')
        sql("UPDATE item SET shopenabled=1 WHERE sku='EXPOSURE-1-1'")
        check(request('product/'+enabled_id)[0] == 200, 'Re-enabling changed product identity')
        print(f'PASS: {checks} public HTTP ID/SKU/slug, redirect, search, sitemap, feed and cache checks')
    except Exception:
        log.flush()
        print((work/'public-visibility-http.log').read_text()[-4000:])
        raise
    finally:
        server.terminate()
        server.wait(timeout=10)
