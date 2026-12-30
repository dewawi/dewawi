"""Offer lines of the eBay export from a temporary database, through getProductLines.

Run with: python3 -B tests/ebay/product-lines-db.py (temporary MariaDB, synthetic data only).
Each item gets only its own texts, brand and tax rate: an item without manufacturer shows no manufacturer description or
brand of the item before it, an item without valid tax rate is not listed instead of taking the tax of the item before it
(0 % is a valid rate), and title, SKU and attribute values reach the offer description as text. Stored texts pass the rich
text rules: shop texts those of the website, eBay and manufacturer texts also keep tables and https pictures; scripts and
event handlers never reach eBay. An offer has at most 99 attribute name and value pairs, the brand pairs first, as the
article file has columns for; the attributes beyond are named in the log and the item is listed with the others."""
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
// The readers of conditions and titles use the application's adapter, as when DEEC_Ebay runs the export.
Zend_Db_Table::setDefaultAdapter(Zend_Db::factory('Pdo_Mysql', ['unix_socket' => $argv[2], 'username' => 'root', 'password' => '', 'dbname' => 'site', 'charset' => 'utf8mb4']));
$account = ['id' => 3, 'clientid' => 1, 'userid' => 'fixture', 'locale' => 'de_DE', 'shippingpolicy' => 'Versand', 'paymentpolicy' => 'Zahlung', 'returnpolicy' => 'Rückgabe', 'measurementsystem' => 'Metric'];
$lines = [];
foreach ((new eBay(1))->getProductLines($connection, $account, 1) ?: [] as $line) $lines[$line[0]] = ['text' => $line[3], 'price' => $line[46], 'vat' => $line[48], 'brand' => $line[51] ?? null, 'fields' => array_values($line)];
$listed = mysqli_fetch_all(mysqli_query($connection, 'SELECT i.sku, e.listedby FROM ebaylisting e JOIN item i ON i.id = e.itemid ORDER BY e.id'), MYSQLI_ASSOC);
echo json_encode(['lines' => $lines, 'listed' => array_column($listed, 'listedby', 'sku'), 'log' => (string)@file_get_contents(BASE_PATH . '/logs/ebay-1.log'), 'shared' => is_file(BASE_PATH . '/logs/ebay.log'), 'files' => array_map('basename', glob(BASE_PATH . '/logs/ebay*.log'))]);
'''

site = Site()
try:
    site.sql("""
INSERT INTO manufacturer (id, name, description, clientid) VALUES (5, 'Fixture Maker', '<p>Herstellertext Luchs</p>', 1);
INSERT INTO taxrate (id, name, rate, clientid) VALUES (31, 'Normal', 19, 1), (32, 'Ermäßigt', 7, 1), (33, 'Fremd', 25, 2), (34, 'Steuerfrei', 0, 1);
INSERT INTO item (id, catid, shopid, title, sku, price, currency, manufacturerid, taxid, clientid) VALUES
  (21, 0, 0, 'Chiller 5 kW', 'CH-5', 100, 'EUR', 5, 31, 1), (22, 0, 0, 'Chiller 9 kW', 'CH-9', 100, 'EUR', NULL, 32, 1),
  (23, 0, 0, 'Chiller 12 kW', 'CH-12', 100, 'EUR', 5, NULL, 1), (24, 0, 0, 'Chiller 15 kW', 'CH-15', 100, 'EUR', 5, 33, 1),
  (25, 0, 0, 'Kühler <b>fett</b> & leise', 'K<b>&1', 100, 'EUR', NULL, 31, 1), (26, 0, 0, 'Chiller 0 kW', 'CH-0', 100, 'EUR', NULL, 34, 1);
INSERT INTO ebaylisting (id, accountid, itemid, clientid, listedby) VALUES (1, 3, 21, 1, 0), (2, 3, 22, 1, 0), (3, 3, 23, 1, 1), (4, 3, 24, 1, 1), (5, 3, 25, 1, 0), (6, 3, 26, 1, 0);
INSERT INTO ebaytemplate (accountid, clientid, html, logo) VALUES (3, 1, '<div>%TITLE%</div><div>%SKU%</div><div>%DESCRIPTION%</div><div>%EBAYDESCRIPTION%</div><div>%SHOPDESCRIPTION%</div><div>%MANUFACTURERDESCRIPTION%</div><div>%ADDITIONALDATA%</div>', '');
UPDATE item SET description = 'Kalt < warm\nLeise', ebaydescription = '<table onclick="x()"><tr><td>Tabelle Ozelot</td></tr></table><img src="https://cdn.example.test/e.jpg"><script>alert(1)</script>',
  shopdescription = '<p onmouseover="x()">Shop <strong>Text</strong></p><iframe src="https://x.invalid"></iframe>' WHERE id = 21;
UPDATE manufacturer SET description = '<p>Herstellertext Luchs</p><table><tr><td>Hersteller Tabelle</td></tr></table>' WHERE id = 5;
INSERT INTO media (parentid, module, controller, type, title, url, ordering, clientid) VALUES
  (21, 'items', 'item', 'image', '', 'big.png', 1, 1), (22, 'items', 'item', 'image', '', 'big.png', 1, 1),
  (23, 'items', 'item', 'image', '', 'big.png', 1, 1), (24, 'items', 'item', 'image', '', 'big.png', 1, 1),
  (25, 'items', 'item', 'image', '', 'big.png', 1, 1), (26, 'items', 'item', 'image', '', 'big.png', 1, 1);
INSERT INTO itematrset (id, parentid, title, ordering, clientid) VALUES (51, 21, 'Technik', 1, 1);
INSERT INTO itematr (parentid, itemid, atrsetid, title, description, ordering, clientid) VALUES (21, 21, 51, 'Bauform', '<b>Kompakt</b>', 1, 1);
-- More attributes than the article file has pairs for: 120 beside the brand, and exactly 99 without a brand.
INSERT INTO item (id, catid, shopid, title, sku, price, currency, manufacturerid, taxid, clientid) VALUES
  (27, 0, 0, 'Chiller 99 kW', 'CH-99', 100, 'EUR', 5, 31, 1), (28, 0, 0, 'Chiller 98 kW', 'CH-98', 100, 'EUR', NULL, 31, 1);
INSERT INTO ebaylisting (id, accountid, itemid, clientid, listedby) VALUES (7, 3, 27, 1, 0), (8, 3, 28, 1, 0);
INSERT INTO media (parentid, module, controller, type, title, url, ordering, clientid) VALUES (27, 'items', 'item', 'image', '', 'big.png', 1, 1), (28, 'items', 'item', 'image', '', 'big.png', 1, 1);
INSERT INTO itematr (parentid, itemid, atrsetid, title, description, ordering, clientid) VALUES
""" + ',\n'.join("  (%d, %d, 0, 'Merkmal %03d', 'Wert %d', %d, 1)" % (item, item, n, n, n) for item, count in [(27, 120), (28, 99)] for n in range(1, count + 1)) + ';')
    run = subprocess.run(['php', '-r', PROBE, str(site.work / 'm'), site.socket], capture_output=True, text=True)
    check(run.returncode == 0, 'Export failed: %s' % run.stderr[-800:])
    result = json.loads(run.stdout)
    lines = result['lines']
    check(sorted(lines) == ['CH-0', 'CH-5', 'CH-9', 'CH-98', 'CH-99', 'K<b>&1'], 'Offers missing or listed without tax rate: %s' % list(lines))
    check('<div>Kühler &lt;b&gt;fett&lt;/b&gt; &amp; leise</div><div>K&lt;b&gt;&amp;1</div>' in lines['K<b>&1']['text'] and '<b>' not in lines['K<b>&1']['text'], 'Title or SKU as markup in the offer: %s' % lines['K<b>&1'])
    check('Herstellertext Luchs' in lines['CH-5']['text'] and 'Fixture Maker' not in lines['CH-9']['text'] and 'Luchs' not in lines['CH-9']['text'], 'Manufacturer text of another item in the offer: %s' % lines['CH-9'])
    check(lines['CH-5']['brand'] == 'Fixture Maker' and lines['CH-9']['brand'] is None, 'Brand of another item in the offer: %s' % lines)
    check((lines['CH-5']['price'], float(lines['CH-5']['vat'])) == (119, 19) and (lines['CH-9']['price'], float(lines['CH-9']['vat'])) == (107, 7) and (lines['CH-0']['price'], float(lines['CH-0']['vat'])) == (100, 0), 'Offer price not taxed with its own rate: %s' % lines)
    check(result['listed'] == {'CH-5': '1', 'CH-9': '1', 'CH-12': '0', 'CH-15': '0', 'K<b>&1': '1', 'CH-0': '1', 'CH-99': '1', 'CH-98': '1'}, 'Listing state of items without tax rate: %s' % result['listed'])
    # 99 pairs at most, the brand pairs first: the line ends with the last column of the header (245 fields).
    fields = lines['CH-99']['fields']
    check(len(fields) == 245 and fields[47:51] == ['Marke', 'Fixture Maker', 'Herstellernummer', 'CH-99'] and fields[51:53] == ['Merkmal 001', 'Wert 1'] and fields[-2:] == ['Merkmal 097', 'Wert 97'], 'Attribute pairs beyond the header columns: %d fields, %s' % (len(fields), fields[47:53] + fields[-2:]))
    check('Warning: 23 attributes of CH-99 not listed, the article file takes 99 per item: Merkmal 098, Merkmal 099, ' in result['log'] and result['log'].count('Merkmal 120') == 1, 'Attributes not listed are not named in the eBay log: %s' % result['log'][-600:])
    fields = lines['CH-98']['fields']
    check(len(fields) == 245 and fields[47:49] == ['Merkmal 001', 'Wert 1'] and fields[-2:] == ['Merkmal 099', 'Wert 99'] and 'CH-98' not in result['log'], 'Item with exactly 99 attributes cut or named in the log: %d fields' % len(fields))
    check(len(lines['CH-5']['fields']) == 53, 'Offer line of an item with few attributes changed: %d fields' % len(lines['CH-5']['fields']))
    # The tenant's own log file only; nothing goes into the shared file of earlier versions.
    check(not result['shared'] and result['files'] == ['ebay-1.log'], 'eBay log not written to the tenant file: %s' % result['files'])
    check('Error: no tax rate set for: CH-12' in result['log'] and 'Error: no tax rate set for: CH-15' in result['log'], 'Item without tax rate not named in the eBay log: %s' % result['log'])
    check('<td>Bauform</td><td>&lt;b&gt;Kompakt&lt;/b&gt;</td>' in lines['CH-5']['text'] and 'Bauform' not in lines['CH-9']['text'], 'Attributes not as text in their own offer: %s' % lines['CH-5'])
    offer = lines['CH-5']['text']
    check('<p>Kalt &lt; warm<br>Leise</p>' in offer, 'Plain description not sanitized before it became a paragraph: %s' % offer)
    check('<table><tr><td>Tabelle Ozelot</td></tr></table><img src="https://cdn.example.test/e.jpg">' in offer and '<table><tr><td>Hersteller Tabelle</td></tr></table>' in offer, 'eBay or manufacturer text lost its table or picture: %s' % offer)
    check('<p>Shop <strong>Text</strong></p>' in offer, 'Shop text not kept as rich text: %s' % offer)
    for part in ['<script', 'alert(1)', 'onclick', 'onmouseover', '<iframe']:
        check(part not in offer, 'Unsafe markup in the offer: %s' % part)
    print('PASS: %d eBay offer line checks' % checks)
finally:
    site.close()
