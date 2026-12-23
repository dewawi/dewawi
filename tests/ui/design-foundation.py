"""Measure the internal UI foundation (fonts, hierarchy, contrast, focus, density, overflow) on original MVC pages.

Reuses the read-only synthetic controller fixture of button-page-integration.php and the shared Chromium driver.
Never uses production configuration or data. Typical use:
  python3 -B tests/ui/design-foundation.py --output /tmp/ui2-before --save before.json
  python3 -B tests/ui/design-foundation.py --output /tmp/ui2-after --compare before.json --check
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
import urllib.request

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)

sys.dont_write_bytecode = True
root = Path(__file__).resolve().parents[2]
parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
parser.add_argument('--output', type=Path, default=Path('/tmp/dewawi-design-foundation'))
parser.add_argument('--save', type=Path, help='Write all measurements as JSON')
parser.add_argument('--compare', type=Path, help='Compare against measurements written with --save')
parser.add_argument('--check', action='store_true', help='Fail unless the foundation acceptance checks pass')
parser.add_argument('--widths', default='320,390,768,1280,1440')
parser.add_argument('--screenshots', choices=['none', 'viewport', 'full'], default='viewport')
args = parser.parse_args()
args.output.mkdir(parents=True, exist_ok=True)

spec = importlib.util.spec_from_file_location('foundation_browser', root / 'tests/site/accessibility-http.py')
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)

PAGES = [
    ('dashboard', '/?fixture_dashboard=all'),
    ('contacts', '/contacts/contact'),
    ('items', '/items/item'),
    ('quotes', '/sales/quote'),
    ('processes', '/processes/process'),
    ('tasks', '/tasks/task'),
    ('pricerules', '/items/pricerule'),
    ('process-edit', '/processes/process/edit/id/17'),
    ('process-view', '/processes/process/view/id/17?fixture_process_view=1'),
    ('pricerule-edit', '/items/pricerule/edit/id/17'),
    ('admin', '/admin'),
    ('admin-shop', '/admin/shop'),
    ('admin-shop-edit', '/admin/shop/edit/id/17'),
]
LOCALES = ['de_DE', 'en_US']
SERIF_FONTS = ('times', 'serif', 'tinos', 'nimbus roman', 'georgia', 'cambria', 'liberation serif', 'dejavu serif', 'noto serif')
# Representative elements whose rendered platform font must match the body text.
FONT_PROBES = {
    'body text': '.dw-breadcrumbs a',
    'page title': '.dw-page-header h2',
    'navigation': '.dw-nav-link',
    'table header': '.dw-table thead th',
    'table cell': '.dw-table tbody td',
    'legacy button': '.dw-btn:not(.dw-btn--control)',
    'svg button': '.dw-btn--control .dw-btn__label',
    'input': 'input.dw-input, .dw-toolbar input[type="text"]',
    'select': 'select',
    'label': '.dw-label',
    'badge': '.dw-badge',
    'tab': '.dw-tabs__link',
}

MEASURE = r'''
const visible = e => { const r = e.getBoundingClientRect(); const s = getComputedStyle(e); return r.width > 0 && r.height > 0 && s.visibility !== 'hidden' && s.display !== 'none'; };
const rgba = c => { const m = c.match(/[\d.]+/g); if (!m) return [0,0,0,0]; return [+m[0], +m[1], +m[2], m.length > 3 ? +m[3] : 1]; };
const lum = c => { const v = c.slice(0,3).map(x => { x /= 255; return x <= .03928 ? x / 12.92 : Math.pow((x + .055) / 1.055, 2.4); }); return .2126*v[0] + .7152*v[1] + .0722*v[2]; };
const blend = (top, bottom) => { const a = top[3]; return [0,1,2].map(i => top[i]*a + bottom[i]*(1-a)).concat([1]); };
const ratio = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x,y) + .05) / (Math.min(x,y) + .05); };
// Effective opaque background behind an element; null when an image or gradient makes it undecidable.
const background = e => {
  const layers = [];
  for (let n = e; n; n = n.parentElement) {
    const s = getComputedStyle(n);
    if (s.backgroundImage !== 'none' && n !== e) return null;
    const c = rgba(s.backgroundColor);
    if (c[3] > 0) { layers.push(c); if (c[3] >= 1) break; }
  }
  let result = [255,255,255,1];
  for (let i = layers.length - 1; i >= 0; i--) result = blend(layers[i], result);
  return result;
};
const opacity = e => { let o = 1; for (let n = e; n; n = n.parentElement) o *= +getComputedStyle(n).opacity; return o; };
const label = e => (e.tagName.toLowerCase() + (e.id ? '#' + e.id : '') + (typeof e.className === 'string' && e.className.trim() ? '.' + e.className.trim().split(/\s+/).slice(0,3).join('.') : ''));
const textElements = [...document.querySelectorAll('body *')].filter(e => visible(e) && [...e.childNodes].some(n => n.nodeType === 3 && n.textContent.trim()) && !e.closest('svg, script, style, .tox, .dw-icon-symbols'));
const sizes = {}, families = {};
const failures = [];
let checked = 0, undecided = 0;
for (const e of textElements) {
  const s = getComputedStyle(e);
  sizes[s.fontSize] = (sizes[s.fontSize] || 0) + 1;
  families[s.fontFamily] = (families[s.fontFamily] || 0) + 1;
  const bg = background(e);
  if (!bg) { undecided++; continue; }
  const fg = rgba(s.color); fg[3] *= opacity(e);
  const value = ratio(blend(fg, bg), bg);
  const size = parseFloat(s.fontSize), weight = parseInt(s.fontWeight, 10);
  const large = size >= 24 || (size >= 18.66 && weight >= 700);
  const disabled = !!e.closest(':disabled, [aria-disabled="true"], .is-disabled');
  checked++;
  if (!disabled && value < (large ? 3 : 4.5)) failures.push({element: label(e), text: e.textContent.trim().slice(0, 40), ratio: Math.round(value*100)/100, color: s.color, size: s.fontSize});
}
// Boundaries of text inputs and selects identify the control (non-text contrast).
const boundaries = [...document.querySelectorAll('input:not([type=checkbox]):not([type=radio]):not([type=hidden]):not([type=file]), select, textarea')].filter(visible).map(e => {
  const s = getComputedStyle(e), bg = background(e.parentElement) || [255,255,255,1];
  return {element: label(e), ratio: Math.round(ratio(rgba(s.borderTopColor), bg)*100)/100, width: s.borderTopWidth};
});
const fonts = {};
for (const [name, selector] of Object.entries(PROBES)) {
  const e = [...document.querySelectorAll(selector)].find(visible);
  if (!e) continue;
  const s = getComputedStyle(e);
  fonts[name] = {selector, family: s.fontFamily, size: s.fontSize, weight: s.fontWeight, lineHeight: s.lineHeight, height: Math.round(e.getBoundingClientRect().height)};
}
const headings = [...document.querySelectorAll('h1,h2,h3,h4,h5,h6')].filter(visible).map(e => { const s = getComputedStyle(e); return {tag: e.tagName.toLowerCase(), size: s.fontSize, weight: s.fontWeight, text: e.textContent.trim().slice(0, 40)}; });
const table = document.querySelector('.dw-table');
const rows = table ? [...table.querySelectorAll('tbody tr')].filter(visible).slice(0, 5).map(r => Math.round(r.getBoundingClientRect().height)) : [];
const clipped = [...document.querySelectorAll('.dw-table-wrap, .dw-page-content, .dw-position-card')].filter(e => visible(e) && getComputedStyle(e).overflowX === 'hidden' && e.scrollWidth > e.clientWidth + 1).map(e => ({element: label(e), scroll: e.scrollWidth, client: e.clientWidth}));
// Links styled as buttons must look like the buttons beside them, without a link underline; a sample covers pages without one.
const sample = document.body.appendChild(Object.assign(document.createElement('a'), {className: 'dw-btn', href: '#', textContent: 'x'}));
const linkButtons = [...document.querySelectorAll('a.dw-btn')].filter(visible).map(e => ({element: e === sample ? 'sample' : label(e), line: getComputedStyle(e).textDecorationLine}));
sample.remove();
const title = document.querySelector('.dw-page-header h2');
const firstRow = table && table.querySelector('tbody tr');
return {
  fonts, headings, rows, clipped, sizes, families,
  linkButtons: {count: linkButtons.length, underlined: linkButtons.filter(b => b.line.includes('underline')).slice(0, 5)},
  contrast: {checked, undecided, failures: failures.slice(0, 40), failureCount: failures.length},
  boundaries: {count: boundaries.length, min: boundaries.length ? Math.min(...boundaries.map(b => b.ratio)) : null, sample: boundaries.slice(0, 3)},
  overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
  titleTop: title ? Math.round(title.getBoundingClientRect().top + scrollY) : null,
  firstRowTop: firstRow ? Math.round(firstRow.getBoundingClientRect().top + scrollY) : null,
  documentHeight: document.documentElement.scrollHeight,
};
'''

FOCUS = r'''
const e = document.activeElement;
if (!e || e === document.body) return null;
const s = getComputedStyle(e), r = e.getBoundingClientRect();
const rgba = c => { const m = c.match(/[\d.]+/g); return m ? [+m[0], +m[1], +m[2], m.length > 3 ? +m[3] : 1] : [0,0,0,0]; };
const lum = c => { const v = c.slice(0,3).map(x => { x /= 255; return x <= .03928 ? x / 12.92 : Math.pow((x + .055) / 1.055, 2.4); }); return .2126*v[0] + .7152*v[1] + .0722*v[2]; };
const ratio = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x,y) + .05) / (Math.min(x,y) + .05); };
const blend = (top, bottom) => [0,1,2].map(i => top[i]*top[3] + bottom[i]*(1-top[3])).concat([1]);
let bg = [255,255,255,1];
for (let n = e.parentElement; n; n = n.parentElement) { const c = rgba(getComputedStyle(n).backgroundColor); if (c[3] >= 1) { bg = c; break; } }
const width = parseFloat(s.outlineWidth) || 0, offset = parseFloat(s.outlineOffset) || 0;
const outline = s.outlineStyle !== 'none' && width > 0;
const shadow = s.boxShadow !== 'none' ? s.boxShadow : '';
let indicator = 'none', contrast = 0;
if (outline && s.outlineStyle === 'auto') { indicator = 'native'; contrast = 3; }
else if (outline) { indicator = 'outline'; contrast = ratio(blend(rgba(s.outlineColor), bg), bg); }
else if (shadow) { indicator = 'shadow'; contrast = ratio(blend(rgba(shadow), bg), bg); }
// The outer edge of the indicator must stay inside every clipping ancestor.
const extent = outline ? Math.max(0, width + offset) : 0;
let clipped = false;
for (let n = e.parentElement; n && n !== document.documentElement; n = n.parentElement) {
  const ns = getComputedStyle(n);
  if (ns.overflowX === 'visible' && ns.overflowY === 'visible') continue;
  const c = n.getBoundingClientRect();
  if (r.left - extent < c.left - .5 || r.right + extent > c.right + .5 || r.top - extent < c.top - .5 || r.bottom + extent > c.bottom + .5) { clipped = true; break; }
}
const name = e.tagName.toLowerCase() + (e.type ? '[' + e.type + ']' : '') + (typeof e.className === 'string' && e.className.trim() ? '.' + e.className.trim().split(/\s+/).slice(0,2).join('.') : '');
return {element: name, text: (e.textContent || e.value || e.getAttribute('aria-label') || '').trim().slice(0, 30), indicator, width, offset, contrast: Math.round(contrast*100)/100, clipped, visible: r.width > 0 && r.height > 0};
'''


def platform_fonts(driver, selector):
    cdp = lambda cmd, params=None: driver.command('POST', '/goog/cdp/execute', {'cmd': cmd, 'params': params or {}})
    document = cdp('DOM.getDocument', {'depth': 0})['root']['nodeId']
    for candidate in selector.split(', '):
        nodes = cdp('DOM.querySelectorAll', {'nodeId': document, 'selector': candidate})['nodeIds']
        for node in nodes:
            fonts = cdp('CSS.getPlatformFontsForNode', {'nodeId': node}).get('fonts', [])
            if fonts:
                return sorted({font['familyName'] for font in fonts})
    return None


def screenshot(driver, path, full):
    params = {'format': 'png'}
    if full:
        metrics = driver.command('POST', '/goog/cdp/execute', {'cmd': 'Page.getLayoutMetrics', 'params': {}})
        size = metrics['cssContentSize']
        params.update(captureBeyondViewport=True, clip={'x': 0, 'y': 0, 'width': size['width'], 'height': min(size['height'], 6000), 'scale': 1})
    data = driver.command('POST', '/goog/cdp/execute', {'cmd': 'Page.captureScreenshot', 'params': params})['data']
    path.write_bytes(base64.b64decode(data))


def focus_walk(driver, steps=30):
    driver.execute('document.activeElement && document.activeElement.blur(); window.scrollTo(0, 0); return true')
    driver.command('POST', '/goog/cdp/execute', {'cmd': 'Input.dispatchMouseEvent', 'params': {'type': 'mousePressed', 'x': 1, 'y': 1, 'button': 'left', 'clickCount': 1}})
    driver.command('POST', '/goog/cdp/execute', {'cmd': 'Input.dispatchMouseEvent', 'params': {'type': 'mouseReleased', 'x': 1, 'y': 1, 'button': 'left', 'clickCount': 1}})
    seen = []
    for _ in range(steps):
        driver.keys('tab')
        state = driver.execute(FOCUS)
        if state and state['visible']:
            seen.append(state)
    return seen


failures = []
results = {}
widths = [int(w) for w in args.widths.split(',')]
with tempfile.TemporaryDirectory(prefix='dewawi-design-foundation-') as directory:
    env = dict(os.environ, DEWAWI_ICON_TEST_SESSIONS=directory)
    port = browser.free_port()
    log = (args.output / 'http-server.log').open('w')
    server = subprocess.Popen(['php', '-d', 'opcache.enable_cli=0', '-S', f'127.0.0.1:{port}', str(root / 'tests/ui/button-page-integration.php')], cwd=root, env=env, stdout=log, stderr=log)
    origin = f'http://127.0.0.1:{port}'
    driver = None
    try:
        for _ in range(100):
            try:
                with urllib.request.urlopen(origin + '/css/ui.css', timeout=1) as response:
                    if response.status == 200:
                        break
            except OSError:
                time.sleep(.05)
        else:
            raise RuntimeError('Isolated PHP HTTP server did not start')
        driver = browser.WebDriver()
        for domain in ('DOM.enable', 'CSS.enable', 'Network.enable'):
            driver.command('POST', '/goog/cdp/execute', {'cmd': domain, 'params': {}})
        script = 'const PROBES = ' + json.dumps(FONT_PROBES) + ';' + MEASURE
        for locale in LOCALES:
            driver.command('POST', '/goog/cdp/execute', {'cmd': 'Network.setExtraHTTPHeaders', 'params': {'headers': {'X-Icon-Fixture-Locale': locale}}})
            for width in widths:
                driver.emulate_viewport(width, 900)
                for name, path in PAGES:
                    url = origin + path + ('&' if '?' in path else '?') + urlencode({'fixture_locale': locale})
                    driver.navigate(url)
                    driver.wait('return document.readyState === "complete"', 10)
                    time.sleep(.15)
                    key = f'{locale}/{width}/{name}'
                    data = driver.execute(script)
                    if not data['fonts'] and not data['headings']:
                        failures.append(f'{key}: page did not render')
                    if width in (390, 1440):
                        data['platformFonts'] = {probe: platform_fonts(driver, selector) for probe, selector in FONT_PROBES.items() if probe in data['fonts']}
                    if width in (390, 1280) and locale == 'de_DE':
                        data['focus'] = focus_walk(driver)
                    if args.screenshots != 'none' and (locale == 'de_DE' or width in (390, 1440)):
                        screenshot(driver, args.output / f'{name}-{width}-{locale[:2]}.png', args.screenshots == 'full')
                    results[key] = data
    finally:
        if driver:
            driver.close()
        server.terminate()
        server.wait(timeout=10)

if args.save:
    args.save.write_text(json.dumps(results, indent=1, sort_keys=True, ensure_ascii=False))

# Summary for the report: rendered fonts, contrast, focus, density and overflow per page.
summary = {'contrastFailures': {}, 'focusProblems': {}, 'overflow': {}, 'clipped': {}, 'rows': {}, 'titleTop': {}, 'fonts': {}}
for key, data in results.items():
    if data['contrast']['failureCount']:
        summary['contrastFailures'][key] = data['contrast']['failureCount']
    problems = [f for f in data.get('focus', []) if not f['element'].startswith('iframe.tox-edit-area__iframe') and (f['indicator'] in ('none', 'shadow') or f['contrast'] < 3 or f['clipped'])]
    if problems:
        summary['focusProblems'][key] = len(problems)
    if data['overflow'] > 0:
        summary['overflow'][key] = data['overflow']
    if data['clipped']:
        summary['clipped'][key] = data['clipped']
    if data['rows']:
        summary['rows'][key] = data['rows'][0]
    summary['titleTop'][key] = data['titleTop']
    for probe, fonts in data.get('platformFonts', {}).items():
        summary['fonts'].setdefault(probe, set()).update(fonts or [])
summary['fonts'] = {k: sorted(v) for k, v in summary['fonts'].items()}
(args.output / 'summary.json').write_text(json.dumps(summary, indent=1, sort_keys=True, ensure_ascii=False))
print(json.dumps({'fonts': summary['fonts'], 'contrastFailurePages': len(summary['contrastFailures']), 'contrastFailures': sum(summary['contrastFailures'].values()), 'focusProblemPages': len(summary['focusProblems']), 'focusProblems': sum(summary['focusProblems'].values()), 'overflowPages': summary['overflow'], 'clippedPages': len(summary['clipped'])}, indent=1, ensure_ascii=False))

if args.compare:
    # Changes against a saved run are reported for review; --check judges only the foundation criteria.
    before = json.loads(args.compare.read_text())
    deltas, changes = [], []
    for key, data in results.items():
        old = before.get(key)
        if not old:
            continue
        row_delta = [n - o for n, o in zip(data['rows'], old['rows'])]
        title_delta = (data['titleTop'] or 0) - (old['titleTop'] or 0)
        deltas.append({'page': key, 'rowDelta': max(row_delta, default=0), 'titleDelta': title_delta, 'overflowBefore': old['overflow'], 'overflowAfter': data['overflow'],
                       'contrastBefore': old['contrast']['failureCount'], 'contrastAfter': data['contrast']['failureCount'], 'heightDelta': data['documentHeight'] - old['documentHeight']})
        if data['overflow'] > max(old['overflow'], 0):
            changes.append(f'{key}: horizontal overflow {old["overflow"]} -> {data["overflow"]}')
        if max(row_delta, default=0) > 2:
            changes.append(f'{key}: table rows grew {row_delta} ({old["rows"]} -> {data["rows"]})')
        if len(data['clipped']) > len(old['clipped']):
            changes.append(f'{key}: additional clipped container {data["clipped"]}')
    (args.output / 'compare.json').write_text(json.dumps(deltas, indent=1, ensure_ascii=False))
    worst = sorted(deltas, key=lambda d: (d['rowDelta'], d['heightDelta']), reverse=True)[:8]
    print('Largest growth:', json.dumps(worst, ensure_ascii=False))
    for change in changes:
        print('CHANGE:', change)
    print('Row deltas (min/max):', min(d['rowDelta'] for d in deltas), max(d['rowDelta'] for d in deltas),
          'title deltas (min/max):', min(d['titleDelta'] for d in deltas), max(d['titleDelta'] for d in deltas))

if args.check:
    for key, data in results.items():
        for probe, fonts in data.get('platformFonts', {}).items():
            if fonts and any(any(s in f.lower() for s in SERIF_FONTS) and 'sans' not in f.lower() for f in fonts):
                failures.append(f'{key}: {probe} renders in a serif font {fonts}')
        body = data['fonts'].get('body text', {}).get('family')
        for probe in ('legacy button', 'svg button', 'input', 'select', 'table cell', 'navigation'):
            family = data['fonts'].get(probe, {}).get('family')
            if body and family and family != body:
                failures.append(f'{key}: {probe} font-family {family!r} differs from body {body!r}')
        for failure in data['contrast']['failures']:
            failures.append(f'{key}: text contrast {failure}')
        for button in data['linkButtons']['underlined']:
            failures.append(f'{key}: link button is underlined {button}')
        if data['boundaries']['min'] is not None and data['boundaries']['min'] < 3:
            failures.append(f'{key}: form control boundary contrast {data["boundaries"]["min"]} {data["boundaries"]["sample"]}')
        for state in data.get('focus', []):
            # Editor iframes draw focus inside their own document (TinyMCE); reported, not judged here.
            if state['element'].startswith('iframe.tox-edit-area__iframe'):
                continue
            if state['indicator'] in ('none', 'shadow') or state['contrast'] < 3 or state['clipped'] or (state['indicator'] == 'outline' and state['width'] < 2):
                failures.append(f'{key}: focus indicator {state}')
    for failure in failures[:80]:
        print('FAIL:', failure)
    if failures:
        print(f'FAIL: {len(failures)} foundation checks')
        raise SystemExit(1)
    print(f'PASS: foundation checks on {len(results)} page/width/locale combinations')
elif failures:
    for failure in failures[:40]:
        print('NOTE:', failure)
