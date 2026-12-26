<?php

// Generic option data maintained with the option import (delivery mode, alternatives group, recommendation, technical reference,
// package contents, exclusions and requirements) and its effect on the public equipment choice: a production-like case with EC fans
// and a fan speed control that are not combinable, a requested pump without choice, packages without double charging,
// requirements, recommendations, the unchanged digest of options without data, evidence and summary.
(function() use ($db,$adminSite,$scope,$check) {
	technicalContext(50,500);
	$machine = (int)$db->fetchOne('SELECT id FROM item WHERE clientid = 500 AND sku = ? AND deleted = 0',['ZZZ-SELECTION-03']);
	$check($machine > 0 && !(int)$db->fetchOne('SELECT COUNT(*) FROM itemopt WHERE parentid = ? AND deleted = 0',[$machine]),'Rules fixture machine missing or not empty');
	$original = $db->fetchRow('SELECT price, specialprice, currency FROM item WHERE id = ?',[$machine]);
	$db->update('item',['price' => '10350.0000','specialprice' => null,'currency' => 'EUR'],['id = ?' => $machine]);
	$import = function(array $rows) use ($db) {
		technicalContext(50,500);
		$stream = fopen('php://temp','w+');
		foreach($rows as $row) fputcsv($stream,$row,';','"','');
		rewind($stream);
		try { return (new Items_Model_DbTable_Itemopt(['db' => $db]))->setClientId(500)->importCsv($stream,';'); } finally { fclose($stream); }
	};
	$header = ['parentsku','set','sku','title','price','deliverymode','configgroup','recommended','technicalref','includes','excludes','requires'];
	$catalog = [
		['ZZZ-SELECTION-03','Verflüssiger','AC','AC-Lüfter','0','','Lüfterausführung','','','','',''],
		['ZZZ-SELECTION-03','Verflüssiger','FEC','EC-Verflüssigerlüfter','5210','Factory','Lüfterausführung','','','','FRS',''],
		['ZZZ-SELECTION-03','Regelung','FRS','Lüfterregelung','1420','factory','','','','','',''],
		['ZZZ-SELECTION-03','Hydraulik','P2','Pumpe P2','1200','factory','Pumpenausführung','1','hydraulic_pump','','',''],
		['ZZZ-SELECTION-03','Hydraulik','HP','Hochdruckpumpe','1500','factory','Pumpenausführung','','hydraulic_pump:P3','','',''],
		['ZZZ-SELECTION-03','Zubehör','PS','Pufferspeicher','2400','accessory','','','','','',''],
		['ZZZ-SELECTION-03','Zubehör','FH','Frostschutzheizung','300','accessory','','','','','','PS'],
		['ZZZ-SELECTION-03','Zubehör','IBN','Inbetriebnahme','900','service','','','','','','P2 | HP'],
		['ZZZ-SELECTION-03','Pakete','KP','Komfortpaket','6000','factory','','1','','FEC;PS','',''],
	];
	$stored = fn() => $db->fetchAssoc('SELECT sku, id, deliverymode, configgroup, recommended, technicalref, includes, excludes, requires FROM itemopt WHERE parentid = ? AND clientid = 500 AND deleted = 0 ORDER BY ordering',[$machine]);

	// Import: normalized values, empty fields stay empty, an identical re-import keeps row identities and data.
	$result = $import(array_merge([$header],$catalog));
	$rows = $stored();
	$check($result['created'] === 9 && $rows['FEC']['deliverymode'] === 'factory' && $rows['FEC']['configgroup'] === 'Lüfterausführung' && $rows['FEC']['excludes'] === 'FRS' && $rows['KP']['includes'] === 'FEC; PS'
		&& $rows['IBN']['requires'] === 'P2|HP' && $rows['P2']['recommended'] === '1' && $rows['HP']['technicalref'] === 'hydraulic_pump:P3' && $rows['AC']['deliverymode'] === null && $rows['AC']['recommended'] === null && $rows['FRS']['configgroup'] === null,'Imported option data: '.json_encode($rows,JSON_UNESCAPED_UNICODE));
	$again = $import(array_merge([$header],$catalog));
	$check($again['created'] === 0 && $again['updated'] === 0 && $again['unchanged'] === 9 && $stored() === $rows,'Re-import changed option identities or data');
	// Invalid values name their field; nothing is stored.
	foreach([[1,5,'werk','deliverymode','option_delivery'],[4,8,'pump:P3','technicalref','option_reference'],[8,9,'FEC; XX','includes','option_code_missing'],[6,11,'FH','requires','option_rule'],
		[8,10,'FEC','excludes','option_rule'],[7,11,'P2||HP','requires','option_rule'],[3,7,'ja','recommended','integer']] as [$row,$column,$value,$field,$reason]) {
		$invalid = $catalog; $invalid[$row][$column] = $value;
		try { $import(array_merge([$header],$invalid)); $check(false,'Invalid option data imported: '.$field.' '.$value); }
		catch(Items_Service_ImportValidation $e) { $errors = $e->report()['errors']; $check(count($errors) === 1 && $errors[0]['field'] === $field && $errors[0]['reason'] === $reason,'Option data error for '.$field.': '.json_encode($errors)); }
	}
	$check($stored() === $rows,'Rejected option import changed data');

	// Imports without option data columns keep the stored values; an included column with empty cells clears deliberately.
	$columns = fn(array $keep) => array_map(fn($row) => array_values(array_intersect_key($row,array_flip(array_merge([0,1,2,3,4],array_map(fn($name) => array_search($name,$header,true),$keep))))),array_merge([$header],$catalog));
	$plainImport = $import($columns([]));
	$check($plainImport['unchanged'] === 9 && $stored() === $rows,'Import without option data columns changed the stored rules');
	$cleared = $import(array_map(fn($row) => $row[5] === 'excludes' ? $row : array_replace($row,[5 => '']),$columns(['excludes'])));
	$after = $stored();
	$check($cleared['updated'] === count(array_filter($rows,fn($row) => $row['excludes'] !== null)) && $cleared['updated'] + $cleared['unchanged'] === 9 && $after['FEC']['excludes'] === null && $after['KP']['includes'] === 'FEC; PS' && $after['IBN']['requires'] === 'P2|HP' && $after['FEC']['configgroup'] === 'Lüfterausführung','Empty option data column did not clear only that field');
	$import(array_merge([$header],$catalog));
	$check($stored() === $rows,'Full re-import did not restore the option data');
	// Rule checks on the resulting option list: a removed referenced option, an ambiguous code, nested packages (no include
	// cycles) and contradictions, also transitive; stored rules count for columns the import does not contain.
	$expect = function(array $changes, array $expected, ?array $rowsToImport = null, string $name = '') use ($import,$header,$catalog,$stored,$rows,$check) {
		$data = $rowsToImport ?? array_merge([$header],$catalog);
		foreach($changes as [$row,$column,$value]) if($row === null) $data[] = $value; else $data[$row + 1][$column] = $value;
		try { $import($data); $check(false,'Invalid option rules imported: '.$name); }
		catch(Items_Service_ImportValidation $e) {
			$errors = array_map(fn($error) => $error['field'].'/'.$error['reason'].'/'.($error['context']['code'] ?? ''),$e->report()['errors']); sort($errors); sort($expected);
			$check($errors === $expected,'Option rule errors for '.$name.': '.json_encode($errors));
		}
		$check($stored() === $rows,'Rejected option rules changed data: '.$name);
	};
	$withoutPs = array_values(array_filter($columns([]),fn($row) => $row[2] !== 'PS'));
	$expect([],['includes/option_code_missing/PS','requires/option_code_missing/PS'],$withoutPs,'removed referenced option without rule columns');
	$expect([[null,0,['ZZZ-SELECTION-03','Zubehör','FRS','Lüfterregelung lose','100','','','','','','','']]],['excludes/option_code_ambiguous/FRS'],null,'ambiguous code');
	$expect([[1,9,'PS']],['includes/option_package_nested/FEC'],null,'nested package');
	$expect([[1,9,'KP']],['includes/option_package_nested/FEC','includes/option_package_nested/KP'],null,'include cycle');
	$expect([[7,10,'P2; HP']],['requires/option_rule_conflict/P2|HP'],null,'all required alternatives excluded');
	$expect([[6,10,'PS']],['requires/option_rule_conflict/PS'],null,'required and excluded');
	$expect([[3,10,'FH'],[6,11,'P2']],['requires/option_rule_conflict/P2'],null,'required option excludes the option');
	$expect([[3,11,'HP']],['requires/option_rule_conflict/HP'],null,'required option of the own alternatives group');
	$expect([[8,9,'P2; HP']],['includes/option_rule_conflict/HP'],null,'package with two alternatives');
	$expect([[5,11,'P2'],[6,10,'P2']],['requires/option_rule_conflict/P2'],null,'transitive contradiction');
	// Mutual requirements are met together and allowed.
	$mutual = array_merge([$header],$catalog); $mutual[6][11] = 'FH';
	$import($mutual);
	$check($stored()['PS']['requires'] === 'FH' && $stored()['FH']['requires'] === 'PS','Mutual requirements rejected');
	$import(array_merge([$header],$catalog));
	$check($stored() === $rows,'Option data not restored after the rule checks');

	// Inline option data of one option in the item: normalized, checked against the other options of the item, tenant bound.
	$optionDb = (new Items_Model_DbTable_Itemopt())->setClientId(500);
	$id = fn(string $sku) => (int)$rows[$sku]['id'];
	$check($optionDb->updateOptionData($id('FH'),['requires' => ' PS ;; ']) === ['requires' => 'PS'] && $optionDb->updateOptionData($id('AC'),['deliverymode' => 'Accessory']) === ['deliverymode' => 'accessory']
		&& $optionDb->updateOptionData($id('PS'),['recommended' => '1']) === ['recommended' => '1'] && $optionDb->updateOptionData($id('PS'),['recommended' => '0']) === ['recommended' => null]
		&& $optionDb->updateOptionData($id('AC'),['deliverymode' => '']) === ['deliverymode' => null],'Inline option data not normalized');
	foreach([['FH','requires','XX','option_code_missing'],['FEC','includes','PS','option_package_nested'],['P2','requires','HP','option_rule_conflict'],['AC','deliverymode','werk','option_delivery'],
		['HP','technicalref','pump','option_reference'],['FEC','excludes','FEC','option_rule'],['PS','configgroup','Pumpenausführung','option_rule_conflict']] as [$sku,$field,$input,$reason]) {
		if($sku === 'PS') $optionDb->updateOptionData($id('FH'),['requires' => 'PS; P2']);
		try { $optionDb->updateOptionData($id($sku),[$field => $input]); $check(false,'Invalid inline option data saved: '.$sku.' '.$field); }
		catch(Items_Service_ImportValueError $e) { $check($e->reason === $reason && $e->field === $field,'Inline option data error for '.$sku.' '.$field.': '.$e->reason.' '.$e->field); }
		if($sku === 'PS') $optionDb->updateOptionData($id('FH'),['requires' => 'PS']);
	}
	$reject = function(callable $call, string $message) use ($check) { try { $call(); $check(false,$message); } catch(RuntimeException $e) {} };
	$reject(fn() => (new Items_Model_DbTable_Itemopt())->setClientId(200)->updateOptionData($id('FH'),['requires' => '']),'Foreign tenant changed option data');
	$check($stored() === $rows,'Inline option data changes not reverted or rejected ones stored: '.json_encode(array_diff_assoc(array_map('json_encode',$stored()),array_map('json_encode',$rows))));

	// Public choice: alternatives group, exclusions (also inherited by a package), requirements, recommendations, delivery modes.
	$scope(500,$adminSite);
	$item = (new Shops_Model_DbTable_Item())->getItemBySku('ZZZ-SELECTION-03');
	$base = Shops_Service_SelectionEquipment::base(['base_price' => '10350.0000','offer_price' => null,'currency' => 'EUR']);
	$settings = ['step' => 'ausstattung','field' => 'ausstattung','rules' => [],'hints' => [['field' => 'pumpe','values' => ['ja'],'groups' => ['Hydraulik'],'require' => true]]];
	$offer = fn($value = '', string $pump = 'nein') => (new Shops_Service_SelectionEquipment())->offer($item,$base,true,$settings,[],['pumpe' => $pump],$value);
	$options = fn(array $offer) => array_merge(...array_map(fn($group) => array_column($group['options'],null,'code'),$offer['groups']));
	$value = fn(array $offer, array $codes, array $groups = []) => $offer['digest'].':'.implode(',',array_merge(array_map(fn($code) => 'o:'.$options($offer)[$code]['key'],$codes),array_map(fn($title) => 'g:'.array_column($offer['groups'],null,'title')[$title]['key'],$groups)));
	$plain = $offer(); $o = $options($plain);
	$check($plain['valid'] && $plain['totals'] === ['known' => '10350.0000','complete' => true,'currency' => 'EUR'] && $plain['required'] === [] && $plain['requirements'] === [],'Offer without choice or requirement: '.json_encode($plain['totals']));
	$check($o['P2']['one_of'] === $o['HP']['one_of'] && $o['P2']['one_of'] !== [] && $o['FEC']['one_of'] === [] && $o['AC']['replaced_by'] === [$o['FEC']['key']],'Alternatives group');
	$check($o['FEC']['excludes'] === [$o['FRS']['key']] && $o['FRS']['excludes'] === [$o['FEC']['key'],$o['KP']['key']] && $o['KP']['excludes'] === [$o['FRS']['key']] && $o['KP']['includes'] === [$o['FEC']['key'],$o['PS']['key']],'Exclusions or package contents: '.json_encode(array_map(fn($x) => [$x['code'],$x['excludes'],$x['includes']],$o)));
	$check($o['P2']['recommended'] && $o['KP']['recommended'] && !$o['HP']['recommended'] && $o['FEC']['delivery'] === 'factory' && $o['PS']['delivery'] === 'accessory' && $o['IBN']['delivery'] === 'service' && $o['AC']['delivery'] === null
		&& $o['HP']['technical'] === ['kind' => 'hydraulic_pump','variant' => 'P3'] && $o['P2']['technical'] === ['kind' => 'hydraulic_pump','variant' => null] && !array_filter($o,fn($x) => $x['selected']),'Recommendations, delivery modes or technical references (nothing preselected)');

	// Production case: EC fans and fan speed control are not combinable; EC fans alone replace the standard fans at the shown price.
	$both = $offer($value($plain,['FEC','FRS']));
	$check(!$both['valid'] && $both['conflict'] && $options($both)['FEC']['selected'] && !$options($both)['FRS']['selected'],'Not combinable options both accepted');
	$fec = $offer($value($plain,['FEC']));
	$check($fec['valid'] && $fec['totals'] === ['known' => '15560.0000','complete' => true,'currency' => 'EUR'] && $options($fec)['AC']['replaced'] && $options($fec)['FRS']['blocked'] && !$options($fec)['FRS']['recommended'] && !$options($fec)['KP']['blocked'] && $options($fec)['KP']['recommended'],'EC fans: total, replacement or blocked options: '.json_encode([$fec['totals'],array_map(fn($x) => [$x['blocked'],$x['recommended'],$x['replaced']],$options($fec))]));
	$frs = $offer($value($plain,['FRS']));
	$check($options($frs)['KP']['blocked'] && !$options($frs)['KP']['recommended'] && $options($frs)['FEC']['blocked'],'Package with an excluded content not blocked');
	// A requested pump without choice keeps the total open; a pump or a supplier choice in the group meets the requirement.
	$requested = $offer('','ja');
	$check($requested['valid'] && $requested['totals']['complete'] === false && $requested['totals']['known'] === '10350.0000' && $requested['requirements'] === [['type' => 'answer','label' => 'pumpe','value' => 'ja','groups' => ['Hydraulik'],'status' => 'open']] && $requested['required'][0]['met'] === false && $requested['required'][0]['supplier'] === false,'Requested pump without choice presented as complete: '.json_encode([$requested['totals'],$requested['requirements']]));
	$pump = $offer($value($plain,['P2']),'ja');
	$check($pump['valid'] && $pump['totals'] === ['known' => '11550.0000','complete' => true,'currency' => 'EUR'] && $pump['requirements'] === [] && $pump['required'][0]['met'],'Chosen pump does not meet the requirement');
	// A supplier choice lets the inquiry be sent, but does not meet the requirement: it stays documented as left to the supplier.
	$supplier = $offer($value($plain,[],['Hydraulik']),'ja');
	$check($supplier['valid'] && $supplier['requirements'] === [['type' => 'answer','label' => 'pumpe','value' => 'ja','groups' => ['Hydraulik'],'status' => 'supplier']] && $supplier['required'][0]['met'] === false
		&& $supplier['required'][0]['supplier'] === true && $supplier['totals']['complete'] === false,'Supplier choice treated as a met requirement: '.json_encode($supplier['requirements']));
	$supplierRecord = Shops_Service_SelectionEquipment::evidence($supplier);
	$check($supplierRecord['requirements'][0]['status'] === 'supplier' && !array_diff(['equipment_supplier_choice','equipment_requirement_open'],$supplierRecord['reviews']),'Supplier choice evidence without open requirement');
	$check(!$offer($value($plain,['P2','HP']),'ja')['valid'],'Alternatives of one alternatives group both accepted');
	// Package: contents are not charged again; a package with contents excluded by a chosen option is a conflict.
	$package = $offer($value($plain,['KP']));
	$check($package['valid'] && $package['totals']['known'] === '16350.0000' && $options($package)['FEC']['package'] === $o['KP']['key'] && $options($package)['PS']['package'] === $o['KP']['key'] && $options($package)['AC']['replaced'] && $options($package)['FRS']['blocked'],'Package charged twice or contents not applied');
	$check(!$offer($value($plain,['FRS','KP']))['valid'] && !$offer($value($plain,['KP','FEC']))['valid'],'Package with an excluded or separately chosen content accepted');
	// Requirements of options: met by a chosen alternative, package content or supplier choice; otherwise named and open.
	$heater = $offer($value($plain,['FH']));
	$check($heater['valid'] && $heater['totals']['complete'] === false && $heater['requirements'] === [['type' => 'option','group' => 'Zubehör','option' => 'Frostschutzheizung','requires' => ['Pufferspeicher'],'status' => 'open']],'Open option requirement: '.json_encode($heater['requirements'],JSON_UNESCAPED_UNICODE));
	$check($offer($value($plain,['FH','PS']))['totals']['complete'] && $offer($value($plain,['FH','KP']))['totals']['complete'] && $offer($value($plain,['IBN','HP']))['requirements'] === [],'Met option requirements still open');
	$check($offer($value($plain,['IBN'],['Hydraulik']))['requirements'] === [['type' => 'option','group' => 'Zubehör','option' => 'Inbetriebnahme','requires' => ['Pumpe P2','Hochdruckpumpe'],'status' => 'supplier']],'Option requirement met by a supplier choice');

	// Evidence and summary: delivery mode, recommendation, replaced standard equipment, technical reference and open requirements.
	$chosen = $offer($value($plain,['FEC','P2','FH']),'ja');
	$record = Shops_Service_SelectionEquipment::evidence($chosen);
	$entries = array_column($record['selected'],null,'code');
	$check($entries['FEC']['delivery'] === 'factory' && $entries['FEC']['replaces'] === ['AC-Lüfter'] && $entries['P2']['recommended'] === true && $entries['P2']['technical'] === ['kind' => 'hydraulic_pump','variant' => null] && !isset($entries['FH']['recommended']) && !isset($entries['FH']['replaces'])
		&& $record['included'] === [] && $record['requirements'] === [['type' => 'option','group' => 'Zubehör','option' => 'Frostschutzheizung','requires' => ['Pufferspeicher'],'status' => 'open']] && in_array('equipment_requirement_open',$record['reviews'],true) && $record['totals']['complete'] === false,'Documented option data: '.json_encode($record,JSON_UNESCAPED_UNICODE));
	$german = new DEEC_Translate('de_DE'); $german->loadModule('shops');
	$summary = new Shops_Service_InquirySummary('de_DE',fn($key,$args = []) => $german->t($key,$args));
	$rows = (new ReflectionMethod(Shops_Service_InquirySummary::class,'equipmentRows'))->invoke($summary,$record,false,null);
	$values = array_map(fn($row) => $row['label'].' = '.$row['value'],$rows);
	foreach(['Verflüssiger = EC-Verflüssigerlüfter (FEC) – + 5.210,00 EUR · werkseitig montiert · ersetzt AC-Lüfter','Hydraulik = Pumpe P2 (P2) – + 1.200,00 EUR · werkseitig montiert','Zubehör = Frostschutzheizung (FH) – + 300,00 EUR · Zubehör, lose geliefert',
		'Offene Ausstattungsanforderung = Frostschutzheizung erfordert Pufferspeicher – nicht gewählt','Zwischensumme netto (weitere Ausstattung auf Anfrage) = 17.060,00 EUR'] as $expected) $check(in_array($expected,$values,true),'Equipment summary misses '.$expected.': '.json_encode($values,JSON_UNESCAPED_UNICODE));
	$open = (new ReflectionMethod(Shops_Service_InquirySummary::class,'equipmentRows'))->invoke($summary,Shops_Service_SelectionEquipment::evidence($requested),false,null);
	$check(in_array(['label' => 'Offene Ausstattungsanforderung','value' => 'pumpe: ja – keine Auswahl in Hydraulik'],$open,true),'Requested pump not named in the summary: '.json_encode($open,JSON_UNESCAPED_UNICODE));
	$left = (new ReflectionMethod(Shops_Service_InquirySummary::class,'equipmentRows'))->invoke($summary,$supplierRecord,false,null);
	$check(in_array(['label' => 'Offene Ausstattungsanforderung','value' => 'pumpe: ja – Auswahl in Hydraulik durch den Anbieter, noch nicht festgelegt'],$left,true),'Supplier choice not named as open in the summary: '.json_encode($left,JSON_UNESCAPED_UNICODE));

	// Equipment step: recommendation marking, delivery mode, package contents, exclusions, requirements and open requirement notice.
	$languages = dirname(__DIR__,2).'/languages/de_DE';
	$previous = array_map(fn($key) => Zend_Registry::isRegistered($key) ? Zend_Registry::get($key) : null,['DEEC_Translate' => 'DEEC_Translate','Zend_Translate' => 'Zend_Translate']);
	Zend_Registry::set('DEEC_Translate',$german); Zend_Registry::set('Zend_Translate',new Zend_Translate('array',array_merge(require $languages.'/default/messages.php',require $languages.'/shops/shops.php'),'de'));
	$view = new Zend_View(); $view->addScriptPath(dirname(__DIR__,2).'/application/modules/shops/views/scripts'); $view->addHelperPath(dirname(__DIR__,2).'/application/views/helpers','Zend_View_Helper');
	$html = html_entity_decode($view->partial('inquiry/equipment.phtml',['selection' => $offer($value($plain,['FRS']),'ja')]),ENT_QUOTES,'UTF-8');
	$supplierHtml = $view->partial('inquiry/equipment.phtml',['selection' => $supplier]);
	foreach($previous as $key => $entry) if($entry !== null) Zend_Registry::set($key,$entry);
	$item = function(string $title) use ($html): string { $start = strpos($html,'>'.$title.'<'); $start = strrpos(substr($html,0,$start),'<li'); return substr($html,$start,strpos($html,'</li>',$start) - $start); };
	$check(str_contains($item('Pumpe P2'),'Empfohlen') && str_contains($item('Pumpe P2'),'werkseitig montiert') && !str_contains($item('Komfortpaket'),'data-equipment-recommended') && str_contains($item('Komfortpaket'),'Enthält: EC-Verflüssigerlüfter, Pufferspeicher'),'Recommendation, delivery mode or package contents in the equipment step');
	$check(str_contains($item('EC-Verflüssigerlüfter'),'is-excluded') && preg_match('/data-equipment-option="'.$o['FEC']['key'].'"[^>]*disabled/',$html) && str_contains($item('EC-Verflüssigerlüfter'),'Nicht kombinierbar mit: Lüfterregelung') && str_contains($item('Inbetriebnahme'),'Erfordert zusätzlich: Pumpe P2 oder Hochdruckpumpe'),'Exclusions or requirements in the equipment step');
	$check(preg_match('/data-equipment-required="[^"]+">Sie haben „pumpe: ja“ angegeben\. Bitte wählen Sie dazu eine Option in „Hydraulik“/',$html) === 1 && preg_match('/data-equipment-requirements-open>/',$html) === 1
		&& str_contains($html,'data-equipment-total-label>Zwischensumme') && preg_match('/data-equipment-replaced-by="'.$o['FEC']['key'].'" hidden/',$html) === 1,'Open requirement notice, subtotal or replacement note in the equipment step');
	$check(preg_match('/data-equipment-required="[^"]+" hidden>/',$supplierHtml) === 1 && preg_match('/data-equipment-requirements-open hidden>/',$supplierHtml) === 1,'Requirement notice shown despite a supplier choice');

	// Without maintained option data the digest is the one of the earlier offer format.
	$db->update('itemopt',array_fill_keys(Items_Service_OptionRules::FIELDS,null),['parentid = ?' => $machine]);
	$cleared = $offer();
	$legacy = Items_Service_BergcoldSelection::digest(['policy' => Shops_Service_SelectionEquipment::POLICY,'machine' => 'ZZZ-SELECTION-03','prices_shown' => true,'base' => $cleared['base'],'sets' => [],
		'options' => array_values(array_map(fn($x) => [$x['key'],$x['group'],$x['code'],$x['title'],$x['status'],$x['price'],[]],$options($cleared)))]);
	$check($cleared['digest'] === $legacy && $cleared['digest'] !== $plain['digest'] && !array_filter($options($cleared),fn($x) => $x['excludes'] || $x['requires'] || $x['recommended'] || $x['delivery']),'Options without data changed the offer digest or behaviour');

	// Package across several alternatives groups: it replaces the alternatives of its contents (and vice versa), compatible
	// accessories stay chosen, contents and replaced standard equipment are not charged or offered again.
	$mag = [
		['ZZZ-SELECTION-03','Hydraulik','P2','Pumpe P2','1200','factory','Pumpenausführung','','hydraulic_pump','','',''],
		['ZZZ-SELECTION-03','Hydraulik','P3','Pumpe P3','1800','factory','Pumpenausführung','','hydraulic_pump','','',''],
		['ZZZ-SELECTION-03','Hydraulik','AF1P','Schmutzfänger AF1P','250','accessory','','','','','',''],
		['ZZZ-SELECTION-03','Hydraulik','KFA','Füllarmatur KFA','300','accessory','Füllarmatur','','','','',''],
		['ZZZ-SELECTION-03','Hydraulik','KFB','Füllarmatur KFB','350','accessory','Füllarmatur','','','','',''],
		['ZZZ-SELECTION-03','Hydraulik','KCF','Kappenventil KCF','120','accessory','','','','','',''],
		['ZZZ-SELECTION-03','Regelung','DR','Druckregelung','0','','Lüfterregelung','','','','',''],
		['ZZZ-SELECTION-03','Regelung','FRS','Lüfterregelung FRS','1420','factory','Lüfterregelung','','','','',''],
		['ZZZ-SELECTION-03','Zubehör','PS','Pufferspeicher','2400','accessory','','','','','',''],
		['ZZZ-SELECTION-03','Pakete','MAG','Standard-Komplettpaket MAG','4000','factory','','','','P3; AF1P; FRS; KFA; KCF','',''],
	];
	$import(array_merge([$header],$mag));
	$scope(500,$adminSite);
	$m = $offer(); $mo = $options($m);
	$shared = fn(string $a, string $b) => (bool)array_intersect($mo[$a]['one_of'],$mo[$b]['one_of']);
	// A fixed factory package is not an alternative that a single option replaces: the alternatives of its contents are
	// not combinable with it (a deliberate switch); the alternatives groups of the single options stay.
	$excluded = fn(string $a, string $b) => in_array($mo[$b]['key'],$mo[$a]['excludes'],true) && in_array($mo[$a]['key'],$mo[$b]['excludes'],true);
	$check($mo['MAG']['fixed'] && $mo['MAG']['one_of'] === [] && $m['packages'] === [$mo['MAG']['key']] && $excluded('MAG','P2') && $excluded('MAG','KFB') && !$excluded('MAG','P3') && !$excluded('MAG','KFA') && !$excluded('MAG','PS')
		&& $shared('P2','P3') && $shared('KFA','KFB') && $mo['DR']['replaced_by'] === [$mo['FRS']['key']],'Factory package across alternatives groups: '.json_encode(array_map(fn($x) => [$x['one_of'],$x['excludes']],$mo)));
	$single = $offer($value($m,['P2','KFB','PS']),'ja');
	$check($single['valid'] && $single['totals'] === ['known' => '14300.0000','complete' => true,'currency' => 'EUR'] && $single['requirements'] === [],'Single configuration: '.json_encode($single['totals']));
	$pack = $offer($value($m,['MAG','PS']),'ja'); $po = $options($pack);
	$check($pack['valid'] && $pack['totals'] === ['known' => '16750.0000','complete' => true,'currency' => 'EUR'] && $pack['requirements'] === [] && $pack['required'][0]['met']
		&& !array_filter(['P3','AF1P','FRS','KFA','KCF'],fn($code) => $po[$code]['package'] !== $mo['MAG']['key'] || $po[$code]['selected']) && $po['PS']['selected'] && $po['DR']['replaced'] && $po['FRS']['replaces'] === ['Druckregelung'],'Package across groups charged twice or contents not applied: '.json_encode($pack['totals']));
	foreach([['MAG','P2'],['MAG','KFB'],['P2','MAG'],['MAG','P3']] as $codes) $check(!$offer($value($m,$codes),'ja')['valid'],'Package combined with an alternative of its contents: '.implode('+',$codes));
	$check($offer($value($m,['P2','MAG']),'ja')['conflict'],'Package and alternative without conflict');

	// Quote takeover and PDF: the package once at its price with its contents and replaced standard equipment in the
	// description; contents, replaced standard equipment and alternatives of contents are not listed again; existing quote
	// positions stay unchanged.
	technicalContext(50,500);
	$translator = new DEEC_Translate('de_DE'); $translator->loadModule('contacts'); $translator->loadModule('sales');
	$previousTranslate = Zend_Registry::isRegistered('DEEC_Translate') ? Zend_Registry::get('DEEC_Translate') : null; Zend_Registry::set('DEEC_Translate',$translator);
	$historical = $db->fetchAll('SELECT * FROM quotepos ORDER BY id');
	$db->insert('contact',['contactid' => 9721,'catid' => 0,'clientid' => 500,'name1' => 'Synthetic package customer']); $contact = (int)$db->lastInsertId();
	$quoteId = (int)(new Sales_Model_DbTable_Quote())->setClientId(500)->create(array_replace((new Sales_Service_CreateDataFactory())->build('quote',$contact),['subtotal' => 0,'taxes' => 0,'total' => 0]));
	$positionDb = (new Sales_Model_DbTable_Quotepos())->setClientId(500);
	$master = (int)$positionDb->addPosition(['parentid' => $quoteId,'itemid' => $machine,'possetid' => 0,'sku' => 'ZZZ-SELECTION-03','title' => 'Synthetic rules machine','description' => '','price' => 10350,'taxrate' => 19,'quantity' => 1,'total' => 10350,'currency' => 'EUR','uom' => 'Stk.']);
	$notes = $warnings = $blocked = []; $arguments = [$positionDb,$quoteId,$master,(new Items_Model_DbTable_Item())->setClientId(500)->getById($machine),Shops_Service_SelectionEquipment::evidence($pack),$settings,19.0,'EUR',&$notes,&$warnings,&$blocked];
	(new ReflectionMethod(Contacts_Service_InquiryWorkflow::class,'addEquipment'))->invokeArgs(new Contacts_Service_InquiryWorkflow(),$arguments);
	Zend_Controller_Action_HelperBroker::getStaticHelper('Calculate')->direct($quoteId,'sales','quote');
	$positions = array_column($db->fetchAll('SELECT * FROM quotepos WHERE parentid = ? AND deleted = 0 ORDER BY id',[$quoteId]),null,'sku');
	$check(array_keys($positions) === ['ZZZ-SELECTION-03','PS','MAG'] && (float)$positions['MAG']['price'] === 4000.0 && (float)$positions['PS']['price'] === 2400.0 && (int)$positions['MAG']['masterid'] === $master
		&& (float)$db->fetchOne('SELECT subtotal FROM quote WHERE id = ?',[$quoteId]) === 16750.0,'Package quote positions or total: '.json_encode(array_map(fn($p) => $p['price'],$positions)));
	$check(str_contains($positions['MAG']['description'],'Enthält: Pumpe P3, Schmutzfänger AF1P, Füllarmatur KFA, Kappenventil KCF, Lüfterregelung FRS') && str_contains($positions['MAG']['description'],'Ersetzt die Standardausstattung: Druckregelung')
		&& $positions['PS']['description'] === '','Package description: '.$positions['MAG']['description']);
	Zend_Controller_Action_HelperBroker::getStaticHelper('ViewRenderer')->view = new Zend_View();
	require_once dirname(__DIR__,2).'/application/modules/sales/controllers/helpers/Positions.php';
	$db->update('quote',['pdfshowprices' => 1,'pdfshowoptions' => 1],['id = ?' => $quoteId]);
	$pdf = (new DEEC_Pdf())->generate(['module' => 'sales','controller' => 'quote','documentId' => $quoteId,'output' => 'file']);
	$text = preg_replace('/\s+/u',' ',shell_exec('pdftotext '.escapeshellarg($pdf['path']).' - 2>/dev/null') ?: '');
	$counts = array_map(fn($title) => substr_count($text,$title),['Pumpe P3' => 'Pumpe P3','Schmutzfänger AF1P' => 'Schmutzfänger AF1P','Füllarmatur KFA' => 'Füllarmatur KFA','Kappenventil KCF' => 'Kappenventil KCF','Lüfterregelung FRS' => 'Lüfterregelung FRS','Druckregelung' => 'Druckregelung','Pumpe P2' => 'Pumpe P2','Füllarmatur KFB' => 'Füllarmatur KFB']);
	// P2 and KFB are alternatives of package contents: a quote no longer offers them as additions to this machine.
	$check($counts === array_replace(array_fill_keys(array_keys($counts),1),['Pumpe P2' => 0,'Füllarmatur KFB' => 0]) && str_contains($text,'16.750,00'),'Package quote PDF lists contents, replaced standard equipment or alternatives of its contents again: '.json_encode($counts,JSON_UNESCAPED_UNICODE).' '.substr($text,0,800));
	$check(array_slice($db->fetchAll('SELECT * FROM quotepos ORDER BY id'),0,count($historical)) === $historical,'Existing quote positions changed');
	$db->delete('quotepos',['parentid = ?' => $quoteId]); $db->delete('quote',['id = ?' => $quoteId]); $db->delete('contact',['id = ?' => $contact]);
	if($previousTranslate !== null) Zend_Registry::set('DEEC_Translate',$previousTranslate);

	// Alternatives groups of the option data keep P2/P3, FRS/FEC and MAG/PREM apart with and without the old group rule of a form
	// (one_of on the group that now holds only MAG and PREM), also after the display groups are renamed; the own valid rule of an
	// unchanged older form is still respected, nothing rewrites it. A conflict names the kept and the dropped visible option.
	$pumpRule = ['type' => 'one_of','group' => 'Hydraulik – Pumpen und Pakete'];
	foreach([['Hydraulik – Kreislaufpumpen','Hydraulik – Pumpen und Pakete','Regelung'],['Pumpen','Pakete','Lüfter und Regelung']] as [$pumps,$packages,$control]) {
		$import(array_merge([$header],[
			['ZZZ-SELECTION-03',$pumps,'P2','Pumpe P2','1200','factory','Kreislaufpumpe','','hydraulic_pump','','',''],
			['ZZZ-SELECTION-03',$pumps,'P3','Pumpe P3','1790','factory','Kreislaufpumpe','','hydraulic_pump','','',''],
			['ZZZ-SELECTION-03',$control,'FRS','Lüfterregelung FRS','1420','factory','','','','','',''],
			['ZZZ-SELECTION-03',$control,'FEC','EC-Verflüssigerlüfter','5210','factory','','','','','FRS',''],
			['ZZZ-SELECTION-03','Zubehör','AF1P','Schmutzfänger AF1P','250','accessory','','','','','',''],
			['ZZZ-SELECTION-03','Zubehör','PS','Pufferspeicher','2400','accessory','','','','','',''],
			['ZZZ-SELECTION-03',$packages,'MAG','Komplettpaket MAG','6630','factory','','','','P3; FRS','',''],
			['ZZZ-SELECTION-03',$packages,'PREM','Premium-Paket','15270','factory','','','','P3; AF1P','',''],
		]));
		$scope(500,$adminSite);
		$row = (new Shops_Model_DbTable_Item())->getItemBySku('ZZZ-SELECTION-03');
		foreach(['without rule' => [],'old group rule' => [$pumpRule],'own accessory rule' => [$pumpRule,['type' => 'one_of','group' => 'Zubehör']]] as $case => $rules) {
			$ruled = fn($value = '') => (new Shops_Service_SelectionEquipment())->offer($row,$base,true,['rules' => $rules] + $settings,[],['pumpe' => 'nein'],$value);
			$r = $ruled();
			foreach([['P2','P3',['Pumpe P2','Pumpe P3']],['FEC','FRS',['Lüfterregelung FRS','EC-Verflüssigerlüfter']],['MAG','PREM',['Komplettpaket MAG','Premium-Paket']]] as [$a,$b,$named]) {
				$both = $ruled($value($r,[$a,$b]));
				$check(!$both['valid'] && $both['conflicts'] === [$named],'Not kept apart ('.$pumps.', '.$case.'): '.$a.'/'.$b.' '.json_encode($both['conflicts'],JSON_UNESCAPED_UNICODE));
			}
			$compatible = $ruled($value($r,['P2','FEC','AF1P','PS']));
			$check($compatible['valid'] === ($case !== 'own accessory rule') && ($case !== 'own accessory rule' || $compatible['conflicts'] === [['Schmutzfänger AF1P','Pufferspeicher']]),'Compatible equipment or own rule of the older form ('.$pumps.', '.$case.'): '.json_encode($compatible['conflicts'],JSON_UNESCAPED_UNICODE));
		}
	}
	// The equipment step names the conflict and the correction; the visitor's other choices stay.
	$view = new Zend_View(); $view->addScriptPath(dirname(__DIR__,2).'/application/modules/shops/views/scripts'); $view->addHelperPath(dirname(__DIR__,2).'/application/views/helpers','Zend_View_Helper');
	Zend_Registry::set('DEEC_Translate',$german); Zend_Registry::set('Zend_Translate',new Zend_Translate('array',array_merge(require $languages.'/default/messages.php',require $languages.'/shops/shops.php'),'de'));
	$ruled = fn($value = '') => (new Shops_Service_SelectionEquipment())->offer($row,$base,true,$settings,[],['pumpe' => 'nein'],$value);
	$conflicting = $ruled($value($ruled(),['P2','P3','PS']));
	$html = html_entity_decode($view->partial('inquiry/equipment.phtml',['selection' => $conflicting]),ENT_QUOTES,'UTF-8');
	foreach($previous as $key => $entry) if($entry !== null) Zend_Registry::set($key,$entry);
	$check(substr_count($html,'Wählen Sie entweder Pumpe P2 oder Pumpe P3; beides zusammen ist nicht möglich. Pumpe P3 wurde abgewählt') === 1 && $options($conflicting)['P2']['selected'] && !$options($conflicting)['P3']['selected'] && $options($conflicting)['PS']['selected'],'Conflict not named in the equipment step or other choices lost: '.substr($html,0,600));
	$import(array_merge([$header],$mag));
	require __DIR__.'/selection-configuration-db.php';

	// Excel example template: several machines, rules maintained once per series on a separate sheet, the prepared MAG package.
	$template = dirname(__DIR__,2).'/docs/option-rules-template.xlsx';
	$series = [];
	$shop = $db->fetchRow('SELECT shopid, shopcatid, shopenabled FROM item WHERE id = ?',[$machine]);
	foreach(['MUSTER-ANLAGE-1','MUSTER-ANLAGE-2','MUSTER-ANLAGE-3'] as $n => $sku) { $db->insert('item',$shop + ['catid' => 0,'clientid' => 500,'sku' => $sku,'title' => 'Synthetic template machine '.($n + 1),'price' => '1000.0000','currency' => 'EUR']); $series[$sku] = (int)$db->lastInsertId(); }
	$templateImport = function(string $path) use ($check) {
		technicalContext(50,500);
		$parser = new Items_Service_ExcelImport(); $book = $parser->read($path,'xlsx'); $mapping = $parser->mapping($book);
		$check($mapping === ['item' => '','attribute' => '','option' => 'Optionen','relation' => '','document' => '','supplier' => '','term' => ''],'Template areas: '.json_encode($mapping));
		$workbook = new Items_Service_WorkbookImport(); $preview = $workbook->process($book,$mapping);
		$check(!$preview['saved'] && $preview['summary']['options'] === 21 && $preview['summary']['optionLists'] === 3,'Template preview: '.json_encode($preview['summary'] ?? $preview));
		return $workbook->process($book,$mapping,$preview['fingerprint']);
	};
	$check($templateImport($template)['saved'],'Template import not saved');
	$seriesOptions = fn(int $id) => $db->fetchAssoc('SELECT o.sku, o.id, s.title AS grouptitle, o.title, o.price, o.deliverymode, o.configgroup, o.recommended, o.technicalref, o.includes, o.excludes, o.requires FROM itemopt o JOIN itemoptset s ON s.id = o.optsetid WHERE o.parentid = ? AND o.clientid = 500 AND o.deleted = 0 ORDER BY o.ordering',[$id]);
	$first = $seriesOptions($series['MUSTER-ANLAGE-1']);
	$check(array_keys($first) === ['P2','P3','AF1P','FRS','KFA','KCF','MAG'] && $first['MAG']['includes'] === 'P3; AF1P; FRS; KFA; KCF' && $first['MAG']['grouptitle'] === 'Pakete' && $first['P3']['configgroup'] === 'Pumpe' && $first['P3']['technicalref'] === 'hydraulic_pump'
		&& !array_filter($first,fn($x) => $x['price'] !== null || $x['deliverymode'] !== null || $x['recommended'] !== null) && $first['AF1P']['configgroup'] === null,'Template options: '.json_encode($first,JSON_UNESCAPED_UNICODE));
	$strip = fn(array $options) => array_map(fn($x) => array_diff_key($x,['id' => 1]),$options);
	$check($strip($seriesOptions($series['MUSTER-ANLAGE-2'])) === $strip($first) && $strip($seriesOptions($series['MUSTER-ANLAGE-3'])) === $strip($first),'Series rules differ between machines');
	$scope(500,$adminSite);
	$templateItem = $db->fetchRow('SELECT * FROM item WHERE id = ?',[$series['MUSTER-ANLAGE-1']]);
	$templateOffer = fn($value = '') => (new Shops_Service_SelectionEquipment())->offer($templateItem,Shops_Service_SelectionEquipment::base(['base_price' => '1000.0000','offer_price' => null,'currency' => 'EUR']),true,array_replace($settings,['hints' => []]),[],[],$value);
	$t = $templateOffer(); $to = $options($t); $chosen = $templateOffer($value($t,['MAG']));
	$check($chosen['valid'] && $options($chosen)['P3']['package'] === $to['MAG']['key'] && $to['MAG']['status'] === 'on_request' && $chosen['totals']['complete'] === false && (bool)array_intersect($to['MAG']['one_of'],$to['P2']['one_of']),'Prepared MAG package not offered as package: '.json_encode($chosen['totals']));
	// One changed series rule applies to every machine; re-imports keep option identities.
	$identities = array_map(fn($id) => array_column($seriesOptions($id),'id','sku'),$series);
	$changed = dirname(BASE_PATH).'/option-template-series.xlsx';
	$spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($template);
	$spreadsheet->getSheetByName('Baureihenregeln')->setCellValue('F8','1');
	(new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet))->save($changed);
	$check($templateImport($changed)['saved'],'Changed template import not saved');
	unlink($changed);
	foreach($series as $sku => $id) $check($seriesOptions($id)['MAG']['recommended'] === '1' && $seriesOptions($id)['P3']['recommended'] === null && array_column($seriesOptions($id),'id','sku') === $identities[$sku],'Series rule change not applied or option identities changed for '.$sku);
	foreach($series as $id) { $db->delete('itemopt',['parentid = ?' => $id]); $db->delete('itemoptset',['parentid = ?' => $id]); $db->delete('item',['id = ?' => $id]); }

	$db->delete('itemopt',['parentid = ?' => $machine]); $db->delete('itemoptset',['parentid = ?' => $machine]);
	$db->update('item',$original,['id = ?' => $machine]);
	echo "PASS: option data import (normalized values, stable identities, kept data without columns, deliberate clearing, invalid delivery modes, references, missing, ambiguous and nested codes, contradictions), inline option data, alternatives groups, exclusions also of packages, packages across alternatives groups, requested pump and option requirements with supplier choice, recommendations, delivery modes, evidence, summary, equipment step, quote takeover and PDF of packages, Excel template with series rules and unchanged digest without data\n";
})();
