<?php

if(PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }
$socket = (string)getenv('DEWAWI_IMPORT_TEST_SOCKET');
require __DIR__.'/product-import-bootstrap.php';
ini_set('session.save_path', dirname($socket));
Zend_Controller_Front::getInstance()->getRouter()->addDefaultRoutes();
foreach(['Item', 'Option', 'Attribute'] as $name) require_once $root.'/application/modules/items/controllers/'.$name.'Controller.php';
trait ImportHttpView
{
	public function init()
	{
		$this->_flashMessenger = Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger');
		$this->view = new Zend_View();
		$this->view->client = ['id' => 7];
		$this->view->addHelperPath($GLOBALS['root'].'/application/views/helpers', 'Zend_View_Helper');
		$this->view->setScriptPath($GLOBALS['root'].'/application/modules/items/views/scripts');
		if(isset($_GET['locale'])) {
			$translator = new DEEC_Translate($_GET['locale']);
			$translator->loadModule('items');
			Zend_Registry::set('DEEC_Translate', $translator);
		}
	}
}
class ItemImportHttp extends Items_ItemController { use ImportHttpView; }
class OptionImportHttp extends Items_OptionController { use ImportHttpView; }
class AttributeImportHttp extends Items_AttributeController { use ImportHttpView; }
$name = trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
$class = ['item' => ItemImportHttp::class, 'option' => OptionImportHttp::class, 'attribute' => AttributeImportHttp::class][$name] ?? null;
if(!$class) { http_response_code(404); exit; }
$request = new Zend_Controller_Request_Http();
$request->setModuleName('items')->setControllerName($name)->setActionName('import');
Zend_Controller_Front::getInstance()->setRequest($request);
$controller = new $class($request, new Zend_Controller_Response_Http());
$controller->importAction();
foreach($controller->view->form->getElements() as $element) $element->setView($controller->view);
header('Content-Type: application/json');
echo json_encode(['token' => $controller->view->form->import_csrf->getValue(), 'result' => $controller->view->importResult, 'error' => $controller->view->importError, 'validation' => $controller->view->form->getMessages(), 'preview' => $controller->view->workbookPreview, 'workbookResult' => $controller->view->workbookResult, 'mapping' => $controller->view->mapping, 'confirmation' => $controller->view->confirmation, 'html' => $controller->view->render($name.'/import.phtml')]);
