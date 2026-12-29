<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$socket = $argv[1] ?? '';
if (!preg_match('~^/tmp/dewawi-deletion-db-[a-zA-Z0-9_]+/mysql.sock$~D', $socket) || filetype($socket) !== 'socket') throw new RuntimeException('Use the isolated database.py runner');
error_reporting(E_ALL & ~E_DEPRECATED);
require_once dirname(__DIR__) . '/security/fixtures/tenant-access.php';
require_once $root . '/application/controllers/helpers/Access.php';
foreach (['contacts/Contact', 'items/Item', 'items/Ledger', 'items/Stockplanning', 'sales/Quote', 'sales/Deliveryorder', 'admin/User', 'admin/Page', 'admin/Category', 'admin/Menu', 'admin/Menuitem', 'admin/Tag', 'admin/Slide', 'processes/Process'] as $path) {
	[$module, $name] = explode('/', $path);
	require_once $root . '/application/modules/' . $module . '/controllers/' . $name . 'Controller.php';
}
Zend_Controller_Action_HelperBroker::addHelper(new Application_Controller_Action_Helper_Access());
Zend_Controller_Action_HelperBroker::addHelper(new TenantAccessFlash());
Zend_Controller_Action_HelperBroker::getStaticHelper('json')->suppressExit = true;
Zend_Layout::startMvc();
$directories = ['default' => $root . '/application/controllers'];
foreach (['contacts', 'items', 'sales', 'admin', 'processes', 'purchases'] as $module) $directories[$module] = $root . '/application/modules/' . $module . '/controllers';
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
// Bootstrap registers the catalogue; controllers read it for their not-found messages.
Zend_Registry::set('DEEC_Translate', new DEEC_Translate('en_US'));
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
	$state = new Application_Plugin_State();
	$state->setResponse($response);
	$state->preDispatch($request);
	cascadeCheck($request->getControllerName() === $name, 'State plugin rejected a JSON batch before the locked per-row checks');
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
// Booked since the stock is kept (VM-33): the stock row exists from the first booking on.
fixtureRow('itemstock', 1, ['itemid' => 12, 'warehouseid' => 1, 'quantity' => 5, 'created' => '2026-11-20 10:00:00']);
fixtureRow('ledger', 1, ['itemid' => 12, 'warehouseid' => 1, 'quantity' => 5, 'type' => 'inflow', 'reason' => 'receipt', 'ledgerdate' => '2026-11-20 10:00:00', 'created' => '2026-11-20 10:00:00']);
$result = cascadeDelete('items', 'ledger', [1, 1], CascadeLedgerController::class);
cascadeCheck($result['deletedIds'] === [1] && (float)$db->fetchOne('SELECT quantity FROM itemstock WHERE id = 1') === 0.0, 'Ledger stock reversal missing or duplicated');
cascadeDelete('items', 'ledger', [1], CascadeLedgerController::class);
cascadeCheck((float)$db->fetchOne('SELECT quantity FROM itemstock WHERE id = 1') === 0.0, 'Repeated ledger deletion reversed stock again');
fixtureRow('stockplanning', 1, ['itemid' => 12, 'warehouseid' => 1, 'type' => 'incoming', 'quantity' => 10, 'fulfilled' => 5, 'status' => 'completed']);
fixtureRow('ledger', 2, ['itemid' => 12, 'warehouseid' => 1, 'quantity' => 5, 'type' => 'inflow', 'reason' => 'receipt', 'ledgerdate' => '2026-11-20 10:00:00', 'referencemodule' => 'items', 'referencetype' => 'stockplanning', 'referenceid' => 1, 'created' => '2026-11-20 10:00:00']);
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
fixtureRow('contact', 40, ['contactid' => 10040]);
fixtureRow('page', 2001);
// Draft blocks belong to a page draft (pagedraftblock_draft).
fixtureRow('pagedraft', 2001, ['pageid' => 2001, 'data' => '{}', 'basehash' => str_repeat('0', 64)]);
$db->update('permission', ['default' => '{"comment":["delete"]}', 'sales' => json_encode(array_fill_keys(['quote', 'salesorder', 'invoice', 'creditnote', 'reminder'], ['delete'])), 'purchases' => '{"quoterequest":["delete"],"purchaseorder":["delete"]}'], ['id = ?' => 1]);
require_once $root . '/application/controllers/TrashController.php';
$targets = DEEC_Controller_Action::getDeleteTargets();
foreach ($targets as $module => $names) foreach ($names as $name) {
	if (in_array($module, ['tasks', 'campaigns'], true) || in_array($name, ['deliveryorder', 'inquiry'], true)) continue;
	$targetId = $module === 'items' && $name === 'tag' ? 2100 : 2000;
	$class = ($module === 'default' ? '' : ucfirst($module) . '_') . ucfirst($name) . 'Controller';
	$file = $root . '/application/' . ($module === 'default' ? '' : 'modules/' . $module . '/') . 'controllers/' . ucfirst($name) . 'Controller.php';
	require_once $file;
	$testClass = 'CascadeTarget_' . $class;
	eval('class ' . $testClass . ' extends ' . $class . ' { use CascadeInit; }');
	$method = new ReflectionMethod($class, 'deleteAction');
	cascadeCheck($method->getDeclaringClass()->getName() === DEEC_Controller_Action::class, 'Migrated route bypasses the common pipeline: ' . $module . '/' . $name);
	$modelClass = $module === 'admin' && in_array($name, ['pageblock', 'pagedraftblock'], true) ? 'Application_Model_DbTable_' . ucfirst($name) : DEEC_Util::dbTableClassFromModuleController($module, $name);
	if ($module === 'items' && $name === 'tag') $modelClass = Application_Model_DbTable_Tagentity::class;
	$model = new $modelClass();
	$table = $model->info(Zend_Db_Table_Abstract::NAME);
	$data = [];
	if ($module === 'contacts' && $name !== 'contact' || $module === 'default') $data = ['parentid' => 40, 'module' => 'contacts', 'controller' => 'contact'];
	if ($name === 'tag' && $module === 'contacts') $data = ['entityid' => 40, 'tagid' => 1, 'module' => 'contacts', 'controller' => 'contact'];
	if ($module === 'items' && $name === 'tag') $data = ['entityid' => 12, 'tagid' => 1, 'module' => 'items', 'controller' => 'item'];
	if ($name === 'pageblock') $data = ['pageid' => 2001, 'type' => 'text'];
	if ($name === 'pagedraftblock') $data = ['draftid' => 2001, 'pageid' => 2001, 'type' => 'text'];
	if ($name === 'uom') $data = ['default' => 0];
	if ($name === 'user') $data = ['username' => 'target-pipeline'];
	if (in_array($name, ['ledger', 'stockplanning'], true)) $data = ['itemid' => 12, 'warehouseid' => 1, 'quantity' => 1, 'type' => $name === 'ledger' ? 'inflow' : 'incoming'];
	if ($name === 'ledger') $data += ['reason' => 'receipt', 'ledgerdate' => '2026-11-20 10:00:00', 'created' => '2026-11-20 10:00:00'];
	// The stock holds the receipt taken back below, once directly and once through the trash route.
	if ($name === 'ledger') $db->update('itemstock', ['quantity' => 2], ['id = ?' => 1]);
	if ($name === 'stockplanning') $data += ['status' => 'draft', 'fulfilled' => 0];
	if ($name === 'itemlist') $db->update('item', ['deleted' => 0], ['id = ?' => $targetId]);
	fixtureRow($table, $targetId, $data);
	$result = cascadeDelete($module, $name, [$targetId], $testClass);
	cascadeCheck($result['deletedIds'] === [$targetId] && deleted($table, $targetId) === 1, 'Migrated direct target failed: ' . $module . '/' . $name);
	$db->update($table, ['deleted' => 0], ['id = ?' => $targetId]);
	$request = new CascadeRequest();
	$request->setModuleName('default')->setControllerName('trash')->setActionName('add');
	$request->body = json_encode(['module' => $module, 'controller' => $name, 'id' => [$targetId]]);
	$response = new Zend_Controller_Response_Http();
	Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
	(new TrashController($request, $response))->addAction();
	cascadeCheck($request->getModuleName() === $module && $request->getControllerName() === $name && $request->getActionName() === 'delete', 'Compatibility route did not forward to its authorized target');
	(new $testClass($request, $response))->deleteAction();
	$result = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
	cascadeCheck($result['deletedIds'] === [$targetId] && deleted($table, $targetId) === 1, 'Compatibility route lost the shared pipeline result');
	if ($name === 'itemlist') cascadeCheck(deleted('item', $targetId) === 0, 'Item-list deletion changed an unrelated item');
}
class CascadeItemTagController extends Items_TagController
{
	use CascadeInit;
	protected function afterDelete(int $id, array $row): void { $this->getDb()->getAdapter()->insert('itemtageffect', ['recordid' => $id]); }
}
$db->query('CREATE TABLE itemtageffect (id INT AUTO_INCREMENT PRIMARY KEY, recordid INT NOT NULL) ENGINE=InnoDB');
fixtureRow('item', 99, ['clientid' => 99, 'sku' => 'foreign']);
foreach ([2101 => [], 2102 => ['module' => 'contacts', 'controller' => 'contact'], 2103 => ['ordering' => 9], 2104 => ['clientid' => 99], 2105 => ['entityid' => 99], 2106 => ['ordering' => 20], 2107 => ['entityid' => 40, 'ordering' => 99]] as $id => $data) fixtureRow('tagentity', $id, $data + ['module' => 'items', 'controller' => 'item', 'entityid' => 12, 'tagid' => 1, 'ordering' => 4]);
$catalogBefore = $db->fetchAll('SELECT * FROM tag ORDER BY id');
$result = cascadeDelete('items', 'tag', [2101, 2102, 2104, 2105, 2999], CascadeItemTagController::class);
cascadeCheck($result['deletedIds'] === [2101] && $result['blockedIds'] === [2102, 2104, 2105, 2999], 'Item tag mixed SQL selection bypassed parent/context/tenant checks');
cascadeCheck((int)$db->fetchOne('SELECT COUNT(*) FROM itemtageffect') === 1 && $catalogBefore === $db->fetchAll('SELECT * FROM tag ORDER BY id'), 'Item tag hook count or tag catalog changed');
cascadeCheck((int)$db->fetchOne('SELECT ordering FROM tagentity WHERE id = 2103') === 1 && (int)$db->fetchOne('SELECT ordering FROM tagentity WHERE id = 2106') === 2 && (int)$db->fetchOne('SELECT ordering FROM tagentity WHERE id = 2107') === 99, 'Item tag reorder escaped its item context');
foreach ([2102, 2104, 2105] as $id) cascadeCheck(deleted('tagentity', $id) === 0, 'Blocked item tag SQL row changed');
cascadeDelete('items', 'tag', [2101], CascadeItemTagController::class);
cascadeCheck((int)$db->fetchOne('SELECT COUNT(*) FROM itemtageffect') === 1, 'Repeated item tag deletion duplicated a hook');
$db->query("CREATE TRIGGER reject_item_tag BEFORE UPDATE ON tagentity FOR EACH ROW BEGIN IF NEW.id = 2103 AND NEW.deleted = 1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Injected item tag failure'; END IF; END");
$tagSnapshot = $db->fetchAll('SELECT * FROM tagentity ORDER BY id');
$result = cascadeDelete('items', 'tag', [2106, 2103], CascadeItemTagController::class);
cascadeCheck(!$result['ok'] && $result['deletedIds'] === [] && $tagSnapshot === $db->fetchAll('SELECT * FROM tagentity ORDER BY id') && (int)$db->fetchOne('SELECT COUNT(*) FROM itemtageffect') === 1, 'Item tag SQL failure did not roll back deletion, ordering and hooks');
$db->query('DROP TRIGGER reject_item_tag');
require_once $root . '/application/modules/items/controllers/PositionsetController.php';
require_once $root . '/application/modules/items/controllers/helpers/OrderingSet.php';
Zend_Controller_Action_HelperBroker::addHelper(new Application_Controller_Action_Helper_OrderingSet());
class CascadeItemSetController extends Items_PositionsetController { use CascadeInit; }
foreach (['atr', 'opt'] as $type) {
	$table = 'item' . $type;
	fixtureRow($table . 'set', 3000, ['parentid' => 12, 'ordering' => 1]);
	fixtureRow($table . 'set', 3001, ['parentid' => 12, 'ordering' => 3]);
	fixtureRow($table, 3000, ['parentid' => 12, $type . 'setid' => 3000, 'ordering' => 1, 'masterid' => 0]);
	$db->query("CREATE TRIGGER reject_{$type} BEFORE UPDATE ON {$table}set FOR EACH ROW BEGIN IF NEW.id = 3000 AND NEW.deleted = 1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Injected set failure'; END IF; END");
	$request = new Zend_Controller_Request_Http();
	$request->setModuleName('items')->setControllerName('positionset')->setActionName('delete')->setParams(['parent' => 'item', 'type' => $type, 'parentid' => 12])->setPost(['id' => 3000, 'parentid' => 12, 'delete' => 'Yes']);
	$response = new Zend_Controller_Response_Http();
	Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
	(new CascadeItemSetController($request, $response))->deleteAction();
	$failed = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
	cascadeCheck($response->getHttpResponseCode() === 500 && !$failed['ok'], 'Injected set failure was not returned as structured JSON');
	cascadeCheck(deleted($table, 3000) === 0 && deleted($table . 'set', 3000) === 0 && $failed['ok'] === false, 'Failed item group deletion committed positions or emitted success');
	$db->query('DROP TRIGGER reject_' . $type);
	$response->setHttpResponseCode(200);
	(new CascadeItemSetController($request, $response))->deleteAction();
	$result = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
	cascadeCheck($result['ok'] && $result['id'] === 3000 && $result['reloadPositions'] && deleted($table, 3000) === 1 && deleted($table . 'set', 3000) === 1, 'Atomic item group deletion lost legacy response or child deletion');
	cascadeCheck((int)$db->fetchOne('SELECT ordering FROM ' . $table . 'set WHERE id = 3001') === 1, 'Item group ordering was not normalized');
}
class CascadeDeliveryorderController extends Sales_DeliveryorderController
{
	use CascadeInit;
	protected function beforeDelete(int $id, array $row): void { throw new LogicException('Blocked delivery order reached beforeDelete'); }
	protected function afterDelete(int $id, array $row): void { throw new LogicException('Blocked delivery order reached afterDelete'); }
}
$db->update('permission', ['sales' => json_encode(['deliveryorder' => ['delete']])], ['id = ?' => 1]);
foreach ([5000 => [], 5001 => ['deliveryorderid' => 1005001], 5002 => ['completed' => 1], 5003 => ['cancelled' => 1], 5004 => ['clientid' => 99]] as $id => $data) {
	fixtureRow('deliveryorder', $id, $data);
	fixtureRow('deliveryorderpos', $id, ['parentid' => $id]);
}
$snapshot = static function() use ($db): array {
	$rows = [];
	foreach (['deliveryorder', 'deliveryorderpos', 'deliveryorderposset', 'ledger', 'itemstock', 'stockplanning'] as $table) $rows[$table] = $db->fetchAll('SELECT * FROM ' . $db->quoteIdentifier($table) . ' ORDER BY id');
	return $rows;
};
$before = $snapshot();
foreach ([[5000], [5000, 5001, 5002, 5003, 5004, 5999]] as $ids) {
	$result = cascadeDelete('sales', 'deliveryorder', $ids, CascadeDeliveryorderController::class);
	cascadeCheck(!$result['ok'] && $result['deletedIds'] === [] && $result['blockedIds'] === $ids && $snapshot() === $before, 'Delivery-order business denial changed related SQL data');
	cascadeCheck($result['blockedReasons'][5000] === 'MESSAGES_DELIVERYORDER_DELETE_BLOCKED', 'Draft delivery order lost its business denial');
	if (count($ids) > 1) cascadeCheck($result['blockedReasons'][5001] === 'MESSAGES_DOCUMENT_READONLY', 'General document protection was bypassed');
	$request = new CascadeRequest();
	$request->setModuleName('default')->setControllerName('trash')->setActionName('add');
	$request->body = json_encode(['module' => 'sales', 'controller' => 'deliveryorder', 'id' => $ids]);
	$response = new Zend_Controller_Response_Http();
	Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
	(new TrashController($request, $response))->addAction();
	cascadeCheck($request->getControllerName() === 'deliveryorder' && $request->getActionName() === 'delete', 'Delivery-order compatibility request did not reach the business controller');
	(new CascadeDeliveryorderController($request, $response))->deleteAction();
	$result = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
	cascadeCheck($response->getHttpResponseCode() === 200 && !$result['ok'] && $result['deletedIds'] === [] && $result['blockedIds'] === $ids && $snapshot() === $before, 'Delivery-order compatibility denial changed SQL data or returned a server error');
}
echo 'PASS: ' . $checks . " real-schema cascade and migrated direct/compatibility route checks\n";
