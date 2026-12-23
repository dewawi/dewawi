<?php

// Public 45-machine selection: fixed numerical references, request budget, concurrent visitors, concurrent changes and submission.
(function() use ($db,$adminSite,$formId,$browserForm,$mapping,$loadForm,$scope,$adapter,$check,$reject,$work,$service,$input,$enabled,$load,$values,$ids,$all) {
	technicalContext(50,500); $service->save($adminSite,$enabled,$load()['sha256']);
	$point = fn($water,$ambient,$kw = '100') => ['water_outlet_degC' => (string)$water,'ambient_degC' => (string)$ambient,'required_cooling_kW' => (string)$kw];
	$ip = 0; $next = function() use (&$ip) { $_SERVER['REMOTE_ADDR'] = '198.51.100.'.(++$ip); return $_SERVER['REMOTE_ADDR']; };
	$top = fn(array $result) => array_map(fn($c) => [$c['machine']['sku'],$c['cooling_capacity_kW']],$result['candidates']);
	// Numerical digests recorded with the implementation before the performance change (all 45 machines, every compressor instance).
	$numeric = function(array $evaluations): string {
		$out = [];
		foreach($evaluations as $sku => $e) {
			if(isset($e['rejected'])) { $out[$sku] = ['rejected' => $e['rejected']]; continue; }
			$instances = [];
			foreach($e['compressors'] as $key => $i) $instances[$key] = ['region' => $i['evaluation']['operating_region'],'reasons' => $i['evaluation']['reasons'],'violations' => $i['evaluation']['violations'],'status' => $i['evaluation']['status'],'calculation' => $i['evaluation']['calculation'],'model' => $i['evaluation']['curve']['model']];
			$out[$sku] = ['status' => $e['status'],'sums' => $e['compressor_sums'],'reasons' => $e['reasons'],'violations' => $e['violations'],'instances' => $instances];
		}
		return hash('sha256',json_encode($out,JSON_PRESERVE_ZERO_FRACTION));
	};
	$references = [
		[7,35,'c2369357729d02529eac4bf48a60fbdd663afce587bdb5858a6d2253627d9d6b',['ZZZ-SELECTION-00','ZZZ-SELECTION-01','ZZZ-SELECTION-02'],100.1312326],
		[15,35,'dcd6f2f7b3b8ce4cf25cb203afba65778bd2e33cf184932ae7a4b928a6052e91',['ZZZ-SELECTION-00','ZZZ-SELECTION-01','ZZZ-SELECTION-02'],100.154007],
		// Water at -5 °C: unchanged calculation, but no recommendation (evaporating temperature below 0 °C, frost protection).
		[-5,35,'1bccf53b6ad32e010c7ec6fc71e2500bd26429ac7e2ffd5a11c19fa0eda7668e',[],null],
		[-5,25,'9cfe32ab9a762708d28971d30e3d425f1b9281fa250c9c21f18c33fa38cf14e3',[],null],
		[7,45,'4dbe15728db7185b604f7fdc9d02dadddb8e0972a608098162b4dc1eb7e48efd',['ZZZ-SELECTION-07','ZZZ-SELECTION-08','ZZZ-SELECTION-09'],100.2249176],
		[7,40,'aa267ad1143e31d6991c79eb0b21e9c145f6356d764f1dda6ce448c33bc6a1d1',['ZZZ-SELECTION-00','ZZZ-SELECTION-01','ZZZ-SELECTION-02'],100.1738901],
	];
	$scope(500,$adminSite); $reference = $mapping($formId);
	foreach($references as [$water,$ambient,$digest,$skus,$capacity]) {
		$next(); $evaluations = $all($reference,$point($water,$ambient));
		$check(count($evaluations) === 45 && $numeric($evaluations) === $digest,'100 kW numerical reference changed at '.$water.'/'.$ambient);
		$next(); $result = $adapter->compare($reference,$point($water,$ambient));
		$check($top($result) === array_map(fn($sku) => [$sku,$capacity],$skus) && ($result['limits'] ?? []) === ($skus ? [] : ['water_freezing']),'100 kW recommendation/order changed at '.$water.'/'.$ambient);
		foreach($result['candidates'] as $candidate) $check($candidate['cooling_capacity_kW'] >= 100 && !$result['invalid'] && $result['selected'] === null,'Undersized or selected machine recommended at '.$water.'/'.$ambient);
	}
	echo "PASS: 100 kW reference 7/35 and all six temperature combinations match the recorded 45-machine numerical results\n";
	// The public request stays bounded: no owner-wide lock, one attribute read and a fixed query budget for 45/26/129.
	$profiler = $db->getProfiler(); $profiler->setEnabled(true); $profiler->clear(); $next();
	$started = hrtime(true); $result = $adapter->compare($reference,$point(7,35)); $elapsed = (hrtime(true) - $started) / 1e9;
	$queries = array_map(fn($q) => $q->getQuery(),$profiler->getQueryProfiles() ?: []); $profiler->setEnabled(false); $profiler->clear();
	$check(count($result['candidates']) === 3 && $elapsed < 5.0 && count($queries) < 800,'Public calculation exceeds its request budget: '.count($queries).' queries, '.round($elapsed,3).' s');
	$check(!preg_grep('/GET_LOCK|FOR UPDATE/',$queries) && count(preg_grep('/FROM itematr WHERE itemid = \? .*LOCK IN SHARE MODE/',$queries)) === 45 && !preg_grep('/FROM itematr WHERE parentid .*LOCK/',$queries) && count(preg_grep('/^DESCRIBE/',$queries)) <= 4,'Public calculation uses exclusive or repeated locks/metadata');
	echo 'PASS: public calculation budget '.count($queries).' queries, '.round($elapsed * 1000)." ms, shared row locks only\n";
	// Child processes share the synthetic database; the parent keeps a public calculation open while they run.
	$spawn = function(string $mode,array $payload) use ($work) {
		$file = $work.'/race-'.bin2hex(random_bytes(6)).'.json'; file_put_contents($file,json_encode($payload));
		$process = proc_open([PHP_BINARY,__DIR__.'/fixtures/technical-race.php',$work.'/mysql.sock',$work,$mode,$file],[0 => ['pipe','r'],1 => ['pipe','w'],2 => ['pipe','w']],$pipes);
		fclose($pipes[0]); return [$process,$pipes];
	};
	$running = fn(array $child) => proc_get_status($child[0])['running'];
	$finish = function(array $child) {
		[$process,$pipes] = $child; $deadline = microtime(true) + 60;
		do { $status = proc_get_status($process); if($status['running']) usleep(20000); } while($status['running'] && microtime(true) < $deadline);
		$out = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
		if($status['running']) proc_terminate($process); proc_close($process);
		return ['code' => $status['running'] ? -1 : $status['exitcode'],'out' => json_decode((string)$out,true),'error' => $error];
	};
	$publicChild = fn(int $owner,array $reference,array $values) => $spawn('public',['site' => $adminSite,'owner' => $owner,'reference' => $reference,'point' => $values,'ip' => $next()]);
	$hold = function(array $reference,array $values,callable $during) use ($all) {
		return (new Items_Service_TechnicalDataset())->withPublishedBergcold($reference,$values,function($publication,$input,$evaluate) use ($during) {
			$evaluations = [];
			foreach($publication->assignments() as $assignment) {
				try { $evaluations[$assignment->sku] = $evaluate($assignment); }
				catch(RuntimeException|InvalidArgumentException $e) { $evaluations[$assignment->sku] = ['rejected' => $e->getMessage()]; }
			}
			$during(); return $evaluations;
		});
	};
	$expected = [['ZZZ-SELECTION-00',100.1312326],['ZZZ-SELECTION-01',100.1312326],['ZZZ-SELECTION-02',100.1312326]];
	$children = [];
	$held = $hold($reference,$point(7,35),function() use (&$children,$publicChild,$reference,$point,$finish) {
		$children = [$publicChild(500,$reference,$point(7,35)),$publicChild(500,$reference,$point(7,35))];
		$children = array_map($finish,$children);
	});
	foreach($children as $child) $check($child['code'] === 0 && $child['out']['candidates'] === $expected && $child['out']['ms'] < 5000,'Concurrent same-tenant calculation failed: '.trim($child['error']));
	$check($numeric($held) === $references[0][2],'Calculation holding concurrent visitors changed');
	echo "PASS: three concurrent same-tenant public calculations completed without owner lock conflicts\n";
	// Another tenant's technical operation holds its owner lock and exclusive rows, including a new attribute row.
	$foreign = $db->fetchRow('SELECT id, sku FROM item WHERE clientid = 100 AND deleted = 0 ORDER BY id LIMIT 1');
	$db->beginTransaction();
	try {
		$foreignLock = 'technical:'.sha1($db->fetchOne('SELECT DATABASE()').':100'); $check((int)$db->fetchOne('SELECT GET_LOCK(?, 0)',[$foreignLock]) === 1,'Foreign owner lock unavailable');
		foreach($db->fetchCol('SELECT id FROM technicaldataset WHERE clientid = 100 ORDER BY id LIMIT 5') as $id) $db->fetchOne('SELECT id FROM technicaldataset WHERE id = ? FOR UPDATE',[$id]);
		$db->fetchRow('SELECT id FROM item WHERE id = ? FOR UPDATE',[$foreign['id']]);
		$db->insert('itematr',['parentid' => $foreign['id'],'itemid' => $foreign['id'],'atrsetid' => 0,'title' => 'Concurrent foreign attribute','description' => 'x','clientid' => 100]);
		$child = $finish($publicChild(500,$reference,$point(7,35)));
		$check($child['code'] === 0 && $child['out']['candidates'] === $expected,'Foreign tenant operation blocked public calculation: '.trim($child['error']));
	} finally { $db->rollBack(); $db->fetchOne('SELECT RELEASE_LOCK(?)',[$foreignLock]); }
	echo "PASS: public calculation runs beside another tenant's locked technical and attribute changes\n";
	// Writers wait for a running calculation; afterwards the changed state is effective.
	$blocked = function(string $mode,array $payload,?array $values = null) use ($spawn,$running,$finish,$hold,&$reference,$point,$check,$numeric,$references) {
		$child = null;
		$held = $hold($reference,$values ?? $point(7,35),function() use (&$child,$spawn,$running,$mode,$payload,$check) {
			$child = $spawn($mode,$payload); usleep(1000000);
			$check($running($child),'Concurrent '.$mode.' change did not wait for the running calculation');
		});
		$result = $finish($child);
		$check($result['code'] === 0,'Concurrent '.$mode.' change failed after the calculation: '.trim($result['error']));
		$check($values !== null || $numeric($held) === $references[0][2],'Calculation saw a concurrent '.$mode.' change');
		return $result;
	};
	technicalContext(50,500); $stable = $load(); $scope(500,$adminSite);
	file_put_contents($work.'/selection-race.json',json_encode(['site' => $adminSite,'input' => array_replace($enabled,['output_fields' => ['price','description']]),'hash' => $stable['sha256']]));
	$blocked('selection',[]); $changed = $mapping($formId);
	$check((int)$changed['configuration_revision'] === (int)$reference['configuration_revision'] + 1,'Concurrent configuration save lost');
	$next(); $reject(fn() => $adapter->compare($reference,$point(7,35)),'Stale configuration reference after concurrent save');
	$next(); $check($top($adapter->compare($changed,$point(7,35))) === $expected,'Changed configuration lost its recommendations');
	$reference = $changed;
	foreach(['configuration_revision' => (string)((int)$reference['configuration_revision'] - 1),'configuration_sha256' => str_repeat('0',64),'configuration_key' => 'synthetic:forged','configuration_formid' => (string)$browserForm,'storage' => 'legacy_file'] as $name => $value) {
		$forged = $reference; $forged[$name] = $value; $next(); $reject(fn() => $adapter->compare($forged,$point(7,35)),'Manipulated '.$name.' reference accepted');
	}
	$curve = current(array_filter($load()['payload']->catalog->catalog->machines,fn($machine) => $machine->sku === 'ZZZ-SELECTION-00'))->compressors[0]->polynomial;
	$curveRow = $db->fetchRow('SELECT id, status FROM technicaldataset WHERE clientid = 500 AND dataset_key = ? AND revision = ?',[$curve->dataset_key,$curve->revision]);
	$blocked('update',['table' => 'technicaldataset','id' => $curveRow['id'],'values' => ['status' => 'withdrawn']]);
	$next(); $check(!in_array('ZZZ-SELECTION-00',array_column(array_column($adapter->compare($reference,$point(7,35))['candidates'],'machine'),'sku'),true),'Concurrently withdrawn curve still recommended');
	$db->update('technicaldataset',['status' => $curveRow['status']],['id = ?' => $curveRow['id']]);
	$blocked('update',['table' => 'item','id' => $ids[0],'values' => ['shopenabled' => 0]]);
	$next(); $check(!in_array('ZZZ-SELECTION-00',array_column(array_column($adapter->compare($reference,$point(7,35))['candidates'],'machine'),'sku'),true),'Concurrently deactivated machine still recommended');
	$db->update('item',['shopenabled' => 1],['id = ?' => $ids[0]]);
	// A regular attribute import writing to all machines (an irrelevant extra attribute) waits for running calculations; afterwards
	// results are unchanged. Identical rows keep their IDs, so the import writes only the new rows and groups. A plain import first
	// brings rows that earlier checks inserted directly (without the stored SKU) into the stored import form.
	$in = implode(',',array_map('intval',$ids)); selectionAttributeImport($db,selectionAttributeCsv($db,$ids));
	$before = (int)$db->fetchOne('SELECT MAX(id) FROM itematr WHERE parentid IN ('.$in.')'); $kept = $db->fetchCol('SELECT id FROM itematr WHERE parentid IN ('.$in.') AND deleted = 0 ORDER BY id');
	$csv = selectionAttributeCsv($db,$ids); foreach($db->fetchCol('SELECT sku FROM item WHERE id IN ('.$in.')') as $sku) $csv .= $sku.";Synthetic;Synthetic note;;concurrent;\n";
	$import = $blocked('attributes',['csv' => $csv]);
	$check($import['out']['created'] === 45 && $import['out']['unchanged'] > 45 * 6 && (int)$db->fetchOne("SELECT COUNT(*) FROM itematr WHERE parentid IN (".$in.") AND title = 'Synthetic note' AND deleted = 0 AND id > ?",[$before]) === 45 && array_values(array_diff($db->fetchCol('SELECT id FROM itematr WHERE parentid IN ('.$in.') AND deleted = 0 ORDER BY id'),$kept)) === $db->fetchCol("SELECT id FROM itematr WHERE parentid IN (".$in.") AND title = 'Synthetic note' AND deleted = 0 ORDER BY id"),'Concurrent attribute import did not write the new rows or replaced identical ones');
	$next(); $check($top($adapter->compare($reference,$point(7,35))) === $expected,'Results changed after a concurrent attribute import');
	$db->update('itematr',['deleted' => 1],"parentid IN (".$in.") AND title = 'Synthetic note'"); $db->update('itematrset',['deleted' => 1],"parentid IN (".$in.") AND title = 'Synthetic'");
	$children = [$publicChild(500,$reference,$point(7,35)),$publicChild(500,$reference,$point(7,35))];
	technicalContext(50,500); $parallelImport = $spawn('attributes',['csv' => selectionAttributeCsv($db,array_slice($ids,0,5))]);
	foreach(array_map($finish,$children) as $child) $check($child['code'] === 0 && $child['out']['candidates'] === $expected,'Visitor failed during a parallel attribute import: '.trim($child['error']));
	$check($finish($parallelImport)['code'] === 0,'Parallel attribute import failed'); $scope(500,$adminSite);
	$blocked('update',['table' => 'shop','id' => $adminSite,'values' => ['inquiryenabled' => 0]]);
	$next(); $reject(fn() => $adapter->compare($reference,$point(7,35)),'Concurrently deactivated shop still calculates');
	$db->update('shop',['inquiryenabled' => 1],['id = ?' => $adminSite]);
	technicalContext(50,500); file_put_contents($work.'/selection-race.json',json_encode(['site' => $adminSite,'input' => $input,'hash' => $load()['sha256']])); $scope(500,$adminSite);
	$blocked('selection',[]);
	$next(); $reject(fn() => $adapter->compare($mapping($formId),$point(7,35)),'Concurrently disabled configuration still calculates');
	// Inquiries without a model remain available when no publication can be used.
	$formRow = $loadForm($formId); $config = Shops_Model_FormConfig::decode($formRow['fields']); $settings = Shops_Service_InquirySelection::settings($formRow); $m = $mapping($formId);
	$manual = array_replace($values,[$m['water_field'] => '7',$m['ambient_field'] => '35',$m['capacity_field'] => '100',$m['item_field'] => '']);
	$next(); $evaluation = (new Shops_Service_InquirySelection())->evaluate($config,$settings,$manual,[]);
	$check(!$evaluation['invalid'] && $evaluation['selected'] === null && !$evaluation['candidates'] && !in_array('preliminary_compressor_estimate',$evaluation['reasons'],true),'Disabled publication blocked the manual inquiry');
	technicalContext(50,500); $service->save($adminSite,$enabled,$load()['sha256']); $scope(500,$adminSite);
	$formRow = $loadForm($formId); $config = Shops_Model_FormConfig::decode($formRow['fields']); $settings = Shops_Service_InquirySelection::settings($formRow); $reference = $mapping($formId);
	$next(); $evaluation = (new Shops_Service_InquirySelection())->evaluate($config,$settings,$manual,[]);
	$check(!$evaluation['invalid'] && $evaluation['selected'] === null && $top($evaluation) === $expected && in_array('preliminary_compressor_estimate',$evaluation['reasons'],true),'Manual inquiry without a model lost recommendations');
	$next(); $none = $adapter->compare($reference,$point(7,35,'1000'));
	$check($none['candidates'] === [] && !$none['invalid'],'No suitable model was reported as a technical error');
	echo "PASS: concurrent configuration, revision, withdrawal, machine and shop changes wait for running calculations; stale and manipulated references, manual inquiry and no-match results\n";
	// A recommended machine is checked again under locks when the inquiry is submitted.
	$next(); $comparison = $adapter->compare($reference,$point(7,35));
	$submitted = array_replace($manual,[$m['item_field'] => $comparison['candidates'][1]['choice']]); $token = bin2hex(random_bytes(16));
	$next(); $saved = $adapter->submit($formRow,$submitted,$submitted,$token);
	$stored = json_decode($db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?',[$saved['id']]),true);
	$check($saved['inserted'] && $stored['_selection']['selected']['sku'] === 'ZZZ-SELECTION-01' && $stored['_selection']['bergcold_public']['evidence']['cooling_capacity_kW'] === 100.1312326,'Recommended machine not stored after submission check');
	$other = $adapter->compare($reference,$point(7,45));
	foreach([bin2hex(random_bytes(32)),$other['candidates'][0]['choice']] as $choice) {
		$next(); try { $adapter->submit($formRow,array_replace($submitted,[$m['item_field'] => $choice]),$submitted,bin2hex(random_bytes(16))); $check(false,'Forged or foreign choice submitted'); }
		catch(DomainException $e) { $check($e->getCode() === 409,'Forged choice not rejected as changed selection'); }
	}
	// Rate limits remain per address and site.
	$limited = $next(); $limiter = new DEEC_Site_SubmissionLimiter();
	for($n = 0; $n < 30; $n++) $limiter->consume(500,$adminSite,'bergcold_calc',$limited,30,60);
	try { $adapter->compare($reference,$point(7,35)); $check(false,'Public calculation rate limit missing'); } catch(DomainException $e) { $check($e->getCode() === 429,'Public calculation rate limit not distinguishable'); }
	$next(); $check($top($adapter->compare($reference,$point(7,35))) === $expected,'Rate limit of one address affected another');
	echo "PASS: submission re-check of the selected recommendation, forged choices and per-address rate limits\n";
	technicalContext(50,500); $service->save($adminSite,$input,$load()['sha256']);
})();
