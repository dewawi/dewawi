"""Item attributes at reference conditions in customer documents (PIM-132 E-5 for documents, user order 29.12. item 3).

Run with: python3 -B tests/documents/condition-documents-http.py (temporary MariaDB, Apache and PHP, synthetic data only).
A document that is not issued (quote, purchase order) and the item data sheet print a value at a reference
condition only while that revision of the condition is released, with its public wording after the value (in the data
sheet after the title). Values at internal, superseded or removed conditions are not printed, and neither is a group left
without values; values without a condition and the levels of attributes and groups keep their rule. The positions of
such a document name how many values are not printed and link to the conditions, also in the browser at 390 and 1280
px; the PDF never carries that hint. An issued quote keeps its archived original: its download and preview stay
byte-identical to the archive after the release changes, and its positions carry no hint, while a draft follows the
change at once. A shop quote reads the same groups through the site's models, and the payload of processes (which has
no PDF route of its own) the tenant's. A document in another language prints the condition's wording in that language
where it is translated, field by field (VM-93), and so are the titles of attributes and groups (VM-187); an issued English
quote keeps its archived original when a translation is added later, and the data sheet stays in the main language. Every value that must not be printed carries a unique marker."""
import importlib.util
import json
import os
import re
import subprocess
import tempfile
import urllib.request
from pathlib import Path
import hashlib
import sys

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'tests' / 'shops'))
from site_fixture import Client, Site  # noqa: E402

spec = importlib.util.spec_from_file_location('condition_documents_webdriver', ROOT / 'tests/site/accessibility-http.py')
browser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(browser)

checks = 0
HIDDEN = ['MHVALUE-d5e2', 'MHSUP-d5e2', 'MHDEL-d5e2', 'MHGROUP-d5e2', 'MHLEVEL-d5e2', 'Nur intern']
RELEASED = 'Schalldruck: 45 dB(A) (In 1 m (EN ISO 3744))'
HINT = '4 Merkmalwerte werden nicht gedruckt, weil ihre Bezugsbedingung nicht freigegeben ist.'


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


def raw(client, path):
    with client.opener.open(urllib.request.Request(client.site.erp + path), timeout=60) as response:
        return response.status, response.headers.get('Content-Type', ''), response.read()


def pdf_text(data):
    with tempfile.NamedTemporaryFile(suffix='.pdf') as handle:
        handle.write(data)
        handle.flush()
        text = subprocess.run(['pdftotext', handle.name, '-'], capture_output=True, text=True, check=True).stdout
    return re.sub(r'\s+', ' ', text)


def pdf(client, path):
    status, kind, data = raw(client, path)
    check(status == 200 and kind.startswith('application/pdf') and data.startswith(b'%PDF'), '%s is no PDF: %s %s %r' % (path, status, kind, data[:200]))
    return data


def positions(client, module, parent, parentid):
    client.get('/%s/%s/edit/id/%d' % (module, parent, parentid))
    status, page = client.request('/%s/position/index/parent/%s/type/pos/parentid/%d' % (module, parent, parentid), {}, {'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': client.token})
    check(status == 200, '%s positions did not load: %s' % (parent, status))
    return page


def hints(page):
    return [(re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', text)).strip(), links) for text, links in
            ((m.group(2), re.findall(r'href="([^"]+)"', m.group(2))) for m in re.finditer(r'<p class="dw-field__description" data-position-attributes-withheld="(\d+)">(.*?)</p>', page, re.S))]


PROBE = r'''
ini_set('display_errors', 'stderr');
error_reporting(E_ALL & ~E_DEPRECATED);
set_error_handler(static function(int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$root = $argv[1];
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function(string $class) use ($root): void {
	if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) { require_once $path; return; }
	$parts = explode('_', $class);
	if (count($parts) < 3) return;
	if ($parts[0] === 'Application') { $path = $root . '/application/' . strtolower($parts[1]) . 's/' . implode('/', array_slice($parts, 2)) . '.php'; if (is_file($path)) require_once $path; return; }
	$path = $root . '/application/modules/' . strtolower(array_shift($parts)) . '/' . strtolower(array_shift($parts)) . 's/' . implode('/', $parts) . '.php';
	if (is_file($path)) require_once $path;
});
Zend_Db_Table::setDefaultAdapter(Zend_Db::factory('Pdo_Mysql', ['unix_socket' => $argv[2], 'username' => 'root', 'password' => '', 'dbname' => 'site', 'charset' => 'utf8mb4']));
Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => 1, 'clientid' => 1]));
$text = static fn(array $groups): array => array_map(static fn(array $group): array => [$group['title'],
	array_map(static fn($attribute): string => $attribute['title'] . '=' . $attribute['description'] . '|' . ($attribute['condition'] ?? '-'), $group['attributes'])], $groups);
// The shop quote inherits the sales groups and reads them through the site's models.
$method = new ReflectionMethod(Shops_Service_DocumentPayloadService::class, 'getAttributeGroups');
$shop = $text(Items_Service_DocumentAttributes::groups(21, new Shops_Model_DbTable_Itematrset(), new Shops_Model_DbTable_Itematr()));
// The processes payload in the signed-in user's tenant.
Zend_Registry::set('Client', ['id' => 1]);
Zend_Registry::set('User', ['id' => 1, 'clientid' => 1]);
$processes = new class extends Processes_Service_DocumentPayloadService { public function data(array $positions): array { return $this->getItemData($positions); } };
$process = $processes->data([(object)['id' => 62, 'itemid' => 21]]);
// A release withdrawn between reading the values and reading the wording: the value is left out, never printed bare.
$stale = new class extends Items_Model_DbTable_Itematr { public function getDocumentPositions(int $itemId, int $setId): array {
	return array_map(static fn(array $row): array => [Items_Service_AttributeVisibility::CONDITION_FIELD => 1] + $row, parent::getDocumentPositions($itemId, $setId)); } };
$late = $text(Items_Service_DocumentAttributes::groups(21, new Items_Model_DbTable_Itematrset(), $stale));
echo json_encode(['inherited' => $method->getDeclaringClass()->getName(), 'shop' => $shop, 'process' => $text($process['attributesByGroup'][62] ?? []), 'late' => $late], JSON_THROW_ON_ERROR);
'''

site = Site()
try:
    template = int(site.sql('SELECT id FROM template WHERE clientid = 1 AND deleted = 0 ORDER BY id LIMIT 1').strip() or 0)
    site.sql("""
INSERT INTO contact (id, contactid, catid, name1, clientid, deleted) VALUES (70, 7000, 0, 'Kunde', 1, 0);
INSERT INTO item (id, catid, shopid, title, sku, price, cost, currency, clientid) VALUES (21, 0, 0, 'Kältemodul', 'KM-5', 1000, 600, 'EUR', 1);
-- Released: revision 2 of MKEY. Not released: its superseded revision 1, the internal condition 6 and the removed
-- condition 3 although it was released.
INSERT INTO itematrcondition (id, clientid, conditionkey, revision, supersedesid, kind, title, basis, parameters_json, created, createdby, deleted, published) VALUES
  (1, 1, 'MKEY', 1, NULL, 'sound_pressure', 'Alt', NULL, '{}', NOW(), 1, 0, 0),
  (2, 1, 'MKEY', 2, 1, 'sound_pressure', 'In 1 m', 'EN ISO 3744', '{"distance": "1"}', NOW(), 1, 0, 1),
  (3, 1, 'MDEL', 1, NULL, 'sound_pressure', 'Entfernt', NULL, '{}', NOW(), 1, 1, 1),
  (6, 1, 'MHIDDEN', 1, NULL, 'sound_pressure', 'Intern', NULL, '{"distance": "3"}', NOW(), 1, 0, 0);
INSERT INTO itematrset (id, parentid, title, ordering, clientid, visibility) VALUES (61, 21, 'Akustik', 1, 1, NULL), (62, 21, 'Nur intern', 2, 1, NULL), (63, 21, 'Intern gepflegt', 3, 1, 'internal');
INSERT INTO itematr (parentid, itemid, atrsetid, title, value, description, attrkey, instancekey, visibility, conditionid, ordering, clientid) VALUES
  (21, 21, 61, 'Schalldruck', '45', '45 dB(A)', 'sound_pressure', NULL, NULL, 2, 1, 1),
  (21, 21, 61, 'Schalldruck', '51', 'MHVALUE-d5e2', 'sound_pressure', 'b', NULL, 6, 2, 1),
  (21, 21, 61, 'Schalldruck', '52', 'MHSUP-d5e2', 'sound_pressure', 'c', NULL, 1, 3, 1),
  (21, 21, 61, 'Schalldruck', '53', 'MHDEL-d5e2', 'sound_pressure', 'd', NULL, 3, 4, 1),
  (21, 21, 61, 'Gewicht', '80', '80 kg', 'weight', NULL, NULL, NULL, 5, 1),
  (21, 21, 61, 'Einkauf', '1', 'MHLEVEL-d5e2', NULL, NULL, 'internal', 6, 6, 1),
  (21, 21, 61, 'Leer', '', '', NULL, NULL, NULL, 6, 7, 1),
  (21, 21, 62, 'Schallleistung', '60', 'MHGROUP-d5e2', 'sound_power', NULL, NULL, 6, 1, 1),
  (21, 21, 63, 'Marge', '9', 'MHLEVEL-d5e2', NULL, NULL, NULL, 6, 1, 1),
  (21, 21, 0, 'Farbe', 'RAL 7035', 'RAL 7035', NULL, NULL, NULL, NULL, 1, 1);
INSERT INTO quote (id, quoteid, title, contactid, billingname1, billingstreet, billingpostcode, billingcity, billingcountry, state, templateid, language, currency, pdfshowattributes, clientid, deleted) VALUES
  (51, 0, 'Angebot Bedingungen', 7000, 'Kunde', 'Weg 1', '12345', 'Stadt', 'DE', 100, %(t)d, 'de_DE', 'EUR', 1, 1, 0);
INSERT INTO quotepos (id, parentid, possetid, itemid, sku, title, price, cost, quantity, taxrate, currency, ordering, clientid, deleted) VALUES
  (61, 51, 0, 21, 'KM-5', 'Kältemodul', 1000, 600, 1, 19, 'EUR', 1, 1, 0);
INSERT INTO quote (id, quoteid, title, contactid, state, templateid, language, currency, pdfshowattributes, clientid, deleted) VALUES (54, 0, 'Entwurf Bedingungen', 7000, 100, %(t)d, 'de_DE', 'EUR', 1, 1, 0);
INSERT INTO quotepos (id, parentid, possetid, itemid, sku, title, price, cost, quantity, taxrate, currency, ordering, clientid, deleted) VALUES
  (62, 54, 0, 21, 'KM-5', 'Kältemodul', 1000, 600, 1, 19, 'EUR', 1, 1, 0);
INSERT INTO purchaseorder (id, purchaseorderid, title, contactid, state, templateid, language, currency, pdfshowattributes, clientid, deleted) VALUES (53, 0, 'Bestellung Bedingungen', 7000, 100, %(t)d, 'de_DE', 'EUR', 1, 1, 0);
INSERT INTO purchaseorderpos (id, parentid, possetid, itemid, sku, title, price, cost, quantity, taxrate, currency, ordering, clientid, deleted) VALUES
  (63, 53, 0, 21, 'KM-5', 'Kältemodul', 600, 600, 1, 19, 'EUR', 1, 1, 0);
""" % {'t': template})
    admin = Client(site)

    def printed(text, where):
        leaked = [marker for marker in HIDDEN if marker in text]
        check(not leaked, '%s prints values it must leave out: %s' % (where, leaked))
        check(HINT not in text and 'nicht gedruckt' not in text, '%s carries the hint of the form' % where)

    # Documents that are not issued print the released value with its wording, values without condition as before.
    for module, parent, parentid in [('sales', 'quote', 51), ('purchases', 'purchaseorder', 53)]:
        admin.get('/%s/%s/edit/id/%d' % (module, parent, parentid))
        text = pdf_text(pdf(admin, '/%s/%s/download/id/%d' % (module, parent, parentid)))
        printed(text, parent)
        for expected in [RELEASED, 'Gewicht: 80 kg', 'Farbe: RAL 7035', 'Akustik']:
            check(expected in text, '%s lost %r: %s' % (parent, expected, text[:1500]))
        page = positions(admin, module, parent, parentid)
        found = hints(page)
        check(len(found) == 1 and found[0][0] == HINT + ' Bezugsbedingungen prüfen' and len(found[0][1]) == 1 and found[0][1][0].endswith('/items/item/condition'),
              '%s positions: hint missing or wrong: %s' % (parent, found))

    # The item data sheet: the wording stands with the title.
    text = pdf_text(pdf(admin, '/items/item/download/id/21'))
    printed(text, 'data sheet')
    for expected in ['Schalldruck (In 1 m (EN ISO 3744))', '45 dB(A)', 'Gewicht', '80 kg']:
        check(expected in text, 'Data sheet lost %r: %s' % (expected, text[:1500]))

    # The shop quote reads the same groups through the site's models.
    result = subprocess.run(['php', '-r', PROBE, str(ROOT), site.socket], capture_output=True, text=True)
    check(result.returncode == 0 and result.stdout.startswith('{'), 'Probe failed (%d): %s %s' % (result.returncode, result.stdout[-2000:], result.stderr[-2000:]))
    shop = json.loads(result.stdout)
    check(shop['inherited'] == 'Sales_Service_DocumentPayloadService', 'Shop quote reads its own attribute groups: %s' % shop)
    groups = [['Akustik', ['Schalldruck=45 dB(A)|In 1 m (EN ISO 3744)', 'Gewicht=80 kg|-']], ['Sonstiges', ['Farbe=RAL 7035|-']]]
    check(shop['shop'] == groups, 'Shop quote groups: %s' % shop['shop'])
    check(shop['process'] == groups, 'Process groups: %s' % shop['process'])
    check(shop['late'] == groups, 'A value whose release was withdrawn meanwhile is printed: %s' % shop['late'])

    # Issuing the quote archives its original; a later change of the release never reaches it.
    status, answer = admin.ajax('/sales/quote/save/id/51', {'_csrf': admin.token})
    number = site.value('SELECT quoteid FROM quote WHERE id = 51')
    check(status == 200 and answer.get('ok') is True and number not in ('', '0'), 'Quote not issued: %s %s %s' % (status, answer, number))
    archived = site.rows("SELECT sha256, filesize FROM documentarchive WHERE module = 'sales' AND controller = 'quote' AND documentid = 51 AND format = 'pdf'")
    check(len(archived) == 1, 'Issued quote has no single archived original: %s' % archived)
    original = pdf(admin, '/sales/quote/download/id/51')
    check(hashlib.sha256(original).hexdigest() == archived[0][0], 'Download of the issued quote differs from its original')
    check(RELEASED in pdf_text(original), 'Issued original lost the released value')
    site.sql('UPDATE itematrcondition SET published = 0 WHERE id = 2; UPDATE itematrcondition SET published = 1 WHERE id = 6;')
    for path in ['/sales/quote/download/id/51', '/sales/quote/preview/id/51']:
        check(hashlib.sha256(pdf(admin, path)).hexdigest() == archived[0][0], 'Reprint %s changed with the release' % path)
    check(hints(positions(admin, 'sales', 'quote', 51)) == [], 'Issued quote shows the hint')

    # The changed release takes effect at once in documents that are not issued.
    admin.get('/sales/quote/edit/id/54')
    text = pdf_text(pdf(admin, '/sales/quote/download/id/54'))
    check('45 dB(A)' not in text, 'Withdrawn release still printed: %s' % text[:1500])
    check('MHVALUE-d5e2 (Intern)' in text and 'Schallleistung: MHGROUP-d5e2 (Intern)' in text and 'Nur intern' in text, 'Released condition not printed with its wording: %s' % text[:1500])
    check('MHLEVEL-d5e2' not in text and 'MHSUP-d5e2' not in text and 'MHDEL-d5e2' not in text, 'Level or other conditions ignored: %s' % text[:1500])
    three = '3 Merkmalwerte werden nicht gedruckt, weil ihre Bezugsbedingung nicht freigegeben ist.'
    found = [text for text, links in hints(positions(admin, 'sales', 'quote', 54))]
    check(found == [three + ' Bezugsbedingungen prüfen'], 'Hint did not follow the release: %s' % found)
    site.sql('UPDATE itematrcondition SET published = 1 WHERE id = 2; UPDATE itematrcondition SET published = 0 WHERE id = 6;')

    # VM-93: an English quote issued before its condition is translated keeps its original; drafts and purchase orders
    # in English print the translated wording, the basis from the main language where it is not translated, while German
    # documents and the data sheet keep the main wording.
    site.sql("""
INSERT INTO quote (id, quoteid, title, contactid, billingname1, billingstreet, billingpostcode, billingcity, billingcountry, state, templateid, language, currency, pdfshowattributes, clientid, deleted) VALUES
  (56, 0, 'Quote conditions', 7000, 'Kunde', 'Weg 1', '12345', 'Stadt', 'DE', 100, %(t)d, 'en_US', 'EUR', 1, 1, 0),
  (57, 0, 'Draft conditions', 7000, 'Kunde', 'Weg 1', '12345', 'Stadt', 'DE', 100, %(t)d, 'en_US', 'EUR', 1, 1, 0);
INSERT INTO quotepos (id, parentid, possetid, itemid, sku, title, price, cost, quantity, taxrate, currency, ordering, clientid, deleted) VALUES
  (66, 56, 0, 21, 'KM-5', 'Kältemodul', 1000, 600, 1, 19, 'EUR', 1, 1, 0), (67, 57, 0, 21, 'KM-5', 'Kältemodul', 1000, 600, 1, 19, 'EUR', 1, 1, 0);
INSERT INTO purchaseorder (id, purchaseorderid, title, contactid, state, templateid, language, currency, pdfshowattributes, clientid, deleted) VALUES (58, 0, 'Order conditions', 7000, 100, %(t)d, 'en-US', 'EUR', 1, 1, 0);
INSERT INTO purchaseorderpos (id, parentid, possetid, itemid, sku, title, price, cost, quantity, taxrate, currency, ordering, clientid, deleted) VALUES
  (68, 58, 0, 21, 'KM-5', 'Kältemodul', 600, 600, 1, 19, 'EUR', 1, 1, 0);
""" % {'t': template})
    admin.get('/sales/quote/edit/id/56')
    status, answer = admin.ajax('/sales/quote/save/id/56', {'_csrf': admin.token})
    archived = site.rows("SELECT sha256 FROM documentarchive WHERE module = 'sales' AND controller = 'quote' AND documentid = 56 AND format = 'pdf'")
    check(status == 200 and answer.get('ok') is True and len(archived) == 1, 'English quote not issued: %s %s %s' % (status, answer, archived))
    check(RELEASED in pdf_text(pdf(admin, '/sales/quote/download/id/56')), 'English quote before translation lost the main wording')
    site.sql("INSERT INTO itematrconditiontext (clientid, conditionid, language, title, basis, created, createdby) VALUES (1, 2, 'en_US', 'At 1 m', NULL, NOW(), 1), (1, 6, 'en_US', 'MHTEXT-d5e2', NULL, NOW(), 1)")
    site.sql("INSERT INTO itematrtitletext (clientid, kind, name, language, title, created, createdby) VALUES (1, 'attribute', 'sound_pressure', 'en_US', 'Sound pressure', NOW(), 1), (1, 'group', 'Akustik', 'en_US', 'Acoustics', NOW(), 1), (2, 'group', 'Akustik', 'en_US', 'MHTITLE-d5e2', NOW(), 1)")
    for path in ['/sales/quote/download/id/56', '/sales/quote/preview/id/56']:
        check(hashlib.sha256(pdf(admin, path)).hexdigest() == archived[0][0], 'Issued English quote changed with a later translation: %s' % path)
    english = 'Sound pressure: 45 dB(A) (At 1 m (EN ISO 3744))'
    for module, parent, parentid in [('sales', 'quote', 57), ('purchases', 'purchaseorder', 58)]:
        admin.get('/%s/%s/edit/id/%d' % (module, parent, parentid))
        text = pdf_text(pdf(admin, '/%s/%s/download/id/%d' % (module, parent, parentid)))
        check(english in text and 'Acoustics' in text and RELEASED not in text and 'Akustik' not in text and 'MHTEXT-d5e2' not in text and 'MHTITLE-d5e2' not in text, 'English %s without the translated wording: %s' % (parent, text[:1500]))
    admin.get('/sales/quote/edit/id/54')
    text = pdf_text(pdf(admin, '/sales/quote/download/id/54'))
    check(RELEASED in text and 'Akustik' in text and 'At 1 m' not in text and 'Sound pressure' not in text and 'Acoustics' not in text, 'German draft printed the translation: %s' % text[:1500])
    text = pdf_text(pdf(admin, '/items/item/download/id/21'))
    check('Schalldruck (In 1 m (EN ISO 3744))' in text and 'At 1 m' not in text and 'Sound pressure' not in text and 'Acoustics' not in text, 'Data sheet left the main language: %s' % text[:1500])
    site.sql('DELETE FROM itematrconditiontext; DELETE FROM itematrtitletext')

    driver = browser.WebDriver()
    try:
        driver.navigate(site.erp + '/users/user/login')
        jar = next(handler.cookiejar for handler in admin.opener.handlers if isinstance(handler, urllib.request.HTTPCookieProcessor))
        for cookie in jar:
            driver.add_cookie(cookie.name, cookie.value)
        for width in [390, 1280]:
            driver.emulate_viewport(width)
            driver.navigate(site.erp + '/purchases/purchaseorder/edit/id/53')
            driver.execute('window.dwErrors=[];window.addEventListener("error",function(e){dwErrors.push(String(e.message))})')
            driver.wait('return document.readyState==="complete" && !!document.querySelector("[data-tab-load=getPositions]")', 10)
            driver.click('[data-tab-load="getPositions"]')
            driver.wait('return [...document.querySelectorAll("[data-position-attributes-withheld]")].some(e=>e.getClientRects().length>0)', 15)
            shown = driver.execute('return [...document.querySelectorAll("[data-position-attributes-withheld]")].filter(e=>e.getClientRects().length>0).map(e=>[e.textContent.replace(/\\s+/g," ").trim(),e.getBoundingClientRect().right<=document.documentElement.clientWidth,[...e.querySelectorAll("a")].map(a=>a.getAttribute("href"))])')
            check(len(shown) == 1 and shown[0][0] == HINT + ' Bezugsbedingungen prüfen' and shown[0][1] and shown[0][2] and shown[0][2][0].endswith('/items/item/condition'), '%d px: hint not visible inside the page: %s' % (width, shown))
            check(driver.execute('return document.documentElement.scrollWidth') <= width, '%d px: page wider than the viewport' % width)
            check(driver.execute('return window.dwErrors') == [], '%d px: JavaScript errors: %s' % (width, driver.execute('return window.dwErrors')))
            if os.environ.get('DEWAWI_SCREENSHOTS'):
                import base64
                driver.execute('document.querySelector("[data-position-attributes-withheld]").scrollIntoView({block: "center"})')
                Path(os.environ['DEWAWI_SCREENSHOTS'], 'condition-documents-%d.png' % width).write_bytes(base64.b64decode(driver.command('GET', '/screenshot')))
    finally:
        driver.close()
    check(not site.errors(), 'PHP problems logged: %s' % site.errors()[:3])
    print('PASS: condition-documents-http, %d checks' % checks)
finally:
    site.close()
