<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start(); require __DIR__ . '/module-permissions.php'; ob_end_clean();
$start = $checks;
trait SpecialCalculation
{
	public bool $failCalculation = false;
	protected function calculateAndReloadPositions(array $params): void { $this->getPositionDb()->getAdapter()->rows['effects'][] = 'calculated'; if ($this->failCalculation) throw new RuntimeException('Injected calculation failure'); }
}
function specialPositionFixture(string $module, string $parent, string $type): DeletionMemoryAdapter
{
	$db = moduleDeleteFixture('tasks', ['view', 'edit', 'delete']);
	Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0]);
	$db->rows['permission'][0][$module] = json_encode([$module === 'items' ? 'item' : $parent => ['view', 'edit', 'delete']]);
	$db->rows[$parent] = [['id' => 10, 'clientid' => 7, 'deleted' => 0, 'state' => 100], ['id' => 20, 'clientid' => 9, 'deleted' => 0, 'state' => 100]];
	$db->rows[$parent . $type] = [['id' => 11, 'parentid' => 10, 'clientid' => 7, 'deleted' => 0, 'ordering' => 1, 'masterid' => 0, $type . 'setid' => 0], ['id' => 22, 'parentid' => 20, 'clientid' => 7, 'deleted' => 0, 'ordering' => 1, 'masterid' => 0, $type . 'setid' => 0]];
	return $db;
}
foreach (['items' => ['item', 'atr'], 'sales' => ['quote', 'pos'], 'purchases' => ['purchaseorder', 'pos'], 'processes' => ['process', 'pos'], 'tasks' => ['task', 'pos'], 'campaigns' => ['campaign', 'pos']] as $module => [$parent, $type]) {
	require_once $root . '/application/modules/' . $module . '/controllers/PositionController.php';
	Zend_Controller_Front::getInstance()->addControllerDirectory($root . '/application/modules/' . $module . '/controllers', $module);
	$class = 'Special_' . ucfirst($module) . 'Position'; eval('class ' . $class . ' extends ' . ucfirst($module) . '_PositionController { use ModuleDeleteInit, SpecialCalculation; }');
	foreach (['valid', 'foreign', 'calculation', 'readonly', 'invalid-parent'] as $case) {
		$db = specialPositionFixture($module, $parent, $type); $before = $db->rows;
		if ($case === 'readonly') { $db->rows[$parent][0]['state'] = 105; $before = $db->rows; }
		$_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = [];
		$r = new Zend_Controller_Request_Http(); $r->setModuleName($module)->setControllerName('position')->setActionName('delete')->setParams(['parent' => $parent, 'type' => $type, 'parentid' => $case === 'invalid-parent' ? '10junk' : 10])->setPost(['id' => $case === 'foreign' ? [11, 22] : [11], 'delete' => 'Yes']);
		$response = new Zend_Controller_Response_Http(); Zend_Controller_Front::getInstance()->setRequest($r)->setResponse($response);
		$c = new $class($r, $response); $c->failCalculation = $case === 'calculation'; $c->deleteAction(); $result = json_decode($response->getBody(), true);
		deletionCheck($case === 'valid' ? $result['ok'] && $db->rows[$parent . $type][0]['deleted'] === 1 && $db->rows['effects'] === ['calculated'] : !$result['ok'] && $db->rows === $before, 'Position special contract failed: ' . $module . '/' . $case);
	}
}
foreach (['items' => ['item', 'atr'], 'sales' => ['quote', 'pos'], 'purchases' => ['purchaseorder', 'pos'], 'processes' => ['process', 'pos']] as $module => [$parent, $type]) {
	require_once $root . '/application/modules/' . $module . '/controllers/PositionsetController.php';
	$class = 'Special_' . ucfirst($module) . 'Set'; eval('class ' . $class . ' extends ' . ucfirst($module) . '_PositionsetController { use ModuleDeleteInit; }');
	foreach ([['parent' => '../item'], ['type' => 'posset'], ['parentid' => '10junk']] as $invalid) {
		$db = specialPositionFixture($module, $parent, $type); $before = $db->rows;
		$r = new Zend_Controller_Request_Http(); $r->setModuleName($module)->setControllerName('positionset')->setActionName('delete')->setParams($invalid + ['parent' => $parent, 'type' => $type, 'parentid' => 10])->setPost(['id' => 11, 'parentid' => 10, 'delete' => 'Yes']);
		$response = new Zend_Controller_Response_Http(); Zend_Controller_Front::getInstance()->setRequest($r)->setResponse($response);
		(new $class($r, $response))->deleteAction();
		deletionCheck(in_array($response->getHttpResponseCode(), [400, 403], true) && !$db->transactions && $db->rows === $before, 'Malformed set context reached a model or transaction');
	}
}
foreach ([false, true] as $right) {
	$db = specialPositionFixture('sales', 'quote', 'pos');
	$db->rows['permission'][0]['items'] = '{"item":["delete","view","edit"]}';
	$db->rows['permission'][0]['sales'] = json_encode(['quote' => $right ? ['view', 'edit', 'delete'] : ['view', 'edit']]);
	$db->rows['pricerulepos'][0]['module'] = 'sales'; $db->rows['pricerulepos'][0]['controller'] = 'quotepos'; $before = $db->rows;
	[$result, $status] = moduleChildDelete('items', 'quote', 1, ModulePriceController::class, 'pricerulepos');
	deletionCheck($right ? $result['ok'] && $db->rows['effects'] === ['calculated'] : $status === 403 && !$result['ok'] && $db->rows === $before && !$db->transactions, 'Price rule deletion bypassed or lost the document delete right');
}
foreach (['tasks' => 'task', 'campaigns' => 'campaign'] as $module => $parent) foreach ([false, true] as $admin) {
	foreach ([null, ['view'], ['view', 'delete']] as $rights) {
		$db = moduleDeleteFixture($module, $rights, $admin);
		$context = (new Contacts_Model_DbTable_Emailattachment())->getParentContext(10, $module, $parent, 'delete');
		deletionCheck(($context !== null) === ($rights === ['view', 'delete']), 'Attachment deletion bypassed explicit task/campaign rights');
		$db->rows['emailattachment'] = [['id' => 1, 'documentid' => 10, 'clientid' => 7, 'deleted' => 0, 'module' => $module, 'controller' => $parent, 'filename' => 'fixture.txt']];
		$attachments = (new Contacts_Model_DbTable_Emailattachment())->getEmailattachments(10, $module, $parent);
		deletionCheck(count($attachments) === 1 && $attachments[0]['deletable'] === ($rights === ['view', 'delete']), 'Attachment UI exposed deletion without explicit parent rights');
	}
}
echo 'PASS: ' . ($checks - $start) . " special position/set/price rule authorization, context, readonly and calculation rollback assertions\n";
