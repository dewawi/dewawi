<?php

// Synthetic option catalog with the structure of the reference 09 (three series, 15 machines each, 15 display groups per
// machine, 102/102/103 options per machine, 1,230/1,231/1,254 priced and 300/299/291 on request). Codes, prices and texts are
// generated test data; no customer, factory or workbook data.
const OPTION_CATALOG_SERIES = ['ARION' => 9800, 'SIRIS' => 12600, 'TIGRIS' => 18400];
const OPTION_CATALOG_GROUPS = ['Kältekreis', 'Verdichter', 'Verflüssiger', 'Lüfter und Regelung', 'Hydraulik – Kreislaufpumpen', 'Hydraulik – Zubehör',
	'Hydraulik – Pakete', 'Wärmerückgewinnung', 'Schalldämmung', 'Gehäuse', 'Elektrik', 'Kommunikation', 'Wärmeträger', 'Service', 'Prüfung und Abnahme'];
const OPTION_CATALOG_FIELDS = ['set', 'title', 'description', 'manufacturerid', 'manufacturersku', 'uom', 'currency', 'status', 'price', 'deliverymode', 'configgroup',
	'recommended', 'technicalref', 'includes', 'excludes', 'requires'];

// Options on request per machine: ARION 20 each; SIRIS 20, the last machine 19; TIGRIS 20 for machines 1–6, 19 for 7–15.
function optionCatalogRequests(string $series, int $machine): int
{
	return match($series) { 'ARION' => 20, 'SIRIS' => $machine === 15 ? 19 : 20, default => $machine <= 6 ? 20 : 19 };
}

// ['items' => [[sku, title, price]], 'options' => [row with parentsku, sku and OPTION_CATALOG_FIELDS]] in import order.
function optionCatalog(): array
{
	$items = $options = [];
	$s = 0;
	foreach(OPTION_CATALOG_SERIES as $series => $base) {
		$s++;
		for($machine = 1; $machine <= 15; $machine++) {
			$sku = sprintf('BC15A-%s-%02d', $series, $machine);
			$items[] = [$sku, sprintf('%s %02d Kaltwassersatz (Testmaschine)', $series, $machine), $base + $machine * 735];
			$g = static fn(int $group): string => OPTION_CATALOG_GROUPS[$group - 1];
			$row = static fn(int $group, string $code, string $title, $price, string $mode, array $rule = []): array => $rule + ['set' => $g($group), 'sku' => $code, 'title' => $title, 'price' => $price,
				'deliverymode' => $mode, 'description' => null, 'configgroup' => null, 'recommended' => null, 'technicalref' => null, 'includes' => null, 'excludes' => null, 'requires' => null];
			$pump = static fn(string $code, int $price): array => $row(5, $code, 'Kreislaufpumpe '.$code, $price + $machine * 10, 'factory', ['configgroup' => 'Kreislaufpumpe', 'technicalref' => 'hydraulic_pump:'.$code]);
			$core = [
				$row(1, 'R513', 'Kältemittel R513A statt R454B', 2450 + $machine * 40, 'factory', ['technicalref' => 'refrigerant:R513A']),
				$row(3, 'RCN', 'Ausführung für externen Verflüssiger', 520, 'factory', ['technicalref' => 'remote_condenser']),
				$row(3, 'EVX', 'Verflüssiger mit Korrosionsschutz', 640 + $machine * 5, 'factory'),
				$row(3, 'REFPIPE', 'Kältemittelverrohrung bauseits', -1, 'accessory', ['technicalref' => 'piping', 'requires' => 'RCN|EVX']),
				$row(4, 'FRS', 'Lüfterdrehzahlregelung FRS', 1420, 'factory', ['configgroup' => 'Lüfterausführung']),
				$row(4, 'FEC', 'EC-Lüfter FEC', 3110 + $machine * 25, 'factory', ['configgroup' => 'Lüfterausführung', 'excludes' => 'LTA']),
				$row(4, 'RP', 'Externe Bedientafel', 310, 'accessory', ['recommended' => '1']),
				$pump('P2', 1200), $pump('P3', 1790), $pump('IP3', 2350), $pump('P5', 2100),
				$row(6, 'AF1P', 'Schmutzfänger AF1P', 250, 'accessory'),
				$row(6, 'KFA', 'Füllarmatur KFA', 300, 'accessory'),
				$row(6, 'KCF', 'Kappenventil KCF', 120, 'accessory'),
				$row(6, 'LTA', 'Leitungsanschluss LTA', 160, 'accessory'),
				$row(6, 'ETV', 'Entlüftungsventil ETV', 90, 'accessory')];
			if($series === 'TIGRIS') $core[] = $row(6, 'BYP', 'Bypassleitung', 450, 'accessory');
			$core = array_merge($core, [
				$row(7, 'MAG', 'Komplettpaket MAG', 6630 + $machine * 60, 'factory', ['configgroup' => 'Hydraulikpaket', 'includes' => 'P3; AF1P; FRS; KFA; KCF', 'description' => 'Pumpe, Filter, Füll- und Regelarmaturen werkseitig montiert']),
				$row(7, 'PREM', 'Premium-Paket', 15270 + $machine * 90, 'factory', ['configgroup' => 'Hydraulikpaket', 'includes' => 'IP3; AF1P; LTA; KFA; KCF; ETV', 'excludes' => 'FRS']),
				$row(8, 'PHE', 'Plattenwärmetauscher Wärmerückgewinnung', 1900, 'factory'),
				$row(8, 'PHEX', 'Erweiterung Wärmerückgewinnung', 380, 'factory', ['requires' => 'PHE']),
				$row(11, 'DOC', 'Elektrodokumentation auf Papier', 95, 'accessory'),
				$row(13, 'EG20', 'Ethylenglykol 30 % 20 l', 135.80, 'accessory', ['configgroup' => 'Glykolgebinde', 'technicalref' => 'fluid_supply:ethylene_glycol_water; fluid_ready:30/mass; pack:20l; quantity']),
				$row(13, 'PG20', 'Propylenglykol 30 % 20 l', 142.30, 'accessory', ['configgroup' => 'Glykolgebinde', 'technicalref' => 'fluid_supply:propylene_glycol_water; fluid_ready:30/mass; pack:20l; quantity']),
				$row(14, 'WVT', 'Wartungsvertrag', 6390, 'service'),
				$row(14, 'IBN', 'Inbetriebnahme', -1, 'service', ['technicalref' => 'service']),
				$row(15, 'DOC', 'Prüfdokumentation', 140, 'service'),
				$row(15, 'FAT', 'Werksabnahme mit Probelauf', -1, 'service', ['technicalref' => 'service',
					'description' => 'Probelauf im Werk mit Messprotokoll für Kälteleistung, Leistungsaufnahme und Schalldruck; Termin nach Absprache'])]);
			// Further options of every group up to 102 (TIGRIS 103) per machine; the last ones are on request.
			$fillers = [];
			$fill = ($series === 'TIGRIS' ? 103 : 102) - count($core);
			for($k = 0; $k < $fill; $k++) {
				$group = [2, 9, 10, 11, 12, 1, 3, 4, 14, 13][$k % 10];
				$fillers[] = $row($group, sprintf('Z%02d%02d', $group, intdiv($k, 10) + 1), $g($group).' Ausführung '.(intdiv($k, 10) + 1), 40 + (($machine * 37 + $s * 11 + $k * 53) % 300) * 5 + ($k % 4) * 0.25, 'accessory');
			}
			$requests = optionCatalogRequests($series, $machine) - count(array_filter($core, static fn(array $option): bool => $option['price'] === -1));
			for($k = $fill - $requests; $k < $fill; $k++) $fillers[$k]['price'] = -1;
			$list = array_merge($core, $fillers);
			usort($list, static fn(array $a, array $b): int => array_search($a['set'], OPTION_CATALOG_GROUPS, true) <=> array_search($b['set'], OPTION_CATALOG_GROUPS, true));
			foreach($list as $option) $options[] = ['parentsku' => $sku] + $option + ['manufacturerid' => $option['deliverymode'] === 'factory' ? 1 : null,
				'manufacturersku' => $option['deliverymode'] === 'factory' ? 'BC-'.$option['sku'] : null, 'uom' => 'Stk', 'currency' => 'EUR'];
		}
	}
	return ['items' => $items, 'options' => $options];
}

// Writes the catalog as a workbook with the sheets Artikel and Optionen; rule cells use loose but valid spellings.
function optionCatalogBook(string $path, array $catalog): void
{
	$book = new PhpOffice\PhpSpreadsheet\Spreadsheet();
	$items = $book->getActiveSheet()->setTitle('Artikel');
	$items->fromArray(['sku', 'title', 'price'], null, 'A1');
	foreach($catalog['items'] as $line => $item) $items->fromArray($item, null, 'A'.($line + 2));
	$sheet = $book->createSheet()->setTitle('Optionen');
	$header = ['parentsku', 'sku', 'title', 'set', 'description', 'manufacturerid', 'manufacturersku', 'uom', 'currency', 'price', 'deliverymode', 'configgroup', 'recommended', 'technicalref', 'includes', 'excludes', 'requires'];
	$sheet->fromArray($header, null, 'A1');
	foreach($catalog['options'] as $line => $option) {
		$cells = [];
		foreach($header as $field) $cells[] = $option[$field] ?? null;
		foreach(['includes', 'requires'] as $field) if(isset($option[$field])) $cells[array_search($field, $header, true)] = str_replace(['; ', '|'], [' ;', ' | '], $option[$field]);
		$sheet->fromArray($cells, null, 'A'.($line + 2), true);
		foreach([1, 2, 7] as $text) if($cells[$text] !== null) $sheet->setCellValueExplicit(PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($text + 1).($line + 2), (string)$cells[$text], 's');
	}
	$writer = new PhpOffice\PhpSpreadsheet\Writer\Xlsx($book);
	$writer->setPreCalculateFormulas(false);
	$writer->save($path);
	$book->disconnectWorksheets();
}

// Business values compared per client, parent item and option code after the import normalizations: [client|parent|code =>
// list of value rows], several rows when a code occurs in several groups of one item.
function optionCatalogExpected(array $catalog, int $clientId): array
{
	$result = [];
	foreach($catalog['options'] as $option) $result[$clientId.'|'.$option['parentsku'].'|'.$option['sku']][] = optionCatalogValues($option);
	return array_map('optionCatalogSort', $result);
}

function optionCatalogState($adapter, int $clientId, string $prefix = 'BC15A-'): array
{
	$rows = $adapter->fetchAll('SELECT i.sku AS parentsku, o.sku, o.title, s.title AS `set`, o.description, o.manufacturerid, o.manufacturersku, o.uom, o.currency, o.price,
		o.deliverymode, o.configgroup, o.recommended, o.technicalref, o.includes, o.excludes, o.requires FROM itemopt o JOIN item i ON i.id = o.parentid AND i.clientid = o.clientid AND i.deleted = 0
		LEFT JOIN itemoptset s ON s.id = o.optsetid AND s.deleted = 0 WHERE o.clientid = ? AND o.deleted = 0 AND i.sku LIKE ? ORDER BY i.sku, o.ordering', [$clientId, $prefix.'%']);
	$result = [];
	foreach($rows as $option) $result[$clientId.'|'.$option['parentsku'].'|'.$option['sku']][] = optionCatalogValues($option);
	return array_map('optionCatalogSort', $result);
}

function optionCatalogValues(array $option): array
{
	$option = Items_Service_OptionRules::normalize(array_intersect_key($option, array_flip(['sku', 'deliverymode', 'configgroup', 'technicalref', 'includes', 'excludes', 'requires'])), 0) + $option;
	$text = static fn($value): ?string => $value === null || trim((string)$value) === '' ? null : trim((string)$value);
	$values = [];
	foreach(OPTION_CATALOG_FIELDS as $field) $values[$field] = match($field) {
		'status' => Items_Service_OptionRules::priceStatus($option['price'] ?? null),
		'price' => isset($option['price']) && is_numeric($option['price']) ? number_format((float)$option['price'], 4, '.', '') : null,
		'manufacturerid' => !empty($option['manufacturerid']) ? (int)$option['manufacturerid'] : null,
		'recommended' => !empty($option['recommended']) ? 1 : null,
		default => $text($option[$field] ?? null),
	};
	return $values;
}

function optionCatalogSort(array $rows): array
{
	usort($rows, static fn(array $a, array $b): int => [$a['set'], $a['title']] <=> [$b['set'], $b['title']]);
	return $rows;
}

// Differences of two compared states: missing and extra keys, duplicate rows (more rows of a code than expected) and every
// deviating field with both values.
function optionCatalogCompare(array $expected, array $actual): array
{
	$result = ['missing' => array_keys(array_diff_key($expected, $actual)), 'extra' => array_keys(array_diff_key($actual, $expected)), 'duplicate' => [], 'fields' => []];
	foreach(array_intersect_key($expected, $actual) as $key => $rows) {
		if(count($actual[$key]) !== count($rows)) { $result[count($actual[$key]) > count($rows) ? 'duplicate' : 'missing'][] = $key.' ('.count($actual[$key]).' statt '.count($rows).')'; continue; }
		foreach($rows as $index => $row) foreach($row as $field => $value) if($actual[$key][$index][$field] !== $value) $result['fields'][] = ['key' => $key, 'field' => $field, 'expected' => $value, 'actual' => $actual[$key][$index][$field]];
	}
	return $result;
}

// Rows, priced and on request per series of a compared state (keys client|BC15A-<series>-<nn>|code).
function optionCatalogSummary(array $state): array
{
	$result = [];
	foreach($state as $key => $rows) foreach($rows as $row) {
		[, $parent] = explode('|', $key);
		$series = explode('-', $parent)[1];
		$result[$series] ??= ['models' => [], 'rows' => 0, 'priced' => 0, 'on_request' => 0];
		$result[$series]['models'][$parent] = true;
		$result[$series]['rows']++;
		if(in_array($row['status'], ['priced', 'on_request'], true)) $result[$series][$row['status']]++;
	}
	foreach($result as &$series) $series['models'] = count($series['models']);
	return $result;
}

// Packages against their contents counted once: per parent and package the package price, the summed priced contents and the
// contents without a price (on request, missing or unknown). Prices are only read, never changed.
function optionCatalogPackages(array $state): array
{
	$parents = [];
	foreach($state as $key => $rows) { [, $parent, $code] = explode('|', $key); $parents[$parent][$code] = $rows; }
	$result = [];
	foreach($parents as $parent => $codes) foreach($codes as $code => $rows) foreach($rows as $row) if($row['includes'] !== null) {
		$sum = 0.0; $open = [];
		foreach(array_unique(array_merge(...Items_Service_OptionRules::codes($row['includes']))) as $content) {
			$contentRows = $codes[$content] ?? [];
			if(count($contentRows) === 1 && $contentRows[0]['status'] === 'priced') $sum += (float)$contentRows[0]['price']; else $open[] = $content.(count($contentRows) === 1 ? ' '.$contentRows[0]['status'] : ' unknown');
		}
		$result[] = ['parent' => $parent, 'package' => $code, 'price' => $row['price'], 'status' => $row['status'], 'contents' => number_format($sum, 2, '.', ''), 'open' => $open];
	}
	return $result;
}
