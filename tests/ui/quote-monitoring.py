"""UI6 browser checks: quote monitoring cell hierarchy, compactness, reachable actions and safe customer text.

The real quote list renders through the read-only page fixture with long synthetic data (fixture_data=dense) and one
monitoring scenario per row (fixture_monitoring=1, tests/ui/fixtures/quote-monitoring.php).
Run: python3 -B tests/ui/quote-monitoring.py [--output DIR] [--measure-only] [--widths 320,390,768,1280,1440]
--measure-only records metrics and screenshots without assertions (e.g. for the unchanged tree).
"""
from pathlib import Path
from urllib.parse import urlencode
import argparse
import base64
import importlib.util
import json
import os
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
parser.add_argument('--output', type=Path, default=Path('/tmp/dewawi-ui6'))
parser.add_argument('--measure-only', action='store_true')
parser.add_argument('--widths', default='320,390,768,1280,1440')
parser.add_argument('--no-screenshots', action='store_true')
parser.add_argument('--baseline', type=Path, help='ui6-summary.json of the unchanged tree: the cells must be more compact')
args = parser.parse_args()
args.output.mkdir(parents=True, exist_ok=True)
spec = importlib.util.spec_from_file_location('ui6_driver', root / 'tests/site/accessibility-http.py')
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)

VIEWPORT = {320: 640, 390: 844, 768: 1024, 1280: 1000, 1440: 1000}
QUERY = {'fixture_data': 'dense', 'fixture_monitoring': '1'}
# Scenario order of tests/ui/fixtures/quote-monitoring.php (one per row).
SCENARIOS = ['draft', 'not_sent', 'sent_future', 'sent_today', 'sent_overdue', 'feedback_open', 'feedback_open_overdue', 'scheduled', 'scheduled_today',
             'scheduled_overdue', 'scheduled_undated', 'interested', 'question', 'pending_task', 'declined', 'followup_draft', 'continued', 'continued_task',
             'cancelled', 'not_sent_task', 'sent_overdue_long', 'interested_open', 'sent_resend', 'question_task', 'not_sent_old']
# Primary status (DE / EN) and the links each scenario must keep: task, response request, response history, new task, follow-up documents.
STATUS = {
    'draft': ('Entwurf', 'Draft'), 'not_sent': ('Versand prüfen', 'Check sending'), 'sent_future': ('Versendet', 'Sent'),
    'sent_today': ('Heute nachfassen', 'Follow up today'), 'sent_overdue': ('Nachfassen überfällig', 'Follow-up overdue'),
    'feedback_open': ('Rückmeldung offen', 'Response pending'), 'feedback_open_overdue': ('Nachfassen überfällig', 'Follow-up overdue'),
    'scheduled': ('Wiedervorlage geplant', 'Follow-up task planned'), 'scheduled_today': ('Wiedervorlage heute', 'Follow-up task today'),
    'scheduled_overdue': ('Wiedervorlage überfällig', 'Follow-up task overdue'), 'scheduled_undated': ('Wiedervorlage ohne Termin', 'Follow-up task undated'),
    'interested': ('Kunde interessiert', 'Customer interested'), 'question': ('Rückfrage des Kunden', 'Customer question'),
    'pending_task': ('Kunde entscheidet noch', 'Customer still deciding'), 'declined': ('Kunde lehnt ab', 'Customer declined'),
    'followup_draft': ('Folgebeleg prüfen', 'Review follow-up draft'), 'continued': ('Weitergeführt', 'Converted'), 'continued_task': ('Weitergeführt', 'Converted'),
    'cancelled': ('Storniert', 'Cancelled'), 'not_sent_task': ('Wiedervorlage geplant', 'Follow-up task planned'),
    'sent_overdue_long': ('Nachfassen überfällig', 'Follow-up overdue'), 'interested_open': ('Kunde interessiert', 'Customer interested'),
    'sent_resend': ('Versendet', 'Sent'), 'question_task': ('Rückfrage des Kunden', 'Customer question'), 'not_sent_old': ('Versand prüfen', 'Check sending'),
}
TASK, REQUEST, HISTORY, NEW_TASK = '/tasks/task/edit/', '/feedback/1', '/history/1#quote-feedback-history', '/tasks/task/add/'
LINKS = {
    'draft': [], 'not_sent': [NEW_TASK], 'cancelled': [], 'not_sent_old': [NEW_TASK],
    **{key: [REQUEST, NEW_TASK] for key in ['sent_future', 'sent_today', 'sent_overdue', 'feedback_open', 'feedback_open_overdue', 'sent_overdue_long', 'sent_resend']},
    **{key: [TASK] for key in ['scheduled', 'scheduled_today', 'scheduled_overdue', 'scheduled_undated', 'not_sent_task']},
    'interested': [HISTORY], 'question': [HISTORY], 'declined': [HISTORY], 'interested_open': [HISTORY], 'pending_task': [HISTORY, TASK], 'question_task': [HISTORY, TASK],
    'followup_draft': ['/sales/salesorder/view/', HISTORY], 'continued': ['/sales/salesorder/view/'],
    'continued_task': ['/sales/salesorder/view/', '/sales/invoice/view/', '/sales/deliveryorder/view/', HISTORY, TASK],
}

METRICS = r'''
var table = document.querySelector('.dw-table-wrap[data-list-id] table'), wrap = table && table.parentElement;
if (!table) return null;
function visible(e) { var s = getComputedStyle(e); return s.display !== 'none' && s.visibility !== 'hidden' && e.getClientRects().length > 0; }
// Text lines: distinct vertical positions of rendered text and badges inside the cell.
function lines(cell) {
  var tops = [], walker = document.createTreeWalker(cell, NodeFilter.SHOW_TEXT), node, range = document.createRange();
  while ((node = walker.nextNode())) {
    if (!node.textContent.trim() || !node.parentElement || !visible(node.parentElement)) continue;
    range.selectNodeContents(node);
    [...range.getClientRects()].forEach(r => { if (r.width > 0) tops.push((r.top + r.bottom) / 2); });
  }
  tops.sort((a, b) => a - b);
  return tops.reduce((n, t, i) => n + (i === 0 || t - tops[i - 1] > 6 ? 1 : 0), 0);
}
function contentHeight(cell) { var r = document.createRange(); r.selectNodeContents(cell); var b = r.getBoundingClientRect(); return b.height; }
var rows = [...table.querySelectorAll('tbody tr.dw-row')].filter(r => !r.classList.contains('dw-row--empty'));
var head = table.querySelector('thead tr'), wrapRect = wrap.getBoundingClientRect();
var scrollable = ['auto', 'scroll'].includes(getComputedStyle(wrap).overflowX);
var buttons = [...table.querySelectorAll('.dw-row-actions .dw-btn, .dw-col-pin .dw-btn, .dw-col-check input')].filter(visible);
var unreachable = buttons.filter(b => { var r = b.getBoundingClientRect(); return !scrollable && (r.right > wrapRect.right + 1 || r.left < wrapRect.left - 1); }).length;
var monitoringHead = head.querySelector('.dw-col-monitoring');
var cells = rows.map(r => {
  var td = r.querySelector('td.dw-col-monitoring'), tallest = Math.max(...[...r.children].map(contentHeight));
  return {
    row: Math.round(r.getBoundingClientRect().height), cell: Math.round(contentHeight(td)), lines: lines(td),
    decides: contentHeight(td) >= tallest - 1, badges: td.querySelectorAll('.dw-badge').length,
    status: (td.querySelector('.dw-monitoring__status .dw-badge') || {textContent: ''}).textContent.trim(),
    text: td.innerText.replace(/\s+/g, ' ').trim(),
    links: [...td.querySelectorAll('a')].map(a => ({href: a.getAttribute('href'), text: a.textContent.trim()})),
    scripts: td.querySelectorAll('script').length,
    clipped: td.scrollWidth > td.clientWidth + 1,
  };
});
return {
  rows: rows.length, cells: cells, wrapWidth: wrap.clientWidth,
  monitoringWidth: monitoringHead ? Math.round(monitoringHead.getBoundingClientRect().width) : 0,
  columns: [...head.children].map(th => ({cls: th.className, width: Math.round(th.getBoundingClientRect().width)})),
  tableWider: table.scrollWidth > wrap.clientWidth + 1, wrapScrollable: scrollable,
  pageOverflow: document.documentElement.scrollWidth > document.documentElement.clientWidth + 1,
  unreachable: unreachable, buttons: buttons.length,
  actionLinesMax: Math.max(0, ...[...table.querySelectorAll('tbody .dw-row-actions')].map(a => new Set([...a.children].filter(visible).map(b => { var r = b.getBoundingClientRect(); return Math.round((r.top + r.bottom) / 8); })).size)),
};
'''

checks, failures, report = 0, [], []


def check(value, message):
    global checks
    checks += 1
    if not value:
        failures.append(message)


def screenshot(driver, name, width, height, table=False):
    driver.command('POST', '/goog/cdp/execute', {'cmd': 'Emulation.setDeviceMetricsOverride', 'params': {'width': width, 'height': height, 'deviceScaleFactor': 2, 'mobile': width < 768}})
    params = {'format': 'png'}
    if table:
        # The whole list table beyond the viewport: same data, all 25 monitoring states.
        box = driver.execute('var r = document.querySelector(".dw-table-wrap[data-list-id]").getBoundingClientRect(); return [r.left + scrollX, r.top + scrollY, r.width, r.height];')
        params.update({'captureBeyondViewport': True, 'clip': {'x': box[0], 'y': box[1], 'width': box[2], 'height': box[3], 'scale': 1}})
    data = driver.command('POST', '/goog/cdp/execute', {'cmd': 'Page.captureScreenshot', 'params': params})['data']
    (args.output / (name + '.png')).write_bytes(base64.b64decode(data))
    driver.emulate_viewport(width, height)


def rows_in_view(driver):
    return driver.execute('var t=document.querySelector(".dw-table-wrap[data-list-id] table");var top=t.getBoundingClientRect().top+scrollY;scrollTo(0,top);'
                          'var n=[...t.querySelectorAll("tbody tr.dw-row")].filter(r=>r.getBoundingClientRect().bottom<=innerHeight).length;scrollTo(0,0);return n;')


def load(driver, origin, locale, **query):
    driver.navigate(origin + '/sales/quote?' + urlencode({'fixture_locale': locale, **QUERY, **query}))
    driver.wait('return document.readyState === "complete"')


def interactions(driver, origin):
    """Keyboard reach of the monitoring links, filter labels and AJAX refreshes (filter and page change)."""
    driver.command('POST', '/goog/cdp/execute', {'cmd': 'Network.setExtraHTTPHeaders', 'params': {'headers': {'X-Icon-Fixture-Locale': 'de_DE'}}})
    for width in (1280, 390):
        driver.width = width
        driver.emulate_viewport(width, VIEWPORT[width])
        load(driver, origin, 'de_DE')
        # Tab from the element before the first monitoring link of the overdue task row reaches every link of that cell in order.
        row = SCENARIOS.index('pending_task')
        links = driver.execute(f'var cell = document.querySelectorAll(".dw-table-wrap[data-list-id] tbody tr.dw-row")[{row}].querySelector("td.dw-col-monitoring");'
                               'var all = [...document.querySelectorAll("a[href], button, input, select, [tabindex]")].filter(e => e.tabIndex >= 0 && e.getClientRects().length);'
                               'var first = cell.querySelector("a"); all[all.indexOf(first) - 1].focus(); return cell.querySelectorAll("a").length;')
        reached = []
        for _ in range(links):
            driver.keys('tab')
            reached.append(driver.execute('var a = document.activeElement, s = getComputedStyle(a); return [!!a.closest("td.dw-col-monitoring"), s.outlineStyle !== "none" || s.boxShadow !== "none", a.getAttribute("href")];'))
        check(links >= 2 and all(r[0] and r[1] for r in reached), f'{width}: Tab does not reach every monitoring link with a visible focus ({reached})')
        check(driver.execute('var a = document.activeElement, w = document.querySelector(".dw-table-wrap").getBoundingClientRect(), r = a.getBoundingClientRect(); return r.left >= w.left - 1 && r.right <= w.right + 1;'),
              f'{width}: the focused monitoring link is not scrolled into view')

    labels = driver.execute('return [...document.querySelectorAll("select[name=monitoring] option")].map(o => o.textContent.trim())')
    check(labels[1:3] == ['Offen, nicht weitergeführt', 'Versendet'] and 'Nachfassen fällig' in labels and 'Rückmeldung erhalten' in labels, f'monitoring filter labels {labels}')

    # AJAX refreshes (filter and page change) re-render the same compact cells from the kept data set.
    driver.execute('document.cookie = "fixture_data=dense; path=/"; document.cookie = "fixture_monitoring=1; path=/"; document.cookie = "fixture_records=50; path=/";')
    driver.emulate_viewport(1280, 1000)
    load(driver, origin, 'de_DE', fixture_records=50)
    cells = 'return [...document.querySelectorAll(".dw-table-wrap[data-list-id] td.dw-col-monitoring")].filter(td => td.querySelectorAll(".dw-monitoring__status .dw-badge").length === 1).length'
    for change, expected in [('$("select[name=monitoring]").val("followup_due").trigger("change")', '1–25 von 50'), ('$("#pagination-page").val("2").trigger("change")', '26–50 von 50')]:
        driver.execute('document.querySelector(".dw-table-wrap[data-list-id] table").dataset.ui6Old = "1";' + change)
        try:
            driver.wait('var t = document.querySelector(".dw-table-wrap[data-list-id] table"); return t && !t.dataset.ui6Old && document.querySelector(".dw-pagination__summary").textContent.trim() === ' + json.dumps(expected), 5)
        except Exception:
            failures.append(f'AJAX refresh after {change}: no new list ({driver.execute("return document.querySelector(\".dw-pagination__summary\").textContent.trim()")})')
        check(driver.execute(cells) == 25, f'AJAX refresh after {change} lost the monitoring cells')
    check(driver.execute('return document.querySelector("select[name=monitoring]").value') == 'followup_due', 'page change dropped the monitoring filter')
    driver.execute('["fixture_data", "fixture_monitoring", "fixture_records", "monitoring", "page"].forEach(n => document.cookie = n + "=; max-age=0; path=/");')


with tempfile.TemporaryDirectory(prefix='dewawi-ui6-') as directory:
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
                load(driver, origin, locale)
                m = driver.execute(METRICS)
                if m is None:
                    failures.append(f'{locale}/{width}: no quote list rendered')
                    continue
                m.update(locale=locale, width=width, rowsInView=rows_in_view(driver))
                report.append(m)
                if not args.no_screenshots:
                    screenshot(driver, f'{locale}-quotes-{width}', width, height)
                    if width in (390, 1280):
                        screenshot(driver, f'{locale}-quotes-{width}-table', width, height, table=True)
        if not args.measure_only:
            interactions(driver, origin)
    finally:
        if driver:
            driver.close()
        server.terminate()
        server.wait(timeout=10)
        log.close()

(args.output / 'ui6-report.json').write_text(json.dumps(report, indent=1, ensure_ascii=False))
summary = {}
for m in report:
    cells = m['cells']
    summary.setdefault(m['locale'], {})[m['width']] = {
        'medianRow': statistics.median(c['row'] for c in cells), 'tableHeight': sum(c['row'] for c in cells), 'medianCell': statistics.median(c['cell'] for c in cells),
        'maxCell': max(c['cell'] for c in cells), 'medianLines': statistics.median(c['lines'] for c in cells), 'maxLines': max(c['lines'] for c in cells),
        'badges': sum(c['badges'] for c in cells), 'cellDecides': sum(c['decides'] for c in cells), 'rowsInView': m['rowsInView'],
        'monitoringWidth': m['monitoringWidth'], 'tableWider': m['tableWider'], 'pageOverflow': m['pageOverflow'], 'unreachable': m['unreachable'],
    }
(args.output / 'ui6-summary.json').write_text(json.dumps(summary, indent=1))
if args.measure_only:
    print(json.dumps(summary['de_DE'], indent=1))
    print(f'MEASURED: {len(report)} width/locale combinations')
    sys.exit(0)

for m in report:
    context, wide, de = f"{m['locale']}/{m['width']}", m['width'] >= 1280, m['locale'] == 'de_DE'
    check(not m['pageOverflow'], f'{context}: the page scrolls horizontally')
    check(m['unreachable'] == 0 and m['actionLinesMax'] <= 1, f"{context}: {m['unreachable']} unreachable row actions, actions on {m['actionLinesMax']} lines")
    check(not m['tableWider'] or m['wrapScrollable'], f'{context}: a wider table is clipped')
    if wide:
        check(not m['tableWider'], f'{context}: the quote list needs horizontal scrolling on a desktop screen')
    check(m['rows'] == len(SCENARIOS), f"{context}: {m['rows']} rows instead of {len(SCENARIOS)}")
    for key, cell in zip(SCENARIOS, m['cells']):
        where = f'{context}/{key}'
        check(cell['badges'] == 1 and cell['status'] == STATUS[key][0 if de else 1], f"{where}: status {cell['status']!r} with {cell['badges']} badges")
        hrefs = [link['href'] for link in cell['links']]
        for part in LINKS[key]:
            check(any(part in href for href in hrefs), f'{where}: link {part} missing ({hrefs})')
        check(len(hrefs) == len(LINKS[key]), f'{where}: unexpected links {hrefs}')
        check(cell['scripts'] == 0 and not cell['clipped'], f'{where}: script element or clipped content')
        check(key != 'question' or "<script>alert(" in cell['text'], f'{where}: customer text not shown as plain text')
        check(key not in ('draft', 'cancelled') or cell['lines'] == 1, f"{where}: closed quote uses {cell['lines']} lines")
if args.baseline:
    before = json.loads(args.baseline.read_text())
    for locale, widths in summary.items():
        for width, after in widths.items():
            old, context = before[locale][str(width)], f'{locale}/{width}'
            check(after['medianCell'] < old['medianCell'] and after['maxCell'] <= old['maxCell'], f"{context}: monitoring cells not more compact ({old['medianCell']}/{old['maxCell']} -> {after['medianCell']}/{after['maxCell']})")
            check(after['medianLines'] < old['medianLines'] and after['badges'] < old['badges'], f"{context}: lines or badges not reduced")
            check(after['medianRow'] <= old['medianRow'] and after['rowsInView'] >= old['rowsInView'], f"{context}: rows higher or fewer quotes in view ({old['medianRow']}/{old['rowsInView']} -> {after['medianRow']}/{after['rowsInView']})")
            if 'tableHeight' in old:
                check(after['tableHeight'] < old['tableHeight'], f"{context}: the 25 quotes need {after['tableHeight']}px instead of {old['tableHeight']}px")
print(json.dumps(summary['de_DE'], indent=1))
if failures:
    print('\n'.join(failures[:80]))
    print(f'FAIL: {len(failures)} of {checks} UI6 quote monitoring assertions')
    sys.exit(1)
print(f'PASS: {checks} UI6 quote monitoring status, links, compactness, keyboard and AJAX assertions over {len(report)} width/locale combinations')
