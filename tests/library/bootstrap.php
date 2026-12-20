<?php

// This fixture accepts only the disposable socket and directory created by run.py.
$work = getenv('DEWAWI_LIBRARY_TEST');
if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true) || !$work || !preg_match('#^/tmp/dewawi-library-[a-zA-Z0-9_]+$#D', $work) || !is_dir($work)) { http_response_code(404); exit; }
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', $work . '/php.log');
ini_set('session.save_path', $work);
$root = dirname(__DIR__, 2);
define('BASE_PATH', $work);
define('APPLICATION_PATH', $root . '/application');
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function ($class) use ($root) {
	$path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php');
	if (!$path && preg_match('/^Application_(Model|Form|Plugin|Controller|Service)_(.+)$/', $class, $parts)) $path = $root . '/application/' . strtolower($parts[1]) . 's/' . str_replace('_', '/', $parts[2]) . '.php';
	if (!$path && preg_match('/^(Mail|Contacts|Users|Admin|Items|Sales|Purchases|Processes|Tasks|Campaigns)_(Model|Service|Form)_(.+)$/', $class, $parts)) $path = $root . '/application/modules/' . strtolower($parts[1]) . '/' . strtolower($parts[2]) . 's/' . str_replace('_', '/', $parts[3]) . '.php';
	if ($path && is_file($path)) require_once $path;
});
$db = Zend_Db::factory('Pdo_Mysql', ['host' => 'localhost', 'unix_socket' => $work . '/mysql.sock', 'username' => 'root', 'password' => '', 'dbname' => 'library_test', 'charset' => 'utf8']);
Zend_Db_Table::setDefaultAdapter($db);
Zend_Session::start();
Zend_Controller_Action_HelperBroker::addPath($root . '/application/controllers/helpers', 'Application_Controller_Action_Helper_');

// Signs in a user of a tenant as the login and Application_Plugin_Client would.
function libraryActor(int $id): void {
	$row = $GLOBALS['db']->fetchRow('SELECT * FROM user WHERE id = ?', [$id]) ?: [];
	$client = (int)($row['clientid'] ?? 0);
	Zend_Auth::getInstance()->getStorage()->write((object)['id' => $id, 'clientid' => $client]);
	Zend_Registry::set('User', array_merge($row, ['id' => $id, 'clientid' => $client, 'activated' => 1, 'deleted' => 0]));
	Zend_Registry::set('Client', ['id' => $client, 'parentid' => 0, 'modules' => []]);
	Zend_Registry::set('Config', ['timezone' => 'Europe/Berlin']);
}
