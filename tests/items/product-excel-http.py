"""Real multipart Excel uploads and Chromium interaction against an isolated fixture server."""
import csv
import html
import http.cookiejar
import io
import json
import os
from pathlib import Path
import re
import shutil
import signal
import socket
import subprocess
import sys
import tempfile
import time
import urllib.request
import xml.etree.ElementTree as ET
import zipfile

# Stopping the run (SIGTERM) runs the cleanup below like Ctrl+C.
signal.signal(signal.SIGTERM, signal.default_int_handler)


def run(socket_path):
    assert socket_path.startswith('/tmp/dewawi-attribute-import-db-')
    with socket.socket() as probe:
        probe.bind(('127.0.0.1', 0))
        port = probe.getsockname()[1]
    env = dict(os.environ, DEWAWI_IMPORT_TEST_SOCKET=socket_path)
    fixture = Path(__file__).with_name('fixtures') / 'product-excel-http.php'
    log = Path(socket_path).with_name('excel-http.log').open('w+')
    server = subprocess.Popen(['php', '-d', 'display_errors=0', '-d', 'upload_max_filesize=12M', '-d', 'post_max_size=12M', '-S', f'127.0.0.1:{port}', str(fixture)], env=env, stdout=log, stderr=log)
    opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    base = f'http://127.0.0.1:{port}'
    api = '/item?format=excel&locale=de_DE'
    checks = 0

    def get(path=api):
        return json.load(opener.open(base + path, timeout=20))

    def post(fields, files=()):
        boundary = 'dewawi-excel-isolated-boundary'
        body = bytearray()
        for name, value in fields.items():
            body.extend(f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode())
        for field, filename, data in files:
            body.extend(f'--{boundary}\r\nContent-Disposition: form-data; name="{field}"; filename="{filename}"\r\nContent-Type: application/octet-stream\r\n\r\n'.encode())
            body.extend(data)
            body.extend(b'\r\n')
        body.extend(f'--{boundary}--\r\n'.encode())
        return json.load(opener.open(urllib.request.Request(base + api, data=bytes(body), headers={'Content-Type': f'multipart/form-data; boundary={boundary}'}), timeout=30))

    def changed_cells(edits):
        output = io.BytesIO()
        namespace = '{http://schemas.openxmlformats.org/spreadsheetml/2006/main}'
        with zipfile.ZipFile(io.BytesIO(data)) as original, zipfile.ZipFile(output, 'w', zipfile.ZIP_DEFLATED) as changed:
            for entry in original.infolist():
                content = original.read(entry.filename)
                if entry.filename in edits:
                    root = ET.fromstring(content)
                    sheet = root.find(namespace + 'sheetData')
                    for address, value in edits[entry.filename].items():
                        number = re.search(r'\d+$', address)[0]
                        row = next((r for r in sheet if r.get('r') == number), None)
                        if row is None:
                            row = ET.SubElement(sheet, namespace + 'row', {'r': number})
                        cell = next((c for c in row if c.get('r') == address), None)
                        if cell is None:
                            cell = ET.SubElement(row, namespace + 'c')
                        cell.clear()
                        cell.attrib.update({'r': address, 't': 'inlineStr'})
                        ET.SubElement(ET.SubElement(cell, namespace + 'is'), namespace + 't').text = value
                    content = ET.tostring(root, encoding='utf-8')
                changed.writestr(entry.filename, content)
        return output.getvalue()

    try:
        for _ in range(100):
            try:
                first = get()
                break
            except OSError:
                time.sleep(0.05)
        else:
            raise RuntimeError('Excel HTTP fixture did not start')
        token = first['token']
        data = Path(socket_path).with_name('http-workbook.xlsx').read_bytes()
        files = [('file', 'workbook.xlsx', data)]
        assert 'Excel-Gesamtimport' in first['html'] and not first['preview'], first
        checks += 1
        # The export form needs the right to view items; without it the page offers only the import.
        other = json.load(urllib.request.urlopen(urllib.request.Request(base + api, headers={'X-Import-Test-User': '12'}), timeout=20))
        assert 'id="product-export"' in first['html'] and 'name="profile"' in first['html'] and 'Excel-Gesamtimport' in other['html'] and 'product-export' not in other['html'], other['html']
        checks += 1
        result = post({'import_csrf': 'bad', 'step': 'upload'}, files)
        assert result['validation'].get('import_csrf') and not result['preview'], result
        checks += 1
        for filename, payload in [('test.xls', data), ('test.csv', data), ('test.xlsx', b'<html>not excel</html>'), ('test.xlsx', b'x' * 10240001)]:
            result = post({'import_csrf': token, 'step': 'upload'}, [('file', filename, payload)])
            assert not result['preview'] and (result['validation'] or result['error']), result
            checks += 1
        result = post({'import_csrf': token, 'step': 'upload'}, [('file[0]', 'one.xlsx', data), ('file[1]', 'two.xlsx', data)])
        assert result['validation'].get('file') and not result['preview'], result
        checks += 1
        result = post({'import_csrf': token, 'step': 'upload'}, files)
        assert result['preview'] and not result['workbookResult'] and not result['error'] and result['mapping']['option'] == 'Optionen', result
        nonce = result['confirmation']
        checks += 1
        result = post({'import_csrf': 'bad', 'step': 'confirm', 'confirmation': nonce})
        assert result['validation'].get('import_csrf') and not result['workbookResult'], result
        checks += 1
        result = post({'import_csrf': token, 'step': 'confirm', 'confirmation': 'tampered'})
        assert result['error'] and not result['workbookResult'], result
        checks += 1
        result = post({'import_csrf': token, 'step': 'preview', 'mapping[item]': 'Artikel', 'mapping[attribute]': 'Artikel', 'mapping[option]': 'Optionen'})
        assert not result['preview'] and not result['confirmation'], result
        checks += 1
        result = post({'import_csrf': token, 'step': 'preview', 'mapping[item]': 'missing', 'mapping[attribute]': 'Attribute', 'mapping[option]': 'Optionen'})
        assert not result['preview'] and not result['confirmation'], result
        checks += 1
        result = post({'import_csrf': token, 'step': 'preview', 'mapping[item]': 'Artikel', 'mapping[attribute]': 'Attribute', 'mapping[option]': 'Optionen'})
        assert result['preview'] and result['confirmation'] and not result['error'], result
        nonce = result['confirmation']
        checks += 1
        result = post({'import_csrf': token, 'step': 'confirm', 'confirmation': nonce, 'mapping[item]': 'tampered'})
        assert result['workbookResult'] and not result['error'] and 'vollständig gespeichert' in result['html'], result
        checks += 1
        result = post({'import_csrf': token, 'step': 'confirm', 'confirmation': nonce})
        assert result['error'] and not result['workbookResult'], result
        checks += 1
        result = post({'import_csrf': token, 'step': 'upload'}, files)
        nonce = result['confirmation']
        result = post({'import_csrf': token, 'step': 'cancel'})
        assert not result['preview'] and not result['workbookResult'], result
        result = post({'import_csrf': token, 'step': 'confirm', 'confirmation': nonce})
        assert result['error'] and not result['workbookResult'], result
        checks += 1
        # Ambiguous worksheets must be evaluated only after the user's explicit mapping.
        renamed = io.BytesIO()
        with zipfile.ZipFile(io.BytesIO(data)) as original, zipfile.ZipFile(renamed, 'w', zipfile.ZIP_DEFLATED) as changed:
            for entry in original.infolist():
                content = original.read(entry.filename)
                if entry.filename == 'xl/workbook.xml':
                    for old, new in [(b'Artikel', b'Data1'), (b'Attribute', b'Data2'), (b'Optionen', b'Data3')]:
                        content = content.replace(b'name="' + old + b'"', b'name="' + new + b'"')
                changed.writestr(entry.filename, content)
        result = post({'import_csrf': token, 'step': 'upload'}, [('file', 'manual.xlsx', renamed.getvalue())])
        assert not result['preview'] and not result['workbookResult'] and result['mapping']['attribute'] == '', result
        checks += 1
        result = post({'import_csrf': token, 'step': 'preview', 'mapping[item]': 'Data1', 'mapping[attribute]': 'Data2', 'mapping[option]': 'Data3'})
        assert result['preview'] and result['preview']['options'] == 2 and not result['error'], result
        checks += 1
        nonce = result['confirmation']
        result = post({'import_csrf': token, 'step': 'confirm', 'confirmation': nonce, 'mapping[attribute]': 'Data1'})
        assert result['workbookResult'] and not result['error'], result
        checks += 1
        # Business errors retain their sheet, row and field, without a false mapping alert.
        cases = [
            ({'xl/worksheets/sheet1.xml': {'C4': '1.23456'}}, 'Artikel', '4', 'price', 'Dezimalwert', 'Decimal value'),
            ({'xl/worksheets/sheet1.xml': {'G3': 'image1url', 'G4': '../secret.png'}}, 'Artikel', '4', 'image1url', 'Bildpfad', 'image path'),
            ({'xl/worksheets/sheet1.xml': {'G3': 'image1url', 'G4': 'never-uploaded.png'}}, 'Artikel', '4', 'image1url', 'Bilddatei', 'Image file'),
            ({'xl/worksheets/sheet3.xml': {'B3': 'OPT1', 'D3': 'Gruppe 1'}}, 'Optionen', '3', 'set, sku', 'Optionsidentität', 'option identity'),
            ({'xl/worksheets/sheet2.xml': {'A3': '000123', 'B3': 'Nennleistung', 'C3': '12,5 kW', 'D3': 'Technik', 'E3': '12,5'}}, 'Attribute', '3', 'title', 'Attribut mehrfach', 'Duplicate attribute'),
            ({'xl/worksheets/sheet1.xml': {'A4': ''}}, 'Artikel', '4', 'sku', 'erforderlichen Wert', 'required value'),
            ({'xl/worksheets/sheet1.xml': {'A5': '000123', 'B5': 'Synthetic contradictory duplicate', 'C5': '1'}}, 'Artikel', '5', 'sku', 'Artikel-SKU', 'item SKU'),
        ]
        for locale, word, mapping_hint in [('de_DE', 'Zeile', 'markierten Bereiche'), ('en_US', 'Row', 'marked areas')]:
            api = '/item?format=excel&locale=' + locale
            for edits, sheet, line, field, german, english in cases:
                result = post({'import_csrf': token, 'step': 'upload'}, [('file', 'invalid-source.xlsx', changed_cells(edits))])
                assert result['error'] and not result['preview'] and not result['workbookResult'] and not result['confirmation'], result
                markup = html.unescape(result['html'])
                assert sheet in markup and line in markup and field in markup and (german if locale == 'de_DE' else english) in markup, result
                assert mapping_hint not in markup and 'name="step" value="confirm"' not in markup, result
                if 'CSV row ' in result['error']:
                    assert word + ' ' + line in markup and 'CSV row ' not in markup, result
                checks += 1
        # Optional areas, invalid named sheets, grouped multi-sheet reports and rounding through the real view.
        work = Path(socket_path).parent
        for locale, missing, none, invalid, rounded in [('de_DE', 'Kein passendes Tabellenblatt', 'Nicht importieren', 'Pflichtspalte', 'Kaufmännisch gerundete'), ('en_US', 'No matching worksheet', 'Do not import', 'required column', 'Commercially rounded')]:
            api = '/item?format=excel&locale=' + locale
            result = post({'import_csrf': token, 'step': 'upload'}, [('file', 'two.xls', (work / 'http-two-areas.xls').read_bytes())])
            markup = html.unescape(result['html'])
            assert result['preview'] and result['mapping'] == {'item': 'items', 'attribute': 'attributes', 'option': '', 'relation': '', 'document': '', 'supplier': '', 'term': ''} and missing in markup and none in markup and not result['error'], result
            assert re.search(r'<option value="\[none\]" selected>', result['html']) and 'role="alert"' not in result['html'], result['html']
            if locale == 'de_DE':
                result = post({'import_csrf': token, 'step': 'confirm', 'confirmation': result['confirmation'], 'mapping[option]': 'Optionen'})
                assert result['workbookResult'] and result['workbookResult']['options'] == 0 and not result['error'], result
            checks += 1
            result = post({'import_csrf': token, 'step': 'upload'}, [('file', 'invalid.xlsx', (work / 'http-invalid-option.xlsx').read_bytes())])
            markup = html.unescape(result['html'])
            assert not result['preview'] and not result['report'] and invalid in markup and 'aria-invalid="true"' in result['html'] and 'name="step" value="confirm"' not in result['html'], result
            result = post({'import_csrf': token, 'step': 'preview', 'mapping[item]': 'Artikel', 'mapping[attribute]': 'Attribute', 'mapping[option]': '[none]'})
            assert result['preview'] and result['preview']['options'] == 0 and result['mapping']['option'] == '', result
            checks += 1
            result = post({'import_csrf': token, 'step': 'upload'}, [('file', 'errors.xlsx', (work / 'http-errors.xlsx').read_bytes())])
            report = result['report']
            markup = html.unescape(result['html'].split('</section>', 1)[0])
            assert report and report['complete'] and report['errorCount'] == 19 and report['groupCount'] == 4 and [s['errorCount'] for s in report['sheets']] == [1, 16, 2], report
            assert 'PHE6500-79' in markup and '3–10' in markup and '11–18' in markup and markup.count('<li>') == 4 and 'ITEMS_' not in markup, markup
            with opener.open(base + '/item?report=' + report['token'] + '&locale=' + locale, timeout=20) as response:
                rows = list(csv.reader(io.StringIO(response.read().decode('utf-8-sig')), delimiter=';'))
            errors = rows[rows.index(next(r for r in rows if r[0] == ('Arbeitsblatt' if locale == 'de_DE' else 'Worksheet'))) + 1:]
            assert len(errors) == 19 and {r[0] for r in errors} == {'Artikel', 'Attribute', 'Optionen'} and sorted(int(r[1]) for r in errors if r[2] == 'PHE6500-155') == list(range(11, 19)), rows
            checks += 2
            result = post({'import_csrf': token, 'step': 'upload'}, [('file', 'rounding.xlsx', (work / 'http-rounding.xlsx').read_bytes())])
            markup = html.unescape(result['html'])
            assert result['preview'] and rounded in markup and '10.123456' in markup and '10.1235' in markup and '<details>' in markup, result
            checks += 1
        # Empty financial cells of existing items are listed as kept; clearing is one explicit, preview-bound choice.
        for locale, kept, cleared in [('de_DE', 'Leere Zellen ignoriert', 'wie oben ausgewählt'), ('en_US', 'Empty cells ignored', 'as chosen above')]:
            api = '/item?format=excel&locale=' + locale
            result = post({'import_csrf': token, 'step': 'upload'}, [('file', 'keep.xlsx', (work / 'http-keep.xlsx').read_bytes())])
            markup = html.unescape(result['html'])
            assert result['preview'] and result['changes']['count']['kept'] == 1 and result['changes']['kept'][0]['sku'] == '000123' and not result['clear'], result
            assert kept in markup and 'name="clear[]" value="price">' in markup and 'value="cost"' not in markup and 'href="#excel-kept"' in markup and 'ITEMS_' not in markup, markup
            result = post({'import_csrf': token, 'step': 'preview', 'mapping[item]': 'Artikel', 'mapping[attribute]': '[none]', 'mapping[option]': '[none]', 'clear[]': 'price'})
            markup = html.unescape(result['html'])
            assert result['preview'] and result['clear'] and [c['field'] for c in result['changes']['cleared']] == ['price'] and cleared in markup and 'name="clear[]" value="price" checked' in markup, result
            checks += 2
            if locale == 'en_US':
                result = post({'import_csrf': token, 'step': 'confirm', 'confirmation': result['confirmation']})
                assert result['workbookResult'] and result['workbookResult']['changedItems'] == 1 and not result['error'], result
                result = post({'import_csrf': token, 'step': 'upload'}, [('file', 'keep.xlsx', (work / 'http-keep.xlsx').read_bytes())])
                assert result['preview']['unchangedItems'] == 1 and not result['changes']['count']['kept'] and not result['changes']['count']['cleared'], result
                checks += 1
        # A change of the public visibility is listed with the old and new state; the preview writes nothing.
        for locale, old, new in [('de_DE', 'öffentlich', 'nur Archivseite'), ('en_US', 'public', 'archive page only')]:
            api = '/item?format=excel&locale=' + locale
            result = post({'import_csrf': token, 'step': 'upload'}, [('file', 'visibility.xlsx', (work / 'http-visibility.xlsx').read_bytes())])
            markup = html.unescape(result['html'])
            assert result['preview'] and result['changes']['count']['visibility'] == 1 and result['changes']['visibility'][0]['sku'] == '000123' and [result['changes']['visibility'][0][k] for k in ('old', 'new')] == ['public', 'archive'], result
            section = markup.split('id="excel-visibility"', 1)[1].split('</details>', 1)[0]
            assert '000123' in section and '<td>' + old + '</td>' in section and '<td>' + new + '</td>' in section and 'ITEMS_' not in markup, markup
            result = post({'import_csrf': token, 'step': 'cancel'})
            checks += 1
        # Clearing the shop category takes the item off the website: the preview names its address and what it answers.
        for locale, hint in [('de_DE', '„nicht gefunden“'), ('en_US', '“not found”')]:
            api = '/item?format=excel&locale=' + locale
            result = post({'import_csrf': token, 'step': 'upload'}, [('file', 'address.xlsx', (work / 'http-address.xlsx').read_bytes())])
            assert result['preview'] and not [e for e in result['changes']['visibility'] if e['path']], result
            result = post({'import_csrf': token, 'step': 'preview', 'mapping[item]': 'Artikel', 'mapping[attribute]': '[none]', 'mapping[option]': '[none]', 'clear[]': 'shopcatid'})
            markup = html.unescape(result['html'])
            assert result['preview'] and [(e['sku'], e['address']) for e in result['changes']['visibility']] == [('000123', 'removed')], result
            section = markup.split('id="excel-visibility"', 1)[1].split('</details>', 1)[0]
            assert 'http-address-product' in section and hint in section and 'ITEMS_' not in markup, section
            result = post({'import_csrf': token, 'step': 'cancel'})
            checks += 1
        api = '/item?format=excel&locale=de_DE'
        # A price set to 0 is listed first as a striking price change, with the rule; nothing is written by the preview.
        for locale, title, rule in [('de_DE', 'Auffällige Preisänderungen: 1', 'mehr als 10 %'), ('en_US', 'Striking price changes: 1', 'more than 10 %')]:
            api = '/item?format=excel&locale=' + locale
            result = post({'import_csrf': token, 'step': 'upload'}, [('file', 'deviation.xlsx', (work / 'http-deviation.xlsx').read_bytes())])
            markup = html.unescape(result['html'])
            assert result['preview'] and result['changes']['count']['deviation'] == 1 and result['changes']['deviation'][0]['field'] == 'price' and result['changes']['deviation'][0]['new'] == '0.00', result
            section = markup.split('id="excel-deviation" open', 1)[1].split('</details>', 1)[0]
            assert title in section and rule in section and '000123' in section and 'ITEMS_' not in markup, markup
            result = post({'import_csrf': token, 'step': 'cancel'})
            checks += 1
        # Translated texts: the changed shop title and the kept meta title are named by field and language; clearing the
        # kept one is a preview choice; the preview writes nothing.
        for locale, label, clear in [('de_DE', 'Meta-Titel · Englisch (metatitle:en_US)', 'Meta-Titel · Englisch leeren, wo die Spalte metatitle:en_US leer ist'), ('en_US', 'Meta title · American English (metatitle:en_US)', 'Clear Meta title · American English where column metatitle:en_US is empty')]:
            api = '/item?format=excel&locale=' + locale
            result = post({'import_csrf': token, 'step': 'upload'}, [('file', 'texts.xlsx', (work / 'http-texts.xlsx').read_bytes())])
            markup = html.unescape(result['html'])
            assert result['preview'] and result['preview']['changedTexts'] == 1 and [(e['field'], e['new']) for e in result['changes']['other']] == [('shoptitle:en_US', 'Chiller EN')] and [(e['field'], e['old']) for e in result['changes']['kept']] == [('metatitle:en_US', 'Meta EN')], result
            assert label in markup and clear in markup and 'name="clear[]" value="metatitle:en_US">' in markup and 'ITEMS_' not in markup, markup
            result = post({'import_csrf': token, 'step': 'preview', 'mapping[item]': 'Artikel', 'mapping[attribute]': '[none]', 'mapping[option]': '[none]', 'clear[]': 'metatitle:en_US'})
            assert result['clear'] == ['metatitle:en_US'] and [(e['field'], e['old']) for e in result['changes']['cleared']] == [('metatitle:en_US', 'Meta EN')], result
            result = post({'import_csrf': token, 'step': 'cancel'})
            checks += 1
        # Model names: the name added to the stored item is another change by field, the held one a notice that names the
        # item that has it; the preview writes nothing.
        for locale, label, held in [('de_DE', 'Modellnamen (modelnames)', 'Zeile 2, 000123: „HTTP-HELD“, auch bei ALIAS-C'), ('en_US', 'Model names (modelnames)', 'Row 2, 000123: “HTTP-HELD”, also at ALIAS-C')]:
            api = '/item?format=excel&locale=' + locale
            result = post({'import_csrf': token, 'step': 'upload'}, [('file', 'models.xlsx', (work / 'http-models.xlsx').read_bytes())])
            markup = html.unescape(result['html'])
            assert result['preview'] and result['preview']['newModelNames'] == 1 and result['preview']['heldModelNames'] == 1 and [(e['sku'], e['field'], e['old'], e['new']) for e in result['changes']['other']] == [('000123', 'modelnames', '', 'MX 7')], result
            assert label in markup and held in markup and 'ITEMS_' not in markup, markup
            result = post({'import_csrf': token, 'step': 'cancel'})
            checks += 1
        api = '/item?format=excel&locale=de_DE'
        # Lists are added to by default and the confirmation imports only the reviewed choices: modes and clearing posted
        # with the confirmation, as by a bypassed script, change nothing.
        result = post({'import_csrf': token, 'step': 'upload'}, [('file', 'modes.xlsx', (work / 'http-workbook.xlsx').read_bytes())])
        markup = html.unescape(result['html'])
        assert result['preview'] and result['modes'] == {'attributes': 'add', 'options': 'add', 'images': 'add', 'downloads': 'add', 'relations': 'add', 'documents': 'add', 'suppliers': 'add', 'terms': 'add'}, result
        assert 'name="modes[attributes]" value="add" checked' in markup and 'name="modes[options]" value="replace">' in markup and 'data-import-confirm' in markup and 'role="status" data-import-stale hidden' in markup and 'ITEMS_' not in markup, markup
        reviewed = result['preview']
        result = post({'import_csrf': token, 'step': 'confirm', 'confirmation': result['confirmation'], 'modes[attributes]': 'replace', 'modes[options]': 'replace', 'clear[]': 'description'})
        assert result['workbookResult'] == reviewed and not result['error'], result
        result = post({'import_csrf': token, 'step': 'upload'}, [('file', 'modes.xlsx', (work / 'http-workbook.xlsx').read_bytes())])
        assert result['preview']['unchangedItems'] == reviewed['newItems'] + reviewed['changedItems'] + reviewed['unchangedItems'] and not result['preview']['removedAttributes'] and not result['preview']['removedOptions'], result
        result = post({'import_csrf': token, 'step': 'cancel'})
        checks += 3
        # A changed attribute value of the stored item is listed with its old and new value (L4).
        result = post({'import_csrf': token, 'step': 'upload'}, [('file', 'values.xlsx', (work / 'http-values.xlsx').read_bytes())])
        markup = html.unescape(result['html'])
        values = result['changes']['attributes']
        assert result['changes']['count']['attributes'] == 1 and [(v['sheet'], v['line'], v['sku'], v['attribute'], v['old'], v['new'], v['note']) for v in values] == [('Attribute', 2, '000123', 'Technik › Nennleistung', '12,5', '13,5', '')], result['changes']
        assert 'Geänderte Merkmalswerte: 1' in markup and '<td>000123</td><td>Technik › Nennleistung<br><small>Attribute, Zeile 2</small></td><td>12,5 → 13,5</td></tr>' in markup and 'Bezugsbedingung' not in markup and 'ITEMS_' not in markup, markup
        result = post({'import_csrf': token, 'step': 'cancel'})
        checks += 2
        # Lists of the file's items without a row on their sheet stay; only "Replace, also empty lists", chosen in the
        # preview, empties them, and the mode posted with a confirmation changes nothing.
        api = '/item?format=excel&locale=de_DE'
        result = post({'import_csrf': token, 'step': 'upload'}, [('file', 'empty.xlsx', (work / 'http-empty.xlsx').read_bytes())])
        markup = html.unescape(result['html'])
        reviewed = result['preview']
        options = reviewed['emptiedOptions']
        assert [reviewed[k] for k in ('emptiedAttributes', 'emptiedAttributesLists', 'emptiedAttributesSkus', 'emptiedOptionsLists', 'emptiedOptionsSkus')] == [1, 1, ['000123'], 1, ['000123']] and options > 0, reviewed
        assert 'name="modes[attributes]" value="clear">' in markup and 'name="modes[options]" value="clear">' in markup and f'Ohne Zeile in der Datei, bleiben erhalten: {options} · betroffene Artikel: 1 (000123).' in markup and 'ITEMS_' not in markup, markup
        result = post({'import_csrf': token, 'step': 'confirm', 'confirmation': result['confirmation'], 'modes[attributes]': 'clear', 'modes[options]': 'clear'})
        assert result['workbookResult'] == reviewed and not result['error'], result
        result = post({'import_csrf': token, 'step': 'upload'}, [('file', 'empty.xlsx', (work / 'http-empty.xlsx').read_bytes())])
        assert result['preview']['emptiedAttributesLists'] == 1 and result['preview']['emptiedOptionsLists'] == 1, result
        result = post({'import_csrf': token, 'step': 'preview', 'mapping[item]': 'Artikel', 'mapping[attribute]': 'Attribute', 'mapping[option]': 'Optionen', 'modes[attributes]': 'clear', 'modes[options]': 'clear'})
        markup = html.unescape(result['html'])
        assert result['modes']['attributes'] == 'clear' and result['modes']['options'] == 'clear' and result['preview']['removedAttributes'] == 1 and result['preview']['removedOptions'] == options, result
        assert 'name="modes[options]" value="clear" checked' in markup and f'Ohne Zeile in der Datei, werden geleert (historisch erhalten): {options} · betroffene Artikel: 1 (000123).' in markup and 'Nicht in der Datei' not in markup and 'ITEMS_' not in markup, markup
        result = post({'import_csrf': token, 'step': 'confirm', 'confirmation': result['confirmation']})
        assert result['workbookResult']['removedAttributes'] == 1 and result['workbookResult']['removedOptions'] == options and not result['error'], result
        result = post({'import_csrf': token, 'step': 'upload'}, [('file', 'empty.xlsx', (work / 'http-empty.xlsx').read_bytes())])
        assert not result['preview']['emptiedAttributesLists'] and not result['preview']['emptiedOptionsLists'] and 'value="clear"' not in result['html'], result
        result = post({'import_csrf': token, 'step': 'upload'}, [('file', 'modes.xlsx', (work / 'http-workbook.xlsx').read_bytes())])
        result = post({'import_csrf': token, 'step': 'confirm', 'confirmation': result['confirmation']})
        assert result['workbookResult'] and not result['error'], result
        checks += 4
        # The relations sheet: its area, list mode and counts; the import never confirms, and a repeat changes nothing.
        result = post({'import_csrf': token, 'step': 'upload'}, [('file', 'relations.xlsx', (work / 'http-relations.xlsx').read_bytes())])
        markup = html.unescape(result['html'])
        reviewed = result['preview']
        assert [reviewed[k] for k in ('relations', 'relationLists', 'createdRelations', 'unchangedRelations')] == [2, 1, 2, 0], reviewed
        assert 'id="sheet-relation"' in markup and 'name="modes[relations]" value="replace">' in markup and 'Neue Beziehungen (unbestätigt)' in markup and 'Beziehungen, Zeile(n) 3: Die Angabe in der Spalte approved wird nicht übernommen.' in markup and 'ITEMS_' not in markup, markup
        result = post({'import_csrf': token, 'step': 'confirm', 'confirmation': result['confirmation']})
        assert result['workbookResult'] == reviewed and not result['error'], result
        result = post({'import_csrf': token, 'step': 'upload'}, [('file', 'relations.xlsx', (work / 'http-relations.xlsx').read_bytes())])
        assert result['preview']['unchangedRelations'] == 2 and not result['preview']['createdRelations'], result
        result = post({'import_csrf': token, 'step': 'cancel'})
        checks += 2
        # The suppliers sheet: its area, list mode and counts; a repeat changes nothing.
        result = post({'import_csrf': token, 'step': 'upload'}, [('file', 'suppliers.xlsx', (work / 'http-suppliers.xlsx').read_bytes())])
        markup = html.unescape(result['html'])
        reviewed = result['preview']
        assert [reviewed[k] for k in ('suppliers', 'supplierLists', 'createdSuppliers', 'unchangedSuppliers', 'terms', 'termLists', 'createdTerms', 'unchangedTerms')] == [2, 1, 2, 0, 1, 1, 1, 0], reviewed
        assert 'id="sheet-supplier"' in markup and 'name="modes[suppliers]" value="replace">' in markup and 'Neue Lieferanten' in markup and 'ITEMS_' not in markup, markup
        assert 'id="sheet-term"' in markup and 'name="modes[terms]" value="replace">' in markup and 'Neue Konditionen' in markup and 'Lieferanten mit Konditionen aus der Datei' in markup, markup
        result = post({'import_csrf': token, 'step': 'confirm', 'confirmation': result['confirmation']})
        assert result['workbookResult'] == reviewed and not result['error'], result
        result = post({'import_csrf': token, 'step': 'upload'}, [('file', 'suppliers.xlsx', (work / 'http-suppliers.xlsx').read_bytes())])
        assert result['preview']['unchangedSuppliers'] == 2 and not result['preview']['createdSuppliers'] and result['preview']['unchangedTerms'] == 1 and not result['preview']['createdTerms'], result
        result = post({'import_csrf': token, 'step': 'cancel'})
        checks += 2
        # Doubtful codes: one grouped notice with the affected values, as on the item page; nothing is refused.
        result = post({'import_csrf': token, 'step': 'upload'}, [('file', 'codes.xlsx', (work / 'http-codes.xlsx').read_bytes())])
        markup = html.unescape(result['html'])
        assert 'haben eine zweifelhafte GTIN, ein unbekanntes Herkunftsland oder eine ungewöhnliche Zolltarifnummer' in markup and '1 Zeile(n) in Artikel' in markup and 'Betroffene Werte anzeigen' in markup and 'Das Herkunftsland „XX“ ist kein zweistelliger ISO-Ländercode' in markup and 'Die Zolltarifnummer „1234“' in markup and 'ITEMS_' not in markup and not result['error'], markup
        if os.environ.get('DEWAWI_EXCEL_SHOTS'):
            (Path(os.environ['DEWAWI_EXCEL_SHOTS']) / 'excel-codes.html').write_text(result['html'])
        result = post({'import_csrf': token, 'step': 'cancel'})
        checks += 1
        # The read-only sheet of attribute templates: one notice that it is not imported, no unknown-column notice for it.
        result = post({'import_csrf': token, 'step': 'upload'}, [('file', 'templates.xlsx', (work / 'http-templates.xlsx').read_bytes())])
        markup = html.unescape(result['html'])
        assert markup.count('Merkmalsvorlagen: Die Merkmalsvorlagen sind nur zur Ansicht und werden nicht importiert. Sie werden bei den technischen Produktgruppen gepflegt.') == 1 and 'Merkmalsvorlagen: Unbekannte Spalten' not in markup and 'Merkmalsvorlagen, Spalte' not in markup and 'ITEMS_' not in markup and not result['error'], markup
        assert 'Die Datei stammt aus dem KI-Export: neue und geänderte Merkmalswerte werden als „KI, ungeprüft“ gespeichert' in markup, markup
        if os.environ.get('DEWAWI_EXCEL_SHOTS'):
            (Path(os.environ['DEWAWI_EXCEL_SHOTS']) / 'excel-templates.html').write_text(result['html'])
        result = post({'import_csrf': token, 'step': 'cancel'})
        checks += 1
        print(f'PASS: {checks} real Excel multipart, preview, confirmation, mapping, cancellation, CSRF and replay checks')
        chromium = shutil.which('chromium')
        if not chromium:
            raise RuntimeError('Chromium unavailable')
        browser_checks = 0
        for width in (390, 1280):
            for locale in ('de_DE', 'en_US'):
                with tempfile.TemporaryDirectory(prefix='dewawi-excel-chromium-') as profile:
                    result = subprocess.run([chromium, '--headless', '--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage', f'--user-data-dir={profile}', f'--window-size={max(width + 40, 600)},900', '--virtual-time-budget=12000', '--dump-dom', f'{base}/browser?width={width}&locale={locale}'], capture_output=True, text=True, timeout=40)
                    if os.environ.get('DEWAWI_EXCEL_SHOTS'):
                        # Optional image of the list modes after the last step, for the visual check at 390/1280px.
                        shot = Path(os.environ['DEWAWI_EXCEL_SHOTS']) / f'excel-modes-{width}-{locale}.png'
                        subprocess.run([chromium, '--headless', '--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage', f'--user-data-dir={profile}', f'--window-size={max(width + 40, 600)},900', '--virtual-time-budget=12000', f'--screenshot={shot}', f'{base}/browser?width={width}&locale={locale}&shot=1'], capture_output=True, timeout=40)
                        shot = Path(os.environ['DEWAWI_EXCEL_SHOTS']) / f'excel-relations-{width}-{locale}.png'
                        subprocess.run([chromium, '--headless', '--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage', f'--user-data-dir={profile}', f'--window-size={max(width + 40, 600)},900', '--virtual-time-budget=12000', f'--screenshot={shot}', f'{base}/browser?width={width}&locale={locale}&shot=relations'], capture_output=True, timeout=40)
                        shot = Path(os.environ['DEWAWI_EXCEL_SHOTS']) / f'excel-suppliers-{width}-{locale}.png'
                        subprocess.run([chromium, '--headless', '--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage', f'--user-data-dir={profile}', f'--window-size={max(width + 40, 600)},900', '--virtual-time-budget=12000', f'--screenshot={shot}', f'{base}/browser?width={width}&locale={locale}&shot=suppliers'], capture_output=True, timeout=40)
                        shot = Path(os.environ['DEWAWI_EXCEL_SHOTS']) / f'excel-terms-{width}-{locale}.png'
                        subprocess.run([chromium, '--headless', '--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage', f'--user-data-dir={profile}', f'--window-size={max(width + 40, 600)},900', '--virtual-time-budget=12000', f'--screenshot={shot}', f'{base}/browser?width={width}&locale={locale}&shot=terms'], capture_output=True, timeout=40)
                        shot = Path(os.environ['DEWAWI_EXCEL_SHOTS']) / f'excel-texts-{width}-{locale}.png'
                        subprocess.run([chromium, '--headless', '--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage', f'--user-data-dir={profile}', f'--window-size={max(width + 40, 600)},900', '--virtual-time-budget=12000', f'--screenshot={shot}', f'{base}/browser?width={width}&locale={locale}&shot=texts'], capture_output=True, timeout=40)
                        shot = Path(os.environ['DEWAWI_EXCEL_SHOTS']) / f'excel-models-{width}-{locale}.png'
                        subprocess.run([chromium, '--headless', '--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage', f'--user-data-dir={profile}', f'--window-size={max(width + 40, 600)},900', '--virtual-time-budget=12000', f'--screenshot={shot}', f'{base}/browser?width={width}&locale={locale}&shot=models'], capture_output=True, timeout=40)
                        shot = Path(os.environ['DEWAWI_EXCEL_SHOTS']) / f'excel-values-{width}-{locale}.png'
                        subprocess.run([chromium, '--headless', '--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage', f'--user-data-dir={profile}', f'--window-size={max(width + 40, 600)},900', '--virtual-time-budget=12000', f'--screenshot={shot}', f'{base}/browser?width={width}&locale={locale}&shot=values'], capture_output=True, timeout=40)
                matches = re.findall(r'<pre id="metrics">(.*?)</pre>', result.stdout, re.S)
                assert result.returncode == 0 and matches and matches[-1], result.stderr
                metrics = json.loads(html.unescape(matches[-1]))
                assert not metrics['failures'], metrics
                browser_checks += metrics['checks']
        print(f'PASS: {browser_checks} Chromium Excel upload/preview/confirmation and responsive checks at 390/1280px in German/English')
    except BaseException:
        log.flush()
        log.seek(0)
        print(log.read(), file=sys.stderr)
        raise
    finally:
        server.terminate()
        server.wait(timeout=10)
        log.close()


if __name__ == '__main__':
    run(sys.argv[1])
