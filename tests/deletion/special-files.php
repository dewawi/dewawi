<?php

$socket = PHP_SAPI === 'cli-server' ? getenv('DEWAWI_SPECIAL_SOCKET') : ($argv[1] ?? '');
if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true) || !preg_match('~^/tmp/dewawi-deletion-db-[a-zA-Z0-9_]+/mysql.sock$~D', $socket) || filetype($socket) !== 'socket') { http_response_code(404); exit; }
error_reporting(E_ALL & ~E_DEPRECATED);
$work = dirname($socket);
define('BASE_PATH', $work . '/files-fixture');
if (!is_dir(BASE_PATH)) mkdir(BASE_PATH, 0700);
require_once dirname(__DIR__) . '/security/fixtures/tenant-access.php';
require_once $root . '/application/controllers/MediaController.php';
require_once $root . '/application/modules/contacts/controllers/AttachmentController.php';
require_once $root . '/application/modules/admin/controllers/ExportController.php';
require_once $root . '/application/views/helpers/Media.php';
$db = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '', 'dbname' => 'deletion_cascades']);
$db->query('SET sql_mode = "NO_AUTO_VALUE_ON_ZERO"');
Zend_Db_Table::setDefaultAdapter($db);
Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());
Zend_Auth::getInstance()->getStorage()->write(['id' => 42]);
Zend_Registry::set('User', ['id' => 42, 'clientid' => 70, 'admin' => 0]);
Zend_Registry::set('Client', ['id' => 70, 'parentid' => 0]);
// Bootstrap registers the catalogue; controllers read it for their not-found messages.
Zend_Registry::set('DEEC_Translate', new DEEC_Translate('en_US'));
Zend_Controller_Action_HelperBroker::addHelper(new TenantAccessFlash());
Zend_Controller_Action_HelperBroker::getStaticHelper('json')->suppressExit = true;
Zend_Layout::startMvc();
Zend_Controller_Front::getInstance()->setControllerDirectory(['default' => $root . '/application/controllers', 'contacts' => $root . '/application/modules/contacts/controllers', 'admin' => $root . '/application/modules/admin/controllers']);
class SpecialMediaController extends MediaController
{
	public function init() { $this->initView(); $this->_user = Zend_Registry::get('User'); $this->view->client = Zend_Registry::get('Client'); }
}
class SpecialAttachmentController extends Contacts_AttachmentController
{
	public function init() { $this->_flashMessenger = $this->_helper->FlashMessenger; }
}
class SpecialExportController extends Admin_ExportController
{
	public function init() { $this->_user = Zend_Registry::get('User'); $this->_flashMessenger = $this->_helper->FlashMessenger; }
}
class SpecialFileRequest extends Zend_Controller_Request_Http
{
	public string $body = '';
	public function getRawBody() { return $this->body; }
}
function specialFileDelete(string $type, $ids, array $params = [], bool $xhr = true): array
{
	if (PHP_SAPI === 'cli') { $_SERVER['REQUEST_METHOD'] = 'POST'; $_SERVER['HTTP_X_REQUESTED_WITH'] = $xhr ? 'XMLHttpRequest' : ''; }
	$r = new SpecialFileRequest();
	$r->setParams($params);
	$r->setModuleName($type === 'attachment' ? 'contacts' : ($type === 'export' ? 'admin' : 'default'))->setControllerName($type)->setActionName('delete')->setParam('id', $ids);
	$r->body = json_encode(['id' => $ids]);
	$response = new Zend_Controller_Response_Http();
	Zend_Controller_Front::getInstance()->setRequest($r)->setResponse($response);
	$class = $type === 'attachment' ? SpecialAttachmentController::class : ($type === 'export' ? SpecialExportController::class : SpecialMediaController::class);
	if ($type === 'media') { $acl = new Application_Plugin_Acl(); $acl->setResponse($response); $acl->routeShutdown($r); if ($r->getControllerName() !== 'media') throw new RuntimeException('Real media ACL dispatch failed'); }
	(new $class($r, $response))->deleteAction();
	return [$response->getHttpResponseCode(), json_decode($response->getBody(), true)];
}
if (PHP_SAPI === 'cli-server') {
	$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
	if ($uri === '/css/ui.css') { header('Content-Type: text/css'); readfile($root . $uri); return; }
	if ($uri === '/jquery.js' || $uri === '/global.js') { header('Content-Type: application/javascript'); readfile($root . ($uri === '/jquery.js' ? '/library/jQuery/jquery-4.1.0.min.js' : '/js/global.js')); return; }
	if ($uri === '/reset') { $db->update('media', ['deleted' => 0], ['id = ?' => 9102]); specialFile(BASE_PATH . '/media/7/0/70/images/browser.png'); echo 'ok'; return; }
	if ($uri === '/frame') { $width = (int)($_GET['width'] ?? 390); echo '<meta name=viewport content=width=device-width><pre id=result>RUNNING</pre><iframe style="border:0;width:' . $width . 'px;height:850px" src="/browser?width=' . $width . '"></iframe>'; return; }
	if ($uri === '/browser') {
		$request = new Zend_Controller_Request_Http(); $request->setModuleName('items')->setControllerName('item')->setActionName('edit'); Zend_Controller_Front::getInstance()->setRequest($request);
		Zend_Controller_Front::getInstance()->getRouter()->addDefaultRoutes();
		$view = new Zend_View(); $view->assign(['module' => 'items', 'controller' => 'item', 'id' => 12, 'client' => Zend_Registry::get('Client'), 'media' => $db->fetchAll('SELECT * FROM media WHERE id = 9102 AND deleted = 0')]);
		$gallery = (new Zend_View_Helper_Media())->setView($view)->Media(['type' => 'image', 'path' => 'images']);
		header('Content-Type: text/html');
		echo '<!doctype html><meta name="viewport" content="width=device-width"><link rel="stylesheet" href="/css/ui.css"><div id="messages"></div><div id="content">' . $gallery . '</div><pre id="result">RUNNING</pre><script src="/jquery.js"></script><script>var module="items",controller="item",action="edit",id=12,baseUrl="",cookiePath="",language="en-US",dwMessages={MESSAGES_DELETE_CONFIRM:"Delete?",MESSAGES_SUCCESFULLY_DELETED:"Deleted"};var approvals=0,accept=false;window.confirm=function(){approvals++;return accept;};$.fn.datepicker=function(){return this;};function autosize(){}</script><script src="/global.js"></script>';
		echo <<<'HTML'
<script>$(function(){(async function(){try{
 const button=document.querySelector('[data-action="media-delete"]');if(!button)throw Error('Real renderer hid permitted media deletion');
 button.click();let state=await(await fetch('/state')).json();if(state.deleted!=='0'||!state.exists)throw Error('Cancel changed data');
 accept=true;button.click();button.click();
 for(let i=0;i<60&&document.querySelector('.image');i++)await new Promise(r=>setTimeout(r,25));
 state=await(await fetch('/state')).json();
 if(state.deleted!=='1'||state.exists||document.querySelector('.image')||approvals!==2||Object.keys(Dewawi.actionRequests).length)throw Error('Confirmed media deletion: '+JSON.stringify({state,images:document.querySelectorAll('.image').length,approvals,locks:Object.keys(Dewawi.actionRequests),messages:document.querySelector('#messages').textContent}));
 if(innerWidth!==Number(new URL(location.href).searchParams.get('width')))throw Error('Incorrect fixture viewport');
 if(document.documentElement.scrollWidth>innerWidth)throw Error('Horizontal overflow');
 document.querySelector('#result').textContent='PASS: actual renderer, confirmation/cancel, duplicate suppression, HTTP controller, MariaDB, physical file and DOM deletion';
}catch(e){document.querySelector('#result').textContent='FAIL: '+e.message;}if(parent!==window)parent.document.querySelector('#result').textContent=document.querySelector('#result').textContent;})();});</script>
HTML;
		return;
	}
	if ($uri === '/state') { header('Content-Type: application/json'); echo json_encode(['deleted' => $db->fetchOne('SELECT deleted FROM media WHERE id = 9102'), 'exists' => is_file(BASE_PATH . '/media/7/0/70/images/browser.png'), 'last' => is_file(BASE_PATH . '/last.json') ? json_decode(file_get_contents(BASE_PATH . '/last.json'), true) : null]); return; }
	if (preg_match('~^/(?:default/)?media/delete(?:/|$)~', $uri)) {
		$request = new Zend_Controller_Request_Http();
		Zend_Controller_Front::getInstance()->getRouter()->addDefaultRoutes()->route($request);
		[$status, $body] = specialFileDelete('media', $request->getParam('id'), $request->getParams());
		file_put_contents(BASE_PATH . '/last.json', json_encode([$status, $body])); http_response_code($status); header('Content-Type: application/json'); echo json_encode($body); return;
	}
	return false;
}
if (($argv[2] ?? '') === 'worker') { echo json_encode(specialFileDelete('attachment', [(int)($argv[3] ?? 9005)])); exit; }
$checks = 0;
function specialCheck(bool $ok, string $message): void { global $checks; if (!$ok) throw new RuntimeException($message); $checks++; }
function specialFile(string $path, string $content = 'fixture'): void { if (!is_dir(dirname($path))) mkdir(dirname($path), 0700, true); file_put_contents($path, $content); }
$db->update('permission', ['sales' => '{"quote":["view","edit","delete"]}', 'items' => '{"item":["view","edit","delete"]}'], ['id = ?' => 1]);
$db->insert('quote', ['id' => 9000, 'clientid' => 70]);
$directory = DEEC_Emailattachment::getDirectory('sales', 'quote', 9000, 70);
foreach ([9000 => 'one.pdf', 9001 => 'two.pdf', 9002 => 'original.pdf', 9003 => 'shared.pdf', 9004 => 'shared.pdf', 9005 => 'concurrent.pdf'] as $id => $name) {
	$db->insert('emailattachment', ['id' => $id, 'documentid' => 9000, 'clientid' => 70, 'filename' => $name, 'location' => $directory, 'module' => 'sales', 'controller' => 'quote', 'filesize' => 7]);
	specialFile($directory . '/' . $name);
}
$db->update('quote', ['quoteid' => 9000, 'filename' => 'original.pdf', 'completed' => 1], ['id = ?' => 9000]);
[$status] = specialFileDelete('attachment', [9002]);
specialCheck($status === 404 && is_file($directory . '/original.pdf') && (int)$db->fetchOne('SELECT deleted FROM emailattachment WHERE id = 9002') === 0, 'Original document attachment became deletable');
$db->update('quote', ['quoteid' => null, 'completed' => 0], ['id = ?' => 9000]);
$db->query("CREATE TRIGGER reject_attachment BEFORE UPDATE ON emailattachment FOR EACH ROW BEGIN IF NEW.id = 9001 AND NEW.deleted = 1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Injected attachment failure'; END IF; END");
[$status, $result] = specialFileDelete('attachment', [9000, 9001]);
specialCheck($status === 200 && !$result['ok'] && $result['deletedIds'] === [9000] && $result['blockedIds'] === [9001], 'Attachment partial result did not match committed rows');
specialCheck(!is_file($directory . '/one.pdf') && is_file($directory . '/two.pdf') && (int)$db->fetchOne('SELECT deleted FROM emailattachment WHERE id = 9001') === 0 && !glob($directory . '/.deleting-*'), 'Attachment SQL failure did not restore the file and row');
$db->query('DROP TRIGGER reject_attachment');
[$status, $result] = specialFileDelete('attachment', [9003]);
specialCheck($result['ok'] && is_file($directory . '/shared.pdf'), 'Deleting one shared-file reference removed another reference payload');
specialFileDelete('attachment', [9004]);
specialCheck(!is_file($directory . '/shared.pdf'), 'Deleting the last shared-file reference retained its payload');
$workers = [];
for ($i = 0; $i < 2; $i++) { $proc = proc_open([PHP_BINARY, __FILE__, $socket, 'worker'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes); $workers[] = [$proc, $pipes]; }
$deleted = [];
foreach ($workers as [$proc, $pipes]) { $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); if (proc_close($proc) !== 0) throw new RuntimeException($err); $answer = json_decode($out, true, 512, JSON_THROW_ON_ERROR); $deleted = array_merge($deleted, $answer[1]['deletedIds'] ?? []); }
specialCheck($deleted === [9005] && !is_file($directory . '/concurrent.pdf') && !glob($directory . '/.deleting-*'), 'Concurrent attachment deletions removed the payload more than once or left staged files');
$db->insert('emailattachment', ['id' => 9006, 'documentid' => 9000, 'clientid' => 70, 'filename' => 'issued.pdf', 'location' => $directory, 'module' => 'sales', 'controller' => 'quote', 'filesize' => 7]);
specialFile($directory . '/issued.pdf');
$db->beginTransaction();
$db->update('quote', ['completed' => 1, 'filename' => 'issued.pdf'], ['id = ?' => 9000]);
$worker = proc_open([PHP_BINARY, __FILE__, $socket, 'worker', '9006'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$waiting = false;
for ($attempt = 0; $attempt < 250; $attempt++) {
	if ((int)$db->fetchOne("SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND INFO LIKE '%quote%' AND INFO LIKE '%FOR UPDATE%'") > 0) { $waiting = true; break; }
	usleep(20000);
}
$db->commit();
$answer = json_decode(stream_get_contents($pipes[1]), true, 512, JSON_THROW_ON_ERROR); $err = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
specialCheck($waiting, 'Attachment deletion did not wait for the document lock: ' . json_encode($answer) . $err);
specialCheck(proc_close($worker) === 0 && empty($answer[1]['deletedIds']) && is_file($directory . '/issued.pdf') && (int)$db->fetchOne('SELECT deleted FROM emailattachment WHERE id = 9006') === 0, 'Concurrent finalization lost its immutable original: ' . $err);
$mediaDirectory = BASE_PATH . '/media/7/0/70/images';
foreach ([9100 => 'one.png', 9101 => 'two.png', 9102 => 'browser.png'] as $id => $name) { $db->insert('media', ['id' => $id, 'parentid' => 12, 'clientid' => 70, 'module' => 'items', 'controller' => 'item', 'type' => 'image', 'url' => $name, 'ordering' => 10]); specialFile($mediaDirectory . '/' . $name); }
Zend_Auth::getInstance()->clearIdentity();
$_SERVER['REQUEST_METHOD'] = 'POST';
$guest = new Zend_Controller_Request_Http(); $guest->setModuleName('default')->setControllerName('media')->setActionName('delete');
$response = new Zend_Controller_Response_Http(); $acl = new Application_Plugin_Acl(); $acl->setResponse($response); $acl->routeShutdown($guest);
specialCheck($response->getHttpResponseCode() === 403 && $guest->getControllerName() === 'error' && is_file($mediaDirectory . '/one.png'), 'Guest reached the media deletion controller');
Zend_Auth::getInstance()->getStorage()->write(['id' => 42]);
[$status] = specialFileDelete('media', 9100, [], false);
specialCheck($status === 400 && is_file($mediaDirectory . '/one.png'), 'Media deletion lost its existing AJAX request requirement');
[$status] = specialFileDelete('media', '9100junk');
specialCheck($status === 400 && is_file($mediaDirectory . '/one.png'), 'Malformed media ID was cast to a valid object');
$db->update('permission', ['items' => '{"item":["view","edit"]}'], ['id = ?' => 1]);
[$status] = specialFileDelete('media', 9100);
specialCheck($status === 403 && is_file($mediaDirectory . '/one.png'), 'Media deletion relied only on edit permission');
$db->update('permission', ['items' => '{"item":["view","edit","delete"]}'], ['id = ?' => 1]);
$db->query("CREATE TRIGGER reject_media BEFORE UPDATE ON media FOR EACH ROW BEGIN IF NEW.id = 9101 AND NEW.ordering <> OLD.ordering THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Injected media reorder failure'; END IF; END");
$before = $db->fetchAll('SELECT * FROM media ORDER BY id');
[$status, $result] = specialFileDelete('media', 9100);
specialCheck($status === 500 && !$result['ok'] && $before === $db->fetchAll('SELECT * FROM media ORDER BY id') && is_file($mediaDirectory . '/one.png') && !glob($mediaDirectory . '/.deleting-*'), 'Media reorder failure lost file/metadata atomicity');
$db->query('DROP TRIGGER reject_media');
[$status, $result] = specialFileDelete('media', 9100);
specialCheck($status === 200 && $result['ok'] && $result['id'] === 9100 && !is_file($mediaDirectory . '/one.png') && is_file($mediaDirectory . '/two.png'), 'Authorized media deletion or sibling payload changed');
[$status] = specialFileDelete('media', 9100);
specialCheck($status === 404, 'Repeated media deletion was accepted');
$export = BASE_PATH . '/files/export/7/0/70/export-fixture.zip'; specialFile($export, 'export canary');
foreach ([0, 1, [0, 1]] as $selection) {
	[$status, $result] = specialFileDelete('export', $selection);
	specialCheck($status === 403 && !$result['ok'] && file_get_contents($export) === 'export canary', 'Unstable export index deletion remained active or changed a file');
}
foreach ([9200, 9201] as $mediaId) $db->insert('media', ['id' => $mediaId, 'parentid' => 12, 'clientid' => 70, 'module' => 'items', 'controller' => 'item', 'type' => 'image', 'url' => 'shared.png']);
specialFile($mediaDirectory . '/shared.png');
specialFileDelete('media', 9200);
specialCheck(is_file($mediaDirectory . '/shared.png'), 'Media deletion removed a shared payload');
specialFileDelete('media', 9201);
specialCheck(!is_file($mediaDirectory . '/shared.png'), 'Media deletion retained the last-reference payload');
$db->insert('item', ['id' => 9100, 'clientid' => 99, 'sku' => 'foreign']);
$db->insert('media', ['id' => 9199, 'parentid' => 9100, 'clientid' => 99, 'module' => 'items', 'controller' => 'item', 'type' => 'image', 'url' => 'foreign.png']);
[$status] = specialFileDelete('media', 9199);
specialCheck($status === 403 && (int)$db->fetchOne('SELECT deleted FROM media WHERE id = 9199') === 0, 'Foreign media owner was changed');
Zend_Registry::set('User', ['id' => 42, 'clientid' => 71]);
Zend_Registry::set('Client', ['id' => 71, 'parentid' => 70, 'modules' => ['items' => 70, 'contacts' => 70]]);
[$status, $result] = specialFileDelete('media', 9101);
specialCheck($status === 200 && $result['ok'] && !is_file($mediaDirectory . '/two.png'), 'Authorized child media deletion used the selected client instead of the parent owner');
echo 'PASS: ' . $checks . " real-schema file deletion, SQL compensation, partial result, original protection and concurrent attachment checks\n";
