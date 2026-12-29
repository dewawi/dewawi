<?php

// Run with: python3 tests/items/attribute-import-db.py (isolated MariaDB only).
if(PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if(!isset($argv[1]) || !str_starts_with($argv[1], '/tmp/dewawi-attribute-import-db-')) {
	echo "SKIP: start the isolated database with python3 tests/items/attribute-import-db.py\n";
	exit;
}

error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
set_include_path($root.'/library'.PATH_SEPARATOR.get_include_path());
spl_autoload_register(static function(string $class) use ($root): void {
	if($path = stream_resolve_include_path(str_replace('_', '/', $class).'.php')) {
		require_once $path;
		return;
	}
	$parts = explode('_', $class);
	if(count($parts) < 3) return;
	$module = array_shift($parts);
	$base = $module === 'Application' ? '/application/' : '/application/modules/'.strtolower($module).'/';
	$path = $root.$base.strtolower(array_shift($parts)).'s/'.implode('/', $parts).'.php';
	if(is_file($path)) require_once $path;
});

class AttributeImportAuditAdapter extends Zend_Db_Adapter_Pdo_Mysql
{
	public int $writes = 0;
	public function query($sql, $bind = [])
	{
		if(is_string($sql) && preg_match('/^\s*(INSERT|UPDATE|DELETE)\b/i', $sql)) $this->writes++;
		return parent::query($sql, $bind);
	}
}

function importAdapter(string $socket): Zend_Db_Adapter_Pdo_Mysql
{
	return new AttributeImportAuditAdapter(['host' => 'localhost', 'unix_socket' => $socket, 'username' => 'root', 'password' => '', 'dbname' => 'dewawi_attribute_import_test', 'charset' => 'utf8']);
}

function importText(Items_Model_DbTable_Itematr $model, string $csv, string $separator = ';', string $enclosure = '"'): array
{
	$stream = fopen('php://temp', 'w+');
	fwrite($stream, $csv);
	rewind($stream);
	try {
		return $model->importCsv($stream, $separator, $enclosure);
	} finally {
		fclose($stream);
	}
}

function importFixture(string $factor = '1,41', string $reference = '7'): string
{
	return "sku;title;value;description\nFORM_CALC;temperaturfaktor_20 / 30;$factor;\nFORM_CALC;referenzleistung;$reference;ZCE110\n";
}

class PausingAttributeImport extends Items_Model_DbTable_Itematr
{
	private bool $paused = false;
	public function create(array $data): int
	{
		$id = parent::create($data);
		if(!$this->paused) {
			$this->paused = true;
			echo "PAUSED\n";
			flush();
			if(trim((string)fgets(STDIN)) !== 'continue') throw new RuntimeException('Worker was not released');
		}
		return $id;
	}
}

$socket = $argv[1];
Zend_Registry::set('User', ['id' => 11]);
Zend_Registry::set('Client', ['id' => 7]);
if(isset($argv[2])) {
	$adapter = importAdapter($socket);
	Zend_Db_Table::setDefaultAdapter($adapter);
	$model = $argv[2] === 'pause' ? new PausingAttributeImport() : new Items_Model_DbTable_Itematr();
	if(isset($argv[3])) $model->setClientId((int)$argv[3]);
	echo "START\n";
	flush();
	importText($model, importFixture($argv[2] === 'pause' ? '1,50' : '1.41'));
	echo "DONE\n";
	exit;
}

$bootstrap = new PDO('mysql:unix_socket='.$socket, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$bootstrap->exec('CREATE DATABASE dewawi_attribute_import_test');
$bootstrap = null;
$adapter = importAdapter($socket);
Zend_Db_Table::setDefaultAdapter($adapter);
$schema = file_get_contents($root.'/install/config/structure.sql');
// The import page lists the latest imports of the tenant with the names of its accounts; the public inquiry reads the
// release of reference conditions (PIM-132 K4).
foreach(['item', 'itematr', 'itematrset', 'itematrcondition', 'category', 'client', 'user', 'productimportlog', 'productimportitem'] as $table) {
	if(!preg_match('/CREATE TABLE (IF NOT EXISTS )?`'.$table.'` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)) throw new RuntimeException('Missing schema for '.$table);
	$adapter->query($match[0]);
}
$adapter->insert('item', ['id' => 10, 'catid' => 0, 'sku' => 'ZCE110', 'title' => 'ZCE 110', 'shopid' => 120, 'shopcatid' => 20, 'shopenabled' => 1, 'clientid' => 7]);
$adapter->insert('item', ['id' => 11, 'catid' => 0, 'sku' => 'FOREIGN', 'shopid' => 121, 'clientid' => 8]);
$adapter->insert('category', ['id' => 20, 'parentid' => 0, 'type' => 'shop', 'title' => 'Devices', 'shopid' => 120, 'activated' => 1, 'clientid' => 7]);
$model = new Items_Model_DbTable_Itematr();
$checks = 0;
function checkImport(bool $condition, string $message): void
{
	global $checks;
	$checks++;
	if(!$condition) throw new RuntimeException($message);
}
function importSnapshot(): array
{
	global $adapter;
	return [$adapter->fetchAll('SELECT * FROM itematr ORDER BY id'), $adapter->fetchAll('SELECT * FROM itematrset ORDER BY id')];
}
function invalidImport(string $csv, string $message): void
{
	global $model, $adapter;
	$before = importSnapshot();
	$writes = $adapter->writes;
	try {
		importText($model, $csv);
		throw new RuntimeException('Invalid input accepted: '.$message);
	} catch(InvalidArgumentException $e) {
		checkImport(importSnapshot() === $before, 'Invalid input changed data: '.$message);
		checkImport($adapter->writes === $writes, 'Invalid input attempted a write before validation: '.$message);
	}
}

checkImport(importText($model, importFixture()) === ['created' => 2, 'updated' => 0, 'unchanged' => 0, 'removed' => 0], 'First import failed');
checkImport(count($model->getPositionsBySku('FORM_CALC')) === 2, 'First import row count differs');
checkImport($model->getPositionsBySku('FORM_CALC')[0]['parentid'] == 0, 'Historical parent ID changed');
importText($model, importFixture());
checkImport(count($model->getPositionsBySku('FORM_CALC')) === 2, 'Reimport duplicated rows');
importText($model, importFixture('0.69', '4,6000'));
$calc = $model->getPositionsBySku('FORM_CALC')->toArray();
checkImport(array_column($calc, 'value') === ['0.69', '4,6000'], 'Decimal values were rewritten');
checkImport(array_column($calc, 'title') === ['temperaturfaktor_20 / 30', 'referenzleistung'] && $calc[1]['description'] === 'ZCE110', 'Calculation keys or device mapping changed');

$adapter->insert('itematr', ['parentid' => 0, 'atrsetid' => 0, 'sku' => 'OTHER', 'title' => 'Keep', 'value' => 'old', 'ordering' => 99, 'clientid' => 7]);
$otherId = (int)$adapter->lastInsertId();
$adapter->insert('itematr', ['parentid' => 10, 'atrsetid' => 0, 'sku' => 'FORM_CALC', 'title' => 'Keep attached', 'ordering' => 18, 'clientid' => 7]);
$attachedId = (int)$adapter->lastInsertId();
$adapter->insert('itematr', ['parentid' => 0, 'atrsetid' => 0, 'sku' => 'FORM_CALC', 'title' => 'referenzleistung', 'value' => '999', 'description' => 'FOREIGN', 'clientid' => 8]);
$foreignBefore = $adapter->fetchAll('SELECT * FROM itematr WHERE clientid = 8');
$otherBefore = $adapter->fetchRow('SELECT * FROM itematr WHERE id = ?', [$otherId]);
$attachedBefore = $adapter->fetchRow('SELECT * FROM itematr WHERE id = ?', [$attachedId]);
importText($model, importFixture());
checkImport($otherBefore === $adapter->fetchRow('SELECT * FROM itematr WHERE id = ?', [$otherId]), 'Parentless unrelated attribute or ordering changed');
checkImport($attachedBefore === $adapter->fetchRow('SELECT * FROM itematr WHERE id = ?', [$attachedId]), 'Attached FORM_CALC was replaced');
checkImport($foreignBefore === $adapter->fetchAll('SELECT * FROM itematr WHERE clientid = 8'), 'Another tenant changed');

foreach([
	'' => 'empty file',
	"sku;title\n" => 'header only',
	"sku;value\nFORM_CALC;1\n" => 'missing title column',
	"sku;title;title\nFORM_CALC;one;two\n" => 'duplicate header',
	"sku;title;value\nFORM_CALC;key;1\n" => 'missing description column',
	"sku;title;value;description\nFORM_CALC;;1;\n" => 'missing title',
	"sku;title;value;description\nFORM_CALC;key;;\n" => 'missing value',
	importFixture('1.2.3') => 'invalid decimal',
	importFixture('1,2invalid') => 'decimal suffix',
	importFixture('1e309') => 'non-finite number',
	"sku;title;value;description\nFORM_CALC;referenzleistung;7;\n" => 'missing reference description',
	importFixture()."FORM_CALC;referenzleistung;8;ZCE110\n" => 'duplicate reference with different value',
	importFixture()."FORM_CALC;temperaturfaktor_20 / 30;9;\n" => 'duplicate factor',
	importFixture()."FORM_CALC;key;1\n" => 'short row',
	importFixture()."FORM_CALC;key;1;;extra\n" => 'long row',
	importFixture()."FORM_CALC;\"unterminated;1;\n" => 'unterminated quote',
	importFixture()."FORM_CALC;bad\"quote;1;\n" => 'unescaped quote',
	importFixture()."FOREIGN;title;value;description\n" => 'foreign item SKU',
	importFixture()."MISSING;title;value;description\n" => 'unknown item SKU',
	importFixture()."FORM_CALC;".str_repeat('x', 256).";1;\n" => 'title too long',
	importFixture()."FORM_CALC;key;1;".str_repeat('x', 65536)."\n" => 'description too long',
	importFixture()."FORM_CALC;key;1;invalid\xFF\n" => 'invalid encoding',
	importFixture()."FORM_CALC;key;1;unsupported \u{1F600}\n" => 'unsupported schema character',
] as $csv => $message) invalidImport($csv, $message);

$before = importSnapshot();
try {
	$model->addPosition(['parentid' => 0, 'sku' => 'FORM_CALC']);
	throw new RuntimeException('General parent check was relaxed');
} catch(InvalidArgumentException $e) {
	checkImport(importSnapshot() === $before, 'Parent check wrote data');
}

// Verify ordinary attributes, groups, placeholders, optional values and discount compatibility.
$adapter->insert('itematr', ['parentid' => 10, 'atrsetid' => 0, 'sku' => 'ZCE110', 'title' => 'old', 'description' => 'replacement', 'clientid' => 7]);
$mixed = "sku;title;value;description;set;price;dewawidiscount;quantity\nZCE110;Color;blue;#old#;Technical;12,50;10;0\nZCE110;Size;large;Size description;Dimensions;1.25;;2,5\nZCE110;Ungrouped;;;;;;\nFORM_CALC;temperaturfaktor_20 / 30;1,41;;;;;\nFORM_CALC;referenzleistung;7;ZCE110;;;;\n";
$result = importText($model, $mixed);
// The FORM_CALC rows equal the stored generation and count as unchanged; the three item rows are new.
checkImport($result['created'] === 3 && $result['updated'] === 0 && $result['unchanged'] === 2, 'Mixed import row count differs: '.json_encode($result));
$normal = $model->getPositions(10)->toArray();
checkImport(count($normal) === 3 && $normal[0]['description'] === 'replacement', 'Ordinary attributes or placeholders changed');
checkImport($normal[0]['price'] === '11.2500' && $normal[0]['quantity'] === '0.0000' && $normal[1]['quantity'] === '2.5000', 'Ordinary decimals or discount changed');
$sets = (new Items_Model_DbTable_Itematrset())->getPositionSets(10)->toArray();
checkImport(array_column($sets, 'title') === ['Technical', 'Dimensions'] && (int)$normal[2]['atrsetid'] === 0, 'Attribute group mappings differ');
$repeatMixed = str_replace('#old#', 'replacement', $mixed);
importText($model, $repeatMixed);
checkImport(count($model->getPositions(10)) === 3 && count((new Items_Model_DbTable_Itematrset())->getPositionSets(10)) === 2, 'Mixed reimport duplicated groups or attributes');
invalidImport($repeatMixed."FORM_CALC;bad;invalid;;;;;\n", 'invalid mixed import');
invalidImport(str_replace('12,50', '0.12345', $repeatMixed), 'decimal precision loss');

$calcBefore = $adapter->fetchAll("SELECT * FROM itematr WHERE sku = 'FORM_CALC' ORDER BY id");
importText($model, "sku;title;description\nZCE110;Ordinary only;free text\n");
checkImport(count($model->getPositions(10)) === 1 && $model->getPositions(10)[0]['description'] === 'free text', 'Legacy ordinary-only CSV failed');
checkImport($calcBefore === $adapter->fetchAll("SELECT * FROM itematr WHERE sku = 'FORM_CALC' ORDER BY id"), 'Ordinary-only CSV replaced calculation fields');
importText($model, $repeatMixed);

// A database failure after set and ordinary attribute replacement must restore both tables. Identical lists are not
// rewritten, so each failure case changes the list it injects into.
$before = importSnapshot();
$adapter->query("CREATE TRIGGER fail_calc BEFORE INSERT ON itematr FOR EACH ROW BEGIN IF NEW.sku = 'FORM_CALC' AND NEW.title = 'referenzleistung' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected insert failure'; END IF; END");
try {
	importText($model, str_replace(['blue', ';1,41;'], ['red', ';1,42;'], $repeatMixed));
	throw new RuntimeException('Injected database failure did not run');
} catch(Zend_Db_Exception $e) {
	checkImport(str_contains($e->getMessage(), 'injected insert failure'), 'Unexpected database error');
	checkImport(importSnapshot() === $before, 'Insert failure did not fully roll back mixed import');
	checkImport(!$adapter->getConnection()->inTransaction(), 'Failed import left a transaction open');
} finally {
	$adapter->query('DROP TRIGGER fail_calc');
}
importText($model, $repeatMixed);
checkImport(count($model->getPositions(10)) === 3, 'Import after rollback failed or lock was leaked');

// The opposite row order must also restore FORM_CALC when an ordinary insert fails.
$before = importSnapshot();
$adapter->query("CREATE TRIGGER fail_normal BEFORE INSERT ON itematr FOR EACH ROW BEGIN IF NEW.sku = 'ZCE110' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected ordinary failure'; END IF; END");
try {
	importText($model, importFixture('1,42')."ZCE110;New attribute;new;description\n");
	throw new RuntimeException('Ordinary insert failure did not run');
} catch(Zend_Db_Exception $e) {
	checkImport(str_contains($e->getMessage(), 'injected ordinary failure') && importSnapshot() === $before, 'Ordinary insertion failed to restore FORM_CALC and groups');
} finally {
	$adapter->query('DROP TRIGGER fail_normal');
}
$adapter->query("CREATE TRIGGER fail_set BEFORE INSERT ON itematrset FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected group failure'");
try {
	importText($model, str_replace('Dimensions', 'Measures', $repeatMixed));
	throw new RuntimeException('Group insert failure did not run');
} catch(Zend_Db_Exception $e) {
	checkImport(str_contains($e->getMessage(), 'injected group failure') && importSnapshot() === $before, 'Group insertion failed to restore attributes and groups');
} finally {
	$adapter->query('DROP TRIGGER fail_set');
}

// Rows added outside the import have no item SKU or item ID. They keep their ID on the first re-import and get both filled
// in; the next re-import writes nothing. Each stored row is kept once, exact rows first; another stored SKU or item ID
// remains a different row.
$adapter->insert('item', ['id' => 12, 'catid' => 0, 'sku' => 'UIROW', 'title' => 'UI rows', 'shopid' => 0, 'clientid' => 7]);
$ui = static function(array $row) use ($adapter): int { $adapter->insert('itematr', $row + ['parentid' => 12, 'atrsetid' => 0, 'clientid' => 7]); return (int)$adapter->lastInsertId(); };
$first = $ui(['title' => 'Leistung', 'value' => '12', 'ordering' => 1]);
$second = $ui(['title' => 'Spannung', 'value' => '400', 'ordering' => 2, 'sku' => '', 'itemid' => 0]);
$uiCsv = "sku;title;value\nUIROW;Leistung;12\nUIROW;Spannung;400\n";
importText($model, $uiCsv);
$rows = $adapter->fetchAll('SELECT id, sku, itemid, ordering, deleted FROM itematr WHERE parentid = 12 ORDER BY id');
checkImport($rows === [['id' => (string)$first, 'sku' => 'UIROW', 'itemid' => '12', 'ordering' => '1', 'deleted' => '0'], ['id' => (string)$second, 'sku' => 'UIROW', 'itemid' => '12', 'ordering' => '2', 'deleted' => '0']], 'UI rows were not kept and filled: '.json_encode($rows));
$before = importSnapshot(); $writes = $adapter->writes;
importText($model, $uiCsv);
checkImport(importSnapshot() === $before && $adapter->writes === $writes, 'Filled UI rows were written again');
// Two stored rows equal to one incoming row: the exact one stays, the derived duplicate is removed with its history.
$duplicate = $ui(['title' => 'Leistung', 'value' => '12', 'ordering' => 3]);
importText($model, $uiCsv);
$active = array_column($adapter->fetchAll('SELECT id FROM itematr WHERE parentid = 12 AND deleted = 0 ORDER BY id'), 'id');
checkImport($active === [(string)$first, (string)$second] && (int)$adapter->fetchOne('SELECT deleted FROM itematr WHERE id = ?', [$duplicate]) === 1, 'Duplicate UI row matched twice or replaced the exact row: '.json_encode($active));
// A different stored SKU or item ID is never treated as the item's own.
$adapter->update('itematr', ['sku' => 'OTHER'], ['id = ?' => $first]);
$adapter->update('itematr', ['itemid' => 99], ['id = ?' => $second]);
importText($model, $uiCsv);
$active = array_column($adapter->fetchAll('SELECT id FROM itematr WHERE parentid = 12 AND deleted = 0 ORDER BY id'), 'id');
checkImport(!array_intersect($active, [(string)$first, (string)$second]) && count($active) === 2, 'A different stored SKU or item ID was kept: '.json_encode($active));

// Fail closed for installations whose existing tables are not transactional.
$adapter->query('ALTER TABLE itematrset ENGINE=MyISAM');
$before = importSnapshot();
try {
	importText($model, importFixture());
	throw new RuntimeException('Nontransactional table accepted');
} catch(RuntimeException $e) {
	checkImport(str_contains($e->getMessage(), 'requires transactional'), 'Unexpected storage-engine error');
	checkImport(importSnapshot() === $before, 'Storage-engine rejection changed data');
} finally {
	$adapter->query('ALTER TABLE itematrset ENGINE=InnoDB');
}

// Exercise the real public model and unchanged calculation controller with imported data.
require_once $root.'/application/modules/shops/controllers/InquiryController.php';
class ImportedInquiryController extends Shops_InquiryController
{
	public function init() {}
	public function suggestions(): array
	{
		return $this->calculateSuggestions([['name' => 'temperaturfaktor', 'calculate' => ['target' => 'vorlauf_temp / umgebung_temp_max', 'reference' => 'referenzleistung', 'tolerance' => '0,1']]], ['vorlauf_temp' => '20', 'umgebung_temp_max' => '30', 'kuehlleistung' => '9,8']);
	}
}
Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => 120, 'clientid' => 7]));
$controller = new ImportedInquiryController(new Zend_Controller_Request_Simple(), new Zend_Controller_Response_Http());
$suggestions = $controller->suggestions();
checkImport(count($suggestions) === 1 && $suggestions[0]['description'] === 'ZCE110' && $suggestions[0]['value'] === 9.87, 'Imported data broke public device selection');
$adapter->update('category', ['activated' => 0], 'id = 20');
checkImport($controller->suggestions() === [], 'Public category access was bypassed');
$adapter->update('category', ['activated' => 1], 'id = 20');

// CSV formats and ownership columns from legacy exports remain safe.
importText($model, "\xEF\xBB\xBF\"sku\",\"title\",\"value\",\"description\",\"clientid\",\"parentid\",\"id\"\r\n\"FORM_CALC\",\"custom_key -5 / 30\",\"0,69000\",\"\",\"8\",\"11\",\"1\"\r\n", ',');
$row = $model->getPositionsBySku('FORM_CALC')[0];
checkImport($row['value'] === '0,69000' && $row['title'] === 'custom_key -5 / 30' && (int)$row['clientid'] === 7 && (int)$row['parentid'] === 0, 'Legacy export keys or ownership changed');
importText($model, "sku;title;value;description\n'FORM_CALC';'quoted_key';'0.69';'device; with ''quote''\nline'\n", ';', "'");
checkImport($model->getPositionsBySku('FORM_CALC')[0]['description'] === "device; with 'quote'\nline", 'Quoted multiline description changed');
importText($model, importFixture());

function startImportWorker(string $mode, int $clientId = 7): array
{
	global $socket;
	$process = proc_open([PHP_BINARY, __FILE__, $socket, $mode, (string)$clientId], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
	if(!is_resource($process)) throw new RuntimeException('Worker could not start');
	stream_set_timeout($pipes[1], 15);
	checkImport(trim((string)fgets($pipes[1])) === 'START', 'Worker did not start');
	return [$process, $pipes];
}
function finishImportWorker(array $worker): void
{
	[$process, $pipes] = $worker;
	fclose($pipes[0]);
	$output = stream_get_contents($pipes[1]);
	$error = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	checkImport(proc_close($process) === 0 && str_contains($output, 'DONE'), 'Worker failed: '.$output.$error);
}

$workerA = startImportWorker('pause');
checkImport(trim((string)fgets($workerA[1][1])) === 'PAUSED', 'First import did not pause after insert');
$reader = importAdapter($socket);
$publicReader = new Shops_Model_DbTable_Itematr(['db' => $reader]);
checkImport(count($publicReader->getPositionsBySku('FORM_CALC')) === 2 && $publicReader->getPositionsBySku('FORM_CALC')[0]['value'] === '1,41', 'Reader observed uncommitted deletion or partial insertion');
$reader->beginTransaction();
checkImport($publicReader->getPositionsBySkuAndTitle('FORM_CALC', 'temperaturfaktor_20 / 30')[0]['value'] === '1,41', 'Reader initial snapshot differs');
$workerB = startImportWorker('replace');
$readPipes = [$workerB[1][1]];
$writePipes = $exceptPipes = [];
checkImport(stream_select($readPipes, $writePipes, $exceptPipes, 0, 300000) === 0 && proc_get_status($workerB[0])['running'], 'Concurrent import bypassed tenant lock');
fwrite($workerA[1][0], "continue\n");
finishImportWorker($workerA);
finishImportWorker($workerB);
checkImport($publicReader->getPositionsBySkuAndTitle('FORM_CALC', 'referenzleistung')[0]['value'] === '7', 'Repeatable-read Inquiry snapshot changed');
checkImport($publicReader->getPositionsBySkuAndTitle('FORM_CALC', 'temperaturfaktor_20 / 30')[0]['value'] === '1,41', 'Reader lost its earlier generation');
$reader->commit();
checkImport(count($publicReader->getPositionsBySku('FORM_CALC')) === 2 && $publicReader->getPositionsBySku('FORM_CALC')[0]['value'] === '1.41', 'Concurrent replacement produced mixed rows or duplicates');
checkImport(count($controller->suggestions()) === 1, 'Inquiry failed after concurrent replacement');

// Autocommit gives a snapshot per query, not per multi-query calculation.
$targetBeforeCommit = $publicReader->getPositionsBySkuAndTitle('FORM_CALC', 'temperaturfaktor_20 / 30')[0]['value'];
importText($model, importFixture('0.69', '14.3'));
$referenceAfterCommit = $publicReader->getPositionsBySkuAndTitle('FORM_CALC', 'referenzleistung')[0]['value'];
checkImport($targetBeforeCommit === '1.41' && $referenceAfterCommit === '14.3', 'Autocommit snapshot boundary differs');
checkImport(count($publicReader->getPositionsBySku('FORM_CALC')) === 2, 'Autocommit reader observed an incomplete committed dataset');

// Serialize concurrent first imports as well, without existing rows to lock.
$workerA = startImportWorker('pause', 9);
checkImport(trim((string)fgets($workerA[1][1])) === 'PAUSED', 'First-import worker did not pause');
$workerB = startImportWorker('replace', 9);
fwrite($workerA[1][0], "continue\n");
finishImportWorker($workerA);
finishImportWorker($workerB);
checkImport((int)$adapter->fetchOne("SELECT COUNT(*) FROM itematr WHERE clientid = 9 AND sku = 'FORM_CALC'") === 2, 'Concurrent first imports duplicated data');
checkImport($foreignBefore === $adapter->fetchAll('SELECT * FROM itematr WHERE clientid = 8'), 'Foreign tenant changed during regression suite');

// PD-02 P1: identity, data type and visibility columns. Rows pair with stored attributes by key, else by group and title.
$adapter->insert('item', ['id' => 30, 'catid' => 0, 'sku' => 'P1-A', 'title' => 'P1 A', 'shopid' => 0, 'clientid' => 7]);
// $ai reads the file as an AI export (manifest profile ai): literal texts, values written anew from AI.
function exchangeImport(string $csv, string $mode = 'add', bool $keepInternal = false, bool $ai = false): array
{
	global $model, $adapter;
	$stream = fopen('php://temp', 'w+');
	fwrite($stream, $csv);
	rewind($stream);
	$validation = new Items_Service_ImportValidation();
	try {
		$rows = Items_Service_CsvImport::read($stream, ';', '"', ['sku', 'title'], $validation);
		return Items_Service_CsvImport::transaction($adapter, 7, ['itematr', 'itematrset'], static function() use ($model, $rows, $validation, $mode, $keepInternal, $ai): array {
			$attributes = $model->prepareImport($rows, null, $validation, !$ai, $mode, [], $ai);
			return ['result' => $model->saveImport($attributes, [], $mode, $keepInternal), 'notices' => array_column($validation->notices()['notices'], 'reason')];
		});
	} finally {
		fclose($stream);
	}
}
function exchangeRefused(string $csv, array $reasons, string $mode = 'add', bool $ai = false): void
{
	global $adapter;
	$before = importSnapshot();
	$writes = $adapter->writes;
	try {
		exchangeImport($csv, $mode, false, $ai);
		throw new RuntimeException('P1 row accepted: '.implode(', ', $reasons));
	} catch(Items_Service_ImportValidation $e) {
		$found = array_values(array_unique(array_column($e->report()['errors'], 'reason')));
		checkImport($found === $reasons, 'P1 refusal reasons: '.json_encode($found).' instead of '.json_encode($reasons));
		checkImport(importSnapshot() === $before && $adapter->writes === $writes, 'Refused P1 file wrote data: '.implode(', ', $reasons));
	}
}
function exchangeRows(): array
{
	global $adapter;
	return $adapter->fetchAll('SELECT a.id, a.title, a.value, a.attrkey, a.instancekey, a.datatype, a.unitcode, a.visibility, a.ordering, a.deleted, s.title AS grp, s.visibility AS setvisibility FROM itematr a LEFT JOIN itematrset s ON s.id = a.atrsetid WHERE a.clientid = 7 AND a.parentid = 30 ORDER BY a.deleted, a.ordering, a.id');
}
$head = "sku;set;title;value;attrkey;instancekey;datatype;unitcode;visibility;setvisibility\n";
$first = exchangeImport($head."P1-A;Technik;Kältemittel;R290;refrigerant;;text;;public;documents\nP1-A;Technik;Leistung;12,5;power;;number;kW;;\n");
$rows = exchangeRows();
checkImport($first['result'] === ['created' => 2, 'updated' => 0, 'unchanged' => 0, 'removed' => 0], 'P1 first import: '.json_encode($first));
checkImport(array_column($rows, 'attrkey') === ['refrigerant', 'power'] && $rows[1]['value'] === '12.5' && $rows[1]['datatype'] === 'number' && $rows[1]['unitcode'] === 'kW' && $rows[0]['unitcode'] === null && $rows[0]['visibility'] === 'public' && $rows[1]['visibility'] === null && $rows[0]['setvisibility'] === 'documents', 'P1 columns not stored as normalized: '.json_encode($rows));
checkImport(exchangeImport($head."P1-A;Technik;Kältemittel;R290;refrigerant;;text;;public;documents\nP1-A;Technik;Leistung;12.5;power;;number;kW;;\n")['result']['unchanged'] === 2 && exchangeRows() === $rows, 'P1 re-import of the same values wrote');
// A file without the P1 columns keeps them; a changed value is a new row with the same identity in the same place.
$changed = exchangeImport("sku;set;title;value\nP1-A;Technik;Leistung;13\n");
$after = exchangeRows();
checkImport($changed['result']['created'] === 1 && $changed['result']['removed'] === 1, 'P1 value change counts: '.json_encode($changed));
checkImport($after[1]['attrkey'] === 'power' && $after[1]['datatype'] === 'number' && $after[1]['unitcode'] === 'kW' && $after[1]['value'] === '13' && (int)$after[1]['ordering'] === (int)$rows[1]['ordering'] && $after[2]['id'] === $rows[1]['id'] && (int)$after[2]['deleted'] === 1, 'P1 changed value lost identity or place: '.json_encode($after));
checkImport($after[0]['setvisibility'] === 'documents', 'P1 file without setvisibility changed the group level');
// The stored data type checks a value without a datatype column.
exchangeRefused("sku;set;title;value\nP1-A;Technik;Leistung;1.250\n", ['attribute_number_ambiguous']);
// A keyed row is found by its key under another title and keeps its place; titles read by the selection stay.
$renamed = exchangeImport("sku;set;title;value;attrkey\nP1-A;Technik;Kälteleistung;13;power\n");
$after = exchangeRows();
checkImport($renamed['result']['created'] === 1 && $after[1]['title'] === 'Kälteleistung' && $after[1]['attrkey'] === 'power' && (int)$after[1]['ordering'] === (int)$rows[1]['ordering'] && count(array_filter($after, static fn($row) => !$row['deleted'])) === 2, 'P1 keyed title change: '.json_encode($after));
exchangeRefused("sku;set;title;value;attrkey\nP1-A;Technik;Kältemittel neu;R290;refrigerant\n", ['attribute_title_exact']);
// A key given to the only keyless attribute of its group and title is set in place.
$adapter->insert('itematr', ['parentid' => 30, 'itemid' => 30, 'atrsetid' => $adapter->fetchOne("SELECT id FROM itematrset WHERE parentid = 30 AND title = 'Technik'"), 'sku' => 'P1-A', 'title' => 'Gewicht', 'value' => '40', 'ordering' => 9, 'clientid' => 7]);
$weight = (int)$adapter->lastInsertId();
$keyed = exchangeImport("sku;set;title;value;attrkey\nP1-A;Technik;Gewicht;40;weight\n");
$row = $adapter->fetchRow('SELECT * FROM itematr WHERE id = ?', [$weight]);
checkImport($keyed['notices'] === ['attribute_key_set'] && $keyed['result']['updated'] === 1 && $row['attrkey'] === 'weight' && (int)$row['deleted'] === 0, 'P1 key not set in place: '.json_encode([$keyed, $row]));
foreach(['rot', 'blau'] as $index => $colour) $adapter->insert('itematr', ['parentid' => 30, 'itemid' => 30, 'atrsetid' => 0, 'sku' => 'P1-A', 'title' => 'Farbe', 'value' => $colour, 'ordering' => 20 + $index, 'clientid' => 7]);
exchangeRefused("sku;title;value;attrkey\nP1-A;Farbe;rot;colour\n", ['attribute_key_ambiguous']);
exchangeRefused("sku;title;value;attrkey\nP1-A;Farbe;rot;colour\nP1-A;Farbe;blau;\n", ['attribute_key_mixed']);
exchangeRefused("sku;title;value;attrkey\nP1-A;Länge;1;length\nP1-A;Breite;2;length\n", ['attribute_identity_duplicate']);
exchangeRefused("sku;set;title;value;attrkey;instancekey\nP1-A;Technik;Gewicht;41;mass;\nP1-A;Technik;Gewicht;42;weight;x\n", ['attribute_identity_change']);
// Changing the key of a stored attribute is removing and adding: only replacing does that.
$adapter->insert('item', ['id' => 31, 'catid' => 0, 'sku' => 'P1-B', 'title' => 'P1 B', 'shopid' => 0, 'clientid' => 7]);
exchangeImport("sku;title;value;attrkey\nP1-B;Anschluss;A;port\n");
exchangeRefused("sku;title;value;attrkey\nP1-B;Anschluss;A;connection\n", ['attribute_identity_change']);
// Further keyless values of a keyed attribute get the next free instance; a stored unit of several identities is not
// matched by keyless rows.
$more = exchangeImport("sku;title;value\nP1-B;Anschluss;A\nP1-B;Anschluss;B\n");
$ports = $adapter->fetchAll("SELECT value, attrkey, instancekey FROM itematr WHERE clientid = 7 AND parentid = 31 AND deleted = 0 ORDER BY ordering, id");
checkImport($more['notices'] === ['attribute_instance_new'] && $ports === [['value' => 'A', 'attrkey' => 'port', 'instancekey' => null], ['value' => 'B', 'attrkey' => 'port', 'instancekey' => '2']], 'P1 next instance: '.json_encode([$more, $ports]));
exchangeRefused("sku;title;value\nP1-B;Anschluss;C\n", ['attribute_key_mixed']);
// Replacing keeps the identity of keyless rows and writes a changed keyed value after removing the stored one.
$replaced = exchangeImport("sku;title;value;attrkey;instancekey\nP1-B;Anschluss;C;port;\nP1-B;Anschluss;D;port;2\n", 'replace');
$ports = $adapter->fetchAll("SELECT value, attrkey, instancekey FROM itematr WHERE clientid = 7 AND parentid = 31 AND deleted = 0 ORDER BY ordering, id");
checkImport($replaced['result']['created'] === 2 && $replaced['result']['removed'] === 2 && $ports === [['value' => 'C', 'attrkey' => 'port', 'instancekey' => null], ['value' => 'D', 'attrkey' => 'port', 'instancekey' => '2']], 'P1 replace with keys: '.json_encode([$replaced, $ports]));
exchangeRefused("sku;title;value\nP1-B;Anschluss;E\n", ['attribute_key_mixed'], 'replace');
exchangeImport("sku;title;value;attrkey\nP1-B;Anschluss;C;port\n", 'replace');
$replaced = exchangeImport("sku;title;value\nP1-B;Anschluss;E\n", 'replace');
$ports = $adapter->fetchAll("SELECT value, attrkey, instancekey FROM itematr WHERE clientid = 7 AND parentid = 31 AND deleted = 0 ORDER BY ordering, id");
checkImport($ports === [['value' => 'E', 'attrkey' => 'port', 'instancekey' => null]], 'P1 replace without key columns lost the key: '.json_encode($ports));
exchangeImport("sku;title;value;attrkey\nP1-B;Anschluss;E;connection\n", 'replace');
checkImport($adapter->fetchCol("SELECT attrkey FROM itematr WHERE clientid = 7 AND parentid = 31 AND deleted = 0") === ['connection'], 'P1 replace did not change the key');
// Two keys may not take the same keyless row.
$adapter->insert('itematr', ['parentid' => 31, 'itemid' => 31, 'atrsetid' => 0, 'sku' => 'P1-B', 'title' => 'Höhe', 'value' => '5', 'ordering' => 30, 'clientid' => 7]);
exchangeRefused("sku;title;value;attrkey\nP1-B;Höhe;5;height\nP1-B;Höhe;6;height_max\n", ['attribute_stored_twice']);
// Invalid cells refuse the row; nothing is written.
foreach([
	['P1-A;;Neu;abc;;;number;kW;;', 'attribute_number'], ['P1-A;;Neu;2;;;boolean;;;', 'attribute_boolean'], ['P1-A;;Neu;1;;;float;;;', 'attribute_datatype'],
	['P1-A;;Neu;1;;;;;secret;', 'attribute_visibility'], ['P1-A;;Neu;1;Bad Key;;;;;', 'attribute_key'], ['P1-A;;Neu;1;;2;;;;', 'attribute_instance_without_key'],
	['P1-A;;Neu;1;new;Bad Instance;;;;', 'attribute_instance'], ['P1-A;;Neu;1;;;;;;public', 'attribute_set_visibility_without_set'], ['P1-A;Technik;Neu;1;;;;;;secret', 'attribute_visibility'],
	['P1-A;;Neu;1;;;number;kw;;', 'attribute_unit'], ['P1-A;;Neu;1;;;number;;;', 'attribute_unit_missing'],
] as [$line, $reason]) exchangeRefused($head.$line."\n", [$reason]);
exchangeRefused($head."P1-A;Technik;Neu;1;;;;;;public\nP1-A;Technik;Neu2;1;;;;;;internal\n", ['attribute_set_visibility_conflict']);
exchangeRefused("sku;title;value;description;attrkey\nFORM_CALC;faktor;1;;factor\n", ['attribute_formcalc']);
exchangeRefused("sku;title;value;description;unitcode\nFORM_CALC;faktor;1;;kW\n", ['attribute_formcalc']);
// PD-02 P2: an empty unit cell keeps the stored unit; a stored text made a number needs one. A number stored without a unit
// (before units existed) reads back unchanged with a notice, and a unit is set or changed by the file.
$power = $adapter->fetchRow("SELECT id, unitcode FROM itematr WHERE clientid = 7 AND parentid = 30 AND attrkey = 'power' AND deleted = 0");
checkImport($power['unitcode'] === 'kW', 'P2 unit lost before the unit checks: '.json_encode($power));
$kept = exchangeImport("sku;set;title;value;attrkey;datatype;unitcode\nP1-A;Technik;Kälteleistung;13;power;number;\n");
checkImport($kept['result']['unchanged'] >= 1 && $kept['notices'] === [] && $adapter->fetchOne('SELECT unitcode FROM itematr WHERE id = ?', [$power['id']]) === 'kW', 'P2 empty unit cell did not keep the unit: '.json_encode($kept));
exchangeRefused("sku;set;title;value;attrkey;datatype\nP1-A;Technik;Kältemittel;290;refrigerant;number\n", ['attribute_unit_missing']);
$adapter->update('itematr', ['unitcode' => null], ['id = ?' => $power['id']]);
$legacy = exchangeImport("sku;set;title;value;attrkey;datatype;unitcode\nP1-A;Technik;Kälteleistung;13;power;number;\n");
checkImport($legacy['result']['unchanged'] >= 1 && $legacy['notices'] === ['attribute_unit_missing'] && $adapter->fetchOne('SELECT unitcode FROM itematr WHERE id = ?', [$power['id']]) === null, 'P2 stored number without unit not kept with a notice: '.json_encode($legacy));
$unit = exchangeImport("sku;set;title;value;attrkey;unitcode\nP1-A;Technik;Kälteleistung;13;power;W\n");
checkImport($unit['result']['updated'] + $unit['result']['created'] === 1 && $unit['notices'] === [] && $adapter->fetchOne("SELECT unitcode FROM itematr WHERE clientid = 7 AND parentid = 30 AND attrkey = 'power' AND deleted = 0") === 'W', 'P2 unit not set by the file: '.json_encode($unit));
// PD-02 P3: reference condition and source data set by their references key@revision, never by id. Only a usable condition
// of the tenant and an approved data set bound to the item count, only for keyed values and only with the right to see
// technical data. An empty cell keeps them, also for the new row of a changed value, which never takes the check or the
// document source along. Origin and check of the full export are read without effect.
foreach(['technicaldataset', 'itemtechnicalprofile', 'permission'] as $table) {
	if(!preg_match('/CREATE TABLE (IF NOT EXISTS )?`'.$table.'` \(.*?\) ENGINE=InnoDB[^;]*;/s', $schema, $match)) throw new RuntimeException('Missing schema for '.$table);
	$adapter->query($match[0]);
}
$clients = array_values(array_filter([7, 8], static fn(int $client): bool => !$adapter->fetchOne('SELECT id FROM client WHERE id = ?', [$client])));
foreach($clients as $client) $adapter->insert('client', ['id' => $client]);
foreach([[70, 7, 1, 0], [71, 7, 2, 1], [72, 8, 3, 0]] as [$id, $client, $revision, $deleted]) $adapter->insert('itematrcondition', ['id' => $id, 'clientid' => $client, 'conditionkey' => 'a35_w7', 'revision' => $revision,
	'kind' => 'rating_point_air_water', 'title' => 'A35/W7', 'parameters_json' => '{"mode":"cooling","air_in":"35","water_out":"7"}', 'deleted' => $deleted, 'created' => '2026-12-26 10:00:00', 'createdby' => 1]);
foreach([[80, 7, 'ds-a', 'approved', null], [81, 7, 'ds-c', 'approved', 34], [82, 7, 'ds-draft', 'draft', 30], [83, 7, 'ds-w', 'approved', null], [84, 8, 'ds-a', 'approved', 30]] as [$id, $client, $key, $status, $fileItem]) {
	$adapter->insert('technicaldataset', ['id' => $id, 'clientid' => $client, 'dataset_key' => $key, 'revision' => 1, 'dataset_type' => 'compressor', 'schema_version' => 1, 'source_json' => '{}',
		'payload_json' => json_encode(['record' => $fileItem === null ? [] : ['file_ref' => ['itemid' => $fileItem]]]), 'payload_sha256' => str_repeat('a', 64), 'status' => $status, 'created' => '2026-01-01 00:00:00', 'createdby' => 1]);
}
foreach([[90, 80, 'active'], [91, 83, 'withdrawn']] as [$id, $dataset, $status]) $adapter->insert('itemtechnicalprofile', ['id' => $id, 'clientid' => 7, 'profile_key' => 'p'.$id, 'revision' => 1, 'itemid' => 30, 'datasetid' => $dataset,
	'role' => 'compressor', 'binding_json' => '{}', 'binding_sha256' => str_repeat('b', 64), 'status' => $status, 'created' => '2026-01-01 00:00:00', 'createdby' => 1]);
$adapter->insert('permission', ['userid' => 11, 'clientid' => 7, 'items' => json_encode(['item' => ['view', 'edit'], 'technicaldataset' => ['view']])]);
$user = Zend_Registry::get('User');
Zend_Registry::set('User', ['id' => 11, 'clientid' => 7]);
$powerRow = static fn(): array => $adapter->fetchRow("SELECT * FROM itematr WHERE clientid = 7 AND parentid = 30 AND attrkey = 'power' AND deleted = 0");
$powerValue = $powerRow()['value'];
$referenced = exchangeImport("sku;set;title;value;attrkey;condition;sourcedataset\nP1-A;Technik;Kälteleistung;$powerValue;power; a35_w7@1 ;ds-a@1\n");
$stored = $powerRow();
checkImport((int)$stored['conditionid'] === 70 && (int)$stored['sourcedatasetid'] === 80 && $stored['origin'] === 'import' && $stored['reviewed'] === null, 'P3 references not stored by id: '.json_encode([$referenced, $stored]));
// The checked value with a document source changes: the new row keeps condition and data set, not the check or the document.
$adapter->update('itematr', ['reviewed' => '2026-12-26 09:00:00', 'reviewedby' => 11, 'reviewhash' => Items_Service_AttributeReview::hash($stored), 'sourceclientid' => 7, 'sourceversionid' => 5, 'sourcepage' => 3], ['id = ?' => $stored['id']]);
checkImport(exchangeImport("sku;set;title;value;attrkey;condition;sourcedataset\nP1-A;Technik;Kälteleistung;$powerValue;power;;\n")['result']['unchanged'] >= 1 && $powerRow()['id'] === $stored['id'] && $powerRow()['reviewed'] !== null, 'P3 empty reference cells changed the value or its check');
$changed = exchangeImport("sku;set;title;value;attrkey\nP1-A;Technik;Kälteleistung;14;power\n");
$new = $powerRow();
checkImport($new['id'] !== $stored['id'] && $new['value'] === '14' && (int)$new['conditionid'] === 70 && (int)$new['sourcedatasetid'] === 80 && $new['reviewed'] === null && $new['reviewedby'] === null && $new['reviewhash'] === null
	&& $new['sourceclientid'] === null && $new['sourceversionid'] === null && $new['sourcepage'] === null && $new['origin'] === 'import', 'P3 new row of a changed value (N5): '.json_encode([$changed, $new]));
// Replacing keeps the checked row when it stays the same; a changed condition is a new row without the check.
exchangeImport("sku;set;title;value;attrkey\nP1-A;Technik;Kälteleistung;14;power\n", 'replace');
$adapter->update('itematr', ['reviewed' => '2026-12-26 09:00:00', 'reviewedby' => 11, 'reviewhash' => Items_Service_AttributeReview::hash($powerRow())], ['id = ?' => $powerRow()['id']]);
exchangeImport("sku;set;title;value;attrkey;condition\nP1-A;Technik;Kälteleistung;14;power;a35_w7@1\n", 'replace');
checkImport(Items_Service_AttributeReview::state($powerRow()) === 'checked', 'P3 unchanged reference lost the check');
// Another revision of the stored condition is switched on the conditions page, never by a file (PIM-132 E-6).
$adapter->update('itematrcondition', ['deleted' => 0], 'id = 71');
foreach(['add', 'replace'] as $mode) exchangeRefused("sku;set;title;value;attrkey;condition\nP1-A;Technik;Kälteleistung;14;power;a35_w7@2\n", ['attribute_condition_revision'], $mode);
checkImport((int)$powerRow()['conditionid'] === 70 && Items_Service_AttributeReview::state($powerRow()) === 'checked', 'P3 revision changed by a file: '.json_encode($powerRow()));
$adapter->update('itematrcondition', ['deleted' => 1], 'id = 71');
// One key at several operating points (E-6): each point is its own value without instance; a file row changes only the
// value of its point, a row without condition is ambiguous beside them, and replacing with another point is a new row.
$adapter->insert('itematrcondition', ['id' => 73, 'clientid' => 7, 'conditionkey' => 'a7_w35', 'revision' => 1, 'kind' => 'rating_point_air_water', 'title' => 'A7/W35',
	'parameters_json' => '{"mode":"heating","air_in":"7","water_out":"35"}', 'deleted' => 0, 'created' => '2026-12-26 10:00:00', 'createdby' => 1]);
$adapter->insert('itematrcondition', ['id' => 74, 'clientid' => 7, 'conditionkey' => 'a2_w35', 'revision' => 1, 'kind' => 'rating_point_air_water', 'title' => 'A2/W35',
	'parameters_json' => '{"mode":"heating","air_in":"2","water_out":"35"}', 'deleted' => 0, 'created' => '2026-12-26 10:00:00', 'createdby' => 1]);
$points = static fn(): array => $adapter->fetchPairs("SELECT conditionid, CONCAT(value, '/', COALESCE(instancekey, '-')) FROM itematr WHERE clientid = 7 AND parentid = 30 AND attrkey = 'power' AND deleted = 0 ORDER BY conditionid");
$checkedRow = $powerRow();
$added = exchangeImport("sku;set;title;value;attrkey;condition\nP1-A;Technik;Kälteleistung;9;power;a7_w35@1\nP1-A;Technik;Kälteleistung;8;power;a2_w35@1\n");
checkImport($added['result']['created'] === 2 && $points() === ['70' => '14/-', '73' => '9/-', '74' => '8/-'], 'E-6 points of one key: '.json_encode([$added, $points()]));
checkImport($adapter->fetchRow('SELECT id, reviewed FROM itematr WHERE id = ?', [$checkedRow['id']]) === ['id' => $checkedRow['id'], 'reviewed' => $checkedRow['reviewed']] && Items_Service_AttributeReview::state($adapter->fetchRow('SELECT * FROM itematr WHERE id = ?', [$checkedRow['id']])) === 'checked', 'E-6 another point changed the checked value');
$again = exchangeImport("sku;set;title;value;attrkey;condition\nP1-A;Technik;Kälteleistung;10;power;a7_w35@1\n");
checkImport($points() === ['70' => '14/-', '73' => '10/-', '74' => '8/-'] && $again['result']['created'] === 1, 'E-6 a point overwrote another: '.json_encode([$again, $points()]));
exchangeRefused("sku;set;title;value;attrkey\nP1-A;Technik;Kälteleistung;15;power\n", ['attribute_condition_ambiguous']);
exchangeRefused("sku;set;title;value;attrkey;condition\nP1-A;Technik;Kälteleistung;15;power;\n", ['attribute_condition_ambiguous']);
exchangeRefused("sku;set;title;value;attrkey;condition\nP1-A;Technik;Kälteleistung;15;power;a7_w35@1\nP1-A;Technik;Kälteleistung;16;power;\n", ['attribute_condition_ambiguous']);
exchangeRefused("sku;set;title;value;attrkey;condition\nP1-A;Technik;Kälteleistung;15;power;a7_w35@1\nP1-A;Technik;Kälteleistung;16;power;a7_w35@1\n", ['attribute_identity_duplicate']);
// The same value at two points is two rows, not a duplicate.
$same = exchangeImport("sku;set;title;value;attrkey;condition\nP1-A;Technik;Kälteleistung;8;power;a7_w35@1\nP1-A;Technik;Kälteleistung;8;power;a2_w35@1\n");
checkImport($points() === ['70' => '14/-', '73' => '8/-', '74' => '8/-'], 'E-6 equal values at two points: '.json_encode([$same, $points()]));
// Another tenant's condition is unknown here.
exchangeRefused("sku;set;title;value;attrkey;condition\nP1-A;Technik;Kälteleistung;15;power;a35_w7@3\n", ['attribute_condition']);
// Replacing lists the points it keeps: an unlisted point is removed, a listed one with another value is a new row.
$replaced = exchangeImport("sku;set;title;value;attrkey;condition\nP1-A;Technik;Kälteleistung;14;power;a35_w7@1\nP1-A;Technik;Kälteleistung;7;power;a7_w35@1\n", 'replace');
checkImport($points() === ['70' => '14/-', '73' => '7/-'] && Items_Service_AttributeReview::state($powerRow70 = $adapter->fetchRow("SELECT * FROM itematr WHERE clientid = 7 AND parentid = 30 AND attrkey = 'power' AND conditionid = 70 AND deleted = 0")) === 'checked', 'E-6 replacing points: '.json_encode([$replaced, $points()]));
// One value at another point again, so that the check below names a35_w7 anew.
exchangeImport("sku;set;title;value;attrkey;condition\nP1-A;Technik;Kälteleistung;14;power;a7_w35@1\n", 'replace');
checkImport($points() === ['73' => '14/-'], 'E-6 replacing with one point: '.json_encode($points()));
// A row at a point is checked against the group and title of its line like any keyed row: another key there is a changed
// identity, and a keyless value there takes the key and the point.
exchangeRefused("sku;set;title;value;attrkey;condition\nP1-A;Technik;Kälteleistung;9;capacity;a2_w35@1\n", ['attribute_identity_change']);
$adapter->insert('item', ['id' => 35, 'catid' => 0, 'sku' => 'P1-K', 'title' => 'P1 K', 'shopid' => 0, 'clientid' => 7]);
$adapter->insert('itematr', ['parentid' => 35, 'itemid' => 35, 'atrsetid' => 0, 'sku' => 'P1-K', 'title' => 'Leistung', 'value' => '5', 'ordering' => 1, 'clientid' => 7]);
$keyless = (int)$adapter->lastInsertId();
$taken = exchangeImport("sku;title;value;attrkey;condition\nP1-K;Leistung;5;power;a7_w35@1\n");
// The point is part of the identity, so the value is a new row and the keyless one stays as its history.
checkImport($taken['notices'] === ['attribute_key_set'] && $adapter->fetchAll("SELECT attrkey, conditionid, value FROM itematr WHERE clientid = 7 AND parentid = 35 AND deleted = 0") === [['attrkey' => 'power', 'conditionid' => '73', 'value' => '5']]
	&& $adapter->fetchOne('SELECT deleted FROM itematr WHERE id = ?', [$keyless]) === '1',
	'E-6 a row at a point did not take the keyless value: '.json_encode([$taken, $adapter->fetchAll('SELECT id, attrkey, conditionid, deleted FROM itematr WHERE parentid = 35')]));
// An AI export file leaves out values at operating points with their pair (PIM-132 VM-114): replacing and emptying lists
// keep them, and a row of such a value is refused with nothing written: at its point, without condition beside a single
// stored point, by group and title, or at a new point.
$adapter->insert('item', ['id' => 36, 'catid' => 0, 'sku' => 'P1-L', 'title' => 'P1 L', 'shopid' => 0, 'clientid' => 7]);
exchangeImport("sku;set;title;value;attrkey;condition\nP1-L;;Farbe;rot;;\nP1-L;;Gewicht;12;weight;\nP1-L;Technik;Kälteleistung;9;power;a7_w35@1\n", 'replace');
$omittedRow = static fn(): array => $adapter->fetchAll("SELECT id, value, conditionid, origin, reviewed FROM itematr WHERE clientid = 7 AND parentid = 36 AND attrkey = 'power' AND deleted = 0");
$hidden = $omittedRow();
$aiReplaced = exchangeImport("sku;title;value;attrkey\nP1-L;Farbe;rot;\nP1-L;Gewicht;13;weight\n", 'replace', false, true);
$weight = $adapter->fetchRow("SELECT value, origin FROM itematr WHERE clientid = 7 AND parentid = 36 AND attrkey = 'weight' AND deleted = 0");
checkImport(count($hidden) === 1 && $omittedRow() === $hidden && $weight === ['value' => '13', 'origin' => 'ai'], 'VM-114 replacing from an AI file removed a value it leaves out: '.json_encode([$aiReplaced, $hidden, $omittedRow(), $weight]));
foreach(['replace', 'add'] as $mode) foreach(["sku;set;title;value;attrkey;condition\nP1-L;Technik;Kälteleistung;10;power;a7_w35@1\n", "sku;set;title;value;attrkey;condition\nP1-L;Technik;Kälteleistung;10;power;\n",
	"sku;set;title;value\nP1-L;Technik;Kälteleistung;10\n", "sku;set;title;value;attrkey;condition\nP1-L;Leistung;Wert;10;capacity;a2_w35@1\n",
	// A refused row is not read further, also not a value that reads two ways (PIM-132 L10).
	"sku;set;title;value;attrkey;condition;datatype;unitcode\nP1-L;Leistung;Wert;7.444;capacity;a2_w35@1;number;kW\n"] as $csv) exchangeRefused($csv, ['attribute_ai_omitted'], $mode, true);
checkImport($omittedRow() === $hidden, 'VM-114 a refused AI row changed the value it names');
// The stored rows of an AI file carry the release of their condition, by which aiOmitted() decides (PIM-132 E-5, KO
// 07a0143); other files read none.
$point = (int)$hidden[0]['conditionid'];
$stored = static function(bool $ai) use ($model): array {
	$model->prepareImport([], null, new Items_Service_ImportValidation(), false, 'replace', [], $ai);
	$rows = (new ReflectionMethod($model, 'importStored'))->invoke($model, [36])[0][36];
	return array_column($rows, Items_Service_AttributeVisibility::CONDITION_FIELD, 'id');
};
$adapter->update('itematrcondition', ['published' => 1], ['id = ?' => $point]);
$public = $stored(true);
$adapter->update('itematrcondition', ['published' => 0], ['id = ?' => $point]);
checkImport($public[$hidden[0]['id']] === 1 && count(array_filter($public, static fn(int $flag): bool => $flag === 0)) === count($public) - 1 && $stored(true)[$hidden[0]['id']] === 0 && $stored(false) === [],
	'Stored rows of an AI file without the release of their condition: '.json_encode([$public, $stored(false)]));
// Emptying the list (list mode clear) from an AI file keeps it as well; a technical file replaces it.
$cleared = Items_Service_CsvImport::transaction($adapter, 7, ['itematr', 'itematrset'], static function() use ($model): array {
	$model->prepareImport([], null, new Items_Service_ImportValidation(), false, 'replace', [], true);
	return $model->saveImport([36 => []], [], 'replace', true);
});
$left = static fn(): array => $adapter->fetchCol('SELECT id FROM itematr WHERE clientid = 7 AND parentid = 36 AND deleted = 0');
checkImport($left() === [$hidden[0]['id']] && $cleared['removed'] === 2, 'VM-114 emptying the list from an AI file: '.json_encode([$cleared, $left()]));
exchangeImport("sku;title;value\nP1-L;Farbe;rot\n", 'replace');
checkImport($omittedRow() === [] && count($left()) === 1, 'VM-114 a technical file kept the point value: '.json_encode($left()));
// Ids, unknown, removed, foreign and malformed references are refused; nothing is created.
foreach(['70', 'nope@1', 'a35_w7@2', 'a35_w7@3', 'a35_w7', 'a35_w7@0'] as $reference) exchangeRefused("sku;set;title;value;attrkey;condition\nP1-A;Technik;Kälteleistung;14;power;$reference\n", ['attribute_condition']);
// Data sets: not approved, bound to another item, bound only by a withdrawn profile, of another tenant, or given by id.
foreach(['ds-draft@1', 'ds-c@1', 'ds-w@1', 'ds-f@1', '80', 'ds-a'] as $reference) exchangeRefused("sku;set;title;value;attrkey;sourcedataset\nP1-A;Technik;Kälteleistung;14;power;$reference\n", ['attribute_sourcedataset']);
$adapter->insert('item', ['id' => 34, 'catid' => 0, 'sku' => 'P3-F', 'title' => 'P3 F', 'shopid' => 0, 'clientid' => 7]);
$filed = exchangeImport("sku;title;value;attrkey;sourcedataset\nP3-F;Baureihe;C;series;ds-c@1\n");
checkImport($filed['result']['created'] === 1 && (int)$adapter->fetchOne("SELECT sourcedatasetid FROM itematr WHERE clientid = 7 AND parentid = 34 AND attrkey = 'series' AND deleted = 0") === 81, 'P3 data set bound as a file of the item refused: '.json_encode($filed));
exchangeRefused("sku;set;title;value;condition\nP1-A;Technik;Ohne Schlüssel;5;a35_w7@1\n", ['attribute_reference_needs_key']);
exchangeRefused("sku;set;title;value;sourcedataset\nP1-A;Technik;Ohne Schlüssel;5;ds-a@1\n", ['attribute_reference_needs_key']);
exchangeRefused("sku;title;value;description;condition\nFORM_CALC;faktor;1;;a35_w7@1\n", ['attribute_formcalc']);
Zend_Registry::set('User', ['id' => 12, 'clientid' => 7]);
exchangeRefused("sku;set;title;value;attrkey;sourcedataset\nP1-A;Technik;Kälteleistung;14;power;ds-a@1\n", ['attribute_source_forbidden']);
checkImport(exchangeImport("sku;set;title;value;attrkey;condition\nP1-A;Technik;Kälteleistung;14;power;a35_w7@1\n", 'replace')['result']['created'] === 1 && (int)$powerRow()['conditionid'] === 70, 'P3 condition needs the right to see technical data');
Zend_Registry::set('User', ['id' => 11, 'clientid' => 7]);
// A condition, data set or binding an import names cannot be removed or withdrawn before the import ends (R-a).
$other = importAdapter($socket);
$other->query('SET SESSION innodb_lock_wait_timeout = 1');
$blocked = static function(string $sql) use ($other): bool {
	try { $other->query($sql); return false; } catch(Zend_Db_Exception $e) { return str_contains($e->getMessage(), 'Lock wait timeout'); }
};
$locks = Items_Service_CsvImport::transaction($adapter, 7, ['itematr', 'itematrset'], static function() use ($model, $blocked): array {
	$stream = fopen('php://temp', 'w+');
	fwrite($stream, "sku;set;title;value;attrkey;condition;sourcedataset\nP1-A;Technik;Kälteleistung;14;power;a35_w7@1;ds-a@1\n");
	rewind($stream);
	$validation = new Items_Service_ImportValidation();
	$model->prepareImport(Items_Service_CsvImport::read($stream, ';', '"', ['sku', 'title'], $validation), null, $validation, true, 'replace');
	return [$blocked('UPDATE itematrcondition SET deleted = 1 WHERE id = 70'), $blocked("UPDATE technicaldataset SET status = 'withdrawn' WHERE id = 80"), $blocked("UPDATE itemtechnicalprofile SET status = 'withdrawn' WHERE id = 90")];
});
checkImport($locks === [true, true, true] && $adapter->fetchOne('SELECT deleted FROM itematrcondition WHERE id = 70') === '0', 'P3 references not locked during the import: '.json_encode($locks));
$other->closeConnection();
// The export-only columns are known and never written.
checkImport(Items_Service_WorkbookImport::known('origin', 'attribute') && Items_Service_WorkbookImport::known('reviewstate', 'attribute') && Items_Service_WorkbookImport::known('reviewed', 'attribute')
	&& Items_Service_WorkbookImport::known('condition', 'attribute') && Items_Service_WorkbookImport::known('sourcedataset', 'attribute') && !Items_Service_WorkbookImport::known('conditionid', 'attribute'), 'P3 columns unknown to the import');
$before = $powerRow();
$exportOnly = exchangeImport("sku;set;title;value;attrkey;origin;reviewstate;reviewed\nP1-A;Technik;Kälteleistung;14;power;manual;checked;2026-01-01 00:00\n");
checkImport($exportOnly['result']['unchanged'] >= 1 && $powerRow() === $before, 'P3 export-only columns were written: '.json_encode([$exportOnly, $powerRow()]));
foreach(['de_DE', 'en_US'] as $locale) {
	$texts = require $root.'/languages/'.$locale.'/items/import.php';
	foreach(['attribute_condition', 'attribute_condition_revision', 'attribute_condition_ambiguous', 'attribute_ai_omitted', 'attribute_sourcedataset', 'attribute_source_forbidden', 'attribute_reference_needs_key'] as $reason) checkImport(isset($texts['ITEMS_IMPORT_REASON_'.$reason]), 'P3 reason text missing in '.$locale.': '.$reason);
}
Zend_Registry::set('User', $user);
// The suites that build on this one bring their own tenants and rights.
foreach(['permission', 'itemtechnicalprofile', 'technicaldataset', 'itematrcondition'] as $table) $adapter->delete($table);
if($clients) $adapter->delete('client', ['id IN (?)' => $clients]);
// Keyless rows keep the stored row with their values, also in another order: replacing never swaps stored levels.
$adapter->insert('item', ['id' => 32, 'catid' => 0, 'sku' => 'P1-C', 'title' => 'P1 C', 'shopid' => 0, 'clientid' => 7]);
foreach([['A', 'internal'], ['B', null]] as $index => [$value, $level]) $adapter->insert('itematr', ['parentid' => 32, 'itemid' => 32, 'atrsetid' => 0, 'sku' => 'P1-C', 'title' => 'Typ', 'value' => $value, 'visibility' => $level, 'ordering' => $index + 1, 'clientid' => 7]);
$types = $adapter->fetchPairs('SELECT id, value FROM itematr WHERE clientid = 7 AND parentid = 32 ORDER BY id');
$reordered = exchangeImport("sku;title;value\nP1-C;Typ;B\nP1-C;Typ;A\n", 'replace');
$after = $adapter->fetchAll('SELECT id, value, visibility, deleted FROM itematr WHERE clientid = 7 AND parentid = 32 ORDER BY ordering');
checkImport($reordered['result']['created'] === 0 && $reordered['result']['removed'] === 0 && array_column($after, 'value', 'id') === array_reverse($types, true) && array_column($after, 'visibility') === [null, 'internal'], 'P1 reordered keyless rows lost their stored level: '.json_encode([$reordered, $after]));
$adapter->insert('itematrset', ['parentid' => 31, 'title' => 'Maschinenaufbau', 'ordering' => 5, 'clientid' => 7]);
exchangeImport("sku;set;title;value;attrkey\nP1-B;Maschinenaufbau;Bauform;kompakt;design\n");
exchangeRefused("sku;set;title;value;attrkey\nP1-B;Aufbau;Bauform;kompakt;design\n", ['attribute_group_exact']);
// A product data file without the internal markers keeps them on replace, also a renamed opt-in known by its key (VM-54);
// a file that lists one, by key or by title, replaces exactly.
$adapter->insert('item', ['id' => 33, 'catid' => 0, 'sku' => 'P1-D', 'title' => 'P1 D', 'shopid' => 0, 'clientid' => 7]);
$adapter->insert('itematrset', ['parentid' => 33, 'title' => 'Maschinenaufbau', 'ordering' => 1, 'clientid' => 7]); $optInGroup = (int)$adapter->lastInsertId();
foreach([['Sizing method', 'auslegungsverfahren', $optInGroup, 'bergcold'], ['Auslegungsverfahren', null, $optInGroup, 'bergcold'], ['Farbe', null, 0, 'rot']] as $index => [$title, $key, $group, $value]) {
	$adapter->insert('itematr', ['parentid' => 33, 'itemid' => 33, 'atrsetid' => $group, 'sku' => 'P1-D', 'title' => $title, 'attrkey' => $key, 'description' => $value, 'ordering' => $index + 1, 'clientid' => 7]);
}
$markers = $adapter->fetchCol('SELECT id FROM itematr WHERE clientid = 7 AND parentid = 33 AND atrsetid > 0 ORDER BY id');
exchangeImport("sku;title;value\nP1-D;Farbe;blau\n", 'replace', true);
$kept = $adapter->fetchCol('SELECT id FROM itematr WHERE clientid = 7 AND parentid = 33 AND atrsetid > 0 AND deleted = 0 ORDER BY id');
$colour = $adapter->fetchCol('SELECT value FROM itematr WHERE clientid = 7 AND parentid = 33 AND atrsetid = 0 AND deleted = 0');
checkImport($kept === $markers && $colour === ['blau'], 'A replace without the internal markers dropped one: ' . json_encode([$markers, $kept, $colour]));
exchangeImport("sku;set;title;value;attrkey\nP1-D;Maschinenaufbau;Neu;bergcold;auslegungsverfahren\n", 'replace', true);
checkImport((int)$adapter->fetchOne('SELECT COUNT(*) FROM itematr WHERE clientid = 7 AND parentid = 33 AND deleted = 0 AND id IN (' . implode(',', $markers) . ')') === 0, 'A file listing the opt-in by key did not replace the stored markers');

// Exercise the actual import form and escaped result presentation without an HTTP upload.
require_once $root.'/application/modules/items/controllers/AttributeController.php';
class ImportPresentationController extends Items_AttributeController
{
	public function init()
	{
		$this->_flashMessenger = Zend_Controller_Action_HelperBroker::getStaticHelper('FlashMessenger');
		$this->view = new Zend_View();
	}
}
$request = new Zend_Controller_Request_HttpTestCase();
$request->setMethod('POST')->setPost(['separator' => 'invalid', 'delimiter' => 'double']);
$presentation = new ImportPresentationController($request, new Zend_Controller_Response_HttpTestCase());
$before = importSnapshot();
$presentation->importAction();
checkImport($before === importSnapshot() && !$presentation->view->importResult, 'Invalid upload reported success or modified data');
checkImport($presentation->view->form->file->getValidator('Count')->getMax() === 1, 'Import accepts multiple files');
checkImport((array)$presentation->view->form->file->getValidator('Extension')->getExtension() === ['csv'], 'Import accepts non-CSV files');
Zend_Controller_Front::getInstance()->setRequest(new Zend_Controller_Request_Http());
Zend_Controller_Front::getInstance()->getRouter()->addDefaultRoutes();
$presentation->view->addHelperPath($root.'/application/views/helpers', 'Zend_View_Helper');
$presentation->view->setScriptPath($root.'/application/modules/items/views/scripts');
foreach($presentation->view->form->getElements() as $element) $element->setView($presentation->view);
$presentation->view->importError = '<script>invalid CSV</script>';
$html = $presentation->view->render('attribute/import.phtml');
checkImport(str_contains($html, 'role="alert"') && str_contains($html, '&lt;script&gt;invalid CSV&lt;/script&gt;') && !str_contains($html, 'role="status"'), 'Import error is unsafe or accompanied by success');
$presentation->view->importError = null;
$presentation->view->mapping = ['item' => '', 'attribute' => 'attributes.csv', 'option' => ''];
$presentation->view->workbookResult = ['newItems' => 0, 'changedItems' => 0, 'unchangedItems' => 0, 'attributes' => 2, 'options' => 0, 'attributeLists' => 1];
$html = $presentation->view->render('attribute/import.phtml');
checkImport(str_contains($html, '<p role="status">ITEMS_EXCEL_SUCCESS</p>') && str_contains($html, '<dt>ITEMS_EXCEL_COUNT_attributes</dt><dd>2</dd>') && !str_contains($html, 'ITEMS_EXCEL_COUNT_newItems') && !str_contains($html, 'ITEMS_EXCEL_COUNT_options'), 'Committed import result is missing or shows areas that were not imported');
checkImport(str_contains($html, '<strong aria-current="page">ITEMS_IMPORT_ATTRIBUTE (CSV)</strong>') && str_contains($html, 'accept=".csv"') && str_contains($html, 'name="separator"'), 'CSV import page lost its area navigation or CSV settings');
// The latest imports: escaped account names, unnamed accounts of other clients, only the writing counters; none without a log.
// The page loaded the (empty) log of the tenant; without loaded entries nothing is shown.
checkImport($presentation->view->importLog === [] && str_contains($html, '<details id="import-log">'), 'Import page without the log of the tenant: '.json_encode($presentation->view->importLog));
$presentation->view->importLog = null;
checkImport(!str_contains($presentation->view->render('attribute/import.phtml'), 'id="import-log"'), 'Import log shown without entries loaded');
$presentation->view->importLog = [];
$html = $presentation->view->render('attribute/import.phtml');
checkImport(str_contains($html, '<details id="import-log">') && str_contains($html, 'ITEMS_IMPORT_LOG_EMPTY') && !str_contains($html, '<li><strong>'), 'Empty import log');
$presentation->view->importLog = [
	['created' => '2026-12-25 14:05:00', 'name' => '<b>Konto</b>', 'format' => 'xlsx', 'areas' => ['item', 'relation'], 'counts' => ['newItems' => 2, 'unchangedItems' => 5, 'emptiedAttributes' => 3, 'createdRelations' => 1], 'items' => 7],
	['created' => '2026-12-24 09:00:00', 'name' => null, 'format' => 'csv', 'areas' => ['attribute'], 'counts' => ['attributeLists' => 2, 'unchangedAttributeLists' => 1], 'items' => 1]];
$html = $presentation->view->render('attribute/import.phtml');
checkImport(str_contains($html, '<li><strong>25.12.2026 14:05</strong> · &lt;b&gt;Konto&lt;/b&gt;') && str_contains($html, '· ITEMS_EXCEL_AREA_item, ITEMS_EXCEL_AREA_relation (XLSX) · ITEMS_IMPORT_LOG_ITEMS') && str_contains($html, '<small>2 ITEMS_EXCEL_COUNT_newItems; 1 ITEMS_EXCEL_COUNT_createdRelations</small>')
	&& str_contains($html, '· ITEMS_IMPORT_LOG_OTHER_USER') && str_contains($html, '· ITEMS_EXCEL_AREA_attribute (CSV) ·') && str_contains($html, '<small>ITEMS_IMPORT_LOG_LISTS</small>') && !str_contains($html, '<b>Konto') && !str_contains($html, 'emptied'), 'Import log rendering: '.$html);
$presentation->view->importLog = null;
// PD-02 P2: a number kept without a unit is named among the notices of the preview, with its sheet and rows.
$html = $presentation->view->partial('partials/import-changes.phtml', ['label' => static fn(string $field): string => $field, 'clear' => [],
	'changes' => ['fields' => [], 'count' => ['visibility' => 0, 'cleared' => 0, 'kept' => 0, 'deviation' => 0, 'financial' => 0, 'other' => 0]],
	'notices' => ['count' => 2, 'notices' => array_map(static fn(int $row): array => ['reason' => 'attribute_unit_missing', 'sheet' => 'Attribute', 'record' => $row, 'identifier' => 'P1-A', 'context' => []], [4, 5])]]);
checkImport(substr_count($html, 'ITEMS_EXCEL_ATTRIBUTE_UNIT_MISSING') === 1 && str_contains($html, 'ITEMS_EXCEL_NOTICES'), 'P2 notice of a number without unit not shown: '.$html);
foreach(['de_DE', 'en_US'] as $locale) checkImport(isset((require $root.'/languages/'.$locale.'/items/import.php')['ITEMS_EXCEL_ATTRIBUTE_UNIT_MISSING']), 'P2 notice text missing in '.$locale);

// Replacing with the stored order writes nothing; a changed order moves only the rows and groups that no longer follow
// the ones before them, around the kept internal markers, and the preview counts them (PIM-132 VM-122).
function exchangePreview(string $csv, string $mode = 'replace', bool $keepInternal = false): array
{
	global $model;
	$stream = fopen('php://temp', 'w+');
	fwrite($stream, $csv);
	rewind($stream);
	$validation = new Items_Service_ImportValidation();
	try {
		return $model->previewImport($model->prepareImport(Items_Service_CsvImport::read($stream, ';', '"', ['sku', 'title'], $validation), null, $validation, true, $mode), $mode, $keepInternal);
	} finally {
		fclose($stream);
	}
}
$adapter->insert('item', ['id' => 37, 'catid' => 0, 'sku' => 'VM122', 'title' => 'VM122', 'shopid' => 0, 'clientid' => 7]);
$vmSets = [];
foreach(['Technik' => 40, 'Maße' => 60] as $title => $ordering) { $adapter->insert('itematrset', ['parentid' => 37, 'title' => $title, 'ordering' => $ordering, 'clientid' => 7]); $vmSets[$title] = (int)$adapter->lastInsertId(); }
foreach([['Technik', 'Leistung', '5', 50], ['Technik', 'Strom', '2', 70], ['Technik', 'Auslegungsverfahren', 'intern', 72], ['Maße', 'Länge', '9', 10], ['', 'Farbe', 'grau', 124]] as [$set, $title, $value, $ordering])
	$adapter->insert('itematr', ['parentid' => 37, 'itemid' => 37, 'atrsetid' => $set === '' ? 0 : $vmSets[$set], 'sku' => 'VM122', 'title' => $title, 'value' => $value, 'ordering' => $ordering, 'clientid' => 7]);
$vmOrder = static fn(): array => $adapter->fetchPairs("SELECT a.title, CONCAT(COALESCE(s.ordering, '-'), '/', a.ordering) FROM itematr a LEFT JOIN itematrset s ON s.id = a.atrsetid WHERE a.clientid = 7 AND a.parentid = 37 AND a.deleted = 0 ORDER BY a.id");
$vmFile = static fn(array $rows): string => "sku;set;title;value\n" . implode('', array_map(static fn(array $row): string => 'VM122;' . implode(';', $row) . "\n", $rows));
$vmStored = [['Technik', 'Leistung', '5'], ['Technik', 'Strom', '2'], ['Maße', 'Länge', '9'], ['', 'Farbe', 'grau']];
$before = $vmOrder(); $writes = $adapter->writes;
$preview = exchangePreview($vmFile($vmStored), 'replace', true);
$same = exchangeImport($vmFile($vmStored), 'replace', true);
checkImport($preview['moved'] === 0 && $preview['unchangedLists'] === 1 && $same['result'] === ['created' => 0, 'updated' => 0, 'unchanged' => 4, 'removed' => 0] && $adapter->writes === $writes && $vmOrder() === $before,
	'VM-122 replace with the stored order wrote: '.json_encode([$preview['moved'], $same, $adapter->writes - $writes, $vmOrder()]));
// Strom before Leistung: Strom keeps 70, Leistung follows it at 71.
$swapped = [$vmStored[1], $vmStored[0], $vmStored[2], $vmStored[3]];
checkImport(exchangePreview($vmFile($swapped), 'replace', true)['moved'] === 1, 'VM-122 preview does not count the moved row');
$moved = exchangeImport($vmFile($swapped), 'replace', true);
checkImport($moved['result'] === ['created' => 0, 'updated' => 1, 'unchanged' => 3, 'removed' => 0] && $vmOrder() === ['Leistung' => '40/71', 'Strom' => '40/70', 'Auslegungsverfahren' => '40/72', 'Länge' => '60/10', 'Farbe' => '-/124'],
	'VM-122 changed row order: '.json_encode([$moved, $vmOrder()]));
// Back again: Leistung keeps 71, Strom skips the marker at 72; then the groups swap and only Technik moves.
exchangeImport($vmFile($vmStored), 'replace', true);
checkImport($vmOrder() === ['Leistung' => '40/71', 'Strom' => '40/73', 'Auslegungsverfahren' => '40/72', 'Länge' => '60/10', 'Farbe' => '-/124'], 'VM-122 row took the position of a kept marker: '.json_encode($vmOrder()));
$groups = [$vmStored[2], $vmStored[0], $vmStored[1], $vmStored[3]];
checkImport(exchangePreview($vmFile($groups), 'replace', true)['moved'] === 1, 'VM-122 preview does not count the moved group');
exchangeImport($vmFile($groups), 'replace', true);
checkImport($vmOrder() === ['Leistung' => '61/71', 'Strom' => '61/73', 'Auslegungsverfahren' => '61/72', 'Länge' => '60/10', 'Farbe' => '-/124'], 'VM-122 changed group order: '.json_encode($vmOrder()));
$writes = $adapter->writes;
checkImport(exchangePreview($vmFile($groups), 'replace', true)['moved'] === 0 && exchangeImport($vmFile($groups), 'replace', true)['result']['unchanged'] === 4 && $adapter->writes === $writes, 'VM-122 repeated import wrote');
foreach(['de_DE', 'en_US'] as $locale) checkImport(isset((require $root.'/languages/'.$locale.'/items/import.php')['ITEMS_EXCEL_COUNT_movedAttributes']), 'VM-122 count text missing in '.$locale);
// Replacing the lists of several items pairs the rows of every item with its stored values, also after an item whose
// keyless rows are paired by their values (PIM-132 VM-124): an unchanged plain or technical file keeps key, instance,
// unit, level and reference condition and writes nothing, so an internal value stays off the website; an AI file
// refuses a row of a value it leaves out.
$adapter->insert('item', ['id' => 38, 'catid' => 0, 'sku' => 'MULTI-A', 'title' => 'Multi A', 'shopid' => 0, 'clientid' => 7]);
$adapter->insert('item', ['id' => 39, 'catid' => 0, 'sku' => 'MULTI-B', 'title' => 'Multi B', 'shopid' => 0, 'clientid' => 7]);
$adapter->insert('itematr', ['parentid' => 38, 'itemid' => 38, 'atrsetid' => 0, 'sku' => 'MULTI-A', 'title' => 'Farbe', 'value' => 'rot', 'ordering' => 1, 'clientid' => 7]);
foreach([['Leistung', '5', 'power'], ['Gewicht', '3.111', 'weight'], ['Länge', '1.250', 'length']] as $index => [$title, $value, $key])
	$adapter->insert('itematr', ['parentid' => 39, 'itemid' => 39, 'atrsetid' => 0, 'sku' => 'MULTI-B', 'title' => $title, 'value' => $value, 'attrkey' => $key, 'datatype' => 'number', 'unitcode' => 'kW', 'visibility' => 'public', 'ordering' => $index + 1, 'clientid' => 7]);
$adapter->insert('itematrcondition', ['id' => 76, 'clientid' => 7, 'conditionkey' => 'vm124_point', 'revision' => 1, 'kind' => 'rating_point_air_water', 'title' => 'VM124', 'parameters_json' => '{}', 'created' => '2026-12-29 00:00:00', 'createdby' => 1]);
$adapter->insert('itematr', ['parentid' => 39, 'itemid' => 39, 'atrsetid' => 0, 'sku' => 'MULTI-B', 'title' => 'Geheim', 'value' => '9', 'attrkey' => 'secret', 'instancekey' => '2', 'datatype' => 'number', 'unitcode' => 'kW', 'visibility' => 'internal', 'conditionid' => 76, 'ordering' => 4, 'clientid' => 7]);
$secret = (int)$adapter->lastInsertId();
$multi = static fn(): array => $adapter->fetchAll('SELECT id, parentid, title, value, attrkey, instancekey, datatype, unitcode, visibility, conditionid, origin, reviewed, ordering, deleted FROM itematr WHERE clientid = 7 AND parentid IN (38, 39) ORDER BY id');
$multiFile = static fn(string $length = '1.250', string $extra = ''): string => "sku;title;value\nMULTI-A;Farbe;rot\nMULTI-B;Leistung;5\nMULTI-B;Gewicht;3.111\nMULTI-B;Länge;$length\nMULTI-B;Geheim;9\n$extra";
$technicalFile = "sku;title;value;attrkey;instancekey;datatype;unitcode;condition\nMULTI-A;Farbe;rot;;;;;\nMULTI-B;Leistung;5;power;;number;kW;\nMULTI-B;Gewicht;3.111;weight;;number;kW;\nMULTI-B;Länge;1.250;length;;number;kW;\nMULTI-B;Geheim;9;secret;2;number;kW;vm124_point@1\n";
$before = $multi(); $writes = $adapter->writes;
foreach([['replace', $multiFile()], ['add', $multiFile()], ['replace', $technicalFile]] as [$mode, $csv]) {
	$same = exchangeImport($csv, $mode);
	checkImport($same['result'] === ['created' => 0, 'updated' => 0, 'unchanged' => 5, 'removed' => 0] && $adapter->writes === $writes && $multi() === $before, 'Unchanged '.$mode.' of several items changed stored values: '.json_encode([$same, $multi()]));
}
$hidden = $adapter->fetchRow('SELECT * FROM itematr WHERE id = ? AND deleted = 0', [$secret]);
checkImport($hidden && !Items_Service_AttributeVisibility::visible('website', $hidden) && !Items_Service_AttributeVisibility::visible('inquiry', $hidden), 'VM-124 an internal value of a later item became public');
exchangeRefused("sku;title;value;attrkey;instancekey\nMULTI-A;Farbe;rot;;\nMULTI-B;Geheim;9;secret;2\n", ['attribute_ai_omitted'], 'replace', true);
// The unchanged values 3.111 and 1.250 stay as stored (PIM-132 VM-123); as a changed or new value 1.250 reads two ways,
// 12,5 is 12.5.
exchangeRefused($multiFile('2.500'), ['attribute_number_ambiguous'], 'replace');
exchangeRefused("sku;title;value;attrkey;datatype;unitcode\nMULTI-B;Breite;1.250;width;number;kW\n", ['attribute_number_ambiguous'], 'add');
$adapter->update('itematr', ['datatype' => 'number', 'unitcode' => 'mm'], ['parentid = ?' => 38]);
exchangeRefused("sku;title;value\nMULTI-A;Farbe;1.250\n", ['attribute_number_ambiguous'], 'replace');
$changed = exchangeImport($multiFile('12,5'), 'replace');
checkImport($changed['result']['created'] === 1 && $adapter->fetchOne("SELECT value FROM itematr WHERE clientid = 7 AND parentid = 39 AND attrkey = 'length' AND deleted = 0") === '12.5', 'Changed value 12,5 not read as 12.5: '.json_encode($changed));
// Stored rows at the same position keep it, also beside a kept marker at that position (PIM-132 VM-122).
$adapter->insert('item', ['id' => 40, 'catid' => 0, 'sku' => 'TIE', 'title' => 'Tie', 'shopid' => 0, 'clientid' => 7]);
foreach([['Auslegungsverfahren', 'intern'], ['Höhe', '7'], ['Breite', '8']] as [$title, $value]) $adapter->insert('itematr', ['parentid' => 40, 'itemid' => 40, 'atrsetid' => 0, 'sku' => 'TIE', 'title' => $title, 'value' => $value, 'ordering' => 5, 'clientid' => 7]);
$writes = $adapter->writes;
checkImport(exchangePreview("sku;title;value\nTIE;Höhe;7\nTIE;Breite;8\n", 'replace', true)['moved'] === 0 && exchangeImport("sku;title;value\nTIE;Höhe;7\nTIE;Breite;8\n", 'replace', true)['result']['unchanged'] === 2 && $adapter->writes === $writes,
	'Rows at the same position were renumbered: '.json_encode($adapter->fetchPairs('SELECT title, ordering FROM itematr WHERE clientid = 7 AND parentid = 40 AND deleted = 0')));
$moved = exchangeImport("sku;title;value\nTIE;Breite;8\nTIE;Höhe;7\n", 'replace', true);
checkImport($moved['result']['updated'] === 1 && $adapter->fetchPairs('SELECT title, ordering FROM itematr WHERE clientid = 7 AND parentid = 40 AND deleted = 0 ORDER BY ordering, id') === ['Auslegungsverfahren' => '5', 'Breite' => '5', 'Höhe' => '6'], 'Swapped rows at the same position: '.json_encode($moved));
$presentation->view->mapping = ['item' => '', 'attribute' => 'attributes.csv', 'option' => ''];
$presentation->view->workbookResult = null;
$presentation->view->workbookPreview = ['attributes' => 4, 'attributeLists' => 1, 'unchangedAttributeLists' => 0, 'movedAttributes' => 2, 'changedAttributes' => 0];
$html = $presentation->view->render('attribute/import.phtml');
checkImport(str_contains($html, '<dt>ITEMS_EXCEL_COUNT_movedAttributes</dt><dd>2</dd>') && !str_contains($html, 'ITEMS_EXCEL_COUNT_changedAttributes'), 'VM-122 preview does not show the moved count');
$presentation->view->workbookPreview = null;

// The read-only check of docs/product-data/import-check-vm124.md (VM-124): after a logged replacing import it lists a
// value written without the fields of its deleted predecessor, only in the tenant it names; a replace that keeps the
// fields, the same pattern without such a log entry and another tenant's case give nothing.
preg_match('/```sql\n(.*?)```/s', (string)file_get_contents($root.'/docs/product-data/import-check-vm124.md'), $checkQuery);
checkImport(isset($checkQuery[1]) && substr_count($checkQuery[1], 'FROM (SELECT 0 AS clientid) p') === 1 && !preg_match('/\b(INSERT|UPDATE|DELETE|REPLACE|CREATE|DROP|ALTER|SET|CALL|INTO)\b/i', preg_replace("/'[^']*'/", "''", $checkQuery[1])), 'VM-124 check query not read-only or without its tenant literal');
$lost = static fn(int $tenant): array => array_map(static fn(array $row): string => implode('|', [$row['sku'], $row['title'], $row['mode'], $row['lost_visibility'], $row['lost_attrkey'], $row['lost_instancekey'], $row['lost_datatype'], $row['lost_unitcode'], $row['lost_conditionid']]),
	$adapter->fetchAll(str_replace('FROM (SELECT 0 AS clientid) p', 'FROM (SELECT '.$tenant.' AS clientid) p', $checkQuery[1])));
$logged = static function(int $tenant, array $items, string $mode, ?string $created = null) use ($adapter): void {
	$adapter->insert('productimportlog', ['clientid' => $tenant, 'created' => $created ?? date('Y-m-d H:i:s'), 'createdby' => 1, 'sha256' => str_repeat('a', 64), 'format' => 'xlsx', 'areas' => 'item,attribute', 'modes' => json_encode(['attributes' => $mode, 'options' => 'add']), 'counts' => '{}']);
	$log = (int)$adapter->lastInsertId();
	foreach($items as $item) $adapter->insert('productimportitem', ['clientid' => $tenant, 'logid' => $log, 'itemid' => $item]);
};
foreach(['itematr', 'itematrset', 'productimportitem', 'productimportlog'] as $table) $checkBefore[$table] = (int)$adapter->fetchOne('SELECT COALESCE(MAX(id), 0) FROM '.$table);
$checkClients = array_values(array_filter([7, 8], static fn(int $tenant): bool => !$adapter->fetchOne('SELECT id FROM client WHERE id = ?', [$tenant])));
foreach($checkClients as $tenant) $adapter->insert('client', ['id' => $tenant]);
foreach([[41, 7, 'CHK-A'], [42, 7, 'CHK-B'], [43, 8, 'CHK-C']] as [$id, $tenant, $sku]) $adapter->insert('item', ['id' => $id, 'catid' => 0, 'sku' => $sku, 'title' => $sku, 'shopid' => 0, 'clientid' => $tenant]);
foreach([[41, 'Farbe', 'rot', null, null], [42, 'Leistung', '5', 'power', 'public'], [42, 'Gewicht', '3', 'weight', 'internal']] as $index => [$item, $title, $value, $key, $level])
	$adapter->insert('itematr', ['parentid' => $item, 'itemid' => $item, 'atrsetid' => 0, 'sku' => $item === 41 ? 'CHK-A' : 'CHK-B', 'title' => $title, 'value' => $value, 'attrkey' => $key, 'datatype' => $key ? 'number' : null, 'unitcode' => $key ? 'kg' : null,
		'visibility' => $level, 'conditionid' => $key === 'weight' ? 76 : null, 'ordering' => $index + 1, 'clientid' => 7, 'created' => '2026-12-27 10:00:00']);
$changed = exchangeImport("sku;title;value\nCHK-A;Farbe;blau\nCHK-B;Leistung;6\nCHK-B;Gewicht;4\n", 'replace');
$logged(7, [41, 42], 'replace');
checkImport($changed['result']['created'] === 3 && $adapter->fetchOne("SELECT COUNT(*) FROM itematr WHERE clientid = 7 AND parentid = 42 AND deleted = 0 AND attrkey IS NOT NULL AND visibility IS NOT NULL") === '2' && $lost(7) === [],
	'VM-124 check lists a replace that kept the fields: '.json_encode([$changed, $lost(7)]));
// The damage of 1.3.1/1.3.2 as it stays in the database: the stored value deleted with its fields, the new one without.
$damage = static function(int $tenant, int $item, string $sku) use ($adapter): void {
	$adapter->update('itematr', ['deleted' => 1], ['clientid = ?' => $tenant, 'parentid = ?' => $item, 'title = ?' => 'Geheim', 'deleted = ?' => 0]);
	$adapter->insert('itematr', ['parentid' => $item, 'itemid' => $item, 'atrsetid' => 0, 'sku' => $sku, 'title' => 'Geheim', 'value' => '9', 'attrkey' => 'secret', 'instancekey' => '2', 'datatype' => 'number', 'unitcode' => 'kW',
		'visibility' => 'internal', 'conditionid' => $tenant === 7 ? 76 : 72, 'ordering' => 9, 'clientid' => $tenant, 'created' => '2026-12-27 10:00:00', 'deleted' => 1]);
	$adapter->insert('itematr', ['parentid' => $item, 'itemid' => $item, 'atrsetid' => 0, 'sku' => $sku, 'title' => 'Geheim', 'value' => '9', 'ordering' => 9, 'clientid' => $tenant, 'created' => '2026-12-28 12:00:00']);
};
$damage(7, 42, 'CHK-B');
checkImport($lost(7) === [], 'VM-124 check lists a value without a logged replacing import after it');
$logged(7, [42], 'add', '2026-12-28 12:30:00');
checkImport($lost(7) === [], 'VM-124 check lists an adding import');
$logged(7, [42], 'clear', '2026-12-28 12:30:00');
$damage(8, 43, 'CHK-C');
$logged(8, [43], 'replace', '2026-12-28 12:30:00');
checkImport($lost(7) === ['CHK-B|Geheim|clear|1|1|1|1|1|1'] && $lost(8) === ['CHK-C|Geheim|replace|1|1|1|1|1|1'] && $lost(9) === [], 'VM-124 check misses a lost value or crosses tenants: '.json_encode([$lost(7), $lost(8)]));
// The suites that reuse this file (product-import-db and its consumers) start from the tables as they were before; the
// import items go before their log entries (productimportitem_log).
foreach($checkBefore as $table => $max) $adapter->query('DELETE FROM '.$table.' WHERE id > ?', [$max]);
$adapter->query('DELETE FROM item WHERE id IN (41, 42, 43)');
foreach($checkClients as $tenant) $adapter->delete('client', ['id = ?' => $tenant]);

echo "PASS: $checks attribute import, rollback, tenant, decimal, public Inquiry, concurrency and P1 identity checks\n";
