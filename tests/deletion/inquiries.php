<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
require __DIR__ . '/deliveryorders.php';
ob_end_clean();
require_once $root . '/application/modules/contacts/controllers/InquiryController.php';
$inquiryChecksStart = $checks;
class InquiryDeleteController extends Contacts_InquiryController
{
	public function init() { $this->_user = Zend_Registry::get('User'); $this->_flashMessenger = $this->_helper->FlashMessenger; }
	protected function beforeDelete(int $id, array $row): void { throw new LogicException('Unverified inquiry reached beforeDelete'); }
	protected function afterDelete(int $id, array $row): void { throw new LogicException('Unverified inquiry reached afterDelete'); }
}
function inquiryDeleteFixture(bool $deleteRight = true): DeliveryorderDeleteAdapter
{
	$db = deliveryorderFixture();
	Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0]);
	$db->rows['permission'][0]['contacts'] = json_encode(['contact' => $deleteRight ? ['view', 'delete'] : ['view']]);
	$base = ['clientid' => 7, 'deleted' => 0, 'status' => 'new', 'quoteid' => null, 'contactid' => null, 'data' => '{}', 'shopid' => 1, 'formid' => 1];
	$db->rows['shopinquirydata'] = [
		['id' => 10] + $base,
		['id' => 11, 'status' => 'in_progress'] + $base,
		['id' => 12, 'status' => 'completed'] + $base,
		['id' => 13, 'quoteid' => 10013] + $base,
		['id' => 14] + $base,
		['id' => 15, 'status' => 'unknown'] + $base,
		['id' => 20, 'clientid' => 9] + $base,
	];
	$db->rows['inquirytechnicalreview'] = [['id' => 1, 'clientid' => 7, 'inquiryid' => 14, 'itemsclientid' => 9]];
	$db->rows['emailmessage'] = [['id' => 1, 'clientid' => 7, 'module' => 'shops', 'controller' => 'inquiry', 'documentid' => 0, 'deleted' => 0]];
	return $db;
}
$reasons = [10 => 'UNVERIFIED', 11 => 'UNVERIFIED', 12 => 'STATUS', 13 => 'QUOTE', 14 => 'DOCUMENTATION', 15 => 'STATUS'];
foreach ([true, false] as $json) foreach ([10, [10, 11, 12, 13, 14, 15, 20, 999]] as $ids) {
	$db = inquiryDeleteFixture(); $before = $db->rows; $deliveryFlash->messages = [];
	[$result, $status] = deletionRequest($ids, InquiryDeleteController::class, 'contacts', 'inquiry', json: $json);
	deletionCheck($db->rows === $before && !$db->writes, 'Inquiry denial changed data or attempted a write');
	deletionCheck(in_array('MESSAGES_INQUIRY_DELETE_UNVERIFIED', $deliveryFlash->messages, true), 'Inquiry denial lost the unresolved communication warning');
	if ($json) {
		deletionCheck($status === 200 && !$result['ok'] && $result['deletedIds'] === [] && $result['blockedIds'] === (array)$ids, 'Explicit permission did not reach the per-row inquiry business checks');
		foreach ((array)$ids as $id) if (isset($reasons[$id])) deletionCheck($result['blockedReasons'][$id] === 'MESSAGES_INQUIRY_DELETE_' . $reasons[$id], 'Incorrect inquiry business reason for ' . $id);
	} else deletionCheck($status === 302, 'Inquiry form denial lost redirect behavior');
}
foreach ([true, false] as $deleteRight) {
	$db = inquiryDeleteFixture($deleteRight); $before = $db->rows;
	$request = new DeletionRequest();
	$request->setModuleName('default')->setControllerName('trash')->setActionName('add');
	$request->body = json_encode(['module' => 'contacts', 'controller' => 'inquiry', 'id' => [10, 12, 13, 14, 20]]);
	$response = new Zend_Controller_Response_Http();
	Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
	(new TrashController($request, $response))->addAction();
	if ($deleteRight) {
		deletionCheck($request->getModuleName() === 'contacts' && $request->getControllerName() === 'inquiry' && $request->getActionName() === 'delete', 'Inquiry compatibility route bypassed the business controller');
		(new InquiryDeleteController($request, $response))->deleteAction();
	}
	$result = json_decode($response->getBody(), true);
	deletionCheck(!$result['ok'] && ($deleteRight ? $result['deletedIds'] === [] : $response->getHttpResponseCode() === 403) && $db->rows === $before && !$db->writes, 'Inquiry compatibility route bypassed permission or reference checks');
}
foreach ([true, false] as $json) {
	$db = inquiryDeleteFixture(false); $before = $db->rows;
	[$result, $status] = deletionRequest([10, 12], InquiryDeleteController::class, 'contacts', 'inquiry', json: $json);
	deletionCheck($status === 403 && !$result['ok'] && !$db->transactions && $db->rows === $before, 'Missing inquiry delete permission changed data or started follow-up work');
}
$db = inquiryDeleteFixture();
$db->rows['shopinquirydata'][2]['status'] = 'new';
$db->rows['shopinquirydata'][3]['status'] = 'in_progress';
$db->rows['emailmessage'][0]['deleted'] = 1;
$before = $db->rows;
[$result] = deletionRequest([12, 13, 14], InquiryDeleteController::class, 'contacts', 'inquiry');
deletionCheck($result['deletedIds'] === [] && $result['blockedReasons'][12] === 'MESSAGES_INQUIRY_DELETE_UNVERIFIED' && $result['blockedReasons'][13] === 'MESSAGES_INQUIRY_DELETE_QUOTE' && $result['blockedReasons'][14] === 'MESSAGES_INQUIRY_DELETE_DOCUMENTATION' && $db->rows === $before && !$db->writes, 'Status change or deleted communication bypassed follow-up protection');
$db = inquiryDeleteFixture();
Zend_Registry::set('Client', ['id' => 70, 'parentid' => 1, 'modules' => ['contacts' => 9, 'shops' => 7]]);
[$result] = deletionRequest([10, 20], InquiryDeleteController::class, 'contacts', 'inquiry');
deletionCheck($result['blockedReasons'][10] === 'MESSAGES_INQUIRY_DELETE_UNVERIFIED' && $result['blockedReasons'][20] === 'MESSAGES_INQUIRY_NOT_FOUND', 'Inquiry model used contacts ownership instead of the authorized shop owner');
$db = inquiryDeleteFixture();
Zend_Registry::set('Client', ['id' => 70, 'parentid' => 1, 'modules' => ['contacts' => 9, 'shops' => 7]]);
$request = new DeletionRequest();
$request->setModuleName('default')->setControllerName('trash')->setActionName('add');
$request->body = json_encode(['module' => 'contacts', 'controller' => 'inquiry', 'id' => [10, 20]]);
$response = new Zend_Controller_Response_Http();
Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
(new TrashController($request, $response))->addAction();
(new InquiryDeleteController($request, $response))->deleteAction();
$result = json_decode($response->getBody(), true);
deletionCheck($result['blockedReasons'][10] === 'MESSAGES_INQUIRY_DELETE_UNVERIFIED' && $result['blockedReasons'][20] === 'MESSAGES_INQUIRY_NOT_FOUND' && !$db->writes, 'Compatibility forwarding changed the authorized shop scope to the contacts owner');
foreach (['de_DE', 'en_US'] as $locale) {
	$messages = require $root . '/languages/' . $locale . '/default/messages.php';
	foreach (array_unique($reasons) as $reason) deletionCheck(isset($messages['MESSAGES_INQUIRY_DELETE_' . $reason]), 'Missing inquiry business translation');
}
echo 'PASS: ' . ($checks - $inquiryChecksStart) . " inquiry permission, status, quote, documentation, untraceable communication, tenant, single/batch and no-write checks\n";
