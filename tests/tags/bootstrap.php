<?php

$work = getenv('DEWAWI_TAG_TEST');
if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true) || !$work || !preg_match('~^/tmp/dewawi-tags-[a-zA-Z0-9_-]+$~D', $work) || !is_dir($work)) { http_response_code(404); exit; }
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '0');
ini_set('session.save_path', $work);
$root = dirname(__DIR__, 2);
define('BASE_PATH', $work);
define('APPLICATION_PATH', $root.'/application');
set_include_path($root.'/library'.PATH_SEPARATOR.get_include_path());
spl_autoload_register(static function($class) use ($root): void {
	$path = stream_resolve_include_path(str_replace('_', '/', $class).'.php');
	if (!$path && preg_match('/^Application_(Model|Form|Plugin|Controller)_(.+)$/', $class, $parts)) $path = $root.'/application/'.strtolower($parts[1]).'s/'.str_replace('_', '/', $parts[2]).'.php';
	if (!$path && preg_match('/^([A-Z][a-z]+)_(Model|Form|Service)_(.+)$/', $class, $parts)) $path = $root.'/application/modules/'.strtolower($parts[1]).'/'.strtolower($parts[2]).'s/'.str_replace('_', '/', $parts[3]).'.php';
	if (!$path && preg_match('/^([A-Z][a-z]+)_(.+Controller)$/', $class, $parts)) $path = $root.'/application/modules/'.strtolower($parts[1]).'/controllers/'.$parts[2].'.php';
	if ($path && is_file($path)) require_once $path;
});
$db = Zend_Db::factory('Pdo_Mysql', ['host' => 'localhost', 'unix_socket' => $work.'/mysql.sock', 'username' => 'root', 'password' => '', 'dbname' => 'dewawi_tags', 'charset' => 'utf8']);
Zend_Db_Table::setDefaultAdapter($db);
Zend_Session::start();
Zend_Controller_Action_HelperBroker::addPath($root.'/application/controllers/helpers', 'Application_Controller_Action_Helper_');
Zend_Controller_Action_HelperBroker::getStaticHelper('json')->suppressExit = true;
Zend_Controller_Action_HelperBroker::getStaticHelper('redirector')->setExit(false);
Zend_Layout::startMvc();
$view = new Zend_View();
$view->addHelperPath($root.'/application/views/helpers', 'Zend_View_Helper_');
Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->setView($view);
$translate = new DEEC_Translate('de_DE');
foreach (['default','contacts','items','admin'] as $module) $translate->loadDir($module, $root.'/languages/de_DE/'.$module);
Zend_Registry::set('DEEC_Translate', $translate);
Zend_Registry::set('Zend_Locale', new Zend_Locale('de_DE'));
Zend_Registry::set('Config', ['timezone' => 'Europe/Berlin']);
function tagActor(int $tenant = 1, bool $denied = false): void {
	$owner = $tenant === 2 ? 1 : ($tenant === 101 ? 100 : $tenant);
	Zend_Registry::set('User', ['id' => $denied ? 4 : $tenant, 'name' => 'Tag fixture', 'email' => 'fixture@example.invalid', 'clientid' => $tenant, 'admin' => 0]);
	Zend_Registry::set('Client', ['id' => $owner, 'parentid' => $owner !== $tenant ? $owner : 0, 'modules' => ['contacts' => $owner, 'items' => $owner], 'country' => 'DE']);
	Zend_Auth::getInstance()->getStorage()->write((object)['id' => $denied ? 4 : $tenant, 'clientid' => $tenant]);
}
function tagRequest(string $module, string $controller = 'tag', string $action = 'add'): Zend_Controller_Request_Http {
	global $root;
	$request = new Zend_Controller_Request_Http();
	$request->setModuleName($module)->setControllerName($controller)->setActionName($action);
	Zend_Controller_Front::getInstance()->setRequest($request)->setResponse(new Zend_Controller_Response_Http());
	$directories = ['default' => $root.'/application/controllers'];
	foreach (['contacts', 'items', 'admin'] as $name) $directories[$name] = $root.'/application/modules/'.$name.'/controllers';
	Zend_Controller_Front::getInstance()->setControllerDirectory($directories);
	Zend_Controller_Front::getInstance()->getRouter()->addDefaultRoutes();
	return $request;
}
tagActor();
tagRequest('contacts');
$checks = 0;
function tagCheck(bool $condition, string $message): void { global $checks; if (!$condition) throw new RuntimeException($message); $checks++; }
function tagReject(callable $operation, string $message): void {
	try { $operation(); } catch (DomainException $error) { tagCheck($error->getMessage() === $message, 'Wrong rejection: '.$error->getMessage()); return; }
	throw new RuntimeException('Expected rejection: '.$message);
}
function tagInsert(string $table, array $data): void {
	global $db;
	foreach ($db->describeTable($table) as $name => $column) {
		if (!$column['NULLABLE'] && $column['DEFAULT'] === null && !$column['IDENTITY'] && !array_key_exists($name, $data)) {
			$data[$name] = preg_match('/int|decimal|float|double/', $column['DATA_TYPE']) ? 0 : '';
		}
	}
	$db->insert($table, $data);
}
