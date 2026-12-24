<?php

// Technical comparison with a reference article (successor, alternative, similar product): the internal sizing rules for explicit
// own articles at the standard rating point or a stated operating point, nothing stored. State: 45 synthetic machines of tenant 500.
(function() use ($db,$check,$reject) {
	technicalContext(50,500);
	$id = fn(int $n) => (int)$db->fetchOne('SELECT id FROM item WHERE clientid = 500 AND deleted = 0 AND sku = ?',[sprintf('ZZZ-SELECTION-%02d',$n)]);
	$ref = $id(5); $others = array_map($id,range(0,9)); $comparison = new Items_Service_SelectionComparison();
	$oracle = function(array $values) { technicalContext(50,500); $out = []; foreach((new Items_Service_BergcoldAttributes())->compare($values + ['required_cooling_kW' => '1'])['candidates'] as $c) $out[(int)$c['machine']['id']] = $c; return $out; };
	$tables = fn() => $db->fetchAll('CHECKSUM TABLE item, itematr, itematrset, technicaldataset, itemtechnicalprofile, selectionconfiguration, selectionrevision');
	$before = $tables();

	// Standard rating point: the reference capacity is the demand; values, order and properties are those of the internal sizing.
	$expected = $oracle(Items_Service_CompressorCoolingSelection::RATING_POINT);
	$r = $comparison->compare($ref,array_merge($others,[$ref,$others[0]]));
	$check($r['version'] === Items_Service_SelectionComparison::VERSION && $r['method'] === Items_Service_SelectionMethods::COOLING && $r['basis'] === 'standard_rating_point' && $r['inputs'] === array_diff_key(Items_Service_BergcoldSelection::inputs(Items_Service_CompressorCoolingSelection::RATING_POINT + ['required_cooling_kW' => '1']),['required_cooling_kW' => 1])
		&& $r['demand_basis'] === 'reference' && $r['demand_kW'] === $expected[$ref]['cooling_capacity_kW'] && $r['release'] === 'not_confirmed','Standard point comparison: '.json_encode(array_diff_key($r,['items' => 1,'reference' => 1])));
	$check($r['reference']['itemid'] === $ref && $r['reference']['status'] === 'suitable' && $r['reference']['deviation_kW'] === 0.0,'Reference entry: '.json_encode($r['reference']));
	$check(count($r['items']) === 9 && !in_array($ref,array_column($r['items'],'itemid'),true),'Reference or duplicates compared');
	$order = []; foreach($r['items'] as $e) {
		$c = $expected[$e['itemid']] ?? null; $order[] = [$e['status'] === 'suitable' ? 0 : 1,abs($e['deviation_kW'])];
		$check($c !== null && $e['cooling_capacity_kW'] === $c['cooling_capacity_kW'] && $e['power_input_kW'] === $c['power_input_kW'] && $e['compressor_cop'] === $c['compressor_cop'] && $e['sku'] === $c['machine']['sku']
			&& $e['status'] === ($c['cooling_capacity_kW'] >= $r['demand_kW'] ? 'suitable' : 'insufficient_capacity') && abs($e['deviation_kW'] - ($c['cooling_capacity_kW'] - $r['demand_kW'])) < 1e-9
			&& $e['properties']['compressor_count'] === $c['compressor_count'] && $e['properties']['circuit_count'] === $c['circuit_count'] && is_array($e['differences']),'Entry differs from the internal sizing: '.json_encode($e));
	}
	$sorted = $order; sort($sorted); $check($order === $sorted,'Comparison not ordered by status and deviation');

	// A stated operating point and demand decide suitability; the reference is classified against the same demand.
	$capacities = array_column($r['items'],'cooling_capacity_kW'); sort($capacities); $demand = (string)round(($capacities[3] + $capacities[4]) / 2,3);
	$s = $comparison->compare($ref,$others,['water_outlet_degC' => '7','ambient_degC' => '35','required_cooling_kW' => $demand]);
	$check($s['basis'] === 'operating_point' && $s['demand_basis'] === 'stated' && $s['demand_kW'] === (float)$demand && $s['inputs']['required_cooling_kW'] === Items_Service_BergcoldSelection::inputs(['water_outlet_degC' => '7','ambient_degC' => '35','required_cooling_kW' => $demand])['required_cooling_kW']
		&& count(array_filter($s['items'],fn($e) => $e['status'] === 'suitable')) === count(array_filter($capacities,fn($q) => $q >= (float)$demand)) && in_array($s['reference']['status'],['suitable','insufficient_capacity'],true),'Stated demand not applied: '.json_encode($s['reference']));

	// Frost and operating limits are named per machine as in the internal sizing; nothing is suitable then.
	$seen = [];
	foreach([['2','35'],['7','60'],['25','35'],['25','45']] as [$outlet,$ambient]) {
		$point = ['water_outlet_degC' => $outlet,'ambient_degC' => $ambient]; technicalContext(50,500); $internal = (new Items_Service_BergcoldAttributes())->compare($point + ['required_cooling_kW' => '1']);
		$calculated = []; foreach($internal['candidates'] as $c) $calculated[(int)$c['machine']['id']] = true;
		$reasons = []; foreach($internal['rejected'] as $rejected) $reasons[$rejected['sku']] = array_merge($reasons[$rejected['sku']] ?? [],$rejected['reasons']);
		$l = $comparison->compare($ref,$others,$point);
		foreach(array_merge([$l['reference']],$l['items']) as $e) {
			$own = $reasons[$e['sku']] ?? [];
			$status = isset($calculated[$e['itemid']]) ? null : (preg_grep('/^frost_/',$own) ? 'frost' : (preg_grep('/(^|:)outside_operating_envelope$/',$own) ? 'operating_limits' : 'not_evaluable'));
			$check($status === null ? in_array($e['status'],['suitable','insufficient_capacity','not_evaluable'],true) : $e['status'] === $status,'Limit at '.$outlet.'/'.$ambient.' differs from the internal sizing: '.json_encode($e));
			$seen[$e['status']] = true;
		}
	}
	$check(isset($seen['frost'],$seen['operating_limits']),'Frost or operating limits not exercised: '.json_encode(array_keys($seen)));
	// Water-glycol: corrected capacities of the internal sizing; machines without a correction profile are not evaluable.
	$glycol = ['water_outlet_degC' => '7','ambient_degC' => '35','fluid_mixture' => 'ethylene_glycol_water','fluid_concentration_basis' => 'mass_fraction','fluid_concentration_percent' => '30'];
	$corrected = $oracle($glycol); $g = $comparison->compare($ref,array_map($id,range(25,34)),$glycol);
	foreach($g['items'] as $e) $check(isset($corrected[$e['itemid']]) ? $e['cooling_capacity_kW'] === $corrected[$e['itemid']]['cooling_capacity_kW'] : $e['status'] === 'not_evaluable','Glycol comparison differs: '.json_encode($e));
	$check(count(array_filter($g['items'],fn($e) => $e['status'] === 'not_evaluable')) === count(array_diff(array_map($id,range(25,34)),array_keys($corrected))),'Glycol machines without profile evaluated');

	// Readers see the main limit of a rejected machine and its specific causes on demand, without the method's assumptions.
	$check(Items_Service_BergcoldSelection::limit(['fixed_temperature_approaches_are_assumptions','compressor1:outside_operating_envelope','frost_outlet_at_or_below_freezing_point']) === 'frost'
		&& Items_Service_BergcoldSelection::limit(['fluid_correction_freezing_limit_violated']) === 'frost' && Items_Service_BergcoldSelection::limit(['compressor2:outside_operating_envelope','fluid_correction_reference_unavailable']) === 'operating_limits'
		&& Items_Service_BergcoldSelection::limit(['fluid_correction_profile_missing']) === 'fluid' && Items_Service_BergcoldSelection::limit(['BERGCOLD_ATTRIBUTE_OPT_IN']) === 'data' && Items_Service_BergcoldSelection::limit([]) === 'data'
		&& Items_Service_BergcoldSelection::causes(['fixed_temperature_approaches_are_assumptions','compressor1:mathematical_reference_only','compressor1:outside_operating_envelope']) === ['compressor1:outside_operating_envelope'],'Limit or causes of rejected machines');
	$view = new Zend_View(); $view->addScriptPath(dirname(__DIR__,2).'/application/modules/items/views/scripts');
	$previous = Zend_Registry::isRegistered('Zend_Translate') ? Zend_Registry::get('Zend_Translate') : null;
	Zend_Registry::set('Zend_Translate',new Zend_Translate('array',(require dirname(__DIR__,2).'/languages/de_DE/default/messages.php') + (require dirname(__DIR__,2).'/languages/de_DE/items/item.php'),'de'));
	$texts = ['frost' => 'Frostgefahr','operating_limits' => 'Einsatzgrenzen des Verdichters','fluid' => 'Wasser-Glykol-Korrektur','data' => 'Technische Daten der Maschine']; $shown = [];
	foreach([['2','35'],['7','60'],['25','35'],['25','45']] as [$outlet,$ambient]) {
		technicalContext(50,500); $internal = (new Items_Service_BergcoldAttributes())->compare(['water_outlet_degC' => $outlet,'ambient_degC' => $ambient,'required_cooling_kW' => '1']);
		$html = $view->partial('item/bergcold.phtml',['comparison' => $internal,'url' => '/items/item/technical/id/1','csrf' => 'fixture','inputs' => []]); $html = substr($html,(int)strrpos($html,'<h4>')); // the rejected list
		foreach(array_unique(array_map(fn($r) => Items_Service_BergcoldSelection::limit($r['reasons']),$internal['rejected'])) as $limit) { $check(str_contains($html,$texts[$limit]),'Main limit not shown at '.$outlet.'/'.$ambient.': '.$limit); $shown[$limit] = true; }
		$check(!str_contains($html,'fixed_temperature_approaches_are_assumptions') && !str_contains($html,'SELECTION_LIMIT_'),'Assumptions or untranslated limit at '.$outlet.'/'.$ambient);
		if(str_contains($html,'<summary>Prüfgründe</summary>')) $shown['details'] = true;
	}
	$check(isset($shown['frost'],$shown['operating_limits'],$shown['details']),'Frost, operating limits or check reasons never shown: '.json_encode(array_keys($shown)));
	// Calculated candidates: a review note shared by all is stated once, the others on their candidate; the evidence keeps the specific reasons.
	$check(Items_Service_BergcoldSelection::notes(['fixed_temperature_approaches_are_assumptions','compressor2:revision_not_approved']) === ['unapproved'] && Items_Service_BergcoldSelection::notes(['refrigerant_mass_flow:incomplete_or_out_of_range','compressor_cop:out_of_range']) === ['incomplete']
		&& Items_Service_BergcoldSelection::notes(['incomplete_curve_basis_mathematical_reference_only','revision_not_approved']) === ['unapproved','incomplete'] && Items_Service_BergcoldSelection::notes(['auxiliary_power_unknown','mathematical_reference_only']) === [],'Review notes of candidates');
	technicalContext(50,500); $mixed = (new Items_Service_BergcoldAttributes())->compare(['water_outlet_degC' => '10','ambient_degC' => '35','required_cooling_kW' => '1']); $n = count($mixed['candidates']);
	$summary = new Shops_Service_InquirySummary(Zend_Registry::isRegistered('DEEC_Translate') ? Zend_Registry::get('DEEC_Translate')->getLocale() : 'de_DE');
	$check((new Shops_Service_InquirySummary('de_DE'))->number('5e1',1) === '50,0' && (new Shops_Service_InquirySummary('en_US'))->number('-2.5e0',1) === '-2.5' && (new Shops_Service_InquirySummary('de_DE'))->number('3.5e1') === '35','Normalized decimals not formatted');
	$render = fn($comparison) => $view->partial('item/bergcold.phtml',['comparison' => $comparison,'url' => '/items/item/technical/id/1','csrf' => 'fixture','inputs' => []]);
	foreach($mixed['candidates'] as $i => &$c) $c['technical']['reasons'] = ['fixed_temperature_approaches_are_assumptions',$i === 0 ? 'compressor1:revision_not_approved' : 'refrigerant_mass_flow:incomplete_or_out_of_range']; unset($c);
	$html = $render($mixed);
	$check($n >= 2 && substr_count($html,'Technische Daten noch nicht geprüft und freigegeben.') === 1 && substr_count($html,'Kennlinienbedingungen oder einzelne Kenngrößen') === $n - 1 && !str_contains($html,'dw-alert')
		&& !str_contains($html,'fixed_temperature_approaches_are_assumptions') && str_contains($html,'<li>compressor1:revision_not_approved</li>') && !str_contains($html,'SELECTION_NOTE_'),'Review notes per candidate');
	$check(substr_count($html,'Te / Tc: '.$summary->number('5',1).' / '.$summary->number('5e1',1).' °C') === $n && substr_count($html,'Te / Tc: ') === $n,'Te / Tc not as a locale number like the inquiry summary');
	foreach($mixed['candidates'] as &$c) $c['technical']['reasons'][] = 'compressor2:revision_not_approved'; unset($c);
	$html = $render($mixed);
	$check(substr_count($html,'Technische Daten noch nicht geprüft und freigegeben.') === 1 && str_contains($html,'<p class="dw-alert dw-alert--warning">Technische Daten noch nicht geprüft und freigegeben.</p>') && substr_count($html,'Kennlinienbedingungen oder einzelne Kenngrößen') === $n - 1,'Shared review note not stated once');
	if($previous) Zend_Registry::set('Zend_Translate',$previous); else Zend_Registry::getInstance()->offsetUnset('Zend_Translate');

	// Status, brand and series of own articles are shown; discontinued and archived ones stay compared at their rank and are
	// marked as no longer in the range. Another tenant's brand or a category that is no series is not shown.
	$plainEntry = fn(array $r) => array_map(fn($e) => array_diff_key($e,['lifecycle' => 1,'brand' => 1,'series' => 1,'in_range' => 1]),array_merge([$r['reference']],$r['items']));
	$baseline = $comparison->compare($ref,$others); $saved = $db->fetchAll('SELECT id, lifecycle, brandid, seriesid FROM item WHERE id IN ('.implode(',',$others).')');
	$check(!array_filter(array_merge([$baseline['reference']],$baseline['items']),fn($e) => $e['lifecycle'] !== 'active' || $e['in_range'] !== true || $e['brand'] !== null || $e['series'] !== null),'Unassigned articles not shown as active and unbranded');
	$db->insert('brand',['clientid' => 500,'name' => 'ZZZ Comparison brand']); $brand = (int)$db->lastInsertId();
	$db->insert('brand',['clientid' => 100,'name' => 'ZZZ Foreign brand']); $foreignBrand = (int)$db->lastInsertId();
	$db->insert('category',['clientid' => 500,'type' => 'series','title' => 'ZZZ Comparison series','activated' => 0]); $series = (int)$db->lastInsertId();
	$db->insert('category',['clientid' => 500,'type' => 'item','title' => 'ZZZ Item category']); $itemCategory = (int)$db->lastInsertId();
	$cases = [$others[1] => ['discontinued',$brand,$series], $others[2] => ['archived',$foreignBrand,$itemCategory], $others[3] => ['phasing_out',$brand,null], $ref => ['in_development',null,$series]];
	foreach($cases as $itemId => [$lifecycle,$brandId,$seriesId]) $db->update('item',['lifecycle' => $lifecycle,'brandid' => $brandId,'seriesid' => $seriesId],['id = ?' => $itemId]);
	$marked = $comparison->compare($ref,$others); $entries = array_column(array_merge([$marked['reference']],$marked['items']),null,'itemid');
	$check($plainEntry($marked) === $plainEntry($baseline),'Status, brand or series changed the comparison: '.json_encode($plainEntry($marked)));
	$check($entries[$others[1]]['lifecycle'] === 'discontinued' && $entries[$others[1]]['in_range'] === false && $entries[$others[1]]['brand'] === 'ZZZ Comparison brand' && $entries[$others[1]]['series'] === 'ZZZ Comparison series'
		&& $entries[$others[2]]['lifecycle'] === 'archived' && $entries[$others[2]]['in_range'] === false && $entries[$others[2]]['brand'] === null && $entries[$others[2]]['series'] === null
		&& $entries[$others[3]]['in_range'] === true && $entries[$others[3]]['series'] === null && $entries[$ref]['lifecycle'] === 'in_development' && $entries[$ref]['in_range'] === true && $entries[$ref]['brand'] === null,'Status, brand or series per entry: '.json_encode($entries));
	foreach($saved as $row) $db->update('item',array_diff_key($row,['id' => 1]),['id = ?' => $row['id']]);
	$db->delete('brand',['id IN (?)' => [$brand,$foreignBrand]]); $db->delete('category',['id IN (?)' => [$series,$itemCategory]]);

	// Foreign, deleted and unknown articles give one neutral entry; own articles without the method name their own reason.
	$db->insert('item',['clientid' => 500,'catid' => 0,'shopid' => 0,'sku' => 'ZZZ-COMPARISON-PLAIN','manufacturersku' => 'ZZZ-COMPARISON-PLAIN','title' => 'Plain article']); $plain = (int)$db->lastInsertId();
	$db->insert('item',['clientid' => 500,'catid' => 0,'shopid' => 0,'sku' => 'ZZZ-COMPARISON-DELETED','title' => 'Deleted article','deleted' => 1]); $deleted = (int)$db->lastInsertId();
	$foreign = (int)$db->fetchOne('SELECT id FROM item WHERE clientid = 100 ORDER BY id LIMIT 1'); $unknown = (int)$db->fetchOne('SELECT MAX(id) + 1000 FROM item');
	$n = $comparison->compare($ref,[$foreign,$deleted,$unknown,$plain]); $neutral = ['reasons' => ['item_unavailable'],'status' => 'not_evaluable'];
	foreach($n['items'] as $e) $check($e['itemid'] === $plain ? $e['sku'] === 'ZZZ-COMPARISON-PLAIN' && $e['status'] === 'not_evaluable' && in_array('BERGCOLD_ATTRIBUTE_OPT_IN',$e['reasons'],true) : array_diff_key($e,['itemid' => 1]) === $neutral,'Unavailable article distinguishable: '.json_encode($e));
	foreach([$foreign,$deleted,$unknown] as $other) {
		$o = $comparison->compare($other,$others);
		$check(array_diff_key($o['reference'],['itemid' => 1]) === $neutral && $o['demand_kW'] === null && !array_filter($o['items'],fn($e) => $e['status'] !== 'not_evaluable' || !in_array('reference_not_evaluable',$e['reasons'],true)),'Unavailable reference used: '.$other);
	}
	$check($comparison->compare($foreign,$others,['water_outlet_degC' => '7','ambient_degC' => '35','required_cooling_kW' => $demand])['demand_basis'] === 'stated','Stated demand needs an own reference');

	// Bounded input: positive IDs, at most 25 distinct articles besides the reference, the method's point validation.
	$many = $db->fetchCol('SELECT id FROM item WHERE clientid = 500 AND deleted = 0 AND id <> ? ORDER BY id LIMIT 26',[$ref]);
	$check(count($comparison->compare($ref,array_merge(array_slice($many,0,25),array_slice($many,0,25),[$ref]))['items']) === 25,'25 distinct articles refused');
	$reject(fn() => $comparison->compare($ref,$many),'26 articles compared');
	foreach([[0],[-1],['abc'],[1.5],[[1]]] as $bad) $reject(fn() => $comparison->compare($ref,$bad),'Invalid article ID '.json_encode($bad));
	$reject(fn() => $comparison->compare(0,$others),'Invalid reference');
	foreach([['water_outlet_degC' => '7'],['water_outlet_degC' => '7','ambient_degC' => '35','extra' => '1'],['water_outlet_degC' => '50','ambient_degC' => '20'],['water_outlet_degC' => 'NaN','ambient_degC' => '35'],['water_outlet_degC' => '7','ambient_degC' => '35','required_cooling_kW' => '0']] as $bad) $reject(fn() => $comparison->compare($ref,$others,$bad),'Invalid point '.json_encode($bad));
	$reject(fn() => (new Items_Service_SelectionComparison('unknown_method'))->compare($ref,$others),'Unregistered method');

	// The service checks the technical rights and tenant itself: missing rights, guests and websites get nothing.
	$rights = $db->fetchOne('SELECT items FROM permission WHERE userid = 50');
	foreach([['technicaldataset','view'],['technicaldataset','import'],['item','edit'],['item','view']] as [$resource,$action]) {
		$p = json_decode($rights,true); $p[$resource] = array_values(array_diff($p[$resource],[$action])); $db->update('permission',['items' => json_encode($p)],'userid = 50');
		technicalContext(50,500); $reject(fn() => $comparison->compare($ref,$others),'Comparison without '.$resource.' '.$action);
	}
	$db->update('permission',['items' => $rights],'userid = 50');
	technicalContext(50,500); Zend_Auth::getInstance()->clearIdentity(); $reject(fn() => $comparison->compare($ref,$others),'Guest comparison');
	technicalContext(50,500); Zend_Registry::set('SiteContext',new DEEC_Site_Context(['id' => 1,'clientid' => 500],[],['catalog','inquiry'])); $reject(fn() => $comparison->compare($ref,$others),'Website comparison');
	technicalContext(20,200); $f = $comparison->compare($ref,$others); $check(array_diff_key($f['reference'],['itemid' => 1]) === $neutral && !array_filter($f['items'],fn($e) => isset($e['sku'])),'Other tenant compares tenant 500 articles');
	technicalContext(51,501,500); $check($comparison->compare($ref,$others)['reference']['status'] === 'suitable','Authorized parent-child comparison lost');
	technicalContext(51,501); $check(array_diff_key($comparison->compare($ref,$others)['reference'],['itemid' => 1]) === $neutral,'Unshared child compares parent articles');
	technicalContext(50,500);
	$db->delete('item',['id IN (?)' => [$plain,$deleted]]);
	$check($tables() === $before,'Comparison changed stored data');
	echo "PASS: technical comparison with a reference article: standard and stated points, limits, glycol, neutral foreign IDs, bounds and rights\n";
})();
