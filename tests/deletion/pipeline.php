<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
error_reporting(E_ALL & ~E_DEPRECATED);
require_once dirname(__DIR__) . '/security/fixtures/tenant-access.php';
require_once $root . '/application/controllers/helpers/Access.php';
Zend_Controller_Action_HelperBroker::addHelper(new Application_Controller_Action_Helper_Access());
Zend_Controller_Action_HelperBroker::addHelper(new TenantAccessFlash());
Zend_Controller_Action_HelperBroker::getStaticHelper('json')->suppressExit = true;
Zend_Controller_Action_HelperBroker::getStaticHelper('redirector')->setExit(false);
Zend_Layout::startMvc();
Zend_Controller_Front::getInstance()->setControllerDirectory(['default' => $root . '/application/controllers', 'sales' => $root . '/application/modules/sales/controllers', 'contacts' => $root . '/application/modules/contacts/controllers', 'unknown' => $root . '/application/modules/sales/controllers', 'tasks' => $root . '/application/modules/tasks/controllers', 'campaigns' => $root . '/application/modules/campaigns/controllers', 'admin' => $root . '/application/modules/admin/controllers']);
Zend_Controller_Front::getInstance()->getRouter()->addDefaultRoutes();
$checks = 0;
function deletionCheck(bool $ok, string $message): void
{
	global $checks;
	if (!$ok) throw new RuntimeException($message);
	$checks++;
}
class DeletionMemoryAdapter extends ContactpersonTestAdapter
{
	private ?array $snapshot = null;
	public array $locks = [];
	public array $transactions = [];
	public function getConnection() { return new class($this) { public function __construct(private DeletionMemoryAdapter $db) {} public function inTransaction(): bool { return $this->db->active(); } }; }
	public function active(): bool { return $this->snapshot !== null; }
	public function fetchOne($sql, $bind = [], $fetchMode = null) {
		if ($sql === 'SELECT id FROM client WHERE id = ? AND deleted = 0 FOR UPDATE' && $this->active() && in_array((int)$bind[0], [7,70], true)) return (int)$bind[0];
		return parent::fetchOne($sql, $bind, $fetchMode);
	}
	public function beginTransaction() { if ($this->snapshot !== null) throw new LogicException('Nested transaction'); $this->snapshot = $this->rows; $this->transactions[] = 'begin'; return $this; }
	public function commit() { $this->snapshot = null; $this->transactions[] = 'commit'; return $this; }
	public function rollBack() { $this->rows = $this->snapshot; $this->snapshot = null; $this->transactions[] = 'rollback'; return $this; }
	public function query($sql, $bind = [])
	{
		if ($sql instanceof Zend_Db_Select && $sql->getPart(Zend_Db_Select::FOR_UPDATE)) {
			deletionCheck($this->snapshot !== null, 'Row lock outside transaction');
			$this->locks[] = $sql->getPart(Zend_Db_Select::WHERE);
		}
		return parent::query($sql, $bind);
	}
}
class DeletionFixtureDb extends DEEC_Model_DbTable_Entity
{
	protected $_name = 'deletefixture';
	protected string $parentField = '';
	protected ?string $orderingField = null;
}
class DeletionRequest extends Zend_Controller_Request_Http
{
	public string $body = '';
	public function getRawBody() { return $this->body; }
	public function getHeader($header) { return strtolower($header) === 'content-type' && $this->body !== '' ? 'application/json' : parent::getHeader($header); }
}
class DeletionFixtureController extends DEEC_Controller_Action
{
	public int $failId = 0;
	public function init() { $this->_user = Zend_Registry::get('User'); $this->_flashMessenger = $this->_helper->FlashMessenger; }
	protected function getDb(): DEEC_Model_DbTable_Entity { return new DeletionFixtureDb(); }
	protected function beforeDelete(int $id, array $row): void { $this->getDb()->getAdapter()->rows['effects'][] = 'before:' . $id; }
	protected function afterDelete(int $id, array $row): void
	{
		$this->getDb()->getAdapter()->rows['effects'][] = 'after:' . $id;
		if ($id === $this->failId) throw new Error('Private dependency failure');
	}
}
class DeletionMultiController extends Contacts_ContactpersonController
{
	public function init() { $this->_user = Zend_Registry::get('User'); $this->_flashMessenger = $this->_helper->FlashMessenger; }
	protected function validateMultiRow(int $id, array $row, array $post): ?string { return $id === 12 ? 'invalid_parent' : null; }
	protected function afterDelete(int $id, array $row): void { $this->getDb()->getAdapter()->rows['effects'][] = 'after:' . $id; }
}
function deletionFixture(): DeletionMemoryAdapter
{
	$source = tenantAccessFixture();
	$db = new DeletionMemoryAdapter(['host' => 'unused', 'username' => 'unused', 'password' => 'unused', 'dbname' => 'unused']);
	$db->rows = $source->rows;
	$db->rows['deletefixture'] = [
		['id' => 1, 'clientid' => 7, 'deleted' => 0, 'deletefixtureid' => 0],
		['id' => 2, 'clientid' => 7, 'deleted' => 0, 'deletefixtureid' => 22],
		['id' => 3, 'clientid' => 7, 'deleted' => 0, 'deletefixtureid' => 0],
		['id' => 4, 'clientid' => 9, 'deleted' => 0, 'deletefixtureid' => 0],
		['id' => 5, 'clientid' => 7, 'deleted' => 0, 'locked' => 99, 'lockedtime' => date('Y-m-d H:i:s')],
		['id' => 6, 'clientid' => 7, 'deleted' => 0, 'quoteid' => 600],
	];
	$db->rows['effects'] = [];
	$db->rows['email'] = [];
	Zend_Db_Table::setDefaultAdapter($db);
	return $db;
}
function deletionRequest($ids, string $class = DeletionFixtureController::class, string $module = 'sales', string $controller = 'quote', int $fail = 0, bool $json = true, string $method = 'POST'): array
{
	$_SERVER['REQUEST_METHOD'] = $method;
	$request = new DeletionRequest();
	$request->setModuleName($module)->setControllerName($controller)->setActionName('delete')->setParams(['module' => $module, 'controller' => $controller, 'action' => 'delete']);
	if ($json) $request->body = json_encode(['id' => $ids, 'module' => 'admin', 'controller' => 'user']);
	else $request->setPost(['id' => $ids])->setParam('id', $ids);
	$response = new Zend_Controller_Response_Http();
	Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
	$action = new $class($request, $response);
	if ($action instanceof DeletionFixtureController) $action->failId = $fail;
	$action->deleteAction();
	return [json_decode($response->getBody(), true), $response->getHttpResponseCode(), $response];
}
$db = deletionFixture();
[$result] = deletionRequest([1, '1', 2, 4, 999]);
deletionCheck(is_array($result) && $result['deletedIds'] === [1] && $result['blockedIds'] === [2, 4, 999] && !$result['ok'], 'Mixed batch must return exact committed IDs and deduplicate input');
deletionCheck($db->rows['effects'] === ['before:1', 'after:1'], 'Hooks must run once and only for deletable rows');
deletionCheck($db->rows['deletefixture'][3]['deleted'] === 0, 'Foreign tenant mutated');
[$result] = deletionRequest([1]);
deletionCheck(!$result['ok'] && $result['deletedIds'] === [], 'Repeated request claimed another deletion');
$db = deletionFixture();
[$result, $status] = deletionRequest([1, 3], fail: 3);
deletionCheck($status === 500 && $result['deletedIds'] === [] && !$result['ok'], 'Rolled-back batch reported deleted IDs');
deletionCheck(array_sum(array_column($db->rows['deletefixture'], 'deleted')) === 0 && $db->rows['effects'] === [], 'Throwable failed to roll back main rows and dependent writes');
deletionCheck(strpos(json_encode($result), 'Private') === false, 'Private exception leaked');
foreach ([[], 0, -1, '1junk', true, 1.5, [[1]], [1, 'oops'], '9223372036854775808'] as $ids) {
	$db = deletionFixture();
	[$result, $status] = deletionRequest($ids);
	deletionCheck($status === 400 && !$result['ok'] && $db->transactions === [], 'Invalid IDs started mutation: ' . json_encode($ids));
}
$db = deletionFixture();
[$result, $status] = deletionRequest([1], method: 'GET');
deletionCheck($status === 405 && !$result['ok'] && $db->transactions === [], 'GET delete accepted');
$db = deletionFixture();
$db->rows['permission'][0]['sales'] = '{"quote":["view"]}';
[$result, $status] = deletionRequest([1]);
deletionCheck($status === 403 && !$result['ok'] && $db->transactions === [], 'Missing delete permission accepted');
$db = deletionFixture();
[$result, $status] = deletionRequest([1], module: 'unknown');
deletionCheck($status === 403 && !$result['ok'] && $db->transactions === [], 'Missing module failed open');
$db = deletionFixture();
[$result] = deletionRequest([5, 6]);
deletionCheck($result['deletedIds'] === [] && $result['blockedIds'] === [5, 6], 'Active edit lock or historical document accepted');
$db = deletionFixture();
Zend_Registry::set('Client', ['id' => 1, 'parentid' => 1, 'modules' => ['contacts' => 1]]);
$db->rows['contactperson'][] = ['id' => 12, 'clientid' => 1, 'parentid' => 10, 'module' => 'contacts', 'controller' => 'contact', 'deleted' => 0, 'ordering' => 2];
[$result] = deletionRequest([11, 12, 22], DeletionMultiController::class, 'contacts', 'contactperson');
deletionCheck($result['deletedIds'] === [11] && $result['blockedIds'] === [12, 22], 'MultiEntity bypassed validation or parent authorization');
deletionCheck($db->rows['effects'] === ['after:11'], 'MultiEntity skipped or duplicated afterDelete');
$db = deletionFixture();
[$result] = deletionRequest(3);
deletionCheck($result['ok'] && $result['id'] === 3 && $result['deletedIds'] === [3], 'Scalar single-ID request lost its result');
$db = deletionFixture();
deletionRequest([1, 3], fail: 3, json: false);
deletionCheck($db->rows['deletefixture'][0]['deleted'] === 1 && $db->rows['deletefixture'][2]['deleted'] === 0 && $db->rows['effects'] === ['before:1', 'after:1'], 'Form batch lost a previously committed record or retained a failed record');
$db = deletionFixture();
$request = new Zend_Controller_Request_Http();
$request->setModuleName('tasks')->setControllerName('task')->setActionName('delete');
$acl = new Application_Plugin_Acl();
$response = new Zend_Controller_Response_Http();
$acl->setResponse($response);
$acl->routeShutdown($request);
deletionCheck($response->getHttpResponseCode() === 403, 'ACL failed open for a module without delete rights');
foreach (['tasks', 'campaigns'] as $module) {
	$db = deletionFixture();
	[$result, $status] = deletionRequest([1], module: $module);
	deletionCheck($status === 403 && !$result['ok'] && $db->transactions === [], 'Module without configured rights accepted: ' . $module);
}
$db = deletionFixture();
Zend_Registry::set('User', ['id' => 0, 'clientid' => 7]);
[$result, $status] = deletionRequest([1]);
deletionCheck($status === 403 && !$result['ok'], 'Unauthenticated controller execution accepted');
$db = deletionFixture();
[$result, $status] = deletionRequest([1], module: 'admin');
deletionCheck($status === 403 && !$result['ok'], 'Non-admin accepted administrative deletion');
echo 'PASS: ' . $checks . " deletion pipeline, hooks, rollback, input and authorization checks\n";
