"""Rasterize the synthetic project PDFs and verify their Calculate-derived contents."""
from pathlib import Path
from PIL import Image, ImageDraw
import json
import re
import subprocess
import sys
import xml.etree.ElementTree as ET

folder = Path(sys.argv[1]).resolve()
if not str(folder).startswith('/tmp/dewawi-positionset-review-'):
    raise SystemExit('Only disposable project review directories are accepted')
manifest = json.loads((folder / 'manifest.json').read_text())
checks = 0
results = []

def check(condition, message):
    global checks
    if not condition:
        raise AssertionError(message)
    checks += 1

for variant in manifest['variants']:
    name = variant['name']
    pdf = folder / (name + '.pdf')
    rendered = folder / name
    rendered.mkdir(exist_ok=True)
    subprocess.run(['pdftoppm', '-png', '-r', '100', str(pdf), str(rendered / 'page')], check=True, stdout=subprocess.DEVNULL, stderr=subprocess.PIPE)
    text = subprocess.check_output(['pdftotext', '-layout', str(pdf), '-'], text=True)
    clean = ' '.join(text.split())
    xml = subprocess.check_output(['pdftotext', '-bbox-layout', str(pdf), '-'])
    tree = ET.fromstring(xml)
    ns = {'p': 'http://www.w3.org/1999/xhtml'}
    pages = tree.findall('.//p:page', ns)
    page_lines = [[' '.join(w.text or '' for w in line.findall('p:word', ns)) for line in page.findall('.//p:line', ns)] for page in pages]
    images = sorted(rendered.glob('page-*.png'), key=lambda p: int(p.stem.split('-')[-1]))
    check(len(images) == len(pages) and len(images) > 1, name + ': not all pages were rasterized')
    check(not re.search(r'DOCUMENTS_[A-Z_]+', clean), name + ': unresolved document header labels')
    for position in variant['positions']:
        check(position['sku'] in clean, name + ': omitted position SKU ' + position['sku'])
    summary = 'Titelzusammenstellung' if variant['locale'] == 'de_DE' else 'Group summary'
    subtotal = 'Zwischensumme netto' if variant['locale'] == 'de_DE' else 'Subtotal (net)'
    if variant['prices'] and variant['grouped']:
        check(clean.count(summary) == 1, name + ': wrong summary count')
        check(clean.count(subtotal) == 4, name + ': wrong group subtotal count')
        for group in variant['groups'].values():
            check(' '.join(group['subtotal'].split()) in clean, name + ': group amount differs from Calculate')
    if not variant['prices']:
        check('€' not in clean and 'EUR' not in clean and summary not in clean and subtotal not in clean, name + ': no-price document reveals amounts')
    if not variant['grouped']:
        check(summary not in clean and subtotal not in clean, name + ': ungrouped layout gained group content')
    if variant['prices'] and 'document_totals' in variant:
        check(clean.count(' '.join(variant['document_totals']['total'].split())) == 1, name + ': duplicated/missing final total box')
    width, height = 280, 420
    sheet = Image.new('RGB', (3 * width, ((len(images) + 2) // 3) * height), 'white')
    draw = ImageDraw.Draw(sheet)
    for index, path in enumerate(images):
        page = Image.open(path).convert('RGB')
        page.thumbnail((width - 12, height - 24))
        x, y = (index % 3) * width, (index // 3) * height
        sheet.paste(page, (x + 6, y + 20))
        draw.text((x + 8, y + 4), name + ' / ' + str(index + 1), fill='black')
    sheet.save(rendered / 'overview.png')
    groups = []
    for index, lines in enumerate(page_lines):
        if any('Titel 0' in line or 'Title 0' in line or summary in line for line in lines):
            groups.append(index + 1)
    results.append({'name': name, 'pages': len(images), 'group_and_summary_pages': groups})
    if len(sys.argv) > 2 and not variant['grouped']:
        baseline = Path(sys.argv[2]).resolve() / name
        baseline_pages = sorted(baseline.glob('page-*.png'), key=lambda p: int(p.stem.split('-')[-1]))
        check(len(images) == len(baseline_pages), name + ': ungrouped page count differs from the old renderer')
        for current, previous in zip(images, baseline_pages):
            with Image.open(current) as a, Image.open(previous) as b:
                check(a.size == b.size and a.tobytes() == b.tobytes(), name + ': ungrouped raster changed on ' + current.name)
    print('PASS: ' + name + ' / ' + str(len(images)) + ' rasterized pages; amounts and position presence match the synthetic Calculate input')
(folder / 'render-review.json').write_text(json.dumps({'checks': checks, 'variants': results}, indent=2))
print('PASS: ' + str(checks) + ' PDF content/raster checks; inspect the saved page PNGs and overview sheets visually')
