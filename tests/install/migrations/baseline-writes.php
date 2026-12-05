<?php

if(PHP_SAPI !== 'cli' || !str_starts_with($argv[1] ?? '', '/tmp/dewawi-migrations-') || ($argv[2] ?? '') !== 'baseline_drift') throw new RuntimeException('Isolated baseline fixture required');
error_reporting(E_ALL & ~E_DEPRECATED);
session_save_path(dirname($argv[1]));
$root = dirname(__DIR__, 3);
set_include_path($root.'/library'.PATH_SEPARATOR.get_include_path());
spl_autoload_register(static function(string $class) use ($root): void {
	if($path = stream_resolve_include_path(str_replace('_', '/', $class).'.php')) { require_once $path; return; }
	$parts = explode('_', $class);
	if(count($parts) < 3) return;
	$module = array_shift($parts);
	$base = $module === 'Application' ? '/application/' : '/application/modules/'.strtolower($module).'/';
	$path = $root.$base.strtolower(array_shift($parts)).'s/'.implode('/', $parts).'.php';
	if(is_file($path)) require_once $path;
});
$adapter = new Zend_Db_Adapter_Pdo_Mysql(['unix_socket' => $argv[1], 'username' => 'root', 'password' => '', 'dbname' => $argv[2], 'charset' => 'utf8']);
$adapter->query("SET SESSION sql_mode='STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
Zend_Db_Table::setDefaultAdapter($adapter);
Zend_Registry::set('User', ['id' => 11]);
Zend_Registry::set('Client', ['id' => 1]);
Zend_Controller_Front::getInstance()->setControllerDirectory(['items' => $root.'/application/modules/items/controllers']);
Zend_Layout::startMvc();
$checks = 0;
function verifyWrite(bool $condition, string $message): void {
	global $checks;
	if(!$condition) throw new RuntimeException($message);
	$checks++;
}
foreach(['item' => ['catid' => 0, 'clientid' => 1], 'slug' => ['shopid' => 0, 'clientid' => 1]] as $table => $data) {
	try { $adapter->insert($table, $data); throw new LogicException('Missing mandatory value accepted: '.$table); }
	catch(Zend_Db_Statement_Exception $e) { verifyWrite(str_contains($e->getMessage(), "doesn't have a default value"), 'Unexpected strict insertion failure'); }
}
$item = new Items_Model_DbTable_Item();
foreach(['create', 'addItem', 'insert'] as $method) {
	$id = (int)$item->$method(['catid' => 0, 'clientid' => 1, 'title' => 'Synthetic '.$method]);
	verifyWrite((int)$adapter->fetchOne('SELECT shopid FROM item WHERE id=?', $id) === 0, 'Missing shop must retain legacy zero semantics: '.$method);
}
$id = $item->create(['catid' => 0, 'shopid' => 77, 'title' => 'Explicit shop']);
$copy = $item->copyById($id);
verifyWrite((int)$adapter->fetchOne('SELECT shopid FROM item WHERE id=?', $copy) === 77, 'Copy must preserve explicit shop');
try { $item->create(['catid' => 0, 'shopid' => null]); throw new LogicException('Explicit NULL shop accepted'); }
catch(Zend_Db_Statement_Exception $e) { verifyWrite(str_contains($e->getMessage(), 'cannot be null'), 'NULL must not become zero'); }
$adapter->insert('currency', ['code' => 'EUR', 'name' => 'Euro', 'symbol' => 'EUR', 'clientid' => 1]);
$adapter->insert('taxrate', ['name' => 'Synthetic tax', 'rate' => 19, 'clientid' => 1]);
foreach(['Item', 'Option', 'Attribute', 'Inventory'] as $controller) require_once $root.'/application/modules/items/controllers/'.$controller.'Controller.php';
$normal = new class(new Zend_Controller_Request_Simple('add','item','items'), new Zend_Controller_Response_Http()) extends Items_ItemController {
	public function init() {}
	public function createData(): array { return $this->getCreateData(); }
};
$id = $item->create($normal->createData());
verifyWrite((int)$adapter->fetchOne('SELECT shopid FROM item WHERE id=?', $id) === 0, 'Normal article creation');
Zend_Controller_Front::getInstance()->getRouter()->addRoute('default', new Zend_Controller_Router_Route(':module/:controller/:action', ['module' => 'items', 'controller' => 'item', 'action' => 'index']));
Zend_Controller_Action_HelperBroker::getStaticHelper('redirector')->setExit(false);
$request = new Zend_Controller_Request_Simple('add','item','items');
$legacy = [
	new class($request, new Zend_Controller_Response_Http()) extends Items_OptionController { public function init() { $this->_flashMessenger = $this->_helper->getHelper('FlashMessenger'); } },
	new class($request, new Zend_Controller_Response_Http()) extends Items_AttributeController { public function init() { $this->_flashMessenger = $this->_helper->getHelper('FlashMessenger'); } },
];
foreach($legacy as $controller) {
	$before = (int)$adapter->fetchOne('SELECT COUNT(*) FROM item');
	$controller->addAction();
	verifyWrite((int)$adapter->fetchOne('SELECT COUNT(*) FROM item') === $before+1 && (int)$adapter->fetchOne('SELECT shopid FROM item ORDER BY id DESC LIMIT 1') === 0, 'Legacy article action');
}
$legacy[] = new class($request, new Zend_Controller_Response_Http()) extends Items_InventoryController { public function init() { $this->_flashMessenger = $this->_helper->getHelper('FlashMessenger'); } };
$source = $item->create(['catid' => 0, 'shopid' => 77, 'title' => 'Legacy copy source']);
foreach($legacy as $controller) {
	$controller->getRequest()->setParam('id', $source);
	ob_start();
	$controller->copyAction();
	$copy = (int)ob_get_clean();
	verifyWrite($copy > 0 && (int)$adapter->fetchOne('SELECT shopid FROM item WHERE id=?', $copy) === 77, 'Legacy article copy retains shop');
}
$set = (new Items_Model_DbTable_Itemoptset())->create(['parentid' => $source, 'title' => 'Synthetic set']);
$option = (new Items_Model_DbTable_Itemopt())->create(['parentid' => $source, 'optsetid' => $set, 'title' => 'Synthetic option']);
$variant = (new Items_Service_Variant())->create($source, [$option]);
verifyWrite((int)$adapter->fetchOne('SELECT shopid FROM item WHERE id=?', $variant) === 77, 'Variant creation inherits shop');
$adapter->insert('shop', ['id' => 77, 'clientid' => 1, 'catalogenabled' => 1]);
$adapter->insert('category', ['clientid' => 1, 'shopid' => 77, 'type' => 'shop', 'activated' => 1, 'parentid' => 0]);
$item->updateById($source, ['shopcatid' => (int)$adapter->lastInsertId()]);
$slugs = new Admin_Model_DbTable_Slug();
$id = $slugs->addSlug('shops', 'item', 77, 0, $source, 'baseline-slug');
verifyWrite((int)$adapter->fetchOne('SELECT entityid FROM slug WHERE id=?', $id) === $source, 'Slug create supplies entity');
$slugs->saveSlug('shops', 'item', 77, 0, $source, 'baseline-slug-edited');
verifyWrite((int)$adapter->fetchOne('SELECT entityid FROM slug WHERE id=?', $id) === $source, 'Slug edit retains entity');
$data = $slugs->find($id)->current()->toArray();
unset($data['id']);
$copy = $slugs->insert($data);
verifyWrite((int)$adapter->fetchOne('SELECT entityid FROM slug WHERE id=?', $copy) === $source, 'Slug row copy preserves entity');
Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => 1, 'clientid' => 1]));
$template = new Shops_Model_DbTable_Template();
verifyWrite((int)$template->getTemplate(100)['id'] === 100, 'Converted canonical template 100 is usable');
foreach([999,101,102,103] as $id) verifyWrite($template->getTemplate($id) === null, 'Missing/foreign/inactive/deleted template must be unavailable');
verifyWrite((int)$template->getPrimaryTemplate()['id'] === 100, 'Zero fallback stays in tenant');
echo 'PASS: '.$checks." baseline strict-schema application write checks\n";
