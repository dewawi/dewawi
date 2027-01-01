<?php

// Run with: python3 tests/install/import-db.py (disposable MariaDB with the real installation).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (!isset($argv[1], $argv[2])) { echo "SKIP: run python3 tests/install/import-db.py\n"; exit; }
$work = realpath($argv[2]);
if (!$work || !str_starts_with($work, '/tmp/dewawi-install-db-') || $argv[1] !== $work . '/mysql.sock') {
    throw new RuntimeException('Only isolated test sockets are accepted');
}
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function (string $class) use ($root): void {
    if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) { require_once $path; return; }
    $parts = explode('_', $class);
    if (count($parts) < 3) return;
    $module = array_shift($parts);
    $base = $module === 'Application' ? '/application/' : '/application/modules/' . strtolower($module) . '/';
    $path = $root . $base . strtolower(array_shift($parts)) . 's/' . implode('/', $parts) . '.php';
    if (is_file($path)) require_once $path;
});
require_once $root . '/application/modules/admin/controllers/ClientController.php';

// A new tenant through the real Admin > Mandanten > Neu path (addAction with its transaction and afterCreate), started
// from the installation tenant and from another tenant: every default is created for the new tenant, text blocks
// included, its template and warehouse named in the language of who creates it (VM-206); no other tenant changes, and a
// failure leaves nothing behind.
class ClientTestAdapter extends Zend_Db_Adapter_Pdo_Mysql
{
    public bool $failWarehouse = false;
    public function insert($table, array $bind)
    {
        if ($this->failWarehouse && $table === 'warehouse') throw new RuntimeException('Simulated failure at the last default');
        return parent::insert($table, $bind);
    }
}

class ClientTestFlashMessenger extends Zend_Controller_Action_Helper_Abstract
{
    public function getName() { return 'FlashMessenger'; }
    public function addMessage($message) { return $this; }
}

class ClientTestController extends Admin_ClientController
{
    public function init()
    {
        $this->_user = Zend_Registry::get('User');
        // The application's view helpers, as the real views have them (translate from DEEC_Translate).
        $this->view = new Zend_View();
        $this->view->addHelperPath(dirname(__DIR__, 2) . '/application/views/helpers', 'Zend_View_Helper');
    }
}

$adapter = new ClientTestAdapter(['host' => 'localhost', 'unix_socket' => $argv[1], 'username' => 'root', 'password' => '', 'dbname' => 'install_success', 'charset' => 'utf8mb4']);
Zend_Db_Table::setDefaultAdapter($adapter);
Zend_Registry::set('User', ['id' => 1, 'clientid' => 1, 'admin' => 1, 'systemoperator' => 1, 'activated' => 1, 'deleted' => 0]);
Zend_Registry::set('Zend_Locale', new Zend_Locale('de_DE'));
Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());
Zend_Auth::getInstance()->getStorage()->write((object)['id' => 1]);
Zend_Controller_Front::getInstance()->setControllerDirectory(['default' => $root . '/application/controllers', 'admin' => $root . '/application/modules/admin/controllers']);
Zend_Controller_Front::getInstance()->getRouter()->addDefaultRoutes();
Zend_Controller_Action_HelperBroker::addHelper(new ClientTestFlashMessenger());
Zend_Controller_Action_HelperBroker::getStaticHelper('redirector')->setExit(false);

$checks = 0;
function verify(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}

$tables = ['category', 'config', 'currency', 'filename', 'increment', 'language', 'taxrate', 'template', 'textblock', 'uom', 'warehouse'];
function snapshot(array $tables): array
{
    global $adapter;
    $all = ['client' => $adapter->fetchAll('SELECT * FROM client ORDER BY id')];
    // Rows in a fixed order without assuming an id column (config and increment are keyed by the tenant).
    foreach ($tables as $table) {
        $rows = $adapter->fetchAll("SELECT * FROM `$table`");
        usort($rows, static fn(array $a, array $b): int => strcmp(json_encode($a), json_encode($b)));
        $all[$table] = $rows;
    }
    return $all;
}
function others(array $snapshot, int $newId): array
{
    foreach ($snapshot as $table => $rows) {
        $snapshot[$table] = array_values(array_filter($rows, static fn(array $row): bool => (int)($table === 'client' ? $row['id'] : $row['clientid']) !== $newId));
    }
    return $snapshot;
}
// The interface language of who creates the tenant, with the admin catalog the request loads.
function locale(string $code): void
{
    $translate = new DEEC_Translate($code);
    $translate->loadModule('admin');
    Zend_Registry::set('DEEC_Translate', $translate);
    Zend_Registry::set('Zend_Locale', new Zend_Locale($code));
}
function addTenant(int $current): void
{
    Zend_Registry::set('Client', ['id' => $current]);
    $request = new Zend_Controller_Request_Http();
    $request->setModuleName('admin')->setControllerName('client')->setActionName('add');
    $controller = new ClientTestController($request, new Zend_Controller_Response_Http());
    $controller->addAction();
}

$expected = $adapter->fetchAll("SELECT module, controller, section, ordering, text FROM textblock WHERE clientid = 1 AND id BETWEEN 1 AND 16 ORDER BY module, controller, section");
verify(count($expected) === 16, 'The installation holds its 16 default text blocks');
$names = ['de_DE' => ['Neuer Mandant', 'Vorlage', 'Hauptlager'], 'en_US' => ['New tenant', 'Template', 'Main warehouse']];
foreach ([[1, 'de_DE'], [7, 'en_US']] as [$current, $code]) {
    locale($code);
    $before = snapshot($tables);
    $top = (int)$adapter->fetchOne('SELECT IFNULL(MAX(id), 0) FROM client');
    try {
        addTenant($current);
    } catch (Throwable $error) {
        verify(false, "Creating a tenant from tenant $current failed: " . get_class($error) . ': ' . $error->getMessage());
    }
    $new = (int)$adapter->fetchOne('SELECT MAX(id) FROM client');
    verify($new > $top, "A new tenant row exists (from tenant $current)");
    foreach ($tables as $table) verify((int)$adapter->fetchOne("SELECT COUNT(*) FROM `$table` WHERE clientid = ?", [$new]) > 0, "The new tenant has its $table (from tenant $current)");
    $blocks = $adapter->fetchAll('SELECT module, controller, section, ordering, text FROM textblock WHERE clientid = ? ORDER BY module, controller, section', [$new]);
    verify($blocks === $expected, "The new tenant gets the 16 default text blocks (from tenant $current, " . count($blocks) . ' found)');
    $named = [$adapter->fetchOne('SELECT company FROM client WHERE id = ?', [$new]), ...$adapter->fetchCol('SELECT description FROM template WHERE clientid = ?', [$new])];
    $warehouse = $adapter->fetchRow('SELECT title, description FROM warehouse WHERE clientid = ?', [$new]);
    verify($named === array_slice($names[$code], 0, 2) && $warehouse === ['title' => $names[$code][2], 'description' => $names[$code][2]],
        "Name, template and warehouse in $code: " . json_encode([$named, $warehouse], JSON_UNESCAPED_UNICODE));
    verify((int)$adapter->fetchOne("SELECT COUNT(*) FROM config WHERE clientid = ? AND language = 'de_DE'", [$new]) === 1, "The tenant language stays de_DE ($code)");
    verify(others(snapshot($tables), $new) === $before, "No other tenant changed (from tenant $current)");
}

// A failure at the last default rolls the whole creation back: no tenant and no default of it remain.
$before = snapshot($tables);
$adapter->failWarehouse = true;
try {
    addTenant(1);
    verify(false, 'The simulated failure was not raised');
} catch (RuntimeException $error) {
    verify($error->getMessage() === 'Simulated failure at the last default', 'The creation failed for the simulated reason: ' . $error->getMessage());
}
$adapter->failWarehouse = false;
verify(snapshot($tables) === $before, 'A failed creation leaves no tenant and no default behind');

echo 'PASS: ' . $checks . " tenant creation checks on isolated MariaDB (defaults with text blocks, names in de_DE and en_US, from two tenants, other tenants unchanged, rollback)\n";
