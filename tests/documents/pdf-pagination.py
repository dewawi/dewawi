"""Render every synthetic pagination fixture; check geometry, contents and TOC ranges."""
from pathlib import Path
import json
import re
import subprocess
import sys
import xml.etree.ElementTree as ET
from PIL import Image, ImageChops, ImageDraw

folder = Path(sys.argv[1]).resolve()
measure = '--measure' in sys.argv[2:]
if not str(folder).startswith('/tmp/dewawi-pdf-pagination-'):
    raise SystemExit('Use a disposable pagination review directory')
manifest = json.loads((folder / 'manifest.json').read_text())
ns = {'h': 'http://www.w3.org/1999/xhtml'}
mm = 25.4 / 72
checks = 0
results = {}

def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)

for name, fixture in manifest.items():
    pdf = folder / (name + '.pdf')
    rendered = folder / name
    rendered.mkdir(exist_ok=True)
    subprocess.run(['pdftoppm', '-png', '-r', '100', str(pdf), str(rendered / 'page')], check=True, capture_output=True)
    root = ET.fromstring(subprocess.check_output(['pdftotext', '-bbox-layout', str(pdf), '-']))
    pages = root.findall('.//h:page', ns)
    words = [dict(text=w.text or '', page=index+1, x=float(w.get('xMin'))*mm,
                  y=float(w.get('yMin'))*mm, bottom=float(w.get('yMax'))*mm)
             for index, page in enumerate(pages) for w in page.findall('.//h:word', ns)]
    terms = [w for w in words if re.fullmatch(r'TERM\d{3}', w['text'])]
    borders = [line for line in fixture['lines'] if line['x1'] == 120 and line['x2'] == 195]
    case = fixture['case']
    results[name] = {'pages': len(pages), 'totals_top': borders[0] if borders else None,
                     'totals_bottom': borders[-1] if borders else None,
                     'footer_first': terms[0] if terms else None, 'footer_last': terms[-1] if terms else None}
    check(len(pages) == fixture['pages'], name + ': PDF page count differs from native renderer')
    check(all(abs(float(p.get('width'))*mm - 210) < .01 and abs(float(p.get('height'))*mm - 297) < .01 for p in pages), name + ': wrong page geometry')
    if not measure:
        expected = 3
        if case in ('example', 'leading-empty', 'document'): expected = 23
        if case == 'partial': expected = 35
        if case == 'long': expected = 180
        if case == 'heading': expected = 20
        if case == 'formatting': expected = 2
        if case.startswith('cover'): expected = 80
        if case in ('empty', 'empty-markup', 'disabled', 'boundary-fit', 'boundary-next'): expected = 0
        check([w['text'] for w in terms] == [f'TERM{i:03}' for i in range(1, expected+1)], name + ': lost, duplicated or reordered footer contents')
        if case in ('short', 'example', 'empty', 'empty-markup', 'disabled', 'no-prices', 'no-totals', 'mixed-tax', 'leading-empty', 'styled-empty', 'formatting', 'short-paragraph-fit', 'boundary-fit', 'template-footer', 'document'):
            check(len(pages) == 1, name + ': unnecessary continuation page')
        if case in ('partial', 'totals-next', 'heading', 'short-paragraph', 'boundary-next'):
            check(len(pages) == 2, name + ': incorrect boundary pagination')
        if case == 'long': check(len(pages) >= 3, name + ': long footer did not continue')
        if borders:
            check(len(set(line['page'] for line in borders)) == 1, name + ': totals split')
            if not case.startswith('cover'):
                check(borders[0]['page'] == (2 if case in ('totals-next', 'boundary-next') else 1), name + ': totals moved unnecessarily')
                if case == 'document':
                    position_end = max(line['y1'] for line in fixture['lines'] if line['x1'] == 15 and line['x2'] == 195 and line['y1'] == line['y2']) + 1
                else:
                    position_end = 30 if borders[0]['page'] == 2 else fixture['inputY']
                check(abs(borders[0]['y1'] - position_end - 4) < .001, name + ': wrong leading totals gap')
        else:
            check(case in ('no-prices', 'no-totals', 'cover-no-totals'), name + ': missing totals')
        if case in ('short', 'example', 'leading-empty', 'mixed-tax', 'template-footer', 'document'):
            check(terms[0]['page'] == borders[-1]['page'] and abs(terms[0]['y'] - borders[-1]['y1'] - 4) < .01, name + ': footer gap is not 4 mm')
        if case in ('no-prices', 'no-totals'):
            check(abs(terms[0]['y'] - fixture['inputY'] - 4) < .01, name + ': wrong footer-only gap')
        if case == 'partial': check(terms[0]['page'] == 1 and terms[-1]['page'] == 2, name + ': footer did not use remaining page space')
        if case == 'short-paragraph': check({w['page'] for w in terms} == {2}, name + ': short paragraph split')
        if case == 'heading':
            heading = next(w for w in words if w['text'] == 'HEADING')
            check(heading['page'] == terms[0]['page'] == 2, name + ': orphan heading')
        if case == 'styled-empty': check(terms[0]['y'] - borders[-1]['y1'] >= 16, name + ': explicit spacer removed')
        if case == 'formatting':
            check(terms[1]['y'] - terms[0]['y'] >= 13, name + ': explicit paragraph margin lost')
            check('https://example.invalid/terms' in subprocess.check_output(['pdfinfo', '-url', str(pdf)], text=True), name + ': link lost')
        if case == 'mixed-tax':
            for amount in ('19,00', '7,00', '7,70', '100,00', '233,70'):
                check(sum(w['text'] == amount for w in words) == 1, name + ': mixed tax/prepayment/balance changed')
        if case.startswith('cover'):
            titles = {'terms': 'Verkaufsbedingungen' if fixture['locale'] == 'de_DE' else 'Terms of sale',
                      'offer': 'Verkaufsangebot' if fixture['locale'] == 'de_DE' else 'Sales quote',
                      'product': 'Produktbeschreibung' if fixture['locale'] == 'de_DE' else 'Product description',
                      'options': 'Optionale Ausstattung' if fixture['locale'] == 'de_DE' else 'Optional equipment',
                      'images': 'Bilder und Zeichnungen' if fixture['locale'] == 'de_DE' else 'Images and drawings'}
            actual = {'terms': (borders[0]['page'] if borders else terms[0]['page'], terms[-1]['page']),
                      'offer': (next(t['page'] for t in fixture['texts'] if t['text'] == 'SYN-1' and t['x'] in (25, 50, 53)), next(t['page'] for t in fixture['texts'] if t['text'] == 'SYN-2' and t['x'] in (25, 50, 53))),
                      'product': (next(w['page'] for w in words if w['text'] == 'PRODUCT'),)*2,
                      'options': (next(w['page'] for w in words if w['text'] == 'OPTIONAL'),)*2,
                      'images': (next(w['page'] for w in words if w['text'] == 'GALLERY'),)*2}
            for section, title in titles.items():
                row = next(t for t in fixture['texts'] if t['text'] == title and t['page'] == 1)
                page_range = next(t['text'] for t in fixture['texts'] if t['x'] == 80 and t['y'] == row['y'] and t['page'] == 1)
                first, last = actual[section]
                check(page_range == '(Seite '+str(first)+(('-'+str(last)) if first != last else '')+')', name + ': wrong TOC range for '+section)
        for index, page in enumerate(pages):
            page_words = [w for w in words if w['page'] == index+1]
            body = [w for w in page_words if 29.99 <= w['y'] < 272]
            check(bool(body), name + ': empty body page')
            check(all(w['bottom'] <= 269.01 for w in body), name + ': body crosses footer boundary')
            check(any(w['text'] == 'FIXED' and abs(w['y'] - 273) < .01 for w in page_words), name + ': fixed footer missing or displaced')
            check(any(t['text'].endswith(f'{index+1} / {len(pages)}') and t['y'] == 287 for t in fixture['texts']), name + ': incorrect page number')
    images = sorted(rendered.glob('page-*.png'), key=lambda p: int(p.stem.split('-')[-1]))
    check(len(images) == len(pages), name + ': not all pages rasterized')
    sheet = Image.new('RGB', (280 * min(3, len(images)), 420 * ((len(images)+2)//3)), 'white')
    for index, path in enumerate(images):
        with Image.open(path).convert('RGB') as page_image:
            if not measure:
                gap = page_image.crop((int(15/210*page_image.width), int(270/297*page_image.height), int(195/210*page_image.width), int(272.5/297*page_image.height)))
                check(ImageChops.difference(gap, Image.new('RGB', gap.size, 'white')).getbbox() is None, name + ': raster ink between body and fixed footer')
            page_image.thumbnail((270, 390))
            x, y = (index % 3)*280, (index // 3)*420
            sheet.paste(page_image, (x+5, y+22))
            ImageDraw.Draw(sheet).text((x+5, y+3), name+f' / {index+1}', fill='black')
    sheet.save(rendered / 'overview.png')
(folder / 'render-review.json').write_text(json.dumps({'checks': checks, 'variants': results}, indent=2)+'\n')
print(f'PASS: {checks} geometry/content/raster checks; {len(results)} PDFs, all pages rendered in {folder}')
