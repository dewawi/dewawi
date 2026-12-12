"""Private BERGCOLD selection HTTP and Chromium checks on the disposable technical DB."""
from pathlib import Path
from html.parser import HTMLParser
import html
import http.cookiejar
import json
import os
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
    raise RuntimeError('Only disposable technical tests accepted')
fixture = json.loads((work / 'bergcold-selection.json').read_text())


def check(value, message):
    if not value:
        raise AssertionError(message)


class Inputs(HTMLParser):
    def __init__(self, page):
        super().__init__()
        self.values = {}
        self.feed(page)

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag in ['input', 'button'] and 'name' in attrs:
            self.values.setdefault(attrs['name'], attrs.get('value', ''))


with socket.socket() as s:
    s.bind(('127.0.0.1', 0))
    port = s.getsockname()[1]
address = 'http://127.0.0.1:' + str(port)
client = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))


def request(path, values=None):
    data = urllib.parse.urlencode(values).encode() if values is not None else None
    try:
        with client.open(urllib.request.Request(address + path, data=data), timeout=30) as response:
            return response.status, response.read().decode()
    except urllib.error.HTTPError as error:
        return error.code, error.read().decode()


env = dict(os.environ, DEWAWI_TECHNICAL_TEST_SOCKET=sys.argv[2], DEWAWI_SELECTION_INTERNAL_CLIENTS='100,101', DEWAWI_BERGCOLD_CATALOG_DIR=fixture['catalog_dir'])
with (work / 'bergcold-http.log').open('w') as log:
    server = subprocess.Popen(['php', '-S', '127.0.0.1:' + str(port), '-t', str(work), str(root / 'tests/security/fixtures/inquiry-technical-http.php')], env=env, stdout=log, stderr=log)
    try:
        for _ in range(100):
            try:
                status, state = request('/state')
                break
            except urllib.error.URLError:
                time.sleep(.05)
        check(status == 200, 'HTTP fixture failed')
        before = json.loads(state)
        path = '/contacts/inquiry/select/id/' + str(fixture['previewids'][0]) + '?bergcold=1'
        check(request(path + '&guest=1')[0] == 403, 'Guest private comparison access')
        status, page = request(path)
        check(status == 200 and page.count('name="choice"') == 4, 'All candidates unavailable over HTTP')
        fields = Inputs(page).values
        check(request(path, dict(fields, technical_csrf='invalid'))[0] == 403, 'Private CSRF bypass')
        check(request(path, dict(fields, choice='0' * 64))[0] == 409, 'Forged choice accepted')
        check(request(path, dict(fields, price='1'))[0] == 422, 'Client price trusted')
        check(request(path, fields)[0] == 200, 'Explicit private choice failed')
        saved_state = request('/state')[1]
        check(request(path, fields)[0] == 200 and request('/state')[1] == saved_state, 'Private replay changed snapshot')
        for width, inquiry_id in zip([390, 1280], fixture['previewids'][1:]):
            target = '/contacts/inquiry/select/id/' + str(inquiry_id) + '?bergcold=1'
            script = r'''
            (async function() {
              const frame = document.getElementById('workflow'), result = document.getElementById('result');
              function check(ok, message) { if(!ok) throw Error(message); }
              function next(action) { return new Promise((resolve,reject) => {
                const timer = setTimeout(() => reject(Error('Navigation timeout')), 12000);
                frame.onload = () => { clearTimeout(timer); resolve(); }; action();
              }); }
              try {
                await next(() => frame.src = TARGET);
                let d = frame.contentDocument;
                check(d.querySelectorAll('[name=choice]').length === 4, 'Candidate truncation');
                ['ARN-DEMO-8','SRS-DEMO-2','TGS-DEMO-4','unter Bedarf','über Bedarf','nicht verfügbar','4,200'].forEach(t => check(d.body.textContent.includes(t), 'Missing ' + t));
                check(d.documentElement.scrollWidth <= frame.contentWindow.innerWidth, 'Preview horizontal overflow');
                check(!d.body.textContent.includes('coefficients_C0_to_C9') && !frame.contentWindow.bergcoldInjected, 'Raw data or XSS');
                await next(() => d.querySelector('[name=choice]').click());
                d = frame.contentDocument;
                check(d.body.textContent.includes('unveränderlich gespeichert') && !d.querySelector('[name=choice]'), 'Selection not saved');
                check(d.documentElement.scrollWidth <= frame.contentWindow.innerWidth, 'Saved snapshot horizontal overflow');
                await next(() => frame.contentWindow.location.reload());
                check(frame.contentDocument.body.textContent.includes('Historische Werte'), 'Snapshot reopen failed');
                result.textContent = 'PASS: four attribute-backed full-load candidates, above/below demand, missing prices, explicit selection, immutable snapshot reopen, responsive rendering and no machine release';
              } catch(e) { result.textContent = 'FAIL: ' + e.message; }
            })();
            '''.replace('TARGET', json.dumps(target))
            (work / 'browser-bergcold.html').write_text('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0}iframe{width:100%;height:800px;border:0}pre{white-space:pre-wrap}</style><pre id="result">PENDING</pre><iframe id="workflow"></iframe><script>' + script + '</script>')
            result = subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--user-data-dir=' + str(work / ('chromium-bergcold-' + str(width))), '--window-size=' + str(width) + ',900', '--virtual-time-budget=20000', '--dump-dom', address + '/browser-bergcold'], capture_output=True, text=True, timeout=90)
            marker = html.unescape(result.stdout.split('<pre id="result">', 1)[-1].split('</pre>', 1)[0])
            print(str(width) + 'px: ' + marker)
            check(result.returncode == 0 and marker.startswith('PASS:'), 'BERGCOLD browser workflow failed')
        # Internal sizing without inquiry: form, validation, creation and the same comparison page.
        check(request('/contacts/inquiry/add?guest=1')[0] == 403, 'Guest internal sizing access')
        status, page = request('/contacts/inquiry/add')
        check(status == 200 and 'name="water_outlet"' in page and 'name="contact_search"' in page and '<option value="water" selected>' in page, 'Internal sizing form unavailable')
        rows = len(json.loads(request('/state')[1])['shopinquirydata'])
        check(request('/contacts/inquiry/add', {'medium': 'water', 'water_outlet': '10', 'ambient': '35', 'required_cooling': '0'})[0] == 422, 'Invalid internal sizing accepted')
        check(request('/contacts/inquiry/add', {'medium': 'water', 'water_outlet': '10', 'ambient': '35', 'required_cooling': '35', 'contactid': '999999'})[0] == 422, 'Unknown customer accepted')
        check(len(json.loads(request('/state')[1])['shopinquirydata']) == rows, 'Rejected internal sizing stored data')
        # A glycol sizing is stored for manual work and never shows water capacities as a selection.
        status, page = request('/contacts/inquiry/add', {'medium': 'glycol', 'water_outlet': '10', 'ambient': '35', 'required_cooling': '35', 'reference': 'Fluid project'})
        check(status == 200 and 'data-fluid-review' in page and 'name="choice"' not in page, 'Glycol sizing offered water capacities')
        for width in [390, 1280]:
            script = r'''
            (async function() {
              const frame = document.getElementById('workflow'), result = document.getElementById('result');
              function check(ok, message) { if(!ok) throw Error(message); }
              function next(action) { return new Promise((resolve,reject) => {
                const timer = setTimeout(() => reject(Error('Navigation timeout')), 15000);
                frame.onload = () => { clearTimeout(timer); resolve(); }; action();
              }); }
              try {
                await next(() => frame.src = '/contacts/inquiry/add');
                let d = frame.contentDocument;
                check(d.documentElement.scrollWidth <= frame.contentWindow.innerWidth, 'Sizing form horizontal overflow');
                ['Mediumaustrittstemperatur','Max. Außenlufttemperatur','Kältebedarf','Projekt / Referenz'].forEach(t => check(d.body.textContent.includes(t), 'Missing label ' + t));
                const tops = ['water_outlet','ambient','required_cooling'].map(n => d.getElementById('sizing-' + n).getBoundingClientRect().top);
                check(frame.contentWindow.innerWidth < 768 ? tops[0] < tops[1] && tops[1] < tops[2] : new Set(tops).size === 1, 'Sizing fields not laid out per viewport');
                check(d.querySelector('label[for=sizing-water_outlet]').getBoundingClientRect().bottom <= tops[0], 'Sizing label overlaps its input');
                d.querySelector('[name=water_outlet]').value = '10'; d.querySelector('[name=ambient]').value = '35'; d.querySelector('[name=required_cooling]').value = '35';
                d.querySelector('[name=reference]').value = 'Browser project';
                await next(() => d.querySelector('button[type=submit]').click());
                d = frame.contentDocument;
                check(frame.contentWindow.location.search === '?bergcold=1' && d.querySelectorAll('[name=choice]').length === 4, 'Internal sizing did not open the comparison');
                check(d.documentElement.scrollWidth <= frame.contentWindow.innerWidth, 'Internal comparison horizontal overflow');
                await next(() => d.querySelector('[name=choice]').click());
                check(frame.contentDocument.body.textContent.includes('unveränderlich gespeichert'), 'Internal sizing selection not saved');
                const id = frame.contentWindow.location.pathname.match(/\/id\/([0-9]+)$/)[1];
                await next(() => frame.src = '/contacts/inquiry/view/id/' + id);
                const text = frame.contentDocument.body.textContent;
                check(text.includes('Interne Auslegung') && !text.includes('Kontaktanfrage') && !text.includes('Webseite') && !text.includes('"internal"'), 'Internal sizing not labelled as internal');
                result.textContent = 'PASS: internal sizing form, validation, comparison with four candidates and saved selection';
              } catch(e) { result.textContent = 'FAIL: ' + e.message; }
            })();
            '''
            (work / 'browser-sizing.html').write_text('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0}iframe{width:100%;height:800px;border:0}pre{white-space:pre-wrap}</style><pre id="result">PENDING</pre><iframe id="workflow"></iframe><script>' + script + '</script>')
            result = subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--user-data-dir=' + str(work / ('chromium-sizing-' + str(width))), '--window-size=' + str(width) + ',900', '--virtual-time-budget=20000', '--dump-dom', address + '/browser-sizing'], capture_output=True, text=True, timeout=90)
            marker = html.unescape(result.stdout.split('<pre id="result">', 1)[-1].split('</pre>', 1)[0])
            print(str(width) + 'px: ' + marker)
            check(result.returncode == 0 and marker.startswith('PASS:'), 'Internal sizing browser workflow failed')
        sized = [row for row in json.loads(request('/state')[1])['shopinquirydata'] if str(row['formid']) == '0' and '"internal"' in row['data']]
        check(len(sized) == 3 and sum('"bergcold"' in row['data'] and 'Browser project' in row['data'] for row in sized) == 2 and sum('Fluid project' in row['data'] and '"bergcold"' not in row['data'] for row in sized) == 1, 'Internal sizing records incomplete')
        after = json.loads(request('/state')[1])
        for table in before:
            if table != 'shopinquirydata':
                check(before[table] == after[table], 'Private selection modified ' + table)
        check('PHP Warning' not in (work / 'bergcold-http.log').read_text() and 'PHP Fatal' not in (work / 'bergcold-http.log').read_text(), 'PHP errors in BERGCOLD HTTP path')
        print('PASS: private BERGCOLD HTTP authentication, CSRF, tamper rejection, snapshot replay and unchanged technical/sales data')
    except Exception:
        print((work / 'bergcold-http.log').read_text())
        raise
    finally:
        server.terminate()
        server.wait(timeout=10)
