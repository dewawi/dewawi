"""Chromium check of the campaign edit page: auto-save feedback, sender errors and contact tabs.

Started by campaign-security-db.py, which renders the real edit page and records the real controller responses.
"""
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import base64
import importlib.util
import json
import mimetypes
import os
from pathlib import Path
import sys
import threading
import urllib.parse

sys.dont_write_bytecode = True
root = Path(__file__).resolve().parents[2]
work = Path(sys.argv[1]).resolve()
if not work.name.startswith('dewawi-campaign-security-') or not (work / 'ui/responses.json').is_file():
    raise SystemExit('Only isolated campaign test fixtures are accepted')
spec = importlib.util.spec_from_file_location('campaign_security_browser', root / 'tests/site/accessibility-http.py')
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)
responses = json.loads((work / 'ui/responses.json').read_text())
scripts = ['library/jQuery/jquery-4.1.0.min.js', 'library/jQuery/formatCurrency/jquery.formatCurrency-1.4.0.min.js', 'library/jQuery/datepicker/datepicker.js', 'library/jQuery/jquery.autosize.min.js', 'js/global.js']


def page(name: str) -> bytes:
    body = (work / 'ui' / name).read_text()
    return f'''<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="dewawi-csrf-token" content="fixture-token"><link rel="stylesheet" href="/css/ui.css">
<script>var baseUrl='',language='en-US',module='campaigns',controller='campaign',action='edit',id=501,cookiePath='/';
window.fixtureErrors=[];addEventListener('error',e=>fixtureErrors.push(e.message));</script></head><body>
<div id="messages"></div><div class="edit">{body}</div>
{''.join(f'<script src="/{script}"></script>' for script in scripts)}<script>$(function(){{window.fixtureReady=true;}});</script></body></html>'''.encode()


class Handler(BaseHTTPRequestHandler):
    calls = []

    def log_message(self, *args):
        pass

    def send(self, status, body, mime):
        self.send_response(status)
        self.send_header('Content-Type', mime)
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        path = urllib.parse.urlsplit(self.path).path.lstrip('/')
        if path in ('allowed', 'restricted', 'mailbox'):
            self.send(200, page(f'edit-{path}.html'), 'text/html; charset=utf-8')
            return
        file = (root / path).resolve()
        if path.startswith(('library/', 'js/', 'css/')) and file.is_relative_to(root) and file.is_file():
            self.send(200, file.read_bytes(), mimetypes.guess_type(file.name)[0] or 'application/octet-stream')
        else:
            self.send(404, b'', 'text/plain')

    def do_POST(self):
        values = urllib.parse.parse_qs(self.rfile.read(int(self.headers['Content-Length'])).decode(), keep_blank_values=True)
        Handler.calls.append((self.path, values, self.headers.get('X-DEWAWI-CSRF')))
        key = '&'.join(f'{name}={value[0]}' for name, value in values.items())
        if self.path == '/campaigns/campaign/edit/id/501' and key in responses:
            self.send(200, responses[key].encode(), 'application/json')
        else:
            self.send(500, b'{"ok":false}', 'application/json')


def field_state(driver, name: str) -> dict:
    return driver.execute('''var $f = $('[name="' + arguments[0] + '"]').first(), $e = $f.data('dw-field-error'), r = $e ? $e[0].getBoundingClientRect() : null;
        return {invalid: $f.hasClass('is-invalid'), aria: $f.attr('aria-invalid') || '', unsaved: $f.is('[data-autosave-unsaved]'), message: $e ? $e.text() : '',
            visible: !!r && r.width > 0 && r.left >= 0 && r.right <= window.innerWidth, danger: $('#messages .dw-alert--danger').length};''', [name])


def change(driver, name: str, value: str) -> dict:
    Handler.calls.clear()
    driver.execute("$('[name=\"' + arguments[0] + '\"]').first().val(arguments[1]).trigger('change')", [name, value])
    assert Handler.calls and Handler.calls[-1][0] == '/campaigns/campaign/edit/id/501' and Handler.calls[-1][1] == {name: [value]}, Handler.calls
    assert Handler.calls[-1][2] == 'fixture-token', 'Auto-save request lost the CSRF token'
    return field_state(driver, name)


server = ThreadingHTTPServer(('127.0.0.1', 0), Handler)
threading.Thread(target=server.serve_forever, daemon=True).start()
screenshots = os.environ.get('DEWAWI_SCREENSHOT_DIR')
driver = None
checks = 0
try:
    driver = browser.WebDriver()
    for width in [1280, 390]:
        driver.emulate_viewport(width)
        driver.navigate(f'http://127.0.0.1:{server.server_port}/restricted')
        driver.wait('return window.fixtureReady === true')
        tabs = driver.execute("return $('.dw-tabs__link').map(function(){return this.getAttribute('href');}).get();")
        assert tabs == ['#taboverview', '#tabmessages', '#tabfiles'], tabs
        assert not driver.execute('return $("#campaign-recipients, #campaign-errors").length'), 'Contact data containers rendered without permission'
        # Copy and reply addresses are read-only with their reason beside them; subject and body stay editable.
        driver.execute("$('.dw-tabs__link[href=\"#tabmessages\"]').trigger('click')")
        fields = driver.execute('''return ['cc', 'bcc', 'replyto', 'subject'].map(function (name) {
            var $f = $('#emailmessage [name="' + name + '"]').first(), $d = $f.closest('.dw-field').find('.dw-field__description'), r = $d.length ? $d[0].getBoundingClientRect() : null;
            return {name: name, readonly: $f.prop('readOnly'), text: $d.text(), visible: !!r && r.width > 0 && r.height > 0 && r.left >= 0 && r.right <= window.innerWidth};
        }).concat([{overflow: document.documentElement.scrollWidth > window.innerWidth}]);''')
        assert all(field['readonly'] for field in fields[:3]) and not fields[0]['text'] and not fields[1]['text'], fields
        assert fields[2]['text'].startswith('Only users who may view contacts can change CC, BCC and') and fields[2]['visible'], fields
        assert not fields[3]['readonly'] and not fields[3]['text'] and not fields[4]['overflow'], fields
        if screenshots:
            driver.execute("document.querySelector('#emailmessage [name=bcc]').scrollIntoView({block: 'center'});")
            Path(screenshots, f'campaign-copy-restricted-{width}.png').write_bytes(base64.b64decode(driver.command('GET', '/screenshot')))
        checks += 6

        driver.navigate(f'http://127.0.0.1:{server.server_port}/allowed')
        driver.wait('return window.fixtureReady === true')
        tabs = driver.execute("return $('.dw-tabs__link').map(function(){return this.getAttribute('href');}).get();")
        assert tabs == ['#taboverview', '#tabcontacts', '#taberrors', '#tabmessages', '#tabfiles'], tabs
        state = change(driver, 'title', 'Browser title')
        assert not state['invalid'] and not state['unsaved'] and not state['message'] and not state['danger'], state
        options = driver.execute("return $('[name=responsible] option').map(function(){return this.value;}).get();")
        assert options == ['42', '43', '46'], options
        # A user deactivated after the page was loaded is still rejected when saved.
        driver.execute("$('[name=responsible]').append(new Option('Carl inactive', '44'))")
        state = change(driver, 'responsible', '44')
        assert state['invalid'] and state['aria'] == 'true' and state['unsaved'] and state['visible'], state
        assert state['message'] == 'This user cannot send emails for this client. Please choose an active user of this client.', state
        state = change(driver, 'responsible', '43')
        assert not state['invalid'] and not state['unsaved'] and not state['message'], state
        state = change(driver, 'batchsize', '5000')
        assert state['invalid'] and state['message'] and state['visible'], state
        Handler.calls.clear()
        driver.execute("$('.dw-toolbar select[name=state]').val('101').trigger('change')")
        assert Handler.calls and Handler.calls[-1][1] == {'state': ['101']}, Handler.calls
        assert not field_state(driver, 'state')['invalid'] and not driver.execute("return $('#messages .dw-alert--danger').length"), 'Toolbar state change failed'
        errors = driver.execute('return window.fixtureErrors')
        assert errors == [], errors
        checks += 10

        # Colleagues see next to the responsible user that the campaign is sent from that person's own mailbox.
        driver.navigate(f'http://127.0.0.1:{server.server_port}/mailbox')
        driver.wait('return window.fixtureReady === true')
        notice = driver.execute('''var $d = $('[name=responsible]').closest('.dw-field').find('.dw-field__description'), r = $d.length ? $d[0].getBoundingClientRect() : null;
            return {text: $d.text(), visible: !!r && r.width > 0 && r.height > 0 && r.left >= 0 && r.right <= window.innerWidth, overflow: document.documentElement.scrollWidth > window.innerWidth};''')
        assert notice['text'].startswith("Sent from this person's own email account.") and notice['visible'] and not notice['overflow'], notice
        assert driver.execute('return window.fixtureErrors') == []
        checks += 2
        if screenshots:
            driver.execute("document.querySelector('[name=responsible]').scrollIntoView({block: 'center'});")
            Path(screenshots, f'campaign-mailbox-{width}.png').write_bytes(base64.b64decode(driver.command('GET', '/screenshot')))
        driver.navigate(f'http://127.0.0.1:{server.server_port}/allowed')
        driver.wait('return window.fixtureReady === true')
        if screenshots:
            driver.execute("$('[name=responsible]').append(new Option('Carl inactive', '44')).val('44').trigger('change'); document.querySelector('[name=responsible]').scrollIntoView({block: 'center'});")
            Path(screenshots, f'campaign-edit-{width}.png').write_bytes(base64.b64decode(driver.command('GET', '/screenshot')))
    print(f'PASS: {checks} Chromium campaign auto-save, sender error, mailbox notice and contact tab checks at 1280px and 390px')
finally:
    if driver:
        driver.close()
    server.shutdown()
