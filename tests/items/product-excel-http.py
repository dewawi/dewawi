"""Real multipart Excel uploads and Chromium interaction against an isolated fixture server."""
import html
import http.cookiejar
import io
import json
import os
from pathlib import Path
import re
import shutil
import socket
import subprocess
import sys
import tempfile
import time
import urllib.request
import zipfile


def run(socket_path):
    assert socket_path.startswith('/tmp/dewawi-attribute-import-db-')
    with socket.socket() as probe:
        probe.bind(('127.0.0.1', 0))
        port = probe.getsockname()[1]
    env = dict(os.environ, DEWAWI_IMPORT_TEST_SOCKET=socket_path)
    fixture = Path(__file__).with_name('fixtures') / 'product-excel-http.php'
    log = Path(socket_path).with_name('excel-http.log').open('w+')
    server = subprocess.Popen(['php', '-d', 'display_errors=0', '-d', 'upload_max_filesize=12M', '-d', 'post_max_size=12M', '-S', f'127.0.0.1:{port}', str(fixture)], env=env, stdout=log, stderr=log)
    opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    base = f'http://127.0.0.1:{port}'
    api = '/item?format=excel&locale=de_DE'
    checks = 0

    def get(path=api):
        return json.load(opener.open(base + path, timeout=20))

    def post(fields, files=()):
        boundary = 'dewawi-excel-isolated-boundary'
        body = bytearray()
        for name, value in fields.items():
            body.extend(f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode())
        for field, filename, data in files:
            body.extend(f'--{boundary}\r\nContent-Disposition: form-data; name="{field}"; filename="{filename}"\r\nContent-Type: application/octet-stream\r\n\r\n'.encode())
            body.extend(data)
            body.extend(b'\r\n')
        body.extend(f'--{boundary}--\r\n'.encode())
        return json.load(opener.open(urllib.request.Request(base + api, data=bytes(body), headers={'Content-Type': f'multipart/form-data; boundary={boundary}'}), timeout=30))

    try:
        for _ in range(100):
            try:
                first = get()
                break
            except OSError:
                time.sleep(0.05)
        else:
            raise RuntimeError('Excel HTTP fixture did not start')
        token = first['token']
        data = Path(socket_path).with_name('http-workbook.xlsx').read_bytes()
        files = [('file', 'workbook.xlsx', data)]
        assert 'Excel-Gesamtimport' in first['html'] and not first['preview'], first
        checks += 1
        result = post({'import_csrf': 'bad', 'step': 'upload'}, files)
        assert result['validation'].get('import_csrf') and not result['preview'], result
        checks += 1
        for filename, payload in [('test.xls', data), ('test.csv', data), ('test.xlsx', b'<html>not excel</html>'), ('test.xlsx', b'x' * 10240001)]:
            result = post({'import_csrf': token, 'step': 'upload'}, [('file', filename, payload)])
            assert not result['preview'] and (result['validation'] or result['error']), result
            checks += 1
        result = post({'import_csrf': token, 'step': 'upload'}, [('file[0]', 'one.xlsx', data), ('file[1]', 'two.xlsx', data)])
        assert result['validation'].get('file') and not result['preview'], result
        checks += 1
        result = post({'import_csrf': token, 'step': 'upload'}, files)
        assert result['preview'] and not result['workbookResult'] and not result['error'] and result['mapping']['option'] == 'Optionen', result
        nonce = result['confirmation']
        checks += 1
        result = post({'import_csrf': 'bad', 'step': 'confirm', 'confirmation': nonce})
        assert result['validation'].get('import_csrf') and not result['workbookResult'], result
        checks += 1
        result = post({'import_csrf': token, 'step': 'confirm', 'confirmation': 'tampered'})
        assert result['error'] and not result['workbookResult'], result
        checks += 1
        result = post({'import_csrf': token, 'step': 'preview', 'mapping[item]': 'Artikel', 'mapping[attribute]': 'Artikel', 'mapping[option]': 'Optionen'})
        assert not result['preview'] and not result['confirmation'], result
        checks += 1
        result = post({'import_csrf': token, 'step': 'preview', 'mapping[item]': 'missing', 'mapping[attribute]': 'Attribute', 'mapping[option]': 'Optionen'})
        assert not result['preview'] and not result['confirmation'], result
        checks += 1
        result = post({'import_csrf': token, 'step': 'preview', 'mapping[item]': 'Artikel', 'mapping[attribute]': 'Attribute', 'mapping[option]': 'Optionen'})
        assert result['preview'] and result['confirmation'] and not result['error'], result
        nonce = result['confirmation']
        checks += 1
        result = post({'import_csrf': token, 'step': 'confirm', 'confirmation': nonce, 'mapping[item]': 'tampered'})
        assert result['workbookResult'] and not result['error'] and 'vollständig gespeichert' in result['html'], result
        checks += 1
        result = post({'import_csrf': token, 'step': 'confirm', 'confirmation': nonce})
        assert result['error'] and not result['workbookResult'], result
        checks += 1
        result = post({'import_csrf': token, 'step': 'upload'}, files)
        nonce = result['confirmation']
        result = post({'import_csrf': token, 'step': 'cancel'})
        assert not result['preview'] and not result['workbookResult'], result
        result = post({'import_csrf': token, 'step': 'confirm', 'confirmation': nonce})
        assert result['error'] and not result['workbookResult'], result
        checks += 1
        # Ambiguous worksheets must be evaluated only after the user's explicit mapping.
        renamed = io.BytesIO()
        with zipfile.ZipFile(io.BytesIO(data)) as original, zipfile.ZipFile(renamed, 'w', zipfile.ZIP_DEFLATED) as changed:
            for entry in original.infolist():
                content = original.read(entry.filename)
                if entry.filename == 'xl/workbook.xml':
                    for old, new in [(b'Artikel', b'Data1'), (b'Attribute', b'Data2'), (b'Optionen', b'Data3')]:
                        content = content.replace(b'name="' + old + b'"', b'name="' + new + b'"')
                changed.writestr(entry.filename, content)
        result = post({'import_csrf': token, 'step': 'upload'}, [('file', 'manual.xlsx', renamed.getvalue())])
        assert not result['preview'] and not result['workbookResult'] and result['mapping']['attribute'] == '', result
        checks += 1
        result = post({'import_csrf': token, 'step': 'preview', 'mapping[item]': 'Data1', 'mapping[attribute]': 'Data2', 'mapping[option]': 'Data3'})
        assert result['preview'] and result['preview']['options'] == 2 and not result['error'], result
        checks += 1
        nonce = result['confirmation']
        result = post({'import_csrf': token, 'step': 'confirm', 'confirmation': nonce, 'mapping[attribute]': 'Data1'})
        assert result['workbookResult'] and not result['error'], result
        checks += 1
        print(f'PASS: {checks} real Excel multipart, preview, confirmation, mapping, cancellation, CSRF and replay checks')
        chromium = shutil.which('chromium')
        if not chromium:
            raise RuntimeError('Chromium unavailable')
        browser_checks = 0
        for width in (390, 1280):
            for locale in ('de_DE', 'en_US'):
                with tempfile.TemporaryDirectory(prefix='dewawi-excel-chromium-') as profile:
                    result = subprocess.run([chromium, '--headless', '--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage', f'--user-data-dir={profile}', f'--window-size={max(width + 40, 600)},900', '--virtual-time-budget=12000', '--dump-dom', f'{base}/browser?width={width}&locale={locale}'], capture_output=True, text=True, timeout=40)
                matches = re.findall(r'<pre id="metrics">(.*?)</pre>', result.stdout, re.S)
                assert result.returncode == 0 and matches and matches[-1], result.stderr
                metrics = json.loads(html.unescape(matches[-1]))
                assert not metrics['failures'], metrics
                browser_checks += metrics['checks']
        print(f'PASS: {browser_checks} Chromium Excel upload/preview/confirmation and responsive checks at 390/1280px in German/English')
    except BaseException:
        log.flush()
        log.seek(0)
        print(log.read(), file=sys.stderr)
        raise
    finally:
        server.terminate()
        server.wait(timeout=10)
        log.close()


if __name__ == '__main__':
    run(sys.argv[1])
