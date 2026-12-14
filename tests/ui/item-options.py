"""Item option data in the ERP option tab: inline editing over HTTP and in Chromium (desktop and mobile), with the CSRF
plugin, permissions, tenant scope, rule checks, summaries and clearing. Only for disposable technical test databases."""
from pathlib import Path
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
    raise RuntimeError('Only disposable technical test databases are accepted')
router = root / 'tests/security/fixtures/item-options-http.php'
shots = Path(os.environ['DEWAWI_EQUIPMENT_SHOTS']) if os.environ.get('DEWAWI_EQUIPMENT_SHOTS') else None


def check(value, message):
    if not value:
        raise AssertionError(message)


def sql(query, fetch=False):
    result = subprocess.run(['mariadb', '--socket=' + sys.argv[2], '-uroot', '-N', '-B', 'technical_fresh', '-e', query], check=True, capture_output=True, text=True)
    return [line.split('\t') for line in result.stdout.splitlines()] if fetch else None


# The fixture machines are stored deleted between phases; the machine is restored afterwards.
item, deleted = (int(value) for value in sql("SELECT id, deleted FROM item WHERE clientid = 500 AND sku = 'ZZZ-SELECTION-03'", True)[0])
sql('UPDATE item SET deleted = 0 WHERE id = ' + str(item))
check(not int(sql('SELECT COUNT(*) FROM itemopt WHERE deleted = 0 AND parentid = ' + str(item), True)[0][0]), 'Option fixture item not empty')
sql("INSERT INTO itemoptset (parentid, title, ordering, clientid) VALUES (" + str(item) + ", 'Hydraulik', 1, 500), (" + str(item) + ", 'Pakete', 2, 500)")
sets = dict((row[1], row[0]) for row in sql('SELECT id, title FROM itemoptset WHERE parentid = ' + str(item), True))
for n, (group, sku, title, price, configgroup) in enumerate([('Hydraulik', 'P2', 'Pumpe P2', '1200.0000', "'Pumpe'"), ('Hydraulik', 'P3', 'Pumpe P3', '1800.0000', "'Pumpe'"), ('Pakete', 'PK', 'Komfortpaket', '3000.0000', 'NULL')]):
    sql("INSERT INTO itemopt (parentid, itemid, optsetid, ordering, clientid, sku, title, price, currency, uom, quantity, configgroup) VALUES (" + ', '.join([str(item), str(item), sets[group], str(n + 1), '500', "'" + sku + "'", "'" + title + "'", "'" + price + "'", "'EUR'", "'Stk.'", '1', configgroup]) + ')')
ids = dict(sql('SELECT sku, id FROM itemopt WHERE deleted = 0 AND parentid = ' + str(item), True))
(work / 'item-options.json').write_text(json.dumps({'item': item}))
with socket.socket() as listener:
    listener.bind(('127.0.0.1', 0))
    port = listener.getsockname()[1]
address = 'http://127.0.0.1:' + str(port)
# Each role has its own session, as the CSRF token is bound to session, user and client.
openers = {role: urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar())) for role in ['', 'foreign']}


def fetch(path, data=None, headers=None, role=''):
    headers = dict(headers or {})
    opener = openers[role]
    if role:
        headers['X-Test-Role'] = role
    body = urllib.parse.urlencode(data).encode() if data is not None else None
    request = urllib.request.Request(address + path, data=body, headers=headers)
    try:
        with opener.open(request) as response:
            return response.status, response.read().decode()
    except urllib.error.HTTPError as error:
        return error.code, error.read().decode()


def state():
    return json.loads(fetch('/state')[1])


edit = lambda option: '/items/position/edit/id/' + str(ids[option]) + '/parent/item/type/opt/parentid/' + str(item)
script = r'''
(async function () {
  const frame = document.getElementById('page'), result = document.getElementById('result');
  function check(ok, message) { if (!ok) throw new Error(message); }
  function wait(test) { return new Promise((resolve, reject) => { let n = 0; const timer = setInterval(() => { let ok = false; try { ok = test(); } catch (e) {} if (ok) { clearInterval(timer); resolve(); } else if (++n > 200) { clearInterval(timer); reject(new Error('Timeout')); } }, 50); }); }
  try {
    await new Promise(resolve => { frame.onload = resolve; frame.src = '/'; });
    await wait(() => frame.contentWindow.fixtureReady);
    const d = frame.contentDocument, w = frame.contentWindow;
    const row = sku => [...d.querySelectorAll('.dw-table--item-options tbody tr')].find(tr => tr.querySelector('.dw-item-option-sku').textContent.trim() === sku);
    const summary = (sku, field) => row(sku).querySelector('[data-option-summary="' + field + '"]');
    const input = (sku, field) => row(sku).querySelector('[name="' + field + '"]');
    const set = (sku, field, value) => { const el = input(sku, field); if (el.type === 'checkbox') el.checked = value; else el.value = value; w.jQuery(el).trigger('change'); };
    const state = async () => (await fetch('/state')).json();
    const text = el => el.textContent.replace(/\s+/g, ' ').trim();
    check(text(d.querySelector('.dw-table--item-options thead')).includes('Lieferart und Regeln'), 'Option data column missing');
    check(!summary('P3', 'configgroup').hidden && text(summary('P3', 'configgroup')) === 'Alternativgruppe: Pumpe' && summary('PK', 'includes').hidden, 'Option data summary');
    const details = row('PK').querySelector('details');
    check(!details.open && !input('PK', 'includes').checkVisibility(), 'Option data editor not collapsed');
    details.querySelector('summary').click();
    check(details.open && input('PK', 'includes').checkVisibility() && d.querySelector('label[for="' + input('PK', 'includes').id + '"]').textContent.trim() === 'Enthält', 'Option data editor does not open or is unlabelled');
    set('PK', 'includes', 'P3; XX');
    check(input('PK', 'includes').classList.contains('is-invalid') && text(row('PK')).includes('Optionscode') && text(row('PK')).includes('(XX)') && summary('PK', 'includes').hidden && (await state()).PK.includes === null, 'Invalid package contents saved or not explained: ' + text(row('PK')) + ' ' + JSON.stringify((await state()).PK));
    set('PK', 'includes', 'P3');
    check(!input('PK', 'includes').classList.contains('is-invalid') && text(summary('PK', 'includes')) === 'Enthält: P3' && (await state()).PK.includes === 'P3', 'Package contents not saved or summarized');
    set('PK', 'deliverymode', 'factory'); set('PK', 'recommended', true);
    let s = await state();
    check(text(summary('PK', 'deliverymode')) === 'Lieferart: werkseitig montiert' && !summary('PK', 'recommended').hidden && s.PK.deliverymode === 'factory' && s.PK.recommended === '1', 'Delivery mode or recommendation not saved');
    row('P2').querySelector('details summary').click();
    set('P2', 'requires', 'P3');
    check(input('P2', 'requires').classList.contains('is-invalid') && text(row('P2')).includes('widersprechen') && (await state()).P2.requires === null, 'Contradicting requirement saved');
    set('P2', 'requires', '');
    check(!input('P2', 'requires').classList.contains('is-invalid') && d.documentElement.scrollWidth <= w.innerWidth, 'Error state not cleared or horizontal overflow');
    if (SHOT) { result.textContent = 'PASS: shot'; return; }
    set('PK', 'includes', ''); set('PK', 'deliverymode', ''); set('PK', 'recommended', false);
    s = await state();
    check(s.PK.includes === null && s.PK.deliverymode === null && s.PK.recommended === null && summary('PK', 'includes').hidden && summary('PK', 'recommended').hidden, 'Option data not cleared');
    check(!w.fixtureErrors.length, 'Script errors: ' + w.fixtureErrors.join(' | '));
    result.textContent = 'PASS: option data summary, collapsed inline editor, saved and cleared values, rule errors at the field';
  } catch (e) { const w = frame.contentWindow; result.textContent = 'FAIL: ' + e.message + (w && w.fixtureErrors && w.fixtureErrors.length ? ' | script errors: ' + w.fixtureErrors.join(' | ') : '') + (w && w.jQuery ? ' | change handlers: ' + ((w.jQuery._data(frame.contentDocument.querySelector('.dw-positions'), 'events') || {}).change || []).length : ''); }
})();
'''
log_path = work / 'item-options-http.log'
with log_path.open('w') as log:
    server = subprocess.Popen(['php', '-S', '127.0.0.1:' + str(port), str(router)], env=dict(os.environ, DEWAWI_TECHNICAL_TEST_SOCKET=sys.argv[2]), stdout=log, stderr=log)
    try:
        for _ in range(100):
            try:
                status, page = fetch('/')
                break
            except urllib.error.URLError:
                time.sleep(.05)
        check(status == 200, 'Option tab unavailable')
        token = re.search(r'name="dewawi-csrf-token" content="([^"]+)"', page).group(1)
        before = state()
        # Over HTTP: CSRF plugin, tenant scope, one field per request, GET without effect.
        check(fetch(edit('PK'), {'includes': 'P3'})[0] == 403, 'Option data saved without CSRF token')
        check(fetch(edit('PK'), {'includes': 'P3'}, {'X-DEWAWI-CSRF': 'wrong'})[0] == 403, 'Option data saved with a wrong CSRF token')
        foreign = re.search(r'name="dewawi-csrf-token" content="([^"]+)"', fetch('/', role='foreign')[1]).group(1)
        check(json.loads(fetch(edit('PK'), {'includes': 'P3'}, {'X-DEWAWI-CSRF': foreign}, 'foreign')[1])['ok'] is False, 'Foreign tenant changed option data')
        check(fetch(edit('PK'), {'includes': 'P3'}, {'X-DEWAWI-CSRF': token}, 'foreign')[0] == 403, 'Token of another user accepted')
        check(json.loads(fetch(edit('PK'), {'includes': 'P3', 'excludes': 'P2'}, {'X-DEWAWI-CSRF': token})[1])['ok'] is False, 'Several option data fields saved at once')
        check(json.loads(fetch(edit('PK'), {'price': '1'}, {'X-DEWAWI-CSRF': token})[1])['ok'] is False, 'Price changed through option data editing')
        check(json.loads(fetch(edit('PK'), None)[1])['ok'] is False, 'GET request changed option data')
        check(state() == before, 'Rejected option data requests changed data')
        saved = json.loads(fetch(edit('PK'), {'includes': 'P3'}, {'X-DEWAWI-CSRF': token})[1])
        check(saved['ok'] is True and saved['values'] == {'includes': 'P3'} and state()['PK']['includes'] == 'P3', 'Valid option data not saved: ' + json.dumps(saved))
        failed = json.loads(fetch(edit('P2'), {'requires': 'P3'}, {'X-DEWAWI-CSRF': token})[1])
        check(failed['ok'] is False and 'requires' in failed['errors'] and 'Alternativgruppe' in failed['errors']['requires'][0], 'Rule conflict not reported at the field: ' + json.dumps(failed))
        fetch(edit('PK'), {'includes': ''}, {'X-DEWAWI-CSRF': token})
        check(state() == before, 'Cleared option data differs')
        print('PASS: option data editing over HTTP (CSRF, tenant scope, single field, no price change, rule conflicts at the field)')
        for width, shot in [(1280, False), (390, False)] + ([(1280, True), (390, True)] if shots else []):
            (work / 'item-options-browser.html').write_text('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>body{margin:0}iframe{width:100%;height:860px;border:0}pre{white-space:pre-wrap;margin:0;height:40px;overflow:hidden}</style><pre id="result">PENDING</pre><iframe id="page"></iframe><script>' + script.replace('SHOT', json.dumps(shot)) + '</script>')
            args = ['chromium', '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--user-data-dir=' + str(work / ('chrome-item-options-' + str(width) + str(shot))), '--window-size=' + str(width) + ',900', '--virtual-time-budget=30000']
            if shot:
                subprocess.run(args + ['--hide-scrollbars', '--force-device-scale-factor=1', '--screenshot=' + str(shots / ('item-options-' + str(width) + '.png')), address + '/browser'], capture_output=True, text=True, timeout=120)
                fetch(edit('PK'), {'includes': ''}, {'X-DEWAWI-CSRF': token}); fetch(edit('PK'), {'deliverymode': ''}, {'X-DEWAWI-CSRF': token}); fetch(edit('PK'), {'recommended': '0'}, {'X-DEWAWI-CSRF': token})
                continue
            result = subprocess.run(args + ['--dump-dom', address + '/browser'], capture_output=True, text=True, timeout=120)
            marker = html.unescape(result.stdout.split('<pre id="result">', 1)[-1].split('</pre>', 1)[0])
            print(str(width) + 'px item options: ' + marker)
            check(result.returncode == 0 and marker.startswith('PASS:'), 'Item option data browser workflow failed')
            check(state() == before, 'Browser workflow left option data behind')
        log.flush()
        text = log_path.read_text()
        check('PHP Warning' not in text and 'PHP Fatal' not in text and 'PHP Deprecated' not in text, 'PHP errors in the option data path: ' + text[-2000:])
    except Exception:
        print(log_path.read_text()[-4000:])
        raise
    finally:
        server.terminate()
        server.wait(timeout=10)
        sql('DELETE FROM itemopt WHERE parentid = ' + str(item))
        sql('DELETE FROM itemoptset WHERE parentid = ' + str(item))
        sql('UPDATE item SET deleted = ' + str(deleted) + ' WHERE id = ' + str(item))
        (work / 'item-options.json').unlink()
