"""Public hydraulic design values through the real Inquiry controller and shops.js (synthetic data and profile).

Run by tests/items/technical-data.py after tests/items/selection-hydraulics-db.php wrote selection-hydraulics-public.json.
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
fixture = json.loads((work / 'selection-hydraulics-public.json').read_text())
router = root / 'tests/security/fixtures/bergcold-public-http.php'
env = dict(os.environ, DEWAWI_BERGCOLD_PUBLIC_TEST_FIXTURE='selection-hydraulics-public.json', DEWAWI_TECHNICAL_TEST_SOCKET=sys.argv[2])
shots = Path(os.environ['DEWAWI_HYDRAULIC_SHOTS']) if os.environ.get('DEWAWI_HYDRAULIC_SHOTS') else None
demand, sku = fixture['demand'], fixture['sku']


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
    values = dict(water='7', ambient='35', load=demand)
    values.update(conditions)
    return tokens, post(dict(tokens, step='requirements', **values))['formHtml']


def article(page, wanted=sku):
    """Text of the result card of one machine."""
    for part in html.unescape(page).split('<article')[1:]:
        if 'data-sku="' + wanted + '"' in part:
            return part
    raise AssertionError('Result of ' + wanted + ' missing')


ids = ','.join(str(int(i)) for i in fixture['machines'])
original = sql('SELECT id, deleted FROM item WHERE id IN (' + ids + ')', True)
sql('UPDATE item SET deleted = 0 WHERE id IN (' + ids + ')')

with (work / 'hydraulics-http.log').open('w') as log:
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

        # Standard design: the design flow in the main values, temperatures, spread and flows in the details; no internal data.
        _, page = results()
        card = article(page)
        check(len(Page(page).choices) == 3 and 'Auslegungsvolumenstrom' in card.split('<details')[0] and '(5 K)' in card, 'Design flow missing in the main values')
        for expected in ['Vorlauf / Rücklauf', '7,0 / 12,0 °C', '5 K (Standard)', 'Volumenstrom bei Ihrem Kältebedarf', 'Auslegungsbereich Volumenstrom', 'aria-controls="bergcold-info-']:
            check(expected in card, 'Hydraulic details miss ' + expected)
        for hidden in ['fixture:hydraulic', 'Massenstrom', 'mass_flow', 'profile_default', 'supply_temperature', 'hydraulic_design']:
            check(hidden not in html.unescape(page), 'Result shows ' + hidden)
        # Advanced conditions only count when the checkbox is set; agreeing details calculate, contradictions are named once.
        _, hidden_spread = results(spreizung='7')
        check('5 K (Standard)' in article(hidden_spread), 'Inactive spread field used')
        _, spread = results(erweitert='1', spreizung='7')
        check('7 K' in article(spread) and '(Standard)' not in article(spread) and '7,0 / 14,0 °C' in article(spread), 'Customer spread not shown')
        _, contradictory = results(erweitert='1', spreizung='5', ruecklauf='15')
        text = html.unescape(contradictory)
        check(text.count('passen nicht zusammen') == 1 and len(Page(contradictory).choices) == 3 and 'Auslegungsvolumenstrom' not in text, 'Contradiction not explained once')
        _, outside = results(erweitert='1', volumenstrom='500')
        check('hydraulische Anpassung' in article(outside) and 'Ihr Volumenstrom' in article(outside), 'Flow far above the design range not explained')
        # Pump options as design targets; a stated external pressure suggests the smallest sufficient class (nothing selected).
        for expected in ['Pumpenausführungen (verfügbarer Differenzdruck)', 'P2, D2: ca. 1,5 bar', 'P3, D3, IP3: ca. 2,5 bar', 'P5, D5: ca. 4,5 bar']:
            check(expected in card, 'Pump classes miss ' + expected)
        check('Passende Pumpendruckstufe' not in card, 'Pump class suggested without a stated pressure')
        _, pressure = results(erweitert='1', differenzdruck='2')
        check('Passende Pumpendruckstufe' in article(pressure).split('<details')[0] and 'P3, D3, IP3: ca. 2,5 bar' in article(pressure).split('<details')[0] and 'Ihr externer Differenzdruck' in article(pressure), 'Pressure class suggestion missing')
        _, high = results(erweitert='1', differenzdruck='6')
        check('Höher als bei den Standardpumpen' in article(high) and len(Page(high).choices) == 3, 'Pressure above the standard pumps not explained')
        _, wide = results(erweitert='1', spreizung='12')
        check('außerhalb des Auslegungsbereichs dieser Maschine (3 – 8 K)' in article(wide) and len(Page(wide).choices) == 3, 'Spread outside the design range not explained')

        # Submission documents the hydraulic values; browser values cannot replace them.
        tokens, page = results(erweitert='1', spreizung='7', differenzdruck='2')
        choice = Page(page).choices[sku]
        reset_rate()
        saved = post(dict(tokens, step='contact', bergcold_choice=choice, sku='', email='public-http-hydraulic@example.test', privacy='1', volume_flow_m3_h='99', hydraulics='forged'))
        check('gespeichert' in saved['formHtml'], 'Hydraulic inquiry not stored')
        inquiry = state()['inquiries'][-1]
        proof = inquiry['_selection']['bergcold_public']['evidence']['hydraulics']
        check(proof['status'] == 'calculated' and proof['temperature_spread_K']['value'] == 7 and proof['profile']['revision'] == 3 and proof['fluid']['dataset_key'] == 'fluid_water' and inquiry['spreizung'] == '7' and proof['pumps']['suggested_class'] == 'P3', 'Stored hydraulic evidence: ' + json.dumps(proof.get('profile')))
        mail = html.unescape(json.loads((work / 'inquiry-notifications.jsonl').read_text().splitlines()[-1])['html'])
        for expected in ['Vorlauf / Rücklauf', 'Temperaturspreizung', 'Auslegungsvolumenstrom', 'Passende Pumpendruckstufe', 'P3, D3, IP3 (verfügbar ca. 2,5 bar, Auslegungsziel)']:
            check(expected in mail, 'Notification misses ' + expected)
        for hidden in ['fixture:hydraulic', 'fluid_water', 'Hydraulische Grundlage', 'Druckverlust']:
            check(hidden not in mail, 'Notification shows ' + hidden)
        print('PASS: public hydraulic HTTP results, standard and customer spread, inactive fields, contradictions, limits, pump classes and pressure suggestion, stored evidence and notification')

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
                check(!shown('spreizung') && !shown('ruecklauf') && !shown('volumenstrom') && !shown('differenzdruck'), 'Advanced fields shown by default');
                const advanced = d().querySelector('input[type=checkbox][name=erweitert]');
                advanced.click();
                await wait(() => shown('spreizung') && shown('ruecklauf') && shown('volumenstrom'));
                ['water', 'ambient', 'load', 'spreizung', 'differenzdruck'].forEach((name, i) => set(name, ['7', '35', DEMAND, '7', '2'][i]));
                phase = 'requirements'; form().requestSubmit();
                await wait(() => d().querySelectorAll('.select-catalog-suggestion').length === 3);
                const card = [...d().querySelectorAll('.inquiry-bergcold-item')].find(item => item.querySelector('[data-sku="' + SKU + '"]'));
                check(card.querySelector('.inquiry-bergcold-values').parentNode === card && card.textContent.includes(TEXT.flow) && card.querySelector('.inquiry-bergcold-details').previousElementSibling.textContent.includes(TEXT.pump), 'Design flow or pump suggestion not in the main values');
                // Inline explanation: a real button toggles the text below the value, without a pop-up.
                const info = card.querySelector('.inquiry-bergcold-info');
                const target = d().getElementById(info.getAttribute('aria-controls'));
                check(info.tagName === 'BUTTON' && info.getAttribute('aria-expanded') === 'false' && target.hidden && info.getAttribute('aria-label').length > 3, 'Info button state');
                info.focus(); info.click();
                check(info.getAttribute('aria-expanded') === 'true' && !target.hidden && target.offsetParent !== null && d().activeElement === info, 'Explanation not shown');
                info.click(); check(target.hidden, 'Explanation not hidden again');
                const details = card.querySelector('.inquiry-bergcold-details');
                details.querySelector('summary').click();
                check(details.open && details.textContent.includes(TEXT.spread) && details.textContent.includes('7 K') && details.textContent.includes(TEXT.range) && fits(), 'Details or horizontal overflow');
                const spreadInfo = details.querySelector('.inquiry-bergcold-info[aria-controls$="-temperature_spread"]');
                spreadInfo.click(); check(d().getElementById(spreadInfo.getAttribute('aria-controls')).textContent.includes(TEXT.explanation) && fits(), 'Spread explanation');
                const pumpInfo = details.querySelector('.inquiry-bergcold-info[aria-controls$="-differential_pressure"]');
                pumpInfo.click(); check(d().getElementById(pumpInfo.getAttribute('aria-controls')).textContent.includes(TEXT.pressure) && fits(), 'Differential pressure explanation');
                check(!/fixture|mass_flow|profile/.test(d().querySelector('.inquiry-bergcold').textContent), 'Internal data shown');
                if(SHOT) { result.textContent = 'PASS: shot'; return; }
                // Back to the conditions: the advanced details are kept.
                phase = 'back'; d().querySelector('[data-inquiry-back]').click();
                await wait(() => step('requirements') && shown('spreizung'));
                check(d().querySelector('input[type=checkbox][name=erweitert]').checked && field('spreizung').value === '7', 'Advanced details lost on back navigation');
                phase = 'again'; form().requestSubmit();
                await wait(() => d().querySelectorAll('.select-catalog-suggestion').length === 3);
                d().querySelector('.select-catalog-suggestion[data-sku="' + SKU + '"]').click();
                field('email').value = EMAIL;
                d().querySelector('input[type=checkbox][name=privacy]').checked = true;
                phase = 'submit'; form().requestSubmit();
                await wait(() => !form() && d().body.textContent.includes(TEXT.saved));
                check(fits(), 'Success horizontal overflow');
                result.textContent = 'PASS: advanced conditions, design flow, inline explanations, details, back navigation and submission';
              } catch(e) { result.textContent = 'FAIL: ' + e.message; }
            })();
            '''
            text = {'de': {'flow': 'Auslegungsvolumenstrom', 'spread': 'Temperaturspreizung', 'range': 'Auslegungsbereich Volumenstrom', 'explanation': 'Temperaturdifferenz zwischen Rücklauf und Vorlauf', 'pump': 'Passende Pumpendruckstufe', 'pressure': 'Anlagenwiderstands', 'saved': 'gespeichert'},
                    'en': {'flow': 'Design flow rate', 'spread': 'Temperature difference', 'range': 'Design flow range', 'explanation': 'Temperature difference between return and supply', 'pump': 'Suitable pump pressure class', 'pressure': 'hydraulic resistance', 'saved': ''}}[lang]
            for shot in ([False, True] if shots else [False]):
                reset_rate()
                body = script.replace('TARGET', json.dumps('/?ip=' + ip + '&lang=' + lang)).replace('DEMAND', json.dumps(demand)).replace('SKU', json.dumps(sku)).replace('TEXT', json.dumps(text)).replace('SHOT', json.dumps(shot)).replace('EMAIL', json.dumps('public-http-hydraulic-' + ip + '-' + lang + '@example.test'))
                height = 2600 if shot else 900
                (work / 'public-browser.html').write_text('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0}iframe{width:100%;height:' + str(height - 40) + 'px;border:0}pre{white-space:pre-wrap;margin:0;height:40px;overflow:hidden}</style><pre id="result">PENDING</pre><iframe id="workflow"></iframe><script>' + body + '</script>')
                args = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--user-data-dir=' + str(work / ('chrome-hydraulic-' + ip + lang + str(shot))), '--window-size=' + str(width) + ',' + str(height), '--virtual-time-budget=40000']
                if shot:
                    args += ['--hide-scrollbars', '--force-device-scale-factor=1', '--screenshot=' + str(shots / ('hydraulics-' + lang + '-' + str(width) + '.png'))]
                else:
                    args += ['--dump-dom']
                result = subprocess.run(args + [address + '/browser'], capture_output=True, text=True, timeout=120)
                if shot:
                    continue
                marker = html.unescape(result.stdout.split('<pre id="result">', 1)[-1].split('</pre>', 1)[0])
                print(str(width) + 'px ' + lang + ': ' + marker)
                check(result.returncode == 0 and marker.startswith('PASS:'), 'Public hydraulic browser workflow failed')
        check(state()['hashes']['technicaldataset'] == before['hashes']['technicaldataset'] and state()['hashes']['quote'] == before['hashes']['quote'], 'Public hydraulic flow changed technical data or quotes')
        log.flush()
        check('PHP Warning' not in (work / 'hydraulics-http.log').read_text() and 'PHP Fatal' not in (work / 'hydraulics-http.log').read_text(), 'PHP errors in public hydraulic path')
    except Exception:
        print((work / 'hydraulics-http.log').read_text()[-4000:])
        raise
    finally:
        server.terminate()
        server.wait(timeout=10)
        for row in original:
            sql('UPDATE item SET deleted = ' + row[1] + ' WHERE id = ' + row[0])
