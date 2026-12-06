"""Compare synthetic PDF corpora; inspect content, fonts, images and rendered page bodies."""
import argparse
from collections import Counter
import hashlib
import json
from pathlib import Path
import re
import subprocess
import unicodedata
import xml.etree.ElementTree as ET

from PIL import Image, ImageChops, ImageStat

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument('--baseline', type=Path, required=True)
parser.add_argument('--candidate', type=Path, required=True)
parser.add_argument('--report', type=Path, required=True)
args = parser.parse_args()
for directory in [args.baseline, args.candidate]:
    if not re.fullmatch(r'/tmp/dewawi-positionset-review-[a-zA-Z0-9_-]+/(baseline|after)', str(directory)):
        parser.error('Only disposable synthetic review directories are accepted')
args.report.parent.mkdir(parents=True, exist_ok=True)
render_root = args.report.parent/(args.report.stem+'-pages')
render_root.mkdir(exist_ok=True)
checks = 0
failures = []


def check(value, message):
    global checks
    checks += 1
    if not value:
        failures.append(message)


def command(values):
    result = subprocess.run(values, capture_output=True, timeout=90)
    if result.returncode:
        raise RuntimeError('Failed: '+repr(values)+'\n'+result.stderr.decode(errors='replace'))
    return result.stdout


def compact(text):
    return re.sub(r'\s+', '', unicodedata.normalize('NFC', text))


def inspect(directory, variant, label):
    name = variant['name']
    path = directory/(name+'.pdf')
    original = path.read_bytes()
    digest = hashlib.sha256(original).hexdigest()
    info = command(['pdfinfo', str(path)]).decode()
    page_count = int(re.search(r'^Pages:\s+(\d+)', info, re.M)[1])
    text = command(['pdftotext', '-layout', str(path), '-']).decode()
    fonts = command(['pdffonts', str(path)]).decode()
    font_names = sorted(set(re.sub(r'^[A-Z]{6}\+', '', line.split()[0]) for line in fonts.splitlines()[2:] if line.strip()))
    image_list = command(['pdfimages', '-list', str(path)]).decode()
    image_count = len([line for line in image_list.splitlines()[2:] if line.strip()])
    validation = command(['gs', '-q', '-dNOPAUSE', '-dBATCH', '-sDEVICE=nullpage', str(path)]).decode()
    bbox = ET.fromstring(command(['pdftotext', '-bbox', str(path), '-']))
    geometry = []
    for page in bbox.iter('{http://www.w3.org/1999/xhtml}page'):
        width, height = float(page.attrib['width']), float(page.attrib['height'])
        outside = [word.text for word in page.iter('{http://www.w3.org/1999/xhtml}word') if float(word.attrib['xMin']) < -.5 or float(word.attrib['yMin']) < -.5 or float(word.attrib['xMax']) > width+.5 or float(word.attrib['yMax']) > height+.5]
        geometry.append({'width': width, 'height': height, 'outside_page': outside})
    output = render_root/label/name
    output.mkdir(parents=True, exist_ok=True)
    command(['pdftoppm', '-r', '72', '-png', str(path), str(output/'page')])
    pages = []
    for file in sorted(output.glob('page-*.png'), key=lambda p: int(p.stem.split('-')[-1])):
        with Image.open(file).convert('L') as bitmap:
            # The established manual header/footer lie outside this body rectangle.
            body = bitmap.crop((42, 114, bitmap.width-42, 738))
            ink = sum(body.histogram()[:245])
            pages.append({'file': str(file), 'body_ink_pixels': ink, 'width': bitmap.width, 'height': bitmap.height})
    check(path.read_bytes() == original, label+'/'+name+': inspection changed PDF bytes')
    check(original.startswith(b'%PDF-') and original.rstrip().endswith(b'%%EOF'), label+'/'+name+': incomplete PDF')
    check(page_count == len(pages) == len(geometry), label+'/'+name+': inconsistent page count')
    check(all(abs(page['width']-595.28) < 1 and abs(page['height']-841.89) < 1 for page in geometry), label+'/'+name+': not A4 portrait')
    check(not any(page['outside_page'] for page in geometry), label+'/'+name+': text outside page')
    check(image_count > 0, label+'/'+name+': logo/image missing')
    for position in variant['positions']:
        check(compact(position['sku']) in compact(text), label+'/'+name+': missing SKU '+position['sku'])
    if variant['prices']:
        for field, value in variant['document_totals'].items():
            # Mixed rates are printed as separate tax groups, not as their aggregate.
            if field == 'taxes':
                continue
            check(compact(str(value)) in compact(text), label+'/'+name+': missing stored '+field+' '+str(value))
    return {'sha256': digest, 'bytes': len(original), 'pages': page_count, 'text': text, 'fonts': font_names, 'font_listing': fonts, 'image_count': image_count, 'image_listing': image_list, 'geometry': geometry, 'validation_output': validation, 'rendered_pages': pages}


baseline_manifest = json.loads((args.baseline/'manifest.json').read_text())
candidate_manifest = json.loads((args.candidate/'manifest.json').read_text())
check(baseline_manifest == candidate_manifest, 'Synthetic payloads/calculation results changed between engines')
check(len(baseline_manifest['variants']) == 30, 'Expected complete 30-document corpus')
comparisons = []
for variant in baseline_manifest['variants']:
    name = variant['name']
    before = inspect(args.baseline, variant, 'baseline')
    after = inspect(args.candidate, variant, 'candidate')
    # Legacy descriptors may repeat a style, such as FreeSansBold,Bold, for the same face.
    check({font.split(',')[0] for font in before['fonts']} <= {font.split(',')[0] for font in after['fonts']}, name+': original font face lost or substituted')
    amounts = r'(?:[$€£]|CHF)\s*-?\d[\d.,]*|-?\d[\d.,]*\s*(?:[$€£]|CHF)'
    money_before = Counter(compact(value) for value in re.findall(amounts, before['text']))
    money_after = Counter(compact(value) for value in re.findall(amounts, after['text']))
    check(money_before == money_after, name+': rendered monetary values or their occurrence counts changed')
    empty_before = [i for i, page in enumerate(before['rendered_pages'], 1) if page['body_ink_pixels'] == 0]
    empty_after = [i for i, page in enumerate(after['rendered_pages'], 1) if page['body_ink_pixels'] == 0]
    check(not empty_after or len(empty_after) <= len(empty_before), name+': new empty body pages '+repr(empty_after))
    differences = []
    for index, (left, right) in enumerate(zip(before['rendered_pages'], after['rendered_pages']), 1):
        with Image.open(left['file']).convert('RGB') as a, Image.open(right['file']).convert('RGB') as b:
            if a.size != b.size:
                differences.append({'page': index, 'size_changed': True})
                continue
            difference = ImageChops.difference(a, b)
            differences.append({'page': index, 'mean_absolute_pixel_difference': round(sum(ImageStat.Stat(difference).mean)/3, 6)})
    words_before, words_after = Counter(before['text'].split()), Counter(after['text'].split())
    comparisons.append({'name': name, 'before': before, 'after': after, 'page_count_delta': after['pages']-before['pages'], 'empty_body_pages_before': empty_before, 'empty_body_pages_after': empty_after, 'pixel_differences': differences, 'removed_word_counts': dict(words_before-words_after), 'added_word_counts': dict(words_after-words_before)})
report = {'baseline': str(args.baseline), 'candidate': str(args.candidate), 'checks': checks, 'failures': failures, 'comparisons': comparisons, 'interpretation': 'Page-count and pixel differences require review; no automatic visual acceptance threshold. Empty page bodies, missing content/fonts, invalid/out-of-page output and changed financial payloads fail.'}
args.report.write_text(json.dumps(report, indent=2, ensure_ascii=False)+'\n')
print(('FAIL' if failures else 'PASS')+': '+str(checks)+' synthetic corpus checks; '+str(len(failures))+' failed; report '+str(args.report))
for failure in failures:
    print(failure)
raise SystemExit(bool(failures))
