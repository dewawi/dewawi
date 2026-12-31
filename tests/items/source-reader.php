<?php

// Reading a large PDF in parts (the source path): DEEC_Pdf_Tables::block() on an open, checked file gives the same pages
// and, joined with merge(), the same tables as read(), also for a table that goes on across two parts; the end of the
// document only on the reader's own message for the range asked, protected and defect files; the page count of pdfinfo
// only from exactly one line; DEEC_Pdf_Reader::run() for the mail
// text unchanged around runHandle(); DEEC_Storage::open() refuses another size, other bytes, a symbolic link and a path
// outside the installation; and the limits of read() and of the mail text stay as they are. Synthetic PDFs only; no
// database, no network.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
error_reporting(E_ALL);
$root = dirname(__DIR__, 2);
$base = sys_get_temp_dir() . '/dewawi-source-reader-' . bin2hex(random_bytes(6));
mkdir($base . '/configs', 0700, true);
define('BASE_PATH', $base);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
require $root . '/vendor/autoload.php';
require_once 'Zend/Loader/Autoloader.php';
Zend_Loader_Autoloader::getInstance()->registerNamespace('DEEC_');
require $root . '/application/modules/mail/services/Text.php';
require __DIR__ . '/pdf-table-fixtures.php';
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
register_shutdown_function(static function () use ($base): void {
	if (!is_dir($base)) return;
	foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) $file->isDir() && !$file->isLink() ? rmdir((string)$file) : unlink((string)$file);
	rmdir($base);
});

$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) { fwrite(STDERR, "FAIL: $message\n"); exit(1); } }
function fails(callable $run): string { try { $run(); return 'none'; } catch (Throwable $e) { return $e->getMessage(); } }

$reader = DEEC_Pdf_Reader::reader();
check($reader !== null, 'A PDF reader is installed');
$open = static function (string $bytes) { $file = tmpfile(); fwrite($file, $bytes); return $file; };
// All parts of a PDF from page 1 until the reader reports the end, five pages each.
$parts = static function (string $bytes) use ($reader, $open): array {
	$file = $open($bytes);
	$blocks = [];
	for ($first = 1; ; $first += 5) {
		$block = DEEC_Pdf_Tables::block($reader, $file, $first, $first + 4);
		$blocks[] = $block;
		if ($block['state'] !== 'ok' || $block['count'] < 5) break;
	}
	fclose($file);
	return $blocks;
};
$joined = static fn(array $blocks): array => ['pages' => array_merge(...array_column($blocks, 'pages')), 'tables' => DEEC_Pdf_Tables::merge(array_merge(...array_column($blocks, 'tables')))];
$read = static fn(string $pdf): array => DEEC_Pdf_Tables::read($pdf, hash('sha256', $pdf));
$text = static fn(int $page): array => [[20, 20, "Seite $page mit genug lesbarem Text für die Prüfung der Teile."]];
$table = static fn(array $rows): array => PdfTableFixtures::table([20, 70, 120], 30, $rows);
$head = ['Modell', 'Leistung', 'Gewicht'];

// --- Parts give what read() gives ----------------------------------------------------------------------------------------------
$pages = [];
for ($page = 1; $page <= 12; $page++) $pages[] = $page === 3 ? $table([$head, ['MX-10', '10,2', '95'], ['MX-12', '12,4', '98']]) : ($page === 9 ? [] : $text($page));
// A table on pages 5 and 6 goes on across the border of two parts.
$pages[4] = $table([$head, ['MX-14', '14,1', '102']]);
$pages[5] = $table([['MX-16', '16,0', '110'], ['MX-18', '18,3', '121']]);
// A page in the second part names the validity of the document (B1).
$pages[6] = array_merge($text(7), [[20, 60, 'Preisliste gültig ab 01.04.2026']]);
$pdf = PdfTableFixtures::pdf($pages);
$blocks = $parts($pdf);
$whole = $read($pdf);
check(array_column($blocks, 'state') === ['ok', 'ok', 'ok'] && array_column($blocks, 'count') === [5, 5, 2], 'Twelve pages in three parts, the last one shorter: ' . json_encode(array_column($blocks, 'count')));
check($joined($blocks) === ['pages' => $whole['pages'], 'tables' => $whole['tables']], 'The parts joined are the pages and tables of read()');
check(($whole['pages'][6]['dates'] ?? null) === ['2026-04-01'] && count(array_filter($whole['pages'], static fn(array $page): bool => isset($page['dates']))) === 1, 'The date of validity on its page, in parts as in read()');
check(count($whole['tables']) === 2 && $whole['tables'][1]['pages'] === [5, 6] && count($whole['tables'][1]['rows']) === 3, 'A table over the border of two parts is one table: ' . json_encode(array_map(static fn($t) => $t['pages'], $whole['tables'])));
check(array_sum(array_column($blocks, 'words')) === array_sum(array_column($whole['pages'], 'words')) && $blocks[0]['cells'] === 6 + 3 && $blocks[1]['cells'] === 6, 'Words and cells of each part for the limits of the whole document: ' . json_encode(array_column($blocks, 'cells')));
$file = $open($pdf);
check(DEEC_Pdf_Tables::block($reader, $file, 13, 17)['state'] === 'end' && DEEC_Pdf_Tables::block($reader, $file, 11, 15)['count'] === 2, 'A part after the last page is the end; one over it ends there');
check(DEEC_Pdf_Tables::block($reader, $file, 6, 6)['tables'][0]['rows'][0]['cells'][0]['text'] === 'MX-16', 'One page alone');
foreach ([[0, 4], [5, 4], [1, 6]] as [$from, $to]) check(fails(static fn() => DEEC_Pdf_Tables::block($reader, $file, $from, $to)) === 'Invalid page range', "Pages $from to $to are no part");
check(DEEC_Pdf_Reader::pages($reader, $file, 10, 536870912) === 12, 'pdfinfo names the pages');
fclose($file);
$fifteen = PdfTableFixtures::pdf(array_map($text, range(1, 15)));
check(array_column($parts($fifteen), 'state') === ['ok', 'ok', 'ok', 'end'], 'A document of whole parts ends with a part after its last page');

// --- Refused files -------------------------------------------------------------------------------------------------------------
$file = $open(PdfTableFixtures::pdf([$text(1)], false, 'geheim'));
check(DEEC_Pdf_Tables::block($reader, $file, 1, 5)['state'] === 'protected', 'A PDF with a password');
$file = $open("%PDF-1.4\n" . str_repeat('kaputt ', 50));
check(DEEC_Pdf_Tables::block($reader, $file, 1, 5)['state'] === 'defect' && DEEC_Pdf_Reader::pages($reader, $file, 10, 536870912) === null, 'A defect PDF: no part, no page count');
$closed = $open($pdf);
fclose($closed);
check(DEEC_Pdf_Reader::runHandle($reader, ['-f', '1', '-l', '1'], $closed, 1000, 5, 536870912)['status'] === 'failed', 'A closed file is not read');
$scan = $parts(PdfTableFixtures::scan());
check($scan[0]['state'] === 'ok' && $scan[0]['pages'][0]['state'] === 'ocr' && $scan[0]['tables'] === [], 'A scan: its page needs OCR');

// --- The mail text around runHandle() ---------------------------------------------------------------------------------------
$run = DEEC_Pdf_Reader::run($reader, ['-enc', 'UTF-8', '-f', '1', '-l', '2'], $pdf, 100000, 10, 536870912);
check($run['status'] === 'ok' && str_contains($run['output'], 'Seite 1 mit') && str_contains($run['output'], 'Seite 2 mit') && !str_contains($run['output'], 'Seite 4'), 'run() reads the bytes as before');
check(DEEC_Pdf_Reader::run($reader, ['-enc', 'UTF-8'], $pdf, 10, 10, 536870912)['status'] === 'limit', 'and stops at its output limit');
$extract = Mail_Service_Text::extract('pdf', $pdf);
check($extract['status'] === 'partial' && count($extract['pages']) === 12 && $extract['missing'] === [9] && str_contains($extract['pages'][12], 'Seite 12'), 'The text of documents reads all pages: ' . json_encode([$extract['status'], $extract['missing']]));

// --- Limits that stay ------------------------------------------------------------------------------------------------------------
$constants = static fn(string $class): array => (new ReflectionClass($class))->getConstants();
// The words and months of the dates of validity are vocabulary, not limits (B1).
check(array_diff_key($constants('DEEC_Pdf_Tables'), ['VALIDITY' => true, 'MONTHS' => true]) === ['FORMAT' => 'dewawi-pdf-tables', 'VERSION' => 1, 'SIZE' => 10485760, 'PAGES' => 200, 'BLOCK' => 5, 'OUTPUT' => 4194304, 'SECONDS' => 10, 'MEMORY' => 536870912,
	'BUDGET' => 120, 'RESULT' => 8388608, 'WORDS' => 20000, 'CELLS' => 5000, 'DOCUMENT_WORDS' => 200000, 'DOCUMENT_CELLS' => 50000, 'TEXT' => 200, 'PAGE_TEXT' => 20, 'WORD_GAP' => 0.6, 'LINE_GAP' => 2.5, 'DATES' => 5],
	'The limits of read() and of every part: ' . json_encode($constants('DEEC_Pdf_Tables')));
$mail = $constants('Mail_Service_Text');
check([$mail['SIZE'], $mail['PAGES'], $mail['OUTPUT'], $mail['SECONDS'], $mail['MEMORY']] === [10485760, 40, 1048576, 10, 536870912], 'The limits of the mail text: ' . json_encode(array_intersect_key($mail, array_flip(['SIZE', 'PAGES', 'OUTPUT', 'SECONDS', 'MEMORY']))));

// --- The end and the page count only as the reader names them ---------------------------------------------------------------
// Stand-ins for the reader and pdfinfo with a fixed error output or page count (a text of a document could reach both).
$fake = static function (string $name, string $stdout, string $stderr, int $exit) use ($base): string {
	$directory = $base . '/fake-' . bin2hex(random_bytes(4));
	mkdir($directory, 0700);
	file_put_contents($directory . '/' . $name, "#!/bin/sh\nprintf '%s' " . escapeshellarg($stdout) . "\nprintf '%s' " . escapeshellarg($stderr) . " >&2\nexit $exit\n");
	chmod($directory . '/' . $name, 0700);
	return $directory . '/' . $name;
};
$file = $open($pdf);
$range = 'Command Line Error: Wrong page range given: the first page (13) can not be after the last page (12).' . "\n";
check(DEEC_Pdf_Tables::block($fake('pdftotext', '', $range, 99), $file, 13, 17)['state'] === 'end', 'The reader\'s own message for this range is the end');
check(DEEC_Pdf_Tables::block($fake('pdftotext', '', 'Syntax Error: font X' . "\n" . $range, 99), $file, 13, 17)['state'] === 'defect', 'The message after other error output is no end');
check(DEEC_Pdf_Tables::block($fake('pdftotext', '', str_replace('(13)', '(6)', $range), 99), $file, 13, 17)['state'] === 'defect', 'The message for another range is no end');
check(DEEC_Pdf_Tables::block($fake('pdftotext', '', str_replace('(12)', '(14)', $range), 99), $file, 13, 17)['state'] === 'defect', 'A last page after the first one asked for is no end');
$info = static fn(string $output): ?int => DEEC_Pdf_Reader::pages(dirname($fake('pdfinfo', $output, '', 0)) . '/pdftotext', $file, 10, 536870912);
check($info("Title: Katalog\nPages: 12\n") === 12 && $info("Title: Katalog\nPages: 1\nPages: 12\n") === null && $info("Title: Katalog\n") === null, 'pdfinfo: exactly one pages line, else no count');
fclose($file);

// --- A stored file opened for reading in parts --------------------------------------------------------------------------------
$relative = DEEC_Storage::library(7, hash('sha256', $pdf));
DEEC_Storage::write($relative, $pdf, hash('sha256', $pdf));
$handle = DEEC_Storage::open($relative, strlen($pdf), hash('sha256', $pdf));
check(ftell($handle) === 0 && DEEC_Pdf_Tables::block($reader, $handle, 1, 5)['count'] === 5, 'The stored file is opened, checked and read in parts');
fclose($handle);
check(fails(static fn() => DEEC_Storage::open($relative, strlen($pdf) + 1, hash('sha256', $pdf))) === 'STORAGE_UNREADABLE' && fails(static fn() => DEEC_Storage::open($relative, strlen($pdf), str_repeat('0', 64))) === 'STORAGE_UNREADABLE',
	'Another size or other bytes are not opened');
// The link lies in the folder of the stored file. A folder of its own was that folder in one run of 256 (the hash of the
// PDF changes with its creation date).
$link = DEEC_Storage::library(7, substr(hash('sha256', $pdf), 0, 2) . str_repeat('a', 62));
symlink($base . '/' . $relative, $base . '/' . $link);
check(fails(static fn() => DEEC_Storage::open($link, strlen($pdf), hash('sha256', $pdf))) === 'STORAGE_UNREADABLE', 'A symbolic link is not followed');
check(fails(static fn() => DEEC_Storage::open('../outside.pdf', strlen($pdf), hash('sha256', $pdf))) === 'STORAGE_UNREADABLE' && fails(static fn() => DEEC_Storage::open('files/library', 0, hash('sha256', ''))) === 'STORAGE_UNREADABLE',
	'Nothing outside the installation and no folder');

echo "PASS: {$checks} source reader checks\n";
