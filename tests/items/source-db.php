<?php

// Run with: python3 tests/items/source-db.py (isolated MariaDB and installation folder only).
// The source path (Items_Service_Source, Items_Service_SourceWorker): cases and files with the rights of the creator's
// own library, the worker in parts with claim, yield, takeover, lost claim, an error of one file, a case closed while
// read, another part under the same pages, a busy database, limits over a resume, the end the reader confirms, the
// checks again before reading, the read API with its rights and checksums, and the operator import from the shell.
// Synthetic PDFs only.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$work = $argv[1] ?? '';
if (!preg_match('#^/tmp/dewawi-source-db-[a-zA-Z0-9_]+$#D', $work) || !is_dir($work)) { echo "SKIP: start the isolated database with python3 tests/items/source-db.py\n"; exit; }
error_reporting(E_ALL & ~E_DEPRECATED);
$root = dirname(__DIR__, 2);
define('BASE_PATH', $work);
define('APPLICATION_PATH', $root . '/application');
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
require $root . '/vendor/autoload.php';
spl_autoload_register(static function (string $class) use ($root): void {
	$path = stream_resolve_include_path(str_replace('_', '/', $class) . '.php');
	if (!$path && preg_match('/^([A-Z][a-z]+)_(Model|Service)_(\w+)$/D', $class, $parts)) $path = $root . '/application/' . ($parts[1] === 'Application' ? '' : 'modules/' . strtolower($parts[1]) . '/')
		. strtolower($parts[2]) . 's/' . str_replace('_', '/', $parts[3]) . '.php';
	if ($path && is_file($path)) require_once $path;
});
require __DIR__ . '/pdf-table-fixtures.php';
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });

$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) { fwrite(STDERR, "FAIL: $message\n"); exit(1); } }
function fails(callable $run): string { try { $run(); return 'none'; } catch (Throwable $e) { return $e->getMessage(); } }

$db = Zend_Db::factory('Pdo_Mysql', ['host' => 'localhost', 'unix_socket' => $work . '/mysql.sock', 'username' => 'root', 'password' => '', 'dbname' => 'source_test', 'charset' => 'utf8mb4']);
Zend_Db_Table::setDefaultAdapter($db);
Zend_Auth::getInstance()->setStorage(new Zend_Auth_Storage_NonPersistent());
$required = static function (string $table) use ($db): array {
	$values = [];
	foreach ($db->fetchAll("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'", [$table]) as $column) {
		$values[$column['COLUMN_NAME']] = str_contains($column['DATA_TYPE'], 'int') || in_array($column['DATA_TYPE'], ['decimal', 'float', 'double'], true) ? 0 : (in_array($column['DATA_TYPE'], ['date', 'datetime', 'timestamp'], true) ? '2026-01-01' : '');
	}
	return $values;
};

// Tenant 7 with its administrator 71 (library manager), 72 (items only, no documents), 73 (items and documents view:
// reads only what is decided for staff) and 74 (documents, no items); the foreign tenant 8 with 81.
foreach ([7, 8] as $client) $db->insert('client', ['id' => $client, 'parentid' => 0, 'company' => 'Mandant ' . $client, 'activated' => 1] + $required('client'));
$items = json_encode(['item' => ['view', 'add', 'edit']]);
foreach ([71 => [7, 1, $items, null], 72 => [7, 0, $items, null], 73 => [7, 0, $items, ['documents' => ['view']]], 74 => [7, 0, null, ['documents' => ['edit']]], 81 => [8, 1, $items, null]] as $id => [$client, $admin, $rights, $default]) {
	$db->insert('user', ['id' => $id, 'name' => 'Konto ' . $id, 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => 0] + $required('user'));
	$db->insert('permission', ['userid' => $id, 'clientid' => $client, 'deleted' => 0, 'items' => $rights, 'default' => $default ? json_encode($default) : null]);
}
$as = static function (int $user, int $client = 0) use ($db): void {
	$client = $client ?: (int)$db->fetchOne('SELECT clientid FROM user WHERE id = ?', [$user]);
	Zend_Auth::getInstance()->getStorage()->write((object)['id' => $user, 'clientid' => $client]);
	Zend_Registry::set('User', ['id' => $user, 'clientid' => $client, 'admin' => (int)$db->fetchOne('SELECT admin FROM user WHERE id = ?', [$user])]);
	Zend_Registry::set('Client', ['id' => $client, 'parentid' => 0, 'modules' => []]);
};
foreach ([[3, 7, 0], [4, 7, 1], [5, 8, 0]] as [$id, $client, $deleted]) $db->insert('manufacturer', ['id' => $id, 'name' => 'Hersteller ' . $id, 'clientid' => $client, 'deleted' => $deleted] + $required('manufacturer'));

// A library version with its stored content: tenant, bytes, content type, record document, withdrawn.
$document = 0;
$version = static function (int $client, string $bytes, array $values = []) use ($db, &$document): int {
	$sha = hash('sha256', $bytes);
	$path = DEEC_Storage::library($client, $sha);
	if (!is_file(BASE_PATH . '/' . $path)) {
		if (!is_dir(dirname(BASE_PATH . '/' . $path))) mkdir(dirname(BASE_PATH . '/' . $path), 0770, true);
		file_put_contents(BASE_PATH . '/' . $path, $bytes);
	}
	$db->query('INSERT IGNORE INTO librarycontent (clientid, sha256, size, contenttype, created) VALUES (?, ?, ?, ?, NOW())', [$client, $sha, strlen($bytes), $values['type'] ?? 'application/pdf']);
	$db->insert('librarydocument', ['clientid' => $client, 'title' => 'Katalog ' . ++$document, 'record' => $values['record'] ?? null, 'recordid' => isset($values['record']) ? 1 : null, 'readers' => $values['readers'] ?? null,
		'created' => '2026-01-01 10:00:00', 'createdby' => 71]);
	$db->insert('libraryversion', ['clientid' => $client, 'knowledgeid' => (int)$db->lastInsertId(), 'filename' => 'katalog.pdf', 'contenttype' => $values['type'] ?? 'application/pdf', 'size' => $values['size'] ?? strlen($bytes),
		'sha256' => $sha, 'status' => 'ok', 'withdrawn' => $values['withdrawn'] ?? null, 'created' => '2026-01-01 10:00:00', 'createdby' => 71, 'modified' => '2026-01-01 10:00:00', 'modifiedby' => 71]);
	return (int)$db->lastInsertId();
};
$text = static fn(int $page): array => [[20, 20, "Seite $page mit genug lesbarem Text für die Prüfung der Teile."]];
$table = static fn(array $rows): array => PdfTableFixtures::table([20, 70, 120], 30, $rows);
$head = ['Modell', 'Leistung', 'Gewicht'];
$pages = array_map($text, range(1, 12));
$pages[2] = $table([$head, ['MX-10', '10,2', '95'], ['MX-12', '12,4', '98']]);
$pages[4] = $table([$head, ['MX-14', '14,1', '102']]);
$pages[5] = $table([['MX-16', '16,0', '110'], ['MX-18', '18,3', '121']]);
$twelve = PdfTableFixtures::pdf($pages);
$worker = new Items_Service_SourceWorker($db);
$file = static fn(int $id): array => $db->fetchRow('SELECT state, error, pages, claimtoken, heartbeat FROM sourcejobfile WHERE id = ?', [$id]);
$ranges = static fn(int $id): array => array_map(static fn($row) => [(int)$row['firstpage'], (int)$row['lastpage'], $row['state']], $db->fetchAll('SELECT firstpage, lastpage, state FROM sourcejobblock WHERE fileid = ? ORDER BY firstpage', [$id]));

// --- Cases --------------------------------------------------------------------------------------------------------------
$as(71);
$source = new Items_Service_Source();
check(fails(static fn() => $source->create('Katalog 2026', 5)) === 'ITEMS_SOURCE_MANUFACTURER' && fails(static fn() => $source->create('Katalog 2026', 4)) === 'ITEMS_SOURCE_MANUFACTURER', 'A foreign or removed manufacturer is refused');
check(fails(static fn() => $source->create('  ', 3)) === 'ITEMS_SOURCE_TITLE' && fails(static fn() => $source->create(str_repeat('x', 256), 3)) === 'ITEMS_SOURCE_TITLE', 'A case needs a title of at most 255 characters');
$job = $source->create('Katalog 2026', 3);
$plain = $source->create('Ohne Hersteller', null);
check($job > 0 && $plain > $job, 'A case with its manufacturer or without one');
$as(74);
check(fails(static fn() => (new Items_Service_Source())->create('Katalog', 3)) === 'MESSAGES_ACCESS_DENIED', 'Creating a case needs the item edit right');

// --- Files: only versions of the own library the creator reads ----------------------------------------------------------
$as(71);
$own = $version(7, $twelve);
$id = $source->capture($job, $own);
check($id > 0 && $source->capture($job, $own) === $id, 'A version of the own library; the same content again gives the same file');
check($db->fetchRow('SELECT sourceclientid, sha256, kind, state FROM sourcejobfile WHERE id = ?', [$id]) === ['sourceclientid' => '7', 'sha256' => hash('sha256', $twelve), 'kind' => 'pdf', 'state' => 'pending'], 'The checksum is copied from the version');
$foreign = $version(8, PdfTableFixtures::pdf([$text(1)]));
$record = $version(7, PdfTableFixtures::pdf([$text(2)]), ['record' => 'contacts/contact']);
$withdrawn = $version(7, PdfTableFixtures::pdf([$text(3)]), ['withdrawn' => '2026-12-27 11:00:00']);
$sheet = $version(7, 'a;b', ['type' => 'text/csv']);
$large = $version(7, PdfTableFixtures::pdf([$text(4)]), ['size' => Items_Service_Source::limit() + 1]);
foreach ([[$foreign, 'ITEMS_SOURCE_NOT_FOUND', 'a version of another tenant'], [$record, 'ITEMS_SOURCE_NOT_FOUND', 'a record document'], [$withdrawn, 'ITEMS_SOURCE_WITHDRAWN', 'a withdrawn version'],
	[$sheet, 'ITEMS_SOURCE_TYPE', 'a file that is no PDF'], [$large, 'ITEMS_SOURCE_SIZE', 'a file over the limit'], [999999, 'ITEMS_SOURCE_NOT_FOUND', 'an unknown version']] as [$versionId, $code, $what]) {
	check(fails(static fn() => $source->capture($job, $versionId)) === $code, "Refused: $what");
}
check(fails(static fn() => $source->capture(999999, $own)) === 'ITEMS_SOURCE_NOT_FOUND', 'An unknown case');
$as(81);
check(fails(static fn() => (new Items_Service_Source())->capture($job, $foreign)) === 'ITEMS_SOURCE_NOT_FOUND', 'The case of another tenant');
$as(72);
check(fails(static fn() => (new Items_Service_Source())->capture($plain, $own)) === 'ITEMS_SOURCE_NOT_FOUND', 'Item rights without documents rights add nothing');
$as(73);
check(fails(static fn() => (new Items_Service_Source())->capture($plain, $own)) === 'ITEMS_SOURCE_NOT_FOUND', 'Staff do not add a document not released to them');
$as(71, 8);
check(fails(static fn() => (new Items_Service_Source())->capture($job, $own)) === 'MESSAGES_ACCESS_DENIED', 'Switched to another tenant: no home library');
$as(71);
$db->update('manufacturer', ['deleted' => 1], 'id = 3');
check(fails(static fn() => $source->capture($job, $version(7, PdfTableFixtures::pdf([$text(5)])))) === 'ITEMS_SOURCE_MANUFACTURER', 'The manufacturer of the case was removed');
$db->update('manufacturer', ['deleted' => 0], 'id = 3');

// --- The worker: parts, end and result ----------------------------------------------------------------------------------
$run = $worker->run(60);
check($run['status'] === 'ok' && $run['done'] === 1 && $run['blocks'] === 3 && $run['takeover'] === [] && $run['lost'] === 0, 'One file in three parts: ' . json_encode($run));
check($ranges($id) === [[1, 5, 'ok'], [6, 10, 'ok'], [11, 12, 'ok']] && $file($id) === ['state' => 'done', 'error' => null, 'pages' => '12', 'claimtoken' => null, 'heartbeat' => null], 'Parts 1–5, 6–10 and 11–12; done, claim cleared');
$whole = DEEC_Pdf_Tables::read($twelve, hash('sha256', $twelve));
$result = $source->result($id);
check($result['complete'] && $result['read'] === [[1, 5], [6, 10], [11, 12]] && $result['missing'] === [] && $result['tables'] === $whole['tables'] && count($result['tables']) === 2, 'The read API gives the tables of read(), complete');
check($worker->run(60)['files'] === 0, 'Nothing left to read');
// Results only for users of the case tenant who read the source version.
$as(73);
check(fails(static fn() => (new Items_Service_Source())->result($id)) === 'ITEMS_SOURCE_NOT_FOUND', 'Staff who do not read the source document see no result');
$as(81);
check(fails(static fn() => (new Items_Service_Source())->result($id)) === 'ITEMS_SOURCE_NOT_FOUND', 'Another tenant sees no result');
$as(74);
check(fails(static fn() => (new Items_Service_Source())->result($id)) === 'MESSAGES_ACCESS_DENIED', 'Without item rights no result');
$as(71);
// A part whose result no longer matches its checksum counts as missing; the file is no longer complete.
$db->query("UPDATE sourcejobblock SET result_json = REPLACE(result_json, 'MX-16', 'MX-99') WHERE fileid = ? AND firstpage = 6", [$id]);
$result = $source->result($id);
check(!$result['complete'] && $result['read'] === [[1, 5], [11, 12]] && $result['missing'] === [[6, 10]] && !str_contains(json_encode($result['tables']), 'MX-99'), 'A changed part is missing, never shown');
// The result is read again whenever a part or its match with the checksum changes, also after an earlier result of the
// same file in the same process (KO on A1).
$db->query("UPDATE sourcejobblock SET result_json = REPLACE(result_json, 'MX-99', 'MX-16') WHERE fileid = ? AND firstpage = 6", [$id]);
check($source->result($id)['complete'] && $source->result($id)['tables'] === $whole['tables'], 'The restored part is read again');
$as(73);
check(fails(static fn() => (new Items_Service_Source())->result($id)) === 'ITEMS_SOURCE_NOT_FOUND', 'The last result is not given to a user who does not read the document');
$as(71);

// --- Rules again before reading -----------------------------------------------------------------------------------------
$queue = static function (string $bytes, int $job) use ($source, $version): array { $versionId = $version(7, $bytes); return [$versionId, $source->capture($job, $versionId)]; };
[$versionId, $gone] = $queue(PdfTableFixtures::pdf([$text(6)]), $plain);
$db->update('libraryversion', ['withdrawn' => '2026-12-27 12:00:00'], ['id = ?' => $versionId]);
[, $left] = $queue(PdfTableFixtures::pdf([$text(7)]), $plain);
$db->update('sourcejobfile', ['createdby' => 72], ['id = ?' => $left]);
[$changedId, $changed] = $queue(PdfTableFixtures::pdf([$text(8)]), $plain);
$path = BASE_PATH . '/' . DEEC_Storage::library(7, $db->fetchOne('SELECT sha256 FROM libraryversion WHERE id = ?', [$changedId]));
file_put_contents($path, strrev(file_get_contents($path)));
$run = $worker->run(60);
check($file($gone)['error'] === 'withdrawn' && $file($left)['error'] === 'rights' && $file($changed)['error'] === 'storage' && $run['failed'] === 3 && $ranges($gone) === [] && $ranges($changed) === [],
	'Withdrawn, the creator no longer reads it, other bytes stored: failed with its code, nothing read');
[, $maker] = $queue(PdfTableFixtures::pdf([$text(9)]), $job);
$db->update('manufacturer', ['deleted' => 1], 'id = 3');
$worker->run(60);
check($file($maker)['state'] === 'failed' && $file($maker)['error'] === 'rights', 'The manufacturer of the case was removed before reading');
$db->update('manufacturer', ['deleted' => 0], 'id = 3');
[, $broken] = $queue("%PDF-1.4\n" . str_repeat('kaputt ', 50), $plain);
[, $locked] = $queue(PdfTableFixtures::pdf([$text(10)], false, 'geheim'), $plain);
$worker->run(60);
check($file($broken)['error'] === 'defect' && $file($locked)['error'] === 'protected' && $file($broken)['state'] === 'failed', 'A defect and a protected PDF');
[, $scan] = $queue(PdfTableFixtures::pdf([$text(1), []]), $plain);
$worker->run(60);
check($file($scan)['state'] === 'partial' && $file($scan)['error'] === 'scan', 'A page without text: partial with code scan');
$listed = array_column((new Items_Service_Source())->files($plain), null, 'id');
check($listed[$scan]['read'] === 2 && $listed[$scan]['scan'] === 1 && $listed[$changed]['scan'] === 0
	&& !array_filter($listed, static fn(array $one) => $one['state'] === 'done' && $one['scan'] !== 0), 'The list counts the pages read without text: one of two, none for the others');
// A page whose columns are not clear was not read (HWA1): the file is partial with code unclear, never done, and the page is
// named and not counted as read.
$tangled = array_merge($text(2), [[20, 30, 'Kennwert'], [45, 30, 'Angabe'], [25, 37, 'Ein längerer Eintrag quer'], [80, 37, 'Wert']]);
[, $unclear] = $queue(PdfTableFixtures::pdf([$text(1), $tangled, []]), $plain);
$worker->run(60);
$listed = array_column((new Items_Service_Source())->files($plain), null, 'id');
check($file($unclear)['state'] === 'partial' && $file($unclear)['error'] === 'unclear' && $listed[$unclear]['read'] === 2 && $listed[$unclear]['unclear'] === [2] && $listed[$unclear]['scan'] === 1
	&& $listed[$scan]['unclear'] === [], 'A page with unclear columns: partial, named and not counted as read: ' . json_encode([$file($unclear), $listed[$unclear]]));

// --- Slices, fairness, claims -------------------------------------------------------------------------------------------
$long = PdfTableFixtures::pdf(array_map($text, range(1, 105)));
[, $big] = $queue($long, $plain);
$other = $db->insert('sourcejob', ['clientid' => 8, 'title' => 'Fremder Fall', 'created' => '2026-01-01 10:00:00', 'createdby' => 81, 'modified' => '2026-01-01 10:00:00', 'modifiedby' => 81]) ? (int)$db->lastInsertId() : 0;
$foreignVersion = $version(8, PdfTableFixtures::pdf([$text(11)]));
$db->insert('sourcejobfile', ['clientid' => 8, 'jobid' => $other, 'sourceclientid' => 8, 'versionid' => $foreignVersion, 'sha256' => $db->fetchOne('SELECT sha256 FROM libraryversion WHERE id = ?', [$foreignVersion]),
	'kind' => 'pdf', 'state' => 'pending', 'created' => '2026-01-01 10:00:00', 'createdby' => 81, 'modified' => '2026-01-01 10:00:00']);
$small = (int)$db->lastInsertId();
$db->update('sourcejobfile', ['modified' => '2026-01-01 09:00:00'], ['id = ?' => $big]);
$run = $worker->run(60, true);
check($run['yielded'] === 1 && $run['blocks'] === Items_Service_SourceWorker::SLICE_BLOCKS && $file($big)['state'] === 'pending' && count($ranges($big)) === 20, 'A long file yields after 20 parts and waits again');
$run = $worker->run(60, true);
check($run['done'] === 1 && $file($small)['state'] === 'done' && $file($big)['state'] === 'pending', 'The other tenant comes next');
$run = $worker->run(60);
check($file($big)['state'] === 'done' && count($ranges($big)) === 21 && $ranges($big)[20] === [101, 105, 'ok'], 'The long file resumes where it stopped and ends: ' . json_encode($run));
$as(81);
check((new Items_Service_Source())->result($small)['complete'], 'The other tenant reads its own result');
$as(71);
// A fresh claim is not taken; an expired one is, and counted with its ids.
[, $claimed] = $queue(PdfTableFixtures::pdf([$text(12)]), $plain);
$db->query("UPDATE sourcejobfile SET state = 'running', claimtoken = ?, heartbeat = NOW() WHERE id = ?", [str_repeat('a', 32), $claimed]);
check($worker->run(60)['files'] === 0 && $file($claimed)['claimtoken'] === str_repeat('a', 32), 'A file being read by another run is left alone');
$db->query('UPDATE sourcejobfile SET heartbeat = NOW() - INTERVAL 11 MINUTE WHERE id = ?', [$claimed]);
$run = $worker->run(60);
check($run['done'] === 1 && $run['takeover'] === [['clientid' => 7, 'file' => $claimed]], 'An expired claim is taken over: ' . json_encode($run['takeover']));
// A claim lost while reading: the next part is not written.
[, $lost] = $queue(PdfTableFixtures::pdf(array_map($text, range(1, 12))), $plain);
$db->query('CREATE TRIGGER source_steal AFTER INSERT ON sourcejobblock FOR EACH ROW UPDATE sourcejobfile SET claimtoken = REPEAT(\'b\', 32) WHERE id = NEW.fileid');
$run = $worker->run(60);
$db->query('DROP TRIGGER source_steal');
check($run['lost'] === 1 && $ranges($lost) === [[1, 5, 'ok']] && $file($lost)['claimtoken'] === str_repeat('b', 32), 'A lost claim writes no further part: ' . json_encode($run));
// A closed case is not read.
$db->query("UPDATE sourcejobfile SET claimtoken = NULL, heartbeat = NULL, state = 'pending' WHERE id = ?", [$lost]);
$db->update('sourcejob', ['closed' => '2026-12-27 13:00:00'], ['id = ?' => $plain]);
check($worker->run(60)['files'] === 0, 'Files of a closed case wait');
$db->update('sourcejob', ['closed' => null], ['id = ?' => $plain]);
check($worker->run(60)['done'] === 1 && $ranges($lost) === [[1, 5, 'ok'], [6, 10, 'ok'], [11, 12, 'ok']], 'Reopened, it resumes after the part written');

// One file that cannot be read ends as failed; the next file of the same tenant is read in the same run.
[, $faulty] = $queue(PdfTableFixtures::pdf(array_map($text, range(1, 3))), $plain);
[, $after] = $queue(PdfTableFixtures::pdf(array_map($text, range(1, 4))), $plain);
$db->update('sourcejobfile', ['modified' => '2026-01-01 08:00:00'], ['id = ?' => $faulty]);
$db->query("CREATE TRIGGER source_fault BEFORE INSERT ON sourcejobblock FOR EACH ROW BEGIN IF NEW.fileid = $faulty THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic'; END IF; END");
$run = $worker->run(60);
$db->query('DROP TRIGGER source_fault');
check($file($faulty)['state'] === 'failed' && $file($faulty)['error'] === 'failed' && $file($faulty)['claimtoken'] === null && $file($after)['state'] === 'done' && $run['failed'] === 1 && $run['done'] === 1,
	'An error while reading one file fails it without its message, and the run goes on: ' . json_encode([$file($faulty), $file($after)]));
// A case closed while a file is read: no further part, the file waits again.
[, $closing] = $queue(PdfTableFixtures::pdf(array_map($text, range(1, 12))), $plain);
$db->query("CREATE TRIGGER source_close AFTER INSERT ON sourcejobblock FOR EACH ROW UPDATE sourcejob SET closed = NOW() WHERE id = NEW.jobid");
$run = $worker->run(60);
$db->query('DROP TRIGGER source_close');
check($ranges($closing) === [[1, 5, 'ok']] && $file($closing)['state'] === 'pending' && $file($closing)['claimtoken'] === null && $run['yielded'] === 1, 'Closed while being read: no further part, waits again');
$db->update('sourcejob', ['closed' => null], ['id = ?' => $plain]);
$worker->run(60);
check($file($closing)['state'] === 'done' && count($ranges($closing)) === 3, 'Reopened, it is read to the end');
// A different part already stored for the same pages is never counted as written.
[, $other] = $queue(PdfTableFixtures::pdf(array_map($text, range(1, 7))), $plain);
$db->query("CREATE TRIGGER source_twin AFTER UPDATE ON sourcejobfile FOR EACH ROW BEGIN IF NEW.id = $other AND OLD.claimtoken IS NOT NULL AND OLD.claimtoken = NEW.claimtoken AND OLD.pages IS NOT NULL AND NOT EXISTS (SELECT 1 FROM sourcejobblock WHERE fileid = NEW.id) THEN"
	. " INSERT INTO sourcejobblock (clientid, jobid, fileid, firstpage, lastpage, state, result_json, result_sha256, created) VALUES (NEW.clientid, NEW.jobid, NEW.id, 1, 5, 'ok', '{}', SHA2('{}', 256), NOW()); END IF; END");
$run = $worker->run(60, true);
$db->query('DROP TRIGGER source_twin');
// (The other part comes in the same transaction and goes with its rollback.)
check($run['failed'] === 1 && $run['blocks'] === 0 && $ranges($other) === [] && $file($other)['state'] === 'failed' && $file($other)['error'] === 'defect' && $file($other)['claimtoken'] === null, 'Another part under the same pages: not written, not counted, the file a defect: ' . json_encode([$run, $ranges($other), $file($other)]));
// A lock wait or a deadlock while a part is written is no fault of the file: it waits again and is read later.
foreach ([1205, 1213] as $errno) {
	[, $waiting] = $queue(PdfTableFixtures::pdf(array_map($text, range(1, 3))), $plain);
	$db->query("CREATE TRIGGER source_busy BEFORE INSERT ON sourcejobblock FOR EACH ROW BEGIN IF NEW.fileid = $waiting THEN SIGNAL SQLSTATE 'HY000' SET MYSQL_ERRNO = $errno, MESSAGE_TEXT = 'synthetic'; END IF; END");
	$run = $worker->run(60, true);
	$db->query('DROP TRIGGER source_busy');
	check($run['yielded'] === 1 && $run['failed'] === 0 && $ranges($waiting) === [] && $file($waiting)['state'] === 'pending' && $file($waiting)['error'] === null && $file($waiting)['claimtoken'] === null, "Database busy ($errno): the file waits again: " . json_encode([$run, $file($waiting)]));
	check($worker->run(60)['done'] === 1 && $file($waiting)['state'] === 'done', "Busy ($errno), then read to the end");
}
check(str_contains(file_get_contents($root . '/application/cli/source-worker.php'), 'posix_geteuid() === 0') && !str_contains(file_get_contents($root . '/application/cli/source-worker.php'), 'DomainException'), 'The background reader refuses to run as root, without an exception others could raise');

// --- Limits over a resume and at the page limit -------------------------------------------------------------------------
$fake = static function (int $file, int $job, int $first, int $last, array $values = []) use ($db): void {
	$json = json_encode($values + ['pages' => array_map(static fn($page) => ['page' => $page, 'state' => 'ok', 'words' => 1, 'tables' => 0], range($first, $last)), 'tables' => [], 'words' => 1, 'cells' => 0, 'seconds' => 0.1]);
	$db->insert('sourcejobblock', ['clientid' => 7, 'jobid' => $job, 'fileid' => $file, 'firstpage' => $first, 'lastpage' => $last, 'state' => 'ok', 'result_json' => $json, 'result_sha256' => hash('sha256', $json), 'created' => '2026-01-01 10:00:00']);
};
[, $words] = $queue(PdfTableFixtures::pdf(array_map($text, range(1, 9))), $plain);
$fake($words, $plain, 1, 5, ['words' => Items_Service_Source::WORDS - 10]);
$worker->run(60);
check($file($words)['state'] === 'partial' && $file($words)['error'] === 'limit' && $ranges($words) === [[1, 5, 'ok'], [6, 10, 'limit']], 'The words of the stored parts count: over the limit after a resume: ' . json_encode([$file($words), $ranges($words)]));
[, $time] = $queue(PdfTableFixtures::pdf(array_map($text, range(1, 9))), $plain);
$fake($time, $plain, 1, 5, ['seconds' => Items_Service_Source::SECONDS]);
$worker->run(60);
check($file($time)['error'] === 'limit' && count($ranges($time)) === 1, 'The reader time of the stored parts counts');
$exact = PdfTableFixtures::pdf(array_map($text, range(1, 6)));
[, $edge] = $queue($exact, $plain);
for ($first = 1; $first <= Items_Service_Source::PAGES; $first += 5) $fake($edge, $plain, $first, $first + 4);
$worker->run(60);
check($file($edge)['state'] === 'done', 'Read up to the page limit and the next page is after the end: done');
$more = PdfTableFixtures::pdf(array_map($text, range(1, Items_Service_Source::PAGES + 2)));
[, $over] = $queue($more, $plain);
for ($first = 1; $first <= Items_Service_Source::PAGES; $first += 5) $fake($over, $plain, $first, $first + 4);
$worker->run(60);
check($file($over)['state'] === 'partial' && $file($over)['error'] === 'pages' && count($ranges($over)) === Items_Service_Source::PAGES / 5, 'More pages than the limit: partial with code pages, nothing beyond');
// A stored part with fewer pages before the last one is a defect, never complete.
[, $gap] = $queue(PdfTableFixtures::pdf(array_map($text, range(1, 12))), $plain);
$fake($gap, $plain, 1, 4);
$fake($gap, $plain, 5, 9);
$worker->run(60);
check($file($gap)['state'] === 'failed' && $file($gap)['error'] === 'defect', 'Parts that do not follow the rule: defect');
// The page count of the file is progress only: a title that names other pages gives none.
[, $titled] = $queue(PdfTableFixtures::pdf(array_map($text, range(1, 7)), false, null, "Katalog\nPages: 1"), $plain);
$worker->run(60);
check($file($titled)['state'] === 'done' && $file($titled)['pages'] === null && $ranges($titled) === [[1, 5, 'ok'], [6, 7, 'ok']], 'A title with a pages line: no count, all pages read');
check(Items_Service_Source::ERRORS === array_values(array_unique(Items_Service_Source::ERRORS)) && !array_diff(array_filter($db->fetchCol('SELECT DISTINCT error FROM sourcejobfile')), Items_Service_Source::ERRORS), 'Errors are codes of the fixed list only');

// --- The operator import (application/cli/source-import.php) in a mirror of the installation -----------------------------
$mirror = $work . '/mirror';
foreach (['/application/cli', '/configs', '/files/import/source/7', '/files/import/source/8'] as $directory) mkdir($mirror . $directory, 0770, true);
symlink($root . '/library', $mirror . '/library');
foreach (glob($root . '/application/*') as $entry) if (basename($entry) !== 'cli') symlink($entry, $mirror . '/application/' . basename($entry));
foreach (['source-import.php', 'source-worker.php'] as $script) copy($root . '/application/cli/' . $script, $mirror . '/application/cli/' . $script);
file_put_contents($mirror . '/configs/database.ini', "[production]\nresources.db.adapter = pdo_mysql\nresources.db.params.host = localhost\nresources.db.params.unix_socket = \"$work/mysql.sock\"\n"
	. "resources.db.params.username = root\nresources.db.params.password = \"\"\nresources.db.params.dbname = source_test\n");
$script = static function (string $name, string ...$arguments) use ($mirror): array {
	$process = proc_open(array_merge(['php', $mirror . '/application/cli/' . $name], $arguments), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	$out = stream_get_contents($pipes[1]);
	$err = stream_get_contents($pipes[2]);
	return [proc_close($process), json_decode($out, true), $out . $err];
};
$import = static fn(string ...$arguments): array => $script('source-import.php', ...$arguments);
$inbox = $mirror . '/files/import/source/7/';
$catalog = PdfTableFixtures::pdf($pages);
file_put_contents($inbox . 'Katalog 2026.pdf', $catalog);
// Over 10 MiB: stored without its text (too large for the ordinary reader), read by the source path.
$large = PdfTableFixtures::raw('BT /F1 9 Tf 50 780 Td (Seite 1 mit genug lesbarem Text fuer die Pruefung der Teile.) Tj ET', random_bytes(11 * 1048576));
file_put_contents($inbox . 'gross.pdf', $large);
file_put_contents($inbox . 'liste.csv', "a;b\n");
file_put_contents($inbox . 'kaputt.pdf', 'kein PDF');
file_put_contents($mirror . '/files/aussen.pdf', $catalog);
symlink($mirror . '/files/aussen.pdf', $inbox . 'verweis.pdf');
link($mirror . '/files/aussen.pdf', $inbox . 'hart.pdf');
$handle = fopen($inbox . 'riesig.pdf', 'xb');
ftruncate($handle, Items_Service_Source::limit() + 1);
fclose($handle);
$versions = static fn(): int => (int)$db->fetchOne('SELECT COUNT(*) FROM libraryversion');
$cases = static fn(): int => (int)$db->fetchOne('SELECT COUNT(*) FROM sourcejob');
check(strlen($large) > Mail_Service_Text::SIZE && strlen($large) <= Items_Service_Source::limit(), 'The large fixture lies between both limits: ' . strlen($large));

[$code, $out, $raw] = $import('--client=7', '--user=71', '--title=Katalog MAXA', '--manufacturer=3', 'Katalog 2026.pdf', 'gross.pdf');
check($code === 0 && $out['status'] === 'ok' && is_int($out['case']) && array_column($out['files'], 'result') === ['added', 'added'] && array_column($out['files'], 'text') === ['ok', 'limit'], 'Two files stored, one case: ' . $raw);
check(array_column($out['files'], 'sha256') === [hash('sha256', $catalog), hash('sha256', $large)] && count(array_filter(array_column($out['files'], 'file'))) === 2 && !str_contains($raw, $mirror), 'Checksums and files of the case, no path in the output');
check(hash_file('sha256', $inbox . 'Katalog 2026.pdf') === hash('sha256', $catalog) && is_file($inbox . 'gross.pdf'), 'The originals stay in the import folder');
$case = $out['case'];
check($db->fetchRow('SELECT clientid, title, manufacturerid, createdby FROM sourcejob WHERE id = ?', [$case]) === ['clientid' => '7', 'title' => 'Katalog MAXA', 'manufacturerid' => '3', 'createdby' => '71'], 'The case of the tenant, created by the user');
$stored = $db->fetchRow('SELECT v.status, v.contenttype, v.createdby, v.audience, d.record FROM libraryversion v JOIN librarydocument d ON d.id = v.knowledgeid WHERE v.id = ?', [$out['files'][1]['version']]);
check($stored === ['status' => 'limit', 'contenttype' => 'application/pdf', 'createdby' => '71', 'audience' => null, 'record' => null] && is_file($mirror . '/' . Application_Service_DocumentStorage::place(7, hash('sha256', $large))), 'Stored like an upload, below the documents of the tenant: ' . json_encode($stored));
[$code, $read] = $script('source-worker.php', '--seconds=120');
check($code === 0 && $read['done'] === 2 && $read['failed'] === 0, 'The background reader reads both: ' . json_encode([$read, $db->fetchAll('SELECT state, error, pages FROM sourcejobfile WHERE jobid = ?', [$case])]));
[$code, $status, $raw] = $import('--client=7', '--user=71', '--case=' . $case, '--status');
check($code === 0 && array_column($status['files'], 'complete') === [true, true] && $status['files'][0]['read'] === [[1, 5], [6, 10], [11, 12]] && $status['files'][0]['tables'] === 2 && !str_contains($raw, 'MX-'), 'Status: both complete, counts and ranges without content: ' . $raw);

// The same content again: unchanged, and the same file of the case.
[$code, $out] = $import('--client=7', '--user=71', '--case=' . $case, 'Katalog 2026.pdf');
check($code === 0 && $out['files'][0]['result'] === 'unchanged' && $out['files'][0]['file'] === $status['files'][0]['file'], 'Imported again: unchanged, the file the case has');
$before = [$versions(), $cases()];
[$code, $out, $raw] = $import('--client=7', '--user=71', '--title=Leer', '../aussen.pdf', '..', 'verweis.pdf', 'hart.pdf', 'liste.csv', 'kaputt.pdf', 'riesig.pdf', 'fehlt.pdf');
check($code === 2 && $out['status'] === 'incomplete' && $out['case'] === null && array_column($out['files'], 'result') === ['path', 'path', 'path', 'path', 'type', 'defect', 'size', 'path'] && [$versions(), $cases()] === $before,
	'Outside the folder, a link, a hard link, no PDF, over the limit, missing: refused, nothing stored, no case: ' . $raw);
check(hash_file('sha256', $mirror . '/files/aussen.pdf') === hash('sha256', $catalog) && is_link($inbox . 'verweis.pdf'), 'The target of the link is untouched');
[$code, $out] = $import('--client=7', '--user=71', '--folder=999999', 'Katalog 2026.pdf');
check($code === 2 && $out['files'][0]['result'] === 'folder', 'An unknown folder');
[$code, $out] = $import('--client=7', '--user=71', '--case=999999', 'Katalog 2026.pdf');
check($code === 2 && $out['files'][0]['source'] === 'notfound', 'An unknown case');
foreach ([['--user=72', 'items only'], ['--user=73', 'documents view only']] as [$user, $what]) {
	[$code, $out] = $import('--client=7', $user, 'Katalog 2026.pdf');
	check($code === 2 && $out === ['status' => 'forbidden'], "Forbidden: $what");
}
[$code, $out] = $import('--client=7', '--user=74', 'Katalog 2026.pdf');
check($code === 0 && $out['files'][0]['result'] === 'unchanged', 'A manager of the documents without item rights imports into the documents');
[$code, $out] = $import('--client=7', '--user=74', '--title=Ohne Artikelrecht', 'Katalog 2026.pdf');
check($code === 2 && $out === ['status' => 'forbidden'] && [$versions(), $cases()] === $before, 'A case needs the item edit right; nothing stored');
file_put_contents($mirror . '/files/import/source/8/fremd.pdf', $catalog);
foreach ([['--client=8', '--user=71'], ['--client=7', '--user=81'], ['--client=7', '--user=999']] as $pair) {
	[$code, $out] = $import(...array_merge($pair, ['Katalog 2026.pdf']));
	check($code === 2 && $out === ['status' => 'forbidden'], 'Another tenant or an unknown user: forbidden ' . implode(' ', $pair));
}
[$code, $out] = $import('--client=8', '--user=81', '--case=' . $case, '--status');
check($code === 0 && $out['files'] === [], 'The status of a case of another tenant shows nothing');
foreach ([['--user=71', 'Katalog 2026.pdf'], ['--client=7', '--user=71'], ['--client=7', '--user=71', '--case=1', '--title=x', 'a.pdf'], ['--client=7', '--user=71', '--manufacturer=3', 'a.pdf'],
	['--client=7', '--user=71', '--case=1', '--status', 'a.pdf'], ['--client=7', '--user=71', '--client=8', 'a.pdf'], ['--client=7', '--user=71', '--force', 'a.pdf'], ['--client=07', '--user=71', 'a.pdf']] as $arguments) {
	[$code, $out, $raw] = $import(...$arguments);
	check($code === 1 && str_contains($raw, '(arguments)') && !str_contains($raw, $mirror), 'Invalid arguments: ' . implode(' ', $arguments));
}
check($versions() === $before[0] && $cases() === $before[1], 'Nothing stored by refused calls');

// --- No HTTP path reads a document --------------------------------------------------------------------------------------
$http = array_merge(glob($root . '/application/controllers/*.php'), glob($root . '/application/modules/*/controllers/*.php'), glob($root . '/application/plugins/*.php'), [$root . '/index.php']);
$calls = array_filter($http, static fn(string $path) => preg_match('/SourceWorker|DEEC_Pdf_Tables::block|runHandle\s*\(|DEEC_Pdf_Reader::pages|DocumentStorage::open/', file_get_contents($path)));
check(count($http) > 20 && $calls === [], 'No controller, plugin or front controller calls the worker or the block reader: ' . json_encode(array_values($calls)));
$cli = static function (string ...$arguments) use ($root): array {
	$process = proc_open(array_merge(['php', $root . '/application/cli/source-worker.php'], $arguments), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	$out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
	return [proc_close($process), $out];
};
[$code, $out] = $cli('--seconds=0');
check($code === 1 && str_contains($out, '(arguments)') && !str_contains($out, $root), 'Invalid arguments: a fixed message, no path');
[$code, $out] = $cli('--help');
check($code === 0 && str_contains($out, '--once'), 'Help');

echo "PASS: $checks source path checks (cases, files, worker, read API, import)\n";
