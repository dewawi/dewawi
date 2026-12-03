from pathlib import Path
import json
import html as html_module
import re
import shutil
import subprocess
import sys

runtime = Path(sys.argv[1]).resolve()
if not str(runtime).startswith('/tmp/dewawi-suppression-db-') or runtime.name != 'runtime':
    raise SystemExit('Only isolated test runtime directories are accepted')
root = Path(__file__).resolve().parents[2]
chromium = shutil.which('chromium')
if not chromium:
    raise SystemExit('Chromium is required for the suppression UI checks')
source = (root / 'js/global.js').read_text()
handler = source[source.index("$(document).on('click', '[data-email-suppression]'"):]
jquery = (root / 'library/jQuery/jquery-1.12.4.min.js').read_text()
css = (root / 'css/ui.css').read_text()
buttons = (runtime / 'suppression-buttons.html').read_text()
script = '''
var baseUrl = '/fixture', requests = [], notices = [];
var Dewawi = {message: function (key) {return key;}};
function pushMessages(message) {notices.push(message);}
window.confirm = function () {return false;};
window.prompt = function () {return null;};
$.ajax = function (options) {requests.push(options); return $.Deferred().reject().promise();};
'''
script += '\nnew Function(' + json.dumps(source) + ');\n' + handler
script += '''
function ensure(ok, message) {if (!ok) throw new Error(message);}
try {
 var button = $('[data-email-suppression]');
 ensure(button.length === 1, 'Missing real suppression control');
 button.trigger('click');
 ensure(requests.length === 0, 'Cancelled release sent a request');
 window.prompt = function () {return 'Verified synthetic request';};
 button.trigger('click');
 ensure(requests.length === 1 && requests[0].type === 'POST' && requests[0].url === '/fixture/contacts/email/suppression', 'Wrong release endpoint');
 ensure(requests[0].data.operation === 'release' && requests[0].data.reason && requests[0].data.csrf.length === 64, 'Missing explicit release or CSRF');
 ensure(!button.prop('disabled') && notices[0] === 'MESSAGES_EMAIL_SUPPRESSION_FAILED', 'Failed request did not restore the control');
 button.data('operation', 'suppress');
 button.trigger('click');
 ensure(requests.length === 1, 'Cancelled suppression sent a request');
 window.confirm = function () {return true;};
 button.trigger('click');
 ensure(requests.length === 2 && requests[1].data.operation === 'suppress', 'Confirmed suppression missing');
 var rect = button[0].getBoundingClientRect();
 ensure(rect.width > 0 && rect.left >= 0 && rect.right <= window.innerWidth, 'Suppression control overflows viewport');
 ensure(window.innerWidth === EXPECTED_WIDTH, 'Wrong viewport width');
 document.getElementById('result').textContent = 'PASS';
 parent.postMessage('PASS', '*');
} catch (error) {document.getElementById('result').textContent = 'FAIL: ' + error.message; parent.postMessage('FAIL: ' + error.message, '*');}
'''
html = '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>' + css + '</style>'
html += '<main class="dw-multiform"><div class="dw-multiform__item"><div class="dw-multiform__actions">' + buttons + '</div></div></main><pre id="result">NOT RUN</pre>'
html += '<script>' + jquery.replace('</script', '<\\/script') + '</script><script>' + script.replace('</script', '<\\/script') + '</script>'
page = runtime / 'suppression-ui.html'
for width in [320, 1024]:
    inner = html.replace('EXPECTED_WIDTH', str(width))
    outer = '<!doctype html><meta charset="utf-8"><style>body{margin:0}</style><pre id="result">NOT RUN</pre><script>addEventListener("message",function(e){document.getElementById("result").textContent=e.data;});</script>'
    outer += '<iframe style="border:0;width:' + str(width) + 'px;height:800px" srcdoc="' + html_module.escape(inner, quote=True) + '"></iframe>'
    page.write_text(outer)
    result = subprocess.run([chromium, '--headless', '--no-sandbox', '--disable-gpu', '--disable-background-networking', '--no-first-run', '--disable-extensions', '--host-resolver-rules=MAP * 0.0.0.0', '--user-data-dir=' + str(runtime / ('browser-' + str(width))), '--window-size=' + str(width) + ',800', '--dump-dom', page.as_uri()], text=True, stdout=subprocess.PIPE, stderr=subprocess.PIPE, timeout=30)
    match = re.search(r'<pre id="result">([^<]+)</pre>', result.stdout)
    if result.returncode or not match or match.group(1) != 'PASS':
        raise SystemExit('Chromium ' + str(width) + ': ' + (match.group(1) if match else 'test page did not execute'))
    print('PASS: Chromium suppression confirmation, CSRF, error recovery and layout at ' + str(width) + 'px')
