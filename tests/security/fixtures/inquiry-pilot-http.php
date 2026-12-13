<?php

// Isolated test router; never boot the application or read its database configuration.
$socket = getenv('DEWAWI_INQUIRY_TEST_SOCKET');
if(!in_array(PHP_SAPI, ['cli', 'cli-server'], true) || !is_string($socket) || !str_starts_with($socket, '/tmp/dewawi-shop-inquiry-quote-') || !is_file(dirname($socket).'/server.pid')) {
	http_response_code(404);
	exit;
}
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '0');
$root = dirname(__DIR__, 3);
define('BASE_PATH', dirname($socket).'/base');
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
$adapter = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '', 'dbname' => 'dewawi_shop_inquiry_quote_test', 'charset' => 'utf8mb4']);
Zend_Db_Table::setDefaultAdapter($adapter);
// Resume fixtures: a changed consent wording and a catalog item that is withdrawn and offered again.
$fixtureChange = static function(string $change) use ($adapter): void {
	if(in_array($change, ['privacy-label', 'privacy-restore'], true)) {
		$fields = json_decode($adapter->fetchOne('SELECT fields FROM shopinquiryform WHERE id = 865'), true);
		foreach($fields as &$definitions) if(is_array($definitions)) foreach($definitions as &$field) if(($field['name'] ?? '') === 'privacy') {
			if($change === 'privacy-label') $field['label'] = 'Ich stimme der geänderten Datenschutzerklärung zu';
			else unset($field['label']);
		}
		unset($definitions, $field);
		$adapter->update('shopinquiryform', ['fields' => json_encode($fields)], 'id = 865');
	}
	if(in_array($change, ['catalog-retire', 'catalog-restore'], true)) $adapter->update('item', ['shopenabled' => (int)($change === 'catalog-restore')], 'id = 1001 AND clientid = 100');
};
if(PHP_SAPI === 'cli') {
	if(($argv[1] ?? '') === 'variant-retire') $adapter->update('item', ['shopenabled' => 0], 'id = 2001 AND clientid = 100');
	if(($argv[1] ?? '') === 'variant-price') $adapter->update('item', ['shopenabled' => 1, 'price' => 1400.125], 'id = 2001 AND clientid = 100');
	$fixtureChange($argv[1] ?? '');
	$resume = $adapter->fetchAll("SELECT formid, data FROM shopinquirydata WHERE data LIKE '%resume-%@example.test%' ORDER BY id");
	$rows = $adapter->fetchAll("SELECT clientid, shopid, data FROM shopinquirydata WHERE data LIKE '%http-pilot@example.test%'");
	$catalogRows = $adapter->fetchAll("SELECT data FROM shopinquirydata WHERE data LIKE '%catalog-http@example.test%'");
	$variantRows = $adapter->fetchAll("SELECT data FROM shopinquirydata WHERE data LIKE '%variant-http@example.test%'");
	$bergcoldRows = $adapter->fetchAll("SELECT data FROM shopinquirydata WHERE data LIKE '%bergcold-http@example.test%'");
	echo json_encode(['quotes' => (int)$adapter->fetchOne('SELECT COUNT(*) FROM quote'), 'inquiries' => array_map(static fn(array $row): array => json_decode($row['data'], true), $rows), 'scopes' => array_map(static fn(array $row): array => ['clientid' => (int)$row['clientid'], 'shopid' => (int)$row['shopid']], $rows), 'catalog_inquiries' => array_map(static fn(array $row): array => json_decode($row['data'], true), $catalogRows), 'variant_inquiries' => array_map(static fn(array $row): array => json_decode($row['data'], true), $variantRows), 'bergcold_inquiries' => array_map(static fn(array $row): array => json_decode($row['data'], true), $bergcoldRows), 'resume_inquiries' => array_map(static fn(array $row): array => ['formid' => (int)$row['formid']] + json_decode($row['data'], true), $resume)]);
	exit;
}
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
foreach(['/jquery.js' => '/library/jQuery/jquery-4.1.0.min.js', '/shops.js' => '/js/shops.js', '/ui.css' => '/css/ui.css', '/shop.css' => '/css/shop.css'] as $route => $file) if($path === $route) { header('Content-Type: '.(str_ends_with($route, '.css') ? 'text/css' : 'text/javascript')); readfile($root.$file); return; }
if($path === '/browser') { header('Content-Type: text/html; charset=utf-8'); readfile(dirname($socket).'/resume-browser.html'); return; }
Zend_Session::setOptions(['save_path' => dirname($socket).'/sessions', 'use_cookies' => true]);
// Simulated expiry without waiting: all session data, only the CSRF tokens, or only the open drafts of this browser session.
if($path === '/test/expire') {
	Zend_Session::start();
	$mode = (string)($_GET['mode'] ?? 'all');
	if($mode === 'all') foreach(array_keys($_SESSION) as $key) unset($_SESSION[$key]);
	if($mode === 'csrf') unset($_SESSION['MultiStepForm']['csrfTokens']);
	if($mode === 'drafts') unset($_SESSION['MultiStepForm']['drafts']);
	Zend_Session::writeClose();
	header('Content-Type: application/json'); echo json_encode(['expired' => $mode]); return;
}
if($path === '/test/fixture') { $fixtureChange((string)($_GET['change'] ?? '')); header('Content-Type: application/json'); echo '{"changed":true}'; return; }
Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => 120, 'clientid' => 100], [], ['inquiry', 'catalog']));
Zend_Registry::set('Zend_Locale', new Zend_Locale('de_DE'));
Zend_Registry::set('Zend_Currency', new Zend_Currency('EUR', 'de_DE'));
$translator = new DEEC_Translate('de_DE');
$translator->loadDir('default', $root.'/languages/de_DE/default');
$translator->loadModule('shops');
$translator->loadDir('country', $root.'/languages/de_DE/country');
Zend_Registry::set('DEEC_Translate', $translator);
require_once $root.'/application/modules/shops/controllers/InquiryController.php';

class PilotHttpController extends Shops_InquiryController
{
	protected function initSiteLayout(): void {}
	protected function renderSiteError(int $status): void { $this->getResponse()->setHttpResponseCode($status)->setBody('Unavailable form'); }
	protected function consumeSubmissionLimit(string $operation, int $limit, int $window): array { return ['allowed' => true]; }
	protected function sendInquiryNotification(array $data, ?array $inquiry = null): bool { return false; }
	protected function sendOfferNotification(array $data, string $pdfPath, ?array $inquiry = null): bool { throw new RuntimeException('Real emails forbidden in HTTP test'); }
}

$request = new Zend_Controller_Request_Http();
$request->setModuleName('shops')->setControllerName('inquiry')->setActionName(str_starts_with($request->getPathInfo(), '/success') ? 'success' : 'index')->setParam('id', (int)($_GET['id'] ?? 865));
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
$controller = new PilotHttpController($request, $response);
$action = $request->getActionName();
$controller->{$action.'Action'}();
if(!$response->getBody() && !$response->isRedirect()) $response->setBody($view->render('inquiry/'.$action.'.phtml'));
$page = !$request->isPost() && !$request->isXmlHttpRequest() && !$response->isRedirect() && $response->getHttpResponseCode() === 200;
if($page) $response->setBody('<!doctype html><html lang="de"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/ui.css"><link rel="stylesheet" href="/shop.css">'.$response->getBody().'<script src="/jquery.js"></script><script src="/shops.js"></script>');
$response->sendResponse();
