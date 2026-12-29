<?php

// Synthetic documents of an invented second manufacturer (Synth-C) for the manufacturer document flow, laid out on purpose
// unlike the first pilot: models as columns with the rating point in the row label, units in the heads, decimal points in
// the data sheet and decimal commas with a space as thousands sign in the dimension list, the item number in the last
// column, tables over two pages with the head repeated, prices first with an apostrophe as thousands sign, and a second
// price list as Excel workbook. Invented data only. With --out=DIR it writes the files and expected.json (the values the
// flow must store); it checks the tables of every PDF (DEEC_Pdf_Tables). No database, no network. The flow through the
// pages is source-second-maker-http.py.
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
$text = static fn(string $s, float $x, float $y, float $size = 9): array => [$x, $y, $s, $size];
$titles = static fn(array $table): array => array_column($table['columns'], 'title');
$rows = static fn(array $table): array => array_map(static function (array $row): array {
	$cells = [];
	foreach ($row['cells'] as $cell) $cell['state'] === 'ok' ? $cells[$cell['column']] = $cell['text'] : $cells['u'][] = $cell['text'];
	return $cells;
}, $table['rows']);
// An EAN-13 in the range 200–299 for internal numbering, never a real product's.
$ean = static function (string $twelve): string {
	$sum = 0;
	foreach (str_split($twelve) as $index => $digit) $sum += (int)$digit * ($index % 2 ? 3 : 1);
	return $twelve . ((10 - $sum % 10) % 10);
};

$models = ['C-08.2', 'C-12.2', 'C-16.4', 'C-20.4', 'C-25.4'];
$cooling7 = ['8.4', '12.1', '16.3', '20.2', '25.0'];
$cooling18 = ['10.9', '15.6', '21.0', '26.1', '32.4'];
$sound = ['62', '64', '66', '68', '70'];
$charge = ['2.10', '2.85', '3.40', '4.60', '5.25'];
$height = ['1 245', '1 245', '1 410', '1 410', '1 690'];
$width = ['1 100', '1 100', '1 350', '1 350', '1 600'];
$depth = ['450', '450', '520', '520', '610'];
$weight = ['182,5', '204,0', '251,5', '288,0', '342,5'];
$names = ['Kaltwassersatz C-08.2 luftgekühlt', 'Kaltwassersatz C-12.2 luftgekühlt', 'Kaltwassersatz C-16.4 luftgekühlt', 'Kaltwassersatz C-20.4 luftgekühlt', 'Kaltwassersatz C-25.4 luftgekühlt'];
$eans = array_map(static fn(int $n) => $ean('2009900' . str_pad((string)(10000 + $n * 7), 5, '0', STR_PAD_LEFT)), range(1, 5));
$prices = ["8'450.00", "10'980.00", "13'720.00", "16'350.00", "19'900.00"];
$accessories = [['C-ZB 01', 'Schwingungsdämpfer-Set', '245.50'], ['C-ZB 02', 'Pufferspeicher 200 l', "1'180.00"]];
$excel = [8690.0, 11250.0, 13990.0, 16700.0, 20350.0];
$levy = [12.5, 12.5, 18.0, 18.0, 24.0];

$files = [];
// 1. Data sheet: models as columns, one row per property, the rating point and the unit in the row label.
$labels = ['Kälteleistung (L35/W7) [kW]', 'Kälteleistung (L35/W18) [kW]', 'Schallleistungspegel [dB(A)]', 'Kältemittelfüllung R290 [kg]'];
$sheet = [array_merge(['Typ'], $models)];
foreach ([$cooling7, $cooling18, $sound, $charge] as $index => $values) $sheet[] = array_merge([$labels[$index]], $values);
$files['synth-c-datenblatt.pdf'] = PdfTableFixtures::pdf([array_merge([$text('Synth-C Kaltwassersätze – Technische Daten', 20, 15, 11)],
	PdfTableFixtures::table([20, 85, 108, 131, 154, 177], 30, $sheet), [$text('Leistungsdaten nach EN 14511, Werte gerundet.', 20, 270, 7)])], false, null, 'Synth-C Datenblatt');
// 2. Dimensions and weights: the item number last, units in the heads, three rows on page 1 and two on page 2.
$head = ['EAN', 'Höhe [mm]', 'Breite [mm]', 'Tiefe [mm]', 'Gewicht [kg]', 'Bezeichnung', 'Typ'];
$line = static fn(int $i) => [$eans[$i], $height[$i], $width[$i], $depth[$i], $weight[$i], 'Kaltwassersatz luftgekühlt', $models[$i]];
$columns = [15, 45, 65, 85, 105, 128, 180];
$page = static fn(int $number, array $lines) => array_merge([$text('Synth-C Abmessungen und Gewichte', 15, 15, 11)], PdfTableFixtures::table($columns, 30, array_merge([$head], $lines)), [$text("Seite $number/2", 15, 280, 7)]);
$files['synth-c-abmessungen.pdf'] = PdfTableFixtures::pdf([$page(1, array_map($line, [0, 1, 2])), $page(2, array_map($line, [3, 4]))], false, null, 'Synth-C Abmessungen');
// 3. Price list: the price first, an apostrophe as thousands sign, two pages with the head repeated, accessories without item.
$head = ['Preis € netto', 'Typ', 'Ausführung'];
$page = static fn(int $number, array $lines) => array_merge([$text('Synth-C Preisliste 2027/1', 20, 15, 11)], PdfTableFixtures::table([20, 55, 85], 30, array_merge([$head], $lines)), [$text("Seite $number/2 – alle Preise netto ab Werk", 20, 280, 7)]);
$lines = array_map(static fn(int $i) => [$prices[$i], $models[$i], $names[$i]], range(0, 4));
$files['synth-c-preisliste.pdf'] = PdfTableFixtures::pdf([$page(1, array_slice($lines, 0, 3)), $page(2, array_merge(array_slice($lines, 3), array_map(static fn(array $a) => [$a[2], $a[0], $a[1]], $accessories)))], false, null, 'Synth-C Preisliste 2027/1');

// The tables as read.
$read = static fn(string $pdf): array => DEEC_Pdf_Tables::read($pdf, hash('sha256', $pdf));
$sheetRead = $read($files['synth-c-datenblatt.pdf']);
check($sheetRead['status'] === 'ok' && count($sheetRead['tables']) === 1 && $titles($sheetRead['tables'][0]) === array_merge(['Typ'], $models), 'Data sheet: models as column heads: ' . json_encode(array_map($titles, $sheetRead['tables']), JSON_UNESCAPED_UNICODE));
check(array_column($rows($sheetRead['tables'][0]), 0) === $labels && array_values($rows($sheetRead['tables'][0])[0]) === array_merge([$labels[0]], $cooling7), 'Data sheet: one row per property: ' . json_encode($rows($sheetRead['tables'][0]), JSON_UNESCAPED_UNICODE));
$dimensions = $read($files['synth-c-abmessungen.pdf']);
check($dimensions['status'] === 'ok' && count($dimensions['tables']) === 1 && $dimensions['tables'][0]['pages'] === [1, 2], 'Dimensions: one table over two pages: ' . json_encode(array_map(static fn($t) => [$t['pages'], array_column($t['columns'], 'title')], $dimensions['tables']), JSON_UNESCAPED_UNICODE));
$dimensionRows = $rows($dimensions['tables'][0]);
check(array_column($dimensionRows, 6) === $models && array_column($dimensionRows, 1) === $height && array_column($dimensionRows, 4) === $weight && array_column($dimensionRows, 0) === $eans, 'Dimensions: five rows with spaces and commas kept: ' . json_encode($dimensionRows, JSON_UNESCAPED_UNICODE));
$priceRead = $read($files['synth-c-preisliste.pdf']);
check($priceRead['status'] === 'ok' && count($priceRead['tables']) === 1 && $priceRead['tables'][0]['pages'] === [1, 2] && $titles($priceRead['tables'][0]) === $head, 'Price list: one table over two pages: ' . json_encode(array_map($titles, $priceRead['tables']), JSON_UNESCAPED_UNICODE));
check(array_column($rows($priceRead['tables'][0]), 0) === array_merge($prices, ['245.50', "1'180.00"]) && array_column($rows($priceRead['tables'][0]), 1) === array_merge($models, ['C-ZB 01', 'C-ZB 02']), 'Price list: seven rows: ' . json_encode($rows($priceRead['tables'][0]), JSON_UNESCAPED_UNICODE));

// 4. Second price list as Excel: English heads, numbers as numbers, a recycling fee beside the price.
$book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
$sheet = $book->getActiveSheet();
$sheet->setTitle('Preisliste');
$sheet->fromArray(['Part no.', 'Description', 'List price', 'WEEE fee'], null, 'A1');
foreach ($models as $index => $model) $sheet->fromArray([$model, $names[$index], $excel[$index], $levy[$index]], null, 'A' . ($index + 2));
$path = tempnam(sys_get_temp_dir(), 'synth-c');
(new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
$files['synth-c-preisliste-2027-2.xlsx'] = file_get_contents($path);
unlink($path);

$expected = ['models' => $models, 'ean' => $eans, 'cooling_a35_w7' => $cooling7, 'cooling_a35_w18' => $cooling18, 'sound' => $sound, 'charge' => $charge,
	'height_mm' => $height, 'width_mm' => $width, 'depth_mm' => $depth, 'weight_kg' => $weight, 'pdf_prices' => $prices, 'accessories' => array_column($accessories, 0), 'excel_prices' => $excel, 'excel_levy' => $levy];
if ($out !== null) {
	if (!is_dir($out) && !mkdir($out, 0700, true)) { fwrite(STDERR, "FAIL: cannot create $out\n"); exit(1); }
	foreach ($files as $name => $bytes) file_put_contents("$out/$name", $bytes);
	file_put_contents("$out/expected.json", json_encode($expected, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
}
echo "PASS second maker fixtures ($checks checks)\n";
