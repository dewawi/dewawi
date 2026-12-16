<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Run with: python3 tests/security/credential-exposure-db.py (isolated MariaDB, synthetic secrets, temporary files only).
if (!isset($argv[1])) {
	echo "SKIP: run python3 tests/security/credential-exposure-db.py\n";
	exit;
}
$work = realpath($argv[1]);
if ($work === false || !str_starts_with(basename($work), 'dewawi-credential-db-') || @filetype($work . '/mysql.sock') !== 'socket') {
	throw new RuntimeException('Only isolated test sockets are accepted');
}
$socket = $work . '/mysql.sock';

error_reporting(E_ALL & ~E_DEPRECATED);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
	throw new ErrorException($message, 0, $severity, $file, $line);
}, E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function (string $class) use ($root): void {
	if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) { require_once $path; return; }
	$parts = explode('_', $class);
	if (count($parts) < 3) return;
	$module = array_shift($parts);
	$base = $module === 'Application' ? '/application/' : '/application/modules/' . strtolower($module) . '/';
	$path = $root . $base . strtolower(array_shift($parts)) . 's/' . implode('/', $parts) . '.php';
	if (is_file($path)) require_once $path;
});

$checks = 0;
function check(bool $condition, string $message): void
{
	global $checks;
	if (!$condition) throw new RuntimeException($message);
	$checks++;
}

define('BASE_PATH', $work . '/app');
mkdir(BASE_PATH . '/files/export', 0700, true);
$pdo = new PDO('mysql:unix_socket=' . $socket, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE DATABASE dewawi_credential_test CHARACTER SET utf8mb4');
$pdo->exec('USE dewawi_credential_test');
$structure = file_get_contents($root . '/install/config/structure.sql');
$schema = [];
preg_match_all('/CREATE TABLE IF NOT EXISTS `(\w+)` \((.*?)\n\) ENGINE=[^;]+;/s', $structure, $matches, PREG_SET_ORDER);
foreach ($matches as $match) {
	preg_match_all('/^\s+`(\w+)`/m', $match[2], $columns);
	$schema[$match[1]] = ['sql' => $match[0], 'columns' => $columns[1]];
}
foreach (['shop', 'email', 'feedback', 'shoporder', 'contact', 'config', 'user'] as $table) $pdo->exec($schema[$table]['sql']);
function insert(PDO $pdo, string $table, array $row): void
{
	$pdo->prepare('INSERT INTO `' . $table . '` (`' . implode('`, `', array_keys($row)) . '`) VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
}

// Synthetic tenants 7 (own) and 9 (foreign); every access secret carries a marker that must not leave the server.
foreach ([7 => 'Own', 9 => 'Foreign'] as $client => $name) {
	insert($pdo, 'shop', ['clientid' => $client, 'title' => "$name shop", 'url' => "https://$client.example.invalid", 'smtphost' => "smtp$client.example.invalid", 'smtpuser' => "mailer$client",
		'smtppass' => "marker-smtp-legacy-$client", 'smtpcredential' => "marker-smtp-cipher-$client"]);
	insert($pdo, 'email', ['clientid' => $client, 'parentid' => 1, 'module' => 'contacts', 'controller' => 'contact', 'email' => strtolower($name) . '@example.invalid', 'password' => "marker-unsubscribe-$client"]);
	insert($pdo, 'feedback', ['clientid' => $client, 'parentid' => 1, 'module' => 'sales', 'controller' => 'quote', 'type' => 'quote', 'token' => str_pad("marker-feedback-$client", 64, 'f')]);
	insert($pdo, 'shoporder', ['clientid' => $client, 'shopid' => 1, 'orderid' => "ORDER-$client", 'invoiceid' => 0, 'total' => 1, 'token' => str_pad("marker-checkout-$client", 64, 'c')]);
	insert($pdo, 'contact', ['clientid' => $client, 'catid' => 0, 'contactid' => $client * 100, 'name1' => "$name contact"]);
	insert($pdo, 'config', ['clientid' => $client, 'smtppass' => "marker-config-$client"]);
	insert($pdo, 'user', ['clientid' => $client, 'username' => "user$client", 'password' => "marker-user-hash-$client", 'smtppass' => "marker-user-smtp-$client"]);
}
Zend_Db_Table::setDefaultAdapter(new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '', 'dbname' => 'dewawi_credential_test', 'charset' => 'utf8mb4']));
Zend_Registry::set('User', ['id' => 42, 'clientid' => 7, 'admin' => 1]);
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0]);

foreach (['admin/controllers/ExportController', 'shops/controllers/AccountController', 'shops/controllers/LogController'] as $file) require_once $root . '/application/modules/' . $file . '.php';

// Every column of an exported table that grants access is excluded centrally.
$secretName = '/pass|token|secret|credential|binding|api_?key|^key$/i';
foreach (Admin_ExportController::TABLES as $table) {
	if (!isset($schema[$table])) continue;
	$named = preg_grep($secretName, $schema[$table]['columns']);
	check(!array_diff($named, Admin_ExportController::SECRET_COLUMNS[$table] ?? []), "Exported table $table has unexcluded access columns: " . implode(', ', $named));
}
foreach (Admin_ExportController::SECRET_COLUMNS as $table => $columns) {
	check(in_array($table, Admin_ExportController::TABLES, true) && !array_diff(array_intersect($columns, $schema[$table]['columns']), $columns), "Secret column list names an unknown table: $table");
}
// Tables holding passwords, SMTP or mailbox credentials and their bindings are not exported at all.
foreach (['user', 'config', 'mailbox', 'ebayaccount', 'portal', 'client', 'magentouser', 'mailaiaccess', 'mailaiaccesslog'] as $table) check(!in_array($table, Admin_ExportController::TABLES, true), "Table with credentials is exported: $table");

// CSV and SQL exports contain the own data without any access secret and nothing of the foreign tenant.
final class CredentialExportController extends Admin_ExportController
{
	public function init() { $this->_user = Zend_Registry::get('User'); }
	public function database(string $path, string $type): void { $this->exportDatabase($path, $type); }
}
foreach (['csv', 'sql'] as $type) {
	$directory = BASE_PATH . '/files/export/' . $type . '/';
	mkdir($directory, 0700, true);
	(new CredentialExportController(new Zend_Controller_Request_Http('https://erp.example.invalid/admin/export/export'), new Zend_Controller_Response_Http()))->database($directory, $type);
	$archives = glob($directory . 'export-*-' . $type . '.zip');
	check(count($archives) === 1 && count(scandir($directory)) === 3, "$type export did not create exactly one archive");
	$zip = new ZipArchive();
	check($zip->open($archives[0]) === true, "$type export archive unreadable");
	$files = [];
	for ($i = 0; $i < $zip->numFiles; $i++) $files[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
	$zip->close();
	$all = implode("\n", $files);
	check(array_keys($files) == array_map(static fn(string $table): string => "export_$table.$type", ['contact', 'email', 'feedback', 'shop', 'shoporder']), "$type export tables changed: " . implode(', ', array_keys($files)));
	check(!str_contains($all, 'marker-'), "$type export contains an access secret");
	check(str_contains($all, 'Own shop') && str_contains($all, 'smtp7.example.invalid') && str_contains($all, 'mailer7') && str_contains($all, 'own@example.invalid') && str_contains($all, 'Own contact'), "$type export lost own data");
	check(!str_contains($all, 'Foreign') && !str_contains($all, 'foreign@') && !str_contains($all, 'smtp9'), "$type export contains foreign data");
	foreach (Admin_ExportController::SECRET_COLUMNS as $table => $columns) {
		$head = $type === 'csv' ? str_getcsv(strtok($files["export_$table.csv"], "\n"), ';') : $files["export_$table.sql"];
		foreach (array_intersect($columns, $schema[$table]['columns']) as $column) {
			check($type === 'csv' ? !in_array($column, $head, true) : !str_contains($head, '`' . $column . '`'), "$type export of $table still names $column");
		}
	}
}
check($pdo->query("SELECT COUNT(*) FROM shop WHERE smtppass = 'marker-smtp-legacy-7' AND smtpcredential = 'marker-smtp-cipher-7'")->fetchColumn() == 1
	&& $pdo->query("SELECT COUNT(*) FROM email WHERE password = 'marker-unsubscribe-7'")->fetchColumn() == 1, 'Export changed stored secrets');

// Legacy shop accounts (table of installations before 1.1.1): the access key and database password are never sent back.
$pdo->exec('CREATE TABLE `shopaccount` (`id` int(11) NOT NULL AUTO_INCREMENT, `title` varchar(255) DEFAULT NULL, `type` varchar(255) NOT NULL DEFAULT \'\', `host` varchar(255) DEFAULT NULL,
	`username` varchar(255) DEFAULT NULL, `password` varchar(255) DEFAULT NULL, `dbname` varchar(255) DEFAULT NULL, `key` varchar(255) DEFAULT NULL, `clientid` int(11) NOT NULL,
	`created` datetime DEFAULT NULL, `createdby` int(11) NOT NULL DEFAULT 0, `modified` datetime DEFAULT NULL, `modifiedby` int(11) NOT NULL DEFAULT 0, `locked` int(11) NOT NULL DEFAULT 0,
	`lockedtime` datetime DEFAULT NULL, `activated` tinyint(1) NOT NULL DEFAULT 0, `deleted` tinyint(1) NOT NULL DEFAULT 0, PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
foreach ([[1, 7], [2, 9]] as [$id, $client]) {
	insert($pdo, 'shopaccount', ['id' => $id, 'clientid' => $client, 'title' => "Shop $client", 'type' => 'magento', 'host' => "db$client.example.invalid", 'username' => "dbuser$client",
		'password' => "marker-db-password-$client", 'dbname' => "shopdb$client", 'key' => "marker-api-key-$client"]);
}
final class CredentialFlash extends Zend_Controller_Action_Helper_Abstract
{
	public function getName() { return 'FlashMessenger'; }
	public function getMessages() { return []; }
	public function getCurrentMessages() { return []; }
	public function clearCurrentMessages() { return true; }
}
final class CredentialOptions extends Zend_Controller_Action_Helper_Abstract
{
	public function getName() { return 'Options'; }
	public function getOptions($form) { return []; }
}
final class CredentialParams extends Zend_Controller_Action_Helper_Abstract
{
	public function getName() { return 'Params'; }
	public function getParams($form, $options) { return []; }
}
require_once $root . '/application/controllers/helpers/Access.php';
foreach ([new CredentialFlash(), new CredentialOptions(), new CredentialParams(), new Application_Controller_Action_Helper_Access()] as $helper) Zend_Controller_Action_HelperBroker::addHelper($helper);
Zend_Controller_Action_HelperBroker::getStaticHelper('json')->suppressExit = true;
Zend_Controller_Front::getInstance()->setParam('noViewRenderer', true);
Zend_Layout::startMvc();
final class CredentialShopAccountController extends Shops_AccountController
{
	public function init() { $this->_user = Zend_Registry::get('User'); $this->view = new Zend_View(); }
}
final class CredentialShopLogController extends Shops_LogController
{
	public function init() { $this->_user = Zend_Registry::get('User'); $this->view = new Zend_View(); }
}
function shopRequest(string $controller, string $action, array $post, int $id = 0): array
{
	$_POST = [];
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
	$request = new Zend_Controller_Request_Http('https://erp.example.invalid/shops/' . $controller . '/' . $action . ($id ? '/id/' . $id : ''));
	$request->setModuleName('shops')->setControllerName($controller)->setActionName($action)
		->setParams(['module' => 'shops', 'controller' => $controller, 'action' => $action] + ($id ? ['id' => (string)$id] : []))->setPost($post);
	$response = new Zend_Controller_Response_Http();
	Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
	$class = $controller === 'log' ? CredentialShopLogController::class : CredentialShopAccountController::class;
	ob_start();
	(new $class($request, $response))->{$action . 'Action'}();
	$body = ob_get_clean() . $response->getBody();
	unset($_SERVER['HTTP_X_REQUESTED_WITH']);
	$_POST = [];
	return [$response->getHttpResponseCode(), $body, json_decode($body, true)];
}
$accounts = static fn(): array => array_map(static fn(array $row): array => array_diff_key($row, array_flip(['modified', 'modifiedby', 'locked', 'lockedtime'])),
	$pdo->query('SELECT * FROM shopaccount ORDER BY id')->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC));
$public = ['id', 'created', 'modified', 'title', 'type', 'host', 'username'];
[$status, $body, $json] = shopRequest('account', 'edit', ['title' => 'Renamed shop'], 1);
check($status === 200 && ($json['title'] ?? null) === 'Renamed shop' && !array_diff(array_keys($json), $public) && !str_contains($body, 'marker-'), 'Shop account response exposes credentials: ' . $body);
[$status, $body, $json] = shopRequest('account', 'edit', ['key' => 'marker-api-key-new'], 1);
check($status === 200 && $accounts()[1]['key'] === 'marker-api-key-new' && !str_contains($body, 'marker-'), 'Shop account key not stored or sent back');
$current = $accounts();
foreach (['password', 'dbname', 'clientid', 'deleted', 'created', 'id'] as $column) {
	[$status, $body, $json] = shopRequest('account', 'edit', [$column => $column === 'clientid' ? '9' : 'forged'], 1);
	check(($json['message'] ?? null) === 'MESSAGES_FORM_IS_INVALID' && $accounts() == $current && !str_contains($body, 'marker-'), "Shop account column set through the browser: $column");
}
foreach ([['account', 2], ['account', 999], ['log', 2]] as [$controller, $id]) {
	[$status, $body, $json] = shopRequest($controller, 'edit', ['title' => 'Taken over'], $id);
	check($status === 404 && $json === ['ok' => false, 'message' => 'MESSAGES_RECORD_UNAVAILABLE'] && !str_contains($body, 'marker-'), "Foreign or unknown shop account answered: $controller $id");
}
check($accounts() == $current, 'Foreign or unknown shop account changed');
foreach (['account', 'log'] as $controller) {
	[$status, $body, $json] = shopRequest($controller, 'add', ['title' => "New $controller", 'type' => 'magento', 'key' => 'marker-api-key-added', 'password' => 'marker-forged', 'dbname' => 'forged', 'clientid' => '9', 'id' => '2']);
	$added = $accounts()[$json['id'] ?? 0] ?? [];
	check(($added['title'] ?? null) === "New $controller" && (int)$added['clientid'] === 7 && $added['key'] === 'marker-api-key-added' && $added['password'] === null && $added['dbname'] === null,
		"New shop account took over credentials or tenant from the request: $controller");
	check(!array_diff(array_keys($json), $public) && !str_contains($body, 'marker-'), "New shop account response exposes credentials: $controller");
}

echo 'PASS: ' . $checks . " credential exposure checks: export without access secrets, central secret column list, legacy shop accounts without keys in responses\n";
