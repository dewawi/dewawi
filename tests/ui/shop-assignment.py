"""Exercise shop assignment events with real ERP scripts and a recording HTTP fixture."""
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import importlib.util
import json
from pathlib import Path
import re
import sys
import threading
import urllib.parse

sys.dont_write_bytecode = True
root = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location('shop_assignment_browser', root / 'tests/site/accessibility-http.py')
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)
view = (root / 'application/modules/items/views/scripts/item/edit.phtml').read_text()
button = re.search(r'<button[^>]*data-shop-assignment-confirm>.*?</button>', view).group()
button = re.sub(r'<\?php.*?\?>', 'Confirm shop assignment', button)
scripts = ['library/jQuery/jquery-4.1.0.min.js', 'library/jQuery/formatCurrency/jquery.formatCurrency-1.4.0.min.js', 'library/jQuery/datepicker/datepicker.js', 'library/jQuery/jquery.autosize.min.js', 'js/global.js']
page = '''<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="dewawi-csrf-token" content="fixture-token"><link rel="stylesheet" href="/css/ui.css">
<script>var baseUrl='',language='en-US',module='items',controller='item',action='edit',id=1,cookiePath='/';
window.fixtureErrors=[];addEventListener('error',e=>fixtureErrors.push(e.message));</script></head><body>
<div id="messages"></div><div class="dw-alert">Assigned but disabled. __BUTTON__</div>
<div class="edit"><form><select name="shopid" data-shop-assignment="shop"><option value="0">None</option><option value="1" selected>First shop</option><option value="3">Second shop</option></select>
<select name="shopcatid" data-shop-assignment="category"><option value="0">None</option><option value="101" selected>Devices</option></select>
<input name="title" value="Fixture"><textarea name="description" id="description">Initial</textarea></form></div>
__SCRIPTS__<script>$(function(){window.fixtureReady=true;});</script></body></html>'''.replace('__BUTTON__', button).replace('__SCRIPTS__', ''.join(f'<script src="/{script}"></script>' for script in scripts))


class Handler(BaseHTTPRequestHandler):
    calls = []
    pages = 0
    reject = False

    def log_message(self, *args):
        pass

    def send(self, body, mime):
        self.send_response(200)
        self.send_header('Content-Type', mime)
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        path = urllib.parse.urlsplit(self.path).path
        if path == '/':
            Handler.pages += 1
            self.send(page.encode(), 'text/html')
        elif path == '/items/item/get':
            self.send(json.dumps({'ok': True, 'options': {'0': 'None', '103': 'Second category'}}).encode(), 'application/json')
        elif path.lstrip('/') in scripts + ['css/ui.css']:
            self.send((root / path.lstrip('/')).read_bytes(), 'text/css' if path.endswith('.css') else 'application/javascript')
        else:
            self.send(b'', 'text/plain')

    def do_POST(self):
        values = urllib.parse.parse_qs(self.rfile.read(int(self.headers['Content-Length'])).decode(), keep_blank_values=True)
        Handler.calls.append((self.path, values, self.headers.get('X-DEWAWI-CSRF')))
        self.send(json.dumps({'ok': not Handler.reject, 'message': 'save_failed', 'values': {}, 'display': {}}).encode(), 'application/json')


server = ThreadingHTTPServer(('127.0.0.1', 0), Handler)
threading.Thread(target=server.serve_forever, daemon=True).start()
driver = None
try:
    driver = browser.WebDriver()
    for width in [1280, 390]:
        driver.emulate_viewport(width)
        driver.navigate(f'http://127.0.0.1:{server.server_port}/')
        driver.wait('return window.fixtureReady === true')
        Handler.calls.clear()
        driver.execute("$('[name=description]').val('Unrelated edit').trigger('change')")
        assert Handler.calls[-1][1] == {'description': ['Unrelated edit']}, Handler.calls
        driver.execute("$('[name=shopid]').val('3').trigger('change')")
        driver.wait("return $('[name=shopcatid] option[value=103]').length === 1")
        assert Handler.calls[-1][1] == {'shopid': ['3'], 'shopcatid': ['0']}, Handler.calls
        driver.execute("$('[name=shopcatid]').val('103').trigger('change')")
        assert Handler.calls[-1][1] == {'shopcatid': ['103']}, Handler.calls
        Handler.reject = True
        pages = Handler.pages
        driver.click('[data-shop-assignment-confirm]')
        assert Handler.pages == pages and not driver.execute("return $('[data-shop-assignment-confirm]').prop('disabled')"), 'Failed confirmation reloaded or disabled retry'
        Handler.reject = False
        driver.click('[data-shop-assignment-confirm]')
        driver.wait(f'return document.readyState === "complete" && window.fixtureReady === true && document.querySelector("[name=shopid]").value === "1"')
        assert Handler.pages > pages and Handler.calls[-1][1] == {'shopid': ['3'], 'shopcatid': ['103']}, Handler.calls
        assert all(call[0] == '/items/item/edit/id/1' and call[2] == 'fixture-token' for call in Handler.calls), Handler.calls
        assert driver.execute('return fixtureErrors') == [], driver.execute('return fixtureErrors')
    print('PASS: desktop/mobile shop confirmation, failed-save retry, category reload, unrelated autosave and CSRF payloads (recording HTTP fixture)')
finally:
    if driver:
        driver.close()
    server.shutdown()
    server.server_close()
