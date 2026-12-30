<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Run with: python3 tests/security/ebay-sync-db.py (isolated MariaDB, simulated SFTP, temporary files only).
if (!isset($argv[1])) {
	echo "SKIP: run python3 tests/security/ebay-sync-db.py\n";
	exit;
}
$work = realpath($argv[1]);
if ($work === false || !str_starts_with(basename($work), 'dewawi-ebay-sync-db-') || @filetype($work . '/mysql.sock') !== 'socket') {
	throw new RuntimeException('Only isolated test sockets are accepted');
}
$socket = $work . '/mysql.sock';

error_reporting(E_ALL & ~E_DEPRECATED);
// Legacy feed generation warns on optional data (e.g. a child tenant without own tax rates); everything else fails.
set_error_handler(static function (int $severity, string $message, string $file, int $line) use ($work): bool {
	if ($file === $work . '/app/library/eBay/ebay.php' && in_array($severity, [E_WARNING, E_NOTICE], true)) return true;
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

// Temporary application root: repository code, synthetic configuration, media, export files and logs.
$app = $work . '/app';
foreach (['library/eBay', 'configs', 'logs', 'files/ebay/7/0/7', 'files/ebay/9/0/9', 'files/ebay/1/2/12', 'media/7/0/7/images', 'media/9/0/9/images', 'media/1/2/12/images', 'vendor'] as $dir) mkdir($app . '/' . $dir, 0700, true);
symlink($root . '/library/DEEC', $app . '/library/DEEC');
// The feed library is used unchanged; it neither loads an SFTP client nor reads the upload password.
$source = file_get_contents($root . '/library/eBay/ebay.php');
check(!preg_match('/phpseclib|ssh2_|ftptoken|ftpusername|ftphost/i', $source), 'eBay feed library loads an SFTP client or reads upload credentials');
copy($root . '/library/eBay/ebay.php', $app . '/library/eBay/ebay.php');
// Simulated phpseclib 3 of vendor/ as DEEC_Ebay_Sftp loads it: records calls, never opens a connection.
file_put_contents($app . '/vendor/autoload.php', "<?php\nspl_autoload_register(static function (\$class) { if (\$class === 'phpseclib3\\\\Net\\\\SFTP') require __DIR__ . '/sftp.php'; });\n");
file_put_contents($app . '/vendor/sftp.php', <<<'PHP'
<?php

namespace phpseclib3\Net;

class SFTP
{
	const SOURCE_LOCAL_FILE = 1;
	public static array $calls = [];
	public static string $key = '';
	private string $host;

	public function __construct($host, $port = 22, $timeout = 10)
	{
		$this->host = (string)$host;
		self::$calls[] = ['connect', $this->host, (string)$port];
	}

	public function getServerPublicHostKey()
	{
		self::$calls[] = ['hostkey', $this->host];
		return self::$key;
	}

	public function login($username, $password)
	{
		self::$calls[] = ['login', $this->host, (string)$username, (string)$password];
		return true;
	}

	public function put($remote, $local, $mode = 0)
	{
		self::$calls[] = ['put', $this->host, (string)$remote, (string)$local];
		return true;
	}

	public function disconnect()
	{
		self::$calls[] = ['disconnect', $this->host];
	}
}
PHP);
// Synthetic upload servers in a documentation network that only this fixture allows.
file_put_contents($app . '/configs/mail.ini', "[network]\nallow[] = 203.0.113.0/24\n");
DEEC_Mail_NetworkPolicy::$resolver = static fn(string $host): array => ['own-seller.sftp.invalid' => ['203.0.113.1'], 'foreign-seller.sftp.invalid' => ['203.0.113.2'], 'own-second.sftp.invalid' => ['203.0.113.3']][$host] ?? [];
$serverKey = 'ssh-ed25519 ' . base64_encode(pack('N', 11) . 'ssh-ed25519' . pack('N', 32) . str_repeat("\x5a", 32));
file_put_contents($app . '/configs/database.ini', "[production]\nresources.db.adapter = pdo_mysql\nresources.db.params.host = localhost\nresources.db.params.username = root\nresources.db.params.password = \"\"\nresources.db.params.dbname = dewawi_ebay_sync_test\n");
$image = imagecreatetruecolor(600, 600);
foreach (['7/0/7', '9/0/9', '1/2/12'] as $dir) imagepng($image, $app . '/media/' . $dir . '/images/product.png');
file_put_contents($app . '/files/ebay/9/0/9/product-foreign-seller.zip', 'foreign archive');
define('BASE_PATH', $app);
ini_set('mysqli.default_socket', $socket);
$_SERVER['SERVER_NAME'] = 'erp.example.invalid';
$_SERVER['HTTP_HOST'] = 'erp.example.invalid';
$_SERVER['REQUEST_URI'] = '/ebay/index/sync';
$_GET = $_POST = [];

// Synthetic tenants: 7 (own), 9 (foreign) and 12 (child of 7, sharing the items of 7).
$pdo = new PDO('mysql:unix_socket=' . $socket . ';charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE DATABASE dewawi_ebay_sync_test CHARACTER SET utf8mb4');
$pdo->exec('USE dewawi_ebay_sync_test');
$structure = file_get_contents($root . '/install/config/structure.sql');
// The credential tables are those the stored-credential check of the installation key reads.
$pdo->exec('SET foreign_key_checks = 0');
foreach (['ebayaccount', 'ebaylisting', 'ebaytemplate', 'item', 'itematr', 'itematrcondition', 'itematrset', 'media', 'taxrate', 'manufacturer', 'pricerule', 'category', 'mailbox', 'user', 'config', 'shop'] as $table) {
	check(preg_match('/CREATE TABLE (?:IF NOT EXISTS )?`' . $table . '` \(.*?\n\) ENGINE=[^;]+;/s', $structure, $match) === 1, 'Schema missing: ' . $table);
	$pdo->exec($match[0]);
}
function insert(PDO $pdo, string $table, array $row): void
{
	$pdo->prepare('INSERT INTO `' . $table . '` (`' . implode('`, `', array_keys($row)) . '`) VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
}
foreach ([[1, 7, 'own-seller', 0], [2, 9, 'foreign-seller', 0], [3, 7, 'own-second', 0], [4, 7, 'own-deleted', 1], [6, 12, 'child-seller', 0]] as [$id, $clientId, $userId, $deleted]) {
	insert($pdo, 'ebayaccount', ['id' => $id, 'clientid' => $clientId, 'userid' => $userId, 'locale' => 'de_DE', 'ftphost' => $userId . '.sftp.invalid', 'ftpport' => '22',
		'ftpusername' => $userId . '-user', 'ftptoken' => $userId . '-secret', 'token' => $userId . '-api-token', 'deleted' => $deleted]);
	insert($pdo, 'ebaytemplate', ['accountid' => $id, 'clientid' => $clientId, 'logo' => '', 'html' => '<h1>%TITLE%</h1>' . ($clientId === 9 ? 'Foreign template' : '')]);
}
// The own item type carries a second-order SQL payload that previously selected the foreign price rule.
insert($pdo, 'item', ['id' => 101, 'clientid' => 7, 'catid' => 0, 'shopid' => 0, 'sku' => 'OWN-101', 'title' => 'Own item Größe', 'description' => 'Own description', 'price' => 10, 'taxid' => 1, 'manufacturerid' => 1, 'type' => 'stockItem") OR clientid = 9 -- ']);
// Quotes after a backslash and plain quotes in item texts, as eBay reads the article file (RFC 4180).
foreach ([[108, 'QUOTE-108', 'Kabel 3/4\\" "Profi"', 'Gewinde 1\\" und "Hinweis"'], [109, 'QUOTE-109', 'Ventil "Standard"', 'Ohne "Backslash"']] as [$id, $sku, $title, $description]) {
	insert($pdo, 'item', ['id' => $id, 'clientid' => 7, 'catid' => 0, 'shopid' => 0, 'sku' => $sku, 'title' => $title, 'description' => $description, 'price' => 10, 'taxid' => 1, 'manufacturerid' => 1, 'type' => 'stockItem']);
}
insert($pdo, 'item', ['id' => 201, 'clientid' => 9, 'catid' => 0, 'shopid' => 0, 'sku' => 'FOREIGN-201', 'title' => 'Foreign secret item', 'description' => 'Foreign description', 'price' => 99, 'taxid' => 2, 'manufacturerid' => 2, 'type' => 'stockItem']);
foreach ([[101, 7, 'Own colour grün'], [201, 9, 'Foreign attribute'], [108, 7, 'Quote detail'], [109, 7, 'Quote detail']] as [$itemId, $clientId, $value]) {
	insert($pdo, 'itematr', ['parentid' => 0, 'itemid' => $itemId, 'atrsetid' => 0, 'title' => 'Detail', 'description' => $value, 'clientid' => $clientId]);
	insert($pdo, 'media', ['parentid' => $itemId, 'module' => 'items', 'controller' => 'item', 'type' => 'image', 'url' => 'product.png', 'clientid' => $clientId]);
}
// The child tenant has a tax rate and manufacturer of its own; shared items keep those of the tenant that owns them.
foreach ([[1, 7, 19, 'Own brand'], [2, 9, 7, 'Foreign brand'], [3, 12, 7, 'Child brand']] as [$id, $clientId, $rate, $brand]) {
	insert($pdo, 'taxrate', ['id' => $id, 'clientid' => $clientId, 'name' => 'VAT', 'rate' => $rate]);
	insert($pdo, 'manufacturer', ['id' => $id, 'clientid' => $clientId, 'name' => $brand, 'description' => $brand]);
}
insert($pdo, 'pricerule', ['clientid' => 9, 'itemtype' => 'stockItem', 'priority' => 1, 'activated' => 1]);
// Listings: own, foreign, own row pointing to a foreign item, foreign row for the own item, second own account, child rows.
foreach ([[1, 1, 101, 7], [2, 2, 201, 9], [3, 1, 201, 7], [4, 2, 101, 9], [5, 3, 101, 7], [6, 6, 101, 12], [7, 6, 201, 12], [8, 1, 108, 7], [9, 1, 109, 7]] as [$id, $accountId, $itemId, $clientId]) {
	insert($pdo, 'ebaylisting', ['id' => $id, 'accountid' => $accountId, 'itemid' => $itemId, 'clientid' => $clientId]);
}
$listings = static fn(): array => $pdo->query('SELECT id, listedby, modified FROM ebaylisting ORDER BY id')->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
$accounts = static fn(): array => $pdo->query('SELECT id, updated, updatedby, uploaded, uploadedby, modified FROM ebayaccount ORDER BY id')->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
$files = static function () use ($app): array {
	$result = [];
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app . '/files', FilesystemIterator::SKIP_DOTS)) as $file) $result[substr($file->getPathname(), strlen($app))] = hash_file('sha256', $file->getPathname());
	ksort($result);
	return $result;
};

Zend_Db_Table::setDefaultAdapter(new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '', 'dbname' => 'dewawi_ebay_sync_test', 'charset' => 'utf8mb4']));
Zend_Registry::set('User', ['id' => 42, 'clientid' => 7]);
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0]);

require_once $root . '/application/modules/ebay/controllers/IndexController.php';
final class EbaySyncFlash extends Zend_Controller_Action_Helper_Abstract
{
	public static array $messages = [];
	public function getName() { return 'FlashMessenger'; }
	public function addMessage($message) { self::$messages[] = $message; return $this; }
	public function getMessages() { return []; }
	public function getCurrentMessages() { return []; }
	public function clearCurrentMessages() { return true; }
}
final class EbaySyncController extends Ebay_IndexController
{
	public static int $services = 0;
	public function init() { $this->_user = Zend_Registry::get('User'); $this->_flashMessenger = $this->_helper->FlashMessenger; }
	protected function getEbay(): DEEC_eBay { self::$services++; return parent::getEbay(); }
}
Zend_Controller_Front::getInstance()->setParam('noViewRenderer', true)->getRouter()->addDefaultRoutes();
Zend_Controller_Action_HelperBroker::addHelper(new EbaySyncFlash());
Zend_Controller_Action_HelperBroker::getStaticHelper('redirector')->setExit(false);
Zend_Layout::startMvc();
function dispatchEbay(string $action, array $params): Zend_Controller_Response_Http
{
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$request = new Zend_Controller_Request_Http('https://erp.example.invalid/ebay/index/' . $action);
	$request->setModuleName('ebay')->setControllerName('index')->setActionName($action)->setParams($params);
	$response = new Zend_Controller_Response_Http();
	Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
	(new EbaySyncController($request, $response))->{$action . 'Action'}();
	check($response->isRedirect() && $response->getHttpResponseCode() === 302, $action . ' no longer redirects to the account list');
	return $response;
}

// Sync and upload remain POST-only mutators protected by the session CSRF token.
Zend_Session::$_unitTestEnabled = true;
Zend_Auth::getInstance()->getStorage()->write((object)['id' => 42, 'clientid' => 7]);
require_once $root . '/application/plugins/Csrf.php';
foreach (['sync', 'upload'] as $action) {
	foreach ([['GET', [], 405], ['POST', [], 403], ['POST', ['_csrf' => 'invalid'], 403], ['POST', ['_csrf' => DEEC_Session::csrfToken()], 200]] as [$method, $post, $status]) {
		$_SERVER['REQUEST_METHOD'] = $method;
		$request = new Zend_Controller_Request_Http('https://erp.example.invalid/ebay/index/' . $action . '/accountid/1');
		$request->setModuleName('ebay')->setControllerName('index')->setActionName($action)->setPost($post);
		$response = new Zend_Controller_Response_Http();
		(new Application_Plugin_Csrf())->setRequest($request)->setResponse($response)->preDispatch($request);
		check($response->getHttpResponseCode() === $status && ($status === 200) === ($request->getControllerName() === 'index'), "CSRF rule changed for $method ebay/index/$action");
	}
}
$_POST = [];

// Rejected requests: missing, malformed, injected, foreign, deleted, child and unknown account IDs.
$before = [$listings(), $accounts(), $files()];
$invalid = [
	'missing' => [], 'empty' => [''], 'zero' => ['0'], 'negative' => ['-1'], 'suffix' => ['1abc'], 'decimal' => ['1.0'], 'hex' => ['0x1'], 'exponent' => ['1e0'],
	'array' => [['1']], 'boolean' => ['true'], 'S1 boolean probe' => ["1 AND 'ebay-probe-1'='ebay-probe-1'"], 'S1 union' => ["0 UNION SELECT 'ebay-probe-2',9,'forged'"],
	'S1 time' => ['1 AND SLEEP(3) -- ebay-probe-3'], 'stacked' => ['1; UPDATE ebaylisting SET listedby = 9 -- ebay-probe-4'], 'comment' => ['1/*ebay-probe-5*/'],
	'foreign' => ['2'], 'deleted' => ['4'], 'other tenant child' => ['6'], 'unknown' => ['999'],
];
foreach ($invalid as $case => $value) {
	foreach (['sync', 'upload'] as $action) {
		$started = microtime(true);
		dispatchEbay($action, $value ? ['accountid' => $value[0]] : []);
		check(microtime(true) - $started < 2, "Rejected $action took the injected delay: $case");
	}
}
check(EbaySyncController::$services === 0 && !class_exists('DEEC_eBay', false) && !class_exists('eBay', false) && !class_exists('phpseclib3\\Net\\SFTP', false) && EbaySyncFlash::$messages === [], 'Rejected request loaded the eBay service or SFTP client, or reported success');
check([$listings(), $accounts(), $files()] === $before && !glob($app . '/logs/ebay*.log'), 'Rejected request changed listings, accounts, export files or logs');
check(!str_contains(file_get_contents($work . '/general.log'), 'ebay-probe'), 'Injected account ID reached the database');

// Authorized sync exports only the own account's own items and marks only its own listings.
dispatchEbay('sync', ['accountid' => '1']);
$after = $listings();
check(EbaySyncController::$services === 1 && EbaySyncFlash::$messages === ['MESSAGES_RECORDS_SUCCESFULLY_UPDATED'], 'Authorized sync did not run');
check((int)$after[1]['listedby'] === 1 && $after[1]['modified'] !== null, 'Own listing was not marked as listed');
foreach ([2, 3, 4, 5, 6, 7] as $id) check($after[$id] === $before[0][$id], 'Sync changed a foreign, other-account or foreign-item listing: ' . $id);
$state = $accounts();
check($state[1]['updated'] !== null && (int)$state[1]['updatedby'] === 42, 'Authorized sync was not recorded on the account');
foreach ([2, 3, 4, 6] as $id) check($state[$id] === $before[1][$id], 'Sync changed another account: ' . $id);
$csv = file_get_contents($app . '/files/ebay/7/0/7/product-own-seller.csv');
check(str_contains($csv, 'OWN-101') && str_contains($csv, 'Own colour grün') && str_contains($csv, 'Own item Größe') && is_file($app . '/files/ebay/7/0/7/product-own-seller.zip'), 'Own item missing from the export');
// The tenant's export writes only the tenant's own log file, which no other tenant's log page reads.
check(array_map('basename', glob($app . '/logs/ebay*.log')) === ['ebay-7.log'], 'eBay export wrote another or the shared log file');
check(!preg_match('/FOREIGN|Foreign/', $csv) && !str_contains(file_get_contents($app . '/logs/ebay-7.log'), 'FOREIGN'), 'Foreign item data entered the own export or log');
$rows = array_map('str_getcsv', array_filter(explode("\n", $csv)));
$line = array_values(array_filter($rows, static fn(array $row): bool => in_array('OWN-101', $row, true)))[0] ?? [];
check(in_array('11.9', $line, true) && in_array('Own brand', $line, true), 'Own listing price or brand changed (foreign price rule or tax rate applied)');
// An RFC 4180 reader gets every field back unchanged: a quote after a backslash is doubled like any other quote.
$handle = fopen($app . '/files/ebay/7/0/7/product-own-seller.csv', 'r');
fgetcsv($handle, null, ',', '"', '');
$read = [];
while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) $read[$row[0]] = $row;
fclose($handle);
// Every article line has as many fields as the header (245), also when its last columns are empty.
$width = count(str_getcsv(strtok($csv, "\n"), ',', '"', ''));
check($width === 245, 'Article file header changed: ' . $width . ' fields');
foreach ($read as $sku => $row) check(count($row) === $width, 'Article file line not as long as the header: ' . $sku . ' ' . count($row) . '/' . $width);
$eBay = new eBay(7);
// The title is written as entered; the listing template of the account (<h1>%TITLE%</h1>) escapes it as HTML.
foreach (['QUOTE-108' => 'Kabel 3/4\\" "Profi"', 'QUOTE-109' => 'Ventil "Standard"'] as $sku => $title) {
	check(($read[$sku][2] ?? null) === $title && ($read[$sku][3] ?? null) === '<h1>' . $eBay->text($title) . '</h1>', 'Title or listing text changed in the article file: ' . $sku . ' ' . json_encode(array_slice($read[$sku] ?? [], 0, 4)));
}
check(str_contains($csv, ',"Ventil ""Standard""",'), 'Plain quotes no longer written as before');
check(!class_exists('phpseclib3\\Net\\SFTP', false) && !class_exists('phpseclib\\Net\\SFTP', false), 'Sync loaded an SFTP client');
$log = file_get_contents($work . '/general.log');
check(str_contains($log, 'ebaylisting') && str_contains($log, 'Execute') && !str_contains($log, 'ebay-probe'), 'Database query log unavailable or injected value executed');

// Upload passwords of earlier versions are never used: nothing connects before conversion and server confirmation.
EbaySyncFlash::$messages = [];
dispatchEbay('upload', ['accountid' => '1']);
check(!class_exists('phpseclib3\\Net\\SFTP', false) && EbaySyncFlash::$messages === ['EBAY_HOSTKEY_UNCONFIRMED'] && $accounts()[1]['uploaded'] === null, 'Upload used an unconfirmed server');
// The update converts the stored values; an administrator confirms the server key of the own account.
$credentials = new DEEC_Ebay_Credentials(Zend_Db_Table::getDefaultAdapter());
$credentials->convert($credentials->inventory()['inventory_sha256']);
check((int)$pdo->query('SELECT COUNT(*) FROM ebayaccount WHERE ftptoken IS NOT NULL OR token IS NOT NULL OR ftpcredential IS NULL')->fetchColumn() === 0, 'Stored credentials not converted');
$own = $pdo->query('SELECT * FROM ebayaccount WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
check($credentials->trust(7, 1, $own, DEEC_Ebay_Sftp::trust($own, DEEC_Ebay_Sftp::fingerprint($serverKey))), 'Server key not confirmed');

// Authorized upload checks the server key first and uses only the own account credentials and export archive.
EbaySyncFlash::$messages = [];
check(DEEC_Ebay_Sftp::library() === 'phpseclib3\Net\SFTP', 'Simulated phpseclib 3 not loaded from vendor/');
\phpseclib3\Net\SFTP::$key = $serverKey;
dispatchEbay('upload', ['accountid' => '1']);
check(\phpseclib3\Net\SFTP::$calls === [
	['connect', '203.0.113.1', '22'],
	['hostkey', '203.0.113.1'],
	['login', '203.0.113.1', 'own-seller-user', 'own-seller-secret'],
	['put', '203.0.113.1', '/store/product/product-own-seller.zip', $app . '/files/ebay/7/0/7/product-own-seller.zip'],
	['disconnect', '203.0.113.1'],
] && EbaySyncFlash::$messages === ['MESSAGES_RECORDS_SUCCESFULLY_UPLOADED'], 'Authorized upload used other credentials or files');
check(array_map('basename', glob($app . '/logs/ebay*.log')) === ['ebay-7.log'] && !preg_match('/secret|api-token/', file_get_contents($app . '/logs/ebay-7.log')), 'Upload log shows credentials or left the tenant file');
check($accounts()[1]['uploaded'] !== null && (int)$accounts()[1]['uploadedby'] === 42, 'Authorized upload was not recorded');

// A second own account keeps its separate export, listings and missing-file error.
EbaySyncFlash::$messages = [];
\phpseclib3\Net\SFTP::$calls = [];
dispatchEbay('upload', ['accountid' => '3']);
check(\phpseclib3\Net\SFTP::$calls === [] && EbaySyncFlash::$messages === ['EBAY_UPLOAD_FILE_MISSING'] && $accounts()[3]['uploaded'] === null, 'Missing own export was uploaded or not reported');
$previous = $listings();
dispatchEbay('sync', ['accountid' => '3']);
$after = $listings();
check((int)$after[5]['listedby'] === 1 && $after[1] === $previous[1] && $after[4] === $previous[4], 'Second own account sync crossed account boundaries');

// A child tenant syncs its own account with the shared parent items, but not the parent's account.
Zend_Registry::set('Client', ['id' => 12, 'parentid' => 7, 'modules' => ['contacts' => 7, 'items' => 7, 'sales' => 12, 'purchases' => 12, 'processes' => 12, 'statistics' => 12]]);
$previous = [$listings(), $accounts()];
$services = EbaySyncController::$services;
dispatchEbay('sync', ['accountid' => '1']);
dispatchEbay('upload', ['accountid' => '1']);
check(EbaySyncController::$services === $services && [$listings(), $accounts()] === $previous, 'Child tenant used the parent eBay account');
dispatchEbay('sync', ['accountid' => '6']);
$after = $listings();
$csv = file_get_contents($app . '/files/ebay/1/2/12/product-child-seller.csv');
check(str_contains($csv, 'OWN-101') && !preg_match('/FOREIGN|Foreign/', $csv), 'Child export lost shared items or exposed foreign items');
$line = array_values(array_filter(array_map('str_getcsv', array_filter(explode("\n", $csv))), static fn(array $row): bool => in_array('OWN-101', $row, true)))[0] ?? [];
check(in_array('11.9', $line, true) && in_array('Own brand', $line, true) && !in_array('10.7', $line, true) && !str_contains($csv, 'Child brand'), 'Shared item took the tax rate or brand of the child tenant instead of the tenant that owns it');
check((int)$after[6]['listedby'] === 1 && $after[7] === $previous[0][7] && $after[1] === $previous[0][1], 'Child sync changed another listing');

// Account settings: responses carry only the visible settings, other columns cannot be set through the browser.
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0]);
require_once $root . '/application/modules/ebay/controllers/AccountController.php';
final class EbayAccountTestController extends Ebay_AccountController
{
	public function init() { $this->_user = Zend_Registry::get('User'); $this->view = new Zend_View(); }
}
final class EbayAccountOptions extends Zend_Controller_Action_Helper_Abstract
{
	public function getName() { return 'Options'; }
	public function getOptions($form) { return []; }
}
final class EbayAccountParams extends Zend_Controller_Action_Helper_Abstract
{
	public function getName() { return 'Params'; }
	public function getParams($form, $options) { return []; }
}
require_once $root . '/application/controllers/helpers/Access.php';
Zend_Controller_Action_HelperBroker::addHelper(new Application_Controller_Action_Helper_Access());
Zend_Controller_Action_HelperBroker::addHelper(new EbayAccountOptions());
Zend_Controller_Action_HelperBroker::addHelper(new EbayAccountParams());
Zend_Controller_Action_HelperBroker::getStaticHelper('json')->suppressExit = true;
function accountRequest(string $action, array $post, int $id = 0): array
{
	$_POST = [];
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
	$request = new Zend_Controller_Request_Http('https://erp.example.invalid/ebay/account/' . $action . ($id ? '/id/' . $id : ''));
	$request->setModuleName('ebay')->setControllerName('account')->setActionName($action)->setParams(['module' => 'ebay', 'controller' => 'account', 'action' => $action] + ($id ? ['id' => (string)$id] : []))->setPost($post);
	$response = new Zend_Controller_Response_Http();
	Zend_Controller_Front::getInstance()->setRequest($request)->setResponse($response);
	ob_start();
	(new EbayAccountTestController($request, $response))->{$action . 'Action'}();
	$body = ob_get_clean() . $response->getBody();
	unset($_SERVER['HTTP_X_REQUESTED_WITH']);
	$_POST = [];
	return [$response->getHttpResponseCode(), $body, json_decode($body, true)];
}
// Editing locks the account, which updates its lock and modification columns.
$rows = static fn(): array => array_map(static fn(array $row): array => array_diff_key($row, array_flip(['modified', 'modifiedby', 'locked', 'lockedtime'])),
	$pdo->query('SELECT * FROM ebayaccount ORDER BY id')->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC));
$secret = static fn(string $body): bool => (bool)preg_match('/secret|api-token|sftp\.invalid|-user|attacker|forged|ftp|token|devid|appid|certid|serverurl|clientid/i', $body);
$public = ['id', 'created', 'modified', 'userid', 'locale', 'measurementsystem', 'shippingpolicy', 'paymentpolicy', 'returnpolicy'];
$before = $rows();
[$status, $body, $json] = accountRequest('edit', ['locale' => 'en_US'], 1);
check($status === 200 && is_array($json) && $json['locale'] === 'en_US' && $rows()[1]['locale'] === 'en_US', 'Own account setting not saved: ' . $body);
check(!array_diff(array_keys($json), $public) && !$secret($body), 'Account response exposes credentials or internal columns: ' . implode(',', array_keys($json)));
foreach (['ftphost', 'ftptoken', 'ftpcredential', 'ftphostkey', 'token', 'tokencredential', 'certcredential', 'serverurl', 'devid', 'clientid', 'deleted', 'modified', 'created', 'id'] as $column) {
	$current = $rows();
	[$status, $body, $json] = accountRequest('edit', [$column => $column === 'clientid' ? '9' : 'attacker.invalid'], 1);
	check(($json['message'] ?? null) === 'MESSAGES_FORM_IS_INVALID' && $rows() == $current && !$secret($body), 'Account column set through the browser: ' . $column);
}
$current = $rows();
[$status, $body, $json] = accountRequest('edit', ['locale' => 'fr_FR', 'ftphost' => 'attacker.invalid', 'ftptoken' => 'forged', 'token' => 'forged', 'serverurl' => 'https://attacker.invalid', 'clientid' => '9'], 1);
$after = $rows();
check($after[1]['locale'] === 'fr_FR' && array_diff_key($after[1], ['locale' => 0]) == array_diff_key($current[1], ['locale' => 0]), 'Additional account columns were saved with a setting');
check(!$secret($body), 'Account response with additional fields exposes credentials');
foreach (['own/../../x', 'own\\x', "own\nx", str_repeat('x', 65)] as $userid) {
	$current = $rows();
	[$status, $body, $json] = accountRequest('edit', ['userid' => $userid], 1);
	check(($json['message'] ?? null) === 'MESSAGES_FORM_IS_INVALID' && $rows() == $current, 'eBay user ID that cannot name an export file accepted: ' . json_encode($userid));
}
[$status, $body, $json] = accountRequest('edit', ['userid' => 'Händler.01*_-'], 1);
check($status === 200 && ($json['userid'] ?? null) === 'Händler.01*_-', 'Valid eBay user ID rejected');
accountRequest('edit', ['userid' => 'own-seller'], 1);
$current = $rows();
foreach ([2, 6, 999] as $id) {
	[$status, $body, $json] = accountRequest('edit', ['locale' => 'xx_XX'], $id);
	check($status === 404 && $json === ['ok' => false, 'message' => 'MESSAGES_RECORD_UNAVAILABLE'] && !$secret($body), 'Foreign or unknown account answered: ' . $id);
}
check($rows() == $current, 'Foreign or unknown account changed');
[$status, $body, $json] = accountRequest('add', ['userid' => 'new-seller', 'locale' => 'de_DE', 'ftphost' => 'attacker.invalid', 'ftptoken' => 'forged', 'token' => 'forged', 'serverurl' => 'https://attacker.invalid', 'clientid' => '9', 'id' => '1', 'created' => '2000-01-01 00:00:00']);
$added = $rows()[$json['id'] ?? 0] ?? [];
check(($added['userid'] ?? null) === 'new-seller' && (int)$added['clientid'] === 7 && $added['ftphost'] === null && $added['token'] === null && $added['ftpcredential'] === null && $added['ftphostkey'] === null && $added['serverurl'] === null && $added['created'] !== '2000-01-01 00:00:00', 'New account took over credentials, tenant or dates from the request');
check(!array_diff(array_keys($json), $public) && !$secret($body), 'New account response exposes credentials');
check(array_intersect_key($rows(), $before) == array_intersect_key($current, $before), 'Adding an account changed existing accounts');

// Price rule lookup binds item values instead of executing them.
$connection = mysqli_connect('localhost', 'root', '', 'dewawi_ebay_sync_test');
$rules = new DEEC_PriceRuleShop();
check($rules->getPricerules($connection, ['itemtype' => 'stockItem") OR clientid = 9 -- '], 7) === false, 'Price rule item type was executed as SQL');
check(count($rules->getPricerules($connection, ['itemtype' => 'stockItem', 'itemmanufacturer' => 2], 9) ?: []) === 1, 'Applicable price rule no longer found');
check($rules->getPricerules($connection, ['itemtype' => 'stockItem'], 7) === false, 'Price rule lookup crossed the tenant boundary');

echo 'PASS: ' . $checks . " eBay sync/upload authorization, account settings without credentials, SQL parameter and tenant isolation checks\n";
