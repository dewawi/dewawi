"""Real website administration forms with synthetic RENOCOLD data only."""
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
fixture = json.loads((work / 'bergcold-admin.json').read_text())
env = dict(os.environ, DEWAWI_TECHNICAL_TEST_SOCKET=sys.argv[2])
with socket.socket() as listener:
    listener.bind(('127.0.0.1', 0))
    port = listener.getsockname()[1]
address = 'http://127.0.0.1:' + str(port)
path = '/admin/shop/bergcold/id/' + str(fixture['siteid'])
client = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))


def check(ok, message):
    if not ok:
        raise AssertionError(message)


def request(route, values=None, role=None):
    data = urllib.parse.urlencode(values).encode() if values is not None else None
    try:
        with client.open(urllib.request.Request(address + route, data=data, headers={'X-Test-Role': role} if role else {}), timeout=60) as response:
            return response.status, response.read().decode()
    except urllib.error.HTTPError as error:
        return error.code, error.read().decode()


with (work / 'publication-admin-http.log').open('w') as log:
    server = subprocess.Popen(['php', '-S', '127.0.0.1:' + str(port), '-t', str(work), str(root / 'tests/security/fixtures/bergcold-admin-http.php')], env=env, stdout=log, stderr=log)
    try:
        for _ in range(100):
            try:
                request('/state')
                break
            except urllib.error.URLError:
                time.sleep(.05)
        before = request('/state')[1]
        status, page = request(path)
        check(status == 200 and 'RENOCOLD synthetic test' in page and 'data-publication-settings' in page, 'RENOCOLD management unavailable')
        csrf = re.search('name="csrf" value="([a-f0-9]+)"', page).group(1)
        global_csrf = re.search('name="_csrf" value="([a-f0-9]+)"', page).group(1)
        for role in ['guest', 'foreign', 'reader', 'site']:
            check(request(path, role=role)[0] in [403,404], 'Administration access bypass ' + role)
        global_csrf = re.search('name="_csrf" value="([a-f0-9]+)"', request(path)[1]).group(1)
        check(request(path, dict(csrf=csrf, operation='revoke', formid=fixture['formid']))[0] == 403, 'Central CSRF bypass')
        check(request(path, dict(csrf='bad', _csrf=global_csrf, operation='revoke', formid=fixture['formid']))[0] == 403, 'Admin CSRF bypass')
        check(request(path, dict(csrf=csrf, _csrf=global_csrf, operation='publish', sha256='0' * 64, authorized='1'))[0] == 409, 'Forged publication accepted')
        check(request('/admin/shop/bergcold/id/999999')[0] == 404, 'Foreign site guessed')
        for width in [390, 1280]:
            script = r'''
            (async function() {
              const frame=document.getElementById('workflow'), result=document.getElementById('result');
              const check=(ok,message) => { if(!ok) throw Error(message); };
              const nav=action => new Promise(resolve => { frame.onload=resolve; action(); });
              const d=() => frame.contentDocument;
              try {
                await nav(() => frame.src=TARGET);
                let form=d().querySelector('[data-publication-settings]');
                check(Number(form.querySelector('[name="ranges[water_outlet_degC][max]"]').value)===35,'Configured ranges not loaded');
                check(!d().querySelector('[name=rights_reference],[name=expires_at],[name=authorized]'),'Mandatory publication controls remain');
                check(d().querySelectorAll('[data-configuration-save]').length===1,'Primary save action is ambiguous');
                form.querySelector('[name=enabled]').checked=true;
                form.querySelector('[name="ranges[ambient_degC][min]"]').value='-35';
                await nav(() => form.requestSubmit());
                check(d().querySelector('[data-configuration-status]').dataset.configurationStatus==='enabled','Single save activation failed');
                check((await (await frame.contentWindow.fetch('/public?formid='+FORMID)).json()).available,'Enabled public selection unavailable');
                form=d().querySelector('[data-publication-settings]');
                check(form.querySelectorAll('[name="machines[]"]:checked').length===5,'Machine selection lost');
                check(Number(form.querySelector('[name="ranges[ambient_degC][min]"]').value)===-35,'Operator range update lost');
                form.querySelector('[name="ranges[ambient_degC][min]"]').value='99';
                await nav(()=>form.requestSubmit());
                check(d().querySelector('[role=alert]'),'Invalid range save accepted');
                form=d().querySelector('[data-publication-settings]');
                check(Number(form.querySelector('[name="ranges[ambient_degC][min]"]').value)===99 && form.querySelectorAll('[name="machines[]"]:checked').length===5,'Failed save discarded draft');
                check((await (await frame.contentWindow.fetch('/public?formid='+FORMID)).json()).available,'Failed save broke previous configuration');
                form.querySelector('[name="ranges[ambient_degC][min]"]').value='-35';
                form.querySelector('[name=enabled]').checked=false;
                await nav(()=>form.requestSubmit());
                check(d().querySelector('[data-configuration-status]').dataset.configurationStatus==='disabled','Disable save failed');
                check((await (await frame.contentWindow.fetch('/public?formid='+FORMID)).json()).manual,'Disabled selection lost manual fallback');
                form=d().querySelector('[data-publication-settings]');
                check(form.querySelectorAll('[name="machines[]"]:checked').length===5,'Disable discarded selection');
                form.querySelector('[name=enabled]').checked=true;
                await nav(()=>form.requestSubmit());
                check(d().querySelector('[data-configuration-status]').dataset.configurationStatus==='enabled','Reactivation failed');
                check(d().documentElement.scrollWidth<=frame.contentWindow.innerWidth,'Configuration form horizontal overflow');
                result.textContent='PASS: single save activation, no rights/expiry inputs, draft retention after invalid save, public calculation, disable/manual fallback and reactivation';
              } catch(e) { result.textContent='FAIL: '+e.message+' / '+d().body.textContent.slice(0,700); }
            })();
            '''.replace('TARGET', json.dumps(path)).replace('FORMID', str(fixture['formid']))
            (work / 'admin-browser.html').write_text('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0}iframe{width:100%;height:850px;border:0}pre{white-space:pre-wrap}</style><pre id="result">PENDING</pre><iframe id="workflow"></iframe><script>'+script+'</script>')
            browser = subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--user-data-dir='+str(work / ('chrome-admin-'+str(width))), '--window-size='+str(width)+',950', '--virtual-time-budget=30000', '--dump-dom', address+'/browser'], capture_output=True, text=True, timeout=90)
            marker = html.unescape(browser.stdout.split('<pre id="result">', 1)[-1].split('</pre>', 1)[0])
            print(str(width)+'px: '+marker)
            check(browser.returncode == 0 and marker.startswith('PASS:'), 'Publication browser failed')
        selection = fixture['selection']
        def sql(query):
            subprocess.run(['mariadb', '--no-defaults', '--socket='+sys.argv[2], '-uroot', 'technical_fresh'], input=query, text=True, capture_output=True, check=True)
        selection_ids = ','.join(str(value) for value in selection['machines'] + [selection['incomplete']])
        sql('UPDATE item SET deleted=0 WHERE id IN ('+selection_ids+')')
        try:
            for width in [390, 1280]:
                script = r'''
                (async function() {
                  const frame=document.getElementById('workflow'), result=document.getElementById('result');
                  const check=(ok,message)=>{if(!ok)throw Error(message)};
                  const nav=action=>new Promise(resolve=>{frame.onload=resolve;action()});
                  const d=()=>frame.contentDocument, form=()=>d().querySelector('[data-publication-settings]');
                  const browse=async()=>{await nav(()=>form().requestSubmit(form().querySelector('[name=operation][value=browse]')))};
                  try {
                    await nav(()=>frame.src=TARGET);
                    check(d().querySelectorAll('[data-machine-state=unavailable]').length===0,'Restored machines unavailable');
                    form().querySelectorAll('[name="machines[]"]').forEach(node=>node.checked=false);
                    form().querySelectorAll('[name="fields[]"]').forEach(node=>node.checked=false);
                    form().querySelector('[name=enabled]').checked=true;
                    form().querySelector('[name="ranges[ambient_degC][min]"]').value='-34';
                    form().querySelector('[name=machine_query]').value='ZZZ-SELECTION';
                    await browse();
                    check(d().querySelectorAll('[data-bergcold-page] [name="machines[]"]').length===25,'Candidate paging incomplete');
                    check(form().querySelectorAll('[name="fields[]"]:checked').length===0 && Number(form().querySelector('[name="ranges[ambient_degC][min]"]').value)===-34,'Draft fields or ranges reset while browsing');
                    d().querySelector('[data-bergcold-select-page]').click();
                    check(d().querySelector('[data-bergcold-explicit-count]').textContent==='25','Page selection/count failed');
                    form().querySelector('[name=machine_category]').value=CATEGORIES[1];
                    await browse();
                    check(form().querySelectorAll('[name="machines[]"]:checked').length===25,'Filter lost selection');
                    d().querySelector('[data-bergcold-select-page]').click();
                    form().querySelector('[name=machine_category]').value=CATEGORIES[2];
                    await browse();
                    check(form().querySelectorAll('[name="machines[]"]:checked').length===30,'Second group selection lost');
                    d().querySelector('[data-bergcold-select-page]').click();
                    form().querySelector('[name=machine_category]').value='0';
                    form().querySelector('[name=machine_page]').value='2';
                    await browse();
                    check(form().querySelectorAll('[name="machines[]"]:checked').length===45,'Pagination lost 45-machine selection');
                    await nav(()=>form().requestSubmit());
                    check(d().querySelector('[data-configuration-status]').dataset.configurationStatus==='enabled' && form().querySelectorAll('[name="machines[]"]:checked').length===45,'45-machine configuration save failed');
                    form().querySelectorAll('[name="machines[]"]').forEach(node=>node.checked=false);
                    CATEGORIES.forEach(id=>form().querySelector('[name="categories[]"][value="'+id+'"]').checked=true);
                    form().querySelector('[name=machine_query]').value='no matching candidate';
                    await browse();
                    check(d().querySelectorAll('[data-bergcold-page] [name="machines[]"]').length===0,'Search not applied');
                    await nav(()=>form().requestSubmit());
                    check(d().querySelector('[data-configuration-status]').dataset.configurationStatus==='enabled' && form().querySelectorAll('[name="machines[]"]:checked').length===45,'Full category save depends on display page');
                    form().querySelectorAll('[name="categories[]"]').forEach(node=>node.checked=false);
                    form().querySelector('[name=machine_query]').value='ZZZ-INCOMPLETE';
                    await browse();
                    check(d().querySelector('[data-machine-state=incomplete]'),'Incomplete candidate missing');
                    check(d().body.textContent.includes('Verdichteranzahl'),'Incomplete configuration lacks actionable diagnosis');
                    d().querySelector('[data-machine-state=incomplete] input').checked=true;
                    await nav(()=>form().requestSubmit());
                    check(d().querySelector('[role=alert]') && form().querySelectorAll('[name="machines[]"]:checked').length===46,'Invalid selection save lost operator choices');
                    check((await (await frame.contentWindow.fetch('/public?formid='+FORMID)).json()).available,'Invalid selection save partially changed publication');
                    check(d().documentElement.scrollWidth<=frame.contentWindow.innerWidth,'Selection form overflow');
                    result.textContent='PASS: search/category filters, page group selection, persistent 45-machine selection, complete category save, incomplete diagnostics and failed-save selection retention';
                  } catch(e) {result.textContent='FAIL: '+e.message+' / '+d().body.textContent.slice(0,700)}
                })();
                '''.replace('TARGET', json.dumps(path+'?formid='+str(selection['formid']))).replace('CATEGORIES', json.dumps([str(value) for value in selection['categories']])).replace('FORMID', str(selection['formid']))
                (work/'admin-browser.html').write_text('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0}iframe{width:100%;height:850px;border:0}pre{white-space:pre-wrap}</style><pre id="result">PENDING</pre><iframe id="workflow"></iframe><script>'+script+'</script>')
                browser = subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--user-data-dir='+str(work/('chrome-selection-'+str(width))), '--window-size='+str(width)+',950', '--virtual-time-budget=60000', '--dump-dom', address+'/browser'], capture_output=True, text=True, timeout=120)
                marker = html.unescape(browser.stdout.split('<pre id="result">',1)[-1].split('</pre>',1)[0])
                print(str(width)+'px: '+marker)
                check(browser.returncode==0 and marker.startswith('PASS:'), 'Machine selection browser failed')
        finally:
            sql('UPDATE item SET deleted=1 WHERE id IN ('+selection_ids+')')
        check(request('/state')[1] == before, 'Publication changed articles, attributes, technical revisions, inquiries or quotes')
        check(not re.search('PHP (Warning|Fatal)', (work / 'publication-admin-http.log').read_text()), 'PHP error in admin path')
        print('PASS: publication HTTP guest/reader/tenant/site denial, CSRF, forged preview and unchanged ERP data')
    except Exception:
        print((work / 'publication-admin-http.log').read_text())
        raise
    finally:
        server.terminate()
        server.wait(timeout=10)
