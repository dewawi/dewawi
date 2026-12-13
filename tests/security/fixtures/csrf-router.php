<?php

// Loopback-only synthetic state. Never load an installation's configuration or database.
$work = getenv('DEWAWI_CSRF_TEST_WORK');
if (!is_string($work) || !str_starts_with($work, '/tmp/dewawi-csrf-http-') || !is_dir($work.'/session')) { http_response_code(404); exit; }
$root = dirname(__DIR__, 3);
define('BASE_PATH', $work);
error_reporting(E_ALL & ~E_DEPRECATED);
set_include_path($root.'/library'.PATH_SEPARATOR.get_include_path());
require_once 'Zend/Loader/Autoloader.php';
Zend_Loader_Autoloader::getInstance()->registerNamespace('DEEC_');
DEEC_Session::configure();
Zend_Session::setOptions(['cookie_secure' => false]);
Zend_Session::start();
$auth = Zend_Auth::getInstance();
$path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$prefix = str_starts_with($path, '/erp/') ? '/erp' : '';
$path = substr($path, strlen($prefix));
if ($path === '/_fixture/login') {
    $auth->getStorage()->write((object)['id' => 42, 'clientid' => 7]);
    DEEC_Session::login(false, 'fixture-password-hash');
    $_SESSION['writes'] = 0;
} elseif ($path === '/_fixture/rotate') {
    DEEC_Session::login(false, 'fixture-password-hash');
} elseif ($path === '/_fixture/expire') {
    DEEC_Session::logout();
    $auth->clearIdentity();
}
$parts = explode('/', trim($path, '/'));
$request = new Zend_Controller_Request_Http();
$request->setBaseUrl($prefix)->setModuleName($parts[0] ?? 'contacts')->setControllerName($parts[1] ?? 'contact')->setActionName($parts[2] ?? 'index');
$request->setParam('id', 1);
$response = new Zend_Controller_Response_Http();
$front = Zend_Controller_Front::getInstance();
$front->setRequest($request)->setResponse($response)->setControllerDirectory(['default' => $root.'/application/controllers', 'users' => $root.'/application/modules/users/controllers']);
$front->getRouter()->addDefaultRoutes();
Zend_Layout::startMvc();
$view = new Zend_View();
$view->addHelperPath($root.'/application/views/helpers', 'Zend_View_Helper');
Zend_Controller_Action_HelperBroker::getStaticHelper('ViewRenderer')->setView($view);
$translator = new DEEC_Translate('en_US');
$translator->loadDir('default', $root.'/languages/en_US/default');
Zend_Registry::set('DEEC_Translate', $translator);
class Application_Model_DbTable_Client { public function getSwitchableClients(): array { return [7 => 'Parent fixture', 8 => 'Child fixture']; } }
class Application_Model_DbTable_Permission {
    public function getPermissions(): array { return ['contacts' => json_encode(['contact' => ($_SERVER['HTTP_X_FIXTURE_ROLE'] ?? '') === 'reader' ? ['view'] : ['view', 'add', 'edit', 'delete']])]; }
}
require_once $root.'/application/forms/Client.php';
require_once $root.'/application/modules/users/controllers/UserController.php';
require_once $root.'/application/controllers/ErrorController.php';
require_once $root.'/application/plugins/Csrf.php';
require_once $root.'/application/plugins/Acl.php';
class CsrfFixtureUserController extends Users_UserController { public function init() {} }
if ($auth->hasIdentity()) Zend_Registry::set('User', (array)$auth->getIdentity());
if ($parts[0] !== '_fixture') (new Application_Plugin_Acl())->setRequest($request)->setResponse($response)->routeShutdown($request);
if (!$auth->hasIdentity()) {
    (new CsrfFixtureUserController($request, $response))->sessionAction();
} elseif ($parts[0] === '_fixture') {
    $response->setHeader('Content-Type', 'application/json')->setBody('{}');
} else {
    $plugin = (new Application_Plugin_Csrf())->setRequest($request)->setResponse($response);
    $plugin->preDispatch($request);
    if ($request->getControllerName() === 'error') {
        $controller = new ErrorController($request, $response);
        if ($request->getActionName() === 'forbidden') $controller->forbiddenAction();
        else $controller->requestAction();
    } elseif ($request->getModuleName() === 'users' && $request->getControllerName() === 'user' && $request->getActionName() === 'client') {
        (new CsrfFixtureUserController($request, $response))->clientAction();
    } elseif ($request->getModuleName() === 'users' && $request->getControllerName() === 'user' && $request->getActionName() === 'logout') {
        Zend_Controller_Action_HelperBroker::getStaticHelper('redirector')->setExit(false);
        (new CsrfFixtureUserController($request, $response))->logoutAction();
    } else {
        $permission = new DEEC_Permission((array)$auth->getIdentity());
        if (!$permission->hasRoutePermission($request)) {
            $response->setHttpResponseCode(403)->setBody('Forbidden');
        } elseif ($request->isPost()) {
            $_SESSION['writes'] = ($_SESSION['writes'] ?? 0) + 1;
            $response->setHeader('Content-Type', 'application/json')->setBody(json_encode(['ok' => true, 'post' => $_POST, 'files' => array_keys($_FILES), 'raw' => $request->getRawBody()]));
        } else {
            $form = new Application_Form_Client();
            $state = ['token' => DEEC_Session::csrfToken(), 'client_csrf' => $form->getValue('client_csrf'), 'writes' => $_SESSION['writes'] ?? 0, 'clientid' => $auth->getIdentity()->clientid];
            if ($request->getQuery('html') === '1') {
                $native = new DEEC_Form();
                $native->addElement(['name' => 'title', 'type' => 'text']);
                $response->setHeader('Content-Type', 'text/html')->setBody('<meta name="dewawi-csrf-token" content="'.$state['token'].'"><form method="post"><input name="title"></form>'.$native->renderForm());
            } else {
                $response->setHeader('Content-Type', 'application/json')->setBody(json_encode($state));
            }
        }
    }
    $plugin->dispatchLoopShutdown();
}
$response->sendResponse();
