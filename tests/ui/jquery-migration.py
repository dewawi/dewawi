"""Exercise real layout scripts and widgets with one explicitly selected jQuery core."""
import argparse
import hashlib
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
import importlib.util
import json
import os
from pathlib import Path
import re
import shutil
import signal
import subprocess
import sys
import tempfile
import threading
import time

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

sys.dont_write_bytecode = True
ROOT = Path(__file__).resolve().parents[2]
parser = argparse.ArgumentParser()
parser.add_argument('--jquery', type=Path, required=True)
parser.add_argument('--migrate', type=Path)
parser.add_argument('--datepicker', type=Path)
parser.add_argument('--editor', action='store_true')
parser.add_argument('--editor-regression', action='store_true')
parser.add_argument('--browser', choices=['chromium', 'firefox', 'webkit'], default='chromium')
parser.add_argument('--driver', type=Path)
parser.add_argument('--report', type=Path, required=True)
args = parser.parse_args()
core = args.jquery.resolve().read_bytes()
migrate = args.migrate.resolve().read_bytes() if args.migrate else b''
datepicker = args.datepicker.resolve().read_bytes() if args.datepicker else b''
spec = importlib.util.spec_from_file_location('jquery_browser', ROOT/'tests/site/accessibility-http.py')
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)
template = (Path(__file__).with_name('editor-migration.html') if args.editor_regression else Path(__file__).with_suffix('.html')).read_text()
editor_bootstrap = r'''
set_include_path($argv[1] . '/library' . PATH_SEPARATOR . get_include_path());
require_once 'Zend/Loader/Autoloader.php';
Zend_Loader_Autoloader::getInstance();
require $argv[1] . '/application/views/helpers/TinyMCE.php';
Zend_Registry::set('Zend_Locale', new Zend_Locale($argv[3]));
$view = new Zend_View();
$view->getHelper('baseUrl')->setBaseUrl($argv[2]);
$helper = new Zend_View_Helper_TinyMCE();
$helper->setView($view);
$helper->TinyMCE();
$helper->TinyMCE();
echo $view->headScript();
'''


class AlternativeDriver(browser.WebDriver):
    def __init__(self):
        self.session = ''
        self.process = None
        self.broadway = None
        self.work = tempfile.TemporaryDirectory(prefix='dewawi-jquery-'+args.browser+'-')
        work = Path(self.work.name)
        self.log = (work/'driver.log').open('w')
        self.port = browser.free_port()
        environment = dict(os.environ)
        try:
            executable = str(args.driver) if args.driver else shutil.which('geckodriver' if args.browser == 'firefox' else 'WebKitWebDriver')
            if not executable:
                raise RuntimeError('A browser WebDriver executable is required')
            if args.browser == 'firefox':
                (work/'profiles').mkdir()
                command = [executable, '--host', '127.0.0.1', '--port', str(self.port), '--profile-root', str(work/'profiles')]
                capabilities = {'browserName': 'firefox', 'moz:firefoxOptions': {'binary': shutil.which('firefox'), 'args': ['-headless']}}
            else:
                (work/'runtime').mkdir(mode=0o700)
                environment.update(GDK_BACKEND='broadway', BROADWAY_DISPLAY=':77', XDG_RUNTIME_DIR=str(work/'runtime'))
                self.broadway = subprocess.Popen(['broadwayd', '-a', '127.0.0.1', '-p', str(browser.free_port()), ':77'], env=environment, stdout=self.log, stderr=self.log)
                time.sleep(.3)
                command = [executable, '--host=127.0.0.1', '--port='+str(self.port)]
                capabilities = {'browserName': 'MiniBrowser'}
            self.process = subprocess.Popen(command, env=environment, stdout=self.log, stderr=self.log)
            self.wait_until_ready()
            response = self.request('POST', '/session', {'capabilities': {'alwaysMatch': capabilities}})
            self.session = response['value']['sessionId']
        except Exception as error:
            self.log.flush()
            diagnostics = (work/'driver.log').read_text()[-2000:]
            self.close()
            raise RuntimeError(args.browser+' startup failed: '+diagnostics) from error

    def close(self):
        if self.process:
            super().close()
        if self.broadway:
            self.broadway.terminate()
            self.broadway.wait(timeout=10)
        self.log.close()
        self.work.cleanup()


class Handler(SimpleHTTPRequestHandler):
    def __init__(self, *values, **options):
        super().__init__(*values, directory=str(ROOT), **options)

    def log_message(self, *values):
        pass

    def end_headers(self):
        self.send_header('Cache-Control', 'no-store')
        super().end_headers()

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
            editor = subprocess.check_output(['php', '-r', editor_bootstrap, str(ROOT), prefix, locale], text=True) if args.editor else ''
            html = html.replace('<!-- editor helper -->', editor)
            self.send_response(200)
            self.send_header('Content-Type', 'text/html; charset=utf-8')
            self.end_headers()
            self.wfile.write(html.encode())
            return
        if path.startswith('/erp/'):
            self.path = self.path[4:]
        super().do_GET()

    def do_POST(self):
        import html
        import urllib.parse
        if not self.path.endswith('/_fixture/editor-post'):
            self.send_error(404)
            return
        values = urllib.parse.parse_qs(self.rfile.read(int(self.headers['Content-Length'])).decode(), keep_blank_values=True)
        self.send_response(int(values.get('_fixture_status', ['200'])[0]))
        self.send_header('Content-Type', 'text/html; charset=utf-8')
        self.end_headers()
        self.wfile.write(('<pre>'+html.escape(json.dumps(values))+'</pre>').encode())


server = ThreadingHTTPServer(('127.0.0.1', 0), Handler)
thread = threading.Thread(target=server.serve_forever, daemon=True)
thread.start()
driver = None
results = []
try:
    driver = browser.WebDriver() if args.browser == 'chromium' else AlternativeDriver()
    for prefix in ['', '/erp']:
        for context in ['layout', 'plain']:
            for locale in ['de-DE', 'en-US']:
                driver.navigate(f'http://127.0.0.1:{server.server_port}{prefix}/_fixture/{context}/{locale}')
                if args.editor_regression:
                    driver.wait('return !!(window.fixtureResult || window.fixtureTyping)', timeout=25)
                    if driver.execute('return !!window.fixtureTyping'):
                        actions = []
                        for char in 'Typed editor input':
                            actions.extend([{'type': 'keyDown', 'value': char}, {'type': 'keyUp', 'value': char}])
                        driver.command('POST', '/actions', {'actions': [{'type': 'key', 'id': 'editor-keyboard', 'actions': actions}]})
                        driver.command('DELETE', '/actions')
                        driver.execute('window.fixtureResume()')
                driver.wait('return !!window.fixtureResult', timeout=120 if args.editor_regression else 20)
                result = driver.execute('return window.fixtureResult')
                result['core_includes'] = driver.execute(r'return [...document.scripts].filter(s=>/\/_fixture\/core\.js$/.test(s.src)).length')
                assert result['core_includes'] == 1, result
                resources = driver.execute('return performance.getEntriesByType("resource").map(e=>e.name)')
                result['asset_resources'] = driver.execute('return performance.getEntriesByType("resource").filter(e=>/\\.(?:js|css)(?:\\?|$)/.test(e.name)).map(e=>({url:new URL(e.name).pathname,bytes:e.encodedBodySize,transfer:e.transferSize}))')
                result['frame_asset_resources'] = driver.execute('return [...document.querySelectorAll("iframe")].flatMap(frame=>frame.contentWindow.performance.getEntriesByType("resource").filter(e=>/\\.(?:js|css)(?:\\?|$)/.test(e.name)).map(e=>({frame:frame.id,url:e.name,bytes:e.encodedBodySize,transfer:e.transferSize})))')
                result['frame_network_urls'] = driver.execute('return [...document.querySelectorAll("iframe")].flatMap(frame=>frame.contentWindow.performance.getEntriesByType("resource").map(e=>e.name))')
                assert not [url for url in resources if url.startswith(('http:', 'https:')) and not url.startswith(f'http://127.0.0.1:{server.server_port}/')], resources
                assert all(row['url'].startswith(f'http://127.0.0.1:{server.server_port}/') for row in result['frame_asset_resources']), result['frame_asset_resources']
                assert all(not url.startswith(('http:', 'https:')) or url.startswith(f'http://127.0.0.1:{server.server_port}/') for url in result['frame_network_urls']), result['frame_network_urls']
                result.update(prefix=prefix, context=context, locale=locale, browser=args.browser, user_agent=driver.execute('return navigator.userAgent'))
                results.append(result)
                print(json.dumps(result), flush=True)
                if args.editor_regression and result['errors']:
                    raise AssertionError(result['errors'])
finally:
    if driver:
        driver.close()
    server.shutdown()
    server.server_close()
    args.report.parent.mkdir(parents=True, exist_ok=True)
    args.report.write_text(json.dumps({'core_sha256': hashlib.sha256(core).hexdigest(), 'migrate_sha256': hashlib.sha256(migrate).hexdigest() if migrate else None, 'results': results}, indent=2))
if len(results) != 8 or any(r['errors'] or (migrate and r['migrate']) for r in results):
    raise SystemExit(1)
print('PASS:', sum(r['checks'] for r in results), 'layout/core, cookie, input, locale, widget and AJAX checks')
