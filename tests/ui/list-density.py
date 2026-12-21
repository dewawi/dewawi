"""UI5 browser checks: density, column layout, overflow, actions, notes and pagination of the shared DEEC_List tables.

Real list pages are rendered through the read-only synthetic fixture with realistic long data (fixture_data=dense).
Run: python3 -B tests/ui/list-density.py [--output DIR] [--measure-only] [--widths 320,390,768,1280,1440]
--measure-only records metrics and screenshots without assertions (e.g. for the unchanged tree).
"""
from pathlib import Path
from urllib.parse import urlencode
import argparse
import base64
import importlib.util
import json
import os
import re
import signal
import statistics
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
parser.add_argument('--output', type=Path, default=Path('/tmp/dewawi-ui5'))
parser.add_argument('--measure-only', action='store_true')
parser.add_argument('--widths', default='320,390,768,1280,1440')
parser.add_argument('--no-screenshots', action='store_true')
parser.add_argument('--pages', default='', help='Comma-separated page keys (default: all)')
args = parser.parse_args()
args.output.mkdir(parents=True, exist_ok=True)
spec = importlib.util.spec_from_file_location('ui5_driver', root / 'tests/site/accessibility-http.py')
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)

# key: (path, simple list); simple lists hold one short value per cell and should stay one or two lines.
PAGES = {
    'contacts': ('/contacts/contact', False),
    'items': ('/items/item', True),
    'quotes': ('/sales/quote', False),
    'salesorders': ('/sales/salesorder', False),
    'invoices': ('/sales/invoice', False),
    'quoterequests': ('/purchases/quoterequest', False),
    'purchaseorders': ('/purchases/purchaseorder', False),
    'processes': ('/processes/process', False),
    'tasks': ('/tasks/task', True),
    'pricerules': ('/items/pricerule', True),
    'stock': ('/items/stock', False),
    'ledger': ('/items/ledger', False),
    'admin-shop': ('/admin/shop', False),
    'admin-country': ('/admin/country', True),
    'contact-select': ('/contacts/contact/select', False),
    'item-select': ('/items/item/select', True),
}
VIEWPORT = {320: 640, 390: 844, 768: 1024, 1280: 1000, 1440: 1000}

METRICS = r'''
var wrap = document.querySelector('.dw-table-wrap'), table = wrap && wrap.querySelector('table');
if (!table) return null;
var letter = /[\p{L}\p{N}]/u;
function visible(e) { var s = getComputedStyle(e); return s.display !== 'none' && s.visibility !== 'hidden' && e.getClientRects().length > 0; }
// Line breaks between two letters of one word (also hyphenation); words up to 20 characters only, long tokens may break.
function midWordBreaks(cell) {
  var count = 0, walker = document.createTreeWalker(cell, NodeFilter.SHOW_TEXT), node, range = document.createRange();
  while ((node = walker.nextNode())) {
    if (!node.parentElement || !visible(node.parentElement)) continue;
    var text = node.textContent, previous = null;
    for (var i = 0; i < text.length; i++) {
      if (!letter.test(text[i])) { previous = null; continue; }
      range.setStart(node, i); range.setEnd(node, i + 1);
      var rect = range.getClientRects()[0];
      if (!rect) continue;
      if (previous !== null && rect.top > previous + 2) {
        var start = i, end = i;
        while (start > 0 && /\S/.test(text[start - 1])) start--;
        while (end < text.length && /\S/.test(text[end])) end++;
        if (end - start <= 20) count++;
      }
      previous = rect.top;
    }
  }
  return count;
}
var rows = [...table.querySelectorAll('tbody tr.dw-row')].filter(r => !r.classList.contains('dw-row--empty'));
var heights = rows.map(r => r.getBoundingClientRect().height);
var head = table.querySelector('thead tr');
var wrapRect = wrap.getBoundingClientRect(), ws = getComputedStyle(wrap);
var scrollable = ['auto', 'scroll'].includes(ws.overflowX);
var tableWider = table.scrollWidth > wrap.clientWidth + 1;
var buttons = [...table.querySelectorAll('.dw-row-actions .dw-btn, .dw-col-pin .dw-btn, .dw-col-check input')].filter(visible);
var unreachable = buttons.filter(b => { var r = b.getBoundingClientRect(); return !scrollable && (r.right > wrapRect.right + 1 || r.left < wrapRect.left - 1); }).length;
var actionRows = [...table.querySelectorAll('tbody .dw-row-actions')].filter(a => a.children.length);
// Buttons of one line share their vertical centre (legacy buttons are slightly taller than control buttons).
var actionLines = actionRows.map(a => new Set([...a.children].filter(visible).map(b => { var r = b.getBoundingClientRect(); return Math.round((r.top + r.bottom) / 8); })).size);
var columns = [...head.children].map(th => ({cls: th.className, label: th.textContent.trim(), width: Math.round(th.getBoundingClientRect().width), breaks: midWordBreaks(th)}));
// Long names and tokens may break inside a word on wide screens; any other value keeps its words whole.
var tokenColumns = '.dw-col-title, .dw-col--contact, .dw-col--address, .dw-col-email, .dw-col-url';
var cellBreaks = 0, wordBreaks = 0;
rows.slice(0, 10).forEach(r => [...r.children].forEach(td => { var n = midWordBreaks(td); cellBreaks += n; if (!td.matches(tokenColumns)) wordBreaks += n; }));
var notes = [...table.querySelectorAll('.dw-editable-note')].filter(visible).map(n => ({h: Math.round(n.getBoundingClientRect().height), empty: n.dataset.empty === 'true', clipped: n.scrollHeight > n.clientHeight + 1}));
var clippedCells = [...table.querySelectorAll('td, th')].filter(c => visible(c) && c.scrollWidth > c.clientWidth + 1 && getComputedStyle(c).overflowX === 'hidden').length;
var tableTop = table.getBoundingClientRect().top + scrollY;
var headHeight = head.getBoundingClientRect().height;
var pagination = document.querySelector('#pagination, .dw-pagination');
var footer = document.querySelector('.dw-list-footer');
var bottomToolbar = document.querySelector('.dw-list-footer__actions');
return {
  rows: rows.length,
  rowHeights: heights.map(Math.round),
  headHeight: Math.round(headHeight),
  tableTop: Math.round(tableTop),
  tableWidth: Math.round(table.getBoundingClientRect().width), wrapWidth: Math.round(wrap.clientWidth), tableScrollWidth: table.scrollWidth,
  wrapScrollable: scrollable, tableWider: tableWider,
  pageOverflow: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1,
  unreachable: unreachable, buttons: buttons.length,
  actionLinesMax: actionLines.length ? Math.max(...actionLines) : 0,
  actionWidth: (() => { var th = head.querySelector('.dw-col-actions'); return th ? Math.round(th.getBoundingClientRect().width) : 0; })(),
  columns: columns, headBreaks: columns.reduce((a, c) => a + c.breaks, 0), cellBreaks: cellBreaks, wordBreaks: wordBreaks,
  notes: notes, clippedCells: clippedCells,
  pagination: pagination ? {text: pagination.querySelector('.dw-pagination__summary') ? pagination.querySelector('.dw-pagination__summary').textContent.replace(/\s+/g, ' ').trim() : '', height: Math.round(pagination.getBoundingClientRect().height)} : null,
  footer: footer ? {text: footer.textContent.replace(/\s+/g, ' ').trim().slice(0, 200), height: Math.round(footer.getBoundingClientRect().height)} : null,
  bottomActions: bottomToolbar ? bottomToolbar.querySelectorAll('.dw-btn, button, a').length : 0,
};
'''

checks, failures, report = 0, [], []


def check(value, message):
    global checks
    checks += 1
    if not value:
        failures.append(message)


def screenshot(driver, name, width, height):
    driver.command('POST', '/goog/cdp/execute', {'cmd': 'Emulation.setDeviceMetricsOverride', 'params': {'width': width, 'height': height, 'deviceScaleFactor': 2, 'mobile': width < 768}})
    data = driver.command('POST', '/goog/cdp/execute', {'cmd': 'Page.captureScreenshot', 'params': {'format': 'png'}})['data']
    (args.output / (name + '.png')).write_bytes(base64.b64decode(data))
    driver.emulate_viewport(width, height)


def rows_in_view(driver, height):
    # Same screen height for every tree: rows completely visible when the table header is at the top.
    return driver.execute('var t=document.querySelector(".dw-table-wrap table");if(!t)return 0;var top=t.getBoundingClientRect().top+scrollY;scrollTo(0,top);'
                          'var n=[...t.querySelectorAll("tbody tr.dw-row")].filter(r=>r.getBoundingClientRect().bottom<=innerHeight).length;scrollTo(0,0);return n;')


SUMMARY = 'return document.querySelector(".dw-pagination__summary").textContent.trim()'


def load(driver, origin, path, locale, **query):
    driver.navigate(origin + path + '?' + urlencode({'fixture_locale': locale, 'fixture_data': 'dense', **query}))
    driver.wait('return document.readyState === "complete"')


def interactions(driver, origin):
    """States and interactions that the layout must not break: pagination texts, AJAX refresh, keyboard notes, scroll reach."""
    driver.width = 1280
    driver.emulate_viewport(1280, 1000)
    for locale, expected in {'de_DE': ['Keine Datensätze', '1 von 1', '1–25 von 12.345'], 'en_US': ['No records', '1 of 1', '1–25 of 12,345']}.items():
        driver.command('POST', '/goog/cdp/execute', {'cmd': 'Network.setExtraHTTPHeaders', 'params': {'headers': {'X-Icon-Fixture-Locale': locale}}})
        for query, text in zip([{'fixture_rows': 0}, {'fixture_rows': 1}, {'fixture_records': 12345}], expected):
            load(driver, origin, '/contacts/contact', locale, **query)
            check(driver.execute(SUMMARY) == text, f'{locale}: pagination summary for {query} is {driver.execute(SUMMARY)!r}, expected {text!r}')
            check(not driver.execute('return document.documentElement.scrollWidth > document.documentElement.clientWidth + 1'), f'{locale}: page overflow for {query}')
    load(driver, origin, '/contacts/contact', 'de_DE', fixture_rows=0)
    check(driver.execute('return document.querySelector(".dw-table-wrap tbody").textContent.trim()') == 'Keine Einträge gefunden', 'empty list keeps its message row')

    # AJAX page change (the toolbar/pagination search POST) replaces the list and keeps the compact layout.
    driver.command('POST', '/goog/cdp/execute', {'cmd': 'Network.setExtraHTTPHeaders', 'params': {'headers': {'X-Icon-Fixture-Locale': 'de_DE'}}})
    load(driver, origin, '/contacts/contact', 'de_DE')
    driver.execute('document.cookie = "fixture_data=dense; path=/"; document.cookie = "fixture_records=148; path=/";')
    load(driver, origin, '/contacts/contact', 'de_DE', fixture_records=148)
    check(driver.execute(SUMMARY) == '1–25 von 148', 'first page summary')
    driver.execute('$("#pagination-page").val("6").trigger("change");')
    try:
        driver.wait('return document.querySelector(".dw-pagination__summary").textContent.trim() === "126–148 von 148"', 5)
    except Exception:
        failures.append(f'AJAX page change: summary is {driver.execute(SUMMARY)!r}')
    check(driver.execute('return document.querySelector("#pagination-page").value') == '6', 'AJAX page change keeps the selected page')
    check(driver.execute('return document.querySelectorAll(".dw-table-wrap[data-list-id] tbody td.dw-col--address").length') == 25, 'AJAX refresh renders the typed list cells')
    driver.execute('document.cookie = "fixture_data=; max-age=0; path=/"; document.cookie = "fixture_records=; max-age=0; path=/";')

    # Notes: reachable by Tab, opened by Enter with the full text; the read-only fixture cannot lock, so lock/unlock are stubbed.
    for width in (1280, 390):
        driver.width = width
        driver.emulate_viewport(width, VIEWPORT[width])
        load(driver, origin, '/sales/quote', 'de_DE')
        clamped = driver.execute('window.lock = () => ({ok: true}); window.unlock = () => ({ok: true});'
                                 'var note = [...document.querySelectorAll(".dw-editable-note")].find(n => n.scrollHeight > n.clientHeight + 1);'
                                 'if (!note) return false; note.setAttribute("data-ui5-note", "");'
                                 'var links = [...note.closest("tr").querySelectorAll("a, button, [tabindex]")]; links[links.indexOf(note) - 1].focus(); return true;')
        if not clamped:
            failures.append(f'{width}: no long note is shortened in the row')
            continue
        driver.keys('tab')
        check(driver.execute('return document.activeElement.hasAttribute("data-ui5-note")'), f'{width}: Tab reaches the clamped note')
        check(driver.execute('return getComputedStyle(document.activeElement).outlineStyle !== "none"'), f'{width}: focused note shows a focus outline')
        driver.keys('enter')
        editor = driver.execute('var n = document.querySelector("[data-ui5-note]"), e = n.nextElementSibling;'
                                'return e && e.matches("textarea.editableValue") ? [e.value === n.textContent, document.activeElement === e, e.getBoundingClientRect().height] : null')
        check(editor is not None and editor[0] and editor[1], f'{width}: Enter opens the note editor with the full text and focus ({editor})')

        # Actions beyond the visible width of a scrolling table come into view on keyboard focus.
        reach = driver.execute('var wrap = document.querySelector(".dw-table-wrap"), b = [...document.querySelectorAll("tbody .dw-row-actions .dw-btn")].pop();'
                               'b.focus(); var r = b.getBoundingClientRect(), w = wrap.getBoundingClientRect(); return r.left >= w.left - 1 && r.right <= w.right + 1;')
        check(reach, f'{width}: focused row action is scrolled into the table view')

    # Wide process notes: 30rem where the screen has room, eight lines in the row, an editor of at least 20 lines that
    # keeps its full text and can still be enlarged; other lists keep the narrow three-line notes.
    for width, minimum, maximum in ((1920, 380, 480), (1440, 300, 400), (1280, 200, 260), (390, 170, 260)):
        driver.width = width
        driver.emulate_viewport(width, VIEWPORT.get(width, 1000))
        load(driver, origin, '/processes/process', 'de_DE')
        notes = driver.execute('window.lock = () => ({ok: true}); window.unlock = () => ({ok: true});'
                               'var n = [...document.querySelectorAll("td.dw-col-notes-wide .dw-editable-note")].find(x => x.getAttribute("data-value").split("\\n").length > 20);'
                               'if (!n) return null; n.setAttribute("data-ui5-note", ""); var s = getComputedStyle(n), lines = Math.round(n.clientHeight / parseFloat(s.lineHeight));'
                               'return [n.getBoundingClientRect().width, lines, n.scrollHeight > n.clientHeight + 1, s.whiteSpace];')
        if not notes:
            failures.append(f'{width}: no long process note in the wide notes column')
            continue
        check(minimum <= notes[0] <= maximum, f'{width}: process notes are {notes[0]:.0f}px wide, expected {minimum}–{maximum}px')
        check(notes[1] == 8 and notes[2] and notes[3] == 'pre-wrap', f'{width}: long process note shows {notes[1]} lines (clamped {notes[2]}, {notes[3]}), expected eight with line breaks')
        driver.execute('document.querySelector("[data-ui5-note]").focus();')
        driver.keys('enter')
        editor = driver.execute('var n = document.querySelector("[data-ui5-note]"), e = n.nextElementSibling, s = getComputedStyle(e);'
                                'if (!e || !e.matches("textarea.editableValue")) return null; var h = e.offsetHeight, lines = Math.floor((e.clientHeight - 12) / parseFloat(s.lineHeight));'
                                'var full = e.value === n.getAttribute("data-value"), focused = document.activeElement === e; e.style.height = (h + 200) + "px";'
                                'return [full, focused, lines, s.resize, e.offsetHeight - h];')
        check(editor is not None and editor[0] and editor[1], f'{width}: Enter opens the process note editor with the full text and focus ({editor})')
        check(editor is not None and editor[2] >= 20 and editor[3] == 'vertical' and editor[4] == 200, f'{width}: process note editor shows {editor and editor[2]} lines, resize {editor and editor[3]}')
    load(driver, origin, '/sales/quote', 'de_DE')
    quote = driver.execute('var n = document.querySelector("td .dw-editable-note"); return [document.querySelectorAll(".dw-col-notes-wide").length, getComputedStyle(n).webkitLineClamp];')
    check(quote == [0, '3'], f'quote notes keep the narrow three-line column ({quote})')


with tempfile.TemporaryDirectory(prefix='dewawi-ui5-') as directory:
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
        driver.command('POST', '/goog/cdp/execute', {'cmd': 'Network.enable', 'params': {}})
        for locale in ['de_DE', 'en_US']:
            driver.command('POST', '/goog/cdp/execute', {'cmd': 'Network.setExtraHTTPHeaders', 'params': {'headers': {'X-Icon-Fixture-Locale': locale}}})
            for width in [int(w) for w in args.widths.split(',')]:
                height = VIEWPORT.get(width, 1000)
                driver.width = width
                driver.emulate_viewport(width, height)
                for key, (path, simple) in PAGES.items():
                    if args.pages and key not in args.pages.split(','):
                        continue
                    context = f'{locale}/{width}/{key}'
                    driver.navigate(origin + path + '?' + urlencode({'fixture_locale': locale, 'fixture_data': 'dense'}))
                    driver.wait('return document.readyState === "complete"')
                    m = driver.execute(METRICS)
                    if m is None:
                        failures.append(f'{context}: no list table rendered')
                        continue
                    m['rowsInView'] = rows_in_view(driver, height)
                    m['viewport'] = [width, height]
                    m['medianRow'] = statistics.median(m['rowHeights']) if m['rowHeights'] else 0
                    report.append({'page': key, 'locale': locale, 'width': width, **m})
                    if not args.no_screenshots and (width in (390, 768, 1280) and locale == 'de_DE' or width == 1280):
                        screenshot(driver, f'{locale}-{key}-{width}', width, height)
        if not args.measure_only:
            interactions(driver, origin)
    finally:
        if driver:
            driver.close()
        server.terminate()
        server.wait(timeout=10)
        log.close()

(args.output / 'ui5-report.json').write_text(json.dumps(report, indent=1, ensure_ascii=False))
summary = {}
for entry in report:
    if entry['locale'] != 'de_DE':
        continue
    summary.setdefault(entry['page'], {})[entry['width']] = {'median': entry['medianRow'], 'max': max(entry['rowHeights'] or [0]), 'inView': entry['rowsInView'], 'head': entry['headHeight'],
                                                         'actions': entry['actionWidth'], 'actionLines': entry['actionLinesMax'], 'headBreaks': entry['headBreaks'], 'cellBreaks': entry['cellBreaks'],
                                                         'overflow': entry['pageOverflow'], 'unreachable': entry['unreachable'], 'wider': entry['tableWider'], 'scroll': entry['wrapScrollable']}
(args.output / 'ui5-summary.json').write_text(json.dumps(summary, indent=1))
SUMMARY_TEXT = {'de_DE': r'^1–25 von 25$', 'en_US': r'^1–25 of 25$'}
for e in ([] if args.measure_only else report):
    context, wide = f"{e['locale']}/{e['width']}/{e['page']}", e['width'] >= 1280
    check(not e['pageOverflow'], f'{context}: the page scrolls horizontally')
    check(not e['tableWider'] or e['wrapScrollable'], f'{context}: a wider table is clipped instead of scrolling in its card')
    check(e['unreachable'] == 0 and e['clippedCells'] == 0, f"{context}: {e['unreachable']} unreachable controls, {e['clippedCells']} clipped cells")
    check(e['headBreaks'] == 0, f"{context}: {e['headBreaks']} mid-word breaks in column headers")
    check(e['wordBreaks'] == 0, f"{context}: {e['wordBreaks']} mid-word breaks outside title, contact, address, e-mail and URL columns")
    check(e['actionLinesMax'] <= 1, f"{context}: row actions wrap to {e['actionLinesMax']} lines")
    check(re.match(SUMMARY_TEXT[e['locale']], (e['pagination'] or {}).get('text', '')), f"{context}: pagination summary {e['pagination']}")
    if wide:
        check(not e['tableWider'], f"{context}: the list needs horizontal scrolling on a desktop screen ({e['tableScrollWidth']} > {e['wrapWidth']})")
        check(not PAGES[e['page']][1] or e['medianRow'] <= 56, f"{context}: simple list rows are {e['medianRow']}px high")
    else:
        check(e['cellBreaks'] == 0, f"{context}: {e['cellBreaks']} mid-word breaks although the table scrolls")
if args.measure_only:
    print(f'MEASURED: {len(report)} page/width/locale combinations')
    sys.exit(0)
if failures:
    print('\n'.join(failures[:80]))
    print(f'FAIL: {len(failures)} of {checks} UI5 list assertions')
    sys.exit(1)
print(f'PASS: {checks} UI5 list density, layout, overflow, action, note and pagination assertions over {len(report)} page/width/locale combinations')
