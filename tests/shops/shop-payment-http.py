"""Payment administration through the real ERP controller, using shipping's isolated fixture."""
from pathlib import Path
import html
import http.cookiejar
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
work = Path(sys.argv[2])
if not origin.startswith('http://127.0.0.1:') or not str(work).startswith('/tmp/dewawi-migrations-shipping-'):
    raise SystemExit('Isolated shipping fixture required')
checks = 0
opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
def check(ok, message):
    global checks
    checks += 1
    if not ok:
        raise AssertionError(message)
def request(path, values=None):
    try:
        with opener.open(urllib.request.Request(origin + path, data=urllib.parse.urlencode(values).encode() if values is not None else None), timeout=15) as response:
            return response.status, response.read().decode()
    except urllib.error.HTTPError as error:
        return error.code, error.read().decode()
url = '/admin/shoppayment/edit?shopid=41&kind=methods'
status, content = request(url)
check(status == 200 and 'PAYMENT_' not in content, 'Payment admin form failed or untranslated')
csrf = re.search(r'name="csrf" value="([a-f0-9]+)"', content)[1]
for role in ['guest', 'reader', 'editor', 'denied']:
    check(request(url + '&role=' + role)[0] == 403, 'Unauthorized payment read: ' + role)
    check(request(url + '&role=' + role, {'csrf': csrf})[0] == 403, 'Unauthorized payment write: ' + role)
check(request(url + '&tenant=8')[0] == 404, 'Cross-tenant payment read')
check(request(url + '&tenant=9')[0] == 403, 'Item sharing grants payment admin')
check(request(url + '&tenant=9&share_admin=1')[0] == 200, 'Authorized parent-child administration rejected')
check(request(url, {'csrf': 'bad'})[0] == 403, 'Payment CSRF bypass')
check(request('/admin/shoppayment/delete?shopid=41')[0] == 404, 'Unvalidated payment delete action')
check(request('/admin/shoppayment/edit?shopid=41&kind=credits')[0] == 403, 'Administrator without contact rights can inspect credits')
for kind in ['settings']:
    check(request('/admin/shoppayment/edit?shopid=41&kind=' + kind)[0] == 200, 'Settings/credit form unavailable')
values = {'csrf': csrf, 'kind': 'prepayment', 'title': 'HTTP transfer <script>bad</script>', 'active': 1, 'audience': 'guest', 'deliveryallowed': 1, 'pickupallowed': 0, 'instructions': 'Transfer using order number', 'payee': 'Fixture beneficiary', 'iban': 'DE89370400440532013000', 'paymentreference': 'Order number', 'due_days': '', 'ordering': 1, 'paymentmethodid': 901}
status, content = request(url, dict(values, iban='bad'))
check(status == 200 and 'role="alert"' in content and 'PAYMENT_' not in content, 'Incomplete prepayment not explained')
status, content = request(url, dict(values, kind='invoice', due_days='14'))
check(status == 200 and 'role="alert"' in content, 'Guest invoice administration accepted')
status, content = request(url, values)
check(status == 200 and '&lt;script&gt;bad&lt;/script&gt;' in content and '<script>bad</script>' not in content, 'Payment save/PRG or escaping failed')
status, content = request('/admin/shoppayment/edit?shopid=41&kind=settings', {'csrf': csrf, 'paymentconfigured': '1'})
check(status == 200 and 'Konfigurierter Zahlungsbetrieb' in content, 'Explicit payment activation failed')
chrome = shutil.which('chromium') or shutil.which('google-chrome')
for locale in ['de_DE', 'en_US']:
    for width in [1280, 390, 320]:
        source = origin + url + '&locale=' + locale
        script = r'''
const frame=document.querySelector('iframe');frame.onload=()=>{frame.onload=null;setTimeout(async()=>{
let d=frame.contentDocument,w=frame.contentWindow,$=w.jQuery,checks=0,failures=[];
const check=(ok,message)=>{checks++;if(!ok)throw Error(message)};
try {
 check(d.documentElement.scrollWidth<=w.innerWidth,'Payment admin overflow');
 check(!d.body.textContent.includes('PAYMENT_'),'Untranslated admin payment labels');
 const form=d.querySelector('[data-shop-payment-form]');
 check(form.getAttribute('data-autosave')==='false','Payment form unexpectedly auto-saves');
 check(!$('#payment-active').prop('checked'),'New method automatically active');
 $('#payment-kind').val('invoice').trigger('change');
 check($('#payment-audience').val()==='verified'&&$('#payment-audience option[value="guest"]').prop('disabled'),'Invoice permits guest audience');
 check($('#payment-due_days').prop('required')&&!$('[data-payment-field="due_days"]').prop('hidden'),'Invoice due days hidden or optional');
 check($('[data-payment-field="iban"]').prop('hidden'),'Invoice asks for bank details');
 $('#payment-kind').val('pickup').trigger('change');
 check(!$('#payment-deliveryallowed').prop('checked')&&$('#payment-deliveryallowed').prop('disabled')&&$('#payment-pickupallowed').prop('checked'),'Pickup permits delivery');
 $('#payment-kind').val('prepayment').trigger('change');
 check(!$('[data-payment-field="iban"]').prop('hidden')&&!$('#payment-due_days').prop('required'),'Prepayment fields not restored');
 $('#payment-title').val('Browser inactive payment WIDTH LOCALE');$('#payment-audience').val('guest');$('#payment-deliveryallowed').prop('checked',true);$('#payment-pickupallowed').prop('checked',false);$('#payment-ordering').val('5');
 const before=d;form.requestSubmit();
 for(let i=0;i<100;i++){await new Promise(resolve=>setTimeout(resolve,60));if(frame.contentDocument!==before&&frame.contentDocument.querySelector('ul'))break}
 d=frame.contentDocument;w=frame.contentWindow;
 check(d.body.textContent.includes('Browser inactive payment WIDTH LOCALE'),'Native payment save failed');
 check(d.documentElement.scrollWidth<=w.innerWidth,'Payment list overflow');
} catch(error){failures.push(String(error.stack||error))}
document.querySelector('#metrics').textContent=JSON.stringify({checks,failures});
},350)};
'''.replace('WIDTH', str(width)).replace('LOCALE', locale)
        (work/'shipping-browser.html').write_text('<!doctype html><iframe style="height:1900px;width:' + str(width) + 'px;border:0" src="' + html.escape(source, quote=True) + '"></iframe><pre id="metrics"></pre><script>' + script + '</script>')
        with tempfile.TemporaryDirectory(prefix='dewawi-payment-admin-chromium-') as profile:
            result = subprocess.run([chrome, '--headless', '--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage', '--user-data-dir=' + profile, '--window-size=1400,2200', '--virtual-time-budget=10000', '--dump-dom', origin + '/shipping-browser.html'], capture_output=True, text=True, timeout=45)
        metrics = re.findall(r'<pre id="metrics">(.*?)</pre>', result.stdout, re.S)
        check(result.returncode == 0 and metrics and metrics[-1], 'Payment admin browser incomplete')
        data = json.loads(html.unescape(metrics[-1]))
        check(not data['failures'], str(width) + ' ' + locale + ': ' + '; '.join(data['failures']))
        checks += data['checks']
print(f'PASS: {checks} payment admin HTTP, CSRF, scoped writes, defaults, invoice restrictions, DE/EN and desktop/mobile Chromium checks')
