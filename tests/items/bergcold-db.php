<?php

// Included by technical-data.php; all writes are confined to its disposable MariaDB.
(function() use ($service, $db, $encode, $evidence) {
	require_once __DIR__.'/fixtures/bergcold.php';
	$count = 0;
	$check = function(bool $ok, string $message) use (&$count): void { $count++; if(!$ok) throw new RuntimeException($message); };
	$reject = function(callable $call, string $expected) use ($check): void {
		try { $call(); } catch(RuntimeException|InvalidArgumentException $e) { $check(str_contains($e->getMessage(), $expected), 'Unexpected BERGCOLD error: '.$e->getMessage()); return; }
		throw new RuntimeException('Expected BERGCOLD rejection: '.$expected);
	};
	$copy = fn($v) => unserialize(serialize($v));
	$import = function($r) use ($service, $encode): array {
		return $service->importJson($encode((object)['format' => 'dewawi-technical-import', 'format_version' => 1, 'datasets' => [$r]]))['revisions']['technicaldataset:'.$r->dataset_key.'@'.$r->revision];
	};
	$snapshot = function() use ($db): array {
		$rows = [];
		foreach(['item', 'itematr', 'itemtechnicalprofile', 'technicaldataset', 'quote', 'quotepos', 'shopinquiryform', 'shopinquirydata'] as $table) $rows[$table] = $db->fetchAll('SELECT * FROM '.$table.' ORDER BY id');
		return $rows;
	};
	$evaluate = function($catalog, $request, $mode = 'mathematical_reference') use ($service, $check, $snapshot): array {
		$before = $snapshot();
		try { $result = $service->evaluateBergcold($catalog, $request, $mode); }
		finally { $check($before === $snapshot(), 'BERGCOLD evaluation wrote stored data'); }
		$check($result['eligible'] === false && $result['technical_machine_status'] === 'not_released' && $result['useful_machine_cooling_capacity']['value'] === null, 'BERGCOLD created machine eligibility');
		return $result;
	};
	$a = bergcoldPolynomial('fixture:bergcold:a', '10', '2'); $b = bergcoldPolynomial('fixture:bergcold:b', '20', '5');
	$ai = $import($a); $bi = $import($b); $catalog = bergcoldCatalog([$ai, $bi]); $request = bergcoldRequest();
	$out = $evaluate($catalog, $request);
	$check($out['point']->Te_degC === '5' && $out['point']->Tc_degC === '5e1', 'Fixed 5 K / 15 K approaches');
	$check($out['compressors']['compressor1']['evaluation']['calculation']['quantities']['cooling_capacity']['value'] === 10.5, 'Per-compressor cooling missing');
	$check($out['compressor_sums']['cooling_capacity']['value'] === 31.0 && $out['compressor_sums']['power_input']['value'] === 8.0 && $out['compressor_sums']['compressor_cop']['value'] === 31.0 / 8.0, 'BERGCOLD COP is not ratio of sums');
	$check(in_array('mathematical_reference_only', $out['reasons'], true) && $out['status'] === 'review_required', 'Reference status missing');
	$check(json_encode($out, JSON_THROW_ON_ERROR) === json_encode($evaluate($catalog, $request), JSON_THROW_ON_ERROR), 'BERGCOLD results are not deterministic');
	$single = bergcoldCatalog([$ai]); $singleResult = $evaluate($single, $request);
	$check($singleResult['compressor_sums']['cooling_capacity']['value'] === 10.5 && $singleResult['compressor_sums']['power_input']['value'] === 2.5, 'Single compressor');
	$repeated = $evaluate(bergcoldCatalog([$ai, $ai]), $request);
	$check($repeated['compressor_sums']['cooling_capacity']['value'] === 21.0, 'Repeated physical compressor instances lost');
	$r = $copy($request); $r->water_outlet_degC = '7.5'; $r->ambient_degC = '30.5'; $out = $evaluate($single, $r);
	$check($out['point']->Te_degC === '2.5' && $out['point']->Tc_degC === '4.55e1' && $out['compressor_sums']['cooling_capacity']['value'] === 10.25, 'Decimal temperatures or derived point ignored');
	$out = $evaluate($catalog, $request, 'technical');
	$check($out['compressor_sums']['cooling_capacity']['value'] === null && in_array('compressor1:operating_context_required', $out['reasons'], true), 'Technical context guessed');
	$technical = $copy($request); $technical->compressor_contexts = (object)['compressor1' => bergcoldContext($a), 'compressor2' => bergcoldContext($b)];
	$check($evaluate($catalog, $technical, 'technical')['compressor_sums']['cooling_capacity']['value'] === null, 'Draft technical curves were evaluated');
	foreach([$ai, $bi] as $id) $service->approve('technicaldataset', $id['id'], $id['sha256'], $evidence);
	$out = $evaluate($catalog, $technical, 'technical');
	$check($out['compressor_sums']['cooling_capacity']['value'] === 31.0 && $out['compressors']['compressor1']['evaluation']['status'] === 'valid_compressor_point', 'Approved compressor use blocked');
	$technical->compressor_contexts->compressor1->conditions->frequency_Hz = '60';
	$out = $evaluate($catalog, $technical, 'technical');
	$check($out['compressor_sums']['cooling_capacity']['value'] === null && in_array('compressor1:conditions_mismatch', $out['violations'], true), 'Unreleased frequency produced total');
	$outside = $copy($request); $outside->water_outlet_degC = '16'; $out = $evaluate($catalog, $outside);
	$check($out['status'] === 'unsuitable' && $out['compressor_sums']['cooling_capacity']['value'] === null, 'Known envelope extrapolated');
	$missing = $copy($a); $missing->dataset_key = 'fixture:bergcold:missing-envelope'; $missing->data->operating_envelope = null; $mi = $import($missing);
	$out = $evaluate(bergcoldCatalog([$mi]), $request);
	$check($out['compressor_sums']['cooling_capacity']['value'] === 10.5 && in_array('compressor1:operating_envelope_missing', $out['reasons'], true), 'Unknown envelope not marked on reference');
	$t = $copy($request); $t->compressor_contexts = (object)['compressor1' => bergcoldContext($missing)];
	$check($evaluate(bergcoldCatalog([$mi]), $t, 'technical')['compressor_sums']['cooling_capacity']['value'] === null, 'Unknown envelope received technical use');
	$raw = $copy($missing); $raw->dataset_key = 'fixture:bergcold:raw-danfoss-shape'; $raw->data->temperature_basis = (object)['Te' => null, 'Tc' => null]; $raw->data->electrical = (object)['voltage_V' => null, 'phases' => null, 'execution_code' => null]; $raw->data->conditions->speed_rpm = null; $rawId = $import($raw);
	$out = $evaluate(bergcoldCatalog([$rawId, $rawId]), $request);
	$check($out['compressor_sums']['cooling_capacity']['value'] === 21.0 && in_array('incomplete_curve_basis_mathematical_reference_only', $out['compressor_sums']['reasons'], true), 'Incomplete source basis lost mathematical reference sum or warning');
	$check($evaluate(bergcoldCatalog([$ai, $rawId]), $request)['compressor_sums']['cooling_capacity']['value'] === null, 'Different known/unknown curve bases were summed');
	$selected = $copy($a); $selected->dataset_key = 'fixture:bergcold:selected'; $selected->data->condition_set = 'selected'; $selected->data->conditions->superheat_K = '8'; $si = $import($selected);
	$c = bergcoldCatalog([$si]); $reject(fn() => $evaluate($c, $request), 'condition set mismatch');
	$c->machines[0]->compressors[0]->condition_set = 'selected';
	$check($evaluate($c, $request)['compressor_sums']['cooling_capacity']['value'] === 10.5, 'Explicit selected set');
	$c = bergcoldCatalog([$ai, $si]); $c->machines[0]->compressors[1]->condition_set = 'selected';
	$check(in_array('incompatible_curve_conditions', $evaluate($c, $request)['compressor_sums']['reasons'], true), 'Incompatible conditions were summed');
	$zero = $copy($a); $zero->dataset_key = 'fixture:bergcold:zero'; $zero->data->quantities->power_input->coefficients_C0_to_C9 = array_fill(0, 10, '0'); $zi = $import($zero);
	$check($evaluate(bergcoldCatalog([$ai, $zi]), $request)['compressor_sums']['compressor_cop']['value'] === null, 'Partial result yielded COP');
	$badCurve = $copy($a); $badCurve->dataset_key = 'fixture:bergcold:no-power'; unset($badCurve->data->quantities->power_input);
	$reject(fn() => $import($badCurve), 'Missing or unknown polynomial quantity');
	foreach(['NaN', '1e999', '10.00000000000000000001', '-274'] as $value) {
		$r = $copy($request); $r->water_outlet_degC = $value; $reject(fn() => $evaluate($catalog, $r), $value === '-274' ? 'temperatures' : ($value === '10.00000000000000000001' ? 'precision' : ($value === '1e999' ? 'finite calculation range' : 'decimal')));
	}
	$r = $copy($request); $r->water_outlet_degC = '60'; $reject(fn() => $evaluate($catalog, $r), 'Invalid compressor temperatures');
	$r = $copy($request); $r->ambient_degC = '-274'; $reject(fn() => $evaluate($catalog, $r), 'temperatures');
	$r = $copy($request); $r->operating_mode = 'heat_pump'; $reject(fn() => $evaluate($catalog, $r), 'enumeration');
	$r = $copy($request); $r->stage_key = 'missing'; $reject(fn() => $evaluate($catalog, $r), 'assignment missing');
	$r = $copy($request); $r->compressor_contexts = (object)['other' => new stdClass()]; $reject(fn() => $evaluate($catalog, $r), 'assigned compressor');
	$c = $copy($catalog); $c->machines = []; $reject(fn() => $evaluate($c, $request), 'assignment missing');
	$c = $copy($catalog); $c->machines[] = $copy($c->machines[0]); $reject(fn() => $evaluate($c, $request), 'Ambiguous BERGCOLD');
	$c = $copy($catalog); $c->machines[0]->compressors = []; $reject(fn() => $evaluate($c, $request), 'assignment missing');
	$c = $copy($catalog); $c->machines[0]->compressors[] = $copy($c->machines[0]->compressors[0]); $reject(fn() => $evaluate($c, $request), 'Duplicate BERGCOLD');
	foreach(['sku', 'manufacturersku', 'dataset_key', 'revision', 'sha256'] as $field) {
		$c = $copy($catalog); $entry = $c->machines[0]->compressors[0];
		if(in_array($field, ['sku', 'manufacturersku'], true)) $entry->$field = 'missing';
		else $entry->polynomial->$field = $field === 'revision' ? 999 : ($field === 'sha256' ? str_repeat('0', 64) : 'missing');
		$reject(fn() => $evaluate($c, $request), $field === 'manufacturersku' || $field === 'sku' ? 'identity mismatch' : ($field === 'sha256' ? 'revision is unavailable' : 'polynomial unavailable'));
	}
	$c = $copy($catalog); $c->machines[0]->manufacturersku = 'wrong'; $reject(fn() => $evaluate($c, $request), 'identity mismatch');
	try {
		$db->insert('item', ['catid' => 0, 'shopid' => 0, 'clientid' => 100, 'sku' => 'SYNTHETIC-compressor', 'manufacturersku' => 'SYNTHETIC-compressor']); $duplicate = $db->lastInsertId();
		$reject(fn() => $evaluate($catalog, $request), 'Ambiguous existing item SKU');
	} finally { $db->delete('item', ['id = ?' => $duplicate]); }
	try {
		$db->update('item', ['deleted' => 1], ['id = ?' => 1000]);
		$reject(fn() => $evaluate($catalog, $request), 'identity mismatch');
	} finally { $db->update('item', ['deleted' => 0], ['id = ?' => 1000]); }
	$original = $service->getById('technicaldataset', $ai['id']);
	try {
		$db->update('technicaldataset', ['payload_json' => $original['payload_json'].' '], ['id = ?' => $ai['id']]);
		$reject(fn() => $evaluate($catalog, $request), 'hash mismatch');
	} finally { $db->update('technicaldataset', ['payload_json' => $original['payload_json']], ['id = ?' => $ai['id']]); }
	$next = $copy($a); $next->revision = 2; $next->supersedes = (object)['dataset_key' => $a->dataset_key, 'revision' => 1]; $next->data->quantities->cooling_capacity->coefficients_C0_to_C9[0] = '12'; $nextId = $import($next);
	$check($evaluate($catalog, $request)['compressor_sums']['cooling_capacity']['value'] === 31.0, 'Latest revision replaced pinned revision');
	$check($evaluate(bergcoldCatalog([$nextId]), $request)['compressor_sums']['cooling_capacity']['value'] === 12.5, 'Explicit next revision not selected');
	technicalContext(20, 200); $reject(fn() => $evaluate($catalog, $request), 'owner access denied');
	$c = $copy($catalog); $c->ownerid = 200; $reject(fn() => $evaluate($c, $request), 'identity mismatch');
	$foreign = $copy($a); $foreign->dataset_key = 'fixture:bergcold:foreign'; $foreignId = $import($foreign);
	technicalContext(); $reject(fn() => $evaluate(bergcoldCatalog([$foreignId]), $request), 'polynomial unavailable');
	technicalContext(11, 101, 100); $check($evaluate($catalog, $request)['compressor_sums']['cooling_capacity']['value'] === 31.0, 'Parent Items sharing broken');
	technicalContext(11, 101); $reject(fn() => $evaluate($catalog, $request), 'owner access denied'); technicalContext();
	$rights = $db->fetchOne('SELECT items FROM permission WHERE userid = 10 AND deleted = 0');
	try {
		$db->update('permission', ['items' => json_encode(['item' => ['view'], 'technicaldataset' => ['view']])], ['userid = ?' => 10]);
		$check($evaluate($catalog, $request, 'technical')['compressor_sums']['cooling_capacity']['value'] === null, 'Read-only technical inspection blocked');
		$reject(fn() => $evaluate($catalog, $request), 'permission denied');
		$db->update('permission', ['items' => json_encode(['item' => ['view'], 'technicaldataset' => []])], ['userid = ?' => 10]);
		$reject(fn() => $evaluate($catalog, $request, 'technical'), 'permission denied');
		$db->update('permission', ['items' => json_encode(['item' => [], 'technicaldataset' => ['view']])], ['userid = ?' => 10]);
		$reject(fn() => $evaluate($catalog, $request, 'technical'), 'permission denied');
	} finally { $db->update('permission', ['items' => $rights], ['userid = ?' => 10]); }
	Zend_Registry::set('SiteContext', new stdClass()); $reject(fn() => $evaluate($catalog, $request), 'site context'); technicalContext();
	Zend_Auth::getInstance()->clearIdentity(); $reject(fn() => $evaluate($catalog, $request), 'access denied'); technicalContext();
	$service->withdraw('technicaldataset', $ai['id'], $ai['sha256'], 'Synthetic BERGCOLD withdrawal');
	$check($evaluate($catalog, $request)['compressor_sums']['cooling_capacity']['value'] === null, 'Withdrawn curve yielded partial total');
	echo "PASS: $count BERGCOLD assertions (synthetic articles, D3 sums, reference/release gates, catalog identities, tenant/permission checks, read-only behavior)\n";
})();
