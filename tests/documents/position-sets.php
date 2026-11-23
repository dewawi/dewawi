<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Real models, controllers, calculations and copies; all writes stay in memory.
ob_start(); require __DIR__ . '/calculation.php'; ob_end_clean();
$start = $checks;

function setFixture(string $module, string $document, bool $grouped = true): void
{
	global $adapter, $parent, $position, $child, $rule, $modules;
	$adapter->rows['permission'][0][$module] = json_encode(array_fill_keys($modules[$module], ['view', 'edit', 'add', 'delete']));
	$adapter->rows[$document] = [array_replace($parent, ['state' => 100, $document . 'id' => null, 'completed' => 0])];
	$adapter->rows[$document . 'posset'] = $grouped ? array_map(static fn($id) => ['id' => $id, 'parentid' => 1, 'clientid' => 7, 'deleted' => 0, 'ordering' => $id, 'title' => 'Group ' . $id, 'image' => '', 'description' => ''], [1, 2, 3]) : [];
	$adapter->rows[$document . 'pos'] = [$position, $child, array_replace($position, ['id' => 12, 'possetid' => $grouped ? 1 : 0, 'price' => 12.3456, 'quantity' => 1.2345, 'taxrate' => 7.7, 'pricerulemaster' => 0])];
	$adapter->rows['pricerulepos'] = [array_replace($rule, ['module' => $module, 'controller' => $document . 'pos'])];
}
function setRequest(string $module, string $document, string $controller, string $action, array $params = [], array $post = [], string $method = 'POST'): array
{
	$_SERVER['REQUEST_METHOD'] = $method; $_POST = $post;
	$request = new Zend_Controller_Request_Http();
	$request->setModuleName($module)->setControllerName($controller)->setActionName($action)->setParams($params + ['parent' => $document, 'parentid' => 1, 'type' => 'pos'])->setPost($post);
	$response = new Zend_Controller_Response_Http();
	Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
	$class = $controller === 'position' ? 'Read' . ucfirst($module) . 'PositionController' : 'Calculation' . ucfirst($module) . 'SetController';
	(new $class($request, $response))->{$action . 'Action'}();
	return [json_decode($response->getBody(), true), $response];
}
foreach ($modules as $module => $documents) foreach ($documents as $document) {
	setFixture($module, $document, false);
	$before = $adapter->rows[$document . 'pos'];
	[$result] = setRequest($module, $document, 'positionset', 'add');
	check($result['ok'] && $adapter->rows[$document . 'pos'] === $before, 'First set moved or changed existing positions: ' . $document);
	$setId = $result['id'];
	[$result] = setRequest($module, $document, 'position', 'apply', ['id' => 10, 'setid' => $setId]);
	check($result['ok'], 'Master assignment failed: ' . $document);
	check($adapter->rows[$document . 'pos'][0]['possetid'] === $setId && $adapter->rows[$document . 'pos'][1]['possetid'] === $setId && $adapter->rows[$document . 'pos'][1]['masterid'] === 10, 'Assignment split parent/child');
	check($adapter->rows[$document . 'pos'][2]['possetid'] === 0, 'Assignment moved unrelated master');
	[$result] = setRequest($module, $document, 'position', 'apply', ['id' => 10, 'setid' => 0]);
	check($result['ok'] && $adapter->rows[$document . 'pos'][1]['possetid'] === 0, 'Removing a position from its set split children');

	setFixture($module, $document);
	[$result] = setRequest($module, $document, 'position', 'apply', ['id' => 10, 'setid' => 2]);
	$calculation = $helper->direct(1, $module, $document);
	closeAmount($calculation['sets']['row'][2], 234, 'Group did not include inherited child result once');
	closeAmount($calculation['sets']['row'][1], round(12.3456 * 1.2345, 2), 'Group changed precise row rounding');
	closeAmount(array_sum($calculation['sets']['row']), $calculation['row']['subtotal'], 'Group sum differs from net document');
	[$result] = setRequest($module, $document, 'positionset', 'edit', ['id' => 2], ['title' => 'Changed title']);
	check($result['ok'] && $result['title'] === 'Changed title', 'Set title did not save');
	[$result] = setRequest($module, $document, 'positionset', 'sort', ['id' => 3], ['ordering' => 'up']);
	$class = ucfirst($module) . '_Model_DbTable_' . ucfirst($document . 'posset');
	check($result['ok'] && array_column((new $class())->getPositionSets(1)->toArray(), 'id') === [1, 3, 2], 'Set up ordering failed');
	[$result] = setRequest($module, $document, 'positionset', 'sort', ['id' => 2], ['ordering' => 1]);
	check($result['ok'] && array_column((new $class())->getPositionSets(1)->toArray(), 'id') === [2, 1, 3], 'Set numeric ordering failed');
	[$result] = setRequest($module, $document, 'positionset', 'copy', ['id' => 2]);
	$newSet = $result['id'];
	$classPos = ucfirst($module) . '_Model_DbTable_' . ucfirst($document . 'pos');
	$copies = (new $classPos())->getPositions(1, $newSet)->toArray();
	check($result['ok'] && count($copies) === 2 && $copies[1]['masterid'] === $copies[0]['id'], 'Set copy split hierarchy');
	check((new $class())->getPositionSet($newSet)['title'] === 'Changed title', 'Set copy lost title');
	closeAmount($helper->calculate($adapter->rows[$document][0], (new $classPos())->getPositions(1), $module, $document)['sets']['row'][$newSet], 234, 'Copied set changed price rules');
	$beforeCount = count($adapter->rows[$document . 'pos']);
	[$result] = setRequest($module, $document, 'positionset', 'apply', ['id' => $newSet]);
	check($result['ok'] && count($adapter->rows[$document . 'pos']) === $beforeCount, 'Ungroup deleted position records');
	foreach ($copies as $copy) { $row = (new $classPos())->getPosition($copy['id']); check(!$row['deleted'] && $row['possetid'] === 0, 'Ungroup lost a position'); }

	// Full mixed-document copy, also used by revisions, remaps every set including the empty group.
	$adapter->rows[$document][] = array_replace($adapter->rows[$document][0], ['id' => 2]);
	$sourceSets = (new $class())->getPositionSets(1)->toArray();
	$sourcePositions = (new $classPos())->getPositions(1);
	$adapter->beginTransaction();
	Zend_Controller_Action_HelperBroker::getStaticHelper('Position')->copyPositions($sourcePositions, 2, $module, $document, date('Y-m-d H:i:s'), null, 1);
	$adapter->commit();
	$targetSets = (new $class())->getPositionSets(2)->toArray();
	check(count($targetSets) === count($sourceSets) && array_column($targetSets, 'title') === array_column($sourceSets, 'title'), 'Document copy lost titles, ordering or empty groups');
	check(!array_intersect(array_column($sourceSets, 'id'), array_column($targetSets, 'id')), 'Document copy reused source group IDs');
	$targetPositions = (new $classPos())->getPositions(2)->toArray();
	check(count($targetPositions) === count($sourcePositions), 'Document copy omitted mixed positions');
	$targets = array_column($targetPositions, null, 'id');
	foreach ($targetPositions as $target) if ($target['masterid']) check(isset($targets[$target['masterid']]) && $targets[$target['masterid']]['possetid'] === $target['possetid'], 'Document copy lost parent/set mapping');
	closeAmount($adapter->rows[$document][1]['subtotal'], $adapter->rows[$document][0]['subtotal'], 'Document copy changed subtotal');

	// Zero remains the supported target for copies without a group.
	setFixture($module, $document);
	$adapter->beginTransaction();
	Zend_Controller_Action_HelperBroker::getStaticHelper('Position')->copyPositions((new $classPos())->getPositions(1), 1, $module, $document, date('Y-m-d H:i:s'), 0);
	$adapter->commit();
	check(count($adapter->rows[$document . 'posset']) === 3 && count((new $classPos())->getPositions(1, 0)) === 5, 'Copying to ungrouped positions created a set or lost rows');

	// Rejected mutations must be atomic, even when stale routing preceded finalization.
	foreach (['foreign-set', 'foreign-tenant', 'foreign-parent', 'child', 'invalid-id', 'readonly', 'permission', 'failure', 'stale'] as $case) {
		setFixture($module, $document);
		$params = ['id' => 10, 'setid' => 2];
		if ($case === 'foreign-set') $adapter->rows[$document . 'posset'][1]['parentid'] = 2;
		if ($case === 'foreign-tenant') $adapter->rows[$document . 'posset'][1]['clientid'] = 8;
		if ($case === 'foreign-parent') $adapter->rows[$document . 'pos'][0]['parentid'] = 2;
		if ($case === 'child') $params['id'] = 11;
		if ($case === 'invalid-id') $params['setid'] = '2junk';
		if ($case === 'readonly') $adapter->rows[$document][0]['completed'] = 1;
		if ($case === 'readonly' && $module === 'processes') $adapter->rows[$document][0]['state'] = 105;
		if ($case === 'permission') $adapter->rows['permission'][0][$module] = json_encode([$document => ['view']]);
		if ($case === 'failure') $adapter->failUpdateTable = $document;
		if ($case === 'stale') $adapter->beforeTransaction = static function () use ($adapter, $document): void { $adapter->rows[$document][0]['state'] = 105; };
		$expected = $adapter->rows;
		if ($case === 'stale') $expected[$document][0]['state'] = 105;
		[$result] = setRequest($module, $document, 'position', 'apply', $params);
		check($result['ok'] === false && $adapter->rows === $expected, 'Rejected assignment changed data: ' . $document . '/' . $case);
		$adapter->failUpdateTable = null;
	}
	foreach (['edit', 'sort', 'copy', 'apply', 'delete'] as $action) foreach (['parent', 'tenant', 'readonly', 'permission', 'get'] as $case) {
		setFixture($module, $document);
		if ($case === 'parent') $adapter->rows[$document . 'posset'][1]['parentid'] = 2;
		if ($case === 'tenant') $adapter->rows[$document . 'posset'][1]['clientid'] = 8;
		if ($case === 'readonly') $adapter->rows[$document][0]['state'] = 105;
		if ($case === 'permission') $adapter->rows['permission'][0][$module] = json_encode([$document => ['view']]);
		$expected = $adapter->rows;
		$post = $action === 'delete' ? ['id' => 2, 'parentid' => 1, 'delete' => 'Yes'] : ($action === 'edit' ? ['title' => 'Invalid'] : ['ordering' => 'up']);
		[$result] = setRequest($module, $document, 'positionset', $action, ['id' => 2], $post, $case === 'get' ? 'GET' : 'POST');
		check($result['ok'] === false && $adapter->rows === $expected, 'Rejected set mutation changed data: ' . $document . '/' . $action . '/' . $case);
	}
}
echo 'PASS: ' . ($checks - $start) . " position set checks across all nine document types; grouping, sums, copies, isolation, permissions, readonly and rollback\n";
