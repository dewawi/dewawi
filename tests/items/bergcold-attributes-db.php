<?php

(function() use ($db, $service, $work, $root, $encode) {
	require_once __DIR__.'/fixtures/bergcold.php'; require_once __DIR__.'/fixtures/bergcold-attributes.php';
	$count = 0; $check = function($ok, $message) use (&$count) { $count++; if(!$ok) throw new RuntimeException($message); };
	$reject = function($call, $message) use ($check) { try { $call(); } catch(RuntimeException|InvalidArgumentException|DomainException $e) { $check(true, $message); return; } throw new RuntimeException('Expected rejection: '.$message); };
	foreach([[300, 0, 30], [301, 300, 31]] as [$owner, $parent, $user]) {
		$db->insert('client', ['id' => $owner, 'parentid' => $parent, 'company' => 'Synthetic attribute owner']);
		$db->insert('user', ['id' => $user, 'clientid' => $owner, 'password' => '', 'activated' => 1]);
		$db->insert('permission', ['userid' => $user, 'clientid' => $owner, 'items' => json_encode(['item' => ['view', 'edit'], 'technicaldataset' => ['view', 'import', 'review']])]);
	}
	technicalContext(30, 300); $permissions = $db->fetchOne('SELECT items FROM permission WHERE userid = 30');
	$article = function($sku, $model) use ($db) { $db->insert('item', ['clientid' => 300, 'catid' => 0, 'shopid' => 0, 'sku' => $sku, 'manufacturersku' => $model, 'title' => 'Synthetic '.$sku]); return (int)$db->lastInsertId(); };
	$compA = $article('ATTR-COMP-A', 'ATTR-OEM-A'); $compB = $article('ATTR-COMP-B', 'ATTR-OEM-B');
	$a = bergcoldPolynomial('fixture:attribute:a', '10', '2'); $a->data->model = 'ATTR-OEM-A';
	$b = bergcoldPolynomial('fixture:attribute:b', '20', '5'); $b->data->model = 'ATTR-OEM-B';
	$archiveA = bergcoldAttributeArchive($compA, $a); $archiveB = bergcoldAttributeArchive($compB, $b);
	$assignments = $items = [];
	foreach([['ARN', 1, 1, 15], ['SRS', 2, 1, 15], ['TGS', 4, 2, 10], ['TGS', 8, 4, 5]] as [$series, $n, $circuits, $quantity]) foreach(range(1, $quantity) as $i) {
		$sku = $series.'-ATTR-'.$n.'-'.$i; $items[$sku] = $article($sku, 'OEM-'.$sku); $assignments[$sku] = ['ATTR-COMP-A', $n, $circuits, 'fixture-fluid'];
	}
	bergcoldImportAttributes($assignments); $engine = new Items_Service_BergcoldAttributes();
	$input = ['required_cooling_kW' => '35', 'water_outlet_degC' => '10', 'ambient_degC' => '35'];
	$reject(fn() => $service->withBergcoldCatalog(function($owner, $evaluate) use ($archiveA, $db, $items) {
		$hash = $db->fetchOne('SELECT payload_sha256 FROM technicaldataset WHERE clientid = 300 AND dataset_key = ? AND revision = 1', [$archiveA['record']->dataset_key]);
		$catalog = bergcoldCatalog([['key' => $archiveA['record']->dataset_key, 'revision' => 1, 'sha256' => $hash]]); $catalog->ownerid = 200;
		$machine = $catalog->machines[0]; $machine->sku = array_key_first($items); $machine->manufacturersku = 'OEM-'.$machine->sku;
		$machine->compressors[0]->sku = 'ATTR-COMP-A'; $machine->compressors[0]->manufacturersku = 'ATTR-OEM-A'; $machine->compressors[0]->condition_set = 'Ausgewählte Bedingungen';
		$request = bergcoldRequest(); $request->machine_sku = $machine->sku; return $evaluate($catalog, $request);
	}), 'Batch evaluator foreign catalog owner');
	$state = function() use ($db) { $out = []; foreach(['item', 'itematr', 'itematrset', 'technicaldataset', 'shopinquirydata', 'quote', 'quotepos'] as $table) $out[$table] = $db->fetchAll('SELECT * FROM '.$table.' ORDER BY id'); return $out; };
	$before = $state(); $result = $engine->compare($input);
	$check(count($result['candidates']) === 45 && !$result['rejected'] && !$result['eligible'], '45-model attribute structure not calculable');
	$check($before === $state(), 'Read-only sizing changed application data');
	$bySku = static function($result, $sku) { foreach($result['candidates'] as $candidate) if($candidate['machine']['sku'] === $sku) return $candidate; throw new RuntimeException('Candidate missing: '.$sku); };
	foreach($assignments as $sku => [, $n, $circuits]) {
		$c = $bySku($result, $sku);
		$check($c['compressor_count'] === $n && $c['circuit_count'] === $circuits && $c['cooling_capacity_kW'] === 10.5 * $n && $c['power_input_kW'] === 2.5 * $n && $c['compressor_cop'] === 4.2, 'Counts or D3 sums differ: '.$sku);
		$check($c['attribute_snapshot']['kind'] === 'database_itematr_snapshot_v1' && $c['compressors']['compressor1']['curve']['condition_set'] === 'Ausgewählte Bedingungen' && $c['attribute_snapshot']['compressor']['archive']['revision'] === 1, 'Exact selected archive evidence missing');
	}
	$sku = array_key_first($items); $id = $items[$sku]; $old = $bySku($result, $sku); $oldBytes = json_encode($old);
	$proof = $old['attribute_snapshot']; $hash = $proof['sha256']; unset($proof['sha256']);
	$check(hash_equals($hash, hash('sha256', Items_Service_TechnicalJson::encode(json_decode(json_encode($proof))))), 'Database snapshot hash is not canonical');
	$change = $assignments; $change[$sku] = ['ATTR-COMP-B', 8, 4, 'fixture-fluid']; bergcoldImportAttributes($change);
	$updated = $bySku($engine->compare($input), $sku);
	$check($updated['compressor_count'] === 8 && $updated['cooling_capacity_kW'] === 164.0 && $updated['power_input_kW'] === 44.0 && $updated['attribute_snapshot']['sha256'] !== $old['attribute_snapshot']['sha256'], 'Updated attributes ignored or SKU prefix used as equipment rule');
	$check(json_encode($old) === $oldBytes, 'New calculation mutated earlier evidence');
	bergcoldImportAttributes($change); $repeated = $engine->compare($input);
	$check(count($repeated['candidates']) === 45 && count((new Items_Model_DbTable_Itematr())->getPositions($id)) === 6 && $bySku($repeated, $sku)['cooling_capacity_kW'] === 164.0, 'Repeated CSV import duplicated assignments');
	// An identical re-import writes nothing, so rows keep their IDs and the evidence stays the same.
	$check($bySku($repeated, $sku)['attribute_snapshot']['sha256'] === $updated['attribute_snapshot']['sha256'], 'Identical CSV re-import changed the attribute evidence');
	bergcoldImportAttributes($assignments);
	$expectRejected = function($reason) use ($engine, $input, $sku, $check) { $r = $engine->compare($input); $found = array_values(array_filter($r['rejected'], fn($row) => $row['sku'] === $sku)); $check(count($r['candidates']) === 44 && count($found) === 1 && in_array($reason, $found[0]['reasons'], true), 'Expected diagnostic '.$reason); };
	$attribute = function($title) use ($db, $id) { return $db->fetchRow('SELECT * FROM itematr WHERE clientid = 300 AND parentid = ? AND title = ? AND deleted = 0', [$id, $title]); };
	$limitIds = require __DIR__.'/bergcold-discovery-db.php';
	$refrigerant = $attribute('Kältemittel'); $rowId = (int)$refrigerant['id'];
	foreach([['description' => 'R410A'], ['description' => ''], ['value' => 'conflict'], ['deleted' => 1], ['itemid' => $compA], ['atrsetid' => 999999]] as $delta) {
		$db->update('itematr', $delta, ['id = ?' => $rowId]);
		$reason = isset($delta['deleted']) ? 'BERGCOLD_ATTRIBUTE_MISSING' : (isset($delta['itemid']) || isset($delta['atrsetid']) ? 'BERGCOLD_ATTRIBUTE_BINDING' : (isset($delta['description']) && $delta['description'] === 'R410A' ? 'BERGCOLD_ATTRIBUTE_REFRIGERANT' : 'BERGCOLD_ATTRIBUTE_VALUE'));
		$expectRejected($reason); $db->update('itematr', $refrigerant, ['id = ?' => $rowId]);
	}
	$duplicate = $refrigerant; unset($duplicate['id']); $db->insert('itematr', $duplicate); $extra = (int)$db->lastInsertId(); $expectRejected('BERGCOLD_ATTRIBUTE_DUPLICATE'); $db->delete('itematr', ['id = ?' => $extra]);
	$group = (int)$refrigerant['atrsetid']; $db->update('itematrset', ['clientid' => 200], ['id = ?' => $group]); $expectRejected('BERGCOLD_ATTRIBUTE_BINDING'); $db->update('itematrset', ['clientid' => 300], ['id = ?' => $group]);
	$groupRow = $db->fetchRow('SELECT * FROM itematrset WHERE id = ?', [$group]); $db->update('itematrset', ['description' => str_repeat('x', 40000)], ['id = ?' => $group]); $expectRejected('BERGCOLD_ATTRIBUTE_SIZE'); $db->update('itematrset', ['description' => $groupRow['description']], ['id = ?' => $group]);
	$qty = $attribute('Verdichteranzahl');
	foreach(['0', '-1', '2.5', '101', 'NaN'] as $bad) { $db->update('itematr', ['description' => $bad], ['id = ?' => $qty['id']]); $expectRejected('BERGCOLD_ATTRIBUTE_COUNT'); }
	$db->update('itematr', $qty, ['id = ?' => $qty['id']]);
	$circuits = $attribute('Kältekreisläufe'); $db->update('itematr', ['description' => '2'], ['id = ?' => $circuits['id']]); $expectRejected('BERGCOLD_ATTRIBUTE_COUNT'); $db->update('itematr', $circuits, ['id = ?' => $circuits['id']]);
	$compressorAttr = $attribute('Verdichtermodell'); $db->update('itematr', ['description' => 'FOREIGN-COMP'], ['id = ?' => $compressorAttr['id']]);
	$db->insert('item', ['clientid' => 200, 'catid' => 0, 'shopid' => 0, 'sku' => 'FOREIGN-COMP', 'manufacturersku' => 'FOREIGN']); $expectRejected('BERGCOLD_ATTRIBUTE_COMPRESSOR'); $db->update('itematr', $compressorAttr, ['id = ?' => $compressorAttr['id']]);
	// A key identifies a field (Items_Service_AttributeIdentity::field): keys alone leave the evidence as it was, as a snapshot
	// holds no keys; renamed fields with their keys size alike; a field twice, by key and by title, is refused; the opt-in
	// stays internal by its key.
	$baseline = $bySku($engine->compare($input), $sku); $keyed = [];
	foreach(['Auslegungsverfahren' => 'auslegungsverfahren', 'Verdichtermodell' => 'verdichtermodell', 'Verdichteranzahl' => 'verdichteranzahl', 'Kältekreisläufe' => 'kaeltekreislaeufe', 'Kältemittel' => 'kaeltemittel'] as $title => $key) {
		$keyed[$title] = $attribute($title); $db->update('itematr', ['attrkey' => $key], ['id = ?' => $keyed[$title]['id']]);
	}
	$withKeys = $bySku($engine->compare($input), $sku);
	$check($withKeys['attribute_snapshot']['sha256'] === $baseline['attribute_snapshot']['sha256'] && !array_key_exists('attrkey', $withKeys['attribute_snapshot']['attributes'][0]), 'A key entered the attribute evidence');
	foreach($keyed as $title => $row) $db->update('itematr', ['title' => 'Renamed '.$title], ['id = ?' => $row['id']]);
	$renamed = $engine->compare($input); $moved = $bySku($renamed, $sku);
	$check(count($renamed['candidates']) === 45 && !$renamed['rejected'] && $moved['compressor_count'] === $baseline['compressor_count'] && $moved['circuit_count'] === $baseline['circuit_count'] && $moved['cooling_capacity_kW'] === $baseline['cooling_capacity_kW'] && $moved['attribute_snapshot']['compressor'] === $baseline['attribute_snapshot']['compressor'], 'A renamed attribute with its key changed the sizing');
	$twice = $keyed['Verdichteranzahl']; unset($twice['id'], $twice['activekey']); $twice['attrkey'] = null; $twice['instancekey'] = null; $db->insert('itematr', $twice); $extra = (int)$db->lastInsertId();
	$expectRejected('BERGCOLD_ATTRIBUTE_DUPLICATE'); $db->delete('itematr', ['id = ?' => $extra]);
	$optIn = (int)$keyed['Auslegungsverfahren']['id']; $db->update('itematr', ['visibility' => 'public'], ['id = ?' => $optIn]);
	$shown = $db->fetchRow('SELECT title, attrkey, visibility FROM itematr WHERE id = ?', [$optIn]);
	$check(!Items_Service_AttributeVisibility::visible('website', $shown) && !Items_Service_AttributeVisibility::visible('website', array_diff_key($shown, ['visibility' => true])) && Items_Service_AttributeVisibility::visible('internal', $shown), 'A renamed sizing opt-in became public');
	$check((int)$db->fetchOne('SELECT COUNT(*) FROM itematr a WHERE a.id = ? AND '.Items_Service_AttributeVisibility::where('website', 'a', null), [$optIn]) === 0, 'The SQL visibility showed a renamed sizing opt-in');
	foreach($keyed as $row) { unset($row['activekey']); $db->update('itematr', $row, ['id = ?' => $row['id']]); }
	$check($bySku($engine->compare($input), $sku)['attribute_snapshot']['sha256'] === $baseline['attribute_snapshot']['sha256'], 'Restored attributes changed the evidence');
	$duplicateItem = $article($sku, 'OEM-'.$sku); $r = $engine->compare($input); $check(count($r['candidates']) === 44, 'Ambiguous machine SKU chosen'); $db->delete('item', ['id = ?' => $duplicateItem]);
	$db->update('item', ['deleted' => 1], ['id = ?' => $id]); $check(count($engine->compare($input)['candidates']) === 44, 'Deleted machine sized'); $db->update('item', ['deleted' => 0], ['id = ?' => $id]);
	$files = new Items_Service_TechnicalFiles(); $dir = BASE_PATH.'/files/items/'.(new DEEC_Directory())->getUrl($compA, 300).'/technical';
	$activeBytes = file_get_contents($dir.'/active.json'); unlink($dir.'/active.json'); $missing = $engine->compare($input);
	$check(!$missing['candidates'] && count(array_filter($missing['rejected'], fn($row) => $row['reasons'] === ['BERGCOLD_ATTRIBUTE_ACTIVE'])) === 45, 'Missing active revision lost its diagnostic or silently fell back'); file_put_contents($dir.'/active.json', $activeBytes);
	$next = bergcoldAttributeArchive($compA, unserialize(serialize($a))); $files->activate($archiveA['reference']);
	$check($bySku($engine->compare($input), $sku)['attribute_snapshot']['compressor']['archive']['revision'] === 1, 'Newest archive chosen over explicit active revision');
	$files->activate($next['reference']); $new = $bySku($engine->compare($input), $sku);
	$check($new['attribute_snapshot']['compressor']['archive']['revision'] === 2 && $new['selection_sha256'] !== $old['selection_sha256'], 'Changed active revision ignored');
	$files->activate($archiveA['reference']);
	$poly = $db->fetchRow('SELECT * FROM technicaldataset WHERE clientid = 300 AND dataset_key = ? AND revision = 1', [$archiveA['record']->dataset_key]);
	$db->update('technicaldataset', ['revision' => 99], ['id = ?' => $poly['id']]); $check(!$engine->compare($input)['candidates'], 'Missing registered active revision silently substituted'); $db->update('technicaldataset', ['revision' => 1], ['id = ?' => $poly['id']]);
	$db->update('technicaldataset', ['payload_sha256' => str_repeat('0', 64)], ['id = ?' => $poly['id']]); $check(!$engine->compare($input)['candidates'], 'Conflicting registered hash used'); $db->update('technicaldataset', ['payload_sha256' => $poly['payload_sha256']], ['id = ?' => $poly['id']]);
	$db->update('technicaldataset', ['status' => 'withdrawn'], ['id = ?' => $poly['id']]); $check(!$engine->compare($input)['candidates'], 'Withdrawn polynomial calculated'); $db->update('technicaldataset', ['status' => 'draft'], ['id = ?' => $poly['id']]);
	$path = $dir.'/r1/source.json'; $original = file_get_contents($path); chmod($path, 0644); file_put_contents($path, 'changed source'); $check(!$engine->compare($input)['candidates'], 'Corrupt archive original accepted'); file_put_contents($path, $original); chmod($path, 0444);
	$raw = unserialize(serialize($a)); $raw->data->condition_set = 'Standardbedingungen';
	$source = dirname($dir).'/standard.json'; file_put_contents($source, $encode((object)['format' => 'dewawi-technical-import', 'format_version' => 1, 'datasets' => [$raw]]));
	$p = $files->preview($compA, 'standard.json'); $standard = $files->create($compA, 'standard.json', 'compressor_polynomial', hash('sha256', $encode($p))); $files->activate($standard);
	$check(!$engine->compare($input)['candidates'] && str_contains(json_encode($engine->compare($input)['rejected']), 'BERGCOLD_ATTRIBUTE_CONDITION'), 'Wrong condition set silently substituted'); $files->activate($archiveA['reference']);
	// A real two-sheet synthetic XLS must select selected conditions, never the first sheet.
	require_once $root.'/vendor/autoload.php'; require_once __DIR__.'/fixtures/danfoss.php';
	$dirB = BASE_PATH.'/files/items/'.(new DEEC_Directory())->getUrl($compB, 300); writeSyntheticDanfoss($dirB.'/source.xls', 'ATTR-OEM-B', 'R454B');
	$p = $files->preview($compB, 'source.xls'); $xls = $files->create($compB, 'source.xls', 'compressor_polynomial', hash('sha256', $encode($p))); $files->activate($xls);
	$xlsAssignments = $assignments; $xlsAssignments[$sku] = ['ATTR-COMP-B', 1, 1, 'R454B']; bergcoldImportAttributes($xlsAssignments);
	$expected = (new Items_Service_CompressorPolynomial())->evaluate($p->datasets[1], (object)['Te_degC' => '5', 'Tc_degC' => '50', 'temperature_unit' => 'degC']);
	$actual = $bySku($engine->compare($input), $sku);
	$check($actual['cooling_capacity_kW'] === $expected['quantities']['cooling_capacity']['normalized']['value'] && str_ends_with($actual['compressors']['compressor1']['package']['dataset_key'], ':selected'), 'Danfoss XLS selected dataset differs from D3');
	$files->activate($archiveB['reference']); bergcoldImportAttributes($assignments);
	$reject(fn() => $engine->compare(array_replace($input, ['water_outlet_degC' => 'NaN'])), 'Invalid temperatures');
	foreach(['view', 'import'] as $action) { $p = json_decode($permissions, true); $p['technicaldataset'] = array_values(array_diff($p['technicaldataset'], [$action])); $db->update('permission', ['items' => json_encode($p)], 'userid = 30'); $reject(fn() => $engine->compare($input), 'Missing technical '.$action); }
	$db->update('permission', ['items' => $permissions], 'userid = 30');
	technicalContext(31, 301, 300); $check(count($engine->compare($input)['candidates']) === 45, 'Authorized parent-child access lost');
	technicalContext(31, 301); $check(!$engine->compare($input)['candidates'], 'Unshared child sees parent attributes');
	technicalContext(20, 200); $check(!$engine->compare($input)['candidates'], 'Other tenant sees attributes');
	technicalContext(30, 300); Zend_Auth::getInstance()->clearIdentity(); $reject(fn() => $engine->compare($input), 'Guest'); technicalContext(30, 300);
	Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => 120, 'clientid' => 300], [], ['catalog', 'inquiry'])); $reject(fn() => $engine->compare($input), 'Public site access'); technicalContext(30, 300);
	$check(json_encode($old) === $oldBytes, 'Historical evidence changed during updates/reimports');
	require __DIR__.'/bergcold-attribute-public-db.php';
	// Relations of the first machine for the technical comparison of the item page: a confirmed successor, an alternative,
	// an unconfirmed replacement and an accessory, which is not compared.
	$machines = array_values($items); $relations = [];
	foreach([[1, 'successor', 1], [2, 'alternative', 0], [3, 'replacement', 0], [4, 'accessory', 0]] as [$n, $type, $approved]) {
		$db->insert('itemrelation', ['clientid' => 300, 'itemid' => $id, 'relateditemid' => $machines[$n], 'type' => $type, 'approved' => $approved, 'approvedby' => $approved ? 30 : null, 'approvedtime' => $approved ? date('Y-m-d H:i:s') : null, 'created' => date('Y-m-d H:i:s')]);
		$relations[$type] = $machines[$n];
	}
	// Similar items leave these related ones out.
	$relatedSkus = array_map(fn($n) => array_search($machines[$n], $items, true), [1, 2, 3, 4]);
	file_put_contents($work.'/bergcold-attributes.json', json_encode(['itemid' => $id, 'compid' => $compA, 'ownerid' => 300, 'userid' => 30, 'limit_ids' => $limitIds, 'relations' => $relations, 'sku' => array_search($id, $items, true), 'related_skus' => $relatedSkus]));
	technicalContext(); echo "PASS: $count attribute-backed BERGCOLD checks (45 synthetic models, actual CSV import, 1/2/4/8 compressors, archives, revisions, conditions, history and isolation)\n";
})();
