<?php

// Tables of text PDFs from the positions of their words (DEEC_Pdf_Tables): columns, two-line headers, empty and unclear
// cells, rows without a number below the header, section titles, descriptions over two lines, two tables on a page, notes between two tables in other columns, a table in
// which no line fills every column, the labels of a drawing above a table, columns that are not clear, values above each other, text around a table, a table over a page break with and without its header, texts written
// in reverse order, special characters, control characters in the text of a font, scans, empty pages, password, defect and foreign bytes, the limits of pages,
// words and cells per page and per document (with bounded memory), output and time, metadata with markup, no reader, and
// the same result for the same file. Synthetic PDFs only; no database, no network. The reader settings run in a child
// process with its own configs/mail.ini.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
error_reporting(E_ALL);
$root = dirname(__DIR__, 2);
$child = $argv[1] ?? null;
define('BASE_PATH', $child !== null ? $argv[2] : $root);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
require $root . '/vendor/autoload.php';
require_once 'Zend/Loader/Autoloader.php';
Zend_Loader_Autoloader::getInstance()->registerNamespace('DEEC_');
require __DIR__ . '/pdf-table-fixtures.php';
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });

$read = static fn(string $pdf): array => DEEC_Pdf_Tables::read($pdf, hash('sha256', $pdf));
$simple = static fn(): string => PdfTableFixtures::pdf([PdfTableFixtures::table([20, 70, 120], 30, [['Modell', 'Leistung'], ['MX-10', '10,2'], ['MX-12', '12,4']])]);
// Child: read one PDF with the reader settings of the configs/mail.ini below BASE_PATH and print the status and memory.
if ($child === '--child') { $status = $read($simple())['status']; echo json_encode(['status' => $status, 'peak' => memory_get_peak_usage()]); exit(0); }

$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) { fwrite(STDERR, "FAIL: $message\n"); exit(1); } }
// The texts of the cells of a table by row, and the titles of its columns.
$cells = static fn(array $table): array => array_map(static fn($row) => array_map(static fn($cell) => [$cell['column'], $cell['text'], $cell['state']], $row['cells']), $table['rows']);
$titles = static fn(array $table): array => array_column($table['columns'], 'title');

// --- One table: columns, a header over two lines, positions ---------------------------------------------------------------
$rows = [['Modell', 'Kälteleistung', 'Leistungsaufnahme'], [null, 'kW (A35/W7)', 'kW'], ['MX-10', '10,2', '3,1'], ['MX-12', '12,4', '3,9']];
$texts = array_merge([[20, 15, 'Technische Daten der Baureihe MX mit einem längeren Einleitungstext.']], PdfTableFixtures::table([20, 70, 120], 30, $rows), [[20, 80, 'Alle Angaben ohne Gewähr; Änderungen vorbehalten.']]);
$pdf = PdfTableFixtures::pdf([$texts]);
$result = $read($pdf);
check($result['status'] === 'ok' && $result['format'] === 'dewawi-pdf-tables' && $result['version'] === 1 && !$result['more'] && count($result['tables']) === 1, 'One table: ' . json_encode([$result['status'], count($result['tables'])]));
$table = $result['tables'][0];
check($titles($table) === ['Modell', 'Kälteleistung kW (A35/W7)', 'Leistungsaufnahme kW'] && $table['columns'][1]['header'] === ['Kälteleistung', 'kW (A35/W7)'], 'Header levels per column and joined: ' . json_encode($titles($table)));
check($cells($table) === [[[0, 'MX-10', 'ok'], [1, '10,2', 'ok'], [2, '3,1', 'ok']], [[0, 'MX-12', 'ok'], [1, '12,4', 'ok'], [2, '3,9', 'ok']]], 'Rows by column, decimal commas kept, text before and after not in the table: ' . json_encode($cells($table)));
$cell = $table['rows'][0]['cells'][1];
// 70 mm from the left, 30 + 2 × 7 mm from the top: 198.4 pt and 124.7 pt (the box starts at the top of the glyphs).
check($cell['page'] === 1 && abs($cell['box'][0] - 198.43) < 1.5 && $cell['box'][1] > 120 && $cell['box'][1] < 130 && $cell['box'][2] > $cell['box'][0] && $cell['box'][3] > $cell['box'][1]
	&& $table['pages'] === [1] && !$table['continued'], 'Each cell keeps its page and box in points: ' . json_encode($cell));
check(array_column($table['rows'], 'row') === [1, 2] && array_column($table['rows'][1]['cells'], 'id') === ['t1.r2.c0', 't1.r2.c1', 't1.r2.c2'], 'Rows and cells are numbered for their source');
check($result['pages'] === [['page' => 1, 'width' => 595.28, 'height' => 841.89, 'state' => 'ok', 'words' => 27, 'tables' => 1]], 'The page with its size, state and counts: ' . json_encode($result['pages']));
check(preg_match('/^[0-9a-f]{64}$/D', $result['sha256']) && $result['sha256'] === hash('sha256', json_encode(array_diff_key($result, ['sha256' => true]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), 'The SHA-256 of the result');
$again = $read($pdf);
check($again === $result, 'The same file gives the same result');

// --- Order in the file never decides --------------------------------------------------------------------------------------
$reversed = $read(PdfTableFixtures::pdf([$texts], true));
check($reversed['tables'] === $result['tables'], 'Texts written in reverse order give the same table');

// --- Empty and unclear cells -----------------------------------------------------------------------------------------------
$sparse = $read(PdfTableFixtures::pdf([array_merge(PdfTableFixtures::table([20, 70, 120], 30, [['Modell', 'Leistung', 'Gewicht'], ['MX-10', '10,2', '95'], ['MX-12', null, '98']]),
	PdfTableFixtures::table([20], 51, [['MX-14 Sonderausführung mit verlängerter Lieferzeit']]))]));
check(count($sparse['tables']) === 1 && $cells($sparse['tables'][0]) === [[[0, 'MX-10', 'ok'], [1, '10,2', 'ok'], [2, '95', 'ok']], [[0, 'MX-12', 'ok'], [2, '98', 'ok']],
	[[null, 'MX-14 Sonderausführung mit verlängerter Lieferzeit', 'unclear']]], 'An empty cell stays empty; a text over two columns is unclear, not assigned: ' . json_encode($cells($sparse['tables'][0] ?? ['rows' => []])));
check($sparse['tables'][0]['rows'][2]['cells'][0]['id'] === 't1.r3.u0', 'An unclear cell has an id of its own, never one of a column');

// --- Rows without a number: the header ends at the first data line ----------------------------------------------------------
// A row whose price is a text stays a row when its first cell has a digit (an article number); a bottom line of the header
// without one stays header, also on a page that goes on without the header.
$texts = PdfTableFixtures::table([20, 55, 150], 30, [['Artikel-Nr.', 'Bezeichnung', 'Listenpreis'], [null, null, 'netto EUR'], ['SA-100', 'Verflüssigungssatz', 'auf Anfrage'], ['SA-110', 'Verflüssigungssatz', '–'], ['SA-120', 'Verflüssigungssatz', '1.720,00']]);
$priced = $read(PdfTableFixtures::pdf([$texts, PdfTableFixtures::table([20, 55, 150], 30, [['SA-130', 'Verflüssigungssatz', 'ab 2.050,00'], ['SA-140', 'Verflüssigungssatz', '2.890,00']])]));
check(count($priced['tables']) === 1 && $titles($priced['tables'][0]) === ['Artikel-Nr.', 'Bezeichnung', 'Listenpreis netto EUR'] && $priced['tables'][0]['pages'] === [1, 2]
	&& array_map(static fn($row) => $row['cells'][2]['text'], $priced['tables'][0]['rows']) === ['auf Anfrage', '–', '1.720,00', 'ab 2.050,00', '2.890,00'], 'Rows with a text price stay rows, on both pages: ' . json_encode(array_map($cells, $priced['tables'])));
$bottom = $read(PdfTableFixtures::pdf([PdfTableFixtures::table([20, 70, 120], 30, [[null, 'Kälteleistung', 'Gewicht'], ['Modell', 'kW (A35/W7)', 'kg'], ['MX-10', '10,2', '95']])]));
check($titles($bottom['tables'][0]) === ['Modell', 'Kälteleistung kW (A35/W7)', 'Gewicht kg'] && count($bottom['tables'][0]['rows']) === 1, 'A header label on the bottom line stays header: ' . json_encode($titles($bottom['tables'][0] ?? ['columns' => []])));

// --- Section titles and descriptions over two lines -------------------------------------------------------------------------
// A title of the first section of rows, as far below the header as the rows are apart, is a row and not part of the first
// head; a second language in small type close below a head stays head.
$sections = $read(PdfTableFixtures::pdf([PdfTableFixtures::table([20, 70, 120], 30, [['Art.-Nr.', 'Bezeichnung', 'Preis'], ['Wärmepumpen'], ['FH-06', 'Wärmepumpe 6 kW', '7.450,00'], ['Zubehör'], ['FZ-100', 'Pufferspeicher', '890,00']])]));
check(count($sections['tables']) === 1 && $titles($sections['tables'][0]) === ['Art.-Nr.', 'Bezeichnung', 'Preis'] && $cells($sections['tables'][0]) === [[[0, 'Wärmepumpen', 'ok']],
	[[0, 'FH-06', 'ok'], [1, 'Wärmepumpe 6 kW', 'ok'], [2, '7.450,00', 'ok']], [[0, 'Zubehör', 'ok']], [[0, 'FZ-100', 'ok'], [1, 'Pufferspeicher', 'ok'], [2, '890,00', 'ok']]],
	'The first section title is a row, not part of the head: ' . json_encode([$titles($sections['tables'][0] ?? ['columns' => []]), $cells($sections['tables'][0] ?? ['rows' => []])], JSON_UNESCAPED_UNICODE));
$languages = $read(PdfTableFixtures::pdf([array_merge(PdfTableFixtures::table([20, 70, 120], 30, [['Modello', 'Potenza', 'Peso'], ['MX-10', '10,2', '95']]), [[20, 33.5, 'Model', 7]])]));
check($titles($languages['tables'][0]) === ['Modello Model', 'Potenza', 'Peso'] && count($languages['tables'][0]['rows']) === 1, 'A second language close below a head stays head: ' . json_encode($titles($languages['tables'][0] ?? ['columns' => []])));
// A description over two lines is one cell; a row with a number in its first cell below it, a line in the price column and
// a line farther below stay apart.
$wrapped = $read(PdfTableFixtures::pdf([[
	...PdfTableFixtures::table([20, 50, 150], 30, [['Art.-Nr.', 'Beschreibung', 'Preis'], ['FH-06-M', 'Wärmepumpe F-H 06 Monoblock,', '7.450,00'], [], ['FH-09-M', 'Wärmepumpe F-H 09 Monoblock', '8.990,00'], [], ['FZ-210', 'Raumbedienteil,', '245,50'], [null, 'Fernbedienung']]),
	[50, 40.8, 'Außenaufstellung'], [150, 54.8, 'ab 1.1.'],
]]));
check(count($wrapped['tables']) === 1 && $cells($wrapped['tables'][0]) === [[[0, 'FH-06-M', 'ok'], [1, 'Wärmepumpe F-H 06 Monoblock, Außenaufstellung', 'ok'], [2, '7.450,00', 'ok']],
	[[0, 'FH-09-M', 'ok'], [1, 'Wärmepumpe F-H 09 Monoblock', 'ok'], [2, '8.990,00', 'ok']], [[2, 'ab 1.1.', 'ok']], [[0, 'FZ-210', 'ok'], [1, 'Raumbedienteil,', 'ok'], [2, '245,50', 'ok']], [[1, 'Fernbedienung', 'ok']]],
	'A description over two lines is one cell, other lines stay rows: ' . json_encode($cells($wrapped['tables'][0] ?? ['rows' => []]), JSON_UNESCAPED_UNICODE));
// A text centred on the row of its number starts above that row, nearer to it than to the row before: it is the cell of
// that row. A note below a row starts with another sign, and a heading below starts beside the text above: they stay rows.
// None goes on the text of the row before.
$texts = static fn(array $table): array => array_map(static fn($row) => array_map(static fn($cell) => $cell['text'], $row['cells']), $table['rows']);
$centred = $read(PdfTableFixtures::pdf([[
	...PdfTableFixtures::table([20, 50, 150], 30, [['Pos.', 'Bezeichnung', 'Menge'], ['P-14', 'Lüfterhalter', '1']]),
	[50, 40.2, 'Platte für'], [20, 42, 'P-15'], [150, 42, '1'], [50, 45, 'Wasseranschlüsse'],
	[20, 52, 'P-16'], [50, 52, 'Fühlerhalter'], [150, 52, '1'], [50, 55.6, '*=nur mit Kit'],
	[20, 62, 'P-17'], [50, 62, 'Halter'], [150, 62, '1'], [44, 65.6, 'Weitere Teile'],
]]));
check(count($centred['tables']) === 1 && $texts($centred['tables'][0]) === [['P-14', 'Lüfterhalter', '1'], ['P-15', 'Platte für Wasseranschlüsse', '1'], ['P-16', 'Fühlerhalter', '1'], ['*=nur mit Kit'],
	['P-17', 'Halter', '1'], ['Weitere Teile']], 'A centred text is the cell of its row; a note and a heading that starts beside the column stay rows: ' . json_encode($texts($centred['tables'][0] ?? ['rows' => []]), JSON_UNESCAPED_UNICODE));
$box = $wrapped['tables'][0]['rows'][0]['cells'][1]['box'];
check($box[3] - $box[1] > 15 && $wrapped['tables'][0]['rows'][0]['y1'] === $box[3], 'The joined cell spans both lines: ' . json_encode($box));

// --- Two tables on a page, special characters --------------------------------------------------------------------------------
$two = $read(PdfTableFixtures::pdf([array_merge(PdfTableFixtures::table([20, 70], 30, [['Modell', 'Leistung'], ['MX-10', '10,2'], ['MX-12', '12,4']]),
	[[20, 70, 'Zubehör']], PdfTableFixtures::table([20, 90, 150], 85, [['Teil', 'Bezeichnung', 'Preis'], ['Z-1', 'Wandkonsole <A> & "B"', '45,00'], ['Z-2', 'Schwingungsdämpfer', '12,50']]))]));
check(count($two['tables']) === 2 && $titles($two['tables'][0]) === ['Modell', 'Leistung'] && $titles($two['tables'][1]) === ['Teil', 'Bezeichnung', 'Preis']
	&& $two['tables'][1]['rows'][0]['cells'][1]['text'] === 'Wandkonsole <A> & "B"' && array_column($two['tables'], 'table') === [1, 2], 'Two tables apart; special characters kept as text: ' . json_encode(array_map($titles, $two['tables'])));

// --- Notes between two tables in other columns; columns that are not clear --------------------------------------------------
// Notes wider than the tables, set without a larger gap between two tables whose columns do not line up: two tables, the
// notes in neither. Lines that look like a table without clear columns make their page unclear, never silently empty.
$notes = $read(PdfTableFixtures::pdf([array_merge(PdfTableFixtures::table([20, 60, 90, 120], 30, [['Typ', 'Leistung', 'Strom', 'Gewicht'], ['AX-1', '12,5', '4,1', '80'], ['AX-2', '14,0', '4,6', '86']]),
	[[10, 52, '(1) Gemessen bei voller Drehzahl und Nenndurchfluss'], [85, 52, '(2) Alle Werte gerundet und ohne Gewähr'], [10, 55.5, 'nach der jeweils gültigen Norm, mit Toleranz von 5 %.'], [85, 55.5, 'Technische Änderungen bleiben vorbehalten.']],
	PdfTableFixtures::table([20, 85, 110, 140], 62, [['Typ', 'Breite', 'Tiefe', 'Höhe'], ['AX-1', '800', '450', '1200'], ['AX-2', '850', '450', '1250']]))]));
check($notes['status'] === 'ok' && array_map($titles, $notes['tables']) === [['Typ', 'Leistung', 'Strom', 'Gewicht'], ['Typ', 'Breite', 'Tiefe', 'Höhe']]
	&& array_map($cells, $notes['tables']) === [[[[0, 'AX-1', 'ok'], [1, '12,5', 'ok'], [2, '4,1', 'ok'], [3, '80', 'ok']], [[0, 'AX-2', 'ok'], [1, '14,0', 'ok'], [2, '4,6', 'ok'], [3, '86', 'ok']]],
		[[[0, 'AX-1', 'ok'], [1, '800', 'ok'], [2, '450', 'ok'], [3, '1200', 'ok']], [[0, 'AX-2', 'ok'], [1, '850', 'ok'], [2, '450', 'ok'], [3, '1250', 'ok']]]],
	'Notes between two tables in other columns end the first; both are read: ' . json_encode(array_map($cells, $notes['tables']), JSON_UNESCAPED_UNICODE));
// A table in which no line fills every column (marks of the versions it fits): its columns from all of its lines.
$marks = $read(PdfTableFixtures::pdf([PdfTableFixtures::table([20, 45, 120, 140, 160], 30, [[null, null, 'A', 'B', 'C'], ['Code', 'Bezeichnung'], ['Z-10', 'Wandkonsole', 'x'],
	['Z-11', 'Schwingungsdämpfer', null, 'x', 'x'], ['Z-12', 'Fernbedienung', 'x', 'x'], ['Z-13', 'Frostschutzheizung', null, null, 'x']])]));
check($marks['status'] === 'ok' && count($marks['tables']) === 1 && $titles($marks['tables'][0]) === ['Code', 'Bezeichnung', 'A', 'B', 'C']
	&& array_map(static fn($row) => array_column($row['cells'], 'column'), $marks['tables'][0]['rows']) === [[0, 1, 2], [0, 1, 3, 4], [0, 1, 2, 3], [0, 1, 4]],
	'A table in which no line fills every column is read: ' . json_encode([$marks['status'], array_map($titles, $marks['tables']), array_map($cells, $marks['tables'])], JSON_UNESCAPED_UNICODE));
$tangled = $read(PdfTableFixtures::pdf([array_merge([[20, 30, 'Kennwert'], [45, 30, 'Angabe'], [25, 37, 'Ein längerer Eintrag quer'], [80, 37, 'Wert']],
	PdfTableFixtures::table([20, 70], 60, [['Modell', 'Leistung'], ['MX-10', '10,2']]))]));
check($tangled['status'] === 'partial' && $tangled['pages'][0]['state'] === 'unclear' && array_map($titles, $tangled['tables']) === [['Modell', 'Leistung']],
	'Lines without clear columns make the page unclear and the document partial; the clear table is read: ' . json_encode([$tangled['status'], $tangled['pages']]));
// The labels of a drawing just above a table, in more cells than its rows and between their values: the columns come from
// the rows, so every value keeps its column (before, the widest line set the columns and every second value had none).
$drawing = $read(PdfTableFixtures::pdf([array_merge([[22, 22, 'A'], [45, 22, 'B'], [58, 22, 'C'], [85, 22, 'D'], [92, 22, 'E'], [115, 22, 'F'], [122, 22, 'G'], [145, 22, 'H']],
	PdfTableFixtures::table([20, 70, 100, 130], 30, [['Modell', 'Leistung', 'Strom', 'Gewicht'], ['MX-10', '10,2', '3,1', '51'], ['MX-12', '12,4', '3,9', '58'], ['MX-14', '14,1', '4,6', '64']]))]));
$rowsOf = static fn(array $table): array => array_values(array_filter($cells($table), static fn($row) => str_starts_with($row[0][1], 'MX-')));
check($drawing['status'] === 'ok' && count($drawing['tables']) === 1 && count($drawing['tables'][0]['columns']) === 4
	&& $rowsOf($drawing['tables'][0]) === [[[0, 'MX-10', 'ok'], [1, '10,2', 'ok'], [2, '3,1', 'ok'], [3, '51', 'ok']], [[0, 'MX-12', 'ok'], [1, '12,4', 'ok'], [2, '3,9', 'ok'], [3, '58', 'ok']],
		[[0, 'MX-14', 'ok'], [1, '14,1', 'ok'], [2, '4,6', 'ok'], [3, '64', 'ok']]],
	'Drawing labels above a table set no columns: ' . json_encode([$drawing['status'], array_map($titles, $drawing['tables']), array_map($cells, $drawing['tables'])], JSON_UNESCAPED_UNICODE));

// --- Values above each other -------------------------------------------------------------------------------------------------
// Two values beside one name, one above the other (a variant above the normal value), in one line or in lines that overlap
// without a name of their own: unclear, never joined into one value. Tight rows with a name each stay rows.
$stacked = $read(PdfTableFixtures::pdf([array_merge(PdfTableFixtures::table([20, 70, 100], 30, [['Größe', 'MX-10', 'MX-12'], ['Leistung', '10,2', '12,4']]),
	[[20, 45, 'Schallleistung'], [70, 43.6, '58*'], [70.4, 46.4, '55'], [100, 43.6, '60*'], [100.4, 46.4, '57']],
	[[70, 53.2, '48 std'], [100, 53.2, '50 std'], [20, 56, 'Schalldruck'], [70, 56, '46 SL'], [100, 56, '47 SL'], [70, 58.8, '44 SSL'], [100, 58.8, '45 SSL']],
	PdfTableFixtures::table([20, 70, 100], 64, [['Gewicht', '95', '98'], ['Höhe', '1200', '1250'], ['Breite', '800', '850']], 2.8))]));
check(count($stacked['tables']) === 1 && $cells($stacked['tables'][0]) === [[[0, 'Leistung', 'ok'], [1, '10,2', 'ok'], [2, '12,4', 'ok']],
	[[0, 'Schallleistung', 'ok'], [1, '58* 55', 'unclear'], [2, '60* 57', 'unclear']], [[1, '48 std', 'unclear'], [2, '50 std', 'unclear']],
	[[0, 'Schalldruck', 'ok'], [1, '46 SL', 'unclear'], [2, '47 SL', 'unclear']], [[1, '44 SSL', 'unclear'], [2, '45 SSL', 'unclear']],
	[[0, 'Gewicht', 'ok'], [1, '95', 'ok'], [2, '98', 'ok']], [[0, 'Höhe', 'ok'], [1, '1200', 'ok'], [2, '1250', 'ok']], [[0, 'Breite', 'ok'], [1, '800', 'ok'], [2, '850', 'ok']]],
	'Values above each other are unclear in their column, in one line and in overlapping lines: ' . json_encode($cells($stacked['tables'][0] ?? ['rows' => []]), JSON_UNESCAPED_UNICODE));
check(array_column($stacked['tables'][0]['rows'][1]['cells'], 'id') === ['t1.r2.c0', 't1.r2.c1', 't1.r2.c2'] && $stacked['tables'][0]['rows'][1]['cells'][1]['box'][3] - $stacked['tables'][0]['rows'][1]['cells'][1]['box'][1] > 15,
	'An unclear value keeps its column and the box of both values');

// A section title above the header, a dotted number and a text ("3.2 | Verdichter"), and a head over two lines that overlap
// (HWA1): the title is the first row of the body, the head names the columns. A dotted number below the header stays a row.
$titled = $read(PdfTableFixtures::pdf([array_merge([[20, 30, '3.2'], [45, 30, 'Verdichtergruppe']], [[82, 37, 'Mod. Serie-'], [160, 37, 'Kosten']],
	PdfTableFixtures::table([20, 45, 82, 105, 145, 160], 38.6, [['Pos.', 'Code', 'A/B', 'Beschreibung', 'Menge', 'Ersatz'], ['1', 'AB-0013', '0140', 'Verdichter Scroll', '1', '3.173'],
	['2', 'AB-0014', '0147', 'Verdichter Scroll', '1', '3.395']]))]));
check($titled['status'] === 'ok' && count($titled['tables']) === 1 && $titles($titled['tables'][0]) === ['Pos.', 'Code', 'Mod. Serie- A/B', 'Beschreibung', 'Menge', 'Kosten Ersatz']
	&& $texts($titled['tables'][0]) === [['3.2', 'Verdichtergruppe'], ['1', 'AB-0013', '0140', 'Verdichter Scroll', '1', '3.173'], ['2', 'AB-0014', '0147', 'Verdichter Scroll', '1', '3.395']],
	'A section title above a head over two lines: ' . json_encode([$titled['status'], array_map($titles, $titled['tables']), array_map($texts, $titled['tables'])], JSON_UNESCAPED_UNICODE));
$below = $read(PdfTableFixtures::pdf([PdfTableFixtures::table([20, 45, 105], 30, [['Pos.', 'Code', 'Beschreibung'], ['1.1', 'Verdichtergruppe'], ['1', 'AB-0013', 'Verdichter Scroll']])]));
check($titles($below['tables'][0]) === ['Pos.', 'Code', 'Beschreibung'] && $texts($below['tables'][0])[0] === ['1.1', 'Verdichtergruppe'], 'A section title below the header stays the first row: ' . json_encode(array_map($texts, $below['tables'])));
$numbered = $read(PdfTableFixtures::pdf([PdfTableFixtures::table([20, 45, 105], 30, [['1.1', 'Verdichter'], ['1.2', 'Lüfter'], ['1.3', 'Pumpe']])]));
check($titles($numbered['tables'][0]) === ['', ''] && count($numbered['tables'][0]['rows']) === 3, 'Numbered rows without a head are no section titles: ' . json_encode(array_map($titles, $numbered['tables'])));
// Sizes as columns (HWA1 matrix): the head over the sizes ("Größe / Menge") and a last head line with the labels of the other
// columns and the sizes themselves; a first row of data whose name has no digit under a head stays data.
$matrix = $read(PdfTableFixtures::pdf([array_merge([[20, 20, 'Ersatzteile der Baureihe nach Baugröße und Menge.']], PdfTableFixtures::table([20, 60, 110, 130, 150], 30, [[null, null, 'Größe', 'Größe', 'Größe'],
	[null, null, 'Menge', 'Menge', 'Menge'], ['Code', 'Beschreibung', '1020', '1030', '1040'], ['AB-0001', 'Lüfter', '2', '2', '3'], ['AB-0002', 'Pumpe', '1', '1', '1']]))]));
check(count($matrix['tables']) === 1 && $titles($matrix['tables'][0]) === ['Code', 'Beschreibung', 'Größe Menge 1020', 'Größe Menge 1030', 'Größe Menge 1040'] && count($matrix['tables'][0]['rows']) === 2,
	'The last head line names the other columns and the sizes: ' . json_encode([array_map($titles, $matrix['tables']), array_map($texts, $matrix['tables'])], JSON_UNESCAPED_UNICODE));
$named = $read(PdfTableFixtures::pdf([PdfTableFixtures::table([20, 70], 30, [['Modell', 'Leistung'], ['Basis', '10,2'], ['Komfort', '12,4']])]));
check($titles($named['tables'][0]) === ['Modell', 'Leistung'] && $texts($named['tables'][0]) === [['Basis', '10,2'], ['Komfort', '12,4']], 'A name without a digit under a head is data: ' . json_encode(array_map($texts, $named['tables'])));

// A head and one row each with a cell more than the rows, in other places (a description split by a wide gap), and a
// section title across columns (HWA1 HP.04 page 4): the columns of the most frequent lines, not an unclear page.
$split = $read(PdfTableFixtures::pdf([array_merge([[15, 20, 'Ersatzteile des Bausatzes für leise Lüfter der Baureihe.']],
	PdfTableFixtures::table([15, 30, 70, 85, 160, 175], 40, [['Pos.', 'Code', 'Rev.', 'Beschreibung', 'Menge', 'Preis']]), [[15, 47, '1.5.1'], [28, 47, 'Bausatz Schalldämmung für den Lüfter 800 (leise Ausführung)']],
	PdfTableFixtures::table([15, 30, 85, 160, 175], 54, [['1', 'AB-0024', 'Lüfter d=800 mm', '1', '750'], ['2', 'AB-0023', 'Träger Lüfter d=800 mm', '1', '178'], ['3', 'AB-0021', 'Lüfter 800 mm 1,85 kW', '1', '2.278']]),
	[[15, 75, '4'], [30, 75, 'AB-0079'], [85, 75, 'Düse'], [100, 75, 'd.910mm'], [160, 75, '1'], [175, 75, '278']])]));
check($split['status'] === 'ok' && count($split['tables']) === 1 && $titles($split['tables'][0]) === ['Pos.', 'Code', 'Beschreibung', 'Menge', 'Preis']
	&& end($split['tables'][0]['rows'])['cells'][2]['text'] === 'Düse d.910mm' && count($split['tables'][0]['rows']) === 5,
	'Columns of the most frequent lines when the widest do not line up: ' . json_encode([$split['status'], array_map($titles, $split['tables']), array_map($texts, $split['tables'])], JSON_UNESCAPED_UNICODE));
// Texts over several lines centred on their row, in columns the row leaves empty, and a row whose cells stand a little
// apart in height (HWA1 HP.04 pages 6, 11, 12): each is one row, the lines of a cell joined in their order.
$apart = $read(PdfTableFixtures::pdf([array_merge([[15, 20, 'Ersatzteile des Kältekreises mit Angabe der Baugrößen.']],
	PdfTableFixtures::table([15, 30, 70, 85, 160, 175], 40, [['Pos.', 'Code', 'Mod.', 'Beschreibung', 'Menge', 'Preis'], ['16', 'BE-0002', '0140', 'Spule 3.2', '1', '60']]),
	[[70, 52.2, '0147,0260'], [15, 54, '16'], [30, 54, 'BE-0004'], [85, 54, 'Spule 4.0-6.5'], [160, 54, '1'], [175, 54, '131'], [72, 55.8, '0285']],
	[[30, 62, 'CM-0042'], [70, 62, '0140;0147'], [160, 62, '1'], [175, 62, '60'], [15, 63.8, '3'], [85, 63.8, 'Trennschalter 4 polig 40A']],
	[[85, 70.2, 'Batterie Lamellen'], [30, 72, 'SC-0358'], [70, 72, '0285'], [160, 72, '2'], [175, 72, '45'], [15, 73.8, '-'], [85, 73.8, 'Silberbeschichtung']],
	PdfTableFixtures::table([15, 30, 70, 85, 160, 175], 82, [['17', 'EV-0044', '0140', 'Magnetventil', '1', '60']]))]));
check(count($apart['tables']) === 1 && $texts($apart['tables'][0]) === [['16', 'BE-0002', '0140', 'Spule 3.2', '1', '60'], ['16', 'BE-0004', '0147,0260 0285', 'Spule 4.0-6.5', '1', '131'],
	['3', 'CM-0042', '0140;0147', 'Trennschalter 4 polig 40A', '1', '60'], ['-', 'SC-0358', '0285', 'Batterie Lamellen Silberbeschichtung', '2', '45'], ['17', 'EV-0044', '0140', 'Magnetventil', '1', '60']]
	&& !array_filter(array_merge(...array_column($apart['tables'][0]['rows'], 'cells')), static fn(array $cell): bool => $cell['state'] !== 'ok'),
	'Lines of a row set apart in height are one row: ' . json_encode(array_map($texts, $apart['tables']), JSON_UNESCAPED_UNICODE));

// --- Page breaks ------------------------------------------------------------------------------------------------------------
$head = [['Modell', 'Leistung', 'Gewicht']];
$first = PdfTableFixtures::table([20, 70, 120], 30, array_merge($head, [['MX-10', '10,2', '95'], ['MX-12', '12,4', '98']]));
$repeated = $read(PdfTableFixtures::pdf([$first, PdfTableFixtures::table([20, 70, 120], 30, array_merge($head, [['MX-14', '14,1', '102']]))]));
check(count($repeated['tables']) === 1 && $repeated['tables'][0]['pages'] === [1, 2] && $repeated['tables'][0]['continued'] && count($repeated['tables'][0]['rows']) === 3
	&& $repeated['tables'][0]['rows'][2]['page'] === 2 && $repeated['tables'][0]['rows'][2]['cells'][0]['page'] === 2, 'A table goes on over the page break with its header repeated: ' . json_encode(array_map(static fn($t) => $t['pages'], $repeated['tables'])));
$bare = $read(PdfTableFixtures::pdf([$first, PdfTableFixtures::table([20, 70, 120], 30, [['MX-14', '14,1', '102'], ['MX-16', '16,0', '110']])]));
check(count($bare['tables']) === 1 && $bare['tables'][0]['pages'] === [1, 2] && count($bare['tables'][0]['rows']) === 4 && $titles($bare['tables'][0]) === ['Modell', 'Leistung', 'Gewicht'], 'and without its header');
$other = $read(PdfTableFixtures::pdf([$first, PdfTableFixtures::table([20, 100], 30, [['Teil', 'Preis'], ['Z-1', '45,00'], ['Z-2', '12,50']])]));
check(count($other['tables']) === 2 && $other['tables'][1]['pages'] === [2] && !$other['tables'][1]['continued'], 'A table with other columns on the next page is a table of its own');

// The heading of a row (decision 14, form C): the nearest section title above it in its table, a dotted number and a
// text, carried over a page break into the continued table until the next title; a title row has none, a new table starts
// without one.
$sectioned = [['Pos.', 'Code', 'Beschreibung'], ['1.1', 'Lüftergruppe'], ['1', 'AB-0024', 'Lüfter'], ['1.1.1', 'Lüfter 800 (Mod. 0140-0147)'], ['2', 'AB-0025', 'Träger']];
$headings = $read(PdfTableFixtures::pdf([PdfTableFixtures::table([20, 45, 105], 30, $sectioned), PdfTableFixtures::table([20, 45, 105], 30, [['3', 'AB-0026', 'Düse'], ['1.2', 'Pumpengruppe'], ['4', 'AB-0030', 'Pumpe']]),
	array_merge([[20, 20, 'Zubehör der Baureihe mit eigener Tabelle und anderen Spalten.']], PdfTableFixtures::table([20, 100], 40, [['Teil', 'Preis'], ['Z-1', '45,00']]))]));
$headingOf = static fn(array $table): array => array_map(static fn(array $row) => $row['heading'] ?? null, $table['rows']);
check(count($headings['tables']) === 2 && $headings['tables'][0]['pages'] === [1, 2] && $headingOf($headings['tables'][0]) === [null, ['text' => '1.1 Lüftergruppe', 'page' => 1], null,
	['text' => '1.1.1 Lüfter 800 (Mod. 0140-0147)', 'page' => 1], ['text' => '1.1.1 Lüfter 800 (Mod. 0140-0147)', 'page' => 1], null, ['text' => '1.2 Pumpengruppe', 'page' => 2]] && $headingOf($headings['tables'][1]) === [null],
	'Each row names the section title above it: ' . json_encode(array_map($headingOf, $headings['tables']), JSON_UNESCAPED_UNICODE));

// --- Pages without text, scans ----------------------------------------------------------------------------------------------
$scan = $read(PdfTableFixtures::scan());
check($scan['status'] === 'scan' && $scan['tables'] === [] && $scan['pages'][0]['state'] === 'ocr', 'A scan needs OCR and is not read: ' . json_encode($scan['status']));
$mixed = $read(PdfTableFixtures::pdf([$first, []]));
check($mixed['status'] === 'partial' && array_column($mixed['pages'], 'state') === ['ok', 'ocr'] && count($mixed['tables']) === 1, 'A page without text in a document is named');

// --- Refused files ----------------------------------------------------------------------------------------------------------
$plain = $simple();
check(DEEC_Pdf_Tables::read($plain, hash('sha256', $plain . 'x'))['status'] === 'failed', 'Bytes that are not those of the version are not read');
check($read('Kein PDF')['status'] === 'defect' && $read("%PDF-1.4\n" . str_repeat('kaputt ', 50))['status'] === 'defect' && $read(substr($plain, 0, (int)(strlen($plain) / 2)))['status'] === 'defect', 'Not a PDF, a defect and a truncated PDF');
check($read(PdfTableFixtures::pdf([$first], false, 'geheim'))['status'] === 'protected', 'A PDF with a password');
$large = '%PDF-1.4' . str_repeat(' ', DEEC_Pdf_Tables::SIZE);
check($read($large)['status'] === 'limit', 'Too large a file');
$marked = $read(PdfTableFixtures::pdf([$first], false, null, '<script>alert(1)</script> & "Titel"'));
check($marked['status'] === 'ok' && !str_contains(json_encode($marked), 'script') && !str_contains(json_encode($marked), 'Titel'), 'Metadata in the head are never read');

// --- Control characters in the text of a font ---------------------------------------------------------------------------------
$lines = static fn(string $model): string => implode(' ', array_map(static fn($text) => "BT /F1 10 Tf {$text[0]} {$text[1]} Td ({$text[2]}) Tj ET",
	[[50, 700, 'Modell'], [200, 700, 'Leistung'], [50, 680, $model], [200, 680, '10,2'], [50, 660, 'MX-12'], [200, 660, '12,4']]));
$bell = $read(PdfTableFixtures::raw($lines("MX\x07-10")));
$clean = $read(PdfTableFixtures::raw($lines('MX-10')));
check($bell['status'] === 'ok' && count($bell['tables']) === 1 && $bell['tables'] === $clean['tables'] && $bell['pages'] === $clean['pages'] && $cells($bell['tables'][0])[0][0] === [0, 'MX-10', 'ok'],
	'A control character the reader writes into a word is dropped, not a defect of the document: ' . json_encode([$bell['status'], $bell['tables'] === $clean['tables']]));

// --- Limits -------------------------------------------------------------------------------------------------------------------
$many = $read(PdfTableFixtures::pdf(array_fill(0, DEEC_Pdf_Tables::PAGES + 1, [[20, 20, 'Seite mit genug lesbarem Text für die Prüfung der Seitengrenze.']])));
check($many['status'] === 'partial' && $many['more'] && count($many['pages']) === DEEC_Pdf_Tables::PAGES, 'At most PAGES pages; more is named: ' . json_encode([$many['status'], count($many['pages'])]));
$words = $read(PdfTableFixtures::pdf([array_map(static fn($line) => [10, 5 + $line * 2.9, implode(' ', array_fill(0, 210, 'w')), 4], range(0, 99))]));
check($words['status'] === 'limit', 'Too many words on a page: ' . $words['status']);

// --- Reader settings (child processes with their own configs/mail.ini) -----------------------------------------------------------
$base = sys_get_temp_dir() . '/dewawi-pdf-tables-' . bin2hex(random_bytes(6));
mkdir($base . '/configs', 0700, true);
$fake = $base . '/reader';
// Removed also when a check fails, which ends the script.
register_shutdown_function(static function () use ($base, $fake): void {
	foreach ([$base . '/configs/mail.ini', $fake] as $file) if (is_file($file)) unlink($file);
	@rmdir($base . '/configs');
	@rmdir($base);
});
$peak = 0;
$status = static function (string $setting, ?string $script = null) use ($base, $fake, &$peak): string {
	file_put_contents($base . '/configs/mail.ini', "[documents]\npdftotext = $setting\n");
	if ($script !== null) { file_put_contents($fake, $script); chmod($fake, 0700); }
	$output = json_decode((string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --child ' . escapeshellarg($base) . ' 2>/dev/null'), true);
	$peak = (int)($output['peak'] ?? 0);
	return (string)($output['status'] ?? 'none');
};
// A reader that gives every page of its range as lines of words, $columns cells of $words words each.
$pages = static fn(int $lines, int $columns, int $words): string => '#!' . PHP_BINARY . "\n<?php\n" . '$range = [$argv[array_search("-f", $argv) + 1], $argv[array_search("-l", $argv) + 1]];'
	. "\necho '<html><head><title>x</title></head><body><doc>';\n"
	. 'for ($page = $range[0]; $page <= $range[1]; $page++) { echo \'<page width="600" height="900">\';'
	. " for (\$line = 0; \$line < $lines; \$line++) for (\$column = 0; \$column < $columns; \$column++) for (\$word = 0; \$word < $words; \$word++) {"
	. ' $x = $column * ' . ($words + 6) . ' + $word; $y = $line * 3;'
	. ' echo "<word xMin=\"$x\" yMin=\"$y\" xMax=\"" . ($x + 1) . "\" yMax=\"" . ($y + 2) . "\">w</word>"; }'
	. " echo '</page>'; }\necho '</doc></body></html>';\n";
$memory = 128 * 1048576;
check($status($fake, $pages(100, 1, 90)) === 'limit' && $peak > 0 && $peak < $memory, 'Many words on every page, each page under its limits: limit for the document with bounded memory: ' . $peak);
check($status($fake, $pages(100, 40, 1)) === 'limit' && $peak > 0 && $peak < $memory, 'Many table cells on every page: limit with bounded memory: ' . $peak);
check($status('off') === 'unavailable', 'The operator switch of mail.ini turns the reader off for the tables, too');
check($status($fake, "#!/bin/sh\nexec head -c 5000000 /dev/zero\n") === 'limit', 'Too much output of the reader');
$started = microtime(true);
check($status($fake, "#!/bin/sh\nexec sleep 30\n") === 'limit' && microtime(true) - $started < 20, 'A reader that takes too long is stopped');
check($status($fake, "#!/bin/sh\necho '<html><body><doc><page width=\"1\" height=\"1\"><word xMin=\"a\">x</word>'\n") === 'defect', 'Output that is not the expected XML is a defect');
// Every control character XML does not allow, before each of 30 words; a byte that is no UTF-8 stays a defect.
$controls = '#!' . PHP_BINARY . "\n<?php\n" . '$control = implode("", array_map("chr", array_merge(range(0, 8), [11, 12], range(14, 31))));'
	. "\necho '<html><body><doc><page width=\"600\" height=\"900\">';\n"
	. 'for ($word = 0; $word < 30; $word++) echo "<word xMin=\"" . ($word * 20) . "\" yMin=\"10\" xMax=\"" . ($word * 20 + 15) . "\" yMax=\"20\">{$control}Wort%s</word>";'
	. "\necho '</page></doc></body></html>';\n";
check($status($fake, sprintf($controls, '')) === 'ok', 'Control characters of every kind in the words of the reader');
check($status($fake, sprintf($controls, '\\xC3')) === 'defect', 'A byte that is not UTF-8 is still a defect');
// A month name the pattern of validity folds but the months do not know (long s, SEC): the page is read, without a date.
$folded = '#!' . PHP_BINARY . "\n<?php\necho '<html><body><doc><page width=\"600\" height=\"900\">';\n"
	. 'foreach ([["Preisliste", "gültig", "ab", "1.", "\u{17F}eptember", "2026"], ["Prices", "valid", "from", "\u{17F}eptember", "1,", "2026"]] as $line => $words) foreach ($words as $word => $text)'
	. ' echo "<word xMin=\"" . ($word * 60) . "\" yMin=\"" . (10 + 30 * $line) . "\" xMax=\"" . ($word * 60 + 50) . "\" yMax=\"" . (20 + 30 * $line) . "\">$text</word>";'
	. "\necho '</page></doc></body></html>';\n";
check($status($fake, $folded) === 'ok', 'A month name with a long s is no date and does not end the reading');

// --- Dates of validity (B1) ----------------------------------------------------------------------------------------------------
// A date directly after a word that states the validity, in the languages of manufacturer documents, kept per page; a page
// names each date once and more than five not at all. A US-ambiguous day/month after an English word, a month without day,
// an impossible date and a date without such a word are no dates; the tables stay as they are.
$dates = static function (string ...$lines) use ($read): array {
	$texts = PdfTableFixtures::table([20, 70, 120], 120, [['Modell', 'Leistung'], ['MX-10', '10,2'], ['MX-12', '12,4']]);
	foreach ($lines as $index => $line) $texts[] = [20, 20 + 8 * $index, $line];
	$result = $read(PdfTableFixtures::pdf([$texts]));
	return [$result['pages'][0]['dates'] ?? null, count($result['tables']), $result['status']];
};
check($dates('Preisliste gültig ab 01.04.2026') === [['2026-04-01'], 1, 'ok'], 'One date of validity: ' . json_encode($dates('Preisliste gültig ab 01.04.2026')));
check($dates('Listino prezzi valido dal 1° luglio 2026')[0] === ['2026-07-01'] && $dates('Prices valid from July 1, 2026')[0] === ['2026-07-01'] && $dates('Tarif en vigueur au 1er juillet 2026')[0] === ['2026-07-01']
	&& $dates('Stand: 2026-07-01')[0] === ['2026-07-01'] && $dates('Prijslijst geldig vanaf 1 juli 2026')[0] === ['2026-07-01'] && $dates('Tarifa válida desde el 1 de julio de 2026')[0] === ['2026-07-01'],
	'The same date in several languages and forms');
check($dates('Gültig ab 01.04.2026', 'Preisstand 1. Juli 2026', 'gültig ab 01.04.2026')[0] === ['2026-04-01', '2026-07-01'], 'Two dates on a page, each once');
check($dates('Datum 01.04.2026')[0] === null && $dates('Lagerstand 01.04.2026')[0] === null, 'A date without a word of validity, or after a word that only ends like one');
check($dates('valid from 04/05/2026')[0] === null && $dates('valid from 13/05/2026')[0] === ['2026-05-13'] && $dates('valid from 05/05/2026')[0] === ['2026-05-05'] && $dates('valido dal 04/05/2026')[0] === ['2026-05-04'],
	'Day and month after an English word only when they cannot be the other way round');
check($dates('Stand 04/2026')[0] === null && $dates('gültig ab 31.02.2026')[0] === null, 'A month without day and an impossible date are no dates');
check($dates(...array_map(static fn(int $day): string => sprintf('gültig ab %02d.04.2026', $day), range(1, 6)))[0] === null && count($dates(...array_map(static fn(int $day): string => sprintf('gültig ab %02d.04.2026', $day), range(1, 5)))[0]) === 5,
	'More than five dates on a page state no validity');
$rowDated = $read(PdfTableFixtures::pdf([PdfTableFixtures::table([20, 70, 120], 30, [['Liste', 'Hinweis', 'Datum'], ['Preise', 'gültig ab', '01.04.2026'], ['Rabatte', 'keine', '-']])]));
check(($rowDated['pages'][0]['dates'] ?? null) === ['2026-04-01'] && count($rowDated['tables']) === 1, 'A word and date in the line of a table row: ' . json_encode($rowDated['pages']));

echo "PASS: {$checks} PDF table checks\n";
