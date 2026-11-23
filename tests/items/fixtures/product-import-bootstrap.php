<?php

// This fixture only connects to the temporary socket passed by the isolated test runner.
if(!isset($socket) || !str_starts_with($socket, '/tmp/dewawi-attribute-import-db-')) throw new RuntimeException('Isolated import socket required');
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 3);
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
Zend_Registry::set('User', ['id' => 11]);
Zend_Registry::set('Client', ['id' => 7]);
$adapter = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '', 'dbname' => 'dewawi_attribute_import_test', 'charset' => 'utf8']);
Zend_Db_Table::setDefaultAdapter($adapter);
define('BASE_PATH', dirname($socket).'/files');
