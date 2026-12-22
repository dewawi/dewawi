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
$special = ["Semikolon; \"Anführung\" und 'Apostroph'", "Zeile 1\nZeile 2\r\nZeile 3", "Backslash \\ und \\' und \\\"", "Null\0Byte und \x1a Ctrl-Z", '  Leerzeichen am Rand  ', '', 'NULL', "Umlaute äöüß € 😀 中文", "Tab\tTab", '"', '\\',
	// Texts that a spreadsheet would run as formulas, and numbers that stay as they are.
	'=HYPERLINK("https://example.invalid","x")', '+49 30 1234567', '-5', '-1,5', '@SUM(A1:A2)', " \t=1+1", "\x01-cmd", '-', "'=bereits"];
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
	public function database(string $path, string $type, ?string $table = null): array { return $this->exportDatabase($path, $type, $table); }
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
// The CSV format since 1.2.2 (docs/export-database.md): a byte order mark, RFC 4180 quoting (a backslash is an ordinary
// character), texts that a spreadsheet would run as formulas behind an apostrophe; the trimmed values as before.
function csv(array $rows): string
{
	if (!$rows) return '';
	$stream = fopen('php://memory', 'w+');
	fwrite($stream, "\xEF\xBB\xBF");
	fputcsv($stream, array_keys($rows[0]), ';', '"', '');
	foreach ($rows as $row) fputcsv($stream, array_map(fn($value) => DEEC_List::neutralizeFormula($value === null ? '' : trim((string)$value)), array_values($row)), ';', '"', '');
	rewind($stream);
	return stream_get_contents($stream);
}
$legacyCsv = $reference['csv'];
foreach ($tables as $table) $reference['csv']["export_$table.csv"] = csv($db->fetchAll($controller->select($table)));
check(array_keys($reference['csv']) === array_keys($legacyCsv), 'CSV reference entries differ from the previous export');
// Values without a backslash or a formula are written as before, behind the byte order mark.
foreach ($legacyCsv as $name => $content) if ($name !== 'export_emailmessage.csv') check($reference['csv'][$name] === ($content === '' ? '' : "\xEF\xBB\xBF" . $content), "CSV of $name changed beyond the format change");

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
// The CSV is strict RFC 4180: PHP's reader without escape character and Python's csv module read back the trimmed values,
// formulas behind an apostrophe, numbers unchanged.
$expected = array_map(fn($row) => array_map(fn($value) => DEEC_List::neutralizeFormula($value === null ? '' : trim((string)$value)), array_values($row)), $source);
$content = $reference['csv']['export_emailmessage.csv'];
check(str_starts_with($content, "\xEF\xBB\xBF"), 'CSV has no byte order mark');
$stream = fopen('php://memory', 'w+');
fwrite($stream, substr($content, 3));
rewind($stream);
$read = [];
while (($cells = fgetcsv($stream, 0, ';', '"', '')) !== false) $read[] = $cells;
check($read === array_merge([$columns], $expected), 'CSV does not hold the trimmed values of the rows');
file_put_contents($work . '/messages.csv', $content);
$python = shell_exec('python3 -I -c ' . escapeshellarg('import csv, json, sys; csv.field_size_limit(2**31 - 1); print(json.dumps(list(csv.reader(open(sys.argv[1], encoding="utf-8-sig", newline=""), delimiter=";"))))') . ' ' . escapeshellarg($work . '/messages.csv'));
check(json_decode((string)$python, true) === array_merge([$columns], $expected), 'Python csv reads other values');
foreach (['=HYPERLINK("https://example.invalid","x")' => '\'=HYPERLINK("https://example.invalid","x")', '+49 30 1234567' => "'+49 30 1234567", '-5' => '-5', '-1,5' => '-1,5', ' -2.5 ' => '-2.5',
	'@SUM(A1:A2)' => "'@SUM(A1:A2)", " \t=1+1" => "'=1+1", "\x01-cmd" => "'\x01-cmd", '-' => "'-", "'=bereits" => "'=bereits", 'a=b' => 'a=b', null => '', 7 => '7'] as $value => $written) {
	check(DEEC_Export_Database::value($value === '' ? null : $value) === $written, 'CSV value written wrong: ' . json_encode([$value, $written]));
}
check(str_contains($content, ";\"'=HYPERLINK(\"\"https://example.invalid\"\",\"\"x\"\")\";") && str_contains($content, ";\"'+49 30 1234567\";"), 'Neutralized formulas missing in the CSV');
check(str_contains($content, '"Backslash \\ und \\\' und \\"" #') && !str_contains($content, '\\" #'), 'A backslash before a quote is not written as RFC 4180');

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

// 8. Cut off around the publication: a complete archive is never written again and is published exactly once.
$step = new ReflectionMethod(DEEC_Export_Database::class, 'step');
$publish = new ReflectionMethod(DEEC_Export_Database::class, 'publish');
$complete = function (string $type) use ($export, $directory, $tables, $step): array {
	$id = $export->start($type, $tables);
	$export->run($id, 0.0);
	$state = $step->invoke($export, stage($directory, $id), state($directory, $id), microtime(true) + 60);
	check($state['status'] === 'publish' && state($directory, $id)['status'] === 'publish' && fileinode(stage($directory, $id) . 'export.zip') && stat(stage($directory, $id) . 'export.zip')['nlink'] === 1, 'Complete archive was not stored before its publication');
	return [$id, $state];
};
foreach (['csv', 'sql'] as $type) {
	// Cut off after the archive was complete and stored, before the link: the next step only links it.
	$before = glob($directory . 'export-*.zip');
	[$id, $state] = $complete($type);
	$jobs = $export->jobs();
	check(count($jobs) === 1 && $jobs[0]['id'] === $id && $jobs[0]['status'] === 'publish' && glob($directory . 'export-*.zip') === $before, "$type: complete archive is not shown as running or was published early");
	$result = $export->run($id, 0.0);
	$new = array_values(array_diff(glob($directory . 'export-*.zip'), $before));
	check($result['status'] === 'done' && $new === [$directory . $result['file']] && entries($new[0]) === $reference[$type] && !is_dir(stage($directory, $id)), "$type: archive cut off before its link was not published once");
	// Cut off after the link, before the job was removed: the next steps find the published file and change nothing.
	$before = glob($directory . 'export-*.zip');
	[$id, $state] = $complete($type);
	$file = $publish->invoke($export, stage($directory, $id), $state);
	$hash = hash_file('sha256', $directory . $file);
	check(stat($directory . $file)['nlink'] === 2 && state($directory, $id)['status'] === 'publish', "$type: link was not simulated");
	$result = $export->run($id, 0.0);
	clearstatcache();
	check($result['status'] === 'done' && $result['file'] === $file && array_values(array_diff(glob($directory . 'export-*.zip'), $before)) === [$directory . $file], "$type: archive linked before the cut-off was published again: " . json_encode($result));
	check(hash_file('sha256', $directory . $file) === $hash && stat($directory . $file)['nlink'] === 1 && entries($directory . $file) === $reference[$type] && !is_dir(stage($directory, $id)) && $export->jobs() === [], "$type: published archive changed after the cut-off");
}
// Cut off while the job was removed (state already gone): the job is left alone and cleaned up later, the archive stays.
$before = glob($directory . 'export-*.zip');
[$id, $state] = $complete('csv');
$file = $publish->invoke($export, stage($directory, $id), $state);
$hash = hash_file('sha256', $directory . $file);
unlink(stage($directory, $id) . 'state.json');
check($export->run($id, 0.0) === ['status' => 'missing'] && $export->jobs() === [] && is_dir(stage($directory, $id)), 'Job without state was continued or reported');
touch(stage($directory, $id), time() - DEEC_Export_Database::STALE - 1);
clearstatcache();
check($export->jobs() === [] && !is_dir(stage($directory, $id)), 'Job without state was not cleaned up');
clearstatcache();
check(hash_file('sha256', $directory . $file) === $hash && stat($directory . $file)['nlink'] === 1 && array_values(array_diff(glob($directory . 'export-*.zip'), $before)) === [$directory . $file], 'Cleaning up changed the published archive');
// A running job whose archive is linked elsewhere (the case before this guard): the archive is never cut, the job fails.
$id = $export->start('csv', $tables);
do $export->run($id, 0.0); while (state($directory, $id)['table'] < 3);
link(stage($directory, $id) . 'export.zip', $directory . 'linked-elsewhere.zip');
$hash = hash_file('sha256', $directory . 'linked-elsewhere.zip');
$result = $export->run($id, 1);
clearstatcache();
check($result['status'] === 'failed' && $result['error'] === 'failed' && hash_file('sha256', $directory . 'linked-elsewhere.zip') === $hash, 'A linked archive was written by a later step');
unlink($directory . 'linked-elsewhere.zip');
$files = $snapshot();
$report($id, 'failed');
// A work file shorter than the stored state is refused instead of being filled with zeros.
$id = $export->start('sql', $tables);
do $export->run($id, 0.0); while (state($directory, $id)['table'] < 3);
$state = state($directory, $id);
$short = $state['zip']['offset'] - 100;
$handle = fopen(stage($directory, $id) . 'export.zip', 'r+b');
ftruncate($handle, $short);
fclose($handle);
$refused = false;
try { new DEEC_Export_Zip(stage($directory, $id) . 'export.zip', $state['zip']); } catch (RuntimeException $exception) { $refused = $exception->getCode() !== DEEC_Export_Zip::WRITE_FAILED; }
clearstatcache();
check($refused && filesize(stage($directory, $id) . 'export.zip') === $short, 'A short work file was extended');
check(finish($export, $id)[0]['error'] === 'failed', 'Export with a short work file was published');
$report($id, 'failed');

// 9. Single tables: the same job, archive and checks for one table of the export; its name is part of the file name.
$selected = fn(string $table, string $type) => glob($directory . 'export-*-' . $table . '-' . $type . '.zip');
foreach (['csv', 'sql'] as $type) {
	foreach (['emailmessage', 'tag', 'shop'] as $table) {
		$before = $selected($table, $type);
		$id = $export->start($type, [$table], $table);
		[$result, $steps] = finish($export, $id);
		$new = array_values(array_diff($selected($table, $type), $before));
		check($result['status'] === 'done' && count($new) === 1 && preg_match('/^export-\d{8}-\d{6}(?:-\d+)?-' . $table . '-' . $type . '\.zip$/D', $result['file']) && $new[0] === $directory . $result['file'], "$type export of $table has the wrong name: " . json_encode($result['file'] ?? $result));
		check(entries($new[0]) === ["export_$table.$type" => $reference[$type]["export_$table.$type"]], "$type export of $table differs from that table of the full export");
		if ($table === 'emailmessage') check($steps > 5 && $result['rows'] === $expectedRows - 6, "$type export of $table did not go through several steps: $steps");
	}
}
// Only a table of the export, given alone, can be selected; a changed state with another table publishes nothing.
foreach ([['csv', $tables, 'contact'], ['csv', ['contact', 'item'], 'contact'], ['csv', ['../x'], '../x'], ['xls', ['contact'], 'contact']] as [$type, $list, $table]) {
	$rejected = false;
	try { $export->start($type, $list, $table); } catch (InvalidArgumentException $exception) { $rejected = true; }
	check($rejected, 'Invalid table selection accepted: ' . json_encode([$type, $table]));
}
$files = $snapshot();
$id = $export->start('csv', ['user'], 'user');
check($export->run($id, 1)['error'] === 'failed', 'Table outside the allowlist was exported');
$report($id, 'failed');
$id = $export->start('csv', ['contact'], 'contact');
store($directory, $id, ['tables' => ['user'], 'selection' => 'user'] + state($directory, $id));
check($export->run($id, 1)['error'] === 'failed', 'Changed table of a job was exported');
$report($id, 'failed');
foreach ([['selection' => '../user', 'tables' => ['../user']], ['selection' => 'contact', 'tables' => ['contact', 'item']], ['selection' => ['contact']]] as $changed) {
	$id = $export->start('csv', ['contact'], 'contact');
	store($directory, $id, $changed + state($directory, $id));
	check($export->run($id, 1) === ['status' => 'missing'] && $snapshot() === $files, 'Job with a changed table selection was continued: ' . json_encode($changed));
	touch(stage($directory, $id), time() - DEEC_Export_Database::STALE - 1);
	clearstatcache();
	check($export->jobs() === [] && !is_dir(stage($directory, $id)), 'Job with a changed table selection was not cleaned up');
}
// Full and table exports run side by side; starting one again continues exactly the job of its type and table.
$full = $export->start('csv', $tables);
$export->run($full, 0.0);
$message = $export->start('csv', ['emailmessage'], 'emailmessage');
$export->run($message, 0.0);
$fullState = state($directory, $full);
$before = glob($directory . 'export-*.zip');
$result = $controller->database($directory, 'csv', 'contact');
check($result['status'] === 'done' && preg_match('/-contact-csv\.zip$/', $result['file']) && is_dir(stage($directory, $message)) && state($directory, $full) === $fullState, 'A table export continued another job');
$result = $controller->database($directory, 'sql', 'emailmessage');
check($result['status'] === 'done' && preg_match('/-emailmessage-sql\.zip$/', $result['file']) && is_dir(stage($directory, $message)), 'An export of another type continued the table job');
$result = $controller->database($directory, 'csv', 'emailmessage');
check($result['status'] === 'done' && preg_match('/-emailmessage-csv\.zip$/', $result['file']) && !is_dir(stage($directory, $message)) && state($directory, $full) === $fullState, 'The running table export was not continued');
$result = $controller->database($directory, 'csv');
check($result['status'] === 'done' && preg_match('/^export-\d{8}-\d{6}(?:-\d+)?-csv\.zip$/D', $result['file']) && !is_dir(stage($directory, $full)) && entries($directory . $result['file']) === $reference['csv'], 'The running full export was not continued');
check(count(array_diff(glob($directory . 'export-*.zip'), $before)) === 4 && $export->jobs() === [], 'Side by side exports left jobs or files');
$names = array_column($controller->listing($directory), 'name');
check(count($names) === count(glob($directory . 'export-*.zip')) && count(preg_grep('/-emailmessage-(csv|sql)\.zip$/', $names)) >= 4, 'Export list does not show table exports');

echo 'PASS: ' . $checks . ' checks; peak memory ' . round(memory_get_peak_usage(true) / 1048576, 1) . " MiB\n";
