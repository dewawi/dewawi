"""Technical filters and the product comparison of a website category (PD-02 B-P6) through the real front controller.

Run with: python3 -B tests/site/product-facets-http.py (temporary MariaDB, loopback PHP server, synthetic data only).
Only values of public attributes count whose key the template allows for filtering or comparing, with the key's data
type, a canonical number in a unit that converts to the key's unit, and a public condition of the kind the key requires
(PIM-132 K4). Values under a condition are their own filter and row, labelled with the condition's public wording; the
same wording for different operating points counts as none. Other public values are "not comparable", internal values and
internal condition data never appear, also not in a field name. Only public items of the website take part; without
definitions the category page stays as it was."""
import re
import sys
import urllib.parse
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'shops'))
from site_fixture import Site, public  # noqa: E402

checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


def text(html):
    return re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', html))


def listed(body):
    match = re.search(r'<section id="category".*?</section>', body, re.S)
    return sorted(re.findall(r'SKU: (CH-\w+)', text(match.group(0)))) if match else []


def page(query):
    return public(site, '/chillers' + ('?' + urllib.parse.urlencode(query, doseq=True) if query else ''))


site = Site()
try:
    site.sql(f"""
INSERT INTO shop (id, title, url, language, timezone, theme, analytics, contactenabled, catalogenabled, inquiryenabled, clientid, activated, indexable) VALUES
  (1, 'Fixture site', 'http://localhost:{site.port}', 'en_US', 'Europe/Berlin', 'default', '', 1, 1, 0, 1, 1, 1),
  (3, 'Foreign site', 'http://foreign.test', 'en_US', 'Europe/Berlin', 'default', '', 1, 1, 0, 2, 1, 1);
INSERT INTO page (id, shopid, parentid, type, title, content, ordering, clientid, activated) VALUES (1, 1, 0, 'home', 'Start', '<p>Start</p>', 1, 1, 1);
INSERT INTO category (id, parentid, shopid, title, type, clientid, activated) VALUES (11, 0, 1, 'Chillers', 'shop', 1, 1);
INSERT INTO slug (shopid, parentid, module, controller, entityid, slug, clientid, deleted) VALUES (1, 0, 'shops', 'category', 11, 'chillers', 1, 0);
INSERT INTO item (id, catid, shopid, shopcatid, title, sku, price, currency, taxid, shopenabled, lifecycle, archivepublic, clientid) VALUES
  (21, 0, 1, 11, 'Chiller 5', 'CH-5', 100, 'EUR', 1, 1, 'active', 0, 1),
  (22, 0, 1, 11, 'Chiller 9', 'CH-9', 100, 'EUR', 1, 1, 'active', 0, 1),
  (23, 0, 1, 11, 'Chiller comma', 'CH-COMMA', 100, 'EUR', 1, 1, 'active', 0, 1),
  (24, 0, 1, 11, 'Chiller internal', 'CH-INT', 100, 'EUR', 1, 1, 'active', 0, 1),
  (25, 0, 1, 11, 'Chiller text', 'CH-TEXT', 100, 'EUR', 1, 1, 'active', 0, 1),
  (26, 0, 1, 11, 'Chiller archived', 'CH-OLD', 100, 'EUR', 1, 1, 'archived', 0, 1),
  (40, 0, 3, 11, 'Foreign chiller', 'CH-FOREIGN', 100, 'EUR', 1, 1, 'active', 0, 2);
INSERT INTO itematrcondition (id, clientid, conditionkey, revision, kind, title, basis, parameters_json, created, createdby, deleted, published) VALUES
  (1, 1, 'COND-KEY-1M', 1, 'sound_pressure', '1 m, free field', 'EN ISO 3744', '{{"distance": "PARAM-SECRET"}}', NOW(), 1, 0, 1),
  (2, 1, 'COND-KEY-10M', 1, 'sound_pressure', '10 m, free field', '', '{{}}', NOW(), 1, 0, 1),
  (3, 1, 'COND-KEY-PW', 1, 'sound_power', 'EN 12102', '', '{{}}', NOW(), 1, 0, 1),
  (4, 1, 'COND-KEY-1M', 2, 'sound_pressure', '1 m, free field', 'EN ISO 3745', '{{}}', NOW(), 1, 0, 1),
  (5, 1, 'COND-KEY-DEL', 1, 'sound_pressure', 'Deleted condition', '', '{{}}', NOW(), 1, 1, 1),
  (6, 2, 'COND-KEY-FOREIGN', 1, 'sound_pressure', 'Foreign condition', '', '{{}}', NOW(), 1, 0, 1);
INSERT INTO itematr (parentid, itemid, atrsetid, title, value, description, attrkey, datatype, unitcode, conditionid, visibility, clientid) VALUES
  (21, 21, 0, 'Cooling capacity', '5', '5 kW', 'cooling_capacity', 'number', 'kW', NULL, NULL, 1),
  (21, 21, 0, 'Refrigerant', 'R290', 'R290', 'refrigerant', 'enum', NULL, NULL, 'public', 1),
  (21, 21, 0, 'Inverter', '1', 'yes', 'inverter', 'boolean', NULL, NULL, NULL, 1),
  (21, 21, 0, 'Sound pressure', '45', '45 dB(A)', 'sound_pressure', 'number', 'dBA', 1, NULL, 1),
  (21, 21, 0, 'Internal code', 'X1-SECRET', 'X1-SECRET', 'internal_code', 'enum', NULL, NULL, 'internal', 1),
  (22, 22, 0, 'Cooling capacity', '9000', '9000 W', 'cooling_capacity', 'number', 'W', NULL, NULL, 1),
  (22, 22, 0, 'Refrigerant', 'R32', 'R32', 'refrigerant', 'enum', NULL, NULL, NULL, 1),
  (22, 22, 0, 'Inverter', '0', 'no', 'inverter', 'boolean', NULL, NULL, NULL, 1),
  (22, 22, 0, 'Sound pressure', '50', '50 dB(A)', 'sound_pressure', 'number', 'dBA', 2, NULL, 1),
  (22, 22, 0, 'Sound power', '60', '60 dB(A)', 'sound_power', 'number', 'dBA', 3, NULL, 1),
  (23, 23, 0, 'Cooling capacity', '9,5', '9,5 kW', 'cooling_capacity', 'number', 'kW', NULL, NULL, 1),
  (23, 23, 0, 'Refrigerant', 'R290', 'R290', 'refrigerant', 'enum', NULL, NULL, NULL, 1),
  (23, 23, 0, 'Sound pressure', '40', '40 dB(A)', 'sound_pressure', 'number', 'dBA', NULL, NULL, 1),
  (23, 23, 0, 'Sound power', '65', '65 dB(A)', 'sound_power', 'number', 'dBA', 3, NULL, 1),
  (21, 21, 0, 'Sound power', '70', '70 dB(A)', 'sound_power', 'number', 'dBA', NULL, NULL, 1),
  (24, 24, 0, 'Cooling capacity', '12', '12 kW', 'cooling_capacity', 'number', 'kW', NULL, 'internal', 1),
  (25, 25, 0, 'Cooling capacity', '7', '7 kW', 'cooling_capacity', 'text', 'kW', NULL, NULL, 1),
  (25, 25, 0, 'Sound pressure', '48', '48 dB(A)', 'sound_pressure', 'number', 'dBA', 4, NULL, 1),
  (25, 25, 0, 'Refrigerant', 'R1234', 'R1234', 'refrigerant', 'enum', NULL, NULL, NULL, 1),
  (26, 26, 0, 'Cooling capacity', '100', '100 kW', 'cooling_capacity', 'number', 'kW', NULL, NULL, 1),
  (40, 40, 0, 'Cooling capacity', '1', '1 kW', 'cooling_capacity', 'number', 'kW', NULL, NULL, 2);
INSERT INTO itematr (parentid, itemid, atrsetid, title, value, description, attrkey, instancekey, datatype, unitcode, conditionid, visibility, clientid) VALUES
  (25, 25, 0, 'Sound pressure', '30', '30 dB(A)', 'sound_pressure', 'removed', 'number', 'dBA', 5, NULL, 1);
""")
    everything = ['CH-5', 'CH-9', 'CH-COMMA', 'CH-INT', 'CH-TEXT']

    # Without template lines the page stays as it was: no filters, no comparison, every public item listed.
    status, body = page({})
    check(status == 200 and listed(body) == everything, f'Category without definitions changed: {status} {listed(body)}')
    check('dw-product-filters' not in body and 'dw-compare' not in body and 'product-facets.css' not in body, 'Filters shown without definitions')

    # Template lines of the items' technical group; the archived item shares it, the foreign one has none.
    site.sql("""
INSERT INTO category (id, parentid, shopid, title, type, clientid, activated) VALUES (50, 0, 0, 'Chillers technical', 'technical', 1, 1);
UPDATE item SET techgroupid = 50 WHERE id BETWEEN 21 AND 26;
INSERT INTO itematrtemplate (id, clientid, categoryid, title, created, createdby) VALUES (1, 1, 50, 'Chillers', NOW(), 1);
INSERT INTO itematrtemplateline (clientid, templateid, attrkey, settitle, title, datatype, unitcode, filterable, comparable, conditionkind, allowed_json, ordering, created, createdby) VALUES
  (1, 1, 'cooling_capacity', 'Performance', 'Cooling capacity', 'number', 'kW', 1, 1, NULL, NULL, 1, NOW(), 1),
  (1, 1, 'refrigerant', 'Performance', 'Refrigerant', 'enum', NULL, 1, 1, NULL, '{"R290": "R290 (propane)", "R32": "R32"}', 2, NOW(), 1),
  (1, 1, 'inverter', 'Performance', 'Inverter', 'boolean', NULL, 1, 0, NULL, NULL, 3, NOW(), 1),
  (1, 1, 'sound_pressure', 'Sound', 'Sound pressure', 'number', 'dBA', 0, 1, NULL, NULL, 4, NOW(), 1),
  (1, 1, 'sound_power', 'Sound', 'Sound power', 'number', 'dBA', 1, 1, 'sound_power', NULL, 7, NOW(), 1),
  (1, 1, 'internal_code', 'Other', 'Internal code', 'enum', NULL, 1, 1, NULL, NULL, 5, NOW(), 1),
  (1, 1, 'noise_class', 'Other', 'Noise class', 'enum', NULL, 0, 0, NULL, NULL, 6, NOW(), 1);
""")
    site.sql("SET GLOBAL general_log_file = '%s'; SET GLOBAL log_output = 'FILE'; SET GLOBAL general_log = 1;" % (site.work / 'general.log'))
    status, body = page({})
    site.sql('SET GLOBAL general_log = 0;')
    filters = re.search(r'<details class="dw-product-filters.*?</details>', body, re.S)
    check(status == 200 and filters and listed(body) == everything, 'Filters missing or list changed by them')
    form = filters.group(0)
    # The range covers public values of public items in the key's unit (9000 W is 9 kW); internal values, archived and
    # foreign items and values that do not count (comma, text type) never set it.
    check('placeholder="5"' in form and 'placeholder="9"' in form, 'Range of the cooling capacity wrong')
    for value in ['placeholder="12"', 'placeholder="100"', 'placeholder="1"', '9,5', 'placeholder="7"']:
        check(value not in form, f'Range includes a value that does not count: {value}')
    # An enum offers its allowed codes under their labels; a code the template does not allow (R1234) is no option.
    check('R290 (propane) (2)' in text(form) and 'R32 (1)' in text(form) and 'R1234' not in form and 'value="R290"' in form and 'yes (1)' in text(form), 'Options of enum or boolean wrong')
    check('Sound pressure' not in form and 'X1-SECRET' not in body and 'Internal code' not in body, 'Comparison-only or internal key offered as filter')
    # A key under a condition filters by the condition's public wording; its field name carries a hash of that wording,
    # never the condition's id or key. A value of another kind (70 without a condition) never sets the range.
    power = re.findall(r'name="f\[(sound_power@[0-9a-f]{12})\]\[min\]"', form)
    check(len(power) == 1 and 'Sound power' in text(form) and 'EN 12102' in text(form) and 'placeholder="60"' in form and 'placeholder="65"' in form and 'placeholder="70"' not in form, f'Filter under a condition wrong: {power}')
    check(not re.search(r'name="f\[[^"]*@(?![0-9a-f]{12}\])', body) and 'COND-KEY' not in body and 'PARAM-SECRET' not in body, 'Filter name carries internal condition data')
    check(' open' not in form.split('>')[0], 'Filters open without an active filter')
    log = (site.work / 'general.log').read_text(errors='replace').splitlines()
    queries = [line for line in log if 'FROM itematr a' in line]
    check(len(queries) == 1, f'Category read the facet values with {len(queries)} queries')
    queries = [line for line in log if 'FROM itematrcondition WHERE' in line]
    check(len(queries) == 1 and 'conditionkey' not in queries[0], f'Conditions not read once through the public reader: {queries}')

    # Filters: numbers compare exactly in the key's unit, missing values never match, invalid or unknown inputs are ignored.
    for query, expected in [({'f[cooling_capacity][min]': '6'}, ['CH-9']), ({'f[cooling_capacity][max]': '5'}, ['CH-5']),
                            ({'f[cooling_capacity][min]': '5', 'f[cooling_capacity][max]': '9'}, ['CH-5', 'CH-9']),
                            ({'f[cooling_capacity][min]': '4,5'}, ['CH-5', 'CH-9']), ({'f[refrigerant][]': 'R290'}, ['CH-5', 'CH-COMMA']),
                            ({'f[refrigerant][]': ['R290', 'R32']}, ['CH-5', 'CH-9', 'CH-COMMA']), ({'f[inverter]': '1'}, ['CH-5']),
                            ({'f[refrigerant][]': 'R290', 'f[inverter]': '1'}, ['CH-5']), ({'f[cooling_capacity][min]': 'abc'}, everything),
                            ({'f[cooling_capacity][min]': '1e3'}, everything), ({'f[refrigerant][]': 'R1234'}, everything),
                            ({'f[internal_code][]': 'X1-SECRET'}, everything), ({'f[sound_pressure][min]': '1'}, everything),
                            ({f'f[{power[0]}][min]': '61'}, ['CH-COMMA']), ({f'f[{power[0]}][max]': '60'}, ['CH-9']),
                            ({'f[sound_power][min]': '61'}, everything), ({'f[sound_power@3][min]': '61'}, everything),
                            ({'f[unknown]': '1'}, everything), ({'f': 'x'}, everything), ({'f[refrigerant]': 'R290'}, everything)]:
        status, body = page(query)
        check(status == 200 and listed(body) == expected, f'Filter {query} listed {listed(body)} instead of {expected}')
    status, body = page({'f[cooling_capacity][min]': '6'})
    check(re.search(r'<details class="dw-product-filters[^>]*\bopen', body) and 'value="6"' in body and 'Reset filters' in body, 'Active filter not shown as such')
    check('Products in this category: 1' in text(body), 'Count does not follow the filter')
    status, body = page({'f[cooling_capacity][min]': '50'})
    check(status == 200 and listed(body) == [] and 'No product meets all chosen properties.' in body and 'Reset filters' in body, 'Empty filter result not explained')

    # The wording of a condition in the site's language (VM-93): the label follows the translation, the filter keeps its
    # field name (the hash of the main wording), so a link stays valid; a text of another language is never shown.
    site.sql("""INSERT INTO itematrconditiontext (clientid, conditionid, language, title, basis, created, createdby) VALUES
  (1, 3, 'en_US', 'EN 12102 TRX', 'Lab', NOW(), 1), (1, 3, 'fr_FR', 'EN 12102 FRX', NULL, NOW(), 1);""")
    status, body = page({})
    form = re.search(r'<details class="dw-product-filters.*?</details>', body, re.S).group(0)
    check(re.findall(r'name="f\[(sound_power@[0-9a-f]{12})\]\[min\]"', form) == power and 'EN 12102 TRX (Lab)' in text(form) and 'FRX' not in body, 'Filter under a translated condition wrong')
    status, body = page({f'f[{power[0]}][min]': '61'})
    check(status == 200 and listed(body) == ['CH-COMMA'], 'Filter link of a translated condition no longer filters: %s' % listed(body))
    status, body = page({'compare[]': ['22', '23']})
    table = re.search(r'<section id="comparison".*?</section>', body, re.S)
    check(status == 200 and table and 'Sound power dB(A) EN 12102 TRX (Lab)' in re.sub(r'\s+', ' ', text(table.group(0))), 'Translated condition not filtered or compared under its wording')
    site.sql('DELETE FROM itematrconditiontext')

    # Comparison: up to four public items of the category side by side; values under a condition are their own row, named
    # with its public wording; a public value that does not count is "not comparable"; internal values and keys never appear.
    status, body = page({'compare[]': ['21', '22', '23', '25']})
    table = re.search(r'<section id="comparison".*?</section>', body, re.S)
    check(status == 200 and table, 'Comparison missing')
    rows = {re.sub(r'\s+', ' ', text(row.group(1))).strip(): [text(cell).strip() for cell in re.findall(r'<td>(.*?)</td>', row.group(2), re.S)]
            for row in re.finditer(r'<tr>\s*<th scope="row">(.*?)</th>(.*?)</tr>', table.group(0), re.S)}
    check(rows.get('Cooling capacity kW') == ['5', '9', 'not comparable', 'not comparable'], f'Cooling capacity row wrong: {rows}')
    check(rows.get('Refrigerant') == ['R290 (propane)', 'R32', 'R290 (propane)', 'not comparable'], f'Refrigerant row wrong: {rows}')
    # A revision with another basis is another wording and its own row; a value under a removed condition is not public
    # (E-5), so only the item's released values count (30 is hidden, 48 stays); a value of another kind than the key
    # requires (70 without a condition) does not count.
    check(rows.get('Sound pressure dB(A)') == ['–', '–', '40', '–'], f'Sound pressure row wrong: {rows}')
    check(rows.get('Sound pressure dB(A) 1 m, free field (EN ISO 3744)') == ['45', '–', '–', '–'], f'Sound pressure at 1 m wrong: {rows}')
    check(rows.get('Sound pressure dB(A) 10 m, free field') == ['–', '50', '–', '–'], f'Sound pressure at 10 m wrong: {rows}')
    check(rows.get('Sound pressure dB(A) 1 m, free field (EN ISO 3745)') == ['–', '–', '–', '48'], f'Revision with another basis wrong: {rows}')
    check(rows.get('Sound power dB(A) EN 12102') == ['not comparable', '60', '65', '–'], f'Sound power row wrong: {rows}')
    check(len([row for row in rows if row.startswith('Sound')]) == 5 and 'Inverter' not in rows and 'X1-SECRET' not in body, f'Filter-only or internal key compared: {rows}')
    # Only the public wording of a condition is shown: never its key, revision or parameters, nor a removed or foreign one.
    for secret in ['Deleted condition', 'Foreign condition', 'COND-KEY', 'PARAM-SECRET', '>30<']:
        check(secret not in table.group(0) if secret.startswith('>') else secret not in body, f'Condition data shown: {secret}')
    heads = re.findall(r'<th scope="col">(.*?)</th>', table.group(0), re.S)
    check([text(head).strip() for head in heads[1:]] == ['Chiller 5', 'Chiller 9', 'Chiller comma', 'Chiller text'], f'Compared items or their order wrong: {heads}')
    check(len(re.findall(r'name="compare\[\]" value="(21|22|23|25)" checked', body)) == 4, 'Compared items not ticked in the list')
    status, body = page({'compare[]': ['21', '22', '23', '24', '25']})
    check(len(re.findall(r'<th scope="col">', re.search(r'<section id="comparison".*?</section>', body, re.S).group(0))) == 5, 'More than four items compared')
    # Archived, foreign and unknown items are never compared; one item left is no comparison.
    for compare in [['21', '26'], ['21', '40'], ['21', '999'], ['21', 'x'], ['21']]:
        status, body = page({'compare[]': compare})
        check(status == 200 and 'id="comparison"' not in body, f'Comparison of {compare} shown')
    status, body = page({'compare': '21'})
    check(status == 200 and 'id="comparison"' not in body, 'Scalar compare parameter compared')
    # Filters stay with the comparison form; the comparison keeps the filtered list.
    status, body = page({'f[refrigerant][]': 'R290', 'compare[]': ['21', '23']})
    compare_form = re.search(r'<form id="dw-compare".*?</form>', body, re.S).group(0)
    check('name="f[refrigerant][]" value="R290"' in compare_form and listed(body) == ['CH-5', 'CH-COMMA'] and 'id="comparison"' in body, 'Filters lost by the comparison')

    # The same wording for another operating point (here another revision with the same title and basis) is ambiguous:
    # neither of its values is compared or offered as a filter.
    site.sql("""
INSERT INTO itematrcondition (id, clientid, conditionkey, revision, kind, title, basis, parameters_json, created, createdby, deleted, published) VALUES
  (7, 1, 'COND-KEY-1M', 3, 'sound_pressure', '1 m, free field', 'EN ISO 3744', '{"distance": "1"}', NOW(), 1, 0, 1);
INSERT INTO itematr (parentid, itemid, atrsetid, title, value, description, attrkey, instancekey, datatype, unitcode, conditionid, visibility, clientid) VALUES
  (22, 22, 0, 'Sound pressure', '46', '46 dB(A)', 'sound_pressure', 'second', 'number', 'dBA', 7, NULL, 1);
""")
    status, body = page({'compare[]': ['21', '22', '23', '25']})
    table = re.search(r'<section id="comparison".*?</section>', body, re.S).group(0)
    rows = {re.sub(r'\s+', ' ', text(row.group(1))).strip(): [text(cell).strip() for cell in re.findall(r'<td>(.*?)</td>', row.group(2), re.S)]
            for row in re.finditer(r'<tr>\s*<th scope="row">(.*?)</th>(.*?)</tr>', table, re.S)}
    check(status == 200 and 'EN ISO 3744' not in table and '>45<' not in table and '>46<' not in table, f'Ambiguous wording compared: {rows}')
    check(rows.get('Sound pressure dB(A)') == ['not comparable', 'not comparable', '40', '–'], f'Ambiguous values not marked: {rows}')

    # Template lines per operating point (PIM-132 E-6): a line of the key for one condition with the same properties keeps
    # the key and its label from the general line; a line that differs (here in the required condition kind) drops it.
    def compared():
        status, body = page({'compare[]': ['21', '22', '23', '25']})
        table = re.search(r'<section id="comparison".*?</section>', body, re.S)
        return status, {re.sub(r'\s+', ' ', text(row.group(1))).strip(): [text(cell).strip() for cell in re.findall(r'<td>(.*?)</td>', row.group(2), re.S)]
                        for row in re.finditer(r'<tr>\s*<th scope="row">(.*?)</th>(.*?)</tr>', table.group(0) if table else '', re.S)}
    before = compared()[1]
    site.sql("""INSERT INTO itematrtemplateline (clientid, templateid, attrkey, conditionkey, settitle, title, datatype, unitcode, filterable, comparable, conditionkind, allowed_json, ordering, created, createdby) VALUES
  (1, 1, 'sound_pressure', 'COND-KEY-10M', 'Sound', 'Sound pressure at 10 m', 'number', 'dBA', 1, 1, NULL, NULL, 8, NOW(), 1);""")
    status, rows = compared()
    check(status == 200 and rows == before and 'Sound pressure dB(A) 10 m, free field' in rows, f'A matching line of one condition changed the key: {rows}')
    site.sql("UPDATE itematrtemplateline SET conditionkind = 'sound_pressure' WHERE conditionkey = 'COND-KEY-10M'")
    status, rows = compared()
    check(status == 200 and not any(row.startswith('Sound pressure') for row in rows) and rows.get('Sound power dB(A) EN 12102'), f'Lines of one key with different condition kinds kept the key: {rows}')

    check(not site.errors(), 'PHP errors: ' + '\n'.join(site.errors()))
    print(f'PASS: product-facets-http, {checks} checks')
finally:
    site.close()
