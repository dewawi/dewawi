"""Actual request guard, sessions, client switching and permissions with a synthetic write counter."""
from concurrent.futures import ThreadPoolExecutor
import http.client
from http.cookies import SimpleCookie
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


def main():
    checks = 0
    with tempfile.TemporaryDirectory(prefix='dewawi-csrf-http-') as directory:
        work = Path(directory)
        (work/'session').mkdir()
        with socket.socket() as probe:
            probe.bind(('127.0.0.1', 0))
            port = probe.getsockname()[1]
        log = (work/'server.log').open('w')
        server = subprocess.Popen(['php', '-S', f'127.0.0.1:{port}', str(ROOT/'tests/security/fixtures/csrf-router.php')], env=dict(os.environ, DEWAWI_CSRF_TEST_WORK=str(work)), stdout=log, stderr=log)
        cookie = ''

        def call(path, method='GET', data=None, headers=None):
            nonlocal cookie
            opts = {'Cookie': cookie, 'X-Requested-With': 'XMLHttpRequest'}
            opts.update(headers or {})
            if isinstance(data, dict):
                data = urlencode(data, doseq=True)
                opts['Content-Type'] = 'application/x-www-form-urlencoded'
            conn = http.client.HTTPConnection('127.0.0.1', port, timeout=20)
            conn.request(method, path, data, opts)
            response = conn.getresponse()
            body = response.read().decode()
            for name, value in response.getheaders():
                if name.lower() == 'set-cookie':
                    parsed = SimpleCookie(value)
                    if 'PHPSESSID' in parsed:
                        cookie = 'PHPSESSID='+parsed['PHPSESSID'].value
            conn.close()
            return response.status, body

        try:
            time.sleep(.3)
            for prefix in ['', '/erp']:
                status, body = call(prefix+'/_fixture/login')
                assert status == 200, body
                state = lambda: json.loads(call(prefix+'/contacts/contact/index')[1])
                initial = state()
                token = initial['token']
                for action in ['add', 'edit', 'copy', 'delete', 'pin', 'lock', 'unlock', 'keepalive']:
                    for data in [{}, {'_csrf': 'invalid'}, {'_csrf': [token, 'invalid']}]:
                        status, body = call(prefix+'/contacts/contact/'+action, 'POST', data)
                        assert status == 403 and json.loads(body)['message'] == 'MESSAGES_CSRF_FAILED', (action, status, body)
                        checks += 1
                for action in ['add', 'copy', 'delete', 'pin', 'lock', 'unlock', 'keepalive']:
                    status, body = call(prefix+'/contacts/contact/'+action+'?_csrf='+token)
                    assert status == 405 and json.loads(body)['message'] == 'MESSAGES_REQUEST_METHOD_NOT_ALLOWED', (action, status, body)
                    checks += 1
                status, body = call(prefix+'/contacts/contact/delete', headers={'X-Requested-With': ''})
                assert status == 405 and 'HTTP method' in body and 'session or tenant context' not in body, body
                status, body = call(prefix+'/contacts/contact/edit', 'POST', {}, {'X-Requested-With': ''})
                assert status == 403 and 'session or tenant context' in body, body
                checks += 2
                assert state()['writes'] == 0
                status, body = call(prefix+'/contacts/contact/edit', 'POST', {'_csrf': token, 'notes': 'Fixture', 'csrf_token': 'special'})
                assert status == 200 and json.loads(body)['post'] == {'notes': 'Fixture', 'csrf_token': 'special'}, body
                checks += 1
                payload = json.dumps({'notes': 'Fixture JSON'})
                status, body = call(prefix+'/contacts/contact/edit', 'POST', payload, {'X-DEWAWI-CSRF': token, 'Content-Type': 'application/json'})
                assert status == 200 and json.loads(body)['raw'] == payload, body
                checks += 1
                boundary = 'dewawi-csrf-boundary'
                multipart = f'--{boundary}\r\nContent-Disposition: form-data; name="_csrf"\r\n\r\n{token}\r\n--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="fixture.txt"\r\nContent-Type: text/plain\r\n\r\nFixture\r\n--{boundary}--\r\n'
                status, body = call(prefix+'/contacts/contact/upload', 'POST', multipart, {'Content-Type': 'multipart/form-data; boundary='+boundary, 'X-Fixture-Role': 'reader'})
                # A valid generic token must not grant write permissions.
                assert status == 403 and body == 'Forbidden', body
                checks += 1
                status, body = call(prefix+'/contacts/contact/edit', 'POST', multipart, {'Content-Type': 'multipart/form-data; boundary='+boundary})
                assert status == 200 and json.loads(body)['files'] == ['file'] and '_csrf' not in json.loads(body)['post'], body
                checks += 1
                before = state()['writes']
                with ThreadPoolExecutor(max_workers=5) as pool:
                    results = list(pool.map(lambda _: call(prefix+'/contacts/contact/edit', 'POST', {'notes': 'Parallel'}, {'X-DEWAWI-CSRF': token}), range(20)))
                assert all(s == 200 for s, _ in results), results
                assert state()['writes'] == before+20 and state()['token'] == token
                checks += 21
                status, body = call(prefix+'/contacts/contact/edit', 'POST', {'notes': 'Forbidden'}, {'X-DEWAWI-CSRF': token, 'X-Fixture-Role': 'reader'})
                assert status == 403 and state()['writes'] == before+20, body
                checks += 1
                status, body = call(prefix+'/users/user/client', 'POST', {'clientid': 8}, {'X-DEWAWI-CSRF': token})
                assert status == 403 and state()['clientid'] == 7, body
                checks += 1
                status, body = call(prefix+'/users/user/client', 'POST', {'clientid': 9, 'client_csrf': initial['client_csrf']}, {'X-DEWAWI-CSRF': token})
                assert status == 403 and state()['clientid'] == 7, body
                checks += 1
                status, body = call(prefix+'/users/user/client', 'POST', {'clientid': 8, 'client_csrf': initial['client_csrf']}, {'X-DEWAWI-CSRF': token})
                assert status == 200 and state()['clientid'] == 8, body
                child = state()
                assert child['token'] != token
                status, body = call(prefix+'/contacts/contact/edit', 'POST', {'notes': 'Stale tab'}, {'X-DEWAWI-CSRF': token})
                assert status == 403 and state()['writes'] == before+20, body
                checks += 2
                status, body = call(prefix+'/users/user/client', 'POST', {'clientid': 7, 'client_csrf': child['client_csrf']}, {'X-DEWAWI-CSRF': child['token']})
                assert status == 200 and state()['clientid'] == 7 and state()['token'] != token, body
                checks += 1
                fresh = state()['token']
                status, html = call(prefix+'/contacts/contact/index?html=1')
                assert status == 200 and html.count('name="_csrf"') == 2, html
                checks += 1
                call(prefix+'/_fixture/rotate')
                assert state()['token'] != fresh
                assert call(prefix+'/contacts/contact/edit', 'POST', {'_csrf': fresh})[0] == 403
                checks += 1
                assert call(prefix+'/users/user/logout')[0] == 405
                assert call(prefix+'/users/user/logout', 'POST', {}, {'X-DEWAWI-CSRF': state()['token']})[0] == 302
                assert call(prefix+'/contacts/contact/edit', 'POST', {'_csrf': fresh})[0] == 401
                checks += 3
            print('PASS:', checks, 'HTTP CSRF, JSON/multipart, sessions, real client switching, permissions, parallel requests and no-write checks')
        except Exception:
            print((work/'server.log').read_text()[-4000:])
            raise
        finally:
            server.terminate()
            server.wait(timeout=10)
            log.close()


if __name__ == '__main__':
    main()
