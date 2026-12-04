<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__, 2).'/library/DEEC/UpdateMaintenance.php';
ini_set('display_errors', '0');
ini_set('log_errors', '0');
error_reporting(E_ALL & ~E_DEPRECATED);
set_error_handler(static function(int $severity): bool {
	if (!(error_reporting() & $severity)) return false;
	throw new RuntimeException('Worker runtime error');
});

try {
	$args = [];
	foreach (array_slice($argv, 1) as $argument) {
		if ($argument === '--help' && $argc === 2) {
			echo "Automatic Geoapify worker. Disabled unless explicitly configured and reviewed.\n"
				."Required: --client=ID --user=ID --config=/private/database.ini --environment=SECTION --geocoding-config=/private/automatic.ini\n"
				."Modes: --mode=status (default), --mode=review --contact=ID, --mode=run --limit=1 (1..100).\n"
				."Status/review never call providers or write SQL. Review emits only IDs and a fingerprint.\n"
				."Run processes only new/changed, selected billing addresses; no historical backfill.\n"
				."See docs/automatic-geocoding.md for migrations, permissions, release and quota requirements.\n";
			exit(0);
		}
		if (!preg_match('/^--([a-z-]+)=(.*)$/sD', $argument, $match) || isset($args[$match[1]]) || !in_array($match[1], ['client', 'user', 'config', 'environment', 'geocoding-config', 'mode', 'limit', 'contact'], true)) throw new InvalidArgumentException('Invalid arguments');
		$args[$match[1]] = $match[2];
	}
	foreach (['client', 'user', 'config', 'environment', 'geocoding-config'] as $required) if (empty($args[$required])) throw new InvalidArgumentException('Missing arguments');
	foreach (['client', 'user'] as $key) if (filter_var($args[$key], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) throw new InvalidArgumentException('Invalid context');
	if ($args['config'][0] !== '/' || !is_file($args['config'])) throw new InvalidArgumentException('Explicit database configuration required');
	$mode = $args['mode'] ?? 'status';
	if (!in_array($mode, ['status', 'review', 'run'], true)) throw new InvalidArgumentException('Invalid mode');
	DEEC_UpdateMaintenance::protectInstallation(dirname(__DIR__, 2));
	define('BASE_PATH', dirname(__DIR__, 2));
	define('APPLICATION_PATH', BASE_PATH.'/application');
	set_include_path(BASE_PATH.'/library'.PATH_SEPARATOR.get_include_path());

	// Bootstrap only the required read paths; do not invoke the application or cron.
	spl_autoload_register(static function(string $class): void {
		$path = stream_resolve_include_path(str_replace('_', '/', $class).'.php');
		if (!$path && preg_match('/^Application_(Model|Form|Controller)_(.+)$/', $class, $parts)) $path = APPLICATION_PATH.'/'.strtolower($parts[1]).'s/'.str_replace('_', '/', $parts[2]).'.php';
		if (!$path && preg_match('/^(Contacts|Users)_(Model|Form)_(.+)$/', $class, $parts)) $path = APPLICATION_PATH.'/modules/'.strtolower($parts[1]).'/'.strtolower($parts[2]).'s/'.str_replace('_', '/', $parts[3]).'.php';
		if ($path && is_file($path)) require_once $path;
	});
	$config = (new Zend_Config_Ini($args['config'], $args['environment']))->resources->db->toArray();
	if (strtolower($config['adapter'] ?? '') !== 'pdo_mysql') throw new InvalidArgumentException('Unsupported worker adapter');
	$params = array_intersect_key($config['params'] ?? [], array_flip(['host', 'port', 'unix_socket', 'username', 'password', 'dbname', 'charset']));
	$db = Zend_Db::factory('Pdo_Mysql', $params);
	Zend_Db_Table::setDefaultAdapter($db);

	$user = (new Users_Model_DbTable_User())->getActiveUserById((int)$args['user']);
	if (!$user) throw new RuntimeException('Inactive worker user', 403);
	$user['clientid'] = (int)$args['client'];
	Zend_Registry::set('User', $user);
	$clients = new Application_Model_DbTable_Client();
	if (!array_key_exists((int)$args['client'], $clients->getSwitchableClients())) throw new RuntimeException('Worker client access denied', 403);
	$client = $clients->getClient();
	if ($client['parentid']) $client['modules'] = ['contacts' => (int)$client['parentid']];
	Zend_Registry::set('Client', $client);
	$auth = Zend_Auth::getInstance();
	$auth->setStorage(new Zend_Auth_Storage_NonPersistent());
	$auth->getStorage()->write((object)['id' => $user['id'], 'clientid' => (int)$args['client']]);
	(new Contacts_Model_Map())->authorize();
	if ($mode === 'run' && !(new DEEC_Permission($user))->hasPermission('contacts', 'contact', 'edit')) throw new RuntimeException('Edit permission required', 403);
	$owner = (int)($client['modules']['contacts'] ?? $client['id']);


	$worker = new Contacts_Model_GeocodingWorker($db, $args['geocoding-config']);
	$limit = filter_var($args['limit'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
	if ($limit === false) throw new InvalidArgumentException('Invalid limit');
	if ($mode === 'review') {
		$contact = filter_var($args['contact'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
		if (!$contact || !(new DEEC_Permission($user))->getObjectContext($contact, 'contacts', 'contact', 'view')) throw new RuntimeException('Contact unavailable');
		$result = $worker->review($contact, $owner);
	} else $result = $mode === 'run' ? $worker->run($owner, $limit) : $worker->diagnose($owner);
	echo json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $error) {
	fwrite(STDERR, "Geocoding worker failed. Check explicit configuration, schema, permissions and private file access. No internal details emitted.\n");
	exit(1);
}
