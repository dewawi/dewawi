"""Public equipment choice of a database product selection through the real Inquiry controller and shops.js (synthetic data).

Run by tests/items/technical-data.py after tests/items/selection-equipment-db.php wrote selection-equipment-public.json.
"""
from pathlib import Path
from html.parser import HTMLParser
import html
import importlib.util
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
        # Confirmation from the stored inquiry: number, model, known subtotal, open prices and next step, each once; nothing internal.
        mails = len((work / 'inquiry-notifications.jsonl').read_text().splitlines())
        latest = sql('SELECT MAX(id) FROM shopinquirydata', True)[0][0]
        titles = sql("SELECT title, IFNULL(shoptitle, '') FROM item WHERE clientid = 500 AND sku = 'ZZZ-SELECTION-00'", True)[0]

        def confirmed(page):
            found = re.search(r'Ihre Anfrage zum (.+?) ist unter der Anfragenummer (\d+) gespeichert\.', page)
            check(found and html.unescape(found.group(1)) in titles and found.group(2) == latest, 'Confirmation misses number or model: ' + page[:600])
            for text in ['Zwischensumme netto der bepreisten Positionen: 9.990,00 EUR', 'Die Preise für Super-Silent ergänzen wir im Angebot.', 'Wir prüfen Ihre Auswahl technisch und kaufmännisch']:
                check(page.count(text) == 1, 'Confirmation misses ' + text)
            for text in ['Ihre Anfrage wurde gespeichert', record['offer_sha256'], 'review_required', 'Telefon:', 'Schallhaube (SH)']:
                check(text not in page, 'Confirmation shows ' + text)
        confirmed(saved['formHtml'])
        if shots:
            (shots / 'confirmation.html').write_text(saved['formHtml'])
        status, page = request('/success')
        check(status == 200, 'Success page unavailable')
        confirmed(page)
        # A repeated submission with the same token shows the same confirmation and stores or sends nothing again.
        reset_rate()
        again = post(dict(tokens, step='contact', email='public-http-equipment@example.test', privacy='1'))
        confirmed(again['formHtml'])
        check('nicht erneut angelegt' in again['formHtml'] and len(state()['inquiries']) == count + 1 and len((work / 'inquiry-notifications.jsonl').read_text().splitlines()) == mails, 'Repeated submission stored or sent again')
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
        # Fixed factory packages (deliverymode factory with contents): chosen as a whole above the groups, recommended first,
        # without preselection; a competing single option does not dissolve the package and names the reason; a deliberate
        # switch shows beforehand what is removed, replaced and kept, keeps compatible options, never turns former contents
        # into chosen single options and reopens the pump question; open prices are named; expiry and back navigation restore.
        sql("UPDATE shopinquiryform SET fields = JSON_SET(fields, '$._settings.selection.equipment.hints[0].require', true) WHERE id = " + str(int(fixture['formid'])))
        sql("UPDATE itemopt SET configgroup = 'Gehäuse' WHERE clientid = 500 AND sku IN ('SG', 'SH', 'SS') AND parentid = " + machine)
        sql("UPDATE itemopt SET configgroup = 'Pumpe' WHERE clientid = 500 AND sku IN ('P1', 'P2') AND parentid = " + machine)
        sql("UPDATE itemopt SET includes = 'VH; P2; SH', deliverymode = 'factory' WHERE clientid = 500 AND sku = 'WP' AND parentid = " + machine)
        sql("INSERT INTO itemopt (parentid, itemid, optsetid, sku, title, price, clientid, ordering, deliverymode, includes, recommended) SELECT parentid, itemid, optsetid, 'PRM', 'Premiumpaket', '-1.0000', clientid, ordering + 1, 'factory', 'P2; SS', 1 FROM itemopt WHERE clientid = 500 AND sku = 'WP' AND parentid = " + machine)
        try:
            factory = r"""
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
              const pkg = title => title === TEXT.individual ? d().querySelector('.inquiry-equipment-unselect') : [...d().querySelectorAll('.inquiry-equipment-package:not(.inquiry-equipment-unselect)')].find(el => el.querySelector('.inquiry-equipment-name').textContent.trim() === title);
              const radio = title => title === TEXT.individual ? pkg(title).querySelector('button') : pkg(title).querySelector('input');
              const unselect = () => shown(pkg(TEXT.individual));
              const note = title => pkg(title).querySelector('[data-equipment-switch-note]');
              const held = title => option(title).querySelector('[data-equipment-held-note]');
              const shown = el => !!el && !el.hidden;
              const text = el => el.textContent.replace(/\s+/g, ' ').trim();
              const notice = () => d().querySelector('[data-equipment-required]');
              const switched = () => d().querySelector('[data-equipment-switched]');
              const openItems = () => d().querySelector('[data-equipment-open-items]');
              const sum = () => text(d().querySelector('[data-equipment-sum]'));
              const label = () => text(d().querySelector('[data-equipment-total-label]'));
              const total = () => text(d().querySelector('[data-equipment-total]'));
              const money = n => new Intl.NumberFormat(LOCALE, {minimumFractionDigits: 2, maximumFractionDigits: 2}).format(n) + ' EUR';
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
                // The itemized choice opens by itself for the open equipment requirement from the earlier answer.
                check(d().querySelector('[data-equipment-itemized]').open && text(d().querySelector('[data-equipment-itemized-title]')) === TEXT.itemized, 'Itemized choice closed or misnamed');
                d().querySelectorAll('.inquiry-equipment-group').forEach(group => { group.open = true; });
                const names = [...d().querySelectorAll('.inquiry-equipment-package .inquiry-equipment-name')].map(text).join('|');
                check(names === 'Premiumpaket|Winterpaket' && !option('Winterpaket') && !option('Premiumpaket'), 'Package order or packages repeated in the groups: ' + names);
                check(!unselect() && !radio('Premiumpaket').checked && !radio('Winterpaket').checked && text(pkg('Premiumpaket')).includes(TEXT.recommended) && !text(pkg('Winterpaket')).includes(TEXT.recommended)
                  && text(pkg('Winterpaket')).includes('+ ' + money(600)) && text(pkg('Premiumpaket')).includes(TEXT.request) && text(pkg('Winterpaket')).includes(TEXT.contains + 'Verdampferheizung, Pumpe P2, Schallhaube')
                  && shown(notice()) && !shown(note('Winterpaket')) && !shown(switched()), 'Initial package choice');
                box('Pumpe P1').click(); box('Fernüberwachung').click();
                check(text(note('Winterpaket')) === TEXT.replaces + ' ' + TEXT.keeps && !shown(note(TEXT.individual)), 'Switch preview: ' + text(note('Winterpaket')));
                radio('Winterpaket').click();
                check(radio('Winterpaket').checked && unselect() && text(d().querySelector('[data-equipment-itemized-title]')) === TEXT.add && !box('Pumpe P1').checked && box('Pumpe P1').disabled && box('Fernüberwachung').checked
                  && ['Pumpe P2', 'Schallhaube', 'Verdampferheizung'].every(t => box(t).disabled && !box(t).checked) && !shown(notice()), 'Package not chosen as a whole');
                check(text(switched()) === TEXT.chosen + ' ' + TEXT.removed('Pumpe P1') + ' ' + TEXT.kept && text(held('Pumpe P1')).startsWith(TEXT.held + 'Pumpe P2') && text(held('Super-Silent')).startsWith(TEXT.held + 'Schallhaube'), 'Switch status or reasons: ' + text(switched()));
                box('Pumpe P1').click(); box('Super-Silent').click();
                check(radio('Winterpaket').checked && !box('Pumpe P1').checked && !box('Super-Silent').checked, 'A competing option dissolved the package');
                check(total() === money(10140) && label().startsWith(TEXT.subtotal) && text(openItems()) === TEXT.open('Fernüberwachung'), 'Known subtotal or named open items: ' + total() + ' ' + text(openItems()));
                check(text(note('Premiumpaket')) === TEXT.drops('Winterpaket (+ ' + money(600) + ')', 'Verdampferheizung, Pumpe P2, Schallhaube') + ' ' + TEXT.keeps, 'Package switch preview: ' + text(note('Premiumpaket')));
                radio('Premiumpaket').click();
                check(radio('Premiumpaket').checked && !radio('Winterpaket').checked && box('Fernüberwachung').checked && !box('Verdampferheizung').checked && !box('Verdampferheizung').disabled && !box('Schallhaube').checked && box('Schallhaube').disabled
                  && sum() === TEXT.equipmentOpen && total() === money(9540) && text(openItems()) === TEXT.open('Premiumpaket, Fernüberwachung'), 'Second package: former contents chosen or equipment priced at 0: ' + sum());
                check(text(note(TEXT.individual)) === TEXT.drops('Premiumpaket (' + TEXT.request + ')', 'Pumpe P2, Super-Silent') + ' ' + TEXT.keeps, 'Individual switch preview: ' + text(note(TEXT.individual)));
                radio(TEXT.individual).click();
                check(!radio('Premiumpaket').checked && !unselect() && d().activeElement === switched() && !box('Pumpe P2').checked && !box('Pumpe P2').disabled && !box('Super-Silent').checked && box('Fernüberwachung').checked && shown(notice()) && text(switched()) === TEXT.individualChosen + ' ' + TEXT.removed('Premiumpaket (' + TEXT.request + ') ' + TEXT.with + ' Pumpe P2, Super-Silent') + ' ' + TEXT.kept,
                  'Switch to the individual configuration: ' + JSON.stringify([radio('Premiumpaket').checked, box('Pumpe P2').checked, box('Pumpe P2').disabled, box('Super-Silent').checked, box('Fernüberwachung').checked, shown(notice()), text(switched())]));
                box('Pumpe P1').click();
                check(text(note('Premiumpaket')) === TEXT.replaces + ' ' + TEXT.keeps && !shown(notice()), 'Switching back does not show the replacement');
                radio('Premiumpaket').click();
                const choice = hidden();
                check(/^[a-f0-9]{64}:o:[a-f0-9]{16},o:[a-f0-9]{16}$/.test(choice) && !box('Pumpe P1').checked, 'Package choice value: ' + choice);
                check(d().documentElement.scrollWidth <= frame.contentWindow.innerWidth, 'Horizontal overflow');
                if(SHOT) { result.textContent = 'PASS: shot'; return; }
                await new Promise(resolve => setTimeout(resolve, 400));
                await fetch('/test/expire', {credentials: 'same-origin'});
                phase = 'expired'; form().requestSubmit();
                await wait(() => step('contact') || (step('ausstattung') && d().querySelector('[data-inquiry-notice]')));
                if(step('ausstattung')) { check(hidden() === choice, 'Package choice not restored after expiry'); form().requestSubmit(); await wait(() => step('contact')); }
                phase = 'back'; d().querySelector('[data-inquiry-back]').click();
                await wait(() => step('ausstattung'));
                check(radio('Premiumpaket').checked && unselect() && box('Fernüberwachung').checked && box('Pumpe P1').disabled && hidden() === choice, 'Package choice not restored on back navigation');
                result.textContent = 'PASS: factory packages first without preselection, kept against competing options with reasons, switch preview and confirmation, deselection, open prices named, restoration';
              } catch(e) { result.textContent = 'FAIL: ' + e.message; }
            })();
            """
            words = {'de': {'individual': 'Paket abwählen', 'itemized': 'Individuell konfigurieren', 'add': 'Zubehör und Service ergänzen', 'recommended': 'Empfohlen', 'request': 'Auf Anfrage', 'contains': 'Enthält: ', 'replaces': 'Ersetzt Ihre Auswahl: Pumpe P1.', 'keeps': 'Bleibt gewählt: Fernüberwachung.',
                         'chosen': 'Paket Winterpaket gewählt.', 'held': 'Das Paket Winterpaket enthält bereits ', 'subtotal': 'Zwischensumme', 'equipmentOpen': 'Ausstattung auf Anfrage', 'individualChosen': 'Paket abgewählt.', 'kept': 'Weiterhin gewählt: Fernüberwachung.', 'with': 'mit',
                         'removed': 'Entfernt: %s.', 'open': 'Nicht im Betrag enthalten: %s.', 'drops': 'Beim Wechsel entfällt: %s mit %s.'},
                     'en': {'individual': 'Deselect package', 'itemized': 'Configure individually', 'add': 'Add accessories and service', 'recommended': 'Recommended', 'request': 'On request', 'contains': 'Includes: ', 'replaces': 'Replaces your choice: Pumpe P1.', 'keeps': 'Stays chosen: Fernüberwachung.',
                         'chosen': 'Package Winterpaket chosen.', 'held': 'The package Winterpaket already includes ', 'subtotal': 'Subtotal', 'equipmentOpen': 'Equipment on request', 'individualChosen': 'Package deselected.', 'kept': 'Still chosen: Fernüberwachung.', 'with': 'with',
                         'removed': 'Removed: %s.', 'open': 'Not included in the amount: %s.', 'drops': 'Switching removes: %s with %s.'}}
            for width, ip, lang in [(390, 'factory-mobile', 'de'), (1280, 'factory-desktop', 'de'), (1280, 'factory-desktop-en', 'en')]:
                w = words[lang]
                texts = 'Object.assign(' + json.dumps({k: v for k, v in w.items() if k not in ['open', 'drops', 'removed']}) + ', {open: s => ' + json.dumps(w['open']) + '.replace("%s", s), removed: s => ' + json.dumps(w['removed']) + '.replace("%s", s), drops: (a, b) => ' + json.dumps(w['drops']) + '.replace("%s", a).replace("%s", b)})'
                for shot in ([False, True] if shots and lang == 'de' else [False]):
                    reset_rate()
                    body = factory.replace('TARGET', json.dumps('/?ip=' + ip + str(shot) + '&lang=' + lang)).replace('LOCALE', json.dumps('de-DE' if lang == 'de' else 'en-US')).replace('TEXT', texts).replace('SHOT', json.dumps(shot))
                    height = 2600 if shot else 900
                    (work / 'public-browser.html').write_text('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0}iframe{width:100%;height:' + str(height - 40) + 'px;border:0}pre{white-space:pre-wrap;margin:0;height:40px;overflow:hidden}</style><pre id="result">PENDING</pre><iframe id="workflow"></iframe><script>' + body + '</script>')
                    args = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--user-data-dir=' + str(work / ('chrome-equipment-' + ip + str(shot))), '--window-size=' + str(width) + ',' + str(height), '--virtual-time-budget=40000']
                    if shot:
                        subprocess.run(args + ['--hide-scrollbars', '--force-device-scale-factor=1', '--screenshot=' + str(shots / ('equipment-factory-' + str(width) + '.png')), address + '/browser'], capture_output=True, text=True, timeout=120)
                        continue
                    result = subprocess.run(args + ['--dump-dom', address + '/browser'], capture_output=True, text=True, timeout=120)
                    marker = html.unescape(result.stdout.split('<pre id="result">', 1)[-1].split('</pre>', 1)[0])
                    print(str(width) + 'px factory ' + lang + ': ' + marker)
                    check(result.returncode == 0 and marker.startswith('PASS:'), 'Factory package browser workflow failed')
            # Keyboard: the package choice is reached with Tab and chosen with Space (trusted key events through chromedriver).
            spec = importlib.util.spec_from_file_location('equipment_webdriver', root / 'tests/site/accessibility-http.py')
            webdriver = importlib.util.module_from_spec(spec)
            spec.loader.exec_module(webdriver)
            reset_rate()
            browser = webdriver.WebDriver()
            try:
                browser.navigate(address + '/?ip=factory-keyboard&lang=de')
                browser.wait("return !!window.jQuery && document.querySelector('#inquiry-form').getAttribute('data-current-step') === 'requirements'", 10)
                browser.execute("['water','ambient','load'].forEach((n,i) => document.querySelector('[name=' + n + ']').value = ['7','35','100'][i]); document.querySelector('[name=pumpe]').value = 'ja'; document.querySelector('#inquiry-form').requestSubmit();")
                browser.wait("return document.querySelector('#inquiry-form').getAttribute('data-current-step') === 'modell'", 20)
                browser.execute("document.querySelector('.select-catalog-suggestion[data-sku=\"ZZZ-SELECTION-00\"]').click(); document.querySelector('#inquiry-form').requestSubmit();")
                browser.wait("return document.querySelector('#inquiry-form').getAttribute('data-current-step') === 'ausstattung'", 20)
                browser.execute("document.querySelector('.inquiry-equipment-packages-title').scrollIntoView(); document.querySelector('[data-equipment-fixed]').focus();")
                focused = lambda: browser.execute("const a = document.activeElement; return a && a.type === 'radio' ? a.closest('.inquiry-equipment-package').querySelector('.inquiry-equipment-name').textContent.trim() : ''")
                for _ in range(4):
                    if focused() == 'Winterpaket':
                        break
                    browser.keys('tab')
                check(focused() == 'Winterpaket', 'Tab did not reach the second package')
                browser.keys('space')
                browser.wait("return document.activeElement.checked && !document.querySelector('.inquiry-equipment-unselect').hidden && document.querySelector('.inquiry-equipment-unselect [data-equipment-switch-note]').textContent.includes('Winterpaket')", 5)
                # "Deselect package" is the next stop after the packages and works with Space.
                for _ in range(4):
                    if browser.execute("return document.activeElement.id === 'equipment-individual'"):
                        break
                    browser.keys('tab')
                browser.keys('space')
                browser.wait("return document.querySelector('.inquiry-equipment-unselect').hidden && !document.querySelector('[data-equipment-fixed]:checked') && document.activeElement.hasAttribute('data-equipment-switched')", 5)
                browser.shift_tab()
                check(browser.execute("return document.activeElement !== document.body"), 'Shift+Tab lost the focus')
                print('PASS: factory package keyboard choice and deselection with Tab, Shift+Tab and Space')
            finally:
                browser.close()
            # Model and equipment in one step: the same form in three steps. The equipment of a chosen model is loaded below the
            # models without completing the step; "next" leads to the contact details with a short review of the choice.
            formid = str(int(fixture['formid']))
            four = bytes.fromhex(sql('SELECT HEX(fields) FROM shopinquiryform WHERE id = ' + formid, True)[0][0])
            three = json.loads(four)
            three = {'requirements': three['requirements'], 'auswahl': three['modell'] + [f for f in three['ausstattung'] if f['name'] == 'ausstattung'],
                     'contact': [f for f in three['ausstattung'] if f['name'] == 'hinweis'] + three['contact'], '_settings': three['_settings']}
            three['_settings']['selection']['equipment']['step'] = 'auswahl'
            sql("UPDATE shopinquiryform SET fields = UNHEX('" + json.dumps(three, ensure_ascii=False).encode().hex() + "') WHERE id = " + formid)
            try:
                client = new_client()
                reset_rate()
                status, page = request('/')
                check(status == 200 and 'Schritt 1 von 3' in page and 'Passende Modelle anzeigen' in page, 'Step indicator or model button missing')
                tokens = {key: Page(page).values[key] for key in ['csrf_token', 'inquiry_token']}
                count = len(state()['inquiries'])
                check(request('/', dict(tokens, step='auswahl', refresh='equipment', bergcold_choice='1', ausstattung=''))[0] == 400, 'Equipment loaded before the operating data')
                models = post(dict(tokens, step='requirements', water='7', ambient='35', load='100', pumpe='ja'))['formHtml']
                choices = Page(models).choices
                check('Schritt 2 von 3' in models and 'data-inquiry-equipment-slot' in models and '<section class="inquiry-equipment"' not in models and 'Weiter zu den Kontaktdaten' in models and 'data-inquiry-chosen' in models, 'Combined step without slot or with equipment before a model')
                for bad in [dict(step='requirements', refresh='equipment'), dict(step='auswahl', refresh='other'), dict(step='auswahl', refresh='equipment', back='1'), dict(step='contact', refresh='equipment')]:
                    check(request('/', dict(tokens, bergcold_choice=choices['ZZZ-SELECTION-00'], sku='', ausstattung='', **bad))[0] == 400, 'Misplaced equipment refresh accepted: ' + json.dumps(bad))
                loaded = post(dict(tokens, step='auswahl', refresh='equipment', bergcold_choice=choices['ZZZ-SELECTION-00'], sku='', ausstattung=''))
                equipment = loaded['equipmentHtml']
                check(loaded['status'] == 'ok' and 'formHtml' not in loaded and '<section class="inquiry-equipment"' in equipment and 'Premiumpaket' in equipment and 'csrf_token' not in equipment and ' checked' not in equipment.split('inquiry-equipment-itemized')[0], 'Equipment of the chosen model not loaded or preselected')
                # Loading completed, stored or sent nothing: the contact step is still out of order.
                check(request('/', dict(tokens, step='contact', email='public-http-combined@example.test', privacy='1', hinweis=''))[0] == 400 and len(state()['inquiries']) == count, 'Equipment preview completed the step')
                forged = post(dict(tokens, step='auswahl', refresh='equipment', bergcold_choice='999999', sku='', ausstattung=''), 409)
                check('select-catalog-suggestion' in forged['formHtml'] and 'geändert' in forged['message'], 'Unknown model not refused with the current results')
                check(post(dict(tokens, step='auswahl', refresh='equipment', bergcold_choice='', sku='', ausstattung=''))['equipmentHtml'] == '', 'Equipment without a model')
                # Machine change: the earlier choice is posted along; still offered options stay chosen, dropped ones are named.
                moved = post(dict(tokens, step='auswahl', refresh='equipment', bergcold_choice=choices['ZZZ-SELECTION-01'], sku='', ausstattung=value(equipment, ['Schallhaube', 'Pumpe P1'])))['equipmentHtml']
                check('nicht mehr verfügbar' in moved and 'checked' in str(Page(moved).labels['Pumpe P1']), 'Machine change lost or kept equipment')
                chosen = value(equipment, ['Premiumpaket', 'Fernüberwachung'])
                check(post(dict(tokens, step='auswahl', bergcold_choice=choices['ZZZ-SELECTION-00'], sku='', ausstattung='forged'), 409)['formHtml'].count('<section class="inquiry-equipment"') == 1, 'Changed equipment not reviewed in the combined step')
                contact = post(dict(tokens, step='auswahl', bergcold_choice=choices['ZZZ-SELECTION-00'], sku='', ausstattung=chosen))['formHtml']
                check('Schritt 3 von 3' in contact and 'inquiry-review' in contact and 'Premiumpaket, Fernüberwachung' in contact and 'select-catalog-suggestion' not in contact and '<section class="inquiry-equipment"' not in contact
                      and 'name="hinweis"' in contact and 'Anfrage senden' in contact and 'Modell oder Ausstattung ändern' in contact, 'Contact step without review')
                back = post(dict(tokens, step='contact', email='public-http-combined@example.test', privacy='', hinweis='Dach', back='1'))['formHtml']
                check(Page(back).section.get('data-equipment-value') == chosen and back.count('<section class="inquiry-equipment"') == 1, 'Back lost model or equipment')
                contact = post(dict(tokens, step='auswahl', bergcold_choice=choices['ZZZ-SELECTION-00'], sku='', ausstattung=chosen))['formHtml']
                check('public-http-combined@example.test' in contact and '>Dach<' in contact, 'Contact entries lost')
                reset_rate()
                check('gespeichert' in post(dict(tokens, step='contact', email='public-http-combined@example.test', privacy='1', hinweis='Dach'))['formHtml'], 'Combined inquiry not stored')
                inquiry = state()['inquiries'][-1]
                check([e['code'] for e in inquiry['_selection']['bergcold_public']['equipment']['selected'] if e['status'] != 'package'] == ['PRM', 'FM'] and 'ausstattung' not in inquiry and inquiry['hinweis'] == 'Dach' and len(state()['inquiries']) == count + 1,
                      'Stored combined inquiry: ' + json.dumps(inquiry['_selection']['bergcold_public']['equipment']['selected']))
                # Without a model the step stores no model-bound equipment, even with an earlier choice in the field.
                client = new_client()
                reset_rate()
                status, page = request('/')
                tokens = {key: Page(page).values[key] for key in ['csrf_token', 'inquiry_token']}
                post(dict(tokens, step='requirements', water='7', ambient='35', load='100', pumpe='ja'))
                contact = post(dict(tokens, step='auswahl', bergcold_choice='', sku='', ausstattung=chosen))['formHtml']
                check('Sie haben kein Modell gewählt' in contact and 'Premiumpaket' not in contact, 'Contact step without model shows equipment')
                reset_rate()
                post(dict(tokens, step='contact', email='public-http-combined-manual@example.test', privacy='1', hinweis=''))
                inquiry = state()['inquiries'][-1]
                check(inquiry['_selection']['selected'] is None and 'equipment' not in json.dumps(inquiry['_selection']), 'Inquiry without model stored equipment')
                print('PASS: combined model and equipment step over HTTP: bounded refresh without storing, misplaced and unknown refreshes refused, machine change, review, back navigation, storage, inquiry without model')

                combined = r"""
                (async function() {
                  const frame = document.getElementById('workflow'), result = document.getElementById('result');
                  function check(ok, message) { if(!ok) throw Error(message); }
                  let phase = 'load';
                  function wait(test) { return new Promise((resolve, reject) => {
                    let n = 0; const timer = setInterval(() => { let ok = false; try { ok = test(); } catch(e) {} if(ok) { clearInterval(timer); resolve(); } else if(++n > 300) { clearInterval(timer); reject(Error('Timeout at ' + phase + ' / ' + diagnose())); } }, 50);
                  }); }
                  const diagnose = () => { try { const f = d().querySelector('#inquiry-form'); return (f ? f.getAttribute('data-current-step') : 'no form') + ' / ' + text(d().querySelector('[data-inquiry-notice], .alert')) + ' / ' + (w().sessionStorage.getItem(draftKey()) || '').slice(0, 900); } catch(e) { return String(e); } };
                  const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
                  const d = () => frame.contentDocument, w = () => frame.contentWindow;
                  const form = () => d().querySelector('#inquiry-form');
                  const step = name => form() && form().getAttribute('data-current-step') === name;
                  const text = el => el ? el.textContent.replace(/\s+/g, ' ').trim() : '';
                  const shown = el => !!el && !el.hidden && el.getClientRects().length > 0;
                  const next = () => form().querySelector('[name=next]');
                  const named = name => form().querySelector('[name="' + name + '"]');
                  const privacy = () => form().querySelector('[name=privacy][type=checkbox]');
                  const model = sku => d().querySelector('.select-catalog-suggestion[data-sku="' + sku + '"]');
                  const section = () => d().querySelector('[data-inquiry-equipment-slot] .inquiry-equipment');
                  const heading = () => d().querySelector('[data-equipment-heading]');
                  const indicator = () => text(d().querySelector('.inquiry-step-indicator'));
                  const pkg = title => [...d().querySelectorAll('.inquiry-equipment-package:not(.inquiry-equipment-unselect)')].find(el => text(el.querySelector('.inquiry-equipment-name')) === title).querySelector('input');
                  const box = title => [...d().querySelectorAll('.inquiry-equipment-option')].find(li => text(li.querySelector('.inquiry-equipment-name')) === title).querySelector('input');
                  const fits = () => d().documentElement.scrollWidth <= w().innerWidth;
                  const draftKey = () => 'dewawi-inquiry:' + w().location.pathname + w().location.search;
                  const plans = [];
                  // Delayed or failing equipment answers (the request itself is the regular one).
                  function control() {
                    const $ = w().jQuery, original = $.ajax;
                    $.ajax = function(options) {
                      const plan = String(options.data || '').includes('refresh=equipment') ? (plans.shift() || {}) : {};
                      const deferred = $.Deferred();
                      setTimeout(() => original.call($, plan.fail ? Object.assign({}, options, {url: '/missing'}) : options).then(deferred.resolve, deferred.reject), plan.delay || 0);
                      return deferred.promise();
                    };
                  }
                  async function choose(sku) {
                    if(shown(d().querySelector('[data-inquiry-chosen]'))) d().querySelector('[data-inquiry-change-model]').click();
                    model(sku).click();
                    await wait(() => section() && !w().jQuery(form()).data('equipment-loading'));
                  }
                  async function configure() {
                    const itemized = d().querySelector('[data-equipment-itemized]');
                    if(!itemized.open) itemized.querySelector('summary').click();
                    pkg('Premiumpaket').click(); box('Fernüberwachung').click();
                  }
                  async function models() {
                    await new Promise(resolve => { frame.onload = resolve; frame.src = TARGET; });
                    await wait(() => w().jQuery && step('requirements'));
                    phase = 'operating data';
                    check(indicator() === TEXT.step(1) && text(next()) === TEXT.showModels && !d().querySelector('[data-inquiry-back]'), 'Step 1: ' + indicator() + ' / ' + text(next()));
                    ['water', 'ambient', 'load'].forEach((name, i) => named(name).value = ['7', '35', '100'][i]);
                    named('pumpe').value = 'nein';
                    check(fits(), 'Horizontal overflow in step 1');
                    if(STOP === 'step1') return false;
                    form().requestSubmit();
                    await wait(() => step('auswahl'));
                    control();
                    return true;
                  }
                  try {
                    if(!await models()) { result.textContent = 'PASS: shot'; return; }
                    phase = 'models';
                    check(indicator() === TEXT.step(2) && text(next()) === TEXT.contact && !section() && !shown(d().querySelector('[data-inquiry-chosen]')) && fits(), 'Models step: ' + indicator() + ' / ' + text(next()));
                    if(MODE === 'draft') {
                      // A draft of the earlier four-step form: matching fields are filled, its third page never becomes the contact page.
                      await choose('ZZZ-SELECTION-00'); await configure();
                      const item = named('bergcold_choice').value, equipment = named('ausstattung').value;
                      const first = JSON.parse(w().sessionStorage.getItem(draftKey())).steps.requirements;
                      w().sessionStorage.setItem(draftKey(), JSON.stringify({version: 1, saved: Date.now(), order: ['requirements', 'modell', 'ausstattung'], current: 'contact', token: '', steps: {requirements: first,
                        modell: {fields: ['bergcold_choice', 'sku'], values: {}, checks: {}, choices: {bergcold_choice: item}},
                        ausstattung: {fields: ['ausstattung', 'hinweis'], values: {hinweis: 'Dach'}, checks: {}, choices: {ausstattung: equipment}},
                        contact: {fields: ['email', 'privacy'], values: {email: 'old-draft@example.test'}, checks: {'privacy\u00001': {checked: true, label: 'x'}}, choices: {}}}}));
                      await new Promise(resolve => { frame.onload = resolve; frame.src = TARGET; });
                      await wait(() => w().jQuery && shown(d().querySelector('[data-inquiry-resume]')));
                      d().querySelector('[data-inquiry-resume-continue]').click();
                      phase = 'old draft';
                      await wait(() => step('auswahl') && section() && w().eval('inquiryResuming') === false);
                      await sleep(500);
                      check(step('auswahl') && named('bergcold_choice').value === item && pkg('Premiumpaket').checked && box('Fernüberwachung').checked && named('ausstattung').value === equipment && !named('email'),
                        'Old draft: ' + JSON.stringify([form().getAttribute('data-current-step'), named('bergcold_choice').value === item, named('ausstattung').value === equipment]));
                      form().requestSubmit();
                      await wait(() => step('contact'));
                      check(named('email').value === '' && !privacy().checked && named('hinweis').value === '', 'Old draft page submitted as the contact page');
                      result.textContent = 'PASS: old four-step draft filled by field identity, never sent as the contact page';
                      return;
                    }
                    // A -> B -> A with delayed answers: only the last choice counts and "next" waits for it.
                    plans.push({delay: 900}, {delay: 400}, {delay: 0});
                    model('ZZZ-SELECTION-00').click();
                    check(next().disabled && named('ausstattung').value === '' && shown(d().querySelector('.inquiry-equipment-loading')), 'Loading state');
                    form().requestSubmit();
                    d().querySelector('[data-inquiry-change-model]').click(); model('ZZZ-SELECTION-01').click();
                    d().querySelector('[data-inquiry-change-model]').click(); model('ZZZ-SELECTION-00').click();
                    await wait(() => section());
                    await sleep(1300);
                    const title = model('ZZZ-SELECTION-00').getAttribute('data-title'), chosen = d().querySelector('[data-inquiry-chosen]');
                    check(step('auswahl') && text(heading()).includes(title) && !next().disabled && named('ausstattung').value.startsWith(section().getAttribute('data-equipment-digest') + ':') && named('bergcold_choice').value === model('ZZZ-SELECTION-00').getAttribute('data-itemid'),
                      'Stale answer shown or step left: ' + text(heading()));
                    check(shown(chosen) && text(chosen).includes(title) && text(chosen).includes('EUR') && !shown(d().querySelector('[data-inquiry-models]')) && d().activeElement === heading(), 'Chosen model or focus');
                    const top = heading().getBoundingClientRect().top;
                    check(top >= -1 && top < w().innerHeight, 'Loaded equipment not scrolled into view: ' + top);
                    // Nothing paid is preselected; the itemized choice starts collapsed and opening it changes nothing.
                    const itemized = d().querySelector('[data-equipment-itemized]'), total = () => text(d().querySelector('[data-equipment-total]'));
                    check(![...d().querySelectorAll('[data-equipment-option], [data-equipment-group]')].some(input => input.checked) && !shown(d().querySelector('.inquiry-equipment-unselect')) && !itemized.open && text(itemized.querySelector('summary')) === TEXT.itemized, 'Preselection or open itemized choice');
                    const before = [total(), named('ausstattung').value];
                    itemized.querySelector('summary').click();
                    check(itemized.open && total() === before[0] && named('ausstattung').value === before[1], 'Opening the itemized choice changed the choice');
                    await configure();
                    check(shown(d().querySelector('.inquiry-equipment-unselect')) && text(itemized.querySelector('summary')) === TEXT.add && box('Fernüberwachung').checked, 'Accessories not reachable with a package');
                    // The same model again keeps the loaded equipment.
                    const kept = section(), choice = named('ausstattung').value;
                    d().querySelector('[data-inquiry-change-model]').click();
                    check(shown(d().querySelector('[data-inquiry-models]')) && d().activeElement === d().querySelector('[data-inquiry-models-title]'), 'Models not shown again');
                    model('ZZZ-SELECTION-00').click();
                    await sleep(150);
                    check(section() === kept && named('ausstattung').value === choice, 'Same model reloaded the equipment');
                    // A failed answer offers a retry; "next" waits.
                    phase = 'retry';
                    plans.push({fail: true});
                    d().querySelector('[data-inquiry-change-model]').click(); model('ZZZ-SELECTION-01').click();
                    await wait(() => d().querySelector('[data-equipment-error]'));
                    check(next().disabled && named('ausstattung').value === '' && d().activeElement === d().querySelector('[data-equipment-error]'), 'Failed loading without retry');
                    form().requestSubmit();
                    await sleep(200);
                    check(step('auswahl'), 'Step left without equipment');
                    d().querySelector('[data-equipment-retry]').click();
                    await wait(() => section() && !next().disabled);
                    check(text(section()).includes('Premiumpaket') && d().querySelector('.inquiry-equipment .alert-info[role=status]'), 'Dropped wishes not named after the machine change');
                    // Without a model: the equipment disappears; a later model starts without the earlier wishes.
                    d().querySelector('[data-inquiry-change-model]').click(); d().querySelector('.clear-catalog-suggestion').click();
                    check(!section() && named('ausstattung').value === '' && named('bergcold_choice').value === '' && !next().disabled && !shown(d().querySelector('[data-inquiry-chosen]')), 'Model not removed');
                    await choose('ZZZ-SELECTION-00');
                    check(!pkg('Premiumpaket').checked, 'Wishes kept after removing the model');
                    await configure();
                    const final = named('ausstattung').value;
                    check(fits(), 'Horizontal overflow in step 2');
                    if(STOP === 'step2') { result.textContent = 'PASS: shot'; return; }
                    phase = 'contact';
                    form().requestSubmit();
                    await wait(() => step('contact'));
                    const review = d().querySelector('.inquiry-review');
                    check(indicator() === TEXT.step(3) && text(review).includes('Premiumpaket') && text(review).includes('Fernüberwachung') && text(next()) === TEXT.send && !d().querySelector('.select-catalog-suggestion') && fits(), 'Contact step review: ' + text(review));
                    named('email').value = EMAIL; named('hinweis').value = 'Dach'; privacy().checked = true;
                    if(STOP === 'step3') { result.textContent = 'PASS: shot'; return; }
                    review.querySelector('[data-inquiry-back]').click();
                    await wait(() => step('auswahl') && section());
                    check(named('ausstattung').value === final && pkg('Premiumpaket').checked && shown(d().querySelector('[data-inquiry-chosen]')), 'Back lost the equipment');
                    form().requestSubmit();
                    await wait(() => step('contact'));
                    check(named('email').value === EMAIL && named('hinweis').value === 'Dach', 'Contact entries lost');
                    privacy().checked = true;
                    if(MODE === 'resume') {
                      // Session expiry before sending: the steps are restored (model, then equipment) and sent once.
                      await sleep(400);
                      await fetch('/test/expire', {credentials: 'same-origin'});
                      phase = 'expired'; form().requestSubmit();
                      // Restoring never sends: the steps are replayed and the contact page waits for the visitor.
                      await wait(() => step('contact') && d().querySelector('[data-inquiry-notice]') && w().eval('inquiryResuming') === false);
                      check(named('email').value === EMAIL && privacy().checked && named('hinweis').value === 'Dach' && text(d().querySelector('.inquiry-review')).includes('Premiumpaket'), 'Contact page not restored after expiry');
                      form().requestSubmit();
                    } else {
                      next().click(); next().click(); form().requestSubmit();
                    }
                    await wait(() => !form());
                    result.textContent = 'PASS: ' + MODE + ': delayed answers, chosen model, collapsed itemized choice, package and accessories, same model, retry, machine change, model removal, review, back navigation, single submission';
                  } catch(e) { result.textContent = 'FAIL: ' + e.message; }
                })();
                """
                words = {'de': {'showModels': 'Passende Modelle anzeigen', 'contact': 'Weiter zu den Kontaktdaten', 'send': 'Anfrage senden', 'itemized': 'Individuell konfigurieren', 'add': 'Zubehör und Service ergänzen', 'step': 'Schritt %s von 3'},
                         'en': {'showModels': 'Show matching models', 'contact': 'Continue to contact details', 'send': 'Send inquiry', 'itemized': 'Configure individually', 'add': 'Add accessories and service', 'step': 'Step %s of 3'}}
                runs = [(1280, 'de', 'resume', ''), (390, 'de', 'double', ''), (768, 'en', 'double', ''), (768, 'de', 'draft', '')]
                if shots:
                    runs += [(width, 'de', 'shot', stop) for width in [390, 1280] for stop in ['step1', 'step2', 'step3']]
                for width, lang, mode, stop in runs:
                    reset_rate()
                    count = len(state()['inquiries'])
                    ip = 'combined-' + mode + str(width) + lang + stop
                    texts = 'Object.assign(' + json.dumps({k: v for k, v in words[lang].items() if k != 'step'}) + ', {step: n => ' + json.dumps(words[lang]['step']) + '.replace("%s", n)})'
                    body = combined.replace('TARGET', json.dumps('/?ip=' + ip + '&lang=' + lang + '&styles=shop')).replace('TEXT', texts).replace('MODE', json.dumps(mode)).replace('STOP', json.dumps(stop)).replace('EMAIL', json.dumps('public-http-combined-' + ip + '@example.test'))
                    height = 2400 if stop else 860
                    (work / 'public-browser.html').write_text('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0}iframe{width:100%;height:' + str(height - 40) + 'px;border:0}pre{white-space:pre-wrap;margin:0;height:40px;overflow:hidden}</style><pre id="result">PENDING</pre><iframe id="workflow"></iframe><script>' + body + '</script>')
                    args = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--user-data-dir=' + str(work / ('chrome-combined-' + ip)), '--window-size=' + str(width) + ',' + str(height), '--virtual-time-budget=60000']
                    if stop:
                        subprocess.run(args + ['--hide-scrollbars', '--force-device-scale-factor=1', '--screenshot=' + str(shots / ('combined-' + stop + '-' + str(width) + '.png')), address + '/browser'], capture_output=True, text=True, timeout=180)
                        continue
                    result = subprocess.run(args + ['--dump-dom', address + '/browser'], capture_output=True, text=True, timeout=180)
                    marker = html.unescape(result.stdout.split('<pre id="result">', 1)[-1].split('</pre>', 1)[0])
                    print(str(width) + 'px combined ' + lang + ' ' + mode + ': ' + marker)
                    check(result.returncode == 0 and marker.startswith('PASS:'), 'Combined step browser workflow failed')
                    stored = state()['inquiries']
                    if mode == 'draft':
                        check(len(stored) == count, 'Old draft sent an inquiry')
                    else:
                        check(len(stored) == count + 1 and stored[-1]['email'] == 'public-http-combined-' + ip + '@example.test' and [e['code'] for e in stored[-1]['_selection']['bergcold_public']['equipment']['selected'] if e['status'] != 'package'] == ['PRM', 'FM'], 'Combined browser inquiry not stored exactly once')
            finally:
                sql("UPDATE shopinquiryform SET fields = UNHEX('" + four.hex() + "') WHERE id = " + formid)
            # The converted copy of the earlier four-step cooling form, as stored by the administration (tests/items/inquiry-form-
            # admin-db.php): operating data in the shop grid, models with their equipment, contact details with the review.
            conversion = json.loads((work / 'inquiry-form-conversion.json').read_text())
            check(str(conversion['formid']) == formid, 'Conversion fixture of another form')
            texts_before = sql('SELECT HEX(IFNULL(title, "")), HEX(IFNULL(description, "")) FROM shopinquiryform WHERE id = ' + formid, True)[0]
            sql("UPDATE shopinquiryform SET fields = UNHEX('" + conversion['after'].encode().hex() + "'), title = UNHEX('" + conversion['title'].encode().hex() + "'), description = UNHEX('" + conversion['description'].encode().hex() + "') WHERE id = " + formid)
            try:
                after = json.loads(conversion['after'])
                inputs = [after['_settings']['selection'][key] for key in ['water_field', 'ambient_field', 'capacity_field']]
                client = new_client()
                reset_rate()
                status, page = request('/')
                check(status == 200 and 'Schritt 1 von 3' in page and page.count('Kaltwassersatz auslegen und anfragen') >= 1 and page.count('Anschließend wählen Sie ein Modell') == 1
                      and 'name="pumpe"' not in page and 'name="geraeuschreduktion"' not in page and 'dw-field--col-6' in page and 'dw-field--col-4' in page, 'Converted first step')
                converted = r'''
                (async function() {
                  const frame = document.getElementById('workflow'), result = document.getElementById('result');
                  function check(ok, message) { if(!ok) throw Error(message); }
                  let phase = 'load';
                  function wait(test) { return new Promise((resolve, reject) => {
                    let n = 0; const timer = setInterval(() => { let ok = false; try { ok = test(); } catch(e) {} if(ok) { clearInterval(timer); resolve(); } else if(++n > 300) { clearInterval(timer); reject(Error('Timeout at ' + phase + ' / ' + diagnose())); } }, 50);
                  }); }
                  const d = () => frame.contentDocument, w = () => frame.contentWindow;
                  const form = () => d().querySelector('#inquiry-form');
                  const step = name => form() && form().getAttribute('data-current-step') === name;
                  const text = el => el ? el.textContent.replace(/\s+/g, ' ').trim() : '';
                  const shown = el => !!el && !el.hidden && el.getClientRects().length > 0;
                  const next = () => form().querySelector('[name=next]');
                  const named = name => form().querySelector('[name="' + name + '"]:not([type=hidden])');
                  const indicator = () => text(d().querySelector('.inquiry-step-indicator'));
                  const fits = () => d().documentElement.scrollWidth <= w().innerWidth;
                  const box = name => named(name).closest('.dw-field').getBoundingClientRect();
                  const beside = (a, b) => Math.abs(box(a).top - box(b).top) < 2 && box(b).left >= box(a).right - 1;
                  const below = (a, b) => box(b).top >= box(a).bottom - 1;
                  const layout = () => JSON.stringify(['einsatzbereich', 'medium', 'glykol_typ', 'glykol_anteil'].concat(INPUTS).map(name => [name, Math.round(box(name).left), Math.round(box(name).top)]));
                  const diagnose = () => { try { return form().getAttribute('data-current-step') + ' ' + ['medium', 'glykol_typ', 'glykol_anteil'].map(name => { const el = form().querySelector('[name="' + name + '"]'); return name + '=' + (el ? el.tagName + ':' + el.value + ':' + el.disabled + ':' + (el.closest('.dw-field') || el).outerHTML.slice(0, 160) : 'missing'); }).join(' | '); } catch(e) { return String(e); } };
                  const set = (name, value) => { const el = named(name); el.value = value; el.dispatchEvent(new Event('change', {bubbles: true})); };
                  try {
                    await new Promise(resolve => { frame.onload = resolve; frame.src = TARGET; });
                    await wait(() => w().jQuery && step('1'));
                    phase = 'operating data';
                    check(indicator() === TEXT.step(1) && text(next()) === TEXT.showModels && d().body.textContent.split('Anschließend wählen Sie ein Modell').length === 2, 'Step 1: ' + indicator());
                    check(!form().querySelector('[name=pumpe], [name=geraeuschreduktion]'), 'Preliminary questions still asked');
                    set('einsatzbereich', '0'); set('medium', '0');
                    check(!shown(named('glykol_typ')) && !shown(named('glykol_anteil')), 'Glycol fields shown for water');
                    set('medium', '1');
                    await wait(() => shown(named('glykol_typ')) && shown(named('glykol_anteil')));
                    check(w().matchMedia('(min-width: 768px)').matches === WIDE, 'Unexpected viewport ' + w().innerWidth);
                    if(WIDE) check(beside('einsatzbereich', 'medium') && beside('glykol_typ', 'glykol_anteil') && beside(INPUTS[0], INPUTS[1]) && beside(INPUTS[1], INPUTS[2]) && below('medium', 'glykol_typ') && below('glykol_typ', INPUTS[0]), 'Columns: ' + layout());
                    else check(below('einsatzbereich', 'medium') && below('medium', 'glykol_typ') && below('glykol_typ', 'glykol_anteil') && below(INPUTS[0], INPUTS[1]) && below(INPUTS[1], INPUTS[2]), 'Narrow layout not in one column: ' + layout());
                    check(text(named(INPUTS[2]).closest('.dw-field')).includes('kW') && text(named(INPUTS[0]).closest('.dw-field')).includes('°C') && text(named('glykol_anteil').closest('.dw-field')).includes('%'), 'Units not visible');
                    for(const type of ['0', '1']) { set('glykol_typ', type); check(shown(named('glykol_anteil')), 'Glycol share hidden for type ' + type); }
                    set('glykol_anteil', '30');
                    INPUTS.forEach((name, i) => set(name, ['7', '35', '100'][i]));
                    check(fits(), 'Horizontal overflow in step 1');
                    if(STOP === 'step1') { result.textContent = 'PASS: shot'; return; }
                    // The synthetic publication is sized for water only: a glycol mixture gets no online model, only the manual inquiry.
                    if(MODE === 'model') { set('medium', '0'); check(!shown(named('glykol_typ')), 'Glycol fields kept for water'); }
                    form().requestSubmit();
                    await wait(() => step('2'));
                    phase = 'models';
                    check(indicator() === TEXT.step(2) && text(next()) === TEXT.contact && !form().querySelector('[name=pumpe]') && fits(), 'Step 2: ' + indicator());
                    if(MODE === 'manual') {
                      check(!d().querySelector('.select-catalog-suggestion') && text(form()).includes(TEXT.manual) && !d().querySelector('.inquiry-equipment'), 'Manual inquiry without models not offered');
                    } else {
                      d().querySelector('.select-catalog-suggestion[data-sku="ZZZ-SELECTION-00"]').click();
                      await wait(() => d().querySelector('[data-inquiry-equipment-slot] .inquiry-equipment') && !w().jQuery(form()).data('equipment-loading'));
                      [...d().querySelectorAll('.inquiry-equipment-package:not(.inquiry-equipment-unselect)')].find(el => text(el.querySelector('.inquiry-equipment-name')) === 'Premiumpaket').querySelector('input').click();
                      check(form().querySelector('[name=ausstattung]').value !== '' && fits(), 'Package not chosen');
                    }
                    if(STOP === 'step2') { result.textContent = 'PASS: shot'; return; }
                    form().requestSubmit();
                    await wait(() => step('3'));
                    phase = 'contact';
                    const order = [...form().querySelectorAll('input:not([type=hidden]), select, textarea')].map(el => el.name).filter(name => name);
                    check(indicator() === TEXT.step(3) && JSON.stringify(order) === JSON.stringify(['firma', 'email', 'projektname', 'freitext_optionen', 'privacy']) && text(d().querySelector('.inquiry-review')).includes(MODE === 'model' ? 'Premiumpaket' : '') && text(next()) === TEXT.send && fits(), 'Step 3: ' + JSON.stringify(order));
                    named('firma').value = 'Synthetic Cooling GmbH'; named('email').value = EMAIL; named('projektname').value = 'Testhalle'; named('freitext_optionen').value = 'Winterbetrieb bis -15 °C'; named('privacy').checked = true;
                    if(STOP === 'step3') { result.textContent = 'PASS: shot'; return; }
                    next().click(); next().click(); form().requestSubmit();
                    await wait(() => !form());
                    result.textContent = 'PASS: ' + MODE + ': introduction once, columns, glycol details and units, no preliminary questions, ' + (MODE === 'model' ? 'model and package in step 2' : 'manual inquiry without models') + ', contact order with special notes, single submission';
                  } catch(e) { result.textContent = 'FAIL: ' + e.message; }
                })();
                '''
                manual = {'de': 'Senden Sie uns Ihre Anfrage', 'en': 'Send us your inquiry'}
                runs = [(390, 'de', 'model', ''), (768, 'en', 'model', ''), (1280, 'de', 'model', ''), (768, 'de', 'manual', '')]
                if shots:
                    runs += [(width, 'de', 'model', stop) for width in [390, 768, 1280] for stop in ['step1', 'step2', 'step3']]
                for width, lang, mode, stop in runs:
                    reset_rate()
                    count = len(state()['inquiries'])
                    ip = 'converted-' + mode + str(width) + lang + stop
                    texts = 'Object.assign(' + json.dumps(dict({k: v for k, v in words[lang].items() if k != 'step'}, manual=manual[lang])) + ', {step: n => ' + json.dumps(words[lang]['step']) + '.replace("%s", n)})'
                    body = (converted.replace('TARGET', json.dumps('/?ip=' + ip + '&lang=' + lang + '&styles=shop')).replace('TEXT', texts).replace('STOP', json.dumps(stop)).replace('MODE', json.dumps(mode)).replace('WIDE', json.dumps(width >= 768))
                            .replace('INPUTS', json.dumps(inputs)).replace('EMAIL', json.dumps('public-http-' + ip + '@example.test')))
                    height = 2000 if stop else 860
                    (work / 'public-browser.html').write_text('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0}iframe{width:100%;height:' + str(height - 40) + 'px;border:0}pre{white-space:pre-wrap;margin:0;height:40px;overflow:hidden}</style><pre id="result">PENDING</pre><iframe id="workflow"></iframe><script>' + body + '</script>')
                    args = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--user-data-dir=' + str(work / ('chrome-' + ip)), '--window-size=' + str(width) + ',' + str(height), '--virtual-time-budget=60000', '--hide-scrollbars']
                    if stop:
                        subprocess.run(args + ['--force-device-scale-factor=1', '--screenshot=' + str(shots / ('converted-' + stop + '-' + str(width) + '.png')), address + '/browser'], capture_output=True, text=True, timeout=180)
                        continue
                    result = subprocess.run(args + ['--dump-dom', address + '/browser'], capture_output=True, text=True, timeout=180)
                    marker = html.unescape(result.stdout.split('<pre id="result">', 1)[-1].split('</pre>', 1)[0])
                    print(str(width) + 'px converted ' + lang + ' ' + mode + ': ' + marker)
                    check(result.returncode == 0 and marker.startswith('PASS:'), 'Converted three-step browser workflow failed')
                    stored = state()['inquiries']
                    last = stored[-1] if stored else {}
                    equipment = (last.get('_selection') or {}).get('bergcold_public', {}).get('equipment')
                    check(len(stored) == count + 1 and last['email'] == 'public-http-' + ip + '@example.test' and last['freitext_optionen'] == 'Winterbetrieb bis -15 °C' and 'pumpe' not in last
                          and (last['medium'] == '0' and [e['code'] for e in equipment['selected'] if e['status'] != 'package'] == ['PRM'] if mode == 'model' else last['medium'] == '1' and last['glykol_anteil'] == '30' and not last.get('bergcold_choice') and not (equipment or {}).get('selected')),
                          'Converted inquiry not stored exactly once: ' + json.dumps({k: last.get(k) for k in ['email', 'freitext_optionen', 'medium', 'bergcold_choice']}))
                print('PASS: converted three-step cooling form (DE/EN 390/768/1280 with shop styles): introduction once, grid columns and single column, glycol details, units, model and package in one step, review, contact order, single submission')
            finally:
                sql("UPDATE shopinquiryform SET fields = UNHEX('" + four.hex() + "'), title = UNHEX('" + texts_before[0] + "'), description = NULLIF(UNHEX('" + texts_before[1] + "'), '') WHERE id = " + formid)
        finally:
            sql("DELETE FROM itemopt WHERE clientid = 500 AND sku = 'PRM' AND parentid = " + machine)
            sql("UPDATE itemopt SET configgroup = NULL, excludes = NULL, requires = NULL, recommended = NULL, deliverymode = NULL, includes = NULL WHERE clientid = 500 AND parentid = " + machine)
            sql("UPDATE shopinquiryform SET fields = JSON_REMOVE(fields, '$._settings.selection.equipment.hints[0].require') WHERE id = " + str(int(fixture['formid'])))
        # Medium deliveries: under a water design a glycol fill is marked as a deliberate deviating wish, which is stored,
        # mailed and summarized as such.
        try:
            sql("INSERT INTO itemopt (parentid, itemid, optsetid, sku, title, price, clientid, ordering, technicalref) SELECT parentid, itemid, optsetid, 'FE', 'Füllung Ethylenglykol', '90.0000', clientid, ordering + 3, 'fluid_supply:ethylene_glycol_water' FROM itemopt WHERE clientid = 500 AND sku = 'WP' AND parentid = " + machine)
            tokens, page = start()
            check('Füllung Ethylenglykol' in Page(page).labels and page.count('inquiry-equipment-fluid is-deviating') == 1 and 'Enthält Wasser-Ethylenglykol und weicht von Ihrem Auslegungsmedium (Wasser) ab.' in page and 'Passend zu Ihrem Auslegungsmedium' not in page, 'Medium markers missing')
            post(dict(tokens, step='ausstattung', ausstattung=value(page, ['Füllung Ethylenglykol']), hinweis=''))
            reset_rate()
            saved = post(dict(tokens, step='contact', email='public-http-equipment-medium@example.test', privacy='1'))
            check('gespeichert' in saved['formHtml'], 'Inquiry with a deviating fill not stored')
            entry = [e for e in state()['inquiries'][-1]['_selection']['bergcold_public']['equipment']['selected'] if e['code'] == 'FE'][0]
            check(entry['fluid'] == {'variant': 'ethylene_glycol_water', 'design': 'water', 'match': False}, 'Stored fill: ' + json.dumps(entry))
            mail = json.loads((work / 'inquiry-notifications.jsonl').read_text().splitlines()[-1])
            check('enthält Wasser-Ethylenglykol, abweichend vom Auslegungsmedium Wasser (gesonderter Wunsch)' in mail['html'], 'Notification misses the deviating fill')
            print('PASS: glycol fill under a water design marked, stored and mailed as a separate wish')
        finally:
            sql("DELETE FROM itemopt WHERE clientid = 500 AND sku = 'FE' AND parentid = " + machine)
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
