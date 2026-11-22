<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$socket = $argv[1] ?? '';
if (!preg_match('~^/tmp/dewawi-deletion-db-[a-zA-Z0-9_]+/mysql.sock$~D', $socket) || filetype($socket) !== 'socket') throw new RuntimeException('Use the isolated database.py runner');
error_reporting(E_ALL & ~E_DEPRECATED);
require_once dirname(__DIR__) . '/security/fixtures/tenant-access.php';
require_once $root . '/application/controllers/helpers/Access.php';
foreach (['contacts/Contact', 'items/Item', 'items/Ledger', 'items/Stockplanning', 'sales/Quote', 'admin/User', 'admin/Page', 'admin/Category', 'admin/Menu', 'admin/Menuitem', 'admin/Tag', 'admin/Slide', 'processes/Process'] as $path) {
	[$module, $name] = explode('/', $path);
	require_once $root . '/application/modules/' . $module . '/controllers/' . $name . 'Controller.php';
}
Zend_Controller_Action_HelperBroker::addHelper(new Application_Controller_Action_Helper_Access());
Zend_Controller_Action_HelperBroker::addHelper(new TenantAccessFlash());
Zend_Controller_Action_HelperBroker::getStaticHelper('json')->suppressExit = true;
Zend_Layout::startMvc();
$directories = [];
foreach (['contacts', 'items', 'sales', 'admin', 'processes'] as $module) $directories[$module] = $root . '/application/modules/' . $module . '/controllers';
Zend_Controller_Front::getInstance()->setControllerDirectory($directories);
$pdo = new PDO('mysql:unix_socket=' . $socket, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE DATABASE deletion_cascades');
$pdo->exec('USE deletion_cascades');
$pdo->exec(file_get_contents($root . '/install/config/structure.sql'));
$pdo = null;
class CascadeAdapter extends Zend_Db_Adapter_Pdo_Mysql
{
	public function query($sql, $bind = [])
	{
		try { return parent::query($sql, $bind); }
		catch (Throwable $e) { fwrite(STDERR, $e->getMessage() . "\n"); throw $e; }
	}
}
$db = new CascadeAdapter(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '', 'dbname' => 'deletion_cascades']);
$db->query('SET sql_mode = "NO_AUTO_VALUE_ON_ZERO"');
Zend_Db_Table::setDefaultAdapter($db);
Zend_Registry::set('User', ['id' => 42, 'clientid' => 70, 'admin' => 1]);
Zend_Registry::set('Client', ['id' => 70, 'parentid' => 0]);
$checks = 0;
function cascadeCheck(bool $ok, string $message): void { global $checks; if (!$ok) throw new RuntimeException($message); $checks++; }
function fixtureRow(string $table, int $id, array $data = []): void { global $db; $db->insert($table, $data + ['id' => $id] + ($table === 'client' ? [] : ['clientid' => 70])); }
function deleted(string $table, int $id): int { global $db; return (int)$db->fetchOne('SELECT deleted FROM ' . $db->quoteIdentifier($table) . ' WHERE id = ?', [$id]); }
trait CascadeInit
{
	public function init() { $this->_user = Zend_Registry::get('User'); $this->_flashMessenger = $this->_helper->FlashMessenger; }
}
class CascadeContactController extends Contacts_ContactController { use CascadeInit; }
class CascadeItemController extends Items_ItemController { use CascadeInit; }
class CascadeLedgerController extends Items_LedgerController { use CascadeInit; }
class CascadePlanningController extends Items_StockplanningController { use CascadeInit; }
class CascadeQuoteController extends Sales_QuoteController { use CascadeInit; }
class CascadeProcessController extends Processes_ProcessController { use CascadeInit; }
class CascadeUserController extends Admin_UserController { use CascadeInit; }
class CascadePageController extends Admin_PageController { use CascadeInit; }
class CascadeCategoryController extends Admin_CategoryController { use CascadeInit; }
class CascadeMenuController extends Admin_MenuController { use CascadeInit; }
class CascadeMenuitemController extends Admin_MenuitemController { use CascadeInit; }
class CascadeTagController extends Admin_TagController { use CascadeInit; }
class CascadeSlideController extends Admin_SlideController { use CascadeInit; }
class CascadeFailContactController extends CascadeContactController
{
	protected function afterDelete(int $id, array $row): void { parent::afterDelete($id, $row); throw new RuntimeException('Injected cascade failure'); }
}
class CascadeRequest extends Zend_Controller_Request_Http
{
	public string $body = '';
	public function getRawBody() { return $this->body; }
	public function getHeader($name) { return strtolower($name) === 'content-type' ? 'application/json' : parent::getHeader($name); }
}
function cascadeDelete(string $module, string $name, array $ids, string $class): array
{
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$request = new CascadeRequest();
	$request->setModuleName($module)->setControllerName($name)->setActionName('delete');
	$request->body = json_encode(['id' => $ids]);
	$response = new Zend_Controller_Response_Http();
	Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
	(new $class($request, $response))->deleteAction();
	return json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
}
fixtureRow('client', 70);
fixtureRow('client', 71, ['parentid' => 70]);
fixtureRow('permission', 1, ['userid' => 42, 'contacts' => '{"contact":["delete","view"]}', 'items' => '{"item":["delete","view"]}', 'sales' => '{"quote":["delete","view"]}', 'processes' => '{"process":["delete","view"]}']);
fixtureRow('contact', 10, ['contactid' => 10010]);
fixtureRow('contact', 20, ['contactid' => 10020]);
fixtureRow('contact', 30, ['contactid' => 10030]);
fixtureRow('quote', 20, ['contactid' => 10020, 'clientid' => 71]);
foreach (['address', 'phone', 'internet', 'bankaccount', 'contactperson', 'comment'] as $table) {
	fixtureRow($table, 100, ['parentid' => 10, 'module' => 'contacts', 'controller' => 'contact']);
	fixtureRow($table, 101, ['parentid' => 10, 'module' => 'contacts', 'controller' => 'contact', 'clientid' => 99]);
	fixtureRow($table, 102, ['parentid' => 30, 'module' => 'contacts', 'controller' => 'contact']);
}
fixtureRow('email', 100, ['parentid' => 10, 'module' => 'contacts', 'controller' => 'contact']);
fixtureRow('email', 101, ['parentid' => 100, 'module' => 'contacts', 'controller' => 'contactperson']);
fixtureRow('tagentity', 100, ['tagid' => 1, 'entityid' => 10, 'module' => 'contacts', 'controller' => 'contact']);
$result = cascadeDelete('contacts', 'contact', [10, 20], CascadeContactController::class);
cascadeCheck($result['deletedIds'] === [10] && $result['blockedIds'] === [20], 'Contact reference in child tenant failed to block mixed deletion');
foreach (['address', 'phone', 'internet', 'bankaccount', 'contactperson', 'comment', 'email', 'tagentity'] as $table) cascadeCheck(deleted($table, 100) === 1, 'Contact cascade missing: ' . $table);
cascadeCheck(deleted('email', 101) === 1 && deleted('address', 101) === 0, 'Nested email cascade or foreign-tenant protection failed');
$result = cascadeDelete('contacts', 'contact', [30], CascadeFailContactController::class);
cascadeCheck(!$result['ok'] && $result['deletedIds'] === [] && deleted('contact', 30) === 0 && deleted('address', 102) === 0, 'Contact cascade did not roll back atomically');
fixtureRow('item', 10, ['title' => 'Fixture', 'sku' => 'TEST-10']);
fixtureRow('item', 11, ['parentid' => 10, 'title' => 'Variant', 'sku' => 'TEST-11']);
fixtureRow('ebaylisting', 10, ['itemid' => 11, 'accountid' => 1]);
fixtureRow('slug', 10, ['entityid' => 11, 'module' => 'shops', 'controller' => 'item', 'shopid' => 1, 'parentid' => 0, 'slug' => 'test']);
$result = cascadeDelete('items', 'item', [10, 11], CascadeItemController::class);
cascadeCheck($result['deletedIds'] === [11] && $result['blockedIds'] === [10], 'Item hierarchy deletion changed');
cascadeCheck(deleted('ebaylisting', 10) === 1 && deleted('slug', 10) === 1, 'Item listing/slug hook lost an effect');
fixtureRow('item', 12, ['title' => 'Stock fixture', 'sku' => 'TEST-12']);
fixtureRow('warehouse', 1, ['title' => 'Fixture']);
fixtureRow('itemstock', 1, ['itemid' => 12, 'warehouseid' => 1, 'quantity' => 5]);
fixtureRow('ledger', 1, ['itemid' => 12, 'warehouseid' => 1, 'quantity' => 5, 'type' => 'inflow', 'reason' => 'receipt', 'ledgerdate' => '2026-11-20 10:00:00']);
$result = cascadeDelete('items', 'ledger', [1, 1], CascadeLedgerController::class);
cascadeCheck($result['deletedIds'] === [1] && (float)$db->fetchOne('SELECT quantity FROM itemstock WHERE id = 1') === 0.0, 'Ledger stock reversal missing or duplicated');
cascadeDelete('items', 'ledger', [1], CascadeLedgerController::class);
cascadeCheck((float)$db->fetchOne('SELECT quantity FROM itemstock WHERE id = 1') === 0.0, 'Repeated ledger deletion reversed stock again');
fixtureRow('stockplanning', 1, ['itemid' => 12, 'warehouseid' => 1, 'type' => 'incoming', 'quantity' => 10, 'fulfilled' => 5, 'status' => 'completed']);
fixtureRow('ledger', 2, ['itemid' => 12, 'warehouseid' => 1, 'quantity' => 5, 'type' => 'inflow', 'reason' => 'receipt', 'ledgerdate' => '2026-11-20 10:00:00', 'referencemodule' => 'items', 'referencetype' => 'stockplanning', 'referenceid' => 1]);
$db->update('itemstock', ['quantity' => 5], ['id = ?' => 1]);
$result = cascadeDelete('items', 'ledger', [2], CascadeLedgerController::class);
cascadeCheck($result['deletedIds'] === [2] && (float)$db->fetchOne('SELECT fulfilled FROM stockplanning WHERE id = 1') === 0.0 && $db->fetchOne('SELECT status FROM stockplanning WHERE id = 1') === 'planned', 'Ledger fulfillment reversal was not applied');
cascadeCheck((float)$db->fetchOne('SELECT incoming FROM itemstock WHERE id = 1') === 10.0, 'Ledger reversal did not resynchronize incoming stock');
$result = cascadeDelete('items', 'stockplanning', [1], CascadePlanningController::class);
cascadeCheck($result['deletedIds'] === [] && $result['blockedIds'] === [1], 'Active planning became deletable');
$db->update('stockplanning', ['status' => 'draft'], ['id = ?' => 1]);
$result = cascadeDelete('items', 'stockplanning', [1], CascadePlanningController::class);
cascadeCheck($result['deletedIds'] === [1], 'Draft planning deletion failed');
foreach (['quote' => [50, 51], 'process' => [60, 61]] as $table => $ids) {
	foreach ($ids as $id) {
		fixtureRow($table, $id, $table === 'quote' && $id === 51 ? ['quoteid' => 10051] : []);
		fixtureRow($table . 'pos', $id, ['parentid' => $id]);
	}
	$class = $table === 'quote' ? CascadeQuoteController::class : CascadeProcessController::class;
	$module = $table === 'quote' ? 'sales' : 'processes';
	$result = cascadeDelete($module, $table, $ids, $class);
	cascadeCheck(in_array($ids[0], $result['deletedIds'], true) && deleted($table . 'pos', $ids[0]) === 1, 'Document/operation positions were not deleted with their parent');
	if ($table === 'quote') cascadeCheck($result['blockedIds'] === [51] && deleted('quotepos', 51) === 0, 'Issued document or positions changed');
}
fixtureRow('user', 42, ['username' => 'actor']);
fixtureRow('user', 43, ['username' => 'target']);
fixtureRow('permission', 43, ['userid' => 43]);
$result = cascadeDelete('admin', 'user', [42, 43], CascadeUserController::class);
cascadeCheck($result['deletedIds'] === [43] && $result['blockedIds'] === [42] && deleted('permission', 43) === 1, 'User self-protection or permission cascade failed');
fixtureRow('page', 1, ['shopid' => 1]);
fixtureRow('slug', 20, ['entityid' => 1, 'module' => 'shops', 'controller' => 'page', 'shopid' => 1, 'parentid' => 0, 'slug' => 'page']);
$result = cascadeDelete('admin', 'page', [1], CascadePageController::class);
cascadeCheck($result['deletedIds'] === [1] && deleted('slug', 20) === 1, 'Page slug hook was skipped');
fixtureRow('slide', 1, ['shopid' => 1]);
fixtureRow('media', 1, ['parentid' => 1, 'module' => 'shops', 'controller' => 'slide']);
$result = cascadeDelete('admin', 'slide', [1], CascadeSlideController::class);
cascadeCheck($result['deletedIds'] === [1] && deleted('media', 1) === 1, 'Slide media metadata hook was skipped');
echo 'PASS: ' . $checks . " real-schema contact, nested email, tags, item, stock, document, user and CMS deletion checks\n";
