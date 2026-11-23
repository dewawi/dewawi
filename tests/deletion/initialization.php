<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
require __DIR__ . '/inquiries.php';
ob_end_clean();
$initChecksStart = $checks;
class DeleteInitMenu extends Zend_Controller_Action_Helper_Abstract
{
	public function getName() { return 'MainMenu'; }
	public function getMainMenu() { return []; }
}
class DeleteInitDirectory extends Zend_Controller_Action_Helper_Abstract
{
	public function getName() { return 'Directory'; }
	public function isWritable($id, $type, $flash) { throw new LogicException('Deletion initialization attempted to prepare attachment/cache directories'); }
}
Zend_Controller_Action_HelperBroker::addHelper(new DeleteInitMenu());
Zend_Controller_Action_HelperBroker::addHelper(new DeleteInitDirectory());
foreach (['sales' => Sales_DeliveryorderController::class, 'contacts' => Contacts_InquiryController::class] as $module => $class) foreach ([true, false] as $allowed) {
	$db = $module === 'sales' ? deliveryorderFixture($allowed) : inquiryDeleteFixture($allowed);
	$before = $db->rows;
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$request = new DeletionRequest();
	$request->setModuleName($module)->setControllerName($module === 'sales' ? 'deliveryorder' : 'inquiry')->setActionName('delete')->setParam('id', 10);
	$request->body = json_encode(['id' => 10]);
	$response = new Zend_Controller_Response_Http();
	Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
	(new $class($request, $response))->deleteAction();
	$result = json_decode($response->getBody(), true);
	deletionCheck(!$result['ok'] && $db->rows === $before && !$db->writes && ($allowed ? $response->getHttpResponseCode() === 200 : $response->getHttpResponseCode() === 403), 'Actual controller initialization bypassed business/permission guards or changed data');
}
echo 'PASS: ' . ($checks - $initChecksStart) . " production controller initialization and no-directory-side-effect checks\n";
