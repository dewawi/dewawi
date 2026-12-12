<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start(); require __DIR__ . '/pipeline.php'; ob_end_clean();
require_once $root . '/application/controllers/TrashController.php';
$unsupportedStart = $checks;
class UnsupportedDeleteAdapter extends DeletionMemoryAdapter
{
	public array $businessReads = [];
	public function query($sql, $bind = [])
	{
		if ($sql instanceof Zend_Db_Select) foreach ($sql->getPart(Zend_Db_Select::FROM) as $from) if ($from['tableName'] !== 'permission') {
			$this->businessReads[] = $from['tableName'];
			throw new LogicException('Unsupported deletion read a business table');
		}
		return parent::query($sql, $bind);
	}
}
trait UnsupportedInit
{
	public function init() { $this->_user = Zend_Registry::get('User'); $this->_flashMessenger = $this->_helper->FlashMessenger; }
}
$unsupported = ['admin' => ['Client', 'Config', 'Module', 'Index', 'Info', 'Media', 'Shipping', 'Shoppayment', 'Updates'], 'items' => ['Stock', 'Variant'], 'shops' => ['Order'], 'statistics' => ['Customer', 'Quote', 'Reporting', 'Turnover']];
function unsupportedFixture(bool $right = true): UnsupportedDeleteAdapter
{
	$source = deletionFixture();
	$db = new UnsupportedDeleteAdapter(['host' => 'unused', 'username' => 'unused', 'password' => 'unused', 'dbname' => 'unused']); $db->rows = $source->rows;
	Zend_Registry::set('User', ['id' => 42, 'clientid' => 7, 'admin' => $right ? 1 : 0]);
	Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0]);
	foreach (['items' => ['item'], 'statistics' => ['customer', 'quote', 'reporting', 'turnover'], 'shops' => ['order']] as $module => $names) $db->rows['permission'][0][$module] = json_encode(array_fill_keys($names, $right ? ['delete', 'view'] : ['view']));
	Zend_Db_Table::setDefaultAdapter($db);
	return $db;
}
foreach ($unsupported as $module => $names) {
	Zend_Controller_Front::getInstance()->addControllerDirectory($root . '/application/modules/' . $module . '/controllers', $module);
	foreach ($names as $name) {
		require_once $root . '/application/modules/' . $module . '/controllers/' . $name . 'Controller.php';
		$class = 'Unsupported_' . ucfirst($module) . $name;
		eval('class ' . $class . ' extends ' . ucfirst($module) . '_' . $name . 'Controller { use UnsupportedInit; }');
		foreach ([true, false] as $json) foreach ([10, [10, 20]] as $ids) {
			$db = unsupportedFixture(); $before = $db->rows;
			[$result, $status] = deletionRequest($ids, $class, $module, strtolower($name), json: $json);
			deletionCheck($status === 404 && !$result['ok'] && $result['deletedIds'] === [] && $db->rows === $before && !$db->transactions && !$db->businessReads, 'Unregistered inherited deletion reached a model or mutation: ' . $module . '/' . $name);
		}
		$db = unsupportedFixture(false); $before = $db->rows;
		[$result, $status] = deletionRequest([10, 20], $class, $module, strtolower($name));
		deletionCheck($status === 403 && !$result['ok'] && $db->rows === $before && !$db->transactions && !$db->businessReads, 'Unsupported direct route bypassed prior delete permission');
		$db = unsupportedFixture(); $before = $db->rows;
		$request = new DeletionRequest(); $request->setModuleName('default')->setControllerName('trash')->setActionName('add'); $request->body = json_encode(['module' => $module, 'controller' => strtolower($name), 'id' => [10, 20]]);
		$response = new Zend_Controller_Response_Http(); Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
		(new TrashController($request, $response))->addAction(); $result = json_decode($response->getBody(), true);
		deletionCheck($response->getHttpResponseCode() === 404 && !$result['ok'] && $result['deletedIds'] === [] && $db->rows === $before && !$db->transactions && !$db->businessReads, 'Trash retained a raw-model fallback for ' . $module . '/' . $name);
	}
}
foreach (['ebay' => ['Account', 'Index', 'Listing', 'Log', 'Order'], 'shops' => ['Account', 'Log']] as $module => $names) foreach ($names as $name) {
	Zend_Controller_Front::getInstance()->addControllerDirectory($root . '/application/modules/' . $module . '/controllers', $module);
	require_once $root . '/application/modules/' . $module . '/controllers/' . $name . 'Controller.php';
	$class = 'Unsupported_' . ucfirst($module) . $name;
	eval('class ' . $class . ' extends ' . ucfirst($module) . '_' . $name . 'Controller { use UnsupportedInit; }');
	foreach ([true, false] as $right) foreach ([10, [10, 20]] as $ids) {
		$db = unsupportedFixture($right);
		if ($right) $db->rows['permission'][0][$module] = json_encode([strtolower($name) => ['delete', 'view']]);
		$before = $db->rows;
		[$result, $status] = deletionRequest($ids, $class, $module, strtolower($name));
		deletionCheck($status === 403 && !$result['ok'] && $result['deletedIds'] === [] && !$db->transactions && !$db->businessReads && $db->rows === $before, 'Unverified integration deletion reached a legacy item/listing model');
		$request = new DeletionRequest(); $request->setModuleName('default')->setControllerName('trash')->setActionName('add'); $request->body = json_encode(['module' => $module, 'controller' => strtolower($name), 'id' => (array)$ids]);
		$response = new Zend_Controller_Response_Http(); Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
		(new TrashController($request, $response))->addAction(); $result = json_decode($response->getBody(), true);
		deletionCheck($response->getHttpResponseCode() === ($right ? 404 : 403) && !$result['ok'] && $result['deletedIds'] === [] && !$db->transactions && !$db->businessReads && $db->rows === $before, 'Compatibility route enabled an unregistered integration through explicit or missing permission');
	}
}
class UnsupportedMenu extends Zend_Controller_Action_Helper_Abstract
{
	public function getName() { return 'MainMenu'; }
	public function getMainMenu() { return []; }
}
class UnsupportedDirectory extends Zend_Controller_Action_Helper_Abstract
{
	public function getName() { return 'Directory'; }
	public function isWritable($id, $type, $flash) { throw new LogicException('Unsupported delete attempted directory preparation'); }
}
Zend_Controller_Action_HelperBroker::addHelper(new UnsupportedMenu());
Zend_Controller_Action_HelperBroker::addHelper(new UnsupportedDirectory());
foreach (['Client', 'Config', 'Module', 'Index', 'Info', 'Media'] as $name) {
	$db = unsupportedFixture(); $before = $db->rows;
	[$result, $status] = deletionRequest(10, 'Admin_' . $name . 'Controller', 'admin', strtolower($name));
	deletionCheck($status === 404 && !$result['ok'] && $db->rows === $before && !$db->transactions && !$db->businessReads, 'Production admin initialization performed work before rejecting unsupported deletion');
}
require_once $root . '/application/modules/items/controllers/TagController.php';
// get/add/delete and the explicit edit/copy/sort rejections are the shared tag endpoints (5baa04a0); inherited entity actions stay closed.
foreach (['index', 'select', 'search', 'export', 'view', 'pin', 'lock', 'validate', 'history'] as $action) {
	$db = unsupportedFixture();
	$request = new DeletionRequest(); $request->setModuleName('items')->setControllerName('tag')->setActionName($action);
	try { new Items_TagController($request, new Zend_Controller_Response_Http()); throw new LogicException('Migration exposed an additional tag action'); }
	catch (Zend_Controller_Action_Exception $expected) { deletionCheck($expected->getCode() === 404 && !$db->transactions && !$db->businessReads, 'Additional inherited item tag action was enabled'); }
}
foreach (['GET', 'POST'] as $method) foreach (['', '{}', '{bad', '{"module":"admin","controller":"client","id":[[10]]}', '{"module":"","controller":"client","id":[10]}'] as $body) {
	$db = unsupportedFixture(); $before = $db->rows;
	$_SERVER['REQUEST_METHOD'] = $method;
	$request = new DeletionRequest(); $request->setModuleName('default')->setControllerName('trash')->setActionName('add'); $request->body = $body;
	$response = new Zend_Controller_Response_Http(); Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
	(new TrashController($request, $response))->addAction(); $result = json_decode($response->getBody(), true);
	deletionCheck($response->getHttpResponseCode() === ($method === 'GET' ? 405 : 400) && !$result['ok'] && $result['deletedIds'] === [] && $db->rows === $before && !$db->transactions && !$db->businessReads, 'Malformed/GET compatibility request performed work or lost its structured failure');
}
echo 'PASS: ' . ($checks - $unsupportedStart) . " unsupported direct/compatibility routes, explicit rights, single/batch and no-model-access checks\n";
