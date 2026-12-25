<?php

// The tenant's documents (Application_Service_Documents): one check of rights for every use. New files without folder are for
// managers only; folder decisions are inherited, a document in several folders gets the strictest of all, a stricter
// decision below or on the document or version stays; moving, placing, taking out and assigning that would let staff do
// more is confirmed first; every change of rights counts up the revisions (what used a version before is refused, also
// when the same right is given back at once); reading and managing are a permission of their own (default/documents),
// independent of mailboxes; the legacy stock keeps exactly its reach (everyone with access to email) without guessed
// folders and without reaching readers who never had it, and can be restricted together; hidden documents
// leak neither names nor counts; another tenant (also a child tenant) and an account of another tenant see nothing.
// Details are prefilled only where clear. Synthetic data only.
require __DIR__ . '/bootstrap.php';

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }
function fails(callable $run): string { try { $run(); return 'none'; } catch (Throwable $e) { return $e->getMessage() . '/' . $e->getCode(); } }

// --- Tenants and accounts ---------------------------------------------------------------------------------------------
// Tenant 11 with its child tenant 12. 5801 administrates 11 (manager), 5802 may read documents (staff) without any mailbox,
// 5807 manages them by permission without being an administrator, 5806 works in a mailbox of 11 without that permission
// (earlier company knowledge only), 5803 is a user of 11 with other permissions and a deleted permission for documents,
// 5804 administrates 12, 5805 is a deactivated administrator of 11.
$db = Mail_Model_Database::adapter();
$now = gmdate('Y-m-d H:i:s');
foreach ([11 => 0, 12 => 11] as $client => $parent) $db->query('INSERT IGNORE INTO client (id, parentid, company, activated) VALUES (?, ?, ?, 1)', [$client, $parent, 'Unterlagen ' . $client]);
foreach ([5801 => [11, 1, 1], 5802 => [11, 0, 1], 5803 => [11, 0, 1], 5804 => [12, 1, 1], 5805 => [11, 1, 0], 5806 => [11, 0, 1], 5807 => [11, 0, 1]] as $id => [$client, $admin, $active]) {
	$db->insert('user', ['id' => $id, 'name' => 'Unterlagen ' . $id, 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => $active, 'deleted' => 0]);
}
$db->insert('mailbox', ['clientid' => 11, 'name' => 'Service', 'address' => 'service@unterlagen.test', 'type' => 'shared', 'aimode' => 'off', 'created' => $now, 'sendmode' => 'own', 'sendaddress' => 'service@unterlagen.test',
	'sendername' => 'Service', 'smtphost' => 'mail.test', 'smtpport' => 465, 'smtpsecure' => 'ssl', 'smtpauth' => 1, 'smtpuser' => 'service@unterlagen.test']);
$db->insert('mailboxuser', ['clientid' => 11, 'mailboxid' => (int)$db->lastInsertId(), 'userid' => 5806, 'canwork' => 1, 'cansend' => 1, 'created' => $now]);
$db->insert('permission', ['userid' => 5801, 'clientid' => 11, 'deleted' => 0, 'items' => json_encode(['item' => ['view']])]);
foreach ([[5802, ['documents' => ['view']], 0], [5807, ['documents' => ['view', 'edit']], 0], [5803, ['documents' => ['view', 'edit']], 1], [5803, ['index' => ['view']], 0], [5804, ['documents' => ['edit']], 0]] as [$user, $default, $deleted]) {
	$db->insert('permission', ['userid' => $user, 'clientid' => $user === 5804 ? 12 : 11, 'deleted' => $deleted, 'default' => json_encode($default)]);
}

$as = static function (int $user, int $client = 11): Application_Service_Documents { mailActor($user, $client, $user === 5801 || $user === 5804 ? 1 : 0); return new Application_Service_Documents(Mail_Model_Database::adapter(), $client, $user); };
$keep = ['readers' => 'keep', 'answers' => 'keep', 'external' => 'keep', 'send' => 'keep'];
$revision = static fn(int $file) => (int)$db->fetchOne('SELECT revision FROM libraryversion WHERE id = ?', [$file]);
$text = static fn(string $title, string $body) => "$title\n$body\nSynthetische Testunterlage, keine echten Daten.";

$role = static fn(int $client, int $user) => Application_Service_Documents::role($db, $client, $user);
check($role(11, 5801) === 'manager' && $role(11, 5807) === 'manager' && $role(11, 5802) === 'staff' && $role(11, 5806) === 'mail' && $role(11, 5803) === null
	&& $role(11, 5805) === null && $role(12, 5801) === null && $role(11, 5804) === null && $role(12, 5804) === 'manager',
	'Roles: administrators and the permission default/documents of the home tenant; a mailbox only keeps the earlier knowledge; no role through another or a child tenant, by a deleted permission or when deactivated');
check($as(5802)->page() && $as(5807)->page() && !$as(5806)->page() && $as(5806)->reader() && !$as(5803)->reader() && $as(5806)->tree() === [],
	'The page for readers and managers, without mailbox; a mailbox alone gives none');
check(fails(fn() => $as(5803)->folder(null)) === 'DOCSTORE_DENIED/403' && fails(fn() => $as(5806)->folder(null)) === 'DOCSTORE_DENIED/403' && fails(fn() => $as(5802)->createFolder(null, 'X')) === 'DOCSTORE_DENIED/403'
	&& is_int($as(5807)->createFolder(null, 'Verwaltet')), 'Without the permission nothing; staff change nothing; managing by permission works');
$db->delete('librarylog', ['clientid = 11']);
$db->delete('libraryfolder', ['clientid = 11']);

// --- New files without folder: managers only (4.5) ------------------------------------------------------------------
$manager = $as(5801);
$sheet = $manager->add('Datenblatt K40.txt', 'text/plain', $text('Datenblatt K40', 'Artikel DEMO-40-B, Montagesatz B-26.'), 'text', null);
check($sheet['result'] === 'added' && $db->fetchOne('SELECT readers FROM librarydocument WHERE id = ?', [$sheet['knowledge']]) === null, 'A new file without folder has no reach of its own');
$staff = $as(5802);
check(!$staff->rights()[$sheet['id']]['read'] && $staff->unplaced() === 0 && $staff->folder(0)['documents'] === [] && $staff->search('DEMO-40-B') === [] && $staff->search('Datenblatt') === []
	&& fails(fn() => $staff->document($sheet['knowledge'])) === 'DOCSTORE_NOT_FOUND/404' && fails(fn() => $staff->file($sheet['id'])) === 'DOCSTORE_NOT_FOUND/404' && fails(fn() => $staff->pages($sheet['id'])) === 'DOCSTORE_NOT_FOUND/404'
	&& $staff->tree() === [] && $staff->current() === [], 'Staff neither see, count, find nor open it');
check($manager->rights()[$sheet['id']]['read'] && !$manager->rights()[$sheet['id']]['answers'] && $manager->unplaced() === 1 && $manager->document($sheet['knowledge'])['staff'] === false, 'Managers see it; nothing is released by itself');
check($manager->add('Kopie.txt', 'text/plain', $text('Datenblatt K40', 'Artikel DEMO-40-B, Montagesatz B-26.'), 'text', null)['result'] === 'unchanged'
	&& (int)$db->fetchOne('SELECT COUNT(*) FROM libraryversion WHERE clientid = 11') === 1, 'The same file is stored once per tenant');

// --- Folders and their decisions ---------------------------------------------------------------------------------------
$catalogs = $manager->createFolder(null, 'Kataloge');
$internal = $manager->createFolder($catalogs, 'Intern');
check(fails(fn() => $manager->createFolder(null, 'kataloge')) === 'DOCSTORE_NAME_TAKEN/0' && fails(fn() => $manager->createFolder(null, 'a/b')) === 'DOCSTORE_NAME/0'
	&& fails(fn() => $manager->moveFolder($catalogs, $internal, true)) === 'DOCSTORE_MOVE_LOOP/0', 'Names unique per level, no slash, no folder into itself');
$rules = $manager->folderRules($catalogs, ['readers' => 'staff', 'answers' => '1', 'external' => '1', 'send' => '1']);
$manager->folderRules($internal, ['readers' => 'managers', 'answers' => '0', 'external' => '', 'send' => '']);
check($rules['documents'] === 0 && fails(fn() => $manager->folderRules($catalogs, ['readers' => 'staff', 'answers' => '0', 'external' => '1', 'send' => ''])) === 'DOCSTORE_INVALID/0',
	'Folder decisions stored; external AI without customer answers is refused');
$view = $manager->folder($internal);
check($view['rules']['answers']['own'] === 0 && $view['rules']['answers']['inherited'] === 1 && $view['rules']['answers']['from'] === 'Kataloge' && !$view['rules']['answers']['effective']
	&& $view['rules']['external']['own'] === null && !$view['rules']['external']['effective'] && $view['rules']['send']['effective'] && !$view['rules']['readers']['effective'], 'Inheritance shown with its origin; stricter below stays');

// Placing into a folder that lets staff do more is confirmed first.
$before = $revision($sheet['id']);
$placed = $manager->place([$sheet['knowledge']], $catalogs, null, false);
check(!$placed['done'] && $placed['wider'] === ['readers' => 1, 'answers' => 1, 'external' => 1, 'send' => 1] && $staff->unplaced() === 0 && !$as(5802)->rights()[$sheet['id']]['read'], 'Widening placement waits for its confirmation');
check($manager->place([$sheet['knowledge']], $catalogs, null, true)['done'] && $revision($sheet['id']) === $before + 1, 'Confirmed: placed, revision counted up');
$staff = $as(5802);
$right = $staff->rights()[$sheet['id']];
check($right['read'] && $right['answers'] && $right['external'] && $right['send'] && $staff->current() === [$sheet['id']] && count($staff->search('B-26')) === 1 && $staff->folder($catalogs)['documents'][0]['id'] === $sheet['knowledge'],
	'In "Kataloge" staff read, answer with, send excerpts of and send the file');
check(fails(fn() => $staff->folder($internal)) === 'DOCSTORE_NOT_FOUND/404' && array_column($staff->tree(), 'name') === ['Kataloge'] && $staff->tree()[0]['children'] === [], 'A managers-only folder stays hidden, also in the tree');

// A second place: the strictest of all applies, and to the staff nothing of the hidden folder shows.
check($manager->place([$sheet['knowledge']], $internal, null, false)['done'], 'A stricter place needs no confirmation');
$staff = $as(5802);
check(!$staff->rights()[$sheet['id']]['read'] && $staff->search('B-26') === [] && $staff->folder($catalogs)['documents'] === [] && $as(5801)->folder($catalogs)['scope']['exceptions']['readers'] === 1,
	'In "Kataloge" and "Intern": hidden from staff; the folder shows the exception');
$out = $manager->unplace($sheet['knowledge'], $internal, false);
check(!$out['done'] && $out['wider']['readers'] === 1 && $manager->unplace($sheet['knowledge'], $internal, true)['done'] && $as(5802)->rights()[$sheet['id']]['read'], 'Taking it out again widens: confirmed first');

// Own decisions of the document and of a version stay stricter than the folder.
$manager->documentRules([$sheet['knowledge']], ['external' => '0'] + $keep);
check(!$as(5802)->rights()[$sheet['id']]['external'] && $as(5802)->rights()[$sheet['id']]['answers'] && $as(5801)->folder($catalogs)['scope']['exceptions']['external'] === 1, 'No external AI for this document although the folder allows it');
$manager->documentRules([$sheet['knowledge']], ['external' => ''] + $keep);
$db->update('libraryversion', ['send' => 0], ['id = ?' => $sheet['id']]);
check(!$as(5802)->rights()[$sheet['id']]['send'], 'A version that may not be sent stays so in a folder that allows sending');
$db->update('libraryversion', ['send' => null], ['id = ?' => $sheet['id']]);

// Revoking and giving back at once: the revision is different, so what used the old state is refused.
$before = $revision($sheet['id']);
$manager->folderRules($catalogs, ['readers' => 'managers', 'answers' => '1', 'external' => '1', 'send' => '1']);
check(!$as(5802)->rights()[$sheet['id']]['read'] && $as(5802)->search('B-26') === [] && $revision($sheet['id']) === $before + 1, 'Revoked for staff at once');
$manager->folderRules($catalogs, ['readers' => 'staff', 'answers' => '1', 'external' => '1', 'send' => '1']);
check($as(5802)->rights()[$sheet['id']]['read'] && $revision($sheet['id']) === $before + 2, 'Given back: readable again, yet with another revision');
check($as(5801)->folder($catalogs)['scope']['documents'] === 1 && $manager->folderRules($catalogs, ['readers' => 'staff', 'answers' => '1', 'external' => '1', 'send' => '1'])['documents'] === 1
	&& $revision($sheet['id']) === $before + 2, 'Saving the same decisions changes no revision');

// Moving a folder below another one is confirmed when it lets staff do more.
$archive = $manager->createFolder(null, 'Archiv');
$old = $manager->add('Preisliste 2025.txt', 'text/plain', $text('Preisliste 2025', 'Listenpreis DEMO-40-B 1 234,00 EUR.'), 'text', $archive);
check($old['result'] === 'added' && !$as(5802)->rights()[$old['id']]['read'], 'In a folder without decisions: managers only');
$move = $manager->moveFolder($archive, $catalogs, false);
check(!$move['done'] && $move['wider'] === ['readers' => 1, 'answers' => 1, 'external' => 1, 'send' => 1] && (int)$db->fetchOne('SELECT parentid FROM libraryfolder WHERE id = ?', [$archive]) === 0, 'Moving under "Kataloge" waits for its confirmation');
check($manager->moveFolder($archive, $catalogs, true)['done'] && $as(5802)->rights()[$old['id']]['read'], 'Confirmed: moved, inherited');

// A new version in the folder: same file name, keeps the stricter decisions of the one before.
$db->update('libraryversion', ['external' => 0, 'audience' => 'internal'], ['id = ?' => $old['id']]);
$new = $manager->add('Preisliste 2025.txt', 'text/plain', $text('Preisliste 2025', 'Listenpreis DEMO-40-B 1 299,00 EUR.'), 'text', $archive);
$row = $db->fetchRow('SELECT knowledgeid, audience, external, send FROM libraryversion WHERE id = ?', [$new['id']]);
check($new['result'] === 'version' && (int)$row['knowledgeid'] === $old['knowledge'] && $row['audience'] === 'internal' && (int)$row['external'] === 0 && $row['send'] === null && !$as(5802)->rights()[$new['id']]['answers'],
	'A replacement never allows more by itself');
// The same file into a second folder: no second copy; into a stricter one at once, into a wider one not without confirmation.
check($manager->add('Preisliste 2025.txt', 'text/plain', $text('Preisliste 2025', 'Listenpreis DEMO-40-B 1 299,00 EUR.'), 'text', $internal)['result'] === 'placed'
	&& (int)$db->fetchOne('SELECT COUNT(*) FROM libraryversion WHERE clientid = 11') === 3, 'Known file into a stricter folder: placed, not stored again');
$loose = $manager->add('Notiz.txt', 'text/plain', $text('Notiz', 'Servicehinweis S-1.'), 'text', null);
check($manager->add('Notiz.txt', 'text/plain', $text('Notiz', 'Servicehinweis S-1.'), 'text', $catalogs)['result'] === 'exists' && !$as(5802)->rights()[$loose['id']]['read'], 'Known file into a wider folder: not without confirmation');

// Assigning a version to another document inherits no right that document does not allow.
$assign = $manager->assign($loose['id'], $sheet['knowledge'], false);
check(!$assign['done'] && isset($assign['wider']['readers']) && $manager->assign($loose['id'], $sheet['knowledge'], true)['done']
	&& (int)$db->fetchOne('SELECT COUNT(*) FROM librarydocument WHERE id = ?', [$loose['knowledge']]) === 0 && (int)$db->fetchOne('SELECT knowledgeid FROM libraryversion WHERE id = ?', [$loose['id']]) === $sheet['knowledge'],
	'Assigning: confirmed when wider, the empty document goes');

// Bulk details: only given fields change; checked removes the note.
$db->update('librarydocument', ['unclear' => 'manufacturer'], ['id = ?' => $old['knowledge']]);
check($manager->details([$old['knowledge'], $sheet['knowledge']], ['manufacturer' => 'Testwerk'], true) === 2 && $db->fetchOne('SELECT unclear FROM librarydocument WHERE id = ?', [$old['knowledge']]) === ''
	&& $db->fetchOne('SELECT title FROM librarydocument WHERE id = ?', [$sheet['knowledge']]) === 'Datenblatt K40', 'Bulk correction of the chosen documents');
// Declarations of conformity and energy labels are kinds of their own, recognised by their names.
check(Application_Service_Documents::kinds('Konformitätserklärung K40') === ['conformity'] && Application_Service_Documents::kinds('EU-Energielabel K40') === ['energylabel']
	&& Application_Service_Documents::kinds('Energy label') === ['energylabel'] && Application_Service_Documents::kinds('Zertifikat K40') === ['certificate'], 'Kinds of conformity, energy label and certificate');
check($manager->details([$sheet['knowledge']], ['doctype' => 'energylabel']) === 1 && $db->fetchOne('SELECT doctype FROM librarydocument WHERE id = ?', [$sheet['knowledge']]) === 'energylabel'
	&& $manager->details([$sheet['knowledge']], ['doctype' => 'datasheet']) === 1, 'An energy label can be set as kind');

// --- Legacy stock: keeps its reach, marked, no guessed folder ---------------------------------------------------------------
$db->insert('librarydocument', ['clientid' => 11, 'title' => 'Altbestand', 'readers' => 'email', 'created' => $now, 'createdby' => 5801]);
$legacy = (int)$db->lastInsertId();
$db->insert('librarycontent', ['clientid' => 11, 'sha256' => hash('sha256', 'alt'), 'size' => 3, 'contenttype' => 'text/plain', 'created' => $now]);
$db->insert('libraryversion', ['clientid' => 11, 'knowledgeid' => $legacy, 'label' => '', 'filename' => 'Alt.txt', 'contenttype' => 'text/plain', 'size' => 3, 'sha256' => hash('sha256', 'alt'), 'status' => 'ok', 'pages' => 1,
	'audience' => 'customer', 'external' => 0, 'created' => $now, 'createdby' => 5801, 'modified' => $now, 'modifiedby' => 5801]);
$legacyFile = (int)$db->lastInsertId();
$summary = $as(5801)->folder(0)['documents'];
$mail = $as(5806);
check(count($summary) === 1 && $summary[0]['legacy'] && $mail->rights()[$legacyFile]['answers'] && !$mail->rights()[$legacyFile]['external'] && $mail->search('Altbestand') !== []
	&& !$db->fetchOne('SELECT COUNT(*) FROM libraryplace WHERE knowledgeid = ?', [$legacy]) && $as(5801)->reach()[$legacy] === 'email', 'Legacy stock: same reach as before (everyone with access to email), marked, without folder');
check(!$mail->rights()[$sheet['id']]['read'] && $mail->search('DEMO-40-B') === [] && !$as(5802)->rights()[$legacyFile]['read'] && $as(5802)->unplaced() === 0,
	'No widening: a mailbox reads no new document, a new reader without email not the earlier knowledge');
check(fails(fn() => $manager->documentRules([$sheet['knowledge']], ['readers' => 'email'] + $keep)) === 'DOCSTORE_INVALID/0' && $manager->documentRules([$legacy], ['readers' => 'email'] + $keep) === 0,
	'The earlier release is only kept, never set anew');
$out = $manager->place([$legacy], $catalogs, null, false);
check(!$out['done'] && $out['wider']['readers'] === 1 && !$as(5802)->rights()[$legacyFile]['read'], 'Filing it into a folder for readers widens: confirmed first');
$manager->documentRules([$legacy], ['readers' => 'managers'] + $keep);
check(!$as(5806)->rights()[$legacyFile]['read'] && !$as(5801)->folder(0)['documents'][0]['legacy'] && $as(5801)->reach()[$legacy] === 'managers', 'Restricted together: no longer legacy');

// --- Other tenants -------------------------------------------------------------------------------------------------------
$child = $as(5804, 12);
check($child->tree() === [] && $child->unplaced() === 0 && $child->search('DEMO-40-B') === [] && fails(fn() => $child->document($sheet['knowledge'])) === 'DOCSTORE_NOT_FOUND/404'
	&& fails(fn() => $child->file($sheet['id'])) === 'DOCSTORE_NOT_FOUND/404' && fails(fn() => $child->place([$sheet['knowledge']], $catalogs, null, true)) === 'DOCSTORE_NOT_FOUND/404'
	&& fails(fn() => $child->folderRules($catalogs, ['readers' => 'staff'])) === 'DOCSTORE_NOT_FOUND/404', 'The child tenant neither sees nor changes the parent\'s documents');
check(fails(fn() => (new Application_Service_Documents($db, 12, 5801))->folder(null)) === 'DOCSTORE_DENIED/403', 'An account works with documents in its own tenant only');

// --- Prefill: only what is clear ------------------------------------------------------------------------------------------
$db->insert('manufacturer', ['name' => 'Testwerk', 'clientid' => 11]);
$maker = (int)$db->lastInsertId();
foreach (['Kaltwerk', 'Kaltwerk'] as $name) $db->insert('manufacturer', ['name' => $name, 'clientid' => 11]);
$db->insert('item', ['catid' => 0, 'shopid' => 0, 'sku' => 'DEMO-40-B', 'title' => 'K40 B', 'manufacturerid' => $maker, 'clientid' => 11]);
foreach (['DEMO-50-X', 'DEMO-50-X'] as $sku) $db->insert('item', ['catid' => 0, 'shopid' => 0, 'sku' => $sku, 'title' => 'Doppelt', 'clientid' => 11]);
$fill = $as(5801);
$clear = $fill->prefill(['Hersteller', 'Testwerk', 'K40'], 'Datenblatt K40.pdf', 'Artikel DEMO-40-B');
$unclear = $fill->prefill(['Kaltwerk', 'K50'], 'Handbuch Datenblatt.pdf', 'Artikel DEMO-50-X');
check($clear === ['manufacturer' => 'Testwerk', 'model' => 'K40', 'itemnumber' => 'DEMO-40-B', 'doctype' => 'datasheet', 'unclear' => []], 'Clear: manufacturer, model, item and kind prefilled: ' . json_encode($clear));
check($unclear['manufacturer'] === '' && $unclear['model'] === '' && $unclear['itemnumber'] === '' && $unclear['doctype'] === '' && $unclear['unclear'] === ['doctype', 'manufacturer', 'itemnumber'], 'Ambiguous: nothing guessed, marked: ' . json_encode($unclear));
check($as(5802)->prefill(['Testwerk'], 'x.pdf', 'DEMO-40-B') === ['manufacturer' => '', 'model' => '', 'itemnumber' => '', 'doctype' => '', 'unclear' => []], 'Without the right to see items no master data are used');

// --- Log ----------------------------------------------------------------------------------------------------------------
$actions = $db->fetchCol('SELECT DISTINCT action FROM librarylog WHERE clientid = 11 ORDER BY action');
check(!array_diff(['assigned', 'details', 'folder_created', 'folder_moved', 'folder_rules', 'placed', 'rules', 'unplaced', 'uploaded'], $actions), 'Every change is logged: ' . implode(',', $actions));

echo "PASS: $checks checks of the documents' rights (roles, managers only for new files, inheritance, strictest place, confirmations, revisions, legacy stock, tenants, prefill, log)\n";
