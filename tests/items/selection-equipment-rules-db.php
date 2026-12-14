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
	$check($again['created'] === 0 && $again['updated'] === 9 && $stored() === $rows,'Re-import changed option identities or data');
	// Invalid values name their field; nothing is stored.
	foreach([[1,5,'werk','deliverymode','option_delivery'],[4,8,'pump:P3','technicalref','option_reference'],[8,9,'FEC; XX','includes','option_code_missing'],[6,11,'FH','requires','option_rule'],
		[8,10,'FEC','excludes','option_rule'],[7,11,'P2||HP','requires','option_rule'],[3,7,'ja','recommended','integer']] as [$row,$column,$value,$field,$reason]) {
		$invalid = $catalog; $invalid[$row][$column] = $value;
		try { $import(array_merge([$header],$invalid)); $check(false,'Invalid option data imported: '.$field.' '.$value); }
		catch(Items_Service_ImportValidation $e) { $errors = $e->report()['errors']; $check(count($errors) === 1 && $errors[0]['field'] === $field && $errors[0]['reason'] === $reason,'Option data error for '.$field.': '.json_encode($errors)); }
	}
	$check($stored() === $rows,'Rejected option import changed data');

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
	$check($requested['valid'] && $requested['totals']['complete'] === false && $requested['totals']['known'] === '10350.0000' && $requested['requirements'] === [['type' => 'answer','label' => 'pumpe','value' => 'ja','groups' => ['Hydraulik']]] && $requested['required'][0]['met'] === false,'Requested pump without choice presented as complete: '.json_encode([$requested['totals'],$requested['requirements']]));
	$pump = $offer($value($plain,['P2']),'ja');
	$check($pump['valid'] && $pump['totals'] === ['known' => '11550.0000','complete' => true,'currency' => 'EUR'] && $pump['requirements'] === [] && $pump['required'][0]['met'],'Chosen pump does not meet the requirement');
	$supplier = $offer($value($plain,[],['Hydraulik']),'ja');
	$check($supplier['valid'] && $supplier['requirements'] === [] && $supplier['totals']['complete'] === false,'Supplier choice for the requested pump');
	$check(!$offer($value($plain,['P2','HP']),'ja')['valid'],'Alternatives of one alternatives group both accepted');
	// Package: contents are not charged again; a package with contents excluded by a chosen option is a conflict.
	$package = $offer($value($plain,['KP']));
	$check($package['valid'] && $package['totals']['known'] === '16350.0000' && $options($package)['FEC']['package'] === $o['KP']['key'] && $options($package)['PS']['package'] === $o['KP']['key'] && $options($package)['AC']['replaced'] && $options($package)['FRS']['blocked'],'Package charged twice or contents not applied');
	$check(!$offer($value($plain,['FRS','KP']))['valid'] && !$offer($value($plain,['KP','FEC']))['valid'],'Package with an excluded or separately chosen content accepted');
	// Requirements of options: met by a chosen alternative, package content or supplier choice; otherwise named and open.
	$heater = $offer($value($plain,['FH']));
	$check($heater['valid'] && $heater['totals']['complete'] === false && $heater['requirements'] === [['type' => 'option','group' => 'Zubehör','option' => 'Frostschutzheizung','requires' => ['Pufferspeicher']]],'Open option requirement: '.json_encode($heater['requirements'],JSON_UNESCAPED_UNICODE));
	$check($offer($value($plain,['FH','PS']))['totals']['complete'] && $offer($value($plain,['FH','KP']))['totals']['complete'] && $offer($value($plain,['IBN','HP']))['requirements'] === [] && $offer($value($plain,['IBN'],['Hydraulik']))['requirements'] === [],'Met option requirements still open');

	// Evidence and summary: delivery mode, recommendation, replaced standard equipment, technical reference and open requirements.
	$chosen = $offer($value($plain,['FEC','P2','FH']),'ja');
	$record = Shops_Service_SelectionEquipment::evidence($chosen);
	$entries = array_column($record['selected'],null,'code');
	$check($entries['FEC']['delivery'] === 'factory' && $entries['FEC']['replaces'] === ['AC-Lüfter'] && $entries['P2']['recommended'] === true && $entries['P2']['technical'] === ['kind' => 'hydraulic_pump','variant' => null] && !isset($entries['FH']['recommended']) && !isset($entries['FH']['replaces'])
		&& $record['included'] === [] && $record['requirements'] === [['type' => 'option','group' => 'Zubehör','option' => 'Frostschutzheizung','requires' => ['Pufferspeicher']]] && in_array('equipment_requirement_open',$record['reviews'],true) && $record['totals']['complete'] === false,'Documented option data: '.json_encode($record,JSON_UNESCAPED_UNICODE));
	$german = new DEEC_Translate('de_DE'); $german->loadModule('shops');
	$summary = new Shops_Service_InquirySummary('de_DE',fn($key,$args = []) => $german->t($key,$args));
	$rows = (new ReflectionMethod(Shops_Service_InquirySummary::class,'equipmentRows'))->invoke($summary,$record,false,null);
	$values = array_map(fn($row) => $row['label'].' = '.$row['value'],$rows);
	foreach(['Verflüssiger = EC-Verflüssigerlüfter (FEC) – + 5.210,00 EUR · werkseitig montiert · ersetzt AC-Lüfter','Hydraulik = Pumpe P2 (P2) – + 1.200,00 EUR · werkseitig montiert','Zubehör = Frostschutzheizung (FH) – + 300,00 EUR · Zubehör, lose geliefert',
		'Offene Ausstattungsanforderung = Frostschutzheizung erfordert Pufferspeicher – nicht gewählt','Zwischensumme netto (weitere Ausstattung auf Anfrage) = 17.060,00 EUR'] as $expected) $check(in_array($expected,$values,true),'Equipment summary misses '.$expected.': '.json_encode($values,JSON_UNESCAPED_UNICODE));
	$open = (new ReflectionMethod(Shops_Service_InquirySummary::class,'equipmentRows'))->invoke($summary,Shops_Service_SelectionEquipment::evidence($requested),false,null);
	$check(in_array(['label' => 'Offene Ausstattungsanforderung','value' => 'pumpe: ja – keine Auswahl in Hydraulik'],$open,true),'Requested pump not named in the summary: '.json_encode($open,JSON_UNESCAPED_UNICODE));

	// Equipment step: recommendation marking, delivery mode, package contents, exclusions, requirements and open requirement notice.
	$languages = dirname(__DIR__,2).'/languages/de_DE';
	$previous = array_map(fn($key) => Zend_Registry::isRegistered($key) ? Zend_Registry::get($key) : null,['DEEC_Translate' => 'DEEC_Translate','Zend_Translate' => 'Zend_Translate']);
	Zend_Registry::set('DEEC_Translate',$german); Zend_Registry::set('Zend_Translate',new Zend_Translate('array',array_merge(require $languages.'/default/messages.php',require $languages.'/shops/shops.php'),'de'));
	$view = new Zend_View(); $view->addScriptPath(dirname(__DIR__,2).'/application/modules/shops/views/scripts'); $view->addHelperPath(dirname(__DIR__,2).'/application/views/helpers','Zend_View_Helper');
	$html = html_entity_decode($view->partial('inquiry/equipment.phtml',['selection' => $offer($value($plain,['FRS']),'ja')]),ENT_QUOTES,'UTF-8');
	foreach($previous as $key => $entry) if($entry !== null) Zend_Registry::set($key,$entry);
	$item = function(string $title) use ($html): string { $start = strpos($html,'>'.$title.'<'); $start = strrpos(substr($html,0,$start),'<li'); return substr($html,$start,strpos($html,'</li>',$start) - $start); };
	$check(str_contains($item('Pumpe P2'),'Empfohlen') && str_contains($item('Pumpe P2'),'werkseitig montiert') && !str_contains($item('Komfortpaket'),'data-equipment-recommended') && str_contains($item('Komfortpaket'),'Enthält: EC-Verflüssigerlüfter, Pufferspeicher'),'Recommendation, delivery mode or package contents in the equipment step');
	$check(str_contains($item('EC-Verflüssigerlüfter'),'is-excluded') && preg_match('/data-equipment-option="'.$o['FEC']['key'].'"[^>]*disabled/',$html) && str_contains($item('EC-Verflüssigerlüfter'),'Nicht kombinierbar mit: Lüfterregelung') && str_contains($item('Inbetriebnahme'),'Erfordert zusätzlich: Pumpe P2 oder Hochdruckpumpe'),'Exclusions or requirements in the equipment step');
	$check(preg_match('/data-equipment-required="[^"]+">Sie haben „pumpe: ja“ angegeben\. Bitte wählen Sie dazu eine Option in „Hydraulik“/',$html) === 1 && preg_match('/data-equipment-requirements-open>/',$html) === 1
		&& str_contains($html,'data-equipment-total-label>Zwischensumme') && preg_match('/data-equipment-replaced-by="'.$o['FEC']['key'].'" hidden/',$html) === 1,'Open requirement notice, subtotal or replacement note in the equipment step');

	// Without maintained option data the digest is the one of the earlier offer format.
	$db->update('itemopt',array_fill_keys(Items_Service_OptionRules::FIELDS,null),['parentid = ?' => $machine]);
	$cleared = $offer();
	$legacy = Items_Service_BergcoldSelection::digest(['policy' => Shops_Service_SelectionEquipment::POLICY,'machine' => 'ZZZ-SELECTION-03','prices_shown' => true,'base' => $cleared['base'],'sets' => [],
		'options' => array_values(array_map(fn($x) => [$x['key'],$x['group'],$x['code'],$x['title'],$x['status'],$x['price'],[]],$options($cleared)))]);
	$check($cleared['digest'] === $legacy && $cleared['digest'] !== $plain['digest'] && !array_filter($options($cleared),fn($x) => $x['excludes'] || $x['requires'] || $x['recommended'] || $x['delivery']),'Options without data changed the offer digest or behaviour');

	$db->delete('itemopt',['parentid = ?' => $machine]); $db->delete('itemoptset',['parentid = ?' => $machine]);
	$db->update('item',$original,['id = ?' => $machine]);
	echo "PASS: option data import (normalized values, stable identities, invalid delivery modes, references and rules), alternatives groups, exclusions also of packages, requested pump and option requirements, recommendations, delivery modes, evidence, summary, equipment step and unchanged digest without data\n";
})();
