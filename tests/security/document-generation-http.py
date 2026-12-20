"""Real generation action, routes, session/CSRF/ACL guards and scoped models; synthetic in-memory data only."""
import http.client
from http.cookies import SimpleCookie
from html.parser import HTMLParser
import json
import os
from pathlib import Path
import signal
import socket
import subprocess
import tempfile
import time
from urllib.parse import urlencode

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

ROOT = Path(__file__).resolve().parents[2]
# A GET on the POST-only action answers 405 with the method message (ErrorController, 29dc9e89).
MESSAGE = 'Diese Anfrage ist mit der verwendeten HTTP-Methode nicht zulässig.'


class GenerationLinks(HTMLParser):
    def __init__(self, html):
        super().__init__()
        self.links = []
        self.feed(html)

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == 'a' and 'data-document-generate' in attrs:
            self.links.append(attrs['href'])


def main():
    checks = 0
    with tempfile.TemporaryDirectory(prefix='dewawi-generation-') as directory:
        work = Path(directory)
        (work/'session').mkdir()
        with socket.socket() as probe:
            probe.bind(('127.0.0.1', 0))
            port = probe.getsockname()[1]
        log = (work/'server.log').open('w')
        server = subprocess.Popen(['php', '-S', f'127.0.0.1:{port}', str(ROOT/'tests/security/fixtures/document-generation-router.php')],
                                  env=dict(os.environ, DEWAWI_GENERATION_TEST_WORK=str(work)), stdout=log, stderr=log)
        cookie = ''

        def call(path, method='GET', data=None, headers=None):
            nonlocal cookie
            opts = {'Cookie': cookie, 'X-Requested-With': 'XMLHttpRequest'}
            opts.update(headers or {})
            if isinstance(data, dict):
                data = urlencode(data, doseq=True)
                opts['Content-Type'] = 'application/x-www-form-urlencoded'
            conn = http.client.HTTPConnection('127.0.0.1', port, timeout=10)
            conn.request(method, path, data, opts)
            response = conn.getresponse()
            body = response.read().decode()
            for name, value in response.getheaders():
                if name.lower() == 'set-cookie':
                    parsed = SimpleCookie(value)
                    if 'PHPSESSID' in parsed:
                        cookie = 'PHPSESSID='+parsed['PHPSESSID'].value
            result = response.status, dict((k.lower(), v) for k, v in response.getheaders()), body
            conn.close()
            return result

        try:
            time.sleep(.3)
            for prefix in ['', '/erp']:
                token = json.loads(call(prefix+'/_fixture/login')[2])['token']
                links = []
                for module, sources in {'sales': ['quote', 'salesorder', 'invoice', 'deliveryorder', 'creditnote', 'reminder'], 'purchases': ['quoterequest', 'purchaseorder']}.items():
                    for source in sources:
                        status, _, html = call(prefix+'/_fixture/links?'+urlencode({'module': module, 'source': source}))
                        source_links = GenerationLinks(html).links
                        assert status == 200 and (source_links or source == 'reminder'), (source, status, html)
                        # Reminder supports continuation in the shared controller but has no Actions links.
                        if source == 'reminder':
                            source_links = [prefix+'/sales/reminder/generate/id/32639/target/'+target for target in ['salesorder', 'invoice', 'quoterequest', 'purchaseorder', 'process']]
                        links.extend(source_links)
                for path in links:
                    status, headers, body = call(path, headers={'X-Requested-With': ''})
                    assert status == 405 and MESSAGE in body and headers['allow'] == 'POST' and headers['x-fixture-writes'] == '0', (path, status, body)
                    checks += 1
                    for data in [{}, {'_csrf': 'invalid'}, {'_csrf': [token, 'invalid']}]:
                        status, headers, body = call(path, 'POST', data)
                        assert status == 403 and headers['x-fixture-writes'] == '0', (path, status, body)
                        checks += 1
                    status, headers, body = call(path, 'POST', {'_csrf': token})
                    assert status == 302 and headers['x-fixture-writes'] != '0' and headers['x-fixture-sources-unchanged'] == '1', (path, status, body)
                    generated = json.loads(body)
                    assert generated['clientid'] == 7 and generated['state'] == 100 and not generated.get('filename') and generated['completed'] == 0, generated
                    assert '/edit/id/' in headers['location'], headers
                    checks += 1
                    foreign_path = path.replace('/32639', '/32640')
                    status, headers, body = call(foreign_path, 'POST', {'_csrf': token})
                    assert headers['x-fixture-writes'] == '0' and 'not_found' in body, (foreign_path, status, body)
                    checks += 1
                    status, headers, body = call(path, 'POST', {'_csrf': token}, {'X-Fixture-Role': 'reader'})
                    assert status == 403 and headers['x-fixture-writes'] == '0', (path, status, body)
                    checks += 1
                path = prefix+'/sales/quote/generate/id/32639/target/invoice'
                status, headers, body = call(path, 'POST', {'_csrf': token}, {'X-Fixture-Role': 'no-target'})
                assert status == 500 and body == 'Target document access denied' and headers['x-fixture-writes'] == '0', (status, body)
                checks += 1
                for change in ['rotate', 'identity', 'tenant']:
                    old_token = json.loads(call(prefix+'/_fixture/login')[2])['token']
                    fresh_token = json.loads(call(prefix+'/_fixture/'+change)[2])['token']
                    assert fresh_token != old_token
                    status, headers, body = call(path, 'POST', {'_csrf': old_token})
                    assert status == 403 and headers['x-fixture-writes'] == '0', (change, status, body)
                    checks += 1
                # A fresh child-tenant token still cannot generate from the parent's document.
                status, headers, body = call(path, 'POST', {'_csrf': fresh_token})
                assert headers['x-fixture-writes'] == '0' and 'not_found' in body, (status, body)
                checks += 1
                token = json.loads(call(prefix+'/_fixture/login')[2])['token']
                call(prefix+'/_fixture/expire')
                status, headers, body = call(path, 'POST', {'_csrf': token})
                assert status == 401 and headers['x-fixture-writes'] == '0', (status, body)
                checks += 1
            print(f'PASS: {checks} generation HTTP checks; all 8 source types, rendered target links, root/subdirectory routes, GET rejection, CSRF, sessions, tenants, permissions and historical source immutability')
        except Exception:
            print((work/'server.log').read_text()[-3000:])
            raise
        finally:
            server.terminate()
            server.wait(timeout=10)
            log.close()


if __name__ == '__main__':
    main()
