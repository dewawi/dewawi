"""Offer lines of the eBay export from a temporary database, through getProductLines.

Run with: python3 -B tests/ebay/product-lines-db.py (temporary MariaDB, synthetic data only).
Each item gets only its own texts: an item without manufacturer shows no manufacturer description of the item before it,
and title, SKU and attribute values reach the offer description as text."""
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
imagepng(imagecreatetruecolor(600, 600), $images . '/big.png');
require BASE_PATH . '/library/eBay/ebay.php';
$connection = mysqli_connect(null, 'root', '', 'site', 0, $argv[2]);
mysqli_set_charset($connection, 'utf8mb4'); // as DEEC_eBay connects
$account = ['id' => 3, 'clientid' => 1, 'userid' => 'fixture', 'locale' => 'de_DE', 'shippingpolicy' => 'Versand', 'paymentpolicy' => 'Zahlung', 'returnpolicy' => 'Rückgabe', 'measurementsystem' => 'Metric'];
$lines = [];
foreach ((new eBay())->getProductLines($connection, $account, 1) ?: [] as $line) $lines[$line[0]] = $line[3];
echo json_encode($lines);
'''

site = Site()
try:
    site.sql("""
INSERT INTO manufacturer (id, name, description, clientid) VALUES (5, 'Fixture Maker', '<p>Herstellertext Luchs</p>', 1);
INSERT INTO item (id, catid, shopid, title, sku, price, currency, manufacturerid, clientid) VALUES
  (21, 0, 0, 'Chiller 5 kW', 'CH-5', 100, 'EUR', 5, 1), (22, 0, 0, 'Chiller 9 kW', 'CH-9', 100, 'EUR', NULL, 1),
  (25, 0, 0, 'Kühler <b>fett</b> & leise', 'K<b>&1', 100, 'EUR', NULL, 1);
INSERT INTO ebaylisting (accountid, itemid, clientid) VALUES (3, 21, 1), (3, 22, 1), (3, 25, 1);
INSERT INTO ebaytemplate (accountid, clientid, html, logo) VALUES (3, 1, '<div>%TITLE%</div><div>%SKU%</div><div>%MANUFACTURERDESCRIPTION%</div><div>%ADDITIONALDATA%</div>', '');
INSERT INTO media (parentid, module, controller, type, title, url, ordering, clientid) VALUES
  (21, 'items', 'item', 'image', '', 'big.png', 1, 1), (22, 'items', 'item', 'image', '', 'big.png', 1, 1),
  (25, 'items', 'item', 'image', '', 'big.png', 1, 1);
INSERT INTO itematrset (id, parentid, title, ordering, clientid) VALUES (51, 21, 'Technik', 1, 1);
INSERT INTO itematr (parentid, itemid, atrsetid, title, description, ordering, clientid) VALUES (21, 21, 51, 'Bauform', '<b>Kompakt</b>', 1, 1);
""")
    run = subprocess.run(['php', '-r', PROBE, str(site.work / 'm'), site.socket], capture_output=True, text=True)
    check(run.returncode == 0, 'Export failed: %s' % run.stderr[-800:])
    lines = json.loads(run.stdout)
    check(sorted(lines) == ['CH-5', 'CH-9', 'K<b>&1'], 'Offers missing: %s' % list(lines))
    check('<div>Kühler &lt;b&gt;fett&lt;/b&gt; &amp; leise</div><div>K&lt;b&gt;&amp;1</div>' in lines['K<b>&1'] and '<b>' not in lines['K<b>&1'], 'Title or SKU as markup in the offer: %s' % lines['K<b>&1'])
    check('Herstellertext Luchs' in lines['CH-5'] and 'Fixture Maker' not in lines['CH-9'] and 'Luchs' not in lines['CH-9'], 'Manufacturer text of another item in the offer: %s' % lines['CH-9'])
    check('<td>Bauform</td><td>&lt;b&gt;Kompakt&lt;/b&gt;</td>' in lines['CH-5'] and 'Bauform' not in lines['CH-9'], 'Attributes not as text in their own offer: %s' % lines['CH-5'])
    print('PASS: %d eBay offer line checks' % checks)
finally:
    site.close()
