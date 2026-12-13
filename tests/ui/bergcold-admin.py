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
        status, page = request(path+'?formid='+str(fixture['formid']))
        check(status == 200 and 'RENOCOLD synthetic test' in page and 'data-publication-settings' in page, 'RENOCOLD management unavailable')
        check(request(path.replace('/bergcold/','/selection/')+'?formid='+str(fixture['formid']))[0] == 200, 'Canonical product selection route unavailable')
        csrf = re.search('name="csrf" value="([a-f0-9]+)"', page).group(1)
        global_csrf = re.search('name="_csrf" value="([a-f0-9]+)"', page).group(1)
        for role in ['guest', 'foreign', 'reader', 'site']:
            check(request(path, role=role)[0] in [403,404], 'Administration access bypass ' + role)
        global_csrf = re.search('name="_csrf" value="([a-f0-9]+)"', request(path+'?formid='+str(fixture['formid']))[1]).group(1)
        check(request(path, dict(csrf=csrf, operation='revoke', formid=fixture['formid']))[0] == 403, 'Central CSRF bypass')
        check(request(path, dict(csrf='bad', _csrf=global_csrf, operation='revoke', formid=fixture['formid']))[0] == 403, 'Admin CSRF bypass')
        check(request(path, dict(csrf=csrf, _csrf=global_csrf, operation='publish', sha256='0' * 64, authorized='1'))[0] == 409, 'Forged publication accepted')
        check(request('/admin/shop/bergcold/id/999999')[0] == 404, 'Foreign site guessed')
        check(request(path, dict(csrf=csrf, _csrf=global_csrf, operation='save', formid=fixture['formid'], items='invalid'))[0] == 409, 'Malformed selection input not rejected safely')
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
                check(Number(form.querySelector('[name="parameters[water_outlet_degC][max]"]').value)===35,'Configured ranges not loaded');
                check(!d().querySelector('[name=rights_reference],[name=expires_at],[name=authorized]'),'Mandatory publication controls remain');
                check(d().querySelectorAll('[data-configuration-save]').length===1,'Primary save action is ambiguous');
                form.querySelector('[name=enabled]').checked=true;
                form.querySelector('[name="parameters[ambient_degC][min]"]').value='-35';
                await nav(() => form.querySelector('[data-configuration-save]').click());
                check(d().querySelector('[data-configuration-status]').dataset.configurationStatus==='enabled','Single save activation failed');
                check((await (await frame.contentWindow.fetch('/public?formid='+FORMID)).json()).available,'Enabled public selection unavailable');
                form=d().querySelector('[data-publication-settings]');
                check(form.querySelectorAll('[name="items[]"]:checked').length===5,'Machine selection lost');
                check(Number(form.querySelector('[name="parameters[ambient_degC][min]"]').value)===-35,'Operator range update lost');
                form.querySelector('[name="parameters[ambient_degC][min]"]').value='99';
                await nav(()=>form.querySelector('[data-configuration-save]').click());
                check(d().querySelector('[role=alert]'),'Invalid range save accepted');
                form=d().querySelector('[data-publication-settings]');
                check(Number(form.querySelector('[name="parameters[ambient_degC][min]"]').value)===99 && form.querySelectorAll('[name="items[]"]:checked').length===5,'Failed save discarded draft');
                check((await (await frame.contentWindow.fetch('/public?formid='+FORMID)).json()).available,'Failed save broke previous configuration');
                form.querySelector('[name="parameters[ambient_degC][min]"]').value='-35';
                form.querySelector('[name=enabled]').checked=false;
                await nav(()=>form.querySelector('[data-configuration-save]').click());
                check(d().querySelector('[data-configuration-status]').dataset.configurationStatus==='disabled','Disable save failed');
                check((await (await frame.contentWindow.fetch('/public?formid='+FORMID)).json()).manual,'Disabled selection lost manual fallback');
                form=d().querySelector('[data-publication-settings]');
                check(form.querySelectorAll('[name="items[]"]:checked').length===5,'Disable discarded selection');
                form.querySelector('[name=enabled]').checked=true;
                await nav(()=>form.querySelector('[data-configuration-save]').click());
                check(d().querySelector('[data-configuration-status]').dataset.configurationStatus==='enabled','Reactivation failed');
                check(d().documentElement.scrollWidth<=frame.contentWindow.innerWidth,'Configuration form horizontal overflow');
                result.textContent='PASS: single save activation, no rights/expiry inputs, draft retention after invalid save, public calculation, disable/manual fallback and reactivation';
              } catch(e) { result.textContent='FAIL: '+e.message+' / '+d().body.textContent.slice(0,700); }
            })();
            '''.replace('TARGET', json.dumps(path+'?formid='+str(fixture['formid']))).replace('FORMID', str(fixture['formid']))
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
                  const browse=async()=>{await nav(()=>form().querySelector('[name=operation][value=browse]').click())};
                  const save=async()=>{await nav(()=>form().querySelector('[data-configuration-save]').click())};
                  const state=async()=>await (await frame.contentWindow.fetch('/configuration-state?formid='+FORMID)).json();
                  const selected=()=>[...form().querySelectorAll('[name="items[]"]:checked')].map(node=>Number(node.value)).sort((a,b)=>a-b);
                  const status=()=>d().querySelector('[data-configuration-status]').dataset.configurationStatus;
                  const retained=()=>{
                    check(!frame.contentWindow.fixtureErrors.length,'Shared JavaScript failed: '+frame.contentWindow.fixtureErrors.join('; '));
                    check(JSON.stringify(selected())===JSON.stringify(MACHINES),'Saved 45-machine selection lost');
                    check(/^[a-f0-9]{64}$/.test(form().querySelector('[name=configuration_sha256]').value),'Saved checksum missing');
                    check(Number(form().querySelector('[name="parameters[ambient_degC][min]"]').value)===-34,'Saved range lost');
                    check(form().querySelector('[name="output_fields[]"][value=price]').checked && !form().querySelector('[name="output_fields[]"][value=description]').checked,'Saved output fields lost');
                  };
                  try {
                    await nav(()=>frame.src=TARGET);
                    check(frame.contentWindow.Dewawi && d().querySelector('.dw-app-shell #content [data-selection-admin]'),'Regular ERP layout/global JavaScript missing');
                    check(d().querySelectorAll('[data-item-state=unavailable]').length===0,'Restored machines unavailable');
                    form().querySelectorAll('[name="items[]"],[name="categories[]"],[name="output_fields[]"]').forEach(node=>node.checked=false);
                    form().querySelector('[name="output_fields[]"][value=price]').checked=true;
                    form().querySelector('[name=enabled]').checked=false;
                    form().querySelector('[name="parameters[ambient_degC][min]"]').value='-34';
                    form().querySelector('[name=query]').value='R454B';
                    await browse();
                    check(d().querySelectorAll('[data-selection-page] [name="items[]"]').length===25,'R454B first page incomplete');
                    d().querySelector('[data-selection-select-page]').click();
                    check(d().querySelector('[data-selection-explicit-count]').textContent==='25' && d().querySelector('[data-selection-resolved-count]').textContent==='25','First page counts failed');
                    form().querySelector('[name=page]').value='2';
                    await browse();
                    check(selected().length===25 && d().querySelectorAll('[data-selection-page] [name="items[]"]').length===20,'Second page or off-page selection incorrect');
                    d().querySelector('[data-selection-select-page]').click();
                    check(selected().length===45 && d().querySelector('[data-selection-resolved-count]').textContent==='45','Second page selection/count failed');
                    const beforeMissing=(await state()).hash;
                    form().action=TARGET+'&storage=missing'; await save();
                    check(!d().querySelector('[role=alert]') && selected().length===45 && !form().querySelector('[name=enabled]').checked && (await state()).hash!==beforeMissing && (await state()).request.status===200,'Database save still requires publication directories');
                    form().action=TARGET; await save();
                    check(!d().querySelector('[role=alert]') && d().body.textContent.includes('Auslegungskonfiguration gespeichert.'),'Save did not report success');
                    check(status()==='disabled','Disabled save activated public selection');
                    retained();
                    check(form().querySelector('[name=query]').value==='R454B' && form().querySelector('[name=page]').value==='2','Save reset search/page');
                    let stored=await state();
                    check(stored.request.method==='POST' && stored.request.operation==='save' && stored.request.status===200 && stored.request.items.length===45,'Save POST did not contain all machine IDs');
                    check(stored.hash===form().querySelector('[name=configuration_sha256]').value && JSON.stringify(stored.manifest.configuration.machines)===JSON.stringify(MACHINES),'Actual database revision does not match saved page');
                    check(stored.manifest.status==='revoked' && stored.manifest.configuration.enabled===0,'Disabled settings not persisted');
                    check((await (await frame.contentWindow.fetch('/public?formid='+FORMID)).json()).manual,'Disabled save enabled public calculation');
                    await nav(()=>frame.contentWindow.location.assign(TARGET)); retained();
                    await nav(()=>frame.src='/away');
                    await nav(()=>d().querySelector('a').click()); retained();
                    check(status()==='disabled','Reopening changed activation state');
                    form().querySelector('[name=category]').value=CATEGORIES[1]; await browse(); retained();
                    form().querySelectorAll('[name="items[]"]').forEach(node=>node.checked=false);
                    CATEGORIES.forEach(id=>form().querySelector('[name="categories[]"][value="'+id+'"]').click());
                    check(d().querySelector('[data-selection-resolved-count]').textContent==='…','Pending category resolution displayed a false count');
                    form().querySelector('[name=query]').value='no matching candidate'; await browse();
                    check(d().querySelectorAll('[data-selection-page] [name="items[]"]').length===0,'Search not applied');
                    await save(); retained(); check(status()==='disabled','Category save activated selection');
                    stored=await state(); check(stored.request.categories.length===3 && stored.manifest.configuration.machines.length===45,'Complete categories not persisted');
                    await nav(()=>frame.contentWindow.location.assign(TARGET)); retained();
                    form().querySelector('[name=enabled]').checked=true;
                    const beforeCatalog=(await state()).hash;
                    form().action=TARGET+'&storage=catalog-missing'; await save();
                    check(!d().querySelector('[role=alert]') && selected().length===45 && form().querySelector('[name=enabled]').checked && (await state()).hash!==beforeCatalog && (await state()).request.status===200,'Database activation still requires a catalog directory');
                    form().action=TARGET; await save(); retained();
                    check(status()==='enabled' && (await (await frame.contentWindow.fetch('/public?formid='+FORMID)).json()).available,'45-machine activation failed');
                    form().querySelector('[name=enabled]').checked=false; await save(); retained();
                    check(status()==='disabled' && (await (await frame.contentWindow.fetch('/public?formid='+FORMID)).json()).manual,'Disable/manual fallback failed');
                    form().querySelector('[name=enabled]').checked=true; await save(); retained();
                    check(status()==='enabled','45-machine reactivation failed');
                    const stale=form().querySelector('[name=configuration_sha256]').value;
                    await save(); let current=(await state()).hash;
                    form().querySelector('[name=configuration_sha256]').value=stale; await save();
                    check(d().querySelector('[role=alert]') && selected().length===45 && (await state()).hash===current,'Concurrent save lost draft or overwrote configuration');
                    await nav(()=>frame.contentWindow.location.assign(TARGET));
                    form().querySelector('[name=query]').value='ZZZ-INCOMPLETE'; await browse();
                    check(d().querySelector('[data-item-state=incomplete]') && d().body.textContent.includes('Verdichteranzahl'),'Incomplete candidate/diagnosis missing');
                    // An incomplete machine may stay selected: it is reported with its reason and offered once its data is complete.
                    const incomplete=d().querySelector('[data-item-state=incomplete] input').value; d().querySelector('[data-item-state=incomplete] input').checked=true; await save();
                    const count=name=>Number(d().querySelector('[data-count='+name+']').textContent);
                    check(!d().querySelector('[role=alert]') && selected().length===46 && status()==='partial' && count('selected')===46 && count('ready')===45 && count('unavailable')===1 && d().querySelector('[data-item-state=incomplete] [data-item-reason]').textContent.includes('Verdichteranzahl') && (await state()).hash!==current,'Incomplete machine not kept with its reason');
                    form().querySelector('[name="items[]"][value="'+incomplete+'"]').checked=false; await save();
                    check(status()==='enabled' && selected().length===45,'Removing the incomplete machine failed'); current=(await state()).hash;
                    await nav(()=>frame.contentWindow.location.assign(TARGET));
                    form().querySelector('[name=enabled]').checked=false;
                    form().action=TARGET+'&database=write-failure'; await save();
                    check(d().querySelector('[role=alert]') && selected().length===45 && !form().querySelector('[name=enabled]').checked && (await state()).hash===current,'Storage write failure lost draft or changed publication');
                    await nav(()=>frame.contentWindow.location.assign(TARGET+'&database=invalid'));
                    check(d().querySelector('[role=alert]') && !form(),'Corrupt database configuration silently became empty defaults');
                    for(const storage of ['unreadable','invalid','missing']) {
                      await nav(()=>frame.contentWindow.location.assign(TARGET+'&storage='+storage)); retained();
                      check(!d().querySelector('[role=alert]'),'Database configuration depends on legacy storage');
                    }
                    await nav(()=>frame.contentWindow.location.assign(TARGET)); retained();
                    check(d().documentElement.scrollWidth<=frame.contentWindow.innerWidth,'Selection form overflow');
                    result.textContent='PASS: full ERP layout/global.js, R454B 25+20 selection, disabled 45-machine persistence/checksum/reload/reopen, three categories, ranges/fields, activation cycle, stale/invalid/permission failures and database rollback/errors and environment independence';
                  } catch(e) {result.textContent='FAIL: '+e.message+' / '+d().body.textContent.slice(0,700)}
                })();
                '''.replace('TARGET', json.dumps(path+'?formid='+str(selection['formid']))).replace('CATEGORIES', json.dumps([str(value) for value in selection['categories']])).replace('FORMID', str(selection['formid'])).replace('MACHINES', json.dumps(selection['machines']))
                (work/'admin-browser.html').write_text('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0}iframe{width:100%;height:850px;border:0}pre{white-space:pre-wrap}</style><pre id="result">PENDING</pre><iframe id="workflow"></iframe><script>'+script+'</script>')
                browser = subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--user-data-dir='+str(work/('chrome-selection-'+str(width))), '--window-size='+str(width)+',950', '--virtual-time-budget=120000', '--dump-dom', address+'/browser'], capture_output=True, text=True, timeout=240)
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
        fault = work/'publication-fault'
        if fault.exists():
            fault.chmod(0o750)
            for entry in fault.iterdir(): entry.chmod(0o640)
