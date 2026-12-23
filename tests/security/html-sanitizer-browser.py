"""Chromium check of the sanitized editor HTML corpus of html-sanitizer.php.

Every sanitized output is delivered as part of a normal HTML page (parser-inserted, as on shop and ERP pages). The page
traps alert() and errors; afterwards the rendered DOM is checked for active elements, event handlers and the URLs as
the browser resolved them. The browser's own serialization of each output is sanitized again and must stay unchanged.
Only temporary files and a loopback HTTP server are used.
"""
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import html
import importlib.util
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import threading

sys.dont_write_bytecode = True
root = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location('html_sanitizer_browser', root / 'tests/site/accessibility-http.py')
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)

with tempfile.TemporaryDirectory(prefix='dewawi-html-sanitizer-') as work:
    result = subprocess.run(['php', str(root / 'tests/security/html-sanitizer.php'), work], capture_output=True, text=True)
    print(result.stdout.strip(), result.stderr.strip(), sep='\n' if result.stderr else '')
    if not (Path(work) / 'corpus.json').is_file():
        raise SystemExit('Sanitizer corpus was not written')
    corpus = json.loads((Path(work) / 'corpus.json').read_text())
    sections = ''.join(f'<section data-case="{case["id"]}" data-managed="{int(case["managed"])}" data-https="{int(case["https"])}">{case["output"]}</section>' for case in corpus)
    page = ('<!doctype html><html><head><meta charset="utf-8"><title>Sanitizer corpus</title><script>window.hits=[];'
            'window.alert=window.prompt=window.confirm=function(m){hits.push(String(m));};window.msgbox=window.alert;'
            'addEventListener("error",function(e){if(e.message)hits.push("error: "+e.message);},true);</script></head><body>'
            + sections + '<p id="end">end</p></body></html>').encode()

    class Handler(BaseHTTPRequestHandler):
        requests = []

        def log_message(self, *args):
            pass

        def do_GET(self):
            Handler.requests.append(self.path)
            body, status = (page, 200) if self.path == '/' else (b'', 404)
            self.send_response(status)
            self.send_header('Content-Type', 'text/html; charset=utf-8')
            self.end_headers()
            self.wfile.write(body)

    server = ThreadingHTTPServer(('127.0.0.1', 0), Handler)
    threading.Thread(target=server.serve_forever, daemon=True).start()
    driver = None
    try:
        driver = browser.WebDriver()
        driver.navigate(f'http://127.0.0.1:{server.server_port}/')
        driver.wait('return !!document.getElementById("end") && [...document.images].every(function(i){return i.complete;})', 20)
        # Interaction that would trigger handlers if any survived.
        driver.execute('''document.querySelectorAll('section *').forEach(function(e){['mouseover','focus','click','toggle','animationstart'].forEach(function(t){
            if (t === 'click' && e.closest('a')) return; e.dispatchEvent(new Event(t, {bubbles: true}));});});''')
        # Elements and attributes of each case's schema as listed by the PHP test.
        report = driver.execute('''var schemas = arguments[0], out = [];
            document.querySelectorAll('section').forEach(function(s){
                var problems = [], managed = s.dataset.managed === '1', https = s.dataset.https === '1', allowed = new Set(schemas[s.dataset.case][0]), attributes = new Set(schemas[s.dataset.case][1]);
                s.querySelectorAll('*').forEach(function(e){
                    var tag = e.localName;
                    if (!allowed.has(tag) || e.namespaceURI !== 'http://www.w3.org/1999/xhtml') problems.push('element ' + tag);
                    [...e.attributes].forEach(function(a){ if (!attributes.has(a.name) || /^on/i.test(a.name)) problems.push('attribute ' + a.name); });
                    if (e.hasAttribute('style') && /url|expression|image|@import|behavior|binding/i.test(e.getAttribute('style'))) problems.push('style ' + e.getAttribute('style'));
                    if (tag === 'a' && e.hasAttribute('href') && ['http:', 'https:', 'mailto:', 'tel:'].indexOf(e.protocol) < 0) problems.push('href ' + e.href);
                    if (tag === 'img') {
                        var src = new URL(e.getAttribute('src'), location.href);
                        if (['http:', 'https:'].indexOf(src.protocol) < 0) problems.push('src ' + src.href);
                        // Marketplace texts may also show pictures from an absolute https address with a host.
                        if (managed && !(https && src.protocol === 'https:' && src.hostname !== '') && (src.origin !== location.origin || !/\\/media\\//.test(src.pathname) || /(^|\\/)\\.\\.(\\/|$)/.test(src.pathname))) problems.push('unmanaged image ' + src.href);
                    }
                });
                out.push({id: +s.dataset.case, problems: problems, browser: s.innerHTML});
            });
            var images = [...document.images].map(function(i){ var u = new URL(i.getAttribute('src'), location.href); return u.origin === location.origin ? u.pathname + u.search : null; });
            return {hits: window.hits, cases: out, title: document.title, images: images.filter(Boolean)};''', [{case['id']: [case['tags'], case['attributes']] for case in corpus}])
    finally:
        if driver:
            driver.close()
        server.shutdown()

    failures = []
    if report['hits']:
        failures.append(f'script executed: {report["hits"][:10]}')
    if report['title'] != 'Sanitizer corpus':
        failures.append(f'document changed by content: {report["title"]}')
    if len(report['cases']) != len(corpus):
        failures.append(f'sections lost or added by content: {len(report["cases"])} of {len(corpus)}')
    by_id = {case['id']: case for case in corpus}
    for rendered in report['cases']:
        if rendered['problems']:
            case = by_id[rendered['id']]
            failures.append(f'{case["schema"]} {case["case"]}: {sorted(set(rendered["problems"]))[:4]} <= {html.escape(case["output"][:120])}')
        by_id[rendered['id']]['browser'] = rendered['browser']
    # Only the page and the same-origin images that remained in the DOM are requested (no styles, imports or prefetches).
    external = [path for path in Handler.requests if path not in ('/', '/favicon.ico') and path not in report['images']]
    if external:
        failures.append(f'unexpected requests: {external[:10]}')

    # Reparsing: the browser serialization of each output sanitizes to the same markup.
    (Path(work) / 'browser.json').write_text(json.dumps([case for case in corpus if 'browser' in case]))
    resanitized = subprocess.run(['php', str(root / 'tests/security/html-sanitizer.php'), 'resanitize', str(Path(work) / 'browser.json')], capture_output=True, text=True)
    try:
        changed = json.loads(resanitized.stdout)['changed']
    except (ValueError, KeyError):
        changed = None
        failures.append('resanitize failed: ' + (resanitized.stdout + resanitized.stderr)[:400])
    for case_id in (changed or [])[:20]:
        case = by_id[case_id]
        failures.append(f'browser reparse changed {case["schema"]} {case["case"]}: {case["output"][:100]!r} -> {case["browser"][:100]!r}')

    for failure in failures[:60]:
        print('FAIL:', failure)
    if failures:
        raise SystemExit(f'{len(failures)} Chromium sanitizer failures')
    print(f'PASS: {len(corpus)} sanitized outputs rendered in Chromium without script execution, active elements, event handlers or unsafe URLs; '
          f'browser serializations sanitize unchanged')
