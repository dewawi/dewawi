<?php

// Hydraulic design values in the public cooling selection: central fluid properties and one design profile assigned once to the
// machines give the demand and machine design flows; the spread never changes the cooling calculation, filter or ranking.
(function() use ($db,$adminSite,$newForm,$unboundForm,$loadForm,$mapping,$scope,$adapter,$check,$reject,$service,$enabled,$ids,$work) {
	require_once __DIR__.'/fixtures/hydraulic-design.php';
	technicalContext(50,500);
	$skus = array_map(fn($n) => sprintf('ZZZ-SELECTION-%02d',$n),range(0,44));
	$bundle = fn(array $datasets, array $extra = []) => Items_Service_TechnicalJson::encode((object)(['format' => 'dewawi-technical-import','format_version' => 1] + $extra + ['datasets' => $datasets]));
	$import = function(array $datasets, array $extra = []) use ($bundle) { technicalContext(50,500); return (new Items_Service_TechnicalDataset())->importJson($bundle($datasets,$extra)); };

	// Form: optional spread, return temperature and known flow behind an "advanced conditions" checkbox.
	$form = $unboundForm;
	$advanced = fn(string $name, string $label, string $unit) => ['name' => $name,'type' => 'number','label' => $label,'unit' => $unit,'depends_on' => 'erweitert','depends_value' => '1','attribs' => ['step' => 'any']];
	$form['requirements'] = array_merge($unboundForm['requirements'],[['name' => 'erweitert','type' => 'checkbox','label' => 'Erweiterte Betriebsbedingungen'],
		$advanced('spreizung','Temperaturspreizung','K'),$advanced('ruecklauf','Rücklauftemperatur','°C'),$advanced('volumenstrom','Bekannter Volumenstrom','m³/h')]);
	$form['_settings']['selection']['method'] = Items_Service_SelectionMethods::COOLING;
	$hydraulics = ['spread_field' => 'spreizung','return_field' => 'ruecklauf','flow_field' => 'volumenstrom'];
	$form['_settings']['selection']['hydraulics'] = $hydraulics;
	Shops_Model_FormConfig::normalize($form);
	foreach([['extra' => 'spreizung'],['spread_field' => 'load'],['spread_field' => 'email'],['return_field' => 'spreizung'],['flow_field' => 'ruecklauf'],['spread_field' => 'missing'],['spread_field' => ['spreizung']]] as $change) {
		$invalid = $form; $invalid['_settings']['selection']['hydraulics'] = array_replace($hydraulics,$change);
		$reject(fn() => Shops_Model_FormConfig::normalize($invalid),'Invalid hydraulic settings accepted: '.json_encode($change));
	}
	$invalid = $form; $invalid['_settings']['selection']['hydraulics'] = []; $reject(fn() => Shops_Model_FormConfig::normalize($invalid),'Empty hydraulic settings accepted');
	$invalid = $form; $invalid['requirements'][4]['required'] = true; $reject(fn() => Shops_Model_FormConfig::normalize($invalid),'Mandatory spread field accepted');
	$hydraulicForm = $newForm('Synthetic hydraulic selection',Items_Service_SelectionMethods::COOLING);
	$db->update('shopinquiryform',['fields' => json_encode($form)],['id = ?' => $hydraulicForm]);
	$service->save($adminSite,array_replace($enabled,['formid' => $hydraulicForm]),'');
	$check(($mapping($hydraulicForm)['hydraulics']['flow_field'] ?? null) === 'volumenstrom','Selection binding dropped the hydraulic settings');

	$ip = 0; $next = function() use (&$ip) { $_SERVER['REMOTE_ADDR'] = '198.51.100.'.(++$ip % 250 + 1); array_map('unlink',glob(BASE_PATH.'/cache/submission-rate/*.json') ?: []); };
	$water = ['water_outlet_degC' => '7','ambient_degC' => '35','required_cooling_kW' => '0.1'];
	$public = function(array $input) use ($scope,$adminSite,$adapter,$mapping,$hydraulicForm,$next) { $scope(500,$adminSite); $next(); return $adapter->compare($mapping($hydraulicForm),$input); };
	$cooling = fn(array $result) => array_map(fn($c) => array_diff_key($c,['hydraulics' => 1,'choice' => 1]),$result['candidates']);
	$profiler = $db->getProfiler();
	$queries = function(callable $run) use ($profiler) {
		$profiler->setEnabled(true); $profiler->clear(); $started = microtime(true); $out = $run(); $seconds = microtime(true) - $started;
		$count = []; foreach($profiler->getQueryProfiles() ?: [] as $q) foreach(['machine_hydraulic_design','fluid_properties'] as $type) if(in_array($type,$q->getQueryParams() ?: [],true)) $count[$type] = ($count[$type] ?? 0) + 1;
		$profiler->setEnabled(false); return [$out,$count,$seconds];
	};

	// Without design profile and fluid data every machine stays requestable; no hydraulic value and no customer notice is shown.
	$before = $public($water); $first = $before['candidates'][0]['machine']['sku'];
	$check(count($before['candidates']) === 3 && !array_filter($before['candidates'],fn($c) => $c['hydraulics'] !== ['status' => 'unavailable','notice' => null]),'Hydraulic values without basis');

	// Central fluid properties and one design profile for 44 of the 45 machines (all but the first recommendation).
	$fluids = $import(fluidPropertiesBundle()->datasets,['provenance_note' => fluidPropertiesBundle()->provenance_note]);
	$assigned = array_values(array_diff($skus,[$first]));
	$profile = $import([hydraulicDesignFixture('fixture:hydraulic:selection',$assigned)])['revisions']['technicaldataset:fixture:hydraulic:selection@1'];
	$waterData = (new Items_Service_TechnicalDataset())->load('fluid_properties','fluid_water',1)->data;
	$egData = (new Items_Service_TechnicalDataset())->load('fluid_properties','fluid_ethylene_glycol_water',1)->data;
	$flow = function(stdClass $data, float $kW, float $dT, string $fraction = '0', string $supply = '7') {
		$f = new Items_Service_FluidProperties();
		return $f->heatFlow($data,(object)['basis' => 'mass_fraction','fraction' => $fraction,'volume_reference_degC' => $data->volume_reference_degC],1000 * $kW,$supply,$f::decimal((float)$supply + $dT))['volume_flow_m3_h'];
	};
	[$after,$counts,$seconds] = $queries(fn() => $public($water));
	$check($cooling($after) === $cooling($before),'Hydraulic data changed the cooling calculation or ranking');
	$check($counts === ['machine_hydraulic_design' => 1,'fluid_properties' => 1],'Central hydraulic data not loaded once per calculation: '.json_encode($counts));
	$check($seconds < 10,'45-machine comparison with hydraulic values too slow: '.round($seconds,2).' s');
	$check($after['candidates'][0]['hydraulics'] === ['status' => 'unavailable','notice' => null],'Unassigned machine got hydraulic values');
	foreach(array_slice($after['candidates'],1) as $candidate) {
		$h = $candidate['hydraulics'];
		$check($h['status'] === 'calculated' && $h['temperature_spread_K'] === ['value' => 5.0,'source' => 'profile_default','min' => 3.0,'max' => 8.0] && $h['supply_degC'] === 7.0 && $h['return_degC'] === 12.0,'Default spread not applied for '.$candidate['machine']['sku']);
		$check(abs($h['machine']['volume_flow_m3_h'] - $flow($waterData,$candidate['cooling_capacity_kW'],5)) < 1e-9 && abs($h['required']['volume_flow_m3_h'] - $flow($waterData,0.1,5)) < 1e-12 && $h['required']['known'] === false,'Public flows differ from the fluid properties for '.$candidate['machine']['sku']);
		$check(abs($h['machine_range']['volume_flow_min_m3_h'] - $flow($waterData,$candidate['cooling_capacity_kW'],8)) < 1e-9 && abs($h['machine_range']['volume_flow_max_m3_h'] - $flow($waterData,$candidate['cooling_capacity_kW'],3)) < 1e-9,'Machine flow range');
		// A tiny demand needs far less flow than the machine's minimum: requestable, with the adjustment hint.
		$check($h['flow_status'] === 'below' && $h['hints'] === ['hydraulic_adjustment_required'],'Low demand flow not marked');
		$check(array_keys($h) === ['status','supply_degC','return_degC','machine_range','flow_status','hints','temperature_spread_K','required','machine'] && !str_contains(json_encode($candidate),'fixture:hydraulic') && !str_contains(json_encode($candidate),'mass_flow'),'Public hydraulic values expose internal evidence');
	}
	// The internal comparison of the same owner gives the same flows.
	technicalContext(50,500); $internal = (new Items_Service_BergcoldAttributes())->compare($water); $internalFlows = [];
	foreach($internal['candidates'] as $candidate) $internalFlows[$candidate['machine']['sku']] = $candidate['hydraulics']['machine']['volume_flow_m3_h'] ?? null;
	foreach(array_slice($after['candidates'],1) as $candidate) $check(($internalFlows[$candidate['machine']['sku']] ?? null) === $candidate['hydraulics']['machine']['volume_flow_m3_h'],'Internal and public flows differ for '.$candidate['machine']['sku']);

	// Demand close to the second machine: its demand flow lies in the design range.
	$second = $after['candidates'][1]; $demand = number_format($second['cooling_capacity_kW'] * 0.95,4,'.','');
	$base = array_replace($water,['required_cooling_kW' => $demand]);
	$pick = fn(array $result) => array_values(array_filter($result['candidates'],fn($c) => $c['machine']['sku'] === $second['machine']['sku']))[0];
	$standard = $pick($public($base));
	$check($standard['hydraulics']['flow_status'] === 'inside' && $standard['hydraulics']['hints'] === [] && abs($standard['hydraulics']['required']['volume_flow_m3_h'] - $flow($waterData,(float)$demand,5)) < 1e-9,'Demand inside the design range');

	// Spread 7 K, return temperature 14 °C or the equivalent known flow: only hydraulic values and the choice change.
	$spread7 = $public(array_replace($base,['temperature_spread_K' => '7']));
	$check($cooling($spread7) === $cooling($public($base)),'Spread changed the cooling calculation');
	$h7 = $pick($spread7)['hydraulics'];
	$check($h7['temperature_spread_K']['value'] === 7.0 && $h7['temperature_spread_K']['source'] === 'temperature_spread' && $h7['machine']['temperature_spread_K'] === 7.0 && $h7['return_degC'] === 14.0 && $pick($spread7)['choice'] !== $standard['choice'],'Customer spread not used');
	$check(abs($h7['required']['volume_flow_m3_h'] - $flow($waterData,(float)$demand,7)) < 1e-9 && $h7['flow_status'] === 'inside','Flow at the customer spread');
	$return = $pick($public(array_replace($base,['return_degC' => '14'])))['hydraulics'];
	$check($return['temperature_spread_K']['source'] === 'return_temperature' && abs($return['required']['volume_flow_m3_h'] - $h7['required']['volume_flow_m3_h']) < 1e-9,'Return temperature not converted to the spread');
	$known = $pick($public(array_replace($base,['volume_flow_m3_h' => number_format($h7['required']['volume_flow_m3_h'],6,'.','')])))['hydraulics'];
	$check($known['temperature_spread_K']['source'] === 'volume_flow' && abs($known['temperature_spread_K']['value'] - 7) < 0.001 && $known['required']['known'] === true,'Known flow not converted to the spread');
	$agreeing = $pick($public(array_replace($base,['temperature_spread_K' => '7','return_degC' => '14'])))['hydraulics'];
	$check($agreeing['status'] === 'calculated' && $agreeing['temperature_spread_K']['value'] === 7.0,'Agreeing hydraulic inputs rejected');
	// Contradictions and values outside the design range: requestable, with one understandable notice or hint.
	$contradictory = $public(array_replace($base,['temperature_spread_K' => '5','return_degC' => '15']));
	$check(count($contradictory['candidates']) === 3 && $pick($contradictory)['hydraulics'] === ['status' => 'unavailable','notice' => 'contradictory'] && $cooling($contradictory) === $cooling($spread7),'Contradictory hydraulic inputs');
	$check($pick($public(array_replace($base,['return_degC' => '6'])))['hydraulics']['notice'] === 'contradictory','Return below supply accepted');
	$narrow = $pick($public(array_replace($base,['temperature_spread_K' => '2'])))['hydraulics'];
	$check($narrow['machine']['temperature_spread_K'] === 3.0 && $narrow['flow_status'] === 'above' && $narrow['hints'] === ['temperature_spread_outside_design_range','hydraulic_adjustment_required'],'Spread below the design range');
	$wide = $pick($public(array_replace($base,['temperature_spread_K' => '12'])))['hydraulics'];
	$check($wide['machine']['temperature_spread_K'] === 8.0 && in_array('temperature_spread_outside_design_range',$wide['hints'],true),'Spread above the design range');
	$large = $pick($public(array_replace($base,['volume_flow_m3_h' => '500'])))['hydraulics'];
	$check($large['flow_status'] === 'above' && $large['required']['known'] && in_array('hydraulic_adjustment_required',$large['hints'],true),'Known flow far above the design range not marked');
	foreach([['temperature_spread_K' => '0'],['temperature_spread_K' => '-5'],['temperature_spread_K' => '51'],['volume_flow_m3_h' => '0'],['return_degC' => 'NaN'],['temperature_spread_K' => 'abc']] as $change) $reject(fn() => $public(array_replace($base,$change)),'Invalid hydraulic input accepted: '.json_encode($change));

	// Water-glycol: flows from the ethylene glycol properties at the corrected capacity, no second factor from the correction profile.
	$glycol = array_replace($water,['fluid_mixture' => 'ethylene_glycol_water','fluid_concentration_basis' => 'mass_fraction','fluid_concentration_percent' => '30']);
	$glycolResult = $public($glycol);
	$check(count($glycolResult['candidates']) === 3,'Glycol selection lacks recommendations');
	foreach($glycolResult['candidates'] as $candidate) {
		$h = $candidate['hydraulics']; $capacity = $candidate['cooling_capacity_kW'];
		if($candidate['machine']['sku'] === $first) { $check($h === ['status' => 'unavailable','notice' => null],'Unassigned glycol machine got hydraulic values'); continue; }
		$check($h['status'] === 'calculated' && abs($h['machine']['volume_flow_m3_h'] - $flow($egData,$capacity,5,'0.3')) < 1e-9,'Glycol flow not from the fluid properties at the corrected capacity (no second flow factor): '.$candidate['machine']['sku']);
	}

	// Submission: the form gives the inputs; the evidence names profile and fluid data revisions; another spread rejects the choice.
	$values = fn(string $choice, array $extra = []) => array_replace(['water' => '7','ambient' => '35','load' => $demand,'erweitert' => '1','spreizung' => '7','bergcold_choice' => $choice,'email' => 'sizing-hydraulic@example.test','privacy' => '1'],$extra);
	$submit = function(array $posted) use ($scope,$adminSite,$adapter,$loadForm,$hydraulicForm,$next) { $scope(500,$adminSite); $next(); return $adapter->submit($loadForm($hydraulicForm),$posted,$posted,bin2hex(random_bytes(16))); };
	$choice = $pick($spread7)['choice'];
	$saved = $submit($values($choice,['hydraulics' => 'forged','volume_flow_m3_h' => '99','machine_volume_flow' => '1']));
	$stored = fn(int $id) => json_decode($db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?',[$id]),true);
	$record = $stored($saved['id'])['_selection']['bergcold_public']; $proof = $record['evidence']['hydraulics'];
	$check($proof['status'] === 'calculated' && $proof['profile']['dataset_key'] === 'fixture:hydraulic:selection' && $proof['profile']['revision'] === 1 && $proof['profile']['payload_sha256'] === $profile['sha256']
		&& $proof['fluid']['dataset_key'] === 'fluid_water' && $proof['fluid']['payload_sha256'] === $fluids['revisions']['technicaldataset:fluid_water@1']['sha256'],'Submitted evidence lacks profile or fluid revisions');
	$check((float)$proof['temperature_spread_K']['value'] === 7.0 && abs($proof['required']['volume_flow_m3_h'] - $h7['required']['volume_flow_m3_h']) < 1e-12 && $proof['density_reference'] === 'supply_temperature' && $proof['required']['known'] === false && !isset($record['original_inputs']['volume_flow_m3_h']),'Submitted hydraulic values: '.json_encode([$proof['temperature_spread_K'],$proof['required'],$proof['density_reference'] ?? null,$record['original_inputs']]));
	$hash = $record['sha256']; unset($record['sha256']); $check(hash_equals($hash,Items_Service_BergcoldSelection::digest($record)),'Hydraulic values not part of the evidence digest');
	$count = (int)$db->fetchOne('SELECT COUNT(*) FROM shopinquirydata');
	foreach([['spreizung' => '5'],['spreizung' => ''],['ruecklauf' => '16']] as $change) $reject(fn() => $submit($values($choice,$change)),'Choice accepted with other hydraulic values: '.json_encode($change));
	$check((int)$db->fetchOne('SELECT COUNT(*) FROM shopinquirydata') === $count,'Rejected hydraulic submission stored an inquiry');
	// Notification and internal summary: spread, temperatures, flows and the data revisions (internal only).
	$config = json_decode($loadForm($hydraulicForm)['fields'],true); $row = $db->fetchRow('SELECT * FROM shopinquirydata WHERE id = ?',[$saved['id']]);
	foreach(['de_DE' => ['Vorlauf / Rücklauf' => '7,0 / 14,0 °C','Temperaturspreizung' => '7 K'],'en_US' => ['Supply / return' => '7.0 / 14.0 °C','Temperature difference' => '7 K']] as $locale => $expected) {
		$translator = new DEEC_Translate($locale); $translator->loadModule('shops');
		$summary = new Shops_Service_InquirySummary($locale,fn($key,$args = []) => $translator->t($key,$args));
		$rows = []; foreach($summary->build($config,$stored($saved['id']),$row,true)['sections'] as $section) foreach($section['rows'] as $entry) $rows[$entry['label']] = $entry['value'];
		$check(array_intersect_key($rows,$expected) == $expected,'Hydraulic summary rows in '.$locale.': '.json_encode($rows,JSON_UNESCAPED_UNICODE));
		$basis = array_values(array_filter($rows,fn($value) => str_contains($value,'fixture:hydraulic:selection r1 · fluid_water r1')));
		$check(count($basis) === 1,'Internal summary lacks the hydraulic basis in '.$locale);
		$publicRows = []; foreach($summary->build($config,$stored($saved['id']),$row)['sections'] as $section) foreach($section['rows'] as $entry) $publicRows[] = $entry['value'];
		$check(!str_contains(implode('|',$publicRows),'fixture:hydraulic'),'Notification exposes the design profile in '.$locale);
	}
	// The form evaluation uses the same inputs: an empty advanced field keeps the standard design.
	$scope(500,$adminSite); $next(); $steps = Shops_Model_FormConfig::normalize($config);
	$evaluate = fn(array $extra) => (new Shops_Service_InquirySelection())->evaluate($steps,$config['_settings'],$values('',$extra),[]);
	$evaluated = $evaluate([]);
	$check((string)($evaluated['inputs']['temperature_spread_K'] ?? '') === '7' && count($evaluated['candidates']) === 3 && $pick($evaluated)['hydraulics']['temperature_spread_K']['value'] === 7.0,'Form evaluation lacks the customer spread: '.json_encode($evaluated['inputs']));
	$check(Shops_Service_InquirySelection::coolingInputs(array_column(array_merge(...array_values($steps)),null,'name'),Shops_Model_FormConfig::bergcoldSettings($steps,$config['_settings']['selection']),$values('',['spreizung' => '']))
		=== ['water_outlet_degC' => '7','ambient_degC' => '35','required_cooling_kW' => $demand],'Form inputs for the hydraulic design');

	// A changed profile invalidates the earlier choice; the stored evidence remains unchanged.
	$import([hydraulicDesignFixture('fixture:hydraulic:selection',$assigned)]);
	$check($pick($public(array_replace($base,['temperature_spread_K' => '7'])))['choice'] === $choice,'Identical profile re-import changed the choice');
	$revised = hydraulicDesignFixture('fixture:hydraulic:selection',$assigned,['6','3','7'],2); $revised->supersedes = (object)['dataset_key' => 'fixture:hydraulic:selection','revision' => 1];
	$import([$revised]);
	$reject(fn() => $submit($values($choice)),'Choice accepted after a profile change');
	$current = $pick($public(array_replace($base,['temperature_spread_K' => '8'])))['hydraulics'];
	$check($current['machine']['temperature_spread_K'] === 7.0 && in_array('temperature_spread_outside_design_range',$current['hints'],true) && $pick($public($base))['hydraulics']['temperature_spread_K']['value'] === 6.0,'Current profile revision not used');
	$historical = $stored($saved['id'])['_selection']['bergcold_public'];
	$check($historical['evidence']['hydraulics']['profile']['revision'] === 1 && $historical['sha256'] === $hash,'Historical hydraulic evidence recalculated');

	// Two profiles for the same machine are ambiguous: no values for that machine, never a silent choice.
	$import([hydraulicDesignFixture('fixture:hydraulic:duplicate',[$second['machine']['sku']])]);
	technicalContext(50,500); $basis = fn() => array_column(array_map(fn($c) => ['sku' => $c['machine']['sku'],'h' => $c['hydraulics']],(new Items_Service_BergcoldAttributes())->compare($base)['candidates']),'h','sku');
	$check($basis()[$second['machine']['sku']]['reasons'] === ['hydraulic_design_profile_ambiguous'] && $pick($public($base))['hydraulics'] === ['status' => 'unavailable','notice' => null],'Ambiguous design profiles chosen silently');
	$db->update('technicaldataset',['status' => 'withdrawn'],['dataset_key = ?' => 'fixture:hydraulic:duplicate']);
	$check($pick($public($base))['hydraulics']['status'] === 'calculated','Withdrawn duplicate still blocks');
	// Synthetic test profiles never give customer values.
	$import([hydraulicDesignFixture('fixture:hydraulic:synthetic',[$first],['5','3','8'],1,'synthetic_test_only')]);
	$check($public($water)['candidates'][0]['hydraulics'] === ['status' => 'unavailable','notice' => null],'Synthetic profile used for customer values');
	$db->update('technicaldataset',['status' => 'withdrawn'],['dataset_key = ?' => 'fixture:hydraulic:synthetic']);

	// A source excluded from public use disables only its own profile publicly; internal planning keeps it.
	$import([hydraulicDesignFixture('fixture:hydraulic:prohibited',[$first])],['production_import_allowed' => false,'provenance_note' => 'Synthetic']);
	$check($public($water)['candidates'][0]['hydraulics'] === ['status' => 'unavailable','notice' => null] && $public($water)['candidates'][1]['hydraulics']['status'] === 'calculated','Prohibited source used publicly or blocked other machines');
	technicalContext(50,500); $check(array_column(array_map(fn($c) => ['sku' => $c['machine']['sku'],'h' => $c['hydraulics']['status']],(new Items_Service_BergcoldAttributes())->compare($water)['candidates']),'h','sku')[$first] === 'calculated','Internal planning lost a profile excluded from public use only');
	$db->update('technicaldataset',['status' => 'withdrawn'],['dataset_key = ?' => 'fixture:hydraulic:prohibited']);

	// Foreign tenant profiles and fluid data are never used; the foreign tenant does not see this owner's profile.
	technicalContext(20,200);
	(new Items_Service_TechnicalDataset())->importJson($bundle([hydraulicDesignFixture('fixture:hydraulic:foreign',$skus)]));
	$reject(fn() => (new Items_Service_TechnicalDataset())->load('machine_hydraulic_design','fixture:hydraulic:selection',2),'Foreign tenant read the design profile');
	$isolated = $public($water);
	$check($isolated['candidates'][0]['hydraulics'] === ['status' => 'unavailable','notice' => null] && $isolated['candidates'][1]['hydraulics']['status'] === 'calculated','Foreign tenant profile used for this owner\'s machines');
	// Back to the standard design 5 K (3 to 8 K) as revision 3 for the browser check.
	$restored = hydraulicDesignFixture('fixture:hydraulic:selection',$assigned,['5','3','8'],3); $restored->supersedes = (object)['dataset_key' => 'fixture:hydraulic:selection','revision' => 2];
	$import([$restored]);
	// Real controller and browser check (tests/ui/inquiry-hydraulics.py) on the same form, machines and current profile revision.
	file_put_contents($work.'/selection-hydraulics-public.json',json_encode(['siteA' => $adminSite,'siteB' => $adminSite,'formid' => $hydraulicForm,'formB' => $hydraulicForm,'machines' => $ids,'demand' => $demand,'sku' => $second['machine']['sku']]));
	echo 'PASS: hydraulic design values from central fluid properties and one assigned design profile, unchanged cooling ranking, contradictions, glycol without double correction, evidence, summaries, revisions, sources and tenants ('.round($seconds,2)." s for 45 machines)\n";
})();
