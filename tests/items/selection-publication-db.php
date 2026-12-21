<?php

// Database publication integration, using the existing synthetic archives and real method.
return (function() use ($db,$adminSite,$adminItems,$selectionFixture,$unboundForm,$settingsInput,$scope,$adapter,$check,$reject,$path,$items,$originals,$values,$work) {
	$service = new Admin_Service_SelectionConfiguration(); $store = new Items_Service_SelectionStore();
	$ids = $selectionFixture['machines']; $db->update('item',['deleted' => 0],['id IN (?)' => $ids]);
	$newForm = function(string $title, string $method = 'bergcold') use ($db,$adminSite,$unboundForm) {
		$form = $unboundForm; $form['_settings']['selection']['method'] = $method;
		$db->insert('shopinquiryform',['clientid' => 500,'shopid' => $adminSite,'title' => $title,'fields' => json_encode($form)]); return (int)$db->lastInsertId();
	};
	$formId = $newForm('Database 45-article selection',Items_Service_SelectionMethods::COOLING); $browserForm = $newForm('Database five-article selection');
	$input = ['formid' => $formId,'enabled' => 0,'items' => $ids,'parameters' => $settingsInput['ranges'],'output_fields' => ['price']];
	$loadForm = fn($id) => $db->fetchRow('SELECT * FROM shopinquiryform WHERE id = ?',[$id]);
	$mapping = fn($id) => json_decode($loadForm($id)['fields'],true)['_settings']['selection'];
	$key = Items_Service_SelectionStore::key($adminSite,$formId,'bergcold');
	$load = fn() => $store->find(500,$adminSite,$formId,$key);
	$directories = [getenv('DEWAWI_BERGCOLD_PUBLICATION_DIR'),getenv('DEWAWI_BERGCOLD_CATALOG_DIR')];
	putenv('DEWAWI_BERGCOLD_PUBLICATION_DIR'); putenv('DEWAWI_BERGCOLD_CATALOG_DIR');
	$service->save($adminSite,$input,'');
	$loaded = $service->options($adminSite,$formId);
	$check(!$loaded['load_error'] && $loaded['status'] === 'disabled' && $loaded['values']['items'] === $ids && count($loaded['selected']) === 45,'Database disabled save/reload lost 45 items without environment');
	$check($load()['row']['expires_at'] === null && $mapping($formId)['storage'] === 'database' && !isset($mapping($formId)['catalog_key']),'Disabled save invented expiry/catalog');
	$scope(500,$adminSite); $reject(fn() => $adapter->compare($mapping($formId),['water_outlet_degC' => '7','ambient_degC' => '35','required_cooling_kW' => '0.1']),'Disabled database selection calculates'); technicalContext(50,500);
	$bound = $loadForm($formId)['fields']; $broken = json_decode($bound,true); $broken['_settings']['selection']['configuration_formid'] = $browserForm;
	$db->update('shopinquiryform',['fields' => json_encode($broken)],['id = ?' => $formId]);
	$check($service->options($adminSite,$formId)['load_error'] === 'SELECTION_BINDING','Wrong DB form reference silently loaded');
	foreach(['storage','configuration_key','configuration_revision','configuration_sha256','configuration_formid','publication_key'] as $name) unset($broken['_settings']['selection'][$name]);
	$db->update('shopinquiryform',['fields' => json_encode($broken)],['id = ?' => $formId]);
	$check($service->options($adminSite,$formId)['load_error'] === 'SELECTION_BINDING','Unbound form silently adopted an existing DB configuration');
	$db->update('shopinquiryform',['fields' => $bound],['id = ?' => $formId]);
	$enabled = array_replace($input,['enabled' => 1]); $service->save($adminSite,$enabled,$load()['sha256']);
	$check($service->options($adminSite,$formId)['status'] === 'enabled' && count($load()['payload']->publication->machines) === 45,'Database activation lost items');
	// Compare identical catalog/method/input through file and database readers at all six requested points.
	$stored = $load(); $publication = $stored['payload']->publication; $catalog = $stored['payload']->catalog;
	$references = []; $instances = 0; foreach($catalog->catalog->machines as $machine) foreach($machine->compressors as $compressor) { $references[] = $compressor->polynomial->dataset_key; $instances++; }
	$check($instances === 129 && count(array_unique($references)) === 26,'Numerical database fixture lost 26 models / 129 compressor instances');
	$legacyKey = 'synthetic:numerical:comparison'; $legacy = clone $publication; $legacy->publication_key = $legacyKey;
	file_put_contents($path.'/500-'.$adminSite.'-'.hash('sha256',$legacyKey).'.json',Items_Service_TechnicalJson::encode($legacy));
	file_put_contents($path.'/500-'.hash('sha256',$legacy->catalog->catalog_key).'-r'.$legacy->catalog->revision.'.json',Items_Service_TechnicalJson::encode($catalog));
	putenv('DEWAWI_BERGCOLD_PUBLICATION_DIR='.$path); putenv('DEWAWI_BERGCOLD_CATALOG_DIR='.$path);
	$fileReference = array_intersect_key($mapping($formId),array_flip(['method','catalog_key','catalog_revision','catalog_sha256'])); $fileReference['publication_key'] = $legacyKey;
	$manifestJson = Items_Service_TechnicalJson::encode($legacy); $catalogJson = Items_Service_TechnicalJson::encode($catalog);
	$reject(fn() => Shops_Service_BergcoldPublication::inspect($fileReference,500,$adminSite,$manifestJson.str_repeat(' ',1048577-strlen($manifestJson)),fn() => $catalogJson),'Valid oversized database manifest bypassed method budget');
	$reject(fn() => Shops_Service_BergcoldPublication::inspect($fileReference,500,$adminSite,$manifestJson,fn() => $catalogJson.str_repeat(' ',2097153-strlen($catalogJson))),'Valid oversized database catalog bypassed method budget');
	$numerics = function($result) { foreach($result['candidates'] as &$candidate) unset($candidate['choice']); unset($candidate); return $result; };
	$all = function(array $reference, array $point) {
		return (new Items_Service_TechnicalDataset())->withPublishedBergcold($reference,$point,function($publication,$input,$evaluate) {
			$evaluations = [];
			foreach($publication->assignments() as $assignment) {
				try { $evaluations[$assignment->sku] = $evaluate($assignment); }
				catch(RuntimeException|InvalidArgumentException $e) { $evaluations[$assignment->sku] = ['rejected' => $e->getMessage()]; }
			}
			return $evaluations;
		});
	};
	$scope(500,$adminSite);
	$pointIndex = 0;
	foreach([[7,35],[15,35],[-5,35],[-5,25],[7,45],[7,40]] as [$water,$ambient]) {
		$_SERVER['REMOTE_ADDR'] = '192.0.2.'.(++$pointIndex);
		$point = ['water_outlet_degC' => (string)$water,'ambient_degC' => (string)$ambient,'required_cooling_kW' => '0.1'];
		$before = $adapter->compare($fileReference,$point); $after = $adapter->compare($mapping($formId),$point);
		$check($numerics($before) === $numerics($after),'Numerical results/exclusions/order changed at '.$water.'/'.$ambient);
		$baseline = $all($fileReference,$point); $current = $all($mapping($formId),$point);
		$check(count($baseline) === 45 && Items_Service_BergcoldSelection::encode($baseline) === Items_Service_BergcoldSelection::encode($current),'Full 45-machine evaluations/exclusions changed at '.$water.'/'.$ambient);
		echo 'PASS: identical file/database numerical result '.$water.'/'.$ambient." (capacity, power, COP, counts, exclusions, order)\n";
	}
	$_SERVER['REMOTE_ADDR'] = '192.0.2.100';
	$publicInput = ['water_outlet_degC' => '10','ambient_degC' => '25','required_cooling_kW' => '0.1'];
	$comparison = $adapter->compare($mapping($formId),$publicInput); $oldForm = $loadForm($formId); $m = $mapping($formId);
	$inquiry = array_replace($values,[$m['water_field'] => '10',$m['ambient_field'] => '25',$m['capacity_field'] => '0.1',$m['item_field'] => $comparison['candidates'][0]['choice']]);
	$token = bin2hex(random_bytes(16)); $saved = $adapter->submit($oldForm,$inquiry,$inquiry,$token); $evidence = $db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?',[$saved['id']]);
	technicalContext(50,500); $stable = $load();
	$reject(fn() => $service->save($adminSite,$enabled,''),'Stale database save accepted');
	$db->query("CREATE TRIGGER selection_publication_failure BEFORE UPDATE ON shopinquiryform FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic database publication failure'");
	try { $service->save($adminSite,$enabled,$stable['sha256']); throw new RuntimeException('Failed DB save accepted'); } catch(Zend_Db_Exception $e) { $check(true,'Failed DB save rejected'); } finally { $db->query('DROP TRIGGER selection_publication_failure'); }
	$check($load()['sha256'] === $stable['sha256'] && $loadForm($formId)['fields'] === $oldForm['fields'] && count($store->history(500,$adminSite,$formId,$key)) === 2,'Failed DB save changed revision/form/history');
	file_put_contents($work.'/selection-race.json',json_encode(['site' => $adminSite,'input' => $enabled,'hash' => $stable['sha256']]));
	$csvLock = Items_Service_CsvImport::lockName($db,500); $db->fetchOne('SELECT GET_LOCK(?, 0)',[$csvLock]);
	$process = proc_open([PHP_BINARY,__DIR__.'/fixtures/technical-race.php',$work.'/mysql.sock',$work,'selection'],[0 => ['pipe','r'],1 => ['pipe','w'],2 => ['pipe','w']],$pipes);
	fclose($pipes[0]);
	$service->save($adminSite,$enabled,$stable['sha256']); $db->fetchOne('SELECT RELEASE_LOCK(?)',[$csvLock]);
	$out = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]); $code = proc_close($process);
	$check($code !== 0 && str_contains($error,'SELECTION_STALE'),'Concurrent configuration request overwrote a newer revision'); $stable = $load();
	foreach([['shopenabled' => 0],['deleted' => 1],['clientid' => 200],['shopid' => $adminSite+10000]] as $change) {
		$db->update('item',$change,['id = ?' => $ids[0]]); $reject(fn() => $service->save($adminSite,$enabled,$stable['sha256']),'Unavailable/foreign machine activated');
		$db->update('item',array_intersect_key(['shopenabled' => 1,'deleted' => 0,'clientid' => 500,'shopid' => $adminSite],$change),['id = ?' => $ids[0]]);
	}
	$bad = $enabled; $bad['parameters']['pressure_Pa'] = ['min' => 1,'max' => 2]; $reject(fn() => $service->save($adminSite,$bad,$stable['sha256']),'Foreign method parameter accepted');
	$bad = $enabled; $bad['output_fields'][] = 'coefficients'; $reject(fn() => $service->save($adminSite,$bad,$stable['sha256']),'Private result field accepted');
	$db->update('item',['shopenabled' => 0],['id = ?' => $ids[0]]); $service->save($adminSite,$input,$stable['sha256']);
	$check($load()['configuration']['items'] === $ids && !$load()['configuration']['enabled'],'Disabling invalid selection lost IDs');
	$scope(500,$adminSite); $reject(fn() => $adapter->compare($mapping($formId),$publicInput),'Disabled DB configuration public');
	$check(!$adapter->submit($oldForm,$inquiry,[],$token)['inserted'] && $db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?',[$saved['id']]) === $evidence,'Database disable modified historical replay');
	technicalContext(50,500); $db->update('item',['shopenabled' => 1],['id = ?' => $ids[0]]); $service->save($adminSite,$enabled,$load()['sha256']);
	$settings = $mapping($formId); $files = new Items_Service_TechnicalFiles(); $model = array_key_first($items); $active = $files->active($items[$model]); $files->activate($originals[$model]['reference']);
	// The explicitly activated revision is current technical data (details in selection-current-data-db.php).
	$scope(500,$adminSite); $check(count($adapter->compare($settings,$publicInput)['candidates']) === 3,'Activated curve revision blocked the DB publication'); technicalContext(50,500); $files->activate($active);
	$curveRow = $db->fetchRow('SELECT * FROM technicaldataset WHERE clientid = 500 AND dataset_key = ? AND revision = ?',[$load()['payload']->catalog->catalog->machines[0]->compressors[0]->polynomial->dataset_key,$load()['payload']->catalog->catalog->machines[0]->compressors[0]->polynomial->revision]);
	$db->update('technicaldataset',['status' => 'withdrawn'],['id = ?' => $curveRow['id']]);
	$scope(500,$adminSite); $remaining = $adapter->compare($settings,$publicInput);
	$affected = []; foreach($load()['payload']->catalog->catalog->machines as $machine) foreach($machine->compressors as $compressor) if($compressor->polynomial->dataset_key === $curveRow['dataset_key']) $affected[] = $machine->sku;
	$check(!array_intersect($affected,array_column(array_column($remaining['candidates'],'machine'),'sku')),'Withdrawn curve contributed a database publication recommendation'); technicalContext(50,500);
	$db->update('technicaldataset',['status' => $curveRow['status']],['id = ?' => $curveRow['id']]);
	$forged = $settings; $forged['configuration_formid'] = $browserForm; $scope(500,$adminSite); $reject(fn() => $adapter->compare($forged,$publicInput),'Foreign form binding accepted');
	$scope(200,$adminSite); $reject(fn() => $adapter->compare($settings,$publicInput),'Cross-tenant DB public access'); technicalContext(21,200); $reject(fn() => $service->options($adminSite,$formId),'Cross-tenant DB administration'); technicalContext(50,500);
	$other = array_replace($input,['formid' => $browserForm,'items' => $adminItems,'output_fields' => ['description']]); $service->save($adminSite,$other,'');
	$check($load()['configuration']['enabled'] === 1 && count($service->options($adminSite,$browserForm)['selected']) === 5,'Two DB configurations overwrote each other');
	require __DIR__.'/selection-availability-db.php';
	$service->save($adminSite,$input,$load()['sha256']);
	require __DIR__.'/selection-current-data-db.php';
	require __DIR__.'/selection-public-concurrency-db.php';
	require __DIR__.'/inquiry-quote-db.php';
	require __DIR__.'/selection-public-price-db.php';
	$equipmentFixture = require __DIR__.'/selection-equipment-db.php';
	require __DIR__.'/selection-equipment-rules-db.php';
	require __DIR__.'/selection-fluid-db.php';
	require __DIR__.'/selection-comparison-db.php';
	require __DIR__.'/selection-hydraulics-db.php';
	require __DIR__.'/selection-legacy-db.php';
	require __DIR__.'/inquiry-form-admin-db.php';
	require __DIR__.'/inquiry-conversion-db.php';
	putenv('DEWAWI_BERGCOLD_PUBLICATION_DIR='.$directories[0]); putenv('DEWAWI_BERGCOLD_CATALOG_DIR='.$directories[1]);
	$db->update('item',['deleted' => 1],['id IN (?)' => $ids]);
	echo "PASS: database 45-item publication, environment independence, exact numerical parity, atomic rollback, stale inputs, invalid references, independent forms, activation cycles and historical replay\n";
	return ['formid' => $formId,'browser_formid' => $browserForm] + $selectionFixture;
})();
