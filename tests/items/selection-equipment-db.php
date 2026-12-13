<?php

// Public equipment choice behind the model choice of a database selection: maintained option groups and price states, explicit
// alternatives and packages, stable identities across re-imports, price changes, foreign data and the documented choice.
return (function() use ($db,$adminSite,$newForm,$unboundForm,$loadForm,$mapping,$scope,$adapter,$check,$reject,$service,$store,$enabled,$ids,$work) {
	technicalContext(50,500);
	$skus = $db->fetchPairs('SELECT sku, id FROM item WHERE clientid = 500 AND id IN ('.implode(',',array_map('intval',$ids)).')');
	$original = $db->fetchAll('SELECT id, price, specialprice, currency FROM item WHERE id IN ('.implode(',',array_map('intval',$ids)).')');
	$db->update('item',['price' => '10600.0000','specialprice' => '9540.0000','currency' => 'EUR'],['id = ?' => $skus['ZZZ-SELECTION-00']]);
	$db->update('item',['price' => '11500.0000','specialprice' => null,'currency' => 'EUR'],['id = ?' => $skus['ZZZ-SELECTION-01']]);

	// Requirements, model, equipment and contact as separate steps; the earlier pump answer highlights the hydraulic group.
	$contact = array_column($unboundForm['contact'],null,'name');
	$form = ['requirements' => array_merge($unboundForm['requirements'],[['name' => 'pumpe','type' => 'select','label' => 'Pumpe gewünscht','options' => ['' => 'Bitte wählen','ja' => 'Ja','nein' => 'Nein']]]),
		'modell' => [$contact['bergcold_choice'],$contact['sku']],
		'ausstattung' => [['name' => 'ausstattung','type' => 'hidden'],['name' => 'hinweis','type' => 'textarea','label' => 'Hinweise zur Ausstattung']],
		'contact' => [$contact['email'],$contact['privacy']],
		'_settings' => $unboundForm['_settings']];
	$form['_settings']['selection']['method'] = Items_Service_SelectionMethods::COOLING;
	$form['_settings']['selection']['equipment'] = ['step' => 'ausstattung','field' => 'ausstattung','hints' => [['field' => 'pumpe','values' => ['ja'],'groups' => ['Hydraulik']]],
		'rules' => [['type' => 'one_of','options' => [['group' => 'Hydraulik','code' => 'P1'],['group' => 'Hydraulik','code' => 'P2']]],['type' => 'includes','option' => ['code' => 'WP'],'includes' => [['code' => 'VH']]]]];
	Shops_Model_FormConfig::normalize($form);
	// Only an explicitly configured hidden field behind the model step, bounded hints and the documented rule types are accepted.
	$bad = [['step' => 'modell','field' => 'ausstattung'],['step' => 'requirements','field' => 'ausstattung'],['step' => 'ausstattung','field' => 'hinweis'],['step' => 'ausstattung','field' => 'email'],['step' => 'ausstattung','field' => 'ausstattung','extra' => 1],
		['step' => 'ausstattung','field' => 'ausstattung','hints' => [['field' => 'email','values' => ['x'],'groups' => ['Hydraulik']]]],['step' => 'ausstattung','field' => 'ausstattung','hints' => [['field' => 'pumpe','values' => [],'groups' => ['Hydraulik']]]],
		['step' => 'ausstattung','field' => 'ausstattung','rules' => [['type' => 'excludes','group' => 'Hydraulik']]],['step' => 'ausstattung','field' => 'ausstattung','rules' => [['type' => 'one_of','options' => [['code' => 'P1']]]]],
		['step' => 'ausstattung','field' => 'ausstattung','rules' => [['type' => 'includes','option' => ['code' => 'WP','title' => 'Winterpaket'],'includes' => [['code' => 'VH']]]]],['step' => 'ausstattung','field' => 'ausstattung','rules' => [['type' => 'one_of','group' => 'Hydraulik','sql' => 'x']]],'text'];
	foreach($bad as $equipment) { $invalid = $form; $invalid['_settings']['selection']['equipment'] = $equipment; $reject(fn() => Shops_Model_FormConfig::normalize($invalid),'Invalid equipment configuration accepted: '.json_encode($equipment)); }
	$required = $form; $required['ausstattung'][0]['required'] = true; $reject(fn() => Shops_Model_FormConfig::normalize($required),'Required equipment field accepted');
	$eqForm = $newForm('Synthetic equipment selection',Items_Service_SelectionMethods::COOLING);
	$db->update('shopinquiryform',['fields' => json_encode($form)],['id = ?' => $eqForm]);
	$service->save($adminSite,array_replace($enabled,['formid' => $eqForm]),'');
	$check(isset($mapping($eqForm)['equipment']['rules']) && $mapping($eqForm)['storage'] === 'database','Selection binding dropped the equipment configuration');

	// Maintained option groups of two machines (ordering differs from the insertion order); one foreign tenant row.
	$groups = function(int $machine, array $definition) use ($db) {
		$sets = [];
		foreach($definition as $title => [$ordering,$options]) {
			$db->insert('itemoptset',['parentid' => $machine,'title' => $title,'ordering' => $ordering,'clientid' => 500]); $sets[$title] = (int)$db->lastInsertId();
			foreach($options as $n => $option) $db->insert('itemopt',$option + ['parentid' => $machine,'itemid' => $machine,'optsetid' => $sets[$title],'ordering' => $n,'clientid' => 500,'uom' => 'Stk.','quantity' => 1]);
		}
		return $sets;
	};
	$long = 'Hochwertige Schallhaube mit verstärkter Dämmung für besonders leise Aufstellorte in Wohngebieten, mit zusätzlichen Revisionsklappen und Kondensatwanne sowie einer witterungsbeständigen Beschichtung für die Außenaufstellung.';
	$catalog = ['Hydraulik' => [2,[['sku' => 'P1','title' => 'Pumpe P1','price' => '310.0000'],['sku' => 'P2','title' => 'Pumpe P2','price' => '520.0000'],['sku' => 'TANK','title' => 'Pufferspeicher','price' => '-2.0000'],
			['sku' => 'TE','title' => 'Tank ohne Preis','price' => null],['sku' => 'INV','title' => 'Ungültiger Preis','price' => '-3.0000']]],
		'Schallschutz' => [1,[['sku' => 'SG','title' => 'Standardgehäuse','price' => '0.0000'],['sku' => 'SH','title' => 'Schallhaube','price' => '420.5000','description' => $long],['sku' => 'SS','title' => 'Super-Silent','price' => '-1.0000','description' => 'Nur nach technischer Prüfung']]],
		'Regelung' => [3,[['sku' => 'WP','title' => 'Winterpaket','price' => '600.0000'],['sku' => 'VH','title' => 'Verdampferheizung','price' => '150.0000'],['sku' => 'FM','title' => 'Fernüberwachung','price' => '99.9900','currency' => 'CHF'],['sku' => 'RB','title' => 'Rabattoption','price' => '80.0000','priceruleaction' => 'bypercent','priceruleamount' => '5.0000']]],
		'Leer' => [4,[]]];
	$machine = $skus['ZZZ-SELECTION-00']; $other = $skus['ZZZ-SELECTION-01'];
	$sets = $groups($machine,$catalog);
	$otherCatalog = $catalog; unset($otherCatalog['Schallschutz'][1][1]); $otherCatalog['Hydraulik'][1][0]['price'] = '330.0000'; $groups($other,$otherCatalog);
	$db->insert('itemopt',['parentid' => $machine,'itemid' => $machine,'optsetid' => $sets['Hydraulik'],'sku' => 'FOREIGN','title' => 'Foreign tenant option','price' => '1.0000','clientid' => 200,'ordering' => 0]);

	$point = ['water_outlet_degC' => '7','ambient_degC' => '35','required_cooling_kW' => '100']; $ip = 0;
	$next = function() use (&$ip) { $_SERVER['REMOTE_ADDR'] = '198.51.100.'.(++$ip % 250 + 1); array_map('unlink',glob(BASE_PATH.'/cache/submission-rate/*.json') ?: []); };
	$candidates = function() use ($scope,$adminSite,$adapter,$mapping,$eqForm,$point,$next) { $scope(500,$adminSite); $next(); return array_column(array_map(fn($c) => [$c['machine']['sku'],$c],$adapter->compare($mapping($eqForm),$point)['candidates']),1,0); };
	$settings = fn() => Shops_Model_FormConfig::bergcoldSettings(Shops_Model_FormConfig::normalize(json_decode($loadForm($eqForm)['fields'],true)),$mapping($eqForm))['equipment'];
	$offer = function(array $candidate, $value = '', array $values = [], bool $shown = true, array $labels = []) use ($scope,$adminSite,$settings) {
		$scope(500,$adminSite); $item = (new Shops_Model_DbTable_Item())->getItemBySku($candidate['machine']['sku']);
		return (new Shops_Service_SelectionEquipment())->offer($item,Shops_Service_SelectionEquipment::base($candidate),$shown && array_key_exists('base_price',$candidate),$settings(),[],$values + ['pumpe' => 'ja'],$value,$labels);
	};
	$options = fn(array $offer) => array_merge(...array_map(fn($group) => array_column($group['options'],null,'code'),$offer['groups']));
	$value = fn(array $offer, array $codes, array $groups = []) => $offer['digest'].':'.implode(',',array_merge(array_map(fn($code) => 'o:'.$options($offer)[$code]['key'],$codes),array_map(fn($title) => 'g:'.array_column($offer['groups'],null,'title')[$title]['key'],$groups)));

	$list = $candidates(); $x = $list['ZZZ-SELECTION-00']; $y = $list['ZZZ-SELECTION-01'];
	$check($x['base_price'] === '10600.0000' && $x['offer_price'] === '9540.0000','Machine special price missing for the equipment test');
	$plain = $offer($x); $byCode = $options($plain);
	$check(array_column($plain['groups'],'title') === ['Schallschutz','Hydraulik','Regelung'] && $plain['valid'] && $plain['value'] === $plain['digest'].':','Group order from the option sets or empty groups wrong: '.json_encode(array_column($plain['groups'],'title')));
	$check(array_map(fn($o) => [$o['status'],$o['price'],$o['review']],$byCode) === ['SG' => ['included',null,null],'SH' => ['priced',4205000,null],'SS' => ['on_request',null,null],'P1' => ['priced',3100000,null],'P2' => ['priced',5200000,null],
		'TE' => ['on_request',null,'price_missing'],'INV' => ['on_request',null,'price_invalid'],'WP' => ['priced',6000000,null],'VH' => ['priced',1500000,null],'FM' => ['on_request',null,'currency'],'RB' => ['on_request',null,'price_rule']],'Option states: '.json_encode(array_map(fn($o) => [$o['status'],$o['price'],$o['review']],$byCode)));
	$check(!isset($byCode['TANK']) && !isset($byCode['FOREIGN']) && $byCode['SH']['description'] === $long && mb_strlen($byCode['SH']['summary']) <= 162 && $byCode['SS']['description'] === '','Unavailable or foreign option offered, or text shortening');
	$check(array_column($plain['groups'],'hints','title')['Hydraulik'] !== [] && array_column($plain['groups'],'hints','title')['Schallschutz'] === [] && $offer($x,'',['pumpe' => 'nein'])['groups'][1]['hints'] === [],'Hints not derived from the earlier answer');
	$check($byCode['P1']['one_of'] === $byCode['P2']['one_of'] && $byCode['P1']['one_of'] !== [] && $byCode['SH']['one_of'] === [] && $byCode['WP']['includes'] === [$byCode['VH']['key']],'Explicit alternatives or packages not resolved');
	$check($plain['totals'] === ['known' => '9540.0000','complete' => true,'currency' => 'EUR'],'Base total without equipment');

	// Running total: priced options add their maintained price once, on request or supplier choice turns it into a subtotal.
	$chosen = $offer($x,$value($plain,['SH','P1']));
	$check($chosen['valid'] && $chosen['totals'] === ['known' => '10270.5000','complete' => true,'currency' => 'EUR'],'Priced equipment total: '.json_encode($chosen['totals']));
	$open = $offer($x,$value($plain,['SH','SS'],['Hydraulik']));
	$check($open['valid'] && $open['totals'] === ['known' => '9960.5000','complete' => false,'currency' => 'EUR'] && array_column($open['groups'],'supplier','title')['Hydraulik'],'On request or supplier choice presented as a complete total');
	$package = $offer($x,$value($plain,['WP']));
	$check($package['valid'] && $options($package)['VH']['package'] === $byCode['WP']['key'] && !$options($package)['VH']['selected'] && $package['totals']['known'] === '10140.0000','Package component charged again');
	$check(!$offer($x,$value($plain,['WP','VH']))['valid'],'Package and its component both accepted');
	$conflict = $offer($x,$value($plain,['P1','P2']));
	$check(!$conflict['valid'] && $conflict['conflict'] && $options($conflict)['P1']['selected'] && !$options($conflict)['P2']['selected'],'Configured alternatives both accepted');
	$check($offer($x,$value($plain,['SH','P2']))['valid'],'Options of different groups or a single alternative rejected');

	// Manipulated, unknown, unselectable and malformed values never select anything.
	foreach([$plain['digest'].':o:'.str_repeat('a',16),$plain['digest'].':o:'.$byCode['SG']['key'],$plain['digest'].':g:'.array_column($plain['groups'],'key','title')['Schallschutz'].',g:'.str_repeat('b',16)] as $forged) {
		$result = $offer($x,$forged,[],true,['o:'.str_repeat('a',16) => 'Guessed']);
		$check(!$result['valid'] && $result['removed'] && !array_filter($options($result),fn($o) => $o['selected']),'Forged equipment token accepted: '.$forged);
	}
	foreach(['x',$plain['digest'],$plain['digest'].':o:1',$plain['digest'].':o:'.$byCode['SH']['key'].',o:'.$byCode['SH']['key'],['array'],str_repeat('0',64).':'.implode(',',array_fill(0,61,'o:'.str_repeat('c',16)))] as $malformed) {
		$check(!$offer($x,$malformed)['valid'],'Malformed equipment value accepted: '.json_encode($malformed));
	}
	$check(!$offer($x,str_repeat('0',64).':o:'.$byCode['SH']['key'])['valid'] && $offer($x,'')['valid'],'Choice of a different offer accepted or empty choice rejected');

	// Hidden prices: no amounts in the offer, states only.
	$hidden = $offer($x,$value($plain,['SH']),[],false); $encoded = json_encode($hidden);
	$check($hidden['totals'] === null && $hidden['base'] === null && !str_contains($encoded,'4205000') && !str_contains($encoded,'9540') && $options($hidden)['SH']['price'] === null && $hidden['digest'] !== $plain['digest'],'Hidden prices exposed in the equipment offer');

	// Identical re-import (new row IDs) keeps identities and offer; a changed price or removed option requires a new review.
	$chosenValue = $value($plain,['SH','P1']);
	$rows = $db->fetchAll('SELECT * FROM itemopt WHERE parentid = ? AND clientid = 500 AND deleted = 0 ORDER BY id',[$machine]); $setRows = $db->fetchAll('SELECT * FROM itemoptset WHERE parentid = ? AND clientid = 500 ORDER BY id',[$machine]);
	$db->delete('itemopt',['parentid = ?' => $machine,'clientid = ?' => 500]); $db->delete('itemoptset',['parentid = ?' => $machine]);
	$map = []; foreach($setRows as $set) { $old = $set['id']; unset($set['id']); $db->insert('itemoptset',$set); $map[$old] = (int)$db->lastInsertId(); }
	foreach($rows as $row) { unset($row['id']); $row['optsetid'] = $map[$row['optsetid']]; $db->insert('itemopt',$row); }
	$again = $offer($x,$chosenValue);
	$check($again['valid'] && $again['digest'] === $plain['digest'] && $options($again)['SH']['itemoptid'] !== $byCode['SH']['itemoptid'],'Identical re-import invalidated the choice');
	$db->update('itemopt',['price' => '450.0000'],['parentid = ?' => $machine,'sku = ?' => 'SH','clientid = ?' => 500]);
	$changed = $offer($x,$chosenValue);
	$check(!$changed['valid'] && $changed['digest'] !== $plain['digest'] && $options($changed)['SH']['selected'] && $changed['totals']['known'] === '10300.0000' && $offer($x,$changed['value'])['valid'],'Changed option price not shown for review');
	$db->update('itemopt',['price' => '420.5000'],['parentid = ?' => $machine,'sku = ?' => 'SH','clientid = ?' => 500]);
	$db->update('itemopt',['price' => '-2.0000'],['parentid = ?' => $machine,'sku = ?' => 'P1','clientid = ?' => 500]);
	$labels = ['o:'.$byCode['P1']['key'] => 'Pumpe P1'];
	$removed = $offer($x,$chosenValue,[],true,$labels);
	$check(!$removed['valid'] && $removed['removed'] === ['Pumpe P1'] && $options($removed)['SH']['selected'],'Unavailable option kept or not named');
	$db->update('itemopt',['price' => '310.0000'],['parentid = ?' => $machine,'sku = ?' => 'P1','clientid = ?' => 500]);
	$check($offer($x,$chosenValue)['valid'],'Restored price did not restore the choice');

	// Machine change: equal identities stay chosen, missing ones are named; the other machine's price is used.
	$moved = $offer($y,$chosenValue,[],true,$labels + ['o:'.$byCode['SH']['key'] => 'Schallhaube']);
	$check(!$moved['valid'] && $moved['removed'] === ['Schallhaube'] && $options($moved)['P1']['selected'] && $options($moved)['P1']['price'] === 3300000 && $moved['totals']['known'] === '11830.0000','Machine change lost valid or kept missing equipment');

	// Foreign site or tenant: no machine, no options.
	$scope(200,$adminSite); $check((new Shops_Model_DbTable_Item())->getItemBySku('ZZZ-SELECTION-00') === null && (new Shops_Model_DbTable_Itemopt())->getInquiryOptions($machine) === [],'Foreign tenant reads machine options');

	// Stored choice: verified again at submission inside the publication lock, documented without descriptions or unselected options.
	$equipment = fn(string $choice) => function(array $selected) use ($offer,$choice) {
		$result = $offer($selected,$choice);
		if(!$result['valid']) throw new DomainException('Selection equipment changed',Shops_Service_SelectionEquipment::CHANGED);
		return Shops_Service_SelectionEquipment::evidence($result);
	};
	$submit = function(string $choice, callable $verify, array $extra = []) use ($scope,$adminSite,$adapter,$loadForm,$eqForm,$mapping,$next) {
		$scope(500,$adminSite); $next(); $m = $mapping($eqForm);
		$posted = array_replace([$m['water_field'] => '7',$m['ambient_field'] => '35',$m['capacity_field'] => '100','pumpe' => 'ja',$m['item_field'] => $choice,'email' => 'sizing-equipment@example.test','privacy' => '1'],$extra);
		return $adapter->submit($loadForm($eqForm),$posted,$posted,bin2hex(random_bytes(16)),$verify);
	};
	$stored = fn(int $id) => json_decode($db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?',[$id]),true);
	$x = $candidates()['ZZZ-SELECTION-00'];
	$documented = $value($offer($x),['SH','SS','WP'],['Hydraulik']);
	$saved = $submit($x['choice'],$equipment($documented),['ausstattung' => 'forged']); $data = $stored($saved['id']); $proof = $data['_selection']['bergcold_public'];
	$record = $proof['equipment'];
	$check($record['machine']['sku'] === 'ZZZ-SELECTION-00' && $record['base']['price'] === '9540.0000' && $record['totals'] === ['known' => '10560.5000','complete' => false,'currency' => 'EUR'],'Documented equipment machine or totals: '.json_encode($record['totals']));
	$check(array_map(fn($e) => [$e['code'],$e['status'],$e['price']],$record['selected']) === [['SH','priced','420.5000'],['SS','on_request',null],['WP','priced','600.0000'],['VH','package',null]] && $record['supplier'] === [['group' => 'Hydraulik']],'Documented equipment entries: '.json_encode($record['selected']));
	$check(array_column($record['included'],'code') === ['SG'] && $record['included_complete'] && $record['reviews'] === ['equipment_price_on_request','equipment_compatibility_unverified','equipment_supplier_choice'],'Included equipment or reviews');
	$check(!str_contains(json_encode($record,JSON_UNESCAPED_UNICODE),'Revisionsklappen') && !str_contains(json_encode($record),'P2'),'Descriptions or unselected options documented');
	$hash = $proof['sha256']; unset($proof['sha256']); $check(hash_equals($hash,Items_Service_BergcoldSelection::digest($proof)),'Equipment not part of the evidence digest');
	$check(strlen($db->fetchOne('SELECT data FROM shopinquirydata WHERE id = ?',[$saved['id']])) <= 65535,'Equipment evidence exceeds the storage limit');

	// A price change after the choice blocks the submission; nothing is stored.
	$count = (int)$db->fetchOne('SELECT COUNT(*) FROM shopinquirydata');
	$db->update('itemopt',['price' => '430.0000'],['parentid = ?' => $machine,'sku = ?' => 'SH','clientid = ?' => 500]);
	$x = $candidates()['ZZZ-SELECTION-00'];
	try { $submit($x['choice'],$equipment($documented)); $check(false,'Changed equipment price stored'); } catch(DomainException $e) { $check($e->getCode() === Shops_Service_SelectionEquipment::CHANGED,'Changed equipment price not reported as such'); }
	$check((int)$db->fetchOne('SELECT COUNT(*) FROM shopinquirydata') === $count,'Rejected equipment change stored an inquiry');
	$db->update('itemopt',['price' => '420.5000'],['parentid = ?' => $machine,'sku = ?' => 'SH','clientid = ?' => 500]);
	// Equipment of another machine is refused even if its own offer is valid.
	$foreign = fn(array $selected) => Shops_Service_SelectionEquipment::evidence($offer($candidates()['ZZZ-SELECTION-01']));
	$x = $candidates()['ZZZ-SELECTION-00']; $reject(fn() => $submit($x['choice'],$foreign),'Equipment of another machine documented');
	// Without extra equipment only the standard equipment and the machine price are documented.
	$none = $submit($x['choice'],$equipment(''));
	$check($stored($none['id'])['_selection']['bergcold_public']['equipment']['selected'] === [] && $stored($none['id'])['_selection']['bergcold_public']['equipment']['totals'] === ['known' => '9540.0000','complete' => true,'currency' => 'EUR'],'Inquiry without extra equipment');

	technicalContext(50,500);
	foreach($original as $item) $db->update('item',['price' => $item['price'],'specialprice' => $item['specialprice'],'currency' => $item['currency']],['id = ?' => $item['id']]);
	// Real controller and browser check (tests/ui/inquiry-equipment.py) on the same synthetic machines and options.
	file_put_contents($work.'/selection-equipment-public.json',json_encode(['siteA' => $adminSite,'siteB' => $adminSite,'formid' => $eqForm,'formB' => $eqForm,'machines' => $ids,'prices' => ['ZZZ-SELECTION-00' => ['10600.0000','9540.0000'],'ZZZ-SELECTION-01' => ['11500.0000',null]]]));
	echo "PASS: public equipment configuration, groups and states, hints, alternatives and packages, running totals, hidden prices, forged values, re-import identity, price and machine changes, foreign data, documented and verified choice\n";
	return ['formid' => $eqForm,'machine' => $machine,'saved' => (int)$saved['id'],'none' => (int)$none['id']];
})();
