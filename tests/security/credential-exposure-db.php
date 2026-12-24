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

require_once $root . '/application/modules/admin/controllers/ExportController.php';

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

echo 'PASS: ' . $checks . " credential exposure checks: export without access secrets, central secret column list\n";
