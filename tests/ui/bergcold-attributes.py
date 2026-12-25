"""Authenticated read-only BERGCOLD sizing without an Inquiry, on disposable data."""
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
fixture = json.loads((work / 'bergcold-attributes.json').read_text())
with socket.socket() as s:
    s.bind(('127.0.0.1', 0))
    port = s.getsockname()[1]
address = 'http://127.0.0.1:' + str(port)
client = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
path = '/items/item/technical/id/' + str(fixture['itemid'])


def check(ok, message):
    if not ok:
        raise AssertionError(message)


def request(route, values=None, role=None):
    data = urllib.parse.urlencode(values).encode() if values is not None else None
    headers = {'X-Test-Role': role} if role else {}
    try:
        with client.open(urllib.request.Request(address + route, data=data, headers=headers), timeout=30) as response:
            return response.status, response.read().decode()
    except urllib.error.HTTPError as error:
        return error.code, error.read().decode()


env = dict(os.environ, DEWAWI_TECHNICAL_TEST_SOCKET=sys.argv[2])
with (work / 'attributes-http.log').open('w') as log:
    server = subprocess.Popen(['php', '-S', '127.0.0.1:' + str(port), '-t', str(work), str(root / 'tests/security/fixtures/bergcold-attributes-http.php')], env=env, stdout=log, stderr=log)
    try:
        for _ in range(100):
            try:
                request('/state')
                break
            except urllib.error.URLError:
                time.sleep(.05)
        before = request('/state')[1]
        for role in ['guest', 'foreign', 'site']:
            check(request(path, role=role)[0] == 403, 'Unauthorized sizing entry: ' + role)
        check(request('/items/item/technical/id/999999')[0] == 403, 'Guessed item access')
        status, page = request(path)
        check(status == 200 and 'data-bergcold-sizing' in page and 'inquiry_token' not in page, 'Standalone technical form missing')
        csrf = re.search('name="csrf" value="([a-f0-9]+)"', page).group(1)
        export = dict(csrf=csrf, operation='bergcold_publication')
        check(request(path, dict(export, csrf='bad'))[0] == 403, 'Snapshot export CSRF bypass')
        for role in ['guest', 'foreign', 'site']:
            check(request(path, export, role=role)[0] == 403, 'Unauthorized snapshot export: ' + role)
        check(request(path, dict(export, siteid='1'))[0] == 422, 'Export accepted publication activation fields')
        status, document = request(path, export)
        snapshot = json.loads(document)
        check(status == 200 and snapshot['format'] == 'dewawi-bergcold-attribute-catalog' and len(snapshot['catalog']['machines']) == 45 and snapshot['required_source_sha256s'], 'Private attribute snapshot export failed')
        check('publication_key' not in snapshot and 'rights' not in snapshot and 'status' not in snapshot, 'Export granted publication authorization')
        values = dict(csrf=csrf, operation='bergcold', required_cooling_kW='35', water_outlet_degC='10', ambient_degC='35')
        check(request(path, dict(values, csrf='bad'))[0] == 403, 'Sizing CSRF bypass')
        check(request(path, dict(values, payload_sha256='0' * 64))[0] == 422, 'Client technical identity accepted')
        check(request(path, dict(values, water_outlet_degC='NaN'))[0] == 422, 'Invalid temperature accepted')
        status, page = request(path, values)
        check(status == 200 and page.count('<article class="dw-card"') == 45 and 'Ausgewählte Bedingungen' in page, '45 alternatives not rendered')
        check('coefficients_C0_to_C9' not in page and 'database-itematr-snapshot.json' not in page, 'Unexpected raw data display')
        # Rejected machines name their main limit; the specific check reasons stay on demand, the method's assumptions are not listed.
        status, page = request(path, dict(values, water_outlet_degC='2'))
        check(status == 200 and '<article class="dw-card"' not in page and page.count('Frostgefahr') >= 45 and page.count('<summary>Prüfgründe</summary>') >= 45 and 'fixed_temperature_approaches_are_assumptions' not in page and 'SELECTION_LIMIT_' not in page, 'Rejected machines without readable limit')
        # Comparison with successors, replacements and alternatives: the same rules as the sizing, accessories not compared.
        relations = fixture['relations']
        status, page = request(path)
        check(status == 200 and 'data-relation-comparison' in page, 'Relation comparison missing on the technical tab')
        compare = dict(csrf=csrf, operation='relation_comparison')
        check(request(path, dict(compare, csrf='bad'))[0] == 403, 'Relation comparison CSRF bypass')
        for role in ['guest', 'foreign', 'site']:
            check(request(path, compare, role=role)[0] == 403, 'Unauthorized relation comparison: ' + role)
        check(request(path, dict(compare, relateditemid='1'))[0] == 422, 'Relation comparison accepted foreign fields')
        check(request(path, dict(compare, water_outlet_degC='NaN', ambient_degC='35'))[0] == 422, 'Invalid comparison point accepted')
        check(request(path, dict(compare, water_outlet_degC='10'))[0] == 422, 'Half an operating point accepted')
        status, page = request(path, compare)
        section = page.split('data-relation-comparison', 1)[-1]
        check(status == 200 and section.count('<tr>') == 5 and 'Normpunkt' in section and 'Dieser Artikel' in section and 'Nachfolger' in section and 'Alternative' in section
              and 'Ersatz<br><small>nicht bestätigt</small>' in section and 'Zubehör' not in section and 'deckt den Bedarf' in section and 'keine Freigabe des Herstellers' in section, 'Standard point relation comparison: ' + section[:3000])
        check('coefficients_C0_to_C9' not in section and 'RELATION_COMPARE_' not in section, 'Raw data or untranslated text in the relation comparison')
        status, page = request(path, dict(compare, water_outlet_degC='10', ambient_degC='35', required_cooling_kW='35'))
        section = page.split('data-relation-comparison', 1)[-1]
        check(status == 200 and 'Angegebener Betriebspunkt.' in section and 'Bedarf 35,0 kW (angegeben).' in section and section.count('<tr>') == 5 and 'value="10"' in section, 'Stated point relation comparison: ' + section[:3000])
        # Similar items: suggestions from the method's catalog by capacity at the standard rating point, of any manufacturer, with
        # the existing relations left out; nothing is stored and nothing claims compatibility.
        check('data-similar-items' in page, 'Similar items missing on the technical tab')
        status, compressor = request('/items/item/technical/id/' + str(fixture['compid']))
        check(status == 200 and 'data-similar-items' not in compressor, 'Similar items offered for an article the method cannot calculate')
        similar = dict(csrf=csrf, operation='similar_suggestions')
        check(request(path, dict(similar, csrf='bad'))[0] == 403, 'Similar items CSRF bypass')
        for role in ['guest', 'foreign', 'site']:
            check(request(path, similar, role=role)[0] == 403, 'Unauthorized similar items: ' + role)
        check(request(path, dict(similar, exclude='1'))[0] == 422, 'Similar items accepted foreign fields')
        stored = request('/state')[1]
        status, page = request(path, similar)
        section = page.split('data-similar-items', 1)[-1]
        rows = section.split('<tbody>', 1)[-1].split('</tbody>', 1)[0].split('<tr>')[1:]
        check(status == 200 and len(rows) == 11 and 'Dieser Artikel' in rows[0] and fixture['sku'] + ' ' in rows[0] and all('Vorschlag' in row for row in rows[1:])
              and '10 Vorschläge aus' in section and 'keine bestätigte Kompatibilität' in section and 'keine Freigabe des Herstellers' in section, 'Similar items: ' + section[:3000])
        check(not any(sku + ' ' in ''.join(rows[1:]) for sku in fixture['related_skus'] + [fixture['sku']]), 'Related or the same article suggested')
        deviations = [abs(float(re.findall(r'<td>(-?[0-9.]*[0-9],[0-9]) %</td>', row)[0].replace('.', '').replace(',', '.'))) for row in rows[1:]]
        check(deviations == sorted(deviations), 'Suggestions not ordered by the capacity deviation: ' + str(deviations))
        check('deckt den Bedarf' not in section and 'SIMILAR_' not in section and 'RELATION_COMPARE_' not in section and 'coefficients_C0_to_C9' not in section, 'Result, untranslated text or raw data in the suggestions')
        check(request('/state')[1] == stored, 'Similar items stored data')
        router = str(root / 'tests/security/fixtures/bergcold-attributes-http.php')
        subprocess.run(['php', router, 'limit'], env=env, check=True)
        try:
            status, overflow = request(path, values)
            check(status == 409 and 'Mehr als 100 aktive Artikel' in overflow and 'Revision oder Quelldatei fehlt' not in overflow, 'Discovery limit reported as archive failure')
            check('SELECT DISTINCT' not in overflow and str(work) not in overflow and 'coefficients_C0_to_C9' not in overflow, 'Discovery error leaked implementation data')
        finally:
            subprocess.run(['php', router, 'restore'], env=env, check=True)
        for width in [390, 1280]:
            script = r'''
            (async function() {
              const frame=document.getElementById('workflow'), result=document.getElementById('result');
              function check(ok,message) { if(!ok) throw Error(message); }
              const wait = test => new Promise((resolve,reject) => { let n=0; const timer=setInterval(() => { if(test()) { clearInterval(timer); resolve(); } else if(++n>400) { clearInterval(timer); reject(Error('AJAX timeout')); } },50); });
              try {
                await new Promise(resolve => { frame.onload=resolve; frame.src='/host'; });
                let d=frame.contentDocument;
                d.querySelector('[data-technical-open]').click();
                await wait(() => frame.contentDocument.querySelector('[data-bergcold-sizing] form'));
                d=frame.contentDocument; const form=d.querySelector('[data-bergcold-sizing] form');
                ['required_cooling_kW','water_outlet_degC','ambient_degC'].forEach((name,i) => form.querySelector('[name='+name+']').value=[35,10,35][i]);
                form.requestSubmit();
                await wait(() => frame.contentDocument.querySelectorAll('[data-bergcold-sizing] article').length === 45);
                d=frame.contentDocument;
                ['42,000','21,000','84,000','Ausgewählte Bedingungen','Maschinenaufbau / Auslegungsverfahren : bergcold','Keine freigegebene Maschinenleistung'].forEach(text => check(d.body.textContent.includes(text),'Missing '+text));
                check(d.documentElement.scrollWidth <= frame.contentWindow.innerWidth,'Horizontal overflow');
                check(!d.querySelector('[name=inquiry_token]') && !d.body.textContent.includes('coefficients_C0_to_C9'),'Inquiry required or raw coefficients');
                check(d.querySelector('[name=water_outlet_degC]').value === '10','Input lost after AJAX');
                const again=d.querySelector('[data-bergcold-sizing] form'); again.querySelector('[name=water_outlet_degC]').value=2; again.requestSubmit();
                await wait(() => { const s=frame.contentDocument.querySelector('[data-bergcold-sizing]'); return s && !s.querySelector('article') && s.textContent.includes('Frostgefahr'); });
                d=frame.contentDocument; const reasons=d.querySelector('[data-bergcold-sizing] li details');
                check(reasons && !reasons.open && d.documentElement.scrollWidth <= frame.contentWindow.innerWidth,'Rejected limits not compact or overflowing');
                const relation=d.querySelector('[data-relation-comparison] form'); check(relation,'Relation comparison form missing');
                relation.querySelector('[name=water_outlet_degC]').value=10; relation.querySelector('[name=ambient_degC]').value=35; relation.requestSubmit();
                await wait(() => { const s=frame.contentDocument.querySelector('[data-relation-comparison]'); return s && s.querySelectorAll('tbody tr').length === 4; });
                d=frame.contentDocument; const compared=d.querySelector('[data-relation-comparison]');
                ['Angegebener Betriebspunkt','Dieser Artikel','Nachfolger','nicht bestätigt'].forEach(text => check(compared.textContent.includes(text),'Relation comparison missing '+text));
                check(d.documentElement.scrollWidth <= frame.contentWindow.innerWidth && compared.querySelector('[name=ambient_degC]').value === '35','Relation comparison overflowing or input lost');
                d.querySelector('[data-similar-items] form').requestSubmit();
                await wait(() => { const s=frame.contentDocument.querySelector('[data-similar-items]'); return s && s.querySelectorAll('tbody tr').length === 11; });
                d=frame.contentDocument; const similar=d.querySelector('[data-similar-items]');
                ['Dieser Artikel','Vorschlag','keine bestätigte Kompatibilität'].forEach(text => check(similar.textContent.includes(text),'Similar items missing '+text));
                check(d.documentElement.scrollWidth <= frame.contentWindow.innerWidth,'Similar items overflowing');
                result.textContent='PASS: existing technical UI and item-technical.js, 45 alternatives, selected conditions, exact evidence, readable rejection limits, relation comparison, similar items, no Inquiry, responsive read-only calculation';
              } catch(e) { result.textContent='FAIL: '+e.message; }
            })();
            '''
            (work / 'attribute-browser.html').write_text('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0}iframe{width:100%;height:850px;border:0}pre{white-space:pre-wrap}</style><pre id="result">PENDING</pre><iframe id="workflow"></iframe><script>' + script + '</script>')
            result = subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--user-data-dir=' + str(work / ('chrome-attributes-' + str(width))), '--window-size=' + str(width) + ',950', '--virtual-time-budget=30000', '--dump-dom', address + '/browser'], capture_output=True, text=True, timeout=90)
            marker = html.unescape(result.stdout.split('<pre id="result">', 1)[-1].split('</pre>', 1)[0])
            print(str(width) + 'px: ' + marker)
            check(result.returncode == 0 and marker.startswith('PASS:'), 'Attribute sizing browser failed')
        check(request('/state')[1] == before, 'Sizing wrote articles, attributes, technical revisions, Inquiries or quotes')
        check(not re.search('PHP (Warning|Fatal)', (work / 'attributes-http.log').read_text()), 'PHP errors in sizing path')
        print('PASS: standalone sizing HTTP auth, tenant/site denial, CSRF, invalid inputs and unchanged application data')
    except Exception:
        print((work / 'attributes-http.log').read_text())
        raise
    finally:
        server.terminate()
        server.wait(timeout=10)
