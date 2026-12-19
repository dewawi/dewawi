<?php

/**
 * Public media of websites (Application_Service_PublicMedia) on a disposable database and media folder: references in
 * every allowed and refused form, the same rule as the public delivery, listing with search, folders, types and pages
 * (also a large stock), uploads with reuse and atomic names, publishing a document by its managers only and with its
 * bytes checked, uses on pages, footers and shops, withdrawing, and the documents unavailable before their update.
 */
require __DIR__ . '/bootstrap.php';

$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) { fwrite(STDERR, "FAIL: $message\n"); exit(1); } }
function refused(callable $call, string $code, string $message): void {
	try { $call(); } catch (DomainException $exception) { check($exception->getMessage() === $code, "$message: " . $exception->getMessage()); return; }
	check(false, "$message: not refused");
}
function picture(string $path, int $width = 40, int $height = 30, array $rgb = [200, 80, 40]): string {
	$image = imagecreatetruecolor($width, $height);
	imagefill($image, 0, 0, imagecolorallocate($image, ...$rgb));
	ob_start(); imagepng($image); $png = ob_get_clean();
	if (!is_dir(dirname($path))) mkdir(dirname($path), 0775, true);
	file_put_contents($path, $png);
	return $png;
}
function put(string $path, string $bytes): void { if (!is_dir(dirname($path))) mkdir(dirname($path), 0775, true); file_put_contents($path, $bytes); }
$pdf = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";

// A row with every column the schema requires filled (synthetic values).
function row(string $table, array $data): void {
	global $db;
	foreach ($db->fetchAll('SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = \'NO\' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE \'%auto_increment%\'', [$table]) as $column) {
		$data += [$column['COLUMN_NAME'] => str_contains($column['DATA_TYPE'], 'int') || in_array($column['DATA_TYPE'], ['decimal', 'float', 'double'], true) ? 0 : (in_array($column['DATA_TYPE'], ['date', 'datetime', 'timestamp'], true) ? '2026-01-01' : '')];
	}
	$db->insert($table, $data);
}

// Tenants 31 and 32 of their own: 3101 administrates 31 (and so manages its documents), 3102 administrates 32, 3103 is
// staff of the documents of 31 without administration.
foreach ([31, 32] as $client) row('client', ['id' => $client, 'parentid' => 0, 'company' => 'Media ' . $client, 'activated' => 1]);
foreach ([3101 => [31, 1], 3102 => [32, 1], 3103 => [31, 0]] as $id => [$client, $admin]) {
	row('user', ['id' => $id, 'name' => 'Media ' . $id, 'password' => 'fixture', 'clientid' => $client, 'admin' => $admin, 'activated' => 1, 'deleted' => 0]);
	row('permission', ['userid' => $id, 'clientid' => $client, 'deleted' => 0, 'default' => $admin ? null : json_encode(['documents' => ['view']])]);
}
$media = $work . '/media/3/1/31';
$foreign = $work . '/media/3/2/32';
picture("$media/images/pumpe.png");
picture("$media/images/300/pumpe.png", 20, 15);
picture("$media/header/logo.png", 60, 20, [10, 10, 10]);
put("$media/downloads/datenblatt.pdf", $pdf);
put("$media/website/seite.html", '<!doctype html><script>alert(1)</script>');
put("$media/website/.versteckt.png", file_get_contents("$media/images/pumpe.png"));
put("$media/website/notiz.txt", "Nur Text\n");
picture("$foreign/images/fremd.png");

mediaActor(3101, 31, 1);
$service = Application_Service_PublicMedia::admin();
check($service !== null && $service->owner() === 31, 'The administrator works with the media of the selected tenant');

// --- References: the forms of an own public file give one stored form; everything else is refused --------------------------
foreach (['/media/images/pumpe.png', 'media/images/pumpe.png', '/media/3/1/31/images/pumpe.png', ' /media/images/pumpe.png ', '/media/images/pump%65.png'] as $value) {
	check($service->reference($value, 'image') === '/media/images/pumpe.png', "Own picture as $value");
}
Zend_Controller_Front::getInstance()->setBaseUrl('/dewawi');
check($service->reference('/dewawi/media/images/pumpe.png', 'image') === '/media/images/pumpe.png', 'The address of the installation in front is taken off');
Zend_Controller_Front::getInstance()->setBaseUrl('');
check($service->reference('', 'image') === '' && $service->reference('  ', 'file') === '', 'An empty value stays empty (removing)');
check($service->reference('/media/downloads/datenblatt.pdf', 'file') === '/media/downloads/datenblatt.pdf', 'A public document for a file field');
check($service->reference('/media/images/300/pumpe.png', 'image') === '/media/images/300/pumpe.png', 'A variant is public too');
foreach (['/media/3/2/32/images/fremd.png' => 'another tenant', '/media/images/fremd.png' => 'a name only another tenant has', '/media/images/../../3/2/32/images/fremd.png' => 'climbing out',
	'/files/library/31/ab/x' => 'the private library', 'files/contacts/3/1/31/1/0/1/a.png' => 'a record file', 'https://evil.test/media/images/pumpe.png' => 'another host',
	'//evil.test/media/images/pumpe.png' => 'a host without scheme', '/media/website/seite.html' => 'markup', '/media/website/.versteckt.png' => 'a hidden file',
	'/media/images/fehlt.png' => 'a missing file', '/media/images/pumpe.png?x=1' => 'a query', "/media/images/pu\0mpe.png" => 'a zero byte', 'javascript:alert(1)' => 'script'] as $value => $what) {
	refused(fn() => $service->reference($value, 'file'), 'MEDIA_UNAVAILABLE', "Refused: $what");
}
refused(fn() => $service->reference('/media/downloads/datenblatt.pdf', 'image'), 'MEDIA_UNAVAILABLE', 'A document is no picture');
refused(fn() => $service->reference('/media/website/notiz.txt', 'image'), 'MEDIA_UNAVAILABLE', 'A text is no picture');
check($service->reference('logo.png', 'image', 'header') === 'logo.png', 'A field bound to a folder keeps the name below it (shop logo)');
foreach (['../images/pumpe.png', 'sub/logo.png', '/media/header/logo.png'] as $value) refused(fn() => $service->reference($value, 'image', 'header'), 'MEDIA_UNAVAILABLE', "Bound field refuses $value");
check($service->referenceList("/media/images/pumpe.png\n\n/media/3/1/31/images/pumpe.png\n/media/header/logo.png", 'image') === "/media/images/pumpe.png\n/media/header/logo.png", 'Several files: one per line, each once');
refused(fn() => $service->referenceList("/media/images/pumpe.png\n/media/images/fehlt.png", 'image'), 'MEDIA_UNAVAILABLE', 'Several files: one unavailable refuses the value');

// The same rule as the public delivery of the site of the tenant (SiteImage, stored-file route).
mediaSite(31);
$publisher = new Contacts_Model_DbTable_Emailattachment();
check($publisher->getPublishedFilePath('media/images/pumpe.png') === 'media/3/1/31/images/pumpe.png', 'Delivered on the own site');
check($publisher->getPublishedFilePath('media/3/2/32/images/fremd.png') === null && $publisher->getPublishedFilePath('media/website/seite.html') === null, 'Not delivered: another tenant, markup');
mediaSite(32);
check($publisher->getPublishedFilePath('media/images/pumpe.png') === null, 'The site of another tenant does not deliver it');

// --- What a field shows ----------------------------------------------------------------------------------------------------------
$shown = $service->describe(['/media/images/pumpe.png', '/media/images/fehlt.png', '/media/3/2/32/images/fremd.png', ''], 'image');
check(count($shown) === 3 && $shown[0]['available'] && $shown[0]['image'] && $shown[0]['title'] === 'pumpe' && $shown[0]['folder'] === 'images' && !$shown[1]['available'] && !$shown[2]['available'], 'Fields show their files or that they are unavailable');

// --- Listing: kinds, folders, search, variants and hidden files, pages and a large stock --------------------------------------
$found = $service->find('', 'image');
$names = array_map(fn($item) => $item['ref'], $found['items']);
sort($names);
check($names === ['/media/header/logo.png', '/media/images/pumpe.png'], 'Pictures without variants, markup, hidden files and documents: ' . json_encode($names));
check($found['folders'] === ['downloads', 'header', 'images', 'website'], 'Folders to narrow down');
check(array_column($service->find('', 'file', 'downloads')['items'], 'ref') === ['/media/downloads/datenblatt.pdf'], 'Folder filter');
check(array_column($service->find('LOGO', 'image')['items'], 'ref') === ['/media/header/logo.png'], 'Search ignores case');
$documentsOnly = array_column($service->find('', 'file', '', 1, '', true)['items'], 'ref');
sort($documentsOnly);
check($documentsOnly === ['/media/downloads/datenblatt.pdf', '/media/website/notiz.txt'], 'Documents only (markup is never listed): ' . json_encode($documentsOnly));
check(array_column($service->find('', 'image', '', 1, 'header')['items'], 'ref') === ['logo.png'], 'A bound field lists its folder with names below it');
for ($i = 1; $i <= 45; $i++) { put(sprintf("$media/gallery/bild-%02d.png", $i), file_get_contents("$media/images/pumpe.png")); touch(sprintf("$media/gallery/bild-%02d.png", $i), 1700000000 + $i); }
$first = $service->find('bild', 'image', 'gallery');
$second = $service->find('bild', 'image', 'gallery', 2);
check($first['total'] === 45 && $first['pages'] === 2 && count($first['items']) === Application_Service_PublicMedia::PAGE && $first['items'][0]['name'] === 'bild-45.png' && count($second['items']) === 5, 'Newest first, 40 per page');
check($service->find('bild', 'image', 'gallery', 99)['page'] === 2, 'A page beyond the last shows the last');
// A large stock: 6,000 files in 60 folders are listed and searched in well under a second each.
$small = file_get_contents("$media/images/300/pumpe.png");
for ($folder = 0; $folder < 60; $folder++) for ($i = 0; $i < 100; $i++) put("$media/archiv/$folder/datei-$folder-$i.png", $small);
$started = microtime(true);
$large = $service->find('', 'image');
$listing = microtime(true) - $started;
$started = microtime(true);
$searched = $service->find('datei-59-99', 'image');
$search = microtime(true) - $started;
check($large['total'] >= 6000 && count($large['items']) === Application_Service_PublicMedia::PAGE && $listing < 2.0 && $search < 2.0, sprintf('Large stock: %d files, list %.3f s, search %.3f s', $large['total'], $listing, $search));
check($searched['total'] === 1 && array_column($searched['items'], 'name') === ['datei-59-99.png'], 'Search in a large stock finds the one file');
fwrite(STDOUT, sprintf("Large stock: %d files listed in %.3f s, searched in %.3f s\n", $large['total'], $listing, $search));

// --- Uploads: the website folder, reuse of the same content, a name of its own, refused types ----------------------------------
$tmp = tempnam($work, 'up');
picture($tmp, 32, 32, [0, 120, 200]);
$added = $service->upload('Ä Bild (neu).png', $tmp, 'image');
check($added['result'] === 'added' && $added['item']['ref'] === '/media/website/Ae-Bild-neu.png', 'An upload lands in the website folder with a safe name: ' . $added['item']['ref']);
$again = $service->upload('anderer-name.png', $tmp, 'image');
check($again['result'] === 'present' && $again['item']['ref'] === $added['item']['ref'], 'The same content is used again, not stored twice');
picture($tmp, 33, 33, [0, 120, 200]);
$other = $service->upload('Ä Bild (neu).png', $tmp, 'image');
check($other['result'] === 'added' && $other['item']['ref'] === '/media/website/Ae-Bild-neu-1.png', 'A new content under a taken name gets a name of its own: ' . $other['item']['ref']);
check(file_get_contents($work . '/media/3/1/31' . substr($added['item']['ref'], strlen('/media'))) !== file_get_contents($tmp), 'The earlier address keeps its content');
put($tmp, $pdf);
refused(fn() => $service->upload('blatt.pdf', $tmp, 'image'), 'MEDIA_TYPE', 'A document for a picture field');
check($service->upload('blatt.pdf', $tmp, 'file')['item']['ref'] === '/media/website/blatt.pdf', 'A document for a file field');
refused(fn() => $service->upload('bild.png', $tmp, 'file'), 'MEDIA_TYPE', 'A picture name with other content');
put($tmp, '<?php echo 1;');
refused(fn() => $service->upload('x.php', $tmp, 'file'), 'MEDIA_TYPE', 'Script');
refused(fn() => $service->upload('x.txt', $tmp, 'file'), 'MEDIA_TYPE', 'Script content under another name');
check(!glob("$media/website/.upload-*"), 'No staged upload is left');

// --- Publishing a document: managers only, a checked copy, noted at the document ----------------------------------------------
$documents = new Application_Service_Documents($db, 31, 3101);
$sheet = $documents->add('Datenblatt KW-90.pdf', 'application/pdf', $pdf . '% KW-90', 'pdf', null)['knowledge'];
$internal = $documents->add('Kalkulation.txt', 'text/plain', "Kalkulation intern\n", 'text', null)['knowledge'];
// From here on new contents go to the protected library (files/library): the check of the web server found nothing.
$probe = DEEC_Storage::probe();
check(DEEC_Storage::judge($probe['token'], array_fill(0, count($probe['paths']), 'Not found')) === 'protected', 'The library is protected');
$protected = $documents->add('Preisliste.txt', 'text/plain', "Preisliste intern\n", 'text', null)['knowledge'];
check(is_file($work . '/' . DEEC_Storage::library(31, hash('sha256', "Preisliste intern\n"))), 'The new content lies in the library');
$published = $service->publish($sheet, 'file');
check($published['result'] === 'added' && $published['item']['ref'] === '/media/website/Datenblatt-KW-90.pdf' && file_get_contents("$media/website/Datenblatt-KW-90.pdf") === $pdf . '% KW-90', 'The document is published as a copy under its title');
check($db->fetchOne("SELECT COUNT(*) FROM librarylog WHERE clientid = 31 AND knowledgeid = ? AND action = 'published'", [$sheet]) == 1, 'The publication is noted at the document');
check($service->publish($sheet, 'file')['result'] === 'present', 'Publishing it again uses the copy there');
refused(fn() => $service->publish($sheet, 'image'), 'MEDIA_TYPE', 'A document for a picture field');
refused(fn() => $service->publish(999999, 'file'), 'MEDIA_UNAVAILABLE', 'An unknown document');
$foreignDocuments = new Application_Service_Documents($db, 32, 3102);
$foreignSheet = $foreignDocuments->add('Fremd.pdf', 'application/pdf', $pdf . '% fremd', 'pdf', null)['knowledge'];
refused(fn() => $service->publish($foreignSheet, 'file'), 'MEDIA_UNAVAILABLE', 'A document of another tenant');
// Changed bytes at the older place and in the library: refused, nothing public; intact ones are published from both.
check($service->publish($protected, 'file')['item']['ref'] === '/media/website/Preisliste.txt', 'A document from the library is published');
$service->withdraw('/media/website/Preisliste.txt');
foreach ([$internal => 'Kalkulation.txt', $protected => 'Preisliste.txt'] as $knowledge => $name) {
	$version = $db->fetchRow('SELECT sha256 FROM libraryversion WHERE clientid = 31 AND knowledgeid = ?', [$knowledge]);
	$changed = 0;
	foreach ([DEEC_Storage::library(31, $version['sha256']), Application_Service_DocumentStorage::old(31, $version['sha256'])] as $relative) {
		$path = str_starts_with($relative, '/') ? $relative : $work . '/' . $relative;
		if (is_file($path)) { chmod($path, 0660); file_put_contents($path, "geändert\n"); $changed++; }
	}
	check($changed === 1, "The stored bytes of $name are changed");
	refused(fn() => $service->publish($knowledge, 'file'), 'MEDIA_UNAVAILABLE', "$name with changed bytes");
	check(!is_file("$media/website/$name"), "Nothing of $name became public");
}
mediaActor(3103, 31, 0);
$staff = new Application_Service_PublicMedia(31, 3103);
check($staff->library() === null, 'Staff of the documents cannot publish');
refused(fn() => $staff->publish($sheet, 'file'), 'MEDIA_DOCUMENTS', 'Staff publishing');
check(Application_Service_PublicMedia::admin() === null, 'Without administration no media selection');
mediaActor(3102, 32, 1);
check(Application_Service_PublicMedia::admin()->library() !== null && Application_Service_PublicMedia::admin()->owner() === 32, 'The administrator of the other tenant has its own media and library');
refused(fn() => Application_Service_PublicMedia::admin()->publish($sheet, 'file'), 'MEDIA_UNAVAILABLE', 'Another tenant cannot publish the document');
refused(fn() => Application_Service_PublicMedia::admin()->reference('/media/website/Datenblatt-KW-90.pdf', 'file'), 'MEDIA_UNAVAILABLE', 'Another tenant cannot reference the file');
mediaActor(3101, 31, 1);
// A tenant switched in the administration of a user of another tenant: no library of the user there.
Zend_Registry::set('Client', ['id' => 32, 'parentid' => 0, 'modules' => []]);
check(Application_Service_PublicMedia::admin()->owner() === 32 && Application_Service_PublicMedia::admin()->library() === null, 'Switched tenant: its media, but no publishing from the user\'s documents');
mediaActor(3101, 31, 1);

// --- Uses and withdrawing ----------------------------------------------------------------------------------------------------------
row('page', ['id' => 701, 'shopid' => 1, 'title' => 'Startseite', 'content' => '<p><a href="https://shop.test/dewawi/media/website/blatt.pdf">Blatt</a></p>', 'clientid' => 31, 'deleted' => 0]);
row('pageblock', ['id' => 801, 'pageid' => 701, 'type' => 'hero', 'data' => json_encode(['image' => '/media/website/Ae-Bild-neu-1.png', 'title' => 'x']), 'clientid' => 31, 'deleted' => 0]);
row('pageblock', ['id' => 802, 'pageid' => 701, 'type' => 'text', 'data' => json_encode(['text' => '<img src="\/media\/3\/1\/31\/website\/Datenblatt-KW-90.pdf">']), 'clientid' => 31, 'deleted' => 1]);
row('pageblock', ['id' => 803, 'pageid' => 701, 'type' => 'hero', 'data' => json_encode(['image' => '/media/website/Datenblatt-KW-90.pdf']), 'clientid' => 32, 'deleted' => 0]);
row('footer', ['id' => 901, 'templateid' => 1, 'column' => 1, 'text' => 'Download: <a href="/media/3/1/31/website/Ae-Bild-neu.png">Bild</a>', 'width' => 4, 'clientid' => 31, 'deleted' => 0]);
row('shop', ['id' => 601, 'title' => 'Shop 31', 'logo' => 'logo.png', 'clientid' => 31, 'deleted' => 0]);
$hero = '/media/website/' . basename($other['item']['ref']);
$uses = static fn(string $ref) => array_map(fn($use) => $use['kind'] . ':' . $use['id'], $service->uses($ref));
check($uses($hero) === ['pageblock:801'], 'A page block uses the hero image: ' . json_encode($uses($hero)));
check($uses('/media/website/blatt.pdf') === ['page:701'], 'A page links the document with a full address');
check($uses($added['item']['ref']) === ['footer:901'], 'A footer links the picture with its tenant folder');
check($uses('/media/header/logo.png') === ['shop:601'], 'A shop shows the logo');
check($uses('/media/website/Datenblatt-KW-90.pdf') === [], 'Deleted blocks and blocks of another tenant do not count');
// HTML in the JSON of a block (escaped quotes and slashes), and drafts not published yet: withdrawing would break the page later.
picture("$media/website/Text-Bild.png", 41, 31, [1, 2, 3]);
picture("$media/website/Entwurf-Seite.png", 42, 32, [4, 5, 6]);
picture("$media/website/Entwurf-Block.png", 43, 33, [7, 8, 9]);
row('pageblock', ['id' => 804, 'pageid' => 701, 'type' => 'text', 'data' => json_encode(['text' => '<p><img src="/media/website/Text-Bild.png" alt=""></p>']), 'clientid' => 31, 'deleted' => 0]);
row('page', ['id' => 702, 'shopid' => 1, 'title' => 'Fremd', 'clientid' => 32, 'deleted' => 0]);
row('pagedraft', ['id' => 1001, 'pageid' => 701, 'data' => json_encode(['title' => 'Startseite', 'content' => '<p><img src="/media/website/Entwurf-Seite.png"></p>']), 'basehash' => str_repeat('0', 64), 'clientid' => 31]);
row('pagedraft', ['id' => 1002, 'pageid' => 702, 'data' => json_encode(['content' => '<img src="/media/website/Entwurf-Block.png">']), 'basehash' => str_repeat('0', 64), 'clientid' => 32]);
row('pagedraftblock', ['id' => 1101, 'draftid' => 1001, 'pageid' => 701, 'type' => 'hero', 'data' => json_encode(['image' => '/media/website/Entwurf-Block.png']), 'clientid' => 31, 'deleted' => 0]);
row('pagedraftblock', ['id' => 1102, 'draftid' => 1001, 'pageid' => 701, 'type' => 'hero', 'data' => json_encode(['image' => '/media/website/Text-Bild.png']), 'clientid' => 31, 'deleted' => 1]);
check($uses('/media/website/Text-Bild.png') === ['pageblock:804'], 'A text block shows the picture in its HTML: ' . json_encode($uses('/media/website/Text-Bild.png')));
check($uses('/media/website/Entwurf-Seite.png') === ['pagedraft:1001'] && $service->uses('/media/website/Entwurf-Seite.png')[0]['title'] === 'Startseite', 'The drafted page fields use the picture, named by their page');
check($uses('/media/website/Entwurf-Block.png') === ['pagedraftblock:1101'], 'A drafted block uses the picture; a deleted draft block and the draft of another tenant do not count');
refused(fn() => $service->withdraw('/media/website/Entwurf-Seite.png'), 'MEDIA_IN_USE', 'A picture only in an unpublished draft stays public');
refused(fn() => $service->withdraw('/media/website/Entwurf-Block.png'), 'MEDIA_IN_USE', 'A picture only in a drafted block stays public');
refused(fn() => $service->withdraw($hero), 'MEDIA_IN_USE', 'A used file stays public');
refused(fn() => $service->withdraw('/media/header/logo.png'), 'MEDIA_FOLDER_FIXED', 'Files of other folders are managed with their records');
refused(fn() => $service->withdraw('/media/3/2/32/images/fremd.png'), 'MEDIA_UNAVAILABLE', 'Another tenant\'s file');
$service->withdraw('/media/website/Datenblatt-KW-90.pdf');
check(!is_file("$media/website/Datenblatt-KW-90.pdf") && !glob("$media/website/.withdrawn-*"), 'Withdrawn: the public copy is gone');
check(is_string($documents->file((int)$db->fetchOne('SELECT id FROM libraryversion WHERE clientid = 31 AND knowledgeid = ?', [$sheet]))['content']), 'The original stays in the library');
check($db->fetchOne("SELECT COUNT(*) FROM librarylog WHERE clientid = 31 AND knowledgeid = ? AND action = 'unpublished'", [$sheet]) == 1, 'The withdrawal is noted at the document');
mediaSite(31);
check($publisher->getPublishedFilePath('media/website/Datenblatt-KW-90.pdf') === null, 'The site no longer delivers it');
refused(fn() => $service->reference('/media/website/Datenblatt-KW-90.pdf', 'file'), 'MEDIA_UNAVAILABLE', 'It can no longer be chosen or saved');
check($service->describe(['/media/website/Datenblatt-KW-90.pdf'], 'file')[0]['available'] === false, 'A field holding it shows it as unavailable');
check(is_file($foreign . '/images/fremd.png'), 'Nothing of the other tenant was touched');

// --- Before the update of the documents: their missing tables are recognized as such -------------------------------------------
$missing = new Zend_Db_Statement_Exception("SQLSTATE[42S02]: Base table or view not found: 1146 Table 'media_test.librarydocument' doesn't exist");
$other = new Zend_Db_Statement_Exception("SQLSTATE[42S02]: Base table or view not found: 1146 Table 'media_test.contact' doesn't exist");
check(Application_Service_Documents::pending($missing) && Application_Service_Documents::pending(new RuntimeException('wrapped', 0, $missing)), 'Without a migration history: pending');
check(!Application_Service_Documents::pending($other) && !Application_Service_Documents::pending(new Zend_Db_Statement_Exception('SQLSTATE[HY000]: General error: 2006 librarydocument')), 'Other tables and other errors are no pending update');
$db->query('CREATE TABLE dewawi_schema_migration (migration_id varchar(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY, status varchar(16) NOT NULL)');
$db->insert('dewawi_schema_migration', ['migration_id' => 'snapshot/1.1.9', 'status' => 'completed']);
$db->insert('dewawi_schema_migration', ['migration_id' => Application_Service_Documents::MIGRATION, 'status' => 'started']);
check(Application_Service_Documents::pending($missing), 'Snapshot 1.1.9 and a started run: still pending');
$db->update('dewawi_schema_migration', ['status' => 'completed'], ['migration_id = ?' => Application_Service_Documents::MIGRATION]);
check(!Application_Service_Documents::pending($missing), 'After the migration a missing table is a defect, not pending');
$db->delete('dewawi_schema_migration', ['migration_id = ?' => Application_Service_Documents::MIGRATION]);
$db->insert('dewawi_schema_migration', ['migration_id' => 'snapshot/1.2.0', 'status' => 'completed']);
check(!Application_Service_Documents::pending($missing), 'A snapshot from 1.2.0 on covers it');
$db->query('DROP TABLE dewawi_schema_migration');
echo "PASS: $checks public media checks\n";
