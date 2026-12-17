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
putenv('DEWAWI_BERGCOLD_CATALOG_DIR'); putenv('DEWAWI_BERGCOLD_PUBLICATION_DIR');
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
 $stored = isset($settings['configuration_key']) ? (new Items_Service_SelectionStore())->find(500,$fixture['siteid'],(int)$form['id'],$settings['configuration_key']) : null;
 header('Content-Type: application/json'); echo json_encode(['hash' => $stored['sha256'] ?? '', 'manifest' => $stored['payload']->publication ?? null, 'settings' => $settings, 'request' => is_file($work.'/configuration-request.json') ? json_decode(file_get_contents($work.'/configuration-request.json'), true) : null]); return;
}
if($path === '/public') {
 $form = $db->fetchRow('SELECT * FROM shopinquiryform WHERE id = ? AND clientid = 500 AND shopid = ? AND deleted = 0', [(int)($_GET['formid'] ?? 0), $fixture['siteid']]);
 if(!$form) { http_response_code(404); return; }
 Zend_Auth::getInstance()->clearIdentity(); Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => $fixture['siteid'], 'clientid' => 500], [], ['catalog','inquiry']));
 $config = Shops_Model_FormConfig::decode($form['fields']); $mapping = $config['_settings']['selection'];
 $result = (new Shops_Service_InquirySelection())->evaluate(Shops_Model_FormConfig::normalize($config), $config['_settings'], [$mapping['water_field'] => '10', $mapping['ambient_field'] => '25', $mapping['capacity_field'] => '0.1'], []);
 header('Content-Type: application/json'); echo json_encode(['available' => !empty($result['candidates']), 'manual' => empty($result['candidates']) && empty($result['invalid']), 'eligible' => $result['eligible']]); return;
}
if($path === '/inquiry-form-state') { header('Content-Type: application/json'); echo json_encode($db->fetchRow('SELECT title, description, fields, modifiedby FROM shopinquiryform WHERE id = ? AND clientid = 500', [(int)($_GET['formid'] ?? 0)])); return; }
// Internal inquiry view data (as Contacts_InquiryController builds it) with the internal summary, and the stored quote draft.
if($path === '/inquiry-view' || $path === '/quote-state') {
 $translator = new DEEC_Translate('de_DE'); foreach(['default', 'contacts', 'sales', 'shops'] as $module) $translator->loadModule($module); Zend_Registry::set('DEEC_Translate', $translator);
 header('Content-Type: application/json');
 if($path === '/quote-state') {
  $quote = $db->fetchRow('SELECT * FROM quote WHERE id = ? AND clientid = 500', [(int)($_GET['id'] ?? 0)]);
  $validation = $quote ? (new DEEC_Document_FinalizeValidator())->validate($quote, 'sales', 'quote') : null;
  echo json_encode(['quote' => $quote, 'positions' => $db->fetchAll('SELECT id, masterid, itemid, sku, title, description, price, quantity, total, currency FROM quotepos WHERE parentid = ? AND clientid = 500 AND deleted = 0 ORDER BY id', [(int)($_GET['id'] ?? 0)]),
   'errors' => array_map(fn($issue) => $translator->t($issue['message'], $issue['args']), $validation['errors'] ?? []), 'quotes' => (int)$db->fetchOne('SELECT COUNT(*) FROM quote WHERE clientid = 500 AND deleted = 0')]);
  return;
 }
 $inquiries = new Contacts_Model_DbTable_Inquiry(); $detail = $inquiries->getDetail((int)($_GET['id'] ?? 0));
 if(!$detail) { http_response_code(404); echo '{}'; return; }
 $view = (new Contacts_Service_InquiryView())->build($detail + ['notifications' => $inquiries->getNotifications($detail)]);
 $row = $db->fetchRow('SELECT * FROM shopinquirydata WHERE id = ?', [(int)$detail['id']]); $form = $db->fetchRow('SELECT fields FROM shopinquiryform WHERE id = ?', [(int)$row['formid']]);
 $summary = (new Shops_Service_InquirySummary('de_DE', fn($key, $args = []) => $translator->t($key, $args)))->build(json_decode($form['fields'], true), json_decode($row['data'], true), $row, true);
 echo json_encode(['view' => $view, 'summary' => $summary, 'contactid' => (int)$row['contactid'], 'quoteid' => (int)$row['quoteid']], JSON_UNESCAPED_UNICODE); return;
}
// Customer assignment as in the inquiry workflow (a synthetic contact), then the regular quote takeover through the controller.
if($path === '/inquiry-assign' && $_SERVER['REQUEST_METHOD'] === 'POST') {
 $id = (int)($_GET['id'] ?? 0); $db->insert('contact', ['contactid' => 9800 + $id % 100, 'catid' => 0, 'clientid' => 500, 'name1' => 'Synthetic quote customer '.$id]);
 (new Contacts_Service_InquiryWorkflow())->assignContact($id, (int)$db->lastInsertId()); header('Content-Type: application/json'); echo '{"assigned":true}'; return;
}
// Synthetic option list (05, 09 or 09 with glycol deliveries) through the import of the option administration (Items_OptionController::importAction).
if($path === '/import-options' && $_SERVER['REQUEST_METHOD'] === 'POST' && preg_match('/^(05|09|glycol)$/D', (string)($_GET['list'] ?? ''), $list)) {
 $stream = fopen($work.'/options-'.$list[1].'.csv', 'r');
 try { $result = (new Items_Model_DbTable_Itemopt())->setClientId(500)->importCsv($stream, ';'); } finally { fclose($stream); }
 header('Content-Type: application/json'); echo json_encode(['created' => $result['created'], 'removed' => $result['removed']]); return;
}
if(preg_match('#^/contacts/inquiry/createquote/id/([0-9]+)$#D', $path, $quoteRoute)) {
 require_once $root.'/application/modules/contacts/controllers/InquiryController.php';
 class InquiryQuoteHttpController extends Contacts_InquiryController { public function init() { $this->view = new Zend_View(); $this->_user = Zend_Registry::get('User'); $this->_flashMessenger = $this->_helper->getHelper('FlashMessenger'); } }
 $translator = new DEEC_Translate('de_DE'); foreach(['default', 'contacts', 'sales'] as $module) $translator->loadModule($module); Zend_Registry::set('DEEC_Translate', $translator);
 Zend_Registry::set('Zend_Locale', new Zend_Locale('de_DE')); Zend_Registry::set('Zend_Currency', new Zend_Currency('EUR', 'de_DE'));
 $request = new Zend_Controller_Request_Http(); $request->setModuleName('contacts')->setControllerName('inquiry')->setActionName('createquote')->setParam('id', (int)$quoteRoute[1]);
 $response = new Zend_Controller_Response_Http(); Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response)->getRouter()->addDefaultRoutes();
 $csrf = new Application_Plugin_Csrf(); $csrf->setRequest($request)->setResponse($response); $csrf->preDispatch($request);
 Zend_Controller_Action_HelperBroker::addPath($root.'/application/controllers/helpers', 'Application_Controller_Action_Helper'); Zend_Controller_Action_HelperBroker::getStaticHelper('redirector')->setExit(false);
 if($request->getActionName() === 'createquote') {
  try { (new InquiryQuoteHttpController($request, $response))->createquoteAction(); } catch(Zend_Controller_Action_Exception $e) { if(!$e->getCode()) throw $e; $response->setHttpResponseCode($e->getCode()); }
 }
 $response->sendResponse(); return;
}
if(!preg_match('#^/admin/shop/(bergcold|selection|inquiryform)/id/([0-9]+)(?:/formid/([0-9]+))?$#D',$path,$m) || (!empty($m[3]) && $m[1] !== 'inquiryform')) { http_response_code(404); return; }
$m = [$m[0], $m[2], $m[1], $m[3] ?? ''];
if($_SERVER['REQUEST_METHOD'] === 'POST') file_put_contents($work.'/configuration-request.json', json_encode(array_intersect_key($_POST, array_flip(['operation','formid','items','categories','parameters','output_fields'])) + ['method' => 'POST']));
$corrupted = null;
if(($_GET['database'] ?? '') === 'write-failure' && $_SERVER['REQUEST_METHOD'] === 'POST') $db->query("CREATE TRIGGER browser_selection_failure BEFORE UPDATE ON shopinquiryform FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic browser database failure'");
if(($_GET['database'] ?? '') === 'invalid') {
 $corrupted = $db->fetchRow('SELECT * FROM selectionrevision ORDER BY id DESC LIMIT 1');
 if($corrupted) $db->update('selectionrevision',['payload_sha256' => str_repeat('0',64)],['id = ?' => $corrupted['id']]);
}
if(isset($_GET['storage'])) { putenv('DEWAWI_BERGCOLD_PUBLICATION_DIR=/nonexistent/legacy'); putenv('DEWAWI_BERGCOLD_CATALOG_DIR=/nonexistent/legacy'); }
require_once $root.'/application/modules/admin/controllers/ShopController.php';
class BergcoldAdminHttpController extends Admin_ShopController {
 public function init() {
  $this->view = new Zend_View();
  $this->view->addScriptPath(dirname(__DIR__, 3).'/application/views/scripts')->addHelperPath(dirname(__DIR__, 3).'/application/views/helpers', 'Zend_View_Helper');
  $this->view->doctype('HTML5'); $this->view->language = 'de_DE'; $this->view->module = 'admin'; $this->view->controller = 'shop'; $this->view->action = 'bergcold'; $this->view->id = (int)$this->_getParam('id'); $this->view->user = Zend_Registry::get('User');
 }
}
$action = $m[2];
$request = new Zend_Controller_Request_Http(); $request->setModuleName('admin')->setControllerName('shop')->setActionName($action)->setParam('id',(int)$m[1]);
if($m[3] !== '') $request->setParam('formid',$m[3]);
Zend_Controller_Front::getInstance()->setRequest($request)->getRouter()->addDefaultRoutes(); $response = new Zend_Controller_Response_Http();
$csrf = new Application_Plugin_Csrf(); $csrf->setRequest($request)->setResponse($response); $csrf->preDispatch($request);
if(!in_array($request->getActionName(),['selection','bergcold','inquiryform'],true)) { $response->sendResponse(); return; }
$controller = new BergcoldAdminHttpController($request,$response); $controller->view->addScriptPath($root.'/application/modules/admin/views/scripts');
Zend_Registry::set('Zend_Locale', new Zend_Locale('de_DE'));
$translator = new DEEC_Translate('de_DE'); $translator->loadDir('default', $root.'/languages/de_DE/default'); $translator->loadDir('admin', $root.'/languages/de_DE/admin'); Zend_Registry::set('DEEC_Translate', $translator);
if($action === 'inquiryform') $controller->inquiryformAction(); else $controller->selectionAction();
$db->query('DROP TRIGGER IF EXISTS browser_selection_failure');
if($corrupted) $db->update('selectionrevision',['payload_sha256' => $corrupted['payload_sha256']],['id = ?' => $corrupted['id']]);
if($request->isPost()) {
 $submitted = json_decode(file_get_contents($work.'/configuration-request.json'), true); $submitted['status'] = $response->getHttpResponseCode(); file_put_contents($work.'/configuration-request.json', json_encode($submitted));
}
Zend_Layout::getMvcInstance()->content = $controller->view->render($action === 'inquiryform' ? 'shop/inquiryform.phtml' : 'shop/bergcold.phtml');
$controller->view->addScriptPath($root.'/application/layouts/scripts');
$html = $controller->view->render('layout.phtml');
$response->setBody(str_replace('<head>', '<head><script>window.fixtureErrors=[];window.addEventListener("error",function(event){if(event.message)window.fixtureErrors.push(event.message);});</script>', $html));
$csrf->dispatchLoopShutdown(); $response->setHeader('Content-Type','text/html; charset=utf-8'); $response->sendResponse();
