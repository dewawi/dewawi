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
if(preg_match('~^/(css|js|library/jQuery|images)/~', $path)) {
 $asset = realpath($root.$path);
 if(!$asset || !str_starts_with($asset, $root.'/') || !preg_match('/\.(css|js|png|gif|svg|ico)$/', $asset, $extension)) { http_response_code(404); return; }
 header('Content-Type: '.(['css' => 'text/css', 'js' => 'application/javascript', 'png' => 'image/png', 'gif' => 'image/gif', 'svg' => 'image/svg+xml', 'ico' => 'image/x-icon'][$extension[1]])); readfile($asset); return;
}
if($path === '/browser') { readfile($work.'/admin-browser.html'); return; }
if($path === '/away') { echo '<a href="/admin/shop/bergcold/id/'.(int)$fixture['siteid'].'?formid='.(int)$fixture['selection']['formid'].'">Reopen configuration</a>'; return; }
if($path === '/state') { $state=[]; foreach(['item','itematr','technicaldataset','shopinquirydata','quote','quotepos'] as $table) $state[$table]=hash('sha256',json_encode($db->fetchAll('SELECT * FROM '.$table.' ORDER BY id'))); header('Content-Type: application/json'); echo json_encode($state); return; }
if($path === '/configuration-state') {
 $form = $db->fetchRow('SELECT * FROM shopinquiryform WHERE id = ? AND clientid = 500 AND shopid = ? AND deleted = 0', [(int)($_GET['formid'] ?? 0), $fixture['siteid']]);
 if(!$form) { http_response_code(404); return; }
 $settings = json_decode($form['fields'], true)['_settings']['selection']; $key = $settings['publication_key'] ?? 'website:'.$fixture['siteid'].':form:'.$form['id'].':bergcold';
 $manifestPath = $fixture['publication_dir'].'/500-'.$fixture['siteid'].'-'.hash('sha256', $key).'.json';
 $bytes = is_file($manifestPath) ? file_get_contents($manifestPath) : ''; $manifest = $bytes ? json_decode($bytes, true) : [];
 header('Content-Type: application/json'); echo json_encode(['hash' => $bytes ? hash('sha256', $bytes) : '', 'manifest' => $manifest, 'settings' => $settings, 'request' => is_file($work.'/configuration-request.json') ? json_decode(file_get_contents($work.'/configuration-request.json'), true) : null]); return;
}
if($path === '/public') {
 $form = $db->fetchRow('SELECT * FROM shopinquiryform WHERE id = ? AND clientid = 500 AND shopid = ? AND deleted = 0', [(int)($_GET['formid'] ?? 0), $fixture['siteid']]);
 if(!$form) { http_response_code(404); return; }
 Zend_Auth::getInstance()->clearIdentity(); Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => $fixture['siteid'], 'clientid' => 500], [], ['catalog','inquiry']));
 $config = Shops_Model_FormConfig::decode($form['fields']); $mapping = $config['_settings']['selection'];
 $result = (new Shops_Service_InquirySelection())->evaluate(Shops_Model_FormConfig::normalize($config), $config['_settings'], [$mapping['water_field'] => '10', $mapping['ambient_field'] => '25', $mapping['capacity_field'] => '0.1'], []);
 header('Content-Type: application/json'); echo json_encode(['available' => !empty($result['candidates']), 'manual' => empty($result['candidates']) && empty($result['invalid']), 'eligible' => $result['eligible']]); return;
}
if(!preg_match('#^/admin/shop/bergcold/id/([0-9]+)$#D',$path,$m)) { http_response_code(404); return; }
if($_SERVER['REQUEST_METHOD'] === 'POST') file_put_contents($work.'/configuration-request.json', json_encode(array_intersect_key($_POST, array_flip(['operation','formid','machines','categories','ranges','fields'])) + ['method' => 'POST']));
if(in_array($_GET['storage'] ?? '', ['readonly','unreadable','invalid'], true)) {
 $faultDirectory = $work.'/publication-fault'; if(!is_dir($faultDirectory)) mkdir($faultDirectory); chmod($faultDirectory, 0750);
 foreach(glob($fixture['publication_dir'].'/500-'.$fixture['siteid'].'-*.json') as $file) {
  $target = $faultDirectory.'/'.basename($file); if(is_file($target)) chmod($target, 0640);
  file_put_contents($target, $_GET['storage'] === 'invalid' ? '{invalid JSON' : file_get_contents($file)); chmod($target, $_GET['storage'] === 'unreadable' ? 0000 : 0440);
 }
 chmod($faultDirectory, 0550); putenv('DEWAWI_BERGCOLD_PUBLICATION_DIR='.$faultDirectory);
} elseif(($_GET['storage'] ?? '') === 'missing') putenv('DEWAWI_BERGCOLD_PUBLICATION_DIR');
elseif(($_GET['storage'] ?? '') === 'catalog-missing') putenv('DEWAWI_BERGCOLD_CATALOG_DIR');
require_once $root.'/application/modules/admin/controllers/ShopController.php';
class BergcoldAdminHttpController extends Admin_ShopController {
 public function init() {
  $this->view = new Zend_View();
  $this->view->addScriptPath(dirname(__DIR__, 3).'/application/views/scripts')->addHelperPath(dirname(__DIR__, 3).'/application/views/helpers', 'Zend_View_Helper');
  $this->view->doctype('HTML5'); $this->view->language = 'de_DE'; $this->view->module = 'admin'; $this->view->controller = 'shop'; $this->view->action = 'bergcold'; $this->view->id = (int)$this->_getParam('id'); $this->view->user = Zend_Registry::get('User');
 }
}
$request = new Zend_Controller_Request_Http(); $request->setModuleName('admin')->setControllerName('shop')->setActionName('bergcold')->setParam('id',(int)$m[1]);
Zend_Controller_Front::getInstance()->setRequest($request)->getRouter()->addDefaultRoutes(); $response = new Zend_Controller_Response_Http();
$csrf = new Application_Plugin_Csrf(); $csrf->setRequest($request)->setResponse($response); $csrf->preDispatch($request);
if($request->getActionName() !== 'bergcold') { $response->sendResponse(); return; }
$controller = new BergcoldAdminHttpController($request,$response); $controller->view->addScriptPath($root.'/application/modules/admin/views/scripts');
Zend_Registry::set('Zend_Locale', new Zend_Locale('de_DE'));
$translator = new DEEC_Translate('de_DE'); $translator->loadDir('default', $root.'/languages/de_DE/default'); $translator->loadDir('admin', $root.'/languages/de_DE/admin'); Zend_Registry::set('DEEC_Translate', $translator);
$controller->bergcoldAction();
if($request->isPost()) {
 $submitted = json_decode(file_get_contents($work.'/configuration-request.json'), true); $submitted['status'] = $response->getHttpResponseCode(); file_put_contents($work.'/configuration-request.json', json_encode($submitted));
}
Zend_Layout::getMvcInstance()->content = $controller->view->render('shop/bergcold.phtml');
$controller->view->addScriptPath($root.'/application/layouts/scripts');
$html = $controller->view->render('layout.phtml');
$response->setBody(str_replace('<head>', '<head><script>window.fixtureErrors=[];window.addEventListener("error",function(event){if(event.message)window.fixtureErrors.push(event.message);});</script>', $html));
$csrf->dispatchLoopShutdown(); $response->setHeader('Content-Type','text/html; charset=utf-8'); $response->sendResponse();
