<?php

// Item option data over HTTP: the real option tab of the item, the ERP scripts and the position edit action behind the CSRF
// plugin, with permissions and tenant scope. Only for disposable technical test databases (tests/ui/item-options.py).
$socket = getenv('DEWAWI_TECHNICAL_TEST_SOCKET');
if(PHP_SAPI !== 'cli-server' || !is_string($socket) || !preg_match('#^/tmp/dewawi-technical-test-[^/]+/mysql\.sock$#D', $socket) || !is_file(dirname($socket).'/item-options.json')) { http_response_code(404); exit; }
$root = dirname(__DIR__, 3); $work = dirname($socket);
$fixture = json_decode(file_get_contents($work.'/item-options.json'), true);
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
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
// Scripts in the order of the ERP layout.
$files = ['/css/ui.css' => 'text/css', '/library/jQuery/jquery-4.1.0.min.js' => 'text/javascript', '/library/jQuery/formatCurrency/jquery.formatCurrency-1.4.0.min.js' => 'text/javascript',
	'/library/jQuery/datepicker/datepicker.js' => 'text/javascript', '/library/jQuery/jquery.autosize.min.js' => 'text/javascript', '/js/global.js' => 'text/javascript'];
if(isset($files[$path])) { header('Content-Type: '.$files[$path]); readfile($root.$path); return; }
if($path === '/browser') { header('Content-Type: text/html; charset=utf-8'); readfile($work.'/item-options-browser.html'); return; }
Zend_Session::start(['save_path' => $work]);
Zend_Layout::startMvc();
$db = Zend_Db::factory('Pdo_Mysql', ['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '', 'dbname' => 'technical_fresh', 'charset' => 'utf8']);
Zend_Db_Table::setDefaultAdapter($db);
Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());
$role = $_SERVER['HTTP_X_TEST_ROLE'] ?? '';
[$userId, $clientId] = $role === 'foreign' ? [20, 200] : [50, 500];
$user = $db->fetchRow('SELECT * FROM user WHERE id = ?', [$userId]); $user['clientid'] = $clientId;
Zend_Registry::set('User', $user);
Zend_Registry::set('Client', $db->fetchRow('SELECT * FROM client WHERE id = ?', [$clientId]));
Zend_Auth::getInstance()->getStorage()->write((object)$user);
Zend_Registry::set('Zend_Locale', new Zend_Locale('de_DE'));
$translator = new DEEC_Translate('de_DE'); $translator->loadModule('items'); Zend_Registry::set('DEEC_Translate', $translator);
if($path === '/state') {
	header('Content-Type: application/json');
	echo json_encode($db->fetchAssoc('SELECT sku, deliverymode, configgroup, recommended, technicalref, includes, excludes, requires FROM itemopt WHERE parentid = ? AND clientid = 500 AND deleted = 0 ORDER BY ordering', [$fixture['item']])); return;
}
if($path === '/') {
	$view = new Zend_View();
	$view->addScriptPath($root.'/application/modules/items/views/scripts');
	$view->addHelperPath($root.'/application/views/helpers', 'Zend_View_Helper');
	$view->addHelperPath($root.'/application/modules/items/views/helpers', 'Zend_View_Helper');
	$view->itemOptions = (new Items_Model_DbTable_Itemopt())->setClientId(500)->getPositions($fixture['item']);
	$scripts = '';
	foreach(array_keys($files) as $file) if($file !== '/css/ui.css') $scripts .= '<script src="'.$file.'"></script>';
	header('Content-Type: text/html; charset=utf-8');
	echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="dewawi-csrf-token" content="'.htmlspecialchars(DEEC_Session::csrfToken()).'">'
		.'<link rel="stylesheet" href="/css/ui.css"><script>var baseUrl="",language="de-DE",module="items",controller="item",action="view",id='.(int)$fixture['item'].',cookiePath="/";window.fixtureErrors=[];addEventListener("error",e=>fixtureErrors.push(e.message));</script></head>'
		.'<body><div id="messages"></div><main class="dw-page-main"><section class="dw-card"><h2>Optionen</h2>'.$view->Options().'</section></main>'.$scripts.'<script>$(function(){window.fixtureReady=true;});</script></body></html>';
	return;
}
if(!preg_match('#^/items/position/edit((?:/[a-z]+/[0-9a-z]+)*)$#D', $path, $m)) { http_response_code(404); return; }
require_once $root.'/application/modules/items/controllers/PositionController.php';
class ItemOptionsHttpController extends Items_PositionController { public function init() { $this->view = new Zend_View(); $this->view->addHelperPath(dirname(__DIR__, 3).'/application/views/helpers', 'Zend_View_Helper'); } }
$request = new Zend_Controller_Request_Http(); $request->setBaseUrl('')->setModuleName('items')->setControllerName('position')->setActionName('edit');
$pairs = array_chunk(explode('/', trim($m[1], '/')), 2);
foreach($pairs as $pair) if(count($pair) === 2) $request->setParam($pair[0], $pair[1]);
$response = new Zend_Controller_Response_Http();
$plugin = new Application_Plugin_Csrf(); $plugin->setRequest($request); $plugin->setResponse($response); $plugin->preDispatch($request);
if($response->getHttpResponseCode() !== 200) { http_response_code($response->getHttpResponseCode()); header('Content-Type: application/json'); echo json_encode(['ok' => false, 'message' => 'MESSAGES_ACCESS_DENIED']); return; }
Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response)->addModuleDirectory($root.'/application/modules')->getRouter()->addDefaultRoutes();
$controller = new ItemOptionsHttpController($request, $response);
$controller->editAction();
$response->sendResponse();
