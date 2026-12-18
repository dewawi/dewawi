"""Four-step cooling form converted to three steps through the administration and used in the shop up to the quote draft.

Synthetic data only. Run by tests/items/technical-data.py after tests/items/inquiry-conversion-db.php wrote
selection-media-public.json: the administration opens exactly that stored four-step form, proposes, saves and reloads it;
the shop then uses the stored three-step form for water, ethylene and propylene glycol inquiries, which are followed by
their ID through confirmation, intercepted notification and internal view to the regular quote takeover.
"""
from pathlib import Path
from html.parser import HTMLParser
import asyncio
import base64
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
    raise RuntimeError('Only disposable technical tests accepted')
fixture = json.loads((work / 'selection-media-public.json').read_text())
site, formid = int(fixture['siteA']), int(fixture['formid'])
if site != int(json.loads((work / 'bergcold-admin.json').read_text())['siteid']):
    raise RuntimeError('Conversion fixture of another administration site')
router = root / 'tests/security/fixtures/bergcold-public-http.php'
env = dict(os.environ, DEWAWI_BERGCOLD_PUBLIC_TEST_FIXTURE='selection-media-public.json', DEWAWI_TECHNICAL_TEST_SOCKET=sys.argv[2])
shots = Path(os.environ['DEWAWI_CONVERSION_SHOTS']) if os.environ.get('DEWAWI_CONVERSION_SHOTS') else None
editor = '/admin/shop/inquiryform/id/' + str(site) + '/formid/' + str(formid)
notifications = work / 'inquiry-notifications.jsonl'
run = str(time.time_ns())[-8:]


def check(ok, message):
    if not ok:
        raise AssertionError(message)


def sql(query, fetch=False):
    result = subprocess.run(['mariadb', '--socket=' + sys.argv[2], '-uroot', '-N', '-B', 'technical_fresh', '-e', query], check=True, capture_output=True, text=True)
    return [line.split('\t') for line in result.stdout.splitlines()] if fetch else None


def reset_rate():
    for path in (work / 'article-files/cache/submission-rate').glob('*.json'):
        path.unlink()


def free_port():
    with socket.socket() as listener:
        listener.bind(('127.0.0.1', 0))
        return listener.getsockname()[1]


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


def opener(follow=True):
    # The shop answers a sent inquiry with a redirect to its confirmation; the quote takeover redirect is checked itself.
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()), *([] if follow else [NoRedirect()]))


admin_address, public_address = 'http://127.0.0.1:' + str(free_port()), 'http://127.0.0.1:' + str(free_port())
admin_client, client = opener(False), opener()


def fetch(agent, url, values=None, headers=None):
    data = urllib.parse.urlencode(values).encode() if values is not None else None
    try:
        with agent.open(urllib.request.Request(url, data=data, headers=headers or {}), timeout=90) as response:
            return response.status, response.read().decode(), response.headers
    except urllib.error.HTTPError as error:
        return error.code, error.read().decode(), error.headers


def admin(route, values=None, role=None):
    status, body, _ = fetch(admin_client, admin_address + route, values, {'X-Test-Role': role} if role else {})
    return status, body


def admin_json(route, values=None):
    status, body = admin(route, values)
    check(status == 200, 'Administration fixture route ' + route + ': ' + str(status) + ' ' + body[:300])
    return json.loads(body)


def stored(form=formid):
    return admin_json('/inquiry-form-state?formid=' + str(form))


def editor_values(page, form=formid):
    value = lambda name: html.unescape(re.search('name="' + name + '"[^>]*? value="([^"]*)"', page).group(1))
    fields = html.unescape(re.search(r'name="fields"[^>]*>(.*?)</textarea>', page, re.S).group(1))
    return dict(csrf=value('csrf'), _csrf=value('_csrf'), formid=str(form), state=value('state'), title=value('title'), description=html.unescape(re.search(r'name="description"[^>]*>(.*?)</textarea>', page, re.S).group(1)), fields=fields)


def admin_browser(name, width, script, height=1400):
    """Runs a script against the administration in a frame of exactly this width (headless windows are at least 500 px)."""
    (work / 'admin-browser.html').write_text('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0}iframe{width:' + str(width) + 'px;height:' + str(height - 40) + 'px;border:0;display:block}pre{white-space:pre-wrap;margin:0;height:40px;overflow:hidden}</style><pre id="result">PENDING</pre><iframe id="workflow"></iframe><script>' + script + '</script>')
    args = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--hide-scrollbars', '--window-size=' + str(max(width, 500)) + ',' + str(height), '--virtual-time-budget=30000', '--user-data-dir=' + str(work / ('chrome-conversion-' + name + '-' + run))]
    if shots and name.startswith('shot-'):
        subprocess.run(args + ['--force-device-scale-factor=1', '--screenshot=' + str(shots / ('admin-' + name[5:] + '.png')), admin_address + '/browser'], capture_output=True, timeout=120)
        return 'PASS: shot'
    browser = subprocess.run(args + ['--dump-dom', admin_address + '/browser'], capture_output=True, text=True, timeout=120)
    marker = html.unescape(browser.stdout.split('<pre id="result">', 1)[-1].split('</pre>', 1)[0])
    print(str(width) + 'px admin ' + name + ': ' + marker)
    check(browser.returncode == 0 and marker.startswith('PASS:'), 'Administration browser check failed: ' + name)
    return marker


ADMIN_BROWSER = r"""
(async function() {
  const frame = document.getElementById('workflow'), result = document.getElementById('result');
  const check = (ok, message) => { if(!ok) throw Error(message); };
  const nav = action => new Promise(resolve => { frame.onload = resolve; action(); });
  const d = () => frame.contentDocument, w = () => frame.contentWindow;
  const text = el => el ? el.textContent.replace(/\s+/g, ' ').trim() : '';
  const form = () => d().querySelector('[data-inquiry-form-editor]');
  const fits = () => d().documentElement.scrollWidth <= w().innerWidth;
  const save = () => form().querySelector('button[type=submit].dw-btn--primary');
  try {
    await nav(() => frame.src = TARGET);
    check(!w().fixtureErrors.length && w().innerWidth === WIDTH, 'Administration JavaScript failed or wrong width: ' + w().fixtureErrors.join('; ') + ' ' + w().innerWidth);
    BODY
  } catch(e) { result.textContent = 'FAIL: ' + e.message + ' / ' + text(d().body).slice(0, 600); }
})();
"""


def admin_script(target, width, body):
    return ADMIN_BROWSER.replace('TARGET', json.dumps(target)).replace('WIDTH', str(width)).replace('BODY', body)


def request(path, values=None):
    status, body, _ = fetch(client, public_address + path, values, {'X-Requested-With': 'XMLHttpRequest'} if values is not None else {})
    return status, body


def post(values, expected=200):
    status, body = request('/', values)
    check(status == expected, 'Unexpected status ' + str(status) + ' for step ' + values.get('step', '') + ': ' + body[:600])
    return json.loads(body)


def state():
    return json.loads(subprocess.check_output(['php', str(router)], env=env, cwd=root))


def mails():
    return [json.loads(line) for line in notifications.read_text().splitlines()] if notifications.exists() else []


class Page(HTMLParser):
    """Form values, model choices and equipment options (by their public title) of a shop answer."""
    def __init__(self, page):
        super().__init__()
        self.values, self.choices, self.options, self.section, self.checked = {}, {}, {}, {}, []
        self.feed(page)

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag in ['input', 'button', 'textarea'] and 'name' in attrs:
            self.values.setdefault(attrs['name'], attrs.get('value', ''))
        if tag == 'button' and 'select-catalog-suggestion' in attrs.get('class', ''):
            self.choices[attrs['data-sku']] = attrs['data-itemid']
        if tag == 'section' and 'inquiry-equipment' in (attrs.get('class') or '').split():
            self.section = attrs
        if tag == 'input' and 'data-equipment-option' in attrs:
            self.options[attrs['data-equipment-title']] = attrs
            if 'checked' in attrs:
                self.checked.append(attrs['data-equipment-title'])


def choice_value(equipment, titles):
    parsed = Page(equipment)
    return parsed.section['data-equipment-digest'] + ':' + ','.join('o:' + parsed.options[title]['data-equipment-option'] for title in titles)


def text(page):
    return re.sub(r'\s+', ' ', html.unescape(re.sub(r'<[^>]+>', ' ', page))).strip()


def de(value, decimals=2):
    return '{:,.{}f}'.format(value, decimals).replace(',', ' ').replace('.', ',').replace(' ', '.')


def eur(value):
    return de(value) + ' EUR'


OPERATING = dict(einsatzbereich='0', kuehlleistung='20', vorlauf_temp='10', umgebung_temp_max='35')
MEDIA = {'water': dict(medium='0'), 'eg': dict(medium='1', glykol_typ='eg', glykol_anteil='30'), 'pg': dict(medium='1', glykol_typ='pg', glykol_anteil='30')}
CASES = {'water': 'water', 'eg': 'ethylene_glycol_water', 'pg': 'propylene_glycol_water'}
CONTACT = dict(firma='Synthetic Cooling GmbH', ansprechpartner='Synthetic Person', telefon='', plz='12345', stadt='Teststadt', projektname='Testhalle', freitext_optionen='Winterbetrieb bis -15 °C')


def start(lang=''):
    global client
    client = opener()
    reset_rate()
    status, page = request('/' + ('?lang=' + lang if lang else ''))
    check(status == 200, 'Shop form unavailable: ' + str(status))
    return page, {key: Page(page).values[key] for key in ['csrf_token', 'inquiry_token']}


def models(tokens, medium, extra=None):
    return post({**tokens, 'step': '1', **OPERATING, **MEDIA[medium], **(extra or {})})['formHtml']


def expected_models(page, medium):
    """Capacity, reserve and flows of the first model as the shop shows them, against the independently computed values."""
    values = fixture['expected'][CASES[medium]]
    article = page.split('data-sku="ZZZ-MEDIA-2100"')[0].rsplit('<article', 1)[-1]
    shown = text(article)
    for part in [de(values['capacity']) + ' kW', '(' + de(values['reserve']) + ' kW)', de(values['machine_flow']) + ' m³/h (5 K)', de(values['required_flow']) + ' m³/h']:
        check(part in shown, medium + ': model card misses ' + part + ' / ' + shown[:900])
    if medium == 'water':
        check('Wasser-' not in shown and 'Wasserkühlleistung' not in shown, 'Water shows a glycol correction: ' + shown[:600])
    else:
        check(('Wasser-Ethylenglykol' if medium == 'eg' else 'Wasser-Propylenglykol') in shown and de(fixture['expected']['water']['capacity']) + ' kW' in shown, medium + ': medium or water reference missing: ' + shown[:900])


def inquiry_by(email):
    found = [entry for entry in state()['inquiries'] if entry.get('email') == email]
    check(len(found) == 1, 'Inquiry of ' + email + ' stored ' + str(len(found)) + ' times')
    return found[0]


def inquiry_id(page):
    found = re.search(r'Anfragenummer:? (\d+)|inquiry number:? (\d+)', page)
    check(found, 'Confirmation without inquiry number: ' + text(page)[:600])
    return int(found.group(1) or found.group(2))


def follow(number, email, expected):
    """Stored inquiry, intercepted notification and internal view of one inquiry by its ID."""
    row = sql('SELECT id, formid, IFNULL(contactid, 0), IFNULL(quoteid, 0) FROM shopinquirydata WHERE id = ' + str(int(number)), True)
    check(row and int(row[0][1]) == formid and row[0][2:] == ['0', '0'], 'Inquiry ' + str(number) + ' not stored for the converted form or already assigned')
    sent = [mail for mail in mails() if mail and mail['id'] == number and email in mail['html']]
    check(len(sent) == 1, 'Notification of inquiry ' + str(number) + ' sent ' + str(len(sent)) + ' times')
    for part in expected['mail']:
        check(part in sent[0]['html'], 'Notification of ' + str(number) + ' misses ' + part)
    for part in ['offer_sha256', 'itemoptid', 'publication_key', 'review_required', 'mass_fraction']:
        check(part not in sent[0]['html'], 'Notification exposes ' + part)
    view = admin_json('/inquiry-view?id=' + str(number))
    internal = json.dumps(view['summary'], ensure_ascii=False) + json.dumps(view['view'], ensure_ascii=False)
    check(email in internal, 'Internal view of another inquiry')
    for part in expected['internal']:
        check(part in internal, 'Internal view of ' + str(number) + ' misses ' + part)
    return view


def take_over(number, csrf):
    """Customer assignment and the regular quote takeover through Contacts_InquiryController::createquoteAction."""
    check(admin_json('/inquiry-assign?id=' + str(number), {})['assigned'], 'Customer not assigned')
    status, _, headers = fetch(admin_client, admin_address + '/contacts/inquiry/createquote/id/' + str(number), {'_csrf': csrf})
    found = re.search(r'/sales/quote/edit/id/(\d+)', headers.get('Location') or '')
    check(status == 302 and found, 'Quote takeover not redirected to the draft: ' + str(status) + ' ' + str(headers.get('Location')))
    return int(found.group(1))


def quote(number):
    result = admin_json('/quote-state?id=' + str(number))
    check(result['quote'] is not None, 'Quote draft missing')
    return result


class Chrome:
    """Headless Chromium over the DevTools protocol: real key presses in a page of the given width, screenshots."""
    KEYS = {'Tab': ('Tab', 9, None), 'Space': (' ', 32, ' '), 'Enter': ('Enter', 13, '\r')}

    def __init__(self, width, height=900):
        import websockets
        self.profile = work / ('chrome-containers-' + run + '-' + str(time.time_ns()))
        self.process = subprocess.Popen(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--hide-scrollbars', '--remote-debugging-port=0',
                                         '--user-data-dir=' + str(self.profile), 'about:blank'], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        port = self.profile / 'DevToolsActivePort'
        for _ in range(400):
            if port.exists() and '\n' in port.read_text():
                break
            time.sleep(.05)
        targets = json.loads(urllib.request.urlopen('http://127.0.0.1:' + port.read_text().split('\n')[0] + '/json/list').read())
        self.loop, self.sequence = asyncio.new_event_loop(), 0
        asyncio.set_event_loop(self.loop)

        async def connect():
            return await websockets.connect([t for t in targets if t['type'] == 'page'][0]['webSocketDebuggerUrl'], max_size=None)
        self.socket = self.loop.run_until_complete(connect())
        self.call('Emulation.setDeviceMetricsOverride', {'width': width, 'height': height, 'deviceScaleFactor': 1, 'mobile': width < 768})

    def call(self, method, params=None):
        self.sequence += 1
        sequence = self.sequence

        async def exchange():
            await self.socket.send(json.dumps({'id': sequence, 'method': method, 'params': params or {}}))
            while True:
                answer = json.loads(await self.socket.recv())
                if answer.get('id') == sequence:
                    return answer
        answer = self.loop.run_until_complete(asyncio.wait_for(exchange(), 90))
        check('error' not in answer, method + ': ' + json.dumps(answer.get('error')))
        return answer['result']

    def js(self, expression):
        result = self.call('Runtime.evaluate', {'expression': expression, 'awaitPromise': True, 'returnByValue': True})
        check('exceptionDetails' not in result, 'Browser script: ' + json.dumps(result.get('exceptionDetails'))[:900])
        return result['result'].get('value')

    def wait(self, expression, message, seconds=30):
        end = time.time() + seconds
        while time.time() < end:
            if self.js('(() => { try { return !!(' + expression + '); } catch(e) { return false; } })()'):
                return
            time.sleep(.1)
        check(False, message)

    def press(self, name):
        key, code, typed = self.KEYS[name]
        self.call('Input.dispatchKeyEvent', dict(type='keyDown' if typed else 'rawKeyDown', key=key, code=name, windowsVirtualKeyCode=code, **({'text': typed} if typed else {})))
        self.call('Input.dispatchKeyEvent', dict(type='keyUp', key=key, code=name, windowsVirtualKeyCode=code))

    def type(self, value):
        self.call('Input.insertText', {'text': value})

    def screenshot(self, path):
        path.write_bytes(base64.b64decode(self.call('Page.captureScreenshot', {'format': 'png', 'captureBeyondViewport': True})['data']))

    def close(self):
        self.loop.run_until_complete(self.socket.close())
        self.process.terminate()
        self.process.wait(timeout=30)
        self.loop.close()


with (work / 'conversion-admin-http.log').open('w') as admin_log, (work / 'conversion-public-http.log').open('w') as public_log:
    servers = [subprocess.Popen(['php', '-S', admin_address[7:], '-t', str(work), str(root / 'tests/security/fixtures/bergcold-admin-http.php')], env=env, stdout=admin_log, stderr=admin_log),
               subprocess.Popen(['php', '-S', public_address[7:], '-t', str(work), str(router)], env=env, stdout=public_log, stderr=public_log)]
    permission = None
    try:
        for _ in range(100):
            try:
                admin('/state')
                request('/')
                break
            except urllib.error.URLError:
                time.sleep(.05)
        source = stored()
        check(json.loads(source['fields'])['_settings']['selection']['equipment']['step'] == '3', 'Conversion fixture already converted')

        # An inquiry sent through the four-step form before the conversion: its answers stay readable afterwards.
        page, tokens = start()
        check('Schritt 1 von 4' in page and 'Kaltwassersatz anfragen' in page, 'Four-step source form not served')
        four = models(tokens, 'water')
        check('Schritt 2 von 4' in four and 'name="pumpe"' in four, 'Four-step model step')
        equipment = post(dict(tokens, step='2', pumpe='1', geraeuschreduktion='0', freitext_optionen='Altanfrage', bergcold_choice=Page(four).choices['ZZZ-MEDIA-2100'], sku=''))['formHtml']
        check('Schritt 3 von 4' in equipment and 'Pumpe P3' in equipment, 'Four-step equipment step')
        contact = post(dict(tokens, step='3', ausstattung=choice_value(equipment, ['Pumpe P3'])))['formHtml']
        reset_rate()
        historical = post(dict(tokens, step='4', **{k: v for k, v in CONTACT.items() if k != 'freitext_optionen'}, email='public-http-media-historical-' + run + '@example.test', privacy='1'))['formHtml']
        historical_id = inquiry_id(historical)
        check(inquiry_by('public-http-media-historical-' + run + '@example.test')['pumpe'] == '1', 'Historical answer not stored')

        # A visitor still in the four-step form while the administration converts it (continued after the save below).
        _, draft_tokens = start()
        draft_client = client
        check('Schritt 2 von 4' in models(draft_tokens, 'water'), 'Four-step draft not at the model step')

        # Administration: rights, central and own CSRF, the template proposal without storing, conflict, save and reload.
        for role in ['guest', 'foreign', 'reader', 'site']:
            check(admin(editor, role=role)[0] in [403, 404], 'Inquiry form administration access bypass ' + role)
        check(admin('/admin/shop/inquiryform/id/999999/formid/' + str(formid))[0] == 404, 'Form opened through a foreign site')
        status, page = admin(editor)
        check(status == 200 and 'Vorschlag: drei Schritte mit Modell und Ausstattung' in page and 'Betriebsdaten mit Wärmeträger' in page, 'Template proposal not offered')
        values = editor_values(page)
        check(admin(editor, dict(values, propose='combine', _csrf=''))[0] == 403 and admin(editor, dict(values, propose='combine', csrf='bad'))[0] == 403, 'Proposal CSRF bypass')
        for role in ['guest', 'foreign', 'reader']:
            check(admin(editor, dict(values, propose='combine'), role)[0] in [403, 404], 'Proposal for ' + role)
        values = editor_values(admin(editor)[1])
        status, page = admin(editor, dict(values, propose='combine'))
        check(status == 200 and 'data-inquiry-form-proposal-changes' in page, 'Proposal not shown: ' + str(status) + ' ' + text(page)[:900])
        proposal = editor_values(page)
        changes = [text(item) for item in re.findall(r'<li>(.*?)</li>', page.split('data-inquiry-form-proposal-changes', 1)[1].split('</ul>', 1)[0], re.S)]
        expected_changes = [
            'Feld „ausstattung“ von Schritt „3“ nach Schritt „2“ direkt hinter „bergcold_choice“ verschoben.',
            '_settings.selection.equipment.step von „3“ auf „2“ gesetzt.', 'Leeren Schritt „3“ entfernt.', 'Schritt „4“ heißt jetzt „3“.',
            'Schritt „1“: neue Reihenfolge einsatzbereich, medium, kuehlleistung, vorlauf_temp, umgebung_temp_max, erweitert, spreizung, differenzdruck (Wärmeträger vor den Auslegungswerten).',
            'Schritt „1“: Spaltenbreiten (von 12) gesetzt: einsatzbereich 6, medium 6, glykol_typ 6, glykol_anteil 6, kuehlleistung 4, vorlauf_temp 4, umgebung_temp_max 4.',
            'Pflichtfrage „pumpe“ (Pumpe gewünscht) aus Schritt „2“ entfernt. Die Ausstattung wird jetzt im selben Schritt gewählt.',
            'Vorfrage „geraeuschreduktion“ (Geräuschreduktion) aus Schritt „2“ entfernt. Die Ausstattung wird jetzt im selben Schritt gewählt.',
            'Ausstattungshinweis zu „pumpe“ entfällt; er hat bisher eine Auswahl verlangt (Hydraulik – Pumpen und Pakete, Pumpenausführung).',
            'Ausstattungshinweis zu „geraeuschreduktion“ entfällt (Zubehör).',
            'Freitext „freitext_optionen“ (Besondere Hinweise) von Schritt „2“ nach Schritt „3“ vor „privacy“ verschoben.',
            'Schritt „1“: optionale erweiterte Betriebsbedingungen ruecklauf, volumenstrom ergänzt, sichtbar nach Auswahl von „erweitert“, und in _settings.selection.hydraulics zugeordnet.']
        check(status == 200 and changes == expected_changes, 'Proposal changes: ' + json.dumps(changes, ensure_ascii=False))
        check(proposal['fields'] == fixture['converted'] and proposal['title'] == source['title'] and 'data-inquiry-form-draft' in page and 'noch nicht gespeichert' in page and 'name="propose"' not in page, 'Proposal not the documented definition or not marked unsaved')
        check(stored() == source, 'Proposal stored something')
        # A change elsewhere in between: the proposal is not saved over it.
        current = editor_values(admin(editor)[1])
        check(admin(editor, dict(current, description='Synthetische Ausgangsfassung mit vier Schritten (geprüft).'))[0] == 200, 'Intermediate text change')
        between = stored()
        status, page = admin(editor, dict(proposal, title='Kaltwassersatz auslegen und anfragen'))
        check(status == 409 and 'an anderer Stelle geändert' in page and stored() == between, 'Stale proposal saved')
        # In the browser: the proposal is inserted with its named changes, open and marked unsaved, and stores nothing.
        proposal_view = '''
            const button = form().querySelector('[name=propose]');
            check(text(button) === 'Vorschlag: drei Schritte mit Modell und Ausstattung' && !form().querySelector('details').open, 'Template button or open editor');
            await nav(() => button.click());
            const changes = d().querySelector('[data-inquiry-form-proposal-changes]'), unsaved = d().querySelector('[data-inquiry-form-unsaved]');
            check(changes && changes.querySelectorAll('li').length === 12 && form().querySelector('details').open && (!unsaved || !unsaved.hidden) && form().hasAttribute('data-inquiry-form-draft') && fits(), 'Proposal not shown as unsaved draft: ' + text(changes));
            check(JSON.parse(form().querySelector('[name=fields]').value)._settings.selection.equipment.step === '2' && text(form().querySelector('[name=title]').closest('p')).length > 0, 'Proposal not in the editor');
            changes.scrollIntoView();
            result.textContent = 'PASS: template proposal inserted with 12 named changes, open, unsaved';
        '''
        for width in [390, 1280]:
            admin_browser('proposal-' + str(width), width, admin_script(editor, width, proposal_view))
            if shots:
                admin_browser('shot-proposal-' + str(width), width, admin_script(editor, width, proposal_view))
        check(stored() == between, 'Browser proposal stored something')
        # The same proposal from the current form, saved with the new title and introduction through "Prüfen und speichern".
        values = editor_values(admin(editor)[1])
        proposal = editor_values(admin(editor, dict(values, propose='combine'))[1])
        introduction = 'Geben Sie Ihre Betriebsdaten ein. Anschließend wählen Sie ein Modell mit Ausstattung.'
        status, page = admin(editor, dict(proposal, title='Kaltwassersatz auslegen und anfragen', description=introduction))
        saved = stored()
        check(status == 200 and 'Gespeichert' in page and saved['title'] == 'Kaltwassersatz auslegen und anfragen' and saved['description'] == introduction, 'Converted form not saved: ' + text(page)[:600])
        pairs = lambda value: json.loads(value, object_pairs_hook=lambda items: items)
        check(pairs(saved['fields']) == pairs(fixture['converted']), 'Stored definition differs from the proposal (order or types)')
        settings = dict(json.loads(saved['fields'])['_settings'])
        settings['selection'] = {k: v for k, v in settings['selection'].items() if k != 'hydraulics'}
        settings['selection']['equipment'] = {k: v for k, v in settings['selection']['equipment'].items() if k not in ['step', 'hints']}
        check(pairs(json.dumps(settings, ensure_ascii=False)) == pairs(fixture['protected']), 'Protected settings changed (values, types or order)')
        check(json.loads(saved['fields'])['_settings']['selection']['automatic_quote'] is False, 'Automatic quote switched on')
        status, page = admin(editor)
        check(status == 200 and 'name="propose"' not in page and editor_values(page)['title'] == 'Kaltwassersatz auslegen und anfragen' and json.loads(editor_values(page)['fields']) == json.loads(fixture['converted']), 'Reloaded form not the converted one')
        # Title and introduction stay directly editable in the browser; the stored definition keeps its bytes.
        introduction = 'Geben Sie Ihre Betriebsdaten mit dem Wärmeträger ein.\nAnschließend wählen Sie ein Modell mit Ausstattung.'
        admin_browser('text-1280', 1280, admin_script(editor, 1280, '''
            check(!form().querySelector('[name=propose]') && !form().querySelector('details').open, 'Converted form still offers a proposal');
            form().querySelector('[name=description]').value = INTRO;
            form().querySelector('[name=description]').dispatchEvent(new Event('input', {bubbles: true}));
            const unsaved = d().querySelector('[data-inquiry-form-unsaved]');
            check(!unsaved || !unsaved.hidden, 'Text change not marked unsaved');
            await nav(() => save().click());
            check(text(d().body).includes('Gespeichert') && fits(), 'Introduction not saved');
            result.textContent = 'PASS: introduction edited and saved in the browser';
        '''.replace('INTRO', json.dumps(introduction))))
        check(stored()['fields'] == saved['fields'] and stored()['description'] == introduction, 'Browser text save changed the fields or lost the introduction')
        print('PASS: administration converts the stored four-step form (rights, CSRF, named changes, nothing stored by the proposal, conflict, save, reload, protected settings, browser proposal and text save)')

        # Text-only save of broken definitions (single line, and several lines stored with CRLF): the bytes stay, a changed broken
        # definition is refused without saving the texts, and a refused draft is never taken for the stored definition.
        broken_forms = {}
        for key, fields in [('single', '{"1": [{"name": "firma", "type": "text"}'), ('multi', '{\r\n  "1": [\r\n    {"name": "firma", "type": "text"},\r\n  ]\r\n}')]:
            sql("INSERT INTO shopinquiryform (clientid, shopid, quotetemplateid, title, description, language, fields) VALUES (500, " + str(site) + ", 0, 'Formular mit Fehler " + key + "', '', 'de', UNHEX('" + fields.encode().hex() + "'))")
            broken_forms[key] = (int(sql('SELECT MAX(id) FROM shopinquiryform', True)[0][0]), fields)
        try:
            for key, (form, fields) in broken_forms.items():
                path = '/admin/shop/inquiryform/id/' + str(site) + '/formid/' + str(form)
                status, page = admin(path)
                values = editor_values(page, form)
                check(status == 200 and 'Die gespeicherte Felddefinition ist nicht gültig' in page and values['fields'].replace('\r\n', '\n') == fields.replace('\r\n', '\n'), key + ': broken definition not shown with a warning')
                for line in ['\n', '\r\n']:
                    values = editor_values(admin(path)[1], form)
                    title = 'Formular mit Fehler ' + key + (' CRLF' if line == '\r\n' else ' LF')
                    status, page = admin(path, dict(values, title=title, fields=values['fields'].replace('\r\n', '\n').replace('\n', line)))
                    check(status == 200 and 'Gespeichert' in page and stored(form)['fields'] == fields and stored(form)['title'] == title, key + ': text-only save with ' + repr(line) + ' failed or changed the bytes: ' + text(page)[:300])
                values = editor_values(admin(path)[1], form)
                status, page = admin(path, dict(values, title='Nicht gespeichert', fields=values['fields'] + ' '))
                check(status == 422 and 'kein gültiges JSON' in page and stored(form)['title'] == title and stored(form)['fields'] == fields and 'data-inquiry-form-draft' in page, key + ': changed broken definition saved or draft taken as stored')
                admin_browser('broken-' + key, 390 if key == 'single' else 1280, admin_script(path, 390 if key == 'single' else 1280, '''
                    check(text(d().querySelector('.dw-alert--warning')).includes('Titel und Einleitung lassen sich trotzdem speichern'), 'Warning about the broken definition missing');
                    form().querySelector('[name=title]').value = 'Formular mit Fehler (Browser)';
                    await nav(() => save().click());
                    check(text(d().body).includes('Gespeichert') && form().querySelector('[name=title]').value === 'Formular mit Fehler (Browser)', 'Text-only save blocked in the browser');
                    const json = form().querySelector('[name=fields]');
                    json.value = json.value + '\\n,';
                    w().stayed = true;
                    save().click();
                    await new Promise(resolve => setTimeout(resolve, 500));
                    const error = form().querySelector('[data-inquiry-form-json-error]');
                    check(w().stayed && !error.hidden && /Zeile \\d+, Spalte \\d+/.test(error.textContent) && form().querySelector('details').open, 'Changed broken definition not checked in the browser: ' + error.textContent);
                    result.textContent = 'PASS: text-only save of a broken definition, changed broken definition stopped with position';
                '''))
                check(stored(form)['fields'] == fields and stored(form)['title'] == 'Formular mit Fehler (Browser)', key + ': browser save changed the bytes')
        finally:
            sql('UPDATE shopinquiryform SET deleted = 1 WHERE id IN (' + ','.join(str(form) for form, _ in broken_forms.values()) + ')')
        print('PASS: text-only save of broken single- and multi-line definitions over HTTP (LF and CRLF, bytes kept) and in the browser; changed broken JSON refused without saving, refused draft not taken as stored')

        # Historical answers of the earlier four-step inquiry stay readable in the internal view.
        old = admin_json('/inquiry-view?id=' + str(historical_id))
        check('Pumpe gewünscht' in json.dumps(old['summary'], ensure_ascii=False) and 'Pumpe P3' in json.dumps(old['summary'], ensure_ascii=False), 'Historical answer lost after the conversion: ' + json.dumps(old['summary'], ensure_ascii=False)[:800])

        # The visitor's earlier four-step draft: its step answers are not applied to the converted form, nothing is stored.
        client = draft_client
        count = len(state()['inquiries'])
        contact = post(dict(draft_tokens, step='2', pumpe='1', geraeuschreduktion='0', freitext_optionen='Alt', bergcold_choice='', sku=''))['formHtml']
        check('Schritt 3 von 3' in contact and 'Sie haben kein Modell gewählt' in contact and len(state()['inquiries']) == count, 'Old draft not continued in the converted form')
        reset_rate()
        draft_email = 'public-http-media-draft-' + run + '@example.test'
        inquiry_id(post(dict(draft_tokens, step='3', **CONTACT, email=draft_email, privacy='1'))['formHtml'])
        continued = inquiry_by(draft_email)
        check(continued['kuehlleistung'] == '20' and continued['medium'] == '0' and 'pumpe' not in continued and 'geraeuschreduktion' not in continued and continued['_selection']['selected'] is None, 'Old draft answers: ' + json.dumps({k: continued.get(k) for k in ['kuehlleistung', 'medium', 'pumpe']}))

        # Shop: exactly the stored form; title and introduction once, three steps, no preliminary questions.
        page, tokens = start()
        check('Schritt 1 von 3' in page and page.count('Kaltwassersatz auslegen und anfragen') == 1 and all(page.count(line) == 1 for line in introduction.split('\n')) and 'name="pumpe"' not in page and 'name="geraeuschreduktion"' not in page, 'Converted form not served once')
        # Medium switch PG -> EG -> water: each answer recalculated, earlier choices invalid, equipment refresh sends nothing.
        before = (len(state()['inquiries']), len(mails()), sql('SELECT COUNT(*) FROM contact', True)[0][0])
        chosen = {}
        for medium in ['pg', 'eg', 'water']:
            if medium != 'pg':
                check('Schritt 1 von 3' in post(dict(tokens, step='2', bergcold_choice='', sku='', ausstattung='', back='1'))['formHtml'], 'Back to the operating data')
            result = models(tokens, medium)
            # With glycol the 2050 falls below the demand and the 2400 follows; water shows the 2050 first.
            listed = ['ZZZ-MEDIA-2050', 'ZZZ-MEDIA-2100', 'ZZZ-MEDIA-2200'] if medium == 'water' else ['ZZZ-MEDIA-2100', 'ZZZ-MEDIA-2200', 'ZZZ-MEDIA-2400']
            check('Schritt 2 von 3' in result and list(Page(result).choices) == listed, medium + ': models ' + json.dumps(list(Page(result).choices)))
            expected_models(result, medium)
            chosen[medium] = Page(result).choices['ZZZ-MEDIA-2100']
            loaded = post(dict(tokens, step='2', refresh='equipment', bergcold_choice=chosen[medium], sku='', ausstattung=''))
            check(loaded['status'] == 'ok' and 'Standard-Komplettpaket MAG' in loaded['equipmentHtml'], medium + ': equipment not loaded')
        check(len(set(chosen.values())) == 3, 'Model choice not bound to the medium: ' + json.dumps(chosen))
        stale = post(dict(tokens, step='2', refresh='equipment', bergcold_choice=chosen['pg'], sku='', ausstattung=''), 409)
        check('geändert' in stale['message'] and 'select-catalog-suggestion' in stale['formHtml'], 'Choice of the earlier medium accepted')
        check((len(state()['inquiries']), len(mails()), sql('SELECT COUNT(*) FROM contact', True)[0][0]) == before, 'Equipment refresh stored, sent or created something')
        print('PASS: medium switch propylene -> ethylene glycol -> water recalculates capacity, reserve and flows, invalidates earlier choices; refresh sends nothing')

        # Reference cases over HTTP on the 2100 machine: review, confirmation, stored record, notification, internal view.
        def case(medium, titles, extra=None, sku='ZZZ-MEDIA-2100'):
            page, tokens = start()
            result = models(tokens, medium, extra)
            choice = Page(result).choices[sku]
            equipment = post(dict(tokens, step='2', refresh='equipment', bergcold_choice=choice, sku='', ausstattung=''))['equipmentHtml']
            contact = post(dict(tokens, step='2', bergcold_choice=choice, sku='', ausstattung=choice_value(equipment, titles) if titles else ''))['formHtml']
            return tokens, result, equipment, choice, contact
        # Server-side rules on the stored form: two pumps of one execution or the fan control with the excluded EC fans are
        # refused and returned for review without storing anything.
        def case(medium, titles, extra=None, sku='ZZZ-MEDIA-2100'):
            page, tokens = start()
            result = models(tokens, medium, extra)
            choice = Page(result).choices[sku]
            equipment = post(dict(tokens, step='2', refresh='equipment', bergcold_choice=choice, sku='', ausstattung=''))['equipmentHtml']
            return tokens, result, equipment, choice

        def review(tokens, equipment, choice, titles):
            value = choice_value(equipment, titles) if Page(equipment).section else ''
            return post(dict(tokens, step='2', bergcold_choice=choice, sku='', ausstattung=value))['formHtml']
        count = len(state()['inquiries'])
        for pair in [['Pumpe P2', 'Pumpe P3'], ['Lüfterregelung FRS', 'EC-Verflüssigerlüfter']]:
            tokens, result, equipment, choice = case('pg', pair)
            forged = post(dict(tokens, step='2', bergcold_choice=choice, sku='', ausstattung=choice_value(equipment, pair)), 409)
            back = Page(forged['formHtml'])
            # Named with its correction (first choice kept), never as a changed price.
            check('nicht miteinander kombinierbar' in forged['message'] and 'geändert' not in forged['message'] and forged['formHtml'].count('<section class="inquiry-equipment"') == 1 and not set(pair) <= set(back.checked) and 'Schritt 2 von 3' in forged['formHtml']
                  and html.unescape(forged['formHtml']).count('Wählen Sie entweder ' + pair[0] + ' oder ' + pair[1] + '; beides zusammen ist nicht möglich.') == 1, 'Forged combination accepted or not named: ' + ' + '.join(pair) + ' ' + forged['message'])
        check(len(state()['inquiries']) == count, 'Forged combination stored')
        # Propylene glycol with a stated external pressure: pump classes from the hydraulic profile with the PG flow, P3 suggested.
        tokens, result, equipment, choice = case('pg', [], dict(erweitert='1', spreizung='', differenzdruck='2'))
        card = text(result.split('data-sku="ZZZ-MEDIA-2100"')[0].rsplit('<article', 1)[-1])
        check('Passende Pumpendruckstufe P3, D3, IP3: ca. 2,5 bar' in card, 'Pump suggestion missing: ' + card[:900])
        pumps = {title: text(equipment.split('data-equipment-title="' + title + '"', 1)[1].split('</li>', 1)[0]) for title in ['Pumpe P2', 'Pumpe P3', 'Pumpe P5']}
        check('Passend zu Ihrem angegebenen Differenzdruck von 2 bar.' in pumps['Pumpe P3'] and 'Geringer als' in pumps['Pumpe P2'] and 'Höher als' in pumps['Pumpe P5'] and de(fixture['expected']['propylene_glycol_water']['machine_flow']) + ' m³/h' in pumps['Pumpe P3'], 'PG pump design: ' + json.dumps(pumps, ensure_ascii=False))
        print('PASS: server-side exclusions (P2 + P3, FRS + FEC) refused for review; propylene glycol pump classes with 2 bar suggest P3 at the PG design flow')

        # Special price machine: list 8,540, offer 7,686 shown, documented and taken over; a repeated submission stores nothing.
        tokens, result, equipment, choice = case('water', [], sku='ZZZ-MEDIA-2200')
        card = text(result.split('data-sku="ZZZ-MEDIA-2200"')[0].rsplit('<article', 1)[-1])
        check('7.686,00 EUR' in card and '8.540,00 EUR' in card, 'Special price not shown: ' + card[:600])
        contact = review(tokens, equipment, choice, [])
        check('7.686,00 EUR' in text(contact.split('inquiry-review', 1)[1]) and '8.540' not in contact, 'Review without the offer price')
        reset_rate()
        special_email = 'public-http-media-2200-' + run + '@example.test'
        confirmation = post(dict(tokens, step='3', **CONTACT, email=special_email, privacy='1'))['formHtml']
        special = inquiry_id(confirmation)
        sent = (len(state()['inquiries']), len(mails()))
        reset_rate()
        again = post(dict(tokens, step='3', **CONTACT, email=special_email, privacy='1'))['formHtml']
        check(inquiry_id(again) == special and 'nicht erneut angelegt' in again and (len(state()['inquiries']), len(mails())) == sent, 'Repeated submission stored or sent again')
        follow(special, special_email, {'mail': ['Synthetic chiller 2200', '7.686,00 EUR'], 'internal': ['ZZZ-MEDIA-2200', '7.686,00 EUR']})

        # Quote takeover needs the quote permissions and the central CSRF token; then the regular draft, never twice.
        permission = sql('SELECT id, IFNULL(HEX(sales), "") FROM permission WHERE userid = 50 AND deleted = 0', True)[0]
        csrf = editor_values(admin(editor)[1])['_csrf']
        check(admin_json('/inquiry-assign?id=' + str(special), {})['assigned'], 'Customer not assigned')
        quotes = sql('SELECT COUNT(*) FROM quote', True)[0][0]
        check(fetch(admin_client, admin_address + '/contacts/inquiry/createquote/id/' + str(special), {'_csrf': csrf})[0] == 403, 'Quote taken over without quote permission')
        sql("UPDATE permission SET sales = '{\"quote\":[\"view\",\"edit\",\"add\"]}' WHERE id = " + permission[0])
        check(fetch(admin_client, admin_address + '/contacts/inquiry/createquote/id/' + str(special), {'_csrf': 'bad'})[0] == 403 and sql('SELECT COUNT(*) FROM quote', True)[0][0] == quotes, 'Quote takeover without CSRF token')
        status, _, headers = fetch(admin_client, admin_address + '/contacts/inquiry/createquote/id/' + str(special), {'_csrf': csrf})
        draft = quote(int(re.search(r'/id/(\d+)$', headers['Location']).group(1)))
        check(status == 302 and [(p['sku'], p['price']) for p in draft['positions']] == [('ZZZ-MEDIA-2200', '7686.0000')] and draft['quote']['total'] == '7686.0000', 'Special price quote: ' + json.dumps(draft['positions']))
        print('PASS: special price 8,540 list / 7,686 offer shown, sent once (repeat stores and sends nothing), followed by ID, taken over at 7,686 with permission and CSRF checks')

        # No profile for 55 % ethylene glycol (the field allows up to 60 %): no model and no water values, the customer-relevant reason and a manual inquiry.
        page, tokens = start()
        result = models(tokens, 'eg', dict(glykol_anteil='55'))
        check('Schritt 2 von 3' in result and not Page(result).choices and 'Für diesen Glykolanteil können wir online keine Auslegung berechnen.' in text(result) and 'kW' not in text(result.split('data-inquiry-models', 1)[1]), 'Glycol outside the profiles: ' + text(result)[:900])
        contact = post(dict(tokens, step='2', bergcold_choice='', sku='', ausstattung=''))['formHtml']
        check('Schritt 3 von 3' in contact and 'Sie haben kein Modell gewählt' in contact, 'Manual inquiry not offered')
        reset_rate()
        manual_email = 'public-http-media-manual-' + run + '@example.test'
        inquiry_id(post(dict(tokens, step='3', **CONTACT, email=manual_email, privacy='1'))['formHtml'])
        manual = inquiry_by(manual_email)
        check(manual['_selection']['selected'] is None and manual['glykol_anteil'] == '55' and 'equipment' not in json.dumps(manual['_selection']), 'Manual inquiry stored a model or equipment')
        print('PASS: glycol share without profile: no model, no water values, reason named, manual inquiry stored without model')

        # Prices hidden through the selection administration (the real save): no amount in models, equipment answer (AJAX),
        # review, confirmation, stored record or notification; then shown again.
        def prices(shown):
            route = '/admin/shop/selection/id/' + str(site) + '?formid=' + str(formid)
            page = admin(route)[1].split('data-publication-settings', 1)[1].split('</form>', 1)[0]
            fields = []
            for tag in re.findall(r'<input\b[^>]*>', page):
                attrs = dict((name, html.unescape(value)) for name, value in re.findall(r'(\w[\w-]*)="([^"]*)"', tag))
                if attrs.get('type') == 'checkbox' and (('checked' not in tag) if attrs['name'] != 'output_fields[]' or attrs['value'] != 'price' else not shown):
                    continue
                if attrs.get('name') not in [None, 'query', 'page']:
                    fields.append((attrs['name'], attrs.get('value', '')))
            status, body, _ = fetch(admin_client, admin_address + route.split('?')[0], fields)
            check(status == 200 and ('price' in admin_json('/configuration-state?formid=' + str(formid))['manifest']['configuration']['fields']) == shown, 'Price output not switched: ' + str(status) + ' ' + text(body)[:400])
        try:
            prices(False)
            page, tokens = start()
            result = models(tokens, 'water')
            equipment = post(dict(tokens, step='2', refresh='equipment', bergcold_choice=Page(result).choices['ZZZ-MEDIA-2100'], sku='', ausstattung=''))
            contact = review(tokens, equipment['equipmentHtml'], Page(result).choices['ZZZ-MEDIA-2100'], ['Standard-Komplettpaket MAG', 'Externe Bedientafel'])
            reset_rate()
            hidden_email = 'public-http-media-hidden-' + run + '@example.test'
            confirmation = post(dict(tokens, step='3', **CONTACT, email=hidden_email, privacy='1'))['formHtml']
            hidden = inquiry_by(hidden_email)
            for name, part in [('models', result), ('equipment', json.dumps(equipment, ensure_ascii=False)), ('review', contact), ('confirmation', confirmation), ('mail', [m for m in mails() if m and m['id'] == inquiry_id(confirmation) and hidden_email in m['html']][0]['html'])]:
                check('EUR' not in part and '12.600' not in part and '6.630' not in part and 'data-price=' not in part, 'Hidden prices shown in ' + name)
            check('Die Preise für Grundgerät und Ausstattung erhalten Sie mit unserem Angebot' in equipment['equipmentHtml'] and not re.search(r'data-equipment-price="\d', equipment['equipmentHtml']), 'Equipment answer without the no-price note or with prices')
            record = hidden['_selection']['bergcold_public']['equipment']
            check(record['prices_shown'] is False and all(entry['price'] is None for entry in record['selected']) and [entry['code'] for entry in record['selected'] if entry['status'] != 'package'] == ['MAG', 'RP'], 'Stored record with prices: ' + json.dumps(record['selected']))
        finally:
            prices(True)
        page, tokens = start()
        check('12.600,00 EUR' in models(tokens, 'water'), 'Prices not shown again')
        print('PASS: prices hidden by the selection administration: no amount in models, equipment answer (AJAX), review, confirmation, stored record or notification; shown again afterwards')

        # Reference cases sent in the browser (DE/EN, 390/768/1280 with shop styles), followed by their ID up to the quote draft.
        scenario = r"""
        (async function() {
          const frame = document.getElementById('workflow'), result = document.getElementById('result');
          function check(ok, message) { if(!ok) throw Error(message); }
          let phase = 'load';
          function wait(test) { return new Promise((resolve, reject) => {
            let n = 0; const timer = setInterval(() => { let ok = false; try { ok = test(); } catch(e) {} if(ok) { clearInterval(timer); resolve(); } else if(++n > 400) { clearInterval(timer); reject(Error('Timeout at ' + phase + ' / ' + diagnose())); } }, 50);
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
          const diagnose = () => { try { return form().getAttribute('data-current-step') + ' / ' + text(d().querySelector('[data-inquiry-notice], .alert')).slice(0, 300); } catch(e) { return String(e); } };
          const set = (name, value) => { const el = named(name); if(el.type === 'checkbox') el.checked = !!value; else el.value = value; el.dispatchEvent(new Event('change', {bubbles: true})); };
          const card = sku => d().querySelector('.select-catalog-suggestion[data-sku="' + sku + '"]').closest('article');
          const model = sku => d().querySelector('.select-catalog-suggestion[data-sku="' + sku + '"]');
          const section = () => d().querySelector('[data-inquiry-equipment-slot] .inquiry-equipment');
          const loading = () => w().jQuery(form()).data('equipment-loading');
          const option = title => d().querySelector('[data-inquiry-equipment-slot] [data-equipment-title="' + title + '"]');
          const total = () => text(d().querySelector('[data-equipment-total]'));
          const plans = [];
          // Delayed equipment answers (the request itself is the regular one).
          function control() {
            const $ = w().jQuery, original = $.ajax;
            $.ajax = function(options) {
              const plan = String(options.data || '').includes('refresh=equipment') ? (plans.shift() || {}) : {};
              const deferred = $.Deferred();
              setTimeout(() => original.call($, options).then(deferred.resolve, deferred.reject), plan.delay || 0);
              return deferred.promise();
            };
          }
          async function operating(medium) {
            set('einsatzbereich', '0');
            set('medium', medium === 'water' ? '0' : '1');
            if(medium !== 'water') { await wait(() => shown(named('glykol_typ'))); check(named('glykol_typ').options[0].value === '', 'Glycol type without a neutral first choice'); set('glykol_typ', medium); set('glykol_anteil', '30'); }
            else check(!shown(named('glykol_typ')) && !shown(named('glykol_anteil')), 'Glycol fields shown for water');
            // Decimal values are accepted as entered (no step mismatch), then the reference point is used.
            set('kuehlleistung', '20.5'); set('vorlauf_temp', '7.5');
            check(named('kuehlleistung').validity.valid && named('vorlauf_temp').validity.valid && named('kuehlleistung').value === '20.5', 'Decimal input refused');
            set('kuehlleistung', '20'); set('vorlauf_temp', '10'); set('umgebung_temp_max', '35');
            check(!shown(named('ruecklauf')) && !shown(named('volumenstrom')), 'Advanced operating conditions shown without being asked for');
            if(PRESSURE) {
              set('erweitert', true); await wait(() => shown(named('differenzdruck')));
              check(['spreizung', 'ruecklauf', 'volumenstrom', 'differenzdruck'].every(name => shown(named(name))) && text(named('ruecklauf').closest('.dw-field')).includes('°C') && text(named('volumenstrom').closest('.dw-field')).includes('m³/h') && d().querySelectorAll('.dw-field__description').length >= 2 && fits(), 'Advanced operating conditions incomplete');
              set('differenzdruck', '2');
            }
          }
          async function models(medium) {
            phase = 'models ' + medium;
            form().requestSubmit();
            await wait(() => step('2') && model('ZZZ-MEDIA-2100'));
            const values = EXPECTED[medium];
            check(text(card('ZZZ-MEDIA-2100')).includes(values.capacity + ' kW') && text(card('ZZZ-MEDIA-2100')).includes(values.flow), medium + ': model values ' + text(card('ZZZ-MEDIA-2100')).slice(0, 400));
          }
          try {
            await new Promise(resolve => { frame.onload = resolve; frame.src = TARGET; });
            await wait(() => w().jQuery && step('1'));
            check(w().innerWidth === VIEWPORT, 'Viewport ' + w().innerWidth);
            control();
            phase = 'operating data';
            check(indicator() === TEXT.step(1) && text(next()) === TEXT.showModels && d().body.textContent.split(INTRO).length === 2 && d().body.textContent.split(TITLE).length === 2, 'Step 1: ' + indicator());
            check(!form().querySelector('[name=pumpe], [name=geraeuschreduktion]'), 'Preliminary questions still asked');
            await operating(SWITCH ? 'pg' : MEDIUM);
            if(WIDE) check(beside('einsatzbereich', 'medium') && beside('kuehlleistung', 'vorlauf_temp') && beside('vorlauf_temp', 'umgebung_temp_max') && below('medium', 'kuehlleistung') && (MEDIUM === 'water' && !SWITCH || beside('glykol_typ', 'glykol_anteil') && below('medium', 'glykol_typ') && below('glykol_typ', 'kuehlleistung')), 'Columns of the operating data');
            else check(below('einsatzbereich', 'medium') && below('kuehlleistung', 'vorlauf_temp') && below('vorlauf_temp', 'umgebung_temp_max'), 'Narrow layout not in one column');
            check(text(named('kuehlleistung').closest('.dw-field')).includes('kW') && text(named('vorlauf_temp').closest('.dw-field')).includes('°C') && fits(), 'Units or overflow in step 1: ' + text(named('kuehlleistung').closest('.dw-field')) + ' / ' + text(named('vorlauf_temp').closest('.dw-field')) + ' / ' + d().documentElement.scrollWidth + ' > ' + w().innerWidth);
            if(STOP === 'step1') { result.textContent = 'PASS: shot'; return; }
            if(SWITCH) {
              // Propylene glycol first: model and equipment chosen, then back to the operating data and switched to ethylene glycol.
              await models('pg');
              model('ZZZ-MEDIA-2100').click();
              await wait(() => section() && !loading());
              phase = 'switch'; d().querySelector('.inquiry-bergcold-requirements [data-inquiry-back]').click();
              await wait(() => step('1') && named('glykol_typ').value === 'pg');
              set('glykol_typ', MEDIUM);
            }
            await models(MEDIUM);
            check(indicator() === TEXT.step(2) && text(next()) === TEXT.contact && !section() && fits(), 'Step 2 kept an earlier model or equipment: ' + indicator());
            // The last model of the list, reached at the bottom of a long page (a footer as in the site layout): before its slow
            // answer the loading note names it right below the chosen model, inside the viewport, announced once, "next" waits.
            phase = 'delayed answer';
            d().body.insertAdjacentHTML('beforeend', '<footer data-test-footer style="height:1200px"></footer>');
            plans.push({delay: 1500});
            const last = [...d().querySelectorAll('.select-catalog-suggestion')].pop();
            last.scrollIntoView({block: 'end'});
            last.click();
            const note = d().querySelector('.inquiry-equipment-loading'), place = note ? note.getBoundingClientRect() : null, chosen = d().querySelector('[data-inquiry-chosen]').getBoundingClientRect();
            check(note && text(note) === TEXT.loading(last.getAttribute('data-title')) && text(d().querySelector('[data-inquiry-equipment-status]')) === text(note) && place.top >= 0 && place.bottom <= w().innerHeight
              && place.top >= chosen.bottom && place.top - chosen.bottom < 40 && next().disabled && d().querySelector('[data-inquiry-equipment-slot]').getAttribute('aria-busy') === 'true' && d().activeElement === d().querySelector('[data-inquiry-chosen]'),
              'Loading note of the last model not visible: ' + JSON.stringify([text(note), place, chosen, w().innerHeight]));
            // A slow answer for an earlier click never replaces the equipment of the model chosen last.
            await new Promise(resolve => setTimeout(resolve, 100));
            model('ZZZ-MEDIA-2100').click();
            await wait(() => section() && !loading() && option('Premium-Paket'));
            await new Promise(resolve => setTimeout(resolve, 1800));
            check(option('Premium-Paket') && section().getAttribute('data-equipment-machine') !== 'ZZZ-MEDIA-2200' && text(section()).includes('Synthetic chiller 2100'), 'Delayed answer replaced the chosen equipment');
            phase = 'equipment';
            if(PACKAGE) option(PACKAGE).click();
            const itemized = d().querySelector('[data-equipment-itemized]'); if(itemized) itemized.open = true;
            d().querySelectorAll('[data-inquiry-equipment-slot] .inquiry-equipment-group').forEach(group => group.open = true);
            for(const [title, amount] of OPTIONS) { option(title).click(); if(amount) await wait(() => total() === amount); }
            await wait(() => total() === TOTAL);
            check(total() === TOTAL && text(d().querySelector('[data-equipment-total-label]')) === LABEL && fits(), 'Equipment total ' + total() + ' / ' + text(d().querySelector('[data-equipment-total-label]')));
            if(PRESSURE) check(text(option('Pumpe P3').closest('li')).includes(TEXT.suggested), 'Pump P3 not suggested: ' + text(option('Pumpe P3').closest('li')));
            if(STOP === 'step2') { result.textContent = 'PASS: shot'; return; }
            // Expired session before the contact step: the draft replays operating data, model and equipment.
            if(EXPIRE) { await new Promise(resolve => setTimeout(resolve, 400)); await fetch('/test/expire', {credentials: 'same-origin'}); }
            phase = 'contact';
            form().requestSubmit();
            await wait(() => step('3') && w().eval('inquiryResuming') !== true);
            const order = [...form().querySelectorAll('input:not([type=hidden]), select, textarea')].map(el => el.name).filter(name => name);
            check(indicator() === TEXT.step(3) && JSON.stringify(order) === JSON.stringify(['firma', 'ansprechpartner', 'email', 'telefon', 'plz', 'stadt', 'projektname', 'freitext_optionen', 'privacy']) && text(next()) === TEXT.send, 'Step 3: ' + JSON.stringify(order));
            check(text(d().querySelector('.inquiry-review')).includes(REVIEW) && fits(), 'Review: ' + text(d().querySelector('.inquiry-review')));
            if(WIDE) check(beside('plz', 'stadt') && box('stadt').width > box('plz').width * 1.8, 'Postcode and city not 4/8');
            if(BACK) {
              // Back from the contact details: model and equipment are restored, then forward again.
              phase = 'back'; d().querySelector('.inquiry-review [data-inquiry-back]').click();
              await wait(() => step('2') && section() && !loading());
              check(total() === TOTAL && model('ZZZ-MEDIA-2100').getAttribute('aria-pressed') === 'true', 'Back navigation lost model or equipment: ' + total());
              form().requestSubmit();
              await wait(() => step('3'));
            }
            check(form().querySelector('[name=privacy]').closest('.dw-field').querySelector('a[href="/datenschutz"]'), 'Privacy link missing');
            set('firma', 'Synthetic Cooling GmbH'); set('ansprechpartner', 'Synthetic Person'); set('email', EMAIL); set('plz', '12345'); set('stadt', 'Teststadt'); set('projektname', 'Testhalle'); set('freitext_optionen', 'Winterbetrieb bis -15 °C');
            named('privacy').checked = true;
            if(STOP === 'step3') { result.textContent = 'PASS: shot'; return; }
            phase = 'send';
            next().click(); next().click(); form().requestSubmit();
            await wait(() => !form() && /\d+/.test(text(d().body)));
            const number = /(?:Anfragenummer|inquiry number) (\d+)/.exec(text(d().body));
            check(number && text(d().body).includes(CONFIRMATION), 'Confirmation: ' + text(d().body).slice(0, 500));
            result.textContent = 'PASS: ' + number[1] + ' ' + MEDIUM;
          } catch(e) { result.textContent = 'FAIL: ' + e.message; }
        })();
        """
        words = {'de': {'showModels': 'Passende Modelle anzeigen', 'contact': 'Weiter zu den Kontaktdaten', 'send': 'Anfrage senden', 'step': 'Schritt %s von 3', 'suggested': 'Passend zu Ihrem angegebenen Differenzdruck von 2 bar.', 'loading': 'Ausstattung für %s wird geladen …'},
                 'en': {'showModels': 'Show matching models', 'contact': 'Continue to contact details', 'send': 'Send inquiry', 'step': 'Step %s of 3', 'suggested': 'Matches your stated differential pressure of 2 bar.', 'loading': 'Loading the equipment for %s …'}}

        def money(value, lang):
            return (de(value) if lang == 'de' else '{:,.2f}'.format(value)) + ' EUR'

        def number(value, lang):
            return de(value) if lang == 'de' else '{:,.2f}'.format(value)
        runs = {
            'eg': dict(width=1280, lang='de', medium='eg', switch=True, expire=True, pressure=False, package='Premium-Paket',
                       options=[('Externe Bedientafel', 12910), ('Wartungsvertrag', 0), ('Hydraulische Verrohrung', 0)], total=12910, label='Zwischensumme netto – weitere Ausstattung auf Anfrage',
                       review='Zwischensumme netto – weitere Ausstattung auf Anfrage 12.910,00 EUR Nicht im Betrag enthalten: Premium-Paket, Wartungsvertrag, Hydraulische Verrohrung.', confirmation='Zwischensumme netto der bepreisten Positionen: 12.910,00 EUR'),
            'water': dict(width=390, lang='de', medium='water', switch=False, expire=False, pressure=False, package='Standard-Komplettpaket MAG',
                          options=[('Externe Bedientafel', 19540)], total=19540, label='Gesamtpreis netto', review='Gesamtpreis netto 19.540,00 EUR', confirmation='Gesamtpreis netto: 19.540,00 EUR', back=True),
            'water-en': dict(width=1280, lang='en', medium='water', switch=False, expire=False, pressure=False, package='Standard-Komplettpaket MAG',
                             options=[], total=19230, label='Total net price', review='Total net price 19,230.00 EUR', confirmation='Total net price: 19,230.00 EUR', back=True),
            'pg': dict(width=768, lang='en', medium='pg', switch=False, expire=False, pressure=True, package='',
                       options=[('Pumpe P3', 14400)], total=14400, label='Total net price', review='Total net price 14,400.00 EUR', confirmation='Total net price: 14,400.00 EUR')}
        if shots:
            for stop in ['step1', 'step2', 'step3']:
                for width in [390, 768, 1280]:
                    runs['shot-' + stop + '-' + str(width)] = dict(runs['eg'], width=width, switch=False, expire=False, stop=stop)
        sent = {}
        for key, run_case in runs.items():
            lang, medium = run_case['lang'], run_case['medium']
            reset_rate()
            ip = 'media-' + key
            email = 'public-http-media-browser-' + key + '-' + run + '@example.test'
            expected = {name: {'capacity': number(fixture['expected'][CASES[name]]['capacity'], lang), 'flow': number(fixture['expected'][CASES[name]]['machine_flow'], lang) + ' m³/h'} for name in MEDIA}
            texts = 'Object.assign(' + json.dumps({k: v for k, v in words[lang].items() if k not in ['step', 'loading']}) + ', {' + ', '.join(k + ': n => ' + json.dumps(words[lang][k]) + '.replace("%s", n)' for k in ['step', 'loading']) + '})'
            replacements = {'TARGET': '/?ip=' + ip + ('&lang=en' if lang == 'en' else '') + '&styles=shop', 'TEXT': None, 'EXPECTED': expected, 'MEDIUM': medium, 'SWITCH': run_case['switch'], 'EXPIRE': run_case['expire'], 'PRESSURE': run_case['pressure'],
                            'PACKAGE': run_case['package'], 'OPTIONS': [[title, money(amount, lang) if amount else ''] for title, amount in run_case['options']], 'TOTAL': money(run_case['total'], lang), 'LABEL': run_case['label'],
                            'REVIEW': run_case['review'], 'BACK': run_case.get('back', False), 'CONFIRMATION': run_case['confirmation'], 'EMAIL': email, 'WIDE': run_case['width'] >= 768, 'STOP': run_case.get('stop', ''), 'INTRO': introduction.split('\n')[1], 'TITLE': 'Kaltwassersatz auslegen und anfragen', 'VIEWPORT': run_case['width']}
            body = scenario
            for name in sorted(replacements, key=len, reverse=True):
                body = body.replace(name, texts if name == 'TEXT' else json.dumps(replacements[name], ensure_ascii=False))
            height = 2400 if run_case.get('stop') else 900
            (work / 'public-browser.html').write_text('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0}iframe{width:' + str(run_case['width']) + 'px;height:' + str(height - 40) + 'px;border:0;display:block}pre{white-space:pre-wrap;margin:0;height:40px;overflow:hidden}</style><pre id="result">PENDING</pre><iframe id="workflow"></iframe><script>' + body + '</script>')
            args = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--user-data-dir=' + str(work / ('chrome-' + ip + '-' + run)), '--window-size=' + str(max(run_case['width'], 500)) + ',' + str(height), '--virtual-time-budget=90000', '--hide-scrollbars']
            if run_case.get('stop'):
                subprocess.run(args + ['--force-device-scale-factor=1', '--screenshot=' + str(shots / ('shop-' + run_case['stop'] + '-' + str(run_case['width']) + '.png')), public_address + '/browser'], capture_output=True, text=True, timeout=240)
                continue
            browser = subprocess.run(args + ['--dump-dom', public_address + '/browser'], capture_output=True, text=True, timeout=240)
            marker = html.unescape(browser.stdout.split('<pre id="result">', 1)[-1].split('</pre>', 1)[0])
            print(str(run_case['width']) + 'px ' + lang + ' ' + key + ': ' + marker)
            check(browser.returncode == 0 and marker.startswith('PASS:'), 'Browser reference case failed: ' + key)
            sent[key] = (int(marker.split()[1]), email)
            check(inquiry_by(email)['_selection']['bergcold_public']['equipment']['totals']['known'] == '{:.4f}'.format(run_case['total']), key + ': stored total')
        values = fixture['expected']
        follow(sent['eg'][0], sent['eg'][1], {'mail': ['Wasser/Glykol', 'Ethylenglykol', '30 %', de(values['ethylene_glycol_water']['capacity']) + ' kW', '(' + de(values['ethylene_glycol_water']['reserve']) + ' kW)', de(values['ethylene_glycol_water']['required_flow']) + ' m³/h', 'Premium-Paket (PREM) – Preis auf Anfrage', '12.910,00 EUR'],
                                              'internal': ['× 0.97 · fixture:media:eg', 'fluid_ethylene_glycol_water', de(values['water']['capacity']) + ' kW', 'Hydraulische Verrohrung (PIPE) – Preis auf Anfrage']})
        follow(sent['water'][0], sent['water'][1], {'mail': ['Standard-Komplettpaket MAG (MAG) – + 6.630,00 EUR', 'Externe Bedientafel (RP) – + 310,00 EUR', '19.540,00 EUR', de(values['water']['capacity']) + ' kW', de(values['water']['required_flow']) + ' m³/h'],
                                                    'internal': ['Wasser', de(values['water']['machine_flow']) + ' m³/h (5 K)']})
        follow(sent['pg'][0], sent['pg'][1], {'mail': ['Propylenglykol', de(values['propylene_glycol_water']['capacity']) + ' kW', 'Pumpe P3', '14.400,00 EUR'], 'internal': ['× 0.96 · fixture:media:pg', 'fluid_propylene_glycol_water', '2 bar']})
        check('Glykolkorrektur' not in json.dumps(admin_json('/inquiry-view?id=' + str(sent['water'][0]))['summary'], ensure_ascii=False), 'Water inquiry with a glycol correction')
        # List 09 is imported between sending and taking over (the import of the option administration): P3 only changed its
        # group, PREM got another content (IP3, LTA and ETV instead of P3) and a price, the MAG package only a new group title.
        imported = admin_json('/import-options?list=09', {})
        check(imported == {'created': 6, 'removed': 0}, 'List 09 import: ' + json.dumps(imported))
        # The browser-sent reference inquiries, each followed by its ID through the regular takeover: one draft per inquiry, the
        # documented amounts kept, today's deviations shown separately and open prices blocking finalization.
        quotes = int(sql('SELECT COUNT(*) FROM quote', True)[0][0])
        drafts = {}
        for key in ['eg', 'water', 'pg']:
            drafts[key] = take_over(sent[key][0], csrf)
            again = fetch(admin_client, admin_address + '/contacts/inquiry/createquote/id/' + str(sent[key][0]), {'_csrf': csrf})
            check(again[0] == 302 and again[2]['Location'].endswith('/id/' + str(drafts[key])), 'Repeated takeover created another quote')
            check(admin_json('/inquiry-view?id=' + str(sent[key][0]))['quoteid'] == drafts[key], key + ': inquiry not linked to its draft')
        check(int(sql('SELECT COUNT(*) FROM quote', True)[0][0]) == quotes + 3, 'Takeover created more than one quote per inquiry')
        eg = quote(drafts['eg'])
        main = [p for p in eg['positions'] if not p['masterid']]
        subs = [(p['sku'], p['price']) for p in eg['positions'] if p['masterid']]
        check(len(main) == 1 and (main[0]['sku'], main[0]['price']) == ('ZZZ-MEDIA-2100', '12600.0000') and subs == [('PREM', '0.0000'), ('RP', '310.0000'), ('WVT', '0.0000'), ('PIPE', '0.0000')]
              and all(p['masterid'] == main[0]['id'] for p in eg['positions'][1:]) and eg['quote']['subtotal'] == '12910.0000' and eg['quote']['contactid'] != '0', 'EG quote draft: ' + json.dumps(eg['positions']))
        # The list 05 inquiry does not look like a list 09 one: the internal notes name the documented and today's version of the
        # premium package; its position text (printed, also without prices) names only the requested contents.
        premium = [p['description'] for p in eg['positions'] if p['sku'] == 'PREM'][0]
        check(all(part in eg['quote']['notes'] for part in ['Angefragt: Premium-Paket (PREM) – Preis auf Anfrage', 'Enthält: Pumpe P3, Schmutzfänger AF1P, Füllarmatur KFA, Kappenventil KCF', 'Heute: Premium-Paket (PREM) – 15.270,00 EUR', 'Pumpe IP3', 'Entlüftungsventil ETV', 'Inhalt geändert'])
              and premium == 'Enthält: Pumpe P3, Schmutzfänger AF1P, Füllarmatur KFA, Kappenventil KCF', 'Premium package after list 09: ' + premium + ' / ' + eg['quote']['notes'])
        check(len(eg['errors']) == 3 and all('kein Preis' in error for error in eg['errors']) and 'Ausstattung auf Anfrage: Wartungsvertrag, Hydraulische Verrohrung.' in eg['quote']['notes'] and '6.390,00 EUR' in eg['quote']['notes'], 'Open prices do not block finalizing: ' + json.dumps(eg['errors'], ensure_ascii=False) + eg['quote']['notes'])
        water = quote(drafts['water'])
        check([(p['sku'], p['price']) for p in water['positions']] == [('ZZZ-MEDIA-2100', '12600.0000'), ('MAG', '6630.0000'), ('RP', '310.0000')] and water['quote']['subtotal'] == '19540.0000' and not water['errors'], 'Water quote draft: ' + json.dumps(water['positions']) + json.dumps(water['errors'], ensure_ascii=False))
        # Propylene glycol: medium, P3 after its pure group change at the documented 1,800 (today 1,790 named), quantity and amount.
        pg = quote(drafts['pg'])
        positions = [(p['sku'], p['price'], p['quantity']) for p in pg['positions']]
        check(positions == [('ZZZ-MEDIA-2100', '12600.0000', '1.0000'), ('P3', '1800.0000', '1.0000')] and pg['quote']['subtotal'] == '14400.0000' and not pg['errors'] and 'Propylenglykol' in pg['positions'][0]['description']
              and 'Angefragt: 1.800,00 EUR, aktuell: 1.790,00 EUR' in pg['quote']['notes'] and pg['positions'][1]['masterid'] == pg['positions'][0]['id'], 'PG quote draft: ' + json.dumps(pg['positions'], ensure_ascii=False) + json.dumps(pg['errors'], ensure_ascii=False))
        check(admin_json('/import-options?list=05', {})['removed'] == 6, 'List 05 not restored')
        print('PASS: browser-sent water, ethylene and propylene glycol inquiries followed by ID (confirmation, notification, internal view, customer, link) and taken over after the list 09 import: water 19,540; PG 14,400 with P3 continued after its group change; EG 12,910 with 1 main + 4 sub positions, the premium package as documented and today\'s version and 3 open prices blocking finalization; one draft per inquiry')
        # Follow-up questions of the chosen equipment with list 09 (synthetic features: winter on LTA, which PREM contains while
        # keeping its pump reference IP3; piping on PIPE; service on WVT): asked in the contact step only for features of the
        # verified choice, dropped with them, ignored when posted for an inactive feature, documented once and shown in the
        # notification, the internal view and the quote takeover.
        check(admin_json('/import-options?list=09', {}) == {'created': 6, 'removed': 0}, 'List 09 not imported for the questions')
        config = json.loads(stored()['fields'])
        questions = [dict(name='winter_temp', type='number', label='Tiefste Außentemperatur im Winter', unit='°C', attribs={'step': 'any'}),
                     dict(name='leitung', type='text', label='Leitungslänge und Anschlusspunkte'),
                     dict(name='einsatzort', type='textarea', label='Einsatzort (Adresse der Anlage)')]
        notes = [field['name'] for field in config['3']].index('freitext_optionen')
        config['3'] = config['3'][:notes] + questions + config['3'][notes:]
        config['_settings']['selection']['equipment']['questions'] = [{'feature': 'winter', 'fields': ['winter_temp']}, {'feature': 'piping', 'fields': ['leitung']}, {'feature': 'service', 'fields': ['einsatzort']}]
        original_fields = stored()['fields']
        sql("UPDATE shopinquiryform SET fields = UNHEX('" + json.dumps(config, ensure_ascii=False).encode().hex() + "') WHERE id = " + str(formid))
        sql("UPDATE itemopt o JOIN item i ON i.id = o.parentid SET o.technicalref = CASE o.sku WHEN 'PREM' THEN 'hydraulic_pump:IP3' WHEN 'LTA' THEN 'winter' WHEN 'PIPE' THEN 'piping' WHEN 'WVT' THEN 'service' END"
            " WHERE i.sku = 'ZZZ-MEDIA-2100' AND i.clientid = 500 AND o.clientid = 500 AND o.sku IN ('PREM', 'LTA', 'PIPE', 'WVT') AND o.deleted = 0")
        try:
            def contact_step(lang, titles):
                page, tokens = start(lang)
                result = models(tokens, 'water')
                choice = Page(result).choices['ZZZ-MEDIA-2100']
                equipment = post(dict(tokens, step='2', refresh='equipment', bergcold_choice=choice, sku='', ausstattung=''))['equipmentHtml']
                return tokens, choice, equipment, post(dict(tokens, step='2', bergcold_choice=choice, sku='', ausstattung=choice_value(equipment, titles)))['formHtml']
            tokens, choice, equipment, contact = contact_step('', ['Premium-Paket'])
            check(contact.count('name="winter_temp"') == 1 and 'name="leitung"' not in contact and 'name="einsatzort"' not in contact and 'Zu Winterbetrieb fragen wir unten kurz nach' in text(contact)
                  and contact.index('name="winter_temp"') < contact.index('name="freitext_optionen"'), 'PREM: winter question not asked once before the notes: ' + json.dumps(re.findall(r'name="([a-z_]+)"', contact)) + ' ' + text(contact)[:900])

            def change(titles, **answers):
                """Back from the contact step (with its answers) and another verified equipment."""
                post(dict(tokens, step='3', **CONTACT, email='', privacy='', back='1', **answers))
                return post(dict(tokens, step='2', bergcold_choice=choice, sku='', ausstattung=choice_value(equipment, titles)))['formHtml']
            # Premium, individual without the winter content, the winter content alone, the standard package: 1, 0, 1, 0 winter
            # blocks; the answer given with the premium package does not come back.
            individual = change(['Pumpe P3', 'Schmutzfänger AF1P', 'Hydraulische Verrohrung'], winter_temp='-23')
            lta = change(['Pumpe P3', 'Leitungsanschluss LTA'])
            standard = change(['Standard-Komplettpaket MAG'])
            blocks = [page.count('name="winter_temp"') for page in [contact, individual, lta, standard]]
            check(blocks == [1, 0, 1, 0] and 'value="-23"' not in lta and 'name="leitung"' in individual and 'Verrohrung und Montage' in text(individual) and 'Zu Winterbetrieb' not in text(standard),
                  'Winter blocks along PREM, individual, LTA, MAG: ' + json.dumps(blocks))
            # PREM with the maintenance contract, sent with an answer to the inactive piping question.
            final = change(['Premium-Paket', 'Wartungsvertrag'])
            check(final.count('name="einsatzort"') == 1 and final.count('name="winter_temp"') == 1 and 'name="leitung"' not in final and 'value="-23"' not in final, 'PREM with maintenance: questions not asked once each')
            reset_rate()
            email = 'public-http-media-questions-' + run + '@example.test'
            confirmation = post(dict(tokens, step='3', **CONTACT, winter_temp='-15', einsatzort='Werk 2, Halle 4', leitung='Leitungsweg 47 m', email=email, privacy='1'))['formHtml']
            number = inquiry_id(confirmation)
            data = inquiry_by(email)
            checks = data['_selection']['bergcold_public']['equipment']['checks']
            check('leitung' not in data and str(data.get('winter_temp')) in ['-15', '-15.0'] and [c['feature'] for c in checks] == ['winter', 'service'] and checks[0]['options'] == ['Leitungsanschluss LTA']
                  and checks[1]['options'] == ['Wartungsvertrag'] and checks[0]['answered'] == ['winter_temp'], 'Stored questions: ' + json.dumps([checks, {k: data.get(k) for k in ['leitung', 'winter_temp', 'einsatzort']}], ensure_ascii=False))
            view = follow(number, email, {'mail': ['Angaben zur gewählten Ausstattung', 'Tiefste Außentemperatur im Winter', '-15 °C', 'Werk 2, Halle 4', 'Leitungsanschluss LTA'],
                                          'internal': ['Winterbetrieb gemeinsam prüfen', 'Einsatzort und gewünschten Termin']})
            mail = [m for m in mails() if m and m['id'] == number][0]['html']
            check(all(part not in mail for part in ['Leitungsweg', '-23 °C', 'Winterbetrieb gemeinsam prüfen']), 'Notification shows a dropped or inactive answer or an internal review point')
            # Taken over: the answers reach the printed machine text and the internal notes, the review points only the notes;
            # the dropped and the inactive answer reach neither.
            draft = quote(take_over(number, csrf))
            machine = [p for p in draft['positions'] if not p['masterid']][0]['description']
            printed = json.dumps(draft['positions'], ensure_ascii=False)
            check('Tiefste Außentemperatur im Winter: -15 °C' in machine and 'Werk 2, Halle 4' in machine and 'Winterbetrieb gemeinsam prüfen' in draft['quote']['notes'] and 'Winterbetrieb gemeinsam prüfen' not in printed
                  and all(part not in printed + draft['quote']['notes'] for part in ['Leitungsweg', '-23 °C']), 'Takeover of the questions: ' + machine + ' / ' + draft['quote']['notes'])
            # Contact step with its questions on a phone, a tablet and a desktop, German and English (outside the repository).
            if shots:
                for lang in ['', 'en']:
                    _, _, _, contact = contact_step(lang, ['Premium-Paket', 'Wartungsvertrag'])
                    page = request('/?styles=shop' + ('&lang=en' if lang else ''))[1]
                    (work / 'public-browser.html').write_text(page[:page.index('<div id="form-container">')] + contact[contact.index('<div id="form-container">'):] + page[page.rindex('<link rel="stylesheet" href="/bootstrap.css">'):])
                    for width in [390, 768, 1280]:
                        subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--no-first-run', '--hide-scrollbars', '--force-device-scale-factor=1', '--window-size=' + str(width) + ',1800',
                                        '--user-data-dir=' + str(work / ('chrome-questions-' + run)), '--screenshot=' + str(shots / ('questions-' + (lang or 'de') + '-' + str(width) + '.png')), public_address + '/browser'], capture_output=True, timeout=120)
            print('PASS: follow-up questions with list 09 asked only for chosen features (PREM, individual, LTA, MAG: 1, 0, 1, 0 winter blocks), once per feature, dropped with their option, inactive answers ignored, documented, shown and taken over')
        finally:
            sql("UPDATE shopinquiryform SET fields = UNHEX('" + original_fields.encode().hex() + "') WHERE id = " + str(formid))
            sql("UPDATE itemopt SET technicalref = NULL WHERE sku IN ('LTA', 'PIPE', 'WVT') AND clientid = 500 AND technicalref IN ('winter', 'piping', 'service')")
            check(admin_json('/import-options?list=05', {})['removed'] == 6, 'List 05 not restored after the questions')
        # Several containers of a glycol delivery (list 09 with EG20, a ready mix of 30 % by mass in 20 l containers at 135.80
        # orderable in a number, and the concentrate EGK): chosen and counted with the keyboard in a real browser (German and
        # English, phone, tablet, desktop), corrected, kept on the way back, not carried to another model, sent, documented,
        # mailed, shown internally and taken over with the number.
        check(admin_json('/import-options?list=glycol', {}) == {'created': 8, 'removed': 0}, 'List 09 with glycol deliveries not imported')
        try:
            words = {'de': dict(quantity='Anzahl Gebinde', line='3 × 20 l = 60 l · 3 × 135,80 EUR = 407,40 EUR', one='1 × 20 l = 20 l · 1 × 135,80 EUR = 135,80 EUR', total='19.637,40 EUR', review='3 × Ethylenglykol 30 % 20 l', confirmation='19.637,40 EUR'),
                     'en': dict(quantity='Number of containers', line='3 × 20 l = 60 l · 3 × 135.80 EUR = 407.40 EUR', one='1 × 20 l = 20 l · 1 × 135.80 EUR = 135.80 EUR', total='19,637.40 EUR', review='3 × Ethylenglykol 30 % 20 l', confirmation='19,637.40 EUR')}
            helpers = """
              window.t = el => (el ? el.textContent : '').replace(/\\s+/g, ' ').trim();
              window.f = () => document.querySelector('#inquiry-form');
              window.named = name => f().querySelector('[name="' + name + '"]:not([type=hidden])') || f().querySelector('[name="' + name + '"]');
              window.put = (name, value) => { const el = named(name); if(el.type === 'checkbox') el.checked = !!value; else el.value = value; el.dispatchEvent(new Event('change', {bubbles: true})); };
              window.section = () => document.querySelector('[data-inquiry-equipment-slot] .inquiry-equipment');
              window.ready = () => section() && !jQuery(f()).data('equipment-loading');
              window.option = title => document.querySelector('[data-inquiry-equipment-slot] [data-equipment-title="' + title + '"]');
              window.amount = () => option('Ethylenglykol 30 % 20 l').closest('li').querySelector('[data-equipment-quantity]');
              window.row = () => amount().closest('[data-equipment-quantity-row]');
              window.hidden = () => named('ausstattung').value;
              window.fits = () => document.documentElement.scrollWidth <= window.innerWidth;
              if(!window.posted) {
                window.posted = [];
                const original = jQuery.ajax;
                jQuery.ajax = function(options) { if(String(options.data || '').includes('refresh=equipment')) posted.push(decodeURIComponent(String(options.data))); return original.apply(this, arguments); };
              }
              true;"""
            sent_containers = None
            for lang, width in [('de', 390), ('en', 768), ('de', 1280), ('en', 390), ('de', 768), ('en', 1280)]:
                w = words[lang]
                reset_rate()
                chrome = Chrome(width)
                try:
                    chrome.call('Page.navigate', {'url': public_address + '/?ip=containers-' + lang + str(width) + '&styles=shop' + ('&lang=en' if lang == 'en' else '')})
                    chrome.wait("window.jQuery && document.querySelector('#inquiry-form[data-current-step=\"1\"]')", 'Shop form not loaded')
                    chrome.js(helpers)
                    check(chrome.js('window.innerWidth') == width, 'Viewport ' + str(chrome.js('window.innerWidth')))
                    chrome.js("put('einsatzbereich', '0'); put('medium', '1'); true")
                    chrome.wait("named('glykol_typ').offsetParent", 'Glycol fields not shown')
                    chrome.js("put('glykol_typ', 'eg'); put('glykol_anteil', '30'); put('kuehlleistung', '20'); put('vorlauf_temp', '10'); put('umgebung_temp_max', '35'); f().requestSubmit(); true")
                    chrome.wait("f().getAttribute('data-current-step') === '2' && document.querySelector('.select-catalog-suggestion[data-sku=\"ZZZ-MEDIA-2100\"]')", 'Models not shown')

                    def choose():
                        chrome.js("document.querySelector('.select-catalog-suggestion[data-sku=\"ZZZ-MEDIA-2100\"]').click(); true")
                        chrome.wait('ready() && option("Ethylenglykol 30 % 20 l")', 'Equipment of 2100 not loaded')
                        chrome.js("option('Standard-Komplettpaket MAG').click(); document.querySelectorAll('[data-inquiry-equipment-slot] details').forEach(d => d.open = true); option('Ethylenglykol 30 % 20 l').focus(); true")
                        check(chrome.js('row().hidden && amount().disabled && !hidden().includes("x")'), 'Container number shown before the delivery is chosen')
                        # Space chooses the delivery, Tab moves to its number (1), typing 3 replaces it.
                        chrome.press('Space')
                        chrome.wait('option("Ethylenglykol 30 % 20 l").checked && !row().hidden', 'Delivery not chosen with the space key')
                        check(chrome.js('amount().value') == '1' and chrome.js('t(row().querySelector("[data-equipment-quantity-line]"))') == w['one'], 'One container line: ' + str(chrome.js('t(row())')))
                        chrome.press('Tab')
                        check(chrome.js('document.activeElement === amount()'), 'Tab does not reach the container number')
                        chrome.js('amount().select(); true')
                        chrome.type('3')
                        chrome.wait('amount().value === "3" && hidden().endsWith("x3")', 'Container number not typed')
                    choose()
                    # Another model: the posted earlier choice carries no container number.
                    chrome.js("document.querySelector('.select-catalog-suggestion[data-sku=\"ZZZ-MEDIA-2200\"]').click(); true")
                    chrome.wait('ready() && posted.length && !option("Ethylenglykol 30 % 20 l")', 'Equipment of 2200 not loaded')
                    check(chrome.js('posted[posted.length - 1].includes("ausstattung=") && !/x[0-9]/.test(posted[posted.length - 1].split("ausstattung=")[1].split("&")[0])'), 'Container number carried to another model')
                    choose()
                    check(chrome.js('t(row().querySelector("[data-equipment-quantity-line]"))') == w['line'] and chrome.js('t(document.querySelector("[data-equipment-total]"))') == w['total'] and chrome.js('t(row().querySelector("label"))') == w['quantity']
                          and chrome.js('amount().getAttribute("aria-describedby") === row().querySelector("[data-equipment-quantity-line]").id') and chrome.js('fits()'), 'Container line or total: ' + str(chrome.js('t(row())')) + ' / ' + str(chrome.js('t(document.querySelector("[data-equipment-total]"))')))
                    # Zero is not a number of containers: the form keeps the step and counts one.
                    chrome.js('amount().select(); true')
                    chrome.type('0')
                    chrome.press('Enter')
                    time.sleep(.5)
                    check(chrome.js('!amount().validity.valid && f().getAttribute("data-current-step") === "2" && !hidden().includes("x")'), 'Zero containers accepted')
                    chrome.js('amount().select(); true')
                    chrome.type('3')
                    chrome.wait('hidden().endsWith("x3") && amount().validity.valid', 'Corrected number not taken')
                    if shots:
                        chrome.js('row().scrollIntoView({block: "center"}); true')
                        chrome.screenshot(shots / ('containers-step2-' + lang + '-' + str(width) + '.png'))
                    # Enter in the number continues to the contact step; the review names the number and the total.
                    chrome.press('Enter')
                    chrome.wait("f().getAttribute('data-current-step') === '3' && document.querySelector('.inquiry-review')", 'Contact step not reached with Enter')
                    review = chrome.js("t(document.querySelector('.inquiry-review'))")
                    check(w['review'] in review and w['total'] in review, 'Review of the containers: ' + review)
                    if shots:
                        chrome.screenshot(shots / ('containers-step3-' + lang + '-' + str(width) + '.png'))
                    # Back: the number is kept; deselected and chosen again it starts at 1.
                    chrome.js("document.querySelector('.inquiry-review [data-inquiry-back]').click(); true")
                    chrome.wait("f().getAttribute('data-current-step') === '2' && ready() && option('Ethylenglykol 30 % 20 l').checked", 'Back navigation lost the delivery')
                    chrome.js(helpers)
                    check(chrome.js('amount().value') == '3' and chrome.js('t(row().querySelector("[data-equipment-quantity-line]"))') == w['line'], 'Back navigation lost the container number')
                    chrome.js("option('Ethylenglykol 30 % 20 l').focus(); true")
                    chrome.press('Space')
                    chrome.wait('row().hidden && !hidden().includes(option("Ethylenglykol 30 % 20 l").getAttribute("data-equipment-option"))', 'Deselected delivery kept its number')
                    chrome.press('Space')
                    chrome.wait('!row().hidden && amount().value === "1" && !hidden().includes("x")', 'Chosen again with an earlier number')
                    chrome.press('Tab')
                    chrome.js('amount().select(); true')
                    chrome.type('3')
                    chrome.wait('hidden().endsWith("x3")', 'Number not typed again')
                    chrome.press('Enter')
                    chrome.wait("f().getAttribute('data-current-step') === '3' && named('firma')", 'Contact step not reached again')
                    if sent_containers is None and lang == 'de':
                        email = 'public-http-media-containers-' + run + '@example.test'
                        reset_rate()
                        chrome.js("put('firma', 'Synthetic Cooling GmbH'); put('ansprechpartner', 'Synthetic Person'); put('email', " + json.dumps(email) + "); put('plz', '12345'); put('stadt', 'Teststadt'); named('privacy').checked = true; f().requestSubmit(); true")
                        chrome.wait("!document.querySelector('#inquiry-form') && /\\d+/.test(document.body.textContent)", 'Inquiry with containers not sent')
                        confirmation = chrome.js('t(document.body)')
                        check(w['confirmation'] in confirmation, 'Confirmation of the containers: ' + confirmation[:600])
                        sent_containers = (inquiry_id(confirmation), email)
                finally:
                    chrome.close()
            print('PASS: glycol containers chosen and counted with the keyboard (space, tab, typing, enter; DE/EN at 390/768/1280): line 3 x 20 l = 60 l and 3 x 135.80 = 407.40, total 19,637.40, zero refused, kept on the way back, reset to 1 after deselection, not carried to another model')
            number, email = sent_containers
            selected = {e['code']: e for e in inquiry_by(email)['_selection']['bergcold_public']['equipment']['selected']}
            check(selected['EG20']['quantity'] == '3.0000' and selected['EG20']['price'] == '135.8000' and inquiry_by(email)['_selection']['bergcold_public']['equipment']['totals']['known'] == '19637.4000', 'Stored containers: ' + json.dumps(selected.get('EG20')))
            follow(number, email, {'mail': ['Ethylenglykol 30 % 20 l (EG20) – + 3 × 135,80 EUR = 407,40 EUR', 'Gebinde: 3 × 20 l = 60 l', '19.637,40 EUR'], 'internal': ['Gebinde: 3 × 20 l = 60 l', '+ 3 × 135,80 EUR = 407,40 EUR']})
            # The text part of the notification is the HTML without tags (DEEC email helper).
            plain = text([m for m in mails() if m and m['id'] == number][0]['html'])
            check('+ 3 × 135,80 EUR = 407,40 EUR · Zubehör, lose geliefert · Fertigmischung 30 Massen-% · Gebinde: 3 × 20 l = 60 l' in plain and '19.637,40 EUR' in plain, 'Text of the container notification: ' + plain[:900])
            draft = quote(take_over(number, csrf))
            positions = {p['sku']: p for p in draft['positions']}
            check(positions['EG20']['quantity'] == '3.0000' and positions['EG20']['price'] == '135.8000' and draft['quote']['subtotal'] == '19637.4000' and not draft['errors'] and 'Gebinde: 3 × 20 l = 60 l' in positions['EG20']['description'],
                  'Takeover of the containers: ' + json.dumps([positions.get('EG20'), draft['quote']['subtotal'], draft['errors']], ensure_ascii=False))
            print('PASS: three glycol containers sent from the browser, stored, notified, shown internally and taken over (3 x 135.80, 19,637.40)')
        finally:
            check(admin_json('/import-options?list=05', {})['removed'] == 8, 'List 05 not restored after the containers')
    finally:
        if permission:
            sql("UPDATE permission SET sales = " + ("UNHEX('" + permission[1] + "')" if permission[1] else 'NULL') + " WHERE id = " + permission[0])
        for server in servers:
            server.terminate()
