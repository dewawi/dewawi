<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
require __DIR__ . '/pipeline.php';
ob_end_clean();
require_once $root . '/application/modules/sales/controllers/DeliveryorderController.php';
$deliveryChecksStart = $checks;
class DeliveryorderDeleteAdapter extends DeletionMemoryAdapter
{
	public array $writes = [];
	public function update($table, array $bind, $where = '') { $this->writes[] = $table; return parent::update($table, $bind, $where); }
}
class DeliveryorderDeleteFlash extends TenantAccessFlash
{
	public array $messages = [];
	public function addMessage($message) { $this->messages[] = $message; return $this; }
}
class DeliveryorderDeleteController extends Sales_DeliveryorderController
{
	public static int $hookCalls = 0;
	public function init() { $this->_user = Zend_Registry::get('User'); $this->_flashMessenger = $this->_helper->FlashMessenger; }
	protected function beforeDelete(int $id, array $row): void { self::$hookCalls++; throw new LogicException('Blocked delivery order reached beforeDelete'); }
	protected function afterDelete(int $id, array $row): void { self::$hookCalls++; throw new LogicException('Blocked delivery order reached afterDelete'); }
}
$deliveryFlash = new DeliveryorderDeleteFlash();
Zend_Controller_Action_HelperBroker::addHelper($deliveryFlash);
function deliveryorderFixture(bool $deleteRight = true): DeliveryorderDeleteAdapter
{
	$source = deletionFixture();
	$db = new DeliveryorderDeleteAdapter(['host' => 'unused', 'username' => 'unused', 'password' => 'unused', 'dbname' => 'unused']);
	$db->rows = $source->rows;
	$db->rows['permission'][0]['sales'] = json_encode(['deliveryorder' => $deleteRight ? ['view', 'delete'] : ['view']]);
	$draft = ['clientid' => 7, 'deleted' => 0, 'state' => 100, 'deliveryorderid' => null, 'completed' => 0, 'cancelled' => 0];
	$db->rows['deliveryorder'] = [
		['id' => 10] + $draft,
		['id' => 11] + $draft,
		['id' => 12, 'deliveryorderid' => 1012] + $draft,
		['id' => 13, 'completed' => 1, 'state' => 105] + $draft,
		['id' => 14, 'cancelled' => 1, 'state' => 106] + $draft,
		['id' => 20, 'clientid' => 9] + $draft,
	];
	$db->rows['deliveryorderpos'] = [['id' => 1, 'parentid' => 10, 'clientid' => 7, 'deleted' => 0, 'ordering' => 1, 'quantity' => 3, 'price' => 25]];
	$db->rows['ledger'] = [['id' => 1, 'referenceid' => 11, 'referencemodule' => 'sales', 'referencetype' => 'deliveryorder', 'quantity' => 3, 'clientid' => 7, 'deleted' => 0]];
	$db->rows['itemstock'] = [['id' => 1, 'quantity' => 7, 'reserved' => 3, 'incoming' => 1, 'clientid' => 7]];
	$db->rows['stockplanning'] = [['id' => 1, 'quantity' => 3, 'fulfilled' => 1, 'clientid' => 7, 'deleted' => 0]];
	DeliveryorderDeleteController::$hookCalls = 0;
	Zend_Db_Table::setDefaultAdapter($db);
	return $db;
}
foreach ([true, false] as $json) foreach ([10, [10, 11], [10, 12, 13, 14, 20, 999]] as $input) {
	$db = deliveryorderFixture(); $before = $db->rows; $deliveryFlash->messages = [];
	[$result, $status] = deletionRequest($input, DeliveryorderDeleteController::class, 'sales', 'deliveryorder', json: $json);
	deletionCheck($db->rows === $before && $db->writes === [] && DeliveryorderDeleteController::$hookCalls === 0, 'Delivery-order denial changed data or executed a hook');
	deletionCheck(in_array('MESSAGES_DELIVERYORDER_DELETE_BLOCKED', $deliveryFlash->messages, true), 'Form/JSON denial did not publish the business reason');
	if ($json) {
		deletionCheck($status === 200 && !$result['ok'] && $result['deletedIds'] === [] && $result['blockedIds'] === (array)$input, 'Delivery-order single/batch result is inconsistent');
		deletionCheck($result['blockedReasons']['10'] === 'MESSAGES_DELIVERYORDER_DELETE_BLOCKED', 'Draft without a proven ledger association became deletable');
		if (is_array($input) && in_array(12, $input, true)) deletionCheck($result['blockedReasons']['12'] === 'MESSAGES_DOCUMENT_READONLY', 'Existing issued-document guard was bypassed');
	} else deletionCheck($status === 302, 'Normal form denial lost the existing list redirect');
}
foreach ([[10], [10, 11, 12, 20]] as $ids) {
	$db = deliveryorderFixture(); $before = $db->rows;
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$request = new DeletionRequest();
	$request->setModuleName('default')->setControllerName('trash')->setActionName('add');
	$request->body = json_encode(['module' => 'sales', 'controller' => 'deliveryorder', 'id' => $ids]);
	$response = new Zend_Controller_Response_Http();
	Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
	(new TrashController($request, $response))->addAction();
	deletionCheck($request->getModuleName() === 'sales' && $request->getControllerName() === 'deliveryorder' && $request->getActionName() === 'delete', 'Trash did not use the delivery-order controller');
	(new DeliveryorderDeleteController($request, $response))->deleteAction();
	$result = json_decode($response->getBody(), true);
	deletionCheck(!$result['ok'] && $result['deletedIds'] === [] && $result['blockedIds'] === $ids, 'Legacy batch escaped the business prohibition');
	deletionCheck($db->rows === $before && $db->writes === [] && DeliveryorderDeleteController::$hookCalls === 0, 'Legacy request changed stock, positions or planning');
}
foreach ([true, false] as $json) {
	$db = deliveryorderFixture(false); $before = $db->rows;
	[$result, $status] = deletionRequest([10, 11], DeliveryorderDeleteController::class, 'sales', 'deliveryorder', json: $json);
	deletionCheck($status === 403 && !$result['ok'] && $db->rows === $before && $db->transactions === [], 'Business prohibition bypassed or replaced delete authorization');
}
$db = deliveryorderFixture(); $before = $db->rows;
[$result] = deletionRequest([20, 999], DeliveryorderDeleteController::class, 'sales', 'deliveryorder');
deletionCheck(!$result['ok'] && $result['deletedIds'] === [] && $db->rows === $before && $db->writes === [], 'Foreign or missing delivery order changed data');
foreach (['de_DE', 'en_US'] as $locale) {
	$messages = require $root . '/languages/' . $locale . '/default/messages.php';
	deletionCheck(isset($messages['MESSAGES_DELIVERYORDER_DELETE_BLOCKED']) && !str_contains($messages['MESSAGES_DELIVERYORDER_DELETE_BLOCKED'], 'getLedgers'), 'Missing or technical delivery-order denial translation');
}
echo 'PASS: ' . ($checks - $deliveryChecksStart) . " delivery-order single/batch, direct/form/compatibility, authorization, tenant and no-side-effect checks\n";
