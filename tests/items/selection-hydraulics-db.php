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
		$advanced('spreizung','Temperaturspreizung','K'),$advanced('ruecklauf','Rücklauftemperatur','°C'),$advanced('volumenstrom','Bekannter Volumenstrom','m³/h'),$advanced('differenzdruck','Externer Differenzdruck','bar')]);
	$form['_settings']['selection']['method'] = Items_Service_SelectionMethods::COOLING;
	$hydraulics = ['spread_field' => 'spreizung','return_field' => 'ruecklauf','flow_field' => 'volumenstrom','pressure_field' => 'differenzdruck'];
	$form['_settings']['selection']['hydraulics'] = $hydraulics;
	Shops_Model_FormConfig::normalize($form);
	foreach([['extra' => 'spreizung'],['spread_field' => 'load'],['spread_field' => 'email'],['return_field' => 'spreizung'],['flow_field' => 'ruecklauf'],['pressure_field' => 'spreizung'],['pressure_field' => 'volumenstrom'],['spread_field' => 'missing'],['spread_field' => ['spreizung']]] as $change) {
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
	// Reserve warnings follow the design profile (part load, tight reserve target); the cooling values and order must not.
	$cooling = fn(array $result) => array_map(fn($c) => array_diff_key($c,['hydraulics' => 1,'choice' => 1,'warnings' => 1]),$result['candidates']);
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
	$check($after['candidates'][0]['hydraulics'] === ['status' => 'unavailable','notice' => null] && !in_array('part_load',$after['candidates'][0]['warnings'],true),'Unassigned machine got hydraulic values or a reserve class');
	$check(!array_filter($before['candidates'],fn($c) => array_intersect(['part_load','tight_reserve'],$c['warnings'])),'Reserve classified without a design profile');
	foreach(array_slice($after['candidates'],1) as $candidate) {
		$h = $candidate['hydraulics'];
		$check($h['status'] === 'calculated' && $h['temperature_spread_K'] === ['value' => 5.0,'source' => 'profile_default','min' => 3.0,'max' => 8.0] && $h['supply_degC'] === 7.0 && $h['return_degC'] === 12.0,'Default spread not applied for '.$candidate['machine']['sku']);
		$check(abs($h['machine']['volume_flow_m3_h'] - $flow($waterData,$candidate['cooling_capacity_kW'],5)) < 1e-9 && abs($h['required']['volume_flow_m3_h'] - $flow($waterData,0.1,5)) < 1e-12 && $h['required']['known'] === false,'Public flows differ from the fluid properties for '.$candidate['machine']['sku']);
		$check(abs($h['machine_range']['volume_flow_min_m3_h'] - $flow($waterData,$candidate['cooling_capacity_kW'],8)) < 1e-9 && abs($h['machine_range']['volume_flow_max_m3_h'] - $flow($waterData,$candidate['cooling_capacity_kW'],3)) < 1e-9,'Machine flow range');
		// A tiny demand at the default spread is ordinary part load: requestable, without an adjustment hint.
		$check($h['flow_status'] === 'part_load' && $h['hints'] === [],'Part load marked for hydraulic adjustment');
		$check(in_array('part_load',$candidate['warnings'],true) && !in_array('tight_reserve',$candidate['warnings'],true),'Clearly larger machine not marked as part load for '.$candidate['machine']['sku']);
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
	// Pump design targets (revision 3, back to 5 K from 3 to 8 K): P2/P3/P5 with 0.5 bar internal loss, twin and variable-speed pumps.
	$cooled = $cooling($public($base));
	$restored = hydraulicDesignFixture('fixture:hydraulic:selection',$assigned,['5','3','8'],3,'operator_specification',hydraulicPumps()); $restored->supersedes = (object)['dataset_key' => 'fixture:hydraulic:selection','revision' => 2];
	$pumpProfile = $import([$restored])['revisions']['technicaldataset:fixture:hydraulic:selection@3'];
	$plain = $pick($public($base));
	$check($cooling($public($base)) === $cooled && $plain['hydraulics']['pumps']['status'] === 'not_stated' && $plain['hydraulics']['pumps']['suggested_class'] === null,'Pump data changed the cooling calculation');
	$check(array_map(fn($c) => [$c['pressure_class'],$c['available_pressure_bar'],array_column($c['options'],'option_code')],$plain['hydraulics']['pumps']['classes']) === [['P2',1.5,['P2','D2']],['P3',2.5,['P3','D3','IP3']],['P5',4.5,['P5','D5']]],'Public pump classes');
	$check(!str_contains(json_encode($plain),'internal_pressure_loss') && !str_contains(json_encode($plain),'mounting') && !str_contains(json_encode($plain),'gross'),'Public pump data exposes internal values');
	$stated = $pick($public(array_replace($base,['external_pressure_bar' => '2'])));
	$check($stated['hydraulics']['pumps']['suggested_class'] === 'P3' && $stated['hydraulics']['pumps']['required_external_bar'] === 2.0 && $stated['choice'] !== $plain['choice'] && $cooling($public(array_replace($base,['external_pressure_bar' => '2']))) === $cooled,'Pressure class suggestion');
	$check($pick($public(array_replace($base,['external_pressure_bar' => '4.6'])))['hydraulics']['pumps']['status'] === 'above_classes','Pressure above the standard classes');
	// Submission: the stated pressure and the suggested class are documented; the internal loss stays internal.
	$saved = $submit($values($pick($public(array_replace($base,['temperature_spread_K' => '7','external_pressure_bar' => '2'])))['choice'],['differenzdruck' => '2']));
	$proof = $stored($saved['id'])['_selection']['bergcold_public']['evidence']['hydraulics'];
	$check($proof['profile']['revision'] === 3 && $proof['profile']['payload_sha256'] === $pumpProfile['sha256'] && $proof['pumps']['internal_pressure_loss_bar'] == 0.5 && $proof['pumps']['suggested_class'] === 'P3' && $proof['pumps']['required_external_bar'] == 2,'Pump evidence');
	$reject(fn() => $submit($values($pick($public(array_replace($base,['temperature_spread_K' => '7','external_pressure_bar' => '2'])))['choice'],['differenzdruck' => '3'])),'Choice accepted with another pressure');
	$row = $db->fetchRow('SELECT * FROM shopinquirydata WHERE id = ?',[$saved['id']]);
	$german = new DEEC_Translate('de_DE'); $german->loadModule('shops'); $summary = new Shops_Service_InquirySummary('de_DE',fn($key,$args = []) => $german->t($key,$args));
	$rows = []; foreach($summary->build($config,$stored($saved['id']),$row,true)['sections'] as $section) foreach($section['rows'] as $entry) $rows[$section['key'].':'.$entry['label']] = $entry['value'];
	$check(($rows['selected:Externer Differenzdruck (Angabe)'] ?? null) === '2,00 bar' && ($rows['selected:Passende Pumpendruckstufe'] ?? null) === 'P3, D3, IP3 (verfügbar ca. 2,5 bar, Auslegungsziel)' && str_contains($rows['technical:Hydraulische Grundlage'] ?? '','interner Druckverlust 0,50 bar'),'Pump summary rows: '.json_encode($rows,JSON_UNESCAPED_UNICODE));
	$publicRows = []; foreach($summary->build($config,$stored($saved['id']),$row)['sections'] as $section) foreach($section['rows'] as $entry) $publicRows[] = $entry['value'];
	$check(!str_contains(implode('|',$publicRows),'Druckverlust'),'Notification exposes the internal loss');
	// Chosen pump options in the equipment summary and quote notes carry the design target of their class.
	$equipmentRows = (new ReflectionMethod(Shops_Service_InquirySummary::class,'equipmentRows'))->invoke($summary,['included' => [],'included_complete' => true,'supplier' => [],'totals' => null,
		'selected' => [['key' => 'a','group' => 'Hydraulik','code' => 'D3','title' => 'Doppelpumpe D3','status' => 'priced','price' => '900.0000','currency' => 'EUR'],['key' => 'b','group' => 'Schallschutz','code' => 'SH','title' => 'Schallhaube','status' => 'priced','price' => '420.5000','currency' => 'EUR']]],false,$proof);
	$check(array_column($equipmentRows,'value') === ['Doppelpumpe D3 (D3) – + 900,00 EUR · verfügbarer Differenzdruck ca. 2,5 bar (Auslegungsziel)','Schallhaube (SH) – + 420,50 EUR'],'Pump design target in the equipment summary: '.json_encode(array_column($equipmentRows,'value'),JSON_UNESCAPED_UNICODE));

	// Equipment step: the maintained pump options of the model show the design target of their class, compare a stated pressure,
	// explain twin and variable-speed pumps, and are never preselected; prices and the offer digest stay unchanged.
	$scope(500,$adminSite);
	$item = (new Shops_Model_DbTable_Item())->getItemBySku($second['machine']['sku']);
	$set = (int)$db->fetchOne('SELECT id FROM itemoptset WHERE parentid = ? AND title = ? AND clientid = 500',[$item['id'],'Hydraulik']);
	$check($set > 0,'Equipment fixture lacks the hydraulic option group');
	// HP references the P3 variant explicitly (its code is no profile code); P2 and HP are maintained as recommended.
	foreach([['D3','Doppelpumpe D3','900.0000',null,null],['IP3','Frequenzgeregelte Pumpe IP3','1100.0000',null,null],['HP','Hochdruckpumpe','1000.0000','hydraulic_pump:P3',1]] as $n => [$code,$title,$price,$reference,$recommended]) $db->insert('itemopt',['parentid' => $item['id'],'itemid' => $item['id'],'optsetid' => $set,'sku' => $code,'title' => $title,'price' => $price,'technicalref' => $reference,'recommended' => $recommended,'ordering' => 20 + $n,'clientid' => 500,'uom' => 'Stk.','quantity' => 1]);
	$db->update('itemopt',['recommended' => 1],['optsetid = ?' => $set,'sku = ?' => 'P2']);
	$equipment = ['field' => 'ausstattung','rules' => [],'hints' => []];
	$offer = (new Shops_Service_SelectionEquipment())->offer($item,null,false,$equipment,[],[],'');
	$offer['hydraulics'] = $stated['hydraulics']; $offer['explanations'] = (new Items_Service_SelectionMethods())->explanations($mapping($hydraulicForm));
	$offer = Shops_Service_SelectionEquipment::technical($offer,$offer['hydraulics']);
	$pumpOptions = array_column(array_merge(...array_column($offer['groups'],'options')),null,'code');
	$check($pumpOptions['HP']['pump']['pressure_class'] === 'P3' && $pumpOptions['HP']['pump']['fit'] === 'suggested' && $pumpOptions['HP']['recommended'] && $pumpOptions['P2']['pump']['fit'] === 'low' && !$pumpOptions['P2']['recommended'] && !isset($pumpOptions['P1']['pump']),'Technical pump reference or fitting recommendation: '.json_encode(array_map(fn($o) => [$o['pump'] ?? null,$o['recommended']],$pumpOptions)));
	$check($offer['digest'] === (new Shops_Service_SelectionEquipment())->offer($item,null,false,$equipment,[],[],'')['digest'] && !array_filter(array_merge(...array_column($offer['groups'],'options')),fn($o) => $o['selected']),'Pump data changed or preselected the equipment');
	// The translate view helper of this process may be the application's (DEEC_Translate) or ZF1's (Zend_Translate): provide both.
	$languages = dirname(__DIR__,2).'/languages/de_DE';
	$previous = array_map(fn($key) => Zend_Registry::isRegistered($key) ? Zend_Registry::get($key) : null,['DEEC_Translate' => 'DEEC_Translate','Zend_Translate' => 'Zend_Translate']);
	Zend_Registry::set('DEEC_Translate',$german); Zend_Registry::set('Zend_Translate',new Zend_Translate('array',array_merge(require $languages.'/default/messages.php',require $languages.'/shops/shops.php'),'de'));
	$view = new Zend_View(); $view->addScriptPath(dirname(__DIR__,2).'/application/modules/shops/views/scripts'); $view->addHelperPath(dirname(__DIR__,2).'/application/views/helpers','Zend_View_Helper');
	$html = html_entity_decode($view->partial('inquiry/equipment.phtml',['selection' => $offer]),ENT_QUOTES,'UTF-8');
	foreach($previous as $key => $value) if($value !== null) Zend_Registry::set($key,$value);
	$option = function(string $title) use ($html): string { $start = strpos($html,'>'.$title.'<'); $end = strpos($html,'</li>',$start); return $start === false ? '' : substr($html,$start,$end - $start); };
	$check(str_contains($option('Pumpe P2'),'verfügbarer Differenzdruck als Auslegungsziel ca. 1,5 bar') && str_contains($option('Pumpe P2'),'Geringer als Ihr angegebener Differenzdruck von 2 bar') && !str_contains($option('Pumpe P1'),'Differenzdruck'),'P2 design target or P1 without pump data: '.$option('Pumpe P2'));
	$check(str_contains($option('Doppelpumpe D3'),'ca. 2,5 bar') && str_contains($option('Doppelpumpe D3'),'Passend zu Ihrem angegebenen Differenzdruck von 2 bar') && str_contains($option('Doppelpumpe D3'),'verdoppeln sich dadurch nicht'),'Twin pump target');
	$check(str_contains($option('Frequenzgeregelte Pumpe IP3'),'Eine frequenzgeregelte Kreislaufpumpe kann an den erforderlichen hydraulischen Betriebspunkt angepasst werden. Dadurch sind insbesondere bei reduziertem Durchfluss oder geringerem Anlagenwiderstand Energieeinsparungen möglich. Der erforderliche Mindestvolumenstrom des Kaltwassersatzes muss jederzeit eingehalten werden.') && str_contains($option('Frequenzgeregelte Pumpe IP3'),'ca. 2,5 bar'),'Variable-speed pump explanation');
	$check(str_contains($option('Pumpe P2'),'Auslegungsvolumenstrom '.number_format($stated['hydraulics']['machine']['volume_flow_m3_h'],2,',','.').' m³/h') && !preg_match('/data-equipment-option="[^"]+"[^>]*checked/',$html) && !preg_match('/%|Energieeinsparungen von/',$option('Frequenzgeregelte Pumpe IP3')),'Equipment pump details');
	$check(str_contains($option('Hochdruckpumpe'),'ca. 2,5 bar') && str_contains($option('Hochdruckpumpe'),'Passend zu Ihrem angegebenen Differenzdruck') && str_contains($option('Hochdruckpumpe'),'Empfohlen') && !str_contains($option('Pumpe P2'),'Empfohlen'),'Referenced pump or recommendation display: '.$option('Hochdruckpumpe'));
	// The documented choice names the referenced variant, so the summary carries the design target of P3.
	$hpEntry = ['key' => 'c','group' => 'Hydraulik','code' => 'HP','title' => 'Hochdruckpumpe','status' => 'priced','price' => '1000.0000','currency' => 'EUR','technical' => ['kind' => 'hydraulic_pump','variant' => 'P3']];
	$hpRows = (new ReflectionMethod(Shops_Service_InquirySummary::class,'equipmentRows'))->invoke($summary,['included' => [],'included_complete' => true,'supplier' => [],'totals' => null,'selected' => [$hpEntry]],false,$proof);
	$check(array_column($hpRows,'value') === ['Hochdruckpumpe (HP) – + 1.000,00 EUR · verfügbarer Differenzdruck ca. 2,5 bar (Auslegungsziel)'],'Referenced pump in the summary: '.json_encode(array_column($hpRows,'value'),JSON_UNESCAPED_UNICODE));
	$db->delete('itemopt',['optsetid = ?' => $set,'sku IN (?)' => ['D3','IP3','HP']]);
	$db->update('itemopt',['recommended' => null],['optsetid = ?' => $set,'sku = ?' => 'P2']);
	// Tight reserve: only with the operator target of the machine's design profile; a reserve at or above it and every reserve
	// without a target stay unmarked. Neither changes the cooling values or the order.
	$firstSku = $before['candidates'][0]['machine']['sku']; $firstCapacity = $before['candidates'][0]['cooling_capacity_kW'];
	$near = fn(float $share) => array_replace($water,['required_cooling_kW' => number_format($firstCapacity * $share,4,'.','')]);
	$warnings = fn(array $input) => array_column(array_map(fn($c) => ['sku' => $c['machine']['sku'],'w' => $c['warnings']],$public($input)['candidates']),'w','sku')[$firstSku] ?? null;
	$untargeted = $cooling($public($near(0.97)));
	$plainReserve = fn(array $input) => !in_array('tight_reserve',$warnings($input) ?? ['tight_reserve'],true);
	$check($plainReserve($near(0.97)),'Tight reserve marked without an operator target');
	foreach(['0','-1','100.1','abc'] as $target) { $invalid = hydraulicDesignFixture('fixture:hydraulic:tight',[$firstSku]); $invalid->data->tight_reserve_below_percent = $target; $reject(fn() => $import([$invalid]),'Invalid tight reserve target accepted: '.$target); }
	$tight = hydraulicDesignFixture('fixture:hydraulic:tight',[$firstSku]); $tight->data->tight_reserve_below_percent = '5';
	$import([$tight]);
	$check(in_array('tight_reserve',$warnings($near(0.97)),true) && $plainReserve($near(0.94)) && $cooling($public($near(0.97))) === $untargeted,'Tight reserve target not applied or changed the cooling result');
	technicalContext(50,500); $reserve = array_column(array_map(fn($c) => ['sku' => $c['machine']['sku'],'r' => $c['reserve']],(new Items_Service_BergcoldAttributes())->compare($near(0.97))['candidates']),'r','sku')[$firstSku];
	$check($reserve['classes'] === ['tight'] && $reserve['tight_below_percent'] === '5' && $reserve['flow_status'] === 'inside','Internal reserve classification: '.json_encode($reserve));
	$db->update('technicaldataset',['status' => 'withdrawn'],['dataset_key = ?' => 'fixture:hydraulic:tight']);
	$check($plainReserve($near(0.97)),'Withdrawn tight reserve target still applied');
	// Real controller and browser check (tests/ui/inquiry-hydraulics.py) on the same form, machines and current profile revision.
	file_put_contents($work.'/selection-hydraulics-public.json',json_encode(['siteA' => $adminSite,'siteB' => $adminSite,'formid' => $hydraulicForm,'formB' => $hydraulicForm,'machines' => $ids,'demand' => $demand,'sku' => $second['machine']['sku']]));
	echo 'PASS: hydraulic design values from central fluid properties and one assigned design profile, unchanged cooling ranking, contradictions, glycol without double correction, pump pressure classes and suggestion, equipment pump targets, evidence, summaries, revisions, sources and tenants ('.round($seconds,2)." s for 45 machines)\n";
})();
