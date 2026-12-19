"""Public water-glycol selection through the real Inquiry controller and shops.js (synthetic data and profile).

Run by tests/items/technical-data.py after tests/items/selection-fluid-db.php wrote selection-fluid-public.json.
"""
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
fixture = json.loads((work / 'selection-fluid-public.json').read_text())
router = root / 'tests/security/fixtures/bergcold-public-http.php'
env = dict(os.environ, DEWAWI_BERGCOLD_PUBLIC_TEST_FIXTURE='selection-fluid-public.json', DEWAWI_TECHNICAL_TEST_SOCKET=sys.argv[2])
shots = Path(os.environ['DEWAWI_GLYCOL_SHOTS']) if os.environ.get('DEWAWI_GLYCOL_SHOTS') else None
demand = fixture['demand']


def check(value, message):
    if not value:
        raise AssertionError(message)


def sql(query, fetch=False):
    result = subprocess.run(['mariadb', '--socket=' + sys.argv[2], '-uroot', '-N', '-B', 'technical_fresh', '-e', query], check=True, capture_output=True, text=True)
    return [line.split('\t') for line in result.stdout.splitlines()] if fetch else None


def reset_rate():
    for path in (work / 'article-files/cache/submission-rate').glob('*.json'):
        path.unlink()


class Page(HTMLParser):
    def __init__(self, page):
        super().__init__()
        self.values, self.choices = {}, {}
        self.feed(page)

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag in ['input', 'button'] and 'name' in attrs:
            self.values.setdefault(attrs['name'], attrs.get('value', ''))
        if tag == 'button' and 'select-catalog-suggestion' in attrs.get('class', ''):
            self.choices[attrs['data-sku']] = attrs['data-itemid']


with socket.socket() as s:
    s.bind(('127.0.0.1', 0))
    port = s.getsockname()[1]
address = 'http://127.0.0.1:' + str(port)
client = None


def new_client():
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))


def request(path, values=None):
    data = urllib.parse.urlencode(values).encode() if values is not None else None
    try:
        with client.open(urllib.request.Request(address + path, data=data, headers={'X-Requested-With': 'XMLHttpRequest'} if data else {}), timeout=60) as response:
            return response.status, response.read().decode()
    except urllib.error.HTTPError as error:
        return error.code, error.read().decode()


def post(values, expected=200):
    status, body = request('/', values)
    check(status == expected, 'Unexpected status ' + str(status) + ' for ' + values.get('step', '') + ': ' + body[:400])
    return json.loads(body)


def state():
    return json.loads(subprocess.check_output(['php', str(router)], env=env, cwd=root))


def results(**conditions):
    global client
    client = new_client()
    reset_rate()
    status, page = request('/')
    check(status == 200, 'Form unavailable')
    tokens = {key: Page(page).values[key] for key in ['csrf_token', 'inquiry_token']}
    values = dict(water='7', ambient='35', load=demand, medium='glykol', glykol_typ='eg', glykol_anteil='30')
    values.update(conditions)
    return tokens, post(dict(tokens, step='requirements', **values))['formHtml']


ids = ','.join(str(int(i)) for i in fixture['machines'])
original = sql('SELECT id, deleted FROM item WHERE id IN (' + ids + ')', True)
sql('UPDATE item SET deleted = 0 WHERE id IN (' + ids + ')')

with (work / 'glycol-http.log').open('w') as log:
    server = subprocess.Popen(['php', '-S', '127.0.0.1:' + str(port), '-t', str(work), str(router)], env=env, stdout=log, stderr=log)
    try:
        client = new_client()
        for _ in range(100):
            try:
                request('/')
                break
            except urllib.error.URLError:
                time.sleep(.05)
        before = state()

        # Regular recommendations with the design value, one general note and the medium in the details only.
        tokens, page = results()
        text = html.unescape(page)
        check(len(Page(page).choices) == 3, 'Glycol recommendations missing')
        for expected in ['Kälteleistung (Auslegungswert)', 'Die Auslegungswerte basieren auf Ihren angegebenen Betriebsbedingungen. Die endgültige Gerätekonfiguration wird im Angebot bestätigt.', 'Leistungsreserve', 'Wasser-Ethylenglykol, 30 Massen-%', 'Kälteleistung mit Wasser', 'Ohne Modellauswahl anfragen']:
            check(expected in text, 'Glycol result misses ' + expected)
        check(text.count('Die Auslegungswerte basieren') == 1, 'General note repeated')
        for hidden in ['fixture:glycol', 'Planungsprofil', 'Referenzdatensatz', 'Freigabe', 'Entwicklungsstand', 'Verdichter-COP', 'Leistungsaufnahme Verdichter', 'Gesamtmaschine', 'preliminary_fluid_correction', '0.968', '0,968']:
            check(hidden not in text, 'Glycol result shows ' + hidden)
        # Concrete limits stay understandable; a mixture without any calculable machine still allows the inquiry.
        _, freezing = results(glykol_anteil='10', water='-1')
        check('zu nahe am Gefrierpunkt' in html.unescape(freezing) and not Page(freezing).choices and 'Ohne Modellauswahl anfragen' in html.unescape(freezing), 'Freezing limit not explained')
        _, outside = results(glykol_anteil='60')
        check('Für diesen Glykolanteil' in html.unescape(outside) and not Page(outside).choices, 'Concentration limit not explained')
        _, propylene = results(glykol_typ='pg')
        check('Für dieses Wasser-Glykol-Gemisch' in html.unescape(propylene) and not Page(propylene).choices, 'Mixture without profile not explained')
        _, other = results(medium='sole', glykol_typ='', glykol_anteil='')
        check('Für dieses Medium legen wir das Gerät individuell aus' in html.unescape(other) and not Page(other).choices, 'Other medium not sent to the individual sizing')
        _, water = results(medium='wasser', glykol_typ='', glykol_anteil='')
        check('Verdichter-COP' in html.unescape(water) and 'Kälteleistung mit Wasser' not in html.unescape(water) and len(Page(water).choices) == 3, 'Water result changed')

        # Submission documents the profile revision used; browser values cannot replace the medium.
        tokens, page = results()
        sku, choice = next(iter(Page(page).choices.items()))
        reset_rate()
        saved = post(dict(tokens, step='contact', bergcold_choice=choice, sku='', email='public-http-glycol@example.test', privacy='1', cooling_factor='2'))
        check('gespeichert' in saved['formHtml'], 'Glycol inquiry not stored')
        inquiry = state()['inquiries'][-1]
        proof = inquiry['_selection']['bergcold_public']['evidence']
        check(proof['machine']['sku'] == sku and proof['fluid_correction']['profile']['revision'] == 2 and proof['fluid_correction']['factors']['cooling_capacity'] == 0.968 and inquiry['glykol_anteil'] == '30', 'Stored glycol evidence: ' + json.dumps(proof.get('fluid_correction', {}).get('profile')))
        mail = html.unescape(json.loads((work / 'inquiry-notifications.jsonl').read_text().splitlines()[-1])['html'])
        for expected in ['Kälteleistung (Auslegungswert)', 'Glykolanteil (Massen-%)', 'Die Auslegungswerte basieren']:
            check(expected in mail, 'Notification misses ' + expected)
        for hidden in ['Verdichter-COP', 'fixture:glycol', 'Planungsprofil']:
            check(hidden not in mail, 'Notification shows ' + hidden)
        print('PASS: public water-glycol HTTP results, general note, limits, other media, unchanged water, stored profile revision and notification')

        for width, ip, lang in [(390, 'mobile', 'de'), (1280, 'desktop', 'de'), (390, 'mobile', 'en'), (1280, 'desktop', 'en')]:
            script = r'''
            (async function() {
              const frame = document.getElementById('workflow'), result = document.getElementById('result');
              function check(ok, message) { if(!ok) throw Error(message); }
              let phase = 'load', alertText = '';
              function wait(test) { return new Promise((resolve, reject) => {
                let n = 0; const timer = setInterval(() => { let ok = false; try { ok = test(); } catch(e) {} if(ok) { clearInterval(timer); resolve(); } else if(++n > 300) { clearInterval(timer); reject(Error('Timeout at ' + phase + ': ' + alertText + ' / ' + frame.contentDocument.body.textContent.replace(/\s+/g, ' ').slice(-600))); } }, 50);
              }); }
              const d = () => frame.contentDocument;
              const form = () => d().querySelector('#inquiry-form');
              const step = name => form() && form().getAttribute('data-current-step') === name;
              const field = name => d().querySelector('[name=' + name + ']');
              const shown = name => !!field(name).closest('[data-depends-on]') && field(name).closest('[data-depends-on]').offsetParent !== null;
              const set = (name, value) => { field(name).value = value; frame.contentWindow.jQuery(field(name)).trigger('change'); };
              const fits = () => d().documentElement.scrollWidth <= frame.contentWindow.innerWidth;
              try {
                await new Promise(resolve => { frame.onload = resolve; frame.src = TARGET; });
                frame.contentWindow.alert = text => { alertText = text; }; const showNotice = frame.contentWindow.showInquiryNotice; frame.contentWindow.showInquiryNotice = (text, failed) => { if (failed) alertText = text; return showNotice(text, failed); };
                await wait(() => frame.contentWindow.jQuery && step('requirements'));
                set('medium', 'wasser');
                check(!shown('glykol_typ') && !shown('glykol_anteil'), 'Glycol fields shown for water');
                set('medium', 'glykol');
                check(shown('glykol_typ') && shown('glykol_anteil'), 'Glycol fields hidden for water-glycol');
                ['water', 'ambient', 'load'].forEach((name, i) => set(name, ['7', '35', DEMAND][i]));
                set('glykol_typ', 'eg'); set('glykol_anteil', '30');
                phase = 'requirements'; form().requestSubmit();
                await wait(() => d().querySelectorAll('.select-catalog-suggestion').length === 3);
                const page = d().querySelector('.inquiry-bergcold').textContent.replace(/\s+/g, ' ');
                check(page.includes(TEXT.cooling) && page.includes(TEXT.note) && page.split(TEXT.note).length === 2, 'Design value or general note');
                check(!page.includes('COP') && !/planning|Planung/i.test(page), 'Internal state shown');
                const details = d().querySelector('.inquiry-bergcold-details');
                details.querySelector('summary').click();
                check(details.open && details.textContent.includes(TEXT.medium) && fits(), 'Details or horizontal overflow');
                if(SHOT) { result.textContent = 'PASS: shot'; return; }
                // Back to the conditions: the glycol details are kept and calculate the same recommendations.
                const first = d().querySelector('.select-catalog-suggestion').getAttribute('data-itemid');
                phase = 'back'; d().querySelector('[data-inquiry-back]').click();
                await wait(() => step('requirements') && shown('glykol_anteil'));
                check(field('medium').value === 'glykol' && field('glykol_typ').value === 'eg' && field('glykol_anteil').value === '30', 'Glycol details lost on back navigation');
                await new Promise(resolve => setTimeout(resolve, 400));
                await fetch('/test/expire', {credentials: 'same-origin'});
                phase = 'expired'; form().requestSubmit();
                await wait(() => d().querySelectorAll('.select-catalog-suggestion').length === 3);
                check(d().querySelector('.select-catalog-suggestion').getAttribute('data-itemid') === first, 'Recovered session calculated other results');
                d().querySelector('.select-catalog-suggestion').click();
                field('email').value = EMAIL;
                d().querySelector('input[type=checkbox][name=privacy]').checked = true;
                phase = 'submit'; form().requestSubmit();
                await wait(() => !form() && d().body.textContent.includes(TEXT.saved));
                check(fits(), 'Success horizontal overflow');
                result.textContent = 'PASS: conditional glycol fields, design value, single note, details, back navigation, expired session recovery and submission';
              } catch(e) { result.textContent = 'FAIL: ' + e.message; }
            })();
            '''
            text = {'de': {'cooling': 'Kälteleistung (Auslegungswert)', 'note': 'Die Auslegungswerte basieren auf Ihren angegebenen Betriebsbedingungen.', 'medium': 'Wasser-Ethylenglykol, 30 Massen-%', 'saved': 'gespeichert'},
                    'en': {'cooling': 'Cooling capacity (design value)', 'note': 'The design values are based on the operating conditions you entered.', 'medium': 'Water-ethylene glycol, 30 % by mass', 'saved': ''}}[lang]
            for shot in ([False, True] if shots else [False]):
                reset_rate()
                body = script.replace('TARGET', json.dumps('/?ip=' + ip + '&lang=' + lang)).replace('DEMAND', json.dumps(demand)).replace('TEXT', json.dumps(text)).replace('SHOT', json.dumps(shot)).replace('EMAIL', json.dumps('public-http-glycol-' + ip + '-' + lang + '@example.test'))
                height = 2600 if shot else 900
                (work / 'public-browser.html').write_text('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0}iframe{width:100%;height:' + str(height - 40) + 'px;border:0}pre{white-space:pre-wrap;margin:0;height:40px;overflow:hidden}</style><pre id="result">PENDING</pre><iframe id="workflow"></iframe><script>' + body + '</script>')
                args = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--user-data-dir=' + str(work / ('chrome-glycol-' + ip + lang + str(shot))), '--window-size=' + str(width) + ',' + str(height), '--virtual-time-budget=40000']
                if shot:
                    args += ['--hide-scrollbars', '--force-device-scale-factor=1', '--screenshot=' + str(shots / ('glycol-' + lang + '-' + str(width) + '.png'))]
                else:
                    args += ['--dump-dom']
                result = subprocess.run(args + [address + '/browser'], capture_output=True, text=True, timeout=120)
                if shot:
                    continue
                marker = html.unescape(result.stdout.split('<pre id="result">', 1)[-1].split('</pre>', 1)[0])
                print(str(width) + 'px ' + lang + ': ' + marker)
                check(result.returncode == 0 and marker.startswith('PASS:'), 'Public glycol browser workflow failed')
        check(state()['hashes']['technicaldataset'] == before['hashes']['technicaldataset'] and state()['hashes']['quote'] == before['hashes']['quote'], 'Public glycol flow changed technical data or quotes')
        log.flush()
        check('PHP Warning' not in (work / 'glycol-http.log').read_text() and 'PHP Fatal' not in (work / 'glycol-http.log').read_text(), 'PHP errors in public glycol path')
    except Exception:
        print((work / 'glycol-http.log').read_text()[-4000:])
        raise
    finally:
        server.terminate()
        server.wait(timeout=10)
        for row in original:
            sql('UPDATE item SET deleted = ' + row[1] + ' WHERE id = ' + row[0])
