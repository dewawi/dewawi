<?php

// Documents of a record (Application_Service_RecordDocuments): documents of the library are used at a record without
// releasing anything and are shown only to who reads them (also after a later restriction); own files of a record need
// only the record's rights, are never part of the library, get versions by name and are withdrawn, not deleted, when
// removed; adding needs the record's add right, removing its delete right; another tenant sees nothing, a child tenant
// sharing the contacts sees the record's own files but not the parent's library. Synthetic data only.
require __DIR__ . '/bootstrap.php';

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
function fails(callable $run): string { try { $run(); return 'none'; } catch (Throwable $e) { return $e->getMessage() . '/' . $e->getCode(); } }

// --- Tenants, accounts, contacts ---------------------------------------------------------------------------------------
// Tenant 41 with child tenant 42 (sharing the contacts of 41) and the unrelated tenant 43. 6101 administrates 41 (library
// manager) and may do everything with contacts; 6102 may view and add contacts, without documents; 6103 reads documents
// (staff) and may only view contacts; 6104 administrates 42 with all contact rights; 6105 works in tenant 43.
$db = Mail_Model_Database::adapter();
foreach ([41 => 0, 42 => 41, 43 => 0] as $client => $parent) $db->query('INSERT IGNORE INTO client (id, parentid, company, activated) VALUES (?, ?, ?, 1)', [$client, $parent, 'Datensatz ' . $client]);
$all = ['view', 'add', 'edit', 'delete'];
foreach ([6101 => [41, 1, $all, null], 6102 => [41, 0, ['view', 'add'], null], 6103 => [41, 0, ['view'], ['documents' => ['view']]], 6104 => [42, 1, $all, null], 6105 => [43, 0, $all, null]] as $id => [$client, $admin, $contacts, $default]) {
	$db->insert('user', ['id' => $id, 'name' => 'Datensatz ' . $id, 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => 0]);
	$db->insert('permission', ['userid' => $id, 'clientid' => $client, 'deleted' => 0, 'contacts' => json_encode(['contact' => $contacts]), 'default' => $default ? json_encode($default) : null]);
}
$required = static function (string $table) use ($db): array {
	$values = [];
	foreach ($db->fetchAll("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'", [$table]) as $column) {
		$values[$column['COLUMN_NAME']] = str_contains($column['DATA_TYPE'], 'int') || in_array($column['DATA_TYPE'], ['decimal', 'float', 'double'], true) ? 0 : (in_array($column['DATA_TYPE'], ['date', 'datetime', 'timestamp'], true) ? '2026-01-01' : '');
	}
	return $values;
};
foreach ([7101 => 41, 7102 => 43] as $id => $client) $db->insert('contact', ['id' => $id, 'contactid' => $id, 'catid' => 0, 'name1' => 'Synthetischer Kunde ' . $id, 'clientid' => $client, 'deleted' => 0] + $required('contact'));

$actor = static function (int $user): void {
	$client = (int)Mail_Model_Database::adapter()->fetchOne('SELECT clientid FROM user WHERE id = ?', [$user]);
	mailActor($user, $client, in_array($user, [6101, 6104], true) ? 1 : 0);
	Zend_Registry::set('Client', ['id' => $client, 'parentid' => $client === 42 ? 41 : 0, 'modules' => $client === 42 ? ['contacts' => 41] : []]);
};
$open = static function (int $user, int $contact = 7101, string $action = 'view') use ($actor): ?Application_Service_RecordDocuments {
	$actor($user);
	return Application_Service_RecordDocuments::open('contacts', 'contact', $contact, $action);
};
$titles = static fn(Application_Service_RecordDocuments $record) => array_column($record->all()['items'], 'title');
$text = static fn(string $title) => "$title\nSynthetische Testunterlage, keine echten Daten.";

// --- The library of tenant 41: one released folder, one document for managers only ---------------------------------
$actor(6101);
$manager = Application_Service_Documents::home();
$folder = $manager->createFolder(null, 'Freigegeben');
$manager->folderRules($folder, ['readers' => 'staff', 'answers' => '', 'external' => '', 'send' => '1']);
$open21 = $manager->add('Datenblatt R1.txt', 'text/plain', $text('Datenblatt R1'), 'text', $folder);
$closed21 = $manager->add('Kalkulation R2.txt', 'text/plain', $text('Kalkulation R2'), 'text', null);
$fixed21 = $manager->add('Anleitung R3.txt', 'text/plain', $text('Anleitung R3 Stand 1'), 'text', $folder);
check($open21['result'] === 'added' && $closed21['result'] === 'added' && $fixed21['result'] === 'added', 'Library documents for the checks');

// --- Who may open a record's documents ---------------------------------------------------------------------------------
check($open(6105) === null && $open(6101, 7102) === null && $open(6105, 7102) instanceof Application_Service_RecordDocuments, 'Only records of the own (or shared) tenant');
$actor(6101);
check(Application_Service_RecordDocuments::open('mail', 'index', 1) === null && Application_Service_RecordDocuments::open('contacts', 'contact', 0) === null && Application_Service_RecordDocuments::open('contacts', 'contact', 999999) === null,
	'No documents for other kinds of records, missing or unknown ids');
check($open(6103, 7101, 'upload') === null && $open(6102, 7101, 'delete') === null && $open(6103)->may('upload') === false && $open(6101)->may('delete'), 'Adding needs the add right, removing the delete right of the record');

// --- Using library documents: nothing is released --------------------------------------------------------------------
$record = $open(6101);
$before = $db->fetchAll('SELECT id, readers, answers, external, send FROM librarydocument WHERE clientid = 41 ORDER BY id');
$versionsBefore = $db->fetchAll('SELECT id, revision, send, audience, external FROM libraryversion WHERE clientid = 41 ORDER BY id');
check($record->attach([$open21['knowledge'], $closed21['knowledge'], $open21['knowledge']]) === ['added' => 2, 'present' => 0, 'skipped' => 0], 'Library documents used once each');
check($record->attach([$open21['knowledge']]) === ['added' => 0, 'present' => 1, 'skipped' => 0] && $record->attach([999999]) === ['added' => 0, 'present' => 0, 'skipped' => 1], 'Used again: present; unknown: skipped');
check($before === $db->fetchAll('SELECT id, readers, answers, external, send FROM librarydocument WHERE clientid = 41 ORDER BY id')
	&& $versionsBefore === $db->fetchAll('SELECT id, revision, send, audience, external FROM libraryversion WHERE clientid = 41 ORDER BY id'), 'Using documents changes no decision or revision');
check($titles($record) === ['Datenblatt R1', 'Kalkulation R2'] && $record->all()['hidden'] === 0, 'The manager sees both uses');
$staff = $open(6103);
check($titles($staff) === ['Datenblatt R1'] && $staff->all()['hidden'] === 1 && fails(fn() => $staff->attach([$open21['knowledge']])) === 'DOCSTORE_DENIED/403', 'Staff see only what they read; without the add right they add nothing');
$closedUse = (int)$db->fetchOne('SELECT id FROM libraryuse WHERE clientid = 41 AND documentid = ?', [$closed21['knowledge']]);
check(fails(fn() => $staff->file($closedUse)) === 'DOCSTORE_NOT_FOUND/404' && $staff->file($staff->all()['items'][0]['id'])['content'] === $text('Datenblatt R1'), 'A hidden use cannot be downloaded; a readable one can');
$plain = $open(6102);
check($plain->library() === null && $titles($plain) === [] && $plain->all()['hidden'] === 2 && fails(fn() => $plain->attach([$open21['knowledge']])) === 'DOCSTORE_DENIED/403', 'Without documents rights no library documents');

// A later restriction applies at once; a use never keeps a released copy.
$manager = (function () use ($actor) { $actor(6101); return Application_Service_Documents::home(); })();
$manager->folderRules($folder, ['readers' => 'managers', 'answers' => '', 'external' => '', 'send' => '1']);
check($titles($open(6103)) === [] && $open(6103)->all()['hidden'] === 2, 'Restricting the folder hides the use from staff at once');
$manager->folderRules($folder, ['readers' => 'staff', 'answers' => '', 'external' => '', 'send' => '1']);

// --- Fixed and following versions ---------------------------------------------------------------------------------------
$record = $open(6101);
check($record->attach([$fixed21['knowledge']], true)['added'] === 1, 'A use with a fixed version');
$actor(6101);
$second = Application_Service_Documents::home()->add('Anleitung R3.txt', 'text/plain', $text('Anleitung R3 Stand 2'), 'text', $folder);
$record = $open(6101);
$fixedItem = array_values(array_filter($record->all()['items'], static fn(array $item) => $item['document'] === $fixed21['knowledge']))[0];
check($second['result'] === 'version' && $fixedItem['fixed'] && $fixedItem['version'] === $fixed21['id'] && $fixedItem['newer'] === $second['id'] && $record->file($fixedItem['id'])['content'] === $text('Anleitung R3 Stand 1'),
	'A fixed version stays and tells the newer one');
$db->update('libraryuse', ['versionid' => null], ['id = ?' => $fixedItem['id']]);
$followItem = array_values(array_filter($open(6101)->all()['items'], static fn(array $item) => $item['id'] === $fixedItem['id']))[0];
check(!$followItem['fixed'] && $followItem['version'] === $second['id'] && $followItem['newer'] === null && $followItem['versions'] === 2, 'A use without fixed version shows the newest one');

// --- Own files of the record ------------------------------------------------------------------------------------------
$plain = $open(6102);
$own = $plain->upload('Aufmaß Küche.txt', 'text/plain', $text('Aufmaß Stand 1'));
check($own['result'] === 'added' && $titles($plain) === ['Aufmaß Küche'] && $plain->file($own['use'])['content'] === $text('Aufmaß Stand 1'), 'An own file without any documents right');
check($db->fetchRow('SELECT clientid, record, recordid FROM librarydocument WHERE id = (SELECT documentid FROM libraryuse WHERE id = ?)', [$own['use']]) === ['clientid' => '41', 'record' => 'contacts/contact', 'recordid' => '7101'],
	'The own file belongs to the record and its tenant');
$again = $plain->upload('Aufmaß Küche.txt', 'text/plain', $text('Aufmaß Stand 1'));
$next = $plain->upload('Aufmaß Küche.txt', 'text/plain', $text('Aufmaß Stand 2'));
$item = array_values(array_filter($plain->all()['items'], static fn(array $item) => $item['id'] === $own['use']))[0];
check($again['result'] === 'unchanged' && $next['result'] === 'version' && $next['use'] === $own['use'] && $item['versions'] === 2 && $item['version'] === $next['version']
	&& $plain->file($own['use'])['content'] === $text('Aufmaß Stand 2') && $plain->file($own['use'], $own['version'])['content'] === $text('Aufmaß Stand 1'), 'The same name is the next version; the same content nothing new');
check($plain->upload('Skript.exe', 'application/octet-stream', "MZ\x90\x00")['result'] === 'skipped' && $plain->upload('', 'text/plain', 'x')['reason'] === 'name' && $plain->upload('Leer.txt', 'text/plain', '')['result'] === 'skipped',
	'Files the documents do not take are skipped');
$copy = $plain->upload('Kopie Datenblatt.txt', 'text/plain', $text('Datenblatt R1'));
check($copy['result'] === 'added' && (int)$db->fetchOne('SELECT COUNT(*) FROM librarycontent WHERE clientid = 41 AND sha256 = ?', [hash('sha256', $text('Datenblatt R1'))]) === 1, 'Content the tenant has is kept once');
$actor(6101);
$library = Application_Service_Documents::home();
check($library->search('Aufmaß') === [] && $library->search('Kopie') === [] && $library->entry((int)$db->fetchOne('SELECT documentid FROM libraryuse WHERE id = ?', [$own['use']])) === null
	&& $library->add('Datenblatt R1 Kopie.txt', 'text/plain', $text('Datenblatt R1'), 'text', null)['result'] === 'unchanged', 'Own files are no part of the library; the library still knows its own copy');
check($titles($open(6103)) === ['Datenblatt R1', 'Anleitung R3', 'Aufmaß Küche', 'Kopie Datenblatt'] && $open(6105, 7101) === null, 'Own files for everyone who sees the record, never for another tenant');
$child = $open(6104);
check($child instanceof Application_Service_RecordDocuments && $titles($child) === ['Aufmaß Küche', 'Kopie Datenblatt'] && $child->all()['hidden'] === 3, 'A child tenant sharing the contacts sees own files, not the parent library');
$actor(6104);
$childDoc = Application_Service_Documents::home()->add('Prospekt Kind.txt', 'text/plain', $text('Prospekt Kind'), 'text', null);
check($open(6104)->attach([$childDoc['knowledge'], $open21['knowledge']]) === ['added' => 1, 'present' => 0, 'skipped' => 1] && in_array('Prospekt Kind', $titles($open(6104)), true)
	&& !in_array('Prospekt Kind', $titles($open(6101)), true) && $open(6101)->all()['hidden'] === 1, 'Each tenant uses its own library at a shared record');

// --- Removing ----------------------------------------------------------------------------------------------------------
$use = (int)$db->fetchOne('SELECT id FROM libraryuse WHERE clientid = 41 AND documentid = ?', [$open21['knowledge']]);
check(fails(fn() => $open(6103)->remove($use)) === 'DOCSTORE_DENIED/403' && fails(fn() => $open(6102)->remove($use)) === 'DOCSTORE_DENIED/403', 'Removing needs the delete right');
check(fails(fn() => $open(6101)->remove(999999)) === 'DOCSTORE_NOT_FOUND/404' && fails(fn() => $open(6105, 7102)->remove($use)) === 'DOCSTORE_NOT_FOUND/404', 'Uses of other records cannot be removed');
$open(6101)->remove($use);
check(!$db->fetchOne('SELECT id FROM libraryuse WHERE id = ?', [$use]) && $library->entry($open21['knowledge']) !== null, 'A library document is only removed from the record');
$open(6101)->remove($own['use']);
check(!$db->fetchOne('SELECT id FROM libraryuse WHERE id = ?', [$own['use']]) && !in_array('Aufmaß Küche', $titles($open(6101)), true)
	&& (int)$db->fetchOne("SELECT COUNT(*) FROM libraryversion WHERE clientid = 41 AND filename = 'Aufmaß Küche.txt' AND withdrawn IS NOT NULL") === 2
	&& (int)$db->fetchOne("SELECT COUNT(*) FROM librarylog WHERE clientid = 41 AND action = 'withdrawn'") === 1, 'An own file is withdrawn and kept');
check(fails(fn() => $open(6101)->file($own['use'])) === 'DOCSTORE_NOT_FOUND/404', 'A removed file is no longer downloaded');
$fresh = $open(6102)->upload('Aufmaß Küche.txt', 'text/plain', $text('Aufmaß Stand 3'));
check($fresh['result'] === 'added' && $fresh['use'] !== $own['use'], 'The same name later is a new own file');

echo "PASS: $checks record document, rights, release, version, own file, tenant and removal checks\n";
