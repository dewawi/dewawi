<?php

// The sheet "Unterlagen" of the product import (Application_Service_DocumentList) after the flow (run.py): which library
// documents an item uses and which of them its downloads publish. Checked: plan, save and export on the import's own
// connection; rights (no documents role, no item rights, a foreign tenant, staff, a child tenant at its parent's item);
// expired, withdrawn and blocked versions; hidden documents answer like missing ones; a public copy with the same content
// is recognised, not duplicated; copies stay private until the commit and a failed import leaves no public file.
require __DIR__ . '/bootstrap.php';
$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
	if (!$condition) { fwrite(STDERR, $message . "\n"); exit(1); }
	$checks++;
};
$downloads = BASE_PATH . '/media/4/1/41/downloads';
$staging = BASE_PATH . '/files/import/downloads';
$files = static fn(string $directory): array => is_dir($directory) ? array_values(array_diff(scandir($directory), ['.', '..'])) : [];
$identities = ['SYN-4161' => ['id' => 4161], 'SYN-4162' => ['id' => 4162]];
$line = 1;
$rows = static function (array ...$rows) use (&$line): array { return array_map(static function (array $row) use (&$line) { return ['_line' => ++$line] + $row; }, $rows); };
$plan = static function (array $rows, string $mode = 'add', int $client = 41, ?array $known = null) use ($db, $identities): array {
	$list = new Application_Service_DocumentList($db, $client);
	$validation = (new Items_Service_ImportValidation())->defer();
	$skipped = 0;
	$plan = $list->prepare($rows, $known ?? $identities, [], [], true, $validation, $mode, $skipped);
	$strip = static fn(array $entry) => array_intersect_key($entry, ['field' => 0, 'reason' => 0, 'context' => 0]);
	return [$list, $plan, array_map($strip, $validation->report()['errors']), array_map($strip, $validation->notices()['notices'])];
};
// The import's transaction: the rows locked, the plan written, the copies placed only after the commit.
$confirm = static function (Application_Service_DocumentList $list, array $plan, array $resolved = [], ?callable $before = null) use ($db): array {
	$db->beginTransaction();
	try {
		$list->state($plan);
		$list->save($plan, $resolved);
		if ($before) $before();
		$db->commit();
	} catch (Throwable $exception) {
		$db->rollBack();
		$list->discard();
		throw $exception;
	}
	return $list->commit();
};
$refused = static function (callable $call): string {
	try { $call(); } catch (Throwable $exception) { return $exception->getMessage(); }
	return '';
};
$reasons = static fn(array $errors): array => array_column($errors, 'reason');
$required = static function (string $table) use ($db): array {
	$values = [];
	foreach ($db->fetchAll("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'", [$table]) as $column) {
		$values[$column['COLUMN_NAME']] = str_contains($column['DATA_TYPE'], 'int') || in_array($column['DATA_TYPE'], ['decimal', 'float', 'double'], true) ? 0 : (in_array($column['DATA_TYPE'], ['date', 'datetime', 'timestamp'], true) ? '2026-01-01' : '');
	}
	return $values;
};

// Tenant 41: two items, a foreign item, two tenant languages, a staff account 4104 with all item rights.
libraryActor(4101);
$db->insert('item', ['id' => 4161, 'sku' => 'SYN-4161', 'title' => 'Erster Artikel', 'clientid' => 41, 'deleted' => 0] + $required('item'));
$db->insert('item', ['id' => 4162, 'sku' => 'SYN-4162', 'title' => 'Zweiter Artikel', 'clientid' => 41, 'deleted' => 0] + $required('item'));
$db->insert('item', ['id' => 4221, 'sku' => 'SYN-4221', 'title' => 'Fremder Artikel', 'clientid' => 42, 'deleted' => 0] + $required('item'));
foreach (['de_DE' => 'Deutsch', 'en_US' => 'English'] as $code => $name) $db->insert('language', ['code' => $code, 'name' => $name, 'clientid' => 41, 'deleted' => 0]);
$all = ['view', 'add', 'edit', 'delete'];
$db->insert('user', ['id' => 4104, 'name' => 'Konto 4104', 'password' => 'fixture', 'clientid' => 41, 'admin' => 0, 'activated' => 1, 'deleted' => 0]);
$db->insert('permission', ['userid' => 4104, 'clientid' => 41, 'deleted' => 0, 'items' => json_encode(['item' => $all]), 'default' => json_encode(['documents' => ['view']])]);
$manager = Application_Service_Documents::home();
$open = $manager->createFolder(null, 'Produktunterlagen');
$manager->folderRules($open, ['readers' => 'staff', 'answers' => '', 'external' => '', 'send' => '1']);
$closed = $manager->createFolder(null, 'Vertraulich');
$manager->folderRules($closed, ['readers' => 'managers', 'answers' => '', 'external' => '', 'send' => '1']);
$add = static function (string $name, string $bytes, int $folder) use ($manager): array { $added = $manager->add($name, 'text/plain', $bytes, 'text', $folder); return [(int)$added['knowledge'], (int)$added['id']]; };
[$sheet, $sheetV1] = $add('Datenblatt Pumpe P7.txt', "Datenblatt P7\nAusgabe 1", $open);
[, $sheetV2] = $add('Datenblatt Pumpe P7.txt', "Datenblatt P7\nAusgabe 2", $open);
[$manual] = $add('Anleitung Pumpe P7.txt', "Anleitung P7\nSynthetisch", $open);
[$certificate, $certificateV] = $add('Zertifikat P7.txt', "Zertifikat P7\nSynthetisch", $open);
[$secret] = $add('Interne Kalkulation.txt', "Intern\nSynthetisch", $closed);
$check($sheetV1 !== $sheetV2 && count(array_unique([$sheet, $manual, $certificate, $secret])) === 4, 'The library documents were not set up as expected');
$db->update('libraryversion', ['label' => 'A1', 'language' => 'de', 'validfrom' => '2026-01-01'], ['id = ?' => $sheetV1]);
$db->update('libraryversion', ['label' => 'A2', 'language' => 'de'], ['id = ?' => $sheetV2]);
$db->update('libraryversion', ['label' => 'Z1', 'language' => 'fr', 'validuntil' => gmdate('Y-m-d', strtotime('-1 day'))], ['id = ?' => $certificateV]);
$db->update('librarydocument', ['doctype' => 'datasheet'], ['id = ?' => $sheet]);
$sha = static fn(int $version) => (string)$db->fetchOne('SELECT sha256 FROM libraryversion WHERE id = ?', [$version]);

// No documents role (4102) and no right to change the item (4103 only views items): refused per sheet and per item.
libraryActor(4102);
[, , $errors] = $plan($rows(['sku' => 'SYN-4161', 'document' => (string)$sheet]));
$check($reasons($errors) === ['documents_denied'], 'Without a documents role: ' . json_encode($errors));
libraryActor(4103);
[, , $errors] = $plan($rows(['sku' => 'SYN-4161', 'document' => (string)$sheet]));
$check($reasons($errors) === ['document_denied'], 'Without the right to change the item: ' . json_encode($errors));

// A foreign tenant: its account changes no item of 41, and a document of 41 is unknown at its own item.
libraryActor(4201);
[, , $errors] = $plan($rows(['sku' => 'SYN-4161', 'document' => (string)$sheet]), 'add', 41);
$check($reasons($errors) === ['document_denied'], 'A foreign account at an item of 41: ' . json_encode($errors));
[, , $foreign] = $plan($rows(['sku' => 'SYN-4221', 'document' => (string)$sheet, 'version' => 'A1', 'title' => 'Falsch']), 'add', 42, ['SYN-4221' => ['id' => 4221]]);
[, , $none] = $plan($rows(['sku' => 'SYN-4221', 'document' => '999999', 'version' => 'A1', 'title' => 'Falsch']), 'add', 42, ['SYN-4221' => ['id' => 4221]]);
$check($foreign === $none && $reasons($foreign) === ['document_missing'], 'A document of another tenant is told apart from a missing one: ' . json_encode([$foreign, $none]));

// Staff (4104): a document it does not read answers exactly like a missing number, also with wrong version and title
// cells; it uses readable documents, but publishes nothing.
libraryActor(4104);
libraryActor(4104);
[, , $hidden, $hiddenNotices] = $plan($rows(['sku' => 'SYN-4161', 'document' => (string)$secret, 'version' => 'X9', 'title' => 'Falsch', 'public' => 'ja']));
[, , $missing, $missingNotices] = $plan($rows(['sku' => 'SYN-4161', 'document' => '999999', 'version' => 'X9', 'title' => 'Falsch', 'public' => 'ja']));
$check($hidden === $missing && $hiddenNotices === $missingNotices && $hiddenNotices === [] && $reasons($hidden) === ['document_missing'], 'A hidden document is told apart from a missing one: ' . json_encode([$hidden, $missing, $hiddenNotices]));
[, $staffPlan, $errors] = $plan($rows(['sku' => 'SYN-4161', 'document' => (string)$sheet, 'public' => 'ja']));
$check($reasons($errors) === ['document_publish_role'], 'Staff may publish: ' . json_encode($errors));

// A child tenant's manager (4301, with all item rights) at an item of its parent: uses its documents there, never publishes.
$db->insert('permission', ['userid' => 4301, 'clientid' => 43, 'deleted' => 0, 'items' => json_encode(['item' => $all])]);
libraryActor(4301);
Zend_Registry::set('Client', ['id' => 43, 'parentid' => 41, 'modules' => ['items' => 41]]);
$child = Application_Service_Documents::home()->add('Kind Datenblatt.txt', 'text/plain', "Kind\nSynthetisch", 'text', null);
[, , $errors] = $plan($rows(['sku' => 'SYN-4161', 'document' => (string)$child['knowledge'], 'public' => 'ja']));
$check($reasons($errors) === ['document_publish_role'], 'A child manager publishes at its parent\'s item: ' . json_encode($errors));
$check((int)$db->fetchOne('SELECT COUNT(*) FROM media WHERE clientid = 41') === 0, 'A refused plan wrote a download');

// The manager: row errors for every cell that is not acceptable, nothing skipped silently.
libraryActor(4101);
[, , $errors] = $plan($rows(['sku' => 'SYN-4161', 'document' => (string)$sheet, 'version' => 'B7'], ['sku' => 'SYN-4161', 'document' => (string)$manual, 'public' => 'vielleicht'],
	['sku' => 'SYN-4161', 'document' => (string)$manual, 'ordering' => '-1'], ['sku' => 'SYN-4162', 'document' => (string)$certificate, 'public' => 'ja'], ['sku' => 'SYN-4162', 'document' => (string)$manual],
	['sku' => 'SYN-4162', 'document' => (string)$manual, 'version' => ''], ['sku' => 'SYN-9999', 'document' => (string)$manual], ['sku' => 'SYN-4162', 'document' => 'abc'], ['sku' => 'SYN-4162', 'document' => '']));
$check($reasons($errors) === ['document_version', 'document_public', 'document_ordering', 'document_publish_send', 'document_duplicate', 'reference_missing', 'document_missing', 'required'], 'Row errors: ' . json_encode($errors));
$db->update('libraryversion', ['withdrawn' => '2026-02-01 00:00:00'], ['id = ?' => $sheetV1]);
[, , $errors] = $plan($rows(['sku' => 'SYN-4161', 'document' => (string)$sheet, 'version' => 'A1']));
$check($reasons($errors) === ['document_version'], 'A withdrawn version is used: ' . json_encode($errors));
$db->update('libraryversion', ['withdrawn' => null], ['id = ?' => $sheetV1]);

// Using and publishing: version A1 fixed and public at position 5, the manual always newest, facts named, not written.
[$list, $first, $errors, $notices] = $plan($rows(['sku' => 'SYN-4161', 'document' => (string)$sheet, 'version' => 'a1', 'public' => 'ja', 'ordering' => '5', 'title' => 'Anderer Titel', 'doctype' => 'datasheet'],
	['sku' => 'SYN-4161', 'document' => (string)$manual, 'version' => '', 'public' => 'nein', 'ordering' => '2']));
$check($errors === [], 'The plan is refused: ' . json_encode($errors));
$check(array_column($notices, 'reason', 'field') === ['title' => 'document_fact', 'ordering' => 'document_ordering_unused'] && $notices[0]['context'] === ['value' => 'Datenblatt Pumpe P7'], 'Notices: ' . json_encode($notices));
$summary = Application_Service_DocumentList::summary($first);
$check($summary === ['documents' => 2, 'createdDocuments' => 2, 'changedDocuments' => 0, 'unchangedDocuments' => 0, 'removedDocuments' => 0, 'retainedDocuments' => 0, 'publishedDocuments' => 1, 'existingPublications' => 0], 'Summary: ' . json_encode($summary));
$check(Application_Service_DocumentList::publications($first) === [['line' => $line - 1, 'sku' => 'SYN-4161', 'document' => $sheet, 'title' => 'Datenblatt Pumpe P7', 'version' => 'A1', 'existing' => false]], 'The preview does not name the publication: ' . json_encode(Application_Service_DocumentList::publications($first)));
[, $again] = $plan($rows(['sku' => 'SYN-4161', 'document' => (string)$sheet, 'version' => 'a1', 'public' => 'ja', 'ordering' => '5', 'title' => 'Anderer Titel', 'doctype' => 'datasheet'],
	['sku' => 'SYN-4161', 'document' => (string)$manual, 'version' => '', 'public' => 'nein', 'ordering' => '2']));
$strip = static fn(array $plan) => array_map(static fn(array $entry) => array_diff_key($entry, ['line' => 0]), $plan['documents']);
$check($strip($again) === $strip($first), 'The plan is not deterministic');
$check($db->fetchAll("SELECT id FROM libraryuse WHERE record = 'items/item' AND recordid = 4161") === [] && $files($downloads) === [], 'The preview wrote something');

// A failed import after save(): nothing stays, no file became public, the staged copy is removed (discard).
$check($refused(static fn() => $confirm($list, $first, [], static function () { throw new RuntimeException('SIMULATED'); })) === 'SIMULATED', 'The simulated failure did not happen');
$check($db->fetchAll("SELECT id FROM libraryuse WHERE record = 'items/item' AND recordid = 4161") === [] && (int)$db->fetchOne('SELECT COUNT(*) FROM media WHERE clientid = 41') === 0, 'A failed import kept its rows');
$check($files($downloads) === [] && $files($staging) === [], 'A failed import left a file: ' . json_encode([$files($downloads), $files($staging)]));
// An import that ends before discard() (a crash): its staged copy lies only in the private folder.
[$list] = $plan($rows(['sku' => 'SYN-4161', 'document' => (string)$sheet, 'version' => 'A1', 'public' => 'ja', 'ordering' => '5'], ['sku' => 'SYN-4161', 'document' => (string)$manual]));
$db->beginTransaction();
$list->state($first);
$list->save($first, []);
$db->rollBack();
$leftover = $files($staging);
$check(count($leftover) === 1 && $files($downloads) === [] && !str_starts_with(realpath($staging), realpath(BASE_PATH . '/media')), 'A crashed import left a public file: ' . json_encode([$leftover, $files($downloads)]));
touch($staging . '/' . $leftover[0], time() - 2 * 86400);

// The import: uses written on the import's connection, the copy public only after the commit, with the version's facts.
[$list] = $plan([]);
$failed = $confirm($list, $first);
$check($failed === [] && !in_array($leftover[0], $files($staging), true) && $files($staging) === [], 'The import failed or left staged copies: ' . json_encode([$failed, $files($staging)]));
$uses = $db->fetchPairs("SELECT documentid, versionid FROM libraryuse WHERE record = 'items/item' AND recordid = 4161 AND recordclientid = 41 ORDER BY documentid");
$check($uses === [$sheet => (string)$sheetV1, $manual => null], 'Uses: ' . json_encode($uses));
$media = $db->fetchAll("SELECT title, url, ordering, doctype, language, revision, validfrom, validuntil FROM media WHERE clientid = 41 AND module = 'items' AND controller = 'item' AND parentid = 4161 AND type = 'download' AND deleted = 0");
$check($media === [['title' => 'Datenblatt Pumpe P7', 'url' => 'Datenblatt-Pumpe-P7.txt', 'ordering' => '5', 'doctype' => 'datasheet', 'language' => 'de_DE', 'revision' => 'A1', 'validfrom' => '2026-01-01', 'validuntil' => null]], 'Download: ' . json_encode($media));
$check($files($downloads) === ['Datenblatt-Pumpe-P7.txt'] && hash_file('sha256', $downloads . '/Datenblatt-Pumpe-P7.txt') === $sha($sheetV1), 'The public copy differs from the library');
$check((int)$db->fetchOne("SELECT COUNT(*) FROM librarylog WHERE clientid = 41 AND action = 'published' AND fileid = ? AND knowledgeid = ? AND actor = 4101", [$sheetV1, $sheet]) === 1, 'The publication is not logged');

// An import that ends after the database commit, before commit() placed its copy, while another item's file has the same
// name: its download stays hidden, so no item shows another item's file; the staged copy lies only in the private folder.
$db->insert('item', ['id' => 4164, 'sku' => 'SYN-4164', 'title' => 'Vierter Artikel', 'clientid' => 41, 'deleted' => 0] + $required('item'));
[$list, $ended] = $plan($rows(['sku' => 'SYN-4164', 'document' => (string)$sheet, 'version' => 'A2', 'public' => 'ja']), 'add', 41, ['SYN-4164' => ['id' => 4164]]);
$db->beginTransaction();
$list->state($ended);
$list->save($ended, []);
$db->commit();
$hiddenRows = $db->fetchAll("SELECT url, deleted FROM media WHERE clientid = 41 AND parentid = 4164 AND type = 'download'");
$check($hiddenRows === [['url' => 'Datenblatt-Pumpe-P7.txt', 'deleted' => '1']] && $files($downloads) === ['Datenblatt-Pumpe-P7.txt'] && hash_file('sha256', $downloads . '/Datenblatt-Pumpe-P7.txt') === $sha($sheetV1) && count($files($staging)) === 1,
	'An import ended before placing shows a download: ' . json_encode([$hiddenRows, $files($downloads), $files($staging)]));
$check((new Application_Service_DocumentList($db, 41))->export([4164])[0][3] === '0', 'The hidden download counts as public');
foreach ($files($staging) as $file) unlink($staging . '/' . $file);

// The same file again: the copy is recognised by its content, nothing duplicated; "nein" never removes a download.
[$list, $repeat, $errors, $notices] = $plan($rows(['sku' => 'SYN-4161', 'document' => (string)$sheet, 'version' => 'A1', 'public' => 'ja', 'ordering' => '7'], ['sku' => 'SYN-4161', 'document' => (string)$manual]));
$summary = Application_Service_DocumentList::summary($repeat);
$check($errors === [] && $summary['unchangedDocuments'] === 2 && $summary['publishedDocuments'] === 0 && $summary['existingPublications'] === 1 && Application_Service_DocumentList::publications($repeat)[0]['existing'] === true, 'The public copy is not recognised: ' . json_encode([$errors, $summary]));
$confirm($list, $repeat);
$check($files($downloads) === ['Datenblatt-Pumpe-P7.txt'] && $db->fetchCol("SELECT ordering FROM media WHERE clientid = 41 AND parentid = 4161 AND type = 'download' AND deleted = 0") === ['7'], 'The copy was duplicated or its position not taken');
[, , $errors, $notices] = $plan($rows(['sku' => 'SYN-4161', 'document' => (string)$sheet, 'version' => 'A1', 'public' => 'nein']));
$check($errors === [] && $reasons($notices) === ['document_published'], 'A public copy with "nein" is not named: ' . json_encode($notices));

// A version whose language no tenant language matches (fr): published without a language, with a notice. The second
// item takes the certificate's newest version: the expired Z1 may not be sent, so a version is added that may.
[, $certificateV2] = $add('Zertifikat P7.txt', "Zertifikat P7\nAusgabe 2", $open);
$db->update('libraryversion', ['label' => 'Z2', 'language' => 'fr'], ['id = ?' => $certificateV2]);
[$list, $french, $errors, $notices] = $plan($rows(['sku' => 'SYN-4162', 'document' => (string)$certificate, 'public' => 'yes']));
$check($errors === [] && $reasons($notices) === ['document_language'], 'The language notice is missing: ' . json_encode([$errors, $notices]));

// Between preview and confirmation the version is withdrawn: the locked state differs (the fingerprint refuses), and
// save() writes nothing even if called; the same for a version no longer released for sending (T1).
$fingerprint = static function (Application_Service_DocumentList $list, array $plan) use ($db): string { $db->beginTransaction(); $state = $list->state($plan); $db->rollBack(); return hash('sha256', serialize($state)); };
$before = $fingerprint($list, $french);
$db->update('libraryversion', ['withdrawn' => gmdate('Y-m-d H:i:s'), 'revision' => new Zend_Db_Expr('revision + 1')], ['id = ?' => $certificateV2]);
$check($fingerprint($list, $french) !== $before, 'The fingerprint misses a withdrawal');
$check($refused(static fn() => $confirm($list, $french)) !== '' && $files($staging) === [] && (int)$db->fetchOne('SELECT COUNT(*) FROM media WHERE clientid = 41 AND parentid = 4162') === 0
	&& $db->fetchAll("SELECT id FROM libraryuse WHERE record = 'items/item' AND recordid = 4162") === [], 'A withdrawn version was used or published');
$db->update('libraryversion', ['withdrawn' => null], ['id = ?' => $certificateV2]);
[$list, $french] = $plan($rows(['sku' => 'SYN-4162', 'document' => (string)$certificate, 'public' => 'yes']));
$before = $fingerprint($list, $french);
$db->update('libraryversion', ['send' => 0], ['id = ?' => $certificateV2]);
$check($fingerprint($list, $french) !== $before, 'The fingerprint misses a blocked version');
$check($refused(static fn() => $confirm($list, $french)) === 'MEDIA_UNAVAILABLE' && $files($staging) === [] && (int)$db->fetchOne('SELECT COUNT(*) FROM media WHERE clientid = 41 AND parentid = 4162') === 0, 'A blocked version was published');
$db->update('libraryversion', ['send' => null], ['id = ?' => $certificateV2]);
// The account loses its documents role between preview and confirmation: refused as well.
[$list, $french] = $plan($rows(['sku' => 'SYN-4162', 'document' => (string)$certificate, 'public' => 'yes']));
$before = $fingerprint($list, $french);
$db->update('user', ['admin' => 0], ['id = ?' => 4101]);
$check($fingerprint($list, $french) !== $before && $refused(static fn() => $confirm($list, $french)) !== '' && (int)$db->fetchOne('SELECT COUNT(*) FROM media WHERE clientid = 41 AND parentid = 4162') === 0, 'A lost role is not noticed');
$db->update('user', ['admin' => 1], ['id = ?' => 4101]);
[$list, $french] = $plan($rows(['sku' => 'SYN-4162', 'document' => (string)$certificate, 'public' => 'yes']));
$check($confirm($list, $french) === [] && $db->fetchCol("SELECT language FROM media WHERE clientid = 41 AND parentid = 4162 AND deleted = 0") === [null], 'The French version is not published without a language');

// Another public file with the same name: the copy takes the next free name, never replaces it.
$db->update('librarydocument', ['title' => 'Datenblatt Pumpe P7'], ['id = ?' => $manual]);
$db->update('libraryversion', ['label' => 'M1'], ['clientid = ?' => 41, 'knowledgeid = ?' => $manual]);
[$list, $named] = $plan($rows(['sku' => 'SYN-4161', 'document' => (string)$manual, 'public' => 'ja']));
$confirm($list, $named);
$check($files($downloads) === ['Datenblatt-Pumpe-P7-1.txt', 'Datenblatt-Pumpe-P7.txt', 'Zertifikat-P7.txt'] && hash_file('sha256', $downloads . '/Datenblatt-Pumpe-P7.txt') === $sha($sheetV1), 'A public file was replaced: ' . json_encode($files($downloads)));
$check($db->fetchCol("SELECT url FROM media WHERE clientid = 41 AND parentid = 4161 AND type = 'download' AND deleted = 0 ORDER BY id") === ['Datenblatt-Pumpe-P7.txt', 'Datenblatt-Pumpe-P7-1.txt'], 'The download does not name its file');

// A new item of the file (placeholder id) and replace: the file's documents stay, others of the library are taken off,
// the item's own files stay.
$own = Application_Service_RecordDocuments::open('items', 'item', 4162)->upload('Eigenes Foto.txt', 'text/plain', 'eigen');
$own['document'] = (int)$db->fetchOne('SELECT documentid FROM libraryuse WHERE id = ?', [$own['use']]);
[$list, $replaced, $errors] = $plan($rows(['sku' => 'SYN-4162', 'document' => (string)$own['document']], ['sku' => 'SYN-4162', 'document' => (string)$sheet, 'version' => 'A2'], ['sku' => 'NEU-1', 'document' => (string)$manual]), 'replace',
	41, $identities + ['NEU-1' => ['id' => -1]]);
$summary = Application_Service_DocumentList::summary($replaced);
$check($errors === [] && $summary['documents'] === 3 && $summary['createdDocuments'] === 2 && $summary['removedDocuments'] === 1 && $summary['unchangedDocuments'] === 1, 'Replace plan: ' . json_encode([$errors, $summary]));
$db->beginTransaction();
$db->insert('item', ['id' => 4163, 'sku' => 'NEU-1', 'title' => 'Neuer Artikel', 'clientid' => 41, 'deleted' => 0] + $required('item'));
$list->state($replaced);
$list->save($replaced, [-1 => 4163]);
$db->commit();
$check($list->commit() === [], 'The replace import failed');
$uses = $db->fetchPairs("SELECT documentid, versionid FROM libraryuse WHERE record = 'items/item' AND recordid = 4162 ORDER BY documentid");
$check($uses === [$sheet => (string)$sheetV2, (int)$own['document'] => null], 'Uses after replace: ' . json_encode($uses));
$check($db->fetchCol("SELECT documentid FROM libraryuse WHERE record = 'items/item' AND recordid = 4163") === [(string)$manual], 'The new item has not its document');
$check((int)$db->fetchOne('SELECT COUNT(*) FROM media WHERE clientid = 41 AND parentid = 4162 AND deleted = 0') === 1, 'Replace removed a download');

// Export: library documents only, as the user sees them, with the public state of the version shown.
$export = (new Application_Service_DocumentList($db, 41))->export([4162, 4161, 4221]);
$check($export === [['SYN-4161', (string)$sheet, 'A1', '1', '7', 'Datenblatt Pumpe P7', 'datasheet', 'de', '2026-01-01', ''], ['SYN-4161', (string)$manual, '', '1', (string)$db->fetchOne("SELECT ordering FROM media WHERE url = 'Datenblatt-Pumpe-P7-1.txt'"), 'Datenblatt Pumpe P7', 'manual', '', '', ''],
	['SYN-4162', (string)$sheet, 'A2', '0', '', 'Datenblatt Pumpe P7', 'datasheet', 'de', '', '']], 'Export: ' . json_encode($export));
$db->insert('libraryuse', ['clientid' => 41, 'documentid' => $secret, 'versionid' => null, 'recordclientid' => 41, 'record' => 'items/item', 'recordid' => 4161, 'created' => '2026-01-01 00:00:00', 'createdby' => 4101]);
libraryActor(4104);
$staff = (new Application_Service_DocumentList($db, 41))->export([4161]);
$check(count($staff) === 2 && !in_array((string)$secret, array_column($staff, 1), true), 'Staff exports a document it does not read');
libraryActor(4102);
$check((new Application_Service_DocumentList($db, 41))->export([4161]) === [], 'An account without documents role exports documents');

// Sources of values (RecordDocuments::source(), PD-04 b): a version of a document the item uses, with its state and page.
libraryActor(4101);
$records = static fn(int $item) => Application_Service_RecordDocuments::open('items', 'item', $item, 'upload');
$first = $records(4161)->source($sheetV1, 1);
$check($first !== null && $first['document'] === $sheet && $first['label'] === 'A1' && $first['language'] === 'de' && $first['state'] === 'current' && $first['public'] === true && $first['own'] === false && $first['sha256'] === $sha($sheetV1), 'Source A1: ' . json_encode($first));
// A2 starts no later than A1 (no start date): A1 is the newer valid version of the language, A2 is stale.
$check($records(4162)->source($sheetV2)['state'] === 'stale' && $records(4162)->source($sheetV2)['public'] === false, 'Source A2 is not stale or public');
$pages = (int)$db->fetchOne('SELECT pages FROM libraryversion WHERE id = ?', [$sheetV1]);
$check($records(4161)->source($sheetV1, 0) === null && $records(4161)->source($sheetV1, 70000) === null && ($pages === 0 || $records(4161)->source($sheetV1, $pages + 1) === null), 'A page out of range is accepted');
$check($records(4161)->source($certificateV) === null && $records(4161)->source(999999) === null && $records(4161)->sourceAllowed($certificateV) === false, 'A version of a document the item does not use is a source');
$ownVersion = (int)$own['version'];
$check($records(4162)->source($ownVersion)['own'] === true && $records(4162)->sourceAllowed($ownVersion) && $records(4161)->source($ownVersion) === null, 'The own file is no source of its item, or of another');
$db->update('libraryversion', ['withdrawn' => '2026-03-01 00:00:00'], ['id = ?' => $sheetV2]);
$check($records(4162)->source($sheetV2)['state'] === 'withdrawn' && !$records(4162)->sourceAllowed($sheetV2) && $records(4162)->sourceAllowed($sheetV1), 'A withdrawn version is allowed as a new source');
$db->update('libraryversion', ['withdrawn' => null], ['id = ?' => $sheetV2]);
$bySha = $records(4162)->sources($sha($sheetV1));
$check(array_column($bySha, 'version') === [$sheetV1] && $records(4161)->sources(str_repeat('0', 64)) === [] && $records(4161)->sources('kein-hash') === [], 'Sources by content: ' . json_encode($bySha));
// The confidential document used at 4161: its manager reads it; staff gets the same answer as for an unknown version.
$secretVersion = (int)$db->fetchOne('SELECT id FROM libraryversion WHERE knowledgeid = ?', [$secret]);
$check($records(4161)->sourceAllowed($secretVersion), 'The manager cannot name the confidential document');
libraryActor(4104);
$check($records(4161)->source($secretVersion) === $records(4161)->source(999999) && $records(4161)->source($secretVersion) === null && $records(4161)->sources($sha($secretVersion)) === [] && $records(4161)->source($sheetV1) !== null, 'Staff sees a source it does not read');
libraryActor(4201);
$check($records(4161) === null, 'A foreign tenant opens the item');

// A value names its source document through the item page (PE-7a, AttributeSettings field "source"): only a version
// sourceAllowed() accepts, its owner and version always written together (a composite key with one NULL column is not
// checked), cleared together; the value is then of document origin, and the short line names title, version and page.
// The owner is the version's own (libraryversion.clientid), never taken from the request. Clearing the source keeps the
// origin: it records where the value came from, as for a data set.
libraryActor(4101);
$db->insert('itematr', ['parentid' => 4161, 'itemid' => 4161, 'atrsetid' => 0, 'sku' => 'SYN-4161', 'title' => 'Fördermenge', 'value' => '7', 'ordering' => 1, 'clientid' => 41, 'deleted' => 0]);
$value = (int)$db->lastInsertId();
$settings = new Items_Service_AttributeSettings();
$pair = static fn(): array => $db->fetchRow('SELECT origin, sourceclientid, sourceversionid, sourcepage FROM itematr WHERE id = ?', [$value]);
$sourced = $settings->setAttribute(4161, $value, 'source', $sheetV1 . ':1');
$check($pair() === ['origin' => 'document', 'sourceclientid' => '41', 'sourceversionid' => (string)$sheetV1, 'sourcepage' => '1'] && $sourced['sourceKind'] === 'document'
	&& str_starts_with($sourced['sourceLabel'], 'Datenblatt Pumpe P7 · A1 · '), 'A document source is not stored as a pair: ' . json_encode([$pair(), $sourced['sourceLabel']]));
$stored = $pair();
foreach([$sheetV1 . ':0', $sheetV1 . ':65536', $sheetV1 . ':70000', $sheetV1 . ':', '0', $sheetV1 . ':1:2'] as $reference) $check($refused(static fn() => $settings->setAttribute(4161, $value, 'source', $reference)) === 'ITEMS_ATTRIBUTE_INVALID_REFERENCE' && $pair() === $stored, 'An invalid page or reference was stored: ' . $reference);
foreach([$certificateV, 999999] as $version) $check($refused(static fn() => $settings->setAttribute(4161, $value, 'source', (string)$version)) === 'ITEMS_ATTRIBUTE_DOCUMENT_NOT_FOUND' && $pair() === $stored, 'A version the item does not use was stored: ' . $version);
$db->update('libraryversion', ['withdrawn' => '2026-03-01 00:00:00'], ['id = ?' => $sheetV1]);
$check($refused(static fn() => $settings->setAttribute(4161, $value, 'source', (string)$sheetV1)) === 'ITEMS_ATTRIBUTE_DOCUMENT_NOT_FOUND' && $pair() === $stored, 'A withdrawn version was stored as a new source');
$check(str_contains($settings->forItem(4161)['groups'][0]['attributes'][0]['sourceLabel'], 'ITEMS_ATTRIBUTE_DOCUMENT_WITHDRAWN'), 'A withdrawn source is not named as such');
$db->update('libraryversion', ['withdrawn' => null], ['id = ?' => $sheetV1]);
$settings->review(4161, $value, true);
$settings->setAttribute(4161, $value, 'source', (string)$sheetV1);
$check($pair() === ['origin' => 'document', 'sourceclientid' => '41', 'sourceversionid' => (string)$sheetV1, 'sourcepage' => null] && $settings->forItem(4161)['groups'][0]['attributes'][0]['reviewState'] === 'changed', 'Another page kept the check: ' . json_encode($pair()));
$settings->setAttribute(4161, $value, 'source', '');
$check($pair() === ['origin' => 'document', 'sourceclientid' => null, 'sourceversionid' => null, 'sourcepage' => null], 'A source was not cleared as a pair');
$check((int)$db->fetchOne('SELECT COUNT(*) FROM itematr WHERE (sourceclientid IS NULL) <> (sourceversionid IS NULL)') === 0, 'A source half without its owner or version');
// Staff that does not read the confidential document cannot name it; a foreign tenant cannot reach the item.
libraryActor(4104);
$check($refused(static fn() => (new Items_Service_AttributeSettings())->setAttribute(4161, $value, 'source', (string)$secretVersion)) === 'ITEMS_ATTRIBUTE_DOCUMENT_NOT_FOUND' && $pair()['sourceversionid'] === null, 'Staff named a document it does not read');
libraryActor(4201);
$check($refused(static fn() => (new Items_Service_AttributeSettings())->setAttribute(4161, $value, 'source', (string)$sheetV1)) === 'ITEMS_ATTRIBUTE_NOT_FOUND' && $pair()['sourceversionid'] === null, 'A foreign tenant named a source');
libraryActor(4101);

echo "PASS: $checks checks of the documents sheet of the product import and of sources\n";
