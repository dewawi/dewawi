<?php

// Synthetic product catalog in MAXA size (535 items, 6,806 attributes, 14,634 options, 50 discontinued) or about 10,000
// items in the same proportions, for the volume and round-trip measurements (PIM-2, PIM-7). Deterministic for a seed; all
// names, numbers and prices are invented. Values cover umlauts, line breaks, formula-like text, a leading apostrophe,
// 0 beside empty cells and discontinued items with a date. Without the database: php tests/items/fixtures/product-volume.php
// maxa|large <directory> writes items.csv, attributes.csv and options.csv in the columns of docs/product-data/templates;
// with --units it writes the exchange units of product-volume-db.php instead. The item columns variantof, slug and
// shippingclass are read for checks only and not written; about 30 % of the items have one to three suppliers.
const PRODUCT_VOLUME_SIZES = [
	'maxa' => ['items' => 535, 'attributes' => 6806, 'options' => 14634, 'discontinued' => 50, 'categories' => 6],
	'large' => ['items' => 10000, 'attributes' => 127215, 'options' => 273533, 'discontinued' => 935, 'categories' => 20],
];
const PRODUCT_VOLUME_COLUMNS = [
	'items' => ['sku', 'gtin', 'title', 'subtitle', 'type', 'description', 'cost', 'price', 'specialprice', 'margin', 'currency', 'manufacturersku', 'ctn', 'origincountry', 'length', 'width', 'height', 'weight', 'lifecycle', 'discontinuedate', 'manufacturer', 'tax', 'uom', 'category', 'variantof', 'slug', 'shippingclass'],
	'attributes' => ['sku', 'set', 'title', 'value', 'description', 'uom'],
	'options' => ['parentsku', 'sku', 'set', 'title', 'description', 'price', 'deliverymode', 'configgroup', 'recommended', 'technicalref', 'includes', 'excludes', 'requires'],
	'suppliers' => ['sku', 'supplier', 'suppliersku', 'isdefault', 'cost', 'currency', 'minorderqty', 'deliverydays', 'validfrom', 'validuntil', 'notes'],
];
// Contact numbers of the synthetic suppliers; product-volume-db.php creates them as contacts of each tenant.
const PRODUCT_VOLUME_SUPPLIERS = [70001, 70002, 70003, 70004, 70005, 70006, 70007, 70008, 70009, 70010, 70011, 70012];
const PRODUCT_VOLUME_MASTER = ['manufacturer' => 'Synthetik Kältebau GmbH', 'uom' => 'Stk.', 'tax' => 19, 'currency' => 'EUR', 'parent' => 'Synthetik'];

// Counts summing to $total over $parts, each between $min and $max, spread by the generator.
function productVolumeSpread(int $total, int $parts, int $min, int $max): array
{
	$counts = [];
	for($i = 0; $i < $parts; $i++) $counts[] = mt_rand($min, $max);
	$sum = array_sum($counts);
	for($i = 0; $sum !== $total; $i = ($i + 1) % $parts) {
		if($sum < $total && $counts[$i] < $max) { $counts[$i]++; $sum++; }
		elseif($sum > $total && $counts[$i] > $min) { $counts[$i]--; $sum--; }
	}
	return $counts;
}

function productVolumeDecimal(float $value, int $scale = 2): string
{
	return number_format($value, $scale, ',', '');
}

// ['sheets' => [name => rows with the header first], 'categories' => category paths, 'counts' => sizes]; values are text
// as a user's file holds them (decimal comma), so CSV and workbook carry the same cells.
function productVolumeData(string $size, int $seed = 131): array
{
	$spec = PRODUCT_VOLUME_SIZES[$size] ?? throw new InvalidArgumentException('Unknown size '.$size);
	mt_srand($seed);
	$categories = [];
	$families = ['Kaltwassersatz', 'Wärmepumpe', 'Verflüssigungssatz', 'Luftkühler', 'Rückkühler', 'Schaltschrank', 'Pumpengruppe', 'Pufferspeicher', 'Regler', 'Lüftungsgerät'];
	for($c = 0; $c < $spec['categories']; $c++) $categories[] = PRODUCT_VOLUME_MASTER['parent'].' > '.$families[$c % count($families)].' '.(intdiv($c, count($families)) + 1);
	$attributeCounts = productVolumeSpread($spec['attributes'], $spec['items'], 4, 24);
	$optionCounts = productVolumeSpread($spec['options'], $spec['items'], 0, 60);
	// Discontinued items are spread over the catalog by a fixed step.
	$discontinued = [];
	for($d = 0; $d < $spec['discontinued']; $d++) $discontinued[intdiv($d * $spec['items'], $spec['discontinued']) + 3] = true;
	$sets = ['Leistung', 'Kältekreis', 'Elektrik', 'Abmessungen', 'Hydraulik', 'Akustik', 'Einsatzgrenzen', 'Zulassungen'];
	$numeric = [['Kälteleistung', 'kW'], ['Leistungsaufnahme', 'kW'], ['Volumenstrom', 'm³/h'], ['Schalldruckpegel', 'dB(A)'], ['Füllmenge', 'kg'], ['Betriebsspannung', 'V'], ['Nennstrom', 'A'], ['Einsatzgrenze min.', '°C'], ['Einsatzgrenze max.', '°C'], ['Druckverlust', 'kPa'], ['Gewicht leer', 'kg'], ['Breite', 'mm']];
	$texts = ['Kältemittel' => ['R290', 'R32', 'R454B', 'R744', 'R1234ze'], 'Verdichterbauart' => ['Scroll', 'Hubkolben', 'Schraube'], 'Schutzart' => ['IP54', 'IP44', 'IP55'], 'Aufstellung' => ['Außen', 'Innen', 'Dach'],
		'Hinweis' => ["Wartung jährlich;\nFiltertausch nach Bedarf", '=Leistung gemäß EN 14511', '+5 °C Vorlauf', '-10 °C Außenluft', '@Service-Portal', "'Sonderausführung", 'Größe „XL“ – Ölsumpfheizung']];
	$rows = array_map(static fn(array $columns): array => [$columns], PRODUCT_VOLUME_COLUMNS);
	for($i = 0; $i < $spec['items']; $i++) {
		$sku = sprintf('SYN-%05d', $i + 1);
		$family = $families[$i % count($families)];
		$power = round(2 + mt_rand(0, 3980) / 10, 1);
		$cost = round($power * mt_rand(380, 720), 2);
		$price = round($cost * (1 + mt_rand(18, 65) / 100), 2);
		$out = isset($discontinued[$i]);
		$rows['items'][] = [
			$sku, $i % 3 === 0 ? sprintf('200%010d', 7000000 + $i) : '', $family.' SYN '.productVolumeDecimal($power, 1).' kW',
			$i % 4 === 0 ? "Zweizeiliger Untertitel\nmit Umbruch" : ($i % 11 === 0 ? '=Ausführung A' : 'Baugröße '.chr(65 + $i % 6)),
			'stockItem', $i % 7 === 0 ? 'Für Prozess- und Klimakälte; "leise" Ausführung mit Ölsumpfheizung.' : 'Synthetischer Testartikel '.($i + 1).' für Mengentests.',
			$i % 50 === 7 ? '0,00' : productVolumeDecimal($cost), $i % 89 === 5 ? '' : productVolumeDecimal($price),
			$i % 9 === 0 ? productVolumeDecimal($price * 0.93) : '', $i % 13 === 0 ? '0,00' : ($i % 5 === 0 ? productVolumeDecimal(($price - $cost) / max($price, 1) * 100) : ''),
			PRODUCT_VOLUME_MASTER['currency'], sprintf('SK-%c%04d', 65 + $i % 26, $i), $i % 6 === 0 ? '' : '84186900', $i % 17 === 0 ? 'AT' : 'DE',
			(string)(600 + 10 * mt_rand(0, 180)), (string)(400 + 10 * mt_rand(0, 90)), $i % 10 === 0 ? '0' : (string)(500 + 10 * mt_rand(0, 150)), productVolumeDecimal(20 + mt_rand(0, 18000) / 10, 1),
			$out ? 'discontinued' : ($i % 41 === 0 ? 'phasing_out' : 'active'), $out ? sprintf('2026-%02d-%02d', 1 + $i % 12, 1 + $i % 28) : '',
			PRODUCT_VOLUME_MASTER['manufacturer'], (string)PRODUCT_VOLUME_MASTER['tax'], PRODUCT_VOLUME_MASTER['uom'], $categories[$i % count($categories)],
			// Every 20th item names the previous one as its variant parent, every 3rd a shop address and every 4th a shipping class.
			$i % 20 === 19 ? sprintf('SYN-%05d', $i) : '', $i % 3 === 1 ? sprintf('syn-%05d', $i + 1) : '', $i % 4 === 2 ? ($i % 8 === 2 ? 'Spedition' : 'Paket') : '',
		];
		// Suppliers by arithmetic only, so the random values of the catalog stay those of earlier versions.
		if($i % 10 < 3) for($k = 0, $n = 1 + intdiv($i, 10) % 3; $k < $n; $k++) {
			$supplier = PRODUCT_VOLUME_SUPPLIERS[($i + 5 * $k) % count(PRODUCT_VOLUME_SUPPLIERS)];
			$rows['suppliers'][] = [$sku, (string)$supplier, $k === 1 && $i % 4 === 0 ? '' : sprintf('L%d-%05d', $supplier, $i + 1), $k === 0 && $i % 2 === 0 ? 'ja' : 'nein',
				productVolumeDecimal($cost * (0.8 + 0.05 * $k)), PRODUCT_VOLUME_MASTER['currency'], ['1', '5', '2,5'][$k], (string)(3 + ($i + $k) % 20),
				$k === 2 ? '2026-01-01' : '', $k === 2 && $i % 3 === 0 ? '2027-12-31' : '', $i % 7 === 0 ? 'Rahmenvertrag „Synthetik“; Staffel auf Anfrage' : ''];
		}
		// 3 to 8 groups per item; about 60 % numeric values with a unit.
		$groups = array_slice($sets, 0, min(count($sets), 3 + $i % 6));
		$titles = [];
		for($a = 0; $a < $attributeCounts[$i]; $a++) {
			$set = $groups[$a % count($groups)];
			if(mt_rand(1, 10) <= 6) {
				[$title, $uom] = $numeric[$a % count($numeric)];
				$value = $a % 23 === 0 ? '0' : productVolumeDecimal(mt_rand(1, 99999) / 10, 1);
				$rows['attributes'][] = [$sku, $set, $title.(isset($titles[$title]) ? ' '.$a : ''), $value, $value.' '.$uom, $uom];
			} else {
				$title = array_keys($texts)[$a % count($texts)];
				$choices = $texts[$title];
				$rows['attributes'][] = [$sku, $set, $title.(isset($titles[$title]) ? ' '.$a : ''), $choices[($i + $a) % count($choices)], '', ''];
			}
			// Multiple values are not a field of their own yet: about 10 % hold two values in one cell, as files bring them.
			$last = array_key_last($rows['attributes']);
			if(mt_rand(1, 10) === 1) $rows['attributes'][$last][3] .= $rows['attributes'][$last][5] === '' ? ' / '.$texts['Kältemittel'][$a % 5] : '; '.productVolumeDecimal(mt_rand(1, 99999) / 10, 1);
			$titles[$rows['attributes'][$last][2]] = true;
		}
		// Options in up to three groups; about half with a price, a few requirements of an option outside the alternatives group.
		$optionSets = ['Hydraulik', 'Regelung', 'Zubehör'];
		for($o = 0; $o < $optionCounts[$i]; $o++) {
			$code = sprintf('%s-O%02d', $sku, $o + 1);
			$hasPrice = $o % 2 === 0;
			$rows['options'][] = [
				$sku, $code, $optionSets[$o % 3], ['Pumpe', 'Pufferspeicher', 'Fernbedienung', 'Schwingungsdämpfer', 'Frostschutz', 'Softstarter', 'Wetterschutzhaube'][$o % 7].' '.($o + 1),
				$o % 9 === 4 ? "Werkseitig montiert;\nnicht nachrüstbar" : '', $hasPrice ? ($o % 17 === 0 ? '0,00' : productVolumeDecimal(mt_rand(1500, 450000) / 100)) : '',
				['factory', 'accessory', 'service'][$o % 3], $o % 3 === 0 ? 'Pumpe' : '', $o === 0 ? '1' : '0', $o % 3 === 0 ? 'hydraulic_pump' : '',
				'', '', $o >= 3 && $o % 6 === 3 ? sprintf('%s-O%02d', $sku, $o) : '',
			];
		}
	}
	$counts = ['items' => count($rows['items']) - 1, 'attributes' => count($rows['attributes']) - 1, 'options' => count($rows['options']) - 1, 'discontinued' => count($discontinued), 'suppliers' => count($rows['suppliers']) - 1];
	if(array_diff_assoc(array_intersect_key($counts, $spec), array_intersect_key($spec, $counts))) throw new LogicException('Generated sizes differ: '.json_encode($counts));
	return ['sheets' => $rows, 'categories' => $categories, 'counts' => $counts];
}

// Semicolon CSV as the published templates, without escape character, with a UTF-8 byte order mark like the export.
function productVolumeCsv(array $rows): string
{
	$stream = fopen('php://temp', 'w+');
	fwrite($stream, "\xEF\xBB\xBF");
	foreach($rows as $row) fputcsv($stream, $row, ';', '"', '');
	rewind($stream);
	$csv = stream_get_contents($stream);
	fclose($stream);
	return $csv;
}

// The catalog in exchange units: the whole catalog for MAXA size, one category each for the large catalog.
function productVolumeUnits(array $data, bool $perCategory): array
{
	if(!$perCategory) return ['all' => $data['sheets']];
	$units = [];
	foreach($data['categories'] as $path) $units[$path] = array_map(static fn(array $rows): array => [$rows[0]], $data['sheets']);
	$category = [];
	foreach(array_slice($data['sheets']['items'], 1) as $row) { $category[$row[0]] = $row[23]; $units[$row[23]]['items'][] = $row; }
	foreach(['attributes', 'options', 'suppliers'] as $sheet) foreach(array_slice($data['sheets'][$sheet], 1) as $row) $units[$category[$row[0]]][$sheet][] = $row;
	return $units;
}
function productVolumeWorkbook(array $sheets, string $file): void
{
	$book = new PhpOffice\PhpSpreadsheet\Spreadsheet();
	foreach(['items' => 'Artikel', 'attributes' => 'Attribute', 'options' => 'Optionen', 'suppliers' => 'Lieferanten'] as $key => $title) {
		$sheet = $key === 'items' ? $book->getActiveSheet() : $book->createSheet();
		$sheet->setTitle($title);
		// Every cell as text, as the CSV carries it: numbers with a decimal comma, leading apostrophes and formula-like text.
		foreach($sheets[$key] as $r => $row) foreach($row as $c => $value) if($value !== '') $sheet->setCellValueExplicit(PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c + 1).($r + 1), $value, 's');
	}
	(new PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($file);
	$book->disconnectWorksheets();
}
if(PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
	if(!isset($argv[2], PRODUCT_VOLUME_SIZES[$argv[1]]) || !is_dir($argv[2])) { fwrite(STDERR, "usage: php product-volume.php maxa|large <directory> [--units]\n"); exit(2); }
	$data = productVolumeData($argv[1]);
	if(($argv[3] ?? '') !== '--units') {
		foreach($data['sheets'] as $name => $rows) file_put_contents($argv[2].'/'.$name.'.csv', productVolumeCsv($rows));
		echo json_encode($data['counts']), "\n";
		exit;
	}
	// --units: a workbook and the three CSV files per exchange unit (product-volume-db.php) and units.json naming them.
	require_once dirname(__DIR__, 3).'/vendor/autoload.php';
	$units = [];
	foreach(productVolumeUnits($data, $argv[1] !== 'maxa') as $name => $sheets) {
		$key = md5($name);
		productVolumeWorkbook($sheets, $argv[2].'/source-'.$key.'.xlsx');
		foreach(['items', 'attributes', 'options'] as $sheet) file_put_contents($argv[2].'/source-'.$key.'-'.$sheet.'.csv', productVolumeCsv($sheets[$sheet]));
		$units[$name] = ['key' => $key, 'items' => count($sheets['items']) - 1];
	}
	file_put_contents($argv[2].'/units.json', json_encode(['counts' => $data['counts'], 'categories' => $data['categories'], 'units' => $units], JSON_UNESCAPED_UNICODE));
}
