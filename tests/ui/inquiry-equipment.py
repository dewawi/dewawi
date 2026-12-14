"""Public equipment choice of a database product selection through the real Inquiry controller and shops.js (synthetic data).

Run by tests/items/technical-data.py after tests/items/selection-equipment-db.php wrote selection-equipment-public.json.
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
fixture = json.loads((work / 'selection-equipment-public.json').read_text())
router = root / 'tests/security/fixtures/bergcold-public-http.php'
env = dict(os.environ, DEWAWI_BERGCOLD_PUBLIC_TEST_FIXTURE='selection-equipment-public.json', DEWAWI_TECHNICAL_TEST_SOCKET=sys.argv[2])
shots = Path(os.environ.get('DEWAWI_EQUIPMENT_SHOTS', '')) if os.environ.get('DEWAWI_EQUIPMENT_SHOTS') else None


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
        self.values, self.choices, self.options, self.labels, self.section = {}, {}, {}, {}, {}
        self.label = None
        self.feed(page)

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag in ['input', 'button', 'textarea'] and 'name' in attrs:
            self.values.setdefault(attrs['name'], attrs.get('value', ''))
        if tag == 'button' and 'select-catalog-suggestion' in attrs.get('class', ''):
            self.choices[attrs['data-sku']] = attrs['data-itemid']
        if tag == 'section' and 'inquiry-equipment' in attrs.get('class', ''):
            self.section = attrs
        if tag == 'input' and 'data-equipment-option' in attrs:
            self.options[attrs['id']] = attrs
        if tag == 'label' and attrs.get('for', '').startswith('equipment-'):
            self.label = attrs['for']

    def handle_data(self, data):
        if self.label:
            self.labels[data.strip()] = self.options.get(self.label)
            self.label = None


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


def start(choice='ZZZ-SELECTION-00'):
    global client
    client = new_client()
    reset_rate()
    status, page = request('/')
    check(status == 200, 'Form unavailable')
    tokens = {key: Page(page).values[key] for key in ['csrf_token', 'inquiry_token']}
    model = post(dict(tokens, step='requirements', water='7', ambient='35', load='100', pumpe='ja'))['formHtml']
    check(choice is None or choice in Page(model).choices, 'Model choice missing')
    equipment = post(dict(tokens, step='modell', bergcold_choice=Page(model).choices[choice] if choice else '', sku=''))['formHtml']
    return tokens, equipment


def value(page, titles, digest=None):
    parsed = Page(page)
    return (digest or parsed.section['data-equipment-digest']) + ':' + ','.join('o:' + parsed.labels[title]['data-equipment-option'] for title in titles)


ids = ','.join(str(int(i)) for i in fixture['machines'])
original = sql('SELECT id, deleted, IFNULL(price, "NULL"), IFNULL(specialprice, "NULL") FROM item WHERE id IN (' + ids + ')', True)
sql('UPDATE item SET deleted = 0 WHERE id IN (' + ids + ')')
for sku, (price, special) in fixture['prices'].items():
    sql("UPDATE item SET price = '" + price + "', specialprice = " + ("'" + special + "'" if special else 'NULL') + ", currency = 'EUR' WHERE clientid = 500 AND sku = '" + sku + "'")

with (work / 'equipment-http.log').open('w') as log:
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

        # Equipment step: maintained groups in their order, states instead of internal markers, hints from earlier answers.
        tokens, page = start()
        check(page.index('Schallschutz') < page.index('Hydraulik') < page.index('Regelung') and 'Leer' not in page, 'Group order or empty group')
        for text in ['Ausstattung für', 'Inklusive', 'Auf Anfrage', '+ 420,50 EUR', '9.540,00 EUR', 'Gesamtpreis netto', 'is-hinted', 'Passend zu Ihrer Angabe Pumpe gewünscht: Ja', 'Revisionsklappen', 'Bitte wählen Sie die passende Ausstattung für mich aus']:
            check(text in page, 'Equipment step misses ' + text)
        for text in ['Pufferspeicher', 'Foreign tenant option', '-1,00', '-2,00', '-3,00', 'itemoptid', 'price_rule', 'price_invalid', 'select-catalog-suggestion', '99,99']:
            check(text not in page, 'Equipment step shows ' + text)
        # Forged or manipulated values are shown again for review, never stored.
        changed = post(dict(tokens, step='ausstattung', ausstattung='forged', hinweis=''), 409)
        check('Preise oder Verfügbarkeit der Ausstattung haben sich geändert' in changed['formHtml'] and 'data-equipment-digest' in changed['formHtml'], 'Forged equipment value not refused')
        chosen = value(page, ['Schallhaube', 'Super-Silent'])
        contact = post(dict(tokens, step='ausstattung', ausstattung=chosen, hinweis='Dachaufstellung'))['formHtml']
        check('name="email"' in contact and 'select-catalog-suggestion' not in contact and 'inquiry-equipment' not in contact, 'Contact step shows model results or equipment again')
        # A price change after the choice: the equipment step returns with the current price, nothing is stored.
        count = len(state()['inquiries'])
        sql("UPDATE itemopt SET price = '450.0000' WHERE clientid = 500 AND sku = 'SH' AND parentid = (SELECT id FROM item WHERE clientid = 500 AND sku = 'ZZZ-SELECTION-00')")
        reset_rate()
        review = post(dict(tokens, step='contact', email='public-http-equipment@example.test', privacy='1'), 409)
        check('+ 450,00 EUR' in review['formHtml'] and 'haben sich geändert' in review['formHtml'] and len(state()['inquiries']) == count, 'Changed equipment price not shown for review')
        renewed = Page(review['formHtml']).section['data-equipment-value']
        check(renewed.split(':')[1] == chosen.split(':')[1] and renewed != chosen, 'Reviewed choice lost')
        post(dict(tokens, step='ausstattung', ausstattung=renewed, hinweis='Dachaufstellung'))
        reset_rate()
        saved = post(dict(tokens, step='contact', email='public-http-equipment@example.test', privacy='1'))
        check('gespeichert' in saved['formHtml'], 'Inquiry with equipment not stored')
        inquiry = state()['inquiries'][-1]
        record = inquiry['_selection']['bergcold_public']['equipment']
        check([(e['code'], e['status'], e['price']) for e in record['selected']] == [('SH', 'priced', '450.0000'), ('SS', 'on_request', None)] and record['totals'] == {'known': '9990.0000', 'complete': False, 'currency': 'EUR'}, 'Stored equipment: ' + json.dumps(record))
        check('ausstattung' not in inquiry and inquiry['hinweis'] == 'Dachaufstellung', 'Technical choice value stored as inquiry data')
        mail = json.loads((work / 'inquiry-notifications.jsonl').read_text().splitlines()[-1])
        for text in ['Ausstattung', 'Serienausstattung', 'Standardgehäuse', 'Schallhaube (SH) – + 450,00 EUR', 'Super-Silent (SS) – Preis auf Anfrage', 'Zwischensumme netto (weitere Ausstattung auf Anfrage)', '9.990,00 EUR', 'technisch und kaufmännisch geprüft']:
            check(text in mail['html'], 'Notification misses ' + text)
        for text in ['Pumpe P1', record['offer_sha256'], record['selected'][0]['key'], 'itemoptid', 'Revisionsklappen']:
            check(text not in mail['html'], 'Notification exposes ' + text)
        sql("UPDATE itemopt SET price = '420.5000' WHERE clientid = 500 AND sku = 'SH'")

        # Machine change: still offered equipment stays chosen, the missing option is named, contact details stay.
        tokens, page = start()
        post(dict(tokens, step='ausstattung', ausstattung=value(page, ['Schallhaube', 'Pumpe P1']), hinweis=''))
        post(dict(tokens, step='contact', email='public-http-equipment-change@example.test', privacy='', back='1'))
        model = post(dict(tokens, step='ausstattung', ausstattung=value(page, ['Schallhaube', 'Pumpe P1']), hinweis='', back='1'))['formHtml']
        moved = post(dict(tokens, step='modell', bergcold_choice=Page(model).choices['ZZZ-SELECTION-01'], sku=''))['formHtml']
        moved_page = Page(moved)
        check('nicht mehr verfügbar' in moved and 'Schallhaube' in moved and 'checked' in str(moved_page.labels['Pumpe P1']) and '+ 330,00 EUR' in moved and '11.830,00 EUR' in moved, 'Machine change lost or kept equipment')
        contact = post(dict(tokens, step='ausstattung', ausstattung=moved_page.section['data-equipment-value'], hinweis=''))['formHtml']
        check('public-http-equipment-change@example.test' in contact, 'Machine change lost contact details')

        # Without model the inquiry stays possible; the equipment is agreed in the quote.
        tokens, page = start(None)
        check('Sie haben kein Modell gewählt' in page and 'data-equipment-option' not in page, 'Equipment step without model')
        post(dict(tokens, step='ausstattung', ausstattung='', hinweis=''))
        reset_rate()
        check('gespeichert' in post(dict(tokens, step='contact', email='public-http-equipment-manual@example.test', privacy='1'))['formHtml'] and state()['inquiries'][-1]['_selection']['selected'] is None, 'Inquiry without model not stored')
        print('PASS: public equipment HTTP step, group order and states, hints, forged values, price change review, verified storage and notification, machine change and inquiry without model')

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
              const option = title => [...d().querySelectorAll('.inquiry-equipment-option')].find(li => li.querySelector('.inquiry-equipment-name').textContent.trim() === title);
              const box = title => option(title).querySelector('input');
              const click = title => { box(title).click(); };
              const total = () => d().querySelector('[data-equipment-total]').textContent.trim();
              const label = () => d().querySelector('[data-equipment-total-label]').textContent.trim();
              const money = n => new Intl.NumberFormat(LOCALE, {minimumFractionDigits: 2, maximumFractionDigits: 2}).format(n) + ' EUR';
              const fits = () => d().documentElement.scrollWidth <= frame.contentWindow.innerWidth;
              try {
                await new Promise(resolve => { frame.onload = resolve; frame.src = TARGET; });
                frame.contentWindow.alert = text => { alertText = text; };
                await wait(() => frame.contentWindow.jQuery && step('requirements'));
                ['water', 'ambient', 'load'].forEach((name, i) => d().querySelector('[name=' + name + ']').value = ['7', '35', '100'][i]);
                d().querySelector('[name=pumpe]').value = 'ja';
                phase = 'requirements'; form().requestSubmit();
                await wait(() => step('modell'));
                d().querySelector('.select-catalog-suggestion[data-sku="ZZZ-SELECTION-00"]').click();
                phase = 'model'; form().requestSubmit();
                await wait(() => step('ausstattung'));
                const groups = [...d().querySelectorAll('.inquiry-equipment-group')];
                check(groups.map(g => g.querySelector('.inquiry-equipment-group-title').textContent.trim()).join() === 'Schallschutz,Hydraulik,Regelung', 'Group order');
                check(groups[0].open && groups[1].open && groups[1].classList.contains('is-hinted') && !groups[2].open, 'Compact or highlighted groups');
                check(option('Standardgehäuse').textContent.includes(TEXT.included) && !option('Standardgehäuse').querySelector('input') && option('Super-Silent').textContent.includes(TEXT.request) && !option('Pufferspeicher'), 'Option states');
                check(!/-\s?[123][.,]00/.test(d().querySelector('.inquiry-equipment').textContent), 'Internal marker shown as amount');
                check(total() === money(9540) && label() === TEXT.total && d().querySelector('[data-equipment-open]').hidden, 'Initial total');
                const hidden = () => d().querySelector('[name=ausstattung]').value;
                phase = 'choice'; click('Schallhaube');
                check(total() === money(9960.5) && /^[a-f0-9]{64}:o:[a-f0-9]{16}$/.test(hidden()) && groups[0].querySelector('[data-equipment-count]').textContent.includes('1'), 'Priced option total or choice value');
                click('Pumpe P1'); click('Pumpe P2');
                check(!box('Pumpe P1').checked && box('Pumpe P2').checked && total() === money(10480.5), 'Configured alternatives');
                groups[2].querySelector('summary').click(); click('Winterpaket');
                check(box('Verdampferheizung').disabled && !box('Verdampferheizung').checked && !option('Verdampferheizung').querySelector('[data-equipment-package-note]').hidden && total() === money(11080.5), 'Package component charged or selectable');
                click('Super-Silent');
                check(label() === TEXT.subtotal && !d().querySelector('[data-equipment-open]').hidden && total() === money(11080.5), 'On request option presented as complete total');
                option('Schallhaube').querySelector('.inquiry-equipment-more summary').click();
                check(option('Schallhaube').querySelector('.inquiry-equipment-more').open && fits(), 'Details or horizontal overflow');
                d().querySelector('[name=hinweis]').value = 'Dachaufstellung';
                frame.contentWindow.jQuery(d().querySelector('[name=hinweis]')).trigger('change');
                const choice = hidden();
                if(SHOT) { result.textContent = 'PASS: shot'; return; }
                // Expired session: the draft replays the steps and restores the equipment choice.
                await new Promise(resolve => setTimeout(resolve, 400));
                await fetch('/test/expire', {credentials: 'same-origin'});
                phase = 'expired'; form().requestSubmit();
                await wait(() => step('contact') || (step('ausstattung') && d().querySelector('[data-inquiry-notice]')));
                if(step('ausstattung')) { check(hidden() === choice, 'Equipment choice not restored after expiry'); form().requestSubmit(); await wait(() => step('contact')); }
                check(!d().querySelector('.select-catalog-suggestion') && !d().querySelector('.inquiry-equipment'), 'Contact step shows results');
                d().querySelector('[name=email]').value = EMAIL;
                phase = 'back'; d().querySelector('[data-inquiry-back]').click();
                await wait(() => step('ausstattung'));
                check(['Schallhaube', 'Pumpe P2', 'Winterpaket', 'Super-Silent'].every(t => box(t).checked) && !box('Pumpe P1').checked && box('Verdampferheizung').disabled && hidden() === choice && total() === money(11080.5), 'Choice not restored on back navigation');
                phase = 'next'; form().requestSubmit();
                await wait(() => step('contact'));
                d().querySelector('[name=email]').value = EMAIL;
                d().querySelector('input[type=checkbox][name=privacy]').checked = true;
                phase = 'submit'; form().requestSubmit();
                await wait(() => !form() && d().body.textContent.includes(TEXT.saved));
                check(fits(), 'Success horizontal overflow');
                result.textContent = 'PASS: equipment groups, states, running total and subtotal, alternatives, package, details, expired session recovery, back navigation and submission';
              } catch(e) { result.textContent = 'FAIL: ' + e.message; }
            })();
            '''
            text = {'de': {'included': 'Inklusive', 'request': 'Auf Anfrage', 'total': 'Gesamtpreis netto', 'subtotal': 'Zwischensumme netto – weitere Ausstattung auf Anfrage', 'saved': 'gespeichert'},
                    'en': {'included': 'Included', 'request': 'On request', 'total': 'Total net price', 'subtotal': 'Subtotal net – further equipment on request', 'saved': ''}}[lang]
            for shot in ([False, True] if shots else [False]):
                reset_rate()
                body = script.replace('TARGET', json.dumps('/?ip=' + ip + '&lang=' + lang)).replace('LOCALE', json.dumps('de-DE' if lang == 'de' else 'en-US')).replace('TEXT', json.dumps(text)).replace('SHOT', json.dumps(shot)).replace('EMAIL', json.dumps('public-http-equipment-' + ip + '-' + lang + '@example.test'))
                height = 2600 if shot else 900
                (work / 'public-browser.html').write_text('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0}iframe{width:100%;height:' + str(height - 40) + 'px;border:0}pre{white-space:pre-wrap;margin:0;height:40px;overflow:hidden}</style><pre id="result">PENDING</pre><iframe id="workflow"></iframe><script>' + body + '</script>')
                args = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--user-data-dir=' + str(work / ('chrome-equipment-' + ip + lang + str(shot))), '--window-size=' + str(width) + ',' + str(height), '--virtual-time-budget=40000']
                if shot:
                    args += ['--hide-scrollbars', '--force-device-scale-factor=1', '--screenshot=' + str(shots / ('equipment-' + lang + '-' + str(width) + '.png'))]
                else:
                    args += ['--dump-dom']
                result = subprocess.run(args + [address + '/browser'], capture_output=True, text=True, timeout=120)
                if shot:
                    continue
                marker = html.unescape(result.stdout.split('<pre id="result">', 1)[-1].split('</pre>', 1)[0])
                print(str(width) + 'px ' + lang + ': ' + marker)
                check(result.returncode == 0 and marker.startswith('PASS:'), 'Public equipment browser workflow failed')
        # Maintained option data on the same machine: alternatives group with replaced standard equipment, exclusion of a package,
        # requirement of an option, recommendation and delivery mode, evaluated by shops.js without any preselection.
        machine = "(SELECT id FROM item WHERE clientid = 500 AND sku = 'ZZZ-SELECTION-00')"
        sql("UPDATE itemopt SET configgroup = 'Gehäuse' WHERE clientid = 500 AND sku IN ('SG', 'SH', 'SS') AND parentid = " + machine)
        sql("UPDATE itemopt SET excludes = 'WP' WHERE clientid = 500 AND sku = 'SH' AND parentid = " + machine)
        sql("UPDATE itemopt SET requires = 'P1|P2' WHERE clientid = 500 AND sku = 'VH' AND parentid = " + machine)
        sql("UPDATE itemopt SET recommended = 1, deliverymode = 'factory' WHERE clientid = 500 AND sku = 'P2' AND parentid = " + machine)
        try:
            rules = r'''
            (async function() {
              const frame = document.getElementById('workflow'), result = document.getElementById('result');
              function check(ok, message) { if(!ok) throw Error(message); }
              function wait(test) { return new Promise((resolve, reject) => {
                let n = 0; const timer = setInterval(() => { let ok = false; try { ok = test(); } catch(e) {} if(ok) { clearInterval(timer); resolve(); } else if(++n > 300) { clearInterval(timer); reject(Error('Timeout')); } }, 50);
              }); }
              const d = () => frame.contentDocument;
              const form = () => d().querySelector('#inquiry-form');
              const step = name => form() && form().getAttribute('data-current-step') === name;
              const option = title => [...d().querySelectorAll('.inquiry-equipment-option')].find(li => li.querySelector('.inquiry-equipment-name').textContent.trim() === title);
              const box = title => option(title).querySelector('input');
              const shown = el => el && !el.hidden;
              const label = () => d().querySelector('[data-equipment-total-label]').textContent.trim();
              const open = () => shown(d().querySelector('[data-equipment-requirements-open]'));
              try {
                await new Promise(resolve => { frame.onload = resolve; frame.src = TARGET; });
                await wait(() => frame.contentWindow.jQuery && step('requirements'));
                ['water', 'ambient', 'load'].forEach((name, i) => d().querySelector('[name=' + name + ']').value = ['7', '35', '100'][i]);
                d().querySelector('[name=pumpe]').value = 'ja';
                form().requestSubmit();
                await wait(() => step('modell'));
                d().querySelector('.select-catalog-suggestion[data-sku="ZZZ-SELECTION-00"]').click();
                form().requestSubmit();
                await wait(() => step('ausstattung'));
                check(shown(option('Pumpe P2').querySelector('[data-equipment-recommended]')) && option('Pumpe P2').textContent.includes('werkseitig montiert') && !box('Pumpe P2').checked && !option('Pumpe P1').querySelector('[data-equipment-recommended]'), 'Recommendation or delivery mode');
                check(option('Verdampferheizung').textContent.includes('Erfordert zusätzlich: Pumpe P1 oder Pumpe P2') && option('Schallhaube').textContent.includes('Nicht kombinierbar mit: Winterpaket') && label() === 'Gesamtpreis netto' && !open(), 'Rules or initial state');
                box('Verdampferheizung').click();
                check(option('Verdampferheizung').classList.contains('is-unmet') && open() && label().startsWith('Zwischensumme'), 'Open option requirement presented as complete');
                box('Pumpe P1').click();
                check(!option('Verdampferheizung').classList.contains('is-unmet') && !open() && label() === 'Gesamtpreis netto', 'Met requirement still open');
                box('Schallhaube').click();
                check(box('Winterpaket').disabled && option('Winterpaket').classList.contains('is-excluded') && shown(option('Standardgehäuse').querySelector('[data-equipment-replaced-by]')), 'Exclusion or replaced standard equipment');
                box('Super-Silent').click();
                check(!box('Schallhaube').checked && box('Super-Silent').checked && !box('Winterpaket').disabled, 'Alternatives group or released exclusion');
                box('Super-Silent').click(); box('Winterpaket').click();
                check(box('Schallhaube').disabled && !shown(option('Standardgehäuse').querySelector('[data-equipment-replaced-by]')) && !box('Verdampferheizung').checked && box('Verdampferheizung').disabled, 'Package blocks the excluded option');
                check(d().documentElement.scrollWidth <= frame.contentWindow.innerWidth, 'Horizontal overflow');
                result.textContent = 'PASS: option data rules in the browser';
              } catch(e) { result.textContent = 'FAIL: ' + e.message; }
            })();
            '''
            for width, ip in [(390, 'rules-mobile'), (1280, 'rules-desktop')]:
                reset_rate()
                body = rules.replace('TARGET', json.dumps('/?ip=' + ip + '&lang=de'))
                (work / 'public-browser.html').write_text('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0}iframe{width:100%;height:860px;border:0}pre{white-space:pre-wrap;margin:0;height:40px;overflow:hidden}</style><pre id="result">PENDING</pre><iframe id="workflow"></iframe><script>' + body + '</script>')
                args = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--user-data-dir=' + str(work / ('chrome-equipment-' + ip)), '--window-size=' + str(width) + ',900', '--virtual-time-budget=40000']
                if shots:
                    subprocess.run(args + ['--hide-scrollbars', '--force-device-scale-factor=1', '--screenshot=' + str(shots / ('equipment-rules-' + str(width) + '.png')), address + '/browser'], capture_output=True, text=True, timeout=120)
                result = subprocess.run(args + ['--dump-dom', address + '/browser'], capture_output=True, text=True, timeout=120)
                marker = html.unescape(result.stdout.split('<pre id="result">', 1)[-1].split('</pre>', 1)[0])
                print(str(width) + 'px rules: ' + marker)
                check(result.returncode == 0 and marker.startswith('PASS:'), 'Option data rules browser workflow failed')
            # Required pump answer ("integrierte Pumpe erforderlich"): open notice and subtotal until a pump is chosen; a supplier
            # choice lets the inquiry be sent without meeting it; the choice survives an expired session and back navigation.
            # A package across two alternatives groups replaces their alternatives (and vice versa), compatible options stay chosen.
            sql("UPDATE itemopt SET configgroup = NULL, excludes = NULL, requires = NULL, recommended = NULL, deliverymode = NULL WHERE clientid = 500 AND parentid = " + machine)
            sql("UPDATE shopinquiryform SET fields = JSON_SET(fields, '$._settings.selection.equipment.hints[0].require', true) WHERE id = " + str(int(fixture['formid'])))
            sql("UPDATE itemopt SET configgroup = 'Gehäuse' WHERE clientid = 500 AND sku IN ('SG', 'SH', 'SS') AND parentid = " + machine)
            sql("UPDATE itemopt SET configgroup = 'Pumpe' WHERE clientid = 500 AND sku IN ('P1', 'P2') AND parentid = " + machine)
            sql("UPDATE itemopt SET includes = 'VH; P2; SH' WHERE clientid = 500 AND sku = 'WP' AND parentid = " + machine)
            required = r'''
            (async function() {
              const frame = document.getElementById('workflow'), result = document.getElementById('result');
              function check(ok, message) { if(!ok) throw Error(message); }
              let phase = 'load';
              function wait(test) { return new Promise((resolve, reject) => {
                let n = 0; const timer = setInterval(() => { let ok = false; try { ok = test(); } catch(e) {} if(ok) { clearInterval(timer); resolve(); } else if(++n > 300) { clearInterval(timer); reject(Error('Timeout at ' + phase)); } }, 50);
              }); }
              const d = () => frame.contentDocument;
              const form = () => d().querySelector('#inquiry-form');
              const step = name => form() && form().getAttribute('data-current-step') === name;
              const option = title => [...d().querySelectorAll('.inquiry-equipment-option')].find(li => li.querySelector('.inquiry-equipment-name').textContent.trim() === title);
              const box = title => option(title).querySelector('input');
              const shown = el => !!el && !el.hidden;
              const notice = () => d().querySelector('[data-equipment-required]');
              const label = () => d().querySelector('[data-equipment-total-label]').textContent.trim();
              const total = () => d().querySelector('[data-equipment-total]').textContent.trim();
              const money = n => new Intl.NumberFormat('de-DE', {minimumFractionDigits: 2, maximumFractionDigits: 2}).format(n) + ' EUR';
              const supplier = group => [...d().querySelectorAll('[data-equipment-group]')].find(input => input.closest('.inquiry-equipment-group').querySelector('.inquiry-equipment-group-title').textContent.trim() === group);
              const hidden = () => d().querySelector('[name=ausstattung]').value;
              try {
                await new Promise(resolve => { frame.onload = resolve; frame.src = TARGET; });
                await wait(() => frame.contentWindow.jQuery && step('requirements'));
                ['water', 'ambient', 'load'].forEach((name, i) => d().querySelector('[name=' + name + ']').value = ['7', '35', '100'][i]);
                d().querySelector('[name=pumpe]').value = 'ja';
                phase = 'requirements'; form().requestSubmit();
                await wait(() => step('modell'));
                d().querySelector('.select-catalog-suggestion[data-sku="ZZZ-SELECTION-00"]').click();
                phase = 'model'; form().requestSubmit();
                await wait(() => step('ausstattung'));
                check(shown(notice()) && notice().textContent.includes('„Pumpe gewünscht: Ja“') && notice().textContent.includes('„Hydraulik“') && label().startsWith('Zwischensumme') && total() === money(9540) && shown(d().querySelector('[data-equipment-requirements-open]')), 'Required pump not shown as open');
                supplier('Hydraulik').click();
                check(!shown(notice()) && !shown(d().querySelector('[data-equipment-requirements-open]')) && label().startsWith('Zwischensumme'), 'Supplier choice not accepted or shown as complete');
                supplier('Hydraulik').click(); box('Pumpe P1').click();
                check(!shown(notice()) && label() === 'Gesamtpreis netto' && total() === money(9850), 'Chosen pump does not meet the requirement');
                // Package across the pump and housing alternatives: replaces P1 and Super-Silent, keeps the compatible tank.
                d().querySelectorAll('.inquiry-equipment-group').forEach(group => { group.open = true; });
                box('Super-Silent').click(); box('Tank ohne Preis').click();
                check(box('Pumpe P1').checked && box('Super-Silent').checked && box('Tank ohne Preis').checked, 'Single configuration');
                box('Winterpaket').click();
                check(box('Winterpaket').checked && !box('Pumpe P1').checked && !box('Super-Silent').checked && box('Tank ohne Preis').checked && ['Pumpe P2', 'Schallhaube', 'Verdampferheizung'].every(t => box(t).disabled && !box(t).checked)
                  && !shown(notice()) && total() === money(10140) && label().startsWith('Zwischensumme') && shown(option('Standardgehäuse').querySelector('[data-equipment-replaced-by]')), 'Package does not replace the alternatives of its contents');
                box('Pumpe P1').click();
                check(!box('Winterpaket').checked && box('Pumpe P1').checked && !box('Pumpe P2').disabled && !box('Schallhaube').disabled && box('Tank ohne Preis').checked && !shown(notice()), 'Alternative does not replace the package');
                box('Winterpaket').click();
                const choice = hidden();
                check(/^[a-f0-9]{64}:o:[a-f0-9]{16},o:[a-f0-9]{16}$/.test(choice), 'Package choice value: ' + choice);
                // Expired session and back navigation restore the package choice and the met requirement.
                await new Promise(resolve => setTimeout(resolve, 400));
                await fetch('/test/expire', {credentials: 'same-origin'});
                phase = 'expired'; form().requestSubmit();
                await wait(() => step('contact') || (step('ausstattung') && d().querySelector('[data-inquiry-notice]')));
                if(step('ausstattung')) { check(hidden() === choice, 'Package choice not restored after expiry'); form().requestSubmit(); await wait(() => step('contact')); }
                phase = 'back'; d().querySelector('[data-inquiry-back]').click();
                await wait(() => step('ausstattung'));
                check(box('Winterpaket').checked && box('Tank ohne Preis').checked && box('Pumpe P2').disabled && !shown(notice()) && hidden() === choice && total() === money(10140), 'Package choice or met requirement not restored on back navigation');
                check(d().documentElement.scrollWidth <= frame.contentWindow.innerWidth, 'Horizontal overflow');
                result.textContent = 'PASS: required pump with open notice, subtotal and supplier choice, package across alternatives groups, restoration after expiry and back navigation';
              } catch(e) { result.textContent = 'FAIL: ' + e.message; }
            })();
            '''
            for width, ip in [(390, 'required-mobile'), (1280, 'required-desktop')]:
                reset_rate()
                body = required.replace('TARGET', json.dumps('/?ip=' + ip + '&lang=de'))
                (work / 'public-browser.html').write_text('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0}iframe{width:100%;height:860px;border:0}pre{white-space:pre-wrap;margin:0;height:40px;overflow:hidden}</style><pre id="result">PENDING</pre><iframe id="workflow"></iframe><script>' + body + '</script>')
                args = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--user-data-dir=' + str(work / ('chrome-equipment-' + ip)), '--window-size=' + str(width) + ',900', '--virtual-time-budget=40000']
                result = subprocess.run(args + ['--dump-dom', address + '/browser'], capture_output=True, text=True, timeout=120)
                marker = html.unescape(result.stdout.split('<pre id="result">', 1)[-1].split('</pre>', 1)[0])
                print(str(width) + 'px required: ' + marker)
                check(result.returncode == 0 and marker.startswith('PASS:'), 'Required equipment browser workflow failed')
            if shots:
                # The state after choosing the package with a compatible option, for visual review.
                shot = required.replace("const choice = hidden();", "if(SHOT) { result.textContent = 'PASS: shot'; return; } const choice = hidden();")
                for width, ip in [(390, 'required-shot-mobile'), (1280, 'required-shot-desktop')]:
                    reset_rate()
                    (work / 'public-browser.html').write_text('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0}iframe{width:100%;height:2560px;border:0}pre{white-space:pre-wrap;margin:0;height:40px;overflow:hidden}</style><pre id="result">PENDING</pre><iframe id="workflow"></iframe><script>' + shot.replace('TARGET', json.dumps('/?ip=' + ip + '&lang=de')).replace('SHOT', 'true') + '</script>')
                    subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--user-data-dir=' + str(work / ('chrome-equipment-' + ip)), '--window-size=' + str(width) + ',2600', '--virtual-time-budget=40000', '--hide-scrollbars', '--force-device-scale-factor=1', '--screenshot=' + str(shots / ('equipment-package-' + str(width) + '.png')), address + '/browser'], capture_output=True, text=True, timeout=120)
        finally:
            sql("UPDATE itemopt SET configgroup = NULL, excludes = NULL, requires = NULL, recommended = NULL, deliverymode = NULL, includes = NULL WHERE clientid = 500 AND parentid = " + machine)
            sql("UPDATE shopinquiryform SET fields = JSON_REMOVE(fields, '$._settings.selection.equipment.hints[0].require') WHERE id = " + str(int(fixture['formid'])))
        check(state()['hashes']['quote'] == before['hashes']['quote'] and state()['hashes']['quotepos'] == before['hashes']['quotepos'] and state()['hashes']['technicaldataset'] == before['hashes']['technicaldataset'], 'Public equipment flow changed quotes or technical data')
        log.flush()
        check('PHP Warning' not in (work / 'equipment-http.log').read_text() and 'PHP Fatal' not in (work / 'equipment-http.log').read_text(), 'PHP errors in public equipment path')
    except Exception:
        print((work / 'equipment-http.log').read_text()[-4000:])
        raise
    finally:
        server.terminate()
        server.wait(timeout=10)
        for row in original:
            sql('UPDATE item SET deleted = ' + row[1] + ', price = ' + ('NULL' if row[2] == 'NULL' else "'" + row[2] + "'") + ', specialprice = ' + ('NULL' if row[3] == 'NULL' else "'" + row[3] + "'") + ' WHERE id = ' + row[0])
