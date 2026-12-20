"""Actual admin shop edit and readiness tab on the disposable shipping fixture."""
from pathlib import Path
import html
import json
import re
import shutil
import signal
import subprocess
import sys
import tempfile
import urllib.error
import urllib.parse
import urllib.request

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

origin = sys.argv[1]
work = Path(sys.argv[2]).resolve()
if not origin.startswith('http://127.0.0.1:') or not str(work).startswith('/tmp/dewawi-migrations-shipping-'):
    raise SystemExit('Isolated shipping HTTP fixture required')
checks = 0

def check(value, message):
    global checks
    checks += 1
    if not value:
        raise AssertionError(message)

def request(path):
    try:
        with urllib.request.urlopen(origin + path, timeout=15) as response:
            return response.status, response.read().decode()
    except urllib.error.HTTPError as error:
        return error.code, error.read().decode()

edit = '/admin/shop/edit?id=51'
for role in ['guest', 'reader', 'editor', 'denied']:
    check(request(edit + '&role=' + role)[0] == 403, 'Unauthorized readiness read: ' + role)
check('shop-readiness' not in request(edit + '&tenant=8')[1], 'Foreign shop readiness exposed')
status, body = request(edit)
check(status == 200 and 'id="shop-readiness"' in body, 'Actual shop edit failed: ' + body[:500])
check('fixture-secret-never-render' not in body and 'v2:' not in body, 'SMTP credentials exposed')
check('ADMIN_GOLIVE' not in body and 'data-readiness-status="warning"' in body, 'Readiness not translated or manual acceptance missing')
section = body.split('<section id="shop-readiness"', 1)[1].split('</section>', 1)[0]
check('<input' not in section and '<button' not in section and '<form' not in section, 'Readiness has mutation controls')
check('data-record-id="503"' in section and '&lt;script&gt;fixture&lt;/script&gt;' in section and '<script>' not in section, 'Catalog-only long designation not escaped')
check('/items/item/edit/id/503' in section and 'shop-readiness-editorial' in section, 'Allowed record edit link or editorial grouping missing')

def sql(query):
    subprocess.run(['mariadb', '--no-defaults', '--socket=' + str(work/'mysql.sock'), '-uroot', 'shipping_upgrade'], input=query, text=True, capture_output=True, check=True)

tables = ['shopshippingclass', 'shopshippingzone', 'shopshippingtariff', 'shopitemshipping', 'shopshippingcombination']
sql('RENAME TABLE ' + ', '.join(table + ' TO ' + table + '_absent' for table in tables))
try:
    status, body = request(edit)
    check(status == 200 and 'data-check="schema" data-status="blocked"' in body, 'Unmigrated shop edit did not report schema blocker')
    check('Fatal error' not in body and 'Warning:' not in body, 'Missing schema crashed admin edit')
    for table in tables:
        check(table in body, 'Missing table not identified: ' + table)
finally:
    sql('RENAME TABLE ' + ', '.join(table + '_absent TO ' + table for table in tables))

# Shop SMTP settings in the administration: empty password field with the state, keep, change, remove, specific errors.
def query(statement):
    return subprocess.run(['mariadb', '--no-defaults', '--socket=' + str(work/'mysql.sock'), '-uroot', '--batch', '--skip-column-names', 'shipping_upgrade'], input=statement, text=True, capture_output=True, check=True).stdout

def save(data, query_string=''):
    body = urllib.parse.urlencode(data).encode()
    request_ = urllib.request.Request(origin + '/admin/shop/edit/id/51' + query_string, data=body, headers={'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/x-www-form-urlencoded'})
    try:
        with urllib.request.urlopen(request_, timeout=15) as response: status, text = response.status, response.read().decode()
    except urllib.error.HTTPError as error: status, text = error.code, error.read().decode()
    check('fixture-secret-never-render' not in text and 'v2:' not in text and 'Synthetic-Ü' not in text, 'Save response exposes a password')
    return status, text

stored = query('SELECT smtphost, smtpuser, smtpcredential FROM shop WHERE id = 51')
credential = lambda: query('SELECT COALESCE(smtpcredential, "") FROM shop WHERE id = 51').strip()
texts = {'de_DE': {'ready': 'Ein Passwort ist verschlüsselt gespeichert', 'again': 'Bitte Passwort erneut eingeben', 'none': 'Wird verschlüsselt gespeichert', 'long': 'höchstens 725 Byte', 'port': 'Port 465 (SSL/TLS)'},
    'en_US': {'ready': 'A password is stored encrypted', 'again': 'Please enter the password again', 'none': 'Stored encrypted and not shown again', 'long': 'at most 725 bytes', 'port': 'port 465 (SSL/TLS)'}}
status, body = request(edit + '&locale=de_DE')
field = re.search(r'<input[^>]+name="smtppass"[^>]*>', body)
check(field and 'value=""' in field[0] and 'type="password"' in field[0] and 'new-password' in field[0] and 'maxlength="725"' in field[0], 'Shop password field not empty and protected')
check(texts['de_DE']['ready'] in body and texts['de_DE']['port'] in body and 'value="smtp.example.invalid"' in body, 'Shop SMTP state or fixed connection not shown')
before = credential()
for role in ['reader', 'denied', 'guest']:
    check(save({'smtppass': 'Synthetic-Ü-denied'}, '?role=' + role)[0] == 403 and credential() == before, 'Unauthorized shop password change: ' + role)
status, text = save({'smtppass': 'Synthetic-Ü-foreign'}, '?tenant=8')
check(json.loads(text).get('ok') is False and credential() == before, 'Foreign tenant changed the shop password')
status, text = save({'smtppass': ''}); result = json.loads(text)
check(result['ok'] and credential() == before and not result['fields'], 'Empty field did not keep the password')
status, text = save({'smtppass': 'ü' * 363}); result = json.loads(text)
check(result['ok'] is False and result['message'] == 'MESSAGES_SMTP_PASSWORD_TOO_LONG' and credential() == before, 'Overlong multibyte password accepted')
status, text = save({'smtppass': 'Synthetic-Ü-new'}); result = json.loads(text)
check(result['ok'] and credential() not in ('', before) and result['fields']['smtppass']['value'] == '' and texts['de_DE']['ready'] in result['fields']['smtppass']['description'], 'Changed password not stored with its state: ' + text)
status, text = save({'smtphost': 'other.example.invalid'}); result = json.loads(text)
check(result['ok'] and texts['de_DE']['again'] in result['fields']['smtppass']['description'], 'Server change does not ask for the password again')
status, text = save({'smtpuser': ''}); status, text = save({'smtppass': 'Synthetic-Ü-incomplete'}); result = json.loads(text)
check(result['ok'] is False and result['message'] == 'MESSAGES_SMTP_ACCOUNT_INCOMPLETE', 'Incomplete account accepted a password')
save({'smtpuser': 'synthetic'}); save({'smtphost': 'smtp.example.invalid'})
(work/'configs/mail-credentials.key').rename(work/'configs/mail-credentials.key.moved')
try:
    status, text = save({'smtppass': 'Synthetic-Ü-nokey'}); result = json.loads(text)
    check(result['ok'] is False and result['message'] == 'MESSAGES_SMTP_PASSWORD_UNAVAILABLE' and not (work/'configs/mail-credentials.key').exists(), 'Missing key not reported or replaced')
finally: (work/'configs/mail-credentials.key.moved').rename(work/'configs/mail-credentials.key')
status, text = save({'smtppassremove': '1'}); result = json.loads(text)
check(result['ok'] and credential() == '' and texts['de_DE']['none'] in result['fields']['smtppass']['description'] and result['fields']['smtppassremove']['value'] == 0, 'Removal did not clear the password')
host, user, original = stored.rstrip('\n').split('\t')
query(f"UPDATE shop SET smtphost='{host}', smtpuser='{user}', smtpcredential='{original}' WHERE id = 51")

chrome = shutil.which('chromium') or shutil.which('google-chrome')
check(bool(chrome), 'Chromium unavailable')
for locale in ['de_DE', 'en_US']:
    for width in [1280, 390, 320]:
        script = r'''
const frame=document.querySelector('iframe');frame.onload=()=>{frame.onload=null;setTimeout(()=>{
 const d=frame.contentDocument,w=frame.contentWindow;let checks=0;const failures=[];
 const check=(v,m)=>{checks++;if(!v)throw Error(m)};
 try {
  const tab=d.querySelector('a[href="#tabgolive"]');check(tab,'Go-live tab missing');tab.click();
  check(d.querySelector('#tabgolive').classList.contains('is-active'),'Existing tab interaction failed');
  const section=d.querySelector('#shop-readiness');check(section&&section.getBoundingClientRect().height>0,'Readiness is hidden');
  section.querySelector('summary').click();check(section.querySelector('details').open,'Check details cannot be opened');
  const editorial=section.querySelector('.shop-readiness-editorial');editorial.querySelector('summary').click();
  check(editorial.open,'Editorial findings cannot be opened');
  const finding=editorial.querySelector('[data-check="item_descriptions"] [data-record-id="503"]');
  check(finding&&finding.textContent.includes('Long ä & <'+'script>fixture</'+'script>'),'Record type/title/reason missing or unescaped');
  check(!section.querySelector('script'),'Finding inserted executable HTML');
  const edit=finding.querySelector('a');check(edit&&edit.getAttribute('href').endsWith('/items/item/edit/id/503'),'Wrong record edit link');
  edit.focus();check(d.activeElement===edit&&edit.getBoundingClientRect().height>0,'Edit link cannot receive keyboard focus');
  check(editorial.querySelector('.shop-readiness-count'),'Finding totals missing');
  check(!section.textContent.includes('ADMIN_GOLIVE'),'Untranslated readiness labels');
  check(section.querySelector('[data-check="freight"][data-status="ready"]'),'Configured freight is not ready');
  check(section.querySelector('[data-check="legal"][data-status="warning"]'),'Legal acceptance certified');
  check(section.querySelector('[data-readiness-status="warning"]'),'Synthetic fixture released');
  check(!section.querySelector('input,select,button,form'),'Readiness can mutate data');
  check(d.documentElement.scrollWidth<=w.innerWidth,'Admin page horizontal overflow');
  check(section.scrollWidth<=section.clientWidth,'Readiness horizontal overflow');
  check(!d.body.textContent.includes('fixture-secret-never-render'),'Credentials exposed');
  const settings=d.querySelector('a[href="#tabsettings"]');check(settings,'Settings tab missing');settings.click();
  const pass=d.querySelector('input[name="smtppass"]');check(pass&&pass.getBoundingClientRect().width>0&&pass.value==='','Shop password field hidden or filled');
  const describe=()=>pass.closest('.dw-field').querySelector('.dw-field__description').textContent;
  check(describe().includes(TEXT.ready),'Stored password state missing');
  check(pass.closest('.dw-field').getBoundingClientRect().right<=w.innerWidth+1&&d.documentElement.scrollWidth<=w.innerWidth,'Shop SMTP fields overflow');
  pass.value='ü'.repeat(363);pass.dispatchEvent(new Event('change',{bubbles:true}));
  check(pass.classList.contains('is-invalid')&&pass.closest('.dw-field').textContent.includes(TEXT.long),'Overlong password error not shown at the field');
  pass.value='Synthetic-Ü-browser';pass.dispatchEvent(new Event('change',{bubbles:true}));
  check(!pass.classList.contains('is-invalid')&&pass.value===''&&describe().includes(TEXT.ready),'Saved password not cleared with its state');
  const host=d.querySelector('input[name="smtphost"]');host.value='other.example.invalid';host.dispatchEvent(new Event('change',{bubbles:true}));
  check(describe().includes(TEXT.again),'Server change does not ask for the password again');
  host.value='smtp.example.invalid';host.dispatchEvent(new Event('change',{bubbles:true}));
 }catch(e){failures.push(e.message)}
 document.querySelector('#metrics').textContent=JSON.stringify({checks,failures});
},500)};
'''
        script = script.replace('TEXT', json.dumps(texts[locale]))
        source = origin + edit + '&locale=' + locale
        (work/'shipping-browser.html').write_text('<!doctype html><iframe src="' + source + '" style="width:' + str(width) + 'px;height:2000px;border:0"></iframe><pre id="metrics"></pre><script>' + script + '</script>')
        with tempfile.TemporaryDirectory(prefix='dewawi-readiness-chromium-') as profile:
            run = subprocess.run([chrome, '--headless', '--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage', '--user-data-dir=' + profile, '--window-size=1400,2200', '--virtual-time-budget=7000', '--dump-dom', origin + '/shipping-browser.html'], capture_output=True, text=True, timeout=45)
        metrics = re.findall(r'<pre id="metrics">(.*?)</pre>', run.stdout, re.S)
        check(run.returncode == 0 and metrics and metrics[-1], 'Readiness browser did not complete')
        result = json.loads(html.unescape(metrics[-1]))
        check(not result['failures'], str(width) + ' ' + locale + ': ' + '; '.join(result['failures']))
        checks += result['checks']
query(f"UPDATE shop SET smtphost='{host}', smtpuser='{user}', smtpcredential='{original}' WHERE id = 51")
print(f'PASS: {checks} go-live admin integration, shop SMTP settings, missing schema, authorization, DE/EN and desktop/mobile Chromium checks')
