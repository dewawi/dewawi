<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$socket = $argv[1] ?? '';
if (!preg_match('~^/tmp/dewawi-deletion-db-[a-zA-Z0-9_]+/mysql.sock$~D', $socket) || filetype($socket) !== 'socket') throw new RuntimeException('Use the isolated database.py runner');
error_reporting(E_ALL & ~E_DEPRECATED);
require_once dirname(__DIR__) . '/security/fixtures/tenant-access.php';
require_once $root . '/application/controllers/helpers/Access.php';
require_once $root . '/application/modules/contacts/controllers/InquiryController.php';
require_once $root . '/application/controllers/TrashController.php';
Zend_Controller_Action_HelperBroker::addHelper(new Application_Controller_Action_Helper_Access());
Zend_Controller_Action_HelperBroker::addHelper(new TenantAccessFlash());
Zend_Controller_Action_HelperBroker::getStaticHelper('json')->suppressExit = true;
Zend_Layout::startMvc();
Zend_Controller_Front::getInstance()->setControllerDirectory(['default' => $root . '/application/controllers', 'contacts' => $root . '/application/modules/contacts/controllers']);
$db = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '', 'dbname' => 'deletion_cascades']);
Zend_Db_Table::setDefaultAdapter($db);
Zend_Registry::set('Client', ['id' => 70, 'parentid' => 0]);
Zend_Registry::set('User', ['id' => 42, 'clientid' => 70]);
// Bootstrap registers the catalogue; controllers read it for their not-found messages.
Zend_Registry::set('DEEC_Translate', new DEEC_Translate('en_US'));
class InquirySqlController extends Contacts_InquiryController
{
	public function init() { $this->_user = Zend_Registry::get('User'); $this->_flashMessenger = $this->_helper->FlashMessenger; }
	protected function beforeDelete(int $id, array $row): void { throw new LogicException('Protected inquiry reached beforeDelete'); }
	protected function afterDelete(int $id, array $row): void { throw new LogicException('Protected inquiry reached afterDelete'); }
}
class InquirySqlRequest extends Zend_Controller_Request_Http
{
	public string $body = '';
	public function getRawBody() { return $this->body; }
	public function getHeader($name) { return strtolower($name) === 'content-type' ? 'application/json' : parent::getHeader($name); }
}
function inquirySqlDelete(array $ids, bool $legacy = false): array
{
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$request = new InquirySqlRequest();
	$request->setModuleName($legacy ? 'default' : 'contacts')->setControllerName($legacy ? 'trash' : 'inquiry')->setActionName($legacy ? 'add' : 'delete');
	$request->body = json_encode(['module' => 'contacts', 'controller' => 'inquiry', 'id' => $ids]);
	$response = new Zend_Controller_Response_Http();
	$response->headersSentThrowsException = false;
	Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
	if ($legacy) {
		(new TrashController($request, $response))->addAction();
		if ($request->getControllerName() !== 'inquiry') throw new RuntimeException('Compatibility request failed to forward');
	}
	(new InquirySqlController($request, $response))->deleteAction();
	return [json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR), $response->getHttpResponseCode()];
}
if (($argv[2] ?? '') === 'worker') {
	echo "ready\n"; flush();
	$started = microtime(true);
	[$result, $status] = inquirySqlDelete([(int)$argv[3]]);
	echo json_encode(['result' => $result, 'status' => $status, 'duration' => microtime(true) - $started]);
	exit;
}
$checks = 0;
function inquirySqlCheck(bool $ok, string $message): void { global $checks; if (!$ok) throw new RuntimeException($message); $checks++; }
$db->update('permission', ['contacts' => '{"contact":["delete","view"]}'], ['id = ?' => 1]);
foreach ([6000 => [], 6001 => ['status' => 'in_progress'], 6002 => ['status' => 'completed'], 6003 => ['quoteid' => 7000], 6004 => [], 6005 => ['clientid' => 99], 6006 => ['status' => 'invalid'], 6010 => [], 6011 => [], 6012 => []] as $id => $data) {
	$db->insert('shopinquirydata', $data + ['id' => $id, 'clientid' => 70, 'status' => 'new', 'formid' => 1, 'shopid' => 1, 'token' => 'fixture-' . $id, 'data' => '{}']);
}
$db->insert('technicaldataset', ['id' => 6000, 'clientid' => 70, 'dataset_key' => 'deletion-fixture', 'revision' => 1, 'dataset_type' => 'fixture', 'schema_version' => 1, 'source_json' => '{}', 'payload_json' => '{}', 'payload_sha256' => str_repeat('0', 64), 'created' => '2026-11-23 10:00:00', 'createdby' => 42]);
function inquirySqlReview(int $id, int $inquiryId): array
{
	return ['id' => $id, 'clientid' => 70, 'inquiryid' => $inquiryId, 'itemsclientid' => 70, 'itemid' => 12, 'datasetid' => 6000, 'dataset_revision' => 1, 'dataset_sha256' => str_repeat('0', 64), 'version' => 1, 'request_key' => hash('sha256', (string)$id), 'status' => 'fixture', 'mathematical_status' => 'fixture', 'payload_json' => '{}', 'payload_sha256' => str_repeat('0', 64), 'record_sha256' => str_repeat('0', 64), 'created' => '2026-11-23 10:00:00', 'createdby' => 42];
}
$db->insert('inquirytechnicalreview', inquirySqlReview(6004, 6004));
$db->insert('emailmessage', ['id' => 6000, 'clientid' => 70, 'contactid' => 0, 'module' => 'shops', 'controller' => 'inquiry', 'documentid' => 0, 'sender' => 'fixture@example.invalid', 'recipient' => 'fixture@example.invalid']);
$snapshot = static function() use ($db): array {
	$rows = [];
	foreach (['shopinquirydata', 'inquirytechnicalreview', 'quote', 'emailmessage', 'emailmessageattachment', 'documentarchive', 'comment'] as $table) $rows[$table] = $db->fetchAll('SELECT * FROM ' . $db->quoteIdentifier($table) . ' ORDER BY id');
	return $rows;
};
$reasons = [6000 => 'UNVERIFIED', 6001 => 'UNVERIFIED', 6002 => 'STATUS', 6003 => 'QUOTE', 6004 => 'DOCUMENTATION', 6006 => 'STATUS'];
foreach ([false, true] as $legacy) foreach ([[6000], [6000, 6001, 6002, 6003, 6004, 6005, 6006, 6999]] as $ids) {
	$before = $snapshot();
	[$result, $status] = inquirySqlDelete($ids, $legacy);
	inquirySqlCheck($status === 200 && !$result['ok'] && $result['deletedIds'] === [] && $result['blockedIds'] === $ids && $snapshot() === $before, 'Single/batch inquiry denial changed SQL data or bypassed the business checks');
	foreach ($ids as $id) if (isset($reasons[$id])) inquirySqlCheck($result['blockedReasons'][$id] === 'MESSAGES_INQUIRY_DELETE_' . $reasons[$id], 'Incorrect SQL inquiry denial: ' . $id);
}
$db->update('shopinquirydata', ['status' => 'new'], ['id IN (?)' => [6002, 6003, 6004]]);
$db->update('emailmessage', ['deleted' => 1], ['id = ?' => 6000]);
$before = $snapshot();
[$result] = inquirySqlDelete([6002, 6003, 6004]);
inquirySqlCheck($result['deletedIds'] === [] && $result['blockedReasons'][6002] === 'MESSAGES_INQUIRY_DELETE_UNVERIFIED' && $result['blockedReasons'][6003] === 'MESSAGES_INQUIRY_DELETE_QUOTE' && $result['blockedReasons'][6004] === 'MESSAGES_INQUIRY_DELETE_DOCUMENTATION' && $snapshot() === $before, 'Status reset or deleted email bypassed historical protection');
foreach ([6010 => ['status' => 'completed'], 6011 => ['quoteid' => 7000], 6012 => []] as $id => $update) {
	$db->beginTransaction();
	$db->fetchRow('SELECT * FROM shopinquirydata WHERE id = ? FOR UPDATE', [$id]);
	if ($update) $db->update('shopinquirydata', $update, ['id = ?' => $id]);
	else $db->insert('inquirytechnicalreview', inquirySqlReview(6012, 6012));
	$process = proc_open([PHP_BINARY, __FILE__, $socket, 'worker', (string)$id], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	if (!is_resource($process)) throw new RuntimeException('Inquiry worker failed to start');
	if (fgets($pipes[1]) !== "ready\n") throw new RuntimeException('Inquiry worker failed to initialize');
	usleep(250000);
	inquirySqlCheck(proc_get_status($process)['running'], 'Delete did not wait for the concurrent inquiry writer');
	$db->commit();
	$payload = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]);
	fclose($pipes[1]); fclose($pipes[2]);
	if (proc_close($process) !== 0) throw new RuntimeException($error);
	$worker = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
	$reason = $id === 6010 ? 'STATUS' : ($id === 6011 ? 'QUOTE' : 'DOCUMENTATION');
	inquirySqlCheck($worker['duration'] >= 0.2 && $worker['status'] === 200 && $worker['result']['deletedIds'] === [] && $worker['result']['blockedReasons'][$id] === 'MESSAGES_INQUIRY_DELETE_' . $reason && (int)$db->fetchOne('SELECT deleted FROM shopinquirydata WHERE id = ?', [$id]) === 0, 'Inquiry deletion used stale status/quote/review data');
}
$db->update('permission', ['contacts' => '{"contact":["view"]}'], ['id = ?' => 1]);
$before = $snapshot();
[$result, $status] = inquirySqlDelete([6000]);
inquirySqlCheck($status === 403 && !$result['ok'] && $snapshot() === $before, 'Missing delete permission passed the SQL controller');
$db->update('permission', ['contacts' => '{"contact":["delete"]}'], ['id = ?' => 1]);
$db->query('RENAME TABLE inquirytechnicalreview TO unavailable_inquirytechnicalreview');
[$result, $status] = inquirySqlDelete([6000]);
inquirySqlCheck($status === 200 && $result['deletedIds'] === [] && $result['blockedReasons'][6000] === 'MESSAGES_INQUIRY_DELETE_UNVERIFIED' && (int)$db->fetchOne('SELECT deleted FROM shopinquirydata WHERE id = 6000') === 0, 'Unavailable documentation relation failed open or lost its readable denial');
$db->query('RENAME TABLE unavailable_inquirytechnicalreview TO inquirytechnicalreview');
echo 'PASS: ' . $checks . " real-schema inquiry policy, compatibility, missing relations and concurrent status/quote/documentation checks\n";
