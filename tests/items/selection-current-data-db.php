<?php

// Regular database configurations follow current article, attribute and active curve data of their explicitly selected machines.
// An unusable machine is excluded with a reason; it returns automatically once corrected. Nothing outside the selection is added.
if(!function_exists('selectionAttributeCsv')) {
	// Exports the current attribute rows in the regular attribute import format (sku;set;title;value;description;uom).
	function selectionAttributeCsv(Zend_Db_Adapter_Abstract $db, array $ids): string
	{
		$stream = fopen('php://temp', 'w+'); fputcsv($stream, ['sku', 'set', 'title', 'value', 'description', 'uom'], ';', '"', '');
		$rows = $db->fetchAll('SELECT i.sku, COALESCE(g.title, \'\') AS settitle, a.title, a.value, a.description, a.uom FROM itematr a JOIN item i ON i.id = a.parentid LEFT JOIN itematrset g ON g.id = a.atrsetid AND g.deleted = 0 WHERE a.parentid IN ('.implode(',', array_map('intval', $ids)).') AND a.deleted = 0 ORDER BY a.parentid, a.atrsetid, a.ordering, a.id');
		foreach($rows as $row) fputcsv($stream, [$row['sku'], $row['settitle'], $row['title'], (string)$row['value'], (string)$row['description'], (string)$row['uom']], ';', '"', '');
		rewind($stream); $csv = stream_get_contents($stream); fclose($stream); return $csv;
	}
	function selectionAttributeImport(Zend_Db_Adapter_Abstract $db, string $csv): array
	{
		$stream = fopen('php://temp', 'w+'); fwrite($stream, $csv); rewind($stream);
		try { return (new Items_Model_DbTable_Itematr(['db' => $db]))->setClientId(500)->importCsv($stream, ';'); } finally { fclose($stream); }
	}
}

(function() use ($db,$adminSite,$formId,$mapping,$loadForm,$scope,$adapter,$check,$reject,$service,$input,$enabled,$load,$values,$ids,$all,$items,$originals,$store,$key) {
	technicalContext(50,500); $service->save($adminSite,$enabled,$load()['sha256']); $saved = $load();
	$history = $store->history(500,$adminSite,$formId,$key); $form = $loadForm($formId); $reference = $mapping($formId); $m = $reference;
	$point = ['water_outlet_degC' => '7','ambient_degC' => '35','required_cooling_kW' => '100'];
	// Many sequential checks of one site: start each request with an empty synthetic rate-limit window (tested separately).
	$ip = 0; $next = function() use (&$ip) { $_SERVER['REMOTE_ADDR'] = '203.0.113.'.(++$ip % 250 + 1); array_map('unlink',glob(BASE_PATH.'/cache/submission-rate/*.json') ?: []); };
	$skus = $db->fetchPairs('SELECT sku, id FROM item WHERE clientid = 500 AND id IN ('.implode(',', array_map('intval', $ids)).')');
	$top = fn(array $result) => array_map(fn($c) => [$c['machine']['sku'],$c['cooling_capacity_kW']],$result['candidates']);
	$expected = [['ZZZ-SELECTION-00',100.1312326],['ZZZ-SELECTION-01',100.1312326],['ZZZ-SELECTION-02',100.1312326]];
	$compare = function(string $choice = '') use ($scope,$adminSite,$adapter,$reference,$point,$next) { $scope(500,$adminSite); $next(); return $adapter->compare($reference,$point,$choice); };
	$state = function() use ($scope,$adminSite,$reference,$point,$next) {
		$scope(500,$adminSite); $next();
		return (new Items_Service_TechnicalDataset())->withPublishedBergcold($reference,$point,fn($publication) => ['ready' => array_column($publication->assignments(),'sku'),'unavailable' => array_column($publication->unavailable(),null,'itemid')]);
	};
	$inquiry = fn(string $choice) => array_replace($values,[$m['water_field'] => '7',$m['ambient_field'] => '35',$m['capacity_field'] => '100',$m['item_field'] => $choice]);
	$submit = function(string $choice) use ($scope,$adminSite,$adapter,$form,$inquiry,$next) { $scope(500,$adminSite); $next(); $values = $inquiry($choice); return $adapter->submit($form,$values,$values,bin2hex(random_bytes(16))); };
	$admin = function() use ($service,$adminSite,$formId) { technicalContext(50,500); return $service->options($adminSite,$formId); };
	$numeric = function(array $evaluations): string {
		$out = [];
		foreach($evaluations as $sku => $e) {
			if(isset($e['rejected'])) { $out[$sku] = ['rejected' => $e['rejected']]; continue; }
			$instances = [];
			foreach($e['compressors'] as $instance => $i) $instances[$instance] = ['region' => $i['evaluation']['operating_region'],'reasons' => $i['evaluation']['reasons'],'violations' => $i['evaluation']['violations'],'status' => $i['evaluation']['status'],'calculation' => $i['evaluation']['calculation'],'model' => $i['evaluation']['curve']['model']];
			$out[$sku] = ['status' => $e['status'],'sums' => $e['compressor_sums'],'reasons' => $e['reasons'],'violations' => $e['violations'],'instances' => $instances];
		}
		return hash('sha256',json_encode($out,JSON_PRESERVE_ZERO_FRACTION));
	};
	$digest = 'c2369357729d02529eac4bf48a60fbdd663afce587bdb5858a6d2253627d9d6b';
	$unchanged = function(string $message) use ($load,$saved,$loadForm,$formId,$form,$store,$adminSite,$key,$history,$check) {
		$check($load()['sha256'] === $saved['sha256'] && $loadForm($formId)['fields'] === $form['fields'] && $store->history(500,$adminSite,$formId,$key) === $history,$message);
	};

	$base = $compare(); $choices = array_column(array_map(fn($c) => ['sku' => $c['machine']['sku'],'choice' => $c['choice']],$base['candidates']),'choice','sku');
	$scope(500,$adminSite); $next(); $check($top($base) === $expected && $numeric($all($reference,$point)) === $digest,'Current configuration changed the 45-machine reference');
	$first = $submit($choices['ZZZ-SELECTION-01']); $firstEvidence = $db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?',[$first['id']]);
	$check($first['inserted'],'Current recommendation could not be submitted');

	// Prices and descriptions are used without re-saving. A changed price is customer-relevant: only that machine's choice is renewed.
	if(!$db->fetchOne('SELECT id FROM currency WHERE clientid = 500 AND code = ? AND deleted = 0',['EUR'])) $db->insert('currency',['code' => 'EUR','name' => 'Synthetic Euro','symbol' => 'EUR','clientid' => 500,'ordering' => 0]);
	$price = $db->fetchRow('SELECT price, currency, shopdescriptionshort FROM item WHERE id = ?',[$skus['ZZZ-SELECTION-00']]);
	$db->update('item',['price' => '23456.70','currency' => 'EUR','shopdescriptionshort' => '<p>Updated synthetic description</p>'],['id = ?' => $skus['ZZZ-SELECTION-00']]);
	$priced = $compare($choices['ZZZ-SELECTION-00']);
	$check($top($priced) === $expected && (float)$priced['candidates'][0]['base_price'] === 23456.7 && $priced['invalid'] && $priced['selected'] === null,'Changed price not shown or old price choice kept: '.json_encode([$top($priced),$priced['candidates'][0]['base_price'] ?? null,$priced['invalid'],$priced['selected'] === null]));
	$check($compare($choices['ZZZ-SELECTION-01'])['selected']['machine']['sku'] === 'ZZZ-SELECTION-01','Price change of another machine invalidated an unaffected choice');
	$reject(fn() => $submit($choices['ZZZ-SELECTION-00']),'Submission stored a price the visitor did not see');
	$db->update('item',['shopdescriptionshort' => '<p>Second synthetic description</p>'],['id = ?' => $skus['ZZZ-SELECTION-00']]);
	$renewed = $priced['candidates'][0]['choice'];
	$check($compare($renewed)['selected']['machine']['sku'] === 'ZZZ-SELECTION-00','Description-only change invalidated a choice');
	$db->update('item',['price' => $price['price'],'currency' => $price['currency'],'shopdescriptionshort' => $price['shopdescriptionshort']],['id = ?' => $skus['ZZZ-SELECTION-00']]);
	$check($compare($choices['ZZZ-SELECTION-00'])['selected']['machine']['sku'] === 'ZZZ-SELECTION-00','Restored price did not restore the original choice');
	$unchanged('Price maintenance required a new configuration revision');
	echo "PASS: current prices and descriptions without re-saving; changed price renews only the affected choice\n";

	// An identical attribute re-import through the regular importer writes nothing: all 45 machines keep their row and group IDs.
	$in = implode(',', array_map('intval', $ids));
	$stored = fn() => [$db->fetchAll('SELECT * FROM itematr WHERE parentid IN ('.$in.') ORDER BY id'), $db->fetchAll('SELECT * FROM itematrset WHERE parentid IN ('.$in.') ORDER BY id')];
	$snapshot = fn(array $submitted) => json_decode($db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?',[$submitted['id']]),true)['_selection']['bergcold_public']['evidence']['attribute_snapshot'];
	$previous = $submit($choices['ZZZ-SELECTION-00']); $before = $stored();
	$check($previous['inserted'] && count($before[0]) > 45 * 5,'Submission before re-import failed');
	technicalContext(50,500); $csv = selectionAttributeCsv($db,$ids); $imported = selectionAttributeImport($db,$csv);
	$check($imported['unchanged'] === count(array_filter($before[0], fn($row) => !$row['deleted'])) && $imported['created'] === 0 && $stored() === $before,'Identical re-import wrote attribute rows or groups: '.json_encode($imported));
	$reimported = $compare($choices['ZZZ-SELECTION-00']);
	$scope(500,$adminSite); $next(); $check($top($reimported) === $expected && $reimported['selected']['machine']['sku'] === 'ZZZ-SELECTION-00' && $numeric($all($reference,$point)) === $digest,'Identical re-import changed results or invalidated the choice');
	$after = $submit($choices['ZZZ-SELECTION-00']);
	$check($after['inserted'] && $snapshot($after) === $snapshot($previous),'Identical re-import changed the attribute evidence');
	$options = $admin();
	$check($options['status'] === 'enabled' && $options['summary'] === ['selected' => 45,'ready' => 45,'unavailable' => 0],'Identical re-import required an operator decision');
	$unchanged('Identical re-import created a configuration revision');
	echo "PASS: identical attribute re-import keeps IDs, results, choices, status and the same attribute evidence\n";

	// A row saved outside the import (no item SKU or item ID) keeps its ID on re-import and gets both filled in, the machine
	// stays selectable, and the next re-import writes nothing.
	$ui = $db->fetchRow("SELECT id, sku, itemid FROM itematr WHERE parentid = ? AND title = 'Verdichteranzahl' AND deleted = 0",[$skus['ZZZ-SELECTION-00']]);
	$db->update('itematr',['sku' => null,'itemid' => null],['id = ?' => $ui['id']]);
	technicalContext(50,500); selectionAttributeImport($db,$csv);
	$filled = $db->fetchRow('SELECT sku, itemid, deleted FROM itematr WHERE id = ?',[$ui['id']]);
	$active = fn(array $rows) => array_column(array_filter($rows, fn($row) => !$row['deleted']), 'id');
	$check($filled === ['sku' => $ui['sku'],'itemid' => $ui['itemid'],'deleted' => '0'] && $active($stored()[0]) === $active($before[0]) && $stored()[1] === $before[1],'Row without item SKU or item ID was replaced or not filled: '.json_encode($filled));
	$filledState = $stored();
	technicalContext(50,500); selectionAttributeImport($db,$csv);
	$check($stored() === $filledState,'Filled row was written again');
	$refilled = $compare($choices['ZZZ-SELECTION-00']);
	$scope(500,$adminSite); $next(); $check($top($refilled) === $expected && $refilled['selected']['machine']['sku'] === 'ZZZ-SELECTION-00' && $numeric($all($reference,$point)) === $digest,'Filled row changed results or invalidated the choice');
	echo "PASS: a row without item SKU or item ID keeps its ID, is filled in once and the machine stays selectable\n";

	// Unrelated attributes are ignored; a relevant change is revalidated and used.
	$db->insert('itematrset',['parentid' => $skus['ZZZ-SELECTION-00'],'title' => 'Synthetic acoustics','clientid' => 500]); $group = (int)$db->lastInsertId();
	$db->insert('itematr',['parentid' => $skus['ZZZ-SELECTION-00'],'itemid' => $skus['ZZZ-SELECTION-00'],'atrsetid' => $group,'title' => 'Schalldruckpegel','description' => '62 dB(A)','clientid' => 500]);
	$check($compare($choices['ZZZ-SELECTION-00'])['selected']['machine']['sku'] === 'ZZZ-SELECTION-00','Irrelevant attribute invalidated a choice');
	$count = $db->fetchRow("SELECT id, description FROM itematr WHERE parentid = ? AND title = 'Verdichteranzahl' AND deleted = 0",[$skus['ZZZ-SELECTION-00']]);
	$db->update('itematr',['description' => (string)((int)$count['description'] + 1)],['id = ?' => $count['id']]);
	$scope(500,$adminSite); $next(); $changed = $all($reference,$point)['ZZZ-SELECTION-00'];
	$check(count($changed['compressors']) === (int)$count['description'] + 1 && !in_array('ZZZ-SELECTION-00',array_column(array_column($compare()['candidates'],'machine'),'sku'),true),'Relevant compressor count change not used');
	$check($compare($choices['ZZZ-SELECTION-00'])['invalid'] && $compare($choices['ZZZ-SELECTION-01'])['selected'] !== null,'Relevant change of one machine affected other choices');
	$db->update('itematr',['description' => $count['description']],['id = ?' => $count['id']]);
	echo "PASS: unrelated attributes ignored; relevant attribute change revalidated and used immediately\n";

	// Contradictory data excludes only that machine with a reason; correction includes it again automatically.
	$refrigerant = $db->fetchRow("SELECT id, description FROM itematr WHERE parentid = ? AND title = 'Kältemittel' AND deleted = 0",[$skus['ZZZ-SELECTION-00']]);
	$db->update('itematr',['description' => 'R-SYNTHETIC'],['id = ?' => $refrigerant['id']]);
	$current = $state(); $result = $compare($choices['ZZZ-SELECTION-00']);
	$check(count($current['ready']) === 44 && $current['unavailable'][$skus['ZZZ-SELECTION-00']]['reasons'] === ['BERGCOLD_ATTRIBUTE_REFRIGERANT'] && !in_array('ZZZ-SELECTION-00',array_column(array_column($result['candidates'],'machine'),'sku'),true) && count($result['candidates']) === 3 && $result['invalid'],'Contradictory refrigerant not isolated to its machine');
	$reject(fn() => $submit($choices['ZZZ-SELECTION-00']),'Unavailable machine stored');
	$options = $admin();
	$check($options['status'] === 'partial' && $options['summary'] === ['selected' => 45,'ready' => 44,'unavailable' => 1] && $options['diagnostics'][$skus['ZZZ-SELECTION-00']]['reasons'] === ['BERGCOLD_ATTRIBUTE_REFRIGERANT'],'Administration lacks the unavailable machine and reason');
	$db->update('itematr',['description' => $refrigerant['description']],['id = ?' => $refrigerant['id']]);
	$check($top($compare()) === $expected && count($state()['ready']) === 45 && $admin()['status'] === 'enabled','Corrected machine not included again automatically');
	echo "PASS: contradictory attribute excludes one machine with reason; automatic re-inclusion after correction\n";

	// Unavailable, blocked or deleted machines are skipped; machines outside the explicit selection are never added.
	foreach([['shopenabled' => 0],['deleted' => 1],['clientid' => 200]] as $change) {
		$old = $db->fetchRow('SELECT shopenabled, deleted, clientid FROM item WHERE id = ?',[$skus['ZZZ-SELECTION-01']]);
		$db->update('item',$change,['id = ?' => $skus['ZZZ-SELECTION-01']]);
		$current = $state();
		$check(count($current['ready']) === 44 && $current['unavailable'][$skus['ZZZ-SELECTION-01']]['reasons'] === ['SELECTION_ITEM_UNAVAILABLE'] && !in_array('ZZZ-SELECTION-01',array_column(array_column($compare()['candidates'],'machine'),'sku'),true),'Blocked machine offered: '.key($change));
		$db->update('item',$old,['id = ?' => $skus['ZZZ-SELECTION-01']]);
	}
	$source = $db->fetchRow('SELECT * FROM item WHERE id = ?',[$skus['ZZZ-SELECTION-00']]); unset($source['id']);
	$db->insert('item',array_replace($source,['sku' => 'ZZZ-SELECTION-AA','manufacturersku' => 'ZZZ-SELECTION-AA'])); $copy = (int)$db->lastInsertId();
	technicalContext(50,500); selectionAttributeImport($db,str_replace('ZZZ-SELECTION-00;','ZZZ-SELECTION-AA;',selectionAttributeCsv($db,[$skus['ZZZ-SELECTION-00']])));
	$current = $state();
	$check(count($current['ready']) === 45 && !in_array('ZZZ-SELECTION-AA',$current['ready'],true) && !isset($current['unavailable'][$copy]),'Machine outside the explicit selection added automatically');
	$db->update('item',['deleted' => 1],['id = ?' => $copy]);
	echo "PASS: blocked, deleted and foreign machines skipped; unselected opt-in machine never added\n";

	// The explicitly active curve revision is used without re-saving; a missing or withdrawn curve affects only its machines.
	$files = new Items_Service_TechnicalFiles(); $model = array_key_first($items); $compressor = $items[$model]; technicalContext(50,500); $active = $files->active($compressor);
	$compressorSku = $db->fetchOne('SELECT sku FROM item WHERE id = ?',[$compressor]); $dependent = [];
	foreach($saved['payload']->catalog->catalog->machines as $machine) if($machine->compressors[0]->sku === $compressorSku) $dependent[] = $machine->sku;
	$check($dependent && count($dependent) < 45,'Synthetic curve fixture has no shared dependent machines');
	$archive = $files->read($originals[$model]['reference']); $envelope = null;
	foreach($archive->datasets as $record) if((Items_Service_DanfossPolynomial::CONDITION_SETS[$record->data->condition_set ?? ''] ?? null) === 'selected') $envelope = $record->data->operating_envelope;
	$files->activate($originals[$model]['reference']);
	$current = $state(); $scope(500,$adminSite); $next(); $evaluations = $all($reference,$point);
	foreach($dependent as $sku) {
		if($envelope === null) $check(!in_array($sku,$current['ready'],true) && $current['unavailable'][$skus[$sku]]['reasons'] === ['operating_envelope_missing'],'Activated revision without public envelope not isolated: '.$sku);
		else $check($evaluations[$sku]['compressors']['compressor1']['evaluation']['package']['revision'] === $originals[$model]['reference']->revision,'Activated curve revision not used: '.$sku);
	}
	$check(count($current['ready']) === 45 - ($envelope === null ? count($dependent) : 0) && $current['ready'] === array_values(array_filter($current['ready'],fn($sku) => $envelope !== null || !in_array($sku,$dependent,true))),'Curve revision change affected unrelated machines');
	technicalContext(50,500); $files->activate($active);
	$path = BASE_PATH.'/files/items/'.(new DEEC_Directory())->getUrl($compressor,500).'/technical/active.json'; $bytes = file_get_contents($path); unlink($path);
	$current = $state(); $result = $compare();
	$check(count($current['ready']) === 45 - count($dependent) && $current['unavailable'][$skus[$dependent[0]]]['reasons'] === ['BERGCOLD_ATTRIBUTE_ACTIVE'] && count($result['candidates']) === 3,'Missing active curve not isolated to dependent machines');
	file_put_contents($path,$bytes);
	$withdrawn = $db->fetchRow('SELECT id, status FROM technicaldataset WHERE clientid = 500 AND dataset_key = ? AND revision = ?',[$saved['payload']->catalog->catalog->machines[array_search($dependent[0],array_column($saved['payload']->catalog->catalog->machines,'sku'),true)]->compressors[0]->polynomial->dataset_key,$active->revision]);
	$db->update('technicaldataset',['status' => 'withdrawn'],['id = ?' => $withdrawn['id']]);
	$current = $state();
	$check(count($current['ready']) === 45 - count($dependent) && $current['unavailable'][$skus[$dependent[0]]]['reasons'] === ['revision_withdrawn'],'Withdrawn curve not isolated to dependent machines');
	$db->update('technicaldataset',['status' => $withdrawn['status']],['id = ?' => $withdrawn['id']]);
	$scope(500,$adminSite); $next(); $check(count($state()['ready']) === 45 && $numeric($all($reference,$point)) === $digest,'Restored curve not included again with identical results');
	echo 'PASS: active curve revision used without re-saving; missing/withdrawn curve isolated to '.count($dependent)." dependent machines and restored automatically\n";

	// Regular configurations have no explicit rights restriction; public-use prohibitions still apply per record.
	$scope(500,$adminSite);
	$rules = Shops_Service_BergcoldPublication::with($reference,fn($publication) => [$publication->recordReason((object)['source' => (object)['sha256' => str_repeat('a',64)],'data' => (object)['operating_envelope' => (object)['vertices' => []]]]),$publication->recordReason((object)['source' => (object)['sha256' => str_repeat('a',64)],'import_context' => (object)['production_import_allowed' => false],'data' => (object)['operating_envelope' => (object)['vertices' => []]]])]);
	$check($rules === [null,'source_public_use_prohibited'],'Regular public-use rules changed');
	$check($db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?',[$first['id']]) === $firstEvidence,'Article maintenance changed stored inquiry evidence');
	$unchanged('Article maintenance changed the configuration history');
	echo "PASS: stored inquiry evidence and configuration history unchanged by article, attribute and curve maintenance\n";
	technicalContext(50,500); $service->save($adminSite,$input,$load()['sha256']);
})();
