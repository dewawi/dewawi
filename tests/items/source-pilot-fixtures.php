<?php

// Synthetic manufacturer documents for the source pilot, built with pdf-table-fixtures.php: two invented manufacturers
// (Synth-A, Synth-B), price lists and data sheets with wrong assignments, missing values, variants, conflicting prices and
// repeated files. Checks the tables of every fixture (DEEC_Pdf_Tables); with --out=DIR it also writes the PDFs, their
// tables (*.tables.json) and index.json with both SHA-256 for the later steps of the pilot. The bytes of a PDF differ with
// every build (date and file id), its tables do not: a test of the same file again uses a stored file. Synthetic data
// only; no database, no network.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
error_reporting(E_ALL);
$root = dirname(__DIR__, 2);
$out = null;
foreach (array_slice($argv, 1) as $arg) if (str_starts_with($arg, '--out=')) $out = substr($arg, 6);
define('BASE_PATH', $root);
set_include_path($root . '/library' . PATH_SEPARATOR . get_include_path());
require $root . '/vendor/autoload.php';
require_once 'Zend/Loader/Autoloader.php';
Zend_Loader_Autoloader::getInstance()->registerNamespace('DEEC_');
require __DIR__ . '/pdf-table-fixtures.php';
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { throw new ErrorException($message, 0, $severity, $file, $line); });

$checks = 0;
function check(bool $ok, string $message): void { global $checks; $checks++; if (!$ok) { fwrite(STDERR, "FAIL: $message\n"); exit(1); } }
$read = static fn(string $pdf): array => DEEC_Pdf_Tables::read($pdf, hash('sha256', $pdf));
$titles = static fn(array $table): array => array_column($table['columns'], 'title');
// Rows of a table as [column => text]; unclear cells under 'u'.
$rows = static fn(array $table): array => array_map(static function (array $row): array {
	$cells = [];
	foreach ($row['cells'] as $cell) $cell['state'] === 'ok' ? $cells[$cell['column']] = $cell['text'] : $cells['u'][] = $cell['text'];
	return $cells;
}, $table['rows']);
$text = static fn(string $s, float $x, float $y, float $size = 9): array => [$x, $y, $s, $size];

// --- Price lists of Synth-A: article number, description, net list price (header over two lines) --------------------------
$priceColumns = [20, 55, 150];
$priceHead = [['Artikel-Nr.', 'Bezeichnung', 'Listenpreis'], [null, null, 'netto EUR']];
$priceList = static function (string $title, array $pages) use ($priceColumns, $priceHead, $text): array {
	$out = [];
	foreach ($pages as $number => $lines) $out[] = array_merge([$text($title, 20, 15, 11)], PdfTableFixtures::table($priceColumns, 30, array_merge($priceHead, $lines)), [$text('Seite ' . ($number + 1) . ' von ' . count($pages) . ', alle Preise netto ohne Gewähr', 20, 280, 7)]);
	return $out;
};
$v1 = [
	[['SA-100', 'Verflüssigungssatz luftgekühlt', '1.250,00'], ['SA-100-E', 'Verflüssigungssatz mit E-Heizung', '1.390,00'], ['SA-110', 'Verflüssigungssatz luftgekühlt', '1.480,00'], ['SA-120', 'Verflüssigungssatz luftgekühlt', '1.720,00']],
	[['SA-130', 'Verflüssigungssatz luftgekühlt', '2.050,00'], ['SA-140', 'Verflüssigungssatz Tandem', '2.890,00'], ['Z-10', 'Wandkonsole', '45,00'], ['Z-11', 'Schwingungsdämpfer (4 Stück)', '12,50']],
];
$fixtures = [];
$fixtures['P1-pricelist-a-v1.pdf'] = PdfTableFixtures::pdf($priceList('Preisliste Synth-A 2027/1', $v1), false, null, 'Preisliste Synth-A 2027/1');
// The same content written in the reverse order and with another title: other bytes, the same tables (case 5b).
$fixtures['P3-pricelist-a-v1-reordered.pdf'] = PdfTableFixtures::pdf($priceList('Preisliste Synth-A 2027/1', $v1), true, null, 'Preisliste Synth-A 2027/1 (Druck)');
// The next version: SA-100 +16 % (deviation), SA-110 changed, SA-130 no longer listed, SA-160 new (case 5c, 4g).
$v2 = $v1;
$v2[0][0][2] = '1.450,00';
$v2[0][2][2] = '1.520,00';
$v2[1][0] = ['SA-160', 'Verflüssigungssatz luftgekühlt', '3.100,00'];
$fixtures['P2-pricelist-a-v2.pdf'] = PdfTableFixtures::pdf($priceList('Preisliste Synth-A 2027/2', $v2), false, null, 'Preisliste Synth-A 2027/2');
// Missing and refused prices (cases 2a, 2b, 4e): empty, dash, on request, "ab", negative, zero, foreign currency, scale.
$fixtures['P7-pricelist-a-gaps.pdf'] = PdfTableFixtures::pdf($priceList('Preisliste Synth-A 2027/1 Sonderliste', [[
	['SA-100', 'Verflüssigungssatz luftgekühlt', null], ['SA-100-E', 'Verflüssigungssatz mit E-Heizung', '–'], ['SA-110', 'Verflüssigungssatz luftgekühlt', 'auf Anfrage'],
	['SA-120', 'Verflüssigungssatz luftgekühlt', 'ab 1.690,00'], ['SA-130', 'Verflüssigungssatz luftgekühlt', '-120,00'], ['SA-140', 'Verflüssigungssatz Tandem', '0,00'],
	['Z-10', 'Wandkonsole', '49,00 USD'], ['Z-11', 'Schwingungsdämpfer (4 Stück)', '1–9: 12,50'],
]]));
// A page without text between two pages of the list (case 2d): the rows of page 2 are not read.
$scanned = $priceList('Preisliste Synth-A 2027/1', [$v1[0], [], $v1[1]]);
$scanned[1] = [];
$fixtures['P8-pricelist-a-scanpage.pdf'] = PdfTableFixtures::pdf($scanned);
// The same item twice: different prices (SA-110, case 4a) and the same price (SA-120, case 4b), the second time in an addendum.
$fixtures['P9-pricelist-a-duplicate.pdf'] = PdfTableFixtures::pdf($priceList('Preisliste Synth-A 2027/1 mit Nachtrag', [$v1[0], [['SA-110', 'Verflüssigungssatz luftgekühlt (Nachtrag)', '1.495,00'], ['SA-120', 'Verflüssigungssatz luftgekühlt (Nachtrag)', '1.720,00']]]));
// A gross list (case 4d): the header says so; the price kind is never read from it.
$gross = $priceList('Preisliste Synth-A 2027/1 Endkunden', [$v1[0]]);
foreach ($gross[0] as &$item) if ($item[2] === 'netto EUR') $item[2] = 'brutto inkl. 19 % MwSt.';
unset($item);
$fixtures['P10-pricelist-a-gross.pdf'] = PdfTableFixtures::pdf($gross);

// --- Synth-B: another manufacturer, one number shared with Synth-A (cases 1a, 1b) --------------------------------------------
$fixtures['P4-pricelist-b.pdf'] = PdfTableFixtures::pdf($priceList('Preisliste Synth-B 2027', [[['SB-200', 'Verdampfer Deckenmontage', '980,00'], ['SB-210', 'Verdampfer Deckenmontage', '1.140,00'], ['SA-100', 'Adapterplatte für SA-Geräte', '35,00']]]));
// Second format of Synth-B (E-7 rehearsal): price first, one header line, a price unit column.
$fixtures['P11-pricelist-b-format2.pdf'] = PdfTableFixtures::pdf([array_merge([$text('Synth-B Preise 2027', 20, 15, 11)], PdfTableFixtures::table([20, 50, 75, 110], 30, [
	['Preis EUR', 'PE', 'Typ', 'Beschreibung'], ['980,00', '1', 'SB-200', 'Verdampfer Deckenmontage'], ['1.140,00', '1', 'SB-210', 'Verdampfer Deckenmontage'], ['85,00', '10', 'SB-Z1', 'Befestigungsset'],
]))]);

// --- Data sheets of Synth-A ---------------------------------------------------------------------------------------------------
// Variants by suffix (3a), a missing value (2c), two variants in one cell (3b), a text over the columns (2e).
$fixtures['P5-datasheet-a.pdf'] = PdfTableFixtures::pdf([array_merge([$text('Technische Daten Baureihe SA', 20, 15, 11)], PdfTableFixtures::table([20, 60, 110, 160], 30, [
	['Modell', 'Kälteleistung', 'Leistungsaufnahme', 'Gewicht'], [null, 'kW (A35/W7)', 'kW', 'kg'],
	['SA-100', '10,2', '3,1', '95'], ['SA-100-E', '10,2', '3,3', '97'], ['SA-110', '11,8', null, '99'], ['SA-120 / SA-120-E', '13,5', '4,2', '104'],
]), PdfTableFixtures::table([20], 72, [['SA-130 Sonderausführung, Leistungsdaten auf Anfrage beim Hersteller']]))]);
// Models as columns, properties as rows (3c).
$fixtures['P6-datasheet-a-transposed.pdf'] = PdfTableFixtures::pdf([array_merge([$text('Technische Daten Baureihe SA (Übersicht)', 20, 15, 11)], PdfTableFixtures::table([20, 90, 125, 160], 30, [
	['Merkmal', 'SA-100', 'SA-110', 'SA-120'], ['Kälteleistung kW (A35/W7)', '10,2', '11,8', '13,5'], ['Leistungsaufnahme kW', '3,1', '3,6', '4,2'], ['Gewicht kg', '95', '99', '104'],
]))]);

// --- The PDF table layer of every fixture ---------------------------------------------------------------------------------
$results = [];
foreach ($fixtures as $name => $pdf) $results[$name] = $read($pdf);
// The fixtures and their tables for the later layers, written before the checks so a failing one can be looked at.
if ($out !== null) {
	if (!is_dir($out) && !mkdir($out, 0700, true)) { fwrite(STDERR, "FAIL: cannot create $out\n"); exit(1); }
	$index = [];
	foreach ($fixtures as $name => $pdf) {
		file_put_contents("$out/$name", $pdf);
		file_put_contents("$out/" . substr($name, 0, -4) . '.tables.json', json_encode($results[$name], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
		$index[$name] = ['sha256' => hash('sha256', $pdf), 'status' => $results[$name]['status'], 'tables' => count($results[$name]['tables']), 'result_sha256' => $results[$name]['sha256']];
	}
	file_put_contents("$out/index.json", json_encode($index, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
}
$priceTitles = ['Artikel-Nr.', 'Bezeichnung', 'Listenpreis netto EUR'];

$p1 = $results['P1-pricelist-a-v1.pdf'];
check($p1['status'] === 'ok' && count($p1['tables']) === 1 && $p1['tables'][0]['pages'] === [1, 2] && $titles($p1['tables'][0]) === $priceTitles, 'P1: one price table over two pages with the header repeated: ' . json_encode(array_map($titles, $p1['tables'])));
$p1rows = $rows($p1['tables'][0]);
check(count($p1rows) === 8 && $p1rows[0] === [0 => 'SA-100', 1 => 'Verflüssigungssatz luftgekühlt', 2 => '1.250,00'] && $p1rows[4][0] === 'SA-130' && $p1['tables'][0]['rows'][4]['page'] === 2, 'P1: eight rows, each with its page: ' . json_encode($p1rows));
check(!array_filter($p1['tables'][0]['rows'], static fn($row) => $row['page'] === 2 && $row['cells'][0]['text'] === 'Artikel-Nr.'), 'P1: the repeated header is no data row');

$p3 = $results['P3-pricelist-a-v1-reordered.pdf'];
check($fixtures['P3-pricelist-a-v1-reordered.pdf'] !== $fixtures['P1-pricelist-a-v1.pdf'] && $p3['sha256'] !== null && $p3['tables'] === $p1['tables'], 'P3: other bytes, the same tables as P1 (5b)');

$p2rows = $rows($results['P2-pricelist-a-v2.pdf']['tables'][0]);
check(array_column($p2rows, 2, 0) === ['SA-100' => '1.450,00', 'SA-100-E' => '1.390,00', 'SA-110' => '1.520,00', 'SA-120' => '1.720,00', 'SA-160' => '3.100,00', 'SA-140' => '2.890,00', 'Z-10' => '45,00', 'Z-11' => '12,50'], 'P2: the next version: ' . json_encode($p2rows));

$p7rows = $rows($results['P7-pricelist-a-gaps.pdf']['tables'][0]);
check(count($p7rows) === 8 && !isset($p7rows[0][2]) && array_column(array_slice($p7rows, 1), 2) === ['–', 'auf Anfrage', 'ab 1.690,00', '-120,00', '0,00', '49,00 USD', '1–9: 12,50'], 'P7: an empty cell stays empty, other price texts come as text, never as a number: ' . json_encode($p7rows));

$p8 = $results['P8-pricelist-a-scanpage.pdf'];
check($p8['status'] === 'partial' && array_column($p8['pages'], 'state') === ['ok', 'ocr', 'ok'], 'P8: the page without text is named: ' . json_encode($p8['pages']));
check(!array_filter(array_merge(...array_map(static fn($t) => $t['rows'], $p8['tables'])), static fn($row) => $row['page'] === 2), 'P8: no row comes from page 2');
check(count(array_merge(...array_map($rows, $p8['tables']))) === 8, 'P8: the rows of pages 1 and 3 are read: ' . json_encode(array_map(static fn($t) => $t['pages'], $p8['tables'])));

$p9 = $results['P9-pricelist-a-duplicate.pdf'];
check(count($p9['tables']) === 1 && array_column($rows($p9['tables'][0]), 2) === ['1.250,00', '1.390,00', '1.480,00', '1.720,00', '1.495,00', '1.720,00'], 'P9: both rows of SA-110 and SA-120 are delivered, nothing is merged: ' . json_encode($rows($p9['tables'][0] ?? ['rows' => []])));

$p10 = $results['P10-pricelist-a-gross.pdf'];
check($titles($p10['tables'][0]) === ['Artikel-Nr.', 'Bezeichnung', 'Listenpreis brutto inkl. 19 % MwSt.'], 'P10: the header text is delivered as it is: ' . json_encode($titles($p10['tables'][0])));

$p4rows = $rows($results['P4-pricelist-b.pdf']['tables'][0]);
check(array_column($p4rows, 0) === ['SB-200', 'SB-210', 'SA-100'], 'P4: the list of Synth-B with the shared number SA-100');

$p11 = $results['P11-pricelist-b-format2.pdf'];
check(count($p11['tables']) === 1 && $titles($p11['tables'][0]) === ['Preis EUR', 'PE', 'Typ', 'Beschreibung'] && array_column($rows($p11['tables'][0]), 1) === ['1', '1', '10'], 'P11: the second format with its own columns: ' . json_encode(array_map($titles, $p11['tables'])));

$p5 = $results['P5-datasheet-a.pdf'];
$p5rows = $rows($p5['tables'][0]);
check(count($p5['tables']) === 1 && $titles($p5['tables'][0]) === ['Modell', 'Kälteleistung kW (A35/W7)', 'Leistungsaufnahme kW', 'Gewicht kg'], 'P5: the data sheet with its units in the header: ' . json_encode(array_map($titles, $p5['tables'])));
check(array_column($p5rows, 0) === ['SA-100', 'SA-100-E', 'SA-110', 'SA-120 / SA-120-E'] && !isset($p5rows[2][2]) && $p5rows[2][3] === '99', 'P5: variants by row, the missing value stays empty, two variants stay one text: ' . json_encode($p5rows));
// The text over all columns is either outside the table or an unclear row: never a value of a column.
check(count($p5rows) === 4 || count($p5rows) === 5 && array_keys($p5rows[4]) === ['u'], 'P5: the text over the columns is no value: ' . json_encode($p5rows));

$p6 = $results['P6-datasheet-a-transposed.pdf'];
check(count($p6['tables']) === 1 && $titles($p6['tables'][0]) === ['Merkmal', 'SA-100', 'SA-110', 'SA-120'] && array_column($rows($p6['tables'][0]), 0) === ['Kälteleistung kW (A35/W7)', 'Leistungsaufnahme kW', 'Gewicht kg'], 'P6: models as columns come as the header: ' . json_encode(array_map($titles, $p6['tables'])));

// The same file gives the same result (5a).
foreach ($fixtures as $name => $pdf) check($read($pdf) === $results[$name], "$name: the same result again");

echo "PASS source pilot fixtures ($checks checks)\n";
