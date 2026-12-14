<?php

(function() use ($db, $service, $work, $root, $encode) {
	require_once __DIR__.'/fixtures/bergcold-public.php';
	$count = 0; $check = function($ok, $message) use (&$count) { $count++; if(!$ok) throw new RuntimeException($message); };
	$reject = function($call, $message) use ($check) { try { $call(); } catch(RuntimeException|InvalidArgumentException|DomainException $e) { $check(true, $message); return; } throw new RuntimeException('Expected rejection: '.$message); };
	$copy = fn($v) => unserialize(serialize($v));
	$artifact = json_decode(file_get_contents($work.'/bergcold-selection.json'), true);
	$siteA = $artifact['shopid']; $formId = $artifact['formid']; $catalogDir = $artifact['catalog_dir'];
	$catalogPath = $catalogDir.'/100-'.hash('sha256', 'fixture:bergcold-selection').'-r1.json';
	$catalog = Items_Service_TechnicalJson::decode(file_get_contents($catalogPath));
	$db->update('shop', ['activated' => 1, 'catalogenabled' => 1, 'inquiryenabled' => 1], ['id = ?' => $siteA]);
	$db->insert('shop', ['clientid' => 100, 'title' => 'Second synthetic BERGCOLD site', 'activated' => 1, 'catalogenabled' => 1, 'inquiryenabled' => 1]); $siteB = (int)$db->lastInsertId();
	$entries = [$siteA => [], $siteB => []];
	foreach([$siteA, $siteB] as $siteId) { $db->insert('category', ['clientid' => 100, 'shopid' => $siteId, 'type' => 'shop', 'activated' => 1, 'title' => 'Synthetic published machines']); $categories[$siteId] = (int)$db->lastInsertId(); }
	foreach($catalog->machines as $machine) {
		$item = $db->fetchRow('SELECT * FROM item WHERE clientid = 100 AND sku = ?', [$machine->sku]); $siteId = $machine->sku === 'ARN-DEMO-8' ? $siteB : $siteA;
		$db->update('item', ['shopid' => $siteId, 'shopcatid' => $categories[$siteId], 'shopenabled' => 1, 'shoptitle' => 'Public '.$machine->sku, 'shopdescriptionshort' => 'Public description <b>only</b>', 'description' => 'PRIVATE MACHINE DESCRIPTION'], ['id = ?' => $item['id']]);
		// Published product image for the result cards (synthetic PNG in the site owner's media directory).
		$image = BASE_PATH.'/media/'.(new DEEC_Directory())->getShortUrl(100).'/images/synthetic-machine.png';
		if(!is_file($image)) { @mkdir(dirname($image), 0777, true); $png = imagecreatetruecolor(480, 320); imagefill($png, 0, 0, imagecolorallocate($png, 220, 232, 242)); imagefilledrectangle($png, 90, 70, 390, 250, imagecolorallocate($png, 70, 110, 150)); imagepng($png, $image); }
		$db->insert('slug', ['shopid' => $siteId, 'module' => 'shops', 'controller' => 'item', 'entityid' => (int)$item['id'], 'slug' => strtolower($machine->sku), 'clientid' => 100]);
		$db->insert('media', ['parentid' => (int)$item['id'], 'module' => 'items', 'controller' => 'item', 'type' => 'image', 'url' => 'synthetic-machine.png', 'title' => 'Synthetic machine image', 'clientid' => 100]);
		$fields = array_merge(Shops_Service_BergcoldPublication::REQUIRED_FIELDS, ['description', 'circuit_count']);
		if($machine->sku !== 'ARN-DEMO-1') $fields[] = 'price';
		$entries[$siteId][] = (object)['sku' => $machine->sku, 'manufacturersku' => $machine->manufacturersku, 'stage_key' => $machine->stage_key, 'itemid' => (int)$item['id'], 'output_fields' => $fields];
	}
	$publicDir = $work.'/publications'; mkdir($publicDir);
	putenv('DEWAWI_BERGCOLD_PUBLICATION_DIR='.$publicDir); putenv('DEWAWI_BERGCOLD_CATALOG_DIR='.$catalogDir);
	$manifests = $paths = [];
	foreach([$siteA, $siteB] as $siteId) {
		$manifests[$siteId] = bergcoldPublicManifest($catalog, $siteId, $entries[$siteId]);
		$paths[$siteId] = $publicDir.'/100-'.$siteId.'-'.hash('sha256', 'fixture:public').'.json';
		file_put_contents($paths[$siteId], $encode($manifests[$siteId]));
	}
	$form = bergcoldSelectionForm($catalog); $form['_settings']['selection']['publication_key'] = 'fixture:public';
	// Field help lives in the form field; explanations of calculated values come from the method and may be replaced per form.
	$form['requirements'][2]['description'] = 'Synthetic field help: cooling demand at full load';
	$form['_settings']['selection']['explanations'] = ['deviation' => 'Synthetic form explanation of the reserve'];
	$explained = (new Items_Service_SelectionMethods())->explanations($form['_settings']['selection']);
	$check(array_keys($explained) === ['cooling_capacity', 'deviation', 'power_input', 'compressor_cop', 'compressor_count', 'circuit_count', 'temperature_spread', 'volume_flow', 'differential_pressure', 'bypass', 'variable_speed_pump'] && $explained['deviation'] === 'Synthetic form explanation of the reserve' && $explained['compressor_cop'] === 'SELECTION_EXPLAIN_COMPRESSOR_COP', 'Method explanations not resolved with form replacements');
	Shops_Model_FormConfig::normalize($form);
	foreach([['price' => 'Unknown value'], ['deviation' => ''], ['deviation' => ['nested']], ['Synthetic list'], [], ['deviation' => str_repeat('x', 1001)], 'text'] as $bad) {
		$invalid = $form; $invalid['_settings']['selection']['explanations'] = $bad;
		$reject(fn() => Shops_Model_FormConfig::normalize($invalid), 'Invalid selection explanation accepted: '.json_encode($bad));
	}
	$db->update('shopinquiryform', ['fields' => json_encode($form)], ['id = ?' => $formId]);
	$formRow = $db->fetchRow('SELECT * FROM shopinquiryform WHERE id = ?', [$formId]);
	$settings = $form['_settings']['selection']; $input = ['water_outlet_degC' => '10', 'ambient_degC' => '35', 'required_cooling_kW' => '20'];
	$scope = function($site, $owner = 100, $features = ['catalog', 'inquiry']) { Zend_Registry::set('SiteContext', new DEEC_Site_Context(['id' => $site, 'clientid' => $owner], [], $features)); Zend_Auth::getInstance()->clearIdentity(); foreach(['User', 'Client'] as $key) if(Zend_Registry::isRegistered($key)) Zend_Registry::getInstance()->offsetUnset($key); };
	$scope($siteA); $adapter = new Shops_Service_Bergcold();
	$state = function() use ($db) { $out = []; foreach(['item', 'technicaldataset', 'itemtechnicalprofile', 'quote', 'quotepos', 'shopinquirydata'] as $table) $out[$table] = $db->fetchAll('SELECT * FROM '.$table.' ORDER BY id'); return $out; };
	$before = $state(); $result = $adapter->compare($settings, $input);
	$check(count($result['candidates']) === 3 && array_column($result['candidates'], 'cooling_capacity_kW') === [21.0, 21.0, 31.0], 'Public adequate top-three ranking failed');
	$check(!$result['eligible'] && $result['candidates'][0]['compressor_cop'] === 21.0 / 5.0, 'Public COP or machine eligibility');
	$check($result['candidates'][0]['machine']['title'] === 'Public SRS-DEMO-2' && $result['candidates'][0]['description'] === 'Public description only', 'Public description/name not used');
	$check($result['candidates'][0]['base_price'] === null && $result['candidates'][1]['base_price'] === '1200.1250' && !isset($adapter->compare($settings, array_replace($input, ['required_cooling_kW' => '5']))['candidates'][0]['base_price']), 'Price missing/allowed/forbidden boundary');
	foreach(['5' => 3, '20' => 3, '21' => 3, '21.000000000000000000001' => 2, '30' => 2, '40' => 1, '100' => 0] as $required => $expected) {
		$r = $adapter->compare($settings, array_replace($input, ['required_cooling_kW' => (string)$required]));
		$check(count($r['candidates']) === $expected && !array_filter($r['candidates'], fn($c) => $c['deviation_kW'] < 0), 'Adequacy/cardinality policy failed');
	}
	$check($adapter->compare($settings, array_replace($input, ['required_cooling_kW' => '5']), $result['candidates'][2]['choice'])['invalid'], 'Hidden or changed-input candidate selected');
	$encoded = json_encode($result);
	foreach(['coefficients_C0_to_C9', 'PRIVATE MACHINE DESCRIPTION', 'BERG-SELECT-COMP', 'ARN-DEMO-8', 'payload_sha256', 'approval_sha256', 'SYNTHETIC PUBLICATION RIGHTS', 'fixture:bergcold-selection', 'file_ref'] as $private) $check(!str_contains($encoded, $private), 'Public leak: '.$private);
	$check($before === $state(), 'Public calculation wrote application data');
	$reject(fn() => $service->evaluateBergcold($catalog, bergcoldRequest(), 'mathematical_reference'), 'Private calculation opened to public');
	$check($adapter->compare($settings, $input, '1000')['invalid'], 'Guessed item ID selected');
	$check($adapter->compare($settings, $input, ['forged'])['invalid'], 'Array choice selected');
	foreach([['water_outlet_degC' => '-11'], ['ambient_degC' => '51'], ['required_cooling_kW' => '1001'], ['required_cooling_kW' => '0'], ['water_outlet_degC' => 'NaN']] as $change) $reject(fn() => $adapter->compare($settings, array_replace($input, $change)), 'Public input range');
	$scope($siteB); $other = $adapter->compare($settings, $input);
	$check(count($other['candidates']) === 1 && $other['candidates'][0]['machine']['sku'] === 'ARN-DEMO-8', 'Two sites share publication accidentally');
	$check($adapter->compare($settings, $input, $result['candidates'][0]['choice'])['invalid'], 'Cross-site candidate accepted');
	$scope($siteA, 200); $reject(fn() => $adapter->compare($settings, $input), 'Cross-tenant context');
	$scope($siteA, 100, ['inquiry']); $reject(fn() => $adapter->compare($settings, $input), 'Missing catalog entitlement'); $scope($siteA);
	foreach(['status' => 'revoked', 'expires_at' => '2000-01-01T00:00:00Z', 'siteid' => $siteB, 'ownerid' => 200] as $field => $value) {
		$bad = $copy($manifests[$siteA]); $bad->$field = $value; file_put_contents($paths[$siteA], $encode($bad), LOCK_EX);
		$reject(fn() => $adapter->compare($settings, $input), 'Invalid publication '.$field);
	}
	$bad = $copy($manifests[$siteA]); $bad->rights->source_sha256s = []; file_put_contents($paths[$siteA], $encode($bad), LOCK_EX); $reject(fn() => $adapter->compare($settings, $input), 'Missing source rights');
	$bad = $copy($manifests[$siteA]); $bad->rights->source_sha256s = [str_repeat('0', 64)]; file_put_contents($paths[$siteA], $encode($bad), LOCK_EX); $reject(fn() => $adapter->compare($settings, $input), 'Wrong source rights');
	$bad = $copy($manifests[$siteA]); $bad->machines[] = $copy($bad->machines[0]); file_put_contents($paths[$siteA], $encode($bad), LOCK_EX); $reject(fn() => $adapter->compare($settings, $input), 'Ambiguous publication');
	$bad = $copy($manifests[$siteA]); $bad->machines[0]->output_fields[] = 'coefficients'; file_put_contents($paths[$siteA], $encode($bad), LOCK_EX); $reject(fn() => $adapter->compare($settings, $input), 'Unknown output field');
	$bad = $copy($manifests[$siteA]); $bad->machines = array_fill(0, 101, $bad->machines[0]); file_put_contents($paths[$siteA], $encode($bad), LOCK_EX); $reject(fn() => $adapter->compare($settings, $input), 'Unbounded published scan');
	file_put_contents($paths[$siteA], str_repeat(' ', 1048577), LOCK_EX); $reject(fn() => $adapter->compare($settings, $input), 'Unbounded publication bytes');
	file_put_contents($paths[$siteA], $encode($manifests[$siteA]), LOCK_EX);
	$curveId = (int)$db->fetchOne('SELECT id FROM technicaldataset WHERE clientid = 100 AND dataset_key = ?', ['fixture:bergcold-selection:b']);
	$row = $db->fetchRow('SELECT * FROM technicaldataset WHERE id = ?', [$curveId]);
	$db->update('technicaldataset', ['payload_sha256' => str_repeat('0', 64)], ['id = ?' => $curveId]);
	$check(array_column($adapter->compare($settings, $input)['candidates'], 'cooling_capacity_kW') === [21.0, 21.0, 42.0], 'Changed hash curve used');
	$db->update('technicaldataset', ['payload_sha256' => $row['payload_sha256'], 'revision' => 2], ['id = ?' => $curveId]);
	$check(array_column($adapter->compare($settings, $input)['candidates'], 'cooling_capacity_kW') === [21.0, 21.0, 42.0], 'Stale revision used');
	$db->update('technicaldataset', ['revision' => 1], ['id = ?' => $curveId]);
	$values = ['water' => '10', 'ambient' => '35', 'load' => '20', 'bergcold_choice' => $result['candidates'][0]['choice'], 'email' => 'bergcold-public@example.test', 'privacy' => '1', 'sku' => 'FORGED'];
	$data = $values + ['_selection' => ['method' => 'bergcold', 'eligible' => false, 'reasons' => ['preliminary_compressor_estimate']]];
	$token = bin2hex(random_bytes(16)); $saved = $adapter->submit($formRow, $values, $data, $token);
	$storedRow = $db->fetchRow('SELECT * FROM shopinquirydata WHERE id = ?', [$saved['id']]); $stored = json_decode($storedRow['data'], true);
	$check($saved['inserted'] && $stored['sku'] === 'SRS-DEMO-2' && !$stored['_selection']['eligible'], 'Canonical selected machine not persisted');
	$proof = $stored['_selection']['bergcold_public'];
	$check((float)$proof['evidence']['cooling_capacity_kW'] === 21.0 && (float)$proof['evidence']['point']['Te_degC'] === 5.0 && $proof['publication']['siteid'] === $siteA, 'Historical calculation/publication evidence missing');
	$check(isset($proof['evidence']['compressors']['compressor1']['package']['payload_sha256']) && !str_contains($storedRow['data'], 'approval_sha256') && strlen($storedRow['data']) <= 65535, 'Evidence private/raw/size boundary');
	$check($proof['publication']['rights']['reference'] === 'SYNTHETIC PUBLICATION RIGHTS ONLY' && $proof['publication']['machine']['output_fields'] === $entries[$siteA][1]->output_fields, 'Historical publication permission not preserved');
	$hashProof = $proof['evidence']; $hash = $hashProof['selection_sha256']; unset($hashProof['selection_sha256']); $check(hash_equals($hash, Items_Service_BergcoldSelection::digest($hashProof)), 'Stored projected evidence digest invalid');
	$revoked = $copy($manifests[$siteA]); $revoked->status = 'revoked'; file_put_contents($paths[$siteA], $encode($revoked), LOCK_EX);
	$check(!$adapter->submit($formRow, $values, $data, $token)['inserted'] && $db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?', [$saved['id']]) === $storedRow['data'], 'Replay changed history after revocation');
	$reject(fn() => $adapter->submit($formRow, $values, $data, bin2hex(random_bytes(16))), 'New inquiry accepted revoked publication');
	file_put_contents($paths[$siteA], $encode($manifests[$siteA]), LOCK_EX);
	$badValues = $values; $badValues['bergcold_choice'] = '1000'; $reject(fn() => $adapter->submit($formRow, $badValues, $data, bin2hex(random_bytes(16))), 'Tampered candidate submission');
	$db->update('shopinquiryform', ['fields' => '{}'], ['id = ?' => $formId]);
	$reject(fn() => $adapter->submit($formRow, $values, $data, bin2hex(random_bytes(16))), 'Changed form accepted'); $db->update('shopinquiryform', ['fields' => $formRow['fields']], ['id = ?' => $formId]);
	$scope($siteA); $storeBefore = (int)$db->fetchOne('SELECT COUNT(*) FROM shopinquirydata');
	$reject(fn() => $service->withPublishedBergcold($settings, $input, function($publication) use ($paths, $siteA, $revoked, $encode) { file_put_contents($paths[$siteA], $encode($revoked)); $publication->assertCurrent(); return []; }), 'In-flight publication change');
	file_put_contents($paths[$siteA], $encode($manifests[$siteA]), LOCK_EX);
	$check((int)$db->fetchOne('SELECT COUNT(*) FROM shopinquirydata') === $storeBefore, 'In-flight failure wrote inquiry');
	technicalContext(); putenv('DEWAWI_SELECTION_INTERNAL_CLIENTS=100'); $private = (new Contacts_Service_InquiryBergcold())->open((int)$saved['id']);
	$check((float)$private['saved']['evidence']['cooling_capacity_kW'] === 21.0, 'Public snapshot not available to private review');
	// Exercise the real article archive resolver, without exposing its private read API.
	$compressorId = (int)$db->fetchOne('SELECT id FROM item WHERE clientid = 100 AND sku = ?', ['BERG-SELECT-COMP']);
	$archiveDir = BASE_PATH.'/files/items/'.(new DEEC_Directory())->getUrl($compressorId, 100); if(!is_dir($archiveDir)) mkdir($archiveDir, 0775, true);
	$record = bergcoldPolynomial('fixture:public-archive', '20', '5'); $record->data->model = 'BERG-SELECT-COMP';
	file_put_contents($archiveDir.'/source.json', $encode((object)['format' => 'dewawi-technical-import', 'format_version' => 1, 'datasets' => [$record]]));
	$files = new Items_Service_TechnicalFiles(); $preview = $files->preview($compressorId, 'source.json');
	$ref = $files->create($compressorId, 'source.json', 'compressor_polynomial', hash('sha256', $encode($preview)));
	$curve = array_values($service->importJson($files->bundle($ref))['revisions'])[0];
	$archiveCatalog = $copy($catalog); $archiveCatalog->machines[5]->compressors[1]->polynomial = (object)['dataset_key' => $curve['key'], 'revision' => $curve['revision'], 'sha256' => $curve['sha256']];
	file_put_contents($catalogPath, $encode($archiveCatalog));
	$archiveManifest = bergcoldPublicManifest($archiveCatalog, $siteA, $entries[$siteA]); $archiveManifest->rights->source_sha256s[] = $preview->source_sha256;
	file_put_contents($paths[$siteA], $encode($archiveManifest), LOCK_EX); $archiveSettings = $settings; $archiveSettings['catalog_sha256'] = $archiveManifest->catalog->sha256;
	$scope($siteA); $archiveResult = $adapter->compare($archiveSettings, $input);
	$check(array_column($archiveResult['candidates'], 'cooling_capacity_kW') === [21.0, 21.0, 31.0], 'Public file-backed D3 differs from DB-backed D3');
	$reject(fn() => $files->read($ref), 'Private archive opened to guest');
	$archivePath = $archiveDir.'/technical/r'.$ref->revision.'/source.json'; $original = file_get_contents($archivePath); chmod($archivePath, 0644); file_put_contents($archivePath, 'tampered');
	$check(array_column($adapter->compare($archiveSettings, $input)['candidates'], 'cooling_capacity_kW') === [21.0, 21.0, 42.0], 'Changed technical archive used'); file_put_contents($archivePath, $original); chmod($archivePath, 0444);
	$archiveManifest->rights->source_sha256s = [$catalog->source->sha256]; file_put_contents($paths[$siteA], $encode($archiveManifest), LOCK_EX);
	$reject(fn() => $adapter->compare($archiveSettings, $input), 'Archive source rights missing');
	file_put_contents($catalogPath, $encode($catalog)); file_put_contents($paths[$siteA], $encode($manifests[$siteA]), LOCK_EX);
	$oversized = $copy($catalog); $compressor = $copy($oversized->machines[0]->compressors[0]); $oversized->machines[0]->compressors = [];
	foreach(range(1, 100) as $n) { $instance = $copy($compressor); $instance->instance_key = 'compressor'.$n; $oversized->machines[0]->compressors[] = $instance; }
	file_put_contents($catalogPath, $encode($oversized)); $oversizedManifest = bergcoldPublicManifest($oversized, $siteA, $entries[$siteA]); file_put_contents($paths[$siteA], $encode($oversizedManifest), LOCK_EX);
	$oversizedSettings = $settings; $oversizedSettings['catalog_sha256'] = $oversizedManifest->catalog->sha256;
	$sizeError = null; try { $adapter->compare($oversizedSettings, $input); } catch(RuntimeException $e) { $sizeError = $e; }
	$check($sizeError && $sizeError->getMessage() === 'BERGCOLD evidence exceeds limit', 'Oversized calculable evidence silently dropped from ranking');
	file_put_contents($catalogPath, $encode($catalog)); file_put_contents($paths[$siteA], $encode($manifests[$siteA]), LOCK_EX);
	$reject(fn() => $service->withPublishedBergcold($settings, $input, function($publication) { $record = bergcoldPolynomial('fixture:limits', '1', '1'); $record->import_context = (object)['production_import_allowed' => false]; $publication->authorizeRecord($record); return []; }), 'Explicitly prohibited public source accepted');
	$reject(fn() => $service->withPublishedBergcold($settings, $input, function($publication) { $record = bergcoldPolynomial('fixture:limits', '1', '1'); $record->data->operating_envelope->vertices = array_fill(0, 129, (object)[]); $publication->authorizeRecord($record); return []; }), 'Unbounded public envelope');
	$reject(fn() => $service->withPublishedBergcold($settings, $input, function($publication) { foreach(range(1, 513) as $n) $publication->step(); return []; }), 'Unbounded calculation work');
	$db->insert('shopinquiryform', ['clientid' => 100, 'shopid' => $siteB, 'fields' => json_encode($form), 'title' => 'Synthetic public BERGCOLD B']); $formB = (int)$db->lastInsertId();
	// Per-IP and per-site quotas are the real limiter; only synthetic cache files are written.
	$_SERVER['REMOTE_ADDR'] = '192.0.2.99';
	$rate = new DEEC_Site_SubmissionLimiter();
	foreach(range(1, 30) as $n) $rate->consume(100, $siteA, 'bergcold_calc', $_SERVER['REMOTE_ADDR'], 30, 60);
	try { $adapter->compare($settings, $input); throw new RuntimeException('Rate limit missing'); } catch(DomainException $e) { $check($e->getCode() === 429, 'Calculation rate limit not enforced'); }
	unset($_SERVER['REMOTE_ADDR']); technicalContext();
	// The browser check shows a maintained special price; the saving follows from both prices only.
	$db->update('item', ['specialprice' => '1080.1125'], ['clientid = ?' => 100, 'sku = ?' => 'TGS-DEMO-4', 'deleted = ?' => 0]);
	$_SERVER['REMOTE_ADDR'] = '192.0.2.98'; $scope($siteA); $offer = $adapter->compare($settings, $input)['candidates'][1]; unset($_SERVER['REMOTE_ADDR']); technicalContext();
	$check([$offer['base_price'], $offer['offer_price'], $offer['discount_percent'], $offer['currency']] === ['1200.1250', '1080.1125', '10', 'EUR'], 'Public special price not shown');
	file_put_contents($work.'/bergcold-public.json', json_encode(['siteA' => $siteA, 'siteB' => $siteB, 'formid' => $formId, 'formB' => $formB, 'publication_dir' => $publicDir, 'catalog_dir' => $catalogDir, 'paths' => $paths]));
	echo "PASS: $count public BERGCOLD publication/access/output/persistence checks\n";
})();
