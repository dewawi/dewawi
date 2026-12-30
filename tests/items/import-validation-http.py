"""Structured reports and downloads through the real import controllers on disposable data."""
import base64
import csv
import html
import importlib.util
import io
import os
from pathlib import Path
import re
import sys
sys.dont_write_bytecode = True
import urllib.error
import urllib.request


def run(opener, base, get, post, socket_path):
    checks = 0
    root = Path(__file__).resolve().parents[2]
    work = Path(socket_path).parent
    spec = importlib.util.spec_from_file_location('import_report_browser', root / 'tests/site/accessibility-http.py')
    browser = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(browser)
    snapshots = []
    identifiers = ['=SUM(1,1)', '+SUM(1,1)', '-SUM(1,1)', '@SUM(1,1)', '\t=SUM(1,1)', '\r=SUM(1,1)', '\n=SUM(1,1)', '\ufeff=SUM(1,1)']
    stream = io.StringIO(newline='')
    writer = csv.writer(stream, delimiter=';', lineterminator='\n')
    writer.writerow(['sku', 'title', 'price'])
    for index in range(130):
        writer.writerow([identifiers[index] if index < len(identifiers) else f'REPORT-HTTP-{index}', 'Report item', '=1+1' if index % 2 else '<img src=x onerror=alert(1)>'])
    source = stream.getvalue().encode()

    def download(url, client=opener, headers=None):
        try:
            with client.open(urllib.request.Request(url, headers=headers or {}), timeout=10) as response:
                return response.status, response.read(), response.headers
        except urllib.error.HTTPError as error:
            return error.code, error.read(), error.headers

    pages = []
    for locale, rejected, incomplete, failed, stop in [('en_US', 'No records were saved', 'incomplete', 'Nothing was saved', 'the data rows were not checked'), ('de_DE', 'keine Datensätze gespeichert', 'unvollständig', 'Es wurde nichts gespeichert', 'die Datenzeilen wurden deshalb nicht geprüft')]:
        token = get('item')['token']
        result = post('item?locale=' + locale, token, [('file', 'errors.csv', source)])
        report = result['report']
        # Each row has exactly one error: a malformed SKU, or else the dangerous price value.
        assert report['complete'] and report['total'] == 130 and report['checked'] == 130 and report['affected'] == 130 and report['errorCount'] == 130 and report['saved'] == 0, {key: value for key, value in report.items() if key not in ('errors', 'groups')}
        # The report section only: the list of the latest imports follows it on the page.
        report_html = result['html'].split('</section>', 1)[0]
        assert len(report['errors']) == 100 and report_html.count('<li>') == 100, 'HTML report is unbounded'
        assert rejected in report_html and '&lt;img' in report_html and '<img' not in report_html and 'ITEMS_IMPORT_' not in report_html, (locale, result['error'])
        checks += 3
        url = base + 'item?report=' + report['token'] + '&locale=' + locale
        status, contents, headers = download(url)
        assert status == 200 and 'attachment' in headers['Content-Disposition'] and 'no-store' in headers['Cache-Control'] and headers['X-Content-Type-Options'] == 'nosniff', headers
        rows = list(csv.reader(io.StringIO(contents.decode('utf-8-sig')), delimiter=';'))
        # Summary, area table and column header precede one row per reported error.
        assert len(rows) == 9 + 130 and rows[9][0] == 'errors.csv' and all(row[4].startswith("'=") for row in rows[9:] if '=1+1' in row[4]), rows[:12]
        assert all(rows[index + 9][2].startswith("'") for index in range(len(identifiers))), rows[9:17]
        checks += 3
        assert download(base + 'option?report=' + report['token'])[0] == 403, 'Report escaped controller scope'
        assert download(base + 'item?report=wrong')[0] == 403, 'Forged download token accepted'
        assert download(url, urllib.request.build_opener())[0] == 403, 'Report escaped session binding'
        checks += 3
        path = work / ('validation-' + locale + '.html')
        path.write_text('<!doctype html><html lang="' + locale[:2] + '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="' + (root / 'css/ui.css').as_uri() + '"></head><body>' + result['html'] + '</body></html>')
        snapshots.append(path)
        fatal = post('item?locale=' + locale, token, [('file', 'fatal.csv', b'sku;title\nPRODUCT;ok\nNEW;"unfinished\n')])
        assert not fatal['report']['complete'] and fatal['report']['checked'] == 0 and incomplete in fatal['html'], fatal
        checks += 1
        # A stop of the check is one sentence under the rejection, not a numbered error of record 0 after the header errors.
        header = post('item?locale=' + locale, token, [('file', 'header.csv', b'title;title\nOne;Two\n')])
        markup = html.unescape(header['html'])
        items = re.findall(r'<li>.*?</li>', markup, re.S)
        assert not header['report']['complete'] and items and markup.count(stop) == 1 and not any(stop in item for item in items) and markup.index(stop) < markup.index('<ol') and incomplete in markup, markup
        # The form below the report names its fields and options in the language, never by their keys (VM-197).
        assert not re.search(r'\b(ITEMS|MESSAGES)_[A-Z_]{3,}\b', markup) and ('Feldtrennzeichen' if locale == 'de_DE' else 'Field delimiter') in markup, re.findall(r'\b(?:ITEMS|MESSAGES)_[A-Z_]{3,}\b', markup)
        checks += 1
        path = work / ('header-' + locale + '.html')
        path.write_text('<!doctype html><html lang="' + locale[:2] + '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="' + (root / 'css/ui.css').as_uri() + '"></head><body>' + header['html'] + '</body></html>')
        pages.append(path)
        # A database failure reports that nothing was saved, without technical details.
        fatal_db = post('item?locale=' + locale + '&faildb=1', token, [('file', 'db.csv', b'sku;price\nPRODUCT;10\n')])
        assert not fatal_db['report'] and not fatal_db['preview'] and fatal_db['error'] == 'ITEMS_EXCEL_FAILED' and failed in fatal_db['html'] and 'missing.sock' not in fatal_db['html'] and 'SQLSTATE' not in fatal_db['html'], fatal_db
        checks += 1
        result = post('item?locale=' + locale, token, [('file', 'errors.csv', source)])
        assert download(base + 'item?report=' + result['report']['token'], headers={'X-Import-Test-User': '12'})[0] == 403, 'Report escaped actor binding'
        checks += 1
        # A new report is also cleared by changing tenant context.
        result = post('item?locale=' + locale, token, [('file', 'errors.csv', source)])
        assert download(base + 'item?report=' + result['report']['token'], headers={'X-Import-Test-Client': '8'})[0] == 403, 'Report escaped tenant binding'
        checks += 1
    driver = browser.WebDriver()
    try:
        for width in [1280, 390]:
            driver.emulate_viewport(width)
            for path in snapshots:
                driver.navigate(path.as_uri())
                state = driver.execute('var report=document.querySelector(".dw-import-report"); return {right:report.getBoundingClientRect().right, width:innerWidth, overflow:report.scrollWidth>report.clientWidth+1, errors:report.querySelectorAll("li").length, alert:!!report.querySelector("[role=alert]"), image:!!report.querySelector("img")};')
                assert state['right'] <= width + 1 and not state['overflow'] and state['errors'] == 100 and state['alert'] and not state['image'], state
                checks += 1
            # DEWAWI_IMPORT_SHOTS=<directory> stores screenshots of the header error page.
            for path in pages:
                driver.navigate(path.as_uri())
                state = driver.execute('var report=document.querySelector(".dw-import-report"); return {right:report.getBoundingClientRect().right, overflow:report.scrollWidth>report.clientWidth+1};')
                assert state['right'] <= width + 1 and not state['overflow'], state
                checks += 1
                if os.environ.get('DEWAWI_IMPORT_SHOTS'):
                    Path(os.environ['DEWAWI_IMPORT_SHOTS'], path.stem + '-' + str(width) + '.png').write_bytes(base64.b64decode(driver.command('GET', '/screenshot')))
    finally:
        driver.close()
    print(f'PASS: {checks} report counts, complete CSV download, formula protection, escaping, fatal failures, session/actor/tenant isolation and DE/EN desktop/mobile checks')
