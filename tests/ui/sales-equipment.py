"""Quote editor equipment of configured machines (rendered by tests/items/selection-equipment-editor-db.php from the real
controller and view) in Chromium: DE/EN at 390, 768 and 1280 px, keyboard operation of the option groups, the deliberate
replacement and the package switch with their preview, cancellation without a request, and no overflow or script errors.
Screenshots go to DEWAWI_SALES_EQUIPMENT_SHOTS when set (outside the repository)."""
from pathlib import Path
import base64
import importlib.util
import json
import os
import sys

root = Path(__file__).resolve().parents[2]
sys.dont_write_bytecode = True
folder = Path(sys.argv[1]) / 'sales-equipment'
shots = Path(os.environ['DEWAWI_SALES_EQUIPMENT_SHOTS']) if os.environ.get('DEWAWI_SALES_EQUIPMENT_SHOTS') else None
spec = importlib.util.spec_from_file_location('dewawi_sales_equipment_browser', root / 'tests/site/accessibility-http.py')
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)
ids = {key: int(value) for key, value in json.loads((folder / 'positions.json').read_text()).items()}
words = {'de_DE': {'switch': 'Auf Einzelkonfiguration wechseln', 'replace': 'Ersetzen', 'open': 'Preis für Hydraulische Verrohrung (PIPE) noch offen', 'dropped': 'Dafür entfallen: Pumpe P5 (P5)', 'package': 'Es entfallen: Komplettpaket MAG (MAG)'},
         'en_US': {'switch': 'Switch to individual configuration', 'replace': 'Replace', 'open': 'Price for Hydraulische Verrohrung (PIPE) still open', 'dropped': 'Dropped instead: Pumpe P5 (P5)', 'package': 'Dropped: Komplettpaket MAG (MAG)'}}
checks = 0


def check(ok, message):
    global checks
    if not ok:
        raise AssertionError(message)
    checks += 1


browser = module.WebDriver()
try:
    for locale in ['de_DE', 'en_US']:
        for stage in ['before', 'after']:
            for width in [390, 768, 1280]:
                browser.emulate_viewport(width, 1000)
                browser.navigate((folder / (locale + '-' + stage + '.html')).as_uri())
                state = browser.execute("""return {
                    errors: fixtureErrors, overflow: document.documentElement.scrollWidth > innerWidth,
                    keys: (document.body.innerText.match(/\\b[A-Z]+(?:_[A-Z]+){2,}\\b/g) || []).filter((key, i, all) => all.indexOf(key) === i),
                    machines: document.querySelectorAll('.dw-position-equipment').length,
                    switches: [...document.querySelectorAll('[data-equipment-switch]')].map(b => b.textContent.trim()),
                    replace: [...document.querySelectorAll('[data-option-replace]')].map(b => b.textContent.trim()),
                    notes: [...document.querySelectorAll('[data-configuration-notes]')].map(n => n.textContent.replace(/\\s+/g, ' ').trim()),
                    summary: [...document.querySelectorAll('.dw-equipment-summary')].map(n => n.textContent.replace(/\\s+/g, ' ').trim()),
                    wide: [...document.querySelectorAll('.dw-position-equipment, .dw-option-row, [data-option-replace], [data-equipment-switch]')].filter(n => n.getBoundingClientRect().right > innerWidth + 1).length
                };""")
                label = locale + ' ' + stage + ' ' + str(width) + ': ' + json.dumps(state, ensure_ascii=False)[:900]
                check(not state['errors'] and not state['overflow'] and not state['wide'] and not state['keys'], 'Errors, overflow or untranslated texts ' + label)
                check(state['machines'] == 3 and state['switches'] == [words[locale]['switch']] * 2 and state['replace'] and set(state['replace']) == {words[locale]['replace']}, 'Equipment sections ' + label)
                check(any('MAG' in text and 'RP' in text for text in state['summary']) and any('3 × Ethylenglykol 20 l (EG20)' in text and 'P5' in text for text in state['summary']), 'Machines mixed up ' + label)
                check(any(words[locale]['open'] in note for note in state['notes']) == (stage == 'before'), 'Open price note ' + label)
                if shots:
                    shots.mkdir(parents=True, exist_ok=True)
                    image = browser.command('POST', '/goog/cdp/execute', {'cmd': 'Page.captureScreenshot', 'params': {'format': 'png', 'captureBeyondViewport': True}})
                    (shots / ('quote-equipment-' + stage + '-' + locale[:2] + '-' + str(width) + '.png')).write_bytes(base64.b64decode(image['data']))
                # Keyboard: a closed option group opens and closes with Enter on its summary.
                browser.execute("document.querySelector('.dw-option-group:not([open]) > summary').focus();")
                browser.keys('enter')
                check(browser.execute("return document.activeElement.parentElement.open === true;"), 'Option group not opened by keyboard ' + label)
                browser.keys('enter')
                check(browser.execute("return document.activeElement.parentElement.open === false;"), 'Option group not closed by keyboard ' + label)
                # Replacement of P5 by P2 at the second machine: a cancelled preview sends nothing, a confirmed one exactly the shown positions.
                browser.execute("confirmAnswer = false; fixtureCalls = []; fixtureConfirms = []; document.querySelector('[data-masterid=\"%d\"][data-option-replace=\"%d\"]').focus();" % (ids['second'], ids['option_p2']))
                browser.keys('enter')
                result = browser.execute("return {calls: fixtureCalls, confirms: fixtureConfirms};")
                check(len(result['confirms']) == 1 and words[locale]['dropped'] in result['confirms'][0] and not result['calls'], 'Cancelled replacement ' + label + json.dumps(result, ensure_ascii=False))
                browser.execute("confirmAnswer = true; fixtureCalls = []; fixtureConfirms = []; document.querySelector('[data-masterid=\"%d\"][data-option-replace=\"%d\"]').focus();" % (ids['second'], ids['option_p2']))
                browser.keys('space')
                result = browser.execute("return {calls: fixtureCalls, confirms: fixtureConfirms};")
                check(len(result['calls']) >= 1 and '/position/add/' in result['calls'][0]['url'] and '/optionid/%d/masterid/%d' % (ids['option_p2'], ids['second']) in result['calls'][0]['url']
                      and result['calls'][0]['data'] == {'replace': [str(ids['p5'])]}, 'Confirmed replacement ' + label + json.dumps(result, ensure_ascii=False))
                # Switch of the first machine to an individual configuration: preview of the package contents, then a delete of the package only.
                browser.execute("fixtureCalls = []; fixtureConfirms = []; document.querySelector('[data-equipment-switch=\"%d\"]').focus();" % ids['mag'])
                browser.keys('enter')
                result = browser.execute("return {calls: fixtureCalls, confirms: fixtureConfirms, active: document.activeElement.tagName};")
                check(len(result['confirms']) == 1 and words[locale]['package'] in result['confirms'][0] and '/position/delete/' in result['calls'][0]['url']
                      and result['calls'][0]['data']['id'] == [ids['mag']] and result['calls'][0]['data']['delete'] == 'Yes', 'Package switch ' + label + json.dumps(result, ensure_ascii=False))
                browser.keys('tab')
                check(browser.execute("return document.activeElement !== document.body;"), 'Focus lost after the switch ' + label)
finally:
    browser.close()
print('PASS: %d quote editor equipment checks (DE/EN, 390/768/1280 px, keyboard, previews, cancellation, no overflow)' % checks)
