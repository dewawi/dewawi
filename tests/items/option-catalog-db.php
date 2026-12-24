<?php

// 15A: a complete generated option catalog of 45 machines through the regular workbook reader, preview, confirmation and
// re-read, compared field by field per client, parent item and option code; then complete replacements of the same lists.
// Runs inside product-excel-db.php on its disposable database (client 7, foreign client 8).
require_once __DIR__.'/fixtures/option-catalog-fixtures.php';
$catalogChecks = $checks;
$catalogPath = dirname($socket).'/option-catalog.xlsx';
$catalogImport = static function(array $catalog, ?callable $before = null, array $modes = []) use ($catalogPath, $parser, $import): array {
	optionCatalogBook($catalogPath, $catalog);
	$book = $parser->read($catalogPath, 'xlsx');
	$preview = $import->process($book, $parser->mapping($book), null, [], false, $modes);
	if($before) $before($preview);
	$import->process($book, $parser->mapping($book), $preview['fingerprint'], [], false, $modes);
	return $preview;
};
$catalogIds = static fn(): array => $adapter->fetchPairs("SELECT CONCAT(i.sku, '|', s.title, '|', o.sku), o.id FROM itemopt o JOIN item i ON i.id = o.parentid JOIN itemoptset s ON s.id = o.optsetid
	WHERE o.clientid = 7 AND o.deleted = 0 AND i.sku LIKE 'BC15A-%' ORDER BY o.id");
// Stored rows of the catalog machines of both clients and the issued positions (all other rows are covered by the suite).
$catalogRows = static fn(): array => [$adapter->fetchAll("SELECT * FROM item WHERE sku LIKE 'BC15A-%' ORDER BY id"),
	$adapter->fetchAll("SELECT o.* FROM itemopt o JOIN item i ON i.id = o.parentid WHERE i.sku LIKE 'BC15A-%' ORDER BY o.id"),
	$adapter->fetchAll("SELECT s.* FROM itemoptset s JOIN item i ON i.id = s.parentid WHERE i.sku LIKE 'BC15A-%' ORDER BY s.id"), $adapter->fetchAll('SELECT * FROM salesorderpos ORDER BY id')];
$noDifference = ['missing' => [], 'extra' => [], 'duplicate' => [], 'fields' => []];
$reference = ['ARION' => ['models' => 15, 'rows' => 1530, 'priced' => 1230, 'on_request' => 300], 'SIRIS' => ['models' => 15, 'rows' => 1530, 'priced' => 1231, 'on_request' => 299],
	'TIGRIS' => ['models' => 15, 'rows' => 1545, 'priced' => 1254, 'on_request' => 291]];

// Same-named items and options of another client stay untouched by every import of client 7.
foreach(['ARION-01', 'SIRIS-07', 'TIGRIS-03'] as $offset => $name) {
	$adapter->insert('item', ['catid' => 0, 'shopid' => 0, 'sku' => 'BC15A-'.$name, 'title' => 'Fremdmandant '.$name, 'price' => 1000 + $offset, 'clientid' => 8]);
	$foreignId = (int)$adapter->lastInsertId();
	$adapter->insert('itemoptset', ['parentid' => $foreignId, 'title' => 'Schalldämmung', 'ordering' => 1, 'clientid' => 8]);
	$foreignSet = (int)$adapter->lastInsertId();
	foreach(['MAG', 'Z0901'] as $line => $code) $adapter->insert('itemopt', ['parentid' => $foreignId, 'itemid' => $foreignId, 'optsetid' => $foreignSet, 'sku' => $code, 'title' => 'Fremd '.$code, 'price' => 1, 'ordering' => $line + 1, 'clientid' => 8]);
}
$foreignState = static fn(): array => $adapter->fetchAll("SELECT i.*, o.id AS optionid, o.sku AS optionsku, o.title AS optiontitle, o.optsetid, o.deleted AS optiondeleted FROM item i LEFT JOIN itemopt o ON o.parentid = i.id WHERE i.clientid = 8 AND i.sku LIKE 'BC15A-%' ORDER BY i.id, o.id");
$foreignBefore = $foreignState();

// Initial import: 45 new machines with 4,605 options in 15 groups each.
$catalog = optionCatalog();
$expected = optionCatalogExpected($catalog, 7);
checkImport(optionCatalogSummary($expected) === $reference, 'Generated catalog does not follow the reference distribution: '.json_encode(optionCatalogSummary($expected)));
$start = microtime(true);
$preview = $catalogImport($catalog, static function(array $preview) use ($adapter) {
	checkImport($preview['summary']['newItems'] === 45 && $preview['summary']['options'] === 4605 && $preview['summary']['optionLists'] === 45 && $preview['summary']['removedOptions'] === 0, 'Catalog preview counts: '.json_encode($preview['summary']));
	checkImport((int)$adapter->fetchOne("SELECT COUNT(*) FROM item WHERE sku LIKE 'BC15A-%' AND clientid = 7") === 0, 'Catalog preview wrote items');
});
$state = optionCatalogState($adapter, 7);
$difference = optionCatalogCompare($expected, $state);
checkImport($difference === $noDifference, 'Imported catalog differs: '.json_encode(array_map(static fn($list) => array_slice($list, 0, 5), $difference)));
checkImport(optionCatalogSummary($state) === $reference, 'Stored catalog distribution: '.json_encode(optionCatalogSummary($state)));
$groups = $adapter->fetchCol("SELECT COUNT(DISTINCT s.id) FROM item i JOIN itemopt o ON o.parentid = i.id AND o.deleted = 0 JOIN itemoptset s ON s.id = o.optsetid WHERE i.clientid = 7 AND i.sku LIKE 'BC15A-%' GROUP BY i.id");
$prices = $adapter->fetchCol("SELECT price FROM item WHERE clientid = 7 AND deleted = 0 AND sku LIKE 'BC15A-%'");
checkImport(count($groups) === 45 && array_unique($groups) === ['15'] && count(array_unique($prices)) === 45, 'Groups per machine or machine prices: '.json_encode([array_count_values($groups), count(array_unique($prices))]));
$last = $state['7|BC15A-SIRIS-07|FAT'][0];
checkImport($last['set'] === 'Prüfung und Abnahme' && $last['status'] === 'on_request' && $last['technicalref'] === 'service' && str_contains((string)$last['description'], 'Messprotokoll'), 'Check entry of the last group: '.json_encode($last));
checkImport($state['7|BC15A-TIGRIS-03|MAG'][0]['includes'] === 'P3; AF1P; FRS; KFA; KCF' && $state['7|BC15A-ARION-01|REFPIPE'][0]['requires'] === 'RCN|EVX' && count($state['7|BC15A-ARION-01|DOC']) === 2, 'Loose rule spellings or repeated codes not normalized');
printf("OPTION CATALOG 15A: 45 machines, 4605 options, preview + confirmation %.3fs, process peak %.1f MiB\n", microtime(true) - $start, memory_get_peak_usage(true) / 1048576);

// The comparison finds a single changed value at equal row count, and missing, extra and duplicate entries.
$changed = $state;
$changed['7|BC15A-SIRIS-07|PREM'][0]['includes'] = 'IP3; AF1P; LTA; KFA; KCF';
$changed['7|BC15A-TIGRIS-15|FAT'][0]['price'] = '0.0000';
checkImport(optionCatalogCompare($expected, $changed) === ['missing' => [], 'extra' => [], 'duplicate' => [], 'fields' => [
	['key' => '7|BC15A-SIRIS-07|PREM', 'field' => 'includes', 'expected' => 'IP3; AF1P; LTA; KFA; KCF; ETV', 'actual' => 'IP3; AF1P; LTA; KFA; KCF'],
	['key' => '7|BC15A-TIGRIS-15|FAT', 'field' => 'price', 'expected' => '-1.0000', 'actual' => '0.0000']]], 'Changed values at equal row count not found');
$changed = $state;
unset($changed['7|BC15A-ARION-02|RP']);
$changed['7|BC15A-ARION-02|RP2'] = $state['7|BC15A-ARION-02|RP'];
$changed['7|BC15A-ARION-03|RP'][] = $state['7|BC15A-ARION-03|RP'][0];
$changed['7|BC15A-ARION-04|DOC'] = [$state['7|BC15A-ARION-04|DOC'][0]];
checkImport(optionCatalogCompare($expected, $changed) === ['missing' => ['7|BC15A-ARION-02|RP', '7|BC15A-ARION-04|DOC (1 statt 2)'], 'extra' => ['7|BC15A-ARION-02|RP2'], 'duplicate' => ['7|BC15A-ARION-03|RP (2 statt 1)'], 'fields' => []],
	'Missing, extra or duplicate entries not reported: '.json_encode(optionCatalogCompare($expected, $changed)));

// Re-importing the identical catalog keeps every option ID and all business values.
$ids = $catalogIds();
$snapshot = $catalogRows();
$preview = $catalogImport($catalog);
checkImport($preview['summary']['newItems'] === 0 && $preview['summary']['unchangedItems'] === 45 && $preview['summary']['changedItems'] === 0 && $preview['summary']['unchangedOptions'] === $preview['summary']['options'] && $preview['summary']['removedOptions'] === 0 && $preview['summary']['removedOptionGroups'] === 0, 'Identical catalog preview: '.json_encode($preview['summary']));
checkImport($catalogIds() === $ids && optionCatalogCompare($expected, optionCatalogState($adapter, 7)) === $noDifference, 'Identical catalog changed IDs or business values');
$strip = static fn(array $rows): array => array_map(static fn(array $table): array => array_map(static fn(array $row): array => array_diff_key($row, ['modified' => 1, 'modifiedby' => 1]), $table), $rows);
checkImport($strip($catalogRows()) === $strip($snapshot), 'Identical catalog changed stored rows beyond modification stamps');
unset($snapshot);

// Existing evidence: an issued position of a machine with one of its options.
$sirisId = (int)$adapter->fetchOne("SELECT id FROM item WHERE sku = 'BC15A-SIRIS-07' AND clientid = 7 AND deleted = 0");
$adapter->insert('salesorderpos', ['parentid' => 21, 'itemid' => $sirisId, 'possetid' => 0, 'sku' => 'Z0204', 'title' => 'Verdichter Ausführung 4', 'price' => 245, 'clientid' => 7]);
$evidence = $adapter->fetchAll('SELECT * FROM salesorderpos ORDER BY id');

// Complete replacement, chosen per list: remove an unbound option (ARION-04), rename a group (SIRIS-07) and drop a content of a package
// (TIGRIS-03, MAG without KCF), all following the maintained rules; other machines and lists stay as they are.
$next = $catalog;
$removed = null;
foreach($next['options'] as $index => $option) {
	if($option['parentsku'] === 'BC15A-ARION-04' && $option['sku'] === 'Z0204') { $removed = $index; }
	if($option['parentsku'] === 'BC15A-SIRIS-07' && $option['set'] === 'Schalldämmung') $next['options'][$index]['set'] = 'Schallschutz';
	if($option['parentsku'] === 'BC15A-TIGRIS-03' && $option['sku'] === 'MAG') $next['options'][$index]['includes'] = 'P3; AF1P; FRS; KFA';
}
checkImport($removed !== null && !array_filter($next['options'], static fn(array $option): bool => $option['parentsku'] === 'BC15A-ARION-04' && str_contains(implode(';', [$option['includes'], $option['excludes'], $option['requires']]), 'Z0204')), 'Removed option is bound by a rule');
array_splice($next['options'], $removed, 1);
$removedId = (int)$ids['BC15A-ARION-04|Verdichter|Z0204'];
$renamedIds = array_filter($ids, static fn(string $key): bool => str_starts_with($key, 'BC15A-SIRIS-07|Schalldämmung|'), ARRAY_FILTER_USE_KEY);
$before = $catalogRows();
$catalogImport($next, static function(array $preview) use ($before, $catalogRows) {
	checkImport($preview['summary']['options'] === 4604 && $preview['summary']['removedOptions'] === 1 && $preview['summary']['removedOptionGroups'] === 1 && $preview['summary']['optionLists'] === 45, 'Replacement preview: '.json_encode($preview['summary']));
	checkImport($catalogRows() === $before, 'Replacement preview changed data');
}, ['options' => 'replace']);
$after = optionCatalogState($adapter, 7);
$nextExpected = optionCatalogExpected($next, 7);
checkImport(optionCatalogCompare($nextExpected, $after) === $noDifference, 'Replaced catalog differs: '.json_encode(array_map(static fn($list) => array_slice($list, 0, 5), optionCatalogCompare($nextExpected, $after))));
$difference = optionCatalogCompare($expected, $after);
checkImport($difference['missing'] === ['7|BC15A-ARION-04|Z0204'] && $difference['extra'] === [] && $difference['duplicate'] === []
	&& array_map(static fn(array $field): string => $field['key'].':'.$field['field'], $difference['fields']) === array_merge(array_map(static fn(string $key): string => '7|BC15A-SIRIS-07|'.explode('|', $key)[2].':set', array_keys($renamedIds)), ['7|BC15A-TIGRIS-03|MAG:includes']),
	'Replacement changed more than the three maintained cases: '.json_encode(array_slice($difference['fields'], 0, 12)));
$current = $catalogIds();
checkImport(array_diff_key($ids, $current) === array_merge(['BC15A-ARION-04|Verdichter|Z0204' => $ids['BC15A-ARION-04|Verdichter|Z0204']], $renamedIds), 'Unexpected option identities left the lists');
checkImport(array_values(array_intersect_key($current, array_flip(array_map(static fn(string $key): string => str_replace('|Schalldämmung|', '|Schallschutz|', $key), array_keys($renamedIds))))) === array_values($renamedIds), 'Options of the renamed group lost their IDs');
checkImport((int)$adapter->fetchOne('SELECT deleted FROM itemopt WHERE id = ?', [$removedId]) === 1 && (int)$adapter->fetchOne("SELECT COUNT(*) FROM itemoptset WHERE parentid = ? AND title = 'Schalldämmung' AND deleted = 1", [$sirisId]) === 1, 'Removed option or group lost its history');
checkImport($adapter->fetchAll('SELECT * FROM salesorderpos ORDER BY id') === $evidence && $foreignState() === $foreignBefore, 'Replacement changed issued positions or the foreign client');

// A failing write in the middle of the replacement rolls back every list. Unchanged options are not written, so the failure
// hits the changed MAG package after the restored ARION and SIRIS lists were already written.
$before = $catalogRows();
$failure = "CREATE TRIGGER option_catalog_failure BEFORE UPDATE ON itemopt FOR EACH ROW BEGIN IF NEW.sku = 'MAG' AND NEW.parentid = ".(int)$adapter->fetchOne("SELECT id FROM item WHERE sku = 'BC15A-TIGRIS-03' AND clientid = 7")." THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'catalog failure'; END IF; END";
// The default (add) import rolls back the same way as the chosen replacement.
foreach([['options' => 'replace'], []] as $modes) {
	$adapter->query($failure);
	try { $catalogImport($catalog, null, $modes); throw new RuntimeException('Catalog failure not injected'); }
	catch(Zend_Db_Exception $e) { checkImport($catalogRows() === $before && !$adapter->getConnection()->inTransaction(), 'Failed catalog import did not roll back: '.json_encode($modes)); }
	finally { $adapter->query('DROP TRIGGER option_catalog_failure'); }
}

// Data maintenance report on the generated packages (test examples only): package price against its priced contents counted once.
$packages = optionCatalogPackages($after);
$below = array_filter($packages, static fn(array $package): bool => $package['status'] === 'priced' && (float)$package['price'] < (float)$package['contents']);
checkImport(count($packages) === 90 && !$below && !array_filter($packages, static fn(array $package): bool => (bool)$package['open']), 'Package report: '.json_encode(array_slice($packages, 0, 3)));
// The report finds a package priced below its contents and contents without a price; it only reads the copied values.
$changed = $after;
$changed['7|BC15A-ARION-05|MAG'][0]['price'] = '1000.0000';
$changed['7|BC15A-ARION-05|KCF'][0] = ['status' => 'on_request', 'price' => '-1.0000'] + $changed['7|BC15A-ARION-05|KCF'][0];
$found = array_values(array_filter(optionCatalogPackages($changed), static fn(array $package): bool => $package['parent'] === 'BC15A-ARION-05' && $package['package'] === 'MAG'))[0];
checkImport($found['price'] === '1000.0000' && (float)$found['contents'] > 1000 && $found['open'] === ['KCF on_request'], 'Package report missed a cheaper package or an open content: '.json_encode($found));
printf("OPTION CATALOG 15A packages (generated examples): %d, cheaper than their priced contents: %d, with open contents: %d\n", count($packages), count($below), count(array_filter($packages, static fn(array $package): bool => (bool)$package['open'])));

// Leave the shared database as the following HTTP checks expect it.
$adapter->query("DELETE o FROM itemopt o JOIN item i ON i.id = o.parentid WHERE i.sku LIKE 'BC15A-%'");
$adapter->query("DELETE s FROM itemoptset s JOIN item i ON i.id = s.parentid WHERE i.sku LIKE 'BC15A-%'");
$adapter->query("DELETE FROM item WHERE sku LIKE 'BC15A-%'");
$adapter->query('DELETE FROM salesorderpos WHERE parentid = 21');
$catalogChecks = $checks - $catalogChecks;
echo "PASS: $catalogChecks 15A option catalog checks (45 machines, field comparison, identical re-import, replacement, rollback)\n";
