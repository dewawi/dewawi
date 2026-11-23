<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
require_once __DIR__ . '/pipeline.php';
ob_end_clean();
Zend_Controller_Front::getInstance()->addControllerDirectory($root . '/application/modules/items/controllers', 'items');
require_once $root . '/application/modules/tasks/controllers/TaskController.php';
require_once $root . '/application/modules/tasks/controllers/PositionController.php';
require_once $root . '/application/modules/campaigns/controllers/CampaignController.php';
require_once $root . '/application/modules/campaigns/controllers/PositionController.php';
require_once $root . '/application/modules/items/controllers/PriceruleposController.php';
require_once $root . '/application/controllers/CommentController.php';
trait ModuleDeleteInit
{
	public function init() { $this->_user = Zend_Registry::get('User'); $this->_flashMessenger = $this->_helper->FlashMessenger; }
}
trait ModuleDeleteCalculation
{
	protected function calculateAndReloadPositions(array $params): void { $this->getPositionDb()->getAdapter()->rows['effects'][] = 'calculated'; }
}
class ModuleTaskController extends Tasks_TaskController { use ModuleDeleteInit; }
class ModuleCampaignController extends Campaigns_CampaignController { use ModuleDeleteInit; }
class ModuleTaskPositionController extends Tasks_PositionController { use ModuleDeleteInit, ModuleDeleteCalculation; }
class ModuleCampaignPositionController extends Campaigns_PositionController { use ModuleDeleteInit, ModuleDeleteCalculation; }
class ModulePriceController extends Items_PriceruleposController
{
	use ModuleDeleteInit;
	protected function calculatePriceRuleParent(array $row): void { $this->getPriceRuleDb()->getAdapter()->rows['effects'][] = 'calculated'; }
}
class ModuleCommentController extends CommentController
{
	use ModuleDeleteInit;
	public static int $calls = 0;
	protected function beforeDelete(int $id, array $row): void { self::$calls++; }
}
function moduleDeleteFixture(string $module, ?array $rights, bool $admin = false): DeletionMemoryAdapter
{
	$db = deletionFixture();
	ModuleCommentController::$calls = 0;
	Zend_Registry::set('User', ['id' => 42, 'clientid' => 7, 'admin' => (int)$admin]);
	$name = $module === 'tasks' ? 'task' : 'campaign';
	if ($rights !== null) $db->rows['permission'][0][$module] = json_encode([$name => $rights]);
	$db->rows['permission'][0]['default'] = '{"comment":["delete"]}';
	$db->rows[$name] = [['id' => 10, 'clientid' => 7, 'deleted' => 0, 'state' => 100, 'responsible' => 42], ['id' => 20, 'clientid' => 9, 'deleted' => 0, 'state' => 100]];
	$db->rows[$name . 'pos'] = [
		['id' => 11, 'parentid' => 10, 'clientid' => 7, 'deleted' => 0, 'ordering' => 1, 'masterid' => 0, 'possetid' => 0],
		['id' => 21, 'parentid' => 20, 'clientid' => 9, 'deleted' => 0, 'ordering' => 1, 'masterid' => 0, 'possetid' => 0],
		['id' => 22, 'parentid' => 20, 'clientid' => 7, 'deleted' => 0, 'ordering' => 1, 'masterid' => 0, 'possetid' => 0],
	];
	$db->rows['pricerulepos'] = [['id' => 1, 'parentid' => 11, 'module' => $module, 'controller' => $name . 'pos', 'clientid' => 7, 'deleted' => 0, 'ordering' => 1, 'masterid' => 0, 'possetid' => 0]];
	$db->rows['comment'] = [['id' => 31, 'parentid' => 10, 'module' => 'contacts', 'controller' => 'contact', 'clientid' => 7, 'deleted' => 0, 'ordering' => 1], ['id' => 32, 'parentid' => 10, 'module' => $module, 'controller' => $name, 'clientid' => 7, 'deleted' => 0, 'ordering' => 1]];
	return $db;
}
function moduleChildDelete(string $module, string $name, $ids, string $class, string $controller = 'position'): array
{
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$request = new Zend_Controller_Request_Http();
	$request->setModuleName($module)->setControllerName($controller)->setActionName('delete')->setParams(['parent' => $name, 'parentid' => 10, 'type' => 'pos', 'id' => is_array($ids) ? 0 : $ids])->setPost(['id' => $ids, 'delete' => 'Yes']);
	$response = new Zend_Controller_Response_Http();
	Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
	(new $class($request, $response))->deleteAction();
	return [json_decode($response->getBody(), true), $response->getHttpResponseCode()];
}
function moduleTrashDelete(string $module, string $name, array $ids, string $class): array
{
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$request = new DeletionRequest();
	$request->setModuleName('default')->setControllerName('trash')->setActionName('add');
	$request->body = json_encode(['module' => $module, 'controller' => $name, 'id' => $ids]);
	$response = new Zend_Controller_Response_Http();
	Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
	(new TrashController($request, $response))->addAction();
	if ($request->getModuleName() === $module) (new $class($request, $response))->deleteAction();
	return [json_decode($response->getBody(), true), $response->getHttpResponseCode()];
}
foreach (['tasks' => ['task', ModuleTaskController::class, ModuleTaskPositionController::class], 'campaigns' => ['campaign', ModuleCampaignController::class, ModuleCampaignPositionController::class]] as $module => [$name, $main, $position]) {
	foreach ([null, [], ['view'], ['view', 'edit']] as $rights) foreach ([false, true] as $admin) {
		foreach ([false, true] as $json) foreach ([10, [10, 20]] as $ids) {
			$db = moduleDeleteFixture($module, $rights, $admin); $before = $db->rows;
			[$result, $status] = deletionRequest($ids, $main, $module, $name, json: $json);
			deletionCheck($status === 403 && !$result['ok'] && $db->rows === $before && $db->transactions === [], 'Main deletion failed open or admin/assignment granted deletion: ' . $module);
		}
		$db = moduleDeleteFixture($module, $rights, $admin); $before = $db->rows;
		[$result, $status] = moduleTrashDelete($module, $name, [10], $main);
		deletionCheck($status === 403 && !$result['ok'] && $db->rows === $before && $db->transactions === [], 'Trash bypassed module permissions');
		[$result, $status] = moduleChildDelete($module, $name, [11], $position);
		deletionCheck($status === 403 && !$result['ok'] && $db->rows === $before && $db->transactions === [], 'Position delete bypassed module permissions');
		[$result, $status] = moduleChildDelete('items', $name, 1, ModulePriceController::class, 'pricerulepos');
		deletionCheck($status === 403 && !$result['ok'] && $db->rows === $before && $db->transactions === [], 'Price rule delete bypassed parent permissions');
		[$result, $status] = deletionRequest([31, 32], ModuleCommentController::class, 'default', 'comment');
		deletionCheck($status === 403 && !$result['ok'] && $result['deletedIds'] === [] && $db->rows === $before && ModuleCommentController::$calls === 0, 'Comment parent permissions did not roll back the entire unauthorized batch');
	}
	$db = moduleDeleteFixture($module, ['view', 'edit', 'delete']);
	[$result] = deletionRequest([10, 20], $main, $module, $name);
	deletionCheck($result['deletedIds'] === [10] && $result['blockedIds'] === [20] && $db->rows[$name . 'pos'][0]['deleted'] === 1 && $db->rows[$name][1]['deleted'] === 0, 'Explicit module delete permission or tenant scope was lost');
	$db = moduleDeleteFixture($module, ['view', 'edit', 'delete']);
	[$result] = moduleTrashDelete($module, $name, [10], $main);
	deletionCheck($result['deletedIds'] === [10] && $db->rows[$name . 'pos'][0]['deleted'] === 1, 'Explicit delete permission was lost through compatibility forwarding');
	$db = moduleDeleteFixture($module, ['view', 'edit', 'delete']);
	[$result] = moduleChildDelete($module, $name, [11], $position);
	deletionCheck($result['ok'] && $db->rows[$name . 'pos'][0]['deleted'] === 1 && $db->rows['effects'] === ['calculated'], 'Explicit position delete permission or calculation was lost');
	$db = moduleDeleteFixture($module, ['view', 'edit', 'delete']); $before = $db->rows;
	[$result] = moduleChildDelete($module, $name, [11, 22], $position);
	deletionCheck(!$result['ok'] && $db->rows === $before, 'Manipulated position parent changed another object or retained part of a failed batch');
	$db = moduleDeleteFixture($module, ['view', 'edit', 'delete']);
	[$result] = moduleChildDelete('items', $name, 1, ModulePriceController::class, 'pricerulepos');
	deletionCheck($result['ok'] && $db->rows['pricerulepos'][0]['deleted'] === 1 && $db->rows['effects'] === ['calculated'], 'Explicit price-rule deletion was lost');
	$db = moduleDeleteFixture($module, ['view', 'edit', 'delete']);
	[$result] = deletionRequest([32], ModuleCommentController::class, 'default', 'comment');
	deletionCheck($result['deletedIds'] === [32], 'Explicit child comment deletion was lost');
}
foreach (['Attribute', 'Option', 'Inventory'] as $name) {
	require_once $root . '/application/modules/items/controllers/' . $name . 'Controller.php';
	$class = 'DeniedLegacy' . $name . 'Controller';
	eval('class ' . $class . ' extends Items_' . $name . 'Controller { use ModuleDeleteInit; }');
	foreach ([false, true] as $admin) {
		$db = moduleDeleteFixture('tasks', ['view', 'edit', 'delete'], $admin); $before = $db->rows;
		[$result, $status] = deletionRequest(101, $class, 'items', strtolower($name));
		deletionCheck($status === 403 && !$result['ok'] && $db->rows === $before && $db->transactions === [], 'Unverified legacy controller deleted an unrelated item');
		[$result, $status] = moduleTrashDelete('items', strtolower($name), [101], $class);
		deletionCheck($status === 404 && !$result['ok'] && $db->rows === $before && $db->transactions === [], 'Trash bypassed an unregistered legacy item controller');
	}
}
foreach (['tasks' => 'taskpos', 'campaigns' => 'campaignpos', 'sales' => 'quotepos'] as $module => $table) {
	$db = moduleDeleteFixture($module === 'sales' ? 'tasks' : $module, ['view', 'edit', 'delete'], true);
	$before = $db->rows;
	[$result, $status] = moduleTrashDelete($module, $table, [$module === 'sales' ? 401 : 11], ModuleTaskController::class);
	deletionCheck($status === 404 && !$result['ok'] && $db->rows === $before && $db->transactions === [], 'Raw model target bypassed the position controller and parent checks');
}
foreach (['items' => 'item', 'sales' => 'quote', 'purchases' => 'purchaseorder', 'processes' => 'process'] as $module => $parent) {
	require_once $root . '/application/modules/' . $module . '/controllers/PositionsetController.php';
	Zend_Controller_Front::getInstance()->addControllerDirectory($root . '/application/modules/' . $module . '/controllers', $module);
	$class = 'Denied' . ucfirst($module) . 'SetController';
	eval('class ' . $class . ' extends ' . ucfirst($module) . '_PositionsetController { use ModuleDeleteInit; }');
	$db = moduleDeleteFixture('tasks', null, true);
	$db->rows['permission'][0][$module] = json_encode([$parent => ['view']]); $before = $db->rows;
	[$result, $status] = moduleChildDelete($module, $parent, 1, $class, 'positionset');
	deletionCheck($status === 403 && !$result['ok'] && $db->rows === $before && $db->transactions === [], 'Group deletion bypassed explicit delete permission or added an admin exception');
}
echo 'PASS: ' . $checks . " cumulative pipeline and task/campaign permission assertions, including authorized paths and no implicit admin/assignment grants\n";
