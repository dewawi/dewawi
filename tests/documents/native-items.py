"""Validate real item/catalog views using synthetic PDFs and independent PDF tools."""
from pathlib import Path
import json
import re
import subprocess
import sys
import unicodedata
import xml.etree.ElementTree as ET

output = Path(sys.argv[1])
root = Path(__file__).resolve().parents[2]
subprocess.run(['php', str(Path(__file__).with_suffix('.php')), str(output)], check=True)
checks = 0
results = []

def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)

def compact(value):
    return re.sub(r'\s+', '', unicodedata.normalize('NFC', value))

for row in json.loads((output/'manifest.json').read_text()):
    pdf = output/row['file']
    subprocess.run(['gs','-q','-dNOPAUSE','-dBATCH','-sDEVICE=nullpage',str(pdf)], check=True, capture_output=True)
    data = pdf.read_bytes()
    check(data.startswith(b'%PDF-') and data.rstrip().endswith(b'%%EOF'), 'Incomplete item PDF')
    text = subprocess.check_output(['pdftotext','-layout',str(pdf),'-'], text=True)
    links = subprocess.check_output(['pdfinfo','-url',str(pdf)],text=True)
    check('https://example.invalid/' in links,row['file']+': logo hyperlink lost')
    semantic = subprocess.check_output(['pdftotext','-raw',str(pdf),'-'],text=True)
    for token in row['tokens']:
        check(compact(token) in compact(semantic), row['file']+': missing '+token)
    if '-catalog-' in row['file']:
        for i in range(1,58):
            check('ITEM-'+str(i) in compact(text), 'Catalog lost an SKU')
        for i in range(2,58):
            check(str(i)+'.1234EUR' in compact(text), 'Catalog changed a stored price')
    else:
        for i in range(1,46):
            check('ATTRIBUTE-'+str(i) in compact(text), 'Item lost an attribute')
    listing = subprocess.check_output(['pdfimages','-list',str(pdf)], text=True)
    images = len(re.findall(r'^\s*\d+\s+\d+\s+image\b',listing,re.M))
    check(images >= row['images'], row['file']+': missing images')
    bbox = ET.fromstring(subprocess.check_output(['pdftotext','-bbox',str(pdf),'-']))
    pages = list(bbox.iter('{http://www.w3.org/1999/xhtml}page'))
    check(len(pages) >= 2, 'Multipage fixture did not render')
    overlap = []
    for number,page in enumerate(pages,1):
        width,height = float(page.attrib['width']),float(page.attrib['height'])
        words = list(page.iter('{http://www.w3.org/1999/xhtml}word'))
        check(abs(width-595.28)<1 and abs(height-841.89)<1,'Wrong item PDF geometry')
        rectangles = []
        for word in words:
            box = tuple(float(word.attrib[key]) for key in ['xMin','yMin','xMax','yMax'])
            check(box[0]>=-.5 and box[1]>=-.5 and box[2]<=width+.5 and box[3]<=height+.5, row['file']+': clipped '+str(word.text))
            rectangles.append((box,word.text))
        rectangles.sort(key=lambda item:item[0][1])
        for i,(left,label) in enumerate(rectangles):
            area = max(0,left[2]-left[0])*max(0,left[3]-left[1])
            for right,other in rectangles[i+1:]:
                if right[1]>=left[3]: break
                intersection = max(0,min(left[2],right[2])-max(left[0],right[0]))*max(0,min(left[3],right[3])-max(left[1],right[1]))
                if area>0 and intersection/area>.2:
                    overlap.append([number,label,other])
    check(not overlap,row['file']+': overlapping text '+repr(overlap[:10]))
    results.append({'file':row['file'],'pages':len(pages),'bytes':len(data),'images':images,'overlaps':overlap})
(output/'review.json').write_text(json.dumps({'checks':checks,'results':results},indent=2)+'\n')
print(f'PASS: {checks} independent native item/catalog content, price, image, page geometry and overlap checks')
