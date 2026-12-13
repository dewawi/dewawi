<?php

// Loopback tests only: no installation configuration, database, or document files.
$work = getenv('DEWAWI_GENERATION_TEST_WORK');
if (!is_string($work) || !str_starts_with($work, '/tmp/dewawi-generation-') || !is_dir($work.'/session')) { http_response_code(404); exit; }
$root = dirname(__DIR__, 3);
define('BASE_PATH', $work);
error_reporting(E_ALL & ~E_DEPRECATED);
set_include_path($root.'/library'.PATH_SEPARATOR.get_include_path());
spl_autoload_register(static function (string $class) use ($root): void {
    if ($path = stream_resolve_include_path(str_replace('_', '/', $class).'.php')) { require_once $path; return; }
    $parts = explode('_', $class);
    if (count($parts) < 3) return;
    $module = array_shift($parts);
    $base = $module === 'Application' ? '/application/' : '/application/modules/'.strtolower($module).'/';
    $path = $root.$base.strtolower(array_shift($parts)).'s/'.implode('/', $parts).'.php';
    if (is_file($path)) require_once $path;
});
require_once __DIR__.'/entity.php';
require_once $root.'/application/controllers/ErrorController.php';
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
} elseif ($path === '/_fixture/rotate') {
    DEEC_Session::login(false, 'fixture-password-hash');
} elseif ($path === '/_fixture/identity') {
    $auth->getIdentity()->id = 43;
} elseif ($path === '/_fixture/tenant') {
    $auth->getIdentity()->clientid = 8;
} elseif ($path === '/_fixture/expire') {
    DEEC_Session::logout();
    $auth->clearIdentity();
}

class GenerationAdapter extends ContactpersonTestAdapter
{
    public int $writes = 0;
    private ?array $snapshot = null;
    public function beginTransaction() { $this->snapshot = $this->rows; return true; }
    public function commit() { $this->snapshot = null; return true; }
    public function rollBack() { $this->rows = $this->snapshot; $this->snapshot = null; return true; }
    public function insert($table, array $bind) { $this->writes++; return parent::insert($table, $bind); }
    public function update($table, array $bind, $where = '') { $this->writes++; return parent::update($table, $bind, $where); }
}
class GenerationController extends DEEC_Controller_DocumentAction
{
    // Skip menu and attachment-directory setup; retain the real generation action and scoped models.
    public function init() {
        $this->_date = '2026-12-07 12:00:00';
        $this->_user = Zend_Registry::get('User');
        $this->_flashMessenger = $this->_helper->FlashMessenger;
    }
}

$adapter = new GenerationAdapter(['host' => 'unused', 'username' => 'unused', 'password' => 'unused', 'dbname' => 'unused']);
Zend_Db_Table::setDefaultAdapter($adapter);
$user = $auth->hasIdentity() ? (array)$auth->getIdentity() : ['id' => 0, 'clientid' => 7];
Zend_Registry::set('User', $user);
Zend_Registry::set('Client', ['id' => $user['clientid'], 'parentid' => 1, 'modules' => ['contacts' => 1, 'items' => 1, 'sales' => $user['clientid'], 'purchases' => $user['clientid'], 'processes' => $user['clientid']]]);
Zend_Registry::set('Zend_Locale', new Zend_Locale('de_DE'));
Zend_Registry::set('Zend_Currency', new Zend_Currency('EUR', 'de_DE'));
$documents = ['sales' => ['quote', 'salesorder', 'invoice', 'deliveryorder', 'creditnote', 'reminder'], 'purchases' => ['quoterequest', 'purchaseorder'], 'processes' => ['process']];
$rights = [];
$row = ['id' => 32639, 'clientid' => 7, 'deleted' => 0, 'state' => 105, 'completed' => 1, 'completeddate' => '2026-11-01', 'completedby' => 42, 'cancelled' => 0, 'cancelleddate' => null, 'cancelledby' => 0, 'filename' => 'synthetic-original.pdf', 'currency' => 'EUR', 'subtotal' => '100.0000', 'taxes' => '19.0000', 'total' => '119.0000', 'notes' => 'Synthetic historical document'];
foreach ($documents as $names) foreach ($names as $name) { $row[$name.'id'] = 123; $row[$name.'date'] = '2026-11-01'; }
foreach ($documents as $module => $names) {
    foreach ($names as $name) {
        $adapter->rows[$name] = [$row, array_replace($row, ['id' => 32640, 'clientid' => 8])];
        $adapter->rows[$name.'pos'] = [];
        $adapter->rows[$name.'posset'] = [];
        $role = $_SERVER['HTTP_X_FIXTURE_ROLE'] ?? '';
        $rights[$module][$name] = $role === 'reader' || ($role === 'no-target' && $name === 'invoice') ? ['view'] : ['view', 'add', 'edit'];
    }
}
$adapter->rows['permission'] = [['id' => 1, 'userid' => $user['id'], 'clientid' => $user['clientid'], 'deleted' => 0] + array_map('json_encode', $rights)];
$before = $adapter->rows;
$front = Zend_Controller_Front::getInstance();
$front->setControllerDirectory(['default' => $root.'/application/controllers', 'sales' => $root.'/application/modules/sales/controllers', 'purchases' => $root.'/application/modules/purchases/controllers', 'processes' => $root.'/application/modules/processes/controllers', 'users' => $root.'/application/modules/users/controllers']);
$request = new Zend_Controller_Request_Http();
$request->setBaseUrl($prefix);
$response = new Zend_Controller_Response_Http();
$front->setRequest($request)->setResponse($response);
$front->getRouter()->route($request);
Zend_Layout::startMvc();
$view = new Zend_View();
$view->addHelperPath($root.'/application/views/helpers', 'Zend_View_Helper');
Zend_Controller_Action_HelperBroker::getStaticHelper('ViewRenderer')->setView($view);
Zend_Controller_Action_HelperBroker::getStaticHelper('redirector')->setExit(false);
foreach (['Position', 'Calculate', 'Currency', 'PriceRule'] as $name) {
    require_once $root.'/application/controllers/helpers/'.$name.'.php';
    $class = 'Application_Controller_Action_Helper_'.$name;
    Zend_Controller_Action_HelperBroker::addHelper(new $class());
}
$translator = new DEEC_Translate('de_DE');
$translator->loadDir('default', $root.'/languages/de_DE/default');
Zend_Registry::set('DEEC_Translate', $translator);
header('X-Fixture-Writes: 0');
if (str_starts_with($path, '/_fixture/')) {
    if ($path === '/_fixture/links') {
        $module = $request->getQuery('module');
        $source = $request->getQuery('source');
        if (!isset($documents[$module]) || !in_array($source, $documents[$module], true) || $module === 'processes') { http_response_code(404); exit; }
        require $root.'/application/modules/'.$module.'/views/helpers/Actions.php';
        $request->setPathInfo('/'.$module.'/'.$source.'/view/id/32639');
        $front->getRouter()->route($request);
        $view->module = $module;
        $view->controller = $source;
        $helper = new Zend_View_Helper_Actions();
        $helper->setView($view);
        ob_start();
        $helper->Actions();
        $response->setBody(ob_get_clean());
    } else {
        $response->setHeader('Content-Type', 'application/json')->setBody(json_encode(['token' => $auth->hasIdentity() ? DEEC_Session::csrfToken() : null]));
    }
} else {
    (new Application_Plugin_Acl())->setResponse($response)->routeShutdown($request);
    $plugin = (new Application_Plugin_Csrf())->setRequest($request)->setResponse($response);
    $plugin->preDispatch($request);
    (new Application_Plugin_State())->setResponse($response)->preDispatch($request);
    if ($request->getControllerName() === 'error') {
        $error = new ErrorController($request, $response);
        if ($request->getActionName() === 'request') $error->requestAction();
        else $error->forbiddenAction();
    } elseif (!$auth->hasIdentity()) {
        $response->setHttpResponseCode(401);
    } elseif ($request->getActionName() === 'generate') {
        try { (new GenerationController($request, $response))->generateAction(); }
        catch (Throwable $exception) { $response->setHttpResponseCode(500)->setBody($exception->getMessage()); }
    } else {
        $response->setHttpResponseCode(404);
    }
    $sourcesUnchanged = true;
    foreach ($documents as $names) foreach ($names as $name) if (array_slice($adapter->rows[$name], 0, 2) !== $before[$name]) $sourcesUnchanged = false;
    $response->setHeader('X-Fixture-Writes', (string)$adapter->writes, true)->setHeader('X-Fixture-Sources-Unchanged', $sourcesUnchanged ? '1' : '0');
    if ($adapter->writes) {
        $target = $request->getParam('target');
        $response->setBody(json_encode(end($adapter->rows[$target])));
    }
}
$response->sendResponse();
