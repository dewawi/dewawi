"""Category price rules of the ERP (article and price lists) from a temporary database.

Run with: python3 -B tests/items/price-rules-db.py (temporary MariaDB, Apache and PHP, synthetic data only).
A price rule with subcategories applies to every category below its category, in every branch and at every level; an
inactive category ends the path, a category tree saved with a loop stops neither the calculation nor applies the rule
outside the tree, a rule without subcategories keeps to its own category, a rule applies once however many paths lead to
it, and price rules of another tenant never apply. A contact category rule with subcategories reaches contacts in deeper
categories. Positions of existing documents keep their stored price when the document is opened and a position is saved."""
import json
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / 'tests' / 'shops'))
from site_fixture import Client, Site  # noqa: E402

checks = 0


def check(condition, message):
    global checks
    checks += 1
    if not condition:
        raise AssertionError(message)


PROBE = r'''
// A category loop must end, not exhaust the memory of the machine.
ini_set('memory_limit', '256M');
error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$root = $argv[1];
define('BASE_PATH', $root);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function(string $class) use ($root): void {
	if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) { require_once $path; return; }
	$parts = explode('_', $class);
	if (count($parts) < 3) return;
	$module = array_shift($parts);
	$base = $module === 'Application' ? '/application/' : '/application/modules/' . strtolower($module) . '/';
	$path = $root . $base . strtolower(array_shift($parts)) . 's/' . implode('/', $parts) . '.php';
	if (is_file($path)) require_once $path;
});
require_once $root . '/application/controllers/helpers/Category.php';
require_once $root . '/application/controllers/helpers/PriceRule.php';
Zend_Db_Table::setDefaultAdapter(new Zend_Db_Adapter_Pdo_Mysql(['unix_socket' => $argv[2], 'username' => 'root', 'password' => '', 'dbname' => 'site', 'charset' => 'utf8mb4']));
Zend_Registry::set('Client', ['id' => 1, 'parentid' => 0, 'modules' => []]);
Zend_Registry::set('User', ['id' => 1, 'clientid' => 1, 'admin' => 1]);
Zend_Controller_Action_HelperBroker::addHelper(new Application_Controller_Action_Helper_Category());
$helper = new Application_Controller_Action_Helper_PriceRule();
$result = [];
foreach (json_decode($argv[3], true) as $name => [$catid, $contactid]) {
	$item = ['price' => 100, 'catid' => $catid, 'type' => 'stockItem', 'manufacturerid' => 0];
	$rules = $helper->getPriceRules($item, $contactid);
	$result[$name] = ['price' => round($helper->usePriceRules(array_map(static fn($rule) => $rule->toArray(), $rules), 100), 2), 'rules' => array_values(array_map(static fn($rule) => $rule->title, $rules))];
}
$result['_paths'] = array_map(static fn(array $category) => $category['breadcrumb'], (new Application_Model_DbTable_Category())->getCategories('item'));
echo json_encode($result);
'''


def prices(site, cases):
    run = subprocess.run(['php', '-r', PROBE, str(site.work / 'm'), site.socket, json.dumps(cases)], capture_output=True, text=True, timeout=120)
    check(run.returncode == 0, 'Price rules failed: %s' % (run.stderr or run.stdout)[-1500:])
    return json.loads(run.stdout)


site = Site()
try:
    site.sql("""
INSERT INTO category (id, parentid, shopid, title, type, ordering, clientid, activated, deleted) VALUES
  (70, 0, 0, 'Kälte', 'item', 1, 1, 1, 0), (71, 70, 0, 'Chiller', 'item', 1, 1, 1, 0), (72, 70, 0, 'Kühler', 'item', 2, 1, 1, 0),
  (73, 72, 0, 'Kompaktkühler', 'item', 1, 1, 1, 0), (74, 73, 0, 'Kompaktkühler mini', 'item', 1, 1, 1, 0),
  (75, 70, 0, 'Archiv', 'item', 3, 1, 0, 0), (76, 75, 0, 'Archivkühler', 'item', 1, 1, 1, 0),
  (77, 78, 0, 'Kreis A', 'item', 4, 1, 1, 0), (78, 77, 0, 'Kreis B', 'item', 5, 1, 1, 0),
  (79, 0, 0, 'Zubehör', 'item', 6, 1, 1, 0), (85, 79, 0, 'Schläuche', 'item', 1, 1, 1, 0), (86, 0, 0, 'Fremd', 'item', 1, 2, 1, 0),
  (80, 0, 0, 'Handel', 'contact', 1, 1, 1, 0), (81, 80, 0, 'Großhandel', 'contact', 1, 1, 1, 0), (82, 81, 0, 'Großhandel Nord', 'contact', 1, 1, 1, 0);
INSERT INTO pricerule (title, clientid, itemcatid, itemsubcat, priority, activated, deleted, action, amount) VALUES
  ('Kälte minus 10 %', 1, 70, 1, 1, 1, 0, 'bypercent', 10), ('Zubehör minus 20 %', 1, 79, 0, 2, 1, 0, 'bypercent', 20),
  ('Kreis minus 5 %', 1, 77, 1, 3, 1, 0, 'bypercent', 5), ('Fremd minus 50 %', 2, 0, 0, 1, 1, 0, 'bypercent', 50),
  ('Fremd Kälte minus 30 %', 2, 70, 1, 1, 1, 0, 'bypercent', 30);
""")
    result = prices(site, {'root': [70, 0], 'child': [71, 0], 'second branch': [72, 0], 'third level': [73, 0], 'fourth level': [74, 0],
                           'below inactive': [76, 0], 'loop': [78, 0], 'loop root': [77, 0], 'own category': [79, 0], 'below own category': [85, 0],
                           'outside': [86, 0], 'none': [0, 0]})
    paths = result.pop('_paths')
    check({key: paths[key] for key in ['70', '71', '72', '73', '74', '79', '85']} == {
        '70': 'Kälte', '71': 'Kälte > Chiller', '72': 'Kälte > Kühler', '73': 'Kälte > Kühler > Kompaktkühler',
        '74': 'Kälte > Kühler > Kompaktkühler > Kompaktkühler mini', '79': 'Zubehör', '85': 'Zubehör > Schläuche'}, 'Category paths changed: %s' % paths)
    check(paths['77'].startswith('Kreis') and paths['78'].startswith('Kreis'), 'Category loop has no path: %s' % paths)
    once = ['Kälte minus 10 %']
    for name in ['root', 'child', 'second branch', 'third level', 'fourth level']:
        check(result[name] == {'price': 90, 'rules': once}, 'Rule with subcategories missing or applied twice for %s: %s' % (name, result[name]))
    check(result['below inactive'] == {'price': 100, 'rules': []}, 'Rule passed an inactive category: %s' % result['below inactive'])
    check(result['loop'] == {'price': 95, 'rules': ['Kreis minus 5 %']} and result['loop root'] == {'price': 95, 'rules': ['Kreis minus 5 %']},
          'Category loop broke the rule: %s %s' % (result['loop'], result['loop root']))
    check(result['own category'] == {'price': 80, 'rules': ['Zubehör minus 20 %']} and result['below own category'] == {'price': 100, 'rules': []},
          'Rule without subcategories left its category: %s %s' % (result['own category'], result['below own category']))
    for name in ['outside', 'none']:
        check(result[name] == {'price': 100, 'rules': []}, 'Rule of another category or tenant applied for %s: %s' % (name, result[name]))

    site.sql("""
INSERT INTO pricerule (title, clientid, itemcatid, contactcatid, contactsubcat, priority, activated, deleted, action, amount) VALUES
  ('Handel minus 15 %', 1, 0, 80, 1, 4, 1, 0, 'bypercent', 15);
INSERT INTO contact (id, contactid, catid, name1, clientid, deleted) VALUES (91, 9101, 82, 'Nordhandel', 1, 0);
""")
    result = prices(site, {'contact below': [0, 9101]})
    result.pop('_paths')
    check(result['contact below'] == {'price': 85, 'rules': ['Handel minus 15 %']}, 'Contact category rule missing below its category: %s' % result['contact below'])

    # An existing quote position keeps its stored price: documents use the rules stored with their positions only.
    site.sql("""
INSERT INTO item (id, catid, shopid, title, sku, price, currency, clientid) VALUES (41, 73, 0, 'Kompaktkühler 2 kW', 'KK-2', 100, 'EUR', 1);
INSERT INTO quote (id, quoteid, title, contactid, state, templateid, language, currency, clientid, deleted) VALUES (51, 0, 'Bestand', 9101, 100, 0, 'de_DE', 'EUR', 1, 0);
INSERT INTO quotepos (id, parentid, possetid, itemid, sku, title, price, quantity, currency, ordering, clientid, deleted) VALUES (61, 51, 0, 41, 'KK-2', 'Kompaktkühler 2 kW', 100, 1, 'EUR', 1, 1, 0);
""")
    admin = Client(site)
    status, page = admin.get('/sales/quote/edit/id/51')
    check(status == 200 and 'Bestand' in page, 'Quote did not open: %s' % status)
    status, page = admin.request('/sales/position/index/parent/quote/type/pos/parentid/51', {}, {'X-Requested-With': 'XMLHttpRequest', 'X-DEWAWI-CSRF': admin.token})
    check(status == 200 and 'Kompaktkühler 2 kW' in page, 'Quote positions did not load: %s' % status)
    status, answer = admin.ajax('/sales/position/edit/id/61/parent/quote/parentid/51', {'quantity': '2'})
    check(status == 200 and answer.get('ok') is not False, 'Position auto-save failed: %s %s' % (status, answer))
    stored = site.sql('SELECT price, quantity FROM quotepos WHERE id = 61').split()
    check(len(stored) == 2 and float(stored[0]) == 100 and float(stored[1]) == 2, 'Stored position price changed: %s' % stored)
    check(site.sql('SELECT COUNT(*) FROM pricerulepos WHERE parentid = 61').strip() == '0', 'Category rules were copied to an existing position')
    check(not site.errors(), 'PHP problems logged: %s' % site.errors()[:3])
    print('PASS: %d ERP price rule checks' % checks)
finally:
    site.close()
