"""Price rules in the eBay export from a temporary database, through getProductLines.

Run with: python3 -B tests/ebay/price-rules-db.py (temporary MariaDB, synthetic data only).
A price rule of the item's tenant applies to its category and, with subcategories, to every category below it; items of
other categories keep their price, a category tree saved with a loop does not stop the export, and a price rule of
another tenant never applies."""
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


PROBE = r'''
define('BASE_PATH', $argv[1]);
set_include_path(BASE_PATH . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function(string $class): void {
	foreach (['library/' . str_replace('_', '/', $class) . '.php', 'application/modules/items/services/' . preg_replace('/^Items_Service_/', '', $class) . '.php'] as $path) {
		if (is_file(BASE_PATH . '/' . $path)) { require_once BASE_PATH . '/' . $path; return; }
	}
});
$_SERVER += ['SERVER_NAME' => 'shop.test', 'REQUEST_URI' => '/ebay/index/list'];
$images = BASE_PATH . '/media/1/0/1/images';
if (!is_dir($images)) mkdir($images, 0777, true);
if (!is_dir(BASE_PATH . '/logs')) mkdir(BASE_PATH . '/logs');
imagepng(imagecreatetruecolor(600, 600), $images . '/big.png');
require BASE_PATH . '/library/eBay/ebay.php';
require BASE_PATH . '/application/modules/items/models/Entity/Item.php'; // loaded by the items module autoloader in the application
$connection = mysqli_connect(null, 'root', '', 'site', 0, $argv[2]);
mysqli_set_charset($connection, 'utf8mb4'); // as DEEC_eBay connects
$account = ['id' => 3, 'clientid' => 1, 'userid' => 'fixture', 'locale' => 'de_DE', 'shippingpolicy' => 'Versand', 'paymentpolicy' => 'Zahlung', 'returnpolicy' => 'Rückgabe', 'measurementsystem' => 'Metric'];
$lines = [];
foreach ((new eBay(1))->getProductLines($connection, $account, 1) ?: [] as $line) $lines[$line[0]] = $line[46];
echo json_encode(['lines' => $lines]);
'''

site = Site()
try:
    site.sql("""
INSERT INTO taxrate (id, name, rate, clientid) VALUES (31, 'Normal', 19, 1);
INSERT INTO category (id, parentid, shopid, title, type, ordering, clientid) VALUES
  (60, 0, 0, 'Kälte', 'item', 1, 1), (61, 60, 0, 'Chiller', 'item', 1, 1), (62, 60, 0, 'Kühler', 'item', 2, 1),
  (63, 62, 0, 'Kompaktkühler', 'item', 1, 1), (64, 0, 0, 'Zubehör', 'item', 2, 1), (65, 0, 0, 'Kälte', 'item', 1, 2),
  (66, 67, 0, 'Kreis A', 'item', 3, 1), (67, 66, 0, 'Kreis B', 'item', 4, 1);
INSERT INTO item (id, catid, shopid, title, sku, price, currency, taxid, type, clientid) VALUES
  (21, 61, 0, 'Chiller 5 kW', 'CH-5', 100, 'EUR', 31, 'stockItem', 1), (22, 63, 0, 'Kühler 2 kW', 'KU-2', 200, 'EUR', 31, 'stockItem', 1),
  (23, 64, 0, 'Schlauch', 'ZU-1', 10, 'EUR', 31, 'stockItem', 1), (24, 60, 0, 'Kälteset', 'KS-1', 50, 'EUR', 31, 'stockItem', 1),
  (25, 67, 0, 'Kreisartikel', 'KR-1', 100, 'EUR', 31, 'stockItem', 1);
INSERT INTO pricerule (title, clientid, itemcatid, itemsubcat, priority, activated, action, amount) VALUES
  ('Kälte minus 10 %', 1, 60, 1, 1, 1, 'bypercent', 10), ('Fremde Regel', 2, 0, 0, 1, 1, 'bypercent', 50),
  ('Kreis minus 20 %', 1, 66, 1, 2, 1, 'bypercent', 20);
INSERT INTO ebaylisting (id, accountid, itemid, clientid, listedby) VALUES (1, 3, 21, 1, 0), (2, 3, 22, 1, 0), (3, 3, 23, 1, 0), (4, 3, 24, 1, 0), (5, 3, 25, 1, 0);
INSERT INTO ebaytemplate (accountid, clientid, html, logo) VALUES (3, 1, '<div>%TITLE%</div>', '');
INSERT INTO media (parentid, module, controller, type, title, url, ordering, clientid) VALUES
  (21, 'items', 'item', 'image', '', 'big.png', 1, 1), (22, 'items', 'item', 'image', '', 'big.png', 1, 1),
  (23, 'items', 'item', 'image', '', 'big.png', 1, 1), (24, 'items', 'item', 'image', '', 'big.png', 1, 1), (25, 'items', 'item', 'image', '', 'big.png', 1, 1);
""")
    # A loop in the category tree must not hang the export.
    run = subprocess.run(['php', '-r', PROBE, str(site.work / 'm'), site.socket], capture_output=True, text=True, timeout=120)
    check(run.returncode == 0, 'Export with a price rule failed: %s' % run.stderr[-800:])
    prices = json.loads(run.stdout)['lines']
    check(prices == {'CH-5': 107.1, 'KU-2': 214.2, 'ZU-1': 11.9, 'KS-1': 53.55, 'KR-1': 95.2}, 'Price rule not applied to its category tree only: %s' % prices)
    print('PASS: %d eBay price rule checks' % checks)
finally:
    site.close()
