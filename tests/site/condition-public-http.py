"""Public wording of reference conditions on website pages (PIM-132 K4), through the real front controller.

Run with: python3 -B tests/site/condition-public-http.py (temporary MariaDB, loopback PHP server, synthetic data only).
A public value stated under a condition shows the condition's public wording (title, basis in brackets) next to it on
the product page, the archive page, the category list and in the technical filters and comparison, escaped. A value
under a condition that is not released (internal, removed, an internal revision of a released key; the database lets a
value name only a condition of its own tenant) is hidden on every public output (E-5 variant A): product page, archive,
list, search, filters, comparison, feed and structured data; a group left without any value is no heading and no search
text, and a withdrawn release takes effect on the next request. Every internal field of the conditions and of the hidden values carries a unique marker; none of
them appears anywhere in a public output, neither as text nor in an attribute or a field name, also not on the foreign
tenant's site."""
import re
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'shops'))
from site_fixture import Site, public  # noqa: E402

checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


# Unique markers in every internal field of conditions and values; numbers are unlikely in a page by chance.
# The hidden side: an internal condition (key, title, basis, parameters) and the values, row titles and the group stated
# only under it, under a removed condition and under another tenant's released condition.
HIDDEN = ['MHKEY-c41a', 'MHTITLE-c41a', 'MHBASIS-c41a', 'MHPARAM-c41a', 'MHVALUE-c41a', 'MHGROUP-c41a', 'MHROWTITLE-c41a',
          'MHROWDESC-c41a', 'MHSUP-c41a', 'MHDEL-c41a', '7719', '3391']
MARKERS = ['MKEY-c41a', 'MPARAM-c41a', 'MINST-c41a', 'MORIGIN-c41a', 'MDSKEY-c41a', 'MSRC-c41a', 'MDELETED-c41a',
           'MSUPERSEDED-c41a', 'MINTERNAL-c41a', '913707', '731907', '48271', '61130', 'f00dbabe'] + HIDDEN
WORDING = 'At 1 m &lt;b&gt;free&lt;/b&gt; field (EN ISO 3744)'
FOREIGN = 'Foreign wording at 3 m'


PNG = bytes.fromhex('89504e470d0a1a0a0000000d4948445200000001000000010806000000'
                    '1f15c4890000000d49444154789c6360000002000154a24f5d0000000049454e44ae426082')


def leaks(body):
    return [marker for marker in MARKERS if marker in body]


def results(body):
    return re.findall(r'<article class="dw-search-result[^"]*">.*?<h2><a [^>]*>([^<]*)</a></h2>', body, re.S)


site = Site()
try:
    image = site.work / 'm' / 'media' / 'images' / 'chiller.png'
    image.parent.mkdir(parents=True, exist_ok=True)
    image.write_bytes(PNG)
    site.sql(f"""
INSERT INTO client (id, company, activated, deleted) VALUES (2, 'Foreign tenant', 1, 0);
INSERT INTO shop (id, title, url, language, timezone, theme, analytics, contactenabled, catalogenabled, inquiryenabled, clientid, activated, indexable) VALUES
  (1, 'Fixture site', 'http://localhost:{site.port}', 'en_US', 'Europe/Berlin', 'default', '', 1, 1, 0, 1, 1, 1),
  (3, 'Foreign site', 'http://foreign.test', 'en_US', 'Europe/Berlin', 'default', '', 1, 1, 0, 2, 1, 1);
INSERT INTO page (id, shopid, parentid, type, title, content, ordering, clientid, activated) VALUES
  (1, 1, 0, 'home', 'Start', '<p>Start</p>', 1, 1, 1), (2, 3, 0, 'home', 'Start', '<p>Start</p>', 1, 2, 1);
INSERT INTO category (id, parentid, shopid, title, type, clientid, activated) VALUES
  (11, 0, 1, 'Chillers', 'shop', 1, 1), (12, 0, 3, 'Foreign chillers', 'shop', 2, 1);
INSERT INTO slug (shopid, parentid, module, controller, entityid, slug, clientid, deleted) VALUES
  (1, 0, 'shops', 'category', 11, 'chillers', 1, 0), (1, 11, 'shops', 'item', 21, 'chiller-21', 1, 0),
  (1, 11, 'shops', 'item', 22, 'chiller-22', 1, 0), (1, 11, 'shops', 'item', 41, 'archive-41', 1, 0),
  (3, 0, 'shops', 'category', 12, 'foreign', 2, 0), (3, 12, 'shops', 'item', 40, 'foreign-40', 2, 0);
INSERT INTO item (id, catid, shopid, shopcatid, title, sku, price, currency, taxid, shopenabled, lifecycle, discontinuedate, archivepublic, clientid) VALUES
  (21, 0, 1, 11, 'Chiller 5', 'CH-5', 100, 'EUR', 1, 1, 'active', NULL, 0, 1),
  (22, 0, 1, 11, 'Chiller 9', 'CH-9', 100, 'EUR', 1, 1, 'active', NULL, 0, 1),
  (41, 0, 1, 11, 'Chiller old', 'CH-OLD', 100, 'EUR', 1, 1, 'discontinued', '2020-03-31', 1, 1),
  (40, 0, 3, 12, 'Foreign chiller', 'CH-FOREIGN', 100, 'EUR', 1, 1, 'active', NULL, 0, 2);
INSERT INTO technicaldataset (id, clientid, dataset_key, revision, dataset_type, schema_version, source_json, payload_json, payload_sha256, status, created, createdby) VALUES
  (9, 1, 'MDSKEY-c41a', 1, 'compressor', 1, '{{"source": "MSRC-c41a"}}', '{{}}', REPEAT('a', 64), 'approved', NOW(), 731907);
INSERT INTO media (parentid, module, controller, type, title, url, ordering, clientid) VALUES (21, 'items', 'item', 'image', '', 'chiller.png', 1, 1);
-- Released: revision 913707 of MKEY and the foreign tenant's condition (on its own site); not released: the superseded
-- revision of the same key, the internal condition 6, and the removed condition 3 although it was released.
INSERT INTO itematrcondition (id, clientid, conditionkey, revision, supersedesid, kind, title, basis, parameters_json, created, createdby, deleted, published) VALUES
  (1, 1, 'MKEY-c41a', 913706, NULL, 'sound_pressure', 'MSUPERSEDED-c41a', NULL, '{{}}', NOW(), 731907, 0, 0),
  (2, 1, 'MKEY-c41a', 913707, 1, 'sound_pressure', 'At 1 m <b>free</b> field', 'EN ISO 3744', '{{"load": "MPARAM-c41a", "distance": "1"}}', NOW(), 731907, 0, 1),
  (3, 1, 'MKEY-c41a-del', 1, NULL, 'sound_pressure', 'MDELETED-c41a', NULL, '{{}}', NOW(), 731907, 1, 1),
  (4, 2, 'MKEY-c41a-foreign', 1, NULL, 'sound_pressure', '{FOREIGN}', 'EN ISO 3745', '{{}}', NOW(), 731907, 0, 1),
  (6, 1, 'MHKEY-c41a', 1, NULL, 'sound_pressure', 'MHTITLE-c41a', 'MHBASIS-c41a', '{{"distance": "MHPARAM-c41a"}}', NOW(), 731907, 0, 0);
INSERT INTO itematrset (id, parentid, title, ordering, clientid) VALUES
  (61, 21, 'Sound', 1, 1), (62, 22, 'Sound', 1, 1), (63, 41, 'Sound', 1, 1), (64, 40, 'Sound', 1, 2), (65, 21, 'MHGROUP-c41a', 2, 1);
INSERT INTO itematr (parentid, itemid, atrsetid, title, value, description, attrkey, instancekey, datatype, unitcode, conditionid, sourcedatasetid, origin, sourcepage, reviewed, reviewedby, reviewhash, createdby, visibility, clientid) VALUES
  (21, 21, 61, 'Sound pressure', '45', '45 dB(A)', 'sound_pressure', 'MINST-c41a', 'number', 'dBA', 2, 9, 'MORIGIN-c41a', 48271, NOW(), 61130, REPEAT('f00dbabe', 8), 731907, NULL, 1),
  (21, 21, 61, 'Internal level', '99', 'MINTERNAL-c41a', 'internal_level', NULL, 'number', 'dBA', 2, NULL, NULL, NULL, NULL, NULL, NULL, 0, 'internal', 1),
  (22, 22, 62, 'Sound pressure', '50', '50 dB(A)', 'sound_pressure', NULL, 'number', 'dBA', 3, NULL, NULL, NULL, NULL, NULL, NULL, 0, NULL, 1),
  (41, 41, 63, 'Sound pressure', '47', '47 dB(A)', 'sound_pressure', NULL, 'number', 'dBA', 2, 9, 'MORIGIN-c41a', 48271, NOW(), 61130, REPEAT('f00dbabe', 8), 731907, NULL, 1),
  (40, 40, 64, 'Sound pressure', '52', '52 dB(A)', 'sound_pressure', NULL, 'number', 'dBA', 4, NULL, NULL, NULL, NULL, NULL, NULL, 0, NULL, 2),
  (21, 21, 61, 'Sound pressure', '7719', '7719 MHVALUE-c41a', 'sound_pressure', NULL, 'number', 'dBA', 6, NULL, NULL, NULL, NULL, NULL, NULL, 0, NULL, 1),
  (21, 21, 61, 'Sound pressure', '3391', 'MHSUP-c41a', 'sound_pressure', 'old', 'number', 'dBA', 1, NULL, NULL, NULL, NULL, NULL, NULL, 0, NULL, 1),
  (21, 21, 65, 'MHROWTITLE-c41a', '3391', 'MHROWDESC-c41a', 'hidden_level', NULL, 'number', 'dBA', 6, NULL, NULL, NULL, NULL, NULL, NULL, 0, NULL, 1);
""")
    pages = {}
    # The product page shows the value with the public wording of its condition, escaped, exactly once.
    status, body = pages['product'] = public(site, '/chillers/chiller-21')
    check(status == 200 and '45 dB(A)' in body, f'Product page missing: {status}')
    check(body.count(WORDING) == 1 and '<b>free</b>' not in body, f'Condition wording not shown once and escaped on the product page: {body.count(WORDING)}')
    check(re.search(r'45 dB\(A\)\s*<span class="dw-attribute-condition">' + re.escape(WORDING) + '</span>', body), 'Wording not next to its value')
    # Of the several points of one attribute only the released one is shown; a group stated only under an internal condition
    # is no heading.
    check(body.count('dw-attribute-condition') == 1 and 'MHGROUP' not in body and len(re.findall(r'<div class="dw-attribute-set">', body)) == 1, 'Hidden value or empty group on the product page')
    # Values under a removed and under another tenant's condition are hidden, and their group with them.
    status, body = pages['removed'] = public(site, '/chillers/chiller-22')
    check(status == 200 and '50 dB(A)' not in body and 'id="attributes"' not in body and 'dw-attribute-set' not in body, 'Value under a removed or foreign condition or an empty group shown')
    # The archive page shows the wording like the product page.
    status, body = pages['archive'] = public(site, '/chillers/archive-41')
    check(status == 200 and '47 dB(A)' in body and body.count(WORDING) == 1, f'Archive page without the wording: {status}')
    # The category list shows the wording in the item's attribute tab.
    status, body = pages['list'] = public(site, '/chillers')
    check(status == 200 and body.count(WORDING) == 1, f'Category list without the wording: {status} {body.count(WORDING)}')
    # The foreign tenant's site shows its own condition only; the fixture site never shows it.
    status, body = pages['foreign'] = public(site, '/foreign/foreign-40', host='foreign.test')
    check(status == 200 and body.count(FOREIGN + ' (EN ISO 3745)') == 1 and WORDING not in body, f'Foreign site shows a wrong wording: {status} {body.count(FOREIGN)} {re.findall(r"<title>(.*?)</title>", body)} {re.findall(r"dw-attribute-condition[^<]*<", body)}')
    check(all(FOREIGN not in page[1] for name, page in pages.items() if name != 'foreign'), 'Foreign wording on the fixture site')

    # Search reads the row titles, descriptions and group headings: those stated only under a hidden value find nothing.
    status, body = pages['search'] = public(site, '/search?q=sound')
    check(status == 200 and 'Chiller 5' in results(body), f'Public group not searchable: {status} {results(body)}')
    check('Chiller 9' not in results(body), f'Group left without any shown value found by the search: {results(body)}')
    for term in ['MHROWTITLE', 'MHROWDESC', 'MHGROUP', 'MHVALUE', 'MHSUP']:
        status, body = pages['search ' + term] = public(site, '/search?q=' + term)
        check(status == 200 and not results(body), f'Hidden text found by the search for {term}: {results(body)}')
    # The feed and the structured data carry no attribute values; the item is listed, nothing hidden is.
    status, body = pages['feed'] = public(site, '/products-de.xml')
    check(status == 200 and '<g:id>CH-5</g:id>' in body, f'Feed without the item: {status} {body[:300]}')
    check(re.search(r'<script type="application/ld\+json">.*?"Product".*?</script>', pages['product'][1], re.S), 'Product page without structured data')

    # A withdrawn release takes effect on the next request: the value and its wording go, and with them the group.
    site.sql('UPDATE itematrcondition SET published = 0 WHERE id = 2')
    status, body = pages['withdrawn'] = public(site, '/chillers/chiller-21')
    check(status == 200 and '45 dB(A)' not in body and WORDING not in body and '>Sound<' not in body, 'Withdrawn release still shown')
    site.sql('UPDATE itematrcondition SET published = 1 WHERE id = 2')

    # Filters and comparison carry the wording in labels and a hash of it in field names, nothing internal; another
    # condition with the same wording and the same operating point is the same row.
    site.sql("""
INSERT INTO category (id, parentid, shopid, title, type, clientid, activated) VALUES (50, 0, 0, 'Chillers technical', 'technical', 1, 1);
UPDATE item SET techgroupid = 50 WHERE id IN (21, 22, 41);
INSERT INTO itematrtemplate (id, clientid, categoryid, title, created, createdby) VALUES (1, 1, 50, 'Chillers', NOW(), 1);
INSERT INTO itematrtemplateline (clientid, templateid, attrkey, settitle, title, datatype, unitcode, filterable, comparable, conditionkind, allowed_json, ordering, created, createdby) VALUES
  (1, 1, 'sound_pressure', 'Sound', 'Sound pressure', 'number', 'dBA', 1, 1, 'sound_pressure', NULL, 1, NOW(), 1),
  (1, 1, 'internal_level', 'Sound', 'Internal level', 'number', 'dBA', 1, 1, NULL, NULL, 2, NOW(), 1);
INSERT INTO itematrcondition (id, clientid, conditionkey, revision, supersedesid, kind, title, basis, parameters_json, created, createdby, deleted, published) VALUES
  (5, 1, 'MKEY-c41a-2', 913707, NULL, 'sound_pressure', 'At 1 m <b>free</b> field', 'EN ISO 3744', '{"load": "MPARAM-c41a", "distance": "1"}', NOW(), 731907, 0, 1);
UPDATE itematr SET conditionid = 5 WHERE parentid = 22 AND attrkey = 'sound_pressure';
""")
    status, body = pages['compare'] = public(site, '/chillers?compare[]=21&compare[]=22')
    table = re.search(r'<section id="comparison".*?</section>', body, re.S)
    check(status == 200 and table and table.group(0).count(WORDING) == 1 and re.search(r'>45<.*?>50<', table.group(0), re.S), f'Comparison without one row of the wording: {status}')
    names = re.findall(r'name="([^"]*)"', body)
    check(not [name for name in names if '@' in name and not re.fullmatch(r'f\[sound_pressure@[0-9a-f]{12}\](\[(min|max)\])?', name)], f'Field name carries internal data: {names}')

    for name, (status, body) in pages.items():
        check(not leaks(body), f'Internal data on the {name} page: {leaks(body)}')
        check('MDELETED' not in body and 'MSUPERSEDED' not in body, f'Removed or superseded condition on the {name} page')
    check(not site.errors(), 'PHP errors: ' + '\n'.join(site.errors()))
    print(f'PASS: condition-public-http, {checks} checks')
finally:
    site.close()
