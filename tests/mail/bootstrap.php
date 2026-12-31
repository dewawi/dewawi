<?php

// This fixture accepts only the disposable socket and directory created by run.py.
$work = getenv('DEWAWI_MAIL_TEST');
if (!in_array(PHP_SAPI, ['cli', 'cli-server'], true) || !$work || !preg_match('#^/tmp/dewawi-mail-[a-zA-Z0-9_]+$#D', $work) || !is_dir($work)) { http_response_code(404); exit; }
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '1');
ini_set('session.save_path', $work);
$root = dirname(__DIR__, 2);
define('BASE_PATH', $work);
define('APPLICATION_PATH', $root . '/application');
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function ($class) use ($root) {
	$path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php');
	if (!$path && preg_match('/^Application_(Model|Form|Plugin|Controller|Service)_(.+)$/', $class, $parts)) $path = $root . '/application/' . strtolower($parts[1]) . 's/' . str_replace('_', '/', $parts[2]) . '.php';
	if (!$path && preg_match('/^(Mail|Contacts|Users|Sales|Purchases|Processes|Tasks|Campaigns|Admin)_(Model|Service|Form)_(.+)$/', $class, $parts)) $path = $root . '/application/modules/' . strtolower($parts[1]) . '/' . strtolower($parts[2]) . 's/' . str_replace('_', '/', $parts[3]) . '.php';
	if (!$path && preg_match('/^Mail_(Index|Mailbox|Compose)Controller$/D', $class, $parts)) $path = $root . '/application/modules/mail/controllers/' . $parts[1] . 'Controller.php';
	if ($path && is_file($path)) require_once $path;
});
// The application connection keeps its configured utf8 charset; message storage must still preserve 4-byte characters.
$db = Zend_Db::factory('Pdo_Mysql', ['host' => 'localhost', 'unix_socket' => $work . '/mysql.sock', 'username' => 'root', 'password' => '', 'dbname' => 'mail_test', 'charset' => 'utf8']);
Zend_Db_Table::setDefaultAdapter($db);
Zend_Session::start();
Zend_Controller_Action_HelperBroker::addPath($root . '/application/controllers/helpers', 'Application_Controller_Action_Helper_');
// Tenant 2 is a child of tenant 1 and shares contacts/items, as in Bootstrap::_initClient().
function mailActor(int $id, int $client, int $admin = 0): void {
	Zend_Auth::getInstance()->getStorage()->write((object)['id' => $id, 'clientid' => $client]);
	// Administrators of these fixtures operate the installation too (DEEC_SystemOperator, migration 1.2.0/038).
	Zend_Registry::set('User', ['id' => $id, 'name' => 'Member ' . $id, 'clientid' => $client, 'admin' => $admin, 'systemoperator' => $admin, 'activated' => 1, 'deleted' => 0]);
	Zend_Registry::set('Client', ['id' => $client, 'parentid' => $client === 2 ? 1 : 0, 'modules' => $client === 2 ? ['contacts' => 1, 'items' => 1, 'sales' => 2] : []]);
	Zend_Registry::set('Config', ['timezone' => 'Europe/Berlin']);
}
// Synthetic names resolve to loopback only; nothing in the tests queries real DNS.
DEEC_Mail_NetworkPolicy::$resolver = static fn(string $host): array => ['mail.test' => ['127.0.0.1'], 'imap.provider.test' => ['127.0.0.1'], 'attacker.test' => ['127.0.0.1'], 'localhost' => ['127.0.0.1'],
	'mixed.test' => ['127.0.0.1', '10.0.0.5'], 'metadata.test' => ['169.254.169.254']][$host] ?? [];
$imapPorts = is_file($work . '/imap-fixture.json') ? json_decode(file_get_contents($work . '/imap-fixture.json'), true)['ports'] : [];
DEEC_Mail_NetworkPolicy::$srvResolver = static fn(string $name): array => ['_imaps._tcp.provider.test' => [['target' => 'imap.provider.test', 'port' => 993, 'pri' => 10]],
	'_imaps._tcp.srv.test' => [['target' => 'mail.test', 'port' => $imapPorts['main'] ?? 0, 'pri' => 5]]][$name] ?? [];
// The access types of each join of a message to its AI result (mailai) and to the decisions on it (mailfollow) in the
// SELECTs that $run sends, by alias. With one large mailbox next to many small ones only a join by the unique key stays
// fast, whatever the database estimates (VM-159).
function mailJoinPlans(Zend_Db_Adapter_Abstract $db, callable $run): array {
	$profiler = $db->getProfiler();
	$profiler->setEnabled(true);
	$profiler->clear();
	$run();
	$queries = $profiler->getQueryProfiles(Zend_Db_Profiler::SELECT) ?: [];
	$profiler->setEnabled(false);
	$plans = [];
	foreach ($queries as $query) {
		if (!preg_match_all('/`(?:mailai|mailfollow)` AS `(\w+)`/', $query->getQuery(), $aliases)) continue;
		foreach ($db->fetchAll('EXPLAIN ' . $query->getQuery(), $query->getQueryParams()) as $step) if (in_array($step['table'], $aliases[1], true)) $plans[$step['table']][$step['type']] = true;
	}
	return array_map('array_keys', $plans);
}
// ANALYZE TABLE reopens the tables, and for about a second after it InnoDB now and then answers a full-text search with no
// rows (VM-103: 9 of 30 searches sent at once found none, also single empty answers between full ones; none of 30 sent one
// second later; under load the moment grows). A suite that searches after it waits until the index has answered in full
// for a word that begins the subjects of its mailbox for one second without a gap, at most 10 s. Nothing in the product
// runs ANALYZE TABLE.
function mailAnalyze(Zend_Db_Adapter_Abstract $db, string $tables, int $mailbox, string $word): void {
	$db->query("ANALYZE TABLE $tables");
	$expected = (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND (subject LIKE ? OR subject LIKE ?)', [$mailbox, $word . ' %', '% ' . $word . ' %']);
	if (!$expected) throw new LogicException("No subject with '$word' to wait for");
	$found = static fn() => (int)$db->fetchOne('SELECT COUNT(*) FROM mailmessage WHERE mailboxid = ? AND MATCH(subject, fromname, fromaddress, searchtext) AGAINST (? IN BOOLEAN MODE)', [$mailbox, '+' . $word . '*']);
	for ($until = microtime(true) + 10, $since = null; $since === null || microtime(true) - $since < 1; usleep(50000)) {
		if (microtime(true) > $until) throw new RuntimeException("The full-text search for '$word' did not find its $expected subjects for one second without a gap within 10 s of ANALYZE TABLE");
		$since = $found() >= $expected ? ($since ?? microtime(true)) : null;
	}
}
