<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Fresh schema and synthetic rows only; explicitly refuse application database sockets.
$socket = $argv[1] ?? '';
if (!preg_match('~^/tmp/dewawi-position-sets-db-[a-zA-Z0-9_]+/mysql.sock$~D', $socket)) throw new RuntimeException('Only isolated position set test sockets are accepted');
error_reporting(E_ALL & ~E_DEPRECATED);
ob_start();
$root = dirname(__DIR__, 2);
define('BASE_PATH', $root);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function(string $class) use ($root): void {
	if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) { require_once $path; return; }
	$parts = explode('_', $class); if (count($parts) < 3) return;
	$module = array_shift($parts); $base = $module === 'Application' ? '/application/' : '/application/modules/' . strtolower($module) . '/';
	$path = $root . $base . strtolower(array_shift($parts)) . 's/' . implode('/', $parts) . '.php'; if (is_file($path)) require_once $path;
});
$pdo = new PDO('mysql:unix_socket=' . $socket . ';charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if (!isset($argv[2])) {
	$pdo->exec('CREATE DATABASE position_sets_fixture');
	$pdo->exec('USE position_sets_fixture');
	$pdo->exec(file_get_contents($root . '/install/config/structure.sql'));
} else $pdo->exec('USE position_sets_fixture');
class PositionSetDbAdapter extends Zend_Db_Adapter_Pdo_Mysql
{
	public bool $failCalculation = false;
	public string $failureTable = 'quote';
	public function update($table, array $bind, $where = '')
	{
		if ($this->failCalculation && $table === $this->failureTable) throw new RuntimeException('Injected calculation failure');
		return parent::update($table, $bind, $where);
	}
}
$db = new PositionSetDbAdapter(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '', 'dbname' => 'position_sets_fixture', 'charset' => 'utf8mb4']);
Zend_Db_Table::setDefaultAdapter($db);
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0]); Zend_Registry::set('User', ['id' => 42, 'clientid' => 7, 'admin' => 1]);
Zend_Registry::set('Zend_Locale', new Zend_Locale('de_DE')); Zend_Registry::set('Zend_Currency', new Zend_Currency('EUR', 'de_DE'));
Zend_Session::$_unitTestEnabled = true; Zend_Layout::startMvc();
$directories = ['default' => $root . '/application/controllers'];
foreach (['sales', 'purchases', 'processes'] as $module) $directories[$module] = $root . '/application/modules/' . $module . '/controllers';
Zend_Controller_Front::getInstance()->setControllerDirectory($directories);
Zend_Controller_Front::getInstance()->getRouter()->addDefaultRoutes();
Zend_Controller_Action_HelperBroker::addPath($root . '/application/controllers/helpers', 'Application_Controller_Action_Helper');
Zend_Controller_Action_HelperBroker::getStaticHelper('json')->suppressExit = true;
Zend_Controller_Action_HelperBroker::getStaticHelper('redirector')->setExit(false);
trait PositionSetDbInit { public function init() { $this->_user = Zend_Registry::get('User'); $this->_date = date('Y-m-d H:i:s'); $this->_flashMessenger = $this->_helper->FlashMessenger; $this->view = new Zend_View(); } }
foreach (['sales', 'purchases', 'processes'] as $module) {
	foreach (['Position', 'Positionset'] as $controller) {
		require_once $root . '/application/modules/' . $module . '/controllers/' . $controller . 'Controller.php';
		eval('class Db' . ucfirst($module) . $controller . ' extends ' . ucfirst($module) . '_' . $controller . 'Controller { use PositionSetDbInit; }');
	}
}
require_once $root . '/application/modules/processes/controllers/ProcessController.php';
class PositionSetDbProcess extends Processes_ProcessController { use PositionSetDbInit; }
class PositionSetDbDocument extends DEEC_Controller_DocumentAction { use PositionSetDbInit; }
function seedSetDb(string $table, array $data): int
{
	global $pdo;
	foreach ($pdo->query('SHOW COLUMNS FROM `' . $table . '`')->fetchAll(PDO::FETCH_ASSOC) as $column) {
		if ($column['Field'] === 'id' || $column['Null'] === 'YES' || $column['Default'] !== null || array_key_exists($column['Field'], $data)) continue;
		$data[$column['Field']] = preg_match('/int|decimal|float|double/', $column['Type']) ? 0 : '';
	}
	$pdo->prepare('INSERT INTO `' . $table . '` (`' . implode('`,`', array_keys($data)) . '`) VALUES (' . implode(',', array_fill(0, count($data), '?')) . ')')->execute(array_values($data));
	return (int)$pdo->lastInsertId();
}
$checks = 0;
function setDbCheck(bool $ok, string $message): void { global $checks; if (!$ok) throw new RuntimeException($message); $checks++; }
function setDbAction(string $module, string $document, string $controller, string $action, int $parentId, array $params = [], array $post = []): array
{
	$_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = $post;
	$r = new Zend_Controller_Request_Http(); $r->setModuleName($module)->setControllerName($controller)->setActionName($action)->setParams($params + ['parent' => $document, 'parentid' => $parentId, 'type' => 'pos'])->setPost($post);
	$response = new Zend_Controller_Response_Http(); Zend_Controller_Front::getInstance()->setRequest($r)->setResponse($response);
	$class = 'Db' . ucfirst($module) . ucfirst($controller); (new $class($r, $response))->{$action . 'Action'}();
	return json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
}
if (($argv[2] ?? '') === 'worker') {
	echo json_encode($argv[4] === 'add'
		? setDbAction('sales', 'quote', 'positionset', 'add', (int)$argv[3])
		: setDbAction('sales', 'quote', 'position', 'apply', (int)$argv[3], ['id' => (int)$argv[4], 'setid' => (int)$argv[5]]));
	exit;
}
if (($argv[2] ?? '') === 'payload') {
	$module = $argv[3]; $type = $argv[4];
	require_once $root . '/application/modules/' . $module . '/controllers/helpers/Positions.php';
	$serviceClass = ucfirst($module) . '_Service_DocumentPayloadService';
	$document = $pdo->query('SELECT * FROM `' . $type . '` WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
	$service = new $serviceClass();
	$data = $service->build($document, $type);
	setDbCheck(count($data['positions']) === 5 && count($data['positionSets']) === 4 && isset($data['positionSets'][0]), 'Module payload omitted mixed or empty groups');
	setDbCheck($service->build($document, $type, ['historical_snapshot' => true, 'templateid' => 1])['positionSets'] === [], 'Historical reconstruction gained new grouping layout');
	echo 'PASS: actual ' . $module . '/' . $type . " payload includes mixed/empty groups and preserves historical reconstruction layout\n";
	exit;
}
seedSetDb('contact', ['id' => 1, 'clientid' => 7, 'contactid' => 12]);
seedSetDb('template', ['id' => 1, 'clientid' => 7, 'activated' => 1]);
$documents = ['sales' => ['quote', 'salesorder', 'invoice', 'deliveryorder', 'creditnote', 'reminder'], 'purchases' => ['quoterequest', 'purchaseorder'], 'processes' => ['process']];
$rights = ['userid' => 42, 'clientid' => 7];
foreach ($documents as $module => $types) $rights[$module] = json_encode(array_fill_keys($types, ['view', 'edit', 'add', 'delete']));
seedSetDb('permission', $rights);
$sourceQuote = 0;
foreach ($documents as $module => $types) foreach ($types as $type) {
	$parentId = seedSetDb($type, ($module === 'processes' ? [] : ['templateid' => 1, 'language' => 'de_DE']) + ['clientid' => 7, 'state' => 100, 'currency' => 'EUR', 'taxfree' => 0, 'title' => 'Synthetic document', 'contactid' => 12]);
	$master = seedSetDb($type . 'pos', ['clientid' => 7, 'parentid' => $parentId, 'possetid' => 0, 'masterid' => 0, 'ordering' => 1, 'price' => 100, 'quantity' => 2, 'taxrate' => 19, 'currency' => 'EUR', 'pricerulemaster' => 1, 'title' => 'Master']);
	$child = seedSetDb($type . 'pos', ['clientid' => 7, 'parentid' => $parentId, 'possetid' => 0, 'masterid' => $master, 'ordering' => 1, 'price' => 20, 'quantity' => 3, 'taxrate' => 7.7, 'currency' => 'EUR', 'title' => 'Child']);
	$ungrouped = seedSetDb($type . 'pos', ['clientid' => 7, 'parentid' => $parentId, 'possetid' => 0, 'masterid' => null, 'ordering' => 2, 'price' => 12.3456, 'quantity' => 1.2345, 'taxrate' => 7, 'currency' => 'EUR', 'title' => 'Ungrouped']);
	seedSetDb('pricerulepos', ['clientid' => 7, 'module' => $module, 'controller' => $type . 'pos', 'parentid' => $master, 'action' => 'bypercent', 'amount' => 10]);
	$sets = [];
	foreach (['First', 'Second', 'Empty'] as $title) { $set = setDbAction($module, $type, 'positionset', 'add', $parentId); setDbCheck($set['ok'], 'DB set creation failed'); $sets[] = $set['id']; $result = setDbAction($module, $type, 'positionset', 'edit', $parentId, ['id' => $set['id']], ['title' => $title]); setDbCheck($result['ok'], 'DB set naming failed'); }
	setDbCheck((int)$pdo->query('SELECT possetid FROM `' . $type . 'pos` WHERE id = ' . $master)->fetchColumn() === 0, 'DB first group adopted positions');
	$result = setDbAction($module, $type, 'position', 'apply', $parentId, ['id' => $master, 'setid' => $sets[0]]);
	setDbCheck($result['ok'] && (int)$pdo->query('SELECT possetid FROM `' . $type . 'pos` WHERE id = ' . $child)->fetchColumn() === $sets[0], 'DB assignment lost a legacy masterid=0 root or its child');
	$result = setDbAction($module, $type, 'positionset', 'copy', $parentId, ['id' => $sets[0]]); $copiedSet = $result['id'];
	setDbCheck($result['ok'] && (int)$pdo->query('SELECT COUNT(*) FROM `' . $type . 'pos` WHERE possetid = ' . $copiedSet)->fetchColumn() === 2, 'DB set copy lost hierarchy');
	$result = setDbAction($module, $type, 'positionset', 'apply', $parentId, ['id' => $copiedSet]);
	setDbCheck($result['ok'] && (int)$pdo->query('SELECT COUNT(*) FROM `' . $type . 'pos` WHERE parentid = ' . $parentId . ' AND deleted = 0 AND possetid = 0')->fetchColumn() === 3, 'DB ungroup lost positions');
	$class = ucfirst($module) . '_Model_DbTable_' . ucfirst($type . 'pos');
	$calc = Zend_Controller_Action_HelperBroker::getStaticHelper('Calculate')->calculate($pdo->query('SELECT * FROM `' . $type . '` WHERE id = ' . $parentId)->fetch(PDO::FETCH_ASSOC), (new $class())->getPositions($parentId), $module, $type);
	setDbCheck(abs(array_sum($calc['sets']['row']) - $calc['row']['subtotal']) < 0.000001 && abs($calc['sets']['row'][$sets[0]] - 234) < 0.000001, 'DB group rounding/price inheritance changed');
	if ($type === 'quote') $sourceQuote = $parentId;
}
foreach ($documents as $module => $types) foreach ($types as $type) {
	$process = proc_open([PHP_BINARY, __FILE__, $socket, 'payload', $module, $type], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	$out = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
	setDbCheck(proc_close($process) === 0, 'Module payload failed: ' . $out . $error);
	echo $out;
}
foreach ($documents as $module => $types) foreach ($types as $type) {
	$source = $pdo->query('SELECT * FROM `' . $type . '` WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
	if ($module === 'processes') $db->update('process', ['state' => 105], ['id = ?' => 1]);
	$r = new Zend_Controller_Request_Http(); $r->setModuleName($module)->setControllerName($type)->setActionName('copy')->setParam('id', 1);
	$response = new Zend_Controller_Response_Http(); Zend_Controller_Front::getInstance()->setRequest($r)->setResponse($response);
	$class = $module === 'processes' ? PositionSetDbProcess::class : PositionSetDbDocument::class;
	(new $class($r, $response))->copyAction(); $copy = json_decode($response->getBody(), true);
	setDbCheck($copy['ok'] && $copy['id'] !== 1, 'Actual document copy did not create a new parent');
	$copiedSets = $pdo->query('SELECT title FROM `' . $type . 'posset` WHERE parentid = ' . $copy['id'] . ' AND deleted = 0 ORDER BY ordering, id')->fetchAll(PDO::FETCH_COLUMN);
	setDbCheck($copiedSets === ['First', 'Second', 'Empty'], 'Actual document copy lost group order/titles');
	setDbCheck((int)$pdo->query('SELECT COUNT(*) FROM `' . $type . 'pos` WHERE parentid = ' . $copy['id'] . ' AND deleted = 0')->fetchColumn() === 5, 'Actual document copy lost grouped/ungrouped positions');
	if ($module === 'processes') {
		setDbCheck((int)$pdo->query('SELECT state FROM process WHERE id = ' . $copy['id'])->fetchColumn() === 100 && (int)$pdo->query('SELECT state FROM process WHERE id = 1')->fetchColumn() === 105, 'Process copy changed the completed source or retained its readonly state');
	}
}
// The real revision service preserves mixed/empty groups, mapping and source evidence.
$pdo->exec('UPDATE quote SET quoteid = 9001, completed = 1, state = 105 WHERE id = ' . $sourceQuote);
$sourceBefore = $pdo->query('SELECT * FROM quote WHERE id = ' . $sourceQuote)->fetch(PDO::FETCH_ASSOC);
$revision = (new Sales_Service_DocumentRevisionService())->create($sourceQuote, 'quote', 'Synthetic grouped revision', hash('sha256', 'position-sets'));
$sourceSets = $pdo->query('SELECT * FROM quoteposset WHERE parentid = ' . $sourceQuote . ' AND deleted = 0 ORDER BY ordering, id')->fetchAll(PDO::FETCH_ASSOC);
$targetSets = $pdo->query('SELECT * FROM quoteposset WHERE parentid = ' . $revision . ' AND deleted = 0 ORDER BY ordering, id')->fetchAll(PDO::FETCH_ASSOC);
setDbCheck(array_column($sourceSets, 'title') === array_column($targetSets, 'title') && count($targetSets) === 3, 'Revision lost ordered empty/mixed groups');
setDbCheck($sourceBefore === $pdo->query('SELECT * FROM quote WHERE id = ' . $sourceQuote)->fetch(PDO::FETCH_ASSOC), 'Revision changed issued source values');
setDbCheck((new Sales_Service_DocumentRevisionService())->create($sourceQuote, 'quote', 'Synthetic grouped revision', hash('sha256', 'position-sets')) === $revision, 'Revision retry duplicated groups');
// Actual generateAction covers module changes and atomic target creation.
foreach (['salesorder' => 'sales', 'invoice' => 'sales', 'purchaseorder' => 'purchases', 'process' => 'processes'] as $target => $module) {
	$r = new Zend_Controller_Request_Http(); $r->setModuleName('sales')->setControllerName('quote')->setActionName('generate')->setParams(['id' => $sourceQuote, 'target' => $target]);
	$response = new Zend_Controller_Response_Http(); Zend_Controller_Front::getInstance()->setRequest($r)->setResponse($response);
	(new PositionSetDbDocument($r, $response))->generateAction();
	$parent = $pdo->query('SELECT * FROM `' . $target . '` ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
	$targetSets = $pdo->query('SELECT * FROM `' . $target . 'posset` WHERE parentid = ' . $parent['id'] . ' AND deleted = 0 ORDER BY ordering, id')->fetchAll(PDO::FETCH_ASSOC);
	setDbCheck(array_column($sourceSets, 'title') === array_column($targetSets, 'title'), 'Generated ' . $target . ' lost group order/titles');
	$positions = $pdo->query('SELECT * FROM `' . $target . 'pos` WHERE parentid = ' . $parent['id'] . ' AND deleted = 0')->fetchAll(PDO::FETCH_ASSOC); $byId = array_column($positions, null, 'id');
	setDbCheck(count($positions) === 5, 'Generated document lost mixed positions');
	foreach ($positions as $position) if ($position['masterid']) setDbCheck(isset($byId[$position['masterid']]) && $byId[$position['masterid']]['possetid'] === $position['possetid'], 'Generated child has wrong master/set');
}
// Follow-up failures must roll back the parent, sets, positions and price rules together.
$beforeGenerated = [];
foreach (['salesorder', 'salesorderposset', 'salesorderpos', 'pricerulepos'] as $table) $beforeGenerated[$table] = $pdo->query('SELECT * FROM `' . $table . '` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$db->failCalculation = true; $db->failureTable = 'salesorder';
$r->setParam('target', 'salesorder');
try { (new PositionSetDbDocument($r, $response))->generateAction(); throw new LogicException('Failed follow-up generation was confirmed'); }
catch (RuntimeException $error) { setDbCheck($error->getMessage() === 'Injected calculation failure', 'Unexpected follow-up failure'); }
$db->failCalculation = false; $db->failureTable = 'quote';
foreach ($beforeGenerated as $table => $rows) setDbCheck($rows === $pdo->query('SELECT * FROM `' . $table . '` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), 'Failed follow-up retained ' . $table . ' changes');
$limited = json_decode($rights['sales'], true); $limited['salesorder'] = ['view']; $db->update('permission', ['sales' => json_encode($limited)], ['userid = ?' => 42]);
try { (new PositionSetDbDocument($r, $response))->generateAction(); throw new LogicException('Unauthorized follow-up creation succeeded'); }
catch (RuntimeException $error) { setDbCheck($error->getMessage() === 'Target document access denied', 'Unexpected target permission failure'); }
$db->update('permission', ['sales' => $rights['sales']], ['userid = ?' => 42]);
// A failed calculation rolls back assignments under a real InnoDB parent lock.
$before = $pdo->query('SELECT * FROM quotepos ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$db->failCalculation = true;
$result = setDbAction('sales', 'quote', 'position', 'apply', $revision, ['id' => (int)$pdo->query('SELECT id FROM quotepos WHERE parentid = ' . $revision . ' AND masterid IS NULL ORDER BY id LIMIT 1')->fetchColumn(), 'setid' => 0]);
$db->failCalculation = false;
setDbCheck(!$result['ok'] && $before === $pdo->query('SELECT * FROM quotepos ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), 'InnoDB rollback retained changed assignments');
// A writer waiting for the parent lock must observe another transaction's finalization.
$moving = (int)$pdo->query('SELECT id FROM quotepos WHERE parentid = ' . $revision . ' AND masterid IS NULL ORDER BY id LIMIT 1')->fetchColumn();
$db->beginTransaction(); (new Sales_Model_DbTable_Quote())->getByIdForUpdate($revision);
$process = proc_open([PHP_BINARY, __FILE__, $socket, 'worker', (string)$revision, (string)$moving, '0'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
usleep(300000);
setDbCheck(proc_get_status($process)['running'], 'Concurrent writer did not wait for the InnoDB parent lock');
$db->update('quote', ['state' => 105, 'completed' => 1], ['id = ?' => $revision]); $db->commit();
$out = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
setDbCheck(proc_close($process) === 0 && json_decode($out, true)['ok'] === false, 'Concurrent writer accepted finalized parent: ' . $out . $error);
setDbCheck($before === $pdo->query('SELECT * FROM quotepos ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), 'Concurrent rejected write changed positions');
// Both creators start while the parent is locked: no stale snapshot may duplicate orderings.
$draftId = (int)$pdo->query('SELECT id FROM quote WHERE state = 100 ORDER BY id LIMIT 1')->fetchColumn();
$db->beginTransaction(); (new Sales_Model_DbTable_Quote())->getByIdForUpdate($draftId);
$workers = [];
foreach ([1, 2] as $worker) {
	$process = proc_open([PHP_BINARY, __FILE__, $socket, 'worker', (string)$draftId, 'add', '0'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	$workers[] = [$process, $pipes];
}
usleep(300000); $db->commit();
foreach ($workers as [$process, $pipes]) {
	$out = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
	setDbCheck(proc_close($process) === 0 && json_decode($out, true)['ok'], 'Concurrent set creation failed: ' . $out . $error);
}
$orderings = $pdo->query('SELECT ordering FROM quoteposset WHERE parentid = ' . $draftId . ' AND deleted = 0 ORDER BY ordering')->fetchAll(PDO::FETCH_COLUMN);
setDbCheck(array_map('intval', $orderings) === [1, 2, 3, 4, 5], 'Concurrent set creation reused a stale ordering snapshot');
echo 'PASS: ' . $checks . " fresh-schema MariaDB checks; all nine documents, legacy roots, mixed groups, real revisions, follow-up generation and InnoDB rollback\n";
