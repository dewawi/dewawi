"""Existing authenticated technical controller and AJAX forms, disposable articles only."""
from pathlib import Path
import html
import http.cookiejar
import json
import os
import re
import socket
import subprocess
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

root = Path(__file__).resolve().parents[2]
work = Path(sys.argv[1]).resolve()
if not str(work).startswith('/tmp/dewawi-technical-test-') or sys.argv[2] != str(work / 'mysql.sock'):
    raise RuntimeError('Only disposable technical data accepted')
fixture = json.loads((work / 'bergcold-envelope-batch.json').read_text())
env = dict(os.environ, DEWAWI_TECHNICAL_TEST_SOCKET=sys.argv[2], DEWAWI_BERGCOLD_ATTRIBUTE_TEST_FIXTURE='bergcold-envelope-batch.json')
with socket.socket() as listener:
    listener.bind(('127.0.0.1', 0))
    port = listener.getsockname()[1]
address = 'http://127.0.0.1:' + str(port)
client = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
path = '/items/item/technical/id/' + str(fixture['itemid'])


def check(ok, message):
    if not ok:
        raise AssertionError(message)


def request(route, values=None, role=None):
    data = urllib.parse.urlencode(values).encode() if values is not None else None
    try:
        with client.open(urllib.request.Request(address + route, data=data, headers={'X-Test-Role': role} if role else {}), timeout=90) as response:
            return response.status, response.read().decode()
    except urllib.error.HTTPError as error:
        return error.code, error.read().decode()


with (work / 'envelope-http.log').open('w') as log:
    server = subprocess.Popen(['php', '-S', '127.0.0.1:' + str(port), '-t', str(work), str(root / 'tests/security/fixtures/bergcold-attributes-http.php')], env=env, stdout=log, stderr=log)
    try:
        for _ in range(100):
            try:
                request('/state')
                break
            except urllib.error.URLError:
                time.sleep(.05)
        before = request('/state')[1]
        status, page = request(path)
        check(status == 200 and 'data-envelope-batch' in page, 'Batch entry missing')
        csrf = re.search('name="csrf" value="([a-f0-9]+)"', page).group(1)
        post = dict(csrf=csrf, operation='envelope_preview')
        check(request(path, dict(post, csrf='bad'))[0] == 403, 'Batch CSRF bypass')
        for role in ['guest', 'foreign', 'site']:
            check(request(path, post, role=role)[0] == 403, 'Batch access bypass ' + role)
        check(request(path, dict(post, ownerid=500))[0] == 422, 'Client owner accepted')
        status, page = request(path, post)
        check(status == 200 and page.count('<tr><td>ENV-') == 26 and 'Polynome, Einheiten' in page and '11,1' not in page, '26-article batch preview failed')
        plan = re.search('name="plan_sha256" value="([a-f0-9]+)"', page).group(1)
        create = dict(csrf=csrf, operation='envelope_create', plan_sha256=plan)
        check(request(path, create)[0] == 422, 'Unconfirmed creation')
        check(request(path, dict(create, confirmed='1', plan_sha256='0' * 64))[0] == 409, 'Forged plan')
        check(request('/state')[1] == before, 'Preview/errors changed business state')
        for width in [390, 1280]:
            script = r'''
            (async function() {
              const frame=document.getElementById('workflow'), result=document.getElementById('result');
              const check=(ok,message) => { if(!ok) throw Error(message); };
              const wait=test => new Promise((resolve,reject) => { let n=0; const timer=setInterval(() => { if(test()) { clearInterval(timer); resolve(); } else if(++n>1200) { clearInterval(timer); reject(Error('AJAX timeout')); } },50); });
              const d=() => frame.contentDocument;
              const form=operation => d().querySelector('[name=operation][value=envelope_'+operation+']').form;
              const ready=() => d().querySelector('[data-technical-panel][aria-busy=false]');
              try {
                await new Promise(resolve => { frame.onload=resolve; frame.src='/host'; });
                d().querySelector('[data-technical-open]').click();
                await wait(() => d().querySelector('[data-envelope-batch]') && ready());
                form('preview').requestSubmit();
                await wait(() => [...d().querySelectorAll('[data-envelope-batch] tbody tr')].filter(row => row.cells[0] && row.cells[0].textContent.startsWith('ENV-')).length===26 && ready());
                check(d().body.textContent.includes('Polynome, Einheiten') && d().body.textContent.includes('AB470335763668en-000202.pdf') && d().body.textContent.includes('AB288965961751en-001701.pdf'),'Source/unchanged evidence absent');
                check(!form('create').checkValidity(),'Creation confirmation not required');
                form('create').querySelector('[name=confirmed]').checked=true; form('create').requestSubmit();
                await wait(() => d().querySelector('[name=operation][value=envelope_activate]') && ready());
                check(!form('activate').checkValidity(),'Activation confirmation not separate');
                form('activate').querySelector('[name=confirmed]').checked=true; form('activate').requestSubmit();
                await wait(() => ready() && [...d().querySelectorAll('[data-envelope-batch] [role=status]')].some(p => p.textContent.includes('Erstellte Revisionen aktivieren: 26 erfolgreich')));
                check(d().documentElement.scrollWidth<=frame.contentWindow.innerWidth,'Horizontal overflow');
                check(!d().body.textContent.includes('coefficients_C0_to_C9'),'Raw polynomial disclosure');
                result.textContent='PASS: 26-article technical AJAX preview, distinct required creation/activation confirmations, safe already-active retry, manufacturer evidence, responsive rendering';
              } catch(e) { result.textContent='FAIL: '+e.message; }
            })();
            '''
            (work / 'attribute-browser.html').write_text('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0}iframe{width:100%;height:850px;border:0}pre{white-space:pre-wrap}</style><pre id="result">PENDING</pre><iframe id="workflow"></iframe><script>' + script + '</script>')
            browser = subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--user-data-dir=' + str(work / ('chrome-envelope-' + str(width))), '--window-size=' + str(width) + ',950', '--virtual-time-budget=90000', '--dump-dom', address + '/browser'], capture_output=True, text=True, timeout=150)
            marker = html.unescape(browser.stdout.split('<pre id="result">', 1)[-1].split('</pre>', 1)[0])
            print(str(width) + 'px: ' + marker)
            check(browser.returncode == 0 and marker.startswith('PASS:'), 'Batch browser failed')
        check(request('/state')[1] == before, 'Already-active browser retry changed business state')
        check(not re.search('PHP (Warning|Fatal)', (work / 'envelope-http.log').read_text()), 'PHP error in batch UI')
        print('PASS: batch HTTP authentication, tenant/site denial, CSRF, strict fields, unconfirmed/forged plan denial and read-only preview')
    except Exception:
        print((work / 'envelope-http.log').read_text())
        raise
    finally:
        server.terminate()
        server.wait(timeout=10)
