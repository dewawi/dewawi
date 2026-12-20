"""UI3 browser checks: standard action icons on original ERP pages through the read-only synthetic fixture."""
from pathlib import Path
from urllib.parse import urlencode
import argparse
import base64
import importlib.util
import json
import os
import signal
import subprocess
import sys
import tempfile
import time
import urllib.request

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

sys.dont_write_bytecode = True
root = Path(__file__).resolve().parents[2]
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--output', type=Path, default=Path('/tmp/dewawi-ui3'))
parser.add_argument('--capture-only', action='store_true', help='Only take screenshots (e.g. of an older tree), no assertions')
parser.add_argument('--widths', default='320,390,768,1280,1440')
args = parser.parse_args()
args.output.mkdir(parents=True, exist_ok=True)
spec = importlib.util.spec_from_file_location('ui3_driver', root / 'tests/site/accessibility-http.py')
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)

PAGES = {
    'sales-quote': '/sales/quote', 'sales-salesorder': '/sales/salesorder', 'sales-invoice': '/sales/invoice', 'sales-deliveryorder': '/sales/deliveryorder',
    'sales-creditnote': '/sales/creditnote', 'sales-reminder': '/sales/reminder', 'sales-quote-edit': '/sales/quote/edit/id/17', 'sales-invoice-edit': '/sales/invoice/edit/id/17',
    'purchases-quoterequest': '/purchases/quoterequest', 'purchases-purchaseorder': '/purchases/purchaseorder', 'purchases-purchaseorder-edit': '/purchases/purchaseorder/edit/id/17',
    'contacts': '/contacts/contact', 'contacts-select': '/contacts/contact/select', 'items': '/items/item', 'items-select': '/items/item/select', 'items-stock': '/items/stock',
    'items-ledger': '/items/ledger', 'items-pricerule': '/items/pricerule', 'processes': '/processes/process', 'tasks': '/tasks/task', 'campaigns': '/campaigns/campaign',
    'campaigns-edit': '/campaigns/campaign/edit/id/17', 'ebay-account': '/ebay/account', 'admin-shop': '/admin/shop', 'dashboard': '/?fixture_dashboard=all',
}
# Documented exceptions (tests/ui/ui3-buttons.md): Index-Apply, dashboard row actions without a contract, the app shell menu toggle.
ALLOWED_LEGACY = "b.matches('[name=apply]') && /\\/(contacts\\/contact|items\\/(item|pricerule))$/.test(location.pathname) || location.search.includes('fixture_dashboard') && b.matches('.dw-row-actions button[name=edit],.dw-row-actions button[name=copy],.dw-row-actions button[name=pdf]') || b.matches('.dw-mobile-nav__toggle') || /\\/admin\\//.test(location.pathname) && b.matches('.dw-row-actions button[name=delete]') || /\\/processes\\/process$/.test(location.pathname) && b.matches('.dw-row-actions button[name=pdf]')"
METRICS = r'''
var visible = e => { var r = e.getBoundingClientRect(), s = getComputedStyle(e); return r.width > 0 && r.height > 0 && s.visibility !== 'hidden' && !e.closest('[hidden]'); };
var scrolls = e => { for (var p = e.parentElement; p; p = p.parentElement) { var o = getComputedStyle(p).overflowX; if (o === 'auto' || o === 'scroll') return true; } return false; };
var controls = [...document.querySelectorAll('.dw-btn--control')].filter(visible), width = document.documentElement.clientWidth;
var name = b => (b.getAttribute('aria-label') || b.textContent).trim();
var heights = {};
// Height consistency for single-line controls; long labels wrap instead of being clipped.
var wrapped = b => { var l = b.querySelector('.dw-btn__label'); return l && l.getBoundingClientRect().height > parseFloat(getComputedStyle(l).lineHeight) * 1.5; };
controls.forEach(b => { var size = (b.className.match(/dw-btn--(sm|md|touch)/) || [])[1]; if (size && !wrapped(b)) (heights[size] = heights[size] || []).push(Math.round(b.getBoundingClientRect().height)); });
return {
  controls: controls.length,
  icons: controls.filter(b => b.querySelector('svg use')).length,
  unresolved: controls.filter(b => { var u = b.querySelector('svg use'); return u && (!document.getElementById(u.getAttribute('href').slice(1)) || u.getBBox().width === 0); }).map(name),
  invisibleIcons: controls.filter(b => { var s = b.querySelector('svg'); if (!s) return false; var r = s.getBoundingClientRect(); return r.width < 12 || r.height < 12; }).map(name),
  unnamed: controls.filter(b => !name(b) || /^[A-Z][A-Z0-9_-]+$/.test(name(b))).map(b => b.outerHTML.slice(0, 120)),
  clipped: controls.filter(b => !scrolls(b) && !b.closest('table') && (b.getBoundingClientRect().right > width + 1 || b.getBoundingClientRect().left < -1)).map(name),
  // Wide list tables are clipped at tablet widths already before UI3; reported for UI5 (table structure), not asserted here.
  tableClipped: controls.filter(b => b.closest('table') && b.getBoundingClientRect().right > width + 1).length,
  labelOverflow: controls.filter(b => { var l = b.querySelector('.dw-btn__label'); return l && l.scrollWidth > l.clientWidth + 1; }).map(name),
  toolbarOverflow: [...document.querySelectorAll('.dw-toolbar__main, .dw-row-actions')].filter(visible).filter(t => !scrolls(t) && t.scrollWidth > t.clientWidth + 1).length,
  pageOverflow: document.documentElement.scrollWidth > width + 1,
  heights: Object.fromEntries(Object.entries(heights).map(([k, v]) => [k, [Math.min(...v), Math.max(...v)]])),
  legacy: [...document.querySelectorAll('button.dw-btn:not(.dw-btn--control), a.dw-btn:not(.dw-btn--control)')].filter(visible).filter(b => !(''' + ALLOWED_LEGACY + ''')).map(b => (b.name || b.dataset.action || b.textContent.trim()).slice(0, 40)),
  pins: [...document.querySelectorAll('button[onclick^="pin("]')].map(b => ({pressed: b.getAttribute('aria-pressed'), fill: getComputedStyle(b.querySelector('svg')).fill, title: b.title, name: name(b), onclick: b.getAttribute('onclick')})),
};
'''
checks, failures, report = 0, [], []


def check(value, message):
    global checks
    checks += 1
    if not value:
        failures.append(message)


def screenshot(driver, name):
    driver.command('POST', '/goog/cdp/execute', {'cmd': 'Emulation.setDeviceMetricsOverride', 'params': {'width': driver.width, 'height': 1000, 'deviceScaleFactor': 2, 'mobile': driver.width < 768}})
    data = driver.command('POST', '/goog/cdp/execute', {'cmd': 'Page.captureScreenshot', 'params': {'format': 'png'}})['data']
    (args.output / (name + '.png')).write_bytes(base64.b64decode(data))
    driver.emulate_viewport(driver.width, 1000)


with tempfile.TemporaryDirectory(prefix='dewawi-ui3-') as directory:
    env = dict(os.environ, DEWAWI_ICON_TEST_SESSIONS=directory)
    port = browser.free_port()
    log = (args.output / 'http-server.log').open('w')
    server = subprocess.Popen(['php', '-d', 'opcache.enable_cli=0', '-S', f'127.0.0.1:{port}', str(root / 'tests/ui/button-page-integration.php')], cwd=root, env=env, stdout=log, stderr=log)
    origin, driver = f'http://127.0.0.1:{port}', None
    try:
        for _ in range(100):
            try:
                with urllib.request.urlopen(origin + '/css/ui.css', timeout=1):
                    break
            except OSError:
                time.sleep(.05)
        driver = browser.WebDriver()
        for locale in ['de_DE', 'en_US']:
            driver.command('POST', '/goog/cdp/execute', {'cmd': 'Network.enable', 'params': {}})
            driver.command('POST', '/goog/cdp/execute', {'cmd': 'Network.setExtraHTTPHeaders', 'params': {'headers': {'X-Icon-Fixture-Locale': locale}}})
            gallery = None if args.capture_only else subprocess.run(['php', str(root / 'tests/ui/ui3-buttons.php'), 'gallery', locale], capture_output=True, text=True, check=True).stdout
            for width in [int(w) for w in args.widths.split(',')]:
                driver.width = width
                driver.emulate_viewport(width, 1000)
                for key, path in list(PAGES.items()) + ([('positions-gallery', None)] if gallery else []):
                    context = f'{locale}/{width}/{key}'
                    if path is None:
                        driver.navigate(origin + '/css/ui.css')
                        driver.execute('document.open(); document.write(arguments[0]); document.close();', [gallery])
                        driver.wait('return document.styleSheets.length > 0 && document.readyState === "complete"')
                    else:
                        driver.navigate(origin + path + ('&' if '?' in path else '?') + urlencode({'fixture_locale': locale}))
                        driver.wait('return document.readyState === "complete"')
                    if width in (390, 1280):
                        screenshot(driver, f'{locale}-{key}-{width}')
                    if args.capture_only:
                        continue
                    m = driver.execute(METRICS)
                    report.append({'context': context, **m})
                    check(m['controls'] > 0 or key == 'ebay-account', context + ': no modern controls')
                    check(not m['unresolved'] and not m['invisibleIcons'], f'{context}: empty/unresolved icons {m["unresolved"]} {m["invisibleIcons"]}')
                    check(not m['unnamed'], f'{context}: technical or missing names {m["unnamed"]}')
                    check(not m['clipped'] and not m['labelOverflow'], f'{context}: clipped controls/labels {m["clipped"]} {m["labelOverflow"]}')
                    check(not m['toolbarOverflow'], f'{context}: toolbar overflows')
                    check(not m['legacy'], f'{context}: undocumented legacy buttons {m["legacy"]}')
                    for size, (low, high) in m['heights'].items():
                        check(high - low <= 1, f'{context}: inconsistent {size} heights {low}-{high}')
                    for pin in m['pins']:
                        check(pin['pressed'] in ('true', 'false') and (pin['fill'] != 'none') == (pin['pressed'] == 'true') and pin['title'] and pin['onclick'].startswith('pin('), f'{context}: pin toggle state {pin}')
                    if width == 1280 and m['controls']:
                        # Keyboard: Tab reaches a control, which shows a visible focus ring; Enter/Space semantics stay native buttons/links.
                        driver.execute('document.activeElement && document.activeElement.blur(); window.scrollTo(0, 0);')
                        for _ in range(60):
                            driver.keys('tab')
                            focus = driver.execute('var e = document.activeElement; if (!e || !e.matches(".dw-btn--control")) return null; var s = getComputedStyle(e); return {tag: e.tagName, outline: parseFloat(s.outlineWidth), style: s.outlineStyle, visible: e.matches(":focus-visible")};')
                            if focus:
                                break
                        check(focus and focus['visible'] and focus['outline'] >= 2 and focus['style'] != 'none' and focus['tag'] in ('BUTTON', 'A'), f'{context}: keyboard focus not visible {focus}')
    finally:
        if driver:
            driver.close()
        server.terminate()
        server.wait()
(args.output / 'ui3-report.json').write_text(json.dumps(report, indent=1))
if args.capture_only:
    print('CAPTURED: screenshots in', args.output)
    raise SystemExit(0)
if failures:
    print('FAIL: ' + '; '.join(dict.fromkeys(failures))[:4000])
    raise SystemExit(1)
print(f'PASS: {checks} UI3 browser assertions over {len(report)} page/width/locale combinations')
