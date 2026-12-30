"""Attributes of the eBay export against a temporary database.

Run with: python3 -B tests/ebay/attributes-db.py (temporary MariaDB, synthetic data only).
An eBay offer lists the item's attributes, also those without a group or in a group without a title. Attributes of
deleted groups, of another tenant and the internal marker of the technical selection (whatever its spelling) stay out."""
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
require $argv[1] . '/application/modules/items/services/AttributeVisibility.php';
require $argv[1] . '/application/modules/items/services/BergcoldAttributes.php';
require $argv[1] . '/application/modules/items/services/AttributeConditions.php';
require $argv[1] . '/application/modules/items/services/ItemText.php';
require $argv[1] . '/application/modules/items/services/AttributeTitles.php';
require $argv[1] . '/library/eBay/ebay.php';
set_include_path($argv[1] . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function(string $class): void { if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) require_once $path; });
// The readers of conditions and titles use the application's adapter, as when DEEC_Ebay runs the export.
Zend_Db_Table::setDefaultAdapter(Zend_Db::factory('Pdo_Mysql', ['unix_socket' => $argv[2], 'username' => 'root', 'password' => '', 'dbname' => 'site', 'charset' => 'utf8mb4']));
$connection = mysqli_connect(null, 'root', '', 'site', 0, $argv[2]);
echo json_encode(array_column((new eBay(1))->getAttributes($connection, (int)$argv[3]) ?: [], 'title'));
'''

site = Site()
try:
    site.sql("""
INSERT INTO item (id, catid, shopid, title, sku, clientid) VALUES (21, 0, 0, 'Chiller 5 kW', 'CH-5', 1), (22, 0, 0, 'Chiller 9 kW', 'CH-9', 1);
INSERT INTO itematrset (id, parentid, title, ordering, clientid, deleted) VALUES
  (51, 21, 'Maschinenaufbau', 1, 1, 0), (52, 21, 'Alt', 2, 1, 1), (53, 21, '', 3, 1, 0);
INSERT INTO itematr (parentid, itemid, atrsetid, title, description, ordering, clientid) VALUES
  (21, 21, 51, 'Bauform', 'Kompakt', 1, 1), (21, 21, 51, 'Auslegungsverfahren', 'bergcold', 2, 1),
  (21, 21, 0, ' auslegungsVERFAHREN ', 'bergcold', 3, 1), (21, 21, 0, 'Gewicht', '80 kg', 4, 1),
  (21, 21, 52, 'Altwert', 'x', 5, 1), (21, 21, 0, 'Fremd', 'y', 6, 2), (21, 21, 53, 'Schall', '52 dB', 7, 1),
  (22, 22, 0, 'Gewicht', '90 kg', 1, 1);
""")
    probe = lambda item: json.loads(subprocess.run(['php', '-r', PROBE, str(ROOT), site.socket, str(item)], capture_output=True, text=True, check=True).stdout)
    check(probe(21) == ['Bauform', 'Gewicht', 'Schall'], 'eBay attributes wrong: %s' % probe(21))
    check(probe(22) == ['Gewicht'], 'Attributes of another item exported: %s' % probe(22))
    print('PASS: %d eBay attribute checks' % checks)
finally:
    site.close()
