<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Run with: python3 tests/admin/export-database.py (isolated MariaDB, synthetic data, temporary files only).
if (!isset($argv[1])) {
	echo "SKIP: run python3 tests/admin/export-database.py\n";
	exit;
}
$work = realpath($argv[1]);
if ($work === false || !str_starts_with(basename($work), 'dewawi-export-db-') || @filetype($work . '/mysql.sock') !== 'socket') {
	throw new RuntimeException('Only isolated test sockets are accepted');
}
$socket = $work . '/mysql.sock';

error_reporting(E_ALL & ~E_DEPRECATED);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
	if (!(error_reporting() & $severity)) return false;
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
$pdo = new PDO('mysql:unix_socket=' . $socket . ';charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE DATABASE dewawi_export_test CHARACTER SET utf8mb4');
$pdo->exec('CREATE DATABASE dewawi_export_roundtrip CHARACTER SET utf8mb4');
$pdo->exec('USE dewawi_export_test');
require_once $root . '/application/modules/admin/controllers/ExportController.php';
preg_match_all('/CREATE TABLE IF NOT EXISTS `(\w+)` \((.*?)\n\) ENGINE=[^;]+;/s', file_get_contents($root . '/install/config/structure.sql'), $matches, PREG_SET_ORDER);
$schema = array_column($matches, 0, 1);
foreach (Admin_ExportController::TABLES as $table) if (isset($schema[$table])) $pdo->exec($schema[$table]);
// A table with credentials that is not exported, to prove the allowlist.
$pdo->exec($schema['user']);
function insert(PDO $pdo, string $table, array $row): int
{
	$pdo->prepare('INSERT INTO `' . $table . '` (`' . implode('`, `', array_keys($row)) . '`) VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
	return (int)$pdo->lastInsertId();
}

// Tenant 7 exports, tenant 9 is foreign. Messages of the mail module are private and never exported.
$special = ["Semikolon; \"Anführung\" und 'Apostroph'", "Zeile 1\nZeile 2\r\nZeile 3", "Backslash \\ und \\' und \\\"", "Null\0Byte und \x1a Ctrl-Z", '  Leerzeichen am Rand  ', '', 'NULL', "Umlaute äöüß € 😀 中文", "Tab\tTab", '"', '\\'];
$pdo->beginTransaction();
for ($i = 1; $i <= 2600; $i++) {
	$tenant = $i % 7 === 0 ? 9 : 7;
	$mail = $tenant === 7 && $i % 11 === 0;
	$body = $mail ? 'private-mail-' . $i : ($tenant === 9 ? 'Foreign message ' . $i : $special[$i % count($special)] . ' #' . $i . str_repeat(' Text', $i % 50));
	insert($pdo, 'emailmessage', ['clientid' => $tenant, 'contactid' => $i, 'documentid' => 0, 'module' => $mail ? 'mail' : ($i % 13 === 0 ? null : 'contacts'), 'controller' => 'email',
		'recipient' => 'r' . $i . '@kunde.test', 'bcc' => $mail ? 'secret-bcc@kunde.test' : null, 'subject' => $i % 5 === 0 ? null : $special[($i + 3) % count($special)], 'body' => $body, 'messagesent' => $i % 3 ? '2026-12-01 10:00:00' : null]);
}
// One message larger than the read buffer of a step.
$large = str_repeat("Große Nachricht; mit \"Zeichen\"\n", 100000);
insert($pdo, 'emailmessage', ['clientid' => 7, 'contactid' => 1, 'documentid' => 0, 'module' => 'contacts', 'controller' => 'email', 'recipient' => 'large@kunde.test', 'subject' => 'Groß', 'body' => $large]);
$pdo->commit();
foreach ([7 => 'Own', 9 => 'Foreign'] as $tenant => $name) {
	insert($pdo, 'contact', ['clientid' => $tenant, 'catid' => 0, 'contactid' => $tenant * 100, 'name1' => "$name contact; \"quoted\"", 'notes' => null]);
	insert($pdo, 'shop', ['clientid' => $tenant, 'title' => "$name shop", 'url' => "https://$tenant.example.invalid", 'smtphost' => "smtp$tenant.example.invalid", 'smtpuser' => "mailer$tenant",
		'smtppass' => "marker-smtp-$tenant", 'smtpcredential' => "marker-cipher-$tenant"]);
	insert($pdo, 'email', ['clientid' => $tenant, 'parentid' => 1, 'module' => 'contacts', 'controller' => 'contact', 'email' => strtolower($name) . '@example.invalid', 'password' => "marker-unsubscribe-$tenant"]);
	insert($pdo, 'feedback', ['clientid' => $tenant, 'parentid' => 1, 'module' => 'sales', 'controller' => 'quote', 'type' => 'quote', 'token' => str_pad("marker-feedback-$tenant", 64, 'f')]);
	insert($pdo, 'shoporder', ['clientid' => $tenant, 'shopid' => 1, 'orderid' => "ORDER-$tenant", 'invoiceid' => 0, 'total' => 1, 'token' => str_pad("marker-checkout-$tenant", 64, 'c')]);
	insert($pdo, 'increment', ['clientid' => $tenant, 'contactid' => $tenant, 'creditnoteid' => 1, 'deliveryorderid' => 1, 'invoiceid' => 1, 'purchaseorderid' => 1, 'quoteid' => 1, 'quoterequestid' => 1, 'reminderid' => 1, 'salesorderid' => 1, 'shoporderid' => 1]);
	insert($pdo, 'user', ['clientid' => $tenant, 'username' => "user$tenant", 'password' => "marker-user-$tenant"]);
}

$db = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '', 'dbname' => 'dewawi_export_test', 'charset' => 'utf8mb4']);
Zend_Db_Table::setDefaultAdapter($db);
Zend_Registry::set('User', ['id' => 42, 'clientid' => 7, 'admin' => 1]);
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0]);

// The export before the stepwise jobs (fetchAll, one file per table, ZipArchive), as the reference for the formats.
$legacy = shell_exec('git -C ' . escapeshellarg($root) . ' show ff2fd139:application/modules/admin/controllers/ExportController.php');
check(is_string($legacy) && str_contains($legacy, 'fetchAll($select)'), 'Legacy export reference unavailable');
eval('?>' . str_replace('class Admin_ExportController extends', 'class LegacyExportController extends', $legacy));
final class LegacyFixture extends LegacyExportController
{
	public function init() { $this->_user = Zend_Registry::get('User'); }
	public function database(string $path, string $type): void { $this->exportDatabase($path, $type); }
}
final class ExportFixture extends Admin_ExportController
{
	public function init() { $this->_user = Zend_Registry::get('User'); }
	public function export(string $path): DEEC_Export_Database { return $this->databaseExport($path); }
	public function database(string $path, string $type): array { return $this->exportDatabase($path, $type); }
	public function tables(): array { return $this->getAllTableNames('csv'); }
	public function listing(string $path): array { return $this->getExportedFiles('7/0/7', $path); }
	public function select(string $table): Zend_Db_Select { return $this->selectTable($table); }
}
$request = fn() => new Zend_Controller_Request_Http('https://erp.example.invalid/admin/export/export');
$controller = new ExportFixture($request(), new Zend_Controller_Response_Http());
$tables = $controller->tables();
check(in_array('emailmessage', $tables, true) && in_array('increment', $tables, true) && !in_array('user', $tables, true) && count($tables) > 60, 'Exported tables changed: ' . implode(', ', $tables));

function entries(string $path): array
{
	$zip = new ZipArchive();
	check($zip->open($path, ZipArchive::CHECKCONS | ZipArchive::RDONLY) === true, 'Archive is not consistent: ' . basename($path));
	$entries = [];
	for ($i = 0; $i < $zip->numFiles; $i++) $entries[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
	$zip->close();
	return $entries;
}
function published(string $directory, string $type): array
{
	return glob($directory . 'export-*-' . $type . '.zip');
}
function stage(string $directory, string $id): string
{
	return $directory . '.export-' . $id . '/';
}
function state(string $directory, string $id): array
{
	return json_decode(file_get_contents(stage($directory, $id) . 'state.json'), true);
}
function store(string $directory, string $id, array $state): void
{
	file_put_contents(stage($directory, $id) . 'state.json', json_encode($state));
}
// Runs the job to its end in short steps; $around(step, before|after) may simulate interruptions.
function finish(DEEC_Export_Database $export, string $id, ?callable $around = null): array
{
	$steps = 0;
	do {
		$steps++;
		if ($around) $around($steps, 'before');
		$result = $export->run($id, $steps % 3 === 0 ? 0.005 : 0.0);
		if ($around) $around($steps, 'after');
	} while ($result['status'] === 'running');
	return [$result, $steps];
}

$legacyDirectory = $work . '/legacy/';
mkdir($legacyDirectory, 0700);
$reference = [];
foreach (['csv', 'sql'] as $type) {
	(new LegacyFixture($request(), new Zend_Controller_Response_Http()))->database($legacyDirectory, $type);
	$reference[$type] = entries(published($legacyDirectory, $type)[0]);
}

// 1. Several steps and query blocks with interruptions: a step that wrote to the archive but never stored its state
//    (killed request) and bytes after the stored state are repeated or cut off without loss or duplicates.
$directory = BASE_PATH . '/files/export/7/0/7/';
mkdir($directory, 0755, true);
$export = $controller->export($directory);
$expectedRows = (int)$pdo->query("SELECT (SELECT COUNT(*) FROM emailmessage WHERE clientid = 7 AND COALESCE(module, '') <> 'mail') + 6")->fetchColumn();
foreach (['csv', 'sql'] as $type) {
	$id = $export->start($type, $tables);
	$saved = null;
	$interrupted = 0;
	[$result, $steps] = finish($export, $id, function (int $step, string $phase) use ($directory, $id, &$saved, &$interrupted) {
		if ($step % 7 !== 3 || !is_dir(stage($directory, $id))) return;
		if ($phase === 'before') { $saved = file_get_contents(stage($directory, $id) . 'state.json'); return; }
		if (!is_file(stage($directory, $id) . 'state.json')) return;
		file_put_contents(stage($directory, $id) . 'state.json', $saved);
		file_put_contents(stage($directory, $id) . 'export.zip', random_bytes(4096), FILE_APPEND);
		$interrupted++;
	});
	check($result['status'] === 'done' && $steps > 20 && $interrupted > 3, "$type export did not finish in several interrupted steps: " . json_encode([$result['status'], $steps, $interrupted]));
	check($result['rows'] === $expectedRows, "$type export lost or repeated rows: {$result['rows']} <> $expectedRows");
	check(!is_dir(stage($directory, $id)) && $export->jobs() === [], "$type export left its staging files");
	$entries = entries($directory . $result['file']);
	check(array_keys($entries) === array_keys($reference[$type]), "$type archive entries changed: " . implode(', ', array_keys($entries)));
	foreach ($reference[$type] as $name => $content) check($entries[$name] === $content, "$type entry $name differs from the previous export format");
	$all = implode("\n", $entries);
	check(!str_contains($all, 'marker-') && !str_contains($all, 'Foreign') && !str_contains($all, 'private-mail-') && !str_contains($all, 'secret-bcc'), "$type export contains secrets, foreign data or private mail");
	check(($n = substr_count($entries["export_emailmessage.$type"], "Große Nachricht; mit")) === 100000, "$type export lost the large message: $n");
	check($entries["export_tag.$type"] === '', "$type export of an empty table is not empty");
}

// 2. Values survive the formats: the SQL statements recreate the rows, the CSV holds the trimmed values.
$columns = array_keys($db->describeTable('emailmessage'));
$source = $pdo->query("SELECT * FROM emailmessage WHERE clientid = 7 AND COALESCE(module, '') <> 'mail' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$pdo->exec('USE dewawi_export_roundtrip');
$pdo->exec($schema['emailmessage']);
$pdo->exec($reference['sql']['export_emailmessage.sql']);
check($pdo->query('SELECT * FROM emailmessage ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) === $source, 'SQL export does not recreate the rows exactly');
$pdo->exec('USE dewawi_export_test');
// The CSV keeps PHP's escape character (unchanged format): a backslash before a quote is not doubled (docs/export-database.md).
$stream = fopen('php://memory', 'w+');
fputcsv($stream, $columns, ';');
foreach ($source as $row) fputcsv($stream, array_map(fn($value) => $value === null ? '' : trim((string)$value), array_values($row)), ';');
rewind($stream);
check(stream_get_contents($stream) === $reference['csv']['export_emailmessage.csv'], 'CSV does not hold the trimmed values of the rows');

// The first step of a job was cut off before it stored anything: the archive it began is started again.
$id = $export->start('sql', $tables);
$saved = file_get_contents(stage($directory, $id) . 'state.json');
$export->run($id, 0.0);
file_put_contents(stage($directory, $id) . 'state.json', $saved);
$result = finish($export, $id)[0];
check($result['status'] === 'done' && entries($directory . $result['file']) === $reference['sql'], 'A cut-off first step broke the export');

// 3. Simultaneous exports keep their own directories and are published under separate names.
$first = $export->start('csv', $tables);
$second = $export->start('csv', $tables);
check($first !== $second && count($export->jobs()) === 2, 'Simultaneous jobs share state');
$before = published($directory, 'csv');
$a = $b = ['status' => 'running'];
do {
	if ($a['status'] === 'running') $a = $export->run($first, 0.01);
	if ($b['status'] === 'running') $b = $export->run($second, 1.0);
} while ($a['status'] === 'running' || $b['status'] === 'running');
$after = array_values(array_diff(published($directory, 'csv'), $before));
check($a['status'] === 'done' && $b['status'] === 'done' && $a['file'] !== $b['file'] && count($after) === 2, 'Simultaneous exports overwrote each other: ' . json_encode([$a['status'], $a['file'] ?? $a['error'] ?? null, $b['status'], $b['file'] ?? $b['error'] ?? null, array_map('basename', $after)]));
foreach ($after as $file) check(entries($file) === $reference['csv'], 'Simultaneous export differs: ' . basename($file));

// 4. A step of another request holds the job: this one waits briefly and then leaves the job untouched.
$id = $export->start('sql', $tables);
$export->run($id, 0.0);
$held = stage($directory, $id) . 'lock';
$holder = proc_open(['php', '-r', '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); echo "locked\n"; fflush(STDOUT); sleep(3);', $held], [1 => ['pipe', 'w']], $pipes);
check(trim(fgets($pipes[1])) === 'locked', 'Lock holder did not start');
$state = state($directory, $id);
$started = microtime(true);
check($export->run($id, 0.5)['status'] === 'busy' && microtime(true) - $started >= 0.5 && state($directory, $id) === $state, 'A held job was processed twice');
proc_close($holder);
check(finish($export, $id)[0]['status'] === 'done', 'Job did not continue after the other step');

// 5. Failures publish nothing, report once and remove their files; published exports stay unchanged.
$snapshot = fn() => array_map(fn($file) => [$file, hash_file('sha256', $file), filemtime($file)], glob($directory . '*.zip'));
$files = $snapshot();
$report = function (string $id, string $error) use ($export, $directory, &$files, $snapshot) {
	check($error === 'abandoned' || !is_file(stage($directory, $id) . 'export.zip'), "Failed job kept its archive ($error)");
	$jobs = $export->jobs();
	check(count($jobs) === 1 && $jobs[0]['id'] === $id && $jobs[0]['status'] === 'failed' && $jobs[0]['error'] === $error, "Failure is not reported ($error): " . json_encode($jobs));
	check($export->jobs() === [] && !is_dir(stage($directory, $id)), "Failure is reported twice or left files ($error)");
	check($snapshot() === $files, "Failure changed published exports ($error)");
};
// A step that never stored its result again and again (exhausted memory, killed request) gives up the job.
$id = $export->start('csv', $tables);
$export->run($id, 0.0);
store($directory, $id, ['attempts' => 3] + state($directory, $id));
check($export->run($id, 1)['error'] === 'failed', 'Repeatedly interrupted job was not given up');
$report($id, 'failed');
// A changed archive is not published.
$id = $export->start('csv', $tables);
do $result = $export->run($id, 0.0); while (state($directory, $id)['table'] < 3);
$state = state($directory, $id);
$state['zip']['entries'][1]['crc'] ^= 1;
store($directory, $id, $state);
check(finish($export, $id)[0]['error'] === 'failed', 'Inconsistent archive was published');
$report($id, 'failed');
if (posix_geteuid() !== 0) {
	// The archive cannot be written.
	$id = $export->start('sql', $tables);
	$export->run($id, 0.0);
	chmod(stage($directory, $id) . 'export.zip', 0400);
	check($export->run($id, 1)['error'] === 'storage', 'Write failure is not reported as storage problem');
	$report($id, 'storage');
	// The finished archive cannot be published.
	$id = $export->start('sql', $tables);
	chmod($directory, 0500);
	try { $result = finish($export, $id)[0]; } finally { chmod($directory, 0755); }
	check($result['error'] === 'storage', 'Publishing failure is not reported as storage problem');
	$report($id, 'storage');
	// No staging directory can be created.
	chmod($directory, 0500);
	try { $result = $controller->database($directory, 'csv'); } finally { chmod($directory, 0755); }
	check($result === ['status' => 'failed', 'error' => 'storage'] && $snapshot() === $files, 'Failed start is not reported');
}
// A job that has not gone on for a day is abandoned.
$id = $export->start('csv', $tables);
$export->run($id, 0.0);
store($directory, $id, ['updated' => time() - DEEC_Export_Database::STALE - 1] + state($directory, $id));
$report($id, 'abandoned');

// 6. Jobs and their files belong to one tenant; ids are no paths.
$id = $export->start('csv', $tables);
$foreign = new DEEC_Export_Database($db, $directory, 9, fn($table) => $controller->select($table));
check($foreign->run($id, 1) === ['status' => 'missing'] && $foreign->jobs() === [] && state($directory, $id)['table'] === 0, 'Another tenant can see or continue the job');
foreach (['../7', str_repeat('A', 32), '', $id . '/..'] as $invalid) check($export->run($invalid, 0.1) === ['status' => 'missing'], 'Invalid job id accepted: ' . $invalid);
$rejected = false;
try { $controller->select('user'); } catch (InvalidArgumentException $exception) { $rejected = true; }
check($rejected, 'Table outside the allowlist can be exported');
// Starting the same export again continues the running one instead of starting a second.
$before = published($directory, 'csv');
$result = $controller->database($directory, 'csv');
check($result['status'] === 'done' && count(array_diff(published($directory, 'csv'), $before)) === 1 && !is_dir(stage($directory, $id)) && $export->jobs() === [], 'A second start did not continue the running export');

// 7. The export list shows published archives only: no staging directories, no table files of an earlier cut-off export.
$id = $export->start('sql', $tables);
$export->run($id, 0.0);
file_put_contents($directory . 'export_contact.csv', 'incomplete');
file_put_contents($directory . 'export_emailmessage.sql', 'incomplete');
$names = array_column($controller->listing($directory), 'name');
check($names && !array_diff($names, array_map('basename', glob($directory . 'export-*.zip'))) && count($names) === count(glob($directory . 'export-*.zip')), 'Export list shows unfinished files: ' . implode(', ', $names));
check(is_file($directory . 'export_contact.csv') && is_file($directory . 'export_emailmessage.sql'), 'Earlier table files were removed');
finish($export, $id);

echo 'PASS: ' . $checks . ' checks; peak memory ' . round(memory_get_peak_usage(true) / 1048576, 1) . " MiB\n";
