"""Exercise real layout scripts and widgets with one explicitly selected jQuery core."""
import argparse
import hashlib
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
import importlib.util
import json
from pathlib import Path
import re
import sys
import threading

sys.dont_write_bytecode = True
ROOT = Path(__file__).resolve().parents[2]
parser = argparse.ArgumentParser()
parser.add_argument('--jquery', type=Path, required=True)
parser.add_argument('--migrate', type=Path)
parser.add_argument('--datepicker', type=Path)
parser.add_argument('--report', type=Path, required=True)
args = parser.parse_args()
core = args.jquery.resolve().read_bytes()
migrate = args.migrate.resolve().read_bytes() if args.migrate else b''
datepicker = args.datepicker.resolve().read_bytes() if args.datepicker else b''
spec = importlib.util.spec_from_file_location('jquery_browser', ROOT/'tests/site/accessibility-http.py')
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)
template = Path(__file__).with_suffix('.html').read_text()


class Handler(SimpleHTTPRequestHandler):
    def __init__(self, *values, **options):
        super().__init__(*values, directory=str(ROOT), **options)

    def log_message(self, *values):
        pass

    def do_GET(self):
        path = self.path.split('?', 1)[0]
        if path.endswith(('/_fixture/core.js', '/_fixture/migrate.js', '/_fixture/datepicker.js')):
            self.send_response(200)
            self.send_header('Content-Type', 'text/javascript')
            self.end_headers()
            self.wfile.write(datepicker if path.endswith('datepicker.js') else migrate if path.endswith('migrate.js') else core)
            return
        match = re.fullmatch(r'(/erp)?/_fixture/(layout|plain)/(de-DE|en-US)', path)
        if match:
            prefix, context, locale = match.groups()
            prefix = prefix or ''
            layout = (ROOT/f'application/layouts/scripts/{context}.phtml').read_text()
            scripts = []
            for src in re.findall(r'<script\b[^>]*\bsrc="([^"]+)"', layout):
                src = re.sub(r'<\?php echo \$this->baseUrl\(\); \?>', prefix, src)
                src = re.sub(r'<\?php echo (?:\$this->language|\$this->escape\(\$this->language\)); \?>', locale, src)
                src = re.sub(r'<\?php.*?\?>', '', src)
                if re.search(r'/library/jQuery/jquery-\d+\.', src):
                    scripts.append(f'<script src="{prefix}/_fixture/core.js"></script>')
                    if migrate:
                        scripts.append(f'<script src="{prefix}/_fixture/migrate.js"></script>')
                elif datepicker and re.search(r'/datepicker/datepicker(?:\.min)?\.js', src):
                    scripts.append(f'<script src="{prefix}/_fixture/datepicker.js"></script>')
                else:
                    scripts.append(f'<script src="{src}"></script>')
            html = template.replace('__PREFIX__', prefix).replace('__LOCALE__', locale).replace('<!-- layout scripts -->', '\n'.join(scripts))
            self.send_response(200)
            self.send_header('Content-Type', 'text/html; charset=utf-8')
            self.end_headers()
            self.wfile.write(html.encode())
            return
        if path.startswith('/erp/'):
            self.path = self.path[4:]
        super().do_GET()


server = ThreadingHTTPServer(('127.0.0.1', 0), Handler)
thread = threading.Thread(target=server.serve_forever, daemon=True)
thread.start()
driver = None
results = []
try:
    driver = browser.WebDriver()
    for prefix in ['', '/erp']:
        for context in ['layout', 'plain']:
            for locale in ['de-DE', 'en-US']:
                driver.navigate(f'http://127.0.0.1:{server.server_port}{prefix}/_fixture/{context}/{locale}')
                driver.wait('return !!window.fixtureResult', timeout=10)
                result = driver.execute('return window.fixtureResult')
                result.update(prefix=prefix, context=context, locale=locale)
                results.append(result)
                print(json.dumps(result), flush=True)
finally:
    if driver:
        driver.close()
    server.shutdown()
    server.server_close()
    args.report.parent.mkdir(parents=True, exist_ok=True)
    args.report.write_text(json.dumps({'core_sha256': hashlib.sha256(core).hexdigest(), 'migrate_sha256': hashlib.sha256(migrate).hexdigest() if migrate else None, 'results': results}, indent=2))
if len(results) != 8 or any(r['errors'] for r in results):
    raise SystemExit(1)
print('PASS:', sum(r['checks'] for r in results), 'layout/core, cookie, input, locale, widget and AJAX checks')
