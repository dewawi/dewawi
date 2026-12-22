<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$socket = $argv[1] ?? '';
if (!preg_match('~^/tmp/dewawi-deletion-db-[a-zA-Z0-9_]+/mysql.sock$~D', $socket) || filetype($socket) !== 'socket') throw new RuntimeException('Use the isolated database.py runner');
error_reporting(E_ALL & ~E_DEPRECATED);
require_once dirname(__DIR__) . '/security/fixtures/tenant-access.php';
require_once $root . '/application/controllers/helpers/Access.php';
Zend_Controller_Action_HelperBroker::addHelper(new Application_Controller_Action_Helper_Access());
Zend_Controller_Action_HelperBroker::addHelper(new TenantAccessFlash());
Zend_Controller_Action_HelperBroker::getStaticHelper('json')->suppressExit = true;
Zend_Layout::startMvc();
Zend_Controller_Front::getInstance()->setControllerDirectory(['sales' => $root . '/application/modules/sales/controllers']);
if (($argv[2] ?? '') !== 'worker') {
	$pdo = new PDO('mysql:unix_socket=' . $socket, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	$pdo->exec('CREATE DATABASE deletion_test');
	$pdo = null;
}
$db = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '', 'dbname' => 'deletion_test']);
Zend_Db_Table::setDefaultAdapter($db);
Zend_Registry::set('Client', ['id' => 7]);
Zend_Registry::set('User', ['id' => 42, 'clientid' => 7]);
// Bootstrap registers the catalogue; controllers read it for their not-found messages.
Zend_Registry::set('DEEC_Translate', new DEEC_Translate('en_US'));
class DeletionDatabaseModel extends DEEC_Model_DbTable_Entity
{
	protected $_name = 'deletionfixture';
	protected string $parentField = '';
	protected ?string $orderingField = null;
}
class DeletionDatabaseRequest extends Zend_Controller_Request_Http
{
	public string $body = '';
	public function getRawBody() { return $this->body; }
	public function getHeader($name) { return strtolower($name) === 'content-type' ? 'application/json' : parent::getHeader($name); }
}
class DeletionDatabaseController extends DEEC_Controller_Action
{
	public int $failId = 0;
	public function init() { $this->_user = Zend_Registry::get('User'); $this->_flashMessenger = $this->_helper->FlashMessenger; }
	protected function getDb(): DEEC_Model_DbTable_Entity { return new DeletionDatabaseModel(); }
	protected function afterDelete(int $id, array $row): void
	{
		$db = $this->getDb()->getAdapter();
		$db->insert('deletioneffect', ['recordid' => $id]);
		if ($id === 5) usleep(200000);
		if ($id === $this->failId) throw new Error('Injected dependent write failure');
	}
}
function deletionDatabaseRequest(array $ids, int $fail = 0): array
{
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$request = new DeletionDatabaseRequest();
	$request->setModuleName('sales')->setControllerName('quote')->setActionName('delete');
	$request->body = json_encode(['id' => $ids]);
	$response = new Zend_Controller_Response_Http();
	Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
	$controller = new DeletionDatabaseController($request, $response);
	$controller->failId = $fail;
	$controller->deleteAction();
	return json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
}
if (($argv[2] ?? '') === 'worker') {
	echo json_encode(deletionDatabaseRequest([5]));
	exit;
}
$db->query('CREATE TABLE permission (id INT PRIMARY KEY, userid INT, clientid INT, deleted TINYINT DEFAULT 0, sales TEXT) ENGINE=InnoDB');
$db->query('CREATE TABLE deletionfixture (id INT PRIMARY KEY, deletionfixtureid INT DEFAULT 0, clientid INT, deleted TINYINT DEFAULT 0, modified DATETIME, modifiedby INT) ENGINE=InnoDB');
$db->query('CREATE TABLE deletioneffect (id INT AUTO_INCREMENT PRIMARY KEY, recordid INT) ENGINE=InnoDB');
$db->insert('permission', ['id' => 1, 'userid' => 42, 'clientid' => 7, 'sales' => '{"quote":["delete"]}']);
foreach ([1, 2, 3, 4, 5] as $id) $db->insert('deletionfixture', ['id' => $id, 'deletionfixtureid' => $id === 2 ? 100 : 0, 'clientid' => $id === 4 ? 9 : 7]);
function databaseCheck(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$result = deletionDatabaseRequest([1, 2, 4, 999, 1]);
databaseCheck($result['deletedIds'] === [1] && $result['blockedIds'] === [2, 4, 999] && !$result['ok'], 'Real SQL partial result differs from committed rows');
databaseCheck((int)$db->fetchOne('SELECT COUNT(*) FROM deletioneffect') === 1, 'Real SQL hook count differs');
$db->update('deletionfixture', ['deleted' => 0], ['id = ?' => 1]);
$db->query('DELETE FROM deletioneffect');
$result = deletionDatabaseRequest([1, 3], 3);
databaseCheck($result['deletedIds'] === [] && !$result['ok'], 'Real SQL rollback reported success');
databaseCheck((int)$db->fetchOne('SELECT SUM(deleted) FROM deletionfixture') === 0 && (int)$db->fetchOne('SELECT COUNT(*) FROM deletioneffect') === 0, 'InnoDB did not roll back all dependent effects');
$workers = [];
for ($i = 0; $i < 2; $i++) {
	$process = proc_open([PHP_BINARY, __FILE__, $socket, 'worker'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	if (!is_resource($process)) throw new RuntimeException('Worker could not start');
	$workers[] = [$process, $pipes];
}
$results = [];
foreach ($workers as [$process, $pipes]) {
	$payload = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]);
	fclose($pipes[1]); fclose($pipes[2]);
	if (proc_close($process) !== 0) throw new RuntimeException($error);
	$results[] = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
}
$deleted = array_merge(...array_column($results, 'deletedIds'));
$blocked = array_merge(...array_column($results, 'blockedIds'));
databaseCheck($deleted === [5] && $blocked === [5], 'Concurrent requests deleted the same row twice or gave inconsistent results');
databaseCheck((int)$db->fetchOne('SELECT COUNT(*) FROM deletioneffect WHERE recordid = 5') === 1, 'Concurrent requests duplicated dependent effects');
echo "PASS: isolated InnoDB batch rollback, tenant scope, partial results and two concurrent deletion requests\n";
