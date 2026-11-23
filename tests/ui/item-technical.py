"""N2A controller, existing FileManager upload and real Chromium interaction tests."""
from pathlib import Path
import html
import http.cookiejar
import json
import os
import re
import shutil
import socket
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
import zipfile
import tarfile
import io

root = Path(__file__).resolve().parents[2]
work = Path(sys.argv[1]).resolve()
if not str(work).startswith('/tmp/dewawi-technical-test-') or sys.argv[2] != str(work / 'mysql.sock'):
    raise RuntimeError('Only disposable article technical test databases are accepted')
base = work / 'article-files'
shutil.copytree(root / 'library/FileManager', base / 'library/FileManager')
(base / 'cache').mkdir(exist_ok=True)
with socket.socket() as listener:
    listener.bind(('127.0.0.1', 0))
    port = listener.getsockname()[1]
address = f'http://127.0.0.1:{port}'
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
endpoint = '/items/item/technical/id/3500'

def fetch(path, data=None, role=None, raw=False, method=None):
    headers = {'X-Test-Role': role} if role else {}
    if isinstance(data, dict):
        data = urllib.parse.urlencode(data).encode()
        headers['Content-Type'] = 'application/x-www-form-urlencoded'
    request = urllib.request.Request(address + path, data=data, headers=headers, method=method)
    try:
        with opener.open(request) as response:
            return response.status, response.read(), response.headers
    except urllib.error.HTTPError as error:
        return error.code, error.read(), error.headers

script = r'''
(async function () {
 const output = document.querySelector('#result');
 const panel = document.querySelector('[data-technical-panel]');
 function check(ok, message) { if (!ok) throw new Error(message); }
 async function ready(action) {
   const wait = new Promise(resolve => {
     const observer = new MutationObserver(() => {
       if (panel.getAttribute('aria-busy') === 'false') { observer.disconnect(); resolve(); }
     });
     observer.observe(panel, {attributes:true});
   });
   action(); await wait;
 }
 try {
   const context = await (await fetch('/context')).json();
   const bytes = await (await fetch('/fixture.xls')).blob();
   const upload = new FormData(); upload.append('csrf_token', context.manager_csrf);
   const sourceName = 'browser-' + innerWidth + '.xls';
   upload.append('fldr', context.folder + '/'); upload.append('files[]', bytes, sourceName);
   const sent = await fetch('/library/FileManager/upload.php', {method:'POST',body:upload});
   check(sent.ok, 'Existing manager XLS upload failed');
   await ready(() => panel.querySelector('[data-technical-open]').click());
   let source = panel.querySelector('select[name=filename]'); source.value = sourceName;
   check(source.value === sourceName, 'Uploaded source not listed');
   await ready(() => source.form.requestSubmit());
   let confirm = panel.querySelector('input[value=create]');
   check(confirm && panel.textContent.includes('C0_to_C9') && panel.textContent.includes('Standardbedingungen'), 'Validated coefficient preview absent');
   check(!panel.querySelector('input[value=activate][data-preview]'), 'Unexpected activation');
   await ready(() => confirm.form.requestSubmit());
   check(!panel.querySelector('[role=alert]'), 'Creation failed');
   let activate = Array.from(panel.querySelectorAll('input[value=activate]')).pop();
   check(activate, 'New revision was activated implicitly');
   const revision = activate.form.querySelector('[name=revision]').value;
   await ready(() => activate.form.requestSubmit());
   check(!panel.querySelector('[role=alert]'), 'Activation failed');
   const current = Array.from(panel.querySelectorAll('details')).find(d => d.querySelector('summary').textContent.includes('Revision ' + revision));
   check(current && current.querySelector('summary').textContent.includes('aktiv') && !current.querySelector('input[value=activate]'), 'Active revision not shown');
   check(panel.querySelectorAll('form form').length === 0, 'Nested forms');
   check(document.documentElement.scrollWidth <= innerWidth + 1, 'Horizontal overflow');
   output.textContent = 'PASS: N2A upload, preview, explicit creation and activation';
 } catch(error) { output.textContent = 'FAIL: ' + error.stack; }
})();
'''
(work / 'article-browser.html').write_text('<!doctype html><html lang="de"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/css/ui.css"><script src="/jquery.js"></script><script src="/js/item-technical.js"></script><body><pre id="result">PENDING</pre><section class="dw-card dw-item-technical" data-technical-panel data-url="' + endpoint + '"><button type="button" data-technical-open>Quellen laden</button><div data-technical-content aria-live="polite"></div></section><script>' + script + '</script></body></html>')
with (work / 'article-http.log').open('w') as log:
    server = subprocess.Popen(['php', '-S', f'127.0.0.1:{port}', '-t', str(base), str(root / 'tests/security/fixtures/item-technical-http.php')], env=dict(os.environ, DEWAWI_TECHNICAL_TEST_SOCKET=sys.argv[2]), stdout=log, stderr=log)
    try:
        for _ in range(100):
            try:
                status, body, _ = fetch('/context')
                if status == 200:
                    context = json.loads(body)
                    break
            except OSError:
                pass
            time.sleep(.05)
        else:
            raise RuntimeError((work / 'article-http.log').read_text())
        status, body, headers = fetch(endpoint)
        assert status == 200 and b'source.xls' in body and headers['Cache-Control'] == 'private, no-store', (status, body[:500])
        for role in ['guest', 'foreign']:
            assert fetch(endpoint, role=role)[0] == 403
        assert fetch(endpoint, {'operation': 'preview', 'filename': 'source.xls', 'type': 'compressor_polynomial', 'csrf': 'wrong'})[0] == 403
        assert fetch(endpoint, {'operation': 'preview', 'filename': '../source.xls', 'type': 'compressor_polynomial', 'csrf': context['csrf']})[0] == 422
        assert fetch(endpoint, method='PUT')[0] == 405
        status, preview, _ = fetch(endpoint, {'operation': 'preview', 'filename': 'source.xls', 'type': 'compressor_polynomial', 'csrf': context['csrf']})
        assert status == 200 and b'preview_hash' in preview
        assert fetch('/library/FileManager/execute.php?action=delete_folder', {'path': context['folder'] + '/technical', 'csrf_token': context['manager_csrf']})[0] == 403
        assert fetch('/library/FileManager/execute.php?action=rename_file', {'path': context['folder'] + '/technical/r1/source.xls', 'name': 'changed.xls', 'csrf_token': context['manager_csrf']})[0] == 403
        article = base / 'files' / context['folder']
        before = (article / 'technical/r1/data.json').read_bytes()
        with zipfile.ZipFile(article / 'archive.zip', 'w') as archive:
            archive.writestr('technical/r900/data.json', 'forged')
        with tarfile.open(article / 'archive.tar', 'w') as archive:
            entry = tarfile.TarInfo('technical/r900/data.json'); entry.size = 6
            archive.addfile(entry, io.BytesIO(b'forged'))
        for archive in ['archive.zip', 'archive.tar']:
            assert fetch('/library/FileManager/ajax_calls.php?action=extract', {'path': context['folder'] + '/' + archive, 'csrf_token': context['manager_csrf']})[0] == 403
        assert (article / 'technical/r1/data.json').read_bytes() == before and not (article / 'technical/r900').exists()
        for width in [390, 1280]:
            result = subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--user-data-dir=' + str(work / f'chromium-n2a-{width}'), f'--window-size={width},900', '--virtual-time-budget=20000', '--dump-dom', address + '/browser'], capture_output=True, text=True, timeout=60)
            assert result.returncode == 0 and 'PASS: N2A upload' in result.stdout, result.stdout[-4000:] + (work / 'article-http.log').read_text()[-3000:]
        print('PASS: N2A HTTP permissions, CSRF, paths, protected archives; Chromium 390/1280px existing manager XLS upload and complete revision workflow')
    finally:
        if sys.exc_info()[0]:
            print((work / 'article-http.log').read_text()[-8000:])
        server.terminate()
        server.wait(timeout=10)
