<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Load test of the CSV/SQL export, run by python3 tests/admin/export-database.py --large=<rows>:
//   seed <rows>    synthetic messages of about 50 KB in an isolated database
//   step <type> [table]  one step of the export (of all tables or of one) in this process, as one request would do it
//                  (prints its measurements)
//   legacy <type>  the export before the stepwise jobs (commit ff2fd139), for comparison
//   queue <type>   starts an export of all tables for the background processing of the mirror installation in <work>/mirror
//                  (tenant 100, administrator 1)
$work = realpath($argv[1] ?? '');
if ($work === false || !str_starts_with(basename($work), 'dewawi-export-db-') || @filetype($work . '/mysql.sock') !== 'socket') {
	fwrite(STDERR, "Run with: python3 tests/admin/export-database.py --large=<rows>\n");
	exit(2);
}
$socket = $work . '/mysql.sock';
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
spl_autoload_register(static function (string $class) use ($root): void {
	if ($path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php')) require_once $path;
});
define('BASE_PATH', $work . '/app');
$directory = BASE_PATH . '/files/export/1/0/100/';
require_once $root . '/application/modules/admin/controllers/ExportController.php';

if ($argv[2] === 'seed') {
	$pdo = new PDO('mysql:unix_socket=' . $socket . ';charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	$pdo->exec('CREATE DATABASE dewawi_export_load CHARACTER SET utf8mb4');
	$pdo->exec('USE dewawi_export_load');
	preg_match_all('/CREATE TABLE IF NOT EXISTS `(\w+)` \((.*?)\n\) ENGINE=[^;]+;/s', file_get_contents($root . '/install/config/structure.sql'), $matches, PREG_SET_ORDER);
	foreach ($matches as $match) if (in_array($match[1], Admin_ExportController::TABLES, true)) $pdo->exec($match[0]);
	$rows = (int)$argv[3];
	// About 34 KB of well compressible text and 14 KB of base64 data with line breaks per message; every 9th message
	// belongs to the mail module and every 10th to another tenant.
	$text = "CONCAT('Sehr geehrte Damen und Herren; Nachricht ', seq, ' mit \"Zitat\" und Umlauten äöüß.\\n')";
	$data = 'CONCAT(' . implode(', ', array_fill(0, 10, 'TO_BASE64(RANDOM_BYTES(1024))')) . ')';
	for ($from = 1; $from <= $rows; $from += 5000) {
		$to = min($rows, $from + 4999);
		$pdo->exec("INSERT INTO emailmessage (clientid, contactid, documentid, module, controller, recipient, subject, body, messagesent)
			SELECT IF(seq % 10 = 0, 200, 100), seq, 0, IF(seq % 9 = 0, 'mail', 'contacts'), 'email', CONCAT('kunde', seq, '@example.invalid'), CONCAT('Betreff ', seq),
				CONCAT(REPEAT($text, 400), $data), '2026-12-01 10:00:00' FROM seq_{$from}_to_{$to}");
	}
	$stats = $pdo->query("SELECT COUNT(*), SUM(LENGTH(body)) FROM emailmessage WHERE clientid = 100 AND COALESCE(module, '') <> 'mail'")->fetch(PDO::FETCH_NUM);
	echo json_encode(['rows' => (int)$stats[0], 'bytes' => (int)$stats[1]]), "\n";
	exit;
}

$db = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '', 'dbname' => 'dewawi_export_load', 'charset' => 'utf8mb4']);
Zend_Db_Table::setDefaultAdapter($db);
Zend_Registry::set('User', ['id' => 1, 'clientid' => 100, 'admin' => 1]);
if (!is_dir($directory)) mkdir($directory, 0755, true);
$request = new Zend_Controller_Request_Http('https://erp.example.invalid/admin/export/export');

if ($argv[2] === 'legacy') {
	$legacy = shell_exec('git -C ' . escapeshellarg($root) . ' show ff2fd139:application/modules/admin/controllers/ExportController.php');
	eval('?>' . str_replace('class Admin_ExportController extends', 'class LegacyExportController extends', $legacy));
	$legacyDirectory = $work . '/legacy/';
	if (!is_dir($legacyDirectory)) mkdir($legacyDirectory, 0700);
	$controller = new class($request, new Zend_Controller_Response_Http()) extends LegacyExportController {
		public function init() { $this->_user = Zend_Registry::get('User'); }
		public function database(string $path, string $type): void { $this->exportDatabase($path, $type); }
	};
	$controller->database($legacyDirectory, $argv[3]);
	exit;
}

if ($argv[2] === 'queue') {
	preg_match_all('/CREATE TABLE IF NOT EXISTS `(\w+)` \((.*?)\n\) ENGINE=[^;]+;/s', file_get_contents($root . '/install/config/structure.sql'), $matches, PREG_SET_ORDER);
	foreach ($matches as $match) if (in_array($match[1], ['client', 'user'], true)) $db->query($match[0]);
	$db->query('INSERT IGNORE INTO client (id, company, activated) VALUES (100, ?, 1)', ['Load']);
	$db->query("INSERT IGNORE INTO user (id, clientid, username, password, admin, activated) VALUES (1, 100, 'load', 'x', 1, 1)");
	$mirror = $work . '/mirror/files/export/1/0/100/';
	if (!is_dir($mirror)) mkdir($mirror, 0755, true);
	echo json_encode(['id' => (new DEEC_Export_Database($db, $mirror, 100))->start($argv[3], DEEC_Export_Database::tables($db), null, 1)]), "\n";
	exit;
}

$controller = new class($request, new Zend_Controller_Response_Http()) extends Admin_ExportController {
	public function init() { $this->_user = Zend_Registry::get('User'); }
	public function step(string $type, ?string $table): array { return $this->exportDatabase(BASE_PATH . '/files/export/1/0/100/', $type, $table); }
};
$started = microtime(true);
$result = $controller->step($argv[3], $argv[4] ?? null);
echo json_encode(['status' => $result['status'], 'error' => $result['error'] ?? null, 'file' => $result['file'] ?? null, 'table' => $result['table'] ?? null, 'rows' => $result['rows'] ?? null,
	'seconds' => round(microtime(true) - $started, 2), 'peak' => memory_get_peak_usage(true), 'peak_used' => memory_get_peak_usage()]), "\n";
