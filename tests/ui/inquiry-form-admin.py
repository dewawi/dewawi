"""Inquiry form administration through the real controller and view with synthetic data only."""
from pathlib import Path
import html
import http.cookiejar
import json
import os
import re
import shutil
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
site, form = fixture['siteid'], fixture['selection']['formid']
env = dict(os.environ, DEWAWI_TECHNICAL_TEST_SOCKET=sys.argv[2])
with socket.socket() as listener:
    listener.bind(('127.0.0.1', 0))
    port = listener.getsockname()[1]
address = 'http://127.0.0.1:' + str(port)
listing = '/admin/shop/inquiryform/id/' + str(site)
editor = listing + '/formid/' + str(form)
client = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
shots = os.environ.get('DEWAWI_INQUIRY_FORM_SHOTS')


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


def stored():
    return json.loads(request('/inquiry-form-state?formid=' + str(form))[1])


def editor_values(page):
    value = lambda name: html.unescape(re.search('name="' + name + '"[^>]*? value="([^"]*)"', page).group(1))
    fields = html.unescape(re.search(r'name="fields"[^>]*>(.*?)</textarea>', page, re.S).group(1))
    return dict(csrf=value('csrf'), _csrf=value('_csrf'), formid=str(form), state=value('state'), title=value('title'), description=html.unescape(re.search(r'name="description"[^>]*>(.*?)</textarea>', page, re.S).group(1)), fields=fields)


with (work / 'inquiry-form-admin-http.log').open('w') as log:
    server = subprocess.Popen(['php', '-S', '127.0.0.1:' + str(port), '-t', str(work), str(root / 'tests/security/fixtures/bergcold-admin-http.php')], env=env, stdout=log, stderr=log)
    try:
        for _ in range(100):
            try:
                request('/state')
                break
            except urllib.error.URLError:
                time.sleep(.05)
        original = stored()
        status, page = request(listing)
        check(status == 200 and 'Anfrageformulare' in page and 'formid/' + str(form) in page and 'data-inquiry-form-editor' not in page, 'Inquiry form list unavailable')
        for role in ['guest', 'foreign', 'reader', 'site']:
            check(request(editor, role=role)[0] in [403, 404], 'Inquiry form administration access bypass ' + role)
        check(request('/admin/shop/inquiryform/id/999999')[0] == 404, 'Foreign site guessed')
        check(request(listing + '/formid/999999')[0] == 404, 'Unknown form opened')
        status, page = request(editor)
        check(status == 200 and 'Felder und Schritte (JSON)' in page and 'aria-current="page"' in page, 'Inquiry form editor unavailable')
        values = editor_values(page)
        check(json.loads(values['fields']) == json.loads(original['fields']) and '\n    ' in values['fields'], 'Editor does not show the stored fields readably')
        # Central and own CSRF checks, unchecked fields, no writes.
        check(request(editor, dict(values, _csrf='')) [0] == 403 and request(editor, dict(values, csrf='bad'))[0] == 403, 'Inquiry form CSRF bypass')
        check(request(editor, dict(values, language='en'))[0] == 409 and stored() == original, 'Unchecked inquiry form field accepted')
        # Text-only change: same field bytes, reopened text, escaped output.
        status, page = request(editor, dict(values, title='Kaltwassersatz <b>auslegen</b> und anfragen', description='Erste Zeile\nZweite Zeile'))
        changed = stored()
        check(status == 200 and 'Gespeichert' in page and changed['fields'] == original['fields'] and changed['title'] == 'Kaltwassersatz <b>auslegen</b> und anfragen', 'Text-only save failed or touched the fields')
        check('Kaltwassersatz &lt;b&gt;auslegen&lt;/b&gt; und anfragen' in page and '<b>auslegen' not in page, 'Form title not escaped')
        # A stale draft stays in the editor with a conflict, invalid JSON keeps the draft with a precise error and stores nothing.
        status, page = request(editor, dict(values, title='Mein Entwurf'))
        check(status == 409 and 'an anderer Stelle geändert' in page and 'value="Mein Entwurf"' in page and stored() == changed, 'Conflict lost the draft or stored it')
        values = editor_values(request(editor)[1])
        broken = values['fields'].replace('"type": "hidden"', '"type": "verborgen"', 1)
        status, page = request(editor, dict(values, fields=broken))
        check(status == 422 and 'Feldtyp „verborgen“' in page and '<details class="inquiry-form-admin__json" open>' in page and 'verborgen' in editor_values(page)['fields'] and stored() == changed, 'Invalid field not reported precisely or draft lost')
        for width in [390, 1280]:
            script = r'''
            (async function() {
              const frame=document.getElementById('workflow'), result=document.getElementById('result');
              const check=(ok,message)=>{if(!ok)throw Error(message)};
              const nav=action=>new Promise(resolve=>{frame.onload=resolve;action()});
              const d=()=>frame.contentDocument;
              try {
                await nav(()=>frame.src=TARGET);
                const form=d().querySelector('[data-inquiry-form-editor]'), json=form.querySelector('[name=fields]');
                check(!frame.contentWindow.fixtureErrors.length,'Administration JavaScript failed: '+frame.contentWindow.fixtureErrors.join('; '));
                check(!form.querySelector('details').open && form.querySelector('[name=title]').value.length>0,'Editor not collapsed or title missing');
                // The change state is shown also without a public address of the form.
                const unsaved=form.querySelector('[data-inquiry-form-unsaved]');
                check(unsaved && unsaved.hidden && !form.querySelector('[data-inquiry-form-public]'),'Unsaved marker missing, shown before a change, or form published');
                json.value=json.value.replace('{','{\n  "1": [,');
                form.querySelector('[name=title]').dispatchEvent(new Event('input',{bubbles:true}));
                check(!unsaved.hidden && unsaved.getClientRects().length && /Nicht gespeicherte Änderungen/.test(unsaved.textContent),'Change not marked unsaved without a public address');
                form.querySelector('button[type=submit]').click();
                await new Promise(resolve=>setTimeout(resolve,300));
                const error=form.querySelector('[data-inquiry-form-json-error]');
                check(!error.hidden && /Zeile 2, Spalte/.test(error.textContent) && form.querySelector('details').open && d().activeElement===json,'Browser JSON error without position: '+error.textContent);
                check(d().documentElement.scrollWidth<=frame.contentWindow.innerWidth,'Inquiry form administration overflows horizontally');
                result.textContent='PASS: collapsed JSON editor, browser JSON check with line and column, no navigation on invalid JSON';
              } catch(e) { result.textContent='FAIL: '+e.message+' / '+d().body.textContent.slice(0,700); }
            })();
            '''.replace('TARGET', json.dumps(editor))
            (work / 'admin-browser.html').write_text('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0}iframe{width:100%;height:850px;border:0}pre{white-space:pre-wrap}</style><pre id="result">PENDING</pre><iframe id="workflow"></iframe><script>' + script + '</script>')
            browser = subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--user-data-dir=' + str(work / ('chrome-form-admin-' + str(width))), '--window-size=' + str(width) + ',950', '--virtual-time-budget=30000', '--dump-dom', address + '/browser'], capture_output=True, text=True, timeout=90)
            marker = html.unescape(browser.stdout.split('<pre id="result">', 1)[-1].split('</pre>', 1)[0])
            print(str(width) + 'px: ' + marker)
            check(browser.returncode == 0 and marker.startswith('PASS:'), 'Inquiry form administration browser check failed')
            if shots:
                subprocess.run(['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--hide-scrollbars', '--no-first-run', '--user-data-dir=' + str(work / ('chrome-form-shot-' + str(width))), '--window-size=' + str(width) + ',1400', '--force-device-scale-factor=1', '--screenshot=' + str(Path(shots) / ('admin-' + str(width) + '.png')), address + editor], capture_output=True, timeout=90)
        # Model and equipment in one step: an editable proposal for the form with separate steps, never stored by itself.
        equipment_form = str(json.loads((work / 'selection-equipment-public.json').read_text())['formid'])
        equipment_editor = listing + '/formid/' + equipment_form
        equipment_state = lambda: json.loads(request('/inquiry-form-state?formid=' + equipment_form)[1])
        separate = equipment_state()
        status, page = request(equipment_editor)
        check(status == 200 and 'Vorschlag: Modell und Ausstattung in einem Schritt' in page and page.index('dw-btn--primary') < page.index('name="propose"'), 'Combination proposal not offered after the save button')
        check('name="propose"' not in request(editor)[1], 'Combination proposal offered for a form without equipment')
        values = dict(editor_values(page), formid=equipment_form)
        status, page = request(equipment_editor, dict(values, propose='combine'))
        proposed = json.loads(editor_values(page)['fields'])
        check(status == 200 and 'noch nicht gespeichert' in page and '„ausstattung“ von Schritt „ausstattung“ nach Schritt „modell“' in page and 'Bitte entscheiden' in page and 'data-inquiry-form-proposal' in page
              and '<details class="inquiry-form-admin__json" open>' in page and proposed['_settings']['selection']['equipment']['step'] == 'modell' and [f['name'] for f in proposed['modell']][:2] == ['bergcold_choice', 'ausstattung']
              and 'name="propose"' not in page and equipment_state() == separate, 'Proposal not shown in the editor or stored')
        check(request(equipment_editor, dict(values, propose='other'))[0] == 409 and request(equipment_editor, dict(values, propose='combine', csrf='bad'))[0] == 403 and request(equipment_editor, dict(values, propose='combine', language='en'))[0] == 409, 'Unchecked proposal request accepted')
        status, page = request(equipment_editor, dict(values, propose='combine', fields=editor_values(page)['fields']))
        check(status == 422 and 'Kein Vorschlag möglich' in page and 'bereits in einem Schritt' in page and equipment_state() == separate, 'Repeated proposal not refused')
        for width in [390, 1280]:
            script = r'''
            (async function() {
              const frame=document.getElementById('workflow'), result=document.getElementById('result');
              const check=(ok,message)=>{if(!ok)throw Error(message)};
              const nav=action=>new Promise(resolve=>{frame.onload=resolve;action()});
              const d=()=>frame.contentDocument;
              try {
                await nav(()=>frame.src=TARGET);
                const form=()=>d().querySelector('[data-inquiry-form-editor]');
                check(form().querySelector('button[type=submit]').classList.contains('dw-btn--primary'),'Enter in the title would not save');
                await nav(()=>form().querySelector('[name=propose]').click());
                const changes=d().querySelector('[data-inquiry-form-proposal-changes]'), unsaved=d().querySelector('[data-inquiry-form-unsaved]');
                check(changes && changes.querySelectorAll('li').length===3 && form().querySelector('details').open && unsaved && !unsaved.hidden,'Proposal not shown as unsaved: '+(changes?changes.textContent:''));
                form().querySelector('[name=title]').dispatchEvent(new Event('input',{bubbles:true}));
                check(!unsaved.hidden,'Unsaved proposal marked as saved');
                check(d().documentElement.scrollWidth<=frame.contentWindow.innerWidth,'Proposal overflows horizontally');
                check(!form().querySelector('[data-inquiry-form-json-error]').getClientRects().length && changes.querySelector('ul').getBoundingClientRect().top>=changes.querySelector('p').getBoundingClientRect().bottom,'Empty JSON error shown or changes beside their heading');
                changes.scrollIntoView();
                result.textContent='PASS: proposal inserted, listed, open and unsaved';
              } catch(e) { result.textContent='FAIL: '+e.message+' / '+d().body.textContent.slice(0,700); }
            })();
            '''.replace('TARGET', json.dumps(equipment_editor))
            (work / 'admin-browser.html').write_text('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0}iframe{width:100%;height:1360px;border:0}pre{white-space:pre-wrap;margin:0;height:40px;overflow:hidden}</style><pre id="result">PENDING</pre><iframe id="workflow"></iframe><script>' + script + '</script>')
            args = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--window-size=' + str(width) + ',1400', '--virtual-time-budget=30000']
            browser = subprocess.run(args + ['--user-data-dir=' + str(work / ('chrome-form-proposal-' + str(width))), '--dump-dom', address + '/browser'], capture_output=True, text=True, timeout=90)
            marker = html.unescape(browser.stdout.split('<pre id="result">', 1)[-1].split('</pre>', 1)[0])
            print(str(width) + 'px: ' + marker)
            check(browser.returncode == 0 and marker.startswith('PASS:'), 'Combination proposal browser check failed')
            if shots:
                subprocess.run(args + ['--hide-scrollbars', '--force-device-scale-factor=1', '--user-data-dir=' + str(work / ('chrome-form-proposal-shot-' + str(width))), '--screenshot=' + str(Path(shots) / ('admin-proposal-' + str(width) + '.png')), address + '/browser'], capture_output=True, timeout=90)
        check(equipment_state() == separate, 'Proposal browser check stored the form')
        print('PASS: combination proposal for model and equipment (offered only with separate steps, inserted unsaved with named changes, refused when combined, checked request)')
        values = editor_values(request(editor)[1])
        check(request(editor, dict(values, title=original['title'], description=original['description'] or ''))[0] == 200 and stored()['fields'] == original['fields'], 'Original form text not restored')
        print('PASS: inquiry form administration over HTTP (list, rights, CSRF, text-only save, escaping, conflict draft, precise errors, browser JSON position)')
    finally:
        server.terminate()
