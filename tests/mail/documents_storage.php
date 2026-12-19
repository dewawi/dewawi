<?php

// The protected library of the documents (DEEC_Storage, Application_Service_DocumentStorage): new files go there only once a
// protection check through the web server passed, and to the older place below files/mail before; reading uses the library
// first and the older place only while a content is not in the library, never after a damaged library file. The move of
// existing files in bounded, repeatable steps (size and SHA-256 before and after, intact targets kept, conflicts and
// missing files reported, nothing replaced or deleted), the way back including contents uploaded after the move, two
// tenants kept apart, a verdict bound to its installation folder, symbolic links, overwrites and unfinished writes, and the
// operator CLI. Synthetic data only; everything below the disposable directory of run.py.
require __DIR__ . '/bootstrap.php';

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
function fails(callable $run): string { try { $run(); return 'none'; } catch (Throwable $e) { return $e->getMessage() . '/' . $e->getCode(); } }

$db = Mail_Model_Database::adapter();
$work = (string)getenv('DEWAWI_MAIL_TEST');
foreach ([51 => 'Ablage 51', 52 => 'Ablage 52'] as $client => $name) $db->query('INSERT IGNORE INTO client (id, parentid, company, activated) VALUES (?, 0, ?, 1)', [$client, $name]);
foreach ([6201 => 51, 6202 => 52] as $id => $client) $db->insert('user', ['id' => $id, 'name' => 'Ablage ' . $id, 'password' => 'fixture', 'clientid' => $client, 'admin' => 1, 'activated' => 1, 'deleted' => 0]);
$as = static function (int $user, int $client): Application_Service_Documents { mailActor($user, $client, 1); return new Application_Service_Documents(Mail_Model_Database::adapter(), $client, $user); };
$text = static fn(string $title) => "$title\nSynthetische Testunterlage, keine echten Daten.";
$add = static fn(int $user, int $client, string $title) => $as($user, $client)->add($title . '.txt', 'text/plain', $text($title), 'text', null);
$sha = static fn(string $title) => hash('sha256', $text($title));
$library = static fn(int $client, string $title) => $work . '/' . DEEC_Storage::library($client, $sha($title));
$old = static fn(int $client, string $title) => $work . '/' . Application_Service_DocumentStorage::old($client, $sha($title));
$content = static fn(int $user, int $client, array $added) => $as($user, $client)->file($added['id'])['content'];
$storage = new Application_Service_DocumentStorage($db);
$temporaries = static fn() => count(array_filter(iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work . '/files', FilesystemIterator::SKIP_DOTS))), static fn($file) => str_ends_with((string)$file, '.tmp')));

// --- Before the protection check: the older place ----------------------------------------------------------------------
check(DEEC_Storage::protection() === ['state' => 'unchecked', 'checked' => null], 'A new installation is unchecked');
$before = [];
foreach (['Alt 1', 'Alt 2', 'Alt 3', 'Alt 4', 'Alt 5'] as $title) $before[$title] = $add(6201, 51, $title);
$foreign = $add(6202, 52, 'Fremd 1');
check(is_file($old(51, 'Alt 1')) && !file_exists($library(51, 'Alt 1')) && !is_dir($work . '/files/library/' . (new DEEC_Directory())->getShortUrl(51)),
	'Unchecked: new files go to the older place, nothing private into the library');
check($content(6201, 51, $before['Alt 2']) === $text('Alt 2'), 'Read from the older place');
check(fails(fn() => $storage->copy(51)) === 'STORAGE_UNPROTECTED/0', 'No copy into an unchecked library');

// --- Protection check ----------------------------------------------------------------------------------------------------
check(DEEC_Storage::judge(str_repeat('a', 32), array_fill(0, 8, '')) === 'unchecked' && DEEC_Storage::judge('../x', []) === 'unchecked', 'An unknown probe records nothing');
$probe = DEEC_Storage::probe();
check(count($probe['paths']) === 8 && is_file($work . '/' . $probe['paths'][0]) && in_array('files/library/', $probe['paths'], true), 'The probe and its spellings, thumbnail and listings');
check(DEEC_Storage::judge($probe['token'], array_fill(0, 7, '')) === 'unchecked' && !is_file($work . '/' . $probe['paths'][0]), 'Incomplete answers record nothing; the probe is used once');
$probe = DEEC_Storage::probe();
$answers = array_fill(0, 8, '');
$answers[3] = file_get_contents($work . '/' . $probe['paths'][0]);
check(DEEC_Storage::judge($probe['token'], $answers) === 'exposed' && DEEC_Storage::protection()['state'] === 'exposed', 'A delivered probe: exposed');
$add(6201, 51, 'Alt 6');
check(is_file($old(51, 'Alt 6')) && !file_exists($library(51, 'Alt 6')), 'Exposed: still the older place');
$probe = DEEC_Storage::probe();
$answers = array_fill(0, 8, '<html>Forbidden</html>');
$answers[0] = 'Not found: /files/library/probe/' . $probe['token'] . '.txt';
check(DEEC_Storage::judge($probe['token'], $answers) === 'protected', 'An error page repeating the address asked for is no exposure');
$probe = DEEC_Storage::probe();
$answers = array_fill(0, 8, '');
$answers[6] = '<a href="' . $probe['token'] . '.txt">listing</a>';
check(DEEC_Storage::judge($probe['token'], $answers) === 'exposed', 'A listing that names the probe: exposed');
$probe = DEEC_Storage::probe();
check(DEEC_Storage::judge($probe['token'], array_fill(0, 8, '')) === 'protected' && DEEC_Storage::protection()['state'] === 'protected' && DEEC_Storage::protection()['checked'] !== null,
	'Nothing delivered: protected');
check(!glob($work . '/files/library/probe/*.txt'), 'No probe is left');
// A verdict holds only for its installation folder and its library folder (moved or restored installations are checked again).
$copy = $work . '/moved';
mkdir($copy . '/files/library', 0770, true);
copy($work . '/files/library/protection.json', $copy . '/files/library/protection.json');
check(DEEC_Storage::protection($copy)['state'] === 'unchecked', 'A copied verdict does not hold for another folder');

// --- After the check: the library ---------------------------------------------------------------------------------------
$new = $add(6201, 51, 'Neu 1');
check(is_file($library(51, 'Neu 1')) && !file_exists($old(51, 'Neu 1')) && $content(6201, 51, $new) === $text('Neu 1'), 'Protected: new files only into the library, read from there');
check(str_starts_with(DEEC_Storage::library(51, $sha('Neu 1')), 'files/library/' . (new DEEC_Directory())->getShortUrl(51) . '/' . substr($sha('Neu 1'), 0, 2) . '/'), 'Path files/library/<tenant>/<xx>/<sha256>');
check(substr(sprintf('%o', fileperms($library(51, 'Neu 1'))), -4) === '0640', 'Stored files are not world-readable');
check($content(6201, 51, $before['Alt 1']) === $text('Alt 1'), 'Contents not yet moved are read from the older place');

// --- Inventory and the move ---------------------------------------------------------------------------------------------
file_put_contents(dirname($old(51, 'Alt 1')) . '/' . str_repeat('f', 64), 'nobody');
$inventory = $storage->inventory(51, true);
check($inventory['files'] === 7 && $inventory['library'] === 1 && $inventory['old'] === 6 && $inventory['missing'] === 0 && $inventory['conflict'] === 0 && $inventory['left']['old'] === 1,
	'Inventory: ' . json_encode($inventory));
// A damaged library file and a lost original before the move.
mkdir(dirname($library(51, 'Alt 3')), 0770, true);
file_put_contents($library(51, 'Alt 3'), 'anders');
unlink($old(51, 'Alt 4'));
$inventory = $storage->inventory(51);
$problems = array_column($inventory['problems'], 'state', 'id');
ksort($problems);
$expected = [$before['Alt 3']['id'] => 'conflict', $before['Alt 4']['id'] => 'missing'];
ksort($expected);
check($inventory['conflict'] === 1 && $inventory['missing'] === 1 && $problems === $expected, 'Problems by version: ' . json_encode($inventory['problems']));
check(fails(fn() => $content(6201, 51, $before['Alt 3'])) === 'STORAGE_UNREADABLE/404', 'A damaged library file is never replaced by the older place when read');
$hashes = [];
foreach (glob($work . '/files/mail/' . (new DEEC_Directory())->getShortUrl(51) . '/knowledge/*/*') as $path) $hashes[$path] = hash_file('sha256', $path);
$total = ['checked' => 0, 'copied' => 0, 'kept' => 0, 'missing' => 0, 'conflict' => 0];
$next = '';
$steps = 0;
do {
	$step = $storage->copy(51, $next, 2);
	foreach ($total as $key => $count) $total[$key] = $count + $step[$key];
	if ($steps === 1) {
		// Interrupted and started again with the same step: the same contents are found intact.
		$again = $storage->copy(51, $next, 2);
		check($again['copied'] === 0 && $again['kept'] + $again['missing'] + $again['conflict'] === $again['checked'], 'A repeated step copies nothing twice');
	}
	$next = $step['next'];
	$steps++;
} while (!$step['done'] && $steps < 10);
check($steps === 4 && $total === ['checked' => 7, 'copied' => 4, 'kept' => 1, 'missing' => 1, 'conflict' => 1], 'The move in bounded steps: ' . json_encode($total) . ' in ' . $steps);
check(file_get_contents($library(51, 'Alt 3')) === 'anders', 'A conflict is left as it is');
$after = [];
foreach (array_keys($hashes) as $path) $after[$path] = is_file($path) ? hash_file('sha256', $path) : null;
check($after === $hashes, 'The older place is unchanged: nothing removed or replaced');
foreach (['Alt 1', 'Alt 2', 'Alt 5', 'Alt 6'] as $title) check(hash_file('sha256', $library(51, $title)) === $sha($title), 'Copied and checked: ' . $title);
$inventory = $storage->inventory(51, true);
check($inventory['library'] === 5 && $inventory['old'] === 0 && $inventory['missing'] === 1 && $inventory['conflict'] === 1, 'Inventory after the move: ' . json_encode($inventory));
check($temporaries() === 0, 'No unfinished temporary file is left');
check($storage->inventory(52)['old'] === 1 && !is_dir($work . '/files/library/' . (new DEEC_Directory())->getShortUrl(52)), 'The other tenant is untouched');
// The operator restores the two problems from a backup; the next run completes.
unlink($library(51, 'Alt 3'));
file_put_contents($old(51, 'Alt 4'), $text('Alt 4'));
$step = $storage->copy(51);
check($step['copied'] === 2 && $step['kept'] === 5 && $step['done'] && $storage->inventory(51, true)['library'] === 7, 'Started again after the repair: complete');
foreach ($before as $title => $added) check($content(6201, 51, $added) === $text($title), 'Read after the move: ' . $title);

// --- Storage safety -------------------------------------------------------------------------------------------------------
check(fails(fn() => DEEC_Storage::write(DEEC_Storage::library(51, $sha('Alt 1')), 'anders', hash('sha256', 'anders'))) === 'STORAGE_CONFLICT/0' && hash_file('sha256', $library(51, 'Alt 1')) === $sha('Alt 1'),
	'An existing file with other content is never overwritten');
check(fails(fn() => DEEC_Storage::write(DEEC_Storage::library(51, str_repeat('0', 64)), 'anders', str_repeat('0', 64))) === 'STORAGE_UNAVAILABLE/' . DEEC_Storage::WRITE
	&& !file_exists($work . '/' . DEEC_Storage::library(51, str_repeat('0', 64))) && $temporaries() === 0, 'Bytes that do not match their checksum are not kept');
check(DEEC_Storage::write(DEEC_Storage::library(51, $sha('Alt 1')), $text('Alt 1'), $sha('Alt 1')) === false, 'Writing the same content again is no change');
check(fails(fn() => DEEC_Storage::write('files/library/../../outside', 'x', hash('sha256', 'x'))) === 'STORAGE_UNAVAILABLE/' . DEEC_Storage::PATH, 'No path outside the installation');
check(fails(fn() => DEEC_Storage::read('files/library/../mail/x', 1, hash('sha256', 'x'))) === 'STORAGE_UNREADABLE/404', 'Reading outside is refused');
$short52 = (new DEEC_Directory())->getShortUrl(52);
$outside = $work . '/outside';
mkdir($outside);
@mkdir(dirname($work . '/files/library/' . $short52), 0770, true);
symlink($outside, $work . '/files/library/' . $short52);
check(fails(fn() => $add(6202, 52, 'Fremd 2')) === 'DOCSTORE_STORAGE/0' && !glob($outside . '/*'), 'No write through a symbolic link');
check(DEEC_Storage::state(DEEC_Storage::library(52, $sha('Fremd 1')), 1, $sha('Fremd 1')) === 'invalid', 'A symbolic link on the way is invalid');
unlink($work . '/files/library/' . $short52);
$add(6202, 52, 'Fremd 2');
check(is_file($library(52, 'Fremd 2')) && !file_exists($library(51, 'Fremd 2')), 'Each tenant in its own part of the library');

// --- The way back -------------------------------------------------------------------------------------------------------
$back = $storage->back(51);
check($back['copied'] === 1 && $back['kept'] === 6 && $back['done'] && hash_file('sha256', $old(51, 'Neu 1')) === $sha('Neu 1'), 'Way back: the content uploaded after the move is copied to the older place');
check($storage->back(51)['copied'] === 0, 'The way back can be repeated');
// An earlier version of DEWAWI reads the older place only.
foreach ($before + ['Neu 1' => $new] as $title => $added) check(Mail_Model_Database::read(Mail_Model_Database::knowledgePath(51, $sha($title)), strlen($text($title)), $sha($title)) === $text($title), 'Readable at the older place: ' . $title);

// --- The CLI ------------------------------------------------------------------------------------------------------------
copy(dirname(__DIR__, 2) . '/tools/documents-storage.php', $work . '/tools/documents-storage.php');
$cli = static function (array $arguments) use ($work): array {
	$process = proc_open(array_merge([PHP_BINARY, $work . '/tools/documents-storage.php'], $arguments, ['--socket=' . $work . '/mysql.sock', '--database=mail_test', '--db-user=root']), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes,
		null, ['PATH' => getenv('PATH'), 'DEWAWI_DB_PASSWORD' => '']);
	$out = stream_get_contents($pipes[1]);
	$err = stream_get_contents($pipes[2]);
	return [proc_close($process), json_decode($out, true), $err];
};
[$code, $status] = $cli(['status', '--client=51', '--verify']);
check($code === 0 && $status['protection'] === 'protected' && $status['tenants'][51]['library'] === 7 && array_keys($status['tenants']) === [51], 'CLI status: ' . json_encode($status));
[$code, $status] = $cli(['copy', '--client=52']);
check($code === 0 && $status['tenants'][52]['copied'] === 1 && is_file($library(52, 'Fremd 1')), 'CLI copy: ' . json_encode($status));
[$code, , $err] = $cli(['status', '--client=52', '--client=51']);
check($code === 1 && str_contains($err, 'Invalid argument'), 'CLI refuses repeated arguments');
[$code, , $err] = $cli(['status', '--socket=/x']);
check($code === 1, 'CLI refuses repeated connection arguments');
check(!str_contains(json_encode($cli(['status'])[1]), 'Alt'), 'CLI prints no names');

// The stages after this one start again from an unchecked installation.
unlink($work . '/files/library/protection.json');
check(DEEC_Storage::protection()['state'] === 'unchecked', 'Unchecked again for the next stages');

echo "PASS: $checks checks of the protected library (protection check, new files, reading order, move in steps, conflicts, way back, tenants, links, CLI)\n";
