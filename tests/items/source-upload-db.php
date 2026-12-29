<?php

// Run with: python3 tests/items/source-upload-db.py (isolated MariaDB and installation folder only).
// The upload of large manufacturer documents in parts (Items_Service_SourceUpload) and its background step
// (Items_Service_SourceWorker::uploads()): rights, names, sizes, protected storage, links, quota, parts out of order,
// repeated and wrong, finish, cancel, expiry and clean-up, and the takeover into documents and case. Synthetic PDFs only.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$work = $argv[1] ?? '';
if (!preg_match('#^/tmp/dewawi-source-upload-db-[a-zA-Z0-9_]+$#D', $work) || !is_dir($work)) { echo "SKIP: start the isolated database with python3 tests/items/source-upload-db.py\n"; exit; }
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

// Tenant 7: 71 and 75 administrators (documents and items), 72 items only, 74 documents only; tenant 8 with 81.
foreach ([7, 8] as $client) $db->insert('client', ['id' => $client, 'parentid' => 0, 'company' => 'Mandant ' . $client, 'activated' => 1] + $required('client'));
$items = json_encode(['item' => ['view', 'add', 'edit']]);
foreach ([71 => [7, 1, $items, null], 72 => [7, 0, $items, null], 74 => [7, 0, null, ['documents' => ['edit']]], 75 => [7, 1, $items, null], 81 => [8, 1, $items, null]] as $id => [$client, $admin, $rights, $default]) {
	$db->insert('user', ['id' => $id, 'name' => 'Konto ' . $id, 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => 0] + $required('user'));
	$db->insert('permission', ['userid' => $id, 'clientid' => $client, 'deleted' => 0, 'items' => $rights, 'default' => $default ? json_encode($default) : null]);
}
$as = static function (int $user, int $client = 0) use ($db): void {
	$client = $client ?: (int)$db->fetchOne('SELECT clientid FROM user WHERE id = ?', [$user]);
	Zend_Auth::getInstance()->getStorage()->write((object)['id' => $user, 'clientid' => $client]);
	Zend_Registry::set('User', ['id' => $user, 'clientid' => $client, 'admin' => (int)$db->fetchOne('SELECT admin FROM user WHERE id = ?', [$user])]);
	Zend_Registry::set('Client', ['id' => $client, 'parentid' => 0, 'modules' => []]);
};
foreach ([[3, 7], [5, 8]] as [$id, $client]) $db->insert('manufacturer', ['id' => $id, 'name' => 'Hersteller ' . $id, 'clientid' => $client, 'deleted' => 0] + $required('manufacturer'));

$text = static fn(int $page): array => [[20, 20, "Seite $page mit genug lesbarem Text für die Prüfung der Teile."]];
$part = Items_Service_SourceUpload::PART;
// A PDF of three parts: two whole and one short.
$big = PdfTableFixtures::raw('BT /F1 9 Tf 50 780 Td (Seite 1 mit genug lesbarem Text fuer die Pruefung der Teile.) Tj ET', random_bytes(2 * $part + 100000));
$small = PdfTableFixtures::pdf([$text(1), $text(2)]);
$stream = static function (string $bytes) { $handle = fopen('php://temp', 'w+b'); fwrite($handle, $bytes); rewind($handle); return $handle; };
$send = static function (Items_Service_SourceUpload $upload, string $token, string $bytes, int $index, ?int $length = null, ?string $body = null) use ($part, $stream): array {
	$chunk = $body ?? substr($bytes, ($index - 1) * $part, $part);
	return $upload->part($token, $index, $length ?? strlen($chunk), $stream($chunk));
};
$folder = $work . '/' . Items_Service_SourceUpload::ROOT . '/7';
$left = static fn(string $token): array => array_values(array_diff(scandir($folder . '/' . $token) ?: [], ['.', '..']));

$as(71);
$source = new Items_Service_Source();
$job = $source->create('Katalog', 3);

// --- Rights and storage -------------------------------------------------------------------------------------------------
foreach ([72 => 'items only', 74 => 'documents only'] as $user => $what) {
	$as($user);
	check(fails(static fn() => new Items_Service_SourceUpload()) === 'forbidden', "No upload: $what");
}
$as(71, 8);
check(fails(static fn() => new Items_Service_SourceUpload()) === 'forbidden', 'No upload while switched into another tenant');
$as(71);
check(fails(static fn() => (new Items_Service_SourceUpload())->start('katalog.pdf', 100, $job)) === 'storage' && !is_dir($work . '/' . Items_Service_SourceUpload::ROOT), 'Unprotected storage: refused, nothing created');
mkdir($work . '/files/library', 0770, true);
$stat = stat($work . '/files/library');
file_put_contents($work . '/files/library/protection.json', json_encode(['place' => realpath($work) . '|' . $stat['dev'] . ':' . $stat['ino'], 'state' => 'protected', 'checked' => '2026-12-29 10:00:00']));
check(DEEC_Storage::protection()['state'] === 'protected', 'The storage counts as protected');
mkdir($work . '/elsewhere');
symlink($work . '/elsewhere', $work . '/' . Items_Service_SourceUpload::ROOT);
check(fails(static fn() => (new Items_Service_SourceUpload())->start('katalog.pdf', 100, $job)) === 'storage' && scandir($work . '/elsewhere') === ['.', '..'], 'A link as upload folder: refused, its target untouched');
unlink($work . '/' . Items_Service_SourceUpload::ROOT);

// --- Start ----------------------------------------------------------------------------------------------------------------
$upload = new Items_Service_SourceUpload();
foreach (['../katalog.pdf', 'liste.csv', "ka\ntalog.pdf", '', str_repeat('x', 252) . '.pdf'] as $name) check(fails(static fn() => $upload->start($name, 100, $job)) === 'name', 'Refused name: ' . json_encode($name));
check(fails(static fn() => $upload->start('katalog.pdf', 0, $job)) === 'size' && fails(static fn() => $upload->start('katalog.pdf', Items_Service_Source::limit() + 1, $job)) === 'size', 'Empty or over the limit');
check(fails(static fn() => $upload->start('katalog.pdf', 100, 999999)) === 'case', 'An unknown case');
$db->insert('sourcejob', ['clientid' => 8, 'title' => 'Fremd', 'created' => '2026-01-01', 'createdby' => 81, 'modified' => '2026-01-01', 'modifiedby' => 81]);
$foreign = (int)$db->lastInsertId();
check(fails(static fn() => $upload->start('katalog.pdf', 100, $foreign)) === 'case', 'The case of another tenant');
$started = $upload->start('Katalog 2026.pdf', strlen($big), $job);
$token = $started['token'];
check(preg_match('/^[0-9a-f]{32}$/D', $token) && $started['parts'] === 3 && $started['part'] === $part, 'Started: token and three parts');
check((fileperms($folder . '/' . $token) & 0777) === 0770 && $left($token) === ['upload.json'] && (fileperms($folder . '/' . $token . '/upload.json') & 0777) === 0640, 'Folder 0770, upload.json 0640, nothing else');

// --- Parts ----------------------------------------------------------------------------------------------------------------
check(fails(static fn() => $send($upload, $token, $big, 2, $part - 1)) === 'size' && fails(static fn() => $send($upload, $token, $big, 2, null, substr($big, $part, $part - 10))) === 'size', 'A wrong length or a short body');
check(fails(static fn() => $send($upload, $token, $big, 2, $part, substr($big, $part, $part) . 'zu viel')) === 'size', 'A body longer than its length');
check(fails(static fn() => $send($upload, $token, $big, 0)) === 'parts' && fails(static fn() => $send($upload, $token, $big, 4, 10, '0123456789')) === 'parts', 'A part number outside the file');
check($left($token) === ['upload.json'], 'Refused parts leave no file');
check(fails(static fn() => $send($upload, $token, $big, 1, $part, str_repeat('x', $part))) === 'type', 'The first part must start a PDF');
check($send($upload, $token, $big, 3)['received'] === [3] && $send($upload, $token, $big, 1)['received'] === [1, 3], 'Parts out of order');
check($send($upload, $token, $big, 1)['received'] === [1, 3], 'The same part again with the same bytes');
check(fails(static fn() => $send($upload, $token, $big, 3, null, strrev(substr($big, 2 * $part)))) === 'conflict', 'The same part with other bytes');
check(fails(static fn() => $upload->finish($token)) === 'incomplete', 'Finish with a part missing');
foreach (['../../x', str_repeat('g', 32), strtoupper($token)] as $bad) check(fails(static fn() => $upload->status($bad)) === 'notfound', 'Refused token: ' . $bad);
$as(75);
check(fails(static fn() => (new Items_Service_SourceUpload())->status($token)) === 'notfound' && fails(static fn() => (new Items_Service_SourceUpload())->cancel($token)) === 'notfound', 'The upload of another user is not found');
$as(81);
check(fails(static fn() => (new Items_Service_SourceUpload())->status($token)) === 'notfound', 'Another tenant does not find it');
$as(71);
$send($upload, $token, $big, 2);
check($upload->finish($token)['state'] === 'complete' && $upload->status($token)['received'] === [1, 2, 3], 'Finished with all parts');
check(fails(static fn() => $send($upload, $token, $big, 2)) === 'conflict', 'No part after finishing');
check($left($token) === ['lock', 'part-1', 'part-2', 'part-3', 'upload.json'], 'Only the parts, upload.json and the lock: ' . json_encode($left($token)));

// --- Quota and expiry -------------------------------------------------------------------------------------------------------
$second = $upload->start('Liste.pdf', strlen($small), $job)['token'];
$extra = $upload->start('Zwei.pdf', 100, $job)['token'];
check(fails(static fn() => $upload->start('Drei.pdf', 100, $job)) === 'quota', 'At most two unfinished uploads per user; a complete one waiting does not count');
$as(75);
$other = new Items_Service_SourceUpload();
$third = $other->start('Drei.pdf', 100, $job)['token'];
$fourth = $other->start('Vier.pdf', 100, $job)['token'];
check(fails(static fn() => $other->start('Fuenf.pdf', 100, $job)) === 'quota', 'At most four per tenant');
$other->cancel($fourth);
check(!is_dir($folder . '/' . $fourth), 'Cancelled: the folder is gone');
$as(71);
$upload->cancel($extra);
$as(71);
$saved = Items_Service_SourceUpload::load($folder, $second);
Items_Service_SourceUpload::save($folder, $second, ['created' => time() - 25 * 3600] + $saved);
check(fails(static fn() => $upload->status($second)) === 'expired', 'An unfinished upload after 24 hours has expired');

// --- The background step --------------------------------------------------------------------------------------------------
$worker = new Items_Service_SourceWorker($db);
$versions = static fn(): int => (int)$db->fetchOne('SELECT COUNT(*) FROM libraryversion');
// A part changed after finishing is never stored.
$tampered = $upload->start('Geaendert.pdf', strlen($small), $job)['token'];
$send($upload, $tampered, $small, 1);
$upload->finish($tampered);
file_put_contents($folder . '/' . $tampered . '/part-1', strrev($small));
$count = $worker->uploads();
check($count === ['stored' => 1, 'refused' => 1, 'removed' => 1] && !is_dir($folder . '/' . $second), 'One stored, the changed one refused, the expired one removed: ' . json_encode($count));
check(Items_Service_SourceUpload::load($folder, $tampered)['result'] === 'incomplete' && Items_Service_SourceUpload::load($folder, $tampered)['state'] === 'failed', 'The changed upload keeps its code');
$stored = Items_Service_SourceUpload::load($folder, $token);
check($stored['state'] === 'imported' && $stored['result'] === 'added' && is_int($stored['version']) && is_int($stored['file']) && $versions() === 1, 'The complete upload is a document and a file of the case');
check($left($token) === ['lock', 'upload.json'] && $left($tampered) === ['lock', 'upload.json'], 'Stored or refused, the parts are gone at once: ' . json_encode($left($token)));
$as(71);
check($upload->status($token)['result'] === 'added' && $upload->status($token)['file'] === $stored['file'], 'Its user sees the result');
check($db->fetchRow('SELECT v.filename, v.createdby, v.size, v.sha256, d.record FROM libraryversion v JOIN librarydocument d ON d.id = v.knowledgeid WHERE v.id = ?', [$stored['version']])
	=== ['filename' => 'Katalog 2026.pdf', 'createdby' => '71', 'size' => (string)strlen($big), 'sha256' => hash('sha256', $big), 'record' => null], 'Stored as an upload of its user');
check($db->fetchRow('SELECT jobid, state, createdby FROM sourcejobfile WHERE id = ?', [$stored['file']]) === ['jobid' => (string)$job, 'state' => 'pending', 'createdby' => '71'], 'Waiting in the case for the reader');
$run = $worker->run(60);
check($run['done'] === 1 && $source->files($job)[0]['state'] === 'done' && $source->files($job)[0]['name'] === 'Katalog 2026.pdf', 'Read; the page lists it by name: ' . json_encode($run));
// An unexpected error with one upload (here the database refuses its file in the case) ends only that upload with a
// plain reason; the upload of another tenant is stored, the reader runs, and the failed upload is not tried again.
$poison = $source->create('Gestoert', 3);
$db->query("CREATE TRIGGER source_upload_fault BEFORE INSERT ON sourcejobfile FOR EACH ROW BEGIN IF NEW.jobid = $poison THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fault'; END IF; END");
$broken = $upload->start('Gestoert.pdf', strlen($small), $poison)['token'];
$send($upload, $broken, $small, 1);
$upload->finish($broken);
$as(81);
$eight = (new Items_Service_Source())->create('Mandant 8', 5);
$neighbour = new Items_Service_SourceUpload();
$healthy = $neighbour->start('Nachbar.pdf', strlen($small), $eight)['token'];
$send($neighbour, $healthy, $small, 1);
$neighbour->finish($healthy);
$as(71);
$count = $worker->uploads();
$failed = Items_Service_SourceUpload::load($folder, $broken);
check($count === ['stored' => 1, 'refused' => 1, 'removed' => 0] && $failed['state'] === 'failed' && $failed['result'] === 'failed' && $left($broken) === ['lock', 'upload.json'], 'One faulty upload fails alone: ' . json_encode($count));
check($upload->status($broken)['result'] === 'failed' && in_array('failed', Items_Service_SourceUpload::CODES, true), 'Its user sees a plain reason');
check(Items_Service_SourceUpload::load($work . '/' . Items_Service_SourceUpload::ROOT . '/8', $healthy)['state'] === 'imported', 'The upload of the other tenant is stored');
check($worker->uploads() === ['stored' => 0, 'refused' => 0, 'removed' => 0] && is_array($worker->run(10)), 'The failed upload is not tried again, and the reader runs');
$db->query('DROP TRIGGER source_upload_fault');

// Rights withdrawn between finishing and the background step: nothing stored.
$late = $upload->start('Spaet.pdf', strlen($small), $job)['token'];
$send($upload, $late, $small, 1);
$upload->finish($late);
$db->update('user', ['admin' => 0], 'id = 71');
$before = $versions();
$worker->uploads();
$db->update('user', ['admin' => 1], 'id = 71');
check(Items_Service_SourceUpload::load($folder, $late)['result'] === 'forbidden' && $versions() === $before, 'No longer a manager: refused, nothing stored');
// Old results are removed; a link inside an upload folder is removed, never followed.
file_put_contents($work . '/ziel.txt', 'bleibt');
symlink($work . '/ziel.txt', $folder . '/' . $late . '/part-2');
Items_Service_SourceUpload::save($folder, $late, ['finished' => time() - 25 * 3600] + Items_Service_SourceUpload::load($folder, $late));
$count = $worker->uploads();
check(!is_dir($folder . '/' . $late) && file_get_contents($work . '/ziel.txt') === 'bleibt' && $count['removed'] === 1, 'Removed after 24 hours, the target of a link untouched');
mkdir($work . '/fremd');
symlink($work . '/fremd', $folder . '/' . str_repeat('a', 32));
$worker->uploads();
check(scandir($work . '/fremd') === ['.', '..'] && is_link($folder . '/' . str_repeat('a', 32)), 'A linked upload folder is never entered');

// --- The texts of the page override no key of another catalog of the items (all load into one domain) ----------------------
foreach (['de_DE', 'en_US'] as $locale) {
	$own = array_keys(require $root . '/languages/' . $locale . '/items/source.php');
	foreach (glob($root . '/languages/' . $locale . '/items/*.php') as $catalog) {
		if (basename($catalog) !== 'source.php') check(!array_intersect($own, array_keys(require $catalog)), "$locale: source.php and " . basename($catalog) . ' share no key');
	}
}

// --- No request reads or stores a document --------------------------------------------------------------------------------
foreach (['SourceUpload', 'SourcePage'] as $class) {
	$code = implode('', array_map(fn($token) => is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]) : $token, token_get_all(file_get_contents($root . '/application/modules/items/services/' . $class . '.php'))));
	check(!preg_match('/->add\(|DEEC_Pdf_|::block\(|DocumentStorage::open|SourceWorker/', $code), "$class never reads or stores a document");
}

echo "PASS: $checks source upload checks (rights, storage, parts, quota, expiry, background step)\n";
