<?php

$socket = getenv('DEWAWI_TECHNICAL_TEST_SOCKET');
if(PHP_SAPI !== 'cli-server' || !is_string($socket) || !preg_match('#^/tmp/dewawi-technical-test-[^/]+/mysql\.sock$#D', $socket) || !is_file(dirname($socket).'/article-technical.json')) { http_response_code(404); exit; }
$root = dirname(__DIR__, 3); $work = dirname($socket);
define('BASE_PATH', $work.'/article-files');
error_reporting(E_ALL & ~E_DEPRECATED); ini_set('display_errors', '0');
set_include_path($root.'/library'.PATH_SEPARATOR.get_include_path());
spl_autoload_register(static function(string $class) use ($root): void {
	if($file = stream_resolve_include_path(str_replace('_', '/', $class).'.php')) { require_once $file; return; }
	$parts = explode('_', $class); if(count($parts) < 3) return;
	$module = array_shift($parts); $section = strtolower(array_shift($parts)).'s';
	$file = $root.($module === 'Application' ? '/application/' : '/application/modules/'.strtolower($module).'/').$section.'/'.implode('/', $parts).'.php';
	if(is_file($file)) require_once $file;
});
Zend_Session::start(['save_path' => $work]);
Zend_Layout::startMvc();
Zend_Controller_Front::getInstance()->addControllerDirectory($root.'/application/controllers', 'default');
Zend_Controller_Front::getInstance()->addControllerDirectory($root.'/application/modules/items/controllers', 'items');
$db = Zend_Db::factory('Pdo_Mysql', ['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '', 'dbname' => 'technical_fresh', 'charset' => 'utf8']);
Zend_Db_Table::setDefaultAdapter($db);
Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());
$role = $_SERVER['HTTP_X_TEST_ROLE'] ?? '';
$userId = $role === 'foreign' ? 20 : 10; $owner = $role === 'foreign' ? 200 : 100;
$user = $db->fetchRow('SELECT * FROM user WHERE id = ?', [$userId]);
Zend_Registry::set('User', $user); Zend_Registry::set('Client', $db->fetchRow('SELECT * FROM client WHERE id = ?', [$owner]));
if($role !== 'guest') Zend_Auth::getInstance()->getStorage()->write((object)['id' => $userId]);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$itemId = 3500; $folder = 'items/'.(new DEEC_Directory())->getUrl($itemId, 100);
if($path === '/context') {
	require_once $root.'/application/views/helpers/FileManager.php';
	$view = new Zend_View(); $view->id = $itemId; $view->module = 'items'; $view->controller = 'item'; $view->action = 'edit';
	$helper = new Zend_View_Helper_FileManager(); $helper->setView($view); $helper->FileManager();
	$s = new Zend_Session_Namespace('FileManager');
	header('Content-Type: application/json'); echo json_encode(['csrf' => Items_Service_TechnicalFiles::csrf(), 'manager_csrf' => $s->csrf_token, 'folder' => $folder]); return;
}
if($path === '/fixture.xls') { header('Content-Type: application/vnd.ms-excel'); readfile(BASE_PATH.'/files/'.$folder.'/source.xls'); return; }
foreach(['/js/item-technical.js' => $root.'/js/item-technical.js', '/jquery.js' => $root.'/library/jQuery/jquery-1.12.4.min.js', '/css/ui.css' => $root.'/css/ui.css', '/browser' => $work.'/article-browser.html'] as $route => $file) if($path === $route) {
	header('Content-Type: '.($route === '/browser' ? 'text/html; charset=utf-8' : ($route === '/css/ui.css' ? 'text/css' : 'text/javascript'))); readfile($file); return;
}
if(preg_match('#^/library/FileManager/(dialog|upload|execute|ajax_calls)\.php$#D', $path, $m)) {
	require_once $root.'/application/controllers/MediaController.php';
	class ArticleManagerHttpController extends MediaController { public function init() {} }
	$request = new Zend_Controller_Request_Http(); $request->setBaseUrl('')->setModuleName('default')->setControllerName('media')->setActionName('manager')->setParam('managerName', 'FileManager')->setParam('managerScript', $m[1]);
	$response = new Zend_Controller_Response_Http();
	$controller = new ArticleManagerHttpController($request, $response); $controller->managerAction(); $response->sendResponse(); return;
}
if(!preg_match('#^/items/item/technical/id/([0-9]+)$#D', $path, $m)) { http_response_code(404); return; }
require_once $root.'/application/modules/items/controllers/ItemController.php';
class ArticleTechnicalHttpController extends Items_ItemController { public function init() { $this->view = new Zend_View(); } }
$request = new Zend_Controller_Request_Http(); $request->setBaseUrl('')->setModuleName('items')->setControllerName('item')->setActionName('technical')->setParam('id', $m[1]);
Zend_Controller_Front::getInstance()->setRequest($request)->getRouter()->addDefaultRoutes();
$response = new Zend_Controller_Response_Http(); $controller = new ArticleTechnicalHttpController($request, $response);
$controller->view->setScriptPath($root.'/application/modules/items/views/scripts');
Zend_Registry::set('Zend_Translate', new Zend_Translate('array', require $root.'/languages/de_DE/items/item.php', 'de'));
$controller->technicalAction(); $response->sendHeaders(); header('Content-Type: text/html; charset=UTF-8'); echo $controller->view->render('item/technical.phtml');
