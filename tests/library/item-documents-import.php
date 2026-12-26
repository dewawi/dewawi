<?php

// The sheet "Unterlagen" in the product data exchange after item-documents.php (run.py): the workbook import plans it with
// the other sheets, writes nothing in the preview, puts the library state into its fingerprint, writes inside its
// transaction, places the copies only after the commit and removes them after a failure; the export names the documents
// in the full profile only, never in the AI profile; the preview lists every publication escaped.
require __DIR__ . '/bootstrap.php';
$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
	if (!$condition) { fwrite(STDERR, $message . "\n"); exit(1); }
	$checks++;
};
$root = dirname(__DIR__, 2);
require_once $root . '/vendor/autoload.php';
$downloads = BASE_PATH . '/media/4/1/41/downloads';
$staging = BASE_PATH . '/files/import/downloads';
$files = static fn(string $directory): array => is_dir($directory) ? array_values(array_diff(scandir($directory), ['.', '..'])) : [];
$required = static function (string $table) use ($db): array {
	$values = [];
	foreach ($db->fetchAll("SELECT COLUMN_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = 'NO' AND COLUMN_DEFAULT IS NULL AND EXTRA NOT LIKE '%auto_increment%'", [$table]) as $column) {
		$values[$column['COLUMN_NAME']] = str_contains($column['DATA_TYPE'], 'int') || in_array($column['DATA_TYPE'], ['decimal', 'float', 'double'], true) ? 0 : (in_array($column['DATA_TYPE'], ['date', 'datetime', 'timestamp'], true) ? '2026-01-01' : '');
	}
	return $values;
};
$number = 0;
// A workbook as the import page reads it: its sheets with header rows, every cell text.
$workbook = static function (array $sheets) use (&$number): array {
	$book = new PhpOffice\PhpSpreadsheet\Spreadsheet();
	$index = 0;
	foreach ($sheets as $title => $rows) {
		$sheet = $index++ ? $book->createSheet() : $book->getActiveSheet();
		$sheet->setTitle($title);
		foreach ($rows as $line => $values) foreach (array_values($values) as $column => $value) $sheet->setCellValueExplicit([$column + 1, $line + 1], (string)$value, PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
	}
	$path = BASE_PATH . '/documents-import-' . ++$number . '.xlsx';
	(new PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
	$parser = new Items_Service_ExcelImport();
	$read = $parser->read($path, 'xlsx');
	return [$read, $parser->mapping($read)];
};
$refused = static function (callable $call): string {
	try { $call(); } catch (Throwable $exception) { return $exception->getMessage(); }
	return '';
};
$uses = static fn(): array => $db->fetchPairs("SELECT documentid, versionid FROM libraryuse WHERE record = 'items/item' AND recordid = 4171 AND recordclientid = 41 ORDER BY documentid");
$media = static fn(): array => $db->fetchAll("SELECT title, url, ordering, deleted FROM media WHERE clientid = 41 AND module = 'items' AND controller = 'item' AND parentid = 4171 AND type = 'download' ORDER BY id");

// Tenant 41, its manager 4101: an item and two documents of a folder whose versions may be sent; the datasheet's title
// holds markup, as a title of the library may.
libraryActor(4101);
$db->insert('item', ['id' => 4171, 'sku' => 'SYN-4171', 'title' => 'Importartikel', 'clientid' => 41, 'deleted' => 0] + $required('item'));
$manager = Application_Service_Documents::home();
$folder = $manager->createFolder(null, 'Importunterlagen');
$manager->folderRules($folder, ['readers' => 'staff', 'answers' => '', 'external' => '', 'send' => '1']);
$sheetAdded = $manager->add('Datenblatt Import.txt', 'text/plain', "Datenblatt Import\nSynthetisch", 'text', $folder);
$manualAdded = $manager->add('Anleitung Import.txt', 'text/plain', "Anleitung Import\nSynthetisch", 'text', $folder);
[$sheet, $sheetVersion, $manual] = [(int)$sheetAdded['knowledge'], (int)$sheetAdded['id'], (int)$manualAdded['knowledge']];
$title = 'Datenblatt <b>Import</b> & "Co"';
$db->update('librarydocument', ['title' => $title, 'doctype' => 'datasheet'], ['id = ?' => $sheet]);
$db->update('libraryversion', ['label' => 'V1', 'language' => 'de'], ['id = ?' => $sheetVersion]);
$publishedBefore = $files($downloads);

// The workbook: the sheet found by its name, the datasheet fixed and public, the manual always newest and not public.
[$book, $mapping] = $workbook(['Unterlagen' => [['sku', 'document', 'version', 'public', 'ordering'], ['SYN-4171', (string)$sheet, 'V1', 'ja', '3'], ['SYN-4171', (string)$manual, '', 'nein', '']]]);
$check($mapping['document'] === 'Unterlagen' && $mapping['item'] === '' && $mapping['relation'] === '', 'The documents sheet is not found: ' . json_encode($mapping));
$import = new Items_Service_WorkbookImport();
$preview = $import->process($book, $mapping);
$check(!$preview['saved'] && $uses() === [] && $media() === [] && $files($staging) === [] && $files($downloads) === $publishedBefore, 'The preview wrote something');
$summary = $preview['summary'];
$check($summary['documents'] === 2 && $summary['createdDocuments'] === 2 && $summary['publishedDocuments'] === 1 && $summary['documentLists'] === 1 && $summary['retainedDocumentLists'] === 0 && $summary['removedDocumentLists'] === 0, 'Summary: ' . json_encode($summary));
$check($preview['publications'] === [['line' => 2, 'sku' => 'SYN-4171', 'document' => $sheet, 'title' => $title, 'version' => 'V1', 'existing' => false]], 'Publications: ' . json_encode($preview['publications']));
$check($preview['modes']['documents'] === 'add', 'The documents list is not added to by default');

// The preview lists each publication escaped, with its line, item, title and version.
$view = new Zend_View();
$view->addHelperPath($root . '/application/views/helpers', 'Zend_View_Helper');
$view->setScriptPath($root . '/application/modules/items/views/scripts');
$translate = new DEEC_Translate('de_DE');
$translate->loadModule('items');
Zend_Registry::set('DEEC_Translate', $translate);
$html = $view->partial('partials/import-publications.phtml', ['publications' => $preview['publications'] + [1 => ['line' => 9, 'sku' => '<i>SKU</i>', 'title' => 'Anleitung', 'version' => '', 'existing' => true]]]);
$check(str_contains($html, 'Als Download öffentlich: 2 Unterlage(n)') && str_contains($html, 'Zeile 2: SYN-4171 – Datenblatt &lt;b&gt;Import&lt;/b&gt; &amp; &quot;Co&quot;, Version V1')
	&& str_contains($html, 'Zeile 9: &lt;i&gt;SKU&lt;/i&gt; – Anleitung, Version neueste · bereits als Download vorhanden') && !str_contains($html, '<b>') && !str_contains($html, '<i>'), 'The publications are not listed escaped: ' . $html);

// A change of the library between preview and confirmation changes the fingerprint: refused, nothing written. A new
// revision of the version changes only the locked state; a version no longer released for sending is a row error.
$db->update('libraryversion', ['revision' => new Zend_Db_Expr('revision + 1')], ['id = ?' => $sheetVersion]);
$check($refused(static fn() => $import->process($book, $mapping, $preview['fingerprint'])) === 'ITEMS_EXCEL_CHANGED' && $uses() === [] && $media() === [] && $files($staging) === [], 'A changed version was not noticed');
$db->update('libraryversion', ['send' => 0], ['id = ?' => $sheetVersion]);
$blocked = null;
try { $import->process($book, $mapping, $preview['fingerprint']); } catch (Items_Service_ImportValidation $exception) { $blocked = array_column($exception->report()['errors'] ?? [], 'reason'); }
$check($blocked !== null && in_array('document_publish_send', $blocked, true) && $uses() === [] && $media() === [] && $files($staging) === [], 'A blocked version was not refused: ' . json_encode($blocked));
$db->update('libraryversion', ['send' => null], ['id = ?' => $sheetVersion]);

// Another account of the tenant signs in between preview and confirmation: its login time is no state of the import.
$preview = $import->process($book, $mapping);
$db->update('user', ['logintime' => gmdate('Y-m-d H:i:s')], ['id = ?' => 4104]);
$probe = $import->process($book, $mapping);
$check($probe['fingerprint'] === $preview['fingerprint'], 'A login of another account changes the fingerprint');

// A failure after the copy was staged, inside the import's transaction: nothing stays, nothing became public.
$db->query('CREATE TRIGGER documents_import_failure BEFORE INSERT ON libraryuse FOR EACH ROW BEGIN IF NEW.documentid = ' . $manual . " THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'SIMULATED'; END IF; END");
$preview = $import->process($book, $mapping);
$check(str_contains($refused(static fn() => $import->process($book, $mapping, $preview['fingerprint'])), 'SIMULATED'), 'The simulated failure did not happen');
$db->query('DROP TRIGGER documents_import_failure');
$check($uses() === [] && $media() === [] && $files($staging) === [] && $files($downloads) === $publishedBefore, 'A failed import kept rows or files: ' . json_encode([$uses(), $media(), $files($staging)]));

// The copy cannot be placed after the commit (the public folder is read-only): the uses stay, the download does not,
// and the result names the document for the hint of the page.
chmod($downloads, 0555);
try {
	$preview = $import->process($book, $mapping);
	$result = $import->process($book, $mapping, $preview['fingerprint']);
} finally {
	chmod($downloads, 0775);
}
$check($result['saved'] && $result['unplaced'] === [$title] && $uses() === [$sheet => (string)$sheetVersion, $manual => null], 'An unplaced copy: ' . json_encode([$result['unplaced'] ?? null, $uses()]));
$check($media() === [] && $files($staging) === [] && $files($downloads) === $publishedBefore, 'An unplaced copy left a download or a file: ' . json_encode([$media(), $files($staging)]));

// The import again: the uses are unchanged, the copy is placed only now, at its position.
$preview = $import->process($book, $mapping);
$check($preview['summary']['unchangedDocuments'] === 2 && $preview['summary']['publishedDocuments'] === 1, 'Second preview: ' . json_encode($preview['summary']));
$result = $import->process($book, $mapping, $preview['fingerprint']);
$placed = $media();
$check($result['saved'] && $result['unplaced'] === [] && count($placed) === 1 && $placed[0]['deleted'] === '0' && $placed[0]['ordering'] === '3' && $placed[0]['title'] === $title && in_array($placed[0]['url'], $files($downloads), true) && $files($staging) === [], 'The import did not publish: ' . json_encode([$result['unplaced'], $placed]));

// Export: the full profile names the documents as the import reads them again; the AI and general profiles never do.
$export = new Items_Service_ProductExport($db, 41);
$exported = static function (string $profile, string $format) use ($export): string {
	$plan = $export->plan($profile, $format, '', [4171]);
	$stream = fopen('php://temp', 'w+');
	$export->write($plan, $stream);
	rewind($stream);
	$content = stream_get_contents($stream);
	fclose($stream);
	return $content;
};
// The full profile holds every sheet for a user with all rights, the documents included.
$sheets = array_keys($export->plan('full', 'xlsx', '', [4171])['sheets']);
$check(in_array('documents', $sheets, true) && $sheets === Items_Service_ProductProfiles::sheets('full'), 'The full profile has no documents sheet: ' . json_encode($sheets));
foreach (['ai', 'general', 'technical', 'prices', 'text', 'status'] as $profile) $check(!isset($export->plan($profile, 'xlsx', '', [4171])['sheets']['documents']), 'The profile ' . $profile . ' names documents');
$path = BASE_PATH . '/documents-export.xlsx';
file_put_contents($path, $exported('full', 'xlsx'));
// Read as the import page does when only the documents sheet is chosen: every other area of the import is left out.
$parser = new Items_Service_ExcelImport();
$others = array_values(array_diff(array_keys(Items_Service_ExcelImport::ALIASES), ['document']));
$read = $parser->read($path, 'xlsx', array_fill_keys($others, Items_Service_ExcelImport::NONE) + ['document' => 'Unterlagen']);
$rows = array_map(static fn(array $row) => array_diff_key($row, ['_line' => 0]), $read['sheets']['Unterlagen']['rows'] ?? []);
$check($rows === [array_combine(Application_Service_DocumentList::FIELDS, ['SYN-4171', (string)$sheet, 'V1', '1', '3', $title, 'datasheet', 'de', '', '']), array_combine(Application_Service_DocumentList::FIELDS, ['SYN-4171', (string)$manual, '', '0', '', 'Anleitung Import', 'manual', '', '', ''])], 'Exported documents: ' . json_encode($rows));
$lines = array_map(static fn(string $line) => json_decode($line, true), array_filter(explode("\n", $exported('full', 'jsonl'))));
$check(count($lines) === 1 && array_column($lines[0]['documents'], 'document') === [(string)$sheet, (string)$manual], 'The full JSON Lines miss the documents');
$ai = $exported('ai', 'jsonl');
// The published datasheet is a public download of the item (media columns); the library documents themselves never appear.
$check(!array_key_exists('documents', json_decode(trim($ai), true)) && !str_contains($ai, 'Anleitung Import') && str_contains($ai, 'Datenblatt'), 'The AI profile names documents: ' . $ai);

// The exported file read again: nothing to change, nothing published twice.
$mapping = $parser->mapping($read);
$expected = array_fill_keys($others, '') + ['document' => 'Unterlagen'];
ksort($expected);
$sorted = $mapping;
ksort($sorted);
$check($sorted === $expected, 'The documents sheet of the export is not chosen: ' . json_encode($mapping));
$preview = $import->process($read, $mapping);
$check($preview['summary']['unchangedDocuments'] === 2 && $preview['summary']['createdDocuments'] === 0 && $preview['summary']['publishedDocuments'] === 0 && $preview['summary']['existingPublications'] === 1 && $preview['publications'][0]['existing'], 'The exported file changes something: ' . json_encode($preview['summary']));
$import->process($read, $mapping, $preview['fingerprint']);
$check($media() === $placed && $files($staging) === [], 'The repeated import published again');

echo "PASS: $checks checks of the documents sheet in the product data exchange\n";
