<?php

// Local reading of documents (Mail_Service_Text): which files are offered, text PDFs page by page with their page breaks,
// a scan, a partly empty document, a password, a defect and a truncated file, too many pages and too large a file, plain
// text in UTF-8 and Windows-1252, no reader installed or switched off by the operator (everything else keeps working),
// and that the reader gets the bytes only through an open file, never a name or a shell. Synthetic documents only.
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/documents.php';

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });
$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) throw new RuntimeException($message); }

$ini = BASE_PATH . '/configs/mail.ini';
$original = file_get_contents($ini);
register_shutdown_function(static function () use ($ini, $original): void { file_put_contents($ini, $original); });
$reader = static function (?string $setting) use ($ini, $original): void { file_put_contents($ini, $original . ($setting === null ? '' : "\n[documents]\npdftotext = $setting\n")); };

// --- Which files are offered ---------------------------------------------------------------------------------------------
check(Mail_Service_Text::kind('x.bin', 'application/octet-stream', "  %PDF-1.7\n") === 'pdf' && Mail_Service_Text::kind('Anfrage.PDF', 'application/octet-stream', 'x') === 'pdf'
	&& Mail_Service_Text::kind('a', 'application/pdf', '') === 'pdf', 'PDF by its first bytes, its name or its type');
check(Mail_Service_Text::kind('notiz.txt', 'application/octet-stream', 'Text') === 'text' && Mail_Service_Text::kind('notiz', 'text/plain', 'Text') === 'text'
	&& Mail_Service_Text::kind('notiz.txt', 'text/plain', "MZ\0\0") === null, 'Plain text by name or type, never with zero bytes');
foreach (['Angebot.docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'Liste.xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
	'Folien.pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'logo.png' => 'image/png', 'alt.doc' => 'application/msword', 'seite.html' => 'text/html'] as $name => $type) {
	check(Mail_Service_Text::kind($name, $type, "PK\x03\x04") === null, "Not offered: $name");
}

// --- Text PDFs -----------------------------------------------------------------------------------------------------------
check(Mail_Service_Text::reader() !== null, 'This machine has a PDF reader (poppler-utils), as the checks below need');
$k40 = TestDocuments::pdf(["DEWAWI / TESTKATALOG / K40 / VERSION 2\nK40 · Variante A\nArtikel DEMO-40-A\nMontagesatz A-17",
	"DEWAWI / TESTKATALOG / K40 / VERSION 2\nK40 · Variante B\nArtikel DEMO-40-B\nMontagesatz B-26"]);
$text = Mail_Service_Text::extract('pdf', $k40);
check($text['status'] === 'ok' && array_keys($text['pages']) === [1, 2] && !$text['missing'] && !$text['more'], 'Two pages read: ' . json_encode($text['status']));
check(str_contains($text['pages'][1], 'Montagesatz A-17') && !str_contains($text['pages'][1], 'B-26') && str_contains($text['pages'][2], 'DEMO-40-B') && str_contains($text['pages'][2], 'B-26')
	&& !str_contains($text['pages'][2], 'A-17') && str_contains($text['pages'][1], 'K40 · Variante A'), 'Each page with its own text, the page break kept, UTF-8 intact');
$partly = Mail_Service_Text::extract('pdf', TestDocuments::pdf(["Seite eins mit genug lesbarem Text für die Prüfung.", '', "Seite drei mit genug lesbarem Text für die Prüfung."]));
check($partly['status'] === 'partial' && $partly['missing'] === [2] && count($partly['pages']) === 3, 'An empty page in between is named as missing: ' . json_encode($partly));
$scan = Mail_Service_Text::extract('pdf', TestDocuments::scan());
check($scan['status'] === 'scan' && $scan['missing'] === [1], 'A page that is only an image is a scan');
$locked = Mail_Service_Text::extract('pdf', TestDocuments::pdf(['Vertraulicher Inhalt mit genug Text für die Prüfung.'], 'Geschützt', 'geheim'));
check($locked['status'] === 'protected' && !$locked['pages'], 'A PDF with a password is protected and not read: ' . $locked['status']);
check(Mail_Service_Text::extract('pdf', substr($k40, 0, 300))['status'] === 'defect' && Mail_Service_Text::extract('pdf', "%PDF-1.4\n" . random_bytes(2000))['status'] === 'defect'
	&& Mail_Service_Text::extract('pdf', 'Kein PDF')['status'] === 'defect', 'Truncated or garbage PDF is defect');
$long = Mail_Service_Text::extract('pdf', TestDocuments::pdf(array_map(static fn(int $page) => "Seite $page mit genug lesbarem Text für die Prüfung.", range(1, Mail_Service_Text::PAGES + 2))));
check($long['status'] === 'partial' && $long['more'] && count($long['pages']) === Mail_Service_Text::PAGES && !$long['missing'], 'Beyond PAGES: the first pages read, the rest named');
check(Mail_Service_Text::extract('pdf', '%PDF-1.4' . str_repeat(' ', Mail_Service_Text::SIZE))['status'] === 'limit', 'Too large a file is not read at all');

// --- Plain text ----------------------------------------------------------------------------------------------------------
$plain = Mail_Service_Text::extract('text', "Korrigierte Anfrage\r\n3 × DEMO-40-B\u{200B}\x07\r\n");
check($plain['status'] === 'ok' && $plain['pages'] === [1 => "Korrigierte Anfrage\n3 × DEMO-40-B"], 'Plain text: one page, control and format characters removed');
check(Mail_Service_Text::extract('text', "Gr\xFC\xDFe aus K\xF6ln, Bestellung DEMO-40-B")['pages'][1] === 'Grüße aus Köln, Bestellung DEMO-40-B', 'Windows-1252 converted');
check(Mail_Service_Text::extract('text', "a\0b")['status'] === 'defect' && Mail_Service_Text::extract('text', '  - ')['status'] === 'scan', 'Binary text is defect, text without letters has none');
check(Mail_Service_Text::extract('docx', 'PK')['status'] === 'office' && Mail_Service_Text::extract('png', 'x')['status'] === 'image' && Mail_Service_Text::extract('odt', 'PK')['status'] === 'unsupported',
	'Office files and images are stored only, other kinds are not read');

// --- The reader: switched off, missing, configured -----------------------------------------------------------------------
$reader('off');
check(Mail_Service_Text::reader() === null && Mail_Service_Text::extract('pdf', $k40)['status'] === 'unavailable', 'Switched off by the operator: PDFs stay unread');
check(Mail_Service_Text::extract('text', 'Plain text still works without the PDF reader.')['status'] === 'ok', 'Plain text keeps working without a PDF reader');
$reader('/nonexistent/pdftotext');
check(Mail_Service_Text::extract('pdf', $k40)['status'] === 'unavailable', 'A configured reader that does not exist is none');
$reader('pdftotext');
check(Mail_Service_Text::reader() === null, 'Only an absolute path is run, never a name looked up in PATH');
$path = is_executable('/usr/bin/pdftotext') ? '/usr/bin/pdftotext' : '/usr/local/bin/pdftotext';
$reader($path);
check(Mail_Service_Text::reader() === $path && Mail_Service_Text::extract('pdf', $k40)['status'] === 'ok', 'A configured absolute path is used');
$reader(null);
// The reader runs on an open file without a name and with an empty environment: a document named like a shell command
// or containing one changes nothing, and nothing is left behind in the temporary directory.
$before = scandir(sys_get_temp_dir());
$tricky = Mail_Service_Text::extract('pdf', TestDocuments::pdf(['$(touch /tmp/dewawi-text-check) `id` ; rm -rf / | cat /etc/passwd && echo enough text here']));
check($tricky['status'] === 'ok' && str_contains($tricky['pages'][1], '$(touch /tmp/dewawi-text-check)') && !file_exists('/tmp/dewawi-text-check'), 'Text is data, never a command');
check(array_diff(scandir(sys_get_temp_dir()), $before) === [], 'No temporary file left behind');
// The process itself is the shared reader (DEEC_Pdf_Reader); the text service passes it fixed arguments only.
$source = file_get_contents(dirname(__DIR__, 2) . '/application/modules/mail/services/Text.php');
$process = file_get_contents(dirname(__DIR__, 2) . '/library/DEEC/Pdf/Reader.php');
$shell = '/\b(?:shell_exec|exec|system|passthru|popen)\s*\(/';
check(str_contains($process, "'bypass_shell' => true") && !preg_match($shell, $process) && !preg_match($shell, $source) && !str_contains($source, 'proc_open') && !str_contains($source, '-nopgbrk'),
	'proc_open with an argument list only, page breaks not switched off');

echo "PASS: $checks checks of reading documents locally (PDF pages, scan, partial, password, defect, limits, plain text, no or switched-off reader)\n";
