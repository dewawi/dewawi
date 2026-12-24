<?php

// Run within the disposable attribute suite; every article and marker is synthetic.
return (function() use ($db, $engine, $input, $items, $article, $assignments, $check, $expectRejected, $work) {
	$sku = array_key_first($items); $id = $items[$sku];
	$db->beginTransaction();
	try {
		foreach(range(1, 934) as $n) {
			$unselected = $article('OPT-UNSELECTED-'.$n, 'SYNTHETIC');
			$db->insert('itematr', ['parentid' => $unselected, 'itemid' => $unselected, 'clientid' => 300, 'atrsetid' => 0, 'title' => 'Verdichtermodell', 'description' => 'ATTR-COMP-A']);
			if($n <= 5) {
				$db->insert('itematrset', ['parentid' => $unselected, 'clientid' => 300, 'title' => $n === 5 ? 'Other group' : 'Maschinenaufbau']); $group = (int)$db->lastInsertId();
				$db->insert('itematr', ['parentid' => $unselected, 'itemid' => $unselected, 'clientid' => $n === 4 ? 200 : 300, 'atrsetid' => $group, 'title' => 'Auslegungsverfahren', 'description' => ['manual', 'BERGCOLD', 'bergcold ', 'bergcold', 'bergcold'][$n - 1]]);
			}
		}
		$limitIds = [];
		foreach(range(1, 56) as $n) {
			$extra = $article('OPT-LIMIT-'.$n, 'SYNTHETIC'); $limitIds[] = $extra;
			$db->insert('itematrset', ['parentid' => $extra, 'clientid' => 300, 'title' => 'Maschinenaufbau']); $group = (int)$db->lastInsertId();
			$db->insert('itematr', ['parentid' => $extra, 'itemid' => $extra, 'clientid' => 300, 'atrsetid' => $group, 'title' => 'Auslegungsverfahren', 'description' => 'bergcold']);
		}
		$db->update('item', ['deleted' => 1], ['id IN (?)' => $limitIds]);
		$db->commit();
	} catch(Throwable $e) { $db->rollBack(); throw $e; }
	$baseline = $engine->compare($input);
	$check(count($baseline['candidates']) === 45 && !$baseline['rejected'], 'Unselected, foreign or deleted articles exhausted discovery limit');
	$db->update('item', ['deleted' => 0], ['id IN (?)' => $limitIds]);
	$called = false; $caught = null;
	try { $engine->compare($input, function() use (&$called) { $called = true; return []; }); } catch(RuntimeException $e) { $caught = $e; }
	$check($caught && $caught->getCode() === 409 && $caught->getMessage() === Items_Service_BergcoldAttributes::DISCOVERY_LIMIT && !$called, 'More than 100 selected machines did not fail explicitly');
	$db->update('item', ['deleted' => 1], ['id IN (?)' => $limitIds]);
	$marker = $db->fetchRow("SELECT * FROM itematr WHERE clientid = 300 AND parentid = ? AND title = 'Auslegungsverfahren' AND deleted = 0", [$id]); $markerId = (int)$marker['id'];
	$absent = function($message) use ($engine, $input, $sku, $check) { $r = $engine->compare($input); $check(count($r['candidates']) === 44 && !array_filter($r['rejected'], fn($row) => $row['sku'] === $sku), $message); };
	foreach([['deleted' => 1], ['description' => 'manual'], ['description' => ''], ['description' => 'BERGCOLD'], ['description' => 'bergcold '], ['title' => 'auslegungsverfahren'], ['clientid' => 200]] as $change) {
		$db->update('itematr', $change, ['id = ?' => $markerId]); $absent('Missing/non-exact/foreign marker included'); $db->update('itematr', $marker, ['id = ?' => $markerId]);
	}
	$group = $db->fetchRow('SELECT * FROM itematrset WHERE id = ?', [$marker['atrsetid']]);
	foreach([['title' => 'Other group'], ['title' => 'maschinenaufbau'], ['deleted' => 1], ['clientid' => 200]] as $change) {
		$db->update('itematrset', $change, ['id = ?' => $group['id']]); $absent('Inactive/non-exact/foreign marker group included'); $db->update('itematrset', $group, ['id = ?' => $group['id']]);
	}
	foreach([['value' => 'other'], ['uom' => 'kW']] as $change) {
		$db->update('itematr', $change, ['id = ?' => $markerId]); $expectRejected('BERGCOLD_ATTRIBUTE_OPT_IN'); $db->update('itematr', $marker, ['id = ?' => $markerId]);
	}
	foreach([[], ['description' => 'other'], ['title' => ' Auslegungsverfahren '], ['description' => 'BERGCOLD']] as $change) {
		$copy = array_replace($marker, $change); unset($copy['id']); $db->insert('itematr', $copy); $duplicate = (int)$db->lastInsertId();
		$expectRejected('BERGCOLD_ATTRIBUTE_OPT_IN'); $db->delete('itematr', ['id = ?' => $duplicate]);
	}
	$copy = $marker; unset($copy['id']); $copy['clientid'] = 200; $db->insert('itematr', $copy); $foreign = (int)$db->lastInsertId();
	$check(count($engine->compare($input)['candidates']) === 45, 'Foreign marker changed authorized selection'); $db->delete('itematr', ['id = ?' => $foreign]);
	$copy = $marker; unset($copy['id']); $copy['deleted'] = 1; $db->insert('itematr', $copy); $deleted = (int)$db->lastInsertId();
	$check(count($engine->compare($input)['candidates']) === 45, 'Deleted duplicate marker changed selection'); $db->delete('itematr', ['id = ?' => $deleted]);
	$find = static function($r) use ($sku) { foreach($r['candidates'] as $c) if($c['machine']['sku'] === $sku) return $c; throw new RuntimeException('Missing selected machine'); };
	$old = $find($baseline); $bytes = json_encode($old);
	$rows = array_values(array_filter($old['attribute_snapshot']['attributes'], fn($row) => $row['title'] === 'Auslegungsverfahren'));
	$check(count($rows) === 1 && $old['attribute_snapshot']['groups'][$rows[0]['atrsetid']]['title'] === 'Maschinenaufbau', 'Opt-in missing from evidence');
	$db->update('itematr', ['value' => 'bergcold'], ['id = ?' => $markerId]);
	$check($find($engine->compare($input))['attribute_snapshot']['sha256'] !== $old['attribute_snapshot']['sha256'] && json_encode($old) === $bytes, 'Marker not hashed or historical result changed');
	$db->update('itematr', $marker, ['id = ?' => $markerId]);
	// A product data file without markers, as every export, keeps them on 'replace' with ID, ordering, group and evidence;
	// a file naming one replaces the markers of its items too. The CSV import below still replaces exactly.
	require_once dirname(__DIR__, 2).'/vendor/autoload.php';
	$sheet = function(array $rows) use ($work) {
		$book = new PhpOffice\PhpSpreadsheet\Spreadsheet(); $sheet = $book->getActiveSheet(); $sheet->setTitle('Attribute');
		foreach(array_merge([['sku', 'set', 'title', 'description']], $rows) as $r => $row) foreach($row as $c => $value) $sheet->setCellValueExplicit(PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c + 1).($r + 1), (string)$value, 's');
		$file = $work.'/marker-replace.xlsx'; (new PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($file); $book->disconnectWorksheets();
		$parser = new Items_Service_ExcelImport(); $read = $parser->read($file, 'xlsx'); $map = $parser->mapping($read);
		$import = new Items_Service_WorkbookImport(); $preview = $import->process($read, $map, null, [], false, ['attributes' => 'replace']);
		$import->process($read, $map, $preview['fingerprint'], [], false, ['attributes' => 'replace']); return $preview;
	};
	$technicalRows = function(string $sku) use ($assignments) {
		[$compressor, $n, $circuits, $refrigerant] = $assignments[$sku]; $rows = [];
		foreach(['Verdichtermodell' => $compressor, 'Verdichteranzahl' => $n, 'Kältekreisläufe' => $circuits, 'Kältemittel' => $refrigerant, 'Aufstellung' => 'synthetic indoor'] as $title => $value) $rows[] = [$sku, 'Technische Daten', $title, $value];
		return $rows;
	};
	$technical = $technicalRows($sku);
	$stored = fn() => $db->fetchAll('SELECT a.*, g.ordering AS group_ordering, g.deleted AS group_deleted FROM itematr a LEFT JOIN itematrset g ON g.id = a.atrsetid WHERE a.clientid = 300 AND a.parentid = ? ORDER BY a.id', [$id]);
	$before = $find($engine->compare($input)); $rowsBefore = $stored();
	$preview = $sheet($technical);
	$check($preview['summary']['retainedAttributes'] === 1 && $preview['summary']['removedAttributes'] === 0 && $preview['retained'] === [['list' => 'attributes', 'sku' => $sku, 'titles' => ['Auslegungsverfahren']]], 'Replace preview did not name the kept marker: '.json_encode([$preview['summary'], $preview['retained']]));
	$check($stored() === $rowsBefore, 'Replacing without markers rewrote the marker or its group');
	$check($find($engine->compare($input))['attribute_snapshot']['sha256'] === $before['attribute_snapshot']['sha256'], 'Replacing without markers changed the evidence');
	$preview = $sheet(array_slice($technical, 0, 4));
	$kept = $db->fetchRow("SELECT * FROM itematr WHERE clientid = 300 AND parentid = ? AND title = 'Auslegungsverfahren' AND deleted = 0", [$id]);
	$markerGroup = $db->fetchRow('SELECT deleted, ordering FROM itematrset WHERE id = ?', [$marker['atrsetid']]);
	$check($preview['summary']['removedAttributes'] === 1 && $kept === $db->fetchRow('SELECT * FROM itematr WHERE id = ?', [$markerId]) && $markerGroup === ['deleted' => '0', 'ordering' => $group['ordering']], 'Partial replace without markers lost the marker or its group: '.json_encode($markerGroup));
	$check(count($engine->compare($input)['candidates']) === 45, 'Partial replace without markers ended the participation');
	$other = array_keys($items)[1];
	$sheet(array_merge($technical, [[$other, 'Maschinenaufbau', 'Auslegungsverfahren', 'bergcold']], $technicalRows($other)));
	// The count alone could also drop because the other item ends up with two markers, so the stored rows are checked.
	$markers = fn(int $item): int => (int)$db->fetchOne("SELECT COUNT(*) FROM itematr WHERE clientid = 300 AND parentid = ? AND title = 'Auslegungsverfahren' AND deleted = 0", [$item]);
	$check($markers($id) === 0 && $markers($items[$other]) === 1, 'Replace with a marker in the file kept the marker of another item: '.json_encode([$markers($id), $markers($items[$other])]));
	$absent('Replace with a marker in the file kept the marker of another item');
	bergcoldImportAttributes($assignments);
	$stream = fopen('php://temp', 'w+'); fwrite($stream, "sku,title,description,set\n".$sku.",Verdichtermodell,ATTR-COMP-A,Technische Daten\n"); rewind($stream);
	try { (new Items_Model_DbTable_Itematr())->importCsv($stream, ','); } finally { fclose($stream); }
	$absent('Full CSV import without marker retained old opt-in');
	bergcoldImportAttributes($assignments); bergcoldImportAttributes($assignments);
	$check(count($engine->compare($input)['candidates']) === 45 && count((new Items_Model_DbTable_Itematr())->getPositions($id)) === 6, 'Full CSV reimports duplicated or lost opt-in');
	return $limitIds;
})();
