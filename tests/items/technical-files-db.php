<?php

require_once $root.'/vendor/autoload.php';
require_once __DIR__.'/fixtures/danfoss.php';
require_once __DIR__.'/fixtures/bergcold.php';
(function() use ($db, $service, $work, $root, $encode) {
	$checks = 0;
	$check = function(bool $ok, string $message) use (&$checks): void { $checks++; if(!$ok) throw new RuntimeException($message); };
	$reject = function(callable $call, string $message) use ($check): void {
		try { $call(); } catch(RuntimeException|InvalidArgumentException|DomainException $e) { $check(true, $message); return; }
		throw new RuntimeException('Expected rejection: '.$message);
	};
	technicalContext();
	$files = new Items_Service_TechnicalFiles();
	$itemId = 3500;
	$db->insert('item', ['id' => $itemId, 'catid' => 0, 'shopid' => 0, 'clientid' => 100, 'sku' => 'TEST-COMPRESSOR', 'manufacturersku' => 'TEST-COMPRESSOR']);
	$directory = BASE_PATH.'/files/items/'.(new DEEC_Directory())->getUrl($itemId, 100);
	mkdir($directory, 0775, true);
	writeSyntheticDanfoss($directory.'/source.xls');
	file_put_contents($directory.'/image.png', 'untouched image fixture');
	file_put_contents($directory.'/manual.pdf', 'untouched manual fixture');
	$original = file_get_contents($directory.'/source.xls');
	$preview = $files->preview($itemId, 'source.xls');
	$check(count($preview->datasets) === 2, 'Both Danfoss condition sets');
	$check($files->sources($itemId) === ['source.xls'], 'Only supported article sources');
	foreach($preview->datasets as $record) {
		$check($record->data->conditions->frequency_Hz === '5e1' && $record->data->conditions->speed_rpm === '2.9e3', 'Danfoss frequency and speed');
		$check($record->data->conditions->superheat_K === '1e1' && $record->data->conditions->subcooling_K === '0', 'Danfoss suction and subcooling');
		$check($record->data->temperature_basis->Te === null && $record->data->electrical->voltage_V === null, 'Missing source evidence was invented');
		foreach(array_values((array)$record->data->quantities) as $q => $quantity) foreach($quantity->coefficients_C0_to_C9 as $i => $coefficient) {
			$check((float)$coefficient === ($i === 0 ? (float)(100 + $q) : ($i + $q + 1) / 10000000), 'Coefficient position or precision changed');
		}
	}
	$check(!isset($preview->datasets[0]->data->quantities->refrigerant_mass_flow) && isset($preview->datasets[1]->data->quantities->refrigerant_mass_flow), 'Available quantities differ by conditions');
	file_put_contents($directory.'/invalid.xls', 'not an XLS source');
	$reject(fn() => $files->preview($itemId, 'invalid.xls'), 'Invalid XLS structure');
	$brokenBook = (new PhpOffice\PhpSpreadsheet\Reader\Xls())->load($directory.'/source.xls');
	$brokenBook->getActiveSheet()->setCellValue('I17', '=1+1');
	(new PhpOffice\PhpSpreadsheet\Writer\Xls($brokenBook))->save($directory.'/formula.xls'); $brokenBook->disconnectWorksheets();
	$reject(fn() => $files->preview($itemId, 'formula.xls'), 'Formula source must not execute');
	unlink($directory.'/invalid.xls'); unlink($directory.'/formula.xls');
	$hash = hash('sha256', $encode($preview));
	$ref = $files->create($itemId, 'source.xls', 'compressor_polynomial', $hash);
	$check($ref->revision === 1 && $files->active($itemId) === null, 'Create must not activate');
	$result = $service->importJson($files->bundle($ref));
	$check(count($result['revisions']) === 2, 'D2B file revision registration');
	$point = (object)['Te_degC' => '5', 'Tc_degC' => '50', 'temperature_unit' => 'degC'];
	$db->insert('item', ['catid' => 0, 'shopid' => 0, 'clientid' => 100, 'sku' => 'TEST-BERGCOLD-FILE-MACHINE', 'manufacturersku' => 'TEST-BERGCOLD-FILE-MACHINE']); $bergcoldMachine = $db->lastInsertId();
	$bergcoldRequest = bergcoldRequest(); $bergcoldRequest->machine_sku = 'TEST-BERGCOLD-FILE-MACHINE';
	foreach($preview->datasets as $record) {
		$loaded = $service->load('compressor_polynomial', $record->dataset_key, 1);
		$check($encode($loaded->data) === $encode($record->data), 'Universal file data load');
		$id = $result['revisions']['technicaldataset:'.$record->dataset_key.'@1'];
		$row = $service->getById('technicaldataset', $id['id']);
		$payload = Items_Service_TechnicalJson::decode($row['payload_json']);
		$check(count((array)$payload->record->data) === 0 && !str_contains($row['payload_json'], 'coefficients_C0_to_C9'), 'Coefficients duplicated in database');
		$expected = (new Items_Service_CompressorPolynomial())->evaluate($record, $point);
		$actual = $service->evaluateCompressor($id['id'], 1, $id['sha256'], (object)['point' => $point], 'mathematical_reference');
		$check($actual['calculation'] == $expected && $actual['eligible'] === false, 'D3 file and direct polynomial differ');
		$check($actual['package']['file_ref'] == $ref, 'D3 source revision evidence missing');
		$check($service->evaluateCompressor($id['id'], 1, $id['sha256'], (object)['point' => $point])['calculation'] === null, 'File data bypassed engineering release');
		$catalog = bergcoldCatalog([$id]); $entry = $catalog->machines[0]->compressors[0];
		$catalog->machines[0]->sku = $catalog->machines[0]->manufacturersku = 'TEST-BERGCOLD-FILE-MACHINE';
		$entry->sku = $entry->manufacturersku = 'TEST-COMPRESSOR'; $entry->condition_set = $record->data->condition_set;
		$bergcold = $service->evaluateBergcold($catalog, $bergcoldRequest, 'mathematical_reference');
		$check($bergcold['compressor_sums']['cooling_capacity']['value'] === $expected['quantities']['cooling_capacity']['normalized']['value'] && $bergcold['compressor_sums']['power_input']['value'] === $expected['quantities']['power_input']['normalized']['value'], 'BERGCOLD file-backed Danfoss reference sums differ from D3');
		$check(in_array('incomplete_curve_basis_mathematical_reference_only', $bergcold['reasons'], true) && $bergcold['eligible'] === false, 'BERGCOLD file-backed reference lost unknown source basis');
		$check($service->evaluateBergcold($catalog, $bergcoldRequest)['compressor_sums']['cooling_capacity']['value'] === null, 'BERGCOLD file data bypassed engineering release');
		$db->insert('item', ['catid' => 0, 'shopid' => 0, 'clientid' => 100, 'sku' => 'TEST-COMPRESSOR-ALIAS', 'manufacturersku' => 'TEST-COMPRESSOR']); $alias = $db->lastInsertId();
		try {
			$entry->sku = 'TEST-COMPRESSOR-ALIAS';
			$reject(fn() => $service->evaluateBergcold($catalog, $bergcoldRequest, 'mathematical_reference'), 'BERGCOLD file belongs to another article with the same model');
		} finally { $db->delete('item', ['id = ?' => $alias]); }
	}
	$db->delete('item', ['id = ?' => $bergcoldMachine]);
	$files->activate($ref); $check($files->active($itemId) == $ref, 'Explicit activation');
	$first = file_get_contents($directory.'/technical/r1/data.json');
	writeSyntheticDanfoss($directory.'/source.xls', 'TEST-COMPRESSOR', 'R454B', 10);
	$reject(fn() => $files->create($itemId, 'source.xls', 'compressor_polynomial', $hash), 'Stale preview');
	$next = $files->preview($itemId, 'source.xls');
	$ref2 = $files->create($itemId, 'source.xls', 'compressor_polynomial', hash('sha256', $encode($next)));
	$check($ref2->revision === 2 && file_get_contents($directory.'/technical/r1/data.json') === $first && file_get_contents($directory.'/technical/r1/source.xls') === $original, 'Old normalized and original revisions changed');
	$files->activate($ref2); $check($files->active($itemId) == $ref2, 'New revision activation');
	$check($files->read($ref)->datasets[0]->data->quantities->cooling_capacity->coefficients_C0_to_C9[0] === '1e2', 'Earlier revision no longer resolves');
	$lock = fopen($directory.'/technical/.lock', 'c'); flock($lock, LOCK_EX);
	$reject(fn() => $files->create($itemId, 'source.xls', 'compressor_polynomial', hash('sha256', $encode($next))), 'Concurrent revision publication');
	flock($lock, LOCK_UN); fclose($lock);
	foreach(['../source.xls', '/etc/passwd', 'technical/r1/source.xls', 'source.xls/../manual.pdf', 'source.xls%00'] as $name) $reject(fn() => $files->preview($itemId, $name), 'Manipulated path');
	symlink($directory.'/source.xls', $directory.'/link.xls'); $reject(fn() => $files->preview($itemId, 'link.xls'), 'Symlink source'); unlink($directory.'/link.xls');
	$reject(fn() => $files->read((object)['itemid' => $itemId, 'revision' => '../1', 'sha256' => $ref->sha256]), 'Manipulated revision');
	$reject(fn() => $files->read((object)['itemid' => $itemId, 'revision' => 1, 'sha256' => str_repeat('0', 64)]), 'Wrong normalized hash');
	$path = $directory.'/technical/r1/source.xls'; chmod($path, 0644); file_put_contents($path, 'changed original');
	$reject(fn() => $service->load('compressor_polynomial', $preview->datasets[0]->dataset_key, 1), 'Original hash mismatch');
	unlink($path); $reject(fn() => $files->read($ref), 'Missing original'); file_put_contents($path, $original); chmod($path, 0444);
	$path = $directory.'/technical/r1/data.json'; chmod($path, 0644); file_put_contents($path, $first.' ');
	$reject(fn() => $files->read($ref), 'Changed normalized data'); file_put_contents($path, $first); chmod($path, 0444);
	$forged = Items_Service_TechnicalJson::decode($files->bundle($ref)); $forged->datasets[0]->data->quantities->cooling_capacity->coefficients_C0_to_C9[0] = '999';
	$reject(fn() => $service->importJson($encode($forged)), 'File coefficients overridden through D2B');
	technicalContext(20, 200); $reject(fn() => $files->read($ref), 'Cross tenant read'); $reject(fn() => $files->preview($itemId, 'source.xls'), 'Cross tenant preview');
	technicalContext(11, 101, 100); $check($files->read($ref)->ownerid === 100, 'Authorized parent-child file read');
	require_once $root.'/application/views/helpers/FileManager.php';
	$view = new Zend_View(); $view->module = 'items'; $view->controller = 'item'; $view->action = 'edit'; $view->id = $itemId;
	$helper = new Zend_View_Helper_FileManager(); $helper->setView($view); $helper->FileManager(); $session = new Zend_Session_Namespace('FileManager');
	$check($session->subfolder === 'items/'.(new DEEC_Directory())->getUrl($itemId, 100) && $session->context['ownerid'] === 100, 'FileManager parent-child folder context');
	technicalContext(11, 101); $reject(fn() => $files->read($ref), 'Unshared child read'); technicalContext();
	$permissions = $db->fetchOne('SELECT items FROM permission WHERE userid = 10');
	$db->update('permission', ['items' => json_encode(['item' => ['view', 'edit'], 'technicaldataset' => ['view']])], ['userid = ?' => 10]);
	$check($files->read($ref)->revision === 1, 'Read-only technical access');
	$reject(fn() => $files->preview($itemId, 'source.xls'), 'Missing import permission'); $reject(fn() => $files->activate($ref), 'Unauthorized activation');
	$db->update('permission', ['items' => json_encode(['item' => ['view', 'edit']])], ['userid = ?' => 10]);
	$reject(fn() => $files->read($ref), 'Missing technical read permission');
	$db->update('permission', ['items' => $permissions], ['userid = ?' => 10]);
	Zend_Auth::getInstance()->getStorage()->clear(); $reject(fn() => $files->read($ref), 'Unauthenticated user'); technicalContext();
	foreach(Items_Service_TechnicalSchema::HRH_R454B_MODELS as $model) {
		writeSyntheticDanfoss($directory.'/hrh.xls', $model, 'R410A');
		$records = (new Items_Service_DanfossPolynomial())->read($directory.'/hrh.xls', 'hrh.xls', 'test:hrh', 1);
		foreach($records as $record) {
			$check($record->data->refrigerant === 'R454B' && $record->data->refrigerant_assignment->source_refrigerant === 'R410A', 'Exact project model assignment');
			$source = unserialize(serialize($record)); unset($source->data->refrigerant_assignment); $source->data->refrigerant = 'R410A';
			$check((new Items_Service_CompressorPolynomial())->evaluate($source, $point) == (new Items_Service_CompressorPolynomial())->evaluate($record, $point), 'Project assignment changed polynomial numbers');
		}
	}
	foreach(['HRH028U4', 'HRH029U4-extra', 'DSH090-4'] as $model) {
		writeSyntheticDanfoss($directory.'/hrh.xls', $model, 'R410A');
		$check((new Items_Service_DanfossPolynomial())->read($directory.'/hrh.xls', 'hrh.xls', 'test:hrh', 1)[0]->data->refrigerant === 'R410A', 'Project assignment widened');
	}
	$check(file_get_contents($directory.'/image.png') === 'untouched image fixture' && file_get_contents($directory.'/manual.pdf') === 'untouched manual fixture', 'Unrelated article files changed');
	$check(count($files->revisions($itemId)) === 2, 'Revision listing');
	$database = technicalPolynomial(); $database->dataset_key = 'test:n2a:database';
	$service->importJson($encode((object)['format' => 'dewawi-technical-import', 'format_version' => 1, 'datasets' => [$database]]));
	$check($service->load('compressor_polynomial', $database->dataset_key, 1)->source->sha256 === $database->source->sha256, 'Universal database fallback');
	$reject(fn() => $service->load('component_spec', $database->dataset_key, 1), 'Wrong universal data type');
	// Multiple existing machine bindings pin the same compressor article/file revision.
	require_once __DIR__.'/fixtures/machine-stage.php';
	$articleMap = ['items' => ['fixture:compressor' => $itemId]];
	foreach(['evaporator', 'condenser', 'pump', 'tank', 'fan', 'base'] as $i => $key) {
		$id = 3600 + $i; $articleMap['items']['fixture:'.$key] = $id;
		$db->insert('item', ['id' => $id, 'catid' => 0, 'shopid' => 0, 'clientid' => 100, 'sku' => 'N2A-'.$key, 'manufacturersku' => 'SYNTHETIC-'.$key]);
	}
	foreach([3610, 3611] as $machineItem) {
		$db->insert('item', ['id' => $machineItem, 'parentid' => 3605, 'catid' => 0, 'shopid' => 0, 'clientid' => 100, 'sku' => 'N2A-machine-'.$machineItem, 'manufacturersku' => 'SYNTHETIC-machine']);
		$articleMap['items']['fixture:machine'] = $machineItem;
		$bundle = machineStageBundle(1, 1, 'fixture:n2a:'.$machineItem);
		$bundle = json_decode(str_replace('fixture-fluid', 'R454B', json_encode($bundle)));
		$bundle->datasets = array_values(array_filter($bundle->datasets, fn($d) => !in_array($d->dataset_type, ['compressor_polynomial', 'reference_points'], true)));
		$bundle->profiles = array_values(array_filter($bundle->profiles, fn($p) => $p->item_ref !== 'fixture:compressor-b'));
		foreach($bundle->profiles as $profile) if($profile->role === 'compressor') {
			$profile->dataset_ref = (object)['dataset_key' => $preview->datasets[0]->dataset_key, 'revision' => 1];
			$profile->binding->model = 'TEST-COMPRESSOR'; $profile->binding->manufacturersku = 'TEST-COMPRESSOR'; $profile->binding->electrical = $preview->datasets[0]->data->electrical;
		}
		$saved = $service->importJson($encode($bundle), $articleMap)['revisions'];
		$machine = $saved['technicaldataset:fixture:n2a:'.$machineItem.':machine:1@1'];
		$out = $service->evaluateMachineStage($machine['id'], 1, $machine['sha256'], machineStageRequest(1), 'mathematical_reference');
		$evaluation = $out['compressors']['r1.compressor1']['evaluation'];
		$check($evaluation['curve']['model'] === 'TEST-COMPRESSOR' && $evaluation['package']['revision'] === 1 && $evaluation['calculation'] !== null, 'Shared compressor file revision not resolved through D4');
		$check($out['eligible'] === false && $out['stage_compressor_sums']['cooling_capacity']['value'] === null && in_array('incomplete_compressor_results_or_basis', $out['reasons'], true), 'D4 source evidence checks bypassed');
	}
	// A profile for another same-tenant article cannot reuse the file even with identical model text.
	$db->insert('item', ['id' => 3599, 'catid' => 0, 'shopid' => 0, 'clientid' => 100, 'sku' => 'N2A-other', 'manufacturersku' => 'TEST-COMPRESSOR']);
	$profile = technicalProfile('compressor', 'compressor', $preview->datasets[0]);
	$profile->profile_key = 'test:n2a:wrong-article'; $profile->binding->manufacturersku = 'TEST-COMPRESSOR';
	$reject(fn() => $service->importJson($encode((object)['format' => 'dewawi-technical-import', 'format_version' => 1, 'datasets' => [], 'profiles' => [$profile]]), ['items' => ['fixture:compressor' => 3599]]), 'Cross article file binding');
	$spec = technicalComponent('compressor', 'compressor', (object)['suction' => 'refrigerant_in', 'discharge' => 'refrigerant_out'], 'R454B', (object)['polynomial_ref' => $profile->dataset_ref, 'oil_return_stage_limits_ref' => null]);
	$spec->dataset_key = 'test:n2a:indirect-compressor'; $spec->data->model = 'TEST-COMPRESSOR'; $spec->data->electrical = $preview->datasets[0]->data->electrical;
	$profile->dataset_ref = (object)['dataset_key' => $spec->dataset_key, 'revision' => 1];
	$reject(fn() => $service->importJson($encode((object)['format' => 'dewawi-technical-import', 'format_version' => 1, 'datasets' => [$spec], 'profiles' => [$profile]]), ['items' => ['fixture:compressor' => 3599]]), 'Indirect cross article polynomial binding');
	$jsonRecord = technicalPolynomial(); $jsonRecord->data->model = 'TEST-COMPRESSOR';
	file_put_contents($directory.'/normalized.json', $encode((object)['format' => 'dewawi-technical-import', 'format_version' => 1, 'datasets' => [$jsonRecord]]));
	$jsonPreview = $files->preview($itemId, 'normalized.json');
	$jsonRef = $files->create($itemId, 'normalized.json', 'compressor_polynomial', hash('sha256', $encode($jsonPreview)));
	$service->importJson($files->bundle($jsonRef));
	$check($service->load('compressor_polynomial', $jsonPreview->datasets[0]->dataset_key, $jsonRef->revision)->data == (new Items_Service_TechnicalSchema())->dataset($jsonRecord)->data, 'Universal normalized JSON source');
	$check($files->active($itemId) == $ref2, 'JSON creation changed active XLS revision');
	$hrhDirectory = BASE_PATH.'/files/items/'.(new DEEC_Directory())->getUrl(3700, 100); mkdir($hrhDirectory, 0775, true);
	$db->insert('item', ['id' => 3700, 'catid' => 0, 'shopid' => 0, 'clientid' => 100, 'sku' => 'N2A-HRH', 'manufacturersku' => 'HRH029U4']);
	$hrhRefs = [];
	foreach(['R410A', 'R454B'] as $refrigerant) {
		writeSyntheticDanfoss($hrhDirectory.'/source.xls', 'HRH029U4', $refrigerant);
		$p = $files->preview(3700, 'source.xls');
		$hrhRefs[] = $files->create(3700, 'source.xls', 'compressor_polynomial', hash('sha256', $encode($p)));
	}
	$check(isset($files->read($hrhRefs[0])->datasets[0]->data->refrigerant_assignment) && !isset($files->read($hrhRefs[1])->datasets[0]->data->refrigerant_assignment), 'New R454B export rewrote historical source assignment');
	file_put_contents($work.'/article-technical.json', json_encode(['itemid' => $itemId, 'reference' => $ref2]));
	echo "PASS: N2A article files, Danfoss coefficients, exact D3, five model mappings, immutable history and access ($checks assertions)\n";
})();
