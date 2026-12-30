<?php

// Synthetic documents of an invented third manufacturer (Synth-F), laid out unlike the first pilot and Synth-C: a data
// sheet with section rows (the first right below the heads), a unit column and right-aligned numbers; a price list with
// section rows, descriptions over two lines and the euro sign after the price; and a spare-part list of one device, named
// only in its heading, with descriptions in two languages, one over two lines, one centred over three lines on its row, a
// quantity, a recommended mark and a note; a spare-part list of a series with a column naming the devices each part fits,
// and one with a column per device marking the parts (a device matrix). Invented data only. With --out=DIR it writes the files and expected.json; it
// checks the tables of every PDF (DEEC_Pdf_Tables). No database, no network.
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
// A text that ends at $right mm (Helvetica widths of digits, signs and letters, near enough for a right-aligned column).
$right = static function (string $s, float $right, float $y, float $size = 9): array {
	$width = 0;
	foreach (mb_str_split($s) as $sign) $width += match (true) { ctype_digit($sign) => 556, in_array($sign, [',', '.', ' '], true) => 278, $sign === '€' => 556, default => 600 };
	return [$right - $width / 1000 * $size * 0.3528, $y, $s, $size];
};
$titles = static fn(array $table): array => array_column($table['columns'], 'title');
$texts = static fn(array $table): array => array_map(static fn(array $row): array => array_column($row['cells'], 'text', 'column'), $table['rows']);
$read = static fn(string $pdf): array => DEEC_Pdf_Tables::read($pdf, hash('sha256', $pdf));

$models = ['F-H 06', 'F-H 09', 'F-H 12', 'F-H 16'];
$files = [];
// 1. Data sheet: models as columns, a unit column, sections with a title of their own, numbers aligned on the right.
$sheet = [
	['Heizen', null, null], ['Heizleistung A7/W35', 'kW', ['6,1', '8,9', '12,2', '15,8']], ['COP A7/W35', '–', ['4,85', '4,72', '4,60', '4,51']],
	['Kühlen', null, null], ['Kühlleistung A35/W18', 'kW', ['5,8', '8,4', '11,5', '14,9']],
	['Akustik', null, null], ['Schallleistung', 'dB(A)', ['55', '57', '59', '61']], ['Gewicht', 'kg', ['78', '92', '121', '139']],
];
$texts1 = [$text('Synth-F Wärmepumpen – Technische Daten', 15, 12, 11), $text('Modell', 15, 25)];
foreach ($models as $index => $model) $texts1[] = $right($model, 120 + $index * 25, 25);
foreach ($sheet as $line => [$label, $unit, $values]) {
	$y = 32 + $line * 7;
	$texts1[] = $text($label, $unit === null ? 15 : 18, $y);
	if ($unit === null) continue;
	$texts1[] = $text($unit, 70, $y);
	foreach ($values as $index => $value) $texts1[] = $right($value, 120 + $index * 25, $y);
}
$files['synth-f-datenblatt.pdf'] = PdfTableFixtures::pdf([$texts1], false, null, 'Synth-F Datenblatt');
// 2. Price list: the number first, descriptions over two lines, sections, the price with its euro sign on the right.
$prices = [['Wärmepumpen', null, null, null], ['FH-06-M', 'Wärmepumpe F-H 06 Monoblock,', 'Außenaufstellung', '7.450,00 €'], ['FH-09-M', 'Wärmepumpe F-H 09 Monoblock,', 'Außenaufstellung', '8.990,00 €'],
	['Zubehör', null, null, null], ['FZ-100', 'Pufferspeicher 100 l', null, '890,00 €'], ['FZ-210', 'Raumbedienteil mit Fühler,', 'Aufputz', '245,50 €']];
$texts2 = [$text('Synth-F Preisliste 2027', 15, 12, 11), $text('Art.-Nr.', 15, 25), $text('Beschreibung', 45, 25), $text('Preis', 170, 25)];
$y = 32;
foreach ($prices as [$number, $first, $second, $price]) {
	$texts2[] = $text($number, 15, $y);
	if ($first !== null) { $texts2[] = $text($first, 45, $y); $texts2[] = $right($price, 185, $y); }
	if ($second !== null) { $texts2[] = $text($second, 45, $y + 3.8); $y += 4; }
	$y += 7;
}
$files['synth-f-preisliste.pdf'] = PdfTableFixtures::pdf([$texts2], false, null, 'Synth-F Preisliste 2027');
// 3. Spare parts of one device, named only in the heading: two languages, one description over two lines, one centred
// over three lines on the row of its number, a recommended mark and a note below a row.
$texts3 = [$text('Synth-F Ersatzteilliste F-H 09', 15, 12, 11)];
$columns = [15, 28, 55, 105, 160, 178];
foreach (['Pos.', 'Teilenummer', 'Beschreibung', 'Description', 'Menge', 'Empfohlen'] as $index => $head) $texts3[] = $text($head, $columns[$index], 25);
$parts = [['1', 'E-1001', 'Verdichter Rotation', 'Rotary compressor', '1', 'SI/YES'], ['2', 'E-2001', 'Ventilatormotor', 'Fan motor', '1', 'SI/YES'],
	['3', 'E-3001', 'Halteplatte für', 'Support plate for', '2', 'NO'], ['4', 'E-4001', 'Fühler Wasser', 'Water sensor', '1', 'NO'], ['5', 'E-5001*', 'Heizkabel', 'Heating cable', '1', 'SI/YES']];
foreach ([0, 1] as $index) foreach ($parts[$index] as $column => $value) $texts3[] = $text($value, $columns[$column], 32 + $index * 7);
// Part 3: its description goes on below, aligned with the first line.
foreach ($parts[2] as $column => $value) $texts3[] = $text($value, $columns[$column], 46);
$texts3[] = $text('Wasseranschlüsse', 55, 49.8);
$texts3[] = $text('water connections', 105, 49.8);
// Part 4: three lines centred on its row, the first above the row of its number.
$texts3[] = $text('Fühler Wasser', 55, 57.2);
$texts3[] = $text('Water sensor', 105, 57.2);
foreach ([0, 1, 4, 5] as $column) $texts3[] = $text($parts[3][$column], $columns[$column], 61);
$texts3[] = $text('Ein/Aus', 55, 64.8);
$texts3[] = $text('in/out', 105, 64.8);
foreach ($parts[4] as $column => $value) $texts3[] = $text($value, $columns[$column], 73);
$texts3[] = $text('*=nur Ausführung R', 55, 76.8);
$files['synth-f-ersatzteile-fh09.pdf'] = PdfTableFixtures::pdf([$texts3], false, null, 'Synth-F Ersatzteilliste F-H 09');
// 4. Spare parts of a series, the devices of each part in a column of their own: several devices separated by a comma or a
// semicolon, one written otherwise, one with a slash in its number, one unknown, one that several items may share, two
// devices over two lines and one part without a device.
$fits = [['E-1001', 'Verdichter', '1', 'SI/YES', ['FH-09, FH-12, F-H 15']], ['E-2001', 'Ventilatormotor', '1', 'NO', ['FH-09/2']],
	['E-3001', 'Halteplatte', '2', 'NO', ['FH-12; FH-99']], ['E-6001', 'Fühler Wasser', '1', 'SI/YES', ['FH-06']],
	['E-7001', 'Dichtung', '1', 'NO', ['FH-09,', 'FH-12']], ['E-8001', 'Schlauch', '1', 'NO', []]];
$texts4 = [$text('Synth-F Ersatzteilliste Baureihe F-H', 15, 12, 11)];
$columns = [15, 40, 85, 100, 122];
foreach (['Teilenummer', 'Beschreibung', 'Menge', 'Empfohlen', 'Passend für'] as $index => $head) $texts4[] = $text($head, $columns[$index], 25);
$y = 32;
foreach ($fits as $part) {
	foreach (array_slice($part, 0, 4) as $column => $value) $texts4[] = $text($value, $columns[$column], $y);
	foreach ($part[4] as $line => $value) $texts4[] = $text($value, $columns[4], $y + $line * 3.8);
	$y += 7 + (count($part[4]) > 1 ? 4 : 0);
}
$files['synth-f-ersatzteile-passend.pdf'] = PdfTableFixtures::pdf([$texts4], false, null, 'Synth-F Ersatzteilliste Baureihe F-H');
// 5. A device matrix: a column per device, one head written otherwise, a column of remarks that is no device; a mark
// (x or •, the bullet of the fonts of these fixtures) means the part fits, a number is its quantity, "?" is unclear.
$matrix = [['E-1001', 'Verdichter', 'x', 'x', '•', null], ['E-2001', 'Ventilatormotor', '2', null, 'x', 'nur Ausführung R'],
	['E-3001', 'Halteplatte', null, '?', 'x', null], ['E-4001', 'Fühler Wasser', '•', '•', null, null]];
$heads = ['Teilenummer', 'Beschreibung', 'FH-09', 'F-H 12', 'FH-15', 'Bemerkung'];
$texts5 = [$text('Synth-F Ersatzteile je Gerät', 15, 12, 11)];
$columns = [15, 40, 90, 110, 130, 150];
foreach ($heads as $index => $head) $texts5[] = $text($head, $columns[$index], 25);
foreach ($matrix as $line => $part) foreach ($part as $column => $value) if ($value !== null) $texts5[] = $text($value, $columns[$column], 32 + $line * 7);
$files['synth-f-ersatzteile-matrix.pdf'] = PdfTableFixtures::pdf([$texts5], false, null, 'Synth-F Ersatzteile je Gerät');

// The tables as read.
$data = $read($files['synth-f-datenblatt.pdf']);
check($data['status'] === 'ok' && count($data['tables']) === 1 && $titles($data['tables'][0]) === array_merge(['Modell', ''], $models), 'Data sheet: the models as heads, no section in the first head: ' . json_encode(array_map($titles, $data['tables']), JSON_UNESCAPED_UNICODE));
$rows = $texts($data['tables'][0]);
check(array_column($rows, 0) === array_column($sheet, 0) && $rows[1] === [0 => 'Heizleistung A7/W35', 1 => 'kW', 2 => '6,1', 3 => '8,9', 4 => '12,2', 5 => '15,8'] && $rows[7][5] === '139', 'Data sheet: sections as rows, numbers in their columns: ' . json_encode($rows, JSON_UNESCAPED_UNICODE));
$list = $read($files['synth-f-preisliste.pdf']);
check($list['status'] === 'ok' && count($list['tables']) === 1 && $titles($list['tables'][0]) === ['Art.-Nr.', 'Beschreibung', 'Preis'], 'Price list: three heads: ' . json_encode(array_map($titles, $list['tables']), JSON_UNESCAPED_UNICODE));
$expected = array_map(static fn(array $line): array => $line[1] === null ? [0 => $line[0]] : [0 => $line[0], 1 => trim($line[1] . ' ' . $line[2]), 2 => $line[3]], $prices);
check($texts($list['tables'][0]) === $expected, 'Price list: one row per item and section, descriptions over two lines in one cell: ' . json_encode($texts($list['tables'][0]), JSON_UNESCAPED_UNICODE));
$spare = $read($files['synth-f-ersatzteile-fh09.pdf']);
check($spare['status'] === 'ok' && count($spare['tables']) === 1 && $titles($spare['tables'][0]) === ['Pos.', 'Teilenummer', 'Beschreibung', 'Description', 'Menge', 'Empfohlen'], 'Spare parts: six heads, the device only in the heading: ' . json_encode(array_map($titles, $spare['tables']), JSON_UNESCAPED_UNICODE));
// The part over two lines is one row; the first line of the centred text stays a row of its own above its number, the
// lines below go on that row's description; the note stays a row.
check($texts($spare['tables'][0]) === [
	[0 => '1', 1 => 'E-1001', 2 => 'Verdichter Rotation', 3 => 'Rotary compressor', 4 => '1', 5 => 'SI/YES'], [0 => '2', 1 => 'E-2001', 2 => 'Ventilatormotor', 3 => 'Fan motor', 4 => '1', 5 => 'SI/YES'],
	[0 => '3', 1 => 'E-3001', 2 => 'Halteplatte für Wasseranschlüsse', 3 => 'Support plate for water connections', 4 => '2', 5 => 'NO'],
	[2 => 'Fühler Wasser', 3 => 'Water sensor'], [0 => '4', 1 => 'E-4001', 4 => '1', 5 => 'NO'], [2 => 'Ein/Aus', 3 => 'in/out'],
	[0 => '5', 1 => 'E-5001*', 2 => 'Heizkabel', 3 => 'Heating cable', 4 => '1', 5 => 'SI/YES'], [2 => '*=nur Ausführung R'],
], 'Spare parts: rows as read: ' . json_encode($texts($spare['tables'][0]), JSON_UNESCAPED_UNICODE));
$passend = $read($files['synth-f-ersatzteile-passend.pdf']);
check($passend['status'] === 'ok' && count($passend['tables']) === 1 && $titles($passend['tables'][0]) === ['Teilenummer', 'Beschreibung', 'Menge', 'Empfohlen', 'Passend für'], 'Fitting devices: five heads: ' . json_encode(array_map($titles, $passend['tables']), JSON_UNESCAPED_UNICODE));
check($texts($passend['tables'][0]) === array_map(static fn(array $part): array => array_filter([$part[0], $part[1], $part[2], $part[3], implode(' ', $part[4])], static fn(string $value): bool => $value !== ''), $fits), 'Fitting devices: one row per part, the devices over two lines in one cell: ' . json_encode($texts($passend['tables'][0]), JSON_UNESCAPED_UNICODE));
$devices = $read($files['synth-f-ersatzteile-matrix.pdf']);
check($devices['status'] === 'ok' && count($devices['tables']) === 1 && $titles($devices['tables'][0]) === $heads, 'Device matrix: a head per device: ' . json_encode(array_map($titles, $devices['tables']), JSON_UNESCAPED_UNICODE));
check($texts($devices['tables'][0]) === array_map(static fn(array $part): array => array_filter($part, static fn(?string $value): bool => $value !== null), $matrix), 'Device matrix: marks, quantities and the unclear cell in their columns: ' . json_encode($texts($devices['tables'][0]), JSON_UNESCAPED_UNICODE));

$expected = ['models' => $models, 'sheet' => $sheet, 'prices' => array_values(array_filter($prices, static fn(array $line): bool => $line[1] !== null)), 'device' => 'F-H 09', 'parts' => $parts, 'note' => ['part' => 'E-5001*', 'text' => '*=nur Ausführung R'],
	// Each part with the devices its cell names, as written; with items FH-09, FH-09/2, FH-12 and FH-15 (F-H 15 written
	// otherwise), FH-99 has no item, and FH-06 is ambiguous when two items carry that number (an exact number wins).
	'fits' => ['file' => 'synth-f-ersatzteile-passend.pdf', 'parts' => array_map(static fn(array $part): array => ['part' => $part[0], 'quantity' => $part[2], 'recommended' => $part[3] === 'SI/YES', 'cell' => implode(' ', $part[4])], $fits),
		'pairs' => ['E-1001' => ['FH-09', 'FH-12', 'F-H 15'], 'E-2001' => ['FH-09/2'], 'E-3001' => ['FH-12'], 'E-6001' => [], 'E-7001' => ['FH-09', 'FH-12'], 'E-8001' => []],
		'held' => ['E-3001' => ['FH-99' => 'unknown'], 'E-6001' => ['FH-06' => 'ambiguous']]],
	// Per device head (F-H 12 written otherwise; Bemerkung is no device): x or • fits, a number is the quantity, empty is
	// nothing, "?" is held back.
	'matrix' => ['file' => 'synth-f-ersatzteile-matrix.pdf', 'devices' => ['FH-09', 'F-H 12', 'FH-15'], 'nodevice' => ['Bemerkung'],
		'pairs' => ['E-1001' => ['FH-09' => '', 'F-H 12' => '', 'FH-15' => ''], 'E-2001' => ['FH-09' => '2', 'FH-15' => ''], 'E-3001' => ['FH-15' => ''], 'E-4001' => ['FH-09' => '', 'F-H 12' => '']],
		'held' => ['E-3001' => ['F-H 12' => '?']]]];
if ($out !== null) {
	if (!is_dir($out) && !mkdir($out, 0700, true)) { fwrite(STDERR, "FAIL: cannot create $out\n"); exit(1); }
	foreach ($files as $name => $bytes) file_put_contents("$out/$name", $bytes);
	file_put_contents("$out/expected.json", json_encode($expected, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
}
echo "PASS third maker fixtures ($checks checks)\n";
