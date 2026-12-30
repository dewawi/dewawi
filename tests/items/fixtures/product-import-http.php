<?php

if(PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }
$socket = (string)getenv('DEWAWI_IMPORT_TEST_SOCKET');
require __DIR__.'/product-import-bootstrap.php';
ini_set('session.save_path', dirname($socket));
Zend_Controller_Front::getInstance()->getRouter()->addDefaultRoutes();
Zend_Controller_Front::getInstance()->addControllerDirectory($root.'/application/modules/items/controllers', 'items');
Zend_Layout::startMvc();
if(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/ui.css') { header('Content-Type: text/css'); readfile($root.'/css/ui.css'); return; }
if(isset($_SERVER['HTTP_X_IMPORT_TEST_USER'])) Zend_Registry::set('User', ['id' => (int)$_SERVER['HTTP_X_IMPORT_TEST_USER']]);
if(isset($_SERVER['HTTP_X_IMPORT_TEST_CLIENT'])) Zend_Registry::set('Client', ['id' => (int)$_SERVER['HTTP_X_IMPORT_TEST_CLIENT']]);
if(isset($_GET['faildb'])) Zend_Db_Table::setDefaultAdapter(new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => dirname($socket).'/missing.sock', 'username' => 'root', 'password' => '', 'dbname' => 'missing']));
foreach(['Item', 'Option', 'Attribute'] as $name) require_once $root.'/application/modules/items/controllers/'.$name.'Controller.php';
trait ImportHttpView
{
	public function init()
	{
		$this->_flashMessenger = Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger');
		$this->_user = Zend_Registry::get('User');
		$this->view = new Zend_View();
		$this->view->client = ['id' => 7];
		$this->view->addHelperPath($GLOBALS['root'].'/application/views/helpers', 'Zend_View_Helper');
		$this->view->setScriptPath($GLOBALS['root'].'/application/modules/items/views/scripts');
		$translator = new DEEC_Translate($_GET['locale'] ?? 'en_US');
		$translator->loadModule('items');
		Zend_Registry::set('DEEC_Translate', $translator);
		// As the bootstrap of the application: form labels and options are translated with the same catalogue (VM-197).
		Zend_Form::setDefaultTranslator(new DEEC_Translate_Zend($translator));
		// As the Translate plugin of the application: numbers follow the language.
		Zend_Registry::set('Zend_Locale', new Zend_Locale($translator->getLocale()));
	}
}
class ItemImportHttp extends Items_ItemController { use ImportHttpView; }
class OptionImportHttp extends Items_OptionController { use ImportHttpView; }
class AttributeImportHttp extends Items_AttributeController { use ImportHttpView; }
$name = trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
if(preg_match('~^items/(item|option|attribute)/import$~', $name, $route)) $name = $route[1];
$class = ['item' => ItemImportHttp::class, 'option' => OptionImportHttp::class, 'attribute' => AttributeImportHttp::class][$name] ?? null;
if(!$class) { http_response_code(404); exit; }
$request = new Zend_Controller_Request_Http();
$request->setModuleName('items')->setControllerName($name)->setActionName('import');
Zend_Controller_Front::getInstance()->setRequest($request);
$response = new Zend_Controller_Response_Http();
Zend_Controller_Front::getInstance()->setResponse($response);
$controller = new $class($request, $response);
$controller->importAction();
if($request->getQuery('report') !== null) { $response->sendResponse(); return; }
foreach($controller->view->form->getElements() as $element) $element->setView($controller->view);
header('Content-Type: application/json');
echo json_encode(['token' => $controller->view->form->import_csrf->getValue(), 'result' => $controller->view->importResult, 'error' => $controller->view->importError, 'report' => $controller->view->importValidation, 'validation' => $controller->view->form->getMessages(), 'preview' => $controller->view->workbookPreview, 'workbookResult' => $controller->view->workbookResult, 'mapping' => $controller->view->mapping, 'confirmation' => $controller->view->confirmation, 'changes' => $controller->view->workbookChanges, 'clear' => $controller->view->workbookClear, 'modes' => $controller->view->workbookModes, 'retained' => $controller->view->workbookRetained, 'html' => $controller->view->render($name.'/import.phtml')]);
