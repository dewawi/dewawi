"""Real public Inquiry controller and shops.js against disposable synthetic data."""
from pathlib import Path
from html.parser import HTMLParser
import fcntl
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
fixture_name = 'bergcold-envelope-public.json' if 'envelopes' in sys.argv[3:] else ('bergcold-attribute-public.json' if 'attributes' in sys.argv[3:] else 'bergcold-public.json')
fixture = json.loads((work / fixture_name).read_text())
router = root / 'tests/security/fixtures/bergcold-public-http.php'
env = dict(os.environ, DEWAWI_BERGCOLD_PUBLIC_TEST_FIXTURE=fixture_name, DEWAWI_TECHNICAL_TEST_SOCKET=sys.argv[2], DEWAWI_BERGCOLD_PUBLICATION_DIR=fixture['publication_dir'], DEWAWI_BERGCOLD_CATALOG_DIR=fixture['catalog_dir'])


def check(value, message):
    if not value:
        raise AssertionError(message)


class Inputs(HTMLParser):
    def __init__(self, page):
        super().__init__()
        self.values = {}
        self.choices = []
        self.feed(page)

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag in ['input', 'button'] and 'name' in attrs:
            self.values.setdefault(attrs['name'], attrs.get('value', ''))
        if tag == 'button' and 'select-catalog-suggestion' in attrs.get('class', ''):
            self.choices.append(attrs)


manifest_path = Path(fixture['paths'][str(fixture['siteA'])])
original = manifest_path.read_text()


def publication(status):
    value = json.loads(original)
    value['status'] = status
    with manifest_path.open('r+') as f:
        fcntl.flock(f, fcntl.LOCK_EX)
        f.seek(0)
        f.write(original if status == 'published' else json.dumps(value))
        f.truncate()
        f.flush()


def state():
    return json.loads(subprocess.check_output(['php', str(router)], env=env, cwd=root))


def notification():
    return json.loads((work / 'inquiry-notifications.jsonl').read_text().splitlines()[-1])


with socket.socket() as s:
    s.bind(('127.0.0.1', 0))
    port = s.getsockname()[1]
address = 'http://127.0.0.1:' + str(port)


def new_client():
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))


client = new_client()


def request(path, values=None):
    data = urllib.parse.urlencode(values).encode() if values is not None else None
    try:
        with client.open(urllib.request.Request(address + path, data=data, headers={'X-Requested-With': 'XMLHttpRequest'} if data else {}), timeout=30) as response:
            return response.status, response.read().decode()
    except urllib.error.HTTPError as error:
        return error.code, error.read().decode()


def begin(path='/'):
    status, page = request(path)
    check(status == 200, 'Requirements unavailable')
    fields = Inputs(page).values
    return {key: fields[key] for key in ['csrf_token', 'inquiry_token']}


def preview(tokens, path='/'):
    status, body = request(path, dict(tokens, step='requirements', water='10', ambient='35', load=fixture.get('required_kW', '20')))
    check(status == 200 and json.loads(body)['status'] == 'ok', 'Requirements failed')
    return json.loads(body)['formHtml']


with (work / 'public-http.log').open('w') as log:
    server = subprocess.Popen(['php', '-S', '127.0.0.1:' + str(port), '-t', str(work), str(router)], env=env, stdout=log, stderr=log)
    try:
        for _ in range(100):
            try:
                request('/')
                break
            except urllib.error.URLError:
                time.sleep(.05)
        before = state()
        tokens = begin()
        check(request('/', dict(tokens, step='contact', email='public-http-main@example.test', privacy='1'))[0] == 400, 'Step skipping')
        check(request('/', dict(tokens, step='requirements', csrf_token='bad'))[0] == 400, 'CSRF bypass')
        bad = request('/', dict(tokens, step='requirements', water='10', ambient='35', load='0'))
        check(json.loads(bad[1])['status'] == 'error', 'Invalid requirements accepted')
        page = preview(tokens)
        choices = Inputs(page).choices
        check(len(choices) == 3 and fixture.get('other_sku', 'ARN-DEMO-8') not in page and all(capacity in page for capacity in fixture.get('capacities', ['31,00', '21,00'])), 'Published adequate top-three candidates')
        if 'envelopes' not in sys.argv[3:] and 'attributes' not in sys.argv[3:]:
            check(page.count('class="inquiry-catalog-image"') == 3 and page.count('target="_blank" rel="noopener"') == 3 and 'Preis auf Anfrage' in page, 'Published product images, links or price information missing')
            # Maintained special price: highlighted offer price, struck-through list price, actual saving and net note.
            check(all(text in page for text in ['Angebotspreis', '1.080,11 EUR', 'Listenpreis <del>1.200,1', '10 % Preisvorteil', 'zzgl. gesetzlicher Umsatzsteuer']), 'Public special price display missing')
            # Decisive values on the card, further values in one closed native details element per card, explanations once.
            check(page.count('<details class="inquiry-bergcold-details">') == 3 and page.count('class="inquiry-bergcold-explanations"') == 1 and 'Synthetic form explanation of the reserve' in page and 'Verhältnis von Kälteleistung zur elektrischen Leistungsaufnahme der Verdichter' in page and 'Kälteleistung (Auslegungswert)' in page, 'Result details or explanations missing')
        for secret in ['payload_sha256', 'approval_sha256', 'coefficients_C0_to_C9', 'BERG-SELECT-COMP', 'PUB-ATTR-COMP', 'PRIVATE MACHINE DESCRIPTION', 'attribute_snapshot', 'Maschinenaufbau', '5 K', '15 K', 'Verdampfung', 'Verflüssigung', 'Nachweise', 'Kältemittelzuordnung', 'Freigabe']:
            check(secret not in page, 'Public response leaked ' + secret)
        values = dict(tokens, step='contact', email='public-http-main@example.test', privacy='1', sku='FORGED', bergcold_choice=choices[0]['data-itemid'])
        invalid = request('/', dict(values, email='invalid'))
        check(json.loads(invalid[1])['status'] == 'error' and len(Inputs(json.loads(invalid[1])['formHtml']).choices) == 3, 'Validation lost published alternatives')
        # A guessed or outdated choice is indistinguishable: it is cleared and the current results are shown again, nothing is stored.
        before = state()
        guessed = request('/', dict(values, bergcold_choice='1000'))
        check(guessed[0] == 409 and len(Inputs(json.loads(guessed[1])['formHtml']).choices) == 3 and state() == before, 'Guessed candidate ID accepted')
        status, body = request('/', dict(values, payload_sha256='0' * 64, cooling_capacity_kW='999', price='1', _selection='forged'))
        check(status == 200 and 'gespeichert' in json.loads(body)['formHtml'], 'Selected inquiry not saved')
        saved = state()
        evidence = saved['inquiries'][-1]['_selection']['bergcold_public']
        check(saved['inquiries'][-1]['sku'] == fixture.get('expected_sku', 'SRS-DEMO-2') and evidence['evidence']['cooling_capacity_kW'] == fixture.get('capacity_kW', 21) and not saved['inquiries'][-1]['_selection']['eligible'], 'Submitted results trusted or engineering release fabricated')
        check('payload_sha256' not in body and 'approval_sha256' not in body and 'Ihr Angebot ist fertig' not in body, 'Private evidence/automatic offer in public success')
        mail = notification()
        capacity = '{:.2f}'.format(evidence['evidence']['cooling_capacity_kW']).replace('.', ',')
        check(mail['subject'].startswith('Kaltwassersatz-Anfrage – ') and mail['subject'].endswith(' – ' + fixture.get('required_kW', '20') + ' kW') and saved['inquiries'][-1]['_selection']['selected']['sku'] in mail['subject'] and saved['inquiries'][-1]['_selection']['selected']['title'] not in mail['subject'], 'Notification subject lacks model or demand: ' + mail['subject'])
        for expected in ['Ausgewähltes Modell', fixture.get('expected_sku', 'SRS-DEMO-2'), capacity + ' kW', 'Leistungsreserve', 'Verdichter-COP', 'public-http-main@example.test']:
            check(expected in mail['html'], 'Notification misses ' + expected)
        for hidden in [choices[0]['data-itemid'], 'transaction', 'bergcold_choice', 'Bergcold choice', 'payload_sha256', 'FORGED']:
            check(hidden not in mail['html'], 'Notification exposes ' + hidden)
        publication('revoked')
        check(request('/', values)[0] == 200 and state() == saved, 'Replay after revocation changed evidence')
        publication('published')
        client = new_client()
        tokens = begin()
        page = preview(tokens)
        stale = dict(tokens, step='contact', email='public-http-revoked@example.test', privacy='1', bergcold_choice=Inputs(page).choices[0]['data-itemid'])
        publication('revoked')
        check(request('/', stale)[0] in (400, 409) and state() == saved, 'Revoked selection stored')
        status, body = request('/', dict(stale, email='invalid'))
        check('clear-catalog-suggestion' in json.loads(body)['formHtml'] and not Inputs(json.loads(body)['formHtml']).choices, 'Revocation has no manual fallback')
        status, body = request('/', dict(stale, bergcold_choice=''))
        check(status == 200 and 'gespeichert' in json.loads(body)['formHtml'] and state()['inquiries'][-1]['_selection']['selected'] is None, 'Manual fallback not stored')
        mail = notification()
        check(mail['subject'] == 'Kaltwassersatz-Anfrage – ' + fixture.get('required_kW', '20') + ' kW' and 'kein Modell ausgewählt' in mail['html'] and 'Ausgewähltes Modell' not in mail['html'], 'Manual inquiry notification incomplete')
        publication('published')
        client = new_client()
        tokens = begin('/?site=b')
        other = preview(tokens, '/?site=b')
        check(len(Inputs(other).choices) == 1 and Inputs(other).choices[0]['data-sku'] == fixture.get('other_sku', 'ARN-DEMO-8'), 'Same tenant sites expose same catalog')
        check(request('/?site=b&id=' + str(fixture['formid']))[0] == 404, 'Guessed foreign-site form accessible')
        for path in ['/items/item/technical/id/1000', '/items/item/technical/id/999999', '/files/items/1000/technical/r1/data.json', '/publications/100.json']:
            check(request(path)[0] in [403, 404], 'Guest guessed endpoint accessible: ' + path)
        print('PASS: public HTTP publication, CSRF/tokens, validation, result tampering, revocation, manual fallback, replay, two-site catalogs and direct private endpoint denial')

        if 'envelopes' in sys.argv[3:]:
            client = new_client()
            tokens = begin()
            status, body = request('/', dict(tokens, step='requirements', water='10', ambient='-20', load='100'))
            cold = json.loads(body)
            check(status == 200 and cold['status'] == 'ok' and not Inputs(cold['formHtml']).choices and 'clear-catalog-suggestion' in cold['formHtml'], 'Low ambient lost manual contact step')
            status, body = request('/', dict(tokens, step='contact', email='public-http-cold@example.test', privacy='1', bergcold_choice=''))
            check(status == 200 and 'gespeichert' in json.loads(body)['formHtml'] and state()['inquiries'][-1]['_selection']['selected'] is None, 'Low ambient manual inquiry not stored')
            for water, ambient, expected in [('-10', '45', 0), ('25', '35', 3)]:
                client = new_client()
                tokens = begin()
                status, body = request('/', dict(tokens, step='requirements', water=water, ambient=ambient, load='100'))
                check(status == 200 and json.loads(body)['status'] == 'ok' and len(Inputs(json.loads(body)['formHtml']).choices) == expected, 'B/C temperature outcome changed')
            print('PASS: real public HTTP cases B/C/D, no clamping, no unsupported recommendation and stored low-ambient manual inquiry')

        for width, ip in [(390, 'mobile'), (1280, 'desktop')]:
            script = r'''
            (async function() {
              const frame = document.getElementById('workflow'), result = document.getElementById('result');
              function check(ok, message) { if(!ok) throw Error(message); }
              let phase = 'load', alertText = '';
              function wait(test) { return new Promise((resolve,reject) => {
                let n = 0; const timer = setInterval(() => { if(test()) { clearInterval(timer); resolve(); } else if(++n > 200) { clearInterval(timer); reject(Error('AJAX timeout at ' + phase + ': ' + alertText + ' / ' + frame.contentDocument.body.textContent.slice(-800))); } }, 50);
              }); }
              const form = () => frame.contentDocument.querySelector('#inquiry-form');
              const step = name => form() && form().getAttribute('data-current-step') === name;
              try {
                await new Promise(resolve => { frame.onload = resolve; frame.src = TARGET; });
                frame.contentWindow.alert = text => { alertText = text; }; const showNotice = frame.contentWindow.showInquiryNotice; frame.contentWindow.showInquiryNotice = (text, failed) => { if (failed) alertText = text; return showNotice(text, failed); };
                await wait(() => frame.contentWindow.jQuery && step('requirements'));
                let d = frame.contentDocument;
                if(ENVELOPES) {
                  [['water','-10','25'],['ambient','-20','45']].forEach(([name,min,max]) => {
                    const input=d.querySelector('[name='+name+']'); check(Number(input.min)===Number(min) && Number(input.max)===Number(max),'Customer temperature range '+name);
                  });
                  check(d.body.textContent.includes('Mediumaustrittstemperatur') && d.body.textContent.includes('Gerätekonfiguration'),'Customer input guidance missing');
                  ['5 K','15 K','Verdampfung','Verflüssigung'].forEach(t => check(!d.body.textContent.includes(t),'Internal calculation basis shown: '+t));
                }
                if(!ENVELOPES && !ATTRIBUTES) check(d.body.textContent.includes('Synthetic field help: cooling demand at full load'), 'Field help from the form missing');
                ['water','ambient','load'].forEach((name,i) => d.querySelector('[name='+name+']').value = [10,35,REQUIRED][i]);
                phase = 'first preview'; form().requestSubmit();
                await wait(() => step('contact'));
                d = frame.contentDocument;
                check(d.querySelectorAll('.select-catalog-suggestion').length === 3, 'Top-three recommendations missing');
                LABELS.forEach(t => check(d.body.textContent.includes(t), 'Missing ' + t));
                const details = [...d.querySelectorAll('.inquiry-bergcold-details')];
                check(details.length === 3 && details.every(e => !e.open && e.querySelector('summary').textContent.trim() && e.querySelector('.inquiry-bergcold-values')), 'Technical details not collapsed per card');
                details[0].querySelector('summary').click();
                check(details[0].open && details[0].querySelector('.inquiry-bergcold-values').getBoundingClientRect().height > 0, 'Technical details do not open');
                check(d.documentElement.scrollWidth <= frame.contentWindow.innerWidth, 'Opened details horizontal overflow');
                check(d.documentElement.scrollWidth <= frame.contentWindow.innerWidth, 'Candidate horizontal overflow');
                check(d.querySelector('.inquiry-bergcold-requirements') && d.querySelector('.inquiry-bergcold-requirements').textContent.includes('Ihre Anforderungen'), 'Requirement summary missing');
                check(!d.body.textContent.includes('full · full') && !d.body.textContent.includes('Belegte Vergleichsstufen'), 'Internal stage labels shown');
                const choice = d.querySelector('.select-catalog-suggestion'); choice.click();
                check(d.querySelector('[name=bergcold_choice]').value === choice.getAttribute('data-itemid') && choice.getAttribute('aria-pressed') === 'true', 'Opaque selection lost');
                check(choice.closest('.inquiry-catalog-item').classList.contains('is-selected') && d.querySelectorAll('.inquiry-catalog-item.is-selected').length === 1, 'Selected card not marked');
                check(d.querySelector('.inquiry-catalog-choice').textContent.includes(choice.getAttribute('data-sku')) && d.querySelector('.inquiry-catalog-choice').textContent.includes(' kW'), 'Selection summary missing');
                d.querySelector('.clear-catalog-suggestion').click();
                check(d.querySelector('[name=bergcold_choice]').value === '' && !d.querySelector('.inquiry-catalog-item.is-selected'), 'Manual clear failed');
                choice.click();
                d.querySelector('[name=email]').value = EMAIL;
                phase = 'back'; d.querySelector('[data-inquiry-back]').click();
                await wait(() => step('requirements'));
                d = frame.contentDocument; d.querySelector('[name=load]').value = CHANGED; phase = 'changed preview'; form().requestSubmit();
                await wait(() => step('contact'));
                d = frame.contentDocument;
                check(d.querySelector('[name=bergcold_choice]').value === '', 'Changed input retained stale choice');
                check(d.querySelector('[name=email]').value === EMAIL, 'Contact details lost after changing requirements');
                // An outdated choice is refused without losing details: current results and an explanation replace the form.
                const offered = d.querySelectorAll('.select-catalog-suggestion').length;
                d.querySelector('.select-catalog-suggestion').click();
                d.querySelector('[name=bergcold_choice]').value = '1000';
                d.querySelector('input[type=checkbox][name=privacy]').checked = true;
                phase = 'outdated choice'; form().requestSubmit();
                await wait(() => frame.contentDocument.querySelector('#inquiry-form .alert-warning[role=alert]'));
                d = frame.contentDocument;
                check(!alertText && step('contact'), 'Outdated choice left the contact step: ' + alertText);
                check(d.querySelector('[name=email]').value === EMAIL, 'Outdated choice lost contact details');
                check(d.querySelector('[name=bergcold_choice]').value === '' && d.querySelectorAll('.select-catalog-suggestion').length === offered && !d.querySelector('.inquiry-catalog-item.is-selected') && [...d.querySelectorAll('[name=sku],[name=titel]')].every(i => i.value === ''), 'Outdated choice kept or recommendations missing');
                check(d.activeElement === d.querySelector('.alert-warning'), 'Outdated choice notice not focused');
                check(!/[A-Z]+_[A-Z_]+/.test(d.querySelector('.alert-warning').textContent), 'Technical code shown to customer');
                check(d.documentElement.scrollWidth <= frame.contentWindow.innerWidth, 'Notice horizontal overflow');
                d.querySelector('.select-catalog-suggestion').click();
                d.querySelector('input[type=checkbox][name=privacy]').checked = true;
                check(form().checkValidity(), 'Contact form invalid');
                phase = 'submit'; form().requestSubmit();
                await wait(() => !form() && frame.contentDocument.body.textContent.includes('gespeichert'));
                d = frame.contentDocument;
                check(!d.body.textContent.includes('payload_sha256') && !d.body.textContent.includes('Ihr Angebot ist fertig'), 'Evidence or offer leak');
                check(d.documentElement.scrollWidth <= frame.contentWindow.innerWidth, 'Success horizontal overflow');
                result.textContent = 'PASS: real shops.js AJAX, adequate top-three recommendations, explicit choice/clear, back navigation, changed inputs, outdated choice with kept details, manual-review submission and responsive rendering';
              } catch(e) { result.textContent = 'FAIL: ' + e.message; }
            })();
            '''.replace('ENVELOPES', json.dumps('envelopes' in sys.argv[3:])).replace('ATTRIBUTES', json.dumps('attributes' in sys.argv[3:])).replace('REQUIRED', json.dumps(fixture.get('required_kW', '20'))).replace('CHANGED', json.dumps(fixture.get('changed_load', '36'))).replace('LABELS', json.dumps(fixture.get('capacities', ['31,00', '21,00']) + ['Gerätekonfiguration', fixture.get('cop', '4,20')])).replace('TARGET', json.dumps('/?ip=' + ip)).replace('EMAIL', json.dumps('public-http-' + ip + '@example.test'))
            (work / 'public-browser.html').write_text('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0}iframe{width:100%;height:800px;border:0}pre{white-space:pre-wrap}</style><pre id="result">PENDING</pre><iframe id="workflow"></iframe><script>' + script + '</script>')
            result = subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--user-data-dir=' + str(work / ('chrome-public-' + ip)), '--window-size=' + str(width) + ',900', '--virtual-time-budget=30000', '--dump-dom', address + '/browser'], capture_output=True, text=True, timeout=90)
            marker = html.unescape(result.stdout.split('<pre id="result">', 1)[-1].split('</pre>', 1)[0])
            print(str(width) + 'px: ' + marker)
            check(result.returncode == 0 and marker.startswith('PASS:'), 'Public BERGCOLD browser workflow failed')
        check(state()['hashes'] == before['hashes'], 'Public flow changed private technical/articles/quotes')
        check(len(state()['inquiries']) == (5 if 'envelopes' in sys.argv[3:] else 4), 'Browser inquiry not stored exactly once')
        check('PHP Warning' not in (work / 'public-http.log').read_text() and 'PHP Fatal' not in (work / 'public-http.log').read_text(), 'PHP errors in public HTTP path')
    except Exception:
        print((work / 'public-http.log').read_text())
        raise
    finally:
        publication('published')
        server.terminate()
        server.wait(timeout=10)
