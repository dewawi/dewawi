<?php

// Water-glycol in the public cooling selection: one central planning profile assigned once to some machines corrects the
// unchanged compressor reference before the demand filter and ranking, with the same numbers as the internal comparison.
(function() use ($db,$adminSite,$newForm,$unboundForm,$loadForm,$mapping,$scope,$adapter,$check,$reject,$service,$enabled,$ids,$work) {
	require_once __DIR__.'/fixtures/fluid-correction.php';
	technicalContext(50,500);
	$skus = array_map(fn($n) => sprintf('ZZZ-SELECTION-%02d',$n),range(0,44)); $assigned = array_slice($skus,0,30);
	$bundle = fn(array $datasets) => Items_Service_TechnicalJson::encode((object)['format' => 'dewawi-technical-import','format_version' => 1,'datasets' => $datasets]);
	$import = function(stdClass $profile) use ($bundle) { technicalContext(50,500); return (new Items_Service_TechnicalDataset())->importJson($bundle([$profile]))['revisions']['technicaldataset:'.$profile->dataset_key.'@'.$profile->revision]; };

	// Form: existing medium, glycol type and concentration fields; the basis is fixed by the form (mass percent).
	$form = $unboundForm;
	$form['requirements'] = array_merge($unboundForm['requirements'],[
		['name' => 'medium','type' => 'select','label' => 'Medium','required' => true,'options' => ['wasser' => 'Wasser','glykol' => 'Wasser-Glykol','sole' => 'Andere']],
		['name' => 'glykol_typ','type' => 'select','label' => 'Glykolart','depends_on' => 'medium','depends_value' => 'glykol','options' => ['' => 'Bitte wählen','eg' => 'Ethylenglykol','pg' => 'Propylenglykol']],
		['name' => 'glykol_anteil','type' => 'number','label' => 'Glykolanteil (Massen-%)','unit' => '%','depends_on' => 'medium','depends_value' => 'glykol','attribs' => ['step' => 'any']]]);
	$form['_settings']['selection']['method'] = Items_Service_SelectionMethods::COOLING;
	$fluid = ['medium_field' => 'medium','water' => ['wasser'],'glycol' => ['glykol'],'type_field' => 'glykol_typ','types' => ['eg' => 'ethylene_glycol_water','pg' => 'propylene_glycol_water'],'concentration_field' => 'glykol_anteil','concentration_basis' => 'mass_fraction'];
	$form['_settings']['selection']['fluid'] = $fluid;
	Shops_Model_FormConfig::normalize($form);
	foreach([['extra' => 1],['water' => ['wasser','glykol']],['types' => ['eg' => 'brine']],['types' => ['xx' => 'ethylene_glycol_water']],['concentration_field' => 'load'],['medium_field' => 'email'],['concentration_basis' => 'percent'],
		['basis_field' => 'glykol_typ','bases' => ['eg' => 'mass_fraction']],['glycol' => []],['water' => 'wasser']] as $change) {
		$invalid = $form; $invalid['_settings']['selection']['fluid'] = array_replace($fluid,$change);
		$reject(fn() => Shops_Model_FormConfig::normalize($invalid),'Invalid fluid settings accepted: '.json_encode($change));
	}
	$fluidForm = $newForm('Synthetic glycol selection',Items_Service_SelectionMethods::COOLING);
	$db->update('shopinquiryform',['fields' => json_encode($form)],['id = ?' => $fluidForm]);
	$service->save($adminSite,array_replace($enabled,['formid' => $fluidForm]),'');
	$check(($mapping($fluidForm)['fluid']['types']['pg'] ?? null) === 'propylene_glycol_water','Selection binding dropped the fluid settings');

	$ip = 0; $next = function() use (&$ip) { $_SERVER['REMOTE_ADDR'] = '203.0.113.'.(++$ip % 250 + 1); array_map('unlink',glob(BASE_PATH.'/cache/submission-rate/*.json') ?: []); };
	$water = ['water_outlet_degC' => '7','ambient_degC' => '35','required_cooling_kW' => '0.1'];
	$glycol = fn(string $percent = '30', string $mixture = 'ethylene_glycol_water', array $base = []) => array_replace($water,$base) + ['fluid_mixture' => $mixture,'fluid_concentration_basis' => 'mass_fraction','fluid_concentration_percent' => $percent];
	$public = function(array $input) use ($scope,$adminSite,$adapter,$mapping,$fluidForm,$next) { $scope(500,$adminSite); $next(); return $adapter->compare($mapping($fluidForm),$input); };
	$profiler = $db->getProfiler();
	$raw = function(array $input) use ($scope,$adminSite,$mapping,$fluidForm,$profiler) {
		$scope(500,$adminSite); $profiler->setEnabled(true); $profiler->clear();
		$out = (new Items_Service_TechnicalDataset())->withPublishedBergcold($mapping($fluidForm),$input,function($publication,$in,$evaluate) {
			$out = [];
			foreach($publication->assignments() as $assignment) { try { $out[$assignment->sku] = $evaluate($assignment); } catch(RuntimeException|InvalidArgumentException $e) { $out[$assignment->sku] = ['rejected' => $e->getMessage()]; } }
			return $out;
		});
		$queries = count(array_filter($profiler->getQueryProfiles() ?: [],fn($q) => in_array('machine_fluid_correction',$q->getQueryParams() ?: [],true)));
		$profiler->setEnabled(false);
		return [$out,$queries];
	};

	// Without any profile water is unchanged and glycol recommends no machine (no silent fallback to water values).
	[$waterBefore] = $raw($water); $publicWater = $public($water);
	$check(count($waterBefore) === 45 && !array_filter($waterBefore,fn($e) => isset($e['fluid_correction'])),'Water evaluation carries a fluid correction');
	$check($public($glycol())['candidates'] === [],'Glycol recommended without a profile');

	// One central planning profile (draft, no approval) assigned once to 30 of the 45 machines.
	$imported = $import(fluidCorrectionFixture('fixture:glycol:selection',$assigned));
	[$waterAfter] = $raw($water);
	$check(Items_Service_BergcoldSelection::encode($waterAfter) === Items_Service_BergcoldSelection::encode($waterBefore) && $public($water) == $publicWater,'Profile changed the water calculation');
	[$evaluations,$queries] = $raw($glycol());
	$check($queries === 1,'Shared profiles not loaded once per calculation: '.$queries);
	foreach($evaluations as $sku => $evaluation) {
		if(isset($evaluation['rejected'])) continue;
		$reference = $waterBefore[$sku]['compressor_sums'];
		$check($evaluation['compressor_sums'] === $reference,'Glycol changed the compressor reference of '.$sku);
		$correction = $evaluation['fluid_correction'];
		if(in_array($sku,$assigned,true)) {
			if($reference['cooling_capacity']['status'] !== 'calculated') continue;
			$check($correction['status'] === 'calculated' && abs($correction['cooling_capacity_kW'] - (float)$reference['cooling_capacity']['value'] * 0.97) < 1e-9 && $correction['reference']['cooling_capacity_kW'] === (float)$reference['cooling_capacity']['value'],'Assigned machine not corrected from its water reference: '.$sku);
			$check($correction['power_input_kW'] === null && $correction['power_input_basis'] === 'unit_power_input','Unit power factor applied to compressor power for '.$sku);
		} else $check($correction['status'] === 'unavailable' && $correction['reasons'] === ['fluid_correction_profile_missing'] && in_array('fluid_correction_profile_missing',$evaluation['reasons'],true),'Unassigned machine corrected: '.$sku);
	}

	// Public: only corrected machines, filtered against the demand and ranked with the corrected capacity.
	$corrected = []; foreach($evaluations as $sku => $evaluation) if(($evaluation['fluid_correction']['status'] ?? null) === 'calculated') $corrected[$sku] = $evaluation['fluid_correction']['cooling_capacity_kW'];
	asort($corrected); $mid = array_key_first($corrected);
	// Demand between the corrected and the water capacity of one machine: water would qualify it, glycol must not.
	$demand = number_format(($corrected[$mid] + $corrected[$mid] / 0.97) / 2,4,'.','');
	$result = $public($glycol('30','ethylene_glycol_water',['required_cooling_kW' => $demand]));
	$check(count($result['candidates']) === 3,'Glycol comparison lacks recommendations');
	$check(in_array($mid,array_column(array_column($public(array_replace($water,['required_cooling_kW' => $demand]))['candidates'],'machine'),'sku'),true),'Water reference no longer covers the demand of the test machine');
	foreach($result['candidates'] as $candidate) {
		$check(in_array($candidate['machine']['sku'],$assigned,true) && $candidate['cooling_capacity_kW'] >= (float)$demand && abs($candidate['deviation_kW'] - ($candidate['cooling_capacity_kW'] - (float)$demand)) < 1e-6,'Public glycol candidate not filtered with the corrected capacity');
		$check(abs($candidate['cooling_capacity_kW'] - $candidate['fluid']['reference_cooling_capacity_kW'] * 0.97) < 1e-9 && $candidate['compressor_cop'] === null && $candidate['power_input_kW'] === null && $candidate['fluid']['mixture'] === 'ethylene_glycol_water' && $candidate['fluid']['level'] === 'planning','Public glycol candidate values');
		$check(!str_contains(json_encode($candidate),'fixture:glycol') && array_keys($candidate['fluid']) === ['mixture','concentration_basis','concentration_percent','reference_cooling_capacity_kW','level'],'Public candidate exposes the profile');
	}
	$candidates = array_column(array_column($result['candidates'],'machine'),'sku');
	$expected = array_filter($corrected,fn($q) => $q >= (float)$demand);
	$check(!in_array($mid,$candidates,true) && $candidates === array_slice(array_keys($expected),0,3),'Ranking not based on corrected capacity: '.json_encode($candidates));
	// The internal comparison of the same owner gives the same corrected numbers.
	technicalContext(50,500); $internal = (new Items_Service_BergcoldAttributes())->compare($glycol('30','ethylene_glycol_water',['required_cooling_kW' => $demand]));
	$internalValues = []; foreach($internal['candidates'] as $candidate) $internalValues[$candidate['machine']['sku'].'/'.$candidate['stage_key']] = $candidate['cooling_capacity_kW'];
	foreach($result['candidates'] as $candidate) $check(($internalValues[$candidate['machine']['sku'].'/'.$candidate['stage_key']] ?? null) === $candidate['cooling_capacity_kW'],'Internal and public glycol results differ for '.$candidate['machine']['sku']);

	// Other media, bases, concentrations, temperatures and freezing limits: no machine, never water values.
	foreach([$glycol('30','propylene_glycol_water'),array_replace($glycol(),['fluid_concentration_basis' => 'volume_fraction']),$glycol('5'),$glycol('55'),$glycol('10','ethylene_glycol_water',['water_outlet_degC' => '-1'])] as $input) $check($public($input)['candidates'] === [],'Unsupported glycol condition recommended: '.json_encode($input));
	foreach([array_diff_key($glycol(),['fluid_mixture' => 1]),array_replace($glycol(),['fluid_mixture' => 'brine']),array_replace($glycol(),['fluid_concentration_percent' => '0']),array_replace($glycol(),['fluid_concentration_percent' => '101']),array_replace($glycol(),['fluid_concentration_percent' => 'NaN'])] as $input) $reject(fn() => $public($input),'Invalid glycol input accepted: '.json_encode($input));

	// Frost protection: the outlet must lie above the freezing point and the method's evaporating temperature (outlet - 5 K) not
	// below it. Water freezes at 0 °C (outlet 5 °C still allowed, 4.9 °C and 0 °C not); 15 % EG freezes at -5.5 °C in the profile
	// (D2A case: outlet -2.4 °C, evaporating -7.4 °C). Internal comparisons name the reason; inquiries remain possible.
	$frost = fn(array $input) => $public(array_replace($input,['required_cooling_kW' => '0.1']));
	$waterAt = fn(string $outlet) => $frost(array_replace($water,['water_outlet_degC' => $outlet]));
	$five = $waterAt('5');
	$check(count($five['candidates']) === 3 && empty($five['limits']),'Water at 5 °C outlet no longer recommended');
	foreach(['4.9','2','0','-5'] as $outlet) { $r = $waterAt($outlet); $check($r['candidates'] === [] && ($r['limits'] ?? []) === ['water_freezing'],'Water recommended with an evaporator below 0 °C at '.$outlet.' °C: '.json_encode($r['limits'] ?? null)); }
	$check(count($frost($glycol('15','ethylene_glycol_water',['water_outlet_degC' => '-0.5']))['candidates']) === 3,'15 % EG with the evaporating temperature at the freezing point refused');
	foreach(['-0.6','-2.4'] as $outlet) { $r = $frost($glycol('15','ethylene_glycol_water',['water_outlet_degC' => $outlet])); $check($r['candidates'] === [] && in_array('fluid_freezing',$r['limits'] ?? [],true),'15 % EG recommended with the evaporating temperature below its freezing point at '.$outlet.' °C'); }
	// Without a frost or medium limit an empty result names a demand above every calculable machine or the operating limits.
	technicalContext(50,500); $largest = max(array_column((new Items_Service_BergcoldAttributes())->compare($water)['candidates'],'cooling_capacity_kW'));
	$check($largest < 1000,'Synthetic machines exceed the published demand range');
	$check(($public(array_replace($water,['required_cooling_kW' => '1000']))['limits'] ?? null) === ['capacity'],'Demand above every machine not named');
	$check(($public($glycol('30','ethylene_glycol_water',['required_cooling_kW' => '1000']))['limits'] ?? null) === ['capacity'],'Glycol demand above every machine not named');
	// Within the published ranges and above frost: a temperature pair at which no published machine is calculable and at least one
	// lies outside its compressor envelope (from the per-machine evaluations of the publication itself).
	$outside = null;
	foreach([35,25,15,10] as $outlet) foreach([55,45,35,25,15,5,-5,-20] as $ambient) {
		if($outside !== null || $outlet - 5 >= $ambient + 15) continue;
		try { [$evaluations] = $raw(array_replace($water,['water_outlet_degC' => (string)$outlet,'ambient_degC' => (string)$ambient])); } catch(InvalidArgumentException $e) { continue; }
		$calculated = array_filter($evaluations,fn($e) => ($e['compressor_sums']['cooling_capacity']['status'] ?? null) === 'calculated');
		if(!$calculated && array_filter($evaluations,fn($e) => preg_grep('/:outside_operating_envelope$/',$e['violations'] ?? []))) $outside = [(string)$outlet,(string)$ambient];
	}
	$check($outside !== null,'No published temperature pair outside the synthetic envelopes');
	$hot = $public(array_replace($water,['water_outlet_degC' => $outside[0],'ambient_degC' => $outside[1]]));
	$check($hot['candidates'] === [] && ($hot['limits'] ?? null) === ['operating_limits'],'Operating limits not named at '.implode('/',$outside).': '.json_encode($hot['limits'] ?? null));
	technicalContext(50,500); $internal = (new Items_Service_BergcoldAttributes())->compare(array_replace($water,['water_outlet_degC' => '0']));
	$check($internal['candidates'] === [] && $internal['rejected'] && !array_filter($internal['rejected'],fn($r) => !in_array('frost_outlet_at_or_below_freezing_point',$r['reasons'],true) && !in_array('assignment_or_revision_unavailable',$r['reasons'],true)),'Internal comparison of water at 0 °C without frost reason');
	$internal = (new Items_Service_BergcoldAttributes())->compare($glycol('15','ethylene_glycol_water',['water_outlet_degC' => '-2.4','required_cooling_kW' => '0.1']));
	$check($internal['candidates'] === [] && array_filter($internal['rejected'],fn($r) => in_array('frost_evaporating_temperature_below_freezing_point',$r['reasons'],true)),'Internal comparison of the D2A glycol case without frost reason');
	$proofFrost = (new Items_Service_BergcoldAttributes())->compare($glycol('15','ethylene_glycol_water',['water_outlet_degC' => '-0.5','required_cooling_kW' => '0.1']))['candidates'][0]['frost_protection'];
	$check($proofFrost['status'] === 'passed' && abs($proofFrost['freezing_degC'] + 5.5) < 1e-9 && $proofFrost['evaporating_degC'] === -5.5 && $proofFrost['freezing_basis'] === 'fluid_correction_profile' && $proofFrost['manufacturer_release'] === 'not_confirmed','Frost evidence of a candidate: '.json_encode($proofFrost));

	// Submission: the form values give the medium; browser factors or capacities are ignored; the evidence names the revision.
	$values = fn(string $choice, array $extra = []) => array_replace(['water' => '7','ambient' => '35','load' => $demand,'medium' => 'glykol','glykol_typ' => 'eg','glykol_anteil' => '30','bergcold_choice' => $choice,'email' => 'sizing-glycol@example.test','privacy' => '1'],$extra);
	$submit = function(array $posted) use ($scope,$adminSite,$adapter,$loadForm,$fluidForm,$next) { $scope(500,$adminSite); $next(); return $adapter->submit($loadForm($fluidForm),$posted,$posted,bin2hex(random_bytes(16))); };
	$choice = $result['candidates'][0]['choice'];
	$saved = $submit($values($choice,['cooling_factor' => '1.2','fluid_correction' => 'forged']));
	$proof = json_decode($db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?',[$saved['id']]),true)['_selection']['bergcold_public']; $record = $proof; $proof = $record['evidence'];
	$check($proof['fluid_correction']['profile']['dataset_key'] === 'fixture:glycol:selection' && $proof['fluid_correction']['profile']['revision'] === 1 && $proof['fluid_correction']['profile']['payload_sha256'] === $imported['sha256'] && $proof['fluid_correction']['factors']['cooling_capacity'] === 0.97,'Submitted evidence lacks the profile revision or factor');
	$check((float)$proof['inputs']['fluid_concentration_percent'] === 30.0 && $proof['cooling_capacity_kW'] === $result['candidates'][0]['cooling_capacity_kW'] && in_array('preliminary_fluid_correction',$proof['fluid_correction']['open_checks'],true),'Submitted evidence medium or capacity');
	$hash = $record['sha256']; unset($record['sha256']); $check(hash_equals($hash,Items_Service_BergcoldSelection::digest($record)) && $record['original_inputs']['fluid_mixture'] === 'ethylene_glycol_water','Fluid correction not part of the evidence digest');
	$count = (int)$db->fetchOne('SELECT COUNT(*) FROM shopinquirydata');
	foreach([['glykol_anteil' => '35'],['glykol_typ' => 'pg'],['medium' => 'wasser'],['glykol_typ' => ''],['medium' => 'sole']] as $change) $reject(fn() => $submit($values($choice,$change)),'Choice accepted with other fluid values: '.json_encode($change));
	$check((int)$db->fetchOne('SELECT COUNT(*) FROM shopinquirydata') === $count,'Rejected glycol submission stored an inquiry');

	// A changed profile invalidates the earlier choice; an identical re-import does not.
	$import(fluidCorrectionFixture('fixture:glycol:selection',$assigned));
	$check($public($glycol('30','ethylene_glycol_water',['required_cooling_kW' => $demand]))['candidates'][0]['choice'] === $choice,'Identical profile re-import changed the choice');
	$revised = fluidCorrectionFixture('fixture:glycol:selection',$assigned,['R454B'],2); $revised->supersedes = (object)['dataset_key' => 'fixture:glycol:selection','revision' => 1]; $revised->data->rows[2]->cooling_capacity = '0.968';
	$import($revised);
	$reject(fn() => $submit($values($choice)),'Choice accepted after a profile change');
	$current = $public($glycol('30','ethylene_glycol_water',['required_cooling_kW' => $demand]))['candidates'];
	$check(abs($current[0]['cooling_capacity_kW'] - $current[0]['fluid']['reference_cooling_capacity_kW'] * 0.968) < 1e-9 && $current[0]['choice'] !== $choice,'Current profile revision not used');
	$historical = json_decode($db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?',[$saved['id']]),true)['_selection']['bergcold_public'];
	$check($historical['evidence']['fluid_correction']['profile']['revision'] === 1 && $historical['sha256'] === $hash,'Historical evidence recalculated');
	$submit($values($current[0]['choice']));

	// Two profiles for the same machine and medium are ambiguous; the machine is not recommended.
	$import(fluidCorrectionFixture('fixture:glycol:duplicate',[$current[0]['machine']['sku']]));
	[$ambiguous] = $raw($glycol());
	$check($ambiguous[$current[0]['machine']['sku']]['fluid_correction']['reasons'] === ['fluid_correction_profile_ambiguous'],'Ambiguous profiles chosen silently');
	$db->update('technicaldataset',['status' => 'withdrawn'],['dataset_key = ?' => 'fixture:glycol:duplicate']);
	[$restored] = $raw($glycol());
	$check($restored[$current[0]['machine']['sku']]['fluid_correction']['status'] === 'calculated','Withdrawn duplicate still blocks');
	// A profile of another refrigerant does not correct the R454B machines.
	$withdrawn = $db->fetchPairs('SELECT id, status FROM technicaldataset WHERE dataset_key = ?',['fixture:glycol:selection']);
	$db->update('technicaldataset',['status' => 'withdrawn'],['dataset_key = ?' => 'fixture:glycol:selection']);
	$import(fluidCorrectionFixture('fixture:glycol:r410a',$assigned,['R410A']));
	[$mismatch] = $raw($glycol());
	$check($mismatch[$assigned[0]]['fluid_correction']['reasons'] === ['fluid_correction_refrigerant_mismatch'] && $public($glycol())['candidates'] === [],'Profile of another refrigerant applied');
	$db->update('technicaldataset',['status' => 'withdrawn'],['dataset_key = ?' => 'fixture:glycol:r410a']);
	foreach($withdrawn as $id => $status) $db->update('technicaldataset',['status' => $status],['id = ?' => $id]);

	// A source excluded from public use disables only its own profile, never the water selection.
	$prohibited = fluidCorrectionFixture('fixture:glycol:prohibited',[$assigned[0]],['R454B']); $prohibited->data->mixture = 'propylene_glycol_water';
	technicalContext(50,500); (new Items_Service_TechnicalDataset())->importJson(Items_Service_TechnicalJson::encode((object)['format' => 'dewawi-technical-import','format_version' => 1,'production_import_allowed' => false,'provenance_note' => 'Synthetic','datasets' => [$prohibited]]));
	[$blocked] = $raw($glycol('30','propylene_glycol_water'));
	$check($blocked[$assigned[0]]['fluid_correction']['reasons'] === ['fluid_correction_source_not_released'] && $blocked[$assigned[1]]['fluid_correction']['reasons'] !== ['fluid_correction_source_not_released'] && count($public($water)['candidates']) === 3 && count($public($glycol('30','ethylene_glycol_water',['required_cooling_kW' => $demand]))['candidates']) === 3,'Prohibited source used publicly or blocked other machines');
	technicalContext(50,500); $check(in_array($assigned[0],array_column(array_column((new Items_Service_BergcoldAttributes())->compare($glycol('30','propylene_glycol_water'))['candidates'],'machine'),'sku'),true),'Internal planning lost a profile excluded from public use only');
	$db->update('technicaldataset',['status' => 'withdrawn'],['dataset_key = ?' => 'fixture:glycol:prohibited']);

	// Foreign tenant profiles are never used; the foreign tenant does not see this owner's profile.
	technicalContext(20,200);
	(new Items_Service_TechnicalDataset())->importJson(Items_Service_TechnicalJson::encode((object)['format' => 'dewawi-technical-import','format_version' => 1,'datasets' => [fluidCorrectionFixture('fixture:glycol:foreign',$skus)]]));
	$reject(fn() => (new Items_Service_TechnicalDataset())->load('machine_fluid_correction','fixture:glycol:selection',1),'Foreign tenant read the profile');
	[$isolated] = $raw($glycol());
	$check($isolated[$skus[44]]['fluid_correction']['reasons'] === ['fluid_correction_profile_missing'],'Foreign tenant profile corrected this owner\'s machine');

	// The form evaluation: glycol calculates with the preliminary note, incomplete details lead to the individual sizing.
	$scope(500,$adminSite); $next(); $config = Shops_Model_FormConfig::decode($loadForm($fluidForm)['fields']); $steps = Shops_Model_FormConfig::normalize($config);
	$evaluate = fn(array $extra) => (new Shops_Service_InquirySelection())->evaluate($steps,$config['_settings'],$values('',$extra),[]);
	$ok = $evaluate([]); $incomplete = $evaluate(['glykol_typ' => '']); $other = $evaluate(['medium' => 'sole']); $plain = $evaluate(['medium' => 'wasser','glykol_typ' => '','glykol_anteil' => '']);
	$check(count($ok['candidates'] ?? []) === 3 && in_array('preliminary_fluid_correction',$ok['reasons'],true) && !in_array('fluid_not_verified',$ok['reasons'],true),'Glycol form evaluation');
	$check(in_array('fluid_not_verified',$incomplete['reasons'],true) && empty($incomplete['candidates']) && in_array('fluid_not_verified',$other['reasons'],true),'Incomplete glycol or other medium calculated');
	$check(!in_array('preliminary_fluid_correction',$plain['reasons'],true) && count($plain['candidates'] ?? []) === 3,'Water form evaluation changed');
	technicalContext(50,500);
	// Real controller and browser check (tests/ui/inquiry-glycol.py) on the same form, machines and current profile revision.
	file_put_contents($work.'/selection-fluid-public.json',json_encode(['siteA' => $adminSite,'siteB' => $adminSite,'formid' => $fluidForm,'formB' => $fluidForm,'machines' => $ids,'demand' => $demand]));
	echo "PASS: water-glycol planning profile assigned once corrects the selection before filter and ranking, identical internal/public values, evidence, revisions, sources and tenants\n";
})();
