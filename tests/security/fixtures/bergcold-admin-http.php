<?php

// Disposable administration router: no application boot or installation credentials.
$socket = getenv('DEWAWI_TECHNICAL_TEST_SOCKET');
if(PHP_SAPI !== 'cli-server' || !is_string($socket) || !preg_match('#^/tmp/dewawi-technical-test-[^/]+/mysql\.sock$#D', $socket) || !is_file(dirname($socket).'/bergcold-admin.json')) { http_response_code(404); exit; }
$root = dirname(__DIR__, 3); $work = dirname($socket); $fixture = json_decode(file_get_contents($work.'/bergcold-admin.json'), true);
define('BASE_PATH', $work.'/article-files'); error_reporting(E_ALL & ~E_DEPRECATED); ini_set('display_errors', '0');
set_include_path($root.'/library'.PATH_SEPARATOR.get_include_path());
spl_autoload_register(static function($class) use ($root) {
 if($path = stream_resolve_include_path(str_replace('_','/',$class).'.php')) { require_once $path; return; }
 $parts = explode('_',$class); if(count($parts)<3) return; $module = array_shift($parts); $section = strtolower(array_shift($parts)).'s';
 $path = $root.($module === 'Application' ? '/application/' : '/application/modules/'.strtolower($module).'/').$section.'/'.implode('/',$parts).'.php'; if(is_file($path)) require_once $path;
});
putenv('DEWAWI_BERGCOLD_CATALOG_DIR='.$fixture['catalog_dir']); putenv('DEWAWI_BERGCOLD_PUBLICATION_DIR='.$fixture['publication_dir']);
$db = Zend_Db::factory('Pdo_Mysql', ['host'=>'localhost','unix_socket'=>$socket,'username'=>'root','password'=>'','dbname'=>'technical_fresh','charset'=>'utf8mb4']); Zend_Db_Table::setDefaultAdapter($db);
Zend_Session::start(['save_path'=>$work]); Zend_Layout::startMvc(); Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());
$role = $_SERVER['HTTP_X_TEST_ROLE'] ?? ''; $user = $db->fetchRow('SELECT * FROM user WHERE id = ?', [$role === 'foreign' ? 21 : 50]);
if($role === 'reader') $user['admin'] = 0;
Zend_Registry::set('User',$user); Zend_Registry::set('Client',$db->fetchRow('SELECT * FROM client WHERE id = ?', [$user['clientid']]));
if($role !== 'guest') Zend_Auth::getInstance()->getStorage()->write((object)['id'=>(int)$user['id'],'clientid'=>(int)$user['clientid']]);
if($role === 'site') Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id'=>$fixture['siteid'],'clientid'=>500],[],['catalog','inquiry']));
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if($path === '/js/bergcold-publication.js' || $path === '/library/jQuery/jquery-4.1.0.min.js') { header('Content-Type: application/javascript'); readfile($root.$path); return; }
if($path === '/browser') { readfile($work.'/admin-browser.html'); return; }
if($path === '/state') { $state=[]; foreach(['item','itematr','technicaldataset','shopinquirydata','quote','quotepos'] as $table) $state[$table]=hash('sha256',json_encode($db->fetchAll('SELECT * FROM '.$table.' ORDER BY id'))); header('Content-Type: application/json'); echo json_encode($state); return; }
if($path === '/public') {
 $form = $db->fetchRow('SELECT * FROM shopinquiryform WHERE id = ? AND clientid = 500 AND shopid = ? AND deleted = 0', [(int)($_GET['formid'] ?? 0), $fixture['siteid']]);
 if(!$form) { http_response_code(404); return; }
 Zend_Auth::getInstance()->clearIdentity(); Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => $fixture['siteid'], 'clientid' => 500], [], ['catalog','inquiry']));
 $config = Shops_Model_FormConfig::decode($form['fields']); $mapping = $config['_settings']['selection'];
 $result = (new Shops_Service_InquirySelection())->evaluate(Shops_Model_FormConfig::normalize($config), $config['_settings'], [$mapping['water_field'] => '10', $mapping['ambient_field'] => '25', $mapping['capacity_field'] => '0.1'], []);
 header('Content-Type: application/json'); echo json_encode(['available' => !empty($result['candidates']), 'manual' => empty($result['candidates']) && empty($result['invalid']), 'eligible' => $result['eligible']]); return;
}
if(!preg_match('#^/admin/shop/bergcold/id/([0-9]+)$#D',$path,$m)) { http_response_code(404); return; }
require_once $root.'/application/modules/admin/controllers/ShopController.php';
class BergcoldAdminHttpController extends Admin_ShopController { public function init() { $this->view = new Zend_View(); } }
$request = new Zend_Controller_Request_Http(); $request->setModuleName('admin')->setControllerName('shop')->setActionName('bergcold')->setParam('id',(int)$m[1]);
Zend_Controller_Front::getInstance()->setRequest($request); $response = new Zend_Controller_Response_Http();
$csrf = new Application_Plugin_Csrf(); $csrf->setRequest($request)->setResponse($response); $csrf->preDispatch($request);
if($request->getActionName() !== 'bergcold') { $response->sendResponse(); return; }
$controller = new BergcoldAdminHttpController($request,$response); $controller->view->setScriptPath($root.'/application/modules/admin/views/scripts');
Zend_Registry::set('Zend_Translate', new Zend_Translate('array',require $root.'/languages/de_DE/admin/admin.php','de'));
$controller->bergcoldAction(); $response->setBody('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'.$controller->view->render('shop/bergcold.phtml').'<script src="/library/jQuery/jquery-4.1.0.min.js"></script>'.$controller->view->headScript());
$csrf->dispatchLoopShutdown(); $response->setHeader('Content-Type','text/html; charset=utf-8'); $response->sendResponse();
