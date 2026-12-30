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
preg_match_all('/CREATE TABLE (?:IF NOT EXISTS )?`(\w+)` \((.*?)\n\) ENGINE=[^;]+;/s', file_get_contents($root . '/install/config/structure.sql'), $matches, PREG_SET_ORDER);
$schema = array_column($matches, 0, 1);
// Tables in alphabetical order: list prices refer to the price lists created after them.
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach (Admin_ExportController::TABLES as $table) if (isset($schema[$table])) $pdo->exec($schema[$table]);
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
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
	// Item master data since 1.2.2: brands and the history of the item status.
	insert($pdo, 'brand', ['clientid' => $tenant, 'name' => "$name brand; \"Marke\"", 'created' => '2026-12-22 10:00:00', 'createdby' => 42]);
	insert($pdo, 'itemlifecyclelog', ['clientid' => $tenant, 'itemid' => $tenant, 'previous' => 'active', 'lifecycle' => 'phasing_out', 'source' => 'ui', 'created' => '2026-12-22 10:00:00', 'createdby' => 42]);
	// Item relations since 1.3.0.
	insert($pdo, 'itemrelation', ['clientid' => $tenant, 'itemid' => $tenant, 'relateditemid' => $tenant + 1, 'type' => 'successor', 'note' => "$name relation", 'created' => '2026-12-24 10:00:00', 'createdby' => 42]);
	// Former designations and translated texts of items since 1.3.1; the fixture holds no items, so their foreign key is not checked here.
	$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
	insert($pdo, 'itemalias', ['clientid' => $tenant, 'itemid' => $tenant, 'type' => 'sku', 'value' => "$name alias", 'source' => 'Preisliste 2025', 'created' => '2026-12-25 10:00:00', 'createdby' => 42]);
	// Manufacturer price lists and their list prices since 1.3.1.
	insert($pdo, 'pricelist', ['id' => $tenant, 'clientid' => $tenant, 'title' => "$name pricelist", 'pricedate' => '2027-01-01', 'currency' => 'EUR', 'sha256' => str_repeat('a', 64), 'created' => '2026-12-25 10:00:00']);
	insert($pdo, 'itemprice', ['clientid' => $tenant, 'itemid' => $tenant, 'type' => 'listprice', 'amount' => '12.3400', 'currency' => 'EUR', 'pricelistid' => $tenant, 'created' => '2026-12-25 10:00:00', 'createdby' => 42]);
	// Suppliers of items and supplier terms since 1.3.1: internal purchase data of the tenant.
	insert($pdo, 'itemsupplier', ['clientid' => $tenant, 'itemid' => $tenant, 'contactid' => $tenant, 'suppliersku' => "$name supplier", 'cost' => '12.5000', 'currency' => 'EUR', 'created' => '2026-12-25 10:00:00', 'createdby' => 42]);
	insert($pdo, 'supplierterms', ['clientid' => $tenant, 'contactid' => $tenant, 'type' => 'discount', 'value' => '30.0000', 'notes' => "$name terms", 'created' => '2026-12-25 10:00:00', 'createdby' => 42]);
	// Reference conditions of technical attribute values since 1.3.1.
	$condition = insert($pdo, 'itematrcondition', ['clientid' => $tenant, 'conditionkey' => 'a35w7', 'revision' => 1, 'kind' => 'rating_point_air_water', 'title' => "$name condition", 'parameters_json' => '{"mode":"cooling","air_in":"35","water_out":"7"}', 'created' => '2026-12-26 10:00:00', 'createdby' => 42]);
	// Wording of reference conditions in further languages since 1.3.3.
	insert($pdo, 'itematrconditiontext', ['clientid' => $tenant, 'conditionid' => $condition, 'language' => 'en_US', 'title' => "$name wording", 'created' => '2026-12-30 10:00:00', 'createdby' => 42]);
	// Titles of attributes and groups in further languages since 1.3.3.
	insert($pdo, 'itematrtitletext', ['clientid' => $tenant, 'kind' => 'attribute', 'name' => 'cooling_capacity', 'language' => 'en_US', 'title' => "$name title", 'created' => '2026-12-30 10:00:00', 'createdby' => 42]);
	// Attribute templates of technical product groups since 1.3.1.
	insert($pdo, 'itematrtemplate', ['id' => $tenant, 'clientid' => $tenant, 'categoryid' => $tenant, 'title' => "$name template", 'created' => '2026-12-26 10:00:00', 'createdby' => 42]);
	insert($pdo, 'itematrtemplateline', ['clientid' => $tenant, 'templateid' => $tenant, 'attrkey' => 'cooling_capacity', 'settitle' => 'Technik', 'title' => "$name line", 'datatype' => 'number', 'unitcode' => 'kW', 'created' => '2026-12-26 10:00:00', 'createdby' => 42]);
	insert($pdo, 'itemtext', ['clientid' => $tenant, 'itemid' => $tenant, 'language' => 'en_US', 'shoptitle' => "$name text", 'created' => '2026-12-25 10:00:00', 'createdby' => 42]);
	$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
}
insert($pdo, 'brand', ['clientid' => 7, 'name' => '=Marke', 'deleted' => 1]);

$db = new Zend_Db_Adapter_Pdo_Mysql(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '', 'dbname' => 'dewawi_export_test', 'charset' => 'utf8mb4']);
Zend_Db_Table::setDefaultAdapter($db);
Zend_Registry::set('User', ['id' => 42, 'clientid' => 7, 'admin' => 1]);
Zend_Registry::set('Client', ['id' => 7, 'parentid' => 0]);

// The export before the stepwise jobs (fetchAll, one file per table, ZipArchive), as the reference for the formats.
$legacy = shell_exec('git -C ' . escapeshellarg($root) . ' show ff2fd139:application/modules/admin/controllers/ExportController.php');
check(is_string($legacy) && str_contains($legacy, 'fetchAll($select)'), 'Legacy export reference unavailable');
// Tables exported since then are written by the previous code in the same formats, as their reference.
$legacy = str_replace(["'bankaccount', 'campaign',", "'item', 'itematr',", "'itematrset', 'itemlist',", "'itemoptset', 'manufacturer',", "'phone', 'pricerule',", "'state', 'tag',"], ["'bankaccount', 'brand', 'campaign',", "'item', 'itemalias', 'itematr', 'itematrcondition', 'itematrconditiontext',", "'itematrset', 'itematrtemplate', 'itematrtemplateline', 'itematrtitletext', 'itemlifecyclelog', 'itemlist',", "'itemoptset', 'itemprice', 'itemrelation', 'itemsupplier', 'itemtext', 'manufacturer',", "'phone', 'pricelist', 'pricerule',", "'state', 'supplierterms', 'tag',"], $legacy, $added);
check($added === 6, 'Tables of the legacy export reference not extended');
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
check(in_array('emailmessage', $tables, true) && in_array('increment', $tables, true) && in_array('brand', $tables, true) && in_array('itemlifecyclelog', $tables, true) && in_array('itemrelation', $tables, true) && in_array('itemalias', $tables, true) && in_array('pricelist', $tables, true) && in_array('itemprice', $tables, true) && in_array('itemsupplier', $tables, true) && in_array('supplierterms', $tables, true) && in_array('itematrcondition', $tables, true) && in_array('itematrconditiontext', $tables, true) && in_array('itematrtitletext', $tables, true) && in_array('itematrtemplate', $tables, true) && in_array('itematrtemplateline', $tables, true) && in_array('itemtext', $tables, true) && !in_array('user', $tables, true) && count($tables) > 60, 'Exported tables changed: ' . implode(', ', $tables));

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
// Brands and status history only of the own tenant; deleted brands as stored, like every other table.
foreach (['csv', 'sql'] as $type) foreach (['brand' => ['Own brand', 'brand;'], 'itemlifecyclelog' => ['phasing_out', 'phasing_out'], 'itemrelation' => ['Own relation', 'Own relation'], 'itemalias' => ['Own alias', 'Own alias'], 'pricelist' => ['Own pricelist', 'Own pricelist'], 'itemprice' => ['12.3400', '12.3400'], 'itemsupplier' => ['Own supplier', 'Own supplier'], 'supplierterms' => ['Own terms', 'Own terms'], 'itematrcondition' => ['Own condition', 'Own condition'], 'itematrconditiontext' => ['Own wording', 'Own wording'], 'itematrtitletext' => ['Own title', 'Own title'], 'itematrtemplate' => ['Own template', 'Own template'], 'itematrtemplateline' => ['Own line', 'Own line'], 'itemtext' => ['Own text', 'Own text']] as $table => [$own, $count]) {
	$content = $reference[$type]["export_$table.$type"] ?? '';
	check(str_contains($content, $own) && substr_count($content, $count) === 1 && !str_contains($content, 'Foreign'), "Export of $table ($type) wrong: $content");
}
check(str_contains($reference['csv']['export_brand.csv'], "'=Marke") && str_contains($reference['sql']['export_brand.sql'], "'=Marke'"), 'Brand with a formula start not exported as expected');
// Values without a backslash or a formula are written as before, behind the byte order mark (messages and brands hold formulas).
foreach ($legacyCsv as $name => $content) if (!in_array($name, ['export_emailmessage.csv', 'export_brand.csv'], true)) check($reference['csv'][$name] === ($content === '' ? '' : "\xEF\xBB\xBF" . $content), "CSV of $name changed beyond the format change");

// 1. Several steps and query blocks with interruptions: a step that wrote to the archive but never stored its state
//    (killed request) and bytes after the stored state are repeated or cut off without loss or duplicates.
$directory = BASE_PATH . '/files/export/7/0/7/';
mkdir($directory, 0755, true);
$export = $controller->export($directory);
$expectedRows = (int)$pdo->query("SELECT (SELECT COUNT(*) FROM emailmessage WHERE clientid = 7 AND COALESCE(module, '') <> 'mail') + 21")->fetchColumn(); // and one contact, shop, e-mail address, feedback, order and increment, two brands, one status change, one relation, one alias, one price list, one list price, one supplier, one supplier term, one text, one condition, one condition wording, one attribute title, one template and one template line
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
// Generated columns, virtual or stored: the SQL statements leave them out, so that the file loads into a table with the
// same columns and the database computes them again; the CSV keeps them as data.
$generatedColumns = 'ADD COLUMN namelength INT AS (CHAR_LENGTH(name)) VIRTUAL, ADD COLUMN nameupper VARCHAR(255) AS (UPPER(name)) STORED';
$pdo->exec('ALTER TABLE brand ' . $generatedColumns);
$generatedSource = $pdo->query('SELECT * FROM brand WHERE clientid = 7 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$generatedDirectory = $work . '/generated/';
mkdir($generatedDirectory, 0700);
$generatedExport = $controller->export($generatedDirectory);
$generated = [];
foreach (['csv', 'sql'] as $type) {
	[$result] = finish($generatedExport, $generatedExport->start($type, ['brand']));
	$generated[$type] = entries($generatedDirectory . $result['file'])["export_brand.$type"];
}
check(count($generatedSource) === 2 && !str_contains($generated['sql'], 'namelength') && !str_contains($generated['sql'], 'nameupper') && substr_count($generated['sql'], 'INSERT INTO') === 2
	&& str_contains(strtok(substr($generated['csv'], 3), "\n"), ';namelength;nameupper'), 'Generated columns not left out of the SQL export only: ' . json_encode($generated));
$pdo->exec('USE dewawi_export_roundtrip');
$pdo->exec($schema['brand']);
$pdo->exec('ALTER TABLE brand ' . $generatedColumns);
$pdo->exec($generated['sql']);
check($pdo->query('SELECT * FROM brand ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) === $generatedSource, 'SQL export with generated columns does not recreate the rows');
$pdo->exec('DROP TABLE brand');
$pdo->exec('USE dewawi_export_test');
$pdo->exec('ALTER TABLE brand DROP COLUMN namelength, DROP COLUMN nameupper');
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
		if ($table === 'emailmessage') check($steps > 5 && $result['rows'] === $expectedRows - 21, "$type export of $table did not go through several steps: $steps");
	}
}
// Only a table of the export, given alone, can be selected; a changed state with another table publishes nothing.
foreach ([['csv', $tables, 'contact'], ['csv', ['contact', 'item'], 'contact'], ['csv', ['../x'], '../x'], ['xls', ['contact'], 'contact'], ['csv', ['user'], 'user'], ['sql', ['user'], null], ['csv', ['contact', 'user'], null], ['csv', [], null]] as [$type, $list, $table]) {
	$rejected = false;
	try { $export->start($type, $list, $table); } catch (InvalidArgumentException $exception) { $rejected = true; }
	check($rejected, 'Invalid table selection accepted: ' . json_encode([$type, $table]));
}
$files = $snapshot();
foreach ([['selection' => 'user', 'tables' => ['user']], ['selection' => '../user', 'tables' => ['../user']], ['selection' => 'contact', 'tables' => ['contact', 'item']], ['selection' => ['contact']]] as $changed) {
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

// 10. Clearing up without the export page; job directories and states read from the file system are checked.
$files = $snapshot();
$age = fn(string $id, int $seconds) => store($directory, $id, ['updated' => time() - $seconds] + state($directory, $id));
// A running job without a step for a day loses its archive at once; the page reports it once, published files stay.
$stale = $export->start('csv', $tables, null, 42);
$export->run($stale, 0.0);
$age($stale, DEEC_Export_Database::STALE + 1);
$fresh = $export->start('sql', $tables, null, 42);
$export->run($fresh, 0.0);
[$ready] = $complete('sql');
$age($ready, DEEC_Export_Database::STALE * 40);
$fail = function () use ($export, $directory): string {
	$id = $export->start('csv', ['contact'], 'contact');
	store($directory, $id, ['attempts' => 3] + state($directory, $id));
	check($export->run($id, 1)['error'] === 'failed', 'Job was not given up');
	return $id;
};
$failed = $fail();
$age($failed, 2592000 + 1);
$recent = $fail();
$orphan = bin2hex(random_bytes(16));
mkdir(stage($directory, $orphan), 0700);
file_put_contents(stage($directory, $orphan) . 'export.zip', 'cut off');
touch(stage($directory, $orphan), time() - DEEC_Export_Database::STALE - 1);
$young = bin2hex(random_bytes(16));
mkdir(stage($directory, $young), 0700);
$pending = array_column($export->pending(), 'id');
check($pending === [$ready, $stale, $fresh], 'Pending jobs wrong or not least recently continued first: ' . json_encode($pending));
$cleaned = $export->clean();
check($cleaned === 3, 'Wrong number of jobs cleared up: ' . $cleaned);
clearstatcache();
check(state($directory, $stale)['status'] === 'failed' && state($directory, $stale)['error'] === 'abandoned' && !is_file(stage($directory, $stale) . 'export.zip'), 'Abandoned job kept its archive');
check(!is_dir(stage($directory, $failed)) && !is_dir(stage($directory, $orphan)) && is_dir(stage($directory, $young)) && state($directory, $recent)['status'] === 'failed', 'Old failed job or orphan not removed, or a recent one removed');
check(state($directory, $fresh)['status'] === 'running' && state($directory, $ready)['status'] === 'publish' && is_file(stage($directory, $ready) . 'export.zip'), 'Clearing up touched a running or complete job');
check($snapshot() === $files, 'Clearing up changed published exports');
// A job held by another request is left alone.
$age($fresh, DEEC_Export_Database::STALE + 1);
$holder = proc_open(['php', '-r', '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); echo "locked\n"; fflush(STDOUT); sleep(2);', stage($directory, $fresh) . 'lock'], [1 => ['pipe', 'w']], $pipes);
check(trim(fgets($pipes[1])) === 'locked', 'Lock holder did not start');
check($export->clean() === 0 && state($directory, $fresh)['status'] === 'running', 'A held job was cleared up');
proc_close($holder);
$reported = array_column($export->jobs(), 'error', 'id');
check(($reported[$stale] ?? null) === 'abandoned' && ($reported[$recent] ?? null) === 'failed' && ($reported[$fresh] ?? null) === 'abandoned' && !is_dir(stage($directory, $stale)), 'Cleared up jobs not reported once: ' . json_encode($reported));
check($export->run($ready, 0.0)['status'] === 'done' && $export->jobs() === [], 'Complete job was not published after clearing up');
unlink(stage($directory, $young) . 'lock');
rmdir(stage($directory, $young));
// A stopped job (its administrator lost the right) keeps only its state and is reported with its reason.
$id = $export->start('csv', $tables, null, 42);
$export->run($id, 0.0);
$export->stop($id, 'revoked');
check(state($directory, $id)['error'] === 'revoked' && !is_file(stage($directory, $id) . 'export.zip') && $export->jobs()[0]['error'] === 'revoked' && $export->jobs() === [], 'Stopped job not reported');
// A job directory that is a link to elsewhere is never read, continued, cleared up or removed.
$outside = $work . '/outside/';
mkdir($outside, 0700);
$id = $export->start('csv', $tables, null, 42);
rename(rtrim(stage($directory, $id), '/'), $outside . 'job');
file_put_contents($outside . 'job/export.zip', 'outside');
file_put_contents($outside . 'job/lock', '');
symlink($outside . 'job', rtrim(stage($directory, $id), '/'));
touch($outside . 'job', time() - 40 * 86400);
$before = array_map(fn($file) => [$file, filemtime($file)], glob($outside . 'job/*'));
check($export->run($id, 1) === ['status' => 'missing'] && $export->pending() === [] && $export->jobs() === [] && $export->clean() === 0, 'A linked job directory was used');
$export->stop($id, 'revoked');
clearstatcache();
check(array_map(fn($file) => [$file, filemtime($file)], glob($outside . 'job/*')) === $before && count($before) === 3 && is_link(rtrim(stage($directory, $id), '/')), 'A linked job directory was changed');
unlink(rtrim(stage($directory, $id), '/'));
// States with foreign tables, out-of-range counters or a malformed archive state are not used (and cleared up later).
$changes = [['tables' => ['contact', 'user']], ['tables' => []], ['tables' => ['contact', 'contact']], ['tables' => [['contact']]], ['table' => -1], ['table' => 99], ['rows' => '7'], ['last' => -3],
	['attempts' => 1.5], ['user' => 'admin'], ['user' => 0], ['entry' => 1], ['error' => ['x']], ['zip' => 'x'], ['zip' => ['offset' => '0', 'entries' => [], 'entry' => null]],
	['zip' => ['offset' => 0, 'entries' => [['name' => 'x', 'offset' => 0, 'time' => 1, 'size' => 1, 'compressed' => 1, 'crc' => 'x']], 'entry' => null]], ['zip' => ['offset' => 0, 'entries' => []]]];
foreach ($changes as $change) {
	$id = $export->start('csv', ['contact'], null, 42);
	store($directory, $id, $change + state($directory, $id));
	check($export->run($id, 1) === ['status' => 'missing'] && $export->pending() === [], 'Changed state was used: ' . json_encode($change));
	touch(stage($directory, $id), time() - DEEC_Export_Database::STALE - 1);
	clearstatcache();
	check($export->clean() === 1 && !is_dir(stage($directory, $id)), 'Changed state was not cleared up: ' . json_encode($change));
}
// The mark of the background processing: recent, a regular file in the export directory.
$exports = BASE_PATH . '/files/export/';
check(!DEEC_Export_Database::background($exports) && DEEC_Export_Database::beat($exports) && DEEC_Export_Database::background($exports), 'Background mark not recognized');
touch($exports . '.background', time() - 181);
check(!DEEC_Export_Database::background($exports), 'An old background mark counts');
unlink($exports . '.background');
symlink($outside . 'job/lock', $exports . '.background');
touch($outside . 'job/lock');
check(!DEEC_Export_Database::background($exports), 'A linked background mark counts');
unlink($exports . '.background');

// 11. The background processing (application/cli/database-export.php) in a mirror of the installation with its own
//     configuration and export directory: exports go on without the page, in the tenant of the job, only while the
//     administrator who started them administers the tenant; one run at a time; counters only in its output.
$mirror = $work . '/mirror/';
foreach (['application/cli', 'configs', 'files/export'] as $folder) mkdir($mirror . $folder, 0755, true);
foreach (['library', 'install'] as $folder) symlink($root . '/' . $folder, $mirror . $folder);
copy($root . '/application/cli/database-export.php', $mirror . 'application/cli/database-export.php');
file_put_contents($mirror . 'configs/database.ini', "[production]\nresources.db.adapter = pdo_mysql\nresources.db.params.host = localhost\nresources.db.params.unix_socket = \"$socket\"\n"
	. "resources.db.params.username = root\nresources.db.params.password = \"\"\nresources.db.params.dbname = dewawi_export_test\nresources.db.params.charset = utf8mb4\n");
$pdo->exec($schema['client']);
foreach ([7 => 0, 9 => 0, 11 => 1] as $tenant => $deleted) insert($pdo, 'client', ['id' => $tenant, 'company' => "Tenant $tenant", 'activated' => 1, 'deleted' => $deleted]);
foreach ([[42, 7, 1], [43, 9, 1], [44, 7, 0], [45, 11, 1], [46, 7, 1]] as [$user, $tenant, $admin]) insert($pdo, 'user', ['id' => $user, 'clientid' => $tenant, 'username' => "admin$user", 'password' => 'x', 'admin' => $admin, 'activated' => 1, 'deleted' => 0]);
$worker = function (string ...$arguments) use ($mirror): array {
	$process = proc_open(['php', '-d', 'memory_limit=128M', $mirror . 'application/cli/database-export.php', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	$output = stream_get_contents($pipes[1]);
	$errors = stream_get_contents($pipes[2]);
	return [proc_close($process), json_decode($output, true), $output, $errors];
};
$tenantExport = fn(int $tenant) => new DEEC_Export_Database($db, $mirror . 'files/export/' . (new DEEC_Directory())->getShortUrl($tenant) . '/', $tenant);
foreach ([7, 9, 11] as $tenant) mkdir($mirror . 'files/export/' . (new DEEC_Directory())->getShortUrl($tenant), 0755, true);
$own = $tenantExport(7);
$full = $own->start('csv', $tables, null, 42);
// Begun by a request in another time zone (the tenant's setting), finished by the worker in UTC: one consistent archive.
$zone = date_default_timezone_get();
date_default_timezone_set('Pacific/Kiritimati');
$own->run($full, 0.0);
date_default_timezone_set($zone);
check(is_file($mirror . 'files/export/7/0/7/.export-' . $full . '/export.zip'), 'Full export was not begun');
$table = $own->start('sql', ['emailmessage'], 'emailmessage', 46);
$legacy = $own->start('csv', ['contact'], 'contact');
$revoked = $own->start('sql', ['contact'], 'contact', 44);
$foreignJob = $tenantExport(9)->start('sql', ['shop', 'contact'], null, 43);
$deletedJob = $tenantExport(11)->start('csv', ['contact'], 'contact', 45);
$abandonedJob = $tenantExport(11)->start('csv', ['contact', 'shop'], null, 45);
$tenantExport(11)->run($abandonedJob, 0.0);
$abandonedPath = $mirror . 'files/export/1/1/11/.export-' . $abandonedJob . '/';
store(dirname($abandonedPath) . '/', $abandonedJob, ['updated' => time() - DEEC_Export_Database::STALE - 1] + json_decode(file_get_contents($abandonedPath . 'state.json'), true));
// A linked job directory in the tenant's export directory is left alone.
mkdir($outside . 'mirror', 0700);
file_put_contents($outside . 'mirror/state.json', '{}');
symlink($outside . 'mirror', $mirror . 'files/export/7/0/7/.export-' . str_repeat('a', 32));
[$code, $status, $output, $errors] = $worker('--mode=status');
check($code === 0 && $status === ['mode' => 'status', 'background' => false, 'pending' => 7] && $errors === '', 'Status of the background processing wrong: ' . $output . $errors);
check(count(glob($mirror . 'files/export/*/*/*/export-*.zip')) === 0, 'Status changed something');
// One run at a time: a held run lock of this database ends the next start without work.
$runLock = static fn(string $database): string => 'dewawi.export.' . substr(hash('sha256', $database), 0, 32);
$db->fetchOne('SELECT GET_LOCK(?, 0)', [$runLock((string)$db->fetchOne('SELECT DATABASE()'))]);
[$code, $status] = $worker('--mode=run');
check($code === 0 && $status === ['mode' => 'run', 'status' => 'busy'] && !is_file($mirror . 'files/export/.background'), 'Overlapping run was not refused');
$db->fetchOne('SELECT RELEASE_LOCK(?)', [$runLock((string)$db->fetchOne('SELECT DATABASE()'))]);
// The run of another installation on the same database server, or a lock under the former fixed name, does not stop
// this one: the first run below holds while both are held (VM-95).
check((int)$db->fetchOne('SELECT GET_LOCK(?, 0)', [$runLock('dewawi_other_installation')]) === 1 && (int)$db->fetchOne('SELECT GET_LOCK(?, 0)', ['dewawi-database-export']) === 1, 'Locks of another installation not taken');
// Several cron runs of at most ten seconds until nothing is left.
$runs = $steps = 0;
do {
	[$code, $status, $output, $errors] = $worker('--mode=run', '--seconds=10');
	check($code === 0 && ($status['status'] ?? null) === 'ok' && $errors === '' && !preg_match('~/|marker|Own|Foreign|@~', $output), 'Background run failed or printed details: ' . $output . $errors);
	check(array_keys($status) === ['mode', 'status', 'cleaned', 'steps', 'done', 'failed', 'revoked', 'waiting', 'errors'] && $status['errors'] === 0 && $status['failed'] === 0, 'Background run counters wrong: ' . $output);
	$runs++;
	$steps += $status['steps'];
	if ($runs === 1) check($status['cleaned'] === 1 && $status['revoked'] === 1 && $status['waiting'] === 1, 'First background run did not clear up, stop or leave jobs: ' . $output);
	if ($runs === 1) foreach([$runLock('dewawi_other_installation'), 'dewawi-database-export'] as $held) $db->fetchOne('SELECT RELEASE_LOCK(?)', [$held]);
} while ($status['steps'] > 0 && $runs < 20);
check(DEEC_Export_Database::background($mirror . 'files/export/'), 'Background run left no mark');
$published = fn(int $tenant, string $suffix) => glob($mirror . 'files/export/' . (new DEEC_Directory())->getShortUrl($tenant) . '/export-*-' . $suffix . '.zip');
check(count($published(7, 'csv')) === 1 && entries($published(7, 'csv')[0]) === $reference['csv'], 'Full export of the background processing differs');
check(count($published(7, 'emailmessage-sql')) === 1 && entries($published(7, 'emailmessage-sql')[0]) === ['export_emailmessage.sql' => $reference['sql']['export_emailmessage.sql']], 'Table export of the background processing differs');
$foreignEntries = entries($published(9, 'sql')[0] ?? '');
check(count($published(9, 'sql')) === 1 && str_contains($foreignEntries['export_shop.sql'], 'Foreign shop') && !str_contains(implode('', $foreignEntries), 'Own') && !str_contains(implode('', $foreignEntries), 'marker-'), 'Foreign tenant exported with other data or secrets');
$ownJobs = array_column($own->jobs(), 'error', 'id');
check(array_keys($ownJobs) === [$legacy, $revoked] || array_keys($ownJobs) === [$revoked, $legacy], 'Jobs left by the background processing wrong: ' . json_encode($ownJobs));
check(($ownJobs[$revoked] ?? '') === 'revoked' && array_key_exists($legacy, $ownJobs) && $ownJobs[$legacy] === null && count($published(7, 'contact-csv')) === 0, 'Revoked or earlier job was continued');
check(is_dir($mirror . 'files/export/1/1/11/.export-' . $deletedJob) && json_decode(file_get_contents($mirror . 'files/export/1/1/11/.export-' . $deletedJob . '/state.json'), true)['table'] === 0, 'Export of a deleted tenant went on');
check(json_decode(file_get_contents($abandonedPath . 'state.json'), true)['error'] === 'abandoned' && !is_file($abandonedPath . 'export.zip'), 'Abandoned export of a deleted tenant kept its archive');
check(file_get_contents($outside . 'mirror/state.json') === '{}' && count(scandir($outside . 'mirror')) === 3, 'Linked job directory was touched');
// The administrator of a running export loses the right while it runs: the next run stops it.
$id = $own->start('csv', $tables, null, 46);
$own->run($id, 0.0);
$pdo->exec('UPDATE user SET admin = 0 WHERE id = 46');
[$code, $status, $output] = $worker('--mode=run', '--seconds=10');
check($status['revoked'] === 1 && $status['steps'] === 0 && state($mirror . 'files/export/7/0/7/', $id)['error'] === 'revoked', 'Export of a former administrator went on: ' . $output);
// Invalid arguments and a call over the web server end without work.
foreach (['--mode=delete', '--seconds=5', '--seconds=99999', '--mode=run --seconds=10'] as $argument) {
	[$code, , $output, $errors] = $worker($argument);
	check($code === 1 && $output === '' && $errors === "Database export worker failed (arguments). Run with --help. No internal details emitted.\n", 'Invalid argument accepted: ' . $argument);
}

echo 'PASS: ' . $checks . ' checks; peak memory ' . round(memory_get_peak_usage(true) / 1048576, 1) . " MiB\n";
