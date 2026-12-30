"""Technical attributes in the product feed and the structured data of product pages (VM-92), through the real front controller.

Run with: python3 -B tests/site/product-properties-http.py (temporary MariaDB, loopback PHP server, synthetic data only).
Feed (g:product_detail) and JSON-LD (additionalProperty) carry only values the product page shows, at the level public
for the channel feed, with the check their origin requires and without contradiction; each operating point is its own
entry with the public wording of its condition and the unit. Values at a condition that is not released, of the levels
documents or internal, without a level, unchecked or changed since their check, contradicting, in a group without title
or of an internal group, and rows of another tenant never appear; no key, origin, source or condition parameter is
written. The feed reads the attributes of all items with the same number of queries, however many items it lists."""
import hashlib
import json
import re
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'shops'))
from site_fixture import Site, public  # noqa: E402

PNG = bytes.fromhex('89504e470d0a1a0a0000000d4948445200000001000000010806000000'
                    '1f15c4890000000d49444154789c6360000002000154a24f5d0000000049454e44ae426082')
HASHED = ['attrkey', 'instancekey', 'datatype', 'unitcode', 'title', 'value', 'description', 'uom', 'conditionid', 'sourcedatasetid', 'sourceclientid', 'sourceversionid', 'sourcepage']
# Markers of values that must not leave the page; the page itself still shows those marked "page".
HUGE = '9' * 400 + ' kW'
HIDDEN = {'MUNREL': False, 'MDOC': False, 'MLEGACY': True, 'MUNCHECKED': True, 'MCHANGED': True, 'MCONFA': True, 'MCONFB': True, 'MNOTITLE': False, 'MGROUPINT': False, 'MFOREIGN': False}
checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


def review_hash(row):
    """Items_Service_AttributeReview::hash()."""
    state = {field: (str(row[field]) if row.get(field) not in (None, '') else None) for field in HASHED}
    return hashlib.sha256(json.dumps(state, ensure_ascii=False, separators=(',', ':')).encode()).hexdigest()


def structured(page):
    blocks = [json.loads(b) for b in re.findall(r'<script type="application/ld\+json">(.*?)</script>', page, re.S)]
    return next((b for b in blocks if b.get('@type') == 'Product'), {})


def details(entry):
    return re.findall(r'<g:product_detail><g:section_name>(.*?)</g:section_name><g:attribute_name>(.*?)</g:attribute_name><g:attribute_value>(.*?)</g:attribute_value></g:product_detail>', entry)


site = Site()
try:
    image = site.work / 'm' / 'media' / 'images' / 'chiller.png'
    image.parent.mkdir(parents=True, exist_ok=True)
    image.write_bytes(PNG)
    checked = {'attrkey': 'voltage', 'datatype': 'number', 'unitcode': 'V', 'title': 'Spannung', 'value': '400', 'description': '400 V', 'uom': 'V'}
    site.sql(f"""
INSERT INTO shop (id, title, url, language, timezone, theme, analytics, contactenabled, catalogenabled, inquiryenabled, clientid, activated, indexable) VALUES
  (1, 'Fixture site', 'http://localhost:{site.port}', 'de_DE', 'Europe/Berlin', 'default', '', 1, 1, 0, 1, 1, 1);
INSERT INTO page (id, shopid, parentid, type, title, content, ordering, clientid, activated) VALUES (1, 1, 0, 'home', 'Start', '<p>Start</p>', 1, 1, 1);
INSERT INTO category (id, parentid, shopid, title, type, clientid, activated) VALUES (11, 0, 1, 'Chillers', 'shop', 1, 1);
INSERT INTO slug (shopid, parentid, module, controller, entityid, slug, clientid, deleted) VALUES
  (1, 0, 'shops', 'category', 11, 'chillers', 1, 0), (1, 0, 'shops', 'item', 21, 'chiller-5', 1, 0), (1, 0, 'shops', 'item', 22, 'chiller-9', 1, 0),
  (1, 0, 'shops', 'item', 25, 'chiller-old', 1, 0), (1, 0, 'shops', 'item', 23, 'chiller-12', 1, 0);
INSERT INTO item (id, catid, shopid, shopcatid, title, sku, price, currency, taxid, shopenabled, lifecycle, archivepublic, clientid) VALUES
  (21, 0, 1, 11, 'Chiller 5 kW', 'CH-5', 1000, 'EUR', 1, 1, 'active', 0, 1), (22, 0, 1, 11, 'Chiller 9 kW', 'CH-9', 1000, 'EUR', 1, 1, 'active', 0, 1),
  (25, 0, 1, 11, 'Chiller alt', 'CH-OLD', 1000, 'EUR', 1, 1, 'archived', 1, 1), (23, 0, 1, 11, 'Chiller 12 kW', 'CH-12', 1000, 'EUR', 1, 1, 'active', 0, 1);
INSERT INTO media (parentid, module, controller, type, title, url, ordering, clientid) VALUES
  (21, 'items', 'item', 'image', '', 'chiller.png', 1, 1), (22, 'items', 'item', 'image', '', 'chiller.png', 1, 1), (23, 'items', 'item', 'image', '', 'chiller.png', 1, 1);
-- Two released operating points of one attribute, a condition that is not released, and two keys of one measurement point.
INSERT INTO itematrcondition (id, clientid, conditionkey, revision, supersedesid, kind, title, basis, parameters_json, created, createdby, deleted, published) VALUES
  (1, 1, 'a7w35', 1, NULL, 'heat_pump', 'A7/W35', 'EN 14511', '{{"air": "7", "water": "35"}}', NOW(), 1, 0, 1),
  (2, 1, 'a2w35', 1, NULL, 'heat_pump', 'A2/W35', NULL, '{{"air": "2", "water": "35"}}', NOW(), 1, 0, 1),
  (3, 1, 'secret', 1, NULL, 'sound_pressure', 'Intern 3 m', NULL, '{{"distance": "3"}}', NOW(), 1, 0, 0),
  (4, 1, 'sp1', 1, NULL, 'sound_pressure', 'In 1 m', NULL, '{{"distance": "1"}}', NOW(), 1, 0, 1),
  (5, 1, 'sp1b', 1, NULL, 'sound_pressure', 'Abstand 1 m', NULL, '{{"distance": "1"}}', NOW(), 1, 0, 1);
INSERT INTO itematrset (id, parentid, title, visibility, ordering, clientid) VALUES
  (61, 21, 'Technik', 'public', 1, 1), (62, 21, '', 'public', 2, 1), (63, 21, 'Intern', 'internal', 3, 1), (64, 25, 'Technik', 'public', 1, 1),
  (65, 21, 'Fremd', 'public', 4, 2), (66, 22, 'Technik', 'public', 1, 1), (67, 21, 'Allgemein', NULL, 5, 1);
INSERT INTO itematr (parentid, itemid, atrsetid, title, value, description, attrkey, datatype, unitcode, uom, conditionid, visibility, origin, ordering, clientid) VALUES
  (21, 21, 61, 'Heizleistung', '9.1', '9,1 kW', 'heating_capacity', 'number', 'kW', 'kW', 1, 'public', 'manual', 1, 1),
  (21, 21, 61, 'Heizleistung', '7.5', '7,5 kW', 'heating_capacity', 'number', 'kW', 'kW', 2, 'public', NULL, 2, 1),
  (21, 21, 61, 'Schalldruck', '40', '40 dB(A) MUNREL', 'sound_pressure', 'number', 'dBA', 'dB(A)', 3, 'public', 'manual', 3, 1),
  (21, 21, 61, 'Gewicht MDOC', '120', '120 kg', 'weight', 'number', 'kg', 'kg', NULL, 'documents', 'manual', 4, 1),
  -- A value without a level in a group without one: the website shows it as before, the feed only explicit levels.
  (21, 21, 67, 'Farbe', NULL, 'MLEGACY blau', NULL, NULL, NULL, NULL, NULL, NULL, NULL, 5, 1),
  (21, 21, 61, 'Kältemittel', NULL, 'R290 MUNCHECKED', 'refrigerant', 'text', NULL, NULL, NULL, 'public', 'import', 6, 1),
  (21, 21, 61, 'Leistungsaufnahme', '2.1', '2,1 kW MCHANGED', 'power_input', 'number', 'kW', 'kW', NULL, 'public', 'document', 7, 1),
  (21, 21, 61, 'Schallpegel', '45', '45 dB(A) MCONFA', 'sound_level', 'number', 'dBA', 'dB(A)', 4, 'public', 'manual', 8, 1),
  (21, 21, 61, 'Schallpegel', '47', '47 dB(A) MCONFB', 'sound_level', 'number', 'dBA', 'dB(A)', 5, 'public', 'manual', 9, 1),
  (21, 21, 61, 'Bauform', 'compact', 'Kompakt', 'design', 'enum', NULL, NULL, NULL, 'public', 'manual', 10, 1),
  (21, 21, 61, 'Kälteleistung', '12', 'ca. 12 bis 14 kW', 'cooling_capacity', 'number', 'kW', 'kW', NULL, 'public', 'manual', 11, 1),
  (21, 21, 62, 'Ohne Gruppe', NULL, 'MNOTITLE', NULL, NULL, NULL, NULL, NULL, 'public', 'manual', 12, 1),
  (21, 21, 63, 'Intern', NULL, 'MGROUPINT', NULL, NULL, NULL, NULL, NULL, 'public', 'manual', 13, 1),
  (21, 21, 65, 'Fremd', NULL, 'MFOREIGN', NULL, NULL, NULL, NULL, NULL, 'public', 'manual', 14, 2),
  (21, 21, 61, 'Fremd', NULL, 'MFOREIGN', NULL, NULL, NULL, NULL, NULL, 'public', 'manual', 15, 2),
  (25, 25, 64, 'Heizleistung', '9.1', '9,1 kW', 'heating_capacity', 'number', 'kW', 'kW', 1, 'public', 'manual', 1, 1),
  -- Another item's value at the same point is no contradiction of the first item's values.
  (22, 22, 66, 'Schallpegel', '50', '50 dB(A)', 'sound_level', 'number', 'dBA', 'dB(A)', 4, 'public', 'manual', 1, 1),
  -- A stored number beyond float range stays text in the structured data, so the page still renders.
  (22, 22, 66, 'Kapazität', '1e999', '{HUGE}', 'capacity', 'number', 'kW', 'kW', NULL, 'public', 'manual', 2, 1);
INSERT INTO itematr (parentid, itemid, atrsetid, title, value, description, attrkey, datatype, unitcode, uom, visibility, origin, reviewed, reviewedby, reviewhash, ordering, clientid) VALUES
  (21, 21, 61, 'Spannung', '400', '400 V', 'voltage', 'number', 'V', 'V', 'public', 'document', NOW(), 1, '{review_hash(checked)}', 16, 1);
UPDATE itematr SET reviewed = NOW(), reviewedby = 1, reviewhash = '{'0' * 64}' WHERE description = '2,1 kW MCHANGED';
""")

    # The product page shows what it showed before: also legacy, unchecked, changed and contradicting values.
    status, page = public(site, '/chiller-5')
    check(status == 200, f'Product page answered {status}: {site.errors()[:5]}')
    for marker, shown in HIDDEN.items():
        check((marker in page) == shown, f'Product page {"lost" if shown else "shows"} {marker}')
    product = structured(page)
    expected = [
        {'@type': 'PropertyValue', 'name': 'Heizleistung', 'value': 9.1, 'unitText': 'kW', 'unitCode': 'KWT', 'measurementTechnique': 'A7/W35 (EN 14511)'},
        {'@type': 'PropertyValue', 'name': 'Heizleistung', 'value': 7.5, 'unitText': 'kW', 'unitCode': 'KWT', 'measurementTechnique': 'A2/W35'},
        {'@type': 'PropertyValue', 'name': 'Bauform', 'value': 'Kompakt'},
        {'@type': 'PropertyValue', 'name': 'Kälteleistung', 'value': 'ca. 12 bis 14 kW', 'unitText': 'kW'},
        {'@type': 'PropertyValue', 'name': 'Spannung', 'value': 400, 'unitText': 'V', 'unitCode': 'VLT'},
    ]
    check(product.get('additionalProperty') == expected, 'Structured data properties wrong: %s' % json.dumps(product.get('additionalProperty'), ensure_ascii=False))
    ld = json.dumps(product, ensure_ascii=False)
    for marker in HIDDEN:
        check(marker not in ld, f'Structured data carries {marker}')
    for internal in ['heating_capacity', 'a7w35', 'heat_pump', '"air"', 'manual', 'document', 'Intern 3 m']:
        check(internal not in ld, f'Structured data carries the internal {internal}')

    # The value of another item at the same point is no contradiction (grouped per item); an item without technical values
    # has no properties; the archive page carries those of its page too.
    check(structured(public(site, '/chiller-9')[1]).get('additionalProperty') == [{'@type': 'PropertyValue', 'name': 'Schallpegel', 'value': '50 dB(A)', 'unitText': 'dB(A)', 'measurementTechnique': 'In 1 m'},
                                                                             {'@type': 'PropertyValue', 'name': 'Kapazität', 'value': HUGE, 'unitText': 'kW'}],
          'Value of a second item at the same point taken as contradiction: %s' % structured(public(site, '/chiller-9')[1]).get('additionalProperty'))
    product = structured(public(site, '/chiller-12')[1])
    check(product.get('name') and 'additionalProperty' not in product, 'Item without values got properties: %s' % product)
    status, page = public(site, '/chiller-old')
    check(status == 200 and structured(page).get('additionalProperty') == [expected[0]], 'Archive page properties wrong: %s %s' % (status, structured(page)))

    # The feed: one product detail per value, the condition in the name, the display text as value.
    status, feed = public(site, '/products-de.xml')
    entry = next((e for e in re.findall(r'<item>.*?</item>', feed, re.S) if '<g:id>CH-5</g:id>' in e), '')
    check(status == 200 and details(entry) == [
        ('Technik', 'Heizleistung (A7/W35 (EN 14511))', '9,1 kW'), ('Technik', 'Heizleistung (A2/W35)', '7,5 kW'), ('Technik', 'Bauform', 'Kompakt'),
        ('Technik', 'Kälteleistung', 'ca. 12 bis 14 kW'), ('Technik', 'Spannung', '400 V')], 'Feed product details wrong: %s' % details(entry))
    item = lambda sku: next((e for e in re.findall(r'<item>.*?</item>', feed, re.S) if '<g:id>%s</g:id>' % sku in e), '')
    check(details(item('CH-9')) == [('Technik', 'Schallpegel (In 1 m)', '50 dB(A)'), ('Technik', 'Kapazität', HUGE)] and not details(item('CH-12')), 'Product details of other items wrong: %s %s' % (details(item('CH-9')), details(item('CH-12'))))
    for marker in list(HIDDEN) + ['heating_capacity', 'a7w35', 'heat_pump', 'Intern 3 m']:
        check(marker not in feed, f'Feed carries {marker}')

    # Withdrawing a release takes the operating point out of page, structured data and feed at once.
    site.sql('UPDATE itematrcondition SET published = 0 WHERE id = 2')
    check('A2/W35' not in public(site, '/chiller-5')[1] and 'A2/W35' not in public(site, '/products-de.xml')[1], 'Withdrawn condition still published')
    site.sql('UPDATE itematrcondition SET published = 1 WHERE id = 2')

    # The feed reads attributes, groups and conditions with the same queries for 2 items as for 42.
    def attribute_queries():
        site.sql("SET GLOBAL log_output = 'TABLE'; TRUNCATE mysql.general_log; SET GLOBAL general_log = 1;")
        status, body = public(site, '/products-de.xml')
        site.sql('SET GLOBAL general_log = 0;')
        count = int(site.value("SELECT COUNT(*) FROM mysql.general_log WHERE command_type = 'Query' AND argument LIKE '%itematr%'"))
        return status, body, count
    status, _, few = attribute_queries()
    rows = ', '.join(f"({i}, 0, 1, 11, 'Chiller {i}', 'CH-{i}', 1000, 'EUR', 1, 1, 1)" for i in range(100, 140))
    site.sql(f"INSERT INTO item (id, catid, shopid, shopcatid, title, sku, price, currency, taxid, shopenabled, clientid) VALUES {rows};"
             + "INSERT INTO slug (shopid, parentid, module, controller, entityid, slug, clientid, deleted) VALUES " + ', '.join(f"(1, 0, 'shops', 'item', {i}, 'chiller-{i}', 1, 0)" for i in range(100, 140)) + ';'
             + "INSERT INTO media (parentid, module, controller, type, title, url, ordering, clientid) VALUES " + ', '.join(f"({i}, 'items', 'item', 'image', '', 'chiller.png', 1, 1)" for i in range(100, 140)) + ';'
             + "INSERT INTO itematrset (id, parentid, title, visibility, ordering, clientid) VALUES " + ', '.join(f"({i + 1000}, {i}, 'Technik', 'public', 1, 1)" for i in range(100, 140)) + ';'
             + "INSERT INTO itematr (parentid, itemid, atrsetid, title, value, description, attrkey, datatype, unitcode, uom, conditionid, visibility, origin, ordering, clientid) VALUES "
             + ', '.join(f"({i}, {i}, {i + 1000}, 'Heizleistung', '{i}', '{i} kW', 'heating_capacity', 'number', 'kW', 'kW', 1, 'public', 'manual', 1, 1)" for i in range(100, 140)) + ';')
    status, feed, many = attribute_queries()
    check(status == 200 and feed.count('<g:product_detail>') == 7 + 40, 'Feed of 42 items lost product details: %d' % feed.count('<g:product_detail>'))
    check(few == many and few > 0, f'Feed reads attributes per item: {few} queries for 2 items, {many} for 42')

    check(not site.errors(), 'PHP errors: ' + '\n'.join(site.errors()[:5]))
    print(f'PASS: product-properties-http, {checks} checks')
finally:
    site.close()
