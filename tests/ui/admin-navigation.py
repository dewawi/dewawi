"""UI4 browser checks: administration overview and sidebar on original admin pages through the read-only synthetic fixture.

The fixture adapter permits only SELECT statements, so every rendered page also proves that showing the
administration triggers no database writes. Run: python3 -B tests/ui/admin-navigation.py [--output DIR] [--capture-only]
"""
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
import urllib.error
import urllib.request

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

sys.dont_write_bytecode = True
root = Path(__file__).resolve().parents[2]
parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--output', type=Path, default=Path('/tmp/dewawi-ui4'))
parser.add_argument('--capture-only', action='store_true', help='Only take screenshots (e.g. of an older tree), no assertions')
parser.add_argument('--widths', default='320,390,768,1280,1440')
args = parser.parse_args()
args.output.mkdir(parents=True, exist_ok=True)
spec = importlib.util.spec_from_file_location('ui4_driver', root / 'tests/site/accessibility-http.py')
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)

# key: (path, expected current sidebar entry per locale or None for the overview)
PAGES = {
    'overview': ('/admin?fixture_operator=1', None),
    'overview-admin': ('/admin', None),
    'overview-child': ('/admin?fixture_child=1&fixture_operator=1', None),
    'country': ('/admin/country', {'de_DE': 'Länder', 'en_US': 'Countries'}),
    'contact-category': ('/admin/category/index/type/contact', {'de_DE': 'Kontaktkategorien', 'en_US': 'Contact categories'}),
    'shop': ('/admin/shop', {'de_DE': 'Websites', 'en_US': 'Websites'}),
}
METRICS = r'''
var vw = document.documentElement.clientWidth;
var rgb = c => (c.match(/[\d.]+/g) || []).slice(0, 4).map(Number);
var lum = c => { var v = rgb(c).slice(0, 3).map(x => { x /= 255; return x <= 0.03928 ? x / 12.92 : Math.pow((x + 0.055) / 1.055, 2.4); }); return 0.2126 * v[0] + 0.7152 * v[1] + 0.0722 * v[2]; };
var background = e => { for (; e; e = e.parentElement) { var c = getComputedStyle(e).backgroundColor, a = rgb(c); if (a.length < 4 || a[3] > 0) return c; } return 'rgb(255, 255, 255)'; };
var contrast = e => { var a = lum(getComputedStyle(e).color), b = lum(background(e)); return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05); };
var groups = [...document.querySelectorAll('.dw-admin-group')].map(g => { var u = g.querySelector('svg use'), id = u && u.getAttribute('href').slice(1);
  return {title: g.querySelector('h3').textContent.trim(), labelled: document.getElementById(g.getAttribute('aria-labelledby')) === g.querySelector('h3'), top: Math.round(g.getBoundingClientRect().top),
    links: g.querySelectorAll('a').length, icon: !!id && !!document.getElementById(id) && u.getBBox().width > 0}; });
var link = a => { var r = a.getBoundingClientRect(), s = getComputedStyle(a); return {text: a.textContent.trim(), href: a.getAttribute('href'), h: Math.round(r.height),
  clipped: a.scrollWidth > a.clientWidth + 1 || r.right > vw + 1 || r.left < -1, current: a.getAttribute('aria-current'), weight: parseInt(s.fontWeight, 10), bar: s.boxShadow !== 'none', contrast: contrast(a)}; };
var nav = document.querySelector('.dw-admin-nav');
return {
  overflow: document.documentElement.scrollWidth > vw + 1,
  overview: [...document.querySelectorAll('.dw-admin-overview a')].map(link),
  sidebar: nav ? [...nav.querySelectorAll('a')].map(link) : null,
  navLabel: nav && nav.getAttribute('aria-label'),
  contentFirst: nav ? document.querySelector('.dw-page-main').getBoundingClientRect().top < nav.getBoundingClientRect().top : null,
  sideBySide: nav ? Math.abs(document.querySelector('.dw-page-main').getBoundingClientRect().top - nav.closest('.dw-page-sidebar').getBoundingClientRect().top) < 2 : null,
  groups: groups,
  headings: [...document.querySelectorAll('.dw-admin-group__title, .dw-admin-nav__title')].map(h => h.tagName),
  muted: [...document.querySelectorAll('.dw-admin-group__note, .dw-admin-nav__note, .dw-admin-group__hint')].map(contrast),
  notes: [...document.querySelectorAll('.dw-admin-group__note, .dw-admin-nav__note')].map(n => n.textContent.trim()),
  title: (document.querySelector('.dw-page-header__title h2') || {}).textContent,
};
'''
checks, failures, report = 0, [], []


def check(value, message):
    global checks
    checks += 1
    if not value:
        failures.append(message)


def screenshot(driver, name):
    # Full page, so the complete overview is visible in one picture.
    height = min(driver.execute('return document.documentElement.scrollHeight'), 6000)
    driver.command('POST', '/goog/cdp/execute', {'cmd': 'Emulation.setDeviceMetricsOverride', 'params': {'width': driver.width, 'height': height, 'deviceScaleFactor': 2, 'mobile': driver.width < 768}})
    data = driver.command('POST', '/goog/cdp/execute', {'cmd': 'Page.captureScreenshot', 'params': {'format': 'png'}})['data']
    (args.output / (name + '.png')).write_bytes(base64.b64decode(data))
    driver.emulate_viewport(driver.width, 1000)


def fetch(origin, path):
    try:
        with urllib.request.urlopen(origin + path, timeout=30) as response:
            return response.status, response.read().decode()
    except urllib.error.HTTPError as error:
        return error.code, error.read().decode()


with tempfile.TemporaryDirectory(prefix='dewawi-ui4-') as directory:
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
        if not args.capture_only:
            # Server-side gates, independent of any link: no administrator, no admin page.
            for path in ['/admin?fixture_role=denied', '/admin/country?fixture_role=denied', '/admin/user?fixture_role=denied']:
                status, body = fetch(origin, path)
                check('dw-admin-overview' not in body and 'dw-admin-nav' not in body and 'Forbidden' in body, f'{path}: administration reachable without administrator rights ({status})')
        driver = browser.WebDriver()
        for locale in ['de_DE', 'en_US']:
            driver.command('POST', '/goog/cdp/execute', {'cmd': 'Network.enable', 'params': {}})
            driver.command('POST', '/goog/cdp/execute', {'cmd': 'Network.setExtraHTTPHeaders', 'params': {'headers': {'X-Icon-Fixture-Locale': locale}}})
            links = {}
            for width in [int(w) for w in args.widths.split(',')]:
                driver.width = width
                driver.emulate_viewport(width, 1000)
                for key, (path, current) in PAGES.items():
                    context = f'{locale}/{width}/{key}'
                    driver.navigate(origin + path + ('&' if '?' in path else '?') + urlencode({'fixture_locale': locale}))
                    driver.wait('return document.readyState === "complete"')
                    if width in (390, 1280) or (key == 'overview' and width in (768, 1440)):
                        screenshot(driver, f'{locale}-{key}-{width}')
                    if args.capture_only:
                        continue
                    m = driver.execute(METRICS)
                    report.append({'context': context, **m})
                    check(not m['overflow'], f'{context}: horizontal page scrollbar')
                    shown = m['overview'] if current is None else m['sidebar'][1:]
                    check(shown and all(a['text'] and not a['text'].isupper() and not a['clipped'] for a in shown), f'{context}: missing, technical or clipped link names')
                    check(len({a['href'] for a in shown}) == len(shown) and len({a['text'] for a in shown}) == len(shown), f'{context}: duplicate links or link names')
                    check(all(a['contrast'] >= 4.5 for a in shown) and all(c >= 4.5 for c in m['muted']), f'{context}: insufficient text contrast')
                    check(set(m['headings']) == {'H3'}, f'{context}: group headings not semantic h3 {m["headings"]}')
                    if width < 768:
                        check(all(a['h'] >= 44 for a in shown), f'{context}: touch targets below 44px')
                    links.setdefault(key, {a['href'] for a in shown})
                    check(links[key] == {a['href'] for a in shown}, f'{context}: functions differ between widths')
                    # Installation-wide functions, marked as such, are the operator's only (migration 1.2.0/038).
                    check(any('alle Mandanten' in n or 'all clients' in n for n in m['notes']) == ('fixture_operator=1' in path), f'{context}: installation-wide functions not marked or shown without the operator')
                    if current is None:
                        # Overview: groups in a responsive grid, no duplicated sidebar, no empty group.
                        check(m['sidebar'] is None and m['title'] in ('Administration', 'Admin'), f'{context}: sidebar duplicated on the overview or wrong title')
                        check(m['groups'] and all(g['links'] and g['icon'] and g['labelled'] for g in m['groups']), f'{context}: empty group, missing icon or unlabelled section')
                        row = sum(1 for g in m['groups'] if g['top'] == m['groups'][0]['top'])
                        check(row >= 3 if width >= 1280 else row == 1 if width <= 390 else row >= 1, f'{context}: {row} groups side by side')
                        updates = any('/admin/updates' in a['href'] for a in shown)
                        check(updates == (key != 'overview-admin'), f'{context}: updates link does not follow the system operator gate')
                        tags = sum('/admin/internaltag/' in a['href'] for a in shown)
                        check(tags == (0 if key == 'overview-child' else 2), f'{context}: tag management does not follow the owning client ({tags})')
                    else:
                        # Sidebar: labelled navigation, exactly one current entry with more than a color change.
                        active = [a for a in m['sidebar'] if a['current'] == 'page']
                        check(m['overview'] == [] and m['navLabel'], f'{context}: sidebar missing or unlabelled')
                        check(len(active) == 1 and active[0]['text'] == current[locale] and active[0]['weight'] >= 600 and active[0]['bar'], f'{context}: current entry {active}')
                        check(all(a['weight'] < 600 for a in m['sidebar'] if a['current'] != 'page'), f'{context}: several entries look current')
                        # Below the sidebar breakpoint the list comes first and the menu follows; above it both share the row.
                        check(m['contentFirst'] if width < 1200 else m['sideBySide'], f'{context}: content and menu order')
                    if width == 1280:
                        # Keyboard: Tab reaches an administration link with a visible focus ring.
                        driver.execute('document.activeElement && document.activeElement.blur(); window.scrollTo(0, 0);')
                        focus = None
                        for _ in range(80):
                            driver.keys('tab')
                            focus = driver.execute('var e = document.activeElement; if (!e || !e.closest(".dw-admin-overview, .dw-admin-nav")) return null; var s = getComputedStyle(e); return {outline: parseFloat(s.outlineWidth), style: s.outlineStyle, visible: e.matches(":focus-visible")};')
                            if focus:
                                break
                        check(focus and focus['visible'] and focus['outline'] >= 2 and focus['style'] != 'none', f'{context}: keyboard focus not visible {focus}')
            if not args.capture_only:
                # Dashboard and sidebar render the same definition: same functions for the same administrator.
                check(links['overview-admin'] == links['country'] == links['shop'], f'{locale}: overview and sidebar differ {links["overview-admin"] ^ links["country"]}')
    finally:
        if driver:
            driver.close()
        server.terminate()
        server.wait()
(args.output / 'ui4-report.json').write_text(json.dumps(report, indent=1))
if args.capture_only:
    print('CAPTURED: screenshots in', args.output)
    raise SystemExit(0)
if failures:
    print('FAIL: ' + '; '.join(dict.fromkeys(failures))[:4000])
    raise SystemExit(1)
print(f'PASS: {checks} UI4 administration browser assertions over {len(report)} page/width/locale combinations')
