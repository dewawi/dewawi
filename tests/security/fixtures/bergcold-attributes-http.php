<?php

$socket = getenv('DEWAWI_TECHNICAL_TEST_SOCKET');
$fixtureName = getenv('DEWAWI_BERGCOLD_ATTRIBUTE_TEST_FIXTURE') ?: 'bergcold-attributes.json';
if(!in_array($fixtureName, ['bergcold-attributes.json','bergcold-envelope-batch.json'], true) || !in_array(PHP_SAPI, ['cli', 'cli-server'], true) || !is_string($socket) || !preg_match('#^/tmp/dewawi-technical-test-[^/]+/mysql\.sock$#D', $socket) || !is_file(dirname($socket).'/'.$fixtureName)) { http_response_code(404); exit; }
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
$fixture = json_decode(file_get_contents($work.'/'.$fixtureName), true);
if(PHP_SAPI === 'cli') {
	if($fixtureName !== 'bergcold-attributes.json' || !in_array($argv[1] ?? '', ['limit', 'restore'], true)) exit(1);
	$db->update('item', ['deleted' => $argv[1] === 'limit' ? 0 : 1], ['clientid = ?' => $fixture['ownerid'], 'id IN (?)' => $fixture['limit_ids']]);
	exit;
}
$userId = $role === 'foreign' ? 20 : $fixture['userid']; $owner = $role === 'foreign' ? 200 : $fixture['ownerid'];
$user = $db->fetchRow('SELECT * FROM user WHERE id = ?', [$userId]);
Zend_Registry::set('User', $user); Zend_Registry::set('Client', $db->fetchRow('SELECT * FROM client WHERE id = ?', [$owner]));
if($role !== 'guest') Zend_Auth::getInstance()->getStorage()->write((object)['id' => $userId]);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if($path === '/browser') { header('Content-Type: text/html; charset=utf-8'); readfile($work.'/attribute-browser.html'); return; }
foreach(['/jquery.js' => '/library/jQuery/jquery-4.1.0.min.js', '/technical.js' => '/js/item-technical.js', '/ui.css' => '/css/ui.css'] as $route => $file) if($path === $route) { header('Content-Type: '.(str_ends_with($route, '.css') ? 'text/css' : 'text/javascript')); readfile($root.$file); return; }
if($path === '/state') {
    $state = []; foreach(['item', 'itematr', 'itematrset', 'technicaldataset', 'shopinquirydata', 'quote', 'quotepos'] as $table) $state[$table] = hash('sha256', json_encode($db->fetchAll('SELECT * FROM '.$table.' ORDER BY id')));
    header('Content-Type: application/json'); echo json_encode($state); return;
}
if($path === '/host') { echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/ui.css"><section data-technical-panel data-url="/items/item/technical/id/'.$fixture['itemid'].'"><button type="button" data-technical-open>Load</button><div data-technical-content></div></section><script src="/jquery.js"></script><script src="/technical.js"></script>'; return; }
if(!preg_match('#^/items/item/technical/id/([0-9]+)$#D', $path, $m)) { http_response_code(404); return; }
if($role === 'site') Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => 120, 'clientid' => $owner], [], ['catalog', 'inquiry']));
require_once $root.'/application/modules/items/controllers/ItemController.php';
class AttributeSizingHttpController extends Items_ItemController { public function init() { $this->view = new Zend_View(); } }
$request = new Zend_Controller_Request_Http(); $request->setBaseUrl('')->setModuleName('items')->setControllerName('item')->setActionName('technical')->setParam('id', $m[1]);
Zend_Controller_Front::getInstance()->setRequest($request)->getRouter()->addDefaultRoutes();
$response = new Zend_Controller_Response_Http(); $controller = new AttributeSizingHttpController($request, $response);
$controller->view->setScriptPath($root.'/application/modules/items/views/scripts');
Zend_Registry::set('Zend_Translate', new Zend_Translate('array', array_merge(require $root.'/languages/de_DE/default/messages.php', require $root.'/languages/de_DE/items/item.php'), 'de'));
$controller->technicalAction(); $response->sendHeaders();
if($response->getBody() !== '') { echo $response->getBody(); return; }
header('Content-Type: text/html; charset=UTF-8'); echo $controller->view->render('item/technical.phtml');
