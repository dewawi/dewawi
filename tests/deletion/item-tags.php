<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start(); require __DIR__ . '/pipeline.php'; ob_end_clean();
require_once $root . '/application/controllers/TrashController.php';
require_once $root . '/application/modules/items/controllers/TagController.php';
Zend_Controller_Front::getInstance()->addControllerDirectory($root . '/application/modules/items/controllers', 'items');
$tagChecksStart = $checks;
class ItemTagDeleteController extends Items_TagController
{
	public int $failId = 0;
	public function init() { $this->_user = Zend_Registry::get('User'); $this->_flashMessenger = $this->_helper->FlashMessenger; }
	protected function afterDelete(int $id, array $row): void
	{
		$this->getDb()->getAdapter()->rows['effects'][] = $id;
		if ($id === $this->failId) throw new RuntimeException('Injected item tag failure');
	}
}
function itemTagFixture(bool $right = true): DeletionMemoryAdapter
{
	$db = deletionFixture();
	Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0]);
	$db->rows['permission'][0]['items'] = json_encode(['item' => $right ? ['delete', 'view'] : ['view']]);
	$db->rows['item'] = [['id' => 11, 'clientid' => 7, 'deleted' => 0], ['id' => 12, 'clientid' => 7, 'deleted' => 0], ['id' => 13, 'clientid' => 7, 'deleted' => 1], ['id' => 20, 'clientid' => 9, 'deleted' => 0]];
	$base = ['clientid' => 7, 'entityid' => 11, 'module' => 'items', 'controller' => 'item', 'deleted' => 0, 'tagid' => 0, 'ordering' => 4];
	$db->rows['tagentity'] = [
		['id' => 31] + $base, ['id' => 32, 'ordering' => 9] + $base,
		['id' => 33, 'module' => 'contacts', 'controller' => 'contact'] + $base,
		['id' => 34, 'entityid' => 20] + $base, ['id' => 35, 'clientid' => 9] + $base,
		['id' => 36, 'entityid' => 13] + $base, ['id' => 11] + $base,
		['id' => 45, 'entityid' => 12, 'ordering' => 99] + $base,
	];
	return $db;
}
foreach ([31, [31, 32], [31, 33, 34, 35, 36, 999], [11, 31]] as $ids) foreach ([true, false] as $json) {
	$db = itemTagFixture(); $before = $db->rows;
	[$result, $status] = deletionRequest($ids, ItemTagDeleteController::class, 'items', 'tag', json: $json);
	$deletedIds = array_values(array_intersect((array)$ids, [11, 31, 32]));
	$blockedIds = array_values(array_diff((array)$ids, $deletedIds));
	deletionCheck($status === 200 && $result['deletedIds'] === $deletedIds && $result['blockedIds'] === $blockedIds && $result['ok'] === !$blockedIds, 'Item tag single/batch result differs from actual authorized rows');
	deletionCheck($db->rows['effects'] === $deletedIds, 'Item tag hook did not run exactly once per successful assignment');
	foreach ([2, 3, 4, 5, 7] as $index) deletionCheck($db->rows['tagentity'][$index] === $before['tagentity'][$index], 'Item tag deletion changed another context, item or tenant');
	deletionCheck($db->rows['item'] === $before['item'], 'Deleting a tag assignment changed the item');
	[$repeat] = deletionRequest($deletedIds, ItemTagDeleteController::class, 'items', 'tag');
	deletionCheck($repeat['deletedIds'] === [] && $db->rows['effects'] === $deletedIds, 'Repeated item tag deletion executed its hook again');
}
foreach ([true, false] as $right) {
	$db = itemTagFixture($right); $before = $db->rows;
	$request = new DeletionRequest();
	$request->setModuleName('default')->setControllerName('trash')->setActionName('add');
	$request->body = json_encode(['module' => 'items', 'controller' => 'tag', 'id' => [31, 33, 35]]);
	$response = new Zend_Controller_Response_Http();
	Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
	(new TrashController($request, $response))->addAction();
	if ($right) {
		deletionCheck($request->getModuleName() === 'items' && $request->getControllerName() === 'tag' && $request->getActionName() === 'delete', 'Compatibility route did not forward to item tag business controller');
		(new ItemTagDeleteController($request, $response))->deleteAction();
		$result = json_decode($response->getBody(), true);
		deletionCheck($result['deletedIds'] === [31] && $result['blockedIds'] === [33, 35] && $db->rows['effects'] === [31], 'Item tag compatibility result or hook differs');
	} else deletionCheck($response->getHttpResponseCode() === 403 && $db->rows === $before && !$db->transactions, 'Compatibility deletion bypassed item delete permission');
}
$db = itemTagFixture(false); $before = $db->rows;
[$result, $status] = deletionRequest([31], ItemTagDeleteController::class, 'items', 'tag');
deletionCheck($status === 403 && !$result['ok'] && $db->rows === $before && !$db->transactions, 'Direct item tag deletion bypassed delete permission');
$db = itemTagFixture(); $before = $db->rows;
$_SERVER['REQUEST_METHOD'] = 'POST';
$request = new DeletionRequest(); $request->setModuleName('items')->setControllerName('tag')->setActionName('delete'); $request->body = json_encode(['id' => [31, 32]]);
$response = new Zend_Controller_Response_Http(); Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
$controller = new ItemTagDeleteController($request, $response); $controller->failId = 32; $controller->deleteAction();
$result = json_decode($response->getBody(), true);
deletionCheck($response->getHttpResponseCode() === 500 && $result['deletedIds'] === [] && $db->rows === $before, 'Item tag technical failure did not roll back the whole JSON batch and hooks');
$db = itemTagFixture();
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 1, 'modules' => ['items' => 7]]);
Zend_Registry::set('User', ['id' => 42, 'clientid' => 70]);
[$result] = deletionRequest([31, 35], ItemTagDeleteController::class, 'items', 'tag');
deletionCheck($result['deletedIds'] === [31] && $result['blockedIds'] === [35], 'Authorized parent sharing or foreign tenant guard changed');
echo 'PASS: ' . ($checks - $tagChecksStart) . " item tag single/batch, parent/context, permission, compatibility, hook and rollback checks\n";
