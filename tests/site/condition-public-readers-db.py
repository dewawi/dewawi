"""Public readers of attribute values outside the website pages under reference conditions (E-5 variant A).

Run with: python3 -B tests/site/condition-public-readers-db.py (temporary MariaDB, synthetic data only).
The public inquiry and its selection (getInquiryAttributes), the quote from a public inquiry and the website helper
(getPositions), the inquiry calculation (FORM_CALC), the counts of the technical selection (Bergcold) and the eBay export
read a value under a condition only while that condition is released: of the own tenant, not removed, this revision
released. eBay words it in the language of its account, the product page in that of the site and the shop quote in
that of the quote (VM-93). Values without a condition keep their rule; a withdrawn release takes effect on the next
read. Every hidden value carries a unique marker that none of the readers returns."""
import json
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'tests' / 'shops'))
from site_fixture import Site  # noqa: E402

checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


HIDDEN = ['MHVALUE-c41a', 'MHSUP-c41a', 'MHDEL-c41a', 'MHCOUNT-c41a', 'MHFORM-c41a']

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
	$path = $root . '/application/modules/' . strtolower(array_shift($parts)) . '/' . strtolower(array_shift($parts)) . 's/' . implode('/', $parts) . '.php';
	if (is_file($path)) require_once $path;
});
require_once $root . '/library/eBay/ebay.php';
Zend_Db_Table::setDefaultAdapter(Zend_Db::factory('Pdo_Mysql', ['unix_socket' => $argv[2], 'username' => 'root', 'password' => '', 'dbname' => 'site', 'charset' => 'utf8']));
Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => 1, 'clientid' => 1, 'language' => $argv[3]]));
$attributes = new Shops_Model_DbTable_Itematr();
$connection = mysqli_connect(null, 'root', '', 'site', 0, $argv[2]);
mysqli_set_charset($connection, 'utf8mb4');
$text = static fn(array $rows): array => array_map(static fn(array $row): string => $row['title'] . '=' . $row['description'], $rows);
// The shop quote takes the language of the quote at the start of build(); a document without a tenant is then refused
// by the site check, and the groups are read as for its positions.
$quote = new class extends Shops_Service_DocumentPayloadService { public function conditions(string $language): array {
	try { $this->build(['language' => $language, 'clientid' => 0], 'quote'); } catch (RuntimeException $e) {}
	$groups = $this->getAttributeGroups(21, new Shops_Model_DbTable_Itematrset(), new Shops_Model_DbTable_Itematr());
	return array_values(array_filter(array_map(static fn($row) => $row['condition'] ?? null, array_merge(...array_column($groups, 'attributes'))))); } };
echo json_encode([
	'inquiry' => $text($attributes->getInquiryAttributes([21, 23], ['Sound pressure' => 'sound_pressure'])),
	'positions' => $text($attributes->getPositions(21)->toArray()),
	'formcalc' => $text(array_merge($attributes->getPositionsBySkuAndTitle('FORM_CALC', 'cooling_5')->toArray(), $attributes->getPositionsBySkuAndTitle('FORM_CALC', 'cooling_6')->toArray())),
	'bergcold' => [21 => Shops_Service_Bergcold::hiddenCounts(1, 21), 23 => Shops_Service_Bergcold::hiddenCounts(1, 23)],
	'ebay' => $text((new eBay(1))->getAttributes($connection, 21) ?: []),
	'ebay_conditions' => array_column((new eBay(1))->getAttributes($connection, 21) ?: [], 'condition'),
	'ebay_specifics' => eBay::specifics((new eBay(1))->getAttributes($connection, 24) ?: []),
	'ebay_table' => (new eBay(1))->attributesHtml((new eBay(1))->getAttributes($connection, 24) ?: []),
	'ebay_en' => array_column((new eBay(1))->getAttributes($connection, 21, 'en_US') ?: [], 'condition'),
	'ebay_fr' => array_column((new eBay(1))->getAttributes($connection, 21, 'fr-FR') ?: [], 'condition'),
	'quote_de' => $quote->conditions('de_DE'),
	'page_titles' => array_map(static fn(array $set): array => [$set['title'], array_column($set['attributes'], 'title')], Shops_Service_ProductProperties::sets([21])[21]),
	'ebay_en_titles' => array_column((new eBay(1))->getAttributes($connection, 21, 'en_US') ?: [], 'title'),
	'quote_en' => $quote->conditions('en-US'),
	'page' => array_values(array_filter(array_map(static fn(array $row) => $row['condition'], array_merge(...array_column(Shops_Service_ProductProperties::sets([21])[21], 'attributes'))))),
], JSON_THROW_ON_ERROR);
'''

site = Site()
try:
    site.sql("""
INSERT INTO client (id, company, activated, deleted) VALUES (2, 'Foreign tenant', 1, 0);
INSERT INTO item (id, catid, shopid, title, sku, clientid) VALUES (21, 0, 0, 'Chiller 5', 'CH-5', 1), (23, 0, 0, 'Chiller 7', 'CH-7', 1), (24, 0, 0, 'Chiller 9', 'CH-9', 1);
-- Released: revision 2 of MKEY; not released: its superseded revision 1, the internal condition 6, the removed
-- condition 3 and the other tenant's condition 4 although both were released.
INSERT INTO itematrcondition (id, clientid, conditionkey, revision, supersedesid, kind, title, basis, parameters_json, created, createdby, deleted, published) VALUES
  (1, 1, 'MKEY', 1, NULL, 'sound_pressure', 'Old', NULL, '{}', NOW(), 1, 0, 0),
  (2, 1, 'MKEY', 2, 1, 'sound_pressure', 'At 1 m', 'EN ISO 3744', '{"distance": "1"}', NOW(), 1, 0, 1),
  (3, 1, 'MDEL', 1, NULL, 'sound_pressure', 'Removed', NULL, '{}', NOW(), 1, 1, 1),
  (4, 2, 'MFOREIGN', 1, NULL, 'sound_pressure', 'Foreign', NULL, '{}', NOW(), 1, 0, 1),
  (6, 1, 'MHIDDEN', 1, NULL, 'sound_pressure', 'Internal', NULL, '{"distance": "3"}', NOW(), 1, 0, 0),
  (7, 1, 'MFAR', 1, NULL, 'sound_pressure', 'At 3 m', NULL, '{"distance": "3"}', NOW(), 1, 0, 1),
  (8, 1, 'MLONG', 1, NULL, 'sound_pressure', 'At a measuring distance of ten metres in the free field', 'EN ISO 3744:2010', '{"distance": "10"}', NOW(), 1, 0, 1);
INSERT INTO itematrset (id, parentid, title, ordering, clientid) VALUES (61, 21, 'Sound', 1, 1), (63, 23, 'Sound', 1, 1);
INSERT INTO itematr (parentid, itemid, atrsetid, sku, title, value, description, attrkey, instancekey, datatype, unitcode, uom, conditionid, ordering, clientid) VALUES
  (21, 21, 61, NULL, 'Sound pressure', '45', '45 dB(A)', 'sound_pressure', NULL, 'number', 'dBA', 'dB(A)', 2, 1, 1),
  (21, 21, 61, NULL, 'Sound pressure', '7719', 'MHVALUE-c41a', 'sound_pressure', NULL, 'number', 'dBA', 'dB(A)', 6, 2, 1),
  (21, 21, 61, NULL, 'Sound pressure', '3391', 'MHSUP-c41a', 'sound_pressure', 'old', 'number', 'dBA', 'dB(A)', 1, 3, 1),
  (21, 21, 61, NULL, 'Sound pressure', '3391', 'MHDEL-c41a', 'sound_pressure', 'del', 'number', 'dBA', 'dB(A)', 3, 4, 1),
  (21, 21, 61, NULL, 'Weight', '80', '80 kg', 'weight', NULL, 'number', 'kg', 'kg', NULL, 6, 1),
  (21, 21, 61, NULL, 'Verdichteranzahl', '2', 'MHCOUNT-c41a', 'verdichteranzahl', NULL, 'number', NULL, '', 6, 7, 1),
  (21, 21, 61, NULL, 'Kältekreisläufe', '1', '1', 'kaeltekreislaeufe', NULL, 'number', NULL, '', NULL, 8, 1),
  (21, 21, 61, 'FORM_CALC', 'cooling_5', '5', 'MHFORM-c41a', NULL, NULL, NULL, NULL, '', 6, 9, 1),
  (21, 21, 61, 'FORM_CALC', 'cooling_6', '6', 'form 6', NULL, NULL, NULL, NULL, '', NULL, 10, 1),
  (23, 23, 63, NULL, 'Sound pressure', '47', '47 dB(A)', 'sound_pressure', NULL, 'number', 'dBA', 'dB(A)', 2, 1, 1),
  (23, 23, 63, NULL, 'Verdichteranzahl', '1', '1', 'verdichteranzahl', NULL, 'number', NULL, '', 2, 2, 1),
  (23, 23, 63, NULL, 'Kältekreisläufe', '1', '1', 'kaeltekreislaeufe', NULL, 'number', NULL, '', 2, 3, 1),
  (24, 24, 0, NULL, 'Sound pressure', '45', '45 dB(A)', 'sound_pressure', NULL, 'number', 'dBA', 'dB(A)', 2, 1, 1),
  (24, 24, 0, NULL, 'Sound pressure', '41', '41 dB(A)', 'sound_pressure', 'far', 'number', 'dBA', 'dB(A)', 7, 2, 1),
  (24, 24, 0, NULL, 'Sound pressure', '33', '33 dB(A)', 'sound_pressure', 'long', 'number', 'dBA', 'dB(A)', 8, 3, 1),
  (24, 24, 0, NULL, 'Sound pressure', '7719', 'MHVALUE-c41a', 'sound_pressure', 'hidden', 'number', 'dBA', 'dB(A)', 6, 4, 1),
  (24, 24, 0, NULL, 'Weight', '80', '80 kg', 'weight', NULL, 'number', 'kg', 'kg', NULL, 5, 1),
  (24, 24, 0, NULL, 'Weight', '82', '82 kg', 'weight', '2', 'number', 'kg', 'kg', NULL, 6, 1);
""")

    def probe(language='de_DE'):
        result = subprocess.run(['php', '-r', PROBE, str(ROOT), site.socket, language], capture_output=True, text=True)
        check(result.returncode == 0 and result.stdout.startswith('{'), 'Probe failed (%d): %s %s' % (result.returncode, result.stdout[-2000:], result.stderr[-2000:]))
        return json.loads(result.stdout)

    read = probe()
    leaked = [marker for marker in HIDDEN if marker in json.dumps(read)]
    check(not leaked, 'Hidden values returned: %s %s' % (leaked, read))
    check(read['inquiry'] == ['Sound pressure=45 dB(A)', 'Sound pressure=47 dB(A)'], 'Inquiry reads wrong values: %s' % read['inquiry'])
    check(read['positions'] == ['Sound pressure=45 dB(A)', 'Weight=80 kg', 'Kältekreisläufe=1', 'cooling_6=form 6'], 'Quote and website read wrong values: %s' % read['positions'])
    check(read['formcalc'] == ['cooling_6=form 6'], 'Inquiry calculation reads a hidden value: %s' % read['formcalc'])
    check(read['bergcold'] == {'21': ['compressor_count'], '23': []}, 'Hidden count not reported as hidden: %s' % read['bergcold'])
    check(read['ebay'] == ['Sound pressure=45 dB(A)', 'Weight=80 kg', 'Kältekreisläufe=1', 'cooling_6=form 6'], 'eBay reads wrong values: %s' % read['ebay'])
    # eBay names a value with the wording of its released condition (VM-94): item specifics keep values of one title at
    # different conditions apart, take a name only once and leave out names over 65 characters; the description table
    # shows every value with its condition.
    check(read['ebay_conditions'] == ['At 1 m (EN ISO 3744)', None, None, None], 'eBay condition wording wrong: %s' % read['ebay_conditions'])
    check(read['ebay_specifics'] == {'Sound pressure (At 1 m (EN ISO 3744))': '45 dB(A)', 'Sound pressure (At 3 m)': '41 dB(A)', 'Weight': '80 kg'}, 'eBay item specifics wrong: %s' % read['ebay_specifics'])
    table = read['ebay_table']
    check('<td>Sound pressure (At 1 m (EN ISO 3744))</td><td>45 dB(A)</td>' in table and '<td>Sound pressure (At 3 m)</td><td>41 dB(A)</td>' in table
          and '<td>Sound pressure (At a measuring distance of ten metres in the free field (EN ISO 3744:2010))</td><td>33 dB(A)</td>' in table
          and table.count('<td>Weight</td>') == 2 and '<td>Sound pressure</td>' not in table, 'eBay description table wrong: %s' % table)

    # The wording in further languages (VM-93): eBay in the language of its account, the product page and feed in the
    # language of the site; a field without a translation, and a language without texts, keep the main wording.
    check(read['ebay_en'] == read['ebay_fr'] == read['ebay_conditions'] and read['page'] == read['quote_de'] == read['quote_en'] == ['At 1 m (EN ISO 3744)'], 'Wording without translations changed: %s' % read)
    site.sql("INSERT INTO itematrconditiontext (clientid, conditionid, language, title, basis, created, createdby) VALUES (1, 2, 'en_US', 'In 1 m distance', NULL, NOW(), 1), (1, 2, 'fr_FR', 'A 1 m', 'NF', NOW(), 1), (1, 6, 'en_US', 'MHVALUE-c41a', NULL, NOW(), 1)")
    read = probe()
    check(read['ebay_conditions'] == ['At 1 m (EN ISO 3744)', None, None, None] and read['page'] == read['quote_de'] == ['At 1 m (EN ISO 3744)'], 'Site, account or quote without a language took a translation: %s' % read)
    check(read['quote_en'] == ['In 1 m distance (EN ISO 3744)'], 'Shop quote not worded in its language: %s' % read['quote_en'])
    check(read['ebay_en'] == ['In 1 m distance (EN ISO 3744)', None, None, None] and read['ebay_fr'] == ['A 1 m (NF)', None, None, None], 'eBay wording of the account language wrong: %s %s' % (read['ebay_en'], read['ebay_fr']))
    check(read['ebay_specifics'] == {'Sound pressure (At 1 m (EN ISO 3744))': '45 dB(A)', 'Sound pressure (At 3 m)': '41 dB(A)', 'Weight': '80 kg'}, 'eBay specifics without a language changed: %s' % read['ebay_specifics'])
    read = probe('en-US')
    check(read['page'] == ['In 1 m distance (EN ISO 3744)'] and 'MHVALUE-c41a' not in json.dumps(read), 'Site wording in its language wrong or a hidden condition read: %s' % read['page'])
    # Titles in further languages (VM-187): the page and eBay show them, while every lookup by title (inquiry, quote and
    # website positions, inquiry calculation) still finds its rows by the main title.
    before = probe('en-US')
    site.sql("INSERT INTO itematrtitletext (clientid, kind, name, language, title, created, createdby) VALUES (1, 'attribute', 'sound_pressure', 'en_US', 'Noise level', NOW(), 1), (1, 'group', 'Sound', 'en_US', 'Acoustics', NOW(), 1), (1, 'attribute', 'weight', 'fr_FR', 'Poids', NOW(), 1)")
    read = probe('en-US')
    check(all(read[key] == before[key] for key in ['inquiry', 'positions', 'formcalc', 'bergcold']), 'A translated title changed a lookup: %s' % read)
    check(read['page_titles'] == [['Acoustics', ['Noise level', 'Weight', 'Kältekreisläufe', 'cooling_6']]] and before['page_titles'] == [['Sound', ['Sound pressure', 'Weight', 'Kältekreisläufe', 'cooling_6']]], 'Page titles wrong: %s %s' % (before['page_titles'], read['page_titles']))
    check(read['ebay_en_titles'] == ['Noise level', 'Weight', 'Kältekreisläufe', 'cooling_6'] and probe()['ebay_en_titles'] == read['ebay_en_titles'], 'eBay titles of the account language wrong: %s' % read['ebay_en_titles'])
    check(probe()['page_titles'] == before['page_titles'], 'German site took an English title')
    site.sql('DELETE FROM itematrconditiontext; DELETE FROM itematrtitletext')

    # A withdrawn release takes effect on the next read, in every reader.
    site.sql('UPDATE itematrcondition SET published = 0 WHERE id = 2')
    read = probe()
    check('45 dB(A)' not in json.dumps(read) and '47 dB(A)' not in json.dumps(read), 'Withdrawn release still read: %s' % read)
    check(read['inquiry'] == [] and read['bergcold']['23'] == ['compressor_count', 'circuit_count'], 'Withdrawn release still counted: %s' % read)
    check(read['ebay_specifics'] == {'Sound pressure (At 3 m)': '41 dB(A)', 'Weight': '80 kg'}, 'eBay keeps a withdrawn condition: %s' % read['ebay_specifics'])
    print('PASS: condition-public-readers-db, %d checks' % checks)
finally:
    site.close()
