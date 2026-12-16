<?php

// Isolated test router; never boot the application or read its database configuration.
$socket = getenv('DEWAWI_TECHNICAL_TEST_SOCKET');
$fixtureName = getenv('DEWAWI_BERGCOLD_PUBLIC_TEST_FIXTURE') ?: 'bergcold-public.json';
if(!in_array($fixtureName, ['bergcold-public.json', 'bergcold-attribute-public.json', 'bergcold-envelope-public.json', 'selection-equipment-public.json', 'selection-fluid-public.json', 'selection-hydraulics-public.json', 'selection-media-public.json'], true) || !in_array(PHP_SAPI, ['cli', 'cli-server'], true) || !is_string($socket) || !preg_match('#^/tmp/dewawi-technical-test-[^/]+/mysql\.sock$#D', $socket) || !is_file(dirname($socket).'/'.$fixtureName)) { http_response_code(404); exit; }
$fixture = json_decode(file_get_contents(dirname($socket).'/'.$fixtureName), true);
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '0');
$root = dirname(__DIR__, 3);
define('BASE_PATH', dirname($socket).'/article-files');
set_include_path($root.'/library'.PATH_SEPARATOR.get_include_path());
spl_autoload_register(static function(string $class) use ($root): void {
	if($path = stream_resolve_include_path(str_replace('_', '/', $class).'.php')) { require_once $path; return; }
	$parts = explode('_', $class);
	if(count($parts) < 3) return;
	$module = array_shift($parts);
	$base = $module === 'Application' ? '/application/' : '/application/modules/'.strtolower($module).'/';
	$path = $root.$base.strtolower(array_shift($parts)).'s/'.implode('/', $parts).'.php';
	if(is_file($path)) require_once $path;
});
$adapter = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '', 'dbname' => 'technical_fresh', 'charset' => 'utf8mb4']);
Zend_Db_Table::setDefaultAdapter($adapter);
$state = static function() use ($adapter, $fixture): array {
    $rows = $adapter->fetchAll('SELECT data FROM shopinquirydata WHERE shopid IN (?, ?) AND data LIKE ? ORDER BY id', [$fixture['siteA'], $fixture['siteB'], '%public-http-%']);
    $hashes = [];
    foreach(['item', 'technicaldataset', 'itemtechnicalprofile', 'quote', 'quotepos'] as $table) $hashes[$table] = hash('sha256', json_encode($adapter->fetchAll('SELECT * FROM '.$table.' ORDER BY id')));
    return ['inquiries' => array_map(fn($row) => json_decode($row['data'], true), $rows), 'hashes' => $hashes];
};
if(PHP_SAPI === 'cli') { echo json_encode($state()); exit; }
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
foreach(['/jquery.js' => '/library/jQuery/jquery-4.1.0.min.js', '/shops.js' => '/js/shops.js', '/ui.css' => '/css/ui.css', '/shop.css' => '/css/shop.css'] as $route => $file) if($path === $route) { header('Content-Type: '.(str_ends_with($route, '.css') ? 'text/css' : 'text/javascript')); readfile($root.$file); return; }
// Published synthetic product images (read-only, restricted to the disposable media directory).
if(preg_match('#^/media/images/([A-Za-z0-9._-]+\.png)$#D', $path, $media) && is_file($image = BASE_PATH.'/media/1/0/100/images/'.$media[1])) { header('Content-Type: image/png'); readfile($image); return; }
// Shop styles only (as in the public site layout): an optional local Bootstrap copy for screenshots, never part of the repository.
if($path === '/bootstrap.css') { $bootstrap = (string)getenv('DEWAWI_TEST_BOOTSTRAP_CSS'); header('Content-Type: text/css'); if($bootstrap !== '' && is_file($bootstrap)) readfile($bootstrap); return; }
if($path === '/browser') { header('Content-Type: text/html; charset=utf-8'); readfile(dirname($socket).'/public-browser.html'); return; }
// These host and address switches exist only in this disposable router.
$siteId = ($_GET['site'] ?? '') === 'b' ? $fixture['siteB'] : $fixture['siteA'];
$_SERVER['REMOTE_ADDR'] = '192.0.2.'.(int)(($_GET['ip'] ?? '') === 'desktop' ? 32 : (($_GET['ip'] ?? '') === 'mobile' ? 31 : 30));
Zend_Session::setOptions(['save_path' => dirname($socket), 'use_cookies' => true]);
// Simulated session expiry without waiting (whole session only).
if($path === '/test/expire') { Zend_Session::start(); foreach(array_keys($_SESSION) as $key) unset($_SESSION[$key]); Zend_Session::writeClose(); header('Content-Type: application/json'); echo '{"expired":true}'; return; }
// The language switch acts as the site language (texts and formats) and stays for the redirect to the confirmation page.
if(isset($_GET['lang'])) setcookie('dewawi_test_lang', $_GET['lang'] === 'en' ? 'en' : 'de');
$locale = ($_GET['lang'] ?? $_COOKIE['dewawi_test_lang'] ?? '') === 'en' ? 'en_US' : 'de_DE';
Zend_Registry::set('SiteContext', new DEEC_Site_Context(['language' => substr($locale, 0, 2)] + $adapter->fetchRow('SELECT * FROM shop WHERE id = ?', [$siteId]), [], ['inquiry', 'catalog']));
Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());
Zend_Controller_Action_HelperBroker::addPath($root.'/library/Zend/Layout/Controller/Action/Helper', 'Zend_Layout_Controller_Action_Helper');
Zend_Layout::startMvc();
if(preg_match('#^/items/item/technical/id/([0-9]+)$#D', $path, $route)) {
    require_once $root.'/application/modules/items/controllers/ItemController.php';
    class PublicTechnicalHttpController extends Items_ItemController { public function init() { $this->view = new Zend_View(); } }
    $request = new Zend_Controller_Request_Http(); $request->setModuleName('items')->setControllerName('item')->setActionName('technical')->setParam('id', $route[1]);
    $response = new Zend_Controller_Response_Http();
    $controller = new PublicTechnicalHttpController($request, $response); $controller->technicalAction(); $response->sendResponse(); return;
}
if(!in_array($path, ['/', '/success'], true)) { http_response_code(404); return; }
Zend_Registry::set('Zend_Locale', new Zend_Locale($locale));
Zend_Registry::set('Zend_Currency', new Zend_Currency('EUR', $locale));
$translator = new DEEC_Translate($locale);
$translator->loadDir('default', $root.'/languages/'.$locale.'/default');
$translator->loadModule('shops');
$translator->loadDir('country', $root.'/languages/'.$locale.'/country');
Zend_Registry::set('DEEC_Translate', $translator);
require_once $root.'/application/modules/shops/controllers/InquiryController.php';

class BergcoldPublicationHttpController extends Shops_InquiryController
{
	protected function initSiteLayout(): void {}
	protected function renderSiteError(int $status): void { $this->getResponse()->setHttpResponseCode($status)->setBody('Unavailable form'); }
	// Records what the notification would contain instead of sending email.
	protected function sendInquiryNotification(array $data, ?array $inquiry = null): bool
	{
		$summary = $inquiry === null ? null : (new Shops_Service_InquirySummary('de_DE'))->build($inquiry['config'], $inquiry['data'], $inquiry['row']);
		file_put_contents(dirname(getenv('DEWAWI_TECHNICAL_TEST_SOCKET')).'/inquiry-notifications.jsonl', json_encode($summary === null ? null : ['subject' => $summary['subject'], 'name' => $summary['name'], 'id' => (int)$inquiry['row']['id'], 'html' => Shops_Service_InquirySummary::html($summary)], JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND | LOCK_EX);
		return false;
	}
	protected function sendOfferNotification(array $data, string $pdfPath, ?array $inquiry = null): bool { throw new RuntimeException('Real emails forbidden in HTTP test'); }
}

$request = new Zend_Controller_Request_Http();
$request->setModuleName('shops')->setControllerName('inquiry')->setActionName(str_starts_with($request->getPathInfo(), '/success') ? 'success' : 'index')->setParam('id', (int)($_GET['id'] ?? ($siteId === $fixture['siteB'] ? $fixture['formB'] : $fixture['formid'])));
$response = new Zend_Controller_Response_Http();
$front = Zend_Controller_Front::getInstance();
$front->setRequest($request)->setResponse($response);
$front->addControllerDirectory($root.'/application/modules/shops/controllers', 'shops');
$front->getRouter()->addRoute('inquiry_success', new Zend_Controller_Router_Route_Static('success', ['module' => 'shops', 'controller' => 'inquiry', 'action' => 'success']));
$front->getRouter()->addRoute('shop_home', new Zend_Controller_Router_Route_Static('', ['module' => 'shops', 'controller' => 'index', 'action' => 'index']));
Zend_Controller_Action_HelperBroker::addPath($root.'/library/Zend/Layout/Controller/Action/Helper', 'Zend_Layout_Controller_Action_Helper');
Zend_Controller_Action_HelperBroker::addPath($root.'/application/controllers/helpers', 'Application_Controller_Action_Helper');
Zend_Layout::startMvc(['layoutPath' => $root.'/application/layouts/scripts']);
Zend_Controller_Action_HelperBroker::getStaticHelper('json')->suppressExit = true;
Zend_Controller_Action_HelperBroker::getStaticHelper('redirector')->setExit(false);
$view = new Zend_View();
$view->addScriptPath($root.'/application/modules/shops/views/scripts');
$view->addHelperPath($root.'/application/views/helpers', 'Zend_View_Helper');
$view->addHelperPath($root.'/application/modules/shops/views/helpers', 'Zend_View_Helper');
Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->setView($view);
$controller = new BergcoldPublicationHttpController($request, $response);
$action = $request->getActionName();
$controller->{$action.'Action'}();
if(!$response->getBody() && !$response->isRedirect()) $response->setBody($view->render('inquiry/'.$action.'.phtml'));
if(!$request->isPost() && !$request->isXmlHttpRequest() && !$response->isRedirect()) $response->setBody('<!doctype html><html lang="de"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'.$response->getBody());
$response->sendResponse();

if(!$request->isPost() && !$request->isXmlHttpRequest() && !$response->isRedirect()) echo (($_GET['styles'] ?? '') === 'shop' ? '<link rel="stylesheet" href="/bootstrap.css">' : '<link rel="stylesheet" href="/ui.css">').'<link rel="stylesheet" href="/shop.css"><script src="/jquery.js"></script><script src="/shops.js"></script>';
