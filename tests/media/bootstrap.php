<?php

// This fixture accepts only the disposable socket and directory created by run.py.
$work = getenv('DEWAWI_MEDIA_TEST');
if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true) || !$work || !preg_match('#^/tmp/dewawi-media-[a-zA-Z0-9_]+$#D', $work) || !is_dir($work)) { http_response_code(404); exit; }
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
	if (!$path && preg_match('/^(Mail|Contacts|Users|Admin|Shops|Items)_(Model|Service|Form)_(.+)$/', $class, $parts)) $path = $root . '/application/modules/' . strtolower($parts[1]) . '/' . strtolower($parts[2]) . 's/' . str_replace('_', '/', $parts[3]) . '.php';
	if ($path && is_file($path)) require_once $path;
});
// The database of the run (DEWAWI_MEDIA_DB: a second one without the tables of the documents, as before their update).
$database = getenv('DEWAWI_MEDIA_DB') ?: 'media_test';
if (!preg_match('/^media_[a-z]+$/D', $database)) { http_response_code(404); exit; }
$db = Zend_Db::factory('Pdo_Mysql', ['host' => 'localhost', 'unix_socket' => $work . '/mysql.sock', 'username' => 'root', 'password' => '', 'dbname' => $database, 'charset' => 'utf8']);
Zend_Db_Table::setDefaultAdapter($db);
Zend_Session::start();
Zend_Controller_Action_HelperBroker::addPath($root . '/application/controllers/helpers', 'Application_Controller_Action_Helper_');

// Signs in a user of a tenant as the login and Application_Plugin_Client would.
function mediaActor(int $id, int $client, int $admin = 0): void {
	Zend_Auth::getInstance()->getStorage()->write((object)['id' => $id, 'clientid' => $client]);
	// As the application registers it: the stored row (with the operator mark where the column exists), as acting now.
	$row = $GLOBALS['db']->fetchRow('SELECT * FROM user WHERE id = ?', [$id]) ?: [];
	Zend_Registry::set('User', array_merge($row, ['id' => $id, 'name' => 'Media ' . $id, 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => 0]));
	Zend_Registry::set('Client', ['id' => $client, 'parentid' => 0, 'modules' => []]);
	Zend_Registry::set('Config', ['timezone' => 'Europe/Berlin']);
}

// A public website of a tenant answering the request (DEEC_Site_Context), as the site router registers it.
function mediaSite(int $client): void {
	Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => 9000 + $client, 'clientid' => $client, 'title' => 'Site ' . $client]));
}
