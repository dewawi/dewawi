"""Technical filters and the product comparison of a website category (PD-02 B-P6) through the real front controller.

Run with: python3 -B tests/site/product-facets-http.py (temporary MariaDB, loopback PHP server, synthetic data only).
Only values of public attributes count whose key the template allows for filtering or comparing, with the key's data
type, a canonical number in a unit that converts to the key's unit, and no reference condition: a value under a
condition and a key that requires one never count, and a value at a condition that is not public is not shown at all.
Other public values are "not comparable", internal values and conditions never appear. Only
public items of the website take part; without definitions the category page stays as it was."""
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
INSERT INTO itematrcondition (id, clientid, conditionkey, revision, kind, title, basis, parameters_json, created, createdby, deleted) VALUES
  (1, 1, 'COND-KEY-1M', 1, 'sound_pressure', '1 m, free field', 'EN ISO 3744', '{{"distance": "PARAM-SECRET"}}', NOW(), 1, 0),
  (2, 1, 'COND-KEY-10M', 1, 'sound_pressure', '10 m, free field', '', '{{}}', NOW(), 1, 0),
  (3, 1, 'COND-KEY-PW', 1, 'sound_power', 'EN 12102', '', '{{}}', NOW(), 1, 0),
  (4, 1, 'COND-KEY-1M', 2, 'sound_pressure', '1 m, free field', 'EN ISO 3745', '{{}}', NOW(), 1, 0),
  (5, 1, 'COND-KEY-DEL', 1, 'sound_pressure', 'Deleted condition', '', '{{}}', NOW(), 1, 1),
  (6, 2, 'COND-KEY-FOREIGN', 1, 'sound_pressure', 'Foreign condition', '', '{{}}', NOW(), 1, 0);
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
    check('Sound pressure' not in form and 'Sound power' not in form and 'X1-SECRET' not in body and 'Internal code' not in body, 'Comparison-only, condition or internal key offered as filter')
    check(' open' not in form.split('>')[0], 'Filters open without an active filter')
    queries = [line for line in (site.work / 'general.log').read_text(errors='replace').splitlines() if 'FROM itematr a' in line]
    check(len(queries) == 1, f'Category read the facet values with {len(queries)} queries')

    # Filters: numbers compare exactly in the key's unit, missing values never match, invalid or unknown inputs are ignored.
    for query, expected in [({'f[cooling_capacity][min]': '6'}, ['CH-9']), ({'f[cooling_capacity][max]': '5'}, ['CH-5']),
                            ({'f[cooling_capacity][min]': '5', 'f[cooling_capacity][max]': '9'}, ['CH-5', 'CH-9']),
                            ({'f[cooling_capacity][min]': '4,5'}, ['CH-5', 'CH-9']), ({'f[refrigerant][]': 'R290'}, ['CH-5', 'CH-COMMA']),
                            ({'f[refrigerant][]': ['R290', 'R32']}, ['CH-5', 'CH-9', 'CH-COMMA']), ({'f[inverter]': '1'}, ['CH-5']),
                            ({'f[refrigerant][]': 'R290', 'f[inverter]': '1'}, ['CH-5']), ({'f[cooling_capacity][min]': 'abc'}, everything),
                            ({'f[cooling_capacity][min]': '1e3'}, everything), ({'f[refrigerant][]': 'R1234'}, everything),
                            ({'f[internal_code][]': 'X1-SECRET'}, everything), ({'f[sound_pressure][min]': '1'}, everything),
                            ({'f[unknown]': '1'}, everything), ({'f': 'x'}, everything), ({'f[refrigerant]': 'R290'}, everything)]:
        status, body = page(query)
        check(status == 200 and listed(body) == expected, f'Filter {query} listed {listed(body)} instead of {expected}')
    status, body = page({'f[cooling_capacity][min]': '6'})
    check(re.search(r'<details class="dw-product-filters[^>]*\bopen', body) and 'value="6"' in body and 'Reset filters' in body, 'Active filter not shown as such')
    check('Products in this category: 1' in text(body), 'Count does not follow the filter')
    status, body = page({'f[cooling_capacity][min]': '50'})
    check(status == 200 and listed(body) == [] and 'No product meets all chosen properties.' in body and 'Reset filters' in body, 'Empty filter result not explained')

    # Comparison: up to four public items of the category side by side; a public value that does not count is "not
    # comparable", also every value under a public condition; internal values and keys never appear.
    status, body = page({'compare[]': ['21', '22', '23', '25']})
    table = re.search(r'<section id="comparison".*?</section>', body, re.S)
    check(status == 200 and table, 'Comparison missing')
    rows = {re.sub(r'\s+', ' ', text(row.group(1))).strip(): [text(cell).strip() for cell in re.findall(r'<td>(.*?)</td>', row.group(2), re.S)]
            for row in re.finditer(r'<tr>\s*<th scope="row">(.*?)</th>(.*?)</tr>', table.group(0), re.S)}
    check(rows.get('Cooling capacity kW') == ['5', '9', 'not comparable', 'not comparable'], f'Cooling capacity row wrong: {rows}')
    check(rows.get('Refrigerant') == ['R290 (propane)', 'R32', 'R290 (propane)', 'not comparable'], f'Refrigerant row wrong: {rows}')
    # A value at a reference condition that is not public is no public value at all (PIM-132 E-5): no cell names it.
    check(rows.get('Sound pressure dB(A)') == ['–', '–', '40', '–'], f'Sound pressure row wrong: {rows}')
    check('Sound power' not in body and 'Inverter' not in rows and 'X1-SECRET' not in body, f'Condition key, filter-only or internal key compared: {rows}')
    # No condition reaches the website: neither title, basis, key nor parameters, nor a value stated under one.
    for secret in ['free field', 'EN ISO', 'EN 12102', 'Deleted condition', 'Foreign condition', 'COND-KEY', 'PARAM-SECRET', '>45<', '>48<', '>50<', '>30<']:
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

    # Released conditions (PIM-132 E-5): values at different points never stand side by side in one comparison row or
    # count as one filter value; a removed condition stays hidden even when marked public.
    site.sql('UPDATE itematrcondition SET published = 1 WHERE id IN (1, 2, 4, 5, 6);')
    status, body = page({'compare[]': ['21', '22', '23', '25']})
    table = re.search(r'<section id="comparison".*?</section>', body, re.S)
    cells = re.findall(r'<td>(.*?)</td>', table.group(0), re.S) if table else []
    check(status == 200 and table and not {'45', '48', '50', '30'} & {text(cell).strip() for cell in cells}, f'Values at different points compared: {cells}')
    status, body = page({})
    check('Sound pressure' not in (re.search(r'<details class="dw-product-filters.*?</details>', body, re.S) or re.search('', '')).group(0), 'Values at points offered as one filter')
    site.sql('UPDATE itematrcondition SET published = 0;')

    check(not site.errors(), 'PHP errors: ' + '\n'.join(site.errors()))
    print(f'PASS: product-facets-http, {checks} checks')
finally:
    site.close()
