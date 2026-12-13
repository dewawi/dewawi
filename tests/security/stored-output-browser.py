"""Chromium check of the shop and ERP pages rendered by stored-output.php.

Each rendering is served from a loopback HTTP server with the real stylesheet, at desktop and mobile width. alert(), prompt(),
confirm() and errors are trapped; handlers would be triggered by dispatched events. The resulting DOM must not contain
event handlers, scripts or script URLs from stored content (markers "xss"). Optional: screenshots to a directory.
"""
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import base64
import importlib.util
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import threading

sys.dont_write_bytecode = True
root = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location('stored_output_browser', root / 'tests/site/accessibility-http.py')
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)
shots = Path(sys.argv[1]) if len(sys.argv) > 1 else None
# Templates with inline jQuery code run as on the real pages.
JQUERY = 'library/jQuery/jquery-4.1.0.min.js'
TRAP = ('<script>window.hits=[];window.alert=window.prompt=window.confirm=function(m){hits.push(String(m));};'
        'addEventListener("error",function(e){if(e.message)hits.push("error: "+e.message);},true);</script>')


def inspect(driver, url):
    driver.navigate(url)
    driver.wait('return document.readyState === "complete"', 10)
    driver.execute('''document.querySelectorAll('body *').forEach(function(e){['mouseover','focus','click','animationstart','load','error'].forEach(function(t){
        if (t === 'click' && (e.closest('a') || e.closest('form') || e.closest('button'))) return; e.dispatchEvent(new Event(t, {bubbles: true}));});});''')
    return driver.execute('''var problems = [];
        document.querySelectorAll('*').forEach(function(e){
            [...e.attributes].forEach(function(a){ if (/^on/i.test(a.name) && /xss/.test(a.value)) problems.push('handler ' + a.name + ' on ' + e.localName); });
            if (['script', 'svg', 'iframe', 'object', 'embed', 'style'].indexOf(e.localName) >= 0 && /xss|display: *none/.test(e.outerHTML)) problems.push('element ' + e.localName);
            ['href', 'src', 'action', 'formaction'].forEach(function(n){ if (e.hasAttribute(n) && /^(javascript|data|vbscript):/i.test(new URL(e.getAttribute(n), location.href).protocol + ':')) problems.push('url ' + n); });
        });
        return {hits: window.hits || ['trap missing'], problems: problems, text: document.body.innerText.indexOf('Leise & effizient') >= 0 || /R&D (<b>)?Profi/.test(document.body.innerText) || document.body.innerText.indexOf('Fehler <img') >= 0 || document.body.innerText.indexOf('+49 <img') >= 0,
            overflow: document.documentElement.scrollWidth - innerWidth};''')


with tempfile.TemporaryDirectory(prefix='dewawi-stored-output-') as work:
    result = subprocess.run(['php', str(root / 'tests/security/stored-output.php'), work], capture_output=True, text=True)
    print(result.stdout.strip(), result.stderr.strip(), sep='\n' if result.stderr else '')
    if not (Path(work) / 'pages.json').is_file():
        raise SystemExit('Stored output renderings were not written')
    # The browser checks also run when the PHP checks failed, so both results are visible.
    failures = ['PHP stored output checks failed'] if result.returncode else []
    pages = json.loads((Path(work) / 'pages.json').read_text())
    documents = {}
    for index, (name, page) in enumerate(pages.items()):
        markup = page['html']
        head = f'<meta charset="utf-8"><link rel="stylesheet" href="/{page["stylesheet"]}">' + TRAP + f'<script src="/{JQUERY}"></script>'
        documents[f'/page/{index}'] = (name, (markup.replace('<head>', '<head>' + TRAP, 1) if '<head>' in markup
                                              else f'<!doctype html><html lang="de"><head>{head}<title>{name}</title></head><body>{markup}<p id="end">end</p></body></html>').encode())

    class Handler(BaseHTTPRequestHandler):
        def log_message(self, *args):
            pass

        def do_GET(self):
            path = self.path.split('?')[0]
            if path in documents:
                body, kind = documents[path][1], 'text/html; charset=utf-8'
            elif path in ('/css/ui.css', '/css/shop.css', '/' + JQUERY):
                body, kind = (root / path.lstrip('/')).read_bytes(), 'text/css' if path.endswith('.css') else 'text/javascript'
            else:
                body, kind = b'', 'text/plain'
            self.send_response(200 if body else 404)
            self.send_header('Content-Type', kind)
            self.end_headers()
            self.wfile.write(body)

    server = ThreadingHTTPServer(('127.0.0.1', 0), Handler)
    threading.Thread(target=server.serve_forever, daemon=True).start()
    checks, driver = 0, None
    try:
        driver = browser.WebDriver()
        for width in (1280, 390):
            driver.emulate_viewport(width)
            for path, (name, _) in documents.items():
                try:
                    report = inspect(driver, f'http://127.0.0.1:{server.server_port}{path}')
                except Exception as error:
                    # A real dialog (e.g. from a frame without the trap) blocks WebDriver: executed content.
                    failures.append(f'{name} at {width}px opened a dialog or failed: {str(error)[:160]}')
                    try:
                        driver.command('POST', '/alert/dismiss')
                    except Exception:
                        pass
                    continue
                checks += 3
                if report['hits']:
                    failures.append(f'{name} at {width}px executed: {report["hits"][:5]}')
                if report['problems']:
                    failures.append(f'{name} at {width}px: {sorted(set(report["problems"]))[:6]}')
                if not report['text']:
                    failures.append(f'{name} at {width}px does not show the stored content as text')
                if shots and name in ('shop item', 'shop category', 'email history', 'tasks view'):
                    shots.mkdir(parents=True, exist_ok=True)
                    (shots / f'{name.replace(" ", "-")}-{width}.png').write_bytes(base64.b64decode(driver.command('GET', '/screenshot')))
                if name == 'email history':
                    print(f'email history at {width}px: horizontal overflow {report["overflow"]}px')
    finally:
        if driver:
            driver.close()
        server.shutdown()

    for failure in failures:
        print('FAIL:', failure)
    if failures:
        raise SystemExit(f'{len(failures)} Chromium stored output failures')
    print(f'PASS: {checks} Chromium checks of {len(documents)} stored shop and ERP renderings at 1280 and 390 px without script execution, handlers or script URLs')
