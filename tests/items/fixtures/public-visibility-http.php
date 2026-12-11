<?php

if(PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }
$socket = (string)getenv('DEWAWI_IMPORT_TEST_SOCKET');
require __DIR__.'/product-import-bootstrap.php';
ini_set('session.save_path', dirname($socket));
Zend_Registry::set('Zend_Locale', new Zend_Locale('en_US'));
Zend_Registry::set('Zend_Currency', new Zend_Currency('EUR', 'en_US'));
Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => 1, 'clientid' => 7, 'title' => 'Visibility fixtures', 'url' => 'https://visibility.example.invalid', 'indexable' => 1], [], ['catalog', 'inquiry']));
Zend_Controller_Action_HelperBroker::addPath($root.'/application/controllers/helpers', 'Application_Controller_Action_Helper');
Zend_Controller_Action_HelperBroker::addPath($root.'/application/modules/shops/controllers/helpers', 'Shops_Controller_Action_Helper');
Zend_Controller_Front::getInstance()->addControllerDirectory($root.'/application/modules/shops/controllers', 'shops');
Zend_Layout::startMvc();
require_once $root.'/application/modules/shops/controllers/ItemController.php';
require_once $root.'/application/modules/shops/controllers/SearchController.php';
require_once $root.'/application/modules/shops/controllers/SitemapController.php';
// Exercise real public actions and error handling without the unrelated navigation/contact layout.
trait VisibilityHttpLayout
{
	public function init()
	{
		$this->view = new Zend_View();
		$this->view->addHelperPath($GLOBALS['root'].'/application/modules/shops/views/helpers', 'Zend_View_Helper');
		parent::init();
	}
	protected function initSiteLayout(): void {}
}
class VisibilityHttpItem extends Shops_ItemController { use VisibilityHttpLayout; }
class VisibilityHttpSearch extends Shops_SearchController { use VisibilityHttpLayout; }
class VisibilityHttpSitemap extends Shops_SitemapController { use VisibilityHttpLayout; }
$path = trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
$id = 0; $action = 'index'; $name = 'item'; $class = VisibilityHttpItem::class;
if($path === 'search') { $class = VisibilityHttpSearch::class; $name = 'search'; }
elseif($path === 'sitemap.xml') { $class = VisibilityHttpSitemap::class; $name = 'sitemap'; }
elseif($path === 'products.xml') $action = 'feed';
elseif(preg_match('~^product/([0-9]+)$~D', $path, $match)) $id = (int)$match[1];
elseif(preg_match('~^sku/(.+)$~D', $path, $match)) $id = (int)((new Shops_Model_DbTable_Item())->getItemBySku(rawurldecode($match[1]))['id'] ?? 0);
else {
	$slug = (new Shops_Model_DbTable_Slug())->resolvePath($path);
	if($slug && $slug['controller'] === 'item') $id = (int)$slug['entityid'];
	else {
		$redirect = (new Shops_Model_DbTable_Slugredirect())->resolvePath($path);
		if($redirect) { header('Location: /'.$redirect, true, 301); exit; }
	}
}
$request = (new Zend_Controller_Request_Http())->setModuleName('shops')->setControllerName($name)->setActionName($action)->setParam('id', $id);
Zend_Controller_Front::getInstance()->setRequest($request);
$response = new Zend_Controller_Response_Http();
Zend_Controller_Front::getInstance()->setResponse($response);
$controller = new $class($request, $response);
ob_start();
$controller->{$action.'Action'}();
$output = ob_get_clean();
if($response->getHttpResponseCode() === 200 && $action !== 'feed' && $name !== 'sitemap') {
	$response->setHeader('Content-Type', 'application/json', true);
	$response->setBody(json_encode($name === 'search' ? $controller->view->search : ['id' => (int)$controller->view->item['id'], 'sku' => $controller->view->item['sku']], JSON_THROW_ON_ERROR));
} elseif($output !== '') $response->setBody($output);
$response->sendResponse();
