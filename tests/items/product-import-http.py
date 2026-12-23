"""Called only by the isolated database runner; exercises real multipart uploads."""
import http.cookiejar
import json
import os
from pathlib import Path
import socket
import subprocess
import sys
sys.dont_write_bytecode = True
import time
import urllib.request


def run(socket_path):
    assert socket_path.startswith('/tmp/dewawi-attribute-import-db-')
    with socket.socket() as probe:
        probe.bind(('127.0.0.1', 0))
        port = probe.getsockname()[1]
    env = dict(os.environ, DEWAWI_IMPORT_TEST_SOCKET=socket_path)
    fixture = Path(__file__).with_name('fixtures') / 'product-import-http.php'
    log_path = Path(socket_path).with_name('http.log')
    log = log_path.open('w+')
    server = subprocess.Popen(['php', '-d', 'display_errors=0', '-d', 'upload_max_filesize=12M', '-d', 'post_max_size=12M', '-S', f'127.0.0.1:{port}', str(fixture)], env=env, stdout=log, stderr=log)
    opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    base = f'http://127.0.0.1:{port}/'
    checks = 0

    def get(kind):
        return json.load(opener.open(base + kind, timeout=10))

    def post(kind, token, files, fields=None):
        boundary = 'dewawi-isolated-import-test-boundary'
        body = bytearray()
        values = dict(separator='semicolon', delimiter='double', import_csrf=token)
        values.update(fields or {})
        for name, value in values.items():
            body.extend(f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode())
        for field, filename, data in files:
            body.extend(f'--{boundary}\r\nContent-Disposition: form-data; name="{field}"; filename="{filename}"\r\nContent-Type: text/csv\r\n\r\n'.encode())
            body.extend(data)
            body.extend(b'\r\n')
        body.extend(f'--{boundary}--\r\n'.encode())
        request = urllib.request.Request(base + kind, data=bytes(body), headers={'Content-Type': f'multipart/form-data; boundary={boundary}'})
        return json.load(opener.open(request, timeout=20))

    try:
        for _ in range(100):
            try:
                initial = get('item')
                break
            except OSError:
                time.sleep(0.05)
        else:
            raise RuntimeError('Isolated HTTP server did not start')
        for kind, csv in [('item', b'sku;title\nPRODUCT;HTTP imported\n'), ('option', b'parentsku;title\nPRODUCT;HTTP option\n'), ('attribute', b'sku;title\nPRODUCT;HTTP attribute\n')]:
            token = get(kind)['token']
            assert 'name="import_csrf"' in get(kind)['html']
            # A CSV upload only prepares the preview; the confirmation of exactly this preview saves it.
            result = post(kind, token, [('file', 'valid.csv', csv)])
            assert result['preview'] and result['confirmation'] and not result['workbookResult'] and not result['error'] and not result['validation'], result
            assert 'valid.csv' in result['html'] and 'value="confirm"' in result['html'], result['html']
            confirmation = result['confirmation']
            checks += 1
            result = post(kind, 'invalid', [], {'step': 'confirm', 'confirmation': confirmation})
            assert not result['workbookResult'] and 'import_csrf' in result['validation'] and result['token'] == token, result
            result = post(kind, token, [], {'step': 'confirm', 'confirmation': confirmation})
            assert result['workbookResult'] and not result['error'] and 'role="status"' in result['html'], result
            result = post(kind, token, [], {'step': 'confirm', 'confirmation': confirmation})
            assert not result['workbookResult'] and result['error'] == 'ITEMS_EXCEL_EXPIRED', 'A confirmed CSV preview was saved twice'
            # A wrong confirmation discards the preview, so the right one no longer saves it either.
            confirmation = post(kind, token, [('file', 'valid.csv', csv)])['confirmation']
            result = post(kind, token, [], {'step': 'confirm', 'confirmation': 'tampered'})
            assert not result['workbookResult'] and result['error'] == 'ITEMS_EXCEL_EXPIRED', result
            result = post(kind, token, [], {'step': 'confirm', 'confirmation': confirmation})
            assert not result['workbookResult'] and result['error'] == 'ITEMS_EXCEL_EXPIRED', 'A preview survived a wrong confirmation'
            checks += 4
            result = post(kind, 'invalid', [('file', 'valid.csv', csv)])
            assert not result['preview'] and 'import_csrf' in result['validation'] and result['token'] == token, result
            checks += 1
            for filename in ['bad.php', 'bad.xlsx', 'bad.zip']:
                result = post(kind, token, [('file', filename, csv)])
                assert not result['preview'] and 'file' in result['validation'], result
                checks += 1
            result = post(kind, token, [('file[0]', 'one.csv', csv), ('file[1]', 'two.csv', csv)])
            assert not result['preview'] and 'file' in result['validation'], result
            checks += 1
            result = post(kind, token, [('file', 'valid.csv', csv)], {'separator': 'invalid'})
            assert not result['preview'] and 'separator' in result['validation'], result
            checks += 1
            result = post(kind, token, [('file', 'error.csv', b'sku;title;title\nPRODUCT;a;b\n')])
            assert not result['preview'] and result['error'] and 'role="alert"' in result['html'], result
            checks += 1
            result = post(kind, token, [])
            assert not result['preview'] and result['validation'], result
            checks += 1
        # The CSV page of one area never imports another area or the Excel upload of the same session.
        token = get('attribute')['token']
        result = post('attribute', token, [('file', 'items.csv', b'sku;price\nPRODUCT;1\n')])
        assert not result['preview'] and result['report'] and 'missing_column' in {error['reason'] for error in result['report']['errors']}, result
        result = post('option', token, [('file', 'unknown.csv', b'parentsku;title;colour\nPRODUCT;Option;red\n')])
        assert result['preview'] and 'colour' in result['html'] and 'ITEMS_EXCEL_UNKNOWN_COLUMNS' not in result['html'], 'Unknown CSV columns were not reported'
        result = post('attribute', token, [], {'step': 'confirm', 'confirmation': result['confirmation']})
        assert not result['workbookResult'] and result['error'] == 'ITEMS_EXCEL_EXPIRED', 'A preview of another import page was confirmed'
        checks += 3
        result = post('item', token, [('file', 'large.csv', b'x' * 10240001)])
        assert not result['preview'] and 'file' in result['validation'], result
        checks += 1
        result = post('item', token, [('file', 'bad.csv', b'sku;title\nPRODUCT;bad\xff\n')])
        assert not result['preview'] and result['error'], result
        checks += 1
        result = post('item', token, [('file', 'bad.csv', b'sku;title;<script>; <script>\nPRODUCT;a;b;c\n')])
        assert not result['preview'] and '&lt;script&gt;' in result['html'] and '<script>' not in result['html'], result
        # A brand name from the file appears in the report only as text.
        result = post('item', token, [('file', 'brand.csv', b'sku;brand\nPRODUCT;<svg onload=alert(1)>\n')])
        assert not result['preview'] and '&lt;svg onload=alert(1)&gt;' in result['html'] and '<svg onload' not in result['html'], result
        checks += 2
        import importlib.util
        spec = importlib.util.spec_from_file_location('import_validation_http', Path(__file__).with_name('import-validation-http.py'))
        import_validation_http = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(import_validation_http)
        import_validation_http.run(opener, base, get, post, socket_path)
        print(f'PASS: {checks} real multipart upload, preview and confirmation, CSRF, file type, count, area, validation and error rendering checks')
    except BaseException:
        log.flush()
        print(log_path.read_text(), file=sys.stderr)
        raise
    finally:
        server.terminate()
        server.wait(timeout=10)
        log.close()


if __name__ == '__main__':
    run(sys.argv[1])
